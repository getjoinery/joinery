<?php
/**
 * Shared test harness — one assertion surface, one result contract, one runner.
 *
 * Generalized from tests/functional/api/api_test_harness.php. Any test requires
 * this file, calls harness_boot(), builds sections of check() assertions, and
 * lets the registered shutdown reporter (or an explicit harness_finish()) emit
 * the result. The API suites layer their HTTP-specific helpers on top of this in
 * api_test_harness.php.
 *
 * Metadata lives in a parseable header comment on every runnable test so the
 * discovery runner (tests/run.php) can read a test's tier and env WITHOUT
 * executing it, and refuse to run it in the wrong environment. harness_boot()
 * reads that same header from the calling file — one source of truth:
 *
 *   /** @joinery-test
 *    * name: cloud_offload_engine
 *    * tier: safe            # safe | db | test-db | live | deploy  (blast radius)
 *    * env: dev-only         # any | prod-verify | dev-only    (where it may run)
 *    * needs: []             # e.g. [stripe-test-keys, macmini, mailgun]
 *    * /
 *
 * Result contract (consumed by run.php and the dashboard, nothing else):
 *   {name, tier, stats: {total, passed, failed, skipped},
 *    sections: [{title, checks: [{label, passed, detail?}]}], duration_ms,
 *    files: [repo files the process loaded],
 *    functions?: [functions the process ran, when the runner traced it]}
 */

if (!defined('JOINERY_HARNESS_LOADED')) {
	define('JOINERY_HARNESS_LOADED', 1);
	// Marks the start of the JSON result contract on a CLI --json run, so the
	// discovery runner can locate it even after fatal-error output pollution.
	define('JOINERY_RESULT_SENTINEL', '@@JOINERY_TEST_RESULT@@');

	// The longest a suite may declare in its timeout: header, in seconds, and
	// the longer one a live suite may (harness_parse_metadata). A fixture row
	// that carries no run token is reclaimed only once it is older than any
	// suite can live (harness_cleanup_stale_fixtures).
	define('HARNESS_TIMEOUT_MAX', 1800);
	define('HARNESS_TIMEOUT_MAX_LIVE', 5400);
	define('HARNESS_STALE_FIXTURE_SECONDS', 7200);

	// The one domain a fixture address is ever minted at. Shared deliberately by
	// harness_fixture_email() and by the cleanup patterns that recognise its
	// mail: if those two ever named the domain separately they could drift, and
	// a cleanup anchored to the wrong domain either misses its own mail or
	// reaches somebody else's.
	define('HARNESS_FIXTURE_DOMAIN', 'dev.getjoinery.com');

	// ---- bootstrap ---------------------------------------------------------
	// PathHelper cannot be located through PathHelper; find it relative to this
	// file (tests/lib/harness.php → public_html root is two directories up).
	require_once(dirname(__DIR__, 2) . '/includes/PathHelper.php');
	require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
	require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(__DIR__ . '/repo_guard.php');       // a test never changes the real repository

	// ---- shared mutable state (global script scope) ------------------------
	$GLOBALS['__harness'] = array(
		'meta'      => array('name' => '', 'tier' => 'safe', 'env' => 'dev-only', 'needs' => array()),
		'sections'  => array(),   // [{title, checks: [{label, passed, detail}]}]
		'current'   => null,      // index into sections of the open section
		'passed'    => 0,
		'failed'    => 0,
		'skipped'   => 0,
		'deferred'  => array(),   // LIFO teardown callables
		'started'   => microtime(true),
		// Identity of THIS run, used to name fixtures and to recognise the mail
		// they caused at teardown. Set once here so every fixture shares it.
		'run_token'  => bin2hex(random_bytes(4)),
		'started_utc' => gmdate('Y-m-d H:i:s'),
		'finished'  => false,
		'booted'    => false,
	);
}

// ==========================================================================
// Metadata header parsing (no execution — safe to run over any file)
// ==========================================================================

/**
 * A covers: glob as the repository-relative path the selection compares
 * against changed files (`public_html/includes/X.php`, `sync/jd-core/**`).
 * Authors write the site root's form or public_html's: a glob whose fixed
 * part exists under the site root stays as written; one that exists only
 * under public_html/ gets that prefix; a leading `../` (public_html's parent)
 * is dropped. A glob that names nothing either way is returned as written,
 * and tests/unit/covers_globs_resolve_test.php fails on it.
 */
function harness_covers_resolve($glob) {
	$glob = preg_replace('#^\./#', '', trim($glob));
	if (strpos($glob, '../') === 0) return substr($glob, 3);
	if (strpos($glob, 'public_html/') === 0) return $glob;
	$root = dirname(__DIR__, 3) . '/';
	$star = strpos($glob, '*');
	$fixed = $star === false ? $glob : substr($glob, 0, (int)strrpos(substr($glob, 0, $star), '/'));
	if ($fixed !== '' && file_exists($root . $fixed)) return $glob;
	if ($fixed !== '' && file_exists($root . 'public_html/' . $fixed)) return 'public_html/' . $glob;
	return $glob;
}

/**
 * Parse the @joinery-test header of a file into
 * ['name','tier','env','needs'], or null if the file carries no header.
 *
 * Handles both PHP block comments (`* key: value`) and shell comments
 * (`# key: value`). Inline `# ...` comments after a value are stripped, so the
 * annotated examples in the spec parse cleanly. $source, when given, is read in
 * place of the file: what an earlier commit held at that path. Lines the header
 * holds that mean nothing here are listed as 'unknown', a key that is there only then.
 */
function harness_parse_metadata($filepath, $source = null) {
	if ($source === null && !is_readable($filepath)) return null;
	// Only the head of the file can carry the header; cap the read.
	$head = $source !== null ? substr($source, 0, 4096) : (string)file_get_contents($filepath, false, null, 0, 4096);
	// Anchor the marker to the start of a header line (after comment framing
	// only) so a mere prose MENTION of "@joinery-test" mid-line — docs, a test
	// that describes the header format — is not mistaken for a real header and
	// discovered as a phantom test.
	if (!preg_match('/^[ \t\/*#]*(@joinery-test\b)/m', $head, $mm, PREG_OFFSET_CAPTURE)) return null;
	$marker_offset = $mm[1][1];

	// timeout_explicit records whether the header actually declared a timeout —
	// the dashboard only marks a test CLI-only when its author explicitly set a
	// long cap, so default-cap tests stay web-runnable.
	$meta = array('name' => '', 'tier' => 'safe', 'env' => 'dev-only', 'needs' => array(),
		'covers' => array(), 'timeout' => 180, 'timeout_explicit' => false, 'parallel' => false, 'alone' => false, 'slow' => false);
	$after = substr($head, $marker_offset);
	$lines = preg_split('/\r\n|\r|\n/', $after);
	$below = false; // past the first empty line, where a file's own description may stand
	foreach ($lines as $i => $raw) {
		if ($i === 0) continue; // the marker line itself
		// Normalize away comment framing: leading *, #, / and whitespace.
		$line = ltrim($raw, " \t*#/");
		// End of the comment block.
		if (strpos($raw, '*/') !== false && strpos($raw, ':') === false) break;
		if ($line === '') { $below = true; continue; }
		if (!preg_match('/^(name|tier|env|needs|covers|timeout|parallel|alone|slow)\s*:\s*(.*)$/i', $line, $m)) {
			if (strpos($line, '@') === 0) continue;
			// A line below an empty one is no part of the header, and ends it.
			if ($below || !preg_match('~^[ \t]*(\*|#|//)~', $raw)) break;
			// One among the header's own, a newer runner's or a misspelt one, takes nothing
			// from the lines below it. harness_contract fails on one.
			$meta['unknown'][] = $line;
			if (strpos($raw, '*/') !== false) break;
			continue;
		}
		$key = strtolower($m[1]);
		$val = $m[2];
		// Strip a trailing inline comment (the "# safe | db | ..." annotations).
		$hash = strpos($val, '#');
		if ($hash !== false) $val = substr($val, 0, $hash);
		$val = trim($val);
		// tier/env are closed vocabularies — normalize case so a header typo
		// like `tier: Live` cannot slip past the membership checks below.
		if ($key === 'tier' || $key === 'env') $val = strtolower($val);
		if ($key === 'needs' || $key === 'covers') {
			// covers: repo-relative glob paths this suite reaches WITHOUT
			// including them — data files it reads, scripts it runs, the code a
			// shell gate builds. Merged with the recorded include list when the
			// runner selects suites for a change (--changed).
			$val = trim($val, "[] \t");
			$meta[$key] = $val === '' ? array()
				: array_values(array_filter(array_map('trim', explode(',', $val))));
			if ($key === 'covers') $meta[$key] = array_map('harness_covers_resolve', $meta[$key]);
		} elseif ($key === 'timeout') {
			// Per-test wall-clock cap (seconds). Non-numeric → default; clamped
			// below, once the tier is known (HARNESS_TIMEOUT_MAX).
			$meta['timeout'] = is_numeric($val) ? max(1, (int)$val) : 180;
			$meta['timeout_explicit'] = true;
		} elseif ($key === 'parallel' || $key === 'alone' || $key === 'slow') {
			// Only the literal `true` opts in; anything else is an everyday suite of the serial batch.
			$meta[$key] = (strtolower($val) === 'true');
		} else {
			$meta[$key] = $val;
		}
	}

	// Fail closed on BOTH axes. An unparseable/blank env → dev-only. An
	// unknown/mistyped tier → live: `safe` is the most-run batch (every
	// `php tests/run.php` executes it), so defaulting an unrecognized tier there
	// is fail-OPEN — a `tier: Live` typo would run a real-effect suite in the
	// pre-deploy gate. `live` never runs unless explicitly named, so a typo
	// fails safe (the test simply won't run until its header is corrected).
	if (!in_array($meta['env'], array('any', 'prod-verify', 'dev-only'), true)) $meta['env'] = 'dev-only';
	if (!in_array($meta['tier'], array('safe', 'db', 'test-db', 'live', 'deploy'), true)) $meta['tier'] = 'live';
	// Thirty minutes at most, ninety for a live suite: one that makes real
	// servers and waits on their installs (site_copy_live) needs longer, and is
	// never run unless named.
	$meta['timeout'] = min($meta['timeout'], $meta['tier'] === 'live' ? HARNESS_TIMEOUT_MAX_LIVE : HARNESS_TIMEOUT_MAX);
	if ($meta['name'] === '') $meta['name'] = pathinfo($filepath, PATHINFO_FILENAME);
	return $meta;
}

// ==========================================================================
// Boot / environment enforcement
// ==========================================================================

/**
 * Bootstrap a test run. Reads the calling file's @joinery-test header (so tier
 * and env are declared exactly once, in the header the runner also reads),
 * enforces the env gate, and registers the shutdown reporter.
 *
 * $overrides lets a caller that has no file header (or wants to override it)
 * supply name/tier/env/needs directly.
 */
