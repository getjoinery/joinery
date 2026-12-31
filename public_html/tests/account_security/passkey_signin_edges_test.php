<?php
/** @joinery-test
 * name: passkey_signin_edges
 * tier: db
 * env: dev-test
 * needs: []
 * covers: [public_html/includes/PasskeyService.php, public_html/includes/Login2fa.php, public_html/includes/SessionControl.php, public_html/data/passkey_ceremonies_class.php, public_html/data/passkey_credentials_class.php, public_html/logic/login_logic.php, public_html/logic/verify_totp_logic.php, public_html/logic/passkey_login_options_logic.php, public_html/logic/passkey_login_verify_logic.php, public_html/logic/login_2fa_passkey_options_logic.php, public_html/logic/login_2fa_passkey_verify_logic.php, public_html/logic/passkey_client_report_logic.php, public_html/includes/setup_steps/signin_security.php]
 */
/**
 * The edges of signing in with a passkey: a sign-in waiting on its second
 * factor ends when the password changes or the address is no longer allowed;
 * a touch alone on an account with an authenticator app still owes the code;
 * passkey failures and code failures are counted apart; the last way into an
 * account cannot be removed; an account holds a limited number of passkeys;
 * asking for names is limited; a signed-out visitor's passkey failure is
 * recorded; and the ceremony table never holds a session id.
 *
 * Run: php tests/run.php db --filter=passkey_signin_edges
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

// Held output keeps the headers unsent, so the session id changes here as on the web.
ob_start();
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());
require_once(__DIR__ . '/../lib/soft_authenticator.php');

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('passkey sign-in edges', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('passkeys_enabled', '1');
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('activation_required_login', '0');

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$origin = rtrim(LibraryFunctions::get_absolute_url(), '/');
$host = (string)parse_url($origin, PHP_URL_HOST);
// A network of this run's own (TEST-NET-3), so the limits count its requests alone.
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(1, 254);
$TOTP = 'JBSWY3DPEHPK3PXP';

$sessions = array();
$seen = function () use (&$sessions) { $sessions[session_id()] = true; };
harness_defer(function () use (&$sessions, $db) {
	$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ?');
	foreach (array_keys($sessions) as $sid) $q->execute(array(PasskeyCeremony::sessionKey((string)$sid)));
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($_SERVER['REMOTE_ADDR']));
});
$call = function (string $action, array $input = array()) use ($seen): LogicResult {
	$seen();
	$r = harness_call_logic('logic/' . $action . '_logic.php', $action . '_logic', $input, 'POST');
	$seen();
	return $r;
};
$new_browser = function () use ($seen) { $seen(); $_SESSION = array(); SessionGuard::rotate(); $seen(); };
$sign_in_as = function (User $u) use ($session, $new_browser, $seen) { $new_browser(); $session->store_session_variables($u); $seen(); };
/** Add a passkey: a security key; $verified = false makes it one that can only be touched. */
$register = function (User $u, SoftKey $k, bool $verified = true) use ($origin, $host, $sign_in_as): Passkey {
	$sign_in_as($u);
	$svc = new PasskeyService();
	$json = json_decode(pkt_register_response($k, $svc->getRegistrationOptions($u), $origin, $host,
		array('flags' => $verified ? FLAG_UP | FLAG_UV | FLAG_AT : FLAG_UP | FLAG_AT)), true);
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
$no_password = function (User $u) use ($db) {
	$db->prepare('UPDATE usr_users SET usr_password = NULL WHERE usr_user_id = ?')->execute(array((int)$u->key));
	$u->load();
};
$with_password = function (User $u, string $name) use ($new_browser): LogicResult {
	$new_browser();
	new FormWriterV2HTML5('login_form');
	return harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $u->get('usr_email'),
		'password' => 'TestPassword_' . $name, '_csrf_token' => $_SESSION['csrf_tokens']['login_form']['token'] ?? ''), 'POST');
};
$code = function () use ($TOTP): string { return \OTPHP\TOTP::createFromSecret($TOTP)->at(time()); };

// ---------------------------------------------------------------------------
section('A sign-in waiting on its second factor ends with the password it was started with');

