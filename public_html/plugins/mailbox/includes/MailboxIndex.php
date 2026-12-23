<?php
/**
 * MailboxIndex - the sealed FTS5 search index for a vault-holding mailbox
 * owner (specs/implemented/inbound_email_encryption_at_rest.md § 6).
 *
 * Postgres full-text search (to_tsvector/GIN) can never search a sealed
 * mailbox — the columns hold ciphertext at rest. MailboxIndex is the
 * replacement for that one owner: a SQLite FTS5 database built from decrypted
 * content, held ONLY in RAM (a folder of the site's RamStore directory in
 * /dev/shm, tmpfs: it never touches disk in the clear) for the lifetime of the
 * unlock window.
 *
 * Lifecycle, all keyed to the owner's user id:
 *   - ensureOpen()  restores the /dev/shm working copy from its sealed blob
 *                    (one file at a fixed path per user), or rebuild()s from
 *                    scratch if there is none / it fails to open.
 *   - fold()        folds messages newer than the high-water mark into the
 *                    open working copy — batched, checkpointed, and bounded by
 *                    an optional deadline, under a per-user flock so only one
 *                    fold runs at a time. Every id is delete-then-insert, so
 *                    re-folding is harmless; the mark advances per completed
 *                    batch, so an interrupted fold resumes where it stopped
 *                    instead of restarting. A large backlog (a bulk import, a
 *                    long-offline owner) is folded across many bounded calls —
 *                    the search request folds one slice and the deferred-work
 *                    drain (bootstrap.php, 'mailbox_fts_fold') folds the rest
 *                    in-window. Persisting is seal-after-fold but throttled:
 *                    always when the fold completes or processed refolds, and
 *                    every PERSIST_MIN_ADVANCE messages mid-backlog, so a
 *                    window close costs at most one chunk of re-folding. A
 *                    fold that changed nothing persists nothing: the
 *                    already-persisted blob is exactly current, so repeated
 *                    searches over unchanged mail never rewrite a
 *                    multi-megabyte file.
 *   - search()       queries the already-open working copy; the caller (
 *                    MailboxService::listThreads()) calls fold() first so a
 *                    search always sees the latest mail.
 *   - wipe()          deletes only the /dev/shm working copy (window-close /
 *                    the sweep task) — the persisted sealed blob is untouched,
 *                    so the next unlock restores instantly via ensureOpen().
 *   - purgePersisted() deletes the persisted sealed blob itself (key rotation
 *                    — sealed under the now-superseded key) and resets the
 *                    high-water mark, so the next unlock rebuild()s fresh.
 *
 * ONE PATH PER USER: the persisted blob is {site root}/cache/mailfts/{uid}.bin,
 * sealed into {uid}.bin.tmp and renamed over it. A persist cannot leave a
 * second copy behind, because there is no second name for one to take — which
 * is the whole point: the blob was a File per persist, each one relying on a
 * delete of its predecessor to succeed, and on one node that delete failed for
 * ten weeks and filled the disk with 157 copies
 * (incidents/2026-09-22-jeremytunnell-full-backup-enospc.md). cache/ is in the
 * backup engine's always-skipped set, so a regenerable multi-megabyte file per
 * owner no longer rides in every archive. Bookkeeping
 * (imi_inbound_mailbox_search_index) still records the sealed DEK, the format
 * and the coverage mark; it no longer records a file id.
 *
 * DISPOSABLE CACHE: every stored byte here is reconstructible from the sealed
 * message rows. Missing, stale, corrupt, or post-rotation — rebuild(), never
 * an error. That extends to writing the cache: persisting the sealed blob is
 * best-effort and never throws, so a storage-layer failure costs a slower next
 * unlock rather than breaking the search in flight. Index source: sender +
 * subject + both bodies + attachment filenames, with the HTML body reduced to
 * its readable text (MailboxHtmlSanitizer::toReadableText) so a sender's
 * embedded stylesheet is not searchable. Attachment CONTENTS are never indexed.
 *
 * Changing what rowContent() indexes changes what the stored index contains:
 * purgePersisted() the affected owners so the next unlock rebuilds, or the old
 * text keeps matching.
 *
 * COVERAGE: the index holds every stored message in the owner's mailboxes,
 * trashed ones included (drafts excepted — few, in flux, and opened directly).
 * The READ SCOPE decides what a search returns: MailboxService intersects index
 * hits with the caller's scope, so an inbox search never surfaces trashed mail
 * and a Trash search finds it. Filtering the fold by delete state instead would
 * break restore: the high-water mark advances past every row the pass SAW, so a
 * message trashed before its first fold would be skipped permanently and
 * restoring it could never bring it back.
 *
 * Pruning follows the row's existence, not a flag. enqueueRefold() queues an id
 * whose content changed or whose row is about to go; the refold pass deletes the
 * FTS row and re-inserts only if the message still exists. A pending-parse row
 * folds as a no-op (its content fields do not exist yet) and enters the index
 * via that same queue when parsePendingMessage() clears the pending state.
 *
 * The persisted blob records the mark it covers (imi_blob_high_water), and a
 * restore resets the live mark to it — a blob can lag the mark (checkpointed
 * folding), and restoring one under a newer mark would otherwise open a silent
 * coverage gap.
 *
 * SHAPE: the FTS5 table is contentless (content='') with detail=none, and the
 * message id is the row's rowid. Search returns ids and nothing else, so the
 * text is never read back — storing it was two-thirds of the working copy —
 * and every query is single tokens ANDed (sanitizeFtsQuery), so word
 * positions were never used. Measured on a 101k-message mailbox: 799 MB of
 * /dev/shm as (message_id, content) with positions, ~105 MB in this shape,
 * identical results. contentless_delete=1 (SQLite 3.43+) is what lets the
 * fold delete-then-reinsert a row. FORMAT is stamped in PRAGMA user_version;
 * a working copy or restored blob of another format fails to open and is
 * rebuilt — the disposable-cache contract, so a shape change never needs a
 * migration, just one rebuild per owner on their next unlocked visit.
 * @version 1.20 - the working copy lies in the site's own RamStore folder: named by user number alone, two sites of one
 *   machine opened, and saved as their own, each other's index (B43)
 * @version 1.19 - hasBacklog(): a person with no mailbox left owes nothing
 * @version 1.18 - enqueueMailbox(): the mail already in a mailbox enters the index of a person newly given access to it
 * @version 1.17 - search splits the query where the index tokenizer does: a word with an
 *   apostrophe or hyphen ("i'm") was a phrase the detail=none table refused; a refusal is logged
 * @version 1.16 - restoreFromBlob() lets a VaultLockedException through: a window that ended mid-open
 *   (the unseal daemon) reads as locked, not as a blob to rebuild over
 * @version 1.15 - the fold lock is a PostgreSQL advisory lock, not a world-writable /dev/shm file
 * @version 1.14 - FILE_SOURCE: the mailbox_search_index origin tag lives here, declared
 *   in the plugin's manifest (plugin.json contracts "file_source", specs/community_shared_components.md C6a).
 * @version 1.13 - FORMAT 3: the persisted index is a SealedFileContainer (the
 *   platform's one chunked format); every older blob is rebuilt once, in its
 *   owner's unlock window
 * @version 1.12 - a Fortress message is never folded into the server index
 * @version 1.11 - the persisted index is one file per user at a fixed path
 *   under cache/, not a File per persist: a second copy has no name to take
 *   (specs/implemented/mailbox_search_index_blob_leak.md)
 * @version 1.10 - a fold primes its messages in chunks so the HTML-only ones
 *   read their text through ONE extraction subprocess per chunk (received
 *   HTML opens in the parser jail, specs/parser_jail.md), not one per message
 * @version 1.9 - the working copy is 0600 from before its first write: /dev/shm is a
 *                1777 tmpfs shared with every local account on a bare-metal host,
 *                and SQLite gives -journal/-wal the main file's mode
 *                (specs/vault_exposure_quick_fixes.md Q1)
 * @version 1.8 - contentless, positionless FTS table keyed by rowid, with a
 *                format stamp that rebuilds any older working copy or blob
 * @version 1.7 - batched checkpointed folding with a deadline and a per-user
 *                fold lock; blob coverage recording; pending-parse rows fold
 *                as no-ops (refolded after parse)
 * @version 1.6
 */