function harness_boot(array $overrides = array()) {
	$h = &$GLOBALS['__harness'];

	$caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
	$file = $caller[0]['file'] ?? '';
	$parsed = $file ? harness_parse_metadata($file) : null;
	if ($parsed) $h['meta'] = $parsed;
	if ($overrides) $h['meta'] = array_merge($h['meta'], $overrides);

	$h['started'] = microtime(true);
	$h['booted'] = true;

	// Before the test runs anything: mark it, so the guard hooks refuse its
	// commits and pushes in the real repository, and note how that repository
	// stands, so harness_finish() can say if the test changed it anyway
	// (tests/lib/repo_guard.php). A node has no checkout: both are no-ops.
	repo_guard_mark($h['meta']['name'] ?? '');
	if (($rg_root = repo_guard_root()) !== null) {
		repo_guard_install_hooks($rg_root);
		$h['repo_guard'] = array('root' => $rg_root, 'before' => repo_guard_snapshot($rg_root));
	}

	harness_enforce_env();

	// A suite's writes as a signed-in person meet the model check, refusing,
	// as on the web: the CLI exemption is for runs with no one signed in.
	if (class_exists('Access')) {
		Access::$check_cli_persons = true;
	}

	// No suite reaches a root helper. RootRequest::helper() queues a real
	// request for root on this machine, which a suite run from a terminal or
	// from the dashboard is able to write, and a helper changes the machine: a
	// signing key made for a fixture's domain, the mail listener stopped.
	// Every call is answered "refused" unless the suite puts its own answer
	// in RootRequest::$helper_stand_in (null there is the real thing, for a
	// suite that proves the refusals made before anything is queued).
	if (class_exists('RootRequest') && property_exists('RootRequest', 'helper_stand_in')) {
		RootRequest::$helper_stand_in = function (string $helper, array $argv, string $stdin, int $wait): array {
			return array('state' => 'refused', 'code' => null, 'id' => null,
				'output' => 'a test does not reach a root helper; it stands in for one (RootRequest::$helper_stand_in)');
		};
	}

	// A fixture stands its machines at documentation addresses (192.0.2.x,
	// 198.51.100.x, 203.0.113.x, 2001:db8::), which reach no one. The platform's
	// rule rightly calls those not public, so inside a suite they read as
	// public; a suite that proves the rule itself sets this back to false.
	if (class_exists('IpAddress') && property_exists('IpAddress', 'test_documentation_is_public')) {
		IpAddress::$test_documentation_is_public = true;
	}

	// Nor does a suite reach root's queue with any other kind of request (a
	// plugin removed, an upgrade started): what it submits lands in a folder
	// of this run's that nothing reads, and stays "queued". A suite that
	// proves the real queue's path sets RootRequest::$queue_stand_in to null.
	if (class_exists('RootRequest') && property_exists('RootRequest', 'queue_stand_in')) {
		$queue = PathHelper::getSiteRoot() . '/cache/tests/root_requests/' . $GLOBALS['__harness']['run_token'];
		RootRequest::$queue_stand_in = $queue;
		harness_defer(function () use ($queue) {
			if (is_dir($queue)) {
				harness_remove_tree($queue);
			}
		});
	}

	// Before any fixture exists: the lock that tells other runs this one is
	// alive. See harness_hold_run_lock().
	harness_hold_run_lock();

	// Before any fixture exists: this run's own RAM store. The /tests/
	// dashboard runs suites as the web user against the real database, so
	// the default directory would be the live site's, and a vault suite
	// closing windows would close real ones. See harness_ram_store().
	harness_ram_store();

	// Mark this process for cheap password hashing. Argon2id at production
	// parameters is 64 MB and ~0.5s PER HASH on the dev box, and suites paid
	// it for every fixture user, sign-in attempt, and 2FA backup-code set (ten
	// hashes at once). User::password_hash_options() answers with cheap test
	// parameters when this constant is present — same algorithm, and the hash
	// string carries its own parameters, so verification never notices. The
	// User class also disables rehash-on-login in a marked process, so a
	// production hash a test verifies is never rewritten weak. CLI only: the
	// web SAPI never boots the harness and must never hash cheap.
	if (PHP_SAPI === 'cli' && !defined('JOINERY_TEST_FAST_HASH')) {
		define('JOINERY_TEST_FAST_HASH', true);
	}

	// A test run must not send mail through a real delivery service. dev's
	// email_service is mailgun, so every suite that created a user or triggered a
	// notification was posting real messages to Mailgun, which delivered them —
	// roughly twenty per run piling into the production unmatched box.
	//
	// SMTP rather than dry-run on purpose: the send path stays exercised end to
	// end, it just terminates at the local relay (port 25, pinned below)
	// instead of a paid service that
	// delivers to the internet. Set in memory for this process only, so nothing
	// about the site's real configuration changes.
	//
	// The transport guard alone proved insufficient: dev's local Postfix is a
	// REAL mail server (this box is the live mail test machine) and relays to
	// the internet, and alert-type mail addresses real operators rather than
	// harnesstest_ fixtures — sixty operator alerts reached a real inbox
	// through "local" SMTP on 2026-08-25. So recipients are guarded too:
	// email_test_mode redirects every send to the joineryemailtests store
	// alias, where suites can inspect it in iem_inbound_email_messages and
	// nothing reaches a person. The original recipients ride the subject line.
	//
	// A test that is ABOUT a provider or about real delivery overrides these
	// after boot — harness_set_setting_mem() is exactly the intended escape
	// (inbound_forwarding_relay and setup_topology already use it for the
	// transport; a suite asserting delivery to a specific address sets
	// email_test_mode '0' the same way).
	//
	// SCOPE, stated plainly: this is THIS PROCESS ONLY. A suite that drives the
	// web server (needs=dev-web — the functional API tests) makes its requests
	// in Apache, which reads the site's real email_service and will happily send
	// through the paid provider. Fixture addresses live on the dev inbound
	// domain so nothing escapes to a stranger, but the send is real. Closing
	// that needs a cross-process signal, which does not exist yet.
	if (($h['meta']['env'] ?? '') !== 'prod-verify') {
		harness_set_setting_mem('email_service', 'smtp');
		harness_set_setting_mem('email_fallback_service', 'smtp');
		// The local relay is named here, not taken from the site's smtp_*
		// settings: dev's point at the provider's SMTP endpoint (port 465), which
		// the host firewall drops, so every send hung about two minutes on the
		// connect and suites that mail were killed mid-run, leaving fixtures.
		// 'localhost', not 127.0.0.1: the local Postfix offers STARTTLS on 25
		// with the host's certificate for localhost, and the mailer verifies the
		// name it connected to.
		harness_set_setting_mem('smtp_host', 'localhost');
		harness_set_setting_mem('smtp_port', '25');
		harness_set_setting_mem('smtp_auth', '0');
		harness_set_setting_mem('email_test_mode', '1');
		harness_set_setting_mem('email_test_recipient', 'joineryemailtests@' . HARNESS_FIXTURE_DOMAIN);
		$h['test_recipient'] = 'joineryemailtests@' . HARNESS_FIXTURE_DOMAIN;

		// A test never teaches the deployment's spam corpus. It is one table of
		// aggregate counts with no link back to a message, so a fixture's
		// "Not spam" or reply would outlive the fixture in the live corpus.
		// A suite about learning turns it on, in the test database
		// (plugins/mailbox/tests/spam_learning_test.php).
		harness_set_setting_mem('mailbox_spam_learning_enabled', '0');

		// A test run must not copy files to the site's real backup storage. The
		// offload tick asks BackupProfile::enabled() before it releases a row's
		// local bytes and, when the site profile is enabled — as it is on dev,
		// whose target is a real Backblaze bucket — copies the original there
		// first. Every suite that drives the engine with a mock driver would
		// otherwise put its fixture bytes and an epoch envelope on the real
		// shelf. No profile is enabled in a test process unless the suite says
		// so; a suite about the store sets the list itself, with a plan on a
		// fixture shelf.
		BackupProfile::$enabled_for_tests = array();

		// Nor write the site's file-store inventory: the offload tick's daily
		// check and a Bring them back record what they did in a settings row
		// (CloudStoreInventory::SETTING). In a test process that record lives
		// in memory unless the suite says otherwise.
		CloudStoreInventory::$test_hooks['record'] = array();

		// Nor ring a superadmin's bell. An incident pass a suite runs over its
		// fixture nodes tells every superadmin on the site, the real people
		// among them. A suite about the bell stands in with its own recorder.
		if (class_exists('IncidentReconciler')) {
			IncidentReconciler::$dispatch = function ($signal, $payload) {};
		}

		// A `parallel: true` suite runs beside other suites, so it must share
		// nothing that is written. It sends no mail and makes no fixtures, so
		// the cleanup passes below — which delete from the shared test inbox
		// and the shared fixture tables — are not its business, and running
		// them from three suites at once would be. And the promise is checked
		// rather than trusted: its database session is read-only, so a
		// parallel suite that starts writing fails loudly the first time it
		// does, instead of flaking one run in fifty against a neighbour.
		if (!empty($h['meta']['parallel'])) {
			DbConnector::get_instance()->get_db_link()->exec('SET SESSION default_transaction_read_only = on');
		} else {
			// Mail this run sends is cleaned up at BOTH ends, because one end is not
			// enough. Redirecting it keeps it away from people; this is what keeps it
			// from accumulating for good, since a message delivered to an address no
			// alias claims is in no mailbox and so is never trashed by anyone.
			//
			// Both passes gate themselves — see harness_mail_cleanup_allowed(). They
			// are DELETE passes, and this block is reached by more than the dev box:
			// a deploy-tier test declares `env: any` and runs on a customer node.
			//
			// Now: whatever earlier runs left behind, which has certainly finished
			// being delivered. This is the pass that actually empties the box.
			harness_cleanup_stale_delivered_mail();

			// And fixture ROWS a killed run stranded — a plain SIGKILL skips both
			// teardown paths, so rows outlive their run just as mail does. Same
			// two-pass philosophy, its own guards. See harness_cleanup_stale_fixtures().
			harness_cleanup_stale_fixtures();

			// And at the end: registered FIRST so LIFO teardown runs it LAST, giving
			// the relay every spare moment to hand over what this run sent. It still
			// misses anything delivered after that — measured, not assumed — which is
			// exactly what the boot pass above collects on the next run.
			harness_defer('harness_cleanup_delivered_mail');
		}
	}

	// What killed a test that never finished. The platform's handler takes an
	// uncaught throwable, records it and exits, and error_get_last() is empty
	// by the time the shutdown report runs; so the throwable is noted here
	// first (capped: the result contract travels), then handed on to the
	// handler that was installed, or thrown again for PHP's own fatal when
	// there was none. PHP takes a handler off while it runs, so the throw
	// reaches no handler; restoring one first would call this one again.
	$previous_handler = null;
	$previous_handler = set_exception_handler(function ($e) use (&$previous_handler) {
		$note = get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
		if (strlen($note) > 400) { $note = substr($note, 0, 400) . '...'; }
		foreach ($e->getTrace() as $frame) {
			if (isset($frame['file']) && preg_match('/_test\.php$/', (string)$frame['file'])) {
				$note .= ', from ' . $frame['file'] . ':' . (int)($frame['line'] ?? 0);
				break;
			}
		}
		$GLOBALS['__harness']['uncaught'] = $note;
		if ($previous_handler !== null) {
			call_user_func($previous_handler, $e);
			return;
		}
		throw $e;
	});

	register_shutdown_function('harness_shutdown_report');

	// Graceful SIGTERM handling (CLI only): the runner wraps each test in
	// `timeout -k 5s`, which sends SIGTERM then SIGKILL 5s later. On plain
	// SIGKILL, register_shutdown_function never runs and teardown is skipped —
	// stranding fixtures / Stripe objects / emulator processes. Converting
	// SIGTERM into exit(1) lets the shutdown reporter run teardown and emit a
	// failing contract inside the 5s grace window. Needs the pcntl extension.
	//
	// Ctrl-C is the same problem arriving as a different signal: PHP's default
	// disposition for SIGINT terminates the process outright, so the cleanup
	// closures — which live only in this process's memory — are lost and every
	// fixture the test created is stranded in the dev database. Converting the
	// interrupt into exit(1) runs teardown on the way out.
	if (php_sapi_name() === 'cli' && function_exists('pcntl_signal')) {
		pcntl_async_signals(true);
		pcntl_signal(SIGTERM, function () {
			$GLOBALS['__harness']['sigterm'] = true;
			exit(1);
		});
		pcntl_signal(SIGINT, function () {
			$GLOBALS['__harness']['sigint'] = true;
			exit(1);
		});
	}
}

/**
 * Runtime env enforcement — the second layer behind run.php's pre-spawn gate,
 * so invoking a dev-only test directly by path on production still refuses.
 *
 * The `debug` setting is the platform's master dev/prod discriminator (1 on
 * dev, 0 on prod; StripeHelper keys live-vs-test payments off it). `dev-only`
 * tests refuse unless it is on. `any` (read-only/pure) and `prod-verify`
 * (deliberately prod-runnable, self-cleaning) pass.
 */
function harness_enforce_env() {
	$h = &$GLOBALS['__harness'];
	$env = $h['meta']['env'];
	if ($env === 'any' || $env === 'prod-verify') return;

	// dev-only
	if (Globalvars::get_instance()->get_setting('debug')) return;

	$reason = "dev-only test '" . $h['meta']['name'] . "' refuses to run: the 'debug' setting is off "
		. "(this looks like production). No fixtures, rate limits, test-DB, or Stripe test keys are touched.";
	if (harness_wants_json()) {
		$h['skipped']++;
		harness_emit_json(array(array('title' => 'Environment', 'checks' => array(
			array('label' => 'env gate (dev-only)', 'passed' => false, 'detail' => $reason),
		))));
	} else {
		echo "SKIP: $reason\n";
	}
	$h['finished'] = true;
	exit(0);
}

// ==========================================================================
// Assertions
// ==========================================================================

/** Open a named section; subsequent check()s are grouped under it. */
function section($title) {
	$h = &$GLOBALS['__harness'];
	$h['sections'][] = array('title' => (string)$title, 'checks' => array());
	$h['current'] = count($h['sections']) - 1;
	if (!harness_wants_json() && php_sapi_name() === 'cli') echo "\n== $title ==\n";
}

/** The single assertion. Records the check into the open section (creating a
 *  default one if none is open) and updates the pass/fail counters. */
function check($condition, $label, $detail = '') {
	$h = &$GLOBALS['__harness'];
	if ($h['current'] === null) section('Tests');
	// Guard against the arg-order swap check($label, $condition): a non-empty
	// string in the condition slot is always truthy, so the real assertion would
	// be silently discarded and the check would pass unconditionally. This is not
	// a hypothetical — an entire unit suite shipped green while asserting nothing
	// because of exactly this. The signature of the swap is a human-readable
	// string where the condition belongs AND a non-string (bool/array/int, the
	// real condition) where the label belongs; a legitimate truthy-string check
	// like check($url, 'url present') always has a string label and is untouched.
	if (is_string($condition) && $condition !== '' && !is_string($label)) {
		$h['sections'][$h['current']]['checks'][] = array(
			'label' => 'check() misuse: arguments appear swapped',
			'passed' => false,
			'detail' => 'condition slot holds a string ("' . substr($condition, 0, 80)
				. '") — use ok($label, $condition) for label-first assertions',
		);
		$h['failed']++;
	}
	$passed = (bool)$condition;
	$h['sections'][$h['current']]['checks'][] = array(
		'label' => (string)$label, 'passed' => $passed, 'detail' => (string)$detail,
	);
	if ($passed) $h['passed']++; else $h['failed']++;
	if (!harness_wants_json() && php_sapi_name() === 'cli') {
		echo '  ' . ($passed ? 'PASS' : 'FAIL') . ": $label" . ($detail !== '' && !$passed ? " — $detail" : '') . "\n";
	}
	return $passed;
}

/**
 * Label-first assertion alias: ok($label, $condition, $detail=''). Many
 * hand-rolled suites wrote their pass/fail counter as ok($label, $cond); this
 * lets those bodies migrate to the shared harness unchanged.
 */
function ok($label, $condition, $detail = '') {
	return check($condition, $label, $detail);
}

