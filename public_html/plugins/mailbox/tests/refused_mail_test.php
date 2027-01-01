<?php
/** @joinery-test
 * name: refused_mail
 * tier: test-db
 * env: dev-only
 * needs: []
 * slow: true
 * covers: [public_html/includes/MimeParse.php, public_html/includes/MimeSniffer.php, public_html/plugins/mailbox/includes/InboundEmailRouter.php, public_html/plugins/mailbox/includes/InlineParts.php, public_html/plugins/mailbox/includes/DeliverabilityReportIngest.php, public_html/plugins/mailbox/utils/inbound_email_handler.php]
 */
/**
 * A message MimeParse refuses is stored all the same.
 *
 * A message made of more parts than any honest one is not taken apart. At each
 * of the three protection levels it is stored once, with the text that can be
 * found at little cost, and with itself as its one attachment, byte for byte. What is
 * read later out of stored originals never fills a listed attachment from it. Also
 * here: what one message may cost the header reader, the plain splitter and the
 * deliverability report reader, and what a body full of picture references may cost on the
 * whole way in, on the settings the program Postfix starts has.
 *
 * Run: php tests/run.php test-db --filter=refused_mail
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// The child of this test: one costly message, read with 256 MB.
if (($argv[1] ?? '') === 'child') {
	ini_set('memory_limit', '256M');
	$top = "From: a@b.example\r\nTo: c@d.example\r\nSubject: costly\r\nMessage-ID: <costly@b.example>\r\n";
	$text = function (string $line, int $mb): string { return str_repeat($line, (int)($mb * 1048576 / strlen($line))); };
	$raw = array(
		'header lines'    => function () use ($top, $text) { return $top . $text("X-A: b\r\n", 24) . "\r\nhello"; },
		'one header line' => function () use ($top, $text) { return $top . 'X-Long: ' . $text('abc ', 24) . "\r\n\r\nhello"; },
		'borders'         => function () use ($top, $text) { return $top . "Content-Type: multipart/mixed; boundary=b\r\n\r\n" . $text("--b\r\n", 24) . "--b--\r\n"; },
		'part headers'    => function () use ($top, $text) { return $top . "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\n" . $text("X-A: b\r\n", 24) . "\r\nhello\r\n--b--\r\n"; },
		'nested borders'  => function () use ($top, $text) { return $top . "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
			. $text("--b\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n", 24) . "--b--\r\n"; },
		'pieces in pieces' => function () use ($top, $text) { return $top . "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
			. $text("--b\r\nContent-Type: multipart/mixed; boundary=c\r\n\r\n" . str_repeat("--c\r\nContent-Type: a/b\r\n\r\nx\r\n", 900), 24) . "--b--\r\n"; },
	)[$argv[2]]();
	$router = new InboundEmailRouter();
	$began = microtime(true);
	$parsed = $router->parseEmail($raw);
	$router->extractBodies($raw, $parsed);
	(new ReflectionMethod('InboundEmailRouter', 'extractBodiesLegacy'))->invoke($router, $raw, $parsed);
	printf('read %.2f %s', microtime(true) - $began, $parsed['subject'] ?? '');
	exit(0);
}

harness_test_mode();

// The other child: one costly message on its whole way in, with the settings of utils/inbound_email_handler.php.
if (($argv[1] ?? '') === 'store') {
	ini_set('pcre.jit', '0');
	ini_set('memory_limit', '512M');
	$line = array(
		'one picture shown again and again' => function (int $i): string { return '<p><img src="cid:a@b"><a href="http://x.example/">' . "\u{e9}</a></p>\r\n"; },
		'bare references' => function (int $i): string { return str_repeat('cid:a', 15) . "\r\n"; },
		'pictures all different' => function (int $i): string { return "<img src=cid:$i>\r\n"; },
	)[$argv[2]];
	$body = '';
	for ($i = 0; strlen($body) < 24 * 1048576; $i++) { $body .= $line($i); }
	$raw = "From: a@b.example\r\nTo: {$argv[3]}\r\nSubject: costly\r\nMessage-ID: <{$argv[4]}>\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n" . $body;
	unset($body);
	$began = microtime(true);
	$exit = (new InboundEmailRouter())->processEmail($raw, $argv[3]);
	printf("exit %d in %.1f s with %d MB\n", $exit, microtime(true) - $began, memory_get_peak_usage(true) >> 20);
	exit(0);
}
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(__DIR__ . '/lib/fortress_fixture.php');

if (!extension_loaded('sodium')) {
	harness_skip('sodium extension unavailable');
	harness_finish();
}
if (!vault_ensure_session()) { // the unlock window of the Private case hangs on one
	harness_skip('could not start a CLI session');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$router = new InboundEmailRouter();
$box = new SealedBox();

/** A message of $n parts after its text. */
$message = function (string $to, string $id, int $n): string {
	$raw = "From: Sender <sender@elsewhere.example>\r\nTo: $to\r\nSubject: Many parts\r\nMessage-ID: <$id>\r\nMIME-Version: 1.0\r\n"
		. "Content-Type: multipart/mixed; boundary=\"bb\"\r\n\r\n--bb\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nThe zebracorn text.\r\n";
	for ($i = 0; $i < $n; $i++) {
		$raw .= "--bb\r\nContent-Type: application/octet-stream; name=\"f$i.bin\"\r\nContent-Disposition: attachment\r\n\r\nfile $i of $id\r\n";
	}
	return $raw . "--bb--\r\n";
};
$rows_of = function (int $alias_id, string $id) use ($db): array {
	$q = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ? AND iem_message_id_header = ?');
	$q->execute(array($alias_id, "<$id>"));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};

