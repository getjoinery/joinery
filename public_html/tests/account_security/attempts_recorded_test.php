<?php
/** @joinery-test
 * name: attempts_recorded
 * tier: db
 * env: dev-test
 * needs: []
 * covers: [public_html/includes/RequestLogger.php, public_html/includes/SecondFactorCode.php, public_html/includes/ApiAuthEndpoint.php, public_html/logic/login_logic.php, public_html/logic/password_reset_totp_logic.php, public_html/logic/change_password_required_logic.php, public_html/data/users_class.php]
 */
/**
 * An attempt at a secret is written down, or it is not allowed.
 *
 *  - A request log row that cannot be written with its note is written without
 *    it, log() says whether it was, and a refused row leaves the caller's own
 *    transaction whole.
 *  - While no row can be written no password and no code is checked: sign-in
 *    says so, the other doors refuse as they do when a limit is full, and all
 *    is as before once rows can be written.
 *  - Text that is not proper text names no account at a sign-in door.
 *
 * Nothing here touches the real log's table definition: a temporary table of
 * the same name, seen by this connection only, stands in for one that refuses.
 *
 * Run: php tests/run.php db --filter=attempts_recorded
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

// Held output keeps the headers unsent, so the session id changes here as on the web.
ob_start();
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
require_once(PathHelper::getComposerAutoloadPath());

if (session_id() === '') @session_start();
if (session_id() === '') {
	harness_skip('attempts recorded', 'no session could be started on the CLI');
	harness_finish();
}
harness_set_setting_mem('email_dry_run', '1');
harness_set_setting_mem('activation_required_login', '0');

$db = DbConnector::get_instance()->get_db_link();
$TOTP = 'JBSWY3DPEHPK3PXP';
// A network of this run's own (TEST-NET-2), so the limits count its requests alone.
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 254);
$FEATURE = 'zz_attempts_' . bin2hex(random_bytes(4));
harness_defer(function () use ($db, $FEATURE) {
	$db->exec('DROP TABLE IF EXISTS pg_temp.rql_request_logs');
	$db->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ? OR rql_feature = ?')->execute(array($_SERVER['REMOTE_ADDR'], $FEATURE));
});
/** From here on this connection's log refuses the rows that break $check. */
$log_refuses = function (string $check) use ($db) {
	$db->exec('CREATE TEMP TABLE rql_request_logs (LIKE public.rql_request_logs INCLUDING DEFAULTS, CHECK (' . $check . '))');
};
$log_works = function () use ($db) { $db->exec('DROP TABLE IF EXISTS pg_temp.rql_request_logs'); };
$rows = function (string $feature) use ($db): array {
	$q = $db->prepare('SELECT rql_note, rql_key FROM rql_request_logs WHERE rql_feature = ? AND rql_ip_address = ? ORDER BY rql_request_log_id');
	$q->execute(array($feature, $_SERVER['REMOTE_ADDR']));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};
$sign_in = function (string $typed, string $password): LogicResult {
	$_SESSION = array();
	SessionGuard::rotate();
	new FormWriterV2HTML5('login_form');
	return harness_call_logic('logic/login_logic.php', 'login_logic', array('email' => $typed, 'password' => $password,
		'_csrf_token' => $_SESSION['csrf_tokens']['login_form']['token'] ?? ''), 'POST');
};
$signed_in = function (): bool { return !empty($_SESSION['loggedin']); };

// ---------------------------------------------------------------------------
section('A row is written without its note rather than not at all');

check(RequestLogger::log($FEATURE, 'plain', false, array('note' => 'a note')) === true, 'log() says a row was written');
$log_refuses('rql_note IS NULL');
$said = RequestLogger::log($FEATURE, 'noted', false, array('note' => 'a note', 'key' => 'zz-key'));
$kept = $rows($FEATURE);
check($said === true && count($kept) === 1 && $kept[0]['rql_note'] === null && $kept[0]['rql_key'] === 'zz-key',
	'one whose note is refused is kept without it, with what a limit counts by', json_encode($kept));
