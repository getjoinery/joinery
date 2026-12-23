<?php
/**
 * MailboxFortressLevel - moving stored mail onto and off end-to-end
 * (specs/client_custody_mail.md § R8, WP5).
 *
 * The raise. When a mailbox goes to Fortress its level flips at once (new mail
 * seals to the owner's `mail` key), and the mail already stored moves over in
 * the owner's unlock window as deferred work (`mailbox_fortress_raise`):
 * convertRow() takes one message, Private or Standard, and leaves it exactly as
 * a Fortress message arrives:
 *   - every content column in the browser's format under the message DEK, the
 *     DEK sealed to the mail key (a Private row keeps its DEK:
 *     SystemBase::convertRowToClientCustody(); a Standard row gets one);
 *   - every attachment re-stored as shape (a) under that DEK, the File named
 *     by message and part and typed octet-stream, the ima_ name, type and
 *     Content-ID blank, and the real ones in the sealed manifest;
 *   - search text, snippet and manifest sealed beside it;
 *   - no raw message kept.
 * Rows not yet moved read through the server window as before.
 *
 * The record of each send from a mailbox raised straight from Standard goes
 * with it: who the message went to is sealed to the owner's server key, as on
 * every attempt a sealing mailbox records (MailboxSendAttempt).
 *
 * The lowering. The owner's browser moves each message's DEK to the server's
 * key (JoinerySealed.changeCustody, VaultCustodyChange); the row keeps its
 * browser-format fields, which the window opens. What the browser cannot do
 * is put the attachment names back on the ima_ rows, since that needs the
 * manifest opened: settleLowered() does it in the window as deferred work
 * (`mailbox_fortress_lowered`), clears the Fortress-only columns (the manifest
 * is the marker that the row is not settled yet), and queues the row for the
 * server search index.
 *
 * Both run only as the vault's deferred work (VaultDeferredWork), which the
 * vault client drives on every page while the window is open; the receipt and
 * the mailbox banner only count (mailbox/fortress_backlog).
 *
 * @version 1.15 - a message whose move failed can be kept as it is by its owner (keepAsItIs()): the move is finished
 *                without it
 * @version 1.14 - what a stopped lowering left open is settled before a message moves (B573); a part is recorded with its
 *                decoded length (B568)
 * @version 1.13 - fileIsGone()
 * @version 1.12 - a raw copy that may be cut short keeps its message waiting: it is neither read for the
 *                attachments nor deleted (B499)
 * @version 1.11 - a part kept in a source mailbox that does not answer keeps its message waiting too (B485)
 * @version 1.10 - a part or a raw copy that is only out of reach keeps its message waiting (it was dropped); the old
 *                files go in the move's own transaction; a raw copy that will not go keeps its message in the
 *                backlog until it does (backlogWhere()'s $raw_left)
 * @version 1.9 - a raise straight from Standard also seals the send attempts recorded before it (attemptCandidates())
 * @version 1.8 - text cut to a length is cut between characters, never inside one
 * @version 1.7 - loweringChanges(): which mailboxes the lowering backlog belongs to and the level each is at now
 * @version 1.6 - the backlog reads only the user's Fortress mailboxes, found first in the alias and domain
 *                tables: with none, no message is read (the heartbeat asks on every beat); the settle
 *                backlog reads by the model's manifest index
 * @version 1.5 - attachment rows are marked ima_inline_by_body: decided by the body they were written with (B5)
 * @version 1.4 - the plugin's file origin tag is its own constant, declared in plugin.json "fileSources"
 * @version 1.3 - a raw reset to inline forgets its file store and key; the stored raw is deleted by its descriptor
 * @version 1.2 - both drains are ProtectionLevelChange::convergeBatch() passes; the byte budget is the platform's
 * @version 1.1 - the lowering count leaves out relay-sealed rows still waiting to be parsed (B45)
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/attachment_retrieval.php'));

class MailboxFortressLevel {

	/** Rows a raise pass takes at most (bytes: ProtectionLevelChange::BYTE_BUDGET). */
	const RAISE_MAX_ROWS = 100;

	/** Rows a settle pass takes at most. */
	const SETTLE_MAX_ROWS = 200;

	/** How long a raise passes by a row whose move failed before trying it again. */
	const RAISE_RETRY_SECONDS = 3600;

	/**
	 * iem_fortress_move_attempt_time of a message its owner keeps as it is
	 * (keepAsItIs()): never tried again, and no part of the backlog. The last
	 * day there is, not 'infinity', which PHP cannot read as a time.
	 */
	const KEPT = '9999-12-31 00:00:00';

	/** The most messages whose move failed that the receipt lists at once. */
	const NOT_MOVED_SHOWN = 50;

	/**
	 * $user_id's messages on a Fortress mailbox not yet sealed to the mail key:
	 * theirs by a grant on the mailbox, or, for mail kept for no mailbox, by
	 * owning the domain. Soft-deleted rows count (a deleted message is
	 * restorable). A relay row still waiting to be parsed does not: parsing
	 * seals it to the mail key. $domain_id narrows to one domain.
	 *
	 * $ready narrows to the rows a pass can take now: not sealed to someone
	 * else's server key (a mailbox that changed hands keeps its old rows on the
	 * old owner's key; only that owner's window opens them), and not failed
	 * within RAISE_RETRY_SECONDS. What is left over is what the receipt reports
	 * as not moved.
	 *
	 * $raw_left asks instead for the rows already on the mail key whose raw copy
	 * would not go: what is left of the move is to remove it.
	 *
	 * A message its owner keeps as it is (KEPT) waits for nothing, so it is in
	 * none of these; $kept asks for those instead.
	 *
	 * Null when $user_id has no Fortress mailbox (fortressScopeSql()): there is
	 * no backlog, and the message table is not read to learn it.
	 */
	private static function backlogWhere(int $user_id, int $domain_id, bool $ready = false, bool $raw_left = false,
			bool $kept = false): ?string {
		$scope = self::fortressScopeSql($user_id, $domain_id);
		if ($scope === null) {
			return null;
		}
		return "FROM iem_inbound_email_messages m
			LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
			JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id
			WHERE " . $scope . "
			  AND " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " = '" . InboundEmailDomain::LEVEL_FORTRESS . "'
			  AND m.iem_pending_parse = false
			  AND m.iem_fortress_move_attempt_time IS " . ($kept ? 'NOT ' : '') . "DISTINCT FROM '" . self::KEPT . "'
			  AND " . ($raw_left
				? InboundEmailMessage::mailKeySql('m.iem_sealed_key') . " AND m.iem_raw_storage_driver IN ('local', 'cloud')"
				: '(m.iem_sealed_key IS NULL OR NOT ' . InboundEmailMessage::mailKeySql('m.iem_sealed_key') . ')') . "
			  AND (m.iem_iea_inbound_email_alias_id IN
			         (SELECT ieg_iea_inbound_email_alias_id FROM ieg_inbound_email_mailbox_grants WHERE ieg_usr_user_id = :uid)
			       OR (m.iem_iea_inbound_email_alias_id IS NULL AND d.ied_owner_usr_user_id = :uid))"
			. ($ready ? "
			  AND (m.iem_sealed_key IS NULL OR m.iem_sealed_owner_user_id = :uid)
			  AND (m.iem_fortress_move_attempt_time IS NULL
			       OR m.iem_fortress_move_attempt_time < NOW() AT TIME ZONE 'UTC' - INTERVAL '" . self::RAISE_RETRY_SECONDS . " seconds')" : '')
			. ($domain_id > 0 ? ' AND m.iem_ied_inbound_email_domain_id = ' . intval($domain_id) : '');
	}

	/**
	 * Where $user_id's Fortress mail can be, as a condition on the message
	 * row: the Fortress mailboxes granted to them, and the Fortress domains
	 * they own (for mail kept for no mailbox). Read from the alias and domain
	 * tables, a few rows each, so the message query reads only those mailboxes'
	 * rows (by the index the model declares for this backlog) and a user with
	 * none never reads the message table at all. A mailbox's level here falls
	 * back to its own domain's; backlogWhere() still applies the full level
	 * test against the message's domain, which is the same domain (a message
	 * takes its mailbox's). Null when there is nowhere.
	 */
	private static function fortressScopeSql(int $user_id, int $domain_id): ?string {
		if ($user_id <= 0) {
			return null;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$fortress = InboundEmailAlias::effectiveLevelSql('a', 'd') . " = '" . InboundEmailDomain::LEVEL_FORTRESS . "'";
		$one_domain = $domain_id > 0 ? ' AND d.ied_inbound_email_domain_id = ' . intval($domain_id) : '';

		$alias_ids = self::fortressAliasIds($user_id, $domain_id);

		// No mailbox: the level is the domain's alone, which is what the level
		// expression gives for an alias that is not there.
		$stmt = $db->prepare('SELECT d.ied_inbound_email_domain_id FROM ied_inbound_email_domains d
			LEFT JOIN iea_inbound_email_aliases a ON false
			WHERE ' . $fortress . ' AND d.ied_owner_usr_user_id = :uid' . $one_domain);
		$stmt->execute(array(':uid' => $user_id));
		$domain_ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

		$where = array();
		if ($alias_ids) {
			$where[] = 'm.iem_iea_inbound_email_alias_id IN (' . implode(',', $alias_ids) . ')';
		}
		if ($domain_ids) {
			$where[] = '(m.iem_iea_inbound_email_alias_id IS NULL AND m.iem_ied_inbound_email_domain_id IN ('
				. implode(',', $domain_ids) . '))';
		}
		return $where ? '(' . implode(' OR ', $where) . ')' : null;
	}

	/** The Fortress mailboxes granted to $user_id, on one domain or ($domain_id 0) all. */
	private static function fortressAliasIds(int $user_id, int $domain_id = 0): array {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT a.iea_inbound_email_alias_id FROM iea_inbound_email_aliases a
			JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
			WHERE ' . InboundEmailAlias::effectiveLevelSql('a', 'd') . " = '" . InboundEmailDomain::LEVEL_FORTRESS . "'
			  AND a.iea_inbound_email_alias_id IN
			      (SELECT ieg_iea_inbound_email_alias_id FROM ieg_inbound_email_mailbox_grants WHERE ieg_usr_user_id = :uid)"
			. ($domain_id > 0 ? ' AND d.ied_inbound_email_domain_id = ' . intval($domain_id) : ''));
		$stmt->execute(array(':uid' => $user_id));
		return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	/**
	 * The send attempts on $user_id's Fortress mailboxes that name people in the
	 * clear: recorded while the mailbox was Standard. Only of a mailbox granted
	 * to nobody else, which is one with an owner to seal to.
	 */
	public static function attemptCandidates(int $user_id, int $limit): array {
		$alias_ids = self::fortressAliasIds($user_id);
		if (!$alias_ids) {
			return array();
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT t.mst_mailbox_send_attempt_id, t.mst_iea_inbound_email_alias_id
			FROM mst_mailbox_send_attempts t
			WHERE t.mst_iea_inbound_email_alias_id IN (' . implode(',', $alias_ids) . ')
			  AND NOT EXISTS (SELECT 1 FROM ieg_inbound_email_mailbox_grants g
			      WHERE g.ieg_iea_inbound_email_alias_id = t.mst_iea_inbound_email_alias_id AND g.ieg_usr_user_id <> :uid)
			  AND ' . MailboxSendAttempt::unsealedSql('t') . '
			ORDER BY t.mst_mailbox_send_attempt_id LIMIT ' . intval($limit));
		$stmt->execute(array(':uid' => $user_id));
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * How many of $user_id's messages are still waiting to move to their device
	 * key; with $ready, only those a pass can take now (backlogWhere()).
	 */
	public static function backlogCount(int $user_id, int $domain_id = 0, bool $ready = false): int {
		$count = 0;
		foreach (array(false, true) as $raw_left) {
			$where = self::backlogWhere($user_id, $domain_id, $ready, $raw_left);
			if ($where === null) {
				return 0;
			}
			$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT COUNT(*) ' . $where);
			$stmt->execute(array(':uid' => $user_id));
			$count += intval($stmt->fetchColumn());
		}
		return $count;
	}

	/**
	 * SQL: a message row, `$m`, that a move to Fortress did not take. Its
	 * mailbox (`$a`) and domain (`$d`) give the level. $kept: one its owner keeps
	 * as it is; otherwise one whose move failed and is tried again.
	 */
	public static function notMovedSql(string $m, string $a, string $d, bool $kept): string {
		return "({$m}.iem_fortress_move_attempt_time IS NOT NULL
			AND {$m}.iem_fortress_move_attempt_time " . ($kept ? '=' : '<>') . " '" . self::KEPT . "'
			AND {$m}.iem_pending_parse = false
			AND ({$m}.iem_sealed_key IS NULL OR NOT " . InboundEmailMessage::mailKeySql("{$m}.iem_sealed_key") . ")
			AND " . InboundEmailAlias::effectiveLevelSql($a, $d) . " = '" . InboundEmailDomain::LEVEL_FORTRESS . "')";
	}

	/** $user_id's messages whose move failed, newest first: message id => domain id. */
	public static function notMovedIds(int $user_id, int $domain_id = 0, int $limit = self::NOT_MOVED_SHOWN): array {
		$where = self::backlogWhere($user_id, $domain_id);
		if ($where === null) {
			return array();
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT m.iem_inbound_email_message_id, m.iem_ied_inbound_email_domain_id ' . $where
			. ' AND m.iem_fortress_move_attempt_time IS NOT NULL
			ORDER BY m.iem_received_time DESC, m.iem_inbound_email_message_id DESC LIMIT ' . intval($limit));
		$stmt->execute(array(':uid' => $user_id));
		return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
	}

	/**
	 * Those messages on $domain_id, as the receipt lists them: [{id, received
	 * (local time), in_trash, sealed, sender, subject}]. sender and subject are
	 * null where they cannot be shown now (a Private message with the vault
	 * locked, or one that does not open).
	 */
	public static function notMoved(int $user_id, int $domain_id): array {
		$out = array();
		foreach (array_keys(self::notMovedIds($user_id, $domain_id)) as $id) {
			$msg = new InboundEmailMessage($id, TRUE);
			$shown = array('sender' => null, 'subject' => null);
			try {
				$shown = array('sender' => (string)$msg->get('iem_sender'), 'subject' => (string)$msg->get('iem_subject'));
			} catch (\Throwable $e) {
				// Locked, or damaged: its date is what there is to show.
			}
			$out[] = $shown + array('id' => $id,
				'received' => (string)$msg->get_local('iem_received_time'), 'in_trash' => (bool)$msg->get('iem_delete_time'),
				'sealed' => $msg->rowIsSealed());
		}
		return $out;
	}

	/** How many of $user_id's messages on $domain_id they keep as they are. */
	public static function keptCount(int $user_id, int $domain_id): int {
		$where = self::backlogWhere($user_id, $domain_id, false, false, true);
		if ($where === null) {
			return 0;
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT COUNT(*) ' . $where);
		$stmt->execute(array(':uid' => $user_id));
		return intval($stmt->fetchColumn());
	}

	/**
	 * Keep one of $user_id's messages at the level it is stored at: the move to
	 * Fortress failed for it, and is finished without it. False when it is not
	 * such a message (it moved after all, or is gone). The caller has asked for
	 * what a change of the domain's level asks for. Undone by forgetKept().
	 */
	public static function keepAsItIs(int $user_id, int $domain_id, int $message_id): bool {
		$where = self::backlogWhere($user_id, $domain_id);
		if ($where === null) {
			return false;
		}
		// One statement: a pass that moves the message meanwhile clears the time, and nothing is marked.
		$stmt = DbConnector::get_instance()->get_db_link()->prepare("UPDATE iem_inbound_email_messages
			SET iem_fortress_move_attempt_time = '" . self::KEPT . "'
			WHERE iem_inbound_email_message_id = :id AND iem_fortress_move_attempt_time IS NOT NULL
			  AND iem_inbound_email_message_id IN (SELECT m.iem_inbound_email_message_id " . $where . ')');
		$stmt->execute(array(':id' => $message_id, ':uid' => $user_id));
		return $stmt->rowCount() > 0;
	}

	/** $domain_id leaves Fortress: what was kept as it is was kept from that move, and a later one tries it again. */
	public static function forgetKept(int $domain_id): void {
		DbConnector::get_instance()->get_db_link()->prepare("UPDATE iem_inbound_email_messages SET iem_fortress_move_attempt_time = NULL
			WHERE iem_ied_inbound_email_domain_id = ? AND iem_fortress_move_attempt_time = '" . self::KEPT . "'")->execute(array($domain_id));
	}

	/** The deferred-work predicate: an indexed probe of the messages, then of the send attempts. */
	public static function hasRaiseWork(int $user_id): bool {
		return self::raiseCandidates($user_id, 1) || self::attemptCandidates($user_id, 1);
	}

	/**
	 * Move $user_id's waiting messages to their mail key until $deadline, at
	 * most RAISE_MAX_ROWS rows or the platform's byte budget of attachments —
	 * one ProtectionLevelChange::convergeBatch() pass (MailboxFortressRaise).
	 * Each row commits on its own, so a pass cut short loses nothing and the
	 * search index's catch-up (iem_search_written_time) sees each row as it
	 * lands. A row that fails is logged and stamped
	 * (iem_fortress_move_attempt_time), so passes take the rows behind it until
	 * RAISE_RETRY_SECONDS have gone by.
	 */
	public static function drainRaise(int $user_id, VaultKey $key, float $deadline): int {
		$vault = InboundEmailMessage::loadSealVault($user_id, InboundEmailMessage::SEAL_SCOPE_FORTRESS);
		if ($vault === null) {
			return 0;   // no mail key: nothing can move (the level change refuses to create this state)
		}
		return ProtectionLevelChange::convergeBatch(new MailboxFortressRaise($user_id, $key, $vault), null, $deadline)['converted'];
	}

	/** The raise's pending rows: those a pass can take now (backlogWhere(ready)), the messages to move first. */
	public static function raiseCandidates(int $user_id, int $limit): array {
		$ids = array();
		foreach (array(false, true) as $raw_left) {
			$where = count($ids) < $limit ? self::backlogWhere($user_id, 0, true, $raw_left) : null;
			if ($where === null) {
				break;
			}
			$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT m.iem_inbound_email_message_id '
				. $where . ' ORDER BY m.iem_inbound_email_message_id LIMIT ' . intval($limit - count($ids)));
			$stmt->execute(array(':uid' => $user_id));
			$ids = array_merge($ids, $stmt->fetchAll(PDO::FETCH_COLUMN));
		}
		return $ids;
	}

	/**
	 * Move one message to $mail_vault's key (see the class comment). Returns
	 * the attachment bytes it read, or null when there was nothing to do (the
	 * row is gone, already on the mail key, or waiting to be parsed). A part
	 * whose bytes are no longer anywhere to be had stays listed, without a
	 * file, as the reader already shows such a part; one that is only out of
	 * reach is a failure, since moving the row lets go of it, and so is a raw
	 * copy that may be cut short (InboundEmailRouter::rawFallsShort()). Throws
	 * VaultLockedException when the window closed, anything else on failure,
	 * leaving the row as it was.
	 *
	 * The stored raw copy goes last, after the move is committed. One that will
	 * not go is a failure too: the row goes on naming it, on the mail key, and
	 * stays in the backlog until a pass removes it.
	 */
	public static function convertRow(int $message_id, VaultKey $key, UserEncryptionVault $mail_vault): ?int {
		$msg = new InboundEmailMessage($message_id, TRUE);
		if (!$msg->key || $msg->get('iem_pending_parse')) {
			return null;
		}
		$raw_stored = in_array((string)$msg->get('iem_raw_storage_driver'), array('local', 'cloud'), true);
		if (InboundEmailMessage::isBrowserSealed($msg)) {
			if (!$raw_stored) {
				return null;
			}
			(new InboundEmailRouter())->destroyRawAfterBackfill($message_id);
			InboundEmailMessage::updateColumns($message_id, array('iem_fortress_move_attempt_time' => null));
			return 0;
		}
		if ((string)$mail_vault->get('uev_scope') !== InboundEmailMessage::SEAL_SCOPE_FORTRESS) {
			throw new RuntimeException('A message moves to the mail vault only.');
		}
		// What a stopped lowering left open is settled first, a copy no row names included.
		if ($msg->rowIsSealed() && InboundEmailMessage::settleStoppedLowering($msg)) {
			$raw_stored = in_array((string)$msg->get('iem_raw_storage_driver'), array('local', 'cloud'), true);
		}
		$sealed = $msg->rowIsSealed();
		$crypto = new VaultCrypto();

		// 1. The content, opened in the window (a Standard row holds it plainly).
		// Read from the table: the model's get() opens through the session's
		// window, and this opens with the key it was handed.
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT iem_sealed_key, iem_sender, iem_subject, iem_body_plain, iem_body_html, iem_attachment_manifest
			FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$q->execute(array($message_id));
		$stored = $q->fetch(PDO::FETCH_ASSOC);
		$dek_old = $sealed ? $crypto->openItemDek((string)$stored['iem_sealed_key'], $key) : null;
		$open = function (string $col) use ($stored, $sealed, $crypto, $dek_old, $message_id): string {
			$value = (string)($stored[$col] ?? '');
			return ($sealed && $value !== '')
				? $crypto->openField($value, $dek_old, InboundEmailMessage::sealAd($message_id, $col)) : $value;
		};
		$content = array('sender' => $open('iem_sender'), 'subject' => $open('iem_subject'),
			'body_plain' => $open('iem_body_plain'), 'body_html' => $open('iem_body_html'));
		// A row moved off end-to-end and back before its names were put back
		// still has them only in its manifest.
		$named = array();
		$old_manifest = json_decode($open('iem_attachment_manifest'), true);
		foreach (is_array($old_manifest) ? $old_manifest : array() as $entry) {
			$named[intval($entry['id'] ?? 0)] = $entry;
		}

		// 2. Every part's bytes, from wherever they are kept: a File in either
		// sealed shape, or the stored raw.
		$parts = array();
		$read = 0;
		$atts = new MultiInboundMessageAttachment(array('message_id' => $message_id));
		$in_raw = false;
		foreach ($atts as $att) {
			$in_raw = $in_raw || intval($att->get('ima_fil_file_id')) <= 0;
		}
		// Read once, for the parts that are only in it. A stored raw with no
		// manifest rows (their write failed at arrival) still holds its parts.
		$raw = null;
		if ((string)$msg->get('iem_raw_storage_driver') !== 'remote' && ($in_raw || !count($atts))) {
			$raw = $msg->getRawMessage();
			if ($raw === null && $raw_stored && !RawMessageStore::isGone(RawMessageStore::descriptorOf($msg))) {
				throw new RuntimeException('the raw copy of message ' . $message_id . ' cannot be read, and its attachments may be in it');
			}
			$short = (string)$raw !== '' ? (new InboundEmailRouter())->rawFallsShort($msg, $raw) : null;
			if ($short !== null) {
				throw new RuntimeException('the raw copy of message ' . $message_id . ' may be cut short: ' . $short);
			}
		}
		$raw_parsed = ($raw !== null && $raw !== '' && $in_raw) ? MimeParse::parseMessage($raw) : null;
		foreach ($atts as $att) {
			if ($raw_parsed !== null && intval($att->get('ima_fil_file_id')) <= 0) {
				$part = $raw_parsed->getPart((string)$att->get('ima_mime_part'));
				$bytes = $part !== null ? (string)$part->getContents() : null;
			} else {
				$bytes = self::partBytes($att, $msg);
			}
			$read += $bytes === null ? 0 : strlen($bytes);
			$was = $named[intval($att->key)] ?? array();
			$parts[] = array('att' => $att, 'bytes' => $bytes,
				'filename' => (string)$att->get('ima_filename') !== '' ? (string)$att->get('ima_filename') : (string)($was['filename'] ?? ''),
				'content_type' => (string)$att->get('ima_content_type') !== '' ? (string)$att->get('ima_content_type') : (string)($was['content_type'] ?? ''),
				'content_id' => (string)$att->get('ima_content_id') !== '' ? (string)$att->get('ima_content_id') : (string)($was['content_id'] ?? ''));
		}
		// The parts of a raw with no manifest rows get rows here, since the raw goes.
		$raw_parts = array();
		if (!$parts && $raw !== null && $raw !== '') {
			foreach ((new InboundEmailRouter())->enumerateNonTextParts($raw) as $part) {
				$cid = (string)$part->getContentId();
				$disp = $part->getDisposition();
				$bytes = (string)$part->getContents();
				$read += strlen($bytes);
				$raw_parts[] = array('bytes' => $bytes, 'mime_part' => substr((string)$part->getMimeId(), 0, 40),
					'filename' => $part->getName() ? mb_substr((string)$part->getName(), 0, 500) : '',
					'content_type' => substr((string)$part->getType() ?: 'application/octet-stream', 0, 255),
					'content_id' => $cid !== '' ? substr(trim($cid, '<>'), 0, 255) : '',
					'inline' => ($disp === 'inline') || ($cid !== '' && $disp !== 'attachment'));
			}
		}

		$owner_id = intval($mail_vault->get('uev_usr_user_id'));
		$old_files = array();
		$new_files = array();
		$manifest = array();
		$db->beginTransaction();
		try {
			// Nothing may have moved the row since it was read: the lock holds
			// off anyone else until this commits, and a changed key means someone
			// did, so this pass leaves it (its part reads may predate that).
			$lock = $db->prepare('SELECT iem_sealed_key FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ? FOR UPDATE');
			$lock->execute(array($message_id));
			if ((string)$lock->fetchColumn() !== (string)$stored['iem_sealed_key']) {
				$db->rollBack();
				return null;
			}
			// 3. The row: same DEK for a Private row, a fresh one for a Standard row.
			$dek = $sealed
				? InboundEmailMessage::convertRowToClientCustody($message_id, $key, $mail_vault)
				: InboundEmailMessage::sealExistingRow($msg, $mail_vault);

			// 4. The parts, as shape (a) under that DEK, named by message and part.
			$update = $db->prepare("UPDATE ima_inbound_message_attachments
				SET ima_filename = '', ima_content_type = '', ima_content_id = '', ima_fil_file_id = ?, ima_is_sealed = ?, ima_size_bytes = ?
				WHERE ima_inbound_message_attachment_id = ?");
			foreach ($parts as $p) {
				$att = $p['att'];
				$mime_part = (string)$att->get('ima_mime_part');
				$file_id = null;
				if ($p['bytes'] !== null) {
					$file = File::createFromBytes(
						InboundEmailMessage::sealAttachmentBytes($p['bytes'], $dek, $message_id, $mime_part, true),
						InboundEmailMessage::fortressAttachmentName($message_id, $mime_part),
						InboundEmailMessage::FORTRESS_FILE_TYPE, $owner_id,
						array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE));
					$file->set('fil_type', InboundEmailMessage::FORTRESS_FILE_TYPE);
					$file->save();
					$new_files[] = $file;
					$file_id = intval($file->key);
				}
				if (intval($att->get('ima_fil_file_id')) > 0) {
					$old_files[] = intval($att->get('ima_fil_file_id'));
					// One in the trash stays there, and can still be taken out.
					$binned = (new File(intval($att->get('ima_fil_file_id')), TRUE))->get('fil_delete_time');
					if ($binned && $file_id !== null) {
						File::updateColumns($file_id, array('fil_delete_time' => $binned));
					}
				}
				// The decoded length, now that the bytes are here: an IMAP source gave the encoded one.
				$size = $p['bytes'] !== null ? strlen($p['bytes']) : intval($att->get('ima_size_bytes'));
				$update->execute(array($file_id, $file_id !== null ? 'true' : 'false', $size, intval($att->key)));
				$manifest[] = InboundEmailMessage::manifestEntry(intval($att->key), $p['filename'],
					$p['content_type'] ?: 'application/octet-stream', $p['content_id'],
					$mime_part, (bool)$att->get('ima_is_inline'), $size);
			}
			foreach ($raw_parts as $p) {
				$file = File::createFromBytes(
					InboundEmailMessage::sealAttachmentBytes($p['bytes'], $dek, $message_id, $p['mime_part'], true),
					InboundEmailMessage::fortressAttachmentName($message_id, $p['mime_part']),
					InboundEmailMessage::FORTRESS_FILE_TYPE, $owner_id,
					array('fil_private' => true, 'fil_source' => AttachmentByteCustody::FILE_SOURCE));
				$file->set('fil_type', InboundEmailMessage::FORTRESS_FILE_TYPE);
				$file->save();
				$new_files[] = $file;
				$att = InboundMessageAttachment::CreateEntry(array(
					'ima_iem_inbound_email_message_id' => $message_id,
					'ima_filename' => '', 'ima_content_type' => '', 'ima_content_id' => '',
					'ima_size_bytes' => strlen($p['bytes']), 'ima_mime_part' => $p['mime_part'], 'ima_encoding' => '',
					'ima_is_inline' => $p['inline'], 'ima_fil_file_id' => intval($file->key), 'ima_is_sealed' => true,
					'ima_inline_by_body' => true, // a Fortress body is decided again where it is opened
				));
				$manifest[] = InboundEmailMessage::manifestEntry(intval($att->key), $p['filename'], $p['content_type'],
					$p['content_id'], $p['mime_part'], $p['inline'], strlen($p['bytes']));
			}

			// 5. What the server derives from plaintext, sealed beside it; no raw
			// kept. A stored one is still named, until it is gone (below).
			InboundEmailMessage::sealFortressDerived($message_id, $mail_vault, $dek, $content, $manifest);
			$db->prepare("UPDATE iem_inbound_email_messages
				SET iem_raw_message = '', iem_fortress_move_attempt_time = NULL"
				. ($raw_stored ? '' : ", iem_raw_sealed = false, iem_raw_storage_driver = 'inline', iem_raw_storage_key = NULL,
				    iem_raw_bkt_backup_target_id = NULL, iem_raw_remote_key = NULL") . "
				WHERE iem_inbound_email_message_id = ?")->execute(array($message_id));

			// 6. The files the parts had: their rows go with this transaction, their
			// bytes once it is committed. One that will not go takes the move back.
			foreach ($old_files as $fid) {
				$old = new File($fid, TRUE);
				if ($old->key) {
					$old->permanent_delete();
				}
			}
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			foreach ($new_files as $f) {
				try { $f->permanent_delete(); } catch (\Throwable $ignore) {}
			}
			throw $e;
		}

		// The files saw a transaction open and left their bytes to the end of
		// the request; committed here, they can go now.
		FileBlob::flushDeferredReclaims();
		// The server index drops it at its next fold (a Fortress row is never indexed there).
		MailboxIndex::enqueueRefold(intval($msg->get('iem_iea_inbound_email_alias_id')), $message_id);
		if ($raw_stored) {
			(new InboundEmailRouter())->destroyRawAfterBackfill($message_id);
		}
		return $read;
	}

	/**
	 * The bytes of a part kept in a File or at its source mailbox, or null when
	 * they are no longer anywhere to be had. A part that may only be out of reach
	 * (the file store or the source mailbox does not answer, the file's folder is
	 * not there) throws.
	 */
	private static function partBytes(InboundMessageAttachment $att, InboundEmailMessage $msg): ?string {
		$got = mailbox_retrieve_attachment_bytes($att, $msg, true);
		if ($got['ok']) {
			return (string)$got['content'];
		}
		if ($got['locked']) {
			throw new VaultLockedException();
		}
		if (intval($att->get('ima_fil_file_id')) <= 0) {
			if ((string)$msg->get('iem_raw_storage_driver') === 'remote' && !$got['gone']) {
				throw new RuntimeException('attachment ' . intval($att->key) . ' of message ' . intval($msg->key)
					. ' cannot be fetched from its source mailbox');
			}
			return null;
		}
		if (!self::fileIsGone(new File(intval($att->get('ima_fil_file_id')), TRUE))) {
			throw new RuntimeException('attachment ' . intval($att->key) . ' of message ' . intval($msg->key) . ' cannot be read');
		}
		return null;
	}

	/**
	 * Are the bytes of an attachment's file that could not be read certainly
	 * gone, and not only out of reach?
	 */
	public static function fileIsGone(File $file): bool {
		$blob = ($file->key && $file->get('fil_fbb_file_blob_id'))
			? new FileBlob(intval($file->get('fil_fbb_file_blob_id')), TRUE) : null;
		if ($blob === null || !$blob->key) {
			return true;
		}
		if ($blob->get('fbb_storage_driver') === 'cloud') {
			$driver = $blob->cloud_driver();
			return $driver !== null && RawMessageStore::cloudCopyGone($driver, $blob->remote_key_for('original'));
		}
		return RawMessageStore::localCopyGone($blob->filesystem_path('original'));
	}

	// ------------------------------------------------------------ the lowering

	/**
	 * $user_id's messages moved off the mail key whose attachment names are
	 * still only in the sealed manifest: a manifest on a row no longer on the
	 * mail key. (Not the key's frame: a rotation re-seals a lowered row's key
	 * into the server's own format.)
	 */
	private static function loweredWhere(): string {
		return "FROM iem_inbound_email_messages
			WHERE iem_sealed_owner_user_id = ? AND iem_sealed_key IS NOT NULL
			  AND NOT " . InboundEmailMessage::mailKeySql() . "
			  AND iem_attachment_manifest IS NOT NULL AND iem_attachment_manifest <> ''";
	}

	public static function hasSettleWork(int $user_id): bool {
		if ($user_id <= 0) {
			return false;
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT 1 ' . self::loweredWhere() . ' LIMIT 1');
		$stmt->execute(array($user_id));
		return (bool)$stmt->fetchColumn();
	}

	/** Settle $user_id's lowered messages until $deadline (settleLowered()), one converge pass. */
	public static function drainSettle(int $user_id, VaultKey $key, float $deadline): int {
		return ProtectionLevelChange::convergeBatch(new MailboxFortressSettle($user_id, $key), null, $deadline)['converted'];
	}

	/** The settle's pending rows, and how many there are. */
	public static function settleCandidates(int $user_id, int $limit): array {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT iem_inbound_email_message_id '
			. self::loweredWhere() . ' ORDER BY iem_inbound_email_message_id LIMIT ' . intval($limit));
		$stmt->execute(array($user_id));
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	public static function settleCount(int $user_id): int {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare('SELECT COUNT(*) ' . self::loweredWhere());
		$stmt->execute(array($user_id));
		return intval($stmt->fetchColumn());
	}

	/**
	 * Put a lowered message's attachment names, types and Content-IDs back on
	 * its ima_ rows from the sealed manifest, clear the Fortress-only columns
	 * (InboundEmailMessage::FORTRESS_DERIVED), and queue the row for the server
	 * search index. The Files keep their neutral names: the reader and the
	 * download take the ima_ row's. The writes happen only if the row still has
	 * the key the manifest was opened with (a raise may have moved it since).
	 */
	public static function settleLowered(int $message_id, VaultKey $key): bool {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT iem_sealed_key, iem_attachment_manifest, iem_iea_inbound_email_alias_id
			FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$row || VaultCrypto::clientCustodyScope((string)$row['iem_sealed_key']) !== null
				|| (string)$row['iem_attachment_manifest'] === '') {
			return false;
		}
		$crypto = new VaultCrypto();
		$dek = $crypto->openItemDek((string)$row['iem_sealed_key'], $key);
		$manifest = json_decode($crypto->openField((string)$row['iem_attachment_manifest'], $dek,
			InboundEmailMessage::sealAd($message_id, 'iem_attachment_manifest')), true);
		$db->beginTransaction();
		try {
			$lock = $db->prepare('SELECT iem_sealed_key FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ? FOR UPDATE');
			$lock->execute(array($message_id));
			if ((string)$lock->fetchColumn() !== (string)$row['iem_sealed_key']) {
				$db->rollBack();
				return false;
			}
			$update = $db->prepare('UPDATE ima_inbound_message_attachments
				SET ima_filename = ?, ima_content_type = ?, ima_content_id = ?
				WHERE ima_inbound_message_attachment_id = ? AND ima_iem_inbound_email_message_id = ?');
			foreach (is_array($manifest) ? $manifest : array() as $entry) {
				$update->execute(array(
					mb_substr((string)($entry['filename'] ?? ''), 0, 500) ?: null,
					substr((string)($entry['content_type'] ?? ''), 0, 255) ?: 'application/octet-stream',
					substr((string)($entry['content_id'] ?? ''), 0, 255) ?: null,
					intval($entry['id'] ?? 0), $message_id));
			}
			$db->prepare('UPDATE iem_inbound_email_messages SET '
				. implode(', ', array_map(function ($c) { return $c . ' = NULL'; }, InboundEmailMessage::FORTRESS_DERIVED))
				. ' WHERE iem_inbound_email_message_id = ?')->execute(array($message_id));
			$db->commit();
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
		MailboxIndex::enqueueRefold(intval($row['iem_iea_inbound_email_alias_id']), $message_id);
		return true;
	}

	/**
	 * How many of $user_id's messages on $domain_id are still sealed to their
	 * mail key after the domain left Fortress: what the lowering banner and
	 * receipt count until the browser has moved them. A relay-sealed message
	 * still waiting to be parsed is not one yet: the browser parses it first
	 * (MailboxFortressParse), and then it counts (B45).
	 */
	public static function loweringBacklogCount(int $user_id, int $domain_id = 0): int {
		if ($user_id <= 0) {
			return 0;
		}
		$stmt = DbConnector::get_instance()->get_db_link()->prepare("SELECT COUNT(*)
			FROM iem_inbound_email_messages m
			LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
			JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id
			WHERE " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " <> '" . InboundEmailDomain::LEVEL_FORTRESS . "'
			  AND m.iem_sealed_owner_user_id = ? AND " . InboundEmailMessage::mailKeySql('m.iem_sealed_key') . "
			  AND m.iem_pending_parse = false"
			. ($domain_id > 0 ? ' AND m.iem_ied_inbound_email_domain_id = ' . intval($domain_id) : ''));
		$stmt->execute(array($user_id));
		return intval($stmt->fetchColumn());
	}

	/**
	 * What the lowering backlog is made of, for the question the browser asks
	 * before it moves anything: each mailbox (or domain, for mail kept for no
	 * mailbox) whose messages wait, the level it is at now, and how many.
	 * [{what, level, count}], largest first.
	 */
	public static function loweringChanges(int $user_id, int $domain_id = 0): array {
		if ($user_id <= 0) {
			return array();
		}
		$level = InboundEmailAlias::effectiveLevelSql('a', 'd');
		$stmt = DbConnector::get_instance()->get_db_link()->prepare("SELECT a.iea_alias AS alias, d.ied_domain AS domain,
				" . $level . " AS level, COUNT(*) AS n
			FROM iem_inbound_email_messages m
			LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
			JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id
			WHERE " . $level . " <> '" . InboundEmailDomain::LEVEL_FORTRESS . "'
			  AND m.iem_sealed_owner_user_id = ? AND " . InboundEmailMessage::mailKeySql('m.iem_sealed_key') . "
			  AND m.iem_pending_parse = false"
			. ($domain_id > 0 ? ' AND m.iem_ied_inbound_email_domain_id = ' . intval($domain_id) : '') . "
			GROUP BY 1, 2, 3 ORDER BY n DESC, 2, 1");
		$stmt->execute(array($user_id));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$alias = (string)($r['alias'] ?? '');
			$out[] = array(
				'what'  => $alias !== '' ? $alias . '@' . $r['domain'] : (string)$r['domain'],
				'level' => ucfirst((string)$r['level']),
				'count' => intval($r['n']),
			);
		}
		return $out;
	}
}
/**
 * A Fortress raise's converge: $user_id's messages moving to their device key,
 * in their window (the vault's deferred work drives it).
 */
class MailboxFortressRaise implements ProtectionLevelConvergence {

	private $user_id;
	private $key;
	private $vault;

	public function __construct(int $user_id, VaultKey $key, UserEncryptionVault $mail_vault) {
		$this->user_id = $user_id;
		$this->key = $key;
		$this->vault = $mail_vault;
	}

	/** Message ids, after the send attempts' rows. */
	public function pending(int $limit): array {
		$attempts = MailboxFortressLevel::attemptCandidates($this->user_id, $limit);
		return count($attempts) >= $limit ? $attempts
			: array_merge($attempts, MailboxFortressLevel::raiseCandidates($this->user_id, $limit - count($attempts)));
	}

	/** Rows already on the mail key are not pending; convertRow() re-checks under the row. */
	public function browserSealed($item): bool {
		return false;
	}

	/** A failure is stamped so passes take the rows behind it for a while. */
	public function convertOne($item): ?int {
		if (is_array($item)) {
			$owner_id = InboundEmailMessage::sealOwnerUserId(intval($item['mst_iea_inbound_email_alias_id']), null);
			$server_vault = $owner_id === $this->user_id ? UserEncryptionVault::loadForUser($owner_id) : null;
			return $server_vault !== null
				&& MailboxSendAttempt::sealExisting(intval($item['mst_mailbox_send_attempt_id']), $server_vault) ? 0 : null;
		}
		try {
			return MailboxFortressLevel::convertRow(intval($item), $this->key, $this->vault);
		} catch (VaultLockedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			InboundEmailMessage::updateColumns(intval($item), array('iem_fortress_move_attempt_time' => gmdate('Y-m-d H:i:s')));
			throw $e;
		}
	}

	public function remaining(): int {
		return MailboxFortressLevel::backlogCount($this->user_id, 0, true);
	}

	public function budget(): array {
		return array('rows' => MailboxFortressLevel::RAISE_MAX_ROWS);
	}
}

/**
 * A Fortress lowering's server half: once the owner's browser has moved a
 * message back to the server key, its attachment names return and it joins
 * the server index (MailboxFortressLevel::settleLowered()).
 */
class MailboxFortressSettle implements ProtectionLevelConvergence {

	private $user_id;
	private $key;

	public function __construct(int $user_id, VaultKey $key) {
		$this->user_id = $user_id;
		$this->key = $key;
	}

	public function pending(int $limit): array {
		return MailboxFortressLevel::settleCandidates($this->user_id, $limit);
	}

	/** loweredWhere() takes only rows back on the server key; settleLowered() re-checks. */
	public function browserSealed($item): bool {
		return false;
	}

	public function convertOne($item): ?int {
		return MailboxFortressLevel::settleLowered(intval($item), $this->key) ? 0 : null;
	}

	public function remaining(): int {
		return MailboxFortressLevel::settleCount($this->user_id);
	}

	public function budget(): array {
		return array('rows' => MailboxFortressLevel::SETTLE_MAX_ROWS);
	}
}
?>