/** Record a skipped check (e.g. an unmet `needs` prerequisite). */
function harness_skip($label, $detail = '') {
	$h = &$GLOBALS['__harness'];
	if ($h['current'] === null) section('Tests');
	$h['sections'][$h['current']]['checks'][] = array(
		'label' => (string)$label, 'passed' => null, 'detail' => (string)$detail,
	);
	$h['skipped']++;
	if (!harness_wants_json() && php_sapi_name() === 'cli') echo "  SKIP: $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

// ==========================================================================
// Fixtures + LIFO teardown
// ==========================================================================

/** Register an arbitrary teardown callable; run in LIFO order at finish. */
function harness_defer(callable $fn) {
	$GLOBALS['__harness']['deferred'][] = $fn;
}

/**
 * The address a fixture should use when it needs a real, deliverable one.
 *
 * ONE naming rule, owned here, because two things depend on the shape: a
 * fixture address must not collide with the next run's (a leftover user from a
 * SIGKILLed run would otherwise take the email and the next run fails with
 * "email already been used"), and teardown has to be able to recognise the mail
 * these addresses received without knowing which suite sent it. A suite that
 * invents its own address gets neither.
 *
 * The domain is the dev inbound domain deliberately: mail to it is delivered
 * and stored locally, so nothing escapes to a stranger even when a send is
 * real, and harness_cleanup_delivered_mail() can then remove it.
 */
/**
 * A directory a test may write into, outside the code tree.
 *
 * The tree belongs to its owner and the PHP pool cannot write it
 * (specs/read_only_tree.md); a suite that scattered scratch files through
 * public_html was relying on the state that spec removes, and would leave a
 * stranger's file in the executable set besides. Scratch goes under
 * {site}/cache/tests, which is data and is never executed.
 *
 * The directory is this run's own, cache/tests/<label>/<run_token>: two runs
 * of one suite at once (two sessions, or a direct run beside the runner)
 * would otherwise share it and wipe each other's fixtures mid-run. Each call
 * with the same $label in a run gives the same directory, created if needed,
 * and it is removed when the run ends. One a crashed run left is swept by the
 * next run that asks for the label, once that run's lock is released.
 * Tests that write CODE into the tree on purpose — a task class, a plugin
 * directory, a probe file at a routed path — are testing discovery at a real
 * location and do not use this.
 *
 * @param string $label A short name for the caller, e.g. 'documents'
 * @return string Absolute path, with no trailing slash
 */
function harness_scratch_dir($label = 'scratch') {
	$h = &$GLOBALS['__harness'];
	$base = harness_shared_dir($label);
	$dir = $base . '/' . $h['run_token'];
	if (empty($h['scratch_dirs'][$dir]) || !is_dir($dir)) {
		harness_sweep_scratch($base);
		if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new RuntimeException('harness: could not create the scratch directory at ' . $dir);
		}
		if (empty($h['scratch_dirs'][$dir])) {
			$h['scratch_dirs'][$dir] = true;
			harness_defer(function () use ($dir) {
				harness_remove_tree($dir);
				unset($GLOBALS['__harness']['scratch_dirs'][$dir]);
			});
		}
	}
	return $dir;
}

/**
 * A scratch directory whose owner and modes stay as the test left them.
 *
 * harness_scratch_dir() is under {site}/cache, the site's data set, and on a
 * box with the host converger root's permission sweep hands every entry there
 * to www-data at 0770 once a minute (fix_permissions.sh). A fixture whose owner
 * or modes the code under test reads or sets (a chown to the owner of the tree
 * it copies, a mode check) can be re-owned mid-case, and a test user cannot
 * chown a file to anyone else or chmod one it no longer owns. This directory
 * is under the system temp directory instead, which the permission sweep does
 * not touch: this run's own, <tmp>/joinery-tests-<uid>/<label>/<run_token>,
 * mode 0700, created on the first call and removed when the run ends; one a
 * crashed run left is swept by the next run that asks for the label, as
 * harness_scratch_dir() does. The temp directory may be memory (tmpfs) and is
 * aged by systemd-tmpfiles, so it is for small fixtures within one run.
 *
 * The top folder's name is predictable in a folder every local user can write,
 * so it is used only when it is a real directory (not a link) this user owns
 * with no group or other access; anything else there is refused, never
 * written into or deleted through.
 *
 * @param string $label A short name for the caller, e.g. 'composer_prune'
 * @return string Absolute path, with no trailing slash
 */
function harness_owned_scratch_dir($label = 'scratch') {
	$h = &$GLOBALS['__harness'];
	$label = preg_replace('/[^a-z0-9_-]/i', '', (string)$label);
	if ($label === '') {
		$label = 'scratch';
	}
	$uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
	$top = rtrim(sys_get_temp_dir(), '/') . '/joinery-tests-' . $uid;
	$base = $top . '/' . $label;
	$dir = $base . '/' . $h['run_token'];
	if (empty($h['scratch_dirs'][$dir]) || !is_dir($dir)) {
		if (!is_link($top) && !is_dir($top)) {
			@mkdir($top, 0700);
		}
		clearstatcache(true, $top);
		$st = @lstat($top);
		if ($st === false || is_link($top) || !is_dir($top) || $st['uid'] !== $uid || ($st['mode'] & 0077) !== 0) {
			throw new RuntimeException('harness: ' . $top . ' is not a private directory of this user (a link, another '
				. 'owner, or open to group or other); refusing to write fixtures into it');
		}
		if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
			throw new RuntimeException('harness: could not create the scratch directory at ' . $base);
		}
		harness_sweep_scratch($base);
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new RuntimeException('harness: could not create the scratch directory at ' . $dir);
		}
		if (empty($h['scratch_dirs'][$dir])) {
			$h['scratch_dirs'][$dir] = true;
			harness_defer(function () use ($dir) {
				harness_remove_tree($dir);
				unset($GLOBALS['__harness']['scratch_dirs'][$dir]);
			});
		}
	}
	return $dir;
}

/**
 * A directory every run shares, cache/tests/<label>: only for what runs must
 * see of each other (the run locks, harness_hold_run_lock()). A suite's own
 * scratch is harness_scratch_dir().
 *
 * @return string Absolute path, with no trailing slash
 */
function harness_shared_dir($label) {
	$label = preg_replace('/[^a-z0-9_-]/i', '', (string)$label);
	if ($label === '') {
		$label = 'scratch';
	}
	$dir = PathHelper::getSiteRoot() . '/cache/tests/' . $label;
	if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
		// A box where cache/ is not writable is a broken box, but a test that
		// died here would say so in the least useful way possible.
		throw new RuntimeException('harness: could not create the scratch directory at ' . $dir);
	}
	return $dir;
}

/**
 * Remove the per-run scratch directories under $base that no live run owns:
 * a run whose lock is released ('dead'), or one from before the lock with
 * nothing written for a day ('unknown'). Never this run's, never a live one.
 */
function harness_sweep_scratch($base) {
	foreach (glob($base . '/*', GLOB_ONLYDIR) ?: array() as $d) {
		$token = basename($d);
		if (!preg_match('/^[0-9a-f]{8}$/', $token)) {
			continue;
		}
		$state = harness_run_token_state($token);
		if ($state === 'live' || ($state === 'unknown' && (int)@filemtime($d) > time() - 86400)) {
			continue;
		}
		harness_remove_tree($d);
	}
}

/**
 * Point RamStore at this run's own directory, /dev/shm/joinery-{euid}-test-
 * {run_token} (the store refuses anything but tmpfs, so it cannot live under
 * the run's cache/tests scratch), removed with every entry zeroed when the run
 * ends. A directory a dead run left is removed the same way. Returns the path.
 */
function harness_ram_store() {
	$h = &$GLOBALS['__harness'];
	$prefix = '/dev/shm/joinery-' . (function_exists('posix_geteuid') ? posix_geteuid() : getmyuid()) . '-test-';
	foreach (glob($prefix . '*', GLOB_ONLYDIR) ?: array() as $d) {
		$token = substr($d, strlen($prefix));
		$state = $token === $h['run_token'] || is_link($d) ? 'live' : harness_run_token_state($token);
		if ($state === 'dead' || ($state === 'unknown' && (int)@filemtime($d) < time() - 86400)) {
			harness_remove_ram_store($d);
		}
	}
	$dir = $prefix . $h['run_token'];
	$h['ram_store_dir'] = $dir;
	RamStore::useDirectory($dir);
	if (empty($h['ram_store_deferred'])) {
		$h['ram_store_deferred'] = true;
		harness_defer(function () use ($dir) {
			harness_remove_ram_store($dir);
		});
	}
	return $dir;
}

/** Remove a RAM store directory, zeroing each entry before it goes. */
function harness_remove_ram_store($dir) {
	if (is_link($dir) || !is_dir($dir)) {
		return;
	}
	foreach (scandir($dir) ?: array() as $entry) {
		$path = $dir . '/' . $entry;
		if ($entry === '.' || $entry === '..') {
			continue;
		}
		if (!is_link($path) && is_dir($path)) {
			harness_remove_ram_store($path);
			continue;
		}
		if (!is_link($path) && is_file($path) && ($size = filesize($path)) > 0 && ($fh = @fopen($path, 'r+b'))) {
			fwrite($fh, str_repeat("\0", $size));
			fclose($fh);
		}
		@unlink($path);
	}
	@rmdir($dir);
}

/**
 * Whether a path is inside a throwaway sandboxed plugin a test wrote into
 * plugins/ (sandbox_fixture_plugin() in tests/lib/sandbox.php). Those folders
 * exist only while their suite runs and hold hostile markup on purpose, so a
 * test that walks the tree skips them: a suite running beside it would
 * otherwise fail it for a file that is gone a second later. Told by a folder
 * name that starts with hts_, or by the manifest the helper writes: a
 * HarnessTest title, or the id it derives from the folder's name; or by the id of the shipped example of that name, which
 * sandbox_sample_plugin installs from docs/examples/. A folder with a
 * plugin.json is never one.
 */
function harness_is_fixture_plugin_path($path) {
	static $fixtures = array();
	if (!preg_match('#^(.*/plugins/([^/]+))/#', (string)$path, $m)) {
		return false;
	}
	if (isset($fixtures[$m[1]])) {
		return true;
	}
	// Only a yes is remembered: a folder seen before its manifest was written
	// must be asked about again.
	if (is_file($m[1] . '/plugin.json')) {
		return false;
	}
	// The name alone says it: its manifest is written after the folder is made
	// and removed before the rest of it.
	if (strpos($m[2], 'hts_') === 0) {
		return true;
	}
	$manifest = json_decode((string)@file_get_contents($m[1] . '/manifest.json'), true);
	if (!is_array($manifest)) {
		return false;
	}
	$example = json_decode((string)@file_get_contents(PathHelper::getIncludePath('docs/examples/' . $m[2] . '/manifest.json')), true);
	if (strpos((string)($manifest['title'] ?? ''), 'HarnessTest ') === 0
		|| ($manifest['id'] ?? null) === md5('fixture:' . $m[2])
		|| (isset($manifest['id']) && $manifest['id'] === ($example['id'] ?? null))) {
		$fixtures[$m[1]] = true;
		return true;
	}
	return false;
}

/**
 * Whether a plugin.json or theme.json is a fixture's: one a suite writes under
 * plugins/ or theme/ for its run and removes after it. Told by the description
 * every such fixture carries. A suite that reads every manifest skips these: a
 * fixture is not one of ours, and it is gone a moment later.
 */
function harness_is_fixture_manifest($manifest) {
	return is_array($manifest) && ($manifest['description'] ?? null) === 'Harness fixture; safe to delete';
}

/**
 * Every plugin.json of our own, path => decoded manifest (null when it does not
 * parse). A suite that reads every plugin's manifest asks here, never glob():
 * suites run side by side, so glob() also finds another suite's fixture plugin,
 * one half written, or one gone before it is read. A manifest that does not
 * parse is read again a moment later before it is called broken.
 */
function harness_plugin_manifests(?string $plugins_dir = null): array {
	return harness_own_manifests($plugins_dir ?? PathHelper::getIncludePath('plugins'), 'plugin.json');
}

/** Every theme.json of our own, as harness_plugin_manifests() gives plugins. */
function harness_theme_manifests(?string $theme_dir = null): array {
	return harness_own_manifests($theme_dir ?? PathHelper::getIncludePath('theme'), 'theme.json');
}

/** The manifests one folder down from $dir, fixtures left out. Use the two above. */
function harness_own_manifests(string $dir, string $file): array {
	$out = array();
	foreach (glob(rtrim($dir, '/') . '/*/' . $file) ?: array() as $path) {
		$manifest = json_decode((string)@file_get_contents($path), true);
		if (!is_array($manifest)) {
			usleep(200000);
			clearstatcache(true, $path);
			if (!is_file($path)) {
				continue;
			}
			$manifest = json_decode((string)@file_get_contents($path), true);
		}
		if (!harness_is_fixture_manifest($manifest)) {
			$out[$path] = is_array($manifest) ? $manifest : null;
		}
	}
	return $out;
}

/** Remove a directory and everything in it, not following links out of it. */
function harness_remove_tree($path) {
	if (is_link($path) || !is_dir($path)) {
		@unlink($path);
		return;
	}
	foreach (scandir($path) ?: array() as $entry) {
		if ($entry !== '.' && $entry !== '..') {
			harness_remove_tree($path . '/' . $entry);
		}
	}
	@rmdir($path);
}

function harness_fixture_email($label) {
	$h = &$GLOBALS['__harness'];
	return 'harnesstest_' . strtolower($label) . '_' . $h['run_token'] . '@' . HARNESS_FIXTURE_DOMAIN;
}

