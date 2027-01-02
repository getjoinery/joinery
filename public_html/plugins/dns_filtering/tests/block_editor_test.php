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
 *   - a save changes only the categories the form could edit: a lost plan keeps
 *     the malware filters, and a category the editor never shows keeps its rule;
 *   - on a day a device's Sunday lock is closed, every action refuses what would
 *     loosen it and takes what makes it stricter, and the pages offer the same;
 *   - a schedule with no day, or no time, is refused, and the page keeps what was typed;
 *   - the ad filters are on every plan;
 *   - a rule row carries its own id, so its Delete button removes it;
 *   - a custom rule is stored as the bare host in lower case, and the migration
 *     puts right the stored ones that are not;
 *   - staff who edit a member's device get the member's plan, not their own;
 *   - a device's new time zone reaches its schedules in the same save;
 *   - the 24 hours after a device is created or activated are 24 real hours;
 *   - a device or schedule that is gone is not found, and its deletion reaches no other.
 *
 * Run: php tests/run.php --filter=dns_block_editor
 *
 * @version 1.3 - deleting what is gone already
 * @version 1.2 - a member's device follows the member's plan when staff edit it
 * @version 1.1 - the Sunday lock, a schedule without days or times, ads on every plan
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$run_id = strtoupper(LibraryFunctions::random_string(6));
$member = make_user('SdEditor' . $run_id, 0);
$staff = make_user('SdStaff' . $run_id, 10);
$member_id = (int)$member->key;

/** A plan of this test's own, with one person on it; its tier id. */
function be_tier(string $name, int $user_id, array $features): int {
	$tier = new SubscriptionTier(NULL);
	$tier->set('sbt_name', $name);
	$tier->set('sbt_display_name', $name);
	$tier->set('sbt_tier_level', 1);
	$tier->set('sbt_features', json_encode($features));
	$tier->set('sbt_is_active', true);
	$tier->save();
	$tier->load();
	$group_id = (int)$tier->get('sbt_grp_group_id');
	$tier_id  = (int)$tier->key;
	harness_defer(function () use ($group_id, $tier_id) {
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('DELETE FROM grm_group_members WHERE grm_grp_group_id=?')->execute(array($group_id));
		$db->prepare('DELETE FROM sbt_subscription_tiers WHERE sbt_subscription_tier_id=?')->execute(array($tier_id));
		$db->prepare("DELETE FROM cht_change_tracking WHERE cht_entity_type='subscription_tier' AND cht_entity_id=?")->execute(array($tier_id));
		$db->prepare('DELETE FROM grp_groups WHERE grp_group_id=?')->execute(array($group_id));
	});
	$gm = new GroupMember(NULL);
	$gm->set('grm_grp_group_id', $group_id);
	$gm->set('grm_foreign_key_id', $user_id);
	$gm->save();
	SubscriptionTier::clearUserCache($user_id);
	return $tier_id;
}
$tier_id = be_tier('SdEditor ' . $run_id, $member_id, array());
harness_defer(function () use ($member_id) {
	$db = DbConnector::get_instance()->get_db_link();
	$blocks = 'SELECT sdb_scheduled_block_id FROM sdb_scheduled_blocks JOIN sdd_devices ON sdd_device_id = sdb_sdd_device_id WHERE sdd_usr_user_id = ' . $member_id;
	$db->exec("DELETE FROM sbf_scheduled_block_filters WHERE sbf_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sbs_scheduled_block_services WHERE sbs_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sdb_scheduled_blocks WHERE sdb_scheduled_block_id IN ($blocks)");
	$db->exec("DELETE FROM sdd_devices WHERE sdd_usr_user_id = $member_id");
	$db->exec("DELETE FROM sbk_device_backups WHERE sbk_usr_user_id = $member_id");
});

