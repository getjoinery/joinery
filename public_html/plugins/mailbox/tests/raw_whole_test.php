<?php
/** @joinery-test
 * name: raw_whole
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Whether a raw copy is all of its message, and whether bytes are sealed ones.
 *
 * A raise deletes the raw copy once it has read the attachments out of it, so
 * a copy that is not whole must be known for one: the words that close a
 * message can also stand in its text, or begin a longer line. And a file is
 * left as it is when it is sealed already, so a text that only begins as a
 * sealed one does must not be taken for one.
 *
 * Each message below is decided by one condition alone
 * (InboundEmailRouter::rawIsWhole(), InboundEmailMessage::isSealedBytes()).
 *
 * Run: php plugins/mailbox/tests/raw_whole_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailRouter.php'));

$whole = new ReflectionMethod('InboundEmailRouter', 'rawIsWhole');
/** Is $raw whole, for a message that was $size bytes long on arrival (0: not recorded)? */
$is_whole = function (string $raw, int $size) use ($whole): bool {
	$msg = new InboundEmailMessage(NULL);
	$msg->set('iem_size_bytes', $size > 0 ? $size : null);
	return (bool)$whole->invoke(null, $msg, $raw, MimeParse::parseMessage($raw));
};
$join = function (array ...$blocks): string { return implode("\r\n", array_merge(...$blocks)); };
$head = array('From: a@example.com', 'To: b@example.test', 'Subject: whole or not', 'MIME-Version: 1.0',
	'Content-Type: multipart/mixed; boundary="rw-b"', '');
$text = array('--rw-b', 'Content-Type: text/plain; charset=UTF-8', '', 'The text.');
$attachment = array('--rw-b', 'Content-Type: application/octet-stream; name="data.bin"',
	'Content-Disposition: attachment; filename="data.bin"', 'Content-Transfer-Encoding: base64', '',
	base64_encode(str_repeat('attached bytes ', 40)));
$full = $join($head, $text, $attachment, array('--rw-b--', ''));
$long = strlen($full);

section('A message that reaches its end, and one cut before it');
check($is_whole($full, $long) && $is_whole($full, 0), 'all of it is whole, its length recorded or not');
$cut = $join($head, $text, $attachment, array(''));
check(!$is_whole($cut, $long) && !$is_whole($cut, 0), 'without its closing line it is not');

section('The closing words stand in its text');
$then_a_part = $join($head, $text, array('--rw-b--', 'more words'), $attachment, array(''));
check(!$is_whole($then_a_part, 0) && !$is_whole($then_a_part, $long), 'and a part begins after them: not whole');
check(!$is_whole($join($head, $text, array('--rw-b--', 'more words that the cut')), $long), 'and the copy is cut after them, shorter than the message was: not whole');
$begins_so = $join($head, $text, array('--rw-b--not the end', 'more words that the cut'));
check(!$is_whole($begins_so, 0) && !$is_whole($begins_so, $long), 'a line that only begins with them closes nothing');

section('What counts as sealed');
$sealed = new ReflectionMethod('InboundEmailMessage', 'isSealedBytes');
check($sealed->invoke(null, 'v1.aead.' . base64_encode(random_bytes(60))) === true, 'one line of base64 behind the prefix');
check($sealed->invoke(null, "v1.aead. is how this text file begins\r\nand it goes on in plain words") === false, 'not a text that begins with the prefix');
check($sealed->invoke(null, "Received: by mx.example.test\r\nSubject: v1.aead.x") === false, 'nor a message that names it');

harness_finish();