/**
 * A valid 1x1 PNG no other file on this box shares: the same pixel every
 * time, with a random text chunk. A fixed picture's bytes dedup onto whatever
 * blob already holds them — on a workspace restored from another machine, one
 * offloaded to a bucket it cannot reach — so a test that stores a picture and
 * reads it back would be testing the box's leftovers instead of its own bytes.
 */
function harness_unique_png() {
	$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
	$data = "Comment\0" . bin2hex(random_bytes(8));
	$chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));
	// Before IEND, the last 12 bytes.
	return substr($png, 0, -12) . $chunk . substr($png, -12);
}

/**
 * The run token a fixture address carries, or '' when it carries none.
 * Inverse of harness_fixture_email(): the token is the 8 hex characters
 * before the '@'.
 */
function harness_fixture_email_token($email) {
	return preg_match('/_([0-9a-f]{8})@/', (string)$email, $m) ? $m[1] : '';
}

/**
 * The name of a standalone fixture row in one of the families
 * harness_named_fixture_families() lists: 'HarnessTest <label> [<run token>]'.
 * The prefix is what product code and the reclaim know a fixture by; the token
 * says which run made it, so another run neither deletes it nor counts it as a
 * leak while this one lives. The same label gives the same name within a run,
 * so a check that looks for the name builds it again with this function.
 *
 * The name is 23 characters longer than the label. Most name columns hold 100
 * or more; an API key's (apk_name) holds 32, so its label has 9 at most.
 */
function harness_fixture_name($label) {
	$h = &$GLOBALS['__harness'];
	return 'HarnessTest ' . $label . ' [' . $h['run_token'] . ']';
}

/**
 * The run token a fixture's name carries, or '' when it carries none. Inverse
 * of harness_fixture_name(): the last 8 hex characters in square brackets,
 * wherever they stand, since the code under test may add words after a name.
 */
function harness_fixture_name_token($name) {
	return preg_match('/^HarnessTest .*\[([0-9a-f]{8})\]/s', (string)$name, $m) ? $m[1] : '';
}

/**
 * Every run holds a lock on cache/tests/live/<run_token> for as long as its
 * process lives. The kernel releases it on any exit, SIGKILL included, so
 * "is the lock held?" is a true answer to "is that run still alive?" —
 * which is how another run tells a fixture still in use from one a dead run
 * left behind. Taken at boot, before the suite can make a fixture; the file
 * stays after the run so its fixtures read as dead, not unknown.
 *
 * That folder is this copy of the tree's own, and suites run from several
 * copies against one database. So a run of a tier that makes fixtures also
 * holds an advisory lock in the database, under its token
 * (harness_live_runs()), on a connection of its own: a suite may end the one
 * it shares with the site. The lock ends with the process, and leaves nothing
 * that says the run is dead, so from another copy a finished run is unknown.
 */
function harness_hold_run_lock() {
	$h = &$GLOBALS['__harness'];
	if (!empty($h['run_lock'])) return;
	if (in_array($h['meta']['tier'] ?? '', array('db', 'test-db', 'live'), true)) {
		try {
			$h['run_lock_db'] = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
			$q = $h['run_lock_db']->prepare("SELECT pg_advisory_lock_shared(hashtext('harness_run'), ?::bit(32)::int4)");
			$q->execute(array('x' . $h['run_token']));
		} catch (\Throwable $e) {
			harness_boot_note('  WARNING: no run lock in the database; runs in other copies of the tree will treat this run\'s fixtures by age: '
				. $e->getMessage() . "\n");
		}
	}
	try {
		$file = harness_shared_dir('live') . '/' . $h['run_token'];
		$fh = @fopen($file, 'c');
		if ($fh && flock($fh, LOCK_EX | LOCK_NB)) {
			$h['run_lock'] = $fh;   // kept open for the life of the process
			return;
		}
		harness_boot_note("  WARNING: could not hold the run lock at {$file}; other runs will treat this run's fixtures by age\n");
	} catch (\Throwable $e) {
		harness_boot_note('  WARNING: no run lock: ' . $e->getMessage() . "\n");
	}
}