require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxHtmlSanitizer.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_mailbox_search_index_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));

class MailboxIndexException extends Exception {}

class MailboxIndex {

	/** Origin tag (fil_source) on the sealed FTS5 blob — read server-side only,
	 *  never streamed via serve_from_path. Declared "internal" under
	 *  contracts "file_source" in plugin.json, so no browse surface lists it. */
	const FILE_SOURCE = 'mailbox_search_index';

	/** The working copies' folder in the site's RamStore directory. */
	const SHM_FOLDER = 'mailfts';

	/** The persisted sealed index lives here, one file per user, under the site
	 *  root. `cache` is in the backup engine's always-skipped set
	 *  (maintenance_scripts/sysadmin_tools/backup_files.sh) and the host
	 *  converger does not walk it, so a multi-megabyte regenerable blob per
	 *  owner costs nothing but the disk it sits on. */
	const BLOB_DIR = 'cache/mailfts';

	/** The working copy's schema. See SHAPE in the class comment. */
	const FTS_DDL = "CREATE VIRTUAL TABLE mailfts USING fts5(content, content='', detail=none, contentless_delete=1)";

	/** Stamped in PRAGMA user_version and imi_format; a copy carrying another
	 *  value is rebuilt. 3: the persisted blob is a SealedFileContainer. */
	const FORMAT = 3;

	/** Messages per checkpoint: the high-water mark advances after each fully
	 *  successful batch, so an interrupted fold resumes instead of restarting. */
	const FOLD_BATCH = 200;

	/** Messages loaded ahead per chunk of a fold, so their HTML reads in one subprocess. */
	const PRIME_CHUNK = 50;

	/** @var array<int, ?array{msg: InboundEmailMessage, readable: string}> loaded ahead by prime() */
	private $primed = array();

	/** How far the working copy may run ahead of the persisted blob before a
	 *  mid-backlog fold re-persists. A window close wipes the working copy and
	 *  the next restore resumes from the blob's mark, so this bounds the
	 *  re-folding a close can cost — against sealing a multi-hundred-megabyte
	 *  blob on every bounded slice of a long catch-up. */
	const PERSIST_MIN_ADVANCE = 5000;

	/** SQLite busy handler wait. The fold lock makes contention abnormal; this
	 *  is the second belt so an overlap degrades to a wait, never to a
	 *  silently lost write. */
	const BUSY_TIMEOUT_MS = 5000;

	/** Where this site's working copies are, in RAM and closed to every other account. Null when there is no such store. */
	public static function workingDir(): ?string {
		return RamStore::folder(self::SHM_FOLDER);
	}

	/** The working-copy path for a user's index. */
	public function shmPath(int $user_id): string {
		$dir = self::workingDir();
		if ($dir === null) {
			throw new MailboxIndexException('MailboxIndex: no in-memory store for the working copy.');
		}
		return $dir . '/' . $user_id . '.sqlite';
	}

	/** Where every user's persisted sealed index lives. */
	public static function blobDir(): string {
		return rtrim((string)PathHelper::getSiteRoot(), '/') . '/' . self::BLOB_DIR;
	}

	/** The persisted sealed index for a user. ONE name per user: a second copy
	 *  cannot exist, whatever fails mid-write. */
	public function blobPath(int $user_id): string {
		return self::blobDir() . '/' . $user_id . '.bin';
	}

	/** Where a persist seals before renaming into place. */
	public function blobTmpPath(int $user_id): string {
		return $this->blobPath($user_id) . '.tmp';
	}

