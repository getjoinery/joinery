<?php
/**
 * protection_ceremony.php — the guided path to Private and its add-ons
 * (specs/mailbox_protection_ceremony.md, specs/protection_levels_platform.md
 * § Add-ons).
 *
 * Raising a domain's protection level, or switching on an add-on, has
 * prerequisites scattered across the platform (the holder's vault, the
 * single-reader rule, a relay for relay sealing, a second factor for either
 * add-on).
 * This include turns them into a checklist the domain editor renders: every
 * row is a verdict with an in-place fix, and the raise is refused server-side
 * until every required row passes — the button state is a convenience, the
 * save re-verification is the enforcement.
 *
 * Also owns backlog sealing: sealing is per-row, so a raise would leave every
 * already-received message plaintext forever. Sealing needs only the holder's
 * vault PUBLIC key, so any admin session can drive it; the editor auto-runs
 * bounded batches after a raise until the backlog is empty.
 *
 * Facts gathering (DB reads) and row evaluation (pure) are split so tests can
 * drive the evaluation matrix without fixtures.
 *
 * The card owns the whole arc (specs/mailbox_raise_receipt.md): the checklist
 * guides the raise in, and after the save the same surface renders the
 * receipt — sealing progress resolving in place into the completed facts.
 *
 * Lowering converges the other way (specs/mailbox_lowering_unseal.md):
 * mailbox_protection_unseal_batch() unseals history back to plaintext —
 * caller-scoped, since unsealing needs each holder's own unlock window —
 * and mailbox_lowering_receipt_render() is the downgrade's receipt card.
 *
 * @version 2.22 - the Fortress receipt lists the messages that could not move, each with a button to keep it as it is
 * @version 2.21 - the backlog also counts a sealed message some of whose files a stopped lowering may have opened (B573)
 * @version 2.20 - the backlog also counts a sealed message with an attachment that is not (B585)
 * @version 2.19 - a raise's counts include the messages in Trash, which it seals too
 * @version 2.18 - mailbox_protection_plain_count(): what a mailbox holds in the clear, whatever its level
 * @version 2.17 - the backlog counts the send attempts recorded before the raise, which seal with the messages
 *   (mailbox_protection_unsealed_attempts_sql()); the receipt says "mail" of what is left, and the count of sealed
 *   messages is the server's own (sealed_total)
 * @version 2.16 - mailbox_protection_unsealed_sql(): the backlog also counts a sealed message whose raw copy is not
 * @version 2.15 - a failed relay read throws instead of reading as not relay-fronted
 * @version 2.14 - "Open mailbox" opens the member reader
 * @version 2.13 - the lowering receipt carries what was changed (data-changes), for the question asked before the move
 * @version 2.12 - the checklist takes 'shown' (drawn visible, for a page with one target)
 * @version 2.11 - a fix button's confirm is data-jy-confirm (no inline handler)
 * @version 2.10 - the no-relay step points at the Relay section on the Server tab
 * @version 2.9 - the raise and lowering receipts name the contact rows still to converge
 *   (MailboxContactConvergence::backlogCount), which move in each adding user's window
 * @version 2.8 - the three receipts share mailbox_receipt_open/_row/_dot
 * @version 2.7 - the seal and unseal batches are ProtectionLevelChange::convergeBatch() passes (MailboxProtectionLevel)
 * @version 2.6 - the checklist's fixes are buttons for one form outside it (mailbox_protection_fix_form());
 *   a form inside the editor's form ended it early and left Save doing nothing
 * @version 2.5 - the Fortress receipt has a row for relay-sealed mail waiting to be opened (B46)
 * @version 2.4 - mailbox_protection_owner_has_unseal_work(): the reader's per-load question, asked
 *   of the distinct (mailbox, domain) pairs of the owner's sealed rows rather than the rows
 * @version 2.3 - mailbox_fortress_receipt_render(); the Private seal backlog and batch leave
 *   Fortress mail to MailboxFortressLevel; the unseal pass leaves only the mail key's rows
 * @version 2.2
 * @changelog 2.2 - the unseal batch leaves Fortress rows for the browser's custody walk;
 *   mailbox_protected_grant_error() checks the vault of the mailbox's seal
 *   scope (a Fortress holder needs a `mail` vault)
 * @changelog 2.1 - neither add-on asks for a second factor: the rows are about
 *   the domain and its readers, and mailbox_protection_facts() takes no acting user
 * @changelog 2.0 - add-ons instead of a third level: mailbox_protection_rows()
 *   takes the add-ons being switched on (relay_seal, send_lock), and
 *   mailbox_protection_addon_rows() gives the editor each add-on's own rows
 * @changelog 1.9 - every pass takes an optional MAILBOX scope, so one pulled-in
 *   mailbox raises and lowers through this same ceremony, and the sealing
 *   predicate asks the mailbox rather than its domain
 */

require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_mailbox_grants_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

/**
 * Gather the facts the row evaluation needs for a domain. One shape:
 *   passkeys_enabled          — bool
 *   relay_fronted             — bool (a MailboxRelay row fronts this deployment)
 *   aliases                   — [{alias_id, address, holders: [{user_id, name,
 *                                has_vault, has_prf_passkey}]}] for live aliases
 */
function mailbox_protection_facts(InboundEmailDomain $domain, int $alias_scope_id = 0): array {
	$settings = Globalvars::get_instance();

	require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
	$fronted = (MailboxRelay::active() !== null);

	$aliases_out = array();
	$holder_cache = array();
	// Scoped to ONE mailbox when the caller names it (raising a pulled-in mailbox
	// on its own, specs/mailbox_connect_flow.md § D) — the same checklist rows,
	// gathered for one address instead of every alias on the domain.
	$alias_filter = array('domain_id' => intval($domain->key), 'deleted' => false);
	$aliases = new MultiInboundEmailAlias($alias_filter);
	$aliases->load();
	foreach ($aliases as $alias) {
		if ($alias_scope_id > 0 && intval($alias->key) !== $alias_scope_id) {
			continue;
		}
		$holders = array();
		foreach (InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key)) as $uid) {
			$uid = intval($uid);
			if (!isset($holder_cache[$uid])) {
				$user = new User($uid, TRUE);
				$name = trim((string)$user->get('usr_first_name') . ' ' . (string)$user->get('usr_last_name'));
				if ($name === '') {
					$name = (string)$user->get('usr_email');
				}
				$prf = new MultiPasskey(array('user_id' => $uid, 'prf_capable' => true, 'deleted' => false));
				$prf->load();
				$holder_cache[$uid] = array(
					'user_id'         => $uid,
					'name'            => $name,
					'has_vault'       => (UserEncryptionVault::loadForUser($uid) !== null),
					'has_prf_passkey' => ($prf->count() > 0),
				);
			}
			$holders[] = $holder_cache[$uid];
		}
		$aliases_out[] = array(
			'alias_id' => intval($alias->key),
			'address'  => (string)$alias->get_full_address(),
			'holders'  => $holders,
		);
	}

	// The domain owner is who mail with NO mailbox seals to
	// (specs/mailbox_unmatched_sealing.md). The catch-all accepts mail for
	// addresses nobody created — postmaster@, typos, guesses — and that mail has
	// no mailbox and therefore no holder. Without an owner it cannot be sealed at
	// all, so at a sealing level the owner is a prerequisite, not a nicety.
	$owner_id = intval($domain->get('ied_owner_usr_user_id'));
	$owner_name = '';
	$owner_has_vault = false;
	if ($owner_id > 0) {
		$owner_user = new User($owner_id, TRUE);
		if ($owner_user->key) {
			$owner_name = trim((string)$owner_user->get('usr_first_name') . ' '
				. (string)$owner_user->get('usr_last_name'));
			if ($owner_name === '') {
				$owner_name = (string)$owner_user->get('usr_email');
			}
			$owner_has_vault = (UserEncryptionVault::loadForUser($owner_id) !== null);
		} else {
			$owner_id = 0;   // a deleted user is no owner at all
		}
	}

	$facts = array(
		'passkeys_enabled' => (bool)$settings->get_setting('passkeys_enabled'),
		'relay_fronted'    => $fronted,
		'aliases'          => $aliases_out,
		'scope_alias_id'   => $alias_scope_id,
	);

	// The domain owner is a fact about MAIL WITH NO MAILBOX, so it belongs to a
	// domain-wide raise only. Raising one pulled-in mailbox changes nothing about
	// where the domain's catch-all mail seals, and demanding a domain owner for it
	// would be a blocker invented by the scoping.
	if ($alias_scope_id <= 0) {
		$facts['domain_owner_id']        = $owner_id;
		$facts['domain_owner_name']      = $owner_name;
		$facts['domain_owner_has_vault'] = $owner_has_vault;
	}

	return $facts;
}

