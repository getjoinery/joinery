<?php
/** @joinery-test
 * name: error_reference
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Every error a member sees can be reported, and the report names the error.
 *
 * A recorded error gets an error reference: its err_general_errors row id and
 * a grouping hash. The error page, the JSON error envelopes and the error
 * flash messages carry it, and the "Report this problem" link points at the
 * report page with it. Guests get no link: they cannot send a report.
 *
 * Also pins the API fix that came with it: an exception escaping a logic
 * action is recorded like any uncaught error, and the caller is told a
 * user-safe message, never the raw exception text.
 *
 * Writes err_general_errors rows and a fixture user, and removes them.
 * Run: php tests/unit/error_reference_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (session_id() === '') { @session_start(); }

$session = SessionControl::get_instance();

/** An exception thrown at a fixed line, so two calls hash alike. */
function er_throw_at_fixed_line($message) {
	return new RuntimeException($message);
}

// ------------------------------------------------------------------ the hash

section('The grouping hash');

$a = er_throw_at_fixed_line('Row 17 is missing');
$b = er_throw_at_fixed_line('Row 942 is missing');
$c = er_throw_at_fixed_line('Something else entirely');
check(ErrorReference::hash($a) === ErrorReference::hash($b),
	'Two errors that differ only in their numbers share a hash');
check(ErrorReference::hash($a) !== ErrorReference::hash($c),
	'A different message is a different hash');
check(ErrorReference::relativeFile(__FILE__) === 'tests/unit/error_reference_test.php',
	'The hash uses the file path relative to public_html, so installs in different directories group together',
	ErrorReference::relativeFile(__FILE__));

// --------------------------------------------------------------- recording

section('Recording an error makes it the reference');

ErrorReference::reset();
check(ErrorReference::current() === null, 'No reference before anything is recorded');

$logged = new RuntimeException('error_reference_test fixture error');
$id = ErrorReference::log($logged);
if ($id) {
	harness_register_row('err_general_errors', 'err_general_error_id', $id);
}
check(is_int($id) && $id > 0, 'Recording an error returns the saved row id', var_export($id, true));

$row = new GeneralError($id, TRUE);
check($row->get('err_message') === 'error_reference_test fixture error',
	'The id names the row that was saved');

$current = ErrorReference::current();
check($current !== null && $current['id'] === $id && $current['hash'] === ErrorReference::hash($logged),
	'The recorded error is this request\'s reference, with its hash');

$direct = (new GeneralError(NULL))->logError(new RuntimeException('error_reference_test direct'), array(), array());
if ($direct) {
	harness_register_row('err_general_errors', 'err_general_error_id', $direct);
}
check(is_int($direct) && $direct > 0 && $direct !== $id, 'GeneralError::logError() returns the new row id');

section('What the record holds');

$typed = array('address' => 'a1b2c3d4e5f6', 'session' => 'made-up-session-value', 'field' => 'Jane Q. Doe', 'bound' => 'made-up-hash', 'row' => 'jane.doe@example.org');
$link = DbConnector::get_instance();
$link->last_query_params = array(':usr_password' => $typed['bound']);
$had_uri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/password-reset-2?act_code=' . $typed['address'] . '&page=2';
$held = (new GeneralError(NULL))->logError(new PDOException('SQLSTATE[23502]: DETAIL:  Failing row contains (5, ' . $typed['row'] . ', null).'),
	array('usr_user_id' => 7, 'note' => $typed['session']), array('full_name' => $typed['field'], 'list' => array('code' => $typed['address'])));
if ($had_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $had_uri; }
harness_register_row('err_general_errors', 'err_general_error_id', $held);
$record = new GeneralError($held, TRUE);
$stored = $record->get('err_context') . "\n" . $record->get('err_message');
check(array_filter($typed, function ($v) use ($stored) { return strpos($stored, $v) !== false; }) === array(),
	'nothing typed, kept in the session or bound to a query is in it', $stored);
$missing = array_filter(array('REQUEST_URI: /password-reset-2?act_code=…&page=2', 'usr_user_id', 'note', 'full_name', 'code', ':usr_password', 'Failing row contains', '#0 '),
	function ($v) use ($stored) { return strpos($stored, $v) === false; });
check($missing === array(), '  and each is named, with the page and the trace', json_encode(array_values($missing)));

