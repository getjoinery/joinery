<?php
/** @joinery-test
 * name: management_node_payload
 * tier: db
 * env: any
 * needs: []
 * timeout: 120
 * covers: [public_html/includes/server_rollout/management_node_first_boot.sh, maintenance_scripts/install_tools/install.sh]
 *
 * The management node payload (specs/server_rollouts.md D7, WP4), driven
 * through the server rollout core against a fake provider:
 *
 *   open      a domain and an email are required; the first admin password is
 *             24 characters, sealed on the run and returned once
 *   boot      the script names the domain, the admin and the run, fetches the
 *             password through the secret call and carries none itself; it is
 *             valid shell
 *   secret    the server fetches the password once, from its own address
 *   report    believed on the token and the address alone; the node's address
 *             is recorded for the page's Join link
 *   rules     a brought server is accepted; an update is refused
 *
 * Run rows are fixtures removed at teardown.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
// The core Advance server rollouts task would move this suite's live runs.
harness_hold_task_passes();

/** A provider that hands back one server with a fixed address. */
class MnpFakeDriver implements CloudComputeProvider, CloudInstanceTypes {
	public $created = array();
	public function createInstance(array $opts): array {
		$this->created[] = $opts;
		return array('id' => 'mnp-1', 'status' => 'running', 'ip' => '198.51.100.44', 'label' => $opts['label']);
	}
	public function getInstance(string $id): array {
		return array('id' => $id, 'status' => 'running', 'ip' => '198.51.100.44', 'label' => 'x', 'region' => 'test-east');
	}
	public function rebuildInstance(string $id, array $opts): array { return array(); }
	public function deleteInstance(string $id): void {}
	public function shutdownInstance(string $id): void {}
	public function bootInstance(string $id): void {}
	public function getTransfer(): array { return array('used_gb' => 0.0, 'quota_gb' => 0.0, 'billable_gb' => 0.0); }
	public function setReverseDns(string $id, string $ip, string $hostname): array { return array(); }
	public function instanceTypes(string $region = ''): array {
		return array(array('id' => 'tiny', 'memory_mb' => 512, 'disk_mb' => 10240), array('id' => 'small', 'memory_mb' => 1024, 'disk_mb' => 25600));
	}
	public function defaultRegion(): string { return 'test-east'; }
	public function defaultInstanceType(string $region = ''): string { return 'tiny'; }
	public function defaultImage(): string { return 'test/ubuntu-26.04'; }
}

$driver = new MnpFakeDriver();
ServerRolloutRunner::$driver_factory = function () use ($driver) { return $driver; };
harness_defer(function () { ServerRolloutRunner::$driver_factory = null; });

// The release is fetched and checked for real by release_pin_test.php; here it is handed in.
$pins = array();
ReleasePin::$pin = function (string $entry, string $version) use (&$pins) {
	$pins[] = $entry;
	return array('https://getjoinery.com/static_files/joinery-core-9.9.9.tar.gz', str_repeat('ab', 32));
};
harness_defer(function () { ReleasePin::$pin = null; });

section('opening a run');
$refused = 0;
foreach (array(array('not a domain', 'a@example.com'), array('manage.example.com', 'not-an-email'),
		array('manage.example.com', 'a"b@example.com')) as $bad) {
	try {
		ManagementNodeRolloutPayload::openRun($bad[0], $bad[1], 'made', 0);
	} catch (InvalidArgumentException $e) {
		$refused++;
	}
}
check($refused === 3 && !$pins, 'a bad domain or email is refused before anything is made');
list($run, $password) = ManagementNodeRolloutPayload::openRun('Manage.MNP-Test.example.', 'owner@mnp-test.example', 'made', 0);
harness_register_model('ServerRollout', $run->key);
check(strlen($password) === 24 && ctype_alnum($password), 'the first admin password is 24 letters and digits');
check($run->field('domain') === 'manage.mnp-test.example' && $run->holdsSecret()
	&& (string)$run->get('sro_status') === 'awaiting_grant', 'the domain is cleaned, the password sealed, the run waits for its credential');
check(RolloutPayloadRegistry::known('management_node') && ServerRolloutEndpoint::broughtScript('management_node') !== '',
	'it is a core payload, and has a command for a brought server');

