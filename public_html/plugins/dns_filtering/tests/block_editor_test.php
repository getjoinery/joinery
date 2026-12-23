<?php
/** @joinery-test
 * name: dns_block_editor
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * What a member's block editor and device page save, through their logic as web
 * POSTs:
 *   - a save changes only the categories the form could edit: a locked day keeps
 *     the lifestyle filters, a lost plan keeps the ad and malware ones, and a
 *     category the editor never shows keeps its rule;
 *   - a rule row carries its own id, so its Delete button removes it;
 *   - a custom rule is stored as the bare host in lower case, and the migration
 *     puts right the stored ones that are not;
 *   - a device's new time zone reaches its schedules in the same save;
 *   - the 24 hours after a device is created or activated are 24 real hours.
 *
 * Run: php tests/run.php --filter=dns_block_editor
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$run_id = strtoupper(LibraryFunctions::random_string(6));
$member = make_user('SdEditor' . $run_id, 0);
$member_id = (int)$member->key;

$tier = new SubscriptionTier(NULL);
$tier->set('sbt_name', 'SdEditor ' . $run_id);
$tier->set('sbt_display_name', 'SdEditor ' . $run_id);
$tier->set('sbt_tier_level', 1);
$tier->set('sbt_features', json_encode(array()));
$tier->set('sbt_is_active', true);
$tier->save();
$tier->load();
$group_id = (int)$tier->get('sbt_grp_group_id');
$tier_id  = (int)$tier->key;
harness_defer(function () use ($group_id, $tier_id, $member_id) {
	$db = DbConnector::get_instance()->get_db_link();
	$blocks = 'SELECT sdb_scheduled_block_id FROM sdb_scheduled_blocks JOIN sdd_devices ON sdd_device_id = sdb_sdd_device_id WHERE sdd_usr_user_id = ' . $member_id;
	$db->exec("DELETE FROM sbf_scheduled_block_filters WHERE sbf_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sbs_scheduled_block_services WHERE sbs_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sdb_scheduled_blocks WHERE sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sdd_devices WHERE sdd_usr_user_id = $member_id");
	$db->prepare('DELETE FROM grm_group_members WHERE grm_grp_group_id=?')->execute(array($group_id));
	$db->prepare('DELETE FROM sbt_subscription_tiers WHERE sbt_subscription_tier_id=?')->execute(array($tier_id));
	$db->prepare("DELETE FROM cht_change_tracking WHERE cht_entity_type='subscription_tier' AND cht_entity_id=?")->execute(array($tier_id));
	$db->prepare('DELETE FROM grp_groups WHERE grp_group_id=?')->execute(array($group_id));
});
$gm = new GroupMember(NULL);
$gm->set('grm_grp_group_id', $group_id);
$gm->set('grm_foreign_key_id', $member_id);
$gm->save();

/** The member's plan, with or without the ad and malware filters. */
function be_plan(bool $advanced): void {
	global $tier_id, $member_id;
	DbConnector::get_instance()->get_db_link()->prepare('UPDATE sbt_subscription_tiers SET sbt_features = ? WHERE sbt_subscription_tier_id = ?')
		->execute(array(json_encode(array(
			'dns_filtering_scrolldaddy_max_devices' => 5,
			'dns_filtering_scrolldaddy_max_scheduled_blocks' => 5,
			'dns_filtering_scrolldaddy_custom_rules' => true,
			'dns_filtering_scrolldaddy_advanced_filters' => $advanced,
		)), $tier_id));
	SubscriptionTier::clearUserCache($member_id);
}
be_plan(true);

