<?php
/**
 * API action: messenger/messenger_discard_upload — the member took a photo or
 * file back out of the composer before sending it, so its bytes go.
 *
 * @version 1.0.0
 */
function messenger_discard_upload_logic(array $input): LogicResult {
	try {
		$user_id = Messenger::requireMember();
		MessengerUploads::discard((int)($input['attachment_id'] ?? 0), $user_id);
	} catch (MessengerRefusal $e) {
		return LogicResult::error($e->getMessage());
	}
	return LogicResult::render(array('discarded' => true));
}

function messenger_discard_upload_logic_descriptor(): array {
	return array(
		'auth' => array('min_user_permission' => 0),
		'requires_session' => true,
		'requires_setting' => 'messenger_active',
		'description' => 'Delete one of your own uploads that no message carries yet.',
		'input' => array(
			'attachment_id' => array('type' => 'int', 'required' => true, 'label' => 'Uploaded attachment id'),
		),
	);
}
