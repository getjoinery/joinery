<?php
/**
 * The page behind a campaign's unsubscribe button (CampaignUnsubscribe::
 * PAGE_PATH, ?t=). No sign-in: the signed link names the person and what to
 * stop, one mailing list or the site's announcements.
 *
 * Opening it asks first and changes nothing, because mail scanners open the
 * links in incoming mail. A POST unsubscribes: the page's own button, or the
 * person's mail service sending what its unsubscribe button promises.
 *
 * The page never says whose address the link is for: an email gets forwarded,
 * and the account may have another address by the time it is opened.
 *
 * @version 1.1 - announcements, for a campaign that did not go to a list
 * @version 1.0
 */
function unsubscribe_logic(array $input): LogicResult {
	$token = is_string($input['t'] ?? null) ? trim($input['t']) : '';
	$page_vars = array('token' => $token, 'state' => 'invalid', 'announcements' => false, 'name' => '');

	$named = CampaignUnsubscribe::read($token);
	if (!$named) {
		return LogicResult::render($page_vars);
	}
	if ($named['mailing_list_id'] === CampaignUnsubscribe::ANNOUNCEMENTS) {
		$page_vars['announcements'] = true;
		$page_vars['name'] = (string)Globalvars::get_instance()->get_setting('site_name', true, true) ?: 'this site';
	} else {
		$list = new MailingList($named['mailing_list_id'], TRUE);
		$page_vars['name'] = ($list->key ? (string)$list->get('mlt_name') : '') ?: 'this mailing list';
	}

	if (!empty($input['confirm'])) {
		CampaignUnsubscribe::leave($named['user_id'], $named['mailing_list_id']);
	}
	$page_vars['state'] = CampaignUnsubscribe::is_getting($named['user_id'], $named['mailing_list_id']) ? 'ask' : 'done';
	return LogicResult::render($page_vars);
}

function unsubscribe_logic_descriptor(): array {
	return [
		'description' => 'Stop the mailing list, or the announcements, an email came from for the person it was sent to, by the signed link in the email.',
		'mutates'     => true,
		'auth'        => [
			'min_user_permission' => 0,
			'capability'       => null,
			'requires_session' => false,
			'allow_guest'      => true,
		],
		'input'       => [
			't'       => ['type' => 'string', 'required' => true, 'label' => 'Token from the unsubscribe link'],
			'confirm' => ['type' => 'bool', 'required' => false, 'label' => 'Unsubscribe'],
		],
	];
}
