<?php
/** @joinery-test
 * name: sealed_send_attempt
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * A send attempt on a Private mailbox never names, in the clear or on a locked
 * timeline, whom the message reached.
 *
 *  - whom Joinery Direct delivered to and what the carrier says about each
 *    recipient are sealed with the recipient list;
 *  - with the window closed the timeline says that Direct delivered and what
 *    became of the message, and names nobody;
 *  - a carrier's answer that arrives while the window is closed is kept without
 *    the recipient and the receiving server's words, and asked for again, in
 *    full, once the window is open;
 *  - sealed events are not given up for a bare list of the same status, nor for
 *    a carrier that no longer keeps them;
 *  - a sealing mailbox with nobody to seal to keeps bare events;
 *  - migration mst_001 clears what rows written before hold in the clear;
 *  - a raise from Standard, to Private or straight to Fortress, seals the
 *    attempts recorded before it; one that cannot be sealed stays as it was,
 *    is counted, and is taken by a later pass.
 *
 * The carrier is Mailgun over ProviderHttp's mocked transport. No network.
 *
 * Run: php tests/run.php test-db --only=plugins/mailbox/tests/sealed_send_attempt_test.php
 *
 * @version 1.3 - the mailboxes go before their members
 * @version 1.2 - an owner with no vault; a name is matched with the character after it
 * @version 1.1 - a raise seals the attempts recorded before it
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
$windows = extension_loaded('sodium') && vault_ensure_session(); // before the first line of output
harness_test_mode();
require_once(__DIR__ . '/lib/mailbox_test_fixture.php');
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

if (!$windows) {
	harness_skip('a vault window needs sodium and a CLI session');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$suffix = substr(md5(uniqid('ssa', true)), 0, 8);
mailbox_purge_domains('ssa-test-%');

// ---- The carrier -----------------------------------------------------------

harness_set_setting_mem('mailgun_api_key', 'key-0123456789abcdef0123456789abcdef');
harness_set_setting_mem('mailgun_domain', 'mg.example.test');
harness_defer(function () { ProviderHttp::useTestHandler(null); });

/** The carrier answers its next events lookup with these; $asked counts the lookups. */
$asked = array();
$carrier = function (array $items) use (&$asked) {
	$asked = array();
	$json = new Response(200, array('Content-Type' => 'application/json'), json_encode(array('items' => $items)));
	// More than one domain may be asked; each gives the same answer.
	$stack = HandlerStack::create(new MockHandler(array_fill(0, 6, $json)));
	$stack->push(Middleware::history($asked));
	ProviderHttp::useTestHandler($stack);
};
$bounce = array('event' => 'failed', 'severity' => 'permanent', 'timestamp' => 1790000000.5, 'recipient' => 'bob@bounce-host.example',
	'delivery-status' => array('code' => 550, 'message' => 'no mailbox for bob@bounce-host.example'));

// ---- A Private mailbox with a vault ----------------------------------------

$make_mailbox = function (string $domain_name, string $level = InboundEmailDomain::LEVEL_PRIVATE) {
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', $domain_name);
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_security_level', $level);
	$domain->save();
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$alias->set('iea_alias', 'me');
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();
	return $alias;
};

$uid = mailbox_make_user('ssa-user-' . $suffix . '@example.test');
harness_register_row('usr_users', 'usr_user_id', $uid);
harness_defer(function () { mailbox_purge_domains('ssa-test-%'); });
$kp = vault_fixture_server_vault($uid);
$alias = $make_mailbox('ssa-test-' . $suffix . '.example');
$grant = new InboundEmailMailboxGrant(NULL);
$grant->set('ieg_iea_inbound_email_alias_id', (int)$alias->key);
$grant->set('ieg_usr_user_id', $uid);
$grant->save();
harness_defer(function () use ($uid) { VaultUnlock::lockAll($uid); });
harness_defer(function () { SealedEgressGuard::setArmed(false); });

$open = function () use ($uid, $kp) {
	vault_fixture_open_window($uid, $kp['secret'], UserEncryptionVault::SCOPE_USER, array('idle' => null, 'absolute' => null));
};
$shut = function () use ($uid) { VaultUnlock::lockAll($uid); };

