<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

/**
 * A new version refused because the file moved past what its uploader based
 * the edit on (FileVersion::save_new_content's guard). `reason` is the refusal
 * reason the API answers with: head_moved for content, moved_since for an
 * encrypted file's metadata (its name), level_changing for a file whose level
 * or key wrapping changed since the bytes were made for it (answered 409: asked
 * again, the upload is made for the file as it then is). The head is read after
 * the refusal, so the client can take it as the change feed would have told it.
 *
 * A level change that finds the head moved under it throws the same, as
 * head_moved: nothing was written, and its next pass converts the new head.
 * A save into a file deleted for good since its caller loaded it throws it as
 * gone, answered as the upload's own check of the file answers (forbidden,
 * standing).
 */
class FileHeadMovedException extends Exception {
	public $reason;
	public $file_id;

	public function __construct($reason, $file_id) {
		$messages = array(
			'moved_since'    => 'That file has been renamed since this version was saved.',
			'level_changing' => 'That file\'s protection level changed while this version was being stored. Try again.',
			'gone'           => 'You can no longer update that file.',
		);
		parent::__construct(isset($messages[$reason]) ? $messages[$reason] : 'That file has changed since this version was based on it.');
		$this->reason = $reason;
		$this->file_id = (int)$file_id;
	}

	/** The refusal's data: the reason and the head as it stands now. */
	public function refusal_data() {
		if ($this->reason === 'gone') {
			return array('reason' => 'forbidden', 'file_id' => $this->file_id, 'standing' => true);
		}
		require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
		DriveHelper::forget_sync_meta($this->file_id);
		$meta = DriveHelper::sync_meta_for($this->file_id);
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare('SELECT b.fbb_size_bytes FROM fil_files f JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id WHERE f.fil_file_id = ?');
		$q->execute(array($this->file_id));
		$size = $q->fetchColumn();
		$data = array(
			'reason'         => $this->reason,
			'file_id'        => $this->file_id,
			'head_sha256'    => $meta['content_sha256'],
			'head_size'      => $size === false ? null : (int)$size,
			'head_change_id' => (int)$meta['head_change_id'],
		);
		if ($this->reason === 'level_changing') {
			$data['http_status'] = 409;
		}
		return $data;
	}
}

/**
 * FileVersion — prior content of a Drive file (fvr_file_versions).
 *
 * Each row pins one historical blob for a file. Saving new content demotes the
 * current head blob to a version and repoints the file at the freshly ingested
 * blob; restoring swaps the roles back. Blob reference counts are code-managed
 * here (the blob-layer contract): a version row IS a reference to its blob, so
 * demotion transfers the head's reference to the new version (no count change),
 * and pruning / permanent delete release it.
 *
 * A version's reference is released only by the write that removes its row,
 * under the file's row hold: whoever finds the row already gone releases
 * nothing. Blobs are shared (dedup), so one released twice is taken from
 * another file still pointing at it.
 *
 * @version 1.6.1 - the level_changing refusal also refuses a copy that was handed another level or key since it
 *                  was loaded (File::level_moved()): its bytes may be for either (card 439)
 * @version 1.6.0 - save_new_content and replace_head_content refuse (level_changing) a file whose level or key
 *                  wrapping is not what the caller's copy was loaded with, under the row hold; a sealed
 *                  version's plaintext size is written with its head (B670); fvr_plain_size_bytes: a version
 *                  keeps the plaintext size its head had, and a restore puts it back on the row (B672);
 *                  save_new_content refuses (gone) a file deleted for good since its caller loaded it: no version
 *                  row is left behind and the caller gives back the new blob (B667)
 * @changelog 1.5.0 - delete_versions: the owner deletes one old version or all
 *                  of them; prune, restore and permanent_delete release a
 *                  version's blob only when they remove its row (B666)
 * @changelog 1.4.0 - retained_depth: a tierless owner and a tier with no depth
 *                  set keep the declared default (50); a file over
 *                  drive_large_file_bytes keeps at most
 *                  drive_large_file_versioning_depth (5)
 * @changelog 1.3.0 - replace_head_content: a later save of one editing session
 *                  replaces the head it wrote, adding no version
 *                  (specs/cloud_drive_office_suite.md §4.3)
 * @changelog 1.2.1 - a write that meets a PHP Error part way through rolls its
 *                  transaction back as it does on an Exception (B14)
 * @changelog 1.2.0 - save_new_metadata: an encrypted rename writes its blob
 *                  under the same row hold as a version, checked against the
 *                  blob as stored (B11)
 * @changelog 1.1.0 - save_new_content takes a guard (the head and encrypted
 *                  metadata the uploader based its edit on): a head that moved
 *                  refuses with FileHeadMovedException, and content the head
 *                  already holds writes no version (B10)
 */
