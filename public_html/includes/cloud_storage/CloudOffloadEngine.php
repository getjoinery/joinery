<?php
/**
 * CloudOffloadEngine — the one shared offload orchestration.
 *
 * The shared per-row offload logic, table-agnostic: it reaches every
 * consumer-specific detail through the StorageProfile seam. The per-row
 * logic — bounded batch, per-row advisory lock, the PUT→reload→flip→delete
 * ordering invariant, the failure-count cap — is the same in every direction.
 *
 * Three directions:
 *   - forward (syncBatch): local rows go to the file store new offloads go to
 *     (CloudStorageDriverFactory::current()); each name is stored under the
 *     store's folder, and the row records the store and the key it went to;
 *   - reverse (reverseBatch): offloaded rows come home, each from the store
 *     its row names;
 *   - move (moveBatch): the rows on an older store are carried to the current
 *     one, each object checked against its own bytes before the row is
 *     re-pointed and the old copy deleted (Move files).
 *
 * A profile whose table also holds rows that are not its own (fbb_file_blobs
 * holds public blobs that never move) scopes the reverse/drain path to its own
 * cloud rows via the optional reverseEligibilityWhere() ownership gate, probed
 * with method_exists().
 *
 * @version 1.13 - dropObjects(): the one way an object nothing names goes, written down first (CloudStorageOrphan, B575)
 * @version 1.12 - one lock for everything that moves, rewrites or removes a row's stored bytes (holdingRow()); a push
 *                no longer guesses by file times whether somebody else did (B565)
 * @version 1.11 - pullHome(): a request brings one file home in the order a tick does, and is on the disk before
 *                the store's copy goes (B572); what is read for that is checked first (fetch())
 * @version 1.10 - a file written again while it was pushed is not offloaded, nor its new bytes removed (B550)
 * @version 1.9 - a file brought back is put in place whole: the backup would take a cut-off one for the newest (B526)
 * @version 1.8 - a size the store does not hold (404) is left out of a pull-back, as of a move; any other
 *                error fails the file in both
 * @version 1.7 - the bytes brought back wait in a folder only the site can read (0700), and the folders they go into are 0755
 * @version 1.6 - a move refuses two stores in one place, and an ETag that is not the bytes' MD5 is checked by
 *                reading the copy back; each table's row locks are a space of their own (lockSpace())
 * @version 1.5 - the file store is a target row (specs/storage_targets.md WP6): a pushed row records the
 *                store and its primary object's full key, a pull-back reads each row's own store and
 *                clears both, and moveBatch() carries a store's rows to the current one

 * @version 1.4 - a row with no bytes on this server is parked at once with the reason, not counted as a
 *                failed push; every failure records why in the profile's last-error column
 * @version 1.3 - one store: the driver is resolved with no visibility argument
 * @version 1.2 - after the flip to cloud, the backup's object store has its say before the local
 *                bytes go (BackupObjects::after_offload): it copies the original to the site's
 *                backup storage when that profile is enabled, and the bytes are unlinked only once
 *                every enabled profile holds the object. With no profile enabled, or a consumer
 *                the store cannot describe, this is the unconditional unlink it always was.
 * @version 1.1
 */


class CloudOffloadEngine {

	const FORWARD_BATCH_LIMIT = 50;
	const REVERSE_BATCH_LIMIT = 25;
	const TIME_BUDGET_SECONDS = 60;
	const FAILED_COUNT_CAP    = 5;
	/** The reason recorded on a row that has nothing on this server to move. */
	const MISSING_BYTES       = 'no bytes on this server';
	/** First key of the per-row pg advisory lock for file blobs — namespaces it
	 *  away from runner-level locks. Exposed so a test can contend on the SAME
	 *  namespace. Every other table has a space of its own (lockSpace()). */
	const ADVISORY_LOCK_NAMESPACE = -42;