// A record from before is cut after its trace by the migration.
$migrations = array();
require(PathHelper::getIncludePath('migrations/migrations.php'));
$cut = current(array_filter($migrations, function ($m) { return strpos((string)$m['migration_sql'], 'UPDATE err_general_errors SET err_context = ') === 0; }));
$db = $link->get_db_link();
$db->prepare('UPDATE err_general_errors SET err_context = ? WHERE err_general_error_id = ?')
	->execute(array("#0 /x/a.php(3): f()\n#1 {main}\r\n \r\n REQUEST_URI: /x?act_code=" . $typed['address'] . "\r\n \r\n \$_SESSION: Array ( [note] => " . $typed['session'] . ' ) $_REQUEST: ', $held));
$db->prepare($cut['migration_sql'] . ' AND err_general_error_id = ' . (int)$held)->execute();
$old = (string)(new GeneralError($held, TRUE))->get('err_context');
check(strpos($old, '#1 {main}') !== false && strpos($old, $typed['address']) === false && strpos($old, $typed['session']) === false,
	'a record from before is cut after its trace', $old);
$db->prepare('UPDATE err_general_errors SET err_context = ?, err_message = ? WHERE err_general_error_id = ?')
	->execute(array('<pre>' . htmlentities("#0 /x/a.php(3): Foo->bar()\r\n \r\n REQUEST_URI: /x?act_code=" . $typed['address']) . '</pre>',
		$quoting = "SQLSTATE[23505]: ERROR:  duplicate key\nDETAIL:  Key (lower(usr_email), b)=(" . $typed['row'] . ", (2)) already exists.\nDETAIL:  Failing row contains (5, " . $typed['field'] . ' (x), null).', $held));
foreach (array_filter($migrations, function ($m) { return strpos((string)$m['migration_sql'], 'UPDATE err_general_errors SET err_') === 0; }) as $m) {
	$db->prepare($m['migration_sql'] . ' AND err_general_error_id = ' . (int)$held)->execute();
}
$old = new GeneralError($held, TRUE);
$text = GeneralError::context_text((string)$old->get('err_context'));
check(strpos($text, 'Foo->bar()') !== false && strpos($text, $typed['address']) === false, 'one stored escaped inside <pre> still reads as text', $text);
check($old->get('err_message') === LogRedactor::text($quoting), 'and its message loses the row and the key as the mask cuts them', (string)$old->get('err_message'));

section('A record is kept whatever bytes the address and the message hold');
foreach (array('/x?%ff=1', '/x?' . str_repeat('a', 63) . '%d0%96=1', "/x\xff/y") as $odd) {
	$_SERVER['REQUEST_URI'] = $odd;
	$kept = (new GeneralError(NULL))->logError(new RuntimeException("a byte that is no text: \xff"));
	if ($had_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $had_uri; }
	harness_register_row('err_general_errors', 'err_general_error_id', $kept);
	check($kept > 0, 'at ' . json_encode($odd, JSON_INVALID_UTF8_SUBSTITUTE));
}
$long = new RuntimeException('Failed to parse time string (' . str_repeat('token', 60000) . ' = ) at position 0');
$took = microtime(true);
$kept = (new GeneralError(NULL))->logError($long);
$took = microtime(true) - $took;
harness_register_row('err_general_errors', 'err_general_error_id', $kept);
check($took < 1.0 && ErrorReference::hash($long) === ErrorReference::hashForRow(new GeneralError($kept, TRUE)), 'one of 300,000 characters is kept in under a second, with one hash', round($took, 2) . ' s');
$twice = new RuntimeException('to a@b.coa@b.co');
$kept = (new GeneralError(NULL))->logError($twice);
harness_register_row('err_general_errors', 'err_general_error_id', $kept);
check(ErrorReference::hash($twice) === ErrorReference::hashForRow(new GeneralError($kept, TRUE)), 'the hash of an error is the hash of its record, for a message the mask changes twice too');

// ---------------------------------------------------- guest vs signed-in

section('The report link is for signed-in members only');

$session->clear_api_user();
check(!ErrorReference::reporterSignedIn(), 'The test starts signed out');
$env = ErrorReference::forEnvelope();
check($env !== null && $env['id'] === $id && !isset($env['report_url']),
	'A guest\'s envelope carries the reference but no report URL');
check(ErrorReference::reportLinkHtml($id) === '', 'A guest gets no report link');

$member = make_user('errref');
$session->set_api_user($member->key);
check(ErrorReference::reporterSignedIn(), 'A signed-in member may report');
$env = ErrorReference::forEnvelope();
check(isset($env['report_url']) && strpos($env['report_url'], '/report_problem?ref=' . $id) === 0,
	'A member\'s envelope carries the report URL with the row id', $env['report_url'] ?? '');
