<?php
/**
 * Logic for the Filters surfaces (Gmail-parity inbound rules) — one function,
 * two mounts.
 *
 * Three jobs: render the list of filters; drive the two-step create/edit flow
 * (criteria -> actions, mirroring Gmail); and handle the single-button enable
 * toggle and delete. The rule engine itself lives on InboundEmailFilter; this
 * file is just CRUD + the wizard plumbing.
 *
 * The admin tab manages every mailbox on the deployment; the member page at
 * /profile/mailbox/filters manages the mailboxes that member holds. That is the
 * only difference between the two, and it is decided in one place — which
 * scopes the mailbox picker offers, which in turn is what a filter must be in
 * for this mount to touch it. Members are never offered a domain-wide bucket: a
 * rule that acts on every mailbox in a domain is an operator's to write.
 *
 * The list is scoped to one mailbox at a time (a mailbox, or a domain-wide
 * bucket) via that picker; create/edit is pre-scoped to the selection. Only
 * mailboxes where filters can fire (locally-stored, non-IMAP) are offered.
 *
 * @see specs/implemented/inbound_email_filters.md
 * @see specs/inbound_email_filter_import.md
 * @version 2.5 - a filter that forwards mail of a mailbox in use, and not one's own, is confirmed first (MailboxAccessChanges)
 * @version 2.4 - a filter that cannot be switched on says why
 * @version 2.3 - turning a filter on or off, deleting, saving and importing are a POST only
 * @version 2.2 - text cut to a length is cut between characters, never inside one
 * @version 2.1 - labels are the filter's mailbox's; a domain-wide filter cannot apply one
 *   (mailbox_per_mailbox_labels.md)
 * @version 2.0
 */

const FILTER_UNIT_MULTIPLIERS = array('B' => 1, 'KB' => 1024, 'MB' => 1048576);

/**
 * @param array $mount base: the mount's own URL; operator: TRUE for the admin
 *                     tab (staff, every mailbox), FALSE for the member page.
 */