/** The tokens of the runs holding their lock in the database now, from any copy of the tree, this one's included. */
function harness_live_runs(): array {
	try {
		$db = $GLOBALS['__harness']['run_lock_db'] ?? DbConnector::get_instance()->get_db_link();
		return $db->query("SELECT lpad(to_hex(objid::bigint), 8, '0') FROM pg_locks
			WHERE locktype = 'advisory' AND objsubid = 2 AND granted
			AND classid::bigint = (hashtext('harness_run')::bigint & 4294967295)")->fetchAll(PDO::FETCH_COLUMN);
	} catch (\Throwable $e) {
		return array();   // no database: the lock files are all there is
	}
}

/**
 * Hold the box's own scheduled-task passes off for the rest of this test.
 *
 * The site's cron runs utils/process_scheduled_tasks.php against this same
 * database every minute, and a pass treats a fixture as real work: it ran one
 * suite's fixture tasks and advanced another's fixture site copy, each a
 * failure seen only in a wide gate. A suite whose fixtures a scheduled task
 * would act on calls this before it makes them.
 *
 * The runner holds the 'pass' lock, shared, for a whole pass, and does nothing
 * when it finds the 'test_hold' lock held. So this takes the hold (shared:
 * several suites hold at once), then waits for a pass already under way to
 * end. Both locks end with this process's connection; nothing is released by
 * hand, so a killed test leaves no hold behind. The suite's own runner
 * subprocesses are marked through the environment and are not held.
 *
 * Returns false, having noted why, when the hold could not be taken; the suite
 * then runs as it did before the hold existed.
 */
function harness_hold_task_passes(): bool {
	$h = &$GLOBALS['__harness'];
	if (!empty($h['task_pass_hold'])) return true;
	try {
		$db = DbConnector::get_instance()->get_db_link();
		$db->query("SELECT pg_advisory_lock_shared(hashtext('scheduled_tasks'), hashtext('test_hold'))");
		putenv('JOINERY_TASK_PASS_HOLDER=1');
		$clear = false;
		for ($i = 0; $i < 900 && !$clear; $i++) {
			$clear = (bool)$db->query("SELECT pg_try_advisory_lock(hashtext('scheduled_tasks'), hashtext('pass'))")->fetchColumn();
			if ($clear) {
				$db->query("SELECT pg_advisory_unlock(hashtext('scheduled_tasks'), hashtext('pass'))");
			} else {
				usleep(100000);
			}
		}
		if (!$clear) {
			harness_boot_note("  WARNING: a scheduled-task pass was still running after 90 seconds; this test runs beside it\n");
			return false;
		}
		$h['task_pass_hold'] = true;
		return true;
	} catch (\Throwable $e) {
		harness_boot_note('  WARNING: scheduled-task passes are not held: ' . $e->getMessage() . "\n");
		return false;
	}
}

/**
 * Whether the run that minted $token is alive: 'live' (its lock is held, here
 * or in the database, or it is this run), 'dead' (its lock file is there and
 * neither lock is held), or 'unknown' (no file and no lock: a run that has ended
 * in another copy of the tree, or one whose file was swept). A file nobody holds
 * proves nothing by itself: a copy of the tree brings the files of runs still
 * alive where it was made. Callers treat 'unknown' by age.
 */
function harness_run_token_state($token) {
	$h = &$GLOBALS['__harness'];
	if (!preg_match('/^[0-9a-f]{8}$/', (string)$token)) return 'unknown';
	if ($token === $h['run_token']) return 'live';
	$held = harness_run_file_held($token);
	if ($held || in_array($token, harness_live_runs(), true)) return 'live';
	return $held === null ? 'unknown' : 'dead';
}

/** Whether the lock file of $token's run is held; null when this tree has no such file. */
function harness_run_file_held(string $token): ?bool {
	// 'r' never creates the file; flock(2) needs no write access.
	$fh = @fopen(PathHelper::getSiteRoot() . '/cache/tests/live/' . $token, 'r');
	if (!$fh) return null;
	$held = !flock($fh, LOCK_EX | LOCK_NB);
	fclose($fh);   // which lets the lock go
	return $held;
}

function harness_run_token_live($token) {
	return harness_run_token_state($token) === 'live';
}

/**
 * May this process delete delivered test mail at all?
 *
 * Three conditions, and the first is the one that matters: THIS IS A DELETE
 * PASS, so it must never run anywhere but the dev box.
 *
 *  - debug on. The platform's own dev/prod discriminator, the same one
 *    harness_enforce_env() trusts. env alone is NOT enough: deploy-tier tests
 *    declare `env: any` and run on customer production nodes via
 *    `run.php deploy`, so an env check would have let a permanent-delete sweep
 *    loose on a customer's database.
 *  - a tier that can actually send. `safe` promises "no persistent side
 *    effects" and cannot send mail without breaking that promise, so a delete
 *    pass there would earn nothing and cost the tier its contract. `deploy`
 *    reads only and assumes no repository.
 *  - a store alias to match. Without one there is nothing to recognise.
 *
 * The domain anchor on both patterns is the other half of the same care: a
 * customer's own mail to an address starting harnesstest_ at THEIR domain is
 * not ours to delete, and only HARNESS_FIXTURE_DOMAIN is ever minted here.
 */
function harness_mail_cleanup_allowed() {
	$h = &$GLOBALS['__harness'];

	if (trim((string)($h['test_recipient'] ?? '')) === '') {
		return false;
	}
	if (!in_array($h['meta']['tier'] ?? '', array('db', 'test-db', 'live'), true)) {
		return false;
	}
	if (!Globalvars::get_instance()->get_setting('debug')) {
		return false;
	}
	return class_exists('InboundEmailMessage');
}

/**
 * Remove the mail this run caused to be delivered and stored.
 *
 * A test run sends real mail. harness_boot() points it at the local relay and
 * redirects every recipient to the test store alias, so nothing reaches a
 * person — but the relay is a real mail server, so those messages are really
 * delivered and land in iem_inbound_email_messages addressed to an address no
 * alias claims. Nothing then removes them: unmatched mail sits in no mailbox,
 * so nobody trashes it. Left alone the suites deposit ~1,550 messages a month
 * into dev's Unmatched box.
 *
 * Two shapes are ours, and only these two:
 *  - the test store alias, holding everything email_test_mode redirected;
 *  - harness_fixture_email() addresses, which receive mail sent by a process
 *    this one cannot configure. A dev-web suite makes its requests inside
 *    Apache, which reads the site's real email settings and sends for real, so
 *    the redirect above never applies to it — but the recipient is still a
 *    fixture address, and that is enough to recognise it here.
 *
 * Bounded to mail received since this run booted, so it can only ever remove
 * what this run could have caused. Restricted to NULL-alias rows, so a suite
 * that delivers into a real mailbox on purpose keeps its evidence.
 *
 * Deletion goes through permanent_delete() per row, which reclaims the
 * attachment Files and the stored raw object; a bulk DELETE would leak both.
 *
 * BOTH passes match on iem_recipient as plaintext, which is true today only
 * because an inbound row never seals it — it is the receiving address, routing
 * metadata rather than content, even on an otherwise sealed row. iem_recipient
 * IS in $sealed_fields for the outbound case, so if unmatched-mail sealing ever
 * extends that to inbound (specs/mailbox_unmatched_sealing.md), both passes
 * quietly stop matching and the accumulation returns with nothing failing.
 *
 * Teardown alone does not empty the box, and measurement is what says so:
 * delivery is asynchronous, and a suite that sends on its way out is still
 * being delivered when teardown finishes. Registering this first (LIFO makes it
 * the LAST teardown step) buys every spare moment and is not enough — a real
 * run was observed leaving one message that arrived seconds after the sweep.
 *
 * So it runs at BOTH ends, and the boot pass is the one that actually collects
 * stragglers: what the previous run sent has certainly landed by the time the
 * next one starts. See harness_cleanup_stale_delivered_mail().
 */
function harness_cleanup_delivered_mail() {
	$h = &$GLOBALS['__harness'];

	if (!harness_mail_cleanup_allowed()) {
		return;
	}

	$recipient = trim((string)$h['test_recipient']);
	$token = $h['run_token'];
	$since = $h['started_utc'];

	try {
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT iem_inbound_email_message_id AS id
		          FROM iem_inbound_email_messages
		         WHERE iem_iea_inbound_email_alias_id IS NULL
		           AND iem_direction = 'inbound'
		           AND iem_received_time >= ?
		           AND (iem_recipient = ? OR iem_recipient LIKE ?)";
		$q = $db->prepare($sql);
		$q->execute(array($since, $recipient,
			'harnesstest\_%\_' . $token . '@' . HARNESS_FIXTURE_DOMAIN));
		$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	} catch (\Throwable $e) {
		harness_teardown_problem("could not look up delivered test mail: " . $e->getMessage() . "");
		return;
	}

	$removed = 0;
	foreach ($ids as $id) {
		try {
			$msg = new InboundEmailMessage((int)$id, TRUE);
			if (!$msg->key) { continue; }
			$msg->permanent_delete();
			$removed++;
		} catch (\Throwable $e) {
			// One unreclaimable message must not cost the rest their cleanup,
			// and must never fail the test that has already passed.
			harness_teardown_problem("could not remove delivered test mail $id: " . $e->getMessage() . "");
		}
	}
	if ($removed) {
		echo "  cleaned up $removed delivered test message(s)\n";
	}
}

/**
 * Collect what earlier runs left behind, at boot.
 *
 * This is the half that actually works, and the reason is timing rather than
 * cleverness: mail a previous run sent has certainly been delivered by the time
 * the next run starts, whereas mail THIS run sends may still be in flight when
 * its own teardown fires. The end-of-run pass takes what it can reach; this one
 * takes the rest, one run later.
 *
 * Two differences from the teardown pass, both deliberate:
 *
 *  - it matches ANY fixture address, not just this run's, because the whole
 *    point is collecting somebody else's leftovers;
 *  - it therefore refuses to touch anything recent. SETTLE_SECONDS is a floor,
 *    not a delay: a suite asserting on mail it just sent does so within seconds,
 *    and lanes run alongside each other, so anything younger than the floor may
 *    belong to a run still in progress. Older than that and no live assertion
 *    can be depending on it.
 *
 * The gap between the two passes — a straggler younger than the floor when the
 * next run boots — closes on the run after that, and mailbox_unmatched_retention_days
 * is the long backstop under both.
 */
function harness_cleanup_stale_delivered_mail() {
	$h = &$GLOBALS['__harness'];

	// Old enough that no in-flight suite can still be asserting on it.
	$settle_seconds = 600;

	if (!harness_mail_cleanup_allowed()) {
		return;
	}

	$recipient = trim((string)$h['test_recipient']);

	try {
		$db = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT iem_inbound_email_message_id AS id
		          FROM iem_inbound_email_messages
		         WHERE iem_iea_inbound_email_alias_id IS NULL
		           AND iem_direction = 'inbound'
		           AND iem_received_time < ?
		           AND (iem_recipient = ? OR iem_recipient LIKE ?)
		         LIMIT 500";
		$q = $db->prepare($sql);
		$q->execute(array(
			gmdate('Y-m-d H:i:s', time() - $settle_seconds),
			$recipient,
			'harnesstest\_%@' . HARNESS_FIXTURE_DOMAIN,
		));
		$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	} catch (\Throwable $e) {
		echo "  WARNING: could not look up stale test mail: " . $e->getMessage() . "\n";
		return;
	}

	$removed = 0;
	foreach ($ids as $id) {
		try {
			$msg = new InboundEmailMessage((int)$id, TRUE);
			if (!$msg->key) { continue; }
			$msg->permanent_delete();
			$removed++;
		} catch (\Throwable $e) {
			// Never fail a run over housekeeping for a previous one.
			echo "  WARNING: could not remove stale test mail $id: " . $e->getMessage() . "\n";
		}
	}
	if ($removed) {
		echo "  cleaned up $removed stale test message(s) from earlier runs\n";
	}
}

/**
 * Create a test user at the given permission level, registered for cleanup.
 * Email is unique per $suffix AND per process: the random run token means a
 * leftover user from a killed run (SIGKILL skips teardown) can never collide
 * with the next run's same-suffix fixture ("email already been used").
 */
function make_user($suffix, $permission = 0) {
	// Building a fixture is its own unit of work: every value below is generated
	// right here, so none of it can be sealed content this suite decrypted
	// earlier. Without the boundary, any suite that reads protected data before
	// creating its next user would be refused by the hot-turn rule
	// (includes/SealedEgressGuard.php) for a write that leaks nothing.
	require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
	return SealedEgressGuard::isolate(function () use ($suffix, $permission) {
		return make_user_row($suffix, $permission);
	});
}

function make_user_row($suffix, $permission = 0) {
	require_once(PathHelper::getIncludePath('data/users_class.php'));
	// Every call is a new person, and no two accounts share an address (the
	// model refuses it): a label used before in this run gets a numbered
	// address. The first use keeps harness_fixture_email($suffix) exactly.
	static $labels_used = array();
	$label = strtolower((string)$suffix);
	$labels_used[$label] = ($labels_used[$label] ?? 0) + 1;
	$address_label = $labels_used[$label] === 1 ? $suffix : $suffix . '_' . $labels_used[$label];
	$user = new User(NULL);
	$user->set('usr_first_name', 'HarnessTest');
	$user->set('usr_last_name', 'User' . $suffix);
	$user->set('usr_email', harness_fixture_email($address_label));
	$user->set('usr_password', User::GeneratePassword('TestPassword_' . $suffix));
	$user->set('usr_permission', $permission);
	$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
	// A harness user is a usable user: activated, so it can sign in through
	// either door when activation_required_login is on. Tests about the
	// activation gate itself set usr_is_activated back to false explicitly.
	$user->set('usr_is_activated', true);
	// And already past onboarding, for the same reason. The first-login setup
	// wizard interrupts EVERY page for an account that has never dismissed it
	// while the deployment has outstanding steps (SetupSteps::shouldInterrupt),
	// so without this a fixture's web session is redirected to /setup before it
	// ever reaches the page under test — which reads as a login failure, or as
	// a permission gate answering 302 instead of 401, in whichever suite hits
	// it. It has seen every step, too, or a step it was never shown would bring
	// the wizard back (SetupSteps::unseenSteps). Tests about the wizard itself
	// clear these back to null explicitly.
	SetupSteps::markPastOnboarding($user);
	$user->save();
	$user->load();
	harness_register_user($user);
	return $user;
}

/**
 * Create a machine API key for $user_id ($permission: 1=read, 2=write, 3=r+w,
 * 4=+delete), registered for cleanup. Returns ['api_key'=>ApiKey,'secret_key'=>plaintext].
 */
function make_machine_key($user_id, $name, $permission = 4) {
	require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
	$secret_plaintext = 'secret_' . LibraryFunctions::random_string(16);
	$key = new ApiKey(NULL);
	$key->set('apk_usr_user_id', $user_id);
	$key->set('apk_name', $name);
	$key->set('apk_public_key', 'public_' . LibraryFunctions::random_string(16));
	$key->set('apk_secret_key', ApiKey::GenerateKey($secret_plaintext));
	$key->set('apk_type', ApiKey::TYPE_MACHINE);
	$key->set('apk_permission', $permission);
	$key->set('apk_is_active', TRUE);
	$key->save();
	$key->load();
	harness_register_key_id($key->key);
	return array('api_key' => $key, 'secret_key' => $secret_plaintext);
}

/**
 * The fixture families that label themselves by name, one row each:
 * [class, table, name column, birth column or null, LIKE pattern]. The
 * pattern is 'HarnessTest ' for display names, 'harnesstest_' /
 * 'harnesstest-' where the value is an address part or a hostname and cannot
 * hold a space. A display name is made by harness_fixture_name() and carries
 * its run's token; the address parts and hostnames carry none. The order is
 * the reclaim's: a row goes before whatever it points at, so a node goes
 * before its host and its backup target, history before its target, an event
 * before its location, a page before its blocks.
 *
 * harness_cleanup_stale_fixtures() reclaims these and referential_integrity
 * names any that survive. That gate also fails a suite that names a fixture
 * 'HarnessTest ...' in a table missing here, which is how a family stays
 * covered: a table left off this list keeps every row a killed run strands.
 */
function harness_named_fixture_families() {
	return array(
		array('InboundEmailDomain', 'ied_inbound_email_domains', 'ied_domain', 'ied_create_time', 'harnesstest-%'),
		array('InboundEmailAlias', 'iea_inbound_email_aliases', 'iea_alias', 'iea_create_time', 'harnesstest\\_%'),
		array('InboundImapAccount', 'iia_inbound_imap_accounts', 'iia_username', 'iia_create_time', 'harnesstest\\_%'),
		array('MailboxRelay', 'mrl_mailbox_relays', 'mrl_name', 'mrl_create_time', 'HarnessTest %'),
		array('InboundEmailMessage', 'iem_inbound_email_messages', 'iem_subject', 'iem_create_time', 'HarnessTest %'),
		array('Event', 'evt_events', 'evt_name', 'evt_create_time', 'HarnessTest %'),
		array('Location', 'loc_locations', 'loc_name', 'loc_create_time', 'HarnessTest %'),
		array('Survey', 'svy_surveys', 'svy_name', 'svy_create_time', 'HarnessTest %'),
		array('Question', 'qst_questions', 'qst_question', 'qst_create_time', 'HarnessTest %'),
		array('Group', 'grp_groups', 'grp_name', 'grp_create_time', 'HarnessTest %'),
		array('Product', 'pro_products', 'pro_name', null, 'HarnessTest %'),
		array('BookingType', 'bty_booking_types', 'bty_name', 'bty_create_time', 'HarnessTest %'),
		array('Email', 'eml_emails', 'eml_subject', null, 'HarnessTest %'),
		array('EmailTemplate', 'emt_email_templates', 'emt_name', 'emt_create_time', 'HarnessTest %'),
		array('MailingList', 'mlt_mailing_lists', 'mlt_name', 'mlt_create_time', 'HarnessTest %'),
		array('DirectMessage', 'dmg_direct_messages', 'dmg_subject', 'dmg_create_time', 'HarnessTest %'),
		array('SignalReceiver', 'sgr_signal_receivers', 'sgr_name', 'sgr_create_time', 'HarnessTest %'),
		array('Post', 'pst_posts', 'pst_title', 'pst_create_time', 'HarnessTest %'),
		array('Page', 'pag_pages', 'pag_title', 'pag_create_time', 'HarnessTest %'),
		array('PageContent', 'pac_page_contents', 'pac_title', 'pac_create_time', 'HarnessTest %'),
		array('ApiKey', 'apk_api_keys', 'apk_name', 'apk_create_time', 'HarnessTest %'),
		array('Recipe', 'rcp_recipes', 'rcp_name', 'rcp_create_time', 'HarnessTest %'),
		array('DataRootEscrow', 'dre_data_root_escrows', 'dre_hostname', 'dre_create_time', 'HarnessTest %'),
		array('ManagedNode', 'mgn_managed_nodes', 'mgn_name', 'mgn_create_time', 'HarnessTest %'),
		array('ManagedHost', 'mgh_managed_hosts', 'mgh_name', 'mgh_create_time', 'HarnessTest %'),
		array('FleetHandMachine', 'fhm_fleet_hand_machines', 'fhm_name', 'fhm_create_time', 'HarnessTest %'),
		array('CustomerCloudAccount', 'cca_customer_cloud_accounts', 'cca_account_name', 'cca_create_time', 'HarnessTest %'),
		array('OperatorCloudAccount', 'oca_operator_cloud_accounts', 'oca_account_name', 'oca_create_time', 'HarnessTest %'),
		array('BackupHistory', 'bkh_backup_history', 'bkh_target_name', 'bkh_create_time', 'HarnessTest %'),
		array('BackupTarget', 'bkt_backup_targets', 'bkt_name', 'bkt_create_time', 'HarnessTest %'),
		array('Video', 'vid_videos', 'vid_title', 'vid_create_time', 'HarnessTest %'),
	);
}

/** Whether any run other than this one is alive now (holds its run lock). */
function harness_other_run_live() {
	if (array_diff(harness_live_runs(), array($GLOBALS['__harness']['run_token']))) {
		return true;
	}
	foreach ((array)glob(PathHelper::getSiteRoot() . '/cache/tests/live/*') as $file) {
		if (is_file($file) && basename($file) !== $GLOBALS['__harness']['run_token'] && harness_run_file_held(basename($file))) {
			return true;
		}
	}
	return false;
}

/**
 * What the PHP suites name a scratch database, before the process id. The names
 * are spelled out: a site's own database is dropped by nobody's pattern. The
 * shell gates make theirs as postgres, which the site's role may not drop.
 */
const HARNESS_SCRATCH_DATABASES = array('jy_stream', 'jy_objects', 'jy_sst', 'jy_dest_switch', 'jy_vobj', 'jy_bring_back',
	'jy_restore_objects', 'jy_broker', 'jy_test_hold', 'jy_schema_check', 'jy_site_db');

/**
 * The process a scratch database is named for (jy_stream_4711, and the
 * __restoring or _staging twin of one), or 0 for any other name.
 */
function harness_scratch_database_pid(string $name): int {
	return preg_match('~^(?:' . implode('|', HARNESS_SCRATCH_DATABASES) . ')_([1-9]\d{0,6})(?:__restoring|_staging)?$~D', $name, $m) ? (int)$m[1] : 0;
}

/**
 * Whether a process is gone for certain. The kernel is asked, not /proc alone:
 * a fenced PHP service (ProtectProc) is not shown other accounts' processes
 * there. A signal refused for want of permission still names a live process.
 */
function harness_process_is_gone(int $pid): bool {
	if ($pid <= 0 || !function_exists('posix_kill') || is_dir('/proc/' . $pid)) return false;
	return !posix_kill($pid, 0) && posix_get_last_error() === 3;   // ESRCH: no such process
}

/**
 * Drop the scratch databases of suites that were killed: named for a process
 * that is gone, and owned by the role this suite is connected as.
 */
function harness_reclaim_scratch_databases(PDO $db): void {
	try {
		foreach ($db->query("SELECT datname FROM pg_database WHERE NOT datistemplate AND datname LIKE 'jy\\_%'
				AND pg_has_role(current_user, datdba, 'USAGE')")->fetchAll(PDO::FETCH_COLUMN) as $name) {
			$pid = harness_scratch_database_pid($name);
			if ($pid === 0 || !harness_process_is_gone($pid)) continue;
			try {
				$db->exec('DROP DATABASE IF EXISTS "' . $name . '"');
				harness_boot_note("  reclaimed scratch database {$name} (a killed run's leftover)\n");
			} catch (\Throwable $e) {
				harness_boot_note("  WARNING: could not reclaim scratch database {$name}: " . $e->getMessage() . "\n");
			}
		}
	} catch (\Throwable $e) {
		harness_boot_note("  WARNING: scratch database lookup failed: " . $e->getMessage() . "\n");
	}
}

/**
 * Reclaim fixture rows a KILLED run left behind.
 *
 * Teardown runs on a clean finish, on a crash, and (via the SIGTERM handler
 * above) on the runner's timeout — but a plain SIGKILL skips all three, and
 * this box runs several agents that interrupt runs all day. The stranded rows
 * then red the referential_integrity gate until a person deletes them by
 * hand, which had become a recurring chore. So the harness collects its own
 * dead, on the delivered-mail sweep's two-pass philosophy: teardown takes
 * what its own run made; this boot-time pass takes what earlier KILLED runs
 * left.
 *
 * Several agents run suites on this box at once, so what makes it safe is
 * knowing which run is alive. A fixture user's address
 * (harness_fixture_email()) and a named row's name (harness_fixture_name())
 * carry their run's token, and every run holds a lock for its token while it
 * lives (harness_hold_run_lock()): a row whose run is dead is reclaimed at
 * once, one whose run is live is never touched, and one that carries no token,
 * or a token with no lock file, is reclaimed only past the two-hour floor (no
 * suite process outlives its timeout cap: HARNESS_TIMEOUT_MAX, or
 * HARNESS_TIMEOUT_MAX_LIVE for a live suite), or, in a table with no birth
 * column to age by, only while no other run is alive. Deletion goes through
 * each model's permanent_delete(), so declared cascades run and nothing is
 * orphaned. Gated like the mail sweep: never without debug (production), and
 * never from a tier that promises no side effects — which keeps
 * referential_integrity (tier safe) a pure read; it applies the same
 * liveness rule, so another run's fixtures in flight are not a red there.
 */
function harness_cleanup_stale_fixtures() {
	$h = &$GLOBALS['__harness'];
	if (!in_array($h['meta']['tier'] ?? '', array('db', 'test-db', 'live'), true)) return;
	try {
		if (!Globalvars::get_instance()->get_setting('debug')) return;
	} catch (\Throwable $e) { return; }
	if (!class_exists('User')) return;

	$floor = gmdate('Y-m-d H:i:s', time() - HARNESS_STALE_FIXTURE_SECONDS);
	$db = DbConnector::get_instance()->get_db_link();

	// Before every other family: a dead plugin's delete rule names a table that
	// may be gone, and then every delete of a user is refused.
	harness_reclaim_sandbox_fixtures($db);

	// The self-labelling families (harness_named_fixture_families()), BEFORE
	// the users: a stale fixture user who is the sole member of a protected
	// mailbox cannot be deleted while that mailbox stands (the grant refuses,
	// correctly), and the mailbox is fixture debris too. Deleting the alias
	// first cascades its grants and feeds; the user then goes cleanly. A
	// class that does not resolve here (inactive plugin) is skipped: its rows
	// cannot be deleted with their cascades honoured, and the gate still
	// names them. A row is judged by the run its name names; one that names
	// no run this box knows goes by the floor, and in a table with no birth
	// column only while no other run is alive to own it.
	$other_run_live = null;
	foreach (harness_named_fixture_families() as $f) {
		list($cls, $table, $name_col, $created_col, $pattern) = $f;
		if (!class_exists($cls)) continue;
		if (!property_exists($cls, 'tablename') || $cls::$tablename !== $table) continue;
		try {
			$pkey_col = $cls::$pkey_column;
			$past_floor = $created_col === null ? 'FALSE' : "({$created_col} IS NOT NULL AND {$created_col} < ?)";
			$q = $db->prepare("SELECT {$pkey_col}, {$name_col}, {$past_floor} AS past_floor FROM {$table} WHERE {$name_col} LIKE ?");
			$q->execute($created_col === null ? array($pattern) : array($floor, $pattern));
			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$state = harness_run_token_state(harness_fixture_name_token($row[$name_col]));
				if ($state === 'live') continue;
				if ($state === 'unknown') {
					if ($created_col === null) {
						if ($other_run_live === null) $other_run_live = harness_other_run_live();
						if ($other_run_live) continue;
					} elseif (!$row['past_floor']) {
						continue;
					}
				}
				try {
					$id = (int)$row[$pkey_col];
					$obj = new $cls($id, TRUE);
					if (!$obj->key) { continue; }
					$obj->permanent_delete();
					harness_boot_note("  reclaimed stale fixture row {$table}#{$id} (" . $row[$name_col] . ")\n");
				} catch (\Throwable $e) {
					harness_boot_note("  WARNING: could not reclaim {$table} row: " . $e->getMessage() . "\n");
				}
			}
		} catch (\Throwable $e) {
			harness_boot_note("  WARNING: stale fixture lookup in {$table} failed: " . $e->getMessage() . "\n");
		}
	}

	// Users, by their run's liveness. A run whose lock is free is dead, so its
	// users go now whatever their age. A token with no lock file falls back to
	// the floor, judged by usr_terms_accepted_time, which every make_user_row()
	// fixture stamps at creation; the rare fixture whose suite cleared it is
	// left for referential_integrity to name.
	try {
		$q = $db->prepare("SELECT usr_user_id, usr_email,
				(usr_terms_accepted_time IS NOT NULL AND usr_terms_accepted_time < ?) AS past_floor
			FROM usr_users WHERE usr_email LIKE 'harnesstest\\_%'");
		$q->execute(array($floor));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$state = harness_run_token_state(harness_fixture_email_token($row['usr_email']));
			if ($state === 'live') continue;
			if ($state === 'unknown' && !$row['past_floor']) continue;
			try {
				harness_reclaim_sole_held_mailboxes((int)$row['usr_user_id']);
				// A fixture user who owns a scoped key cannot be deleted while
				// it is live (User::refuse_while_scoped_key_is_live), so its
				// keys go first; they are fixtures too.
				foreach (new MultiApiKey(array('user_id' => (int)$row['usr_user_id'])) as $fixture_key) {
					$fixture_key->permanent_delete();
				}
				// Nor while it owns a registered domain (the rule prevents it),
				// and a killed managed-domain suite leaves its fixture domains.
				if (class_exists('MultiRegisteredDomain')) {
					foreach (new MultiRegisteredDomain(array('user_id' => (int)$row['usr_user_id'])) as $fixture_domain) {
						$fixture_domain->permanent_delete();
					}
				}
				$u = new User((int)$row['usr_user_id'], TRUE);
				if ($u->key) { harness_delete_through_model($u); }
				harness_boot_note("  reclaimed stale fixture user " . $row['usr_email'] . " (a killed run's leftover)\n");
			} catch (\Throwable $e) {
				harness_boot_note("  WARNING: could not reclaim stale fixture user " . $row['usr_email'] . ": " . $e->getMessage() . "\n");
			}
		}
	} catch (\Throwable $e) {
		harness_boot_note("  WARNING: stale fixture user lookup failed: " . $e->getMessage() . "\n");
	}

	harness_reclaim_scratch_databases($db);

	// Lock files of runs dead a day or more. Removed only while this process
	// holds the lock, so a live run's file can never go.
	foreach ((array)glob(PathHelper::getSiteRoot() . '/cache/tests/live/*') as $file) {
		if (!is_file($file) || filemtime($file) > time() - 86400) continue;
		$fh = @fopen($file, 'r');
		if (!$fh) continue;
		if (flock($fh, LOCK_EX | LOCK_NB)) {
			@unlink($file);
			flock($fh, LOCK_UN);
		}
		fclose($fh);
	}
}

/**
 * Sandboxed plugin fixtures a killed run left (tests/lib/sandbox.php): tables,
 * delete rules, a registry row and its folder in plugins/, all under a name
 * that starts with hts. A name is alive while its folder here is younger than
 * HARNESS_STALE_FIXTURE_SECONDS or a process holds its lock: suites also run
 * from other copies of the tree, whose folders are not here, and a suite may
 * put a folder here for the root step to make its user for, which takes a minute
 * (sandbox_fence_ready()). The lock is held while a dead name is cleared, so a run
 * starting on it waits.
 */
function harness_reclaim_sandbox_fixtures($db): void {
	try {
		$names = array();
		foreach ($db->query("SELECT plg_name FROM plg_plugins WHERE plg_name LIKE 'hts%'")->fetchAll(PDO::FETCH_COLUMN) as $plugin) {
			$names[(string)$plugin] = true;
		}
		$tables = $db->query("SELECT relname FROM pg_class WHERE relname LIKE 'sbx\\_hts%' AND relkind IN ('r', 'S')
			UNION SELECT del_source_table FROM del_deletion_rules WHERE del_source_table LIKE 'sbx\\_hts%'
			UNION SELECT del_target_table FROM del_deletion_rules WHERE del_target_table LIKE 'sbx\\_hts%'")->fetchAll(PDO::FETCH_COLUMN);
		foreach ($tables as $table) {
			if (preg_match('~^sbx_(hts[a-z0-9_]*?)__[a-z0-9_]+$~D', (string)$table, $m)) {
				$names[$m[1]] = true;
			}
		}
		$plugins = PathHelper::getIncludePath('plugins');
		foreach (glob($plugins . '/hts*', GLOB_ONLYDIR) ?: array() as $folder) {
			$names[basename($folder)] = true;
		}
		if (!$names) return;
		require_once(__DIR__ . '/sandbox.php');
		foreach (array_keys($names) as $name) {
			$name = (string)$name;
			if (!preg_match('~^hts[a-z0-9_]*$~D', $name)) continue;
			$folder = $plugins . '/' . $name;
			$written = is_dir($folder) ? max((int)@filemtime($folder), (int)@filemtime($folder . '/manifest.json')) : 0;
			// Only a sandboxed plugin's folder is a fixture's: one with a plugin.json is somebody's plugin.
			if ($written > time() - HARNESS_STALE_FIXTURE_SECONDS || is_file($folder . '/plugin.json')) continue;
			$lock = sandbox_name_lock($name, false);
			if ($lock === null) continue;
			try {
				sandbox_clear_fixture_rows($name);
				if (is_dir($folder)) harness_remove_tree($folder);
				harness_boot_note("  reclaimed stale sandbox fixture " . $name . " (a killed run's leftover)\n");
			} finally {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
	} catch (\Throwable $e) {
		harness_boot_note("  WARNING: stale sandbox fixture sweep failed: " . $e->getMessage() . "\n");
	}
}

/**
 * A line from the boot-time reclaim, to STDERR. Never stdout: harness_boot()
 * runs before a suite starts its PHP session, and any stdout byte there makes
 * session_start() fail with "headers already sent" — every vault suite then
 * skips and reports a failure that has nothing to do with it.
 */
function harness_boot_note(string $line): void {
	fwrite(STDERR, $line);
}

/**
 * The mailboxes a stale fixture user alone holds, and the domains it owns
 * that nothing else then uses — removed before the user. A protected mailbox
 * refuses to lose its only holder (InboundEmailMailboxGrant::grant_set_error),
 * so a killed run that made its own mailbox under any name leaves a user the
 * reclaim cannot delete, and it would stay forever. Only a mailbox made after
 * the fixture user was (its usr_terms_accepted_time stamps its birth), whose
 * one grant is that user's, is taken: a real mailbox never has a harness user
 * as its sole member. Deleting the alias through its model cascades its grants
 * and feeds.
 */
function harness_reclaim_sole_held_mailboxes(int $user_id): void {
	if (!class_exists('InboundEmailAlias') || !class_exists('InboundEmailDomain')) return;
	$db = DbConnector::get_instance()->get_db_link();
	try {
		$q = $db->prepare("SELECT a.iea_inbound_email_alias_id, a.iea_ied_inbound_email_domain_id FROM iea_inbound_email_aliases a
			JOIN usr_users u ON u.usr_user_id = ?
			WHERE a.iea_create_time >= u.usr_terms_accepted_time
			  AND EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id AND g.ieg_usr_user_id = ?)
			  AND NOT EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g WHERE g.ieg_iea_inbound_email_alias_id = a.iea_inbound_email_alias_id AND g.ieg_usr_user_id <> ?)");
		$q->execute(array($user_id, $user_id, $user_id));
		$domains = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$alias = new InboundEmailAlias((int)$row['iea_inbound_email_alias_id'], TRUE);
			if (!$alias->key) continue;
			$label = $alias->get_full_address();
			$alias->permanent_delete();
			$domains[(int)$row['iea_ied_inbound_email_domain_id']] = true;
			harness_boot_note("  reclaimed stale fixture mailbox {$label} (held by fixture user {$user_id} alone)\n");
		}
		foreach (array_keys($domains) as $domain_id) {
			$d = $db->prepare("SELECT 1 FROM ied_inbound_email_domains d WHERE d.ied_inbound_email_domain_id = ? AND d.ied_owner_usr_user_id = ?
				AND NOT EXISTS (SELECT 1 FROM iea_inbound_email_aliases a WHERE a.iea_ied_inbound_email_domain_id = d.ied_inbound_email_domain_id)");
			$d->execute(array($domain_id, $user_id));
			if ($d->fetchColumn()) {
				$domain = new InboundEmailDomain($domain_id, TRUE);
				if ($domain->key) {
					$name = (string)$domain->get('ied_domain');
					$domain->permanent_delete();
					harness_boot_note("  reclaimed stale fixture domain {$name} (owned by fixture user {$user_id}, now empty)\n");
				}
			}
		}
	} catch (\Throwable $e) {
		harness_boot_note("  WARNING: could not reclaim the mailboxes of fixture user {$user_id}: " . $e->getMessage() . "\n");
	}
}

/**
 * The model class that owns a table, or null if nothing claims it.
 *
 * Discovery is expensive and the answer cannot change inside a run, so it is
 * built once, on the first teardown that asks.
 */
function harness_model_class_for_table($table) {
	$h = &$GLOBALS['__harness'];
	if (!isset($h['table_models'])) {
		$h['table_models'] = array();
		try {
			$classes = LibraryFunctions::discover_model_classes(array(
				'require_tablename' => true,
				'require_field_specifications' => true,
				'include_plugins' => true,
			));
			foreach ($classes as $class) { $h['table_models'][$class::$tablename] = $class; }
		} catch (\Throwable $e) {
			// No discovery, no delegation: every registration falls back to SQL.
		}
	}
	return $h['table_models'][$table] ?? null;
}

/**
 * Register a created row for teardown (deleted LIFO with everything else).
 *
 * Deleted through its model class wherever one owns the table, because a flat
 * DELETE reaches exactly one row: declared cascades do not run, and an override
 * like InboundEmailMessage::permanent_delete() never gets to reclaim the bytes
 * its rows point at. A parent registered this way used to leave its children
 * behind for good — invisible, because an undeclared parent link has no foreign
 * key for the referential-integrity gate to notice.
 *
 * The flat DELETE remains the fallback, for a table no model claims and for a
 * model that refuses the delete (a 'prevent' rule, a ceremony a test cannot
 * perform). That is the old behaviour, so nothing a suite could clean before
 * stops being cleaned now — it just says so on the way past. Before it runs,
 * the rows tied to it go and the table's set_value and null rules are applied
 * (harness_apply_reference_rules()).
 */
function harness_register_row($table, $pkey_column, $id) {
	harness_defer(function () use ($table, $pkey_column, $id) {
		$class = harness_model_class_for_table($table);
		if ($class !== null && class_exists($class)) {
			try {
				$obj = new $class((int)$id, TRUE);
				if (!$obj->key) { return; }
				$obj->permanent_delete();
				return;
			} catch (\Throwable $e) {
				echo "  NOTE: $class#$id would not delete through the model ("
					. $e->getMessage() . "); falling back to SQL\n";
			}
		}
		$db = DbConnector::get_instance()->get_db_link();
		try {
			if ($db->inTransaction()) { $db->rollBack(); }
			harness_apply_reference_rules($table, (int)$id);
			$q = $db->prepare("DELETE FROM $table WHERE $pkey_column = ?");
			$q->execute(array($id));
		} catch (\Throwable $e) {
			harness_teardown_problem("could not delete $table row $id: " . $e->getMessage() . "");
		}
	});
}

/**
 * The flat DELETE's stand-in for the rules permanent_delete() would apply to
 * rows that point at this one: every set_value and null rule recorded for the
 * table re-points or clears those references first, so a fixture removed by
 * SQL leaves no row naming an id that no longer exists (an event log row
 * still naming a deleted user, say), and rows that go with it when the model
 * deletes it go here too (a deleted group's members).
 */
function harness_apply_reference_rules($table, int $id): void {
	$db = DbConnector::get_instance()->get_db_link();
	try {
		$q = $db->prepare("SELECT del_target_table, del_target_column, del_action, del_action_value
			FROM del_deletion_rules WHERE del_source_table = ? AND del_action IN ('set_value', 'null')");
		$q->execute(array($table));
		$rules = $q->fetchAll(PDO::FETCH_ASSOC);
	} catch (\Throwable $e) {
		return; // no rules table on this install: nothing to apply
	}
	// A prevent rule is why the model refused: rows still point at this
	// fixture. They were made by this run (nothing else knew the fixture), so
	// they go first, and with them the rows permanent_delete() would have taken
	// (its cascade and permanent_delete rules), all through their own model so their cascades run. A
	// flat DELETE of the fixture alone would leave them naming an id that no
	// longer exists.
	try {
		$q = $db->prepare("SELECT del_target_table, del_target_column FROM del_deletion_rules
			WHERE del_source_table = ? AND del_action IN ('prevent', 'permanent_delete', 'cascade') ORDER BY del_action DESC");
		$q->execute(array($table));
		$child_rules = $q->fetchAll(PDO::FETCH_ASSOC);
	} catch (\Throwable $e) {
		$child_rules = array();
	}
	foreach ($child_rules as $rule) {
		$target = $rule['del_target_table'];
		$column = $rule['del_target_column'];
		if (!preg_match('/^[a-z0-9_]+$/', $target . $column)) continue;
		$child_class = harness_model_class_for_table($target);
		try {
			if ($child_class === null || !class_exists($child_class)) {
				$db->prepare("DELETE FROM $target WHERE $column = ?")->execute(array($id));
				continue;
			}
			$pkey = $child_class::$pkey_column;
			$q = $db->prepare("SELECT $pkey FROM $target WHERE $column = ?");
			$q->execute(array($id));
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $child_id) {
				$child = new $child_class((int)$child_id, TRUE);
				if ($child->key) { $child->permanent_delete(); }
			}
		} catch (\Throwable $e) {
			harness_teardown_problem("could not remove the $target rows that point at $table row $id: " . $e->getMessage() . "");
		}
	}
	foreach ($rules as $rule) {
		$target = $rule['del_target_table'];
		$column = $rule['del_target_column'];
		if (!preg_match('/^[a-z0-9_]+$/', $target . $column)) continue;
		$value = $rule['del_action'] === 'null' ? null : $rule['del_action_value'];
		try {
			$db->prepare("UPDATE $target SET $column = ? WHERE $column = ?")->execute(array($value, $id));
		} catch (\Throwable $e) {
			harness_teardown_problem("could not apply the $target.$column rule for $table row $id: " . $e->getMessage() . "");
		}
	}
}

/**
 * Register a created model for teardown by class name.
 *
 * Same delete as harness_register_row(), addressed by class rather than table.
 * Use it where the fixture came back from production code as a bare id and the
 * table it landed in is an implementation detail of that code.
 */
function harness_register_model($class, $id) {
	harness_defer(function () use ($class, $id) {
		try {
			if (!class_exists($class)) {
				harness_teardown_problem("cannot delete $class#$id at teardown: class does not resolve");
				return;
			}
			$obj = new $class((int)$id, TRUE);
			if (!$obj->key) { return; }
			$obj->permanent_delete();
		} catch (\Throwable $e) {
			harness_teardown_problem("could not delete $class row $id: " . $e->getMessage() . "");
		}
	});
}

/**
 * Permanently delete a row a test made, and once more when a table a deletion
 * rule names was gone (SQLSTATE 42P01). The rules are read first and the rows
 * in each table counted after, and a suite that removes a plugin of its own in
 * between takes table and rule with it. Any other failure is the caller's, and
 * so is a second one.
 */
function harness_delete_through_model($row) {
	try {
		$row->permanent_delete();
	} catch (\Throwable $e) {
		for ($cause = $e; $cause && (string)$cause->getCode() !== '42P01'; $cause = $cause->getPrevious());
		if (!$cause) throw $e;
		$db = DbConnector::get_instance()->get_db_link();
		if ($db->inTransaction()) $db->rollBack();
		$row->permanent_delete();
	}
}

/**
 * Delete the users a WHERE clause on usr_users names, each through the model,
 * so every row a user owns goes by the deletion rules with it. A raw DELETE
 * FROM usr_users leaves those rows behind, and referential_integrity then
 * fails on whichever test runs next. Returns how many were deleted; a user the
 * model refuses is reported and left.
 *
 *   harness_delete_users("usr_email LIKE ?", array('mapi\\_%@example.test'));
 */
function harness_delete_users($where, array $params = array()) {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT usr_user_id FROM usr_users WHERE " . $where);
	$q->execute($params);
	$n = 0;
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
		try {
			$u = new User((int)$id, TRUE);
			if ($u->key) { harness_delete_through_model($u); $n++; }
		} catch (\Throwable $e) {
			harness_teardown_problem("could not delete user $id: " . $e->getMessage() . "");
		}
	}
	return $n;
}

function harness_register_key_id($id) {
	harness_defer(function () use ($id) {
		$db = DbConnector::get_instance()->get_db_link();
		try {
			$q = $db->prepare("DELETE FROM apk_api_keys WHERE apk_api_key_id = ?");
			$q->execute(array($id));
		} catch (\Throwable $e) {
			harness_teardown_problem("could not delete api key $id: " . $e->getMessage() . "");
		}
	});
}

/**
 * Register a User object for teardown: permanent_delete with a soft-delete
 * fallback so a test account can never be logged into even if the FK sweep fails.
 */
function harness_register_user($user) {
	harness_defer(function () use ($user) {
		$db = DbConnector::get_instance()->get_db_link();
		try {
			harness_delete_through_model($user);
		} catch (\Throwable $e) {
			// A teardown that cannot delete its fixture is the suite's OWN
			// failure. Left as a warning, the stranded row reds
			// referential_integrity later with no leaker named; red HERE,
			// in the suite that knows whose row it is.
			check(false, 'fixture user ' . $user->key . ' deleted at teardown', $e->getMessage());
			echo "  WARNING: could not permanently delete user " . $user->key . " (" . $e->getMessage() . "); soft-deleting\n";
			if ($db->inTransaction()) $db->rollBack();
			try {
				$q = $db->prepare("UPDATE usr_users SET usr_delete_time = now() WHERE usr_user_id = ?");
				$q->execute(array($user->key));
			} catch (\Throwable $e2) {
				harness_teardown_problem("soft delete also failed for user " . $user->key . ": " . $e2->getMessage() . "");
			}
		}
	});
}

/**
 * A fixture this test made that its clean-up could not remove: said at once,
 * and kept, so harness_finish() fails the run on it. A leaked row is found
 * later as some other suite failing, far from what left it.
 */
function harness_teardown_problem(string $message) {
	echo "  WARNING: " . $message . "\n";
	$GLOBALS['__harness']['teardown_problems'][] = $message;
}

/**
 * After the teardown, any row still named for this run (harness_fixture_name())
 * is one the suite forgot to register: a teardown problem, so the suite that
 * left it fails, with the table and the row named. The next suite's boot
 * removes the row, so nothing later would say whose it was.
 */
function harness_name_own_leaks() {
	$h = &$GLOBALS['__harness'];
	if (!in_array($h['meta']['tier'] ?? '', array('db', 'test-db', 'live'), true) || !$h['booted']) return;
	$look = function ($db) use ($h) {
		$tables = array_flip($db->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN));
		foreach (harness_named_fixture_families() as $f) {
			list(, $table, $name_col) = $f;
			if (!isset($tables[$table])) continue;
			$q = $db->prepare("SELECT {$name_col} FROM {$table} WHERE {$name_col} LIKE ?");
			$q->execute(array('HarnessTest %[' . $h['run_token'] . ']%'));
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) {
				harness_teardown_problem("{$table} still holds '{$name}'");
			}
		}
	};
	// Each database the suite had open: a test-db suite's rows are on the copy.
	foreach (DbConnector::get_instance()->test_mode_was_used() ? array(false, true) : array(false) as $test) {
		try {
			harness_on_database($test, $look);
		} catch (\Throwable $e) {
			harness_boot_note('  WARNING: could not look for rows this test left: ' . $e->getMessage() . "\n");
		}
	}
}

/**
 * Run $fn with the link on the test database ($test) or on the box's own, and
 * put it back as it was. The steps after a suite's own teardown need it: by
 * then harness_test_mode() has closed test mode, while what the suite wrote is
 * on the test database.
 */
function harness_on_database(bool $test, callable $fn) {
	$db = DbConnector::get_instance();
	$was = $db->in_test_mode();
	if ($was !== $test) { $test ? $db->set_test_mode() : $db->close_test_mode(); }
	try {
		return $fn($db->get_db_link());
	} finally {
		if ($was !== $test) { $was ? $db->set_test_mode() : $db->close_test_mode(); }
	}
}

/**
 * Every email a test sends leaves an outbox row; the ones this process wrote
 * go with the rest of its fixtures, each from the database it was written to.
 */
function harness_remove_written_mail() {
	if (!class_exists('QueuedEmail', false)) return;
	foreach (QueuedEmail::$written_ids as $where => $written) {
		if (!$written) continue;
		$ids = array_keys($written);
		try {
			harness_on_database($where === 'test', function ($db) use ($ids) {
				if (!$db->inTransaction()) {
					$db->prepare('DELETE FROM equ_queued_emails WHERE equ_queued_email_id IN ('
						. implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
				}
			});
			QueuedEmail::$written_ids[$where] = array();
		} catch (\Throwable $e) {
			harness_teardown_problem("the outbox rows this test wrote were not removed: " . $e->getMessage());
		}
	}
}

/** Run every deferred teardown callable in LIFO order. Safe after an exception.
 *  Catches \Throwable (not just Exception) so a TypeError/Error in one teardown
 *  closure cannot abort the remaining teardowns or escape to the caller — an
 *  escaping Error would skip the result-contract emit and lose every check. */
function harness_teardown_data() {
	$h = &$GLOBALS['__harness'];
	// Teardown is this process's own clean-up, not the request a test stood
	// in: the web request and signed-in person a suite simulated are set
	// aside first, so its fixtures are removed as the CLI removes anything.
	// (The steps run in reverse, so a suite's own step putting them back
	// would otherwise come after its fixtures' deletion.)
	if (class_exists('Access', false)) {
		Access::$sapi = PHP_SAPI;
		Access::$check_cli_persons = false;
	}
	foreach (array_reverse($h['deferred']) as $fn) {
		try { $fn(); } catch (\Throwable $e) { harness_teardown_problem("teardown step failed: " . $e->getMessage() . ""); }
	}
	$h['deferred'] = array();
	harness_remove_written_mail();
}

// ==========================================================================
// Settings — raw DB accessors and in-memory (this-process-only) overrides
// ==========================================================================

function get_setting_raw($name) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = ?");
	$q->execute(array($name));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	return $row ? $row['stg_value'] : null;
}

/** True when the stored row for a setting is blank or absent, so an in-memory blank holds. */
function harness_stored_setting_is_blank($name) {
	return trim((string)get_setting_raw($name)) === '';
}

function set_setting_raw($name, $value) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("UPDATE stg_settings SET stg_value = ? WHERE stg_name = ?");
	$q->execute(array($value, $name));
}

