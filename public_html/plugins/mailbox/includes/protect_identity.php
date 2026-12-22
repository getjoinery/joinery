<?php
/**
 * Outbound send protection for a sending identity domain
 * (specs/mailbox_outbound_send_protection.md, Phase 7).
 *
 * A protected domain's DKIM private key is generated and sealed to the owner's
 * vault public key — the plaintext never touches disk and is never given to
 * rspamd. The arc:
 *
 *   key sealed → publish DNS → verify (protected shape) → activate (flip the
 *   flag) → remove rspamd signing.
 *
 * This is the "Only send while I'm signed in" add-on on a Private domain
 * (specs/protection_levels_platform.md § Add-ons). Switching it on in the
 * domain editor records the request (ied_send_lock_requested) and seals the key
 * (admin_mailbox_domains_logic), so the operator never asks for one: the return
 * address defaults to fwd.<domain>, and the owner is the person switching it
 * on. The only case that cannot be guessed is a domain whose mailboxes already
 * have holders — the admin switching it on need not be the person who reads the
 * mail — so the editor asks there, and mailbox_protect_handle_action() takes the
 * answer. Activation here sets the finished state (ied_is_protected_identity);
 * mailbox_protect_lift() clears both.
 *
 * THIS FILE OWNS THE STATE TRANSITIONS, NOT A PAGE. Every surface that drives
 * protection posts an action here and is redirected back to itself; the Setup
 * tab's Sending identity box is that surface. Nothing renders the DNS records or the
 * verification from here — InboundEmailSetupCheck produces both, and a second
 * rendering could only ever drift from it.
 *
 * THE SHAPE IS PRESCRIBED ONLY ONCE PROTECTION IS ON, or inside the ceremony
 * that turns it on. It tells the world to reject anything the sealed key did not
 * sign, and nothing signs with that key until ied_is_protected_identity is set —
 * so prescribing it when the lock is merely asked for would hand the domain a
 * record set that rejects its own outgoing mail. A Private domain that never
 * asked for the lock is finished as it is; only one that asked and has not
 * finished is outstanding (specs/mailbox_relay_surface_simplification.md).
 *
 * PROOF OF PRESENCE SITS ON ENFORCEMENT, NOT ON KEY CREATION. Sealing needs
 * only the owner's public key, and a key that exists publishes nothing and
 * changes no mail, so generate and rotate run without an unlock window.
 * Activate and the rotation cutover require one: those decide what the rest of
 * the world will accept as this domain.
 *
 * Rotation is STAGED: rotate seals the new key into the pending columns while
 * the live key keeps signing; the cutover swaps pending → live only after the
 * pending selector's DNS record verifies; cancel abandons the staged key. The
 * live key is never overwritten or destroyed until its replacement is proven in
 * DNS.
 *
 * @version 1.12 - the notice after switching protection off says what receivers reject: mail the sealed key did not sign
 * @version 1.11 - the signing key helpers are asked for through root's request queue (RootRequest::helper)
 * @version 1.10 - mailbox_protect_record_list(): every record in one ordered list, in two groups, with what is live
 * @version 1.9 - switching off puts a fresh ordinary key back where it was destroyed (WP2)
 * @version 1.8 - mailbox_protect_press(): send protection on in one press with an API DNS key
 * @version 1.7 - switching off says nothing signs only when the ordinary key is really gone
 * @version 1.6 - mailbox_protect_state() says whether the owner is obvious and whether the default owner has a vault
 * @version 1.5 - the stored owner switching the lock on is the obvious owner, whoever else holds a mailbox
 * @version 1.4 - the stored owner is always a candidate and never replaced
 *                without a choice; generate and activate need a Private domain
 * @version 1.3 - the sending lock is an add-on: mailbox_protect_lift() is the one
 *                deactivation path and clears the request with the finished state
 * @version 1.2 - the whole ceremony is an opt-in that lives in Advanced, and the
 *                old on-disk key is a checked state rather than a remembered
 *                command (specs/mailbox_relay_surface_simplification.md)
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));

/**
 * Who could own this domain's signing key, as user_id => display label.
 *
 * The owner is the only person who can ever sign as the domain, so guessing is
 * only safe when there is nothing to guess between. The candidates are the
 * domain's stored owner, when it has one, and every mailbox holder. A domain
 * with neither has exactly one sensible answer — the person setting it up.
 *
 * The stored owner is always a candidate: it is who the domain already
 * belongs to, and leaving them out would let a key made by somebody else
 * quietly take the domain from them.
 *
 * @return array<int,string> Never empty: falls back to the acting user.
 */
function mailbox_protect_candidate_owners(InboundEmailDomain $domain, int $acting_user_id): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$out = array();
	$add = function (int $uid) use (&$out, $acting_user_id) {
		if ($uid <= 0 || isset($out[$uid])) { return; }
		$user = new User($uid, TRUE);
		if (!$user->key) { return; }
		$name = trim((string)$user->get('usr_first_name') . ' ' . (string)$user->get('usr_last_name'));
		if ($name === '') { $name = (string)$user->get('usr_email'); }
		$out[$uid] = ($uid === $acting_user_id) ? $name . ' (you)' : $name;
	};

	$add(intval($domain->get('ied_owner_usr_user_id')));
	$aliases = new MultiInboundEmailAlias(array('domain_id' => intval($domain->key), 'deleted' => false));
	$aliases->load();
	foreach ($aliases as $alias) {
		foreach (InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key)) as $uid) {
			$add(intval($uid));
		}
	}
	if (empty($out) && $acting_user_id > 0) {
		$out[$acting_user_id] = 'You';
	}
	return $out;
}

/**
 * True when the key can be sealed without asking anything: the domain already
 * belongs to the acting user (its stored owner, who also holds its unmatched
 * mail), or it has no stored owner and no one else holds a mailbox on it.
 * Anything else is somebody's decision, and a stored owner is never replaced
 * without one.
 */
function mailbox_protect_owner_is_unambiguous(InboundEmailDomain $domain, int $acting_user_id): bool {
	$stored_owner = intval($domain->get('ied_owner_usr_user_id'));
	if ($stored_owner > 0) {
		return $acting_user_id > 0 && $stored_owner === $acting_user_id;
	}
	$candidates = mailbox_protect_candidate_owners($domain, $acting_user_id);
	return count($candidates) === 1 && array_key_exists($acting_user_id, $candidates);
}

/**
 * Generate a DKIM keypair, seal the private half to $owner_id's vault, and
 * store it with a fresh selector. Also defaults the return address when unset.
 * Returns null on success, or a message for the operator.
 */
