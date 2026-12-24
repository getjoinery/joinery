<?php
/** @joinery-test
 * name: refused_addresses
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/includes/RefusedAddresses.php, public_html/data/refused_addresses_class.php, public_html/tasks/RefusedAddressCheck.php, public_html/logic/email_try_again_logic.php, public_html/includes/email_providers/*.php]
 */
/**
 * Which addresses the site's email service will not deliver to: how each
 * service's list is read, what the daily check keeps, and trying an address
 * again. Every service answers over ProviderHttp's mocked transport. No network.
 * On the test database: a made-up list would clear a real service's rows.
 *
 * Run: php tests/run.php --filter=refused_addresses
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('adm/logic/admin_user_logic.php'));
require_once(PathHelper::getIncludePath('logic/email_try_again_logic.php'));
require_once(PathHelper::getIncludePath('tasks/RefusedAddressCheck.php'));

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

if (session_status() === PHP_SESSION_NONE) {
	@session_start();
}

$history = array();
/** The service's next answers, in order: a body, or [status, body]. */
$answers = function (array $queue) use (&$history) {
	$history = array();
	$stack = HandlerStack::create(new MockHandler(array_map(function ($a) {
		list($status, $body) = isset($a[0]) && is_int($a[0]) ? $a : array(200, $a);
		return new Response($status, array('Content-Type' => 'application/json'), json_encode($body));
	}, $queue)));
	$stack->push(Middleware::history($history));
	ProviderHttp::useTestHandler($stack);
};
/** What was asked: 'GET /path?query'. */
$asked = function (int $i) use (&$history): string {
	$r = $history[$i]['request'] ?? null;
	return $r ? $r->getMethod() . ' ' . $r->getRequestTarget() : '';
};
$sent_body = function (int $i) use (&$history) { return json_decode((string)$history[$i]['request']->getBody(), true); };
/** The list as 'address reason time detail' lines, or the refusal's sentence. */
$read = function (string $class, int $since = 0): array {
	try {
		$out = array();
		foreach ($class::refusedAddresses($since) as $e) {
			$out[] = trim($e['address'] . ' ' . $e['reason'] . ' ' . $e['time'] . ' ' . $e['detail']);
		}
		return $out;
	} catch (RefusedListException $e) {
		return array('refused: ' . $e->getMessage());
	}
};
$use = function (string $service, array $settings) {
	harness_set_setting_mem('email_service', $service);
	foreach ($settings as $name => $value) {
		harness_set_setting_mem($name, $value);
	}
};
ProviderHttp::useTestSleep(function ($s) {});
harness_set_setting_mem('email_dry_run', '1');   // a changed address is told so by mail

$db = DbConnector::get_instance()->get_db_link();
$state = (string)$db->query("SELECT stg_value FROM stg_settings WHERE stg_name = 'refused_addresses_state'")->fetchColumn();
$mine = array();
harness_defer(function () use (&$mine, $state) {
	ProviderHttp::useTestHandler(null);
	ProviderHttp::useTestSleep(null);
	Setting::put('refused_addresses_state', $state);
	foreach ($mine as $address) {
		foreach (new MultiRefusedAddress(array('rfa_address' => $address)) as $row) { $row->permanent_delete(); }
	}
});

section('SMTP2GO');
$use('smtp2go', array('smtp2go_api_key' => 'api-TEST'));
$answers(array(
	array('data' => array('continue_token' => 'next1', 'results' => array(
		array('email_address' => 'a@example.com', 'reason' => 'bounce', 'block_description' => '550 no such user', 'timestamp' => '2026-11-14 07:54:45')))),
	array('data' => array('continue_token' => null, 'results' => array(
		array('email_address' => 'b@example.com', 'reason' => 'spam', 'block_description' => '', 'timestamp' => '2026-11-15 07:54:45'),
		array('email_address' => 'c@example.com', 'reason' => 'manual', 'timestamp' => '2026-11-16 07:54:45')))),
));
$got = $read('Smtp2GoProvider');
check($got === array('a@example.com bounced 2026-11-14 07:54:45 550 no such user', 'b@example.com complained 2026-11-15 07:54:45', 'c@example.com blocked 2026-11-16 07:54:45'),
	'two pages, each with its reason', json_encode($got));
