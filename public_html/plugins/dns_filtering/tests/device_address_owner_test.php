<?php
/** @joinery-test
 * name: dns_device_address_owner
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A device's private DNS address is shown to the member whose device it is and
 * to nobody else: the Connection Details page (activation_logic) and the
 * Apple profile download (mobileconfig_logic) both refuse another member who
 * names the device by its number.
 *
 * Run: php tests/run.php --filter=dns_device_address_owner
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$run_id = strtoupper(LibraryFunctions::random_string(6));
$owner    = make_user('SdAddrOwner' . $run_id, 0);
$stranger = make_user('SdAddrOther' . $run_id, 0);

$device = new SdDevice(NULL);
$device->set('sdd_usr_user_id', (int)$owner->key);
$device->set('sdd_device_name', 'user' . $owner->key . '-Phone');
$device->set('sdd_device_type', 'ios');
$device->set('sdd_is_active', true);
$device->set('sdd_resolver_uid', bin2hex(random_bytes(16)));
$device->save();
harness_register_row('sdd_devices', 'sdd_device_id', $device->key);

$session = SessionControl::get_instance();
harness_defer(function () use ($session) { $session->clear_api_user(); unset($_REQUEST['device_id'], $_GET['device_id']); });
$_GET['device_id'] = $_REQUEST['device_id'] = (int)$device->key;

/** What $user gets from $page's logic for the device: its resolver id, or the class of the refusal. */
$ask = function (string $page, $user) use ($session, $device) {
	$session->set_api_user((int)$user->key, null, (int)$user->get('usr_permission'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/' . $page . '_logic.php'));
	try {
		$result = ($page . '_logic')(array('device_id' => (int)$device->key));
		return (string)($result->data['resolver_uid'] ?? 'no resolver id');
	} catch (Throwable $e) {
		return get_class($e);
	}
};

foreach (array('activation' => 'Connection Details', 'mobileconfig' => 'the Apple profile') as $page => $name) {
	section($name);
	check($ask($page, $owner) === (string)$device->get('sdd_resolver_uid'), 'its owner gets the device\'s address', $ask($page, $owner));
	check($ask($page, $stranger) === 'SystemAuthenticationError', 'another member is refused', $ask($page, $stranger));
}

harness_finish();
