<?php
/** @joinery-test
 * name: provider_delivery_recipients
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * A provider that hands a message over once for several of the site's addresses
 * (Amazon SES) has it delivered to every one of them.
 *
 *   - each address the site has gets the message; one it does not have is no
 *     reason to refuse the others' copy;
 *   - all of them unknown is refused (67), as one unknown address is;
 *   - one address that must be tried again has the provider hand the whole
 *     delivery over again, and that retry never gives the message twice to an
 *     address that has it, a message without a Message-ID included;
 *   - an address whose turn throws costs the others nothing;
 *   - with no envelope recipients in the notification, addresses from the
 *     message's own To line count only on a domain this site hosts.
 *
 * Run: php tests/run.php --only=plugins/mailbox/tests/provider_delivery_recipients_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/mailbox/tests/lib/mailbox_test_fixture.php'));

/** The router, with chosen addresses that ask for a retry or fail outright. */
class PdrRouter extends InboundEmailRouter {
	public $defer = array();
	public $throw = array();
	public $asked = array();
	public function processEmail($raw_email, $envelope_recipient, $provider_auth = null, $provider_spam = null) {
		$this->asked[] = $envelope_recipient;
		if (in_array($envelope_recipient, $this->throw, true)) { throw new RuntimeException('no answer from the store'); }
		if (in_array($envelope_recipient, $this->defer, true)) { return 75; }
		return parent::processEmail($raw_email, $envelope_recipient, $provider_auth, $provider_spam);
	}
}

$db = DbConnector::get_instance()->get_db_link();
$suffix = getmypid() . '-' . random_int(1000, 9999);
$domain = 'pdr-' . $suffix . '.example';
$domain_id = 0;
harness_defer(function () use ($db, &$domain_id, $domain) {
	$db->exec("DELETE FROM rql_request_logs WHERE rql_feature = 'mailbox_inbound_once'");
	$db->exec('DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ' . (int)$domain_id);
	mailbox_purge_domains($domain);
});

$d = new InboundEmailDomain(NULL);
$d->set('ied_domain', $domain);
$d->set('ied_is_enabled', true);
$d->set('ied_reject_unmatched', true);
$d->set('ied_catch_all_mode', 'forward');
$d->save();
$domain_id = (int)$d->key;
foreach (array('one', 'two') as $local) {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', $domain_id);
	$a->set('iea_alias', $local);
	$a->set('iea_delivery_mode', 'store');
	$a->set('iea_is_enabled', true);
	$a->save();
}
$one = 'one@' . $domain;
$two = 'two@' . $domain;
$nobody = 'nobody@' . $domain;

/** A message to both; $message_id '' leaves the header out, as some senders do. */
$message = function (string $subject, string $message_id = '') use ($one, $two): string {
	return "From: Friend <friend@elsewhere.example>\r\nTo: $one, $two\r\nSubject: $subject\r\n"
		. ($message_id !== '' ? "Message-ID: <$message_id@elsewhere.example>\r\n" : '')
		. "Date: Mon, 30 Nov 2026 12:00:00 +0000\r\n\r\nHello.\r\n";
};
/** How many copies of a message each address holds, as "one,two". */
$held = function (string $subject) use ($one, $two): string {
	$counts = array();
	foreach (array($one, $two) as $address) {
		$counts[] = (new MultiInboundEmailMessage(array('iem_recipient' => $address, 'iem_subject' => $subject)))->count_all();
	}
	return implode(',', $counts);
};

section('Every address gets the message');

$router = new PdrRouter();
check($router->processDelivery($message('both', 'both-' . $suffix), array($one, $two), null, null, 'sns:both-' . $suffix) === 0
	&& $held('both') === '1,1', 'two addresses: both have it', $held('both'));
check($router->processDelivery($message('known'), array($nobody, $one), null, null, 'sns:known-' . $suffix) === 0
	&& $held('known') === '1,0', 'one unknown and one known: taken, and the known one has it', $held('known'));
check($router->processDelivery($message('unknown'), array($nobody, 'x@elsewhere.example'), null, null, 'sns:unknown-' . $suffix) === 67,
	'none known: refused, as one unknown address is');

section('A retry goes only to the address still waiting');

$raw = $message('later');
$id = 'sns:later-' . $suffix;
$router->defer = array($two);
check($router->processDelivery($raw, array($one, $two), null, null, $id) === 75 && $held('later') === '1,0',
	'one address must be tried again: the provider is asked for a retry, the other has its copy', $held('later'));
$router->defer = array();
$router->asked = array();
check($router->processDelivery($raw, array($one, $two), null, null, $id) === 0 && $held('later') === '1,1',
	'the retry gives the message to the one that waited and not twice to the other', $held('later'));
check($router->asked === array($two), 'the address that has it is not routed again', json_encode($router->asked));
check($router->processDelivery($raw, array($one, $two), null, null, $id) === 0 && $held('later') === '1,1',
	'the whole delivery handed over once more stores nothing', $held('later'));
check($router->processDelivery($raw, array($one), null, null, 'sns:other-' . $suffix) === 0 && $held('later') === '2,1',
	'another delivery is its own mail', $held('later'));

$router->throw = array($one);
check($router->processDelivery($message('thrown'), array($one, $two), null, null, 'sns:thrown-' . $suffix) === 75
	&& $held('thrown') === '0,1', 'an address whose turn fails asks for a retry and costs the other nothing', $held('thrown'));

section('Addresses taken from the To line');

$extract = new ReflectionMethod('SesProvider', 'extractRecipients');
check($extract->invoke(null, array('mail' => array('destination' => array('x@elsewhere.example', strtoupper($two), $one))))
	=== array($two, $one), 'only those on a domain this site hosts');
check($extract->invoke(null, array('receipt' => array('recipients' => array($one)), 'mail' => array('destination' => array($two))))
	=== array($one), 'and only when the notification names no recipients itself');

section('The webhook routes what the provider names');

$webhook = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/ajax/inbound_email_webhook.php'));
check(strpos($webhook, "processDelivery(\$result['raw_mime'], \$result['recipients'] ?? array(\$result['recipient'])") !== false,
	'every recipient the provider names is passed on');

harness_finish();
