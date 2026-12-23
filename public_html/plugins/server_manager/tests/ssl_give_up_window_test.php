<?php
/** @joinery-test
 * name: ssl_give_up_window
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * Giving up on a certificate, and trying again (ProvisionPendingSsl).
 *
 * After 16 hours of failed attempts the plane gives up and the node reads
 * failed. Pressing Provision SSL on its page starts it again with 16 hours of
 * its own: counted from the first attempt ever, it got a single try and read
 * failed again. No job reaches an agent here, and names resolve from a stand-in.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/ssl_give_up_window_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../../../tests/lib/dns_fixtures.php');

const SGW_DOMAIN = 'ssl-give-up.example';

// The domain points at another server: nothing is dispatched, a press is a wait.
DnsResolver::setBackend(new FakeDnsBackend(array(
	SGW_DOMAIN . '|' . DNS_A    => array(array('type' => 'A', 'ip' => '198.51.100.9')),
	SGW_DOMAIN . '|' . DNS_AAAA => array(),
)));
harness_defer(function () { DnsResolver::clearBackend(); });

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('ssl give up'));
$node->set('mgn_slug', 'harnesstest-sgw-' . bin2hex(random_bytes(3)));
$node->set('mgn_host', '192.0.2.46');
$node->set('mgn_ssh_user', 'root');
$node->set('mgn_site_url', 'https://' . SGW_DOMAIN);
$node->set('mgn_enabled', true);
$node->set('mgn_ssl_state', 'pending');
$node->save();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);

/** A certificate attempt that failed $hours ago. */
$failed = function (float $hours) use ($node): ManagementJob {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', $node->key);
	$j->set('mjb_job_type', ProvisionPendingSsl::JOB_CERTIFICATE);
	$j->set('mjb_status', 'failed');
	$j->set('mjb_commands', json_encode(array('primitive' => 'provision_certificate', 'params' => new stdClass(), 'steps' => array())));
	$j->set('mjb_parameters', json_encode(array('for_node_id' => (string)$node->key)));
	$j->set('mjb_total_steps', 1);
	$j->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - (int)($hours * 3600)));
	$j->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - (int)($hours * 3600) + 30));
	$j->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
	return $j;
};
/** One hourly pass over the node; the state it leaves. */
$pass = function () use ($node): string {
	(new ReflectionMethod('ProvisionPendingSsl', 'advance_primitive_ssl'))->invoke(new ProvisionPendingSsl(),
		DbConnector::get_instance()->get_db_link(), $node, SGW_DOMAIN, '192.0.2.46', false);
	return (string)(new ManagedNode($node->key, TRUE))->get('mgn_ssl_state');
};
/** The button on the node's page. */
$press = function () use ($node): void {
	ProvisionPendingSsl::begin_chain($node, SGW_DOMAIN, User::USER_SYSTEM);
	$node->set('mgn_ssl_state', 'pending');
	$node->save();
};

section('Sixteen hours of failures');
$failed(40);
check($pass() === 'failed', 'the plane gives up');

section('Tried again');
$press();
$failed(2);
check($pass() === 'pending', 'a failed attempt after the press is one of its own 16 hours, not the last try');

section('Pressed again before it gave up');
$failed(30);
$press();
$failed(1.5);
check($pass() === 'pending', 'a press while it was still trying starts the 16 hours again too');

section('Pressed while an attempt is under way');
$finished = $failed(0.5);
$under_way = $failed(0.01);
$under_way->set('mjb_status', 'running');
$under_way->set('mjb_completed_time', null);
$under_way->save();
$press();
$marked = function (ManagementJob $j): bool {
	$p = (new ManagementJob($j->key, TRUE))->get('mjb_parameters');
	return !empty((is_string($p) ? json_decode($p, true) : $p)[ProvisionPendingSsl::ATTEMPTS_END]);
};
check($marked($finished) && !$marked($under_way), 'the mark goes on the newest finished job; the one its agent is writing is left alone');

section('State set back by something else');
$node->set('mgn_ssl_state', 'pending');
$node->save();
foreach (new MultiManagementJob(array('mjb_mgn_managed_node_id' => $node->key)) as $j) { $j->permanent_delete(); }
$failed(50);
check($pass() === 'failed', 'given up once more');
$node->set('mgn_ssl_state', 'pending');
$node->save();
$failed(1.1);
check($pass() === 'pending', 'a node put back to pending without the button has its 16 hours as well');

harness_finish();