check(RequestLogger::attempt_limit_state($FEATURE, 1, 600, false)['allowed'] === false, 'so the limit counts it');
$log_works();
$log_refuses('false');
check(RequestLogger::log($FEATURE, 'lost', false, array('note' => 'a note')) === false, 'log() says when nothing could be written');
check(RequestLogger::log($FEATURE, 'lost', false) === false, 'with no note either');
$db->beginTransaction();
RequestLogger::log($FEATURE, 'lost', false, array('note' => 'a note'));
$state = RequestLogger::attempt_limit_state($FEATURE, 10, 600);
$alive = $db->query('SELECT 1')->fetchColumn();
$db->rollBack();
check((int)$alive === 1, 'a refused row leaves the caller\'s own transaction usable');

// ---------------------------------------------------------------------------
section('A limit allows nothing while no row can be written');

check($state['allowed'] === false && !empty($state['unrecorded']) && $state['retry_after'] > 0, 'inside a transaction', json_encode($state));
$state = RequestLogger::attempt_limit_state($FEATURE, 10, 600, false);
check($state['allowed'] === false && !empty($state['unrecorded']), 'an attempt limit, by network', json_encode($state));
check($state['count'] === 10, 'which reads as full to a caller that goes by the count', json_encode($state));
$state = RequestLogger::account_limit_state($FEATURE, 10, 600, 'zz-key');
check($state['allowed'] === false && !empty($state['unrecorded']), 'the guesses at one account\'s secret', json_encode($state));
check(RequestLogger::check_rate_limit($FEATURE, 10, 600) === true
	&& RequestLogger::rate_limit_state($FEATURE, 10, 600, false, null, 'zz-key')['allowed'] === true, 'a plain count still lets work through');
$log_works();
$before = count($rows($FEATURE)) + count($rows('probe'));
$state = RequestLogger::attempt_limit_state($FEATURE, 10, 600, false);
check($state['allowed'] === true && empty($state['unrecorded']) && count($rows($FEATURE)) + count($rows('probe')) === $before,
	'and asks without leaving a row behind', json_encode($state));
$db->beginTransaction();
$state = RequestLogger::attempt_limit_state($FEATURE, 10, 600, false);
$still = $db->inTransaction();
$db->rollBack();
check($state['allowed'] === true && $still, 'nor ending a transaction it was asked in');

// The connection refuses a page view's writes, except the server's own.
$sapi = GuardedPdo::$sapi;
$method = $_SERVER['REQUEST_METHOD'] ?? null;
GuardedPdo::$sapi = 'apache2handler';
$_SERVER['REQUEST_METHOD'] = 'GET';
try {
	$state = RequestLogger::attempt_limit_state($FEATURE, 10, 600, false);
	$written = RequestLogger::log($FEATURE, 'opened by a link', true);
} finally {
	GuardedPdo::$sapi = $sapi;
	if ($method === null) { unset($_SERVER['REQUEST_METHOD']); } else { $_SERVER['REQUEST_METHOD'] = $method; }
}
check($state['allowed'] === true && $written, 'a page opened by a link is asked and answered as any other', json_encode($state));

// A transaction that failed after an earlier question stays failed.
$db->beginTransaction();
$db->prepare("INSERT INTO rql_request_logs (rql_feature, rql_ip_address, rql_was_success) VALUES (?, ?, true)")->execute(array($FEATURE, $_SERVER['REMOTE_ADDR']));
RequestLogger::attempt_limit_state($FEATURE, 10, 600, false);
try { $db->query('SELECT 1 / 0'); } catch (PDOException $e) { /* the caller's work failed */ }
$state = array('allowed' => null);
try { $state = RequestLogger::attempt_limit_state($FEATURE, 10, 600, false); } catch (PDOException $e) { /* the count itself */ }
$revived = true;
try { $db->query('SELECT 1'); } catch (PDOException $e) { $revived = false; }
$db->rollBack();
check($state['allowed'] !== true && !$revived, 'a transaction that has failed is left failed, and no attempt is allowed in it', json_encode($state));

// ---------------------------------------------------------------------------
section('Sign-in');

