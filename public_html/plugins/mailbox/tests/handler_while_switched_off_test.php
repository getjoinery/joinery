<?php
/** @joinery-test
 * name: handler_while_switched_off
 * tier: db
 * env: any
 * needs: []
 */
/**
 * Mail that arrives while the mailbox is switched off waits.
 *
 * Postfix hands each message to plugins/mailbox/utils/inbound_email_handler.php
 * and goes by its exit status: 0 tells the sender that the message is
 * delivered, 75 keeps it in the queue and tries again. Nothing is stored while
 * the switch is off, so anything but 75 loses the message without a word.
 *
 * The handler itself is run, as Postfix runs it, with the switch off in that
 * one process; the site's own setting is not touched.
 *
 * Run: php tests/run.php --only=plugins/mailbox/tests/handler_while_switched_off_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir('handler_off');
$to = 'switched-off-' . bin2hex(random_bytes(4)) . '@example.com';
$first = $scratch . '/first.php';
file_put_contents($first, "<?php\nrequire_once(" . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true) . ");\n"
	. "\$g = Globalvars::get_instance();\n\$p = new ReflectionProperty(\$g, 'settings');\n"
	. "\$p->setValue(\$g, array('mailbox_enabled' => '0') + (array)\$p->getValue(\$g));\n"
	. "if (\$g->get_setting('mailbox_enabled')) { echo 'still on'; exit(1); }\n");
$mail = "From: someone@example.org\r\nTo: {$to}\r\nSubject: While it is off\r\nMessage-ID: <off-" . bin2hex(random_bytes(4)) . "@example.org>\r\n\r\nHello\r\n";

$run = function (string $recipient, string $text) use ($first) {
	$p = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=' . $first, '-d', 'log_errors=0', PathHelper::getIncludePath('plugins/mailbox/utils/inbound_email_handler.php'), $recipient, 'TESTQUEUE1'),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	fwrite($pipes[0], $text);
	fclose($pipes[0]);
	$said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	return array(proc_close($p), $said);
};

section('A message that arrives while the mailbox is switched off');
list($code, $said) = $run($to, $mail);
check($code === 75, 'it is kept in the queue and tried again (75), not taken as delivered', 'exit ' . $code . ' ' . $said);
$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT count(*) FROM iem_inbound_email_messages WHERE iem_recipient = ?');
$q->execute(array($to));
check((int)$q->fetchColumn() === 0, 'and nothing of it is stored');

harness_finish();
