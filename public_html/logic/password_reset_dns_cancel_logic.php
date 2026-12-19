<?php
/**
 * Stopping a DNS account recovery (DnsRecovery), three ways, each a POST:
 *
 *   code     the single-use code in the warning mail's Cancel link. Whoever
 *            holds the mail may stop it; nobody need be signed in.
 *   wait_id  a Cancel button pressed in a signed-in session: the account's
 *            own banner, or the notice a top administrator sees.
 *
 * Opening the mailed link only shows the button.
 *
 * @version 1.0
 */
function password_reset_dns_cancel_logic(array $input): LogicResult {
	$page_vars = array(
		'code'    => (string)($input['c'] ?? $input['code'] ?? ''),
		'wait_id' => (int)($input['wait_id'] ?? 0),
		'done'    => null,
	);
	if (!LibraryFunctions::isFormSubmission()) {
		return LogicResult::render($page_vars);
	}
	if (!RequestLogger::check_attempt_limit('dns_recovery_cancel', 20, 900)) {
		return LogicResult::error('Too many attempts. Please try again in 15 minutes.');
	}
	if ($page_vars['wait_id'] > 0) {
		$done = DnsRecovery::cancelBySession($page_vars['wait_id'], SessionControl::get_instance());
	} else {
		$done = DnsRecovery::cancelByCode($page_vars['code']);
	}
	RequestLogger::log('dns_recovery_cancel', 'cancel', $done, array('note' => 'DNS account recovery cancel'));
	$page_vars['done'] = $done;
	return LogicResult::render($page_vars);
}

function password_reset_dns_cancel_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Stop a DNS account recovery: with the code from its warning mail, or with wait_id from the account\'s own session or a top administrator\'s.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => [
			'code'    => ['type' => 'string', 'required' => false, 'label' => 'The code in the warning mail\'s link'],
			'wait_id' => ['type' => 'int', 'required' => false, 'label' => 'The wait to stop'],
		],
	];
}
