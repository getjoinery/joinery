<?php
/**
 * Logic for a mailbox download (/profile/mailbox/export_download?run_id=N): the
 * zip of a ready export, put together as it streams (MailExport::streamZip).
 *
 * Only the person who asked for the export may take it. A Private export's
 * pieces are sealed to their vault, so it downloads only while their window
 * is open; the key is opened here, before the session is let go. On success
 * MailExport::send() streams the zip and exit()s, so anything that returns
 * from here is a refusal the view shows.
 *
 * Taking it needs the same fresh confirmation as asking for it did: the file
 * waits for days, and whoever is at the browser then may be somebody else.
 * The confirmation page returns to the downloads page, which starts it.
 *
 * An administrator who takes it from inside the member's account is written
 * down (MailboxReadAudit), as one who starts a download is.
 *
 * @version 1.2 - asks for a confirmation first
 * @version 1.1
 */

function profile_export_download_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$page_url = '/profile/mailbox/export';
	if (!$session->get_user_id()) {
		return LogicResult::redirect('/login?return=' . urlencode($page_url));
	}
	$fail = function (string $message) use ($page_url) {
		return LogicResult::render(array('error' => $message, 'page_url' => $page_url));
	};

	$run = new MailExportRun(intval($input['run_id'] ?? 0), TRUE);
	if (!$run->key || intval($run->get('mxr_usr_user_id')) !== intval($session->get_user_id())) {
		return $fail('That download is not yours, or it has been deleted.');
	}
	if ((string)$run->get('mxr_state') !== MailExportRun::STATE_READY) {
		return $fail('That download is not ready yet.');
	}
	$ask = $session->require_recent_second_factor($page_url . '?mailbox=' . intval($run->get('mxr_iea_inbound_email_alias_id'))
		. '#download-' . intval($run->key));
	if ($ask !== null) {
		return $ask;
	}

	$fk = null;
	if ((string)$run->get('mxr_level') === MailExportRun::LEVEL_PRIVATE) {
		try {
			$fk = $run->exportKey();
		} catch (VaultLockedException $e) {
			return $fail('This download is sealed to your vault. Unlock it on the downloads page, then try again.');
		}
	}

	MailboxReadAudit::mailbox(MailboxViewer::fromSession($session), MailboxReadAudit::SURFACE_EXPORT,
		intval($run->get('mxr_iea_inbound_email_alias_id')), intval($run->get('mxr_total')));
	MailExport::send($run, $fk);   // emits and exits
}
?>
