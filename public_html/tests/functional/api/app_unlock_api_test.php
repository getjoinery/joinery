<?php
/** @joinery-test
 * name: api_app_unlock
 * tier: db
 * env: dev-only
 * needs: [dev-web]
 * covers: [public_html/logic/app_unlock_*_logic.php, public_html/includes/AppUnlock.php, public_html/includes/ApiAuth.php, public_html/logic/drive_move_logic.php]
 */
/**
 * A phone that opens Private content, through the running site: who may call
 * which of the seven actions, the whole way from the app through the page and
 * back, the X-Joinery-Unlock header, and that an app that reads lowers nothing.
 * The rules themselves are tests/vault/app_unlock_*_test.php.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);
require_once(__DIR__ . '/../../lib/app_unlock_phone.php');
app_unlock_no_mail();
if (SealedBox::pqReadyReason() !== null || !vault_ensure_session()) {
	harness_skip('this process cannot seal with post-quantum keys, or has no session');
	harness_finish();
}

$call = function (string $action, array $body, array $headers, ?string $jar = null): array {
	$opts = array('headers' => $headers, 'body' => $body ?: array('_' => 1));
	if ($jar !== null) { $opts['jar'] = $jar; }
	$r = harness_request('POST', '/api/v1/action/' . $action, $opts);
	return array('status' => $r['status'], 'data' => $r['json']['data'] ?? array(), 'error' => $r['json']['error'] ?? '', 'type' => $r['json']['errortype'] ?? '', 'raw' => $r['raw']);
};
$app_actions = array('app_unlock_start', 'app_unlock_finish', 'app_unlock_open', 'app_unlock_status', 'app_unlock_lock');

$fx = app_unlock_person('Api');
$uid = (int)$fx['user']->key;
$phone = new AppUnlockPhone($fx['user'], 'Api phone');
// The site's own sign-in for it: the secret is known only when a key is made.
$made = ApiKey::CreateSessionKey($uid, 'Api phone');
harness_register_model('ApiKey', (int)$made['api_key']->key);
$phone->key = $made['api_key'];
$keys = key_headers($made['api_key']->get('apk_public_key'), $made['secret_key']);

section('Who may call them');
$machine = make_machine_key($uid, 'machine');
$drive = ApiKey::CreateDriveKey($uid, 'computer');
harness_register_model('ApiKey', (int)$drive['api_key']->key);
$others = array(
	'a machine key'          => array(key_headers($machine['api_key']->get('apk_public_key'), $machine['secret_key']), null),
	'a linked computer'      => array(key_headers($drive['api_key']->get('apk_public_key'), $drive['secret_key']), null),
);
foreach (array_keys(AppAccess::purposes()) as $purpose) {
	if (!AppAccess::isAvailable($purpose) || !AppAccess::mayHave($purpose, 0)) { continue; }
	$app_password = ApiKey::CreateAppPassword($uid, $purpose, 'Program');
	harness_register_model('ApiKey', (int)$app_password['api_key']->key);
	$others['an app password (' . $purpose . ')'] = array(array('X-Joinery-App-Username: ' . $fx['user']->get('usr_email'), 'X-Joinery-App-Secret: ' . $app_password['password']), null);
}
$guest = harness_jar_new('jyguest');
harness_request('GET', '/unlock_app', array('jar' => $guest));
$others['a visitor'] = array(harness_csrf_header(harness_jar_csrf($guest)), $guest);
$member = make_user('AppUnlockMember');
$jar = harness_jar_new('jymember');
$token = harness_web_login($jar, $member->get('usr_email'), 'TestPassword_AppUnlockMember');
check($token !== null, 'a member signs in to the website');
$others['a browser'] = array(harness_csrf_header($token), $jar);
foreach ($others as $who => $with) {
	$let = array();
	foreach ($app_actions as $action) {
		$r = $call($action, $phone->startInput() + array('request' => str_repeat('0', 64), 'code' => str_repeat('0', 64), 'holder' => str_repeat('0', 64),
			'answer' => str_repeat('A', 43), 'sealed_hash' => str_repeat('0', 64)), $with[0], $with[1]);
		if ($r['status'] === 200) { $let[] = $action; }
	}
	check($let === array(), $who . ' can call none of the app\'s five', implode(', ', $let));
}
foreach (array('app_unlock_options', 'app_unlock_confirm') as $action) {
	$r = $call($action, array('request' => str_repeat('0', 64)), $others['a visitor'][0], $guest);
	check($r['status'] !== 401 && ($r['data']['reason'] ?? '') === 'expired', $action . ' answers a visitor: there is no such request', $r['status'] . ' ' . $r['raw']);
	$r = $call($action, array('request' => str_repeat('0', 64)), $keys);
	check($r['status'] !== 200 && ($r['data']['reason'] ?? '') === '', 'and is for the page alone, not for a key', $r['status'] . ' ' . $r['error']);
}

section('The page');
$page = harness_request('GET', '/unlock_app', array('jar' => $guest, 'accept' => null));
check($page['status'] === 200 && harness_header_matches($page['headers'], '/^cache-control:.*no-store/i') && harness_header_matches($page['headers'], '/^referrer-policy: *no-referrer/i'),
	'kept nowhere, and its address goes nowhere', json_encode($page['headers']));
check(strpos($page['body'], 'noindex') !== false && strpos($page['body'], 'unlock-app.js') !== false && !preg_match('/<nav\b/i', $page['body']), 'not for search engines, and no menu on it');
check(!preg_match('/>\s*Unlock\b/', $page['body']), 'it never says Unlock: it lets a phone do so from now on');

section('The whole way');
$with_secret = function (string $secret) use ($keys) { return array_merge($keys, array('X-Joinery-Unlock: ' . $secret)); };
$r = $call('app_unlock_status', array(), $keys);
check($r['status'] === 200 && $r['data']['vault'] === true && $r['data']['phone'] === null && $r['data']['unlocked'] === false, 'not set up yet', $r['raw']);
$start = $call('app_unlock_start', $phone->startInput(), $keys);
$request = (string)($start['data']['request'] ?? '');
check($start['status'] === 200 && strlen($request) === 64, 'the app starts', $start['raw']);
// On the page with another member signed in: who is signed in there makes no difference.
$options = $call('app_unlock_options', array('request' => $request), harness_csrf_header($token), $jar);
check(($options['data']['way'] ?? '') === 'passkey', 'the page asks for a passkey, whoever is signed in in that browser', $options['raw']);
$confirmed = $call('app_unlock_confirm', array('request' => $request) + $fx['confirm']($options['data']), harness_csrf_header($token), $jar);
$code = app_unlock_code((string)($confirmed['data']['return_url'] ?? ''));
check($code !== '', 'and answers with the way back', $confirmed['status'] . ' ' . $confirmed['error']);
$holder = $phone->newSecret();
$done = $call('app_unlock_finish', array('request' => $request, 'code' => $code, 'holder' => $holder), $keys);
check($done['status'] === 200 && ($done['data']['unlocked'] ?? false) === true, 'the app finishes', $done['raw']);
$r = $call('app_unlock_status', array(), $with_secret($phone->secret));
check(($r['data']['unlocked'] ?? null) === true && is_array($r['data']['phone']), 'open for a request with the window secret', $r['raw']);
$r = $call('app_unlock_status', array(), $keys);
check(($r['data']['unlocked'] ?? null) === false, 'locked for one without it');
check($phone->x_public !== '' && ($r['data']['phone']['fingerprint'] ?? '') === hash('sha256', $phone->x_public . $phone->chip_public), 'the app can tell its own keys by their fingerprint');

section('What reading is, and what it is not');
$work = function (array $in, ?string $secret) use ($call, $keys, $with_secret) { return $call('vault_deferred_work', $in, $secret === null ? $keys : $with_secret($secret)); };
$r = $work(array('foreground' => true), $phone->secret);
check($r['status'] === 200 && $r['data']['locked'] === false, 'mail that waits is opened for an app that is open', $r['raw']);
$r = $work(array('foreground' => true), null);
check($r['status'] === 200 && $r['data']['locked'] === true, 'a copy of its sign-in, without the window secret, finds it locked', $r['raw']);
$r = $work(array('foreground' => true), bin2hex(random_bytes(32)));
check(($r['data']['locked'] ?? null) === true, 'with another secret too');
check($work(array(), $phone->secret)['status'] !== 200 && $work(array('foreground' => true, 'lane' => 'long'), $phone->secret)['status'] !== 200, 'the site\'s other work is not done for an app');
foreach (array('calendar_level_change', 'calendar_level_batch', 'drive_level_change', 'drive_level_batch', 'joinery_ai/chat_level_batch') as $action) {
	$r = $call($action, array('level' => 'standard', 'to' => 'standard', 'folder_id' => 1, 'conversation_id' => 1), $with_secret($phone->secret));
	check(in_array($r['status'], array(401, 403), true), $action . ' refuses it', $r['status'] . ' ' . $r['error']);
}
if (class_exists('AiConversation')) {
	$chat = new AiConversation(NULL);
	$chat->set('aic_owner_user_id', $uid);
	$chat->set('aic_security_level', ProtectionLevel::PRIVATE_);
	$chat->save();
	harness_register_model('AiConversation', (int)$chat->key);
	$r = $call('joinery_ai/chat_set_capabilities', array('conversation_id' => (int)$chat->key, 'field' => 'security_level', 'value' => ' Standard '), $with_secret($phone->secret));
	$now = (new AiConversation((int)$chat->key, TRUE))->get('aic_security_level');
	check($r['status'] !== 200 && $now === ProtectionLevel::PRIVATE_, 'a protected chat is not made Standard by an app', $r['status'] . ' ' . $r['error'] . ' ' . $now);
} else {
	harness_skip('the AI plugin is not active here');
}
// A move out of a Private folder opens the file for good.
$folder = new Folder(NULL);
$folder->set('fol_name', 'Private folder');
$folder->set('fol_usr_user_id', $uid);
$folder->set('fol_protection_level', ProtectionLevel::PRIVATE_);
$folder->save();
harness_register_model('Folder', (int)$folder->key);
$file = File::createFromBytes('private words', 'notes.txt', 'text/plain', $uid, array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
harness_register_model('File', (int)$file->key);
$file->set('fil_fol_folder_id', (int)$folder->key);
$file->save();
DriveSealed::sealExistingFile($file);
$r = $call('drive_move', array('entity_type' => 'file', 'entity_id' => (int)$file->key, 'parent_id' => 0), $with_secret($phone->secret));
$after = new File((int)$file->key, TRUE);
check($after->is_sealed() && ($r['data']['reason'] ?? '') === 'vault_needed', 'drive_move does not open a Private file for good for an app that is open', $r['raw']);

section('A staff key writes no protection level (S627)');
$admin = make_user('AppUnlockAdmin', 10);
$staff = make_machine_key((int)$admin->key, 'staff', 4);
$staff_keys = key_headers($staff['api_key']->get('apk_public_key'), $staff['secret_key']);
$owner = make_user('AppUnlockOwner');
$stored = function (int $user_id): ?string {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT cpr_protection_level FROM cpr_calendar_preferences WHERE cpr_usr_user_id = ?');
	$q->execute(array($user_id));
	$level = $q->fetchColumn();
	return $level === false ? null : $level;
};
$r = api_request('POST', '/api/v1/CalendarPreference?cpr_usr_user_id=' . $owner->key . '&cpr_protection_level=private', $staff_keys);
check($stored((int)$owner->key) !== 'private', 'a create with a level: the level is not taken', $r['status'] . ' ' . json_encode($stored((int)$owner->key)));
$member_row = make_user('AppUnlockRow');
$pref = new CalendarPreference(NULL);
$pref->set('cpr_usr_user_id', (int)$member_row->key);
$pref->set('cpr_protection_level', ProtectionLevel::PRIVATE_);
$pref->save();
harness_register_row('cpr_calendar_preferences', 'cpr_calendar_preference_id', (int)$pref->key);
$r = api_request('PUT', '/api/v1/CalendarPreference/' . $pref->key . '?cpr_protection_level=standard&cpr_summary_hour=9', $staff_keys);
$after = new CalendarPreference((int)$pref->key, TRUE);
check($after->get('cpr_protection_level') === 'private' && (int)$after->get('cpr_summary_hour') === 9, 'an update: the hour is written, the level stays',
	$r['status'] . ' ' . $after->get('cpr_protection_level') . ' ' . $after->get('cpr_summary_hour'));

section('It ends');
$r = $call('app_unlock_lock', array(), $keys);
check($r['status'] === 200 && ($call('app_unlock_status', array(), $with_secret($phone->secret))['data']['unlocked'] ?? null) === false, 'Lock Now in the app', $r['raw']);
$app = $call('app_unlock_status', array(), $keys)['data']['phone'];
$sealed = (string)SealedBox::b64url_decode($app['sealed']);
$holder = $phone->newSecret();
$r = $call('app_unlock_open', array('answer' => SealedBox::b64url($phone->kek($sealed, (string)SealedBox::b64url_decode($app['chip_ephemeral']))),
	'sealed_hash' => hash('sha256', $sealed), 'holder' => $holder), $keys);
check($r['status'] === 200 && ($work(array('foreground' => true), $phone->secret)['data']['locked'] ?? null) === false, 'and it opens by itself the next time', $r['raw']);
$r = harness_request('POST', '/api/v1/auth/logout', array('headers' => $keys, 'body' => array('_' => 1)));
check($r['status'] === 200 && $phone->row() === null, 'signing out of the app removes the phone', $r['raw']);

harness_finish();
?>
