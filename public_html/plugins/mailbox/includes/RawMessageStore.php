<?php
/**
 * RawMessageStore — inbound mail as a private consumer of the unified offload
 * layer.
 *
 * One class, two hats:
 *
 *   1. The offload layer's StorageProfile (visibility = 'private'), so the
 *      shared CloudOffloadEngine can offload/reverse the raw RFC822 .eml of a
 *      stored push message between the local on-disk store and the platform's
 *      verified-private bucket. The engine owns the PUT→reload→flip→delete
 *      ordering, the failure cap, batching, and the per-row lock; this profile
 *      only declares the iem_ descriptor columns and enumerates the single
 *      .eml object per row.
 *
 *   2. The consumer's request-time byte I/O (write/read/delete), which the
 *      offload layer leaves to each consumer. write() always targets LOCAL —
 *      ingest never blocks on bucket I/O; the engine offloads later, the same
 *      posture as the public-files path.
 *
 * One relative key, two tiers. iem_raw_storage_key is the relative name:
 *
 *     mailbox/{yyyy}/{mm}/{message_id}.eml
 *
 *   - local: under {site_root}/storage/  (via PathHelper::getSiteRoot())
 *   - cloud: under the file store's folder; the row records the store
 *     (iem_raw_bkt_backup_target_id) and the full key it went to
 *     (iem_raw_remote_key), and every read and delete follows them
 *
 * The local store is outside the web root; the cloud tier is a verified-private
 * bucket reached only through the driver's server-side get() — never a public
 * URL.
 *
 * Offloaded mail is in backups the way offloaded files are: backupObjects()
 * names each cloud row as the object 'mailbox/{id}.eml' (BackupObjects), and
 * backupRow() is what a restore puts it back by.
 *
 * @version 1.11 - an offloaded message says about how long it is, sealed or not (B564); writtenSince(): a copy
 *                written after a time is not the one a clean-up is about (B587)
 * @version 1.10 - holding(): a message's raw and its row change together, out of the offload's and the backup's way (B565)
 * @version 1.9.1 - read() checks what a file store answered against what it holds (B594): a raise that got an empty answer
 *                deleted the object, attachments and all
 * @version 1.9 - write() moves the whole copy into place, so a stop part way leaves the one that was there (B525); a backup
 *                object says since when its bytes are what they are, and how long they are (B526)
 * @version 1.8 - columnsFor(): a row whose raw was written again names that copy and no other; removeOffloaded(): the
 *                object it named before goes from the file store (B518)
 * @version 1.7 - remove(): a removal that fails says so, for a caller about to forget where the copy was; isGone():
 *                a copy that is certainly not there, apart from one out of reach for now; an offloaded raw is read and
 *                removed on disk too while it waits there for the backups
 * @version 1.6 - the row records its store and full key; read()/delete() take the row's descriptor
 *                (descriptorOf()); backupObjects()/backupObject()/backupRow(): offloaded mail is in
 *                backups (specs/storage_targets.md WP6)
 * @version 1.5 - lastErrorColumn()
 * @version 1.4 - one store: the driver is resolved with no visibility argument
 * @version 1.3
 */


class RawMessageStoreException extends Exception {}

class RawMessageStore implements StorageProfile {

	const TABLE         = 'iem_inbound_email_messages';
	const CONTENT_TYPE  = 'message/rfc822';

	// =====================================================================
	// StorageProfile — identity (the iem_ descriptor columns)
	// =====================================================================
	public function table(): string            { return self::TABLE; }
	public function pkeyColumn(): string        { return 'iem_inbound_email_message_id'; }
	public function driverColumn(): string      { return 'iem_raw_storage_driver'; }
	public function failedCountColumn(): string { return 'iem_raw_sync_failed_count'; }
	public function lastAttemptColumn(): string { return 'iem_raw_sync_last_attempt'; }
	public function lastErrorColumn(): string   { return 'iem_raw_sync_last_error'; }
	public function targetColumn(): string      { return 'iem_raw_bkt_backup_target_id'; }
	public function remoteKeyColumn(): string   { return 'iem_raw_remote_key'; }

