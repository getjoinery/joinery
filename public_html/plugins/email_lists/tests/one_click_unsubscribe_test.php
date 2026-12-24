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
 *    person and that list, and List-Unsubscribe-Post; a campaign to a group
 *    carries neither, nor does one from a site served without https;
 *  - the link is signed: one with another person, another list or a changed
 *    signature is nobody's;
 *  - over the real site: opening the link changes nothing; the POST a mail
 *    service sends (no cookies, no form token) is answered 200 with no
 *    redirect and takes the person off that list only; a second one is
 *    answered the same;
 *  - the page never shows whose address the link is for.
 *
 * Run: php tests/run.php db --filter=one_click_unsubscribe
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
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
$make_campaign = function (?MailingList $list, User $to): Email {
	$email = new Email(NULL);
	$email->set('eml_subject', harness_fixture_name('ocu ' . bin2hex(random_bytes(3))));
	$email->set('eml_message_html', '<p>body</p>');
	$email->set('eml_message_template_html', 'blank_template');
	$email->set('eml_status', Email::EMAIL_CREATED);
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
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$sent) {
	$sent[strtolower((string)$to)] = $message->getHeaders();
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

$sent = array();
CampaignSender::send_email($make_campaign(null, $member));
check(count($sent) === 1 && !array_filter(reset($sent), function ($name) { return stripos($name, 'List-') === 0; }, ARRAY_FILTER_USE_KEY),
	'a campaign to no list carries neither header', json_encode($sent));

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

harness_finish();