/** An outbound message to bob, whom the carrier got, and carol, whom Direct reached unless $direct is empty. */
$send = function (InboundEmailAlias $alias, string $tag, array $direct = array('carol@direct-host.example')) use ($suffix): array {
	$m = new InboundEmailMessage(NULL);
	$m->set('iem_ied_inbound_email_domain_id', (int)$alias->get('iea_ied_inbound_email_domain_id'));
	$m->set('iem_iea_inbound_email_alias_id', (int)$alias->key);
	$m->set('iem_direction', 'outbound');
	$m->set('iem_received_time', gmdate('Y-m-d H:i:s'));
	$m->save();
	$id = MailboxSendAttempt::record(array(
		'mst_kind' => MailboxSendAttempt::KIND_COMPOSE,
		'mst_iea_inbound_email_alias_id' => (int)$alias->key,
		'mst_iem_inbound_email_message_id' => (int)$m->key,
		'mst_message_id_header' => '<' . $tag . '-' . $suffix . '@x>',
		'mst_from_address' => 'me@sender.example',
		'mst_recipients' => array(array('email' => 'bob@bounce-host.example', 'name' => '', 'kind' => 'to'),
			array('email' => 'carol@direct-host.example', 'name' => '', 'kind' => 'cc')),
		'mst_transport' => 'mailgun',
		'mst_transport_label' => 'Mailgun',
		'mst_outcome' => MailboxSendAttempt::OUTCOME_PARTIAL,
		'mst_direct_delivered' => $direct ?: null,
	));
	return array('message' => (int)$m->key, 'attempt' => (int)$id);
};
$stored = function (int $attempt) use ($db): array {
	$q = $db->prepare('SELECT * FROM mst_mailbox_send_attempts WHERE mst_mailbox_send_attempt_id = ?');
	$q->execute(array($attempt));
	return $q->fetch(PDO::FETCH_ASSOC);
};
$timeline = function (int $message, bool $refresh = false): array {
	return (new MailboxMessageTimeline(new InboundEmailMessage($message, TRUE), $refresh))->build();
};
$names_nobody = function ($value): bool {
	// With the character after the name: three letters alone turn up by chance in sealed text.
	return !preg_match('/(bob|carol)[@ ]|-host\.example/', (string)json_encode($value));
};
$titles = function (array $timeline): string {
	return implode(' | ', array_map(function ($e) { return $e['title'] . ' / ' . $e['detail']; }, $timeline['events']));
};

// =========================================================================
section('The Direct list is sealed with the recipients');
// =========================================================================

check($alias->seals_content(), 'the fixture mailbox seals');
$sent = $send($alias, 'first');
$row = $stored($sent['attempt']);
check($row['mst_content_sealed'] === true, 'the attempt is sealed');
check(strpos((string)$row['mst_direct_delivered'], 'v1.aead.') === 0, 'whom Direct delivered to is sealed', (string)$row['mst_direct_delivered']);
check($names_nobody($row), 'nothing on the row names anyone');

// =========================================================================
section('With the window closed the timeline names nobody');
// =========================================================================

$carrier(array($bounce));
$tl = $timeline($sent['message']);
check(count($asked) > 0, 'the carrier is asked');
check($tl['locked'] === true, 'the timeline says it is locked');
check($names_nobody($tl), 'no line names a recipient or their server', $titles($tl));
check(strpos($titles($tl), 'Delivered over Joinery Direct') !== false, 'it still says Direct delivered', $titles($tl));
check(strpos($titles($tl), 'Delivery failed') !== false, 'and that delivery failed', $titles($tl));

$row = $stored($sent['attempt']);
check($names_nobody($row), 'the answer is not stored in the clear', (string)$row['mst_delivery_detail']);
check($row['mst_delivery_status'] === 'failed', 'its status is kept');
check(strpos((string)$row['mst_delivery_detail'], '"event":"failed"') !== false, 'with when and what happened', (string)$row['mst_delivery_detail']);