check($asked(0) === 'POST /v3/suppression/view' && ($sent_body(0)['start_date'] ?? '') < '2001' && ($sent_body(1)['continue_token'] ?? '') === 'next1',
	'from the beginning, and on with the token it gave', json_encode($sent_body(1)));
$answers(array(array(400, array('data' => array('error' => 'This API key does not have the appropriate permission to call this endpoint')))));
$got = $read('Smtp2GoProvider');
check(strpos($got[0], 'give it the Suppressions permission') !== false, 'a sending key: the sentence names the permission', $got[0]);
check((Smtp2GoProvider::ENDPOINTS_USED['/suppression/view'][1] ?? '') === 'Suppressions', 'and the settings page lists it');

section('Mailgun');
$use('mailgun', array('mailgun_domain' => 'mg.example.com', 'mailgun_api_key' => 'key-TEST', 'mailgun_eu_api_link' => '', 'defaultemail' => 'site@mg.example.com'));
$fail = function (string $to, string $reason, array $more = array()) {
	return array('event' => 'failed', 'severity' => 'permanent', 'reason' => $reason, 'recipient' => $to, 'timestamp' => 1763106885.12, 'delivery-status' => $more);
};
$answers(array(
	array('items' => array(
		$fail('a@example.com', 'bounce', array('code' => 550, 'message' => '5.1.1 user unknown')),
		$fail('b@example.com', 'generic', array('code' => 554, 'message' => 'Access denied', 'bounce-type' => 'soft')),
		$fail('c@example.com', 'suppress-complaint'),
		$fail('d@example.com', 'generic', array('code' => 550, 'message' => 'no mailbox', 'bounce-type' => 'hard'))),
		'paging' => array('next' => 'https://api.mailgun.net/v3/mg.example.com/events/TOKEN1')),
	array('items' => array(), 'paging' => array('next' => 'https://api.mailgun.net/v3/mg.example.com/events/TOKEN2')),
	array('items' => array(array('event' => 'complained', 'recipient' => 'e@example.com', 'timestamp' => 1763106885)),
		'paging' => array('next' => 'https://elsewhere.example/v3/mg.example.com/events/TOKEN3')),
	array('items' => array()),
));
$got = $read('MailgunProvider', 1763000000);
check($got === array('a@example.com bounced 2025-11-14 07:54:45 550 5.1.1 user unknown', 'c@example.com complained 2025-11-14 07:54:45 suppress-complaint',
	'd@example.com bounced 2025-11-14 07:54:45 550 no mailbox', 'e@example.com complained 2025-11-14 07:54:45'),
	'bounces and complaints; a message refused for another reason says nothing about the address', json_encode($got));
check(strpos($asked(0), 'GET /v3/mg.example.com/events?') === 0 && strpos($asked(0), 'begin=1763000000') !== false && strpos($asked(0), 'severity=permanent') !== false
	&& $asked(1) === 'GET /v3/mg.example.com/events/TOKEN1' && strpos($asked(2), 'event=complained') !== false, 'events since the last read, page after page', $asked(0));
check((string)$history[3]['request']->getUri()->getHost() === 'api.mailgun.net', 'the key goes to Mailgun only, whatever the next page\'s address says');
$answers(array(array(401, array('message' => 'Forbidden'))));
check(strpos($read('MailgunProvider')[0], 'refused: Mailgun would not say') === 0, 'a key it rejects is an error, not an empty list');

section('Postmark, SendGrid, Brevo, Resend, Amazon SES');
$use('postmark', array('postmark_server_token' => 'pm-TEST', 'postmark_message_stream' => 'outbound'));
$answers(array(array('Suppressions' => array(
	array('EmailAddress' => 'a@example.com', 'SuppressionReason' => 'HardBounce', 'CreatedAt' => '2026-11-14T08:58:33-05:00'),
	array('EmailAddress' => 'b@example.com', 'SuppressionReason' => 'SpamComplaint', 'CreatedAt' => '2026-11-14T08:58:33-05:00'),
	array('EmailAddress' => 'c@example.com', 'SuppressionReason' => 'ManualSuppression', 'CreatedAt' => '2026-11-14T08:58:33-05:00')))));