function mailbox_filters_logic(array $input, array $mount = array()): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_filters_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_accounts_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_imap_folders_class.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_labels_class.php'));

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();

	$list_url = (string)($mount['base'] ?? '/plugins/mailbox/admin/admin_mailbox_filters');
	$operator = !empty($mount['operator']);
	if ($operator) {
		// The operator's view is an admin page: its header (the filters' write
		// level, for domain-wide filters no one owns) is the gate.
		$viewer = null;
	} else {
		if (!intval($session->get_user_id())) {
			return LogicResult::redirect('/login?return=' . urlencode($list_url));
		}
		$viewer = MailboxViewer::fromSession($session);
	}
	$op = isset($input['op']) ? (string)$input['op'] : '';

	$scope = _filter_scope_options($viewer);

	// What this mount may touch: a filter is reachable only when its own scope is
	// one the picker offers. On the admin tab that is every filter; on the member
	// page it is the member's own mailboxes, so an id typed into the URL reaches
	// nothing of anybody else's.
	$in_reach = function (string $scope_value) use ($scope) {
		return $scope_value !== '' && isset($scope['options'][$scope_value]);
	};
	$filter_in_reach = function (InboundEmailFilter $f) use ($in_reach) {
		return $f->key && $in_reach(_filter_model_scope($f));
	};

	// Return to the mailbox the operator was viewing after an action.
	$scoped_list = function (string $scope) use ($list_url) {
		return $scope !== '' ? $list_url . '?scope=' . urlencode($scope) : $list_url;
	};
	$return_scope = isset($input['scope']) ? (string)$input['scope'] : '';

	// What changes a filter is a button or a form (POST): a link is a GET any
	// other site can make the browser follow. op also names the form a link opens.
	$posted = LibraryFunctions::isFormSubmission();

	// --- single-button actions: enable toggle + delete ---
	if ($posted && $op === 'toggle' && !empty($input['id'])) {
		$f = new InboundEmailFilter(intval($input['id']), TRUE);
		if ($filter_in_reach($f)) {
			$locked_msg = _filter_require_unlock($f->get('ief_iea_inbound_email_alias_id'));
			if ($locked_msg !== null) {
				_filter_flash($session, $locked_msg, $scoped_list($return_scope), 'Nothing changed');
				return LogicResult::redirect($scoped_list($return_scope));
			}
			$f->set('ief_is_enabled', $f->get('ief_is_enabled') ? false : true);
			try {
				$f->save();
			} catch (InboundEmailFilterException $e) {
				// A filter stored without a criterion cannot be switched on.
				_filter_flash($session, $e->getMessage(), $scoped_list($return_scope), 'Nothing changed');
			}
		}
		return LogicResult::redirect($scoped_list($return_scope));
	}
	if ($posted && $op === 'delete' && !empty($input['id'])) {
		$f = new InboundEmailFilter(intval($input['id']), TRUE);
		if ($filter_in_reach($f)) {
			$locked_msg = _filter_require_unlock($f->get('ief_iea_inbound_email_alias_id'));
			if ($locked_msg !== null) {
				_filter_flash($session, $locked_msg, $scoped_list($return_scope), 'Nothing changed');
				return LogicResult::redirect($scoped_list($return_scope));
			}
			$f->soft_delete();
			_filter_flash($session, 'Filter deleted.', $scoped_list($return_scope));
		}
		return LogicResult::redirect($scoped_list($return_scope));
	}

	// The import submits are checked BEFORE the op=import render branch: the
	// forms post back to the page's own URL, which still carries ?op=import in
	// its query string (FormWriter's default action keeps the query string), so
	// testing $op first would swallow both submits and just re-render the
	// upload form.

	// --- import step 2: parse the uploaded export, render the preview ---
	if (isset($input['import_upload'])) {
		$active_scope = _filter_active_scope($input, $scope['options']);
		try {
			$xml = _filter_read_upload();
			$candidates = InboundEmailFilter::parseGmailExport($xml);
		} catch (\Throwable $e) {
			return LogicResult::render(array(
				'mode'               => 'import',
				'scope_options'      => $scope['options'],
				'active_scope'       => $active_scope,
				'active_scope_label' => $scope['options'][$active_scope] ?? $active_scope,
				'error'              => $e->getMessage(),
				'session'            => $session,
				'settings'           => $settings,
			));
		}
		return LogicResult::render(array(
			'mode'               => 'import_preview',
			'scope_options'      => $scope['options'],
			'active_scope'       => $active_scope,
			'active_scope_label' => $scope['options'][$active_scope] ?? $active_scope,
			'candidates'         => $candidates,
			'import_xml'         => $xml,
			'confirm_change'     => _filter_import_confirmation($candidates, null, $active_scope, $scope['alias_domain']),
			'session'            => $session,
			'settings'           => $settings,
		));
	}

	// --- import step 3: confirm -> create the checked, importable rows ---
	if ($posted && isset($input['save_import'])) {
		$active_scope = _filter_active_scope($input, $scope['options']);
		$xml = (string)($input['import_xml'] ?? '');
		// Only checked boxes post back; their indices are the keys of import_row[].
		$checked = (isset($input['import_row']) && is_array($input['import_row']))
			? array_map('intval', array_keys($input['import_row'])) : array();
		try {
			// The tick answers for every filter the preview offered; it is owed
			// once one that forwards is among the checked.
			$candidates = InboundEmailFilter::parseGmailExport($xml);
			$confirm_change = _filter_import_confirmation($candidates, null, $active_scope, $scope['alias_domain']);
			if ($confirm_change !== null && !MailboxAccessChanges::confirmed($input, $confirm_change)
					&& _filter_import_confirmation($candidates, $checked, $active_scope, $scope['alias_domain']) !== null) {
				return LogicResult::render(array(
					'mode'               => 'import_preview',
					'scope_options'      => $scope['options'],
					'active_scope'       => $active_scope,
					'active_scope_label' => $scope['options'][$active_scope] ?? $active_scope,
					'candidates'         => $candidates,
					'checked_rows'       => $checked,
					'import_xml'         => $xml,
					'confirm_change'     => $confirm_change,
					'error'              => MailboxAccessChanges::notSavedYet(),
					'session'            => $session,
					'settings'           => $settings,
				));
			}
			$summary = _filter_import_confirm($xml, $checked, $active_scope, $scope['alias_domain']);
		} catch (\Throwable $e) {
			return LogicResult::render(array(
				'mode'               => 'import',
				'scope_options'      => $scope['options'],
				'active_scope'       => $active_scope,
				'active_scope_label' => $scope['options'][$active_scope] ?? $active_scope,
				'error'              => $e->getMessage(),
				'session'            => $session,
				'settings'           => $settings,
			));
		}
		_filter_flash($session, $summary, $scoped_list($active_scope));
		return LogicResult::redirect($scoped_list($active_scope));
	}

	// --- import step 1: the upload form ---
	if ($op === 'import') {
		$active_scope = _filter_active_scope($input, $scope['options']);
		return LogicResult::render(array(
			'mode'               => 'import',
			'scope_options'      => $scope['options'],
			'active_scope'       => $active_scope,
			'active_scope_label' => $scope['options'][$active_scope] ?? $active_scope,
			'session'            => $session,
			'settings'           => $settings,
		));
	}

	// --- save (step 2 submitted) ---
	if ($posted && isset($input['save_filter'])) {
		$values = _filter_collect_input($input);
		try {
			if (!$in_reach($values['scope'])) {
				throw new InboundEmailFilterException('Choose which mailbox this filter applies to.');
			}
			if ($values['id'] && !$filter_in_reach(new InboundEmailFilter(intval($values['id']), TRUE))) {
				throw new InboundEmailFilterException('That filter is not one of yours to edit.');
			}
			$filter = _filter_save($values, $scope['alias_domain']);
			_filter_flash($session, 'Filter saved.', $scoped_list($values['scope']));
			return LogicResult::redirect($scoped_list($values['scope']));
		} catch (\Throwable $e) {
			// Re-render step 2 with the error and the entered values intact.
			return LogicResult::render(array(
				'mode'          => 'form',
				'form_step'     => 2,
				'is_edit'       => !empty($values['id']),
				'form_values'   => $values,
				'scope_options' => $scope['options'],
				'label_options' => _filter_label_options($values['scope']),
				'forward_ack_domain' => _filter_forward_ack_domain($values['scope']),
				'confirm_change' => $e instanceof InboundEmailFilterUnconfirmedException ? $e->ask : null,
				'error'         => $e->getMessage(),
				'session'       => $session,
				'settings'      => $settings,
			));
		}
	}

	// --- step 1 "Continue" submitted -> validate criteria, render step 2 ---
	if (isset($input['continue_btn'])) {
		$values = _filter_collect_input($input);
		$err = _filter_validate_criteria($values);
		if ($err === null && !$in_reach($values['scope'])) {
			$err = 'Choose which mailbox this filter applies to.';
		}
		if ($err !== null) {
			return LogicResult::render(array(
				'mode'          => 'form',
				'form_step'     => 1,
				'is_edit'       => !empty($values['id']),
				'form_values'   => $values,
				'scope_options' => $scope['options'],
				'error'         => $err,
				'session'       => $session,
				'settings'      => $settings,
			));
		}
		return LogicResult::render(array(
			'mode'          => 'form',
			'form_step'     => 2,
			'is_edit'       => !empty($values['id']),
			'form_values'   => $values,
			'scope_options' => $scope['options'],
			'label_options' => _filter_label_options($values['scope']),
			'forward_ack_domain' => _filter_forward_ack_domain($values['scope']),
			'session'       => $session,
			'settings'      => $settings,
		));
	}

	// --- new / edit: render step 1 ---
	if ($op === 'new' || $op === 'edit') {
		if ($op === 'edit' && !empty($input['id'])) {
			$f = new InboundEmailFilter(intval($input['id']), TRUE);
			if (!$filter_in_reach($f)) {
				return LogicResult::redirect($list_url);
			}
			$values = _filter_values_from_model($f);
		} else {
			// A new filter is pre-scoped to the mailbox the operator is viewing.
			$values = _filter_blank_values();
			if (!empty($input['scope'])) {
				$values['scope'] = (string)$input['scope'];
			}
		}
		return LogicResult::render(array(
			'mode'          => 'form',
			'form_step'     => 1,
			'is_edit'       => ($op === 'edit'),
			'form_values'   => $values,
			'scope_options' => $scope['options'],
			'scope_label'   => $scope['options'][$values['scope']] ?? $values['scope'],
			'session'       => $session,
			'settings'      => $settings,
		));
	}

	// --- default: the list, scoped to one mailbox (or a domain-wide bucket) ---
	$active_scope = isset($input['scope']) ? (string)$input['scope'] : '';
	if ($active_scope === '' || !isset($scope['options'][$active_scope])) {
		$active_scope = _filter_default_scope($scope['options']);
	}
	return LogicResult::render(array(
		'mode'               => 'list',
		'scope_options'      => $scope['options'],
		'active_scope'       => $active_scope,
		'active_scope_label' => $scope['options'][$active_scope] ?? '',
		'rows'               => _filter_list_rows($active_scope),
		'operator'           => $operator,
		'session'            => $session,
		'settings'           => $settings,
	));
}

