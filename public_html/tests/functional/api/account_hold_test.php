<?php
/** @joinery-test
 * name: api_account_hold
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A person who owes a password change or terms is held on the API as on the
 * website (includes/AccountHold.php).
 *
 * - A session key of a held person is refused 403 AccountHold on records and
 *   actions, naming the debt and the page that settles it.
 * - /api/v1/auth/session still answers, and the settling actions are let
 *   through to their own checks.
 * - A second factor owed (an administrator, a vault holder, an account whose
 *   passkey belongs to an address the site left) holds it too, less what
 *   /profile/security calls.
 * - Settling the debt lifts the hold. A machine key of the same account is
 *   never held.
 *
 * Run: php tests/run.php db --filter=api_account_hold
 *
 * @version 1.1 - a second factor owed: held less what the security page calls; agrees with the website's gates;
 *               the allow list is every action the held pages' scripts call
 * @version 1.0
 */
require_once(__DIR__ . '/api_test_harness.php');
api_test_boot($argv);

$suffix = strtoupper(LibraryFunctions::random_string(6));
$held = make_user($suffix . 'H');
$free = make_user($suffix . 'F');
$kh = ApiKey::CreateSessionKey($held->key, 'Held phone ' . $suffix);
$kf = ApiKey::CreateSessionKey($free->key, 'Free phone ' . $suffix);
harness_register_key_id($kh['api_key']->key);
harness_register_key_id($kf['api_key']->key);
$hh = key_headers($kh['api_key']->get('apk_public_key'), $kh['secret_key']);
$hf = key_headers($kf['api_key']->get('apk_public_key'), $kf['secret_key']);

section('nothing owed: the API answers');
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 200, 'a record read is a 200', 'status ' . $r['status']);

section('a password change owed holds the person\'s own credential');
$held->set('usr_force_password_change', true);
$held->save();
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold'
	&& ($r['json']['data']['owed'] ?? '') === 'password_change' && ($r['json']['data']['settle'] ?? '') === '/change-password-required',
	'a record read is refused 403 AccountHold, naming the debt and its page', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/vault_status', $hh, array());
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold', 'an action too', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/auth/session', $hh);
check($r['status'] === 200 && ($r['json']['data']['hold']['owed'] ?? '') === 'password_change'
	&& ($r['json']['data']['hold']['settle'] ?? '') === '/change-password-required',
	'auth/session still says who they are, and what they owe', 'status ' . $r['status'] . ' ' . json_encode($r['json']['data']['hold'] ?? null));
$r = api_request('POST', '/api/v1/action/change_password_required', $hh, array());
check(($r['json']['errortype'] ?? '') !== 'AccountHold', 'the action that settles it is let through to its own checks',
	'status ' . $r['status'] . ' ' . ($r['json']['errortype'] ?? ''));
$r = api_request('GET', '/api/v1/User/' . $free->key, $hf);
check($r['status'] === 200, 'another person is not held', 'status ' . $r['status']);
$machine = make_machine_key($held->key, 'mkeyH-' . $suffix);
$r = api_request('GET', '/api/v1/User/' . $held->key, key_headers($machine['api_key']->get('apk_public_key'), $machine['secret_key']));
check($r['status'] === 200, 'the account\'s machine key is not a person at a screen: not held', 'status ' . $r['status']);

