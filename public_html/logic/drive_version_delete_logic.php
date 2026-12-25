<?php

/**
 * drive_version_delete — the file's owner deletes old versions for good: the one
 * named, or every one. No trash; the current content is not touched. Those the
 * file is shared with still see and restore what is left.
 */

function drive_version_delete_logic(array $input): LogicResult {
	$settings = Globalvars::get_instance();
	$session  = SessionControl::get_instance();
	$user_id  = (int)$session->get_user_id();

	if (!$settings->get_setting('drive_active')) {
		return LogicResult::error('Drive is not enabled.');
	}
	if (!$user_id) {
		return LogicResult::error('You must be signed in to use Drive.');
	}

	$file_id    = (int)($input['file_id'] ?? 0);
	$version_id = (int)($input['version_id'] ?? 0);
	$all        = !empty($input['all']);
	if (($version_id > 0) === $all) {
		return LogicResult::error('Name one version, or ask for all of them.');
	}

	$file = DriveHelper::load_file($file_id);
	if (!$file) {
		return LogicResult::error('File not found.');
	}
	if (!DriveHelper::owns(DriveHelper::ENTITY_FILE, $file, $user_id)) {
		return LogicResult::error('Only the file\'s owner can delete its versions.');
	}

	// The owner's own purge (owns() above): destroying rows is past an owner's
	// level, so the right checked here is what admits it.
	$deleted = SystemBase::rule_checked_write(function () use ($file, $all, $version_id) {
		return FileVersion::delete_versions($file, $all ? null : $version_id);
	});
	if (!$all && $deleted === 0) {
		return LogicResult::error('Version not found for this file.');
	}
	DriveUsage::recompute($user_id);

	return LogicResult::render(array('ok' => true, 'file_id' => (int)$file->key, 'deleted' => $deleted));
}

function drive_version_delete_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'description'      => 'Delete a Drive file\'s old versions for good: one (version_id) or all (all=true). Owner only; the current content stays.',
		'requires_session' => true,
		'requires_setting' => 'drive_active',
		'mutates'          => true,
		'input'            => array(
			'file_id'    => array('type' => 'int', 'required' => true, 'label' => 'File id'),
			'version_id' => array('type' => 'int', 'required' => false, 'label' => 'Version id to delete'),
			'all'        => array('type' => 'bool', 'required' => false, 'label' => 'Delete every old version'),
		),
	);
}
?>
