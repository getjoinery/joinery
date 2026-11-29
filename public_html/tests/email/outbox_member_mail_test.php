<?php
/** @joinery-test
 * name: outbox_member_mail
 * tier: db
 * env: any
 * needs: []
 * covers: [includes/EmailSender.php, data/queued_emails_class.php]
 */
/**
 * The outbox marks a member's own mail (specs/agent_words_outbox_email_window.md
 * WP2, B1 and B15): every row EmailSender writes says equ_is_member_mail true
 * or false, never NULL. A send asserting EGRESS_USER_COMPOSE (a compose from
 * a hosted mailbox address, sent by the site's provider) or
 * EGRESS_ACKNOWLEDGED_FORWARD writes true; every other send, a queue(), a
 * send-once email, a batch, an unrecorded email's retry row and a row posted
 * over the API write false.
 *
 * Every send goes to EmailSender::$capture, never to a provider.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
$run = getmypid() . '-' . random_int(1000, 9999);

$capture_ok = function () { return true; };
$capture_fail = function () { return false; };
EmailSender::$capture = $capture_ok;
harness_defer(function () { EmailSender::$capture = null; });

/** The equ_is_member_mail of every row whose subject carries $marker, as true/false/null. */
$marks = function (string $marker) use ($db): array {
	$q = $db->prepare('SELECT equ_is_member_mail FROM equ_queued_emails WHERE equ_subject LIKE ? ORDER BY equ_queued_email_id');
	$q->execute(array('%' . $marker . '%'));
	return array_map(function ($v) { return $v === null ? null : (bool)$v; }, $q->fetchAll(PDO::FETCH_COLUMN, 0));
};
$msg = function (string $subject, $to = null) use ($run) {
	return EmailMessage::create($to ?? ('member-mail-' . $run . '@example.com'), $subject, '<p>Member mail test ' . $run . '</p>');
};
$user = make_user('MemberMail');

section('The column: a nullable bool with no default');
$q = $db->query("SELECT data_type, is_nullable, column_default FROM information_schema.columns"
	. " WHERE table_name = 'equ_queued_emails' AND column_name = 'equ_is_member_mail'");
$col = $q->fetch(PDO::FETCH_ASSOC) ?: array();
check(($col['data_type'] ?? '') === 'boolean' && ($col['is_nullable'] ?? '') === 'YES' && ($col['column_default'] ?? null) === null,
	'boolean, nullable, no default (an old row stays unknown)', json_encode($col));

section('A compose assertion writes true; a system send writes false');
(new EmailSender())->send($msg('Compose ' . $run), true, null, EmailSender::EGRESS_USER_COMPOSE);
check($marks('Compose ' . $run) === array(true), 'a send asserting EGRESS_USER_COMPOSE is marked member mail',
	json_encode($marks('Compose ' . $run)));
(new EmailSender())->send($msg('Ack forward ' . $run), true, null, EmailSender::EGRESS_ACKNOWLEDGED_FORWARD);
check($marks('Ack forward ' . $run) === array(true), 'and so is EGRESS_ACKNOWLEDGED_FORWARD');
(new EmailSender())->send($msg('System ' . $run));
check($marks('System ' . $run) === array(false), 'an ordinary system send is marked false, not left NULL',
	json_encode($marks('System ' . $run)));
(new EmailSender())->send($msg('Content free ' . $run), true, null, EmailSender::EGRESS_CONTENT_FREE);
check($marks('Content free ' . $run) === array(false), 'a content-free assertion is system mail');

section('A failed compose keeps its mark on its retry row');
EmailSender::$capture = $capture_fail;
(new EmailSender())->send($msg('Compose fail ' . $run), true, null, EmailSender::EGRESS_USER_COMPOSE);
EmailSender::$capture = $capture_ok;
check($marks('Compose fail ' . $run) === array(true), 'the Error sending row is still marked true');

section('Every other way a row is opened writes false');
check((new EmailSender())->queue($msg('Queued ' . $run)) === true && $marks('Queued ' . $run) === array(false),
	'queue() (the queue-only path)', json_encode($marks('Queued ' . $run)));
$once = $msg('Once ' . $run);
$once->about($user)->once('member-mail-' . $run);
(new EmailSender())->send($once);
check($marks('Once ' . $run) === array(false), 'a send-once email (claim_once)', json_encode($marks('Once ' . $run)));
$q_once = $msg('Queued once ' . $run);
$q_once->about($user)->once('member-mail-q-' . $run);
(new EmailSender())->queue($q_once);
check($marks('Queued once ' . $run) === array(false), 'a queued send-once email');
EmailSender::$capture = $capture_fail;
$u = $msg('Unrecorded fail ' . $run);
$u->unrecorded('test');
(new EmailSender())->send($u);
EmailSender::$capture = $capture_ok;
check($marks('Unrecorded fail ' . $run) === array(false), 'an unrecorded email\'s retry row (queueForRetry)');

$api = new QueuedEmail(NULL);
$api->set('equ_from', 'api-' . $run . '@example.com');
$api->set('equ_from_name', 'API');
$api->set('equ_to', 'api-to-' . $run . '@example.com');
$api->set('equ_to_name', 'API to');
$api->set('equ_subject', 'Api row ' . $run);
$api->set('equ_body', '<p>x</p>');
$api->set('equ_status', QueuedEmail::READY_TO_SEND);
SystemBase::server_initiated_write(function () use ($api) { $api->save(); });
harness_register_row('equ_queued_emails', 'equ_queued_email_id', (int)$api->key);
check($marks('Api row ' . $run) === array(false), 'a row posted over the API (QueuedEmail::save)', json_encode($marks('Api row ' . $run)));
check(QueuedEmail::is_unwritable_field('equ_is_member_mail'), 'and the API cannot write the mark itself');

section('No row this run wrote is NULL');
$q = $db->prepare('SELECT count(*) FROM equ_queued_emails WHERE equ_subject LIKE ? AND equ_is_member_mail IS NULL');
$q->execute(array('%' . $run . '%'));
check((int)$q->fetchColumn() === 0, 'every row states it');

harness_finish();