/**
 * Evaluate the ceremony rows for a target level plus the add-ons being switched
 * on. Pure — facts in, rows out. $addons: ['relay_seal' => bool,
 * 'send_lock' => bool]; an add-on absent or false contributes nothing.
 * Each row: {id, severity: required|recommended|info, status: pass|fail|warn|info,
 * label, summary, actions: [{type, ...}]}. Action types:
 *   remove_grant {alias_id, user_id, name}  — inline one-reader fix
 *   add_reader   {alias_id}                 — holderless mailbox fix
 *   vault_self   {}                         — session user sets up their vault
 *   passkey_self {}                         — session user enrolls a passkey
 *   set_domain_owner {}                     — choose who owns the domain
 */
function mailbox_protection_rows(array $facts, string $target, int $acting_user_id,
		array $addons = array()): array {
	$rows = array();

	// Platform kill switch: vault setup itself runs through a PRF passkey, so
	// with passkeys off nothing below can be fixed. One loud required row.
	if (!$facts['passkeys_enabled']) {
		$rows[] = array('id' => 'passkeys_platform', 'severity' => 'required', 'status' => 'fail',
			'label' => 'Passkeys available',
			'summary' => 'Passkeys are disabled on this deployment, and vault setup needs them. '
				. 'Turn on the passkeys setting in admin Settings, then return here.',
			'actions' => array());
	}

	// One reader per mailbox — the sealing model is one owner, one key.
	$shared = array();
	$holderless = array();
	foreach ($facts['aliases'] as $a) {
		if (count($a['holders']) > 1) {
			$shared[] = $a;
		} elseif (count($a['holders']) === 0) {
			$holderless[] = $a;
		}
	}
	if (count($shared)) {
		foreach ($shared as $a) {
			$actions = array();
			foreach ($a['holders'] as $h) {
				$actions[] = array('type' => 'remove_grant', 'alias_id' => $a['alias_id'],
					'user_id' => $h['user_id'], 'name' => $h['name']);
			}
			$rows[] = array('id' => 'single_reader:' . $a['alias_id'], 'severity' => 'required', 'status' => 'fail',
				'label' => 'One reader — ' . $a['address'],
				'summary' => 'Protected mail is sealed to one person\'s key, so a protected mailbox has exactly '
					. 'one reader. ' . $a['address'] . ' currently has ' . count($a['holders'])
					. ' — remove access for everyone but its owner.',
				'actions' => $actions);
		}
	}
	if (count($holderless)) {
		foreach ($holderless as $a) {
			$rows[] = array('id' => 'has_reader:' . $a['alias_id'], 'severity' => 'required', 'status' => 'fail',
				'label' => 'Mailbox has a reader — ' . $a['address'],
				'summary' => $a['address'] . ' has no member, so its mail would have no one to seal to. '
					. 'Add its owner on the mailbox.',
				'actions' => array(array('type' => 'add_reader', 'alias_id' => $a['alias_id'])));
		}
	}
	if (!count($shared) && !count($holderless) && count($facts['aliases'])) {
		$rows[] = array('id' => 'single_reader', 'severity' => 'required', 'status' => 'pass',
			'label' => 'One reader per mailbox',
			'summary' => 'Each mailbox on this domain has exactly one reader.', 'actions' => array());
	}

	// Every reader holds a vault — the key their mail seals to. Evaluated per
	// holder (the sealing target), never for the admin running the ceremony.
	$holders = array();
	foreach ($facts['aliases'] as $a) {
		foreach ($a['holders'] as $h) {
			$holders[$h['user_id']] = $h;
		}
	}
	$no_vault = array_filter($holders, function ($h) { return !$h['has_vault']; });
	if (count($no_vault)) {
		foreach ($no_vault as $h) {
			if ($h['user_id'] === $acting_user_id) {
				$rows[] = array('id' => 'holder_vault:' . $h['user_id'], 'severity' => 'required', 'status' => 'fail',
					'label' => 'Your vault',
					'summary' => 'Your mail will be sealed to your personal vault, and you don\'t have one yet. '
						. 'Set it up now — you\'ll come straight back here.',
					'actions' => array(array('type' => 'vault_self')));
			} else {
				$rows[] = array('id' => 'holder_vault:' . $h['user_id'], 'severity' => 'required', 'status' => 'fail',
					'label' => 'Vault — ' . $h['name'],
					'summary' => $h['name'] . ' reads a mailbox on this domain and has no vault yet. Only they '
						. 'can create it (it\'s their key, not yours): ask them to set it up from their '
						. 'Security page, then return here.',
					'actions' => array());
			}
		}
	} elseif (count($holders)) {
		$rows[] = array('id' => 'holder_vault', 'severity' => 'required', 'status' => 'pass',
			'label' => 'Reader vaults',
			'summary' => 'Every reader\'s vault is ready to seal to.', 'actions' => array());
	}

	// The domain owner — whose key mail with no mailbox seals to. Absent from
	// $facts means an older caller that never resolved it; skip rather than block.
	if (array_key_exists('domain_owner_id', $facts)) {
		$owner_id = intval($facts['domain_owner_id']);
		$owner_name = (string)$facts['domain_owner_name'];
		if ($owner_id <= 0) {
			$rows[] = array('id' => 'domain_owner', 'severity' => 'required', 'status' => 'fail',
				'label' => 'Domain owner',
				'summary' => 'Not all mail arrives in a mailbox. Anything sent to an address you have not '
					. 'created — postmaster@, a typo, an address a spammer guessed — is accepted for the '
					. 'domain itself, and it seals to the domain\'s owner. This domain has no owner, so that '
					. 'mail would be stored unencrypted. Choose who owns this domain first.',
				'actions' => array(array('type' => 'set_domain_owner')));
		} elseif (!$facts['domain_owner_has_vault']) {
			if ($owner_id === $acting_user_id) {
				$rows[] = array('id' => 'domain_owner_vault', 'severity' => 'required', 'status' => 'fail',
					'label' => 'Your vault (domain owner)',
					'summary' => 'You own this domain, so mail that arrives for an address without a mailbox '
						. 'seals to your vault — and you don\'t have one yet. Set it up now; you\'ll come '
						. 'straight back here.',
					'actions' => array(array('type' => 'vault_self')));
			} else {
				$rows[] = array('id' => 'domain_owner_vault', 'severity' => 'required', 'status' => 'fail',
					'label' => 'Vault — ' . $owner_name . ' (domain owner)',
					'summary' => $owner_name . ' owns this domain, so mail arriving for an address with no '
						. 'mailbox seals to their vault. They have none yet, and only they can create it. '
						. 'Ask them to set it up from their Security page, then return here.',
					'actions' => array());
			}
		} else {
			$rows[] = array('id' => 'domain_owner', 'severity' => 'required', 'status' => 'pass',
				'label' => 'Domain owner',
				'summary' => 'Mail arriving for an address with no mailbox seals to ' . $owner_name . '.',
				'actions' => array());
		}
	}

	// Unlock by touch — recommended. Vault setup enrolls a PRF passkey, so this
	// is normally green the moment the vault row is; it stays a separate row so
	// a holder whose passkey was removed sees exactly what to restore.
	if ($facts['passkeys_enabled'] && count($holders)) {
		$no_prf = array_filter($holders, function ($h) { return !$h['has_prf_passkey']; });
		if (count($no_prf)) {
			foreach ($no_prf as $h) {
				$self = ($h['user_id'] === $acting_user_id);
				$rows[] = array('id' => 'holder_passkey:' . $h['user_id'], 'severity' => 'recommended', 'status' => 'warn',
					'label' => 'Unlock by touch' . ($self ? '' : ' — ' . $h['name']),
					'summary' => ($self ? 'You have' : $h['name'] . ' has') . ' no passkey that can unlock the '
						. 'vault by touch — reading protected mail will always need a bypass phrase or a '
						. 'recovery code.',
					'actions' => $self ? array(array('type' => 'passkey_self')) : array());
			}
		} else {
			$rows[] = array('id' => 'holder_passkey', 'severity' => 'recommended', 'status' => 'pass',
				'label' => 'Unlock by touch',
				'summary' => 'Every reader can unlock with a passkey.', 'actions' => array());
		}
	}

	foreach (mailbox_protection_addon_rows($facts, $addons) as $r) {
		$rows[] = $r;
	}

	return $rows;
}

