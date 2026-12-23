<?php
/** @joinery-test
 * name: backups_resumed
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/data/managed_nodes_class.php, plugins/server_manager/includes/FleetBackupPolicy.php, plugins/server_manager/includes/RecoveryKeyFleet.php]
 */
/**
 * When a node's fleet backups become possible again, its next run is waited
 * for from that moment (NodeMonitorHealth::fleet_backup_health): saving the
 * node notes the time, whoever switched them on.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_hold_task_passes();

section('Saving a node notes when its backups became possible again');
$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('backups resumed'));
$node->set('mgn_slug', 'bre-' . getmypid());
$node->set('mgn_host', '203.0.113.32');
$node->set('mgn_web_root', '/var/www/html/bre/public_html');
$node->set('mgn_enabled', true);
$node->save();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
/** Save these on the node and say whether that started the wait again. */
$restarts = function (array $values) use ($node): bool {
	$node->load();
	$node->set('mgn_backups_resumed_time', null);
	$node->save();
	$node->load();
	foreach ($values as $column => $value) { $node->set($column, $value); }
	$node->save();
	$node->load();
	return trim((string)$node->get('mgn_backups_resumed_time')) !== '';
};
$key = fn(string $state) => json_encode(array('backup_recovery_state' => $state));
check(!$restarts(array('mgn_last_status_data' => $key('proven'), 'mgn_backup_recovery_fpr' => 'ab12')), 'a key first heard of as proven starts no wait');
check(!$restarts(array('mgn_backup_policy' => json_encode(array('enabled' => false)))), 'switching backups off starts none');
check($restarts(array('mgn_backup_policy' => null)), 'switching them back on does');
check(!$restarts(array('mgn_notes' => 'x')), 'another save does not');
check(!$restarts(array('mgn_enabled' => false)) && $restarts(array('mgn_enabled' => true)), 'nor does disabling the node; enabling it again does');
check(!$restarts(array('mgn_last_status_data' => $key('unproven'))) && $restarts(array('mgn_last_status_data' => $key('proven'))), 'a key becoming proven does');
check(!$restarts(array('mgn_last_status_data' => '{}')) && !$restarts(array('mgn_last_status_data' => $key('proven'))),
	'a status report without the key state starts nothing over');

section('Every reason a node is not backed up starts the wait again when it ends');
foreach (array(
	'Joinery checks skipped' => array(array('mgn_skip_joinery_checks' => true), array('mgn_skip_joinery_checks' => false)),
	'its agent moved to another management node' => array(array('mgn_agent_left_time' => gmdate('Y-m-d H:i:s'), 'mgn_agent_public_key' => null),
		array('mgn_agent_left_time' => null)),
	'still being installed' => array(array('mgn_install_state' => 'installing'), array('mgn_install_state' => null)),
	'no web root' => array(array('mgn_web_root' => null), array('mgn_web_root' => '/var/www/html/bre/public_html')),
	'in the trash' => array(array('mgn_delete_time' => gmdate('Y-m-d H:i:s')), array('mgn_delete_time' => null)),
) as $reason => list($off, $on)) {
	check(!$restarts($off) && $restarts($on), $reason);
}

section('A server its owner added waits from when its backups service became active');
$owner = make_user('BackupsResumed');
$site_host = 'bre-' . getmypid() . '.example.com';
$restarts(array('mgn_owner_usr_user_id' => (int)$owner->key, 'mgn_site_url' => 'https://' . $site_host));
$service = new ServiceTenant(NULL);
$service->set('svt_usr_user_id', (int)$owner->key);
$service->set('svt_service', ServiceTenant::SERVICE_SHELF);
$service->set('svt_state', ServiceTenant::STATE_UNPAID);
$service->set('svt_slug', 'bre' . getmypid());
$service->set('svt_host', $site_host);
$service->save();
harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $service->key);
$waits = function () use ($node): bool { $node->load(); return trim((string)$node->get('mgn_backups_resumed_time')) !== ''; };
$restarts(array());
check(!$waits(), 'an unpaid one starts nothing');
$service->set('svt_state', ServiceTenant::STATE_ACTIVE);
$service->save();
check($waits(), 'paid for and active, it does');
$restarts(array());
$service->set('svt_notice', 'x');
$service->save();
check(!$waits(), 'another save of an active one does not');

harness_finish();
