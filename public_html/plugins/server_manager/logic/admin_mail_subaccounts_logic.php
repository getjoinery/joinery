<?php
/**
 * admin_mail_subaccounts_logic - the operator's Mail Subaccounts page.
 *
 * Every subaccount the mail provider holds for this site's account, beside
 * the record here that owns it (MailSubaccountAudit), so one left open with
 * nothing behind it is seen without a script. One act, a POST:
 *
 *   close   close a test's leftover (MailSubaccountAudit::closeLeftover says
 *           which those are). Level 10: it stops a subaccount sending.
 *
 * @version 1.1 - counts the ones not known here apart from the leftovers
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

function admin_mail_subaccounts_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$page_url = '/admin/server_manager/mail_subaccounts';
	$page_regex = '/\/admin\/server_manager\/mail_subaccounts/';
	$client = Smtp2GoClient::fromSettings();

	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		Access::demand(10, $session);
		$message = null;
		$error = null;
		if ((string)($input['action'] ?? '') !== 'close') {
			$error = 'Unknown action.';
		} elseif ($client === null) {
			$error = 'No SMTP2GO master key is set, so nothing can be closed from here.';
		} else {
			try {
				$name = MailSubaccountAudit::closeLeftover($client, trim((string)($input['subaccount_id'] ?? '')));
				$message = 'Closed ' . $name . ' at SMTP2GO. It stays listed there: a subaccount cannot be deleted.';
			} catch (\Throwable $e) {
				$error = 'Not closed: ' . $e->getMessage();
			}
		}
		if ($message) {
			$session->save_message(new DisplayMessage($message, 'Success', $page_regex,
				DisplayMessage::MESSAGE_ANNOUNCEMENT, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}
		if ($error) {
			$session->save_message(new DisplayMessage($error, 'Error', $page_regex,
				DisplayMessage::MESSAGE_ERROR, DisplayMessage::MESSAGE_DISPLAY_IN_PAGE));
		}
		return LogicResult::redirect($page_url);
	}

	$rows = array();
	$problem = '';
	if ($client === null) {
		$problem = 'No SMTP2GO master key is set on the Provisioning Setup page, so there is nothing to list.';
	} else {
		try {
			$rows = MailSubaccountAudit::rows($client);
		} catch (\Throwable $e) {
			$problem = 'SMTP2GO did not answer with the list: ' . $e->getMessage();
		}
	}
	$leftovers = count(array_filter(array_column($rows, 'leftover')));
	$unknown = count(array_filter(array_column($rows, 'unknown')));

	return LogicResult::render(array(
		'session'   => $session,
		'rows'      => $rows,
		'leftovers' => $leftovers,
		'unknown'   => $unknown,
		'problem'   => $problem,
		'page_url'  => $page_url,
	));
}
