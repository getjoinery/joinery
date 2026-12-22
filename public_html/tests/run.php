<?php
/**
 * Test discovery runner — the tier-aware, subprocess-isolated aggregate gate.
 *
 * Discovers every declared test (a file carrying a @joinery-test header) under
 * tests/ and plugins/{plugin}/tests/, reads each header WITHOUT executing the
 * file, enforces its env against this environment, runs the selected tier batch
 * each in its own subprocess (a fatal in one file cannot take down the run),
 * aggregates the per-test result contracts, and exits non-zero if any test
 * failed. This is the pre-deploy gate and the CI entry point.
 *
 *   php tests/run.php                 # the `safe` tier
 *   php tests/run.php db              # safe + db + test-db (the pre-deploy gate)
 *   php tests/run.php test-db         # only the test-database suites
 *   php tests/run.php live            # only live (never implied)
 *   php tests/run.php deploy          # does the deployed code run here (upgrade.php runs this)
 *   php tests/run.php db --filter=api # narrow by name or path substring
 *   php tests/run.php db --serial     # disable the test-db lane overlap
 *   php tests/run.php --json          # emit the aggregate JSON contract
 *   php tests/run.php --list          # list discovered tests, run nothing
 *   php tests/run.php --help          # usage; an option nobody declared is refused, not ignored
 *   php tests/run.php db --fresh      # run every selected suite; borrow no result
 *   php tests/run.php db --no-wait    # exit 3 at once if another run holds the gate or the test database
 *
 * One run at a time per box. A run selecting more than GATE_QUEUE_CUTOFF
 * suites takes the gate lock and holds it to its last result; a second such
 * run waits, naming the holder and its progress, and starts the moment the
 * lock frees. Smaller runs (a --only, a narrow --filter or --changed) never
 * queue. Every run leaves a record of the tree it tested and the files each
 * suite reached, and a later run borrows a suite's result when none of those
 * files differ between the two trees — --fresh refuses to. The pre-publish
 * gate is `db --fresh`. See tests/lib/gate.php.
 *
 * tier and env are separate axes: tier (safe|db|test-db|live|deploy) is blast radius
 * and drives which batch runs; env (any|prod-verify|dev-only) is where a test
 * may execute. dev-only tests are skipped (locked) when the `debug` setting is
 * off. prod-verify and live tests are never part of a batch run — each is run
 * explicitly by naming its tier or filtering to it.
 *
 * When a run selects both test-db suites and anything else, the test-db suites
 * run as one serial lane alongside the main batch: their writes all go through
 * DbConnector::set_test_mode() to the copied test database, so the two lanes
 * share nothing that is written (harness_finish() enforces the switch — a
 * test-db suite that never enters test mode fails its own run). The suites stay
 * serial INSIDE the lane; two of them concurrently would race on the copy.
 * --serial forces the fully serial order, for debugging and as the fallback.
 */

if (php_sapi_name() !== 'cli') {
	echo "tests/run.php is the CLI runner. The web dashboard is at /tests/.\n";
	exit(1);
}

require_once(__DIR__ . '/lib/harness.php');    // parser + Globalvars, no side effects until harness_boot()
require_once(__DIR__ . '/lib/discovery.php');  // harness_discover(), harness_rel()
require_once(__DIR__ . '/lib/batches.php');    // harness_split_batches(): the pool, the lane, the serial batch, the suites that run alone
require_once(__DIR__ . '/lib/coverage.php');   // coverage map + --changed selection
require_once(__DIR__ . '/lib/gate.php');       // the lock, run records, result reuse
require_once(__DIR__ . '/lib/php_warnings.php'); // warnings the site logs during the run
require_once(__DIR__ . '/lib/undefined_variables.php'); // undefvar_psalm_bin() for the psalm need

// Every suite this run starts, and the lane worker, inherit the mark the git
// guard hooks look for (tests/lib/repo_guard.php).
repo_guard_mark(null);

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------
$args = array_slice($argv, 1);
$want_json = in_array('--json', $args, true);
$want_list = in_array('--list', $args, true);
$want_serial = in_array('--serial', $args, true);
$changed_mode = false;   // --changed: run only the suites the edited files can reach
$changed_ref = '';       // --changed=<ref>: also everything different from <ref>
$filter = '';
$only = '';                  // exact repo-relative path — run just this one declared test
$tier_arg = 'safe';
$timeout_override = null;     // --timeout= overrides every test's declared timeout
$want_fresh = false;          // --fresh: run everything selected, borrow no result
$no_wait = false;             // --no-wait: exit 3 when the gate is held instead of waiting
foreach ($args as $a) {
	if ($a === '--fresh') { $want_fresh = true; continue; }
	if ($a === '--no-wait') { $no_wait = true; continue; }
	if (strpos($a, '--filter=') === 0)  { $filter = substr($a, strlen('--filter=')); continue; }
	if (strpos($a, '--only=') === 0)    { $only = substr($a, strlen('--only=')); continue; }
	if (strpos($a, '--timeout=') === 0) { $timeout_override = max(1, (int)substr($a, strlen('--timeout='))); continue; }
	if ($a === '--changed') { $changed_mode = true; continue; }
	if (strpos($a, '--changed=') === 0) { $changed_mode = true; $changed_ref = substr($a, strlen('--changed=')); continue; }
	if ($a === '--json' || $a === '--list' || $a === '--serial' || $a === '--lane-worker') continue;
	if ($a === '--help' || $a === '-h') { fwrite(STDOUT, runner_usage()); exit(0); }
	// The child a root runner starts as the web user to ask one need whose
	// answer is a plugin's (runner_plugin_need()). Exit 0: met. Run by hand
	// as root it asks its own child the same way.
	if (strpos($a, '--need=') === 0) { exit(runner_plugin_need(substr($a, strlen('--need='))) ? 0 : 1); }
	if (strpos($a, '-') === 0) {
		// An option nobody declared is a typo. A typo must not quietly run the
		// safe tier; it is refused the way an unknown tier is.
		fwrite(STDERR, "Unknown option '$a'.\n\n" . runner_usage());
		exit(2);
	}
	$tier_arg = $a; // first bare positional is the tier
}

/** The one-screen usage text: --help prints it, an unknown option or tier prints it after the complaint. */
function runner_usage(): string {
	return "Usage: php tests/run.php [tier] [options]\n"
		. "\n"
		. "Tiers: safe (default) | db (safe + db + test-db, the pre-deploy gate) | test-db | live | deploy\n"
		. "\n"
		. "Options:\n"
		. "  --filter=TEXT    narrow by name or path substring\n"
		. "  --only=PATH      run just this one declared test, by repo-relative path\n"
		. "  --changed[=REF]  only the suites the edited files can reach (not for live or deploy)\n"
		. "  --fresh          run every selected suite; borrow no earlier result\n"
		. "  --no-wait        exit 3 at once if another run holds the gate or the test database\n"
		. "  --serial         disable the test-db lane overlap\n"
		. "  --timeout=SECS   override every test's declared timeout\n"
		. "  --json           emit the aggregate JSON contract\n"
		. "  --list           list discovered tests, run nothing\n"
		. "  --help, -h       this text\n";
}

$valid_tiers = array('safe', 'db', 'test-db', 'live', 'deploy');
// --changed narrows a DEVELOPMENT run by what is edited. live has real external
// effects and is always an explicit, complete choice; deploy runs on nodes with
// no repository. Neither may be silently narrowed, so both refuse.
if ($changed_mode && ($tier_arg === 'live' || $tier_arg === 'deploy')) {
	fwrite(STDERR, "--changed does not apply to the '$tier_arg' tier.\n");
	exit(2);
}
if ($changed_mode && $only !== '') {
	fwrite(STDERR, "--changed and --only conflict: --only already names the exact test to run.\n");
	exit(2);
}
if (!in_array($tier_arg, $valid_tiers, true)) {
	fwrite(STDERR, "Unknown tier '$tier_arg'. Use one of: " . implode(', ', $valid_tiers) . "\n\n" . runner_usage());
	exit(2);
}

