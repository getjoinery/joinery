<?php
/** @joinery-test
 * name: account_stepup
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Step-up confirmation — the gate a sensitive administration action calls to
 * demand "prove you are still at this keyboard".
 *
 * A session proves identity; a step-up proves presence. The distinction is what
 * makes a stolen session cookie less than a total loss: changing a password, a
 * login email, or a domain's security level all route through
 * require_recent_second_factor first, and a thief holding only the cookie cannot
 * mint the marker those actions demand.
 *
 * The marker is deliberately session-bound and short-lived, so four properties
 * carry the whole design: it must belong to exactly one session, it must confirm
 * for the account that gave it and no other, it must go stale on a clock rather
 * than lasting the session, and the return URL the gate
 * redirects through must never leave the site — that parameter is attacker-
 * supplied on every call.
 *
 * A step-up is also a no-op for an account with no second factor, which is not
 * an oversight: 2FA is optional unless an enrollment gate requires it, and a gate that cannot be
 * satisfied would lock such an account out of its own settings. Enrollment
 * rules, not this gate, decide whether a factor must exist.
 *
 * Sections: factor detection; stamping and TTL; session binding; account
 * binding; the gate's decisions; and the open-redirect guard.
 *
 * Run: php tests/account_security/stepup_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/passkey_ceremonies_class.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('step-up suite', 'no session could be started on the CLI');
	harness_finish();
}

harness_set_setting_mem('email_dry_run', '1');

$session = SessionControl::get_instance();

/** Drop every step-up marker written for $sid. */
function su_cleanup_session($sid) {
	harness_defer(function () use ($sid) {
		try {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex')");
			$q->execute(array($sid));
		} catch (\Throwable $e) {
			echo "  WARNING: could not clean step-up markers for $sid: " . $e->getMessage() . "\n";
		}
	});
}

/** Backdate this session's markers so they read as $age seconds old. */
function su_age_markers($sid, $age) {
	$db = DbConnector::get_instance()->get_db_link();
	$q = $db->prepare("UPDATE pks_passkey_ceremonies
		SET pks_create_time = NOW() AT TIME ZONE 'UTC' - (? || ' seconds')::interval
		WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex') AND pks_kind = 'stepup'");
	$q->execute(array((int)$age, $sid));
}

/** Write $user's step-up marker directly against an arbitrary session id. */
function su_stamp_for_session($sid, User $user) {
	$marker = new PasskeyCeremony(NULL);
	$marker->set('pks_session_id', PasskeyCeremony::sessionKey($sid));
	$marker->set('pks_kind', 'stepup');
	$marker->set('pks_purpose', (string)(int)$user->key);
	$marker->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + 3600));
	$marker->save();
	return $marker;
}

$sid = session_id();
su_cleanup_session($sid);

$plain = make_user('StepupPlain');
$totp_user = make_user('StepupTotp');
$totp_user->enable_totp('JBSWY3DPEHPK3PXP');
$totp_user->save();
$totp_user->load();

// ---------------------------------------------------------------------------
section('Factor detection');

check(!$session->user_has_second_factor($plain),
	'an account with no factor holds no second factor');
check($session->user_has_second_factor($totp_user),
	'an account with TOTP holds a second factor');
check(!$session->user_has_second_factor(null),
	'a null user holds no second factor (an anonymous visitor cannot step up)');

$unsaved = new User(NULL);
check(!$session->user_has_second_factor($unsaved),
	'an unsaved user object holds no second factor');

// ---------------------------------------------------------------------------
section('Stamping and TTL');

$sign_in = function (User $user) { $_SESSION['usr_user_id'] = $user->key; $_SESSION['loggedin'] = true; };
$sign_in($totp_user);

$db = DbConnector::get_instance()->get_db_link();
$q = $db->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex')");
$q->execute(array($sid));

check(!$session->has_recent_second_factor(300),
	'a session with no marker has no recent confirmation');