/** The mailbox to land on when none is chosen: the first real mailbox, else the first option. */
function _filter_default_scope(array $options): string {
	foreach ($options as $val => $label) {
		if (strncmp($val, 'alias:', 6) === 0) {
			return $val;
		}
	}
	return (string)array_key_first($options);
}

/**
 * Vault-gated settings pull-forward (specs/implemented/inbound_email_
 * encryption_at_rest.md, from specs/mailbox_security_levels.md §
 * Vault-Gated Settings): a filter — especially a "Forward to" action — acts
 * at receive time, on the plaintext parse, before sealing ever happens. Left
 * ungated, editing a sealed mailbox's filters would let its future mail be
 * silently redirected around the vault entirely, at the management node rather
 * than the content. So a mutation to a single-owner, vault-holding mailbox's
 * filters requires an open unlock window — and since `VaultUnlock::isOpen()`
 * is scoped to the CALLING session, this can only ever be satisfied by the
 * mailbox owner's own logged-in session (an admin managing someone else's
 * mailbox structurally cannot open that owner's vault). A domain-wide scope
 * (no single owner) is never gated. Returns null when the mutation may
 * proceed, else a user-facing message.
 */
function _filter_require_unlock($alias_id): ?string {
	if ($alias_id === null) {
		return null;
	}
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
	require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
	require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

	$owner_id = InboundEmailMessage::singleOwnerUserId(intval($alias_id));
	if ($owner_id === null || !UserEncryptionVault::loadForUser($owner_id)) {
		return null; // shared/ownerless mailbox, or no vault - never sealed, nothing to gate
	}
	if (!VaultUnlock::isOpen($owner_id)) {
		return 'This mailbox is sealed. Its owner must unlock their vault before its filters can change.';
	}
	return null;
}

/** Save a DisplayMessage flash for the next page load, shown on the list it names. */
function _filter_flash(SessionControl $session, string $msg, string $url, string $title = 'Saved'): void {
	$session->save_message(new DisplayMessage(
		$msg, $title, $url,
		DisplayMessage::MESSAGE_ANNOUNCEMENT,
		DisplayMessage::MESSAGE_DISPLAY_IN_PAGE
	));
}

/**
 * The scope dropdown options — only mailboxes where filters can actually fire.
 * Filters run from InboundEmailRouter::storeMessage, which is reached ONLY for
 * locally-received mail that is stored. So a mailbox qualifies only when it
 * stores (delivery mode store / forward_and_store) AND is not IMAP-backed (IMAP
 * mail is stored via storeExtracted, which has no filter hook). A domain's
 * "All mailboxes in <domain>" bucket appears only when the domain stores
 * locally-received mail (catch-all store, or ≥ 1 qualifying mailbox).
 *
 * Returns ['options'=>[value=>label], 'alias_domain'=>[alias_id=>domain_id]].
 */
function _filter_scope_options($viewer = null): array {
	// No viewer means the operator mount: every mailbox, every domain bucket. A
	// viewer narrows the list to the mailboxes they hold — and drops the
	// domain-wide buckets, which act on mail that is not theirs.
	$all_access = ($viewer === null) || $viewer->isAllAccess();
	$held = $all_access ? null : array_flip(array_map('intval', $viewer->accessibleAliasIds()));

	$options = array();
	$alias_domain = array();
	$domains = new MultiInboundEmailDomain(array('deleted' => false), array('ied_domain' => 'ASC'));
	$domains->load();
	foreach ($domains as $domain) {
		$dname = $domain->get('ied_domain');
		$aliases = new MultiInboundEmailAlias(
			array('domain_id' => $domain->key, 'deleted' => false),
			array('iea_alias' => 'ASC')
		);
		$aliases->load();

		$alias_opts = array();
		foreach ($aliases as $alias) {
			if (!_filter_alias_is_filterable($alias)) {
				continue;
			}
			if ($held !== null && !isset($held[intval($alias->key)])) {
				continue;
			}
			$alias_opts['alias:' . $alias->key] = $alias->get('iea_alias') . '@' . $dname;
			$alias_domain[intval($alias->key)] = intval($domain->key);
		}

		// Domain-wide bucket only if the domain stores locally-received mail.
		$catchall_stores = ($domain->get('ied_catch_all_mode') === InboundEmailDomain::CATCHALL_STORE);
		if ($all_access && ($alias_opts || $catchall_stores)) {
			$options['domain:' . $domain->key] = 'All mailboxes in ' . $dname;
		}
		foreach ($alias_opts as $k => $label) {
			$options[$k] = $label;
		}
	}
	return array('options' => $options, 'alias_domain' => $alias_domain);
}

/**
 * Can inbound filters fire for this mailbox? True only when it stores
 * locally-received mail (delivery mode store / forward_and_store) and is NOT
 * IMAP-backed — the exact condition under which storeMessage (and thus the
 * filter hook) runs. A pure-forward mailbox stores only what it could not
 * forward, which the domain's own filters judge; IMAP-polled mailboxes
 * are stored off the storeExtracted path, which has no filter hook.
 */
function _filter_alias_is_filterable(InboundEmailAlias $alias): bool {
	$mode = $alias->get('iea_delivery_mode');
	if (!in_array($mode, array(InboundEmailAlias::MODE_STORE, InboundEmailAlias::MODE_FORWARD_AND_STORE), true)) {
		return false;
	}
	$feeds = new MultiInboundImapAccount(array('alias_id' => $alias->key, 'deleted' => false));
	$feeds->load();
	return count($feeds) === 0;
}

/**
 * Label options: the labels of the filter's mailbox (a label belongs to one mailbox;
 * the reader and IMAP sync share them). A domain-wide filter has no mailbox and so no
 * labels — the panel shows the control disabled, saying why. Keyed by label id.
 */
function _filter_label_options(string $scopeValue = ''): array {
	if (strncmp($scopeValue, 'alias:', 6) !== 0) {
		return array();
	}
	$labels = new MultiInboundEmailLabel(
		array('alias_id' => intval(substr($scopeValue, 6)), 'deleted' => false),
		array('ilb_label_name' => 'ASC')
	);
	$options = array();
	foreach ($labels as $label) {
		$options[intval($label->key)] = $label->get('ilb_label_name');
	}
	return $options;
}

/** Why a domain-wide filter cannot apply a label, as the panel and the save say it. */
function _filter_domain_label_reason(): string {
	return 'A label belongs to one mailbox, so a filter for every mailbox in a domain cannot apply one. To label mail, make the filter for a single mailbox.';
}