/**
 * The rows an add-on adds on top of its level's rows — only those. The domain
 * editor renders each add-on's rows beside its switch; mailbox_protection_rows()
 * folds them into the level's list for the server-side gate.
 */
function mailbox_protection_addon_rows(array $facts, array $addons): array {
	$relay = !empty($addons['relay_seal']);
	$send  = !empty($addons['send_lock']);
	$rows = array();
	if ($relay) {
		$rows[] = !empty($facts['relay_fronted'])
			? array('id' => 'relay_fronted', 'severity' => 'required', 'status' => 'pass',
				'label' => 'Relay in front',
				'summary' => 'Mail arrives through your relay, so it can be sealed before it reaches this server.',
				'actions' => array())
			: array('id' => 'relay_fronted', 'severity' => 'required', 'status' => 'fail',
				'label' => 'Relay in front',
				'summary' => 'Sealing at the relay needs a relay in front of this server. Set one up in the '
					. 'Relay section on the Server tab first.',
				'actions' => array());
	}
	if ($send) {
		$rows[] = array('id' => 'send_lock_next', 'severity' => 'info', 'status' => 'info',
			'label' => 'What happens next',
			'summary' => 'After you save, you\'ll publish the protected DNS records and turn on send protection '
				. '— the next screen walks through it. Mail keeps flowing throughout.',
			'actions' => array());
	}
	return $rows;
}

/**
 * The refusal message for a grant-list change on a protected mailbox, or null
 * when the change is fine (specs/mailbox_protection_ceremony.md § 2b). Editors
 * call this BEFORE saving so the operator sees the reason on the form they are
 * looking at; InboundEmailMailboxGrant::sync_for_alias() applies the identical
 * rule at the write itself, so the raised state cannot be corrupted by a path
 * that forgets to ask.
 *
 * $alias, when given, is the mailbox being edited — its own level wins over the
 * domain's (specs/mailbox_connect_flow.md § D). Without one the domain's level
 * is the answer, which is right for a mailbox that does not exist yet.
 */
function mailbox_protected_grant_error(InboundEmailDomain $domain, array $user_ids,
		?InboundEmailAlias $alias = null): ?string {
	$seals = ($alias !== null && $alias->key) ? $alias->seals_content()
		: ($domain->key && $domain->seals_content());
	$scope = InboundEmailMessage::sealScopeFor(($alias !== null && $alias->key) ? intval($alias->key) : null,
		$domain->key ? intval($domain->key) : null);
	return InboundEmailMailboxGrant::grant_set_error($seals, $user_ids, $scope);
}

/** Whether every required row passes (the raise gate). */
function mailbox_protection_required_ok(array $rows): bool {
	foreach ($rows as $row) {
		if ($row['severity'] === 'required' && $row['status'] !== 'pass') {
			return false;
		}
	}
	return true;
}

/** The first failing required row's summary, for the server-side refusal message. */
function mailbox_protection_first_failure(array $rows): string {
	foreach ($rows as $row) {
		if ($row['severity'] === 'required' && $row['status'] !== 'pass') {
			return $row['summary'];
		}
	}
	return '';
}

/**
 * SQL: a message the seal pass owes work, written once so the pass, the
 * backlog count and the Setup tab cannot disagree. It is not sealed yet; or it
 * is while the raw copy it was stored with, or the file of an attachment, is
 * not; or a lowering that stopped may have left files of it open. A
 * pending-parse row is none of these: the relay sealed it.
 */
function mailbox_protection_unsealed_sql(string $tbl): string {
	return "({$tbl}.iem_pending_parse = false AND ({$tbl}.iem_content_sealed = false OR "
		. mailbox_protection_plain_raw_sql($tbl) . ' OR ' . mailbox_protection_plain_files_sql($tbl)
		. ' OR ' . mailbox_protection_half_lowered_sql($tbl) . "))";
}

/** SQL: a sealed message with an attachment whose file is not sealed (InboundEmailMessage::sealPlainAttachments()). */
function mailbox_protection_plain_files_sql(string $tbl): string {
	return "({$tbl}.iem_content_sealed = true AND EXISTS (
		SELECT 1 FROM ima_inbound_message_attachments pfa JOIN fil_files pff ON pff.fil_file_id = pfa.ima_fil_file_id
		 WHERE pfa.ima_iem_inbound_email_message_id = {$tbl}.iem_inbound_email_message_id
		   AND pfa.ima_is_sealed = false AND pff.fil_content_sealed = false))";
}

/** SQL: a sealed message some of whose files a lowering may have opened (InboundEmailMessage::settleStoppedLowering()). */
function mailbox_protection_half_lowered_sql(string $tbl): string {
	return "({$tbl}.iem_content_sealed = true AND {$tbl}.iem_unseal_attempt_time IS NOT NULL
		AND NOT " . InboundEmailMessage::mailKeySql("{$tbl}.iem_sealed_key") . ")";
}

/** SQL: a sealed message whose stored raw copy is not sealed. */
function mailbox_protection_plain_raw_sql(string $tbl): string {
	return "({$tbl}.iem_content_sealed = true AND {$tbl}.iem_raw_sealed = false
		AND ({$tbl}.iem_raw_storage_driver IN ('local', 'cloud') OR COALESCE({$tbl}.iem_raw_message, '') <> ''))";
}

/**
 * SQL: FROM and WHERE of the send attempts the seal pass owes work, `t`, on
 * one domain (the one parameter): recorded while their mailbox was Standard, on
 * one that is Private, with whom the message went to in the clear
 * (MailboxSendAttempt::unsealedSql()). An attempt takes the level of its own
 * mailbox. A Fortress mailbox's go with its messages (MailboxFortressLevel).
 */
function mailbox_protection_unsealed_attempts_sql(int $alias_scope_id = 0): string {
	return "FROM mst_mailbox_send_attempts t
		 JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = t.mst_iea_inbound_email_alias_id
		 JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
		 WHERE d.ied_inbound_email_domain_id = ?
		   AND " . MailboxSendAttempt::unsealedSql('t') . "
		   AND " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " = '" . InboundEmailDomain::LEVEL_PRIVATE . "'"
		. ($alias_scope_id > 0 ? ' AND a.iea_inbound_email_alias_id = ' . $alias_scope_id : '');
}

/** The send attempts in the backlog (mailbox_protection_unsealed_attempts_sql()). */
function mailbox_protection_attempt_backlog_count(int $domain_id, int $alias_scope_id = 0): int {
	$stmt = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT COUNT(*) ' . mailbox_protection_unsealed_attempts_sql($alias_scope_id));
	$stmt->execute(array($domain_id));
	return intval($stmt->fetchColumn());
}

/**
 * Unsealed rows on a domain — the backlog a raise must converge: messages
 * (mailbox_protection_unsealed_sql()) and the send attempts recorded before it.
 * Messages in Trash count: one can be restored, and where Trash is kept for
 * good its plain copy would be too.
 *
 * Only rows whose MAILBOX seals are counted (specs/mailbox_connect_flow.md
 * § D): a Standard mailbox's plaintext is correct, not backlog, and counting it
 * would leave the receipt's progress row stuck at a number nothing can move.
 *
 * A pending-parse row is excluded: the relay already sealed it to the owner's
 * vault public key, and it holds no plaintext for this pass to seal. Counting
 * it would report a sealed message as backlog and hand the seal batch a row
 * whose only content is a blob it cannot open.
 */
