<?php
/** @joinery-test
 * name: db_transaction
 * tier: test-db
 * alone: true
 * env: dev-only
 * needs: []
 */
/**
 * A transaction the code opens is closed on every way out.
 *
 * DbConnector::transaction() commits when its work returns and rolls back on
 * anything thrown, a PHP Error as well as an Exception. A transaction left
 * open keeps its row locks, and whatever the request writes afterwards joins
 * it and is lost when the connection closes, so a TypeError caught somewhere
 * higher up used to throw away writes nobody saw fail.
 *
 * A transaction still open when the process ends, or when an uncaught error
 * is about to be recorded, is rolled back and logged as TRANSACTION_LEFT_OPEN,
 * so the error row saved after it is kept.
 *
 * The last part reads every production file: a transaction opened by hand
 * is guarded by a try that catches Throwable or closes it in a finally.
 *
 * Run: php tests/unit/db_transaction_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$db->exec('CREATE TEMP TABLE b15_tx_probe (v text)');
$rows = function () use ($db) {
	return $db->query('SELECT v FROM b15_tx_probe ORDER BY v')->fetchAll(PDO::FETCH_COLUMN);
};
$write = function ($v) use ($db) {
	$db->prepare('INSERT INTO b15_tx_probe (v) VALUES (?)')->execute(array($v));
};
$threw = function (callable $fn, $class) {
	try { $fn(); return false; } catch (Throwable $e) { return $e instanceof $class; }
};

// ---------------------------------------------------------------- own transaction

section('Its own transaction');

$got = DbConnector::transaction(function ($link) use ($write) { $write('a'); return 'done'; });
check($got === 'done', 'returns what the work returns');
check($rows() === array('a'), 'commits when the work returns', implode(',', $rows()));
check(!$db->inTransaction(), 'and leaves no transaction open');

check($threw(function () use ($write) {
	DbConnector::transaction(function () use ($write) { $write('b'); throw new RuntimeException('refused'); });
}, 'RuntimeException'), 'an Exception is rethrown');
check($rows() === array('a'), 'and its write is rolled back', implode(',', $rows()));
check(!$db->inTransaction(), 'and no transaction is left open');

// The case the helper exists for: a PHP Error, not an Exception.
check($threw(function () use ($write) {
	DbConnector::transaction(function () use ($write) { $write('c'); strlen(array()); });
}, 'TypeError'), 'a TypeError is rethrown');
check($rows() === array('a'), 'and its write is rolled back', implode(',', $rows()));
check(!$db->inTransaction(), 'and no transaction is left open behind it');

$write('d');
check($rows() === array('a', 'd'), 'so a later write in the same request is kept', implode(',', $rows()));

// ---------------------------------------------------------------- caller's transaction

section('Inside a caller\'s transaction');

$db->beginTransaction();
DbConnector::transaction(function () use ($write) { $write('e'); });
check($db->inTransaction(), 'the work joins it and does not commit it');
$db->rollBack();
check($rows() === array('a', 'd'), 'the caller\'s rollback takes the work back', implode(',', $rows()));

$db->beginTransaction();
check($threw(function () use ($write) {
	DbConnector::transaction(function () use ($write) { $write('f'); strlen(array()); });
}, 'TypeError'), 'an Error inside reaches the caller');
check($db->inTransaction(), 'and the caller\'s transaction is still the caller\'s to close');
$db->rollBack();

// A claim that must be durable before its side effect refuses to join.
$db->beginTransaction();
check($threw(function () { (new QueuedEmail(NULL))->send(false); }, 'QueuedEmailException'),
	'a queued email refuses to send inside a caller\'s transaction');
check($db->inTransaction(), 'and leaves the caller\'s transaction alone');
$db->rollBack();

// ---------------------------------------------------------------- left open

section('A transaction left open');

$log = tempnam(sys_get_temp_dir(), 'b15log');
$was_log = ini_set('error_log', $log);
check(!DbConnector::end_abandoned_transaction('the probe') && file_get_contents($log) === '',
	'with none open, nothing is ended or logged');
$db->beginTransaction();
$write('g');
check(DbConnector::end_abandoned_transaction('the probe'), 'one open is ended');
check(!$db->inTransaction() && $rows() === array('a', 'd'), 'by a rollback', implode(',', $rows()));
check(strpos(file_get_contents($log), 'TRANSACTION_LEFT_OPEN at the probe') !== false,
	'and the error log says so', trim(file_get_contents($log)));
ini_set('error_log', $was_log === false ? '' : $was_log);
@unlink($log);

/**
 * Run a child PHP process that opens a transaction on the test database and
 * leaves it open: 'exit' ends the process, 'throw' throws past the error
 * handler. 'dead' opens none and has the server close its link instead, and
 * logs what DbConnector::transaction() and savepoint() throw when it is
 * closed under their work.
 * Returns what the child wrote to its error log.
 */