$person = make_user('AttemptsWritten');
$email = (string)$person->get('usr_email');
$right = 'TestPassword_AttemptsWritten';
$log_refuses('false');
$r = $sign_in($email, $right);
check($r->redirect === '/login?msgtext=not_recorded' && !$signed_in(), 'the right password opens nothing while attempts cannot be written', (string)$r->redirect);
$r = $sign_in($email, 'wrong');
check($r->redirect === '/login?msgtext=not_recorded', 'a wrong one gets the same answer', (string)$r->redirect);
$person->load();
check($person->confirm_password($right) === 'limited', 'nor is the password asked again of someone signed in checked');
$log_works();
$_SESSION = array();
harness_call_logic('logic/login_logic.php', 'login_logic', array('msgtext' => 'not_recorded'), 'GET');
check(strpos(json_encode($_SESSION), 'cannot record sign-ins') !== false, 'the sign-in page says why');
$r = $sign_in($email, 'wrong');
check(strpos((string)$r->redirect, 'retry=1') !== false && count($rows('login')) === 1, 'written again: a wrong password is counted', (string)$r->redirect);
$r = $sign_in($email, $right);
check($signed_in(), 'and the right one signs in', (string)$r->redirect);

// ---------------------------------------------------------------------------
section('The app\'s sign-in');

/** What the API answers, in place of the reply that ends the request. */
class AttemptsAnswer extends Exception { public $status = 200; }
function api_error($message, $error_type = 'TransactionError', $status_code = 400, $data = array()): never {
	$answer = new AttemptsAnswer((string)$message);
	$answer->status = $status_code;
	throw $answer;
}
$door = new ReflectionMethod('ApiAuthEndpoint', 'handle_login');
$ask = function (string $typed, string $password) use ($door): array {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = $_REQUEST = array('email' => $typed, 'password' => $password);
	try {
		$door->invoke(null);
	} catch (AttemptsAnswer $answer) {
		return array($answer->status, $answer->getMessage());
	} finally {
		$_POST = $_REQUEST = array();
		unset($_SERVER['REQUEST_METHOD']);
	}
	return array(0, 'no answer');
};
$log_refuses('false');
$answers = array($ask($email, $right), $ask($email, 'wrong'), $ask('nobody-here@example.com', 'wrong'));
$log_works();
check($answers === array_fill(0, 3, array(503, RequestLogger::NOT_RECORDED)),
	'says so too, alike for a right password, a wrong one and an account nobody has', json_encode($answers));
$answer = $ask($email, 'wrong');
check($answer[0] === 401, 'and checks the password again once rows can be written', json_encode($answer));

// ---------------------------------------------------------------------------
section('A code from an authenticator app');

$coded = make_user('AttemptsCoded');
$coded->enable_totp($TOTP);
$coded->load();
$code = \OTPHP\TOTP::createFromSecret($TOTP)->at(time());
$reset = function (string $typed) use ($code): LogicResult {
	$_SESSION = array();
	SessionGuard::rotate();
	return harness_call_logic('logic/password_reset_totp_logic.php', 'password_reset_totp_logic', array('email' => $typed, 'totp_code' => $code), 'POST');
};
$log_refuses('false');
$r = $reset((string)$coded->get('usr_email'));
check($r->redirect === null && stripos((string)$r->error, 'too many') !== false, 'the right code resets nothing while attempts cannot be written', (string)($r->error ?? $r->redirect));
$log_works();
$coded->load();
check(!$coded->totp_code_already_used($code), 'and is not used up');

// ---------------------------------------------------------------------------
section('What is no proper text names nobody');

foreach (array("\0", "\0x", "\0\xff\xfe", "\xff", "\xc3") as $tail) {
	$what = bin2hex($tail);
	check(User::GetByLogin($email . $tail) === null, 'an address followed by ' . $what);
	$r = $sign_in($email . $tail, $right);
	check(!$signed_in() && strpos((string)$r->redirect, 'retry=1') !== false, 'signs nobody in', (string)$r->redirect);
}
check(count($rows('login')) === 8, 'and each was written down', count($rows('login')) . ' rows');
$r = $reset($coded->get('usr_email') . "\0\xff");
check($r->redirect === null && !(new User((int)$coded->key, TRUE))->totp_code_already_used($code), 'nor resets a password with a right code', (string)$r->redirect);
check((int)(User::GetByLogin('  ' . strtoupper($email) . " \n")->key ?? 0) === (int)$person->key, 'spaces and capitals still name the account');

harness_finish();