/**
 * Snapshot the Globalvars in-memory settings cache (for restore below).
 *
 * Reflection reaches private members without `setAccessible(true)` — that has
 * been a no-op since PHP 8.1 and is deprecated in 8.5. Do not add it back here
 * in particular: this function runs in most tests, and the deprecation it
 * raised became the last entry in `error_get_last()`, which is what
 * harness_shutdown_report() prints when a test dies. Every crash on 8.5 was
 * therefore reported as "setAccessible is deprecated" regardless of its actual
 * cause, which cost a real debugging session.
 */
function harness_settings_snapshot() {
	$gv = Globalvars::get_instance();
	$ref = new ReflectionProperty('Globalvars', 'settings');
	$arr = $ref->getValue($gv);
	return is_array($arr) ? $arr : array();
}

/** Restore a snapshot taken by harness_settings_snapshot(). */
function harness_settings_restore($snapshot) {
	$gv = Globalvars::get_instance();
	$ref = new ReflectionProperty('Globalvars', 'settings');
	$ref->setValue($gv, $snapshot);
}

/**
 * Override one setting in the Globalvars in-memory cache only — never persisted,
 * scoped to this process. On first use it snapshots the cache and defers a
 * restore, so overrides evaporate at teardown.
 */
/**
 * A BLANK cannot be forced this way: Globalvars::get_setting() treats a blank
 * in-memory value as "not cached" and reads the stored row, so a test that
 * needs a setting to be blank must first ask harness_stored_setting_is_blank()
 * and skip the check when the box has a value. Writing the row instead is
 * not an option: a safe-tier test runs on production, and a blanked bucket
 * setting there would fail a real request for as long as the test ran.
 */
