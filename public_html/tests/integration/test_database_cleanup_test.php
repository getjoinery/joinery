<?php
/** @joinery-test
 * name: test_database_cleanup
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/tests/lib/harness.php, public_html/data/queued_emails_class.php]
 */
/**
 * What a suite wrote to the test database is cleaned up, and looked for, there.
 *
 * The harness closes test mode as the last of a suite's own teardown steps, and
 * then removes the mail the suite queued and names the rows it forgot. Both
 * databases number their rows apart, so an id of the copy names some other mail
 * on the box's own: the clean-up has to go where the row was written.
 *
 * Run: php tests/run.php test-db --filter=test_database_cleanup
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
$h = &$GLOBALS['__harness'];
$db = DbConnector::get_instance();

/** How many rows of the outbox carry $id, on the test database or the box's own. */
$mail = function (bool $test, int $id) {
	return harness_on_database($test, function ($link) use ($id) {
		$q = $link->prepare('SELECT count(*) FROM equ_queued_emails WHERE equ_queued_email_id = ?');
		$q->execute(array($id));
		return (int)$q->fetchColumn();
	});
};

// ----------------------------------------------------------------------
section('A row written in test mode is noted as the test database\'s');

$message = EmailMessage::create('cleanup@example.com', 'Outbox clean-up', '<p>x</p>')->from('sender@example.com', 'Sender');
$id = QueuedEmail::open_row($message, QueuedEmail::ERROR_SENDING);
check(isset(QueuedEmail::$written_ids['test'][$id]) && !isset(QueuedEmail::$written_ids['live'][$id]), 'under test, and not under live',
	json_encode(QueuedEmail::$written_ids));
check($mail(true, $id) === 1, 'and it is there');

// ----------------------------------------------------------------------
section('Once test mode has closed, the clean-up still goes to the test database');

$db->close_test_mode();
$own = $mail(false, $id);
harness_remove_written_mail();
check($mail(true, $id) === 0, 'the row is gone from it');
check($mail(false, $id) === $own, 'a row of the box\'s own with that number is left as it was');
check(!$db->in_test_mode() && QueuedEmail::$written_ids === array('live' => array(), 'test' => array()), 'the link is back, and nothing is left to remove');

// ----------------------------------------------------------------------
section('A row this suite forgot there is named when it finishes');

$name = harness_fixture_name('Forgotten');
$forgotten = harness_on_database(true, function () use ($name) {
	$group = new Group(NULL);
	$group->set('grp_name', $name);
	$group->set('grp_category', 'user');
	$group->save();
	return $group->key;
});
$before = $h['teardown_problems'] ?? array();
ob_start();
harness_name_own_leaks();
ob_end_clean();
$said = array_slice($h['teardown_problems'] ?? array(), count($before));
$h['teardown_problems'] = $before;
harness_on_database(true, function () use ($forgotten) { (new Group($forgotten, TRUE))->permanent_delete(); });
check($said === array("grp_groups still holds '{$name}'"), 'with its table and name, though test mode has closed', implode('; ', $said));

harness_finish();
