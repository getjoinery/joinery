<?php
/**
 * Admin Signatures signing page logic: a draft whose only signer is the
 * signed-in admin, ready to be signed.
 *
 * A draft that is not ready goes to the editor, which says what is missing; a
 * request that is no longer a draft goes to its status page (the editor's
 * address sends it on).
 *
 * @version 1.0.0
 */

function admin_sign_alone_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	try {
		$user_id = Sign::requireSender();
		$request = Sign::request($input['id'] ?? 0);
	} catch (SignRefusal $e) {
		return LogicResult::redirect('/plugins/sign/admin/admin_sign');
	}
	$id = (int)$request->key;
	$edit_url = '/plugins/sign/admin/admin_sign_edit?id=' . $id;
	if ($request->status() !== SignRequest::DRAFT || !$request->onlySigner() || SignAlone::problems($request)) {
		return LogicResult::redirect($edit_url);
	}
	try {
		$shown = SignAlone::page($request, $user_id);
	} catch (SignRefusal $e) {
		return LogicResult::redirect($edit_url);
	}

	return LogicResult::render(array(
		'session' => $session,
		'request' => $request,
		'boot'    => array(
			'state' => $shown['state'],
			'alone' => array(
				'request_id' => $id,
				'layout'     => $shown['layout'],
				'agreement'  => SignAlone::AGREEMENT,
				'not_for'    => Sign::NOT_FOR,
				'edit_url'   => $edit_url,
				'list_url'   => '/plugins/sign/admin/admin_sign',
			),
		),
	));
}
