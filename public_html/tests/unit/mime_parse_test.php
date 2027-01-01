<?php
/** @joinery-test
 * name: mime_parse
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * MimeParse: any message is read, or refused, in little time and memory.
 *
 * A message comes from anybody. The mail library itself can be made to ask the
 * same place for ever, to copy a message thousands of times and to compare
 * every header name with every other. So MimeParse goes through the parts
 * itself. What is held here:
 *
 *  - honest shapes give these parts, with these numbers, names and bytes;
 *  - a border in the middle of a line is text, however the border is written;
 *  - each limit refuses what is over it and takes what is at it;
 *  - shapes that are costly for the library cost little time and memory;
 *  - a border that begins like another one, one that is wrong and one that is
 *    missing lose no text: it is read, or the message is refused;
 *  - a last part with no border after it is there, and marked as one that may
 *    be cut off;
 *  - DocumentText::toUtf8(), which the mail paths hand texts to, never throws
 *    on a charset PHP does not know.
 *
 * Run: php tests/run.php safe --filter=mime_parse
 *
 * @version 2.0 - the walk of MimeParse 2.0
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$top = "From: a@made-up.example\nSubject: x\nMIME-Version: 1.0\n";
$multi = function (string $type, string $body) use ($top): string {
	return $top . 'Content-Type: ' . $type . "\n\n" . $body;
};
/** The parts of a message, each as "number type [name] length". */
$parts = function (string $raw): array {
	$out = array();
	foreach (MimeParse::parseMessage($raw)->partIterator() as $part) {
		$out[] = $part->getMimeId() . ' ' . $part->getType() . ($part->getName() ? ' [' . $part->getName() . ']' : '')
			. ' ' . strlen((string)$part->getContents()) . (MimeParse::isCutOff($part) ? ' cut' : '');
	}
	return $out;
};
$same = function (string $raw, array $want, string $what) use ($parts): void {
	foreach (array('' => $raw, ', with CR LF' => str_replace("\n", "\r\n", $raw)) as $how => $text) {
		try {
			$got = $parts($text);
		} catch (Throwable $e) {
			$got = array(get_class($e) . ': ' . $e->getMessage());
		}
		check($got === $want, $what . $how, json_encode($got));
	}
};
$refused = function (string $raw): string {
	try {
		MimeParse::parseMessage($raw);
	} catch (MimeParseHazardException $e) {
		return $e->getMessage();
	}
	return '';
};
$file = "Content-Type: application/pdf; name=\"a.pdf\"\nContent-Disposition: attachment; filename=\"a.pdf\"\n"
	. "Content-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode(str_repeat("PDF\0\1", 700)), 76, "\n");

section('Honest messages');

$same("From: a@b.example\n\nhello\n", array('1 text/plain 6'), 'A message with no MIME lines is plain text');
$same($multi('multipart/mixed; boundary="b c"', "intro\n--b c\nContent-Type: text/plain\n\nhello\n--b c\n{$file}\n--b c--\nend\n"),
	array('0 multipart/mixed 0', '1 text/plain 5', '2 application/pdf [a.pdf] 3500'), 'A text and a file');
$same($multi('multipart/mixed; boundary=ab', "--ab\nContent-Type: multipart/alternative; boundary=abc\n\n--abc\nContent-Type: text/plain\n\n1\n"
	. "--abc\nContent-Type: text/html\n\n22\n--abc--\n--ab\n{$file}\n--ab--\n"),
	array('0 multipart/mixed 0', '1 multipart/alternative 0', '1.1 text/plain 1', '1.2 text/html 2', '2 application/pdf [a.pdf] 3500'),
	'A border that begins like another one');
