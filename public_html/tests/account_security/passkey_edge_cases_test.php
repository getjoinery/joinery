<?php
/** @joinery-test
 * name: passkey_edge_cases
 * tier: db
 * env: dev-test
 * needs: []
 * covers: [public_html/includes/PasskeyService.php, public_html/includes/VaultUnlock.php, public_html/includes/VaultCeremonies.php, public_html/includes/VaultClientCustody.php, public_html/includes/Login2fa.php, public_html/data/api_keys_class.php, public_html/includes/SessionControl.php, public_html/logic/passkey_login_verify_logic.php, public_html/logic/vault_passphrase_remove_logic.php, public_html/logic/vault_status_logic.php, public_html/adm/logic/admin_users_edit_logic.php]
 */
/**
 * The edges of passkey sign-in, confirmation and removal: a removal counts and
 * takes away as one step, a session borrowed through Log in as user adds no
 * factor and makes nothing that outlasts it, a refused sign-in leaves the visitor's session alone, a confirmation
 * given at sign-in lasts into the session, a deleted account's passkey opens
 * nothing, a browser already signed out does not sign itself back in, and a vault whose only passkey was made for another address, or
 * whose root does not know the passkey yet, says and does the right thing.
 *
 * Run: php tests/run.php db --filter=passkey_edge_cases
 *
 * @version 1.2 - a vault window closes when the session goes to somebody else
 * @version 1.1 - nothing made through Log in as user outlasts the visit
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

// Held output keeps the headers unsent, so the session id changes here as on the web.
ob_start();
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(__DIR__ . '/../lib/soft_authenticator.php');
require_once(__DIR__ . '/../lib/vault_fixtures.php');
require_once(__DIR__ . '/../lib/tree_walk.php');

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('passkey edge cases', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('activation_required_login', '0');

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$host = (string)parse_url($origin, PHP_URL_HOST);

$sessions = array();
$seen = function () use (&$sessions) { $sessions[session_id()] = true; };
harness_defer(function () use (&$sessions, $db) {
	$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')');
	foreach (array_keys($sessions) as $sid) $q->execute(array($sid));
});
$call = function (string $action, array $input = array()) use ($seen): LogicResult {
	$seen();
	$r = harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $input, 'POST');
	$seen();
	return $r;
};
$new_browser = function () use ($seen) { $seen(); $_SESSION = array(); SessionGuard::rotate(); $seen(); };
$sign_in_as = function (User $u) use ($session, $new_browser, $seen) { $new_browser(); $session->store_session_variables($u); $seen(); };
$register = function (User $u, SoftKey $k) use ($origin, $host, $sign_in_as): Passkey {
	$sign_in_as($u);
	$svc = new PasskeyService();
	$json = json_decode(pkt_register_response($k, $svc->getRegistrationOptions($u), $origin, $host, array('flags' => FLAG_UP | FLAG_UV | FLAG_AT)), true);
	$json['authenticatorAttachment'] = 'cross-platform';
	$json['response']['transports'] = array('usb');
	list($passkey) = $svc->verifyRegistration(json_encode($json), 'Edge key');
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	return new Passkey((int)$passkey->key, TRUE);
};
$answer = function (SoftKey $k, array $options, User $u, bool $verified = true) use ($origin, $host): array {
	return json_decode(pkt_assert_response($k, $options, $origin, $host, pkt_b64u((string)$u->key),
		array('flags' => $verified ? FLAG_UP | FLAG_UV : FLAG_UP)), true);
};
$live = function (int $vault_id, string $type) use ($db): int {
	$q = $db->prepare('SELECT COUNT(*) FROM uew_user_encryption_wrappings WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = ? AND uew_delete_time IS NULL');
	$q->execute(array($vault_id, $type));
	return (int)$q->fetchColumn();
};
$spend_codes = function (int $user_id) use ($db) {
	$db->prepare("UPDATE uew_user_encryption_wrappings SET uew_is_used = true WHERE uew_unlocker_type = 'recovery' AND uew_uev_user_encryption_vault_id IN
		(SELECT uev_user_encryption_vault_id FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ?)")->execute(array($user_id));
};
$app_on = function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_totp_enabled_time = now() WHERE usr_user_id = ?')->execute(array((int)$u->key));
	$u->load();
};
$s = Globalvars::get_instance();
$settings_db = (string)$s->get_setting('dbname', true, true);
$other = new PDO('pgsql:host=localhost dbname=' . $settings_db, (string)$s->get_setting('dbusername', true, true),
	(string)$s->get_setting('dbpassword', true, true), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
/** Whether another request could take the account's lock now. */
$free = function (int $user_id) use ($other): bool {
	$other->beginTransaction();
	$q = $other->prepare('SELECT pg_try_advisory_xact_lock(hashtext(?), ?)');
	$q->execute(array('account_unlockers', $user_id));
	$got = (bool)$q->fetchColumn();
	$other->rollBack();
	return $got;
};

