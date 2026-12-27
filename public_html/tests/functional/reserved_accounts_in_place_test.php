<?php
/** @joinery-test
 * name: reserved_accounts_in_place
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [migrations/reserved_accounts_in_place.php]
 */
/**
 * Migration 264: a member who holds user number 2 or 3, which are the
 * platform's own, gets a new number with everything that names them, and the
 * reserved row takes the old one.
 *
 *   - the member's address, password and rows go with them; event logs under
 *     the number are the platform's and stay;
 *   - the mail and the sign-up about them name them by the new number too;
 *   - one who has signed in, or has files under number 2, keeps the number,
 *     and it is said;
 *   - for number 3, so does one on a site where members were deleted;
 *   - run again, it changes nothing.
 *
 * Everything runs in one transaction that is rolled back: no account changes,
 * and only a few user numbers are used up.
 *
 * @version 1.1 - quick in a runner's worker database, whose user numbers start at 100 million
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('migrations/reserved_accounts_in_place.php'));

$db = DbConnector::get_instance()->get_db_link();
$one = function (string $sql, array $with = array()) use ($db) {
	$q = $db->prepare($sql);
	$q->execute($with);
	return $q->fetchColumn();
};
$run = function (): string { ob_start(); reserved_accounts_in_place(); return (string)ob_get_clean(); };
$mail = 'ra-' . bin2hex(random_bytes(5));
$member = function (int $id, string $as = '') use ($db, $mail) {
	$db->prepare("UPDATE usr_users SET usr_first_name = 'Ada', usr_last_name = 'Lovelace', usr_username = NULL, usr_email = ?,
		usr_password = 'kept-as-is', usr_session_generation = 4, usr_lastlogin_time = NULL WHERE usr_user_id = ?")
		->execute(array($mail . $id . $as . '@example.com', $id));
	$db->exec("DELETE FROM log_logins WHERE log_usr_user_id = $id");
};

$db->beginTransaction();
try {
	// To find a deleted member the migration goes through every number given
	// out. A runner's worker database starts its numbers at 100 million or
	// more, where that takes half a minute, so here they go on from the last
	// account below that. The rollback puts the counter back.
	if ((int)$one('SELECT last_value FROM usr_users_usr_user_id_seq') > 10000000) {
		$db->exec('ALTER SEQUENCE usr_users_usr_user_id_seq RESTART WITH '
			. ((int)$one('SELECT MAX(usr_user_id) FROM usr_users WHERE usr_user_id < 10000000') + 1));
	}
	$seq = (int)$one("SELECT nextval('usr_users_usr_user_id_seq')");
	// This site's own files of the system user, out of the way until the rollback.
	$db->exec('UPDATE fil_files SET fil_usr_user_id = NULL WHERE fil_usr_user_id = 2');
	section('Nothing to do where both hold their numbers');
	check($run() === '', 'it says and changes nothing');

	section('A member who holds number 2');
	$member(2);
	$db->prepare("INSERT INTO evl_event_logs (evl_event, evl_usr_user_id) VALUES (?, 2)")->execute(array($mail));
	$db->prepare("INSERT INTO phn_phone_numbers (phn_usr_user_id, phn_phone_number) VALUES (2, ?)")->execute(array('5550100'));
	$db->prepare("INSERT INTO equ_queued_emails (equ_subject, equ_entity_type, equ_entity_id) VALUES (?, 'usr_users', 2)")->execute(array($mail));
	$db->prepare("INSERT INTO vse_visitor_events (vse_visitor_id, vse_type, vse_ref_type, vse_ref_id) VALUES (?, 1, 'user', 2)")->execute(array(substr($mail, 0, 20)));
	$phone = (int)$one("SELECT MAX(phn_phone_number_id) FROM phn_phone_numbers WHERE phn_usr_user_id = 2");
	$said = $run();
	$new = (int)$one('SELECT usr_user_id FROM usr_users WHERE usr_email = ?', array($mail . '2@example.com'));
	check($new > $seq && strpos($said, "user 2, a member, is now user $new") !== false, 'has a number of their own, and it is said', $said);
	check($one('SELECT usr_password FROM usr_users WHERE usr_user_id = ?', array($new)) === 'kept-as-is', 'with their password');
	check((int)$one('SELECT phn_usr_user_id FROM phn_phone_numbers WHERE phn_phone_number_id = ?', array($phone)) === $new, 'and their phone number');
	check((int)$one('SELECT equ_entity_id FROM equ_queued_emails WHERE equ_subject = ?', array($mail)) === $new
		&& (int)$one('SELECT vse_ref_id FROM vse_visitor_events WHERE vse_visitor_id = ?', array(substr($mail, 0, 20))) === $new, 'and the mail and the sign-up about them');
	check((int)$one('SELECT evl_usr_user_id FROM evl_event_logs WHERE evl_event = ?', array($mail)) === 2, 'the platform\'s event log stays its own');
	$q = $db->query('SELECT usr_username, usr_email, usr_password, usr_permission, usr_session_generation FROM usr_users WHERE usr_user_id = 2');
	$now = $q->fetch(PDO::FETCH_ASSOC);
	check($now['usr_username'] === 'system' && $now['usr_email'] === null && (string)$now['usr_password'] === '' && (int)$now['usr_permission'] === 0,
		'number 2 is the system account', json_encode($now));
	check((int)$now['usr_session_generation'] === 5, 'and a session signed in under it has ended');
	check($run() === '', 'run again, it changes nothing');

	section('Whose rows cannot be told apart');
	$member(2, 'b');
	$db->exec("UPDATE usr_users SET usr_lastlogin_time = now() WHERE usr_user_id = 2");
	$said = $run();
	check(strpos($said, 'user 2 is a person\'s account and keeps the number: they have signed in') !== false
		&& $one('SELECT usr_email FROM usr_users WHERE usr_user_id = 2') === $mail . '2b@example.com', 'one who has signed in is left as they are', $said);
	$db->exec('UPDATE usr_users SET usr_lastlogin_time = NULL WHERE usr_user_id = 2');
	$db->prepare("INSERT INTO fil_files (fil_usr_user_id, fil_title) VALUES (2, ?)")->execute(array($mail));
	$said = $run();
	check(strpos($said, 'user 2 is a person\'s account and keeps the number: files are stored under the number') !== false, 'one with files under number 2 is left as they are', $said);
	$member(3);
	// A number given out that no row has, as a deleted member leaves.
	$one("SELECT nextval('usr_users_usr_user_id_seq')");
	$said = $run();
	check(strpos($said, 'user 3 is a person\'s account and keeps the number: members have been deleted here') !== false, 'number 3, where members were deleted', $said);

	section('A number no row holds');
	$db->exec('SAVEPOINT held');
	try {
		$db->exec("UPDATE usr_users SET usr_user_id = nextval('usr_users_usr_user_id_seq') WHERE usr_user_id = 3");
		$said = $run();
		check($one('SELECT usr_username FROM usr_users WHERE usr_user_id = 3') === 'deleted-user', 'is given its reserved row', $said);
	} catch (PDOException $e) {
		$db->exec('ROLLBACK TO SAVEPOINT held');
		harness_skip('a number no row holds', 'a row here still points at user 3');
	}
} finally {
	$db->rollBack();
}
check($one('SELECT usr_username FROM usr_users WHERE usr_user_id = 2') === 'system' && $one('SELECT usr_username FROM usr_users WHERE usr_user_id = 3') === 'deleted-user',
	'both accounts are as they were');

harness_finish();