$inner = "From: q@w.example\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=i\n\n--i\nContent-Type: text/plain\n\nx\n--i\n{$file}\n--i--\n";
$same($multi('multipart/mixed; boundary=o', "--o\nContent-Type: text/plain\n\nsee\n--o\nContent-Type: message/rfc822\n\n$inner\n--o--\n"),
	array('0 multipart/mixed 0', '1 text/plain 3', '2 message/rfc822 ' . strlen($inner), '2.0 multipart/mixed 0', '2.1 text/plain 1',
		'2.2 application/pdf [a.pdf] 3500'), 'A message inside a message');
$same($multi('multipart/digest; boundary=b', "--b\n\nFrom: a@b.example\n\none\n--b\n\nFrom: a@b.example\n\ntwo\n--b--\n"),
	array('0 multipart/digest 0', '1 message/rfc822 22', '1.1 text/plain 3', '2 message/rfc822 22', '2.1 text/plain 3'), 'A digest');
$same($multi("multipart/mixed;\n\tboundary=\"b\"", "--b\nContent-Type: application/pdf\nContent-Disposition: attachment;\n"
	. " filename*0*=utf-8''r%C3%A9;\n filename*1=sum.pdf\n\nx\n--b--\n"),
	array('0 multipart/mixed 0', "1 application/pdf [r\xC3\xA9sum.pdf] 1"), 'Folded lines, and a name in pieces');
$same($multi('multipart/mixed; boundary=b', "--b\nContent-Type: text/plain\nContent-Transfer-Encoding: quoted-printable\n\na=3Db=\nc\n--b--\n"),
	array('0 multipart/mixed 0', '1 text/plain 4'), 'A quoted-printable text');
$twice = MimeParse::parseMessage($top . "\nhello");
check(MimeParse::parseMessage($top . "\nhello") === $twice && MimeParse::parseMessage($top . "\nhellO") !== $twice,
	'The same message asked for again is the same tree, another is not');

section('Read more kindly than the library does');

$same($multi('multipart/mixed; boundary=b', "--b\n\nhello there\n\nsecond\n--b\n{$file}\n--b--\n"),
	array('0 multipart/mixed 0', '1 text/plain 19', '2 application/pdf [a.pdf] 3500'), 'A part with no header lines keeps all its text');
$same($multi('multipart/mixed; boundary=b', "--b \nContent-Type: text/plain\n\nhello\n--b\t\n{$file}\n--b-- \n"),
	array('0 multipart/mixed 0', '1 text/plain 5', '2 application/pdf [a.pdf] 3500'), 'Blanks after a border are nothing');
$same($multi('multipart/mixed; boundary=b', "--b\nContent-Type: text/plain\n\nhello\n--b\n{$file}"),
	array('0 multipart/mixed 0', '1 text/plain 5', '2 application/pdf [a.pdf] 3500 cut'), 'A last part with no border after it is there, and marked');
$same($multi('multipart/mixed; boundary=b', "--b\nContent-Type: text/plain\n\nhello\n--b\n{$file}\n--b"),
	array('0 multipart/mixed 0', '1 text/plain 5', '2 application/pdf [a.pdf] 3500'), 'A border at the very end closes the part before it');
$same($multi('multipart/mixed; boundary=o', "--o\nContent-Type: multipart/mixed; boundary=i\n\n--i\n{$file}\n--o\nContent-Type: text/plain\n\nlast\n"),
	array('0 multipart/mixed 0', '1 multipart/mixed 0', '1.1 application/pdf [a.pdf] 3500', '2 text/plain 5 cut'),
	'Only the part at the end of the message is marked');
$same($multi('multipart/mixed; boundary=o', "--o\nContent-Type: message/rfc822\n\nMIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=i\n\n--i\nContent-Type: text/plain\n\nx\n"),
	array('0 multipart/mixed 0', '1 message/rfc822 ' . strlen("MIME-Version: 1.0\nContent-Type: multipart/mixed; boundary=i\n\n--i\nContent-Type: text/plain\n\nx\n") . ' cut',
		'1.0 multipart/mixed 0 cut', '1.1 text/plain 2 cut'), 'and what stands inside it');