// ---------------------------------------------------------------------------
section('A removal counts what is left and takes away as one step');

$new_browser();
$fx = vault_fixture_vault('EdgeRace');
$owner = $fx['user'];
VaultUnlock::registerRevocationHooks();
$during = null;
$after_check = null;
PasskeyService::onPreRevoke(function ($uid) use (&$during, $free, $owner) {
	if ((int)$uid === (int)$owner->key) $during = $free((int)$uid);
});
$spare = vault_fixture_passkey((int)$owner->key, 'Spare');
(new PasskeyService())->revoke((int)$spare->key, $owner);
check($during === false, 'no other removal on this account gets in between the count and the removal');
check($free((int)$owner->key), 'and it is free again afterwards');
check((new Passkey((int)$spare->key, TRUE))->get('pkc_delete_time') !== null, 'the passkey is gone');

$app_on($owner);
$spend_codes((int)$owner->key);
$refusal = null;
try { (new PasskeyService())->revoke((int)$fx['passkey']->key, $owner); }
catch (PasskeyRevocationVetoException $e) { $refusal = $e->getMessage(); }
check($refusal !== null && (new Passkey((int)$fx['passkey']->key, TRUE))->get('pkc_delete_time') === null,
	'the last way into a vault is still refused, in words', (string)$refusal);
check($free((int)$owner->key), 'a refused removal holds nothing');

// ---------------------------------------------------------------------------
section('Nobody adds a factor to an account they are in through Log in as user');

$member = make_user('EdgeMember');
$admin = make_user('EdgeAdmin', 10);
$sign_in_as($member);
$session->set_initial_user_id((int)$admin->key);
$r = $call('passkey_register_options', array('current_password' => 'TestPassword_EdgeMember'));
check(empty($r->data['options']) && strpos((string)$r->error, 'Log in as user') !== false, 'no passkey, even with the password', (string)$r->error);
$r = $call('passkey_register_verify', array('credential' => array('id' => 'x')));
check(strpos((string)$r->error, 'Log in as user') !== false, 'nor by the second half alone', (string)$r->error);
$r = $call('security', array('action' => 'start_enable'));
check((string)$r->redirect === '/profile/security' && empty($_SESSION['totp_setup_secret']), 'no authenticator app', (string)$r->redirect);
$sign_in_as($member);
$r = $call('passkey_register_options', array('current_password' => 'TestPassword_EdgeMember'));
check(!empty($r->data['options']), 'the person themselves may', (string)$r->error);
$r = $call('security', array('action' => 'start_enable'));
check(!empty($_SESSION['totp_setup_secret']), 'an authenticator app too');

// ---------------------------------------------------------------------------
section('Nothing made through Log in as user outlasts the visit');

