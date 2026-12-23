<?php
/** @joinery-test
 * name: connected_mailbox_send
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * ConnectedMailboxProvider when a send does not go out.
 *
 *   - the message goes back with the From it came with, whichever way the send
 *     failed, so the fallback service sends it as the site and not as a Gmail
 *     address it may not use;
 *   - only an answer that refuses the sign-in marks the account for Reconnect
 *     (which stops every later message); one that refuses a message does not.
 *
 * The answers come from a mail server this test starts on the loopback, so what
 * is read is what PHPMailer makes of them. No other machine is spoken to.
 *
 * Run: php tests/run.php --only=tests/email/connected_mailbox_send_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getComposerAutoloadPath());
if (!class_exists('InboundImapAccount')) {
	harness_skip('the connected account service', 'the mailbox plugin is not active');
	harness_finish();
}

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** A message the connected account's mailer cannot be given. */
class CmsBrokenOnce extends EmailMessage {
	public $broken = true;
	public function getRecipients() {
		if ($this->broken) { $this->broken = false; throw new RuntimeException('no recipients to be had'); }
		return parent::getRecipients();
	}
}

/** An account that only notes what is done to it. */
class CmsAccount extends InboundImapAccount {
	public $marked = 0;
	public $status = '';
	public function isOAuth(): bool { return true; }
	public function markNeedsReauth(): void { $this->marked++; }
	public function recordStatus(string $status): void { $this->status = $status; }
}

/** A saved account, chosen as the site's connected account. */
function cms_account(array $fields): InboundImapAccount {
	$account = new InboundImapAccount(NULL);
	$account->set('iia_label', 'Connected send test');
	$account->set('iia_provider_key', 'imap_gmail');
	$account->set('iia_username', 'owner@gmail.example');
	foreach ($fields as $name => $value) { $account->set($name, $value); }
	if (!isset($fields['iia_auth_method'])) { $account->setPassword('app password'); }
	$account->save();
	harness_defer(function () use ($account) { $account->permanent_delete(); });
	harness_set_setting_mem(ConnectedMailboxProvider::SETTING_ACCOUNT, (string)$account->key);
	return $account;
}

function cms_message(EmailMessage $message): EmailMessage {
	return $message->from('news@site.example', 'The Site')->to('to@example.com')->subject('Hello')->text('Hi');
}

/** What a send meets at a mail server that gives $sign_in, then $data: [ErrorInfo, the refused sign-in]. */
function cms_answers(string $sign_in, string $data = '250 2.0.0 Ok'): array {
	$server = <<<'SERVER'
$s = stream_socket_server('tcp://127.0.0.1:0');
echo substr(strrchr(stream_socket_get_name($s, false), ':'), 1), "\n";
$c = stream_socket_accept($s, 20);
$say = function ($line) use ($c) { fwrite($c, $line . "\r\n"); };
$say('220 test');
while (($line = fgets($c)) !== false) {
	$word = strtoupper(substr(trim($line), 0, 4));
	if ($word === 'EHLO') { $say("250-test\r\n250 AUTH LOGIN"); }
	elseif ($word === 'AUTH') { $say('334 VXNlcm5hbWU6'); fgets($c); $say('334 UGFzc3dvcmQ6'); fgets($c); $say($argv[1]); }
	elseif ($word === 'DATA') { $say('354 go'); while (($d = fgets($c)) !== false && trim($d) !== '.'); $say($argv[2]); }
	elseif ($word === 'QUIT') { $say('221 bye'); break; }
	else { $say('250 2.1.0 Ok'); }
}
SERVER;
	$process = proc_open(array(PHP_BINARY, '-r', $server, $sign_in, $data), array(1 => array('pipe', 'w')), $pipes);
	$config = new SmtpConfig();
	$config->host = '127.0.0.1';
	$config->port = (int)trim((string)fgets($pipes[1]));
	$config->encryption = 'none';
	$config->authMode = SmtpConfig::AUTH_PASSWORD;
	$config->username = 'owner@gmail.example';
	$config->password = 'x';
	$mailer = new SmtpMailer($config);
	$mailer->applyMessage(cms_message(new EmailMessage()));
	$sent = $mailer->send();
	fclose($pipes[1]);
	proc_terminate($process);
	proc_close($process);
	return array($sent ? '' : (string)$mailer->ErrorInfo, $mailer->signInRefusal());
}

section('A send that fails gives the message back as it came');

cms_account(array('iia_auth_method' => InboundImapAccount::AUTH_OAUTH2));
$message = cms_message(new EmailMessage());
check((new ConnectedMailboxProvider())->send($message) === false, 'an account that may not send refuses the message');
check($message->getFrom() === 'news@site.example' && $message->getFromName() === 'The Site',
	'and its From is the site\'s again', $message->getFrom() . ' / ' . $message->getFromName());

cms_account(array('iia_provider_key' => 'imap_generic'));
$message = cms_message(new EmailMessage())->from('news@site.example');
check((new ConnectedMailboxProvider())->send($message) === false && $message->getFrom() === 'news@site.example'
	&& $message->getFromName() === null, 'an account with no mail server to send by: the same, a missing name stays missing');

