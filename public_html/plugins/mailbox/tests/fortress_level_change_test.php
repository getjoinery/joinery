<?php
/** @joinery-test
 * name: fortress_level_change
 * tier: test-db
 * env: dev-only
 * needs: []
 * timeout: 180
 */
/**
 * A mailbox's stored mail moving onto and off end-to-end
 * (specs/client_custody_mail.md § R8, WP5).
 *
 *  - Private → Fortress: the deferred raise moves a Private row (a shape (a)
 *    part and a shape (b) one) and a Standard row onto the mail key: fields in
 *    the browser's format, parts re-stored nameless under the message DEK,
 *    names in the sealed manifest, search text and snippet sealed, no raw, no
 *    plaintext of the message anywhere on the server;
 *  - Fortress → Private: the owner's browser walk (VaultCustodyChange, done
 *    here with the browser's crypto) moves each key to the server's; the
 *    rows read in the window, their parts download, the settle pass puts the
 *    names back;
 *  - Fortress → Standard: the unseal pass takes a lowered row to plaintext
 *    with its names;
 *  - the Private seal batch leaves Fortress mail to the raise;
 *  - a row that cannot move is stamped and passed by, and a row sealed to
 *    another owner's key is not the raise's to take (B24);
 *  - a lowered row whose key a rotation re-sealed still settles (B22), and
 *    no Fortress-only column outlives the lowering (B25);
 *  - a raise lets go of nothing it could not read: a raw copy or a file that
 *    is out of reach keeps its message where it is, one that is certainly gone
 *    does not; and a raw copy that will not be deleted keeps its message in
 *    the backlog, still named, until a later pass removes it (B432, B433). The
 *    same for an attachment kept in a source mailbox that does not answer
 *    (B485), and for a raw copy that may be cut short (B499).
 *
 *  - a message that cannot move is listed for its owner, who may keep it as it is: the move is then
 *    finished without it, until the domain leaves Fortress.
 *
 * Run: php tests/run.php test-db --filter=fortress_level_change
 *
 * @version 1.11 - the Setup tab's checks look up no real DNS
 * @version 1.10 - a message that cannot move, kept as it is by its owner
 * @version 1.9 - B560: what the Setup tab says of a copy that would not go; B573: a raise after a stopped lowering
 * @version 1.8 - B519: what the Setup tab says of messages that could not move
 * @version 1.7 - B499: raw copies that may be cut short
 * @version 1.6 - B485: attachments kept in a source mailbox
 * @version 1.5 - B432, B433: copies out of reach, gone, and refusing to go
 * @version 1.4 - loweringChanges() names what was lowered and to what
 * @version 1.3 - window store is RamStore: no APCu probe, a CLI process holds windows as the web does
 * @version 1.2 - post-quantum sealing: keys from generateKeypair() (X-Wing), v2 seal prefixes
 * @version 1.1 - B22, B24, B25 (review 2026-09-28)
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(__DIR__ . '/lib/fortress_fixture.php');
require_once(__DIR__ . '/../../../tests/lib/cloud_fixtures.php'); // InMemoryBlobDriver
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/attachment_retrieval.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));

if (!extension_loaded('sodium')) {
	harness_skip('sodium extension unavailable');
	harness_finish();
}
if (!vault_ensure_session()) {
	harness_skip('no session, so no unlock window can open');
	harness_finish();
}

/** The message's attachment rows, keyed by MIME part. */
function flc_parts(int $mid): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT * FROM ima_inbound_message_attachments
		WHERE ima_iem_inbound_email_message_id = ? ORDER BY ima_mime_part');
	$q->execute(array($mid));
	$out = array();
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[$r['ima_mime_part']] = $r; }
	return $out;
}

/** Set the domain's level through the one writer, and forget the per-request scope memo. */
function flc_level(InboundEmailDomain $domain, string $level): InboundEmailDomain {
	$d = new InboundEmailDomain(intval($domain->key), TRUE);
	$d->set_security_level($level);
	$d->save();
	InboundEmailMessage::forgetSealScopes();
	return new InboundEmailDomain(intval($domain->key), TRUE);
}

