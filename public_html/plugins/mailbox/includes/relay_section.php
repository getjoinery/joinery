<?php
/**
 * Mailbox - the Server tab's Relay section (tenant side).
 *
 * Renders the deployment's relay state and every action that moves it toward
 * fronting mail: the relay rows with health, the hosted-slot lifecycle
 * (enroll / refresh / release, ownership-proof state), and the
 * provision-your-own path. Configuration (the relay service connection and
 * outbound mode) lives on the Settings tab; this section points there when
 * the connection is missing. Vars come from admin_mailbox_relay_tenant_vars()
 * and actions post back to the Server tab
 * (admin_mailbox_relay_tenant_actions()).
 *
 * @version 3.2 - an update moving the mail hostname shows the publish box for it (specs/server_rollouts.md D3a)
 * @version 3.1 - a relay on a server the owner already has (specs/server_rollouts.md D4) replaces the by-hand line:
 *                the notice ticked, then the command, the code, the startup-box copy, and Confirm / Not mine for each
 *                server that called; such a relay's Update needs no provider permission
 * @version 3.0 - a relay's runs are server rollouts (specs/server_rollouts.md WP2): a create picks the provider and its
 *                region; the one-time permission is a token for that provider (steps for each), Approve at Linode,
 *                or a cloud account Server Manager holds
 * @version 2.15 - the identity shows as the code people compare (MailboxRelayPin::fingerprint); an update's
 *                modal is tagged so the browser can note it started the update, and a started update
 *                says so to the page; the trust box after an update (specs/relay_update_trust_step.md R1, R3, R4)
 * @version 2.14 - the grant buttons' script is assets/relay_grant.js (no inline script)
 * @version 2.13 - a site container (no mail server of its own) is never told to receive directly
 * @version 2.12 - the relay region defaults to us-east
 * @version 2.11 - a lasting "Last tested" line: the relay's answer and the leak test's result
 * @version 2.10 - while an update re-images the relay, the health line says so instead of failing
 * @version 2.9 - a failed update or creation shows its reason, with Dismiss, while a relay exists
 * @version 2.8 - "Details"; Delete relay only once the relay is disabled, in the Disable button's place
 * @version 2.7 - the last relay action's message shows at the top of the section
 * @version 2.6 - a run waiting for its permission is one line (Continue opens the modal,
 *                Cancel drops it); no Update relay while a run is in flight
 * @version 2.5 - the Linode step (Approve at Linode, or a pasted token) is in the system modal
 *                with the update or the create, so neither starts without it
 * @version 2.4 - no relay-or-direct table: Disable relay / Enable relay, in plain view, decide
 *                it; every confirm here (update, disable, enable, delete) is the system modal
 * @version 2.3 - the section says what the relay is in one sentence, its health in one line
 *                (or the list of what is not healthy), shows its update in plain sight, has one
 *                Test Relay Health button, and carries the relay-or-direct choice that the
 *                "How mail reaches this server" box used to
 * @version 2.2 - a pending health dot renders amber: unmet but converging is
 *                a wait, not a fault
 * @version 2.1 - relay version line and the upgrade affordance, which differs by
 *                what the platform can reach (job / cloud wipe / the customer's
 *                own box / operator-managed shard)
 * @version 2.2 - the ssh era is over: no job form, no Rebuild, no outbound mode
 * @version 2.1 - a relay without a shell (specs/relay_without_a_shell.md): identity pin and
 *                last-ping class in place of tunnel rows, the whole ping behind a disclosure,
 *                Update wording, a Delete confirm that names the machine and the MX, the
 *                no-relay notice with both ways out, and no tunnel-identity gates
 * @version 2.0 - relay scanner health: last answer + Check spam scanning now
 */

/**
 * A single-button action form (hidden inputs + submit only). A confirm is
 * asked in the system modal (JoineryModal, through PublicPageBase::action_button),
 * with $confirm_label on its confirm button.
 */
function mailbox_relay_action_button(int $relay_id, string $action, string $label, string $cls = 'btn-secondary',
		string $confirm = '', string $confirm_label = '', array $extra_hidden = array()): string {
	$options = array(
		'hidden' => array_merge(array('mrl_mailbox_relay_id' => $relay_id, 'action' => $action), $extra_hidden),
		'class'  => 'btn btn-sm ' . $cls,
	);
	if ($confirm !== '') {
		$options['confirm'] = $confirm;
		$options['confirm_label'] = $confirm_label !== '' ? $confirm_label : $label;
		$options['confirm_style'] = ($cls === 'btn-danger') ? 'danger' : 'primary';
	}
	return PublicPageBase::action_button($label, '', $options) . ' ';
}

/**
 * How to make a one-time token at $provider: the numbered steps, the same
 * everywhere they are asked for. '' gives every provider's, each under its name.
 */
function mailbox_relay_token_steps(string $provider = ''): string {
	if ($provider === '') {
		$out = '';
		foreach (ComputeDriverRegistry::providers() as $key => $label) {
			$steps = mailbox_relay_token_steps($key);
			if ($steps !== '') {
				$out .= '<details style="margin-bottom:.5rem;"><summary>How to make a ' . htmlspecialchars($label)
					. ' token</summary>' . $steps . '</details>';
			}
		}
		return $out;
	}
	if ($provider === 'hetzner') {
		return '<ol style="margin:0 0 1rem 1.5rem;padding:0;list-style:decimal;">'
			. '<li style="margin-bottom:.5rem;">Open <a href="https://console.hetzner.cloud/" target="_blank" rel="noopener">'
			. 'console.hetzner.cloud</a> and open the project the server should be in.</li>'
			. '<li style="margin-bottom:.5rem;">Go to <strong>Security</strong>, then <strong>API tokens</strong>, and click '
			. '<strong>Generate API token</strong>.</li>'
			. '<li style="margin-bottom:.5rem;"><strong>Description:</strong> anything — for example, joinery relay.</li>'
			. '<li style="margin-bottom:.5rem;"><strong>Permissions:</strong> <strong>Read &amp; Write</strong>.</li>'
			. '<li style="margin-bottom:.5rem;">Copy the token it shows (Hetzner shows it only once). Hetzner tokens do not '
			. 'expire, so delete it there once the relay is running.</li>'
			. '<li style="margin-bottom:0;">Paste it below and press Start.</li>'
			. '</ol>';
	}
	if ($provider !== 'linode') {
		return '';
	}
	return '<ol style="margin:0 0 1rem 1.5rem;padding:0;list-style:decimal;">'
		. '<li style="margin-bottom:.5rem;">Open <a href="https://cloud.linode.com/profile/tokens" target="_blank" rel="noopener">'
		. 'cloud.linode.com/profile/tokens</a> (sign in to your Linode account if asked).</li>'
		. '<li style="margin-bottom:.5rem;">Click <strong>Create a Personal Access Token</strong>.</li>'
		. '<li style="margin-bottom:.5rem;"><strong>Label:</strong> anything — for example, joinery relay.</li>'
		. '<li style="margin-bottom:.5rem;"><strong>Expiry:</strong> the shortest option in the list.</li>'
		. '<li style="margin-bottom:.5rem;"><strong>Access:</strong> set every row to <strong>No Access</strong>, except '
		. '<strong>Linodes</strong> — set that one to <strong>Read/Write</strong>.</li>'
		. '<li style="margin-bottom:.5rem;">Click <strong>Create Token</strong>, then copy the token it shows '
		. '(Linode shows it only once).</li>'
		. '<li style="margin-bottom:0;">Paste it below and press Start.</li>'
		. '</ol>';
}

