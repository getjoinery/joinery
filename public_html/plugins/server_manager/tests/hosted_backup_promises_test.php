<?php
/** @joinery-test
 * name: hosted_backup_promises
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/includes/NodeBackupShelf.php, plugins/server_manager/includes/provisioning/HostingBuyerNotices.php, plugins/server_manager/includes/fulfillment_providers/CustomerCloudFulfillment.php, plugins/server_manager/logic/profile_sites_logic.php, plugins/server_manager/migrations/migrations.php, plugins/server_manager/plugin.json, includes/HostedPlanNotice.php]
 */
/**
 * A hosted site has backups only once its owner has a recovery key. Everything
 * said when hosting ends (the cancel question, three emails, Your Sites, the
 * notice asking staff to delete the server, the site's own banner) promises a
 * backup only where one is stored, and says plainly where none is.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_hold_task_passes();
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/profile_sites_logic.php'));

$run = getmypid() . '-' . random_int(1000, 9999);
$buyer = make_user('BackupPromises');

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('backup promises'));
$node->set('mgn_slug', 'hbp-' . $run);
$node->set('mgn_host', '203.0.113.31');
$node->set('mgn_enabled', false);
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);

$order = new Order(NULL);
$order->set('ord_usr_user_id', $buyer->key);
$order->save();
$order->load();
harness_register_row('ord_orders', 'ord_order_id', $order->key);
$item = new OrderItem(NULL);
$item->set('odi_ord_order_id', $order->key);
$item->set('odi_pro_product_id', 999999002);
$item->set('odi_usr_user_id', $buyer->key);
$item->set('odi_price', '12.99');
$item->set('odi_status', OrderItem::STATUS_PAID);
$item->set('odi_is_subscription', true);
$item->set('odi_subscription_status', 'active');
$item->set('odi_subscription_period_end', gmdate('Y-m-d H:i:s', time() + 20 * 86400));
$item->save();
$item->load();
harness_register_row('odi_order_items', 'odi_order_item_id', $item->key);

$site = new CustomerCloudProvision(NULL);
$site->set('cvp_origin', 'buyer');
$site->set('cvp_usr_user_id', $buyer->key);
$site->set('cvp_domain', 'hbp-' . $run . '.example.com');
$site->set('cvp_slug', 'hbp-' . $run);
$site->set('cvp_status', 'done');
$site->set('cvp_hosting_mode', 'operator');
$site->set('cvp_buyer_email', 'hbp-' . $run . '@example.com');
$site->set('cvp_external_order_item_id', (int)$item->key);
$site->set('cvp_mgn_managed_node_id', (int)$node->key);
$site->save();
$site->load();
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', $site->key);

$trial = new HostedTrial(NULL);
$trial->set('htr_cvp_customer_cloud_provision_id', (int)$site->key);
$trial->set('htr_state', HostedTrial::STATE_SHUTDOWN);
$trial->set('htr_shelf_ends_time', gmdate('Y-m-d H:i:s', time() + 80 * 86400));
$trial->set('htr_shutdown_time', gmdate('Y-m-d H:i:s'));
$trial->save();
$trial->load();
harness_register_row('htr_hosted_trials', 'htr_hosted_trial_id', $trial->key);

/** The site's node says a backup was last stored at $when, or that none ever was. */
$stored = function (?string $when) use ($node) {
	$node->set('mgn_backup_shelf_newest_time', $when);
	$node->save();
};
$session = SessionControl::get_instance();
$provider = new CustomerCloudFulfillment();

// ---------------------------------------------------------------------------
section('With no backup stored, nothing promises one');
$stored(null);
$ask = $provider->cancelNotice($item);
check(strpos($ask, 'No backup of it is stored yet') !== false && strpos($ask, 'are kept') === false, 'the cancel question says so', $ask);
check(profile_sites_plan_line($trial, $item, $session) === 'Shut down', 'Your Sites says it is shut down, and no more');
$note = NodeBackupShelf::kept_note($site, (string)$trial->get('htr_shelf_ends_time'));
check($note === 'No backup of it is stored: what is on the server is the only copy.', 'whoever is asked to delete the server is told it holds the only copy', $note);
$due = HostingBuyerNotices::due($site, $item);
check(reset($due)['kind'] === 'shut_down' && reset($due)['vars']['has_backups'] === false, 'the emails are told there is none');
$no_server = new CustomerCloudProvision(NULL);
check(!NodeBackupShelf::of_site($no_server), 'a site with no server yet has none');

