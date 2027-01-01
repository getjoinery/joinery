<?php
/** @joinery-test
 * name: forward_here
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * A forward to a mailbox on this site delivers it here (specs/mailbox_forward_here.md).
 *
 *   - a mailbox's destination, or a catch-all address, that is a live mailbox
 *     here is routed again for that address: stored as it arrived, with no
 *     relay, no confirmation and no 'forwarded' row;
 *   - only the outside destinations are relayed; a mailbox never delivers to
 *     itself, a loop ends, a chain arrives, and a retry delivers nothing twice;
 *   - a message judged spam reaches the target's Spam view, and the verdicts
 *     it arrived with are the ones on the stored row;
 *   - an address here with no mailbox, and a connected Gmail mailbox, take
 *     the ordinary forward path;
 *   - a forward to a mailbox here is not forwarding: no SRS row, no sending
 *     route check, no Forwarding or Sending group on its Setup view.
 *
 * Run: php tests/run.php --only=plugins/mailbox/tests/forward_here_test.php
 *
 * @version 1.1 - a target that cannot take the message holds it; the catch-all half of the count; the store note
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/mailbox/tests/lib/mailbox_test_fixture.php'));
require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/mailbox_setup_scope.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/forward_confirmation_panel.php'));

/** Records what reaches the email service instead of sending it. */
class FhRecordingRelay implements RawMessageRelay {
	public $calls = array();
	public function relayRawMessage(string $raw_mime, string $envelope_sender, array $destinations): array {
		$this->calls[] = $destinations;
		return array_fill_keys($destinations, true);
	}
}
/** The router, with the recording relay and a store that can be made to fail for chosen addresses. */
class FhRouter extends InboundEmailRouter {
	public $relay;
	public $fail_store_for = array();
	public function __construct() { parent::__construct(); $this->relay = new FhRecordingRelay(); }
	public function resolveRelayProvider() { return $this->relay; }
	public function storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth = null, $content_spam = null, array $options = array()) {
		if (in_array(strtolower($envelope_recipient), $this->fail_store_for, true)) {
			throw new RuntimeException('forced store failure');
		}
		return parent::storeMessage($raw_email, $parsed, $alias, $domain, $envelope_recipient, $auth, $content_spam, $options);
	}
}

$db = DbConnector::get_instance()->get_db_link();
$suffix = getmypid() . '-' . random_int(1000, 9999);
$like = 'fh-%-' . $suffix . '.example';
$domain_ids = array();
harness_defer(function () use ($db, &$domain_ids, $like, $suffix) {
	foreach ($domain_ids as $id) {
		$db->exec('DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ' . (int)$id);
		$db->exec('DELETE FROM ief_inbound_email_filters WHERE ief_ied_inbound_email_domain_id = ' . (int)$id);
	}
	$db->exec("DELETE FROM rql_request_logs WHERE rql_feature = 'mailbox_inbound_once'");
	mailbox_purge_domains($like);
	// The confirmation requests the mail path queued (never sent from a test database).
	$db->prepare('DELETE FROM equ_queued_emails WHERE equ_subject LIKE ?')->execute(array('%-' . $suffix . '.example%'));
	InboundEmailSetupCheck::$own_mail_domain_for_test = null;
});

function fh_domain(string $kind, string $suffix, array $fields, array &$ids): InboundEmailDomain {
	$d = new InboundEmailDomain(NULL);
	$d->set('ied_domain', 'fh-' . $kind . '-' . $suffix . '.example');
	$d->set('ied_is_enabled', true);
	$d->set('ied_catch_all_mode', 'forward');
	$d->set('ied_reject_unmatched', true);
	foreach ($fields as $k => $v) { $d->set($k, $v); }
	$d->save();
	$ids[] = (int)$d->key;
	return new InboundEmailDomain((int)$d->key, TRUE);
}
function fh_alias(InboundEmailDomain $d, string $local, string $mode, string $dests = ''): InboundEmailAlias {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', (int)$d->key);
	$a->set('iea_alias', $local);
	$a->set('iea_delivery_mode', $mode);
	$a->set('iea_destinations', $dests);
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
	return new InboundEmailAlias((int)$a->key, TRUE);
}
function fh_raw(string $to, string $token): string {
	return implode("\r\n", array('From: Sender <sender@example.com>', 'To: ' . $to, 'Subject: fh ' . $token,
		'Message-ID: <' . $token . '@example.com>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8',
		'', 'Body ' . $token . '.', ''));
}
/** The stored rows of one mailbox for one message. */
function fh_stored(InboundEmailAlias $alias, string $token): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iem_inbound_email_message_id, iem_spam_verdict,
			iem_spam_score, iem_auth_source, iem_spf_result FROM iem_inbound_email_messages
		WHERE iem_iea_inbound_email_alias_id = ? AND iem_message_id_header LIKE ? AND iem_delete_time IS NULL');
	$q->execute(array((int)$alias->key, '%' . $token . '%'));
	return $q->fetchAll(PDO::FETCH_ASSOC);
}
/** The log rows of one mailbox, oldest first. */
function fh_logs(InboundEmailAlias $alias): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iel_status, iel_destinations, iel_error_message
		FROM iel_inbound_email_logs WHERE iel_iea_inbound_email_alias_id = ? ORDER BY iel_inbound_email_log_id');
	$q->execute(array((int)$alias->key));
	return $q->fetchAll(PDO::FETCH_ASSOC);
}
function fh_ifd_count(int $domain_id, string $destination): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT count(*) FROM ifd_inbound_forward_destinations
		WHERE ifd_ied_inbound_email_domain_id = ? AND ifd_destination = ?');
	$q->execute(array($domain_id, $destination));
	return (int)$q->fetchColumn();
}