/** A blank value set for a new filter. */
function _filter_blank_values(): array {
	return array(
		'id' => 0, 'scope' => '', 'ief_name' => '',
		'ief_match_from' => '', 'ief_match_to' => '', 'ief_match_subject' => '',
		'ief_match_has_words' => '', 'ief_match_excludes' => '',
		'ief_match_size_op' => '', 'size_value' => '', 'size_unit' => 'MB',
		'ief_match_has_attachment' => false,
		'ief_action_ilb_inbound_email_label_id' => '0', 'ief_action_label_new' => '',
		'ief_action_star' => false, 'ief_action_mark_read' => false,
		'ief_action_archive' => false, 'ief_action_mark_spam' => false,
		'ief_action_never_spam' => false, 'ief_action_delete' => false,
		'ief_action_forward_to' => '', 'ief_forward_ack' => false, 'apply_existing' => false,
	);
}

/** Read every filter field out of submitted input into the normalized value set. */
function _filter_collect_input(array $input): array {
	$op = isset($input['ief_match_size_op']) && in_array($input['ief_match_size_op'],
		array(InboundEmailFilter::SIZE_OP_GT, InboundEmailFilter::SIZE_OP_LT), true)
		? $input['ief_match_size_op'] : '';
	$unit = isset($input['size_unit']) && isset(FILTER_UNIT_MULTIPLIERS[$input['size_unit']])
		? $input['size_unit'] : 'MB';
	return array(
		'id'    => intval($input['id'] ?? 0),
		'scope' => (string)($input['scope'] ?? ''),
		'ief_name' => trim((string)($input['ief_name'] ?? '')),
		'ief_match_from'      => trim((string)($input['ief_match_from'] ?? '')),
		'ief_match_to'        => trim((string)($input['ief_match_to'] ?? '')),
		'ief_match_subject'   => trim((string)($input['ief_match_subject'] ?? '')),
		'ief_match_has_words' => trim((string)($input['ief_match_has_words'] ?? '')),
		'ief_match_excludes'  => trim((string)($input['ief_match_excludes'] ?? '')),
		'ief_match_size_op'   => $op,
		'size_value'          => trim((string)($input['size_value'] ?? '')),
		'size_unit'           => $unit,
		'ief_match_has_attachment' => !empty($input['ief_match_has_attachment']),
		// Raw selection: a label id, '0' (none), or 'new' (create one inline).
		'ief_action_ilb_inbound_email_label_id' => (string)($input['ief_action_ilb_inbound_email_label_id'] ?? '0'),
		'ief_action_label_new'    => trim((string)($input['ief_action_label_new'] ?? '')),
		'ief_action_star'      => !empty($input['ief_action_star']),
		'ief_action_mark_read' => !empty($input['ief_action_mark_read']),
		'ief_action_archive'   => !empty($input['ief_action_archive']),
		'ief_action_mark_spam' => !empty($input['ief_action_mark_spam']),
		'ief_action_never_spam'=> !empty($input['ief_action_never_spam']),
		'ief_action_delete'    => !empty($input['ief_action_delete']),
		'ief_action_forward_to'=> trim((string)($input['ief_action_forward_to'] ?? '')),
		'ief_forward_ack'      => !empty($input['ief_forward_ack']),
		'apply_existing'       => !empty($input['apply_existing']),
		MailboxAccessChanges::FIELD => $input[MailboxAccessChanges::FIELD] ?? '',
	);
}

/**
 * What a filter's scope is called, but only when mail in that scope is sealed —
 * the form uses it to decide whether forwarding needs an acknowledgment, and to
 * name the thing in the sentence being agreed to. Empty string when nothing
 * needs acknowledging.
 *
 * A mailbox scope names the MAILBOX and asks its own level; a domain scope names
 * the domain (specs/mailbox_connect_flow.md § D).
 */
function _filter_forward_ack_domain(string $scope): string {
	if (strncmp($scope, 'alias:', 6) === 0) {
		$alias = new InboundEmailAlias(intval(substr($scope, 6)), TRUE);
		return ($alias->key && $alias->seals_content()) ? (string)$alias->get_full_address() : '';
	}
	if (strncmp($scope, 'domain:', 7) === 0) {
		$domain = new InboundEmailDomain(intval(substr($scope, 7)), TRUE);
		return ($domain->key && $domain->seals_content()) ? (string)$domain->get('ied_domain') : '';
	}
	return '';
}

/** A stored filter's scope value ('alias:N' for a mailbox rule, 'domain:N' for a domain-wide one). */
function _filter_model_scope(InboundEmailFilter $f): string {
	return ($f->get('ief_iea_inbound_email_alias_id') !== null)
		? 'alias:' . intval($f->get('ief_iea_inbound_email_alias_id'))
		: 'domain:' . intval($f->get('ief_ied_inbound_email_domain_id'));
}

/** Reconstruct the editable value set from a stored filter (edit prefill). */
function _filter_values_from_model(InboundEmailFilter $f): array {
	$v = _filter_blank_values();
	if (!$f->key) {
		return $v;
	}
	$v['id'] = intval($f->key);
	$v['scope'] = _filter_model_scope($f);
	foreach (array('ief_name', 'ief_match_from', 'ief_match_to', 'ief_match_subject',
			'ief_match_has_words', 'ief_match_excludes', 'ief_action_forward_to') as $col) {
		$v[$col] = (string)$f->get($col);
	}
	foreach (array('ief_match_has_attachment', 'ief_action_star', 'ief_action_mark_read',
			'ief_action_archive', 'ief_action_mark_spam', 'ief_action_never_spam',
			'ief_action_delete') as $col) {
		$v[$col] = (bool)$f->get($col);
	}
	// Prefill the acknowledgment as ticked only when the standing one still covers
	// the address in the box. A revoked or superseded consent shows unticked, so
	// re-saving is a deliberate re-consent rather than a rubber stamp.
	$v['ief_forward_ack'] = $f->forwardConsentSatisfied() && $f->forwardNeedsAcknowledgment();
	$lid = intval($f->get('ief_action_ilb_inbound_email_label_id'));
	$v['ief_action_ilb_inbound_email_label_id'] = $lid > 0 ? (string)$lid : '0';
	$v['ief_match_size_op'] = (string)$f->get('ief_match_size_op');
	$bytes = intval($f->get('ief_match_size_bytes'));
	if ($bytes > 0) {
		// Show the largest exact unit so 5 MB reads back as 5 MB, not 5242880 B.
		if ($bytes % FILTER_UNIT_MULTIPLIERS['MB'] === 0) { $v['size_unit'] = 'MB'; $v['size_value'] = (string)($bytes / FILTER_UNIT_MULTIPLIERS['MB']); }
		elseif ($bytes % FILTER_UNIT_MULTIPLIERS['KB'] === 0) { $v['size_unit'] = 'KB'; $v['size_value'] = (string)($bytes / FILTER_UNIT_MULTIPLIERS['KB']); }
		else { $v['size_unit'] = 'B'; $v['size_value'] = (string)$bytes; }
	}
	return $v;
}

