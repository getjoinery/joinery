<?php
/** @joinery-test
 * name: sealed_handoff
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * A mailbox that may not forward hands its mail to one mailbox here
 * (InboundEmailAlias::handoff_target(); mailbox docs § Never off the site
 * where the server cannot read the mail).
 *
 * At Fortress, or on a domain with Seal at the relay, no mail leaves the site.
 * A mailbox there may still name one other mailbox here that keeps mail at
 * least as safe, and its mail is then that mailbox's mail:
 *
 *  - the rule: Forward, one destination, a live mailbox here other than itself,
 *    at the same level or higher, sealed at the relay where the first one is;
 *    anything else hands off to nothing; a chain ends where it ends, a loop
 *    hands off to nothing;
 *  - mail the server opens on arrival is delivered there, sealed as mail sent
 *    to it, with no confirmation asked and nothing kept by the first mailbox;
 *  - the relay map gives the address that mailbox's seal target, and only
 *    while the handoff holds;
 *  - the pull files an entry sealed for it there, unopened, with the address
 *    it came to: a Fortress entry (client key) and a Private one (user key),
 *    across two domains too; one sealed to the address's own owner before the
 *    handoff was set stays in its own mailbox (reviewer2 B3);
 *  - a mailbox on a loop keeps the mail that arrives for it (B1);
 *  - a Joinery Direct preflight answers as that mailbox, and the delivery is
 *    filed there, on its domain (B2);
 *  - the editor saves a handoff and refuses an outside address and a loop.
 *
 * Run: php tests/run.php test-db --filter=sealed_handoff
 *
 * @version 1.1 - reviewer2's B1-B3: loops, Direct, mail sealed before the handoff; the editor; two domains
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(__DIR__ . '/lib/fortress_fixture.php');
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectEnvelope.php'));

if (!extension_loaded('sodium')) {
	harness_skip('sodium extension unavailable');
	harness_finish();
}

$db = DbConnector::get_instance()->get_db_link();
$stage = sys_get_temp_dir() . '/sho-' . bin2hex(random_bytes(4));
@mkdir($stage, 0700, true);
harness_defer(function () use ($stage) {
	foreach ((array)glob($stage . '/*') as $f) { @unlink($f); }
	@rmdir($stage);
});

/** Everything a test mailbox leaves behind, children first. */
$forget_mailbox = function (int $aid) use ($db): void {
	foreach (array(
		'DELETE FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id IN
			(SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ?)',
		'DELETE FROM ieg_inbound_email_mailbox_grants WHERE ieg_iea_inbound_email_alias_id = ?',
		'DELETE FROM iel_inbound_email_logs WHERE iel_iea_inbound_email_alias_id = ?',
		'DELETE FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ?',
	) as $sql) {
		try { $db->prepare($sql)->execute(array($aid)); } catch (\Throwable $e) {}
	}
};

/** A domain at $level, registered for teardown. */
$make_domain = function (string $label, string $level, bool $relay_seals, int $owner_id): InboundEmailDomain {
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'harnesstest-sho-' . $label . '-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_owner_usr_user_id', $owner_id);
	$domain->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($domain->key));
	if ($level !== InboundEmailDomain::LEVEL_STANDARD) {
		$domain->set_security_level($level);
	}
	$domain->set('ied_relay_seals_to_owner', $relay_seals);
	$domain->save();
	return new InboundEmailDomain(intval($domain->key), TRUE);
};

/** A mailbox on $domain, given to $member when one is named, registered for teardown. */
$make_mailbox = function (InboundEmailDomain $domain, string $name, string $mode, string $destinations, ?int $member)
		use ($forget_mailbox): InboundEmailAlias {
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
	$alias->set('iea_alias', $name);
	$alias->set('iea_delivery_mode', $mode);
	$alias->set('iea_destinations', $destinations);
	$alias->set('iea_is_enabled', true);
	$alias->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', intval($alias->key));
	harness_defer(function () use ($forget_mailbox, $alias) { $forget_mailbox(intval($alias->key)); });
	if ($member !== null) {
		InboundEmailMailboxGrant::sync_for_alias(intval($alias->key), array($member));
	}
	return new InboundEmailAlias(intval($alias->key), TRUE);
};

