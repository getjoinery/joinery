<?php
/**
 * API action: sign/request_save - save the editor's layout onto a draft.
 *
 * The body carries everything the editor shows: the options, `signers` (each
 * key, role, name, email, order) and `fields` (each key, signer, kind, page,
 * x, y, w, h, required, label, size; positions in points from the page's
 * top-left corner). Anything left out of the two lists comes off the draft.
 * Returns the saved state, with `keys` and `field_keys`: the row id each of
 * the browser's own signer and box keys became.
 *
 * With `only_signer` on, the one signer is the admin saving it, by their
 * account, and every box is theirs; `signers` is not read.
 *
 * Draft only. Needs an admin (level 8).
 *
 * @version 1.2.0 - only_signer
 */

function request_save_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$request = Sign::request($input['request_id'] ?? 0);
		return SignRequests::save($request, $input, $user_id);
	});
}

function request_save_logic_descriptor(): array {
	return array(
		'description'      => 'Save a draft signing request: its options, its signers and its boxes.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id'  => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'title'       => array('type' => 'string', 'required' => false, 'label' => 'Title'),
			'message'     => array('type' => 'text', 'required' => false, 'label' => 'Note to signers'),
			'in_order'    => array('type' => 'bool', 'required' => false, 'label' => 'Sign in order'),
			'only_signer' => array('type' => 'bool', 'required' => false, 'label' => 'I am the only signer'),
			'expire_days' => array('type' => 'int', 'required' => false, 'label' => 'Days until it expires'),
			'remind_days' => array('type' => 'int', 'required' => false, 'label' => 'Remind every (days)'),
			// Each item's shape is declared: an item's undeclared keys do not
			// reach the logic.
			'signers'     => array('type' => 'array', 'required' => false, 'label' => 'Signers and copy recipients', 'max_items' => Sign::MAX_PEOPLE + 1,
				'items' => array(
					'key'   => array('type' => 'string', 'required' => false, 'label' => 'Key'),
					'role'  => array('type' => 'string', 'required' => false, 'label' => 'Role'),
					'name'  => array('type' => 'string', 'required' => false, 'label' => 'Name'),
					'email' => array('type' => 'string', 'required' => false, 'label' => 'Email'),
					'order' => array('type' => 'int', 'required' => false, 'label' => 'Order'),
					'passkey' => array('type' => 'bool', 'required' => false, 'label' => 'Confirm with my passkey: only for an only signer, whose own passkey signs what they sign'),
				)),
			'fields'      => array('type' => 'array', 'required' => false, 'label' => 'Boxes', 'max_items' => Sign::MAX_BOXES + 1,
				'items' => array(
					'key'      => array('type' => 'string', 'required' => false, 'label' => 'Key'),
					'signer'   => array('type' => 'string', 'required' => false, 'label' => 'Signer'),
					'kind'     => array('type' => 'string', 'required' => false, 'label' => 'Kind'),
					'page'     => array('type' => 'int', 'required' => false, 'label' => 'Page'),
					'x'        => array('type' => 'float', 'required' => false, 'label' => 'Left'),
					'y'        => array('type' => 'float', 'required' => false, 'label' => 'Top'),
					'w'        => array('type' => 'float', 'required' => false, 'label' => 'Width'),
					'h'        => array('type' => 'float', 'required' => false, 'label' => 'Height'),
					'required' => array('type' => 'bool', 'required' => false, 'label' => 'Required'),
					'label'    => array('type' => 'string', 'required' => false, 'label' => 'Hint'),
					'size'     => array('type' => 'int', 'required' => false, 'label' => 'Text size'),
				)),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
