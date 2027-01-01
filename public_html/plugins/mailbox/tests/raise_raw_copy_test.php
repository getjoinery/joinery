<?php
/** @joinery-test
 * name: raise_raw_copy
 * tier: db
 * env: dev-only
 * needs: []
 * slow: true
 * covers: [public_html/plugins/mailbox/includes/RawMessageStore.php, public_html/plugins/mailbox/includes/InboundEmailRouter.php, public_html/plugins/mailbox/includes/protection_ceremony.php, public_html/plugins/mailbox/includes/MailboxProtectionLevel.php, public_html/plugins/mailbox/includes/attachment_retrieval.php, public_html/plugins/mailbox/data/inbound_email_messages_class.php]
 */
/**
 * Raising a mailbox to Private when its older mail still has a raw copy.
 *
 * Such a message keeps its attachments inside the raw copy, so sealing it means
 * sealing the text, taking the attachments out of the raw copy into sealed
 * files, and removing the raw copy. This pins:
 *
 *  - all three happen, the attachments are still listed, and each opens to the
 *    bytes that arrived, whether the raw copy is in the database or on disk;
 *  - when the attachments cannot be split, nothing changes: the message, its
 *    list and its raw copy are as they were, still counted, tried again later;
 *  - a message an earlier pass left sealed with its raw copy in the clear and
 *    its attachment list gone is counted as waiting, found by the same pass and
 *    finished, its list back;
 *  - a message sealed together with its raw copy is not taken for one;
 *  - a message in Trash is counted, sealed and rid of its raw copy like any
 *    other: it can be restored, and Trash may be kept for good;
 *  - a pass stopped just before it removed the raw copy is finished without a
 *    second set of files, and a raw copy that is out of reach for a while (its
 *    folder is not there, the file store refuses, or says no to every key)
 *    leaves the message sealed, its list in place, and counted until it can be read;
 *  - a raw copy that is certainly gone (its folder is there without it, the file
 *    store has no such object) is nothing left to protect: the message is
 *    finished, with a note of where the copy had been (B433);
 *  - a raw copy in the file store that will not be deleted keeps its message
 *    waiting, the row still naming it, and goes on a later pass (B432);
 *  - an empty attachment gets a file of its own, like any other (B445);
 *  - a listed attachment that its raw copy does not have: the message is
 *    finished without it, and says so, when the copy is certainly whole, and
 *    waits when it may be cut short (B486);
 *  - a raw copy that may be cut short is neither read for the attachments nor
 *    deleted: it is sealed whole, as it is, with the text, and the list stays as
 *    it was. Nothing is left unencrypted and nothing waits (B545). On a message
 *    sealed earlier that takes the owner's window; until then it is counted, and
 *    the Setup tab says which one it is and why. One that has all the message is
 *    known to have had is finished (B499), and what is known of its length does
 *    not hide a cut (B546);
 *  - an attachment that has a file of its own, as those of mail that came in at
 *    Standard do, is stored again sealed and the file in the clear is gone, on
 *    mail raised now and on mail that was sealed without it before (B585). One
 *    that cannot be read keeps neither the text nor the others in the clear, is
 *    counted, and is named on the Setup tab. An empty one is no exception, and one
 *    in the trash is sealed there and can still be taken out.
 *
 * Run: php tests/run.php db --only=raise_raw_copy
 *
 * @version 1.8 - a copy whose last attachment may be cut off; a list that counts a byte too many in each 8 KB
 * @version 1.7 - the pass runs as an admin of level 8, as the pages run it
 * @version 1.6 - copies that may be cut short are sealed whole
 * @version 1.5 - attachments that have files of their own
 * @version 1.4 - copies that may be cut short, on messages not sealed yet
 * @version 1.3 - listed attachments that are not in the copy
 * @version 1.2 - a message in Trash
 * @version 1.1 - copies in the file store, copies that are gone, copies that will not go, an empty attachment
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/lib/mailbox_test_fixture.php');
require_once(__DIR__ . '/../../../tests/lib/vault_fixtures.php');
require_once(__DIR__ . '/../../../tests/lib/cloud_fixtures.php'); // InMemoryBlobDriver
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));

if (!vault_ensure_session()) {
	harness_skip('could not start a CLI session');
	harness_finish();
}

/** The sealing pass as an admin's page runs it: signed in at the messages' write level, and not the holder. */
function rrc_pass(InboundEmailDomain $domain): array {
	static $staff = null;
	$session = SessionControl::get_instance();
	if ((int)$session->get_user_id()) {
		return mailbox_protection_seal_batch($domain, 200);
	}
	$staff = $staff ?? make_user('RrcStaff', 8);
	$session->set_api_user((int)$staff->key, null, 8);
	try { return mailbox_protection_seal_batch($domain, 200); }
	finally { $session->clear_api_user(); }
}

/** Splits the attachments, then fails, as a full disk would half way through. */
class RrcFailingRouter extends InboundEmailRouter {
	public function resealBackfillAttachments(int $message_id, string $raw_email, string $dek): ?string {
		parent::resealBackfillAttachments($message_id, $raw_email, $dek);
		throw new RuntimeException('harnesstest: the split failed');
	}
}

