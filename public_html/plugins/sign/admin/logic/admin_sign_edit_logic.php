<?php
/**
 * Admin Signatures editor logic: one draft, ready for the editor script.
 *
 * A request that has been sent has no editor; its address goes to the status
 * page instead.
 *
 * @version 1.2.0 - whether they have a passkey
 * @version 1.1.0 - who the signed-in admin is, for "I am the only signer"
 */

function admin_sign_edit_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	try {
		$request = Sign::request($input['id'] ?? 0);
	} catch (SignRefusal $e) {
		return LogicResult::redirect('/plugins/sign/admin/admin_sign');
	}
	if ($request->status() !== SignRequest::DRAFT) {
		return LogicResult::redirect('/plugins/sign/admin/admin_sign_view?id=' . (int)$request->key);
	}
	$source = new File((int)$request->get('snr_fil_file_id_source'), true);

	return LogicResult::render(array(
		'session' => $session,
		'request' => $request,
		'boot'    => array(
			'state'    => SignRequests::state($request),
			'file_url' => (string)$source->get_url(),
			'list_url' => '/plugins/sign/admin/admin_sign',
			'limits'   => array(
				'people'      => Sign::MAX_PEOPLE,
				'boxes'       => Sign::MAX_BOXES,
				'expire_days' => Sign::MAX_EXPIRE_DAYS,
				'size_min'    => SignField::SIZE_MIN,
				'size_max'    => SignField::SIZE_MAX,
			),
			'not_for'  => Sign::NOT_FOR,
			// Who signs when "I am the only signer" is ticked, and whether they have a passkey to confirm with.
			'me'       => SignAlone::identity((int)$session->get_user_id())
				+ array('passkey' => SignPasskey::usable((int)$session->get_user_id())),
		),
	));
}