$carrier(array($bounce));
$tl = $timeline($sent['message']);
check(count($asked) === 0, 'a settled answer is not asked for again while the window is closed');
check(strpos($titles($tl), 'Delivery failed') !== false && $names_nobody($tl), 'the next locked look says the same', $titles($tl));

$one = $send($alias, 'carrier', array());
$carrier(array($bounce));
$tl = $timeline($one['message']);
check(strpos($titles($tl), 'Delivery failed') !== false && $names_nobody($tl), 'nor does a message the carrier alone took name anyone', $titles($tl));
check(strpos($titles($tl), 'Joinery Direct') === false, 'and nothing says Direct took it', $titles($tl));

// =========================================================================
section('Migration mst_001 clears what older rows hold in the clear');
// =========================================================================

$migration = null;
foreach (require(PathHelper::getIncludePath('plugins/mailbox/migrations/migrations.php')) as $m) {
	if ($m['id'] === 'mst_001_sealed_attempts_name_nobody') { $migration = $m['up']; }
}
$old = $send($alias, 'old');
$full = json_encode(array(array('time' => '2026-12-01 10:00:00', 'event' => 'failed', 'recipient' => 'bob@bounce-host.example', 'detail' => '550 no bob')));
$put = $db->prepare('UPDATE mst_mailbox_send_attempts SET mst_direct_delivered = ?, mst_delivery_detail = ?, mst_delivery_status = ? WHERE mst_mailbox_send_attempt_id = ?');
$put->execute(array('["carol@direct-host.example"]', $full, 'failed', $old['attempt']));
$plain = $send($make_mailbox('ssa-test-std-' . $suffix . '.example', InboundEmailDomain::LEVEL_STANDARD), 'plain');
$put->execute(array('["carol@direct-host.example"]', $full, 'failed', $plain['attempt']));
$kept = $send($alias, 'kept');
$kept_direct = $stored($kept['attempt'])['mst_direct_delivered'];
$put->execute(array($kept_direct, 'v1.aead.sealed', 'failed', $kept['attempt']));

ob_start();
$ok = $migration(DbConnector::get_instance());
$said = trim(ob_get_clean());
check($ok === true, 'the migration runs', $said);
$row = $stored($old['attempt']);
check($names_nobody($row) && $row['mst_direct_delivered'] === null, 'the sealed row names nobody', json_encode($row));
check(strpos((string)$row['mst_delivery_detail'], '"event":"failed"') !== false, 'and keeps when and what happened', (string)$row['mst_delivery_detail']);
$row = $stored($kept['attempt']);
check($row['mst_direct_delivered'] === $kept_direct && $row['mst_delivery_detail'] === 'v1.aead.sealed', 'what is sealed is left alone');
$row = $stored($plain['attempt']);
check($row['mst_delivery_detail'] === $full && $row['mst_direct_delivered'] === '["carol@direct-host.example"]', 'and so is a Standard mailbox');
$carrier(array($bounce));
$tl = $timeline($old['message']);
check($names_nobody($tl) && strpos($titles($tl), 'Delivery failed') !== false, 'the cleared row still reads on the timeline', $titles($tl));

// =========================================================================
section('Once the window is open the full answer is fetched and sealed');
// =========================================================================

$open();
$carrier(array($bounce));
$tl = $timeline($sent['message']);
check(count($asked) > 0, 'the carrier is asked again, settled or not');
check($tl['locked'] === false, 'nothing is locked');
check(strpos($titles($tl), 'to carol@direct-host.example') !== false, 'the Direct line names whom it reached', $titles($tl));
check(strpos($titles($tl), 'Delivery failed for bob@bounce-host.example') !== false, 'the failure names whom it was for', $titles($tl));
check(strpos($titles($tl), 'no mailbox for bob') !== false, 'with the receiving server\'s words', $titles($tl));
$row = $stored($sent['attempt']);
check(strpos((string)$row['mst_delivery_detail'], 'v1.aead.') === 0, 'and the events are stored sealed', (string)$row['mst_delivery_detail']);
$sealed_events = (string)$row['mst_delivery_detail'];

