<?php
/**
 * Logic for the consolidated Accounts page.
 *
 * Assembles the domain -> mailbox(alias) -> IMAP-feed tree the page renders.
 * A domain is either MX-hosted (mail pushed in) or an IMAP source (mail pulled
 * in per mailbox); both shapes nest identically. IMAP feeds hold full-mailbox
 * credentials, so they are only loaded/shown for superadmins (permission 10).
 *
 * This page is an overview + navigation surface; create/edit/delete still go
 * through the existing per-object editors (domain, alias, IMAP) which highlight
 * the Accounts tab.
 *
 * @version 1.7 - which forward-only mailboxes hold mail, so the page offers Read on them too
 * @version 1.6 - the relay-or-direct choice card is gone (Enable/Disable relay decide it), so no gate to handle
 * @version 1.5
 * @changelog 1.5 - Reports which OAuth providers have app credentials, so the
 *   page can offer the setup step rather than a Connect button that cannot work.
 */

function admin_mailbox_accounts_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
	require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();

	// IMAP feeds carry full-mailbox credentials: shown to whoever may change
	// an IMAP feed row.
	$can_imap = Access::permits(InboundImapAccount::access_level('write'), $session);

	// Health of the automatic-fetch scheduled task. IMAP feeds only fetch on their
	// own if "Fetch inbound IMAP mail" (PollImapAccounts) is scheduled, active, not
	// config-disabled, and running often enough (every run / hourly — daily/weekly
	// would let mail lag). Null = healthy; otherwise a short reason for the badge.
	$fetch_task_warning = _accounts_fetch_task_warning();

	$domains = new MultiInboundEmailDomain(array('deleted' => false), array('ied_domain' => 'ASC'));
	$domains->load();

	$tree = array();
	foreach ($domains as $domain) {
		$aliases = new MultiInboundEmailAlias(
			array('domain_id' => $domain->key, 'deleted' => false),
			array('iea_alias' => 'ASC')
		);
		$aliases->load();

		$mailboxes = array();
		foreach ($aliases as $alias) {
			$imap = null;
			if ($can_imap) {
				$feeds = new MultiInboundImapAccount(
					array('alias_id' => $alias->key, 'deleted' => false)
				);
				$feeds->load();
				if (count($feeds)) {
					$imap = $feeds->get(0);
				}
			}
			$mailboxes[] = array('alias' => $alias, 'imap' => $imap);
		}

		// Soft-deleted mailboxes under this domain — restorable from the same
		// card, mirroring the deleted-domains trash, for whoever may undelete them.
		$deleted_mailboxes = array();
		if (Access::permits(InboundEmailAlias::access_level('soft_delete'), $session)) {
			$mb_trash = new MultiInboundEmailAlias(
				array('domain_id' => $domain->key, 'deleted' => true),
				array('iea_alias' => 'ASC')
			);
			$mb_trash->load();
			foreach ($mb_trash as $alias) {
				$deleted_mailboxes[] = $alias;
			}
		}

		$tree[] = array(
			'domain' => $domain,
			'mailboxes' => $mailboxes,
			'deleted_mailboxes' => $deleted_mailboxes,
		);
	}

	// Soft-deleted domains — a "trash" whoever may undelete them can restore from, kept on this
	// one page rather than a separate list. (Restore/permanent-delete are handled
	// by the domain action handler.)
	$deleted_domains = array();
	if (Access::permits(InboundEmailDomain::access_level('soft_delete'), $session)) {
		$trash = new MultiInboundEmailDomain(array('deleted' => true), array('ied_domain' => 'ASC'));
		$trash->load();
		foreach ($trash as $d) {
			$deleted_domains[] = $d;
		}
	}

	// A mailbox that only forwards keeps what could not be forwarded, so one that
	// holds mail opens in the reader like any other.
	$forward_only = array();
	foreach ($tree as $node) {
		foreach ($node['mailboxes'] as $m) {
			if (($m['alias']->get('iea_delivery_mode') ?: InboundEmailAlias::MODE_FORWARD) === InboundEmailAlias::MODE_FORWARD) {
				$forward_only[] = intval($m['alias']->key);
			}
		}
	}
	$holds_mail = array();
	if ($forward_only) {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
			WHERE iea_inbound_email_alias_id IN (' . implode(',', array_fill(0, count($forward_only), '?')) . ')
			  AND EXISTS (SELECT 1 FROM iem_inbound_email_messages
				WHERE iem_iea_inbound_email_alias_id = iea_inbound_email_alias_id AND iem_delete_time IS NULL)');
		$q->execute($forward_only);
		$holds_mail = array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), true);
	}

	// "This mailbox looks unfinished" hints (specs/mailbox_setup_verdicts.md).
	// Deliberately cheap: free domain-row signals, two bounded arrival queries,
	// and whatever verdict the scheduled task last stored — never a live check.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/mailbox_setup_hints.php'));
	$setup_hints = mailbox_setup_hints($tree);

	// Connecting a Gmail/Microsoft feed sends the operator to that provider to
	// approve THIS deployment's own registered app — so it cannot even begin until
	// the app credentials have been entered once. Knowing which providers are ready
	// lets the page offer that missing step instead of a button that can only fail.
	$oauth_providers = array();
	if ($can_imap) {
		require_once(PathHelper::getIncludePath('includes/oauth/OAuth2ProviderRegistry.php'));
		foreach (OAuth2ProviderRegistry::all() as $pkey => $pclass) {
			$oauth_providers[$pkey] = array(
				'label'      => $pclass::getLabel(),
				'configured' => $pclass::isConfigured(),
			);
		}
	}

	return LogicResult::render(array(
		'session'            => $session,
		'settings'           => $settings,
		'tree'               => $tree,
		'holds_mail'         => $holds_mail,
		'setup_hints'        => $setup_hints,
		'deleted_domains'    => $deleted_domains,
		'can_imap'           => $can_imap,
		'presets'            => InboundImapAccount::PRESETS,
		'oauth_providers'    => $oauth_providers,
		'fetch_task_warning' => $fetch_task_warning,
	));
}

/**
 * Returns null when the automatic-fetch task is healthy, or a short reason string
 * for the warning badge when it won't fetch IMAP mail on a regular cadence.
 */
function _accounts_fetch_task_warning(): ?string {
	$tasks = new MultiScheduledTask(array('task_class' => 'PollImapAccounts', 'deleted' => false));
	$tasks->load();
	if (!count($tasks)) {
		return 'Automatic fetching is off — the “Fetch inbound IMAP mail” scheduled task is not enabled.';
	}
	$task = $tasks->get(0);
	if (!$task->get('sct_is_active')) {
		return 'Automatic fetching is paused — activate the “Fetch inbound IMAP mail” scheduled task.';
	}
	$config = $task->get_task_config();
	if (array_key_exists('polling_enabled', $config)
		&& !filter_var($config['polling_enabled'], FILTER_VALIDATE_BOOLEAN)) {
		return 'Automatic fetching is disabled in the task settings.';
	}
	$freq = $task->get('sct_frequency') ?: 'daily';
	if (!in_array($freq, array('every_run', 'hourly'), true)) {
		return 'Automatic fetching runs only ' . $freq . ' — set it to hourly or every run so mail does not lag.';
	}
	return null;
}
?>