harness_set_setting_mem('drive_active', '1');
$purpose = 'edge_mail';
AppAccess::setDeclarationsForTests(array('edge_plugin' => array($purpose => array('label' => 'Edge mail'))));
harness_defer(function () { AppAccess::setDeclarationsForTests(null); });
$keys_of = function (User $u): int { return (new MultiApiKey(array('user_id' => (int)$u->key, 'deleted' => false)))->count_all(); };
$visit = function (User $whose) use ($sign_in_as, $session, $admin) { $sign_in_as($whose); $session->set_initial_user_id((int)$admin->key); };
$refused = function (LogicResult $r): bool { return strpos((string)$r->error, 'Log in as user') !== false; };

$visit($member);
$r = $call('app_password_create', array('purpose' => $purpose, 'device_name' => 'Laptop'));
check($refused($r), 'no app password', (string)$r->error);
$r = $call('devices_link');
check($refused($r), 'the page that links a device says so before a code is typed', (string)$r->error);
$r = $call('drive_device_link_approve', array('code' => 'ABCD-EFGH'));
check($refused($r), 'and no device is linked', (string)$r->error);
$threw = '';
try { ApiKey::CreateAppPassword((int)$member->key, $purpose, 'Laptop'); } catch (ApiKeyException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'Log in as user') !== false, 'nor by a page of a plugin that makes its own', $threw);
$second_admin = make_user('EdgeSecondAdmin', 10);
$visit($second_admin);
$r = harness_call_logic('adm/logic/admin_api_key_edit_logic.php', 'admin_api_key_edit_logic', array('apk_name' => 'Edge', 'apk_permission' => 4), 'POST');
check($refused($r), 'no API key that acts as another administrator', (string)$r->error);
check($keys_of($member) === 0 && $keys_of($second_admin) === 0, 'nothing was left behind');

// A key the visited account has already: no new secret, no change, no coming back.
$sign_in_as($second_admin);
$own = new ApiKey(NULL);
foreach (array('apk_usr_user_id' => (int)$second_admin->key, 'apk_name' => 'Edge own', 'apk_public_key' => 'public_' . bin2hex(random_bytes(8)),
	'apk_secret_key' => 'as it was', 'apk_permission' => 1, 'apk_is_active' => true) as $field => $value) $own->set($field, $value);
$own->save();
harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$own->key);
$on_key = function (string $action) use ($own): LogicResult {
	return harness_call_logic('adm/logic/admin_api_key_logic.php', 'admin_api_key_logic', array('apk_api_key_id' => (int)$own->key, 'action' => $action), 'POST');
};
$visit($second_admin);
check($refused($on_key('regenerate_secret')) && (new ApiKey($own->key, TRUE))->get('apk_secret_key') === 'as it was', 'a key the account has gets no new secret');
check($refused(harness_call_logic('adm/logic/admin_api_key_edit_logic.php', 'admin_api_key_edit_logic',
	array('apk_api_key_id' => (int)$own->key), 'GET')), 'nor a change');
$on_key('soft_delete');
check((bool)(new ApiKey($own->key, TRUE))->get('apk_delete_time'), 'taking a key away is never refused');
check($refused($on_key('undelete')) && (bool)(new ApiKey($own->key, TRUE))->get('apk_delete_time'), 'and bringing it back is');
$r = $call('push_subscribe', array('endpoint' => 'https://push.example/x', 'p256dh' => 'x', 'auth' => 'x'));
check($refused($r) || strpos((string)$r->error, 'cannot send push') !== false, 'no alerts of the account on the visitor\'s browser', (string)$r->error);
if (class_exists('ManagementHandover')) {
	$r = harness_call_logic('plugins/server_manager/logic/handover_operator_logic.php', 'handover_operator_logic', array('do' => 'issue_code'), 'POST');
	check($refused($r), 'no handover code', (string)$r->error);
	$visit($member);
	$r = harness_call_logic('plugins/server_manager/logic/services_authorize_logic.php', 'services_authorize_logic',
		array('site' => 'edge.example', 'return' => 'https://edge.example/back', 'state' => 'abc', 'challenge' => str_repeat('a', 64)), 'GET');
	check(strpos((string)($r->data['problem'] ?? ''), 'Log in as user') !== false, 'no outside site linked to the account', (string)($r->data['problem'] ?? $r->redirect));
}
if (class_exists('DnsResolverAccess')) {
	$visit($second_admin);
	$r = harness_call_logic('plugins/dns_filtering/logic/resolver_key_issue_logic.php', 'resolver_key_issue_logic', array('slot' => 'primary'), 'POST');
	check($refused($r), 'no DNS server key', (string)$r->error);
}

