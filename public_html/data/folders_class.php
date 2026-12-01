<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class FolderException extends SystemBaseException {}

/**
 * Folder — a node in a user's Drive tree (fol_folders).
 *
 * A folder is purely logical: it owns a name, an owner, and a parent (null =
 * drive root). Files reference their folder via fil_fol_folder_id; the drive
 * root is implicit (null parent), so there is no root row.
 *
 * Structural rules — sibling-name uniqueness among live rows, cycle rejection on
 * move, depth cap, and soft-delete cascade/selective-restore — are enforced in
 * the drive logic layer (logic/drive_*), not here; this class stays CRUD.
 *
 * @version 1.3.0 - $anchor_fact = 'folder': every row carries a Fortress anchor seal, and a Fortress
 *                  folder its sealed reader list (fol_fortress_readers; specs/fortress_new_material_anchors.md);
 *                  protection_level() checks the seal; a move re-seals the Fortress folders and files below
 * @version 1.2.0 - a folder is owned by its member: permanent_delete on the owner, not a re-home
 *                  under USER_DELETED (which collided on the sibling-name index and failed the delete)
 * @version 1.1.0
 */
class Folder extends SystemBase {
	public static $prefix = 'fol';
	public static $tablename = 'fol_folders';
	public static $access_class = 'personal';
	public static $pkey_column = 'fol_folder_id';
	public static $anchor_fact = 'folder';

	// Not a REST/AI resource — all access flows through the drive_* actions.

	// Owned: a folder is private storage with no meaning apart from its owner,
	// and it has children of its own, so the doctrine's answer is
	// permanent_delete (docs/deletion_system.md). User::permanent_delete() walks
	// the Drive first through DriveHelper::permanent_delete_tree(), which
	// releases blob references; this rule is the backstop for any row that walk
	// did not reach. fol_parent_folder_id is a self-reference with a
	// non-standard segment ('parent'), so it registers no auto-detected rule —
	// descendant lifecycle is handled in the logic layer.
	protected static $foreign_key_actions = array(
		'fol_usr_user_id' => array('action' => 'permanent_delete', 'source_class' => 'User'),
	);

	public static $field_specifications = array(
		'fol_folder_id'        => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'fol_usr_user_id'      => array('type' => 'int4', 'is_nullable' => false, 'required' => true, 'index' => true),
		'fol_parent_folder_id' => array('type' => 'int8', 'is_nullable' => true, 'index' => true),
		'fol_name'             => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true),
		// How this subtree is protected (docs/drive.md), one of the platform
		// ladder's Drive rungs: standard (plaintext), private (server custody,
		// sealed to the owner's vault, opened in-window), fortress (client
		// custody, end-to-end encrypted — docs/drive_encryption.md). Protection
		// is a property of the subtree: a folder's level is the floor for
		// everything inside it, so a child never sits below its parent.
		'fol_protection_level' => array('type' => 'varchar(16)', 'is_nullable' => false, 'default' => 'standard'),
		'fol_create_time'      => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'fol_delete_time'      => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// A Fortress folder's readers, as a JSON list of user ids, covered by its
		// seal; NULL below Fortress (FortressAnchorRows).
		'fol_fortress_readers' => array('type' => 'text', 'is_nullable' => true),
		// The Fortress anchor's own columns (FortressAnchor): written only by the anchor.
		'fol_anchor_seal'      => array('type' => 'varchar(64)', 'is_nullable' => true),
		'fol_anchor_counter'   => array('type' => 'int8', 'is_nullable' => false, 'default' => 0),
	);

	// Sibling-name uniqueness among live rows. NULL parents must collide, so
	// coalesce to 0. A plain UNIQUE cannot scope to non-deleted rows, so this is
	// a partial unique expression index.
	public static $index_specifications = array(
		array(
			'columns' => array('fol_usr_user_id', 'COALESCE(fol_parent_folder_id, 0)', 'fol_name'),
			'unique'  => true,
			'where'   => 'fol_delete_time IS NULL',
		),
	);

	/** True when this folder belongs to $user_id. */
	public function is_owned_by($user_id) {
		return (int)$this->get('fol_usr_user_id') === (int)$user_id;
	}

	/** This folder's protection level, normalized (see ProtectionLevel). */
	public function protection_level() {
		require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
		// The row must be what the server sealed (log-only until FortressAnchor::ENFORCE).
		FortressAnchorRows::verifyModel('folder', $this);
		return ProtectionLevel::normalize($this->get('fol_protection_level'));
	}

	/**
	 * A folder moved under another parent takes that parent's grants, so every
	 * Fortress folder below it is checked before the move and re-sealed after
	 * (its own row is re-sealed as the fact it is).
	 */
	protected function anchor_fed_rows(?array $stored, array $current): array {
		if ($stored === null || (int)($stored['fol_parent_folder_id'] ?? 0) === (int)($current['fol_parent_folder_id'] ?? 0)) {
			return array();
		}
		return self::fortress_rows_below((int)$this->key, false);
	}

	/**
	 * The sealed rows whose readers a folder's grants reach: the Fortress
	 * folders in its subtree (it too when $self), then the Fortress files in
	 * the subtree that sit in a folder below Fortress (their own list is what
	 * such a grant decides; reviewer2 R7). Folders first, so a file's base is
	 * re-listed before the file.
	 *
	 * @return array<int, array{0:string, 1:int}>
	 */
	public static function fortress_rows_below(int $folder_id, bool $self): array {
		$out = self::fortress_folders_below($folder_id, $self);
		$below = DriveHelper::descendant_folder_ids($folder_id);
		$below[] = $folder_id;
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT f.fil_file_id FROM fil_files f
			JOIN fol_folders d ON d.fol_folder_id = f.fil_fol_folder_id
			WHERE f.fil_protection_level = 'fortress' AND d.fol_protection_level <> 'fortress'
			  AND f.fil_fol_folder_id IN (" . DriveHelper::int_in_list($below) . ') ORDER BY 1');
		$q->execute();
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $fid) {
			$out[] = array('file', (int)$fid);
		}
		return $out;
	}

	/**
	 * The Fortress folders in a folder's subtree, as [fact, id] for the anchor;
	 * the folder itself too when $self.
	 *
	 * @return array<int, array{0:string, 1:int}>
	 */
	public static function fortress_folders_below(int $folder_id, bool $self): array {
		$ids = DriveHelper::descendant_folder_ids($folder_id);
		if ($self) {
			$ids[] = $folder_id;
		}
		if (!$ids) {
			return array();
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT fol_folder_id FROM fol_folders
			WHERE fol_protection_level = 'fortress' AND fol_folder_id IN (" . DriveHelper::int_in_list($ids) . ') ORDER BY 1');
		$q->execute();
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$out[] = array('folder', (int)$id);
		}
		return $out;
	}
}

class MultiFolder extends SystemMultiBase {
	protected static $model_class = 'Folder';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['user_id'])) {
			$filters['fol_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
		}

		// parent_id: an explicit NULL / 0 means "drive root" (IS NULL); a positive
		// id means that folder's direct children.
		if (array_key_exists('parent_id', $this->options)) {
			$pid = $this->options['parent_id'];
			if ($pid === null || $pid === '' || (int)$pid === 0) {
				$filters['fol_parent_folder_id'] = 'IS NULL';
			} else {
				$filters['fol_parent_folder_id'] = array((int)$pid, PDO::PARAM_INT);
			}
		}

		if (isset($this->options['name'])) {
			$filters['fol_name'] = array($this->options['name'], PDO::PARAM_STR);
		}


		return $this->_get_resultsv2('fol_folders', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
