<?php
/**
 * app_unlock_start: an app on a phone begins setting that phone up to open its
 * person's Private content (AppUnlock).
 *
 * @version 1.0
 */

function app_unlock_start_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		$app = AppUnlock::callingApp();
		$user = new User((int)$app->get('apk_usr_user_id'), TRUE);
		return AppUnlock::start($user, $app, $input);
	});
}

function app_unlock_start_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_person_credential' => true),
		'mutates'          => true,
		'description'      => 'Begin setting up the phone this app runs on to open its person\'s Private content with a key of its own. Only for the app\'s own sign-in. Answers the page to open in the phone\'s browser sheet, where a passkey confirms it, and how long it stands',
		'input'            => array(
			'platform'      => array('type' => 'string', 'required' => true, 'enum' => array('ios', 'android'), 'label' => 'Kind of phone'),
			'return_scheme' => array('type' => 'string', 'required' => true, 'max_length' => 200, 'label' => 'The app\'s own address scheme, which the page returns to (setting app_return_schemes)'),
			'host'          => array('type' => 'string', 'required' => true, 'max_length' => 255, 'label' => 'The address this app is signed in to'),
			'x_public'      => array('type' => 'string', 'required' => true, 'label' => 'The phone\'s X-Wing public key (base64url, 1216 bytes)'),
			'chip_public'   => array('type' => 'string', 'required' => false, 'label' => 'The public half of the key in the phone\'s security chip (base64url, a 65-byte P-256 point); left out by a phone without one'),
		),
	);
}
?>
