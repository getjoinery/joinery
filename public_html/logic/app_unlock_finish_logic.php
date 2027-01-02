<?php
/**
 * app_unlock_finish: the app brings the code the page returned; the phone can
 * open Private content from here on, and its first window opens (AppUnlock).
 *
 * @version 1.0
 */

function app_unlock_finish_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		$app = AppUnlock::callingApp();
		$user = new User((int)$app->get('apk_usr_user_id'), TRUE);
		return AppUnlock::finish($user, $app, (string)($input['request'] ?? ''), (string)($input['code'] ?? ''), (string)($input['holder'] ?? ''));
	});
}

function app_unlock_finish_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_person_credential' => true),
		'mutates'          => true,
		'description'      => 'Finish setting the phone up, with the code its browser sheet returned, and open its first window. Only for the sign-in that started it',
		'input'            => array(
			'request' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The set-up request'),
			'code'    => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The one-time code from the return link'),
			'holder'  => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'SHA-256 (hex) of the window secret the app sends as X-Joinery-Unlock'),
		),
	);
}
?>
