<?php
/** @joinery-test
 * name: server_manager_plain_text_mail
 * tier: db
 * env: any
 * needs: []
 */
/**
 * The emails Server Manager writes itself (operator alerts, a suspension, a
 * domain handed over) are plain text whatever a name or a provider's answer
 * holds: a <...> in a reason once sent the whole alert as a web page, with its
 * line breaks gone and the reason's own HTML live.
 *
 * Everything runs inside one transaction that is rolled back.
 *
 * Run: php plugins/server_manager/tests/plain_text_mail_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/tree_walk.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
harness_set_setting_mem('server_manager_provisioning_admin_alert_email', 'ops@example.com');
$sent = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$sent) {
	$sent[] = array('to' => $to, 'html' => (string)$message->getHtmlBody(), 'text' => (string)$message->getTextBody());
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });

$worded = 'The provider said: <a href="https://example.com">pay here</a> (error <500>)';

$provision = new CustomerCloudProvision(NULL);
$provision->set('cvp_domain', 'mail-test.example.com');
$provision->set('cvp_buyer_email', 'buyer@example.com');
$row = new RegisteredDomain(NULL);
$row->set('rdm_domain', 'mail-test.example.com');
$row->set('rdm_buyer_email', 'buyer@example.com');
$handed_over = new RegisteredDomain(NULL);
$handed_over->set('rdm_domain', $worded);
$handed_over->set('rdm_buyer_email', 'buyer@example.com');
$node = new ManagedNode(NULL);
$node->set('mgn_slug', 'mail-test');
$buyer = new User(NULL);
$buyer->set('usr_email', 'buyer@example.com');
$line = new OrderItem(NULL);

/** Class, method, arguments; the emails' own senders, private ones included. */
$senders = array(
	array('JobResultProcessor', 'alert_operator', array('Welcome email not sent', $worded)),
	array('HostedSuspensions', 'tell_customer', array($provision, 'Your site is suspended', $worded)),
	array('JoineryServicesFulfillment', 'alert_problem', array($buyer, $line, $worded)),
	array('CustomerCloudFulfillment', 'alert_activation_problem', array($buyer, $line, $worded)),
	array('ProvisionCustomerCloud', 'notify_ops', array('First boot not ready', $worded)),
	array('ProvisionStarterSites', 'alert', array($provision, $worded)),
	array('ProvisionManagedDomains', 'send_failure_alert', array($row, $worded)),
	array('ProvisionHostedMail', 'notify_ops', array('Outbound mail not set up', $worded)),
	array('ProvisionHostedAi', 'notify_ops', array('AI credit not set up', $worded)),
	array('ManagedDomainWatch', 'send_self_custody_email', array($handed_over)),
	array('ProvisionPendingSsl', 'send_routing_alert', array($node, $worded, 3, '2026-12-01 10:00')),
);

section('Each email is text, every character as written');
foreach ($senders as $sender) {
	list($class, $method, $args) = $sender;
	$sent = array();
	$call = new ReflectionMethod($class, $method);
	$call->invokeArgs($call->isStatic() ? null : (new ReflectionClass($class))->newInstanceWithoutConstructor(), $args);
	check(count($sent) === 1 && $sent[0]['html'] === '' && strpos($sent[0]['text'], $worded) !== false,
		$class . '::' . $method . '()', json_encode($sent));
}

section('No email body here is guessed to be text or HTML');
$guessing = array();
foreach (tree_walk(PathHelper::getIncludePath('plugins/server_manager')) as $file) {
	if ($file->getExtension() === 'php' && strpos($file->getPathname(), '/tests/') === false
			&& strpos((string)file_get_contents($file->getPathname()), 'EmailSender::quickSend(') !== false) {
		$guessing[] = $file->getFilename();
	}
}
check($guessing === array(), 'text goes through EmailSender::sendText(), HTML through a template', implode(', ', $guessing));

$db->rollBack();
harness_finish();
