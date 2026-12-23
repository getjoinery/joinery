<?php
/**
 * Relay admin machinery (specs/mailbox_relay_fix_pack.md § Fix 10,
 * specs/mailbox_relay_shared_fleet.md).
 *
 * There is no Relay page: tenant relay setup (status, health, provisioning,
 * hosted-slot enrollment) renders as the Server tab's Relay section
 * (relay_section.php), relay configuration (service connection, outbound
 * mode) lives on the Settings tab, and the operator fleet console is its own
 * page (admin_mailbox_fleet) reached from the Server Manager dashboard. This
 * file is their shared machinery — the tenant/operator action handlers and
 * view-var assemblers, plus the lower-level helpers (job dispatch, health
 * battery, DNS rows, reconciles). The local-listener decommission machinery
 * lives in listener_admin.php; its actions and view vars are folded in here.
 *
 * @version 3.5 - mx_points_at_gone_relay follows the DNS (InboundEmailSetupCheck::mailStillGoesToGoneRelay())
 * @version 3.4 - Test Relay Health runs MailboxRelay::testHealth(), the same check a relay rollout runs when it finishes
 * @version 3.3 -admin_mailbox_relay_hide_node(): the notice names the hidden node, what hiding it left behind,
 *                and a hide that failed
 * @version 3.2 - deleting a relay hides its Server Manager card too
 * @version 3.1 - a relay on a server the owner brings (specs/server_rollouts.md D4): relay_brought_begin (the notice
 *   ticked), confirm, Not mine, a new command, cancel; such a relay's update drains and then asks for a new command
 * @version 3.0 - a relay is a server rollout payload (specs/server_rollouts.md WP2): its runs are ServerRollout rows;
 *   a create offers every provider with a driver and its regions; the one-time permission is a token pasted for
 *   that provider, Approve at Linode, or a cloud account Server Manager holds (grant=token|oauth|account)
 * @version 2.14 - a run records who opened it (rcl_usr_user_id_started)
 * @version 2.13 - the relay card's setup link always points at the Server tab
 * @version 2.12 - a run being created (creating) is never dismissed
 * @version 2.11 - starting a cloud relay create or update with a token leaves no "started" notice:
 *   the section's progress line reports the run, and the notice contradicted a create refused on landing
 * @version 2.10 - in a site container (no mail server of its own) disabling the relay says mail
 *   stops until it is enabled again, the Local mail listener box never shows, and the relay card
 *   says a container with no enabled relay receives nothing (it no longer mentions a tunnel)
 * @version 2.9 - the operator fleet console's functions live in admin_mailbox_fleet_logic.php;
 *   admin_mailbox_relay_health() runs once per request (B3); the unposted
 *   relay_cloud_connect action is gone (the grant modal's grant=oauth begins the consent)
 * @version 2.8 - Test Relay Health records when it ran (mrl_last_test_time)
 * @version 2.7 - delete refuses a relay that is still enabled
 * @version 2.6 - a run still waiting for its permission gives way to a new update or create;
 *                relay messages show inside the Relay section (mailbox_relay_notice_html)
 * @version 2.5 - the Linode permission comes with the update or the create (grant=token|oauth,
 *                admin_mailbox_relay_take_grant); enable/disable set the receive mode; every
 *                relay action returns to #relay-section
 * @version 2.4 - one relay_health_check action (the fresh health answer plus the origin-leak
 *                probe) replaces scanner_probe and origin_probe
 * @version 2.3 - a new fleet product is named Relay Hosting (tier Relay, link relay-hosting)
 * @version 2.1 - the health battery carries a pending grade
 *                (ProvisioningCheckPending): a converging alias map renders as
 *                an amber wait on the relay card, not a red failure
 * @version 2.2 - the ssh era is over: no relay jobs, no node route, no tunnel identity; a fleet
 *                shard is born from a skeleton-only cloud run (specs/relay_without_a_shell.md)
 * @version 2.1 - a relay without a shell: Update wording, checkRelayReachable on the receiving
 *                card, the no-relay notice (specs/relay_without_a_shell.md)
 * @version 2.0 - relay_upgrade action + per-relay upgrade standing; Rebuild is
 *                gated on a managed node that actually resolves
 *                (specs/mailbox_relay_upgrade_without_server_manager.md)
 * @version 1.9 - scanner_probe action (specs/mailbox_relay_scanner_health.md)
 */

/** True when the Linode OAuth client is configured (the one-click branch). */
function admin_mailbox_relay_linode_oauth_configured(): bool {
	require_once(PathHelper::getIncludePath('includes/oauth/OAuth2ProviderRegistry.php'));
	$provider = OAuth2ProviderRegistry::get('linode');
	return $provider !== null && $provider::isConfigured();
}

/** The shared flash shape every relay surface uses. */
/**
 * Leave a message for the Relay section, where every relay action lands
 * (#relay-section): shown inside the section by mailbox_relay_notice_html(),
 * then forgotten. The page's own message area sits at the top, above where the
 * person has been taken, which read as "nothing happened".
 */
function admin_mailbox_relay_flash($session, string $msg, string $title = 'Done'): void {
	$_SESSION['mailbox_relay_notice'] = array('title' => $title, 'message' => $msg);
}

/**
 * A deleted relay's dashboard card goes with it: a card left behind watches a
 * machine this site no longer uses and alarms when it is gone. Only the
 * relay's own node (mgn_is_relay) is hidden; the server is not touched.
 * Returns what the owner should know, for the notice.
 */