/** The same mailbox, read again, with $fields set in memory only. */
$as_if = function (InboundEmailAlias $alias, array $fields): InboundEmailAlias {
	$copy = new InboundEmailAlias(intval($alias->key), TRUE);
	foreach ($fields as $k => $v) { $copy->set($k, $v); }
	return $copy;
};
$key_of = function (?InboundEmailAlias $a): ?int { return $a ? intval($a->key) : null; };

$rows_for = function (int $aid) use ($db): array {
	$q = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_iea_inbound_email_alias_id = ?
		ORDER BY iem_inbound_email_message_id');
	$q->execute(array($aid));
	return $q->fetchAll(PDO::FETCH_ASSOC);
};

/** A spool pair as the relay writes it. Returns [seal path, meta path, spool id]. */
$entry = function (string $recipient, string $key_kind, string $public_key, string $body, array $over = array()) use ($stage): array {
	$spool_id = gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(6));
	$meta = array_merge(array(
		'spool_id' => $spool_id, 'recipient' => $recipient, 'envelope_sender' => 'alice@example.com',
		'message_id' => '<' . $spool_id . '@example.com>', 'in_reply_to' => '', 'references' => '',
		'date' => '', 'size' => strlen($body), 'authentication_results' => array(),
		'key_kind' => $key_kind, 'public_key' => $public_key, 'map_version' => 3,
		'received_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'key_generation' => 1,
	), $over);
	file_put_contents($stage . '/' . $spool_id . '.seal', $body);
	file_put_contents($stage . '/' . $spool_id . '.meta', json_encode($meta));
	return array($stage . '/' . $spool_id . '.seal', $stage . '/' . $spool_id . '.meta', $spool_id);
};
$consumer = new RelaySpoolConsumer(new MailboxRelay(NULL));
$ingest = new ReflectionMethod(RelaySpoolConsumer::class, 'ingestOne');
$pull = function (array $e) use ($consumer, $ingest): string {
	return (string)$ingest->invoke($consumer, $e[0], $e[1], $e[2]);
};

$exporter = (new ReflectionClass('RelayMapExporter'))->newInstanceWithoutConstructor();
$relay = new MailboxRelay(NULL);
$relay->set('mrl_last_health_json', json_encode(array('state' => 'ok', 'provisioned' => '3.16')));
(new ReflectionProperty('RelayMapExporter', 'relay'))->setValue($exporter, $relay);
$seal_target = new ReflectionMethod('RelayMapExporter', 'recipientSealTarget');