// Only `deploy` may run as root. The development tiers exercise installers,
// sysadmin tools and system commands inside sandboxes that hold ONLY for an
// unprivileged user — a gate that proves "the installer stops at its root check"
// proves it by running the installer. As root that check passes and the
// installer runs for real: on 2026-09-02 a safe-tier run under the root job
// queue switched this box's agent off, replaced its binary and stopped its
// service, killing the publish that had started it. Nothing said so until the
// job died with "signal: terminated". This is the thing that says so.
$euid = function_exists('posix_geteuid') ? posix_geteuid() : (int)trim((string)shell_exec('id -u'));
if ($euid === 0 && $tier_arg !== 'deploy') {
	fwrite(STDERR, "Refusing to run the '$tier_arg' tier as root. Only the deploy tier is built to run as root;\n"
		. "the development tiers run installers and system tools inside sandboxes that root walks straight through.\n"
		. "Run this as the site's user instead.\n");
	exit(2);
}

// Which tiers a batch request includes. safe ⊂ db ⊂ test-db are cumulative, so
// the pre-deploy gate covers the model suite too; asking for test-db alone still
// runs just that tier. live never pulls in the others — it has real external
// effects and is always an explicit choice.
//
// test-db suites declare needs:[test-db], so an install without the database
// copy skips them rather than failing the gate.
//
// `deploy` stands apart from all of them and pulls in nothing. The others are
// development gates: they run in a checkout and are free to assert things about
// one — the full first-party plugin set, the components manifest, the layout of
// maintenance_scripts. A deployed site legitimately has none of that, so those
// assertions are not failures there, they are category errors. `deploy` asks the
// only question that means anything on a node: does the code that just landed
// actually run on this machine. It is what upgrade.php runs after a swap, and a
// failure there rolls the deploy back — so nothing in it may assume a
// repository, a network, or a plugin it did not find.
$tiers_to_run = array(
	'safe'    => array('safe'),
	'db'      => array('safe', 'db', 'test-db'),
	'test-db' => array('test-db'),
	'live'    => array('live'),
	'deploy'  => array('deploy'),
);
$selected_tiers = $tiers_to_run[$tier_arg];

$debug_on = (bool)Globalvars::get_instance()->get_setting('debug');
$ROOT = dirname(__DIR__); // public_html

// ---------------------------------------------------------------------------
// Lane worker mode (internal — spawned by the overlapped gate, not by hand).
// Runs the test records received as a JSON array on stdin serially, each in its
// own subprocess exactly as a serial run would, and emits one sentinel-prefixed
// JSON result line per suite as it completes. Selection, env gating, and needs
// gating already happened in the parent; the records arrive pre-gated with an
// `_timeout` the parent resolved.
// ---------------------------------------------------------------------------
const JOINERY_LANE_SENTINEL = '::JOINERY-LANE-RESULT::';
/** How many `parallel: true` suites run at once. The box has four cores; one is the lane's. */
const PARALLEL_WIDTH = 3;
if (in_array('--lane-worker', $args, true)) {
	$payload = json_decode((string)stream_get_contents(STDIN), true);
	if (!is_array($payload)) {
		fwrite(STDERR, "lane worker: expected a JSON array of test records on stdin\n");
		exit(2);
	}
	foreach ($payload as $d) {
		$r = run_one($d, $ROOT, (int)$d['_timeout']);
		fwrite(STDOUT, JOINERY_LANE_SENTINEL . json_encode($r) . "\n");
		fflush(STDOUT);
	}
	exit(0);
}

/**
 * Return the subset of a test's declared `needs` that are definitively
 * unavailable in this environment, so the runner can report a legible SKIP
 * instead of a hard failure (macmini powered down) or a false green (a gate
 * that passes by absence of its runtime).
 *
 * Fails SAFE toward running: a need we don't recognize, or whose probe cannot
 * reach a verdict, is treated as MET — we never skip a test for a reason we
 * can't stand behind. Probe results are cached (the ssh probe is not free).
 */
function harness_unmet_needs(array $needs) {
	static $cache = array();
	$settings = Globalvars::get_instance();
	$unmet = array();
	foreach ($needs as $need) {
		if (!array_key_exists($need, $cache)) {
			switch ($need) {
				case 'node':
					$cache[$need] = trim((string)shell_exec('command -v node 2>/dev/null')) !== '';
					break;
				case 'curl':
					$cache[$need] = trim((string)shell_exec('command -v curl 2>/dev/null')) !== '';
					break;
				case 'chrome':
					// Headless Chrome drives the browser-side fixtures (the
					// editor). A box without it skips those suites and says so.
					$cache[$need] = trim((string)shell_exec('command -v google-chrome 2>/dev/null')) !== '';
					break;
				case 'rust':
					// rustup installs per-user without touching PATH for other
					// accounts (the web dashboard runs as a different user than
					// the CLI), so probe the default rustup location too.
					$home = (string)getenv('HOME');
					$cache[$need] = trim((string)shell_exec('command -v cargo 2>/dev/null')) !== ''
						|| ($home !== '' && is_executable($home . '/.cargo/bin/cargo'))
						|| is_executable('/home/user1/.cargo/bin/cargo');
					break;
				case 'macmini':
					$rc = 1; @exec('ssh -o ConnectTimeout=5 -o BatchMode=yes macmini true 2>/dev/null', $o, $rc);
					$cache[$need] = ($rc === 0);
					break;
				case 'stripe-test-keys':
					$cache[$need] = trim((string)$settings->get_setting('stripe_api_key_test')) !== '';
					break;
				case 'mailgun':
					$cache[$need] = trim((string)$settings->get_setting('mailgun_api_key')) !== '';
					break;
				case 'b2':
					// A file store on Backblaze to run against: its target row.
					$store = CloudStorageDriverFactory::currentTarget();
					$cache[$need] = $store !== null && $store->get('bkt_provider') === 'b2';
					break;
				case 'root':
					// The suite does root's own work (it drops to the web user
					// itself to ask what the pool can do). Every other suite of
					// a root run is started as the web user (run_one_start()).
					$cache[$need] = runner_is_root();
					break;
				case 'host-converger':
					// The root actor. Without one, a root request is never
					// carried out and the read-only tree gate would fail on a
					// box that is simply missing its timer, which is a
					// different problem with a different fix.
					// A release staging site (setup_release_staging.sh) is
					// not one a converger maintains: publish fills it, and
					// its tree and vhost are not a site install's.
					$facts = HostConvergerNotice::facts();
					$cache[$need] = !empty($facts['installed'])
						&& !is_file(PathHelper::getSiteRoot() . '/config/release_staging');
					break;
				case 'parser-jail':
					// The launcher is installed by root (install_parser_jail.sh);
					// a checkout without it skips the jail gate rather than
					// failing it, and says so.
					$cache[$need] = DocumentText::jailAvailable();
					break;
				case 'unseal-daemon':
					// Installed by root (install_unseal_daemon.sh), which leaves
					// the install record; a box without it skips the daemon's
					// gate rather than failing it.
					$cache[$need] = UnsealDaemon::installRecord() !== null;
					break;
				case 'test-db':
					// The test-database copy is provisioned per install (see
					// /admin/admin_test_database), so a checkout without one must
					// skip rather than fail. Probe the connection itself; a
					// configured-but-absent database is exactly the case a
					// settings-only check would miss.
					$name = trim((string)$settings->get_setting('dbname_test'));
					if ($name === '') { $cache[$need] = false; break; }
					try {
						new PDO(
							'pgsql:host=localhost port=5432 dbname=' . $name,
							$settings->get_setting('dbusername_test'),
							$settings->get_setting('dbpassword_test')
						);
						$cache[$need] = true;
					} catch (\Throwable $e) {
						$cache[$need] = false;
					}
					break;
				case 'test-cloud':
					// A test cloud account to make throwaway servers in, as
					// test_server.php finds it, and sshpass to reach them
					// with their root passwords.
					$cache[$need] = runner_plugin_need($need)
						&& trim((string)shell_exec('command -v sshpass 2>/dev/null')) !== '';
					break;
				case 'psalm':
					// Psalm is a developer tool outside the repository
					// (tests/lib/undefined_variables.php says where it is found).
					$cache[$need] = undefvar_psalm_bin() !== null;
					break;
				case 'agent-source':
					// The agent's Go source, which lives outside the repository.
					$cache[$need] = runner_plugin_need($need);
					break;
				default:
					$cache[$need] = true; // unrecognized need → assume met (never skip blindly)
			}
		}
		if (!$cache[$need]) $unmet[] = $need;
	}
	return $unmet;
}

