<?php
/** @joinery-test
 * name: one_click_unsubscribe
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The unsubscribe button a mail program shows (RFC 8058; CampaignUnsubscribe):
 *
 *  - a campaign to a list carries List-Unsubscribe, an https link for that
 *    person and that list, and List-Unsubscribe-Post; one from a site served
 *    without https carries neither;
 *  - the link is signed: one with another person, another list or a changed
 *    signature is nobody's;
 *  - over the real site: opening the link changes nothing; the POST a mail
 *    service sends (no cookies, no form token) is answered 200 with no
 *    redirect and takes the person off that list only; a second one is
 *    answered the same;
 *  - the page never shows whose address the link is for;
 *  - announcements, campaigns that did not go to a list: the same button and
 *    a footer link stop them all, and only them, when queued and when sent;
 *    a service notice, ticked in the editor, reaches everyone, with neither;
 *  - the preferences page shows the choice and changes it both ways signed
 *    in, only stops it through a footer link, and leaves it alone when the
 *    form did not show it.
 *
 * Run: php tests/run.php db --filter=one_click_unsubscribe
 *
 * @version 1.1 - announcements, service notices and the preferences page
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
harness_boot();
harness_http_boot($argv);

if (!PluginHelper::isPluginActive('email_lists')) {
	section('One-click unsubscribe');
	harness_skip('email_lists active', 'plugin inactive on this deployment');
	harness_finish();
	return;
}

$make_list = function (string $label): MailingList {
	$list = new MailingList(NULL);
	$list->set('mlt_name', harness_fixture_name($label . ' ' . bin2hex(random_bytes(3))));
	$list->set('mlt_link', 'harnesstest-ocu-' . bin2hex(random_bytes(3)));
	$list->set('mlt_is_active', true);
	$list->save();
	$list->load();
	harness_register_model('MailingList', $list->key);
	return $list;
};
$join = function (MailingList $list, User $user) {
	$list->add_registrant($user->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
	harness_register_model('MailingListRegistrant', $list->is_user_in_list($user->key)->key);
};
$make_campaign = function (?MailingList $list, User $to, bool $service_notice = false): Email {
	$email = new Email(NULL);
	$email->set('eml_subject', harness_fixture_name('ocu ' . bin2hex(random_bytes(3))));
	$email->set('eml_message_html', '<p>body</p>');
	$email->set('eml_message_template_html', 'blank_template');
	$email->set('eml_status', Email::EMAIL_CREATED);
	$email->set('eml_type', $service_notice ? Email::TYPE_TRANSACTIONAL : Email::TYPE_MARKETING);
	if ($list) {
		$email->set('eml_mlt_mailing_list_id', $list->key);
	}
	$email->save();
	$email->load();
	harness_register_model('Email', $email->key);
	if (!$list) {
		$email->add_recipient_group('user', $to->key);
	}
	$email->queue();
	$email->load();
	return $email;
};

$member = make_user('OneClick');
$other = make_user('OneClickOther');
$list = $make_list('one click');
$second = $make_list('one click second');
$join($list, $member);
$join($list, $other);
$join($second, $member);

$sent = array();
$bodies = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$sent, &$bodies) {
	$sent[strtolower((string)$to)] = $message->getHeaders();
	$bodies[strtolower((string)$to)] = (string)$message->getHtmlBody();
	return true;
};
harness_defer(function () { EmailSender::$capture = null; });
harness_set_setting_mem('protocol_mode', 'https');

section('A campaign to a list carries the button');
CampaignSender::send_email($make_campaign($list, $member));
$headers = $sent[strtolower((string)$member->get('usr_email'))] ?? array();
$link = preg_match('~^<(https://[^<>\s]+)>$~D', (string)($headers['List-Unsubscribe'] ?? ''), $m) ? $m[1] : '';
check($link !== '', 'List-Unsubscribe is one https link in angle brackets', json_encode($headers));
check(($headers['List-Unsubscribe-Post'] ?? null) === 'List-Unsubscribe=One-Click', 'List-Unsubscribe-Post says it takes one POST');
parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
$token = (string)($query['t'] ?? '');
check(parse_url($link, PHP_URL_PATH) === CampaignUnsubscribe::PAGE_PATH
	&& CampaignUnsubscribe::read($token) === array('user_id' => (int)$member->key, 'mailing_list_id' => (int)$list->key),
	'the link names this person and this list');
$others = $sent[strtolower((string)$other->get('usr_email'))]['List-Unsubscribe'] ?? '';
check($others !== '' && $others !== ($headers['List-Unsubscribe'] ?? ''), 'every recipient has a link of their own');

harness_set_setting_mem('protocol_mode', 'http');
$sent = array();
$r = CampaignSender::send_email($make_campaign($list, $member));
check($r['sent'] === 2 && !isset($sent[strtolower((string)$member->get('usr_email'))]['List-Unsubscribe']),
	'a site served without https sends the campaign without them', json_encode($r));
harness_set_setting_mem('protocol_mode', 'https');

section('The link is signed');
list($uid, $lid, $sig) = explode('.', $token);
$flipped = ($sig[0] === 'A' ? 'B' : 'A') . substr($sig, 1);
foreach (array(
	'another person' => $other->key . ".$lid.$sig",
	'another list' => "$uid.{$second->key}.$sig",
	'announcements in place of the list' => "$uid.0.$sig",
	'a changed signature' => "$uid.$lid.$flipped",
	'no signature' => "$uid.$lid.",
	'a line break after it' => $token . "\n",
	'nothing' => '',
) as $what => $bad) {
	check(CampaignUnsubscribe::read($bad) === null, "refused: $what");
}

section('Over the site');
$on = function (MailingList $l, User $u): bool { return (bool)$l->is_user_in_list($u->key); };
$path = CampaignUnsubscribe::PAGE_PATH;
$get = harness_request('GET', "$path?t=$token", array('accept' => 'text/html'));
check($get['status'] === 200 && strpos($get['body'], htmlspecialchars((string)$list->get('mlt_name'))) !== false
	&& strpos($get['body'], 'name="t"') !== false, 'the link opens a page naming the list, with a button', $get['status'] . ' ' . $get['error']);
check(stripos($get['body'], (string)$member->get('usr_email')) === false, 'which does not show the address');
check($on($list, $member), 'opening it changes nothing');

$bad = harness_request('POST', "$path?t=" . $other->key . ".$lid.$sig", array('body' => 'List-Unsubscribe=One-Click', 'encode' => 'raw',
	'headers' => array('Content-Type: application/x-www-form-urlencoded')));
check($on($list, $other) && $on($list, $member) && strpos($bad['body'], 'This Link Does Not Work') !== false, 'a POST with a link nobody signed takes nobody off');

$post = harness_request('POST', "$path?t=$token", array('body' => 'List-Unsubscribe=One-Click', 'encode' => 'raw',
	'headers' => array('Content-Type: application/x-www-form-urlencoded')));
check($post['status'] === 200 && (string)$post['redirect_url'] === '', 'a mail service\'s POST is answered 200, with no redirect', $post['status'] . ' ' . $post['redirect_url'] . ' ' . $post['error']);
check(!$on($list, $member), 'and the person is off the list');
check($on($second, $member) && $on($list, $other), 'their other list, and everybody else, are left alone');

$again = harness_request('POST', "$path?t=$token", array('body' => array('List-Unsubscribe' => 'One-Click'), 'encode' => 'multipart'));
check($again['status'] === 200 && strpos($again['body'], 'Unsubscribed') !== false, 'a second one, sent as multipart, is answered the same', (string)$again['status']);

$page_token = (string)CampaignUnsubscribe::token((int)$member->key, (int)$second->key);
$pressed = harness_request('POST', $path, array('body' => array('t' => $page_token), 'encode' => 'form', 'accept' => 'text/html'));
check($pressed['status'] === 200 && !$on($second, $member), 'the page\'s own button takes them off too', (string)$pressed['status']);

section('Announcements: a campaign that did not go to a list');
$mine = strtolower((string)$other->get('usr_email'));
$out = function (User $u): bool { return CampaignOptOut::of((int)$u->key) !== null; };
$waiting = $make_campaign(null, $other);   // queued now, sent after they opt out
$sent = array();
CampaignSender::send_email($make_campaign(null, $other));
$link = trim((string)($sent[$mine]['List-Unsubscribe'] ?? ''), '<>');
parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
$token = (string)($query['t'] ?? '');
check(($sent[$mine]['List-Unsubscribe-Post'] ?? null) === 'List-Unsubscribe=One-Click'
	&& CampaignUnsubscribe::read($token) === array('user_id' => (int)$other->key, 'mailing_list_id' => CampaignUnsubscribe::ANNOUNCEMENTS),
	'it carries the button, for this person\'s announcements', json_encode($sent));
check(strpos($bodies[$mine] ?? '', htmlspecialchars($link)) !== false && strpos($bodies[$mine], 'stop getting announcements') !== false,
	'and its footer says how to stop them, with the same link');
check(strpos(CampaignSender::preview($waiting, $other), 'stop getting announcements') !== false, 'the preview shows that footer');

$get = harness_request('GET', "$path?t=$token", array('accept' => 'text/html'));
check($get['status'] === 200 && strpos($get['body'], 'announcements from') !== false && !$out($other), 'the link asks first', (string)$get['status']);
$post = harness_request('POST', "$path?t=$token", array('body' => 'List-Unsubscribe=One-Click', 'encode' => 'raw',
	'headers' => array('Content-Type: application/x-www-form-urlencoded')));
if ($out($other)) {
	harness_register_model('CampaignOptOut', CampaignOptOut::of((int)$other->key)->key);
}
check($post['status'] === 200 && $out($other), 'a mail service\'s POST opts the person out', (string)$post['status']);
check($on($list, $other) && !$out($member), 'they stay on their mailing list, and nobody else is opted out');
$again = harness_request('POST', "$path?t=$token", array('body' => array('List-Unsubscribe' => 'One-Click'), 'encode' => 'form'));
check($again['status'] === 200 && count(new MultiCampaignOptOut(array('cpo_usr_user_id' => $other->key))) === 1, 'a second one changes nothing');

$sent = array();
$r = CampaignSender::send_email($waiting);
check($r === array('sent' => 0, 'failed' => 0, 'skipped' => 1) && !$sent, 'one queued before they opted out is not sent to them', json_encode($r));
$next = $make_campaign(null, $other);
check(count(new MultiEmailRecipient(array('email_id' => $next->key))) === 0 && (int)$next->get('eml_status') === Email::EMAIL_CREATED, 'nor are they put on the next one');
check($next->count_audience(array((int)$other->key, (int)$member->key)) === array('goes_to' => 1, 'opted_out' => 1, 'unreachable' => 0), 'whose page counts them apart');
$r = CampaignSender::send_email($make_campaign($list, $member));
check($r['sent'] === 1 && isset($sent[$mine]), 'a campaign to their list still reaches them', json_encode($r));

$sent = array();
$notice = $make_campaign(null, $other, true);
$r = CampaignSender::send_email($notice);
check($notice->is_service_notice() && $r['sent'] === 1 && isset($sent[$mine]), 'and so does a service notice', json_encode($r));
check(!isset($sent[$mine]['List-Unsubscribe']) && strpos($bodies[$mine], 'announcements') === false && strpos($bodies[$mine], 'registered on our site') !== false,
	'which has no button, and no link that would do nothing');
$to_list = $make_campaign($list, $member, true);
check(!$to_list->is_service_notice(), 'a campaign to a list is never one');

section('The campaign editor');
if (session_id() === '') @session_start();
$_SESSION = array();
SessionControl::get_instance()->store_session_variables(make_user('OneClickAdmin', 10));
$edit = function (array $input, ?Email $email = null): Email {
	$subject = harness_fixture_name('ocu ' . bin2hex(random_bytes(3)));
	harness_call_logic('plugins/email_lists/admin/logic/admin_email_edit_logic.php', 'admin_email_edit_logic', $input + array(
		'eml_description' => '', 'eml_subject' => $subject, 'eml_from_address' => 'a@example.com', 'eml_from_name' => 'A', 'eml_preview_text' => '',
		'eml_message_html' => '<p>body</p>', 'eml_message_template_html' => 'blank_template', 'eml_mlt_mailing_list_id' => '',
	) + ($email ? array('edit_primary_key_value' => $email->key) : array()), 'POST');
	$saved = (new MultiEmail(array('eml_subject' => $subject)))->first();
	if (!$email) {
		harness_register_model('Email', $saved->key);
	}
	return $saved;
};
$plain = $edit(array());
check(!$plain->is_service_notice(), 'a campaign is not a service notice unless its box is ticked');
check($edit(array('service_notice' => '1'), $plain)->is_service_notice(), 'ticking the box makes it one');
$listed = $edit(array('service_notice' => '1', 'eml_mlt_mailing_list_id' => (string)$list->key), $plain);
check(!$listed->is_service_notice() && (int)$listed->get('eml_type') === Email::TYPE_MARKETING, 'choosing a mailing list clears it');

section('The preferences page');
$prefs = function (array $input, string $method = 'POST') {
	return harness_call_logic('logic/contact_preferences_logic.php', 'contact_preferences_logic', $input, $method);
};
$form = function (User $u, array $input): string {
	ob_start();
	$fw = new FormWriterV2HTML5('ocu' . bin2hex(random_bytes(3)));
	contact_preferences_logic_form($fw, $u, $input);
	return ob_get_clean() . $fw->end_form();
};
$_SESSION = array();
$via = array('user' => (int)$other->key, 'hash' => (string)$other->get('usr_authhash'));
$prefs($via, 'GET');
check(strpos($form($other, $via), 'name="announcements"') === false, 'through a footer link, someone opted out is not shown the box');
$prefs($via + array('announcements_offered' => '1', 'announcements' => '1', 'new_list_subscribes' => array((string)$list->key)));
check($out($other), 'and posting it by hand does not start them again');

SessionControl::get_instance()->store_session_variables($other);
check(preg_match('~name="announcements"[^>]*checked~', $form($other, array())) === 0 && strpos($form($other, array()), 'name="announcements"') !== false,
	'signed in, the box is there, unticked');
$prefs(array('announcements_offered' => '1', 'announcements' => '1', 'new_list_subscribes' => array((string)$list->key)));
check(!$out($other), 'ticking it starts them again');
$prefs(array('new_list_subscribes' => array((string)$list->key)));
check(!$out($other), 'a form that did not show the box changes nothing');
$_SESSION = array();
$prefs($via + array('announcements_offered' => '1', 'new_list_subscribes' => array((string)$list->key)));
check($out($other) && $on($list, $other), 'unticking it through a footer link stops them, and nothing else');
check(count(new MultiCampaignOptOut(array('cpo_usr_user_id' => $other->key))) === 1, 'it is one row throughout');

harness_finish();
