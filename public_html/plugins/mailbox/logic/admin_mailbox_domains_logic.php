<?php
// @version 1.13 - a message whose move to Fortress failed can be kept as it is (action fortress_keep_message)
// @version 1.12 - deleting, restoring and removing a domain are a POST only: a link changes none
// @version 1.11 - restoring a domain restores its mailboxes through FortressAnchorRows::bulkWrite()
// @version 1.10 - the AI switch is kept on Fortress, where the member's own model reads the mail
// @version 1.9 - switching the sending lock on lands in the send-protection ceremony when the key exists
// @version 1.8 - switching the sending lock on makes the key before a raise's receipt landing
// @version 1.7 - a catch-all forwarding address is asked to confirm, and the editor can resend
//   the request (specs/relay_receive_only_forwarding.md)
// @version 1.6 - a level change runs through ProtectionLevelChange (MailboxDomainLevel); levels are ProtectionLevel's
// @version 1.5 - the relay-or-direct choice card is gone (Enable/Disable relay decide it), so no gate to handle
// @version 1.4 - the Fortress receipt counts relay-sealed mail still waiting to be opened (B46)
// @version 1.3 - Seal at the relay works with Fortress on a relay that reports it can
//               seal for browsers (specs/client_custody_mail.md B38)
// @version 1.2 - Fortress is settable (specs/client_custody_mail.md § R8, WP5): its own
//   receipt for both directions, Seal at the relay refused with it until WP7, and a
//   lowering off Fortress to Private needs no server window (the browser moves the keys)
// @version 1.1 - the Fortress refusals (specs/client_custody_mail.md § R8)

/**
 * Why this domain cannot go to Fortress with $acting_user_id acting, or null
 * when nothing refuses it (specs/client_custody_mail.md § R8).
 *
 * Fortress mail is sealed to its owner's `mail` vault, which only their own
 * browser opens, so in this build a domain goes there only when the admin
 * doing it is the one owner of every mailbox on it, holds that vault already,
 * and nothing on the domain needs the server to read the mail:
 *   - an IMAP feed: the server keeps a password that reads the whole source
 *     mailbox, so sealing the copy here protects nothing;
 *   - a group mailbox, or one with no owner: there is no one person to seal to;
 *   - a mailbox or the domain owned by someone else: only they can set up the
 *     key their mail would seal to;
 *   - Seal at the relay switched on ($relay_on), until WP7 teaches the relay
 *     the owner's mail key.
 * The first reason found is returned, worded for the page.
 */
function admin_mailbox_domains_fortress_refusal(InboundEmailDomain $domain, int $acting_user_id, bool $relay_on = false): ?string {
	if (!$domain->key) {
		return 'Save the domain first, then set it to Fortress.';
	}
	// Under the add-on the relay seals Fortress mail to the owner's device key
	// (specs/client_custody_mail.md § R9), which only a relay running the
	// program that writes the browser's format can do. An older one would
	// carry on sealing to its own key, and the add-on's promise would not hold.
	if ($relay_on) {
		$relay = MailboxRelay::active();
		if ($relay !== null && !RelayVersion::sealsForBrowsers($relay)) {
			return 'Your mail relay runs an older version that cannot seal Fortress mail to your devices. '
				. 'Update the relay, or switch Seal at the relay off to use Fortress.';
		}
	}
	if ($domain->is_imap_source()) {
		return 'A mailbox collected from another provider cannot be Fortress: the server holds a password '
			. 'that can read the whole source mailbox.';
	}
	if ($acting_user_id <= 0) {
		return 'Sign in as the owner of this domain\'s mail to set it to Fortress.';
	}
	$domain_owner = intval($domain->get('ied_owner_usr_user_id'));
	if ($domain_owner > 0 && $domain_owner !== $acting_user_id) {
		return 'Only this domain\'s owner can set it to Fortress: mail for addresses without a mailbox '
			. 'is sealed to the owner\'s own device key.';
	}

	$aliases = new MultiInboundEmailAlias(array('domain_id' => intval($domain->key), 'deleted' => false));
	foreach ($aliases as $alias) {
		$address = $alias->get_full_address();
		$feeds = new MultiInboundImapAccount(array('alias_id' => intval($alias->key), 'deleted' => false));
		if ($feeds->count() > 0) {
			return 'The mailbox ' . $address . ' collects mail from another provider, so this domain cannot be '
				. 'Fortress: the server holds a password that can read the whole source mailbox.';
		}
		if ((string)$alias->get('iea_delivery_mode') === InboundEmailAlias::MODE_FORWARD) {
			continue;   // forwards and stores nothing, so there is nothing to seal
		}
		$owners = InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key));
		if (count($owners) > 1) {
			return 'The mailbox ' . $address . ' is shared by several people, so this domain cannot be Fortress: '
				. 'end-to-end mail is sealed to one person\'s devices.';
		}
		if (count($owners) === 0) {
			return 'The mailbox ' . $address . ' has no owner, so there is no one to seal its mail to. '
				. 'Give it one owner first.';
		}
		if (intval($owners[0]) !== $acting_user_id) {
			return 'The mailbox ' . $address . ' belongs to someone else. Only the owner of every mailbox on a '
				. 'domain can set it to Fortress, because only they can set up the key its mail seals to.';
		}
	}

	if (VaultClientCustody::loadVault($acting_user_id, InboundEmailMessage::SEAL_SCOPE_FORTRESS) === null) {
		return 'Your mail key is not set up yet, and Fortress mail is sealed to it. Choose Fortress again and '
			. 'follow the prompt: it makes the key before saving.';
	}
	return null;
}

