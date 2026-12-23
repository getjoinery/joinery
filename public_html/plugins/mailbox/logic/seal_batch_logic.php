<?php
/**
 * API action: mailbox/seal_batch — one bounded backlog-sealing pass.
 *
 * POST /api/v1/action/mailbox/seal_batch (browser session). Body: {domain_id},
 * or {alias_id} for one mailbox raised on its own.
 * Runs mailbox_protection_seal_batch() (200 rows per pass, sealing uses only
 * the holder's vault PUBLIC key) and returns {sealed, remaining, sealed_total}:
 * the messages and send attempts this pass sealed, those left, and the
 * messages sealed by now. The domain
 * editor's receipt card loops this until remaining is 0, resolving its
 * progress row in place (specs/mailbox_raise_receipt.md). A pass that seals
 * nothing while rows remain signals an unsealable backlog (a holder lost
 * their vault after the raise); the caller stops on that shape.
 *
 * @version 1.3
 * @changelog 1.3 - also answers sealed_total: the send attempts a pass seals count as progress, not as messages
 * @changelog 1.1 - accepts an alias_id scope, so one protected mailbox converges
 *   its own backlog without touching the rest of its domain
 */

function seal_batch_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/includes/protection_ceremony.php'));
	require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));

	$session = SessionControl::get_instance();
	// It re-encrypts or decrypts the mail of every mailbox in scope: the
	// messages' own write level.
	if (!Access::decide(InboundEmailMessage::access_level('write'), $session)) {
		return LogicResult::error('Not authorized.');
	}

	// Scope: one mailbox when the caller names it (a pulled-in mailbox raised on
	// its own, specs/mailbox_connect_flow.md § D), the whole domain otherwise.
	// Same pass, same per-row work — only the row set differs.
	$alias_scope_id = intval($input['alias_id'] ?? 0);
	if ($alias_scope_id > 0) {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
		$alias = new InboundEmailAlias($alias_scope_id, TRUE);
		if (!$alias->key) {
			return LogicResult::error('Unknown mailbox.');
		}
		if (!$alias->seals_content()) {
			return LogicResult::error('This mailbox does not seal content.');
		}
		$domain = new InboundEmailDomain(intval($alias->get('iea_ied_inbound_email_domain_id')), TRUE);
		if (!$domain->key) {
			return LogicResult::error('Unknown domain.');
		}
	} else {
		$domain = new InboundEmailDomain(intval($input['domain_id'] ?? 0), TRUE);
		if (!$domain->key) {
			return LogicResult::error('Unknown domain.');
		}
		// A Standard domain can still hold a Private mailbox, and its backlog is
		// as real as any other — refuse only when nothing in scope seals at all.
		if (!$domain->seals_content()
				&& !InboundEmailAlias::domainHasSealingMailbox(intval($domain->key))) {
			return LogicResult::error('Nothing on this domain seals content.');
		}
	}

	$result = mailbox_protection_seal_batch($domain, 200, $alias_scope_id);
	return LogicResult::render(array(
		'sealed' => intval($result['sealed']),
		'remaining' => intval($result['remaining']),
		'sealed_total' => intval($result['sealed_total']),
	));
}

function seal_batch_logic_descriptor() {
	return array(
		'requires_session' => true,
		'auth' => array('min_user_permission' => 0, 'requires_browser_session' => true),
		'description' => 'Seal one bounded batch of a protected domain or mailbox\'s unsealed messages and send attempts; returns the counts sealed and remaining, and sealed_total, the messages sealed by now',
		'input' => [
			'alias_id' => ['type' => 'int', 'required' => false, 'label' => 'Mailbox alias ID'],
			'domain_id' => ['type' => 'int', 'required' => false, 'label' => 'Domain ID (when no alias)'],
		],
	);
}
?>