/** Null if criteria are present, else a human error (the step-1 gate). */
function _filter_validate_criteria(array $v): ?string {
	$hasText = ($v['ief_match_from'] !== '' || $v['ief_match_to'] !== '' || $v['ief_match_subject'] !== ''
		|| $v['ief_match_has_words'] !== '' || $v['ief_match_excludes'] !== '');
	$hasSize = ($v['ief_match_size_op'] !== '' && (float)$v['size_value'] > 0);
	if ($v['scope'] === '') {
		return 'Choose which mailbox this filter applies to.';
	}
	if (!$hasText && !$hasSize && !$v['ief_match_has_attachment']) {
		return 'Add at least one criterion (From, To, Subject, words, size, or attachment).';
	}
	return null;
}

/** Persist a filter from the normalized value set. Throws on validation failure. */
function _filter_save(array $v, array $alias_domain): InboundEmailFilter {
	$filter = $v['id'] ? new InboundEmailFilter(intval($v['id']), TRUE) : new InboundEmailFilter(NULL);

	// Scope -> alias/domain.
	$alias_id = null; $domain_id = null;
	if (strncmp($v['scope'], 'alias:', 6) === 0) {
		$alias_id = intval(substr($v['scope'], 6));
		$domain_id = $alias_domain[$alias_id] ?? null;
		if ($domain_id === null) {
			$alias = new InboundEmailAlias($alias_id, TRUE);
			$domain_id = $alias->key ? intval($alias->get('iea_ied_inbound_email_domain_id')) : null;
		}
	} elseif (strncmp($v['scope'], 'domain:', 7) === 0) {
		$domain_id = intval(substr($v['scope'], 7));
	}
	if (!$domain_id) {
		throw new InboundEmailFilterException('Pick a valid mailbox or domain for this filter.');
	}
	$locked_msg = _filter_require_unlock($alias_id);
	if ($locked_msg !== null) {
		throw new InboundEmailFilterException($locked_msg);
	}

	$filter->set('ief_iea_inbound_email_alias_id', $alias_id);
	$filter->set('ief_ied_inbound_email_domain_id', $domain_id);
	$filter->set('ief_name', $v['ief_name'] !== '' ? $v['ief_name'] : null);

	$filter->set('ief_match_from', $v['ief_match_from'] !== '' ? $v['ief_match_from'] : null);
	$filter->set('ief_match_to', $v['ief_match_to'] !== '' ? $v['ief_match_to'] : null);
	$filter->set('ief_match_subject', $v['ief_match_subject'] !== '' ? $v['ief_match_subject'] : null);
	$filter->set('ief_match_has_words', $v['ief_match_has_words'] !== '' ? $v['ief_match_has_words'] : null);
	$filter->set('ief_match_excludes', $v['ief_match_excludes'] !== '' ? $v['ief_match_excludes'] : null);
	$filter->set('ief_match_has_attachment', $v['ief_match_has_attachment']);

	// Size: normalize value + unit to bytes (blank unless a real op + positive value).
	if ($v['ief_match_size_op'] !== '' && (float)$v['size_value'] > 0) {
		$bytes = (int)round((float)$v['size_value'] * FILTER_UNIT_MULTIPLIERS[$v['size_unit']]);
		$filter->set('ief_match_size_op', $v['ief_match_size_op']);
		$filter->set('ief_match_size_bytes', $bytes);
	} else {
		$filter->set('ief_match_size_op', null);
		$filter->set('ief_match_size_bytes', null);
	}

	// Forwarding the mail of a mailbox in use is asked first, before anything
	// below writes (a new label). An address that is none is refused at the save.
	$filter->set('ief_action_forward_to', $v['ief_action_forward_to'] !== '' ? $v['ief_action_forward_to'] : null);
	$new_forward = $filter->new_forward();
	if ($new_forward !== null && filter_var($new_forward, FILTER_VALIDATE_EMAIL)) {
		$ask = MailboxAccessChanges::confirmation(intval($alias_id), intval($domain_id), array(), array($new_forward));
		if ($ask !== null && !MailboxAccessChanges::confirmed($v, $ask)) {
			throw new InboundEmailFilterUnconfirmedException($ask);
		}
	}

	// Actions. The label is one of the filter's mailbox's — a label id, or 'new' to
	// mint one inline (Gmail's "New label…"); a domain-wide filter cannot apply one.
	$filter->set('ief_action_ilb_inbound_email_label_id', _filter_resolve_label($v, $alias_id));
	$filter->set('ief_action_star', $v['ief_action_star']);
	$filter->set('ief_action_mark_read', $v['ief_action_mark_read']);
	$filter->set('ief_action_archive', $v['ief_action_archive']);
	$filter->set('ief_action_mark_spam', $v['ief_action_mark_spam']);
	$filter->set('ief_action_never_spam', $v['ief_action_never_spam']);
	$filter->set('ief_action_delete', $v['ief_action_delete']);

	// Forwarding off a protected domain is an egress and needs the operator to
	// say so in writing (specs/implemented/sealed_content_egress.md § resolved decision 7).
	// The acknowledgment is refreshed on every save that ticks the box, which is
	// what makes changing the destination re-consent rather than inherit.
	if ($filter->forwardNeedsAcknowledgment()) {
		if (empty($v['ief_forward_ack'])) {
			throw new InboundEmailFilterException(
				'This domain protects its mail, so forwarding it off the server needs your '
				. 'acknowledgment. Tick the confirmation under the forwarding address, or clear '
				. 'the address to save the rest of the filter.');
		}
		$filter->recordForwardAcknowledgment(intval(SessionControl::get_instance()->get_user_id()));
	} else {
		// No address, or a domain with nothing to protect: hold no stale consent.
		$filter->set('ief_forward_ack_time', null);
		$filter->set('ief_forward_ack_usr_user_id', null);
		$filter->set('ief_forward_ack_destination', null);
	}

	// "Also apply to existing": flag for the backfill task and reset its cursor.
	if ($v['apply_existing']) {
		$filter->requestApplyExisting();
	}

	$filter->prepare();
	$filter->save();
	return $filter;
}

/**
 * Resolve the filter's label selection to a label id (or null) of mailbox $alias_id.
 * '0'/empty means no label; 'new' find-or-creates one of the mailbox's labels from the
 * typed name; an integer selects an existing label, which must be the mailbox's. A
 * domain-wide filter ($alias_id null) cannot apply a label. Returns null when nothing is
 * chosen, so an unset action stores cleanly.
 *
 * @throws InboundEmailFilterException for a label on a domain-wide filter, or a label
 *   that is not the mailbox's
 */
