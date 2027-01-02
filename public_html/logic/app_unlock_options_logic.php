<?php
/**
 * app_unlock_options: what /unlock_app shows and asks for. Nobody is signed in
 * there; the request the app made names the person (AppUnlock).
 *
 * @version 1.0
 */

function app_unlock_options_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		return AppUnlock::options((string)($input['request'] ?? ''));
	});
}

function app_unlock_options_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true, 'allow_guest' => true),
		'mutates'          => true,
		'description'      => 'What the page that sets a phone up shows, and what opens this person\'s Private content there: a passkey (WebAuthn options) or the passphrase',
		'input'            => array(
			'request' => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The set-up request, from the page\'s address'),
		),
	);
}
?>