section('settled, the hold lifts');
$held->set('usr_force_password_change', false);
$held->save();
$r = api_request('GET', '/api/v1/User/' . $held->key, $hh);
check($r['status'] === 200, 'the record read is a 200 again', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/auth/session', $hh);
check($r['status'] === 200 && array_key_exists('hold', $r['json']['data'] ?? array()) && $r['json']['data']['hold'] === null,
	'and auth/session says nothing is owed', json_encode($r['json']['data']['hold'] ?? 'missing'));

section('terms owed are the second debt');
// In this process only: a terms address written to the site's settings would
// hold every member using this box for as long as the test ran.
harness_set_setting_mem('terms_url', 'https://example.com/terms-' . strtolower($suffix));
$held->set('usr_terms_accepted_time', NULL);
$hold = AccountHold::owed($held);
check($hold !== null && $hold['owed'] === 'terms' && $hold['settle'] === '/terms-accept', 'terms not accepted are owed', json_encode($hold));
$held->set('usr_force_password_change', true);
check((AccountHold::owed($held)['owed'] ?? '') === 'password_change', 'the password change comes first, as on the website');
$held->set('usr_force_password_change', false);
$held->set('usr_terms_accepted_time', 'now');
check(AccountHold::owed($held) === null, 'accepted, nothing is owed');
check(AccountHold::admits(array('api', 'v1', 'auth', 'session')) && AccountHold::admits(array('api', 'v1', 'action', 'terms_accept'))
	&& !AccountHold::admits(array('api', 'v1', 'action', 'vault_status')) && !AccountHold::admits(array('api', 'v1', 'Users')),
	'held, only the auth family and the settling actions are answered');

section('a second factor owed holds the API, less what the security page calls');
require_once(__DIR__ . '/../../lib/vault_fixtures.php');
$vh = make_user($suffix . 'V');
$kv = ApiKey::CreateSessionKey($vh->key, 'Vault phone ' . $suffix);
harness_register_key_id($kv['api_key']->key);
$hv = key_headers($kv['api_key']->get('apk_public_key'), $kv['secret_key']);
$r = api_request('GET', '/api/v1/User/' . $vh->key, $hv);
check($r['status'] === 200, 'no vault and no factor: not held', 'status ' . $r['status']);
vault_fixture_client_vault((int)$vh->key, base64_encode(random_bytes(32)), 'drive');
$r = api_request('GET', '/api/v1/User/' . $vh->key, $hv);
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold'
	&& ($r['json']['data']['owed'] ?? '') === 'second_factor' && ($r['json']['data']['settle'] ?? '') === '/profile/security',
	'a vault holder with no second factor is refused, sent to the security page', 'status ' . $r['status'] . ' ' . substr((string)$r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/action/user_search', $hv, array('q' => 'a'));
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold', 'an action the security page does not call is refused', 'status ' . $r['status']);
$r = api_request('POST', '/api/v1/action/vault_status', $hv, array());
check(($r['json']['errortype'] ?? '') !== 'AccountHold', 'an action the security page calls is let through', 'status ' . $r['status'] . ' ' . ($r['json']['errortype'] ?? ''));
$r = api_request('POST', '/api/v1/action/passkey_register_options', $hv, array());
check(($r['json']['errortype'] ?? '') !== 'AccountHold', 'enrolling a passkey is let through', 'status ' . $r['status'] . ' ' . ($r['json']['errortype'] ?? ''));
$r = api_request('GET', '/api/v1/Passkeys?user_id=' . $vh->key, $hv);
check(($r['json']['errortype'] ?? '') !== 'AccountHold', 'and so is the list of their passkeys', 'status ' . $r['status'] . ' ' . ($r['json']['errortype'] ?? ''));
$r = api_request('DELETE', '/api/v1/Passkey/1', $hv);
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold', 'but only as a read', 'status ' . $r['status']);
$r = api_request('GET', '/api/v1/auth/session', $hv);
check($r['status'] === 200 && ($r['json']['data']['hold']['owed'] ?? '') === 'second_factor', 'auth/session says what is owed',
	json_encode($r['json']['data']['hold'] ?? null));
$vh->enable_totp('JBSWY3DPEHPK3PXP');
$r = api_request('GET', '/api/v1/User/' . $vh->key, $hv);
check($r['status'] === 200, 'a factor added, the hold lifts', 'status ' . $r['status']);

section('the second-factor debt is the website\'s three gates');
$session = SessionControl::get_instance();
$saved_session = $_SESSION ?? array();
$agree = function (User $u, int $permission) use ($session) {
	$_SESSION['usr_user_id'] = (int)$u->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = $permission;
	unset($_SESSION['has_encryption_vault'], $_SESSION['has_encryption_vault_uid']);
	$site = $session->must_enable_totp_for_admin() || $session->must_enroll_2fa_for_vault() || $session->must_reenroll_after_domain_move();
	$api = (AccountHold::owed($u, $permission)['owed'] ?? '') === 'second_factor';
	return array($site, $api);
};
harness_set_setting_mem('totp_require_admins', '1');
$admin = make_user($suffix . 'A', 10);
check($agree($admin, 10) === array(true, true), 'an administrator with none, where administrators must have one', json_encode($agree($admin, 10)));
check($agree($free, 0) === array(false, false), 'a member with none and no vault owes nothing', json_encode($agree($free, 0)));
harness_set_setting_mem('totp_require_admins', '0');
check($agree($admin, 10) === array(false, false), 'the same administrator where it is not required', json_encode($agree($admin, 10)));
if (Globalvars::get_instance()->get_setting('passkeys_enabled') && Passkey::current_rp_id() !== '') {
	$moved = make_user($suffix . 'M');
	$mpk = vault_fixture_passkey((int)$moved->key, 'Moved passkey');
	check($agree($moved, 0) === array(false, false), 'a passkey made here is a factor', json_encode($agree($moved, 0)));
	$mpk->set('pkc_rp_id', 'old-domain-' . strtolower($suffix) . '.example');
	$mpk->save();
	check($agree($moved, 0) === array(true, true), 'only a passkey of an address the site left', json_encode($agree($moved, 0)));
}
$vh2 = new User($vh->key, TRUE);
check($agree($vh2, 0) === array(false, false), 'a vault holder with an authenticator app', json_encode($agree($vh2, 0)));
$_SESSION = $saved_session;

$vh3 = make_user($suffix . 'W');
vault_fixture_client_vault((int)$vh3->key, base64_encode(random_bytes(32)), 'drive');
$kw = ApiKey::CreateSessionKey($vh3->key, 'Vault phone 2 ' . $suffix);
harness_register_key_id($kw['api_key']->key);
$hv_held = key_headers($kw['api_key']->get('apk_public_key'), $kw['secret_key']);

section('every action the held pages call is answered');
$root = dirname(__DIR__, 3);
$scripts = array_merge(
	array('assets/js/profile-security.js', 'assets/js/recovery-readiness.js', 'assets/js/passkeys.js',
		'assets/js/vault-keyring.js', 'assets/js/vault-lock.js', 'assets/js/vault-presence.js', 'assets/js/joinery-sealed.js'),
	array_map(function ($f) use ($root) { return substr($f, strlen($root) + 1); }, glob($root . '/assets/js/setup/signin_security.js') ?: array())
);
$called = array();
foreach ($scripts as $script) {
	$source = (string)file_get_contents($root . '/' . $script);
	check($source !== '', $script . ' is read');
	// A name in quotes that is an action on disk, or one written after /api/v1/action/.
	preg_match_all('~[\'"](?:/api/v1/action/)?([a-z][a-z0-9_]+)[\'"]~', $source, $m);
	foreach (array_unique($m[1]) as $name) {
		if (is_file($root . '/logic/' . $name . '_logic.php') && function_exists('token_get_all')
				&& strpos((string)file_get_contents($root . '/logic/' . $name . '_logic.php'), $name . '_logic_descriptor') !== false) {
			$called[$name][] = $script;
		}
	}
}
unset($called['register']);   // passkeys.js names a WebAuthn ceremony 'register', not the sign-up action
check(count($called) >= 30, 'the scripts name their actions', count($called) . ' found');
// Changing a vault's key, and moving rows between custodies, also run each
// vault consumer's own actions: refused from the first step while held.
$refused_whole = array('vault_rotate_options', 'vault_rotate_verify', 'vault_client_rotate_begin', 'vault_client_rotate_commit',
	'vault_client_reseal_rows', 'vault_row_reseal', 'vault_row_custody', 'vault_custody_rows', 'vault_custody_declined',
	// Nothing to do with adding a factor: the site's backup recovery key, and where Private content may be read.
	'backup_recovery_save', 'backup_recovery_prove', 'private_ai_consent');
$missing = array_diff(array_keys($called), AccountHold::ENROLLING_ACTIONS, $refused_whole);
check($missing === array(), 'each is answered, or refused here by name', implode(', ', $missing));
$unused = array_diff(AccountHold::ENROLLING_ACTIONS, array_keys($called));
check($unused === array(), 'and the list admits nothing those scripts do not call', implode(', ', $unused));
check(array_intersect($refused_whole, AccountHold::ENROLLING_ACTIONS) === array() && array_diff($refused_whole, array_keys($called)) === array(),
	'the refused ones are called by those scripts and not admitted');
$r = api_request('POST', '/api/v1/action/vault_rotate_options', $hv_held, array());
check($r['status'] === 403 && ($r['json']['errortype'] ?? '') === 'AccountHold', 'a key change is refused at its first step', 'status ' . $r['status']);

harness_teardown_data();
harness_finish();