/**
 * The permission step in the system modal, for a relay update or a relay
 * create: what is about to happen ($intro_html), then the one-time permission,
 * posted with the act itself (admin_mailbox_relay_take_grant) so nothing starts
 * until it comes: a cloud account Server Manager holds ($accounts, id =>
 * label), Approve at Linode when a Linode OAuth client is configured and the
 * server is at Linode, or a token pasted for the provider ($provider; '' on a
 * create, which shows each provider's steps). Rendered hidden; a
 * [data-relay-grant] button moves it into JoineryModal
 * (mailbox_relay_grant_script). $copy names fields the modal copies from
 * another form on the page when it opens (the create path's hostname,
 * provider and region).
 */
function mailbox_relay_grant_modal($page, string $id, string $intro_html, array $hidden, bool $oauth,
		string $start_label, array $copy = array(), int $update_relay_id = 0, string $provider = '',
		array $accounts = array()): string {
	$oauth = $oauth && ($provider === '' || $provider === 'linode');
	$form = $page->getFormWriter($id . '_form');
	ob_start();
	echo $form->begin_form();
	foreach ($hidden as $name => $value) {
		$form->hiddeninput($name, '', array('value' => (string)$value));
	}
	foreach ($copy as $name) {
		echo '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES) . '" data-copy="'
			. htmlspecialchars($name, ENT_QUOTES) . '">';
	}
	$provider_label = $provider !== '' ? ComputeDriverRegistry::label($provider) : 'your provider';
	$folded = false;
	if ($accounts) {
		echo '<p><strong>Use a cloud account this site already holds.</strong> Its key stays where it is kept; '
			. 'nothing is copied onto this job.</p>';
		$form->dropinput('cloud_account_id', 'Cloud account', array('options' => $accounts));
		echo '<button type="submit" name="grant" value="account" class="btn btn-primary" style="margin-top:.5rem;">'
			. htmlspecialchars($start_label) . ' with this account</button>';
		$folded = true;
	}
	if ($oauth) {
		if ($folded) {
			echo '<details style="margin-top:.75rem;"><summary>Or approve at Linode</summary><div style="margin-top:.75rem;">';
		}
		echo '<p>' . 'Approve the connection at Linode. The approval is used for this one job and never kept.' . '</p>';
		echo '<button type="submit" name="grant" value="oauth" class="btn btn-primary">Approve at Linode</button>';
		if ($folded) {
			echo '</div></details>';
		}
		$folded = true;
	}
	if ($folded) {
		echo '<details style="margin-top:.75rem;"><summary>Or paste an API token</summary><div style="margin-top:.75rem;">';
	} else {
		echo '<p><strong>One approval needed:</strong> a one-time key from ' . htmlspecialchars($provider_label) . '.</p>';
	}
	echo mailbox_relay_token_steps($provider);
	$form->passwordinput('cloud_token', 'API token', array());
	echo '<button type="submit" name="grant" value="token" class="btn btn-primary" style="margin-top:.5rem;">'
		. htmlspecialchars($start_label) . '</button>';
	echo '<p class="text-muted small" style="margin-top:.75rem;">The key is used for this one job and never kept. '
		. 'You can also delete it at ' . htmlspecialchars($provider_label) . ' afterward.</p>';
	if ($folded) {
		echo '</div></details>';
	}
	echo $form->end_form();
	$form_html = ob_get_clean();
	// An update's modal names its relay, so the browser can note on the page
	// the submit lands on that it started this update (relay_grant.js).
	$tag = $update_relay_id > 0 ? ' data-relay-update="' . $update_relay_id . '"' : '';
	return '<div hidden id="' . htmlspecialchars($id, ENT_QUOTES) . '"><div style="max-width:640px;"' . $tag . '>'
		. $intro_html . $form_html . '</div></div>' . mailbox_relay_grant_script();
}

/** The one script behind every [data-relay-grant] button: open its hidden step in the system modal. */
function mailbox_relay_grant_script(): string {
	static $done = false;
	if ($done) {
		return '';
	}
	$done = true;
	return PageScript::src('plugins/mailbox/assets/relay_grant.js');
}

/**
 * The upgrade affordance for one relay, which differs by what the platform can
 * reach — a button where it can act, a sentence where only the customer can.
 *
 * Every route states the downtime before the customer commits. A relay stops
 * accepting mail for the whole rebuild, and while SMTP senders retry for days
 * (so nothing is lost), "your mail server will be offline for several minutes"
 * is a fact somebody may want to act on at 2pm on a Tuesday.
 */
