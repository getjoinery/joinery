<?php
/**
 * Logic for the Inbound Email Settings tab.
 *
 * Server-wide CHOICES — which stack receives mail, which route sends it, spam
 * filtering, forwarding limits, the forwarded-From display, and retention and
 * storage caps. Distinct from the Server tab, which owns provisioning, server
 * identity and the health run: Server is where you check whether things work.
 * One POST saves the whole form; values are read back fresh on the redirect. A
 * refused save draws the form again with what was typed.
 *
 * @version 1.10 - every number the page draws is saved: five of the retention box were dropped, and the page said
 *   saved; a number never set is drawn empty, not as 0
 * @version 1.9 - a refused save keeps what was typed
 * @version 1.8 - a site container with no relay yet says it receives through one
 * @version 1.7 - learning is offered everywhere filing is on (no scanner-presence clamp); the
 *   learning progress line (spam_learning_in_core.md)
 * @version 1.6 - the relay secret is forwarded only when posted: a locked stored secret is absent, which keeps it
 * @changelog 1.5
 */
function admin_mailbox_settings_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/settings_class.php'));

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();

	$base = '/plugins/mailbox/admin/admin_mailbox_settings';

	// The settings this page owns. Booleans render as checkboxes; integers as
	// number inputs clamped to a sensible floor.
	$bool_keys = array(
		'mailbox_spam_filtering_enabled',
		'mailbox_spam_learning_enabled',
		'mailbox_from_show_via',
	);
	// The page draws the whole retention group, so the group says what is saved.
	$number_keys = array_merge(array(
		'mailbox_forwarding_max_destinations',
		'mailbox_forwarding_rate_limit_per_alias',
		'mailbox_forwarding_rate_limit_per_domain',
		'mailbox_forwarding_rate_limit_window',
	), SettingsFieldRenderer::namesFor('retention', 'mailbox'));

	if (!empty($input['save_settings']) && LibraryFunctions::isFormSubmission()) {   // a save is a posted form, never a link
		// What the form posted, never the page's address: every value below is
		// trimmed or turned into 0 or 1 before SettingsWriter sees it, and it
		// tells an address's name by its value.
		$input = SettingsWriter::posted($input);
		// This page decides WHICH settings a given deployment gets to change —
		// a box that did not render contributes nothing, and a disabled control
		// must not be read as "off". Deciding what a value has to look like is
		// not this page's job: the rules live on the declarations in
		// plugin.json and are enforced by SettingsWriter, so the Plugin
		// Settings tab holds the same values to the same rules.
		$to_write = array();

		// Unchecked checkboxes are absent from the POST → '0'.
		foreach ($bool_keys as $k) {
			$to_write[$k] = empty($input[$k]) ? '0' : '1';
		}

		foreach ($number_keys as $k) {
			if (array_key_exists($k, $input)) {
				$to_write[$k] = trim((string)$input[$k]);
			}
		}

		// Relay configuration — saved only when its box rendered (the fields
		// are absent otherwise, and absence must not blank stored values).
		if (array_key_exists('mailbox_fleet_service_url', $input)) {
			$to_write['mailbox_fleet_service_url'] = trim((string)$input['mailbox_fleet_service_url']);
			$to_write['mailbox_fleet_api_public_key'] = trim((string)($input['mailbox_fleet_api_public_key'] ?? ''));
			// A stored secret is a locked field and is not posted, which
			// SettingsWriter reads as "keep"; forward it only when it came, so
			// absent stays absent rather than turning into a blank "remove".
			if (array_key_exists('mailbox_fleet_api_secret_key', $input)) {
				$to_write['mailbox_fleet_api_secret_key'] = $input['mailbox_fleet_api_secret_key'];
			}
		}

		// How mail ARRIVES, saved beside how it leaves. Validated against the
		// registry rather than trusted: the options are resolved from it at render
		// time, so a value naming no installed provider could only come from a
		// hand-made POST, and storing it would leave the deployment with no
		// working receive path at all.
		if (array_key_exists('mailbox_provider', $input)) {
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundProviderRegistry.php'));
			$provider_key = trim((string)$input['mailbox_provider']);
			if ($provider_key !== '' && InboundProviderRegistry::get($provider_key) !== null) {
				$to_write['mailbox_provider'] = $provider_key;
			}
		}

		$outbound_note = '';

		require_once(PathHelper::getIncludePath('includes/SettingsWriter.php'));
		$write = SettingsWriter::write($to_write, array(
			'page'   => 'admin_mailbox_settings',
			'source' => 'mailbox',
		));
		SettingsWriter::reportTo($write, '~/plugins/mailbox/admin/~');

		if (empty($write['errors'])) {
			$session->save_message(new DisplayMessage(
				'Settings saved.' . $outbound_note, 'Saved', '~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
			return LogicResult::redirect($base);
		}
	}

	// Current values for the form.
	$values = array();
	foreach ($bool_keys as $k) {
		$values[$k] = (string)$settings->get_setting($k) === '1';
	}
	foreach ($number_keys as $k) {
		$values[$k] = (string)$settings->get_setting($k);
	}

	// Relay configuration state. The connection box renders once the
	// deployment's receive mode is relay (or a connection/relay already
	// exists); the outbound box only once a relay is active.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
	$fleet_url = trim((string)$settings->get_setting('mailbox_fleet_service_url'));
	$values['mailbox_fleet_service_url']    = $fleet_url;
	$values['mailbox_fleet_api_public_key'] = trim((string)$settings->get_setting('mailbox_fleet_api_public_key'));
	$fleet_secret_set = trim((string)$settings->get_setting('mailbox_fleet_api_secret_key')) !== '';
	// The connection box is hosted-relay-only, so it is also gated behind the
	// hosted offering's launch flag.
	$show_relay_config = mailbox_hosted_relay_offered()
		&& ((mailbox_receive_mode() === 'relay')
			|| mailbox_receive_relay_exists() || $fleet_url !== '');

	// Where spam scanning happens is shown, not asked — it follows from the
	// provider and topology already configured. Learning happens here, on every
	// deployment, so it is always offered while filing is on; the line under it
	// says how far the filter is from voting.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxSpamPolicy.php'));
	$upstream = MailboxSpamPolicy::upstreamScanner();
	$learning_progress = '';
	if (!MailboxSpamPolicy::filingEnabled()) {
		$scanner_state = 'Spam filing is off, so nothing is being moved out of the inbox. '
			. 'Every message still records its SPF, DKIM and DMARC results, so turning it '
			. 'on takes effect on the next message.';
	} else {
		switch ($upstream) {
			case 'provider':
				$scanner_state = 'Your email provider scans mail before it reaches this server.';
				break;
			case 'relay':
				$scanner_state = (mailbox_needs_relay() && !mailbox_receive_relay_exists())
					? 'This site receives mail through a relay, which scans it before it reaches this site. '
						. 'None is set up yet.'
					: 'Your relay scans mail before it reaches this server.';
				break;
			default:
				$scanner_state = 'This server receives mail directly, and its own scanner checks it on the way in.';
		}
		$scanner_state .= ' This server then decides: replies to your mail, your contacts and people you'
			. ' write to stay in the inbox, and what you mark as spam or not spam teaches its filter.';
		if (MailboxSpamPolicy::learningEnabled()) {
			try {
				$progress = SpamBayes::progress();
				if ($progress['voting']) {
					$learning_progress = sprintf('The filter has learned from %d spam and %d not-spam messages and is voting.',
						$progress['spam'], $progress['ham']);
				} else {
					$need = array();
					if ($progress['need_spam'] > 0) {
						$need[] = $progress['need_spam'] . ' more spam';
					}
					if ($progress['need_ham'] > 0) {
						$need[] = $progress['need_ham'] . ' more not-spam';
					}
					$learning_progress = sprintf('The filter has learned from %d spam and %d not-spam messages. '
						. 'It needs %s examples before it votes; until then the scanner decides.',
						$progress['spam'], $progress['ham'], implode(' and ', $need));
				}
			} catch (\Throwable $e) {
				// The corpus table is missing until update_database has run.
				$learning_progress = '';
			}
		}
	}

	// The active inbound provider, and — when it is a webhook one — the URL that
	// provider has to POST to. That URL is useless without the provider set, so
	// it belongs beside the control that sets it rather than a tab away.
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundProviderRegistry.php'));
	// active() answers with the CLASS; the key is the stored setting, defaulted
	// the same way the registry defaults it.
	$active_provider_key = trim((string)$settings->get_setting('mailbox_provider'));
	if ($active_provider_key === '' || InboundProviderRegistry::get($active_provider_key) === null) {
		$active_provider_key = 'postfix';
	}
	$active_provider = InboundProviderRegistry::get($active_provider_key);
	$webhook_url = '';
	if ($active_provider && $active_provider::isWebhook()) {
		$scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
		$host = $_SERVER['HTTP_HOST'] ?? '';
		if ($host !== '') {
			$webhook_url = $scheme . '://' . $host . '/ajax/inbound_email_webhook?provider='
				. rawurlencode($active_provider_key);
		}
	}

	return LogicResult::render(array(
		'session'                 => $session,
		'base'                    => $base,
		'values'                  => $values,
		'active_provider_key'     => $active_provider_key,
		'webhook_url'             => $webhook_url,
		'show_relay_config'       => $show_relay_config,
		'fleet_secret_set'        => $fleet_secret_set,
		'has_active_relay'        => (MailboxRelay::active() !== null),
		'scanner_state'           => $scanner_state,
		'learning_progress'       => $learning_progress,
	));
}

?>