$session->stamp_second_factor();
check($session->has_recent_second_factor(300),
	'stamping a confirmation makes it recent');

// The marker goes stale on a clock. Both sides of the boundary, so a test that
// only ever backdates far past the TTL cannot hide an always-false comparison.
su_age_markers($sid, 100);
check($session->has_recent_second_factor(300),
	'a 100-second-old confirmation is still recent under a 300-second TTL');

su_age_markers($sid, 400);
check(!$session->has_recent_second_factor(300),
	'a 400-second-old confirmation is stale under a 300-second TTL');
check($session->has_recent_second_factor(600),
	'the same 400-second-old confirmation is recent under a 600-second TTL');

// A marker of another kind is not a step-up.
$q->execute(array($sid));
$other_kind = new PasskeyCeremony(NULL);
$other_kind->set('pks_session_id', PasskeyCeremony::sessionKey($sid));
$other_kind->set('pks_kind', 'auth');
$other_kind->set('pks_purpose', (string)(int)$totp_user->key);
$other_kind->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + 3600));
$other_kind->save();
check(!$session->has_recent_second_factor(300),
	'a ceremony of another kind does not satisfy the step-up gate');

// ---------------------------------------------------------------------------
section('Session binding');

$q->execute(array($sid));

// The marker belongs to the session that earned it. A step-up confirmed in one
// browser must not silently authorize a sensitive action in another — including
// a session an attacker holds a stolen cookie for.
$foreign_sid = 'stepuptest_foreign_' . bin2hex(random_bytes(8));
su_cleanup_session($foreign_sid);
su_stamp_for_session($foreign_sid, $totp_user);

check(!$session->has_recent_second_factor(300),
	'a confirmation stamped for another session does not satisfy this one');

$session->stamp_second_factor();
check($session->has_recent_second_factor(300),
	'this session is satisfied by its own confirmation');

$markers = new MultiPasskeyCeremony(array('session_id' => $foreign_sid, 'kind' => 'stepup'));
$markers->load();
$foreign_count = 0;
foreach ($markers as $m) { $foreign_count++; }
check($foreign_count === 1,
	'stamping this session did not touch the other session\'s marker',
	'foreign markers: ' . $foreign_count);

// ---------------------------------------------------------------------------
section('Account binding');

// One session can act as two accounts: an API key's request runs as the key's
// owner in the session of whichever browser sent it. Each reader of the marker
// is asked for the account that did not confirm; its own is the control.
$q->execute(array($sid));
$second = make_user('StepupSecond', 10);
$second->enable_totp('JBSWY3DPEHPK3PXP');
$second->load();

$sign_in($totp_user);
$session->stamp_second_factor();
$sign_in($second);
check(!$session->has_recent_second_factor(300), 'one account\'s confirmation does not confirm for another in the same session');
check($session->step_up_outstanding($second, 300), 'which still owes its own');
$fresh = new ReflectionMethod('PackageAcknowledgement', 'freshMarker');
$marker = $fresh->invoke(null, $sid, (int)$totp_user->key, 300);
check($marker !== null && $fresh->invoke(null, $sid, (int)$second->key, 300) === null,
	'an unsigned package is not acknowledged on another account\'s confirmation');
$acknowledged = function (PasskeyCeremony $m) use ($sid, $second) {
	return PackageAcknowledgement::check(array('marker' => (int)$m->key, 'session' => hash('sha256', $sid),
		'user_id' => (int)$second->key, 'ip' => '', 'at' => time()), (int)$second->key);
};
check($acknowledged($marker) === 'the second-factor confirmation named belongs to another account', 'and root refuses one that names it',
	$acknowledged($marker));
check($acknowledged(su_stamp_for_session($sid, $second)) === '', 'the account\'s own confirmation stands');

