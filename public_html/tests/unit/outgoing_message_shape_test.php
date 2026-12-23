<?php
/** @joinery-test
 * name: outgoing_message_shape
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */

/**
 * What a message the platform sends actually looks like on the wire.
 *
 * PHPMailer's own defaults decide these two headers unless something says
 * otherwise, and both of its defaults are wrong for this platform — so they are
 * pinned here, where a library upgrade or a refactor of SmtpMailer's constructor
 * would otherwise change what every recipient sees with nothing failing.
 *
 * @version 1.2 - "Name <address>" as text
 * @version 1.1 - a mail server on this machine
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/SmtpMailer.php'));
require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));

/** The full MIME text SmtpMailer would put on the wire for this message. */
function outgoing_mime(EmailMessage $m): string {
	$mailer = new SmtpMailer();
	$mailer->applyMessage($m);
	$mailer->preSend();
	return $mailer->getSentMIMEMessage();
}

// Non-ASCII in every place a charset decision shows up: display name, subject,
// and both bodies.
$mime = outgoing_mime((new EmailMessage())
	->from('a@example.com', 'Zoë Müller')->to('b@example.com')
	->subject('Tëst — em dash')
	->html('<div>Héllo “world” 🌍</div>')->text('Héllo “world” 🌍'));

// ---------------------------------------------------------------------------
section('The platform does not fingerprint its own mail');
// ---------------------------------------------------------------------------
// PHPMailer stamps "X-Mailer: PHPMailer <version>" when the field is left at its
// empty default. Person-to-person mail carrying a library's name and version
// tells the recipient nothing and tells a spam filter something.

check(stripos($mime, 'X-Mailer') === false, 'no X-Mailer header is emitted');
check(stripos($mime, 'PHPMailer') === false, 'and the library is not named anywhere in the message');

// ---------------------------------------------------------------------------
section('Outgoing mail is UTF-8');
// ---------------------------------------------------------------------------
// PHPMailer defaults to iso-8859-1 and does not transcode — it only labels — so
// the default ships UTF-8 bytes under a label that cannot describe them and the
// recipient reads mojibake. The label has to match what the platform stores.

check(substr_count(strtolower($mime), 'charset=utf-8') >= 2,
	'both body parts declare utf-8');
check(stripos($mime, 'iso-8859-1') === false,
	'and nothing in the message claims iso-8859-1');
check(strpos($mime, '=?utf-8?') !== false,
	'encoded-word headers (subject, display name) carry the same charset');

// ---------------------------------------------------------------------------
section('A name beside an address, as text');
foreach (array(
	array('Jo Smith', 'Jo Smith <jo@example.com>', 'a plain name stands as it is'),
	array("O'Brien-Lee & Co", "O'Brien-Lee & Co <jo@example.com>", 'so do an apostrophe, a hyphen and an ampersand'),
	array('Smith, Jo', '"Smith, Jo" <jo@example.com>', 'a comma would make two recipients of one: quoted'),
	array('Jo (work) "JS" \\ x', '"Jo (work) \\"JS\\" \\\\ x" <jo@example.com>', 'quotes and backslashes inside the quotes are escaped'),
	array("Jo\r\nBcc: x@example.com", '"Jo Bcc: x@example.com" <jo@example.com>', 'a line end becomes a space'),
	array('', 'jo@example.com', 'no name: the address alone'),
	array(null, 'jo@example.com', 'a missing one: the same'),
) as $case) {
	check(EmailMessage::addressText('jo@example.com', $case[0]) === $case[1], $case[2], EmailMessage::addressText('jo@example.com', $case[0]));
}
$smtp2go = new Smtp2GoProvider();
$payload = (new ReflectionMethod($smtp2go, 'buildPayload'))->invoke($smtp2go,
	(new EmailMessage())->from('news@example.com', 'Smith, Jo')->to('a@example.com')->subject('s')->text('t'));
check($payload['sender'] === '"Smith, Jo" <news@example.com>', 'SMTP2GO is given the sender\'s name quoted', $payload['sender']);
$to = (new ReflectionMethod($smtp2go, 'formatAddresses'))->invoke(null, array(array('email' => 'a@example.com', 'name' => 'Doe, Jane'),
	array('email' => 'b@example.com', 'name' => ''), array('email' => '')));
check($to === array('"Doe, Jane" <a@example.com>', 'b@example.com'), 'and the recipients\'', json_encode($to));

section('A mail server on this machine');
// ---------------------------------------------------------------------------
// It is spoken to in the clear by name or by address: its certificate names its
// public name, so an upgrade against the address fails every send.

$auto_tls = function (string $host, ?string $encryption = null): bool {
	$config = new SmtpConfig();
	$config->host = $host;
	$config->encryption = $encryption;
	return (new SmtpMailer($config))->SMTPAutoTLS;
};
check(!$auto_tls('127.0.0.1') && !$auto_tls('::1') && !$auto_tls('[::1]'), 'its loopback address asks for no upgrade');
check($auto_tls('smtp.example.com') && $auto_tls('10.0.0.5'), 'any other server is still upgraded where it offers it');
check($auto_tls('127.0.0.1', 'tls'), 'an encryption chosen by hand stands');

harness_finish();
