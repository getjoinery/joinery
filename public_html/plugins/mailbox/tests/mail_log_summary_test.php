<?php
/** @joinery-test
 * name: mail_log_summary
 * tier: safe
 * env: any
 * needs: []
 * covers: [../maintenance_scripts/sysadmin_tools/mail_log_summary.php]
 */

/**
 * What the mail_log_summary agent word compiles from the Postfix journal
 * (maintenance_scripts/sysadmin_tools/mail_log_summary.php,
 * specs/mailbox_diagnosis_words.md WP3), driven with a fixture journal: every
 * counting rule, and that nothing a remote server or Postfix wrote — no IP,
 * hostname, local part, Message-ID or queue id — reaches the answer.
 *
 * @version 1.7 - problems and queue: a fixture line per reason, a subject only when the configuration holds it, the queue as numbers (mail_log_summary.php 1.6.0)
 * @version 1.6 - mail handed over by SMTP on loopback is numbers only; mail_log_from
 * @version 1.5 - own_mail: system accounts' mail by outcome with a role word, the site's and other accounts' as counts (mail_log_summary.php 1.4.0)
 * @version 1.4 - the site's mail domains come from a web-user run, read as checked data (mail_log_summary.php 1.3.0)
 * @version 1.3 - a blocklist refusal's matched word and client_domain; a hostile greeting
 * @version 1.2 - a mailbox pulled over IMAP is not one of the site's domains
 * @version 1.1 - covers_from from the journal's first entry; expired; a forwarding subdomain is the site's
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$script = PathHelper::getBasePath() . '/maintenance_scripts/sysadmin_tools/mail_log_summary.php';
if (!is_file($script)) {
	$script = dirname(PathHelper::getIncludePath('includes/PathHelper.php'), 3) . '/maintenance_scripts/sysadmin_tools/mail_log_summary.php';
}
define('MLS_FUNCTIONS_ONLY', true);
require($script);

$now = 1764500000;                 // the window's end
$t = function (int $minutes_ago) use ($now) { return (string)(($now - $minutes_ago * 60) * 1000000); };
$entries = array();
$e = function (int $ago, string $ident, string $msg, string $pid = '100') use (&$entries, $t) {
	$entries[] = array('__REALTIME_TIMESTAMP' => $t($ago), 'SYSLOG_IDENTIFIER' => $ident, '_PID' => $pid, 'MESSAGE' => $msg);
};
$hosted = array('home.example.org', 'fwd.home.example.org');

// Oldest first. 1500 min ago: before the 24 h window, inside the 6 h lookback.
$e(1500, 'postfix/smtpd', 'connect from mail-a.google.com[209.85.0.10]', '201');
$e(1500, 'postfix/smtpd', 'AAA111: client=mail-a.google.com[209.85.0.10]', '201');
$e(1500, 'postfix/cleanup', 'AAA111: message-id=<secret-msgid-1@mail.gmail.com>', '300');
$e(1500, 'postfix/qmgr', 'AAA111: from=<alice.secret@gmail.com>, size=4321, nrcpt=1 (queue active)', '400');
$e(1500, 'postfix/pipe', 'AAA111: to=<bob.secret@home.example.org>, relay=joinery, delay=1, delays=0.1/0/0/0.9, dsn=4.3.0, status=deferred (temporary failure)', '500');
$e(1499, 'postfix/smtpd', 'disconnect from mail-a.google.com[209.85.0.10] ehlo=1 quit=1 commands=2', '201');
// ...delivered on retry inside the window: one delivered, its client= line before the window.
$e(600, 'postfix/pipe', 'AAA111: to=<bob.secret@home.example.org>, relay=joinery, delay=54000, delays=0/0/0/1, dsn=2.0.0, status=sent (delivered via joinery service)', '501');
$e(600, 'postfix/qmgr', 'AAA111: removed', '400');

// A three-recipient message, one recipient still deferred at the end.
$e(500, 'postfix/smtpd', 'connect from out.example.net[198.51.100.7]', '202');
$e(500, 'postfix/smtpd', 'BBB222: client=out.example.net[198.51.100.7]', '202');
$e(500, 'postfix/qmgr', 'BBB222: from=<carol@Example.NET>, size=100, nrcpt=3 (queue active)', '400');
$e(499, 'postfix/pipe', 'BBB222: to=<r1@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=2.0.0, status=sent (delivered via joinery service)', '502');
$e(499, 'postfix/pipe', 'BBB222: to=<r2@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=2.0.0, status=sent (delivered via joinery service)', '503');
$e(499, 'postfix/pipe', 'BBB222: to=<r3@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=4.3.0, status=deferred (temporary failure)', '504');
$e(499, 'postfix/smtpd', 'disconnect from out.example.net[198.51.100.7]', '202');

// A reused short queue id: the old CCC333 was loopback (rspamd-like), removed; then a real one.
$e(400, 'postfix/smtpd', 'connect from localhost[127.0.0.1]', '203');
$e(400, 'postfix/smtpd', 'CCC333: client=localhost[127.0.0.1]', '203');
$e(400, 'postfix/qmgr', 'CCC333: from=<health@home.example.org>, size=10, nrcpt=1 (queue active)', '400');
$e(400, 'postfix/pipe', 'CCC333: to=<check@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=2.0.0, status=sent (delivered via joinery service)', '505');
$e(400, 'postfix/qmgr', 'CCC333: removed', '400');
$e(300, 'postfix/smtpd', 'connect from mx.example.com[2001:db8::25]', '204');
$e(300, 'postfix/smtpd', 'CCC333: client=mx.example.com[2001:db8::25]', '204');
$e(300, 'postfix/qmgr', 'CCC333: from=<>, size=10, nrcpt=1 (queue active)', '400');
// The delivery handler's exit 67: bounced through the pipe.
$e(299, 'postfix/pipe', 'CCC333: to=<gone@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=5.3.0, status=bounced (Command died with status 67)', '506');
$e(299, 'postfix/qmgr', 'CCC333: removed', '400');

// Refusals before a queue id.
$e(200, 'postfix/smtpd', 'connect from unknown[203.0.113.9]', '205');
$e(200, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 554 5.7.1 Service unavailable; Client host [203.0.113.9] blocked using zen.spamhaus.org; https://www.spamhaus.org/query/ip/203.0.113.9; from=<spammer@bad.example> to=<bob.secret@home.example.org> proto=ESMTP helo=<evil-helo.example>', '205');
$e(199, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 454 4.7.1 <victim@elsewhere.example>: Relay access denied; from=<spammer@bad.example> to=<victim@elsewhere.example> proto=ESMTP helo=<evil-helo.example>', '205');
$e(198, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 550 5.1.1 <nobody@home.example.org>: Recipient address rejected: No such address here; from=<> to=<nobody@home.example.org> proto=ESMTP helo=<evil-helo.example>', '205');
$e(197, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 451 4.3.0 <x@home.example.org>: Temporary lookup failure; from=<a@[192.0.2.55]> to=<x@home.example.org> proto=ESMTP helo=<evil-helo.example>', '205');
// Hostile: a sender holding text before a fake to=, and a helo holding a fake tail.
$e(196, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 550 5.1.1 <y@home.example.org>: Recipient address rejected: No such address here; from=<"x to=<leak@leak.example>"@bad.example> to=<y@home.example.org> proto=ESMTP helo=<z; from=<q@injected.example> to=<w@home.example.org> proto=ESMTP helo=<k>>', '205');
$e(195, 'postfix/smtpd', 'lost connection after RCPT from unknown[203.0.113.9]', '205');
$e(195, 'postfix/smtpd', 'disconnect from unknown[203.0.113.9]', '205');

// A TLS failure (two lines, one refusal) and two scanner hang-ups.
$e(100, 'postfix/smtpd', 'connect from scanner1.example[192.0.2.200]', '206');
$e(100, 'postfix/smtpd', 'SSL_accept error from scanner1.example[192.0.2.200]: -1', '206');
$e(100, 'postfix/smtpd', 'warning: TLS library problem: error:0A000126:SSL routines::unexpected eof', '206');
$e(100, 'postfix/smtpd', 'lost connection after STARTTLS from scanner1.example[192.0.2.200]', '206');
$e(90, 'postfix/smtpd', 'connect from unknown[192.0.2.201]', '207');
$e(90, 'postfix/smtpd', 'lost connection after CONNECT from unknown[192.0.2.201]', '207');
$e(80, 'postfix/smtpd', 'connect from unknown[192.0.2.202]', '208');
$e(80, 'postfix/smtpd', 'timeout after EHLO from unknown[192.0.2.202]', '208');
// A non-ASCII sender domain in a byte-array MESSAGE, delivered.
$entries[] = array('__REALTIME_TIMESTAMP' => $t(50), 'SYSLOG_IDENTIFIER' => 'postfix/smtpd', '_PID' => '209', 'MESSAGE' => 'DDD444: client=m.example[198.51.100.9]');
$entries[] = array('__REALTIME_TIMESTAMP' => $t(50), 'SYSLOG_IDENTIFIER' => 'postfix/qmgr', '_PID' => '400',
	'MESSAGE' => array_values(unpack('C*', "DDD444: from=<u@b\xc3\xbcro.example>, size=10, nrcpt=1 (queue active)")));
$e(49, 'postfix/pipe', 'DDD444: to=<Bob.Secret@HOME.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=2.0.0, status=sent (delivered via joinery service)', '507');
$e(49, 'postfix/qmgr', 'DDD444: removed', '400');
// Postfix gives up at the queue lifetime: the deferred recipient is expired, not deferred.
$e(40, 'postfix/smtpd', 'connect from relay.example.com[198.51.100.20]', '210');
$e(40, 'postfix/smtpd', 'EEE555: client=relay.example.com[198.51.100.20]', '210');
$e(40, 'postfix/qmgr', 'EEE555: from=<x@example.com>, size=10, nrcpt=1 (queue active)', '400');
$e(39, 'postfix/pipe', 'EEE555: to=<late@home.example.org>, relay=joinery, delay=1, delays=0/0/0/1, dsn=4.3.0, status=deferred (temporary failure)', '508');
$e(30, 'postfix/qmgr', 'EEE555: from=<x@example.com>, status=expired, returned to sender', '400');
$e(30, 'postfix/qmgr', 'EEE555: removed', '400');
// A bounce returning to the forwarding subdomain: its to_domain is the site's.
$e(20, 'postfix/smtpd', 'connect from mx.other.example[198.51.100.21]', '211');
$e(20, 'postfix/smtpd', 'NOQUEUE: reject: RCPT from mx.other.example[198.51.100.21]: 550 5.1.1 <srs0=x@fwd.home.example.org>: Recipient address rejected: No such address here; from=<> to=<srs0=x@fwd.home.example.org> proto=ESMTP helo=<mx.other.example>', '211');
// Something that is not Postfix is not read.
$entries[] = array('__REALTIME_TIMESTAMP' => $t(10), 'SYSLOG_IDENTIFIER' => 'sshd', 'MESSAGE' => 'NOQUEUE: reject: RCPT from x[1.1.1.1]: 554 5.7.1 Service unavailable; Client host [1.1.1.1] blocked using z; from=<a@b.example> to=<c@home.example.org> proto=ESMTP helo=<h>');

$journal_first = $now - 3 * 86400;   // the journal reaches back three days
$out = mls_summarize($entries, 24, $now, $hosted, false, $journal_first);
$json = json_encode($out);

// ---------------------------------------------------------------------------
section('Counts');

check($out['counts']['delivered'] === 4, 'delivered: the retried one, two of three recipients, the non-ASCII sender\'s', json_encode($out['counts']));
check($out['counts']['deferred'] === 1, 'one recipient still deferred at the end');
check($out['counts']['expired'] === 1, 'one recipient given up on at the queue lifetime is expired, not deferred');
check($out['counts']['handler_refused'] === 1, 'the handler\'s exit 67 is handler_refused');
check($out['counts']['refused'] === array('blocklist' => 1, 'relay_denied' => 1, 'unknown_recipient' => 2, 'lookup_failure' => 1, 'tls' => 1, 'other' => 1),
	'one refusal per reject line, reasons from Postfix\'s own text (the hostile line, whose fields do not read, is other); TLS counted once per connection', json_encode($out['counts']['refused']));
check($out['connections'] === 8, 'connections: non-loopback connects inside the window (the loopback and the earlier one not)', (string)$out['connections']);
check($out['dropped_connections'] === 3, 'dropped: the reject-only one and two scanners, not the TLS one', (string)$out['dropped_connections']);
check($out['hours'] === 24 && $out['truncated'] === false, 'hours and truncated carried');
check($out['covers_from'] === gmdate('Y-m-d\TH:i\Z', $now - 24 * 3600) && $out['covers_window'] === true,
	'a journal reaching further than the window: covers_from is the window\'s start, the lookback hours are not coverage', (string)$out['covers_from']);
$rotated = mls_summarize($entries, 24, $now, $hosted, false, $now - 3600);
check($rotated['covers_from'] === gmdate('Y-m-d\TH:i\Z', $now - 3600) && $rotated['covers_window'] === false,
	'a journal that begins an hour ago: covers_from is its first entry, and it does not cover the window');
$unknown = mls_summarize($entries, 24, $now, $hosted);
check($unknown['covers_from'] === null && $unknown['covers_window'] === false, 'an unknown first entry claims no coverage');

// ---------------------------------------------------------------------------
section('Recent rows');

check(count($out['recent']) === 14 && $out['recent'][0]['time'] >= $out['recent'][13]['time'], 'newest first', (string)count($out['recent']));
$by_reason = array();
foreach ($out['recent'] as $r) { if ($r['outcome'] === 'refused') { $by_reason[$r['reason']][] = $r; } }
$bl = $by_reason['blocklist'][0];
check($bl['code'] === '5xx' && $bl['from_domain'] === 'bad.example' && $bl['to_domain'] === 'home.example.org', 'the blocklist row', json_encode($bl));
check($bl['matched'] === 'client' && $bl['client_domain'] === null, 'listed on its address; a sending server Postfix could not name has no client_domain', json_encode($bl));
check(!array_key_exists('matched', $by_reason['relay_denied'][0]) && !array_key_exists('client_domain', $by_reason['relay_denied'][0]),
	'only a blocklist row carries matched and client_domain');
check($out['counts']['blocklist_matched'] === array('client' => 1, 'helo' => 0, 'sender' => 0, 'other' => 0), 'blocklist_matched counts', json_encode($out['counts']['blocklist_matched']));
check($by_reason['relay_denied'][0]['to_domain'] === null && $by_reason['relay_denied'][0]['code'] === '4xx',
	'a relay probe for someone else\'s domain shows a null to_domain');
check($by_reason['lookup_failure'][0]['from_domain'] === null, 'an address-literal sender is null');
check($by_reason['tls'][0]['from_domain'] === null && $by_reason['tls'][0]['to_domain'] === null, 'a TLS row has no domains');
$first = null;
foreach ($out['recent'] as $r) { if ($r['outcome'] === 'delivered') { $first = $first ?? $r; } }
check($first !== null && $first['from_domain'] === null && $first['to_domain'] === 'home.example.org',
	'the non-ASCII sender domain is null; the mixed-case recipient domain is read', json_encode($first));
$other = $by_reason['other'][0];
check($other['from_domain'] === null && $other['to_domain'] === null, 'the hostile line: no fields read, not even the fake tail in its greeting', json_encode($other));
$fwd = $out['recent'][0];
check($fwd['to_domain'] === 'fwd.home.example.org' && $fwd['reason'] === 'unknown_recipient', 'mail to the forwarding subdomain names it', json_encode($fwd));
$froms = array_column($out['recent'], 'from_domain');
check(in_array('gmail.com', $froms, true) && in_array('example.net', $froms, true), 'sender domains read from qmgr\'s from= field, lowercased');

// ---------------------------------------------------------------------------
section('Nothing a remote server or Postfix wrote');

foreach (array('209.85.0.10', '198.51.100.7', '2001:db8::25', '203.0.113.9', '192.0.2.200', '192.0.2.55', 'mail-a.google.com', 'out.example.net',
		'evil-helo', 'scanner1', 'secret', 'msgid', 'AAA111', 'BBB222', 'CCC333', 'DDD444', '4321', 'spamhaus', 'leak', 'injected', 'srs0', '198.51.100.2', '@', 'Command died') as $needle) {
	check(strpos($json, $needle) === false, 'not in the answer: ' . $needle);
}
$allowed = array_merge(array('delivered', 'deferred', 'handler_refused', 'expired', 'refused', '4xx', '5xx'), MLS_REFUSAL_REASONS, MLS_BLOCKLIST_MATCHED, $hosted);
$bad = array();
array_walk_recursive($out, function ($v, $k) use (&$bad, $allowed) {
	if (!is_string($v)) { return; }
	if (in_array($v, $allowed, true) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\dZ$/', $v)) { return; }
	if (($k === 'from_domain' || $k === 'to_domain') && preg_match(MLS_DOMAIN_PATTERN, $v)) { return; }
	$bad[] = $k . '=' . $v;
});
check($bad === array(), 'every string is a compiled word, a time, or a domain field', implode(', ', $bad));

// ---------------------------------------------------------------------------
section('The window');

$short = mls_summarize($entries, 1, $now, $hosted);
check($short['counts']['delivered'] === 1 && $short['counts']['expired'] === 1 && $short['connections'] === 2, 'a one-hour window counts only what fell in it', json_encode($short['counts']));
$empty = mls_summarize(array(), 24, $now, $hosted, false, $now - 7 * 86400);
check($empty['covers_window'] === true && $empty['connections'] === 0 && $empty['counts']['delivered'] === 0,
	'no Postfix lines but a journal reaching back a week: the whole window is covered and nothing came');

// ---------------------------------------------------------------------------
section('Which blocklist check fired, and the sending server\'s domain');

check(mls_registrable('mail1234.smtp2go.com') === 'smtp2go.com' && mls_registrable('Out.Mail.Example.CO.UK.') === 'example.co.uk'
	&& mls_registrable('203-0-113-9.dsl.isp.example.net') === 'example.net' && mls_registrable('unknown') === null
	&& mls_registrable('') === null && mls_registrable('host_name.example') === null && mls_registrable('xn--bcher-kva.example') === 'xn--bcher-kva.example'
	&& mls_registrable('localhost') === null && mls_registrable(null) === null,
	'a verified name is cut to its registrable domain; unknown, bare or non-ASCII names are null');

$bl_entries = array();
$b = function (int $ago, string $msg) use (&$bl_entries, $t) {
	$bl_entries[] = array('__REALTIME_TIMESTAMP' => $t($ago), 'SYSLOG_IDENTIFIER' => 'postfix/smtpd', '_PID' => '700', 'MESSAGE' => $msg);
};
// zen on the client's address, from a server Postfix verified
$b(50, 'NOQUEUE: reject: RCPT from mail1234.smtp2go.com[203.0.113.50]: 554 5.7.1 Service unavailable; Client host [203.0.113.50] blocked using zen.spamhaus.org; https://www.spamhaus.org/query/ip/203.0.113.50; from=<news@sender.example> to=<ian@home.example.org> proto=ESMTP helo=<mail1234.smtp2go.com>');
// dbl on the greeting name
$b(40, 'NOQUEUE: reject: RCPT from out.mail.example.co.uk[198.51.100.30]: 554 5.7.1 <greet-listed.example>: Helo command rejected: Service unavailable; Helo command [greet-listed.example] blocked using dbl.spamhaus.org; from=<a@sender.example> to=<b@home.example.org> proto=ESMTP helo=<greet-listed.example>');
// dbl on the sender's domain, from a server with no verified name
$b(30, 'NOQUEUE: reject: RCPT from unknown[198.51.100.31]: 554 5.7.1 <x@listed-sender.example>: Sender address rejected: Service unavailable; Sender address [listed-sender.example] blocked using dbl.spamhaus.org; from=<x@listed-sender.example> to=<c@home.example.org> proto=ESMTP helo=<h>');
// a class Postfix has that is not one of the three
$b(25, 'NOQUEUE: reject: RCPT from unknown[198.51.100.32]: 554 5.7.1 Service unavailable; Reverse client host [rev.example] blocked using dbl.spamhaus.org; from=<y@sender.example> to=<d@home.example.org> proto=ESMTP helo=<h>');
// hostile greeting: claims to be smtp2go and carries a fake tail; Postfix could not name the server
$b(20, 'NOQUEUE: reject: RCPT from unknown[198.51.100.33]: 554 5.7.1 <forged-smtp2go.com>: Helo command rejected: Service unavailable; Helo command [forged-smtp2go.com] blocked using dbl.spamhaus.org; from=<z@sender.example> to=<e@home.example.org> proto=ESMTP helo=<forged-smtp2go.com; from=<q@injected-tail.example> to=<w@home.example.org> proto=ESMTP helo=<k>');
$hostile_helo = 'NOQUEUE: reject: RCPT from unknown[198.51.100.34]: 554 5.7.1 <spoof.example; from=<q@injected-tail.example> to=<w@home.example.org> proto=ESMTP helo=<k>: Helo command rejected: Service unavailable; Helo command [spoof.example] blocked using dbl.spamhaus.org; from=<v@sender.example> to=<f@home.example.org> proto=ESMTP helo=<spoof.example; from=<q@injected-tail.example> to=<w@home.example.org> proto=ESMTP helo=<k>';
$b(10, $hostile_helo);
$blo = mls_summarize($bl_entries, 24, $now, $hosted);
$rows = array();
foreach ($blo['recent'] as $r) { $rows[$r['time']] = $r; }
$at = function (int $ago) use ($rows, $now) { return $rows[gmdate('Y-m-d\TH:i\Z', $now - $ago * 60)] ?? array(); };
check(($at(50)['matched'] ?? null) === 'client' && ($at(50)['client_domain'] ?? null) === 'smtp2go.com', 'zen on the address: client, from smtp2go.com', json_encode($at(50)));
check(($at(40)['matched'] ?? null) === 'helo' && ($at(40)['client_domain'] ?? null) === 'example.co.uk', 'dbl on the greeting: helo, the verified server under a two-label suffix', json_encode($at(40)));
check(($at(30)['matched'] ?? null) === 'sender' && array_key_exists('client_domain', $at(30)) && $at(30)['client_domain'] === null, 'dbl on the sender: sender, no verified name', json_encode($at(30)));
check(($at(25)['matched'] ?? null) === 'other', 'another class counts as other', json_encode($at(25)));
check(($at(20)['reason'] ?? null) === 'other' && !array_key_exists('client_domain', $at(20)), 'a greeting that claims smtp2go and carries a fake tail: other, no client domain', json_encode($at(20)));
check(($at(10)['reason'] ?? null) === 'other' && array_key_exists('from_domain', $at(10)) && $at(10)['from_domain'] === null && $at(10)['to_domain'] === null,
	'a fake tail at the start of a greeting refusal: no fields read at all', json_encode($at(10)));
check($blo['counts']['refused']['blocklist'] === 4 && $blo['counts']['blocklist_matched'] === array('client' => 1, 'helo' => 1, 'sender' => 1, 'other' => 1)
	&& array_sum($blo['counts']['blocklist_matched']) === $blo['counts']['refused']['blocklist'], 'blocklist_matched adds up to the blocklist count', json_encode($blo['counts']));
$bjson = json_encode($blo);
foreach (array('greet-listed', 'forged', 'spoof', 'injected', 'rev.example', 'mail1234', 'out.mail', '203.0.113', '198.51.100', 'spamhaus', '@') as $needle) {
	check(strpos($bjson, $needle) === false, 'not in the answer: ' . $needle);
}

// ---------------------------------------------------------------------------
section('The site\'s own domains');

$row = function (string $domain, string $fwd, bool $imap) {
	return new class($domain, $fwd, $imap) {
		private $v;
		public function __construct($d, $f, $i) { $this->v = array('ied_domain' => $d, 'fwd' => $f, 'ied_is_imap_source' => $i); }
		public function get($k) { return $this->v[$k] ?? null; }
		public function forwarding_subdomain() { return $this->v['fwd']; }
	};
};
$own = mls_hosted_domains(array(
	$row('Home.Example.org', 'fwd.home.example.org', false),
	$row('gmail.com', 'gmail.com', true),
	$row('home.example.org', 'home.example.org', false),
));
sort($own);
check($own === array('fwd.home.example.org', 'home.example.org'),
	'a domain and its forwarding subdomain are the site\'s, once each; a mailbox pulled over IMAP is not', json_encode($own));
$relay = array(array('__REALTIME_TIMESTAMP' => $t(10), 'SYSLOG_IDENTIFIER' => 'postfix/smtpd', '_PID' => '900',
	'MESSAGE' => 'NOQUEUE: reject: RCPT from unknown[198.51.100.9]: 454 4.7.1 <someone@gmail.com>: Relay access denied; from=<x@home.example.org> to=<someone@gmail.com> proto=ESMTP helo=<h>'));
$r = mls_summarize($relay, 24, $now, $own);
check(isset($r['recent'][0]) && array_key_exists('to_domain', $r['recent'][0]) && $r['recent'][0]['to_domain'] === null, 'so a relay try to gmail.com names no recipient domain', json_encode($r['recent']));

// ---------------------------------------------------------------------------
section('Usage');

$run = function (array $args) use ($script) {
	$proc = proc_open(array_merge(array(PHP_BINARY, $script), $args), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return proc_close($proc);
};
foreach (array('0', '169', '-1', '24h', '1e2') as $bad_hours) {
	check($run(array($bad_hours)) === 2, 'hours ' . $bad_hours . ' is bad usage');
}
check($run(array('24', 'x')) === 2, 'a second argument is bad usage');
check($run(array('--site-domains', 'x')) === 2, 'the site-domains run takes nothing after it');

section('Root reads the web user\'s answer as data');

// The run that reads the journal is root and core-only; the site's mail
// domains come from a second run as the web user. What that run prints is
// taken only in exactly the expected shape.
$ok = mls_parse_site_domains("a stray warning line\n" . json_encode(array('mailbox' => true, 'domains' => array('home.example.org', 'fwd.home.example.org', 'home.example.org'))));
check($ok === array('mailbox' => true, 'domains' => array('home.example.org', 'fwd.home.example.org')), 'the last line is the answer, each domain once', json_encode($ok));
check(mls_parse_site_domains(json_encode(array('mailbox' => false, 'domains' => array()))) === array('mailbox' => false, 'domains' => array()), 'a site with the mailbox off says so');
$not_answers = array(
	'nothing at all'                  => '',
	'text that is not JSON'           => 'PHP Fatal error: something',
	'no mailbox word'                 => json_encode(array('domains' => array())),
	'a mailbox word that is not a yes/no' => json_encode(array('mailbox' => 1, 'domains' => array())),
	'domains that are not a list'     => json_encode(array('mailbox' => true, 'domains' => array('a' => 'home.example.org'))),
	'a domain that is not a string'   => json_encode(array('mailbox' => true, 'domains' => array(array('x')))),
	'a name with a slash'             => json_encode(array('mailbox' => true, 'domains' => array('home.example.org/../x'))),
	'a name with a capital'           => json_encode(array('mailbox' => true, 'domains' => array('Home.example.org'))),
	'a name with a newline after it'  => json_encode(array('mailbox' => true, 'domains' => array("home.example.org\n"))),
	'a name with two dots together'   => json_encode(array('mailbox' => true, 'domains' => array('home..example.org'))),
	'more names than the limit'       => json_encode(array('mailbox' => true, 'domains' => array_map(function ($i) { return 'd' . $i . '.example.org'; }, range(0, MLS_MAX_SITE_DOMAINS)))),
);
foreach ($not_answers as $what => $text) {
	check(mls_parse_site_domains($text) === null, $what . ' is not an answer');
}

$source = (string)file_get_contents($script);
check(strpos($source, "class_exists('MultiInboundEmailDomain')") < strpos($source, 'function mls_parse_site_domains')
	&& substr_count($source, 'MultiInboundEmailDomain') === 2, 'the mailbox model is named only in the web user\'s run');
check(preg_match('/if \(!\$site_domains_run\) \{.*?ClassAutoloader::restrictToCore\(\);/s', $source) === 1, 'the run that reads the journal is cut to core');
check(strpos($source, "\$site === null") !== false && strpos($source, "the site's mail domains could not be read") !== false,
	'no answer from the web user is an error, never no_postfix');

// Not root here, so the second run is this account: the two runs still agree.
if (!(function_exists('posix_geteuid') && posix_geteuid() === 0)) {
	$proc = proc_open(array(PHP_BINARY, $script, '--site-domains'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$printed = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	$code = proc_close($proc);
	$parsed = mls_parse_site_domains((string)$printed);
	check($code === 0 && $parsed !== null && $parsed['mailbox'] === class_exists('MultiInboundEmailDomain'),
		'the site-domains run prints an answer the other run accepts', substr((string)$printed, 0, 200));
}

// ---------------------------------------------------------------------------
section('Own mail: what a system account handed to Postfix');

// Line forms as Postfix 3.10 wrote them on a test machine (pickup's uid= and
// from=<account>, the notice's cleanup and qmgr lines BEFORE the bounce line
// that names it, the notice's delivery after its parent is removed).
$own_entries = array();
$o = function (int $ago, string $ident, string $msg) use (&$own_entries, $t) {
	$own_entries[] = array('__REALTIME_TIMESTAMP' => $t($ago), 'SYSLOG_IDENTIFIER' => $ident, '_PID' => '900', 'MESSAGE' => $msg);
};
$pipe = function (string $qid, string $to, string $status, string $relay = 'joinery', string $orig = '') {
	$dsn = $status === 'sent' ? '2.0.0' : ($status === 'deferred' ? '4.3.0' : '5.1.1');
	return $qid . ': to=<' . $to . '>,' . ($orig !== '' ? ' orig_to=<' . $orig . '>,' : '') . ' relay=' . $relay
		. ', delay=0.09, delays=0.04/0.01/0/0.04, dsn=' . $dsn . ', status=' . $status . ' (text Postfix wrote)';
};
$web_uid = 33;
$mk = array();   // where each numbered group of lines starts
$grp = function (int $from, int $to) use (&$own_entries, &$mk) { return array_slice($own_entries, $mk[$from], $mk[$to] - $mk[$from]); };

$mk[1] = count($own_entries);
// 1. cron mails root: refused by the handler, and the notice to root is refused too.
$o(900, 'postfix/pickup', 'M1AAAAAAAAA: uid=0 from=<root>');
$o(900, 'postfix/cleanup', 'M1AAAAAAAAA: message-id=<20261214134548.M1AAAAAAAAA@home.example.org>');
$o(900, 'postfix/qmgr', 'M1AAAAAAAAA: from=<root@home.example.org>, size=258, nrcpt=1 (queue active)');
$o(900, 'postfix/pipe', $pipe('M1AAAAAAAAA', 'root@home.example.org', 'bounced', 'joinery', 'root'));
$o(900, 'postfix/cleanup', 'N1AAAAAAAAA: message-id=<20261214134548.N1AAAAAAAAA@home.example.org>');
$o(900, 'postfix/qmgr', 'N1AAAAAAAAA: from=<>, size=2146, nrcpt=1 (queue active)');
$o(900, 'postfix/bounce', 'M1AAAAAAAAA: sender non-delivery notification: N1AAAAAAAAA');
$o(900, 'postfix/qmgr', 'M1AAAAAAAAA: removed');
$o(899, 'postfix/pipe', $pipe('N1AAAAAAAAA', 'root@home.example.org', 'bounced'));
// ...and the notice's own notice to the postmaster, which is kept.
$o(899, 'postfix/cleanup', 'N2AAAAAAAAA: message-id=<x.N2AAAAAAAAA@home.example.org>');
$o(899, 'postfix/bounce', 'N1AAAAAAAAA: postmaster non-delivery notification: N2AAAAAAAAA');
$o(899, 'postfix/qmgr', 'N1AAAAAAAAA: removed');
$o(898, 'postfix/pipe', $pipe('N2AAAAAAAAA', 'Postmaster+notice@home.example.org', 'sent'));
$o(898, 'postfix/qmgr', 'N2AAAAAAAAA: removed');

$mk[2] = count($own_entries);
// 2. The site (the web user) sends through local sendmail: a count, no row, and none for its notice.
$o(800, 'postfix/pickup', 'S1AAAAAAAAA: uid=33 from=<www-data>');
$o(800, 'postfix/cleanup', 'S1AAAAAAAAA: message-id=<member-mail@home.example.org>');
$o(800, 'postfix/qmgr', 'S1AAAAAAAAA: from=<www-data@home.example.org>, size=267, nrcpt=1 (queue active)');
$o(800, 'postfix/pipe', $pipe('S1AAAAAAAAA', 'root@home.example.org', 'bounced'));
$o(800, 'postfix/cleanup', 'S2AAAAAAAAA: message-id=<x.S2AAAAAAAAA@home.example.org>');
$o(800, 'postfix/bounce', 'S1AAAAAAAAA: sender non-delivery notification: S2AAAAAAAAA');
$o(800, 'postfix/qmgr', 'S1AAAAAAAAA: removed');
$o(799, 'postfix/pipe', $pipe('S2AAAAAAAAA', 'www-data@home.example.org', 'bounced'));
$o(799, 'postfix/qmgr', 'S2AAAAAAAAA: removed');

$mk[3] = count($own_entries);
// 3. A person's account, and a line whose uid does not read: other.
$o(700, 'postfix/pickup', 'P1AAAAAAAAA: uid=1000 from=<person>');
$o(700, 'postfix/cleanup', 'P1AAAAAAAAA: message-id=<p1@home.example.org>');
$o(700, 'postfix/pipe', $pipe('P1AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(700, 'postfix/qmgr', 'P1AAAAAAAAA: removed');
$o(699, 'postfix/pickup', 'P2AAAAAAAAA: uid=x0 from=<root>');
$o(699, 'postfix/pipe', $pipe('P2AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(699, 'postfix/qmgr', 'P2AAAAAAAAA: removed');

$mk[4] = count($own_entries);
// 4. System mail that leaves, waits, lands in a machine mailbox, and is refused elsewhere.
$o(600, 'postfix/pickup', 'M2AAAAAAAAA: uid=0 from=<root>');
$o(600, 'postfix/cleanup', 'M2AAAAAAAAA: message-id=<m2@home.example.org>');
$o(600, 'postfix/smtp', $pipe('M2AAAAAAAAA', 'ops-person@elsewhere.example.net', 'sent', 'mx.elsewhere.example.net[198.51.100.77]:25'));
$o(600, 'postfix/smtp', $pipe('M2AAAAAAAAA', 'root@elsewhere.example.net', 'bounced', 'mx.elsewhere.example.net[198.51.100.77]:25'));
$o(600, 'postfix/smtp', $pipe('M2AAAAAAAAA', 'later@elsewhere.example.net', 'deferred', 'mx.elsewhere.example.net[198.51.100.77]:25'));
$o(600, 'postfix/local', $pipe('M2AAAAAAAAA', 'root@localhost', 'sent', 'local'));
$o(600, 'postfix/qmgr', 'M2AAAAAAAAA: removed');

$mk[5] = count($own_entries);
// 5. Names: off the list, a +tag, capitals, a role RFC 2142 names, a hostile local part,
//    and a sender given with a domain (the site's, and someone else's).
$o(500, 'postfix/pickup', 'M3AAAAAAAAA: uid=115 from=<Postgres+nightly@home.example.org>');
$o(500, 'postfix/cleanup', 'M3AAAAAAAAA: message-id=<m3@home.example.org>');
$o(500, 'postfix/pipe', $pipe('M3AAAAAAAAA', 'bob.secret@home.example.org', 'sent'));
$o(500, 'postfix/pipe', $pipe('M3AAAAAAAAA', 'ROOT+cron@home.example.org', 'sent'));
$o(500, 'postfix/pipe', $pipe('M3AAAAAAAAA', 'abuse@home.example.org', 'sent'));
$o(500, 'postfix/pipe', $pipe('M3AAAAAAAAA', '"root to=x"@home.example.org', 'sent'));
$o(500, 'postfix/qmgr', 'M3AAAAAAAAA: removed');
$o(490, 'postfix/pickup', 'M4AAAAAAAAA: uid=0 from=<root@elsewhere.example.net>');
$o(490, 'postfix/cleanup', 'M4AAAAAAAAA: message-id=<m4@home.example.org>');
$o(490, 'postfix/pipe', $pipe('M4AAAAAAAAA', 'daemon@fwd.home.example.org', 'sent'));
$o(490, 'postfix/qmgr', 'M4AAAAAAAAA: removed');

$mk[6] = count($own_entries);
// 6. Notices that are not about a system account's mail: an outside message the handler
//    refused, and a loopback client's. Neither notice makes a row.
$o(400, 'postfix/smtpd', 'I1AAAAAAAAA: client=mx.example.com[198.51.100.30]');
$o(400, 'postfix/cleanup', 'I1AAAAAAAAA: message-id=<i1@example.com>');
$o(400, 'postfix/qmgr', 'I1AAAAAAAAA: from=<postmaster@stranger.example.com>, size=10, nrcpt=1 (queue active)');
$o(400, 'postfix/pipe', $pipe('I1AAAAAAAAA', 'gone@home.example.org', 'bounced'));
$o(400, 'postfix/cleanup', 'I2AAAAAAAAA: message-id=<x.I2AAAAAAAAA@home.example.org>');
$o(400, 'postfix/bounce', 'I1AAAAAAAAA: sender non-delivery notification: I2AAAAAAAAA');
$o(400, 'postfix/qmgr', 'I1AAAAAAAAA: removed');
$o(399, 'postfix/smtp', $pipe('I2AAAAAAAAA', 'postmaster@stranger.example.com', 'sent', 'mx.stranger.example.com[198.51.100.31]:25'));
$o(399, 'postfix/qmgr', 'I2AAAAAAAAA: removed');
$o(390, 'postfix/smtpd', 'L1AAAAAAAAA: client=localhost[127.0.0.1]');
$o(390, 'postfix/cleanup', 'L1AAAAAAAAA: message-id=<l1@home.example.org>');
$o(390, 'postfix/pipe', $pipe('L1AAAAAAAAA', 'member@home.example.org', 'bounced'));
$o(390, 'postfix/cleanup', 'L2AAAAAAAAA: message-id=<x.L2AAAAAAAAA@home.example.org>');
$o(390, 'postfix/bounce', 'L1AAAAAAAAA: sender non-delivery notification: L2AAAAAAAAA');
$o(390, 'postfix/qmgr', 'L1AAAAAAAAA: removed');
$o(389, 'postfix/pipe', $pipe('L2AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(389, 'postfix/qmgr', 'L2AAAAAAAAA: removed');

$mk[7] = count($own_entries);
// 7. A reused queue id: a system message whose "removed" line is missing, then the site's
//    message and an unknown one under the same ids. Neither inherits the entry.
$o(300, 'postfix/pickup', 'R1AAAAAAAAA: uid=0 from=<root>');
$o(300, 'postfix/cleanup', 'R1AAAAAAAAA: message-id=<r1@home.example.org>');
$o(290, 'postfix/pickup', 'R1AAAAAAAAA: uid=33 from=<www-data>');
$o(290, 'postfix/cleanup', 'R1AAAAAAAAA: message-id=<r1b@home.example.org>');
$o(290, 'postfix/pipe', $pipe('R1AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(290, 'postfix/qmgr', 'R1AAAAAAAAA: removed');
$o(280, 'postfix/pickup', 'R2AAAAAAAAA: uid=0 from=<root>');
$o(280, 'postfix/cleanup', 'R2AAAAAAAAA: message-id=<r2@home.example.org>');
$o(270, 'postfix/cleanup', 'R2AAAAAAAAA: message-id=<r2b@home.example.org>');
$o(270, 'postfix/pipe', $pipe('R2AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(270, 'postfix/qmgr', 'R2AAAAAAAAA: removed');

$mk[8] = count($own_entries);
// 8. Lines lost together (the journal rate-limits a flood): the site's message loses its
//    "removed" line and the notice that reuses its queue id loses its cleanup line. The
//    stale delivery belongs to a message with a sender, so the notice starts empty.
$o(200, 'postfix/pickup', 'X1AAAAAAAAA: uid=0 from=<root>');
$o(200, 'postfix/cleanup', 'X1AAAAAAAAA: message-id=<x1@home.example.org>');
$o(200, 'postfix/pipe', $pipe('X1AAAAAAAAA', 'bob.secret@home.example.org', 'bounced'));
$o(199, 'postfix/pickup', 'X2AAAAAAAAA: uid=33 from=<www-data>');
$o(199, 'postfix/cleanup', 'X2AAAAAAAAA: message-id=<x2@home.example.org>');
$o(199, 'postfix/qmgr', 'X2AAAAAAAAA: from=<www-data@home.example.org>, size=267, nrcpt=1 (queue active)');
$o(199, 'postfix/pipe', $pipe('X2AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(198, 'postfix/bounce', 'X1AAAAAAAAA: sender non-delivery notification: X2AAAAAAAAA');
$o(198, 'postfix/qmgr', 'X1AAAAAAAAA: removed');
$o(198, 'postfix/qmgr', 'X2AAAAAAAAA: removed');

$mk[9] = count($own_entries);
// 9. The relay's sealer, a system account that hands members' forwards to Postfix: the site's kind.
$o(100, 'postfix/pickup', 'Y1AAAAAAAAA: uid=998 from=<joinery-relay>');
$o(100, 'postfix/cleanup', 'Y1AAAAAAAAA: message-id=<y1@home.example.org>');
$o(100, 'postfix/pipe', $pipe('Y1AAAAAAAAA', 'root@home.example.org', 'sent'));
$o(100, 'postfix/qmgr', 'Y1AAAAAAAAA: removed');
$mk[10] = count($own_entries);
// 10. A program on the machine hands mail over by SMTP on loopback (the site's mailer does):
//     counted with its outcomes, never a row. Its notice is not followed.
$o(90, 'postfix/smtpd', 'connect from localhost[127.0.0.1]');
$o(90, 'postfix/smtpd', 'Z1AAAAAAAAA: client=localhost[127.0.0.1]');
$o(90, 'postfix/cleanup', 'Z1AAAAAAAAA: message-id=<z1@home.example.org>');
$o(90, 'postfix/qmgr', 'Z1AAAAAAAAA: from=<site@home.example.org>, size=900, nrcpt=2 (queue active)');
$o(90, 'postfix/pipe', $pipe('Z1AAAAAAAAA', 'root@home.example.org', 'bounced'));
$o(90, 'postfix/smtp', $pipe('Z1AAAAAAAAA', 'carol.secret@elsewhere.example', 'sent', 'mx.elsewhere.example[203.0.113.9]:25'));
$o(89, 'postfix/cleanup', 'Z2AAAAAAAAA: message-id=<z2@home.example.org>');
$o(89, 'postfix/qmgr', 'Z2AAAAAAAAA: from=<>, size=2100, nrcpt=1 (queue active)');
$o(89, 'postfix/bounce', 'Z1AAAAAAAAA: sender non-delivery notification: Z2AAAAAAAAA');
$o(89, 'postfix/qmgr', 'Z1AAAAAAAAA: removed');
$o(89, 'postfix/pipe', $pipe('Z2AAAAAAAAA', 'site@home.example.org', 'bounced'));
$o(89, 'postfix/qmgr', 'Z2AAAAAAAAA: removed');
$o(88, 'postfix/smtpd', 'Z3AAAAAAAAA: client=localhost[::1]');
$mk[11] = count($own_entries);
$own = mls_summarize($grp(1, 10), 24, $now, $hosted, false, $journal_first, $web_uid, 998);
$om = $own['own_mail'];
$own_json = json_encode($own);

check($om['submitted'] === 7 && $om['site_submitted'] === 4 && $om['other_submitted'] === 2,
	'whose a submission is comes from its uid: system accounts, the web user, the rest', json_encode(array_diff_key($om, array('recent' => 1, 'counts' => 1))));
check($om['counts'] === array('delivered' => 6, 'handler_refused' => 3, 'deferred' => 1, 'expired' => 0, 'sent_out' => 1, 'refused_out' => 1, 'machine_mailbox' => 1),
	'outcomes of system accounts\' messages and their notices only', json_encode($om['counts']));
check(count($om['recent']) === MLS_OWN_RECENT, 'at most ' . MLS_OWN_RECENT . ' rows', (string)count($om['recent']));
$oldest = array();
foreach (mls_summarize($grp(1, 2), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail']['recent'] as $r) { $oldest[] = $r; }
check(count($oldest) === 3, 'cron mail to root: the message, its notice, and the notice\'s notice', json_encode($oldest));
check($oldest[2] === array('time' => gmdate('Y-m-d\TH:i\Z', $now - 900 * 60), 'outcome' => 'handler_refused', 'notice' => false,
	'from_role' => 'root', 'to_role' => 'root', 'to_domain' => 'home.example.org'), 'the message: refused by the site, from root to root', json_encode($oldest[2]));
check($oldest[1]['notice'] === true && $oldest[1]['from_role'] === null && $oldest[1]['to_role'] === 'root' && $oldest[1]['outcome'] === 'handler_refused',
	'its notice, named before the bounce line and delivered after the message was removed', json_encode($oldest[1]));
check($oldest[0]['notice'] === true && $oldest[0]['to_role'] === 'postmaster' && $oldest[0]['outcome'] === 'delivered',
	'a notice of a notice is followed; a +tag and capitals read as the name', json_encode($oldest[0]));

$leave = mls_summarize($grp(4, 5), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail'];
$g5 = mls_summarize($grp(5, 6), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail']['recent'];
check($leave['counts']['sent_out'] === 1 && $leave['counts']['refused_out'] === 1 && $leave['counts']['deferred'] === 1 && $leave['counts']['machine_mailbox'] === 1,
	'mail that leaves, is refused elsewhere, waits, and lands in a machine mailbox', json_encode($leave['counts']));
check(array_unique(array_column($leave['recent'], 'to_role')) === array(null) && array_unique(array_column($leave['recent'], 'to_domain')) === array(null),
	'an address at another domain, or at localhost, has no role and no domain, even when it is root', json_encode($leave['recent']));
$names = array('recent' => array_values(array_filter($g5, function ($r) { return $r['to_domain'] === 'home.example.org'; })));
$other_sender = array_values(array_filter($g5, function ($r) { return $r['to_domain'] !== 'home.example.org'; }));
$roles = array_column($names['recent'], 'to_role');
sort($roles);
check($roles === array(null, null, null, 'root'), 'a name off the list, abuse and a hostile local part are null; ROOT+cron is root', json_encode($names['recent']));
check(array_unique(array_column($names['recent'], 'from_role')) === array('postgres'), 'a sender given at the site\'s own domain reads as its name', json_encode($names['recent']));
check(count($other_sender) === 1 && $other_sender[0]['from_role'] === null && $other_sender[0]['to_role'] === 'daemon' && $other_sender[0]['to_domain'] === 'fwd.home.example.org',
	'a sender given at someone else\'s domain has no role', json_encode($other_sender));

$site_only = mls_summarize($grp(2, 4), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail'];
check($site_only['site_submitted'] === 1 && $site_only['other_submitted'] === 2 && $site_only['recent'] === array() && array_sum($site_only['counts']) === 0,
	'the site\'s mail, a person\'s and an unread uid: a number each, no outcome, no row, and none for their notices', json_encode($site_only));
$not_ours = mls_summarize($grp(6, 7), 24, $now, $hosted, false, $journal_first, $web_uid);
check($not_ours['own_mail']['recent'] === array() && array_sum($not_ours['own_mail']['counts']) === 0,
	'a notice about an outside message or a loopback client\'s makes no row', json_encode($not_ours['own_mail']));
check($not_ours['counts']['handler_refused'] === 1 && $not_ours['counts']['delivered'] === 0, 'and inbound counts are what they were', json_encode($not_ours['counts']));
$reused = mls_summarize($grp(7, 8), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail'];
check($reused['submitted'] === 2 && $reused['site_submitted'] === 1 && $reused['recent'] === array() && array_sum($reused['counts']) === 0,
	'a message under a reused queue id never inherits a system message\'s entry', json_encode($reused));

$lost = mls_summarize($grp(8, 9), 24, $now, $hosted, false, $journal_first, $web_uid)['own_mail'];
check(count($lost['recent']) === 1 && $lost['recent'][0]['notice'] === false && $lost['recent'][0]['to_role'] === null && $lost['counts']['delivered'] === 0,
	'a notice named with its own first lines missing takes nothing from the message that held its queue id before', json_encode($lost));
$sealer = mls_summarize($grp(9, 10), 24, $now, $hosted, false, $journal_first, $web_uid, 998)['own_mail'];
check($sealer['site_submitted'] === 1 && $sealer['submitted'] === 0 && $sealer['recent'] === array() && array_sum($sealer['counts']) === 0,
	'the relay\'s sealer is a system account that carries members\' mail: counted with the site, never shown', json_encode($sealer));

$loop_all = mls_summarize($grp(10, 11), 24, $now, $hosted, false, $journal_first, $web_uid, 998);
$loop = $loop_all['own_mail'];
check($loop['loopback_submitted'] === 2 && $loop['loopback_counts']['handler_refused'] === 1 && $loop['loopback_counts']['sent_out'] === 1
	&& array_sum($loop['loopback_counts']) === 2,
	'mail handed over by SMTP on loopback (IPv4 and IPv6): a count, and a number per outcome', json_encode($loop));
check($loop['recent'] === array() && array_sum($loop['counts']) === 0 && $loop['submitted'] === 0 && $loop_all['recent'] === array()
	&& array_sum(array_filter($loop_all['counts'], 'is_int')) === 0,
	'none of it is a row, in either half, and its notice is not followed', json_encode($loop_all));
$loop_json = json_encode($loop_all);
check(strpos($loop_json, 'carol') === false && strpos($loop_json, 'elsewhere') === false && strpos($loop_json, 'home.example.org') === false && strpos($loop_json, 'root') === false,
	'no address, domain or role of it leaves', $loop_json);
check($loop_all['mail_log_from'] === gmdate('Y-m-d\TH:i\Z', $now - 90 * 60) && mls_summarize(array(), 24, $now, $hosted)['mail_log_from'] === null,
	'mail_log_from is the oldest mail line read, to the minute; null when there is none');

check($sealer['site_counts']['delivered'] === 1 && array_sum($sealer['site_counts']) === 1 && array_sum($own['own_mail']['site_counts']) >= 1 && array_sum($loop['site_counts']) === 0,
	'the web user\'s and the sealer\'s submissions carry outcome totals of their own, and still no row', json_encode($own['own_mail']['site_counts']));

$no_web = mls_summarize($grp(1, 10), 24, $now, $hosted, false, $journal_first, null)['own_mail'];
check($no_web['submitted'] === 0 && $no_web['site_submitted'] === 0 && $no_web['other_submitted'] === 13 && $no_web['recent'] === array(),
	'with the web user\'s uid unknown, every submission is other and nothing is shown', json_encode($no_web));

foreach ($own['recent'] as $r) {
	check(!array_key_exists('to_role', $r) && !array_key_exists('from_role', $r), 'no inbound row carries a role');
}
foreach (array('secret', 'person', 'ops-', 'elsewhere', 'stranger', 'nightly', 'cron', 'member', 'abuse', '198.51.100', 'AAAAAAAAA', '@', 'text Postfix wrote', 'localhost') as $needle) {
	check(strpos(json_encode($om), $needle) === false, 'not in own_mail: ' . $needle);
}
$allowed_own = array_merge(MLS_OWN_OUTCOMES, $hosted);
$bad = array();
array_walk_recursive($om, function ($v, $k) use (&$bad, $allowed_own) {
	if (!is_string($v)) { return; }
	if (in_array($v, $allowed_own, true) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\dZ$/', $v)) { return; }
	if (($k === 'from_role' || $k === 'to_role') && in_array($v, MLS_ROLES, true)) { return; }
	$bad[] = $k . '=' . $v;
});
check($bad === array(), 'every string in own_mail is a compiled word, a time, one of the site\'s domains, or a role from the list', implode(', ', $bad));
check(mls_role('root', array(), false) === null && mls_role('root', array(), true) === 'root' && mls_role('root@home.example.org', array('home.example.org' => true)) === 'root'
	&& mls_role('root@other.example', array('home.example.org' => true)) === null && mls_role('rooter@home.example.org', array('home.example.org' => true)) === null
	&& mls_role('', array(), true) === null && mls_role(null, array(), true) === null,
	'a role needs the site\'s own domain, or the bare account name where that is allowed');

section('Problems: what the mail server complained of, as counts and compiled words');
{
	$pnow = 1764500000;
	$pe = array();
	$p = function (int $ago, string $program, string $msg, $uid = '105') use (&$pe, $pnow) {
		$pe[] = array('__REALTIME_TIMESTAMP' => (string)(($pnow - $ago * 60) * 1000000), 'SYSLOG_IDENTIFIER' => 'postfix/' . $program, 'MESSAGE' => $msg, '_UID' => $uid);
	};
	$config = mls_parse_postfix_config(
		"alias_maps = hash:/etc/aliases\nvirtual_alias_maps = hash:/etc/postfix/virtual, pcre:/etc/postfix/rewrite.pcre\n"
		. "smtp_sasl_passwrod = hunter2\nsender_canonical_maps = hash:/etc/postfix/maps/deep\nmydestination = \$myhostname, localhost\n"
		. "transport_maps = hash:/home/jane/transport\n",
		"smtp       inet  n       -       y       -       -       smtpd\njoinery    unix  -       n       n       -       -       pipe flags=FR user=www-data argv=/usr/bin/php /x\n"
		. "policy-spf  unix  -       n       n       -       0       spawn user=policyd-spf argv=/usr/bin/policyd-spf\n");
	check(array_keys($config['tables']) === array('virtual', 'rewrite.pcre'),
		'the configuration\'s tables are the files directly under /etc/postfix: not one in a folder below it, not one elsewhere', json_encode($config['tables']));
	check(isset($config['parameters']['smtp_sasl_passwrod']) && isset($config['services']['joinery']) && isset($config['services']['policy-spf'])
		&& strpos(json_encode($config), 'hunter2') === false, 'its settings by name, never by value, and its services');

	// One line per reason.
	$p(50, 'qmgr', 'warning: connect to transport private/joinery: Connection refused');
	$p(49, 'qmgr', 'warning: connect to transport private/joinery: Connection refused');
	$p(48, 'smtpd', 'warning: hash:/etc/postfix/virtual lookup error for "jane.doe@members.example.org"');
	$p(47, 'smtpd', 'warning: database /etc/postfix/virtual.db is older than source file /etc/postfix/virtual');
	$p(46, 'postfix-script', 'warning: /etc/postfix/main.cf: unused parameter: smtp_sasl_passwrod=hunter2');
	$p(45, 'local', 'warning: open file /var/mail/jane: Permission denied');
	$p(44, 'cleanup', 'warning: write queue file: No space left on device');
	$p(43, 'smtpd', 'warning: TLS library problem: error:0A000418:SSL routines::tlsv1 alert unknown ca:../ssl/record/rec_layer_s3.c:1605:SSL alert number 48:');
	$p(42, 'master', 'warning: process /usr/lib/postfix/sbin/smtpd pid 4242 exit status 1');
	$p(41, 'smtpd', 'warning: hostname mail.sender.example does not resolve to address 203.0.113.9: Name or service not known');
	$p(40, 'pipe', 'A1B2C3D4E5: to=<jane.doe@members.example.org>, relay=joinery, delay=0.4, status=deferred (temporary failure. Command output: [RamStore] refused: the store is not shared )');
	$p(39, 'smtpd', 'fatal: something nobody has a word for about jane.doe@members.example.org at 203.0.113.9');
	// Names the configuration does not hold, or that are not names.
	$p(38, 'qmgr', 'warning: connect to transport private/jane doe: Connection refused');
	$p(37, 'qmgr', 'warning: connect to transport private/../../etc/shadow: No such file or directory');
	$p(36, 'qmgr', 'warning: connect to transport private/not-configured: Connection refused');
	$p(35, 'smtpd', 'error: open database /etc/postfix/secret_customers.db: No such file or directory');
	$p(34, 'smtpd', 'warning: hash:/home/jane/transport lookup error for "x"');
	$p(33, 'postfix-script', 'warning: /etc/postfix/main.cf: unused parameter: jane_doe_setting=1');
	$p(32, 'postscreen', 'warning: cannot connect to service private/dnsblog: Connection refused');
	// Text a sender got into one of Postfix's own lines names nothing.
	$p(30, 'cleanup', 'warning: header Subject: x: unused parameter: smtp_sasl_passwrod=1 from mail.sender.example[203.0.113.9]');
	$p(30, 'cleanup', 'warning: header Subject: open database /etc/postfix/virtual.db: gone from mail.sender.example[203.0.113.9]');
	// A line another account wrote under Postfix's name, or one with no writer, is not counted.
	$p(29, 'qmgr', 'warning: connect to transport private/policy-spf: Connection refused', '33');
	$p(29, 'qmgr', 'warning: connect to transport private/policy-spf: Connection refused', '1000');
	$p(29, 'qmgr', 'warning: connect to transport private/policy-spf: Connection refused', null);
	$p(28, 'postfix-script', 'fatal: the Postfix mail system is not running', '0');
	// Not a complaint, and outside the window.
	$p(31, 'smtpd', 'connect from mail.sender.example[203.0.113.9]');
	$p(3000, 'qmgr', 'warning: connect to transport private/joinery: Connection refused');

	$problems = mls_problems($pe, $pnow - 24 * 3600, $config, array(0, 105));
	$by = array();
	foreach ($problems['rows'] as $row) {
		$by[$row['program'] . '/' . $row['level'] . '/' . $row['reason'] . '/' . ($row['subject'] ?? '-')] = $row;
	}
	foreach (array(
		'qmgr/warning/transport_unavailable/joinery'          => 2,
		'smtpd/warning/table_lookup/virtual'                  => 1,
		'smtpd/warning/table_stale/virtual'                   => 1,
		'postfix-script/warning/parameter_unknown/smtp_sasl_passwrod' => 1,
		'local/warning/permission_denied/-'                   => 1,
		'cleanup/warning/no_space/-'                          => 1,
		'smtpd/warning/tls_library/-'                         => 1,
		'master/warning/process_exited/-'                     => 1,
		'smtpd/warning/client_name_mismatch/-'                => 1,
		'pipe/delivery/handler_refused_store/-'               => 1,
		'smtpd/fatal/other/-'                                 => 1,
		'qmgr/warning/transport_unavailable/-'                => 3,
		'smtpd/error/table_lookup/-'                          => 1,
		'smtpd/warning/table_lookup/-'                        => 1,
		'postfix-script/warning/parameter_unknown/-'          => 1,
		'other/warning/other/-'                               => 1,
		'cleanup/warning/other/-'                             => 2,
		'postfix-script/fatal/other/-'                        => 1,
	) as $key => $count) {
		check(($by[$key]['count'] ?? null) === $count, 'counted: ' . $key . ' x' . $count, json_encode(array_keys($by)));
	}
	check(count($problems['rows']) === 18 && !isset($by['qmgr/warning/transport_unavailable/policy-spf']) && $problems['more'] === 0, 'and nothing else: a line that is not a complaint, or is older than the window, is not counted',
		count($problems['rows']));
	$row = $by['qmgr/warning/transport_unavailable/joinery'] ?? array();
	check(($row['first'] ?? '') === gmdate('Y-m-d\TH:i\Z', $pnow - 50 * 60) && ($row['last'] ?? '') === gmdate('Y-m-d\TH:i\Z', $pnow - 49 * 60),
		'a row says when it was first and last seen, to the minute');
	$json = json_encode($problems);
	foreach (array('jane', 'members.example', 'sender.example', '203.0.113', 'hunter2', 'A1B2C3', 'shadow', 'not-configured', 'secret_customers', '4242', 'unknown ca') as $leak) {
		check(stripos($json, $leak) === false, 'nothing of a line is in the answer: ' . $leak);
	}
	foreach ($problems['rows'] as $row) {
		if (!in_array($row['program'], array_merge(MLS_PROBLEM_PROGRAMS, array('other')), true) || !in_array($row['level'], MLS_PROBLEM_LEVELS, true)
				|| !in_array($row['reason'], MLS_PROBLEM_REASONS, true) || array_keys($row) !== array('program', 'level', 'reason', 'subject', 'count', 'first', 'last')) {
			check(false, 'a row is compiled words, a count and two times', json_encode($row));
		}
	}

	// More kinds than rows: the rest is one count.
	$many = array();
	$many_config = array('parameters' => array(), 'tables' => array(), 'services' => array());
	for ($i = 0; $i < 60; $i++) {
		$many_config['services']['svc' . $i] = true;
		for ($j = 0; $j <= ($i < 40 ? 1 : 0); $j++) {
			$many[] = array('__REALTIME_TIMESTAMP' => (string)(($pnow - 60) * 1000000), 'SYSLOG_IDENTIFIER' => 'postfix/qmgr',
				'MESSAGE' => 'warning: connect to transport private/svc' . $i . ': Connection refused', '_UID' => '0');
		}
	}
	$capped = mls_problems($many, $pnow - 3600, $many_config, array(0));
	check(count($capped['rows']) === MLS_PROBLEM_MAX_ROWS && $capped['more'] === 20, 'at most 40 rows, the most frequent; the rest is one count', $capped['more']);
}

section('Queue: what is waiting, as numbers');
{
	$qnow = 1764500000;
	$q = function (string $queue, int $age, array $reasons) use ($qnow) {
		$rcpts = array();
		foreach ($reasons as $i => $reason) {
			$rcpts[] = array('address' => 'jane.doe' . $i . '@members.example.org') + ($reason === null ? array() : array('delay_reason' => $reason));
		}
		return json_encode(array('queue_name' => $queue, 'queue_id' => 'A1B2C3D4E5', 'arrival_time' => $qnow - $age, 'message_size' => 31337,
			'forced_expire' => false, 'sender' => 'john.roe@site.example.org', 'recipients' => $rcpts));
	};
	$lines = array(
		$q('active', 20, array(null)),
		$q('incoming', 5, array(null)),
		$q('hold', 600, array(null)),
		$q('maildrop', 30, array(null)),
		$q('deferred', 7200, array('connect to mx.receiver.example[203.0.113.9]:25: Connection refused')),
		$q('deferred', 3000, array('connect to mx.receiver.example[203.0.113.9]:25: Connection timed out', 'Host or domain name not found. Name service error for name=receiver.example type=MX: Host not found, try again')),
		$q('deferred', 100, array('host mx.receiver.example[203.0.113.9] said: 451 4.7.1 <jane.doe@members.example.org>: Recipient address rejected: Greylisted, see http://x')),
		$q('deferred', 100, array('host mx.receiver.example[203.0.113.9] said: 452 4.2.2 The email account that you tried to reach is over quota')),
		$q('deferred', 100, array('host mx.receiver.example[203.0.113.9] said: 450 4.1.8 <john.roe@site.example.org>: Sender address rejected')),
		$q('deferred', 100, array('Cannot start TLS: handshake failure')),
		$q('deferred', 100, array('mail transport unavailable')),
		$q('deferred', 100, array('temporary failure. Command output: could not reach the database')),
		$q('deferred', 100, array('something with no word, about jane.doe@members.example.org')),
		'not json at all',
		json_encode('a string'),
	);
	$queue = mls_queue($lines, $qnow);
	check($queue['counts'] === array('active' => 1, 'deferred' => 9, 'hold' => 1, 'incoming' => 1, 'other' => 1), 'messages are counted by queue', json_encode($queue['counts']));
	check($queue['deferred_reasons'] === array('configuration_error' => 1, 'connection_refused' => 1, 'connection_timed_out' => 1, 'host_not_found' => 1,
		'tls_failed' => 1, 'refused_by_receiver' => 1, 'greylisted' => 1, 'mailbox_full' => 1, 'handler_failed' => 1, 'other' => 1),
		'a deferred recipient waits for one compiled reason', json_encode($queue['deferred_reasons']));
	check($queue['oldest'] === 'under_4h' && $queue['truncated'] === false, 'the oldest message\'s age is a band, not a time', (string)$queue['oldest']);
	check(array_keys($queue) === array('counts', 'oldest', 'deferred_reasons', 'truncated'), 'and the answer has no row per message');
	$json = json_encode($queue);
	foreach (array('jane', 'john', 'example', '203.0.113', 'A1B2C3', '31337', 'Greylisted, see', (string)($qnow - 7200)) as $leak) {
		check(stripos($json, $leak) === false, 'nothing of a message is in the answer: ' . $leak);
	}
	check(mls_queue(array(), $qnow) === array('counts' => array_fill_keys(MLS_QUEUES, 0), 'oldest' => null,
		'deferred_reasons' => array_fill_keys(MLS_QUEUE_REASONS, 0), 'truncated' => false), 'an empty queue is zeros and no age');
	foreach (array(array(60, 'under_1h'), array(3600, 'under_4h'), array(14400, 'under_1d'), array(86400, 'over_1d'), array(-50, 'under_1h')) as $band) {
		check(mls_queue(array($q('active', $band[0], array(null))), $qnow)['oldest'] === $band[1], 'a message ' . $band[0] . ' seconds old is ' . $band[1]);
	}
}

harness_finish();