foreach (array(8190, 8191, 8192, 8193, 8194) as $at) {
	$long = $top . 'X-Long: ';
	$long = str_replace("\n", "\r\n", $long);
	$long .= str_repeat('y', $at - 1 - strlen($long)) . "\r\n" . "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nhello\r\n--b--\r\n";
	check($parts($long) === array('0 multipart/mixed 0', '1 text/plain 5'), 'A line end at byte ' . $at . ' ends no header block', json_encode($parts($long)));
}
foreach (array(10 => 10, 600 => 600, 5000 => 5000) as $kb => $size) {
	$bytes = random_bytes($size * 1024);
	$message = $top . "Content-Type: application/octet-stream\nContent-Transfer-Encoding: x-uuencode\n\nbegin 644 x.bin\n" . convert_uuencode($bytes) . "end\n";
	check((string)MimeParse::parseMessage($message)->getContents() === $bytes, 'A uuencoded file of ' . $kb . ' KB comes out whole');
}

section('A border in the middle of a line is text');

foreach (array('boundary=abc', "boundary*=us-ascii''abc", 'boundary*0=ab; boundary*1=c', 'boundary="a\\bc"', 'boundary="=?us-ascii?Q?abc?="',
		'boundary(x)=abc', 'boundary=(x)abc') as $written) {
	$same($multi('multipart/mixed; ' . $written, "--abc\nContent-Type: text/plain\n\nword --abc word\n--abc--\n"),
		array('0 multipart/mixed 0', '1 text/plain 15'), 'Written ' . $written);
}
foreach (array('boundary=abc/def', 'boundary=abc,', "boundary=\"abc\0\"", "boundary=\"ab\n c\"") as $written) {
	foreach (array('abc', 'abc/def', 'abc,', "abc\0", 'ab c') as $border) {
		$raw = $multi('multipart/mixed; ' . $written, "--$border\nContent-Type: text/plain\n\nword --$border word\n--$border--\n");
		$why = $refused($raw);
		$got = $why === '' ? $parts($raw) : array();
		check(count($got) === 2 || $why === 'none of its borders is in it', 'Written ' . json_encode($written) . ', used as ' . json_encode($border) . ': it is read, or refused for want of its border', json_encode(array($why, $got)));
	}
}

section('Nothing is left out silently');

foreach (array('b-alt', 'b-', 'b--alt', 'b2') as $alt) {
	$same($multi('multipart/mixed; boundary=b', "--b\nContent-Type: multipart/alternative; boundary=\"$alt\"\n\n--$alt\nContent-Type: text/plain\n\nhello\n--$alt--\n\n--b\n{$file}\n--b--\n"),
		array('0 multipart/mixed 0', '1 multipart/alternative 0', '1.1 text/plain 5', '2 application/pdf [a.pdf] 3500'), "A border $alt inside one of b");
}
$same($multi('multipart/mixed; boundary=b', "--b\n\nhello\n--b--more\n--b --\nend\n--b--\nafter it\n"),
	array('0 multipart/mixed 0', '1 text/plain ' . strlen("hello\n--b--more\n--b --\nend")), 'A line that only begins with the closing line is text');
foreach (array('multipart/mixed; boundary=c', 'multipart/mixed') as $type) {
	$why = 'none of its borders is in it';
	check($refused($multi($type, "--b\n\nhello\n--b--\n")) === $why, "$type round parts with the border b is refused", $refused($multi($type, "--b\n\nhello\n--b--\n")));
	check($refused($multi('multipart/mixed; boundary=b', "--b\nContent-Type: $type\n\nhello\n--b--\n")) === $why, 'also inside another');
	check($refused($multi($type, " \n\n")) === '', 'with nothing in it, it is empty');
}
check($refused($multi('multipart/mixed; boundary=b', "hello\n--b--\n")) === 'there is text in it, but no part', 'Text before a closing line, and no part');
check($refused($multi('multipart/mixed; boundary=b', "--b--\n")) === '', 'only a closing line: it is empty');

section('The limits');