$got = $read('PostmarkProvider');
check($got === array('a@example.com bounced 2026-11-14 13:58:33', 'b@example.com complained 2026-11-14 13:58:33', 'c@example.com blocked 2026-11-14 13:58:33')
	&& $asked(0) === 'GET /message-streams/outbound/suppressions/dump', 'Postmark: the stream\'s suppressions, its time in UTC', json_encode($got));

$use('sendgrid', array('sendgrid_api_key' => 'SG.TEST', 'sendgrid_region' => ''));
$full = array_fill(0, 500, array('created' => 1763106885, 'email' => 'x@example.com', 'reason' => 'gone', 'status' => '5.1.1'));
$answers(array($full, array(array('created' => 1763106885, 'email' => 'a@example.com', 'reason' => '550 unknown')),
	array(array('created' => 1763106885, 'email' => 'b@example.com', 'ip' => '10.0.0.1'))));
$got = $read('SendGridProvider');
check(count($got) === 502 && $got[500] === 'a@example.com bounced 2025-11-14 07:54:45 550 unknown' && $got[501] === 'b@example.com complained 2025-11-14 07:54:45'
	&& strpos($asked(1), 'offset=500') !== false, 'SendGrid: bounces page after page, then spam reports', json_encode(array_slice($got, 500)));
$answers(array(array(403, array('errors' => array(array('message' => 'access forbidden'))))));
check(strpos($read('SendGridProvider')[0], 'give it access to Suppressions') !== false, 'and which access a limited key lacks');

$use('brevo', array('brevo_api_key' => 'xkeysib-TEST'));
$answers(array(array('count' => 2, 'contacts' => array(
	array('email' => 'a@example.com', 'blockedAt' => '2026-05-01T12:30:00Z', 'reason' => array('code' => 'hardBounce', 'message' => 'Hard bounce')),
	array('email' => 'b@example.com', 'blockedAt' => '2026-05-01T12:30:00Z', 'reason' => array('code' => 'unsubscribedViaEmail', 'message' => 'Unsubscribed'))))));
$got = $read('BrevoProvider');
check($got === array('a@example.com bounced 2026-05-01 12:30:00 Hard bounce', 'b@example.com unsubscribed 2026-05-01 12:30:00 Unsubscribed'), 'Brevo: its blocked contacts', json_encode($got));

$use('resend', array('resend_api_key' => 're_TEST'));
$answers(array(
	array('has_more' => true, 'data' => array(array('id' => 's1', 'email' => 'a@example.com', 'origin' => 'bounce', 'created_at' => '2026-10-06 23:47:56.678+00'))),
	array('has_more' => false, 'data' => array(array('id' => 's2', 'email' => 'b@example.com', 'origin' => 'complaint', 'created_at' => '2026-10-06T23:47:56.678Z')))));
$got = $read('ResendProvider');
check($got === array('a@example.com bounced 2026-10-06 23:47:56', 'b@example.com complained 2026-10-06 23:47:56') && strpos($asked(1), 'after=s1') !== false,
	'Resend: page after page', json_encode($got));
$answers(array(array(401, array('name' => 'restricted_api_key', 'message' => 'This API key is restricted to only send emails'))));
check(strpos($read('ResendProvider')[0], 'Full access') !== false, 'and a sending key is told what reads them');

$use('ses', array('ses_access_key_id' => 'AKIDTEST', 'ses_secret_access_key' => 'secret', 'ses_region' => 'eu-west-2'));
$answers(array(
	array('NextToken' => 'tok/1=', 'SuppressedDestinationSummaries' => array(array('EmailAddress' => 'a@example.com', 'LastUpdateTime' => 1763106885.5, 'Reason' => 'BOUNCE'))),
	array('SuppressedDestinationSummaries' => array(array('EmailAddress' => 'b@example.com', 'LastUpdateTime' => 1763106885, 'Reason' => 'COMPLAINT')))));