function _filter_resolve_label(array $v, ?int $alias_id): ?int {
	$sel = (string)($v['ief_action_ilb_inbound_email_label_id'] ?? '0');
	$chosen = ($sel === 'new') ? trim((string)($v['ief_action_label_new'] ?? '')) !== '' : intval($sel) > 0;
	if (!$chosen) {
		return null;
	}
	if ($alias_id === null || $alias_id <= 0) {
		throw new InboundEmailFilterException(_filter_domain_label_reason());
	}
	if ($sel === 'new') {
		$label = InboundEmailLabel::findOrCreate($alias_id, trim((string)$v['ief_action_label_new']));
		return $label ? intval($label->key) : null;
	}
	$lid = intval($sel);
	if (InboundEmailLabel::aliasOf($lid) !== $alias_id) {
		throw new InboundEmailFilterException('That label is not one of this mailbox\'s. Pick another, or create one.');
	}
	return $lid;
}

/**
 * Rows for the list table: the non-deleted filters of a single scope
 * (one mailbox, or a domain-wide bucket), with display summaries.
 */
function _filter_list_rows(string $scope = ''): array {
	$options = array('deleted' => false);
	if (strncmp($scope, 'alias:', 6) === 0) {
		$options['alias_id'] = intval(substr($scope, 6));
	} elseif (strncmp($scope, 'domain:', 7) === 0) {
		// Domain-wide rows for this domain: NULL alias + this domain id.
		$options['domain_wide'] = true;
		$options['domain_id'] = intval(substr($scope, 7));
	}
	$multi = new MultiInboundEmailFilter(
		$options,
		array('ief_order' => 'ASC', 'ief_inbound_email_filter_id' => 'ASC')
	);
	$multi->load();

	$rows = array();
	$alias_cache = array();
	$domain_cache = array();
	foreach ($multi as $f) {
		$aliasId = $f->get('ief_iea_inbound_email_alias_id');
		if ($aliasId !== null) {
			$aid = intval($aliasId);
			if (!isset($alias_cache[$aid])) {
				$a = new InboundEmailAlias($aid, TRUE);
				$alias_cache[$aid] = $a->key ? $a->get_full_address() : ('alias #' . $aid);
			}
			$mailbox = $alias_cache[$aid];
		} else {
			$did = intval($f->get('ief_ied_inbound_email_domain_id'));
			if (!isset($domain_cache[$did])) {
				$d = new InboundEmailDomain($did, TRUE);
				$domain_cache[$did] = $d->key ? ('All mailboxes in ' . $d->get('ied_domain')) : ('domain #' . $did);
			}
			$mailbox = $domain_cache[$did];
		}
		$rows[] = array(
			'id'        => intval($f->key),
			'mailbox'   => $mailbox,
			'name'      => $f->get('ief_name') ?: '(unnamed)',
			'enabled'   => (bool)$f->get('ief_is_enabled'),
			'criteria'  => _filter_criteria_summary($f),
			'actions'   => _filter_action_summary($f),
			'pending'   => (bool)$f->get('ief_apply_existing_pending'),
			'confirm_enable' => _filter_enable_question($f),
		);
	}
	return $rows;
}

/** What switching this filter on must have confirmed (it starts forwarding a mailbox in use), or ''. */
function _filter_enable_question(InboundEmailFilter $f): string {
	$to = strtolower(trim((string)$f->get('ief_action_forward_to')));
	if ($f->get('ief_is_enabled') || $to === '') {
		return '';
	}
	$ask = MailboxAccessChanges::confirmation(intval($f->get('ief_iea_inbound_email_alias_id')),
		intval($f->get('ief_ied_inbound_email_domain_id')), array(), array($to));
	return $ask === null ? '' : $ask['text'] . ' Switch it on?';
}

/** Compact human summary of a filter's criteria for the list. */
function _filter_criteria_summary(InboundEmailFilter $f): array {
	$parts = array();
	if ($f->get('ief_match_from'))      { $parts[] = 'From: ' . $f->get('ief_match_from'); }
	if ($f->get('ief_match_to'))        { $parts[] = 'To: ' . $f->get('ief_match_to'); }
	if ($f->get('ief_match_subject'))   { $parts[] = 'Subject: ' . $f->get('ief_match_subject'); }
	if ($f->get('ief_match_has_words')) { $parts[] = 'Has: ' . $f->get('ief_match_has_words'); }
	if ($f->get('ief_match_excludes'))  { $parts[] = 'Excludes: ' . $f->get('ief_match_excludes'); }
	if ($f->get('ief_match_size_op')) {
		$parts[] = 'Size ' . ($f->get('ief_match_size_op') === 'gt' ? '>' : '<') . ' '
			. number_format((int)$f->get('ief_match_size_bytes')) . ' B';
	}
	if ($f->get('ief_match_has_attachment')) { $parts[] = 'Has attachment'; }
	return $parts;
}

/** Compact human chips for a filter's actions in the list. */
function _filter_action_summary(InboundEmailFilter $f): array {
	$chips = array();
	if ($f->get('ief_action_never_spam')) { $chips[] = 'Never spam'; }
	if ($f->get('ief_action_mark_spam'))  { $chips[] = 'Mark spam'; }
	if ($f->get('ief_action_ilb_inbound_email_label_id')) { $chips[] = 'Label'; }
	if ($f->get('ief_action_star'))       { $chips[] = 'Star'; }
	if ($f->get('ief_action_mark_read'))  { $chips[] = 'Mark read'; }
	if ($f->get('ief_action_archive'))    { $chips[] = 'Archive'; }
	if ($f->get('ief_action_forward_to')) { $chips[] = 'Forward'; }
	if ($f->get('ief_action_delete'))     { $chips[] = 'Delete'; }
	return $chips;
}

// =====================================================================
// Gmail filter import (specs/inbound_email_filter_import.md)
// =====================================================================

/** The active scope from input, falling back to the default mailbox. */
function _filter_active_scope(array $input, array $options): string {
	$s = (string)($input['scope'] ?? '');
	if ($s === '' || !isset($options[$s])) {
		$s = _filter_default_scope($options);
	}
	return $s;
}

/** Read and size-check the uploaded Gmail export, returning its raw XML. */
function _filter_read_upload(): string {
	if (empty($_FILES['import_file']) || !isset($_FILES['import_file']['error'])) {
		throw new InboundEmailFilterException('Choose a Gmail mailFilters.xml file to upload.');
	}
	$f = $_FILES['import_file'];
	if ($f['error'] === UPLOAD_ERR_NO_FILE) {
		throw new InboundEmailFilterException('No file was selected.');
	}
	if ($f['error'] !== UPLOAD_ERR_OK) {
		throw new InboundEmailFilterException('The file did not upload correctly (error code ' . intval($f['error']) . ').');
	}
	if (intval($f['size']) > 1048576) {
		throw new InboundEmailFilterException('That file is too large — the limit is 1 MB.');
	}
	$xml = file_get_contents($f['tmp_name']);
	if ($xml === false || trim($xml) === '') {
		throw new InboundEmailFilterException('The uploaded file is empty.');
	}
	return $xml;
}