$many = function (int $n) use ($multi): string {
	return $multi('multipart/mixed; boundary=b', str_repeat("--b\n\nx\n", $n - 1) . "--b--\n");
};
check($refused($many(1000)) === '', 'A thousand parts are read');
check(strpos($refused($many(1001)), 'more than 1000 parts') !== false, 'One more is refused', $refused($many(1001)));
check(strpos($refused($many(1001)), 'more than 1000 parts') !== false, 'and refused again when it is asked for again');
$inside = function (int $n) use ($top): string {
	return $top . str_repeat("Content-Type: message/rfc822\n\nMIME-Version: 1.0\n", $n) . "\nx";
};
check($refused($inside(50)) === '', 'Fifty messages in one another are read');
check(strpos($refused($inside(51)), 'more than 50 deep') !== false, 'One more is refused', $refused($inside(51)));
foreach (array('Content-Type: text/plain; (((', 'Content-Transfer-Encoding: (((', 'Content-Disposition: attachment; (((', 'Content-Description: (((',
		'Content-ID: (((') as $line) {
	$got = $parts($multi('multipart/mixed; boundary=b', "--b\n$line\n\nhello\n--b--\n"));
	check(count($got) === 2 && substr($got[1], -2) === ' 5', 'A bracket that never closes: ' . $line, json_encode($got));
}
$lines = MimeParse::headerLines("to : a@b.example,\r\n\tc@d.example\r\nX: y\r\nFrom: z\r\nFrom: second\r\n\r\nSubject: in the text", array('From', 'To', 'Subject'));
check($lines === array('to' => 'a@b.example, c@d.example', 'from' => 'z'), 'headerLines() gives the first line of each name, unfolded', json_encode($lines));
check(strlen(MimeParse::headerLines('To: ' . str_repeat('"a" ', 100000), array('To'))['to']) <= 8192, 'and at most 8 KB of it');
$sayings = function (int $n, string $line) use ($multi): string { return $multi('multipart/mixed; boundary=b', str_repeat("--b\n$line\n\nx\n", $n) . "--b--\n"); };
$long = 'Content-Description: ' . str_repeat('y', 8000);
check($refused($sayings(120, $long)) === '' && strpos($refused($sayings(140, $long)), 'describe themselves in more than') !== false, 'A million bytes of describing lines are read, more are refused');
$told = 'Content-Type: text/plain';
for ($i = 0; $i < 200; $i++) { $told .= "; p$i=1"; }
$read = count(MimeParse::parseMessage($top . $told . "\n\nx")->getAllContentTypeParameters());
check($read > 40 && $read <= 60, 'Sixty fields of one line are read', (string)$read);
$false = function (int $n) use ($multi): string { return $multi('multipart/mixed; boundary=b', "--b\n\n" . str_repeat("--bb\n", $n) . "--b--\n"); };
check($refused($false(100000)) === '' && strpos($refused($false(100001)), 'too many lines like its border') !== false, 'A hundred thousand lines like the border are read, one more is refused');
$round = function (int $n, string $type) use ($top): string { return $top . str_repeat("Content-Type: $type\n\nMIME-Version: 1.0\n", $n) . "\n" . str_repeat(str_repeat('x', 63) . "\n", 163840); };
check($refused($round(3, 'message/rfc822')) === '' && strpos($refused($round(6, 'message/rfc822')), 'the same text too many times') !== false,
	'Four messages round 10 MB are read, six are refused');
$nest = '';
for ($i = 1; $i <= 20; $i++) { $nest .= "--n\nContent-Type: multipart/mixed; boundary=n$i\n\n" . ($i < 20 ? '' : '') ; $nest = str_replace("--n\nContent-Type: multipart/mixed; boundary=n$i", '--n' . ($i - 1) . "\nContent-Type: multipart/mixed; boundary=n$i", $nest); }
$nest = $multi('multipart/mixed; boundary=n0', $nest . "--n20\n\n" . str_repeat(str_repeat('x', 63) . "\n", 163840));
check(strpos($refused($nest), 'too many of its parts stand round one another') !== false, 'Twenty multiparts round 10 MB are refused', $refused($nest));