SesProvider::useTestClock(function () { return 1763106885; });
$got = $read('SesProvider');
SesProvider::useTestClock(null);
check($got === array('a@example.com bounced 2025-11-14 07:54:45', 'b@example.com complained 2025-11-14 07:54:45'), 'Amazon SES: page after page', json_encode($got));
$expect = AwsSigV4::signHeaders(array('method' => 'GET', 'host' => 'email.eu-west-2.amazonaws.com', 'path' => '/v2/email/suppression/addresses',
	'query' => array('PageSize' => 1000, 'NextToken' => 'tok/1='), 'headers' => array(), 'payload_hash' => hash('sha256', ''), 'service' => 'ses', 'region' => 'eu-west-2',
	'access_key' => 'AKIDTEST', 'secret_key' => 'secret', 'time' => 1763106885, 'double_encode_path' => true));
check($asked(1) === 'GET /v2/email/suppression/addresses?PageSize=1000&NextToken=tok%2F1%3D'
	&& $history[1]['request']->getHeaderLine('Authorization') === $expect['Authorization'], 'the page asked for is part of what is signed', $asked(1));
$answers(array(array(403, array('__type' => 'AccessDeniedException', 'message' => 'not authorized'))));
check(strpos($read('SesProvider')[0], 'ses:ListSuppressedDestinations') !== false, 'and a limited key is told what to allow');

section('A 200 that is not the service\'s answer is an error, never an empty list');
foreach (array('smtp2go' => 'Smtp2GoProvider', 'mailgun' => 'MailgunProvider', 'postmark' => 'PostmarkProvider', 'sendgrid' => 'SendGridProvider',
	'brevo' => 'BrevoProvider', 'resend' => 'ResendProvider', 'ses' => 'SesProvider') as $service => $class) {
	$use($service, array());
	ProviderHttp::useTestHandler(HandlerStack::create(new MockHandler(array(new Response(200, array('Content-Type' => 'text/html'), '<html>Sign in to the network</html>')))));
	$got = $read($class);
	check(count($got) === 1 && strpos($got[0], 'refused: ') === 0, $class::getLabel(), json_encode($got));
}

section('The daily check keeps the addresses some account has');
$use('postmark', array());
$bounced = make_user('RfaBounced');
$spam = make_user('RfaSpam');
$fine = make_user('RfaFine');
$at = function (User $u): string { return strtolower((string)$u->get('usr_email')); };
$mine = array($at($bounced), $at($spam), $at($fine), 'rfa-stranger-' . getmypid() . '@example.com');
$dump = function (array $rows): array {
	return array('Suppressions' => array_map(function ($r) { return array('EmailAddress' => $r[0], 'SuppressionReason' => $r[1], 'CreatedAt' => $r[2] ?? '2026-11-14T08:00:00Z'); }, $rows));
};
$providers_of = function (string $address): array {
	$out = array();
	foreach (new MultiRefusedAddress(array('rfa_address' => $address), array('rfa_provider' => 'ASC')) as $row) { $out[] = $row->get('rfa_provider'); }
	return $out;
};
$answers(array($dump(array(array(strtoupper($at($bounced)), 'HardBounce'), array($at($spam), 'SpamComplaint'), array($mine[3], 'HardBounce')))));
$r = (new RefusedAddressCheck())->run(array());
check($r['status'] === 'success' && strpos($r['message'], '2 newly refused') === 0, 'two are new', json_encode($r));
check(($row = RefusedAddress::of($bounced->get('usr_email'))) && $row->get('rfa_reason') === 'bounced' && $row->get('rfa_provider') === 'postmark', 'the bounced one, whatever its capitals');
check(RefusedAddress::of($mine[3]) === null && RefusedAddress::of($at($fine)) === null, 'not one that no account has');
check(RefusedAddress::among(array((int)$bounced->key, (int)$fine->key)) === array((int)$bounced->key), 'and an account is found by its address');
check(strpos(RefusedAddresses::status_line(), 'an address that mail can\'t reach. Read ') !== false, 'the settings page says how many, and when', RefusedAddresses::status_line());