// Every file that makes a key, and why a visit cannot get one there. A new one
// is added here once it calls ApiKey::visitorRefusal(), or with the reason it need not.
$makers = array(
	'data/api_keys_class.php' => 'CreateAppPassword() refuses; CreateSessionKey() and CreateDriveKey() are for their callers to guard',
	'includes/ApiAuth.php' => 'after the account\'s own password or passkey',
	'includes/SandboxCredentials.php' => 'a sandboxed plugin\'s own',
	'logic/app_password_create_logic.php' => 'refuses',
	'logic/drive_device_link_approve_logic.php' => 'refuses',
	'adm/logic/admin_api_key_edit_logic.php' => 'refuses',
	'plugins/dns_filtering/includes/DnsResolverAccess.php' => 'resolver_key_issue refuses',
	'plugins/joinery_ai/data/ai_hosts_class.php' => 'CreateAppPassword() refuses; asked for by the computer itself, with its own credential',
	'plugins/joinery_ai/logic/ai_host_link_approve_logic.php' => 'CreateAppPassword() refuses',
	'plugins/mail_apps/includes/MailAppGateway.php' => 'CreateAppPassword() refuses',
	'plugins/mailbox/includes/FleetProvisionSeeding.php' => 'a machine account\'s',
	'plugins/server_manager/includes/ManagementHandover.php' => 'handover_operator refuses',
	'plugins/server_manager/includes/ProvisioningSetup.php' => 'a machine account\'s',
	'plugins/server_manager/includes/services/ServicesConnect.php' => 'services_authorize refuses',
);
$root = dirname(__DIR__, 2);
$found = array();
foreach (array('adm', 'ajax', 'api', 'data', 'includes', 'logic', 'plugins', 'utils', 'views') as $dir) {
	$walk = tree_walk($root . '/' . $dir, RecursiveIteratorIterator::LEAVES_ONLY, function ($f) {
		return $f->isDir() ? !in_array($f->getFilename(), array('tests', 'node_modules', 'vendor', 'assets'), true) : $f->getExtension() === 'php';
	});
	foreach ($walk as $file) {
		if (preg_match('/new ApiKey\(\s*NULL\s*\)|ApiKey::Create(SessionKey|DriveKey|AppPassword)\((\(int\)\s*)?\$/i', (string)file_get_contents($file->getPathname()))) {
			$found[] = substr($file->getPathname(), strlen($root) + 1);
		}
	}
}
$unknown = array_diff($found, array_keys($makers));
check($found && !$unknown, 'every place that makes a key is known, and what it does in a visit', implode(', ', $unknown));

$sign_in_as($member);
$r = $call('app_password_create', array('purpose' => $purpose, 'device_name' => 'Laptop'));
check(!empty($r->data['password']) && $keys_of($member) === 1, 'the person themselves makes an app password', (string)$r->error);
harness_register_row('apk_api_keys', 'apk_api_key_id', (int)($r->data['credential_id'] ?? 0));
$r = $call('devices_link');
check(!$r->error, 'and may link a device', (string)$r->error);

// ---------------------------------------------------------------------------
section('A vault window closes when the session goes to somebody else');