function mailbox_protection_backlog_count(int $domain_id, int $alias_scope_id = 0): int {
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare(
		"SELECT COUNT(*) FROM iem_inbound_email_messages m
		 " . mailbox_protection_posture_join() . "
		 WHERE m.iem_ied_inbound_email_domain_id = ?
		   AND " . mailbox_protection_unsealed_sql('m') . "
		   -- Private only: Fortress mail moves in its owner's window (MailboxFortressLevel).
		   AND " . InboundEmailAlias::effectiveLevelSql('a', 'd') . " = '" . InboundEmailDomain::LEVEL_PRIVATE . "'"
		. mailbox_protection_alias_scope_sql($alias_scope_id, 'm'));
	$stmt->execute(array($domain_id));
	return intval($stmt->fetchColumn()) + mailbox_protection_attempt_backlog_count($domain_id, $alias_scope_id);
}

/**
 * What one mailbox holds in the clear, whatever its level: the messages and
 * send attempts a raise would have to seal, Trash included. The backlog above
 * counts only a mailbox that seals already, so it answers 0 before a raise.
 */
function mailbox_protection_plain_count(int $alias_id): int {
	$stmt = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT (SELECT COUNT(*) FROM iem_inbound_email_messages m
		   WHERE m.iem_iea_inbound_email_alias_id = :alias AND ' . mailbox_protection_unsealed_sql('m') . ')
		 + (SELECT COUNT(*) FROM mst_mailbox_send_attempts t
		   WHERE t.mst_iea_inbound_email_alias_id = :alias2 AND ' . MailboxSendAttempt::unsealedSql('t') . ')');
	$stmt->execute(array(':alias' => $alias_id, ':alias2' => $alias_id));
	return intval($stmt->fetchColumn());
}

/**
 * The joins that put a message row's effective protection posture in reach:
 * its mailbox (LEFT — the catch-all has none) and its domain.
 */
function mailbox_protection_posture_join(): string {
	return 'LEFT JOIN iea_inbound_email_aliases a
			ON a.iea_inbound_email_alias_id = m.iem_iea_inbound_email_alias_id
		 JOIN ied_inbound_email_domains d
			ON d.ied_inbound_email_domain_id = m.iem_ied_inbound_email_domain_id';
}

/** True-when-sealing predicate for a query carrying the posture join above. */
function mailbox_protection_seals_sql(): string {
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
	return InboundEmailAlias::effectiveLevelSql('a', 'd') . " IN ('"
		. InboundEmailDomain::LEVEL_PRIVATE . "','" . InboundEmailDomain::LEVEL_FORTRESS . "')";
}

/**
 * Does $user_id own a sealed (or pending-parse) live row whose mailbox no
 * longer seals — the work mailbox/unseal_batch converges? The reader asks on
 * every page load, and the answer is almost always no.
 *
 * Posture is a property of a row's (mailbox, domain) pair, so the question is
 * asked of the distinct pairs the owner's sealed rows carry — a handful — and
 * never of the rows themselves. The pairs are read by skip-scanning the owner
 * index (InboundEmailMessage's sealed-rows-by-owner index): one index probe
 * per pair, however many rows each holds. Pairs, not mailboxes: a Sent copy of
 * a reply is filed under the From mailbox with the SOURCE's domain, so a
 * mailbox's rows may carry a domain other than its own, and an inherited level
 * then comes from that domain. Rows with no domain are outside the posture join
 * and so never work.
 */
function mailbox_protection_owner_has_unseal_work(int $user_id): bool {
	if ($user_id <= 0) {
		return false;
	}
	// Spelled exactly as the index's predicate, so the planner uses it.
	$rows = "FROM iem_inbound_email_messages
		WHERE iem_sealed_owner_user_id = ?
		  AND (iem_content_sealed = true OR iem_pending_parse = true) AND iem_delete_time IS NULL
		  AND iem_ied_inbound_email_domain_id IS NOT NULL";
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare(
		"WITH RECURSIVE pairs(alias_id, domain_id) AS (
			(SELECT iem_iea_inbound_email_alias_id, iem_ied_inbound_email_domain_id $rows
			   AND iem_iea_inbound_email_alias_id IS NOT NULL
			 ORDER BY 1, 2 LIMIT 1)
			UNION ALL
			SELECT n.alias_id, n.domain_id FROM pairs p CROSS JOIN LATERAL (
				SELECT iem_iea_inbound_email_alias_id AS alias_id, iem_ied_inbound_email_domain_id AS domain_id $rows
				  AND iem_iea_inbound_email_alias_id IS NOT NULL
				  AND (iem_iea_inbound_email_alias_id, iem_ied_inbound_email_domain_id) > (p.alias_id, p.domain_id)
				ORDER BY 1, 2 LIMIT 1) n
		), bare(domain_id) AS (
			(SELECT iem_ied_inbound_email_domain_id $rows
			   AND iem_iea_inbound_email_alias_id IS NULL
			 ORDER BY 1 LIMIT 1)
			UNION ALL
			SELECT n.domain_id FROM bare b CROSS JOIN LATERAL (
				SELECT iem_ied_inbound_email_domain_id AS domain_id $rows
				  AND iem_iea_inbound_email_alias_id IS NULL
				  AND iem_ied_inbound_email_domain_id > b.domain_id
				ORDER BY 1 LIMIT 1) n
		), scope AS (
			SELECT alias_id, domain_id FROM pairs
			UNION ALL SELECT NULL::bigint, domain_id FROM bare
		)
		SELECT 1 FROM scope s
		LEFT JOIN iea_inbound_email_aliases a ON a.iea_inbound_email_alias_id = s.alias_id
		JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = s.domain_id
		WHERE NOT (" . mailbox_protection_seals_sql() . ")
		LIMIT 1");
	$stmt->execute(array($user_id, $user_id, $user_id, $user_id));
	return (bool)$stmt->fetchColumn();
}

/** Sealed rows on a domain, Trash included as in the backlog — the receipt's
 *  "N earlier messages sealed" fact. Counted from real state so the number stays
 *  truthful across resumed or no-JS sealing runs. A row the pass still owes work
 *  is in the backlog, not here. */
function mailbox_protection_sealed_count(int $domain_id, int $alias_scope_id = 0): int {
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare(
		"SELECT COUNT(*) FROM iem_inbound_email_messages m
		 WHERE m.iem_ied_inbound_email_domain_id = ?
		   AND m.iem_content_sealed = true AND NOT " . mailbox_protection_unsealed_sql('m')
		. mailbox_protection_alias_scope_sql($alias_scope_id, 'm'));
	$stmt->execute(array($domain_id));
	return intval($stmt->fetchColumn());
}

/**
 * The extra WHERE clause narrowing a domain-wide message query to one mailbox,
 * or '' for the whole domain. Written once so the count, the seal pass and the
 * receipt can never disagree about which rows a scoped raise covers. The id is
 * cast to int, so it is never a value from outside.
 */
function mailbox_protection_alias_scope_sql(int $alias_scope_id, string $tbl = ''): string {
	$col = ($tbl !== '' ? $tbl . '.' : '') . 'iem_iea_inbound_email_alias_id';
	return $alias_scope_id > 0 ? ' AND ' . $col . ' = ' . intval($alias_scope_id) : '';
}

/**
 * Seal one bounded batch of a domain's unsealed rows, messages and send
 * attempts, to each mailbox's
 * holder vault — the same per-row work as delivery — driveable from any
 * admin session: sealing uses only the
 * holder's vault PUBLIC key. A row belonging to no mailbox seals to the domain
 * owner instead (specs/mailbox_unmatched_sealing.md). Rows with nobody to seal
 * to are skipped
 * (counted in remaining; the Setup tab's backlog row keeps them loud), and
 * pending-parse rows are never selected — they carry no plaintext, so sealing
 * one would store empty content under a fresh key and mark it done.
 * One ProtectionLevelChange::convergeBatch() pass over MailboxSealConvergence:
 * at most $limit rows and the platform's byte budget.
 * THE CALLER has asked the messages' write level, or a stricter one: the pass
 * rewrites the holder's own attachment files and lists, which their models
 * refuse to anybody else, so it writes past them (rule_checked_write()).
 * Returns ['sealed' => rows this pass sealed, 'remaining' => rows left,
 * 'sealed_total' => the messages sealed by now, which is what the receipt states].
 */