	public function visibility(): string { return 'private'; }

	/**
	 * No extra gate: any 'local' row is offload-eligible. The engine's batch
	 * SELECT already filters to (driver IS NULL OR driver = 'local'), and mail
	 * rows default to 'inline' — so inline / remote / cloud rows are excluded
	 * without an explicit clause here.
	 */
	public function eligibilityWhere(): string { return ''; }

	// =====================================================================
	// StorageProfile — per-row enumeration
	// =====================================================================
	public function rowExists(int $id): bool {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT 1 FROM ' . self::TABLE . ' WHERE iem_inbound_email_message_id = ? LIMIT 1');
		$q->execute([$id]);
		return (bool)$q->fetchColumn();
	}

	public function isEligibleRow(int $id): bool {
		return $this->_driverFlag($id) === 'local';
	}

	/**
	 * FORWARD: the single on-disk .eml to push. Null when the file is missing
	 * (the engine records a failure and retries up to the cap).
	 */
	public function itemsForRow(int $id): ?array {
		$key = $this->_storageKey($id);
		if ($key === '') {
			return null;
		}
		$local_path = self::localPathForKey($key);
		if (!is_file($local_path)) {
			return null; // required bytes missing on disk → engine records a failure
		}
		return [[
			'local_path'   => $local_path,
			'name'         => $key,
			'content_type' => self::CONTENT_TYPE,
		]];
	}

	/**
	 * REVERSE: the same single .eml at the key the row recorded, WITHOUT
	 * needing local bytes (on pull-back none exist yet). local_path is the
	 * final on-disk destination the engine writes to before flipping to 'local'.
	 */
	public function reverseItemsForRow(int $id): array {
		$row = $this->_row($id);
		if (!$row || (string)$row['iem_raw_storage_key'] === '' || (string)$row['iem_raw_remote_key'] === '') {
			return [];
		}
		return [[
			'remote_key'   => (string)$row['iem_raw_remote_key'],
			'name'         => (string)$row['iem_raw_storage_key'],
			'local_path'   => self::localPathForKey((string)$row['iem_raw_storage_key']),
			'content_type' => self::CONTENT_TYPE,
		]];
	}

	// =====================================================================
	// Backup — offloaded mail is stored in backups like offloaded files
	// =====================================================================

	/** The backup object name for a message: namespaced so it can never be a file's stored name. */
	public static function backupName(int $message_id): string {
		return 'mailbox/' . $message_id . '.eml';
	}

