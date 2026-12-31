<?php
/**
 * ImapSyncer - the two-way sync engine (sibling of ImapIngestor, sharing the open
 * connection). Reconciles flags, custom-label membership, and deletion between the
 * source mailbox and Joinery's iem_ rows + ilm_ label memberships.
 *
 * One cycle per feed, driven by the poller on the already-open connection, in the
 * order Pull → Ingest → Push (ImapIngestor does the Ingest in between). Pull and
 * Ingest run in Read-only and Two-way; Push runs only in Two-way.
 *
 *   - Flags (read/star) are a scalar three-way merge (§7.1): a row is dirty iff
 *     iem_local_state_modified > iem_synced_state_time. Pull applies remote flags
 *     to clean rows and skips dirty ones (local-wins); Push STOREs dirty rows.
 *   - Custom-label membership is a single ilm_ row carrying both the truth
 *     (ilm_present_local) and the IMAP shadow (ilm_present_base + the binding folder's
 *     UID). An element is dirty iff present_local <> present_base — a column predicate a
 *     partial index covers, so Push scans O(dirty). Adds push as COPY (non-exclusive) /
 *     MOVE (exclusive); removes as STORE \Deleted + EXPUNGE; the divergent-move case on
 *     an exclusive feed converges emergently to local-wins over ≤2 cycles.
 *   - Standard state is column-driven, not membership. Read/star are the scalar flag
 *     merge above. Deletion (gated by iia_sync_deletes) is the iem_delete_time column: a
 *     local soft-delete pushes a MOVE/COPY to the feed's Trash folder; a remote Trash
 *     arrival sets iem_delete_time at ingest (§7.5). Archive (iem_is_archived) stays
 *     local. INBOX is the default, not a label, so it is never a membership target.
 *   - Spam is column-driven too: a member's Mark as spam / Not spam
 *     (iem_spam_corrected_time later than iem_spam_synced_time) MOVEs/COPYs the message
 *     into the feed's Junk folder, or MOVEs it from there back to INBOX, so the source's
 *     own filter learns from it and every client agrees. The remote→local direction is
 *     at ingest: a Junk arrival is spam, an INBOX arrival of a spam row is not.
 *
 * IMAP is touched only through the ImapClient seam (§6.2), shared with the ingestor so
 * the whole cycle runs on one connection.
 *
 * See specs/two_way_imap_sync.md and specs/inbound_email_labels.md.
 *
 * @version 2.6 - mail removed at the source is noticed on every server, by comparing UID lists: a
 *                server with QRESYNC (Dovecot) was asked in a way the library never answers
 * @version 2.5 - a read, star or spam change made while the one before it is being pushed is pushed too: the
 *   row is marked sent up to the change that was read, never up to the time the push ended
 * @version 2.4 - pushSpam: a member's spam correction moves the message into or out of the
 *   feed's Junk folder
 * @version 2.3 - specs/implemented/imap_client_hardening.md: every write and every pull match
 *   goes by a UID of the folder's CURRENT generation, re-found by Message-ID when
 *   stale (F2); a short UID answer removes nothing (F10); failed pushes back off
 *   (F11); moved locators carry the destination's UIDVALIDITY (F12); pointer
 *   folders follow messages moved away or mark them source-gone (F15); the
 *   folder-exists check matches exactly (F18); paused folders are skipped (F9)
 * @version 2.2 - pull honours the ingestor's deadline (stops between folders,
 *   reporting the rest as deferred) and laps its time into the ingestor's
 *   ledger; push laps too (specs/mailbox_refresh_budget.md)
 * @version 2.1 - a modseq of 0 is "unknown", never a cursor: pull skips a folder
 *   whose server reports no HIGHESTMODSEQ, and a stored cursor <= 0 re-baselines
 *   instead of reconciling — CHANGEDSINCE 0 is dropped by the client library,
 *   which turns the flag pull into an unbounded full-mailbox FLAGS fetch
 * @version 2.0
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_folders_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_label_members_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ImapClient.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ImapIngestor.php'));

class ImapSyncer {

	const FLAG_SEEN    = '\\Seen';
	const FLAG_FLAGGED = '\\Flagged';

	/** @var InboundImapAccount */
	private $account;
	/** @var ImapIngestor */
	private $ingestor;
	/** @var ImapClient */
	private $client;
	/** @var array folder name => the server's UIDVALIDITY, asked once per cycle. */
	private $uidvalidityCache = array();

	/** Stale label memberships re-found by Message-ID per folder per cycle (F2). */
	const REBIND_PER_CYCLE = 25;
	/** Messages gone from a pointer folder relocated per folder per cycle (F15). */
	const RELOCATE_PER_CYCLE = 25;

	public function __construct(InboundImapAccount $account, ImapIngestor $ingestor) {
		$this->account = $account;
		$this->ingestor = $ingestor;
		$this->client = $ingestor->getClient();
	}

	private function db() {
		return DbConnector::get_instance()->get_db_link();
	}

	// ── Prepare: capabilities + folder discovery ───────────────────────────

	/**
	 * Detect + cache sync capabilities and discover folders (upserting iif_ rows
	 * with roles). Runs before Pull so the tracked-folder set and the CONDSTORE gate
	 * are current.
	 */
	public function prepare(): void {
		$this->ingestor->detectCapabilities();
		$this->ingestor->discoverFolders();
	}

	/** The feed's tracked folders as loaded InboundImapFolder objects. */
	private function trackedFolders(): array {
		$rows = new MultiInboundImapFolder(array(
			'account_id'     => intval($this->account->key),
			'tracked'        => true,
			'pending_create' => false, // not on the server yet — nothing to pull
		), array('iif_inbound_imap_folder_id' => 'ASC'));
		$rows->load();
		$out = array();
		foreach ($rows as $row) {
			$out[] = new InboundImapFolder($row->key, TRUE);
		}
		return $out;
	}

	/** The Trash-role tracked folder, or null (delete target / arrival source). */
	private function trashFolder(): ?InboundImapFolder {
		return $this->roleFolder(InboundImapFolder::ROLE_TRASH);
	}

	/** The feed's folder with $role, tracked or not, or null. */
	private function roleFolder(string $role): ?InboundImapFolder {
		$rows = new MultiInboundImapFolder(array(
			'account_id' => intval($this->account->key),
			'role'       => $role,
		));
		$rows->load();
		return count($rows) ? new InboundImapFolder($rows->get(0)->key, TRUE) : null;
	}

	// ── Pull (Read-only + Two-way) ─────────────────────────────────────────

	/**
	 * Pull remote flag changes and folder vanishes for every tracked folder. Each
	 * folder advances its iif_last_sync_modseq to the pre-pull HIGHESTMODSEQ so a
	 * change made during the pull window is caught next cycle (loop avoidance).
	 */
	public function pull(): array {
		$started = microtime(true);
		$flags = 0; $vanished = 0; $folders = 0; $deferred = 0;
		foreach ($this->trackedFolders() as $folder) {
			if ($this->ingestor->pastDeadline()) {
				// Out of time: the folder's cursor is untouched, so the next
				// cycle reconciles from where this one would have.
				$deferred++;
				continue;
			}
			try {
				$res = $this->pullFolder($folder);
				$flags += $res['flags']; $vanished += $res['vanished']; $folders++;
			} catch (Throwable $e) {
				error_log('ImapSyncer::pull failed for folder ' . $folder->get('iif_name')
					. ' (account ' . $this->account->key . '): ' . $e->getMessage());
			}
		}
		$this->ingestor->lap('pull', microtime(true) - $started);
		return array('folders' => $folders, 'flags' => $flags, 'vanished' => $vanished, 'deferred' => $deferred);
	}

	private function pullFolder(InboundImapFolder $folder): array {
		$name = (string)$folder->get('iif_name');
		if ($folder->isPaused()) {
			return array('flags' => 0, 'vanished' => 0); // the ingest status says why
		}
		$status = $this->client->status($name,
			Horde_Imap_Client::STATUS_UIDVALIDITY | Horde_Imap_Client::STATUS_HIGHESTMODSEQ
			| Horde_Imap_Client::STATUS_UIDNEXT | Horde_Imap_Client::STATUS_MESSAGES);
		$serverUidValidity = intval($status['uidvalidity'] ?? 0);
		$highestModseq = intval($status['highestmodseq'] ?? 0);
		// Numeric range bound (avoids the '*' caveat); asked directly when the
		// server leaves UIDNEXT out (F8).
		$highUid = $this->ingestor->highestUid($this->client, $name, $status);
		$this->uidvalidityCache[$name] = $serverUidValidity;

		// No UIDVALIDITY, or a mismatch (§7.6): UID→row mappings cannot be trusted.
		// Skip pull; ingest reseeds the folder (clearing the modseq cursor) before
		// sync resumes.
		if ($serverUidValidity <= 0 || ($folder->get('iif_uidvalidity') !== null
				&& intval($folder->get('iif_uidvalidity')) !== $serverUidValidity)) {
			return array('flags' => 0, 'vanished' => 0);
		}

		$cursor = intval($folder->get('iif_last_sync_modseq') ?? 0);
		if ($cursor <= 0) {
			// First sync of this folder: establish the baseline, reconcile nothing.
			// A cursor <= 0 is always "not established" — a modseq of 0 means the
			// server reported none (STATUS answers 0 when CONDSTORE is unavailable),
			// and reconciling from it would fetch FLAGS for the entire mailbox:
			// the fetch layer treats CHANGEDSINCE 0 as no CHANGEDSINCE at all.
			if ($highestModseq > 0) {
				$folder->set('iif_last_sync_modseq', $highestModseq);
				$folder->prepare();
				$folder->save();
			}
			// No real modseq from the server → leave the cursor unestablished and
			// sync nothing this cycle rather than sync everything.
			return array('flags' => 0, 'vanished' => 0);
		}

		$flags = $this->reconcileFlags($name, $cursor, $highUid, $serverUidValidity);
		$settled = true;
		if ($folder->isMembership()) {
			$this->rebindStaleMemberships($folder, $serverUidValidity);
			$vanished = $this->reconcileVanished($folder, $highUid, $serverUidValidity,
				intval($status['messages'] ?? -1));
		} else {
			$vanished = 0;
			if ($highestModseq > $cursor && $this->account->supportsQresync()) {
				$settled = $this->relocateVanishedPointers($name, $highUid, $serverUidValidity,
					intval($status['messages'] ?? -1));
			}
		}

		if ($highestModseq > 0 && $settled) {
			// Advance only to a real value: overwriting a good cursor with 0 (a
			// STATUS that failed to report modseq) would un-baseline the folder.
			$folder->set('iif_last_sync_modseq', $highestModseq);
			$folder->prepare();
			$folder->save();
		}

		return array('flags' => $flags, 'vanished' => $vanished);
	}

	/**
	 * Apply remote read/star changes since $cursor to the rows this folder is the
	 * locator of, skipping dirty rows (local-wins, §7.1). Flags are a per-message
	 * scalar reconciled via the iem_ locator; iterating every tracked folder
	 * covers every message (each via its own locator folder).
	 */
	private function reconcileFlags(string $name, int $cursor, int $highUid, int $uidvalidity): int {
		if ($highUid < 1) {
			return 0; // empty folder — nothing to reconcile
		}
		$query = new Horde_Imap_Client_Fetch_Query();
		$query->flags();
		$query->uid();
		// Numeric UID range, not '1:*' — Gmail/Horde mishandle the '*' form (it can
		// return nothing), the same reason the ingest path uses numeric ranges.
		$res = $this->client->fetch($name, $query, array(
			'changedsince' => $cursor,
			'ids'          => new Horde_Imap_Client_Ids('1:' . $highUid),
		));

		$applied = 0;
		foreach ($res as $uid => $data) {
			$uid = intval($uid);
			$flags = array_map('strtolower', (array)$data->getFlags());
			$seen = in_array('\seen', $flags, true);
			$flagged = in_array('\flagged', $flags, true);

			$row = $this->locatorRow($name, $uid, $uidvalidity);
			if ($row === null) {
				continue; // not the locator folder for this message
			}
			if ($this->flagRowDirty($row['local_modified'], $row['synced'])) {
				continue; // local-wins: push will reconcile
			}
			if ((bool)$row['is_read'] !== $seen || (bool)$row['is_starred'] !== $flagged) {
				$this->applyRemoteFlags(intval($row['id']), $seen, $flagged);
				$applied++;
			}
		}
		return $applied;
	}

	/**
	 * Clear membership for messages whose UID left this folder since $cursor
	 * (remote-remove, §7.2/§7.4), skipping dirty elements (push handles them).
	 * Re-points the iem_ locator off a vanished folder.
	 */
	private function reconcileVanished(InboundImapFolder $folder, int $highUid,
			int $uidvalidity, int $messageCount): int {
		$name = (string)$folder->get('iif_name');
		$folderId = intval($folder->key);

		// Known shadow UIDs for this folder, in its current generation only.
		$stmt = $this->db()->prepare(
			'SELECT ilm_imap_uid FROM ilm_inbound_label_members
			 WHERE ilm_iif_inbound_imap_folder_id = ? AND ilm_imap_uid IS NOT NULL
			   AND ilm_imap_uidvalidity = ?');
		$stmt->execute(array($folderId, $uidvalidity));

		$count = 0;
		foreach ($this->goneFrom($name, $highUid, $messageCount, $stmt->fetchAll(PDO::FETCH_COLUMN)) ?? array() as $uid) {
			$row = InboundLabelMember::findByFolderUid($folderId, $uid);
			if ($row === null) {
				continue;
			}
			// A UID from another generation of this folder names some other
			// message now (F2): never act on it.
			if (intval($row->get('ilm_imap_uidvalidity')) !== $uidvalidity) {
				continue;
			}
			$messageId = intval($row->get('ilm_iem_inbound_email_message_id'));
			// Dirty iff the truth (present_local) diverges from the shadow (present_base).
			if ((bool)$row->get('ilm_present_local') !== (bool)$row->get('ilm_present_base')) {
				continue; // local-wins: push will reconcile
			}
			// Apply remote-remove: drop the label entirely (truth + shadow in one row).
			InboundLabelMember::deleteRow(intval($row->key));
			$this->repointLocator($messageId, $name, $uid);
			$count++;
		}
		return $count;
	}

	/**
	 * Which of the UIDs we hold for a folder are no longer in it: our list against
	 * the server's, which works on every server and misses nothing a cycle that
	 * failed left behind. NULL when the server's list cannot be trusted, so that
	 * nothing is taken for removed.
	 *
	 * @param array $known UIDs of the folder's current UIDVALIDITY
	 * @return int[]|null
	 */
	private function goneFrom(string $name, int $highUid, int $messageCount, array $known): ?array {
		// No highest UID: the folder is empty from the start, or could not be read.
		if ($highUid < 1) {
			return null;
		}
		if (!$known) {
			return array();
		}
		$present = array_flip($this->client->uids($name, $highUid));
		// A short answer is not a removal (F10). The server said how many messages
		// the folder holds; a UID list with fewer than that is a truncated or
		// failed response (Yahoo answers "exists" and then returns nothing), and
		// going by it would drop the label from every message it left out.
		if ($messageCount >= 0 && count($present) < $messageCount) {
			error_log('ImapSyncer: ' . $name . ' (account ' . $this->account->key . ') answered '
				. count($present) . ' UIDs for ' . $messageCount . ' messages; removals skipped this cycle');
			return null;
		}
		// With no count to hold it against, an empty list says nothing either.
		if ($messageCount < 0 && !$present) {
			return null;
		}
		$gone = array();
		foreach ($known as $uid) {
			if (!isset($present[intval($uid)])) {
				$gone[] = intval($uid);
			}
		}
		return $gone;
	}

	/**
	 * Re-find, by Message-ID, label memberships whose UID belongs to another
	 * generation of this folder (it was renumbered — F2) or was never learned (a
	 * COPY the server did not number). Found: the shadow takes the current UID.
	 * Not found: the row is stamped with the current generation and no UID, so it
	 * is not searched again every cycle — and is never read as a removal, because
	 * the diff only trusts UIDs of the current generation. Bounded per cycle.
	 */
	private function rebindStaleMemberships(InboundImapFolder $folder, int $uidvalidity): void {
		$name = (string)$folder->get('iif_name');
		$stmt = $this->db()->prepare(
			"SELECT ilm.ilm_inbound_label_member_id AS id, m.iem_message_id_header AS mid
			 FROM ilm_inbound_label_members ilm
			 JOIN iem_inbound_email_messages m ON m.iem_inbound_email_message_id = ilm.ilm_iem_inbound_email_message_id
			 WHERE ilm.ilm_iif_inbound_imap_folder_id = ?
			   AND ilm.ilm_present_base = true
			   AND ilm.ilm_imap_uidvalidity IS DISTINCT FROM ?
			 LIMIT " . self::REBIND_PER_CYCLE);
		$stmt->execute(array(intval($folder->key), $uidvalidity));
		$update = $this->db()->prepare(
			'UPDATE ilm_inbound_label_members SET ilm_imap_uid = ?, ilm_imap_uidvalidity = ?
			 WHERE ilm_inbound_label_member_id = ?');
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$uid = $this->findOneByMessageId($name, (string)$r['mid']);
			$update->execute(array($uid, $uidvalidity, intval($r['id'])));
		}
	}

	/**
	 * A folder that is a message's locator but not a label (INBOX, Sent, Trash): a
	 * message no longer in it was moved or deleted at the source. Find it in
	 * another tracked folder and follow it, or mark it source-gone; the row itself
	 * is kept (F15, Q2).
	 *
	 * Asked only of a server with QRESYNC, and only when the folder changed: such
	 * a server raises the folder's modseq for a removal too (RFC 7162 §3.2.5), so
	 * an unchanged one needs no look. On any other server a stale locator is caught
	 * the first time something is fetched through it (ImapIngestor::locate).
	 *
	 * A Message-ID with a letter outside ASCII cannot be searched for (Horde builds
	 * no such search), so those rows are left out: they could never be settled, and
	 * would take the places of the ones that can.
	 *
	 * @return bool FALSE when more had gone than one cycle takes, or its time was
	 *              up: one message can cost a search in every tracked folder. The caller
	 *              then leaves the folder's cursor where it is, so the next cycle goes on.
	 *              What could not be settled for another reason is found again at the
	 *              folder's next change: the lists are compared whole.
	 */
	private function relocateVanishedPointers(string $name, int $highUid, int $uidvalidity, int $messageCount): bool {
		$held = $this->db()->prepare(
			"SELECT iem_imap_uid FROM iem_inbound_email_messages
			 WHERE iem_iia_inbound_imap_account_id = ? AND iem_imap_folder = ? AND iem_imap_uidvalidity = ?
			   AND iem_imap_uid IS NOT NULL AND iem_source_gone_time IS NULL
			   AND COALESCE(iem_message_id_header, '') <> '' AND iem_message_id_header !~ '[^[:ascii:]]'");
		$held->execute(array(intval($this->account->key), $name, $uidvalidity));
		$gone = $this->goneFrom($name, $highUid, $messageCount, $held->fetchAll(PDO::FETCH_COLUMN));
		if (!$gone) {
			return true;
		}
		$now = array_slice(array_values(array_unique($gone)), 0, self::RELOCATE_PER_CYCLE);
		$stmt = $this->db()->prepare(
			'SELECT iem_imap_uid AS uid, iem_message_id_header AS mid FROM iem_inbound_email_messages
			 WHERE iem_iia_inbound_imap_account_id = ? AND iem_imap_folder = ? AND iem_imap_uidvalidity = ?
			   AND iem_imap_uid IN (' . implode(',', array_fill(0, count($now), '?')) . ')');
		$stmt->execute(array_merge(array(intval($this->account->key), $name, $uidvalidity), $now));
		$settled = 0;
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			if ($this->ingestor->pastDeadline()) {
				return false;
			}
			try {
				$this->ingestor->relocateOrMarkGone($name, intval($r['uid']), (string)$r['mid']);
				$settled++;
			} catch (Throwable $e) {
				error_log('ImapSyncer: relocating uid ' . intval($r['uid']) . ' of ' . $name . ' failed: ' . $e->getMessage());
			}
		}
		return count($gone) <= count($now) || $settled === 0;
	}

	// ── Push (Two-way only) ────────────────────────────────────────────────

	/**
	 * Push every dirty flag row and dirty membership element to the source, bounded
	 * by $maxPerRun. On confirmed write the shadow advances to match local,
	 * clearing dirty; loop avoidance then makes the re-read a value-equal no-op.
	 */
	public function push(int $maxPerRun): array {
		$started = microtime(true);
		$created = $this->createPendingFolders();
		$flags = $this->pushFlags($maxPerRun);
		$membership = $this->pushMembership($maxPerRun);
		$trashed = $this->pushTrash($maxPerRun);
		$spam = $this->pushSpam($maxPerRun);
		$this->ingestor->lap('push', microtime(true) - $started);
		return array('created' => $created, 'flags' => $flags, 'membership' => $membership,
			'trashed' => $trashed, 'spam' => $spam);
	}

	/**
	 * Materialize folders created in Joinery that don't exist on the source yet:
	 * issue the IMAP CREATE, then clear the pending flag so membership push can COPY
	 * into them. Idempotent — a folder that already exists (created elsewhere) is
	 * treated as done. This is how "create a label locally" reaches the remote (§14).
	 */
	private function createPendingFolders(): int {
		$pending = new MultiInboundImapFolder(array(
			'account_id'     => intval($this->account->key),
			'pending_create' => true,
		));
		$pending->load();

		$created = 0;
		foreach ($pending as $row) {
			$folder = new InboundImapFolder($row->key, TRUE);
			$name = (string)$folder->get('iif_name');
			try {
				$this->client->createMailbox($name);
			} catch (Throwable $e) {
				// "already exists" is success; anything else is logged and retried next
				// cycle (the flag stays set), and membership into it is skipped until then.
				if (!$this->mailboxExists($name)) {
					$this->onWriteError($e, 'create folder ' . $name);
					continue;
				}
			}
			$folder->set('iif_pending_remote_create', false);
			$folder->prepare();
			$folder->save();
			$created++;
		}
		return $created;
	}

	/** Whether a mailbox exists on the server now (used to absorb a CREATE "already exists"). */
	private function mailboxExists(string $name): bool {
		try {
			// LIST takes a pattern: '*' and '%' in a label name would match other
			// folders and read a failed CREATE as "already exists" (F18). Only an
			// exact name in the answer counts.
			$list = $this->client->listMailboxes($name, Horde_Imap_Client::MBOX_ALL, array());
			foreach ($list as $key => $info) {
				$listed = (is_array($info) && isset($info['mailbox'])) ? (string)$info['mailbox'] : (string)$key;
				if ($listed === $name) {
					return true;
				}
			}
			return false;
		} catch (Throwable $e) {
			return false;
		}
	}

	private function pushFlags(int $maxPerRun): int {
		$db = $this->db();
		$sql = "SELECT iem_inbound_email_message_id AS id, iem_imap_folder AS folder,
					iem_imap_uid AS uid, iem_imap_uidvalidity AS uidvalidity, iem_message_id_header AS mid,
					iem_is_read AS is_read, iem_is_starred AS is_starred, iem_local_state_modified AS local_modified
				FROM iem_inbound_email_messages
				WHERE iem_iia_inbound_imap_account_id = ?
				  AND iem_imap_folder IS NOT NULL
				  AND iem_local_state_modified IS NOT NULL
				  AND (iem_synced_state_time IS NULL OR iem_local_state_modified > iem_synced_state_time)
				  AND (iem_push_retry_after IS NULL OR iem_push_retry_after <= now())
				ORDER BY iem_local_state_modified ASC
				LIMIT " . max(1, $maxPerRun);
		$stmt = $db->prepare($sql);
		$stmt->execute(array(intval($this->account->key)));
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$pushed = 0;
		foreach ($rows as $r) {
			$seen = $this->pgBool($r['is_read']);
			$flagged = $this->pgBool($r['is_starred']);
			$add = array(); $remove = array();
			if ($seen) { $add[] = self::FLAG_SEEN; } else { $remove[] = self::FLAG_SEEN; }
			if ($flagged) { $add[] = self::FLAG_FLAGGED; } else { $remove[] = self::FLAG_FLAGGED; }
			try {
				$uid = $this->validUid(intval($r['id']), (string)$r['folder'], $r['uid'], $r['uidvalidity'], (string)$r['mid']);
				if ($uid === null) {
					$this->pushFailed(intval($r['id']));
					continue;
				}
				$ids = new Horde_Imap_Client_Ids(array($uid));
				$this->client->store((string)$r['folder'], array('ids' => $ids, 'add' => $add, 'remove' => $remove));
				$this->markFlagsSynced(intval($r['id']), (string)$r['local_modified']);
				$pushed++;
			} catch (Throwable $e) {
				$this->pushFailed(intval($r['id']));
				$this->onWriteError($e, 'flag push');
			}
		}
		return $pushed;
	}

	/**
	 * Push dirty membership, grouped per message so a move's add + removes are
	 * coordinated. Exclusive feeds add via MOVE (which is the relocation); a delete
	 * (Trash membership) MOVEs to Trash. Non-exclusive feeds add via COPY (the
	 * label add) and remove via EXPUNGE scoped to the folder's UID.
	 */
	private function pushMembership(int $maxPerRun): int {
		$db = $this->db();
		// A (message, label) element is dirty when its truth (ilm_present_local) differs
		// from its shadow (ilm_present_base) — a single-row column predicate the partial
		// index covers, so this scans O(dirty). The binding folder is inline on the row,
		// and only bound rows can be dirty (an unbound row keeps base = local), so the
		// join to iif_ both scopes to this feed and never widens the set.
		$accountId = intval($this->account->key);
		$sql = "SELECT ilm.ilm_iem_inbound_email_message_id AS msg_id,
					ilm.ilm_iif_inbound_imap_folder_id AS folder_id,
					ilm.ilm_ilb_inbound_email_label_id AS label_id,
					ilm.ilm_present_local AS local, ilm.ilm_present_base AS base,
					ilm.ilm_imap_uid AS f_uid, ilm.ilm_imap_uidvalidity AS f_uidvalidity,
					f.iif_name AS folder_name, f.iif_role AS folder_role
				FROM ilm_inbound_label_members ilm
				JOIN iif_inbound_imap_folders f
					ON f.iif_inbound_imap_folder_id = ilm.ilm_iif_inbound_imap_folder_id
				WHERE f.iif_iia_inbound_imap_account_id = ?
				  AND ilm.ilm_present_local <> ilm.ilm_present_base
				ORDER BY ilm.ilm_iem_inbound_email_message_id ASC, ilm.ilm_present_local DESC";
				// adds (local=true) before removes, so a COPY reads the locator before a
				// remove EXPUNGEs it.
		$stmt = $db->prepare($sql);
		$stmt->execute(array($accountId));

		$byMessage = array();
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$byMessage[intval($r['msg_id'])][] = $r;
		}

		$exclusive = $this->account->foldersExclusive();
		$processed = 0;
		foreach ($byMessage as $msgId => $elements) {
			if ($processed >= max(1, $maxPerRun)) {
				break;
			}
			try {
				if ($exclusive) {
					$this->pushMembershipExclusive($msgId, $elements);
				} else {
					$this->pushMembershipNonExclusive($msgId, $elements);
				}
				$processed++;
			} catch (Throwable $e) {
				$this->onWriteError($e, 'membership push');
			}
		}
		return $processed;
	}

	/**
	 * Exclusive feed: the message lives in exactly one folder. A local label add is the
	 * move destination — MOVE the message there (which removes it from its current
	 * folder); every other label membership of the message collapses to that one folder.
	 * Trash is not a label here — a delete is the column-driven pushTrash step.
	 */
	private function pushMembershipExclusive(int $msgId, array $elements): void {
		$loc = $this->resolveLocator($msgId);
		if ($loc === null) {
			return;
		}

		$adds = array();    // base0 local1 (destination folders)
		$removes = array(); // base1 local0
		foreach ($elements as $el) {
			if (!$this->pgBool($el['base']) && $this->pgBool($el['local'])) { $adds[] = $el; }
			elseif ($this->pgBool($el['base']) && !$this->pgBool($el['local'])) { $removes[] = $el; }
		}

		if (count($adds)) {
			$dest = $adds[0];
			$destName = (string)$dest['folder_name'];
			$newUid = $this->moveMessage((string)$loc['folder'], intval($loc['uid']), $destName);
			// The message now lives only in $dest: that element becomes clean (shadow
			// advances to the new UID), every other membership of this message on this
			// feed is dropped, and the locator follows — carrying the DESTINATION
			// folder's UIDVALIDITY, not the source's (F12).
			$destValidity = $newUid !== null ? $this->currentUidvalidity($destName) : null;
			InboundLabelMember::setBaseline($msgId, intval($dest['label_id']), intval($dest['folder_id']),
				true, $newUid, $destValidity);
			$this->collapseMembershipTo($msgId, intval($dest['folder_id']));
			$this->setLocator($msgId, $destName, $newUid ?? 0, $destValidity);
			return;
		}

		// Removals only, no destination: advance the shadow without a destructive op
		// (a genuine relocation always carries an add; a bare strand should not silently
		// EXPUNGE the user's mail). Drop the now-clean-absent membership rows.
		foreach ($removes as $el) {
			InboundLabelMember::clear($msgId, intval($el['label_id']));
		}
	}

	/**
	 * Non-exclusive feed (Gmail labels): each folder is an independent bit. Adds COPY the
	 * message in (adds the label); removes EXPUNGE it from the folder (removes the label).
	 */
	private function pushMembershipNonExclusive(int $msgId, array $elements): void {
		$loc = $this->resolveLocator($msgId);
		if ($loc === null) {
			return;
		}

		foreach ($elements as $el) {
			$folderId = intval($el['folder_id']);
			$labelId = intval($el['label_id']);
			$folderName = (string)$el['folder_name'];
			$base = $this->pgBool($el['base']);
			$local = $this->pgBool($el['local']);

			if (!$base && $local) {
				// Add: COPY from the locator copy into this folder (adds the label).
				$newUid = $this->copyMessage((string)$loc['folder'], intval($loc['uid']), $folderName);
				InboundLabelMember::setBaseline($msgId, $labelId, $folderId, true,
					$newUid, $newUid !== null ? $this->currentUidvalidity($folderName) : null);
			} elseif ($base && !$local) {
				// Remove: EXPUNGE this folder's copy (removes the label) — by a UID of
				// this folder's CURRENT generation only, re-found by Message-ID when
				// the stored one is stale. Expunging a stale UID deletes whatever
				// message holds that number now (F2).
				$fUid = $this->validUid(0, $folderName, $el['f_uid'], $el['f_uidvalidity'], (string)$loc['message_id']) ?? 0;
				if ($fUid > 0) {
					$this->expungeMessage($folderName, $fUid);
				}
				InboundLabelMember::clear($msgId, $labelId);
				// If the locator pointed at the folder we just left, re-point it.
				if (strcasecmp((string)$loc['folder'], $folderName) === 0) {
					$this->repointLocator($msgId, $folderName, $fUid);
				}
			}
		}
	}

	// ── Deletion push (Two-way, §7.5) ──────────────────────────────────────

	/**
	 * Push local soft-deletes to the source: each reference-backed row on this feed with
	 * iem_delete_time set and a locator not already in Trash is MOVEd (exclusive) / COPYd
	 * (Gmail, which treats a Trash copy as removal from every label) into the feed's Trash
	 * folder. The locator follows to Trash — doubling as the "already trashed" shadow, so
	 * the row is never re-pushed — and the message's label memberships on this feed are
	 * dropped (trashing clears every label). Gated by iia_sync_deletes; the remote→local
	 * direction is handled at ingest (ImapIngestor::markDeletedInTrash).
	 */
	private function pushTrash(int $maxPerRun): int {
		if (!$this->account->syncDeletes()) {
			return 0;
		}
		$trash = $this->trashFolder();
		if ($trash === null) {
			return 0; // no Trash folder resolved — soft-delete stays local
		}
		$trashName = (string)$trash->get('iif_name');
		$exclusive = $this->account->foldersExclusive();
		$db = $this->db();
		$sql = "SELECT iem_inbound_email_message_id AS id, iem_imap_folder AS folder,
					iem_imap_uid AS uid, iem_imap_uidvalidity AS uidvalidity, iem_message_id_header AS mid
				FROM iem_inbound_email_messages
				WHERE iem_iia_inbound_imap_account_id = ?
				  AND iem_delete_time IS NOT NULL
				  AND iem_source_gone_time IS NULL
				  AND iem_imap_folder IS NOT NULL AND iem_imap_uid IS NOT NULL
				  AND iem_imap_folder <> ?
				  AND (iem_push_retry_after IS NULL OR iem_push_retry_after <= now())
				ORDER BY iem_delete_time ASC
				LIMIT " . max(1, $maxPerRun);
		$stmt = $db->prepare($sql);
		$stmt->execute(array(intval($this->account->key), $trashName));
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$moved = 0;
		foreach ($rows as $r) {
			$msgId = intval($r['id']);
			try {
				// Only a UID of the folder's current generation is moved; a stale one
				// is re-found by Message-ID first, or the push waits (F2).
				$uid = $this->validUid($msgId, (string)$r['folder'], $r['uid'], $r['uidvalidity'], (string)$r['mid']);
				if ($uid === null) {
					$this->pushFailed($msgId);
					continue;
				}
				$newUid = $exclusive
					? $this->moveMessage((string)$r['folder'], $uid, $trashName)
					: $this->copyMessage((string)$r['folder'], $uid, $trashName);
				$this->setLocator($msgId, $trashName, $newUid ?? 0,
					$newUid !== null ? $this->currentUidvalidity($trashName) : null);
				$this->pushSucceeded($msgId);
				InboundLabelMember::clearForFolders($msgId, $this->feedFolderIds());
				$moved++;
			} catch (Throwable $e) {
				$this->pushFailed($msgId);
				$this->onWriteError($e, 'trash push');
			}
		}
		return $moved;
	}

	// ── Spam push (Two-way) ────────────────────────────────────────────────

	/**
	 * Carry each unsent spam correction on this feed to the source. Mark as spam puts
	 * the message in the feed's Junk folder — MOVE (exclusive), or COPY on Gmail, which
	 * treats a copy into Spam as reporting it and takes it out of every label — and its
	 * label memberships on this feed go with it. Not spam MOVEs it from Junk to INBOX.
	 * A row already where its verdict says is marked sent with no IMAP write. The
	 * locator follows the message, so the pull that sees it leave its old folder has
	 * nothing to re-point. A deleted row is pushTrash's.
	 */
	private function pushSpam(int $maxPerRun): int {
		$junk = $this->roleFolder(InboundImapFolder::ROLE_JUNK);
		if ($junk === null) {
			return 0; // no Junk folder resolved — the correction stays local
		}
		$junkName = (string)$junk->get('iif_name');
		$inbox = $this->roleFolder(InboundImapFolder::ROLE_INBOX);
		$inboxName = $inbox !== null ? (string)$inbox->get('iif_name') : 'INBOX';
		$exclusive = $this->account->foldersExclusive();
		$stmt = $this->db()->prepare(
			"SELECT iem_inbound_email_message_id AS id, iem_imap_folder AS folder, iem_imap_uid AS uid,
					iem_imap_uidvalidity AS uidvalidity, iem_message_id_header AS mid, iem_spam_verdict AS verdict,
					iem_spam_corrected_time AS corrected
			 FROM iem_inbound_email_messages
			 WHERE iem_iia_inbound_imap_account_id = ?
			   AND iem_spam_corrected_time IS NOT NULL
			   AND (iem_spam_synced_time IS NULL OR iem_spam_corrected_time > iem_spam_synced_time)
			   AND iem_delete_time IS NULL
			   AND iem_source_gone_time IS NULL
			   AND iem_imap_folder IS NOT NULL AND iem_imap_uid IS NOT NULL
			   AND (iem_push_retry_after IS NULL OR iem_push_retry_after <= now())
			 ORDER BY iem_spam_corrected_time ASC
			 LIMIT " . max(1, $maxPerRun));
		$stmt->execute(array(intval($this->account->key)));

		$moved = 0;
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$msgId = intval($r['id']);
			$spam = (string)$r['verdict'] === InboundEmailMessage::SPAM_VERDICT_SPAM;
			$inJunk = strcasecmp((string)$r['folder'], $junkName) === 0;
			if ($spam === $inJunk) {
				$this->markSpamSynced($msgId, (string)$r['corrected']);
				continue;
			}
			try {
				// Only a UID of the folder's current generation is moved (F2).
				$uid = $this->validUid($msgId, (string)$r['folder'], $r['uid'], $r['uidvalidity'], (string)$r['mid']);
				if ($uid === null) {
					$this->pushFailed($msgId);
					continue;
				}
				if ($spam) {
					$dest = $junkName;
					$newUid = $exclusive
						? $this->moveMessage((string)$r['folder'], $uid, $junkName)
						: $this->copyMessage((string)$r['folder'], $uid, $junkName);
					InboundLabelMember::clearForFolders($msgId, $this->feedFolderIds());
				} else {
					$dest = $inboxName;
					$newUid = $this->moveMessage($junkName, $uid, $inboxName);
					InboundLabelMember::clearForFolders($msgId, array(intval($junk->key)));
				}
				$this->setLocator($msgId, $dest, $newUid ?? 0,
					$newUid !== null ? $this->currentUidvalidity($dest) : null);
				$this->pushSucceeded($msgId);
				$this->markSpamSynced($msgId, (string)$r['corrected']);
				$moved++;
			} catch (Throwable $e) {
				$this->pushFailed($msgId);
				$this->onWriteError($e, 'spam push');
			}
		}
		return $moved;
	}

	/** The correction made at $correction has reached the source. One made since then stays to be pushed. */
	private function markSpamSynced(int $msgId, string $correction): void {
		$this->db()->prepare(
			"UPDATE iem_inbound_email_messages SET iem_spam_synced_time = ?
			 WHERE iem_inbound_email_message_id = ?")->execute(array($correction, $msgId));
	}

	// ── IMAP write primitives (idempotent) ─────────────────────────────────

	/** MOVE a UID from $source to $dest; returns the destination UID when the server reports it. */
	private function moveMessage(string $source, int $uid, string $dest): ?int {
		$res = $this->client->copy($source, $dest, array(
			'ids'  => new Horde_Imap_Client_Ids(array($uid)),
			'move' => true,
		));
		return $this->firstUid($res);
	}

	/** COPY a UID from $source to $dest; returns the destination UID when reported. */
	private function copyMessage(string $source, int $uid, string $dest): ?int {
		$res = $this->client->copy($source, $dest, array(
			'ids'  => new Horde_Imap_Client_Ids(array($uid)),
			'move' => false,
		));
		return $this->firstUid($res);
	}

	/** Remove a UID from a folder: \Deleted + EXPUNGE scoped to that UID. */
	private function expungeMessage(string $folder, int $uid): void {
		$ids = new Horde_Imap_Client_Ids(array($uid));
		$this->client->expunge($folder, array('ids' => $ids, 'delete' => true));
	}

	/** Horde copy/move returns dest UIDs (with UIDPLUS) or true — extract the first UID. */
	private function firstUid($res): ?int {
		if ($res instanceof Horde_Imap_Client_Ids) {
			foreach ($res as $uid) { return intval($uid); }
			return null;
		}
		if (is_array($res) && count($res)) {
			$vals = array_values($res);
			return intval($vals[0]);
		}
		return null;
	}

	// ── Row / locator helpers ──────────────────────────────────────────────

	/** The iem_ row this folder+uid is the locator of, or null. */
	private function locatorRow(string $folder, int $uid, int $uidvalidity): ?array {
		$db = $this->db();
		// The generation is part of the address: the same UID in an older
		// generation of the folder is a different message (F2).
		$stmt = $db->prepare(
			"SELECT iem_inbound_email_message_id AS id, iem_is_read AS is_read,
					iem_is_starred AS is_starred, iem_local_state_modified AS local_modified,
					iem_synced_state_time AS synced
			 FROM iem_inbound_email_messages
			 WHERE iem_iia_inbound_imap_account_id = ? AND iem_imap_folder = ? AND iem_imap_uid = ?
			   AND iem_imap_uidvalidity = ?
			   AND iem_delete_time IS NULL LIMIT 1");
		$stmt->execute(array(intval($this->account->key), $folder, $uid, $uidvalidity));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	}

	/** The message's current locator (folder/uid/uidvalidity/message-id), or null. */
	private function resolveLocator(int $msgId): ?array {
		$db = $this->db();
		$stmt = $db->prepare(
			"SELECT iem_imap_folder AS folder, iem_imap_uid AS uid,
					iem_imap_uidvalidity AS uidvalidity, iem_message_id_header AS message_id
			 FROM iem_inbound_email_messages WHERE iem_inbound_email_message_id = ? LIMIT 1");
		$stmt->execute(array($msgId));
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$row || $row['folder'] === null) {
			return null;
		}
		// The locator is only good in its folder's current generation (F2).
		$uid = $this->validUid($msgId, (string)$row['folder'], $row['uid'], $row['uidvalidity'], (string)$row['message_id']);
		if ($uid === null) {
			return null;
		}
		$row['uid'] = $uid;
		$row['uidvalidity'] = $this->currentUidvalidity((string)$row['folder']);
		return $row;
	}

	/** The server's UIDVALIDITY for a folder, asked once per cycle. 0 when unknown. */
	private function currentUidvalidity(string $folder): int {
		if (!array_key_exists($folder, $this->uidvalidityCache)) {
			try {
				$st = $this->client->status($folder, Horde_Imap_Client::STATUS_UIDVALIDITY);
				$this->uidvalidityCache[$folder] = intval($st['uidvalidity'] ?? 0);
			} catch (Throwable $e) {
				$this->uidvalidityCache[$folder] = 0;
			}
		}
		return $this->uidvalidityCache[$folder];
	}

	/**
	 * A UID safe to write to in $folder: the stored one when it belongs to the
	 * folder's current generation; otherwise the one message there carrying
	 * $messageId, written back to the locator of $msgId when given. NULL when
	 * neither holds — the caller skips the write. Every IMAP write the sync engine
	 * makes goes through this: after a renumbering a stored UID names some other
	 * message, and a STORE, MOVE or EXPUNGE by it lands on that message (F2).
	 */
	private function validUid(int $msgId, string $folder, $uid, $uidvalidity, string $messageId): ?int {
		$current = $this->currentUidvalidity($folder);
		if ($current <= 0) {
			return null;
		}
		if ($uid !== null && intval($uid) > 0 && $uidvalidity !== null && intval($uidvalidity) === $current) {
			return intval($uid);
		}
		$found = $this->findOneByMessageId($folder, $messageId);
		if ($found === null) {
			return null;
		}
		if ($msgId > 0) {
			$this->setLocator($msgId, $folder, $found, $current);
		}
		return $found;
	}

	/** The UID of the one message in $folder with this Message-ID; null for none or several. */
	private function findOneByMessageId(string $folder, string $messageId): ?int {
		$messageId = trim($messageId);
		if ($messageId === '') {
			return null;
		}
		$query = new Horde_Imap_Client_Search_Query();
		$query->headerText('message-id', $messageId);
		try {
			$res = $this->client->search($folder, $query, array(
				'results' => array(Horde_Imap_Client::SEARCH_RESULTS_MATCH),
			));
		} catch (Throwable $e) {
			return null;
		}
		$match = $res['match'] ?? null;
		if (!$match instanceof Horde_Imap_Client_Ids) {
			return null;
		}
		$ids = array_map('intval', iterator_to_array($match, false));
		return count($ids) === 1 ? $ids[0] : null;
	}

	/**
	 * A push that could not be made waits before it is tried again — doubling
	 * from one minute to a day — so a row that can never be pushed (its folder
	 * was deleted at the source) cannot hold the head of the queue (F11).
	 */
	private function pushFailed(int $msgId): void {
		$this->db()->prepare(
			"UPDATE iem_inbound_email_messages
			 SET iem_push_attempts = iem_push_attempts + 1,
			     iem_push_retry_after = now() + LEAST(POWER(2, LEAST(iem_push_attempts, 11)), 1440) * INTERVAL '1 minute'
			 WHERE iem_inbound_email_message_id = ?")->execute(array($msgId));
	}

	private function pushSucceeded(int $msgId): void {
		$this->db()->prepare(
			"UPDATE iem_inbound_email_messages SET iem_push_attempts = 0, iem_push_retry_after = NULL
			 WHERE iem_inbound_email_message_id = ? AND iem_push_attempts > 0")->execute(array($msgId));
	}

	private function setLocator(int $msgId, string $folder, int $uid, ?int $uidvalidity): void {
		$db = $this->db();
		$stmt = $db->prepare(
			"UPDATE iem_inbound_email_messages
			 SET iem_imap_folder = ?, iem_imap_uid = ?, iem_imap_uidvalidity = ?
			 WHERE iem_inbound_email_message_id = ?");
		$stmt->execute(array($folder, $uid ?: null, $uidvalidity, $msgId));
	}

	/**
	 * If the locator pointed at ($vanishedFolder, $vanishedUid), re-point it to any other
	 * folder that still holds the message (a live ilm_ membership with a known UID).
	 * Keeps the body/attachment bytes fetchable after a move/remove (§7.4).
	 */
	private function repointLocator(int $msgId, string $vanishedFolder, int $vanishedUid): void {
		$loc = $this->resolveLocator($msgId);
		if ($loc === null || strcasecmp((string)$loc['folder'], $vanishedFolder) !== 0
				|| intval($loc['uid']) !== $vanishedUid) {
			return; // locator wasn't pointing here
		}
		$db = $this->db();
		// An alternate folder that still holds the message: a present_local membership
		// with a known UID on a different folder (a live remote copy to keep the locator on).
		$stmt = $db->prepare(
			"SELECT f.iif_name AS name, ilm.ilm_imap_uid AS uid, ilm.ilm_imap_uidvalidity AS uidvalidity
			 FROM ilm_inbound_label_members ilm
			 JOIN iif_inbound_imap_folders f ON f.iif_inbound_imap_folder_id = ilm.ilm_iif_inbound_imap_folder_id
			 WHERE ilm.ilm_iem_inbound_email_message_id = ?
			   AND ilm.ilm_present_local = true
			   AND ilm.ilm_imap_uid IS NOT NULL
			   AND f.iif_name <> ? LIMIT 1");
		$stmt->execute(array($msgId, $vanishedFolder));
		$alt = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($alt && ($alt['uidvalidity'] === null
				|| intval($alt['uidvalidity']) !== $this->currentUidvalidity((string)$alt['name']))) {
			$alt = null; // that UID is from another generation of its folder (F2)
		}
		if ($alt) {
			$this->setLocator($msgId, (string)$alt['name'], intval($alt['uid']),
				$alt['uidvalidity'] !== null ? intval($alt['uidvalidity']) : null);
		}
	}

	/**
	 * Collapse $msgId onto a single folder of this feed after an exclusive MOVE: drop its
	 * membership rows on every other folder of this feed (label removal). Other feeds' and
	 * unbound (local) labels are left untouched.
	 */
	private function collapseMembershipTo(int $msgId, int $keepFolderId): void {
		InboundLabelMember::clearForFolders($msgId, $this->feedFolderIds(), $keepFolderId);
	}

	/** Every iif_ folder id on this feed (the scope for collapse / trash relocation). */
	private function feedFolderIds(): array {
		$stmt = $this->db()->prepare(
			'SELECT iif_inbound_imap_folder_id FROM iif_inbound_imap_folders
			 WHERE iif_iia_inbound_imap_account_id = ?');
		$stmt->execute(array(intval($this->account->key)));
		$out = array();
		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$out[] = intval($id);
		}
		return $out;
	}

	private function applyRemoteFlags(int $msgId, bool $seen, bool $flagged): void {
		// A remote apply must NOT touch iem_local_state_modified (that would mark the
		// row dirty and bounce it back); it stamps synced_state_time so the row stays
		// clean and value-equal next cycle.
		$db = $this->db();
		$stmt = $db->prepare(
			"UPDATE iem_inbound_email_messages
			 SET iem_is_read = ?, iem_is_starred = ?,
				 iem_read_time = CASE WHEN ? THEN COALESCE(iem_read_time, now()) ELSE iem_read_time END,
				 iem_synced_state_time = now()
			 WHERE iem_inbound_email_message_id = ?");
		$stmt->execute(array($seen ? 'true' : 'false', $flagged ? 'true' : 'false',
			$seen ? 'true' : 'false', $msgId));
	}

	/** The change made at $pushedChange has reached the source. One made since then stays to be pushed. */
	private function markFlagsSynced(int $msgId, string $pushedChange): void {
		$db = $this->db();
		$stmt = $db->prepare(
			"UPDATE iem_inbound_email_messages SET iem_synced_state_time = ?,
			        iem_push_attempts = 0, iem_push_retry_after = NULL
			 WHERE iem_inbound_email_message_id = ?");
		$stmt->execute(array($pushedChange, $msgId));
	}

	private function flagRowDirty($localModified, $synced): bool {
		if ($localModified === null) {
			return false;
		}
		if ($synced === null) {
			return true;
		}
		return strcmp((string)$localModified, (string)$synced) > 0;
	}

	/** A write that failed on auth flags the feed for reconnection, exactly as ingest does. */
	private function onWriteError(Throwable $e, string $context): void {
		error_log('ImapSyncer ' . $context . ' failed (account ' . $this->account->key . '): ' . $e->getMessage());
		if ($e instanceof Horde_Imap_Client_Exception
				&& $e->getCode() === Horde_Imap_Client_Exception::LOGIN_AUTHENTICATIONFAILED
				&& $this->account->isOAuth()) {
			$this->account->markNeedsReauth();
		}
	}

	private function pgBool($value): bool {
		if (is_bool($value)) {
			return $value;
		}
		return ($value === 't' || $value === 'true' || $value === '1' || $value === 1 || $value === true);
	}
}
?>
