<?php
/** @joinery-test
 * name: ssl_not_issued_incident
 * tier: db
 * env: any
 * needs: []
 */
/**
 * A pending node whose certificate attempt finished on something only a
 * person can change is the incident plane:ssl_not_issued
 * (IncidentSourceSslNotIssued, ProvisionPendingSsl::waiting_on_someone()),
 * never an email. A retry under way keeps it standing; a newer attempt
 * that issued, ended otherwise, or stopped at its probe over half an hour
 * ago clears it, as does a node no longer pending.
 *
 * Run: php plugins/server_manager/tests/ssl_not_issued_incident_test.php
 *
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

section('The source is registered');
check(isset(IncidentSources::all()[IncidentSourceSslNotIssued::NAME]), IncidentSourceSslNotIssued::NAME . ' is registered');

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('ssl not issued'));
$node->set('mgn_slug', 'harnesstest-ssl-' . bin2hex(random_bytes(3)));
$node->set('mgn_host', '192.0.2.45');
$node->set('mgn_ssh_user', 'root');
$node->set('mgn_site_url', 'https://ssl-not-issued.example');
$node->set('mgn_enabled', true);
$node->set('mgn_ssl_state', 'pending');
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);

$job = function (string $status, string $output, int $age, string $type = '') use ($node) {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', $node->key);
	$j->set('mjb_job_type', $type !== '' ? $type : ProvisionPendingSsl::JOB_CERTIFICATE);
	$j->set('mjb_status', $status);
	$j->set('mjb_commands', json_encode(array('primitive' => 'provision_certificate', 'params' => new stdClass(), 'steps' => array())));
	$j->set('mjb_parameters', json_encode(array('for_node_id' => (string)$node->key)));
	$j->set('mjb_total_steps', 1);
	$j->set('mjb_output', $output);
	$j->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - $age));
	if ($status !== 'pending' && $status !== 'running') { $j->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - $age + 30)); }
	$j->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $j->key);
	return $j;
};
$src = new IncidentSourceSslNotIssued();

section('Only an attempt that needs a person is an incident');
check($src->evaluate($node) === null, 'a pending node with no attempt yet is not');
$job('completed', 'HTTP-01 failed: timeout', 9000);
check($src->evaluate($node) === null, 'an attempt that may go differently next time is not');
$needs = $job('completed', 'No origin cert issued. No retry timer could be armed', 8000);
$r = $src->evaluate($node);
check(is_array($r) && $r['severity'] === IncidentRecord::SEVERITY_WARNING
	&& strpos($r['title'], 'SSL was not issued for ssl-not-issued.example') === 0
	&& strpos((string)$r['detail']['What happened'], 'retry timer') !== false
	&& $r['detail']['Attempt'] === 'management job ' . $needs->key,
	'a finished attempt only a person can fix is a warning naming the domain, what happened and the attempt', json_encode($r));

section('A retry under way keeps it standing');
$running = $job('running', '', 60);
$r = $src->evaluate($node);
check(is_array($r) && $r['detail']['Attempt'] === 'management job ' . $needs->key, 'a newer attempt still running keeps the incident, on the finished attempt', json_encode($r));
$running->set('mjb_status', 'completed');
$running->set('mjb_output', 'Issued LE certificate for ssl-not-issued.example');
$running->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$running->save();
check($src->evaluate($node) === null && $src->cleared_text($node) === 'A later attempt issued the certificate.',
	'a newer attempt that issued clears it, and says so');

section('A newer attempt that stops at its probe');
// Jobs are read in the order they were made: the issued attempt goes back
// before this section's own.
$running->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - 20000));
$running->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - 19900));
$running->save();
$job('completed', 'configtest failed', 7200);
$probe = $job('failed', 'probe could not be placed', 600, ProvisionPendingSsl::JOB_PROBE_PLACE);
check(is_array($src->evaluate($node)), 'within half an hour it is still taken as under way: the incident stands');
$probe->set('mjb_create_time', gmdate('Y-m-d H:i:s', time() - 7000));
$probe->set('mjb_completed_time', gmdate('Y-m-d H:i:s', time() - 6900));
$probe->save();
check($src->evaluate($node) === null && strpos($src->cleared_text($node), 'stopped before its certificate step') !== false,
	'after it, the attempt ended before its certificate step: cleared, and the routing wait is named');

section('The node stops pending');
$job('completed', 'configtest failed', 0);
check(is_array($src->evaluate($node)), 'a newer attempt that needs a person raises it again');
$node->set('mgn_ssl_state', 'active');
$node->save();
check($src->evaluate($node) === null && $src->cleared_text($node) === 'The node is no longer waiting for its certificate.',
	'a node no longer pending is not, and says why it cleared');

section('No email');
$task = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionPendingSsl.php'));
check(strpos($task, 'send_certificate_alert') === false && strpos($task, 'SSL not issued') === false,
	'ProvisionPendingSsl sends no certificate email');

harness_finish();
