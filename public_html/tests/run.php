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
 *   php tests/run.php db --slow-weekly # the same, but a slow suite's pass of the last seven days that still holds stands
 *   php tests/run.php db --no-wait    # exit 3 at once if another run holds the gate or the test database
 *   php tests/run.php db --mine --slow # with the slow suites the change can reach
 *
 * A suite that says `slow: true` is left out of a scoped run (--changed, --mine)
 * unless the change names it, and the everyday ones share a budget of minutes
 * that a scoped run enforces. See tests/lib/everyday.php.
 *
 * One run at a time per box. A run selecting more than GATE_QUEUE_CUTOFF
 * suites takes the gate lock and holds it to its last result; a second such
 * run waits, naming the holder and its progress, and starts the moment the
 * lock frees. Smaller runs (a --only, a narrow --filter or --changed) never
 * queue. Every run leaves a record of the tree it tested and the files each
 * suite reached, and a later run borrows a suite's result when none of those
 * files differ between the two trees — --fresh refuses to, and --slow-weekly
 * borrows for slow suites alone. The night run and the pre-publish gate are
 * `db --slow-weekly` in a private copy. See tests/lib/gate.php.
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
 * serial INSIDE the lane; two of them concurrently would race on the copy. A
 * suite of another tier that switches to the copy runs once the lane has ended.
 * `parallel: true` suites run three at a time in a pool: the PHP ones before
 * the serial batch, the shell gates beside it (tests/lib/batches.php).
 * --serial forces the fully serial order, for debugging and as the fallback.
 */

if (php_sapi_name() !== 'cli') {
	echo "tests/run.php is the CLI runner. The web dashboard is at /tests/.\n";
	exit(1);
}

