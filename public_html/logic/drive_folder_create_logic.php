<?php

function drive_folder_create_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
	require_once(PathHelper::getIncludePath('includes/ProtectionLevel.php'));
	require_once(PathHelper::getIncludePath('data/folders_class.php'));
	require_once(PathHelper::getIncludePath('data/file_changes_class.php'));

	$settings = Globalvars::get_instance();
	$session  = SessionControl::get_instance();
	$user_id  = (int)$session->get_user_id();

	if (!$settings->get_setting('drive_active')) {
		return LogicResult::error('Drive is not enabled.', array('reason' => 'drive_disabled'));
	}
	if (!$user_id) {
		return LogicResult::error('You must be signed in to use Drive.', array('reason' => 'signed_out'));
	}

	$name = trim((string)($input['name'] ?? ''));
	if ($name === '') {
		return LogicResult::error('Folder name is required.', array('reason' => 'invalid_request', 'standing' => true));
	}
	if (mb_strlen($name) > 255) {
		return LogicResult::error('Folder name is too long.', array('reason' => 'name_too_long', 'standing' => true));
	}
	$refusal = DriveHelper::name_refusal($name);
	if ($refusal !== '') {
		return LogicResult::error($refusal, array('reason' => 'invalid_request', 'standing' => true));
	}

	$parent_id = (isset($input['parent_id']) && (int)$input['parent_id'] > 0) ? (int)$input['parent_id'] : 0;

	// Protection is a property of the subtree, and a protected tree is a
	// top-level tree: under a protected parent the level is always inherited; at
	// the root the caller chooses it. Raising the level part-way down a tree is
	// refused, which is what lets a public link on a Standard folder trust its
	// whole subtree, and matches the move-boundary rule in drive_move.
	//
	// `encrypted` is the Fortress spelling the browser client uses.
	$level = ProtectionLevel::fromInput($input['protection_level'] ?? null);
	if (!empty($input['encrypted'])) {
		$level = ProtectionLevel::FORTRESS;
	}
	if ($level === null || !in_array($level, ProtectionLevel::DRIVE_LEVELS, true)) {
		return LogicResult::error('That is not a protection level Drive offers.', array('reason' => 'invalid_request', 'standing' => true));
	}

	// The OWNER of the new folder is the parent folder's owner, else the actor
	// (single-owner-tree rule, as drive_upload_init applies it to files):
	// everything under a folder belongs to the folder's owner, whoever creates
	// it. Owned by an editor instead, the folder was missing from the owner's
	// own Drive walk, and it and everything uploaded into it belonged to the
	// editor beneath the owner's folder.
	$owner_id = $user_id;
	if ($parent_id > 0) {
		$parent = DriveHelper::load_folder($parent_id);
		if (!$parent) {
			return LogicResult::error('Parent folder not found.', array('reason' => 'parent_not_found'));
		}
		$owner_id = (int)$parent->get('fol_usr_user_id');
		if (!DriveHelper::can_write(DriveHelper::ENTITY_FOLDER, $parent, $user_id, $session->get_permission())) {
			return LogicResult::error('You do not have access to that folder.', array('reason' => 'forbidden', 'standing' => true));
		}
		if (DriveHelper::folder_is_trashed($parent)) {
			return LogicResult::error('That folder is in the trash.', array('reason' => 'parent_trashed', 'folder_id' => (int)$parent_id));
		}
		if (DriveHelper::depth($parent_id) + 1 > DriveHelper::max_depth()) {
			return LogicResult::error('Maximum folder depth reached.', array('reason' => 'too_deep', 'standing' => true));
		}
		$parent_level = DriveHelper::folder_level($parent);
		if ($parent_level !== ProtectionLevel::STANDARD) {
			$level = $parent_level; // inherited — a protected subtree stays uniform
		} elseif ($level !== ProtectionLevel::STANDARD) {
			return LogicResult::error(ProtectionLevel::label($level)
				. ' folders can only be created at the Drive root, or inside another '
				. ProtectionLevel::label($level) . ' folder.', array('reason' => 'protection_boundary', 'standing' => true));
		}
	}

	// A Private folder seals to its owner's server-custody vault (scope 'user' —
	// the same one mail and chat seal to), so the owner must have one. Refuse at
	// creation rather than letting the first upload fail with a file in flight.
	if ($level === ProtectionLevel::PRIVATE_) {
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		if (UserEncryptionVault::loadForUser($owner_id, UserEncryptionVault::SCOPE_USER) === null) {
			return LogicResult::error('Set up your vault before creating a Private folder.', array('reason' => 'vault_needed'));
		}
	}

	$holder = DriveHelper::folder_name_holder($owner_id, $parent_id, $name);
	if ($holder !== null) {
		return LogicResult::error('A folder with that name already exists here.', DriveHelper::name_taken_data($holder, $user_id));
	}

	// The parent-trashed check above is a fast fail; the vault lookup and name
	// search run after it. place_into re-asks with the parent held, so this
	// folder cannot land under a parent that went to the trash meanwhile — which
	// would hide it from every listing with nothing to bring it back.
	try {
		$folder = DriveHelper::place_into($parent_id, function () use ($owner_id, $parent_id, $name, $level) {
			$folder = new Folder(NULL);
			$folder->set('fol_usr_user_id', $owner_id);
			if ($parent_id > 0) {
				$folder->set('fol_parent_folder_id', $parent_id);
			}
			$folder->set('fol_name', $name);
			$folder->set('fol_protection_level', $level);
			// can_write() on the parent admitted the actor; the new folder is
			// the parent's owner's (single-owner tree).
			if (!SystemBase::rule_checked_write(function () use ($folder) { return DriveHelper::save_folder_unless_name_taken($folder); })) {
				return null;
			}
			$folder->load(); // repopulate serial pkey + default columns for the export
			return $folder;
		});
	} catch (DriveDestinationTrashedException $e) {
		return LogicResult::error('That folder is in the trash.', array('reason' => 'parent_trashed', 'folder_id' => (int)$parent_id));
	}
	if ($folder === null) {
		$holder = DriveHelper::folder_name_holder($owner_id, $parent_id, $name);
		return LogicResult::error('A folder with that name already exists here.', DriveHelper::name_taken_data($holder, $user_id));
	}

	FileChange::record(FileChange::KIND_CREATED, DriveHelper::ENTITY_FOLDER, $folder->key, $owner_id, $user_id);

	return LogicResult::render(array(
		'ok'     => true,
		'folder' => DriveHelper::folder_export($folder),
	));
}

function drive_folder_create_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Create a folder in the parent folder\'s owner\'s Drive (the caller\'s, at the top level). `protection_level` is one of standard / private / fortress and is accepted only at the root: a folder under a protected parent inherits that parent\'s level, and raising the level part-way down a tree is refused (a protected tree is a top-level tree). `encrypted` is the older spelling for fortress and still works. A private folder requires the owner to have a vault.',
		'requires_session' => true,
		'requires_setting' => 'drive_active',
		'mutates'          => true,
		'input'            => array(
			'name'             => array('type' => 'string', 'required' => true, 'max_length' => 255, 'label' => 'Folder name'),
			'parent_id'        => array('type' => 'int', 'required' => false, 'label' => 'Parent folder id (omit for root)'),
			'protection_level' => array('type' => 'string', 'required' => false, 'max_length' => 16, 'label' => 'Protection level (standard, private, fortress)'),
			'encrypted'        => array('type' => 'bool', 'required' => false, 'label' => 'Create as a Fortress (end-to-end encrypted) folder'),
		),
	);
}
?>