try {
	$db = DbConnector::get_instance()->get_db_link();
	$fx = fortress_fixture('Level');
	$owner_id = $fx['owner_id'];
	$domain = $fx['domain'];

	// The owner's server vault, from a keypair the test holds, and its window.
	$kp = (new SealedBox())->generateKeypair();
	$server_secret = $kp['secret'];
	$sv = new UserEncryptionVault(NULL);
	$sv->set('uev_usr_user_id', $owner_id);
	$sv->set('uev_public_key', $kp['public']);
	$sv->set('uev_salt', SealedBox::b64url(random_bytes(16)));
	$sv->save();
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', (int)$sv->key);
	$key = vault_fixture_open_window($owner_id, $server_secret);
	$mail_vault = InboundEmailMessage::loadSealVault($owner_id, InboundEmailMessage::SEAL_SCOPE_FORTRESS);

	$needles = array('Standard lemonade', 'Private quarterly', 'zebracorn', 'quokkafig', 'Secret Sender', 'quarterly-report.pdf', 'figures.csv', 'logo.png', 'fortress report');
	$leaks = function (array $ids) use ($db, $needles): array {
		$in = implode(',', array_map('intval', $ids));
		$dump = json_encode($db->query("SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC))
			. json_encode($db->query("SELECT a.*, f.fil_name, f.fil_title, f.fil_type FROM ima_inbound_message_attachments a
				LEFT JOIN fil_files f ON f.fil_file_id = a.ima_fil_file_id WHERE a.ima_iem_inbound_email_message_id IN ($in)")->fetchAll(PDO::FETCH_ASSOC));
		return array_values(array_filter($needles, function ($n) use ($dump) { return stripos($dump, $n) !== false; }));
	};

	// ------------------------------------------------------------ the rows
	section('A Standard row and a Private row with a shape (b) part');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_STANDARD);
	$std = fortress_ingest($fx, 'Standard lemonade', 'quokkafig');
	check($std > 0 && fortress_row($std)['iem_content_sealed'] === false, 'the Standard message is stored in the clear');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_PRIVATE);
	$priv = fortress_ingest($fx, 'Private quarterly numbers', 'zebracorn');
	$prow = fortress_row($priv);
	check($priv > 0 && strpos((string)$prow['iem_sealed_key'], 'v2.seal.') === 0 && strpos((string)$prow['iem_subject'], 'v1.aead.') === 0,
		'the Private message is sealed to the server key');
	$pparts = flc_parts($priv);
	check(count($pparts) === 3, 'with three parts');

	// The PDF becomes shape (b): a File sealed under its own key.
	$pdf = null;
	foreach ($pparts as $r) { if ($r['ima_filename'] === 'quarterly-report.pdf') { $pdf = $r; } }
	$pdf_att = new InboundMessageAttachment(intval($pdf['ima_inbound_message_attachment_id']), TRUE);
	$got = mailbox_retrieve_attachment_bytes($pdf_att, new InboundEmailMessage($priv, TRUE));
	$pdf_file = new File(intval($pdf['ima_fil_file_id']), TRUE);
	$pdf_file->replace_bytes((string)$got['content']);
	$db->prepare('UPDATE ima_inbound_message_attachments SET ima_is_sealed = false WHERE ima_inbound_message_attachment_id = ?')
		->execute(array(intval($pdf['ima_inbound_message_attachment_id'])));
	DriveSealed::sealExistingFile(new File(intval($pdf['ima_fil_file_id']), TRUE));
	check((bool)(new File(intval($pdf['ima_fil_file_id']), TRUE))->get('fil_content_sealed'), 'the PDF is now a self-sealed File (shape (b))');
	$old_file_ids = array_map(function ($r) { return intval($r['ima_fil_file_id']); }, array_values($pparts));

	// ------------------------------------------------------------ the raise
	section('Private → Fortress: the deferred raise');

	check(mailbox_protection_backlog_count(intval($domain->key)) === 1, 'at Private the Standard row is the seal backlog');
	mailbox_protection_seal_batch($domain);
	$std_private = fortress_row($std);
	check($std_private['iem_content_sealed'] === true, 'the Private seal batch sealed the Standard row to the server key');
	// Put it back to Standard content so the raise meets a Standard row too.
	InboundEmailMessage::unsealAndPersistContent(new InboundEmailMessage($std, TRUE));
	check(fortress_row($std)['iem_content_sealed'] === false, 'and unsealing it again gives a Standard row for the raise');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	check(MailboxFortressLevel::backlogCount($owner_id) === 2 && MailboxFortressLevel::hasRaiseWork($owner_id),
		'at Fortress both messages wait to move', (string)MailboxFortressLevel::backlogCount($owner_id));
	check(mailbox_protection_backlog_count(intval($domain->key)) === 0, 'and the Private seal batch does not count the Standard one');
	$sealed_before = mailbox_protection_seal_batch($domain);
	check($sealed_before['sealed'] === 0 && fortress_row($std)['iem_content_sealed'] === false, 'nor seal it to the server key');

	// B24: a row that cannot move is stamped and passed by; a row sealed to
	// someone else's key is not this owner's to move at all.
	$bad = fortress_ingest($fx, 'Unmovable', 'wombatine');
	$db->prepare("UPDATE iem_inbound_email_messages SET iem_sealed_key = 'v2.seal.not-a-key', iem_content_sealed = true,
		iem_sealed_owner_user_id = ? WHERE iem_inbound_email_message_id = ?")->execute(array($owner_id, $bad));
	check(MailboxFortressLevel::backlogCount($owner_id) === 3 && MailboxFortressLevel::backlogCount($owner_id, 0, true) === 3,
		'three wait, all ready');
	$db->prepare('UPDATE iem_inbound_email_messages SET iem_sealed_owner_user_id = ? WHERE iem_inbound_email_message_id = ?')
		->execute(array($owner_id + 1000000, $priv));
	check(MailboxFortressLevel::backlogCount($owner_id, 0, true) === 2, 'a row on another owner\'s key is not ready');
	$db->prepare('UPDATE iem_inbound_email_messages SET iem_sealed_owner_user_id = ? WHERE iem_inbound_email_message_id = ?')
		->execute(array($owner_id, $priv));

	// An IMAP source gives an attachment's length as it was sent, in base64.
	foreach (flc_parts($std) as $r) {
		if ($r['ima_filename'] === 'figures.csv') {
			$db->prepare("UPDATE ima_inbound_message_attachments SET ima_size_bytes = 4 * ((ima_size_bytes + 2) / 3), ima_encoding = 'base64'
				WHERE ima_inbound_message_attachment_id = ?")->execute(array(intval($r['ima_inbound_message_attachment_id'])));
		}
	}

	$moved = MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($moved === 2 && MailboxFortressLevel::backlogCount($owner_id) === 1, 'the raise moves both good rows past the bad one', (string)$moved);
	check((string)fortress_row($bad)['iem_fortress_move_attempt_time'] !== '' && !MailboxFortressLevel::hasRaiseWork($owner_id)
		&& MailboxFortressLevel::backlogCount($owner_id, 0, true) === 0,
		'the bad row is stamped, and no pass takes it again for a while');
	$bad_files = array_filter(array_map(function ($r) { return intval($r['ima_fil_file_id']); }, flc_parts($bad)));
	foreach (array('DELETE FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?',
			'DELETE FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?') as $sql) {
		$db->prepare($sql)->execute(array($bad));
	}
	foreach ($bad_files as $fid) { (new File($fid, TRUE))->permanent_delete(); }
	check(MailboxFortressLevel::backlogCount($owner_id) === 0, 'with it gone, nothing waits');

	foreach (array('Private' => array($priv, 'Private quarterly numbers', 'zebracorn'), 'Standard' => array($std, 'Standard lemonade', 'quokkafig')) as $label => $want) {
		list($mid, $subject, $word) = $want;
		$row = fortress_row($mid);
		check(strpos((string)$row['iem_sealed_key'], 'v2.edgeseal.mail.') === 0 && InboundEmailMessage::isBrowserSealed($row),
			$label . ': the key is sealed to the mail vault');
		$dek = fortress_open_dek($fx, (string)$row['iem_sealed_key']);
		check(fortress_open_field($fx, (string)$row['iem_subject'], $dek, 'mail:' . $mid . ':iem_subject') === $subject,
			$label . ': the owner\'s device opens the subject');
		$search = fortress_open_field($fx, (string)$row['iem_search_text'], $dek, 'mail:' . $mid . ':iem_search_text');
		if (strncmp($search, 'gz:', 3) === 0) { $search = (string)gzdecode(base64_decode(substr($search, 3))); }
		check(strpos($search, $word) !== false && strpos($search, 'figures.csv') !== false, $label . ': search text sealed beside it, names included');
		check(strpos(fortress_open_field($fx, (string)$row['iem_snippet'], $dek, 'mail:' . $mid . ':iem_snippet'), $word) !== false,
			$label . ': and the snippet');
		check((string)$row['iem_search_written_time'] !== '', $label . ': the search catch-up time is stamped');
		check((string)$row['iem_raw_message'] === '' && (string)$row['iem_raw_storage_key'] === '', $label . ': no raw kept');
		$manifest = json_decode(fortress_open_field($fx, (string)$row['iem_attachment_manifest'], $dek, 'mail:' . $mid . ':iem_attachment_manifest'), true);
		$names = array_column(is_array($manifest) ? $manifest : array(), 'filename');
		sort($names);
		check($names === array('figures.csv', 'logo.png', 'quarterly-report.pdf'), $label . ': the manifest names the three parts', json_encode($names));
		$ok = true;
		foreach (flc_parts($mid) as $part => $r) {
			$file = new File(intval($r['ima_fil_file_id']), TRUE);
			if ($r['ima_filename'] !== '' || $r['ima_content_type'] !== '' || (string)$r['ima_content_id'] !== ''
					|| !$file->key || $file->get('fil_type') !== 'application/octet-stream' || $file->get('fil_content_sealed')) {
				$ok = false;
				continue;
			}
			$plain = fortress_open_field($fx, (string)$file->read_bytes('original'), $dek, 'mail:' . $mid . ':att:' . $part);
			if (intval($r['ima_size_bytes']) !== strlen($plain)) { $ok = false; }
		}
		check($ok, $label . ': every part is re-stored nameless and opens under the message DEK, its length its own');
	}
	$pdf_new = null;
	foreach (flc_parts($priv) as $part => $r) { if (intval($r['ima_inbound_message_attachment_id']) === intval($pdf['ima_inbound_message_attachment_id'])) { $pdf_new = $r; } }
	$dek = fortress_open_dek($fx, (string)fortress_row($priv)['iem_sealed_key']);
	check(fortress_open_field($fx, (string)(new File(intval($pdf_new['ima_fil_file_id']), TRUE))->read_bytes('original'), $dek,
		'mail:' . $priv . ':att:' . $pdf_new['ima_mime_part']) === '%PDF-1.4 fortress report', 'the shape (b) PDF became shape (a) with its bytes');
	$gone = 0;
	foreach ($old_file_ids as $fid) { if (!(new File($fid, TRUE))->key) { $gone++; } }
	check($gone === count($old_file_ids), 'the old Files are gone');
	$found = $leaks(array($priv, $std));
	check(empty($found), 'no plaintext of either message on the server', implode(', ', $found));

	// ------------------------------------------------------------ the lowering
	section('Fortress → Private: the browser moves the keys back');

	$still = VaultCustodyChange::page($owner_id, 'mail', '', 0, 100);
	check(!array_intersect(array_column($still['rows'], 'id'), array($priv, $std)) && $still['remaining'] === 0,
		'while the domain is Fortress the walk lists none of its messages');
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_PRIVATE);
	check(MailboxFortressLevel::loweringBacklogCount($owner_id, intval($domain->key)) === 2, 'two messages wait for the browser');
	$changes = MailboxFortressLevel::loweringChanges($owner_id, intval($domain->key));
	check(array_sum(array_column($changes, 'count')) === 2 && $changes && !array_diff(array_column($changes, 'level'), array('Private'))
		&& strpos((string)$changes[0]['what'], (string)$domain->get('ied_domain')) !== false,
		'the question can name what was lowered, and to what', json_encode($changes));
	$page = VaultCustodyChange::page($owner_id, 'mail', '', 0, 100);
	$rows = array();
	while (true) {
		foreach ($page['rows'] as $r) { if (in_array($r['id'], array($priv, $std), true)) { $rows[] = $r; } }
		if (!$page['next']) { break; }
		$page = VaultCustodyChange::page($owner_id, 'mail', $page['next']['model'], $page['next']['after_id'], 100);
	}
	check(count($rows) === 2 && $rows[0]['target_scope'] === 'user', 'the walk lists both, bound for the user vault');
	$crypto = new VaultCrypto();
	$out = array();
	foreach ($rows as $r) {
		$out[] = array('model' => $r['model'], 'id' => $r['id'],
			'sealed_dek' => $crypto->sealItemDekToBrowserKey(fortress_open_dek($fx, $r['sealed_dek']), $r['target_public_key'], 'user'));
	}
	check(VaultCustodyChange::accept($owner_id, 'mail', $out) === 2, 'and stores both keys');
	check(MailboxFortressLevel::loweringBacklogCount($owner_id, intval($domain->key)) === 0, 'nothing left to move');

	$lowered = new InboundEmailMessage($priv, TRUE);
	check(!InboundEmailMessage::isBrowserSealed($lowered) && $lowered->get('iem_subject') === 'Private quarterly numbers',
		'in the window the server reads the lowered message');
	check(MailboxFortressLevel::hasSettleWork($owner_id), 'its attachment names wait for the settle pass');
	// B22: a server rotation before the settle re-seals the key into the
	// server's own format; the row must still settle.
	$std_dek = $crypto->openItemDek((string)fortress_row($std)['iem_sealed_key'], $key);
	$db->prepare('UPDATE iem_inbound_email_messages SET iem_sealed_key = ? WHERE iem_inbound_email_message_id = ?')
		->execute(array($crypto->sealItemDek($std_dek, (string)$sv->get('uev_public_key')), $std));
	check(strpos((string)fortress_row($std)['iem_sealed_key'], 'v2.seal.') === 0, 'a rotation re-sealed one lowered key into v2.seal.');
	check(MailboxFortressLevel::drainSettle($owner_id, $key, microtime(true) + 30) === 2, 'which settles both, the rotated one too');
	$settled = fortress_row($std);
	check($settled['iem_attachment_manifest'] === null && $settled['iem_search_text'] === null && $settled['iem_snippet'] === null,
		'settled, the row keeps no Fortress-only column');
	$names = array();
	foreach (flc_parts($std) as $r) { $names[] = $r['ima_filename']; }
	sort($names);
	check($names === array('figures.csv', 'logo.png', 'quarterly-report.pdf'), 'the rotated row\'s names are back too', json_encode($names));
	$names = array();
	foreach (flc_parts($priv) as $r) { $names[] = $r['ima_filename']; }
	sort($names);
	check($names === array('figures.csv', 'logo.png', 'quarterly-report.pdf'), 'the names are back on the parts', json_encode($names));
	$csv = null;
	foreach (flc_parts($priv) as $r) { if ($r['ima_filename'] === 'figures.csv') { $csv = $r; } }
	$got = mailbox_retrieve_attachment_bytes(new InboundMessageAttachment(intval($csv['ima_inbound_message_attachment_id']), TRUE),
		new InboundEmailMessage($priv, TRUE));
	check($got['ok'] && empty($got['browser_sealed']) && $got['content'] === "quarter,revenue\nq3,1200\n",
		'and a part downloads through the server', (string)($got['error'] ?? ''));
	check(!MailboxFortressLevel::hasSettleWork($owner_id), 'nothing left to settle');

	// ------------------------------------------------------------ to Standard
	section('Private → Standard: a lowered row unseals');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_STANDARD);
	$res = mailbox_protection_unseal_batch($domain, $owner_id);
	$srow = fortress_row($priv);
	check($res['unsealed'] >= 1 && $srow['iem_content_sealed'] === false && $srow['iem_subject'] === 'Private quarterly numbers',
		'the unseal pass takes it to plaintext', json_encode($res));
	$csv_file = new File(intval($csv['ima_fil_file_id']), TRUE);
	check($csv_file->read_bytes('original') === "quarter,revenue\nq3,1200\n", 'its parts too');
	check($srow['iem_search_text'] === null && $srow['iem_snippet'] === null && $srow['iem_attachment_manifest'] === null
		&& $srow['iem_search_written_time'] === null, 'and it keeps no Fortress-only column');

	// -------------------------------------------------- what a raise lets go of
	section('Standard → Fortress when a copy cannot be read, or will not go (B432, B433)');

	$store = new InMemoryBlobDriver();
	$store_id = 990433001;
	CloudStorageDriverFactory::$test_drivers[$store_id] = $store;
	harness_defer(function () use ($store_id) { unset(CloudStorageDriverFactory::$test_drivers[$store_id]); });

	/** A Standard message kept as its raw copy in the file store, its attachments only in that copy. */
	$in_raw = function (string $subject) use ($fx, $db, $store, $store_id): int {
		$id = fortress_ingest($fx, $subject, 'quokkafig');
		foreach (new MultiInboundMessageAttachment(array('message_id' => $id)) as $att) {
			$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
			$att->permanent_delete();
			$file->permanent_delete();
		}
		$raw = fortress_raw($fx, (string)fortress_row($id)['iem_message_id_header'], $subject, 'quokkafig');
		$key = RawMessageStore::keyFor($id);
		$store->objects['flc/' . $key] = $raw;
		InboundEmailMessage::updateColumns($id, array('iem_raw_storage_driver' => 'cloud', 'iem_raw_storage_key' => $key,
			'iem_raw_bkt_backup_target_id' => $store_id, 'iem_raw_remote_key' => 'flc/' . $key));
		(new ReflectionMethod('InboundEmailRouter', 'writeManifestFromRaw'))->invoke(new InboundEmailRouter(), $id, $raw, '');
		return $id;
	};
	/** A Standard message whose CSV file is in the file store. Returns [message id, file id, object key]. */
	$in_file = function (string $subject) use ($fx, $store, $store_id): array {
		$id = fortress_ingest($fx, $subject, 'quokkafig');
		foreach (flc_parts($id) as $r) { if ($r['ima_filename'] === 'figures.csv') { $fid = intval($r['ima_fil_file_id']); } }
		$file = new File($fid, TRUE);
		$file->replace_bytes('own bytes of ' . $subject);
		$blob = new FileBlob(intval((new File($fid, TRUE))->get('fil_fbb_file_blob_id')), TRUE);
		$key = 'flc/' . $blob->get('fbb_stored_name');
		$store->objects[$key] = 'own bytes of ' . $subject;
		unlink($blob->filesystem_path('original'));
		$blob->set('fbb_storage_driver', 'cloud');
		$blob->set('fbb_bkt_backup_target_id', $store_id);
		$blob->set('fbb_remote_key', $key);
		$blob->save();
		return array($id, $fid, $key);
	};
	// Each arrives in a request of its own, which has opened nothing sealed.
	$arrives = function (callable $make, string $subject) {
		return SealedEgressGuard::isolate(function () use ($make, $subject) { return $make($subject); });
	};
	$raw_away = $arrives($in_raw, 'Raw away');
	$raw_gone = $arrives($in_raw, 'Raw gone');
	$raw_stays = $arrives($in_raw, 'Raw stays');
	list($file_away, $file_away_id, $file_away_key) = $arrives($in_file, 'File away');
	list($file_gone, $file_gone_id, $file_gone_key) = $arrives($in_file, 'File gone');
	// And one of its others is in the trash, since three days ago.
	$binned_att = 0;
	foreach (flc_parts($file_gone) as $r) {
		if ($r['ima_filename'] === 'quarterly-report.pdf') {
			$binned_att = intval($r['ima_inbound_message_attachment_id']);
			File::updateColumns(intval($r['ima_fil_file_id']), array('fil_delete_time' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)));
		}
	}
	// A plain file something else will not let go of: an event session lists it.
	$file_kept = $arrives(function (string $subject) use ($fx) { return fortress_ingest($fx, $subject, 'quokkafig'); }, 'File kept');
	$file_kept_id = 0;
	foreach (flc_parts($file_kept) as $r) { if ($r['ima_filename'] === 'figures.csv') { $file_kept_id = intval($r['ima_fil_file_id']); } }
	$db->prepare('INSERT INTO esf_event_session_files (esf_evs_event_session_id, esf_fil_file_id) VALUES (0, ?)')->execute(array($file_kept_id));
	harness_defer(function () use ($db, $file_kept_id) {
		$db->prepare('DELETE FROM esf_event_session_files WHERE esf_fil_file_id = ?')->execute(array($file_kept_id));
	});
	list($bin_away, $bin_away_id, $bin_away_key) = $arrives($in_file, 'Binned away');
	File::updateColumns($bin_away_id, array('fil_delete_time' => gmdate('Y-m-d H:i:s')));
	$key_of = function (int $id) { return (string)fortress_row($id)['iem_raw_remote_key']; };
	$raw_away_key = $key_of($raw_away);
	$raw_stays_key = $key_of($raw_stays);
	unset($store->objects[$key_of($raw_gone)], $store->objects[$file_gone_key]);
	$store->refuse_keys = array($raw_away_key, $file_away_key, $bin_away_key);
	$store->refuse_delete_keys = array($raw_stays_key);

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	$on_mail_key = function (int $id) { return InboundEmailMessage::isBrowserSealed(fortress_row($id)); };
	$with_files = function (int $id) { return count(array_filter(flc_parts($id), function ($r) { return intval($r['ima_fil_file_id']) > 0; })); };

	$row = fortress_row($raw_away);
	check(!$on_mail_key($raw_away) && $row['iem_subject'] === 'Raw away' && $row['iem_raw_remote_key'] === $raw_away_key
		&& isset($store->objects[$raw_away_key]) && count(flc_parts($raw_away)) === 3,
		'a raw copy out of reach: the message stays as it was, and the copy with it');
	check(!$on_mail_key($file_away) && (new File($file_away_id, TRUE))->key && isset($store->objects[$file_away_key]) && $with_files($file_away) === 3,
		'a file out of reach: the message stays as it was, and the file with it');
	check(!$on_mail_key($bin_away) && (new File($bin_away_id, TRUE))->key && isset($store->objects[$bin_away_key]) && $with_files($bin_away) === 3,
		'so it does when that file is in the trash');
	check(!$on_mail_key($file_kept) && fortress_row($file_kept)['iem_subject'] === 'File kept' && $with_files($file_kept) === 3
		&& in_array($file_kept_id, array_map(function ($r) { return intval($r['ima_fil_file_id']); }, flc_parts($file_kept)), true),
		'a file that will not go: the message stays as it was, still naming it');
	check((string)$row['iem_fortress_move_attempt_time'] !== '' && (string)fortress_row($file_away)['iem_fortress_move_attempt_time'] !== ''
		&& (string)fortress_row($file_kept)['iem_fortress_move_attempt_time'] !== '', 'all are tried again later');
	check($on_mail_key($raw_gone) && $key_of($raw_gone) === '' && count(flc_parts($raw_gone)) === 3 && $with_files($raw_gone) === 0
		&& strpos((string)fortress_row($raw_gone)['iem_raw_sync_last_error'], 'raw copy missing') === 0,
		'a raw copy that is certainly gone: the message moves, its attachments listed without a file, and says so');
	check($on_mail_key($file_gone) && $with_files($file_gone) === 2 && !(new File($file_gone_id, TRUE))->key,
		'a file that is certainly gone: the message moves with the others');
	$in_trash = $elsewhere = 0;
	foreach (flc_parts($file_gone) as $part => $r) {
		$file = new File(intval($r['ima_fil_file_id']), TRUE);
		$binned_day = (string)$file->get('fil_delete_time');
		if (intval($r['ima_inbound_message_attachment_id']) !== $binned_att) {
			$elsewhere += $binned_day === '' ? 0 : 1;
		} elseif (strpos($binned_day, gmdate('Y-m-d', time() - 3 * 86400)) === 0) {
			$in_trash = fortress_open_field($fx, (string)$file->read_bytes('original'), fortress_open_dek($fx, (string)fortress_row($file_gone)['iem_sealed_key']),
				'mail:' . $file_gone . ':att:' . $part) === '%PDF-1.4 fortress report' ? 1 : 0;
		}
	}
	check($in_trash === 1 && $elsewhere === 0, 'one in the trash is there still, since the same day, under the message\'s key', $in_trash . ' ' . $elsewhere);
	$row = fortress_row($raw_stays);
	check($on_mail_key($raw_stays) && $with_files($raw_stays) === 3 && $row['iem_raw_remote_key'] === $raw_stays_key
		&& $row['iem_raw_storage_driver'] === 'cloud' && isset($store->objects[$raw_stays_key]),
		'a raw copy that will not be deleted: the message moves, and still names it');
	check(MailboxFortressLevel::backlogCount($owner_id) === 5 && MailboxFortressLevel::backlogCount($owner_id, 0, true) === 0
		&& (string)$row['iem_fortress_move_attempt_time'] !== '', 'all five are still counted, and left alone for a while',
		MailboxFortressLevel::backlogCount($owner_id) . ' waiting');
	/** The Setup tab's "Mail sealed at rest" row. */
	$setup_says = function () use (&$domain): array {
		foreach ((new InboundEmailSetupCheck())->runDomainChecks((string)$domain->get('ied_domain')) as $r) {
			if (($r['id'] ?? '') === 'domain.sealed_backlog') { return $r; }
		}
		return array('status' => '', 'summary' => '(no row)', 'detail' => '');
	};
	// The domain's DNS has nothing to say here, and need not be asked for it.
	DnsResolver::setBackend(new class { public function getRecords($name, $type) { return array(); } });
	harness_defer(function () { DnsResolver::clearBackend(); });
	$said = $setup_says();
	check($said['status'] === InboundEmailSetupCheck::WARN
		&& strpos($said['summary'], '4 messages are still stored unencrypted, because the move to Fortress did not work for them') !== false
		&& strpos($said['summary'], '1 message that moved to Fortress still has its original copy stored unencrypted, because it could not be deleted') !== false
		&& strpos($said['summary'] . $said['detail'], 'sealing pass') === false,
		'the Setup tab tells the two apart, and names no sealing pass, which takes neither (B560)', $said['status'] . ' — ' . $said['summary']);
	check(strpos($said['detail'], 'The message is number ' . $raw_stays . '.') !== false, 'and which one it is', $said['detail']);

	$store->refuse_keys = array();
	$store->refuse_delete_keys = array();
	$db->prepare('DELETE FROM esf_event_session_files WHERE esf_fil_file_id = ?')->execute(array($file_kept_id));
	$db->prepare('UPDATE iem_inbound_email_messages SET iem_fortress_move_attempt_time = NULL WHERE iem_ied_inbound_email_domain_id = ?')
		->execute(array(intval($domain->key)));
	check(MailboxFortressLevel::backlogCount($owner_id, 0, true) === 5
		&& array_slice(MailboxFortressLevel::raiseCandidates($owner_id, 10), 0, 3) == array($raw_away, $file_away, $file_kept),
		'when their turn comes, the messages to move are first');
	$moved = MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($moved === 5 && !(new File($file_kept_id, TRUE))->key && MailboxFortressLevel::backlogCount($owner_id) === 0 && !MailboxFortressLevel::hasRaiseWork($owner_id),
		'with the store answering, one pass finishes them', (string)$moved);
	check(!$store->objects && $key_of($raw_stays) === '' && $key_of($raw_away) === '' && fortress_row($raw_stays)['iem_raw_storage_driver'] === 'inline',
		'and no plain copy is left in the store', json_encode(array_keys($store->objects)));
	$opened = array();
	foreach (array($raw_away, $file_away, $raw_stays) as $mid) {
		$dek = fortress_open_dek($fx, (string)fortress_row($mid)['iem_sealed_key']);
		foreach (flc_parts($mid) as $part => $r) {
			$opened[] = fortress_open_field($fx, (string)(new File(intval($r['ima_fil_file_id']), TRUE))->read_bytes('original'), $dek, 'mail:' . $mid . ':att:' . $part);
		}
	}
	check(count($opened) === 9 && in_array('own bytes of File away', $opened, true)
		&& count(array_keys($opened, "quarter,revenue\nq3,1200\n", true)) === 2 && count(array_keys($opened, '%PDF-1.4 fortress report', true)) === 3,
		'every attachment opens under its message\'s key to what arrived');

	// ------------------------------------------- attachments at a source mailbox
	section('Standard → Fortress with attachments kept in a source mailbox (B485)');

	/** A feed of no mailbox any more. Its host is refused before any connection is made. */
	$feed = function (string $label): int {
		$account = new InboundImapAccount(NULL);
		$account->set('iia_label', 'harnesstest ' . $label);
		$account->set('iia_provider_key', 'imap_generic');
		$account->set('iia_imap_host', '127.0.0.1');
		$account->set('iia_username', 'harnesstest_flc@example.test');
		$account->set('iia_is_enabled', false);
		$account->save();
		harness_register_model('InboundImapAccount', intval($account->key));
		return intval($account->key);
	};
	/** A Standard message whose attachments are at the feed's source. */
	$at_source = function (string $subject, int $account_id) use ($fx): int {
		$id = fortress_ingest($fx, $subject, 'quokkafig');
		foreach (new MultiInboundMessageAttachment(array('message_id' => $id)) as $att) {
			$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
			$att->set('ima_fil_file_id', NULL);
			$att->save();
			$file->permanent_delete();
		}
		InboundEmailMessage::updateColumns($id, array('iem_raw_storage_driver' => 'remote', 'iem_imap_folder' => 'INBOX',
			'iem_imap_uid' => 7, 'iem_imap_uidvalidity' => 1, 'iem_iia_inbound_imap_account_id' => $account_id));
		return $id;
	};
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_STANDARD);
	$silent = $feed('silent');
	$removed = $feed('removed');
	$src_away = SealedEgressGuard::isolate(function () use ($at_source, $silent) { return $at_source('Source away', $silent); });
	$src_gone = SealedEgressGuard::isolate(function () use ($at_source, $removed) { return $at_source('Source gone', $removed); });
	(new InboundImapAccount($removed, TRUE))->soft_delete();
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	$row = fortress_row($src_away);
	check(!$on_mail_key($src_away) && $row['iem_subject'] === 'Source away' && $row['iem_raw_storage_driver'] === 'remote'
		&& intval($row['iem_iia_inbound_imap_account_id']) === $silent && (string)$row['iem_fortress_move_attempt_time'] !== '',
		'a source that does not answer: the message stays as it was, and is tried again later');
	check(MailboxFortressLevel::backlogCount($owner_id) === 1, 'and is still counted', MailboxFortressLevel::backlogCount($owner_id) . ' waiting');
	check($on_mail_key($src_gone) && count(flc_parts($src_gone)) === 3 && $with_files($src_gone) === 0,
		'a source that was removed: the message moves, its attachments listed without a file');
	(new InboundImapAccount($silent, TRUE))->soft_delete();
	InboundEmailMessage::updateColumns($src_away, array('iem_fortress_move_attempt_time' => null));
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($on_mail_key($src_away) && MailboxFortressLevel::backlogCount($owner_id) === 0, 'so does the other, once its source is removed too');

	// --------------------------------------------- a raw copy that may be cut short
	section('Standard → Fortress when a raw copy may be cut short (B499)');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_STANDARD);
	$cut_known = $arrives($in_raw, 'Cut, its length known');
	$cut_unlisted = $arrives($in_raw, 'Cut, and never listed');
	foreach (new MultiInboundMessageAttachment(array('message_id' => $cut_unlisted)) as $att) { $att->permanent_delete(); }
	InboundEmailMessage::updateColumns($cut_unlisted, array('iem_size_bytes' => null));
	$cut_keys = array($cut_known => $key_of($cut_known), $cut_unlisted => $key_of($cut_unlisted));
	$was = array();
	foreach ($cut_keys as $id => $object) {
		$was[$id] = $store->objects[$object];
		$store->objects[$object] = substr($was[$id], 0, strrpos($was[$id], "--OUT\r\n") + 40);
	}
	$cut_to = $store->objects;
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	foreach (array($cut_known => 3, $cut_unlisted => 0) as $id => $listed) {
		$row = fortress_row($id);
		check(!$on_mail_key($id) && strpos((string)$row['iem_subject'], 'Cut, ') === 0 && $row['iem_raw_remote_key'] === $cut_keys[$id]
			&& count(flc_parts($id)) === $listed && $with_files($id) === 0 && (string)$row['iem_fortress_move_attempt_time'] !== '',
			$row['iem_subject'] . ': the message and its list stay as they were');
	}
	check($store->objects === $cut_to, 'and both copies are kept');
	check(MailboxFortressLevel::backlogCount($owner_id) === 2 && MailboxFortressLevel::backlogCount($owner_id, 0, true) === 0,
		'both are counted as not moved, which the mailbox says', MailboxFortressLevel::backlogCount($owner_id) . ' waiting');
	$said = $setup_says();
	check($said['status'] === InboundEmailSetupCheck::WARN && strpos($said['summary'], '2 messages are still stored unencrypted, because the move to Fortress did not work for them') === 0
		&& strpos($said['summary'], 'waiting for the sealing pass') === false, 'and so does the Setup tab: not as mail that waits for a sealing pass (B519)', $said['status'] . ' — ' . $said['summary']);
	check(strpos($said['detail'], $cut_known . ', ' . $cut_unlisted) !== false && strpos($said['detail'], 'cut short') !== false, 'which ones, and why', $said['detail']);
	foreach ($cut_keys as $id => $object) {
		$store->objects[$object] = $was[$id];
		InboundEmailMessage::updateColumns($id, array('iem_fortress_move_attempt_time' => null));
	}
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($on_mail_key($cut_known) && $on_mail_key($cut_unlisted) && $with_files($cut_known) === 3 && $with_files($cut_unlisted) === 3 && !$store->objects,
		'whole again, both move with every attachment, and the copies go');

	// ------------------------------------------------- kept as it is
	section('A message that cannot move is kept as it is by its owner');

	require_once(PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_domains_logic.php'));
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_STANDARD);
	$cut = $arrives($in_raw, 'Cut <b>short</b>');
	$cut_key = $key_of($cut);
	$whole = $store->objects[$cut_key];
	$store->objects[$cut_key] = substr($whole, 0, strrpos($whole, "--OUT\r\n") + 40);
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_PRIVATE);
	$shut = $arrives(function (string $subject) use ($fx) { return fortress_ingest($fx, $subject, 'quokkafig'); }, 'Shut away');
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	InboundEmailMessage::updateColumns($shut, array('iem_fortress_move_attempt_time' => gmdate('Y-m-d H:i:s'))); // its move failed just now
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	$domain_id = intval($domain->key);
	$rows_were = array(fortress_row($cut), fortress_row($shut));

	$said = $setup_says();
	check($said['status'] === InboundEmailSetupCheck::WARN && strpos($said['summary'], '1 message is still stored unencrypted, because the move to Fortress did not work for it.') === 0
		&& strpos($said['summary'], '1 message is still sealed at Private, because the move to Fortress did not work for it.') !== false,
		'the Setup tab calls the Private one sealed, not unencrypted', $said['summary']);

	$list = function () use ($owner_id, $domain_id): array {
		return SealedEgressGuard::isolate(function () use ($owner_id, $domain_id) {
			return array_column(MailboxFortressLevel::notMoved($owner_id, $domain_id), null, 'id');
		});
	};
	$listed = $list();
	check(count($listed) === 2 && $listed[$cut]['subject'] === 'Cut <b>short</b>' && $listed[$cut]['sealed'] === false
		&& $listed[$shut]['subject'] === 'Shut away' && $listed[$shut]['sealed'] === true
		&& $listed[$shut]['sender'] !== '' && $listed[$shut]['received'] !== '', 'both are listed for the owner', json_encode($listed));
	VaultUnlock::lockAll($owner_id);
	$listed = $list();
	check($listed[$shut]['sender'] === null && $listed[$shut]['subject'] === null && $listed[$shut]['received'] !== ''
		&& $listed[$cut]['subject'] === 'Cut <b>short</b>', 'with the vault locked, the Private one shows its date only', json_encode($listed));
	$key = vault_fixture_open_window($owner_id, $server_secret);

	/** The receipt's button, pressed by $as: where it lands, or the refusal's class. */
	$keep = function (int $message_id, int $as) use ($domain_id): string {
		SessionControl::get_instance()->set_api_user($as);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		try {
			return (string)admin_mailbox_domains_logic(array('action' => 'fortress_keep_message',
				'ied_inbound_email_domain_id' => $domain_id, 'message_id' => $message_id))->redirect;
		} catch (\Throwable $e) {
			return get_class($e);
		} finally {
			unset($_SERVER['REQUEST_METHOD']);
			SessionControl::get_instance()->clear_api_user();
		}
	};
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/mailbox_reader_mount.php'));
	/** The mailbox page's banner, as the owner sees it. */
	$banner = function () use ($owner_id): string {
		SessionControl::get_instance()->set_api_user($owner_id);
		ob_start();
		mailbox_reader_emit_fortress_banner(function (string $f): string { return '/' . $f; }, true);
		SessionControl::get_instance()->clear_api_user();
		return (string)ob_get_clean();
	};
	$link = 'admin_mailbox_domains?ied_inbound_email_domain_id=' . $domain_id . '" data-fortress-not-moved hidden>';
	$plain_banner = $banner();
	$owner = new User($owner_id, TRUE);
	$no_admin = $keep($cut, $owner_id);
	check($no_admin === 'SystemAuthenticationError' && fortress_row($cut) == $rows_were[0], 'its owner, who may not change the domain, may not keep it', $no_admin);
	$owner->set('usr_permission', 10);
	SystemBase::rule_checked_write(function () use ($owner) { $owner->save(); });
	check(strpos($plain_banner, '2 messages still being moved') !== false && strpos($plain_banner, $link) === false && strpos($banner(), $link) !== false,
		'the mailbox page links to the list, for someone who may open that page', $plain_banner);
	$listed = $list();
	SessionControl::get_instance()->set_api_user($owner_id);
	$receipt = mailbox_fortress_receipt_render($domain, array('is_fortress' => true, 'raise_backlog' => 2, 'window_open' => true,
		'not_moved' => $listed, 'editor_url' => '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . $domain_id));
	SessionControl::get_instance()->clear_api_user();
	check(substr_count($receipt, 'value="fortress_keep_message"') === 2 && substr_count($receipt, '<form method="POST"') === 2
		&& strpos($receipt, 'Cut &lt;b&gt;short') !== false && strpos($receipt, 'Shut away') !== false,
		'the receipt gives each a button of its own', $receipt);
	$other = make_user('FortressLevelOther', 10);
	$keep($cut, intval($other->key));
	check(fortress_row($cut) == $rows_were[0], 'nor may an admin whose message it is not');

	$landed = $keep($cut, $owner_id);
	check(strpos($landed, 'ied_inbound_email_domain_id=' . $domain_id . '&fortress_now=1') !== false
		&& MailboxFortressLevel::backlogCount($owner_id) === 1 && MailboxFortressLevel::keptCount($owner_id, $domain_id) === 1,
		'the owner keeps the damaged one: one is left to move', $landed . ' ' . MailboxFortressLevel::backlogCount($owner_id));
	$keep($shut, $owner_id);
	check(MailboxFortressLevel::backlogCount($owner_id) === 0 && !MailboxFortressLevel::hasRaiseWork($owner_id) && !$list(),
		'and the other: the move is finished', (string)MailboxFortressLevel::backlogCount($owner_id));
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	$now = array(fortress_row($cut), fortress_row($shut));
	foreach (array(0, 1) as $i) { unset($now[$i]['iem_fortress_move_attempt_time'], $rows_were[$i]['iem_fortress_move_attempt_time']); }
	check($now == $rows_were && isset($store->objects[$cut_key]), 'nothing else about either message changed, and no pass takes them');
	$read = SealedEgressGuard::isolate(function () use ($shut) { return (string)(new InboundEmailMessage($shut, TRUE))->get('iem_subject'); });
	check($read === 'Shut away', 'the Private one reads in the window as before', $read);
	$said = $setup_says();
	check($said['status'] === InboundEmailSetupCheck::PASS && strpos($said['summary'],
		'2 messages are kept at an older level, as their owner chose: 1 stored unencrypted and 1 sealed at Private.') === 0,
		'the Setup tab passes, and says how many are kept at an older level', $said['status'] . ' — ' . $said['summary']);
	check($banner() === '', 'the mailbox page has nothing more to say');
	check(strpos(mailbox_fortress_receipt_render($domain, array('is_fortress' => true, 'raise_backlog' => 0, 'kept' => 2)),
		'Every earlier message is on your device key, except 2 kept as they were') !== false, 'and so does the receipt');

	// Off Fortress and back: every message is tried again.
	(new MailboxDomainLevel($domain, $owner_id))->flip(InboundEmailDomain::LEVEL_PRIVATE);
	InboundEmailMessage::forgetSealScopes();
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	check(MailboxFortressLevel::keptCount($owner_id, $domain_id) === 0 && MailboxFortressLevel::backlogCount($owner_id) === 2,
		'after the domain left Fortress, a new raise tries both again', (string)MailboxFortressLevel::backlogCount($owner_id));
	$store->objects[$cut_key] = $whole;
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($on_mail_key($cut) && $on_mail_key($shut) && MailboxFortressLevel::backlogCount($owner_id) === 0, 'and moves them, whole again');

	// ------------------------------------------------- after a stopped lowering
	section('Private → Fortress after a lowering that was stopped (B573)');

	$domain = flc_level($domain, InboundEmailDomain::LEVEL_PRIVATE);
	$stopped = $arrives(function (string $subject) use ($fx) { return fortress_ingest($fx, $subject, 'quokkafig'); }, 'Stopped');
	$raw = fortress_raw($fx, (string)fortress_row($stopped)['iem_message_id_header'], 'Stopped', 'quokkafig');
	$opened_path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($stopped));
	harness_defer(function () use ($opened_path) { if (is_file($opened_path)) { unlink($opened_path); } });
	SealedEgressGuard::isolate(function () use ($stopped, $owner_id, $raw) {
		$dek = InboundEmailMessage::unwrapDekInWindow($owner_id, (string)fortress_row($stopped)['iem_sealed_key']);
		InboundEmailMessage::updateColumns($stopped, array('iem_raw_sealed' => false,
			'iem_raw_message' => (new VaultCrypto())->sealField($raw, $dek, InboundEmailMessage::rawAd($stopped)),
			'iem_unseal_attempt_time' => gmdate('Y-m-d H:i:s', time() - 2 * MailboxUnsealConvergence::RETRY_SECONDS)));
	});
	RawMessageStore::write($stopped, $raw);
	$domain = flc_level($domain, InboundEmailDomain::LEVEL_FORTRESS);
	MailboxFortressLevel::drainRaise($owner_id, $key, microtime(true) + 60);
	check($on_mail_key($stopped) && !is_file($opened_path) && (string)fortress_row($stopped)['iem_raw_message'] === '' && $with_files($stopped) === 3,
		'the message moves, and the raw copy the lowering opened beside the sealed one goes');
	check($setup_says()['status'] === InboundEmailSetupCheck::PASS, 'so the Setup tab may say that every message is sealed', $setup_says()['summary']);

} catch (\Throwable $e) {
	check(false, 'EXCEPTION', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

VaultUnlock::lockAll($fx['owner_id'] ?? 0);
harness_finish();