function mailbox_protect_seal_new_key(InboundEmailDomain $domain, int $owner_id): ?string {
	require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxDkimSigner.php'));

	$vault = UserEncryptionVault::loadForUser($owner_id);
	if ($vault === null) {
		return 'That person has no vault yet — the key gets locked inside it, so it has to exist first.';
	}
	// render_pgsql_map.php reads this column, not forwarding_subdomain(), so an
	// unwritten default would leave Postfix refusing the bounces it must catch.
	if (trim((string)$domain->get('ied_forwarding_subdomain')) === '') {
		$domain->set('ied_forwarding_subdomain', 'fwd.' . strtolower((string)$domain->get('ied_domain')));
	}
	try {
		$kp = MailboxDkimSigner::generateKeypair();
	} catch (Throwable $e) {
		error_log('mailbox protect: keypair generation failed: ' . $e->getMessage());
		return 'Could not generate a signing key on this server.';
	}

	$generation = intval($domain->get('ied_dkim_key_generation')) + 1;
	$crypto = new VaultCrypto();

	$domain->set('ied_owner_usr_user_id', $owner_id);
	$domain->set('ied_dkim_selector', 'mailk' . $generation);
	$domain->set('ied_dkim_sealed_key', $crypto->sealItemDek($kp['private_pem'], (string)$vault->get('uev_public_key')));
	$domain->set('ied_dkim_public_dns', $kp['dns_value']);
	$domain->set('ied_dkim_key_generation', $generation);
	$domain->save();
	return null;
}

/**
 * Validate and store the return address (the SRS/envelope subdomain). Returns
 * null on success, or a message written to say what to type, not what rule was
 * broken.
 *
 * It must sit under the protected domain and never be the domain itself: the
 * bare domain's SPF excludes this server, so an envelope sent under it would
 * fail SPF everywhere.
 */
function mailbox_protect_save_return_address(InboundEmailDomain $domain, string $raw): ?string {
	$name = strtolower((string)$domain->get('ied_domain'));
	$sub = strtolower(trim($raw));
	if ($sub === '' || !preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $sub)) {
		return 'That is not a valid name. Use something like fwd.' . $name . '.';
	}
	if ($sub === $name || substr($sub, -strlen('.' . $name)) !== '.' . $name) {
		return 'The name has to sit under ' . $name . ', and cannot be ' . $name . ' itself — forwarded mail needs a '
			. 'different name from your protected one. Try fwd.' . $name . '.';
	}
	$domain->set('ied_forwarding_subdomain', $sub);
	$domain->save();
	return null;
}

/**
 * The protection facts a surface needs to decide what to offer, for a hosted
 * domain at Private. Cheap — column reads plus the owner scan.
 */
function mailbox_protect_state(InboundEmailDomain $domain, int $acting_user_id): array {
	$owner_options = mailbox_protect_candidate_owners($domain, $acting_user_id);
	// NOT forwarding_subdomain(): that falls back to the bare domain, which is
	// the one value this field must never hold — the bare domain authorizes no
	// sender, so an envelope under it fails SPF everywhere. Until a key seals
	// and writes the column, show what sealing would write.
	$stored = trim((string)$domain->get('ied_forwarding_subdomain'));
	$stored_owner = intval($domain->get('ied_owner_usr_user_id'));
	$default_owner = isset($owner_options[$stored_owner]) ? $stored_owner
		: (isset($owner_options[$acting_user_id]) ? $acting_user_id : key($owner_options));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
	return array(
		'is_protected'        => $domain->is_protected_identity(),
		// Nothing to choose: the switch would have made this person's key, and
		// only a missing vault stopped it (mailbox_protect_seal_new_key).
		'owner_obvious'       => mailbox_protect_owner_is_unambiguous($domain, $acting_user_id),
		'default_owner_has_vault' => intval($default_owner) > 0
			&& UserEncryptionVault::loadForUser(intval($default_owner)) !== null,
		'has_key'             => ((string)$domain->get('ied_dkim_sealed_key') !== ''),
		'has_pending'         => ((string)$domain->get('ied_dkim_pending_sealed_key') !== ''),
		'pending_selector'    => (string)$domain->get('ied_dkim_pending_selector'),
		'return_address'      => $stored !== '' ? $stored
			: 'fwd.' . strtolower((string)$domain->get('ied_domain')),
		'owner_options'       => $owner_options,
		// The stored owner first: the domain is already theirs.
		'default_owner_id'    => $default_owner,
	);
}

/**
 * Handle a protect_* action posted by whatever surface is driving protection.
 *
 * Returns a LogicResult redirect back to $return_url (with a flash message,
 * good or bad), or null when $input carries no protect action. Errors are
 * flashes rather than rendered state so any surface can host these controls —
 * none of them can fail in a way that needs its own screen.
 */