section('the first boot');
$run->set('sro_provider', 'mnp_fake');
$run->save();
$run->moveStatus('awaiting_grant', 'ready');
$r = new ServerRolloutRunner();
$r->advance($run);
check((string)$run->get('sro_status') === 'booting' && (string)$run->get('sro_instance_type') === 'small',
	'the server is created on the smallest plan with 1 GB', (string)$run->get('sro_error'));
$ud = (string)($driver->created[0]['user_data'] ?? '');
check(strpos($ud, 'DOMAIN="${DOMAIN:-manage.mnp-test.example}"') !== false
	&& strpos($ud, 'ADMIN_EMAIL="${ADMIN_EMAIL:-owner@mnp-test.example}"') !== false, 'the script names the domain and the admin');
check(strpos($ud, $password) === false && strpos($ud, '/api/v1/rollout/secret?run=') !== false,
	'the script carries no password; it fetches it through the secret call');
$file = harness_scratch_dir('mnp') . '/first_boot.sh';
file_put_contents($file, $ud);
exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
check($rc === 0, 'the rendered script is valid shell', implode("\n", $out));
preg_match('/RUN_TOKEN="\$\{RUN_TOKEN:-([0-9a-f]+)\}"/', $ud, $m);
$token = $m[1] ?? '';
$r->advance($run);
check((string)$run->get('sro_status') === 'provisioning', 'booted, it installs and will report');

section('it installs the release this site checked, and no other');
check(strpos($ud, 'RELEASE_URL="${RELEASE_URL:-https://getjoinery.com/static_files/joinery-core-9.9.9.tar.gz}"') !== false
	&& strpos($ud, 'RELEASE_SHA256="${RELEASE_SHA256:-' . str_repeat('ab', 32) . '}"') !== false, 'the script carries its address and its hash');
// The release step on its own, against a stand-in curl that serves an archive.
$lab = harness_scratch_dir('mnp_release');
mkdir($lab . '/src/maintenance_scripts/install_tools', 0700, true);
file_put_contents($lab . '/src/maintenance_scripts/install_tools/linode_stackscript.sh', "#!/bin/sh\n");
exec('tar -czf ' . escapeshellarg($lab . '/served.tar.gz') . ' -C ' . escapeshellarg($lab . '/src') . ' .');
$from = strpos($ud, '# --- the release ---');
$step = substr($ud, $from, strpos($ud, '# --- the install ---') - $from);
$fetch = function (string $sha) use ($lab, $step): array {
	@mkdir($lab . '/boot');
	PathHelper::deleteTree($lab . '/work');
	$script = $lab . '/step.sh';
	file_put_contents($script, "set -euo pipefail\nsay() { echo \"\$*\"; }\nBOOT=" . escapeshellarg($lab . '/boot') . "\nWORKDIR=" . escapeshellarg($lab . '/work')
		. "\nRELEASE_URL=https://x.invalid/r\nRELEASE_SHA256=" . $sha . "\n"
		. 'curl() { while [ $# -gt 0 ]; do if [ "$1" = "-o" ]; then cp ' . escapeshellarg($lab . '/served.tar.gz') . ' "$2"; return; fi; shift; done; cat '
		. escapeshellarg($lab . '/served.tar.gz') . "; }\n" . $step);
	$out = array();
	exec('bash ' . escapeshellarg($script) . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out), is_file($lab . '/work/maintenance_scripts/install_tools/linode_stackscript.sh'));
};
$right = $fetch((string)hash_file('sha256', $lab . '/served.tar.gz'));
check($right[0] === 0 && $right[2], 'the archive with that hash is unpacked', $right[1]);
$wrong = $fetch(str_repeat('ab', 32));
check($wrong[0] !== 0 && !$wrong[2], 'another one is not', $wrong[1]);

section('the password, once');
check(ServerRolloutEndpoint::processSecret((string)$run->key, $token, '203.0.113.9')['status'] === 403, 'not to another address');
$got = ServerRolloutEndpoint::processSecret((string)$run->key, $token, '198.51.100.44');
check(($got['secret'] ?? '') === $password, 'the server gets the password');
check(ServerRolloutEndpoint::processSecret((string)$run->key, $token, '198.51.100.44')['status'] === 410, 'and only once');

