<?php
/**
 * The asking page of a DNS account recovery (DnsRecovery): one field, the
 * account's email address, answered with the record to publish and a private
 * link to come back with. The answer has the same shape for every address
 * typed, known or not. No DNS lookup and no mail happen here.
 *
 * A username is not accepted: the answer names the address's domain, which
 * would tell a stranger where a username's mail lives.
 *
 * @version 1.0
 */
function password_reset_dns_logic(array $input): LogicResult {
	$page_vars = array(
		'enabled' => DnsRecovery::enabled(),
		'mode'    => DnsRecovery::mode(),
		'request' => null,
		'vault_sentence' => DnsRecovery::VAULT_SENTENCE,
	);
	if (!$page_vars['enabled']) {
		return LogicResult::render($page_vars);
	}

	if (LibraryFunctions::isFormSubmission() && isset($input['email'])) {
		if (!RequestLogger::check_attempt_limit('dns_recovery_request', 5, 900)) {
			return LogicResult::error('Too many recovery requests. Please try again in 15 minutes.');
		}
		$request = DnsRecovery::request((string)$input['email']);
		RequestLogger::log('dns_recovery_request', 'request', $request !== null,
			array('note' => 'DNS account recovery asked for'));
		if ($request === null) {
			return LogicResult::error('Enter the email address of the account, for example you@example.com.');
		}
		$request['link'] = LibraryFunctions::get_absolute_url('/password-reset-dns-check')
			. '#' . $request['address'] . ':' . $request['secret'];
		$request['hold_minutes'] = (int)(DnsRecovery::HOLD_SECONDS / 60);
		$request['wait_days']    = (int)(DnsRecovery::WAIT_SECONDS / 86400);
		$request['valid_hours']  = DnsRecovery::REQUEST_HOURS;
		$page_vars['request'] = $request;
	}

	return LogicResult::render($page_vars);
}

/** The form: the web page's and GET /api/v1/form/password_reset_dns's. */
function password_reset_dns_logic_form($formwriter, $user = null, $input = []) {
	$formwriter->textinput('email', 'Account email address:', [
		'required'     => true,
		'maxlength'    => 128,
		'autocomplete' => 'email',
	]);
	$formwriter->submitbutton('btn_submit', 'Show me the record');
}

function password_reset_dns_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description'      => 'Start a DNS account recovery: returns the TXT record to publish on the email address\'s domain and the secret to check it with. The answer has the same shape whether or not the address has an account.',
		'requires_session' => false,
		'mutates'          => true,
		'input'            => [
			'email' => ['type' => 'string', 'required' => true, 'label' => 'Account email address'],
		],
	];
}