// ---------------------------------------------------------------------------
// Discovery (shared with the dashboard + API action via lib/discovery.php)
// ---------------------------------------------------------------------------
$discovered = harness_discover($ROOT);
$declared = $discovered['declared'];     // [{path, meta}]
$undeclared = $discovered['undeclared']; // paths that look like tests but carry no header

// ---------------------------------------------------------------------------
// --list
// ---------------------------------------------------------------------------
if ($want_list) {
	if ($want_json) {
		echo json_encode(array(
			'declared' => array_map(function ($d) use ($ROOT) {
				return array('path' => harness_rel($d['path'], $ROOT)) + $d['meta'];
			}, $declared),
			'undeclared' => array_map(function ($p) use ($ROOT) { return harness_rel($p, $ROOT); }, $undeclared),
		), JSON_PRETTY_PRINT) . "\n";
		exit(0);
	}
	echo "Discovered tests (" . count($declared) . " declared, " . count($undeclared) . " undeclared):\n\n";
	$by_tier = array();
	foreach ($declared as $d) $by_tier[$d['meta']['tier']][] = $d;
	foreach ($valid_tiers as $t) {
		if (empty($by_tier[$t])) continue;
		echo "[$t]\n";
		foreach ($by_tier[$t] as $d) {
			$needs = $d['meta']['needs'] ? ' needs=' . implode(',', $d['meta']['needs']) : '';
			echo sprintf("  %-28s %-12s %s%s\n", $d['meta']['name'], 'env=' . $d['meta']['env'], harness_rel($d['path'], $ROOT), $needs);
		}
	}
	if ($undeclared) {
		echo "\n[undeclared — no @joinery-test header]\n";
		foreach ($undeclared as $p) echo "  " . harness_rel($p, $ROOT) . "\n";
	}
	exit(0);
}


// ---------------------------------------------------------------------------
// Select + run
// ---------------------------------------------------------------------------
$to_run = array();
$skipped_env = array();   // [{path, meta, reason}]
$skipped_needs = array(); // [{path, meta, reason}]
foreach ($declared as $d) {
	// --only selects one exact test by repo-relative path, ignoring tier batching
	// (but still subject to the env gate below). Otherwise filter by tier + substring.
	if ($only !== '') {
		if (harness_rel($d['path'], $ROOT) !== $only) continue;
	} else {
		if (!in_array($d['meta']['tier'], $selected_tiers, true)) continue;
		// Match the name or the REPO-RELATIVE path — not the absolute path, whose
		// install-prefix segments (html, joinerytest) would match every test.
		if ($filter !== '' && stripos($d['meta']['name'], $filter) === false
			&& stripos(harness_rel($d['path'], $ROOT), $filter) === false) continue;
	}

	// env gate (pre-spawn): dev-only tests refuse to run when debug is off.
	if ($d['meta']['env'] === 'dev-only' && !$debug_on) {
		$skipped_env[] = $d + array('reason' => "dev-only, but 'debug' setting is off (production)");
		continue;
	}

	// needs gate: an unmet dependency (macmini off, node absent, missing creds)
	// is a SKIP with a reason — not a hard failure, and not a silent pass.
	$unmet = harness_unmet_needs($d['meta']['needs'] ?? array());
	if ($unmet) {
		$skipped_needs[] = $d + array('reason' => 'unmet needs: ' . implode(', ', $unmet));
		continue;
	}
	$to_run[] = $d;
}

// --changed: intersect the batch with what the edited files can reach. The
// coverage map records each suite's reach (see tests/lib/coverage.php); a
// suite the map has never seen runs unconditionally, so a stale or missing
// map can only widen a run, never narrow it wrongly. Uncovered is computed
// against the WHOLE estate, so a file whose suite lives in another tier is
// not misreported as unreached.
$selection = null;
if ($changed_mode) {
	$changed = coverage_changed_files(dirname($ROOT), $changed_ref);
	if ($changed === null) {
		fwrite(STDERR, "--changed needs git and a repository"
			. ($changed_ref !== '' ? " (and '$changed_ref' must be a resolvable ref)" : '') . ".\n");
		exit(2);
	}
	// An edit that only touches comments and layout runs the same code; one
	// inside function bodies reaches only the suites that ran them.
	$code_unchanged = coverage_changed_code_unchanged(dirname($ROOT), $changed, $changed_ref);
	$fn_changes = coverage_changed_function_changes(dirname($ROOT), $changed, $code_unchanged, $changed_ref);
	$map = coverage_map_with_functions(coverage_map_load($ROOT), $fn_changes, $ROOT);
	$as_sel = function ($d) use ($ROOT) {
		return array('path' => 'public_html/' . harness_rel($d['path'], $ROOT), 'meta' => $d['meta']);
	};
	$sel = coverage_select(array_map($as_sel, $to_run), $map, $changed, $code_unchanged, $fn_changes);
	$sel_estate = coverage_select(array_map($as_sel, $declared), $map, $changed, $code_unchanged, $fn_changes);
	if ($sel['run_all'] === '') {
		$kept = array();
		foreach ($to_run as $d) {
			$key = 'public_html/' . harness_rel($d['path'], $ROOT);
			if (isset($sel['selected'][$key])) {
				$d['_selected_because'] = $sel['selected'][$key];
				$kept[] = $d;
			}
		}
		$to_run = $kept;
	}
	$selection = array(
		'mode' => 'changed', 'ref' => $changed_ref, 'changed' => $changed,
		'comment_only' => array_keys($code_unchanged),
		'run_all' => $sel['run_all'], 'selected' => count($to_run),
		'uncovered' => $sel_estate['uncovered'],
	);
	if (!$want_json) {
		echo 'Changed: ' . count($changed) . ' file' . (count($changed) === 1 ? '' : 's')
			. ' -> ' . count($to_run) . " {$tier_arg}-batch suite" . (count($to_run) === 1 ? '' : 's') . " selected"
			. ' (map: ' . count($map) . " entries)\n";
		if ($code_unchanged) {
			echo '  ' . count($code_unchanged) . ' of them change only comments and layout: '
				. implode(', ', array_slice(array_map('basename', array_keys($code_unchanged)), 0, 5))
				. (count($code_unchanged) > 5 ? ', ...' : '') . "\n";
		}
		if ($sel['run_all'] !== '') echo '  running EVERYTHING: ' . $sel['run_all'] . "\n";
		$shown = 0;
		foreach ($to_run as $d) {
			if (empty($d['_selected_because'])) continue;
			if (++$shown > 20) { echo "  ... and " . (count($to_run) - 20) . " more\n"; break; }
			echo '  ' . sprintf('%-28s', $d['meta']['name']) . ' ' . $d['_selected_because'] . "\n";
		}
		if ($selection['uncovered']) {
			echo "Uncovered - no suite in the estate reaches these:\n";
			foreach ($selection['uncovered'] as $u) echo "  $u\n";
		}
	}
	// Selecting nothing is a legitimate green - a docs-only change - not the
	// typo the zero-match guard below exists to catch.
	if (count($to_run) === 0) {
		if ($want_json) {
			echo json_encode(array('selection' => $selection, 'totals' => array(
				'tests' => 0, 'tests_passed' => 0, 'tests_failed' => 0,
				'checks_passed' => 0, 'checks_failed' => 0, 'checks_skipped' => 0,
			), 'results' => array())) . "\n";
		} else {
			echo "Nothing the edited files reach is in this batch. Green by scope.\n";
		}
		exit(0);
	}
}