function mailbox_relay_upgrade_control($page, int $relay_id, array $up, bool $oauth = false, string $provider = '',
		array $accounts = array()): string {
	$route = (string)($up['route'] ?? '');
	$sole = $up['sole'] ?? null;
	if ($sole === false && in_array($route, array('cloud', 'brought'), true)) {
		return '<p class="text-danger small" style="margin-top:.5rem;">This relay serves other '
			. 'deployments as well as this one, so it cannot be rebuilt from here — doing so would '
			. 'destroy their mail and their configuration.</p>';
	}

	if ($route === 'hosted') {
		// A tenant cannot wipe a shard they share with strangers, and should not
		// be offered a control implying otherwise. No request button either: a
		// request the operator has no console to see is a message into nothing.
		return '<p class="text-muted small" style="margin-top:.5rem;">This relay is run and upgraded by '
			. 'the relay service operator.</p>';
	}

	if ($route === 'brought') {
		// A server the owner brought: emptied first, then they re-image it at
		// their provider and run a new command there.
		return '<div style="margin-top:.5rem;">' . mailbox_relay_action_button($relay_id, 'relay_upgrade', 'Update relay',
			'btn-warning', 'Update this relay? It is emptied of stored mail first; then this section shows a command. '
			. 'Re-image the server at your provider and run it there. The relay stops accepting mail until it is '
			. 'running again; senders retry.', 'Start the update', $sole === null ? array('shared_ack' => '1') : array())
			. '<span class="text-muted small">Emptied first, then you re-image the server at your provider and run one '
			. 'command on it.</span></div>';
	}

	if ($route === 'manual') {
		// This customer built the box, so they are the one who can act on it —
		// and unlike a cloud relay, they demonstrably have a way in.
		return '<p class="small" style="margin-top:.5rem;">This relay was set up by hand, so this site '
			. 'cannot update it for you: rebuild the machine from a fresh image and run '
			. '<code>provision_relay.sh</code> on it again.</p>';
	}

	// A relay that says outright it serves other deployments is never offered a
	// wipe: the rebuild would destroy their mail and their configuration, and the
	// drain only empties this tenant's own spool.
	$sole = $up['sole'] ?? null;
	if ($sole === false) {
		return '<p class="text-danger small" style="margin-top:.5rem;">This relay serves other '
			. 'deployments as well as this one, so it cannot be rebuilt from here — doing so would '
			. 'destroy their mail and their configuration.</p>';
	}

	// Cloud: the platform can do this, with the customer's one-time approval.
	$queue = $up['queue'] ?? null;
	$warn = '';
	if ($queue !== null && intval($queue) > 0) {
		// Mail Postfix accepted but has not handed to the sealer yet. The drain
		// cannot reach it — the tenant credential cannot read the Postfix queue —
		// so a rebuild destroys it. Stated, not blocked: it is the customer's call.
		$warn = ' <span class="text-danger">' . intval($queue) . ' message(s) are still queued on the '
			. 'relay and would be lost.</span>';
	}

	$confirm = 'Update this relay now? It is drained of stored mail first, then the same server is re-imaged '
		. 'from this site\'s current release and is born again. It stops accepting mail for several minutes — '
		. 'senders retry, so nothing bounces. Its address does not change.';
	$ack = false;
	if ($sole === null) {
		// Too old to answer. The platform will not decide this on the customer's
		// behalf, and will not proceed silently either.
		$confirm = 'This relay is too old to report whether other deployments share it. If it does, '
			. 'rebuilding destroys their mail and their configuration. Continue only if this relay '
			. 'serves this site alone. ' . $confirm;
		$ack = true;
		$warn .= ' <span class="text-danger">This relay cannot report whether others share it — '
			. 'confirm it serves only this site.</span>';
	}

	$hidden = array('mrl_mailbox_relay_id' => $relay_id, 'action' => 'relay_upgrade');
	if ($ack) {
		$hidden['shared_ack'] = '1';
	}
	$modal_id = 'relay-upgrade-' . $relay_id;
	return '<div style="margin-top:.5rem;">'
		. '<button type="button" class="btn btn-sm btn-warning" data-relay-grant="' . $modal_id . '">Update relay</button> '
		. mailbox_relay_grant_modal($page, $modal_id, '<h5>Update this relay</h5><p>' . htmlspecialchars($confirm) . '</p>'
			. ($warn !== '' ? '<p>' . $warn . '</p>' : ''), $hidden, $oauth, 'Start the update', array(), $relay_id,
			$provider, $accounts)
		. '<span class="text-muted small">Drains the relay, then re-images the same server from this site\'s '
		. 'current release. It stops accepting mail for several minutes; senders retry and its address does not '
		. 'change.' . $warn . '</span></div>';
}

/**
 * What a relay row means, in one sentence: mail arrives there and this server
 * collects it, so this server's address stays out of public DNS.
 */
/**
 * A relay run on a server the owner brought, before a server is confirmed
 * (specs/server_rollouts.md D4): the command, the code to paste at its prompt,
 * the copy for a provider's startup box, and each server that has called with
 * the code, with the short code it shows, to confirm or refuse.
 */
function mailbox_relay_brought_box($run): string {
	return ServerRolloutView::broughtBox($run, array(
		'confirm'     => 'relay_brought_confirm',
		'refuse'      => 'relay_brought_refuse',
		'new_command' => 'relay_brought_new_command',
		'cancel'      => 'relay_cloud_cancel',
	), 'the relay setup, and its SSH access is removed');
}

function mailbox_relay_summary(bool $enabled): string {
	return $enabled
		? 'Mail for your domains arrives at this relay first, and this server collects it from there, so this '
			. 'server\'s address never appears in public DNS.'
		: 'This relay is switched off: it does not receive mail for your domains until you enable it.';
}

/**
 * The relay's health in one line: healthy, or the list of what is not. The
 * battery's checks, plus the relay's own last answer about its spam scanner
 * when spam filtering is on. Amber is a wait (converging on the next tick),
 * red a fault.
 */
function mailbox_relay_health_html(array $battery, $relay): string {
	$dot = function (string $color): string {
		return '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . $color
			. ';margin-right:6px;vertical-align:middle;"></span>';
	};
	$issues = array();
	foreach ($battery as $h) {
		if ($h['ok'] && empty($h['pending'])) {
			continue;
		}
		$issues[] = array(!empty($h['pending']) ? $dot('#ffc107') : $dot('#dc3545'), (string)$h['label'], (string)$h['message']);
	}
	if (Globalvars::get_instance()->get_setting('mailbox_spam_filtering_enabled')) {
		$scanner = $relay->lastHealth();
		if ($scanner !== null && ($scanner['state'] ?? '') !== MailboxRelay::HEALTH_OK) {
			$issues[] = array($dot('#dc3545'), 'Spam scanning', (string)($scanner['detail'] ?? ''));
		}
	}
	if (!$issues) {
		return '<p class="mb-2">' . $dot('#28a745') . 'The relay is healthy.</p>';
	}
	$h = '<p class="mb-1">' . (count($issues) === 1 ? 'One thing needs attention:' : count($issues) . ' things need attention:') . '</p>'
		. '<ul class="mb-2" style="list-style:none;padding-left:.25rem;">';
	foreach ($issues as $i) {
		$h .= '<li>' . $i[0] . '<strong>' . htmlspecialchars($i[1]) . '</strong>'
			. ($i[2] !== '' ? ' — ' . htmlspecialchars($i[2]) : '') . '</li>';
	}
	return $h . '</ul>';
}

