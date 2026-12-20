<?php
/**
 * Logic for the Inbound Email Server tab.
 *
 * Everything that belongs to the whole mail server rather than one mailbox or
 * domain: the relay (whether one takes this server's mail in, its health, its
 * lifecycle), this server's mail hostname and public IP, and the full health
 * run across every hosted domain. Nothing here needs a mailbox chosen first,
 * so the tab opens straight onto it. Setup for one mailbox or domain is the
 * Setup tab (admin_mailbox_setup_logic.php).
 *
 * POST actions: the relay's actions (relay_admin.php), saving the mail
 * hostname / public IP, and the one-click fixes a check row carries
 * (setup_fix_actions.php). Each redirects so the next render reads fresh state.
 *
 * @version 1.4 - the publish box also offers a relay's own name at its address while the name does not point there,
 *                as on a relay's first birth
 * @version 1.3 - a mail hostname that is not a host name is refused, not saved (specs/no_plugin_root.md B4)
 * @version 1.2 - the publish box for an update that moves the relay's mail hostname to a new server
 * @version 1.1 - saving a new mail hostname runs the mail setup again (B11), so the mail server takes the name
 * @version 1.0
 */
function admin_mailbox_server_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/receive_mode.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/relay_admin.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/setup_fix_actions.php'));
	require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));

	$session  = SessionControl::get_instance();
	$settings = Globalvars::get_instance();
	$base     = '/plugins/mailbox/admin/admin_mailbox_server';

	// Every action is a form submit (POST). A GET must reach none of them: a
	// link could otherwise enable the relay or rewrite the mail identity.
	$posted = LibraryFunctions::isFormSubmission() ? $input : array();

	// The publish box for the relay's mail hostname: an update that moves the
	// name to its new server (ServerRollout::nameMovePlan()), or a relay whose
	// name does not point at it yet. Its buttons are handled first.
	$relay_name_plan = function () {
		$run = admin_mailbox_relay_live_run();
		return $run !== null ? $run->nameMovePlan() : admin_mailbox_relay_address_plan();
	};
	$relay_name_return = $base . '#relay-section';
	$dns_redirect = DnsPublishBox::handle($input, $relay_name_plan, $relay_name_return);
	if ($dns_redirect !== null) {
		return $dns_redirect;
	}

	// Relay actions (lifecycle, provisioning, hosted-slot enrollment, the local
	// listener). First, because the provision form also carries a
	// mail_hostname field that the identity save below would otherwise take.
	$relay_redirect = admin_mailbox_relay_tenant_actions($posted, $session, $base);
	if ($relay_redirect !== null) {
		return $relay_redirect;
	}

	// This server's mail identity.
	if (isset($posted['mail_hostname']) || isset($posted['public_ip'])) {
		$old_hostname = strtolower(trim((string)$settings->get_setting('mailbox_mail_hostname')));
		$new_hostname = strtolower(trim($posted['mail_hostname'] ?? ''));
		// Root hands this name to Postfix as its own (install_email.sh), so it
		// is a host name or nothing: the same shape the mail setup checks.
		if ($new_hostname !== '' && !preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D', $new_hostname)) {
			$session->save_message(new DisplayMessage(
				'The mail hostname must be a host name such as mail.example.com. Nothing was saved.', 'Not saved', '~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
			return LogicResult::redirect($base . '#mail-identity');
		}
		mailbox_setup_write_setting('mailbox_mail_hostname', $new_hostname);
		mailbox_setup_write_setting('mailbox_public_ip', trim($posted['public_ip'] ?? ''));
		// The mail server takes its name from this setting when its setup
		// runs, so a new name starts that run now instead of waiting for the
		// daily pass.
		$saved = 'Mail identity saved.';
		if ($new_hostname !== '' && $new_hostname !== $old_hostname) {
			$queued = mailbox_queue_mail_setup((int)$session->get_user_id());
			if ($queued['ok']) {
				$saved .= ' The mail server takes the new name in about a minute.'
					. ($queued['warning'] !== '' ? ' ' . $queued['warning'] : '');
			}
		}
		$session->save_message(new DisplayMessage(
			$saved, 'Saved', '~/plugins/mailbox/admin/~',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
		));
		return LogicResult::redirect($base . '#mail-identity');
	}

	$fix_redirect = mailbox_setup_fix_action($posted, $session, $base);
	if ($fix_redirect !== null) {
		return $fix_redirect;
	}

	$checker = new InboundEmailSetupCheck();

	$relay_section = admin_mailbox_relay_tenant_vars();
	$plan = $relay_name_plan();
	$relay_section['relay_name_box'] = $plan !== null ? DnsPublishBox::build($plan, $input, $relay_name_return) : null;

	return LogicResult::render(array(
		'session'              => $session,
		'base'                 => $base,
		'relay_section'        => $relay_section,
		'has_mail_server'      => mailbox_site_has_mail_server(),
		'edit_identity'        => !empty($input['edit_identity']),
		'mail_hostname'        => $checker->getMailHostname(),
		'public_ip'            => $checker->getPublicIp(),
		'public_ip_private'    => $checker->publicIpIsPrivate(),
		'configured_public_ip' => trim((string)$settings->get_setting('mailbox_public_ip')),
		// The whole battery, every hosted domain. Real work (DNS lookups, host
		// probes), and the reason anyone opens this tab.
		'results'              => $checker->run(null, null),
	));
}
?>