/**
 * The add-on flags a domain-editor save stores, as [relay, send_lock].
 *
 * The switches are ProtectionLevelPicker add-ons on the level field, and they
 * are only read when the chosen level takes add-ons: at Standard they are
 * hidden but still post whatever they last showed, and a hidden control must
 * never decide anything. So a save at Standard keeps the stored flags exactly
 * as they were — inert, and restored by raising again. A provider (IMAP-source)
 * domain is no identity of ours and offers neither; its stored flags are left
 * alone too.
 *
 * @return bool[] [relay_seals_to_owner, send_lock_requested]
 */
function admin_mailbox_domains_addon_flags(InboundEmailDomain $domain, array $input, string $new_level,
		bool $is_imap): array {
	$old_relay = $domain->key && $domain->addon_flag('ied_relay_seals_to_owner');
	$old_send  = $domain->key && $domain->addon_flag('ied_send_lock_requested');
	if ($is_imap || $new_level === InboundEmailDomain::LEVEL_STANDARD) {
		return array($old_relay, $old_send);
	}
	return array(
		isset($input[ProtectionLevelPicker::addonFieldName('ied_security_level',
			ProtectionLevelPicker::ADDON_RELAY_SEALS_TO_OWNER)]),
		isset($input[ProtectionLevelPicker::addonFieldName('ied_security_level',
			ProtectionLevelPicker::ADDON_SEND_LOCK)]),
	);
}