RefusedAddress::note($at($bounced), 'sendgrid', RefusedAddress::BOUNCED, '2026-10-01 00:00:00', 'from the service before');
$answers(array(array(500, array('Message' => 'down')), array(500, array('Message' => 'down')), array(500, array('Message' => 'down'))));
$r = (new RefusedAddressCheck())->run(array());
check($r['status'] === 'skipped' && RefusedAddress::of($at($spam)) !== null, 'an answer that fails changes nothing', json_encode($r));
check(strpos(RefusedAddresses::status_line(), 'Postmark would not say') === 0, 'and the settings page says why', RefusedAddresses::status_line());

$answers(array($dump(array(array($at($spam), 'SpamComplaint')))));
$r = (new RefusedAddressCheck())->run(array());
check($providers_of($at($bounced)) === array('sendgrid'), 'one no longer on the service\'s list is cleared; another service\'s row stays', json_encode($r));

$use('smtp2go', array());
RefusedAddress::note($at($fine), 'smtp2go', RefusedAddress::BOUNCED, '2026-10-01 00:00:00');
$answers(array(array('data' => array('continue_token' => 'more', 'results' => array())), array(500, array('data' => array('error' => 'broke off')))));
RefusedAddresses::check();
check($providers_of($at($fine)) === array('smtp2go'), 'a list that breaks off after its first page clears nobody');

$old = $at($fine);
$fine->set('usr_email', harness_fixture_email('rfamoved'));
$fine->save();
$mine[] = $at($fine);
check(RefusedAddress::of($fine->get('usr_email')) === null, 'someone who changed their address can be reached');
$answers(array(array('data' => array('continue_token' => null, 'results' => array(array('email_address' => $old, 'reason' => 'bounce', 'timestamp' => '2026-10-01 00:00:00'))))));
RefusedAddresses::check();
check($providers_of($old) === array(), 'and the old one is forgotten');

$use('smtp', array('smtp_host' => 'mail.example.com'));
RefusedAddress::note($old, 'mailchimp', RefusedAddress::BOUNCED, '2026-10-01 00:00:00');
check(RefusedAddresses::check()['ok'] && strpos(RefusedAddresses::status_line(), 'can\'t tell this site') !== false, 'plain SMTP has nothing to ask, and the settings page says so', RefusedAddresses::status_line());
check($providers_of($old) === array(), 'an address no account has is forgotten there too');