	/**
	 * The first key of a table's per-row lock: blob 7 and message 7 are two
	 * rows, so they hold two locks. File blobs keep ADVISORY_LOCK_NAMESPACE;
	 * any other table gets a fixed negative number from its name.
	 */
	public static function lockSpace(string $table): int {
		if ($table === 'fbb_file_blobs') {
			return self::ADVISORY_LOCK_NAMESPACE;
		}
		return -1000 - (int)(crc32($table) % 1000000);
	}

	/**
	 * Do $do while nobody else moves, rewrites or removes the stored bytes of one
	 * row. Whoever does any of these takes this lock: the ticks here, a backup's
	 * copy and release, a restore, and each consumer's own rewrite and delete. A
	 * caller reads the row again inside: what it loaded before the wait may be
	 * old. Waits for the lock, and may be called again inside $do. Returns what
	 * $do returns.
	 */
	public static function holdingRow(string $table, int $id, callable $do) {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_lock(:k1, :k2)");
		$q->execute([':k1' => self::lockSpace($table), ':k2' => $id]);
		$q->closeCursor();
		try {
			return $do();
		} finally {
			self::_unlock($table, $id);
		}
	}

	/** holdingRow() for work that can be left for another time: a row in use is left alone. Returns whether $do was done. */
	public static function holdingFreeRow(string $table, int $id, callable $do): bool {
		if (!self::_lock($table, $id)) {
			return false;
		}
		try {
			$do();
		} finally {
			self::_unlock($table, $id);
		}
		return true;
	}

	// ====================================================================
	// FORWARD — local -> cloud
	// ====================================================================
	public static function syncBatch(StorageProfile $profile, ?CloudFileStore $store = null): array {
		// Production resolves where new offloads go; tests may hand in a store
		// over a mock driver to exercise the orchestration without a bucket.
		if ($store === null) {
			$store = CloudStorageDriverFactory::current();
		}
		if (!$store) {
			return ['status' => 'skipped', 'message' => 'store not enabled'];
		}

		$dblink = DbConnector::get_instance()->get_db_link();

		// Eligible rows: local-stored, not failed-out, plus the profile's gates.
		// driver IS NULL is treated as 'local' so pre-existing rows are eligible
		// without a backfill; failed_count IS NULL is treated as zero.
		$gate = trim($profile->eligibilityWhere());
		$gate_sql = $gate !== '' ? "\n\t\t\t  AND ($gate)" : '';
		$sql = "SELECT {$profile->pkeyColumn()} FROM {$profile->table()}
				WHERE ({$profile->driverColumn()} IS NULL OR {$profile->driverColumn()} = 'local')
				  AND COALESCE({$profile->failedCountColumn()}, 0) < :cap{$gate_sql}
				ORDER BY {$profile->pkeyColumn()} ASC
				LIMIT :lim";
		$q = $dblink->prepare($sql);
		$q->bindValue(':cap', self::FAILED_COUNT_CAP, PDO::PARAM_INT);
		$q->bindValue(':lim', self::FORWARD_BATCH_LIMIT, PDO::PARAM_INT);
		$q->execute();
		$rows = $q->fetchAll(PDO::FETCH_COLUMN, 0);

		$pushed = 0; $failed = 0; $skipped = 0; $missing = 0;
		$started = time();

		foreach ($rows as $id) {
			if ((time() - $started) >= self::TIME_BUDGET_SECONDS) {
				break;
			}
			$id = (int)$id;

			if (!self::_lock($profile->table(), $id)) { $skipped++; continue; }
			try {
				$result = self::_sync_row($profile, $id, $store);
				if ($result === 'pushed')      $pushed++;
				elseif ($result === 'skipped') $skipped++;
				elseif ($result === 'missing') $missing++;
				else                           $failed++;
			} catch (Exception $e) {
				error_log('CloudOffload forward ' . get_class($profile) . ' row ' . $id . ' fatal: ' . $e->getMessage());
				$failed++;
			} finally {
				self::_unlock($profile->table(), $id);
			}
		}

		// A record with no bytes is parked, not failed: it is a fact about the
		// record, not a fault in the run.
		return ['status' => $failed > 0 ? 'error' : 'success',
			'message' => "pushed=$pushed failed=$failed skipped=$skipped" . ($missing > 0 ? " missing=$missing" : '')];
	}

