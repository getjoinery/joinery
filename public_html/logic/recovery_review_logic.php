<?php
/**
 * The review of a DNS account recovery (DnsRecovery), for the person who held
 * the account before it. A browser session in which a passkey older than the
 * recovery answered is shown what the recovery changed and says whose it was:
 *
 *   action=mine      the recovery was theirs: the 30 days end
 *   action=not_mine  it was not: its password, the app and the passkeys added
 *                    since go, every other session and app sign-in ends, the
 *                    30 days end, the top administrators are told, and the
 *                    holder sets a new password
 *
 * Any other session of the account is told how to get here and changes nothing.
 *
 * @version 1.0
 */
function recovery_review_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$user = new User((int)$session->get_user_id(), TRUE);

	$page_vars = array(
		'recovered' => DnsRecovery::recentlyRecovered($user),
		'holder'    => DnsRecovery::holderPresent($user),
		'facts'     => null,
		'done'      => null,
		'kept'      => array(),
		'reset_url' => '',
	);
	if (!$page_vars['recovered']) {
		return LogicResult::render($page_vars);
	}
	$page_vars['facts'] = DnsRecovery::reviewFacts($user);

	$action = (string)($input['action'] ?? '');
	if (!LibraryFunctions::isFormSubmission() || ($action !== 'mine' && $action !== 'not_mine')) {
		return LogicResult::render($page_vars);
	}
	if (!$page_vars['holder']) {
		return LogicResult::error('Confirm with a passkey this account held before the recovery, then answer here.');
	}
	if ($action === 'mine') {
		DnsRecovery::confirmMine($user);
		$page_vars['done'] = 'mine';
	} else {
		$page_vars['kept'] = DnsRecovery::disown($user);
		$page_vars['done'] = 'not_mine';
		// The recovery's password is gone and nobody knows the one in its
		// place: a one-time link for the holder to set their own.
		$page_vars['reset_url'] = PasswordResetAuthorizers::issueResetUrl(new User((int)$user->key, TRUE));
	}
	$page_vars['recovered'] = !empty($page_vars['kept']);
	$page_vars['holder'] = !empty($page_vars['kept']);
	return LogicResult::render($page_vars);
}

function recovery_review_logic_descriptor(): array {
	return [
		'requires_session' => true,
		'auth' => ['min_user_permission' => 0, 'requires_browser_session' => true],
		'description' => 'What a DNS account recovery changed on the caller\'s account, and (action: mine or not_mine) the earlier holder\'s answer to it. Answering needs a browser session in which a passkey older than the recovery was confirmed.',
		'mutates' => true,
		'input' => [
			'action' => ['type' => 'string', 'required' => false, 'label' => 'mine or not_mine'],
		],
	];
}