function admin_mailbox_relay_hide_node(MailboxRelay $relay): array {
	$node_id = intval($relay->get('mrl_mgn_managed_node_id'));
	if ($node_id <= 0 || !class_exists('ManagedNode')) {
		return array();
	}
	try {
		$node = new ManagedNode($node_id, TRUE);
		if (!$node->key || $node->get('mgn_delete_time') || !(bool)$node->get('mgn_is_relay')) {
			return array();
		}
		$node->hide();
		return array_merge(array('Its node "' . $node->get('mgn_name') . '" was hidden from the dashboard, so it is no longer monitored.'),
			$node->removal_notes());
	} catch (\Throwable $e) {
		error_log('relay delete: could not hide the relay\'s node ' . $node_id . ': ' . $e->getMessage());
		return array('Its node could not be hidden from the dashboard (' . $e->getMessage()
			. '): remove it there from the Server Manager.');
	}
}

/** Was this relay set up on a server its owner brought (its rollout's target)? */
function admin_mailbox_relay_brought(MailboxRelay $relay): bool {
	$run_id = intval($relay->get('mrl_sro_server_rollout_id'));
	if ($run_id <= 0) {
		return false;
	}
	try {
		$run = new ServerRollout($run_id, TRUE);
	} catch (\Throwable $e) {
		return false;
	}
	return $run->key && (string)$run->get('sro_target') === 'brought';
}

/** The rollout payloads the Relay section shows runs of: this deployment's relay, and a fleet shard. */
const MAILBOX_RELAY_PAYLOADS = array('relay', 'relay_shard');

/** The relay or shard run in flight, newest first, or null. */
function admin_mailbox_relay_live_run(): ?ServerRollout {
	return ServerRollout::liveFor(MAILBOX_RELAY_PAYLOADS);
}

/**
 * The records a relay this site runs needs for its own mail hostname, while
 * the name does not point at the relay: a new relay is born before anything
 * answers for its name, and no domain can send mail to it until the name does.
 * Null when the name is right (its A record, and no AAAA record but the relay's
 * own: mail arrives over either), when it could not be looked up, for a hosted
 * relay (its operator publishes the name), a relay switched off, and while a
 * run is under way (a name move has its own plan, ServerRollout::nameMovePlan()).
 */
function admin_mailbox_relay_address_plan(): ?DnsRecordPlan {
	$relay = MailboxRelay::active();
	if ($relay === null || (bool)$relay->get('mrl_is_hosted') || admin_mailbox_relay_live_run() !== null) {
		return null;
	}
	$host = strtolower(trim((string)$relay->get('mrl_mx_hostname')));
	$ip = trim((string)$relay->get('mrl_public_ip'));
	if ($host === '' || $ip === '') {
		return null;
	}
	try {
		$found = DnsResolver::getA($host);
		$found_v6 = DnsResolver::getAaaa($host);
	} catch (\Throwable $e) {
		return null;
	}
	// The run that made this server knows its IPv6 address, or that it has none;
	// the relay row does not keep one. Null: nobody here knows.
	$ipv6 = null;
	$run_id = intval($relay->get('mrl_sro_server_rollout_id'));
	if ($run_id > 0) {
		try {
			$run = new ServerRollout($run_id, TRUE);
			if ($run->key && trim((string)$run->get('sro_instance_ip')) === $ip) {
				$ipv6 = trim((string)$run->get('sro_instance_ipv6'));
			}
		} catch (\Throwable $e) {
			// The run is gone; the name's A record is what mail needs.
		}
	}
	if ($found === array($ip)) {
		// Of a relay whose IPv6 address is not known, an AAAA record may be its
		// own: it is never called wrong, nor offered for removal.
		if (!$found_v6 || $ipv6 === null) {
			return null;
		}
		if ($ipv6 !== '' && count($found_v6) === 1 && @inet_pton($found_v6[0]) === @inet_pton($ipv6)) {
			return null;
		}
	}
	return ServerRollout::addressPlan($host, 'relay', $ip, (string)$ipv6, 'The relay. Mail for your domains reaches it by this name.');
}

/** The most recent relay or shard run of any state (the section shows its outcome), or null. */
function admin_mailbox_relay_latest_run(): ?ServerRollout {
	return ServerRollout::latestFor(MAILBOX_RELAY_PAYLOADS);
}

/**
 * The cloud accounts Server Manager holds that can make a server now:
 * [id => label], those of $provider only when given. Empty without Server
 * Manager.
 */
function admin_mailbox_relay_held_accounts(string $provider = ''): array {
	if (!PluginHelper::isPluginActive('server_manager') || !class_exists('OperatorCloudAccount')) {
		return array();
	}
	$out = array();
	foreach (OperatorCloudAccount::held() as $account) {
		if (!$account->usable() || !$account->can_create() || !ComputeDriverRegistry::known($account->provider())) {
			continue;
		}
		if ($provider !== '' && $account->provider() !== $provider) {
			continue;
		}
		$out[intval($account->key)] = $account->label();
	}
	return $out;
}

/**
 * Clear the way for a new relay act: a run still waiting for its permission
 * has done nothing, so a new update or create replaces it. True when nothing
 * is under way now; false when a run has actually started.
 */
function admin_mailbox_relay_nothing_under_way(): bool {
	$live = admin_mailbox_relay_live_run();
	if ($live === null) {
		return true;
	}
	if ((string)$live->get('sro_status') === 'awaiting_grant') {
		$live->eraseCredentials();
		$live->soft_delete();
		return true;
	}
	return false;
}

/**
 * Tenant-side relay actions (Server tab's Relay section): relay lifecycle,
 * provisioning jobs, the origin-leak probe, and hosted-slot enrollment.
 * Returns a redirect when the input was one of these actions, null otherwise.
 */
