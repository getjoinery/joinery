<?php
/** @joinery-test
 * name: app_passkey_login
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * App passkey sign-in (specs/app_passkey_sign_in.md): an Android app the site
 * vouches for signs in with a user-verified passkey and gets a session key;
 * any other app, an unverified touch, a replayed or foreign ceremony token, a
 * vault holder and a disabled account get none. A password sign-in to an
 * account whose only second factor is a passkey is refused with a way in that
 * works for that account. Assertions are signed by the
 * software authenticator (tests/lib/soft_authenticator.php) with the origin
 * an Android app's assertion carries.
 *
 * @version 1.1 - the password door's words for a passkey-only account (card 449)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
require_once(__DIR__ . '/../../lib/soft_authenticator.php');
require_once(__DIR__ . '/../../lib/http.php');

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('app passkey sign-in', 'no session could be started on the CLI');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$tokens = array();
harness_defer(function () use (&$tokens, $db) {
	foreach ($tokens as $t) {
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ?')->execute(array('app:' . hash('sha256', $t)));
	}
	$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, \'UTF8\')), \'hex\')')->execute(array(session_id()));
});

// One trusted app; its signing certificate's fingerprint, and the origin its
// assertions carry (base64url of the 32 bytes).
$trusted_print = strtoupper(implode(':', str_split(bin2hex(random_bytes(32)), 2)));
$other_print = strtoupper(implode(':', str_split(bin2hex(random_bytes(32)), 2)));
$app_origin = function (string $print) {
	return 'android:apk-key-hash:' . pkt_b64u(hex2bin(str_replace(':', '', $print)));
};
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('passkey_android_apps', json_encode(array(
	array('package' => 'com.example.member', 'sha256' => array(strtolower($trusted_print))),
	array('package' => 'not a package', 'sha256' => array($other_print)),
	array('package' => 'com.example.broken', 'sha256' => array('not-a-fingerprint')),
)));

$site_origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$rp_id = (string)parse_url($site_origin, PHP_URL_HOST);
$session = SessionControl::get_instance();

/** Register $k for $u through the website ceremony; returns the Passkey. */
$register = function (User $u, SoftKey $k) use ($site_origin, $rp_id, $session) {
	if (session_id() === '') @session_start();
	$session->store_session_variables($u);
	$svc = new PasskeyService();
	$options = $svc->getRegistrationOptions($u);
	list($passkey) = $svc->verifyRegistration(pkt_register_response($k, $options, $site_origin, $rp_id), 'app test');
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$passkey->key);
	$_SESSION = array();
	return $passkey;
};

/** Options for an app ceremony: [token, options]. */
$begin = function () use (&$tokens) {
	$token = bin2hex(random_bytes(32));
	$tokens[] = $token;
	$svc = new PasskeyService();
	$svc->useCeremonyToken($token);
	return array($token, $svc->getAuthenticationOptions(null, 'required'));
};

/** Sign in as an app: the ApiAuth result. */
$app_sign_in = function (SoftKey $k, User $u, string $origin, array $mut = array(), ?array $ceremony = null) use ($begin, $rp_id) {
	list($token, $options) = $ceremony ?? $begin();
	$assertion = json_decode(pkt_assert_response($k, $options, $origin, $rp_id, pkt_b64u((string)$u->key), $mut), true);
	$result = ApiAuth::attemptPasskeyLogin($mut['send_token'] ?? $token, $assertion, 'app test');
	if (!empty($result['api_key'])) {
		harness_register_key_id($result['api_key']->key);
	}
	return $result;
};

$keys_of = function (User $u) use ($db) {
	$st = $db->prepare('SELECT count(*) FROM apk_api_keys WHERE apk_usr_user_id = ?');
	$st->execute(array($u->key));
	return (int)$st->fetchColumn();
};

$member = make_user('AppPk');
$key = new SoftKey(-7);
$register($member, $key);

// ─────────────────────────────────────────────────────────────────────────────
section('The trusted-app list');

$apps = PasskeyService::androidApps();
check(count($apps) === 1 && $apps[0]['package'] === 'com.example.member' && $apps[0]['sha256'] === array($trusted_print),
	'only the well-formed entry is trusted, its fingerprint upper-cased', json_encode($apps));
check(PasskeyService::androidOrigins() === array($app_origin($trusted_print)),
	'its origin is android:apk-key-hash: and the base64url of the fingerprint bytes', json_encode(PasskeyService::androidOrigins()));

// ─────────────────────────────────────────────────────────────────────────────
section('Options');

list($t, $opts) = $begin();
check(($opts['userVerification'] ?? '') === 'required', 'an app ceremony requires user verification', (string)($opts['userVerification'] ?? ''));
check(empty($opts['allowCredentials']), 'no name is taken, so no credential list is given', json_encode($opts['allowCredentials'] ?? null));
check(($opts['rpId'] ?? '') === $rp_id, 'the passkey is the site\'s own (rpId is the site host)', (string)($opts['rpId'] ?? ''));

// ─────────────────────────────────────────────────────────────────────────────
section('A trusted app signs in');

