<?php
/** @joinery-test
 * name: email_send_test_page
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The email self-test page finds the message it sent and no other: the wait
 * for it does not search the site's mail for whatever word is asked, and a
 * failed send shows what was logged about it, not about the site's other mail.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();

$suffix = bin2hex(random_bytes(4));
$staff = make_user('Est' . $suffix, 5);
$page = function (array $request) use ($staff): string {
	list($sent) = harness_page_in_child('utils/email_send_test.php', $request + array('user' => (int)$staff->key, 'level' => 5));
	return $sent;
};

section('the wait for the test message');

if (!PluginHelper::isPluginActive('mailbox')) {
	harness_skip('mailbox plugin inactive');
} else {
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'est-' . $suffix . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);
	$token = 'est' . bin2hex(random_bytes(5));
	$word = 'divorce' . $suffix;
	$store = function (string $to, string $subject) use ($domain, $suffix): void {
		$m = new InboundEmailMessage(NULL);
		$m->set('iem_ied_inbound_email_domain_id', (int)$domain->key);
		$m->set('iem_recipient', $to . '@est-' . $suffix . '.example');
		$m->set('iem_sender', 'a@example.test');
		$m->set('iem_subject', $subject);
		$m->set('iem_message_id_header', '<' . bin2hex(random_bytes(6)) . '@example.test>');
		$m->set('iem_raw_headers', "DKIM-Signature: v=1; d=example.test; s=k1; b=x\r\nSubject: x\r\n");
		$m->set('iem_received_time', gmdate('Y-m-d H:i:s'));
		$m->save();
		harness_register_model('InboundEmailMessage', (int)$m->key);
	};
	$store('someone', 'About the ' . $word);
	$store('emailtest-' . $token, 'Joinery email self-test ' . $token);
	$check = fn(string $what) => json_decode($page(array('get' => array('check' => $what))), true);

	foreach (array($word, 'someone', 'est', 'est' . substr($token, 3, 9)) as $asked) {
		check($check($asked) === array('found' => false), "asked for \"$asked\" it finds nothing", json_encode($check($asked)));
	}
	$answer = $check($token);
	check(($answer['found'] ?? null) === true && ($answer['subject'] ?? '') === 'Joinery email self-test ' . $token, 'asked for a test message it finds it', json_encode($answer));
	check(($answer['dkim']['domain'] ?? null) === 'example.test', 'and reads who signed it', json_encode($answer['dkim'] ?? null));
}

section('a send that fails');

$log = PathHelper::getSiteRoot() . '/logs/error.log';
if (!is_file($log) || !is_writable($log)) {
	harness_skip('no error log of this copy to write to');
} else {
	$old = 'planted by email_send_test_page ' . $suffix;
	file_put_contents($log, '[Fri Jan 01 00:00:00 2027] [SmtpProvider] Send failed: ' . $old . "\n", FILE_APPEND);
	$sent = $page(array('post' => array('mode' => 'external', 'external_email' => 'someone@example.test'),
		'settings' => array('email_service' => 'smtp', 'email_fallback_service' => '', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_auth' => '0', 'email_test_mode' => '0', 'email_dry_run' => '0')));
	check(strpos($sent, 'Send failed.') !== false, 'the page says so', substr(strip_tags($sent), 0, 200));
	check(strpos($sent, $old) === false, 'and does not show what went wrong with other mail before it');
}

harness_finish();