function b15_leaving_child($how, $marker) {
	$root = realpath(__DIR__ . '/../..');
	$script = tempnam(sys_get_temp_dir(), 'b15child');
	$log = tempnam(sys_get_temp_dir(), 'b15childlog');
	file_put_contents($script, '<?php
ini_set("error_log", ' . var_export($log, true) . ');
require_once ' . var_export($root . '/includes/PathHelper.php', true) . ';
require_once(PathHelper::getIncludePath("includes/Globalvars.php"));
DbConnector::get_instance()->set_test_mode();
$link = DbConnector::get_instance()->get_db_link();
if (' . var_export($how, true) . ' === "dead") {
	try { $link->query("SELECT pg_terminate_backend(pg_backend_pid())"); } catch (PDOException $e) {}
	error_log("link closed, in transaction: " . ($link->inTransaction() ? "yes" : "no"));
	$cut = function ($db) {
		try { $db->query("SELECT pg_terminate_backend(pg_backend_pid())"); } catch (PDOException $e) {}
		throw new RuntimeException("the work\'s own error");
	};
	DbConnector::get_instance()->reconnect();
	try { DbConnector::transaction($cut); } catch (Throwable $e) { error_log("transaction threw: " . $e->getMessage()); }
	DbConnector::get_instance()->reconnect();
	DbConnector::get_instance()->get_db_link()->beginTransaction();
	try { DbConnector::savepoint("b37", $cut); } catch (Throwable $e) { error_log("savepoint threw: " . $e->getMessage()); }
	// Closed from a second connection: nothing on the first has noticed when the work throws.
	$s = Globalvars::get_instance();
	$unseen = function ($db) use ($s) {
		$pid = (int)$db->query("SELECT pg_backend_pid()")->fetchColumn();
		$other = new PDO("pgsql:host=localhost port=5432 dbname=" . $s->get_setting("dbname_test"), $s->get_setting("dbusername_test"), $s->get_setting("dbpassword_test"));
		$other->query("SELECT pg_terminate_backend($pid)");
		for ($i = 0; $i < 50 && $other->query("SELECT count(*) FROM pg_stat_activity WHERE pid = $pid")->fetchColumn(); $i++) { usleep(20000); }
		throw new RuntimeException("the work\'s own error");
	};
	DbConnector::get_instance()->reconnect();
	try { DbConnector::transaction($unseen); } catch (Throwable $e) { error_log("unnoticed, transaction threw: " . $e->getMessage()); }
	DbConnector::get_instance()->reconnect();
	DbConnector::get_instance()->get_db_link()->beginTransaction();
	try { DbConnector::savepoint("b37", $unseen); } catch (Throwable $e) { error_log("unnoticed, savepoint threw: " . $e->getMessage()); }
	exit(0);
}
$link->beginTransaction();
$link->query("SELECT 1");
if (' . var_export($how, true) . ' === "throw") {
	ErrorManager::getInstance()->register();
	throw new RuntimeException(' . var_export($marker, true) . ');
}
exit(0);
');
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' >/dev/null 2>&1');
	$said = (string)file_get_contents($log);
	@unlink($script);
	@unlink($log);
	return $said;
}

$said = b15_leaving_child('exit', '');
check(strpos($said, 'TRANSACTION_LEFT_OPEN at the end of the process') !== false,
	'a process that ends with one open logs it', trim($said));

// A server restart under a run (host housekeeping fences PostgreSQL during an
// upgrade) closes the link; PDO then says it is in a transaction.
$said = b15_leaving_child('dead', '');
check(strpos($said, 'link closed, in transaction: yes') !== false, 'a link the server closed reads as in a transaction', trim($said));
check(strpos($said, "transaction threw: the work's own error") !== false,
	'work whose link is closed under it throws its own error from transaction()', trim($said));
check(strpos($said, "savepoint threw: the work's own error") !== false, 'and from savepoint()', trim($said));
check(strpos($said, "unnoticed, transaction threw: the work's own error") !== false
	&& strpos($said, "unnoticed, savepoint threw: the work's own error") !== false,
	'also when the link was closed from outside and nothing had noticed', trim($said));
check(strpos($said, 'TRANSACTION_LEFT_OPEN') === false, 'and no transaction is reported left open for it', trim($said));

$marker = 'b15 abandoned probe ' . bin2hex(random_bytes(4));
$said = b15_leaving_child('throw', $marker);
check(strpos($said, 'TRANSACTION_LEFT_OPEN at an uncaught RuntimeException') !== false,
	'an uncaught error inside one ends it first', trim($said));
$kept = $db->prepare('SELECT count(*) FROM err_general_errors WHERE err_message = ?');
$kept->execute(array($marker));
check((int)$kept->fetchColumn() === 1, 'so the error row saved after it is kept');
$db->prepare('DELETE FROM err_general_errors WHERE err_message = ?')->execute(array($marker));

