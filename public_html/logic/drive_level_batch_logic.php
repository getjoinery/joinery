<?php

/**
 * drive_level_batch — convert one bounded batch of a folder tree's files to the
 * level that folder now promises.
 *
 * Called repeatedly by the receipt card until `remaining` reaches zero. Batches
 * are byte-budgeted rather than row-counted, because a Drive file has no size
 * cap worth trusting: 200 mail messages is at most 5 GB, 200 Drive files is
 * whatever the member put there.
 *
 * Raising needs only the owner's public key, so it runs from any of the owner's
 * sessions, locked or not. Lowering decrypts and therefore needs the window.
 *
 * @version 1.2 - for the website alone: an app that reads lowers nothing
 * @version 1.1 - runs without the request's time limit: a file is converted with every old version it keeps (B671)
 */

function drive_level_batch_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	$settings = Globalvars::get_instance();
	$session  = SessionControl::get_instance();
	$user_id  = (int)$session->get_user_id();

	if (!$settings->get_setting('drive_active')) {
		return LogicResult::error('Drive is not enabled.');
	}
	if (!$user_id) {
		return LogicResult::error('You must be signed in to use Drive.');
	}

	$folder_id = (int)($input['folder_id'] ?? 0);
	$folder = DriveHelper::load_folder($folder_id);
	if (!$folder) {
		return LogicResult::error('Folder not found.');
	}
	if (!$folder->is_owned_by($user_id)) {
		return LogicResult::error('Only the owner can convert this folder\'s files.');
	}

	// One file is converted with every old version it keeps, in one piece, which
	// can take longer than a request is allowed. Stopped part-way it would leave
	// what it had stored behind, held by nothing, and start over next time.
	@set_time_limit(0);
	@ignore_user_abort(true);

	// The target is the folder's CURRENT level, never a parameter: the promise was
	// already made by drive_level_change, and this action only catches the files
	// up to it. A caller cannot use this to convert a tree somewhere else.
	$scope = new DriveFolderLevel($folder, $user_id);
	$result = ProtectionLevelChange::convergeBatch($scope);
	if ($result['locked']) {
		return LogicResult::error('Unlock your vault to keep converting these files.');
	}

	return LogicResult::render(array(
		'ok'               => true,
		'protection_level' => $scope->currentLevel(),
		'converted'        => $result['converted'],
		'failed'           => $result['failed'],
		'bytes'            => $result['bytes'],
		'remaining'        => $result['remaining'],
	));
}

function drive_level_batch_logic_descriptor(): array {
	return array(
		// A level is changed on the site's own pages: an app that reads Private
		// content never leaves it readable for good.
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description'      => 'Convert one bounded batch of a Drive folder tree\'s files to the folder\'s current protection level (owner only). Call repeatedly until `remaining` is 0. A pass that converts nothing while files remain means those files cannot be converted — stop and report rather than looping.',
		'requires_session' => true,
		'requires_setting' => 'drive_active',
		'mutates'          => true,
		'input'            => array(
			'folder_id' => array('type' => 'int', 'required' => true, 'label' => 'Folder id'),
		),
	);
}
?>
