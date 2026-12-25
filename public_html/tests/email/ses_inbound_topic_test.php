<?php
/** @joinery-test
 * name: ses_inbound_topic
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * SesProvider::handleInbound() takes mail only from the operator's own SNS
 * topic.
 *
 * Amazon signs every customer's topics with one certificate per region, so a
 * valid signature says "Amazon sent this", not whose topic sent it. Each case
 * here signs a notification with a key this test makes and hands the matching
 * certificate back through the provider's test fetcher, so the signature is
 * genuine throughout and what is under test is the topic. No network is
 * touched.
 *
 * Run: php tests/run.php --filter=ses_inbound_topic
 *
 * @version 1.2 - a certificate kept anywhere but on Amazon's SNS service is never fetched
 * @version 1.1 - every recipient of a notification is handed over, with the notification's own id
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

const SIT_OURS    = 'arn:aws:sns:eu-west-2:111122223333:site-inbound';
const SIT_THEIRS  = 'arn:aws:sns:eu-west-2:999988887777:site-inbound';
const SIT_CERT_URL = 'https://sns.eu-west-2.amazonaws.com/SimpleNotificationService-test.pem';

$pkey = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
$csr  = openssl_csr_new(array('commonName' => 'sns.amazonaws.com'), $pkey, array('digest_alg' => 'sha256'));
$x509 = openssl_csr_sign($csr, null, $pkey, 1, array('digest_alg' => 'sha256'));
openssl_x509_export($x509, $cert_pem);

$GLOBALS['sit_fetches'] = 0;
SesProvider::useTestCertFetcher(function ($url) use ($cert_pem) {
	$GLOBALS['sit_fetches']++;
	return $url === SIT_CERT_URL ? $cert_pem : false;
});
harness_defer(function () { SesProvider::useTestCertFetcher(null); });

/** A signed SNS envelope from $topic, as raw JSON. $edit changes it AFTER signing. */
function sit_envelope(string $topic, string $type = 'Notification', string $version = '1', ?callable $edit = null): string {
	global $pkey;
	$msg = array(
		'Type'             => $type,
		'MessageId'        => 'mid-' . bin2hex(random_bytes(4)),
		'TopicArn'         => $topic,
		'Timestamp'        => '2026-11-30T12:00:00.000Z',
		'SignatureVersion' => $version,
		'SigningCertURL'   => SIT_CERT_URL,
	);
	if ($type === 'Notification') {
		$msg['Message'] = json_encode(array(
			'content' => "From: a@sender.example\r\nTo: info@site.example\r\nSubject: hi\r\n\r\nbody\r\n",
			'receipt' => array(
				'recipients'   => array('Info@Site.Example', 'second@site.example'),
				'dmarcVerdict' => array('status' => 'PASS'),
			),
		));
		$fields = array('Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type');
	} else {
		$msg['Message']      = 'You have chosen to subscribe';
		$msg['Token']        = 'tok';
		$msg['SubscribeURL'] = 'https://sns.eu-west-2.amazonaws.com/?Action=ConfirmSubscription&Token=tok';
		$fields = array('Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type');
	}
	$to_sign = '';
	foreach ($fields as $f) {
		if (array_key_exists($f, $msg)) {
			$to_sign .= $f . "\n" . $msg[$f] . "\n";
		}
	}
	openssl_sign($to_sign, $sig, $pkey, $version === '2' ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);
	$msg['Signature'] = base64_encode($sig);
	if ($edit !== null) {
		$msg = $edit($msg);
	}
	return json_encode($msg);
}

function sit_inbound(string $raw): ?array {
	$GLOBALS['sit_fetches'] = 0;
	return (new SesProvider())->handleInbound(array(), $raw);
}

section('The configured topic is accepted');

harness_set_setting_mem('ses_inbound_topic_arn', SIT_OURS);
foreach (array('1', '2') as $v) {
	$out = sit_inbound(sit_envelope(SIT_OURS, 'Notification', $v));
	check(is_array($out) && ($out['recipient'] ?? '') === 'info@site.example'
		&& strpos((string)($out['raw_mime'] ?? ''), 'Subject: hi') !== false,
		'a notification from the configured topic is taken (signature version ' . $v . ')');
}
check(($out['auth']['dmarc'] ?? '') === 'pass', 'its provider verdicts ride along');
check(($out['recipients'] ?? null) === array('info@site.example', 'second@site.example'),
	'and every address Amazon took the message for is handed over', json_encode($out['recipients'] ?? null));
$raw = sit_envelope(SIT_OURS);
$id = json_decode($raw, true)['MessageId'];
check((sit_inbound($raw)['delivery_id'] ?? '') === 'sns:' . $id, 'with the notification\'s id, which a retry repeats');

harness_set_setting_mem('ses_inbound_topic_arn', '  ' . SIT_OURS . "\n");
check(is_array(sit_inbound(sit_envelope(SIT_OURS))), 'space around the saved ARN is ignored');
harness_set_setting_mem('ses_inbound_topic_arn', SIT_OURS);

section('Another topic is refused, however well signed');