$vault_member = make_user('EdgeWindow');
$window_of = function (User $u): bool { return VaultUnlock::isOpen((int)$u->key); };
$sign_in_as($vault_member);
vault_fixture_open_window((int)$vault_member->key, (new SealedBox())->generateKeypair()['secret']);
$held = 'vault:' . session_id() . ':' . (int)$vault_member->key . ':user';
$was = vault_store_get($held) !== null && $window_of($vault_member);
$session->store_session_variables($admin);
check($was && vault_store_get($held) === null, 'the person before leaves no key behind');

// ---------------------------------------------------------------------------
section('A browser that was already signed out does not sign itself back in');

$twice = make_user('EdgeTwice');
$token = str_repeat('ab', 32);
$remembered = json_encode(array(array('hash' => hash('sha256', $token), 'expires' => time() + 86400),
	array('hash' => hash('sha256', 'another'), 'expires' => time() + 86400)));
$remember = function () use ($db, $twice, $remembered) {
	$db->prepare('UPDATE usr_users SET usr_remember_tokens = ?::jsonb WHERE usr_user_id = ?')->execute(array($remembered, (int)$twice->key));
	return new User((int)$twice->key, TRUE);
};
$row = function () use ($twice) { $u = new User((int)$twice->key, TRUE); return array((int)$u->get('usr_session_generation'),
	count((array)json_decode((string)(is_string($u->get('usr_remember_tokens')) ? $u->get('usr_remember_tokens') : json_encode($u->get('usr_remember_tokens'))), true))); };
$_COOKIE['tt'] = $token;
$sign_in_as($remember());
$loaded = $remember();
$session->end_other_sessions($loaded);
list($generation, $tokens) = $row();
check((int)$_SESSION['session_generation'] === $generation && $tokens === 1, 'a signed-in browser stays, and only it is remembered', $generation . ' / ' . $tokens);
check((int)$loaded->get('usr_session_generation') === $generation, 'the caller\'s object says the same');

// Its request began, and meanwhile the owner changed the password elsewhere.
$loaded = $remember();
$db->prepare('UPDATE usr_users SET usr_session_generation = usr_session_generation + 1, usr_remember_tokens = NULL WHERE usr_user_id = ?')->execute(array((int)$twice->key));
$session->end_other_sessions($loaded);
list($generation, $tokens) = $row();
check((int)$_SESSION['session_generation'] < $generation, 'one ended meanwhile is not stamped back in', $_SESSION['session_generation'] . ' of ' . $generation);
check($tokens === 0, 'and the remembered browser that was dropped stays dropped', (string)$tokens);
unset($_COOKIE['tt']);

// ---------------------------------------------------------------------------
section('A refused passkey sign-in leaves the visitor\'s session as it was');

$new_browser();
$vf = vault_fixture_vault('EdgeHolder');
$holder_key = new SoftKey();
$register($vf['user'], $holder_key);
$sign_in = function (SoftKey $k, User $u, bool $verified = true) use ($call, $answer): LogicResult {
	$o = $call('passkey_login_options');
	return $call('passkey_login_verify', array('credential' => $answer($k, $o->data['options'], $u, $verified)));
};
$new_browser();
new FormWriterV2HTML5('login_form');
$_SESSION['edge_marker'] = 'kept';
$sid = session_id();
$token = $_SESSION['csrf_tokens']['login_form']['token'] ?? null;
$r = $sign_in($holder_key, $vf['user']);
check(strpos((string)$r->error, 'signs in with a password') !== false, 'a vault holder is told to use the password', (string)$r->error);
check(empty($_SESSION['loggedin']) && session_id() === $sid, 'no session was opened');
check($token !== null && ($_SESSION['csrf_tokens']['login_form']['token'] ?? null) === $token && ($_SESSION['edge_marker'] ?? null) === 'kept',
	'the password form on the same page still works');

// ---------------------------------------------------------------------------
section('An account with no password: a key that can verify its person has to');

