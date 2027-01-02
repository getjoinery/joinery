<?php
/** @joinery-test
 * name: job_result_processor
 * tier: db
 * env: dev-only
 * needs: [site-data]
 * covers: [../maintenance_scripts/sysadmin_tools/mail_log_summary.php]
 */
/**
 * JobResultProcessor — turning a remote node's output into management-node state.
 *
 * Job output is the least trustworthy input the management node handles. It is
 * whatever a remote server wrote to a pipe: a node under load, a half-finished
 * command, an agent from a different release, or a box that is no longer the one
 * it claims to be. That text is then parsed into records the admin UI presents
 * as fact and other jobs act on.
 *
 * So the parsers are tested for what they do with output that is not the happy
 * case — truncated, doubled, empty, carrying markers a compromised node would
 * like believed. The rule being pinned throughout is that unrecognised output
 * yields no data rather than wrong data: a missing reading is visibly missing in
 * the UI, while a misparsed one is indistinguishable from a real measurement.
 *
 * The pure parsers are reached by reflection. They are private because nothing
 * outside the class should call them, but they are also where every one of these
 * decisions is actually made, and driving them through process() would need a
 * large fixture for each case while asserting less. The public dispatch and the
 * end-to-end node update are exercised through process() itself.
 *
 * Sections: dispatch; the API envelope; SSH status parsing; markers and SSL
 * tokens; size formatting; end to end.
 *
 * Run: php plugins/server_manager/tests/job_result_processor_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));

/** Call a private static on JobResultProcessor. */
function jrp_call($method, array $args) {
	$m = new ReflectionMethod('JobResultProcessor', $method);
	return $m->invokeArgs(null, $args);
}

function jrp_node(array $fields = array()) {
	// backup_target_id: the node backs up to that target (its active storage space there).
	$target_id = (int)($fields['backup_target_id'] ?? 0);
	unset($fields['backup_target_id']);
	$node = new ManagedNode(NULL);
	$suffix = bin2hex(random_bytes(3));
	$node->set('mgn_name', harness_fixture_name('RP ' . $suffix));
	$node->set('mgn_slug', 'harnessrp-' . $suffix);
	$node->set('mgn_host', '192.0.2.20');
	$node->set('mgn_ssh_user', 'root');
	$node->set('mgn_ssh_key_path', '/tmp/nokey');
	// A paired node is a current one unless the test says otherwise: an agent
	// at the version floor reporting every word the plane can build.
	if (!empty($fields['mgn_agent_public_key'])) {
		$node->set('mgn_agent_version', AgentVocabulary::FLOOR);
		$words = array();
		foreach (get_class_methods('JobCommandBuilder') as $m) {
			if (preg_match('/^build_([a-z0-9_]+)_primitive$/', $m, $mm)) { $words[] = $mm[1]; }
		}
		$node->set('mgn_agent_primitives', implode(',', $words));
	}
	foreach ($fields as $k => $v) { $node->set($k, $v); }
	$node->save();
	$node->load();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	if ($target_id) {
		$space = StorageSpace::open(new BackupTarget($target_id, TRUE), StorageSpace::OWNER_NODE, (int)$node->key,
			(string)$node->get('mgn_slug'));
		harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
	}
	return $node;
}

function jrp_job($node, $type, $output) {
	$job = new ManagementJob(NULL);
	$job->set('mjb_mgn_managed_node_id', $node ? $node->key : null);
	$job->set('mjb_job_type', $type);
	$job->set('mjb_status', 'completed');
	$job->set('mjb_commands', array());
	$job->set('mjb_output', $output);
	$job->save();
	$job->load();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
}

// Realistic SSH status output, of the shape check_status actually returns.
$GOOD_SSH = <<<TXT
Filesystem      Size  Used Avail Use% Mounted on
/dev/sda1        40G   12G   26G  32% /
              total        used        free
Mem:           7982        3120        1204
Swap:          2047         183        1864
 14:22:01 up 12 days,  3:41,  1 user,  load average: 0.42, 0.55, 0.61
/var/run/postgresql:5432 - accepting connections
VERSION = '2.14.3';
CRON_LAST_RUN=2026-07-18 14:20:01
CURRENT_DB=joineryprod
DB:joineryprod
DB:joinerytest
TXT;

// ---------------------------------------------------------------------------
section('Dispatch');

$node = jrp_node();

// An unknown job type must be inert. New job types ship with the agent before
// the management node knows them, so this is a normal state, not an error.
$job = jrp_job($node, 'no_such_job_type', 'anything at all');
$threw = false;
try { JobResultProcessor::process($job); } catch (\Throwable $e) { $threw = true; }
check(!$threw, 'an unknown job type is ignored rather than raising');

// A job whose output never arrived must not be read as a set of zero readings.
$job = jrp_job($node, 'check_status', '');
$threw = false;
try { JobResultProcessor::process($job); } catch (\Throwable $e) { $threw = true; }
check(!$threw, 'empty job output is handled without raising',
	$threw ? $e->getMessage() : '');

// ---------------------------------------------------------------------------
section('The API envelope');

$envelope = json_encode(array('api_version' => '1', 'data' => array(
	'disk_usage_percent' => 41, 'joinery_version' => '2.14.3')));

$data = jrp_call('extract_api_envelope_data', array($envelope));
check(is_array($data) && $data['disk_usage_percent'] === 41,
	'a clean envelope yields its data', var_export($data, true));

// Agents prepend log lines and append step footers; the envelope has to be
// found inside that noise rather than only at the start of the stream.
$noisy = "Connecting...\n" . $envelope . "\n[Step 1/1 OK 0.4s]";
$data = jrp_call('extract_api_envelope_data', array($noisy));
check(is_array($data) && $data['joinery_version'] === '2.14.3',
	'an envelope surrounded by agent chatter is still found', var_export($data, true));

// Anything that is not a recognisable envelope yields nothing, so the caller
// falls back to SSH parsing instead of acting on a half-decoded structure.
$cases = array(
	'not json at all' => 'total garbage output',
	'json without envelope keys' => '{"foo":"bar"}',
	'envelope missing data' => '{"api_version":"1"}',
	'data not an array' => '{"api_version":"1","data":"nope"}',
	'truncated json' => '{"api_version":"1","data":{"disk_usage_percent":4',
	'empty string' => '',
);
foreach ($cases as $label => $bad) {
	check(jrp_call('extract_api_envelope_data', array($bad)) === null,
		'no envelope data is extracted from ' . $label);
}

// ---------------------------------------------------------------------------
section('SSH status parsing');

$r = jrp_call('parse_check_status_ssh_output', array($GOOD_SSH));

check(($r['disk_usage_percent'] ?? null) === 32, 'disk usage percent is read',
	var_export($r['disk_usage_percent'] ?? null, true));
check(($r['disk_total'] ?? null) === '40G', 'disk total is read',
	var_export($r['disk_total'] ?? null, true));
check(($r['disk_available'] ?? null) === '26G', 'disk available is read',
	var_export($r['disk_available'] ?? null, true));
check(($r['memory_total_mb'] ?? null) === 7982, 'memory total is read',
	var_export($r['memory_total_mb'] ?? null, true));
check(($r['memory_used_mb'] ?? null) === 3120, 'memory used is read');
check(($r['swap_total_mb'] ?? null) === 2047, 'swap total is read',
	var_export($r['swap_total_mb'] ?? null, true));
check(($r['swap_used_mb'] ?? null) === 183, 'swap used is read');

// A box with no swap says so with zeros. That is a measurement - a node
// running without swap is a fact the dashboard should show - not an absence.
$swapless = jrp_call('parse_check_status_ssh_output',
	array("Mem: 961 700 261\nSwap: 0 0 0\n"));
check(($swapless['swap_total_mb'] ?? null) === 0 && ($swapless['swap_used_mb'] ?? null) === 0,
	'a swapless box reads as zero swap, not as no reading',
	var_export($swapless, true));
check(($r['load_1m'] ?? null) === 0.42, 'the one-minute load average is read',
	var_export($r['load_1m'] ?? null, true));
check(($r['load_15m'] ?? null) === 0.61, 'the fifteen-minute load average is read');
check(strpos((string)($r['uptime'] ?? ''), '12 days') !== false, 'uptime is read',
	var_export($r['uptime'] ?? null, true));
check(($r['postgres_status'] ?? null) === 'accepting connections',
	'a healthy database is reported as such');
check(($r['joinery_version'] ?? null) === '2.14.3', 'the platform version is read',
	var_export($r['joinery_version'] ?? null, true));
check(($r['current_db'] ?? null) === 'joineryprod', 'the current database name is read');
check(($r['db_list'] ?? null) === array('joineryprod', 'joinerytest'),
	'every listed database is collected',
	var_export($r['db_list'] ?? null, true));

// A database that is down must read as down, not as absent — the two mean
// different things on the dashboard.
$down = jrp_call('parse_check_status_ssh_output',
	array("/var/run/postgresql:5432 - no response\n"));
check(($down['postgres_status'] ?? null) === 'not responding',
	'a database that does not answer is reported as not responding',
	var_export($down['postgres_status'] ?? null, true));

// Output that says nothing must produce nothing. A parser that defaulted to
// zero here would paint an empty disk and no load on the dashboard.
foreach (array('' => 'empty output', 'command not found' => 'an error message',
	'###' => 'punctuation') as $bad => $label) {
	$empty = jrp_call('parse_check_status_ssh_output', array($bad));
	check($empty === array(), 'no readings are invented from ' . $label,
		var_export($empty, true));
}

// A truncated stream yields the fields that did arrive and nothing more.
$partial = jrp_call('parse_check_status_ssh_output',
	array("Filesystem Size Used Avail Use% Mounted on\n/dev/sda1 40G 12G 26G 32% /\n"));
check(($partial['disk_usage_percent'] ?? null) === 32,
	'a truncated stream still yields the readings it contained');
check(!isset($partial['memory_total_mb']),
	'a truncated stream invents no reading for the part that never arrived');
check(!isset($partial['swap_total_mb']), 'no swap reading is invented either');
check(!isset($partial['load_1m']), 'no load average is invented either');

// Two status blocks in one stream (a retried step) must not produce a blend of
// the two — the later reading is the current one.
$doubled = jrp_call('parse_check_status_ssh_output',
	array("Mem: 1000 100 900\n" . "Mem: 2000 200 1800\n"));
check(($doubled['memory_total_mb'] ?? null) === 1000,
	'a repeated reading resolves to one value rather than a blend',
	var_export($doubled['memory_total_mb'] ?? null, true));

// ---------------------------------------------------------------------------
section('SSL tokens');

$ssl = jrp_call('parse_ssl_tokens', array("SSL_CERT_FOUND domain=example.test expiry=Aug 30 12:00:00 2026 GMT\n"));
check(is_array($ssl) && $ssl['found'] === true, 'a found certificate is recognised');
check($ssl['domain'] === 'example.test', 'the certificate domain is read', var_export($ssl, true));
check(strpos($ssl['expiry_raw'], '2026') !== false, 'the expiry is carried through',
	var_export($ssl['expiry_raw'] ?? null, true));

$ssl = jrp_call('parse_ssl_tokens', array("SSL_CERT_MISSING domain=example.test\n"));
check(is_array($ssl) && $ssl['found'] === false, 'a missing certificate is recognised');
check($ssl['domain'] === 'example.test', 'the domain is read for a missing certificate');

check(jrp_call('parse_ssl_tokens', array("nothing relevant here\n")) === null,
	'output with no SSL token yields nothing rather than a false negative',
	'null and found=false mean different things: unknown versus known-absent');

// ---------------------------------------------------------------------------
section('Size formatting');

check(jrp_call('format_size', array(0)) !== '', 'zero bytes formats to something');
$mb = jrp_call('format_size', array(5 * 1024 * 1024));
check(strpos($mb, '5') !== false, 'five megabytes mentions five', $mb);
$gb = jrp_call('format_size', array(3 * 1024 * 1024 * 1024));
check(stripos($gb, 'G') !== false, 'gigabyte-scale sizes use a gigabyte unit', $gb);
check(jrp_call('format_size', array(512)) !== jrp_call('format_size', array(512 * 1024)),
	'different magnitudes format differently');

// ---------------------------------------------------------------------------
section('Upgrades that stopped to refresh their own tooling');

// upgrade.php exits 0 after copying new deployment files into place. Versions
// before 0.8.112 then wait for a human. Nothing in the exit code says so, so the
// job result has to read it out of the output or report a success that never was.
$halt_old = "=== SELF-UPDATE REQUIRED ===\n"
	. "  - utils/upgrade.php\n\n"
	. "  SELF-UPDATE COMPLETE — PLEASE RE-RUN THE UPGRADE\n\n"
	. "  Re-run with the same command to continue.\n";
check(jrp_call('halted_at_self_update', array($halt_old)) === true,
	'an upgrade that asked to be re-run is recognised as unfinished');

check(jrp_call('halted_at_self_update',
	array("  Automatic re-run already attempted once and deployment files still differ.\n")) === true,
	'an automatic re-run that gave up is recognised as unfinished');

check(jrp_call('halted_at_self_update',
	array("=== SYNCING THEMES AND PLUGINS ===\n<h2>✓ Upgrade Complete!</h2>System upgraded to version: 0.8.177\n")) === false,
	'a completed upgrade is not mistaken for one that stopped early');

check(jrp_call('halted_at_self_update', array('')) === false,
	'empty output is not treated as a self-update halt');

// ---------------------------------------------------------------------------
section('Why a node is still behind');

// A refusal never reaches the upgrader at all. Reporting it as "upgrade
// finished but the node is still on X" describes a working upgrader that came
// up short, which is the opposite of what happened, and buries the one line
// that says how to fix it.
$refusal = 'Refused by the node: primitive "apply_update" refused: no script from this '
	. 'release can be verified before running as root: tree manifest signature does not '
	. 'verify against the compiled-in release key';
$v = jrp_call('behind_verdict', array('refused', $refusal, '', '0.8.356', '0.8.370'));
check($v['reason'] === $refusal, 'a refused upgrade keeps the reason the node gave', $v['reason']);
check($v['rewrite_message'] === false, 'the node-written message is left alone');
check($v['node_outcome'] === 'refused', 'the result records that the node refused');

// Same for a primitive that ran and failed.
$v = jrp_call('behind_verdict', array('failed', 'php: out of memory', '', '0.8.356', '0.8.370'));
check($v['reason'] === 'php: out of memory', 'a failed upgrade keeps the reason the node gave');
check($v['rewrite_message'] === false, 'a failed run keeps its own message too');

// A refusal with nothing said still names the node as the source, rather than
// blaming an upgrader that was never reached.
$v = jrp_call('behind_verdict', array('refused', '', '', '0.8.356', '0.8.370'));
check(strpos($v['reason'], 'refused') !== false && strpos($v['reason'], '0.8.370') !== false,
	'a silent refusal still says the node refused and names the target', $v['reason']);
check($v['rewrite_message'] === true, 'a silent refusal gets a message written for it');

// The node said it completed, and the version did not move: that IS the
// upgrader coming up short, and the probe's verdict is the right one.
$v = jrp_call('behind_verdict', array('completed', '', '', '0.8.356', '0.8.370'));
check(strpos($v['reason'], 'Upgrade finished') === 0,
	'a completed job that did not move the version reports the version verdict', $v['reason']);
check($v['node_outcome'] === '', 'a completed job records no node outcome');

$v = jrp_call('behind_verdict',
	array('completed', '', "  SELF-UPDATE COMPLETE — PLEASE RE-RUN THE UPGRADE\n", '0.8.356', '0.8.370'));
check(strpos($v['reason'], 'second pass') !== false,
	'a two-pass halt still says a second pass is needed', $v['reason']);

// The source offered the node its own version (job 13942: getjoinery ran
// 0.8.556 and served 0.8.552): a reinstall, and the release is unpublished.
$v = jrp_call('behind_verdict', array('completed', '',
	"[INFO] SAME VERSION\n  Current version (0.8.552) is the same as server version.\n", '0.8.552', '0.8.556'));
check(strpos($v['reason'], 'offered 0.8.552') !== false && strpos($v['reason'], '0.8.556 is not published') !== false,
	'a same-version run says the release asked for is not published where the node upgrades from', $v['reason']);

// The run names where it downloaded from: another site than this plane (a
// site still pointed at the old management node after a handover, job
// 274189) is told to point its upgrade source here, not to publish again.
$same_from_old = "[INFO] SAME VERSION\n  Current version (0.8.726) is the same as server version.\n"
	. "Downloading core archive: https://getjoinery.com/static_files/joinery-core-0.8.726.tar.gz\n";
$v = jrp_call('behind_verdict', array('completed', '', $same_from_old, '0.8.726', '0.8.727', 'https://dev.getjoinery.com/'));
check(strpos($v['reason'], 'upgrades from https://getjoinery.com') !== false
	&& strpos($v['reason'], 'upgrade source to https://dev.getjoinery.com') !== false
	&& strpos($v['reason'], 'not published') === false,
	'a same-version run from another site names that source and says to point the site here', $v['reason']);
check(($v['source_elsewhere'] ?? '') === 'https://getjoinery.com',
	'it names the source, so the job stays completed and a rollout skips the node');
// As the job keeps it: the agent's JSON, every / written \/ (job 274291).
$v = jrp_call('behind_verdict', array('completed', '', json_encode(array('api_version' => '1.0', 'data' => array('output' => $same_from_old))),
	'0.8.726', '0.8.728', 'https://dev.getjoinery.com'));
check(($v['source_elsewhere'] ?? '') === 'https://getjoinery.com' && strpos($v['reason'], 'upgrades from https://getjoinery.com') !== false,
	'the source is read from the output as stored, JSON with escaped slashes', $v['reason']);
$v = jrp_call('behind_verdict', array('completed', '', $same_from_old, '0.8.726', '0.8.727', 'https://getjoinery.com'));
check(strpos($v['reason'], '0.8.727 is not published') !== false,
	'a same-version run from this plane itself still says the release is not published', $v['reason']);

// A source named by address arrives masked by the agent (apply_update redacts
// its transcript): it is no host to compare with this plane's, so the run is
// not told to take releases from here, and a rollout does not skip the node.
foreach (array(
	'plain' => "[INFO] SAME VERSION\nDownloading core archive: https://<ip>/static_files/joinery-core-0.8.726.tar.gz\n",
	'as stored' => json_encode(array('data' => array('output' => "[INFO] SAME VERSION\nDownloading core archive: https://\\u003cip\\u003e/static_files/x.tar.gz\n"))),
	'with a port' => "[INFO] SAME VERSION\nDownloading core archive: https://<ip>:8443/static_files/x.tar.gz\n",
) as $label => $masked) {
	$v = jrp_call('behind_verdict', array('completed', '', $masked, '0.8.726', '0.8.727', 'https://203.0.113.9/'));
	check(!isset($v['source_elsewhere']) && strpos($v['reason'], '0.8.727 is not published') !== false
		&& strpos($v['reason'], 'ip') === false,
		'a same-version run from a masked address (' . $label . ') says only that the release is not published', $v['reason']);
}
$v = jrp_call('behind_verdict', array('completed', '', "[INFO] SAME VERSION\nDownloading core archive: https://old.example.org:8443/x.tar.gz\n",
	'0.8.726', '0.8.727', 'https://dev.getjoinery.com/'));
check(($v['source_elsewhere'] ?? '') === 'https://old.example.org:8443', 'a named source with a port is still read');

// What a node is offered is the newest published row, the one ?serve-upgrade
// answers with (utils/upgrade.php), never merely the version running here.
$want = '';
foreach (new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 1) as $newest) {
	$want = $newest->get('upg_major_version') . '.' . $newest->get('upg_minor_version') . '.' . $newest->get('upg_patch_version');
}
check(DeploymentHelper::servedVersion() === $want, 'servedVersion() is the release ?serve-upgrade offers', DeploymentHelper::servedVersion() . ' vs ' . $want);

// An apply is judged against what was served when the node started it: a
// release published while it ran is not what it fetched (0.8.664 published
// during a rollout of 0.8.663 failed nodes that had correctly installed 0.8.663).
$rows = array();
foreach (new MultiUpgrade(array(), array('upgrade_id' => 'DESC'), 2) as $u) {
	$rows[] = array($u->get('upg_major_version') . '.' . $u->get('upg_minor_version') . '.' . $u->get('upg_patch_version'),
		(string)$u->get('upg_create_time'));
}
if (count($rows) === 2 && $want !== '' && $rows[1][1] < $rows[0][1]) {
	check(DeploymentHelper::servedVersion($rows[1][1]) === $rows[1][0],
		'servedVersion(a moment) is the release served then', DeploymentHelper::servedVersion($rows[1][1]) . ' vs ' . $rows[1][0]);
	$job = new ManagementJob(NULL);
	$job->set('mjb_create_time', $rows[1][1]);
	$job->set('mjb_started_time', $rows[1][1]);
	check(JobResultProcessor::apply_target($job) === $rows[1][0],
		'an apply started before the newest release was published is judged against the one served then',
		JobResultProcessor::apply_target($job) . ' vs ' . $rows[1][0]);
	$job->set('mjb_started_time', $rows[0][1]);
	check(JobResultProcessor::apply_target($job) === $want, 'an apply started after it is judged against the newest');
	$job = new ManagementJob(NULL);
	$job->set('mjb_started_time', '2000-01-01 00:00:00');
	check(JobResultProcessor::apply_target($job) === $want, 'a start before any release falls back to what is served now');
} else {
	check(true, 'fewer than two releases with distinct times here; the moment checks are skipped');
}

// ---------------------------------------------------------------------------
section('End to end');

// A completed check_status job should leave the node carrying what it reported.
$node = jrp_node();
$job = jrp_job($node, 'check_status', $GOOD_SSH);
JobResultProcessor::process($job);

$node->load();
check($node->get('mgn_joinery_version') === '2.14.3',
	'processing a status job records the version on the node',
	var_export($node->get('mgn_joinery_version'), true));
check(!empty($node->get('mgn_last_status_check')),
	'processing a status job stamps when it was checked');

$stored = $node->get('mgn_last_status_data');
if (is_string($stored)) { $stored = json_decode($stored, true); }
check(is_array($stored) && ($stored['disk_usage_percent'] ?? null) === 32,
	'the parsed readings are stored on the node',
	var_export($stored, true));

// Output that says nothing must not overwrite a good reading with an empty one.
// A node that fails one poll should show its last known state, not a blank.
$job = jrp_job($node, 'check_status', 'ssh: connect to host port 22: Connection refused');
JobResultProcessor::process($job);
$node->load();
check($node->get('mgn_joinery_version') === '2.14.3',
	'a failed poll leaves the previously known version in place',
	var_export($node->get('mgn_joinery_version'), true));

// The PHP a node runs, and whether old code still serves (agent 1.88.0, fleet_security_patching WP1).
$php_job = jrp_job($node, 'check_status', "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'joinery_version' => '2.14.3', 'disk_usage_percent' => 30,
	'php' => array(
		'packages' => array(array('name' => 'php8.5-fpm', 'version' => '8.5.4-0ubuntu1.3'), array('name' => '<b>', 'version' => '1'), 'junk'),
		'fpm' => array(array('binary' => '/usr/sbin/php-fpm8.5', 'running_current' => false, 'started_at' => 1761000500, 'oldest_worker_started_at' => 1761000600),
			array('binary' => '/usr/sbin/php-fpm8.3;rm', 'running_current' => 'yes')),
	)))));
JobResultProcessor::process($php_job);
$node->load();
$stored = $node->get('mgn_last_status_data');
if (is_string($stored)) { $stored = json_decode($stored, true); }
check(($stored['php']['packages'] ?? null) == array(array('name' => 'php8.5-fpm', 'version' => '8.5.4-0ubuntu1.3', 'installed_at' => 'unknown'))
		&& $stored['php']['fpm'][0] == array('binary' => '/usr/sbin/php-fpm8.5', 'running_current' => false, 'started_at' => 1761000500, 'oldest_worker_started_at' => 1761000600)
		&& $stored['php']['fpm'][0]['running_current'] === false,
	'php is stored: each package with its version, each php-fpm with whether it runs the installed binary', var_export($stored['php'] ?? null, true));
check($stored['php']['fpm'][1]['binary'] === '' && $stored['php']['fpm'][1]['running_current'] === null,
	'a path that is not a path is dropped, and a running_current that is not true or false is null (unknown), never true');

// The packages a package run left half done (agent 1.90.0, fleet_security_patching B17).
$dpkg_job = jrp_job($node, 'check_status', "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'joinery_version' => '2.14.3', 'disk_usage_percent' => 30,
	'dpkg_unfinished' => array('count' => 31, 'packages' => array(
		array('name' => 'php8.5-fpm', 'state' => 'unpacked'), array('name' => 'libc-bin', 'state' => 'triggers-pending'),
		array('name' => 'odd', 'state' => 'on fire'), array('name' => '$(rm)', 'state' => 'unpacked'), 'junk')),
	))));
JobResultProcessor::process($dpkg_job);
$node->load();
$stored = $node->get('mgn_last_status_data');
if (is_string($stored)) { $stored = json_decode($stored, true); }
check(($stored['dpkg_unfinished'] ?? null) == array('count' => 31, 'packages' => array(
		array('name' => 'php8.5-fpm', 'state' => 'unpacked'), array('name' => 'libc-bin', 'state' => 'triggers-pending'), array('name' => 'odd', 'state' => 'unknown')),
		'in_progress' => null, 'since' => null),
	'dpkg_unfinished is stored: the count, and each package with its state; a state not dpkg\'s reads unknown, a name not a package name is dropped',
	var_export($stored['dpkg_unfinished'] ?? null, true));
check(JobResultProcessor::status_dpkg_unfinished(array('count' => '3', 'packages' => array())) === null
		&& JobResultProcessor::status_dpkg_unfinished(array('count' => 0, 'packages' => array())) === array('count' => 0, 'packages' => array(), 'in_progress' => null, 'since' => null)
		&& JobResultProcessor::status_dpkg_unfinished(array('count' => 0, 'packages' => array(array('name' => 'a', 'state' => 'unpacked'))))['count'] === 1,
	'a count that is not a number is not believed; zero is clean; the count is never fewer than the packages named');
$held = JobResultProcessor::status_dpkg_unfinished(array('count' => 0, 'packages' => array(), 'in_progress' => true, 'since' => 1761000000));
$odd = JobResultProcessor::status_dpkg_unfinished(array('count' => 0, 'packages' => array(), 'in_progress' => 'yes', 'since' => -4));
check($held['in_progress'] === true && $held['since'] === 1761000000 && $odd['in_progress'] === null && $odd['since'] === null,
	'a run holding its lock is kept with when it started; an in_progress not true or false, or a start not a time, is unknown');

// ---------------------------------------------------------------------------
section('host_report: root_ssh keeps fingerprints, and carries only well-formed bare keys (WP15)');
$wp15_fp = 'SHA256:' . str_repeat('A', 43);
$wp15_in = array('root_ssh' => array('keys' => array(
	array('fingerprint' => $wp15_fp, 'carry' => true, 'type' => 'ssh-ed25519', 'key' => 'AAAAC3NzaC1lZDI1NTE5AAAAIPyy+kqQ21YuiI+qWRCicmjdsq8hkABB6c3m50p31z4N', 'comment' => 'jeremy@laptop'),
	array('fingerprint' => $wp15_fp, 'carry' => true, 'type' => 'ssh-ed25519', 'key' => "AAAA\nssh-rsa evil", 'comment' => ''),
	array('fingerprint' => 'not-a-fingerprint', 'carry' => true, 'type' => 'ssh-rsa', 'key' => 'AAAB', 'comment' => ''),
	array('fingerprint' => $wp15_fp, 'carry' => false, 'type' => '', 'key' => '', 'comment' => ''),
)));
$wp15_out = JobResultProcessor::sanitise_host_report($wp15_in)['root_ssh'];
check($wp15_out['keys'][0]['carry'] === true && $wp15_out['keys'][0]['comment'] === 'jeremy@laptop',
	'a well-formed bare key is carryable');
check($wp15_out['keys'][1]['carry'] === false && $wp15_out['keys'][1]['key'] === '',
	'a key with anything but base64 in it is listed, not carried');
check($wp15_out['keys'][2]['carry'] === false && $wp15_out['keys'][2]['fingerprint'] === 'unknown',
	'a key with no real fingerprint is not carried');
check($wp15_out['keys'][3]['carry'] === false && $wp15_out['keys'][3]['fingerprint'] === $wp15_fp,
	'a restricted key shows its fingerprint and is not carried');
check(JobResultProcessor::sanitise_host_report(array())['root_ssh'] === null
	&& JobResultProcessor::sanitise_host_report(array('root_ssh' => 'x'))['root_ssh'] === 'unknown',
	'an older node reports none; junk reads unknown');

section('host_report: the object lands in its own two columns, capped on intake');

// What the agent posts for a script primitive: its envelope, with the script's
// stdout as text. The stdout here is what host_report.sh prints as root.
$hr_object = array(
	'failed_units' => array('nginx.service'),
	'expected_units' => array('fail2ban' => 'active', 'apache2' => 'active', 'php-fpm' => 'active', 'cron' => 'active', 'postgresql' => 'absent'),
	'fail2ban_jails' => array(array('name' => 'sshd', 'banned' => 3), array('name' => 'apache-auth', 'banned' => 0)),
	'ssh_auth_failures_24h' => 41,
	'sshd' => array('password_authentication' => 'no', 'permit_root_login' => 'prohibit-password'),
	'disk' => array('path' => '/var/www/html/site/public_html', 'used_bytes' => 1000, 'total_bytes' => 4000),
	'memory' => array('used_bytes' => 2000, 'total_bytes' => 8000),
	'swap' => array('used_bytes' => 0, 'total_bytes' => 1024),
	'reboot_required' => true,
	'reboot_required_since' => 1789280500,
	'unattended_upgrades_last_run' => 1789281613,
	'os' => array('id' => 'ubuntu', 'version' => '24.04.4', 'codename' => 'noble',
		'kernel' => '6.8.0-149-generic', 'container' => false,
		'release_upgrade' => array('offered' => '26.04.1', 'checked_at' => 1789280000)),
	'generated_at' => 1789341744,
);
$hr_envelope = "=== [Step 1/1] host_report ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'output' => json_encode($hr_object) . "\n", 'output_bytes' => 400))) . "\n[Step 1/1 OK]";

$hr_node = jrp_node();
check(empty($hr_node->get('mgn_last_host_report')) && empty($hr_node->get('mgn_last_host_report_time')),
	'a fresh node holds no host report');
$hr_job = jrp_job($hr_node, 'host_report', $hr_envelope);
JobResultProcessor::process($hr_job);
$hr_node->load();
$stored = $hr_node->get('mgn_last_host_report');
if (is_string($stored)) { $stored = json_decode($stored, true); }
check(is_array($stored) && $stored['failed_units'] === array('nginx.service'),
	'the failed units are stored on the node', var_export($stored, true));
check(is_array($stored) && $stored['expected_units']['postgresql'] === 'absent' && $stored['expected_units']['fail2ban'] === 'active',
	'the expected units keep their states');
check(is_array($stored) && $stored['fail2ban_jails'][0] === array('name' => 'sshd', 'banned' => 3),
	'jails keep their ban counts');
check(is_array($stored) && $stored['ssh_auth_failures_24h'] === 41 && $stored['reboot_required'] === true
	&& $stored['sshd']['permit_root_login'] === 'prohibit-password',
	'the count, the reboot flag and the sshd posture survive');
check(is_array($stored) && ($stored['reboot_required_since'] ?? null) === 1789280500,
	'and when the reboot was first asked for');
// The stored copy is jsonb, which keeps no key order: compared sorted.
$os_sent = $hr_object['os']; $os_kept = is_array($stored) ? $stored['os'] : null;
ksort($os_sent); if (is_array($os_kept)) ksort($os_kept);
check($os_kept === $os_sent,
	'the operating system and the upgrade it is offered survive as sent', var_export($stored['os'] ?? null, true));
check(!empty($hr_node->get('mgn_last_host_report_time')),
	'and the read time is stamped');

// A machine placed in a host record with no host node is named its agent by its
// own report (fleet_security_patching B26: getjoinery's docker-prod never was).
$hr_place = new ManagedHost(NULL);
$hr_place->set('mgh_slug', 'harnessrp-b26-' . bin2hex(random_bytes(3)));
$hr_place->set('mgh_name', harness_fixture_name('RP b26 host'));
$hr_place->set('mgh_host', '198.51.100.' . random_int(10, 250));
$hr_place->set('mgh_provisioning_enabled', false);
$hr_place->prepare();
$hr_place->save();
harness_register_row('mgh_managed_hosts', 'mgh_managed_host_id', $hr_place->key);
$hr_machine = jrp_node(array('mgn_host' => (string)$hr_place->get('mgh_host'), 'mgn_mgh_managed_host_id' => (int)$hr_place->key));
JobResultProcessor::process(jrp_job($hr_machine, 'host_report', $hr_envelope));
$hr_place->load();
check((int)$hr_place->get('mgh_mgn_managed_node_id') === (int)$hr_machine->key,
	'a host report from a machine placed in a host record with no host node names it that host\'s agent (B26)');
$hr_status = $hr_node->get('mgn_last_status_data');
if (is_string($hr_status)) { $hr_status = json_decode($hr_status, true); }
check(empty($hr_status) || !isset($hr_status['failed_units']),
	'nothing of it reaches mgn_last_status_data: the two shapes stay apart (Q2)');
$hr_result = json_decode((string)$hr_job->get('mjb_result'), true);
check(is_array($hr_result) && ($hr_result['measured'] ?? null) === true && ($hr_result['ssh_auth_failures_24h'] ?? null) === 41,
	'the job result carries the report too');

// Intake caps: a hostile node cannot put anything but the known keys and
// bounded values on the plane.
$hostile = array(
	'failed_units' => array_merge(array('<script>alert(1)</script>.service', "a\nb; rm -rf /"), array_fill(0, 40, 'x.service')),
	'expected_units' => array('fail2ban' => 'exploded', 'apache2' => array('nested'), 'php-fpm' => 'active', 'extra' => 'active'),
	'fail2ban_jails' => array_merge(array(array('name' => str_repeat('j', 500), 'banned' => -5), array('name' => '', 'banned' => 1), 'notanobject'), array_fill(0, 40, array('name' => 'z', 'banned' => 1))),
	'ssh_auth_failures_24h' => 'eve from 203.0.113.9',
	'sshd' => array('password_authentication' => 'YES<b>', 'permit_root_login' => 12),
	'disk' => array('path' => '../../etc/passwd?<x>', 'used_bytes' => '12', 'total_bytes' => 'lots'),
	'memory' => 'none',
	'reboot_required' => 'true',
	'unattended_upgrades_last_run' => -1,
	'generated_at' => 1.5,
	'os' => array('id' => 'Ubuntu <b>', 'version' => '24.04; reboot', 'codename' => array('x'),
		'release_upgrade' => array('offered' => "New release '26.04'", 'checked_at' => 'yesterday')),
	'cpus' => '4; reboot',
	'hostname' => 'web1<script>; rm',
	'parser_jail' => array('state' => 'refused', 'reason' => 'Landlock "ABI" <4>'),
	'php_sandbox' => array('state' => 'not_fenced', 'reason' => 'sudo still lets the web user run <b>something</b>', 'extra' => 1),
	'surprise' => 'key',
);
// The modules the kernel never loads, against the machine (host_report 1.66).
$nl = function ($v) { return JobResultProcessor::sanitise_host_report(array('never_load' => $v))['never_load']; };
check($nl(array('state' => 'drift', 'listed' => '46', 'loaded' => array('sctp'), 'loaded_count' => 1, 'missing' => array('tls', 'can_raw'), 'missing_count' => 2,
		'held' => array(array('name' => 'tls', 'holders' => array('mlx5_core', 'bonding'), 'more' => 0)), 'extra' => 3, 'modules' => array('nvidia')))
		=== array('state' => 'drift', 'listed' => 46, 'loaded' => array('sctp'), 'loaded_count' => 1, 'missing' => array('tls', 'can_raw'), 'missing_count' => 2,
			'held' => array(array('name' => 'tls', 'holders' => array('mlx5_core', 'bonding'), 'more' => 0)), 'extra' => 3),
	'never_load keeps its state, counts, the named modules and a held entry with its holders, and nothing else the node adds');
check($nl('ok') === 'unknown' && $nl('unknown') === 'unknown' && $nl(array('state' => 'fine')) === 'unknown',
	'a never_load that is no object, or whose state is not ok or drift, is unknown');
$nl_many = array();
for ($i = 0; $i < 40; $i++) { $nl_many[] = 'mod_' . $i; }
$nl_bad = $nl(array('state' => 'drift', 'listed' => 47, 'loaded' => array('sctp', 'a b', '<b>x</b>', str_repeat('m', 65), 7, "tls\n", 'ok-name_2'), 'missing' => $nl_many,
	'held' => array(array('name' => 'tls', 'holders' => $nl_many, 'more' => '24'), array('name' => '$(id)', 'holders' => array('x')), array('name' => "tls\n", 'holders' => array()), 'tls'), 'extra' => -1));
check($nl_bad['loaded'] === array('sctp', 'ok-name_2') && count($nl_bad['missing']) === JobResultProcessor::HOST_REPORT_MAX_LIST
		&& count($nl_bad['held']) === 1 && count($nl_bad['held'][0]['holders']) === JobResultProcessor::HOST_REPORT_NEVER_LOAD_MAX_HOLDERS
		&& $nl_bad['held'][0]['more'] === 24 && $nl_bad['extra'] === 'unknown' && $nl_bad['loaded_count'] === 'unknown',
	'a name that is not a module name, one ending in a newline among them, is dropped, never escaped; each list is capped, a held entry at 16 holders; a count that is no count is unknown',
	var_export($nl_bad, true));
check(JobResultProcessor::sanitise_host_report(array())['never_load'] === null
		&& JobResultProcessor::sanitise_host_report(JobResultProcessor::sanitise_host_report(array()))['never_load'] === null
		&& JobResultProcessor::sanitise_host_report(JobResultProcessor::sanitise_host_report(array('never_load' => 'unknown')))['never_load'] === 'unknown',
	'a report from before never_load keeps it null, read back too; unknown stays unknown');
$capped = JobResultProcessor::sanitise_host_report($hostile);
check(!isset($capped['surprise']) && count($capped) === 48 && array_key_exists('never_load', $capped) && array_key_exists('last_boot', $capped) && array_key_exists('kernel_event_times_24h', $capped) && array_key_exists('conntrack', $capped) && array_key_exists('parser_jail', $capped) && array_key_exists('script_version', $capped) && array_key_exists('php_workers', $capped) && array_key_exists('security_pending', $capped) && array_key_exists('services_needing_restart', $capped) && array_key_exists('data_root_encryption', $capped) && array_key_exists('sites', $capped) && array_key_exists('site_security', $capped)
	&& array_key_exists('mail_gateway', $capped) && array_key_exists('host_restrictions', $capped)
	&& array_key_exists('data_root_script', $capped) && array_key_exists('boot_id', $capped)
	&& array_key_exists('site_engine', $capped) && array_key_exists('data_root_stopped', $capped)
	&& array_key_exists('hardening', $capped) && array_key_exists('site_refresh', $capped)
	&& array_key_exists('package_fixes', $capped),
	'unknown keys are dropped and every known key is present (data_root_encryption, host_restrictions, data_root_script, data_root_stopped, boot_id, site_engine, hardening, site_refresh, security_pending, services_needing_restart, sites, script_version among them)', var_export(array_keys($capped), true));
check($capped['parser_jail'] === array('state' => 'refused', 'reason' => 'Landlock ABI 4'), 'a parser jail reason keeps plain text only', var_export($capped['parser_jail'], true));
check($capped['php_sandbox'] === array('state' => 'not_fenced', 'reason' => 'sudo still lets the web user run bsomething/b', 'binding' => 'unknown'), 'a PHP fence reason keeps plain text only', var_export($capped['php_sandbox'], true));
check(JobResultProcessor::host_report_php_sandbox(array('state' => 'fenced', 'binding' => 'any_page', 'binding_reason' => 'the site <b> is old'))
		=== array('state' => 'fenced', 'binding' => 'any_page', 'binding_reason' => 'the site b is old'), 'the binding reason keeps plain text only');
check(JobResultProcessor::host_report_php_sandbox(array('state' => 'fenced', 'reason' => 'x', 'binding' => 'startup', 'binding_reason' => 'y')) === array('state' => 'fenced', 'binding' => 'startup')
	&& JobResultProcessor::host_report_php_sandbox('none') === 'none'
	&& JobResultProcessor::host_report_php_sandbox(array('state' => 'open')) === 'unknown'
	&& JobResultProcessor::sanitise_host_report(array())['php_sandbox'] === null,
	'fenced carries no reason, none stays none, any other shape is unknown, and an older node has none of it');
check($capped['hostname'] === 'web1scriptrm', 'a hostname keeps only letters, digits, dots and hyphens', var_export($capped['hostname'], true));
$hr_lo = JobResultProcessor::host_report_installed_leftovers(array('imagemagick_packages' => 3, 'sandbox_host_units' => 2,
	'sandbox_host_user' => '1', 'agent_run_switch' => -1, 'opendkim_key_folder' => 1000, 'data_root_old_copies' => 'unknown',
	'/etc/shadow' => 1, 'made_up_name' => 4, 0 => 'x'));
check($hr_lo === array('sandbox_host_units' => 2, 'sandbox_host_user' => 'unknown', 'agent_run_switch' => 'unknown',
		'opendkim_key_folder' => 'unknown', 'data_root_old_copies' => 'unknown', 'imagemagick_packages' => 3),
	'installed_leftovers: only the known names in the list\'s order, each a number from 0 to 999 or unknown', json_encode($hr_lo));
check(JobResultProcessor::host_report_installed_leftovers(null) === null && JobResultProcessor::host_report_installed_leftovers('x') === 'unknown'
	&& JobResultProcessor::host_report_installed_leftovers(array()) === array(),
	'installed_leftovers: not said by an older script, unknown for another shape, and an empty answer stays empty');
$hr_script = (string)file_get_contents(dirname(PathHelper::getIncludePath('')) . '/maintenance_scripts/sysadmin_tools/host_report.sh');
preg_match_all('/^    "([a-z_]+)\|(?:file|glob|user|pkg)\|/m', $hr_script, $hr_names);
check($hr_names[1] === array_keys(JobResultProcessor::INSTALLED_LEFTOVERS),
	'installed_leftovers: the management node knows the same names, in the same order, as the script looks for',
	implode(',', array_diff($hr_names[1], array_keys(JobResultProcessor::INSTALLED_LEFTOVERS))));
preg_match('/"imagemagick_packages\|pkg\|([^"]+)"/', $hr_script, $hr_pk);
$hr_pats = explode(' ', $hr_pk[1] ?? '');
$hr_missed = array();
foreach (array('php8.5-imagick', 'php-imagick', 'php8.5-gmagick', 'imagemagick', 'imagemagick-7-common', 'graphicsmagick', 'graphicsmagick-imagemagick-compat',
		'libmagickcore-7.q16-10', 'libmagickwand-dev', 'libgraphicsmagick-q16-3t64') as $hr_pkg) {
	$hr_hit = false;
	foreach ($hr_pats as $hr_pat) { $hr_hit = $hr_hit || fnmatch($hr_pat, $hr_pkg); }
	if (!$hr_hit || !preg_match(RefusedDependencies::PACKAGE_PATTERN, $hr_pkg)) { $hr_missed[] = $hr_pkg; }
}
$hr_wide = array();
foreach ($hr_pats as $hr_pat) {
	// Each pattern's own shortest name is a refused package: none is wider than the platform's list.
	if (!preg_match(RefusedDependencies::PACKAGE_PATTERN, str_replace('*', '', $hr_pat))) { $hr_wide[] = $hr_pat; }
}
check(count($hr_pats) === 6 && !$hr_missed && !$hr_wide,
	'installed_leftovers: the package patterns cover what RefusedDependencies refuses, and no more', implode(',', array_merge($hr_missed, $hr_wide)));
$hr_no_words = array();
foreach (JobResultProcessor::INSTALLED_LEFTOVERS as $hr_k => $hr_v) {
	if (!is_array($hr_v) || count($hr_v) !== 2 || trim((string)$hr_v[0]) === '' || trim((string)$hr_v[1]) === '') { $hr_no_words[] = $hr_k; }
}
check(!$hr_no_words, 'installed_leftovers: every name says what it is and what removes it', implode(',', $hr_no_words));
$hr_mh = JobResultProcessor::host_report_mail_helpers(array('helpers' => array(
	array('name' => 'joinery-dkim-add', 'present' => true, 'root_only' => true, 'version' => '3.9', 'line' => 'secret'),
	array('name' => 'joinery-mail-listener', 'present' => true, 'root_only' => 'yes', 'version' => '3.9; rm'),
	array('name' => 'evil-helper', 'present' => true, 'root_only' => true, 'version' => '1.0'), 'x'),
	'sudoers' => array('relay' => true, 'dkim_add' => 'www-data ALL'), 'rule' => 'NOPASSWD'));
check($hr_mh === array('helpers' => array(
		array('name' => 'joinery-mail-listener', 'present' => true, 'root_only' => false, 'version' => 'unreadable'),
		array('name' => 'joinery-dkim-add', 'present' => true, 'root_only' => true, 'version' => '3.9')),
	'sudoers' => array('relay' => true, 'dkim_add' => false)),
	'mail_helpers: only the compiled names in their order, yes or no facts, a version only in its shape, and nothing else a node adds', json_encode($hr_mh));
check(JobResultProcessor::host_report_mail_helpers(array('helpers' => array(array('name' => 'joinery-dkim-add', 'present' => true, 'root_only' => true, 'version' => 'none'),
	array('name' => 'joinery-dkim-remove', 'present' => false, 'version' => 'none'))))['helpers'] === array(
		array('name' => 'joinery-dkim-remove', 'present' => false, 'root_only' => false, 'version' => 'none'),
		array('name' => 'joinery-dkim-add', 'present' => true, 'root_only' => true, 'version' => 'unreadable')),
	'mail_helpers: none is kept only for a helper that is not there');
check(JobResultProcessor::host_report_mail_helpers('none') === 'none' && JobResultProcessor::host_report_mail_helpers(null) === null
	&& JobResultProcessor::host_report_mail_helpers('x') === 'unknown' && JobResultProcessor::host_report_mail_helpers(array('helpers' => 'x')) === 'unknown',
	'mail_helpers: none, not said by an older script, and unknown for any other shape');
$hr_addr = JobResultProcessor::host_report_addresses(array(
	'v4' => array('8.8.4.4', '10.0.0.5', '192.168.1.1', '8.8.4.4', '2606:4700::1', 'not-an-ip', array('x'), '127.0.0.1'),
	'v6' => array('2606:4700:0:0:0:0:0:1', 'fd00::1', 'fe80::1', '8.8.8.8', '::1'), 'other' => array('1.1.1.1')));
check($hr_addr === array('v4' => array('8.8.4.4'), 'v6' => array('2606:4700::1')),
	'addresses: public ones of the right family, each once and written one way; a private, local or wrong-family one is dropped', json_encode($hr_addr));
check(JobResultProcessor::host_report_addresses(null) === null && JobResultProcessor::host_report_addresses('unknown') === 'unknown'
	&& JobResultProcessor::sanitise_host_report(array('addresses' => array('v4' => array('8.8.4.4'))))['addresses'] === array('v4' => array('8.8.4.4'), 'v6' => array()),
	'addresses: not said by an older script, unknown when the node could not say, and kept in the stored report');
check(JobResultProcessor::sanitise_host_report(array())['hostname'] === null
	&& JobResultProcessor::sanitise_host_report(array('hostname' => array('x')))['hostname'] === 'unknown'
	&& JobResultProcessor::sanitise_host_report(array('hostname' => 'jeremytunnell-com'))['hostname'] === 'jeremytunnell-com',
	'hostname: null from an older node, unknown when it is not a name, kept as sent when it is');
$sv_of = function ($v) { return JobResultProcessor::sanitise_host_report(array('script_version' => $v))['script_version']; };
check(JobResultProcessor::sanitise_host_report(array())['script_version'] === null && $sv_of('1.51') === '1.51'
	&& $sv_of('1.51<b>') === 'unknown' && $sv_of(1.51) === 'unknown' && $sv_of('12345.1') === 'unknown',
	'script_version: null from an older node, kept when it is a version number, unknown otherwise');
check($capped['data_root_encryption'] === null, 'a node that sends no data_root_encryption: not reported (null), never "none"');
check($capped['mail_gateway'] === null, 'a node that sends no mail_gateway: not reported (null), never "none"');
$mg = JobResultProcessor::sanitise_host_report(array('mail_gateway' => array('version' => '1.0.0<x>', 'state' => 'running', 'restarts' => '2',
	'up_seconds' => -5, 'connections' => 3, 'sites' => array(array('site' => 'shop', 'name' => 'mail.shop.example', 'imap' => 'ok',
	'submission' => 'maybe', 'days_left' => 40), array('site' => '', 'imap' => 'ok'), 'junk'))))['mail_gateway'];
check($mg['version'] === '1.0.0x' && $mg['state'] === 'unknown' && $mg['restarts'] === 2 && $mg['up_seconds'] === 'unknown'
	&& count($mg['sites']) === 1 && $mg['sites'][0]['imap'] === 'ok' && $mg['sites'][0]['submission'] === 'unknown' && $mg['sites'][0]['days_left'] === 40,
	'mail_gateway is bounded: names reduced, an unknown state or answer reads unknown, a site with no name dropped', json_encode($mg));
check(JobResultProcessor::sanitise_host_report(array('mail_gateway' => 'none'))['mail_gateway'] === 'none', 'mail_gateway none is kept');
check($capped['cpus'] === 'unknown', 'a processor count that is not a count reads unknown');
check(JobResultProcessor::sanitise_host_report(array('cpus' => 4))['cpus'] === 4, 'a processor count is kept');
$quiet = JobResultProcessor::sanitise_host_report(array('answers' => array('apache2' => 'yes', 'php-fpm' => 'quiet', 'postgresql' => 'maybe')));
check($quiet['answers'] === array('apache2' => 'yes', 'php-fpm' => 'quiet', 'postgresql' => 'unknown'),
	'a quiet site\'s PHP stays quiet, never no, and an answer outside the set reads unknown', var_export($quiet['answers'], true));
// Fields an older node never sent are "not reported" (null), never a value
// (specs/agent_recipes_and_vocabulary.md, rule 11).
check($capped['answers'] === null && $capped['served_certificates'] === null && $capped['containers'] === null,
	'answers, served_certificates and containers absent from the report are null, not no');
check(!array_key_exists('pubkey_authentication', $capped['sshd']) && !array_key_exists('ports', $capped['sshd']),
	'and sshd\'s widened settings absent from the report are absent, not unknown');
$widened = JobResultProcessor::sanitise_host_report(array(
	'sshd' => array('password_authentication' => 'no', 'permit_root_login' => 'no', 'pubkey_authentication' => 'YES',
		'kbd_interactive_authentication' => 'no', 'max_auth_tries' => '6', 'ports' => array('22', '2222;x'), 'allow_users' => 'ops', 'allow_groups' => array()),
	'answers' => array('apache2' => 'yes', 'php-fpm' => 'maybe', 'extra' => 'yes'),
	'served_certificates' => array(array('domain' => 'a.example<b>', 'days_left' => 12), array('domain' => '', 'days_left' => 3), array('domain' => 'b.example', 'days_left' => '9')),
	'containers' => array(array('name' => 'site1', 'state' => 'running', 'health' => 'none', 'answers' => 'no'), 'junk'),
));
check($widened['sshd']['pubkey_authentication'] === 'yes' && $widened['sshd']['max_auth_tries'] === 6
	&& $widened['sshd']['ports'] === array('22', '2222x') && $widened['sshd']['allow_users'] === 'unknown' && $widened['sshd']['allow_groups'] === array(),
	'sshd\'s widened settings are kept, sanitised, a non-list list read as unknown', var_export($widened['sshd'], true));
// Who sshd refuses (host_report.sh 1.65): a value that is exactly * means every
// account and is kept; any other is a name, cleaned like the rest.
$deny = function ($v) {
	$out = JobResultProcessor::sanitise_host_report(array('sshd' => array('password_authentication' => 'yes', 'permit_root_login' => 'no', 'deny_users' => $v)));
	return $out['sshd']['deny_users'] ?? 'absent';
};
check($deny(array('*')) === array('*') && $deny(array('bob', '*', 'al;ice')) === array('*', 'bob', 'alice'),
	'sshd.deny_users keeps a value that is exactly *, first, among cleaned names', json_encode($deny(array('bob', '*', 'al;ice'))));
check($deny(array('*x', 'a*')) === array('x', 'a') && $deny(array()) === array() && $deny('*') === 'unknown',
	'a star inside a name is not every account, an empty list is empty, and a non-list reads unknown');
check(!array_key_exists('deny_users', $widened['sshd']), 'and absent from an older node\'s report, it is absent');
check($widened['answers'] === array('apache2' => 'yes', 'php-fpm' => 'unknown', 'postgresql' => 'unknown'),
	'answers keep the three services only, each yes, no or unknown', var_export($widened['answers'], true));
check($widened['served_certificates'] === array(array('domain' => 'a.exampleb', 'days_left' => 12, 'primary' => false, 'self_signed' => false)),
	'a served certificate needs a name and whole days', var_export($widened['served_certificates'], true));
$self_signed = JobResultProcessor::sanitise_host_report(array('served_certificates' => array(
	array('domain' => 'c.example', 'days_left' => 3600, 'self_signed' => true),
	array('domain' => 'd.example', 'days_left' => 3600, 'self_signed' => 'yes'))))['served_certificates'];
check($self_signed[0]['self_signed'] === true && $self_signed[1]['self_signed'] === false,
	'self_signed is kept when it is true and nothing else', var_export($self_signed, true));
check($widened['containers'] === array(array('name' => 'site1', 'state' => 'running', 'health' => 'none', 'answers' => 'no')),
	'a container keeps its four facts; anything else in the list is dropped', var_export($widened['containers'], true));
$held_c = JobResultProcessor::sanitise_host_report(array('containers' => array(
	array('name' => 'old1', 'state' => 'exited', 'health' => 'none', 'answers' => 'no', 'held' => true),
	array('name' => 'site2', 'state' => 'running', 'health' => 'none', 'answers' => 'yes', 'held' => false),
	array('name' => 'site3', 'state' => 'running', 'health' => 'none', 'answers' => 'yes', 'held' => 'yes'))))['containers'];
check(($held_c[0]['held'] ?? null) === true && !array_key_exists('held', $held_c[1]) && !array_key_exists('held', $held_c[2]),
	'a container held stopped keeps its mark; false or anything but true leaves none', var_export($held_c, true));
check(JobResultProcessor::sanitise_host_report(array('containers' => 'none'))['containers'] === 'none',
	'a machine with no docker says none');
// A container its host records as quiet (host_report 1.27: a dormant copy, a frozen source).
$quiet_c = JobResultProcessor::sanitise_host_report(array('containers' => array(
	array('name' => 'copy1', 'state' => 'running', 'health' => 'healthy', 'answers' => 'quiet'),
	array('name' => 'site4', 'state' => 'running', 'health' => 'none', 'answers' => 'maybe'))))['containers'];
check(($quiet_c[0]['answers'] ?? null) === 'quiet' && ($quiet_c[1]['answers'] ?? null) === 'unknown',
	'a quiet container stays quiet; an answer outside the set reads unknown', var_export($quiet_c, true));
// A site's code check and the host's restrictions (host_report 1.21, specs/host_restrictions.md D8).
$cc = JobResultProcessor::sanitise_host_report(array('host_restrictions' => array('unsigned_packages' => 'refuse', 'Bad Name' => 'x', 'other' => '<b>'),
	'containers' => array(
	array('name' => 's1', 'state' => 'running', 'code_check' => array('state' => 'failed', 'at' => '2026-10-13T01:40:00Z', 'extra' => 1,
		'failures' => array(array('kind' => 'plugin', 'name' => 'mail box<', 'verdict' => 'tampered', 'file' => 'inc/a b.php;rm'),
			array('kind' => 'evil', 'name' => 'x', 'verdict' => 'whatever', 'file' => array()), 'junk'))),
	array('name' => 's2', 'state' => 'running', 'code_check' => array('state' => 'ok', 'at' => 'yesterday')),
	array('name' => 's3', 'state' => 'running', 'code_check' => 'none'),
	array('name' => 's4', 'state' => 'running', 'code_check' => array('state' => 'fine')),
	array('name' => 's5', 'state' => 'running'))));
check($cc['host_restrictions'] === array('unsigned_packages' => 'refuse'),
	'host restrictions keep a well-formed name and value only', var_export($cc['host_restrictions'], true));
check($cc['containers'][0]['code_check'] === array('state' => 'failed', 'at' => '2026-10-13T01:40:00Z', 'failures' => array(
		array('kind' => 'plugin', 'name' => 'mailbox', 'verdict' => 'tampered', 'file' => 'inc/ab.phprm'),
		array('kind' => 'unknown', 'name' => 'x', 'verdict' => 'unknown', 'file' => ''))),
	'a failed code check keeps each failure, every field reduced to what it may hold', var_export($cc['containers'][0]['code_check'], true));
check($cc['containers'][1]['code_check']['state'] === 'ok' && $cc['containers'][1]['code_check']['at'] === 'unknown'
	&& $cc['containers'][2]['code_check'] === 'none' && $cc['containers'][3]['code_check'] === 'unknown'
	&& !array_key_exists('code_check', $cc['containers'][4]),
	'a code check: a bad time is unknown, none kept, a state it does not know is unknown, an older report absent', var_export($cc['containers'], true));
// A site past the report's shared failure budget (host_report 1.49) keeps how
// many it left out and whether all are a release mismatch; nothing else does.
$om = JobResultProcessor::sanitise_host_report(array('containers' => array(
	array('name' => 'p1', 'state' => 'running', 'code_check' => array('state' => 'failed', 'at' => '2026-10-13T01:40:00Z', 'failures' => array(),
		'omitted' => 7, 'wrong_release_only' => true)),
	array('name' => 'p2', 'state' => 'running', 'code_check' => array('state' => 'failed', 'at' => '2026-10-13T01:40:00Z', 'failures' => array(),
		'omitted' => 999999, 'wrong_release_only' => 'yes')),
	array('name' => 'p3', 'state' => 'running', 'code_check' => array('state' => 'failed', 'at' => '2026-10-13T01:40:00Z', 'failures' => array(),
		'omitted' => 0, 'wrong_release_only' => true)))))['containers'];
check(($om[0]['code_check']['omitted'] ?? null) === 7 && ($om[0]['code_check']['wrong_release_only'] ?? null) === true
	&& ($om[1]['code_check']['omitted'] ?? null) === 200 && ($om[1]['code_check']['wrong_release_only'] ?? null) === false
	&& !array_key_exists('omitted', $om[2]['code_check']) && !array_key_exists('wrong_release_only', $om[2]['code_check']),
	'a code check keeps omitted (at most 200) and wrong_release_only (true only when it says true), and neither when nothing was left out',
	var_export($om, true));
check(JobResultProcessor::sanitise_host_report(array('host_restrictions' => 'none'))['host_restrictions'] === 'none'
	&& JobResultProcessor::sanitise_host_report(array('host_restrictions' => 'yes'))['host_restrictions'] === 'unknown'
	&& JobResultProcessor::sanitise_host_report(array())['host_restrictions'] === null,
	'host restrictions: none kept, anything else unknown, an older report absent');
// A Docker host's disk pool (host_report 1.15): its figures kept, none kept,
// anything else unknown, an older report's absence kept absent (null).
$dp = JobResultProcessor::sanitise_host_report(array('disk_pool' => array('used_bytes' => 5, 'total_bytes' => 10, 'avail_bytes' => 4, 'prjquota' => true, 'evil' => '<b>')))['disk_pool'];
check($dp === array('used_bytes' => 5, 'total_bytes' => 10, 'avail_bytes' => 4, 'prjquota' => true, 'device' => '', 'root_keeps_bytes' => 0),
	'a disk pool keeps its figures and quota state, nothing else', var_export($dp, true));
$dp_keeps = JobResultProcessor::sanitise_host_report(array('disk_pool' => array('used_bytes' => 5, 'total_bytes' => 10, 'root_keeps_bytes' => 3221225472)))['disk_pool'];
$dp_bad = JobResultProcessor::sanitise_host_report(array('disk_pool' => array('used_bytes' => 5, 'total_bytes' => 10, 'root_keeps_bytes' => '<b>')))['disk_pool'];
check($dp_keeps['root_keeps_bytes'] === 3221225472 && $dp_bad['root_keeps_bytes'] === 0,
	'what the root disk keeps is stored as a number, and anything else reads 0 (host_report 1.56)');
$dv = JobResultProcessor::sanitise_host_report(array('disk_pool' => array('used_bytes' => 5, 'total_bytes' => 10, 'avail_bytes' => 4,
	'prjquota' => true, 'device' => '/dev/disk/by-id/scsi-0Linode_Volume_mgr-b-vol')))['disk_pool']['device'];
$dx = JobResultProcessor::sanitise_host_report(array('disk_pool' => array('device' => '/dev/x; rm -rf /')))['disk_pool']['device'];
check($dv === '/dev/disk/by-id/scsi-0Linode_Volume_mgr-b-vol' && $dx === '',
	'and the device it is on, held to the shape of a device path (host_report 1.22)');
check(JobResultProcessor::sanitise_host_report(array('disk_pool' => 'not_mounted'))['disk_pool'] === 'not_mounted',
	'a data root declared and not mounted stays not_mounted, never none (host_report 1.18)');
check(JobResultProcessor::sanitise_host_report(array('disk_pool' => 'none'))['disk_pool'] === 'none'
	&& JobResultProcessor::sanitise_host_report(array('disk_pool' => 'rm -rf'))['disk_pool'] === 'unknown'
	&& JobResultProcessor::sanitise_host_report(array())['disk_pool'] === null,
	'no pool is none, a stranger value unknown, an older report null');
// A multi-tenant host takes 50 sites; the report lists up to 100 (host_report
// 1.13), each with its outbound figures.
$many = array(); $many_figs = array();
for ($i = 1; $i <= 120; $i++) {
	$many[] = array('name' => sprintf('site%03d', $i), 'state' => 'running', 'health' => 'none', 'answers' => 'yes');
	$many_figs[sprintf('site%03d', $i)] = array('ceiling_mbit' => 200, 'conn_rate' => 40, 'conn_burst' => 120, 'open_conns' => 512);
}
$many = JobResultProcessor::sanitise_host_report(array('containers' => $many, 'outbound_limits' => array(
	'state' => 'on', 'since' => 1, 'web_user_dropped' => 'none', 'figures' => array(), 'sites' => $many_figs)));
check(JobResultProcessor::HOST_REPORT_MAX_SITES === 100 && count($many['containers']) === 100
	&& $many['containers'][99]['name'] === 'site100' && count($many['outbound_limits']['sites']) === 100
	&& array_key_last($many['outbound_limits']['sites']) === 'site100',
	'a host\'s sites are kept up to 100, the first hundred, in its containers and its outbound figures',
	count($many['containers']) . '/' . count($many['outbound_limits']['sites']));
check(count($capped['failed_units']) === JobResultProcessor::HOST_REPORT_MAX_LIST, 'failed units are capped at the list bound');
check($capped['failed_units'][0] === 'scriptalert1script.service' && $capped['failed_units'][1] === 'abrm-rf',
	'unit names are reduced to safe characters', var_export(array_slice($capped['failed_units'], 0, 2), true));
check($capped['expected_units']['fail2ban'] === 'unknown' && $capped['expected_units']['apache2'] === 'unknown'
	&& $capped['expected_units']['php-fpm'] === 'active' && $capped['expected_units']['cron'] === 'unknown' && !isset($capped['expected_units']['extra']),
	'an unrecognised state is unknown, a missing unit is unknown, an extra unit is dropped');
check(count($capped['fail2ban_jails']) <= JobResultProcessor::HOST_REPORT_MAX_LIST
	&& strlen($capped['fail2ban_jails'][0]['name']) === JobResultProcessor::HOST_REPORT_MAX_NAME
	&& $capped['fail2ban_jails'][0]['banned'] === 'unknown',
	'jail names are capped, a negative count is unknown, a nameless or non-object jail is dropped');
check($capped['ssh_auth_failures_24h'] === 'unknown', 'a count that is not a number is unknown: no text from the node is kept in it');
check($capped['sshd'] === array('password_authentication' => 'yesb', 'permit_root_login' => 'unknown'),
	'sshd values are lowercased letters and dashes only', var_export($capped['sshd'], true));
check($capped['disk']['path'] === '../../etc/passwdx' && $capped['disk']['used_bytes'] === 12 && $capped['disk']['total_bytes'] === 'unknown',
	'the disk path is reduced to path characters and byte figures must be numbers');
check($capped['disk']['avail_bytes'] === 'unknown' && $capped['disk']['inodes_used_pct'] === 'unknown',
	'a node too old to report free space or inode use says unknown, which reads differently from zero');
check($capped['kernel_events_24h'] === 'unknown',
	'kernel events that are not an object are unknown for the whole object, not three zeros');
$ke = JobResultProcessor::sanitise_host_report(array(
	'kernel_events_24h' => array('oom' => 2, 'enospc' => '1', 'io_error' => 'lots', 'kernel_warning' => 3, 'extra' => 9),
	'disk' => array('avail_bytes' => 5, 'inodes_used_pct' => 120),
));
check($ke['kernel_events_24h'] === array('oom' => 2, 'enospc' => 1, 'io_error' => 'unknown', 'kernel_warning' => 3),
	'each kernel count is a number or unknown, kernel_warning kept, and an extra key is dropped', var_export($ke['kernel_events_24h'], true));
$ke_old = JobResultProcessor::sanitise_host_report(array('kernel_events_24h' => array('oom' => 0, 'enospc' => 0, 'io_error' => 0)));
check($ke_old['kernel_events_24h']['kernel_warning'] === 'unknown',
	'a report from before kernel_warning reads it as unknown, never 0');
$ke_new = JobResultProcessor::sanitise_host_report(array('kernel_events_24h' => array('oom' => 0, 'enospc' => 0, 'io_error' => 0,
	'kernel_warning' => 0, 'conntrack_full' => 4, 'syn_flood' => 'x')));
check(($ke_new['kernel_events_24h']['conntrack_full'] ?? null) === 4 && ($ke_new['kernel_events_24h']['syn_flood'] ?? null) === 'unknown',
	'host_report 1.38\'s two connection-drop counts are kept, each a number or unknown', var_export($ke_new['kernel_events_24h'], true));
check(!array_key_exists('conntrack_full', $ke['kernel_events_24h']),
	'an older report that does not carry them leaves them out: not reported, never 0');
$kt = JobResultProcessor::sanitise_host_report(array('kernel_event_times_24h' => array(
	'conntrack_full' => array('first' => 1765000060, 'last' => 1765000180, 'line' => 'nf_conntrack: table full'),
	'oom' => array('first' => 1765000180, 'last' => 1765000060), 'enospc' => 'unknown',
	'io_error' => array('first' => '1765000060', 'last' => 1765000180), 'made_up' => array('first' => 1, 'last' => 2))));
check($kt['kernel_event_times_24h'] === array('conntrack_full' => array('first' => 1765000060, 'last' => 1765000180)),
	'host_report 1.59\'s event times: two whole numbers in order per known kind, nothing else of the entry, every other entry dropped',
	var_export($kt['kernel_event_times_24h'], true));
check($ke['kernel_event_times_24h'] === null,
	'a report that carries no event times keeps none');
// update_database (agent 1.150.3): what the schema pass reported.
$ud_out = "Added column usr_users.usr_note<br>\n"
	. 'UPDATE_DATABASE_RESULT: {"migrations":[{"version":"0.8.77","outcome":"applied","rows":3},{"version":"mailbox/0.4","outcome":"failed","rows":null,"sql":"x"}],'
	. '"schema_changes":["Added column usr_users.usr_note","<b>bold</b>"]}' . "\nDatabase update script failed<br>\n";
$ud = JobResultProcessor::update_database_result($ud_out);
check($ud['reported'] === true && $ud['busy'] === false
	&& $ud['migrations'] === array(array('version' => '0.8.77', 'outcome' => 'applied', 'rows' => 3), array('version' => 'mailbox/0.4', 'outcome' => 'failed', 'rows' => null))
	&& $ud['schema_changes'] === array('Added column usr_users.usr_note', 'bbold/b'),
	'update_database: each migration held to version, outcome and rows, each schema change to plain text', var_export($ud, true));
check(strpos(JobResultProcessor::update_database_stop_reason($ud_out), '1 migration failed: mailbox/0.4.') === 0,
	'a failed run says which migration failed', JobResultProcessor::update_database_stop_reason($ud_out));
$ud_busy = JobResultProcessor::update_database_result("update_database is already running in another process. Exiting.\nDatabase update script failed<br>\n");
check($ud_busy['busy'] === true && $ud_busy['reported'] === false
	&& strpos(JobResultProcessor::update_database_stop_reason("update_database is already running in another process. Exiting.\n"), 'Nothing was changed.') !== false,
	'a run turned away by another run says so, and that nothing was changed');
check(JobResultProcessor::update_database_stop_reason("PHP Fatal error: something\n") === ''
	&& JobResultProcessor::update_database_result('')['reported'] === false,
	'a transcript with no result line reports nothing and gives no reason of its own');
$lb = JobResultProcessor::sanitise_host_report(array('last_boot' => array('booted_at' => 1765000000, 'previous_end' => 'power_key', 'who' => 'root')));
check($lb['last_boot'] === array('booted_at' => 1765000000, 'previous_end' => 'power_key'),
	'host_report 1.60\'s last_boot: a time and one word from the closed list, nothing else of it', var_export($lb['last_boot'], true));
$lb_bad = JobResultProcessor::sanitise_host_report(array('last_boot' => array('booted_at' => '1765000000', 'previous_end' => 'root logged in from 203.0.113.9')));
check($lb_bad['last_boot'] === array('booted_at' => 'unknown', 'previous_end' => 'unknown') && $ke['last_boot'] === null,
	'a time that is not a number and an end that is not one of the words are unknown; a report without last_boot keeps none');
$lb_node = new ManagedNode(NULL);
$lb_node->set('mgn_last_host_report', array('last_boot' => array('booted_at' => 1765000600, 'previous_end' => 'none')));
check(strpos((string)JobResultProcessor::restart_since($lb_node, 1765000000, 1765000700), 'booted at Dec 6 05:56 UTC, while this job was running. How the run before it ended: no shutdown was recorded') !== false
	&& JobResultProcessor::restart_since($lb_node, 1765000600, 1765000700) === null
	&& JobResultProcessor::restart_since($lb_node, 1765000000, 1765000599) === null,
	'restart_since: a machine that booted while the job ran says so with how the run before ended; one that booted before it started or after it ended says nothing',
	(string)JobResultProcessor::restart_since($lb_node, 1765000000, 1765000700));

// The pinned kernel settings (host_report 1.29, multi_tenant_host_hardening D1).
$hd = function ($h) { return JobResultProcessor::sanitise_host_report(array('hardening' => $h))['hardening']; };
check($hd(array('state' => 'drift', 'pinned' => '38', 'unread' => 1, 'drift' => array(array('key' => 'kernel.yama.ptrace_scope', 'live' => '0', 'want' => '1'))))
		=== array('state' => 'drift', 'pinned' => 38, 'unread' => 1, 'drift' => array(array('key' => 'kernel.yama.ptrace_scope', 'live' => '0', 'want' => '1'))),
	'hardening keeps its state, counts and each setting not held');
check($hd(array('state' => 'loose')) === 'unknown' && $hd('ok') === 'unknown' && $hd('unknown') === 'unknown',
	'a state that is not ok or drift, or no object, is unknown');
$many = array();
for ($i = 0; $i < 30; $i++) { $many[] = array('key' => 'net.ipv4.k' . $i, 'live' => '1', 'want' => '0'); }
$many[] = array('key' => 'Kernel.X', 'live' => '1', 'want' => '0');
check(count($hd(array('state' => 'drift', 'pinned' => 38, 'unread' => 0, 'drift' => $many))['drift']) === JobResultProcessor::HOST_REPORT_MAX_LIST,
	'the drift list is capped');
check($hd(array('state' => 'drift', 'pinned' => 38, 'unread' => 0, 'drift' => array(array('key' => 'Kernel.X', 'live' => '1', 'want' => '0'),
		array('key' => 'fs.protected_fifos', 'live' => '$(id)', 'want' => '2'))))['drift'] === array(array('key' => 'fs.protected_fifos', 'live' => 'unknown', 'want' => '2')),
	'a key that is not a lowercase dotted name is dropped; a value that is not a word is unknown');
$iface = array(array('key' => 'net.ipv6.conf.eth0/100.accept_redirects', 'live' => '1', 'want' => '0'),
	array('key' => 'net.ipv4.conf.enP2p1s0.send_redirects', 'live' => '1', 'want' => '0'));
check($hd(array('state' => 'drift', 'pinned' => 41, 'unread' => 0, 'drift' => $iface))['drift'] === $iface,
	"an interface's own setting is kept, its name as sysctl spells it");
check(JobResultProcessor::sanitise_host_report(array())['hardening'] === null
		&& JobResultProcessor::sanitise_host_report(JobResultProcessor::sanitise_host_report(array()))['hardening'] === null,
	'a report from before hardening keeps it null, read back too (reviewer2 R5)');
// The nightly replacement of the site containers (host_report 1.31, multi_tenant_host_hardening D9).
$srf = function ($r) { return JobResultProcessor::sanitise_host_report(array('site_refresh' => $r))['site_refresh']; };
$sr_in = array('installed_at' => '2026-10-10T01:00:00Z', 'checked_at' => '2026-10-17T01:40:00Z', 'checked_ok_at' => '2026-10-17T01:40:00Z',
	'check' => 'ok', 'check_error' => '', 'base_version' => '2.2', 'base_id' => '88bf90ef691d', 'base_built_at' => '2026-10-17T01:42:00Z',
	'base_due' => 'fix', 'ran_at' => '2026-10-17T01:40:00Z', 'run' => 'held', 'run_error' => '', 'pending' => 10, 'pending_security' => 9,
	'sites' => 3, 'sites_due' => 1, 'security_packages' => array('apache2', 'curl'),
	'replaced' => array(array('site' => 'sa', 'down_seconds' => 10.4)), 'passed_over' => array(array('site' => 'wd5', 'why' => 'busy')),
	'holds' => array(array('site' => 'sb', 'outcome' => 'rolled_back', 'reason' => 'not healthy within 180 s', 'at' => '2026-10-17T01:50:00Z', 'base' => '88bf90ef691d')),
	'scheduled' => true);
$sr = $srf($sr_in);
check(is_array($sr) && $sr['pending_security'] === 9 && $sr['base_due'] === 'fix' && $sr['run'] === 'held'
		&& $sr['replaced'] === array(array('site' => 'sa', 'down_seconds' => 10.4)) && $sr['passed_over'] === array(array('site' => 'wd5', 'why' => 'busy'))
		&& $sr['holds'][0]['site'] === 'sb' && $sr['holds'][0]['outcome'] === 'rolled_back' && $sr['scheduled'] === true && $sr['checked_ok_at'] === '2026-10-17T01:40:00Z',
	'site_refresh keeps its check, its run, each site replaced and passed over, the hold and the timer', json_encode($sr));
check($srf($sr) === $sr, 'site_refresh reads back the same from a stored report');
// The security fixes waiting and what runs replaced code (host_report 1.37, fleet_security_patching WP1).
$spf = function ($r) { return JobResultProcessor::sanitise_host_report(array('security_pending' => $r))['security_pending']; };
$sp_in = array('installed_at' => '2026-10-22T00:00:00Z', 'checked_at' => '2026-10-22T13:50:00Z', 'checked_ok_at' => '2026-10-22T13:50:00Z',
	'check' => 'ok', 'check_error' => '', 'lists_at' => '2026-10-22T13:49:00Z', 'lists_error' => '', 'pending' => 2, 'critical' => 1,
	'packages' => array(array('package' => 'php8.3-fpm', 'installed' => '8.3.6-0ubuntu0.24.04.12', 'candidate' => '1:8.3.6~rc1+x', 'critical' => true),
		array('package' => 'curl', 'installed' => 'none', 'candidate' => '8.5.0', 'critical' => false)),
	'scheduled' => true);
$sp = $spf($sp_in);
check(is_array($sp) && $sp['pending'] === 2 && $sp['critical'] === 1 && $sp['packages'][0]['candidate'] === '1:8.3.6~rc1+x' && $sp['packages'][0]['critical'] === true
		&& $sp['scheduled'] === true && $spf($sp) === $sp,
	'security_pending keeps its counts, each package with its versions (an epoch, a tilde, a plus) and whether critical; reads back the same', json_encode($sp));
$spb = $spf(array_merge($sp_in, array('check' => 'maybe', 'checked_at' => 'now', 'packages' => array(array('package' => 'a b'), array('package' => 'x', 'critical' => 'yes')))));
check($spb['check'] === '' && $spb['checked_at'] === '' && count($spb['packages']) === 1 && $spb['packages'][0]['critical'] === false,
	'security_pending: a word off its list or a time not its shape is empty; a name not a package\'s is dropped; critical only when literally true', json_encode($spb));
$spl = $spf(array_merge($sp_in, array('lists_failing_since' => '2026-10-22T10:30:00Z')));
check($sp['lists_failing_since'] === '' && $spl['lists_failing_since'] === '2026-10-22T10:30:00Z' && $spf($spl) === $spl
		&& $spf(array('lists_failing_since' => 'a while') + $sp_in)['lists_failing_since'] === '',
	'security_pending keeps since when the package lists could not all be refreshed (host_report 1.71); empty from an older node');
check($spf('none') === 'none' && $spf(7) === 'unknown' && JobResultProcessor::sanitise_host_report(array())['security_pending'] === null,
	'security_pending: none where it never ran, unknown for anything not its shape, null from an older node');
// The package fixes ahead of Ubuntu (host_report 1.42, specs/package_fixes_ahead_of_ubuntu.md WP3).
$pff = function ($r) { return JobResultProcessor::sanitise_host_report(array('package_fixes' => $r))['package_fixes']; };
$pf_in = array('updated' => '2026-11-20T03:00:00Z', 'fixes' => array(
	array('source' => 'php8.5', 'version' => '8.5.4-0ubuntu1.5+joinery1', 'installed' => true, 'handed_back' => null,
		'ubuntu_lacks' => array('version' => '8.5.4-0ubuntu1.6', 'cves' => 'CVE-2026-129289,CVE-26-1'), 'ahead_of_build' => null, 'source_refused' => false),
	array('source' => 'postfix', 'version' => '3.10.6-4ubuntu2.2+joinery1', 'installed' => 'yes', 'handed_back' => '3.10.6-4ubuntu2.3',
		'ubuntu_lacks' => null, 'ahead_of_build' => null, 'source_refused' => true),
	array('source' => 'a b', 'version' => '1')));
$pf = $pff($pf_in);
check(is_array($pf) && count($pf['fixes']) === 2 && $pf['fixes'][0]['ubuntu_lacks'] === array('version' => '8.5.4-0ubuntu1.6', 'cves' => array('CVE-2026-129289'))
		&& $pf['fixes'][1]['installed'] === false && $pf['fixes'][1]['handed_back'] === '3.10.6-4ubuntu2.3' && $pf['fixes'][1]['source_refused'] === true
		&& $pf['updated'] === '2026-11-20T03:00:00Z' && $pff($pf) === $pf,
	'package_fixes keeps each fix; a CVE id not its shape and a source not a package\'s are dropped; installed only when literally true; reads back the same', json_encode($pf));
check($pff('none') === 'none' && $pff(7) === 'unknown' && JobResultProcessor::sanitise_host_report(array())['package_fixes'] === null,
	'package_fixes: none where none was looked at, unknown for anything not its shape, null from an older node');
$nr = JobResultProcessor::sanitise_host_report(array('services_needing_restart' => array('source' => 'needrestart', 'services' => array('php8.3-fpm.service', 'a b;c', 7))))['services_needing_restart'];
check($nr === array('source' => 'needrestart', 'services' => array('php8.3-fpm.service'), 'first_seen' => array()), 'services_needing_restart keeps its source and the names that are names', json_encode($nr));
$nr = JobResultProcessor::sanitise_host_report(array('services_needing_restart' => array('source' => 'needrestart', 'services' => array('dbus.service'),
	'first_seen' => array('dbus.service' => 1700000000, 'gone.service' => 1700000000, 'x' => 'soon'))))['services_needing_restart'];
check($nr['first_seen'] === array('dbus.service' => 1700000000), '  first_seen keeps a time for a service listed, nothing else', json_encode($nr));
$prev = array('services_needing_restart' => array('source' => 'needrestart', 'services' => array('dbus.service', 'cron.service'),
	'first_seen' => array('dbus.service' => 1700000000, 'cron.service' => 1700000000)));
$next = array('services_needing_restart' => array('source' => 'needrestart', 'services' => array('dbus.service', 'ssh.service'), 'first_seen' => array()));
$c = JobResultProcessor::host_report_restart_first_seen($prev, $next, 1700009999)['services_needing_restart']['first_seen'];
check($c === array('dbus.service' => 1700000000, 'ssh.service' => 1700009999),
	'host_report_restart_first_seen: a service still listed keeps the time it was first seen, a new one is seen now, one gone is dropped', json_encode($c));
$c = JobResultProcessor::host_report_restart_first_seen(null, $next, 1700009999)['services_needing_restart']['first_seen'];
check($c === array('dbus.service' => 1700009999, 'ssh.service' => 1700009999), '  with no report before it, every one is seen now', json_encode($c));
check(JobResultProcessor::host_report_restart_first_seen($prev, array('services_needing_restart' => 'unknown'), 1700009999) === array('services_needing_restart' => 'unknown'),
	'  a report that could not tell is left as it is');
check(strpos(file_get_contents(__DIR__ . '/../includes/JobResultProcessor.php'), '$report = self::host_report_restart_first_seen($previous, $report, time());') !== false,
	'  a host report is stored with the times carried from the one it replaces');
check(JobResultProcessor::sanitise_host_report(array('services_needing_restart' => 'unknown'))['services_needing_restart'] === 'unknown'
		&& JobResultProcessor::sanitise_host_report(array())['services_needing_restart'] === null,
	'services_needing_restart: unknown when the node could not tell, null from an older node');
check($sr['running'] === false && $srf(array_merge($sr_in, array('running' => true)))['running'] === true
		&& $srf(array_merge($sr_in, array('running' => 'yes')))['running'] === false,
	'site_refresh.running (host_report 1.36): true only when the report says literally true; absent is false');
$bad = $srf(array_merge($sr_in, array('checked_at' => 'yesterday', 'base_due' => 'always', 'run' => 'rm -rf', 'base_id' => 'zz',
	'security_packages' => array('curl', '-o evil', array('x')), 'replaced' => array(array('site' => '../x', 'down_seconds' => 1), array('site' => 'sa', 'down_seconds' => 'fast')),
	'passed_over' => array(array('site' => 'sb', 'why' => 'tired'), array('site' => 'sc', 'why' => 'timed_out')),
	'holds' => array(array('site' => 'sb', 'outcome' => 'kaput', 'reason' => '<script>x</script>"q"', 'at' => 'now', 'base' => 'x'), array('site' => '../x'), 'junk'), 'scheduled' => 'yes')));
check($bad['checked_at'] === '' && $bad['base_due'] === '' && $bad['run'] === '' && $bad['base_id'] === ''
		&& $bad['security_packages'] === array('curl') && $bad['replaced'] === array(array('site' => 'sa', 'down_seconds' => null))
		&& $bad['passed_over'] === array(array('site' => 'sb', 'why' => 'refused'), array('site' => 'sc', 'why' => 'timed_out'))
		&& $bad['holds'] === array(array('site' => 'sb', 'outcome' => 'rolled_back', 'reason' => 'scriptx/scriptq', 'at' => '', 'base' => '')) && $bad['scheduled'] === false,
	'site_refresh: a word off its list, a time or id not its shape, a name that is not a site\'s, a reason with markup: each reduced or dropped', json_encode($bad));
check($srf('none') === 'none' && $srf('x') === 'unknown' && JobResultProcessor::sanitise_host_report(array())['site_refresh'] === null,
	'site_refresh: none where it never ran, unknown for anything not its shape, null from a report before the field');
check(JobResultProcessor::sanitise_host_report(array('containers' => array(array('name' => 'sa', 'state' => 'running', 'replacing' => true),
		array('name' => 'sb', 'state' => 'running', 'replacing' => 'yes'))))['containers'][0]['replacing'] === true
	&& !isset(JobResultProcessor::sanitise_host_report(array('containers' => array(array('name' => 'sb', 'state' => 'running', 'replacing' => 'yes'))))['containers'][0]['replacing']),
	'a container being replaced keeps replacing; anything but true is not kept');
check($ke['disk']['avail_bytes'] === 5 && $ke['disk']['inodes_used_pct'] === 'unknown',
	'a percentage outside 0..100 is unknown');
check($capped['memory'] === array('used_bytes' => 'unknown', 'total_bytes' => 'unknown') && $capped['swap'] === array('used_bytes' => 'unknown', 'total_bytes' => 'unknown'),
	'a gauge that is not an object, or is missing, is unknown in both figures');
check($capped['reboot_required'] === 'unknown' && $capped['unattended_upgrades_last_run'] === 'unknown' && $capped['generated_at'] === 'unknown',
	'a string "true", a negative time and a fractional time are all unknown');
$rb = JobResultProcessor::sanitise_host_report(array('reboot_required' => true, 'reboot_required_since' => 'Tuesday'));
$rb_none = JobResultProcessor::sanitise_host_report(array('reboot_required' => false, 'reboot_required_since' => 1789280500));
$rb_old = JobResultProcessor::sanitise_host_report(array('reboot_required' => true));
check($rb['reboot_required_since'] === 'unknown' && $rb_none['reboot_required_since'] === null && $rb_old['reboot_required_since'] === 'unknown',
	'a pending reboot\'s time is a time or unknown (an older node sends none); with none pending it is null, whatever was sent');
check($capped['os'] === array('id' => 'ubuntub', 'version' => 'unknown', 'codename' => 'unknown',
		'kernel' => 'unknown', 'container' => 'unknown',
		'release_upgrade' => array('offered' => 'unknown', 'checked_at' => 'unknown')),
	'os words are lowercased and bounded, versions must be dotted digits, and text is never kept as a version', var_export($capped['os'], true));
$os_k = JobResultProcessor::sanitise_host_report(array('os' => array('kernel' => '6.8.0-149-generic', 'container' => true)));
$os_bad = JobResultProcessor::sanitise_host_report(array('os' => array('kernel' => '6.8 <b>', 'container' => 'true')));
check($os_k['os']['kernel'] === '6.8.0-149-generic' && $os_k['os']['container'] === true
	&& $os_bad['os']['kernel'] === 'unknown' && $os_bad['os']['container'] === 'unknown',
	'os keeps the running kernel and whether it is a container (host_report 1.58); anything else is unknown');
$os_none = JobResultProcessor::sanitise_host_report(array('os' => array('release_upgrade' => array('offered' => 'none', 'checked_at' => 5))));
check($os_none['os']['release_upgrade'] === array('offered' => 'none', 'checked_at' => 5),
	'none is kept: the node checked and was offered nothing');
check(JobResultProcessor::sanitise_host_report(array())['os'] === 'unknown',
	'a node too old to report its operating system says unknown for the whole object');
check(json_encode($capped) !== false, 'the capped object encodes');

// A site container's own figures (host_report 1.7, multi_tenant_docker_hosts WP1).
$fig = function ($usec, $tx, $started = 1000) {
	return array('name' => 'site1', 'state' => 'running', 'health' => 'none', 'answers' => 'yes',
		'started_at' => $started,
		'memory' => array('used_bytes' => 200, 'peak_bytes' => 500, 'limit_bytes' => 'none', 'oom_kills' => 2),
		'cpu' => array('usage_usec' => $usec, 'limit_millicores' => 1500),
		'pids' => array('current' => 70, 'limit' => '<b>'),
		'net_tx_bytes' => $tx, 'disk_bytes' => -5, 'extra' => 'dropped',
		'since_last' => array('seconds' => 1, 'cpu_millicores' => 999999, 'net_tx_bytes' => 1));
};
$figs = JobResultProcessor::sanitise_host_report(array('containers' => array($fig(1000000, 5000))))['containers'][0];
check($figs['memory'] === array('used_bytes' => 200, 'peak_bytes' => 500, 'limit_bytes' => 'none', 'oom_kills' => 2)
	&& $figs['cpu'] === array('usage_usec' => 1000000, 'limit_millicores' => 1500)
	&& $figs['pids'] === array('current' => 70, 'limit' => 'unknown')
	&& $figs['started_at'] === 1000 && $figs['net_tx_bytes'] === 5000 && $figs['disk_bytes'] === 'unknown'
	&& !isset($figs['extra']),
	'a container\'s figures are kept as counts, none or unknown; anything else is dropped', var_export($figs, true));
$old_node = JobResultProcessor::sanitise_host_report(array('containers' => array(array('name' => 'site1', 'state' => 'running'))))['containers'][0];
check(!array_key_exists('memory', $old_node) && !array_key_exists('since_last', $old_node),
	'an older node\'s container carries no figures, rather than unknown ones');

$prev = JobResultProcessor::sanitise_host_report(array('generated_at' => 10000, 'containers' => array($fig(1000000, 5000))));
$next = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'containers' => array($fig(1000000 + 3600 * 250000, 5000 + 7200))));
$rated = JobResultProcessor::host_report_container_rates($prev, $next)['containers'][0];
check(($rated['since_last'] ?? null) === array('seconds' => 3600, 'cpu_millicores' => 250, 'net_tx_bytes' => 7200),
	'two reports an hour apart: a quarter of a core on average, and the bytes sent between them', var_export($rated['since_last'] ?? null, true));
check(json_decode(json_encode($rated), true) === JobResultProcessor::sanitise_host_report(array('containers' => array($rated)))['containers'][0],
	'the computed figure survives the sanitiser when the stored report is read back');
$first = JobResultProcessor::host_report_container_rates(null, $next)['containers'][0];
check(!isset($first['since_last']), 'the first report has nothing to compare with, and a figure the node sent is not kept');
$restarted = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'containers' => array($fig(600 * 100000, 900, 13000))));
$rs = JobResultProcessor::host_report_container_rates($prev, $restarted)['containers'][0];
check(($rs['since_last'] ?? null) === array('seconds' => 600, 'cpu_millicores' => 100, 'net_tx_bytes' => 900),
	'a container restarted between reports: its counters since the restart are the interval', var_export($rs['since_last'] ?? null, true));
$backwards = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'containers' => array($fig(10, 5000))));
check(!isset(JobResultProcessor::host_report_container_rates($prev, $backwards)['containers'][0]['since_last']),
	'a counter that went backwards with no restart gives no figure');

// Outbound limits (host_report 1.11, node_outbound_and_transfer WP3): the
// machine's state, and the packets each site's limits dropped.
// Which engine a machine's sites run on (host_report 1.26): one of four words,
// anything else unknown, null from a node that does not say.
foreach (array('podman' => 'podman', 'docker' => 'docker', 'none' => 'none', 'rm -rf /' => 'unknown', 7 => 'unknown') as $said => $kept) {
	$se = JobResultProcessor::sanitise_host_report(array('site_engine' => $said))['site_engine'];
	check($se === $kept, 'site_engine ' . var_export($said, true) . ' is kept as ' . $kept, var_export($se, true));
}
check(JobResultProcessor::sanitise_host_report(array())['site_engine'] === null, 'an older report: site_engine null');

$lim = function ($since, $web = 'none', $state = 'on', $reason = 'none') {
	return array('state' => $state, 'reason' => $reason, 'since' => $since, 'web_user_dropped' => $web);
};
$with_drops = function ($c, $dropped) { $c['outbound_dropped'] = $dropped; return $c; };
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $lim(9000, 7)))['outbound_limits'];
check($ol === array('state' => 'on', 'reason' => null, 'since' => 9000, 'web_user_dropped' => 7),
	'limits in force keep their since and the web user\'s drops', var_export($ol, true));
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $lim(9000, 'none', 'refused', 'resolver_not_loopback')))['outbound_limits'];
check($ol['state'] === 'refused' && $ol['reason'] === 'resolver_not_loopback' && $ol['since'] === null,
	'refused limits keep their reason code and no since', var_export($ol, true));
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => array('state' => 'rm -rf', 'reason' => '<b>x</b>', 'since' => -1, 'web_user_dropped' => 'lots')))['outbound_limits'];
check($ol === array('state' => 'unknown', 'reason' => null, 'since' => null, 'web_user_dropped' => 'unknown'),
	'a state the plane does not know is unknown, and nothing else of it is kept', var_export($ol, true));
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $lim(9000, 7, 'on', 'nft_refused')))['outbound_limits'];
check($ol['state'] === 'on' && $ol['reason'] === 'nft_refused' && $ol['since'] === 9000,
	'on with a reason keeps it: the last change was refused and the table before it is in force', var_export($ol, true));
check(JobResultProcessor::sanitise_host_report(array())['outbound_limits'] === null
	&& JobResultProcessor::sanitise_host_report(array('outbound_limits' => 'x'))['outbound_limits'] === 'unknown',
	'an older node reports no limits (null); one that is not an object is unknown');
// The figures in force (host_report 1.12, WP5): the machine's, who set them,
// the web server's user's ceiling, and each limited site's.
$with_figs = $lim(9000, 7);
$with_figs['figures'] = array('ceiling_mbit' => 300, 'conn_rate' => 40, 'conn_burst' => 120, 'open_conns' => 512, 'set_by' => 'plane');
$with_figs['web_ceiling_mbit'] = 25;
$with_figs['sites'] = array('s1' => array('ceiling_mbit' => 'none', 'conn_rate' => 5, 'conn_burst' => 100, 'open_conns' => 256, 'set_by' => 'plane'),
	'<b>' => array('ceiling_mbit' => 1, 'set_by' => 'someone'), 's2' => 'x');
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $with_figs))['outbound_limits'];
check(($ol['figures'] ?? null) === array('ceiling_mbit' => 300, 'conn_rate' => 40, 'conn_burst' => 120, 'open_conns' => 512, 'set_by' => 'plane')
	&& ($ol['web_ceiling_mbit'] ?? null) === 25
	&& ($ol['sites'] ?? null) === array('s1' => array('ceiling_mbit' => 'none', 'conn_rate' => 5, 'conn_burst' => 100, 'open_conns' => 256, 'set_by' => 'plane'),
		'b' => array('ceiling_mbit' => 1, 'conn_rate' => 'unknown', 'conn_burst' => 'unknown', 'open_conns' => 'unknown', 'set_by' => '')),
	'limits in force keep their figures: the machine\'s and each site\'s, who set each (plane or nothing), the web server\'s user\'s ceiling, names cleaned and an entry that is not one dropped', var_export($ol, true));
$with_figs['figures']['set_by'] = '<script>';
$with_figs['figures']['ceiling_mbit'] = '200; reboot';
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $with_figs))['outbound_limits'];
check($ol['figures']['set_by'] === '' && $ol['figures']['ceiling_mbit'] === 'unknown', 'a set_by but plane is nothing; a figure that is not one is unknown', var_export($ol['figures'], true));
$with_figs['state'] = 'off';
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $with_figs))['outbound_limits'];
check(($ol['figures']['conn_rate'] ?? null) === 40 && array_keys($ol['sites'] ?? array()) === array('s1', 'b') && $ol['since'] === null,
	'limits off keep the figures turning them on brings back, and no since (host_report 1.14)', var_export($ol, true));
$with_figs['state'] = 'refused';
$ol = JobResultProcessor::sanitise_host_report(array('outbound_limits' => $with_figs))['outbound_limits'];
check(!array_key_exists('figures', $ol) && !array_key_exists('sites', $ol), 'limits refused carry no figures', var_export($ol, true));
$c_none = JobResultProcessor::sanitise_host_report(array('containers' => array($with_drops($fig(1, 1), 'none'))))['containers'][0];
$c_bad = JobResultProcessor::sanitise_host_report(array('containers' => array($with_drops($fig(1, 1), '1;reboot'))))['containers'][0];
check($c_none['outbound_dropped'] === 'none' && $c_bad['outbound_dropped'] === 'unknown'
	&& !array_key_exists('outbound_dropped', $figs),
	'a container\'s drops are a count, none (not limited) or unknown; an older node\'s carry none at all');

$lp = JobResultProcessor::sanitise_host_report(array('generated_at' => 10000, 'outbound_limits' => $lim(9000, 40),
	'containers' => array($with_drops($fig(1000000, 5000), 100))));
$ln = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(9000, 45),
	'containers' => array($with_drops($fig(1000000 + 3600 * 250000, 5000 + 7200), 130))));
$lr = JobResultProcessor::host_report_container_rates($lp, $ln);
check(($lr['containers'][0]['since_last']['outbound_dropped'] ?? null) === 30 && ($lr['outbound_limits']['dropped_since_last'] ?? null) === 5,
	'the same run of counters: the drops between two reports, for each site and the web user', var_export($lr['containers'][0]['since_last'] ?? null, true));
check(json_decode(json_encode($lr), true)['containers'][0] === JobResultProcessor::sanitise_host_report(json_decode(json_encode($lr), true))['containers'][0]
	&& JobResultProcessor::sanitise_host_report(json_decode(json_encode($lr), true))['outbound_limits']['dropped_since_last'] === 5,
	'the drop figures survive the sanitiser when the stored report is read back');
$lboot = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(12000, 3),
	'containers' => array($with_drops($fig(1000000 + 3600 * 250000, 5000 + 7200), 4))));
$lb = JobResultProcessor::host_report_container_rates($lp, $lboot);
check(($lb['containers'][0]['since_last']['outbound_dropped'] ?? null) === 4 && ($lb['outbound_limits']['dropped_since_last'] ?? null) === 3,
	'counters that began again between the reports (a reboot): the count is the interval');
$lold = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(5000, 3),
	'containers' => array($with_drops($fig(1000000 + 3600 * 250000, 5000 + 7200), 4))));
$lo = JobResultProcessor::host_report_container_rates($lp, $lold);
check(!isset($lo['containers'][0]['since_last']['outbound_dropped']) && !isset($lo['outbound_limits']['dropped_since_last'])
	&& isset($lo['containers'][0]['since_last']['cpu_millicores']),
	'a since older than the last report that differs from it says nothing about drops, and the rest still rates');
$lback = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(9000, 2),
	'containers' => array($with_drops($fig(1000000 + 3600 * 250000, 5000 + 7200), 50))));
$lbk = JobResultProcessor::host_report_container_rates($lp, $lback);
check(!isset($lbk['containers'][0]['since_last']['outbound_dropped']) && !isset($lbk['outbound_limits']['dropped_since_last']),
	'a drop counter that went backwards in the same run gives no figure');
$lrest = JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(9000, 40),
	'containers' => array($with_drops($fig(600 * 100000, 900, 13000), 160))));
check((JobResultProcessor::host_report_container_rates($lp, $lrest)['containers'][0]['since_last']['outbound_dropped'] ?? null) === 60,
	'a container restart does not restart its drops: they belong to the machine\'s limits');
$lnolim = JobResultProcessor::host_report_container_rates(null, JobResultProcessor::sanitise_host_report(array('generated_at' => 13600, 'outbound_limits' => $lim(9000, 40))));
check(!isset($lnolim['outbound_limits']['dropped_since_last']), 'the first report has no drops to compare');

// An answer that is not the object: the columns are left alone.
$before = $hr_node->get('mgn_last_host_report_time');
$hr_bad = jrp_job($hr_node, 'host_report', "=== [Step 1/1] host_report ===\n" . json_encode(array('api_version' => '1.0', 'data' => array('output' => "bash: host_report.sh: No such file\n"))));
JobResultProcessor::process($hr_bad);
$hr_node->load();
check((string)$hr_node->get('mgn_last_host_report_time') === (string)$before,
	'a job whose output is not the object changes no stored report');
check(json_decode((string)$hr_bad->get('mjb_result'), true) === array('measured' => false),
	'and records that it measured nothing');
check(in_array('host_report', JobResultProcessor::processable_types(), true),
	'host_report is a type this processor knows');

// ---------------------------------------------------------------------------
section('host_converge: a completed run asks for the machine after it, once');

// A node whose agent offers both words; the run's transcript says the
// installer ran. process() is the real path here (the sweep and the job page
// both come through it), so the queued report is a real row.
$hc_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x09", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge',
));
function jrp_pending_host_reports($node_id) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'host_report' AND mjb_status = 'pending' AND mjb_delete_time IS NULL ORDER BY mjb_management_job_id");
	$q->execute(array((int)$node_id));
	return $q->fetchAll(PDO::FETCH_COLUMN);
}
check(jrp_pending_host_reports($hc_node->key) === array(), 'nothing is queued for the node before the run');

$hc_ok = "=== [Step 1/1] host_converge ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'output' => "core installers: running host_housekeeping.sh\ncore installers: host_housekeeping.sh: ok\n", 'output_bytes' => 90))) . "\n[Step 1/1 OK]";
$hc_job = jrp_job($hc_node, 'host_converge', $hc_ok);
JobResultProcessor::process($hc_job);
$hc_job->load();
check($hc_job->get('mjb_status') === 'completed', 'the run is green');
$queued = jrp_pending_host_reports($hc_node->key);
foreach ($queued as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
check(count($queued) === 1, 'one host_report is queued for the node so the Host card shows the machine after the run', var_export($queued, true));
if ($queued) {
	$follow = new ManagementJob($queued[0], TRUE);
	$cmd = $follow->get('mjb_commands');
	if (is_string($cmd)) { $cmd = json_decode($cmd, true); }
	check(is_array($cmd) && ($cmd['primitive'] ?? null) === 'host_report',
		'and it is the host_report primitive, dispatched through createFromBuild', var_export($cmd, true));
}

// A second run while that report is still pending does not pile another on.
$hc_job2 = jrp_job($hc_node, 'host_converge', $hc_ok);
JobResultProcessor::process($hc_job2);
check(count(jrp_pending_host_reports($hc_node->key)) === 1,
	'a report already pending is left to answer: a second completed run queues no second report');

// A run that did not complete asks for nothing: the machine is as it was.
$hc_node2 = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0a", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge',
));
$hc_bad = jrp_job($hc_node2, 'host_converge', "=== [Step 1/1] host_converge ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'output' => "core installers: WARNING - host_housekeeping.sh failed\n"))));
JobResultProcessor::process($hc_bad);
$hc_bad->load();
check($hc_bad->get('mjb_status') === 'failed', 'a failed installer turns the job red through process() too');
check(jrp_pending_host_reports($hc_node2->key) === array(),
	'and a red run queues no report');
$hc_dr = jrp_job($hc_node2, 'host_converge', "=== [Step 1/1] host_converge ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'output' => "joinery_data_root: /srv/joinery is not mounted (see: journalctl -u srv-joinery.mount)\nhost installers: the data root is not ready - nothing runs until it is (joinery_data_root.sh status says why)\n"))));
JobResultProcessor::process($hc_dr);
$hc_dr->load();
check($hc_dr->get('mjb_status') === 'failed' && strpos((string)$hc_dr->get('mjb_error_message'), 'the data root is not ready') !== false,
	'a run the data root held back is red, and says so rather than "gives no reason" (one_data_root, reviewer2 F2)',
	var_export($hc_dr->get('mjb_error_message'), true));
check(in_array('host_converge', JobResultProcessor::processable_types(), true),
	'host_converge is a type this processor knows');

// ---------------------------------------------------------------------------
section('Terminal jobs always record a result (the sweep can never re-process forever)');

// The dashboard sweep selects mjb_result IS NULL; a handler path that returns
// without recording would make that job re-processed on every render, forever.
// Handler early-returns (no node on the job) are covered by the process()
// backstop, for every job type at once.
$orphan = jrp_job(null, 'provision_certificate', 'whatever');
JobResultProcessor::process($orphan);
check((string)$orphan->get('mjb_result') !== '',
	'a job whose handler returns early still records a result via the backstop',
	var_export($orphan->get('mjb_result'), true));

// The SSH certificate path is gone with its builder (specs/ssh_single_bootstrap.md).
check(!in_array('provision_ssl', JobResultProcessor::processable_types(), true),
	'provision_ssl is no longer a job type this processor knows');
check(!in_array('discover_nodes', JobResultProcessor::processable_types(), true),
	'and neither is discover_nodes');

// ---------------------------------------------------------------------------
section('A certificate issued on the host is stamped on the site it was for');

// A container's certificate job is filed against its HOST's agent and names
// the site in for_node_id. The SITE goes active; the host is untouched.
$issued = "\033[0;32m[OK]\033[0m Issued LE certificate for site.example.com (HTTP-01)\nApache reloaded.\n";
$cert_host = jrp_node(array('mgn_ssl_state' => null));
$cert_site = jrp_node(array('mgn_ssl_state' => 'pending', 'mgn_site_url' => 'https://site.example.com',
	'mgn_container_name' => 'certsite'));
$cert_job = jrp_job($cert_host, 'provision_certificate', $issued);
$cert_job->set('mjb_parameters', array('domain' => 'site.example.com', 'for_node_id' => (int)$cert_site->key));
$cert_job->save();
JobResultProcessor::process($cert_job);
$cert_site->load(); $cert_host->load();
check($cert_site->get('mgn_ssl_state') === 'active', 'the site the job was for goes active',
	var_export($cert_site->get('mgn_ssl_state'), true));
check($cert_host->get('mgn_ssl_state') !== 'active', 'the host the job ran on is not marked');

// Without for_node_id (a bare-metal node issuing for itself) the job\'s own node is stamped.
$self_node = jrp_node(array('mgn_ssl_state' => 'pending', 'mgn_site_url' => 'https://site.example.com'));
JobResultProcessor::process(jrp_job($self_node, 'provision_certificate', $issued));
$self_node->load();
check($self_node->get('mgn_ssl_state') === 'active', 'a node issuing for itself is stamped');

// The first status check that finds the site's certificate is the reverse-DNS
// moment for a site on a machine of its own. A site in a container answers at
// its host's address, which every site there shares: none is attempted.
$status_with_cert = json_encode(array('api_version' => '1', 'data' => array('joinery_version' => '2.14.3',
	'ssl_certificate_count' => 1, 'ssl_certificates' => array(array('domains' => array('rd.example.org'),
	'not_after' => gmdate('Y-m-d H:i:s', time() + 60 * 86400) . ' UTC')))));
$own = jrp_node(array('mgn_ssl_state' => 'pending', 'mgn_site_url' => 'https://rd.example.org'));
$own_job = jrp_job($own, 'check_status', $status_with_cert);
JobResultProcessor::process($own_job);
$own_job->load();
$own_result = json_decode((string)$own_job->get('mjb_result'), true);
check(($own_result['ssl_state'] ?? null) === 'active' && array_key_exists('rdns_attempt', (array)$own_result),
	'a site on its own machine: its first active certificate is the reverse-DNS moment', (string)$own_job->get('mjb_result'));
$boxed = jrp_node(array('mgn_ssl_state' => 'pending', 'mgn_site_url' => 'https://rd.example.org', 'mgn_container_name' => 'rdsite'));
$boxed_job = jrp_job($boxed, 'check_status', $status_with_cert);
JobResultProcessor::process($boxed_job);
$boxed_job->load();
$boxed_result = json_decode((string)$boxed_job->get('mjb_result'), true);
check(($boxed_result['ssl_state'] ?? null) === 'active' && !array_key_exists('rdns_attempt', (array)$boxed_result),
	'a site in a container: active, and no reverse DNS set on its host\'s shared address', (string)$boxed_job->get('mjb_result'));

// ---------------------------------------------------------------------------
section('The secret a compiled-names job carried does not outlive the job');

$fe_node = jrp_node(array());
$fe_job = jrp_job($fe_node, 'fleet_enroll', json_encode(array('api_version' => '1.0',
	'data' => array('output' => "FLEET_ENROLL=ok\nservice_url=https://x\n"))));
$fe_job->set('mjb_commands', array('primitive' => 'fleet_enroll', 'params' => array(
	'service_url' => 'https://x', 'public_key' => 'public_abcdefgh12345678', 'secret_key' => 'secret_abcdefgh12345678')));
$fe_job->set('mjb_parameters', array('service_url' => 'https://x', 'public_key' => 'public_abcdefgh12345678', 'secret_key' => 'secret_abcdefgh12345678'));
$fe_job->save();
JobResultProcessor::process($fe_job);
$fe_job->load();
check(!empty(json_decode((string)$fe_job->get('mjb_result'), true)['seeded']), 'a completed fleet_enroll that said ok is seeded');
check(strpos((string)json_encode($fe_job->get('mjb_commands')), 'secret_abcdefgh') === false
	&& strpos((string)json_encode($fe_job->get('mjb_parameters')), 'secret_abcdefgh') === false,
	'the secret key is blanked; the public key may stay',
	(string)json_encode($fe_job->get('mjb_parameters')));
check(strpos((string)json_encode($fe_job->get('mjb_parameters')), 'public_abcdefgh') !== false,
	'the public half is still on the record');

// ---------------------------------------------------------------------------
section('Decommission: soft-delete only when verified');

// A completed job that verified the site is gone soft-deletes the node record.
// Nothing else has to be preserved alongside it: the node's backups carry their
// own keys, sealed to the recovery key, so decommissioning a node has no effect
// on whether its archives can still be opened.
$dn = jrp_node(array('mgn_container_name' => 'decomrp', 'mgn_web_root' => '/var/www/html/decomrp/public_html'));

$dj = jrp_job($dn, 'decommission_node', "REMOVE_ACCOUNT_OK decomrp\nDECOMMISSION_VERIFIED");
JobResultProcessor::process($dj);
$dn->load();
check(!empty($dn->get('mgn_delete_time')),
	'a verified decommission soft-deletes the node record',
	var_export($dn->get('mgn_delete_time'), true));
check(!empty($dn->get('mgn_site_removed_time')),
	'and marks its site removed, which Remove Permanently waits for (node_hide_and_remove)');

// A failed job leaves the node intact — never a half-deleted record over a live site.
$dn2 = jrp_node(array('mgn_container_name' => 'decomrp2', 'mgn_web_root' => '/var/www/html/decomrp2/public_html'));
$dj2 = jrp_job($dn2, 'decommission_node', 'host teardown errored');
$dj2->set('mjb_status', 'failed');
$dj2->save();
JobResultProcessor::process($dj2);
$dn2->load();
check(empty($dn2->get('mgn_delete_time')), 'a failed decommission leaves the node intact');
check(empty($dn2->get('mgn_site_removed_time')), 'and never marks its site removed');
check((string)$dj2->get('mjb_result') !== '', 'and the failed decommission still records a result');

// A completed run whose verify FAILED (traces remained) must not delete the node,
// even though the job itself completed.
$dn3 = jrp_node(array('mgn_container_name' => 'decomrp3', 'mgn_web_root' => '/var/www/html/decomrp3/public_html'));
$dj3 = jrp_job($dn3, 'decommission_node', "REMOVE_ACCOUNT_OK decomrp3\nDECOMMISSION_FAILED_VERIFY\nstill present: volumes");
JobResultProcessor::process($dj3);
$dn3->load();
check(empty($dn3->get('mgn_delete_time')),
	'a completed-but-unverified decommission leaves the node intact');

// The primitive shape: the job's SUBJECT is the HOST that ran the teardown,
// the record to finalize is the VICTIM named in the params, and the verdict
// travels inside the primitive's result envelope. Filed through the REAL
// dispatch path (createFromBuild) rather than hand-written parameters — the
// path once DISCARDED caller params for primitive envelopes, so a verified
// teardown finalized the host's record, and a hand-written fixture could not
// have seen it.
$dhost4 = jrp_node(array());
$dvictim4 = jrp_node(array('mgn_container_name' => 'decomrp4', 'mgn_web_root' => '/var/www/html/decomrp4/public_html'));
$dj4 = ManagementJob::createFromBuild($dhost4->key, 'decommission_node',
	array('primitive' => 'decommission_site', 'params' => array('site' => 'decomrp4')),
	array('victim_node_id' => (int)$dvictim4->key, 'site' => 'decomrp4'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $dj4->key);
$dj4->set('mjb_status', 'completed');
$dj4->set('mjb_output', json_encode(array('api_version' => 1, 'data' => array(
	'output' => "REMOVE_ACCOUNT_OK decomrp4\nDECOMMISSION_VERIFIED decomrp4"))));
$dj4->save();
JobResultProcessor::process($dj4);
$dvictim4->load();
$dhost4->load();
check(!empty($dvictim4->get('mgn_delete_time')),
	'a verified primitive decommission finalizes the VICTIM named in the params, through the real dispatch path',
	var_export($dvictim4->get('mgn_delete_time'), true));
check(empty($dhost4->get('mgn_delete_time')),
	'the HOST that ran the teardown is untouched');

// The same envelope carrying a failed verify leaves the victim intact.
$dvictim5 = jrp_node(array('mgn_container_name' => 'decomrp5', 'mgn_web_root' => '/var/www/html/decomrp5/public_html'));
$dj5 = ManagementJob::createFromBuild($dhost4->key, 'decommission_node',
	array('primitive' => 'decommission_site', 'params' => array('site' => 'decomrp5')),
	array('victim_node_id' => (int)$dvictim5->key, 'site' => 'decomrp5'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $dj5->key);
$dj5->set('mjb_status', 'completed');
$dj5->set('mjb_output', json_encode(array('api_version' => 1, 'data' => array(
	'output' => "REMOVE_ACCOUNT_OK decomrp5\nDECOMMISSION_FAILED_VERIFY decomrp5\nstill present: volumes"))));
$dj5->save();
JobResultProcessor::process($dj5);
$dvictim5->load();
check(empty($dvictim5->get('mgn_delete_time')),
	'an envelope-wrapped failed verify leaves the victim intact');

// A host-subject job that somehow carries NO victim params must never finalize
// the host's record — the legacy subject fallback applies only to a subject
// that looks like a site.
$dhost6 = jrp_node(array());
$dj6 = jrp_job($dhost6, 'decommission_node', "REMOVE_ACCOUNT_OK ghost\nDECOMMISSION_VERIFIED ghost");
JobResultProcessor::process($dj6);
$dhost6->load();
check(empty($dhost6->get('mgn_delete_time')),
	'a victimless verified job never finalizes a siteless (host) subject');

section('moved_site_check: the host\'s answer lands on the old machine of a switch-over');

/** File a moved_site_check through the real path and finish it with $data (or fail it). */
function jrp_moved_check($host, $victim, $data, $status = 'completed', $error = '') {
	$job = ManagementJob::createFromBuild($host->key, 'moved_site_check',
		array('primitive' => 'moved_site_check', 'params' => array('site' => 'movedrp')),
		array('victim_node_id' => (int)$victim->key, 'site' => 'movedrp'), 1);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', $status);
	$job->set('mjb_output', $data === null ? '' : json_encode(array('api_version' => 1, 'data' => $data)));
	if ($error !== '') { $job->set('mjb_error_message', $error); }
	$job->save();
	JobResultProcessor::process($job);
	$victim->load();
	return $job;
}

$mhost = jrp_node(array());
// Removed from the dashboard at the switch-over, as the old machine always is.
$mvictim = jrp_node(array('mgn_container_name' => 'movedrp', 'mgn_install_state' => 'retired'));
$mvictim->soft_delete();
$mj = jrp_moved_check($mhost, $mvictim, array('state' => 'moved',
	'detail' => 'moved.example.com: answered 200 from another server.', 'names' => array('moved.example.com')));
check($mvictim->get('mgn_moved_check_state') === 'moved'
	&& strpos((string)$mvictim->get('mgn_moved_check_detail'), 'answered 200') !== false
	&& (string)$mvictim->get('mgn_moved_check_time') !== '',
	'a completed check records its state, detail and time on the VICTIM, though it is removed from the dashboard',
	json_encode(array($mvictim->get('mgn_moved_check_state'), $mvictim->get('mgn_moved_check_detail'))));
check(empty($mhost->get('mgn_moved_check_state')), 'and never on the host that ran it');
check((json_decode((string)$mj->get('mjb_result'), true)['names'] ?? null) === array('moved.example.com'),
	'the job keeps the names it checked');

check(MovedSiteCheck::held_since($mvictim) === null, 'an agent that does not say since when the host holds it: not known');
jrp_moved_check($mhost, $mvictim, array('state' => 'moved', 'detail' => 'x.', 'names' => array(), 'held_since' => '2026-12-20T10:11:12Z'));
check(MovedSiteCheck::held_since($mvictim) === '2026-12-20 10:11:12' && MovedSiteCheck::removable_from('2026-12-20 10:11:12') === '2027-01-03 10:11:12',
	'since when the host holds it stopped is kept, and it is removable fourteen days later', (string)MovedSiteCheck::held_since($mvictim));
jrp_moved_check($mhost, $mvictim, null, 'failed', 'no answer');
check(MovedSiteCheck::held_since($mvictim) === '2026-12-20 10:11:12', 'a check that could not run does not unsay it');
jrp_moved_check($mhost, $mvictim, array('state' => 'moved', 'detail' => 'x.', 'held_since' => 'yesterday'));
check(MovedSiteCheck::held_since($mvictim) === '', 'what is no time counts as not held');

jrp_moved_check($mhost, $mvictim, array('state' => 'here', 'detail' => 'https://moved.example.com still reaches this site.'));
check($mvictim->get('mgn_moved_check_state') === 'here', 'a later answer replaces the earlier one');

jrp_moved_check($mhost, $mvictim, array('state' => 'nonsense', 'detail' => 'x'));
check($mvictim->get('mgn_moved_check_state') === 'failed',
	'a state the agent does not report is not shown as an answer', (string)$mvictim->get('mgn_moved_check_state'));

jrp_moved_check($mhost, $mvictim, null, 'failed', 'the vhost for movedrp: it names an unusable port');
check($mvictim->get('mgn_moved_check_state') === 'failed'
	&& strpos((string)$mvictim->get('mgn_moved_check_detail'), 'unusable port') !== false,
	'a check that could not run says why, rather than leaving an older answer looking current');

// Its removal, verified, records the container gone: nothing left to check.
$mjd = ManagementJob::createFromBuild($mhost->key, 'decommission_node',
	array('primitive' => 'decommission_moved_site', 'params' => array('site' => 'movedrp')),
	array('victim_node_id' => (int)$mvictim->key, 'site' => 'movedrp'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $mjd->key);
$mjd->set('mjb_status', 'completed');
$mjd->set('mjb_output', json_encode(array('api_version' => 1, 'data' => array(
	'output' => "REMOVE_ACCOUNT_OK movedrp\nDECOMMISSION_VERIFIED movedrp"))));
$mjd->save();
JobResultProcessor::process($mjd);
$mvictim->load();
check($mvictim->get('mgn_moved_check_state') === 'absent' && !MovedSiteCheck::is_stale($mvictim),
	'a verified removal of the old machine records its container gone, and that is never asked again');

section('moved_site_reach: the domain must reach the NEW server, not just any other');

$rnew = jrp_node(array('mgn_name' => harness_fixture_name('Reach New Server'), 'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
	'mgn_joinery_version' => ProvisionPendingSsl::PROBE_MIN_CORE_VERSION));
$rvictim = jrp_node(array('mgn_container_name' => 'reachrp', 'mgn_install_state' => 'retired',
	'mgn_site_url' => 'https://reach.example.com', 'mgn_copy_of_node_id' => $rnew->key,
	'mgn_moved_check_state' => 'moved', 'mgn_moved_check_detail' => 'reach.example.com: answered 200 from another server.',
	'mgn_moved_check_time' => gmdate('Y-m-d H:i:s')));
$rvictim->soft_delete();

/** File a reach job through the real path, finish it, and fetch with $answer (status, body, error). */
function jrp_reach($new, $victim, $answer, $status = 'completed', $error = '') {
	$token = JobCommandBuilder::mint_ssl_probe_token();
	$job = ManagementJob::createFromBuild($new->key, MovedSiteCheck::REACH_JOB_TYPE,
		JobCommandBuilder::build_ssl_probe_place_primitive($new, array('token' => $token)),
		array('victim_node_id' => (int)$victim->key, 'domain' => 'reach.example.com'), 1);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', $status);
	if ($error !== '') { $job->set('mjb_error_message', $error); }
	$job->save();
	$GLOBALS['jrp_reach_url'] = '';
	MovedSiteCheck::$fetcher = function ($url) use ($answer, $token) {
		$GLOBALS['jrp_reach_url'] = $url;
		return array('status' => $answer[0], 'body' => str_replace('{token}', $token, $answer[1]), 'error' => $answer[2] ?? '');
	};
	JobResultProcessor::process($job);
	MovedSiteCheck::$fetcher = null;
	$victim->load();
	return $job;
}
function jrp_reach_clears($new) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ?");
	$q->execute(array((int)$new->key, MovedSiteCheck::REACH_CLEAR_JOB_TYPE));
	$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	foreach ($ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
	return count($ids);
}

$rfirst = jrp_reach($rnew, $rvictim, array(200, "{token}\n"));
check($rvictim->get('mgn_moved_reach_state') === 'reached' && MovedSiteCheck::new_server_refusal($rvictim) === null,
	'the token placed on the new server coming back over the domain is a pass that allows the removal',
	json_encode(array($rvictim->get('mgn_moved_reach_state'), $rvictim->get('mgn_moved_reach_detail'))));
check(preg_match('#^https://reach\.example\.com/sm-ssl-probe\.txt\?moved=[a-f0-9]{16}$#', $GLOBALS['jrp_reach_url']) === 1,
	'fetched over https at the domain, with a fresh query string', $GLOBALS['jrp_reach_url']);
check(jrp_reach_clears($rnew) === 1, 'the new server\'s probe file is emptied after the fetch');
// The agent's result and a page poll fold the same job at once: one fold.
$rtwin = new ManagementJob($rfirst->key, TRUE);
$rtwin->set('mjb_result', null);   // as a second request read it, before the first saved
JobResultProcessor::process($rtwin);
check(jrp_reach_clears($rnew) === 1, 'a job folded twice at once fetches and clears once');
$rlabel = MovedSiteCheck::label_html($rvictim, false, 'UTC');
check(strpos($rlabel, 'text-success') !== false && strpos($rlabel, 'Moved: the domain reaches HarnessTest Reach New Server') !== false,
	'the page says moved, naming the new server, only now', $rlabel);

jrp_reach($rnew, $rvictim, array(200, '<html>This domain is parked</html>'));
check($rvictim->get('mgn_moved_reach_state') === 'elsewhere' && MovedSiteCheck::new_server_refusal($rvictim) !== null,
	'another server answering without the token is NOT the new server, and the removal waits',
	(string)$rvictim->get('mgn_moved_reach_state'));
$rlabel = MovedSiteCheck::label_html($rvictim, false, 'UTC');
check(strpos($rlabel, 'text-success') === false && strpos($rlabel, 'left this container but does not reach HarnessTest Reach New Server') !== false
	&& strpos($rlabel, 'some other server') !== false,
	'the page says the domain left but does not reach the new server, and what it answered', $rlabel);

jrp_reach($rnew, $rvictim, array(502, 'Bad gateway'));
check($rvictim->get('mgn_moved_reach_state') === 'unsure', 'a 5xx could be the new server failing: unsure');
jrp_reach($rnew, $rvictim, array(0, '', 'Could not resolve host'));
check($rvictim->get('mgn_moved_reach_state') === 'unsure'
	&& strpos((string)$rvictim->get('mgn_moved_reach_detail'), 'did not answer') !== false,
	'no answer is unsure, with why');
$before_clears = jrp_reach_clears($rnew);
jrp_reach($rnew, $rvictim, array(200, '{token}'), 'failed', 'Refused by the node: no web root');
check($rvictim->get('mgn_moved_reach_state') === 'failed'
	&& strpos((string)$rvictim->get('mgn_moved_reach_detail'), 'no web root') !== false
	&& jrp_reach_clears($rnew) === $before_clears,
	'a probe that could not be placed is failed, says why, and fetches nothing');

// A check a newer one replaced does not speak for the row: the newer token
// has replaced its own on the new server.
$rold = jrp_reach($rnew, $rvictim, array(200, '{token}'));
$rnewer = ManagementJob::createFromBuild($rnew->key, MovedSiteCheck::REACH_JOB_TYPE,
	JobCommandBuilder::build_ssl_probe_place_primitive($rnew, array('token' => JobCommandBuilder::mint_ssl_probe_token())),
	array('victim_node_id' => (int)$rvictim->key, 'domain' => 'reach.example.com'), 1);
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rnewer->key);
$rvictim->set('mgn_moved_reach_state', 'unsure');
$rvictim->save();
$rold->set('mjb_result', null);
$rold->save();
JobResultProcessor::process($rold);
$rvictim->load();
check($rvictim->get('mgn_moved_reach_state') === 'unsure'
	&& (json_decode((string)$rold->get('mjb_result'), true)['state'] ?? '') === 'superseded',
	'a superseded check records on itself only');

jrp_reach_clears($rnew);   // registers the clear jobs filed since, for cleanup

// A stale pass no longer allows the removal.
$rvictim->set('mgn_moved_reach_state', 'reached');
$rvictim->set('mgn_moved_reach_time', gmdate('Y-m-d H:i:s', time() - MovedSiteCheck::STALE_SECONDS - 5));
$rvictim->save();
check(MovedSiteCheck::new_server_refusal($rvictim) !== null && MovedSiteCheck::is_stale($rvictim),
	'a pass older than ten minutes is asked again and allows nothing');

section('remove_site_certificate: what the host removed, then a fresh certificate list');

$chost = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32))));
/** File a remove_site_certificate job and finish it with the script's object (or raw text). */
function jrp_cert_removal($host, $object, $status = 'completed') {
	$job = ManagementJob::createFromBuild($host->key, 'remove_site_certificate',
		JobCommandBuilder::build_remove_site_certificate_primitive($host, array('name' => 'gone.example.com')),
		array('victim_node_id' => 1), 1);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	$job->set('mjb_status', $status);
	$text = is_array($object) ? json_encode($object) : (string)$object;
	$job->set('mjb_output', json_encode(array('api_version' => 1, 'data' => array('output' => $text . "\n"))));
	$job->save();
	JobResultProcessor::process($job);
	$job->load();
	return $job;
}
function jrp_status_jobs($host) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'check_status'");
	$q->execute(array((int)$host->key));
	$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	foreach ($ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
	return count($ids);
}

$cj = jrp_cert_removal($chost, array('name' => 'gone.example.com', 'letsencrypt' => 'removed', 'placeholder' => 'removed'));
$cr = json_decode((string)$cj->get('mjb_result'), true);
check($cj->get('mjb_status') === 'completed' && ($cr['letsencrypt'] ?? '') === 'removed' && ($cr['placeholder'] ?? '') === 'removed',
	'a removal records each part', json_encode($cr));
check(jrp_status_jobs($chost) === 1, 'and a status check follows on the host, so its certificate list is current');
jrp_cert_removal($chost, array('name' => 'gone.example.com', 'letsencrypt' => 'absent', 'placeholder' => 'removed'));
check(jrp_status_jobs($chost) === 1, 'one status check at a time, not one per removal');

$cj = jrp_cert_removal($chost, array('name' => 'gone.example.com', 'letsencrypt' => 'failed', 'placeholder' => 'removed'));
check($cj->get('mjb_status') === 'failed' && strpos((string)$cj->get('mjb_error_message'), "Let's Encrypt: failed") !== false,
	'a part the host could not remove fails the job, saying which', (string)$cj->get('mjb_error_message'));
$cj = jrp_cert_removal($chost, array('name' => 'gone.example.com', 'letsencrypt' => 'gone!', 'placeholder' => 'absent'));
check((json_decode((string)$cj->get('mjb_result'), true)['letsencrypt'] ?? '') === 'failed',
	'a state the script does not print is never read as removed');
$cj = jrp_cert_removal($chost, 'not json');
check((json_decode((string)$cj->get('mjb_result'), true)['read'] ?? null) === false, 'output that is not the object is recorded unread');

section('A never-measured recovery-key state asks for a report, like a carried one');

// The plane's own node, paired after the API/SSH path retired, had never had
// the state measured: nothing carried, nothing asked, and every fleet backup
// pass skipped it as "awaiting its recovery key" (2026-09-13).
check(JobResultProcessor::wants_recovery_key_report(array('load_1m' => '0.1')),
	'a blob that has never held the state wants it measured');
check(JobResultProcessor::wants_recovery_key_report(array(
		'backup_recovery_state' => 'proven', 'status_carried_keys' => array('backup_recovery_state'))),
	'a state carried forward from an earlier check wants it measured again');
check(!JobResultProcessor::wants_recovery_key_report(array(
		'backup_recovery_state' => 'proven', 'status_carried_keys' => array('load_1m'))),
	'a state this check measured is not asked for again');
check(!JobResultProcessor::wants_recovery_key_report(array('backup_recovery_state' => 'unconfigured')),
	'a measured "unconfigured" is an answer, not a gap');

section('A node still waiting on its recovery key is asked again within minutes');

// A node whose first report read "unconfigured" was not asked again for six
// hours, and every backup of it was refused for those hours after its owner had
// set up and proven the key (site_copy.md B33).
check(JobResultProcessor::recovery_report_window(array('backup_recovery_state' => 'proven'))
		=== JobResultProcessor::RECOVERY_REPORT_PROVEN_SECONDS,
	'a proven key is measured again only after six hours');
foreach (array('unconfigured', 'unproven', 'invalid') as $rk_state) {
	check(JobResultProcessor::recovery_report_window(array('backup_recovery_state' => $rk_state))
			=== JobResultProcessor::RECOVERY_REPORT_PENDING_SECONDS,
		"a node reading '$rk_state' is asked again at the next status check two minutes on");
}
check(JobResultProcessor::recovery_report_window(array('load_1m' => '0.1'))
		=== JobResultProcessor::RECOVERY_REPORT_PENDING_SECONDS,
	'a node never measured is asked at the next status check');
check(JobResultProcessor::RECOVERY_REPORT_PENDING_SECONDS >= 60,
	'the short window still folds a status sweep\'s burst of checks into one report');

section('A node that hosts no site is never asked for its recovery key');

// The Docker host, enrolled in machine posture: an agent, no web root, and an
// agent vocabulary that includes recovery_key_report because the binary ships
// it. Its bundle does not carry the reporting script, so asking produced a
// manifest refusal the trust classifier read as a tampered file (2026-09-15).
function jrp_pending_jobs($node_id, $type) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_status = 'pending' AND mjb_delete_time IS NULL ORDER BY mjb_management_job_id");
	$q->execute(array((int)$node_id, $type));
	$ids = $q->fetchAll(PDO::FETCH_COLUMN);
	foreach ($ids as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
	return $ids;
}
$machine_status = "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'load_1m' => 0.4, 'memory_total_mb' => 3916, 'memory_used_mb' => 1685, 'uptime' => 'up 3 days'))) . "\n[Step 1/1 OK]";
$host_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge,recovery_key_report',
	'mgn_web_root'         => '',
));
JobResultProcessor::process(jrp_job($host_node, 'check_status', $machine_status));
check(jrp_pending_jobs($host_node->key, 'recovery_key_report') === array(),
	'a status check on a node with no web root queues no recovery_key_report');

// The same agent with a site: the state is unmeasured, and the report is asked for.
$site_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge,recovery_key_report',
	'mgn_web_root'         => '/var/www/html/fixture/public_html',
));
JobResultProcessor::process(jrp_job($site_node, 'check_status', $machine_status));
check(count(jrp_pending_jobs($site_node->key, 'recovery_key_report')) === 1,
	'the same status check on a node with a site queues one recovery_key_report');

section('A status check that finds the database down asks for no recovery-key report');

// The report reads the key from the site's database. drs1, its data root
// stopped by hand: the status check measured postgres 'not accepting
// connections', the report it queued failed on a refused connection
// (2026-10-17).
$pg_status = function ($pg) {
	return "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'load_1m' => 0.1, 'postgres_status' => $pg, 'uptime' => 'up 2 hours'))) . "\n[Step 1/1 OK]";
};
$pg_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,host_converge,recovery_key_report',
	'mgn_web_root'         => '/var/www/html/pgdown/public_html',
));
JobResultProcessor::process(jrp_job($pg_node, 'check_status', $pg_status('not accepting connections')));
check(jrp_pending_jobs($pg_node->key, 'recovery_key_report') === array(),
	'a check that finds the database not accepting connections queues no report');
JobResultProcessor::process(jrp_job($pg_node, 'check_status', $pg_status('accepting connections')));
check(count(jrp_pending_jobs($pg_node->key, 'recovery_key_report')) === 1,
	'the first check that finds it answering again asks, the state still unmeasured');
check(!JobResultProcessor::database_answering(array('postgres_status' => 'not responding')),
	'the SSH transport\'s \'not responding\' is down too');
check(JobResultProcessor::database_answering(array('load_1m' => 0.1)),
	'a check that did not measure the database does not hold the report back');

section('A status check fills an empty web root, and leaves a set one alone');

// B20: a node made from a join before agent 1.44.0 has no web root, and so no
// site. The agent's own status report fills it.
$wr_status = function ($web_root) {
	return "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'web_root' => $web_root, 'load_1m' => 0.3, 'uptime' => 'up 2 days'))) . "\n[Step 1/1 OK]";
};
$wr_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
	'mgn_web_root'         => '',
));
JobResultProcessor::process(jrp_job($wr_node, 'check_status', $wr_status('/var/www/html/wrfill/public_html')));
$wr_node = new ManagedNode($wr_node->key, TRUE);
check($wr_node->get('mgn_web_root') === '/var/www/html/wrfill/public_html' && $wr_node->hosts_site(),
	'an empty web root is filled from the report, and the node hosts a site', (string)$wr_node->get('mgn_web_root'));
check(count(jrp_pending_jobs($wr_node->key, 'recovery_key_report')) === 1,
	'and the same check asks it for its recovery key');

JobResultProcessor::process(jrp_job($wr_node, 'check_status', $wr_status('/var/www/html/elsewhere/public_html')));
$wr_node = new ManagedNode($wr_node->key, TRUE);
check($wr_node->get('mgn_web_root') === '/var/www/html/wrfill/public_html',
	'a set web root is never replaced by a different report', (string)$wr_node->get('mgn_web_root'));

$wr_bad = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
	'mgn_web_root'         => '',
));
JobResultProcessor::process(jrp_job($wr_bad, 'check_status', $wr_status('/var/www/html/../../tmp/public_html')));
$wr_bad = new ManagedNode($wr_bad->key, TRUE);
check(trim((string)$wr_bad->get('mgn_web_root')) === '', 'a malformed report is refused and fills nothing');

section('A status check fills an empty site address, and leaves a set one alone');

// B38: a node that joins on its own has no site address; the agent reports its
// domain from the site's config, and the status check fills it.
$sd_status = function ($domain) {
	return "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'site_domain' => $domain, 'load_1m' => 0.3, 'uptime' => 'up 2 days'))) . "\n[Step 1/1 OK]";
};
$sd_tag = bin2hex(random_bytes(3));
$sd_domain = 'sd' . $sd_tag . '.example.com';
$sd_node = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)), 'mgn_site_url' => ''));
JobResultProcessor::process(jrp_job($sd_node, 'check_status', $sd_status($sd_domain)));
$sd_node = new ManagedNode($sd_node->key, TRUE);
check($sd_node->get('mgn_site_url') === 'https://' . $sd_domain,
	'an empty site address is filled as https://<domain>', (string)$sd_node->get('mgn_site_url'));

JobResultProcessor::process(jrp_job($sd_node, 'check_status', $sd_status('other' . $sd_tag . '.example.com')));
$sd_node = new ManagedNode($sd_node->key, TRUE);
check($sd_node->get('mgn_site_url') === 'https://' . $sd_domain,
	'a set site address is never replaced by a different report', (string)$sd_node->get('mgn_site_url'));

// Another live node already holds that address: nothing is filled, so two rows
// never claim one site.
$sd_twin = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1e", 32)), 'mgn_site_url' => ''));
check(ManagedNode::adopt_reported_site_domain($sd_twin, $sd_domain, 'status check') === 'taken'
	&& trim((string)$sd_twin->get('mgn_site_url')) === '',
	'an address another node holds is refused', (string)$sd_twin->get('mgn_site_url'));

// A node we were told to stop managing does not hold it: the same machine,
// added again, gets its site address (walkthrough finding 168).
$sd_let_go = jrp_node(array('mgn_site_url' => 'https://gone' . $sd_tag . '.example.com', 'mgn_enabled' => false));
$sd_back = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1d", 32)), 'mgn_site_url' => ''));
check(ManagedNode::adopt_reported_site_domain($sd_back, 'gone' . $sd_tag . '.example.com', 'status check') === 'filled',
	'an address held only by a let-go node is filled', (string)$sd_back->get('mgn_site_url'));

// So does a row whose agent said goodbye; a disabled row that still has its
// agent, and an enabled row that never had one, keep theirs.
$sd_left = jrp_node(array('mgn_site_url' => 'https://left' . $sd_tag . '.example.com', 'mgn_agent_left_time' => gmdate('Y-m-d H:i:s')));
$sd_paired_off = jrp_node(array('mgn_site_url' => 'https://off' . $sd_tag . '.example.com', 'mgn_enabled' => false,
	'mgn_agent_public_key' => base64_encode(str_repeat("\x1c", 32))));
$sd_keyless = jrp_node(array('mgn_site_url' => 'https://ssh' . $sd_tag . '.example.com'));
check(!$sd_let_go->holds_site_address() && !$sd_left->holds_site_address()
	&& $sd_paired_off->holds_site_address() && $sd_keyless->holds_site_address(),
	'only a keyless row that was let go or left gives its address up');

// ...unless the two are a copy and its source.
$sd_copy = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x1f", 32)), 'mgn_site_url' => '',
	'mgn_install_state' => 'copy', 'mgn_copy_of_node_id' => (int)$sd_node->key));
check(ManagedNode::adopt_reported_site_domain($sd_copy, $sd_domain, 'status check') === 'filled'
	&& $sd_copy->get('mgn_site_url') === 'https://' . $sd_domain,
	'a copy may carry its source\'s address', (string)$sd_copy->get('mgn_site_url'));

// This management node's own address is never taken by another row: is_self()
// reads it, and that row is the plane's own.
$sd_own_host = strtolower((string)parse_url((string)LibraryFunctions::get_absolute_url(), PHP_URL_HOST));
$sd_self = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x20", 32)), 'mgn_site_url' => ''));
check(ManagedNode::adopt_reported_site_domain($sd_self, $sd_own_host, 'status check') === 'taken'
	&& trim((string)$sd_self->get('mgn_site_url')) === '',
	'this management node\'s own domain is refused', $sd_own_host);

foreach (array('192.0.2.7', 'localhost', 'example.com:8080', 'https://example.com', 'exa mple.com', '::1', '-bad.example.com') as $bad) {
	check(ManagedNode::valid_site_domain($bad) === null, 'not a site domain: ' . $bad);
}
check(ManagedNode::valid_site_domain('Copytest.Jeremytunnell.INFO') === 'copytest.jeremytunnell.info',
	'a domain is read lowercase');

$sd_bad = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x21", 32)), 'mgn_site_url' => ''));
JobResultProcessor::process(jrp_job($sd_bad, 'check_status', $sd_status('203.0.113.9')));
$sd_bad = new ManagedNode($sd_bad->key, TRUE);
check(trim((string)$sd_bad->get('mgn_site_url')) === '', 'a reported address that is not a domain fills nothing');

section('verify_backup: the node\'s VERIFY_* lines become the plane\'s copy, in plain words');

$vpass = "fetching files-0000.tar.gz.enc\nVERIFY_RESULT=pass\nVERIFY_LEVEL=2\nVERIFY_RUN=chain-20260912_044520/3\n"
	. "VERIFY_RUN_TIME=2026-09-13 04:45:20\nVERIFY_ARTIFACTS=3\nVERIFY_BYTES=751829197\nVERIFY_FILES=1842\nVERIFY_DURATION=141\n";
$v = JobResultProcessor::parse_verify_backup_result($vpass, 'completed');
check($v['result'] === 'pass' && $v['level'] === 2 && $v['artifacts'] === 3 && $v['bytes'] === 751829197 && $v['files'] === 1842,
	'a pass reads back with its counts', var_export($v, true));
check($v['message'] === 'Opened and read the backup of 2026-09-13 04:45 UTC: 3 archives, 751.8 MB, 1,842 files.',
	'and its message is the plain-words sentence', $v['message']);

// The primitive transport wraps the text in the API envelope, newlines escaped.
$wrapped = "=== [Step 1/1] verify_backup ===\n" . json_encode(array('api_version' => 1, 'data' => array('output' => $vpass)));
$v = JobResultProcessor::parse_verify_backup_result($wrapped, 'completed');
check($v['result'] === 'pass' && $v['files'] === 1842, 'the envelope is unwrapped first', var_export($v, true));

$vfail = "VERIFY_RESULT=fail\nVERIFY_LEVEL=2\nVERIFY_RUN=chain-20260912_044520/3\nVERIFY_RUN_TIME=2026-09-13 04:45:20\n"
	. "VERIFY_ARTIFACTS=1\nVERIFY_BYTES=1000\nVERIFY_FILES=40\nVERIFY_DURATION=9\n"
	. "VERIFY_REASON=files-0001.tar.gz.enc does not match its recorded hash. It is damaged or was replaced; do not restore from it.\n";
$v = JobResultProcessor::parse_verify_backup_result($vfail, 'failed');
check($v['result'] === 'fail' && strpos($v['reason'], 'files-0001') === 0, 'a fail reads back with the node\'s reason');
check(strpos($v['message'], 'failed: files-0001.tar.gz.enc does not match') !== false, 'and the message carries it', $v['message']);

$vskip = "VERIFY_RESULT=skipped\nVERIFY_LEVEL=3\nVERIFY_RUN=chain-20260912_044520/3\nVERIFY_RUN_TIME=2026-09-13 04:45:20\n"
	. "VERIFY_ARTIFACTS=0\nVERIFY_BYTES=0\nVERIFY_FILES=0\nVERIFY_DURATION=0\nVERIFY_REASON=disk\n"
	. "VERIFY_NEEDS_BYTES=2600000000\nVERIFY_FREE_BYTES=900000000\n";
$v = JobResultProcessor::parse_verify_backup_result($vskip, 'completed');
check($v['result'] === 'skipped' && $v['needs_bytes'] === 2600000000 && $v['free_bytes'] === 900000000, 'a disk skip reads back with both numbers');
check($v['message'] === 'Could not verify the backup of 2026-09-13 04:45 UTC: needs 2.6 GB free, has 900 MB.',
	'and says them for a person', $v['message']);

// A rehearsal that proved the run's offloaded files: the three object lines
// read back as counts and reach the words.
$vobjects = "VERIFY_RESULT=pass\nVERIFY_LEVEL=3\nVERIFY_RUN=chain-20260912_044520/3\nVERIFY_RUN_TIME=2026-09-13 04:45:20\n"
	. "VERIFY_ARTIFACTS=4\nVERIFY_BYTES=751829197\nVERIFY_FILES=1842\nVERIFY_OBJECTS=1204\nVERIFY_OBJECT_BYTES=3435973836\n"
	. "VERIFY_OBJECTS_SAMPLED=20\nVERIFY_TABLES=214\nVERIFY_ROWS=usr_users:12\nVERIFY_DURATION=600\n";
$v = JobResultProcessor::parse_verify_backup_result($vobjects, 'completed');
check($v['objects'] === 1204 && $v['object_bytes'] === 3435973836 && $v['objects_sampled'] === 20, 'the offloaded-files counters read back as integers', var_export($v, true));
check(strpos($v['message'], '1,204 offloaded files (3.4 GB), 20 of them opened') !== false, 'and the message says how many were proven and opened', $v['message']);
$v = JobResultProcessor::parse_verify_backup_result("VERIFY_RESULT=fail\nVERIFY_LEVEL=2\nVERIFY_RUN=chain-20260912_044520/3\nVERIFY_RUN_TIME=2026-09-13 04:45:20\n"
	. "VERIFY_ARTIFACTS=4\nVERIFY_BYTES=100\nVERIFY_FILES=10\nVERIFY_OBJECTS=0\nVERIFY_OBJECT_BYTES=0\nVERIFY_DURATION=2\n"
	. "VERIFY_REASON=gone: objects/epoch-20260901_000000/beach.jpg.enc is no longer in backup storage (HTTP 404 from storage)\n", 'failed');
check($v['result'] === 'fail' && strpos($v['message'], 'failed: gone: objects/epoch-20260901_000000/beach.jpg.enc') !== false,
	'an object gone from backup storage fails the verify by name', $v['message']);

$v = JobResultProcessor::parse_verify_backup_result("=== [Step 1/1] ===\nsome agent noise\n", 'failed', 'Refused by the node: tree manifest signature does not verify');
check($v['result'] === 'fail' && strpos($v['reason'], 'Refused by the node') === 0,
	'a job that died before printing a result is a failed verify with the job\'s own error', var_export($v, true));
$v = JobResultProcessor::parse_verify_backup_result('', 'completed');
check($v['result'] === 'fail', 'and a completed job with no result line is never read as a pass');

// Whether the backup was judged at all: retention lets a later failure undo a
// pass, and a job that never opened the backup is no failure of it.
$judged = function ($output, $status, $error = '') { return JobResultProcessor::parse_verify_backup_result($output, $status, $error)['verdict']; };
check($judged($vpass, 'completed') === true && $judged($wrapped, 'completed') === true && $judged($vfail, 'failed') === true && $judged($vskip, 'completed') === true,
	'a result the script printed at the level it read is a verdict');
check($judged('', 'failed', 'timed out after 7200 seconds') === false && $judged("=== [Step 1/1] ===\nsome agent noise\n", 'failed', 'Refused by the node') === false
	&& $judged('', 'completed') === false, 'a job that timed out, was refused or printed no result is none');
check($judged("VERIFY_RESULT=fail\nVERIFY_REASON=this machine takes no backups of its own\n", 'failed') === false,
	'nor is the script\'s own refusal, which read nothing and names no level');

// The fold onto the node: pass and fail stamp the four columns; a skip stamps
// only the message and leaves the last real result standing.
$jrp_vnode = new ManagedNode(NULL);
$jrp_vnode->set('mgn_name', harness_fixture_name('verify node'));
$jrp_vnode->set('mgn_slug', 'harnesstest-verify-' . bin2hex(random_bytes(3)));
$jrp_vnode->set('mgn_host', '192.0.2.44');
$jrp_vnode->save();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $jrp_vnode->key);

$mk_vjob = function ($output, $status) use ($jrp_vnode) {
	$job = new ManagementJob(NULL);
	$job->set('mjb_mgn_managed_node_id', $jrp_vnode->key);
	$job->set('mjb_job_type', 'verify_backup');
	$job->set('mjb_status', $status);
	$job->set('mjb_commands', array());
	$job->set('mjb_output', $output);
	$job->set('mjb_completed_time', '2026-09-13 05:00:00');
	$job->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
};
JobResultProcessor::process($mk_vjob($vpass, 'completed'));
$jrp_vnode->load();
check((string)$jrp_vnode->get('mgn_backup_verify_outcome') === 'pass' && (int)$jrp_vnode->get('mgn_backup_verify_level') === 2
	&& strpos((string)$jrp_vnode->get('mgn_backup_verify_time'), '2026-09-13 05:00:00') === 0,
	'a pass stamps outcome, level and the job\'s completion time on the node');
check(strpos((string)$jrp_vnode->get('mgn_backup_verify_message'), 'Opened and read') === 0, 'and the sentence');

JobResultProcessor::process($mk_vjob($vskip, 'completed'));
$jrp_vnode->load();
check((string)$jrp_vnode->get('mgn_backup_verify_outcome') === 'pass'
	&& strpos((string)$jrp_vnode->get('mgn_backup_verify_time'), '2026-09-13 05:00:00') === 0,
	'a skip leaves the last real result and its time standing');
check(strpos((string)$jrp_vnode->get('mgn_backup_verify_message'), 'Could not verify') === 0, 'and records why it could not verify');

$vfail_job = $mk_vjob($vfail, 'failed');
JobResultProcessor::process($vfail_job);
$jrp_vnode->load();
check((string)$jrp_vnode->get('mgn_backup_verify_outcome') === 'fail', 'a fail stamps fail');
$vfail_job->load();
$vres = json_decode((string)$vfail_job->get('mjb_result'), true);
check(is_array($vres) && $vres['verify_status'] === 'fail' && strpos($vres['message'], 'failed:') !== false,
	'and the job records the result and the sentence', (string)$vfail_job->get('mjb_result'));
check(($vres['verdict'] ?? null) === true, 'and that it is a verdict on the backup');
// A standalone backup is named by its archive: no chain, no run number.
$sname = 'jy-20260913_044520.tar.gz.enc';
$sjob = $mk_vjob(str_replace('chain-20260912_044520/3', $sname, $vpass), 'completed');
JobResultProcessor::process($sjob);
$sjob->load();
$jrp_vnode->load();
$vres = json_decode((string)$sjob->get('mjb_result'), true);
check(($vres['run'] ?? '') === $sname && ($vres['verify_status'] ?? '') === 'pass' && ($vres['verdict'] ?? null) === true && ($vres['level'] ?? 0) === 2,
	'a result that names an archive is recorded under that name', (string)$sjob->get('mjb_result'));
check((string)$jrp_vnode->get('mgn_backup_verify_outcome') === 'pass'
	&& strpos((string)$jrp_vnode->get('mgn_backup_verify_message'), 'Opened and read the backup of 2026-09-13 04:45 UTC') === 0,
	'and says the same sentence on the card', (string)$jrp_vnode->get('mgn_backup_verify_message'));
$vlate_job = $mk_vjob('', 'failed');
JobResultProcessor::process($vlate_job);
$vlate_job->load();
$vres = json_decode((string)$vlate_job->get('mjb_result'), true);
check(($vres['verify_status'] ?? '') === 'fail' && ($vres['verdict'] ?? null) === false, 'a job that ended without an answer is recorded as failed, without a verdict',
	(string)$vlate_job->get('mjb_result'));

section('A verify the node ran itself is adopted from its status report, never rolled back');

$adopt_node = new ManagedNode(NULL);
$adopt_node->set('mgn_backup_verify_time', '2026-09-10 10:00:00');
$adopt_node->set('mgn_backup_verify_outcome', 'pass');
$adopt_node->set('mgn_backup_verify_level', 2);
check(!JobResultProcessor::adopt_reported_verify($adopt_node, array(
	'last_verify_time' => '2026-09-08 10:00:00', 'last_verify_outcome' => 'pass', 'last_verify_level' => 2)),
	'an older reported verify does not replace a newer stamp');
check(!JobResultProcessor::adopt_reported_verify($adopt_node, array('last_run' => '2026-09-12 04:00:00')),
	'a report with no verify in it changes nothing');
check(JobResultProcessor::adopt_reported_verify($adopt_node, array(
	'last_verify_time' => '2026-09-12 10:00:00', 'last_verify_outcome' => 'fail', 'last_verify_level' => 3,
	'last_verify_message' => 'Verification of the backup of 2026-09-12 04:00 UTC failed: x')),
	'a newer one is adopted');
check((string)$adopt_node->get('mgn_backup_verify_outcome') === 'fail' && (int)$adopt_node->get('mgn_backup_verify_level') === 3
	&& (string)$adopt_node->get('mgn_backup_verify_time') === '2026-09-12 10:00:00',
	'with its time, level, outcome and words');
check(!JobResultProcessor::adopt_reported_verify($adopt_node, array(
	'last_verify_time' => '2026-09-13 10:00:00', 'last_verify_outcome' => 'skipped')),
	'a skip is never adopted — nothing was proven either way');

section('The last backup a node reports is taken only when newer than the one held');

$adopt_bak = new ManagedNode(NULL);
check(JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-10 03:00:00.512', 'last_outcome' => 'success'))
	&& (string)$adopt_bak->get('mgn_last_backup_time') === '2026-09-10 03:00:00' && $adopt_bak->get('mgn_last_backup_outcome') === 'success',
	'with none held, the reported run is taken');
check(!JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-10 03:00:00', 'last_outcome' => 'error')),
	'the run already held is no news, whatever it is reported as');
check(!JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-10 03:00:01.004', 'last_outcome' => 'error'))
	&& !JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-10 03:00:20', 'last_outcome' => 'error'))
	&& (string)$adopt_bak->get('mgn_last_backup_time') === '2026-09-10 03:00:00',
	'nor is it when the node wrote it down a second, or a slow twenty, after it said it started');
check(JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-10 03:30:00', 'last_outcome' => 'error'))
	&& (string)$adopt_bak->get('mgn_last_backup_time') === '2026-09-10 03:30:00',
	'the next run, half an hour later at the soonest, is');
check(!JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-11 03:00:00', 'last_outcome' => 'running')),
	'a run in flight is not an outcome');
check(!JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_outcome' => 'success'))
	&& !JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => 'yesterdayish?', 'last_outcome' => 'success')),
	'no time, or one that is no time, changes nothing');
check(JobResultProcessor::adopt_reported_backup($adopt_bak, array('last_run' => '2026-09-11 03:00:00', 'last_outcome' => 'error'))
	&& $adopt_bak->get('mgn_last_backup_outcome') === 'failed', 'a newer failure is taken as failed');

// The whole path: yesterday's page view asked the site over its API; tonight's
// run failed; the agent's hourly check, which measures no backups, folds
// yesterday's answer back in.
$carried_node = jrp_node();
$api_status = array('joinery_version' => '2.14.3', 'disk_usage_percent' => 30, 'backups' => array('manager' => array(
	'profile' => 'manager', 'last_run' => '2026-09-10 03:00:00', 'last_outcome' => 'success')));
$carried_node->set('mgn_last_status_data', json_encode(JobResultProcessor::fold_status_data(null, $api_status, 'api', gmdate('Y-m-d H:i:s', time() - 86400))));
$carried_node->save();
$hourly = "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'joinery_version' => '2.14.3', 'disk_usage_percent' => 31)));
$after_check = function (array $verdict_lines) use ($carried_node, $hourly) {
	JobResultProcessor::process(jrp_job($carried_node, 'backup_run', implode("\n", $verdict_lines) . "\n"));
	JobResultProcessor::process(jrp_job($carried_node, 'check_status', $hourly));
	$carried_node->load();
	$held = json_decode(json_encode($carried_node->get('mgn_last_status_data')), true);
	if (is_string($held)) { $held = json_decode($held, true); }
	return array($carried_node->get('mgn_last_backup_outcome'), substr((string)$carried_node->get('mgn_last_backup_time'), 0, 19),
		$held['backups']['manager']['last_run'] ?? null);
};
$got = $after_check(array('BACKUP_RESULT=error', 'BACKUP_TIME=2026-09-11 03:00:00'));
check($got === array('failed', '2026-09-11 03:00:00', '2026-09-10 03:00:00'),
	'tonight\'s failure stands after an hourly check that still carries yesterday\'s success', json_encode($got));
$got = $after_check(array('BACKUP_RESULT=success', 'BACKUP_TIME=2026-09-12 03:00:00'));
check(array_slice($got, 0, 2) === array('success', '2026-09-12 03:00:00'),
	'a newer good run keeps its own time', json_encode($got));
$got = $after_check(array('BACKUP_RESULT=success', 'BACKUP_TIME=2026-09-13 03:00:00', 'BACKUP_WARNING=this full backup is 32 B of files'));
check(array_slice($got, 0, 2) === array('warning', '2026-09-13 03:00:00'), 'and a run with a warning keeps its warning', json_encode($got));
JobResultProcessor::process(jrp_job($carried_node, 'check_status', "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0',
	'data' => array('joinery_version' => '2.14.3', 'disk_usage_percent' => 31, 'backups' => array('manager' => array(
		'profile' => 'manager', 'last_run' => '2026-09-13 03:00:00.731204', 'last_outcome' => 'success')))))));
$carried_node->load();
check($carried_node->get('mgn_last_backup_outcome') === 'warning', 'even when the site reports that same run as a plain success',
	(string)$carried_node->get('mgn_last_backup_outcome'));
// A node on an earlier release takes the line's time first and writes the run
// down once its plan and its locks are done, in the next second here.
JobResultProcessor::process(jrp_job($carried_node, 'check_status', "=== [Step 1/1] check_status ===\n" . json_encode(array('api_version' => '1.0',
	'data' => array('joinery_version' => '2.14.3', 'disk_usage_percent' => 31, 'backups' => array('manager' => array(
		'profile' => 'manager', 'last_run' => '2026-09-13 03:00:01.004211', 'last_outcome' => 'success')))))));
$carried_node->load();
check($carried_node->get('mgn_last_backup_outcome') === 'warning' && substr((string)$carried_node->get('mgn_last_backup_time'), 0, 19) === '2026-09-13 03:00:00',
	'and when it reports it as begun the second after', (string)$carried_node->get('mgn_last_backup_outcome') . ' ' . (string)$carried_node->get('mgn_last_backup_time'));

section('A clean-up on the node that has not finished for days is on the node\'s Backups line, and the run is a good one');

$undone_node = jrp_node(array('mgn_web_root' => '/var/www/html/undonesite/public_html',
	'mgn_backup_recovery_fpr' => str_repeat('d4', 32), 'mgn_last_status_data' => json_encode(array('backup_recovery_state' => 'proven'))));
$undone_line = 'BACKUP_CLEANUP_PROBLEM=files on this server, since 2026-09-10 03:20 UTC (could not delete /x/run.tar.gz.enc)';
$undone_run = function (array $lines) use ($undone_node) {
	$job = jrp_job($undone_node, 'backup_run', json_encode(array('api_version' => '1.0', 'data' => array('output' => implode("\n",
		array_merge(array('BACKUP_RESULT=success', 'BACKUP_TIME=' . gmdate('Y-m-d H:i:s', time() - 3600)), $lines)) . "\n"))));
	JobResultProcessor::process($job);
	$job->load();
	$undone_node->load();
	return json_decode((string)$job->get('mjb_result'), true);
};
FleetBackupPolicy::assume_task_state('on');
$undone_policy = array_merge(FleetBackupPolicy::for_node($undone_node), array('enabled' => true, 'frequency' => 'daily'));
$got = $undone_run(array($undone_line));
$h = NodeMonitorHealth::fleet_backup_health($undone_node, $undone_policy);
check(($got['backup_status'] ?? '') === 'success' && empty($got['warning']) && $undone_node->get('mgn_last_backup_outcome') === 'success',
	'the run is a success, not a suspiciously small one', json_encode($got));
check($h['is_problem'] && $h['kind'] === 'uncleaned' && strpos($h['label'], 'Backed up, but ') === 0
	&& strpos($h['detail'], substr($undone_line, 23)) !== false, 'the node\'s Backups line says what does not finish, since when and why', json_encode($h));
IncidentBackupVerdict::forget();
$opened = array();
foreach (array('failed', 'stopped', 'unverified') as $k) { $opened[] = IncidentBackupVerdict::incident($undone_node, $k, 'warning'); }
check((IncidentBackupVerdict::for_node($undone_node)['kind'] ?? '') === 'uncleaned' && $opened === array(null, null, null),
	'the incidents read the same verdict, and it is none of theirs', json_encode($opened));
$undone_run(array());
$h = NodeMonitorHealth::fleet_backup_health($undone_node, $undone_policy);
check(!$h['is_problem'] && $h['kind'] === 'ok', 'a run that says nothing of it, from a node where it finished or an older one, leaves the node healthy', json_encode($h));
FleetBackupPolicy::assume_task_state(null);

section('A backup that found its machine busy is told from one that was skipped');

$busy_node = jrp_node();
$busy_run = function (array $lines) use ($busy_node) {
	$job = jrp_job($busy_node, 'backup_run', json_encode(array('api_version' => '1.0', 'data' => array('output' => implode("\n", $lines) . "\n"))));
	JobResultProcessor::process($job);
	$job->load();
	return $job;
};
$b1 = $busy_run(array('[2026-09-14 03:10:00 UTC] manager skipped: busy', 'BACKUP_RESULT=skipped', 'BACKUP_TIME=2026-09-14 03:10:00', 'BACKUP_BUSY=1'));
$b2 = $busy_run(array('[2026-09-14 03:10:00 UTC] manager skipped: no key', 'BACKUP_RESULT=skipped', 'BACKUP_TIME=2026-09-14 03:10:00'));
$b3 = $busy_run(array('BACKUP_RESULT=success', 'BACKUP_TIME=2026-09-14 03:10:00', 'BACKUP_BUSY=1'));
check(FleetBackupPolicy::was_busy($b1) && !FleetBackupPolicy::was_busy($b2) && !FleetBackupPolicy::was_busy($b3) && !FleetBackupPolicy::was_busy(null),
	'only a skip that says the machine was busy is one', (string)$b1->get('mjb_result') . ' ' . (string)$b2->get('mjb_result'));
$b4 = $busy_run(array('BACKUP_RESULT=skipped', 'BACKUP_BUSY=1'));
$b5 = $busy_run(array('BACKUP_RESULT=skipped', 'BACKUP_BUSY=1'));
check((int)FleetBackupPolicy::attempt_before($b5)->key === (int)$b3->key && FleetBackupPolicy::attempt_before($b1) === null,
	'the attempt before a run steps over the ones that never started');

// A failure, then a day and more of tries that never started.
$tried_node = jrp_node();
$fail_job = jrp_job($tried_node, 'backup_run', "BACKUP_RESULT=error\nBACKUP_TIME=2026-09-13 03:10:00\n");
$fail_job->set('mjb_result', json_encode(array('backup_status' => 'error', 'message' => 'the bucket refused the upload')));
$fail_job->save();
for ($i = 0; $i <= NodeMonitorHealth::RUNS_READ; $i++) {
	$skip_job = jrp_job($tried_node, 'backup_run', '');
	$skip_job->set('mjb_result', json_encode(array('backup_status' => 'skipped', 'busy' => true)));
	$skip_job->save();
}
$sum = NodeMonitorHealth::backup_run_summary(NodeMonitorHealth::backup_runs_from_here((int)$tried_node->key));
check($sum['failures'] === 1 && $sum['job_id'] === (int)$fail_job->key && $sum['reason'] === 'the bucket refused the upload',
	'a failure is still found, with its reason, behind more busy tries than the runs read', json_encode($sum));
$listed = NodeMonitorHealth::backup_runs_from_here((int)$tried_node->key, 7, true);
check(count($listed) === 7 && array_unique(array_column($listed, 'outcome')) === array('skipped'),
	'while the list of recent runs shows the tries themselves', json_encode(array_column($listed, 'outcome')));

// ---------------------------------------------------------------------------
section('page_probe: a probe that could not run fails the job with the node\'s reason');

$jrp_probe_node = jrp_node();
// The shape jeremytunnell returned on 2026-09-28 for a member probe.
$probe_env = function (array $over) {
	return json_encode(['api_version' => '1.0', 'data' => ['output' => json_encode(array_merge([
		'page' => '/profile', 'viewer' => 'member', 'status' => 0, 'bytes' => 0, 'render_ms' => null,
		'statements' => null, 'peak_memory' => null, 'warnings' => [], 'failed_assets' => [],
		'landmarks' => ['header' => false, 'main' => false, 'footer' => false, 'forms' => 0],
		'structure_hash' => '', 'reported' => false, 'cleanup' => 'done', 'swept' => 0,
		'failed_assets_unnamed' => 0, 'truncated' => false,
	], $over)) . "\n"]]);
};
$pj = jrp_job($jrp_probe_node, 'page_probe', $probe_env(['error' => 'the probe could not run: DisplayableUserException']));
JobResultProcessor::process($pj);
$pr = json_decode((string)$pj->get('mjb_result'), true);
check(($pr['error'] ?? null) === 'the probe could not run: DisplayableUserException',
	'the node\'s error is kept on the result', json_encode($pr));
check($pj->get('mjb_status') === 'failed'
	&& $pj->get('mjb_error_message') === 'the probe could not run: DisplayableUserException',
	'and the job is failed with it, not recorded as a completed render', $pj->get('mjb_status') . ' / ' . $pj->get('mjb_error_message'));

$pj2 = jrp_job($jrp_probe_node, 'page_probe', $probe_env(['error' => 'the probe could not run: X<script>', 'cleanup' => 'the user is still there']));
JobResultProcessor::process($pj2);
check($pj2->get('mjb_error_message') === 'the probe could not run: Xscript; the probe could not clean up after itself: the user is still there',
	'an error is reduced to plain characters, and a failed cleanup is named beside it', (string)$pj2->get('mjb_error_message'));

$pj3 = jrp_job($jrp_probe_node, 'page_probe', $probe_env(['status' => 200, 'bytes' => 900, 'render_ms' => 40, 'reported' => true]));
JobResultProcessor::process($pj3);
$pr3 = json_decode((string)$pj3->get('mjb_result'), true);
check($pj3->get('mjb_status') === 'completed' && ($pr3['error'] ?? null) === '' && $pr3['render_ms'] === 40,
	'a probe that ran stays completed with no error', json_encode($pr3));

// ---------------------------------------------------------------------------
section('site_log / log_table_tail: the envelope becomes a bounded result the job page renders');

$jrp_log_node = jrp_node();
$site_env = json_encode(['api_version' => '1.0', 'data' => [
	'file' => 'error', 'previous' => false, 'present' => true, 'size_bytes' => 93703,
	'modified_time' => '2026-09-18T11:54:05Z', 'lines_returned' => 2, 'truncated' => false,
	'text' => "[client <ip>:0] one\n[client <ip>:0] two\n",
]]);
$sj = jrp_job($jrp_log_node, 'site_log', "=== [Step 1/1] site_log ===\n" . $site_env . "\n[Step 1/1 OK]");
JobResultProcessor::process($sj);
$sr = json_decode((string)$sj->get('mjb_result'), true);
check(is_array($sr) && $sr['read'] === true && $sr['file'] === 'error' && $sr['lines_returned'] === 2,
	'a site_log envelope is recorded as the result with its file and line count', json_encode($sr));
check(is_array($sr) && strpos($sr['text'], '[client <ip>:0] two') !== false,
	'and the node-redacted text is carried as it arrived');
check(in_array('site_log', JobResultProcessor::processable_types(), true)
	&& in_array('log_table_tail', JobResultProcessor::processable_types(), true),
	'both log words are types the processor reconciles');

check($sr['journal'] === false, 'an ordinary file read is not a journal answer');
$jj = jrp_job($jrp_log_node, 'site_log', json_encode(['api_version' => '1.0', 'data' => [
	'file' => 'host_converger', 'present' => false, 'journal' => true, 'text' => '',
]]));
JobResultProcessor::process($jj);
$jr = json_decode((string)$jj->get('mjb_result'), true);
check($jr['journal'] === true && $jr['present'] === false && $jr['file'] === 'host_converger',
	'a data-root host\'s host_converger answer keeps journal: true for the job page', json_encode($jr));

$big = json_encode(['api_version' => '1.0', 'data' => [
	'file' => 'error', 'present' => true, 'lines_returned' => 999999, 'text' => str_repeat('x', JobResultProcessor::LOG_EXCERPT_MAX_BYTES + 100),
]]);
$bj = jrp_job($jrp_log_node, 'site_log', $big);
JobResultProcessor::process($bj);
$br = json_decode((string)$bj->get('mjb_result'), true);
check(strlen($br['text']) === JobResultProcessor::LOG_EXCERPT_MAX_BYTES && $br['truncated'] === true
	&& $br['lines_returned'] === JobCommandBuilder::LOG_MAX_COUNT,
	'text past the node cap is cut on intake and marked truncated; the line count is bounded too');

$nj = jrp_job($jrp_log_node, 'site_log', "nothing like an envelope");
JobResultProcessor::process($nj);
check((string)$nj->get('mjb_result') === json_encode(['read' => false]),
	'output that is not a log envelope records read=false, never nothing', var_export($nj->get('mjb_result'), true));

// site_log_count: counts, bounded samples, and the coverage flag exactly as sent.
$cnt_env = json_encode(['api_version' => '1.0', 'data' => [
	'file' => 'error', 'since' => '2026-10-22T23:07:00Z', 'present' => true, 'covers_since' => true,
	'covered_from' => '2026-10-22T00:00:01Z', 'not_covered' => '',
	'files_read' => ['error.log', 'error.log.1', 'cron_scheduled_tasks.log', 'cron_scheduled_tasks.log.2.gz', '../x', 'other.log'],
	'logs' => [
		'error' => ['present' => true, 'covers_since' => true, 'covered_from' => '2026-10-22T00:00:01Z', 'not_covered' => ''],
		'cron_scheduled_tasks' => ['present' => true, 'covers_since' => true, 'covered_from' => '2026-10-21T00:00:01Z', 'not_covered' => ''],
		'invented_log' => ['present' => true],
	],
	'bytes_read' => 400000, 'lines_in_window' => 1200,
	'markers' => [
		'entry_script_missing' => ['count' => 2, 'first' => '2026-10-22T23:10:00Z', 'last' => '2026-10-22T23:10:01Z',
			'samples' => ['one', 'two', 'three', 'four']],
		'invented_marker' => ['count' => 9],
	],
]]);
$cj = jrp_job($jrp_log_node, 'site_log_count', "=== [Step 1/1] site_log_count ===\n" . $cnt_env . "\n[Step 1/1 OK]");
JobResultProcessor::process($cj);
$cr = json_decode((string)$cj->get('mjb_result'), true);
check(is_array($cr) && $cr['read'] === true && $cr['covers_since'] === true && $cr['markers']['entry_script_missing']['count'] === 2,
	'a site_log_count envelope is recorded with its counts and whether it covered the window', json_encode($cr));
check(count($cr['markers']['entry_script_missing']['samples']) === 3 && !isset($cr['markers']['invented_marker'])
	&& array_keys($cr['markers']) === array_keys(JobCommandBuilder::SITE_LOG_COUNT_MARKERS),
	'samples are capped at three and a marker the plane does not know is dropped');
check($cr['files_read'] === ['error.log', 'error.log.1', 'cron_scheduled_tasks.log', 'cron_scheduled_tasks.log.2.gz'],
	'only the error log, the scheduled-task log and their rotations are kept as file names', json_encode($cr['files_read']));
check(array_keys($cr['logs']) === ['error', 'cron_scheduled_tasks'] && $cr['logs']['cron_scheduled_tasks']['covers_since'] === true,
	'each known log\'s own coverage is kept; a log the plane does not know is dropped', json_encode($cr['logs']));
$uj = jrp_job($jrp_log_node, 'site_log_count', json_encode(['api_version' => '1.0', 'data' => [
	'covers_since' => 'yes', 'markers' => [], 'not_covered' => 'stopped after 8 files']]));
JobResultProcessor::process($uj);
$ur = json_decode((string)$uj->get('mjb_result'), true);
check($ur['covers_since'] === false && $ur['not_covered'] === 'stopped after 8 files',
	'covers_since is true only when the node said exactly true, and its reason is kept');

$rows = [];
for ($i = 0; $i < JobCommandBuilder::LOG_MAX_COUNT + 5; $i++) {
	$rows[] = ['log_login_id' => $i, 'log_login_type' => 2, 'note' => str_repeat('y', JobResultProcessor::LOG_TABLE_MAX_CELL + 10), 'nested' => ['a' => 1]];
}
$tab_env = json_encode(['api_version' => '1.0', 'data' => [
	'table' => 'logins', 'columns' => ['log_login_id', 'log_login_type', 'note', 'nested', 'no such; column'],
	'rows' => $rows, 'truncated' => false,
]]);
$tj = jrp_job($jrp_log_node, 'log_table_tail', $tab_env);
JobResultProcessor::process($tj);
$tr = json_decode((string)$tj->get('mjb_result'), true);
check(is_array($tr) && $tr['read'] === true && $tr['table'] === 'logins'
	&& count($tr['rows']) === JobCommandBuilder::LOG_MAX_COUNT && $tr['truncated'] === true,
	'rows past the cap are dropped on intake and the result says so', json_encode(array_slice((array)$tr, 0, 3)));
check(is_array($tr) && $tr['rows'][0]['log_login_id'] === 0 && $tr['rows'][0]['log_login_type'] === 2,
	'numeric cells stay numbers');
check(is_array($tr) && strlen($tr['rows'][0]['note']) === JobResultProcessor::LOG_TABLE_MAX_CELL,
	'a cell longer than the cell cap is cut');
check(is_array($tr) && $tr['rows'][0]['nested'] === '{"a":1}',
	'a non-scalar cell is stored as its JSON text, never as structure');
check(is_array($tr) && in_array('nosuchcolumn', $tr['columns'], true) && !in_array('no such; column', $tr['columns'], true),
	'a column name is reduced to identifier characters');

// An event read (agent 1.113.0): its event and hours are kept, and it may
// carry up to LOG_EVENT_MAX_COUNT rows; an event this plane never asks for is
// dropped, and the ordinary cap applies.
$ev_rows = [];
for ($i = 0; $i < JobCommandBuilder::LOG_EVENT_MAX_COUNT + 5; $i++) {
	$ev_rows[] = ['evl_event_log_id' => $i, 'evl_event' => 'vault_window_closed', 'evl_note' => 'scope=user reason=explicit_lock'];
}
$ev_env = function ($event, $hours) use ($ev_rows) {
	return json_encode(['api_version' => '1.0', 'data' => [
		'table' => 'events', 'event' => $event, 'hours' => $hours, 'columns' => ['evl_event_log_id', 'evl_event', 'evl_note'],
		'rows' => $ev_rows, 'truncated' => false,
	]]);
};
$ej = jrp_job($jrp_log_node, 'log_table_tail', $ev_env('vault_windows', 24));
JobResultProcessor::process($ej);
$er = json_decode((string)$ej->get('mjb_result'), true);
check(is_array($er) && $er['event'] === 'vault_windows' && $er['hours'] === 24
	&& count($er['rows']) === JobCommandBuilder::LOG_EVENT_MAX_COUNT && $er['truncated'] === true,
	'an event read keeps its event and hours and up to the event ceiling of rows', json_encode(array_diff_key((array)$er, ['rows' => 1])));
$ej = jrp_job($jrp_log_node, 'log_table_tail', $ev_env('everything', 9999));
JobResultProcessor::process($ej);
$er = json_decode((string)$ej->get('mjb_result'), true);
check(is_array($er) && $er['event'] === null && $er['hours'] === JobCommandBuilder::LOG_MAX_HOURS
	&& count($er['rows']) === JobCommandBuilder::LOG_MAX_COUNT,
	'an event the plane never asks for is dropped and the ordinary cap applies; hours is bounded', json_encode(array_diff_key((array)$er, ['rows' => 1])));

$tn = jrp_job($jrp_log_node, 'log_table_tail', json_encode(['api_version' => '1.0', 'data' => ['table' => 'logins']]));
JobResultProcessor::process($tn);
check((string)$tn->get('mjb_result') === json_encode(['read' => false]),
	'a table envelope without rows records read=false');

// ---------------------------------------------------------------------------
section('restore_objects: the node\'s answer is recorded and the next page of the loop is issued');

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/FleetObjectRestore.php'));
require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));

// The pure parse: a survey, a page, a job that died before printing.
$survey_out = "RESTORE_OBJECTS_RESULT=ok\nRESTORE_OBJECTS_MODE=missing\nRESTORE_OBJECTS_RUN=chain-20260901_040000/1\n"
	. "RESTORE_OBJECTS_INDEXED=3\nRESTORE_OBJECTS_NOT_ON_SHELF=1\nRESTORE_OBJECTS_WANTED=2\n"
	. "RESTORE_OBJECTS_EPOCHS=epoch-20260801_000000:1,epoch-20260901_000000:1\nRESTORE_OBJECTS_WANT=beach.jpg,dune.png\n"
	. "RESTORE_OBJECTS_SKIPPED=1\nRESTORE_OBJECTS_DURATION=3\n";
$r = JobResultProcessor::parse_restore_objects_result("=== [Step 1/1] ===\n" . json_encode(array('api_version' => 1, 'data' => array('output' => $survey_out))), 'completed');
check($r['result'] === 'ok' && $r['want'] === array('beach.jpg', 'dune.png') && $r['wanted'] === 2 && $r['more'] === false
	&& $r['epochs'] === array('epoch-20260801_000000' => 1, 'epoch-20260901_000000' => 1),
	'a survey reads back through the envelope with its names and epochs', var_export($r, true));
check($r['message'] === '2 offloaded files to bring home (1 offloaded file never reached backup storage; 1 need nothing: served by the file store, or already here)',
	'and says so for a person', $r['message']);
$page_out = "fetching objects/epoch-20260801_000000/beach.jpg.enc\nrestored beach.jpg (3.9 KB)\nRESTORE_OBJECTS_RESULT=ok\nRESTORE_OBJECTS_MODE=missing\n"
	. "RESTORE_OBJECTS_RUN=chain-20260901_040000/1\nRESTORE_OBJECTS_INDEXED=3\nRESTORE_OBJECTS_NOT_ON_SHELF=1\nRESTORE_OBJECTS_RESTORED=2\n"
	. "RESTORE_OBJECTS_BYTES=5200\nRESTORE_OBJECTS_KEPT=0\nRESTORE_OBJECTS_SKIPPED=0\nRESTORE_OBJECTS_DURATION=9\n";
$r = JobResultProcessor::parse_restore_objects_result($page_out, 'completed');
check($r['restored'] === 2 && $r['bytes'] === 5200 && strpos($r['message'], 'Brought 2 offloaded files home (5.2 KB)') === 0, 'a page reads back with its counts', $r['message']);
$r = JobResultProcessor::parse_restore_objects_result("noise\n", 'failed', 'Refused by the node: out of vocabulary');
check($r['result'] === 'fail' && strpos($r['reason'], 'Refused by the node') === 0 && strpos($r['message'], 'Could not bring') === 0,
	'a job that died before printing is a failed step with the job\'s own error', var_export($r, true));
check(JobResultProcessor::parse_restore_objects_result('', 'completed')['result'] === 'fail', 'a completed job with no result line is never read as ok');

// The loop, over a stood-in shelf: a node whose agent has the word and a
// chain whose newest run carries an index naming two stored objects.
$ro_bkt = new BackupTarget(NULL);
$ro_bkt->set('bkt_name', harness_fixture_name('RO Target ' . bin2hex(random_bytes(3))));
$ro_bkt->set('bkt_provider', 'b2');
$ro_bkt->set('bkt_bucket', 'harness-ro-bucket');
$ro_bkt->set('bkt_enabled', true);
$ro_bkt->set('bkt_credentials', json_encode(array('key_id' => 'k', 'application_key' => 'a')));
$ro_bkt->save();
harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $ro_bkt->key);
$ro_node = jrp_node(array(
	'mgn_web_root'             => '/var/www/html/rosite/public_html',
	'mgn_slug'                 => 'rosite-' . bin2hex(random_bytes(2)),
	'backup_target_id' => $ro_bkt->key,
	'mgn_agent_public_key'     => base64_encode(str_repeat("\x05", 32)),
	'mgn_agent_version'        => AgentVocabulary::FLOOR,
	'mgn_last_status_data'     => json_encode(array('backup_recovery_state' => 'proven')),
	'mgn_backup_recovery_fpr'  => str_repeat('c3', 32)));
$ro_target = JobCommandBuilder::get_target($ro_node);
if (!$ro_target) {
	harness_skip('restore_objects loop', 'no enabled backup target on this management node to resolve a shelf against');
} else {
	$ro_prefix = rtrim((string)($ro_target->get('bkt_path_prefix') ?: 'joinery-backups'), '/') . '/' . $ro_node->get('mgn_slug') . '/manager/chain-20260901_040000/';
	$ro_index = array('version' => 1, 'profile' => 'manager', 'run' => 'chain-20260901_040000/1', 'created' => '2026-09-02T04:00:00Z',
		'epochs' => array('epoch-20260801_000000', 'epoch-20260901_000000'), 'objects' => array(
		array('name' => 'beach.jpg', 'epoch' => 'epoch-20260801_000000', 'object_bytes' => 4000, 'object_sha256' => str_repeat('a', 64), 'stored' => true),
		array('name' => 'dune.png',  'epoch' => 'epoch-20260901_000000', 'object_bytes' => 1200, 'object_sha256' => str_repeat('b', 64), 'stored' => true),
	));
	$ro_shelf = array(
		array('key' => $ro_prefix . 'manifest.json',         'size' => 900),
		array('key' => $ro_prefix . 'files-0000.tar.gz.enc', 'size' => 1000),
		array('key' => $ro_prefix . 'files-0001.tar.gz.enc', 'size' => 200),
		array('key' => $ro_prefix . 'db-0001.sql.gz.enc',    'size' => 110),
		array('key' => $ro_prefix . 'objects-0001.json.gz',  'size' => 300),
	);
	JobCommandBuilder::set_shelf_listing_for_tests($ro_shelf, array($ro_prefix . 'objects-0001.json.gz' => $ro_index));
	harness_defer(function () { JobCommandBuilder::set_shelf_listing_for_tests(null); });

	$ro_jobs = function ($type, $after_id) use ($ro_node) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ?
			AND mjb_management_job_id > ? AND mjb_delete_time IS NULL ORDER BY mjb_management_job_id");
		$q->execute(array($ro_node->key, $type, (int)$after_id));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_COLUMN, 0) as $id) {
			harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id);
			$out[] = new ManagementJob((int)$id, TRUE);
		}
		return $out;
	};
	$finish = function ($job, $output, $status = 'completed') {
		$job->set('mjb_status', $status);
		$job->set('mjb_output', $output);
		$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
		$job->save();
		JobResultProcessor::process($job);
		$job->load();
		return json_decode((string)$job->get('mjb_result'), true);
	};

	// 1. The chain restore's last step starts a survey.
	$rc = new ManagementJob(NULL);
	$rc->set('mjb_mgn_managed_node_id', $ro_node->key);
	$rc->set('mjb_job_type', 'restore_chain');
	$rc->set('mjb_status', 'completed');
	$rc->set('mjb_commands', array());
	$rc->set('mjb_parameters', json_encode(array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'seq' => '', 'domain' => 'x.test')));
	$rc->set('mjb_output', "RESTORE_OK\n");
	$rc->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$rc->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rc->key);
	JobResultProcessor::process($rc);
	$rc->load();
	$rc_result = json_decode((string)$rc->get('mjb_result'), true);
	$surveys = $ro_jobs('restore_objects', $rc->key);
	check(count($surveys) === 1 && ($rc_result['objects_job'] ?? null) === (int)$surveys[0]->key,
		'a completed chain restore starts the offloaded-files survey and records its job', json_encode($rc_result));
	$survey_job = $surveys[0];
	$srec = json_decode((string)$survey_job->get('mjb_parameters'), true);
	$scmd = json_decode((string)$survey_job->get('mjb_commands'), true);
	check($scmd['primitive'] === 'restore_objects' && $scmd['params']['mode'] === 'missing' && $scmd['params']['seq'] === 1
		&& !isset($scmd['params']['object_urls']) && $srec['step'] === 'survey' && $srec['root'] === (int)$rc->key,
		'in missing mode, for the newest run, with no object links, recorded as the survey of this restore', json_encode($scmd) . json_encode($srec));

	// 2. The survey's answer issues the first page.
	$sres = $finish($survey_job, $survey_out);
	check($sres['want'] === array('beach.jpg', 'dune.png') && $sres['restore_status'] === 'ok', 'the survey\'s names are recorded on its result', json_encode($sres));
	$pages = $ro_jobs('restore_objects', $survey_job->key);
	check(count($pages) === 1 && ($sres['next_job'] ?? null) === (int)$pages[0]->key, 'and one page job follows it', json_encode($sres));
	$page_job = $pages[0];
	$pcmd = json_decode((string)$page_job->get('mjb_commands'), true);
	$prec = json_decode((string)$page_job->get('mjb_parameters'), true);
	// jsonb keeps a map's members, not their order.
	$pobjects = array_keys($pcmd['params']['object_urls'] ?? array()); sort($pobjects);
	$pepochs  = array_keys($pcmd['params']['epoch_envelope_urls'] ?? array()); sort($pepochs);
	check($pobjects === array('beach.jpg', 'dune.png') && $pepochs === array('epoch-20260801_000000', 'epoch-20260901_000000'),
		'the page carries the two objects and both envelopes', json_encode($pcmd['params']));
	check($prec['step'] === 'page' && $prec['origin'] === (int)$survey_job->key && $prec['cursor'] === 0 && $prec['count'] === 2 && $prec['root'] === (int)$rc->key,
		'its record names the survey, the slice and the restore it belongs to', json_encode($prec));

	// 3. The last page ends the loop.
	$pres = $finish($page_job, $page_out);
	check($pres['restored'] === 2 && $pres['next_job'] === null && $pres['next'] === 'every page of the survey is done',
		'the page\'s counts are recorded and, the answer covered, no further job is issued', json_encode($pres));
	check(count($ro_jobs('restore_objects', $page_job->key)) === 0, 'nothing else was queued');

	// 4. A capped survey: pages, then a fresh survey.
	$survey2 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager', 'mode' => 'all'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey2->key);
	$s2res = $finish($survey2, str_replace("RESTORE_OBJECTS_WANT=beach.jpg,dune.png\n", "RESTORE_OBJECTS_WANT=beach.jpg\nRESTORE_OBJECTS_MORE=1\n", $survey_out));
	$p2 = $ro_jobs('restore_objects', $survey2->key);
	check(count($p2) === 1 && $s2res['more'] === true && array_keys(json_decode((string)$p2[0]->get('mjb_commands'), true)['params']['object_urls']) === array('beach.jpg'),
		'a capped survey pages what it named', json_encode($s2res));
	$p2res = $finish($p2[0], $page_out);
	$s3 = $ro_jobs('restore_objects', $p2[0]->key);
	$s3rec = count($s3) ? json_decode((string)$s3[0]->get('mjb_parameters'), true) : array();
	check(count($s3) === 1 && ($s3rec['step'] ?? '') === 'survey' && ($s3rec['mode'] ?? '') === 'all' && ($p2res['next_job'] ?? null) === (int)$s3[0]->key,
		'and once its pages are done a fresh survey asks for the rest, in the same mode', json_encode($p2res) . json_encode($s3rec));
	$s3res = $finish($s3[0], str_replace("RESTORE_OBJECTS_WANT=beach.jpg,dune.png\n", "RESTORE_OBJECTS_WANT=\n", $survey_out));
	check($s3res['next_job'] === null && $s3res['next'] === 'the survey named nothing to bring home' && count($ro_jobs('restore_objects', $s3[0]->key)) === 0,
		'a survey that names nothing ends the loop', json_encode($s3res));

	// 5. A failed page ends the loop with its reason.
	$survey4 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey4->key);
	$finish($survey4, $survey_out);
	$p4 = $ro_jobs('restore_objects', $survey4->key);
	$p4res = $finish($p4[0], "RESTORE_OBJECTS_RESULT=fail\nRESTORE_OBJECTS_MODE=missing\nRESTORE_OBJECTS_REASON=offloaded file dune.png: dune.png.enc does not match its recorded hash\n", 'failed');
	check($p4res['restore_status'] === 'fail' && strpos($p4res['message'], 'offloaded file dune.png') !== false && $p4res['next_job'] === null
		&& count($ro_jobs('restore_objects', $p4[0]->key)) === 0,
		'a failed page records why and issues nothing after it', json_encode($p4res));

	// 5b. A page that lost some files is followed by the next, each file is
	// sent once, and the loop ends as failed.
	$partial = function ($restored, $failed, $extra = '') {
		return "RESTORE_OBJECTS_RESULT=fail\nRESTORE_OBJECTS_MODE=missing\nRESTORE_OBJECTS_RESTORED={$restored}\nRESTORE_OBJECTS_BYTES=10\n"
			. "RESTORE_OBJECTS_KEPT=0\nRESTORE_OBJECTS_FAILED={$failed}\n{$extra}RESTORE_OBJECTS_REASON={$failed} offloaded file did not come home: offloaded file beach.jpg: gone\n";
	};
	$one_more = str_replace("RESTORE_OBJECTS_WANT=beach.jpg,dune.png\n", "RESTORE_OBJECTS_WANT=beach.jpg\nRESTORE_OBJECTS_MORE=1\n", $survey_out);
	$survey5 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey5->key);
	$finish($survey5, $one_more);
	$p5 = $ro_jobs('restore_objects', $survey5->key);
	$p5res = $finish($p5[0], $partial(0, 1), 'failed');
	$s5 = $ro_jobs('restore_objects', $p5[0]->key);
	$s5rec = count($s5) ? json_decode((string)$s5[0]->get('mjb_parameters'), true) : array();
	check(count($s5) === 1 && ($s5rec['step'] ?? '') === 'survey' && ($s5rec['failed'] ?? null) === 1 && ($s5rec['todo'] ?? null) === 1 && $p5res['restore_status'] === 'fail',
		'a page that lost a file is followed by the next survey, which carries the number lost and how many are left to send', json_encode($s5rec) . json_encode($p5res));
	// The file that failed is wanted still, and named after the one not yet sent.
	$finish($s5[0], str_replace('WANT=beach.jpg,dune.png', 'WANT=dune.png,beach.jpg', $survey_out));
	$p6 = $ro_jobs('restore_objects', $s5[0]->key);
	check(count($p6) === 1 && array_keys(json_decode((string)$p6[0]->get('mjb_commands'), true)['params']['object_urls']) === array('dune.png'),
		'the next page carries the one not yet sent, not the one that failed again', json_encode($p6 ? $p6[0]->get('mjb_commands') : null));
	$p6res = $finish($p6[0], str_replace('RESTORED=2', 'RESTORED=1', $page_out));
	check($p6res['next_job'] === null && count($ro_jobs('restore_objects', $p6[0]->key)) === 0, 'every file sent once, the loop is over', json_encode($p6res));
	check($p6res['restore_status'] === 'fail' && $p6res['failed_in_all'] === 1 && strpos($p6res['message'], 'In all, 1 offloaded file did not come home') !== false,
		'and it ends as failed with the number, though its last page was whole', json_encode($p6res));
	$p6[0]->load();
	check($p6[0]->get('mjb_status') === 'failed' && strpos((string)$p6[0]->get('mjb_error_message'), 'In all, 1 offloaded file did not come home') === 0,
		'the job itself is failed, and its error says how many', $p6[0]->get('mjb_status') . ': ' . $p6[0]->get('mjb_error_message'));
	// A failed file named ahead of one not sent yet, as a file with a key is
	// ahead of one without: it is passed over by name, not by place.
	$loop_to_second = function () use ($ro_node, $finish, $ro_jobs, $one_more, $partial) {
		$survey = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
		harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey->key);
		$finish($survey, $one_more);
		$page = $ro_jobs('restore_objects', $survey->key);
		$finish($page[0], $partial(0, 1), 'failed');
		return $ro_jobs('restore_objects', $page[0]->key)[0];
	};
	$second = $loop_to_second();
	$finish($second, $survey_out);
	$p6b = $ro_jobs('restore_objects', $second->key);
	check(count($p6b) === 1 && array_keys(json_decode((string)$p6b[0]->get('mjb_commands'), true)['params']['object_urls']) === array('dune.png'),
		'so does a survey that names the failed one first', json_encode($p6b ? $p6b[0]->get('mjb_commands') : null));
	$p6bres = $finish($p6b[0], $partial(0, 1), 'failed');
	check($p6bres['next_job'] === null && $p6bres['failed_in_all'] === 2, 'and both that did not come home are counted', json_encode($p6bres));
	$second = $loop_to_second();
	$s6res = $finish($second, $one_more);
	check($s6res['next_job'] === null && $s6res['failed_in_all'] === 2 && count($ro_jobs('restore_objects', $second->key)) === 0,
		'a survey with room only for what was asked already ends the loop, and what it could not name is counted', json_encode($s6res));
	// The node gave up on a page: nothing more is sent.
	$survey7 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey7->key);
	$finish($survey7, $one_more);
	$p7 = $ro_jobs('restore_objects', $survey7->key);
	$p7res = $finish($p7[0], $partial(0, 20, "RESTORE_OBJECTS_UNTRIED=25\n"), 'failed');
	check($p7res['next_job'] === null && $p7res['failed_in_all'] === 20 && count($ro_jobs('restore_objects', $p7[0]->key)) === 0,
		'a page the node gave up on ends the loop', json_encode($p7res));

	// 5c. The next job cannot be issued: what was lost so far is still said,
	// and a loop cut short is never a completed job.
	$survey8 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey8->key);
	$finish($survey8, $one_more);
	$p8 = $ro_jobs('restore_objects', $survey8->key);
	$survey9 = FleetObjectRestore::start($ro_node, array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager'), null);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $survey9->key);
	JobCommandBuilder::set_shelf_listing_for_tests(array());
	$p8res = $finish($p8[0], $partial(0, 1), 'failed');
	$p8[0]->load();
	check($p8res['next_job'] === null && ($p8res['failed_in_all'] ?? null) === 1 && strpos((string)$p8[0]->get('mjb_error_message'), 'In all, 1 offloaded file did not come home') !== false,
		'the number lost is written even when the next page cannot be issued', json_encode($p8res));
	$survey9->set('mjb_status', 'completed');
	$survey9->set('mjb_output', $survey_out);
	$survey9->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$survey9->save();
	require_once(PathHelper::getIncludePath('plugins/server_manager/logic/job_status_logic.php'));
	$polled = job_status_logic(array('job_id' => (int)$survey9->key))->data;
	$survey9->load();
	$s9res = json_decode((string)$survey9->get('mjb_result'), true);
	check($survey9->get('mjb_status') === 'failed' && $s9res['restore_status'] === 'fail' && !isset($s9res['failed_in_all'])
		&& strpos((string)$survey9->get('mjb_error_message'), 'The next files could not be asked for (') === 0,
		'a survey that named files none of which could be sent for is a failed job that says why', $survey9->get('mjb_status') . ': ' . $survey9->get('mjb_error_message'));
	check($polled['status'] === 'failed' && $polled['error_message'] === $survey9->get('mjb_error_message'),
		'and who was watching the job is told so by the answer that read it', json_encode($polled));
	// The Backups tab's own poller reads the same change: here, a survey that
	// ended without a result, of a node with no backup storage to list.
	require_once(PathHelper::getIncludePath('plugins/server_manager/logic/backup_actions_logic.php'));
	$mute_node = jrp_node();
	$mute_job = jrp_job($mute_node, 'restore_objects', "noise\n");
	$listed = backup_actions_logic(array('action' => 'list_status', 'node_id' => $mute_node->key, 'job_id' => $mute_job->key))->data;
	$mute_job->load();
	check(($listed['job_status'] ?? '') === 'failed' && strpos((string)$mute_job->get('mjb_error_message'), 'the node reported no result') !== false,
		'and so is the Backups tab', json_encode($listed) . ' ' . $mute_job->get('mjb_error_message'));
	check(array_keys($listed) === array('success', 'status', 'job_status'),
		'whose answer about a job carries no list: making one reads the whole of backup storage', json_encode($listed));
	JobCommandBuilder::set_shelf_listing_for_tests($ro_shelf, array($ro_prefix . 'objects-0001.json.gz' => $ro_index));

	// 6. A stale chain-restore result does not start anything; a node without the word is told so.
	$rc_old = new ManagementJob(NULL);
	$rc_old->set('mjb_mgn_managed_node_id', $ro_node->key);
	$rc_old->set('mjb_job_type', 'restore_chain');
	$rc_old->set('mjb_status', 'completed');
	$rc_old->set('mjb_commands', array());
	$rc_old->set('mjb_parameters', json_encode(array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager')));
	$rc_old->set('mjb_completed_time', '2026-08-01 00:00:00');
	$rc_old->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rc_old->key);
	JobResultProcessor::process($rc_old);
	$rc_old->load();
	$old_res = json_decode((string)$rc_old->get('mjb_result'), true);
	check(!isset($old_res['objects_job']) && strpos((string)($old_res['objects'] ?? ''), 'before its result was read') !== false
		&& count($ro_jobs('restore_objects', $rc_old->key)) === 0,
		'a chain restore whose result is read long after it finished starts no loop and says why', json_encode($old_res));
	$plain_node = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x06", 32)), 'mgn_agent_version' => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,restore_chain', 'backup_target_id' => $ro_bkt->key));
	$rc_plain = jrp_job($plain_node, 'restore_chain', "RESTORE_OK\n");
	$rc_plain->set('mjb_parameters', json_encode(array('chain_id' => 'chain-20260901_040000', 'profile' => 'manager')));
	$rc_plain->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$rc_plain->save();
	JobResultProcessor::process($rc_plain);
	$rc_plain->load();
	$plain_res = json_decode((string)$rc_plain->get('mjb_result'), true);
	check(strpos((string)($plain_res['objects'] ?? ''), 'update this node') !== false && count($ro_jobs('restore_objects', $rc_plain->key)) === 0,
		'a node whose agent lacks the word gets its restore recorded and the reason no files followed', json_encode($plain_res));
}

section('unit_journal and disk_usage: the two observe words land as bounded results');

{
	$uj_node = jrp_node();
	$envelope = function ($object) {
		return "=== [Step 1/1] word ===\n" . json_encode(array(
			'api_version' => '1.0',
			'data' => array('output' => json_encode($object), 'output_bytes' => 1),
		));
	};

	// A whole answer, of the shape the node's script prints.
	$uj_job = jrp_job($uj_node, 'unit_journal', $envelope(array(
		'unit' => 'man-db.service', 'load_state' => 'loaded', 'active_state' => 'failed',
		'sub_state' => 'failed', 'result' => 'exit-code', 'exit_status' => 1,
		'last_run_unix' => 1790050543, 'lines_requested' => 100, 'lines_returned' => 2,
		'journal' => array('mandb: No space left on device', 'man-db.service: Failed with result exit-code.'),
	)));
	JobResultProcessor::process($uj_job);
	$r = json_decode((string)$uj_job->get('mjb_result'), true);
	check(is_array($r) && $r['read'] === true && $r['unit'] === 'man-db.service' && $r['result'] === 'exit-code'
		&& $r['exit_status'] === 1 && $r['last_run_unix'] === 1790050543,
		'the verdict survives: the unit, the result systemd recorded and the number the unit left behind',
		var_export($r, true));
	check(is_array($r) && $r['lines_returned'] === 2 && strpos($r['journal'][0], 'No space left') !== false,
		'and so do the journal lines the node redacted before sending them');

	// A hostile node: the shape is rebuilt, never trusted.
	$hostile = jrp_job($uj_node, 'unit_journal', $envelope(array(
		'unit' => "<script>x</script>; rm -rf /",
		'load_state' => array('nested'), 'active_state' => 'failed', 'sub_state' => 'failed',
		'result' => 'exit-code', 'exit_status' => -3, 'last_run_unix' => 'yesterday',
		'journal' => array_merge(array(str_repeat('x', 5000), array('nested')), array_fill(0, 400, 'line')),
		'surprise' => 'key',
	)));
	JobResultProcessor::process($hostile);
	$h = json_decode((string)$hostile->get('mjb_result'), true);
	check(is_array($h) && !isset($h['surprise']) && $h['unit'] === 'scriptxscriptrm-rf'
		&& $h['load_state'] === 'unknown' && $h['exit_status'] === 'unknown' && $h['last_run_unix'] === 'unknown',
		'unknown keys are dropped, a name is reduced to safe characters, a negative status and a word are unknown',
		var_export($h, true));
	// 200 taken, one of them a non-scalar that is dropped rather than coerced:
	// the cap is a maximum, not a quota to fill.
	check(is_array($h) && count($h['journal']) === JobCommandBuilder::LOG_MAX_COUNT - 1
		&& strlen($h['journal'][0]) === JobResultProcessor::UNIT_JOURNAL_MAX_LINE
		&& $h['lines_returned'] === count($h['journal']),
		'the list is capped at the plane\'s own bound, each line is capped, and a non-scalar line is dropped',
		count($h['journal'] ?? array()));

	// Nothing readable: the flag says so rather than the page showing a
	// transcript with no explanation.
	$unread = jrp_job($uj_node, 'unit_journal', "=== [Step 1/1] word ===\nbash: unit_journal.sh: No such file\n");
	JobResultProcessor::process($unread);
	check(json_decode((string)$unread->get('mjb_result'), true) === array('read' => false),
		'a job that came back with no object records read=false');

	// A window and a count (unit_journal.sh 1.4): the two ends and the numbers, each held to its kind.
	$asked = function ($job, array $params) {
		$job->set('mjb_commands', array('primitive' => 'unit_journal', 'params' => $params));
		$job->save();
		return $job;
	};
	$base = array('unit' => 'cron.service', 'load_state' => 'loaded', 'active_state' => 'active', 'sub_state' => 'running',
		'result' => 'success', 'exit_status' => 0, 'last_run_unix' => 'unknown', 'lines_requested' => 3, 'lines_returned' => 1,
		'journal' => array('a line of the window'));
	$win = $asked(jrp_job($uj_node, 'unit_journal', $envelope($base + array(
		'window' => array('start_unix' => 1797280000, 'end_unix' => 1797281800, 'lines' => 41), 'count' => null))),
		array('unit' => 'cron', 'lines' => 3, 'ago_minutes' => 30, 'window_minutes' => 30));
	JobResultProcessor::process($win);
	$w = json_decode((string)$win->get('mjb_result'), true);
	check(is_array($w) && $w['window'] === array('start_unix' => 1797280000, 'end_unix' => 1797281800, 'lines' => 41)
		&& $w['count'] === null && $w['window_not_applied'] === false && $w['journal'] === array('a line of the window'),
		'a window keeps its two ends, how many lines it holds, and its first lines', var_export($w, true));

	$cnt = $asked(jrp_job($uj_node, 'unit_journal', $envelope(array('journal' => array()) + $base + array(
		'window' => array('start_unix' => 1796676000, 'end_unix' => 1797280800, 'lines' => 900),
		'count' => array('marker' => 'not_run', 'matches' => 4)))),
		array('unit' => 'cron', 'lines' => 100, 'window_minutes' => 10080, 'count' => 'not_run'));
	JobResultProcessor::process($cnt);
	$c = json_decode((string)$cnt->get('mjb_result'), true);
	check(is_array($c) && $c['count'] === array('marker' => 'not_run', 'matches' => 4) && $c['journal'] === array() && $c['window_not_applied'] === false,
		'a count keeps its marker and its number, and no line', var_export($c, true));

	$bad = $asked(jrp_job($uj_node, 'unit_journal', $envelope($base + array(
		'window' => array('start_unix' => '<b>now</b>', 'end_unix' => 5, 'lines' => 'jane@example.org'),
		'count' => array('marker' => 'jane@example.org', 'matches' => '<script>')))),
		array('unit' => 'cron', 'lines' => 3, 'ago_minutes' => 0, 'window_minutes' => 5, 'count' => 'not_run'));
	JobResultProcessor::process($bad);
	$b = json_decode((string)$bad->get('mjb_result'), true);
	check(is_array($b) && $b['window'] === null && $b['count'] === null && $b['window_not_applied'] === true && $b['journal'] === array()
		&& strpos((string)$bad->get('mjb_result'), 'jane') === false && strpos((string)$bad->get('mjb_result'), 'script') === false,
		'a hostile node\'s window and marker are dropped, nothing of them is kept, and its lines are not shown as the window\'s',
		(string)$bad->get('mjb_result'));

	// A node whose release is older answers the newest lines to any question.
	$old = $asked(jrp_job($uj_node, 'unit_journal', $envelope($base)),
		array('unit' => 'cron', 'lines' => 3, 'ago_minutes' => 600, 'window_minutes' => 10));
	JobResultProcessor::process($old);
	$o = json_decode((string)$old->get('mjb_result'), true);
	check(is_array($o) && $o['window_not_applied'] === true && $o['journal'] === array(),
		'a window asked of a node too old to apply one says so, and the newest lines are not shown in its place', var_export($o, true));
	$plain = $asked(jrp_job($uj_node, 'unit_journal', $envelope($base)), array('unit' => 'cron', 'lines' => 3));
	JobResultProcessor::process($plain);
	$p = json_decode((string)$plain->get('mjb_result'), true);
	check(is_array($p) && $p['window_not_applied'] === false && $p['journal'] === array('a line of the window') && $p['window'] === null,
		'a plain ask of the same node is answered as before', var_export($p, true));

	// disk_usage: sizes only, and the shape enforces it.
	$du_job = jrp_job($uj_node, 'disk_usage', $envelope(array(
		'filesystem' => array('path' => '/var/www/html/x/public_html', 'used_bytes' => 100, 'total_bytes' => 200, 'avail_bytes' => 80),
		'tree' => array('path' => '/var/www/html/x', 'total_bytes' => 90, 'partial' => true, 'entries' => array_merge(
			array(array('path' => 'uploads', 'bytes' => 50, 'files' => 900), array('path' => '<b>bad</b>', 'bytes' => 1)),
			array_fill(0, 40, array('path' => 'd', 'bytes' => 1)))),
		'machine' => array(array('path' => '/var/log', 'bytes' => 7), array('path' => '/var/lib/docker', 'bytes' => 'absent')),
		'generated_at' => 1790050543,
	)));
	JobResultProcessor::process($du_job);
	$d = json_decode((string)$du_job->get('mjb_result'), true);
	check(is_array($d) && $d['read'] === true && $d['filesystem']['avail_bytes'] === 80 && $d['tree']['partial'] === true,
		'the filesystem figures and the partial flag survive', var_export($d['filesystem'] ?? null, true));
	check(is_array($d) && count($d['tree']['entries']) === JobResultProcessor::DISK_USAGE_MAX_ENTRIES,
		'the entry list is capped on the plane too');
	check(is_array($d) && $d['tree']['entries'][0] === array('path' => 'uploads', 'bytes' => 50),
		'an entry is one path and one byte count: a file count the node sent is dropped, not stored',
		var_export($d['tree']['entries'][0] ?? null, true));
	// The slash survives because a path is made of them; the angle brackets do
	// not, because nothing in a path is.
	check(is_array($d) && $d['tree']['entries'][1]['path'] === 'bbad/b',
		'a path is reduced to path characters', var_export($d['tree']['entries'][1] ?? null, true));
	check(is_array($d) && $d['machine'][1] === array('path' => '/var/lib/docker', 'bytes' => 'absent'),
		'absent is an answer a size may take: the directory is not there');
	check(is_array($d) && array_key_exists('data_root', $d) && $d['data_root'] === null,
		'a report with no data root (a host without one, or a script before it) keeps none');

	// The data root (one_data_root WP2): the site's folders are mounts of it,
	// so its own figures and tree are where their space shows.
	$dr_job = jrp_job($uj_node, 'disk_usage', $envelope(array(
		'filesystem' => array('path' => '/var/www/html/x/public_html', 'used_bytes' => 100, 'total_bytes' => 200, 'avail_bytes' => 80),
		'tree' => array('path' => '/var/www/html/x', 'total_bytes' => 90, 'partial' => false, 'entries' => array()),
		'data_root' => array(
			'filesystem' => array('path' => '/srv/joinery', 'used_bytes' => 30, 'total_bytes' => 64, 'avail_bytes' => 34, 'owner' => 'x'),
			'tree' => array('path' => '/srv/joinery', 'total_bytes' => 30, 'partial' => true, 'entries' => array_merge(
				array(array('path' => 'sites/x/uploads', 'bytes' => 20, 'mtime' => 5)),
				array_fill(0, 30, array('path' => 'd', 'bytes' => 1)))),
			'depth' => 3),
		'machine' => array(),
		'generated_at' => 1790050543,
	)));
	JobResultProcessor::process($dr_job);
	$d = json_decode((string)$dr_job->get('mjb_result'), true);
	check(is_array($d['data_root'] ?? null) && $d['data_root']['filesystem'] === array('path' => '/srv/joinery', 'used_bytes' => 30, 'total_bytes' => 64, 'avail_bytes' => 34),
		'the data root\'s figures are kept, and nothing else the node put beside them', var_export($d['data_root']['filesystem'] ?? null, true));
	check(is_array($d['data_root'] ?? null) && $d['data_root']['tree']['partial'] === true
		&& count($d['data_root']['tree']['entries']) === JobResultProcessor::DISK_USAGE_MAX_ENTRIES
		&& $d['data_root']['tree']['entries'][0] === array('path' => 'sites/x/uploads', 'bytes' => 20),
		'its tree is capped and shaped as the site tree is', var_export($d['data_root']['tree']['entries'][0] ?? null, true));
	check(is_array($d['data_root'] ?? null) && array_key_exists('image', $d['data_root']) && $d['data_root']['image'] === null
		&& $d['var_lib_other_bytes'] === 'unknown',
		'a script before the image and the /var/lib remainder keeps neither', var_export($d['data_root']['image'] ?? 'x', true));

	// disk_usage.sh 1.4 (agent_disk_diagnosis WP2, WP3): the image a file-backed
	// data root holds on the main disk, and /var/lib outside its named folders.
	$img = function ($image, $other, $machine = array()) use ($uj_node, $envelope) {
		$job = jrp_job($uj_node, 'disk_usage', $envelope(array(
			'filesystem' => array('path' => '/var/www/html/x/public_html', 'used_bytes' => 100, 'total_bytes' => 200, 'avail_bytes' => 80),
			'tree' => array('path' => '/var/www/html/x', 'total_bytes' => 90, 'partial' => false, 'entries' => array()),
			'data_root' => array(
				'filesystem' => array('path' => '/srv/joinery', 'used_bytes' => 30, 'total_bytes' => 64, 'avail_bytes' => 34),
				'tree' => array('path' => '/srv/joinery', 'total_bytes' => 30, 'partial' => false, 'entries' => array()),
				'image' => $image, 'depth' => 3),
			'machine' => $machine, 'var_lib_other_bytes' => $other, 'generated_at' => 1790050543,
		)));
		JobResultProcessor::process($job);
		return json_decode((string)$job->get('mjb_result'), true);
	};
	$d = $img(array('path' => '/srv/joinery.img', 'allocated_bytes' => 64, 'owner' => 'root'), 12345);
	check($d['data_root']['image'] === array('path' => '/srv/joinery.img', 'allocated_bytes' => 64) && $d['var_lib_other_bytes'] === 12345,
		'the image keeps the compiled path and one figure, and the /var/lib remainder is one number', var_export($d['data_root']['image'] ?? null, true));
	$d = $img(array('path' => '/home/alice/disk.img', 'allocated_bytes' => 64), 'unknown');
	check($d['data_root']['image'] === null && $d['var_lib_other_bytes'] === 'unknown',
		'an image under any other path is not kept, and an unread remainder stays unknown', var_export($d['data_root']['image'] ?? null, true));
	$d = $img('none', '/var/lib/secret-tool');
	check($d['data_root']['image'] === null && $d['var_lib_other_bytes'] === 'unknown',
		'no image is none, and the remainder is never text', var_export($d['var_lib_other_bytes'] ?? null, true));
	$d = $img('none', 1, array_fill(0, 60, array('path' => '/var/lib/x', 'bytes' => 1)));
	check(count($d['machine']) === JobResultProcessor::DISK_USAGE_MAX_MACHINE && JobResultProcessor::DISK_USAGE_MAX_MACHINE >= 25,
		'the machine list holds the script\'s twenty-five names and is still capped', (string)count($d['machine']));
}

section('package_signatures: verdict words, names of a checked shape, counts, and nothing else');
{
	$ps = JobResultProcessor::package_signatures_from_output("PHP Warning: noise\n" . 'SIGNATURES=' . json_encode(array(
		'version' => 1, 'core' => 'signed', 'more' => 3, 'detail' => 'the manifest is signed by a release key (AbCdEf012345...)',
		'packages' => array(
			array('kind' => 'plugin', 'name' => 'store', 'verdict' => 'unknown_key', 'retired' => true, 'file' => 'includes/X.php', 'key' => 'AbCdEf012345'),
			array('kind' => 'plugin', 'name' => 'mailbox', 'verdict' => 'unknown_key'),
			array('kind' => 'theme', 'name' => 'look', 'verdict' => 'unsigned', 'style' => true),
			array('kind' => 'plugin', 'name' => 'good', 'verdict' => 'signed', 'retired' => true, 'style' => true),
			array('kind' => 'plugin', 'name' => 'odd', 'verdict' => 'the manifest lists /var/www/x'),
			array('kind' => 'plugin', 'name' => 'Alice Tax 2026', 'verdict' => 'unsigned'),
			array('kind' => 'plugin', 'name' => '../../etc', 'verdict' => 'unsigned'),
			array('kind' => 'host', 'name' => 'store', 'verdict' => 'signed'),
			'not a row',
		),
		'unnamed' => array('plugin' => array('unsigned' => 2, 'a sentence' => 4, 'tampered' => 'many', 'signed' => 0), 'home' => array('unsigned' => 9)),
	)) . "\n");
	check($ps['read'] === true && $ps['core'] === 'signed' && $ps['more'] === 3, 'the answer is read from its line, past any noise');
	check($ps['packages'][0] === array('kind' => 'plugin', 'name' => 'store', 'verdict' => 'unknown_key', 'retired' => true),
		'a row keeps its kind, name, verdict and whether the key was retired: a file and a key the node sent are dropped', var_export($ps['packages'][0], true));
	check($ps['packages'][1] === array('kind' => 'plugin', 'name' => 'mailbox', 'verdict' => 'unknown_key', 'retired' => false),
		'an unknown key with nothing said is not called retired');
	check($ps['packages'][2] === array('kind' => 'theme', 'name' => 'look', 'verdict' => 'unsigned', 'style' => true), 'a styling theme says so');
	check($ps['packages'][3] === array('kind' => 'plugin', 'name' => 'good', 'verdict' => 'signed'),
		'retired belongs to unknown_key and style to a theme: neither is kept elsewhere', var_export($ps['packages'][3], true));
	check($ps['packages'][4] === array('kind' => 'plugin', 'name' => 'odd', 'verdict' => 'unknown'), 'a verdict that is not one of the words is unknown, never the text');
	check(count($ps['packages']) === 5 && $ps['dropped'] === 4,
		'a name out of shape, a kind that is neither plugin nor theme and a row that is not one are dropped and counted', count($ps['packages']) . '/' . $ps['dropped']);
	check($ps['unnamed'] === array('plugin' => array('unsigned' => 2)), 'the counts keep a known kind, a known word and a whole number above zero', var_export($ps['unnamed'], true));
	check(!array_diff(array_keys($ps), array('read', 'core', 'packages', 'more', 'unnamed', 'dropped', 'verdict')) && strpos(json_encode($ps), 'AbCdEf') === false,
		'nothing else the node sent is kept');
	check(strpos($ps['verdict'], '3 named packages are not signed by a key this site trusts (2 by a key it does not know)') === 0
		&& strpos($ps['verdict'], '1 unsigned theme holds only styling.') !== false && strpos($ps['verdict'], '2 folders or files') !== false,
		'the first line counts what is not signed, apart from styling themes', $ps['verdict']);
	$clean = JobResultProcessor::sanitise_package_signatures(array('core' => 'signed', 'packages' => array(array('kind' => 'plugin', 'name' => 'store', 'verdict' => 'signed'))));
	check($clean['verdict'] === 'Core and every named package are signed by a key this site trusts.', 'a clean site says so in one line', $clean['verdict']);
	$nokeys = JobResultProcessor::sanitise_package_signatures(array('core' => 'no_keys', 'packages' => array()));
	check(strpos($nokeys['verdict'], 'holds no key') !== false, 'a site with no key says nothing could be judged', $nokeys['verdict']);
	check(JobResultProcessor::package_signatures_from_output('SIGNATURES={"version":1,"error":"run"}' . "\n") === array('read' => false)
		&& JobResultProcessor::package_signatures_from_output('nothing here') === array('read' => false),
		'a run that did not finish, or no line at all, is not read');
	$many = array();
	for ($i = 0; $i < JobResultProcessor::PACKAGE_SIGNATURES_MAX + 7; $i++) { $many[] = array('kind' => 'theme', 'name' => 't' . $i, 'verdict' => 'signed'); }
	$capped = JobResultProcessor::sanitise_package_signatures(array('core' => 'signed', 'packages' => $many));
	check(count($capped['packages']) === JobResultProcessor::PACKAGE_SIGNATURES_MAX && $capped['dropped'] === 7
		&& JobResultProcessor::PACKAGE_SIGNATURES_MAX === PackageSignatureReport::MAX_NAMED, 'the list is capped here at the figure the site caps it at');
	$ps_job = jrp_job($uj_node, 'package_signatures', "=== [Step 1/1] package_signatures ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'output' => 'SIGNATURES={"version":1,"core":"signed","packages":[{"kind":"plugin","name":"store","verdict":"tampered"}],"more":0,"unnamed":{}}' . "\n"))));
	JobResultProcessor::process($ps_job);
	$stored = json_decode((string)$ps_job->get('mjb_result'), true);
	check(is_array($stored) && $stored['read'] === true && $stored['packages'][0]['verdict'] === 'tampered', 'a job stores the kept answer', var_export($stored, true));
}

section('reset_failed_unit: before and after, and a fresh host report behind an accepted reset');

{
	$rf_node = jrp_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0d", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,unit_journal,reset_failed_unit',
	));
	$rf_envelope = function ($object) {
		return "=== [Step 1/1] word ===\n" . json_encode(array(
			'api_version' => '1.0',
			'data' => array('output' => json_encode($object), 'output_bytes' => 1),
		));
	};
	$host_reports = function () use ($rf_node) {
		$n = 0;
		foreach (new MultiManagementJob(array('node_id' => (int)$rf_node->key, 'job_type' => 'host_report')) as $j) {
			harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
			$n++;
		}
		return $n;
	};

	$rf_job = jrp_job($rf_node, 'reset_failed_unit', $rf_envelope(array(
		'unit' => 'man-db.service',
		'before' => array('active_state' => 'failed', 'sub_state' => 'failed', 'result' => 'exit-code'),
		'reset' => true,
		'after' => array('active_state' => 'inactive', 'sub_state' => 'dead', 'result' => 'success'),
	)));
	JobResultProcessor::process($rf_job);
	$r = json_decode((string)$rf_job->get('mjb_result'), true);
	check(is_array($r) && $r['read'] === true && $r['unit'] === 'man-db.service' && $r['reset'] === true
		&& $r['before']['active_state'] === 'failed' && $r['after']['active_state'] === 'inactive'
		&& $r['after']['result'] === 'success',
		'the unit\'s state before and after is recorded', var_export($r, true));
	check($host_reports() === 1, 'an accepted reset queues one host report, so the Host card re-measures');

	$again = jrp_job($rf_node, 'reset_failed_unit', $rf_envelope(array(
		'unit' => 'cron.service', 'before' => array(), 'reset' => true, 'after' => array(),
	)));
	JobResultProcessor::process($again);
	check($host_reports() === 1, 'a second reset while that report is queued does not pile on another');

	$hostile = jrp_job($rf_node, 'reset_failed_unit', $rf_envelope(array(
		'unit' => '<b>x</b>', 'before' => 'nope', 'reset' => 'yes',
		'after' => array('active_state' => array('nested')), 'surprise' => 1,
	)));
	JobResultProcessor::process($hostile);
	$h = json_decode((string)$hostile->get('mjb_result'), true);
	check(is_array($h) && !isset($h['surprise']) && $h['reset'] === false && $h['unit'] === 'bxb',
		'a reset that is not literally true is false; unknown keys go; the name is reduced', var_export($h, true));
	check(is_array($h) && $h['before']['active_state'] === 'unknown' && $h['after']['active_state'] === 'unknown',
		'a state that is not a word is unknown');

	$unread = jrp_job($rf_node, 'reset_failed_unit', "=== [Step 1/1] word ===\nrefused\n");
	JobResultProcessor::process($unread);
	check(json_decode((string)$unread->get('mjb_result'), true) === array('read' => false),
		'a job that came back with no object records read=false');
}


section('install_security_updates (agent 1.87.0): what was installed, and a host report behind it');

{
	$su_node = jrp_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0e", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,install_security_updates',
	));
	$su_envelope = function ($object) {
		return "=== [Step 1/1] word ===\n" . json_encode(array(
			'api_version' => '1.0',
			'data' => array('output' => json_encode($object), 'output_bytes' => 1),
		));
	};
	$su_reports = function () use ($su_node) {
		$n = 0;
		foreach (new MultiManagementJob(array('node_id' => (int)$su_node->key, 'job_type' => 'host_report')) as $j) {
			harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
			$n++;
		}
		return $n;
	};
	$su_object = function ($extra = array()) {
		return array_merge(array(
			'outcome' => 'installed', 'reason' => '', 'apt_update' => 'ok', 'upgrade_exit' => 0,
			'upgraded' => array(
				array('package' => 'libnew1:amd64', 'from' => '', 'to' => '1.0-1'),
				array('package' => 'php8.3-fpm:amd64', 'from' => '8.3.35-1', 'to' => '8.3.36-1'),
			),
			'upgraded_count' => 2, 'truncated' => false, 'reboot_required' => true,
			'services_needing_restart' => array('php8.3-fpm.service'),
		), $extra);
	};

	$su_job = jrp_job($su_node, 'install_security_updates', $su_envelope($su_object()));
	JobResultProcessor::process($su_job);
	$r = json_decode((string)$su_job->get('mjb_result'), true);
	check(is_array($r) && $r['read'] === true && $r['outcome'] === 'installed' && $r['upgraded_count'] === 2
		&& $r['upgraded'][1] === array('package' => 'php8.3-fpm:amd64', 'from' => '8.3.35-1', 'to' => '8.3.36-1')
		&& $r['upgraded'][0]['from'] === '' && $r['reboot_required'] === true
		&& $r['services_needing_restart'] === array('php8.3-fpm.service'),
		'each package with its old and new version, the reboot asked for and the service still on old code are kept', var_export($r, true));
	check($su_reports() === 1, 'a run that installed something queues one host report, so the Machine card shows the reboot');

	$none = jrp_job($su_node, 'install_security_updates', $su_envelope($su_object(array(
		'outcome' => 'nothing_to_install', 'upgraded' => array(), 'upgraded_count' => 0, 'reboot_required' => false,
		'services_needing_restart' => 'unknown'))));
	JobResultProcessor::process($none);
	$n = json_decode((string)$none->get('mjb_result'), true);
	check($n['outcome'] === 'nothing_to_install' && $n['upgraded'] === array() && $n['services_needing_restart'] === null,
		'nothing to install reads as such, and a service list the node could not read is null, not empty', var_export($n, true));
	check($su_reports() === 1, 'a run that installed nothing queues no further report');

	$hostile = jrp_job($su_node, 'install_security_updates', $su_envelope($su_object(array(
		'outcome' => 'pwned', 'apt_update' => '<b>', 'reboot_required' => 'yes', 'upgrade_exit' => '0',
		'upgraded' => array(array('package' => '<script>x</script>', 'from' => 'a b', 'to' => "1\n2"), 'not a row', array('from' => '1')),
		'upgraded_count' => -4, 'surprise' => 1,
	))));
	JobResultProcessor::process($hostile);
	$h = json_decode((string)$hostile->get('mjb_result'), true);
	check(is_array($h) && !isset($h['surprise']) && $h['outcome'] === 'unknown' && $h['apt_update'] === 'unknown'
		&& $h['reboot_required'] === false && $h['upgrade_exit'] === null,
		'an outcome or field outside the script\'s words reads as unknown; a reboot not literally true is false', var_export($h, true));
	check(count($h['upgraded']) === 1 && $h['upgraded'][0] === array('package' => 'scriptxscript', 'from' => 'ab', 'to' => '12')
		&& $h['upgraded_count'] === 1,
		'names and versions are reduced to a package\'s characters; a row with no package is dropped; a bad count is the list\'s', var_export($h, true));

	$rl = jrp_job($su_node, 'install_security_updates', $su_envelope($su_object(array(
		'repaired' => true, 'reloaded' => array('php-fpm8.5', '<x>'), 'still_on_old_code' => array('php-fpm8.3')))));
	JobResultProcessor::process($rl);
	$rlr = json_decode((string)$rl->get('mjb_result'), true);
	check($rlr['repaired'] === true && $rlr['reloaded'] === array('php-fpm8.5', 'x') && $rlr['still_on_old_code'] === array('php-fpm8.3'),
		'1.2: a half-done run finished, the php-fpm reloaded and the one still on old code are kept', var_export($rlr, true));
	check($r['reloaded'] === null && $r['still_on_old_code'] === null && $r['repaired'] === false,
		'an older script\'s result (no such keys): reloaded and still_on_old_code null (not reported), repaired false');

	$unread = jrp_job($su_node, 'install_security_updates', "=== [Step 1/1] word ===\nrefused\n");
	JobResultProcessor::process($unread);
	check(json_decode((string)$unread->get('mjb_result'), true) === array('read' => false),
		'a job that came back with no object records read=false');
	check(in_array('install_security_updates', JobResultProcessor::processable_types(), true),
		'install_security_updates is a type this processor knows');
}

section('refresh_site_containers (agent 1.88.0): the run started, and a host report behind it');

{
	$rf_node = jrp_node(array(
		'mgn_agent_public_key' => base64_encode(str_repeat("\x0f", 32)),
		'mgn_agent_version'    => AgentVocabulary::FLOOR,
		'mgn_agent_primitives' => 'check_status,host_report,refresh_site_containers',
	));
	$rf_envelope = function ($line) {
		return "=== [Step 1/1] word ===\n" . json_encode(array(
			'api_version' => '1.0',
			'data' => array('output' => $line . "\n", 'output_bytes' => strlen($line) + 1),
		));
	};
	$rf_reports = function () use ($rf_node) {
		$n = 0;
		foreach (new MultiManagementJob(array('node_id' => (int)$rf_node->key, 'job_type' => 'host_report')) as $j) {
			harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
			$n++;
		}
		return $n;
	};
	$rf_job = jrp_job($rf_node, 'refresh_site_containers', $rf_envelope('site_refresh: a run has started; the host report shows what it did when it ends'));
	JobResultProcessor::process($rf_job);
	$r = json_decode((string)$rf_job->get('mjb_result'), true);
	check(is_array($r) && $r['read'] === true && $r['started'] === true && strpos($r['said'], 'a run has started') !== false,
		'a run started reads as started, with the host\'s line', var_export($r, true));
	check($rf_reports() === 1, 'a run started queues one host report, so the node page shows it under way');
	$again = jrp_job($rf_node, 'refresh_site_containers', $rf_envelope('site_refresh: a run is already under way'));
	JobResultProcessor::process($again);
	check(json_decode((string)$again->get('mjb_result'), true)['started'] === true && $rf_reports() === 1,
		'a run already under way counts as started, and a report queued a moment ago is not queued again');
	$hostile = jrp_job($rf_node, 'refresh_site_containers', $rf_envelope('<script>x</script> "q"'));
	JobResultProcessor::process($hostile);
	$h = json_decode((string)$hostile->get('mjb_result'), true);
	check($h['started'] === false && $h['said'] === 'scriptx/script q', 'any other line is not started, and is reduced to text', var_export($h, true));
	$unread = jrp_job($rf_node, 'refresh_site_containers', "=== [Step 1/1] word ===\nrefused\n");
	JobResultProcessor::process($unread);
	check(json_decode((string)$unread->get('mjb_result'), true)['read'] === false, 'a job that came back with no output records read=false');
	check(in_array('refresh_site_containers', JobResultProcessor::processable_types(), true),
		'refresh_site_containers is a type this processor knows');
}


section('site_census: the node\'s count is kept for comparing, and nothing else changes');

// specs/site_copy.md WP3. The census is what the node printed as root, inside
// the agent's envelope, with whatever warnings PHP printed around it.
$sc_census = array('version' => SiteCensus::VERSION, 'tables' => array('usr_users' => 3),
	'files' => array('uploads' => array('files' => 2, 'dirs' => 1, 'bytes' => 150, 'digest' => str_repeat('a', 64))),
	'secrets' => array('canary' => 'ok', 'present' => 4, 'dead' => 0, 'dead_locators' => array()),
	'offloaded' => array('total' => 0, 'sampled' => 0, 'answered' => 0, 'missing' => array(), 'error' => ''));
$sc_env = function ($text) {
	return "=== [Step 1/1] site_census ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'output' => $text, 'output_bytes' => strlen($text)))) . "\n[Step 1/1 OK]";
};
$sc_node = jrp_node();
$sc_status_before = (string)$sc_node->get('mgn_last_status_data');
$sc_job = jrp_job($sc_node, 'site_census', $sc_env("PHP Deprecated: x\n" . SiteCensus::format_output($sc_census)));
JobResultProcessor::process($sc_job);
check(JobResultProcessor::census_of($sc_job) === $sc_census, 'the census comes back as the node counted it',
	(string)$sc_job->get('mjb_result'));
$sc_node->load();
check((string)$sc_node->get('mgn_last_status_data') === $sc_status_before, 'and the node\'s stored status is untouched');

$sc_bad = jrp_job($sc_node, 'site_census', $sc_env("ERROR: the census could not be taken: cannot read /x\n"));
JobResultProcessor::process($sc_bad);
$sc_r = json_decode((string)$sc_bad->get('mjb_result'), true);
check(JobResultProcessor::census_of($sc_bad) === null && ($sc_r['measured'] ?? null) === false
	&& strpos((string)($sc_r['error'] ?? ''), 'cannot read /x') !== false,
	'a census that failed is recorded as none, with the node\'s reason', (string)$sc_bad->get('mjb_result'));
$sc_other = jrp_job($sc_node, 'host_report', $sc_env(SiteCensus::format_output($sc_census)));
check(JobResultProcessor::census_of($sc_other) === null, 'only a site_census job carries a census');
$sc_threw = false;
try { JobCommandBuilder::build_site_census($sc_node); } catch (Exception $e) { $sc_threw = true; }
check($sc_threw, 'a node with no agent is not asked');
$sc_cmd = JobCommandBuilder::build_site_census(jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x0c", 32)))));
check($sc_cmd === array('primitive' => 'site_census', 'params' => array()), 'the job names the word and nothing else',
	var_export($sc_cmd, true));

// ---------------------------------------------------------------------------
section('A full backup asks the node which recovery key it holds');

$rk_node = jrp_node(array('mgn_agent_public_key' => base64_encode(random_bytes(32))));
$rk_count = function () use ($rk_node) {
	return (new MultiManagementJob(array('node_id' => $rk_node->key, 'job_type' => 'recovery_key_report', 'deleted' => false)))->count();
};
$rk_out = "manager success: Incremental backup in chain-x\nBACKUP_RESULT=success\nBACKUP_TIME=2026-10-03 18:00:00\nBACKUP_LEVEL=1\n";
JobResultProcessor::process(jrp_job($rk_node, 'backup_run', $rk_out));
check($rk_count() === 0, 'an incremental asks nothing: its chain, and so its key, did not change');
JobResultProcessor::process(jrp_job($rk_node, 'backup_run', str_replace('BACKUP_LEVEL=1', 'BACKUP_LEVEL=0', $rk_out)));
check($rk_count() === 1, 'a full backup starts a chain (as every changed key does): the node is asked for its key');
JobResultProcessor::process(jrp_job($rk_node, 'backup_run', str_replace('BACKUP_LEVEL=1', 'BACKUP_LEVEL=0', $rk_out)));
check($rk_count() === 1, 'a second within minutes does not ask again');
foreach (new MultiManagementJob(array('node_id' => $rk_node->key, 'job_type' => 'recovery_key_report', 'deleted' => false)) as $rk_job) {
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $rk_job->key);
}


// ---------------------------------------------------------------------------
section('A data root job that ends asks for the machine after it (B62)');
// The node page, the enrolment and the address swap's check read the last host
// report; a decryption ends its job once under way, and an enrolment writes
// the holder the machine reports.
$dr_node = jrp_node(array(
	'mgn_agent_public_key' => base64_encode(str_repeat("\x0b", 32)),
	'mgn_agent_version'    => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'check_status,host_report,data_root_enrol,data_root_decrypt',
));
$dr_out = "=== [Step 1/1] data_root_decrypt ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
	'output' => "The data root is decrypting in the background.\n"))) . "\n[Step 1/1 OK]";
$dr_job = jrp_job($dr_node, 'data_root_decrypt', $dr_out);
check(JobResultProcessor::process_if_due($dr_job), 'a finished data_root_decrypt is a job this processor folds');
$queued = jrp_pending_host_reports($dr_node->key);
foreach ($queued as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
check(count($queued) === 1, 'one host_report is queued behind it', var_export($queued, true));
$dr_enrol = jrp_job($dr_node, 'data_root_enrol', json_encode(array('api_version' => '1.0', 'data' => array('slot' => 1, 'unlock_fingerprint' => str_repeat('a', 16)))));
JobResultProcessor::process($dr_enrol);
check(count(jrp_pending_host_reports($dr_node->key)) === 1, 'an enrolment while that report is pending piles none on');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE mjb_management_jobs SET mjb_status = 'completed', mjb_completed_time = ?
	WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'host_report'")->execute(array(gmdate('Y-m-d H:i:s', time() - 5), (int)$dr_node->key));
$dr_enrol2 = jrp_job($dr_node, 'data_root_enrol', json_encode(array('api_version' => '1.0', 'data' => array('slot' => 1, 'unlock_fingerprint' => str_repeat('a', 16)))));
JobResultProcessor::process($dr_enrol2);
$queued = jrp_pending_host_reports($dr_node->key);
foreach ($queued as $id) { harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $id); }
check(count($queued) === 1, 'a report finished before the enrolment ended is no cover: one is asked for after it', var_export($queued, true));
foreach (array('data_root_decrypt', 'data_root_rekey', 'data_root_migrate', 'data_root_recipient', 'data_root_enrol') as $t) {
	check(in_array($t, JobResultProcessor::processable_types(), true), "$t is a type this processor knows");
}

section('The running list\'s words (agent 1.76.0) and host_report 1.23');

$rl_env = function ($type, $obj) {
	return "=== [Step 1/1] $type ===\n" . json_encode(array('api_version' => '1.0', 'data' => array(
		'output' => (is_string($obj) ? $obj : json_encode($obj)) . "\n", 'output_bytes' => 400))) . "\n[Step 1/1 OK]";
};

// listening_sockets: each listener held to its shape.
$ls = JobResultProcessor::sanitise_listening_sockets(array('sockets' => array(
	array('proto' => 'tcp', 'family' => 'ipv4', 'address' => '0.0.0.0', 'port' => 80, 'program' => 'apache2', 'unit' => 'apache2.service'),
	array('proto' => 'tcp', 'family' => 'ipv6', 'address' => '::', 'port' => 993, 'program' => 'joinery-mail-ga', 'unit' => 'joinery-mail-gateway.service'),
	array('proto' => 'udp', 'family' => 'any', 'address' => '*', 'port' => 53, 'program' => 'x<script>', 'unit' => ''),
	array('proto' => 'raw', 'family' => 'ipv4', 'address' => '0.0.0.0', 'port' => 1),
	array('proto' => 'tcp', 'family' => 'ipv4', 'address' => 'evil.example', 'port' => 22),
	array('proto' => 'tcp', 'family' => 'ipv4', 'address' => '127.0.0.1', 'port' => 70000),
	'not a row',
), 'truncated' => true));
check($ls['read'] === true && count($ls['sockets']) === 3 && $ls['truncated'] === true,
	'listening_sockets: three listeners kept; a raw socket, a name for an address and a port past 65535 dropped', var_export($ls, true));
check($ls['sockets'][1]['address'] === '::' && $ls['sockets'][1]['family'] === 'ipv6' && $ls['sockets'][2]['program'] === 'xscript',
	'an IPv6 address kept as an address; a program name reduced');
check(JobResultProcessor::sanitise_listening_sockets(array('sockets' => 'unknown'))['sockets'] === 'unknown'
	&& JobResultProcessor::sanitise_listening_sockets(null) === array('read' => false),
	'ss not answering is unknown; output that is not the object is not read');
$ls_node = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x51", 32))));
$ls_job = jrp_job($ls_node, 'listening_sockets', $rl_env('listening_sockets', array('sockets' => array(
	array('proto' => 'tcp', 'family' => 'ipv4', 'address' => '0.0.0.0', 'port' => 443, 'program' => 'apache2', 'unit' => 'apache2.service')), 'truncated' => false)));
JobResultProcessor::process($ls_job);
$ls_job->load();
$ls_r = json_decode((string)$ls_job->get('mjb_result'), true);
check(($ls_r['sockets'][0]['port'] ?? null) === 443, 'a listening_sockets job keeps its listeners as its result', var_export($ls_r, true));

// kernel_module (agent 1.152.0): one named module, yes or no, counts and checked names.
$km = JobResultProcessor::sanitise_kernel_module(array('read' => true, 'module' => 'tls', 'loaded' => true, 'built_in' => false, 'available' => true,
	'holder_count' => 3, 'holders' => array('mlx5_core', 'bonding'), 'more' => 0, 'refused' => false, 'generated_at' => 1797528393,
	'modules' => array('nvidia'), 'address' => '0xffffffffc0a00000'));
check($km === array('read' => true, 'module' => 'tls', 'loaded' => true, 'built_in' => false, 'available' => true,
		'holder_count' => 3, 'holders' => array('mlx5_core', 'bonding'), 'more' => 0, 'refused' => false),
	'kernel_module keeps the module, its yes and no answers, the count and the holders, and nothing else the node adds', var_export($km, true));
$km_many = array();
for ($i = 0; $i < 30; $i++) { $km_many[] = 'drv_' . $i; }
$km_bad = JobResultProcessor::sanitise_kernel_module(array('read' => true, 'module' => 'tls', 'loaded' => 'yes', 'built_in' => 1, 'available' => 'true',
	'holder_count' => -4, 'holders' => array_merge(array('a b', '<b>x</b>', "tls\n", 7, str_repeat('m', 65)), $km_many), 'more' => 'lots', 'refused' => 'no'));
check($km_bad['loaded'] === false && $km_bad['built_in'] === false && $km_bad['available'] === false && $km_bad['refused'] === false
		&& $km_bad['holder_count'] === 'unknown' && $km_bad['more'] === 'unknown'
		&& $km_bad['holders'] === array_slice($km_many, 0, JobResultProcessor::HOST_REPORT_NEVER_LOAD_MAX_HOLDERS - 5),
	'only a real true is yes; a count that is no count is unknown; a holder that is no module name is dropped and the list is capped', var_export($km_bad, true));
check(JobResultProcessor::sanitise_kernel_module(array('read' => false, 'reason' => 'container')) === array('read' => false, 'reason' => 'container')
		&& JobResultProcessor::sanitise_kernel_module(array('read' => false, 'reason' => '<b>x</b>')) === array('read' => false, 'reason' => 'unknown')
		&& JobResultProcessor::sanitise_kernel_module(array('read' => true, 'module' => "tls\n", 'loaded' => true)) === array('read' => false)
		&& JobResultProcessor::sanitise_kernel_module(array('read' => true, 'module' => '$(id)')) === array('read' => false)
		&& JobResultProcessor::sanitise_kernel_module(array('module' => 'tls', 'loaded' => true)) === array('read' => false)
		&& JobResultProcessor::sanitise_kernel_module('tls') === array('read' => false),
	'a node that read nothing says why with one of two words; a module name that is not one, or output that is not the object, is not read');
$km_job = jrp_job($ls_node, 'kernel_module', $rl_env('kernel_module', array('read' => true, 'module' => 'af_alg', 'loaded' => true, 'built_in' => false,
	'available' => true, 'holder_count' => 1, 'holders' => array('algif_hash'), 'more' => 0, 'refused' => false, 'generated_at' => 1797528393)));
JobResultProcessor::process($km_job);
$km_job->load();
$km_r = json_decode((string)$km_job->get('mjb_result'), true);
check(($km_r['module'] ?? null) === 'af_alg' && ($km_r['holders'] ?? null) === array('algif_hash') && !array_key_exists('generated_at', $km_r),
	'a kernel_module job keeps the sanitised answer as its result', var_export($km_r, true));

check(JobResultProcessor::host_report_postgresql_sandbox('none') === 'none'
		&& JobResultProcessor::host_report_postgresql_sandbox(array('state' => 'fenced', 'reason' => 'x')) === array('state' => 'fenced')
		&& JobResultProcessor::host_report_postgresql_sandbox(array('state' => 'not_fenced', 'reason' => 'cluster <b>18/main</b>')) === array('state' => 'not_fenced', 'reason' => 'cluster b18/main/b')
		&& JobResultProcessor::host_report_postgresql_sandbox(array('state' => 'open')) === 'unknown',
	'the PostgreSQL fence line is none, fenced, not fenced with a plain reason, or unknown');

// php_sandbox_status (agent 1.155.0): fixed sets, plain text, names of a safe set, counts.
$psx_in = array('read' => true, 'action' => 'off', 'state' => 'not_fenced', 'reason' => '/etc/joinery/php-sandbox.off is <b>there</b>', 'binding' => 'any_page',
	'binding_reason' => 'x', 'off_switch' => true, 'failed' => array('release' => '0.8.800', 'reason' => 'the site "a" did not prove', 'extra' => 1), 'binding_failed' => null,
	'silent' => array('alpha', '../etc', 'bad name', 7), 'binding_silent' => 'no', 'php_started' => '1797768000',
	'refusals' => array(array('site' => 'alpha', 'count' => '3', 'line' => 'secret'), array('site' => '../x', 'count' => 1), 'no'),
	'converge' => array('rc' => '0', 'lines' => array('housekeeping: no PHP fence: <script>', 9), 'out' => 'all of it'), 'lines' => array('a log line'));
$psx = JobResultProcessor::sanitise_php_sandbox($psx_in);
check($psx === array('read' => true, 'state' => 'not_fenced', 'reason' => '/etc/joinery/php-sandbox.off is bthere/b', 'binding' => 'any_page',
		'binding_reason' => 'x', 'off_switch' => true, 'failed' => array('release' => '0.8.800', 'reason' => 'the site a did not prove'), 'binding_failed' => null,
		'silent' => array('alpha'), 'binding_silent' => array(), 'php_started' => 1797768000, 'refusals' => array(array('site' => 'alpha', 'count' => 3, 'capped' => false)), 'refusals_sites_capped' => false),
	'a PHP fence answer keeps states, plain reasons, safe names and counts, and nothing else the node adds', var_export($psx, true));
check(JobResultProcessor::sanitise_php_sandbox(array('read' => true, 'state' => 'open', 'binding' => 7))['state'] === 'unknown'
		&& JobResultProcessor::sanitise_php_sandbox(array('read' => true, 'state' => 'open', 'binding' => 7))['binding'] === 'unknown'
		&& JobResultProcessor::sanitise_php_sandbox('fenced') === array('read' => false)
		&& JobResultProcessor::sanitise_php_sandbox(array('read' => false, 'reason' => 'must run as <root>')) === array('read' => false, 'reason' => 'must run as root'),
	'a state outside the set is unknown, and an answer that is not the shape is unread');

// Asking for a fence's details changes nothing on the machine, so no host report is asked for.
$psx_node = jrp_node(array('mgn_agent_public_key' => base64_encode(random_bytes(32)), 'mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,host_report,php_sandbox_status'));
$psx_out = "=== [Step 1/1] word ===\n" . json_encode(array('api_version' => '1.0', 'data' => array('output' => json_encode($psx_in), 'output_bytes' => 1)));
JobResultProcessor::process(jrp_job($psx_node, 'php_sandbox_status', $psx_out));
check(jrp_pending_host_reports($psx_node->key) === array(), 'asking for the fence\'s details queues no host report');

// top_processes (agent 1.153.0): numbers and names of a short safe set, lists capped.
$tp_row = array('name' => 'cc1', 'user' => 'root', 'unit' => 'joinery-package-fix-auto.service', 'cpu_pct' => 90, 'rss_kb' => 240000, 'age_seconds' => 103);
$tp_in = array('read' => true, 'container' => false, 'cpus' => 1, 'load' => array(1.71, 1.68, 1.72), 'window_ms' => 3000,
	'cpu' => array('user_pct' => 80, 'system_pct' => 10, 'iowait_pct' => 3, 'steal_pct' => 2, 'idle_pct' => 5, 'guest_pct' => 9),
	'memory' => array('total_kb' => 2009856, 'available_kb' => 400000, 'swap_total_kb' => 2009084, 'swap_free_kb' => 1700000, 'cached_kb' => 1),
	'by_cpu' => array($tp_row + array('pid' => 5151, 'cmdline' => 'cc1 -quiet /home/alice/secret.c')),
	'by_memory' => array(array('name' => 'postgres', 'user' => 'postgres', 'unit' => 'postgresql@18-main.service', 'cpu_pct' => 0, 'rss_kb' => 360000, 'age_seconds' => 990)),
	'units' => array(array('unit' => 'joinery-package-fix-auto.service', 'cpu_pct' => 95, 'memory' => 1)),
	'oom' => array('read' => true, 'days' => 7, 'count' => 1, 'kills' => array(array('at' => 1797600000, 'name' => 'cc1plus', 'unit' => 'joinery-package-fix-auto.service', 'rss_kb' => 1200000, 'pid' => 5151, 'uid' => 0))),
	'generated_at' => 1797640000, 'processes' => array('everything'));
$tp = JobResultProcessor::sanitise_top_processes($tp_in);
check($tp === array('read' => true, 'container' => false, 'cpus' => 1, 'load' => array(1.71, 1.68, 1.72), 'window_ms' => 3000,
		'cpu' => array('user_pct' => 80, 'system_pct' => 10, 'iowait_pct' => 3, 'steal_pct' => 2, 'idle_pct' => 5),
		'memory' => array('total_kb' => 2009856, 'available_kb' => 400000, 'swap_total_kb' => 2009084, 'swap_free_kb' => 1700000),
		'by_cpu' => array($tp_row),
		'by_memory' => array(array('name' => 'postgres', 'user' => 'postgres', 'unit' => 'postgresql@18-main.service', 'cpu_pct' => 0, 'rss_kb' => 360000, 'age_seconds' => 990)),
		'units' => array(array('unit' => 'joinery-package-fix-auto.service', 'cpu_pct' => 95)),
		'oom' => array('read' => true, 'days' => 7, 'count' => 1, 'kills' => array(array('at' => 1797600000, 'name' => 'cc1plus', 'unit' => 'joinery-package-fix-auto.service', 'rss_kb' => 1200000)))),
	'top_processes keeps the machine, each list and the kills, and nothing else the node adds: no process number, no command line', var_export($tp, true));
$tp_many = array();
for ($i = 0; $i < 30; $i++) { $tp_many[] = array('name' => 'w' . $i, 'user' => 'uid 1001', 'unit' => '-', 'cpu_pct' => $i, 'rss_kb' => $i, 'age_seconds' => $i, 'at' => $i); }
$tp_bad = JobResultProcessor::sanitise_top_processes(array('read' => true, 'container' => 'yes', 'cpus' => -1, 'load' => array('1.7', -2, 3, 4), 'window_ms' => 'long',
	'cpu' => 'busy', 'memory' => array('total_kb' => '<b>'),
	'by_cpu' => array(array('name' => '<b>x</b>', 'user' => 'Alice Example', 'unit' => "a.service\n", 'cpu_pct' => '9', 'rss_kb' => -1, 'age_seconds' => null),
		'cc1', array('name' => str_repeat('n', 17), 'user' => 'uid abc', 'unit' => str_repeat('u', 81)), array('name' => 'a??b/0:1', 'user' => 'www-data', 'unit' => 'user@1001.service')),
	'by_memory' => $tp_many, 'units' => $tp_many, 'oom' => array('read' => true, 'days' => 7, 'count' => 99, 'kills' => $tp_many)));
check($tp_bad['container'] === false && $tp_bad['cpus'] === 'unknown' && $tp_bad['load'] === array('unknown', 'unknown', 3.0) && $tp_bad['window_ms'] === 'unknown'
		&& $tp_bad['cpu']['idle_pct'] === 'unknown' && $tp_bad['memory']['total_kb'] === 'unknown' && $tp_bad['memory']['swap_free_kb'] === 'unknown',
	'only a real true is yes; a number that is no number is unknown; a load is three numbers', var_export($tp_bad, true));
check(count($tp_bad['by_cpu']) === 3
		&& $tp_bad['by_cpu'][0] === array('name' => '?', 'user' => '?', 'unit' => '?', 'cpu_pct' => 9, 'rss_kb' => 'unknown', 'age_seconds' => 'unknown')
		&& $tp_bad['by_cpu'][1]['name'] === '?' && $tp_bad['by_cpu'][1]['user'] === '?' && $tp_bad['by_cpu'][1]['unit'] === '?'
		&& $tp_bad['by_cpu'][2]['name'] === 'a??b/0:1' && $tp_bad['by_cpu'][2]['user'] === 'www-data' && $tp_bad['by_cpu'][2]['unit'] === 'user@1001.service',
	'a name, account or unit that is not one becomes ?, never escaped, one ending in a line end among them; a row that is no object is dropped', var_export($tp_bad['by_cpu'], true));
check(count($tp_bad['by_memory']) === JobResultProcessor::TOP_PROCESSES_MAX_ROWS && count($tp_bad['units']) === JobResultProcessor::TOP_PROCESSES_MAX_UNITS
		&& count($tp_bad['oom']['kills']) === JobResultProcessor::TOP_PROCESSES_MAX_KILLS && $tp_bad['oom']['count'] === 99
		&& array_keys($tp_bad['oom']['kills'][0]) === array('at', 'name', 'unit', 'rss_kb') && array_keys($tp_bad['units'][0]) === array('unit', 'cpu_pct'),
	'each list is capped: ten processes, five units, ten kills, with the count of all kills kept');
check(JobResultProcessor::sanitise_top_processes(array('read' => false, 'reason' => 'unreadable')) === array('read' => false, 'reason' => 'unreadable')
		&& JobResultProcessor::sanitise_top_processes(array('read' => false, 'reason' => '<b>x</b>')) === array('read' => false, 'reason' => 'unknown')
		&& JobResultProcessor::sanitise_top_processes(array('by_cpu' => array($tp_row))) === array('read' => false)
		&& JobResultProcessor::sanitise_top_processes('busy') === array('read' => false)
		&& JobResultProcessor::sanitise_top_processes(array('read' => true, 'oom' => array('read' => 'yes', 'kills' => $tp_many)))['oom'] === array('read' => false)
		&& JobResultProcessor::sanitise_top_processes(array('read' => true))['by_cpu'] === array(),
	'a node that read nothing says why with one word; output that is not the object is not read; kills not read stay not read');
$tp_job = jrp_job($ls_node, 'top_processes', $rl_env('top_processes', $tp_in));
JobResultProcessor::process($tp_job);
$tp_job->load();
$tp_r = json_decode((string)$tp_job->get('mjb_result'), true);
check(($tp_r['by_cpu'][0]['name'] ?? null) === 'cc1' && ($tp_r['oom']['kills'][0]['name'] ?? null) === 'cc1plus'
		&& !array_key_exists('generated_at', $tp_r) && !array_key_exists('pid', $tp_r['by_cpu'][0]) && strpos(json_encode($tp_r), 'secret') === false,
	'a top_processes job keeps the sanitised answer as its result', var_export($tp_r, true));

// container_inventory: install.sh's and not, mounts by type and volume name.
$ci = JobResultProcessor::sanitise_container_inventory(array('engine' => 'podman', 'containers' => array(
	array('name' => 'siteone', 'install_sh' => true, 'image' => 'joinery/site:0.8.494', 'state' => 'running',
		'mounts' => array(array('type' => 'volume', 'name' => 'siteone_data'), array('type' => 'bind', 'name' => ''), array('type' => 'weird', 'name' => 'x;y')), 'run_spec' => true),
	array('name' => 'postgres', 'install_sh' => 'yes', 'image' => 'postgres:16 ; rm', 'state' => 'exited', 'mounts' => 'unknown', 'run_spec' => 1),
	array('name' => '', 'install_sh' => true),
), 'truncated' => false));
check(count($ci['containers']) === 2 && $ci['engine'] === 'podman', 'container_inventory: the engine kept, a nameless entry dropped', var_export($ci, true));
check($ci['containers'][0]['install_sh'] === true && $ci['containers'][0]['run_spec'] === true && $ci['containers'][0]['mounts'][2]['type'] === 'other'
	&& $ci['containers'][0]['mounts'][2]['name'] === 'xy', 'a site container kept as the node said; a mount type it does not know is other');
check($ci['containers'][1]['install_sh'] === false && $ci['containers'][1]['run_spec'] === false && $ci['containers'][1]['image'] === 'unknown'
	&& $ci['containers'][1]['mounts'] === 'unknown', 'only a literal true says install.sh made it; an image that is not a reference is unknown');
check(JobResultProcessor::sanitise_container_inventory(array('engine' => 'lxc', 'containers' => 'none'))['engine'] === 'unknown'
	&& JobResultProcessor::sanitise_container_inventory(array('containers' => 'none'))['containers'] === 'none'
	&& JobResultProcessor::sanitise_container_inventory(array('containers' => 'nonsense'))['containers'] === 'unknown',
	'no docker is none; anything else that is not a list is unknown');
// Packages and base_fixes (container_inventory 1.5): each base source's version or null, unknown while stopped, the base's label.
$cp = JobResultProcessor::sanitise_container_inventory(array('engine' => 'podman', 'containers' => array(
	array('name' => 'sa', 'install_sh' => true, 'image' => 'joinery-sa:latest', 'state' => 'running', 'mounts' => array(),
		'packages' => array('php8.5' => '8.5.4-0ubuntu1.6+joinery1', 'openssl' => '3.5.5-1ubuntu3.7+joinery1', 'apache2' => 'x;rm', 'postgresql-18' => null, 'extra' => '1'),
		'base_fixes' => 'openssl=3.5.5-1ubuntu3.7+joinery1,php8.5=8.5.4-0ubuntu1.6+joinery1,bad pair'),
	array('name' => 'sb', 'install_sh' => true, 'image' => 'joinery-sb:latest', 'state' => 'exited', 'mounts' => array(), 'packages' => 'unknown', 'base_fixes' => 'none'),
	array('name' => 'old', 'install_sh' => true, 'image' => 'joinery-old:latest', 'state' => 'running', 'mounts' => array()),
)));
check($cp['containers'][0]['packages'] === array('php8.5' => '8.5.4-0ubuntu1.6+joinery1', 'openssl' => '3.5.5-1ubuntu3.7+joinery1', 'apache2' => null, 'postgresql-18' => null),
	'container_inventory packages: the four base sources only, a version that is not one is null', var_export($cp['containers'][0]['packages'], true));
check($cp['containers'][0]['base_fixes'] === array('openssl' => '3.5.5-1ubuntu3.7+joinery1', 'php8.5' => '8.5.4-0ubuntu1.6+joinery1'),
	'base_fixes: the label as source => version, a malformed pair dropped', var_export($cp['containers'][0]['base_fixes'], true));
check($cp['containers'][1]['packages'] === 'unknown' && $cp['containers'][1]['base_fixes'] === 'none'
	&& $cp['containers'][2]['packages'] === null && $cp['containers'][2]['base_fixes'] === null,
	'a stopped site is unknown, a base with none says none, an older script reports neither');
// A site's sixteen volumes are all kept (B65); a container with more than 32, or more containers than 150, is a cut list.
$vols = function ($n) { $m = array(); for ($i = 1; $i <= $n; $i++) { $m[] = array('type' => 'volume', 'name' => 'siteone_v' . $i); } return $m; };
$ci16 = JobResultProcessor::sanitise_container_inventory(array('engine' => 'docker', 'truncated' => false,
	'containers' => array(array('name' => 'siteone', 'install_sh' => true, 'image' => 'joinery/site:0.8.495', 'state' => 'running', 'mounts' => $vols(16), 'run_spec' => true))));
check(count($ci16['containers'][0]['mounts']) === 16 && $ci16['truncated'] === false, 'container_inventory: a site\'s sixteen volumes all kept, nothing said cut (B65)', var_export($ci16['truncated'], true));
$ci40 = JobResultProcessor::sanitise_container_inventory(array('engine' => 'docker', 'truncated' => false,
	'containers' => array(array('name' => 'siteone', 'install_sh' => true, 'image' => 'joinery/site:0.8.495', 'state' => 'running', 'mounts' => $vols(40), 'run_spec' => true))));
$many = array(); for ($i = 1; $i <= 151; $i++) { $many[] = array('name' => 'site' . $i, 'mounts' => array()); }
$ci151 = JobResultProcessor::sanitise_container_inventory(array('engine' => 'docker', 'truncated' => false, 'containers' => $many));
check(count($ci40['containers'][0]['mounts']) === 32 && $ci40['truncated'] === true && count($ci151['containers']) === 150 && $ci151['truncated'] === true,
	'a list cut here, by mounts or by containers, says truncated though the node said not');

// spam_learning_status: counts, a time, booleans.
$sl = JobResultProcessor::sanitise_spam_learning_status(array('mailbox' => 'active', 'window_days' => 7,
	'corrections' => array('recorded' => 5, 'taught' => 3, 'pending_clear' => 1, 'pending_sealed' => 1, 'skipped_imap' => '2', 'subject' => 'Buy now'),
	'corpus' => array('tokens' => 153, 'newest_token' => '2026-10-14T05:41:03Z', 'spam_messages' => 5, 'ham_messages' => 2, 'trained' => false),
	'policy' => array('filtering_enabled' => true, 'learning_enabled' => 'yes')));
check($sl['corrections'] === array('recorded' => 5, 'taught' => 3, 'pending_clear' => 1, 'pending_sealed' => 1, 'skipped_imap' => 2),
	'spam_learning_status: the five counts and nothing else the node sent', var_export($sl, true));
check($sl['corpus']['newest_token'] === '2026-10-14T05:41:03Z' && $sl['policy'] === array('filtering_enabled' => true, 'learning_enabled' => false),
	'the newest token time kept; only a literal true switches a policy on');
check(JobResultProcessor::sanitise_spam_learning_status(array('mailbox' => 'inactive')) === array('read' => true, 'mailbox' => 'inactive')
	&& JobResultProcessor::sanitise_spam_learning_status(array('corrections' => array())) === array('read' => false),
	'mailbox inactive is said; an answer with no mailbox state is not read');

// mailbox_status: the no-domain answer is the counts plus the domain list; a
// domain answer keeps compiled ids, statuses, flags, DNS and send outcomes only.
$mbn = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7,
	'corrections' => array('recorded' => 1), 'corpus' => array(), 'policy' => array(),
	'domains' => array(array('domain' => 'Example.com', 'enabled' => true, 'protected' => 1), array('domain' => 'bad domain'), 'x')));
check($mbn['corrections']['recorded'] === 1 && $mbn['domains'] === array(array('domain' => 'example.com', 'enabled' => true, 'protected' => false)),
	'mailbox_status with no domain: the counts, and each domain held to its shape', var_export($mbn['domains'] ?? null, true));
check(!isset(JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7, 'corrections' => array(),
	'corpus' => array(), 'policy' => array()))['domains']),
	'an older agent\'s spam_learning_status answer has no domain list, and none is made up');
check(JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'domain' => 'example.com', 'refused' => 'not_a_hosted_domain'))
	=== array('read' => true, 'mailbox' => 'active', 'domain' => 'example.com', 'refused' => 'not_a_hosted_domain'),
	'a domain the site does not host comes back refused');
$mbd = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'domain' => 'example.com', 'checked_at' => '2026-11-14T17:00:00Z',
	'checks' => array(array('id' => 'domain.spf', 'status' => 'fail', 'severity' => 'required', 'label' => 'SPF <b>record</b>',
		'summary' => 'Mail to bob@example.com bounced', 'fix' => array('dns_record' => array('value' => 'v=spf1 -all')))),
	'not_asked' => array('fleet', 'shell'),
	'flags' => array('protected' => true, 'sealed_key_present' => 'yes', 'selector' => 'mailk2', 'owner_set' => true,
		'forwarding_subdomain' => 'fwd.example.com', 'owner_usr_user_id' => 12),
	'dns' => array(array('record' => 'dmarc', 'name' => '_dmarc.example.com', 'type' => 'TXT',
		'node' => array('status' => 'no_answer', 'answer' => array(), 'ttl_left' => null),
		'authoritative' => array(array('nameserver' => '192.0.2.53', 'status' => 'answer', 'answer' => array('v=DMARC1; p=reject')),
			array('nameserver' => 'not-an-ip', 'status' => 'answer', 'answer' => array('x'))),
		'verdict' => 'node_differs', 'setup_reads' => 'authoritative'),
		array('record' => 'arbitrary', 'name' => 'x.example.com')),
	'send_outcomes' => array(array('path' => 'smtp', 'outcome' => 'unsigned', 'reason' => 'key_missing', 'count' => 3,
		'last_time' => '2026-11-14T16:00:00Z', 'to' => 'bob@example.com'))));
check($mbd['checks'] === array(array('id' => 'domain.spf', 'status' => 'fail', 'severity' => 'required', 'label' => 'SPF record', 'fix' => null, 'fix_action' => null)),
	'a check row keeps id, status, severity and a plain label; never the summary, and a fix that is not a list of words is dropped whole', var_export($mbd['checks'], true));
$mbd_fix = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'domain' => 'example.com',
	'checks' => array(
		array('id' => 'domain.dkim', 'status' => 'fail', 'severity' => 'required', 'label' => 'DKIM', 'fix' => array('action', 'command', 'sudo rm', array('x'), 'text'), 'fix_action' => 'make_local_key'),
		array('id' => 'domain.mx', 'status' => 'pass', 'severity' => 'required', 'label' => 'MX', 'fix' => array('none'), 'fix_action' => 'Drop Table; x'),
		array('id' => 'domain.spf', 'status' => 'pass', 'severity' => 'required', 'label' => 'SPF', 'fix' => array('sudo rm'), 'fix_action' => null),
		array('id' => 'domain.dmarc', 'status' => 'pass', 'severity' => 'required', 'label' => 'DMARC', 'fix' => array(), 'fix_action' => null))));
check($mbd_fix['checks'][2]['fix'] === null && $mbd_fix['checks'][3]['fix'] === null, 'a list that holds none of the words, or nothing, is not said');
check($mbd_fix['checks'][0]['fix'] === array('action', 'command', 'text') && $mbd_fix['checks'][0]['fix_action'] === 'make_local_key'
	&& $mbd_fix['checks'][1]['fix'] === array('none') && $mbd_fix['checks'][1]['fix_action'] === null,
	'the fix kinds are words from the closed set and a button name is a plain word, or nothing', json_encode($mbd_fix['checks']));
check($mbd['not_asked'] === array('fleet') && $mbd['flags']['protected'] === true && $mbd['flags']['sealed_key_present'] === false
	&& $mbd['flags']['selector'] === 'mailk2' && !isset($mbd['flags']['owner_usr_user_id']),
	'not_asked from its closed set; flags literal true only, no owner id', var_export($mbd['flags'], true));
check(count($mbd['dns']) === 1 && count($mbd['dns'][0]['authoritative']) === 1 && $mbd['dns'][0]['verdict'] === 'node_differs'
	&& $mbd['dns'][0]['node']['ttl_left'] === null,
	'DNS rows from the fixed record list, nameservers that are addresses, the verdict kept', var_export($mbd['dns'], true));
check(count($mbd['send_outcomes']) === 1 && $mbd['send_outcomes'][0]['count'] === 3 && $mbd['send_outcomes'][0]['reason'] === 'key_missing'
	&& !isset($mbd['send_outcomes'][0]['to']),
	'a send outcome keeps its words and counts, never an address', var_export($mbd['send_outcomes'], true));

// mailbox_status (specs/mailbox_diagnosis_words.md WP1-WP2): each nameserver's
// reason, ms, tcp_53 and skipped_after kept only in their compiled forms; each
// domain's arrival counts as ints, unreadable as null counts.
$mbr = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'domain' => 'example.com',
	'dns' => array(array('record' => 'spf', 'name' => 'example.com', 'type' => 'TXT', 'node' => array('status' => 'answer', 'answer' => array()),
		'authoritative' => array(
			array('nameserver' => '192.0.2.1', 'status' => 'no_clean_answer', 'answer' => array(), 'reason' => 'no_reply', 'ms' => 2003, 'tcp_53' => 'open'),
			array('nameserver' => '192.0.2.2', 'status' => 'no_clean_answer', 'answer' => array(), 'reason' => 'no_reply', 'ms' => null, 'tcp_53' => 'timeout', 'skipped_after' => 'mx'),
			array('nameserver' => '192.0.2.3', 'status' => 'no_clean_answer', 'answer' => array(), 'reason' => '10.0.0.1', 'ms' => 99999, 'tcp_53' => 'wide open', 'skipped_after' => 'bob@x.com'),
			array('nameserver' => '192.0.2.4', 'status' => 'answer', 'answer' => array('v=spf1 -all'), 'reason' => null, 'ms' => 4),
			array('nameserver' => '2001:db8::5', 'status' => 'no_clean_answer', 'answer' => array(), 'reason' => 'no_reply', 'ms' => 0, 'tcp_53' => 'unreachable')),
		'verdict' => 'agree', 'setup_reads' => 'authoritative'))));
$ns = $mbr['dns'][0]['authoritative'];
check($ns[0]['reason'] === 'no_reply' && $ns[0]['ms'] === 2003 && $ns[0]['tcp_53'] === 'open' && !isset($ns[0]['skipped_after']),
	'a silent nameserver keeps its reason, ms and TCP 53', var_export($ns[0], true));
check($ns[1]['ms'] === null && $ns[1]['skipped_after'] === 'mx', 'a skipped row keeps ms null and the record it fell silent on');
check(!isset($ns[2]['reason']) && $ns[2]['ms'] === null && !isset($ns[2]['tcp_53']) && !isset($ns[2]['skipped_after']),
	'an unknown reason word, an IP-shaped reason, ms out of range, a TCP word outside the set and a skipped_after with an @ are dropped', var_export($ns[2], true));
check(!isset($ns[3]['reason']) && $ns[3]['ms'] === 4, 'a clean answer: no reason, its ms');
check($ns[4]['tcp_53'] === 'unreachable', 'TCP 53 unreachable (no route from this machine) is kept');
check(JobResultProcessor::mailbox_ns_words($ns[0]) === 'nothing came back in 2003 ms (TCP 53 open)'
	&& JobResultProcessor::mailbox_ns_words(array('status' => 'no_clean_answer', 'reason' => 'no_reply', 'ms' => 3)) === 'failed at once (3 ms)'
	&& JobResultProcessor::mailbox_ns_words(array('status' => 'no_clean_answer', 'reason' => 'no_reply', 'ms' => 0, 'tcp_53' => 'unreachable')) === 'this machine has no route to it (0 ms)'
	&& strpos(JobResultProcessor::mailbox_ns_words($ns[1]), 'not asked again') === 0
	&& JobResultProcessor::mailbox_ns_words(array('status' => 'no_clean_answer')) === 'no clean answer',
	'each nameserver reads in words; an older script\'s row reads as before');
$mba = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7, 'corrections' => array(), 'corpus' => array(), 'policy' => array(),
	'domains' => array(
		array('domain' => 'a.example', 'enabled' => true, 'protected' => false, 'mailboxes' => 1, 'mailboxes_never_received' => 1,
			'received_7d' => 0, 'last_received_time' => null, 'arrivals' => 'read', 'capped' => false, 'address' => 'admin@a.example'),
		array('domain' => 'b.example', 'enabled' => true, 'protected' => false, 'mailboxes' => 3, 'mailboxes_never_received' => -1,
			'received_7d' => '9', 'last_received_time' => '2026-11-28T11:02:33Z', 'arrivals' => 'read', 'capped' => 'yes'),
		array('domain' => 'c.example', 'enabled' => true, 'protected' => false, 'catch_all' => true, 'mailboxes' => 2, 'mailboxes_never_received' => 0,
			'received_7d' => 0, 'last_received_time' => '2026-11-28T11:02Z', 'arrivals' => 'unreadable', 'capped' => false),
		array('domain' => 'd.example', 'enabled' => true, 'protected' => false))));
list($da, $db, $dc, $dd) = $mba['domains'];
check($da === array('domain' => 'a.example', 'enabled' => true, 'protected' => false, 'catch_all' => false, 'unmatched' => null, 'mailboxes' => 1, 'mailboxes_never_received' => 1,
	'received_7d' => 0, 'last_received_time' => null, 'arrivals' => 'read', 'capped' => false),
	'arrival counts kept as ints, nothing else (no address)', var_export($da, true));
check($db['mailboxes_never_received'] === null && $db['received_7d'] === null && $db['last_received_time'] === null && $db['capped'] === false,
	'a negative count, a string count, a time not cut to the minute and a non-bool capped are dropped', var_export($db, true));
check($dc['arrivals'] === 'unreadable' && $dc['mailboxes_never_received'] === null && $dc['last_received_time'] === null,
	'unreadable: the counts are null, never a zero');
check(!isset($dd['arrivals']) && JobResultProcessor::mailbox_arrival_words($dd) === '', 'an older script\'s row reads as before');
check(strpos(JobResultProcessor::mailbox_arrival_words($da), 'no mail has reached 1 of 1') !== false
	&& strpos(JobResultProcessor::mailbox_arrival_words($dc), 'could not be read') !== false, 'the domain row in words');
check($dc['catch_all'] === true && $db['catch_all'] === false, 'catch_all kept as a literal bool');
$dcr = $dc;
$dcr['arrivals'] = 'read';
$dcr['received_7d'] = 0;
check(strpos(JobResultProcessor::mailbox_arrival_words($dcr), 'catch-all, whose mail is not counted') !== false
	&& strpos(JobResultProcessor::mailbox_arrival_words($da), 'received by its mailboxes') !== false,
	'a catch-all domain says its catch-all mail is not counted');

// mail_log_summary (WP3): every field from its compiled set.
$mls = JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24, 'covers_from' => '2026-11-27T11:30Z', 'connections' => 41,
	'covers_window' => true, 'dropped_connections' => 18, 'counts' => array('delivered' => 1, 'deferred' => -2, 'handler_refused' => '3', 'expired' => 2,
		'refused' => array('blocklist' => 12, 'relay_denied' => 6, 'spam' => 99), 'blocklist_matched' => array('client' => 7, 'helo' => '2', 'rdns' => 3)),
	'recent' => array(
		array('time' => '2026-11-28T11:02Z', 'outcome' => 'delivered', 'from_domain' => 'gmail.com', 'to_domain' => 'home.example.org', 'ip' => '209.85.0.1'),
		array('time' => '2026-11-28T10:40Z', 'outcome' => 'refused', 'reason' => 'blocklist', 'code' => '5xx', 'from_domain' => 'bob@evil.example', 'to_domain' => '[192.0.2.1]',
			'matched' => 'helo=<x>', 'client_domain' => 'mail.example[203.0.113.4]', 'helo' => 'evil-greeting.example'),
		array('time' => '2026-11-28T10:35Z', 'outcome' => 'refused', 'reason' => 'blocklist', 'code' => '5xx', 'matched' => 'client', 'client_domain' => 'smtp2go.com'),
		array('time' => '2026-11-28T10:34Z', 'outcome' => 'refused', 'reason' => 'relay_denied', 'code' => '4xx', 'matched' => 'client', 'client_domain' => 'smtp2go.com'),
		array('time' => '2026-11-28T10:30Z', 'outcome' => 'refused', 'reason' => 'spam', 'code' => '550', 'from_domain' => "b\xc3\xbcro.example", 'to_domain' => '203.0.113.9'),
		array('time' => 'yesterday', 'outcome' => 'delivered'),
		array('time' => '2026-11-28T10:20Z', 'outcome' => 'bounced')),
	'truncated' => 'no', 'queue_ids' => array('AAA111')));
check($mls['read'] === true && $mls['hours'] === 24 && $mls['covers_from'] === '2026-11-27T11:30Z' && $mls['connections'] === 41 && $mls['truncated'] === false
	&& $mls['covers_window'] === true && $mls['counts']['expired'] === 2,
	'the window, connections and truncated held to their shapes');
check($mls['counts']['deferred'] === 0 && $mls['counts']['handler_refused'] === 0 && !isset($mls['counts']['refused']['spam'])
	&& $mls['counts']['refused']['blocklist'] === 12 && $mls['counts']['refused']['other'] === 0,
	'counts: non-negative ints only, the refusal reasons from the compiled list', var_export($mls['counts'], true));
check(count($mls['recent']) === 5 && !isset($mls['recent'][0]['ip']), 'a row with a bad time or outcome is dropped; an unknown field is not kept');
check($mls['recent'][1]['matched'] === 'other' && $mls['recent'][1]['client_domain'] === null && !isset($mls['recent'][1]['helo'])
	&& $mls['recent'][2]['matched'] === 'client' && $mls['recent'][2]['client_domain'] === 'smtp2go.com'
	&& !array_key_exists('matched', $mls['recent'][3]) && !array_key_exists('client_domain', $mls['recent'][3]),
	'a blocklist row: matched from its closed set, client_domain only as a plain domain, no greeting; other reasons carry neither', var_export(array_slice($mls['recent'], 1, 3), true));
check($mls['counts']['blocklist_matched'] === array('client' => 7, 'helo' => 0, 'sender' => 0, 'other' => 0),
	'blocklist_matched: non-negative ints of the four words', var_export($mls['counts']['blocklist_matched'], true));
check($mls['recent'][1]['from_domain'] === null && $mls['recent'][1]['to_domain'] === null,
	'a from_domain with an @ and a bracketed literal are dropped');
check($mls['recent'][4]['from_domain'] === null && $mls['recent'][4]['to_domain'] === null && $mls['recent'][4]['reason'] === 'other' && $mls['recent'][4]['code'] === null,
	'a non-ASCII domain, an IP-shaped domain, an unknown reason and a bare code are dropped', var_export($mls['recent'][4], true));
check(strpos(json_encode($mls), 'AAA111') === false && strpos(json_encode($mls), '209.85') === false && strpos(json_encode($mls), '203.0.113') === false && strpos(json_encode($mls), 'evil-greeting') === false, 'no queue id, no IP and no greeting anywhere');
check(JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24, 'refused' => 'no_postfix')) === array('read' => true, 'hours' => 24, 'refused' => 'no_postfix')
	&& JobResultProcessor::sanitise_mail_log_summary(array('refused' => '<b>x</b>'))['refused'] === 'refused'
	&& JobResultProcessor::sanitise_mail_log_summary('x') === array('read' => false),
	'a refusal from its closed set; anything else is plain refused; not JSON is not read');

// problems and queue (mail_log_summary.php 1.6.0): compiled words, numbers and times; a name only in its pattern.
$mls_pq = JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24,
	'problems' => array('more' => 3, 'surprise' => 'jane@example.org', 'rows' => array(
		array('program' => 'qmgr', 'level' => 'warning', 'reason' => 'transport_unavailable', 'subject' => 'joinery', 'count' => 2,
			'first' => '2026-12-14T10:00Z', 'last' => '2026-12-14T10:05Z', 'line' => 'warning: jane@example.org'),
		array('program' => 'smtpd', 'level' => 'warning', 'reason' => 'table_lookup', 'subject' => 'virtual.db', 'count' => 1, 'first' => 'now', 'last' => '<b>'),
		array('program' => 'smtpd', 'level' => 'warning', 'reason' => 'table_lookup', 'subject' => 'jane@example.org', 'count' => 1),
		array('program' => 'qmgr', 'level' => 'warning', 'reason' => 'transport_unavailable', 'subject' => 'Jane Doe <script>', 'count' => 1),
		array('program' => 'local', 'level' => 'warning', 'reason' => 'permission_denied', 'subject' => 'jane', 'count' => 1),
		array('program' => 'jane@example.org', 'level' => 'warning', 'reason' => 'other', 'count' => 1),
		array('program' => 'smtpd', 'level' => 'loud', 'reason' => 'other', 'count' => 1),
		array('program' => 'smtpd', 'level' => 'warning', 'reason' => 'jane said so', 'count' => 1),
		array('program' => 'smtpd', 'level' => 'warning', 'reason' => 'other', 'count' => 'many'),
		'jane@example.org',
	)),
	'queue' => array('counts' => array('active' => 1, 'deferred' => 4, 'hold' => 'jane@example.org', 'jane' => 9), 'oldest' => 'under_4h',
		'deferred_reasons' => array('connection_refused' => 3, 'jane@example.org' => 1, 'other' => -4), 'truncated' => 'yes',
		'messages' => array(array('sender' => 'jane@example.org'))),
));
check(count($mls_pq['problems']['rows']) === 5 && $mls_pq['problems']['more'] === 3
	&& $mls_pq['problems']['rows'][0] === array('program' => 'qmgr', 'level' => 'warning', 'reason' => 'transport_unavailable', 'subject' => 'joinery',
		'count' => 2, 'first' => '2026-12-14T10:00Z', 'last' => '2026-12-14T10:05Z'),
	'a problem row is rebuilt from the words, the count and the times; a row of any other kind is dropped', var_export($mls_pq['problems'], true));
check($mls_pq['problems']['rows'][1]['subject'] === 'virtual.db' && $mls_pq['problems']['rows'][1]['first'] === null
	&& $mls_pq['problems']['rows'][2]['subject'] === null && $mls_pq['problems']['rows'][3]['subject'] === null && $mls_pq['problems']['rows'][4]['subject'] === null,
	'a subject is kept only in the pattern of its kind of name, and only on a reason that carries one');
check($mls_pq['queue'] === array('counts' => array('active' => 1, 'deferred' => 4, 'hold' => 0, 'incoming' => 0, 'other' => 0), 'oldest' => 'under_4h',
	'deferred_reasons' => array('configuration_error' => 0, 'connection_refused' => 3, 'connection_timed_out' => 0, 'host_not_found' => 0, 'tls_failed' => 0,
		'refused_by_receiver' => 0, 'greylisted' => 0, 'mailbox_full' => 0, 'handler_failed' => 0, 'other' => 0), 'truncated' => false),
	'the queue is a count per known queue, a band and a count per known reason', var_export($mls_pq['queue'], true));
check(strpos(json_encode($mls_pq), 'jane') === false && strpos(json_encode($mls_pq), 'script') === false, 'and nothing else a node put there is kept');
$mls_old = JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24));
check($mls_old['problems'] === null && $mls_old['queue'] === null, 'a node whose release has neither section reports neither, not empty ones');
check(JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24, 'queue' => array('counts' => array(), 'oldest' => 'jane')))['queue']['oldest'] === null,
	'an age that is not a band is no age');
$mls_script = dirname(PathHelper::getAbsolutePath('/')) . '/maintenance_scripts/sysadmin_tools/mail_log_summary.php';
if (is_file($mls_script)) {
	if (!defined('MLS_FUNCTIONS_ONLY')) { define('MLS_FUNCTIONS_ONLY', true); }
	require_once($mls_script);
	check(array_merge(MLS_PROBLEM_PROGRAMS, array('other')) === JobResultProcessor::MAIL_LOG_PROBLEM_PROGRAMS
		&& MLS_PROBLEM_LEVELS === JobResultProcessor::MAIL_LOG_PROBLEM_LEVELS
		&& MLS_PROBLEM_REASONS === array_keys(JobResultProcessor::MAIL_LOG_PROBLEM_REASONS)
		&& MLS_QUEUES === JobResultProcessor::MAIL_LOG_QUEUES
		&& MLS_QUEUE_AGE_BANDS === array_keys(JobResultProcessor::MAIL_LOG_QUEUE_AGE_BANDS)
		&& MLS_QUEUE_REASONS === array_keys(JobResultProcessor::MAIL_LOG_QUEUE_REASONS)
		&& MLS_PROBLEM_MAX_ROWS === JobResultProcessor::MAIL_LOG_PROBLEM_MAX_ROWS,
		'the lists this side holds a node to are the lists the node\'s script compiles');
}

// mailbox_status: what a domain does with mail for an address nobody created.
$um = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7, 'corrections' => array(), 'corpus' => array(), 'policy' => array(),
	'domains' => array(
		array('domain' => 'a.example', 'enabled' => true, 'protected' => false, 'unmatched' => 'refuse', 'catch_all' => false, 'mailboxes' => 1,
			'mailboxes_never_received' => 0, 'received_7d' => 0, 'last_received_time' => null, 'arrivals' => 'read', 'capped' => false),
		array('domain' => 'b.example', 'enabled' => true, 'protected' => false, 'unmatched' => 'forward to bob@x.example', 'catch_all' => true, 'mailboxes' => 1,
			'mailboxes_never_received' => 0, 'received_7d' => 0, 'last_received_time' => null, 'arrivals' => 'read', 'capped' => false),
		array('domain' => 'c.example', 'enabled' => true, 'protected' => false, 'unmatched' => 'store', 'catch_all' => true, 'mailboxes' => 1,
			'mailboxes_never_received' => 0, 'received_7d' => 0, 'last_received_time' => null, 'arrivals' => 'read', 'capped' => false))))['domains'];
check($um[0]['unmatched'] === 'refuse' && $um[1]['unmatched'] === null && $um[2]['unmatched'] === 'store', 'unmatched: one of five words, anything else dropped', var_export(array_column($um, 'unmatched'), true));
check(strpos(JobResultProcessor::mailbox_arrival_words($um[0]), 'mail for any other address is refused') !== false
	&& strpos(JobResultProcessor::mailbox_arrival_words($um[1]), 'catch-all, whose mail is not counted') !== false
	&& strpos(JobResultProcessor::mailbox_arrival_words($um[2]), 'mail for any other address is kept and is not counted') !== false,
	'the word in words; a row without one reads as before');
check(array_keys(JobResultProcessor::MAILBOX_UNMATCHED_WORDS) === JobResultProcessor::MAILBOX_UNMATCHED, 'every unmatched word has its sentence');
if (class_exists('InboundEmailDomain')) {
	check(JobResultProcessor::MAILBOX_UNMATCHED === array(InboundEmailDomain::UNMATCHED_STORE, InboundEmailDomain::UNMATCHED_FORWARD, InboundEmailDomain::UNMATCHED_FORWARD_UNCONFIRMED,
		InboundEmailDomain::UNMATCHED_REFUSE, InboundEmailDomain::UNMATCHED_DROP), 'the plane\'s words are the site\'s (InboundEmailDomain::unmatched_policy())');
}

// mail_log_summary own_mail: counts, ten rows at most, a role only from the list and only here.
$own_rows = array();
for ($i = 0; $i < 12; $i++) {
	$own_rows[] = array('time' => '2026-12-08T17:' . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . 'Z', 'outcome' => 'handler_refused', 'notice' => false,
		'from_role' => 'root', 'to_role' => 'root', 'to_domain' => 'home.example.org');
}
$own_rows[1] = array('time' => '2026-12-08T17:01Z', 'outcome' => 'handler_refused', 'notice' => 'yes', 'from_role' => 'bob.smith', 'to_role' => 'root@home.example.org',
	'to_domain' => 'bob@evil.example', 'to' => 'bob@home.example.org');
$own_rows[2] = array('time' => '2026-12-08T17:02Z', 'outcome' => 'forwarded', 'to_role' => 'root');
$own_rows[3] = array('time' => '2026-12-08T17:03Z', 'outcome' => 'sent_out', 'notice' => true, 'from_role' => 'abuse', 'to_role' => 'security', 'to_domain' => null);
$mlo = JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24, 'counts' => array(),
	'recent' => array(array('time' => '2026-12-08T17:00Z', 'outcome' => 'refused', 'reason' => 'unknown_recipient', 'code' => '5xx', 'from_domain' => 'gmail.com',
		'to_domain' => 'home.example.org', 'to_role' => 'root', 'from_role' => 'root')),
	'mail_log_from' => '2026-12-08T17:00Z bob',
	'own_mail' => array('submitted' => 3, 'site_submitted' => '4', 'other_submitted' => -1, 'who' => 'bob', 'loopback_submitted' => 6,
		'site_counts' => array('delivered' => 2, 'who' => 'bob', 'expired' => -3),
		'loopback_counts' => array('handler_refused' => 1, 'sent_out' => 5, 'to' => 'bob@x.example', 'delivered' => 'many'),
		'counts' => array('handler_refused' => 2, 'sent_out' => '1', 'forwarded' => 9), 'recent' => $own_rows)));
$mo = $mlo['own_mail'];
check(!array_key_exists('to_role', $mlo['recent'][0]) && !array_key_exists('from_role', $mlo['recent'][0]), 'a role on a row about mail from outside is dropped');
check($mo['submitted'] === 3 && $mo['site_submitted'] === 0 && $mo['other_submitted'] === 0 && !isset($mo['who'])
	&& $mo['counts'] === array('delivered' => 0, 'handler_refused' => 2, 'deferred' => 0, 'expired' => 0, 'sent_out' => 0, 'refused_out' => 0, 'machine_mailbox' => 0),
	'own_mail counts: non-negative ints of the compiled outcomes, nothing else', var_export($mo, true));
check($mo['site_counts']['delivered'] === 2 && array_sum($mo['site_counts']) === 2 && count($mo['site_counts']) === 7, 'site_counts: the compiled outcomes as non-negative ints');
check($mo['loopback_submitted'] === 6 && $mlo['mail_log_from'] === null
	&& $mo['loopback_counts'] === array('delivered' => 0, 'handler_refused' => 1, 'deferred' => 0, 'expired' => 0, 'sent_out' => 5, 'refused_out' => 0, 'machine_mailbox' => 0),
	'loopback mail: numbers of the compiled outcomes only; a mail_log_from that is not a minute time is dropped', var_export($mo, true));
$older = JobResultProcessor::sanitise_mail_log_summary(array('read' => true, 'hours' => 24, 'mail_log_from' => '2026-12-08T17:00Z', 'own_mail' => array('submitted' => 1)));
check($older['mail_log_from'] === '2026-12-08T17:00Z' && $older['own_mail']['loopback_submitted'] === 0 && array_sum($older['own_mail']['loopback_counts']) === 0,
	'a minute time is kept; a node that sends no loopback counts reads as zeros');
check(count($mo['recent']) === 9, 'ten rows read at most, and one with an unknown outcome dropped', (string)count($mo['recent']));
check($mo['recent'][1] === array('time' => '2026-12-08T17:01Z', 'outcome' => 'handler_refused', 'notice' => false, 'from_role' => null, 'to_role' => null, 'to_domain' => null),
	'a name off the list, a role holding an @, a domain holding an @ and an unknown field are dropped', var_export($mo['recent'][1], true));
check($mo['recent'][2]['from_role'] === null && $mo['recent'][2]['to_role'] === null && $mo['recent'][2]['notice'] === true,
	'abuse and security are not on the list', var_export($mo['recent'][2], true));
check(strpos(json_encode($mlo), 'bob') === false && strpos(json_encode($mlo), '@') === false, 'no name and no address anywhere');
check(JobResultProcessor::sanitise_mail_log_summary(array('hours' => 24, 'counts' => array()))['own_mail'] === null, 'a node whose script sends no own_mail: null, and the page says nothing');
$mls_script = dirname(PathHelper::getIncludePath('includes/PathHelper.php'), 3) . '/maintenance_scripts/sysadmin_tools/mail_log_summary.php';
if (is_file($mls_script)) {
	$src = (string)file_get_contents($mls_script);
	check(preg_match('/const MLS_ROLES = array\(([^)]*)\);/', $src, $rm) === 1
		&& array_map(function ($w) { return trim($w, " '"); }, explode(',', $rm[1])) === JobResultProcessor::MAIL_LOG_ROLES,
		'the plane\'s role list is the node script\'s (MLS_ROLES)');
	check(preg_match('/const MLS_OWN_OUTCOMES = array\(([^)]*)\);/', $src, $om2) === 1
		&& array_map(function ($w) { return trim($w, " '"); }, explode(',', $om2[1])) === JobResultProcessor::MAIL_LOG_OWN_OUTCOMES,
		'and its outcome list (MLS_OWN_OUTCOMES)');
}

// mail_test_send: sent with its token, or a refusal from the closed set.
$mt = JobResultProcessor::sanitise_mail_test_send(array('domain' => 'example.com', 'sent' => true, 'token' => '0123456789abcdef',
	'from' => 'joinery-mail-check@example.com', 'to' => 'test@dev.getjoinery.com', 'subject' => "Joinery mail check 0123456789abcdef\r\nBcc: x",
	'transport' => 'smtp', 'sent_at' => '2026-11-14T17:00:00Z', 'extra' => 'dropped'));
check($mt['sent'] === true && $mt['token'] === '0123456789abcdef' && strpos($mt['subject'], "\n") === false && !isset($mt['extra']),
	'a sent test keeps its token and a subject with no line breaks', var_export($mt, true));
$mtr = JobResultProcessor::sanitise_mail_test_send(array('domain' => 'example.com', 'sent' => false, 'refused' => 'too_soon', 'retry_after_seconds' => 120));
check($mtr['refused'] === 'too_soon' && $mtr['retry_after_seconds'] === 120, 'a refusal keeps its word and when to try again');
check(JobResultProcessor::sanitise_mail_test_send(array('domain' => 'example.com', 'refused' => 'rm -rf'))['refused'] === 'refused'
	&& JobResultProcessor::sanitise_mail_test_send(array('sent' => true)) === array('read' => false),
	'a refusal outside the set is plain refused; no domain is not read');

// A script word's answer behind the lines its PHP logged to stderr.
check(JobResultProcessor::script_json_text("PHP message: SmtpProvider: error occurred {x}\nanother line\n{\"domain\":\"example.com\",\"sent\":false}\n")
	=== array('domain' => 'example.com', 'sent' => false), 'the last JSON line is the answer when logged lines come first');
check(JobResultProcessor::script_json_text('{"a":1}') === array('a' => 1) && JobResultProcessor::script_json_text("no json here") === null
	&& JobResultProcessor::script_json_text('') === null, 'a whole-JSON answer still reads; no JSON is no answer');

// relay_status: versions, times, counts, booleans and short words; nothing else.
$rs_in = array('mailbox' => 'active', 'relay' => 'active', 'relays_enabled' => 1, 'relay_id' => 4, 'route' => 'cloud',
	'name' => 'relay1.example.com', 'transport_public_key' => 'AAAA',
	'version' => array('running' => '3.16', 'shipped' => '3.16', 'standing' => 'current', 'seals_for_browsers' => true, 'seals_post_quantum' => 'yes'),
	'health' => array('state' => 'ok', 'reason' => '', 'failure' => 'Bad <b>', 'queue' => null, 'sole_tenant' => true, 'checked_time' => '2026-11-01 13:50:02', 'detail' => 'mail.example.com said hi'),
	'last_test' => array('tested_time' => '2026-11-01 13:50:02', 'probe_state' => 'passed', 'probe_time' => 'yesterday'),
	'map' => array('version' => 41, 'last_push_time' => '2026-11-01 13:51:00', 'last_attempt_time' => '2026-11-01 16:25:00',
		'last_attempt_result' => 'skipped', 'last_attempt_reason' => 'Unchanged <b>'),
	'pickup' => array('last_pull_time' => '2026-11-01 13:54:00', 'last_drained_time' => '2026-11-01 13:54:00', 'held' => '0', 'alarm_time' => ''),
	'transport_key' => array('kind' => 'xwing', 'generation' => 2, 'retired_kept' => true, 'replaced_time' => '2026-11-01 13:51:00', 'public' => 'AAAA'),
	'inbound' => array('last_hour' => 3, 'last_day' => 40, 'newest_time' => '2026-11-01 13:54:01'));
$rs = JobResultProcessor::sanitise_relay_status($rs_in);
$rs_json = json_encode($rs);
check(strpos($rs_json, 'example.com') === false && strpos($rs_json, 'AAAA') === false && strpos($rs_json, 'said hi') === false,
	'relay_status: no name, host, key or free text crosses, whatever the node sent', $rs_json);
check($rs['version']['running'] === '3.16' && $rs['version']['seals_post_quantum'] === false && $rs['health']['failure'] === ''
	&& $rs['health']['queue'] === 'unknown' && $rs['last_test']['probe_time'] === '' && $rs['pickup']['held'] === 0,
	'each field held to its shape: only a literal true, a time that is a time, a word that is a word', $rs_json);
check($rs['map']['last_attempt_result'] === 'skipped' && $rs['map']['last_attempt_reason'] === ''
	&& $rs['map']['last_attempt_time'] === '2026-11-01 16:25:00', 'the last map check: a reason that is not a code is dropped', $rs_json);
check($rs['transport_key'] === array('kind' => 'xwing', 'generation' => 2)
	&& $rs['inbound'] === array('last_hour' => 3, 'last_day' => 40, 'newest_time' => '2026-11-01 13:54:01'),
	'the transport key\'s kind and generation, and the mail counts, kept', $rs_json);
$rs_none = JobResultProcessor::sanitise_relay_status(array('mailbox' => 'active', 'relay' => 'none', 'relays_enabled' => 0,
	'inbound' => array('last_hour' => 0, 'last_day' => 0, 'newest_time' => ''), 'version' => array('running' => '3.16')));
check($rs_none['relay'] === 'none' && !isset($rs_none['version']), 'no relay: the mail counts, and no relay fields', json_encode($rs_none));
check(JobResultProcessor::sanitise_relay_status(array('mailbox' => 'inactive')) === array('read' => true, 'mailbox' => 'inactive')
	&& JobResultProcessor::sanitise_relay_status('ERROR') === array('read' => false),
	'mailbox inactive is said; anything else is not read');

// host_report 1.23: the data root script and the boot id.
$drs = JobResultProcessor::host_report_data_root_script(array('installed_version' => '1.21', 'release_version' => '1.22', 'consumers' => array(
	array('unit' => 'postgresql.service', 'drop_in' => true, 'installed' => true),
	array('unit' => 'podman-restart.service', 'drop_in' => true, 'installed' => false),
	array('unit' => 'evil', 'drop_in' => true, 'installed' => true))));
check($drs['installed_version'] === '1.21' && $drs['release_version'] === '1.22' && count($drs['consumers']) === 2,
	'data_root_script: both versions, and only units that are services', var_export($drs, true));
// The data root's own mount point underneath it (host_report 1.61).
$drs_words = array();
foreach (array('locked', 'mode-only', 'holds-files', 'failed', 'unreachable', 'none', 'locked; rm -rf /', 7, null) as $drs_w) {
	$drs_words[] = JobResultProcessor::host_report_data_root_script(array('mountpoint' => $drs_w))['mountpoint'];
}
check($drs_words === array('locked', 'mode-only', 'holds-files', 'failed', 'unreachable', 'none', 'unknown', 'unknown', 'unknown')
	&& $drs['mountpoint'] === 'unknown',
	'data_root_script.mountpoint: one of six words, anything else and an older report unknown', json_encode($drs_words));
check(JobResultProcessor::host_report_data_root_script(array('installed_version' => 'none', 'release_version' => '1.x; rm'))['release_version'] === 'unknown'
	&& JobResultProcessor::host_report_data_root_script('none') === 'none',
	'a version that is not a version is unknown; no data root is none');
check(JobResultProcessor::boot_id('c42ff0bb-667f-4a49-ac78-e96690792931') === 'c42ff0bb-667f-4a49-ac78-e96690792931'
	&& JobResultProcessor::boot_id('nope') === 'unknown', 'a boot id is a UUID or unknown');
$s23 = JobResultProcessor::sanitise_host_report(array('boot_id' => 'c42ff0bb-667f-4a49-ac78-e96690792931', 'data_root_script' => 'none'));
check($s23['boot_id'] === 'c42ff0bb-667f-4a49-ac78-e96690792931' && $s23['data_root_script'] === 'none'
	&& JobResultProcessor::sanitise_host_report(array())['boot_id'] === null,
	'the host report keeps both keys; an older node\'s report has neither (null, not reported)');

// reboot_machine: the boot id before, and the next host report's new one says it came back.
$rb_node = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x52", 32))));
$boot_a = '11111111-2222-4333-8444-555555555555';
$boot_b = '66666666-7777-4888-9999-aaaaaaaaaaaa';
$rb_job = jrp_job($rb_node, 'reboot_machine', $rl_env('reboot_machine', array('scheduled' => true, 'already_scheduled' => false,
	'in_seconds' => 20, 'boot_id_before' => $boot_a, 'refused' => '', 'reason' => '')));
JobResultProcessor::process($rb_job);
$rb_job->load();
$rb_r = json_decode((string)$rb_job->get('mjb_result'), true);
check(!empty($rb_r['scheduled']) && $rb_r['boot_id_before'] === $boot_a && $rb_r['came_back_at'] === null,
	'a scheduled reboot keeps the boot id it was asked from, not yet back', var_export($rb_r, true));
check(JobResultProcessor::reboot_awaited($rb_node), 'the plane awaits it: the uptime pass asks for host reports more often');
$rb_report = function ($boot) use ($rb_node, $rl_env) {
	$job = jrp_job($rb_node, 'host_report', $rl_env('host_report', array('boot_id' => $boot, 'generated_at' => time())));
	JobResultProcessor::process($job);
};
$rb_report($boot_a);
check(JobResultProcessor::reboot_awaited($rb_node), 'a report with the same boot id (taken before the reboot) is not the machine coming back');
$rb_report('unknown');
check(JobResultProcessor::reboot_awaited($rb_node), 'nor is a report that cannot say its boot id');
$rb_report($boot_b);
check(!JobResultProcessor::reboot_awaited($rb_node), 'a new boot id is the reboot seen to have happened');
$rb_last = JobResultProcessor::last_reboot($rb_node);
check(!empty($rb_last['came_back_at']) && (int)$rb_last['job']->key === (int)$rb_job->key,
	'the reboot job says when it came back', var_export($rb_last['came_back_at'] ?? null, true));

$rb_refused = jrp_job($rb_node, 'reboot_machine', $rl_env('reboot_machine', array('scheduled' => false, 'already_scheduled' => false,
	'in_seconds' => 20, 'boot_id_before' => $boot_b, 'refused' => 'no_escrow', 'reason' => 'the data root is encrypted and names no escrow holder')));
JobResultProcessor::process($rb_refused);
$rb_refused->load();
$rr = json_decode((string)$rb_refused->get('mjb_result'), true);
check(empty($rr['scheduled']) && $rr['refused'] === 'no_escrow' && !JobResultProcessor::reboot_awaited($rb_node),
	'a refused reboot is not scheduled and nothing is awaited', var_export($rr, true));
check(JobResultProcessor::sanitise_reboot_machine(array('scheduled' => true, 'refused' => 'container'))['scheduled'] === false,
	'a result that both schedules and refuses reads as refused');

section('site_state_report (agent 1.86.0): the records are kept, and a value only on a plain record');

$ss_entry = function ($name, $extra = array()) {
	return array_merge(array('name' => $name, 'kind' => 'file', 'bytes' => 12, 'mode' => '0600', 'root_owned' => true,
		'modified' => '2026-10-21T01:12:15Z'), $extra);
};
$ss = JobResultProcessor::sanitise_site_state_report(array(
	'sites_dir' => '/etc/joinery/sites', 'exists' => true, 'truncated' => false,
	'reading'   => array('site' => 'src3', 'reason' => 'copy', 'copy_of' => 37),
	'sites'     => array(array('site' => 'src3', 'entries' => array(
		$ss_entry('state', array('value' => 'quiet copy')),
		$ss_entry('copy_of', array('value' => '37')),
		$ss_entry('look_secret', array('value' => 'a1b2c3d4e5f6')),
		$ss_entry('forward', array('value' => '<script>alert(1)</script>')),
		$ss_entry('held', array('kind' => 'dir', 'bytes' => 4096, 'mode' => '0755')),
		$ss_entry('held/state', array('value' => 'not a top-level record')),
		$ss_entry("bad\x01name", array('kind' => 'fifo', 'mode' => 'rwx', 'modified' => 'yesterday', 'root_owned' => 'yes')),
		array('name' => 'vouched', 'error' => 'permission denied'),
		'not a row',
	))),
));
$ss_rows = array();
foreach ($ss['sites'][0]['entries'] as $e) { $ss_rows[$e['name']] = $e; }
check($ss['read'] === true && $ss['exists'] === true && $ss['reading'] === array('site' => 'src3', 'reason' => 'copy', 'copy_of' => 37)
	&& count($ss['sites'][0]['entries']) === 8,
	'site_state_report: the reading and eight records kept; a row that is not an object dropped', var_export($ss, true));
check(($ss_rows['state']['value'] ?? null) === 'quiet copy' && ($ss_rows['copy_of']['value'] ?? null) === '37',
	'the state line and copy_of keep their values');
check(!array_key_exists('value', $ss_rows['look_secret']) && ($ss_rows['look_secret']['bytes'] ?? null) === 12,
	'a value sent on the look secret is dropped; the record is still named and sized');
check(!array_key_exists('value', $ss_rows['forward']) && !array_key_exists('value', $ss_rows['held/state']),
	'a value that is not plain text, and one on a nested record, are dropped');
check(!array_key_exists('bytes', $ss_rows['held']) && $ss_rows['held']['kind'] === 'dir',
	'a directory carries no size');
check(isset($ss_rows['badname']) && $ss_rows['badname']['kind'] === 'other' && $ss_rows['badname']['mode'] === ''
	&& $ss_rows['badname']['modified'] === '' && !array_key_exists('root_owned', $ss_rows['badname']),
	'a control byte is stripped from a name; an unknown kind, a bad mode, a bad time and a non-boolean owner are not kept',
	var_export($ss_rows['badname'] ?? null, true));
check(($ss_rows['vouched']['error'] ?? null) === 'permission denied' && count($ss_rows['vouched']) === 2,
	'a record the node could not read keeps its name and the reason only');

$ss_big = JobResultProcessor::sanitise_site_state_report(array('exists' => true, 'truncated' => false,
	'reading' => array('site' => 'x', 'reason' => 'gone', 'copy_of' => -4),
	'sites' => array_merge(array(array('site' => 'many', 'entries' => array_fill(0, 70, $ss_entry('history')))),
		array_fill(0, 120, array('site' => 's', 'entries' => array())))));
check($ss_big['truncated'] === true && count($ss_big['sites']) === 100 && count($ss_big['sites'][0]['entries']) === 64,
	'past 100 sites or 64 records the result is cut and says so, though the node said it was not');
check($ss_big['reading']['reason'] === 'unknown' && $ss_big['reading']['copy_of'] === 0,
	'a reading the word never gives is unknown, and a copy_of that is not a node id is none');
check(JobResultProcessor::sanitise_site_state_report(null) === array('read' => false)
	&& JobResultProcessor::sanitise_site_state_report(array('sites' => 'all')) === array('read' => false),
	'output that is not the report is not read');
check(!array_key_exists('reading', JobResultProcessor::sanitise_site_state_report(array('exists' => false, 'sites' => array()))),
	'a machine with no site gives no reading, and none is made up');

// End to end: the Go word answers in the envelope itself, no transcript around it.
$ss_node = jrp_node(array('mgn_agent_public_key' => base64_encode(str_repeat("\x52", 32))));
$ss_job = jrp_job($ss_node, 'site_state_report', json_encode(array('api_version' => '1.0', 'data' => array(
	'exists' => true, 'reading' => array('copy_of' => 0, 'reason' => '', 'site' => 'src3'), 'sites' => array(),
	'sites_dir' => '/etc/joinery/sites', 'truncated' => false))));
JobResultProcessor::process($ss_job);
$ss_job->load();
$ss_r = json_decode((string)$ss_job->get('mjb_result'), true);
check(($ss_r['read'] ?? null) === true && ($ss_r['reading']['site'] ?? null) === 'src3' && $ss_r['sites'] === array(),
	'a site_state_report job keeps its report as its result, which the job page renders', var_export($ss_r, true));
check(in_array('site_state_report', JobResultProcessor::processable_types(), true), 'site_state_report is a type this processor knows');

section('net_health and web_workers (agent 1.93.0, specs/slow_request_diagnosis_words.md)');

$nh = JobResultProcessor::sanitise_net_health(array(
	'counters' => array(
		'listen_overflows' => array('total' => 114, 'per_interval' => 14),
		'retrans_segs'     => array('total' => 1030, 'per_interval' => 30),
		'made_up'          => array('total' => 1, 'per_interval' => 1),
		'rx_dropped'       => array('total' => -3, 'per_interval' => 1),
	),
	'conntrack' => array('count' => 190, 'max' => 200),
	'web_connections' => array('estab' => 2, 'time-wait' => 1, '<script>' => 5),
	'listen_queues' => array(array('address' => '*', 'port' => 443, 'queued' => 300, 'limit' => 511), array('address' => '*', 'port' => 22, 'queued' => 0, 'limit' => 128)),
	'interval_seconds' => 10, 'uptime_seconds' => 99,
));
check(array_keys($nh['counters']) === array('listen_overflows', 'retrans_segs'),
	'only the counters the node names, each a whole number: an unknown name and a negative are dropped', var_export($nh['counters'], true));
check($nh['conntrack'] === array('count' => 190, 'max' => 200, 'percent' => 95), 'the connection table with its percent worked out here');
check($nh['web_connections'] === array('estab' => 2, 'time-wait' => 1), 'connection states are short words; anything else is dropped');
check(count($nh['listen_queues']) === 1 && $nh['listen_queues'][0]['port'] === 443, 'only the two web ports\' listeners');
check(strpos($nh['verdict'], 'Dropping in the last 10 s') === 0 && strpos($nh['verdict'], '14 new connections dropped: accept queue full') !== false
	&& strpos($nh['verdict'], 'connection table 95% full') !== false && strpos($nh['verdict'], 'port 443 has 300 of 511') !== false,
	'the verdict names each drop, a nearly full table and a filling queue', $nh['verdict']);
check(strpos($nh['verdict'], 'segments sent again') === false, 'retransmissions are shown, not called drops');
$nh_ok = JobResultProcessor::sanitise_net_health(array('counters' => array('listen_overflows' => array('total' => 5, 'per_interval' => 0)),
	'conntrack' => 'absent', 'web_connections' => 'unknown', 'listen_queues' => array(), 'interval_seconds' => 10));
check($nh_ok['verdict'] === 'No packets or connections dropped in the last 10 s.', 'a quiet machine says so', $nh_ok['verdict']);
check(JobResultProcessor::sanitise_net_health(array('refused' => 'container'))['verdict'] ?? '' ,
	'a container refusal carries its own verdict');
check(JobResultProcessor::sanitise_net_health('nonsense') === array('read' => false), 'an answer that is not an object is not read');

// net_health 1.1: the table's limits and the open connections beside it (demona, 2026-11-29).
$nh_full = JobResultProcessor::sanitise_net_health(array('counters' => array(),
	'conntrack' => array('count' => 7680, 'max' => 7680, 'limits' => array('buckets' => 7680, 'tcp_established_seconds' => 432000, 'made_up' => 5, 'udp_seconds' => '30'),
		'tcp_open' => 40, 'udp_sockets' => 20, 'beyond_sockets' => 7620),
	'web_connections' => array(), 'listen_queues' => array(), 'interval_seconds' => 10));
check(($nh_full['conntrack']['limits'] ?? null) === array('buckets' => 7680, 'tcp_established_seconds' => 432000)
	&& $nh_full['conntrack']['beyond_sockets'] === 7620 && $nh_full['conntrack']['tcp_open'] === 40,
	'the limits the node names, as whole numbers only, and the open connections beside the table', var_export($nh_full['conntrack'], true));
check(strpos($nh_full['verdict'], '7620 of its 7680 entries with no open connection here') !== false
	&& strpos($nh_full['verdict'], 'an idle open connection is kept 5 days') !== false,
	'a full table of leftovers says so, and how long the kernel keeps them', $nh_full['verdict']);
check(strpos($nh_full['verdict'], 'hash buckets') === false, 'as many buckets as entries: no hash line');
$nh_hash = JobResultProcessor::sanitise_net_health(array('counters' => array(),
	'conntrack' => array('count' => 64000, 'max' => 65536, 'limits' => array('buckets' => 7680)),
	'web_connections' => array(), 'listen_queues' => array(), 'interval_seconds' => 10));
check(strpos($nh_hash['verdict'], '65536 entries share 7680 hash buckets') !== false, 'a table over 8 times its buckets says each lookup is slow', $nh_hash['verdict']);
$nh_busy = JobResultProcessor::sanitise_net_health(array('counters' => array(),
	'conntrack' => array('count' => 950, 'max' => 1000, 'limits' => array('tcp_established_seconds' => 21600), 'tcp_open' => 900, 'udp_sockets' => 10, 'beyond_sockets' => 40),
	'web_connections' => array(), 'listen_queues' => array(), 'interval_seconds' => 10));
check(strpos($nh_busy['verdict'], 'connection table 95% full') !== false && strpos($nh_busy['verdict'], 'no open connection') === false
	&& strpos($nh_busy['verdict'], 'days') === false, 'a table full of live connections is not called leftovers', $nh_busy['verdict']);

section('host_report conntrack (host_report 1.47)');
check(JobResultProcessor::sanitise_host_report(array('conntrack' => array('count' => 7680, 'max' => 7680)))['conntrack']
	=== array('count' => 7680, 'max' => 7680, 'percent' => 100), 'the table\'s fill, its percent worked out here');
check(JobResultProcessor::sanitise_host_report(array('conntrack' => array('count' => 10, 'max' => 100, 'buckets' => 25, 'tcp_established_seconds' => 21600, 'tcp_loose' => 1, 'tcp_loose_x' => 5, 'buckets_s' => '7')))['conntrack']
	=== array('count' => 10, 'max' => 100, 'percent' => 10, 'buckets' => 25, 'tcp_established_seconds' => 21600, 'tcp_loose' => 1),
	'what the converger holds, as whole numbers, and nothing else');
check(JobResultProcessor::sanitise_host_report(array('conntrack' => 'absent'))['conntrack'] === 'absent', 'no table: absent');
check(JobResultProcessor::sanitise_host_report(array('conntrack' => array('count' => '5', 'max' => 0)))['conntrack'] === 'unknown', 'any other shape: unknown');
check(JobResultProcessor::sanitise_host_report(array())['conntrack'] === null, 'an older node: null');

// vault_unlocker_counts (agent 1.150.4): whole numbers under known names.
$vc_in = array(
	'vaults' => array('account' => 40, 'root' => 12, 'content' => 15, 'content_scopes' => 2, 'held_by_server' => 40, 'held_by_client' => 27,
		'held_by_other' => 0, 'accounts' => 41, 'scope_names' => array('mail', 'drive')),
	'unlock_rows' => array('passkey' => array('live' => 30, 'retired' => 4, 'label' => 'my phone'), 'recovery' => array('live' => 200, 'retired' => 50, 'live_used' => 7),
		'passphrase' => array('live' => 3, 'retired' => '9; x'), 'root' => array('live' => 15, 'retired' => 1), 'app' => array('live' => 8, 'retired' => 6), 'other' => 0, 'reserved' => 2),
	'passphrase_root_with_content' => 6, 'retired_passphrase_unscrubbed' => 5, 'user_ids' => array(7, 9));
$vc = JobResultProcessor::sanitise_vault_unlocker_counts($vc_in);
check($vc['read'] === true && $vc['vaults']['content_scopes'] === 2 && $vc['unlock_rows']['recovery'] === array('live' => 200, 'retired' => 50, 'live_used' => 7)
	&& $vc['unlock_rows']['passphrase'] === array('live' => 3, 'retired' => null)
	&& $vc['unlock_rows']['app'] === array('live' => 8, 'retired' => 6)
	&& !isset($vc['user_ids']) && !isset($vc['vaults']['scope_names']) && !isset($vc['unlock_rows']['passkey']['label'])
	&& strpos(json_encode($vc), 'phone') === false && strpos(json_encode($vc), 'mail') === false,
	'vault counts: whole numbers under known names; a name, a label or an id list does not pass', json_encode($vc));
check($vc['verdict'] === '6 accounts hold browser-held content under a vault a passphrase still opens; 5 removed passphrases still hold a wrapped secret.',
	'the first line says what needs doing', $vc['verdict']);
unset($vc_in['unlock_rows']['app']);
check(JobResultProcessor::sanitise_vault_unlocker_counts($vc_in)['unlock_rows']['app'] === array('live' => null, 'retired' => null),
	'an agent that does not count phone apps reads as not known, never as none');
$vc_in['passphrase_root_with_content'] = 0; $vc_in['retired_passphrase_unscrubbed'] = 0;
check(strpos(JobResultProcessor::sanitise_vault_unlocker_counts($vc_in)['verdict'], 'No account holds') === 0, 'nothing to do says so');
$vc_in['passphrase_root_with_content'] = 1; $vc_in['retired_passphrase_unscrubbed'] = 1;
check(JobResultProcessor::sanitise_vault_unlocker_counts($vc_in)['verdict'] === '1 account holds browser-held content under a vault a passphrase still opens; 1 removed passphrase still holds a wrapped secret.',
	'one of each reads as one');
unset($vc_in['retired_passphrase_unscrubbed']);
check(JobResultProcessor::sanitise_vault_unlocker_counts($vc_in)['verdict'] === 'The counts were not all read.'
	&& JobResultProcessor::sanitise_vault_unlocker_counts(array('vaults' => 'x')) === array('read' => false),
	'a missing count is not read as zero, and an answer with no counts is not read');
$ww = JobResultProcessor::sanitise_web_workers(array(
	'site' => 'mysite.example<b>',
	'apache' => array('busy' => 7, 'idle' => 0, 'slots' => 10, 'scoreboard' => array('writing' => 2, 'bogus' => 9)),
	'fpm' => array('pool' => 'www', 'process_manager' => 'ondemand', 'active' => 9, 'idle' => 0, 'total' => 9, 'max_active' => 9,
		'listen_queue' => 4, 'max_listen_queue' => 12, 'max_children_reached' => 3, 'accepted' => 900, 'start_since_seconds' => 600,
		'max_children' => 9, 'slow_requests' => 17, 'slowlog_seconds' => 10, 'request uri' => '/secret?token=x'),
	'fpm_max_children_events_24h' => 2,
	'apache_modules' => array('proxy_fcgi', 'http2', 'evil<b>', 7, 'http2', 'mpm_event'),
));
check($ww['apache_modules'] === array('http2', 'mpm_event', 'proxy_fcgi'), 'Apache module names only, once each, sorted', var_export($ww['apache_modules'], true));
check($ww['site'] === 'mysite.exampleb' && $ww['apache']['scoreboard']['writing'] === 2 && !isset($ww['apache']['scoreboard']['bogus']),
	'names reduced to their safe set, the scoreboard to its known states', var_export($ww, true));
check(!isset($ww['fpm']['request uri']) && strpos(json_encode($ww), 'secret') === false, 'nothing but the named numbers is kept');
check(strpos($ww['verdict'], 'Out of workers now.') === 0 && strpos($ww['verdict'], 'PHP: 9 of 9 busy, 4 waiting') !== false
	&& strpos($ww['verdict'], 'ceiling 2 times') !== false, 'a saturated tier says so first', $ww['verdict']);
$ww_none = JobResultProcessor::sanitise_web_workers(array('site' => '', 'apache' => 'not_reported', 'fpm' => 'not_reported', 'fpm_max_children_events_24h' => 0));
check($ww_none['apache_modules'] === 'unknown', 'a node whose script names no modules reads unknown');
$ww_old = JobResultProcessor::sanitise_web_workers(array('site' => 'a.example', 'apache' => 'unknown',
	'fpm' => array('active' => 1, 'slow_requests' => '17; x', 'slowlog_seconds' => -1), 'fpm_max_children_events_24h' => 0));
check($ww['fpm']['slow_requests'] === 17 && $ww['fpm']['slowlog_seconds'] === 10
	&& $ww_old['fpm']['slow_requests'] === null && $ww_old['fpm']['slowlog_seconds'] === null,
	'slow requests and the slow-request time are whole numbers, null where the node does not say or says something else');
check(strpos($ww_none['verdict'], 'no site of its own') !== false, 'a machine with no site says it has nothing to report', $ww_none['verdict']);
$ww_free = JobResultProcessor::sanitise_web_workers(array('site' => 's', 'apache' => array('busy' => 1, 'idle' => 40, 'slots' => 150, 'scoreboard' => array()),
	'fpm' => array('active' => 1, 'listen_queue' => 0, 'max_children' => 8), 'fpm_max_children_events_24h' => 0));
check(strpos($ww_free['verdict'], 'Workers free.') === 0, 'free workers say so', $ww_free['verdict']);
check(strpos($ww_free['verdict'], 'request_terminate_timeout') === false, 'a pool with no kill timeout says nothing of one', $ww_free['verdict']);
$ww_term = JobResultProcessor::sanitise_web_workers(array('site' => 's', 'apache' => array('busy' => 1, 'idle' => 40, 'slots' => 150, 'scoreboard' => array()),
	'fpm' => array('active' => 1, 'listen_queue' => 0, 'max_children' => 8, 'request_terminate_seconds' => 60), 'fpm_max_children_events_24h' => 0));
check($ww_term['fpm']['request_terminate_seconds'] === 60
	&& strpos($ww_term['verdict'], 'PHP kills a request after 60 s (request_terminate_timeout), which can cut off an AI model call partway') !== false,
	'a kill timeout a model call can outlast is in the verdict', $ww_term['verdict']);
$ww_long = JobResultProcessor::sanitise_web_workers(array('site' => 's', 'apache' => 'unknown',
	'fpm' => array('active' => 1, 'listen_queue' => 0, 'request_terminate_seconds' => 600), 'fpm_max_children_events_24h' => 0));
check(strpos($ww_long['verdict'], 'request_terminate_timeout') === false, 'one longer than any model call is not', $ww_long['verdict']);
// The last day's requests, counted from the access log (web_workers.sh 1.5).
$ww_rq = JobResultProcessor::sanitise_web_workers(array('site' => 's', 'apache' => 'unknown',
	'fpm' => array('active' => 1, 'listen_queue' => 0), 'fpm_max_children_events_24h' => 0,
	'requests_24h' => array('total' => 900, 'untimed' => 0, 'over_1s' => 40, 'over_10s' => 3, 'over_30s' => 1, 'capped' => true, 'path' => '/secret')));
check($ww_rq['requests_24h'] === array('total' => 900, 'untimed' => 0, 'over_1s' => 40, 'over_10s' => 3, 'over_30s' => 1, 'capped' => true),
	'requests_24h: the five numbers and capped, and no other key', json_encode($ww_rq['requests_24h']));
check(strpos($ww_rq['verdict'], '3 of 900 requests ran over 10 seconds in the last day') !== false, 'the verdict names requests over 10 seconds', $ww_rq['verdict']);
$ww_rq_bad = JobResultProcessor::sanitise_web_workers(array('site' => 's', 'apache' => 'unknown', 'fpm' => 'unknown',
	'requests_24h' => array('total' => '900', 'untimed' => 0, 'over_1s' => 40, 'over_10s' => 3, 'over_30s' => 1, 'capped' => false)));
check($ww_rq_bad['requests_24h'] === 'unknown' && $ww_long['requests_24h'] === 'unknown' && strpos($ww_long['verdict'], 'over 10 seconds') === false,
	'a count that is not a whole number, or a node that does not say: unknown, and the verdict says nothing', json_encode($ww_rq_bad['requests_24h']));
$ww_rq_none = JobResultProcessor::sanitise_web_workers(array('site' => '', 'apache' => 'not_reported', 'fpm' => 'not_reported', 'requests_24h' => 'not_reported'));
check($ww_rq_none['requests_24h'] === 'not_reported', 'a machine with no site: not reported');
foreach (array('net_health', 'web_workers') as $t) {
	check(in_array($t, JobResultProcessor::processable_types(), true), "{$t} is a type this processor knows");
}

section('host_report 1.39: php_workers (specs/php_fpm_sizing_bare_metal.md WP5)');
$pw = JobResultProcessor::sanitise_host_report(array('php_workers' => array(
	'version' => '8.3', 'max_children' => 8, 'source' => 'plan', 'budget_mb' => 1369, 'plan_source' => 'MemTotal',
	'reserve_mb' => 640, 'cpus' => '1', 'non_site_rss_mb' => 412, 'pg_pending_restart' => array('shared_buffers', '<b>x</b>'),
	'env' => 'SECRET=hunter2')))['php_workers'];
check($pw['max_children'] === 8 && $pw['source'] === 'plan' && $pw['budget_mb'] === 1369 && $pw['plan_source'] === 'MemTotal'
	&& $pw['reserve_mb'] === 640 && $pw['cpus'] === '1' && $pw['non_site_rss_mb'] === 412,
	'the plan\'s figures are kept', json_encode($pw));
check($pw['pg_pending_restart'] === array('shared_buffers', 'bxb'), 'pending settings are names in the safe set', json_encode($pw['pg_pending_restart']));
check(!array_key_exists('env', $pw) && strpos(json_encode($pw), 'hunter2') === false, 'nothing but the named fields is kept');
$pw = JobResultProcessor::sanitise_host_report(array('php_workers' => array('max_children' => '5', 'source' => 'packaged',
	'budget_mb' => 'unknown', 'plan_source' => 'evil', 'cpus' => '1; rm', 'non_site_rss_mb' => null, 'pg_pending_restart' => 'unknown')))['php_workers'];
check($pw['max_children'] === 5 && $pw['source'] === 'packaged' && $pw['plan_source'] === 'unknown' && $pw['cpus'] === 'unknown'
	&& $pw['non_site_rss_mb'] === null && $pw['pg_pending_restart'] === 'unknown',
	'a packaged pool, and every field out of shape read as unknown', json_encode($pw));
check(JobResultProcessor::sanitise_host_report(array('php_workers' => array('source' => 'overridden', 'max_children' => 12)))['php_workers']['source'] === 'overridden',
	'a later pool file over the plan\'s figure is kept as overridden');
check(JobResultProcessor::sanitise_host_report(array())['php_workers'] === null
	&& JobResultProcessor::sanitise_host_report(array('php_workers' => 'x'))['php_workers'] === null,
	'an older node, or no PHP-FPM: null');

section('largest_files: a site\'s biggest files land bounded');

{
	$files = array();
	for ($i = 0; $i < 30; $i++) {
		$files[] = array('root' => 'data', 'path' => 'static_files/joinery-core-0.8.' . $i . '.tar.gz', 'bytes' => 49000000 - $i, 'modified' => '2026-10-31');
	}
	$files[0]['path'] = 'static_files/<script>x.tar.gz';
	$files[1]['root'] = 'elsewhere';
	$files[2]['bytes'] = 'lots';
	$files[3]['modified'] = 'yesterday';
	$r = JobResultProcessor::largest_files_result(array(
		'roots' => array(array('label' => 'site', 'path' => '/var/www/html/getjoinery'), array('label' => 'data', 'path' => '/srv/joinery/sites/getjoinery'),
			array('label' => 'machine', 'path' => '/')),
		'files' => $files, 'files_total' => 4729, 'files_over_min' => 40, 'bytes_total' => 1000000000,
		'min_bytes' => 1048576, 'partial' => false, 'generated_at' => 1793499330, 'extra' => 'dropped',
	));
	check($r['read'] === true && count($r['roots']) === 2, 'two roots kept; a label that is neither site nor data is dropped');
	check(count($r['files']) <= 25, 'at most twenty-five files are kept', (string)count($r['files']));
	check($r['files'][0]['path'] === 'static_files/scriptx.tar.gz', 'a path keeps only the characters the script prints', $r['files'][0]['path']);
	$paths = array_column($r['files'], 'path');
	check(!in_array('static_files/joinery-core-0.8.1.tar.gz', $paths, true), 'a file under a root that is not site or data is dropped');
	check(!in_array('static_files/joinery-core-0.8.2.tar.gz', $paths, true), 'a file with no byte count is dropped');
	$third = null; foreach ($r['files'] as $f) { if ($f['path'] === 'static_files/joinery-core-0.8.3.tar.gz') { $third = $f; } }
	check($third !== null && $third['modified'] === '', 'a day that is not a date is blanked, the file kept');
	check(!isset($r['extra']) && $r['files_total'] === 4729 && $r['partial'] === false, 'counts kept, anything else dropped');
}

section('site_converger: a site container\'s converger facts land bounded');

{
	$sc_node = jrp_node();
	$sc_env = function ($object) {
		return "=== [Step 1/1] word ===\n" . json_encode(array(
			'api_version' => '1.0',
			'data' => array('output' => json_encode($object), 'output_bytes' => 1),
		));
	};
	$sc_job = jrp_job($sc_node, 'site_converger', $sc_env(array(
		'site' => 'sa', 'state' => 'running', 'now_unix' => 1793470657,
		'last_run' => array('present' => true, 'at_unix' => 1793065577, 'outcome' => 'converged'),
		'stamp_present' => true,
		'code_check' => array('state' => 'ok', 'at' => '2026-10-27T01:46:30Z'),
		'cron' => array('entry_present' => true, 'entry_runs_this_site' => true, 'entry_mtime_unix' => 1793065584,
			'folder_mtime_unix' => 1793065584, 'cron_running' => true),
		'log' => array('present' => true, 'size_bytes' => 997214, 'mtime_unix' => 1793470623, 'lines_requested' => 2,
			'lines_returned' => 2, 'lines' => array('permissions: applied --production (tree owner root)', 'host converger: ok')),
	)));
	JobResultProcessor::process($sc_job);
	$r = json_decode((string)$sc_job->get('mjb_result'), true);
	check(is_array($r) && $r['read'] === true && $r['site'] === 'sa' && $r['last_run']['at_unix'] === 1793065577
		&& $r['last_run']['outcome'] === 'converged' && $r['cron']['cron_running'] === true
		&& $r['cron']['entry_runs_this_site'] === true && $r['code_check']['state'] === 'ok'
		&& $r['log']['lines_returned'] === 2,
		'the facts survive as their own kinds', var_export($r, true));

	$hostile = jrp_job($sc_node, 'site_converger', $sc_env(array(
		'site' => '<b>sa</b>', 'state' => array('x'), 'now_unix' => -1,
		'last_run' => 'yesterday', 'stamp_present' => 'yes',
		'code_check' => array('state' => 'fine', 'at' => '<i>'),
		'cron' => array('entry_present' => 1, 'cron_running' => 'maybe'),
		'log' => array('present' => true, 'lines' => array_merge(array(str_repeat('y', 5000), array('n')), array_fill(0, 300, 'l'))),
		'surprise' => 'key',
	)));
	JobResultProcessor::process($hostile);
	$h = json_decode((string)$hostile->get('mjb_result'), true);
	check(is_array($h) && !isset($h['surprise']) && $h['site'] === 'bsab' && $h['state'] === 'unknown'
		&& $h['now_unix'] === 'unknown' && $h['last_run']['present'] === false && $h['stamp_present'] === false
		&& $h['code_check']['state'] === 'unknown' && $h['cron']['entry_present'] === false
		&& $h['cron']['cron_running'] === 'unknown',
		'unknown keys go, a name is reduced, a fact of the wrong kind is unknown or false', var_export($h, true));
	check(is_array($h) && count($h['log']['lines']) === JobCommandBuilder::LOG_MAX_COUNT - 1
		&& strlen($h['log']['lines'][0]) === JobResultProcessor::UNIT_JOURNAL_MAX_LINE,
		'the log is capped at the plane\'s bound, each line capped, a non-scalar dropped');

	$unread = jrp_job($sc_node, 'site_converger', "=== [Step 1/1] word ===\nsite_converger: sb is not a site container on this host\n");
	JobResultProcessor::process($unread);
	check(json_decode((string)$unread->get('mjb_result'), true) === array('read' => false),
		'a refusal records read=false');
}

// check_status's email section (specs/agent_words_outbox_email_window.md WP3,
// B13): every key held to its shape on arrival, through the fold every status
// writer uses; anything else dropped, and the page escapes what is left.
section('check_status email: held to its shapes');
$em_good = array('active' => true, 'service' => 'smtp', 'fallback_service' => 'mailgun', 'included_mail' => true,
	'from_domain' => 'getjoinery.com', 'envelope_domain' => 'GetJoinery.com', 'smtp_host' => 'mail.smtp2go.com', 'smtp_port' => 2525,
	'credentials_set' => true, 'test_mode' => false, 'dry_run' => false);
$em = JobResultProcessor::status_email($em_good);
check($em === array('service' => 'smtp', 'fallback_service' => 'mailgun', 'included_mail' => true,
	'credentials_set' => true, 'test_mode' => false, 'dry_run' => false, 'from_domain' => 'getjoinery.com',
	'envelope_domain' => 'getjoinery.com', 'smtp_host' => 'mail.smtp2go.com', 'smtp_port' => 2525),
	'a well-formed email section is kept, hostnames lowercased; active (the email lists plugin\'s campaigns switch) is not', var_export($em, true));
check(JobResultProcessor::email_status_words($em)
	=== 'Sends through smtp (mail.smtp2go.com:2525, included mail), falling back to mailgun as @getjoinery.com, envelope @getjoinery.com; test mode off',
	'the Email line in words', JobResultProcessor::email_status_words($em));
check(strpos(JobResultProcessor::email_status_words(array('active' => true, 'test_mode' => false, 'dry_run' => false)), 'No email service is set') === 0,
	'a section with no service says none is set (reviewer2 B5)');
$em_bad = JobResultProcessor::status_email(array('active' => 'yes', 'service' => 'evil<script>', 'fallback_service' => 'other',
	'included_mail' => 1, 'from_domain' => 'a@b.com', 'envelope_domain' => 'x y.com', 'sending_domain' => str_repeat('a', 254),
	'smtp_host' => '<script>alert(1)</script>', 'smtp_port' => 70000, 'credentials_set' => 'true', 'test_mode' => null,
	'dry_run' => array(true), 'smtp_password' => 'hunter2', 'smtp_username' => 'bob', 'email_test_recipient' => 'jane@x.com'));
check($em_bad === array('fallback_service' => 'other'),
	'a hostile node\'s script tag, an address, a bad port, non-bool flags and every unnamed key are dropped', var_export($em_bad, true));
foreach (array('user:pass@host', 'ssl://host', 'host/path', '2001:db8::1', '[2001:db8::1]', '') as $h) {
	check(!isset(JobResultProcessor::status_email(array('smtp_host' => $h))['smtp_host']), 'smtp_host ' . var_export($h, true) . ' is left out');
}
check(JobResultProcessor::status_email(array('smtp_host' => 'ip', 'smtp_port' => '587'))
	=== array('smtp_host' => 'ip', 'smtp_port' => 587), 'the word ip and a port given as digits are kept');
check(JobResultProcessor::status_email(array('smtp_port' => 0)) === array() && JobResultProcessor::status_email('smtp') === null,
	'port 0 is dropped; an email section that is not an object is none');
foreach (JobResultProcessor::EMAIL_SERVICES as $svc) {
	check(JobResultProcessor::status_email(array('service' => $svc)) === array('service' => $svc), 'service ' . $svc . ' is a provider word');
}
$prov_dir = PathHelper::getIncludePath('includes/email_providers');
check(count(glob($prov_dir . '/*Provider.php')) === count(JobResultProcessor::EMAIL_SERVICES),
	'one provider word for each provider in includes/email_providers/');
$em_fold = JobResultProcessor::fold_status_data(null, array('site_domain' => 'example.com',
	'email' => array('smtp_host' => '<script>alert(1)</script>', 'service' => 'smtp', 'smtp_password' => 'hunter2')), 'primitive');
check(($em_fold['email'] ?? null) === array('service' => 'smtp') && ($em_fold['site_domain'] ?? null) === 'example.com',
	'the fold keeps only the email section\'s shapes: the script tag and the password never reach mgn_last_status_data', var_export($em_fold['email'] ?? null, true));
$em_fold2 = JobResultProcessor::fold_status_data(null, array('email' => 'not an object'), 'primitive');
check(!array_key_exists('email', $em_fold2), 'an email section of no shape is not stored');
check(strpos(JobResultProcessor::email_status_words(array('smtp_host' => '<script>alert(1)</script>', 'service' => 'smtp')), '<') === false,
	'the words re-hold a stored section, so a blob written before the check cannot carry a tag to the page');
$ov_src = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/overview.php'));
check(strpos($ov_src, "'summary' => htmlspecialchars(JobResultProcessor::email_status_words(") !== false
	&& strpos($ov_src, "'summary' => htmlspecialchars(JobResultProcessor::mailbox_unread_words(") !== false,
	'the Overview\'s Email and Mailbox lines escape on output');
check(JobResultProcessor::email_status_words(array('active' => false, 'service' => 'mailgun', 'sending_domain' => 'mg.example.com',
	'credentials_set' => false, 'test_mode' => true, 'dry_run' => true))
	=== 'Sends through mailgun (domain mg.example.com, no credentials set); test mode on, dry run on: nothing is sent',
	'no credentials, test mode and dry run are said; active false (campaigns off) never reads as sending off (demona, 2026-11-29)');

// mailbox_status's unread_reports (WP4, B25): anyone on the internet can file
// such a report, so every value is held to its closed shape again here.
section('check_status settings: each name held to its shape');
$st_themes = array(array('name' => 'default', 'active' => true), array('name' => 'joinery-system'));
$st_good = array('upgrade_source' => 'GetJoinery.com', 'problem_reports_send' => true, 'problem_reports_auto_send' => false,
	'problem_reports_retention_days' => 90, 'composerAutoLoad' => 'default', 'debug' => true, 'show_errors' => 'unset',
	'force_https' => 'other', 'passkeys_enabled' => true, 'sandboxed_plugins_enabled' => false, 'cloud_storage_enabled' => true,
	'default_timezone' => 'America/New_York', 'joinery_ai_selection_policy' => 'prefer_local', 'theme_template' => 'default');
$st = JobResultProcessor::status_settings($st_good, $st_themes);
check($st === array('upgrade_source' => 'getjoinery.com') + $st_good, 'a whole section is kept, the host lowercased', json_encode($st));
$st_bad = JobResultProcessor::status_settings(array(
	'upgrade_source' => 'https://jane:hunter2@updates.example.org/x?token=abc', 'problem_reports_send' => 'yes',
	'problem_reports_auto_send' => 1, 'problem_reports_retention_days' => '90 days', 'composerAutoLoad' => '/home/jane/vendor/',
	'debug' => '<script>alert(1)</script>', 'show_errors' => array('nested'), 'force_https' => null,
	'default_timezone' => 'America/Jane_Doe', 'joinery_ai_selection_policy' => 'jane@example.org',
	'theme_template' => 'jane-private-theme', 'smtp_password' => 'hunter2', 'anything_else' => 'x',
), $st_themes);
check($st_bad === array(), 'a hostile node\'s values are all dropped: a URL, a word for a flag, text, an address, a zone and a theme nobody has, and names not on the list',
	json_encode($st_bad));
check(JobResultProcessor::status_settings(array('upgrade_source' => '10.0.0.1'), null) === array()
	&& JobResultProcessor::status_settings(array('upgrade_source' => 'ip'), null) === array('upgrade_source' => 'ip'),
	'an address is the word ip or nothing');
check(JobResultProcessor::status_settings(array('theme_template' => 'default'), null) === array(),
	'a theme\'s name with no themes list in the same answer is dropped');
check(JobResultProcessor::status_settings('x') === null && JobResultProcessor::status_settings(null) === null, 'a section that is not an object is null');
$st_fold = JobResultProcessor::fold_status_data(null, array('themes' => $st_themes,
	'settings' => array('debug' => true, 'theme_template' => 'joinery-system', 'debug_note' => 'jane@example.org')), 'primitive');
check(($st_fold['settings'] ?? null) === array('debug' => true, 'theme_template' => 'joinery-system'),
	'every status writer comes through the same check', json_encode($st_fold['settings'] ?? null));
$st_fold = JobResultProcessor::fold_status_data(null, array('settings' => 'jane@example.org'), 'primitive');
check(!array_key_exists('settings', $st_fold), 'a settings section of no shape is not kept');
check(JobResultProcessor::status_setting_words('debug', true) === 'on' && JobResultProcessor::status_setting_words('debug', 'unset') === 'not set'
	&& JobResultProcessor::status_setting_words('upgrade_source', 'ip') === 'an IP address', 'and the Overview words each value');

section('log_table_tail: a window read keeps its hours (agent 1.139.0)');
$lt_job = jrp_job(jrp_node(), 'log_table_tail', json_encode(array('api_version' => '1.0', 'data' => array(
	'table' => 'requests', 'columns' => array('rql_create_time'), 'rows' => array(array('rql_create_time' => '2026-11-28T19:44:22Z')),
	'hours' => 48, 'older_than_hours' => 24))));
JobResultProcessor::process($lt_job);
$lt = json_decode((string)(new ManagementJob((int)$lt_job->key, TRUE))->get('mjb_result'), true);
check(($lt['hours'] ?? null) === 48 && ($lt['older_than_hours'] ?? null) === 24 && ($lt['rows_returned'] ?? null) === 1,
	'the stored result says the window ran from 48 to 24 hours ago', var_export($lt, true));

section('mailbox_status unread_reports: held to its shapes');
$ur_in = array(
	// The node's shape (mailbox_status.php 1.3.0): a list of {domain, reasons}.
	'counts' => array(
		array('domain' => 'Example.com', 'reasons' => array('unknown_structure' => 2, 'no_parser' => 5, 'jail_failed' => 1, 'not_extractable' => '3', 'made_up' => 9, 'parse_exception' => -1, 'not_recorded' => 7)),
		array('domain' => 'b.example', 'reasons' => array('parse_exception' => 1)),
		array('domain' => 'bad domain<script>', 'reasons' => array('jail_failed' => 4)),
		array('domain' => 'c.example', 'reasons' => 'x'),
		'not an entry',
	),
	'newest' => array(
		array('time' => '2026-11-29T08:14:02Z', 'kind' => 'dmarc_aggregate', 'reason' => 'unknown_structure', 'sender_domain' => 'Fastmail.com',
			'payload_name' => 'fastmail.com!example.com!1764374400!1764460800.xml.gz', 'payload_type' => 'application/gzip',
			'payload_size' => 1234, 'payload_magic' => '1f8b0800', 'raw_cut' => false, 'subject' => 'Report <b>', 'from' => 'dmarc@fastmail.com'),
		array('time' => 'yesterday', 'kind' => '<script>', 'reason' => 'parse_exception', 'sender_domain' => 'a@b.com',
			'payload_name' => 'my "report" <script>alert(1)</script>.xml', 'payload_type' => 'application/zip/x',
			'payload_size' => -5, 'payload_magic' => '1F8B08001', 'raw_cut' => 'yes'),
		array('reason' => 'made_up', 'kind' => 'arf'),
		array('kind' => 'tlsrpt', 'reason' => 'no_candidate_part', 'payload_name' => null, 'payload_type' => null, 'raw_cut' => true),
		array('reason' => 'jail_failed', 'payload_name' => str_repeat('a', 300), 'payload_type' => 'Text/Plain', 'payload_magic' => 'zzzzzzzz'),
		array('reason' => 'jail_failed'), array('reason' => 'jail_failed'), array('reason' => 'jail_failed'),
		'not a row',
	),
	'raw_report' => 'From: jane@x.com',
);
$ur_d = JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7, 'corrections' => array(), 'corpus' => array(),
	'policy' => array(), 'unread_reports' => $ur_in));
$ur = $ur_d['unread_reports'] ?? null;
check(is_array($ur) && array_keys($ur) === array('counts', 'newest'), 'unread_reports keeps counts and newest only', var_export($ur, true));
check($ur['counts'] === array('example.com' => array('jail_failed' => 1, 'unknown_structure' => 2, 'no_parser' => 5, 'not_recorded' => 7), 'b.example' => array('parse_exception' => 1)),
	'counts: hosted domains by name shape, reason words from the compiled list, non-negative ints only', var_export($ur['counts'], true));
check($ur['newest'][0] === array('reason' => 'unknown_structure', 'kind' => 'dmarc_aggregate', 'raw_cut' => false, 'time' => '2026-11-29T08:14:02Z',
	'sender_domain' => 'fastmail.com', 'payload_name' => 'fastmail.com!example.com!1764374400!1764460800.xml.gz',
	'payload_type' => 'application/gzip', 'payload_size' => 1234, 'payload_magic' => '1f8b0800'),
	'a well-formed row keeps its shapes and nothing else (no subject, no address)', var_export($ur['newest'][0], true));
check($ur['newest'][1] === array('reason' => 'parse_exception', 'kind' => 'other', 'raw_cut' => false, 'payload_name' => 'other', 'payload_type' => 'other'),
	'a hostile row: kind, name (quotes, a script tag) and a type with two slashes read other; time, sender, size and magic are left out',
	var_export($ur['newest'][1], true));
check($ur['newest'][2] === array('reason' => 'no_candidate_part', 'kind' => 'tlsrpt', 'raw_cut' => true),
	'a row with an unknown reason is dropped; no candidate part has no shape fields', var_export($ur['newest'][2], true));
check($ur['newest'][3]['payload_name'] === 'other' && $ur['newest'][3]['payload_type'] === 'other' && !isset($ur['newest'][3]['payload_magic']),
	'a 300-character name, an upper-case type and a magic that is not hex are held', var_export($ur['newest'][3], true));
check(count($ur['newest']) === 5, 'at most the newest 5');
check(JobResultProcessor::mailbox_unread_fell_short($ur) === 4 && JobResultProcessor::mailbox_unread_words($ur) === '4 reports this week could not be read',
	'the Mailbox line counts jail_failed, not_extractable, unknown_structure and parse_exception, never no_parser',
	JobResultProcessor::mailbox_unread_words($ur));
check(JobResultProcessor::mailbox_unread_words(array('counts' => array('a.example' => array('jail_failed' => 1)))) === '1 report this week could not be read',
	'one report reads in the singular');
check(!isset(JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'active', 'window_days' => 7, 'corrections' => array(), 'corpus' => array(),
	'policy' => array()))['unread_reports']), 'an older script sends none, and none is made up');
check(!isset(JobResultProcessor::sanitise_mailbox_status(array('mailbox' => 'off', 'unread_reports' => $ur_in))['unread_reports']),
	'a site whose Mailbox is not active carries none');
check(JobResultProcessor::mailbox_unread_reports(array('error' => 'unreadable')) === null, 'a node that could not read its table: none, not an empty week');
check(JobResultProcessor::mailbox_unread_reports($ur) === $ur && JobResultProcessor::mailbox_unread_words(JobResultProcessor::mailbox_unread_reports($ur)) === '4 reports this week could not be read',
	'a second pass over what was held gives the same answer (the node and job pages run it again; reviewer2 B1)');
$ur_node = jrp_node();
$ur_job = jrp_job($ur_node, 'mailbox_status', '');
$ur_job->set('mjb_result', json_encode($ur_d));
$ur_job->save();
$ur_last = JobResultProcessor::last_unread_reports($ur_node);
check(is_array($ur_last) && JobResultProcessor::mailbox_unread_words($ur_last['unread']) === '4 reports this week could not be read'
	&& ($ur_last['unread']['counts']['b.example']['parse_exception'] ?? null) === 1,
	'the node page reads the stored job and keeps every count', var_export($ur_last['unread'] ?? null, true));
check(($ur['newest'][4]['reason'] ?? null) === 'jail_failed', 'the not_recorded word of a row filed before the reason existed is accepted in counts');
check(JobResultProcessor::mailbox_unread_reports('x') === null
	&& JobResultProcessor::mailbox_unread_reports(array()) === array('counts' => array(), 'newest' => array()),
	'a section of no shape is none; an empty one is empty');

// ---------------------------------------------------------------------------
section('An apply on a site that cannot be asked its version is judged by what the apply reported');
// dk1-sitea, 0.8.793's rollout (job 338720): no site URL on record, releases
// taken from another site. Its reinstall was never judged, so the rollout
// halted on it where it skips such a site.
$au_output = function (string $before, string $after, string $from, bool $same) {
	return json_encode(array('api_version' => '1.0', 'data' => array('output' =>
		($same ? "[INFO] SAME VERSION\n  Current version ({$before}) is the same as server version.\n" : "[OK] UPGRADE\n  {$before} -> {$after}\n")
		. "Downloading core archive: {$from}/static_files/joinery-core-{$after}.tar.gz\n"
		. 'APPLY_RESULT: ' . json_encode(array('version_before' => $before, 'version_after' => $after, 'outcome' => 'completed',
			'deploy_tier' => array('verdict' => 'passed', 'failed_tests' => array()),
			'rolled_back' => array('rolled_back' => false, 'step' => null, 'schema_ahead_of_code' => false))) . "\n")));
};
$au_run = function (array $node_fields, string $output, string $outcome = 'completed') {
	$node = jrp_node($node_fields);
	$job = jrp_job($node, 'apply_update', $output);
	$job->set('mjb_agent_outcome', $outcome);
	if ($outcome === 'failed') { $job->set('mjb_status', 'failed'); $job->set('mjb_error_message', 'php: out of memory'); }
	$job->save();
	JobResultProcessor::process($job);
	$job->load();
	return array($job, json_decode((string)$job->get('mjb_result'), true), new ManagedNode((int)$node->key, TRUE));
};
$au_plane = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
$au_served = JobResultProcessor::apply_target(new ManagementJob(NULL));
$au_url = array('mgn_site_url' => 'http://127.0.0.1:9');   // nothing listens there
foreach (array('no site URL' => array(), 'a site that does not answer' => $au_url) as $label => $fields) {
	list($job, $r, $node) = $au_run($fields, $au_output('0.0.7', '0.0.7', 'https://releases.example.com', true));
	check($job->get('mjb_status') === 'completed' && ($r['source_elsewhere'] ?? '') === 'https://releases.example.com',
		$label . ': releases from another site are named, and the job stays completed', json_encode($r));
	check(strpos((string)StagedRolloutRunner::skip_reason($job), 'upgrades from https://releases.example.com') !== false,
		$label . ': so a rollout skips the node with that reason', (string)StagedRolloutRunner::skip_reason($job));
	check($node->get('mgn_joinery_version') === '0.0.7' && ($r['apply']['version_after'] ?? '') === '0.0.7',
		$label . ': the node row carries the version the apply reported');
	list($job, $r) = $au_run($fields, $au_output('0.0.7', '0.0.7', $au_plane, true));
	check($job->get('mjb_status') === 'failed' && StagedRolloutRunner::skip_reason($job) === null,
		$label . ': a site that takes releases from here and is still behind is not skipped', json_encode($r));
	list($job, $r, $node) = $au_run($fields, $au_output('0.0.7', $au_served, $au_plane, false));
	check($job->get('mjb_status') === 'completed' && !empty($r['upgraded']) && $node->get('mgn_joinery_version') === $au_served,
		$label . ': one that reached the release passes', json_encode($r));
	list($job, $r) = $au_run($fields, "Fatal error\n", 'failed');
	check($job->get('mjb_status') === 'failed' && $job->get('mjb_error_message') === 'php: out of memory' && empty($r['upgraded']),
		$label . ': a run that failed without a report keeps its own reason', json_encode($r));
	list($job, $r) = $au_run($fields, "no result line\n");
	check($job->get('mjb_status') === 'completed' && array_key_exists('version', $r) && $r['version'] === null
			&& $r['upgraded'] === false && strpos((string)($r['reason'] ?? ''), 'reported no release') !== false,
		$label . ': no report is not guessed to be behind, nor counted as upgraded, and says so', json_encode($r));
}

// ---------------------------------------------------------------------------
section('follow_plane_upgrade_source: the node row says the new source at once');
$fs_status = json_encode(array('disk' => 'kept', 'settings' => array('upgrade_source' => 'old.example.com', 'debug' => false)));
$fs_answer = json_encode(array('api_version' => '1.0', 'data' => array('previous' => 'https://old.example.com',
	'upgrade_source' => 'https://plane.example.com', 'changed' => true, 'offered' => '0.8.1')));
$fs_node = jrp_node(array('mgn_last_status_data' => $fs_status));
check($fs_node->reported_upgrade_source() === 'old.example.com', 'fixture: the last status check named the old source');
$fs_job = jrp_job($fs_node, 'follow_plane_upgrade_source', $fs_answer);
JobResultProcessor::process($fs_job);
$fs_node = new ManagedNode((int)$fs_node->key, TRUE);
check($fs_node->reported_upgrade_source() === 'plane.example.com', 'the answer replaces it', $fs_node->reported_upgrade_source());
$fs_data = $fs_node->get('mgn_last_status_data');
$fs_data = is_string($fs_data) ? json_decode($fs_data, true) : $fs_data;
check(($fs_data['disk'] ?? null) === 'kept' && ($fs_data['settings']['debug'] ?? null) === false, 'and nothing else of the status changes');
check(trim((string)$fs_job->get('mjb_result')) !== '', 'the job is recorded as processed');
$fs_refused = jrp_node(array('mgn_last_status_data' => $fs_status));
$fs_job = jrp_job($fs_refused, 'follow_plane_upgrade_source', $fs_answer);
$fs_job->set('mjb_status', 'failed');
$fs_job->save();
JobResultProcessor::process($fs_job);
$fs_refused = new ManagedNode((int)$fs_refused->key, TRUE);
check($fs_refused->reported_upgrade_source() === 'old.example.com', 'a refused ask changes nothing');

section('A result that cannot be stored says so on the job, until it can');
$nr_node = jrp_node();
$nr_db = DbConnector::get_instance()->get_db_link();
$nr_name = $nr_node->get('mgn_name');
// A node with no name, which its model refuses to save.
$nr_db->prepare("UPDATE mgn_managed_nodes SET mgn_name = '' WHERE mgn_managed_node_id = ?")->execute(array((int)$nr_node->key));
foreach (array('' => 'completed', 'The agent gave up.' => 'failed') as $nr_own => $nr_status) {
	$nr_job = jrp_job($nr_node, 'check_status', $GOOD_SSH);
	$nr_job->set('mjb_status', $nr_status);
	$nr_job->set('mjb_error_message', $nr_own === '' ? null : $nr_own);
	$nr_job->save();
	$nr_db->prepare("UPDATE mgn_managed_nodes SET mgn_name = '' WHERE mgn_managed_node_id = ?")->execute(array((int)$nr_node->key));
	$nr_said = array();
	foreach (array(1, 2) as $nr_try) {
		try { JobResultProcessor::process(new ManagementJob((int)$nr_job->key, TRUE)); } catch (Throwable $e) { $nr_said[] = $e->getMessage(); }
	}
	$nr_stored = new ManagementJob((int)$nr_job->key, TRUE);
	check(count($nr_said) === 2 && !$nr_stored->get('mjb_result')
		&& (string)$nr_stored->get('mjb_error_message') === ltrim($nr_own . "\n" . JobResultProcessor::NOT_RECORDED . $nr_said[0]),
		"a $nr_status job: the reason is on it once, after its own error, and it is tried again", json_encode(array($nr_said, $nr_stored->get('mjb_error_message'))));
	$nr_db->prepare('UPDATE mgn_managed_nodes SET mgn_name = ? WHERE mgn_managed_node_id = ?')->execute(array($nr_name, (int)$nr_node->key));
	JobResultProcessor::process(new ManagementJob((int)$nr_job->key, TRUE));
	$nr_stored = new ManagementJob((int)$nr_job->key, TRUE);
	check((bool)$nr_stored->get('mjb_result') && (string)$nr_stored->get('mjb_error_message') === $nr_own, 'and once it is stored only its own error is left',
		(string)$nr_stored->get('mjb_error_message'));
}

harness_finish();