check(strpos(ErrorReference::reportLinkHtml($id), 'href="/report_problem?ref=' . $id) !== false,
	'A member gets a report link naming the row');

$no_row = ErrorReference::reportUrl(null, '/profile/thing?x=1', 'Could not save the thing');
parse_str((string)parse_url($no_row, PHP_URL_QUERY), $q);
check(!isset($q['ref']) && $q['from'] === '/profile/thing?x=1' && $q['msg'] === 'Could not save the thing',
	'With no error row, the link carries the page and the message instead');
$long = ErrorReference::reportUrl(null, null, str_repeat('x', 1000));
parse_str((string)parse_url($long, PHP_URL_QUERY), $q);
check(mb_strlen($q['msg']) === ErrorReference::MESSAGE_CAP, 'The carried message is capped');

// --------------------------------------------------------- the error pages

section('Error pages');

$exception = new RuntimeException('page failure');
$ctx_member = new ErrorContext(array('user_id' => (int)$member->key, 'request_uri' => '/some/page'));
$ctx_member->setErrorReference($id, ErrorReference::hash($exception));
$ctx_guest = new ErrorContext(array('user_id' => null, 'request_uri' => '/some/page'));
$ctx_guest->setErrorReference($id, ErrorReference::hash($exception));

foreach (array('WebErrorHandler', 'AdminErrorHandler') as $class) {
	$handler = new $class();
	$member_html = $handler->handle($exception, $ctx_member)->getContent();
	$guest_html = $handler->handle($exception, $ctx_guest)->getContent();
	check(strpos($member_html, 'Report this problem') !== false
			&& strpos($member_html, '/report_problem?ref=' . $id) !== false,
		$class . ': a member sees "Report this problem" linking to the row');
	check(strpos($guest_html, 'Report this problem') === false,
		$class . ': a guest sees no report button');
	check(stripos($member_html, 'has been notified') === false && stripos($guest_html, 'has been notified') === false,
		$class . ': the page does not claim that anyone was notified');
}

// ------------------------------------------------------- the JSON envelopes

section('JSON error envelopes');

ErrorReference::record($id, ErrorReference::hash($exception));
$api = json_decode((new ApiErrorHandler())->handle($exception, $ctx_member)->getContent(), true);
check(isset($api['error_ref']['id']) && $api['error_ref']['id'] === $id,
	'The API envelope carries error_ref');
check(is_string($api['error'] ?? null), 'The API envelope keeps error as a string');
$ajax = json_decode((new AjaxErrorHandler())->handle($exception, $ctx_member)->getContent(), true);
check(isset($ajax['error_ref']['id']) && $ajax['error_ref']['id'] === $id,
	'The AJAX envelope carries error_ref');

ErrorReference::reset();
$api = json_decode((new ApiErrorHandler())->handle($exception, $ctx_member)->getContent(), true);
check(!array_key_exists('error_ref', $api), 'No recorded error, no error_ref');

// ------------------------------------------------------------ flash messages

section('Error flash messages');

$error_msg = new DisplayMessage('Could not save the widget', 'Error', NULL, DisplayMessage::MESSAGE_ERROR);
check(strpos($error_msg->report_link_html(), 'Report a problem') !== false,
	'An error message with no row still gets the link');
check(strpos($error_msg->report_link_html(), 'msg=Could+not+save+the+widget') !== false,
	'Without a row, the link carries the message');
$error_msg->error_ref = $id;
check(strpos($error_msg->report_link_html(), 'ref=' . $id) !== false,
	'An error message with a row links to it');
$notice = new DisplayMessage('Saved', 'Done', NULL, DisplayMessage::MESSAGE_ANNOUNCEMENT);
check($notice->report_link_html() === '', 'A success message gets no link');

// ------------------------------------------------- API action exceptions (B2)

section('An exception escaping a logic action');

$safe = new ReflectionMethod('ApiLogicEndpoint', 'userSafeMessage');
harness_set_setting_mem('show_errors', '0');
check($safe->invoke(null, new RuntimeException('SQLSTATE[42P01]: relation "x" does not exist'), 'Something went wrong while doing that.')
		=== 'Something went wrong while doing that.',
	'A plain exception\'s raw text does not reach the caller');
check($safe->invoke(null, new SystemDisplayableError('That name is taken.'), 'generic') === 'That name is taken.',
	'A Displayable exception keeps its message');