// A run that matched ZERO declared tests is almost always a mistake (a --filter
// or --only typo, or a tier name with no tests) — and as the pre-deploy gate and
// CI entry point, silently reporting PASS for "nothing ran" is a real hazard.
// Fail closed. The exception is a batch on production where the selection DID
// match tests but the env gate locked them all (dev-only on prod): that is the
// legitimate "nothing to run here" case, so we key on the pre-gate match count.
$selection_matched = count($to_run) + count($skipped_env) + count($skipped_needs);
if ($selection_matched === 0) {
	$why = $only !== '' ? "--only='$only' matched no declared test"
		: ($filter !== '' ? "tier '$tier_arg' with --filter='$filter' matched no declared test"
			: "tier '$tier_arg' has no declared tests");
	if ($want_json) {
		echo json_encode(array(
			'tier_requested' => $tier_arg, 'tiers_run' => $selected_tiers, 'filter' => $filter,
			'error' => 'no_tests_matched', 'message' => $why,
			'totals' => array('tests' => 0, 'tests_passed' => 0, 'tests_failed' => 0,
				'checks_passed' => 0, 'checks_failed' => 0, 'checks_skipped' => 0),
			'results' => array(),
		)) . "\n";
	} else {
		fwrite(STDERR, "\nERROR: $why.\n"
			. "Nothing was executed. If this was intentional, check the tier/filter/only arguments.\n");
	}
	exit(2);
}

// ---------------------------------------------------------------------------
// The gate: one run at a time per box, a record of what this run tests, and
// results borrowed from earlier runs (tests/lib/gate.php).
// ---------------------------------------------------------------------------
$gate_dir = gate_dir($ROOT, $debug_on);
gate_prune($gate_dir);
$SITE_ROOT = dirname($ROOT);
$my_tree = $tier_arg === 'deploy' ? null : gate_tree_id($SITE_ROOT);
$reused = array();      // rel path => a result borrowed from an earlier run
$reuse_runs = array();  // run_id => how many results came from it
$reuse_why = array();   // rel path => why the newest record that had it was refused
$take_reuse = function () use (&$to_run, &$reused, &$reuse_runs, &$reuse_why, $gate_dir, $my_tree, $SITE_ROOT, $ROOT, $debug_on, $want_fresh) {
	if ($want_fresh || $my_tree === null || !$to_run) return;
	$plan = gate_reuse_plan($to_run, gate_records_load($gate_dir), $my_tree, $SITE_ROOT, $ROOT, $debug_on, $reuse_why);
	if (!$plan) return;
	$kept = array();
	foreach ($to_run as $d) {
		$rel = harness_rel($d['path'], $ROOT);
		if (!isset($plan[$rel])) { $kept[] = $d; continue; }
		$reused[$rel] = $plan[$rel];
		$from = $plan[$rel]['reused_from']['run_id'];
		$reuse_runs[$from] = ($reuse_runs[$from] ?? 0) + 1;
	}
	$to_run = $kept;
};
$take_reuse();

// Low priority: the sessions on the box win the CPU and the gate takes what
// is left, which on a quiet box is everything. Every suite subprocess, the
// lane worker and any compiler they start inherit it. Postgres is untouched.
if ($tier_arg !== 'deploy' && function_exists('proc_nice')) @proc_nice(10);

$gate_cutoff = gate_cutoff($debug_on);
$gate_fh = null;
$gate_held = false;
$gate_waited_s = 0;
if ($tier_arg !== 'deploy' && count($to_run) > $gate_cutoff) {
	$gate_fh = gate_lock_open($gate_dir);
	if ($gate_fh === null) {
		if (!$want_json) echo "Gate directory $gate_dir is not writable; running without the lock.\n";
	} elseif (gate_try_lock($gate_fh)) {
		$gate_held = true;
	} else {
		$holder = gate_holder_read($gate_dir);
		$who = $holder ? gate_holder_describe($holder) : 'another run';
		if ($no_wait) {
			$msg = "Gate held by $who" . ($holder ? ' (' . gate_holder_summary($holder) . ')' : '') . '; --no-wait, so not waiting.';
			if ($want_json) echo json_encode(array('error' => 'gate_held', 'message' => $msg, 'holder' => $holder)) . "\n";
			else fwrite(STDERR, $msg . "\n");
			exit(GATE_EXIT_HELD);
		}
		if (!$want_json) {
			echo "Gate held by $who" . ($holder ? ': ' . gate_holder_summary($holder) : '')
				. '. Waiting (' . count($to_run) . ' suite' . (count($to_run) === 1 ? '' : 's') . " to run, more than the cutoff of $gate_cutoff)...\n";
		}
		$t0 = time(); $last = $t0;
		while (!gate_try_lock($gate_fh)) {
			usleep(500000);
			if (!$want_json && time() - $last >= GATE_WAIT_PROGRESS_S) {
				$last = time();
				$holder = gate_holder_read($gate_dir);
				echo '  still waiting (' . gate_fmt_duration(time() - $t0) . ')'
					. ($holder ? ': ' . gate_holder_summary($holder) : '') . "\n";
			}
		}
		$gate_held = true;
		$gate_waited_s = time() - $t0;
		if (!$want_json) echo 'Gate acquired after ' . gate_fmt_duration($gate_waited_s) . ".\n";
		// The holder's results are all in now; take the ones that apply here.
		$take_reuse();
	}
}

// The test database is a COPY of live, so it goes stale the moment
// update_database adds a table or column - and then every suite on it fails
// with "column does not exist" noise until someone refreshes it by hand
// (which is how the gate stayed red for a day on 2026-08-30 over a column
// added that morning). The copy is disposable by design, so when this run is
// about to use it (the test-db lane, and any suite of another tier that
// switches to it) and it is behind, rebuild it here: structure + reference
// tables, ~seconds, atomic rename. Failure to refresh is reported and the
// suites then fail with the real drift errors. gate_test_db_hold() keeps two
// runs from rebuilding it at once, or one from replacing it under another.
$test_db_refresh = '';
$uses_test_db = false;
foreach ($to_run as $d) {
	if ($d['meta']['tier'] === 'test-db' || preg_match('/\b(?:harness_test_mode|set_test_mode)\s*\(/', (string)file_get_contents($d['path']))) {
		$uses_test_db = true;
		break;
	}
}
if ($uses_test_db && $debug_on) {
	try {
		$test_db_hold = gate_test_db_hold($gate_dir, function () {
			TestDatabaseHelper::clearCache();
			return TestDatabaseHelper::isInSync();
		}, function () {
			$r = TestDatabaseHelper::copy(TestDatabaseHelper::MODE_STRUCTURE);
			return $r['success']
				? 'test database was behind live - refreshed (structure copy) before the suites that use it ran'
				: 'test database is behind live and the refresh FAILED: ' . $r['message'];
		}, function ($line) use ($want_json) {
			if (!$want_json) echo $line . "\n";
		}, $no_wait);
		$test_db_refresh = $test_db_hold['note'];
		if ($test_db_hold['held'] !== null) {
			$msg = 'Test database held: ' . $test_db_hold['held'] . ' --no-wait, so not waiting.';
			if ($want_json) echo json_encode(array('error' => 'test_db_held', 'message' => $msg)) . "\n";
			else fwrite(STDERR, $msg . "\n");
			exit(GATE_EXIT_HELD);
		}
	} catch (\Throwable $e) {
		$test_db_refresh = 'test database sync check failed: ' . $e->getMessage();
	}
	if ($test_db_refresh !== '' && !$want_json) echo $test_db_refresh . "\n";
}

$run_info = array(
	'pid' => getmypid(), 'started' => gmdate('Y-m-d\TH:i:s\Z'), 'started_ts' => time(),
	'tier' => $tier_arg, 'args' => array_values(array_filter($args, function ($a) { return strpos($a, '--') === 0; })),
	'filter' => $filter, 'only' => $only, 'changed_mode' => $changed_mode,
	'selected' => count($to_run) + count($reused), 'tree' => $my_tree, 'debug_env' => $debug_on,
	'locked' => $gate_held,
) + gate_session_identity();
$run_id = gate_record_start($gate_dir, $run_info);
if ($gate_held) gate_holder_write($gate_dir, $run_info + array('run_id' => $run_id));

