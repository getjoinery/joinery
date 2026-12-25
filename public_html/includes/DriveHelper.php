<?php
require_once(__DIR__ . '/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));

/**
 * The destination folder went into the trash. Raised by DriveHelper::place_into
 * so a placement verb can do its own cleanup before refusing.
 */
class DriveDestinationTrashedException extends RuntimeException {}

/**
 * The item a move was decided for stands somewhere else now (`from_parent_id`).
 * Raised by drive_move's landing, under the owner's lock.
 */
class DriveMovedSinceException extends RuntimeException {}

/** A Fortress move or restore whose files need keys for new readers; carries what to wrap. */
class DriveKeysNeededException extends RuntimeException {
	/** More files than one move re-keys: the caller moves fewer at a time. */
	const MAX_FILES = 2000;
	public $files;
	public $too_many;
	public function __construct(array $files, bool $too_many = false) {
		parent::__construct('keys_needed');
		$this->files = $files;
		$this->too_many = $too_many;
	}
}


/**
 * DriveHelper — shared tree + access logic for the member Drive.
 *
 * The drive_* action logic files stay thin by delegating here: entity loading,
 * owner/grant access checks, folder-depth and cycle validation, sibling-name
 * uniqueness, and the soft-delete cascade / selective-restore recipes that the
 * folder trash lifecycle needs.
 *
 * Access is owner-scoped in the core; sharing (viewer/editor grants and
 * ancestor-folder reach) layers on in DriveHelper::can_read/can_write via the
 * FileAccessGrant hooks.
 */
class DriveHelper {

	const ENTITY_FILE = 'file';
	const ENTITY_FOLDER = 'folder';

	public static function require_classes() {
		require_once(PathHelper::getIncludePath('data/folders_class.php'));
		require_once(PathHelper::getIncludePath('data/files_class.php'));
		require_once(PathHelper::getIncludePath('data/drive_usage_class.php'));
	}

	public static function max_depth() {
		$d = (int)Globalvars::get_instance()->get_setting('drive_max_folder_depth');
		return $d > 0 ? $d : 32;
	}

	// ------------------------------------------------------------------
	// Entity loading
	// ------------------------------------------------------------------

	/** Load a Folder by id, or null when missing / already hard-gone. */
	public static function load_folder($id) {
		self::require_classes();
		$id = (int)$id;
		if ($id <= 0) {
			return null;
		}
		$f = new Folder($id, true);
		return $f->key ? $f : null;
	}

	/**
	 * Is this folder in the trash?
	 *
	 * `load_folder()` resolves trashed folders on purpose — listing the trash
	 * and restoring out of it both need them. Every verb that puts something
	 * *into* a folder has to ask this question itself, because a trashed folder
	 * is not a place anything new can go: its contents are hidden from every
	 * listing, so the new item would be live, owned, and invisible, with no way
	 * for any client to work out where it belongs.
	 */
	public static function folder_is_trashed($folder) {
		if (!$folder) {
			return false;
		}
		$t = $folder->get('fol_delete_time');
		return $t !== null && $t !== '';
	}

	/**
	 * Load a File by id, or null when missing. Only Drive files
	 * (fil_source='drive') resolve — every Drive verb goes through here, so
	 * Drive can never list, trash, restore, share, or purge a file another
	 * subsystem owns (avatars, mail attachments, store images, ...).
	 */
	public static function load_file($id) {
		self::require_classes();
		$id = (int)$id;
		if ($id <= 0) {
			return null;
		}
		$f = new File($id, true);
		if (!$f->key || $f->get('fil_source') !== File::SOURCE_DRIVE) {
			return null;
		}
		return $f;
	}

	/**
	 * load_folder() for a list of ids in one query: id => Folder for each that
	 * exists, trashed ones included, as load_folder() does.
	 */
	public static function load_folders(array $ids) {
		self::require_classes();
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) { return $id > 0; })));
		$out = array();
		if (empty($ids)) {
			return $out;
		}
		foreach (new MultiFolder(array('fol_folder_id' => $ids)) as $folder) {
			$out[(int)$folder->key] = $folder;
		}
		return $out;
	}

	/**
	 * load_file() for a list of ids in one query: id => File for each Drive
	 * file that exists, trashed ones included, as load_file() does.
	 */
	public static function load_files(array $ids) {
		self::require_classes();
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) { return $id > 0; })));
		$out = array();
		if (empty($ids)) {
			return $out;
		}
		foreach (new MultiFile(array('file_ids' => $ids, 'source' => File::SOURCE_DRIVE)) as $file) {
			$out[(int)$file->key] = $file;
		}
		return $out;
	}

	/**
	 * The folder an item stands in now, read from its row (0 for the top), for
	 * a caller holding the owner's write lock. Throws DriveMovedSinceException
	 * when that is neither `$expected` (null asks nothing) nor `$destination`:
	 * the item was moved after the caller last saw it, and not to where the
	 * caller is taking it -- a move to where it already is succeeds whatever
	 * the caller last saw.
	 */
	public static function parent_unless_moved_since($entity_type, $id, $expected, $destination) {
		$sql = ($entity_type === self::ENTITY_FOLDER)
			? 'SELECT fol_parent_folder_id FROM fol_folders WHERE fol_folder_id = ?'
			: 'SELECT fil_fol_folder_id FROM fil_files WHERE fil_file_id = ?';
		$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
		$q->execute(array((int)$id));
		$parent = (int)$q->fetchColumn();
		if ($expected !== null && $parent !== (int)$expected && $parent !== (int)$destination) {
			throw new DriveMovedSinceException();
		}
		return $parent;
	}

	/** Load either entity type into a model, or null. */
	public static function load_entity($entity_type, $id) {
		if ($entity_type === self::ENTITY_FOLDER) {
			return self::load_folder($id);
		}
		if ($entity_type === self::ENTITY_FILE) {
			return self::load_file($id);
		}
		return null;
	}

	public static function owner_id_of($entity_type, $entity) {
		if ($entity_type === self::ENTITY_FOLDER) {
			return (int)$entity->get('fol_usr_user_id');
		}
		return (int)$entity->get('fil_usr_user_id');
	}

	// ------------------------------------------------------------------
	// Access — owner-scoped, extended by grants (sharing phase)
	// ------------------------------------------------------------------

	/** True when $user_id owns the given loaded entity. */
	public static function owns($entity_type, $entity, $user_id) {
		return self::owner_id_of($entity_type, $entity) === (int)$user_id;
	}

	/**
	 * May $user_id read (list / download) this entity? Owner always may. Shared
	 * viewers/editors and holders of a grant on an ancestor folder also may —
	 * FileAccessGrant supplies that reach once the sharing phase has shipped.
	 */
	public static function can_read($entity_type, $entity, $user_id, $permission = 0) {
		if (self::owns($entity_type, $entity, $user_id)) {
			return true;
		}
		return self::grant_reaches($entity_type, $entity, $user_id, array('viewer', 'editor'));
	}

	/**
	 * May $user_id write (rename / move / add a version) this entity? Owner always
	 * may; an editor grant on the entity or an ancestor folder also grants write.
	 * Delete and share stay owner-only and are checked directly by their actions.
	 */
	public static function can_write($entity_type, $entity, $user_id, $permission = 0) {
		if (self::owns($entity_type, $entity, $user_id)) {
			return true;
		}
		return self::grant_reaches($entity_type, $entity, $user_id, array('editor'));
	}

	/**
	 * Does $user_id hold a grant of one of $roles on this entity or any of its
	 * ancestor folders? The single grant-reach implementation — File::is_viewable
	 * and the drive_* actions all resolve sharing through here.
	 */
	public static function grant_reaches($entity_type, $entity, $user_id, array $roles) {
		require_once(PathHelper::getIncludePath('data/file_access_grants_class.php'));

		// Direct grant on this entity.
		$entity_id = ($entity_type === self::ENTITY_FOLDER)
			? (int)$entity->get('fol_folder_id')
			: (int)$entity->get('fil_file_id');
		$role = FileAccessGrant::role_for($entity_type, $entity_id, $user_id);
		if ($role !== null && in_array($role, $roles, true)) {
			return true;
		}

		// Grant on any ancestor folder.
		$start_folder = ($entity_type === self::ENTITY_FOLDER)
			? (int)$entity->get('fol_parent_folder_id')
			: (int)$entity->get('fil_fol_folder_id');
		if ($start_folder > 0) {
			// The entity's own folder counts as an ancestor for a file.
			$chain = array_merge(array($start_folder), self::ancestors($start_folder));
			foreach ($chain as $anc_id) {
				$role = FileAccessGrant::role_for(self::ENTITY_FOLDER, $anc_id, $user_id);
				if ($role !== null && in_array($role, $roles, true)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Every user who can read files in this folder: the owner plus all holders
	 * of an access grant on the folder or any ancestor (grant reach, inverted).
	 * Used to resolve the reader set an encrypted upload must seal its file key
	 * to — see docs/drive_encryption.md.
	 */
	public static function reader_user_ids_for_folder($folder) {
		$folder_id = (int)$folder->get('fol_folder_id');
		$ids = self::granted_readers_of_folder($folder_id, (int)$folder->get('fol_usr_user_id'));
		// A Fortress folder's readers are its sealed list (specs/fortress_new_material_anchors.md).
		// While the anchor only logs, the grants still answer, and a reader the
		// list lacks (one who arrived outside the app) is reported.
		if (self::folder_level($folder) === ProtectionLevel::FORTRESS && $folder_id > 0) {
			$listed = array_flip(FortressAnchorRows::listedReaders($folder->get('fol_fortress_readers')));
			foreach ($ids as $uid) {
				if (!isset($listed[(int)$uid])) {
					FortressAnchor::failed('folder', $folder_id, FortressAnchor::UNLISTED_READER, (int)$folder->get('fol_usr_user_id'));
					break;
				}
			}
		}
		return $ids;
	}

	/**
	 * A folder's readers as its grants give them: the owner plus every holder
	 * of an access grant on the folder or any ancestor. No check: the Fortress
	 * anchor keeps a Fortress folder's sealed list from this.
	 *
	 * @return int[]
	 */
	public static function granted_readers_of_folder(int $folder_id, int $owner_id): array {
		require_once(PathHelper::getIncludePath('data/file_access_grants_class.php'));
		$ids = array($owner_id => true);
		$chain = array_merge(array($folder_id), self::ancestors($folder_id));
		foreach ($chain as $anc_id) {
			foreach (FileAccessGrant::user_ids_for_entity(self::ENTITY_FOLDER, $anc_id) as $uid) {
				$ids[(int)$uid] = true;
			}
		}
		return array_keys($ids);
	}

	/**
	 * For every Fortress file under an entity (the file, or everything under a
	 * folder, trashed or not, so a file restored later is keyed for where it
	 * stands): the readers its key must be wrapped to, less the owner (whose key
	 * is never touched) and anyone with no Drive vault (who cannot hold one, as
	 * on upload); who holds its key now; and which readers have no vault.
	 * { file_id: { required: { user_id: public_key }, holders: [user_id, ...]
	 * sorted, without_vault: [user_id, ...] } }, or none for anything not
	 * Fortress.
	 *
	 * Readers are worked out once per folder (every file in a folder shares its
	 * chain; only grants on the file itself differ), and the files' own grants and
	 * key holders are each read in one query, so a large vault costs a handful of
	 * queries per folder rather than several per file.
	 */
	private static function fortress_readers($entity_type, $entity_id, $owner_id) {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		require_once(PathHelper::getIncludePath('data/file_key_grants_class.php'));
		$owner_id = (int)$owner_id;
		$db = DbConnector::get_instance()->get_db_link();
		$in = function (array $ids) { return implode(',', array_fill(0, count($ids), '?')); };

		if ($entity_type === self::ENTITY_FILE) {
			$file = self::load_file($entity_id);
			if (!$file || !$file->is_encrypted()) {
				return array();
			}
			$files = array((int)$entity_id => (int)$file->get('fil_fol_folder_id'));
		} else {
			$folder = self::load_folder($entity_id);
			if (!$folder || !self::folder_is_encrypted($folder)) {
				return array();
			}
			// Every folder under it, trashed or not. Capped at the depth limit, as
			// descendant_folder_ids() is, so a cycle a bad row put in ends the walk
			// instead of spinning inside the move's locks.
			$q = $db->prepare('WITH RECURSIVE sub AS (
				    SELECT ?::bigint AS id, 0 AS lvl
				  UNION ALL
				    SELECT f.fol_folder_id, s.lvl + 1 FROM fol_folders f JOIN sub s ON f.fol_parent_folder_id = s.id
				     WHERE s.lvl < ?
				) SELECT DISTINCT id FROM sub');
			$q->execute(array((int)$entity_id, self::max_depth() + 2));
			$folder_ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
			$q = $db->prepare('SELECT fil_file_id, fil_fol_folder_id FROM fil_files WHERE fil_fol_folder_id IN ('
				. $in($folder_ids) . ') AND fil_protection_level = ? AND fil_source = ? ORDER BY fil_file_id');
			$q->execute(array_merge($folder_ids, array(ProtectionLevel::FORTRESS, File::SOURCE_DRIVE)));
			$files = array();
			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$files[(int)$row['fil_file_id']] = (int)$row['fil_fol_folder_id'];
			}
		}
		if (!$files) {
			return array();
		}
		$file_ids = array_keys($files);

		// Grants on the files themselves, and who holds each file's key now.
		$file_grants = array();
		$q = $db->prepare('SELECT fga_entity_id, fga_usr_user_id FROM fga_file_access_grants WHERE fga_entity_type = ? AND fga_entity_id IN (' . $in($file_ids) . ')');
		$q->execute(array_merge(array(self::ENTITY_FILE), $file_ids));
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$file_grants[(int)$row['fga_entity_id']][] = (int)$row['fga_usr_user_id'];
		}
		$holders = array();
		$q = $db->prepare('SELECT fkg_fil_file_id, fkg_usr_user_id FROM fkg_file_key_grants WHERE fkg_fil_file_id IN (' . $in($file_ids) . ')');
		$q->execute($file_ids);
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			if ((int)$row['fkg_usr_user_id'] !== $owner_id) {
				$holders[(int)$row['fkg_fil_file_id']][] = (int)$row['fkg_usr_user_id'];
			}
		}

		$folder_readers = array();
		$readers_of_folder = function ($folder_id) use (&$folder_readers) {
			if (!array_key_exists($folder_id, $folder_readers)) {
				$folder = $folder_id > 0 ? self::load_folder($folder_id) : null;
				$folder_readers[$folder_id] = $folder ? array_map('intval', self::reader_user_ids_for_folder($folder)) : array();
			}
			return $folder_readers[$folder_id];
		};
		$public_keys = array();
		$public_key_of = function ($uid) use (&$public_keys) {
			if (!array_key_exists($uid, $public_keys)) {
				$vault = UserEncryptionVault::loadForUser($uid, 'drive');
				$public_keys[$uid] = ($vault && $vault->key) ? $vault->sealingPublicKey() : null;
			}
			return $public_keys[$uid];
		};

		$out = array();
		foreach ($files as $file_id => $folder_id) {
			// The same set reader_user_ids_for_file() gives: the folder's readers
			// and the grants on the file itself.
			$required = array();
			$without_vault = array();
			foreach (array_merge($readers_of_folder($folder_id), $file_grants[$file_id] ?? array()) as $uid) {
				if ($uid === $owner_id || isset($required[$uid]) || isset($without_vault[$uid])) {
					continue;
				}
				$pk = $public_key_of($uid);
				if ($pk !== null && $pk !== '') {
					$required[$uid] = $pk;
				} else {
					$without_vault[$uid] = true;
				}
			}
			$have = $holders[$file_id] ?? array();
			sort($have);
			$out[$file_id] = array('required' => $required, 'holders' => $have, 'without_vault' => array_keys($without_vault));
		}
		return $out;
	}

	/**
	 * Re-key the Fortress files a move just placed (called inside the write that
	 * placed it, after the item stands at its new place: drive_move, and
	 * drive_restore when it re-roots a folder). Keys supplied for a file must
	 * name exactly its readers (fortress_readers()); none supplied is fine when
	 * the file's key holders already are exactly those users. Anything else
	 * throws DriveKeysNeededException, which rolls the move back.
	 */
	public static function rekey_fortress($entity_type, $entity_id, $owner_id, $actor_id, array $file_keys) {
		require_once(PathHelper::getIncludePath('data/file_key_grants_class.php'));
		$owner_id = (int)$owner_id;
		$plan = self::fortress_readers($entity_type, $entity_id, $owner_id);
		$needed = array();
		$apply = array();
		foreach ($plan as $file_id => $entry) {
			$required = $entry['required'];
			$want = array_keys($required);
			sort($want);

			$supplied = (isset($file_keys[$file_id]) && is_array($file_keys[$file_id])) ? $file_keys[$file_id] : null;
			if ($supplied !== null) {
				// Only the readers' keys are taken: the owner's is never the
				// mover's to write, whatever the map says.
				$map = array();
				foreach ($supplied as $uid => $blob) {
					if ((int)$uid !== $owner_id && is_string($blob) && $blob !== '') {
						$map[(int)$uid] = $blob;
					}
				}
				$got = array_keys($map);
				sort($got);
				if ($got === $want) {
					$apply[$file_id] = $map;
					continue;
				}
			} elseif ($entry['holders'] === $want) {
				continue;
			}
			$readers = array();
			foreach ($required as $uid => $pk) {
				$readers[] = array('user_id' => $uid, 'public_key' => $pk);
			}
			$needed[] = array('file_id' => $file_id, 'readers' => $readers);
		}

		if ($needed) {
			if (count($needed) > DriveKeysNeededException::MAX_FILES) {
				throw new DriveKeysNeededException(array(), true);
			}
			$own = FileKeyGrant::wrapped_keys_for_user(array_column($needed, 'file_id'), (int)$actor_id);
			foreach ($needed as $i => $entry) {
				$needed[$i]['wrapped_file_key'] = $own[$entry['file_id']] ?? null;
			}
			throw new DriveKeysNeededException($needed);
		}
		foreach ($apply as $file_id => $map) {
			$removed = array();
			$added = FileKeyGrant::sync_for_file($file_id, $map, $owner_id, $removed);
			foreach (array_merge($added, $removed) as $changed_id) {
				FileChange::record(FileChange::KIND_GRANT_CHANGED, self::ENTITY_FILE, $file_id, $owner_id, (int)$actor_id, $changed_id);
			}
		}
	}

	/**
	 * Every Fortress file under an entity with the readers its key must be
	 * wrapped to, for a browser that re-wraps them after a share changes: each
	 * file's id, the caller's own wrapped key and its readers with their public
	 * keys (less the owner, whose key is never rewritten), and the number of
	 * readers with no Drive vault, who cannot be given one.
	 */
	public static function fortress_key_plan($entity_type, $entity_id, $owner_id, $actor_id) {
		require_once(PathHelper::getIncludePath('data/file_key_grants_class.php'));
		$plan = self::fortress_readers($entity_type, $entity_id, (int)$owner_id);
		$own = $plan ? FileKeyGrant::wrapped_keys_for_user(array_keys($plan), (int)$actor_id) : array();
		$files = array();
		$without_vault = array();
		foreach ($plan as $file_id => $entry) {
			$readers = array();
			foreach ($entry['required'] as $uid => $pk) {
				$readers[] = array('user_id' => $uid, 'public_key' => $pk);
			}
			foreach ($entry['without_vault'] as $uid) {
				$without_vault[$uid] = true;
			}
			$files[] = array('file_id' => $file_id, 'wrapped_file_key' => $own[$file_id] ?? null, 'readers' => $readers);
		}
		return array('files' => $files, 'without_vault' => count($without_vault));
	}

	/** The refusal a keys_needed move answers with: what to wrap, and to whom. */
	public static function keys_needed_refusal(DriveKeysNeededException $e) {
		if ($e->too_many) {
			return LogicResult::error('That changes who reads too many encrypted files at once to re-key them. Do it a smaller folder at a time.',
				array('reason' => 'too_many_to_rekey', 'standing' => true));
		}
		// Standing: the same move without the keys is refused again until the
		// sharing changes, so a client that cannot wrap them holds the move rather
		// than asking again (docs/drive.md, Standing refusals).
		return LogicResult::error('The people who can read this change, so its encrypted files need keys for them. Do it in Drive in your browser with your vault unlocked.',
			array('reason' => 'keys_needed', 'standing' => true, 'files' => $e->files));
	}

	/**
	 * Every user who can read one file: its folder's readers (the owner and
	 * every grant holder on the folder or an ancestor) plus the holders of a
	 * grant on the file itself. The set a Fortress file's key must be wrapped
	 * to, and the only users it may be wrapped to.
	 */
	public static function reader_user_ids_for_file($file) {
		$owner = (int)$file->get('fil_usr_user_id');
		$folder_id = (int)$file->get('fil_fol_folder_id');
		if ($folder_id > 0) {
			$folder = self::load_folder($folder_id);
			if ($folder) {
				// The folder's own answer, so its check runs too.
				self::reader_user_ids_for_folder($folder);
			}
		}
		$ids = self::granted_readers_of_file((int)$file->key, $owner, $folder_id);
		// A Fortress file's readers are its base (its folder's sealed list, or
		// its owner alone below Fortress) and its own sealed list
		// (specs/fortress_new_material_anchors.md). While the anchor only logs,
		// the grants still answer, and a reader neither list has is reported.
		if ($file->key && $file->is_encrypted()) {
			$listed = array_flip(array_merge(FortressAnchorRows::fileBaseReaders($owner, $folder_id),
				FortressAnchorRows::listedReaders($file->get('fil_fortress_readers'))));
			foreach ($ids as $uid) {
				if (!isset($listed[(int)$uid])) {
					FortressAnchor::failed('file', (int)$file->key, FortressAnchor::UNLISTED_READER, $owner);
					break;
				}
			}
		}
		return $ids;
	}

	/**
	 * One file's readers as its grants give them: its owner, its folder's
	 * granted readers, and the holders of a grant on the file itself. No check:
	 * the Fortress anchor keeps a Fortress file's own list from this.
	 *
	 * @return int[]
	 */
	public static function granted_readers_of_file(int $file_id, int $owner_id, int $folder_id): array {
		require_once(PathHelper::getIncludePath('data/file_access_grants_class.php'));
		$ids = array($owner_id => true);
		if ($folder_id > 0) {
			$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT fol_usr_user_id FROM fol_folders WHERE fol_folder_id = ?');
			$q->execute(array($folder_id));
			$folder_owner = (int)$q->fetchColumn();
			foreach (self::granted_readers_of_folder($folder_id, $folder_owner > 0 ? $folder_owner : $owner_id) as $uid) {
				$ids[(int)$uid] = true;
			}
		}
		foreach (FileAccessGrant::user_ids_for_entity(self::ENTITY_FILE, $file_id) as $uid) {
			$ids[(int)$uid] = true;
		}
		return array_keys($ids);
	}

	/**
	 * Change an item's parent and tell whoever it leaves, as one write.
	 *
	 * The change feed judges what a caller may see by where an entity is now,
	 * so a row recorded once the item has landed reaches nobody it left: a
	 * member whose share it was in matches nothing that names it, and the copy
	 * their devices synced stays with them for good. Each user whose share the
	 * item leaves (roots_changed_by_reparent) gets a `moved` row addressed to
	 * them: their client asks about the entity and is told it is no longer
	 * theirs there. A folder's subtree goes with it, so the row on the folder
	 * speaks for what is inside.
	 *
	 * $write saves the item at its new place and returns false, having written
	 * nothing, when the name is taken there. $kind, when given, is the change's
	 * own row (drive_move's `moved`); a caller that records its own row once
	 * the rest of its work is done passes none (drive_restore's `restored`).
	 * The write, that row and the addressed rows are one transaction, so no
	 * device reads the item in its new place with those rows missing. Returns
	 * what $write returned.
	 */
	public static function reparent_and_tell($entity_type, $entity_id, $from_folder_id, $to_folder_id, $owner_id, $actor_id, callable $write, $kind = null) {
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$left = self::roots_changed_by_reparent($entity_type, $entity_id, $from_folder_id, $to_folder_id);
			if (!$write()) {
				if ($own) $db->rollBack();
				return false;
			}
			if ($kind !== null) {
				FileChange::record($kind, $entity_type, $entity_id, $owner_id, $actor_id);
			}
			// `moved` whatever the change was called: to the people it left, it
			// moved out of the share they had it in. It names only the entity;
			// one who no longer reaches it at all is answered `not_yours` by
			// drive_stat, with no name and no place, and so learns they lost
			// it and nothing about where it went.
			foreach ($left as $uid) {
				FileChange::record(FileChange::KIND_MOVED, $entity_type, $entity_id, $owner_id, $actor_id, $uid);
			}
			if ($own) $db->commit();
			return true;
		} catch (Throwable $e) {
			if ($own && $db->inTransaction()) $db->rollBack();
			throw $e;
		}
	}

	/**
	 * The users whose share an item leaves when its parent changes from
	 * $from_folder_id to $to_folder_id (0 is the top of the owner's Drive).
	 *
	 * A user's share of an item is the OUTERMOST thing they hold a grant on
	 * that reaches it: the topmost granted folder above it, or the item itself
	 * when nothing above is granted to them. Every grant that reaches an item
	 * sits on its one chain of ancestors, so each user has exactly one. A user
	 * is returned when theirs is not the same afterwards: gone (they no longer
	 * reach the item at all), or another one (it moved between two folders
	 * both shared with them, or out from under a folder share onto a grant on
	 * the item itself). Asking only "reached before and not after" would miss
	 * the second case, and the share the item left would keep a copy for good.
	 *
	 * Call it before the item moves: it reads the chain the item leaves. Three
	 * queries whatever the size of the item's subtree: the two ancestor walks
	 * (depth-capped) and one read of the grants on both chains and the item.
	 *
	 * @return int[] user ids
	 */
	public static function roots_changed_by_reparent($entity_type, $entity_id, $from_folder_id, $to_folder_id) {
		$from = self::folder_and_ancestors($from_folder_id);
		if (empty($from)) {
			// At the top nothing above it was granted, and the item's own
			// grants travel with it.
			return array();
		}
		$to = self::folder_and_ancestors($to_folder_id);
		$entity_id = (int)$entity_id;
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT fga_usr_user_id, fga_entity_type, fga_entity_id FROM fga_file_access_grants
			  WHERE (fga_entity_type = ? AND fga_entity_id IN (" . self::int_in_list(array_merge($from, $to)) . "))
			     OR (fga_entity_type = ? AND fga_entity_id = ?)");
		$q->execute(array(self::ENTITY_FOLDER, $entity_type, $entity_id));
		$on_folder = array();
		$on_item = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $g) {
			$uid = (int)$g['fga_usr_user_id'];
			if ($g['fga_entity_type'] === $entity_type && (int)$g['fga_entity_id'] === $entity_id) {
				$on_item[$uid] = true;
			} else {
				$on_folder[$uid][(int)$g['fga_entity_id']] = true;
			}
		}
		$root_of = function ($uid, array $chain) use ($on_folder, $on_item) {
			// $chain is nearest first, so the outermost grant is the last hit.
			$root = isset($on_item[$uid]) ? 'item' : null;
			foreach ($chain as $folder_id) {
				if (isset($on_folder[$uid][$folder_id])) {
					$root = $folder_id;
				}
			}
			return $root;
		};
		$changed = array();
		foreach (array_keys($on_folder + $on_item) as $uid) {
			$before = $root_of($uid, $from);
			if ($before !== null && $before !== $root_of($uid, $to)) {
				$changed[] = (int)$uid;
			}
		}
		return $changed;
	}

	/** A folder and every folder above it, nearest first; nothing for the top. */
	private static function folder_and_ancestors($folder_id) {
		$folder_id = (int)$folder_id;
		return $folder_id > 0 ? array_merge(array($folder_id), self::ancestors($folder_id)) : array();
	}

	/**
	 * Largest legal ciphertext size for a plaintext cap. The client container
	 * (assets/js/drive-crypto.js) adds 32 bytes per chunk — 4-byte length prefix
	 * + 12-byte IV + 16-byte GCM tag — over 4 MiB chunks; these constants must
	 * match CHUNK_BYTES there. Per-file tier caps mean plaintext bytes; uploads
	 * into a vault folder are gated against this ceiling instead.
	 */
	public static function encrypted_size_ceiling($plain_cap) {
		$plain_cap = (int)$plain_cap;
		$chunk = 4 * 1024 * 1024;
		return $plain_cap + 32 * max(1, (int)ceil($plain_cap / $chunk));
	}

	// ------------------------------------------------------------------
	// JSON export for the UI / change clients
	// ------------------------------------------------------------------

	/** Serialize a folder row for a listing payload. */
	public static function folder_export($folder) {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		$level = self::folder_level($folder);
		return array(
			'entity_type' => self::ENTITY_FOLDER,
			'id'          => (int)$folder->key,
			'name'        => $folder->get('fol_name'),
			'parent_id'   => $folder->get('fol_parent_folder_id') !== null ? (int)$folder->get('fol_parent_folder_id') : null,
			'owner_id'    => (int)$folder->get('fol_usr_user_id'),
			'create_time' => $folder->get('fol_create_time'),
			'deleted'     => $folder->get('fol_delete_time') !== null && $folder->get('fol_delete_time') !== '',
			// `encrypted` means Fortress — client custody, the browser holds the
			// keys. Clients that only ever knew two modes keep reading it.
			'encrypted'   => ($level === ProtectionLevel::FORTRESS),
			'protection_level' => $level,
			// Sync clients skip Private subtrees: a headless daemon holds no
			// unlock window, so it could never open the bytes (docs/drive.md).
			'syncable'    => ($level !== ProtectionLevel::PRIVATE_),
		);
	}

	/** A loaded folder's protection level, normalized (see ProtectionLevel). */
	public static function folder_level($folder) {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		// The row must be what the server sealed (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyModel('folder', $folder);
		return ProtectionLevel::normalize($folder->get('fol_protection_level'));
	}

	/** True when a loaded folder is a Fortress (client-custody) vault folder. */
	public static function folder_is_encrypted($folder) {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		return self::folder_level($folder) === ProtectionLevel::FORTRESS;
	}

	/**
	 * Live public links and member grants pointing at one file.
	 *
	 * Private carries neither (v1), so anything that would make a file Private
	 * has to answer for these first. A folder-wide level change reports them and
	 * revokes on confirmation; a move refuses, because a drag has no room for a
	 * consent step and quietly cutting someone's access off the back of a drop is
	 * the wrong default.
	 *
	 * @return array{links:int, grants:int}
	 */
	public static function file_sharing_counts($file_id) {
		$file_id = (int)$file_id;
		$db = DbConnector::get_instance()->get_db_link();

		$q = $db->prepare("SELECT COUNT(*) FROM fsl_file_share_links
			WHERE fsl_revoked_time IS NULL AND fsl_entity_type = 'file' AND fsl_entity_id = ?");
		$q->execute(array($file_id));
		$links = (int)$q->fetchColumn();

		$q = $db->prepare("SELECT COUNT(*) FROM fga_file_access_grants
			WHERE fga_entity_type = 'file' AND fga_entity_id = ?");
		$q->execute(array($file_id));
		$grants = (int)$q->fetchColumn();

		return array('links' => $links, 'grants' => $grants);
	}

	/**
	 * What a file is PROMISED at: the stronger of its own level and the level of
	 * the folder holding it.
	 *
	 * The two disagree on purpose, and for a while. A level change flips the
	 * folder at once — from that moment the folder promises the new level to
	 * everything inside it — and the files converge afterwards in bounded
	 * batches, which on a large tree takes many passes. During that gap a file's
	 * own column is the truth about its BYTES while the folder's is the truth
	 * about its PROMISE.
	 *
	 * Every refusal reads this one, because a refusal is about the promise: a
	 * public link minted on a file whose folder just went Private would be
	 * revoked by the batch that reaches it a minute later, which is a worse
	 * answer than refusing it now. Byte work (sealing, unsealing, quota) reads
	 * the file's own level instead — that is the one describing what is on disk.
	 */
	public static function effective_file_level($file) {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		$own = $file->protection_level();
		$folder_id = (int)$file->get('fil_fol_folder_id');
		if ($folder_id <= 0) {
			return $own;
		}
		$folder = self::load_folder($folder_id);
		return ($folder === null) ? $own : ProtectionLevel::max($own, self::folder_level($folder));
	}

	/**
	 * Serialize a file row for a listing payload.
	 *
	 * @param File     $file
	 * @param int|null $size     precomputed blob size (avoids an extra load); null to look it up
	 * @param bool|null $starred precomputed star flag; null to look it up
	 * @param string|null $wrapped_file_key for an encrypted file, the calling
	 *                    user's wrapped file key (from their FileKeyGrant); the
	 *                    browser unwraps it with the unlocked drive vault. null
	 *                    when the file is plaintext or the caller holds no key.
	 * @param bool     $with_urls mint download_url / thumb_url. The bulk sync
	 *                    surfaces (drive_index, drive_stat) pass false: signing a
	 *                    URL per file is real work, and a client walking 100k
	 *                    files wants identity, not links it will not follow.
	 */
	public static function file_export($file, $size = null, $starred = null, $wrapped_file_key = null, $with_urls = true) {
		self::require_classes();
		$file_id = (int)$file->key;

		if ($size === null) {
			$blob_id = (int)$file->get('fil_fbb_file_blob_id');
			$size = 0;
			if ($blob_id > 0) {
				$dblink = DbConnector::get_instance()->get_db_link();
				$q = $dblink->prepare("SELECT fbb_size_bytes FROM fbb_file_blobs WHERE fbb_file_blob_id = ?");
				$q->execute(array($blob_id));
				$size = (int)$q->fetchColumn();
			}
		}

		if ($starred === null) {
			require_once(PathHelper::getIncludePath('data/reactions_class.php'));
			$uid = SessionControl::get_instance()->get_user_id();
			$starred = Reaction::has_reacted($uid, 'file', $file_id);
		}

		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		$level     = $file->protection_level();
		$encrypted = ($level === ProtectionLevel::FORTRESS);
		$sealed    = ($level === ProtectionLevel::PRIVATE_);
		$mime = $file->get('fil_type');
		// A file another subsystem stored (a mail attachment, a chat upload)
		// listed on Drive's "also in your account" views: when its source opens
		// through a decrypt hook the stored bytes are that consumer's
		// ciphertext, so no thumbnail is offered — a variant resized from them
		// would be noise — and the download needs the owner's window open.
		$hook_opened = ($file->get('fil_source') !== File::SOURCE_DRIVE)
			&& File::source_opens_through_hook($file->get('fil_source'));
		// A sealed file's fil_type is the real one (sniffed before sealing), so
		// the UI can show it as an image and ask for its thumbnail — that thumb
		// is sealed too and opens in-window. Only Fortress is opaque here.
		$is_image = ($encrypted || $hook_opened) ? false : File::is_inline_safe_type($mime);

		// The member is shown plaintext bytes; the blob measures ciphertext.
		if ($sealed) {
			$size = $file->plain_size_bytes();
		}

		// A sealed file's bytes open only inside its owner's unlock window, and
		// that window is keyed to the browser session (docs/sealed_vault.md). A
		// caller holding an API key has no session cookie to present when it
		// follows a link, so every URL minted for it would answer 423 — a listing
		// of broken thumbnails and downloads that never start. Say what is true
		// instead of handing over links that cannot work.
		$window_capable = !class_exists('ApiAuth', false) || ApiAuth::isBrowserSessionPrincipal();
		$serve_sealed_urls = ($with_urls && (!$sealed || $window_capable));

		$sync = self::sync_meta_for($file_id);

		$out = array(
			'entity_type'  => self::ENTITY_FILE,
			'id'           => $file_id,
			'source'       => $file->get('fil_source') ?: File::SOURCE_UNCLASSIFIED,
			'name'         => $file->get('fil_title'),
			'size'         => (int)$size,
			'mime'         => $mime,
			'is_image'     => $is_image,
			'starred'      => (bool)$starred,
			'folder_id'    => $file->get('fil_fol_folder_id') !== null ? (int)$file->get('fil_fol_folder_id') : null,
			'owner_id'     => (int)$file->get('fil_usr_user_id'),
			'create_time'  => $file->get('fil_create_time'),
			'deleted'      => $file->get('fil_delete_time') !== null && $file->get('fil_delete_time') !== '',
			'download_url' => $serve_sealed_urls ? $file->mintSignedUrl('original', 3600) : null,
			// Sync identity. content_sha256 is the head blob's hash — plaintext
			// bytes for a plaintext file, ciphertext bytes for an encrypted one;
			// either way it identifies the content a client holds. modified_time
			// is the client's own mtime (plaintext only — see
			// fil_content_modified_time). head_change_id is the change-feed
			// position that established this content, so a client can say "what I
			// have matches feed position N" without hashing anything.
			'content_sha256'  => $sync['content_sha256'],
			'modified_time'   => $encrypted ? null : $file->get('fil_content_modified_time'),
			'head_change_id'  => $sync['head_change_id'],
			'protection_level' => $level,
			// A sync client cannot open a sealed file — it holds no unlock
			// window — so Private files are excluded from sync (docs/drive.md).
			'syncable'        => !$sealed && !$hook_opened,
		);
		if ($sealed) {
			// Server custody: the server holds the key wrapping and opens the
			// bytes inside the owner's window. There is nothing for the client to
			// unwrap, and the name/mime above are already the real ones. The
			// thumbnail is a sealed variant served through the same in-window
			// path as the content.
			$out['encrypted'] = false;
			// The content — bytes and thumbnail alike — needs the owner's window
			// open on a session-bearing request. A client reads this to render
			// "Open in Joinery to view" rather than a broken tile, and to know
			// that a 423 here is a state to resolve, not an error to report.
			$out['requires_window'] = true;
			$thumb = $serve_sealed_urls ? self::thumb_size_key() : null;
			if ($thumb !== null && File::is_inline_safe_type($mime)) {
				$out['thumb_url'] = $file->mintSignedUrl($thumb, 3600);
			}
		} elseif ($encrypted) {
			// The stored bytes and the thumbnail slot are ciphertext; the browser
			// decrypts them with the file key it unwraps from wrapped_file_key.
			// The real name / mime / thumb flag live in encrypted_metadata.
			$out['encrypted']          = true;
			$out['encrypted_metadata'] = $file->get('fil_encrypted_metadata');
			$out['wrapped_file_key']   = $wrapped_file_key;
			$thumb = $with_urls ? self::thumb_size_key() : null;
			if ($thumb !== null) {
				$out['thumb_url'] = $file->mintSignedUrl($thumb, 3600);
			}
		} elseif ($hook_opened) {
			// The consumer that stored it opens it inside the owner's window
			// (File::serve_from_path answers 423 until then), the same contract
			// as a Private file, minus the thumbnail.
			$out['encrypted'] = false;
			$out['requires_window'] = true;
		} elseif ($is_image) {
			$out['encrypted'] = false;
			$thumb = $with_urls ? self::thumb_size_key() : null;
			if ($thumb !== null) {
				$out['thumb_url'] = $file->mintSignedUrl($thumb, 3600);
			}
		} else {
			$out['encrypted'] = false;
		}
		// What a plugin can open this file with, for a browser session's
		// listing only: a sync client or the app has no page to send anyone to.
		if ($with_urls && (!class_exists('ApiAuth', false) || ApiAuth::isBrowserSessionPrincipal())) {
			$open_with = self::open_with_for($file, (int)SessionControl::get_instance()->get_user_id());
			if (!empty($open_with)) {
				$out['open_with'] = $open_with;
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Openers and creators — where a plugin says "I can open these files"
	// ------------------------------------------------------------------

	/** @var array<string,array> openers registered in code, by key */
	private static $openers = array();

	/** @var array<string,array> creators registered in code, by key */
	private static $creators = array();

	/**
	 * Something that opens files of the given extensions. A plugin declares
	 * one in its plugin.json, naming public static methods of one class:
	 *
	 *   "contracts": { "drive_opener": [
	 *       { "key": "office_editor", "label": "Open in editor", "extensions": ["docx", "xlsx"],
	 *         "class": "OfficeEditor", "url": "openerUrl", "explain": "openerExplain",
	 *         "available": "openerAvailable" } ] }
	 *
	 * registerOpener() names one in code (a test's stand-in; it holds its key
	 * over a declared opener). $spec:
	 *   - label:      the menu text, e.g. "Open in editor"
	 *   - extensions: lowercase extensions it opens, e.g. ['docx', 'xlsx']
	 *   - url:        callable($file, $user_id) => the page that opens this file
	 *                 for this member, or null when it cannot right now
	 *   - explain:    optional callable($file, $user_id) => one line saying why
	 *                 url() gave null, for a reason the member should see; null
	 *                 or '' when there is nothing to say
	 *   - available:  optional callable($user_id) => true when this member could
	 *                 open such a file, a one-line reason they cannot, or null for
	 *                 "do not offer this here". Asked before any file exists, by
	 *                 a feature that offers to put a file in Drive so it can be
	 *                 opened (opener_offers()); an opener without it is offered
	 *                 nowhere but on Drive's own files
	 */
	public static function registerOpener($key, array $spec) {
		$exts = array();
		foreach ((array)($spec['extensions'] ?? array()) as $ext) {
			$exts[] = strtolower(ltrim((string)$ext, '.'));
		}
		self::$openers[(string)$key] = array(
			'label'      => (string)($spec['label'] ?? ''),
			'extensions' => $exts,
			'url'        => $spec['url'],
			'explain'    => isset($spec['explain']) ? $spec['explain'] : null,
			'available'  => isset($spec['available']) ? $spec['available'] : null,
		);
	}

	/**
	 * Something that makes a new file in a folder. A plugin declares one in
	 * its plugin.json ("available" a public static method of "class"):
	 *
	 *   "contracts": { "drive_creator": [
	 *       { "key": "office_document", "label": "Document", "action": "office_editor/office_editor_create",
	 *         "params": { "kind": "document" }, "class": "OfficeEditor", "available": "creatorAvailable" } ] }
	 *
	 * registerCreator() names one in code (a test's stand-in). $spec:
	 *   - label:     the New menu text, e.g. "Document"
	 *   - action:    the API action that creates the file and returns
	 *                `{url}`, the page that opens it; it is posted
	 *                {folder_id, name} plus params
	 *   - params:    optional fixed fields posted with every call
	 *   - available: optional callable($folder_or_null, $user_id) => true, or a
	 *                one-line reason it cannot create here
	 */
	public static function registerCreator($key, array $spec) {
		self::$creators[(string)$key] = array(
			'label'     => (string)($spec['label'] ?? ''),
			'action'    => (string)($spec['action'] ?? ''),
			'params'    => (array)($spec['params'] ?? array()),
			'available' => isset($spec['available']) ? $spec['available'] : null,
		);
	}

	/** Forget every registration (tests). */
	public static function resetOpenersForTest() {
		self::$openers = array();
		self::$creators = array();
	}

	/**
	 * Every opener by key: those registered in code, then those the active
	 * plugins declare. With the declared ones unreadable, the rest.
	 */
	private static function openers() {
		$openers = self::$openers;
		try {
			foreach (PluginContracts::entries('drive_opener') as $entry) {
				$url = PluginContracts::callableOf($entry, 'url');
				if (isset($openers[$entry['key']]) || $url === null) {
					continue;
				}
				$exts = array();
				foreach ($entry['extensions'] as $ext) {
					$exts[] = strtolower(ltrim((string)$ext, '.'));
				}
				$openers[$entry['key']] = array(
					'label'      => $entry['label'],
					'extensions' => $exts,
					'url'        => $url,
					'explain'    => isset($entry['explain']) ? PluginContracts::callableOf($entry, 'explain') : null,
					'available'  => isset($entry['available']) ? PluginContracts::callableOf($entry, 'available') : null,
				);
			}
		} catch (Throwable $e) {
			error_log('DriveHelper: declared openers could not be read: ' . $e->getMessage());
		}
		return $openers;
	}

	/** Every creator by key: those registered in code, then those the active plugins declare. */
	private static function creators() {
		$creators = self::$creators;
		try {
			foreach (PluginContracts::entries('drive_creator') as $entry) {
				if (isset($creators[$entry['key']])) {
					continue;
				}
				$available = null;
				if (isset($entry['available'])) {
					$available = PluginContracts::callableOf($entry, 'available');
					if ($available === null) {
						continue;   // it cannot say whether it may create here: not offered
					}
				}
				$creators[$entry['key']] = array(
					'label'     => $entry['label'],
					'action'    => $entry['action'],
					'params'    => (array)($entry['params'] ?? array()),
					'available' => $available,
				);
			}
		} catch (Throwable $e) {
			error_log('DriveHelper: declared creators could not be read: ' . $e->getMessage());
		}
		return $creators;
	}

	/**
	 * The openers that apply to $file for $user_id, as
	 * [{key, label, url}] or [{key, label, explain}]. Only Drive's own live
	 * files get openers; a file another feature stored stays download-only.
	 */
	public static function open_with_for($file, $user_id) {
		if ($file->get('fil_source') !== File::SOURCE_DRIVE) {
			return array();
		}
		if ($file->get('fil_delete_time') !== null && $file->get('fil_delete_time') !== '') {
			return array();
		}
		$openers = self::openers();
		if (empty($openers)) {
			return array();
		}
		$ext = strtolower(pathinfo((string)$file->get('fil_title'), PATHINFO_EXTENSION));
		if ($ext === '') {
			return array();
		}
		$out = array();
		foreach ($openers as $key => $op) {
			if (!in_array($ext, $op['extensions'], true)) {
				continue;
			}
			try {
				$url = call_user_func($op['url'], $file, (int)$user_id);
				if (is_string($url) && $url !== '') {
					$out[] = array('key' => $key, 'label' => $op['label'], 'url' => $url);
					continue;
				}
				$why = $op['explain'] ? call_user_func($op['explain'], $file, (int)$user_id) : null;
				if (is_string($why) && $why !== '') {
					$out[] = array('key' => $key, 'label' => $op['label'], 'explain' => $why);
				}
			} catch (Throwable $e) {
				error_log('DriveHelper: opener ' . $key . ' failed for file ' . (int)$file->key . ': ' . $e->getMessage());
			}
		}
		return $out;
	}

	/**
	 * What $user_id could open once a file is in their Drive, for a feature
	 * that offers to put one there (the mail reader's "Open in editor" on an
	 * attachment): one entry per opener that declares `available` and did not
	 * answer null, as {key, label, extensions} or, where the member cannot,
	 * {key, label, extensions, explain}. Nothing while Drive is off.
	 *
	 * @return array<int,array{key:string,label:string,extensions:array,explain?:string}>
	 */
	public static function opener_offers($user_id) {
		if (!Globalvars::get_instance()->get_setting('drive_active')) {
			return array();
		}
		$out = array();
		foreach (self::openers() as $key => $op) {
			if (!$op['available']) {
				continue;
			}
			try {
				$ok = call_user_func($op['available'], (int)$user_id);
			} catch (Throwable $e) {
				error_log('DriveHelper: opener ' . $key . ' availability failed: ' . $e->getMessage());
				continue;
			}
			$entry = array('key' => (string)$key, 'label' => $op['label'], 'extensions' => $op['extensions']);
			if ($ok === true) {
				$out[] = $entry;
			} elseif (is_string($ok) && $ok !== '') {
				$out[] = $entry + array('explain' => $ok);
			}
		}
		return $out;
	}

	/**
	 * The creators available in $folder (null = the member's root), as
	 * [{key, label, action, params}] or [{key, label, explain}] where a
	 * creator says it cannot make anything here.
	 */
	public static function create_options_for($folder, $user_id) {
		$out = array();
		foreach (self::creators() as $key => $cr) {
			try {
				$ok = $cr['available'] ? call_user_func($cr['available'], $folder, (int)$user_id) : true;
			} catch (Throwable $e) {
				error_log('DriveHelper: creator ' . $key . ' failed: ' . $e->getMessage());
				continue;
			}
			if ($ok === true) {
				$out[] = array('key' => $key, 'label' => $cr['label'], 'action' => $cr['action'], 'params' => (object)$cr['params']);
			} elseif (is_string($ok) && $ok !== '') {
				$out[] = array('key' => $key, 'label' => $cr['label'], 'explain' => $ok);
			}
		}
		return $out;
	}

	/**
	 * The other places this member's files live — every listable origin tag
	 * other than Drive's own with at least one live file owned by them, with
	 * its count. This is what the Drive rail offers under "Also in your
	 * account": a mail attachment or a chat upload is the member's file and
	 * counts against nothing here, but it is theirs to find and download.
	 *
	 * @return array<int,array{key:string,label:string,count:int}>
	 */
	public static function other_sources_for_user($user_id) {
		self::require_classes();
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT COALESCE(fil_source, :none) AS src, COUNT(*) AS n
			   FROM fil_files
			  WHERE fil_usr_user_id = :uid AND fil_delete_time IS NULL
			  GROUP BY 1");
		$q->execute(array(':uid' => (int)$user_id, ':none' => File::SOURCE_UNCLASSIFIED));
		$counts = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$counts[(string)$row['src']] = (int)$row['n'];
		}
		$out = array();
		foreach (File::source_catalog() as $key => $spec) {
			if ($key === File::SOURCE_DRIVE || !empty($spec['internal']) || empty($counts[$key])) {
				continue;
			}
			$out[] = array('key' => $key, 'label' => $spec['label'], 'count' => $counts[$key]);
		}
		return $out;
	}

	/** The origin tags a Drive "source" view may show: listable, and not Drive's own. */
	public static function browsable_other_sources() {
		self::require_classes();
		$out = array();
		foreach (File::source_catalog() as $key => $spec) {
			if ($key !== File::SOURCE_DRIVE && empty($spec['internal'])) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * A safe SQL IN-list body from an array of ids. Every id is int-cast, so the
	 * result is literal-safe; an empty set becomes 'NULL', which matches nothing
	 * (an empty IN () is a syntax error, and the "matches nothing" reading is
	 * always what the callers want).
	 */
	public static function int_in_list($ids) {
		$clean = array_values(array_filter(array_map('intval', (array)$ids)));
		return empty($clean) ? 'NULL' : implode(',', $clean);
	}

	/** @var array<int,array> per-request sync-metadata memo, by file id */
	private static $sync_meta_memo = array();

	/**
	 * Content identity for a set of files — the two facts a sync client needs
	 * that do not live on the file row: the head blob's hash, and the change-feed
	 * position that established the current content.
	 *
	 * Two queries for the whole set. Any listing that exports many files primes
	 * this first so file_export() never queries per row.
	 *
	 * @return array<int,array{content_sha256:?string,head_change_id:int}>
	 */
	public static function prime_sync_meta(array $file_ids) {
		$ids = array_values(array_unique(array_filter(array_map('intval', $file_ids))));
		$want = array();
		foreach ($ids as $id) {
			if (!isset(self::$sync_meta_memo[$id])) {
				$want[] = $id;
			}
		}
		if (empty($want)) {
			return self::$sync_meta_memo;
		}
		$in = implode(',', $want);
		$dblink = DbConnector::get_instance()->get_db_link();

		foreach ($want as $id) {
			self::$sync_meta_memo[$id] = array('content_sha256' => null, 'head_change_id' => 0);
		}

		$q = $dblink->query(
			"SELECT f.fil_file_id, b.fbb_sha256
			   FROM fil_files f
			   LEFT JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
			  WHERE f.fil_file_id IN ($in)");
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$sha = $row['fbb_sha256'];
			self::$sync_meta_memo[(int)$row['fil_file_id']]['content_sha256'] =
				($sha === null || $sha === '') ? null : (string)$sha;
		}

		// The head content position. 'created' counts alongside 'content': both
		// establish head bytes, and a file uploaded once and never revised has
		// only a 'created' row. A file that predates the feed has neither and
		// stays at 0 — a client treats that as "no feed proof, compare hashes".
		$q = $dblink->query(
			"SELECT fch_entity_id, MAX(fch_file_change_id) AS head
			   FROM fch_file_changes
			  WHERE fch_entity_type = 'file'
			    AND fch_change_kind IN ('content', 'created')
			    AND fch_entity_id IN ($in)
			  GROUP BY fch_entity_id");
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			self::$sync_meta_memo[(int)$row['fch_entity_id']]['head_change_id'] = (int)$row['head'];
		}

		return self::$sync_meta_memo;
	}

	/** Sync metadata for one file, from the memo when a batch already primed it. */
	public static function sync_meta_for($file_id) {
		$file_id = (int)$file_id;
		if (!isset(self::$sync_meta_memo[$file_id])) {
			self::prime_sync_meta(array($file_id));
		}
		return isset(self::$sync_meta_memo[$file_id])
			? self::$sync_meta_memo[$file_id]
			: array('content_sha256' => null, 'head_change_id' => 0);
	}

	/**
	 * Forget a file's memoized sync metadata. A mutation that changes head
	 * content within the same request (upload complete, version restore) calls
	 * this so the export it returns reflects what it just wrote.
	 */
	public static function forget_sync_meta($file_id) {
		unset(self::$sync_meta_memo[(int)$file_id]);
	}

	/** The smallest configured image size variant key, for thumbnails (or null). */
	public static function thumb_size_key() {
		require_once(PathHelper::getIncludePath('includes/ImageSizeRegistry.php'));
		$sizes = ImageSizeRegistry::get_sizes();
		if (empty($sizes)) {
			return null;
		}
		// Pick the variant with the smallest configured width.
		$best = null;
		$best_w = PHP_INT_MAX;
		foreach ($sizes as $key => $cfg) {
			$w = isset($cfg['width']) ? (int)$cfg['width'] : PHP_INT_MAX;
			if ($w > 0 && $w < $best_w) {
				$best_w = $w;
				$best = $key;
			}
		}
		return $best;
	}

	/** @var array<int,array<int,bool>> per-request starred-set memo, by user id */
	private static $starred_memo = array();

	/** Starred file ids for a user, as a set keyed by id (one query per request). */
	public static function starred_file_ids($user_id) {
		$user_id = (int)$user_id;
		if (isset(self::$starred_memo[$user_id])) {
			return self::$starred_memo[$user_id];
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT rct_entity_id FROM rct_reactions
			  WHERE rct_usr_user_id = ? AND rct_entity_type = 'file' AND rct_delete_time IS NULL");
		$q->execute(array($user_id));
		$set = array();
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$set[(int)$id] = true;
		}
		self::$starred_memo[$user_id] = $set;
		return $set;
	}

	/**
	 * Every live folder a user owns, flattened with a display path, for move /
	 * destination pickers. One query; paths computed in PHP.
	 * Returns array of ['id'=>int, 'name'=>string, 'path'=>string] sorted by path.
	 */
	public static function all_folders_flat($user_id) {
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT fol_folder_id, fol_parent_folder_id, fol_name
			   FROM fol_folders
			  WHERE fol_usr_user_id = ? AND fol_delete_time IS NULL");
		$q->execute(array((int)$user_id));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);

		$by_id = array();
		foreach ($rows as $r) {
			$by_id[(int)$r['fol_folder_id']] = array(
				'name'   => $r['fol_name'],
				'parent' => $r['fol_parent_folder_id'] !== null ? (int)$r['fol_parent_folder_id'] : 0,
			);
		}

		$path_of = function ($id) use (&$path_of, $by_id) {
			$parts = array();
			$cap = 64;
			$cur = (int)$id;
			while ($cur > 0 && isset($by_id[$cur]) && $cap-- > 0) {
				array_unshift($parts, $by_id[$cur]['name']);
				$cur = $by_id[$cur]['parent'];
			}
			return '/' . implode('/', $parts);
		};

		$out = array();
		foreach ($by_id as $id => $meta) {
			$out[] = array('id' => (int)$id, 'name' => $meta['name'], 'path' => $path_of($id));
		}
		usort($out, function ($a, $b) { return strcmp($a['path'], $b['path']); });
		return $out;
	}

	/** Blob sizes for a set of file ids, as id => bytes (one query). */
	public static function file_sizes(array $file_ids) {
		$ids = array_values(array_filter(array_map('intval', $file_ids)));
		if (empty($ids)) {
			return array();
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$in = implode(',', $ids);
		$q = $dblink->query(
			"SELECT f.fil_file_id, COALESCE(b.fbb_size_bytes, 0) AS size
			   FROM fil_files f
			   LEFT JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
			  WHERE f.fil_file_id IN ($in)");
		$map = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$map[(int)$row['fil_file_id']] = (int)$row['size'];
		}
		return $map;
	}

	/** The most one request from outside may carry: Apache refuses more (host_housekeeping.sh, section 1b). */
	const UPLOAD_CHUNK_MAX_BYTES = 67108864;

	/** The size of the pieces an upload is asked to come in, in bytes. */
	public static function upload_chunk_bytes(): int {
		$chunk = (int)Globalvars::get_instance()->get_setting('drive_upload_chunk_bytes');
		return $chunk > 0 ? min($chunk, self::UPLOAD_CHUNK_MAX_BYTES) : 8388608;
	}

	/**
	 * Take one of Drive's locks, however long its holder needs: a large file
	 * being stored or a large folder being trashed can hold one for minutes.
	 */
	private static function wait_for_lock($sql, $lock_class, $id) {
		DbConnector::without_time_limits(function () use ($sql, $lock_class, $id) {
			$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
			$q->execute(array($lock_class, (int)$id));
		});
	}

	// ------------------------------------------------------------------
	// Quota serialization — one storage admission at a time per owner
	// ------------------------------------------------------------------

	const QUOTA_LOCK_CLASS = 42002; // pg advisory lock namespace for Drive quota

	/**
	 * Serialize quota admission for an owner (session-scoped Postgres advisory
	 * lock): upload_complete takes this, recomputes usage fresh, and only then
	 * ingests — so N uploads opened while under quota cannot all land past it.
	 * Always pair with quota_unlock() in a finally.
	 */
	public static function quota_lock($user_id) {
		self::wait_for_lock("SELECT pg_advisory_lock(?, ?)", self::QUOTA_LOCK_CLASS, $user_id);
	}

	public static function quota_unlock($user_id) {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_unlock(?, ?)");
		$q->execute(array(self::QUOTA_LOCK_CLASS, (int)$user_id));
	}

	// ------------------------------------------------------------------
	// Placement serialization — a folder cannot be trashed mid-placement
	// ------------------------------------------------------------------

	const PLACEMENT_LOCK_CLASS = 42003; // pg advisory lock namespace for placement

	/**
	 * Serialize putting something INTO a folder against putting that folder in
	 * the trash (session-scoped Postgres advisory lock, keyed on the folder).
	 *
	 * Every placement verb reads the destination, decides it is not trashed, and
	 * then does work — quota, bytes, sealing, thumbnails — before the row lands.
	 * The trash cascade meanwhile marks the folder deleted and then sweeps the
	 * children it can see. Those two overlap: a cascade that runs entirely
	 * inside a placement's window trashes the folder, finds no children, and
	 * leaves the new row live underneath it. Nothing lists it and no sync client
	 * can place it, so it is unreachable — and a client that has been told
	 * about it waits for a parent that will never arrive.
	 *
	 * Holding this lock across the re-read and the write leaves only two
	 * orderings, both safe: the placement finishes first and the cascade sweeps
	 * what it made, or the cascade finishes first and the placement sees a
	 * trashed destination and refuses.
	 *
	 * Always pair with placement_unlock() in a finally; prefer place_into().
	 */
	public static function placement_lock($folder_id) {
		self::wait_for_lock("SELECT pg_advisory_lock(?, ?)", self::PLACEMENT_LOCK_CLASS, $folder_id);
	}

	public static function placement_unlock($folder_id) {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_unlock(?, ?)");
		$q->execute(array(self::PLACEMENT_LOCK_CLASS, (int)$folder_id));
	}

	/**
	 * Run $write with the destination folder held against the trash, and refuse
	 * if it is already there.
	 *
	 * $write receives the freshly re-read destination Folder (null at the root)
	 * and its return value is passed straight back. A destination that went to
	 * the trash raises DriveDestinationTrashedException, which callers turn into
	 * their own parent_trashed refusal — they each have cleanup of their own to
	 * do (a staged upload to discard, bytes to drop) that only they know about.
	 *
	 * The Drive root is not a folder and can never be trashed, so folder_id 0
	 * runs $write with no lock at all.
	 */
	public static function place_into($folder_id, callable $write) {
		$folder_id = (int)$folder_id;
		if ($folder_id <= 0) {
			return $write(null);
		}
		self::placement_lock($folder_id);
		try {
			$fresh = self::load_folder($folder_id);
			if (!$fresh) {
				throw new DriveDestinationTrashedException('Destination folder not found.');
			}
			if (self::folder_is_trashed($fresh)) {
				throw new DriveDestinationTrashedException('That folder is in the trash.');
			}
			return $write($fresh);
		} finally {
			self::placement_unlock($folder_id);
		}
	}

	// ------------------------------------------------------------------
	// Trash against what it never saw — one lock per owner
	// ------------------------------------------------------------------

	const TRASH_LOCK_CLASS = 42004; // pg advisory lock namespace for trash-versus-write

	/**
	 * Hold an owner's Drive against a trash while a write lands (shared: writes
	 * do not hold each other back).
	 *
	 * A trash that carries `unchanged_since` refuses when something it would
	 * take changed after that cursor (drive_trash_unchanged_since). The check
	 * means nothing unless nothing can land between it and the marking, so every
	 * write the check reads — a placement, a content replace, a move, a restore
	 * — holds this around its write AND its change row, and the trash holds it
	 * exclusively around its check and every mark. Keyed on the entity's OWNER,
	 * not the actor, so an editor's write into a shared folder is held by the
	 * owner's lock; a move cannot cross owners, so a write has exactly one.
	 *
	 * One lock per request whatever the size of the tree: a lock per folder of
	 * a subtree can exhaust Postgres's shared lock table on a large one.
	 *
	 * Order: always before a folder's placement lock, which the trash takes
	 * after this one -- taken the other way round, a write holding a folder
	 * and a trash holding the owner wait on each other for ever. The quota
	 * lock, which a trash never takes, may come before it. Always pair with
	 * owner_write_unlock() in a finally.
	 */
	public static function owner_write_lock($owner_id) {
		self::wait_for_lock("SELECT pg_advisory_lock_shared(?, ?)", self::TRASH_LOCK_CLASS, $owner_id);
	}

	public static function owner_write_unlock($owner_id) {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_unlock_shared(?, ?)");
		$q->execute(array(self::TRASH_LOCK_CLASS, (int)$owner_id));
	}

	/**
	 * The trash's side of owner_write_lock(): exclusive, around the check and
	 * every mark. A large trash holds the owner's writes back for its duration.
	 * Always pair with owner_trash_unlock() in a finally.
	 */
	public static function owner_trash_lock($owner_id) {
		self::wait_for_lock("SELECT pg_advisory_lock(?, ?)", self::TRASH_LOCK_CLASS, $owner_id);
	}

	public static function owner_trash_unlock($owner_id) {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT pg_advisory_unlock(?, ?)");
		$q->execute(array(self::TRASH_LOCK_CLASS, (int)$owner_id));
	}

	/**
	 * The newest change after $since that a trash of this entity would take
	 * without the caller having seen it, or null when there is none.
	 *
	 * Read on the same clock the change feed hands out (fch_file_change_id).
	 * A cursor the feed would reset — older than the oldest retained change, or
	 * any cursor while the feed is empty — proves nothing about the gap and is
	 * answered with the cursor itself. Zero means nothing was agreed: any
	 * retained change counts.
	 *
	 * For a folder, anywhere in its live subtree: a file created, edited, moved
	 * or restored there, or a subfolder moved or restored there — its files
	 * arrive with rows older than the cursor, and only its own row says it came.
	 * A rename, a grant or level change, and an empty subfolder created there do
	 * not count: none is content the caller failed to see. For a file, a create,
	 * an edit or a restore of that file.
	 *
	 * Call it holding owner_trash_lock().
	 */
	public static function trash_changed_since($entity_type, $entity, $since) {
		$since = (int)$since;
		$dblink = DbConnector::get_instance()->get_db_link();
		if ($since > 0) {
			$min_id = $dblink->query("SELECT MIN(fch_file_change_id) FROM fch_file_changes")->fetchColumn();
			if ($min_id === null || $min_id === false || $since + 1 < (int)$min_id) {
				return $since;
			}
		}
		$content_kinds = array(FileChange::KIND_CREATED, FileChange::KIND_CONTENT, FileChange::KIND_MOVED, FileChange::KIND_RESTORED);
		if ($entity_type === self::ENTITY_FILE) {
			$q = $dblink->prepare(
				"SELECT MAX(fch_file_change_id) FROM fch_file_changes
				  WHERE fch_file_change_id > ? AND fch_entity_type = ? AND fch_entity_id = ?
				    AND fch_change_kind IN (?, ?, ?)");
			$q->execute(array($since, self::ENTITY_FILE, (int)$entity->key,
				FileChange::KIND_CREATED, FileChange::KIND_CONTENT, FileChange::KIND_RESTORED));
			$newest = $q->fetchColumn();
			return ($newest === null || $newest === false) ? null : (int)$newest;
		}
		$root = (int)$entity->key;
		$subfolders = self::descendant_folder_ids($root);
		$folders = array_merge(array($root), $subfolders);
		$in = implode(',', array_map('intval', $folders));
		$files = $dblink->query(
			"SELECT fil_file_id FROM fil_files
			  WHERE fil_fol_folder_id IN ($in) AND fil_delete_time IS NULL")->fetchAll(PDO::FETCH_COLUMN);
		$newest = null;
		if ($files) {
			$file_in = implode(',', array_map('intval', $files));
			$kind_in = implode(',', array_map(array($dblink, 'quote'), $content_kinds));
			$q = $dblink->prepare(
				"SELECT MAX(fch_file_change_id) FROM fch_file_changes
				  WHERE fch_file_change_id > ? AND fch_entity_type = ?
				    AND fch_entity_id IN ($file_in) AND fch_change_kind IN ($kind_in)");
			$q->execute(array($since, self::ENTITY_FILE));
			$found = $q->fetchColumn();
			if ($found !== null && $found !== false) {
				$newest = (int)$found;
			}
		}
		if ($subfolders) {
			$sub_in = implode(',', array_map('intval', $subfolders));
			$q = $dblink->prepare(
				"SELECT MAX(fch_file_change_id) FROM fch_file_changes
				  WHERE fch_file_change_id > ? AND fch_entity_type = ?
				    AND fch_entity_id IN ($sub_in) AND fch_change_kind IN (?, ?)");
			$q->execute(array($since, self::ENTITY_FOLDER, FileChange::KIND_MOVED, FileChange::KIND_RESTORED));
			$found = $q->fetchColumn();
			if ($found !== null && $found !== false) {
				$newest = max((int)$newest, (int)$found);
			}
		}
		return $newest;
	}

	// ------------------------------------------------------------------
	// Tree — depth, ancestry, cycles
	// ------------------------------------------------------------------

	/**
	 * Ancestor folder ids of $folder_id, immediate parent first up to the root.
	 * One recursive-CTE query, bounded by the depth cap (a malformed cycle
	 * can't loop forever).
	 */
	public static function ancestors($folder_id) {
		$folder_id = (int)$folder_id;
		if ($folder_id <= 0) {
			return array();
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"WITH RECURSIVE chain AS (
			    SELECT f.fol_parent_folder_id AS id, 1 AS lvl
			      FROM fol_folders f WHERE f.fol_folder_id = :start
			  UNION ALL
			    SELECT f.fol_parent_folder_id, c.lvl + 1
			      FROM fol_folders f
			      JOIN chain c ON f.fol_folder_id = c.id
			     WHERE c.id IS NOT NULL AND c.lvl < :cap
			 )
			 SELECT id FROM chain WHERE id IS NOT NULL ORDER BY lvl ASC");
		$q->bindValue(':start', $folder_id, PDO::PARAM_INT);
		$q->bindValue(':cap', self::max_depth() + 2, PDO::PARAM_INT);
		$q->execute();
		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	/** Depth of a folder: 0 at the root's direct children's parent... i.e. a
	 *  root-level folder (null parent) has depth 1; each level adds one. */
	public static function depth($folder_id) {
		if ((int)$folder_id <= 0) {
			return 0; // the implicit drive root
		}
		return 1 + count(self::ancestors($folder_id));
	}

	/**
	 * Would moving $folder_id under $new_parent_id create a cycle? True when the
	 * new parent is the folder itself or one of its descendants.
	 */
	public static function would_create_cycle($folder_id, $new_parent_id) {
		$folder_id = (int)$folder_id;
		$new_parent_id = (int)$new_parent_id;
		if ($new_parent_id <= 0) {
			return false; // moving to root never cycles
		}
		if ($new_parent_id === $folder_id) {
			return true;
		}
		// If folder_id appears among the new parent's ancestors, the new parent is
		// a descendant of folder_id -> cycle.
		return in_array($folder_id, self::ancestors($new_parent_id), true);
	}

	/**
	 * Deepest level reachable below $folder_id, relative to that folder (0 when it
	 * has no live subfolders). One recursive-CTE query, depth-capped. Used to keep
	 * a moved subtree within the depth cap.
	 */
	public static function subtree_height($folder_id) {
		$folder_id = (int)$folder_id;
		if ($folder_id <= 0) {
			return 0;
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"WITH RECURSIVE sub AS (
			    SELECT f.fol_folder_id AS id, 1 AS lvl
			      FROM fol_folders f
			     WHERE f.fol_parent_folder_id = :start AND f.fol_delete_time IS NULL
			  UNION ALL
			    SELECT f.fol_folder_id, s.lvl + 1
			      FROM fol_folders f
			      JOIN sub s ON f.fol_parent_folder_id = s.id
			     WHERE f.fol_delete_time IS NULL AND s.lvl < :cap
			 )
			 SELECT COALESCE(MAX(lvl), 0) FROM sub");
		$q->bindValue(':start', $folder_id, PDO::PARAM_INT);
		$q->bindValue(':cap', self::max_depth() + 2, PDO::PARAM_INT);
		$q->execute();
		return (int)$q->fetchColumn();
	}

	/**
	 * Every live descendant folder id below $folder_id (the folder itself
	 * excluded), depth-capped. One recursive-CTE query — shared-folder search
	 * expands granted folders to their subtrees with this.
	 */
	public static function descendant_folder_ids($folder_id) {
		$folder_id = (int)$folder_id;
		if ($folder_id <= 0) {
			return array();
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"WITH RECURSIVE sub AS (
			    SELECT f.fol_folder_id AS id, 1 AS lvl
			      FROM fol_folders f
			     WHERE f.fol_parent_folder_id = :start AND f.fol_delete_time IS NULL
			  UNION ALL
			    SELECT f.fol_folder_id, s.lvl + 1
			      FROM fol_folders f
			      JOIN sub s ON f.fol_parent_folder_id = s.id
			     WHERE f.fol_delete_time IS NULL AND s.lvl < :cap
			 )
			 SELECT id FROM sub");
		$q->bindValue(':start', $folder_id, PDO::PARAM_INT);
		$q->bindValue(':cap', self::max_depth() + 2, PDO::PARAM_INT);
		$q->execute();
		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	// ------------------------------------------------------------------
	// Names
	// ------------------------------------------------------------------

	/**
	 * Why a Drive file or folder may not take $name, or '' when it may.
	 *
	 * '.' and '..' name the folder itself and the folder above it on every
	 * computer, so a synced item wearing one would be written somewhere other
	 * than its own place. The sync client escapes them as well; this keeps
	 * them from being stored at all.
	 */
	public static function name_refusal(string $name): string {
		if ($name === '.' || $name === '..') {
			return 'A name cannot be only . or ..';
		}
		return '';
	}

	// ------------------------------------------------------------------
	// Sibling-name uniqueness
	// ------------------------------------------------------------------

	/**
	 * Is there a live sibling folder owned by $user_id under $parent_id already
	 * named $name (case-sensitive, excluding $exclude_id)? The partial unique
	 * index is the backstop; this returns a clean error instead of a DB throw.
	 */
	public static function folder_name_taken($user_id, $parent_id, $name, $exclude_id = 0) {
		return self::folder_name_holder($user_id, $parent_id, $name, $exclude_id) !== null;
	}

	/**
	 * The live sibling folder folder_name_taken() finds, as a name_taken refusal
	 * names it (name_taken_data()), or null.
	 */
	public static function folder_name_holder($user_id, $parent_id, $name, $exclude_id = 0) {
		self::require_classes();
		$dblink = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT fol_folder_id, fol_name FROM fol_folders
		         WHERE fol_usr_user_id = :uid
		           AND COALESCE(fol_parent_folder_id, 0) = :pid
		           AND fol_name = :name
		           AND fol_delete_time IS NULL
		           AND fol_folder_id <> :exclude
		         LIMIT 1";
		$q = $dblink->prepare($sql);
		$q->execute(array(
			':uid'     => (int)$user_id,
			':pid'     => (int)$parent_id,
			':name'    => $name,
			':exclude' => (int)$exclude_id,
		));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row === false) {
			return null;
		}
		return array(
			'holder_type' => self::ENTITY_FOLDER,
			'holder_id'   => (int)$row['fol_folder_id'],
			'holder_name' => (string)$row['fol_name'],
		);
	}

	/**
	 * Save a folder whose sibling name has just been checked, telling a lost
	 * name race apart from a genuine failure.
	 *
	 * folder_name_taken() is a fast path, not a guarantee: two writers can both
	 * pass it and both reach the insert, and the partial unique index refuses
	 * the loser. Rather than reading the driver's error text, this asks the same
	 * question a second time — if the name is taken now, the race is the whole
	 * explanation, and the caller answers exactly as it would have a moment
	 * earlier. Anything else is rethrown untouched.
	 *
	 * The caller that needs this most is a sync client: it retries an
	 * unexplained database failure forever, but it knows what to do with a name
	 * that is already taken.
	 *
	 * Returns TRUE when the folder saved, FALSE when the name was taken meanwhile.
	 */
	public static function save_folder_unless_name_taken($folder) {
		self::require_classes();
		try {
			self::save_behind_savepoint($folder);
			return true;
		} catch (Exception $e) {
			if (strpos($e->getMessage(), '23505') === false) {
				throw $e; // not a uniqueness refusal — nothing here explains it
			}
			$taken = self::folder_name_taken(
				(int)$folder->get('fol_usr_user_id'),
				(int)$folder->get('fol_parent_folder_id'),
				$folder->get('fol_name'),
				(int)$folder->key
			);
			if ($taken) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Is there a live sibling FILE owned by $user_id in $folder_id already titled
	 * $title (excluding $exclude_id)? `$folder_id` 0 means the drive root.
	 *
	 * Drive files only. fil_files is platform-wide and every other subsystem is
	 * entitled to duplicate titles.
	 */
	public static function file_name_taken($user_id, $folder_id, $title, $exclude_id = 0) {
		return self::live_file_titled($user_id, $folder_id, $title, $exclude_id) !== null;
	}

	/**
	 * The live sibling file file_name_taken() finds, as a name_taken refusal
	 * names it (name_taken_data()), or null. Its hash is the one drive_index
	 * reports as the file's content_sha256: a client holding the same bytes
	 * knows the name is held by its own upload, and adopts it rather than
	 * sending a second copy (docs/drive.md, Refusal reasons).
	 */
	public static function file_name_holder($user_id, $folder_id, $title, $exclude_id = 0) {
		$row = self::live_file_titled($user_id, $folder_id, $title, $exclude_id);
		if ($row === null) {
			return null;
		}
		$holder = array(
			'holder_type' => self::ENTITY_FILE,
			'holder_id'   => (int)$row['fil_file_id'],
			'holder_name' => (string)$row['fil_title'],
		);
		$sha = self::sync_meta_for($holder['holder_id'])['content_sha256'];
		if ($sha !== null) {
			$holder['holder_sha256'] = $sha;
		}
		return $holder;
	}

	/** The id and title of the live drive file file_name_taken() asks about, or null. */
	private static function live_file_titled($user_id, $folder_id, $title, $exclude_id) {
		self::require_classes();
		$dblink = DbConnector::get_instance()->get_db_link();
		$sql = "SELECT fil_file_id, fil_title FROM fil_files
		         WHERE fil_usr_user_id = :uid
		           AND COALESCE(fil_fol_folder_id, 0) = :fid
		           AND fil_title = :title
		           AND fil_source = 'drive'
		           AND fil_delete_time IS NULL
		           AND fil_file_id <> :exclude
		         LIMIT 1";
		$q = $dblink->prepare($sql);
		$q->execute(array(
			':uid'     => (int)$user_id,
			':fid'     => (int)$folder_id,
			':title'   => $title,
			':exclude' => (int)$exclude_id,
		));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row === false ? null : $row;
	}

	/**
	 * The data of a name_taken refusal: the reason, and the holder when there
	 * still is one and $user_id may read it (docs/drive.md, Refusal reasons).
	 * A caller granted one file alone can rename it onto the name of a sibling
	 * nobody shared with them; the name was theirs to ask about, the sibling's
	 * id and hash are not. A holder already gone by the time it is asked for --
	 * the insert race's loser asks again -- or one the caller cannot read
	 * leaves the bare reason, which a client reads as a name it cannot adopt.
	 */
	public static function name_taken_data($holder, $user_id) {
		$data = array('reason' => 'name_taken');
		if (!is_array($holder)) {
			return $data;
		}
		$entity = self::load_entity($holder['holder_type'], $holder['holder_id']);
		if (!$entity || !self::can_read($holder['holder_type'], $entity, (int)$user_id)) {
			return $data;
		}
		return $data + $holder;
	}

	/**
	 * Save a file whose sibling name has just been checked, telling a lost name
	 * race apart from a genuine failure. The file counterpart of
	 * save_folder_unless_name_taken(), and the same reasoning applies: the check
	 * is a fast path, not a guarantee, so the answer is re-derived by asking the
	 * question again rather than by reading the driver's error text.
	 *
	 * This matters most to a sync client, and the soak rig showed why. Two
	 * devices that conflict on one file both pick the same conflicted-copy name
	 * — each verified it was free on its own disk — and without a constraint the
	 * server took both. Every device could then materialize only one of them, so
	 * the rest sat unsyncable forever: 55 duplicate names and 91 files no device
	 * could ever place, and a fleet that never converged again.
	 *
	 * Returns TRUE when the file saved, FALSE when the name was taken meanwhile.
	 */
	public static function save_file_unless_name_taken($file) {
		self::require_classes();
		try {
			self::save_behind_savepoint($file);
			return true;
		} catch (Exception $e) {
			if (strpos($e->getMessage(), '23505') === false) {
				throw $e; // not a uniqueness refusal — nothing here explains it
			}
			$taken = self::file_name_taken(
				(int)$file->get('fil_usr_user_id'),
				(int)$file->get('fil_fol_folder_id'),
				$file->get('fil_title'),
				(int)$file->key
			);
			if ($taken) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Save, and inside the caller's transaction, behind a savepoint.
	 *
	 * Postgres aborts the whole transaction on a refused statement. Without
	 * this, a name race lost inside one (drive_move lands an item and its
	 * change rows as one write) would leave the name check above unable to
	 * run, and the refusal would come back as a database error instead of
	 * `name_taken`. The savepoint takes back the refused save alone. Outside a
	 * transaction the save is its own statement and needs none.
	 */
	private static function save_behind_savepoint($model) {
		$db = DbConnector::get_instance()->get_db_link();
		if (!$db->inTransaction()) {
			$model->save();
			return;
		}
		DbConnector::savepoint('drive_save', function () use ($model) {
			$model->save();
		});
	}

	// ------------------------------------------------------------------
	// Trash lifecycle — soft-delete cascade and selective restore
	// ------------------------------------------------------------------

	/**
	 * Soft-delete a folder and every descendant folder and file. All rows are
	 * stamped at (about) the same time so restore can select exactly this cascade.
	 */
	public static function soft_delete_folder_cascade($folder) {
		self::require_classes();
		$folder_id = (int)$folder->key;

		// Held across marking this folder deleted AND sweeping what is directly
		// inside it — the same lock every placement verb takes on its destination
		// (see place_into). Without it a placement running concurrently lands its
		// row after this sweep has already looked, leaving it live under a folder
		// nothing lists.
		self::placement_lock($folder_id);
		try {
			// Delete this folder FIRST so its delete_time is the earliest in the
			// cascade — selective restore keeps only descendants with a delete_time
			// at/after the folder's, so an independently-trashed child (deleted before
			// this cascade) is left in the trash.
			$folder->soft_delete();

			// Files directly in this folder.
			$files = new MultiFile(array('folder_id' => $folder_id, 'deleted' => false));
			$files->load();
			foreach ($files as $file) {
				$file->soft_delete();
			}

			// Descendant folders, read while still holding this folder's lock so a
			// subfolder cannot be created here and missed. Each takes its own lock
			// when it recurses; the order is always parent before child, which is
			// what keeps two overlapping cascades from deadlocking.
			$subfolders = new MultiFolder(array('parent_id' => $folder_id, 'deleted' => false));
			$subfolders->load();
		} finally {
			self::placement_unlock($folder_id);
		}

		foreach ($subfolders as $sub) {
			self::soft_delete_folder_cascade($sub);
		}
	}

	/**
	 * Impact summary for a "Delete forever" confirmation: how many files and
	 * folders will be destroyed and how many bytes reclaimed. For a file it is
	 * just that file; for a folder it is the whole subtree (live or trashed).
	 */
	public static function delete_impact($entity_type, $entity) {
		self::require_classes();
		if ($entity_type === self::ENTITY_FILE) {
			$size = 0;
			$blob_id = (int)$entity->get('fil_fbb_file_blob_id');
			if ($blob_id > 0) {
				$dblink = DbConnector::get_instance()->get_db_link();
				$q = $dblink->prepare("SELECT fbb_size_bytes FROM fbb_file_blobs WHERE fbb_file_blob_id = ?");
				$q->execute(array($blob_id));
				$size = (int)$q->fetchColumn();
			}
			return array('files' => 1, 'folders' => 0, 'bytes' => $size);
		}

		$impact = array('files' => 0, 'folders' => 1, 'bytes' => 0);
		$folder_id = (int)$entity->get('fol_folder_id');

		// Files directly under this folder (live or trashed).
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			"SELECT COUNT(*) AS c, COALESCE(SUM(b.fbb_size_bytes), 0) AS bytes
			   FROM fil_files f
			   LEFT JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
			  WHERE f.fil_fol_folder_id = ?");
		$q->execute(array($folder_id));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		$impact['files'] += (int)$row['c'];
		$impact['bytes'] += (int)$row['bytes'];

		// Recurse into all subfolders (live or trashed).
		$qs = $dblink->prepare("SELECT fol_folder_id FROM fol_folders WHERE fol_parent_folder_id = ?");
		$qs->execute(array($folder_id));
		foreach ($qs->fetchAll(PDO::FETCH_COLUMN) as $sid) {
			$sub = self::load_folder($sid);
			if ($sub) {
				$sub_impact = self::delete_impact(self::ENTITY_FOLDER, $sub);
				$impact['files']   += $sub_impact['files'];
				$impact['folders'] += $sub_impact['folders'];
				$impact['bytes']   += $sub_impact['bytes'];
			}
		}
		return $impact;
	}

	/**
	 * Permanently delete a file or a whole folder subtree. For a folder this
	 * recursively permanent-deletes every descendant file (releasing blob
	 * refcounts) and subfolder before the folder itself — the deliberate
	 * "user asked for it gone" path, distinct from the FK 'null' orphan rule that
	 * covers an out-of-band folder permanent-delete.
	 */
	public static function permanent_delete_tree($entity_type, $entity) {
		self::require_classes();
		if ($entity_type === self::ENTITY_FILE) {
			$entity->permanent_delete();
			return;
		}

		$folder_id = (int)$entity->get('fol_folder_id');
		$dblink = DbConnector::get_instance()->get_db_link();

		// Files directly under this folder (live or trashed).
		$qf = $dblink->prepare("SELECT fil_file_id FROM fil_files WHERE fil_fol_folder_id = ?");
		$qf->execute(array($folder_id));
		foreach ($qf->fetchAll(PDO::FETCH_COLUMN) as $fid) {
			$file = self::load_file($fid);
			if ($file) {
				$file->permanent_delete();
			}
		}

		// Subfolders (recurse), then this folder.
		$qs = $dblink->prepare("SELECT fol_folder_id FROM fol_folders WHERE fol_parent_folder_id = ?");
		$qs->execute(array($folder_id));
		foreach ($qs->fetchAll(PDO::FETCH_COLUMN) as $sid) {
			$sub = self::load_folder($sid);
			if ($sub) {
				self::permanent_delete_tree(self::ENTITY_FOLDER, $sub);
			}
		}

		$entity->permanent_delete();
	}

	/**
	 * Restore a soft-deleted folder and only the descendants that were deleted
	 * with it (delete_time >= the folder's own delete_time), per the
	 * deletion-system selective-restore recipe. Children deleted independently
	 * earlier stay in the trash.
	 */
	public static function restore_folder_cascade($folder) {
		self::require_classes();
		$folder_id = (int)$folder->get('fol_folder_id');
		$cutoff = $folder->get('fol_delete_time'); // capture BEFORE undelete

		$folder->undelete();

		if ($cutoff === null || $cutoff === '') {
			return; // wasn't actually trashed
		}

		$dblink = DbConnector::get_instance()->get_db_link();

		// Restore files in this folder deleted at/after the cutoff. Go through the
		// model's undelete() so the blob's visibility placement is flipped back.
		$qf = $dblink->prepare(
			"SELECT fil_file_id FROM fil_files
			  WHERE fil_fol_folder_id = ? AND fil_delete_time >= ?");
		$qf->execute(array($folder_id, $cutoff));
		$file_ids = $qf->fetchAll(PDO::FETCH_COLUMN);
		foreach ($file_ids as $fid) {
			$file = self::load_file($fid); // pkey load includes soft-deleted rows
			if ($file) {
				$file->undelete();
			}
		}

		// Recurse into subfolders trashed at/after the cutoff.
		$qs = $dblink->prepare(
			"SELECT fol_folder_id FROM fol_folders
			  WHERE fol_parent_folder_id = ? AND fol_delete_time >= ?");
		$qs->execute(array($folder_id, $cutoff));
		$sub_ids = $qs->fetchAll(PDO::FETCH_COLUMN);
		foreach ($sub_ids as $sid) {
			$sub = self::load_folder($sid);
			if ($sub) {
				self::restore_folder_cascade($sub);
			}
		}
	}
}
?>