function mailbox_protect_handle_action(array $input, $session, string $return_url) {
	$action = (string)($input['action'] ?? '');
	if (strpos($action, 'protect_') !== 0) {
		return null;
	}
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));

	$say = function ($msg, $title, $url = null) use ($session, $return_url) {
		$session->save_message(new DisplayMessage($msg, $title, '~/plugins/mailbox/admin/~',
			DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		return LogicResult::redirect($url ?? $return_url);
	};

	$domain_id = intval($input['ied_inbound_email_domain_id'] ?? 0);
	$domain = $domain_id > 0 ? new InboundEmailDomain($domain_id, TRUE) : null;
	if (!$domain || !$domain->key || $domain->get('ied_delete_time')) {
		return $say('That domain no longer exists.', 'Not found');
	}
	if ($domain->get('ied_is_imap_source')) {
		return $say('An IMAP-source domain is not a sending identity and cannot be protected.', 'Not applicable');
	}
	$user_id = intval($session->get_user_id());

	// The sending lock is an add-on on a Private domain
	// (specs/protection_levels_platform.md § Add-ons): making its key or
	// switching it on for a Standard domain would enforce something the domain's
	// level says it does not have. Lifting, rotating and the return address stay
	// open at any level, so a lock left on can always be taken off or kept alive.
	if (in_array($action, array('protect_generate', 'protect_activate'), true) && !$domain->seals_content()) {
		return $say('Only send while I\'m signed in is extra protection for a Private domain. Set this domain to '
			. 'Private first.', 'Not available at Standard');
	}

	// ── seal the first key (only reached when the owner was ambiguous) ───────
	if ($action === 'protect_generate') {
		if ($domain->is_protected_identity()) {
			return $say('Send protection is already on. Use Replace my key — it keeps the current key working until the '
				. 'new one is proven in DNS.', 'Already on');
		}
		$owner_id = intval($input['owner_user_id'] ?? 0) ?: $user_id;
		$candidates = mailbox_protect_candidate_owners($domain, $user_id);
		if (!isset($candidates[$owner_id])) {
			return $say('Choose who this key belongs to — it has to be someone who reads mail on this domain.',
				'Pick an owner');
		}
		$error = mailbox_protect_seal_new_key($domain, $owner_id);
		if ($error !== null) {
			return $say($error, 'Could not make the key');
		}
		return $say('Your key is made and locked in the vault. Publish the DNS records below, then turn protection '
			. 'on. Nothing is enforced until you do.', 'Key created');
	}

	// ── return address ───────────────────────────────────────────────────────
	if ($action === 'protect_return_address') {
		$error = mailbox_protect_save_return_address($domain, (string)($input['ied_forwarding_subdomain'] ?? ''));
		if ($error !== null) {
			return $say($error, 'Not saved');
		}
		return $say('Saved. Republish the two records for that name, then check the DNS again.', 'Saved');
	}

	// ── activate: verify the published shape, then enforce ───────────────────
	if ($action === 'protect_activate') {
		if ((string)$domain->get('ied_dkim_sealed_key') === '') {
			return $say('There is no key yet — make one first.', 'No key');
		}
		// The one place proof of presence matters: from here on, mail from this
		// domain is rejected everywhere unless this vault signed it. An idle
		// admin session must not be able to switch that on.
		if (!VaultUnlock::isOpen($user_id)) {
			return $say('Unlock your vault before turning protection on — from here on, only your key can send as '
				. 'this domain, so we need to know you are really here.', 'Unlock first');
		}
		// SIGNING STARTS BEFORE THE STRICT RECORDS, DELIBERATELY
		// (specs/mailbox_fortress_send_protection_completion.md). Gating this on
		// the finished shape meant the operator had to publish "reject anything
		// this key did not sign" while the key was signing nothing — so every run
		// had a window, as long as DNS propagation, in which the domain's own mail
		// was accepted by the provider and silently discarded by recipients.
		//
		// So this needs only the records that ask nothing of anyone: the sealed
		// key's own DKIM record, and the forwarding subdomain so bounces land.
		// DNS is still ambient here, mail passes on either signature, and the
		// strict records come afterwards — by which time the signature they demand
		// is already on every message.
		$blockers = mailbox_protect_signing_blockers($domain, new InboundEmailSetupCheck());
		if (!empty($blockers)) {
			return $say('Nothing was turned on and your mail is unaffected. These have to be published and '
				. 'visible first: ' . implode(' | ', $blockers), 'Not yet');
		}

		mailbox_protect_start_signing($domain);

		// Neither remaining step is named as a command to remember: both are
		// checked states now (domain.send_protection, domain.local_signing_key),
		// so the Setup tab keeps asking until each is actually done — which is what
		// a one-shot flash message could never do.
		return $say('Your mail is now signed with your sealed key, and nothing else on this server can produce '
			. 'that signature. Sending as ' . $domain->get('ied_domain') . ' needs your vault unlocked from now '
			. 'on. Two steps are left and the Setup tab is holding both: publish the records that make other '
			. 'servers reject forgeries, and destroy the ordinary signing key still on this machine.',
			'Signing with your key');
	}

	// ── rotate: stage a replacement; the live key keeps signing ──────────────
	if ($action === 'protect_rotate') {
		if (!$domain->is_protected_identity()) {
			return $say('Send protection is not on yet, so there is nothing to replace — turn it on first.',
				'Not on yet');
		}
		require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxDkimSigner.php'));

		$owner_id = intval($domain->get('ied_owner_usr_user_id')) ?: $user_id;
		$vault = UserEncryptionVault::loadForUser($owner_id);
		if ($vault === null) {
			return $say('The key owner has no vault — the replacement gets locked inside it.', 'No vault');
		}
		try {
			$kp = MailboxDkimSigner::generateKeypair();
		} catch (Throwable $e) {
			error_log('mailbox protect: keypair generation failed: ' . $e->getMessage());
			return $say('Could not generate a signing key on this server.', 'Failed');
		}
		$crypto = new VaultCrypto();
		$domain->set('ied_dkim_pending_selector', 'mailk' . (intval($domain->get('ied_dkim_key_generation')) + 1));
		$domain->set('ied_dkim_pending_sealed_key',
			$crypto->sealItemDek($kp['private_pem'], (string)$vault->get('uev_public_key')));
		$domain->set('ied_dkim_pending_public_dns', $kp['dns_value']);
		$domain->save();

		return $say('Your replacement key is ready. Publish its DNS record below, then switch over. The old key is '
			. 'still doing the work, so leave its record alone.', 'Replacement key ready');
	}

	// ── cutover: swap pending → live, once the new record verifies ───────────
	if ($action === 'protect_activate_rotation') {
		if ((string)$domain->get('ied_dkim_pending_sealed_key') === '') {
			return $say('There is no replacement key waiting — press Replace my key first.', 'Nothing staged');
		}
		// Staging was free; switching over changes what signs live mail.
		if (!VaultUnlock::isOpen($user_id)) {
			return $say('Unlock your vault before switching keys — this changes what signs your live mail.',
				'Unlock first');
		}
		$checker = new InboundEmailSetupCheck();
		$pending = $checker->pendingDkimResult($domain);
		if ($pending['status'] !== InboundEmailSetupCheck::PASS) {
			return $say('The new key is not visible in DNS yet, so nothing changed and your current key still '
				. 'works. If you just published it, wait a few minutes and try again. ('
				. $pending['label'] . ' — ' . $pending['summary'] . ')', 'Not yet');
		}

		$old_selector = (string)$domain->get('ied_dkim_selector');
		$domain->set('ied_dkim_selector', (string)$domain->get('ied_dkim_pending_selector'));
		$domain->set('ied_dkim_sealed_key', (string)$domain->get('ied_dkim_pending_sealed_key'));
		$domain->set('ied_dkim_public_dns', (string)$domain->get('ied_dkim_pending_public_dns'));
		$domain->set('ied_dkim_key_generation', intval($domain->get('ied_dkim_key_generation')) + 1);
		$domain->set('ied_dkim_pending_selector', null);
		$domain->set('ied_dkim_pending_sealed_key', null);
		$domain->set('ied_dkim_pending_public_dns', null);
		$domain->save();

		return $say('Your mail is now signed with the new key. Leave the old record up for a day so mail already on '
			. 'its way is still accepted, then delete '
			. $old_selector . '._domainkey.' . $domain->get('ied_domain') . '.', 'Key replaced');
	}

	// ── cancel a staged rotation; the live key was never touched ─────────────
	if ($action === 'protect_cancel_rotation') {
		$domain->set('ied_dkim_pending_selector', null);
		$domain->set('ied_dkim_pending_sealed_key', null);
		$domain->set('ied_dkim_pending_public_dns', null);
		$domain->save();
		return $say('Forgotten. Your current key was never touched and is still working.', 'Replacement discarded');
	}

	// ── turn protection off ──────────────────────────────────────────────────
	//
	// LIFTING MUST NOT STRAND THE DNS. Flipping the flag alone drops the domain
	// into the one genuinely broken state: records that say reject anything the
	// sealed key did not sign, and nothing signing with that key. That is an
	// outage, not a downgrade, and it is silent — the provider accepts the mail
	// and the recipient discards it.
	//
	// So the strict records come down in the same action wherever this
	// deployment can reach the DNS, and where it cannot the operator is told
	// exactly what must change and the send-protection row holds at FAIL until it
	// does (specs/mailbox_fortress_send_protection_completion.md).
	if ($action === 'protect_disable') {
		$lifted = mailbox_protect_lift($domain);
		// Land on the DNS difference when records are stranded: the operator is
		// standing right here, and the records rejecting their mail are one press
		// away rather than a thing to go and find.
		$land = $return_url;
		if ($lifted['land_dns']) {
			require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
			$land = DnsPublishBox::urlWith($return_url, array('dns_show' => '1'));
		}
		return $say($lifted['message'], 'Send protection is off', $land);
	}

	return $say('Unknown protection action.', 'Not done');
}

/**
 * What still stops the sealed key from signing: each REQUIRED readiness row
 * that is not passing, as "label — summary". Empty when signing may start.
 */
function mailbox_protect_signing_blockers(InboundEmailDomain $domain, InboundEmailSetupCheck $checker): array {
	return mailbox_protect_blockers_in($checker->signingReadinessChecks($domain));
}

/** The blockers among readiness rows already computed (signingReadinessChecks()). */
function mailbox_protect_blockers_in(array $rows): array {
	$blockers = array();
	foreach ($rows as $r) {
		if ($r['severity'] === InboundEmailSetupCheck::REQUIRED
				&& in_array($r['status'], array(InboundEmailSetupCheck::FAIL, InboundEmailSetupCheck::UNKNOWN), true)) {
			$blockers[] = $r['label'] . ' — ' . $r['summary'];
		}
	}
	return $blockers;
}

/**
 * Every record send protection needs, as one ordered list in two groups
 * (specs/send_protection_one_press.md WP4), for a person publishing them by
 * hand.
 *
 *  - 'now': the signing stage (signingReadinessPlan()). Safe to publish at
 *    any time: none of them asks anyone to reject anything.
 *  - 'after': the strict stage (strictStagePlan()), the records that reject
 *    forgeries. Greyed out until signing is on: published first, they would
 *    reject the domain's own mail. Not looked up until then, so the list never
 *    reads as an invitation to publish them early.
 *
 * Each row's status is read from the zone's own nameservers
 * (DnsReconciler::diffAgainstPublicDns(), WP0), so a record published a moment
 * ago reads as live even while this server's resolver still remembers it
 * missing. 'signing_ready' is the activate gate's own answer
 * (mailbox_protect_blockers_in()), so the page enables the button exactly when
 * pressing it would pass. Plain arrays throughout: the API action returns it as
 * it is.
 *
 * $readiness is signingReadinessChecks() for the domain when the caller has it.
 */
function mailbox_protect_record_list(InboundEmailDomain $domain, ?InboundEmailSetupCheck $checker = null,
		?array $readiness = null): array {
	require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
	$checker = $checker ?? new InboundEmailSetupCheck();
	$name = strtolower(trim((string)$domain->get('ied_domain')));
	$protected = (bool)$domain->is_protected_identity();
	$reconciler = new DnsReconciler();

	$now = array();
	foreach ($reconciler->diffAgainstPublicDns($checker->signingReadinessPlan($name)) as $row) {
		$now[] = mailbox_protect_record_row($row['record'], $row['outcome'], $row['live']);
	}
	$strict = $checker->strictStagePlan($name);
	$after = array();
	if ($protected) {
		foreach ($reconciler->diffAgainstPublicDns($strict) as $row) {
			$after[] = mailbox_protect_record_row($row['record'], $row['outcome'], $row['live']);
		}
	} else {
		foreach ($strict->getRecords() as $record) {
			$after[] = mailbox_protect_record_row($record, 'waiting', array());
		}
	}
	// BOTH STRICT RECORDS, ALWAYS. The _dmarc value is built from the live
	// record, so a failed lookup leaves it out of the plan; a list without it
	// would read as finished on SPF alone.
	foreach (array($name, '_dmarc.' . $name) as $expected) {
		if (!in_array($expected, array_column($after, 'name'), true)) {
			$after[] = array(
				'key' => mailbox_protect_record_key(DnsRecord::TYPE_TXT, $expected, false), 'type' => DnsRecord::TYPE_TXT,
				'name' => $expected, 'value' => '', 'absent' => false, 'note' => '',
				'hint' => 'The live record could not be read, and the value to publish is built from it. '
					. 'It is read again on the next check.',
				'status' => $protected ? 'unknown' : 'waiting',
				'label' => $protected ? 'Could not check' : 'After signing is on',
				'live' => array(),
			);
		}
	}

	$blockers = $protected ? array()
		: mailbox_protect_blockers_in($readiness ?? $checker->signingReadinessChecks($domain));
	// The activate gate's one condition that is not DNS.
	if (!$protected && !$domain->seals_content()) {
		$blockers[] = 'Send protection is for a Private domain, and this one is Standard.';
	}
	$strict_live = $protected;
	foreach ($after as $r) {
		if ($r['status'] !== 'live') {
			$strict_live = false;
		}
	}
	return array(
		'domain'        => $name,
		'protected'     => $protected,
		'groups'        => array(
			array('key' => 'now', 'active' => true, 'rows' => $now),
			array('key' => 'after', 'active' => $protected, 'rows' => $after),
		),
		'signing_ready' => !$protected && empty($blockers),
		'blockers'      => $blockers,
		'strict_live'   => $strict_live,
	);
}

/**
 * A row's key: its place in the zone, not its value. The _dmarc value is
 * folded from the live record, so it changes as the person publishes; keyed by
 * value, the page could not find the row to repaint.
 */
function mailbox_protect_record_key(string $type, string $name, bool $absent): string {
	return substr(sha1(($absent ? 'absent|' : '') . $type . '|' . $name), 0, 16);
}

/**
 * One row of mailbox_protect_record_list(): what to publish, and whether it
 * is live. $outcome is a DnsReconciler outcome, or 'waiting' for a strict
 * record before signing is on.
 */
function mailbox_protect_record_row(DnsRecord $record, string $outcome, array $live): array {
	$labels = array(
		DnsReconciler::MATCHES   => array('live', 'Live'),
		DnsReconciler::PENDING   => array('pending', 'Published, not served yet'),
		DnsReconciler::MISSING   => array('missing', 'Not published yet'),
		DnsReconciler::DIFFERS   => array('differs', 'A different value is live'),
		DnsReconciler::CONFLICTS => array('differs', 'A different value is live'),
		DnsReconciler::REMAINS   => array('remove', 'Still there: remove it'),
		'waiting'                => array('waiting', 'After signing is on'),
	);
	list($status, $label) = $labels[$outcome] ?? array('unknown', 'Could not check');
	// ONE SPF AND ONE DMARC RECORD PER NAME. A second one is an error to every
	// receiver, so the right value added beside the old one is not live; it is
	// the most likely slip when publishing by hand.
	$kind = $record->txtKind();
	if (($kind === 'spf' || $kind === 'dmarc') && count($live) > 1) {
		$status = 'differs';
		$label = 'More than one: keep only this one';
	}
	$value = $record->value;
	if ($record->type === DnsRecord::TYPE_MX && $record->priority !== null) {
		$value = $record->priority . ' ' . $value;
	}
	// The apex holds other TXT records too (site verifications), so the one to
	// change is named: replacing the wrong one breaks something else.
	$hint = '';
	if ($record->type === DnsRecord::TYPE_TXT && stripos($record->value, 'v=spf1') === 0) {
		$hint = 'Replaces the TXT record that starts v=spf1. Leave the other TXT records alone.';
	} elseif ($status === 'differs') {
		$hint = 'Replace the value live now with this one.';
	}
	if (($kind === 'spf' || $kind === 'dmarc') && count($live) > 1) {
		$hint = 'There are ' . count($live) . ' ' . strtoupper($kind) . ' records at this name, and receivers '
			. 'treat that as an error. Remove every one but this.';
	}
	$live_values = array();
	foreach ($live as $l) {
		$live_values[] = (string)$l->value;
	}
	return array(
		'key'    => mailbox_protect_record_key($record->type, $record->name, (bool)$record->absent),
		'type'   => $record->type,
		'name'   => $record->name,
		'value'  => $value,
		'absent' => (bool)$record->absent,
		'note'   => (string)$record->note,
		'hint'   => $hint,
		'status' => $status,
		'label'  => $label,
		'live'   => $status === 'live' ? array() : $live_values,
	);
}

/** Switch send protection on: from here the sealed key is the only signer. */
function mailbox_protect_start_signing(InboundEmailDomain $domain): void {
	$domain->set('ied_is_protected_identity', true);
	$domain->set('ied_send_lock_requested', true);
	$domain->save();
}

/**
 * Turn send protection on in one press (specs/send_protection_one_press.md WP1).
 *
 * The order is the completion spec's, walked by the server instead of the
 * person: publish what lets the key sign, wait until every one of the zone's
 * nameservers serves it, prove the key, start signing, and only then publish
 * the records that reject anything else. It stops at the first step that does
 * not finish, and every stopping point is safe, because no step depends on a
 * later one: stopped before signing, nothing changed for anyone's mail; stopped
 * after it, the domain signs with ambient DNS, which still accepts the old
 * signature.
 *
 * $consent are mailbox_protect_consent_token() values of every row the
 * confirmation showed: what it would write AND what is there now. A record the
 * press would write, or a live value it would replace, that the person did not
 * see stops it before anything is written.
 *
 * Never removes anything and never moves mail: the old provider's DKIM record
 * stays up for mail already on its way, the old on-disk key is the person's to
 * destroy, and a change that redirects mail is left to the two-press steps,
 * where it carries its own confirmation.
 *
 * $deps replaces the parts a test cannot run for real: 'reconciler',
 * 'vault_open' fn(int $user_id): bool, 'sealed_key' fn(InboundEmailDomain): ?string,
 * 'blockers' fn(InboundEmailDomain, DnsRecordPlan): string[] (what still stops
 * signing), 'sleep' fn(int $seconds), 'wait_seconds' int.
 *
 * @return array{ok:bool,steps:array[],message:string}
 */
function mailbox_protect_press(InboundEmailDomain $domain, int $user_id, DnsProvider $driver, string $zone,
		array $consent, array $deps = array()): array {
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/MailboxDkimSigner.php'));

	$reconciler = $deps['reconciler'] ?? new DnsReconciler();
	$vault_open = $deps['vault_open'] ?? function (int $uid) { return VaultUnlock::isOpen($uid); };
	$sealed_key = $deps['sealed_key'] ?? function (InboundEmailDomain $d) { return MailboxDkimSigner::openSealedKey($d); };
	$sleep      = $deps['sleep'] ?? function (int $seconds) { sleep($seconds); };
	$silent = array();   // nameserver addresses that did not answer: not asked again this press
	$blocking   = $deps['blockers'] ?? function (InboundEmailDomain $d, DnsRecordPlan $plan) use (&$silent) {
		return array_merge(mailbox_protect_not_served_everywhere($plan, $silent),
			mailbox_protect_signing_blockers($d, new InboundEmailSetupCheck()));
	};
	$wait       = (int)($deps['wait_seconds'] ?? 30);

	$name = strtolower(trim((string)$domain->get('ied_domain')));
	$labels = array(
		'signing' => 'Publish the records that let your key sign',
		'served'  => 'Wait until every one of your DNS host\'s nameservers serves them',
		'proved'  => 'Prove a signature from your key verifies',
		'on'      => 'Turn signing on',
		'strict'  => 'Publish the records that make other servers reject forgeries',
	);
	$steps = array();
	foreach ($labels as $id => $label) {
		$steps[$id] = array('id' => $id, 'label' => $label, 'status' => 'not_reached', 'detail' => '');
	}
	$done = function (string $id, string $detail = '') use (&$steps) {
		$steps[$id]['status'] = 'done';
		$steps[$id]['detail'] = $detail;
	};
	$stop = function (string $id, string $detail, string $message) use (&$steps) {
		$steps[$id]['status'] = 'failed';
		$steps[$id]['detail'] = $detail;
		return array('ok' => false, 'steps' => array_values($steps), 'message' => $message);
	};
	$before = 'Nothing was turned on and your mail is unaffected.';
	$after  = 'Your mail is signed with your sealed key, and your DNS still accepts it either way.';

	if ($domain->is_protected_identity()) {
		return $stop('signing', 'Send protection is already on.', 'Send protection is already on.');
	}
	if ((string)$domain->get('ied_dkim_sealed_key') === '' || !$domain->seals_content()) {
		return $stop('signing', 'There is no sealed key for this domain.', $before);
	}
	// The one place proof of presence matters: from the flag on, only this key
	// can send as the domain. Asked once, at the press: the wait below holds the
	// session, so the vault's own heartbeat cannot reach it until the press ends.
	if (!$vault_open($user_id)) {
		return $stop('signing', 'Your vault is locked. From the moment signing starts only your key can send '
			. 'as ' . $name . ', so we need to know you are really here.', $before);
	}
	// Opened first, before anything is written: a key this person cannot open
	// would have the press publish, wait, and then stop at the proof every time.
	$private = $sealed_key($domain);
	if ($private === null) {
		return $stop('signing', 'The sealed key opens only in its owner\'s unlocked vault, so only the key\'s '
			. 'owner can turn send protection on.', $before);
	}

	$checker = new InboundEmailSetupCheck();
	$signing_plan = $checker->signingReadinessPlan($name);
	$strict_plan  = $checker->strictStagePlan($name);
	if ($strict_plan->count() < 2) {
		return $stop('signing', 'The current DMARC record for ' . $name . ' could not be read, so the record '
			. 'that replaces it cannot be built without losing what you set in it. Try again in a minute.', $before);
	}

	try {
		$rows = array_merge($reconciler->diffAgainstProvider($driver, $zone, $signing_plan),
			$reconciler->diffAgainstProvider($driver, $zone, $strict_plan));
		$live = $driver->listRecords($zone);
	} catch (Throwable $e) {
		return $stop('signing', 'Your DNS host did not answer: ' . $e->getMessage(), $before);
	}
	$consented = mailbox_protect_press_decisions($rows, $consent);
	if ($consented['error'] !== '') {
		return $stop('signing', $consented['error'], $before);
	}
	$decisions = $consented['decisions'];

	// One SPF and one DMARC, or stop. A second would be left standing beside
	// the new one, and two SPF records fail every check.
	foreach (array(array('spf', $name, 'SPF'), array('dmarc', '_dmarc.' . $name, 'DMARC')) as $want) {
		$found = 0;
		foreach ($live as $r) {
			if ($r->type === DnsRecord::TYPE_TXT && $r->name === $want[1] && $r->txtKind() === $want[0]) {
				$found++;
			}
		}
		if ($found > 1) {
			return $stop('signing', $want[1] . ' has ' . $found . ' ' . $want[2] . ' records, so there is no '
				. 'telling which one to replace. Delete all but one at your DNS host and press again.', $before);
		}
	}

	// 1. The records that let the key sign. None of them rejects anything.
	$failed = mailbox_protect_press_failures($reconciler->apply($driver, $zone, $signing_plan, $decisions,
		DnsReconciler::APPLY_CONFIRMED));
	if (!empty($failed)) {
		return $stop('signing', implode(' | ', $failed), $before);
	}
	$done('signing');

	// 2. Until every nameserver serves them, and the readiness rows agree. The
	// provider's listing holds a record the moment the write returns, which
	// says nothing about what a receiving server will be told; and a receiver
	// that asks a nameserver that has not caught up caches the miss.
	$deadline = time() + $wait;
	$blockers = array();
	while (true) {
		$blockers = $blocking($domain, $signing_plan);
		if (empty($blockers) || time() >= $deadline) {
			break;
		}
		$sleep(2);
	}
	if (!empty($blockers)) {
		return $stop('served', 'Published, but not served everywhere yet: ' . implode(' | ', $blockers),
			$before . ' The records are published; press again in a minute and the press carries on from here.');
	}
	$done('served');

	// 3. The key itself, not only its stored public text: a signature made with
	// it has to verify against the record the world reads. Before the flag, so
	// a key that does not match its record never starts signing.
	$proof = mailbox_protect_prove_published_key($domain, $private);
	unset($private);
	if ($proof !== null) {
		return $stop('proved', $proof, $before);
	}
	$done('proved');

	// 4. Signing starts.
	mailbox_protect_start_signing($domain);
	$done('on');

	// 5. The records that reject anything else. Skipped is not done: apply()
	// counts a record it chose not to write as ok.
	$failed = mailbox_protect_press_failures($reconciler->apply($driver, $zone, $strict_plan, $decisions,
		DnsReconciler::APPLY_CONFIRMED));
	if (!empty($failed)) {
		return $stop('strict', implode(' | ', $failed), $after . ' The records that reject forgeries are not '
			. 'published yet; publish them below.');
	}
	$done('strict');

	return array('ok' => true, 'steps' => array_values($steps),
		'message' => 'Send protection is on. Your mail is signed with your sealed key, and other servers now '
			. 'reject anything claiming to be from ' . $name . ' that it did not sign. Sending as ' . $name
			. ' needs your vault unlocked from now on.');
}

/**
 * What a confirmation row showed, as one token: the record to write and every
 * live value in its slot, so a consent covers what is replaced as well as what
 * is written. Built the same way from the public diff the page showed and from
 * the provider's diff at the press.
 */
function mailbox_protect_consent_token(array $row): string {
	$live = array();
	foreach ((array)$row['live'] as $r) {
		$live[] = $r->type . ' ' . (int)$r->priority . ' ' . $r->value;
	}
	sort($live);
	return substr(sha1($row['key'] . "\n" . implode("\n", $live)), 0, 20);
}

/**
 * Whether a confirmation can be a press at all: nothing unresolved, nothing
 * that moves mail, nothing but TXT to replace. '' when it can, else why not,
 * said to the person.
 */
function mailbox_protect_press_unsuitable(array $rows): string {
	foreach ($rows as $row) {
		if ($row['outcome'] === DnsReconciler::UNKNOWN) {
			return 'Some records could not be checked, so the press cannot show you what it would replace.';
		}
		if ($row['outcome'] === DnsReconciler::MATCHES) {
			continue;
		}
		if ($row['record']->absent) {
			return 'A record would have to be removed, which is never part of one press.';
		}
		if (!empty($row['cutover']) || ($row['record']->type !== DnsRecord::TYPE_TXT && !empty($row['live']))) {
			return $row['record']->describe() . ' would change where mail already goes. That needs its own '
				. 'confirmation, in the steps below.';
		}
	}
	return '';
}

/**
 * The provider's rows checked against the consent, and the decisions apply()
 * needs: adopt for the TXT records whose current values were shown. Never a
 * cutover and never a removal.
 *
 * @return array{error:string,decisions:array}
 */
function mailbox_protect_press_decisions(array $rows, array $consent): array {
	$decisions = array('adopt' => array(), 'cutover' => array(), 'remove' => array());
	$unsuitable = mailbox_protect_press_unsuitable($rows);
	if ($unsuitable !== '') {
		return array('error' => $unsuitable, 'decisions' => $decisions);
	}
	$consented = array_flip($consent);
	foreach ($rows as $row) {
		if ($row['outcome'] === DnsReconciler::MATCHES) {
			continue;   // nothing is written
		}
		if (!isset($consented[mailbox_protect_consent_token($row)])) {
			$held = array();
			foreach ((array)$row['live'] as $r) { $held[] = $r->value; }
			return array('error' => $row['record']->describe() . ' is not what you confirmed. Your DNS host holds '
				. (empty($held) ? 'nothing' : '"' . implode('", "', $held) . '"') . ' at ' . $row['record']->name
				. ', which is not what this page showed: it changed since you looked, or the page read it '
				. 'through a wildcard or alias. Review the changes and press again.',
				'decisions' => $decisions);
		}
		$decisions['adopt'][] = $row['key'];
	}
	return array('error' => '', 'decisions' => $decisions);
}

/**
 * The plan's records that some nameserver of the zone does not serve yet, as
 * "name — served by n of m nameservers that answered". Empty when every
 * nameserver that answered serves every record, or when none could be asked
 * (the readiness rows then decide alone).
 *
 * An address that does not answer is not counted as a miss: a box with no IPv6
 * route never hears from a nameserver's IPv6 address, though that server serves
 * the record. It is remembered in $silent and not asked again, so each costs
 * its timeout once per press rather than once per record per poll.
 */
function mailbox_protect_not_served_everywhere(DnsRecordPlan $plan, array &$silent = array()): array {
	require_once(PathHelper::getIncludePath('includes/dns/AuthoritativeDns.php'));
	$types = array(DnsRecord::TYPE_TXT => DNS_TXT, DnsRecord::TYPE_MX => DNS_MX);
	$out = array();
	foreach ($plan->getRecords() as $record) {
		if ($record->absent || !isset($types[$record->type])) {
			continue;
		}
		$answers = AuthoritativeDns::lookupAll($record->name, $types[$record->type], $plan->getDomain(),
			array_keys($silent));
		$answered = 0;
		$serving = 0;
		foreach ($answers as $ip => $records) {
			if ($records === null) {
				$silent[$ip] = true;
				continue;
			}
			$answered++;
			foreach ($records as $r) {
				$value = $record->type === DnsRecord::TYPE_MX ? (string)($r['target'] ?? '') : (string)($r['txt'] ?? '');
				$live = new DnsRecord($record->type, $record->name, $value === '' ? '.' : $value, null,
					$record->type === DnsRecord::TYPE_MX ? (int)($r['pri'] ?? 0) : null);
				if ($record->isSatisfiedBy($live)) {
					$serving++;
					break;
				}
			}
		}
		if ($answered > 0 && $serving < $answered) {
			$out[] = $record->name . ' — served by ' . $serving . ' of ' . $answered . ' nameservers that answered'
				. (count($silent) ? ' (' . count($silent) . ' did not answer)' : '');
		}
	}
	return $out;
}

/**
 * Null when a signature made with $private verifies against the DKIM record the
 * world reads for the domain's sealed selector, else why not. Each record at the
 * name is tried on its own: two records there is its own problem to name.
 */
function mailbox_protect_prove_published_key(InboundEmailDomain $domain, string $private): ?string {
	$rr = trim((string)$domain->get('ied_dkim_selector')) . '._domainkey.'
		. strtolower(trim((string)$domain->get('ied_domain')));
	try {
		$records = DnsResolver::getTxt($rr);
	} catch (Throwable $e) {
		return 'The DKIM record at ' . $rr . ' could not be read.';
	}
	if (count($records) > 1) {
		return $rr . ' has ' . count($records) . ' records. Receivers pick one at random, so delete all but the '
			. 'one this page published.';
	}
	if (empty($records)) {
		return 'No DKIM record is published at ' . $rr . '.';
	}
	return MailboxDkimSigner::proveKeyMatchesRecord($private, (string)$records[0]);
}

/** The records an apply did not write: failed, or skipped for want of a decision. */
function mailbox_protect_press_failures(array $results): array {
	$out = array();
	foreach ($results as $r) {
		if (!$r['ok'] || $r['action'] === 'skipped' || $r['action'] === 'failed') {
			$out[] = $r['record']->describe() . ' — ' . ($r['reason'] !== '' ? $r['reason'] : 'not written');
		}
	}
	return $out;
}

/**
 * Switch the sending lock off: clear both the request and the finished state,
 * then say what the DNS needs. The one deactivation path — the Setup tab's
 * protect_disable and the domain editor's switch both come here.
 *
 * Returns ['message' => string, 'land_dns' => bool]; land_dns is true when
 * strict records are stranded and the operator should land on the DNS
 * difference.
 */
function mailbox_protect_lift(InboundEmailDomain $domain, array $deps = array()): array {
	$name = strtolower(trim((string)$domain->get('ied_domain')));
	$domain->set('ied_is_protected_identity', false);
	$domain->set('ied_send_lock_requested', false);
	$domain->save();

	// With the sealed key no longer signing, the domain's ordinary key signs
	// again: on a mail server rspamd signs with it, and behind a relay the app
	// does. Where it was destroyed, put a fresh one back first, so the plan
	// below prescribes its record (sendingRecords()) and something signs.
	$needs_key = $deps['needs_key'] ?? function (InboundEmailDomain $d) {
		return (new InboundEmailSetupCheck())->signsWithLocalKey()
			&& !file_exists(MailboxDkimSigner::standardKeyPath($d));
	};
	$provision = $deps['provision'] ?? 'mailbox_provision_local_signing_key';
	$key_note = '';
	$key_made = false;
	if ($needs_key($domain)) {
		$made = $provision($name);
		$key_made = !empty($made['ok']);
		$key_note = ' ' . $made['message'];
	}

	// Recomputed AFTER the flag is cleared, so dnsPlan() yields the ordinary
	// shape — the records this domain now needs, not the ones it is leaving.
	$reverted = mailbox_protect_restore_ambient_dns($domain);

	// ok means nothing was STRANDED, not that anything was written — this
	// deployment cannot write DNS in the background. Saying records were put
	// back would be a claim about work nobody did.
	$tail = $reverted['ok']
		? ' Your DNS never demanded the sealed signature, so there is nothing to undo there and mail from '
			. 'this domain keeps flowing the ordinary way.'
		: ' ' . $reverted['message'];

	$message = 'Send protection is off. This server can send as ' . $name . ' again without you signed in — '
		. 'and so can anyone who breaks into it. Arriving mail is still sealed and still needs your vault; '
		. 'this only affected sending.' . $tail . $key_note;

	// A fresh key's record is new to the DNS: land on the difference with it.
	return array('message' => $message, 'land_dns' => !$reverted['ok'] || $key_made);
}

/**
 * Give one domain a fresh ordinary on-disk signing key, where it has none.
 *
 * The other half of mailbox_destroy_local_signing_key(), in the same shape: a
 * fixed-verb root helper (joinery-dkim-add, provision_relay_main.sh) asked for
 * through root's request queue, one
 * argument validated against the registered domains, a success marker the
 * caller demands, and the file checked afterwards. Where the box has no helper,
 * the message names the command to run as root instead.
 *
 * @return array{ok:bool,message:string}
 */
function mailbox_provision_local_signing_key(string $domain): array {
	$domain = strtolower(trim($domain));
	if ($domain === '' || !InboundEmailDomain::GetByDomain($domain)) {
		return array('ok' => false, 'message' => 'No such domain on this server — no signing key was made.');
	}
	$by_hand = 'sudo bash ' . PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh')
		. ' ' . $domain;
	$helper = InboundEmailSetupCheck::localSigningKeyAddHelper();
	if (!is_file($helper)) {
		return array('ok' => false, 'message' => 'Nothing on this server signs ' . $domain . '\'s mail with a key '
			. 'of its own: its ordinary signing key was destroyed, and this server cannot make one for you. '
			. 'Run once as root: ' . $by_hand . ' — then publish the DKIM record the Setup page shows.');
	}

	if (!method_exists('RootRequest', 'helper')) {
		// This plugin on a core from before helper requests: nothing to ask with.
		return array('ok' => false, 'message' => 'This needs a newer version of Joinery itself (one whose server carries out helper requests). Upgrade the site, then try again.');
	}
	// Root's request queue carries the call (RootRequest::helper). What this
	// site believes afterwards is the key file itself, here and on every page.
	$run = RootRequest::helper(basename($helper), array($domain));
	if ($run['state'] === 'queued') {
		return array('ok' => false, 'message' => 'Nothing on this server signs ' . $domain . '\'s mail with a key of '
			. 'its own yet. A fresh one has been asked for: ' . RootRequest::helperQueuedNote()
			. ' The Setup page shows its DKIM record once the key exists.');
	}
	$code = $run['code'] === null ? 1 : (int)$run['code'];
	$text = $run['output'];
	$record = InboundEmailSetupCheck::localSigningKeyPath($domain);
	if ($code !== 0 || strpos($text, 'DKIM_ADDED') === false || !is_readable($record)) {
		return array('ok' => false, 'message' => 'Nothing on this server signs ' . $domain . '\'s mail with a key '
			. 'of its own, and making a fresh one failed (exit ' . intval($code) . '): '
			. ($text !== '' ? $text : 'no output') . '. Run once as root: ' . $by_hand . '.');
	}
	return array('ok' => true, 'message' => 'Its ordinary signing key was destroyed, so this server made a fresh '
		. 'one. Publish its DKIM record (mail._domainkey.' . $domain . ', below) so receivers can check it.');
}

/**
 * After lifting send protection, say what has to happen to the DNS.
 *
 * The strict records — SPF authorizing nothing, DMARC rejecting on strict
 * alignment — are correct only while the sealed key is signing. The moment it
 * stops, they reject the domain's own mail, silently: the provider accepts the
 * message and the recipient discards it, usually with no bounce anyone sees.
 *
 * This deployment cannot quietly put them back. DNS credentials here are
 * EPHEMERAL by design (specs/dns_record_management.md) — nothing is stored that
 * could authenticate a background write — so the honest move is to name the
 * records precisely and hand the operator, who is standing right here having
 * just pressed a button, straight to the publish box. The send-protection check
 * row holds at FAIL until the records actually change, so this is not something
 * they have to remember.
 *
 * @return array{ok:bool,message:string} ok when there is nothing stranded.
 */
function mailbox_protect_restore_ambient_dns(InboundEmailDomain $domain): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
	$name = strtolower(trim((string)$domain->get('ied_domain')));
	$checker = new InboundEmailSetupCheck();

	if (!$checker->strictRecordsPublished($domain)) {
		return array('ok' => true, 'message' => '');
	}

	// The plan is built with the flag already cleared, so this is the ordinary
	// shape — what the domain needs now, not what it is leaving behind.
	$wanted = array();
	try {
		foreach ($checker->dnsPlan($name)->getRecords() as $rec) {
			// A removal is not something to publish. The ambient shape asks for
			// none, but this list is what the operator is told to go and set.
			if ($rec->absent) { continue; }
			if ($rec->type !== DnsRecord::TYPE_TXT) { continue; }
			if ($rec->name === $name || $rec->name === '_dmarc.' . $name) {
				$wanted[] = $rec->describe();
			}
		}
	} catch (\Throwable $e) {
		error_log('mailbox protect: ambient plan failed for ' . $name . ': ' . $e->getMessage());
	}

	$msg = 'Your DNS still tells other servers to reject anything ' . $name . ' sends that the sealed key '
		. 'did not sign — and nothing is signing with it now, so mail from this domain will be thrown away until '
		. 'the records change.';
	if (!empty($wanted)) {
		$msg .= ' Publish these: ' . implode('  |  ', $wanted) . '.';
	} else {
		$msg .= ' Replace the SPF and DMARC records on ' . $name . ' with ones that authorize your sending '
			. 'provider.';
	}
	$msg .= ' The publish box below is open on the difference.';
	return array('ok' => false, 'message' => $msg);
}