// The real repository as this run found it, with the guard hooks in place.
// Each PHP suite checks itself (harness_finish()); this pass also covers the
// shell gates, and is compared once every suite has ended.
$rg_root = $tier_arg === 'deploy' ? null : repo_guard_root();
$rg_setup = $rg_root !== null ? repo_guard_install_hooks($rg_root) : null;
$rg_before = $rg_root !== null ? repo_guard_snapshot($rg_root) : null;

// Where the site's error log ends: a warning a request raised during the run
// fails it (tests/lib/php_warnings.php). A deploy run is upgrade.php's.
$pw_mark = $tier_arg === 'deploy' ? null : php_warnings_mark();

// Every result lands here: into the aggregate and onto the run record, one
// line as it completes, which is what a waiting runner reads for progress.
$results = array();
$land = function (array $r) use (&$results, $gate_dir, $run_id) {
	if (!isset($r['reach_complete'])) $r['reach_complete'] = false;
	gate_record_append($gate_dir, $run_id, $r);
	$results[] = $r;
	return $r;
};
foreach ($reused as $rel => $r) {
	$land($r);
	if (!$want_json) print_human_line($r, $ROOT, 'reused: ' . substr($r['reused_from']['started'], 0, 16) . 'Z by ' . $r['reused_from']['holder']);
}

// The test-db suites form their own lane: every write they make goes through
// DbConnector::set_test_mode() to the copied test database, so they conflict
// with nothing the main batch touches. When a run selects both lanes, the
// test-db lane runs in one worker process (serially within itself) while the
// main batch runs here — the lane's wall clock hides inside the batch's.
// The needs probe already ran during selection, so an unrunnable lane
// (no test-db copy) was skipped above and never spawns a worker.
//
// An `alone: true` suite writes into the real tree, or walks all of it: it
// waits for the lane to be joined and runs last, with nothing of this run
// beside it (tests/lib/batches.php).
$batches = harness_split_batches($to_run, !$want_serial && $only === '');
$lane_tests = $batches['lane'];
$pool_tests = $batches['pool'];
$main_tests = $batches['serial'];
foreach ($batches['refused'] as $refused) {
	list($d, $note) = $refused;
	$r = array('name' => $d['meta']['name'], 'path' => harness_rel($d['path'], $ROOT),
		'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'], 'status' => 'fail',
		'stats' => array('total' => 0, 'passed' => 0, 'failed' => 1, 'skipped' => 0),
		'sections' => array(), 'duration_ms' => 0, 'exit' => 0, 'note' => $note);
	$land($r);
	if (!$want_json) print_human_line($r, $ROOT);
}
$pool_done = function ($r) use ($land, $ROOT, $want_json) {
	$land($r);
	if (!$want_json) print_human_line($r, $ROOT);
};

$run_serially = function (array $list, ?callable $after_each = null) use ($land, $ROOT, $want_json, $timeout_override) {
	foreach ($list as $d) {
		// A test uses its own declared timeout unless --timeout= overrides all tests.
		$effective_timeout = $timeout_override !== null ? $timeout_override : ($d['meta']['timeout'] ?? 180);
		$r = $land(run_one($d, $ROOT, $effective_timeout));
		if (!$want_json) print_human_line($r, $ROOT);
		if ($after_each) $after_each();
	}
};

if (!$lane_tests) {
	run_pool($pool_tests, $ROOT, $timeout_override, $pool_done, function () {});
	$run_serially($main_tests);
} else {
	$payload = array();
	foreach ($lane_tests as $d) {
		$d['_timeout'] = $timeout_override !== null ? $timeout_override : ($d['meta']['timeout'] ?? 180);
		$payload[] = $d;
	}

	// A lane file still in use is written to all run long; one untouched for
	// six hours belongs to a runner that was killed before it could unlink it.
	foreach (glob(sys_get_temp_dir() . '/joinery-lane-*') ?: array() as $stale) {
		if (is_file($stale) && time() - (int)@filemtime($stale) > 6 * 3600) { @unlink($stale); }
	}

	// The worker's stdout goes to a named file the parent tails through a
	// SEPARATE read handle. Sharing one handle would share the file offset with
	// the child's writes (proc_open dups the descriptor), and a parent read
	// mid-file could put the child's next write there too.
	$lane_path = tempnam(sys_get_temp_dir(), 'joinery-lane-');
	register_shutdown_function(function () use ($lane_path) { @unlink($lane_path); });
	$lane_wf = fopen($lane_path, 'wb');
	$lane_ef = tmpfile();
	$lane_proc = proc_open(
		escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --lane-worker',
		array(0 => array('pipe', 'r'), 1 => $lane_wf, 2 => $lane_ef),
		$lane_pipes, $ROOT
	);
	// @: a worker that dies before reading stdin closes the pipe; the crash is
	// already reported per-suite at join, so a broken-pipe warning adds nothing.
	@fwrite($lane_pipes[0], json_encode($payload));
	@fclose($lane_pipes[0]);

	$lane_state = array('rf' => fopen($lane_path, 'rb'), 'buf' => '');
	$lane_done = array(); // repo-relative path => true, for crash accounting
	$absorb = function ($records) use ($land, &$lane_done, $ROOT, $want_json) {
		foreach ($records as $r) {
			$lane_done[$r['path']] = true;
			$land($r);
			if (!$want_json) print_human_line($r, $ROOT, 'test-db');
		}
	};

	run_pool($pool_tests, $ROOT, $timeout_override, $pool_done, function () use (&$absorb, &$lane_state) {
		$absorb(lane_drain($lane_state));
	});
	$run_serially($main_tests, function () use (&$absorb, &$lane_state) {
		$absorb(lane_drain($lane_state)); // print lane completions as they land
	});

	$lane_exit = proc_close($lane_proc); // join: wait for the lane to finish
	$absorb(lane_drain($lane_state));
	fclose($lane_state['rf']);
	fclose($lane_wf);
	@unlink($lane_path);
	rewind($lane_ef);
	$lane_stderr = stream_get_contents($lane_ef);
	fclose($lane_ef);

	// A lane suite with no result record means the worker died before running
	// it — that is a failure of the gate, never a silent drop.
	foreach ($lane_tests as $d) {
		$rel = harness_rel($d['path'], $ROOT);
		if (isset($lane_done[$rel])) continue;
		$r = array(
			'name' => $d['meta']['name'], 'path' => $rel,
			'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
			'status' => 'fail',
			'stats' => array('total' => 0, 'passed' => 0, 'failed' => 1, 'skipped' => 0),
			'sections' => array(), 'duration_ms' => 0, 'exit' => $lane_exit,
			'note' => 'lane worker exited (code ' . $lane_exit . ') before this suite ran',
		);
		$tail = trim(substr((string)$lane_stderr, -400));
		if ($tail !== '') $r['output_tail'] = $tail;
		$land($r);
		if (!$want_json) print_human_line($r, $ROOT, 'test-db');
	}
}
$run_serially($batches['alone']);

/** Read any newly completed lane results from the worker's output file.
 *  Returns the decoded result records; parse state (read handle + partial-line
 *  buffer) lives in $st across calls. */
function lane_drain(&$st) {
	fseek($st['rf'], ftell($st['rf'])); // clear the sticky EOF flag so growth is visible
	$new = stream_get_contents($st['rf']);
	if ($new !== false && $new !== '') $st['buf'] .= $new;
	$records = array();
	while (($nl = strpos($st['buf'], "\n")) !== false) {
		$line = substr($st['buf'], 0, $nl);
		$st['buf'] = substr($st['buf'], $nl + 1);
		if (strpos($line, JOINERY_LANE_SENTINEL) !== 0) continue;
		$decoded = json_decode(substr($line, strlen(JOINERY_LANE_SENTINEL)), true);
		if (is_array($decoded)) $records[] = $decoded;
	}
	return $records;
}

/**
 * A compile cache shared by every suite in the run. Each suite is a fresh PHP
 * process, and with opcache off on the CLI each one compiled the platform from
 * source — about an eighth of a small suite's time. The cache lives on disk
 * beside the coverage map, is checked against every file's mtime on every
 * include (revalidate_freq=0), and never holds anything under the temp
 * directories or the site's cache/ (the generated class map), where PHP is
 * written and rewritten within the same second. Returns '' when the cache cannot be set up, so a suite simply
 * runs uncached.
 */