$w = make_user('EdgeWaits');
$w->enable_totp($TOTP);
$w->load();
$wk = new SoftKey();
$register($w, $wk);
$r = $with_password($w, 'EdgeWaits');
check($r->redirect === '/verify-totp' && (int)(Login2fa::pendingUser()->key ?? 0) === (int)$w->key, 'the password is taken and the factor is asked', (string)$r->redirect);
$o = $call('login_2fa_passkey_options');
$fresh = new User((int)$w->key, TRUE);
$fresh->set('usr_password', User::GeneratePassword('Changed_Elsewhere_1'));
$fresh->save();
$r = $call('login_2fa_passkey_verify', array('credential' => $answer($wk, (array)($o->data['options'] ?? array()), $w)));
check((string)$r->error !== '' && empty($_SESSION['loggedin']), 'the password was changed meanwhile: the passkey finishes nothing', (string)$r->error);
$r = $call('verify_totp', array('totp_code' => $code()));
check(strpos((string)$r->redirect, '/login') === 0 && empty($_SESSION['loggedin']) && empty($_SESSION['totp_pending_user_id']),
	'nor does the code: the sign-in starts over', (string)$r->redirect);

section('It ends too when the account may not sign in from here any more');
$ip = make_user('EdgeAddress');
$ip->enable_totp($TOTP);
$ip->load();
$r = $with_password($ip, 'EdgeAddress');
check($r->redirect === '/verify-totp', 'the password is taken', (string)$r->redirect);
$db->prepare('UPDATE usr_users SET usr_allowed_ips = ? WHERE usr_user_id = ?')->execute(array(json_encode(array('198.51.100.7')), (int)$ip->key));
$r = $call('verify_totp', array('totp_code' => $code()));
check(empty($_SESSION['loggedin']) && strpos((string)$r->redirect, '/login') === 0, 'a right code from an address no longer allowed opens nothing', (string)$r->redirect);

// ---------------------------------------------------------------------------
section('A touch alone still owes the authenticator code');

$t = make_user('EdgeTouch');
$tk = new SoftKey();
$tp = $register($t, $tk, false);
check($tp->touch_only(), 'the key can only be touched');
$t->enable_totp($TOTP);
$no_password($t);
$sign_in = function (SoftKey $k, User $u, bool $verified) use ($call, $answer, $new_browser): LogicResult {
	$new_browser();
	$o = $call('passkey_login_options');
	return $call('passkey_login_verify', array('credential' => $answer($k, $o->data['options'], $u, $verified)));
};
$r = $sign_in($tk, $t, false);
check($r->error === null && ($r->data['redirect'] ?? '') === '/verify-totp' && empty($_SESSION['loggedin']),
	'the touch opens no session: the code is asked for', (string)$r->error . json_encode($r->data));
$r = $call('login_2fa_passkey_options');
check((string)$r->error !== '', 'and the same key is not taken as the second step', json_encode($r->data));
$r = $call('verify_totp', array());
check(!empty($r->data['has_totp']) && empty($r->data['has_passkey']), 'the page offers the code alone', json_encode($r->data));
$r = $call('verify_totp', array('totp_code' => $code()));
check(!empty($_SESSION['loggedin']) && (int)$session->get_user_id() === (int)$t->key, 'with the code the person is in', (string)$r->error);
$t2 = make_user('EdgeTouchOnly');
$tk2 = new SoftKey();
$register($t2, $tk2, false);
$no_password($t2);
$r = $sign_in($tk2, $t2, false);
check($r->error === null && !empty($_SESSION['loggedin']), 'with no authenticator app the touch is all there is, and signs in', (string)$r->error);

// ---------------------------------------------------------------------------
section('Passkey failures do not shut the authenticator code out');

