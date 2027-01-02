<?php
/**
 * API action: mailbox/thread_list — paged threads for a mailbox view.
 *
 * POST /api/v1/action/mailbox/thread_list (session key). Params:
 * alias_id (omit/blank = all accessible), q, unread_only, starred_only,
 * spam, sent, inbox, folder_id, page. Returns {threads, has_more, page} — the
 * exact shapes the web reader's list endpoint serves; every row is scoped
 * by MailboxViewer (specs/implemented/mobile_native_email_server_api_and_ios.md).
 * The `drafts` param switches to the Drafts view (specs/mailbox_compose_maturity.md);
 * `trash` switches to the Trash view (specs/mailbox_trash_folder.md), newest
 * first and unsectioned, with the retention window as `trash_retention_days`;
 * `sent` switches to the Sent view (conversations carrying
 * an outbound row).
 *
 * A thread whose newest message is Fortress (specs/client_custody_mail.md
 * § R4) has empty subject/sender/snippet and carries `sealed` ({key,
 * sealed_scope, sealed_dek, sealed_ad_prefix, iem_sender, iem_subject,
 * iem_snippet}, `pending` when not yet parsed) for the owner's browser to open;
 * the response carries `fortress: true` when any thread does.
 *
 * `device_hits` (with `q`) carries the message ids the caller's browser found
 * in its own index of their Fortress mail (§ R5), packed as
 * MailboxDeviceSearch::decodeHits() reads them; they join the server's search.
 * With `device_only` (every mailbox in view is Fortress) there is no `q`: the
 * ids are the whole search, and the term never reaches the server.
 *
 * @version 1.8.1 - described: `locked` on the response and on each thread
 * @version 1.8.0 - a page counts against the person's read budget; a paused budget answers the refusal (MailReadBudget)
 * @version 1.7.0 - a list with Fortress threads counts as a content read (VaultUnlock::noteClientContentRead)
 * @version 1.6.1 - comment: Trash rows carry no purge_time
 * @version 1.6.0 - device_only: a search over end-to-end mail alone sends no term
 * @version 1.5.0 - device_hits: a browser's search over its own Fortress index
 * @version 1.4.0 - Fortress threads travel sealed; `fortress` on the response
 * @version 1.3.1
 * @changelog 1.3.0 - sent param: the Sent pseudo-folder view
 */

function thread_list_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxService.php'));

	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::error('Sign in required.');
	}

	// A refresh the page makes because background work finished is not the
	// person reading mail: it reads the key without counting as activity, so
	// a long backlog never keeps the unlock window open on its own. A caller
	// can only shorten its own window this way, never lengthen it.
	$background = $input['background'] ?? null;
	if ($background !== null && $background !== false && !in_array(strtolower((string)$background), array('', '0', 'false'), true)) {
		$input['background'] = null;
		return VaultDeferredWork::withBackgroundWork(function () use ($input) {
			return thread_list_logic($input);
		});
	}

	$viewer = MailboxViewer::fromSession($session);
	$service = new MailboxService($viewer);

	$alias_id = MailboxService::parseAliasParam($input['alias_id'] ?? null);

	$filters = array(
		'q'            => isset($input['q']) ? trim((string)$input['q']) : '',
		'unread_only'  => !empty($input['unread_only']),
		'starred_only' => !empty($input['starred_only']),
		'spam'         => !empty($input['spam']),
		// Sent view: conversations carrying an outbound row — a pseudo-folder
		// like spam, read from the direction column.
		'sent'         => !empty($input['sent']),
		'inbox'        => !empty($input['inbox']),
		// Drafts view (specs/mailbox_compose_maturity.md § Phase 2): the viewer's saved
		// drafts, singletons, excluded from every other view.
		'drafts'       => !empty($input['drafts']),
		// Trash view (specs/mailbox_trash_folder.md): the soft-deleted rows in scope,
		// the only view that shows them.
		'trash'        => !empty($input['trash']),
	);

	// A search over end-to-end mail (§ R5): device_hits are the ids the
	// caller's browser found. With device_only (every mailbox in view is
	// end-to-end) no term comes at all, so the server never learns which of
	// these messages hold which word.
	$device_only = !empty($input['device_only']);
	if (($filters['q'] !== '' || $device_only) && isset($input['device_hits']) && $input['device_hits'] !== null) {
		try {
			$filters['device_hits'] = MailboxDeviceSearch::decodeHits((string)$input['device_hits']);
		} catch (MailboxDeviceSearchException $e) {
			return LogicResult::error($e->getMessage());
		}
	}
	if ($device_only) {
		$filters['q'] = '';
		$filters['device_search'] = true;
		$filters['device_hits'] = $filters['device_hits'] ?? array();
	}

	$page = isset($input['page']) ? intval($input['page']) : 1;
	$folder_id = isset($input['folder_id']) && $input['folder_id'] !== '' && $input['folder_id'] !== null
		? intval($input['folder_id']) : null;

	// The read budget (mail_access_hardening WP2): a page of previews is one
	// page against this person on this credential, counted before the page is
	// built; a paused budget answers the refusal in place of the page.
	$budget = MailReadBudget::page((int)SessionControl::get_instance()->get_user_id());
	if ($budget['paused']) {
		return MailReadBudget::refusal($budget);
	}
	$listed = $service->listThreads($alias_id, $filters, $page, 50, $folder_id);
	// Fortress threads are opened in the browser: listing them keeps the window open.
	if (!empty($listed['fortress'])) {
		VaultUnlock::noteClientContentRead((int)SessionControl::get_instance()->get_user_id());
	}
	return LogicResult::render($listed);
}