	/**
	 * Sync a single row. Returns 'pushed' | 'failed' | 'skipped' (no work) |
	 * 'missing' (nothing on this server to move; parked with the reason).
	 */
	private static function _sync_row(StorageProfile $profile, int $id, CloudFileStore $store): string {
		$driver = $store->driver;
		if (!$profile->rowExists($id)) {
			return 'skipped';
		}
		// Re-check eligibility under the lock.
		if (!$profile->isEligibleRow($id)) {
			return 'skipped';
		}

		// Build the items to push: original + variants, filtered to what's on
		// disk, each name stored under the store's folder.
		$items = $profile->itemsForRow($id);
		if ($items === null) {
			self::_park_missing($profile, $id);
			return 'missing';
		}
		foreach ($items as $i => $item) {
			$items[$i]['remote_key'] = $store->key((string)$item['name']);
		}

		$pushed_keys = [];
		$put_failed = false;
		$put_err = null;
		foreach ($items as $item) {
			try {
				$driver->put($item['local_path'], $item['remote_key'], $item['content_type']);
				$pushed_keys[] = $item['remote_key'];
			} catch (Exception $e) {
				$put_failed = true;
				$put_err = $e->getMessage();
				break;
			}
		}

		if ($put_failed) {
			self::dropObjects($driver, $store->target_id, $pushed_keys, $profile->table(), $id);
			self::_record_failure($profile, $id, 'push failed: ' . $put_err);
			return 'failed';
		}

		// Reload + re-check eligibility. If the row went ineligible during our
		// push, undo the push and leave it 'local' so the consumer's placement
		// flow can correct it.
		if (!$profile->isEligibleRow($id)) {
			self::dropObjects($driver, $store->target_id, $pushed_keys, $profile->table(), $id);
			return 'skipped';
		}

		// Flip flag, record where the objects went, reset failure counter, then
		// delete local copies.
		$dblink = DbConnector::get_instance()->get_db_link();
		$upd = $dblink->prepare(
			"UPDATE {$profile->table()}
			 SET {$profile->driverColumn()} = 'cloud',
			     {$profile->targetColumn()} = ?,
			     {$profile->remoteKeyColumn()} = ?,
			     {$profile->failedCountColumn()} = 0,
			     {$profile->lastErrorColumn()} = NULL,
			     {$profile->lastAttemptColumn()} = now()
			 WHERE {$profile->pkeyColumn()} = ?"
		);
		$upd->execute([$store->target_id, $items[0]['remote_key'], $id]);

		// Only now may the local bytes go — original + variants — and only if
		// every backup storage that will hold this object already does. The store
		// to the site's own backup storage happens inside this call, under the row lock
		// this tick already holds; a failure there leaves the bytes and the
		// next site run stores it. A row left `cloud` with local bytes is the
		// normal state of a file waiting for a management node's backup.
		if (BackupObjects::after_offload($profile, $id)) {
			foreach ($items as $item) { @unlink($item['local_path']); }
		}

		return 'pushed';
	}