check(sit_inbound(sit_envelope(SIT_THEIRS)) === null && $GLOBALS['sit_fetches'] === 0,
	'a genuinely signed notification from another account\'s topic is refused, with no certificate fetch');
check(sit_inbound(sit_envelope(SIT_THEIRS, 'SubscriptionConfirmation')) === null && $GLOBALS['sit_fetches'] === 0,
	'another topic\'s subscription is not confirmed');
check(sit_inbound(sit_envelope(SIT_THEIRS, 'Notification', '1', function ($m) { $m['TopicArn'] = SIT_OURS; return $m; })) === null
	&& $GLOBALS['sit_fetches'] === 1,
	'a notification signed for another topic and relabelled as ours fails its signature');
check(sit_inbound(sit_envelope(SIT_OURS, 'Notification', '1', function ($m) { unset($m['TopicArn']); return $m; })) === null,
	'a notification naming no topic is refused');
check(sit_inbound(sit_envelope(SIT_OURS, 'Notification', '1', function ($m) { $m['TopicArn'] = array(SIT_OURS); return $m; })) === null,
	'a topic that is not a string is refused');
check(sit_inbound(sit_envelope(SIT_OURS, 'Notification', '1', function ($m) {
	$m['Message'] = str_replace('info@site.example', 'ceo@site.example', $m['Message']); return $m;
})) === null, 'a notification from our topic altered after signing is refused');

section('The certificate comes from Amazon\'s SNS service, not from a bucket somebody owns');

// The message names the address of the key it is checked with, so a forger who
// may choose the address signs with a key of their own.
SesProvider::useTestCertFetcher(function ($url) use ($cert_pem) {
	$GLOBALS['sit_fetches']++;
	return $cert_pem;
});
foreach (array(
	'https://sns.s3.amazonaws.com/mine.pem', 'https://sns.s3-us-west-2.amazonaws.com/mine.pem', 'https://sns.s3-accelerate.amazonaws.com/mine.pem',
	'https://sns.eu-west-2.amazonaws.com:8443/mine.pem', 'https://me@sns.eu-west-2.amazonaws.com/mine.pem',
	'https://sns.eu-west-2.amazonaws.com\\@evil.example/mine.pem', 'https://sns.eu-west-2.amazonaws.com.evil.example/mine.pem',
	'https://sns.eu-west-2.amazonaws.com/?Action=GetEndpoint&x=.pem', 'http://sns.eu-west-2.amazonaws.com/mine.pem',
) as $address) {
	$forged = sit_envelope(SIT_OURS, 'Notification', '1', function ($m) use ($address) { $m['SigningCertURL'] = $address; return $m; });
	check(sit_inbound($forged) === null && $GLOBALS['sit_fetches'] === 0, 'refused, and nothing fetched: ' . $address, $GLOBALS['sit_fetches'] . ' fetches');
}
check(is_array(sit_inbound(sit_envelope(SIT_OURS))) && $GLOBALS['sit_fetches'] === 1, 'one kept on the service itself is fetched and believed');

section('No topic set: everything is refused');

foreach (array('' => 'blank', 'site-inbound' => 'a bare topic name', 'arn:aws:sqs:eu-west-2:111122223333:q' => 'an ARN that is not an SNS topic') as $value => $what) {
	harness_set_setting_mem('ses_inbound_topic_arn', $value);
	$topic = $value === '' ? SIT_OURS : (string)$value;
	check(sit_inbound(sit_envelope($topic)) === null && $GLOBALS['sit_fetches'] === 0,
		'with the setting ' . $what . ', a signed notification is refused');
	check(SesProvider::inboundTopicArn() === '', 'and the setting reads as no topic (' . $what . ')');
}

section('Setup check and settings field');

$row = function () {
	foreach (SesProvider::getSetupChecks() as $r) {
		if ($r['id'] === 'ses.inbound_sns') return $r;
	}
	return array();
};
harness_set_setting_mem('ses_inbound_topic_arn', '');
check(($row()['status'] ?? '') === 'fail' && !empty($row()['fix']), 'the setup check fails, with a fix, while no topic is set');
harness_set_setting_mem('ses_inbound_topic_arn', 'nonsense');
check(($row()['status'] ?? '') === 'fail' && strpos($row()['summary'], 'not a topic ARN') !== false,
	'and says so when the value is not a topic ARN');
harness_set_setting_mem('ses_inbound_topic_arn', SIT_OURS);
check(($row()['status'] ?? '') === 'pass', 'it passes once a topic is set');
check((SesProvider::getInboundSettingsFields()[0]['key'] ?? '') === 'ses_inbound_topic_arn',
	'the provider names the topic as its inbound setting');
$declared = json_decode(file_get_contents(PathHelper::getIncludePath('settings.json')), true);
$found = false;
array_walk_recursive($declared, function ($v, $k) use (&$found) { if ($k === 'name' && $v === 'ses_inbound_topic_arn') $found = true; });
check($found, 'ses_inbound_topic_arn is declared in settings.json');

harness_finish();
