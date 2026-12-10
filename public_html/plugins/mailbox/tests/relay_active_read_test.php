<?php
/** @joinery-test
 * name: relay_active_read
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [plugins/mailbox/data/mailbox_relays_class.php, plugins/mailbox/includes/DirectRelayEgress.php, includes/OutboundTransport.php]
 */
/**
 * MailboxRelay::active() says "no relay" only when there is none. A read that
 * fails throws, so a relay-fronted box never sends from its own address
 * because the relay could not be looked up: a Direct send fails and a compose
 * send is refused.
 *
 * The failed read is a real one: inside a transaction a statement fails, and
 * every later statement in it is refused by the database.
 *
 * Run: php tests/run.php test-db --filter=relay_active_read
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();

section('A read that works');
$threw = false;
try {
	$relay = MailboxRelay::active();
} catch (Throwable $e) {
	$threw = true;
}
check(!$threw, 'active() answers when the table can be read');

section('A read that fails');
$db->beginTransaction();
try {
	$db->query('SELECT 1 FROM relay_active_read_no_such_table');
} catch (Throwable $e) {
	// the transaction is now refused by the database until it is rolled back
}

$message = '';
try {
	MailboxRelay::active();
} catch (RuntimeException $e) {
	$message = $e->getMessage();
}
check(strpos($message, 'cannot be read') !== false, 'active() throws, and does not answer no relay', $message);

$threw = false;
try {
	DirectRelayEgress::forDeployment();
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'the Direct egress throws, so the send fails instead of leaving from the box');

$active_relay = new ReflectionMethod('OutboundTransport', 'activeRelay');
$threw = false;
try {
	$active_relay->invoke(null);
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'the compose transport does not read it as no relay either');

$threw = false;
try {
	MailboxDkimSigner::signsStandardInApp();
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'nor does the signer');

$db->rollBack();

section('After the failure clears');
$threw = false;
try {
	MailboxRelay::active();
} catch (Throwable $e) {
	$threw = true;
}
check(!$threw, 'active() answers again');

harness_finish();