function mailbox_protection_seal_batch(InboundEmailDomain $domain, int $limit = 200,
		int $alias_scope_id = 0): array {
	$pass = SystemBase::rule_checked_write(function () use ($domain, $alias_scope_id, $limit) {
		return ProtectionLevelChange::convergeBatch(new MailboxSealConvergence($domain, $alias_scope_id, $limit));
	});
	return array('sealed' => $pass['converted'], 'remaining' => $pass['remaining'],
		'sealed_total' => mailbox_protection_sealed_count(intval($domain->key), $alias_scope_id));
}

/**
 * Unseal one bounded batch of sealed rows back to plaintext on domains that
 * no longer seal (specs/mailbox_lowering_unseal.md). Caller-scoped by
 * construction: unsealing needs the per-message DEK, which unwraps only
 * inside the sealed OWNER's unlock window — so this session converges only
 * rows sealed to $caller_user_id, and only while their window is open.
 * $domain null means every non-sealing scope (the reader-driven path).
 * Anything that still seals is never touched, at any layer — and the question
 * is asked of the MAILBOX (specs/mailbox_connect_flow.md § D), so a still-Private
 * pulled-in mailbox on a lowered domain keeps its mail sealed while its
 * neighbours converge. $alias_scope_id narrows a domain pass to one mailbox,
 * which is what a single-mailbox lowering converges.
 *
 * Each pass first drains the caller's pending-parse rows (a lowered relay-sealed
 * domain's relay blobs — DeferredIngest parses and re-seals them, and a later
 * pass unseals the result), then unseals up to $limit rows
 * (MailboxUnsealConvergence through ProtectionLevelChange::convergeBatch()). Batches are small
 * ($limit 25, not sealing's 200) because unsealing rewrites attachment bytes.
 *
 * Returns:
 *   unsealed         — rows converged this pass
 *   own_remaining    — caller-owned rows still sealed or pending
 *   others_remaining — rows sealed to other holders (this session can never
 *                      touch them; they converge from those holders' sessions)
 */
function mailbox_protection_unseal_batch(?InboundEmailDomain $domain, int $caller_user_id,
		int $limit = 25, int $alias_scope_id = 0): array {
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/DeferredIngest.php'));

	if ($domain !== null && !$domain->key) {
		return array('unsealed' => 0, 'own_remaining' => 0, 'others_remaining' => 0);
	}
	$convergence = new MailboxUnsealConvergence($domain, $caller_user_id, $alias_scope_id, $limit);

	$key = VaultUnlock::secretKey($caller_user_id);
	if ($key === null) {
		$c = $convergence->counts();
		return array('unsealed' => 0, 'own_remaining' => $c['own'], 'others_remaining' => $c['others'], 'locked' => true);
	}

	// Pending-parse rows first — DeferredIngest is caller-scoped already.
	DeferredIngest::drainForUser($caller_user_id, $key);

	$pass = ProtectionLevelChange::convergeBatch($convergence);
	$c = $convergence->counts();
	$result = array('unsealed' => $pass['converted'], 'own_remaining' => $c['own'], 'others_remaining' => $c['others']);
	if ($pass['locked']) {
		$result['locked'] = true;
	}
	return $result;
}

/**
 * A receipt's status dot. $live marks the one dot the shared batch loop
 * recolors as it works (data-ceremony-dot); the rest are static facts.
 */
function mailbox_receipt_dot(string $status, bool $live = false): string {
	$color = array('pass' => '#28a745', 'fail' => '#dc3545', 'warn' => '#ffc107', 'info' => '#6c757d');
	return '<span class="receipt-dot"' . ($live ? ' data-ceremony-dot' : '')
		. ' style="display:inline-block;width:10px;height:10px;border-radius:50%;background:'
		. ($color[$status] ?? '#6c757d') . ';margin-right:8px;flex:none;"></span>';
}

/**
 * One fact on a receipt: a dot and its text. $li_attrs and $text_attrs are
 * pre-escaped attribute strings (ids and data- hooks the page scripts use).
 */
function mailbox_receipt_row(string $status, string $text, string $li_attrs = '', string $text_attrs = '',
		bool $live = false): string {
	return '<li' . $li_attrs . ' style="display:flex;align-items:baseline;margin:.5rem 0;">'
		. mailbox_receipt_dot($status, $live) . '<div' . $text_attrs . '>' . $text . '</div></li>';
}

/** The receipt card's frame; $attrs carries its id and data- hooks, pre-escaped. */
function mailbox_receipt_open(string $attrs): string {
	return '<div' . $attrs . ' style="border:1px solid #d8dee4;border-radius:8px;padding:1rem 1.25rem;margin-bottom:1rem;">';
}

/**
 * The Fortress receipt (specs/client_custody_mail.md § R8), one card for both
 * directions, driven in place by mailbox_fortress_level.js:
 *   - at Fortress: new mail seals to the owner's device key; earlier messages
 *     move to it in their unlock window as the vault's deferred work, and the
 *     card follows the count (mailbox/fortress_backlog);
 *   - off Fortress: messages still on the device key wait for the owner's
 *     browser to move them back (JoinerySealed.changeCustody), one button.
 *   Off Fortress, relay-sealed messages still waiting to be opened (`waiting`)
 *   have their own row: the browser opens them first, and only then can they
 *   move back (specs/client_custody_mail.md B46).
 * At Fortress it also lists the messages whose move failed, each with a button
 * that keeps it as it is (the domain editor's fortress_keep_message action).
 * $state: raise_backlog, lower_backlog, waiting, window_open, is_fortress,
 * not_moved (MailboxFortressLevel::notMoved()), kept (how many are kept as they
 * are) and editor_url, which the buttons post to.
 */