$nopw = make_user('EdgeNoPassword');
$nk = new SoftKey();
$register($nopw, $nk);
$db->prepare('UPDATE usr_users SET usr_password = NULL WHERE usr_user_id = ?')->execute(array((int)$nopw->key));
$nopw->load();
$new_browser();
$r = $sign_in($nk, $nopw, false);
check((string)$r->error !== '' && empty($_SESSION['loggedin']), 'a touch without its PIN is refused', (string)$r->error);
$r = $sign_in($nk, $nopw, true);
check($r->error === null && !empty($_SESSION['loggedin']), 'with it the person is in', (string)$r->error);

// ---------------------------------------------------------------------------
section('A deleted account\'s passkey opens nothing');

$gone = make_user('EdgeGone');
$gk = new SoftKey();
$register($gone, $gk);
$db->prepare('UPDATE usr_users SET usr_delete_time = now() WHERE usr_user_id = ?')->execute(array((int)$gone->key));
$new_browser();
$r = $sign_in($gk, $gone);
check((string)$r->error !== '' && empty($_SESSION['loggedin']), 'no sign-in', (string)$r->error);
$gone->load();
check(ApiAuth::accountRefusal($gone, false) !== null, 'and no password reset');

// ---------------------------------------------------------------------------
section('A passkey answered at password sign-in is the first confirmation');

$two = make_user('EdgeTwoStep');
$tk = new SoftKey();
$register($two, $tk);
$new_browser();
new FormWriterV2HTML5('login_form');
harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $two->get('usr_email'), 'password' => 'TestPassword_EdgeTwoStep',
	'_csrf_token' => $_SESSION['csrf_tokens']['login_form']['token'] ?? ''), 'POST');
$before = session_id();
$o = $call('login_2fa_passkey_options');
$r = $call('login_2fa_passkey_verify', array('credential' => $answer($tk, (array)($o->data['options'] ?? array()), $two)));
check(!empty($_SESSION['loggedin']) && session_id() !== $before, 'signed in, under a new session id', (string)$r->error);
check($session->has_recent_second_factor(), 'and not asked again at once');

// ---------------------------------------------------------------------------
section('A vault whose only passkey was made for another address');

$new_browser();
$mv = vault_fixture_vault('EdgeMoved');
$sign_in_as($mv['user']);
check((int)$call('vault_status')->data['passkey_wrapping_count'] === 1, 'counted while it works here');
$mv['passkey']->set('pkc_rp_id', 'old.example.com');
$mv['passkey']->save();
$st = $call('vault_status')->data;
check((int)$st['passkey_wrapping_count'] === 0 && (int)$st['unused_recovery_code_count'] === 10, 'the unlock dialog is not told of it, and is of the codes');
$r = $call('vault_unlock_options', array('with_root' => 1));
check(empty($r->data['options']) && strpos((string)$r->error, 'recovery code') !== false, 'asked for anyway, unlocking points to a recovery code', (string)$r->error);
$r = $call('vault_rotate_options');
check(empty($r->data['options']) && strpos((string)$r->error, 'recovery code') !== false, 'so does a new key', (string)$r->error);

// ---------------------------------------------------------------------------
section('A passphrase stays while it is all that opens the root');