	/**
	 * Ensure the working copy exists and is openable — restore from
	 * the persisted sealed blob, or rebuild() from the sealed message rows
	 * when there is none (first search) or it fails to open (corrupt/missing
	 * — the disposable-cache contract).
	 */
	public function ensureOpen(int $user_id, VaultKey $key, ?float $deadline = null): void {
		$path = $this->shmPath($user_id);
		if (file_exists($path) && $this->tryOpenDb($path) !== null) {
			return;
		}
		if ($this->restoreFromBlob($user_id, $key)) {
			return;
		}
		$this->rebuild($user_id, $deadline);
	}

	/**
	 * Fold messages newer than the high-water mark into the open working copy,
	 * then seal-after-fold: persist while the key is in hand, never waiting
	 * for window close.
	 *
	 * $deadline is a microtime(true) value checked between messages (the
	 * VaultDeferredWork consumer contract); null runs to completion. One fold
	 * per user at a time: a caller finding the fold lock held touches nothing
	 * and reports the backlog — the holder is making the progress.
	 *
	 * @return array{complete: bool, folded: int, remaining: int, total: int}
	 *         complete is computed from the data (no rows above the mark, no
	 *         queued refolds), so a fold cut short by the deadline, a lost
	 *         lock race, or an aborted write all report the truth.
	 */
	public function fold(int $user_id, VaultKey $key, ?float $deadline = null): array {
		$lock = $this->acquireFoldLock($user_id);
		if ($lock === null) {
			return $this->foldStatus($user_id, 0);
		}
		try {
			$this->ensureOpen($user_id, $key, $deadline);
			$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
			$r = $this->foldSince($user_id, intval($bookkeeping->get('imi_fts_high_water')), $deadline);

			// Persist when the fold completed or processed refolds, when the
			// working copy has run PERSIST_MIN_ADVANCE past the blob, or when no
			// blob exists yet (first index; after purgePersisted(); a persist
			// that failed best-effort last time). When nothing was folded the
			// persisted blob is exactly current, so skipping the write loses
			// nothing.
			$fresh = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
			$no_blob = !is_file($this->blobPath($user_id));
			$blob_mark = $fresh->get('imi_blob_high_water');
			$advance = ($blob_mark === null || $blob_mark === '')
				? PHP_INT_MAX   // legacy blob with unrecorded coverage — record it now
				: intval($fresh->get('imi_fts_high_water')) - intval($blob_mark);
			$persist_ok = true;
			if ($no_blob || ($r['written']
					&& ($r['complete'] || $r['refolded'] > 0 || $advance >= self::PERSIST_MIN_ADVANCE))) {
				$persist_ok = $this->persist($user_id);
			}

			// Refolds leave the queue only once their result is safe against a
			// window close: the persisted blob now carries them, or there is no
			// blob to restore a stale entry from. Left queued, they simply run
			// again next fold — delete-then-insert makes that harmless.
			if (count($r['refold_done']) && $persist_ok) {
				$this->checkpointQueue($user_id, $r['refold_done']);
			}
			return $this->foldStatus($user_id, $r['folded']);
		} finally {
			$this->releaseFoldLock($lock);
		}
	}