function mailbox_fortress_receipt_render(InboundEmailDomain $domain, array $state): string {
	$raise = intval($state['raise_backlog'] ?? 0);
	$lower = intval($state['lower_backlog'] ?? 0);
	$waiting = intval($state['waiting'] ?? 0);
	$is_fortress = !empty($state['is_fortress']);
	$window_open = !empty($state['window_open']);
	$kept = intval($state['kept'] ?? 0);
	$not_moved = $is_fortress ? (array)($state['not_moved'] ?? array()) : array();
	$plural = function (int $n, string $one) { return $n . ' ' . $one . ($n === 1 ? '' : 's'); };
	$row = function (string $id, string $status, string $text) {
		return mailbox_receipt_row($status, $text, ' id="' . $id . '"', ' class="fortress-receipt-text"');
	};

	$html = mailbox_receipt_open(' id="fortress-receipt"'
		. ' data-domain-id="' . intval($domain->key) . '"'
		. ' data-direction="' . ($is_fortress ? 'raise' : 'lower') . '"'
		. ' data-backlog="' . ($is_fortress ? $raise : $lower) . '"'
		. ($kept > 0 ? ' data-kept="' . $kept . '"' : '')
		// What the browser names when it asks before moving anything.
		. (!$is_fortress && $lower > 0 ? ' data-changes="' . htmlspecialchars(json_encode(MailboxFortressLevel::loweringChanges(
			(int)SessionControl::get_instance()->get_user_id(), intval($domain->key))), ENT_QUOTES) . '"' : ''));
	$html .= '<h3 style="margin-top:0;">This domain is now ' . htmlspecialchars(ucfirst($domain->security_level())) . '</h3>';
	$html .= '<ul style="list-style:none;padding:0;margin:0;">';
	if ($is_fortress) {
		$html .= $row('fortress-new-row', 'pass', 'New mail is sealed to your devices\' key as it arrives');
		if ($raise === 0) {
			$html .= $row('fortress-move-row', 'pass', 'Every earlier message is on your device key'
				. ($kept > 0 ? ', except ' . $kept . ' kept as ' . ($kept === 1 ? 'it was' : 'they were') : ''));
		} elseif ($window_open) {
			$html .= $row('fortress-move-row', 'warn', 'Moving earlier messages to your device key — '
				. $plural($raise, 'message') . ' to go&hellip;');
		} else {
			$html .= $row('fortress-move-row', 'warn', $plural($raise, 'earlier message') . ' still to move to your device key. '
				. 'They move while you are signed in with your vault unlocked; until then they read as before.');
		}
	} else {
		if ($waiting > 0) {
			$html .= $row('fortress-waiting-row', 'warn', $plural($waiting, 'new message') . ' sealed at the relay '
				. ($waiting === 1 ? 'is' : 'are') . ' waiting to be opened on your device. Open the mailbox with your vault '
				. 'unlocked; then ' . ($waiting === 1 ? 'it moves' : 'they move') . ' back like the rest.');
		}
		if ($lower === 0 && $waiting > 0) {
			$html .= $row('fortress-move-row', 'info', 'Every message already opened is back on this server\'s key');
		} elseif ($lower === 0) {
			$html .= $row('fortress-move-row', 'pass', 'Every message is back on this server\'s key');
		} else {
			$html .= $row('fortress-move-row', 'warn', $plural($lower, 'message') . ' can still be opened only on your devices. '
				. 'Your browser moves ' . ($lower === 1 ? 'it' : 'them') . ' back to this server\'s key.');
		}
	}
	$html .= '</ul>';
	if ($not_moved) {
		$html .= '<div id="fortress-not-moved" style="margin-top:.75rem;"><p>' . (count($not_moved) === 1 ? 'This message' : 'These messages')
			. ' could not be moved. The move is tried again every hour or so while your vault is unlocked, but a message that is '
			. 'damaged never moves. Keeping a message as it is means this server can go on reading it, as it could before.</p>'
			. '<ul style="list-style:none;padding:0;margin:0;">';
		foreach ($not_moved as $m) {
			list($stored, $stays) = $m['sealed']
				? array('sealed at Private', 'It stays sealed at Private: this server can open it while your vault is unlocked.')
				: array('stored unencrypted', 'It stays stored unencrypted on this server.');
			$html .= '<li style="margin:.5rem 0;">' . htmlspecialchars($m['received'])
				. ((string)$m['sender'] !== '' ? ', from ' . htmlspecialchars($m['sender']) : '')
				. ((string)$m['subject'] !== '' ? ': <strong>' . htmlspecialchars($m['subject']) . '</strong>' : '')
				. ($m['sender'] === null && !$window_open ? ' (unlock your vault to see who sent it)' : '')
				. ', ' . $stored . ($m['in_trash'] ? ', in Trash' : '') . ' '
				. PublicPageBase::action_button('Keep this message as it is', (string)($state['editor_url'] ?? ''), array(
					'hidden' => array('action' => 'fortress_keep_message', 'ied_inbound_email_domain_id' => intval($domain->key),
						'message_id' => $m['id']),
					'class' => 'btn btn-sm btn-secondary',
					'confirm' => 'Keep this message as it is? ' . $stays . ' It is not moved to your device key.',
					'confirm_label' => 'Keep it as it is',
					'model' => $domain, 'verb' => 'write',
				)) . '</li>';
		}
		$html .= '</ul>' . (count($not_moved) >= MailboxFortressLevel::NOT_MOVED_SHOWN ? '<p>More are shown once these are dealt with.</p>' : '') . '</div>';
	}
	$html .= '<div style="margin-top:.75rem;display:flex;gap:.5rem;flex-wrap:wrap;">';
	if (!$is_fortress && $lower > 0) {
		$html .= '<button type="button" id="fortress-lower-button" class="btn btn-primary">Move them now</button>';
	}
	// The member mailbox page carries the vault client that opens end-to-end mail.
	$html .= '<a class="btn btn-secondary" href="/profile/mailbox/mailbox">Open mailbox</a>';
	$html .= '</div></div>';
	return $html;
}

/** The id of the one form every checklist fix posts through. */
const MAILBOX_PROTECTION_FIX_FORM = 'protection-fix-form';

/**
 * A checklist fix: a submit button for the form mailbox_protection_fix_form()
 * emits, carrying its own target and fields in formaction. The checklist sits
 * inside the editor's own form, and a form written inside a form ends the
 * outer one where the inner one closes, leaving the editor's Save button in no
 * form at all. So the checklist itself never contains a form.
 */
function mailbox_protection_fix_button(string $label, string $editor_url, array $fields,
		string $style, string $confirm = ''): string {
	$target = $editor_url . (strpos($editor_url, '?') === false ? '?' : '&') . http_build_query($fields);
	// A submit button with data-jy-confirm asks in the kit's modal, then
	// submits as itself, so its formaction still names the target (base.js).
	$ask = ($confirm !== '') ? ' data-jy-confirm="' . htmlspecialchars($confirm, ENT_QUOTES) . '"' : '';
	return ' <button type="submit" form="' . MAILBOX_PROTECTION_FIX_FORM . '" formaction="'
		. htmlspecialchars($target) . '" class="btn btn-sm ' . $style . '" style="margin-left:.5rem;"'
		. $ask . '>' . htmlspecialchars($label) . '</button>';
}

/**
 * The form the checklist's fix buttons submit. Emit it once on any page that
 * renders mailbox_protection_render(), after that page's own form closes,
 * passing that form's token ($formwriter->getCSRFToken()).
 */
