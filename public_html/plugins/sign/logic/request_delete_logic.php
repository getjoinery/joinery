<?php
/**
 * API action: sign/request_delete - move a request to the trash, bring it
 * back, or remove it for good.
 *
 * Plain: to the trash (level 8); signers' links stop working while it is
 * there. `undo`: out of the trash. `purge`: the request, its log and its two
 * documents removed for good, which needs level 9 and a request already in
 * the trash.
 *
 * @version 1.0.0
 */

function request_delete_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$id = is_numeric($input['request_id'] ?? null) ? (int)$input['request_id'] : 0;
		if ($id <= 0 || !SignRequest::check_if_exists($id)) throw new SignRefusal('That request does not exist.');
		$request = new SignRequest($id, true);
		$list = '/plugins/sign/admin/admin_sign';
		if (!empty($input['purge'])) {
			if (!$request->get('snr_delete_time')) throw new SignRefusal('Only a request in the trash can be removed for good.');
			if (!Access::permits(9, SessionControl::get_instance())) throw new SignRefusal('Removing a request for good needs level 9.');
			$request->permanent_delete();
			return array('go_url' => $list . '?show=deleted');
		}
		if (!empty($input['undo'])) {
			$request->undelete();
			return array();
		}
		$request->soft_delete();
		return array('go_url' => $list);
	});
}

function request_delete_logic_descriptor(): array {
	return array(
		'description'      => 'Move a signing request to the trash, bring it back (undo), or remove it and its documents for good (purge, level 9).',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'undo'       => array('type' => 'bool', 'required' => false, 'label' => 'Bring it back from the trash'),
			'purge'      => array('type' => 'bool', 'required' => false, 'label' => 'Remove it for good'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
