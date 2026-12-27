<?php
/**
 * External recovery-address confirm step
 * (specs/mailbox_security_levels.md § Password reset, Population 3).
 *
 * The link mailed to a candidate recovery address (Activation::
 * email_recovery_verify_send) opens this page, which names the address and
 * asks for one click; the click (a POST) stamps usr_recovery_email_verified_time
 * and makes the candidate the account's live recovery path. Opening the link
 * changes nothing, so a mail scanner fetching it cannot confirm an address
 * nobody read the mail at. No login is required: the code proves control of
 * the inbox, and the address was chosen from a step-up-gated session
 * (security_logic).
 *
 * @version 1.2 - an account whose own address is not confirmed yet gets no recovery address
 * @version 1.1 - a button confirms; opening the link changes nothing
 * @version 1.0
 */
require_once(__DIR__ . '/../includes/PathHelper.php');

function recovery_verify_logic(array $input): LogicResult {
	$page_vars = array('session' => SessionControl::get_instance(), 'settings' => Globalvars::get_instance(), 'state' => 'invalid');

	$act_code = isset($input['act_code']) ? trim((string)$input['act_code']) : '';
	if ($act_code === '') {
		$page_vars['message'] = 'This confirmation link is missing its code.';
		return LogicResult::render($page_vars);
	}

	// checkTempCode refuses a deleted code and getTempCodeInfo does not, so a
	// link is of no use after it was used.
	$record = Activation::checkTempCode($act_code, Activation::RECOVERY_VERIFY)
		? Activation::getTempCodeInfo($act_code, Activation::RECOVERY_VERIFY) : null;
	if (!$record) {
		$page_vars['message'] = 'This confirmation link has expired or has already been used. Please request a new one from your security settings.';
		return LogicResult::render($page_vars);
	}

	$user = new User((int)$record->act_usr_user_id, TRUE);
	if (!$user->key) {
		$page_vars['message'] = 'The account for this confirmation link no longer exists.';
		return LogicResult::render($page_vars);
	}

	// Held to the account's CURRENT candidate: a link for an address the user
	// has since changed or removed neither brings it back nor undoes a newer
	// choice.
	$recovery_email = strtolower(trim((string)$record->act_usr_email));
	if ($recovery_email === '' || $recovery_email !== strtolower(trim((string)$user->get('usr_recovery_email')))) {
		$page_vars['message'] = 'This confirmation link no longer matches your current recovery address. Please request a fresh one from your security settings.';
		return LogicResult::render($page_vars);
	}

	// The account's own address comes first (User::confirm_email_first()). Whoever
	// reads this mail may be somebody else, so that address is not named here.
	if ($user->confirm_email_first() !== null) {
		$page_vars['message'] = 'Confirm the email address of the account first, then open this link again. Its Security page can send that link again.';
		return LogicResult::render($page_vars);
	}

	$page_vars['act_code'] = $act_code;
	$page_vars['recovery_email'] = $recovery_email;
	if (!LibraryFunctions::isFormSubmission()) {
		$page_vars['state'] = 'confirm';
		return LogicResult::render($page_vars);
	}

	// No one need be signed in: the code mailed to the address is the authority.
	$user->set('usr_recovery_email_verified_time', gmdate('Y-m-d H:i:s'));
	SystemBase::rule_checked_write(function () use ($user, $act_code) {
		$user->save();
		Activation::deleteTempCode($act_code);
	});

	$page_vars['state'] = 'done';
	$page_vars['message'] = 'Your recovery address is confirmed. Password reset links will also be sent there.';
	return LogicResult::render($page_vars);
}
?>