section('Costly mail of 24 MB, read with 256 MB');
foreach (array('header lines', 'one header line', 'borders', 'part headers', 'nested borders', 'pieces in pieces') as $shape) {
	$said = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg($shape) . ' 2>&1');
	check(preg_match('/read ([0-9.]+) costly/', $said, $m) === 1 && (float)$m[1] < 6, "$shape: header, texts and plain splitter", substr($said, -300));
}

$split = function (int $before) use ($router): string {
	$piece = "--c\r\nContent-Type: a/b\r\n\r\nx\r\n";
	$group = "--b\r\nContent-Type: multipart/mixed; boundary=c\r\n\r\n";
	return (new ReflectionMethod('InboundEmailRouter', 'extractBodiesLegacy'))->invoke($router, "Subject: x\r\n\r\n" . $group . str_repeat($piece, 400)
		. $group . str_repeat($piece, $before) . "--c\r\nContent-Type: text/plain\r\n\r\nfound\r\n--b--\r\n", array('headers' => array('content-type' => 'multipart/mixed; boundary=b')))['plain'];
};
check($split(100) === 'found' && $split(700) === '', 'the plain splitter reads a thousand pieces of a message, all levels together', json_encode(array($split(100), $split(700))));

// First: once sealed mail was opened, this process may store no plain one.
section('A message of 250 files, and one of 251');
$fx = fortress_fixture('Many');
$fx['domain']->set_security_level(InboundEmailDomain::LEVEL_STANDARD);
$fx['domain']->save();
$files = $db->prepare('SELECT ima_mime_part FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ? AND ima_fil_file_id IS NOT NULL');
$types = $db->prepare('SELECT f.fil_type FROM ima_inbound_message_attachments JOIN fil_files f ON f.fil_file_id = ima_fil_file_id WHERE ima_iem_inbound_email_message_id = ?');
foreach (array(250 => 250, 251 => 1) as $n => $want) {
	$id = "many$n-" . bin2hex(random_bytes(6)) . '@elsewhere.example';
	$log = harness_scratch_dir() . "/many$n.log";
	$old_log = ini_set('error_log', $log);
	$began = microtime(true);
	$exit = (new InboundEmailRouter())->processEmail($message($fx['address'], $id, $n), $fx['address']);
	$took = microtime(true) - $began;
	ini_set('error_log', (string)$old_log);
	check(strpos((string)@file_get_contents($log), 'could not be asked') === false, 'nothing is logged of a type that was not asked', substr((string)@file_get_contents($log), 0, 200));
	$rows = $rows_of((int)$fx['alias']->key, $id);
	$files->execute(array($rows[0]['iem_inbound_email_message_id'] ?? 0));
	$got = $files->fetchAll(PDO::FETCH_COLUMN);
	check($exit === 0 && count($got) === $want && $took < 10, $want === 1 ? '251 are kept as one: the message itself' : '250 are stored, each as a file of its own',
		sprintf('exit %d, %d files, %.1f s', $exit, count($got), $took));
	$types->execute(array($rows[0]['iem_inbound_email_message_id'] ?? 0));
	$known = count(array_keys($types->fetchAll(PDO::FETCH_COLUMN), 'text/plain', true));
	if ($want > 1) { check($known === 50, 'the type of the first fifty is asked', (string)$known); }
	printf("    %.1f s\n", $took);
}
check($got === array(InboundEmailRouter::WHOLE_MESSAGE_PART) && MimeSniffer::$may_ask === null, 'the next message asks again');

