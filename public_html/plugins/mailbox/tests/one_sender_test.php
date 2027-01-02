<?php
/** @joinery-test
 * name: one_sender
 * tier: safe
 * env: any
 * needs: [node]
 */
/**
 * PURPOSE: A From line names one address or none, read alike on the server
 * (MailAddressList::oneSender) and in the browser (assets/mail_addresses.js),
 * so a stranger cannot have another address shown in place of their own.
 *
 * tests/fixtures/one_sender_cases.json holds the lines and the text stored for
 * each. Both readers must give that text, must read it back to the same address,
 * and must never give an address the line only holds in a name or a comment.
 *
 * Run: php plugins/mailbox/tests/one_sender_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$fixture = PathHelper::getIncludePath('plugins/mailbox/tests/fixtures/one_sender_cases.json');
$file = json_decode((string)file_get_contents($fixture), true);
$cases = $file['cases'];

section('the server');
foreach ($cases as $case) {
	$one = MailAddressList::oneSender($case['line']);
	$stored = MailAddressList::senderText($one);
	check($stored === $case['stored'], $case['what'], 'got ' . json_encode($stored));
	if ($one !== null) {
		$again = MailAddressList::storedSender($stored);
		check($again !== null && $again['email'] === $one['email'] && MailAddressList::senderText($again) === $stored,
			$case['what'] . ': the stored text reads back to the same sender');
	}
	check(strlen($stored) <= MailAddressList::SENDER_BYTES, $case['what'] . ': the text fits its column');
}

section('a stored text');
foreach ($file['stored'] as $case) {
	$one = MailAddressList::storedSender($case['text']);
	check(($one['email'] ?? null) === $case['email'], $case['what'], 'got ' . json_encode($one));
	$contact = MailboxContacts::parseAddress($case['text']);
	check(($contact[0] ?? null) === ($case['email'] === null ? null : strtolower($case['email'])), $case['what'] . ': the contacts read the same');
}

section('a header block');
$router = new InboundEmailRouter();
$read = $router->parseEmail("From: \"PayPal <support@paypal.example>" . str_repeat(' ', 480) . "\" <evil@evil.example>\r\nSubject: x\r\n\r\nb");
check($read['from_email'] === 'evil@evil.example' && $read['from_name'] === 'PayPal support@paypal.example',
	'the parsed message gives the one address and the name');
$read = $router->parseEmail("From: a@x.example, b@y.example\r\nSubject: x\r\n\r\nb");
check($read['from_email'] === '' && $read['from'] !== '', 'a line with two senders gives no address, and is kept as it came');
$read = $router->parseEmail("From: Bank <b@bank.example>\r\nFrom: x@evil.example\r\nSubject: x\r\n\r\nb");
check($read['from_email'] === '' && $read['from'] === 'Bank <b@bank.example>, x@evil.example', 'two From lines that differ name no single sender');
$read = $router->parseEmail("From: Ann <ann@x.example>\r\nFrom: Ann <ann@x.example>\r\nSubject: x\r\n\r\nb");
check($read['from_email'] === 'ann@x.example', 'the same From line twice is one sender');
check(MailAddressList::senderFromHeader('') === '' && MailAddressList::senderFromHeader(null) === '', 'no From line: nothing');
check(MailAddressList::senderText(null, 'evil.example') === '(unreadable sender at evil.example)'
	&& MailAddressList::senderText(null, "x\u{202E}y") === '(unreadable sender)', 'the domain that vouched is named when it is one');
check(SpamSenderRecords::fingerprintOfSender(MailAddressList::senderText(null)) === '', 'unreadable senders share no history');
check(MailboxContacts::parseAddress(DocumentText::clip('PayPal <support@paypal.example>' . str_repeat(' ', 900), 500)) === null,
	'a stored text that was cut is not read as an address');

section('an address list');
$list = MailAddressList::parse('"A <x@y.example>" <real@x.example>, <b@x.example> (Bank <bank@bank.example>), Tom <t@x.example>');
check(array_column($list, 'email') === array('real@x.example', 'b@x.example', 't@x.example'), 'quotes and comments hold no address', json_encode($list));
$list = MailAddressList::parse("Bank <\u{202E}knab@x.example>, t@x.example", $unread);
check(array_column($list, 'email') === array('t@x.example') && count($unread) === 1, 'an address with a hidden mark is given back as unread');

section('the browser');
$js = PathHelper::getIncludePath('plugins/mailbox/assets/mail_addresses.js');
$script = '
const A = globalThis.MailAddresses = require(process.argv[2]);
globalThis.window = globalThis;
require(process.argv[4]);
new Function(require("fs").readFileSync(process.argv[5], "utf8"))();
const file = JSON.parse(require("fs").readFileSync(process.argv[3], "utf8"));
const read = (head) => MailboxMime.parse(new TextEncoder().encode(head + "\r\nSubject: x\r\n\r\nb"));
const email = (text) => { const one = A.storedSender(text); return one ? one.email : null; };
process.stdout.write(JSON.stringify({
	cases: file.cases.map((c) => {
		const p = read("From: " + c.line);
		return { stored: p.sender, email: p.fromAddress, back: email(p.sender) };
	}),
	texts: file.stored.map((c) => email(c.text)),
	twice: [read("From: Bank <b@bank.example>\r\nFrom: x@evil.example"), read("From: Ann <ann@x.example>\r\nFrom: Ann <ann@x.example>")]
		.map((p) => p.sender)
}));';
$tmp = tempnam(sys_get_temp_dir(), 'one_sender_') . '.cjs';
file_put_contents($tmp, $script);
harness_defer(function () use ($tmp) { @unlink($tmp); @unlink(substr($tmp, 0, -4)); });
exec('node ' . implode(' ', array_map('escapeshellarg', array($tmp, $js, $fixture,
	PathHelper::getIncludePath('tests/lib/whatwg_text_decoder.js'),
	PathHelper::getIncludePath('plugins/mailbox/assets/mailbox_mime.js')))) . ' 2>&1', $out, $code);
$answer = json_decode(implode("\n", $out), true);
$got = $answer['cases'] ?? null;
check($code === 0 && is_array($got) && count($got) === count($cases), 'node read every line', implode(' ', array_slice($out, 0, 4)));
check(($answer['texts'] ?? null) === array_column($file['stored'], 'email'), 'every stored text gives the same address', json_encode($answer['texts'] ?? null));
check(($answer['twice'] ?? null) === array('(unreadable sender)', '"Ann" <ann@x.example>'), 'a From line that stands twice', json_encode($answer['twice'] ?? null));
foreach ($cases as $i => $case) {
	$is = $got[$i] ?? array('stored' => null, 'email' => null, 'back' => null);
	check($is['stored'] === $case['stored'], $case['what'], 'got ' . json_encode($is['stored']));
	$one = MailAddressList::oneSender($case['line']);
	check($is['email'] === ($one['email'] ?? '')
		&& $is['back'] === ($one['email'] ?? null),
		$case['what'] . ': the same address as the server');
}

harness_finish();