function opcache_flags($root) {
	static $flags = null;
	if ($flags !== null) return $flags;
	$flags = '';
	// The deploy tier runs as root on customer nodes during an upgrade; it
	// leaves nothing behind in their site cache, and gains nothing worth it.
	if (($GLOBALS['tier_arg'] ?? '') === 'deploy') return $flags;
	if (!extension_loaded('Zend OPcache')) return $flags;
	$dir = dirname($root) . '/cache/tests/opcache';
	if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return $flags;
	$blacklist = $dir . '/.blacklist';
	$lines = array_unique(array(rtrim(sys_get_temp_dir(), '/') . '/*', '/tmp/*', '/dev/shm/*',
		dirname($root) . '/cache/*'));
	if (@file_put_contents($blacklist, implode("\n", $lines) . "\n") === false) return $flags;
	$flags = '-d opcache.enable_cli=1 -d opcache.file_cache=' . escapeshellarg($dir)
		. ' -d opcache.file_cache_only=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=0'
		. ' -d opcache.blacklist_filename=' . escapeshellarg($blacklist) . ' ';
	return $flags;
}

/**
 * The function trace, prepended so it starts before the suite's first line
 * (tests/lib/function_trace.php). Only where xhprof is loaded; elsewhere a
 * suite reports files only and selects as files. The deploy tier is never
 * reused, so it is never traced.
 */
function function_trace_flags($root) {
	if (($GLOBALS['tier_arg'] ?? '') === 'deploy' || !extension_loaded('xhprof')) return '';
	return '-d auto_prepend_file=' . escapeshellarg($root . '/tests/lib/function_trace.php') . ' ';
}

/**
 * Run `parallel: true` suites PARALLEL_WIDTH at a time, handing each result to
 * $done as it lands. Only safe-tier suites may declare it, and the harness
 * makes their database session read-only, so a pooled suite that writes fails
 * on its own write rather than against a neighbour. $tick runs while the pool
 * waits, so the test-db lane's completions still print as they land.
 */
function run_pool(array $tests, $root, $timeout_override, callable $done, callable $tick) {
	$queue = $tests;
	$running = array();
	while ($queue || $running) {
		while ($queue && count($running) < PARALLEL_WIDTH) {
			$d = array_shift($queue);
			$t = $timeout_override !== null ? $timeout_override : ($d['meta']['timeout'] ?? 180);
			$running[] = run_one_start($d, $root, $t);
		}
		foreach ($running as $i => $h) {
			$st = proc_get_status($h['proc']);
			if ($st['running']) continue;
			unset($running[$i]);
			$done(run_one_finish($h, $st['exitcode']));
		}
		$tick();
		if ($running) usleep(20000);
	}
}

/** Run a single test in a subprocess and normalize it to a result record. A
 *  hung test is killed after $timeout_s (coreutils `timeout`, exit 124/137). */
function run_one($d, $root, $timeout_s) {
	return run_one_finish(run_one_start($d, $root, $timeout_s));
}

/**
 * The part of a need that a plugin's class answers, asked in this process.
 * An inactive plugin's class does not resolve, so the need is unmet there.
 */
function runner_plugin_need_here($need) {
	switch ($need) {
		case 'test-cloud':
			return class_exists('TestCloudCleanup') && TestCloudCleanup::accounts() !== array();
		case 'agent-source':
			return class_exists('AgentDistPublisher') && is_dir(AgentDistPublisher::sourcePath() . '/primitives');
	}
	return false;
}

/**
 * The same, for whoever runs the runner. A root runner resolves core's
 * classes alone (RootEntry), so every plugin class would look absent to it
 * and the need unmet: it asks a child started as the web user, the way it
 * starts a suite. Where that child cannot be started the need is unmet.
 */
function runner_plugin_need($need) {
	if (!runner_is_root()) {
		return runner_plugin_need_here($need);
	}
	$as = DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--need=' . $need),
		PathHelper::getIncludePath(''));
	if ($as['refused'] !== '') {
		return false;
	}
	$said = array();
	$rc = 1;
	exec($as['command'] . ' 2>/dev/null', $said, $rc);
	return $rc === 0;
}

/** Whether this runner is root. Only the deploy tier ever is. */
function runner_is_root() {
	return (function_exists('posix_geteuid') ? posix_geteuid() : (int)trim((string)shell_exec('id -u'))) === 0;
}

/**
 * The command that starts one suite, given the suite's own command line.
 *
 * A root runner (the deploy tier inside an upgrade or a publish) starts a
 * suite as the web user, with none of root's environment: a suite loads the
 * site, every active plugin's start-up file with it, and root runs no plugin
 * code. The one exception is a suite that declares `needs: [root]`. Where the
 * switch cannot be made the suite is not run as root: its command becomes one
 * that says why and fails.
 */
function runner_suite_command($d, $root, $command) {
	if (!runner_is_root() || in_array('root', $d['meta']['needs'] ?? array(), true)) {
		return 'exec ' . $command;
	}
	$as = DeploymentHelper::asWebUser($command, $root);
	if ($as['refused'] !== '') {
		return 'echo ' . escapeshellarg('Not run: ' . $as['refused']) . ' >&2; exit 1';
	}
	return $as['command'];
}

/** Start one suite's subprocess and return the handle run_one_finish() reads. */
function run_one_start($d, $root, $timeout_s) {
	$path = $d['path'];
	$is_sh = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'sh';
	// A suite runs as plain CLI PHP: the unlock windows live in RamStore, which
	// a CLI process uses as the web does, so nothing needs APCu turned on. The
	// suites that test APCu itself (the class map) start their own processes
	// with the flag they need.
	$inner = $is_sh
		? 'bash ' . escapeshellarg($path)
		: escapeshellarg(PHP_BINARY) . ' ' . opcache_flags($root) . function_trace_flags($root) . escapeshellarg($path) . ' --json';
	// -k 5s sends SIGKILL 5s after SIGTERM if the test ignores the term.
	//
	// The child starts with ONLY stdio open. This process inherits descriptors
	// from whatever invoked it and holds bookkeeping handles of its own (the
	// test-db lane's files), and PHP's proc_open passes every one of them to
	// the child - so without this, a test behaves differently in the gate than
	// run alone (a red gate over a green test, observed 2026-08-30 when leaked
	// fds >= 10 killed installer_contract's keepalive launcher). bash, not sh:
	// dash cannot express closing a two-digit descriptor.
	$closes = '';
	for ($fd = 3; $fd <= 31; $fd++) { $closes .= ' ' . $fd . '>&-'; }
	// The suite's name rides along, so a change the git guard refuses names it.
	$cmd = 'bash -c ' . escapeshellarg(
		'exec' . $closes . '; ' . runner_suite_command($d, $root,
			'env ' . REPO_GUARD_SUITE_ENV . '=' . escapeshellarg(preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string)$d['meta']['name']))
			. ' timeout -k 5s ' . (int)$timeout_s . 's ' . $inner));

	// Capture stdout/stderr to temp files, not pipes: a child that writes more
	// than the ~64KB pipe buffer to one stream before we drain it would deadlock.
	// With files the child never blocks, and proc_close() waits for exit.
	$out = tmpfile();
	$err = tmpfile();
	// stdin is /dev/null: a suite inherited the runner's (a terminal, or a
	// pipe that never closes), and anything in it that reads stdin, as an
	// engine stub does, waited out its own timeout on every call.
	$descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => $out, 2 => $err);
	$start = microtime(true);
	$proc = proc_open($cmd, $descriptors, $pipes, $root);
	return array('d' => $d, 'root' => $root, 'timeout_s' => $timeout_s, 'is_sh' => $is_sh,
		'proc' => $proc, 'out' => $out, 'err' => $err, 'start' => $start);
}

/**
 * Wait for a started suite and normalize it to a result record. $exit is the
 * code proc_get_status() already reported when a pool saw the process end:
 * PHP hands an exit code out once, so proc_close() would then answer -1.
 */