section('A body of 24 MB full of picture references, on its whole way in');
$handler = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/utils/inbound_email_handler.php'));
check(strpos($handler, "\nini_set('pcre.jit', '0');") !== false && strpos($handler, "\nini_set('memory_limit', '512M');") !== false,
	'the program Postfix starts has the two settings these are read with');
$running = array();
foreach (array('one picture shown again and again', 'bare references', 'pictures all different') as $shape) {
	$id = 'cid-' . bin2hex(random_bytes(6)) . '@elsewhere.example';
	$pipes = array();
	$running[$shape] = array($id, proc_open(array(PHP_BINARY, __FILE__, 'store', $shape, $fx['address'], $id), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes), $pipes[1]);
}
foreach ($running as $shape => list($id, $process, $out)) {
	stream_set_timeout($out, 60);
	$said = (string)stream_get_contents($out);
	proc_terminate($process, 9);
	proc_close($process);
	check(preg_match('/^exit 0 in ([0-9.]+) s/', $said, $m) === 1 && (float)$m[1] < 30 && count($rows_of((int)$fx['alias']->key, $id)) === 1, "$shape: it is stored, in a short time", $said);
	echo '    ', strtok($said, "\n"), "\n"; // the harness's own words about a child that is no test come after it
}

section('Borders that are like one another, wrong, or not named');
$store = function (string $type, string $body) use ($fx, $rows_of): array {
	$id = 'border-' . bin2hex(random_bytes(6)) . '@elsewhere.example';
	$raw = "From: s@elsewhere.example\r\nTo: {$fx['address']}\r\nSubject: border\r\nMessage-ID: <$id>\r\nMIME-Version: 1.0\r\nContent-Type: $type\r\n\r\n$body";
	(new InboundEmailRouter())->processEmail($raw, $fx['address']);
	$row = $rows_of((int)$fx['alias']->key, $id)[0] ?? array();
	$list = array();
	foreach (new MultiInboundMessageAttachment(array('message_id' => (int)($row['iem_inbound_email_message_id'] ?? 0))) as $att) {
		$list[(string)$att->get('ima_filename')] = (string)(new File((int)$att->get('ima_fil_file_id'), TRUE))->read_bytes('original');
	}
	return array((string)($row['iem_body_plain'] ?? ''), $list, $raw);
};
$inner = function (string $outer, string $alt): string {
	return "--$outer\r\nContent-Type: multipart/alternative; boundary=\"$alt\"\r\n\r\n--$alt\r\nContent-Type: text/plain\r\n\r\nThe zebracorn text.\r\n--$alt--\r\n"
		. "--$outer\r\nContent-Type: application/octet-stream; name=\"f.bin\"\r\n\r\nthe file\r\n--$outer--\r\n";
};
foreach (array('X-alt', 'X-', 'X--alt', 'Xalt') as $alt) {
	list($text, $list) = $store('multipart/mixed; boundary="X"', $inner('X', $alt));
	check(trim($text) === 'The zebracorn text.' && array_map('trim', $list) === array('f.bin' => 'the file'), "$alt inside X: text and file are there", json_encode(array($text, $list)));
}
foreach (array('multipart/mixed; boundary="Y"' => 'a border that is not in it', 'multipart/mixed' => 'no border named') as $type => $what) {
	list($text, $list, $raw) = $store($type, $inner('X', 'X-alt'));
	check(strpos($text, 'The zebracorn text.') !== false && $list === array(InboundEmailRouter::WHOLE_MESSAGE_NAME => $raw), "$what: the text can be read, and the message is kept whole", json_encode(array($text, array_keys($list))));
}

