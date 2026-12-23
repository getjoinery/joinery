<?php
/** @joinery-test
 * name: rule_forward_at_ingest
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A rule's "Forward to", as mail arrives.
 *
 * A stored message keeps no raw copy, and a sealed one cannot be read back by
 * the server that just sealed it. So the forward is relayed from the message in
 * hand, and this pins:
 *
 *  - the copy that leaves is the message that arrived: its other headers, its
 *    text and its attachment, for a Standard and for a Private mailbox, and for
 *    a Joinery Direct delivery to each;
 *  - the loop guard reads what arrived, so a message that is itself a forward
 *    is not relayed again by a rule;
 *  - the log line says "forward:" only for a destination the relay took, and
 *    names the refused and the untried ones as what they are;
 *  - the log line names its message, and carries no sender for sealed mail.
 *
 * Run: php tests/run.php db --only=rule_forward_at_ingest
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/lib/mailbox_test_fixture.php');
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/EmailServiceProvider.php'));

/** Records what reaches the relay instead of sending it; refuses the addresses in $refuse. */
class RfiRelay implements RawMessageRelay {
	public $calls = array();
	public $refuse = array();
	public function relayRawMessage(string $raw_mime, string $envelope_sender, array $destinations): array {
		$this->calls[] = array('raw' => $raw_mime, 'to' => $destinations);
		$map = array();
		foreach ($destinations as $d) { $map[$d] = !in_array($d, $this->refuse, true); }
		return $map;
	}
	public static function getKey(): string { return 'smtp'; } // no second transport to retry over
}
class RfiRouter extends InboundEmailRouter {
	public $relay;
	public function __construct() { parent::__construct(); $this->relay = new RfiRelay(); }
	public function resolveRelayProvider() { return $this->relay; }
}