section('Costly shapes');

$text = function (float $mb): string {
	return str_repeat(str_repeat('x', 62) . "\r\n", (int)($mb * 16384));
};
$fields = function (int $n): string {
	$out = '';
	for ($i = 0; $i < $n; $i++) { $out .= ';' . base_convert((string)($i + 36), 10, 36) . '=1'; }
	return $out;
};
$names = function (int $n): string {
	$out = '';
	for ($i = 0; $i < $n; $i++) { $out .= sprintf("xh%07d: b\n", $i); }
	return $out;
};
foreach (array(
	'5,000 messages in one another' => $top . str_repeat("Content-Type: message/rfc822\n\n", 5000) . 'x',
	'20 messages in one another round 4 MB' => $top . str_repeat("Content-Type: message/rfc822\n\nMIME-Version: 1.0\n", 20) . "\n" . $text(4),
	'5,000 lines that name a border, and 2 MB' => $multi('multipart/mixed; boundary=b', str_repeat("x boundary=q x\n", 5000) . $text(2)),
	'24,000 parts' => $many(24000),
	'900 pairs of borders, and 3 MB' => $multi('multipart/mixed; boundary=b', str_repeat("--b\n", 900) . "\n" . $text(3) . "--b--\n"),
	'20,000 header names' => $top . $names(20000) . "\nx",
	'one line of 9,500 fields' => $top . 'Content-Type: text/plain' . $fields(9500) . "\n\nx",
	'500 parts with 100 fields each' => $multi('multipart/mixed; boundary=b', str_repeat("--b\nContent-Type: text/plain" . $fields(100) . "\n\ny\n", 500) . "--b--\n"),
	'a To line of 64 KB of quoted words' => $top . 'To: ' . str_repeat('"a" ', 16384) . "\n\nx",
	'900 multiparts, then 5 MB of dashes' => $multi('multipart/mixed; boundary=out', str_repeat("--out\nContent-Type: multipart/mixed; boundary=in\n\nq\n", 900)
		. "--out\n\n" . str_repeat(str_repeat('-', 76) . "\n", 68000) . "--out--\n"),
	'900 parts with no empty line, and 5 MB' => $multi('multipart/mixed; boundary=b', str_repeat("--b\na: b\n", 900) . $text(5) . "--b--\n"),
	'200,000 lines that begin like the border' => $multi('multipart/mixed; boundary=b', "--b\n\n" . str_repeat("--bb\n", 200000) . "--b--\n"),
) as $what => $raw) {
	gc_collect_cycles();
	memory_reset_peak_usage();
	$before = memory_get_usage();
	$began = microtime(true);
	$said = $refused($raw);
	$took = microtime(true) - $began;
	$grew = (memory_get_peak_usage() - $before) / 1048576;
	check($took < 2 && $grew < 8 + 5 * strlen($raw) / 1048576, 'Costs little: ' . $what,
		sprintf('%.2f s, %.0f MB for %.1f MB, %s', $took, $grew, strlen($raw) / 1048576, $said ?: 'read'));
}

section('toUtf8 survives every charset a sender can declare');

foreach (array('KS_C_5601-1987', 'WINDOWS-1256', 'WINDOWS-1257', 'ISO_8859-1',
		'TIS-620', 'WINDOWS-874', 'CHARSET=US-ASCII', 'unknown-8bit', '') as $charset) {
	$threw = false;
	$out = null;
	try {
		$out = DocumentText::toUtf8("caf\xe9 test", $charset);
	} catch (Throwable $e) {
		$threw = true;
	}
	check(!$threw && is_string($out) && $out !== '' && mb_check_encoding($out, 'UTF-8'),
		'Declared charset "' . ($charset === '' ? '(none)' : $charset) . '" converts without throwing');
}

harness_finish();
?>