function admin_mailbox_relay_tenant_actions(array $input, $session, string $self_url): ?LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));

	$action = $input['action'] ?? null;
	if ($action === null) {
		return null;
	}
	$relay_id = $input['mrl_mailbox_relay_id'] ?? null;
	// Every relay action returns to the Relay section, not the top of the page.
	$back = $self_url . '#relay-section';
	$server_manager_active = PluginHelper::isPluginActive('server_manager');

	// Local mail listener decommission/restore (listener_admin.php).
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
	$listener_redirect = mailbox_listener_actions($input, $session, $self_url);
	if ($listener_redirect !== null) {
		return $listener_redirect;
	}

	if (($action === 'enable' || $action === 'disable') && $relay_id) {
		$relay = new MailboxRelay(intval($relay_id), TRUE);
		$relay->set('mrl_is_enabled', $action === 'enable');
		$relay->save();
		// Enabling or disabling the relay is also how this server's receive mode
		// is chosen: the domain DNS checks prescribe from it (receive_mode.php).
		// A site container whose mail arrives by SMTP cannot receive directly,
		// so its mode stays relay either way.
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
		$needs_relay = mailbox_needs_relay();
		Setting::put('mailbox_receive_mode', ($action === 'enable' || $needs_relay) ? 'relay' : 'direct');
		admin_mailbox_relay_flash($session, $action === 'enable'
			? 'Relay enabled — it now fronts every hosted domain.'
			: (!$needs_relay
				? 'Relay disabled — this server receives mail directly. Point your domains\' MX records here; the checks show what to change.'
				: 'Relay disabled — this site has no mail server of its own, so no new mail reaches it until the relay is enabled again.'));
		return LogicResult::redirect($back);
	}

	if ($action === 'delete' && $relay_id) {
		$relay = new MailboxRelay(intval($relay_id), TRUE);
		// Only a disabled relay is removed: one still carrying mail is disabled
		// first, which says what happens to the mail on the way.
		if ((bool)$relay->get('mrl_is_enabled')) {
			admin_mailbox_relay_flash($session, 'Disable the relay first, then delete it.', 'Relay still in use');
			return LogicResult::redirect($back);
		}
		$relay->soft_delete();
		$notes = admin_mailbox_relay_hide_node($relay);
		admin_mailbox_relay_flash($session, implode(' ', array_merge(array('Relay removed.'), $notes)));
		return LogicResult::redirect($back);
	}

	// Test Relay Health: ask the relay for a fresh health answer (reachable, and
	// whether its spam scanner runs and its verdicts reach this server — the
	// cron pass asks once per reconcile, but an operator mid-incident needs a
	// fresh one, specs/mailbox_relay_scanner_health.md D1), then send the
	// out-and-back origin-leak probe, whose delivered headers the "No leaks in
	// sent mail" check scans when it comes back.
	if ($action === 'relay_health_check') {
		$relay = MailboxRelay::active();
		if ($relay === null) {
			admin_mailbox_relay_flash($session, 'No relay is enabled to check.', 'Nothing to check');
			return LogicResult::redirect($back);
		}
		$tested = $relay->testHealth();
		$health = $tested['health'];
		$probe = $tested['probe'];
		$ok = ($health['state'] === MailboxRelay::HEALTH_OK);

		$lines = array();
		$lines[] = Globalvars::get_instance()->get_setting('mailbox_spam_filtering_enabled')
			? 'Relay: ' . (string)$health['detail']
			: ($ok ? 'Relay: it answered.' : 'Relay: ' . (string)$health['detail']);
		$lines[] ='Leak check: ' . ($probe['ok']
			? 'a test message is on its way out and back; its result shows under the relay in a minute or two.'
			: $probe['message']);
		admin_mailbox_relay_flash($session, implode(' ', $lines), $ok ? 'Relay checked' : 'Relay needs attention');
		return LogicResult::redirect($back);
	}

	// Upgrade a cloud relay: open an upgrade run against its existing instance.
	// The relay cannot be logged in to — no root credential exists for it — so the
	// upgrade drains it and replaces the machine's contents in place
	// (specs/mailbox_relay_upgrade_without_server_manager.md).
	if ($action === 'relay_upgrade') {
		$relay_id = intval($input['mrl_mailbox_relay_id'] ?? 0);
		$relay = null;
		if ($relay_id > 0) {
			try {
				$relay = new MailboxRelay($relay_id, true);
			} catch (\Throwable $e) {
				$relay = null;
			}
		}
		if ($relay === null || !$relay->key) {
			admin_mailbox_relay_flash($session, 'That relay no longer exists.', 'Cannot upgrade');
			return LogicResult::redirect($back);
		}
		$vars = admin_mailbox_relay_upgrade_vars($relay);
		if (!in_array($vars['route'], array('cloud', 'brought'), true)) {
			// The button is not rendered for these, so reaching here means a stale
			// page or a hand-posted form. Refuse rather than guess a route.
			admin_mailbox_relay_flash($session,
				'This relay is not one this site can update for you.', 'Cannot update');
			return LogicResult::redirect($back);
		}
		if (!admin_mailbox_relay_nothing_under_way()) {
			admin_mailbox_relay_flash($session,
				'A relay update or creation is already under way — one at a time.', 'Cannot upgrade');
			return LogicResult::redirect($back);
		}

		// The wipe guard, first pass. The provisioner re-asks the relay live before
		// draining; this catches it at the button so the customer is told before a
		// run exists rather than by a failed run afterwards.
		$sole = $vars['sole'];
		if ($sole === false) {
			admin_mailbox_relay_flash($session,
				'This relay serves other deployments as well as this one. Re-imaging it would destroy '
				. 'their mail and their configuration.', 'Cannot update a shared relay');
			return LogicResult::redirect($back);
		}
		if ($sole === null && empty($input['shared_ack'])) {
			// A relay too old to answer. The platform cannot prove it is safe, so
			// it does not decide — but it does not proceed silently either.
			admin_mailbox_relay_flash($session,
				'This relay is too old to say whether other deployments share it. Confirm you know it '
				. 'serves only this site before updating it.', 'Confirmation needed');
			return LogicResult::redirect($back);
		}

		// The re-image builds the relay again under the same hostname it already
		// answers to: it is the milters' AuthservID and the HELO name, so a
		// different value here would silently change what the relay is.
		$host = strtolower((string)$relay->get('mrl_mx_hostname') ?: (string)$relay->get('mrl_name'));
		if ($vars['route'] === 'brought') {
			// No provider to ask: drained, then the owner re-images the server
			// and runs a new command on it.
			$run = new ServerRollout(NULL);
			$run->set('sro_payload', 'relay');
			$run->set('sro_target', 'brought');
			$run->set('sro_kind', 'upgrade');
			$run->set('sro_status', 'ready');
			$run->set('sro_usr_user_id_started', intval($session->get_user_id()) ?: null);
			$run->set('sro_instance_ip', (string)$relay->get('mrl_public_ip'));
			$run->set('sro_subject', substr($host, 0, 255));
			$run->setFields(array('mail_hostname' => $host, 'relay_id' => intval($relay->key)));
			$run->save();
			admin_mailbox_relay_flash($session, 'The relay is being emptied. When it is, this section shows a command: '
				. 're-image the server at your provider, then run it there.');
			return LogicResult::redirect($back);
		}
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'relay');
		$run->set('sro_target', 'made');
		$run->set('sro_kind', 'upgrade');
		$run->set('sro_status', 'awaiting_grant');
		$run->set('sro_usr_user_id_started', intval($session->get_user_id()) ?: null);
		$run->set('sro_provider', (string)$relay->get('mrl_cloud_provider'));
		$run->set('sro_instance_id', (string)$relay->get('mrl_cloud_instance_id'));
		$run->set('sro_instance_ip', (string)$relay->get('mrl_public_ip'));
		$run->set('sro_subject', substr($host, 0, 255));
		$run->setFields(array('mail_hostname' => $host, 'relay_id' => intval($relay->key)));
		$run->save();
		$granted = admin_mailbox_relay_take_grant($run, $input, $session, $back);
		if ($granted !== null) {
			return $granted;
		}
		admin_mailbox_relay_flash($session,
			'Approve access to your cloud account to continue. The relay is drained first, then the same '
			. 'server is re-imaged and born again from the current release — it stops accepting mail for '
			. 'several minutes, and senders retry.');
		return LogicResult::redirect($back);
	}

	// Cloud path (specs/mailbox_relay_cloud_provisioning.md): create the run;
	// the section then shows the just-in-time credential step. Nothing to
	// configure beforehand.
	if ($action === 'relay_cloud_begin') {
		$mail_hostname = strtolower(trim((string)($input['cloud_mail_hostname'] ?? '')));
		if ($mail_hostname === '' || strpos($mail_hostname, '.') === false
				|| !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $mail_hostname)) {
			admin_mailbox_relay_flash($session, 'A mail hostname (FQDN, e.g. mx.example.com) is required.', 'Cannot provision');
			return LogicResult::redirect($back);
		}
		// The provider: the held account's when one was chosen, else the form's.
		$provider = (string)($input['cloud_provider'] ?? 'linode');
		if (($input['grant'] ?? '') === 'account') {
			$held = admin_mailbox_relay_held_accounts();
			$account_id = intval($input['cloud_account_id'] ?? 0);
			if (!isset($held[$account_id])) {
				admin_mailbox_relay_flash($session, 'That cloud account cannot make a server now.', 'Cannot provision');
				return LogicResult::redirect($back);
			}
			$provider = (new OperatorCloudAccount($account_id, TRUE))->provider();
		}
		if (!ComputeDriverRegistry::known($provider)) {
			admin_mailbox_relay_flash($session, 'Pick a provider.', 'Cannot provision');
			return LogicResult::redirect($back);
		}
		// The region the form offered for that provider; blank takes the provider's default.
		$region = trim((string)($input['cloud_region_' . $provider] ?? ''));
		if ($region !== '' && !isset(ComputeDriverRegistry::regionChoices($provider)[$region])) {
			admin_mailbox_relay_flash($session, 'Pick a region.', 'Cannot provision');
			return LogicResult::redirect($back);
		}
		if (!admin_mailbox_relay_nothing_under_way()) {
			admin_mailbox_relay_flash($session, 'A relay update or creation is already under way — one at a time.', 'Cannot provision');
			return LogicResult::redirect($back);
		}

		// The plan is the provider's smallest a relay runs on (the runner
		// chooses it from RelayRolloutPayload::minimumMemoryMb()); it can be
		// resized at the provider later.
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'relay');
		$run->set('sro_target', 'made');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'awaiting_grant');
		$run->set('sro_usr_user_id_started', intval($session->get_user_id()) ?: null);
		$run->set('sro_provider', $provider);
		$run->set('sro_region', substr($region, 0, 50));
		$run->set('sro_subject', substr($mail_hostname, 0, 255));
		$run->setFields(array('mail_hostname' => $mail_hostname));
		$run->save();
		$granted = admin_mailbox_relay_take_grant($run, $input, $session, $back);
		return $granted ?? LogicResult::redirect($back);
	}

	// The just-in-time credential floor: a short-lived provider token, minted
	// by the customer for this one act, verified live, sealed onto the run,
	// and erased at the run's terminal state (grant-per-act custody).
	if ($action === 'relay_cloud_token') {
		$run = admin_mailbox_relay_live_run();
		if ($run === null || (string)$run->get('sro_status') !== 'awaiting_grant') {
			return LogicResult::redirect($back);
		}
		// A run already waiting (the section's Continue): any of the three
		// permissions, and a missing or rejected one leaves it waiting.
		$grant = (string)($input['grant'] ?? '');
		return admin_mailbox_relay_take_grant($run, array(
			'grant'            => in_array($grant, array('oauth', 'account'), true) ? $grant : 'token',
			'cloud_token'      => $input['cloud_token'] ?? '',
			'cloud_account_id' => $input['cloud_account_id'] ?? '',
			'keep_run'         => 1,
		), $session, $back) ?? LogicResult::redirect($back);
	}

	// A relay on a server the owner already has (specs/server_rollouts.md D4):
	// the run waits for the owner to run the command shown, with its code.
	if ($action === 'relay_brought_begin') {
		$mail_hostname = strtolower(trim((string)($input['brought_mail_hostname'] ?? '')));
		if ($mail_hostname === '' || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $mail_hostname)) {
			admin_mailbox_relay_flash($session, 'A mail hostname (FQDN, e.g. mx.example.com) is required.', 'Cannot start');
			return LogicResult::redirect($back);
		}
		if (empty($input['brought_ack'])) {
			admin_mailbox_relay_flash($session, 'Tick the box to say you have read what happens to the server.', 'Cannot start');
			return LogicResult::redirect($back);
		}
		// One relay per deployment: an existing one is updated, not replaced
		// by a second server under its name.
		foreach (new MultiMailboxRelay(array('deleted' => false)) as $existing) {
			if (!(bool)$existing->get('mrl_is_hosted')) {
				admin_mailbox_relay_flash($session, 'This site already has a relay. Update it, or delete it first.', 'Cannot start');
				return LogicResult::redirect($back);
			}
		}
		if (!admin_mailbox_relay_nothing_under_way()) {
			admin_mailbox_relay_flash($session, 'A relay update or creation is already under way — one at a time.', 'Cannot start');
			return LogicResult::redirect($back);
		}
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', 'relay');
		$run->set('sro_target', 'brought');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'waiting');
		$run->set('sro_usr_user_id_started', intval($session->get_user_id()) ?: null);
		$run->set('sro_subject', substr($mail_hostname, 0, 255));
		$run->setFields(array('mail_hostname' => $mail_hostname));
		$run->save();
		try {
			(new ServerRolloutRunner())->openCommand($run);
		} catch (\Throwable $e) {
			$run->failIfLive('Could not prepare the command: ' . $e->getMessage());
		}
		return LogicResult::redirect($back);
	}

	// The owner's answer about a server that called with the code.
	if (in_array($action, array('relay_brought_confirm', 'relay_brought_refuse', 'relay_brought_new_command'), true)) {
		$run = admin_mailbox_relay_live_run();
		if ($run === null || (string)$run->get('sro_target') !== 'brought'
				|| !in_array((string)$run->get('sro_status'), array('waiting', 'confirming'), true)) {
			return LogicResult::redirect($back);
		}
		$runner = new ServerRolloutRunner();
		$ip = trim((string)($input['brought_ip'] ?? ''));
		if ($action === 'relay_brought_confirm') {
			if (!$runner->confirmServer($run, $ip)) {
				admin_mailbox_relay_flash($session, 'No server at that address has called with this code.', 'Not confirmed');
			}
		} elseif ($action === 'relay_brought_refuse') {
			$runner->refuseServer($run, $ip);
		} else {
			$runner->openCommand($run);
		}
		return LogicResult::redirect($back);
	}

	// Cancel an update that is waiting: one still draining has touched
	// nothing; one handing over leaves both servers in place, the new one
	// receiving and the old one collected from until it is deleted by hand.
	if ($action === 'relay_cloud_cancel') {
		$run = admin_mailbox_relay_live_run();
		$status = $run !== null ? (string)$run->get('sro_status') : '';
		if ($status === 'draining') {
			$run->failIfLive('Cancelled before anything on the relay was changed.');
		} elseif (in_array($status, array('waiting', 'confirming'), true)) {
			$run->failIfLive('Cancelled before a server was confirmed; its code no longer works.');
		} elseif ($status === 'provisioning' && (string)$run->get('sro_target') === 'brought') {
			$run->failIfLive('Cancelled while the server was building. Re-image it before trying again.');
		} elseif ($status === 'handing_over') {
			$old = $run->replaced();
			$run->failIfLive('Cancelled while the name moved. The relay runs on the new server '
				. (string)$run->get('sro_instance_id') . ' (' . (string)$run->get('sro_instance_ip') . '); the old server '
				. $old['instance_id'] . ' (' . $old['ip'] . ') was kept and is still collected from. Delete it at the '
				. 'provider once the mail hostname points at the new address.');
		}
		return LogicResult::redirect($back);
	}

	// Dismiss a finished (or abandoned-at-consent) run from the section.
	if ($action === 'relay_cloud_dismiss') {
		$run = admin_mailbox_relay_latest_run();
		if ($run !== null && (in_array((string)$run->get('sro_status'), array('done', 'failed', 'awaiting_grant'), true))) {
			$run->eraseCredentials();
			$run->soft_delete();
		}
		return LogicResult::redirect($back);
	}

	// Hosted slot lifecycle (the service connection itself is saved on Settings).
	if (in_array($action, array('fleet_enroll', 'fleet_refresh', 'fleet_release'), true)) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
		$client = new FleetClient();
		try {
			switch ($action) {
				case 'fleet_enroll':
					$data = $client->enroll();
					admin_mailbox_relay_flash($session,
						'Enrolled — slot ' . htmlspecialchars((string)($data['slug'] ?? ''))
						. ' (' . htmlspecialchars((string)($data['status'] ?? '')) . '). '
						. 'Point your domains\' MX at ' . htmlspecialchars((string)($data['mx_hostname'] ?? ''))
						. '. Each hosted domain\'s checks below show its ownership record to publish.');
					break;
				case 'fleet_refresh':
					$client->status();
					admin_mailbox_relay_flash($session, 'Hosted relay slot refreshed.');
					break;
				case 'fleet_release':
					$data = $client->release();
					admin_mailbox_relay_flash($session, (string)($data['message'] ?? 'Slot released.'));
					break;
			}
		} catch (\Throwable $e) {
			admin_mailbox_relay_flash($session, $e->getMessage(), 'Relay service error');
		}
		return LogicResult::redirect($back);
	}

	return null;
}