class FileVersion extends SystemBase {
	public static $prefix = 'fvr';
	public static $tablename = 'fvr_file_versions';
	public static $access_class = 'personal';
	public static $pkey_column = 'fvr_file_version_id';

	// When the file is permanently deleted, each version is permanent-deleted too
	// (so its blob reference is released, below). The saver reference is audit
	// only — anonymize it rather than cascade-deleting history.
	protected static $foreign_key_actions = array(
		'fvr_fil_file_id' => array('action' => 'permanent_delete'),
		'fvr_usr_user_id' => array('action' => 'set_value', 'value' => User::USER_DELETED),
		'fvr_fbb_file_blob_id' => array('action' => 'prevent', 'message' => 'file versions still reference this blob'),
	);

	public static $field_specifications = array(
		'fvr_file_version_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'fvr_fil_file_id'     => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'fvr_fbb_file_blob_id'=> array('type' => 'int8', 'is_nullable' => false, 'required' => true),
		'fvr_version_number'  => array('type' => 'int4', 'is_nullable' => false, 'required' => true, 'unique_with' => array('fvr_fil_file_id')),
		'fvr_usr_user_id'     => array('type' => 'int4', 'is_nullable' => false, 'required' => true),
		'fvr_size_bytes'      => array('type' => 'int8', 'is_nullable' => false, 'required' => true),
		// A sealed version's plaintext size, as the file row keeps its head's
		// (fil_plain_size_bytes): what a restore puts back on the row. NULL for a
		// plaintext version, and for one made before it was kept.
		'fvr_plain_size_bytes'=> array('type' => 'int8', 'is_nullable' => true),
		'fvr_create_time'     => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
	);

