<?php
/**
 * Admin Signatures status page logic: one request, where it stands, and its
 * log.
 *
 * A draft has no status page; its address goes to the editor. A request in
 * the trash can still be looked at.
 *
 * @version 1.0.1 - no Sign it myself for an administrator in the account through Log in as user
 * @version 1.0.0
 */

function admin_sign_view_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$id = is_numeric($input['id'] ?? null) ? (int)$input['id'] : 0;
	if ($id <= 0 || !SignRequest::check_if_exists($id)) {
		return LogicResult::redirect('/plugins/sign/admin/admin_sign');
	}
	$request = new SignRequest($id, true);
	if ($request->status() === SignRequest::DRAFT && !$request->get('snr_delete_time')) {
		return LogicResult::redirect('/plugins/sign/admin/admin_sign_edit?id=' . $id);
	}

	$people = SignTurns::signers($id, true);
	$names = array();
	foreach ($people as $person) $names[(int)$person->key] = (string)$person->get('sns_name');
	$due = array();
	if ($request->status() === SignRequest::SENT) {
		foreach (SignTurns::current($request) as $person) $due[(int)$person->key] = true;
	}

	$events = array();
	foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $id), array('sne_sign_event_id' => 'ASC')) as $event) {
		$events[] = $event;
	}

	$files = array();
	foreach (array('source' => 'snr_fil_file_id_source', 'final' => 'snr_fil_file_id_final') as $which => $column) {
		$file_id = (int)$request->get($column);
		if ($file_id && File::check_if_exists($file_id)) {
			$file = new File($file_id, true);
			if (!$file->get('fil_delete_time')) $files[$which] = (string)$file->get_url();
		}
	}

	$my_signer = null;
	$my_email = strtolower(trim((string)(new User((int)$session->get_user_id(), true))->get('usr_email')));
	// Signing is the person's own: not offered to an administrator in their account.
	if (Sign::visitorRefusal((int)$session->get_user_id()) !== null) $my_email = '';
	foreach ($people as $person) {
		if ($person->isSigner() && isset($due[(int)$person->key]) && $my_email !== '' && strtolower((string)$person->get('sns_email')) === $my_email) {
			$my_signer = $person;
		}
	}

	return LogicResult::render(array(
		'session'   => $session,
		'request'   => $request,
		'people'    => $people,
		'names'     => $names,
		'due'       => $due,
		'events'    => $events,
		'files'     => $files,
		'sender'    => SignPeople::name((int)$request->get('snr_usr_user_id')),
		'my_signer' => $my_signer,
		'can_purge' => Access::permits(9, $session),
	));
}