cms_account(array());
$message = cms_message(new CmsBrokenOnce());
$thrown = '';
try { (new ConnectedMailboxProvider())->send($message); } catch (RuntimeException $e) { $thrown = $e->getMessage(); }
check($thrown !== '' && $message->getFrom() === 'news@site.example' && $message->getFromName() === 'The Site',
	'a send that throws: the same', $thrown . ' / ' . $message->getFrom());

section('The fallback service sends it as the site');

$history = array();
$stack = HandlerStack::create(new MockHandler(array(new Response(200, array(), json_encode(array('MessageId' => 'abc'))))));
$stack->push(Middleware::history($history));
ProviderHttp::useTestHandler($stack);
harness_defer(function () { ProviderHttp::useTestHandler(null); });
harness_set_setting_mem('ses_access_key_id', 'AKIDTESTKEY');
harness_set_setting_mem('ses_secret_access_key', 'secretTESTKEY');
harness_set_setting_mem('ses_region', 'eu-west-2');
harness_set_setting_mem('email_service', 'connected_account');
harness_set_setting_mem('email_fallback_service', 'ses');
EmailSender::registerDirectAttempt(function () { return array('delivered' => array(), 'remaining' => array()); });
$sent = (new ReflectionMethod('EmailSender', 'deliver'))->invoke(new EmailSender(), cms_message(new CmsBrokenOnce()), null);
$body = isset($history[0]) ? json_decode((string)$history[0]['request']->getBody(), true) : array();
check($sent === true && ($body['FromEmailAddress'] ?? '') === 'The Site <news@site.example>',
	'the second service is given the site\'s From, not the connected account\'s', json_encode($body['FromEmailAddress'] ?? null));

section('What a mail server says, and whether a reconnect would mend it');

$classify = new ReflectionMethod('ConnectedMailboxProvider', 'classifyFailure');
$cases = array(
	array("535-5.7.8 Username and Password not accepted. For more information, go to\r\n535 5.7.8  https://support.google.com/mail/?p=BadCredentials", '',
		1, '', 'Google does not accept the password'),
	array('534 5.7.9 Application-specific password required.', '', 1, '', 'Google wants an app password'),
	array('535 5.7.3 Authentication unsuccessful', '', 1, '', 'Microsoft does not accept the sign-in'),
	array('535 5.7.139 Authentication unsuccessful, SmtpClientAuthentication is disabled for the Tenant.', '', 1, '',
		'Microsoft: signing in by SMTP is off for the organisation'),
	array('334 eyJzdGF0dXMiOiI0MDEiLCJzY2hlbWVzIjoiYmVhcmVyIn0=', '', 1, '', 'a token is refused'),
	array('454 4.7.0 Too many login attempts, please try again later.', '', 0, 'rate', 'too many sign-ins in a short time: wait, nothing to reconnect'),
	array('235 2.7.0 Accepted', "550-5.7.1 Our system has detected that this message is\r\n550 5.7.1 likely unsolicited mail.", 0, '',
		'one message refused as spam'),
	array('235 2.7.0 Accepted', '550 5.7.26 This mail has been blocked because the sender is unauthenticated.', 0, '',
		'one message refused for its sender\'s authentication'),
	array('235 2.7.0 Accepted', '550 5.7.1 Blocked by corporate policy', 0, '', 'one refused by policy: no word of a rate limit either'),
	array('235 2.7.0 Accepted', '550 5.7.60 SMTP; Client does not have permissions to send as this sender', 0, '',
		'Microsoft: signed in, but may not send as that address'),
	array('235 2.7.0 Accepted', '530 5.7.57 SMTP; Client was not authenticated to send anonymous mail during MAIL FROM', 1, '',
		'Microsoft: the session is not signed in'),
	array('235 2.7.0 Accepted', '550 5.4.5 Daily user sending quota exceeded.', 0, 'rate', 'the day\'s limit is reached'),
);
foreach ($cases as $case) {
	list($sign_in, $data, $marked, $status, $label) = $case;
	list($error, $refusal) = cms_answers($sign_in, $data);
	$account = new CmsAccount(NULL);
	$classify->invoke(null, $account, $error, $refusal);
	check($error !== '' && $account->marked === $marked && ($status === '' ? $account->status === '' : strpos($account->status, $status) !== false),
		$label . ': ' . ($marked ? 'reconnect' : ($status === '' ? 'the account stays as it is' : 'the page says it is rate-limited')),
		'marked ' . $account->marked . ', status "' . $account->status . '", error "' . $error . '", sign-in "' . $refusal . '"');
}
$account = new CmsAccount(NULL);
$classify->invoke(null, $account, 'SMTP connect() failed. https://github.com/PHPMailer/PHPMailer/wiki/Troubleshooting', null);
check($account->marked === 0, 'a server that is not there says nothing about the sign-in');

harness_finish();