/**
 * The one-time permission, taken in the same post that opened the run (the
 * Relay section's modal asks for it with the update or the create):
 *
 *   grant=token    cloud_token for the run's provider, verified live, sealed
 *                  onto the run, and the run started
 *   grant=account  a cloud account Server Manager holds, of the run's
 *                  provider: the run names it, and no token is copied
 *   grant=oauth    the consent begun at Linode (Linode runs only)
 *
 * Null when the post carried no grant, and the run waits in awaiting_grant
 * for the section's own step. A rejected token removes the run it came with,
 * so a refused modal leaves nothing half-started behind.
 */
function admin_mailbox_relay_take_grant(ServerRollout $run, array $input, $session, string $back): ?LogicResult {
	$grant = (string)($input['grant'] ?? '');
	$provider = (string)$run->get('sro_provider');
	$provider_label = ComputeDriverRegistry::label($provider);
	$drop = function () use ($run, $input) {
		if (empty($input['keep_run'])) {
			$run->eraseCredentials();
			$run->soft_delete();
		}
	};
	if ($grant === 'account') {
		$held = admin_mailbox_relay_held_accounts($provider);
		$account_id = intval($input['cloud_account_id'] ?? 0);
		if (!isset($held[$account_id])) {
			$drop();
			admin_mailbox_relay_flash($session, 'That cloud account cannot make or change a ' . $provider_label
				. ' server now, so nothing started.', 'Cannot use that account');
			return LogicResult::redirect($back);
		}
		$run->set('sro_cloud_account_id', $account_id);
		$run->set('sro_error', null);
		$run->save();
		$run->moveStatus('awaiting_grant', 'ready');
		return LogicResult::redirect($back);
	}
	if ($grant === 'oauth') {
		if ($provider !== 'linode') {
			$drop();
			admin_mailbox_relay_flash($session, 'Approve at Linode is for a Linode server. Paste a ' . $provider_label
				. ' token instead.', 'Cannot use that approval');
			return LogicResult::redirect($back);
		}
		require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Client.php'));
		try {
			$consent_url = (new OAuth2Client())->beginConsent(
				'linode', array('linodes:read_write'), 'relay_cloud',
				array('run_id' => intval($run->key)), $back);
		} catch (\Throwable $e) {
			admin_mailbox_relay_flash($session, $e->getMessage(), 'Could not start the Linode approval');
			return LogicResult::redirect($back);
		}
		return LogicResult::redirect($consent_url);
	}
	if ($grant !== 'token') {
		return null;
	}
	$token = trim((string)($input['cloud_token'] ?? ''));
	if ($token === '') {
		$drop();
		admin_mailbox_relay_flash($session, 'Paste the token to continue.', 'Token required');
		return LogicResult::redirect($back);
	}
	// Fail fast on a bad token (a cheap read call); transient provider
	// trouble is not the customer's fault, so only a rejection blocks.
	try {
		$driver = ComputeDriverRegistry::driver($provider, $token);
		if ($driver instanceof CloudRegionFacts) {
			$driver->regions();
		}
	} catch (CloudComputeException $e) {
		if (in_array((int)$e->getCode(), array(401, 403), true)) {
			$drop();
			admin_mailbox_relay_flash($session, $provider_label . ' rejected that token, so nothing started. Create a fresh '
				. 'one with read and write access to servers and try again.', 'Token rejected');
			return LogicResult::redirect($back);
		}
	} catch (\Throwable $e) {
		// Network hiccup — proceed; the run's own error handling covers it.
	}
	$run->sealToken($token);
	$run->set('sro_error', null);
	$run->save();
	$run->moveStatus('awaiting_grant', 'ready');
	// No notice: the section's progress line says where the run stands, and a
	// "started" notice would sit beside its error when the create is refused
	// on the very page load this redirect lands on.
	return LogicResult::redirect($back);
}