function mailbox_protection_fix_form(?string $csrf_token): string {
	return '<form id="' . MAILBOX_PROTECTION_FIX_FORM . '" method="post" class="d-none">'
		. ($csrf_token !== null && $csrf_token !== ''
			? '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars($csrf_token) . '">' : '')
		. '</form>';
}

/**
 * Render the ceremony checklist for the domain editor. $urls carries the
 * editor's own URL (for the remove-grant forms and vault/passkey returns):
 *   editor_url — this domain's editor page (absolute path)
 *   alias_url  — the alias editor base
 *   shown      — true to draw it visible; otherwise it ships hidden for the
 *                domain editor to reveal when a higher card is picked
 * $target names the destination level so the heading reads as the sentence the
 * receipt later resolves ("Before this domain can be Private"). $scope_label
 * replaces "this domain" when the checklist is for ONE mailbox — saying the
 * domain there would promise something the raise does not do. $heading, when
 * given, replaces the whole heading — an add-on's rows are headed by the add-on
 * ("Before Seal at the relay can be on"), not by a level.
 */
function mailbox_protection_render(array $rows, InboundEmailDomain $domain, array $urls,
		string $target = '', string $scope_label = '', string $heading = ''): string {
	$dot = function ($status) {
		$color = array('pass' => '#28a745', 'fail' => '#dc3545', 'warn' => '#ffc107', 'info' => '#6c757d');
		return '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:'
			. ($color[$status] ?? '#6c757d') . ';margin-right:8px;flex:none;"></span>';
	};
	$security_url = '/profile/security?return=' . urlencode($urls['editor_url']);

	$all_green = true;
	foreach ($rows as $r) {
		if ($r['status'] === 'fail' || $r['status'] === 'warn') {
			$all_green = false;
			break;
		}
	}

	$html = '<div id="protection-ceremony"' . (empty($urls['shown']) ? ' class="d-none"' : '') . ' data-required-ok="';
	$html .= mailbox_protection_required_ok($rows) ? '1' : '0';
	$html .= '" data-all-green="' . ($all_green ? '1' : '0') . '">';
	$destination = $target !== '' ? ucfirst($target) : 'protected';
	$subject = ($scope_label !== '') ? $scope_label : 'this domain';
	$html .= '<h4 style="margin-top:1rem;">' . ($heading !== '' ? htmlspecialchars($heading)
		: 'Before ' . htmlspecialchars($subject) . ' can be ' . htmlspecialchars($destination)) . '</h4>';
	$html .= '<ul style="list-style:none;padding:0;margin:0;">';
	foreach ($rows as $row) {
		$html .= '<li style="display:flex;align-items:baseline;margin:.5rem 0;" data-row-id="'
			. htmlspecialchars($row['id']) . '" data-severity="' . htmlspecialchars($row['severity'])
			. '" data-status="' . htmlspecialchars($row['status']) . '">';
		$html .= $dot($row['status']);
		$html .= '<div><strong>' . htmlspecialchars($row['label']) . '</strong> — '
			. htmlspecialchars($row['summary']);
		foreach ($row['actions'] as $action) {
			if ($action['type'] === 'remove_grant') {
				$html .= mailbox_protection_fix_button('Remove ' . $action['name'], $urls['editor_url'], array(
					'action' => 'ceremony_remove_grant',
					'ied_inbound_email_domain_id' => intval($domain->key),
					'alias_id' => intval($action['alias_id']),
					'user_id' => intval($action['user_id']),
				), 'btn-outline-danger', 'Remove ' . $action['name'] . '\'s access to this mailbox?');
			} elseif ($action['type'] === 'add_reader') {
				$html .= ' <a class="btn btn-sm btn-outline-primary" style="margin-left:.5rem;" href="'
					. htmlspecialchars($urls['alias_url'] . '?iea_inbound_email_alias_id=' . intval($action['alias_id']))
					. '">Add its owner</a>';
			} elseif ($action['type'] === 'set_domain_owner') {
				// No owner picker exists, and the sending-lock ceremony
				// already establishes "the person doing this becomes the owner".
				// Make that explicit and deliberate rather than a side effect.
				$html .= mailbox_protection_fix_button('Make me the owner', $urls['editor_url'], array(
					'action' => 'ceremony_set_domain_owner',
					'ied_inbound_email_domain_id' => intval($domain->key),
				), 'btn-outline-primary');
			} elseif ($action['type'] === 'vault_self') {
				$html .= ' <a class="btn btn-sm btn-primary" style="margin-left:.5rem;" href="'
					. htmlspecialchars($security_url) . '#vault-panel">Set up your vault</a>';
			} elseif ($action['type'] === 'passkey_self') {
				$html .= ' <a class="btn btn-sm btn-outline-primary" style="margin-left:.5rem;" href="'
					. htmlspecialchars($security_url) . '#passkeys-panel">Add a passkey</a>';
			}
		}
		$html .= '</div></li>';
	}
	$html .= '</ul></div>';
	return $html;
}

/**
 * Render the raise receipt card (specs/mailbox_raise_receipt.md) — the single
 * component that carries a raise from "sealing earlier messages" to the
 * completed facts. Rendered whenever a sealing domain arrives from a raise
 * (the sealed_now marker) or still has a backlog to converge (a resumed run).
 *
 * $state:
 *   backlog        — unsealed rows right now, messages and send attempts
 *                    (0 = receipt immediately)
 *   sealed_total   — sealed rows right now (the completed-fact count)
 *   acting_user_id — for "your unlock" vs naming another holder
 *   editor_url     — this editor page (the no-JS continue form)
 *   alias_scope_id — the ONE mailbox this raise covers, or 0 for the domain
 *   scope_level    — that mailbox's level, when scoped (the title states it)
 *
 * With a backlog the card renders the receipt layout with the sealing row
 * live; the editor's JS drives mailbox/seal_batch and resolves the row in
 * place (no-JS falls back to the ceremony_seal_batch POST loop). A raise
 * that asked for the sending lock, before send protection is on, is a HANDOFF, not a terminus: the title stays
 * honest and the button continues into the protect ceremony.
 *
 * The SAME card serves a single mailbox raised on its own
 * (specs/mailbox_connect_flow.md § D): the scope narrows what is counted and
 * sealed, not what the ceremony is. There is no second receipt.
 */
function mailbox_protection_receipt_render(InboundEmailDomain $domain, array $facts, array $state): string {
	$backlog = intval($state['backlog'] ?? 0);
	$sealed_total = intval($state['sealed_total'] ?? 0);
	$acting_user_id = intval($state['acting_user_id'] ?? 0);
	$alias_scope_id = intval($state['alias_scope_id'] ?? 0);
	$level = ($alias_scope_id > 0 && !empty($state['scope_level']))
		? (string)$state['scope_level'] : $domain->security_level();
	// The sending lock is a domain add-on, so a mailbox-scoped raise never
	// hands off. A domain that asked for it and has not finished continues
	// into the protect ceremony; one that never asked is finished here.
	$handoff = ($alias_scope_id <= 0 && $domain->send_lock_outstanding());

	// Titles: the event, stated once. A raise that asked for the sending lock
	// says one step remains until send protection is on.
	if ($handoff) {
		$title = ($backlog > 0) ? 'Sealing earlier messages — one step left after this'
			: 'Earlier messages sealed — one step left';
		$title_done = 'Earlier messages sealed — one step left';
	} elseif ($alias_scope_id > 0) {
		// One mailbox raised on its own names the mailbox, because the domain
		// around it has not changed and saying it had would be untrue.
		$scope_name = '';
		foreach (($facts['aliases'] ?? array()) as $a) {
			if (intval($a['alias_id']) === $alias_scope_id) { $scope_name = (string)$a['address']; }
		}
		$title = ($scope_name !== '' ? $scope_name : 'This mailbox') . ' is now ' . ucfirst($level);
		$title_done = $title;
	} else {
		$title = 'This domain is now ' . ucfirst($level);
		$title_done = $title;
	}

	// The unlock fact names the reader(s) — "your unlock" when the acting
	// admin is the sole holder, their names otherwise.
	$holders = array();
	foreach (($facts['aliases'] ?? array()) as $a) {
		foreach ($a['holders'] as $h) {
			$holders[$h['user_id']] = $h['name'];
		}
	}
	if (count($holders) === 1 && isset($holders[$acting_user_id])) {
		$unlock_fact = 'Reading takes your unlock';
	} elseif (count($holders)) {
		$unlock_fact = 'Reading takes an unlock by ' . implode(', ', $holders);
	} else {
		$unlock_fact = 'Reading takes the reader\'s unlock';
	}

	if ($backlog > 0) {
		$seal_dot = 'warn';
		$seal_fact = 'Sealing earlier mail — ' . $backlog . ' remaining&hellip;';
	} elseif ($sealed_total > 0) {
		$seal_dot = 'pass';
		$seal_fact = $sealed_total . ' earlier message' . ($sealed_total === 1 ? '' : 's') . ' sealed';
	} else {
		$seal_dot = 'pass';
		$seal_fact = 'No earlier messages needed sealing';
	}

	if ($handoff) {
		$button_label = 'Continue: turn on send protection';
		$button_url = '/plugins/mailbox/admin/admin_mailbox_setup?domain_id=' . intval($domain->key);
	} else {
		$button_label = 'Open mailbox';
		$button_url = '/profile/mailbox/mailbox';
	}

	// The progress row is driven by the shared batch loop
	// (assets/js/ceremony-batch.js): it calls mailbox/seal_batch until the
	// backlog is empty, resolves this row in place, and stops with a plain
	// statement if a pass seals nothing while rows remain.
	$ceremony_config = json_encode(array(
		'action'    => 'mailbox/seal_batch',
		'payload'   => ($alias_scope_id > 0)
			? array('alias_id' => $alias_scope_id)
			: array('domain_id' => intval($domain->key)),
		'remaining' => $backlog,
		'doneTotal' => $sealed_total,
		'doneKey'   => 'sealed',
		'totalKey'  => 'sealed_total',
		'labels'    => array(
			'working' => 'Sealing earlier mail — {remaining} remaining…',
			'done'    => '{total} earlier message{s:total} sealed',
			'none'    => 'No earlier messages needed sealing',
			'stuck'   => '{remaining} item{s:remaining} could not be sealed yet — tried again within the hour; see the Setup tab.',
			'paused'  => 'Sealing paused — reload this page to resume.',
		),
	));

	$html = mailbox_receipt_open(' id="raise-receipt"'
		. ' data-domain-id="' . intval($domain->key) . '"'
		. ' data-title-done="' . htmlspecialchars($title_done) . '"'
		. ($backlog > 0 ? ' data-ceremony-batch="' . htmlspecialchars($ceremony_config, ENT_QUOTES) . '"' : ''));
	$html .= '<h3 id="receipt-title" style="margin-top:0;">' . htmlspecialchars($title) . '</h3>';
	$html .= '<ul style="list-style:none;padding:0;margin:0;">';
	$html .= mailbox_receipt_row($seal_dot, $seal_fact, ' id="receipt-seal-row"', ' id="receipt-seal-text" data-ceremony-text', true);
	$html .= mailbox_receipt_row('pass', 'New mail seals on arrival');
	$html .= mailbox_receipt_row('pass', htmlspecialchars($unlock_fact));
	$html .= mailbox_contacts_receipt_row(intval($domain->key), $alias_scope_id, 'encrypted');
	$html .= '</ul>';
	$html .= '<div style="margin-top:.75rem;"><a id="receipt-action" class="btn btn-primary'
		. ($backlog > 0 ? ' d-none' : '') . '"' . ($backlog > 0 ? ' data-ceremony-when-done hidden' : '')
		. ' href="' . htmlspecialchars($button_url) . '">'
		. htmlspecialchars($button_label) . '</a></div>';
	if ($backlog > 0) {
		// No-JS fallback: the bounded server-side batch loop, one page load per
		// pass. The shared loop removes this form once it takes over.
		$html .= '<form method="post" action="' . htmlspecialchars($state['editor_url'] ?? '') . '"'
			. ' id="sealing-continue" data-ceremony-noscript>'
			. '<input type="hidden" name="action" value="ceremony_seal_batch">'
			. '<input type="hidden" name="ied_inbound_email_domain_id" value="' . intval($domain->key) . '">'
			. ($alias_scope_id > 0
				? '<input type="hidden" name="alias_scope_id" value="' . $alias_scope_id . '">' : '')
			. '<noscript><button type="submit" class="btn btn-primary">Continue sealing</button></noscript>'
			. '</form>';
	}
	$html .= '</div>';
	return $html;
}

/**
 * The receipt's contacts fact: contact rows on the scope not yet at its new
 * posture, which converge in each adding user's own window as the vault's
 * deferred work (MailboxContactConvergence), or '' when there are none.
 * $verb is what the rows are waiting to be: 'encrypted' on a raise, 'opened'
 * on a lowering.
 */
function mailbox_contacts_receipt_row(int $domain_id, int $alias_scope_id, string $verb): string {
	$n = MailboxContactConvergence::backlogCount($domain_id, $alias_scope_id);
	if ($n <= 0) {
		return '';
	}
	return mailbox_receipt_row('info', $n . ' contact' . ($n === 1 ? '' : 's') . ' will be ' . $verb
		. ' when the people who added them next unlock', ' id="receipt-contacts-row"', ' id="receipt-contacts-text"');
}

/**
 * Sealed-or-pending rows on one domain, split by whether the caller's own
 * session can converge them (specs/mailbox_lowering_unseal.md). Returns
 * ['own' => n, 'others' => n]; legacy rows with no recorded owner count as
 * others (no session can claim them).
 */
function mailbox_protection_unseal_counts(InboundEmailDomain $domain, int $caller_user_id,
		int $alias_scope_id = 0): array {
	$db = DbConnector::get_instance()->get_db_link();
	$stmt = $db->prepare(
		"SELECT
			COUNT(*) FILTER (WHERE m.iem_sealed_owner_user_id = ?) AS own,
			COUNT(*) FILTER (WHERE m.iem_sealed_owner_user_id IS DISTINCT FROM ?) AS others
		 FROM iem_inbound_email_messages m
		 " . mailbox_protection_posture_join() . "
		 WHERE m.iem_ied_inbound_email_domain_id = ?
		   AND NOT (" . mailbox_protection_seals_sql() . ")
		   AND (m.iem_content_sealed = true OR m.iem_pending_parse = true)
		   AND m.iem_delete_time IS NULL"
		. mailbox_protection_alias_scope_sql($alias_scope_id, 'm'));
	$stmt->execute(array($caller_user_id, $caller_user_id, intval($domain->key)));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);
	return array('own' => intval($row['own'] ?? 0), 'others' => intval($row['others'] ?? 0));
}