foreach (array('Standard' => InboundEmailDomain::LEVEL_STANDARD, 'Private' => InboundEmailDomain::LEVEL_PRIVATE,
		'Fortress' => InboundEmailDomain::LEVEL_FORTRESS) as $level => $word) {
	section("A message of 1,100 parts at $level");
	$fx = fortress_fixture($level);
	$alias_id = (int)$fx['alias']->key;
	$kp = null;
	if ($level !== 'Fortress') {
		if ($level === 'Private') { $kp = vault_fixture_server_vault($fx['owner_id']); }
		$fx['domain']->set_security_level($word);
		$fx['domain']->save();
	}
	$id = 'refused-' . bin2hex(random_bytes(6)) . '@elsewhere.example';
	$raw = $message($fx['address'], $id, 1100);
	$began = microtime(true);
	$exit = (new InboundEmailRouter())->processEmail($raw, $fx['address']);
	$took = microtime(true) - $began;
	$rows = $rows_of($alias_id, $id);
	check($exit === 0 && count($rows) === 1, 'is taken and stored once', "exit $exit, " . count($rows) . ' rows');
	check($took < 3, 'in little time', sprintf('%.2f s', $took));
	if (!$rows) { continue; }
	$row = $rows[0];
	$mid = (int)$row['iem_inbound_email_message_id'];
	check((bool)$row['iem_content_sealed'] === ($level !== 'Standard'), 'with the sealing of its level');

	// Opened the way its owner's side opens it: the browser for Fortress, the unlock window for Private.
	$dek = null;
	if ($level === 'Fortress') {
		$dek = fortress_open_dek($fx, (string)$row['iem_sealed_key']);
		$text = fortress_open_field($fx, (string)$row['iem_body_plain'], $dek, 'mail:' . $mid . ':iem_body_plain');
	} else {
		if ($level === 'Private') { vault_fixture_open_window($fx['owner_id'], $kp['secret']); }
		$text = (string)(new InboundEmailMessage($mid, TRUE))->get('iem_body_plain');
	}
	check(strpos($text, 'The zebracorn text.') !== false, 'its text is there', substr($text, 0, 200));
	$list = iterator_to_array(new MultiInboundMessageAttachment(array('message_id' => $mid)), false);
	check(count($list) === 1, 'it has one attachment', count($list) . ' rows');
	if (count($list) !== 1) { continue; }
	$part = (string)$list[0]->get('ima_mime_part');
	check($part === InboundEmailRouter::WHOLE_MESSAGE_PART && (string)$list[0]->get('ima_filename') === ($level === 'Fortress' ? '' : InboundEmailRouter::WHOLE_MESSAGE_NAME),
		'the message itself', $part . ' ' . $list[0]->get('ima_filename'));
	$bytes = (string)(new File((int)$list[0]->get('ima_fil_file_id'), TRUE))->read_bytes('original');
	if ($level === 'Fortress') {
		$bytes = fortress_open_field($fx, $bytes, $dek, InboundEmailMessage::attachmentAd($mid, $part));
	} elseif ($level === 'Private') {
		check(strpos($bytes, 'zebracorn') === false, 'sealed in its file');
		$bytes = MailboxVaultHooks::openAttachment($bytes, new File((int)$list[0]->get('ima_fil_file_id'), TRUE));
	}
	check($bytes === $raw, 'and that is the message, byte for byte', strlen((string)$bytes) . ' of ' . strlen($raw) . ' bytes');
	(new InboundEmailRouter())->processEmail($raw, $fx['address']);
	check(count($rows_of($alias_id, $id)) === 1, 'sent again, it is not stored again');
	if ($level === 'Private') { VaultUnlock::lockAll($fx['owner_id']); }
}

harness_finish();
