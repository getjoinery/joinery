<?php
/** @joinery-test
 * name: hosting_switch
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * Whether this management node sells hosting (SmHosting):
 *
 *   - with the setting off and nothing sold on record, it does not: the
 *     hosting pages have nothing to show, and the Provisioning page keeps only
 *     the cloud accounts its own servers are made and copied in
 *   - a provision an admin made (a site copy, an adoption) is not selling
 *   - a hosting order on record makes it a seller, setting or not
 *   - the setting on makes any site one
 *
 * Rows go to the test database and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/hosting_switch_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$sold = function () use ($db) {
	$n = 0;
	foreach (array("SELECT count(*) FROM cvp_customer_cloud_provisions WHERE cvp_origin IN ('order', 'buyer')",
			'SELECT count(*) FROM rdm_registered_domains', 'SELECT count(*) FROM svt_service_tenants',
			'SELECT count(*) FROM itx_instance_transfers', 'SELECT count(*) FROM htr_hosted_trials') as $sql) {
		$n += (int)$db->query($sql)->fetchColumn();
	}
	return $n;
};
/** A fresh in-use answer: it is kept for the request. */
$fresh = function () {
	$ref = new ReflectionProperty('SmHosting', 'in_use');
	$ref->setValue(null, null);
	return SmHosting::enabled();
};

harness_set_setting_mem(SmHosting::SETTING, '0');

// ---------------------------------------------------------------------------
section('Setting off, nothing sold: not a seller');

if ($sold() === 0) {
	check($fresh() === false, 'it does not sell hosting');
	check(strpos(SmHosting::off_text(), 'sells hosting') !== false, 'the page says which setting turns selling on');

	$_SERVER['REQUEST_METHOD'] = 'GET';
	require_once(PathHelper::getIncludePath('plugins/server_manager/logic/admin_provisioning_setup_logic.php'));
	$result = admin_provisioning_setup_logic(array('tab' => 'shop'));
	$data = $result->data ?? array();
	check(array_keys($data['tabs'] ?? array()) === array('hosting') || array_keys($data['tabs'] ?? array()) === array('hosting', 'cleanup'),
		'the Provisioning page keeps only the cloud accounts (and the test cleanup where a test account is held)',
		implode(',', array_keys($data['tabs'] ?? array())));
	check(($data['tab'] ?? '') === 'hosting', 'a selling tab asked for opens the cloud accounts instead', (string)($data['tab'] ?? ''));
	check(($data['page_title'] ?? '') === 'Cloud Accounts', 'the page is called Cloud Accounts', (string)($data['page_title'] ?? ''));

	// ---------------------------------------------------------------------------
	section('A provision an admin made is not selling');

	$owner = make_user('HostingSwitch');
	$admin = new CustomerCloudProvision(NULL);
	$admin->set('cvp_usr_user_id', $owner->key);
	$admin->set('cvp_origin', 'admin');
	$admin->set('cvp_domain', 'hosting-switch-admin.example.test');
	$admin->set('cvp_slug', 'hstswadmin');
	$admin->set('cvp_status', 'pending');
	$admin->prepare();
	$admin->save();
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $admin->key);
	check($fresh() === false, 'still not a seller');

	// ---------------------------------------------------------------------------
	section('A buyer\'s hosting order on record: a seller');

	$order = new CustomerCloudProvision(NULL);
	$order->set('cvp_usr_user_id', $owner->key);
	$order->set('cvp_origin', 'buyer');
	$order->set('cvp_domain', 'hosting-switch-order.example.test');
	$order->set('cvp_slug', 'hstsworder');
	$order->set('cvp_status', 'draft');
	$order->prepare();
	$order->save();
	harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $order->key);
	check($fresh() === true, 'it sells hosting');
	$order->permanent_delete();
	$fresh();
} else {
	harness_skip('setting off, nothing sold', 'the test database holds sold rows another suite left');
}

// ---------------------------------------------------------------------------
section('Setting on: a seller');

harness_set_setting_mem(SmHosting::SETTING, '1');
check($fresh() === true, 'it sells hosting');