	// ====================================================================
	// REVERSE — cloud -> local
	// ====================================================================
	public static function reverseBatch(StorageProfile $profile, ?CloudStorageDriver $driver = null): array {
		$dblink = DbConnector::get_instance()->get_db_link();

		// Ownership gate: a profile whose table also holds rows that are not
		// its own scopes the reverse/drain to the cloud rows that are. A
		// profile that owns its table outright omits the method → no gate.
		$own = (method_exists($profile, 'reverseEligibilityWhere'))
			? trim($profile->reverseEligibilityWhere()) : '';
		$own_sql = $own !== '' ? " AND ($own)" : '';

		// Total remaining cloud rows for THIS store; if zero, deactivate and exit.
		$count_q = $dblink->query(
			"SELECT COUNT(*) AS c FROM {$profile->table()} WHERE {$profile->driverColumn()} = 'cloud'{$own_sql}");
		$remaining = (int)$count_q->fetch(PDO::FETCH_ASSOC)['c'];
		if ($remaining === 0) {
			return ['status' => 'success', 'message' => 'No cloud rows remain; task deactivated.', 'deactivate' => true];
		}

		// Each row comes home from the store it names, whatever the enabled
		// latch says: pull-back follows a disable. (Tests may inject one mock
		// driver for every row.)
		$batch_q = $dblink->prepare(
			"SELECT {$profile->pkeyColumn()} FROM {$profile->table()}
			 WHERE {$profile->driverColumn()} = 'cloud'{$own_sql}
			   AND COALESCE({$profile->failedCountColumn()}, 0) < :cap
			 ORDER BY {$profile->pkeyColumn()} ASC
			 LIMIT :lim");
		$batch_q->bindValue(':cap', self::FAILED_COUNT_CAP, PDO::PARAM_INT);
		$batch_q->bindValue(':lim', self::REVERSE_BATCH_LIMIT, PDO::PARAM_INT);
		$batch_q->execute();
		$rows = $batch_q->fetchAll(PDO::FETCH_COLUMN, 0);

		$pulled = 0; $failed = 0; $skipped = 0;
		$started = time();

		foreach ($rows as $id) {
			if ((time() - $started) >= self::TIME_BUDGET_SECONDS) {
				break;
			}
			$id = (int)$id;

			if (!self::_lock($profile->table(), $id)) { $skipped++; continue; }
			try {
				$row_driver = $driver ?? CloudStorageDriverFactory::forTarget(self::_target_of($profile, $id));
				if (!$row_driver) {
					self::_record_failure($profile, $id, 'no driver for the file store this row names');
					$failed++;
					continue;
				}
				$result = self::_pull_row($profile, $id, $row_driver);
				if ($result === 'pulled')      $pulled++;
				elseif ($result === 'skipped') $skipped++;
				else                           $failed++;
			} catch (Exception $e) {
				error_log('CloudOffload reverse ' . get_class($profile) . ' row ' . $id . ' fatal: ' . $e->getMessage());
				$failed++;
			} finally {
				self::_unlock($profile->table(), $id);
			}
		}

		return ['status' => $failed > 0 ? 'error' : 'success', 'message' => "pulled=$pulled failed=$failed skipped=$skipped (remaining≈$remaining)"];
	}

	/**
	 * Bring one row home now, for a request that is about to change its bytes or
	 * their place. Waits for the row's lock, which a tick holds for one row's
	 * transfer. Throws with the reason; nothing is lost then, and nothing is
	 * counted against the row. Not inside a transaction: the row must be
	 * committed before the store's copies go.
	 */
	public static function pullHome(StorageProfile $profile, int $id, CloudStorageDriver $driver): void {
		self::holdingRow($profile->table(), $id, function () use ($profile, $id, $driver) {
			self::_bring_home($profile, $id, $driver);
		});
	}

	/** Pull one row back in a tick: a failure is recorded on the row. */
	private static function _pull_row(StorageProfile $profile, int $id, CloudStorageDriver $driver): string {
		try {
			return self::_bring_home($profile, $id, $driver);
		} catch (Exception $e) {
			self::_record_failure($profile, $id, $e->getMessage());
			return 'failed';
		}
	}

	/**
	 * One row home, under its lock. Three phases: (1) pull all bytes to temp,
	 * (2) place into the final local dir + commit DB, (3) delete the store's
	 * copies (dropObjects()). The DB commit precedes the bucket delete (inverse of forward), so a
	 * stop at any point leaves the bytes where the row says. Returns 'pulled' or
	 * 'skipped' (not in the store); throws when it cannot.
	 */
	private static function _bring_home(StorageProfile $profile, int $id, CloudStorageDriver $driver): string {
		if (!$profile->rowExists($id) || self::_driver_flag($profile, $id) !== 'cloud') {
			return 'skipped';
		}

		$target_id = self::_target_of($profile, $id);
		$items = $profile->reverseItemsForRow($id);
		if (empty($items)) {
			throw new RuntimeException('no reverse items enumerated');
		}

		$tmp_dir = sys_get_temp_dir() . '/cloud_reverse_' . $id . '_' . uniqid();
		if (!mkdir($tmp_dir, 0700, true)) {
			throw new RuntimeException('Failed to create temp dir');
		}
		$temp_paths = [];
		$drop_temps = function() use (&$temp_paths, $tmp_dir) {
			foreach ($temp_paths as $p) { if (is_file($p)) @unlink($p); }
			foreach (glob($tmp_dir . '/*', GLOB_ONLYDIR) as $d) { @rmdir($d); }
			@rmdir($tmp_dir);
		};

		// PHASE 1 — pull all keys to temp. The first item is the original.
		try {
			foreach ($items as $i => $item) {
				$temp_paths[$i] = $tmp_dir . '/' . $i . '_' . basename($item['local_path']);
				try {
					self::fetch($driver, (string)$item['remote_key'], $temp_paths[$i]);
				} catch (CloudStorageObjectMissing $e) {
					if ($i === 0) {
						throw $e;
					}
					// A size that was never made was never pushed either.
					unset($items[$i]);
				}
			}
		} catch (Exception $e) {
			$drop_temps();
			throw new RuntimeException('Phase 1 pull failed: ' . $e->getMessage(), 0, $e);
		}

		// PHASE 2 — place into the final local dir + commit DB.
		try {
			foreach ($items as $i => $item) {
				$dest = $item['local_path'];
				$dest_parent = dirname($dest);
				if (!is_dir($dest_parent)) { mkdir($dest_parent, 0755, true); }
				if (!LibraryFunctions::copy_whole($temp_paths[$i], $dest, 0666)) {
					throw new RuntimeException('local copy failed for ' . $item['remote_key']);
				}
			}

			$dblink = DbConnector::get_instance()->get_db_link();
			$dblink->beginTransaction();
			try {
				$upd = $dblink->prepare(
					"UPDATE {$profile->table()}
					 SET {$profile->driverColumn()} = 'local',
					     {$profile->targetColumn()} = NULL,
					     {$profile->remoteKeyColumn()} = NULL,
					     {$profile->failedCountColumn()} = 0,
					     {$profile->lastErrorColumn()} = NULL,
					     {$profile->lastAttemptColumn()} = now()
					 WHERE {$profile->pkeyColumn()} = ?"
				);
				$upd->execute([$id]);
				$dblink->commit();
			} catch (Throwable $e) {
				if ($dblink->inTransaction()) {
					$dblink->rollBack();
				}
				throw new RuntimeException('DB commit failed: ' . $e->getMessage(), 0, $e);
			}
		} catch (Exception $e) {
			// Bucket + DB unchanged (commit rolled back).
			$drop_temps();
			throw new RuntimeException('Phase 2 placement/commit failed: ' . $e->getMessage(), 0, $e);
		}

		// PHASE 3 — the store's copies go. The row is served locally now, whatever the store says.
		self::dropObjects($driver, $target_id, array_column($items, 'remote_key'), $profile->table(), $id);

		$drop_temps();
		return 'pulled';
	}

	// ====================================================================
	// MOVE — one file store -> the current one (Move files)
	// ====================================================================

	/**
	 * Carry a batch of the rows on store $from_id to $to. Per row, under the
	 * row lock: every object is read from the old store, written to the new
	 * one under the new folder, and checked there against the bytes read (size,
	 * and the MD5 the provider reports as its ETag; an ETag that is not a plain
	 * MD5 is checked by reading the object back). Only when every object of
	 * the row checks is the row re-pointed; only then are the old copies
	 * deleted. A row that fails keeps pointing at its old store, which still
	 * holds it, and is tried again on a later tick. Resumable: what is left is
	 * whatever still names the old store.
	 *
	 * @return array ['status', 'message', 'moved', 'failed', 'remaining']
	 */
	public static function moveBatch(StorageProfile $profile, int $from_id, CloudFileStore $to, ?CloudStorageDriver $from_driver = null): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		if ($from_id === $to->target_id) {
			return ['status' => 'skipped', 'message' => 'the store to move from is the current one', 'moved' => 0, 'failed' => 0, 'remaining' => 0];
		}
		// Two stores in one place: a copy would land on the original, and the
		// delete that follows would take the only copy.
		$from_target = new BackupTarget($from_id, TRUE);
		$to_target = new BackupTarget($to->target_id, TRUE);
		if ($from_target->key && $to_target->key && $from_target->overlaps($to_target)) {
			return ['status' => 'error', 'message' => 'the two stores share a bucket and folder; nothing is moved',
				'moved' => 0, 'failed' => 0, 'remaining' => self::rowsOn($profile, $from_id)];
		}
		$from_driver = $from_driver ?? CloudStorageDriverFactory::forTarget($from_id);
		if (!$from_driver) {
			return ['status' => 'error', 'message' => 'no driver for the store to move from', 'moved' => 0, 'failed' => 0, 'remaining' => self::rowsOn($profile, $from_id)];
		}

		$q = $dblink->prepare(
			"SELECT {$profile->pkeyColumn()} FROM {$profile->table()}
			 WHERE {$profile->driverColumn()} = 'cloud' AND {$profile->targetColumn()} = :from
			 ORDER BY {$profile->pkeyColumn()} ASC
			 LIMIT :lim");
		$q->bindValue(':from', $from_id, PDO::PARAM_INT);
		$q->bindValue(':lim', self::REVERSE_BATCH_LIMIT, PDO::PARAM_INT);
		$q->execute();
		$rows = $q->fetchAll(PDO::FETCH_COLUMN, 0);

		$moved = 0; $failed = 0;
		$errors = [];
		$started = time();
		foreach ($rows as $id) {
			if ((time() - $started) >= self::TIME_BUDGET_SECONDS) {
				break;
			}
			$id = (int)$id;
			if (!self::_lock($profile->table(), $id)) { continue; }
			try {
				self::_move_row($profile, $id, $from_id, $from_driver, $to);
				$moved++;
			} catch (Exception $e) {
				$failed++;
				$errors[] = $e->getMessage();
				error_log('CloudOffload move ' . $profile->table() . ' id=' . $id . ': ' . $e->getMessage());
			} finally {
				self::_unlock($profile->table(), $id);
			}
		}
		$remaining = self::rowsOn($profile, $from_id);
		return ['status' => $failed > 0 ? 'error' : 'success',
			'message' => "moved=$moved failed=$failed remaining=$remaining" . ($errors ? ' (' . $errors[0] . ')' : ''),
			'moved' => $moved, 'failed' => $failed, 'remaining' => $remaining];
	}

	/**
	 * One row from the store it names to $to. Throws, leaving the row on its
	 * old store, when any object cannot be read, written or checked.
	 */
	private static function _move_row(StorageProfile $profile, int $id, int $from_id, CloudStorageDriver $from, CloudFileStore $to): void {
		if (self::_driver_flag($profile, $id) !== 'cloud' || self::_target_of($profile, $id) !== $from_id) {
			return; // moved, pulled back or deleted since the batch was read
		}
		$items = $profile->reverseItemsForRow($id);
		if (!$items) {
			throw new RuntimeException('no objects enumerated');
		}
		$tmp_dir = sys_get_temp_dir() . '/cloud_move_' . $id . '_' . uniqid();
		if (!mkdir($tmp_dir, 0700, true)) {
			throw new RuntimeException('could not make a temp dir');
		}
		$written = [];
		try {
			foreach ($items as $i => $item) {
				$tmp = $tmp_dir . '/' . $i;
				try {
					self::fetch($from, (string)$item['remote_key'], $tmp);
				} catch (CloudStorageObjectMissing $e) {
					if ($i === 0) {
						throw $e;
					}
					// A size the old store does not have was never made; the
					// original is what the row is.
					unset($items[$i]);
					continue;
				}
				$new_key = $to->key((string)$item['name']);
				$to->driver->put($tmp, $new_key, (string)($item['content_type'] ?? 'application/octet-stream'));
				$written[] = $new_key;
				self::_check_copy($to->driver, $new_key, $tmp, $tmp_dir . '/' . $i . '.check');
				$items[$i]['new_key'] = $new_key;
				@unlink($tmp);
			}
			// Re-point the row only if it still names the old store.
			$dblink = DbConnector::get_instance()->get_db_link();
			$upd = $dblink->prepare(
				"UPDATE {$profile->table()}
				 SET {$profile->targetColumn()} = ?, {$profile->remoteKeyColumn()} = ?
				 WHERE {$profile->pkeyColumn()} = ? AND {$profile->driverColumn()} = 'cloud' AND {$profile->targetColumn()} = ?");
			$upd->execute([$to->target_id, $items[0]['new_key'], $id, $from_id]);
			if ($upd->rowCount() !== 1) {
				throw new RuntimeException('the row changed while it was being moved');
			}
		} catch (Exception $e) {
			self::dropObjects($to->driver, $to->target_id, $written, $profile->table(), $id);   // the old copy is still the row's
			self::_drop_dir($tmp_dir);
			throw $e;
		}
		self::_drop_dir($tmp_dir);

		// The row names the new copies; the old ones go.
		self::dropObjects($from, $from_id, array_column($items, 'remote_key'), $profile->table(), $id);
	}

	/**
	 * One object into $local, checked against what the store says it holds. For
	 * whoever keeps it in place of the store's copy: one wrong answer must not
	 * become the only copy. Throws when they differ, CloudStorageObjectMissing
	 * when there is no such object.
	 */
	public static function fetch(CloudStorageDriver $driver, string $key, string $local): void {
		$driver->get($key, $local);
		try {
			self::_check_copy($driver, $key, $local, $local . '.check');
		} finally {
			@unlink($local . '.check');
		}
	}

	/**
	 * Is the object at $key in $driver the bytes of $local? Size first; then
	 * the ETag, when it is the MD5 of the bytes (a single-part upload to most
	 * providers). An ETag that is not, whatever its shape (a multipart upload,
	 * or a 32-hex ETag from a bucket encrypted with its own keys), proves
	 * nothing either way, so the object is read back and its SHA-256 compared.
	 */
	private static function _check_copy(CloudStorageDriver $driver, string $key, string $local, string $readback): void {
		$head = $driver->head($key);
		$size = filesize($local);
		if ($head === null || (int)$head['size'] !== (int)$size) {
			throw new RuntimeException('the copy of ' . $key . ' is not the size of the original');
		}
		$etag = strtolower(trim((string)($head['etag'] ?? ''), '"'));
		if (preg_match('/^[0-9a-f]{32}$/', $etag) && hash_equals($etag, md5_file($local))) {
			return;
		}
		$driver->get($key, $readback);
		$same = hash_equals(hash_file('sha256', $local), (string)hash_file('sha256', $readback));
		@unlink($readback);
		if (!$same) {
			throw new RuntimeException('the copy of ' . $key . ' does not hash to the original');
		}
	}

	/** How many of a profile's offloaded rows name a store. */
	public static function rowsOn(StorageProfile $profile, int $target_id): int {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare("SELECT COUNT(*) FROM {$profile->table()}
			WHERE {$profile->driverColumn()} = 'cloud' AND {$profile->targetColumn()} = ?");
		$q->execute([$target_id]);
		return (int)$q->fetchColumn();
	}

	// ====================================================================
	// shared helpers
	// ====================================================================

	/**
	 * Delete from a store the objects that row $id of $table names no more, or
	 * is about to be deleted with. Under the row's lock. Never throws: they are
	 * written down before the store is asked, and the tick finishes what it
	 * refused or what a stop left (CloudStorageOrphan). $driver null: the store's
	 * key cannot be read now.
	 */
	public static function dropObjects(?CloudStorageDriver $driver, int $target_id, array $keys, string $table, int $id): void {
		CloudStorageOrphan::note($target_id, $keys, $table, $id);
		$gone = [];
		$again = true;   // one hiccup is tried again at once; a store that is down does not hold the caller up for every object
		foreach ($keys as $key) {
			try {
				if (!$driver) {
					throw new RuntimeException('no driver for its file store');
				}
				try {
					$driver->delete((string)$key);
				} catch (Exception $e) {
					if (!$again) {
						throw $e;
					}
					$again = false;
					usleep(500000);
					$driver->delete((string)$key);
				}
				$gone[] = $key;
			} catch (Exception $e) {
				CloudStorageOrphan::refused($target_id, (string)$key, $table, $id, $e->getMessage());
			}
		}
		CloudStorageOrphan::forget($target_id, $gone);
	}

	/**
	 * Does row $id of $table name the object at $key in the store $target_id? A
	 * store removed here and added again is another target over the same bucket
	 * and folder: a row of either names the same object. Under the row's lock.
	 */
	public static function rowNames(string $table, int $id, int $target_id, string $key): bool {
		foreach (StorageProfileRegistry::present() as $profile) {
			if ($profile->table() !== $table || self::_driver_flag($profile, $id) !== 'cloud'
					|| !in_array($key, array_column($profile->reverseItemsForRow($id), 'remote_key'), true)) {
				continue;
			}
			$its = self::_target_of($profile, $id);
			if ($its === $target_id || (new BackupTarget($its, TRUE))->overlaps(new BackupTarget($target_id, TRUE))) {
				return true;
			}
		}
		return false;
	}

	/** The store a row names, or 0. */
	private static function _target_of(StorageProfile $profile, int $id): int {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT {$profile->targetColumn()} FROM {$profile->table()} WHERE {$profile->pkeyColumn()} = ?");
		$q->execute([$id]);
		return (int)$q->fetchColumn();
	}

	private static function _drop_dir(string $dir): void {
		foreach (glob($dir . '/*') ?: [] as $f) { if (is_file($f)) @unlink($f); }
		@rmdir($dir);
	}

	/** Read the row's raw driver flag generically. */
	private static function _driver_flag(StorageProfile $profile, int $id): ?string {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT {$profile->driverColumn()} AS d FROM {$profile->table()} WHERE {$profile->pkeyColumn()} = ?");
		$q->execute([$id]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ? $row['d'] : null;
	}

	private static function _record_failure(StorageProfile $profile, int $id, string $message): void {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"UPDATE {$profile->table()}
			 SET {$profile->failedCountColumn()} = COALESCE({$profile->failedCountColumn()}, 0) + 1,
			     {$profile->lastErrorColumn()} = ?,
			     {$profile->lastAttemptColumn()} = now()
			 WHERE {$profile->pkeyColumn()} = ?"
		);
		$q->execute([mb_substr($message, 0, 255), $id]);
		error_log('CloudOffload ' . $profile->table() . ' id=' . $id . ': ' . $message);
	}

	/**
	 * Park a row that has nothing on this server to move: the count goes
	 * straight to the cap so no tick tries again, and the reason says why, so
	 * the page can list it apart from a failed push. Its bytes were gone
	 * before the store was set up; permanently deleting the file releases it.
	 */
	private static function _park_missing(StorageProfile $profile, int $id): void {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"UPDATE {$profile->table()}
			 SET {$profile->failedCountColumn()} = ?,
			     {$profile->lastErrorColumn()} = ?,
			     {$profile->lastAttemptColumn()} = now()
			 WHERE {$profile->pkeyColumn()} = ?"
		);
		$q->execute([self::FAILED_COUNT_CAP, self::MISSING_BYTES, $id]);
		error_log('CloudOffload ' . $profile->table() . ' id=' . $id . ': ' . self::MISSING_BYTES . '; parked');
	}

	/** Per-row advisory lock, in the table's own space (lockSpace()). */
	private static function _lock(string $table, int $id): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_try_advisory_lock(:k1, :k2) AS got");
		$q->execute([':k1' => self::lockSpace($table), ':k2' => $id]);
		$got = $q->fetch(PDO::FETCH_ASSOC);
		$q->closeCursor();
		return !empty($got['got']);
	}

	private static function _unlock(string $table, int $id): void {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_unlock(:k1, :k2)");
		$q->execute([':k1' => self::lockSpace($table), ':k2' => $id]);
		$q->closeCursor();
	}
}