// Nobody signed in: nobody confirmed, and no marker of "account 0" is written or read.
$q->execute(array($sid));
$_SESSION = array();
$session->stamp_second_factor();
check(count(new MultiPasskeyCeremony(array('session_id' => $sid, 'kind' => 'stepup'))) === 0, 'with nobody signed in, nothing is stamped');
su_stamp_for_session($sid, new User(NULL));
check(!$session->has_recent_second_factor(300), 'and a marker of no account confirms for nobody');

// ---------------------------------------------------------------------------
section('The gate');

$q->execute(array($sid));

// No factor enrolled: the gate stands aside rather than locking the account out
// of settings it could never reach.
$_SESSION['usr_user_id'] = $plain->key;
$_SESSION['loggedin'] = true;
check($session->require_recent_second_factor('/profile/password_edit') === null,
	'the gate is a no-op for an account with no second factor');

// Factor enrolled, no recent confirmation: divert to the ceremony.
$_SESSION['usr_user_id'] = $totp_user->key;
$res = $session->require_recent_second_factor('/profile/password_edit');
check($res !== null && $res->redirect !== null
	&& strpos((string)$res->redirect, '/profile/verify-stepup') === 0,
	'an account with a factor and no recent confirmation is sent to the ceremony',
	'redirect: ' . var_export($res ? $res->redirect : null, true));
check($res !== null && strpos((string)$res->redirect, rawurlencode('/profile/password_edit')) !== false,
	'the ceremony is told where to return',
	'redirect: ' . var_export($res ? $res->redirect : null, true));

// Factor enrolled and recently confirmed: proceed.
$session->stamp_second_factor();
check($session->require_recent_second_factor('/profile/password_edit') === null,
	'a recent confirmation lets the action proceed');

// The confirmation expires: the next sensitive action asks again.
su_age_markers($sid, 400);
$res = $session->require_recent_second_factor('/profile/password_edit');
check($res !== null && strpos((string)$res->redirect, '/profile/verify-stepup') === 0,
	'once the confirmation goes stale the gate asks again',
	'redirect: ' . var_export($res ? $res->redirect : null, true));

// An anonymous session has no user to step up.
$_SESSION = array();
check($session->require_recent_second_factor('/profile/password_edit') === null,
	'the gate is a no-op with no signed-in user');

// ---------------------------------------------------------------------------
section('Open-redirect guard');

// The return URL rides in on the request, so it is attacker-controlled on every
// call. Anything that could leave the site must be replaced, not merely escaped:
// a step-up flow that lands on an attacker's page is a phishing handoff carrying
// the user's freshly-proven presence.
$_SESSION['usr_user_id'] = $totp_user->key;
$_SESSION['loggedin'] = true;
$q->execute(array($sid));

$hostile = array(
	'//evil.example.com/path'          => 'a protocol-relative URL',
	'https://evil.example.com'         => 'an absolute https URL',
	'http://evil.example.com'          => 'an absolute http URL',
	'javascript:alert(1)'              => 'a javascript: URL',
	'evil.example.com'                 => 'a bare host',
	''                                 => 'an empty return',
	'\\\\evil.example.com'             => 'a backslash-prefixed UNC-style path',
);

foreach ($hostile as $url => $description) {
	$res = $session->require_recent_second_factor($url);
	$redirect = $res ? (string)$res->redirect : '';
	$returned = '';
	if (preg_match('/[?&]return=([^&]*)/', $redirect, $m)) {
		$returned = rawurldecode($m[1]);
	}
	check($returned === '/profile',
		"$description is replaced with a safe local return",
		'return was: ' . var_export($returned, true));
}

// A legitimate relative return survives intact.
$safe = array('/profile/password_edit', '/profile/security', '/admin/admin_settings');
foreach ($safe as $url) {
	$res = $session->require_recent_second_factor($url);
	$redirect = $res ? (string)$res->redirect : '';
	$returned = '';
	if (preg_match('/[?&]return=([^&]*)/', $redirect, $m)) {
		$returned = rawurldecode($m[1]);
	}
	check($returned === $url,
		"a same-site return ($url) is preserved",
		'return was: ' . var_export($returned, true));
}