section('A later read keeps what stood');
$who = make_user('RfaLater');
$mine[] = $at($who);
$ago = function (int $n): int { return time() - $n * 86400; };
$row_of = function () use ($who): string {
	$row = RefusedAddress::of($who->get('usr_email'));
	return $row ? $row->get('rfa_reason') . ' ' . substr((string)$row->get('rfa_refused_time'), 0, 10) . ' ' . $row->get('rfa_detail') : '';
};
$check = function (array ...$pages) use ($answers): array { $answers($pages); return RefusedAddresses::check(); };
$use('mailgun', array('mailgun_domain' => 'mg.example.com', 'mailgun_api_key' => 'key-TEST', 'defaultemail' => 'site@mg.example.com'));
$bounce = $fail($at($who), 'bounce', array('code' => 550, 'message' => 'user unknown'));
$bounce['timestamp'] = $ago(20);
$dropped = array('timestamp' => $ago(1)) + $fail($at($who), 'suppress-bounce');
$stands = 'bounced ' . gmdate('Y-m-d', $ago(20)) . ' 550 user unknown';
$check(array('items' => array($bounce)), array('items' => array()));
$check(array('items' => array($dropped)), array('items' => array()));
check($row_of() === $stands && RefusedAddresses::may_retry_own($at($who)), 'a message Mailgun drops for an old bounce moves neither the date nor the words', $row_of());
RefusedAddress::forget($at($who), 'mailgun');
$check(array('items' => array($bounce, $dropped)), array('items' => array()));
check($row_of() === $stands, 'nor when both come in one read', $row_of());
RefusedAddress::forget($at($who), 'mailgun');
RefusedAddress::note($at($who), 'mailgun', RefusedAddress::COMPLAINED, gmdate('Y-m-d H:i:s', $ago(40)));
$check(array('items' => array($bounce)), array('items' => array()));
check(strpos($row_of(), 'complained') === 0 && !RefusedAddresses::may_retry_own($at($who)), 'a bounce after a report of spam does not take its place', $row_of());
RefusedAddress::forget($at($who), 'mailgun');
$use('sendgrid', array('sendgrid_api_key' => 'SG.TEST', 'sendgrid_region' => ''));
$check(array(array('created' => $ago(10), 'email' => $at($who), 'reason' => '550')), array(array('created' => $ago(40), 'email' => $at($who))));
check(strpos($row_of(), 'complained') === 0, 'nor on a service that lists the address for both', $row_of());
foreach (array('sendgrid', 'brevo', 'ses', 'mailgun', 'postmark', 'resend', 'smtp2go') as $service) {
	$use($service, array());
	RefusedAddress::note($at($who), $service, RefusedAddress::BOUNCED, '2026-10-01 00:00:00');
	$r = $check(array('error' => 'maintenance'), array('error' => 'maintenance'));
	check(!$r['ok'] && in_array($service, $providers_of($at($who)), true), $service . ': JSON that is not its list clears nobody', json_encode($r));
}
foreach (array('sendgrid', 'brevo', 'ses', 'postmark', 'resend', 'smtp2go', 'mailgun') as $service) {
	RefusedAddress::forget($at($who), $service);
}
$use('mailgun', array());
$bounce['timestamp'] = time() - 600;
$check(array('items' => array($bounce)), array('items' => array()));
$answers(array(array(), array(), array()));
check($row_of() !== '' && RefusedAddresses::try_again($at($who)) === array(), 'an address that bounced ten minutes before the read is freed');
$check(array('items' => array($bounce)), array('items' => array()));
check($row_of() === '', 'and the next read, which goes over that hour again, does not take the old bounce for a new one', $row_of());
$bounce['timestamp'] = time() + 60;
$check(array('items' => array($bounce)), array('items' => array()));
check(strpos($row_of(), 'bounced') === 0, 'but one that comes later counts');
$use('smtp2go', array());
$r = $check(...array_fill(0, 5, array('data' => array('continue_token' => 'same', 'results' => array()))));
check(!$r['ok'] && count($history) === 2, 'a page token that comes back is not followed for ever', json_encode($r));

section('The person\'s own Try again');
$use('postmark', array());
$_SESSION = array('usr_user_id' => (int)$bounced->key, 'loggedin' => true, 'permission' => 0);
$days = function (int $n): string { return gmdate('Y-m-d H:i:s', time() - $n * 86400); };
$clear = function (User $u) use ($at) { foreach (new MultiRefusedAddress(array('rfa_address' => $at($u))) as $row) { $row->permanent_delete(); } };
$press = function (string $method) use ($bounced, $at): bool {
	$_SERVER['REQUEST_METHOD'] = $method;
	$r = email_try_again_logic(array());
	return $r->redirect === '/profile' && RefusedAddress::of($at($bounced)) === null;
};
$offers = function () use ($bounced): bool { return strpos(RefusedAddresses::own_notice($bounced), '/profile/email_try_again') !== false; };
$clear($bounced);
check(RefusedAddresses::own_notice($bounced) === '', 'nothing to say while mail arrives');
RefusedAddress::note($at($bounced), 'postmark', RefusedAddress::BOUNCED, $days(3), '550');
$answers(array());
check(strpos(RefusedAddresses::own_notice($bounced), 'has bounced since') !== false && !$offers() && !$press('POST') && !$history,
	'a bounce three days old: the notice, no button, and a POST does nothing');
RefusedAddress::note($at($bounced), 'postmark', RefusedAddress::COMPLAINED, $days(1));
$clear($bounced);
RefusedAddress::note($at($bounced), 'postmark', RefusedAddress::COMPLAINED, $days(30));
check(strpos(RefusedAddresses::own_notice($bounced), 'as spam') !== false && !$offers() && !$press('POST') && !$history, 'nor for a report of spam, however old');
RefusedAddress::note($at($bounced), 'smtp2go', RefusedAddress::BOUNCED, $days(20));
check(!$offers() && !$press('POST'), 'nor when any service has one');
$clear($bounced);
RefusedAddress::note($at($bounced), 'postmark', RefusedAddress::BOUNCED, $days(8));
$answers(array(array('Suppressions' => array(array('EmailAddress' => $at($bounced), 'Status' => 'Deleted')))));
check($offers() && !$press('GET') && !$history, 'a bounce eight days old: the button is there, and opening its address does nothing');
check($press('POST') && $asked(0) === 'POST /message-streams/outbound/suppressions/delete' && ($sent_body(0)['Suppressions'][0]['EmailAddress'] ?? '') === $at($bounced),
	'pressing it takes the address off the service\'s list and ours', $asked(0));

