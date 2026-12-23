<?php
/**
 * Logic for the member Contacts page (/profile/mailbox/contacts).
 *
 * Contacts belong to a person AND a mailbox, so the page shows one mailbox's at a
 * time: the mailboxes the member holds a grant for, plus the one named in
 * ?mailbox= when they may open it (an all-access reader arriving from the contacts
 * pane of a mailbox they hold no grant on manages their own contacts for it, as
 * the pane does). ?edit= names a contact to open for editing, as the pane's pencil
 * does, and shows the page of the list that contact is on.
 *
 * The list is read here, decrypted in the member's vault window
 * (MailboxContacts::listForMailbox); a sealed store with the window closed comes
 * back locked and the page offers the unlock. All of them are read, so the count and
 * the order by name are of the whole mailbox; the page shows MAILBOX_CONTACTS_PER_PAGE
 * at a time, because each address shown is also asked about over Joinery Direct
 * (mailbox_contacts.js). Every change goes through the API
 * actions (contacts_import, contact_save, contact_delete) from the page's script.
 *
 * @version 1.1.1 - two contacts of one name keep their order from page to page
 * @version 1.1.0 - every contact is counted and reachable, a page at a time; the list stopped at 2,000
 * @version 1.0.0
 */

/** Contacts one page of the list shows. */
const MAILBOX_CONTACTS_PER_PAGE = 200;

function mailbox_contacts_page_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxContacts.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxViewer.php'));

	$session = SessionControl::get_instance();
	$user_id = intval($session->get_user_id());
	if (!$user_id) {
		return LogicResult::redirect('/login?return=' . urlencode('/profile/mailbox/contacts'));
	}

	$ids = array_map('intval', InboundEmailMailboxGrant::alias_ids_for_user($user_id));
	$wanted = intval($input['mailbox'] ?? 0);
	if ($wanted > 0 && !in_array($wanted, $ids, true)
			&& MailboxViewer::fromSession($session)->canAccess($wanted)) {
		$ids[] = $wanted;
	}

	$mailboxes = array();
	foreach ($ids as $alias_id) {
		$alias = new InboundEmailAlias($alias_id, TRUE);
		if (!$alias->key || $alias->get('iea_delete_time')) {
			continue;
		}
		$mailboxes[] = array(
			'alias_id' => intval($alias->key),
			'address'  => (string)$alias->get_full_address(),
		);
	}
	usort($mailboxes, function ($a, $b) { return strcasecmp($a['address'], $b['address']); });

	$current = null;
	foreach ($mailboxes as $mb) {
		if ($mb['alias_id'] === $wanted) {
			$current = $mb;
		}
	}
	if ($current === null && $mailboxes) {
		$current = $mailboxes[0];
	}

	$list = array('contacts' => array());
	if ($current !== null) {
		try {
			$list = (new MailboxContacts())->listForMailbox($user_id, $current['alias_id'], null);
		} catch (Throwable $e) {
			error_log('mailbox contacts page: ' . $e->getMessage());
		}
	}
	$contacts = $list['contacts'] ?? array();
	usort($contacts, function ($a, $b) {
		return strcasecmp($a['name'] !== '' ? $a['name'] : $a['address'], $b['name'] !== '' ? $b['name'] : $b['address'])
			?: $a['id'] <=> $b['id'];   // two of one name keep their places from page to page
	});

	$total = count($contacts);
	$edit_id = intval($input['edit'] ?? 0);
	$offset = intval($input['offset'] ?? 0);
	$at = $edit_id > 0 ? array_search($edit_id, array_column($contacts, 'id'), true) : false;
	if ($at !== false) {
		$offset = $at;
	}
	// The start of a page that exists: the last contact on the last page may be gone.
	$offset = max(0, min($offset, $total - 1));
	$offset -= $offset % MAILBOX_CONTACTS_PER_PAGE;

	return LogicResult::render(array(
		'session'   => $session,
		'mailboxes' => $mailboxes,
		'current'   => $current,
		'contacts'  => array_slice($contacts, $offset, MAILBOX_CONTACTS_PER_PAGE),
		'total'     => $total,
		'offset'    => $offset,
		// Its links name the mailbox in view and nothing else from this request: a
		// link that carried ?edit= would come back to that contact's page.
		'pager'     => new Pager(array(
			'numrecords' => $total,
			'numperpage' => MAILBOX_CONTACTS_PER_PAGE,
			'offset'     => $offset,
			'getvars'    => '/profile/mailbox/contacts?mailbox=' . intval($current['alias_id'] ?? 0),
		)),
		'locked'    => !empty($list['locked']),
		'edit_id'   => $edit_id,
	));
}
?>
