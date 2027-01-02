<?php
/**
 * app_unlock_confirm: the passkey's answer, or the passphrase and the code, that
 * lets a phone be set up (AppUnlock). Nobody is signed in on that page.
 *
 * @version 1.0
 */

function app_unlock_confirm_logic(array $input): LogicResult {
	return AppUnlock::answer(function () use ($input) {
		return AppUnlock::confirm((string)($input['request'] ?? ''), $input);
	});
}

function app_unlock_confirm_logic_descriptor(): array {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true, 'allow_guest' => true),
		'mutates'          => true,
		'description'      => 'Confirm setting a phone up, with a passkey or with the passphrase and an authenticator code. Answers the link that returns to the app, which finishes it',
		'input'            => array(
			'request'        => array('type' => 'string', 'required' => true, 'max_length' => 64, 'label' => 'The set-up request'),
			'credential'     => array('type' => 'object', 'required' => false, 'label' => 'WebAuthn credential response'),
			'passphrase_kek' => array('type' => 'array', 'required' => false, 'label' => 'Account half of the passphrase KEK (base64url, 32 bytes), one for each way the phrase may be written, three at most'),
			'totp_code'      => array('type' => 'string', 'required' => false, 'max_length' => 20, 'label' => 'Authenticator or backup code, with the passphrase, where the account has one'),
		),
	);
}
?>