try {
	$db = DbConnector::get_instance()->get_db_link();
	$suffix = bin2hex(random_bytes(4));
	mailbox_purge_domains('rrc-test-%', 'rrc-%@example.test');
	// Torn down last to first: the domain goes before the member who holds its mailbox.
	$owner_id = mailbox_make_user('rrc-' . $suffix . '@example.test');
	harness_defer(function () use ($owner_id) { harness_delete_users('usr_user_id = ?', array($owner_id)); });
	harness_defer(function () { mailbox_purge_domains('rrc-test-%'); });

	$keys = (new SealedBox())->generateKeypair();
	$vault = new UserEncryptionVault(NULL);
	$vault->set('uev_usr_user_id', $owner_id);
	$vault->set('uev_public_key', $keys['public']);
	$vault->set('uev_salt', SealedBox::b64url(random_bytes(16)));
	$vault->save();
	$vault->load();
	harness_register_row('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', intval($vault->key));

	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'rrc-test-' . $suffix . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->set('ied_security_level', InboundEmailDomain::LEVEL_PRIVATE);
	$domain->save();
	$domain->load();
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
	$alias->set('iea_alias', 'box');
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();
	InboundEmailMailboxGrant::sync_for_alias($alias->key, array($owner_id));

	// The file store: a driver of the test's own, under a target id no row has.
	$store = new InMemoryBlobDriver();
	$store_id = 990432001;
	CloudStorageDriverFactory::$test_drivers[$store_id] = $store;
	harness_defer(function () use ($store_id) { unset(CloudStorageDriverFactory::$test_drivers[$store_id]); });

	$raw_for = function (string $token) {
		return implode("\r\n", array(
			'From: Sender <sender@example.com>', 'To: box@example.test', 'Subject: ' . $token,
			'Message-ID: <' . $token . '@example.com>', 'MIME-Version: 1.0',
			'Content-Type: multipart/mixed; boundary="rrc-b"', '',
			'--rrc-b', 'Content-Type: text/html; charset=UTF-8', '', '<p>The text.</p><img src="cid:pic@x">',
			'--rrc-b', 'Content-Type: image/png; name="pic.png"', 'Content-ID: <pic@x>',
			'Content-Disposition: inline; filename="pic.png"', 'Content-Transfer-Encoding: base64', '',
			base64_encode('picture bytes of ' . $token),
			'--rrc-b', 'Content-Type: application/octet-stream; name="data.bin"',
			'Content-Disposition: attachment; filename="data.bin"', 'Content-Transfer-Encoding: base64', '',
			base64_encode('attached bytes of ' . $token),
			'--rrc-b--', ''));
	};
	$router = new InboundEmailRouter();
	$pointers = new ReflectionMethod('InboundEmailRouter', 'writeManifestFromRaw');
	$split = new ReflectionMethod('InboundEmailRouter', 'persistRawAndManifest');
	/** A plaintext message kept with its raw copy, inline, on disk or in the file store, its list pointing into that copy; or 'files': as mail is stored on arrival. */
	$with_raw = function (string $token, string $driver, ?string $raw = null, ?string $received = null)
			use ($domain, $alias, $raw_for, $router, $pointers, $split, $store, $store_id) {
		$raw = $raw ?? $raw_for($token);
		$msg = new InboundEmailMessage(NULL);
		$msg->set('iem_ied_inbound_email_domain_id', intval($domain->key));
		$msg->set('iem_iea_inbound_email_alias_id', intval($alias->key));
		$msg->set('iem_sender', 'sender@example.com');
		$msg->set('iem_recipient', 'box@' . $domain->get('ied_domain'));
		$msg->set('iem_subject', $token);
		$msg->set('iem_body_html', '<p>The text.</p><img src="cid:pic@x">');
		$msg->set('iem_message_id_header', '<' . $token . '@example.com>');
		if ($driver === 'inline') {
			$msg->set('iem_raw_message', $raw);
		}
		if ($received !== null) {
			$msg->set('iem_received_time', $received);
		}
		$msg->save();
		$id = intval($msg->key);
		if ($driver === 'files') {
			$split->invoke($router, $id, $raw, '<img src="cid:pic@x">', $alias);
			return $id;
		}
		if ($driver === 'local' || $driver === 'waiting') {
			$kept = RawMessageStore::write($id, $raw);
			$path = RawMessageStore::localPathForKey($kept['key']);
			harness_defer(function () use ($path) { if (is_file($path)) { unlink($path); } });
			InboundEmailMessage::updateColumns($id, array('iem_raw_storage_driver' => $kept['driver'], 'iem_raw_storage_key' => $kept['key']));
		}
		// 'waiting': in the file store, its local copy kept until the backups have it.
		if ($driver === 'cloud' || $driver === 'waiting') {
			$key = RawMessageStore::keyFor($id);
			$store->objects['rrc/' . $key] = $raw;
			InboundEmailMessage::updateColumns($id, array('iem_raw_storage_driver' => 'cloud', 'iem_raw_storage_key' => $key,
				'iem_raw_bkt_backup_target_id' => $store_id, 'iem_raw_remote_key' => 'rrc/' . $key));
		}
		$pointers->invoke($router, $id, $raw, '<img src="cid:pic@x">');
		return $id;
	};
	$row = function (int $id) use ($db) {
		$q = $db->prepare('SELECT * FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$q->execute(array($id));
		return $q->fetch(PDO::FETCH_ASSOC);
	};
	$list = function (int $id) {
		$out = array();
		foreach (new MultiInboundMessageAttachment(array('message_id' => $id), array('ima_inbound_message_attachment_id' => 'ASC')) as $att) {
			$out[(string)$att->get('ima_filename')] = $att;
		}
		return $out;
	};
	$waiting = function () use ($domain) { return mailbox_protection_backlog_count(intval($domain->key)); };
	/** The bytes of a listed attachment, opened with the owner's key in either sealed shape. */
	$open = function (int $id, string $name) use ($row, $list, $keys) {
		$att = $list($id)[$name] ?? null;
		if (!$att || !$att->get('ima_fil_file_id')) { return null; }
		$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
		$stored = (string)$file->read_bytes('original');
		if (strpos($stored, 'bytes of') !== false) { return 'IN THE CLEAR'; }
		$crypto = new VaultCrypto();
		$key = vault_fixture_key($keys['secret']);
		if ($file->get('fil_content_sealed')) {
			return SealedFileContainer::openBytes($stored, $crypto->openItemDek((string)$file->get('fil_sealed_key'), $key));
		}
		return $crypto->openField($stored, $crypto->openItemDek((string)$row($id)['iem_sealed_key'], $key),
			InboundEmailMessage::attachmentAd($id, (string)$att->get('ima_mime_part')));
	};

	$inline = $with_raw('rrc-inline-' . $suffix, 'inline');
	$local = $with_raw('rrc-local-' . $suffix, 'local');
	$local_path = RawMessageStore::localPathForKey((string)$row($local)['iem_raw_storage_key']);
	harness_defer(function () use ($local_path) { if (is_file($local_path)) { unlink($local_path); } });
	check($waiting() === 2 && is_file($local_path), 'two older messages wait, each with a raw copy (precondition)');

	// -----------------------------------------------------------------------
	section('a split that fails changes nothing');

	$pass = new MailboxSealConvergence($domain);
	(new ReflectionProperty('MailboxSealConvergence', 'router'))->setValue($pass, new RrcFailingRouter());
	$result = ProtectionLevelChange::convergeBatch($pass);
	check($result['converted'] === 0 && $result['failed'] === 2 && $result['remaining'] === 2, 'both fail and stay counted', json_encode($result));
	foreach (array('in the database' => $inline, 'on disk' => $local) as $where => $id) {
		$r = $row($id);
		check(empty($r['iem_content_sealed']) && strpos((string)$r['iem_subject'], 'rrc-') === 0 && (string)$r['iem_sealed_key'] === '',
			'raw copy ' . $where . ': the message is as it was');
		check(array_keys($list($id)) === array('pic.png', 'data.bin'), 'and its attachments are still listed', json_encode(array_keys($list($id))));
		check((new InboundEmailMessage($id, TRUE))->getRawMessage() === $raw_for((string)$r['iem_subject']), 'and its raw copy is whole');
		check((string)$r['iem_seal_attempt_time'] !== '', 'and it is marked to be tried again later');
	}
	check(ProtectionLevelChange::convergeBatch(new MailboxSealConvergence($domain))['converted'] === 0, 'later, not at once');
	$db->prepare('UPDATE iem_inbound_email_messages SET iem_seal_attempt_time = ? WHERE iem_ied_inbound_email_domain_id = ?')
		->execute(array(gmdate('Y-m-d H:i:s', time() - 2 * MailboxUnsealConvergence::RETRY_SECONDS), intval($domain->key)));

	// -----------------------------------------------------------------------
	section('a message an earlier pass left half sealed is found and counted');

	// What such a pass left: the text sealed, the list deleted, the raw copy untouched.
	$half = array();
	foreach (array('inline', 'local') as $driver) {
		$id = $with_raw('rrc-half-' . $driver . '-' . $suffix, $driver);
		InboundEmailMessage::sealExistingRow(new InboundEmailMessage($id, TRUE), $vault);
		foreach ($list($id) as $att) { $att->permanent_delete(); }
		$half[$driver] = $id;
	}
	$half_path = RawMessageStore::localPathForKey((string)$row($half['local'])['iem_raw_storage_key']);
	harness_defer(function () use ($half_path) { if (is_file($half_path)) { unlink($half_path); } });
	// Sealed whole: the raw copy it was kept with is sealed too.
	$whole = $with_raw('rrc-whole-' . $suffix, 'inline');
	InboundEmailMessage::sealExistingRow(new InboundEmailMessage($whole, TRUE), $vault);
	InboundEmailMessage::updateColumns($whole, array('iem_raw_message' => 'v1.aead.harnesstest', 'iem_raw_sealed' => true));
	check($waiting() === 4, 'the two half-sealed ones count as waiting, the one sealed whole does not', $waiting() . ' waiting');
	check(mailbox_protection_sealed_count(intval($domain->key)) === 1, 'and only that one counts as sealed',
		mailbox_protection_sealed_count(intval($domain->key)) . ' sealed');

	// -----------------------------------------------------------------------
	section('the pass finishes all of them');

	$result = rrc_pass($domain);
	check($result['sealed'] === 4 && $result['remaining'] === 0, 'one pass, nothing left', json_encode($result));
	check(mailbox_protection_sealed_count(intval($domain->key)) === 5, 'all of them count as sealed');
	check(!is_file($local_path) && !is_file($half_path), 'no raw copy is left on disk');
	check((string)$row($whole)['iem_raw_message'] === 'v1.aead.harnesstest', 'a sealed raw copy is not touched');
	$all = array('raised, raw copy in the database' => $inline, 'raised, raw copy on disk' => $local,
		'half sealed, raw copy in the database' => $half['inline'], 'half sealed, raw copy on disk' => $half['local']);
	foreach ($all as $what => $id) {
		$r = $row($id);
		check(!empty($r['iem_content_sealed']) && strpos((string)$r['iem_subject'], 'v1.aead.') === 0 && (string)$r['iem_raw_message'] === ''
			&& (string)$r['iem_raw_storage_driver'] === 'inline' && (string)$r['iem_raw_storage_key'] === '' && (string)$r['iem_seal_attempt_time'] === '',
			$what . ': sealed, and no raw copy');
		$atts = $list($id);
		check(array_keys($atts) === array('pic.png', 'data.bin') && $atts['pic.png']->get('ima_is_inline') && !$atts['data.bin']->get('ima_is_inline'),
			$what . ': both attachments listed, the picture as part of the text', json_encode(array_keys($atts)));
	}

	// -----------------------------------------------------------------------
	section('a message in Trash');

	$trashed = $with_raw('rrc-trashed-' . $suffix, 'local');
	$trashed_path = RawMessageStore::localPathForKey((string)$row($trashed)['iem_raw_storage_key']);
	harness_defer(function () use ($trashed_path) { if (is_file($trashed_path)) { unlink($trashed_path); } });
	check(mailbox_protection_plain_count(intval($alias->key)) === 1 && $waiting() === 1, 'one more waits (precondition)');
	(new InboundEmailMessage($trashed, TRUE))->soft_delete();
	check($waiting() === 1 && mailbox_protection_plain_count(intval($alias->key)) === 1, 'moved to Trash, it still waits', $waiting() . ' waiting');
	$result = rrc_pass($domain);
	$r = $row($trashed);
	check($result['sealed'] === 1 && $result['remaining'] === 0 && !empty($r['iem_content_sealed'])
		&& strpos((string)$r['iem_subject'], 'v1.aead.') === 0, 'the pass seals it', json_encode($result));
	check(!is_file($trashed_path) && (string)$r['iem_raw_storage_key'] === '' && count($list($trashed)) === 2,
		'its raw copy is gone from the disk and its attachments are listed');
	check((string)$r['iem_delete_time'] !== '', 'and it stays in Trash');
	check(mailbox_protection_sealed_count(intval($domain->key)) === 6, 'the count of sealed messages has it too',
		mailbox_protection_sealed_count(intval($domain->key)) . ' sealed');

	// -----------------------------------------------------------------------
	section('a pass that stopped at the raw copy');

	$files_of = function (int $id) use ($list) {
		return array_map(function ($att) { return intval($att->get('ima_fil_file_id')); }, $list($id));
	};
	$before = $files_of($inline);
	InboundEmailMessage::updateColumns($inline, array('iem_raw_message' => $raw_for('rrc-inline-' . $suffix)));
	check($waiting() === 1, 'sealed whole but for its raw copy, it waits');
	$result = rrc_pass($domain);
	check($result['sealed'] === 1 && $result['remaining'] === 0 && (string)$row($inline)['iem_raw_message'] === ''
		&& $files_of($inline) === $before, 'the raw copy goes, the same files stay', json_encode(array($result, $before, $files_of($inline))));

	// In a month folder of its own, which goes away with everything in it.
	$away = $with_raw('rrc-away-' . $suffix, 'local', null, '1999-01-15 10:00:00');
	$away_path = RawMessageStore::localPathForKey((string)$row($away)['iem_raw_storage_key']);
	$away_dir = dirname($away_path);
	harness_defer(function () use ($away_dir) {
		if (is_dir($away_dir . '.away')) { harness_remove_tree($away_dir . '.away'); }
		@rmdir($away_dir);
		@rmdir(dirname($away_dir));
	});
	rename($away_dir, $away_dir . '.away');
	rrc_pass($domain);
	check(!empty($row($away)['iem_content_sealed']) && count($list($away)) === 2 && $waiting() === 1,
		'its raw copy out of reach: the text is sealed, the list is kept, and it still waits', $waiting() . ' waiting');
	$result = rrc_pass($domain);
	check($result['sealed'] === 0 && $result['remaining'] === 1 && count($list($away)) === 2, 'for as long as that lasts', json_encode($result));
	rename($away_dir . '.away', $away_dir);
	InboundEmailMessage::updateColumns($away, array('iem_seal_attempt_time' => null));
	$result = rrc_pass($domain);
	check($result['sealed'] === 1 && $result['remaining'] === 0 && !is_file($away_path), 'and is finished when it can be read', json_encode($result));
	$all['raw copy away for a while'] = $away;
	$all['sealed in Trash'] = $trashed;

	/** One more pass over what waits, whatever failed before. */
	$again = function () use ($domain, $db) {
		$db->prepare('UPDATE iem_inbound_email_messages SET iem_seal_attempt_time = NULL WHERE iem_ied_inbound_email_domain_id = ?')
			->execute(array(intval($domain->key)));
		return rrc_pass($domain);
	};
	/** Finished: sealed, and naming no raw copy anywhere. */
	$finished = function (int $id) use ($row) {
		$r = $row($id);
		return !empty($r['iem_content_sealed']) && (string)$r['iem_raw_storage_driver'] === 'inline' && (string)$r['iem_raw_message'] === ''
			&& (string)$r['iem_raw_storage_key'] === '' && $r['iem_raw_bkt_backup_target_id'] === null && (string)$r['iem_raw_remote_key'] === '';
	};

	// -----------------------------------------------------------------------
	section('a raw copy in the file store');

	$cloud = $with_raw('rrc-cloud-' . $suffix, 'cloud');
	$cloud_key = (string)$row($cloud)['iem_raw_remote_key'];
	$store->refuse_delete_keys = array($cloud_key);
	$result = rrc_pass($domain);
	$r = $row($cloud);
	check(!empty($r['iem_content_sealed']) && isset($store->objects[$cloud_key]) && $r['iem_raw_remote_key'] === $cloud_key
		&& intval($r['iem_raw_bkt_backup_target_id']) === $store_id && $r['iem_raw_storage_driver'] === 'cloud',
		'a copy the store will not delete: the message is sealed and still names it', json_encode(array_keys($store->objects)));
	check($result['sealed'] === 0 && $result['remaining'] === 1 && $waiting() === 1 && (string)$r['iem_seal_attempt_time'] !== '',
		'and it is not counted as done, and is tried again later', json_encode($result));
	$before = $files_of($cloud);
	$store->refuse_delete_keys = array();
	$result = $again();
	check($result['remaining'] === 0 && !$store->objects && $finished($cloud) && $files_of($cloud) === $before,
		'once it can be deleted the message is finished, with the same files', json_encode($result));
	$all['raw copy in the file store'] = $cloud;

	$both = $with_raw('rrc-both-' . $suffix, 'waiting');
	$both_path = RawMessageStore::localPathForKey((string)$row($both)['iem_raw_storage_key']);
	check(is_file($both_path) && count($store->objects) === 1, 'one in the file store whose local copy waits for the backups (precondition)');
	$again();
	check(!is_file($both_path) && !$store->objects && $finished($both), 'both copies go');
	$all['raw copy in the file store and on disk'] = $both;

	// -----------------------------------------------------------------------
	section('a raw copy that is out of reach, and one that is gone');

	$refused = $with_raw('rrc-refused-' . $suffix, 'cloud');
	$refused_key = (string)$row($refused)['iem_raw_remote_key'];
	$store->refuse_keys = array($refused_key);
	rrc_pass($domain);
	$result = $again();
	check($result['remaining'] === 1 && $row($refused)['iem_raw_remote_key'] === $refused_key && isset($store->objects[$refused_key]),
		'the store refuses to hand it over: the message waits, naming it', json_encode($result));
	// Every key is "no such object" when the bucket itself is not there.
	$kept_objects = $store->objects;
	$store->refuse_keys = array();
	$store->objects = array();
	$store->answers = false;
	$result = $again();
	check($result['remaining'] === 1 && $row($refused)['iem_raw_remote_key'] === $refused_key,
		'the store knows no such object, nor answers for its bucket: it waits too', json_encode($result));
	$store->objects = $kept_objects;
	$store->answers = true;
	$result = $again();
	check($result['remaining'] === 0 && $finished($refused) && !$store->objects, 'and is finished when the store answers', json_encode($result));
	$all['raw copy refused for a while'] = $refused;

	// One answer that is not the object: nothing of it is believed, the attachments being in that copy alone.
	$lied = $with_raw('rrc-lied-' . $suffix, 'cloud');
	$lied_key = (string)$row($lied)['iem_raw_remote_key'];
	$whole = $store->objects[$lied_key];
	foreach (array('an empty answer' => '', 'the first half' => substr($whole, 0, intdiv(strlen($whole), 2)), 'as many other bytes' => strrev($whole)) as $what => $wrong) {
		$store->wrong = array($lied_key => $wrong);
		$result = $what === 'an empty answer' ? rrc_pass($domain) : $again();
		check($result['remaining'] === 1 && !$store->wrong && $store->objects === array($lied_key => $whole) && !$finished($lied),
			'the store hands over ' . $what . ': the message waits and its copy stays (B594)', json_encode($result));
	}
	$result = $again();
	check($result['remaining'] === 0 && $finished($lied) && !$store->objects && $open($lied, 'data.bin') === 'attached bytes of rrc-lied-' . $suffix,
		'and the right answer finishes it, its attachment whole', json_encode($result) . ' ' . json_encode($open($lied, 'data.bin')));
	$all['raw copy answered wrong for a while'] = $lied;

	$gone = array('on disk' => $with_raw('rrc-gone-local-' . $suffix, 'local'), 'in the file store' => $with_raw('rrc-gone-cloud-' . $suffix, 'cloud'));
	$gone['on disk, the text sealed before'] = $with_raw('rrc-gone-half-' . $suffix, 'local');
	InboundEmailMessage::sealExistingRow(new InboundEmailMessage($gone['on disk, the text sealed before'], TRUE), $vault);
	$names = array();
	foreach ($gone as $where => $id) {
		$r = $row($id);
		$names[$where] = (string)$r['iem_raw_storage_key'];
		if ($where !== 'in the file store') { unlink(RawMessageStore::localPathForKey($names[$where])); }
	}
	$store->objects = array();
	check($waiting() === 3, 'three messages whose raw copy is gone wait (precondition)', $waiting() . ' waiting');
	$result = rrc_pass($domain);
	check($result['remaining'] === 0 && $waiting() === 0, 'one pass finishes them', json_encode($result));
	foreach ($gone as $where => $id) {
		$r = $row($id);
		check($finished($id) && strpos((string)$r['iem_subject'], 'v1.aead.') === 0 && count($list($id)) === 2 && (string)$r['iem_seal_attempt_time'] === '',
			$where . ': sealed, its attachments still listed');
		check(strpos((string)$r['iem_raw_sync_last_error'], 'raw copy missing') === 0 && strpos((string)$r['iem_raw_sync_last_error'], $names[$where]) !== false,
			$where . ': and the row says the copy was missing, and where it had been', (string)$r['iem_raw_sync_last_error']);
	}
	check((string)$row($refused)['iem_raw_sync_last_error'] === '', 'a message whose copy was there says no such thing');

	// -----------------------------------------------------------------------
	section('nothing in the copy, or in an attachment');

	$blank = $with_raw('rrc-blank-' . $suffix, 'local');
	$blank_path = RawMessageStore::localPathForKey((string)$row($blank)['iem_raw_storage_key']);
	file_put_contents($blank_path, '');
	rrc_pass($domain);
	check($again()['remaining'] === 0 && $finished($blank) && !is_file($blank_path), 'an empty raw copy does not keep its message waiting');

	$token = 'rrc-empty-' . $suffix;
	$hollow = $with_raw($token, 'inline', str_replace(base64_encode('attached bytes of ' . $token), '', $raw_for($token)));
	InboundEmailMessage::sealExistingRow(new InboundEmailMessage($hollow, TRUE), $vault);
	$result = rrc_pass($domain);
	$atts = $list($hollow);
	check($result['remaining'] === 0 && $finished($hollow) && intval($atts['data.bin']->get('ima_fil_file_id')) > 0
		&& intval($atts['data.bin']->get('ima_size_bytes')) === 0,
		'an empty attachment has a file of its own, not a place in the copy that went', json_encode($result));

	// -----------------------------------------------------------------------
	section('a listed attachment that is not in the raw copy (B486)');

	/** Half sealed, both attachments listed, its raw copy replaced by what $change makes of it. */
	$without = function (string $what, callable $change, ?callable $size = null) use ($with_raw, $raw_for, $suffix, $vault) {
		$token = 'rrc-' . $what . '-' . $suffix;
		$id = $with_raw($token, 'inline');
		InboundEmailMessage::sealExistingRow(new InboundEmailMessage($id, TRUE), $vault);
		$raw = $change($raw_for($token));
		InboundEmailMessage::updateColumns($id, array('iem_raw_message' => $raw, 'iem_size_bytes' => $size ? $size($raw) : null));
		return $id;
	};
	$data_at = function (string $raw) { return strpos($raw, "--rrc-b\r\nContent-Type: application/octet-stream"); };
	$dropped = function (string $raw) use ($data_at) { return substr($raw, 0, $data_at($raw)) . "--rrc-b--\r\n"; };
	$cut = function (string $raw) use ($data_at) { return substr($raw, 0, $data_at($raw)); };
	$never = $without('never', $dropped);
	$cut_short = $without('cut', $cut);
	$cut_as_long = $without('cutaslong', $cut, 'strlen');
	// The picture is in a multipart of its own, which is not closed; the one around it is.
	$inner_cut = $without('innercut', function (string $raw) use ($dropped) {
		$raw = str_replace("--rrc-b\r\nContent-Type: image/png",
			"--rrc-b\r\nContent-Type: multipart/related; boundary=\"rrc-in\"\r\n\r\n--rrc-in\r\nContent-Type: image/png", $dropped($raw));
		return $raw;
	});
	$one_piece = function (string $raw) { return substr($raw, 0, strpos($raw, 'Content-Type:')) . "Content-Type: text/html\r\n\r\n<p>The text.</p>\r\n"; };
	$single = $without('single', $one_piece, 'strlen');
	$single_short = $without('singleshort', $one_piece, function (string $raw) { return strlen($raw) + 1; });
	$as_text = $without('astext', $dropped);
	$list($as_text)['data.bin']->permanent_delete();
	$att = $list($as_text)['pic.png'];
	$att->set('ima_mime_part', '1');
	$att->save();
	$result = $again();
	foreach (array('a copy that reaches its end' => array($never, true, 'part 3'),
			'a message in one piece, as long as it was' => array($single, false, 'part 2, 3')) as $where => list($id, $picture, $says)) {
		$atts = $list($id);
		check($finished($id) && array_keys($atts) === array('pic.png', 'data.bin') && (intval($atts['pic.png']->get('ima_fil_file_id')) > 0) === $picture
			&& intval($atts['data.bin']->get('ima_fil_file_id')) === 0,
			$where . ': finished with what is there; the rest stays listed, without a file', json_encode($result));
		check((string)$row($id)['iem_raw_sync_last_error'] === 'not in the raw copy: ' . $says, 'and the row says so',
			(string)$row($id)['iem_raw_sync_last_error']);
	}
	foreach (array('a copy cut short' => $cut_short, 'a cut copy as long as the message was' => $cut_as_long,
			'a copy cut inside' => $inner_cut, 'a message in one piece, shorter than it was' => $single_short) as $where => $id) {
		$r = $row($id);
		check((string)$r['iem_raw_message'] !== '' && (string)$r['iem_seal_attempt_time'] !== '' && count($list($id)) === 2
			&& intval($list($id)['pic.png']->get('ima_fil_file_id')) === 0, $where . ': it waits, and the copy is kept');
	}
	check($result['remaining'] === 4 && $waiting() === 4, 'those four alone are still counted', json_encode($result));
	check($finished($as_text) && intval($list($as_text)['pic.png']->get('ima_fil_file_id')) > 0
		&& (string)$row($as_text)['iem_raw_sync_last_error'] === '',
		'one listed under a number the copy has gets what is there');

	// -----------------------------------------------------------------------
	section('raising a message whose raw copy may be cut short (B499)');

	$sealed_row = function () use ($domain): array {
		foreach ((new InboundEmailSetupCheck())->runDomainChecks((string)$domain->get('ied_domain')) as $r) {
			if (($r['id'] ?? '') === 'domain.sealed_backlog') { return $r; }
		}
		return array('status' => '', 'summary' => '(no row)', 'detail' => '');
	};
	$earlier = array($cut_short, $cut_as_long, $inner_cut, $single_short);
	$said = $sealed_row();
	check($said['status'] === InboundEmailSetupCheck::WARN && strpos($said['summary'], '4 sealed messages still have their original copy stored unencrypted') === 0,
		'sealed earlier, with no vault open here: the Setup tab says so', $said['status'] . ' — ' . $said['summary']);
	check(strpos($said['detail'], implode(', ', $earlier)) !== false && strpos($said['detail'], 'cut short') !== false && strpos($said['detail'], 'unlocked') !== false,
		'which ones, and what they wait for', $said['detail']);
	foreach ($earlier as $id) { (new InboundEmailMessage($id, TRUE))->permanent_delete(); }
	check($waiting() === 0 && $sealed_row()['status'] === InboundEmailSetupCheck::PASS, 'and one deleted for good waits no more');
	/** Not sealed yet, both attachments listed, its raw copy replaced by what $change makes of it. */
	$plain = function (string $what, callable $change, ?callable $size = null, string $driver = 'inline') use ($with_raw, $raw_for, $suffix) {
		$token = 'rrc-' . $what . '-' . $suffix;
		$id = $with_raw($token, $driver);
		$raw = $change($raw_for($token));
		if ($driver === 'inline') { InboundEmailMessage::updateColumns($id, array('iem_raw_message' => $raw)); }
		else { file_put_contents(RawMessageStore::localPathForKey(RawMessageStore::keyFor($id)), $raw); }
		InboundEmailMessage::updateColumns($id, array('iem_size_bytes' => $size ? $size($raw_for($token)) : null));
		return $id;
	};
	$unclosed = function (string $raw) { return substr($raw, 0, strrpos($raw, '--rrc-b--')); };
	// One attachment and no text, as a scanner sends it.
	$scan = function (string $raw) { return substr($raw, 0, strpos($raw, 'Content-Type:'))
		. "Content-Type: application/pdf; name=\"scan.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode(str_repeat('scanned page ', 60)) . "\r\n"; };
	$held = array(
		'cut before the last attachment' => $plain('p-cut', $cut),
		'cut inside it, on disk' => $plain('p-inside', function (string $raw) { return substr($raw, 0, strrpos($raw, '--rrc-b--') - 12); }, 'strlen', 'local'),
		// Shorter than it was, though its closing line is in it, further up (B546).
		'cut, with the closing line in its text' => $plain('p-quoted', function (string $raw) use ($cut) {
			return str_replace('<p>The text.</p>', "<p>The text.</p>\r\n--rrc-b--\r\n", $cut($raw));
		}, 'strlen'),
		'whole, but not to be taken apart' => $plain('p-hazard', function (string $raw) {
			return str_replace('--rrc-b--', str_repeat("--rrc-b\r\n\r\nx\r\n", MimeParse::MAX_PARTS) . '--rrc-b--', $raw);
		}, 'strlen'),
		'both attachments in it, but no end, and its length not known' => $plain('p-edge', $unclosed),
	);
	$scan_cut = $with_raw('rrc-p-scan-' . $suffix, 'inline', $scan($raw_for('rrc-p-scan-' . $suffix)));
	InboundEmailMessage::updateColumns($scan_cut, array('iem_raw_message' => substr((string)$row($scan_cut)['iem_raw_message'], 0, -400), 'iem_size_bytes' => null));
	$held['one attachment and nothing else, cut'] = $scan_cut;
	$in_store = $with_raw('rrc-p-store-' . $suffix, 'cloud');
	$store_key = (string)$row($in_store)['iem_raw_remote_key'];
	$store->objects[$store_key] = $cut($store->objects[$store_key]);
	$held['in the file store, cut'] = $in_store;
	$copy_was = array();
	foreach ($held as $where => $id) {
		$copy_was[$where] = (new InboundEmailMessage($id, TRUE))->getRawMessage();
		$path = RawMessageStore::localPathForKey(RawMessageStore::keyFor($id));
		harness_defer(function () use ($path) { if (is_file($path)) { unlink($path); } });
	}
	$store->refuse_delete_keys = array($store_key);
	$result = $again();
	check($result['remaining'] === 1 && $waiting() === 1 && isset($store->objects[$store_key]) && $row($in_store)['iem_raw_remote_key'] === $store_key,
		'one whose copy the file store will not delete waits, still naming it', json_encode($result));
	$store->refuse_delete_keys = array();
	check($again()['remaining'] === 1 && $sealed_row()['status'] === InboundEmailSetupCheck::WARN,
		'its message is sealed by then, so it waits for the vault to be unlocked, which the Setup tab says');
	vault_fixture_open_window($owner_id, $keys['secret']);
	$result = $again();
	VaultUnlock::lockAll($owner_id);
	check($result['remaining'] === 0 && $waiting() === 0 && !$store->objects, 'and is sealed in that window', json_encode($result));
	/** The sealed copy of a message, opened with the owner's key. */
	$open_raw = function (int $id) use ($row, $keys) {
		$crypto = new VaultCrypto();
		return $crypto->openField((string)file_get_contents(RawMessageStore::localPathForKey(RawMessageStore::keyFor($id))),
			$crypto->openItemDek((string)$row($id)['iem_sealed_key'], vault_fixture_key($keys['secret'])), InboundEmailMessage::rawAd($id));
	};
	foreach ($held as $where => $id) {
		$r = $row($id);
		$atts = $list($id);
		$on_disk = (string)@file_get_contents(RawMessageStore::localPathForKey(RawMessageStore::keyFor($id)));
		check(!empty($r['iem_content_sealed']) && strpos((string)$r['iem_subject'], 'v1.aead.') === 0, $where . ': the text is sealed');
		check(!empty($r['iem_raw_sealed']) && $r['iem_raw_storage_driver'] === 'local' && (string)$r['iem_raw_message'] === ''
			&& (string)$r['iem_raw_remote_key'] === '' && strpos($on_disk, 'v1.aead.') === 0 && (string)$r['iem_seal_attempt_time'] === '',
			$where . ': its copy is a sealed file, and there is no other', json_encode(array_intersect_key($r, array('iem_raw_sealed' => 1, 'iem_raw_storage_driver' => 1))));
		check(array_keys($atts) === ($id === $scan_cut ? array('scan.pdf') : array('pic.png', 'data.bin'))
			&& !array_filter($atts, function ($att) { return intval($att->get('ima_fil_file_id')) > 0; }),
			$where . ': and its list is as it was', json_encode(array_keys($atts)));
	}
	check($sealed_row()['status'] === InboundEmailSetupCheck::PASS, 'and the Setup tab has nothing to say', $sealed_row()['summary']);

	$bare = function (string $raw) { return substr($raw, 0, strpos($raw, 'Content-Type:')) . "Content-Type: text/plain\r\n\r\nOnly text.\r\n"; };
	$text = $with_raw('rrc-p-text-' . $suffix, 'inline', $bare($raw_for('rrc-p-text-' . $suffix)));
	$never_closed = $plain('p-open', $unclosed);
	$list($never_closed)['data.bin']->permanent_delete();    // the parser never listed it: that part was not closed
	$closed_less = $plain('p-less', $dropped);
	$miscounted = $plain('p-count', function (string $raw) use ($unclosed) {
		$before = "filename=\"pic.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\n";
		return str_replace($before, $before . base64_encode(str_repeat('p', 20481)), $unclosed($raw));
	});
	$list($miscounted)['data.bin']->permanent_delete();
	$att = $list($miscounted)['pic.png'];
	$att->set('ima_size_bytes', 20481 + strlen('picture bytes of rrc-p-count-' . $suffix) + 2);
	$att->save();
	$result = $again();
	check($result['remaining'] === 0 && $finished($text), 'a message that is only its text is finished, though its length was never recorded', json_encode($result));
	check($finished($never_closed) && intval($list($never_closed)['pic.png']->get('ima_fil_file_id')) > 0,
		'and one that arrived without its end, all that is listed being there');
	check($finished($miscounted) && intval($list($miscounted)['pic.png']->get('ima_fil_file_id')) > 0,
		'also where the list, written by an earlier reader, counts one byte too many in each 8 KB');
	$atts = $list($closed_less);
	check($finished($closed_less) && count($atts) === 2 && isset($atts['pic.png'], $atts['data.bin']),
		'an attachment a whole copy does not have stays listed', json_encode(array_keys($atts)));
	check(intval($atts['pic.png']->get('ima_fil_file_id')) > 0 && intval($atts['data.bin']->get('ima_fil_file_id')) === 0
		&& (string)$row($closed_less)['iem_raw_sync_last_error'] === 'not in the raw copy: part 3', 'without a file, and the row says so',
		(string)$row($closed_less)['iem_raw_sync_last_error']);

	// -----------------------------------------------------------------------
	section('attachments that have files of their own');

	/** Where each listed attachment's file is kept: name => [the File's id, its path]. */
	$kept_at = function (int $id) use ($list): array {
		return array_map(function ($att) {
			$file = new File(intval($att->get('ima_fil_file_id')), TRUE);
			return array(intval($file->key), (new FileBlob(intval($file->get('fil_fbb_file_blob_id')), TRUE))->filesystem_path('original'));
		}, $list($id));
	};
	$gone = function (array $places): bool {
		foreach ($places as $place) {
			if (is_file($place[1]) || (new File($place[0], TRUE))->key) { return false; }
		}
		return true;
	};
	$arrived = $with_raw('rrc-arrived-' . $suffix, 'files');
	$before_fix = $with_raw('rrc-textonly-' . $suffix, 'files');
	InboundEmailMessage::sealExistingRow(new InboundEmailMessage($before_fix, TRUE), $vault);
	$plain_at = array_merge(array_values($kept_at($arrived)), array_values($kept_at($before_fix)));
	check(count($plain_at) === 4 && !array_filter($plain_at, function ($p) { return strpos((string)@file_get_contents($p[1]), 'bytes of') === false; }),
		'four files in the clear, and no raw copy (precondition)', json_encode($plain_at));
	$sealed_before = mailbox_protection_sealed_count(intval($domain->key));
	// The page's own pass, pressed by an admin who may not delete a file for good.
	$staff_id = mailbox_make_user('rrc-staff-' . $suffix . '@example.test');
	harness_register_row('usr_users', 'usr_user_id', $staff_id);
	$session = SessionControl::get_instance();
	$again_by_staff = function () use ($again, $session, $staff_id) {
		$session->set_api_user($staff_id, null, 8);
		try { return $again(); } finally { $session->clear_api_user(); }
	};
	check(!Access::allows(File::access_level('permanent_delete'), 8) && Access::allows(InboundEmailMessage::access_level('write'), 8),
		'level 8 may start the pass, and may not delete a file for good (precondition)');
	check($waiting() === 2 && mailbox_protection_plain_count(intval($alias->key)) === 2,
		'mail in the clear waits, and so does mail whose text alone is sealed', $waiting() . ' waiting');
	check($sealed_row()['status'] !== InboundEmailSetupCheck::PASS, 'and the Setup tab does not call it all sealed', $sealed_row()['summary']);
	$result = $again_by_staff();
	check($result['sealed'] === 2 && $result['remaining'] === 0 && mailbox_protection_sealed_count(intval($domain->key)) === $sealed_before + 2,
		'one pass finishes both, at the level the page asks for', json_encode($result));
	check($gone($plain_at), 'no file in the clear is left, on disk or in the list of files');
	foreach (array($arrived, $before_fix) as $id) {
		$atts = $list($id);
		check(array_keys($atts) === array('pic.png', 'data.bin') && $atts['pic.png']->get('ima_is_inline')
			&& intval($atts['data.bin']->get('ima_size_bytes')) === strlen('attached bytes of rrc-textonly-' . $suffix) - ($id === $arrived ? 1 : 0),
			'both are listed as they were', json_encode(array_map(function ($att) { return $att->get('ima_size_bytes'); }, $atts)));
	}
	check($sealed_row()['status'] === InboundEmailSetupCheck::PASS, 'now it does', $sealed_row()['summary']);

	$heavy = $with_raw('rrc-heavy-' . $suffix, 'files');
	$counted = (new MailboxSealConvergence($domain))->convertOne(array('iem_inbound_email_message_id' => $heavy, 'iem_iea_inbound_email_alias_id' => intval($alias->key)));
	check($counted === array_sum(array_map(function ($att) { return intval($att->get('ima_size_bytes')); }, $list($heavy))) && $counted > 0,
		'what their bytes come to counts against the pass\'s budget', (string)$counted);

	$part = $with_raw('rrc-outofreach-' . $suffix, 'files');
	$places = $kept_at($part);
	$blob_id = intval((new File($places['pic.png'][0], TRUE))->get('fil_fbb_file_blob_id'));
	FileBlob::updateColumns($blob_id, array('fbb_storage_driver' => 'cloud'));   // of a file store that is not there
	$result = $again();
	$r = $row($part);
	check(!empty($r['iem_content_sealed']) && strpos((string)$r['iem_subject'], 'v1.aead.') === 0, 'one attachment out of reach: the text is sealed all the same');
	check($gone(array($places['data.bin'])) && $kept_at($part)['pic.png'][0] === $places['pic.png'][0] && is_file($places['pic.png'][1]),
		'and so is the other; that one is kept as it was');
	$said = $sealed_row();
	check($result['remaining'] === 1 && $said['status'] === InboundEmailSetupCheck::WARN
		&& strpos($said['summary'], '1 sealed message still has an attachment stored unencrypted') === 0 && strpos($said['detail'], (string)$part) !== false
		&& strpos($said['summary'], 'waiting for the sealing pass') === false,
		'it waits, and the Setup tab names it, once', $said['summary'] . ' ' . $said['detail']);
	FileBlob::updateColumns($blob_id, array('fbb_storage_driver' => 'local'));
	$result = $again();
	check($result['remaining'] === 0 && $gone($places), 'read again, it is sealed too', json_encode($result));

	// Kept with a raw copy that is sealed: nobody's window is open here, so nothing may try to open it.
	$beside = $with_raw('rrc-beside-' . $suffix, 'files');
	InboundEmailMessage::sealExistingRow(new InboundEmailMessage($beside, TRUE), $vault);
	InboundEmailMessage::updateColumns($beside, array('iem_raw_message' => 'v1.aead.harnesstest', 'iem_raw_sealed' => true));
	$places = $kept_at($beside);
	$result = $again();
	$r = $row($beside);
	check($result['remaining'] === 0 && $gone($places) && $r['iem_raw_message'] === 'v1.aead.harnesstest' && !empty($r['iem_raw_sealed']),
		'files in the clear beside a sealed raw copy are sealed, and that copy is left as it is', json_encode($result));

	$shared = $with_raw('rrc-shared-' . $suffix, 'files');
	$places = $kept_at($shared);
	$own = File::createFromBytes('attached bytes of rrc-shared-' . $suffix, 'saved.bin', 'application/octet-stream',
		intval((new File($places['data.bin'][0], TRUE))->get('fil_usr_user_id')), array('fil_private' => true));
	harness_register_model('File', intval($own->key));
	$shares = (new FileBlob(intval($own->get('fil_fbb_file_blob_id')), TRUE))->filesystem_path('original') === $places['data.bin'][1];
	$result = $again();
	check($shares && $result['remaining'] === 0 && !(new File($places['data.bin'][0], TRUE))->key && $gone(array($places['pic.png']))
		&& (new File($own->key, TRUE))->read_bytes('original') === 'attached bytes of rrc-shared-' . $suffix,
		'a file of the owner\'s own with the same bytes keeps them; the attachment lets go of them', json_encode(array($shares, $result)));

	$lost = $with_raw('rrc-lost-' . $suffix, 'files');
	$places = $kept_at($lost);
	unlink($places['pic.png'][1]);
	$result = $again();
	$atts = $list($lost);
	check($result['remaining'] === 0 && $gone($places) && count($atts) === 2 && intval($atts['pic.png']->get('ima_fil_file_id')) === 0
		&& intval($atts['data.bin']->get('ima_fil_file_id')) > 0, 'one whose file is gone stays listed without it, and the message is finished',
		json_encode(array($result, array_keys($atts))));

	$token = 'rrc-nothing-' . $suffix;
	$nothing = $with_raw($token, 'files', str_replace(base64_encode('attached bytes of ' . $token), '', $raw_for($token)));
	$places = $kept_at($nothing);
	$result = $again();
	$atts = $list($nothing);
	check($places['data.bin'][0] > 0 && $result['remaining'] === 0 && $gone($places) && intval($atts['data.bin']->get('ima_fil_file_id')) > 0
		&& intval($atts['data.bin']->get('ima_size_bytes')) === 0, 'an empty one is stored again like any other, and its message is finished', json_encode($result));

	$binned = $with_raw('rrc-binned-' . $suffix, 'files');
	$places = $kept_at($binned);
	$binned_time = gmdate('Y-m-d H:i:s', time() - 86400 * 3);
	File::updateColumns($places['data.bin'][0], array('fil_delete_time' => $binned_time));
	$blob_id = intval((new File($places['data.bin'][0], TRUE))->get('fil_fbb_file_blob_id'));
	FileBlob::updateColumns($blob_id, array('fbb_storage_driver' => 'cloud'));   // of a file store that is not there
	check($again()['remaining'] === 1 && $kept_at($binned)['data.bin'][0] === $places['data.bin'][0] && is_file($places['data.bin'][1]),
		'one in the trash that cannot be read is kept, and waits');
	FileBlob::updateColumns($blob_id, array('fbb_storage_driver' => 'local'));
	$result = $again();
	$in_trash = new File($kept_at($binned)['data.bin'][0], TRUE);
	check($result['remaining'] === 0 && $gone($places) && $in_trash->key && $in_trash->get('fil_content_sealed')
		&& strpos((string)$in_trash->get('fil_delete_time'), $binned_time) === 0 && !(new File($kept_at($binned)['pic.png'][0], TRUE))->get('fil_delete_time'),
		'read again, it is sealed and in the trash still, since the same day', json_encode(array($result, $in_trash->get('fil_delete_time'))));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/attachment_retrieval.php'));
	$got = mailbox_retrieve_attachment_bytes($list($binned)['data.bin'], new InboundEmailMessage($binned, TRUE));
	check(!$got['ok'] && !$got['locked'], 'and a reader is told it is not there, not to unlock the vault for it', json_encode($got['error']));
	File::updateColumns(intval($in_trash->key), array('fil_delete_time' => null));

	// Last: opening sealed content marks this process as having held it.
	foreach ($held as $where => $id) {
		check($open_raw($id) === $copy_was[$where], $where . ': the sealed copy opens to what was kept, whole');
	}
	foreach ($all as $what => $id) {
		$token = array_search($id, array('rrc-inline-' . $suffix => $inline, 'rrc-local-' . $suffix => $local,
			'rrc-half-inline-' . $suffix => $half['inline'], 'rrc-half-local-' . $suffix => $half['local'],
			'rrc-away-' . $suffix => $away, 'rrc-cloud-' . $suffix => $cloud, 'rrc-both-' . $suffix => $both,
			'rrc-refused-' . $suffix => $refused, 'rrc-lied-' . $suffix => $lied, 'rrc-trashed-' . $suffix => $trashed), true);
		check($open($id, 'pic.png') === 'picture bytes of ' . $token && $open($id, 'data.bin') === 'attached bytes of ' . $token,
			$what . ': each file is sealed, and opens with the owner\'s key to what arrived',
			json_encode(array($open($id, 'pic.png'), $open($id, 'data.bin'))));
	}
	foreach (array('arrived' => $arrived, 'textonly' => $before_fix, 'outofreach' => $part, 'binned' => $binned) as $token => $id) {
		check($open($id, 'pic.png') === 'picture bytes of rrc-' . $token . '-' . $suffix && $open($id, 'data.bin') === 'attached bytes of rrc-' . $token . '-' . $suffix,
			'files of their own, ' . $token . ': each is sealed, and opens to what arrived', json_encode(array($open($id, 'pic.png'), $open($id, 'data.bin'))));
	}
	check($open($hollow, 'data.bin') === '' && $open($hollow, 'pic.png') === 'picture bytes of rrc-empty-' . $suffix,
		'and the empty attachment opens to nothing, beside the picture that came with it');
	check($open($nothing, 'data.bin') === '' && $open($nothing, 'pic.png') === 'picture bytes of rrc-nothing-' . $suffix, 'and so does one that had a file of its own');
	check($open($never, 'pic.png') === 'picture bytes of rrc-never-' . $suffix, 'the picture beside an attachment that was not there opens too');
} catch (Throwable $harness_e) {
	check(false, 'the suite ran to completion without throwing',
		get_class($harness_e) . ': ' . $harness_e->getMessage() . ' @ ' . $harness_e->getFile() . ':' . $harness_e->getLine());
}
harness_finish();
?>