function harness_set_setting_mem($key, $value) {
	static $snapshotted = false;
	if (!$snapshotted) {
		$snapshot = harness_settings_snapshot();
		harness_defer(function () use ($snapshot) { harness_settings_restore($snapshot); });
		$snapshotted = true;
	}
	$gv = Globalvars::get_instance();
	$ref = new ReflectionProperty('Globalvars', 'settings');
	$arr = $ref->getValue($gv);
	if (!is_array($arr)) $arr = array();
	$arr[$key] = $value;
	$ref->setValue($gv, $arr);
}

// ==========================================================================
// Test-database mode
// ==========================================================================

/**
 * Switch DbConnector to the copied test database and defer the close, replacing
 * the copy-pasted set_test_mode()/close_test_mode() ctor/dtor pairs and the
 * "which DB am I on" banner. Emits the banner on CLI human runs.
 */
function harness_test_mode() {
	$db = DbConnector::get_instance();
	$db->set_test_mode();
	harness_defer(function () use ($db) {
		// What the suite queued on the test database is reclaimed there, before
		// the link goes back to the live one (FileBlob::flushDeferredReclaims).
		if (class_exists('FileBlob', false)) {
			FileBlob::flushDeferredReclaims();
		}
		// A push queued on the test database is never sent: its member id
		// names someone else on the live one (PushSender::flush). A suite that
		// means to send calls flush() itself.
		if (class_exists('PushSender', false)) {
			PushSender::clear_queue();
		}
		$db->close_test_mode();
	});

	if (!harness_wants_json() && php_sapi_name() === 'cli') {
		$name = $db->get_db_link()->query('SELECT current_database()')->fetchColumn();
		// On stderr: output here would keep a suite from opening its session.
		harness_boot_note("  Test database: $name\n");
	}
}