$new_browser();
$pf = vault_fixture_vault('EdgePhrase', 'a long enough phrase');
$pv = (int)$pf['vault']->key;
$proot = UserEncryptionVault::loadForUser((int)$pf['user']->key, VaultScopes::ROOT_SCOPE);
$sign_in_as($pf['user']);
$session->stamp_second_factor();
$newer = vault_fixture_passkey((int)$pf['user']->key, 'Newer');
// It opens the account vault; the root has not learned it.
$w = (new MultiUserEncryptionWrapping(array('vault_id' => $pv, 'unlocker_type' => 'passphrase')))->first();
$db->prepare("INSERT INTO uew_user_encryption_wrappings (uew_uev_user_encryption_vault_id, uew_unlocker_type, uew_pkc_passkey_credential_id, uew_key_generation, uew_wrapped_secret_key, uew_create_time)
	VALUES (?, 'passkey', ?, ?, ?, now())")->execute(array($pv, (int)$newer->key, (int)$w->get('uew_key_generation'), (string)$w->get('uew_wrapped_secret_key')));
check(!VaultClientCustody::rootKnowsPasskey((int)$pf['user']->key, (int)$newer->key), 'the root does not know the newer passkey');
$spend_codes((int)$pf['user']->key);
$r = $call('vault_passphrase_remove');
check((string)$r->error !== '' && $live($pv, 'passphrase') === 1 && $live((int)$proot->key, 'passphrase') === 1,
	'with no codes left, removing the phrase is refused and both halves stay', (string)$r->error);
$db->prepare("INSERT INTO uew_user_encryption_wrappings (uew_uev_user_encryption_vault_id, uew_unlocker_type, uew_pkc_passkey_credential_id, uew_key_generation, uew_wrapped_secret_key, uew_create_time)
	VALUES (?, 'passkey', ?, ?, 'x', now())")->execute(array((int)$proot->key, (int)$newer->key, (int)$proot->get('uev_key_generation')));
check(VaultClientCustody::rootKnowsPasskey((int)$pf['user']->key, (int)$newer->key), 'once the root knows it');
$r = $call('vault_passphrase_remove');
check($r->error === null && $live($pv, 'passphrase') === 0 && $live((int)$proot->key, 'passphrase') === 0, 'both halves go', (string)$r->error);

// ---------------------------------------------------------------------------
section('A key change that lost a race to another one touches nothing');

$new_browser();
$rf = vault_fixture_vault('EdgeRotate');
$stale = new UserEncryptionVault((int)$rf['vault']->key, TRUE);
$gen = (int)$stale->get('uev_key_generation');
$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_key_generation = ? WHERE uew_uev_user_encryption_vault_id = ?')->execute(array($gen + 1, (int)$stale->key));
SealedEgressGuard::isolate(function () use ($db, $gen, $stale) {
	$db->prepare('UPDATE uev_user_encryption_vaults SET uev_key_generation = ? WHERE uev_user_encryption_vault_id = ?')->execute(array($gen + 1, (int)$stale->key));
});
$codes = vault_fixture_code_set($rf['root_salt']);
$why = null;
try {
	(new VaultCeremonies())->rotate($rf['user'], $stale, (int)$rf['passkey']->key, 'x', $rf['kek'], '', $codes['set'],
		array('recovery' => vault_fixture_root_recovery($rf['root_salt'], $codes, $rf['root_secret'])), false);
} catch (Throwable $e) { $why = $e->getMessage(); }
check(strpos((string)$why, 'another window') !== false, 'it stops and says why', (string)$why);
check($live((int)$stale->key, 'passkey') === 1 && $live((int)$stale->key, 'recovery') === 10, 'every unlocker of the new key is still there');

// ---------------------------------------------------------------------------
section('An administrator confirms before raising a level');

$boss = make_user('EdgeBoss', 10);
$app_on($boss);
$target = make_user('EdgeTarget');
$raise = function () use ($target): LogicResult {
	return harness_call_logic('adm/logic/admin_users_edit_logic.php', 'admin_users_edit_logic', array('usr_user_id' => (int)$target->key, 'edit_primary_key_value' => (int)$target->key,
		'usr_first_name' => 'Edge', 'usr_last_name' => 'Target', 'usr_permission' => '10'), 'POST');
};
$sign_in_as($boss);
$r = $raise();
$target->load();
check(strpos((string)$r->redirect, '/profile/verify-stepup') === 0 && (int)$target->get('usr_permission') === 0, 'unconfirmed, the level stays', (string)$r->redirect . $r->error);
$session->stamp_second_factor();
$r = $raise();
$target->load();
check((int)$target->get('usr_permission') === 10, 'confirmed, it changes', (string)$r->error);

harness_finish();
