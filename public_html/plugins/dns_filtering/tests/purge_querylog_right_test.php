<?php
/** @joinery-test
 * name: dns_purge_querylog_right
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A device's query log is its owner's: the owner reads and empties it, and of
 * the staff only level 8 and up. Staff at 6 and 7, who may look at the device,
 * are refused both. Emptying it writes down who did it and whose log it was:
 * before the DNS server is asked, and marked successful when it answers. An
 * administrator logged in as the member is the one named.
 *
 * The DNS server is a stand-in on this machine: it answers one log line, notes
 * what it is asked to purge, and refuses the purge while its `refuse` file is
 * there.
 *
 * Run: php tests/run.php --filter=dns_purge_querylog_right
 *
 * @version 1.1 - reading the log, and the record of an erase
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php'); // harness_page_view()
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/purge_querylog_logic.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/querylog_logic.php'));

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

$dir = sys_get_temp_dir() . '/querylog_' . bin2hex(random_bytes(6));
mkdir($dir);
harness_defer(function () use ($dir) {
	array_map('unlink', glob($dir . '/*'));
	rmdir($dir);
});
file_put_contents($dir . '/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($path === "/up") { echo "up"; return; }
if ($path === "/device/' . $device->get('sdd_resolver_uid') . '/log") { echo "2026-12-29T10:00:00Z\tvisited.example\tA\tFORWARDED\tnot_blocked\t\tno\n"; return; }
if ($path === "/device/' . $device->get('sdd_resolver_uid') . '/log/purge" && $_SERVER["REQUEST_METHOD"] === "POST") {
	if (is_file(__DIR__ . "/refuse")) { http_response_code(500); echo "no"; return; }
	file_put_contents(__DIR__ . "/purged", "x", FILE_APPEND);
	echo "{\"status\":\"purged\"}"; return;
}
http_response_code(404); echo "none";
');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$null = array('file', '/dev/null', 'w');
$server = proc_open(array(PHP_BINARY, '-S', $address, $dir . '/router.php'), array(array('pipe', 'r'), $null, $null), $pipes, $dir);
harness_defer(function () use (&$server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });
for ($i = 0, $up = false; $i < 100 && !$up; $i++) {
	$up = @file_get_contents('http://' . $address . '/up') === 'up';
	if (!$up) usleep(50000);
}
check($up, 'the stand-in DNS server is up');
harness_set_setting_mem('dns_filtering_dns_internal_url', 'http://' . $address);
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
/** What reading the log gives this user: the sites on it, or the refusal. */
$read = function ($user) use ($as, $device): string {
	$result = $as($user, function () use ($device) { return querylog_logic(array('device_id' => (int)$device->key)); });
	return $result->error !== null ? (string)$result->error : implode(',', array_column($result->data['lines'], 'domain'));
};
$purged = function () use ($dir): int { clearstatcache(); return is_file($dir . '/purged') ? filesize($dir . '/purged') : 0; };
/** The rows of erases of this device's log since the last call: who, whose, done. */
$last_row = 0;
$rows = function () use ($device, &$last_row): array {
	$out = array();
	foreach (new MultiEventLog(array('event' => SdDevice::LOG_ERASE_EVENT), array('evl_event_log_id' => 'ASC')) as $row) {
		if ((int)$row->key <= $last_row || !str_ends_with((string)$row->get('evl_note'), ' device=' . (int)$device->key)) continue;
		$last_row = (int)$row->key;
		harness_register_row('evl_event_logs', 'evl_event_log_id', $row->key);
		$out[] = $row->get('evl_usr_user_id') . ' ' . $row->get('evl_note') . ($row->get('evl_was_success') ? ' done' : ' not done');
	}
	return $out;
};
// The page is drawn for a signed-in browser.
$page_of = function ($user) use ($device): string {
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
	return $html;
};

$whose = 'user=' . (int)$owner->key . ' device=' . (int)$device->key;
$eight = make_user('SdPurgeEight' . $run_id, 8);
foreach (array(array($owner, 'its owner'), array($eight, 'staff at level 8')) as [$user, $who]) {
	section("As $who");
	check($read($user) === 'visited.example', 'the log is read', $read($user));
	$html = $page_of($user);
	check(strpos($html, 'visited.example') !== false && strpos($html, 'scd-clear-btn') !== false, 'the page shows it, with the button that empties it');
	$before = $purged();
	check($purge($user) === '' && $purged() === $before + 1, 'and it is emptied');
	$written = $rows();
	check($written === array((int)$user->key . ' ' . $whose . ' done'), 'which is written down: who, and whose', implode(' | ', $written));
}

foreach (array(6, 7) as $level) {
	section("As staff at level $level, who may look at a device");
	$user = make_user('SdPurge' . $level . $run_id, $level);
	check($as($user, function () use ($device, $session) { return $device->can_read($session); }), 'the device itself is theirs to see');
	check($read($user) === 'Device not found or access denied.', 'the log is refused', $read($user));
	$before = $purged();
	check($purge($user) === 'Device not found or access denied' && $purged() === $before, 'and so is emptying it', $purge($user));
}
section('As another member');
$other = make_user('SdPurgeOther' . $run_id, 0);
check($read($other) === 'Device not found or access denied.', 'the log is refused', $read($other));
check($purge($other) === 'Device not found or access denied', 'and so is emptying it');
check($rows() === array(), 'nothing refused leaves a row of an erase');

section('In a browser');
$_SESSION = array('usr_user_id' => (int)$user->key, 'loggedin' => true, 'permission' => 7);
check((string)querylog_logic(array('device_id' => (int)$device->key))->redirect === '/profile/dns_filtering/devices', 'staff at level 7 are sent to their own devices');
$_SESSION = array('usr_user_id' => (int)$owner->key, 'loggedin' => true, 'permission' => 0);
$session->set_initial_user_id((int)$eight->key);
check($purge($owner) === '', 'an administrator logged in as the member empties the log');
$_SESSION = array();
$written = $rows();
check($written === array((int)$eight->key . ' ' . $whose . ' done'), 'and is the one named', implode(' | ', $written));

section('A DNS server that refuses');
touch($dir . '/refuse');
$before = $purged();
check($purge($eight) === 'DNS server did not respond. Please try again.' && $purged() === $before, 'the person is told, and nothing was emptied');
$written = $rows();
check($written === array((int)$eight->key . ' ' . $whose . ' not done'), 'the row says it was asked and not done', implode(' | ', $written));

unlink($dir . '/refuse');

section('A key beside somebody else\'s cookie, and an erase that cannot be written down');
$_SESSION = array('usr_user_id' => (int)$owner->key, 'loggedin' => true, 'permission' => 0);
$session->set_initial_user_id((int)$owner->key);
check($purge($eight) === '' && $rows() === array((int)$eight->key . ' ' . $whose . ' done'), 'a key sent beside the member\'s cookie names the key\'s own user');
// A page view may write nothing, so there the row is refused.
$before = $purged();
$stopped = false;
try { harness_page_view(function () use ($device) { return purge_querylog_logic(array('device_id' => (int)$device->key)); }); } catch (Throwable $e) { $stopped = true; }
check($stopped && $purged() === $before && $rows() === array(), 'with no row there is no erase');
$_SESSION = array();

harness_finish();