function thread_list_logic_descriptor() {
	return [
		'auth' => ['min_user_permission' => 0],
		'requires_session' => true,
		'description' => 'List mail threads for a mailbox view (inbox/all/sent/spam/trash, search, labels), paged. '
			. 'A thread whose newest message is end-to-end (Fortress) has empty subject/sender/snippet and a '
			. '`sealed` object (key, sealed_scope, sealed_dek, sealed_ad_prefix, iem_* ciphertext) for the owner\'s '
			. 'browser to open; `fortress: true` on the response says some thread needs the mail key. `locked` true '
			. 'on a thread: its newest message is sealed and the caller has no open unlock window, so its content '
			. 'fields hold a placeholder; on the response: some thread is.',
		'input' => [
			'alias_id' => ['type' => 'string', 'required' => false, 'label' => 'Mailbox alias ID, unmatched, or unmatched:{domain_id}'],
			'q' => ['type' => 'string', 'required' => false, 'label' => 'Search text'],
			'device_only' => ['type' => 'bool', 'required' => false, 'label' => 'A search over end-to-end mail alone: device_hits with no term (q is ignored)'],
			'device_hits' => ['type' => 'string', 'required' => false, 'max_length' => 4000000, 'label' => 'Message ids the caller\'s browser found in its own index of their end-to-end mail (base64 of ascending ids as LEB128 differences); joins the search for q'],
			'unread_only' => ['type' => 'bool', 'required' => false, 'label' => 'Unread only'],
			'starred_only' => ['type' => 'bool', 'required' => false, 'label' => 'Starred only'],
			'inbox' => ['type' => 'bool', 'required' => false, 'label' => 'Inbox view'],
			'sent' => ['type' => 'bool', 'required' => false, 'label' => 'Sent view'],
			'drafts' => ['type' => 'bool', 'required' => false, 'label' => 'Drafts view'],
			'spam' => ['type' => 'bool', 'required' => false, 'label' => 'Spam view'],
			'trash' => ['type' => 'bool', 'required' => false, 'label' => 'Trash view'],
			'folder_id' => ['type' => 'int', 'required' => false, 'label' => 'Folder ID'],
			'page' => ['type' => 'int', 'required' => false, 'min' => 1, 'label' => 'Page number (1 by default)'],
			'background' => ['type' => 'bool', 'required' => false, 'label' => 'A refresh the page made on its own (background work finished): reading it does not keep the unlock window open'],
		],
	];
}

?>