// ---------------------------------------------------------------------------
section('Outstanding vs recent');

// The gate an API action calls. It differs from "was there a recent step-up?"
// in exactly one case, and that case is the whole reason it exists: an account
// with no second factor has nothing to step up WITH, so /profile/verify-stepup returns
// immediately and a gate keyed on the bare question refuses such an account
// forever. Both halves are checked here — a version that always answered
// "nothing outstanding" would pass the first check and fail the second.
$db2 = DbConnector::get_instance()->get_db_link();
$clear = $db2->prepare("DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = encode(sha256(convert_to(?, 'UTF8')), 'hex')");
$clear->execute(array($sid));

check(!$session->step_up_outstanding($plain, 300),
	'an account with no second factor owes no step-up (nothing to step up with)');

check($session->step_up_outstanding($totp_user, 300),
	'an account holding a factor, with no recent confirmation, owes a step-up');

$session->stamp_second_factor();
check(!$session->step_up_outstanding($totp_user, 300),
	'a factor-holding account that just confirmed owes nothing');

su_age_markers($sid, 400);
check($session->step_up_outstanding($totp_user, 300),
	'the debt returns once the confirmation goes stale');

// The no-factor account is unaffected by marker state either way — there is
// nothing for a marker to prove.
check(!$session->step_up_outstanding($plain, 300),
	'a stale marker still leaves a factorless account owing nothing');

$clear->execute(array($sid));

// ---------------------------------------------------------------------------
section('An API key, and acting as somebody else, are confirmed');

require_once(__DIR__ . '/../lib/logic.php');
foreach (array('admin_api_key_edit', 'admin_api_key', 'admin_user_login_as') as $logic) {
	require_once(PathHelper::getIncludePath('adm/logic/' . $logic . '_logic.php'));
}
$no_factor = make_user('StepupAdminPlain', 10);
$with_factor = make_user('StepupAdminTotp', 10);
$with_factor->enable_totp('JBSWY3DPEHPK3PXP');
$with_factor->save();
$somebody = make_user('StepupSomebody');
$as = function (User $user) use ($clear, $sid) {
	$_SESSION = array('usr_user_id' => (int)$user->key, 'loggedin' => true, 'permission' => 10);
	$clear->execute(array($sid));
};
/** The logic's answer to a request: 'confirm' when it sends to the step-up page, else what it did. */
$ask = function (string $logic, array $input, bool $post) {
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	$result = $logic($input);
	return strpos((string)$result->redirect, '/profile/verify-stepup?return=') === 0
		? 'confirm ' . rawurldecode(substr((string)$result->redirect, strlen('/profile/verify-stepup?return='))) : (string)($result->redirect ?: $result->error ?: 'shown');
};
$keys_of = function (User $user) { return (new MultiApiKey(array('user_id' => $user->key)))->count_all(); };
$new_key = array('apk_name' => 'stepup ' . bin2hex(random_bytes(3)), 'reach' => 'all', 'apk_permission' => 1, 'apk_is_active' => 1);

$as($no_factor);
check($ask('admin_api_key_edit_logic', array(), false) === 'shown', 'an administrator with no factor opens the key form as before');
$made = $ask('admin_api_key_edit_logic', $new_key, true);
$key_id = preg_match('/apk_api_key_id=(\d+)/', $made, $m) ? (int)$m[1] : 0;
if ($key_id) harness_register_row('apk_api_keys', 'apk_api_key_id', $key_id);
check($key_id > 0, 'and makes a key', $made);