/** The member's plan, with or without the advanced (malware) filters. */
function be_plan(bool $advanced): void {
	global $tier_id, $member_id;
	DbConnector::get_instance()->get_db_link()->prepare('UPDATE sbt_subscription_tiers SET sbt_features = ? WHERE sbt_subscription_tier_id = ?')
		->execute(array(json_encode(array(
			'dns_filtering_scrolldaddy_max_devices' => 5,
			'dns_filtering_scrolldaddy_max_scheduled_blocks' => 5,
			'dns_filtering_scrolldaddy_custom_rules' => true,
			'dns_filtering_scrolldaddy_advanced_filters' => $advanced,
			'dns_filtering_scrolldaddy_query_logging' => true,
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
foreach (array('device_edit', 'device_delete', 'device_soft_delete', 'scheduled_block_edit', 'block_rule_add', 'block_rule_delete', 'block_filter_set', 'test') as $action) {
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

/** Set a block's rules outright: these blocked, and $allowed filters allowed. */
function be_set_rules(int $block_id, array $filters, array $services, array $allowed = array()): void {
	$db = DbConnector::get_instance()->get_db_link();
	$db->exec("DELETE FROM sbf_scheduled_block_filters WHERE sbf_sdb_scheduled_block_id = $block_id");
	$db->exec("DELETE FROM sbs_scheduled_block_services WHERE sbs_sdb_scheduled_block_id = $block_id");
	$f = $db->prepare('INSERT INTO sbf_scheduled_block_filters (sbf_sdb_scheduled_block_id, sbf_filter_key, sbf_action) VALUES (?, ?, 0)');
	foreach ($filters as $key) $f->execute(array($block_id, $key));
	$a = $db->prepare('INSERT INTO sbf_scheduled_block_filters (sbf_sdb_scheduled_block_id, sbf_filter_key, sbf_action) VALUES (?, ?, 1)');
	foreach ($allowed as $key) $a->execute(array($block_id, $key));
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

const BE_LOCKED = 'Changes that loosen this device open again on Sunday.';

/** What a page shows this member, as a signed-in browser gets it. */
function be_page(string $view, array $get, array $post = array()): string {
	global $member_id, $session;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	$_GET = $get;
	$_POST = $post;
	$session->clear_api_user();
	$signed_in_before = $_SESSION ?? array();   // the page is included here and sets its own names
	$_SESSION['usr_user_id'] = $member_id;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = 0;
	$is_valid_page = true;   // as the router sets it
	ob_start();
	try {
		require(PathHelper::getIncludePath('plugins/dns_filtering/views/profile/' . $view . '.php'));
		return (string)ob_get_contents();
	} catch (Throwable $e) {
		return get_class($e) . ': ' . $e->getMessage();
	} finally {
		ob_end_clean();
		$_SESSION = $signed_in_before;
		$_GET = array();
		$_POST = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$session->set_api_user($member_id, null, 0);
	}
}

/** The device, its schedules and their rules as stored: one text to compare. */
function be_everything(int $device_id): string {
	$db = DbConnector::get_instance()->get_db_link();
	$out = array($db->query("SELECT sdd_device_name, sdd_is_active, sdd_timezone, sdd_allow_device_edits, sdd_delete_time FROM sdd_devices WHERE sdd_device_id = $device_id")->fetch(PDO::FETCH_ASSOC));
	foreach ($db->query("SELECT sdb_scheduled_block_id, sdb_name, sdb_schedule_start, sdb_schedule_end, sdb_schedule_days, sdb_schedule_timezone
			FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC) as $block) {
		$id = (int)$block['sdb_scheduled_block_id'];
		$out[] = $block + array('rules' => be_rules($id),
			'domains' => $db->query("SELECT sbr_hostname, sbr_action FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $id ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM));
	}
	return json_encode($out);
}

/** A change on the locked day: refused with the lock's words and nothing stored. */
function be_refused(string $what, string $logic, array $post): void {
	global $device_id;
	$before = be_everything($device_id);
	$result = be_post($logic, $post);
	$error = $result instanceof LogicResult ? (string)$result->error : (string)$result;
	$after = be_everything($device_id);
	check($error === BE_LOCKED && $after === $before, "refused: $what", $error . ($after === $before ? '' : " stored $after"));
}

/** A change on the locked day that goes through, and changes what is stored. */
function be_taken(string $what, string $logic, array $post): void {
	global $device_id;
	$before = be_everything($device_id);
	$result = be_post($logic, $post);
	$error = $result instanceof LogicResult ? (string)$result->error : (string)$result;
	check($error === '' && be_everything($device_id) !== $before, "taken: $what", $error);
}

/** Add a custom rule outright; its id. */
function be_domain(int $block_id, string $host, int $action): int {
	return (int)DbConnector::get_instance()->get_db_link()->query("INSERT INTO sbr_scheduled_block_rules (sbr_sdb_scheduled_block_id, sbr_hostname, sbr_is_active, sbr_action)
		VALUES ($block_id, '$host', 1, $action) RETURNING sbr_scheduled_block_rule_id")->fetchColumn();
}

$always_on_id = (int)$db->query("SELECT sdb_scheduled_block_id FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id AND sdb_is_always_on")->fetchColumn();
$always_on = array('block_id' => $always_on_id, 'type' => 'filter');

section('a locked day: one filter or service at a time');
be_set_rules($always_on_id, array('porn'), array('reddit'), array('games'));
be_refused('a blocked filter taken away', 'block_filter_set_logic', $always_on + array('key' => 'porn', 'action' => ''));
be_refused('a blocked filter set to Allow', 'block_filter_set_logic', $always_on + array('key' => 'porn', 'action' => '1'));
be_refused('a blocked service taken away', 'block_filter_set_logic', array('block_id' => $always_on_id, 'type' => 'service', 'key' => 'reddit', 'action' => ''));
be_refused('a filter with no rule set to Allow', 'block_filter_set_logic', $always_on + array('key' => 'dating', 'action' => '1'));
be_taken('a filter blocked', 'block_filter_set_logic', $always_on + array('key' => 'gambling', 'action' => '0'));
be_taken('an Allow taken away', 'block_filter_set_logic', $always_on + array('key' => 'games', 'action' => ''));

section('a locked day: custom rules');
$block_rule = be_domain($always_on_id, 'blocked.example.com', 0);
$allow_rule = be_domain($always_on_id, 'allowed.example.com', 1);
be_refused('an Allow rule added', 'block_rule_add_logic', array('block_id' => $always_on_id, 'hostname' => 'x.example.com', 'action' => 1));
be_refused('an Allow rule added by the device, as the Test page does', 'block_rule_add_logic', array('device_id' => $device_id, 'sdr_hostname' => 'x.example.com', 'sdr_action' => '1'));
be_refused('a Block rule deleted', 'block_rule_delete_logic', array('rule_id' => $block_rule));
be_taken('a Block rule added', 'block_rule_add_logic', array('block_id' => $always_on_id, 'hostname' => 'x.example.com', 'action' => 0));
be_taken('an Allow rule deleted', 'block_rule_delete_logic', array('rule_id' => $allow_rule));

section('a locked day: a schedule (Mon and Tue, 21:00 to 07:00) that blocks porn and reddit');
be_set_rules($block_id, array('porn'), array('reddit'));
$rules_sent = array('rule_porn' => '0', 'rule_reddit' => '0');
$save = $schedule + $rules_sent;
be_refused('a day taken off', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon'))));
be_refused('every day taken off', 'scheduled_block_edit_logic', array_diff_key($save, array('days_blocked' => 1)));
be_refused('one day exchanged for another', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon', 'wed'))));
be_refused('a later start', 'scheduled_block_edit_logic', array_merge($save, array('start_time' => '22:00')));
be_refused('an earlier end', 'scheduled_block_edit_logic', array_merge($save, array('end_time' => '06:30')));
be_refused('a start and an end that change night into day', 'scheduled_block_edit_logic', array_merge($save, array('start_time' => '08:00', 'end_time' => '20:00')));
be_refused('a filter left off the list', 'scheduled_block_edit_logic', $schedule + array('rule_porn' => '0'));
be_refused('a filter set to Allow', 'scheduled_block_edit_logic', array_merge($save, array('rule_porn' => '1')));
be_refused('a new Allow', 'scheduled_block_edit_logic', $save + array('rule_games' => '1'));
be_refused('one filter added and one taken away in the same save', 'scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_games' => '0'));
be_refused('the schedule deleted', 'scheduled_block_edit_logic', array('action' => 'delete', 'block_id' => $block_id));
$anytime = SdDevice::createDevice(new SdDevice(NULL), $member, array('device_name' => 'Laptop', 'device_type' => 'desktop-mac',
	'sdd_timezone' => $locked_zone, 'sdd_allow_device_edits' => 1));
be_refused('a filter left off, sent with the id of another device that is open', 'scheduled_block_edit_logic', array_merge($schedule, array('device_id' => $anytime->key)));
be_refused('a new schedule with an Allow in it', 'scheduled_block_edit_logic', array_diff_key($schedule, array('block_id' => 1)) + array('rule_games' => '1'));
$other_zone = $locked_zone === 'Asia/Tokyo' ? 'Europe/Lisbon' : 'Asia/Tokyo';
$db->exec("UPDATE sdb_scheduled_blocks SET sdb_schedule_timezone = '$other_zone' WHERE sdb_scheduled_block_id = $block_id");
be_refused('hours that move, because the schedule held another time zone than its device', 'scheduled_block_edit_logic', $save + array('rule_games' => '0'));
$db->exec("UPDATE sdb_scheduled_blocks SET sdb_schedule_timezone = '$locked_zone' WHERE sdb_scheduled_block_id = $block_id");
be_taken('a filter added', 'scheduled_block_edit_logic', $save + array('rule_games' => '0'));
$save['rule_games'] = '0';
be_taken('a day added', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon', 'tue', 'wed'))));
be_taken('an earlier start and a later end', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon', 'tue', 'wed'), 'start_time' => '20:00', 'end_time' => '08:00')));
be_taken('a new name alone', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon', 'tue', 'wed'), 'start_time' => '20:00', 'end_time' => '08:00', 'sdb_name' => 'Bedtime')));
be_taken('a new schedule that only blocks', 'scheduled_block_edit_logic', array_diff_key($schedule, array('block_id' => 1)) + array('rule_porn' => '0'));
be_set_rules($block_id, array('porn'), array(), array('games'));
$save = array_merge($schedule, array('days_blocked' => array('mon', 'tue', 'wed'), 'start_time' => '20:00', 'end_time' => '08:00', 'rule_porn' => '0', 'rule_games' => '1'));
be_refused('more hours for a schedule with an Allow in it', 'scheduled_block_edit_logic', array_merge($save, array('days_blocked' => array('mon', 'tue', 'wed', 'thu'))));
be_taken('its Allow taken off', 'scheduled_block_edit_logic', array_diff_key($save, array('rule_games' => 1)));

section('a locked day: the device');
$device_form = array('device_id' => $device_id, 'device_name' => 'Phone', 'sdd_timezone' => $locked_zone);
be_refused('the lock switched off', 'device_edit_logic', $device_form + array('sdd_allow_device_edits' => '1'));
be_refused('another time zone', 'device_edit_logic', array_merge($device_form, array('sdd_timezone' => 'Europe/Lisbon')));
be_refused('the device deleted', 'device_delete_logic', array('device_id' => $device_id, 'confirm' => '1'));
be_refused('the device deactivated', 'device_soft_delete_logic', array('device_id' => $device_id));
be_taken('a new name, with the zone and the lock as they were', 'device_edit_logic', array_merge($device_form, array('device_name' => 'My phone', 'sdd_allow_device_edits' => '0')));
$result = be_post('device_edit_logic', array('device_id' => $anytime->key, 'device_name' => 'Laptop', 'sdd_allow_device_edits' => '0'));
check((int)$db->query('SELECT sdd_allow_device_edits FROM sdd_devices WHERE sdd_device_id = ' . (int)$anytime->key)->fetchColumn() === 0,
	'taken: the lock switched on, on another device', $result instanceof LogicResult ? (string)$result->error : $result);

section('a locked day: what the pages offer');
be_set_rules($block_id, array('porn'), array(), array('games'));
be_domain($block_id, 'blocked.example.com', 0);
be_domain($block_id, 'allowed.example.com', 1);
$html = be_page('scheduled_block_edit', array('device_id' => $device_id, 'block_id' => $block_id));
check(strpos($html, BE_LOCKED) !== false, 'the schedule page says when loosening opens again', substr(strip_tags($html), 0, 300));
$input = function (string $html, string $id): string { return preg_match('/<input[^>]*id="' . $id . '"[^>]*>/', $html, $m) ? $m[0] : ''; };
check(strpos($input($html, 'rule_porn_allow'), 'disabled') !== false && strpos($input($html, 'rule_porn_block'), 'disabled') === false,
	'a blocked filter cannot be set to Allow, and is still sent', $input($html, 'rule_porn_allow'));
check($input($html, 'rule_games_allow') !== '' && strpos($input($html, 'rule_games_block'), 'disabled') === false, 'an allowed one can be blocked');
$rows = preg_split('/data-key="/', $html);
$with_remove = array();
foreach (array_slice($rows, 1) as $row) if (strpos($row, 'btn-remove-override') !== false) $with_remove[] = strtok($row, '"');
check($with_remove === array('games'), 'only the allowed filter has a Remove button', json_encode($with_remove));
check(substr_count($html, 'sd-rule-delete') === 1 && strpos($html, '<option value="1">Allow</option>') === false,
	'only the Allow rule has a Delete button, and no Allow rule is offered', (string)substr_count($html, 'sd-rule-delete'));
check(strpos($input($html, 'days_blocked_mon'), 'disabled') !== false && strpos($html, '<input type="hidden" name="days_blocked[]" value="mon">') !== false,
	'a chosen day cannot be unticked, and is still sent', $input($html, 'days_blocked_mon'));
check(strpos($input($html, 'days_blocked_sun'), 'disabled') !== false, 'and with an Allow in it no day can be added');
be_set_rules($block_id, array('porn'), array());
$db->exec("DELETE FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $block_id");
$html = be_page('scheduled_block_edit', array('device_id' => $device_id, 'block_id' => $block_id));
$times = function (string $html, string $name): array {
	preg_match('/<select[^>]*name="' . $name . '".*?<\/select>/s', $html, $m);
	preg_match_all('/<option value="([^"]*)"/', $m[0] ?? '', $o);
	return $o[1];
};
check(strpos($input($html, 'days_blocked_sun'), 'disabled') === false, 'a schedule that only blocks can be given another day');
check(in_array('19:00', $times($html, 'start_time'), true) && in_array('20:00', $times($html, 'start_time'), true) && !in_array('21:00', $times($html, 'start_time'), true),
	'an earlier start is offered and a later one is not', json_encode($times($html, 'start_time')));
check(in_array('09:00', $times($html, 'end_time'), true) && !in_array('07:00', $times($html, 'end_time'), true),
	'a later end is offered and an earlier one is not', json_encode($times($html, 'end_time')));
$html = be_page('device_edit', array('device_id' => $device_id));
check(strpos($html, BE_LOCKED) !== false && strpos($html, 'device_delete') === false && strpos($html, 'name="sdd_allow_device_edits"') === false
	&& preg_match('/<select name="sdd_timezone"[^>]* disabled/', $html) === 1, 'the device page offers no delete, no other zone and no way to switch the lock off');
foreach (array('device_delete', 'device_soft_delete') as $view) {
	$html = be_page($view, array('device_id' => $device_id));
	check(strpos($html, BE_LOCKED) !== false && strpos($html, 'type="submit"') === false, "the $view page says when, and has no button", substr(strip_tags($html), 0, 200));
}

section('staff are not held');
$session->clear_api_user();
$session->set_api_user((int)$staff->key, null, 10);
$extra = (int)$db->query("SELECT max(sdb_scheduled_block_id) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id")->fetchColumn();
$result = be_post('scheduled_block_edit_logic', array('action' => 'delete', 'block_id' => $extra));
check($extra !== $block_id && (int)$db->query("SELECT count(*) FROM sdb_scheduled_blocks WHERE sdb_scheduled_block_id = $extra")->fetchColumn() === 0,
	'an admin deletes a member\'s schedule on a locked day', $result instanceof LogicResult ? (string)$result->error : $result);
$session->clear_api_user();
$session->set_api_user($member_id, null, 0);

section('a schedule needs a day, a start and an end');
$db->exec("UPDATE sdd_devices SET sdd_allow_device_edits = 1 WHERE sdd_device_id = $device_id");
$before = be_everything($device_id);
foreach (array('days_blocked' => 'Choose at least one day', 'start_time' => 'Choose a start time and an end time', 'end_time' => 'Choose a start time and an end time') as $missing => $words) {
	$result = be_post('scheduled_block_edit_logic', array_diff_key($schedule, array($missing => 1)) + array('rule_porn' => '0'));
	check($result instanceof LogicResult && strpos((string)$result->error, $words) === 0 && $result->data === array() && be_everything($device_id) === $before,
		"without $missing the save is refused through the API, and nothing is stored", $result instanceof LogicResult ? (string)$result->error : $result);
}
$result = be_post('scheduled_block_edit_logic', array('start_time' => '00:00', 'end_time' => '00:00') + $schedule + array('rule_porn' => '0'));
check($result instanceof LogicResult && strpos((string)$result->error, 'A schedule that starts and ends at the same time never runs') === 0 && be_everything($device_id) === $before,
	'one that starts and ends at the same time would never run: refused, and nothing is stored', $result instanceof LogicResult ? (string)$result->error : $result);
$html = be_page('scheduled_block_edit', array('device_id' => $device_id));
check(preg_match_all('/<select[^>]*name="(?:start|end)_time"[^>]*>\s*<option value=""[^>]*>Choose a time</', $html) === 2 && strpos($html, '<option value="23:59"') !== false,
	'a new schedule starts with no time chosen, and may run to the end of the day', substr(strip_tags($html), 0, 300));
$html = be_page('scheduled_block_edit', array(), array_merge(array_diff_key($schedule, array('days_blocked' => 1)),
	array('sdb_name' => 'Typed name', 'start_time' => '10:00', 'end_time' => '11:00', 'rule_dating' => '0')));
check(strpos($html, 'Choose at least one day') !== false && be_everything($device_id) === $before, 'on the web the page says so, and nothing is stored', substr(strip_tags($html), 0, 300));
check(strpos($html, 'value="Typed name"') !== false && strpos($html, '<option value="10:00" selected') !== false && strpos($html, '<option value="11:00" selected') !== false
	&& strpos($html, 'data-key="dating"') !== false && strpos($input($html, 'days_blocked_mon'), 'checked') === false,
	'and it keeps the name, the times, the filters and the days as they were typed');
$count = (int)$db->query("SELECT count(*) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id")->fetchColumn();
be_page('scheduled_block_edit', array(), array_diff_key($schedule, array('days_blocked' => 1, 'block_id' => 1)));
check((int)$db->query("SELECT count(*) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id")->fetchColumn() === $count, 'a new schedule that is refused leaves none behind');

section('a save when the member may edit');
be_set_rules($block_id, array('porn', 'gambling', 'ads', 'noai'), array('reddit', 'spotify'));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_ads' => '0'));
$rules = be_rules($block_id);
check(!isset($rules['gambling']) && !isset($rules['reddit']), 'a filter taken off the list is removed', json_encode($rules));
check(isset($rules['porn'], $rules['ads']), 'one left on it stays', json_encode($rules));
check(isset($rules['noai'], $rules['spotify']), 'and a category the editor never shows keeps its rule', json_encode($rules));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_ads' => '0', 'rule_noai' => ''));
check(!isset(be_rules($block_id)['noai']), 'unless it is sent as empty, which removes it');

section('a save on a plan without the advanced filters');
be_plan(false);
be_set_rules($block_id, array('porn', 'ads', 'malware', 'typo'), array());
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_ads' => '0', 'rule_ads_small' => '0', 'rule_ai_malware' => '0'));
$rules = be_rules($block_id);
check(isset($rules['ads'], $rules['ads_small']), 'the ad filters are saved: they are on every plan', json_encode($rules));
check(isset($rules['malware'], $rules['typo']) && !isset($rules['ai_malware']), 'the malware ones it had stay, and a new one is not saved', json_encode($rules));
be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_malware' => '1', 'remove_advanced_keys' => array('malware', 'porn')));
$rules = be_rules($block_id);
check(!isset($rules['malware']), 'the Remove button takes off a malware filter', json_encode($rules));
check(isset($rules['typo'], $rules['porn']), 'and nothing else', json_encode($rules));
be_set_rules($block_id, array('porn'), array());   // no ad filter of its own: the page has to offer one
foreach (array($block_id => 'a schedule', $always_on_id => 'the always-on block') as $id => $which) {
	// Without the script's settings, which name every filter there is.
	$html = preg_replace('#<script.*?</script>#s', '', be_page('scheduled_block_edit', array('device_id' => $device_id, 'block_id' => $id)));
	check(strpos($html, 'Ads &amp; Trackers (Strict)') !== false && strpos($html, 'Malware (Strict)') === false, "the page of $which offers ads, and no malware filter");
}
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
$html = be_page('scheduled_block_edit', array('device_id' => $device_id, 'block_id' => $block_id));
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
$db->exec("DELETE FROM sbr_scheduled_block_rules WHERE sbr_sdb_scheduled_block_id = $always_on_id");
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

section('staff who edit a member\'s device get the member\'s plan');
$db->exec("UPDATE sdd_devices SET sdd_log_queries = TRUE WHERE sdd_device_id = $device_id");
$said = function ($result): string { return $result instanceof LogicResult ? (string)$result->error : (string)$result; };
$as_staff = function (callable $do) use ($session, $staff, $member_id) {
	$session->clear_api_user();
	$session->set_api_user((int)$staff->key, null, 10);
	try { return $do(); } finally { $session->clear_api_user(); $session->set_api_user($member_id, null, 0); }
};
$as_staff(function () use ($db, $said, $device_id, $block_id, $schedule, $staff, $member_id, $run_id) {
	// Theirs has the malware filters, and no query logging, custom rules or second schedule.
	be_tier('SdStaff ' . $run_id, (int)$staff->key, array('dns_filtering_scrolldaddy_advanced_filters' => true, 'dns_filtering_scrolldaddy_max_scheduled_blocks' => 1));
	$result = be_post('device_edit_logic', array('device_id' => $device_id, 'device_name' => 'Renamed'));
	$device = new SdDevice($device_id, TRUE);
	check($device->get('sdd_log_queries') === true, 'saving the device leaves its query logging on', $said($result));
	check($device->get('sdd_device_name') === 'user' . $member_id . '-Renamed', 'and its name keeps the member\'s number', (string)$device->get('sdd_device_name'));

	$result = be_post('block_rule_add_logic', array('block_id' => $block_id, 'hostname' => 'staff.example', 'action' => 0));
	$rule_id = $result instanceof LogicResult ? (int)($result->data['rule_id'] ?? 0) : 0;
	check($rule_id > 0, 'a custom rule is added', $said($result));
	$result = be_post('block_rule_delete_logic', array('rule_id' => $rule_id));
	check($said($result) === '' && !$db->query("SELECT 1 FROM sbr_scheduled_block_rules WHERE sbr_scheduled_block_rule_id = $rule_id")->fetchColumn(), 'and removed', $said($result));
	check((bool)test_logic(array('device_id' => $device_id))->data['can_add_rules'], 'the test page offers to add one');
	$count = (int)$db->query("SELECT count(*) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id AND sdb_is_always_on = FALSE")->fetchColumn();
	$result = be_post('scheduled_block_edit_logic', array_diff_key($schedule, array('block_id' => 1)));
	check($count >= 1 && (int)$db->query("SELECT count(*) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id AND sdb_is_always_on = FALSE")->fetchColumn() === $count + 1,
		'and another schedule fits', $said($result));

	be_plan(false);
	be_set_rules($block_id, array('malware'), array());
	$result = be_post('block_filter_set_logic', array('block_id' => $block_id, 'type' => 'filter', 'key' => 'typo', 'action' => '0'));
	check($said($result) === 'Advanced filters require Premium or Pro.', 'a filter the member\'s plan lacks is refused, though the staff member\'s has it', $said($result));
	be_post('scheduled_block_edit_logic', $schedule + array('rule_porn' => '0', 'rule_typo' => '0'));
	$rules = be_rules($block_id);
	check(isset($rules['malware'], $rules['porn']) && !isset($rules['typo']), 'and the schedule\'s save keeps the one it had and adds none', json_encode($rules));
	be_plan(true);
});

section('deleting what is gone already touches nobody else\'s');
// In a transaction that is rolled back: these deletions leave nothing behind, whatever they reach.
$db->beginTransaction();
try {
	$schedule_of = function (int $device_id, string $name) use ($schedule, $db): int {
		be_post('scheduled_block_edit_logic', array('device_id' => $device_id, 'sdb_name' => $name, 'rule_porn' => '0', 'rule_reddit' => '0') + array_diff_key($schedule, array('block_id' => 1)));
		$id = (int)$db->query("SELECT max(sdb_scheduled_block_id) FROM sdb_scheduled_blocks WHERE sdb_sdd_device_id = $device_id")->fetchColumn();
		be_domain($id, 'gone.example.com', 0);
		return $id;
	};
	$going = SdDevice::createDevice(new SdDevice(NULL), $member, array('device_name' => 'Going', 'device_type' => 'desktop-mac',
		'sdd_timezone' => $locked_zone, 'sdd_allow_device_edits' => 1));
	$going_id = (int)$going->key;
	$going_block = $schedule_of($going_id, 'Going');
	$stays = be_everything($device_id);
	$ownerless = function () use ($db): int { return (int)$db->query('SELECT count(*) FROM sbk_device_backups WHERE sbk_usr_user_id IS NULL')->fetchColumn(); };
	$none = $ownerless();
	check(substr_count($stays, 'sdb_scheduled_block_id') >= 2 && strpos($stays, '"rules":{"') !== false && $going_block > 0, 'fixture: another device with its blocks and rules', $stays);

	$as_staff(function () use ($db, $said, $device_id, $going_id, $going_block, $stays, $ownerless, $none, $schedule) {
		$not_found = function ($result): bool { return is_string($result) && strpos($result, 'SystemRowNotFoundError') === 0; };
		$delete = array('action' => 'delete', 'block_id' => $going_block);
		check($said(be_post('scheduled_block_edit_logic', $delete)) === '', 'a schedule is deleted');
		$result = be_post('scheduled_block_edit_logic', $delete);
		check($not_found($result), 'asked for again, it is not found', $said($result));
		check(be_everything($device_id) === $stays, 'and the other device keeps every rule', be_everything($device_id));
		$result = be_post('scheduled_block_edit_logic', array('block_id' => $going_block) + $schedule + array('rule_porn' => '0'));
		check($not_found($result), 'nor can one that is gone be saved', $said($result));

		$delete = array('device_id' => $going_id, 'confirm' => '1');
		check($said(be_post('device_delete_logic', $delete)) === '' && !(new SdDevice($going_id, TRUE))->key, 'a device is deleted');
		$result = be_post('device_delete_logic', $delete);
		check($not_found($result), 'asked for again, it is not found', $said($result));
		check(be_everything($device_id) === $stays, 'and the other device keeps its blocks and rules', be_everything($device_id));
		$result = be_post('device_soft_delete_logic', array('device_id' => $going_id));
		check($not_found($result) && (int)$db->query('SELECT count(*) FROM sdd_devices WHERE sdd_usr_user_id IS NULL')->fetchColumn() === 0,
			'nor is one that is gone put into the trash', $said($result));
		$result = be_post('scheduled_block_edit_logic', array('device_id' => $going_id) + array_diff_key($schedule, array('block_id' => 1)));
		check($not_found($result), 'nor does it get a schedule', $said($result));
		check($ownerless() === $none, 'no record of a device nobody had is written');
	});

	foreach (array('SdDevice', 'SdScheduledBlock') as $class) {
		SystemBase::rule_checked_write(function () use ($class) { (new $class(NULL))->permanent_delete(); });
		check(be_everything($device_id) === $stays && $ownerless() === $none, "a $class with no id deletes nothing", be_everything($device_id));
	}

	// The browser: the person who pressed Delete twice is sent back to the list.
	$session->clear_api_user();
	$signed_in_before = $_SESSION ?? array();
	$_SESSION['usr_user_id'] = $member_id;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = 0;
	foreach (array('device_delete_logic', 'device_soft_delete_logic') as $logic) {
		$result = be_post($logic, array('device_id' => $going_id, 'confirm' => '1'));
		check($result instanceof LogicResult && $result->redirect === '/profile/dns_filtering/devices', "$logic sends the browser back to the list", $said($result));
	}
	$_SESSION = $signed_in_before;
	$session->set_api_user($member_id, null, 0);
} finally {
	$db->rollBack();
}

harness_finish();