	/**
	 * Every offloaded message, as the backup's object store sees it: its
	 * name, the local path its raw occupies while it waits for backup
	 * storage, and where to fetch it from the file store when no local copy
	 * is left (BlobStorageProfile::backupObjects() is the same shape).
	 */
	public function backupObjects(): array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->query(
			"SELECT iem_inbound_email_message_id, iem_raw_storage_key, iem_raw_bkt_backup_target_id, iem_raw_remote_key,
			        iem_raw_sync_last_attempt, iem_raw_sealed, iem_size_bytes
			   FROM " . self::TABLE . " WHERE iem_raw_storage_driver = 'cloud'
			  ORDER BY iem_inbound_email_message_id ASC");
		$out = [];
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[] = $this->describe_for_backup($row);
		}
		return $out;
	}

	/** One message in the shape backupObjects() lists, or null when it is gone or not offloaded. */
	public function backupObject(int $id): ?array {
		$row = $this->_row($id);
		if (!$row || $row['iem_raw_storage_driver'] !== 'cloud') {
			return null;
		}
		return $this->describe_for_backup($row);
	}

	private function describe_for_backup(array $row): array {
		$local = self::localPathForKey((string)$row['iem_raw_storage_key']);
		return [
			'table'        => $this->table(),
			'id'           => (int)$row['iem_inbound_email_message_id'],
			'name'         => self::backupName((int)$row['iem_inbound_email_message_id']),
			'original'     => $local,
			'paths'        => [$local],
			'target_id'    => (int)$row['iem_raw_bkt_backup_target_id'],
			'remote_key'   => (string)$row['iem_raw_remote_key'],
			'content_type' => self::CONTENT_TYPE,
			'visibility'   => $this->visibility(),
			// Lowering a message puts the opened copy under the same name; the next
			// offload brings it. Only an opened one is as long as the message.
			'since'        => (string)$row['iem_raw_sync_last_attempt'],
			'size'         => $row['iem_raw_sealed'] ? 0 : (int)$row['iem_size_bytes'],
			'length'       => (int)$row['iem_size_bytes'],
		];
	}

	/**
	 * The row a backup object name belongs to, for a restore: where its raw
	 * goes on disk and what the store holds of it. Null when the name is not
	 * mail or the restored database has no such message. Mail records no size
	 * or hash of its raw; the index's hash of the ciphertext is the check.
	 */
	public function backupRow(string $name): ?array {
		if (!preg_match('#^mailbox/(\d+)\.eml$#', $name, $m)) {
			return null;
		}
		$row = $this->_row((int)$m[1]);
		if (!$row || (string)$row['iem_raw_storage_key'] === '') {
			return null;
		}
		return [
			'id'         => (int)$row['iem_inbound_email_message_id'],
			'label'      => 'message ' . (int)$row['iem_inbound_email_message_id'],
			'driver'     => (string)$row['iem_raw_storage_driver'],
			'placement'  => self::localPathForKey((string)$row['iem_raw_storage_key']),
			'size'       => 0,
			'sha256'     => '',
			'target_id'  => (int)$row['iem_raw_bkt_backup_target_id'],
			'remote_key' => (string)$row['iem_raw_remote_key'],
		];
	}

	// =====================================================================
	// Request-time byte I/O (per-consumer; not the engine's concern)
	// =====================================================================

	/**
	 * Do $do while nothing offloads, backs up, brings home or releases this
	 * message's raw copy: whoever writes or removes one that a row names, and
	 * then says so on the row, does both in here. A stop in between leaves a row
	 * that names the copy it had. Returns what $do returns.
	 */
	public static function holding(int $message_id, callable $do) {
		return CloudOffloadEngine::holdingRow(self::TABLE, $message_id, $do);
	}

	/**
	 * Write the raw to the LOCAL store and return the descriptor the caller
	 * persists: ['driver' => 'local', 'key' => <relative key>]. Throws
	 * RawMessageStoreException on any filesystem failure so the ingest path can
	 * fall back to an inline write.
	 *
	 * A message that has a copy there gets this one in its place, in one step:
	 * a stop at any point leaves one of the two, whole.
	 */
	public static function write(int $message_id, string $raw): array {
		$key = self::keyFor($message_id);
		$local_path = self::localPathForKey($key);

		$dir = dirname($local_path);
		if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
			throw new RawMessageStoreException('Could not create the local raw-message directory: ' . $dir);
		}
		if (!LibraryFunctions::write_whole($local_path, $raw, 0666)) {
			throw new RawMessageStoreException('Could not write the raw message to: ' . $local_path);
		}

		return ['driver' => 'local', 'key' => $key];
	}

	/**
	 * The columns that make a row name the copy write() has just made, and no
	 * other: not the one it held itself, nor the one in the file store
	 * (removeOffloaded()).
	 */
	public static function columnsFor(array $written): array {
		return [
			'iem_raw_message'              => '',
			'iem_raw_storage_driver'       => $written['driver'],
			'iem_raw_storage_key'          => $written['key'],
			'iem_raw_bkt_backup_target_id' => null,
			'iem_raw_remote_key'           => null,
		];
	}

	/**
	 * A message's raw-storage descriptor: driver, relative key, and for an
	 * offloaded raw the store and full key the row recorded. What read() and
	 * delete() take.
	 */
	public static function descriptorOf($msg): array {
		return [
			'driver'     => (string)$msg->get('iem_raw_storage_driver'),
			'key'        => (string)$msg->get('iem_raw_storage_key'),
			'target_id'  => (int)$msg->get('iem_raw_bkt_backup_target_id'),
			'remote_key' => (string)$msg->get('iem_raw_remote_key'),
		];
	}

	/**
	 * Read the raw bytes for a stored-raw descriptor. 'local' reads the file;
	 * 'cloud' pulls the private object from the store the row names to a
	 * unique temp, returns its bytes, and unlinks the temp (an object the
	 * store lost is read from the local copy, while the backups still wait
	 * for it). What the store answers is checked against what it says it holds
	 * (CloudOffloadEngine::fetch()): a pass that seals a message deletes the
	 * object once it has read it. Throws RawMessageStoreException on any failure (callers — the message accessor
	 * — catch and degrade to "temporarily unavailable"). inline / remote are
	 * resolved by the accessor, not here.
	 */
	public static function read(array $raw): string {
		$driver = (string)($raw['driver'] ?? '');
		$key = (string)($raw['key'] ?? '');
		if ($driver === 'local') {
			$local_path = self::localPathForKey($key);
			if (!is_file($local_path)) {
				throw new RawMessageStoreException('Local raw message is missing: ' . $local_path);
			}
			$bytes = @file_get_contents($local_path);
			if ($bytes === false) {
				throw new RawMessageStoreException('Could not read the local raw message: ' . $local_path);
			}
			return $bytes;
		}

		if ($driver === 'cloud') {
			$cloud = CloudStorageDriverFactory::forTarget((int)($raw['target_id'] ?? 0));
			$remote_key = (string)($raw['remote_key'] ?? '');
			if (!$cloud || $remote_key === '') {
				throw new RawMessageStoreException('The file store this message is in is not reachable for a cloud raw read.');
			}
			$tmp = tempnam(sys_get_temp_dir(), 'iem_raw_');
			if ($tmp === false) {
				throw new RawMessageStoreException('Could not allocate a temp file for a cloud raw read.');
			}
			try {
				try {
					CloudOffloadEngine::fetch($cloud, $remote_key, $tmp);
				} catch (CloudStorageObjectMissing $e) {
					if ($key === '' || !@copy(self::localPathForKey($key), $tmp)) {
						throw $e;
					}
				}
				$bytes = @file_get_contents($tmp);
				if ($bytes === false) {
					throw new RawMessageStoreException('Could not read the pulled cloud raw message.');
				}
				return $bytes;
			} finally {
				@unlink($tmp);
			}
		}

		throw new RawMessageStoreException('read() called for non-stored-raw driver: ' . $driver);
	}

	/**
	 * Remove the stored raw a descriptor (descriptorOf()) names, everywhere it
	 * is: 'local' the file; 'cloud' the private object in the store the row
	 * names, and the local copy that waits there for the backups. inline and
	 * remote are no-ops (no platform-owned object to reclaim).
	 *
	 * Throws RawMessageStoreException when a copy may still be there, so a
	 * caller that is about to forget where it was does not. A copy that is
	 * already gone is a removal that worked.
	 */
	public static function remove(array $raw): void {
		$driver = (string)($raw['driver'] ?? '');
		$key = (string)($raw['key'] ?? '');
		if ($driver !== 'local' && $driver !== 'cloud') {
			return;
		}
		$local_path = $key !== '' ? self::localPathForKey($key) : '';
		foreach ($local_path !== '' ? (glob($local_path . '.*.part') ?: []) : [] as $part) {
			@unlink($part);   // of a write() that was stopped
		}
		$left = $local_path !== '' && !@unlink($local_path)
			&& ($driver === 'local' ? !self::localCopyGone($local_path) : is_file($local_path));
		if ($driver === 'cloud') {
			$remote_key = (string)($raw['remote_key'] ?? '');
			$cloud = CloudStorageDriverFactory::forTarget((int)($raw['target_id'] ?? 0));
			if (!$cloud || $remote_key === '') {
				throw new RawMessageStoreException('no driver for its file store at delete');
			}
			try {
				$cloud->delete($remote_key);
			} catch (Exception $e) {
				throw new RawMessageStoreException($e->getMessage(), 0, $e);
			}
		}
		if ($left) {
			throw new RawMessageStoreException('the file ' . $local_path . ' could not be removed');
		}
	}

	/**
	 * remove() for a copy that message $message_id names no more, or is about to
	 * be deleted with: never throws. An object its file store would not delete is
	 * asked for again later (CloudStorageOrphan); a file that would not go is logged.
	 */
	public static function delete(array $raw, int $message_id): void {
		$driver = (string)($raw['driver'] ?? '');
		if ($driver !== 'local' && $driver !== 'cloud') {
			return;
		}
		$remote_key = $driver === 'cloud' ? (string)($raw['remote_key'] ?? '') : '';
		if ($remote_key !== '') {
			$target_id = (int)($raw['target_id'] ?? 0);
			CloudOffloadEngine::dropObjects(CloudStorageDriverFactory::forTarget($target_id), $target_id, [$remote_key], self::TABLE, $message_id);
		}
		if ((string)($raw['key'] ?? '') === '') {
			return;   // no copy here
		}
		$path = self::localPathForKey((string)$raw['key']);
		if ($driver === 'cloud' && !is_file($path)) {
			return;   // in the file store alone
		}
		try {
			self::remove(['driver' => 'local'] + $raw);
		} catch (RawMessageStoreException $e) {
			error_log('[RawMessageStore] message ' . $message_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * Delete the object a row named in the file store before it was given
	 * another copy (columnsFor()); $raw is its descriptor from then. Best effort,
	 * as delete() is. Under the offload's lock on the row, and only while the row
	 * does not name that object: the next offload may put the new copy there.
	 */
	public static function removeOffloaded(int $message_id, array $raw): void {
		if ((string)($raw['driver'] ?? '') !== 'cloud') {
			return;
		}
		self::holding($message_id, function () use ($message_id, $raw) {
			$row = (new self())->_row($message_id);
			if (!$row || (string)$row['iem_raw_remote_key'] !== (string)$raw['remote_key']
					|| (int)$row['iem_raw_bkt_backup_target_id'] !== (int)$raw['target_id']) {
				self::delete(['key' => ''] + $raw, $message_id);
			}
		});
	}

	/**
	 * Is the stored raw a descriptor names certainly gone? False whenever it is
	 * there, or may only be out of reach: the caller is about to give up on it,
	 * and a wrong yes would lose the pointer to a message in the clear.
	 */
	public static function isGone(array $raw): bool {
		$driver = (string)($raw['driver'] ?? '');
		$key = (string)($raw['key'] ?? '');
		if ($key === '') {
			return false;
		}
		if ($driver === 'local') {
			return self::localCopyGone(self::localPathForKey($key));
		}
		$remote_key = (string)($raw['remote_key'] ?? '');
		if ($driver !== 'cloud' || $remote_key === '' || is_file(self::localPathForKey($key))) {
			return false;
		}
		$cloud = CloudStorageDriverFactory::forTarget((int)($raw['target_id'] ?? 0));
		return $cloud !== null && self::cloudCopyGone($cloud, $remote_key);
	}

	/**
	 * Was the file at $path written after $time, as a row holds it? A file's time
	 * is a whole second here: one written in the second of $time may have been
	 * written after it, and counts as such.
	 */
	public static function writtenSince(string $path, string $time): bool {
		clearstatcache(true, $path);
		$written = $time !== '' ? @filemtime($path) : false;
		if ($written === false) {
			return false;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT to_timestamp(?)::timestamp(6) >= date_trunc('second', ?::timestamp(6))");
		$q->execute(array($written, $time));
		return (bool)$q->fetchColumn();
	}

	/**
	 * Is this file certainly gone? Yes only when its folder is there, can be
	 * listed, and does not list it. A folder that is missing or refused may be
	 * a disk that is not mounted.
	 */
	public static function localCopyGone(string $path): bool {
		clearstatcache(true, $path);
		$names = @scandir(dirname($path));
		return is_array($names) && !in_array(basename($path), $names, true);
	}

	/**
	 * Is this object certainly gone? Yes only when the store answers that there
	 * is no such object and still answers for its bucket: a bucket that is gone
	 * or was never this one says the same of every key.
	 */
	public static function cloudCopyGone(CloudStorageDriver $cloud, string $remote_key): bool {
		$tmp = tempnam(sys_get_temp_dir(), 'iem_raw_');
		if ($tmp === false) {
			return false;
		}
		try {
			$cloud->get_range($remote_key, $tmp, 0, 0);
			return false;
		} catch (CloudStorageObjectMissing $e) {
			return !empty($cloud->ping()['ok']);
		} catch (Throwable $e) {
			return false;
		} finally {
			@unlink($tmp);
		}
	}

	// =====================================================================
	// Key scheme + tier bases
	// =====================================================================

	/**
	 * The tier-invariant relative key for a message:
	 *     mailbox/{yyyy}/{mm}/{message_id}.eml
	 * sharded by the row's received-month. Used only at write time; every later
	 * tier reads the persisted iem_raw_storage_key.
	 */
	public static function keyFor(int $message_id): string {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT COALESCE(to_char(iem_received_time, \'YYYY-MM\'), to_char(now(), \'YYYY-MM\')) AS ym
			   FROM ' . self::TABLE . ' WHERE iem_inbound_email_message_id = ?');
		$q->execute([$message_id]);
		$ym = (string)($q->fetchColumn() ?: gmdate('Y-m'));
		$yyyy = substr($ym, 0, 4);
		$mm   = substr($ym, 5, 2);
		return 'mailbox/' . $yyyy . '/' . $mm . '/' . $message_id . '.eml';
	}

	/** The LOCAL tier base — {site_root}/storage/ (sibling of uploads/, backups/). */
	public static function localBase(): string {
		return rtrim(PathHelper::getSiteRoot(), '/') . '/storage/';
	}

	/** Absolute local filesystem path for a relative key. */
	public static function localPathForKey(string $key): string {
		return self::localBase() . ltrim($key, '/');
	}

	// =====================================================================
	// internals
	// =====================================================================

	/** The row's storage columns, or null. */
	private function _row(int $id): ?array {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT iem_inbound_email_message_id, iem_raw_storage_driver, iem_raw_storage_key,
			        iem_raw_bkt_backup_target_id, iem_raw_remote_key,
			        iem_raw_sync_last_attempt, iem_raw_sealed, iem_size_bytes
			   FROM ' . self::TABLE . ' WHERE iem_inbound_email_message_id = ?');
		$q->execute([$id]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	}

	private function _driverFlag(int $id): ?string {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT iem_raw_storage_driver FROM ' . self::TABLE . ' WHERE iem_inbound_email_message_id = ?');
		$q->execute([$id]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ? ($row['iem_raw_storage_driver'] ?? null) : null;
	}

	private function _storageKey(int $id): string {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT iem_raw_storage_key FROM ' . self::TABLE . ' WHERE iem_inbound_email_message_id = ?');
		$q->execute([$id]);
		return (string)($q->fetchColumn() ?: '');
	}
}