$carrier(array());
$tl = $timeline($sent['message']);
check(count($asked) === 0 && strpos($titles($tl), 'Delivery failed for bob@bounce-host.example') !== false,
	'the next look reads them back without asking', $titles($tl));

// =========================================================================
section('Sealed events are not given up');
// =========================================================================

$shut();
$tl = $timeline($sent['message']);
check($tl['locked'] === true && $names_nobody($tl), 'locked again, the timeline names nobody', $titles($tl));
check(strpos($titles($tl), 'Delivery failed / from Mailgun — details hidden until you unlock') !== false, 'and gives the status alone', $titles($tl));

$carrier(array($bounce));
$timeline($sent['message'], true);
check(count($asked) > 0 && (string)$stored($sent['attempt'])['mst_delivery_detail'] === $sealed_events,
	'Check again with the same status leaves the sealed events');
$carrier(array());
$timeline($sent['message'], true);
$row = $stored($sent['attempt']);
check((string)$row['mst_delivery_detail'] === $sealed_events && $row['mst_delivery_status'] === 'failed',
	'a carrier that no longer keeps them changes neither the events nor the status', $row['mst_delivery_status']);

$late = $send($alias, 'late');
$carrier(array($bounce));
$timeline($late['message']);
$open();
$carrier(array());
$tl = $timeline($late['message']);
check(count($asked) > 0 && strpos($titles($tl), 'Delivery failed / from Mailgun') !== false,
	'events kept bare still stand when the carrier has none left to give', $titles($tl));
$carrier(array());
$timeline($late['message']);
check(count($asked) === 0, 'and it is not asked at every look');
$shut();

// =========================================================================
section('A sealing mailbox with nobody to seal to');
// =========================================================================

$orphan = $make_mailbox('ssa-test-none-' . $suffix . '.example');
$sent2 = $send($orphan, 'none');
$carrier(array($bounce));
$timeline($sent2['message']);
$row = $stored($sent2['attempt']);
check($row['mst_content_sealed'] === false && $row['mst_direct_delivered'] === null, 'the Direct list is dropped with the recipients');
check($row['mst_delivery_status'] === 'failed' && $names_nobody($row), 'the carrier\'s answer names nobody', (string)$row['mst_delivery_detail']);

$bare_uid = mailbox_make_user('ssa-novault-' . $suffix . '@example.test');
harness_register_row('usr_users', 'usr_user_id', $bare_uid);
harness_defer(function () { mailbox_purge_domains('ssa-test-%'); });   // before its only member goes
$grant = new InboundEmailMailboxGrant(NULL);
$grant->set('ieg_iea_inbound_email_alias_id', (int)$orphan->key);
$grant->set('ieg_usr_user_id', $bare_uid);
$grant->save();
$row = $stored($send($orphan, 'novault')['attempt']);
check($row['mst_content_sealed'] === false && $row['mst_recipients'] === null && $names_nobody($row),
	'nor does an attempt whose mailbox has an owner with no vault', json_encode($row));

// =========================================================================
section('Raising a mailbox to Private seals the attempts it already holds');
// =========================================================================

SealedEgressGuard::reset(); // a Standard mailbox's rows are written by a process that opened nothing
$give = function (InboundEmailAlias $alias) use ($uid) {
	$grant = new InboundEmailMailboxGrant(NULL);
	$grant->set('ieg_iea_inbound_email_alias_id', (int)$alias->key);
	$grant->set('ieg_usr_user_id', $uid);
	$grant->save();
};
$raise = function (InboundEmailAlias $alias, string $level): InboundEmailDomain {
	$domain = new InboundEmailDomain((int)$alias->get('iea_ied_inbound_email_domain_id'), TRUE);
	$domain->set_security_level($level);
	$domain->save();
	return new InboundEmailDomain((int)$domain->key, TRUE);
};
$std = $make_mailbox('ssa-test-raise-' . $suffix . '.example', InboundEmailDomain::LEVEL_STANDARD);
$give($std);
$before = $send($std, 'before');
$put->execute(array('["carol@direct-host.example"]', $full, 'failed', $before['attempt']));
$db->prepare("UPDATE mst_mailbox_send_attempts SET mst_error = 'bob refused' WHERE mst_mailbox_send_attempt_id = ?")->execute(array($before['attempt']));
$second = $send($std, 'second', array());
$bare = $send($std, 'bare', array());
$db->prepare("UPDATE mst_mailbox_send_attempts SET mst_recipients = NULL, mst_delivery_detail = ? WHERE mst_mailbox_send_attempt_id = ?")
	->execute(array(MailboxSendAttempt::bareEvents(json_decode($full, true)), $bare['attempt']));
