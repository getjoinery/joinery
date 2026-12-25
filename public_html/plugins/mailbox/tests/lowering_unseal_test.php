<?php
/** @joinery-test
 * name: lowering_unseal
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Lowering unseal (specs/mailbox_lowering_unseal.md): a downgrade converges
 * sealed history back to plaintext.
 *
 *  - Round trip: seal → lower → unseal restores content byte-for-byte
 *    (subject/body/sender, outbound recipient), clears the sealed flags and
 *    key wrapping, and unseals attachment Files (ima_is_sealed back to false).
 *  - Caller scoping: only the caller's own rows converge; another holder's
 *    rows count in others_remaining and stay sealed.
 *  - Window gating: a closed window unseals nothing and answers locked.
 *  - Sealing-domain refusal: a Private domain is never unsealed.
 *  - Trash: a lowering leaves a sealed message there as it is, and opens it
 *    once it is restored.
 *  - A sealed raw copy, wherever it is kept: the opened one is a file, the row
 *    names it and no other, and the message's attachments are read from it. A
 *    row lowered without that (it names the sealed copy still) is read from the
 *    file, and put right (B518).
 *  - A lowering that was stopped: with the opened copy, raw or attachment,
 *    where the sealed one was and the row still sealed, the message reads and
 *    the next pass finishes it; a copy that is neither stays as it is (B525).
 *  - A raise that comes after a stopped lowering, with no vault open: whatever
 *    the lowering opened is sealed again or goes, wherever the raw copy was kept
 *    (B573, B539), and a raw copy that may be cut short is sealed as it is, in the
 *    owner's window (B545).
 *  - An attachment whose recorded length is the encoded one, or whose own bytes
 *    begin as sealed ones do, is known for the opened one (B568, B574).
 *  - Rows from before those were said on the row are put right without a read
 *    (B551).
 *  - Search key: aliasSealedContentActive() follows actual sealed content.
 *  - Lowering receipt render: progress/locked/completed/others variants.
 *  - mailbox/unseal_batch action refusals.
 *
 * Run: php tests/run.php db --filter=lowering_unseal
 *
 * @version 1.7 - a raise settles what a stopped lowering left; rows put right without a read
 * @version 1.6 - an attachment sealed in the browser's format that is as long as its recorded size; a raise after a stop
 * @version 1.5 - a lowering that was stopped
 * @version 1.4 - sealed raw copies in the row, on disk and in the file store
 * @version 1.3 - a message in Trash
 * @version 1.2 - window store is RamStore: no APCu probe, a CLI process holds windows as the web does
 * @version 1.1 - post-quantum sealing: keys from generateKeypair() (X-Wing), v2 seal prefixes
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php'); // harness_page_view()
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(__DIR__ . '/../../../tests/lib/cloud_fixtures.php'); // InMemoryBlobDriver
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/unseal_batch_logic.php'));
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

if (!vault_ensure_session()) {
	harness_skip('could not start a CLI session');
	harness_finish();
}

function lu_vault(int $user_id, string $public_b64): UserEncryptionVault {
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $user_id);
	$vault->set('uev_public_key', $public_b64);
	$vault->set('uev_salt', SealedBox::b64url(random_bytes(16)));
	$vault->save();
	$vault->load();
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', intval($vault->key));
	return $vault;
}

function lu_alias(int $domain_id, string $local, int $holder_id): InboundEmailAlias {
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', $domain_id);
	$alias->set('iea_alias', $local);
	$alias->set('iea_delivery_mode', 'store');
	$alias->set('iea_destinations', '');
	$alias->set('iea_is_enabled', true);
	$alias->save();
	$alias->load();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', intval($alias->key));
	InboundEmailMailboxGrant::sync_for_alias($alias->key, array($holder_id));
	harness_defer(function () use ($alias) {
		InboundEmailMailboxGrant::sync_for_alias($alias->key, array());
	});
	return $alias;
}

function lu_message(int $domain_id, int $alias_id, string $direction, string $subject, string $body, string $recipient): int {
	$msg = new InboundEmailMessage(NULL);
	$msg->set('iem_ied_inbound_email_domain_id', $domain_id);
	$msg->set('iem_iea_inbound_email_alias_id', $alias_id);
	$msg->set('iem_direction', $direction);
	$msg->set('iem_sender', 'sender@elsewhere.example');
	$msg->set('iem_recipient', $recipient);
	$msg->set('iem_subject', $subject);
	$msg->set('iem_body_plain', $body);
	$msg->save();
	$msg->load();
	harness_register_model('InboundEmailMessage', intval($msg->key));
	return intval($msg->key);
}

function lu_row(int $id): array {
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
	$stmt->execute(array($id));
	return $stmt->fetch(PDO::FETCH_ASSOC) ?: array();
}

try {

	// -----------------------------------------------------------------------
	section('fixtures: a Private domain, two holders, sealed history');

	$owner = make_user('LuOwner');
	$owner_id = intval($owner->key);
	$owner_kp = (new SealedBox())->generateKeypair();
	lu_vault($owner_id, $owner_kp['public']);

	$other = make_user('LuOther');
	$other_id = intval($other->key);
	$other_kp = (new SealedBox())->generateKeypair();
	lu_vault($other_id, $other_kp['public']);

	$dom = new InboundEmailDomain(NULL);
	$dom->set('ied_domain', 'lu-' . bin2hex(random_bytes(3)) . '.example');
	$dom->set('ied_is_enabled', true);
	$dom->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom->save();
	$dom->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom->key));
	$dom_id = intval($dom->key);

	$mine = lu_alias($dom_id, 'mine', $owner_id);
	$theirs = lu_alias($dom_id, 'theirs', $other_id);

	$m1 = lu_message($dom_id, intval($mine->key), 'inbound', 'first subject', 'first body plaintext', 'mine@' . $dom->get('ied_domain'));
	$m2 = lu_message($dom_id, intval($mine->key), 'inbound', 'second subject', 'second body plaintext', 'mine@' . $dom->get('ied_domain'));
	$m3 = lu_message($dom_id, intval($mine->key), 'outbound', 'sent subject', 'sent body plaintext', 'friend@far.example');
	$m4 = lu_message($dom_id, intval($theirs->key), 'inbound', 'their subject', 'their body plaintext', 'theirs@' . $dom->get('ied_domain'));

	$sealed = mailbox_protection_seal_batch($dom, 200);
	check($sealed['sealed'] === 4 && $sealed['remaining'] === 0,
		'the raise convergence seals all four rows', json_encode($sealed));

	// A sealed attachment File on m1, sealed under m1's own DEK — placed
	// after the row seal so the DEK wrapping exists to seal under.
	$att_plain = 'attachment plaintext bytes ' . bin2hex(random_bytes(6));
	$file = File::createFromBytes($att_plain, 'note.txt', 'text/plain', User::USER_SYSTEM, array('fil_private' => true));
	harness_register_model('File', intval($file->key));
	$crypto = new VaultCrypto();
	$m1_dek = $crypto->openItemDek((string)lu_row($m1)['iem_sealed_key'],
		vault_fixture_key($owner_kp['secret']));
	$file->replace_bytes($crypto->sealField($att_plain, $m1_dek, InboundEmailMessage::attachmentAd($m1, '2')));
	$att = new InboundMessageAttachment(NULL);
	$att->set('ima_iem_inbound_email_message_id', $m1);
	$att->set('ima_filename', 'note.txt');
	$att->set('ima_content_type', 'text/plain');
	$att->set('ima_mime_part', '2');
	$att->set('ima_fil_file_id', intval($file->key));
	$att->set('ima_is_sealed', true);
	$att->save();
	$att->load();
	harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', intval($att->key));

	// -----------------------------------------------------------------------
	section('a sealing domain is never unsealed');

	check(InboundEmailMessage::aliasSealedContentActive(intval($mine->key)),
		'sealed-content-active is true on a sealing domain');
	$res = mailbox_protection_unseal_batch($dom, $owner_id, 25);
	check($res['unsealed'] === 0 && $res['own_remaining'] === 0 && $res['others_remaining'] === 0,
		'the batch driver refuses a domain that still seals', json_encode($res));
	check(!empty(lu_row($m1)['iem_content_sealed']), 'the refused rows are untouched');

	// -----------------------------------------------------------------------
	section('lowered, window closed: locked, nothing converges');

	$dom->set('ied_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$dom->save();
	$dom = new InboundEmailDomain($dom_id, TRUE);

	check(InboundEmailMessage::aliasSealedContentActive(intval($mine->key)),
		'sealed-content-active stays true while leftovers remain');

	VaultUnlock::lockAll($owner_id);
	$msg1 = new InboundEmailMessage($m1, TRUE);
	check(InboundEmailMessage::unsealAndPersistContent($msg1) === false,
		'the primitive refuses with a closed window');
	check(!empty(lu_row($m1)['iem_content_sealed']), 'the row stays sealed');

	$res = mailbox_protection_unseal_batch($dom, $owner_id, 25);
	check(!empty($res['locked']) && $res['unsealed'] === 0,
		'the batch answers locked with a closed window', json_encode($res));
	check($res['own_remaining'] === 3 && $res['others_remaining'] === 1,
		'locked counts still split own vs others', json_encode($res));

	// -----------------------------------------------------------------------
	section('window open: history converges, caller-scoped, bounded');

	vault_fixture_open_window($owner_id, $owner_kp['secret']);
	harness_defer(function () use ($owner_id) { VaultUnlock::lockAll($owner_id); });

	$res = mailbox_protection_unseal_batch($dom, $owner_id, 2);
	check($res['unsealed'] === 2 && $res['own_remaining'] === 1,
		'a bounded pass converges exactly the batch size', json_encode($res));
	$res = mailbox_protection_unseal_batch($dom, $owner_id, 25);
	check($res['unsealed'] === 1 && $res['own_remaining'] === 0 && $res['others_remaining'] === 1,
		'the next pass finishes the callers rows and names the others', json_encode($res));

	$r1 = lu_row($m1);
	check(empty($r1['iem_content_sealed']) && $r1['iem_sealed_key'] === null
		&& $r1['iem_sealed_owner_user_id'] === null && intval($r1['iem_key_generation']) === 0,
		'the sealed flags and key wrapping are fully cleared');
	check($r1['iem_subject'] === 'first subject' && $r1['iem_body_plain'] === 'first body plaintext'
		&& $r1['iem_sender'] === 'sender@elsewhere.example',
		'content is restored byte-for-byte');
	$r3 = lu_row($m3);
	check($r3['iem_recipient'] === 'friend@far.example',
		'an outbound rows sealed recipient is restored');
	$r2 = lu_row($m2);
	check($r2['iem_recipient'] === 'mine@' . $dom->get('ied_domain'),
		'an inbound rows routing recipient (never sealed) is untouched');

	$att = new InboundMessageAttachment(intval($att->key), TRUE);
	check(!$att->get('ima_is_sealed'), 'the attachment manifest row is unsealed');
	$file = new File(intval($file->key), TRUE);
	check($file->read_bytes('original') === $att_plain, 'the attachment File bytes are plaintext again');

	$r4 = lu_row($m4);
	check(!empty($r4['iem_content_sealed']), 'the other holders row stays sealed — not this sessions key');

	check(!InboundEmailMessage::aliasSealedContentActive(intval($mine->key)),
		'sealed-content-active is false once the mailbox converges — plaintext search resumes');
	check(InboundEmailMessage::aliasSealedContentActive(intval($theirs->key)),
		'the other holders mailbox still reads as sealed content');

	$counts = mailbox_protection_unseal_counts($dom, $owner_id);
	check($counts['own'] === 0 && $counts['others'] === 1,
		'the editor counts match', json_encode($counts));

	// -----------------------------------------------------------------------
	section('a row that fails to unseal is stamped, passed by, and still counted');

	$dom2 = new InboundEmailDomain(NULL);
	$dom2->set('ied_domain', 'lu2-' . bin2hex(random_bytes(3)) . '.example');
	$dom2->set('ied_is_enabled', true);
	$dom2->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom2->save();
	$dom2->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom2->key));
	$box2 = lu_alias(intval($dom2->key), 'mine2', $owner_id);
	$bad = lu_message(intval($dom2->key), intval($box2->key), 'inbound', 'broken subject', 'broken body', 'mine2@' . $dom2->get('ied_domain'));
	$fine = lu_message(intval($dom2->key), intval($box2->key), 'inbound', 'fine subject', 'fine body', 'mine2@' . $dom2->get('ied_domain'));
	mailbox_protection_seal_batch($dom2, 200);
	$good_cipher = (string)lu_row($bad)['iem_subject'];
	InboundEmailMessage::updateColumns($bad, array('iem_subject' => substr($good_cipher, 0, -6) . 'AAAAAA'));
	$dom2->set('ied_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$dom2->save();
	$dom2 = new InboundEmailDomain(intval($dom2->key), TRUE);
	$res = mailbox_protection_unseal_batch($dom2, $owner_id, 25);
	check($res['unsealed'] === 1 && $res['own_remaining'] === 1 && !empty(lu_row($bad)['iem_content_sealed'])
		&& !empty(lu_row($bad)['iem_unseal_attempt_time']) && empty(lu_row($fine)['iem_content_sealed']),
		'the good row unseals; the broken one stays sealed, stamped and counted', json_encode($res));
	$res = mailbox_protection_unseal_batch($dom2, $owner_id, 25);
	check($res['unsealed'] === 0 && $res['own_remaining'] === 1, 'the next pass passes it by', json_encode($res));
	InboundEmailMessage::updateColumns($bad, array('iem_subject' => $good_cipher));
	DbConnector::get_instance()->get_db_link()->prepare("UPDATE iem_inbound_email_messages SET iem_unseal_attempt_time = NOW() AT TIME ZONE 'UTC' - INTERVAL '2 hours'
		WHERE iem_inbound_email_message_id = ?")->execute(array($bad));
	$res = mailbox_protection_unseal_batch($dom2, $owner_id, 25);
	check($res['unsealed'] === 1 && $res['own_remaining'] === 0 && empty(lu_row($bad)['iem_unseal_attempt_time']),
		'once due (and readable) it unseals and the stamp is cleared', json_encode($res));

	// -----------------------------------------------------------------------
	section('a message in Trash stays sealed through a lowering, and opens once restored');

	$dom3 = new InboundEmailDomain(NULL);
	$dom3->set('ied_domain', 'lu3-' . bin2hex(random_bytes(3)) . '.example');
	$dom3->set('ied_is_enabled', true);
	$dom3->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom3->save();
	$dom3->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom3->key));
	$box3 = lu_alias(intval($dom3->key), 'mine3', $owner_id);
	$binned = lu_message(intval($dom3->key), intval($box3->key), 'inbound', 'binned subject', 'binned body', 'mine3@' . $dom3->get('ied_domain'));
	(new InboundEmailMessage($binned, TRUE))->soft_delete();
	$res = mailbox_protection_seal_batch($dom3, 200);
	check($res['sealed'] === 1 && !empty(lu_row($binned)['iem_content_sealed']), 'the raise sealed it in Trash', json_encode($res));
	$dom3->set('ied_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$dom3->save();
	$dom3 = new InboundEmailDomain(intval($dom3->key), TRUE);
	$res = mailbox_protection_unseal_batch($dom3, $owner_id, 25);
	check($res['unsealed'] === 0 && $res['own_remaining'] === 0 && !empty(lu_row($binned)['iem_content_sealed']),
		'the lowering leaves it, and is owed nothing for it', json_encode($res));
	$mail = new MailboxService(MailboxViewer::forUser($owner_id, 0));
	check($mail->restoreFromTrash(array($binned)) === 1 && lu_row($binned)['iem_delete_time'] === null, 'its owner restores it');
	check(mailbox_protection_owner_has_unseal_work($owner_id), 'the reader sees there is something to open');
	$res = mailbox_protection_unseal_batch($dom3, $owner_id, 25);
	check($res['unsealed'] === 1 && lu_row($binned)['iem_subject'] === 'binned subject' && lu_row($binned)['iem_body_plain'] === 'binned body',
		'and the next pass opens it', json_encode($res));

	// -----------------------------------------------------------------------
	section('a sealed raw copy opens with its message, wherever it was kept (B518)');

	$store = new InMemoryBlobDriver();
	$store_id = 990517001;   // a target id no row has
	CloudStorageDriverFactory::$test_drivers[$store_id] = $store;
	harness_defer(function () use ($store_id) { unset(CloudStorageDriverFactory::$test_drivers[$store_id]); });
	$dom4 = new InboundEmailDomain(NULL);
	$dom4->set('ied_domain', 'lu4-' . bin2hex(random_bytes(3)) . '.example');
	$dom4->set('ied_is_enabled', true);
	$dom4->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom4->save();
	$dom4->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom4->key));
	$box4 = lu_alias(intval($dom4->key), 'mine4', $owner_id);
	$original = "From: sender@elsewhere.example\r\nSubject: with a list\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"B\"\r\n\r\n"
		. "--B\r\nContent-Type: text/plain\r\n\r\nthe words\r\n--B\r\nContent-Type: text/csv; name=\"list.csv\"\r\n"
		. "Content-Disposition: attachment; filename=\"list.csv\"\r\n\r\na;b;c\r\n--B--\r\n";
	$mine4 = 'mine4@' . $dom4->get('ied_domain');
	$kept_in = array();
	foreach (array('the row', 'a file', 'the file store') as $where) {
		$kept_in[$where] = lu_message(intval($dom4->key), intval($box4->key), 'inbound', 'with a list', 'the words', $mine4);
	}
	mailbox_protection_seal_batch($dom4, 200);
	$crypto = new VaultCrypto();
	$ciphers = array();
	/** Put $bytes where a message's raw copy is kept; the row says $sealed. */
	$keep_raw = function (int $id, string $where, string $bytes, bool $sealed) use ($store, $store_id) {
		$columns = array('iem_raw_sealed' => $sealed);
		if ($where === 'the row') {
			$columns['iem_raw_message'] = $bytes;
		} else {
			$key = RawMessageStore::keyFor($id);
			$columns += array('iem_raw_storage_driver' => $where === 'a file' ? 'local' : 'cloud', 'iem_raw_storage_key' => $key);
			if ($where === 'a file') {
				RawMessageStore::write($id, $bytes);
			} else {
				$store->objects['lu/' . $key] = $bytes;
				$columns += array('iem_raw_bkt_backup_target_id' => $store_id, 'iem_raw_remote_key' => 'lu/' . $key);
			}
		}
		InboundEmailMessage::updateColumns($id, $columns);
	};
	foreach ($kept_in as $where => $id) {
		// As a message arrives whose attachments could not be stored as files.
		$dek = $crypto->openItemDek((string)lu_row($id)['iem_sealed_key'], vault_fixture_key($owner_kp['secret']));
		$ciphers[$where] = $crypto->sealField($original, $dek, InboundEmailMessage::rawAd($id));
		$keep_raw($id, $where, $ciphers[$where], true);
		check((new InboundEmailMessage($id, TRUE))->getRawMessage() === $original, 'sealed, its copy in ' . $where . ' opens (precondition)');
	}
	$dom4->set('ied_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$dom4->save();
	$dom4 = new InboundEmailDomain(intval($dom4->key), TRUE);
	$res = mailbox_protection_unseal_batch($dom4, $owner_id, 25);
	check($res['unsealed'] === 3 && $res['own_remaining'] === 0, 'the lowering opens all three', json_encode($res));
	/** Does the row name the opened copy, on disk, and no other? */
	$names_file = function (int $id): bool {
		$r = lu_row($id);
		return empty($r['iem_raw_sealed']) && $r['iem_raw_storage_driver'] === 'local' && $r['iem_raw_storage_key'] === RawMessageStore::keyFor($id)
			&& (string)$r['iem_raw_message'] === '' && $r['iem_raw_bkt_backup_target_id'] === null && $r['iem_raw_remote_key'] === null;
	};
	foreach ($kept_in as $where => $id) {
		// Looked at before the message is read: a read puts a row right that does not.
		$named = $names_file($id);
		$msg = new InboundEmailMessage($id, TRUE);
		$part = $msg->getRawMimePart('2');
		check($named && $msg->getRawMessage() === $original && ($part['content'] ?? '') === 'a;b;c',
			'kept in ' . $where . ': the row names the opened copy, and the message and its attachment read',
			substr((string)$msg->getRawMessage(), 0, 12) . ' ' . json_encode(array_intersect_key(lu_row($id), array('iem_raw_storage_driver' => 1, 'iem_raw_storage_key' => 1, 'iem_raw_remote_key' => 1))));
	}
	check(!$store->objects, 'the sealed copy is gone from the file store', json_encode(array_keys($store->objects)));

	// -----------------------------------------------------------------------
	section('a message lowered while its row went on naming the sealed copy (B518)');

	$broken = array();
	foreach (array('the row', 'the file store') as $where) {
		$broken[$where] = $id = lu_message(intval($dom4->key), intval($box4->key), 'inbound', 'with a list', 'the words', $mine4);
		RawMessageStore::write($id, $original);
		$keep_raw($id, $where, $ciphers[$where], false);
		$msg = new InboundEmailMessage($id, TRUE);
		// Opened on a page view, as the reader's download link does.
		$part = harness_page_view(function () use ($msg) { return $msg->getRawMimePart('2'); });
		check(($part['content'] ?? '') === 'a;b;c' && $msg->getRawMessage() === $original,
			'kept in ' . $where . ': read from the file the lowering wrote', json_encode($part));
		check($names_file($id) && (new InboundEmailMessage($id, TRUE))->getRawMessage() === $original, 'which the row names from then on');
	}
	check(!$store->objects, 'and the sealed one is gone from the file store', json_encode(array_keys($store->objects)));

	$again = $broken['the file store'];
	$keep_raw($again, 'the file store', $original, false);
	RawMessageStore::removeOffloaded($again, RawMessageStore::descriptorOf(new InboundEmailMessage($again, TRUE)));
	check(count($store->objects) === 1, 'offloaded again to the same place: the new copy is not taken for the old one');

	$lost = lu_message(intval($dom4->key), intval($box4->key), 'inbound', 'with a list', 'the words', $mine4);
	$keep_raw($lost, 'the row', $ciphers['the row'], false);
	check((new InboundEmailMessage($lost, TRUE))->getRawMessage() === null && lu_row($lost)['iem_raw_message'] === $ciphers['the row'],
		'with no such file there is no raw to read, and the row is left as it is');

	$deleted = lu_message(intval($dom4->key), intval($box4->key), 'inbound', 'with a list', 'the words', $mine4);
	RawMessageStore::write($deleted, $original);
	$keep_raw($deleted, 'the row', $ciphers['the row'], false);
	$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($deleted));
	check(is_file($path), 'one never read since (precondition)');
	(new InboundEmailMessage($deleted, TRUE))->permanent_delete();
	check(!is_file($path), 'deleted for good, it takes the opened copy with it');

	// -----------------------------------------------------------------------
	section('a lowering that was stopped is taken up again (B525)');

	$dom4->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom4->save();
	$dom4 = new InboundEmailDomain(intval($dom4->key), TRUE);
	$reads = function (int $id): string {
		try { return (string)(new InboundEmailMessage($id, TRUE))->getRawMessage(); } catch (\Throwable $e) { return 'does not open: ' . $e->getMessage(); }
	};
	$stopped = array();
	foreach (array('the row', 'a file', 'the file store', 'neither', 'cut short', 'attachment', 'neither attachment', 'browser attachment') as $what) {
		$stopped[$what] = lu_message(intval($dom4->key), intval($box4->key), 'inbound', 'with a list', 'the words', $mine4);
		InboundEmailMessage::updateColumns($stopped[$what], array('iem_size_bytes' => strlen($original)));
	}
	mailbox_protection_seal_batch($dom4, 200);
	foreach (array('the row', 'a file', 'the file store') as $where) {
		$id = $stopped[$where];
		$dek = $crypto->openItemDek((string)lu_row($id)['iem_sealed_key'], vault_fixture_key($owner_kp['secret']));
		$keep_raw($id, $where, $crypto->sealField($original, $dek, InboundEmailMessage::rawAd($id)), true);
		RawMessageStore::write($id, $original);   // stopped here: the row was not told
		$source = InboundEmailMessage::rawAd($id);
		check(SealedEgressGuard::isolate(function () use ($id, $reads, $source, $original) {
			return $reads($id) === $original && in_array($source, SealedEgressGuard::sources(), true);
		}), 'its copy in ' . $where . ', opened or not, is guarded as sealed mail (B584)');
		InboundEmailMessage::updateColumns($id, array('iem_raw_sealed' => true));
		$viewed = empty(lu_row($id)['iem_raw_sealed']) ? 'not said to be sealed' : harness_page_view(function () use ($reads, $id) { return $reads($id); });
		check($viewed === $original, 'its sealed copy in ' . $where . ', stopped once the opened one was written: the message reads on a page view', $viewed);
	}
	$keep_raw($stopped['neither'], 'a file', 'no message, and not sealed', true);
	$keep_raw($stopped['cut short'], 'a file', substr($original, 0, -20), true);
	check(strpos($reads($stopped['neither']) . $reads($stopped['cut short']), $original) === false && strpos($reads($stopped['cut short']), 'does not open') === 0
		&& strpos($reads($stopped['neither']), 'does not open') === 0, 'a copy that is neither sealed nor the whole message does not open');
	$atts = array();
	foreach (array('attachment' => $att_plain, 'neither attachment' => substr($att_plain, 0, -3)) as $what => $bytes) {
		$opened_file = File::createFromBytes($bytes, 'note.txt', 'text/plain', User::USER_SYSTEM, array('fil_private' => true));
		harness_register_model('File', intval($opened_file->key));
		$atts[$what] = new InboundMessageAttachment(NULL);
		foreach (array('ima_iem_inbound_email_message_id' => $stopped[$what], 'ima_filename' => 'note.txt', 'ima_content_type' => 'text/plain',
				'ima_mime_part' => '2', 'ima_size_bytes' => strlen($att_plain), 'ima_fil_file_id' => intval($opened_file->key), 'ima_is_sealed' => true) as $column => $value) {
			$atts[$what]->set($column, $value);
		}
		$atts[$what]->save();
		harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', intval($atts[$what]->key));
	}
	$opened_att = InboundEmailMessage::openSealedAttachment(new InboundEmailMessage($stopped['attachment'], TRUE), $atts['attachment'], $att_plain);
	check($opened_att === $att_plain, 'an attachment opened before the stop reads too');
	// Raised again before a pass took it up: the seal pass and Setup count it.
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT count(*) FROM iem_inbound_email_messages m WHERE m.iem_inbound_email_message_id = ? AND '
		. mailbox_protection_plain_raw_sql('m'));
	$q->execute(array($stopped['a file']));
	check(intval($q->fetchColumn()) === 1, 'an opened raw copy that was read is one the sealing pass owes work');

	// The size of an attachment from an IMAP mailbox is the encoded one, and the
	// browser's format can be exactly that long (B566).
	$small = random_bytes(1199);
	$edge_id = $stopped['browser attachment'];
	$dek = $crypto->openItemDek((string)lu_row($edge_id)['iem_sealed_key'], vault_fixture_key($owner_kp['secret']));
	$edge_bytes = $crypto->sealFieldForBrowser($small, $dek, InboundEmailMessage::attachmentAd($edge_id, '2'));
	$edge_file = File::createFromBytes($edge_bytes, 'logo.png', 'image/png', User::USER_SYSTEM, array('fil_private' => true));
	harness_register_model('File', intval($edge_file->key));
	$edge_att = new InboundMessageAttachment(NULL);
	foreach (array('ima_iem_inbound_email_message_id' => $edge_id, 'ima_filename' => 'logo.png', 'ima_content_type' => 'image/png',
			'ima_mime_part' => '2', 'ima_size_bytes' => strlen($edge_bytes), 'ima_fil_file_id' => intval($edge_file->key), 'ima_is_sealed' => true) as $column => $value) {
		$edge_att->set($column, $value);
	}
	$edge_att->save();
	harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', intval($edge_att->key));
	check(strlen(chunk_split(base64_encode($small), 76, "\r\n")) === strlen($edge_bytes), 'an encoded size that is the length of the sealed bytes (precondition)');

	$dom4->set('ied_security_level', InboundEmailDomain::LEVEL_STANDARD);
	$dom4->save();
	$dom4 = new InboundEmailDomain(intval($dom4->key), TRUE);
	$res = mailbox_protection_unseal_batch($dom4, $owner_id, 25);
	$edge_done = new InboundMessageAttachment(intval($edge_att->key), TRUE);
	check(!$edge_done->get('ima_is_sealed') && (new File(intval($edge_done->get('ima_fil_file_id')), TRUE))->read_bytes('original') === $small,
		'an attachment sealed in the browser is opened, not taken for one that is');
	check($res['own_remaining'] === 3, 'the next pass finishes all but the three that cannot be', json_encode($res));
	foreach (array('the row', 'a file', 'the file store') as $where) {
		$id = $stopped[$where];
		check($names_file($id) && $reads($id) === $original, 'kept in ' . $where . ': the row names the opened copy, and it reads', $reads($id));
	}
	check(!$store->objects || array_keys($store->objects) === array('lu/' . RawMessageStore::keyFor($again)), 'the sealed copy is gone from the file store', json_encode(array_keys($store->objects)));
	$done = new InboundMessageAttachment(intval($atts['attachment']->key), TRUE);
	check(!$done->get('ima_is_sealed') && (new File(intval($done->get('ima_fil_file_id')), TRUE))->read_bytes('original') === $att_plain
		&& empty(lu_row($stopped['attachment'])['iem_content_sealed']), 'stopped after an attachment was opened: that one too');
	foreach (array('neither' => 'no message, and not sealed', 'cut short' => substr($original, 0, -20)) as $what => $bytes) {
		$id = $stopped[$what];
		check(!empty(lu_row($id)['iem_raw_sealed']) && file_get_contents(RawMessageStore::localPathForKey(RawMessageStore::keyFor($id))) === $bytes,
			'a copy that is ' . $what . ': the message stays sealed, and the copy as it is');
	}
	check(!empty(lu_row($stopped['neither attachment'])['iem_content_sealed']), 'so does one whose attachment is not as long as it was');

	$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($stopped['a file']));
	$was = fopen($path, 'rb');
	RawMessageStore::write($stopped['a file'], 'Subject: another copy');
	check(stream_get_contents($was) === $original && file_get_contents($path) === 'Subject: another copy',
		'a copy is replaced whole: the one that was there is not written over');
	fclose($was);
	file_put_contents($path . '.0a1b2c3d.part', 'Subject: ano');
	RawMessageStore::remove(array('driver' => 'local', 'key' => RawMessageStore::keyFor($stopped['a file'])));
	check(!glob($path . '*'), 'and what a stopped write leaves goes with the message\'s copy', json_encode(glob($path . '*')));
	file_put_contents($path . '.0a1b2c3d.part', 'Subject: ano');
	touch($path . '.0a1b2c3d.part', time() - 90000);
	file_put_contents($path . '.1a1b2c3d.part', 'Subject: ano');
	$done = InboundEmailMessage::purgeStoppedWrites();
	check(!is_file($path . '.0a1b2c3d.part') && is_file($path . '.1a1b2c3d.part') && $done['removed'] > 0,
		'or a day later, by the daily task; one that may still be written stays', json_encode($done));
	unlink($path . '.1a1b2c3d.part');

	// -----------------------------------------------------------------------
	section('a raise after a lowering that was stopped, no vault open (B573)');

	$dom5 = new InboundEmailDomain(NULL);
	$dom5->set('ied_domain', 'lu5-' . bin2hex(random_bytes(3)) . '.example');
	$dom5->set('ied_is_enabled', true);
	$dom5->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$dom5->save();
	$dom5->load();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', intval($dom5->key));
	$box5 = lu_alias(intval($dom5->key), 'mine5', $owner_id);
	$mine5 = 'mine5@' . $dom5->get('ied_domain');
	$level5 = function (string $level) use (&$dom5) {
		$dom5->set('ied_security_level', $level);
		$dom5->save();
		$dom5 = new InboundEmailDomain(intval($dom5->key), TRUE);
	};
	$dek_of = function (int $id) use ($crypto, $owner_kp): string {
		return $crypto->openItemDek((string)lu_row($id)['iem_sealed_key'], vault_fixture_key($owner_kp['secret']));
	};
	/** A sealed message on the fifth domain. */
	$sealed_message = function () use (&$dom5, $box5, $mine5, $original): int {
		$id = lu_message(intval($dom5->key), intval($box5->key), 'inbound', 'with a list', 'the words', $mine5);
		InboundEmailMessage::updateColumns($id, array('iem_size_bytes' => strlen($original)));
		mailbox_protection_seal_batch($dom5, 200);
		$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($id));
		harness_defer(function () use ($path) { if (is_file($path)) { unlink($path); } });
		return $id;
	};
	/** Its attachment, kept as $bytes; $set = columns of the row. */
	$attach = function (int $id, string $bytes, array $set) use ($owner_id): InboundMessageAttachment {
		$f = File::createFromBytes($bytes, 'note.txt', 'text/plain', $owner_id, array('fil_private' => true));
		harness_register_model('File', intval($f->key));
		$att = new InboundMessageAttachment(NULL);
		foreach ($set + array('ima_iem_inbound_email_message_id' => $id, 'ima_filename' => 'note.txt', 'ima_content_type' => 'text/plain',
				'ima_mime_part' => '2', 'ima_size_bytes' => strlen($bytes), 'ima_fil_file_id' => intval($f->key), 'ima_is_sealed' => true) as $column => $value) {
			$att->set($column, $value);
		}
		$att->save();
		harness_register_row('ima_inbound_message_attachments', 'ima_inbound_message_attachment_id', intval($att->key));
		return $att;
	};
	$path_of = function (int $id): string { return RawMessageStore::localPathForKey(RawMessageStore::keyFor($id)); };
	/** How a lowering says that it has begun, on a row it did not finish. */
	$begun = function (int $id) {
		InboundEmailMessage::updateColumns($id, array('iem_unseal_attempt_time' => gmdate('Y-m-d H:i:s', time() - MailboxUnsealConvergence::RETRY_SECONDS - 1)));
	};
	// Sealed first, all of them: the pass that seals one settles any that a lowering began.
	$half = array();
	foreach (array('the row', 'a file', 'the file store', 'not said yet', 'said') as $what) { $half[$what] = $sealed_message(); }
	$untouched = $sealed_message();
	foreach (array('the row', 'a file', 'the file store') as $where) {
		$id = $half[$where];
		$keep_raw($id, $where, $crypto->sealField($original, $dek_of($id), InboundEmailMessage::rawAd($id)), false);
		RawMessageStore::write($id, $original);
		$begun($id);
	}
	// One attachment opened, the row still saying it is sealed; one opened, and said.
	$half_atts = array();
	foreach (array('not said yet' => true, 'said' => false) as $what => $flag) {
		$half_atts[$what] = $attach($half[$what], $att_plain, array('ima_is_sealed' => $flag));
		$begun($half[$what]);
	}
	$sealed_still = $crypto->sealField($att_plain, $dek_of($untouched), InboundEmailMessage::attachmentAd($untouched, '2'));
	$untouched_att = $attach($untouched, $sealed_still, array('ima_size_bytes' => strlen($att_plain)));
	$begun($untouched);

	VaultUnlock::lockAll($owner_id);
	check(mailbox_protection_backlog_count(intval($dom5->key)) === 6, 'all six are counted: the row says that a lowering began', (string)mailbox_protection_backlog_count(intval($dom5->key)));
	$res = mailbox_protection_seal_batch($dom5, 200);
	check($res['remaining'] === 0, 'one pass settles them, no vault open', json_encode($res));
	foreach (array('the row', 'the file store') as $where) {
		$r = lu_row($half[$where]);
		$sealed_copy = $where === 'the row' ? (string)$r['iem_raw_message'] : (string)($store->objects['lu/' . RawMessageStore::keyFor($half[$where])] ?? '');
		check(!is_file($path_of($half[$where])) && !empty($r['iem_raw_sealed']) && strpos($sealed_copy, 'v1.aead.') === 0,
			'the raw copy in ' . $where . ': the opened file is gone, and the row names the sealed one', json_encode(array(is_file($path_of($half[$where])), $r['iem_raw_sealed'])));
	}
	$r = lu_row($half['a file']);
	$from_raw = (new MultiInboundMessageAttachment(array('message_id' => $half['a file'], 'file_backed' => true)))->first();
	check(!is_file($path_of($half['a file'])) && (string)$r['iem_raw_storage_key'] === '' && $from_raw && $from_raw->get('ima_filename') === 'list.csv',
		'the raw copy in a file, opened in its place: its attachment is taken out, sealed, and it goes');
	foreach ($half_atts as $what => $att) {
		$old_file = intval($att->get('ima_fil_file_id'));
		$att = new InboundMessageAttachment(intval($att->key), TRUE);
		$f = new File(intval($att->get('ima_fil_file_id')), TRUE);
		harness_register_model('File', intval($f->key));
		$stored = (string)$f->read_bytes('original');
		check(intval($f->key) !== $old_file && $f->get('fil_content_sealed') && !$att->get('ima_is_sealed') && strpos($stored, $att_plain) === false,
			'an attachment opened, ' . $what . ': stored again, sealed');
		check(!(new MultiFile(array('fil_file_id' => $old_file)))->count(), 'and the opened file is gone');
	}
	$untouched_att = new InboundMessageAttachment(intval($untouched_att->key), TRUE);
	check($untouched_att->get('ima_is_sealed') && (new File(intval($untouched_att->get('ima_fil_file_id')), TRUE))->read_bytes('original') === $sealed_still,
		'one the lowering had not reached stays as it was');
	check(!array_filter($half, function ($id) { return (string)lu_row($id)['iem_unseal_attempt_time'] !== ''; }), 'and no row is in doubt any more');

	vault_fixture_open_window($owner_id, $owner_kp['secret']);
	foreach (array('the row', 'the file store') as $where) {
		check($reads($half[$where]) === $original, 'the raw copy in ' . $where . ' opens in its owner\'s window', $reads($half[$where]));
	}
	$files = new MailboxService(MailboxViewer::forUser($owner_id, 0));
	foreach ($half_atts as $what => $att) {
		$att = new InboundMessageAttachment(intval($att->key), TRUE);
		$f = new File(intval($att->get('ima_fil_file_id')), TRUE);
		check(SealedFileContainer::openBytes((string)$f->read_bytes('original'), $crypto->openItemDek((string)$f->get('fil_sealed_key'), vault_fixture_key($owner_kp['secret']))) === $att_plain,
			'so does the attachment, ' . $what);
	}

	// Sealed by an earlier pass that kept a copy it might not use up (B499): the
	// window is open now, so its key seals it.
	$short = $sealed_message();
	$keep_raw($short, 'a file', substr($original, 0, -20), false);
	$res = mailbox_protection_seal_batch($dom5, 200);
	$r = lu_row($short);
	check($res['remaining'] === 0 && !empty($r['iem_raw_sealed']) && strpos((string)file_get_contents($path_of($short)), 'v1.aead.') === 0 && $reads($short) === substr($original, 0, -20),
		'a raw copy that may be cut short is sealed as it is, and opens (B545)', json_encode($res) . $reads($short));

	// -----------------------------------------------------------------------
	section('an opened attachment is known for one, whatever its row and bytes look like (B568, B574)');

	$odd = array(
		'its recorded length the encoded one' => array($att_plain, array('ima_encoding' => 'base64', 'ima_size_bytes' => strlen(chunk_split(base64_encode($att_plain), 76, "\r\n")))),
		'text that begins as sealed bytes do' => array("v1.aead. is how a sealed value begins.\n", array()),
		'bytes that look sealed throughout' => array('v1.aead.' . base64_encode('someone else sealed this'), array()),
	);
	$odd_atts = array();
	foreach ($odd as $what => $made) { $odd_atts[$what] = $attach($sealed_message(), $made[0], $made[1]); }
	$level5(InboundEmailDomain::LEVEL_STANDARD);
	$res = mailbox_protection_unseal_batch($dom5, $owner_id, 50);
	check($res['own_remaining'] === 0, 'a lowering finishes every message', json_encode($res));
	foreach ($odd_atts as $what => $att) {
		$att = new InboundMessageAttachment(intval($att->key), TRUE);
		check(!$att->get('ima_is_sealed') && (new File(intval($att->get('ima_fil_file_id')), TRUE))->read_bytes('original') === $odd[$what][0]
			&& intval($att->get('ima_size_bytes')) === strlen($odd[$what][0]), $what . ': the file is as it was, its length its own', json_encode($att->get('ima_size_bytes')));
	}

	// -----------------------------------------------------------------------
	section('rows from before a lowering said so are put right without a read (B551)');

	$level5(InboundEmailDomain::LEVEL_PRIVATE);
	$old = array();
	foreach (array('raw' => true, 'attachment' => false) as $what => $is_raw) {
		$old[$what] = $sealed_message();
		if ($is_raw) {
			$keep_raw($old[$what], 'the file store', $crypto->sealField($original, $dek_of($old[$what]), InboundEmailMessage::rawAd($old[$what])), true);
			RawMessageStore::write($old[$what], $original);
		} else {
			$attach($old[$what], $att_plain, array());
		}
	}
	$old['nothing wrong'] = $sealed_message();
	check(mailbox_protection_backlog_count(intval($dom5->key)) === 0, 'raised again, neither is counted (precondition)');
	$seen = $sealed_message();
	$seen_att = $attach($seen, $att_plain, array());
	check(harness_page_view(function () use ($seen, $seen_att, $att_plain) {
			return InboundEmailMessage::openSealedAttachment(new InboundEmailMessage($seen, TRUE), $seen_att, $att_plain);
		}) === $att_plain
		&& (string)lu_row($seen)['iem_unseal_attempt_time'] !== '', 'an opened attachment that somebody reads opens, and its message says so from then on',
		json_encode(lu_row($seen)['iem_unseal_attempt_time']));
	$level5(InboundEmailDomain::LEVEL_STANDARD);
	$opened_only = array();
	foreach (array('the row', 'the file store') as $where) {
		$opened_only[$where] = $id = lu_message(intval($dom5->key), intval($box5->key), 'inbound', 'with a list', 'the words', $mine5);
		$keep_raw($id, $where, $ciphers[$where], false);
		RawMessageStore::write($id, $original);
		InboundEmailMessage::updateColumns($id, array('iem_size_bytes' => strlen($original), 'iem_raw_sync_last_attempt' => gmdate('Y-m-d H:i:s', time() - 3600)));
	}
	$waits = lu_message(intval($dom5->key), intval($box5->key), 'inbound', 'with a list', 'the words', $mine5);
	$keep_raw($waits, 'the file store', $original, false);
	RawMessageStore::write($waits, $original);
	touch($path_of($waits), time() - 7200);
	InboundEmailMessage::updateColumns($waits, array('iem_size_bytes' => strlen($original), 'iem_raw_sync_last_attempt' => gmdate('Y-m-d H:i:s', time() - 3600)));
	$ids = array_merge(array_values($old), array_values($opened_only), array($waits));
	$righted = InboundEmailMessage::rightStoppedLowerings($ids);
	check($righted === 4, 'four of the six are put right', (string)$righted);
	foreach ($opened_only as $where => $id) {
		check($names_file($id) && file_get_contents($path_of($id)) === $original, 'opened, the row naming the sealed copy in ' . $where . ': it names the opened one, the only one there is');
	}
	check(lu_row($waits)['iem_raw_storage_driver'] === 'cloud' && isset($store->objects['lu/' . RawMessageStore::keyFor($waits)]),
		'a file that only waits for the backups is not taken for one');
	check(empty(lu_row($old['raw'])['iem_raw_sealed']) && (string)lu_row($old['attachment'])['iem_unseal_attempt_time'] !== ''
		&& !empty(lu_row($old['nothing wrong'])['iem_content_sealed']) && (string)lu_row($old['nothing wrong'])['iem_unseal_attempt_time'] === '',
		'a sealed message says what is in doubt, and one with nothing wrong says nothing');
	check(InboundEmailMessage::rightStoppedLowerings($ids) === 0, 'a second look finds nothing');
	$level5(InboundEmailDomain::LEVEL_PRIVATE);
	check(mailbox_protection_seal_batch($dom5, 200)['remaining'] === 0 && !is_file($path_of($old['raw'])) && !is_file($path_of($opened_only['the row'])),
		'and the raise takes them all');
	$level5(InboundEmailDomain::LEVEL_STANDARD);   // a protected mailbox would not let go of its owner

	// -----------------------------------------------------------------------
	section('lowering receipt render');

	$state = array('own_backlog' => 3, 'others_backlog' => 1, 'window_open' => true,
		'editor_url' => '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . $dom_id);
	$html = mailbox_lowering_receipt_render($dom, $state);
	check(strpos($html, 'This domain is now Standard') !== false, 'the title states the event');
	check(strpos($html, 'Unsealing earlier messages — 3 remaining') !== false, 'the unseal row is live');
	check(strpos($html, '1 message stay') !== false, 'other holders rows are named, info not error');
	check(strpos($html, 'ceremony_unseal_batch') !== false && strpos($html, '<noscript>') !== false,
		'the noscript batch form is present');
	check(strpos($html, 'd-none') !== false, 'the button hides while the loop will run');

	$state['window_open'] = false;
	$html = mailbox_lowering_receipt_render($dom, $state);
	check(strpos($html, 'Unlock your vault') !== false, 'a closed window renders the unlock hint');
	check(strpos($html, '<noscript>') === false, 'no batch form without an open window');
	check(strpos($html, 'd-none') === false, 'the button stays reachable in the locked state');

	$state = array('own_backlog' => 0, 'others_backlog' => 0, 'window_open' => true, 'editor_url' => '');
	$html = mailbox_lowering_receipt_render($dom, $state);
	check(strpos($html, 'All earlier messages are readable') !== false, 'the completed fact renders');
	check(strpos($html, 'Open mailbox') !== false && strpos($html, 'd-none') === false,
		'the completed card offers the mailbox');

	// -----------------------------------------------------------------------
	section('mailbox/unseal_batch action refusals');

	$descriptor = unseal_batch_logic_descriptor();
	check(!empty($descriptor['requires_session'])
		&& !empty($descriptor['auth']['requires_browser_session']),
		'the action requires a browser session');

	// The CLI harness session has no signed-in user, so the gate refuses first.
	$res = unseal_batch_logic(array('domain_id' => $dom_id));
	check($res->error !== null, 'an anonymous session is refused');

} catch (Throwable $harness_e) {
	// Names the throw and where it happened, which beats the fatal-handler
	// detail the crash net has to fall back on.
	check(false, 'the suite ran to completion without throwing',
		get_class($harness_e) . ': ' . $harness_e->getMessage()
		. ' @ ' . $harness_e->getFile() . ':' . $harness_e->getLine());
}

// Outside the try, and NEVER in a finally: harness_finish() exit()s, so calling
// it while an exception is unwinding swallows the throw and reports PASS on
// however many checks completed. Fixture teardown runs from here and from the
// crash net, so nothing leaks on either path.
// tests/estate/harness_contract_test.php enforces this shape estate-wide.
harness_finish();
?>
