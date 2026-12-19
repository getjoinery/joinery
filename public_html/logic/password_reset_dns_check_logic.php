<?php
/**
 * The page a DNS account recovery's private link opens (DnsRecovery): Check
 * my record, the wait's status, and Finish.
 *
 * The link carries the address and the secret after the '#', which a browser
 * never sends; the page's script puts them in the form, and they travel only
 * in POST bodies. Opening the page changes nothing.
 *
 *   action=check   ask the domain's nameservers for the record; seen on all
 *                  of them, the wait begins. Also how the page learns what a
 *                  wait is doing.
 *   action=finish  after the wait: ask again, then go to the reset page.
 *
 * @version 1.1 - a check is counted against its limit before its work, not after
 * @version 1.0
 */
function password_reset_dns_check_logic(array $input): LogicResult {
	$page_vars = array(
		'enabled' => DnsRecovery::enabled(),
		'address' => '',
		'secret'  => '',
		'status'  => null,
		'record_name'  => '',
		'record_value' => '',
		'vault_sentence' => DnsRecovery::VAULT_SENTENCE,
	);
	if (!$page_vars['enabled'] || !LibraryFunctions::isFormSubmission()) {
		return LogicResult::render($page_vars);
	}

	$address = DnsRecovery::normalizeAddress((string)($input['address'] ?? ''));
	$secret  = strtolower(trim((string)($input['secret'] ?? '')));
	$action  = (string)($input['action'] ?? 'check');
	$domain  = DnsRecovery::domainOf($address);
	if ($domain === '' || !DnsRecovery::isSecretShaped($secret)) {
		$page_vars['status'] = array('state' => 'invalid');
		return LogicResult::render($page_vars);
	}
	// Handed back in the page's body, so the next button can send them again.
	$page_vars['address'] = $address;
	$page_vars['secret'] = $secret;
	$page_vars['record_name'] = DnsRecovery::recordName($domain);
	$page_vars['record_value'] = DnsRecovery::recordValue($secret);

	if (!RequestLogger::check_attempt_limit('dns_recovery_check', 10, 900)) {
		return LogicResult::error('Too many checks. Please try again in 15 minutes.');
	}
	// Counted before the work: a check asks nameservers a stranger named and
	// can take seconds, and requests sent together must not all pass the limit.
	RequestLogger::log('dns_recovery_check', $action === 'finish' ? 'finish' : 'check', false,
		array('note' => 'DNS account recovery'));
	$status = $action === 'finish' ? DnsRecovery::finish($address, $secret) : DnsRecovery::check($address, $secret);

	if ($status['state'] === 'reset') {
		// A browser goes on to the reset page; the API names it as 'redirect'.
		return LogicResult::redirect($status['url']);
	}
	$page_vars['status'] = $status;
	return LogicResult::render($page_vars);
}

function password_reset_dns_check_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Check a DNS account recovery\'s record, read what its wait is doing, or finish it (action: check or finish). Finish answers with the reset page\'s address.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => [
			'address' => ['type' => 'string', 'required' => true, 'label' => 'Account email address'],
			'secret'  => ['type' => 'string', 'required' => true, 'label' => 'The recovery\'s secret'],
			'action'  => ['type' => 'string', 'required' => false, 'label' => 'check or finish'],
		],
	];
}