section('the report');
$born = json_encode(array('report' => array('run_id' => (string)$run->key, 'public_ip' => '198.51.100.44',
	'domain' => 'manage.mnp-test.example'), 'signature' => ''));
$res = ServerRolloutEndpoint::processBorn($born, $token, '198.51.100.44');
check($res['status'] === 200, 'believed on the token and the address alone', json_encode($res));
$done = new ServerRollout(intval($run->key), TRUE);
check((string)$done->get('sro_status') === 'done' && $done->field('node_url') === 'https://manage.mnp-test.example'
	&& $done->field('node_ip') === '198.51.100.44', 'the node\'s address is kept for the page\'s Join link');

section('a node whose Server Manager did not install does not report');
$template = (string)file_get_contents(ManagementNodeRolloutPayload::templatePath());
$from = strpos($template, '# --- MANAGEMENT_NODE_CHECK');
$to = strpos($template, '# --- END MANAGEMENT_NODE_CHECK');
$check_fn = substr($template, $from, $to - $from);
$root = harness_scratch_dir('mnp_check');
@mkdir($root . '/manage/config', 0700, true);
@mkdir($root . '/manage/public_html', 0700, true);
// The database's answer is handed in: a fake psql that prints $answer, or fails.
$run_check = function (string $answer = '1', bool $psql_fails = false) use ($check_fn, $root) {
	$psql = $root . '/fake_psql.sh';
	file_put_contents($psql, $psql_fails ? "#!/bin/sh\nexit 2\n" : "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($answer) . "\n");
	chmod($psql, 0700);
	$file = $root . '/check.sh';
	file_put_contents($file, "set -euo pipefail\nMANAGEMENT_NODE_PSQL=" . escapeshellarg($psql) . "\n" . $check_fn
		. "\nmanagement_node_problem " . escapeshellarg($root) . "\n");
	return trim((string)shell_exec('bash ' . escapeshellarg($file) . ' 2>&1'));
};
file_put_contents($root . '/manage/config/install_services.txt', "mail=skipped: no key\nplugins=failed: server_manager did not install (no such bundle). Run again\n");
$said = $run_check();
check(strpos($said, 'Server Manager did not install: server_manager did not install') === 0, 'a failed bundle is the reason it stops', $said);
file_put_contents($root . '/manage/config/install_services.txt', "mail=skipped: no key\n");
check($run_check('1') === '', 'Server Manager active (plg_active 1, a number) passes');
check(strpos($run_check('0'), 'not active') !== false, 'installed but not active stops');
check(strpos($run_check(''), 'not installed') !== false, 'no plugin row stops');
check(strpos($run_check('', true), 'could not ask the site\'s database') !== false, 'a database that cannot be asked says so');
$live = trim((string)DbConnector::get_instance()->get_db_link()->query(
	"SELECT plg_active::text FROM plg_plugins WHERE plg_name = 'server_manager'")->fetchColumn());
check($live === '' || $live === '1' || $live === '0', 'plg_active reads as a number here too, so 1 is the right answer to look for', $live);
check(strpos($template, 'problem="$(management_node_problem)"') !== false
	&& strpos($template, 'problem="$(management_node_problem)"') < strpos($template, '/api/v1/rollout/born'),
	'the script asks before it reports in');
check(strpos(ServerRolloutEndpoint::broughtScript('management_node'), 'ip -o addr show') !== false,
	'a brought server checks its confirmed address is its own before setting anything up');

section('rules');
list($www_run) = ManagementNodeRolloutPayload::openRun('www.Manage-WWW.example', 'owner@mnp-test.example', 'made', 0);
harness_register_model('ServerRollout', $www_run->key);
check($www_run->field('domain') === 'manage-www.example', 'a leading www. is dropped, as the installer drops it');
$www_run->failIfLive('test over');

$payload = new ManagementNodeRolloutPayload();
$threw = false;
try { $payload->beforeRebuild($done); } catch (RolloutRefused $e) { $threw = true; }
check($threw && $payload->acceptsBroughtServer() && $payload->minimumMemoryMb() === 1024,
	'an update is refused; a brought server is accepted; 1 GB at least');

harness_finish();