$as($with_factor);
check($ask('admin_api_key_edit_logic', array(), false) === 'confirm /admin/admin_api_key_edit', 'one with a factor confirms before the form');
check($ask('admin_api_key_edit_logic', $new_key, true) === 'confirm /admin/admin_api_key_edit' && $keys_of($with_factor) === 0, 'and before a save, which makes no key');
check($ask('admin_api_key_edit_logic', array('apk_api_key_id' => $key_id), false) === 'confirm /admin/admin_api_key_edit?apk_api_key_id=' . $key_id, 'an existing key too, coming back to it');
$secret_of = function () use ($key_id) { return (string)(new ApiKey($key_id, TRUE))->get('apk_secret_key'); };
$secret = $secret_of();
check($ask('admin_api_key_logic', array('apk_api_key_id' => $key_id, 'action' => 'regenerate_secret'), true) === 'confirm /admin/admin_api_key?apk_api_key_id=' . $key_id
	&& $secret_of() === $secret && empty($_SESSION['new_api_secret']), 'a new secret for one waits for it, and none is made');
check($ask('admin_api_key_logic', array('apk_api_key_id' => $key_id), false) === 'shown', 'looking at a key asks for nothing');
check(strpos($ask('admin_api_key_logic', array('apk_api_key_id' => $key_id, 'action' => 'soft_delete'), true), 'confirm') === false
	&& (new ApiKey($key_id, TRUE))->get('apk_delete_time'), 'nor does taking one away');
check(strpos($ask('admin_api_key_logic', array('apk_api_key_id' => $key_id, 'action' => 'undelete'), true), 'confirm ') === 0
	&& (new ApiKey($key_id, TRUE))->get('apk_delete_time'), 'bringing it back does');

$session->stamp_second_factor();
check($ask('admin_api_key_edit_logic', array(), false) === 'shown', 'confirmed, the form opens');
su_age_markers($sid, 600);
check(strpos($ask('admin_api_key_edit_logic', array(), false), 'confirm') === 0, 'ten minutes later it asks again to open one');
$made = $ask('admin_api_key_edit_logic', array('apk_name' => 'x') + $new_key, true);
if (preg_match('/apk_api_key_id=(\d+)/', $made, $m)) harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$m[1]);
check($keys_of($with_factor) === 1, 'but saves what was being typed', $made);
su_age_markers($sid, 1000);
check(strpos($ask('admin_api_key_edit_logic', array('apk_name' => 'y') + $new_key, true), 'confirm') === 0 && $keys_of($with_factor) === 1, 'for a quarter of an hour');

$rows = $db2->prepare("SELECT COUNT(*) FROM rql_request_logs WHERE rql_feature = 'admin' AND rql_action = 'login_as' AND rql_note LIKE ?");
$as_rows = function () use ($rows, $somebody) { $rows->execute(array('%as user #' . (int)$somebody->key)); return (int)$rows->fetchColumn(); };
$as($with_factor);
check($ask('admin_user_login_as_logic', array('usr_user_id' => $somebody->key), true) === 'confirm /admin/admin_user?usr_user_id=' . (int)$somebody->key
	&& (int)$session->get_user_id() === (int)$with_factor->key && $as_rows() === 0, 'Log in as user waits for it: nobody is switched, no row is written');
$session->stamp_second_factor();
$went = $ask('admin_user_login_as_logic', array('usr_user_id' => $somebody->key), true);
check($went === '/' && (int)$_SESSION['usr_user_id'] === (int)$somebody->key && $as_rows() === 1, 'confirmed, it goes through', $went);
check((int)$session->get_user_id() === (int)$somebody->key && (int)$session->get_user_id(TRUE) === (int)$with_factor->key
	&& ProblemReport::reporter($session)['logged_in_as'] === true, 'the session is theirs, and still says which administrator is in it');
$session->set_api_user((int)$somebody->key);
check((int)$session->get_user_id(TRUE) === (int)$with_factor->key, 'an API call the page makes as them says so too');
$session->clear_api_user();
$session->set_api_user((int)$no_factor->key);
check((int)$session->get_user_id(TRUE) === (int)$no_factor->key, 'a call with somebody else\'s key is that person\'s');
$session->clear_api_user();
check((int)$session->get_user_id(TRUE) === (int)$with_factor->key, 'and the browser is given back as it was');

$clear->execute(array($sid));
su_cleanup_session(session_id());
$_SESSION = array();
harness_finish();