check($safe->invoke(null, new AuthorizationException('internal detail'), 'generic')
		=== 'You do not have permission to perform this action.',
	'A displayable BaseException shows its user message, not its internal one');
harness_set_setting_mem('show_errors', '1');
check($safe->invoke(null, new RuntimeException('raw detail'), 'generic') === 'raw detail',
	'A site that shows errors shows the raw text');

$record = new ReflectionMethod('ApiLogicEndpoint', 'recordException');
ErrorReference::reset();
$record->invoke(null, new SystemDisplayableErrorNoLog('expected refusal'));
check(ErrorReference::current() === null, 'An expected (NoLog) refusal is not recorded');
$record->invoke(null, new RuntimeException('error_reference_test action failure'));
$recorded = ErrorReference::current();
if ($recorded && $recorded['id']) {
	harness_register_row('err_general_errors', 'err_general_error_id', $recorded['id']);
}
check($recorded !== null && $recorded['id'] > 0, 'Any other exception is recorded and becomes the reference');

section('A refused request is not a server fault');

// process_logic() throws a refusal for a LogicResult::error with nothing else to show.
$refusal = null;
try { process_logic(LogicResult::error('This link no longer works.')); } catch (Throwable $e) { $refusal = $e; }
check($refusal instanceof LogicRefusal && $refusal->getMessage() === 'This link no longer works.',
	'process_logic() throws a LogicRefusal carrying the message', $refusal ? get_class($refusal) : 'nothing thrown');
check(ErrorStatus::of(new LogicRefusal('x')) === 422, 'a refusal answers 422, as the API answers the same result');
check(ErrorStatus::isExpected(new LogicRefusal('x')), 'and is expected: no error row, nothing to report');
check(ErrorStatus::of(new SystemDisplayableError('x')) === 400
		&& ErrorStatus::of(new SystemDisplayableErrorNoLog('x')) === 400,
	'an error the user can fix answers 400');
check(ErrorStatus::of(new SystemAuthenticationError('x')) === 403
		&& ErrorStatus::of(new AuthorizationException('x')) === 403,
	'a refused permission answers 403');
check(ErrorStatus::of(new SystemAuthenticationError('x', 401)) === 401,
	'and a page refused for too low a level, thrown with code 401, answers 401');
check(ErrorStatus::isExpected(new SystemAuthenticationError('x')) && ErrorStatus::isExpected(new AuthorizationException('x'))
		&& ErrorStatus::isExpected(new AuthenticationException('x')),
	'and a refusal for who is asking is expected: no error row, nothing to report');
check(ErrorStatus::of(new SystemBaseNoKeyError('x')) === 404 && !ErrorStatus::isExpected(new SystemBaseNoKeyError('x')),
	'a record asked for with no key answers 404, and is still recorded');
check(ErrorStatus::of(new RuntimeException('x')) === 500
		&& ErrorStatus::of(new SystemDisplayablePermanentError('x')) === 500,
	'a fault answers 500');
check(!ErrorStatus::isExpected(new SystemDisplayableError('x')) && !ErrorStatus::isExpected(new RuntimeException('x')),
	'anything not marked NoLog is still recorded');

// ---------------------------------------------------------------- warnings

section('A PHP warning is recorded, once per place an hour, and never becomes the reference');

/** The Warning rows recorded at this file and a line, newest first. */
function er_warning_rows($line) {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		"SELECT err_general_error_id FROM err_general_errors
		  WHERE err_level = ? AND err_file = ? AND err_line = ? ORDER BY err_general_error_id DESC");
	$q->execute(array(GeneralError::LEVEL_WARNING, __FILE__, (string)$line));
	return $q->fetchAll(PDO::FETCH_COLUMN);
}

ErrorReference::reset();
$undefined = array();
$warn_line = __LINE__ + 1;
$unused = $undefined['no_such_key'];
$rows = er_warning_rows($warn_line);
foreach ($rows as $id) { harness_register_row('err_general_errors', 'err_general_error_id', (int)$id); }
check(count($rows) === 1, 'an undefined array key is saved as a Warning row', count($rows) . ' rows');
check(ErrorReference::current() === null, 'and it is not the request\'s error reference: the page went on');

$again = ErrorReference::logWarning(new ErrorException('again', 0, E_WARNING, __FILE__, $warn_line));
check($again === null && count(er_warning_rows($warn_line)) === 1, 'the same place again in this process is not saved twice');

$quiet_line = __LINE__ + 1;
$unused = @$undefined['silenced'];
check(count(er_warning_rows($quiet_line)) === 0, 'a warning silenced with @ is not saved');