// ==========================================================================
// Output + finish
// ==========================================================================

/** Whether JSON output is requested (CLI --json, or web ?json=1 / ?ajax=1). */
function harness_wants_json() {
	if (php_sapi_name() === 'cli') {
		return in_array('--json', $GLOBALS['argv'] ?? array(), true);
	}
	return (isset($_GET['json']) && $_GET['json']) || (isset($_GET['ajax']) && $_GET['ajax']);
}

/**
 * Assemble and print the JSON result contract.
 *
 * On CLI the contract is prefixed with a sentinel on its own line so run.php
 * can extract it unambiguously even when a fatal error made the platform error
 * handler print its own blob to stdout first. On the web it is emitted as pure
 * application/json for direct debugging.
 */
function harness_emit_json($sections = null) {
	$h = &$GLOBALS['__harness'];
	$sections = $sections === null ? $h['sections'] : $sections;
	$contract = array(
		'name'  => $h['meta']['name'],
		'tier'  => $h['meta']['tier'],
		'env'   => $h['meta']['env'],
		'needs' => $h['meta']['needs'],
		'stats' => array(
			'total'   => $h['passed'] + $h['failed'],
			'passed'  => $h['passed'],
			'failed'  => $h['failed'],
			'skipped' => $h['skipped'],
		),
		'sections'    => $sections,
		'duration_ms' => (int)round((microtime(true) - $h['started']) * 1000),
		// The suite's reach: every repo file this process loaded. The runner
		// records it into the coverage map so --changed can select the suites
		// a change can actually affect.
		'files'       => array_values(array_unique(array_merge(harness_loaded_repo_files(), harness_named_repo_files()))),
	);
	// Finer reach: the functions this process ran, when the runner started the
	// function trace (tests/lib/function_trace.php).
	$functions = harness_functions_run();
	if ($functions !== null) $contract['functions'] = $functions;
	// It requested pages from this site's web server (tests/lib/http.php).
	if (!empty($GLOBALS['HARNESS_DROVE_WEB'])) $contract['web'] = true;
	// A detail may hold half a character (a cut log line): shown as a mark, never
	// the whole result lost.
	$json = json_encode($contract, JSON_INVALID_UTF8_SUBSTITUTE);
	if (php_sapi_name() === 'cli') {
		echo "\n" . JOINERY_RESULT_SENTINEL . $json . "\n";
	} else {
		header('Content-Type: application/json');
		echo $json;
	}
}

/** Repo-relative paths of every file this process has loaded, vendor/
 *  excluded. A PHP suite reaches code by loading it — the class autoloader
 *  and require make get_included_files() an honest record of the suite's
 *  reach, refreshed for free on every run. */
function harness_loaded_repo_files() {
	$root = rtrim(PathHelper::getSiteRoot(), '/') . '/';
	$out = array();
	foreach (get_included_files() as $f) {
		if (strpos($f, $root) !== 0) continue;
		$rel = substr($f, strlen($root));
		if (strpos($rel, 'vendor/') === 0) continue;
		$out[] = $rel;
	}
	return $out;
}

/**
 * Repo-relative paths of the non-PHP repo files the suite's own source names
 * as string literals ('plugins/mailbox/assets/mailbox_fortress.js',
 * '/fixtures/x.json' beside it): what a suite hands to node, reads as a
 * manifest or runs as a script, which loading never records. A literal is
 * tried against public_html, the site root and the suite's directory, and
 * counts only when it names a file that exists there. PHP files are left
 * out: one this process loaded is already in its files, and one it runs in
 * another process ran no function this process's trace could show, so it
 * must not be judged by that trace. A path the suite builds at run time is
 * not seen here and still belongs in its covers: header.
 */
function harness_named_repo_files() {
	$main = get_included_files()[0] ?? '';
	$src = $main !== '' ? @file_get_contents($main) : false;
	if (!is_string($src)) return array();
	$root = rtrim(PathHelper::getSiteRoot(), '/') . '/';
	$bases = array($root . 'public_html/', $root, dirname($main) . '/');
	$ext = 'js|mjs|cjs|json|sh|go|rs|txt|html|css|py|swift|kt|yml|yaml|toml|sql';
	preg_match_all('#([\'"])([A-Za-z0-9_@./-]+\.(?:' . $ext . '))\1#', $src, $m);
	$out = array();
	foreach (array_unique($m[2]) as $lit) {
		foreach ($bases as $base) {
			$abs = realpath($base . ltrim($lit, '/'));
			if ($abs === false || !is_file($abs) || strpos($abs, $root) !== 0) continue;
			$rel = substr($abs, strlen($root));
			if (strpos($rel, 'vendor/') === 0) continue;
			$out[$rel] = true;
			break;
		}
	}
	return array_keys($out);
}

/**
 * Stop the function trace and return the distinct functions it saw, or null
 * when no trace was running. Each key xhprof returns is `caller==>callee`
 * (or a lone root such as `main()`); the callee is what ran.
 */
function harness_functions_run() {
	if (!defined('JOINERY_FUNCTION_TRACE') || !function_exists('xhprof_disable')) return null;
	$edges = @xhprof_disable();
	if (!is_array($edges)) return null;
	$out = array();
	foreach ($edges as $edge => $_) {
		$p = strrpos($edge, '==>');
		$fn = $p === false ? $edge : substr($edge, $p + 3);
		// Include and eval markers (run_init::/path, eval::...) name files, not functions.
		if (strpos($fn, '/') !== false || $fn === 'main()') continue;
		$out[$fn] = true;
	}
	return array_keys($out);
}

/** Print the human summary (CLI) or emit the JSON contract, then exit. */
function harness_finish() {
	$h = &$GLOBALS['__harness'];

	// A test-db-tier suite that never switched to the copied database wrote
	// everything to the live one — the exact bug this tier exists to prevent.
	// The declaration is a promise about blast radius; hold the test to it.
	if ($h['meta']['tier'] === 'test-db' && $h['booted']
			&& !DbConnector::get_instance()->test_mode_was_used()) {
		check(false, 'a test-db tier suite must enter test-database mode',
			'no set_test_mode()/harness_test_mode() call happened — writes went to the live database');
	}

	// The real repository as the test found it: its config, the shared index,
	// and nothing the guard hooks had to refuse.
	if (!empty($h['repo_guard']['before'])) {
		$rg = repo_guard_changes($h['repo_guard']['root'], $h['repo_guard']['before'], repo_guard_snapshot($h['repo_guard']['root']));
		check($rg['fail'] === array(), 'the real repository is as this test found it', implode("\n", $rg['fail']));
	}

	$h['finished'] = true;

	// Deferred fixture cleanup runs on BOTH exits: here on a clean finish, and
	// in harness_shutdown_report() on a crash. Without this call a passing test
	// leaks every harness_register_* fixture (rows, users, keys) into the dev DB.
	harness_teardown_data();
	harness_name_own_leaks();
	$problems = $h['teardown_problems'] ?? array();
	if ($problems) {
		check(false, 'every fixture this test made was removed', count($problems) . ': ' . implode('; ', array_slice($problems, 0, 5)));
	}

	if (harness_wants_json()) {
		harness_emit_json();
	} else {
		$total = $h['passed'] + $h['failed'];
		echo "\n================================\n";
		echo $h['meta']['name'] . " [" . $h['meta']['tier'] . "]\n";
		echo "PASSED: {$h['passed']}   FAILED: {$h['failed']}"
			. ($h['skipped'] ? "   SKIPPED: {$h['skipped']}" : '')
			. "   ($total checks)\n";
	}
	// A shutdown function the test body registered (AdminPageAccess's menu
	// flush, say) runs after this exit and may write the store again, making
	// its directory anew. One registered now runs after all of those, so the
	// run's store is gone when the process is.
	if (!empty($h['ram_store_dir'])) {
		$dir = $h['ram_store_dir'];
		register_shutdown_function(function () use ($dir) {
			harness_remove_ram_store($dir);
		});
	}
	$code = $h['failed'] > 0 ? 1 : 0;
	if (!empty($h['in_shutdown'])) {
		harness_exit_last($code);
		return;
	}
	exit($code);
}

/**
 * End a process that is already shutting down with $code, after every other
 * shutdown function. An exit() in one stops all that were registered after it:
 * a suite's own clean-up, and FileBlob's flush of the stored files the
 * teardown deleted. $steps is how many deep one of them may register another.
 */
function harness_exit_last(int $code, int $steps = 3) {
	register_shutdown_function(function () use ($code, $steps) {
		if ($steps > 0) {
			harness_exit_last($code, $steps - 1);
			return;
		}
		exit($code);
	});
}

/**
 * Shutdown reporter and the contract's crash-safety net.
 *
 * Every test MUST end by calling harness_finish() (which sets finished=true and
 * exits). If this reporter fires with finished=false, the script died before
 * finishing — a fatal error, an uncaught exception, or an early exit() — which
 * is always a failure. We record it as a failing check (the platform's own
 * fatal handler runs first and overwrites error_get_last() with its own
 * warnings, so we cannot rely on the error type; the absence of a clean finish
 * is the signal), run teardown, and emit a failing contract so a crash can
 * never be misread as a pass.
 */
function harness_shutdown_report() {
	$h = &$GLOBALS['__harness'];
	if ($h['finished'] || !$h['booted']) return;
	$h['in_shutdown'] = true;

	if (!empty($h['sigint'])) {
		// Ctrl-C. Our handler exit()ed here so teardown still runs.
		check(false, 'interrupted before harness_finish()',
			'the run was interrupted (SIGINT); teardown ran, so no fixtures were left behind');
	} elseif (!empty($h['sigterm'])) {
		// timeout(1) sent SIGTERM (the test exceeded its wall-clock cap); our
		// handler exit()ed here so teardown could still run before SIGKILL.
		check(false, 'killed by timeout before harness_finish()',
			'the test exceeded its declared timeout and was terminated');
	} else {
		$err = error_get_last();
		$detail = !empty($h['uncaught']) ? (string)$h['uncaught']
			: ($err ? ($err['message'] . ' at ' . $err['file'] . ':' . $err['line']) : 'no error captured');
		check(false, 'test crashed before harness_finish()', $detail);
	}
	harness_teardown_data();
	harness_finish();
}