$previous_method = $_SERVER['REQUEST_METHOD'] ?? null;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/profile/dns_filtering/scheduled_block_edit';
Access::$sapi = 'fpm-fcgi';
$session = SessionControl::get_instance();
$session->set_api_user($member_id, null, 0);
harness_defer(function () use ($previous_method, $session) {
	Access::$sapi = PHP_SAPI;
	if ($previous_method === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $previous_method;
	$session->clear_api_user();
	$_POST = array();
});
foreach (array('device_edit', 'scheduled_block_edit', 'block_rule_add', 'block_rule_delete') as $action) {
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/' . $action . '_logic.php'));
}

/** Run one page's logic with what its form sent; the result, or the exception's text. */
function be_post(string $logic, array $post) {
	$_POST = $post;
	try {
		return $logic($post);
	} catch (Throwable $e) {
		return get_class($e) . ': ' . $e->getMessage();
	} finally {
		$_POST = array();
	}
}

/** A block's rules: key => action, filters and services together. */
function be_rules(int $block_id): array {
	$q = DbConnector::get_instance()->get_db_link()->query("SELECT sbf_filter_key, sbf_action FROM sbf_scheduled_block_filters WHERE sbf_sdb_scheduled_block_id = $block_id
		UNION ALL SELECT sbs_service_key, sbs_action FROM sbs_scheduled_block_services WHERE sbs_sdb_scheduled_block_id = $block_id");
	$rules = $q->fetchAll(PDO::FETCH_KEY_PAIR);
	ksort($rules);
	return array_map('intval', $rules);
}

/** Set a block's rules outright. */
function be_set_rules(int $block_id, array $filters, array $services): void {
	$db = DbConnector::get_instance()->get_db_link();
	$db->exec("DELETE FROM sbf_scheduled_block_filters WHERE sbf_sdb_scheduled_block_id = $block_id");
	$db->exec("DELETE FROM sbs_scheduled_block_services WHERE sbs_sdb_scheduled_block_id = $block_id");
	$f = $db->prepare('INSERT INTO sbf_scheduled_block_filters (sbf_sdb_scheduled_block_id, sbf_filter_key, sbf_action) VALUES (?, ?, 0)');
	foreach ($filters as $key) $f->execute(array($block_id, $key));
	$s = $db->prepare('INSERT INTO sbs_scheduled_block_services (sbs_sdb_scheduled_block_id, sbs_service_key, sbs_action) VALUES (?, ?, 0)');
	foreach ($services as $key) $s->execute(array($block_id, $key));
}

/** Whether the device's lifestyle filters may be edited, with its times moved back. */
function be_editable(int $device_id, string $created_ago, string $activated_ago): bool {
	DbConnector::get_instance()->get_db_link()->prepare("UPDATE sdd_devices SET sdd_create_time = (now() AT TIME ZONE 'UTC') - ?::interval,
		sdd_activate_time = (now() AT TIME ZONE 'UTC') - ?::interval WHERE sdd_device_id = ?")->execute(array($created_ago, $activated_ago, $device_id));
	return (new SdDevice($device_id, TRUE))->are_filters_editable();
}

// A zone where today is not Sunday, so the lock holds whatever day this runs.
$locked_zone = null;
foreach (array('Pacific/Kiritimati', 'Pacific/Pago_Pago') as $zone) {
	if ((new DateTime('now', new DateTimeZone($zone)))->format('l') !== 'Sunday') { $locked_zone = $zone; break; }
}

section('fixture: a device whose member chose Sundays only, and a schedule on it');
$result = be_post('device_edit_logic', array('device_name' => 'Phone', 'device_type' => 'mobile-ios',
	'sdd_timezone' => $locked_zone, 'sdd_allow_device_edits' => 0));
$device_id = (int)$db->query("SELECT max(sdd_device_id) FROM sdd_devices WHERE sdd_usr_user_id = $member_id")->fetchColumn();
check($device_id > 0, 'the device is made', is_string($result) ? $result : '');
$schedule = array('action' => 'edit', 'device_id' => $device_id, 'sdb_name' => 'Nights',
	'start_time' => '21:00', 'end_time' => '07:00', 'days_blocked' => array('mon', 'tue'));
$result = be_post('scheduled_block_edit_logic', $schedule);
$block_id = (int)$db->query("SELECT max(sdb_scheduled_block_id) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id AND sdb_is_always_on = FALSE")->fetchColumn();
check($block_id > 0, 'and its schedule', is_string($result) ? $result : '');
$schedule['block_id'] = $block_id;

section('the 24 hours after a device is created or activated');
check(be_editable($device_id, '23 hours', '30 days'), 'made 23 hours ago: filters may be edited');
check(!be_editable($device_id, '25 hours', '25 hours'), 'made and activated 25 hours ago: they may not');
check(be_editable($device_id, '30 days', '1 hour'), 'activated an hour ago: they may');
check(!be_editable($device_id, '30 days', '30 days'), 'both long ago: they may not');
$fresh = SdDevice::createDevice(new SdDevice(NULL), $member, array('device_name' => 'Tablet', 'device_type' => 'mobile-ios',
	'sdd_timezone' => $locked_zone, 'sdd_allow_device_edits' => 0));
check($fresh->are_filters_editable(), 'a device answers so before it is read back, as the app is told on making one');

section('a save on a locked day');
$lifestyle = array('porn', 'gambling');
be_set_rules($block_id, array_merge($lifestyle, array('ads', 'malware', 'noai')), array('reddit', 'spotify'));
$before = be_rules($block_id);
// The page sends the ad and malware rows, and nothing for the disabled ones.
$result = be_post('scheduled_block_edit_logic', $schedule + array('rule_ads' => '0', 'rule_malware' => '0'));
check($result instanceof LogicResult && be_rules($block_id) === $before, 'changes no filter the member did not touch', json_encode(be_rules($block_id)));
be_post('scheduled_block_edit_logic', $schedule + array('rule_ads' => '1'));
check(be_rules($block_id) === array_diff_key(array_merge($before, array('ads' => 1)), array('malware' => 0)),
	'an ad filter set to Allow and a malware filter taken off are saved, and nothing else moves', json_encode(be_rules($block_id)));

section('a save when the member may edit');
$db->exec("UPDATE sdd_devices SET sdd_allow_device_edits = 1 WHERE sdd_device_id = $device_id");
be_set_rules($block_id, array('porn', 'gambling', 'ads', 'noai'), array('reddit', 'spotify'));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_ads' => '0'));
$rules = be_rules($block_id);
check(!isset($rules['gambling']) && !isset($rules['reddit']), 'a filter taken off the list is removed', json_encode($rules));
check(isset($rules['porn'], $rules['ads']), 'one left on it stays', json_encode($rules));
check(isset($rules['noai'], $rules['spotify']), 'and a category the editor never shows keeps its rule', json_encode($rules));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_ads' => '0', 'rule_noai' => ''));
check(!isset(be_rules($block_id)['noai']), 'unless it is sent as empty, which removes it');

section('a save after the plan lost the ad and malware filters');
be_plan(false);
be_set_rules($block_id, array('porn', 'ads', 'ads_small', 'malware', 'typo'), array());
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0'));
$rules = be_rules($block_id);
check(array_keys($rules) === array('ads', 'ads_small', 'malware', 'porn', 'typo'), 'keeps every one of them', json_encode($rules));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'remove_advanced_keys' => array('ads', 'malware', 'porn')));
$rules = be_rules($block_id);
check(!isset($rules['ads']) && !isset($rules['malware']), 'the Remove button takes off an ad filter and a malware filter', json_encode($rules));
check(isset($rules['ads_small'], $rules['typo'], $rules['porn']), 'and nothing else', json_encode($rules));
be_plan(true);

section('a custom rule is stored as its bare host');
foreach (array('https://www.Reddit.com/' => 'www.reddit.com', 'YouTube.com' => 'youtube.com', 'example.com.' => 'example.com',
	'HTTPS://news.example.com:8443/a?b=c' => 'news.example.com') as $typed => $stored) {
	$result = be_post('block_rule_add_logic', array('block_id' => $block_id, 'hostname' => $typed, 'action' => 0));
	$data = $result instanceof LogicResult ? $result->data : array();
	$row = $db->query('SELECT sbr_hostname FROM sbr_scheduled_block_rules WHERE sbr_scheduled_block_rule_id = ' . (int)($data['rule_id'] ?? 0))->fetchColumn();
	check($row === $stored && ($data['hostname'] ?? '') === $stored, "$typed is stored and answered as $stored", json_encode(array($row, $data)));
}
$result = be_post('block_rule_add_logic', array('block_id' => $block_id, 'hostname' => 'not a host', 'action' => 0));
check($result instanceof LogicResult && (string)$result->error !== '', 'text with no hostname in it is refused');

section('the editor page lists each rule under its own id');
$render = function () use ($device_id, $block_id) {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET = array('device_id' => $device_id, 'block_id' => $block_id);
	SessionControl::get_instance()->clear_api_user();
	$held = $_SESSION ?? array();
	$_SESSION['usr_user_id'] = $GLOBALS['member_id'];
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = 0;
	$is_valid_page = true;   // as the router sets it
	ob_start();
	try {
		require(PathHelper::getIncludePath('plugins/dns_filtering/views/profile/scheduled_block_edit.php'));
		return (string)ob_get_contents();
	} catch (Throwable $e) {
		return get_class($e) . ': ' . $e->getMessage();
	} finally {
		ob_end_clean();
		$_SESSION = $held;
		$_GET = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		SessionControl::get_instance()->set_api_user($GLOBALS['member_id'], null, 0);
	}
};
$html = $render();
$ids = $db->query("SELECT sbr_scheduled_block_rule_id FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $block_id ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
preg_match_all('/<button[^>]*sd-rule-delete[^>]*data-rule-id="([^"]*)"/', $html, $m);
$drawn = $m[1];
sort($drawn);
check(count($ids) === 4 && $drawn == $ids, 'every Delete button carries its rule\'s id', json_encode(array('drawn' => $drawn, 'stored' => $ids)) . (count($drawn) ? '' : ' ' . substr(strip_tags($html), 0, 300)));
$result = be_post('block_rule_delete_logic', array('rule_id' => $drawn[0] ?? ''));
check($result instanceof LogicResult && (string)$result->error === ''
	&& (int)$db->query("SELECT count(*) FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $block_id")->fetchColumn() === 3,
	'and pressing it removes that rule', $result instanceof LogicResult ? (string)$result->error : $result);

section('the migration puts stored hostnames right');
$up = null;
foreach (require(PathHelper::getIncludePath('plugins/dns_filtering/migrations/migrations.php')) as $migration) {
	if ($migration['id'] === 'sbr_001_clean_hostnames') $up = $migration['up'];
}
check($up !== null, 'the migration is declared');
$db->exec("DELETE FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $block_id");
$always_on_id = (int)$db->query("SELECT sdb_scheduled_block_id FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id AND sdb_is_always_on")->fetchColumn();
$add = $db->prepare('INSERT INTO sbr_scheduled_block_rules (sbr_sdb_scheduled_block_id, sbr_hostname, sbr_is_active, sbr_action) VALUES (?, ?, 1, ?)');
foreach (array(
	array($block_id, 'reddit.com', 1), array($block_id, 'Reddit.com/r/all', 0),   // one in effect, one that never matched
	array($block_id, 'x.com/', 1), array($block_id, 'https://X.com', 0),          // two that never matched
	array($block_id, 'tiktok.com', 0), array($block_id, 'not a host', 0),
	array($always_on_id, 'Reddit.com/r/all', 0),                                  // another block: a rule of its own
) as $row) $add->execute($row);
$stored = function () use ($db, $block_id, $always_on_id) {
	return $db->query("SELECT CASE WHEN sbr_sdb_scheduled_block_id = $always_on_id THEN 'always ' ELSE '' END || sbr_hostname || ' ' || sbr_action
		FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id IN ($block_id, $always_on_id) ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
};
$wanted = array('always reddit.com 0', 'not a host 0', 'reddit.com 1', 'tiktok.com 0', 'x.com 0');
if ($up !== null) $up(DbConnector::get_instance());
$got = $stored();
sort($got);
check($got === $wanted, 'a pasted address becomes its host; a host its block already has a rule for gets no second one', json_encode($got));
if ($up !== null) $up(DbConnector::get_instance());
$got = $stored();
sort($got);
check($got === $wanted, 'and running it again changes nothing', json_encode($got));

section('a new time zone reaches the device\'s schedules');
$zones = function () use ($db, $device_id) {
	return $db->query("SELECT COALESCE(sdb_schedule_timezone, '-') FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id ORDER BY sdb_is_always_on")->fetchAll(PDO::FETCH_COLUMN);
};
check($zones() === array($locked_zone, '-'), 'fixture: the schedule carries the device\'s zone, the always-on block none', json_encode($zones()));
$result = be_post('device_edit_logic', array('device_id' => $device_id, 'device_name' => 'Phone', 'sdd_timezone' => 'Europe/Lisbon', 'sdd_allow_device_edits' => 1));
check($zones() === array('Europe/Lisbon', '-'), 'after the device moves, its schedule runs in the new zone', json_encode($zones()) . (is_string($result) ? $result : ''));

harness_finish();