require_once(__DIR__ . '/lib/harness.php');    // parser + Globalvars, no side effects until harness_boot()
require_once(__DIR__ . '/lib/discovery.php');  // harness_discover(), harness_rel()
require_once(__DIR__ . '/lib/launch.php');     // run_one(): start one suite in its own process, read its result
require_once(__DIR__ . '/lib/batches.php');    // harness_split_batches(), run_batches(): the pool, the lane, the serial batch, the suites that run alone
require_once(__DIR__ . '/lib/coverage.php');   // coverage map + --changed selection
require_once(__DIR__ . '/lib/gate.php');       // the lock, run records, result reuse
require_once(__DIR__ . '/lib/private_copy.php'); // --mine and --copy: a run in a folder of its own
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
$copy_mode = '';              // --mine, --files or --copy: run in a private copy of the tree
$mine_named = array();        // --mine=PATH,...: files to test beside the ones the log says are mine; --files=PATH,...: only these
$want_fresh = false;          // --fresh: run everything selected, borrow no result
$slow_weekly = false;         // --slow-weekly: borrow for slow suites alone, a pass of the last seven days
$want_slow = false;           // --slow: a scoped run keeps every slow suite the change can reach
$no_wait = false;             // --no-wait: exit 3 when the gate is held instead of waiting
foreach ($args as $a) {
	if ($a === '--fresh') { $want_fresh = true; continue; }
	if ($a === '--slow-weekly') { $slow_weekly = true; continue; }
	if ($a === '--no-wait') { $no_wait = true; continue; }
	if ($a === '--slow') { $want_slow = true; continue; }
	if (strpos($a, '--filter=') === 0)  { $filter = substr($a, strlen('--filter=')); continue; }
	if (strpos($a, '--only=') === 0)    { $only = substr($a, strlen('--only=')); continue; }
	if (strpos($a, '--timeout=') === 0) { $timeout_override = max(1, (int)substr($a, strlen('--timeout='))); continue; }
	if ($a === '--changed') { $changed_mode = true; continue; }
	if ($a === '--mine' || strpos($a, '--mine=') === 0 || strpos($a, '--files=') === 0) {
		list($how, $paths) = explode('=', substr($a, 2), 2) + array('', '');
		$copy_mode = !in_array($copy_mode, array('', $how), true) ? 'both' : $how;
		$mine_named = array_merge($mine_named, array_filter(array_map('trim', explode(',', $paths)), 'strlen'));
		continue;
	}
	if ($a === '--copy' || $a === '--copy=HEAD') { $copy_mode = in_array($copy_mode, array('', 'copy', 'copy=HEAD'), true) ? substr($a, 2) : 'both'; continue; }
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
		. "  --mine[=PATHS]   test the last commit plus the files this session changed, in a private copy,\n"
		. "                   with the suites those files can reach (PATHS: more files, comma-separated)\n"
		. "  --files=PATHS    the same with only the files it names, whoever changed them: those of one commit\n"
		. "  --copy[=HEAD]    run in a private copy of the whole tree as it stands now, or of the last commit\n"
		. "  --slow           with --changed, --mine or --files: also the slow suites the files can reach\n"
		. "  --fresh          run every selected suite; borrow no earlier result\n"
		. "  --slow-weekly    the same, but a slow suite is not run again while a pass of the last seven days holds\n"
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

if ($want_fresh && $slow_weekly) {
	fwrite(STDERR, "--fresh and --slow-weekly conflict: --fresh borrows no pass, --slow-weekly those of slow suites.\n");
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

// --mine, --files and --copy: make the copy and go on as its runner. Returns only when
// that could not be done.
if ($copy_mode !== '') {
	if ($copy_mode === 'both' || $tier_arg === 'live' || $tier_arg === 'deploy' || (in_array($copy_mode, array('mine', 'files'), true) && ($changed_mode || $only !== ''))) {
		fwrite(STDERR, $copy_mode === 'both' ? "--mine, --files and --copy conflict: a copy holds your files, the ones you name, or all of them.\n"
			: ($tier_arg === 'live' || $tier_arg === 'deploy' ? "--$copy_mode does not apply to the '$tier_arg' tier.\n"
			: "--$copy_mode already chooses the suites, by the files it tests: leave out --changed and --only.\n"));
		exit(2);
	}
	exit(private_copy_run($ROOT, $copy_mode, $mine_named, array_values(array_filter($args, function ($a) {
		return $a !== '--copy' && $a !== '--copy=HEAD' && $a !== '--mine' && strpos($a, '--mine=') !== 0 && strpos($a, '--files=') !== 0;
	})), $debug_on, $want_json));
}
$shared_root = private_copy_shared_root($ROOT); // the real tree's public_html when this run is in a copy

// ---------------------------------------------------------------------------
// Lane worker mode (internal — spawned by the overlapped gate, not by hand).
// Runs the test records received as a JSON array on stdin serially, each in its
// own subprocess exactly as a serial run would, and emits one sentinel-prefixed
// JSON result line per suite as it completes. Selection, env gating, and needs
// gating already happened in the parent; the records arrive pre-gated with an
// `_timeout` the parent resolved.
// ---------------------------------------------------------------------------
const JOINERY_LANE_SENTINEL = '::JOINERY-LANE-RESULT::';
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
				case 'data-root-encryption':
					// The host's own encryption of its data root is offered to nobody
					// until this setting is on. A run that names the suite has it.
					$cache[$need] = (string)$settings->get_setting('data_root_encryption_offered') === '1';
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
$discovered = harness_discover($ROOT, $tier_arg === 'deploy');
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
			$needs = ($d['meta']['needs'] ? ' needs=' . implode(',', $d['meta']['needs']) : '') . ($d['meta']['slow'] ? ' slow' : '');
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
$collect = function () use (&$declared, &$to_run, &$skipped_env, &$skipped_needs, $only, $filter, $selected_tiers, $debug_on, $ROOT, $shared_root) {
	$to_run = $skipped_env = $skipped_needs = array();
	$map = $shared_root !== null ? coverage_map_load($ROOT) : array();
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
		// A feature that is not offered is tested when the run names its suite.
		$unmet = harness_unmet_needs(array_diff($d['meta']['needs'] ?? array(), $only !== '' ? array('data-root-encryption') : array()));
		if ($unmet) {
			$skipped_needs[] = $d + array('reason' => 'unmet needs: ' . implode(', ', $unmet));
			continue;
		}
		// In a private copy, a suite about the installed site runs from the real tree,
		// and one that asks for pages needs the copy's own web server.
		if ($shared_root !== null) {
			if (private_copy_in_place($d['meta'])) {
				if (is_file($shared_root . '/' . harness_rel($d['path'], $ROOT))) $d['_in_place'] = $shared_root;
			} elseif (private_copy_asks_web($d['meta'], $map['public_html/' . harness_rel($d['path'], $ROOT)] ?? array())) {
				$d['_web'] = true;
			}
		}
		$to_run[] = $d;
	}
};
$collect();

// --changed: intersect the batch with what the edited files can reach. The
// coverage map records each suite's reach (see tests/lib/coverage.php); a
// suite the map has never seen runs unconditionally, so a stale or missing
// map can only widen a run, never narrow it wrongly. Uncovered is computed
// against the WHOLE estate, so a file whose suite lives in another tier is
// not misreported as unreached.
$selection = null;
$my_agent = $tier_arg === 'deploy' ? null : gate_agent_id(private_copy_agent_source());
$select_changed = function () use (&$my_agent, &$to_run, &$selection, &$declared, $changed_ref, $ROOT, $tier_arg, $want_json, $want_slow, $filter) {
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
	$sel = coverage_select(array_map($as_sel, $to_run), $map, $changed, $code_unchanged, $fn_changes, coverage_fixture_readers($ROOT));
	$sel_estate = coverage_select(array_map($as_sel, $declared), $map, $changed, $code_unchanged, $fn_changes, coverage_fixture_readers($ROOT));
	if ($sel['run_all'] === '') {
		$sel['selected'] += coverage_select_agent(array_map($as_sel, $to_run), $map, $my_agent, $ROOT);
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
	// The slow ones wait for a run of a whole tier, unless this run asks for them.
	$slow_left = array();
	if (!$want_slow && $filter === '') list($to_run, $slow_left) = everyday_split($to_run, $changed, $code_unchanged, $ROOT);
	$only_slow = $slow_left && $sel['run_all'] === '' ? everyday_only_slow($declared, $changed, $code_unchanged, $map, $ROOT) : array();
	$selection = array(
		'mode' => 'changed', 'ref' => $changed_ref, 'changed' => $changed,
		'comment_only' => array_keys($code_unchanged),
		'run_all' => $sel['run_all'], 'selected' => count($to_run),
		'uncovered' => $sel_estate['uncovered'],
		'only_slow' => $only_slow,
		'slow_left_out' => array_map(function ($d) use ($ROOT) { return harness_rel($d['path'], $ROOT); }, $slow_left),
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
		if ($slow_left) {
			$names = array_map(function ($d) { return $d['meta']['name']; }, $slow_left);
			echo 'Slow suites it can reach, left for the night run and the one before a publish (--slow runs them now): '
				. count($names) . ': ' . implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ', ...' : '') . "\n";
		}
		if ($only_slow) {
			echo "Not tested by this run - only slow suites open or run these:\n";
			foreach ($only_slow as $u) echo "  $u\n";
		}
		if ($selection['uncovered']) {
			echo "Uncovered - no suite in the estate reaches these:\n";
			foreach ($selection['uncovered'] as $u) echo "  $u\n";
		}
	}
};
if ($changed_mode) {
	$select_changed();
	// Selecting nothing is a legitimate green - a docs-only change - not the
	// typo the zero-match guard below exists to catch.
	if (count($to_run) === 0) {
		if ($want_json) {
			echo json_encode(array('selection' => $selection, 'totals' => array(
				'tests' => 0, 'tests_passed' => 0, 'tests_failed' => 0,
				'checks_passed' => 0, 'checks_failed' => 0, 'checks_skipped' => 0,
			), 'results' => array())) . "\n";
		} else {
			echo $selection['slow_left_out'] ? "Only slow suites reach the edited files, so nothing ran.\n"
				: "Nothing the edited files reach is in this batch. Green by scope.\n";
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
// A deploy run is root's and the site's cache/ is the web user's: it leaves no
// record there, tidies nothing there and reads nothing there.
$keeps = $tier_arg !== 'deploy';
$gate_dir = $keeps ? gate_dir($ROOT, $debug_on) : '';
if ($keeps) gate_prune($gate_dir);
$SITE_ROOT = dirname($ROOT);
$my_tree = $keeps ? gate_tree_id($SITE_ROOT) : null;
$my_software = $keeps ? gate_software_id() : '';
$reused = array();      // rel path => a result borrowed from an earlier run
$reuse_runs = array();  // run_id => how many results came from it
$reuse_why = array();   // rel path => why the newest record that had it was refused
$take_reuse = function () use (&$selection, &$to_run, &$reused, &$reuse_runs, &$reuse_why, $gate_dir, &$my_tree, &$my_agent, $SITE_ROOT, $ROOT, $debug_on, $want_fresh, $slow_weekly, $my_software) {
	$ask = $slow_weekly ? array_values(array_filter($to_run, function ($d) { return !empty($d['meta']['slow']); })) : $to_run;
	if ($want_fresh || $my_tree === null || !$ask) return;
	$records = gate_records_load($gate_dir, '', $slow_weekly ? GATE_SLOW_PASS_S : GATE_RECORD_TTL_S);
	$plan = gate_reuse_plan($ask, $records, $my_tree, $SITE_ROOT, $ROOT, $debug_on, $reuse_why, $my_agent, $my_software);
	// A run that proves the whole tree takes no pass that checked less than the suite can here: run, it may check all.
	if ($slow_weekly) foreach (array_filter($plan, 'coverage_checked_nothing') + coverage_skipped_more($plan, coverage_map_load($ROOT), $ROOT) as $rel => $how) {
		unset($plan[$rel]);
		$reuse_why[$rel] = 'skipped checks it once ran';
	}
	if ($selection !== null) foreach ($to_run as $d) {
		$rel = harness_rel($d['path'], $ROOT);
		if (isset($plan[$rel]) && everyday_time_again($rel, $d['meta'], $selection['changed'], (int)$plan[$rel]['duration_ms'])) unset($plan[$rel]);
	}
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
		// The tree may have been edited during the wait, and what runs is what it
		// holds now: which suites, and which tree the results are of, are asked
		// again. A private copy is nobody else's, so it cannot have changed.
		$tree_now = gate_tree_id($SITE_ROOT);
		$agent_now = gate_agent_id(private_copy_agent_source());
		if ($tree_now !== $my_tree || $agent_now !== $my_agent) {
			if (!$want_json) echo 'The ' . ($tree_now !== $my_tree ? 'tree' : "agent's source") . " changed during the wait; choosing the suites again.\n";
			$my_tree = $tree_now;
			$my_agent = $agent_now;
			$reused = $reuse_runs = $reuse_why = array();
			$declared = harness_discover($ROOT)['declared'];
			$collect();
			if ($changed_mode) $select_changed();
		}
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
	if (harness_on_test_database($d)) {
		$uses_test_db = true;
		break;
	}
}
if ($uses_test_db && $debug_on && $keeps) {
	try {
		$test_db_say = function ($line) use ($want_json) {
			if (!$want_json) echo $line . "\n";
		};
		$test_db_busy = '';   // a suite started by hand, or from another clone: no run's lock covers it
		$test_db_hold = gate_test_db_hold($gate_dir, function () {
			TestDatabaseHelper::clearCache();
			return TestDatabaseHelper::isInSync();
		}, function () use ($no_wait, $test_db_say, &$test_db_busy) {
			$r = TestDatabaseHelper::copy(TestDatabaseHelper::MODE_STRUCTURE,
				$no_wait ? 0 : TestDatabaseHelper::REBUILD_WAIT_SECONDS, $test_db_say);
			if ($no_wait) $test_db_busy = $r['busy'] ?? '';
			return $r['success']
				? 'test database was behind live - refreshed (structure copy) before the suites that use it ran'
				: 'test database is behind live and the refresh FAILED: ' . $r['message'];
		}, $test_db_say, $no_wait);
		if ($test_db_busy !== '') $test_db_hold['held'] = 'it is behind live, and ' . $test_db_busy . ' is using it.';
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

// The slow suites this run runs itself: what of its record is worth more than two days
// (gate_prune()). Written at the start, so that a run that is killed keeps it.
$slow_ran = array();
foreach ($to_run as $d) if (!empty($d['meta']['slow'])) $slow_ran[harness_rel($d['path'], $ROOT)] = '';
$run_info = array(
	'pid' => getmypid(), 'started' => gmdate('Y-m-d\TH:i:s\Z'), 'started_ts' => time(),
	'tier' => $tier_arg, 'args' => array_values(array_filter($args, function ($a) { return strpos($a, '--') === 0; })),
	'filter' => $filter, 'only' => $only, 'changed_mode' => $changed_mode,
	'selected' => count($to_run) + count($reused), 'tree' => $my_tree, 'agent' => $my_agent, 'software' => $my_software, 'debug_env' => $debug_on,
	'locked' => $gate_held, 'private_copy' => $shared_root !== null, 'slow_ran' => $slow_ran,
) + gate_session_identity();
$run_id = $keeps ? gate_record_start($gate_dir, $run_info) : '';
// Everything, on a commit as it is: what this run finds is kept for the ones after it.
$whole_commit = $shared_root !== null && $tier_arg === 'db' && !$changed_mode && $only === '' && $filter === '' && coverage_changed_files(dirname($ROOT)) === array();
if ($gate_held) gate_holder_write($gate_dir, $run_info + array('run_id' => $run_id));

// The real repository as this run found it, with the guard hooks in place.
// Each PHP suite checks itself (harness_finish()); this pass also covers the
// shell gates, and is compared once every suite has ended.
$rg_root = $tier_arg === 'deploy' ? null : repo_guard_root();
$rg_setup = $rg_root !== null ? repo_guard_install_hooks($rg_root) : null;
$rg_before = $rg_root !== null ? repo_guard_snapshot($rg_root) : null;

// A private copy's own web server, for the suites that ask for a page
// (tests/lib/private_web.php). Without it they run from the real tree.
$web_mark = null;
putenv(PRIVATE_WEB_ENV); // a run started by a suite of a copy is not that copy's
if ($shared_root !== null && $to_run) {
	$web_dir = private_web_dir(dirname($ROOT));
	$why = private_web_start(dirname($ROOT), $web_dir, (string)getenv(WORKER_DATABASE_ENV), private_web_host());
	if ($why === '') {
		register_shutdown_function('private_web_stop', $web_dir);
		$web_mark = php_warnings_mark(dirname($ROOT));
	} else {
		if (!$want_json) echo "This copy has no web server of its own, so suites that ask for a page run from the shared tree: $why\n";
		foreach ($to_run as &$d) {
			if (!empty($d['_web']) && is_file($shared_root . '/' . harness_rel($d['path'], $ROOT))) $d['_in_place'] = $shared_root;
		}
		unset($d);
	}
}

// Where the site's error log ends: a warning a request raised during the run
// fails it (tests/lib/php_warnings.php). A deploy run is upgrade.php's.
// In a private copy the suites run from the real tree ask the site, and
// what is logged there is about that tree; the copy's own server has its own log.
$in_place = count(array_filter($to_run, function ($d) { return !empty($d['_in_place']); }));
$pw_mark = $tier_arg === 'deploy' || ($shared_root !== null && !$in_place) ? null
	: php_warnings_mark($shared_root !== null ? dirname($shared_root) : null);

// Every result lands here: into the aggregate and onto the run record, one
// line as it completes, which is what a waiting runner reads for progress.
$results = array();
$land = function (array $r) use (&$results, $gate_dir, $run_id, $keeps) {
	if (!isset($r['reach_complete'])) $r['reach_complete'] = false;
	if ($keeps) gate_record_append($gate_dir, $run_id, $r);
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
// An `alone: true` suite writes into the real tree, walks all of it, or takes
// gigabytes of memory: it waits for the lane to be joined and runs last, with nothing of this run
// beside it (tests/lib/batches.php).
if ($in_place && !$want_json) {
	echo $in_place . ' suite' . ($in_place === 1 ? ' asks' : 's ask') . " the site itself, so what they test is the shared tree with everybody's edits.\n";
}
$batches = harness_split_batches($to_run, !$want_serial && $only === '');
$lane_tests = $batches['lane'];
$pool_tests = $batches['pool'];
$gate_tests = $batches['gates'];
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
// In a private copy, the serial suites that can do without the site's own rows
// run on databases of their own, several at a time (tests/lib/worker_databases.php).
// Their names are one set per box, so only a run that holds the gate uses them.
$worker_tests = $worker_dbs = array();
if ($shared_root !== null && $gate_held && !$want_serial && $only === '') {
	$rest = array();
	foreach ($main_tests as $d) {
		if (worker_database_fits($d, (string)file_get_contents($d['path']))) $worker_tests[] = $d;
		else $rest[] = $d;
	}
	if (count($worker_tests) < WORKER_DATABASES_FROM) {
		$worker_tests = array();
	} else {
		list($worker_dbs, $why) = worker_databases_make(WORKER_DATABASES, $ROOT);
		if ($worker_dbs) $main_tests = $rest;
		else $worker_tests = array();
		if (!$want_json) echo $worker_dbs ? count($worker_tests) . ' suites run on ' . count($worker_dbs) . " databases of their own, beside the rest.\n"
			: "No worker databases, so every suite runs on the site's: $why\n";
	}
}
$asked_web = array(); // path => the result: run from the copy, and turned out to need the real tree
$suite_done = function ($r) use ($land, $ROOT, $want_json, $shared_root, &$asked_web) {
	if (private_copy_asked_web($r, $shared_root)) {
		$asked_web[$r['path']] = $r;
		if (!$want_json) echo "  ...  {$r['name']} asks for a page: it runs again " . (private_web_about() !== null ? "on the site's database.\n" : "from the shared tree.\n");
		return;
	}
	$land($r);
	if (!$want_json) print_human_line($r, $ROOT);
};

if (!$lane_tests) {
	run_batches($pool_tests, $gate_tests, $main_tests, $ROOT, $timeout_override, $suite_done, function () {}, $worker_tests, $worker_dbs);
} else {
	$payload = array();
	foreach ($lane_tests as $d) {
		$d['_timeout'] = harness_time_limit($d, $timeout_override);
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
	$absorb = function ($records) use ($land, &$lane_done, $ROOT, $want_json, $shared_root, $suite_done) {
		foreach ($records as $r) {
			$lane_done[$r['path']] = true;
			if (private_copy_asked_web($r, $shared_root)) { $suite_done($r); continue; }
			$land($r);
			if (!$want_json) print_human_line($r, $ROOT, 'test-db');
		}
	};

	run_batches($pool_tests, $gate_tests, $main_tests, $ROOT, $timeout_override, $suite_done, function () use (&$absorb, &$lane_state) {
		$absorb(lane_drain($lane_state)); // print lane completions as they land
	}, $worker_tests, $worker_dbs);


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
// The lane has ended, so its database is free for the suites of other tiers that use it.
run_batches(array(), array(), $batches['after_lane'], $ROOT, $timeout_override, $suite_done, function () {});
// A pass on a worker's empty tables that checked less than the suite can says too
// little. It runs again on the site's database, and that result is the one kept.
$checked_less = $keeps ? coverage_checked_less($results, coverage_map_load($ROOT), $ROOT) : array();
if ($checked_less) {
	list($results, $again, $given_back) = coverage_run_again($checked_less, $results, $declared, $ROOT);
	foreach ($given_back as $p => $from) {
		unset($reused[$p]);
		if (--$reuse_runs[$from] < 1) unset($reuse_runs[$from]);
	}
	run_batches(array(), array(), $again, $ROOT, $timeout_override, $suite_done, function () {});
}
run_batches(array(), array(), $batches['alone'], $ROOT, $timeout_override, $suite_done, function () {});
if ($asked_web) {
	// With no suite known to ask the site, nobody marked where its log ends.
	if ($pw_mark === null && private_web_about() === null) $pw_mark = php_warnings_mark(dirname($shared_root));
	list($again, $lost) = private_copy_run_again($asked_web, $declared, $ROOT, $shared_root);
	foreach ($lost as $r) {
		$land($r);
		if (!$want_json) print_human_line($r, $ROOT);
	}
	run_batches(array(), array(), $again, $ROOT, $timeout_override, $suite_done, function () {});
}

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

function print_human_line($r, $root, $tag = '') {
	$mark = $r['status'] === 'pass' ? 'PASS' : 'FAIL';
	$s = $r['stats'];
	$counts = $s['total'] > 0 ? "{$s['passed']}/{$s['total']}" . ($s['failed'] ? " ({$s['failed']} failed)" : '') : '—';
	// A skipped check is a proof that did not run; the line says so rather
	// than leaving it to the totals at the bottom.
	if (!empty($s['skipped'])) $counts .= " ({$s['skipped']} skipped)";
	$line = sprintf("  %-4s %-28s %-9s %6dms  %s", $mark, $r['name'], $counts, $r['duration_ms'], $r['path']);
	if (!empty($r['in_place'])) $tag = ltrim($tag . ', shared tree', ', ');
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
if ($keeps) coverage_map_update(array_values(array_filter($results, function ($r) { return empty($r['reused_from']); })), $ROOT, $my_agent);
// Of the results kept, those that checked less than the same test once did.
$skipped_more = $keeps ? coverage_skipped_more($results, coverage_map_load($ROOT), $ROOT) : array();
// The two limits of the everyday suites (tests/lib/everyday.php), with this run's times in.
// A scoped run holds its own change to them; a run of a whole tier says where they stand.
$everyday = null;
if ($debug_on && $only === '' && array_intersect($selected_tiers, EVERYDAY_TIERS)) {
	$times = coverage_map_load($ROOT);
	$everyday = everyday_state($declared, $times, $ROOT);
	if ($changed_mode) {
		$refused = everyday_refusals($selection['changed'], $everyday, everyday_moved($selection['changed'], $declared, $times, $ROOT, function ($path) use ($ROOT, $changed_ref) {
			list($rc, $was) = private_copy_git(dirname($ROOT), array('show', ($changed_ref !== '' ? $changed_ref : 'HEAD') . ':' . $path));
			return $rc === 0 ? harness_parse_metadata($path, implode("\n", $was)) : null;
		}));
		if ($refused) {
			$r = $land(array(
				'name' => 'everyday_limits', 'path' => 'tests/lib/everyday.php', 'tier' => $tier_arg, 'env' => 'dev-only',
				'status' => 'fail', 'stats' => array('total' => count($refused), 'passed' => 0, 'failed' => count($refused), 'skipped' => 0),
				'duration_ms' => 0, 'note' => 'this change takes the everyday tests over a limit (docs/testing.md, Everyday and slow suites)', 'fail_lines' => $refused,
			));
			if (!$want_json) print_human_line($r, $ROOT);
		}
	}
}
// Function sets live as long as a record could still name them.
if ($keeps) coverage_fnsets_prune($ROOT, GATE_RECORD_TTL_S, gate_slow_sets($gate_dir));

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
$pw = array_merge(php_warnings_since($pw_mark, $shared_root), php_warnings_since($web_mark, $ROOT));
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
	'from_runs' => $reuse_runs, 'not_borrowed' => $not_borrowed, 'fresh' => $want_fresh, 'slow_weekly' => $slow_weekly);
$gate_summary = array('locked' => $gate_held, 'waited_s' => $gate_waited_s, 'cutoff' => $gate_cutoff);
foreach ($results as $r) if (isset($slow_ran[$r['path']])) $slow_ran[$r['path']] = $r['functions_set'] ?? '';
if ($keeps) gate_record_finish($gate_dir, $run_id, array('totals' => $totals, 'reuse' => $reuse_summary, 'waited_s' => $gate_waited_s, 'slow_ran' => $slow_ran));
// What a whole run of a commit found is kept for the runs after it: a suite that failed
// there fails for a reason the next session's change did not bring.
$last_full = $keeps ? everyday_last_full($gate_dir) : null;
if ($whole_commit) {
	$last_full = array('run_id' => $run_id, 'started' => $run_info['started'], 'tests' => $tests_total,
		'commit' => trim((string)end(private_copy_git(dirname($ROOT), array('rev-parse', '--short', 'HEAD'))[1])), 'failed' => array());
	foreach ($results as $r) if ($r['status'] === 'fail') $last_full['failed'][$r['path']] = $r['name'];
	everyday_last_full_write($gate_dir, $last_full);
}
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
		'everyday' => $everyday,
		'last_full' => $last_full,
		'repository_notes' => $rg_notes,
		'checked_less' => (object)$checked_less,
		'skipped_more' => (object)$skipped_more,
		'checked_nothing' => array_values(array_map(function ($r) { return $r['path']; }, array_filter($results, 'coverage_checked_nothing'))),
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
if ($everyday !== null) {
	echo everyday_summary($everyday) . "\n";
	foreach ($changed_mode ? array() : array('over' => 'Over ' . EVERYDAY_SUITE_S . ' s and not marked slow', 'quick' => 'Marked slow and quick enough not to be') as $k => $what) {
		if (!$everyday[$k]) continue;
		echo $what . ': ' . implode(', ', array_map(function ($p, $t) { return sprintf('%s (%.0f s)', $p, $t); }, array_keys($everyday[$k]), $everyday[$k])) . "\n";
	}
}
if ($changed_mode && $everyday !== null) {
	foreach ($everyday['once'] as $p => $t) {
		if (in_array('public_html/' . $p, $selection['changed'], true)) echo sprintf("%s took %.0f s here. If that was not a busy machine, make it quicker or say slow: true: an everyday suite may take %d.\n", $p, $t, EVERYDAY_SUITE_S);
	}
}
if ($changed_mode && $last_full !== null) {
	$still = $last_full['failed'];
	foreach ($results as $r) if ($r['status'] === 'pass') unset($still[$r['path']]);
	if ($still) echo 'Already failing before this change, in the run of everything of ' . str_replace('T', ' ', substr($last_full['started'], 0, 16)) . ' UTC on ' . $last_full['commit'] . ': ' . implode(', ', $still) . "\n";
}
if ($keeps) echo 'Run record: ' . $run_id . ($gate_held ? ' (held the gate' . ($gate_waited_s ? ', waited ' . gate_fmt_duration($gate_waited_s) : '') . ')' : ' (below the cutoff, no lock)') . "\n";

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

$checked_nothing = array_filter($results, 'coverage_checked_nothing');
if ($checked_nothing) {
	echo "\nPassed without checking anything (every check was skipped):\n";
	foreach ($checked_nothing as $r) echo '  - ' . $r['name'] . '  (' . $r['path'] . ")\n";
}
if ($checked_less) {
	echo "\nRan again on the site's database, having checked less on a worker's (make the rows, or say needs: [site-data]):\n";
	foreach ($checked_less as $p => $how) echo '  - ' . $p . '  (' . $how . ")\n";
}
if ($skipped_more) {
	echo "\nSkipped checks they once ran (something they need has gone):\n";
	foreach ($skipped_more as $p => $how) echo '  - ' . $p . '  (' . $how . ")\n";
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