$f = make_user('EdgeFails');
$f->enable_totp($TOTP);
$f->load();
$register($f, new SoftKey());
$with_password($f, 'EdgeFails');
$refused = array();
for ($i = 0; $i < 11; $i++) {
	$r = $call('login_2fa_passkey_verify', array('credential' => array('id' => 'x', 'rawId' => 'x', 'type' => 'public-key', 'response' => array())));
	$refused[] = (string)$r->error;
}
check(strpos($refused[9], 'Too many attempts') === false && strpos($refused[10], 'Too many attempts') === 0, 'ten failed passkeys are the limit', json_encode(array_slice($refused, 8)));
$r = $call('verify_totp', array('totp_code' => $code()));
check(!empty($_SESSION['loggedin']), 'and the code still signs in', (string)$r->error . json_encode($r->data));

// ---------------------------------------------------------------------------
section('The last way into an account stays');

$l = make_user('EdgeLast');
$lk1 = $register($l, new SoftKey());
$lk2 = $register($l, new SoftKey());
$no_password($l);
$db->prepare('UPDATE usr_users SET usr_password_recovery_disabled = true WHERE usr_user_id = ?')->execute(array((int)$l->key));
$l->load();
$svc = new PasskeyService();
$svc->revoke((int)$lk1->key, $l);
check((new Passkey((int)$lk1->key, TRUE))->get('pkc_delete_time') !== null, 'one of two goes');
$why = null;
try { $svc->revoke((int)$lk2->key, $l); } catch (PasskeyRevocationVetoException $e) { $why = $e->getMessage(); }
check($why !== null && strpos($why, 'only way into your account') !== false && (new Passkey((int)$lk2->key, TRUE))->get('pkc_delete_time') === null,
	'the last one stays, and why is said', (string)$why);
$db->prepare('UPDATE usr_users SET usr_password_recovery_disabled = false WHERE usr_user_id = ?')->execute(array((int)$l->key));
$l->load();
$svc->revoke((int)$lk2->key, $l);
check((new Passkey((int)$lk2->key, TRUE))->get('pkc_delete_time') !== null, 'where the email address can set a password, it goes');

// ---------------------------------------------------------------------------
$l2 = make_user('EdgeLastElsewhere');
$lk3 = $register($l2, new SoftKey());
$no_password($l2);
$db->prepare('UPDATE usr_users SET usr_password_recovery_disabled = true WHERE usr_user_id = ?')->execute(array((int)$l2->key));
$db->prepare("UPDATE pkc_passkey_credentials SET pkc_rp_id = 'old-address.example' WHERE pkc_passkey_credential_id = ?")->execute(array((int)$lk3->key));
$l2->load();
$svc->revoke((int)$lk3->key, $l2);
check((new Passkey((int)$lk3->key, TRUE))->get('pkc_delete_time') !== null, 'one made for another address opens nothing, so it goes');

section('An account holds a limited number of passkeys');

