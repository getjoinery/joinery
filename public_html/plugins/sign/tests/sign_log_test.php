<?php
/** @joinery-test
 * name: sign_log
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A signing request's event log and its hash chain (SignLog, SignEvent).
 *
 * The log is the product: it is what shows who did what. What is pinned here
 * is that a true log verifies after a round trip through the database (so a
 * column that changes what it was given fails here), and that each way of
 * tampering with it by hand is caught and named: a changed entry, a removed
 * one, entries swapped, and entries cut off the end.
 *
 * Run: php tests/run.php test-db --filter=sign_log
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/sign_test_support.php');

$suffix = strtoupper(LibraryFunctions::random_string(5));
$admin = make_user('SgnLog' . $suffix, 8);

$make = function () use ($admin, $suffix): SignRequest {
	$request = new SignRequest(NULL);
	$request->set('snr_usr_user_id', (int)$admin->key);
	$request->set('snr_title', 'Log test ' . $suffix);
	$request->save();
	$request->load();
	sign_register($request);
	return $request;
};
$db = DbConnector::get_instance()->get_db_link();
$rows = function (int $request_id) use ($db): array {
	$q = $db->prepare('SELECT * FROM sne_sign_events WHERE sne_snr_sign_request_id = ? ORDER BY sne_sign_event_id');
	$q->execute(array($request_id));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};

// =====================================================================
section('a true log verifies');

$request = $make();
$rid = (int)$request->key;
$empty = SignLog::verify($request);
check($empty['ok'] && $empty['entries'] === 0 && $empty['last_hash'] === SignLog::FIRST, 'a request with no entry verifies, from 64 zeros');

$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::7';
$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (Test)\r\nInjected: line \u{2603} " . str_repeat('x', 500);
$first = SignLog::append($rid, null, 'created', array('pages' => 3, 'zeta' => 'last', 'alpha' => "first \u{00e9}", 'flag' => true, 'none' => null));
SignLog::append($rid, null, 'sent', array('source_sha256' => str_repeat('a', 64)));
SignLog::append($rid, null, 'reminded', array('count' => 2), false);
SignLog::append($rid, null, 'invited', array('email' => 'one@example.test'));
SignLog::append($rid, null, 'voided', array('reason' => "line one\nline two \"quoted\" \\ back"));
unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);

$stored = $rows($rid);
check(count($stored) === 5, 'five entries were written', (string)count($stored));
check($stored[0]['sne_prev_hash'] === SignLog::FIRST && $stored[1]['sne_prev_hash'] === $stored[0]['sne_hash'], 'each names the one before it, the first 64 zeros');
check($stored[0]['sne_detail'] === '{"alpha":"first é","flag":"1","pages":"3","zeta":"last"}', 'detail is stored with keys sorted and every value a string', $stored[0]['sne_detail']);
check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $stored[0]['sne_time']) === 1, 'the time is text to the second', $stored[0]['sne_time']);
check($stored[0]['sne_ip'] === '2001:db8:1:2::7' && strpos($stored[0]['sne_agent'], "\n") === false && mb_strlen($stored[0]['sne_agent']) === 400,
	'a person\'s entry carries their address and browser, one line of at most 400 characters', $stored[0]['sne_ip'] . ' ' . mb_strlen($stored[0]['sne_agent']));
check($stored[2]['sne_ip'] === '' && $stored[2]['sne_agent'] === '', 'the system\'s entry carries neither');

$v = SignLog::verify(new SignRequest($rid, true));
check($v['ok'] && $v['entries'] === 5 && $v['last_hash'] === $stored[4]['sne_hash'] && $v['problem'] === null,
	'read back from the database, the chain verifies', json_encode($v));
check(SignLog::lastHash($rid) === $stored[4]['sne_hash'] && SignLog::count($rid, 'invited') === 1 && SignLog::count($rid, 'signed') === 0, 'the last hash and the counts are the table\'s');

// =====================================================================
section('an entry cannot be changed or deleted through the model');

$loaded = new SignEvent((int)$first->key, true);
$loaded->set('sne_agent', 'someone else');
$refused = false;
try { $loaded->save(); } catch (SystemBaseException $e) { $refused = true; }
check($refused, 'saving a loaded entry is refused, on the command line too');
foreach (array('soft_delete', 'permanent_delete') as $verb) {
	$refused = false;
	try { $loaded->$verb(); } catch (SystemBaseException $e) { $refused = true; }
	check($refused, $verb . '() is refused');
}
check(count($rows($rid)) === 5, 'and nothing changed');

// =====================================================================
section('tampering by hand is caught and named');

$restore = function (array $row) use ($db) {
	$db->prepare('UPDATE sne_sign_events SET sne_kind = ?, sne_time = ?, sne_ip = ?, sne_agent = ?, sne_detail = ?, sne_prev_hash = ?, sne_hash = ? WHERE sne_sign_event_id = ?')
		->execute(array($row['sne_kind'], $row['sne_time'], $row['sne_ip'], $row['sne_agent'], $row['sne_detail'], $row['sne_prev_hash'], $row['sne_hash'], $row['sne_sign_event_id']));
};
$fresh = function () use (&$rid) { return SignLog::verify(new SignRequest($rid, true)); };

foreach (array('sne_detail' => '{"email":"other@example.test"}', 'sne_time' => '2020-01-01 00:00:00', 'sne_ip' => '203.0.113.9', 'sne_kind' => 'signed') as $column => $value) {
	$db->prepare("UPDATE sne_sign_events SET $column = ? WHERE sne_sign_event_id = ?")->execute(array($value, $stored[3]['sne_sign_event_id']));
	$v = $fresh();
	check(!$v['ok'] && $v['bad_event_id'] === (int)$stored[3]['sne_sign_event_id'] && strpos((string)$v['problem'], 'Entry 4') === 0,
		'a changed ' . $column . ' is caught, and the entry named', json_encode($v));
	$restore($stored[3]);
}
check($fresh()['ok'], 'put back, the chain verifies again');

// swap the contents of entries 2 and 3
$a = $stored[1]; $b = $stored[2];
$restore(array_merge($b, array('sne_sign_event_id' => $a['sne_sign_event_id'])));
$restore(array_merge($a, array('sne_sign_event_id' => $b['sne_sign_event_id'])));
$v = $fresh();
check(!$v['ok'] && $v['bad_event_id'] === (int)$a['sne_sign_event_id'], 'two entries swapped are caught at the first of them', json_encode($v));
$restore($a); $restore($b);
check($fresh()['ok'], 'put back, the chain verifies again');

$db->prepare('DELETE FROM sne_sign_events WHERE sne_sign_event_id = ?')->execute(array($stored[2]['sne_sign_event_id']));
$v = $fresh();
check(!$v['ok'] && $v['bad_event_id'] === (int)$stored[3]['sne_sign_event_id'] && strpos((string)$v['problem'], 'removed') !== false,
	'an entry removed from the middle is caught at the one after it', json_encode($v));

// =====================================================================
section('entries cut off the end');

$request = $make();
$rid = (int)$request->key;
SignLog::append($rid, null, 'created');
SignLog::append($rid, null, 'sent');
$all = SignLog::append($rid, null, 'all_signed', array(), false);
$request->set('snr_all_signed_hash', (string)$all->get('sne_hash'));
$request->save();
$completed = SignLog::append($rid, null, 'completed', array(), false);
check($fresh()['ok'], 'a log that still holds its all-signed entry verifies');

$db->prepare('DELETE FROM sne_sign_events WHERE sne_sign_event_id = ?')->execute(array((int)$completed->key));
$v = $fresh();
check($v['ok'], 'an entry cut from after it leaves a chain that verifies, which is why the hash is also printed on the certificate');
$db->prepare('DELETE FROM sne_sign_events WHERE sne_sign_event_id = ?')->execute(array((int)$all->key));
$v = $fresh();
check(!$v['ok'] && $v['bad_event_id'] === null && strpos((string)$v['problem'], 'end') !== false,
	'the all-signed entry cut off the end is caught by the hash kept on the request', json_encode($v));

harness_finish();