/** Resolve a scope value ('alias:N' / 'domain:N') to [alias_id|null, domain_id|null]. */
function _filter_scope_to_ids(string $scope, array $alias_domain): array {
	$alias_id = null; $domain_id = null;
	if (strncmp($scope, 'alias:', 6) === 0) {
		$alias_id = intval(substr($scope, 6));
		$domain_id = $alias_domain[$alias_id] ?? null;
		if ($domain_id === null) {
			$a = new InboundEmailAlias($alias_id, TRUE);
			$domain_id = $a->key ? intval($a->get('iea_ied_inbound_email_domain_id')) : null;
		}
	} elseif (strncmp($scope, 'domain:', 7) === 0) {
		$domain_id = intval(substr($scope, 7));
	}
	return array($alias_id, $domain_id ? intval($domain_id) : null);
}

/**
 * Create the checked, importable candidates as filters scoped to the active
 * mailbox. Re-parses the carried XML (no server-side session state), resolves
 * each candidate's label (find-or-create) on confirm, and skips any candidate
 * whose mapped fields + resolved label already exist in the scope. Returns a
 * human flash summary.
 */
function _filter_import_confirm(string $xml, array $checked, string $scope, array $alias_domain): string {
	$candidates = InboundEmailFilter::parseGmailExport($xml);
	$checkedSet = array_flip($checked);

	list($alias_id, $domain_id) = _filter_scope_to_ids($scope, $alias_domain);
	if (!$domain_id) {
		throw new InboundEmailFilterException('Pick a valid mailbox before importing.');
	}

	// Signatures already present in this scope, for the re-import skip.
	$existing = _filter_existing_signatures($alias_id, $domain_id);

	$created = 0; $newLabels = 0; $dupes = 0; $deleteFlagged = 0; $labelsDropped = 0; $labelOnly = 0;
	foreach ($candidates as $i => $cand) {
		if (empty($cand['importable']) || !isset($checkedSet[$i])) {
			continue;
		}
		// Resolve the label only now (a DB write the parser deliberately deferred).
		// A label is the mailbox's; a domain-wide import cannot apply one, so the
		// filter keeps its other actions — and one with nothing else to do is skipped.
		$labelId = null;
		if (!empty($cand['label'])) {
			if ($alias_id === null) {
				if (!_filter_candidate_has_other_action($cand['fields'])) {
					$labelOnly++;
					continue;
				}
				$labelsDropped++;
			} else {
				$pre = InboundEmailLabel::getByName($alias_id, $cand['label']);
				$label = InboundEmailLabel::findOrCreate($alias_id, $cand['label']);
				$labelId = $label ? intval($label->key) : null;
				if ($label && !$pre) { $newLabels++; }
			}
		}
		$sig = _filter_signature($cand['fields'], $labelId);
		if (isset($existing[$sig])) {
			$dupes++;
			continue;
		}
		_filter_create_from_candidate($cand, $labelId, $alias_id, $domain_id);
		if (!empty($cand['fields']['ief_action_delete'])) { $deleteFlagged++; }
		$existing[$sig] = true; // also collapse exact duplicates within one file
		$created++;
	}

	$summary = 'Imported ' . $created . ' filter' . ($created === 1 ? '' : 's');
	if ($newLabels > 0) {
		$summary .= ' (created ' . $newLabels . ' new label' . ($newLabels === 1 ? '' : 's') . ')';
	}
	if ($dupes > 0) {
		$summary .= '; ' . $dupes . ' already present';
	}
	if ($labelsDropped > 0 || $labelOnly > 0) {
		// A label belongs to one mailbox, so a filter for a whole domain cannot apply one.
		$summary .= '; a filter for every mailbox in a domain cannot apply a label, so '
			. ($labelsDropped > 0 ? $labelsDropped . ' imported without ' . ($labelsDropped === 1 ? 'its label' : 'their labels') : '')
			. ($labelsDropped > 0 && $labelOnly > 0 ? ' and ' : '')
			. ($labelOnly > 0 ? $labelOnly . ' that only applied a label ' . ($labelOnly === 1 ? 'was' : 'were') . ' skipped' : '');
	}
	if ($deleteFlagged > 0) {
		// Fix 9: a "delete on arrival" rule must never silently switch on during
		// a migration, so delete-action filters land disabled and are called out.
		$summary .= ($deleteFlagged === 1)
			? '; 1 filter deletes mail and was imported disabled — review and enable it'
			: '; ' . $deleteFlagged . ' filters delete mail and were imported disabled — review and enable them';
	}
	return $summary . '.';
}

/**
 * What an import must have confirmed (MailboxAccessChanges::confirmation()): the
 * addresses its filters would forward to. $checked limits it to those rows,
 * null takes every importable one. A filter that deletes is imported switched
 * off, so it forwards nothing until somebody switches it on, which asks then.
 */
function _filter_import_confirmation(array $candidates, ?array $checked, string $scope, array $alias_domain): ?array {
	list($alias_id, $domain_id) = _filter_scope_to_ids($scope, $alias_domain);
	$addresses = array();
	foreach ($candidates as $i => $cand) {
		$to = strtolower(trim((string)($cand['fields']['ief_action_forward_to'] ?? '')));
		if ($to !== '' && !empty($cand['importable']) && empty($cand['fields']['ief_action_delete'])
				&& ($checked === null || in_array($i, $checked, true))) {
			$addresses[] = $to;
		}
	}
	return $domain_id ? MailboxAccessChanges::confirmation(intval($alias_id), $domain_id, array(), $addresses) : null;
}

/** True when a parsed candidate does something besides apply a label. */
function _filter_candidate_has_other_action(array $fields): bool {
	foreach (array('ief_action_archive', 'ief_action_mark_read', 'ief_action_star', 'ief_action_delete',
			'ief_action_never_spam', 'ief_action_mark_spam') as $c) {
		if (!empty($fields[$c])) {
			return true;
		}
	}
	return isset($fields['ief_action_forward_to']) && trim((string)$fields['ief_action_forward_to']) !== '';
}

