<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

/**
 * Client-side passkey ceremony failure telemetry. The browser's WebAuthn
 * layer refuses ceremonies with opaque errors (NotAllowedError) that never
 * reach any server action - the JS helper posts them here so failures are
 * visible in the request log (feature 'passkey_client') with the surface,
 * error name, timing, and focus state attached.
 *
 * A visitor still signing in may report too: a passkey that fails at /login,
 * /verify-totp or a password reset fails before anyone is signed in. Theirs
 * are limited by network, name the account only when its password was already
 * given (Login2fa::pendingUser()), and keep the first part of the page's path
 * alone, since the rest can be a private link.
 */
function passkey_client_report_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));

	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	$context = substr(preg_replace('#[^a-zA-Z0-9:_/.\-]#', '', (string)($input['context'] ?? 'unknown')), 0, 80);
	if (!$user_id) {
		if (!RequestLogger::check_attempt_limit('passkey_client', 20, 900)) {
			return LogicResult::render(['recorded' => false]);
		}
		$pending = Login2fa::pendingUser();
		$user_id = $pending !== null ? (int)$pending->key : 0;
		$context = preg_replace('#^([^/]*/[^/]*).*$#', '$1', $context);
	}
	$name = mb_substr(trim((string)($input['error_name'] ?? 'Error')), 0, 40);
	$message = mb_substr(trim((string)($input['error_message'] ?? '')), 0, 140);
	$focus = !empty($input['focus']) ? '1' : '0';
	$visibility = substr(preg_replace('#[^a-z]#', '', (string)($input['visibility'] ?? '')), 0, 10);
	// Kept to what the column holds: an hour is longer than any ceremony.
	$elapsed_ms = isset($input['elapsed_ms']) ? max(0, min(3600000, (int)$input['elapsed_ms'])) : null;

	$log_options = [
		'user_id' => $user_id ?: null,
		'note' => $name . ': ' . $message . ' [focus=' . $focus . ' vis=' . $visibility . ']',
	];
	if ($elapsed_ms !== null) {
		$log_options['response_ms'] = $elapsed_ms;
	}
	RequestLogger::log('passkey_client', $context, false, $log_options);

	return LogicResult::render(['recorded' => true]);
}

function passkey_client_report_logic_descriptor() {
	return [
		'requires_session' => false,
		'auth' => array('min_user_permission' => 0),
		'description' => 'Record a browser-side passkey ceremony failure (error name, surface, timing) for diagnostics',
		'input' => [
			'context' => ['type' => 'string', 'required' => false, 'max_length' => 80, 'label' => 'Ceremony surface'],
			'error_name' => ['type' => 'string', 'required' => false, 'max_length' => 40, 'label' => 'Browser error name'],
			'error_message' => ['type' => 'string', 'required' => false, 'max_length' => 140, 'label' => 'Browser error message'],
			'focus' => ['type' => 'bool', 'required' => false, 'label' => 'Document had focus'],
			'visibility' => ['type' => 'string', 'required' => false, 'max_length' => 10, 'label' => 'Document visibility state'],
			'elapsed_ms' => ['type' => 'int', 'required' => false, 'label' => 'Elapsed milliseconds'],
		],
	];
}
?>
