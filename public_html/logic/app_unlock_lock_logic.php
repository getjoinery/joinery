<?php
/**
 * app_unlock_lock: lock this phone's own window, and nothing else (AppUnlock).
 *
 * @version 1.0
 */

function app_unlock_lock_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		$app = AppUnlock::callingApp();
		$user = new User((int)$app->get('apk_usr_user_id'), TRUE);
		AppUnlock::lock($user, $app);
		return array('locked' => true);
	});
}

function app_unlock_lock_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_person_credential' => true),
		'mutates'          => true,
		'description'      => 'Lock Private content on this phone. Other phones, browsers and mail programs are not touched',
		'input'            => array(),
	);
}
?>