/**
 * Tenant-side view vars for the Server tab's Relay section: the relay rows
 * (health attached to the active one, MX hostname reconciled), provisionable
 * nodes, and live hosted-slot state.
 */
/**
 * Where one relay stands on code age, and which update route (if any) applies
 * to it.
 *
 * The routes are decided by what the platform can actually reach, not by
 * preference: a cloud instance means a grant-per-act drain and re-image;
 * anything else means the customer built the box and is the only one who can
 * act on it.
 *
 * @return array{standing:string,running:string,shipped:string,offers:bool,
 *               route:string,queue:?int,describe:string}
 */
function admin_mailbox_relay_upgrade_vars(MailboxRelay $relay): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RelayVersion.php'));
	$running  = $relay->provisionedVersion();
	$shipped  = RelayVersion::shipped();
	$standing = RelayVersion::compare($running, $shipped);

	if ((bool)$relay->get('mrl_is_hosted')) {
		// A tenant cannot wipe a shard they share with strangers.
		$route = 'hosted';
	} elseif ((string)$relay->get('mrl_cloud_instance_id') !== ''
			&& (string)$relay->get('mrl_cloud_provider') !== '') {
		$route = 'cloud';
	} elseif (admin_mailbox_relay_brought($relay)) {
		$route = 'brought';
	} else {
		$route = 'manual';
	}

	return array(
		'standing' => $standing,
		'running'  => $running,
		'shipped'  => $shipped,
		'offers'   => RelayVersion::offersUpgrade($standing),
		'route'    => $route,
		'queue'    => $relay->queuedCount(),
		// TRUE / FALSE / NULL for "the relay is too old to say" — never collapse
		// NULL into either, it decides whether a wipe is safe.
		'sole'     => $relay->isSoleTenant(),
		'describe' => RelayVersion::describe($standing, $running, $shipped),
	);
}