$m = make_user('EdgeMany');
$first = $register($m, new SoftKey());
$ins = $db->prepare("INSERT INTO pkc_passkey_credentials (pkc_usr_user_id, pkc_credential_id, pkc_label, pkc_source_json, pkc_rp_id)
	SELECT pkc_usr_user_id, pkc_credential_id || ?, 'Filler', pkc_source_json, pkc_rp_id FROM pkc_passkey_credentials WHERE pkc_passkey_credential_id = ? RETURNING pkc_passkey_credential_id");
for ($i = 1; $i < PasskeyService::MAX_PASSKEYS; $i++) {
	$ins->execute(array('f' . $i, (int)$first->key));
	harness_register_row('pkc_passkey_credentials', 'pkc_passkey_credential_id', (int)$ins->fetchColumn());
}
$sign_in_as($m);
$why = null;
try { (new PasskeyService())->getRegistrationOptions($m); } catch (PasskeyException $e) { $why = $e->getMessage(); }
check($why !== null && strpos($why, (string)PasskeyService::MAX_PASSKEYS) !== false && strpos($why, 'Remove one') !== false, 'one more is refused, in words', (string)$why);

// ---------------------------------------------------------------------------
section('How a passkey is reached is said to its own person, never for a typed name');

$k = $register(make_user('EdgeReach'), new SoftKey());
$reach = function (array $said, bool $synced = false) use ($k): array {
	$p = new Passkey((int)$k->key, TRUE);
	$p->set('pkc_transports', json_encode($said));
	if ($synced) {
		$src = json_decode((string)$p->get('pkc_source_json'), true);
		$src['backupEligible'] = true;
		$p->set('pkc_source_json', json_encode($src));
	}
	$got = $p->reached_by();
	sort($got);
	return $got;
};
check($reach(array('usb')) === array('ble', 'nfc', 'usb'), 'a security key added by cable may be tapped later', json_encode($reach(array('usb'))));
check($reach(array('internal'), true) === array('hybrid', 'internal'), 'a passkey kept in an account may be on a phone', json_encode($reach(array('internal'), true)));
check($reach(array()) === array() && $reach(array('made-up')) === array(), 'nothing known says nothing, so the browser offers everything');
$owner = new User((int)$k->get('pkc_usr_user_id'), TRUE);
$sign_in_as($owner);
$list = (new PasskeyService())->getStepUpOptions($owner)['allowCredentials'] ?? array();
check(!empty($list[0]['transports']), 'the person\'s own list carries it', json_encode($list));
$new_browser();
$typed = (new PasskeyService())->getAuthenticationOptions((string)$owner->get('usr_email'))['allowCredentials'] ?? array();
$made_up = (new PasskeyService())->getAuthenticationOptions('nobody-' . bin2hex(random_bytes(4)) . '@example.com')['allowCredentials'] ?? array();
check(count($typed) >= 1 && count($made_up) >= 1 && array_keys($typed[0]) === array_keys($made_up[0]),
	'the list for a typed name looks the same whether or not the account exists', json_encode(array($typed, $made_up)));

// ---------------------------------------------------------------------------
section('Asking for one name after another is limited');

$new_browser();
$last = null;
for ($i = 0; $i < 41; $i++) { $last = $call('passkey_login_options', array('email' => 'name' . $i . '@example.com')); if ($i === 39) $at_40 = $last->error; }
check($at_40 === null && strpos((string)$last->error, 'Too many attempts') === 0, 'forty names, then a wait', (string)$at_40 . ' / ' . $last->error);
check(strpos((string)$call('password_reset_passkey_options', array('email' => 'one-more@example.com'))->error, 'Too many attempts') === 0,
	'the password reset page gives no more names');
check($call('passkey_login_options')->error === null && $call('password_reset_passkey_options')->error === null, 'the button that types no name still works');

// ---------------------------------------------------------------------------
section('A passkey failure is recorded before anyone is signed in');

$notes = function () use ($db): array {
	$q = $db->prepare("SELECT rql_action, rql_usr_user_id, rql_note FROM rql_request_logs WHERE rql_feature = 'passkey_client' AND rql_ip_address = ? ORDER BY rql_request_log_id DESC LIMIT 1");
	$q->execute(array($_SERVER['REMOTE_ADDR']));
	return (array)$q->fetch(PDO::FETCH_ASSOC);
};
$new_browser();
$r = $call('passkey_client_report', array('context' => 'authenticate:/password-reset/private-link-word', 'error_name' => 'NotAllowedError', 'error_message' => 'x'));
$n = $notes();
check(!empty($r->data['recorded']) && ($n['rql_action'] ?? '') === 'authenticate:/password-reset' && $n['rql_usr_user_id'] === null,
	'a visitor\'s is kept, without the private part of the page\'s address', json_encode($n));
$with_password($ip2 = make_user('EdgeReports'), 'EdgeReports');
$ip2->enable_totp($TOTP);
$ip2->load();
$with_password($ip2, 'EdgeReports');
$call('passkey_client_report', array('context' => 'authenticate:/verify-totp', 'error_name' => 'NotAllowedError'));
$n = $notes();
check((int)($n['rql_usr_user_id'] ?? 0) === (int)$ip2->key, 'one that already gave its password names the account', json_encode($n));
$new_browser();
for ($i = 0; $i < 20; $i++) { $r = $call('passkey_client_report', array('context' => 'authenticate:/login')); }
check(empty($r->data['recorded']) && $r->error === null, 'past the limit nothing more is written, and nothing fails', json_encode($r->data));
// Whatever a browser sends, its report is kept.
$db->prepare("DELETE FROM rql_request_logs WHERE rql_feature = 'passkey_client' AND rql_ip_address = ?")->execute(array($_SERVER['REMOTE_ADDR']));
$written = function () use ($db): int {
	$q = $db->prepare("SELECT COUNT(*) FROM rql_request_logs WHERE rql_feature = 'passkey_client' AND rql_ip_address = ?");
	$q->execute(array($_SERVER['REMOTE_ADDR']));
	return (int)$q->fetchColumn();
};
$odd = array(
	'a wait longer than the column holds' => array('elapsed_ms' => 99999999999),
	'a negative wait' => array('elapsed_ms' => -99999999999),
	'a Japanese message' => array('error_message' => str_repeat('操作がタイムアウトしました。', 14)),
	'a German message cut at its umlaut' => array('error_message' => str_repeat('a', 139) . 'üü'),
	'a name of two-byte letters' => array('error_name' => str_repeat('é', 60)),
	'bytes that are no text' => array('error_message' => "a\0b\xff\xc3"),
);
$kept = 0;
foreach ($odd as $what => $change) {
	$call('passkey_client_report', $change + array('context' => 'authenticate:/login', 'error_name' => 'NotAllowedError', 'error_message' => 'x'));
	check($written() === ++$kept, $what . ' is kept', json_encode($notes(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

// ---------------------------------------------------------------------------
section('The setup wizard does not call a touch-only key On');

$wizard = function (User $u): string {
	list($out, , $err) = harness_page_in_child('', array('uri' => '/setup', 'user' => (int)$u->key, 'level' => 0, 'settings' => array('passkeys_enabled' => '1'), 'code' =>
		'$viewer = new User(' . (int)$u->key . ', TRUE); $settings = Globalvars::get_instance(); $page_vars = array(); $next_key = null; $page = new PublicPage(); require(PathHelper::getIncludePath("includes/setup_steps/signin_security.php"));'));
	return html_entity_decode($out !== '' ? $out : $err, ENT_QUOTES);
};
$out = $wizard($t2);
check(strpos($out, 'Not enough on its own') !== false && strpos($out, Passkey::TOUCH_ONLY_WORDS) !== false, 'it says what the key cannot do', substr(strip_tags($out), 0, 400));
$out = $wizard($owner);
check(strpos($out, 'Not enough on its own') === false && $out !== '', 'a key with a PIN is On', substr(strip_tags($out), 0, 400));

// ---------------------------------------------------------------------------
section('The ceremony table never holds a session\'s id');

$sign_in_as($owner);
$session->stamp_second_factor();
(new PasskeyService())->getStepUpOptions($owner);
$q = $db->prepare('SELECT COUNT(*) FROM pks_passkey_ceremonies WHERE pks_session_id = ?');
$q->execute(array(session_id()));
$raw = (int)$q->fetchColumn();
$q->execute(array(PasskeyCeremony::sessionKey(session_id())));
check($raw === 0 && (int)$q->fetchColumn() >= 2, 'the rows are found by its fingerprint alone');
check($session->has_recent_second_factor(), 'and the confirmation counts');

// ---------------------------------------------------------------------------
section('What a page is told about confirming its forms');

$cfg = $session->form_stepup();
check($cfg['needed'] === false && $cfg['lasts'] > 290 && $cfg['lasts'] <= 300 && $cfg['passkey'] === true, 'just confirmed: for how long it lasts', json_encode($cfg));
$db->prepare("UPDATE pks_passkey_ceremonies SET pks_create_time = pks_create_time - interval '400 seconds' WHERE pks_session_id = ? AND pks_kind = 'stepup'")
	->execute(array(PasskeyCeremony::sessionKey(session_id())));
$cfg = $session->form_stepup();
check($cfg['needed'] === true && $cfg['lasts'] === 0, 'run out: one is owed', json_encode($cfg));
$sign_in_as($t2);
check($session->form_stepup()['passkey'] === false, 'a key that can only be touched is not offered for it', json_encode($session->form_stepup()));
$plain = make_user('EdgePlain');
$sign_in_as($plain);
check($session->form_stepup() === array('needed' => false, 'lasts' => null, 'passkey' => false), 'no second factor: none is ever owed');

harness_finish();