$hour_line = 900001; // a line no code warns at: stands in for a place that warned in another request
$first = ErrorReference::logWarning(new ErrorException('first', 0, E_WARNING, __FILE__, $hour_line));
if ($first) { harness_register_row('err_general_errors', 'err_general_error_id', $first); }
$reflect = new ReflectionProperty('ErrorReference', 'warned');
$reflect->setValue(null, array()); // a new process: the per-process memory is empty
$second = ErrorReference::logWarning(new ErrorException('second', 0, E_WARNING, __FILE__, $hour_line));
if ($second) { harness_register_row('err_general_errors', 'err_general_error_id', $second); }
check($first && $second === null, 'a place that warned within the hour in another process is not saved again');

$dep_line = __LINE__ + 1;
trigger_error('error_reference_test deprecation', E_USER_DEPRECATED);
$q = DbConnector::get_instance()->get_db_link()->prepare(
	"SELECT err_general_error_id, err_level FROM err_general_errors WHERE err_file = ? AND err_line = ?");
$q->execute(array(__FILE__, (string)$dep_line));
$dep = $q->fetchAll(PDO::FETCH_ASSOC);
foreach ($dep as $r) { harness_register_row('err_general_errors', 'err_general_error_id', (int)$r['err_general_error_id']); }
check(count($dep) === 1 && $dep[0]['err_level'] === GeneralError::LEVEL_DEPRECATED,
	'a deprecation is saved too, as level Deprecated', json_encode($dep));
// PHP's own deprecations are left out of error_reporting by the production
// php.ini; they are recorded all the same, and not when silenced with @.
$saved_reporting = error_reporting(E_ALL & ~E_DEPRECATED);
$php_dep_line = __LINE__ + 1;
$unused = strlen(null);
$quiet_dep_line = __LINE__ + 1;
$unused = @strlen(null);
error_reporting($saved_reporting);
$q->execute(array(__FILE__, (string)$php_dep_line));
$php_dep = $q->fetchAll(PDO::FETCH_ASSOC);
foreach ($php_dep as $r) { harness_register_row('err_general_errors', 'err_general_error_id', (int)$r['err_general_error_id']); }
check(count($php_dep) === 1 && $php_dep[0]['err_level'] === GeneralError::LEVEL_DEPRECATED,
	'a PHP deprecation is saved even though error_reporting leaves E_DEPRECATED out', json_encode($php_dep));
$q->execute(array(__FILE__, (string)$quiet_dep_line));
check(count($q->fetchAll()) === 0, 'and not when silenced with @');
// The same two raised in a library's file: PHP's is the library's to fix, the library's own is about our call.
$lib = harness_scratch_dir() . '/vendor/some/lib.php';
mkdir(dirname($lib), 0700, true);
file_put_contents($lib, "<?php\nstrlen(null);\ntrigger_error('error_reference_test library notice', E_USER_DEPRECATED);\n");
require $lib;
$q->execute(array($lib, '2'));
$lib_php = count($q->fetchAll());
$q->execute(array($lib, '3'));
$lib_own = $q->fetchAll(PDO::FETCH_ASSOC);
foreach ($lib_own as $r) { harness_register_row('err_general_errors', 'err_general_error_id', (int)$r['err_general_error_id']); }
check($lib_php === 0 && count($lib_own) === 1, 'a library\'s own deprecated call is not saved, and what it tells its caller is',
	$lib_php . '/' . count($lib_own));
check(GeneralError::levelOf(new ErrorException('x', 0, E_DEPRECATED)) === GeneralError::LEVEL_DEPRECATED
		&& GeneralError::levelOf(new ErrorException('x', 0, E_WARNING)) === GeneralError::LEVEL_WARNING
		&& GeneralError::levelOf(new RuntimeException('x')) === null,
	'each kind maps to its level, and an exception to none');
$src = (string)file_get_contents(PathHelper::getIncludePath('includes/ErrorHandler.php'));
check(strpos($src, '$level !== GeneralError::LEVEL_DEPRECATED && class_exists(\'ProblemReport\')') !== false,
	'and a deprecation is kept out of automatic problem reports');

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$in_tx = ErrorReference::logWarning(new ErrorException('in a transaction', 0, E_WARNING, __FILE__, 900002));
$db->rollBack();
check($in_tx === null, 'a warning inside an open transaction is not saved');

$session->clear_api_user();
ErrorReference::reset();

harness_finish();