// ---------------------------------------------------------------- every hand-opened transaction

section('Every transaction opened by hand handles an Error');

/**
 * The beginTransaction() calls in one file that no try closes on a PHP Error.
 *
 * The try that guards a call is the innermost one around it, else the first
 * one after it in the same function (begin, then try). That try must catch
 * Throwable or have a finally. A function that catches Throwable somewhere
 * else does not count: save() did, in a later try, while an Error between its
 * INSERT and that try left the seal transaction open.
 */
function b15_unhandled_sites($file) {
	$t = token_get_all(file_get_contents($file));
	$n = count($t);
	$skip = function ($i) use ($t, $n) {
		while ($i < $n && is_array($t[$i]) && in_array($t[$i][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) { $i++; }
		return $i;
	};
	$match = array(); $open = array();
	for ($i = 0; $i < $n; $i++) {
		$tok = $t[$i];
		if ($tok === '{' || (is_array($tok) && in_array($tok[0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) { $open[] = $i; }
		if ($tok === '}') { $match[array_pop($open)] = $i; }
	}
	$tries = array();
	for ($i = 0; $i < $n; $i++) {
		if (!is_array($t[$i]) || $t[$i][0] !== T_TRY) { continue; }
		$bs = $skip($i + 1);
		if ($t[$bs] !== '{') { continue; }
		$be = $match[$bs];
		$closes = false;
		$k = $skip($be + 1);
		while ($k < $n && is_array($t[$k]) && in_array($t[$k][0], array(T_CATCH, T_FINALLY), true)) {
			if ($t[$k][0] === T_FINALLY) { $closes = true; }
			$m = $k + 1;
			while ($t[$m] !== '{') {
				if (is_array($t[$m]) && in_array($t[$m][0], array(T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED), true)
					&& ltrim($t[$m][1], '\\') === 'Throwable') { $closes = true; }
				$m++;
			}
			$k = $skip($match[$m] + 1);
		}
		$tries[] = array('start' => $i, 'bs' => $bs, 'be' => $be, 'closes' => $closes);
	}
	$funcs = array();
	for ($i = 0; $i < $n; $i++) {
		if (!is_array($t[$i]) || $t[$i][0] !== T_FUNCTION) { continue; }
		$m = $i + 1;
		while ($m < $n && $t[$m] !== '{' && $t[$m] !== ';') { $m++; }
		if ($m < $n && $t[$m] === '{') { $funcs[] = array($m, $match[$m]); }
	}
	$bad = array();
	for ($i = 0; $i < $n; $i++) {
		if (!is_array($t[$i]) || $t[$i][0] !== T_STRING || strcasecmp($t[$i][1], 'beginTransaction') !== 0) { continue; }
		$prev = $i - 1;
		while ($prev >= 0 && is_array($t[$prev]) && $t[$prev][0] === T_WHITESPACE) { $prev--; }
		if ($prev >= 0 && is_array($t[$prev]) && $t[$prev][0] === T_FUNCTION) { continue; }
		$lo = 0; $hi = $n - 1;
		foreach ($funcs as $f) {
			if ($f[0] <= $i && $i <= $f[1] && $f[0] >= $lo) { $lo = $f[0]; $hi = $f[1]; }
		}
		$around = null; $after = null;
		foreach ($tries as $tr) {
			if ($tr['bs'] <= $i && $i <= $tr['be'] && $tr['bs'] >= $lo && (!$around || $tr['bs'] > $around['bs'])) { $around = $tr; }
			if ($tr['start'] > $i && $tr['start'] <= $hi && (!$after || $tr['start'] < $after['start'])) { $after = $tr; }
		}
		if (!($around && $around['closes']) && !($after && $after['closes'])) { $bad[] = $t[$i][2]; }
	}
	return $bad;
}

$root = realpath(__DIR__ . '/../..');
$skip = '#/(vendor|node_modules|tests)/#';
$files = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
	$path = $f->getPathname();
	if (substr($path, -4) !== '.php' || preg_match($skip, substr($path, strlen($root)))) { continue; }
	if (stripos(file_get_contents($path), 'beginTransaction') === false) { continue; }
	$files[] = $path;
}
check(count($files) > 30, 'the scan finds the files that open transactions', count($files) . ' files');

$unhandled = array();
foreach ($files as $path) {
	if ($path === $root . '/includes/DbConnector.php') { continue; }
	foreach (b15_unhandled_sites($path) as $line) {
		$unhandled[] = substr($path, strlen($root) + 1) . ':' . $line;
	}
}
check(!$unhandled,
	'every transaction opened by hand is guarded by a try that catches Throwable or has a finally; move it onto DbConnector::transaction()',
	$unhandled ? implode(', ', $unhandled) : 'none');

harness_finish();
