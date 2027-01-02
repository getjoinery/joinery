<?php
/**
 * app_unlock_open: a phone that was set up opens its window with the answer it
 * worked out behind Face ID or a fingerprint (AppUnlock).
 *
 * @version 1.0
 */

function app_unlock_open_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		$app = AppUnlock::callingApp();
		$user = new User((int)$app->get('apk_usr_user_id'), TRUE);
		return AppUnlock::open($user, $app, (string)($input['answer'] ?? ''), (string)($input['sealed_hash'] ?? ''), (string)($input['holder'] ?? ''));
	});
}

function app_unlock_open_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_person_credential' => true),
		'mutates'          => true,
		'description'      => 'Open this phone\'s window on its person\'s Private content. A refusal names its reason: ask_again (read app_unlock_status and answer once more), set_up_again, try_again, wait',
		'input'            => array(
			'answer'      => array('type' => 'password', 'required' => true, 'label' => 'The key the phone worked out (base64url, 32 bytes)'),
			'sealed_hash' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'SHA-256 (hex) of the sealed bytes the phone answered'),
			'holder'      => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'SHA-256 (hex) of the window secret the app sends as X-Joinery-Unlock'),
		),
	);
}
?>