$before = $keys_of($member);
$r = $app_sign_in($key, $member, $app_origin($trusted_print));
check(!empty($r['ok']) && $r['user']->key == $member->key && !empty($r['secret_key']),
	'a user-verified passkey from the trusted app mints a session key', json_encode(array('reason' => $r['reason'] ?? null, 'message' => $r['message'] ?? null)));
check($keys_of($member) === $before + 1, 'exactly one key row is created');
check(($_SESSION['usr_user_id'] ?? null) === null, 'no website session is opened');

$r = $app_sign_in($key, $member, $site_origin);
check(!empty($r['ok']), 'the site\'s own origin is accepted too (a browser assertion is as good)', (string)($r['message'] ?? ''));

// ─────────────────────────────────────────────────────────────────────────────
section('Refused');

$before = $keys_of($member);
$r = $app_sign_in($key, $member, $app_origin($other_print));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'passkey', 'an app the site does not vouch for is refused', json_encode($r['reason'] ?? null));

$r = $app_sign_in($key, $member, $app_origin($trusted_print), array('flags' => FLAG_UP));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'passkey', 'a touch without user verification is refused');

$ceremony = $begin();
$first = $app_sign_in($key, $member, $app_origin($trusted_print), array(), $ceremony);
$again = $app_sign_in($key, $member, $app_origin($trusted_print), array(), $ceremony);
check(!empty($first['ok']) && empty($again['ok']) && ($again['reason'] ?? '') === 'passkey',
	'a ceremony token answers once: the replay is refused');
$before = $keys_of($member);

$r = $app_sign_in($key, $member, $app_origin($trusted_print), array('send_token' => bin2hex(random_bytes(32))));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'passkey', 'an assertion sent under another token is refused');

$r = $app_sign_in($key, $member, $app_origin($trusted_print), array('send_token' => 'short'));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'passkey', 'a token too short to be one of ours is refused');
check($keys_of($member) === $before, 'no refusal created a key');

// A vault holder: the passkey never opens both doors.
$holder = make_user('AppPkVault');
$holder_key = new SoftKey(-7);
$register($holder, $holder_key);
$db->prepare("INSERT INTO uev_user_encryption_vaults (uev_usr_user_id, uev_scope, uev_custody, uev_public_key, uev_salt) VALUES (?, 'user', 'server', 'test', 'test')")
	->execute(array($holder->key));
$vault_id = (int)$db->lastInsertId();
harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', $vault_id);
$r = $app_sign_in($holder_key, $holder, $app_origin($trusted_print));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'vault_holder' && $keys_of($holder) === 0,
	'a vault holder is refused and no key is made', json_encode($r['reason'] ?? null));

// The password on either account: refused, with a way in that works for it.
// The passkey button opens no vault holder's account, so it is not named there.
$password_door = function (User $u, string $suffix): array {
	$r = harness_request('POST', '/api/v1/auth/login', array('encode' => 'json',
		'body' => array('email' => $u->get('usr_email'), 'password' => 'TestPassword_' . $suffix)));
	return array($r['status'], $r['json']['data']['reason'] ?? '', (string)($r['json']['error'] ?? ''));
};
foreach (array(array($member, 'AppPk', true), array($holder, 'AppPkVault', false)) as list($u, $suffix, $names_button)) {
	list($status, $reason, $words) = $password_door($u, $suffix);
	check($status === 401 && $reason === 'second_factor_unavailable' && strpos($words, 'set up an authenticator app') !== false
			&& (strpos($words, 'passkey button') !== false) === $names_button,
		$names_button ? 'the password alone is refused, naming the authenticator app and the passkey button'
			: 'a vault holder is told of the authenticator app only', $status . ' ' . $reason . ' ' . $words);
}

// A disabled account: the shared account checks (ApiAuth::accountRefusal()).
$member->set('usr_is_disabled', true);
SystemBase::server_initiated_write(function () use ($member) { $member->save(); });
$before = $keys_of($member);
$r = $app_sign_in($key, $member, $app_origin($trusted_print));
check(empty($r['ok']) && ($r['reason'] ?? '') === 'disabled' && $keys_of($member) === $before,
	'a disabled account is refused with the password door\'s reason', json_encode($r['reason'] ?? null));
$member->set('usr_is_disabled', false);
SystemBase::server_initiated_write(function () use ($member) { $member->save(); });

// ─────────────────────────────────────────────────────────────────────────────
section('The website door is unchanged');

if (session_id() === '') @session_start();
$svc = new PasskeyService();
$options = $svc->getAuthenticationOptions();
$err = null;
try {
	$u = $svc->verifyAuthentication(pkt_assert_response($key, $options, $site_origin, $rp_id, pkt_b64u((string)$member->key)));
} catch (Exception $e) {
	$err = $e->getMessage();
	$u = null;
}
check($u && $u->key == $member->key && ($_SESSION['usr_user_id'] ?? null) == $member->key,
	'website passkey sign-in still opens a website session', (string)$err);
check(($options['userVerification'] ?? '') === 'preferred', 'and still asks preferred user verification');
$_SESSION = array();

harness_finish();