try {
	$db = DbConnector::get_instance()->get_db_link();
	$suffix = bin2hex(random_bytes(4));
	mailbox_purge_domains('rfi-test-%', 'rfi-%@example.test');

	// Torn down last to first: the domains go before the member who holds their mailboxes.
	$owner_id = mailbox_make_user('rfi-' . $suffix . '@example.test');
	harness_defer(function () use ($owner_id) { harness_delete_users('usr_user_id = ?', array($owner_id)); });
	harness_defer(function () use ($db) {
		$db->exec("DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id IN
			(SELECT ied_inbound_email_domain_id FROM ied_inbound_email_domains WHERE ied_domain LIKE 'rfi-test-%')");
		mailbox_purge_domains('rfi-test-%');
	});
	$keys = (new SealedBox())->generateKeypair();
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $owner_id);
	$vault->set('uev_public_key', $keys['public']);
	$vault->set('uev_salt', SealedBox::b64url(random_bytes(16)));
	$vault->save();
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', intval($vault->key));

	/** A domain at $level, its one mailbox, and a rule that forwards everything with "report" in the subject. */
	$make = function (string $level, string $forward_to) use ($suffix, $owner_id) {
		$domain = new InboundEmailDomain(NULL);
		$domain->set('ied_domain', 'rfi-test-' . $level . '-' . $suffix . '.example');
		$domain->set('ied_is_enabled', true);
		$domain->set('ied_security_level', $level);
		$domain->save();
		$alias = new InboundEmailAlias(NULL);
		$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
		$alias->set('iea_alias', 'box');
		$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$alias->set('iea_is_enabled', true);
		$alias->prepare();
		$alias->save();
		InboundEmailMailboxGrant::sync_for_alias($alias->key, array($owner_id));
		$rule = new InboundEmailFilter(NULL);
		$rule->set('ief_iea_inbound_email_alias_id', intval($alias->key));
		$rule->set('ief_ied_inbound_email_domain_id', intval($domain->key));
		$rule->set('ief_name', 'harnesstest forward');
		$rule->set('ief_is_enabled', true);
		$rule->set('ief_match_subject', 'report');
		$rule->set('ief_action_forward_to', $forward_to);
		$rule->recordForwardAcknowledgment($owner_id);
		$rule->prepare();
		$rule->save();
		harness_register_row('ief_inbound_email_filters', 'ief_inbound_email_filter_id', intval($rule->key));
		return array(new InboundEmailDomain(intval($domain->key), TRUE), new InboundEmailAlias(intval($alias->key), TRUE));
	};
	$raw_for = function (string $token, array $extra = array()) {
		return implode("\r\n", array_merge(array(
			'Received: from mx.example.com by here.example; Tue, 22 Dec 2026 10:00:00 +0000',
			'From: "Shop, The" <shop@example.com>',
			'To: box@example.test',
			'Subject: report ' . $token,
			'Message-ID: <' . $token . '@example.com>'), $extra, array(
			'X-Kept: as it came',
			'MIME-Version: 1.0',
			'Content-Type: multipart/mixed; boundary="rfi-b"',
			'',
			'--rfi-b',
			'Content-Type: text/plain; charset=UTF-8',
			'',
			'The text of ' . $token . '.',
			'--rfi-b',
			'Content-Type: application/octet-stream; name="data.bin"',
			'Content-Disposition: attachment; filename="data.bin"',
			'Content-Transfer-Encoding: base64',
			'',
			base64_encode('attached bytes of ' . $token),
			'--rfi-b--',
			'')));
	};
	$log_for = function (InboundEmailDomain $domain) use ($db) {
		$q = $db->prepare("SELECT iel_destinations, iel_from_address, iel_iem_inbound_email_message_id FROM iel_inbound_email_logs
			WHERE iel_ied_inbound_email_domain_id = ? AND iel_status = 'filtered' ORDER BY iel_inbound_email_log_id DESC LIMIT 1");
		$q->execute(array(intval($domain->key)));
		return $q->fetch(PDO::FETCH_ASSOC) ?: array('iel_destinations' => '', 'iel_from_address' => null, 'iel_iem_inbound_email_message_id' => null);
	};
	$body_of = function (string $raw) { return substr($raw, strpos($raw, "\r\n\r\n")); };

	foreach (array(InboundEmailDomain::LEVEL_STANDARD, InboundEmailDomain::LEVEL_PRIVATE) as $level) {
		// -------------------------------------------------------------------
		section($level . ' mailbox: the forward is the message that arrived');

		$dest = 'elsewhere@example.test';
		list($domain, $alias) = $make($level, $dest);
		mailbox_confirm_forward_destination(intval($domain->key), intval($alias->key), $dest);
		$address = 'box@' . $domain->get('ied_domain');

		$router = new RfiRouter();
		$token = 'rfi-' . $level . '-' . $suffix;
		$raw = $raw_for($token);
		check($router->processEmail($raw, $address) === 0, 'the message is stored');
		check(count($router->relay->calls) === 1, 'the rule relays it once', count($router->relay->calls) . ' relayed');
		$sent = (string)($router->relay->calls[0]['raw'] ?? '');
		check($sent !== '' && $body_of($sent) === $body_of($raw), 'its text and its attachment are the ones that arrived, byte for byte');
		check(strpos($sent, "\r\nX-Kept: as it came\r\n") !== false && strpos($sent, 'Subject: report ' . $token . "\r\n") !== false,
			'and so are its other headers');
		$log = $log_for($domain);
		check(substr($log['iel_destinations'], -strlen(' -> forward:' . $dest)) === ' -> forward:' . $dest,
			'the log says the relay took it', $log['iel_destinations']);
		$q = $db->prepare('SELECT iem_inbound_email_message_id, iem_content_sealed FROM iem_inbound_email_messages WHERE iem_message_id_header = ?');
		$q->execute(array('<' . $token . '@example.com>'));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		check(intval($log['iel_iem_inbound_email_message_id']) === intval($row['iem_inbound_email_message_id'] ?? -1),
			'the log line names its message');
		if ($level === InboundEmailDomain::LEVEL_PRIVATE) {
			check(!empty($row['iem_content_sealed']), '(the stored row is sealed)');
			check((string)$log['iel_from_address'] === '', 'and carries no sender', (string)$log['iel_from_address']);
		} else {
			check(strpos((string)$log['iel_from_address'], 'shop@example.com') !== false, 'and its sender');
		}

		// -------------------------------------------------------------------
		section($level . ' mailbox: a message that is itself a forward is not relayed again');

		$router = new RfiRouter();
		$router->processEmail($raw_for('rfi-loop-' . $level . '-' . $suffix, array('X-Forwarded-By: Joinery Inbound Email')), $address);
		check(count($router->relay->calls) === 0, 'nothing reaches the relay');
		check(strpos($log_for($domain)['iel_destinations'], 'not_forwarded:' . $dest) !== false
			&& strpos($log_for($domain)['iel_destinations'], ' forward:') === false,
			'and the log says it was not forwarded', $log_for($domain)['iel_destinations']);

		// -------------------------------------------------------------------
		section($level . ' mailbox: a relay that refuses, and a destination nobody confirmed');

		$router = new RfiRouter();
		$router->relay->refuse = array($dest);
		$router->processEmail($raw_for('rfi-refused-' . $level . '-' . $suffix), $address);
		check(count($router->relay->calls) === 1 && strpos($log_for($domain)['iel_destinations'], '-> forward_failed:' . $dest) !== false,
			'a refused forward is logged as failed', $log_for($domain)['iel_destinations']);

		$db->prepare("UPDATE ifd_inbound_forward_destinations SET ifd_status = 'pending', ifd_confirmed_time = NULL
			WHERE ifd_ied_inbound_email_domain_id = ?")->execute(array(intval($domain->key)));
		$router = new RfiRouter();
		$router->processEmail($raw_for('rfi-unconfirmed-' . $level . '-' . $suffix), $address);
		check(count($router->relay->calls) === 0 && strpos($log_for($domain)['iel_destinations'], '-> not_forwarded:' . $dest) !== false,
			'one nobody confirmed is logged as not forwarded', $log_for($domain)['iel_destinations']);
		mailbox_confirm_forward_destination(intval($domain->key), intval($alias->key), $dest);

		// -------------------------------------------------------------------
		section($level . ' mailbox: a Joinery Direct delivery is forwarded whole');

		$router = new RfiRouter();
		$token = 'rfi-direct-' . $level . '-' . $suffix;
		$saved = $router->storeDirectMessage(
			array('sender' => '"Ana Ruiz" <ana@elsewhere.test>', 'subject' => 'report ' . $token,
				'message_id' => '<' . $token . '@elsewhere.test>', 'received_time' => gmdate('Y-m-d H:i:s')),
			array('body_plain' => 'The text of ' . $token . '.', 'body_html' => '', 'attachments' => array(
				array('filename' => 'data.bin', 'content_type' => 'application/octet-stream', 'content_id' => '',
					'is_inline' => false, 'bytes' => 'attached bytes of ' . $token))),
			$alias, $domain, $address, true);
		check(!empty($saved['message']) && count($router->relay->calls) === 1, 'it is stored, and relayed once');
		$sent = (string)($router->relay->calls[0]['raw'] ?? '');
		$bodies = $router->extractBodies($sent, $router->parseEmail($sent));
		$parts = $router->enumerateNonTextParts($sent);
		check(strpos((string)$bodies['plain'], 'The text of ' . $token . '.') !== false, 'with its text');
		check(count($parts) === 1 && $parts[0]->getName() === 'data.bin'
			&& (string)$parts[0]->getContents() === 'attached bytes of ' . $token, 'and its attachment',
			json_encode(array_map(function ($p) { return array($p->getName(), (string)$p->getContents()); }, $parts)));
		$log = $log_for($domain);
		check(strpos($log['iel_destinations'], '-> forward:' . $dest) !== false
			&& intval($log['iel_iem_inbound_email_message_id']) === intval($saved['message']->key), 'and logged as such');
		check(((string)$log['iel_from_address'] === '') === ($level === InboundEmailDomain::LEVEL_PRIVATE),
			'with a sender only where the mail is not sealed', (string)$log['iel_from_address']);
	}

	// -----------------------------------------------------------------------
	section('nothing plain is left behind');

	$q = $db->prepare("SELECT iem_raw_message, iem_raw_storage_driver, iem_raw_storage_key FROM iem_inbound_email_messages m
		JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id
		WHERE d.ied_domain = ?");
	$q->execute(array('rfi-test-' . InboundEmailDomain::LEVEL_PRIVATE . '-' . $suffix . '.example'));
	$kept = array_filter($q->fetchAll(PDO::FETCH_ASSOC), function ($r) {
		return (string)$r['iem_raw_message'] !== '' || (string)$r['iem_raw_storage_key'] !== '';
	});
	check(count($kept) === 0, 'no Private message kept a raw copy because a rule forwarded it');
} catch (Throwable $harness_e) {
	check(false, 'the suite ran to completion without throwing',
		get_class($harness_e) . ': ' . $harness_e->getMessage() . ' @ ' . $harness_e->getFile() . ':' . $harness_e->getLine());
}
harness_finish();
?>
