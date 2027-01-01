<?php
/**
 * Logic for the member Mailbox page (/profile/mailbox/mailbox).
 *
 * Requires a signed-in session — any member, no staff permission. What the
 * member sees is decided entirely by MailboxViewer: the mailboxes they hold
 * grants for (superadmins are all-access).
 *
 * @version 1.8.0 - ?mailbox=unmatched:D names a domain's mail for addresses nobody created
 * @version 1.7.0 - ?compose=ADDRESS opens a new message to that address (compose_to)
 * @version 1.6.0 - ?mailbox=N names the mailbox to show (open_mailbox)
 * @version 1.5.0 - a level-10 account yet to confirm oversight gets the reader, not the empty state (mail_access_hardening WP3)
 * @version 1.4.0 - ?open=N hands the reader a message to open (open_message)
 * @version 1.3.0 - no device_ai_site_model: Email settings is where the site's model is offered
 * @version 1.2.0 - device_ai_site_model: the site's own model, offered with one click
 * @version 1.1.0 - device_ai_origin: the member's registered model origin
 * @version 1.0.0
 */

function profile_mailbox_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));

	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::redirect('/login?return=' . urlencode('/profile/mailbox/mailbox'));
	}
	$settings = Globalvars::get_instance();

	$viewer = MailboxViewer::fromSession($session);
	$service = new MailboxService($viewer);
	$initial_mailboxes = $service->listMailboxes();

	// listMailboxes() returns {all_access, oversight, mailboxes, [all_mail, unmatched]}.
	// An all-access superadmin always has the merged views to look at; a level-10
	// account that has yet to confirm (oversight says why) gets the reader with
	// the way to confirm in its rail; anyone else needs at least one granted
	// mailbox or they get the empty state.
	$has_mailboxes = !empty($initial_mailboxes['all_access'])
		|| ($initial_mailboxes['oversight'] ?? MailboxViewer::OVERSIGHT_NONE) !== MailboxViewer::OVERSIGHT_NONE
		|| count($initial_mailboxes['mailboxes'] ?? array()) > 0;

	// ?open=N opens that message's conversation, for a link from another feature (a Boards
	// card's "Open the original email"). Only a message this viewer may read: anything else
	// opens the mailbox as usual and says nothing about whether the message exists.
	$open_message = null;
	$open_id = intval($input['open'] ?? 0);
	if ($open_id > 0) {
		$row = (new MultiInboundEmailMessage(array('iem_inbound_email_message_id' => $open_id, 'deleted' => false)))->first();
		// Mail of no mailbox has no place in the reader to open at.
		if ($row && intval($row->get('iem_iea_inbound_email_alias_id')) > 0 && $viewer->canReadMessage($row)
				&& (string)$row->get('iem_thread_key') !== '') {
			$open_message = array('alias_id' => intval($row->get('iem_iea_inbound_email_alias_id')), 'thread_key' => (string)$row->get('iem_thread_key'));
			// The subject heads the open conversation; a sealing mailbox's is not readable here.
			$open_alias = new InboundEmailAlias($open_message['alias_id'], TRUE);
			if ($open_alias->key && !$open_alias->seals_content()) {
				$open_message['subject'] = (string)$row->get('iem_subject');
			}
		}
	}

	return LogicResult::render(array(
		'session'           => $session,
		'settings'          => $settings,
		'open_message'      => $open_message,
		// ?mailbox=N shows that mailbox first (the admin Accounts page's Read link), and
		// ?mailbox=unmatched:D a domain's mail for addresses nobody created. The
		// reader shows it only if the viewer's seed holds it, so nothing is revealed.
		'open_mailbox'      => is_scalar($input['mailbox'] ?? null) && preg_match('/^(unmatched:)?[1-9]\d*$/D', (string)$input['mailbox']) ? (string)$input['mailbox'] : null,
		// ?compose=ADDRESS opens a new message to that address (Messages' "Send an email
		// instead"). One plain address or nothing; the member still writes and sends it.
		'compose_to'        => filter_var($input['compose'] ?? '', FILTER_VALIDATE_EMAIL) ?: null,
		'initial_mailboxes' => $initial_mailboxes,
		'has_mailboxes'     => $has_mailboxes,
		// Where the member's own AI model answers, if they registered one
		// (specs/fortress_mail_device_ai.md § R2): the page names it in its CSP.
		'device_ai_origin'  => MailboxDeviceAiHost::originForUser((int)$session->get_user_id()),
	));
}
?>