function admin_mailbox_relay_tenant_vars(): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
	$settings = Globalvars::get_instance();
	$server_manager_active = PluginHelper::isPluginActive('server_manager');

	$relays_multi = new MultiMailboxRelay(array('deleted' => false));
	$relays_multi->load();
	// The health battery (TCP probe + map build + DNS) resolves the ACTIVE relay
	// internally, so it is meaningful only for that row — run it once and attach
	// it there; other rows show their own row-level facts without health dots.
	$active = MailboxRelay::active();
	$active_health = ($active !== null) ? admin_mailbox_relay_health() : null;
	$relays = array();
	foreach ($relays_multi as $relay) {
		$is_active = ($active !== null && intval($relay->key) === intval($active->key));
		$relays[] = array(
			'model'   => $relay,
			'health'  => $is_active ? $active_health : null,
			'upgrade' => admin_mailbox_relay_upgrade_vars($relay),
		);
	}

	// Managed nodes available to provision onto (server_manager).

	// Live hosted-slot state when the service connection is configured — and
	// only while the hosted offering is launched (no network call for a
	// surface that is not rendered).
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
	$fleet_client = new FleetClient();
	$fleet_configured = mailbox_hosted_relay_offered() && $fleet_client->configured();
	$fleet_status = null;
	$fleet_error = '';
	if ($fleet_configured) {
		// status() folds fresh coordinates into the relay row — intentional
		// server-side reconciliation on a GET view, like job result processing.
		try {
			$fleet_status = SystemBase::server_initiated_write(function () use ($fleet_client) {
				return $fleet_client->status();
			});
		} catch (\Throwable $e) {
			$fleet_error = $e->getMessage();
		}
	}

	// Cloud path state: the latest act (live progress or last outcome). The
	// one-call steps (create the server, poll its boot) advance right here on
	// page load so a watching admin sees progress; the rest stays with the
	// Advance server rollouts task.
	$live_run = admin_mailbox_relay_live_run();
	if ($live_run !== null && in_array((string)$live_run->get('sro_status'), array('ready', 'rebuilding', 'booting'), true)) {
		try {
			SystemBase::server_initiated_write(function () use ($live_run) {
				(new ServerRolloutRunner())->advanceCheap($live_run);
			});
		} catch (\Throwable $e) {
			error_log('relay cloud page-advance failed for run ' . intval($live_run->key) . ': ' . $e->getMessage());
		}
	}

	// Local mail listener state + guardrail verdict (listener_admin.php) — the
	// box renders whenever a live relay row exists or a decommission is recorded.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
	// A site container has no listener to show.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	$listener = (mailbox_site_has_mail_server()
			&& (count($relays) > 0 || mailbox_listener_setting() === 'decommissioned'))
		? mailbox_listener_state() : null;

	return array(
		'listener'              => $listener,
		'relays'                => $relays,
		'server_manager_active' => $server_manager_active,
		'has_active_relay'      => ($active !== null),
		'fleet_configured'      => $fleet_configured,
		'fleet_status'          => $fleet_status,
		'fleet_error'           => $fleet_error,
		'cloud_run'             => admin_mailbox_relay_latest_run(),
		'cloud_oauth_configured'=> admin_mailbox_relay_linode_oauth_configured(),
		'cloud_providers'       => ComputeDriverRegistry::providers(),
		'cloud_accounts'        => admin_mailbox_relay_held_accounts(),
		'cloud_accounts_by_provider' => array_map('admin_mailbox_relay_held_accounts',
			array_combine(array_keys(ComputeDriverRegistry::providers()), array_keys(ComputeDriverRegistry::providers()))),
		// No enabled relay, and the world still sends this deployment's mail to
		// the one it had.
		'mx_points_at_gone_relay' => ($active === null && InboundEmailSetupCheck::mailStillGoesToGoneRelay()),
	);
}

