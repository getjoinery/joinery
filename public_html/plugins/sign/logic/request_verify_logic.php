<?php
/**
 * API action: sign/request_verify - check a request's log.
 *
 * Recomputes the hash chain and compares the hash kept when everyone had
 * signed with the chain. Answers `ok` and a `message` in plain words:
 * "intact", or which entry does not fit. Changes nothing.
 *
 * Needs an admin (level 8).
 *
 * @version 1.0.0
 */

function request_verify_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$id = is_numeric($input['request_id'] ?? null) ? (int)$input['request_id'] : 0;
		if ($id <= 0 || !SignRequest::check_if_exists($id)) throw new SignRefusal('That request does not exist.');
		$result = SignLog::verify(new SignRequest($id, true));
		return array(
			'ok'      => $result['ok'],
			'entries' => $result['entries'],
			'message' => $result['ok']
				? 'The log is intact: ' . $result['entries'] . ($result['entries'] === 1 ? ' entry' : ' entries') . ', each following the one before.'
				: 'The log has been changed. ' . $result['problem'],
		);
	});
}

function request_verify_logic_descriptor(): array {
	return array(
		'description'      => 'Check a signing request\'s log: recompute its hash chain and say whether it is intact.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => false,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'read', 'requires_browser_session' => true),
	);
}