// ---------------------------------------------------------------------------
section('A number of days or hours that deletes something is a whole number, or the shipped one');

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/SweepSiteDrafts.php'));
foreach (array(
	'server_manager_draft_days'               => array(array('SweepSiteDrafts', 'draft_days'), 14, 'a buyer\'s draft'),
	'server_manager_hosted_grace_days'        => array(array('HostedTrialSignals', 'grace_days'), 30, 'a site whose payment failed'),
	'server_manager_hosted_shelf_days'        => array(array('HostedTrialSignals', 'shelf_days'), 90, 'that site\'s backups'),
	'server_manager_test_cloud_max_age_hours' => array(array('TestCloudCleanup', 'max_age_hours'), 24, 'a test server'),
) as $name => list($read, $shipped, $what)) {
	$was = (string)get_setting_raw($name);
	harness_defer(function () use ($name, $was) { Setting::put($name, $was); });
	$got = array();
	foreach (array('45', '', '3 months', 'three', '0', '-1', '3.9') as $typed) {
		Setting::put($name, $typed);
		$got[] = call_user_func($read);
	}
	check($got === array(45, $shipped, $shipped, $shipped, $shipped, $shipped, $shipped), $what . ': a number counts, and anything else is the shipped ' . $shipped, json_encode($got));
	$errors = array();
	foreach (array('45', '', '3 months', '0', '-1', '1.5') as $typed) { $errors[] = count(SettingsWriter::validate(array($name => $typed))); }
	check($errors === array(0, 0, 1, 1, 1, 1), '  and the box takes nothing else', json_encode($errors));
}

section('The Provisioning page refuses words for those days, by the box\'s name');

require_once(__DIR__ . '/../../../tests/lib/logic.php');
$rows = function () use ($db) {
	return $db->query("SELECT stg_name, stg_value FROM stg_settings WHERE stg_name LIKE 'server_manager_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
};
Setting::put('server_manager_hosted_grace_days', '30');
Setting::put('server_manager_hosted_shelf_days', '90');
$before = $rows();
harness_defer(function () use ($before, $rows) {
	foreach ($rows() as $name => $value) {
		if (array_key_exists($name, $before) && $before[$name] !== $value) { Setting::put($name, (string)$before[$name]); }
	}
});
$boss = make_user('HostedDays', 10);
if (session_status() === PHP_SESSION_NONE) { @session_start(); }
$_SESSION['usr_user_id'] = (int)$boss->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
$session = SessionControl::get_instance();
$page = '/admin/server_manager/provisioning_setup';
$save = function (array $boxes) use ($session, $page): string {
	$session->mark_shown($session->get_messages($page));
	$session->clear_clearable_messages();
	harness_call_logic('plugins/server_manager/logic/admin_provisioning_setup_logic.php', 'admin_provisioning_setup_logic',
		array('action' => 'save_hosted') + $boxes, 'POST');
	$words = array();
	foreach ($session->get_messages($page) as $m) { $words[] = $m->message; }
	return implode(' | ', $words);
};
$said = $save(array('grace_days' => '30', 'shelf_days' => '3 months', 'send_allowance' => '777'));
check($rows() === $before, 'three months of backups is not saved as three days, nor is anything else on the form', $said);
check(strpos($said, 'Backup storage kept after non-payment (days): Enter a whole number of days') !== false, 'and the page names the box', $said);
$said = $save(array('grace_days' => '30', 'shelf_days' => '90', 'shelf_allowance_gb' => '1 TB', 'send_allowance' => '777'));
check($rows() === $before && strpos($said, 'Backup storage per customer (GB): Enter a whole number of GB') !== false,
	'nor is 1 TB of storage a customer saved as 1 GB', $said);
$said = $save(array('grace_days' => '', 'shelf_days' => ''));
check((string)get_setting_raw('server_manager_hosted_shelf_days') === '' && HostedTrialSignals::grace_days() === 30 && HostedTrialSignals::shelf_days() === 90,
	'cleared boxes are the shipped days', $said . ' ' . get_setting_raw('server_manager_hosted_shelf_days'));

harness_finish();