	/** Message ids matching $query in the (already-open) working copy. */
	public function search(int $user_id, string $query): array {
		$path = $this->shmPath($user_id);
		$db = $this->tryOpenDb($path);
		if ($db === null) {
			return array();
		}
		$stmt = $db->prepare('SELECT rowid AS message_id FROM mailfts WHERE mailfts MATCH :q ORDER BY rank');
		if (!$stmt) {
			return array();
		}
		$stmt->bindValue(':q', $this->sanitizeFtsQuery($query), SQLITE3_TEXT);
		$result = $stmt->execute();
		if ($result === false) {
			// sanitizeFtsQuery() emits only single quoted words, so a refusal here
			// is a bug in it — say so rather than read as "no mail matched".
			error_log('MailboxIndex: search query refused (user ' . $user_id . '): ' . $db->lastErrorMsg());
			$db->close();
			return array();
		}
		$ids = array();
		while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
			$ids[] = intval($row['message_id']);
		}
		$db->close();
		return $ids;
	}

	/**
	 * Full rebuild from the sealed message rows: fresh FTS5 table, high-water
	 * reset to 0. The refold queue is cleared with it — a queued refold marks a
	 * stale FTS entry, and a fresh table has none; every queued id is above the
	 * reset mark and folds like any other row. A deadline may leave the rebuild
	 * partial; the checkpointed mark makes any later fold() continue it.
	 */
	public function rebuild(int $user_id, ?float $deadline = null): void {
		$path = $this->shmPath($user_id);
		@unlink($path);
		self::createPrivateFile($path);
		$db = new SQLite3($path);
		$db->busyTimeout(self::BUSY_TIMEOUT_MS);
		$db->exec(self::FTS_DDL);
		$db->exec('PRAGMA user_version = ' . self::FORMAT);
		$db->close();

		$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$bookkeeping->set('imi_fts_high_water', 0);
		$bookkeeping->set('imi_refold_ids', null);
		$bookkeeping->save();

		$this->foldSince($user_id, 0, $deadline);
		$this->persist($user_id);
	}

	/** Delete only the working copy — window-close, the sweep task. */
	public function wipe(int $user_id): void {
		// Closing a window that never built an index is the common case, not an
		// error. Check before unlinking rather than leaning on @: a strict error
		// handler (the test harness installs one) still sees a suppressed warning
		// and turns it into a failure.
		if (self::workingDir() === null) {
			return; // no store, so no copy either
		}
		$path = $this->shmPath($user_id);
		if (is_file($path)) {
			@unlink($path);
		}
	}

	/**
	 * Delete the persisted sealed blob (sealed under a now-superseded vault
	 * key) and reset the high-water mark, so the next unlock rebuild()s
	 * fresh. Called from the rotation re-seal callback (bootstrap.php).
	 */
	public function purgePersisted(int $user_id): void {
		$this->wipe($user_id);
		self::removePersisted($user_id);
		$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		// A row still naming a File predates the fixed path (see the transition
		// in persistOrThrow); purging is the other place that File goes away.
		$fil_id = intval($bookkeeping->get('imi_fil_file_id'));
		if ($fil_id > 0) {
			self::deleteLegacyFile($fil_id, $user_id);
		}
		$bookkeeping->set('imi_fil_file_id', null);
		$bookkeeping->set('imi_sealed_key', null);
		$bookkeeping->set('imi_blob_high_water', null);
		$bookkeeping->set('imi_fts_high_water', 0);
		$bookkeeping->save();
	}

	/**
	 * Queue a message id for delete-and-reinsert at the next fold, for every
	 * grantee of its mailbox who holds an index. Two callers need it and both mean
	 * "this id's FTS row is stale":
	 *
	 *   - a draft morphing in place into its Sent row (same id, so the id > mark
	 *     main pass never revisits it);
	 *   - a purge about to delete the row (the re-insert then finds nothing, and
	 *     the entry is dropped).
	 *
	 * Needs no vault: writing the queue is bookkeeping, and the fold that consumes
	 * it happens whenever the owner next unlocks. Best-effort — a stale index entry
	 * is a search-quality problem, never a reason to fail the operation that
	 * queued it.
	 */
	public static function enqueueRefold(int $alias_id, int $message_id): void {
		try {
			foreach (InboundEmailMailboxGrant::user_ids_for_alias($alias_id) as $uid) {
				self::enqueueFor(intval($uid), array($message_id));
			}
		} catch (\Throwable $e) {
			error_log('MailboxIndex: refold enqueue failed for message ' . $message_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * Queue every message a mailbox already holds, for one person who has just
	 * been given access to it. The mark is one per person, over all their
	 * mailboxes, so mail below it in a mailbox that joins later is never seen by
	 * the id > mark main pass.
	 *
	 * The queue and not a lower mark: a fold under way, or a restore of the
	 * persisted blob, would set the mark back up. Best-effort as enqueueRefold().
	 */
	public static function enqueueMailbox(int $user_id, int $alias_id): void {
		try {
			$stmt = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				 WHERE iem_iea_inbound_email_alias_id = ?
				 AND iem_direction IS DISTINCT FROM 'draft'
				 ORDER BY iem_inbound_email_message_id ASC");
			$stmt->execute(array($alias_id));
			self::enqueueFor($user_id, $stmt->fetchAll(PDO::FETCH_COLUMN));
		} catch (\Throwable $e) {
			error_log('MailboxIndex: refold enqueue failed for mailbox ' . $alias_id . ', user ' . $user_id . ': ' . $e->getMessage());
		}
	}

	/** Add message ids to one person's refold queue, each once. */
	private static function enqueueFor(int $user_id, array $message_ids): void {
		if (!count($message_ids)) {
			return;
		}
		$bk = (new MultiInboundMailboxSearchIndex(array('user_id' => $user_id)))->first();
		if ($bk === null) {
			return; // no index yet — a first search rebuilds and folds these ids
		}
		$ids = json_decode((string)$bk->get('imi_refold_ids'), true);
		$ids = array_merge(is_array($ids) ? $ids : array(), $message_ids);
		$bk->set('imi_refold_ids', json_encode(array_values(array_unique(array_map('intval', $ids)))));
		$bk->save();
	}

	// ------------------------------------------------------------- internals

	/**
	 * Pre-create the working copy as a 0600 file so SQLite never creates it
	 * under the worker's umask. `x` refuses an existing file: rebuild()
	 * unlinks first, so one that is there is another process's, and it is an
	 * error, not a chmod. It is created
	 * 0600 (umask 0077), never wider for a moment: an fd opened on a readable
	 * file keeps reading the inode after a later chmod, and SQLite writes
	 * plaintext into this one.
	 */
	private static function createPrivateFile(string $path): void {
		$previous = umask(0077);
		try {
			$fh = @fopen($path, 'x');
		} finally {
			umask($previous);
		}
		if ($fh === false) {
			throw new MailboxIndexException('MailboxIndex: could not create the working copy at ' . $path . '.');
		}
		fclose($fh);
		self::makePrivate($path);
	}

	/** The working copy must be readable by this worker alone. */
	private static function makePrivate(string $path): void {
		if (!@chmod($path, 0600) || (fileperms($path) & 0777) !== 0600) {
			@unlink($path);
			throw new MailboxIndexException('MailboxIndex: could not make the working copy private at ' . $path . '.');
		}
	}

	private function tryOpenDb(string $path): ?SQLite3 {
		try {
			$db = new SQLite3($path, SQLITE3_OPEN_READWRITE);
			$db->busyTimeout(self::BUSY_TIMEOUT_MS);
			$check = $db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='mailfts'");
			if ($check !== 'mailfts' || intval($db->querySingle('PRAGMA user_version')) !== self::FORMAT) {
				// Not ours, or an older shape — refused so the caller rebuilds.
				$db->close();
				return null;
			}
			return $db;
		} catch (Throwable $e) {
			return null;
		}
	}

	/**
	 * Restore the /dev/shm working copy from the persisted sealed index. False
	 * if there is none / it fails to open — the caller then rebuild()s.
	 *
	 * Streams from the fixed path straight to the /dev/shm working path, so
	 * restore memory is bounded by a chunk, never by the index. Anything that
	 * is not this build's format — a missing file, a file that is not a sealed
	 * container, a stamp from another shape — is refused here, which is
	 * just the disposable-cache contract: the caller rebuilds from the sealed
	 * message rows and the next persist writes the current format.
	 */
	private function restoreFromBlob(int $user_id, VaultKey $key): bool {
		$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$sealed_key = $bookkeeping->get('imi_sealed_key');
		if (!$sealed_key) {
			return false;
		}
		if (intval($bookkeeping->get('imi_format')) !== self::FORMAT) {
			// Another shape (or a legacy blob with no stamp): refused before a
			// byte is decrypted — restoring hundreds of megabytes into /dev/shm
			// only to find the wrong table underneath is the one thing the
			// format stamp exists to avoid. The caller rebuilds.
			return false;
		}
		$src = $this->blobPath($user_id);
		if (!is_file($src) || !SealedFileContainer::looksSealed($src)) {
			return false;
		}
		try {
			$crypto = new VaultCrypto();
			$dek = $crypto->openItemDek((string)$sealed_key, $key);
			$crypto->openFieldFile($src, $this->shmPath($user_id), $dek, $this->blobAd($user_id));
			// Before the first open: SQLite's -journal/-wal inherit this mode.
			self::makePrivate($this->shmPath($user_id));
		} catch (VaultLockedException $e) {
			throw $e; // the window ended under the open: locked, not a bad blob to rebuild over
		} catch (Throwable $e) {
			error_log('MailboxIndex: restoreFromBlob failed for user ' . $user_id . ' (rebuilding): ' . $e->getMessage());
			return false;
		}
		if ($this->tryOpenDb($this->shmPath($user_id)) === null) {
			return false;
		}

		// The blob can lag the mark (folding checkpoints the mark per batch,
		// persisting per chunk), so the mark must follow the copy just restored
		// or the gap between blob-time and mark-time would never be folded. A
		// legacy blob (coverage never recorded) was persisted only after a
		// complete fold, when blob and mark agreed — the mark stands.
		$blob_mark = $bookkeeping->get('imi_blob_high_water');
		if ($blob_mark !== null && $blob_mark !== ''
				&& intval($blob_mark) !== intval($bookkeeping->get('imi_fts_high_water'))) {
			$fresh = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
			$fresh->set('imi_fts_high_water', intval($blob_mark));
			$fresh->save();
		}
		return true;
	}

	/**
	 * Seal-after-fold: seal the /dev/shm file path-to-path (memory bounded by
	 * a chunk at any index size) into this user's one persisted path.
	 *
	 * Never throws. The persisted blob is a restore shortcut for the next
	 * unlock, not the index itself — the working copy in /dev/shm is already
	 * folded and searchable by the time this runs, and everything here is
	 * reconstructible from the sealed message rows. A failure to write the
	 * shortcut (storage misconfigured, disk full, quota) costs one slower
	 * unlock later; it must never take down the search that triggered it.
	 *
	 * @return bool false only on that swallowed failure — fold() keeps
	 *              processed refolds queued until a persist has carried them,
	 *              so a restore of the old blob cannot revive a stale entry.
	 */
	private function persist(int $user_id): bool {
		try {
			$this->persistOrThrow($user_id);
			return true;
		} catch (Throwable $e) {
			error_log('MailboxIndex: persist failed for user ' . $user_id
				. ' (index still searchable, next unlock rebuilds): ' . $e->getMessage());
			return false;
		}
	}

	private function persistOrThrow(int $user_id): void {
		$path = $this->shmPath($user_id);
		if (!file_exists($path)) {
			return;
		}
		$vault = UserEncryptionVault::loadForUser($user_id);
		if (!$vault) {
			return;
		}

		$crypto = new VaultCrypto();
		$dek = $crypto->newItemDek();
		$sealed_key = $crypto->sealItemDek($dek, (string)$vault->get('uev_public_key'));

		$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$old_fil_id = intval($bookkeeping->get('imi_fil_file_id'));

		// Seal to this user's temp name and rename it over their one blob. The
		// name is derived from the user id, so a persist interrupted anywhere
		// leaves at most that one temp file to overwrite next time — there is
		// no name a second copy could take.
		self::ensureBlobDir();
		$tmp = $this->blobTmpPath($user_id);
		if (is_file($tmp)) {
			@unlink($tmp);   // a previous persist died mid-seal; its bytes are worthless
		}
		try {
			$crypto->sealFieldFile($path, $tmp, $dek, $this->blobAd($user_id));
			// Before it is visible under its real name: the site's own user and
			// group read it, nobody else.
			@chmod($tmp, 0660);
			if (!@rename($tmp, $this->blobPath($user_id))) {
				throw new MailboxIndexException('MailboxIndex: could not move the sealed index into place at '
					. $this->blobPath($user_id) . '.');
			}
		} finally {
			if (is_file($tmp)) {
				@unlink($tmp);
			}
		}

		// Nothing names a File any more. Saved BEFORE the old File is deleted,
		// because while the row still points at it the File's delete runs a
		// deletion rule against this row — and on a node whose rules predate
		// this change that rule is a cascade, which would take the owner's
		// sealed key and marks with the File.
		$bookkeeping->set('imi_fil_file_id', null);
		$bookkeeping->set('imi_sealed_key', $sealed_key);
		$bookkeeping->set('imi_format', self::FORMAT);
		// What the sealed file covers. The fold checkpointed the mark before
		// this ran (and holds the fold lock), so the working copy just sealed
		// contains everything at or below it.
		$bookkeeping->set('imi_blob_high_water', intval($bookkeeping->get('imi_fts_high_water')));
		$bookkeeping->save();

		// Transition: this owner's index used to be a File. The bytes are now at
		// the path, so the File is dead weight — but its delete is best-effort,
		// because a persist that already succeeded must not fail over cleanup.
		if ($old_fil_id > 0) {
			self::deleteLegacyFile($old_fil_id, $user_id);
		}
	}

	/**
	 * Delete a File that used to hold a user's persisted index. Never throws —
	 * the persist it follows has already succeeded — but never silent either:
	 * a delete that cannot happen is exactly the failure that filled a disk
	 * with ten weeks of copies before anyone saw it
	 * (incidents/2026-09-22-jeremytunnell-full-backup-enospc.md).
	 */
	private static function deleteLegacyFile(int $fil_id, int $user_id): void {
		try {
			$file = new File($fil_id, TRUE);
			if ($file->key) {
				$file->permanent_delete();
			}
		} catch (Throwable $e) {
			error_log('MailboxIndex: could not delete the superseded index File ' . $fil_id
				. ' for user ' . $user_id . ' (it is now a stray): ' . $e->getMessage());
		}
	}

	/** Remove a user's persisted index and any temp file left beside it. */
	public static function removePersisted(int $user_id): void {
		$base = self::blobDir() . '/' . $user_id . '.bin';
		foreach (array_merge(array($base), (array)glob($base . '.tmp*')) as $path) {
			if (is_file($path) && !@unlink($path)) {
				error_log('MailboxIndex: could not remove the persisted index at ' . $path . '.');
			}
		}
	}

	/** The blob directory, created on first use. Group-writable and setgid:
	 *  php-fpm and the CLI both persist, exactly as they both write uploads/,
	 *  and on a box where those are two accounts the setgid bit is what keeps
	 *  each one able to read what the other sealed. */
	private static function ensureBlobDir(): void {
		$dir = self::blobDir();
		if (is_dir($dir)) {
			return;
		}
		if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new MailboxIndexException('MailboxIndex: could not create the index directory at ' . $dir . '.');
		}
		@chmod($dir, 02770);
	}

	/**
	 * Fold messages newer than $since_id belonging to $user_id's single-owner
	 * mailboxes into the (already-open) /dev/shm working copy, checkpointing
	 * the high-water mark after each FOLD_BATCH-sized batch. Reads content the
	 * same way a viewer would (InboundEmailMessage::get(), routed through the
	 * sealed-field hook), so it works identically for sealed and never-sealed
	 * rows.
	 *
	 * Every id is delete-then-insert, so folding the same id twice is
	 * harmless — which is what lets the mark checkpoint mid-backlog and a cut
	 * fold resume. A write that FAILS stops the pass with the mark at the last
	 * contiguous success: the mark never advances past a message that is not
	 * actually in the index.
	 *
	 * $deadline (microtime(true) value) is checked between messages; null runs
	 * to completion. Refolds run first — their FTS entries are stale right now,
	 * new rows merely absent.
	 *
	 * @return array{written: bool, complete: bool, folded: int, refolded: int,
	 *               refold_done: array}  refold_done stays queued in
	 *               bookkeeping until fold() confirms a persist carried it —
	 *               see fold().
	 */
	private function foldSince(int $user_id, int $since_id, ?float $deadline = null): array {
		$r = array('written' => false, 'complete' => true, 'folded' => 0, 'refolded' => 0,
			'refold_done' => array());
		$alias_ids = InboundEmailMailboxGrant::alias_ids_for_user($user_id);
		if (!count($alias_ids)) {
			return $r;
		}
		$db = DbConnector::get_instance()->get_db_link();
		$in = implode(',', array_map('intval', $alias_ids));

		// The refold queue: message ids at-or-below the mark that changed after
		// folding. A draft morphs IN PLACE into its Sent row keeping its id
		// (Fix 6), and a pending-parse row gains its content after the mark
		// passed it — neither is ever revisited by the `id > since` main pass;
		// the queue drives an explicit delete-and-reinsert for exactly those ids.
		$bookkeeping = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$refold = json_decode((string)$bookkeeping->get('imi_refold_ids'), true);
		$refold = is_array($refold) ? array_values(array_unique(array_map('intval', $refold))) : array();

		// New rows since the mark. Delete state is deliberately not a condition (see
		// COVERAGE above): a trashed row is indexed like any other and the read scope
		// keeps it out of results. Drafts stay OUT — few, in flux, and opened
		// directly, never searched.
		$stmt = $db->prepare(
			"SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
			 WHERE iem_iea_inbound_email_alias_id IN ($in)
			 AND iem_inbound_email_message_id > ?
			 AND iem_direction IS DISTINCT FROM 'draft'
			 ORDER BY iem_inbound_email_message_id ASC");
		$stmt->execute(array($since_id));
		$ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

		if (!count($ids) && !count($refold)) {
			return $r; // nothing to fold and nothing queued — the early-out
		}

		// Which refold ids are still indexable (the row exists, non-draft, in the
		// user's scope) — the rest are only deleted from the FTS table. A purged
		// message fails this check because its row is gone, which is how the stale
		// entry gets dropped.
		$refold_valid = array();
		if (count($refold)) {
			$rin = implode(',', array_map('intval', $refold));
			$rstmt = $db->prepare(
				"SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages
				 WHERE iem_inbound_email_message_id IN ($rin)
				 AND iem_iea_inbound_email_alias_id IN ($in)
				 AND iem_direction IS DISTINCT FROM 'draft'");
			$rstmt->execute();
			$refold_valid = array_flip(array_map('intval', $rstmt->fetchAll(PDO::FETCH_COLUMN)));
		}

		$shm = new SQLite3($this->shmPath($user_id));
		$shm->busyTimeout(self::BUSY_TIMEOUT_MS);
		$insert = $shm->prepare('INSERT INTO mailfts (rowid, content) VALUES (:id, :content)');
		$delete = $shm->prepare('DELETE FROM mailfts WHERE rowid = :id');

		// Drop the id's FTS row (rows, in a copy damaged by a pre-checkpoint
		// build), then re-insert when it has indexable content. False on a
		// failed SQLite write — the caller stops rather than skips, because a
		// skipped id behind an advancing mark would be silently unsearchable.
		$fold_one = function (int $id, bool $reinsert) use ($insert, $delete): bool {
			$delete->bindValue(':id', $id, SQLITE3_INTEGER);
			$ok = $delete->execute() !== false;
			$delete->reset();
			if (!$ok || !$reinsert) {
				return $ok;
			}
			$content = $this->rowContent($id);
			if ($content === null) {
				return true; // row gone, sealed away, or pending parse — nothing to index
			}
			$insert->bindValue(':id', $id, SQLITE3_INTEGER);
			$insert->bindValue(':content', $content, SQLITE3_TEXT);
			$ok = $insert->execute() !== false;
			$insert->reset();
			return $ok;
		};

		// Refold pass: stale entries first. Each chunk's messages are loaded
		// ahead so their HTML-only bodies read through one subprocess.
		foreach (array_chunk($refold, self::PRIME_CHUNK) as $chunk) {
			$this->prime(array_values(array_filter($chunk, function ($id) use ($refold_valid) {
				return isset($refold_valid[$id]);
			})));
			foreach ($chunk as $id) {
				if ($deadline !== null && microtime(true) >= $deadline) {
					$r['complete'] = false;
					break 2;
				}
				if (!$fold_one($id, isset($refold_valid[$id]))) {
					error_log('MailboxIndex: fold stopped for user ' . $user_id
						. ' — SQLite write failed on refold id ' . $id);
					$r['complete'] = false;
					break 2;
				}
				$r['refold_done'][] = $id;
				$r['written'] = true;
				$r['refolded']++;
				$r['folded']++;
			}
		}
		$this->primed = array();

		// Main pass: the new rows since the mark, skipping any refolded moments
		// ago. The mark checkpoints only on whole batches — every id at or
		// below it made it into the working copy.
		if ($r['complete']) {
			$refolded_now = array_flip($r['refold_done']);
			$last_ok = $since_id;
			$n = 0;
			foreach (array_chunk($ids, self::PRIME_CHUNK) as $chunk) {
				$this->prime(array_values(array_filter($chunk, function ($id) use ($refolded_now) {
					return !isset($refolded_now[$id]);
				})));
				foreach ($chunk as $id) {
					if ($deadline !== null && microtime(true) >= $deadline) {
						$r['complete'] = false;
						break 2;
					}
					if (!isset($refolded_now[$id])) {
						if (!$fold_one($id, true)) {
							error_log('MailboxIndex: fold stopped for user ' . $user_id
								. ' — SQLite write failed on message id ' . $id);
							$r['complete'] = false;
							break 2;
						}
						$r['written'] = true;
						$r['folded']++;
					}
					$last_ok = $id;
					if (++$n % self::FOLD_BATCH === 0) {
						$this->checkpointMark($user_id, $last_ok);
					}
				}
			}
			$this->primed = array();
			$this->checkpointMark($user_id, $last_ok);
		}
		$shm->close();
		return $r;
	}

	/**
	 * Advance the high-water mark. Fresh-loads the row and writes only the
	 * mark, so a concurrent enqueueRefold() save is not clobbered; never moves
	 * it backwards (only restoreFromBlob may, deliberately, when the restored
	 * copy covers less than the mark claimed).
	 */
	private function checkpointMark(int $user_id, int $mark): void {
		$bk = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		if ($mark > intval($bk->get('imi_fts_high_water'))) {
			$bk->set('imi_fts_high_water', $mark);
			$bk->save();
		}
	}

	/**
	 * Remove processed ids from the stored refold queue, preserving whatever
	 * was enqueued while the fold ran.
	 */
	private function checkpointQueue(int $user_id, array $processed_ids): void {
		$bk = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$stored = json_decode((string)$bk->get('imi_refold_ids'), true);
		$stored = is_array($stored) ? array_map('intval', $stored) : array();
		$remaining = array_values(array_diff($stored, array_map('intval', $processed_ids)));
		$bk->set('imi_refold_ids', count($remaining) ? json_encode($remaining) : null);
		$bk->save();
	}

	/**
	 * Is there fold work owed for this user? Cheap, indexed, no decrypt — it
	 * runs on every vault heartbeat via the 'mailbox_fts_fold' deferred-work
	 * consumer (bootstrap.php). False when no bookkeeping row exists: the row
	 * is created by the first search, so an owner who never searches never
	 * pays for index building.
	 */
	public static function hasBacklog(int $user_id): bool {
		if ($user_id <= 0) {
			return false;
		}
		$multi = new MultiInboundMailboxSearchIndex(array('user_id' => $user_id));
		$multi->load();
		if (!$multi->count()) {
			return false;
		}
		$bk = $multi->get(0);
		// With no mailbox there is nothing to fold into: a queue left from one
		// they had waits, and is worked off if they are given one again.
		$alias_ids = InboundEmailMailboxGrant::alias_ids_for_user($user_id);
		if (!count($alias_ids)) {
			return false;
		}
		$refold = json_decode((string)$bk->get('imi_refold_ids'), true);
		if (is_array($refold) && count($refold)) {
			return true;
		}
		$in = implode(',', array_map('intval', $alias_ids));
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT 1 FROM iem_inbound_email_messages
			 WHERE iem_iea_inbound_email_alias_id IN ($in)
			 AND iem_inbound_email_message_id > ?
			 AND iem_direction IS DISTINCT FROM 'draft'
			 LIMIT 1");
		$stmt->execute(array(intval($bk->get('imi_fts_high_water'))));
		return (bool)$stmt->fetchColumn();
	}

	/**
	 * The fold() return value, computed from the data rather than from what
	 * this call happened to do: complete means no rows above the mark and no
	 * queued refolds, however the fold ended (deadline, lost lock race,
	 * aborted write, or clean finish). As in hasBacklog(), a person with no
	 * mailbox owes neither.
	 */
	private function foldStatus(int $user_id, int $folded): array {
		$total = 0;
		$remaining = 0;
		$refolds = 0;
		$bk = InboundMailboxSearchIndex::loadOrCreateForUser($user_id);
		$alias_ids = InboundEmailMailboxGrant::alias_ids_for_user($user_id);
		if (count($alias_ids)) {
			$refold = json_decode((string)$bk->get('imi_refold_ids'), true);
			$refolds = is_array($refold) ? count($refold) : 0;
			$in = implode(',', array_map('intval', $alias_ids));
			$db = DbConnector::get_instance()->get_db_link();
			$stmt = $db->prepare(
				"SELECT count(*),
						count(*) FILTER (WHERE iem_inbound_email_message_id > ?)
				 FROM iem_inbound_email_messages
				 WHERE iem_iea_inbound_email_alias_id IN ($in)
				 AND iem_direction IS DISTINCT FROM 'draft'");
			$stmt->execute(array(intval($bk->get('imi_fts_high_water'))));
			$row = $stmt->fetch(PDO::FETCH_NUM);
			$total = intval($row[0]);
			$remaining = intval($row[1]);
		}
		return array(
			'complete'  => ($remaining === 0 && $refolds === 0),
			'folded'    => $folded,
			'remaining' => $remaining,
			'total'     => $total,
		);
	}

	/** Advisory-lock class for the per-user fold lock (74211-74213 are the mailbox's other three). */
	const FOLD_LOCK_CLASS = 74214;

	/**
	 * The per-user fold lock: one fold at a time, non-blocking. A PostgreSQL
	 * advisory lock rather than a file, so no other local user can take it and
	 * hold a member's index still: the web pool and the CLI both fold (search
	 * request, drain, tests) under different users, which a shared lock file
	 * could only serve by being writable by everyone. Session-scoped, so a
	 * process that dies mid-fold gives it back with its connection.
	 */
	private function acquireFoldLock(int $user_id) {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT pg_try_advisory_lock(?, ?)');
		$q->execute(array(self::FOLD_LOCK_CLASS, $user_id));
		return $q->fetchColumn() ? $user_id : null;
	}

	private function releaseFoldLock($held): void {
		if ($held !== null) {
			$db = DbConnector::get_instance()->get_db_link();
			$db->prepare('SELECT pg_advisory_unlock(?, ?)')->execute(array(self::FOLD_LOCK_CLASS, (int)$held));
		}
	}

	/**
	 * The indexable text for one message id — sender + subject + both bodies +
	 * attachment filenames — read the same way a viewer would (through the
	 * sealed-field hook). Returns null when the row is gone or a decrypt fails
	 * (fold only runs in-window, but never let one row abort the whole fold).
	 *
	 * The HTML body is reduced to its readable text, not merely tag-stripped:
	 * bulk mail carries its stylesheet inside the document, so stripping tags
	 * alone would index every sender's CSS and let a search for "container" or
	 * "font" match hundreds of unrelated messages. What gets indexed is what a
	 * person can see.
	 */
	private function rowContent(int $id): ?string {
		if (array_key_exists($id, $this->primed)) {
			$entry = $this->primed[$id];
			unset($this->primed[$id]);
			if ($entry === null) {
				return null;
			}
			$msg = $entry['msg'];
			$readable = $entry['readable'];
		} else {
			$loaded = $this->loadForIndex($id);
			if ($loaded === null) {
				return null;
			}
			$msg = $loaded[0];
			$readable = MailboxHtmlSanitizer::toReadableText($loaded[1]);
		}
		try {
			return (string)$msg->get('iem_sender') . ' ' . (string)$msg->get('iem_subject') . ' '
				. (string)$msg->get('iem_body_plain') . ' '
				. $readable
				. ' ' . $this->attachmentFilenames($id);
		} catch (VaultLockedException $e) {
			return null;
		}
	}

	/**
	 * One message and its HTML body for indexing, or null when there is
	 * nothing to index: row gone, sealed away, or pending parse.
	 *
	 * @return array{0: InboundEmailMessage, 1: string}|null
	 */
	private function loadForIndex(int $id): ?array {
		$msg = new InboundEmailMessage($id, TRUE);
		if (!$msg->key) {
			return null;
		}
		if ($msg->get('iem_pending_parse')) {
			// The content fields do not exist yet — only the sealed raw blob
			// does. parsePendingMessage() enqueues a refold when they appear,
			// so skipping here never strands the message outside the index.
			return null;
		}
		if (InboundEmailMessage::isBrowserSealed($msg)) {
			// Fortress: sealed to a key only the owner's devices hold. Its search
			// runs on the device over its own sealed search text
			// (specs/client_custody_mail.md § R5); the server index never holds it.
			return null;
		}
		try {
			return array($msg, (string)$msg->get('iem_body_html'));
		} catch (VaultLockedException $e) {
			return null;
		}
	}

	/**
	 * Load a chunk of messages ahead of folding them, and read every HTML-only
	 * body's text through one extraction subprocess. rowContent() then takes
	 * each from here. Cheap when the deadline cuts a chunk short: a few loaded
	 * rows go unfolded and are loaded again next tick.
	 *
	 * @param int[] $ids
	 */
	private function prime(array $ids): void {
		$this->primed = array();
		$html = array();
		foreach ($ids as $id) {
			$loaded = $this->loadForIndex($id);
			if ($loaded === null) {
				$this->primed[$id] = null;
				continue;
			}
			$this->primed[$id] = array('msg' => $loaded[0], 'readable' => '');
			if (trim($loaded[1]) !== '') {
				$html[$id] = $loaded[1];
			}
		}
		foreach (MailboxHtmlSanitizer::toReadableTextMany($html) as $id => $text) {
			$this->primed[$id]['readable'] = $text;
		}
	}

	private function attachmentFilenames(int $message_id): string {
		$db = DbConnector::get_instance()->get_db_link();
		$stmt = $db->prepare('SELECT ima_filename FROM ima_inbound_message_attachments WHERE ima_iem_inbound_email_message_id = ?');
		$stmt->execute(array($message_id));
		return implode(' ', array_filter($stmt->fetchAll(PDO::FETCH_COLUMN)));
	}

	/** AD for the sealed FTS blob itself — bound to the owner, not a message row. */
	private function blobAd(int $user_id): string {
		return 'mail:ftsindex:' . $user_id;
	}

	/**
	 * The query as single words ANDed, split exactly where the index's own
	 * tokenizer (unicode61: letters, digits and private-use characters are word
	 * characters, everything else separates) splits stored text. Each word is
	 * quoted as an FTS5 string so query operators (*, ", (, ), AND, NEAR) in
	 * user input stay literal. A quoted piece must never hold two index words:
	 * "i'm" is the words i and m, and a quoted multi-word piece is a phrase,
	 * which a detail=none table refuses — and with it the whole query.
	 */
	private function sanitizeFtsQuery(string $query): string {
		$tokens = preg_split('/[^\p{L}\p{N}\p{Co}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
		$quoted = array();
		foreach ($tokens ?: array() as $t) {
			$quoted[] = '"' . $t . '"';
		}
		return count($quoted) ? implode(' ', $quoted) : '""';
	}
}
?>