	/**
	 * Release this version's blob reference, then delete the row. The blob↔version
	 * relationship is code-managed (five-segment FK, no auto rule), so it must be
	 * released explicitly on any permanent delete.
	 *
	 * The row is read again, held, inside the delete's transaction: a copy loaded
	 * before a prune, a restore or delete_versions removed the row (a file's
	 * delete loads its versions first) releases nothing, since that write
	 * released it already.
	 */
	public function permanent_delete($debug = false) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		$result = DbConnector::transaction(function ($dblink) use ($debug) {
			$q = $dblink->prepare('SELECT fvr_fbb_file_blob_id FROM fvr_file_versions WHERE fvr_file_version_id = ? FOR UPDATE');
			$q->execute(array((int)$this->key));
			$blob_id = $q->fetchColumn();
			if ($blob_id === false) {
				return true;
			}
			if ((int)$blob_id > 0) {
				FileBlob::release((int)$blob_id);
			}
			return parent::permanent_delete($debug);
		});
		FileBlob::flushDeferredReclaims();
		return $result;
	}

	// ------------------------------------------------------------------
	// Version lifecycle (transactional, per the ContentVersion house pattern)
	// ------------------------------------------------------------------

	/**
	 * Save new content: demote the file's current head blob to a version and
	 * repoint the file at $new_blob (already ingested; its refcount already
	 * counts the new head reference). Then prune to the owner's retained depth.
	 *
	 * $guard says what the uploader based its edit on, read under the same row
	 * hold as the demotion so nothing can land between the check and the write:
	 *   - 'base_sha256': the head content it last agreed. A head holding other
	 *     content refuses (FileHeadMovedException, head_moved): two devices
	 *     saving one file in the same window must meet as a conflict, not end
	 *     with the earlier arrival surviving only as an unseen version.
	 *   - 'base_metadata_sha256' (encrypted files): the metadata blob its new one
	 *     was sealed from. One rewritten since — by a rename — refuses
	 *     (moved_since), because the new blob carries the name the uploader last
	 *     agreed and would put it back over the rename.
	 *   - 'encrypted_metadata': the new blob, written in the same transaction.
	 *   - 'plain_size_bytes': a sealed version's plaintext size, written with
	 *     the head, so no level change lands between the two.
	 * Always, guard or none: the file's level and key wrapping, as $file was
	 * loaded. The caller made its bytes for those (plaintext for a Standard
	 * file, sealed under that key for a Private one). Changed since -- a level
	 * change raised or lowered the file (DriveFolderLevel) -- the bytes would
	 * land as plaintext under a Private row, or sealed under a key the lower
	 * drops, and that save could never be opened: refused (level_changing).
	 * The caller made its bytes from this copy, so it passes this copy.
	 * With a base given, content the head already holds is no new version: the
	 * upload landed before (a retry after a lost answer) or two devices saved
	 * the same bytes. Nothing is written and false comes back; the caller gives
	 * back the reference it holds on $new_blob, exactly as on a refusal.
	 * No guard is the unconditional save of a caller that knows no base.
	 *
	 * @return bool whether a version was written
	 */
	public static function save_new_content($file, $new_blob, $user_id, array $guard = array()) {
		$base = isset($guard['base_sha256']) ? strtolower((string)$guard['base_sha256']) : '';
		$base_metadata = isset($guard['base_metadata_sha256']) ? strtolower((string)$guard['base_metadata_sha256']) : '';
		$new_metadata = isset($guard['encrypted_metadata']) ? (string)$guard['encrypted_metadata'] : '';
		$plain_size = array_key_exists('plain_size_bytes', $guard) ? $guard['plain_size_bytes'] : false;
		DbConnector::BeginTransaction();
		try {
			// Hold the file row for the whole demotion, and read the head from
			// inside that hold rather than from whatever the caller loaded
			// earlier. Two uploads finishing at once otherwise both see the same
			// head, both file a version row against it, and both repoint the
			// file -- and the loser's bytes are left with nothing referencing
			// them: stored, counted against the owner, reachable by nobody. The
			// version number has the same race in miniature, since MAX + 1 read
			// outside a lock hands the same number to both and the unique index
			// then refuses one of them.
			if (!self::_lock_file((int)$file->key)) {
				throw new FileHeadMovedException('gone', (int)$file->key);
			}
			self::_assert_level_as_loaded($file);
			$head_blob_id = self::_head_blob_id((int)$file->key);
			$head_size = self::_blob_size($head_blob_id);

			if ($base !== '') {
				$head_sha = self::_blob_sha($head_blob_id);
				if ($head_sha !== '' && $head_sha === self::_blob_sha((int)$new_blob->key)) {
					DbConnector::Commit();
					return false;
				}
				if ($head_sha !== $base) {
					throw new FileHeadMovedException('head_moved', (int)$file->key);
				}
			}
			if ($base_metadata !== '') {
				$current = self::_encrypted_metadata((int)$file->key);
				if (!hash_equals(hash('sha256', $current), $base_metadata) && $current !== $new_metadata) {
					throw new FileHeadMovedException('moved_since', (int)$file->key);
				}
			}

			$v = new self(NULL);
			$v->set('fvr_fil_file_id', $file->key);
			$v->set('fvr_fbb_file_blob_id', $head_blob_id);
			$v->set('fvr_version_number', self::_next_version_number($file->key));
			$v->set('fvr_usr_user_id', (int)$user_id);
			$v->set('fvr_size_bytes', $head_size);
			$v->set('fvr_plain_size_bytes', self::_head_plain_size((int)$file->key));
			$v->save();

			// The version now holds the head blob's reference; the file adopts the
			// new blob (which already counts this reference). No retain/release: the
			// reference is transferred, so the blob refcounts stay correct.
			//
			// Written as a targeted update: the head is insert_only, so this
			// UPDATE, under the row hold, is the only thing that moves it.
			$dblink = DbConnector::get_instance()->get_db_link();
			$q = $dblink->prepare('UPDATE fil_files SET fil_fbb_file_blob_id = ? WHERE fil_file_id = ?');
			$q->execute(array((int)$new_blob->key, (int)$file->key));
			$file->set_as_stored('fil_fbb_file_blob_id', (int)$new_blob->key);
			if ($plain_size !== false) {
				$q = $dblink->prepare('UPDATE fil_files SET fil_plain_size_bytes = ? WHERE fil_file_id = ?');
				$q->execute(array($plain_size === null ? null : (int)$plain_size, (int)$file->key));
				$file->set_as_stored('fil_plain_size_bytes', $plain_size === null ? null : (int)$plain_size);
			}
			if ($new_metadata !== '') {
				$q = $dblink->prepare('UPDATE fil_files SET fil_encrypted_metadata = ? WHERE fil_file_id = ?');
				$q->execute(array($new_metadata, (int)$file->key));
				$file->set_as_stored('fil_encrypted_metadata', $new_metadata);
			}

			DbConnector::Commit();
		} catch (Throwable $e) {
			DbConnector::Rollback();
			throw $e;
		}

		self::_prune_after_write($file);
		return true;
	}

	/**
	 * Replace the file's head content in place, adding no version: the later
	 * saves of one editing session, whose first save already demoted the head
	 * the session started from (save_new_content). The head being replaced was
	 * written by that same session, so nobody's history is lost.
	 *
	 * $expected_head_blob_id is the head the caller's session wrote last. A
	 * head holding anything else -- another device saved, a version was
	 * restored -- is not this session's to overwrite: nothing is written and
	 * false comes back, and the caller saves as a new version instead or
	 * refuses. Read under the same row hold every version write takes.
	 *
	 * $new_blob already counts the reference the head is about to hold; the
	 * replaced head blob's reference is released. On false the caller still
	 * holds $new_blob's reference and gives it back.
	 *
	 * As for save_new_content, a file whose level or key wrapping is not what
	 * $file was loaded with refuses (FileHeadMovedException, level_changing);
	 * the caller still holds $new_blob's reference then too.
	 *
	 * @return bool whether the head was replaced
	 */
	public static function replace_head_content($file, $new_blob, $expected_head_blob_id) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		DbConnector::BeginTransaction();
		try {
			self::_lock_file((int)$file->key);
			self::_assert_level_as_loaded($file);
			$head_blob_id = self::_head_blob_id((int)$file->key);
			if ($head_blob_id !== (int)$expected_head_blob_id || $head_blob_id === (int)$new_blob->key) {
				DbConnector::Commit();
				return false;
			}
			$dblink = DbConnector::get_instance()->get_db_link();
			$q = $dblink->prepare('UPDATE fil_files SET fil_fbb_file_blob_id = ? WHERE fil_file_id = ?');
			$q->execute(array((int)$new_blob->key, (int)$file->key));
			$file->set_as_stored('fil_fbb_file_blob_id', (int)$new_blob->key);
			FileBlob::release($head_blob_id);
			DbConnector::Commit();
		} catch (Throwable $e) {
			DbConnector::Rollback();
			throw $e;
		}
		return true;
	}

	/**
	 * Write an encrypted file's new metadata blob: a rename, which seals the new
	 * name into a blob the server cannot read. $from_sha256 is the hash of the
	 * blob it was sealed from; a stored blob rewritten since -- by another
	 * rename, or by a version, which reseals the size and date with the content
	 * -- refuses (FileHeadMovedException, moved_since), because the new blob
	 * would put everything it carried from before back. The blob asked for
	 * already is no conflict. No $from_sha256 is the unconditional write of a
	 * caller that knows no base.
	 *
	 * Read and written under the row hold save_new_content takes, so a version
	 * cannot land between the check and the write.
	 */
	public static function save_new_metadata($file, $new_metadata, $from_sha256 = '') {
		$from = strtolower((string)$from_sha256);
		// A caller already in a transaction keeps it: the hold lasts until it
		// commits, and a refusal is left for it to roll back.
		$dblink = DbConnector::get_instance()->get_db_link();
		$own_tx = !$dblink->inTransaction();
		if ($own_tx) { $dblink->beginTransaction(); }
		try {
			self::_lock_file((int)$file->key);
			$current = self::_encrypted_metadata((int)$file->key);
			if ($from !== '' && !hash_equals(hash('sha256', $current), $from) && $current !== (string)$new_metadata) {
				throw new FileHeadMovedException('moved_since', (int)$file->key);
			}
			$q = $dblink->prepare('UPDATE fil_files SET fil_encrypted_metadata = ? WHERE fil_file_id = ?');
			$q->execute(array((string)$new_metadata, (int)$file->key));
			if ($own_tx) { $dblink->commit(); }
		} catch (Throwable $e) {
			if ($own_tx && $dblink->inTransaction()) { $dblink->rollBack(); }
			throw $e;
		}
		$file->set_as_stored('fil_encrypted_metadata', (string)$new_metadata);
		$file->set_as_stored('fil_fbb_file_blob_id', self::_head_blob_id((int)$file->key));
	}

	/** A blob's content hash, '' when it has none on record. */
	private static function _blob_sha($blob_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare('SELECT fbb_sha256 FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
		$q->execute(array((int)$blob_id));
		return strtolower((string)$q->fetchColumn());
	}

	/** The file's encrypted metadata blob as stored now, read inside the hold. */
	private static function _encrypted_metadata($file_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare('SELECT fil_encrypted_metadata FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$file_id));
		return (string)$q->fetchColumn();
	}

	/**
	 * Hold this file's row for the rest of the caller's transaction, so version
	 * work against it is serialized. Locking the parent row (never the version
	 * rows) keeps the order the same for every writer, which is what stops two
	 * of them deadlocking against each other.
	 *
	 * @return bool false when there is no row to hold: the file was deleted for good
	 */
	private static function _lock_file($file_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare('SELECT fil_file_id FROM fil_files WHERE fil_file_id = ? FOR UPDATE');
		$q->execute(array((int)$file_id));
		return $q->fetchColumn() !== false;
	}

	/**
	 * Refuse (level_changing) when the file's level or key wrapping, read inside
	 * the hold, is not what $file was loaded with: the bytes the caller made from
	 * that copy are for a file that is no longer there. A vault key rotation
	 * rewraps the same key, so it refuses one save, which asked again goes
	 * through. A copy handed another level or key since it was loaded refuses
	 * whatever the row holds: the bytes may be for either (File::level_moved()).
	 */
	private static function _assert_level_as_loaded($file) {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT fil_protection_level, fil_sealed_key FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$file->key));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			return;
		}
		if ($file->level_moved()
				|| ProtectionLevel::normalize($row['fil_protection_level']) !== ProtectionLevel::normalize($file->get('fil_protection_level'))
				|| (string)$row['fil_sealed_key'] !== (string)$file->get('fil_sealed_key')) {
			throw new FileHeadMovedException('level_changing', (int)$file->key);
		}
	}

	/** The plaintext size the row keeps for the head (a Private file's), read inside the hold. */
	private static function _head_plain_size($file_id) {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT fil_plain_size_bytes FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$file_id));
		$size = $q->fetchColumn();
		return ($size === false || $size === null) ? null : (int)$size;
	}

	/** The file's current head blob, read fresh rather than from a caller's copy. */
	private static function _head_blob_id($file_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare('SELECT fil_fbb_file_blob_id FROM fil_files WHERE fil_file_id = ?');
		$q->execute(array((int)$file_id));
		return (int)$q->fetchColumn();
	}

	/**
	 * Restore $version's content as the file's head. The current head is demoted
	 * to a fresh version; the restored blob is promoted to head and the restored
	 * version row is consumed, its reference becoming the head's.
	 *
	 * @return bool false, writing nothing, when the version is no longer there
	 */
	public static function restore_version($file, $version, $user_id) {
		DbConnector::BeginTransaction();
		try {
			// Same hold as save_new_content, and the head is read inside it for
			// the same reason: a restore racing an upload would otherwise demote
			// a head that is no longer there and strand the one that is.
			self::_lock_file((int)$file->key);

			// The version as it stands under the hold, not as the caller loaded
			// it: one pruned or deleted since has had its blob released, and a
			// head made of it would point at bytes nothing counts.
			$dblink = DbConnector::get_instance()->get_db_link();
			$vq = $dblink->prepare(
				'SELECT fvr_fbb_file_blob_id, fvr_plain_size_bytes FROM fvr_file_versions
				  WHERE fvr_file_version_id = ? AND fvr_fil_file_id = ? FOR UPDATE');
			$vq->execute(array((int)$version->key, (int)$file->key));
			$restored = $vq->fetch(PDO::FETCH_ASSOC);
			if ($restored === false) {
				DbConnector::Commit();
				return false;
			}
			$restored_blob_id = (int)$restored['fvr_fbb_file_blob_id'];
			$restored_plain = ($restored['fvr_plain_size_bytes'] === null) ? null : (int)$restored['fvr_plain_size_bytes'];

			$head_blob_id = self::_head_blob_id((int)$file->key);
			$head_size = self::_blob_size($head_blob_id);

			// Demote the current head to a new version (takes over head's reference).
			$nv = new self(NULL);
			$nv->set('fvr_fil_file_id', $file->key);
			$nv->set('fvr_fbb_file_blob_id', $head_blob_id);
			$nv->set('fvr_version_number', self::_next_version_number($file->key));
			$nv->set('fvr_usr_user_id', (int)$user_id);
			$nv->set('fvr_size_bytes', $head_size);
			$nv->set('fvr_plain_size_bytes', self::_head_plain_size((int)$file->key));
			$nv->save();

			// Promote the restored blob to head: the consumed version row's
			// reference becomes the file's, so the count does not change.
			$dq = $dblink->prepare('DELETE FROM fvr_file_versions WHERE fvr_file_version_id = ?');
			$dq->execute(array((int)$version->key));
			// The row's plaintext size follows the restored content: a Private
			// file's bytes are read against it, and refused as cut short when it
			// is the size of the content it replaced (B672).
			$rq = $dblink->prepare('UPDATE fil_files SET fil_fbb_file_blob_id = ?, fil_plain_size_bytes = ? WHERE fil_file_id = ?');
			$rq->execute(array($restored_blob_id, $restored_plain, (int)$file->key));
			$file->set_as_stored('fil_fbb_file_blob_id', $restored_blob_id);
			$file->set_as_stored('fil_plain_size_bytes', $restored_plain);

			DbConnector::Commit();
		} catch (Throwable $e) {
			DbConnector::Rollback();
			throw $e;
		}

		self::_prune_after_write($file);
		return true;
	}

	/**
	 * The prune that follows a save or a restore. The new head is committed by
	 * then, so a prune that fails is not that write failing: a caller told so
	 * gives back the reference the head holds, and the bytes just saved go. What
	 * was not pruned goes with the next prune of this file.
	 */
	private static function _prune_after_write($file) {
		try {
			self::prune($file, (int)$file->get('fil_usr_user_id'));
		} catch (Throwable $e) {
			error_log('FileVersion: file ' . (int)$file->key . ' was saved, and its old versions are pruned at its next save: ' . $e->getMessage());
		}
	}

	/**
	 * Prune to the depth retained_depth() gives: keep the newest N versions,
	 * release+delete the rest (MAX-cap style). Under the file's row hold, so
	 * two prunes after two saves of one file never pick the same rows.
	 */
	public static function prune($file, $owner_id) {
		DbConnector::transaction(function ($dblink) use ($file, $owner_id) {
			self::_lock_file((int)$file->key);
			$depth = self::retained_depth($owner_id, self::_blob_size(self::_head_blob_id((int)$file->key)));
			$q = $dblink->prepare(
				"SELECT fvr_file_version_id
				   FROM fvr_file_versions
				  WHERE fvr_fil_file_id = ?
				  ORDER BY fvr_version_number DESC");
			$q->execute(array((int)$file->key));
			$past = array_slice(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), $depth);
			self::_drop_versions((int)$file->key, $past);
		});
		FileBlob::flushDeferredReclaims();
	}

	/**
	 * The owner deletes old versions for good: the one named, or every one. The
	 * head is not touched. Owner only, checked by the caller (drive_version_delete).
	 *
	 * @return int how many versions went; 0 when the one named is not this file's
	 *             or is already gone
	 */
	public static function delete_versions($file, $version_id = null) {
		$gone = DbConnector::transaction(function () use ($file, $version_id) {
			self::_lock_file((int)$file->key);
			return self::_drop_versions((int)$file->key, $version_id === null ? null : array((int)$version_id));
		});
		FileBlob::flushDeferredReclaims();
		return $gone;
	}

	/**
	 * Delete these version rows of this file, or every one when $version_ids is
	 * null, and release the blob of each row this delete removed. Run under the
	 * file's row hold; ids of another file, or of rows already gone, remove and
	 * release nothing.
	 */
	private static function _drop_versions($file_id, ?array $version_ids) {
		require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
		if ($version_ids !== null && empty($version_ids)) {
			return 0;
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$only = $version_ids === null ? '' : ' AND fvr_file_version_id IN (' . implode(',', array_fill(0, count($version_ids), '?')) . ')';
		$q = $dblink->prepare(
			"DELETE FROM fvr_file_versions
			  WHERE fvr_fil_file_id = ?" . $only . "
			  RETURNING fvr_fbb_file_blob_id");
		$q->execute(array_merge(array((int)$file_id), $version_ids === null ? array() : array_values(array_map('intval', $version_ids))));
		$blobs = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
		// One order for everybody: each release holds its blob's row until the
		// commit, and two files may share several blobs.
		sort($blobs);
		foreach ($blobs as $blob_id) {
			FileBlob::release($blob_id);
		}
		return count($blobs);
	}

	/**
	 * How many prior versions a file of $head_size bytes keeps for $owner_id:
	 * the owner's tier's drive_versioning_depth, or, for a file larger than the
	 * site's drive_large_file_bytes, the smaller of that and
	 * drive_large_file_versioning_depth. A tierless owner, and a tier that
	 * leaves a feature unset, get the feature's declared default
	 * (includes/core_tier_features.json).
	 */
	public static function retained_depth($owner_id, $head_size) {
		static $declared = null;
		if ($declared === null) {
			$declared = SubscriptionTier::getAllAvailableFeatures();
		}
		$depth = max(0, (int)SubscriptionTier::getUserFeature($owner_id, 'drive_versioning_depth',
			$declared['drive_versioning_depth']['default']));
		$large = (int)Globalvars::get_instance()->get_setting('drive_large_file_bytes');
		if ($large > 0 && (int)$head_size > $large) {
			$depth = min($depth, max(0, (int)SubscriptionTier::getUserFeature($owner_id, 'drive_large_file_versioning_depth',
				$declared['drive_large_file_versioning_depth']['default'])));
		}
		return $depth;
	}

	private static function _blob_size($blob_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare("SELECT fbb_size_bytes FROM fbb_file_blobs WHERE fbb_file_blob_id = ?");
		$q->execute(array((int)$blob_id));
		return (int)$q->fetchColumn();
	}

	private static function _next_version_number($file_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare("SELECT COALESCE(MAX(fvr_version_number), 0) + 1 FROM fvr_file_versions WHERE fvr_fil_file_id = ?");
		$q->execute(array((int)$file_id));
		return (int)$q->fetchColumn();
	}
}

class MultiFileVersion extends SystemMultiBase {
	protected static $model_class = 'FileVersion';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['file_id'])) {
			$filters['fvr_fil_file_id'] = array($this->options['file_id'], PDO::PARAM_INT);
		}

		return $this->_get_resultsv2('fvr_file_versions', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
