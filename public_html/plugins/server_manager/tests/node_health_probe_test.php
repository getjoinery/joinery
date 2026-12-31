<?php
/** @joinery-test
 * name: node_health_probe
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * NodeHealthProbe — reading a machine that has no agent and no site.
 *
 * The DNS servers and the mail relay will never carry an agent. Until check_status
 * gained a probe transport the only way to learn anything about them was to SSH in
 * and run df, free and uptime, which stopped being possible when SSH left the agent.
 *
 * What replaced it reads a health document the machine publishes about itself. Two
 * properties carry that design, and both are asserted here.
 *
 * The first is the key contract. Two Go implementations produce these figures —
 * the agent's check_status primitive and the ScrollDaddy resolver's
 * internal/machine/facts.go — and this plane folds one key set whichever answered.
 * A name that drifts on either side does not show up as a wrong number on the
 * dashboard; it shows up as a fact that quietly stops being reported. So the names
 * are pinned here as well as in the Go tests.
 *
 * The second is that a reading which could not be taken must be ABSENT, never zero.
 * A node reporting 0% disk used because statfs failed reads as the healthiest box
 * in the fleet, and that is the failure this whole path exists to catch.
 *
 * Nothing here leaves the machine. The probe's parsing is pure and is fed
 * documents directly; the dialling is tried over IPv4 and IPv6 loopback.
 *
 * Run: php plugins/server_manager/tests/node_health_probe_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeHealthProbe.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));

// ---------------------------------------------------------------------------
section('The machine key contract');

// Exactly what the two Go collectors emit. Written out rather than read from the
// constant, so that editing the constant cannot quietly edit the expectation.
$machine_keys = array(
	'disk_usage_percent', 'disk_total', 'disk_used', 'disk_available',
	'memory_total_mb', 'memory_free_mb', 'memory_used_mb',
	'swap_total_mb', 'swap_used_mb',
);
check(NodeHealthProbe::MACHINE_KEYS === $machine_keys,
	'the machine key set matches what the agent primitive and the resolver publish',
	'got: ' . implode(', ', NodeHealthProbe::MACHINE_KEYS));

// A real answer from a ScrollDaddy DNS box, machine facts included.
$live = json_encode(array(
	'status'             => 'ok',
	'source_ok'          => true,
	'uptime_seconds'     => 2958346,
	'last_reload'        => '2026-08-31T12:06:35Z',
	'disk_usage_percent' => 20,
	'disk_total'         => '24.0G',
	'disk_used'          => '4.7G',
	'disk_available'     => '19.0G',
	'memory_total_mb'    => 961,
	'memory_free_mb'     => 126,
	'memory_used_mb'     => 835,
	'swap_total_mb'      => 0,
	'swap_used_mb'       => 0,
));
$facts = NodeHealthProbe::facts_from_body($live);

foreach ($machine_keys as $k) {
	check(array_key_exists($k, $facts), "a health document contributes {$k}");
}
check($facts['disk_used'] === '4.7G', 'and the value arrives unaltered', var_export($facts['disk_used'] ?? null, true));
check($facts['source_ok'] === true, 'a service fact arrives as its own type, not stringified');

// The status blob's uptime is a machine figure everywhere else in the fleet. A
// daemon restart must not read as a rebooted box.
check(!array_key_exists('uptime', $facts), 'a service uptime is not folded as machine uptime');
check(($facts['service_uptime_seconds'] ?? null) === 2958346,
	'it is kept under its own name instead');

// ---------------------------------------------------------------------------
section('A DNS server reports its sites');

// scrolldaddy-dns reads its sites over HTTPS: source_ok says they answered,
// and "stale" (200) means it filters from its cached copy.
$v2 = NodeHealthProbe::facts_from_body(json_encode(array(
	'status'             => 'stale',
	'source_ok'          => false,
	'sources'            => array(array('host' => 'scrolldaddy.app', 'ok' => false, 'last_ok' => '2026-09-25T12:00:00Z')),
	'blocklists_missing' => array('https://lists.example/dead'),
	'uptime_seconds'     => 120,
	'last_reload'        => '2026-09-25T12:00:00Z',
	'memory_total_mb'    => 961,
)));
check(($v2['source_ok'] ?? null) === false, 'source_ok arrives, as a boolean');
check(($v2['status'] ?? null) === 'stale', 'the stale status arrives');
check(!array_key_exists('db_connected', $v2), 'a document invents no db_connected');
$old = NodeHealthProbe::facts_from_body(json_encode(array('status' => 'ok', 'db_connected' => true)));
check(!array_key_exists('db_connected', $old), 'and a db_connected a document still carries is not a service fact');
check(!array_key_exists('sources', $v2) && !array_key_exists('blocklists_missing', $v2),
	'the per-site and per-list arrays are not folded as scalar facts');

// Its program, its lists and its own updates (specs/dns_servers_update_themselves.md WP4).
$dns = array(
	'status'                 => 'stale',
	'version'                => '2.1.0',
	'source_ok'              => false,
	'blocklists_stale'       => 2,
	'blocklists_stale_names' => 'ads_small, malware',
	'source_down_since'      => '2027-01-10T04:00:00Z',
	'update_state'           => 'rolled_back',
	'update_reason'          => 'dns',
	'update_since'           => '2027-01-10T06:15:00Z',
	'update_checked'         => '2027-01-10T09:15:00Z',
	'update_package'         => '0.9.20',
	'update_tried'           => '0.9.21',
	'caddy_version'          => '2.11.9',
);
$said = NodeHealthProbe::facts_from_body(json_encode($dns));
check(($said['service_version'] ?? null) === '2.1.0' && !array_key_exists('version', $said), 'the program\'s version is kept as service_version', json_encode($said));
$rest = array_diff_key($dns, array('version' => 1));
check(array_intersect_key($said, $rest) == $rest, 'and everything else as the server said it');
check($said['blocklists_stale'] === 2, 'a number stays one');
$bad = NodeHealthProbe::facts_from_body(json_encode(array(
	'status' => 'ok', 'version' => '<b>2</b>', 'blocklists_stale' => -1, 'blocklists_stale_names' => '<script>', 'source_down_since' => 'yesterday',
	'update_state' => 'fine', 'update_reason' => "dns\n", 'update_since' => array('2027-01-10T06:15:00Z'), 'update_checked' => true,
	'update_package' => '0.9.20; rm', 'update_tried' => 21, 'caddy_version' => str_repeat('2.1', 40))));
check($bad === array('status' => 'ok'), 'a value of another shape is not kept', json_encode($bad));

$blob = JobResultProcessor::fold_status_data(null, $said, NodeHealthProbe::TRANSPORT, '2027-01-10 09:20:00');
$last = NodeHealthProbe::last_said(json_encode($blob));
check(($last['said_at'] ?? '') === '2027-01-10 09:20:00' && ($last['update_state'] ?? '') === 'rolled_back' && ($last['source_down_since'] ?? '') === '2027-01-10T04:00:00Z',
	'last_said() is the last answer, with when it was given', json_encode($last));
$blob = JobResultProcessor::fold_status_data($blob, array('status' => 'ok', 'source_ok' => true, 'blocklists_stale' => 0, 'update_state' => 'current'),
	NodeHealthProbe::TRANSPORT, '2027-01-10 09:25:00');
$last = NodeHealthProbe::last_said($blob);
check(($blob['source_down_since'] ?? '') === '2027-01-10T04:00:00Z' && !isset($last['source_down_since']) && !isset($last['update_reason'])
	&& ($last['update_state'] ?? '') === 'current', 'what the server no longer says is over, though the blob still holds it', json_encode($last));
$blob = JobResultProcessor::fold_status_data($blob, array('disk_usage_percent' => 20), 'primitive', '2027-01-10 10:00:00');
check((NodeHealthProbe::last_said($blob)['said_at'] ?? '') === '2027-01-10 09:25:00', 'another reading of the machine is not its answer');
check(NodeHealthProbe::last_said(null) === null && NodeHealthProbe::last_said(array('status' => 'ok')) === null
	&& NodeHealthProbe::last_said(JobResultProcessor::fold_status_data(null, array('status' => 'ok'), 'primitive')) === null,
	'a machine that never answered a probe has said nothing');

// ---------------------------------------------------------------------------
section('A reading that could not be taken is absent, never zero');

$partial = NodeHealthProbe::facts_from_body(json_encode(array('status' => 'ok')));
check(($partial['status'] ?? null) === 'ok', 'a document with only a service fact still contributes it');
foreach ($machine_keys as $k) {
	check(!array_key_exists($k, $partial), "and invents no {$k}");
}

check(NodeHealthProbe::facts_from_body('') === array(), 'an empty body contributes nothing');
check(NodeHealthProbe::facts_from_body('<html>not json</html>') === array(),
	'a web page contributes nothing');
check(NodeHealthProbe::facts_from_body('[1,2,3]') === array(),
	'a JSON array is not a health document');
check(NodeHealthProbe::facts_from_body(str_repeat('x', NodeHealthProbe::MAX_BODY_BYTES + 1)) === array(),
	'a body past the cap is not parsed at all');

// An endpoint is free to publish anything for its own operators. A key this
// plane cannot date or display would age in the blob as furniture.
$noise = NodeHealthProbe::facts_from_body(json_encode(array(
	'status' => 'ok', 'goroutines' => 41, 'nested' => array('a' => 1),
)));
check(!array_key_exists('goroutines', $noise), 'an unrecognised key is ignored');
check(!array_key_exists('nested', $noise), 'and so is a structured one');

// ---------------------------------------------------------------------------
section('check_status has no SSH implementation anywhere');

check(!method_exists('JobCommandBuilder', 'build_check_status_ssh'),
	'build_check_status_ssh no longer exists');
$transports = JobCommandBuilder::transports_for('check_status');
check(in_array('probe', $transports, true), 'check_status offers the probe transport');
check(!in_array('ssh', $transports, true), 'check_status offers no SSH transport',
	implode(', ', $transports));
check(JobCommandBuilder::build_check_status_probe(null) === array('probe' => 'check_status'),
	'the probe builder returns an envelope, not steps');

// ---------------------------------------------------------------------------
section('What SSH still owns');

// The inventory this migration is working through, derived from the code rather
// than counted by hand in a spec that goes stale.
//
// An operation is SSH-only when its single builder emits ssh steps and it has no
// primitive, api or probe variant to route to instead. The list may SHRINK as
// operations cross. If it GROWS this fails and names the newcomer, because a new
// SSH-only operation is a step backwards taken by accident.
//
// None is left. provision_ssl went to the agent; enable_agent and
// discover_nodes were deleted outright; the relay builders died with the ssh
// era (relay_without_a_shell.md) - a relay is born from user-data and never runs
// a job.
// A server's install is its own first boot (SiteRolloutPayload), and its
// root password was never taken over SSH, so nothing is left.
$expected_ssh_only = array();

$source   = file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
$suffixes = array('_ssh', '_api', '_primitive', '_probe');
preg_match_all('/function build_([a-z0-9_]+)\(/', $source, $m);

$variants = array();
$plain    = array();
foreach (array_unique($m[1]) as $name) {
	$is_variant = false;
	foreach ($suffixes as $suffix) {
		if (substr($name, -strlen($suffix)) === $suffix) {
			$variants[substr($name, 0, -strlen($suffix))][ltrim($suffix, '_')] = true;
			$is_variant = true;
		}
	}
	if (!$is_variant) { $plain[] = $name; }
}

$ssh_only = array();
foreach ($plain as $op) {
	if (!empty($variants[$op]) && array_diff(array_keys($variants[$op]), array('ssh'))) {
		continue; // it has somewhere else to go
	}
	if (preg_match('/function build_' . preg_quote($op, '/') . '\(.*?\n\t\}/s', $source, $body)
			&& strpos($body[0], "'type' => 'ssh'") !== false) {
		$ssh_only[] = $op;
	}
}
sort($ssh_only);
sort($expected_ssh_only);

check(!in_array('check_status', $ssh_only, true),
	'check_status is no longer among the operations SSH owns');
check($ssh_only === $expected_ssh_only,
	'the SSH-only inventory is exactly ' . count($expected_ssh_only) . ' operations',
	"expected:\n  " . implode("\n  ", $expected_ssh_only)
	. "\ngot:\n  " . implode("\n  ", $ssh_only));

// ---------------------------------------------------------------------------
section('A node on an IPv6 address is dialled like one on an IPv4 address');

require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/RunNodeUptimeChecks.php'));
$peer_cert = new ReflectionMethod('RunNodeUptimeChecks', 'fetch_peer_cert');
$cert_dir = sys_get_temp_dir() . '/jy_probe_cert_' . getmypid();
@mkdir($cert_dir, 0700, true);
harness_defer(function () use ($cert_dir) { @unlink($cert_dir . '/pem'); @rmdir($cert_dir); });
$pk = openssl_pkey_new(array('private_key_bits' => 2048));
$crt = openssl_csr_sign(openssl_csr_new(array('commonName' => 'node.example.test'), $pk), null, $pk, 5);
openssl_x509_export($crt, $crt_pem);
openssl_pkey_export($pk, $pk_pem);
file_put_contents($cert_dir . '/pem', $crt_pem . $pk_pem);
// One TLS service in a process of its own: it says its port, then answers one caller.
$tls = '$c = stream_context_create(array("ssl" => array("local_cert" => $argv[2])));'
	. '$s = stream_socket_server("ssl://" . $argv[1] . ":0", $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $c);'
	. 'if (!$s) { echo "0\n"; exit; } $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1), "\n";'
	. '@stream_socket_accept($s, 10); usleep(200000);';

foreach (array('127.0.0.1' => '127.0.0.1', '::1' => '[::1]') as $ip => $bound) {
	$listen = @stream_socket_server('tcp://' . $bound . ':0', $errno, $errstr);
	if ($listen === false) {
		harness_skip('dialling ' . $ip, 'this machine has no such loopback address');
		continue;
	}
	$name = (string)stream_socket_get_name($listen, false);
	$port = (int)substr($name, strrpos($name, ':') + 1);
	$at = new ManagedNode(NULL);
	$at->set('mgn_host', $ip);
	$at->set('mgn_uptime_tcp_port', $port);
	$r = NodeHealthProbe::tcp($at, 3);
	check($r['ok'] === true && ($r['measured']['port_reachable'] ?? 0) === $port, 'its TCP check finds the port open on ' . $ip, json_encode($r));
	fclose($listen);
	$r = NodeHealthProbe::tcp($at, 3);
	check($r['ok'] === false && $r['unresolvable'] === false && strpos((string)$r['message'], 'TCP ' . $bound . ':' . $port . ' ') === 0,
		'and names it when it is closed', (string)$r['message']);

	$child = proc_open(array(PHP_BINARY, '-r', $tls, '--', $bound, $cert_dir . '/pem'), array(1 => array('pipe', 'w')), $pipes);
	$tls_port = (int)trim((string)fgets($pipes[1]));
	$cert = $peer_cert->invoke(new RunNodeUptimeChecks(), $ip, 'node.example.test', $tls_port);
	check(is_array($cert) && ($cert['subject']['CN'] ?? '') === 'node.example.test' && !empty($cert['validTo_time_t']),
		'its certificate is read over ' . $ip . ', so its expiry is watched', json_encode($cert['subject'] ?? null));
	fclose($pipes[1]);
	proc_terminate($child);
	proc_close($child);
}

harness_finish();