function run_one_finish(array $h, $exit = null) {
	$r = run_one_finish_raw($h, $exit);
	// Is this result a complete statement of what it depends on? Decided here,
	// where the suite's header is at hand, so a lane worker's results carry it too.
	$r['reach_complete'] = gate_reach_complete($r, $h['d']['meta']);
	return $r;
}

function run_one_finish_raw(array $h, $exit = null) {
	$d = $h['d']; $root = $h['root']; $timeout_s = $h['timeout_s']; $is_sh = $h['is_sh'];
	$path = $d['path']; $out = $h['out']; $err = $h['err'];
	$closed = proc_close($h['proc']);
	if ($exit === null) $exit = $closed;
	$ms = (int)round((microtime(true) - $h['start']) * 1000);
	rewind($out); $stdout = stream_get_contents($out); fclose($out);
	rewind($err); $stderr = stream_get_contents($err); fclose($err);

	// timeout(1) exits 124 (killed after grace) or 137 (SIGKILL) on expiry.
	if ($exit === 124 || $exit === 137) {
		return array(
			'name' => $d['meta']['name'], 'path' => harness_rel($path, $root),
			'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
			'status' => 'fail',
			'stats' => array('total' => 0, 'passed' => 0, 'failed' => 1, 'skipped' => 0),
			'sections' => array(), 'duration_ms' => $ms, 'exit' => $exit,
			'note' => "timed out after {$timeout_s}s (killed)",
			'files' => array(), 'covers' => $d['meta']['covers'] ?? array(),
		);
	}

	$contract = extract_contract($stdout);

	if ($contract && isset($contract['stats'])) {
		$failed = ($contract['stats']['failed'] > 0) || ($exit !== 0 && $exit !== 1);
		return array(
			'name' => $contract['name'], 'path' => harness_rel($path, $root),
			'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
			'status' => $failed ? 'fail' : 'pass',
			'stats' => $contract['stats'], 'sections' => $contract['sections'] ?? array(),
			'duration_ms' => $contract['duration_ms'] ?? $ms, 'exit' => $exit,
			'files' => $contract['files'] ?? array(), 'covers' => $d['meta']['covers'] ?? array(),
		) + (!empty($contract['web']) ? array('web' => true) : array()) + (!empty($contract['functions']) && is_array($contract['functions'])
			// Stored once per distinct set; the result carries its id.
			&& ($set = coverage_fnset_put($root, $contract['functions'])) !== ''
			? array('functions_set' => $set) : array());
	}

	// A declared .php test MUST emit a result contract. If it doesn't, it either
	// crashed or was never converted to the harness — always a failure, no matter
	// what it exited with (an unconverted test that prints "Failed" but exits 0
	// must not read as green). Shell gates carry no contract by design and keep
	// exit-code semantics — that is their contract.
	if ($is_sh) {
		$status = ($exit === 0) ? 'pass' : 'fail';
		$note = 'shell gate (exit-code only)' . ($exit !== 0 ? '; exit=' . $exit : '');
	} else {
		$status = 'fail';
		$note = 'no result contract emitted' . ($exit !== 0 ? '; exit=' . $exit : '');
		// A suite the root runner would not start says why on its first line.
		if (preg_match('/^Not run: [^\n]*/', ltrim($stderr), $nr)) {
			$note = $nr[0];
		}
	}
	$tail = trim(substr($stderr !== '' ? $stderr : $stdout, -400));
	// A shell gate names each failed check on a "FAIL:" line. Carried with the
	// result, so a failure says which check it was: a publish refused by a gate
	// once reported only "exit=1", and nothing recorded what had failed.
	$fail_lines = array();
	if ($is_sh && $status === 'fail') {
		foreach (preg_split('/\R/', $stdout) as $l) {
			if (preg_match('/^\s*FAIL:\s*(.+)$/', $l, $fm)) $fail_lines[] = trim($fm[1]);
			if (count($fail_lines) === 5) break;
		}
	}
	return array(
		'name' => $d['meta']['name'], 'path' => harness_rel($path, $root),
		'tier' => $d['meta']['tier'], 'env' => $d['meta']['env'],
		'status' => $status, 'stats' => $is_sh ? shell_gate_stats($stdout, $status)
			: array('total' => 0, 'passed' => 0, 'failed' => $status === 'fail' ? 1 : 0, 'skipped' => 0),
		'sections' => array(), 'duration_ms' => $ms, 'exit' => $exit,
		'note' => $note, 'output_tail' => $tail, 'fail_lines' => $fail_lines,
		'files' => array(), 'covers' => $d['meta']['covers'] ?? array(),
	);
}

/**
 * A shell gate's check counts, read from the "PASS:", "FAIL:" and "SKIP:" lines
 * its checks print. The exit code alone still decides pass or fail; the counts
 * are for the summary, where a gate of twenty checks once showed as none, and a
 * gate whose checks had stopped running looked the same as one that passed. A
 * gate that fails without naming a check counts as one failed check.
 */
function shell_gate_stats($stdout, $status) {
	$n = array('PASS' => 0, 'FAIL' => 0, 'SKIP' => 0);
	if (preg_match_all('/^\s*(PASS|FAIL|SKIP):/m', (string)$stdout, $m)) {
		foreach ($m[1] as $word) $n[$word]++;
	}
	if ($status === 'fail' && $n['FAIL'] === 0) $n['FAIL'] = 1;
	// A passing gate may print another script's FAIL line while proving it refuses.
	if ($status === 'pass') $n['FAIL'] = 0;
	return array('total' => $n['PASS'] + $n['FAIL'] + $n['SKIP'],
		'passed' => $n['PASS'], 'failed' => $n['FAIL'], 'skipped' => $n['SKIP']);
}

/** Pull the JSON contract from a subprocess's stdout via the sentinel. */
function extract_contract($stdout) {
	$pos = strrpos($stdout, JOINERY_RESULT_SENTINEL);
	if ($pos === false) return null;
	$json = substr($stdout, $pos + strlen(JOINERY_RESULT_SENTINEL));
	$nl = strpos($json, "\n");
	if ($nl !== false) $json = substr($json, 0, $nl);
	$decoded = json_decode(trim($json), true);
	return is_array($decoded) ? $decoded : null;
}

function print_human_line($r, $root, $tag = '') {
	$mark = $r['status'] === 'pass' ? 'PASS' : 'FAIL';
	$s = $r['stats'];
	$counts = $s['total'] > 0 ? "{$s['passed']}/{$s['total']}" . ($s['failed'] ? " ({$s['failed']} failed)" : '') : '—';
	// A skipped check is a proof that did not run; the line says so rather
	// than leaving it to the totals at the bottom.
	if (!empty($s['skipped'])) $counts .= " ({$s['skipped']} skipped)";
	$line = sprintf("  %-4s %-28s %-9s %6dms  %s", $mark, $r['name'], $counts, $r['duration_ms'], $r['path']);
	if ($tag !== '') $line .= "  [$tag]";
	echo $line . "\n";
	if ($r['status'] === 'fail' && !empty($r['note'])) echo "         ↳ " . $r['note'] . "\n";
	if ($r['status'] === 'fail') foreach ($r['fail_lines'] ?? array() as $fl) echo "         ✗ " . $fl . "\n";
	if ($r['status'] === 'fail' && !empty($r['sections'])) {
		foreach ($r['sections'] as $sec) foreach ($sec['checks'] as $c) {
			if (isset($c['passed']) && $c['passed'] === false) {
				echo "         ✗ " . $c['label'] . ($c['detail'] ? ' — ' . $c['detail'] : '') . "\n";
			}
		}
	}
}

// Record what each suite reached into the coverage map, whatever mode this run
// was in — every run refreshes the entries for the suites it ran. A borrowed
// result stays out: the map already holds exactly that reach from the run
// that produced it.
coverage_map_update(array_values(array_filter($results, function ($r) { return empty($r['reused_from']); })), $ROOT);
// Function sets live as long as a record could still name them.
coverage_fnsets_prune($ROOT, GATE_RECORD_TTL_S);