try {
	// ---------------------------------------------------------------- fixtures
	// info@: the owner's Fortress mailbox (store), on a Fortress domain.
	$fx = fortress_fixture('Ho');
	$box = $fx['box'];
	$pub = $fx['pub'];
	$owner_id = $fx['owner_id'];
	$domain = $fx['domain'];
	$info = $fx['alias'];
	$info_address = $fx['address'];
	$domain_name = (string)$domain->get('ied_domain');

	// abuse@: given to somebody else with a mail vault of their own, so where its
	// mail is sealed shows whose mailbox it went to.
	$other_pair = $box->generateKeypair();
	$other_pub = base64_encode(SealedBox::b64url_decode($other_pair['public']));
	$other_id = intval(make_user('SealedHandoffOther')->key);
	vault_fixture_client_vault($other_id, $other_pub, InboundEmailMessage::SEAL_SCOPE_FORTRESS);
	$abuse = $make_mailbox($domain, 'harnesstest_abuse', InboundEmailAlias::MODE_FORWARD, $info_address, $other_id);
	$abuse_address = 'harnesstest_abuse@' . $domain_name;

	// ---------------------------------------------------------------- the rule
	section('The rule: one mailbox here that keeps the mail as safe');
	check(!$abuse->forwarding_offered(), 'a Fortress mailbox may not forward');
	check($key_of($abuse->handoff_target()) === intval($info->key), 'Forward to one Fortress mailbox here hands off to it');
	check($key_of($abuse->handoff_end()) === intval($info->key), 'and its mail ends there');
	check($as_if($abuse, array('iea_delivery_mode' => InboundEmailAlias::MODE_FORWARD_AND_STORE))->handoff_target() === null,
		'Forward and store a copy hands off to nothing');
	check($as_if($abuse, array('iea_destinations' => $info_address . ',someone@example.com'))->handoff_target() === null,
		'two destinations hand off to nothing');
	check($as_if($abuse, array('iea_destinations' => 'someone@example.com'))->handoff_target() === null,
		'an outside address is never a handoff');
	check($as_if($abuse, array('iea_destinations' => 'nobody_here@' . $domain_name))->handoff_target() === null,
		'nor an address on this domain no mailbox answers');
	check($as_if($abuse, array('iea_destinations' => $abuse_address))->handoff_target() === null,
		'nor the mailbox itself');

	$standard = $make_domain('std', InboundEmailDomain::LEVEL_STANDARD, false, $owner_id);
	$plain_box = $make_mailbox($standard, 'harnesstest_plain', InboundEmailAlias::MODE_STORE, '', null);
	$plain_address = 'harnesstest_plain@' . (string)$standard->get('ied_domain');
	check($as_if($abuse, array('iea_destinations' => $plain_address))->handoff_target() === null,
		'a Standard mailbox does not keep Fortress mail as safe');
	$std_forward = $make_mailbox($standard, 'harnesstest_stdfwd', InboundEmailAlias::MODE_FORWARD, $info_address, null);
	check($std_forward->forwarding_offered() && $std_forward->handoff_target() === null && $std_forward->handoff_end() === null,
		'a mailbox that may forward, set to Forward to info@, has no handoff: it forwards');

	$hop = $make_mailbox($domain, 'harnesstest_hop', InboundEmailAlias::MODE_FORWARD, $info_address, $other_id);
	$chain = $as_if($abuse, array('iea_destinations' => 'harnesstest_hop@' . $domain_name));
	check($key_of($chain->handoff_target()) === intval($hop->key) && $key_of($chain->handoff_end()) === intval($info->key),
		'a chain hands off to the next mailbox and ends in the last');
	$loop_a = $make_mailbox($domain, 'harnesstest_loop_a', InboundEmailAlias::MODE_FORWARD,
		'harnesstest_loop_b@' . $domain_name, $other_id);
	$loop_b = $make_mailbox($domain, 'harnesstest_loop_b', InboundEmailAlias::MODE_FORWARD,
		'harnesstest_loop_a@' . $domain_name, $other_id);
	check($loop_a->handoff_target() !== null && $loop_a->handoff_end() === null, 'a loop hands off to nothing');
	try {
		$handler_box = $make_mailbox($domain, 'harnesstest_handler', InboundEmailAlias::MODE_STORE, '', $owner_id);
		$handler_box->set('iea_handler', 'harnesstest_handler');
		$handler_box->save();
		check($as_if($abuse, array('iea_destinations' => 'harnesstest_handler@' . $domain_name))->handoff_target() === null,
			'nor a handler mailbox');
	} catch (\Throwable $e) {
		check(false, 'a handler mailbox could be made for the check', $e->getMessage());
	}

	section('The editor saves a handoff and refuses the rest');
	$admin = make_user('SealedHandoffAdmin', 8);
	$save_new = function (string $local, string $destination) use ($admin, $domain, $owner_id, $db, $forget_mailbox): array {
		$session = SessionControl::get_instance();
		$session->set_api_user($admin->key);
		try {
			$r = harness_call_logic('plugins/mailbox/logic/admin_mailbox_alias_logic.php', 'admin_mailbox_alias_logic', array(
				'iea_ied_inbound_email_domain_id' => intval($domain->key), 'iea_alias' => $local,
				'iea_delivery_mode' => InboundEmailAlias::MODE_FORWARD, 'iea_destinations' => $destination,
				'iea_description' => '', 'iea_is_enabled' => '1', 'users_with_access' => array($owner_id),
			));
		} finally {
			$session->clear_api_user();
		}
		$q = $db->prepare('SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
			WHERE iea_ied_inbound_email_domain_id = ? AND iea_alias = ?');
		$q->execute(array(intval($domain->key), $local));
		$id = intval($q->fetchColumn());
		if ($id > 0) {
			harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', $id);
			harness_defer(function () use ($forget_mailbox, $id) { $forget_mailbox($id); });
		}
		return array($r, $id);
	};
	list($r, $id) = $save_new('harnesstest_ed_ok', $info_address);
	check((string)$r->redirect !== '' && $id > 0 && (new InboundEmailAlias($id, TRUE))->get('iea_delivery_mode') === InboundEmailAlias::MODE_FORWARD,
		'Forward to info@ is saved', (string)($r->data['error'] ?? ''));
	list($r, $id) = $save_new('harnesstest_ed_out', 'someone@example.com');
	check((string)$r->redirect === '' && $id === 0 && strpos((string)($r->data['error'] ?? ''), 'Forward to a mailbox on this site') !== false,
		'an outside address is refused, naming what is allowed');
	list($r, $id) = $save_new('harnesstest_ed_loop', 'harnesstest_loop_a@' . $domain_name);
	check((string)$r->redirect === '' && $id === 0, 'a mailbox whose mail would go round a loop is refused');

	// ---------------------------------------------------------------- arrival
	section('Mail the server opens on arrival is delivered there, sealed as its own');
	$message_id = '<sho-' . bin2hex(random_bytes(6)) . '@elsewhere.example>';
	$raw = fortress_raw(array('address' => $abuse_address), $message_id, 'Abuse report', 'quokkaword');
	$router = new InboundEmailRouter();
	check($router->processEmail($raw, $abuse_address) === 0, 'the message is accepted');
	$in_info = array_values(array_filter($rows_for(intval($info->key)), function ($r) use ($message_id) {
		return $r['iem_message_id_header'] === $message_id;
	}));
	check(count($in_info) === 1, 'it is stored once in info@');
	$row = $in_info[0] ?? array();
	check(strncmp((string)($row['iem_sealed_key'] ?? ''), 'v2.edgeseal.mail.', 17) === 0
		&& intval($row['iem_sealed_owner_user_id'] ?? 0) === $owner_id,
		'sealed to info@\'s owner\'s mail key, as mail sent to info@ is');
	check(strpos((string)($row['iem_subject'] ?? ''), 'Abuse report') === false
		&& strpos((string)($row['iem_body_plain'] ?? ''), 'quokkaword') === false, 'nothing of it is readable on the server');
	check($rows_for(intval($abuse->key)) === array(), 'abuse@ keeps nothing itself');
	$q = $db->prepare('SELECT iel_status, iel_destinations FROM iel_inbound_email_logs WHERE iel_iea_inbound_email_alias_id = ?
		ORDER BY iel_inbound_email_log_id DESC LIMIT 1');
	$q->execute(array(intval($abuse->key)));
	$log = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(($log['iel_status'] ?? '') === InboundEmailLog::STATUS_STORED
		&& strpos((string)($log['iel_destinations'] ?? ''), 'delivered here to ' . $info_address) !== false,
		'abuse@\'s log line says where it went', json_encode($log));
	check(!InboundForwardDestination::find(intval($domain->key), intval($abuse->key), $info_address),
		'nobody was asked to confirm');

	$id_loop = '<sho-loop-' . bin2hex(random_bytes(6)) . '@elsewhere.example>';
	$loop_address = 'harnesstest_loop_a@' . $domain_name;
	check($router->processEmail(fortress_raw(array('address' => $loop_address), $id_loop), $loop_address) === 0
		&& count(array_filter($rows_for(intval($loop_a->key)), function ($r) use ($id_loop) {
			return $r['iem_message_id_header'] === $id_loop;
		})) === 1, 'a mailbox on a loop keeps the mail that arrives for it (B1)');

	$broken = $as_if($abuse, array('iea_destinations' => 'someone@example.com'));
	$broken->save();
	$id_out = '<sho-out-' . bin2hex(random_bytes(6)) . '@elsewhere.example>';
	check($router->processEmail(fortress_raw(array('address' => $abuse_address), $id_out), $abuse_address) === 0
		&& count(array_filter($rows_for(intval($abuse->key)), function ($r) use ($id_out) {
			return $r['iem_message_id_header'] === $id_out;
		})) === 1, 'with an outside address it stores the mail itself, as before');
	$abuse = $as_if($abuse, array('iea_destinations' => $info_address));
	$abuse->save();
	$abuse = new InboundEmailAlias(intval($abuse->key), TRUE);

	// ---------------------------------------------------------------- relay map
	section('The relay map seals abuse@\'s mail to info@\'s key while the handoff holds');
	$domain->set('ied_relay_seals_to_owner', true);
	$domain->save();
	$domain = new InboundEmailDomain(intval($domain->key), TRUE);
	$abuse = new InboundEmailAlias(intval($abuse->key), TRUE);
	check($key_of($abuse->handoff_target()) === intval($info->key), 'under Seal at the relay it still hands off to info@');
	check($seal_target->invoke($exporter, $info, $domain) === array($pub, 'client', 1), 'info@ is sealed to its owner\'s mail key');
	check($seal_target->invoke($exporter, $abuse, $domain) === array($pub, 'client', 1), 'abuse@ to the same key');
	$own = $as_if($abuse, array('iea_delivery_mode' => InboundEmailAlias::MODE_STORE, 'iea_destinations' => ''));
	check($seal_target->invoke($exporter, $own, $domain) === array($other_pub, 'client', 1),
		'storing for itself, abuse@ is sealed to its own member\'s key');

	$fortress_only = $make_domain('fo', InboundEmailDomain::LEVEL_FORTRESS, false, $owner_id);
	$x_name = 'harnesstest_x@' . (string)$fortress_only->get('ied_domain');
	$x_box = $make_mailbox($fortress_only, 'harnesstest_x', InboundEmailAlias::MODE_FORWARD, $info_address, $other_id);
	check($key_of($x_box->handoff_end()) === intval($info->key), 'a Fortress mailbox on another domain may hand off to info@');
	check($seal_target->invoke($exporter, $x_box, $fortress_only) === array($pub, 'client', 1),
		'and is sealed to info@\'s key, by info@\'s domain, which seals at the relay where its own does not');
	$fo_box = $make_mailbox($fortress_only, 'harnesstest_fo', InboundEmailAlias::MODE_STORE, '', $owner_id);
	check($as_if($abuse, array('iea_destinations' => 'harnesstest_fo@' . (string)$fortress_only->get('ied_domain')))
		->handoff_target() === null, 'a Fortress mailbox on a domain not sealed at the relay does not keep it as safe');

	// ---------------------------------------------------------------- the pull
	section('The pull files a Fortress entry for abuse@ in info@, unopened');
	$abuse_rows = count($rows_for(intval($abuse->key)));
	$dek = random_bytes(32);
	$e = $entry($abuse_address, 'client', $pub, 'v1.edge.' . $box->aeadEncryptGcm('raw', $dek, 'mail:relay:x'), array(
		'sealed_dek' => 'v2.edgeseal.mail.' . $box->sealEdge($dek, $pub), 'key_scope' => 'mail'));
	check($pull($e) === 'pending', 'it is stored pending');
	$q = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_relay_spool_id = ?');
	$q->execute(array($e[2]));
	$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(intval($row['iem_iea_inbound_email_alias_id'] ?? 0) === intval($info->key), 'in info@');
	check(intval($row['iem_sealed_owner_user_id'] ?? 0) === $owner_id
		&& (string)($row['iem_sealed_key'] ?? '') === json_decode(file_get_contents($e[1]), true)['sealed_dek'],
		'under the relay\'s key, for info@\'s owner');
	check(strtolower((string)($row['iem_recipient'] ?? '')) === $abuse_address, 'with the address it came to');
	check($pull($e) === 'dedup', 'a second pull dedups');

	$e = $entry($x_name, 'client', $pub, 'v1.edge.' . $box->aeadEncryptGcm('raw', $dek, 'mail:relay:x'), array(
		'sealed_dek' => 'v2.edgeseal.mail.' . $box->sealEdge($dek, $pub), 'key_scope' => 'mail'));
	check($pull($e) === 'pending', 'an entry for a mailbox on another domain is stored pending');
	$q->execute(array($e[2]));
	$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(intval($row['iem_iea_inbound_email_alias_id'] ?? 0) === intval($info->key)
		&& intval($row['iem_ied_inbound_email_domain_id'] ?? 0) === intval($domain->key),
		'in info@, on info@\'s domain');

	$e = $entry($abuse_address, 'client', $other_pub, 'v1.edge.' . $box->aeadEncryptGcm('raw', $dek, 'mail:relay:x'), array(
		'sealed_dek' => 'v2.edgeseal.mail.' . $box->sealEdge($dek, $other_pub), 'key_scope' => 'mail'));
	check($pull($e) === 'pending', 'an entry sealed to abuse@\'s own owner before the handoff is stored');
	$q->execute(array($e[2]));
	$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(intval($row['iem_iea_inbound_email_alias_id'] ?? 0) === intval($abuse->key)
		&& intval($row['iem_sealed_owner_user_id'] ?? 0) === $other_id && intval($row['iem_key_generation'] ?? 0) === 1,
		'in abuse@ itself, openable by its owner (B3)');
	$abuse_rows++;

	section('A Private entry sealed at the relay is filed the same way');
	$p_owner = intval(make_user('SealedHandoffP')->key);
	$p_vault = vault_fixture_server_vault($p_owner);
	$p_other = intval(make_user('SealedHandoffP2')->key);
	$p_other_vault = vault_fixture_server_vault($p_other);
	$private = $make_domain('pv', InboundEmailDomain::LEVEL_PRIVATE, true, $p_owner);
	$p_name = (string)$private->get('ied_domain');
	$p_info = $make_mailbox($private, 'harnesstest_info', InboundEmailAlias::MODE_STORE, '', $p_owner);
	$p_abuse = $make_mailbox($private, 'harnesstest_abuse', InboundEmailAlias::MODE_FORWARD,
		'harnesstest_info@' . $p_name, $p_other);
	check(!$p_abuse->forwarding_offered() && $key_of($p_abuse->handoff_target()) === intval($p_info->key),
		'a Private mailbox sealed at the relay hands off to a Private one sealed at the relay');
	check($key_of($as_if($p_abuse, array('iea_destinations' => $info_address))->handoff_target()) === intval($info->key),
		'or to a Fortress one sealed at the relay');
	$e = $entry('harnesstest_abuse@' . $p_name, 'user', (string)$p_vault['public'], 'v2.seal.' . str_repeat('A', 80));
	check($pull($e) === 'pending', 'it is stored pending');
	$q->execute(array($e[2]));
	$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(intval($row['iem_iea_inbound_email_alias_id'] ?? 0) === intval($p_info->key)
		&& intval($row['iem_sealed_owner_user_id'] ?? 0) === $p_owner, 'in info@, for its owner to open at unlock');
	check($rows_for(intval($p_abuse->key)) === array() && count($rows_for(intval($abuse->key))) === $abuse_rows,
		'neither abuse@ was given a row by the handoff pulls');
	$e = $entry('harnesstest_abuse@' . $p_name, 'user', (string)$p_other_vault['public'], 'v2.seal.' . str_repeat('B', 80));
	check($pull($e) === 'pending', 'a Private entry sealed to abuse@\'s own owner before the handoff is stored');
	$q->execute(array($e[2]));
	$row = $q->fetch(PDO::FETCH_ASSOC) ?: array();
	check(intval($row['iem_iea_inbound_email_alias_id'] ?? 0) === intval($p_abuse->key)
		&& intval($row['iem_sealed_owner_user_id'] ?? 0) === $p_other, 'in abuse@ itself, for its own owner (B3)');

	// ---------------------------------------------------------------- Direct
	section('A Joinery Direct preflight answers as the mailbox it hands off to (B2)');
	$answer = MailboxDirectConsumer::resolveAddress($abuse_address);
	check(intval($answer['alias_id'] ?? 0) === intval($info->key) && intval($answer['user_id'] ?? 0) === $owner_id
		&& !empty($answer['stores_email']), 'abuse@, held by somebody else, answers as info@ and its owner');
	$same = $make_mailbox($domain, 'harnesstest_same', InboundEmailAlias::MODE_FORWARD, $info_address, $owner_id);
	check(intval(MailboxDirectConsumer::resolveAddress('harnesstest_same@' . $domain_name)['alias_id'] ?? 0) === intval($info->key),
		'one held by info@\'s own owner too');
	check(intval(MailboxDirectConsumer::resolveAddress($x_name)['domain_id'] ?? 0) === intval($domain->key),
		'one on another domain answers with info@\'s domain');

	$p2 = $make_domain('pv2', InboundEmailDomain::LEVEL_PRIVATE, true, $p_owner);
	$y_address = 'harnesstest_y@' . (string)$p2->get('ied_domain');
	$y_box = $make_mailbox($p2, 'harnesstest_y', InboundEmailAlias::MODE_FORWARD, 'harnesstest_info@' . $p_name, $p_other);
	$pre = MailboxDirectConsumer::resolveAddress($y_address);
	check(intval($pre['alias_id'] ?? 0) === intval($p_info->key), 'a Private mailbox on another domain answers as info@ there');
	$direct_id = '<sho-direct-' . bin2hex(random_bytes(6)) . '@example.com>';
	$envelope = DirectEnvelope::fromVerified(array(
		'kind' => 'mail', 'sender' => 'alice@example.com', 'sender_domain' => 'example.com',
		'recipient' => $y_address, 'recipient_user_id' => intval($pre['user_id'] ?? 0),
		'recipient_alias_id' => intval($pre['alias_id'] ?? 0),
		'nonce' => bin2hex(random_bytes(16)), 'timestamp' => gmdate('Y-m-d H:i:s'),
	));
	(new MailDirectHandler())->ingest($envelope, array(
		new DirectPart(array('role' => DirectProtocol::ROLE_HEADERS, 'content_type' => MailDirectHandler::HEADERS_CONTENT_TYPE,
			'bytes' => "Subject: Direct to y\r\nMessage-ID: " . $direct_id)),
		new DirectPart(array('role' => DirectProtocol::ROLE_BODY_TEXT, 'content_type' => 'text/plain; charset=utf-8',
			'bytes' => 'the direct body')),
	), true);
	$in = array_values(array_filter($rows_for(intval($p_info->key)), function ($r) use ($direct_id) {
		return $r['iem_message_id_header'] === $direct_id;
	}));
	check(count($in) === 1 && intval($in[0]['iem_ied_inbound_email_domain_id']) === intval($private->key)
		&& intval($in[0]['iem_sealed_owner_user_id'] ?? 0) === $p_owner,
		'the delivery is filed in info@, on its domain, sealed to its owner', json_encode(array_map(function ($r) {
			return array($r['iem_ied_inbound_email_domain_id'], $r['iem_sealed_owner_user_id']);
		}, $in)));
	check($rows_for(intval($y_box->key)) === array(), 'and not in the mailbox it was sent to');

	unset($hop, $loop_b, $fo_box, $same, $plain_box);
} catch (\Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
