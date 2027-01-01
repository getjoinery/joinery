<?php
/** @joinery-test
 * name: linked_computer_key
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A computer linked by its code gets a key that opens Drive and nothing else
 * of the account, over the real API.
 *
 *  - linking mints such a key, and the person gets a mail that says what the
 *    computer can do and not the name it gave itself
 *  - with it: the Drive app's actions, its own session, sign out; refused: a
 *    website session, records, forms, the app's menu, every other action, and
 *    the one that would start a second link
 *  - inside those actions, Drive's own files alone: not the files other parts of
 *    the site stored for the person, nor an upload that is for one of them
 *  - the key cannot be widened afterwards, by a save or by a second link
 *  - a phone's key is as it was
 *  - the one-time step narrows the keys of computers linked before, and leaves
 *    phones and machine keys alone
 *
 * Run: php tests/run.php db --filter=linked_computer_key
 *
 * @version 1.1 - what an allowed action could give beyond Drive
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);
if (session_id() === '') { @session_start(); }
$_SERVER['REMOTE_ADDR'] = harness_http_loopback_source();   // wrong codes are counted by address

require_once(PathHelper::getIncludePath('logic/drive_device_link_approve_logic.php'));
require_once(PathHelper::getIncludePath('migrations/linked_computer_keys_reach_drive.php'));

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
harness_set_setting_mem('drive_active', '1');
$mails = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mails) {
	$mails[] = $message->getSubject() . "\n" . $message->getTextBody() . $message->getHtmlBody();
	return true;
};

$owner = make_user('linkedpc', 10);
$owner->enable_totp('JBSWY3DPEHPK3PXP');   // an administrator without a second factor is held on the API (AccountHold)
harness_defer(function () use ($db, $owner) {
	$db->prepare("DELETE FROM dlk_device_links WHERE dlk_usr_user_id = ? OR dlk_device_name LIKE 'Linked key test %'")->execute(array((int)$owner->key));
});

section('Linking a computer');
$name = 'Linked key test ' . bin2hex(random_bytes(3));
$r = api_request('POST', '/api/v1/auth/device_link', array(), array('device_name' => $name, 'platform' => 'windows'));
$begin = $r['json']['data'] ?? array();
check($r['status'] === 200 && !empty($begin['link_code']), 'a computer asks for a link', substr($r['raw'], 0, 200));
$session->set_api_user((int)$owner->key);
$stepup_sid = session_id();
$session->stamp_second_factor();
harness_defer(function () use ($stepup_sid) {
	foreach (new MultiPasskeyCeremony(array('session_id' => $stepup_sid, 'kind' => 'stepup')) as $marker) { $marker->permanent_delete(); }
});
$approved = drive_device_link_approve_logic(array('code' => (string)($begin['link_code'] ?? '')));
$session->clear_api_user();
check(!$approved->error, 'its person approves it', (string)$approved->error);
harness_register_row('sde_sync_devices', 'sde_sync_device_id', (int)($approved->data['device_id'] ?? 0));
check(count($mails) === 1 && strpos($mails[0], 'A computer (Windows) was just linked to your account. It can open, change and delete every file in your Drive until you unlink it') !== false,
	'and gets a mail that says what it can do', json_encode($mails));
check(strpos(implode('', $mails), $name) === false, 'without the name the computer gave itself');

$r = api_request('POST', '/api/v1/auth/device_link/' . ($begin['poll_token'] ?? ''), array(), array());
$got = $r['json']['data'] ?? array();
$pc = key_headers((string)($got['public_key'] ?? ''), (string)($got['secret_key'] ?? ''));
$key = ApiKey::GetByColumn('apk_public_key', (string)($got['public_key'] ?? ''));
check($key && $key->is_session() && $key->get('apk_reach') === ApiKey::REACH_DRIVE, 'the computer collects a key that reaches Drive alone', substr($r['raw'], 0, 120));
harness_register_key_id((int)$key->key);

section('What that key opens');
$held = fn(array $r): bool => $r['status'] === 403 && strpos($r['raw'], 'Drive app on a linked computer') !== false;
$refused = array();
foreach (ApiKey::DRIVE_ACTIONS as $action) {
	if ($held(api_request('POST', '/api/v1/action/' . $action, $pc, array()))) $refused[] = $action;
}
check($refused === array(), 'none of the Drive app\'s actions is refused', implode(', ', $refused));
$r = api_request('POST', '/api/v1/action/drive_list', $pc, array());
check($r['status'] === 200, 'its Drive is listed', $r['status'] . ' ' . substr($r['raw'], 0, 160));
check(!$held(api_request('GET', '/api/v1/drive_upload/' . str_repeat('a', 64), $pc)), 'uploads are its own to make');
$r = api_request('GET', '/api/v1/auth/session', $pc);
check($r['status'] === 200 && (int)($r['json']['data']['user']['user_id'] ?? $r['json']['data']['user_id'] ?? 0) === (int)$owner->key, 'it asks who it is', substr($r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/vault_client_probe', $pc, array('scope' => 'drive'));
check($r['status'] === 200, 'and about Drive\'s encrypted folders', $r['status'] . ' ' . substr($r['raw'], 0, 160));
$r = api_request('POST', '/api/v1/action/vault_client_probe', $pc, array('scope' => 'mail'));
check(strpos($r['raw'], 'folders alone') !== false && strpos($r['raw'], 'public_key') === false, 'not about the mail vault', $r['status'] . ' ' . substr($r['raw'], 0, 160));

$open = array();
foreach (array(
	array('POST', 'auth/web_session', array('target' => '/admin/admin_users')),
	array('GET', 'User/' . (int)$owner->key, null), array('GET', 'Users', null), array('PUT', 'User/' . (int)$owner->key, array('usr_first_name' => 'Taken')),
	array('GET', 'app/navigation', null), array('GET', 'form/devices_link', null), array('GET', 'management/health', null), array('GET', 'actions', null),
	array('POST', 'action/device_key_enroll', array('device_pubkey' => base64_encode(random_bytes(1216)), 'platform' => 'ios', 'device_name' => $name)),
	array('POST', 'action/drive_devices', array()), array('POST', 'action/conversation_list', array()), array('POST', 'action/security_overview', array()),
) as $ask) {
	$r = api_request($ask[0], '/api/v1/' . $ask[1], $pc, $ask[2]);
	if (!$held($r)) $open[] = $ask[1] . ' ' . $r['status'];
}
check($open === array(), 'the rest of an administrator\'s account is refused: website session, records, forms, menu, other actions, a second link', implode(', ', $open));

section('The key stays that way');
foreach (array('back to everything' => null, 'another word' => 'mail') as $what => $to) {
	$k = new ApiKey((int)$key->key, TRUE);
	$k->set('apk_reach', $to);
	$told = '';
	try { $k->save(); } catch (ApiKeyException $e) { $told = $e->getMessage(); }
	check($told !== '' && (new ApiKey((int)$key->key, TRUE))->get('apk_reach') === ApiKey::REACH_DRIVE, 'a save cannot change its reach: ' . $what, $told);
}
$k = new ApiKey((int)$key->key, TRUE);
$k->set('apk_name', 'Renamed');
$k->save();
check((new ApiKey((int)$key->key, TRUE))->get('apk_name') === 'Renamed', 'the rest of it is saved as ever');
$machine = make_machine_key((int)$owner->key, 'LinkedKeyMachine')['api_key'];
$machine->set('apk_reach', ApiKey::REACH_DRIVE);
$told = '';
try { $machine->save(); } catch (ApiKeyException $e) { $told = $e->getMessage(); }
check($told !== '', 'a machine key has no reach', $told);

section('A phone, and keys from before');
$phone = ApiKey::CreateSessionKey((int)$owner->key, 'Linked key test phone');
harness_register_key_id((int)$phone['api_key']->key);
$phone_h = key_headers($phone['api_key']->get('apk_public_key'), $phone['secret_key']);
$r = api_request('POST', '/api/v1/auth/web_session', $phone_h, array('target' => '/profile'));
check($r['status'] === 200, 'an app a person signed in to still opens the website', $r['status'] . ' ' . substr($r['raw'], 0, 120));
check(api_request('GET', '/api/v1/User/' . (int)$owner->key, $phone_h)['status'] === 200, 'and reads records');

// As it was before keys had a reach: a computer's key and its row in one
// request, a phone's row made once its person approved.
$before = ApiKey::CreateSessionKey((int)$owner->key, 'Linked key test before');
harness_register_key_id((int)$before['api_key']->key);
$row = function (int $key_id, string $platform, string $after) use ($owner, $db) {
	$d = new SyncDevice(NULL);
	foreach (array('sde_usr_user_id' => (int)$owner->key, 'sde_apk_api_key_id' => $key_id, 'sde_device_name' => 'Linked key test', 'sde_platform' => $platform) as $c => $v) $d->set($c, $v);
	$d->save();
	harness_register_row('sde_sync_devices', 'sde_sync_device_id', (int)$d->key);
	$db->prepare("UPDATE sde_sync_devices SET sde_create_time = (SELECT apk_create_time FROM apk_api_keys WHERE apk_api_key_id = ?) + CAST(? AS interval) WHERE sde_sync_device_id = ?")
		->execute(array($key_id, $after, (int)$d->key));
};
$row((int)$before['api_key']->key, SyncDevice::PLATFORM_LINUX, '3 milliseconds');
$row((int)$phone['api_key']->key, SyncDevice::PLATFORM_IOS, '20 seconds');
ob_start();
linked_computer_keys_reach_drive();
$said = ob_get_clean();
check((new ApiKey((int)$before['api_key']->key, TRUE))->get('apk_reach') === ApiKey::REACH_DRIVE, 'a computer linked before keeps its key, which opens Drive alone from now on', $said);
check((new ApiKey((int)$phone['api_key']->key, TRUE))->get('apk_reach') === null && preg_match('/left as it was: .*ios=[1-9]/', $said) === 1,
	'a phone\'s is left as it was, and counted', $said);
ob_start();
linked_computer_keys_reach_drive();
check(strpos((string)ob_get_clean(), 'Drive alone: 0') !== false, 'a second run finds nothing to do');

section('Inside its actions, Drive alone');
$title = 'Linked key test ' . bin2hex(random_bytes(4)) . '.txt';
$attachment = new File(NULL);
foreach (array('fil_name' => strtr($title, ' ', '_'), 'fil_title' => $title, 'fil_type' => 'text/plain', 'fil_source' => 'email_attachment', 'fil_usr_user_id' => (int)$owner->key) as $c => $v) $attachment->set($c, $v);
$attachment->save();
harness_register_model('File', (int)$attachment->key);
$list = fn(array $headers, array $input): array => api_request('POST', '/api/v1/action/drive_list', $headers, $input);
$source = array('view' => 'source', 'source' => 'email_attachment');
$r = $list($phone_h, $source);
check($r['status'] === 200 && strpos($r['raw'], $title) !== false, 'a phone lists the files of the person\'s mail', $r['status'] . ' ' . substr($r['raw'], 0, 200));
$r = $list($phone_h, array());
check(array_column($r['json']['data']['other_sources'] ?? array(), 'count', 'key') === array('email_attachment' => 1) && is_array($r['json']['data']['site_storage'] ?? null),
	'and an administrator\'s is told of them, and of the site\'s storage', substr($r['raw'], 0, 300));
$told = array();
foreach (array($source, array('view' => 'source', 'source' => '_none'), array('view' => 'source'), $source + array('search' => 'Linked')) as $input) {
	$r = $list($pc, $input);
	if ($r['status'] < 400 || strpos($r['raw'], 'may list Drive alone') === false || strpos($r['raw'], $title) !== false) $told[] = json_encode($input) . ' ' . $r['raw'];
}
check($told === array(), 'a linked computer is refused them, however it asks', implode(', ', $told));
$told = array();
foreach (array('mine', 'starred', 'trash', 'shared', 'folders', 'Source', 'nothing known') as $view) {
	foreach (array(array('view' => $view), array('view' => $view, 'search' => 'Linked', 'source' => 'email_attachment')) as $input) {
		$r = $list($pc, $input);
		if (strpos($r['raw'], $title) !== false || !empty($r['json']['data']['other_sources']) || isset($r['json']['data']['site_storage'])) $told[] = json_encode($input);
	}
}
check($told === array(), 'and no other view names them, counts them, or tells of the site\'s storage', implode(', ', $told));

$purposes = array_values(array_filter(UploadPurposeRegistry::names(), fn($p) => !UploadPurposeRegistry::isDrive($p)));
$for = fn(array $headers, string $purpose): array => api_request('POST', '/api/v1/action/drive_upload_init', $headers, array('purpose' => $purpose, 'name' => 'a.txt', 'size_bytes' => 3));
$told = $kept = array();
foreach (array_merge($purposes, array('nothing known', ' ' . ($purposes[0] ?? 'x'))) as $purpose) {
	if (strpos($for($pc, $purpose)['raw'], 'may upload to Drive alone') === false) $told[] = $purpose;
	if (strpos($for($phone_h, $purpose)['raw'], 'may upload to Drive alone') !== false) $kept[] = $purpose;
}
check($told === array() && $kept === array(), 'it may begin no upload for another part of the site; a phone is not held here', json_encode(array($purposes, $told, $kept)));
$token = bin2hex(random_bytes(32));
$begun = new FileUpload(NULL);
foreach (array('fup_token_sha256' => hash('sha256', $token), 'fup_usr_user_id' => (int)$owner->key, 'fup_purpose' => $purposes[0] ?? 'mail_import_archive', 'fup_display_name' => 'a.txt',
	'fup_mime_type' => 'text/plain', 'fup_expected_bytes' => 3, 'fup_received_bytes' => 0, 'fup_expires_time' => gmdate('Y-m-d H:i:s', time() + 600)) as $c => $v) $begun->set($c, $v);
$begun->save();
harness_register_model('FileUpload', (int)$begun->key);
$r = api_request('POST', '/api/v1/action/drive_upload_complete', $pc, array('upload_token' => $token));
check($r['status'] >= 400 && strpos($r['raw'], 'may upload to Drive alone') !== false, 'nor finish one begun elsewhere', $r['status'] . ' ' . substr($r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/drive_upload_complete', $phone_h, array('upload_token' => $token));
check(strpos($r['raw'], 'Upload is incomplete') !== false, 'which a phone may', $r['status'] . ' ' . substr($r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/drive_upload_init', $pc, array('name' => 'a.txt', 'size_bytes' => 3, 'sha256' => hash('sha256', random_bytes(8))));
$mine = FileUpload::load_by_token((string)($r['json']['data']['upload_token'] ?? ''));
check($r['status'] === 200 && $mine && UploadPurposeRegistry::isDrive((string)$mine->get('fup_purpose')), 'an upload to Drive begins as ever', $r['status'] . ' ' . substr($r['raw'], 0, 200));
if ($mine) harness_register_model('FileUpload', (int)$mine->key);

// The bytes of a mail attachment, which a caller can name by their hash alone.
$bytes = 'attached ' . bin2hex(random_bytes(16));
$letter = File::createFromBytes($bytes, 'letter.txt', 'text/plain', (int)$owner->key, array('fil_private' => true, 'fil_source' => 'email_attachment'));
harness_register_model('File', (int)$letter->key);
$earlier = 'before ' . bin2hex(random_bytes(16));
$old = File::createFromBytes($earlier, 'letter-before.txt', 'text/plain', (int)$owner->key, array('fil_private' => true, 'fil_source' => 'email_attachment'));
harness_register_model('File', (int)$old->key);
$version = new FileVersion(NULL);   // the same, as an earlier version of the other
foreach (array('fvr_fil_file_id' => (int)$letter->key, 'fvr_fbb_file_blob_id' => (int)$old->get('fil_fbb_file_blob_id'), 'fvr_version_number' => 1,
	'fvr_usr_user_id' => (int)$owner->key, 'fvr_size_bytes' => strlen($earlier)) as $c => $v) $version->set($c, $v);
check(FileBlob::retain((int)$old->get('fil_fbb_file_blob_id')), 'an earlier version stands on its bytes');
$version->save();
$known = fn(array $headers, string $name, ?string $body = null): array => api_request('POST', '/api/v1/action/drive_upload_init', $headers,
	array('name' => $name, 'size_bytes' => strlen($body ?? $bytes), 'sha256' => hash('sha256', $body ?? $bytes)));
$keep = function (array $r): void {
	if (!empty($r['json']['data']['file']['id'])) harness_register_model('File', (int)$r['json']['data']['file']['id']);
	$up = FileUpload::load_by_token((string)($r['json']['data']['upload_token'] ?? ''));
	if ($up) harness_register_model('FileUpload', (int)$up->key);
};
$r = $known($pc, 'from-the-computer.txt');
$keep($r);
check($r['status'] === 200 && empty($r['json']['data']['deduped']) && empty($r['json']['data']['file']) && !empty($r['json']['data']['upload_token']),
	'the hash of a mail attachment does not bring it into Drive: the computer has to send the bytes', $r['status'] . ' ' . substr($r['raw'], 0, 300));
$r = $known($pc, 'the-version-before.txt', $earlier);
$keep($r);
check($r['status'] === 200 && empty($r['json']['data']['deduped']) && !empty($r['json']['data']['upload_token']), 'nor does the hash of an earlier version of one', $r['status'] . ' ' . substr($r['raw'], 0, 300));
$r = $known($phone_h, 'from-the-phone.txt');
$keep($r);
check(!empty($r['json']['data']['deduped']), 'a phone need not send them', $r['status'] . ' ' . substr($r['raw'], 0, 300));
$r = $known($pc, 'again.txt');
$keep($r);
check(!empty($r['json']['data']['deduped']), 'nor the computer, once they are in Drive', $r['status'] . ' ' . substr($r['raw'], 0, 300));
$in_drive = (int)($r['json']['data']['file']['id'] ?? 0);
if ($in_drive) {   // without it the version would stand on no file, and stay
	$before = File::createFromBytes('drive ' . $earlier, 'drive-before.txt', 'text/plain', (int)$owner->key, array('fil_private' => true, 'fil_source' => 'email_attachment'));
	harness_register_model('File', (int)$before->key);
	$version = new FileVersion(NULL);
	foreach (array('fvr_fil_file_id' => $in_drive, 'fvr_fbb_file_blob_id' => (int)$before->get('fil_fbb_file_blob_id'), 'fvr_version_number' => 99,
		'fvr_usr_user_id' => (int)$owner->key, 'fvr_size_bytes' => strlen('drive ' . $earlier)) as $c => $v) $version->set($c, $v);
	FileBlob::retain((int)$before->get('fil_fbb_file_blob_id'));
	$version->save();
	$r = $known($pc, 'its-version-before.txt', 'drive ' . $earlier);
	$keep($r);
	check(!empty($r['json']['data']['deduped']), 'nor the bytes of an earlier version of a file in Drive', $r['status'] . ' ' . substr($r['raw'], 0, 300));
}

section('Signing out');
$r = api_request('POST', '/api/v1/auth/logout', $pc, array());
check($r['status'] === 200 && (new ApiKey((int)$key->key, TRUE))->get('apk_delete_time'), 'the computer signs itself out', $r['status'] . ' ' . substr($r['raw'], 0, 120));

EmailSender::$capture = null;
harness_finish();