/**
 * Render the lowering receipt card (specs/mailbox_lowering_unseal.md) — the
 * downgrade mirror of the raise receipt: history converges back OUT of the
 * sealed form, per holder, caller-driven.
 *
 * $state:
 *   own_backlog    — sealed-or-pending rows the acting user can converge
 *   others_backlog — rows sealed to other holders (converge from their sessions)
 *   window_open    — whether the acting user's unlock window is open now
 *   editor_url     — this editor page (the no-JS continue form)
 *   alias_scope_id — the ONE mailbox this lowering covers, or 0 for the domain
 *   scope_label    — that mailbox's address, when scoped (the title states it)
 *   scope_level    — that mailbox's level, when scoped
 */
function mailbox_lowering_receipt_render(InboundEmailDomain $domain, array $state): string {
	$own = intval($state['own_backlog'] ?? 0);
	$others = intval($state['others_backlog'] ?? 0);
	$window_open = !empty($state['window_open']);
	$alias_scope_id = intval($state['alias_scope_id'] ?? 0);

	$title = ($alias_scope_id > 0)
		? (((string)($state['scope_label'] ?? '') !== '' ? (string)$state['scope_label'] : 'This mailbox')
			. ' is now ' . ucfirst((string)($state['scope_level'] ?? InboundEmailDomain::LEVEL_STANDARD)))
		: ('This domain is now ' . ucfirst($domain->security_level()));

	if ($own > 0 && $window_open) {
		$unseal_dot = 'warn';
		$unseal_fact = 'Unsealing earlier messages — ' . $own . ' remaining&hellip;';
	} elseif ($own > 0) {
		$unseal_dot = 'warn';
		$unseal_fact = 'Unlock your vault, then reload this page to continue unsealing — '
			. $own . ' message' . ($own === 1 ? '' : 's') . ' remaining.';
	} else {
		$unseal_dot = 'pass';
		$unseal_fact = 'All earlier messages are readable';
	}

	$html = mailbox_receipt_open(' id="lowering-receipt"'
		. ' data-domain-id="' . intval($domain->key) . '"'
		. ' data-alias-id="' . $alias_scope_id . '"'
		. ' data-own-backlog="' . $own . '"'
		. ' data-window-open="' . ($window_open ? '1' : '0') . '"');
	$html .= '<h3 id="lowering-title" style="margin-top:0;">' . htmlspecialchars($title) . '</h3>';
	$html .= '<ul style="list-style:none;padding:0;margin:0;">';
	$html .= mailbox_receipt_row($unseal_dot, $unseal_fact, ' id="lowering-unseal-row"', ' id="lowering-unseal-text"');
	$html .= mailbox_receipt_row('pass', 'New mail is stored ready to read — no unlock needed');
	if ($others > 0) {
		$html .= mailbox_receipt_row('info', $others . ' message' . ($others === 1 ? '' : 's')
			. ' stay sealed until their readers next unlock', ' id="lowering-others-row"', ' id="lowering-others-text"');
	}
	$html .= mailbox_contacts_receipt_row(intval($domain->key), $alias_scope_id, 'opened');
	$html .= '</ul>';
	$html .= '<div style="margin-top:.75rem;"><a id="lowering-action" class="btn btn-primary'
		. (($own > 0 && $window_open) ? ' d-none' : '') . '" href="/profile/mailbox/mailbox">'
		. 'Open mailbox</a></div>';
	if ($own > 0 && $window_open) {
		// No-JS fallback: bounded server-side unseal batches, one page load
		// per pass. The JS loop removes this form once it takes over.
		$html .= '<form method="post" action="' . htmlspecialchars($state['editor_url'] ?? '') . '" id="unsealing-continue">'
			. '<input type="hidden" name="action" value="ceremony_unseal_batch">'
			. '<input type="hidden" name="ied_inbound_email_domain_id" value="' . intval($domain->key) . '">'
			. ($alias_scope_id > 0
				? '<input type="hidden" name="alias_scope_id" value="' . $alias_scope_id . '">' : '')
			. '<noscript><button type="submit" class="btn btn-primary">Continue unsealing</button></noscript>'
			. '</form>';
	}
	$html .= '</div>';
	return $html;
}
?>
