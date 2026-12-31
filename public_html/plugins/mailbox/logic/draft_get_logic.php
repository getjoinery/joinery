<?php
/**
 * API action: mailbox/draft_get — the decrypted compose state for a saved draft.
 *
 * POST /api/v1/action/mailbox/draft_get (session credential). Param: draft_id. Returns
 * the compose fields (alias_id, mode, source_id, to, cc, bcc, subject, body_html) plus the
 * attachment list, so the reader can repopulate the composer. On a protected mailbox this
 * needs an open unlock window; a locked draft returns {locked:true} (the reader shows the
 * one-tap unlock affordance, same as reading sealed mail). Scope is enforced in
 * MailboxDrafts — a draft outside the viewer's grants returns an empty result.
 *
 * A draft that is not there any more is an error with data.reason `draft_sent` or
 * `draft_gone`, as mailbox/send refuses it. A client whose fetch of a draft's saved
 * files fails asks here whether the draft went with them.
 *
 * An end-to-end (Fortress) draft comes back sealed, for the browser to open:
 * {draft_id, alias_id, fortress: true, sealed_ad_prefix, thread_key, sealed: {key, sealed_dek, sealed_ad_prefix, iem_*}
 * or null before its first sealed save, parts: [{id, mime_part, size_bytes, inline}]}.
 *
 * @version 1.3 - an administrator who opens a member's draft after Log in as user is written down (MailboxReadAudit)
 * @version 1.2 - a draft that is not there any more says what became of it, with a reason code
 * @version 1.1 - the Fortress draft's sealed shape
 * @version 1.0.1
 */

function draft_get_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxDrafts.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxSender.php'));

	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}

	$draft_id = intval($input['draft_id'] ?? 0);
	if ($draft_id <= 0) {
		return LogicResult::error('No draft specified.');
	}

	$viewer = MailboxViewer::fromSession($session);
	$drafts = new MailboxDrafts($viewer);

	try {
		$data = $drafts->getDraft($draft_id);
	} catch (Throwable $e) {
		error_log('mailbox/draft_get: ' . $e->getMessage());
		return LogicResult::error('The draft could not be opened.');
	}

	if (empty($data)) {
		$reason = (new MailboxSender($viewer))->whatBecameOf($draft_id);
		return LogicResult::error(MailboxDraftRefusal::BECAME[$reason], array('reason' => $reason));
	}
	if (!empty($data['locked'])) {
		return LogicResult::render(array('locked' => true));
	}
	MailboxReadAudit::messages($viewer, MailboxReadAudit::SURFACE_DRAFT, array($draft_id));
	return LogicResult::render($data);
}

function draft_get_logic_descriptor() {
	return array(
		'auth' => array('min_user_permission' => 0),
		'requires_session' => true,
		'description' => 'Return the decrypted compose state + attachments for a saved draft',
		'input' => [
			'draft_id' => ['type' => 'int', 'required' => true, 'label' => 'Draft ID'],
		],
	);
}
?>
