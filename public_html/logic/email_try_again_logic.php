<?php
/**
 * The dashboard notice's Try again button (RefusedAddresses::own_notice): a
 * person whose address bounced has the email service take it off its list.
 * Only their own address, only a bounce, and only a week or more after it, so
 * a dead address is tried at most once a week.
 *
 * @version 1.0
 */
function email_try_again_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$session->check_permission(0);
	$address = (string)(new User($session->get_user_id(), TRUE))->get('usr_email');

	if (LibraryFunctions::isFormSubmission() && RefusedAddresses::may_retry_own($address)) {
		$free = !RefusedAddresses::try_again($address);
		$session->save_message(new DisplayMessage(
			$free ? 'We send to ' . $address . ' again. If it bounces once more, this page will say so.'
				: 'Mail to ' . $address . ' is still blocked. Change your address, or ask us to look into it.',
			$free ? 'Trying again' : 'Still blocked', '/^\/profile/',
			$free ? DisplayMessage::MESSAGE_ANNOUNCEMENT : DisplayMessage::MESSAGE_ERROR,
			DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, 'profilebox', TRUE));
	}
	return LogicResult::redirect('/profile');
}
