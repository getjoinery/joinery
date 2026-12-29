<?php
/**
 * API action: sign/request_send - send a draft out to be signed.
 *
 * Without `confirm` nothing is sent: the answer is what would stop it
 * (`problems`) and what the sender should know first (`notes`), which is how
 * the editor fills its send step. With `confirm` the request is frozen and
 * the first signers are invited.
 *
 * For a draft whose only signer is the admin, the check also answers
 * `sign_url`, where they sign it, and `confirm` is refused: nothing is sent.
 *
 * Needs an admin (level 8).
 *
 * @version 1.1.0 - sign_url for an only signer
 */

function request_send_logic(array $input): LogicResult {
	return SignAction::sender(function (int $user_id) use ($input) {
		$request = Sign::request($input['request_id'] ?? 0);
		if ($request->status() !== SignRequest::DRAFT) {
			throw new SignRefusal('This request has already been sent.');
		}
		if (empty($input['confirm'])) {
			if ($request->onlySigner()) {
				return array('problems' => SignAlone::problems($request), 'notes' => array(), 'sent' => false,
					'sign_url' => '/plugins/sign/admin/admin_sign_alone?id=' . (int)$request->key);
			}
			return SignRequests::sendCheck($request) + array('sent' => false);
		}
		$request = SignRequests::send($request, $user_id);
		return array(
			'sent'     => true,
			'view_url' => '/plugins/sign/admin/admin_sign_view?id=' . (int)$request->key,
		);
	});
}

function request_send_logic_descriptor(): array {
	return array(
		'description'      => 'Check a draft signing request, or with confirm send it: freeze it and invite the first signers.',
		'requires_session' => true,
		'requires_setting' => 'sign_active',
		'mutates'          => true,
		'input'            => array(
			'request_id' => array('type' => 'int', 'required' => true, 'label' => 'Request'),
			'confirm'    => array('type' => 'bool', 'required' => false, 'label' => 'Send it'),
		),
		'auth'             => array('min_user_permission' => 8, 'capability' => 'write', 'requires_browser_session' => true),
	);
}