/** What deleting a (disabled) relay does, said before it happens. */
function mailbox_relay_delete_message($relay): string {
	$machine = (string)$relay->get('mrl_public_ip') ?: ((string)$relay->get('mrl_name') ?: (string)$relay->get('mrl_mx_hostname'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	if (mailbox_needs_relay()) {
		return 'Remove the relay at ' . $machine . '? This site has no mail server of its own, so it receives no '
			. 'mail until you create a new relay and point your domains\' MX records at it.'
			. (((string)$relay->get('mrl_cloud_instance_id') !== '')
				? ' The server itself keeps running, and billing, at your cloud provider until you delete it there.' : '');
	}
	return ((string)$relay->get('mrl_cloud_instance_id') !== '')
		? 'Remove the relay at ' . $machine . ' from your mail setup? The server itself keeps running, and billing, '
			. 'at your cloud provider until you delete it there. If your domains\' MX records still point at it, '
			. 'repoint them at this server and turn its mail listener on, or create a new relay.'
		: 'Remove the relay at ' . $machine . '? If your domains\' MX records still point at it, repoint them at this '
			. 'server and turn its mail listener on, or create a new relay.';
}

/** What disabling the relay does, said before it happens. */
function mailbox_relay_disable_message($relay): string {
	$name = (string)$relay->get('mrl_name') ?: (string)$relay->get('mrl_mx_hostname');
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	if (mailbox_needs_relay()) {
		return 'Stop using the relay ' . $name . '? This site has no mail server of its own, so it stops receiving '
			. 'mail: new mail waits on the relay until you enable it again. The relay keeps running, and billing, '
			. 'at your cloud provider.';
	}
	return 'Stop using the relay ' . $name . '? This server stops collecting mail from it and receives mail '
		. 'directly instead. Your domains\' MX records still point at the relay, so until you point them at this '
		. 'server (the DNS checks will show what to change) and turn this server\'s mail listener back on, new mail '
		. 'waits on the relay. The relay keeps running, and billing, at your cloud provider; you can enable it '
		. 'again at any time.';
}

/** The message the last relay action left (admin_mailbox_relay_flash), once, then forgotten. */
function mailbox_relay_notice_html(): string {
	$notice = $_SESSION['mailbox_relay_notice'] ?? null;
	unset($_SESSION['mailbox_relay_notice']);
	if (!is_array($notice) || (string)($notice['message'] ?? '') === '') {
		return '';
	}
	return '<div class="alert alert-info" role="status" style="margin-bottom:1rem;">'
		. ((string)($notice['title'] ?? '') !== '' ? '<strong>' . htmlspecialchars((string)$notice['title']) . ':</strong> ' : '')
		. htmlspecialchars((string)$notice['message']) . '</div>';
}

/** How long a leak test message may take to come back before the line says it did not. */
const MAILBOX_RELAY_TEST_RETURN_MINUTES = 10;

/**
 * The result of the last Test Relay Health, lasting: when it ran, what the relay
 * answered (reachable, and its spam scanner when spam filtering is on), and the
 * leak test — the message it sent out and back — as waiting, passed, failed, or
 * not back after MAILBOX_RELAY_TEST_RETURN_MINUTES. Empty when never run.
 */
function mailbox_relay_last_test_html($relay): string {
	$tested = trim((string)$relay->get('mrl_last_test_time'));
	if ($tested === '') {
		return '';
	}
	$tested_ts = strtotime($tested . ' UTC');
	$health = $relay->lastHealth();
	$scanning = Globalvars::get_instance()->get_setting('mailbox_spam_filtering_enabled');
	if ($health === null) {
		$answer = 'the relay did not answer';
	} elseif (($health['state'] ?? '') === MailboxRelay::HEALTH_OK) {
		$answer = $scanning ? 'the relay answered and its spam scanning works' : 'the relay answered';
	} else {
		$answer = 'the relay: ' . rtrim((string)($health['detail'] ?? 'did not answer as expected'), '.');
	}

	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailHealth.php'));
	$verdict = InboundEmailHealth::originProbeVerdict();
	$back_ts = ((string)($verdict['checked_time'] ?? '') !== '') ? strtotime($verdict['checked_time'] . ' UTC') : false;
	$ok = (($health['state'] ?? '') === MailboxRelay::HEALTH_OK);
	if ($back_ts !== false && $back_ts >= $tested_ts - 60 && ($verdict['state'] ?? '') === 'passed') {
		$leak = 'the leak test passed (the test message came back at ' . gmdate('H:i', $back_ts) . ' UTC with no trace of this server)';
	} elseif ($back_ts !== false && $back_ts >= $tested_ts - 60 && ($verdict['state'] ?? '') === 'failed') {
		$leak = 'the leak test FAILED: ' . (string)$verdict['message'];
		$ok = false;
	} elseif (time() - $tested_ts < MAILBOX_RELAY_TEST_RETURN_MINUTES * 60) {
		$leak = 'the leak test is waiting for its test message to come back';
	} else {
		$leak = 'the leak test\'s message has not come back after ' . MAILBOX_RELAY_TEST_RETURN_MINUTES
			. ' minutes, so sent mail may not be reaching the relay';
		$ok = false;
	}
	return '<p class="mb-2 small' . ($ok ? ' text-muted' : ' text-danger') . '">Last tested '
		. htmlspecialchars(gmdate('M j, H:i', $tested_ts)) . ' UTC: ' . htmlspecialchars($answer) . '; '
		. htmlspecialchars($leak) . '.</p>';
}

/** Echo the Relay section (one box, anchored #relay-section). */
/**
 * After the run that gave the relay its identity is done, while any of the
 * viewer's mailboxes under it is not pinned to it: the relay's code, and the
 * way to trust it (specs/relay_update_trust_step.md R1). The trust itself runs
 * on the viewer's mail page, where the vault and the relay check live: its
 * popup trusts every mailbox in one press. The box's words come from the
 * browser (relay_trust_box.js): "you started this update" only with the note
 * this browser wrote when it started one, which the server cannot write.
 */
function mailbox_relay_trust_box_html(): string {
	$box = MailboxRelayPin::trustBox((int)SessionControl::get_instance()->get_user_id());
	if ($box === null) {
		return '';
	}
	$addresses = array();
	foreach ($box['mine'] as $m) {
		$addresses[] = htmlspecialchars($m['address']);
	}
	$others = '';
	if ($box['others'] > 0) {
		$others = '<p class="small">' . $box['others'] . ' other ' . ($box['others'] === 1 ? 'person\'s mailbox' : 'people\'s mailboxes')
			. ' will ask ' . ($box['others'] === 1 ? 'its owner' : 'their owners') . ' the next time they open their mail. '
			. 'They can check it with you: read them the code from your provider\'s console, not from this site. '
			. 'It ends in <strong>' . htmlspecialchars(substr($box['code'], -4)) . '</strong>.</p>';
	}
	$code = '<p>Its code: <code>' . htmlspecialchars($box['code']) . '</code>. Your provider\'s console shows the same code '
		. 'on the relay\'s login screen; that is the one check that does not depend on this site.</p>';
	if (!$box['mine']) {
		// An admin with no mailbox of their own under the relay: only what the
		// others will be asked, and the code to read them.
		return '<div class="alert alert-info" data-relay-trust-box-others>'
			. '<p><strong>Your relay has a new identity.</strong></p>' . $code . $others . '</div>';
	}
	return '<div class="alert alert-warning" data-relay-trust-box data-relay-id="' . $box['relay_id']
		. '" data-relay-run="' . $box['run_id'] . '">'
		. '<p><strong>Your relay has a new identity.</strong> '
		. '<span data-relay-trust-words>This site says the relay was rebuilt, and your mailboxes will not trust it until you do. '
		. 'This browser did not start that update, and nothing it holds can confirm what the site says.</span></p>'
		. $code
		. '<p>Your mailboxes: ' . implode(', ', $addresses) . '</p>'
		. $others
		. '<a class="btn btn-primary" href="/profile/mailbox/mailbox">Open my mail to trust it</a>'
		. '</div>'
		. PageScript::src('plugins/mailbox/assets/relay_trust_box.js');
}

function mailbox_relay_section_render($page, array $v): void {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	echo '<div id="relay-section">';
	$page->begin_box(array('title' => 'Relay'));
	echo mailbox_relay_notice_html();
	echo mailbox_relay_trust_box_html();

	// --- relay rows -----------------------------------------------------------
	// One relay per deployment: its name, address and state; one sentence on
	// what that means; its health in a line; its update when it is behind. The
	// technical facts and the rarer actions live behind a disclosure.
	if (empty($v['relays'])) {
		if (!empty($v['mx_points_at_gone_relay'])) {
			// The world still sends mail to a relay this deployment no longer
			// has. Neither way out is taken automatically - both change where
			// the world sends mail - so both are offered, in one place.
			echo '<p class="text-danger"><strong>Mail is addressed to a relay this deployment no longer has.</strong> '
				. 'The cutover is recorded complete, so your domains\' MX records point at a relay, and no relay is '
				. 'enabled here. '
				. (mailbox_site_has_mail_server()
					? 'Two ways out: create a relay below (its address becomes the new MX target), or '
						. 'repoint every hosted domain\'s MX at this server and turn its mail listener back on in the '
						. 'Local mail listener box.'
					: 'Create a relay below; its address becomes the new MX target.')
				. '</p>';
		}
		echo '<p>' . htmlspecialchars(mailbox_needs_relay()
			? 'This site has no mail server of its own, so it receives mail only through a '
				. 'relay. None is set up yet; until one is, mail cannot reach it.'
			: (mailbox_receive_mode() === 'relay'
			? 'This server is set up to receive through a relay, but none is set up yet. Until one is, mail cannot reach it.'
			: 'No relay: mail comes straight to this server. A relay would take mail in first and keep this server\'s '
				. 'address out of public DNS.')) . '</p>';
	} else {
		foreach ($v['relays'] as $row) {
			$relay = $row['model'];
			$enabled = (bool)$relay->get('mrl_is_enabled');
			$rid = (int)$relay->key;
			$name = (string)$relay->get('mrl_name') ?: (string)$relay->get('mrl_mx_hostname');
			$up = is_array($row['upgrade'] ?? null) ? $row['upgrade'] : array();

			echo '<div style="margin-bottom:1rem;">';
			echo '<div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;">';
			echo '<strong>' . htmlspecialchars($name) . '</strong>'
				. '<span class="text-muted">(' . htmlspecialchars((string)$relay->get('mrl_public_ip')) . ')</span>'
				. ($enabled ? '<span class="badge badge-success">Enabled</span>'
					: '<span class="badge badge-secondary">Disabled</span>');
			echo '</div>';
			echo '<p class="mt-2 mb-2">' . htmlspecialchars(mailbox_relay_summary($enabled)) . '</p>';

			// Health only for the active relay: the battery resolves the active
			// relay internally, so it would say nothing true about another row.
			// While an update re-images the relay, it answers with a new identity
			// (or not at all) until its birth report lands: that is the update
			// under way, not a fault, so the health line says so.
			$rebuilding = !empty($v['cloud_run']) && $v['cloud_run']->isLive()
				&& (string)$v['cloud_run']->get('sro_kind') === 'upgrade'
				&& in_array((string)$v['cloud_run']->get('sro_status'), array('rebuilding', 'reimaging', 'booting', 'provisioning', 'switching'), true);
			if ($rebuilding) {
				echo '<p class="mb-2">The relay is being updated. Its health shows here again once it reports in.</p>';
			} elseif (is_array($row['health'])) {
				echo mailbox_relay_health_html($row['health'], $relay);
				echo mailbox_relay_last_test_html($relay);
			}

			// The update, where it can be seen: a relay behind this site's
			// release says so and offers the way to move it.
			$run_in_flight = !empty($v['cloud_run']) && $v['cloud_run']->isLive();
			if ((!empty($up['offers']) && !$run_in_flight) || ($up['route'] ?? '') === 'hosted') {
				if (!empty($up['offers'])) {
					echo '<p class="mb-1">' . htmlspecialchars((string)$up['describe']) . '</p>';
				}
				$relay_provider = (string)$relay->get('mrl_cloud_provider');
				echo mailbox_relay_upgrade_control($page, $rid, $up, !empty($v['cloud_oauth_configured']), $relay_provider,
					(array)($v['cloud_accounts_by_provider'][$relay_provider] ?? array()));
			}

			echo '<details style="margin-top:.75rem;"><summary class="small">Details</summary>';
			echo '<div style="margin-top:.5rem;">';
			echo '<table class="table" style="max-width:560px;"><tbody>';
			if ($relay->usesRelayApi()) {
				echo '<tr><th style="width:45%;">Identity (as your devices show it)</th><td><code>'
					. htmlspecialchars(MailboxRelayPin::fingerprint((string)$relay->get('mrl_identity_public_key'))) . '</code></td></tr>';
				$failure = trim((string)$relay->get('mrl_last_health_failure'));
				echo '<tr><th>Last ping</th><td>' . ($failure === ''
					? '<span class="text-success">answered</span>'
					: '<span class="text-danger">' . htmlspecialchars($failure) . '</span> — '
						. htmlspecialchars(RelayClient::describeFailure($failure))) . '</td></tr>';
			} else {
				echo '<tr><th style="width:45%;">Identity pin</th><td><span class="text-danger">none — this row predates the relay API '
					. 'and cannot be reached; create a new relay and delete it</span></td></tr>';
			}
			echo '<tr><th>Address-list version</th><td>v' . (int)$relay->get('mrl_map_version') . '</td></tr>';
			echo '<tr><th>Last address-list push</th><td>' . (htmlspecialchars((string)$relay->get('mrl_last_push_time')) ?: '—') . '</td></tr>';
			echo '<tr><th>Last mail pull</th><td>' . (htmlspecialchars((string)$relay->get('mrl_last_pull_time')) ?: '—') . '</td></tr>';
			// Spam scanning is the one relay capability stored mail cannot confirm,
			// so the relay's own last answer is shown here as a fact about the relay.
			$scanner = $relay->lastHealth();
			echo '<tr><th>Spam scanning</th><td>'
				. ($scanner === null ? '<span class="text-muted">Not asked yet</span>'
					: htmlspecialchars((string)$scanner['detail'])
						. ' <span class="text-muted">(' . htmlspecialchars((string)$scanner['checked_time']) . ' UTC)</span>')
				. '</td></tr>';
			if ($up !== array()) {
				echo '<tr><th>Relay version</th><td>' . htmlspecialchars((string)$up['describe']) . '</td></tr>';
			}
			$last_test = mailbox_relay_last_test_html($relay);
			echo '<tr><th>Last health test</th><td>' . ($last_test !== ''
				? strip_tags($last_test, '') : '<span class="text-muted">Not run yet</span>') . '</td></tr>';
			echo '</tbody></table>';
			// Health is the only window into a relay without a shell: every group
			// the relay reported, as it reported it, behind a disclosure.
			if ($relay->usesRelayApi() && $scanner !== null && is_array($scanner['ping'] ?? null)) {
				echo '<details style="margin-bottom:.5rem;"><summary>Everything the relay reported at its last ping</summary>'
					. '<pre style="max-height:24rem;overflow:auto;font-size:.8rem;">'
					. htmlspecialchars(json_encode($scanner['ping'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
					. '</pre></details>';
			}
			echo '</div></details>';
			echo '</div>';
		}
	}

	// One check, on demand: a fresh answer from the relay (its spam scanner
	// included) and the out-and-back leak probe. A relay that scans and finds
	// nothing looks exactly like one whose scanner is dead, so the only way to
	// tell is to ask it. Beside it, the one switch: stop using the relay, or
	// use it again, which is also how this server's receive mode is chosen
	// (relay_admin.php).
	if (!empty($v['relays'])) {
		echo '<div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.5rem;">';
		if (!empty($v['has_active_relay'])) {
			echo PublicPageBase::action_button('Test Relay Health', '', array(
				'hidden' => array('action' => 'relay_health_check'), 'class' => 'btn btn-sm btn-outline-secondary'));
		}
		foreach ($v['relays'] as $row) {
			$relay = $row['model'];
			if ((bool)$relay->get('mrl_is_enabled')) {
				echo mailbox_relay_action_button((int)$relay->key, 'disable', 'Disable relay', 'btn-outline-danger',
					mailbox_relay_disable_message($relay), 'Disable relay');
			} else {
				// Disabled: use it again, or remove it for good — Delete is
				// offered only here, once the relay no longer carries mail.
				echo mailbox_relay_action_button((int)$relay->key, 'enable', 'Enable relay', 'btn-primary',
					'Use this relay again? This server starts collecting your domains\' mail from it and sends it the '
					. 'address list, and your domains\' DNS checks expect their MX records to point at the relay.', 'Enable relay');
				echo mailbox_relay_action_button((int)$relay->key, 'delete', 'Delete relay', 'btn-danger',
					mailbox_relay_delete_message($relay), 'Delete relay');
			}
		}
		echo '</div>';
	}

	// --- hosted relay slot (gated off until the fleet launches) ---------------
	if (mailbox_hosted_relay_offered()) {
	echo '<h5 class="mt-3">Hosted relay</h5>';
	if (empty($v['fleet_configured'])) {
		echo '<p>Rent a spot on a relay service instead of running your own. Add the service connection on the '
			. '<a href="/plugins/mailbox/admin/admin_mailbox_settings">Settings tab</a>, then enroll here.</p>';
	} elseif ($v['fleet_error'] !== '') {
		echo '<p class="text-danger">' . htmlspecialchars($v['fleet_error']) . '</p>';
	} elseif (is_array($v['fleet_status']) && empty($v['fleet_status']['enrolled'])) {
		echo mailbox_relay_action_button(0, 'fleet_enroll', 'Enroll for a hosted relay slot', 'btn-primary');
	} elseif (is_array($v['fleet_status'])) {
		$coords = $v['fleet_status']['coordinates'] ?? array();
		echo '<p><strong>Slot:</strong> ' . htmlspecialchars((string)($coords['slug'] ?? ''))
			. ' — <strong>' . htmlspecialchars((string)($coords['status'] ?? '')) . '</strong></p>';
		echo '<p><strong>Point every hosted domain\'s MX at:</strong> '
			. PublicPageBase::copy_field((string)($coords['mx_hostname'] ?? '')) . '</p>';

		// Ownership proofs — read-only state. Challenges are filed and
		// re-verified automatically; each domain's checks above carry the
		// publishable record as a normal DNS row.
		$claims = is_array($v['fleet_status']['claims'] ?? null) ? $v['fleet_status']['claims'] : array();
		if (!empty($claims)) {
			echo '<h6>Ownership proofs</h6>';
			echo '<table class="table"><thead><tr>'
				. '<th>Domain</th><th>Status</th><th>TXT record</th>'
				. '</tr></thead><tbody>';
			foreach ($claims as $claim) {
				$proven = ((string)$claim['status'] === 'verified');
				echo '<tr>';
				echo '<td>' . htmlspecialchars((string)$claim['domain']) . '</td>';
				echo '<td>' . ($proven
					? '<span class="badge badge-success">Proven</span>'
					: '<span class="badge badge-secondary">Awaiting DNS record</span>') . '</td>';
				echo '<td>' . ($proven ? '—'
					: '<code>' . htmlspecialchars((string)$claim['txt_host']) . '</code> = '
						. PublicPageBase::copy_field((string)$claim['txt_value'])) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		echo mailbox_relay_action_button(0, 'fleet_refresh', 'Refresh', 'btn-secondary');
		echo mailbox_relay_action_button(0, 'fleet_release', 'Release slot', 'btn-danger',
			'Release this hosted relay slot? Point your MX elsewhere first.');
	}
	} // hosted relay gate

	// --- run your own ---------------------------------------------------------
	// One relay per deployment: once a relay row exists, the get-one paths
	// disappear. The block still renders while a cloud act (provision retry,
	// destroy) is in flight — its credential/progress step lives here.
	$cloud_run_live = !empty($v['cloud_run']) && $v['cloud_run']->isLive();
	// A failed update of an existing relay: say so, with the reason, until it is
	// dismissed. Without this, a failed run left the section showing only
	// "running version 3.0", as if nothing had been tried.
	if (!empty($v['relays']) && !empty($v['cloud_run']) && (string)$v['cloud_run']->get('sro_status') === 'failed') {
		$failed_kind = ((string)$v['cloud_run']->get('sro_kind') === 'upgrade') ? 'The last relay update' : 'The last relay creation';
		echo '<div class="alert alert-danger" role="alert" style="margin-top:1rem;"><strong>' . $failed_kind
			. ' did not finish.</strong> ' . htmlspecialchars((string)$v['cloud_run']->get('sro_error'))
			. ' ' . mailbox_relay_action_button(0, 'relay_cloud_dismiss', 'Dismiss', 'btn-secondary') . '</div>';
	}
	if (empty($v['relays']) || $cloud_run_live) {
	$live_is_upgrade = $cloud_run_live && (string)$v['cloud_run']->get('sro_kind') === 'upgrade';
	echo '<h5 class="mt-3">' . ($live_is_upgrade ? 'Relay update' : ($cloud_run_live ? 'New relay' : 'Run your own relay')) . '</h5>';
	{
		// The cloud path: this deployment creates the relay in the customer's
		// own cloud account and the relay builds itself from first-boot
		// user-data, then reports in over HTTPS (specs/relay_without_a_shell.md).
		// Nothing on this box has to be prepared first: the deployment's relay
		// client identity is minted when the run starts.
		$run = $v['cloud_run'] ?? null;
		$run_status = $run ? (string)$run->get('sro_status') : '';
		$status_lines = array(
			'ready'          => 'Creating the server in your account…',
			'creating'       => 'Creating the server in your account…',
			'draining'       => 'Emptying the relay\'s spool before it is re-imaged…',
			'rebuilding'     => 'Re-imaging the relay from the current release…',
			'reimaging'      => 'Re-imaging the relay from the current release…',
			'waiting'        => 'Waiting for the command to be run on your server…',
			'confirming'     => 'A server has called with the code…',
			'switching'      => 'The new relay server has reported in. Emptying the old one and moving its address to the new one…',
			'handing_over'   => 'The new relay server is receiving mail. Waiting for its name to move to it before the old one is deleted:',
			'booting'        => 'Server created in your account — waiting for it to boot…',
			'provisioning'   => 'The new server is building itself and will report in when it is done (several minutes)…',
		);

		if ($run !== null && $run->isLive()) {
			if ((string)$run->get('sro_target') === 'brought' && in_array($run_status, array('waiting', 'confirming'), true)) {
				echo mailbox_relay_brought_box($run);
			} elseif ($run_status === 'awaiting_grant') {
				// A run opened without its permission (an older page, or an
				// Approve at Linode not finished): one line here, and the
				// permission itself only ever in the modal.
				$is_upgrade = ((string)$run->get('sro_kind') === 'upgrade');
				$run_provider = (string)$run->get('sro_provider');
				$run_provider_label = htmlspecialchars(ComputeDriverRegistry::label($run_provider));
				echo '<p>' . ($is_upgrade ? 'An update of this relay is waiting for your ' . $run_provider_label . ' approval.'
					: 'A new relay is waiting for your ' . $run_provider_label . ' approval.') . ' Nothing has started yet.</p>';
				echo '<div style="display:flex;gap:.5rem;flex-wrap:wrap;">'
					. '<button type="button" class="btn btn-sm btn-primary" data-relay-grant="relay-resume">Continue</button> '
					. mailbox_relay_action_button(0, 'relay_cloud_dismiss', 'Cancel', 'btn-secondary')
					. '</div>';
				echo mailbox_relay_grant_modal($page, 'relay-resume', $is_upgrade
						? '<h5>Update this relay</h5><p>The relay is drained of stored mail first, then the same server is '
							. 're-imaged from this site\'s current release. It stops accepting mail for several minutes; senders '
							. 'retry, and its address does not change.</p>'
						: '<h5>Create a relay</h5><p>This creates one small server (1 GB) in your ' . $run_provider_label
							. ' account, billed to you, and builds the relay on it automatically.</p>',
					array('action' => 'relay_cloud_token'), !empty($v['cloud_oauth_configured']),
					$is_upgrade ? 'Start the update' : 'Start', array(),
					$is_upgrade ? intval($run->field('relay_id')) : 0, $run_provider,
					(array)($v['cloud_accounts_by_provider'][$run_provider] ?? array()));
			} else {
				// A started update says so, for the browser that pressed Start
				// the update to note it (relay_grant.js).
				// Only for the person who started it: a refused Start lands here
				// beside someone else's run and must not note it (reviewer2 B3).
				if ((string)$run->get('sro_kind') === 'upgrade'
						&& intval($run->get('sro_usr_user_id_started')) === intval(SessionControl::get_instance()->get_user_id())) {
					echo '<span hidden data-relay-update-started="' . intval($run->field('relay_id'))
						. '" data-relay-run="' . intval($run->key) . '"></span>' . mailbox_relay_grant_script();
				}
				echo '<p>⏳ ' . htmlspecialchars($status_lines[$run_status] ?? $run_status)
					. ' <a href="">Refresh</a></p>';
				if ((string)$run->get('sro_error') !== '') {
					// While the name moves, what it waits for is the owner's next step.
					echo '<p class="' . ($run_status === 'handing_over' ? '' : 'text-muted small') . '">'
						. htmlspecialchars((string)$run->get('sro_error')) . '</p>';
				}
				// The name to move, published from here where this site has a
				// driver for the zone's DNS host (the run's own plan).
				if ($run_status === 'handing_over' && !empty($v['name_move_box'])) {
					require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
					dns_publish_box_render($page, $v['name_move_box'], 'Move the mail hostname to the new server', 'nested');
				}
				// A waiting update can be stopped: draining has touched nothing,
				// and a name move keeps both servers.
				if (in_array($run_status, array('draining', 'handing_over'), true)
						|| ($run_status === 'provisioning' && (string)$run->get('sro_target') === 'brought')) {
					echo mailbox_relay_action_button(0, 'relay_cloud_cancel', 'Cancel the update', 'btn-secondary',
						$run_status === 'draining'
							? 'Stop this update? Nothing on the relay has been changed yet.'
							: ($run_status === 'provisioning'
								? 'Stop waiting for this server? It is left as it is; re-image it before trying again.'
								: 'Stop this update? The relay stays on the new server, and the old one is kept for you to delete '
									. 'at the provider once the mail hostname points at the new address.'), 'Cancel');
				}
			}
		} else {
			if ($run !== null && $run_status === 'failed') {
				echo '<p class="text-danger">' . htmlspecialchars((string)$run->get('sro_error')) . '</p>';
				echo mailbox_relay_action_button(0, 'relay_cloud_dismiss', 'Dismiss', 'btn-secondary');
			}

			$cform = $page->getFormWriter('relay_cloud');
			echo '<div id="relay-create-fields">';
			echo $cform->begin_form();
			$cform->hiddeninput('action', '', array('value' => 'relay_cloud_begin'));
			$cform->textinput('cloud_mail_hostname', 'Mail hostname', array(
				'placeholder' => 'mx.example.com',
				'helptext'    => 'The DNS name your domains\' mail will be addressed to. Pick a name in a zone you control.',
			));
			// Which provider, and where: each provider's regions show when it is
			// picked. The plan is the provider's smallest a relay runs on.
			$providers = (array)($v['cloud_providers'] ?? array('linode' => 'Linode'));
			$region_fields = array();
			foreach (array_keys($providers) as $key) {
				$region_fields[] = 'cloud_region_' . $key;
			}
			$rules = array();
			foreach (array_keys($providers) as $key) {
				$rules[$key] = array('show' => array('cloud_region_' . $key),
					'hide' => array_values(array_diff($region_fields, array('cloud_region_' . $key))));
			}
			$cform->dropinput('cloud_provider', 'Cloud provider', array(
				'value'   => isset($providers['linode']) ? 'linode' : (string)array_key_first($providers),
				'options' => $providers,
				'visibility_rules' => $rules,
				'helptext' => 'Where the relay\'s server is made, in your own account there.',
			));
			foreach (array_keys($providers) as $key) {
				$choices = ComputeDriverRegistry::regionChoices($key);
				if (!$choices) {
					$cform->hiddeninput('cloud_region_' . $key, '', array('value' => ''));
					continue;
				}
				$cform->dropinput('cloud_region_' . $key, 'Region', array(
					'value'   => ComputeDriverRegistry::DEFAULT_REGIONS[$key] ?? (string)array_key_first($choices),
					'options' => $choices,
				));
			}
			// The button opens the permission step with the hostname, provider
			// and region in it.
			echo '<button type="button" class="btn btn-primary" data-relay-grant="relay-create" data-copy-from="relay-create-fields">'
				. 'Create the relay in my cloud account</button>';
			echo $cform->end_form();
			echo '</div>';
			echo mailbox_relay_grant_modal($page, 'relay-create',
				'<h5>Create a relay</h5><p>This creates one small server (1 GB) in your cloud account, billed to you, '
				. 'and builds the relay on it automatically. It takes several minutes and reports in here when it is done.</p>'
				. '<p>No Linode account yet? <a href="https://www.linode.com/lp/refer/?r=f89d0c9308eeef26368cc67356eb8fa81365d488" '
				. 'target="_blank" rel="noopener">Sign up with this link</a> to receive two months of hosting free.</p>',
				array('action' => 'relay_cloud_begin'), !empty($v['cloud_oauth_configured']), 'Start',
				array_merge(array('cloud_mail_hostname', 'cloud_provider'), $region_fields), 0, '',
				(array)($v['cloud_accounts'] ?? array()));
			echo '<p class="text-muted small">Creates one small server (1 GB) in your cloud account, billed to you, and '
				. 'builds the relay on it automatically. It can be resized later at the provider if ever needed.</p>';
		}

		// A server the owner already has, at any provider (D4): one command.
		if (empty($v['relays']) && !$cloud_run_live) {
			echo '<h6 class="mt-3">Or on a server you already have</h6>';
			echo '<p class="small">Any fresh Ubuntu 26.04 server with a public address of its own, at any provider. This '
				. 'section then shows one command to run on it as root.</p>';
			$notice = (new RelayRolloutPayload())->beforeCommandNotice();
			$bform = $page->getFormWriter('relay_brought');
			echo $bform->begin_form();
			$bform->hiddeninput('action', '', array('value' => 'relay_brought_begin'));
			$bform->textinput('brought_mail_hostname', 'Mail hostname', array('placeholder' => 'mx.example.com'));
			echo '<p class="small"><strong>Before you go on:</strong> ' . htmlspecialchars($notice) . '</p>';
			$bform->checkboxinput('brought_ack', 'I understand, and this server is used for nothing else', array('checked' => false));
			$bform->submitbutton('btn_relay_brought', 'Show the command', array('class' => 'btn btn-secondary'));
			echo $bform->end_form();
		}
	}
	} // get-a-relay gate (one relay per deployment)

	$page->end_box();

	// The "Local mail listener" box (specs/mailbox_listener_decommission.md):
	// present whenever a live relay row exists — or a decommission is recorded,
	// so the Restore path never strands.
	if (!empty($v['listener'])) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/listener_admin.php'));
		mailbox_listener_box_render($page, $v['listener']);
	}

	echo '</div>';
}
?>