/**
 * Upsert a single stg_settings row by name (there is no set_setting()) — the same
 * model path the Setup/Settings tabs use. A missing row is created.
 */
function admin_mailbox_relay_write_setting(string $name, string $value): void {
	require_once(PathHelper::getIncludePath('data/settings_class.php'));
	$existing = new MultiSetting(array('setting_name' => $name));
	$existing->load();
	if (count($existing)) {
		$setting = $existing->get(0);
	} else {
		$setting = new Setting(NULL);
		$setting->set('stg_name', $name);
	}
	$setting->set('stg_value', $value);
	$setting->save();
}

/**
 * Run the relay health checks once per request and return their pass/fail
 * state for the status column ($fresh runs them again). Only meaningful when a
 * relay is active; cheap otherwise.
 *
 * @return array<string,array{label:string,ok:bool,message:string}>
 */
function admin_mailbox_relay_health(bool $fresh = false): array {
	// One run per request. The Setup page asks twice on every view with an
	// enabled relay (the relay card and the tenant section), and each run
	// builds the whole relay map; the answer cannot change between the two.
	static $memo = null;
	if ($memo !== null && !$fresh) {
		return $memo;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
	// Labels are plain outcomes; the technical detail rides the tooltip on
	// failure. Whether the relay answers its API is the first fact.
	$run = array(
		'checkRelayReachable'     => 'Relay reachable',
		'checkRelaySpoolDraining' => 'Mail pickup',
		'checkRelaySpoolHeld'     => 'No mail held on relay',
		'checkRelayMapFresh'      => 'Address list current',
		'checkOriginHidden'       => 'Server address hidden',
		'checkOutboundTransportClass' => 'Sending route hides your address',
		'checkOutboundOriginLeak'     => 'No leaks in sent mail',
	);
	$out = array();
	foreach ($run as $method => $label) {
		$ok = true; $pending = false; $message = '';
		try {
			InboundEmailHealth::$method();
		} catch (ProvisioningCheckPending $e) {
			// Unmet but converging — the machinery that fixes it is alive and
			// one tick away. Rendered as a wait, never as a failure.
			$pending = true;
			$message = $e->getMessage();
		} catch (\Throwable $e) {
			$ok = false;
			$message = $e->getMessage();
		}
		$out[$method] = array('label' => $label, 'ok' => $ok, 'pending' => $pending, 'message' => $message);
	}
	return $memo = $out;
}

/**
 * The relay's Setup-tab card, in Receiving.
 *
 * A relay is optional, so with none set up the Receiving card is a grey
 * "optional" line pointing at the setup on the Server tab — present
 * enough to be discoverable, quiet enough not to read as a to-do. Once a relay
 * exists the card carries its health: green when every check for that side
 * passes, red when any does not, naming which.
 *
 * **There is no Sending card for the relay**: the relay is inbound only, so sent
 * mail never goes through it. A green relay card in the Sending group would say
 * "healthy" about a component that is not in the path — green because it
 * is unused, which is the wrong thing to tell someone reading a checklist. The
 * outbound origin-leak checks still run; they surface as health dots in the
 * Relay section on the Server tab, where they read as facts about the relay rather
 * than as a verdict on sending.
 *
 * Cost note: the battery (TCP probe, map build, DNS) runs only when a relay
 * exists. A deployment without one pays nothing for these cards.
 *
 * @return array{receiving:?array} A row in InboundEmailSetupCheck's shape.
 */
function admin_mailbox_relay_check_rows(): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));

	$setup_link = array(
		'text' => 'Relay setup is on the Server tab.',
		'link' => array('url' => '/plugins/mailbox/admin/admin_mailbox_server#relay-section',
			'label' => 'Go to relay setup'),
	);

	$row = function ($id, $label, $status, $summary, $detail = '', $fix = null) {
		return array(
			'id' => $id, 'scope' => '', 'layer' => 'relay', 'label' => $label,
			'severity' => InboundEmailSetupCheck::RECOMMENDED, 'status' => $status,
			'summary' => $summary, 'detail' => $detail, 'fix' => $fix, 'recheckable' => true,
		);
	};

	$active = null;
	try {
		$active = MailboxRelay::active();
	} catch (\Throwable $e) {
		// Relay table absent (before update_database) — the same as no relay.
	}

	if ($active === null) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
		if (mailbox_needs_relay()) {
			return array(
				'receiving' => $row('relay.receiving', 'Relay', InboundEmailSetupCheck::FAIL,
					'No relay is enabled, so no mail reaches this site.',
					'This site has no mail server of its own. A relay takes its mail '
					. 'in on a separate server and checks it, and this site collects it from there.', $setup_link),
			);
		}
		return array(
			'receiving' => $row('relay.receiving', 'Relay', InboundEmailSetupCheck::OPTIONAL,
				'No relay — mail is delivered straight to this server.',
				'A relay receives your mail on a separate server, and this server collects it from there, '
				. 'so this server\'s address never appears in public DNS.', $setup_link),
		);
	}

	// The relay speaks only to the receiving side of the mail path: the outbound
	// origin-leak checks describe the provider path, not the relay, and putting
	// them on a card headed "Relay" would claim the relay is doing a job it is
	// not doing. Whether it answers its API is the first fact about receiving.
	$receiving_checks = array('checkRelayReachable', 'checkRelaySpoolDraining', 'checkRelaySpoolHeld', 'checkRelayMapFresh', 'checkOriginHidden');

	$health = admin_mailbox_relay_health();
	$name = trim((string)$active->get('mrl_name')) ?: trim((string)$active->get('mrl_mx_hostname'));
	$enabled = (bool)$active->get('mrl_is_enabled');

	$side = function (array $keys, $id, $ok_summary) use ($health, $row, $name, $enabled, $setup_link) {
		$dots = array();
		foreach ($keys as $key) {
			if (isset($health[$key])) {
				$dots[] = $health[$key];
			}
		}
		if (empty($dots)) {
			return null;   // nothing on this side applies to the chosen mode
		}
		$failing = array();
		$waiting = array();
		$labels  = array();
		foreach ($dots as $dot) {
			$is_pending = !empty($dot['pending']);
			$labels[] = ($is_pending ? '… ' : ($dot['ok'] ? '✓ ' : '✗ ')) . $dot['label'];
			if ($is_pending) {
				$waiting[] = $dot['label'] . ($dot['message'] !== '' ? ' — ' . $dot['message'] : '');
			} elseif (!$dot['ok']) {
				$failing[] = $dot['label'] . ($dot['message'] !== '' ? ' — ' . $dot['message'] : '');
			}
		}
		$detail = implode(' · ', $labels);
		if (!empty($failing)) {
			return $row($id, 'Relay', InboundEmailSetupCheck::FAIL,
				count($failing) === 1
					? $name . ': ' . $failing[0]
					: $name . ': ' . count($failing) . ' checks are failing.',
				$detail . ($failing ? '  ' . implode('  ', $failing) : ''), $setup_link);
		}
		// Converging, not broken: a recent change is queued and the machinery
		// that applies it is alive. A wait, so amber — red here cries wolf at
		// every domain/alias/sender change for one reconcile tick.
		if (!empty($waiting)) {
			return $row($id, 'Relay', InboundEmailSetupCheck::WARN,
				$name . ': ' . $waiting[0], $detail, $setup_link);
		}
		// A disabled relay passes its checks but is not doing its job — the
		// emergency stop left on is worth saying out loud, not colouring green.
		if (!$enabled) {
			return $row($id, 'Relay', InboundEmailSetupCheck::WARN,
				$name . ' is set up but disabled.', $detail, $setup_link);
		}
		return $row($id, 'Relay', InboundEmailSetupCheck::PASS, $ok_summary($name), $detail);
	};

	return array(
		'receiving' => $side($receiving_checks, 'relay.receiving',
			function ($n) { return $n . ' is receiving your mail and handing it to this server.'; }),
	);
}

?>
