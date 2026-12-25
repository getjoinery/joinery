<?php
/** @joinery-test
 * name: error_caller_message
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What the caller of a record, a management call or a passkey sign-in is told
 * about an error (ErrorStatus::callerMessage()): a refusal written for a person
 * keeps its words, a value the database refused gets one fixed sentence, and a
 * fault gets none, so it is thrown on, recorded and answered with a reference.
 * A site that shows errors shows them without what the database quotes.
 *
 * Runs offline, no DB. The answers over HTTP are api_crud_authorization's.
 * Run: php tests/run.php --filter=error_caller_message
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$pdo = function (string $state, string $text) {
	$e = new PDOException('SQLSTATE[' . $state . ']: ' . $text);
	$e->errorInfo = array($state, 7, $text);
	return $e;
};
$row = 'null value in column "x" violates not-null constraint DETAIL:  Failing row contains (5, Jane, made-up-hash, null).';

section('A value the database refused');
foreach (array('23502' => 'an empty one', '23505' => 'one another record has', '22P02' => 'one of the wrong kind', '22001' => 'one too long') as $state => $what) {
	check(ErrorStatus::callerMessage($pdo((string)$state, $row)) === ErrorStatus::VALUE_REFUSED, "$what ($state) gets the fixed sentence");
}
$wrapped = new DatabaseException($row, 22, $pdo('22P02', $row));
check(ErrorStatus::sqlState($wrapped) === '22P02' && ErrorStatus::callerMessage($wrapped) === ErrorStatus::VALUE_REFUSED,
	'and so does one wrapped the way a model\'s save wraps it, whose code became a number');
check(ErrorStatus::callerMessage(new SystemBaseException('Not saved: ' . $row, 0, $pdo('23502', $row))) === ErrorStatus::VALUE_REFUSED,
	'and one a model wrapped in its own words');

section('A refusal written for a person');
foreach (array(new SystemAuthenticationError('Changing a user needs level 8.'), new SystemBaseException('Required field "x" must be set.'),
		new SystemDisplayableErrorNoLog('That name is taken.'), new ValidationException('The timezone you entered is invalid.')) as $e) {
	check(ErrorStatus::callerMessage($e) === $e->getMessage(), get_class($e) . ' keeps its words');
}

section('A fault');
foreach (array('a missing table' => $pdo('42P01', 'relation "x" does not exist'), 'a lost connection' => new DatabaseException('gone', 0, $pdo('08006', 'gone')),
		'a plain exception' => new Exception('/var/www/html/site/config'), 'a runtime error' => new RuntimeException('x')) as $what => $e) {
	check(ErrorStatus::callerMessage($e) === null, "$what is not for the caller");
	check(ErrorStatus::of($e) === 500, '  and answers 500');
}

section('On a site that shows errors');
$shown = ErrorStatus::shownText($pdo('23502', $row));
check(strpos($shown, 'made-up-hash') === false && strpos($shown, 'Jane') === false && strpos($shown, 'column "x"') !== false,
	'the shown text names the column and not the row', $shown);

harness_finish();