/**
 * Destroy the ordinary on-disk signing key for one domain.
 *
 * Runs a fixed-verb root helper, in the same shape the listener on/off controls
 * use: one allowlisted binary, one argument this side validates against the
 * registered domains, a success marker the caller demands, and no shell the web
 * user composes. Never blanket sudo, and never called on a schedule — deleting
 * key material is a thing a person decides to do.
 *
 * The caller is responsible for the safety gates (send protection on, protected
 * DNS verified); this function only refuses what it can see itself.
 *
 * @return array{ok:bool,message:string}
 */
function mailbox_destroy_local_signing_key(string $domain): array {
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/InboundEmailSetupCheck.php'));
	$domain = strtolower(trim($domain));

	// The argument has to be a domain this deployment actually hosts. Anything
	// else is either a mistake or an attempt to point the helper somewhere else.
	// GetByDomain() returns FALSE for a miss, not null — a === null guard here
	// would be dead code that let every unknown domain through.
	if ($domain === '' || !InboundEmailDomain::GetByDomain($domain)) {
		return array('ok' => false, 'message' => 'No such domain on this server — nothing was touched.');
	}

	$path = InboundEmailSetupCheck::localSigningKeyPath($domain);
	$helper = InboundEmailSetupCheck::localSigningKeyHelper();
	if (!is_file($helper)) {
		return array('ok' => false, 'message' =>
			'This server has no key-removal helper installed, so it cannot do this for you. Run once as root: '
			. 'sudo bash ' . PathHelper::getIncludePath('plugins/mailbox/provisioning/provision_dkim.sh')
			. ' --remove ' . $domain);
	}

	if (!method_exists('RootRequest', 'helper')) {
		return array('ok' => false, 'message' => 'This needs a newer version of Joinery itself (one whose server carries out helper requests). Upgrade the site, then try again.');
	}
	$run = RootRequest::helper(basename($helper), array($domain));
	if ($run['state'] === 'queued') {
		// The key may still go. The file is what says, so the answer is read
		// from it: here, and by every page that reports on this key.
		return array('ok' => false, 'message' => 'The key\'s removal has been asked for and is not done yet: '
			. RootRequest::helperQueuedNote() . ' Until the Setup page shows it gone, treat the key as live.');
	}
	$code = $run['code'] === null ? 1 : (int)$run['code'];
	$text = $run['output'];
	if ($code !== 0 || strpos($text, 'DKIM_REMOVED') === false) {
		return array('ok' => false, 'message' =>
			'The key was not removed (exit ' . intval($code) . '): ' . ($text !== '' ? $text : 'no output')
			. ' — nothing changed, and your mail is unaffected.');
	}
	// Believe the marker, but check the file: this is the one operation whose
	// whole point is that the file is gone.
	if (is_readable($path)) {
		return array('ok' => false, 'message' =>
			'The helper reported success but the key file is still readable at ' . $path
			. ' — treat the key as live and remove it by hand.');
	}
	return array('ok' => true, 'message' =>
		'The old signing key for ' . $domain . ' is gone. Your sealed key is now the only thing on this server '
		. 'that can sign as this domain.');
}
?>