function admin_mailbox_domains_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();

	// True when any alias on the domain has more than one live grant — today's
	// structural proxy for a group-collaboration mailbox, which cannot be raised
	// above Standard (specs/mailbox_security_levels.md § The Unit of Choice).
	$domain_has_group_mailbox = function($domain_id) {
		$aliases = new MultiInboundEmailAlias(array('domain_id' => $domain_id, 'deleted' => false));
		$aliases->load();
		foreach ($aliases as $alias) {
			$grantees = InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key));
			if (count($grantees) > 1) {
				return true;
			}
		}
		return false;
	};

	// The domain editor is reached from the Accounts tree; saves and the bare
	// (non-editing) view both land back on Accounts.
	$accounts_url = '/plugins/mailbox/admin/admin_mailbox_accounts';
	$editor_base = '/plugins/mailbox/admin/admin_mailbox_domains';

	// --- Protection ceremony inline fixes (specs/mailbox_protection_ceremony.md) ---
	// Both act on a domain being edited and land back on its editor so the
	// checklist re-evaluates immediately.
	// Resend the catch-all address's forwarding confirmation request (a
	// single-button form under the editor).
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'resend_forward_confirmation') {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/forward_confirmation_panel.php'));
		$resend_domain = new InboundEmailDomain(intval($input['ied_inbound_email_domain_id'] ?? 0), TRUE);
		if ($resend_domain->key) {
			$msg = mailbox_forward_confirmation_resend($input, intval($resend_domain->key), null,
				array((string)$resend_domain->get('ied_catch_all_address')));
			$session->save_message(new DisplayMessage($msg, 'Forwarding', '~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . intval($resend_domain->key));
		}
		return LogicResult::redirect($accounts_url);
	}

	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'ceremony_remove_grant') {
		$domain_id = intval($input['ied_inbound_email_domain_id'] ?? 0);
		$alias = new InboundEmailAlias(intval($input['alias_id'] ?? 0), TRUE);
		if ($alias->key && intval($alias->get('iea_ied_inbound_email_domain_id')) === $domain_id) {
			$remaining = array();
			foreach (InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key)) as $uid) {
				if (intval($uid) !== intval($input['user_id'] ?? 0)) {
					$remaining[] = intval($uid);
				}
			}
			try {
				InboundEmailMailboxGrant::sync_for_alias($alias->key, $remaining);
			} catch (InboundEmailMailboxGrantException $e) {
				// Already-sealing mailbox: this removal would leave it with no one
				// to seal to, or with a member who has no vault. Say so instead of
				// failing the page — the checklist row that offered the button is
				// still there, and the message names the way out.
				$session->save_message(new DisplayMessage(
					$e->getMessage(), 'Access not changed', '~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			}
		}
		return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . $domain_id);
	}
	// Claim ownership of the domain — the inline fix for the domain_owner row
	// (specs/mailbox_unmatched_sealing.md). Mail arriving for an address with no
	// mailbox seals to whoever owns the domain, so a sealing level needs one.
	// Only ever assigns the ACTING admin: this is a deliberate claim, never a
	// picker that could hand someone else's key duty to them without their
	// knowledge. Refused when the domain already has an owner, so it can never
	// be used to take a domain from someone.
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'ceremony_set_domain_owner') {
		$domain_id = intval($input['ied_inbound_email_domain_id'] ?? 0);
		$claim = new InboundEmailDomain($domain_id, TRUE);
		$acting = intval($session->get_user_id());
		if ($claim->key && $acting > 0 && intval($claim->get('ied_owner_usr_user_id')) <= 0) {
			$claim->set('ied_owner_usr_user_id', $acting);
			$claim->save();
		}
		return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . $domain_id);
	}
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'ceremony_seal_batch') {
		$domain_id = intval($input['ied_inbound_email_domain_id'] ?? 0);
		$domain = new InboundEmailDomain($domain_id, TRUE);
		if ($domain->key && $domain->seals_content()) {
			mailbox_protection_seal_batch($domain);
		}
		return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . $domain_id
			. '&sealed_now=1');
	}
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'ceremony_unseal_batch') {
		$domain_id = intval($input['ied_inbound_email_domain_id'] ?? 0);
		$domain = new InboundEmailDomain($domain_id, TRUE);
		if ($domain->key && !$domain->seals_content()) {
			mailbox_protection_unseal_batch($domain, intval($session->get_user_id()));
		}
		return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . $domain_id
			. '&unsealed_now=1');
	}

	// Keep a message at the level it is stored at, when its move to Fortress
	// failed: it leaves that message out of the domain's level, so it asks for the
	// confirmation a change of the level asks for.
	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'fortress_keep_message') {
		$domain = new InboundEmailDomain(intval($input['ied_inbound_email_domain_id'] ?? 0), TRUE);
		if (!$domain->key) {
			return LogicResult::redirect($accounts_url);
		}
		$domain->assert_can_write($session);
		$receipt_url = $editor_base . '?ied_inbound_email_domain_id=' . intval($domain->key) . '&fortress_now=1';
		$stepup = $session->require_recent_second_factor($receipt_url);
		if ($stepup !== null) {
			return $stepup;
		}
		if (!MailboxFortressLevel::keepAsItIs(intval($session->get_user_id()), intval($domain->key), intval($input['message_id'] ?? 0))) {
			$session->save_message(new DisplayMessage(
				'That message is no longer waiting to move, so nothing was changed.', 'Nothing to keep',
				'~/plugins/mailbox/admin/~', DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}
		return LogicResult::redirect($receipt_url);
	}

	// Known IMAP-source provider domains (shared with the IMAP editor). Selecting
	// one of these "Type" options implies the domain (the local part is the
	// mailbox), flags it IMAP-source, and skips the catch-all/MX flow. "custom" is
	// a hosted domain; "imap_generic" is an IMAP source whose domain the operator
	// types (e.g. a Workspace domain).
	$imap_type_domains = InboundImapAccount::PROVIDER_EMAIL_DOMAINS;

	// Handle form submission (add/edit domain)
	if (LibraryFunctions::isFormSubmission() && isset($input['domain_type'])) {
		if (isset($input['edit_primary_key_value']) && $input['edit_primary_key_value']) {
			$domain = new InboundEmailDomain($input['edit_primary_key_value'], TRUE);
			$domain->assert_found();
		} else {
			$domain = new InboundEmailDomain(NULL);
		}

		// Remembered before the save assigns a key, because several decisions
		// below turn on "did this domain exist a moment ago" and none of them can
		// ask afterwards.
		$is_new_domain = !$domain->key;

		$type = $input['domain_type'];
		$is_imap = ($type !== 'custom');
		$domain_name = isset($imap_type_domains[$type])
			? $imap_type_domains[$type]
			: trim((string)($input['ied_domain'] ?? ''));

		// A NEW pulled-in domain comes into existence one way: through the
		// connect wizard, whose provisioner shapes it correctly and attaches the
		// mailbox in the same breath (specs/mailbox_connect_flow.md, rule 1).
		// This editor keeps editing existing domains of every type.
		if ($is_new_domain && $is_imap) {
			$session->save_message(new DisplayMessage(
				'A mailbox collected from ' . htmlspecialchars($domain_name !== '' ? $domain_name : 'a provider')
					. ' is set up by connecting the mailbox itself — the domain comes with it.',
				'Connect the mailbox instead', '~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
			return LogicResult::redirect('/plugins/mailbox/admin/admin_mailbox_connect');
		}

		$domain->set('ied_domain', $domain_name);
		$domain->set('ied_is_enabled', isset($input['ied_is_enabled']) ? true : false);
		$domain->set('ied_is_imap_source', $is_imap);
		if ($is_imap) {
			// IMAP-source domains route per mailbox — no catch-all.
			$domain->set('ied_catch_all_mode', 'forward');
			$domain->set('ied_catch_all_address', '');
			$domain->set('ied_reject_unmatched', false);
		} else {
			$domain->set('ied_catch_all_mode', $input['ied_catch_all_mode'] ?? 'forward');
			$domain->set('ied_catch_all_address', $input['ied_catch_all_address'] ?? '');
			$domain->set('ied_reject_unmatched', isset($input['ied_reject_unmatched']) ? true : false);
		}

		// --- Protection level (specs/mailbox_security_levels.md Phase 2) ---
		$old_level = $domain->key ? $domain->security_level() : InboundEmailDomain::LEVEL_STANDARD;
		$new_level = ProtectionLevel::normalize($input['ied_security_level'] ?? InboundEmailDomain::LEVEL_STANDARD);
		// A provider domain — gmail.com — is not an identity this deployment
		// holds, so it makes no protection claim at all (specs/mailbox_connect_flow.md
		// § D): it is forced Standard, and each pulled-in mailbox under it carries
		// its own level instead. The picker is hidden for these domains; the save
		// guards it too, so a stale POST cannot smuggle a level in.
		if ($is_imap) {
			$new_level = InboundEmailDomain::LEVEL_STANDARD;
		}

		// Raising crosses into sealing; lowering leaves it (ProtectionLevel::ORDER).
		$raising = (ProtectionLevel::rank($new_level) > ProtectionLevel::rank($old_level));
		$lowering = (ProtectionLevel::rank($new_level) < ProtectionLevel::rank($old_level));
		$new_seals = ($new_level !== InboundEmailDomain::LEVEL_STANDARD);
		$old_seals = ($old_level !== InboundEmailDomain::LEVEL_STANDARD);

		// --- Add-ons (specs/protection_levels_platform.md § Add-ons) ---
		// Each is a stored flag, in force only at Private; "in force" is the flag
		// AND a sealing level. See admin_mailbox_domains_addon_flags().
		$old_relay_flag = $domain->key && $domain->addon_flag('ied_relay_seals_to_owner');
		$old_send_flag  = $domain->key && $domain->addon_flag('ied_send_lock_requested');
		list($new_relay_flag, $new_send_flag) = admin_mailbox_domains_addon_flags($domain, $input, $new_level, $is_imap);
		$old_relay_on = $old_seals && $old_relay_flag;
		$old_send_on  = $old_seals && $old_send_flag;
		$new_relay_on = $new_seals && $new_relay_flag;
		$new_send_on  = $new_seals && $new_send_flag;
		$newly_relay = ($new_relay_on && !$old_relay_on);
		$newly_send  = ($new_send_on && !$old_send_on);
		$addons_changed = ($new_relay_on !== $old_relay_on) || ($new_send_on !== $old_send_on);

		$level_error = function($message) use ($domain, $type, $session, $settings) {
			return LogicResult::render(array(
				'error' => $message,
				'edit_domain' => $domain,
				'domain_type' => $type,
				'session' => $session,
				'settings' => $settings,
			));
		};

		if ($new_level === InboundEmailDomain::LEVEL_FORTRESS
				&& ($old_level !== InboundEmailDomain::LEVEL_FORTRESS || $new_relay_on)) {
			$fortress_refusal = admin_mailbox_domains_fortress_refusal($domain, intval($session->get_user_id()), $new_relay_on);
			if ($fortress_refusal !== null) {
				return $level_error($fortress_refusal);
			}
		}

		// An enforcing sending lock does not stop at Standard: its records still
		// tell the world to reject anything the sealed key did not sign, and the
		// key still opens only in the owner's window. Lowering around it would
		// leave that in force on a domain whose level and switches say nothing
		// about it. Taking the lock off is its own step, with its own DNS
		// consequences — so it comes first.
		if ($domain->key && $old_seals && !$new_seals && $domain->is_protected_identity()) {
			return $level_error('This domain is still using "Only send while I\'m signed in". Switch that off first '
				. 'and save, then set the domain to Standard.');
		}

		// A domain protection change — the level or an add-on — is a sensitive
		// administration action (specs/mailbox_security_levels.md § 5.5):
		// re-confirm the account's second factor first. Only on an actual change
		// to an existing domain — the initial choice at creation is a plain
		// choice, not a change. A level change is ProtectionLevelChange's gate;
		// an add-on alone is this editor's own. Either way the step-up redirects
		// to the ceremony and returns to this domain's editor; the user
		// re-submits, now recently confirmed.
		$acting_user_id = intval($session->get_user_id());
		$gate_addons = array('relay_seal' => $newly_relay, 'send_lock' => $newly_send);
		$level_changes = $domain->key && $new_level !== $old_level;
		$level_scope = $level_changes ? new MailboxDomainLevel($domain, $acting_user_id, $gate_addons) : null;
		// The choices ride the return URL so the editor preselects them after
		// the ceremony — the lost form POST must not silently discard the
		// operator's intent.
		$return_url = '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id=' . (int)$domain->key
			. '&target_level=' . rawurlencode($new_level)
			. '&target_relay=' . ($new_relay_flag ? '1' : '0')
			. '&target_send=' . ($new_send_flag ? '1' : '0');
		if ($level_scope !== null) {
			$gate = ProtectionLevelChange::gate($level_scope, $new_level);
			if ($gate['status'] === ProtectionLevelChange::STEPUP) {
				return SessionControl::stepup_redirect($return_url);
			}
			if ($gate['status'] === ProtectionLevelChange::REFUSED) {
				return $level_error($gate['error']);
			}
		} elseif ($domain->key && $addons_changed) {
			$stepup = $session->require_recent_second_factor($return_url);
			if ($stepup !== null) {
				return $stepup;
			}
		}

		// Group-collaboration constraint (firm): a domain hosting a shared mailbox
		// cannot be raised above Standard — the one-operator/one-key model every
		// protected level rests on does not cover multi-reader sealing.
		if ($new_seals && $domain->key && $domain_has_group_mailbox($domain->key)) {
			return $level_error('This domain hosts a shared (group) mailbox, so it can only use the Standard level.');
		}

		// Ceremony verification (specs/mailbox_protection_ceremony.md): a raise
		// into a sealing level is refused until every required prerequisite row
		// passes, the reader-vault rows evaluated per HOLDER. That is the level
		// scope's prerequisite (MailboxDomainLevel::blockers()), asked by
		// ProtectionLevelChange::change() below. An add-on switched on without a
		// raise runs its own rows here (a second factor for either, a relay in
		// front for relay sealing), and on a new domain too: those rows are about
		// the person and the deployment, not about mail already stored.
		if (!($level_changes && $raising && $new_seals) && ($newly_relay || $newly_send)) {
			$gate_rows = mailbox_protection_addon_rows(mailbox_protection_facts($domain), $gate_addons);
			if (!mailbox_protection_required_ok($gate_rows)) {
				return $level_error(mailbox_protection_first_failure($gate_rows));
			}
		}

		if (!$is_imap) {
			$domain->set('ied_relay_seals_to_owner', $new_relay_flag);
			$domain->set('ied_send_lock_requested', $new_send_flag);
		}

		// --- AI consent (specs/in_window_deferred_work.md § Turning it on has to
		// be a deliberate choice) ---
		// On a sealed level this decides whether the AI email features may read
		// this domain's mail during an unlock window. It changes what the
		// security level means in practice, so switching it ON — or letting the
		// mail travel further than it could before — needs the same fresh
		// identity check other vault-consequential changes require. Tightening
		// either is always allowed: withdrawing consent must never be harder
		// than giving it.
		$old_ai = $domain->key ? (bool)$domain->get('ied_ai_processing_enabled') : false;
		$new_ai = isset($input['ied_ai_processing_enabled']);
		// Meaningless at Standard. On Fortress it is what lets the member's own
		// browser send their mail to the model they registered; the server
		// itself still never reads Fortress mail (specs/fortress_mail_device_ai.md).
		if ($new_ai && !$new_seals) {
			$new_ai = false;
		}

		// The travel consent: how far may the mail go to be read? On a sealed
		// level it can only be loosened where the read switch is on — consenting
		// to off-box processing for mail the AI may not read at all is a stale
		// yes waiting to surprise someone. At Standard there is no read switch
		// (the server reads the mail regardless), so the consent stands alone.
		$consent_rank = array(InboundEmailDomain::CONSENT_LOCAL => 0,
			InboundEmailDomain::CONSENT_TRUSTED => 1, InboundEmailDomain::CONSENT_CLOUD => 2);
		$old_consent = $domain->key ? $domain->ai_processing_consent() : InboundEmailDomain::CONSENT_LOCAL;
		$new_consent = strtolower(trim((string)($input['ied_ai_processing_consent'] ?? '')));
		if (!in_array($new_consent, InboundEmailDomain::CONSENTS, true)) {
			$new_consent = InboundEmailDomain::CONSENT_LOCAL;
		}
		if ($new_seals && !$new_ai) {
			$new_consent = InboundEmailDomain::CONSENT_LOCAL;
		}
		$loosening_consent = ($consent_rank[$new_consent] > $consent_rank[$old_consent]);

		// ONE gate over BOTH grants. Either one newly loosened needs a fresh
		// identity check: widening how far this domain's mail may travel, on a
		// domain that already allowed AI reading, is the graver of the two — it
		// is what lets decrypted mail leave the server — so it cannot be the one
		// that slips through unchecked. Tightening either is always allowed:
		// withdrawing consent must never be harder than giving it.
		// Only on an actual grant to an EXISTING domain, for the same reason the
		// level gate above says: choosing this while creating a domain is an
		// initial choice, not a change, and there is no mail under it yet for the
		// consent to expose. Stepping up here also cost the operator the domain
		// entirely — the POST is dropped by the redirect, and a new domain has no
		// key to come back to, so the return URL carried id=0 and landed on a row
		// that never existed.
		if ($domain->key && (($new_ai && !$old_ai) || $loosening_consent)) {
			// Same ceremony the level change above uses: redirect to the step-up,
			// return to this editor, and let the operator re-submit now confirmed.
			// BOTH answers ride the return URL, so whatever they chose is still
			// chosen when they land back here — the lost POST must not discard
			// their intent, and a silently-tightened consent would be the worst
			// version of that, because it reads as the system agreeing with them.
			//
			// SessionControl rather than PasskeyService: both read the same
			// session-bound `stepup` marker in pks_passkey_ceremonies, but this
			// needs no WebAuthn library. PasskeyService implements a library
			// interface at class-definition time, so merely requiring it pulls in
			// composer's autoloader, which this route has no other reason to load.
			// It also counts a TOTP step-up, which "recent step-up" always meant.
			$ai_return = '/plugins/mailbox/admin/admin_mailbox_domains?ied_inbound_email_domain_id='
				. (int)$domain->key . '&target_level=' . rawurlencode($new_level)
				. '&target_relay=' . ($new_relay_flag ? '1' : '0')
				. '&target_send=' . ($new_send_flag ? '1' : '0')
				. ($new_ai ? '&target_ai=1' : '')
				. ($loosening_consent ? '&target_cloud=' . rawurlencode($new_consent) : '');
			$ai_stepup = $session->require_recent_second_factor($ai_return);
			if ($ai_stepup !== null) {
				return $ai_stepup;
			}
		}
		$domain->set('ied_ai_processing_enabled', $new_ai);
		$domain->set('ied_ai_processing_consent', $new_consent);

		try {
			if ($level_scope !== null) {
				// The prerequisites, the window rule (lowering to Standard needs the
				// acting user's key open when they hold one — the unseal runs in that
				// window; Fortress to Private needs none, the owner's browser moves
				// the keys, specs/client_custody_mail.md § R8), then the flip, which
				// saves the domain with everything set on it above.
				$change = ProtectionLevelChange::change($level_scope, $new_level, $acting_user_id);
				if ($change['status'] === ProtectionLevelChange::STEPUP) {
					return SessionControl::stepup_redirect($return_url);
				}
				if ($change['status'] !== ProtectionLevelChange::OK) {
					return $level_error($change['error']);
				}
			} else {
				$domain->set_security_level($new_level);
				$domain->prepare();
				$domain->save();
			}

			// A new catch-all forwarding address is asked to confirm before
			// anything is forwarded to it.
			require_once(PathHelper::getIncludePath('plugins/mailbox/includes/ForwardConfirmation.php'));
			ForwardConfirmation::requestMissingForCatchAll($domain);

			// A fleet-fronted deployment files a new hosted domain's ownership
			// challenge at registration, so the Setup tab's ownership row
			// carries a publishable record immediately.
			if (!$is_imap) {
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetClient.php'));
				(new FleetClient())->fileDomainClaims($domain_name);
			}

			// Switching the sending lock off lifts send protection through the
			// same path the Setup tab uses, so the strict DNS records come down
			// with it rather than stranding the domain's own mail.
			if ($old_send_flag && !$new_send_flag && $domain->is_protected_identity()) {
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protect_identity.php'));
				$lifted = mailbox_protect_lift($domain);
				$session->save_message(new DisplayMessage(
					$lifted['message'], 'Send protection is off', '~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
				if ($lifted['land_dns']) {
					require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
					return LogicResult::redirect(DnsPublishBox::urlWith(
						'/plugins/mailbox/admin/admin_mailbox_setup?domain_id=' . (int)$domain->key,
						array('dns_show' => '1')));
				}
				return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . (int)$domain->key);
			}

			// Switching the sending lock on makes the signing key here rather than
			// asking for it, BEFORE any of the landings below: a raise lands on its
			// receipt, and a key made only on the Setup hand-off was never made for
			// a raise that switched the lock on in the same save. Sealing needs only
			// the owner's public key, so no unlock window is required, and a key
			// that exists publishes nothing and changes no mail — the operator's
			// confirmation belongs on activate, where enforcement starts. Skipped
			// when someone else could be the owner: the key binds to ONE person for
			// good, and the admin switching the lock on need not be the person who
			// reads the mail. The Sending identity box on Setup asks then.
			if ($domain->send_lock_outstanding() && (string)$domain->get('ied_dkim_sealed_key') === '') {
				require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protect_identity.php'));
				if (mailbox_protect_owner_is_unambiguous($domain, $acting_user_id)) {
					$key_error = mailbox_protect_seal_new_key($domain, $acting_user_id);
					if ($key_error !== null) {
						error_log('mailbox: switching the sending lock on could not seal a signing key for '
							. $domain_name . ': ' . $key_error);
					}
				}
			}

			// Raising the level revokes every forwarding acknowledgment on this
			// domain (specs/implemented/sealed_content_egress.md § resolved decision 7).
			// Agreeing to send this domain's mail out in clear text was agreed at
			// the old level; it is not consent for what the domain now promises.
			// The filters keep matching, labelling and filing — only forwarding
			// stops, until someone re-acknowledges it knowing the new level.
			if ($raising) {
				$revoked = InboundEmailFilter::clearForwardAcknowledgments((int)$domain->key);
				if ($revoked > 0) {
					error_log('Mailbox: raising ' . $domain_name . ' to ' . $new_level
						. ' revoked ' . $revoked . ' forwarding acknowledgment(s); those filters '
						. 'no longer forward until re-acknowledged.');
				}
			}

			// A raise into a sealing level converges the backlog: earlier mail was
			// stored plaintext (sealing is per-row) and "my mail is now private"
			// must not be quietly untrue for history. Every raise lands on the
			// editor's receipt card (specs/mailbox_raise_receipt.md) — it runs
			// the sealing batches in place and resolves into the completed
			// facts; no flash message, the card is the whole voice. The one
			// exception is a zero-backlog raise that asked for the sending lock,
			// which has nothing to seal and a required next step — it routes
			// straight into the protect ceremony below.
			// Creating a domain at a sealing level is not a raise. There is no
			// earlier mail to converge — the domain did not exist — so the receipt
			// would report sealing a backlog of nothing, on a page with nothing to
			// do, when what the operator wants next is the account they came to
			// add. A domain created this way goes back to Accounts like any other
			// save; the receipt is for domains that already held mail.
			// Fortress, either way, lands on its own receipt: the raise moves the
			// stored mail to the owner's device key in their window, the lowering
			// has their browser move it back (specs/client_custody_mail.md § R8).
			// A Fortress → Standard lowering shows the browser's step first and
			// the unseal after it.
			if (!$is_new_domain && ($new_level === InboundEmailDomain::LEVEL_FORTRESS) !== ($old_level === InboundEmailDomain::LEVEL_FORTRESS)) {
				return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . (int)$domain->key
					. ($new_level === InboundEmailDomain::LEVEL_FORTRESS ? '&fortress_now=1' : '&fortress_lowered=1'));
			}

			if ($raising && $new_seals && !$is_new_domain) {
				$send_handoff = $domain->send_lock_outstanding();
				if (mailbox_protection_backlog_count((int)$domain->key) > 0 || !$send_handoff) {
					return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . (int)$domain->key
						. '&sealed_now=1');
				}
			}

			// A lowering out of the sealing levels converges history back to
			// plaintext (specs/mailbox_lowering_unseal.md): land on the
			// lowering receipt, which unseals the acting user's rows in place
			// (the vault-open gate above guaranteed their window is open) and
			// names any other holders' rows that must wait for their sessions.
			if ($lowering && $old_seals && !$new_seals) {
				return LogicResult::redirect($editor_base . '?ied_inbound_email_domain_id=' . (int)$domain->key
					. '&unsealed_now=1');
			}

			// Switching the sending lock on records the request immediately but
			// never writes ied_is_protected_identity here — the verify-gated
			// protect ceremony flips that after DNS proves the protected shape.
			// Land where finishing it starts: the ceremony itself, opened, once
			// the key exists (made just above), or the Sending identity box when
			// the owner must be chosen first (specs/send_protection_one_press.md WP5).
			if ($domain->send_lock_outstanding()) {
				$has_key = (string)$domain->get('ied_dkim_sealed_key') !== '';
				$session->save_message(new DisplayMessage(
					$has_key
						? 'Domain saved. Finish send protection below: publish the records, then turn it on.'
						: 'Domain saved. Finish send protection: choose who owns the signing key.',
					'Saved',
					'~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ANNOUNCEMENT,
					DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
				return LogicResult::redirect($domain->send_protection_setup_url());
			}

			$session->save_message(new DisplayMessage(
				'Domain saved.',
				'Saved',
				'~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ANNOUNCEMENT,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
			return LogicResult::redirect($accounts_url);
		} catch (InboundEmailDomainException $e) {
			return LogicResult::render(array(
				'error' => $e->getMessage(),
				'edit_domain' => $domain,
				'domain_type' => $type,
				'session' => $session,
				'settings' => $settings,
			));
		}
	}

	// Handle delete/undelete/permanent_delete actions
	if (LibraryFunctions::isFormSubmission() && isset($input['action'])) {
		$action = $input['action'];
		$domain_id = $input['ied_inbound_email_domain_id'] ?? null;

		if ($domain_id && in_array($action, ['delete', 'undelete', 'permanent_delete'])) {
			$domain = new InboundEmailDomain($domain_id, TRUE);
			$domain->assert_found();

			if ($action === 'delete') {
				// Soft-delete domain and cascade to aliases
				$domain->soft_delete();

				$aliases = new MultiInboundEmailAlias([
					'domain_id' => $domain->key,
					'deleted' => false,
				]);
				$aliases->load();
				foreach ($aliases as $alias) {
					$alias->soft_delete();
				}

				$alias_count = $aliases->count();
				$msg = 'Domain deleted' . ($alias_count ? " along with {$alias_count} alias(es)." : '.');
				$session->save_message(new DisplayMessage(
					$msg, 'Deleted',
					'~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ANNOUNCEMENT,
					DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
			} else if ($action === 'undelete') {
				// Restore aliases deleted at the same time or after the domain
				$domain_delete_time = $domain->get('ied_delete_time');
				$domain->undelete();

				if ($domain_delete_time) {
					$dbconnector = DbConnector::get_instance();
					$dblink = $dbconnector->get_db_link();
					// The mailboxes are sealed rows (FortressAnchorRows): each is
					// checked before this bulk write and re-sealed after (spec D5).
					$ids_q = $dblink->prepare("SELECT iea_inbound_email_alias_id FROM iea_inbound_email_aliases
							WHERE iea_ied_inbound_email_domain_id = ? AND iea_delete_time >= ?");
					$ids_q->execute([$domain->key, $domain_delete_time]);
					$restored_count = FortressAnchorRows::bulkWrite('mailbox', $ids_q->fetchAll(PDO::FETCH_COLUMN),
						function () use ($dblink, $domain, $domain_delete_time) {
							$sql = "UPDATE iea_inbound_email_aliases
									SET iea_delete_time = NULL
									WHERE iea_ied_inbound_email_domain_id = ?
									AND iea_delete_time >= ?";
							$q = $dblink->prepare($sql);
							$q->execute([$domain->key, $domain_delete_time]);
							return $q->rowCount();
						}, false);
				}

				$msg = 'Domain restored' . (!empty($restored_count) ? " along with {$restored_count} alias(es)." : '.');
				$session->save_message(new DisplayMessage(
					$msg, 'Restored',
					'~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ANNOUNCEMENT,
					DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
			} else if ($action === 'permanent_delete') {
				// It destroys the domain's DKIM private key.
				Access::demand('keys:write', $session);
				$domain->permanent_delete();

				$session->save_message(new DisplayMessage(
					'Domain permanently deleted.',
					'Deleted',
					'~/plugins/mailbox/admin/~',
					DisplayMessage::MESSAGE_ANNOUNCEMENT,
					DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
				));
			}

			return LogicResult::redirect($accounts_url);
		}
	}

	// Load domain for editing, and derive the "Type" the editor's dropdown shows.
	$edit_domain = null;
	$domain_type = 'custom';
	// Present-but-empty is not a request to edit anything: an `?ied_inbound_email_domain_id=`
	// with nothing after it, or a stale hidden field, arrives as set. Guarding on
	// isset() alone built an object for a row that does not exist and handed it to
	// the editor as though it were one.
	$asked_for_domain = !empty($input['ied_inbound_email_domain_id']);
	if ($asked_for_domain) {
		$edit_domain = new InboundEmailDomain($input['ied_inbound_email_domain_id'], TRUE);
		// A key survives only a load that found something, so this is also the
		// "that domain is gone" branch.
		if (!$edit_domain->key) {
			$edit_domain = null;
		} elseif ($edit_domain->get('ied_is_imap_source')) {
			$reverse = array_flip($imap_type_domains);
			$domain_type = $reverse[strtolower((string)$edit_domain->get('ied_domain'))] ?? 'imap_generic';
		}
	}

	// The standalone domain list is retired — the Accounts tree is the list. Only
	// the add/edit form is served here; any bare visit bounces to Accounts.
	$is_add = (($input['action'] ?? '') === 'add');
	if (!$edit_domain && !$is_add) {
		// Asking for a domain by id and getting nothing is a different event from
		// arriving with no id at all, and it must not look the same. A bare visit
		// belongs on Accounts; a dead id means something sent the operator here
		// with a link to a domain that is not there, and bouncing them silently
		// reads as "my save did nothing".
		if ($asked_for_domain) {
			$session->save_message(new DisplayMessage(
				'That domain could not be found — it may have been deleted. Nothing was changed.',
				'Domain not found',
				'~/plugins/mailbox/admin/~',
				DisplayMessage::MESSAGE_ERROR,
				DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
			));
		}
		return LogicResult::redirect($accounts_url);
	}

	// Ceremony state for the editor (specs/mailbox_protection_ceremony.md): the
	// checklist for each raise target, and the backlog-sealing progress state.
	$ceremony = null;
	if ($edit_domain && $edit_domain->key) {
		$acting_user_id = intval($session->get_user_id());
		$facts = mailbox_protection_facts($edit_domain);
		$backlog = mailbox_protection_backlog_count(intval($edit_domain->key));
		$ceremony = array(
			'facts' => $facts,
			'rows_private' => mailbox_protection_rows($facts, InboundEmailDomain::LEVEL_PRIVATE, $acting_user_id),
			// Each add-on's own rows, rendered beside its switch.
			'rows_relay' => mailbox_protection_addon_rows($facts, array('relay_seal' => true)),
			'rows_send' => mailbox_protection_addon_rows($facts, array('send_lock' => true)),
			'backlog' => $backlog,
			'sealed_total' => mailbox_protection_sealed_count(intval($edit_domain->key)),
			'acting_user_id' => $acting_user_id,
			// The receipt card renders on arrival from a raise (sealed_now) or
			// whenever a protected domain has unsealed rows — not only right
			// after a raise — so a backlog that appears later (e.g. a vault
			// recreated after deletion) converges on the next editor visit.
			'sealing_active' => $edit_domain->seals_content()
				&& ($backlog > 0 || !empty($input['sealed_now'])),
			'editor_url' => $editor_base . '?ied_inbound_email_domain_id=' . intval($edit_domain->key),
		);
		// Fortress receipt state (specs/client_custody_mail.md § R8): at Fortress,
		// the acting owner's messages still to move to their device key; off it,
		// the ones still on that key for their browser to move back.
		if ($edit_domain->is_fortress()) {
			$ceremony['fortress_raise_backlog'] = MailboxFortressLevel::backlogCount($acting_user_id, intval($edit_domain->key));
			$ceremony['fortress_lower_backlog'] = 0;
		} else {
			$ceremony['fortress_raise_backlog'] = 0;
			$ceremony['fortress_lower_backlog'] = MailboxFortressLevel::loweringBacklogCount($acting_user_id, intval($edit_domain->key));
		}
		// Relay-sealed mail still waiting for the owner's browser to open it
		// (specs/client_custody_mail.md B46): not on the lowering walk until it
		// has been, so the receipt counts it apart rather than reading done.
		$ceremony['fortress_waiting'] = $edit_domain->is_fortress() ? 0
			: MailboxFortressParse::pendingCount($acting_user_id, intval($edit_domain->key));
		$ceremony['fortress_active'] = !empty($input['fortress_now']) || !empty($input['fortress_lowered'])
			|| $ceremony['fortress_raise_backlog'] > 0 || $ceremony['fortress_lower_backlog'] > 0
			|| $ceremony['fortress_waiting'] > 0;
		// Lowering receipt state (specs/mailbox_lowering_unseal.md): a domain
		// that no longer seals but still carries sealed history converges it —
		// on arrival from the lowering (unsealed_now) or any later visit while
		// leftovers remain.
		if (!$edit_domain->seals_content()) {
			$unseal_counts = mailbox_protection_unseal_counts($edit_domain, $acting_user_id);
			$ceremony['unseal_own_backlog'] = $unseal_counts['own'];
			$ceremony['unseal_others_backlog'] = $unseal_counts['others'];
			// The unseal waits for the browser's step: a message still on the
			// device key is not the server's to unseal.
			$ceremony['unseal_active'] = $ceremony['fortress_lower_backlog'] === 0 && $ceremony['fortress_waiting'] === 0
				&& (($unseal_counts['own'] + $unseal_counts['others'] > 0) || !empty($input['unsealed_now']));
			$ceremony['window_open'] = ($acting_user_id > 0) && VaultUnlock::isOpen($acting_user_id);
		} else {
			$ceremony['unseal_active'] = false;
		}
	}

	// Protection facts for the sending-lock box below the form: who holds the
	// key, and who else could. Cheap — column reads plus the holder scan — and
	// only asked for a domain whose sending lock is asked for or on.
	$protect = null;
	$owner_label = '';
	if ($edit_domain && $edit_domain->key
			&& ($edit_domain->send_lock_requested() || $edit_domain->is_protected_identity())) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protect_identity.php'));
		$acting_uid = (int)$session->get_user_id();
		$protect = mailbox_protect_state($edit_domain, $acting_uid);
		$owner_uid = (int)$edit_domain->get('ied_owner_usr_user_id');
		if ($owner_uid > 0) {
			// Prefer the candidate list's label — it already says "(you)" where
			// that applies — and fall back to the user record for an owner who no
			// longer holds a mailbox here, which is exactly when this matters most.
			$owner_label = $protect['owner_options'][$owner_uid] ?? '';
			if ($owner_label === '') {
				require_once(PathHelper::getIncludePath('data/users_class.php'));
				$owner_user = new User($owner_uid, TRUE);
				$name = trim((string)$owner_user->get('usr_first_name') . ' '
					. (string)$owner_user->get('usr_last_name'));
				$owner_label = $name !== '' ? $name : (string)$owner_user->get('usr_email');
				if ($owner_label === '') { $owner_label = 'user #' . $owner_uid; }
			}
		}
	}

	// Seal at the relay is offered once a relay fronts this deployment (or
	// when it is already on, so it can be switched off).
	$relay_available = false;
	try {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
		$relay_available = (MailboxRelay::active() !== null);
	} catch (\Throwable $e) {
		// No relay table/row — colocated.
	}

	return LogicResult::render(array(
		'edit_domain' => $edit_domain,
		'domain_type' => $domain_type,
		'session' => $session,
		'settings' => $settings,
		'ceremony' => $ceremony,
		'protect' => $protect,
		'owner_label' => $owner_label,
		'relay_available' => $relay_available,
	));
}
?>