check(!$names_nobody($stored($before['attempt'])), 'on a Standard mailbox an attempt names whom it went to');
$domain_id = (int)$std->get('iea_ied_inbound_email_domain_id');
check(mailbox_protection_backlog_count($domain_id) === 0, 'which is right there, and no work for anyone');

$domain = $raise($std, InboundEmailDomain::LEVEL_PRIVATE);
check(mailbox_protection_attempt_backlog_count($domain_id) === 2 && mailbox_protection_attempt_backlog_count($domain_id, (int)$std->key) === 2,
	'raised, the two that name somebody are owed a seal, and bare events are not',
	(string)mailbox_protection_attempt_backlog_count($domain_id));
check(mailbox_protection_attempt_backlog_count($domain_id, (int)$alias->key) === 0, 'they are not another mailbox\'s');
check(mailbox_protection_backlog_count($domain_id) === 5, 'the backlog is they and the three messages',
	(string)mailbox_protection_backlog_count($domain_id));

// A pass that cannot seal: the holder's key is no key.
$public_key = $db->query("SELECT uev_public_key FROM uev_user_encryption_vaults WHERE uev_usr_user_id = $uid AND uev_scope = 'user'")->fetchColumn();
$set_key = $db->prepare("UPDATE uev_user_encryption_vaults SET uev_public_key = ? WHERE uev_usr_user_id = ? AND uev_scope = 'user'");
$set_key->execute(array('not a key', $uid));
$was = $stored($before['attempt']);
$pass = ProtectionLevelChange::convergeBatch(new MailboxSealConvergence($domain));
$set_key->execute(array($public_key, $uid));
check($pass['converted'] === 0 && $pass['failed'] === 5 && $pass['remaining'] === 5, 'a pass that can seal nothing counts all of it still', json_encode($pass));
check($stored($before['attempt']) === $was, 'and leaves the attempt as it was');

$result = mailbox_protection_seal_batch($domain);
check($result['sealed'] === 2 && mailbox_protection_attempt_backlog_count($domain_id) === 0,
	'the next pass seals both attempts (the messages wait their hour)', json_encode($result));
$row = $stored($before['attempt']);
check($row['mst_content_sealed'] === true && (int)$row['mst_sealed_owner_user_id'] === $uid && $names_nobody($row), 'nothing on the row names anyone', json_encode($row));
$sealed_all = true;
foreach (MailboxSendAttempt::$sealed_fields as $field) {
	if (strpos((string)$row[$field], 'v1.aead.') !== 0) { $sealed_all = false; }
}
check($sealed_all, 'the recipients, the error, the Direct list and the carrier\'s events are each sealed');
check($row['mst_delivery_status'] === 'failed' && $row['mst_message_id_header'] === '<before-' . $suffix . '@x>', 'the plain facts stay');
$row_bare = $stored($bare['attempt']);
check($row_bare['mst_content_sealed'] === false && strpos((string)$row_bare['mst_delivery_detail'], '"event":"failed"') !== false, 'bare events are left bare');
check(MailboxSendAttempt::sealExisting($before['attempt'], UserEncryptionVault::loadForUser($uid)) === false && $stored($before['attempt']) === $row,
	'sealing it again does nothing');