/** Persist one parsed candidate as a filter in the given scope. */
function _filter_create_from_candidate(array $cand, ?int $labelId, ?int $alias_id, int $domain_id): InboundEmailFilter {
	$fields = $cand['fields'];
	$filter = new InboundEmailFilter(NULL);
	$filter->set('ief_iea_inbound_email_alias_id', $alias_id);
	$filter->set('ief_ied_inbound_email_domain_id', $domain_id);
	$filter->set('ief_name', mb_substr((string)$cand['name'], 0, 255));

	foreach (array('ief_match_from', 'ief_match_to', 'ief_match_subject',
			'ief_match_has_words', 'ief_match_excludes', 'ief_action_forward_to') as $c) {
		$filter->set($c, (isset($fields[$c]) && $fields[$c] !== '') ? $fields[$c] : null);
	}
	foreach (array('ief_match_has_attachment', 'ief_action_archive', 'ief_action_mark_read',
			'ief_action_star', 'ief_action_delete', 'ief_action_never_spam') as $c) {
		$filter->set($c, !empty($fields[$c]));
	}
	if (!empty($fields['ief_match_size_op'])) {
		$filter->set('ief_match_size_op', $fields['ief_match_size_op']);
		$filter->set('ief_match_size_bytes', intval($fields['ief_match_size_bytes']));
	}
	$filter->set('ief_action_ilb_inbound_email_label_id', $labelId);

	// Fix 9 (specs/mailbox_data_loss_fixes.md): a filter that carries a
	// delete/trash action imports DISABLED, pending an explicit enable — a rule
	// that auto-trashes matching mail on arrival must not silently activate
	// during a migration. Every other filter imports enabled (schema default).
	if (!empty($fields['ief_action_delete'])) {
		$filter->set('ief_is_enabled', false);
	}

	$filter->prepare();
	$filter->save();
	return $filter;
}

/**
 * A canonical signature over a filter's identity (criteria + actions + resolved
 * label id) for the re-import dedup. Built from the same shape for both candidates
 * and stored models so a re-import of the same export matches and is skipped.
 */
function _filter_signature(array $fields, ?int $labelId): string {
	$sig = array();
	foreach (array('ief_match_from', 'ief_match_to', 'ief_match_subject',
			'ief_match_has_words', 'ief_match_excludes', 'ief_action_forward_to') as $c) {
		$v = trim((string)($fields[$c] ?? ''));
		if ($v !== '') { $sig[$c] = $v; }
	}
	foreach (array('ief_match_has_attachment', 'ief_action_archive', 'ief_action_mark_read',
			'ief_action_star', 'ief_action_delete', 'ief_action_never_spam', 'ief_action_mark_spam') as $c) {
		if (!empty($fields[$c])) { $sig[$c] = 1; }
	}
	if (!empty($fields['ief_match_size_op'])) {
		$sig['size'] = $fields['ief_match_size_op'] . ':' . intval($fields['ief_match_size_bytes'] ?? 0);
	}
	if ($labelId) { $sig['label'] = intval($labelId); }
	ksort($sig);
	return json_encode($sig);
}

/** Signatures of every non-deleted filter already in the given scope. */
function _filter_existing_signatures(?int $alias_id, int $domain_id): array {
	$options = array('deleted' => false);
	if ($alias_id !== null) {
		$options['alias_id'] = $alias_id;
	} else {
		$options['domain_wide'] = true;
		$options['domain_id'] = $domain_id;
	}
	$multi = new MultiInboundEmailFilter($options, array('ief_inbound_email_filter_id' => 'ASC'));
	$multi->load();

	$sigs = array();
	foreach ($multi as $f) {
		$fields = array(
			'ief_match_from'           => (string)$f->get('ief_match_from'),
			'ief_match_to'             => (string)$f->get('ief_match_to'),
			'ief_match_subject'        => (string)$f->get('ief_match_subject'),
			'ief_match_has_words'      => (string)$f->get('ief_match_has_words'),
			'ief_match_excludes'       => (string)$f->get('ief_match_excludes'),
			'ief_action_forward_to'    => (string)$f->get('ief_action_forward_to'),
			'ief_match_has_attachment' => (bool)$f->get('ief_match_has_attachment'),
			'ief_action_archive'       => (bool)$f->get('ief_action_archive'),
			'ief_action_mark_read'     => (bool)$f->get('ief_action_mark_read'),
			'ief_action_star'          => (bool)$f->get('ief_action_star'),
			'ief_action_delete'        => (bool)$f->get('ief_action_delete'),
			'ief_action_never_spam'    => (bool)$f->get('ief_action_never_spam'),
			'ief_action_mark_spam'     => (bool)$f->get('ief_action_mark_spam'),
		);
		if ($f->get('ief_match_size_op')) {
			$fields['ief_match_size_op'] = (string)$f->get('ief_match_size_op');
			$fields['ief_match_size_bytes'] = intval($f->get('ief_match_size_bytes'));
		}
		$lid = intval($f->get('ief_action_ilb_inbound_email_label_id'));
		$sigs[_filter_signature($fields, $lid > 0 ? $lid : null)] = true;
	}
	return $sigs;
}

/** Compact human criteria chips for a parsed candidate (preview table). */
function _filter_candidate_criteria_chips(array $fields): array {
	$chips = array();
	if (!empty($fields['ief_match_from']))      { $chips[] = 'From: ' . $fields['ief_match_from']; }
	if (!empty($fields['ief_match_to']))        { $chips[] = 'To: ' . $fields['ief_match_to']; }
	if (!empty($fields['ief_match_subject']))   { $chips[] = 'Subject: ' . $fields['ief_match_subject']; }
	if (!empty($fields['ief_match_has_words'])) { $chips[] = 'Has: ' . $fields['ief_match_has_words']; }
	if (!empty($fields['ief_match_excludes']))  { $chips[] = 'Excludes: ' . $fields['ief_match_excludes']; }
	if (!empty($fields['ief_match_size_op'])) {
		$chips[] = 'Size ' . ($fields['ief_match_size_op'] === 'gt' ? '>' : '<') . ' '
			. number_format(intval($fields['ief_match_size_bytes'] ?? 0)) . ' B';
	}
	if (!empty($fields['ief_match_has_attachment'])) { $chips[] = 'Has attachment'; }
	return $chips;
}

/** Compact human action chips for a parsed candidate, excluding the label. */
function _filter_candidate_action_chips(array $fields): array {
	$chips = array();
	if (!empty($fields['ief_action_never_spam'])) { $chips[] = 'Never spam'; }
	if (!empty($fields['ief_action_star']))       { $chips[] = 'Star'; }
	if (!empty($fields['ief_action_mark_read']))  { $chips[] = 'Mark read'; }
	if (!empty($fields['ief_action_archive']))    { $chips[] = 'Archive'; }
	if (!empty($fields['ief_action_forward_to'])) { $chips[] = 'Forward: ' . $fields['ief_action_forward_to']; }
	if (!empty($fields['ief_action_delete']))     { $chips[] = 'Delete'; }
	return $chips;
}
?>
