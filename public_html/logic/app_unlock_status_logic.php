<?php
/**
 * app_unlock_status: whether this phone opens Private content, what it needs to
 * answer next, and whether its window is open (AppUnlock). Extends nothing.
 *
 * @version 1.0
 */

function app_unlock_status_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		$app = AppUnlock::callingApp();
		$user = new User((int)$app->get('apk_usr_user_id'), TRUE);
		return AppUnlock::status($user, $app, (string)($_SERVER['HTTP_X_JOINERY_UNLOCK'] ?? ''));
	});
}

function app_unlock_status_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_person_credential' => true),
		'mutates'          => false,
		'description'      => 'Whether this phone is set up to open Private content, the sealed bytes its next answer comes from, and whether the window of the X-Joinery-Unlock secret sent with this request is open. Extends nothing',
		'input'            => array(),
	);
}
?>
