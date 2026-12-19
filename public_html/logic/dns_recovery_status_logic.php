<?php
/**
 * The signed-in account's own DNS account recovery (DnsRecovery): whether one
 * is waiting, and the Cancel an app or the account's banner presses. A wait
 * the account did not ask for is someone else holding its domain's DNS.
 *
 *   action=cancel  stop the wait
 *
 * @version 1.0
 */
function dns_recovery_status_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$uid = (int)$session->get_user_id();

	$cancelled = false;
	if (($input['action'] ?? '') === 'cancel') {
		$cancelled = DnsRecovery::cancelFor($uid, DnsRecovery::REASON_ACCOUNT_CANCELLED);
	}
	$wait = DnsRecovery::waitingFor($uid);
	return LogicResult::render(array(
		'cancelled' => $cancelled,
		'pending'   => $wait !== null,
		'wait_id'   => $wait ? (int)$wait->key : null,
		'until'     => $wait ? gmdate('c', $wait->time_of('drw_wait_until')) : null,
		'removes_authenticator_app' => $wait ? (bool)$wait->get('drw_waives_factor') : null,
	));
}

function dns_recovery_status_logic_descriptor(): array {
	return [
		'requires_session' => true,
		'auth' => ['min_user_permission' => 0],
		'description' => 'Whether a DNS account recovery of the caller\'s own account is waiting, and (action: cancel) stop it.',
		'mutates' => true,
		'input' => [
			'action' => ['type' => 'string', 'required' => false, 'label' => 'cancel, to stop the wait'],
		],
	];
}