$carrier(array($bounce));
$tl = $timeline($before['message']);
check($tl['locked'] === true && $names_nobody($tl), 'with the window closed the timeline names nobody', $titles($tl));
$open();
$carrier(array());
$tl = $timeline($before['message']);
check(strpos($titles($tl), 'to bob@bounce-host.example, carol@direct-host.example') !== false
	&& strpos($titles($tl), 'Delivery failed for bob@bounce-host.example') !== false, 'and open it reads as it did', $titles($tl));
$shut();

// The messages were passed by for an hour after the failed pass.
$db->prepare('UPDATE iem_inbound_email_messages SET iem_seal_attempt_time = NULL WHERE iem_ied_inbound_email_domain_id = ?')->execute(array($domain_id));
$late_one = $send($std, 'plainlate');
$db->prepare("UPDATE mst_mailbox_send_attempts SET mst_content_sealed = false, mst_sealed_key = NULL, mst_recipients = '[{\"email\":\"bob@bounce-host.example\"}]',
	mst_direct_delivered = NULL WHERE mst_mailbox_send_attempt_id = ?")->execute(array($late_one['attempt']));
$pass = ProtectionLevelChange::convergeBatch(new MailboxSealConvergence($domain, 0, 2));
check($pass['converted'] === 2 && mailbox_protection_attempt_backlog_count($domain_id) === 0, 'a short pass takes the attempt and one message', json_encode($pass));
$total = mailbox_protection_seal_batch($domain);
check($total['remaining'] === 0 && $total['sealed_total'] === 4, 'the receipt\'s count is of messages', json_encode($total));

// ---- nobody to seal to ---------------------------------------------------
SealedEgressGuard::reset();
$lone = $make_mailbox('ssa-test-lone-' . $suffix . '.example', InboundEmailDomain::LEVEL_STANDARD);
$left = $send($lone, 'left');
$lone_domain = $raise($lone, InboundEmailDomain::LEVEL_PRIVATE);
$db->prepare('DELETE FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?')->execute(array($left['message']));
$result = mailbox_protection_seal_batch($lone_domain);
check($result['sealed'] === 0 && $result['remaining'] === 1, 'an attempt with nobody to seal to stays counted', json_encode($result));
$give($lone);
$result = mailbox_protection_seal_batch($lone_domain);
check($result['sealed'] === 1 && $result['remaining'] === 0 && $names_nobody($stored($left['attempt'])), 'once the mailbox has a holder it is sealed', json_encode($result));

// =========================================================================
section('So does a raise straight to Fortress, in the owner\'s window');
// =========================================================================

$fort = $make_mailbox('ssa-test-fort-' . $suffix . '.example', InboundEmailDomain::LEVEL_STANDARD);
$give($fort);
$f = $send($fort, 'fort');
$db->prepare('DELETE FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?')->execute(array($f['message']));
check(!MailboxFortressLevel::hasRaiseWork($uid), 'at Standard there is nothing to raise');
$fort_domain = $raise($fort, InboundEmailDomain::LEVEL_FORTRESS);
check($fort_domain->is_fortress() && MailboxFortressLevel::hasRaiseWork($uid), 'raised, the attempt is work for the window');
check(mailbox_protection_seal_batch($fort_domain)['remaining'] === 0, 'and not for the Private pass');
vault_fixture_client_vault($uid, base64_encode(random_bytes(1216)), InboundEmailMessage::SEAL_SCOPE_FORTRESS); // no message uses it
$open();
SealedEgressGuard::markHot('sealed_send_attempt_test'); // as the window's other work has opened mail by then
$done = MailboxFortressLevel::drainRaise($uid, VaultUnlock::secretKey($uid), microtime(true) + 20);
$row = $stored($f['attempt']);
check($done === 1 && $row['mst_content_sealed'] === true && $names_nobody($row) && !MailboxFortressLevel::hasRaiseWork($uid),
	'the raise seals it, and nothing is left', json_encode(array($done, $row['mst_recipients'])));
$a = new MailboxSendAttempt($f['attempt'], TRUE);
check(($a->json('mst_recipients')[0]['email'] ?? '') === 'bob@bounce-host.example', 'to the key the owner\'s window opens');
$shut();

harness_finish();
?>
