<?php
/**
 * API action: support_close — the question is done. The thread closes at the
 * desk; a follow-up in it opens it again.
 *
 * @version 1.0.0
 */
function support_close_logic(array $input): LogicResult {
	if ($refused = SupportPanel::guard()) {
		return $refused;
	}
	try {
		return LogicResult::render(SupportChatClient::about('desk_close', (int)($input['thread_id'] ?? 0), array()));
	} catch (SupportChatException $e) {
		return SupportPanel::fail($e);
	}
}

function support_close_logic_descriptor(): array {
	return array(
		'description' => 'Close a support thread at the support desk.',
		'mutates'     => true,
		'input'       => array(
			'thread_id' => array('type' => 'int', 'required' => true, 'label' => 'Thread'),
		),
		'auth'        => array('requires_browser_session' => true, 'min_user_permission' => 5),
	);
}
