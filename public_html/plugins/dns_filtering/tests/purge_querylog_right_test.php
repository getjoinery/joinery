<?php
/** @joinery-test
 * name: dns_purge_querylog_right
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * Emptying a device's query log takes the right to change the device: its
 * owner, or staff at the write level. Staff who may only look at it are refused
 * and are not shown the button. The DNS server is a closed port on this
 * machine, so whoever gets past the check is told it did not respond.
 *
 * Run: php tests/run.php --filter=dns_purge_querylog_right
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/purge_querylog_logic.php'));

$run_id = strtoupper(LibraryFunctions::random_string(6));
$owner = make_user('SdPurgeOwner' . $run_id, 0);

$device = new SdDevice(NULL);
$device->set('sdd_usr_user_id', (int)$owner->key);
$device->set('sdd_device_name', 'user' . $owner->key . '-Phone');
$device->set('sdd_device_type', 'ios');
$device->set('sdd_is_active', true);
$device->set('sdd_log_queries', true);
$device->set('sdd_resolver_uid', bin2hex(random_bytes(16)));
$device->save();
harness_register_row('sdd_devices', 'sdd_device_id', $device->key);

$listener = stream_socket_server('tcp://127.0.0.1:0');
$closed = stream_socket_get_name($listener, false);
fclose($listener);
harness_set_setting_mem('dns_filtering_dns_internal_url', 'http://' . $closed);
harness_set_setting_mem('dns_filtering_dns_api_key', '');

$session = SessionControl::get_instance();
harness_defer(function () use ($session) { $session->clear_api_user(); });
$as = function ($user, callable $do) use ($session) {
	$session->set_api_user((int)$user->key, null, (int)$user->get('usr_permission'));
	try { return $do(); } finally { $session->clear_api_user(); }
};
$purge = function ($user) use ($as, $device): string {
	return $as($user, function () use ($device) { return (string)purge_querylog_logic(array('device_id' => (int)$device->key))->error; });
};
// The page is drawn for a signed-in browser.
$button = function ($user) use ($device): bool {
	$_SESSION = array('usr_user_id' => (int)$user->key, 'loggedin' => true, 'permission' => (int)$user->get('usr_permission'));
	$_GET = $_REQUEST = array('device_id' => (int)$device->key);
	ob_start();
	try {
		$is_valid_page = true;
		require(PathHelper::getIncludePath('plugins/dns_filtering/views/profile/querylog.php'));
	} finally {
		$html = ob_get_clean();
		$_GET = $_REQUEST = $_SESSION = array();
	}
	if (strpos($html, 'scd-lines-select') === false) {
		throw new RuntimeException('the page was not drawn: ' . substr(strip_tags($html), 0, 200));
	}
	return strpos($html, 'scd-clear-btn') !== false;
};

$reached = 'DNS server did not respond. Please try again.';
$refused = 'Device not found or access denied';
foreach (array(array($owner, $reached, 'its owner'), array(make_user('SdPurgeEight' . $run_id, 8), $reached, 'staff at the write level')) as [$user, $want, $who]) {
	section("As $who");
	check($purge($user) === $want, 'the purge is sent', $purge($user));
	check($button($user), 'and the page has the button');
}
foreach (array(6, 7) as $level) {
	section("As staff at level $level, who may look at a device");
	$user = make_user('SdPurge' . $level . $run_id, $level);
	check($purge($user) === $refused, 'the purge is refused', $purge($user));
	check(!$button($user), 'and the page has no button');
}
section('As another member');
check($purge(make_user('SdPurgeOther' . $run_id, 0)) === $refused, 'the purge is refused');

harness_finish();
