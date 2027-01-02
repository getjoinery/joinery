<?php
/** @joinery-test
 * name: mailbox_postfix_acceptance_limits
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/mailbox/provisioning/install_email.sh, public_html/plugins/mailbox/provisioning/provision_relay.sh, public_html/plugins/mailbox/provisioning/relay-sealer/*.go]
 */
/**
 * What Postfix must be told on every machine that receives mail, because its own
 * defaults are wrong for us and nothing fails loudly when they are left.
 *
 * Size. Postfix refuses a message over 10,240,000 bytes unless told otherwise,
 * while the router stores and the relay sealer seals up to 25 MiB. A sender of
 * a 15 MB message was refused by a limit nobody chose. The limit Postfix is
 * given has to be the cap the code behind it enforces: larger, and Postfix
 * accepts mail the handler then refuses after the sender has gone.
 *
 * Recipients. The lookup names every address the machine takes, so the rule has
 * to end in a refusal: what the lookup has no answer for is nobody's here.
 *
 * Room. Postfix takes mail down to some 40 MB of free disk, where the database
 * beside it has stopped already, and Ubuntu installs it with no limit on a
 * system account's mail file. That limit may never be under the message size:
 * Postfix then delivers no local mail at all.
 *
 * Line endings. A Postfix that lets a bare line feed end a message can be made
 * to accept a second message, with a forged sender, hidden inside the first
 * (SMTP smuggling, CVE-2023-51764). smtpd_forbid_bare_newline closes it and is
 * off by default before Postfix 3.9.
 *
 * Blocklist answers. `reject_rbl_client zen.spamhaus.org` refuses a sender on
 * ANY answer, and Spamhaus answers 127.255.255.x to a resolver it will not
 * serve. A box in that state would refuse every sender. Each list has to be
 * followed by the answers that mean "listed", and a box Spamhaus is not
 * answering has to say so, because with the filter nothing else would.
 *
 * Sending family. Mail a box sends leaves over IPv4, on a site box as on the
 * relay: a box's IPv6 address has no reverse DNS and no SPF entry, and
 * receivers refuse mail from it. The setup check reads the setting back.
 *
 * Run:  php plugins/mailbox/tests/postfix_acceptance_limits_test.php
 *
 * @version 1.5 - one recipient at a time; a relay's listed domains stand for themselves
 * @version 1.4
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');

harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));

$dir     = __DIR__ . '/../';
$site    = (string)@file_get_contents($dir . 'provisioning/install_email.sh');
$relay   = (string)@file_get_contents($dir . 'provisioning/provision_relay.sh');
$router  = (string)@file_get_contents($dir . 'includes/InboundEmailRouter.php');
$sealer  = (string)@file_get_contents($dir . 'provisioning/relay-sealer/main.go');

section('The size Postfix accepts is the size the code behind it keeps');

check($site !== '' && $relay !== '' && $router !== '' && $sealer !== '', 'the four sources are readable');

$router_cap = preg_match('/strlen\(\$raw_email\)\s*>\s*(\d+)\s*\*\s*1024\s*\*\s*1024/', $router, $m) === 1 ? (int)$m[1] * 1024 * 1024 : 0;
$sealer_cap = preg_match('/maxMessageMiB\s*=\s*(\d+)/', $sealer, $m) === 1 ? (int)$m[1] * 1024 * 1024 : 0;
check($router_cap > 0, 'the router states its size cap', (string)$router_cap);
check($sealer_cap > 0, 'the relay sealer states its size cap', (string)$sealer_cap);

$site_limit  = preg_match('/^postconf_set "message_size_limit" "(\d+)"/m', $site, $m) === 1 ? (int)$m[1] : 0;
$relay_limit = preg_match('/^postconf_set "message_size_limit" "(\d+)"/m', $relay, $m) === 1 ? (int)$m[1] : 0;
check($site_limit === $router_cap, 'a site box tells Postfix the router\'s cap', $site_limit . ' vs ' . $router_cap);
check($relay_limit === $sealer_cap, 'a relay tells Postfix the sealer\'s cap', $relay_limit . ' vs ' . $sealer_cap);

section('A nearly full disk puts mail off, and one file never fills it');

foreach (array('a site box' => array($site, $site_limit), 'a relay' => array($relay, $relay_limit)) as $who => list($script, $message_limit)) {
	$floor = preg_match('/^postconf_set "queue_minfree" "(\d+)"/m', $script, $m) === 1 ? (int)$m[1] : 0;
	check($floor === DiskAllowance::FLOOR_BYTES, $who . ' asks senders to try later below the floor the mail store keeps',
		$floor . ' vs ' . DiskAllowance::FLOOR_BYTES);
	check($floor > 1.5 * $message_limit, $who . '\'s floor is over the one Postfix keeps by itself');
	$mailbox = preg_match('/^postconf_set "mailbox_size_limit" "(\d+)"/m', $script, $m) === 1 ? (int)$m[1] : 0;
	check($mailbox >= $message_limit && $mailbox > 0, $who . ' bounds a system account\'s mail file, never under the message size',
		$mailbox . ' vs ' . $message_limit);
}
check(DiskAllowance::FLOOR_BYTES < DiskSpace::DEFAULT_FLOOR_BYTES, 'and mail is put off after uploads are, not before');

section('A bare line feed cannot end a message');

check(preg_match('/^\s*postconf_set "smtpd_forbid_bare_newline" "yes"/m', $site) === 1,
    'a site box turns the smuggling guard on');
check(preg_match('/^\s*postconf_set "smtpd_forbid_bare_newline" "yes"/m', $relay) === 1,
    'a relay turns the smuggling guard on');

section('A sender is refused only on a real Spamhaus listing, and a recipient the lookup does not name');

$restrictions = array(
	'a site box' => preg_match('/^\s*postconf_set "smtpd_recipient_restrictions" "([^"]*)"/m', $site, $m) === 1 ? $m[1] : '',
	'a relay'    => preg_match('/^postconf_set "smtpd_recipient_restrictions" "([^"]*)"/m', $relay, $m) === 1 ? $m[1] : '',
);
foreach ($restrictions as $who => $line) {
	check($line !== '', $who . ' sets its recipient restrictions');
	check(preg_match('/check_recipient_access [^,]+, reject$/', $line) === 1,
		$who . ' refuses a recipient its lookup has no answer for', $line);
	check(strpos($line, 'reject_rbl_client zen.spamhaus.org=127.0.0.[2..11],') !== false,
		$who . ' refuses a connecting address only on a zen listing');
	check(strpos($line, 'reject_rhsbl_helo dbl.spamhaus.org=127.0.1.[2..99],') !== false,
		$who . ' refuses a HELO name only on a dbl listing');
	check(strpos($line, 'reject_rhsbl_sender dbl.spamhaus.org=127.0.1.[2..99],') !== false,
		$who . ' refuses a sender domain only on a dbl listing');
	check(preg_match('/spamhaus\.org(?!=)/', $line) === 0,
		$who . ' names no Spamhaus list without its answer filter', $line);
	check(strpos($line, 'spamhaus') < strpos($line, 'check_recipient_access'),
		$who . ' asks the blocklist before the recipient lookup');
}

section('A box Spamhaus is not answering says so');

$listed = InboundEmailSetupCheck::spamhausResult(array('127.0.0.10', '127.0.0.2', '127.0.0.4'));
check($listed['id'] === 'host.spamhaus' && $listed['status'] === InboundEmailSetupCheck::PASS,
	'the test entry answering 127.0.0.2 passes');
foreach (array(
	'a declined resolver' => array('127.255.255.254'),
	'an empty answer'     => array(),
	'a failed lookup'     => null,
) as $what => $answer) {
	$row = InboundEmailSetupCheck::spamhausResult($answer);
	check($row['status'] === InboundEmailSetupCheck::WARN && $row['summary'] === 'Spamhaus is not answering this box.',
		$what . ' warns that Spamhaus is not answering', $row['status'] . ': ' . $row['summary']);
	check($row['severity'] === InboundEmailSetupCheck::RECOMMENDED,
		$what . ' is a warning, never a required failure');
}
foreach (array('answering' => InboundEmailSetupCheck::PASS, 'refused' => InboundEmailSetupCheck::WARN,
	'no_answer' => InboundEmailSetupCheck::WARN) as $answer => $want) {
	$row = InboundEmailSetupCheck::relaySpamhausResult($answer, 'mx.example.test');
	check($row !== null && $row['id'] === 'host.relay_spamhaus' && $row['status'] === $want,
		'a relay answering "' . $answer . '" is shown as ' . $want, $row['summary'] ?? '');
	check(strpos((string)@file_get_contents($dir . 'provisioning/relay-sealer/relay_apply.go'), '= "' . $answer . '"') !== false,
		'and "' . $answer . '" is a word the relay says');
}
check(InboundEmailSetupCheck::relaySpamhausResult('', 'mx.example.test') === null,
	'a relay too old to say gets no row');
check(preg_match('/const spamhausTestName = "' . preg_quote(InboundEmailSetupCheck::SPAMHAUS_TEST_NAME, '/') . '"/',
	(string)@file_get_contents($dir . 'provisioning/relay-sealer/relay_apply.go')) === 1,
	'a relay asks the same test entry');

section('Mail to two people of one domain reaches both');

// flags=D writes the recipient into the message. Postfix runs no program with that flag for
// two recipients at once, and its own limit is 50: such mail waited, and went to neither.
foreach (array('a site box' => $site, 'a relay' => $relay) as $who => $script) {
	check(preg_match('/^(?:JOINERY_DEF|[A-Z_]+)="joinery unix [^"]*pipe flags=D/m', $script) === 1
		&& preg_match('/^postconf_set "joinery_destination_recipient_limit" "1"$/m', $script) === 1,
		$who . ' hands its program one recipient at a time');
}

section('A relay receives for the names it lists, not for those below them');

check(preg_match('/^postconf_set "parent_domain_matches_subdomains" ""$/m', $relay) === 1, 'a listed domain stands for itself');
check(preg_match('/outboundTransports = \[\]string\{"default_transport", "relay_transport"\}/',
	(string)@file_get_contents($dir . 'provisioning/relay-sealer/relay_outbound.go')) === 1, 'and both of its ways out are closed');

section('A +tag is accepted only through the handler alias rule');

// Ubuntu's stock Postfix has recipient_delimiter = +, and with it the recipient access
// map answers plain+anything@ from plain@'s entry: accepted at SMTP time, then dropped
// by the sealer, which is a bounce to a sender who may be forged. A relay empties it.
check(preg_match('/^postconf_set "recipient_delimiter" ""$/m', $relay) === 1,
	'a relay turns address-extension stripping off');
check(preg_match('/^RELAY_VERSION="(\d+\.\d+)"/m', $relay, $m) === 1 && version_compare($m[1], '3.10', '>='),
	'and the relay that does so is 3.10 or later', $m[1] ?? '');

section('Mail a site sends leaves over IPv4');
check(preg_match('/^postconf_set "smtp_address_preference" "ipv4"/m', $site) === 1, 'a site box tells Postfix to send over IPv4');
check(strpos($relay, 'smtp_address_preference') === false
	&& strpos((string)@file_get_contents($dir . 'provisioning/relay-sealer/merge.go'), 'closeOutbound()') !== false,
	'a relay needs no preference: it sends nothing, and every merge closes its outbound port 25');
$check_src = (string)@file_get_contents($dir . 'includes/InboundEmailSetupCheck.php');
check(strpos($check_src, "'host.outbound_ipv4'") !== false && strpos($check_src, "postconf -h smtp_address_preference") !== false,
	'the setup check reads the preference back and names a box that would send over IPv6');

harness_finish();