section('With one stored, they say until when');
$stored(gmdate('Y-m-d H:i:s', time() - 3600));
$ask = $provider->cancelNotice($item);
check(strpos($ask, 'Its backups are kept for ' . HostedTrialSignals::shelf_days() . ' days') !== false && strpos($ask, 'No backup') === false, 'the cancel question', $ask);
$line = profile_sites_plan_line($trial, $item, $session);
check(strpos($line, 'Shut down. Backups kept until ') === 0 && strlen($line) > strlen('Shut down. Backups kept until '), 'Your Sites', $line);
$note = NodeBackupShelf::kept_note($site, '2027-03-01 00:00:00');
check($note === 'Their backups are kept until 2027-03-01 00:00:00.', 'the notice to staff', $note);
$due = HostingBuyerNotices::due($site, $item);
check(reset($due)['vars']['has_backups'] === true, 'and the emails are told there is one');

section('Once pruned, nothing is promised');
$trial->set('htr_shelf_ends_time', null);
check(profile_sites_plan_line($trial, $item, $session) === 'Shut down', 'no keep-date is left standing with nothing after it');

// ---------------------------------------------------------------------------
section('The notices to staff carry it');
$signals = json_decode((string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/plugin.json')), true)['signals'];
foreach (array('hosted.deletion_required', 'hosted.instance_gone', 'hosted.container_held') as $name) {
	check(isset($signals[$name]['payload']['backups']) && strpos($signals[$name]['notify']['body_template'], '{backups}') !== false
		&& strpos($signals[$name]['notify']['body_template'], 'backups are kept') === false, $name . ' says what is stored, not a fixed promise');
}

// ---------------------------------------------------------------------------
section('The three emails, as a new site installs them');
$db = DbConnector::get_instance()->get_db_link();
$names = array('hosting_cancel_scheduled', 'hosting_grace_ended', 'hosting_shut_down');
$migrations = array();
foreach (require(PathHelper::getIncludePath('plugins/server_manager/migrations/migrations.php')) as $m) { $migrations[$m['id']] = $m['up']; }
$dbc = DbConnector::get_instance();
$vars = array('buyer_name' => 'Ann', 'domain' => 'ann.example.com', 'support_email' => 'help@example.com', 'period_end' => 'May 1, 2027',
	'grace_ends' => 'June 1, 2027', 'shelf_ends' => 'July 30, 2027', 'shelf_days' => '90', 'subscriptions_url' => 'https://example.com/s');
$render = function (string $name, bool $has) use ($vars): string {
	$t = new EmailTemplateRenderer($name);
	$t->fill_template($vars + array('has_backups' => $has));
	return (string)$t->getHtml();
};
$db->beginTransaction();
try {
	$db->exec("DELETE FROM emt_email_templates WHERE emt_name IN ('" . implode("','", $names) . "')");
	$migrations['sm_032_hosting_buyer_notice_templates']($dbc);
	$migrations['sm_046_cancel_email_names_the_period_only']($dbc);
	$migrations['sm_047_buyer_emails_promise_only_stored_backups']($dbc);
	$first = $db->query("SELECT string_agg(emt_body, '|' ORDER BY emt_name) FROM emt_email_templates WHERE emt_name LIKE 'hosting_%'")->fetchColumn();
	$migrations['sm_047_buyer_emails_promise_only_stored_backups']($dbc);
	check($first === $db->query("SELECT string_agg(emt_body, '|' ORDER BY emt_name) FROM emt_email_templates WHERE emt_name LIKE 'hosting_%'")->fetchColumn(),
		'rewording twice is rewording once');
	foreach ($names as $name) {
		$with = $render($name, true);
		$without = $render($name, false);
		check(strpos($with, 'Its backups are kept') !== false && strpos($with, 'No backup') === false, $name . ' names the backups a site has');
		check(strpos($without, 'No backup of it is stored') !== false && strpos($without, 'Its backups') === false
			&& strpos($without, 'recovery key') === false, $name . ' says a site without one has none');
		check(strpos($with . $without, 'has_backups') === false && strpos($with . $without, '{') === false, $name . ' shows no template mark', $without);
	}
	// An operator's own wording stays theirs.
	$db->exec("UPDATE emt_email_templates SET emt_body = 'Our own words.' WHERE emt_name = 'hosting_shut_down'");
	$migrations['sm_047_buyer_emails_promise_only_stored_backups']($dbc);
	check($db->query("SELECT emt_body FROM emt_email_templates WHERE emt_name = 'hosting_shut_down'")->fetchColumn() === 'Our own words.',
		'a reworded template is left alone');
} finally {
	$db->rollBack();
}

// ---------------------------------------------------------------------------
section('The site\'s own banner');
$wording = new ReflectionMethod('HostedPlanNotice', 'wording');
foreach (array('grace', 'shutdown') as $state) {
	$has = implode(' ', $wording->invoke(null, $state, 'on May 1, 2027', false));
	$none = implode(' ', $wording->invoke(null, $state, 'on May 1, 2027', true));
	check(stripos($has, 'backups are') !== false && stripos($none, 'backup') === false, $state . ': a site with no recovery key is promised nothing', $none);
}

harness_finish();