// The real repository, compared with how this run found it. A change a suite
// made fails the run as an entry of its own, saying what to put back; a
// branch that moved under the guard hooks is someone's commit, only noted.
$rg_notes = array();
if ($rg_before !== null) {
	$rg = repo_guard_changes($rg_root, $rg_before, repo_guard_snapshot($rg_root));
	$rg_notes = $rg['note'];
	foreach (array('kept_foreign' => 'a hook of the same name that is not the guard\'s was kept: ',
			'failed' => 'the guard hook could not be installed: ') as $k => $why) {
		foreach ($rg_setup[$k] ?? array() as $p) $rg_notes[] = $why . $p;
	}
	if ($rg['fail']) {
		$r = $land(array(
			'name' => 'repo_guard', 'path' => 'tests/lib/repo_guard.php', 'tier' => $tier_arg, 'env' => 'dev-only',
			'status' => 'fail', 'stats' => array('total' => count($rg['fail']), 'passed' => 0, 'failed' => count($rg['fail']), 'skipped' => 0),
			'duration_ms' => 0, 'note' => 'the real repository changed during this run', 'fail_lines' => $rg['fail'],
		));
		if (!$want_json) print_human_line($r, $ROOT);
	}
}

// What PHP wrote to the site's error log while the suites ran.
$pw = php_warnings_since($pw_mark);
if ($pw) {
	$r = $land(array(
		'name' => 'php_warnings', 'path' => 'tests/lib/php_warnings.php', 'tier' => $tier_arg, 'env' => 'dev-only',
		'status' => 'fail', 'stats' => array('total' => count($pw), 'passed' => 0, 'failed' => count($pw), 'skipped' => 0),
		'duration_ms' => 0, 'note' => 'the site logged PHP warnings during this run (logs/error.log)', 'fail_lines' => $pw,
	));
	if (!$want_json) print_human_line($r, $ROOT);
}

// ---------------------------------------------------------------------------
// Aggregate + report
// ---------------------------------------------------------------------------
$tests_total = count($results);
$tests_failed = count(array_filter($results, function ($r) { return $r['status'] === 'fail'; }));
$tests_passed = $tests_total - $tests_failed;
$checks_passed = array_sum(array_map(function ($r) { return $r['stats']['passed']; }, $results));
$checks_failed = array_sum(array_map(function ($r) { return $r['stats']['failed']; }, $results));
$checks_skipped = array_sum(array_map(function ($r) { return $r['stats']['skipped'] ?? 0; }, $results));
$totals = array(
	'tests' => $tests_total, 'tests_passed' => $tests_passed, 'tests_failed' => $tests_failed,
	'checks_passed' => $checks_passed, 'checks_failed' => $checks_failed, 'checks_skipped' => $checks_skipped,
);
$not_borrowed = array(); // refusal reason => suites it blocked, most first
foreach ($reuse_why as $rel => $w) $not_borrowed[$w] = ($not_borrowed[$w] ?? 0) + 1;
arsort($not_borrowed);
$reuse_summary = array('reused' => count($reused), 'ran' => $tests_total - count($reused),
	'from_runs' => $reuse_runs, 'not_borrowed' => $not_borrowed, 'fresh' => $want_fresh);
$gate_summary = array('locked' => $gate_held, 'waited_s' => $gate_waited_s, 'cutoff' => $gate_cutoff);
gate_record_finish($gate_dir, $run_id, array('totals' => $totals, 'reuse' => $reuse_summary, 'waited_s' => $gate_waited_s));
if ($gate_held) { gate_holder_clear($gate_dir); gate_unlock($gate_fh); }

if ($want_json) {
	echo json_encode(array(
		'run_id' => $run_id,
		'tree' => $my_tree,
		'reuse' => $reuse_summary,
		'gate' => $gate_summary,
		'tier_requested' => $tier_arg,
		'tiers_run' => $selected_tiers,
		'filter' => $filter,
		'debug_env' => $debug_on,
		'test_db_refresh' => $test_db_refresh,
		'selection' => $selection,
		'totals' => $totals,
		'repository_notes' => $rg_notes,
		'results' => $results,
		'skipped_env' => array_map(function ($s) use ($ROOT) {
			return array('name' => $s['meta']['name'], 'path' => harness_rel($s['path'], $ROOT), 'reason' => $s['reason']);
		}, $skipped_env),
		'skipped_needs' => array_map(function ($s) use ($ROOT) {
			return array('name' => $s['meta']['name'], 'path' => harness_rel($s['path'], $ROOT), 'reason' => $s['reason']);
		}, $skipped_needs),
		'undeclared' => array_map(function ($p) use ($ROOT) { return harness_rel($p, $ROOT); }, $undeclared),
	)) . "\n";
	exit($tests_failed > 0 ? 1 : 0);
}

echo "\n================================================================\n";
echo "Tier: $tier_arg" . ($filter ? " (filter: $filter)" : '') . "   Environment: " . ($debug_on ? 'dev (debug on)' : 'production (debug off)') . "\n";
echo "Tests: $tests_passed passed, $tests_failed failed of $tests_total   |   Checks: $checks_passed passed, $checks_failed failed" . ($checks_skipped ? ", $checks_skipped skipped" : '') . "\n";
if (count($reused) > 0) {
	echo 'Reused: ' . count($reused) . " of $tests_total results from " . count($reuse_runs) . ' earlier run' . (count($reuse_runs) === 1 ? '' : 's')
		. ' (' . implode(', ', array_keys($reuse_runs)) . '); ' . ($tests_total - count($reused)) . " run now\n";
} elseif (!$want_fresh && $tier_arg !== 'deploy' && $my_tree === null) {
	echo "Reuse: unavailable here (no repository tree id).\n";
}
// What blocked borrowing, most suites first. A gate that ran 332 suites
// fresh because one data class differed should say so in one line.
if ($not_borrowed) {
	$parts = array();
	foreach (array_slice($not_borrowed, 0, 3, true) as $w => $n) $parts[] = $n . ': ' . $w;
	$rest = count($not_borrowed) > 3 ? '; and ' . (count($not_borrowed) - 3) . ' other reason' . (count($not_borrowed) === 4 ? '' : 's') : '';
	echo 'Not borrowed: ' . implode('; ', $parts) . $rest . "\n";
}
foreach ($rg_notes as $n) echo 'Repository: ' . $n . "\n";
echo 'Run record: ' . $run_id . ($gate_held ? ' (held the gate' . ($gate_waited_s ? ', waited ' . gate_fmt_duration($gate_waited_s) : '') . ')' : ' (below the cutoff, no lock)') . "\n";

// Failures are named again at the end, not only where they occurred. A long
// run scrolls its failures far above the summary, and anything reading the
// runner through a pager or a tail sees the counts without ever learning which
// test produced them — which has already cost one investigation.
if ($tests_failed > 0) {
	echo "\nFailed:\n";
	foreach ($results as $r) {
		if ($r['status'] !== 'fail') continue;
		echo "  - " . $r['name'] . "  (" . $r['path'] . ")\n";
		if (!empty($r['note'])) echo "      ↳ " . $r['note'] . "\n";
		foreach ($r['fail_lines'] ?? array() as $fl) echo "      ✗ " . $fl . "\n";
	}
}

if ($skipped_env) {
	echo "\nSkipped (environment):\n";
	foreach ($skipped_env as $s) echo "  - " . $s['meta']['name'] . " (" . $s['reason'] . ")\n";
}
if ($skipped_needs) {
	echo "\nSkipped (unmet needs):\n";
	foreach ($skipped_needs as $s) echo "  - " . $s['meta']['name'] . " (" . $s['reason'] . ")\n";
}
if ($undeclared) {
	echo "\nUndeclared (no @joinery-test header — not run):\n";
	foreach ($undeclared as $p) echo "  - " . harness_rel($p, $ROOT) . "\n";
}
if ($tests_total === 0) echo "\n(no tests matched this tier/filter)\n";


echo "\n" . ($tests_failed > 0 ? "RESULT: FAIL" : "RESULT: PASS") . "\n";
exit($tests_failed > 0 ? 1 : 0);
