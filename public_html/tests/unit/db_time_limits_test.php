<?php
/** @joinery-test
 * name: db_time_limits
 * tier: test-db
 * alone: true
 * env: dev-only
 * needs: []
 */
/**
 * A web request's database link has time limits; the command line's has none.
 *
 * A site has as few as five PHP workers and PHP's own time limit does not count
 * waiting on the database, so DbConnector::WEB_LIMITS puts PostgreSQL's limits
 * on every link a web request opens. Work, or a wait, that is long on purpose
 * lifts them: DbConnector::without_time_limits() for one piece,
 * lift_time_limits() for the rest of the process.
 *
 * Run: php tests/unit/db_time_limits_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$db = function (): PDO { return DbConnector::get_instance()->get_db_link(); };
/** The limits in force on the current link, in milliseconds. */
$in_force = function () use ($db): array {
	$out = array();
	$q = $db()->query("SELECT name, setting::bigint FROM pg_settings WHERE name IN ('statement_timeout', 'lock_timeout', "
		. "'idle_in_transaction_session_timeout', 'idle_session_timeout')");
	foreach ($q->fetchAll(PDO::FETCH_KEY_PAIR) as $name => $ms) { $out[$name] = (int)$ms; }
	ksort($out);
	return $out;
};
$none = array('idle_in_transaction_session_timeout' => 0, 'idle_session_timeout' => 0, 'lock_timeout' => 0, 'statement_timeout' => 0);
$web = array_merge($none, DbConnector::WEB_LIMITS);
$state = function (callable $fn): string {
	try { $fn(); return 'ran'; } catch (PDOException $e) { return (string)$e->getCode(); }
};

section('The command line');
check($in_force() === $none, 'its link has no limit', json_encode($in_force()));
$db()->exec("SET lock_timeout = '5s'");
DbConnector::without_time_limits(function () { return true; });
check($in_force()['lock_timeout'] === 5000, "and one a script sets for itself is left alone");
$db()->exec('RESET lock_timeout');

section('A web request');
GuardedPdo::$sapi = 'fpm-fcgi';
DbConnector::get_instance()->reconnect();
check($in_force() === $web, 'its link has every limit from the first statement', json_encode($in_force()));
check($in_force()['idle_session_timeout'] === 0, 'a link idle outside a transaction has none: checkout holds locks on one while a card is charged');
check(DbConnector::WEB_LIMITS['idle_in_transaction_session_timeout'] > 80000 * 2, 'a transaction may stay open longer than a card charge waits (80 s)');
check(DbConnector::WEB_LIMITS['lock_timeout'] < DbConnector::WEB_LIMITS['statement_timeout'], 'a wait for a lock is reported as one, before the query limit');

section('A piece of work that may be long');
$seen = null;
$got = DbConnector::without_time_limits(function () use (&$seen, $in_force) { $seen = $in_force(); return 'done'; });
check($got === 'done', 'returns what the work returns');
check($seen === $none, 'has no limit', json_encode($seen));
check($in_force() === $web, 'and the limits are back after it', json_encode($in_force()));
$threw = '';
try { DbConnector::without_time_limits(function () { throw new RuntimeException('refused'); }); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
check($threw === 'refused' && $in_force() === $web, 'an error is rethrown, with the limits back', $threw . ' ' . json_encode($in_force()));

$db()->beginTransaction();
$code = $state(function () use ($db) { DbConnector::without_time_limits(function () use ($db) { $db()->query('SELECT 1/0'); }); });
$db()->rollBack();
check($code === '22012', 'a query that fails inside a transaction is reported as itself', $code);
check($in_force() === $web, 'and the limits are back once it is rolled back', json_encode($in_force()));

section('A lock another request holds');
$other = clone_link();
$other->query('SELECT pg_advisory_lock(734299, 1)');
$db()->exec('SET lock_timeout = 200');
$code = $state(function () use ($db) { $db()->query('SELECT pg_advisory_lock(734299, 1)'); });
check($code === '55P03', 'a wait past the limit is given up (55P03)', $code);
$db()->exec('SET statement_timeout = 200');
$code = $state(function () use ($db) { $db()->query('SELECT pg_sleep(5)'); });
check($code === '57014', 'a query past the limit is stopped (57014)', $code);
$t = microtime(true);
$other->exec("SET statement_timeout = 0");
$code = $state(function () use ($db) {
	DbConnector::without_time_limits(function () use ($db) { $db()->query('SELECT pg_sleep(0.5)'); });
});
check($code === 'ran' && microtime(true) - $t >= 0.5, 'the same query runs to its end where it may be long', $code);
$other = null;

section('A page whose whole job may be long');
DbConnector::get_instance()->reconnect();
DbConnector::lift_time_limits();
check($in_force() === $none, 'the link it has loses its limits', json_encode($in_force()));
DbConnector::get_instance()->reconnect();
check($in_force() === $none, 'and so does one opened later', json_encode($in_force()));

section('A page that changes the schema');
(new ReflectionProperty('DbConnector', 'limits_lifted'))->setValue(null, false);
DbConnector::get_instance()->reconnect();
check($in_force() === $web, 'a fresh request has the limits again', json_encode($in_force()));
new DatabaseUpdater();
check($in_force() === $none, 'the schema updater lifts them: a plugin sync, install or activation, and the migrations after it', json_encode($in_force()));

GuardedPdo::$sapi = PHP_SAPI;
harness_finish();

/** A second link to the test database, as another request would have. */
function clone_link(): PDO {
	$connect = new ReflectionMethod('DbConnector', 'connect');
	return $connect->invoke(null, '_test');
}