try {
	$main = fh_domain('main', $suffix, array(), $domain_ids);
	$m = '@' . $main->get('ied_domain');
	$info = fh_alias($main, 'info', 'store');

	// ---------------------------------------------------------------------
	section('A forward to a mailbox here is not forwarding');
	// Run first, before this suite makes any mailbox that forwards outside.
	if (InboundEmailHealth::forwardingInUse()) {
		harness_skip('forwarding already in use in this database', 'a leftover forwarding row');
	} else {
		$abuse_only = fh_alias($main, 'abuse', 'forward', 'info' . $m);
		check(!InboundEmailHealth::forwardingInUse(), 'the health check finds nothing forwarding');
		$srs_warn = false;
		$route = null;
		foreach ((new InboundEmailSetupCheck())->run(null, null) as $r) {
			if ($r['id'] === 'plugin.srs_secret' && $r['status'] === InboundEmailSetupCheck::WARN) { $srs_warn = true; }
			if ($r['id'] === 'plugin.relay') { $route = $r; }
		}
		check(!$srs_warn, 'the Setup tab does not ask for SRS');
		check($route && $route['status'] === InboundEmailSetupCheck::INFO
			&& strpos((string)$route['summary'], 'Nothing on this server forwards mail') === 0,
			'and the Sending route row says nothing forwards', $route ? $route['status'] . ': ' . $route['summary'] : 'no row');
		// The domain has no DKIM record, so a Sending group would carry a DKIM
		// card asking for one: the group must not be there at all.
		$scoped = mailbox_setup_scoped_rows((int)$abuse_only->key);
		check($scoped && $scoped['forwards'] === false && $scoped['forwarding'] === array(),
			'the mailbox\'s own Setup view has no Forwarding and no Sending group',
			$scoped ? implode(',', array_column($scoped['forwarding'], 'id')) : 'null');

		$abuse_only->set('iea_destinations', 'info' . $m . ',out-scope@elsewhere.example');
		$abuse_only->prepare();
		$abuse_only->save();
		check(InboundEmailHealth::forwardingInUse(), 'an outside destination makes it forwarding');
		$scoped = mailbox_setup_scoped_rows((int)$abuse_only->key);
		check($scoped && $scoped['forwards'] === true, 'and the mailbox gets its Forwarding group back');
		$abuse_only->set('iea_destinations', 'info' . $m);
		$abuse_only->prepare();
		$abuse_only->save();

		$keeper = fh_alias($main, 'keeper', 'forward_and_store', 'info' . $m);
		$scoped = mailbox_setup_scoped_rows((int)$keeper->key);
		check($scoped && $scoped['forwards'] === false && in_array('domain.dkim', array_column($scoped['forwarding'], 'id'), true),
			'a mailbox that also keeps mail has its Sending group, as any mailbox that keeps mail does',
			$scoped ? implode(',', array_column($scoped['forwarding'], 'id')) : 'null');
		$keeper->permanent_delete();
		$abuse_only->permanent_delete();
	}

	// ---------------------------------------------------------------------
	section('A forward to a mailbox here is delivered here, as mail sent to it');
	$abuse = fh_alias($main, 'abuse', 'forward', 'info' . $m);
	ForwardConfirmation::requestMissingForAlias($abuse);
	check(fh_ifd_count((int)$main->key, 'info' . $m) === 0, 'saving it asks nobody to confirm');
	$panel = mailbox_forward_confirmation_panel((int)$main->key, (int)$abuse->key, array('info' . $m), '/x', array());
	check(strpos($panel, 'On this site') !== false && strpos($panel, 'Resend') === false && strpos($panel, 'Send request') === false,
		'and the panel says it is on this site, with nothing to resend');

	$router = new FhRouter();
	$t = 'one-' . $suffix;
	$code = $router->processEmail(fh_raw('abuse' . $m, $t), 'abuse' . $m);
	$rows = fh_stored($info, $t);
	check($code === 0 && count($rows) === 1, 'the message is stored in info@', 'code ' . $code . ', rows ' . count($rows));
	if ($rows) {
		$msg = new InboundEmailMessage((int)$rows[0]['iem_inbound_email_message_id'], TRUE);
		check(strpos((string)$msg->get('iem_sender'), 'sender@example.com') !== false
			&& strpos((string)$msg->get('iem_to'), 'abuse' . $m) !== false,
			'with its own From and the To line naming abuse@', $msg->get('iem_sender') . ' / ' . $msg->get('iem_to'));
	}
	check($router->relay->calls === array(), 'nothing was relayed');
	check(fh_ifd_count((int)$main->key, 'info' . $m) === 0, 'and nobody was asked to confirm');
	$logs = fh_logs($abuse);
	check(count($logs) === 1 && $logs[0]['iel_status'] === 'stored' && $logs[0]['iel_destinations'] === 'delivered here to info' . $m,
		'abuse@\'s log line is stored, delivered here to info@', json_encode($logs));
	$fwd = (int)$db->query("SELECT count(*) FROM iel_inbound_email_logs WHERE iel_status = 'forwarded'
		AND iel_ied_inbound_email_domain_id = " . (int)$main->key)->fetchColumn();
	check($fwd === 0, 'and no forwarded line counts toward the forwarding limits');

	// ---------------------------------------------------------------------
	section('Only the outside destinations are relayed');
	$mixed = fh_alias($main, 'mixed', 'forward', 'info' . $m . ',out-mixed@elsewhere.example');
	mailbox_confirm_forward_destination((int)$main->key, (int)$mixed->key, 'out-mixed@elsewhere.example');
	$router = new FhRouter();
	$t = 'two-' . $suffix;
	$router->processEmail(fh_raw('mixed' . $m, $t), 'mixed' . $m);
	check(count(fh_stored($info, $t)) === 1, 'info@ has it');
	check($router->relay->calls === array(array('out-mixed@elsewhere.example')), 'and only the outside address is relayed',
		json_encode($router->relay->calls));

	$self = fh_alias($main, 'self', 'forward', 'self' . $m . ',out-self@elsewhere.example');
	mailbox_confirm_forward_destination((int)$main->key, (int)$self->key, 'out-self@elsewhere.example');
	$router = new FhRouter();
	$router->processEmail(fh_raw('self' . $m, 'self-' . $suffix), 'self' . $m);
	check($router->relay->calls === array(array('out-self@elsewhere.example')),
		'a mailbox that lists itself relays the outside address once', json_encode($router->relay->calls));

	// ---------------------------------------------------------------------
	section('A loop ends, and a chain arrives');
	$loop_a = fh_alias($main, 'loopa', 'forward', 'loopb' . $m);
	$loop_b = fh_alias($main, 'loopb', 'forward_and_store', 'loopa' . $m);
	$router = new FhRouter();
	$t = 'loop-' . $suffix;
	$code = $router->processEmail(fh_raw('loopa' . $m, $t), 'loopa' . $m);
	check($code === 0 && count(fh_stored($loop_b, $t)) === 1, 'the mailbox that keeps mail has one copy');
	$b_logs = fh_logs($loop_b);
	check(count($b_logs) === 1 && $b_logs[0]['iel_status'] === 'stored' && $b_logs[0]['iel_destinations'] === null,
		'its line is stored with no note, since it delivered nowhere', json_encode($b_logs));
	check($router->relay->calls === array(), 'and nothing was relayed');

	$chain_a = fh_alias($main, 'chaina', 'forward', 'chainb' . $m);
	$chain_b = fh_alias($main, 'chainb', 'forward', 'chainc' . $m);
	$chain_c = fh_alias($main, 'chainc', 'store');
	$t = 'chain-' . $suffix;
	(new FhRouter())->processEmail(fh_raw('chaina' . $m, $t), 'chaina' . $m);
	check(count(fh_stored($chain_c, $t)) === 1, 'a to b to c reaches c');

	// ---------------------------------------------------------------------
	section('A retry delivers nothing twice');
	$retry_a = fh_alias($main, 'retrya', 'forward_and_store', 'retryb' . $m);
	$retry_b = fh_alias($main, 'retryb', 'forward', 'out-retry@elsewhere.example');
	mailbox_confirm_forward_destination((int)$main->key, (int)$retry_b->key, 'out-retry@elsewhere.example');
	$router = new FhRouter();
	$router->fail_store_for = array('retrya' . $m);
	$raw = fh_raw('retrya' . $m, 'retry-' . $suffix);
	$first = $router->processEmail($raw, 'retrya' . $m);
	$second = $router->processEmail($raw, 'retrya' . $m);
	check($first === 75 && $second === 75, 'the mailbox whose own copy fails asks for a retry', $first . ', ' . $second);
	$router->fail_store_for = array();
	$third = $router->processEmail($raw, 'retrya' . $m);
	check($third === 0 && count(fh_stored($retry_a, 'retry-' . $suffix)) === 1, 'and keeps its copy once it can');
	check(count($router->relay->calls) === 1, 'the mailbox here relayed its outside address once, not on every pass',
		json_encode($router->relay->calls));
	$a_logs = fh_logs($retry_a);
	check($a_logs && end($a_logs)['iel_status'] === 'stored' && end($a_logs)['iel_destinations'] === 'delivered here to retryb' . $m,
		'the copy it keeps says where the message went', json_encode($a_logs));

	// The target that cannot take the message holds it: nothing is relayed and
	// nothing is logged until it can, so no message is lost as delivered.
	$held_in = fh_alias($main, 'heldin', 'forward', 'heldkeep' . $m . ',out-held@elsewhere.example');
	$held_keep = fh_alias($main, 'heldkeep', 'store');
	mailbox_confirm_forward_destination((int)$main->key, (int)$held_in->key, 'out-held@elsewhere.example');
	$router = new FhRouter();
	$router->fail_store_for = array('heldkeep' . $m);
	$raw = fh_raw('heldin' . $m, 'held-' . $suffix);
	$first = $router->processEmail($raw, 'heldin' . $m);
	check($first === 75 && $router->relay->calls === array() && fh_logs($held_in) === array(),
		'a target that cannot store it asks for a retry, with nothing relayed or logged', $first . ' ' . json_encode(fh_logs($held_in)));
	$router->fail_store_for = array();
	$second = $router->processEmail($raw, 'heldin' . $m);
	check($second === 0 && count(fh_stored($held_keep, 'held-' . $suffix)) === 1
		&& $router->relay->calls === array(array('out-held@elsewhere.example')) && count(fh_logs($held_in)) === 1,
		'then it is stored once, relayed once and logged once', $second . ' ' . json_encode($router->relay->calls));

	$held_catch = fh_domain('heldcatch', $suffix, array('ied_catch_all_address' => 'heldkeep' . $m), $domain_ids);
	$to = 'nobody@' . $held_catch->get('ied_domain');
	$catch_logs = function () use ($db, $held_catch) {
		return $db->query('SELECT iel_status FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = '
			. (int)$held_catch->key)->fetchAll(PDO::FETCH_COLUMN);
	};
	$router = new FhRouter();
	$router->fail_store_for = array('heldkeep' . $m);
	$first = $router->processEmail(fh_raw($to, 'heldc-' . $suffix), $to);
	check($first === 75 && $catch_logs() === array(), 'the catch-all holds it the same way', $first . ' ' . json_encode($catch_logs()));
	$router->fail_store_for = array();
	$second = $router->processEmail(fh_raw($to, 'heldc-' . $suffix), $to);
	check($second === 0 && count(fh_stored($held_keep, 'heldc-' . $suffix)) === 1 && $catch_logs() === array('stored'),
		'and stores it with one line once it can', $second . ' ' . json_encode($catch_logs()));

	// ---------------------------------------------------------------------
	section('The target judges the message, with the verdicts it arrived with');
	$spam_in = fh_alias($main, 'spamin', 'forward', 'spamkeep' . $m);
	$spam_keep = fh_alias($main, 'spamkeep', 'store');
	$t = 'spam-' . $suffix;
	(new FhRouter())->processEmail(fh_raw('spamin' . $m, $t), 'spamin' . $m,
		array('spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass', 'source' => 'relay'),
		array('result' => 'spam', 'score' => 20.0, 'source' => 'rspamd'));
	$rows = fh_stored($spam_keep, $t);
	check(count($rows) === 1 && $rows[0]['iem_spam_verdict'] === InboundEmailMessage::SPAM_VERDICT_SPAM,
		'a message judged spam is in the target\'s Spam view, not held and kept nowhere', json_encode($rows));
	check($rows && (float)$rows[0]['iem_spam_score'] === 20.0, 'with the scanner score it arrived with', json_encode($rows));
	check($rows && $rows[0]['iem_auth_source'] === 'relay' && $rows[0]['iem_spf_result'] === 'pass',
		'and the relay\'s verdicts', json_encode($rows));

	// ---------------------------------------------------------------------
	section('A catch-all address here is delivered here');
	$catch = fh_domain('catch', $suffix, array('ied_catch_all_address' => 'info' . $m), $domain_ids);
	check($catch->unmatched_policy() === InboundEmailDomain::UNMATCHED_FORWARD, 'its state is forward, never waiting for confirmation');
	$t = 'catch-' . $suffix;
	$router = new FhRouter();
	$code = $router->processEmail(fh_raw('nobody@' . $catch->get('ied_domain'), $t), 'nobody@' . $catch->get('ied_domain'));
	check($code === 0 && count(fh_stored($info, $t)) === 1 && $router->relay->calls === array(),
		'mail for an address nobody created lands in info@, unrelayed');
	$own = function (string $domain_name): ?array {
		InboundEmailSetupCheck::$own_mail_domain_for_test = $domain_name;
		$found = null;
		foreach (InboundEmailSetupCheck::readOnly()->runDomainChecks($domain_name) as $r) {
			if ($r['id'] === 'domain.own_mail') { $found = $r; }
		}
		InboundEmailSetupCheck::$own_mail_domain_for_test = null;
		return $found;
	};
	$before = InboundEmailHealth::forwardingCounts()['catch-all'];
	$outside_catch = fh_domain('outcatch', $suffix, array('ied_catch_all_address' => 'info' . $m), $domain_ids);
	check(InboundEmailHealth::forwardingCounts()['catch-all'] === $before,
		'a catch-all to a mailbox here does not count as forwarding');
	$outside_catch->set('ied_catch_all_address', 'out-catch@elsewhere.example');
	$outside_catch->save();
	check(InboundEmailHealth::forwardingCounts()['catch-all'] === $before + 1, 'and one to an outside address does');
	$outside_catch->set('ied_catch_all_mode', InboundEmailDomain::CATCHALL_STORE);
	$outside_catch->save();
	$r = $own((string)$catch->get('ied_domain'));
	check($r && $r['status'] === InboundEmailSetupCheck::PASS, 'the server\'s own mail row passes for the catch-all',
		$r ? $r['status'] . ': ' . $r['summary'] : 'no row');
	fh_alias($main, 'root', 'forward', 'info' . $m);
	$r = $own((string)$main->get('ied_domain'));
	check($r && $r['status'] === InboundEmailSetupCheck::PASS, 'and for a root mailbox forwarding to info@',
		$r ? $r['status'] . ': ' . $r['summary'] : 'no row');

	// ---------------------------------------------------------------------
	section('An address that is not a mailbox here takes the ordinary path');
	$typo = fh_alias($main, 'typo', 'forward', 'nosuch' . $m);
	check(!InboundEmailAlias::is_here('nosuch' . $m), 'an address here with no mailbox is not here');
	$router = new FhRouter();
	$router->processEmail(fh_raw('typo' . $m, 'typo-' . $suffix), 'typo' . $m);
	$logs = fh_logs($typo);
	check(fh_ifd_count((int)$main->key, 'nosuch' . $m) === 1 && $logs && end($logs)['iel_status'] === 'kept'
		&& $router->relay->calls === array(), 'it is asked to confirm, and the message is kept meanwhile', json_encode($logs));
	check(InboundEmailHealth::forwardingCounts()['mailbox'] >= 1, 'and it counts as forwarding');

	$imap = fh_domain('imap', $suffix, array('ied_is_imap_source' => true), $domain_ids);
	$gmail = 'me@' . $imap->get('ied_domain');
	fh_alias($imap, 'me', 'store');
	check(InboundEmailAlias::GetByAddress($gmail) !== false && !InboundEmailAlias::is_here($gmail),
		'a connected Gmail mailbox is a mailbox, but not one here');
	check(!ForwardConfirmation::may_receive((int)$main->key, (int)$typo->key, $gmail),
		'so a forward to it still needs a confirmation');

	// ---------------------------------------------------------------------
	section('A filter\'s Forward to a mailbox here is not asked either');
	$split = ForwardConfirmation::partition((int)$main->key, (int)$info->key, array('info' . $m));
	check($split['confirmed'] === array('info' . $m) && fh_ifd_count((int)$main->key, 'info' . $m) === 0,
		'the split a filter forward makes lets it through, asking nobody', json_encode($split));
} catch (\Throwable $e) {
	check(false, 'the suite ran to the end', get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