section('The admin\'s Try again');
$admin = make_user('RfaAdmin', 10);
$_SESSION = array('usr_user_id' => (int)$admin->key, 'loggedin' => true, 'permission' => 10);
$said = function (): string {
	$m = end($_SESSION['saved_messages']);
	return $m ? (string)$m->message : '';
};
$admin_press = function (string $method) use ($spam) {
	$_SERVER['REQUEST_METHOD'] = $method;
	admin_user_logic(array('action' => 'try_address_again', 'usr_user_id' => $spam->key));
};
$answers(array(array('Suppressions' => array(array('EmailAddress' => $at($spam), 'Status' => 'Failed')))));
$admin_press('GET');
check(RefusedAddress::of($at($spam)) !== null && !$history, 'a GET does nothing');
$admin_press('POST');
check(RefusedAddress::of($at($spam)) === null && strpos($said(), 'Postmark still refuses') === 0, 'Postmark keeps a report of spam: ours goes, and the page says where it still stands', $said());
RefusedAddress::note($at($spam), 'mailchimp', RefusedAddress::BOUNCED, $days(1));
$admin_press('POST');
check(RefusedAddress::of($at($spam)) === null && strpos($said(), 'Mailchimp still refuses') === 0, 'so does a mailing list provider\'s own list', $said());
RefusedAddress::note($at($spam), 'smtp2go', RefusedAddress::COMPLAINED, $days(1));
$answers(array());
$admin_press('POST');
check(RefusedAddress::of($at($spam)) === null && strpos($said(), 'Mail goes to') === 0 && !$history, 'a service the site has left is not asked', $said());

section('Each service\'s own way to let one go');
foreach (array(
	array('smtp2go', 'Smtp2GoProvider', array(array('data' => array('suppressions' => array(array('email_address' => 'a@example.com', 'reason' => 'bounce', 'removed' => true),
		array('email_address' => 'a@example.com', 'reason' => 'spam', 'removed' => false))))), array('POST /v3/suppression/remove')),
	array('mailgun', 'MailgunProvider', array(array('message' => 'ok'), array(404, array('message' => 'Address not found')), array(404, array('message' => 'Address not found'))),
		array('DELETE /v3/mg.example.com/bounces/a%40example.com', 'DELETE /v3/mg.example.com/complaints/a%40example.com', 'DELETE /v3/mg.example.com/unsubscribes/a%40example.com')),
	array('sendgrid', 'SendGridProvider', array(array(204, null), array(404, array())), array('DELETE /v3/suppression/bounces/a%40example.com', 'DELETE /v3/suppression/spam_reports/a%40example.com')),
	array('brevo', 'BrevoProvider', array(array(204, null)), array('DELETE /v3/smtp/blockedContacts/a%40example.com')),
	array('resend', 'ResendProvider', array(array('id' => 's1', 'deleted' => true)), array('DELETE /suppressions/a%40example.com')),
	array('ses', 'SesProvider', array(array()), array('DELETE /v2/email/suppression/addresses/a%40example.com')),
) as list($service, $class, $queue, $expected)) {
	$use($service, $service === 'mailgun' ? array('defaultemail' => 'site@mg.example.com') : array());
	$answers($queue);
	$ok = $class::allowAddress('a@example.com');
	$did = array_map($asked, array_keys($history));
	check($ok && $did === $expected, $class::getLabel(), json_encode(array($ok, $did)));
}
$use('smtp2go', array());
$answers(array(array('data' => array('suppressions' => array(array('email_address' => 'a@example.com', 'reason' => 'bounce', 'removed' => false))))));
check(!Smtp2GoProvider::allowAddress('a@example.com'), 'and an answer that took nothing off is not taken for one that did');

harness_finish();
