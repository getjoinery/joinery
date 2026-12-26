<?php
/** @joinery-test
 * name: campaign_templates
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The campaign templates belong to the plugin (spec email_lists_plugin).
 *
 * What is pinned here:
 *  - core's template list ships neither newsletter-1 nor a footer that speaks
 *    of mailing lists;
 *  - with the plugin on, campaigns go out with mailing_list_footer, and a
 *    campaign to a list carries the list's unsubscribe link, even where the
 *    site has deleted that row (the plugin's own text stands in);
 *  - a campaign whose template was deleted or renamed after it was queued
 *    stays queued with the reason on it, and the others go out;
 *  - el_002 adds the two templates where a site has none: the campaign footer
 *    is the site's own default_footer when that still carries the list block
 *    (an edited one included), the plugin's file otherwise; a row a site has
 *    is never changed.
 *
 * The migration runs inside a transaction that is rolled back.
 *
 * Run: php tests/run.php db --filter=campaign_templates
 *
 * @version 1.1 - a campaign whose template is gone
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/mail_capture.php'));
require_once(PathHelper::getIncludePath('plugins/email_lists/tasks/SendCampaigns.php'));

section('Core ships no list template');
$core_names = array_column(EmailTemplateDefaults::all(), 'name');
check(!in_array('newsletter-1', $core_names, true) && !in_array('mailing_list_footer', $core_names, true),
	'email_templates.json lists neither newsletter-1 nor mailing_list_footer');
$core_footer = EmailTemplateDefaults::get('default_footer');
check($core_footer && stripos($core_footer['body'], 'mailing_list') === false, 'core\'s default_footer says nothing of mailing lists');

if (!PluginHelper::isPluginActive('email_lists')) {
	section('Campaign footer');
	harness_skip('email_lists active', 'plugin inactive on this deployment');
	harness_finish();
	return;
}

section('Campaigns go out with the plugin\'s footer');
check(CampaignSender::footer() === 'mailing_list_footer', 'the campaign footer is mailing_list_footer');
$member = make_user('CampaignFooter');
$html = EmailMessage::fromTemplate('blank_template', array(
	'subject' => 'x', 'body' => '<p>x</p>', 'mailing_list_id' => 987654, 'mailing_list_string' => 'Footer List',
	'recipient' => $member->export_as_array(),
), CampaignSender::footer())->getHtmlBody();
check(strpos($html, 'contact_preferences?mailing_list_id=987654') !== false && strpos($html, 'Footer List') !== false,
	'a campaign to a list carries its unsubscribe link');

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
try {
	$db->exec("UPDATE emt_email_templates SET emt_delete_time = now() WHERE emt_name = 'mailing_list_footer'");
	$footer = CampaignSender::footer();
	$html = EmailMessage::fromTemplate('blank_template', array(
		'subject' => 'x', 'body' => '<p>x</p>', 'mailing_list_id' => 987654, 'mailing_list_string' => 'Footer List',
		'recipient' => $member->export_as_array(),
	), $footer)->getHtmlBody();
	check(is_array($footer) && strpos($html, 'contact_preferences?mailing_list_id=987654') !== false,
		'with the site\'s footer deleted, a campaign to a list still carries its unsubscribe link');
} finally {
	$db->rollBack();
}

section('A campaign whose template is gone holds up nobody else');
harness_set_setting_mem('email_service', 'smtp');
$db = DbConnector::get_instance()->get_db_link();
if ((int)$db->query('SELECT count(*) FROM eml_emails WHERE eml_status = ' . Email::EMAIL_QUEUED)->fetchColumn() > 0) {
	harness_skip('a send pass goes on past it', 'other queued campaigns exist on this box, which a send pass would touch');
} else {
	$run = bin2hex(random_bytes(3));
	$list = new MailingList(NULL);
	$list->set('mlt_name', harness_fixture_name('Gone template ' . $run));
	$list->set('mlt_link', 'harnesstest-gone-template-' . $run);
	$list->set('mlt_is_active', true);
	$list->set('mlt_visibility', MailingList::VISIBILITY_PUBLIC);
	$list->save();
	$list->load();
	harness_register_row('mlt_mailing_lists', 'mlt_mailing_list_id', $list->key);
	$list->add_registrant($member->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
	$queue = function (string $what, string $template) use ($list, $run): Email {
		$email = CampaignSender::queue_to_list((int)$list->key, harness_fixture_name($what . ' ' . $run), '<p>' . $what . '</p>', $template);
		harness_register_model('Email', $email->key);
		return $email;
	};
	$gone = 'harnesstest-gone-' . $run;
	// One on either side of it, whichever way the pass goes through them.
	$before = $queue('Before', 'blank_template');
	$broken = $queue('Broken', $gone);
	$after = $queue('After', 'blank_template');
	$db->prepare("UPDATE eml_emails SET eml_scheduled_time = now() - interval '1 hour' WHERE eml_email_id IN (?, ?, ?)")
		->execute(array($before->key, $broken->key, $after->key));
	$result = null;
	$threw = '';
	$mails = harness_captured_mail(function () use (&$result, &$threw) {
		try {
			$result = (new SendCampaigns())->run(array());
		} catch (\Throwable $e) {
			$threw = $e->getMessage();
		}
	});
	$state = function (Email $email): int { return (int)(new Email($email->key, TRUE))->get('eml_status'); };
	$texts = implode(' | ', array_column($mails, 'text'));
	check($state($before) === Email::EMAIL_SENT && $state($after) === Email::EMAIL_SENT && strpos($texts, 'Before') !== false && strpos($texts, 'After') !== false, 'the others go out', $threw . ' ' . $texts);
	$held = new Email($broken->key, TRUE);
	check($state($broken) === Email::EMAIL_QUEUED && strpos((string)$held->get('eml_held_reason'), $gone) !== false, 'it stays queued, and its page can say why', (string)$held->get('eml_held_reason'));
	check(($result['status'] ?? '') === 'error' && strpos((string)($result['message'] ?? ''), (string)$held->get('eml_subject')) !== false, 'and the task reports it by name', json_encode($result) . ' ' . $threw);

	$template = new EmailTemplate(NULL);
	$template->set('emt_name', $gone);
	$template->set('emt_type', EmailTemplate::TEMPLATE_TYPE_INNER);
	$template->set('emt_subject', '*subject*');
	$template->set('emt_body', '<p>*!body*</p>');
	$template->save();
	$template->load();
	harness_register_row('emt_email_templates', 'emt_email_template_id', (int)$template->key);
	$mails = harness_captured_mail(function () use (&$result) { $result = (new SendCampaigns())->run(array()); });
	$held = new Email($broken->key, TRUE);
	check($state($broken) === Email::EMAIL_SENT && !$held->get('eml_held_reason') && strpos(implode(' | ', array_column($mails, 'text')), 'Broken') !== false
		&& strpos((string)$result['message'], (string)$held->get('eml_subject')) === false, 'with the template back it goes out on the next run', json_encode($result));
}

section('el_002 adds the templates a site does not have');
$db = DbConnector::get_instance()->get_db_link();
$up = null;
foreach (require(PathHelper::getIncludePath('plugins/email_lists/migrations/migrations.php')) as $m) {
	if ($m['id'] === 'el_002_campaign_templates') {
		$up = $m['up'];
	}
}
check(is_callable($up), 'el_002 is declared');
$body_of = function (string $name) use ($db) {
	$q = $db->prepare('SELECT emt_body FROM emt_email_templates WHERE emt_name = ? LIMIT 1');
	$q->execute(array($name));
	return $q->fetchColumn();
};
$plugin_footer = rtrim(file_get_contents(PathHelper::getIncludePath('plugins/email_lists/email_templates/mailing_list_footer.html')), "\n");
$set_default_footer = $db->prepare("UPDATE emt_email_templates SET emt_body = ? WHERE emt_name = 'default_footer'");

$db->beginTransaction();
try {
	$db->exec("DELETE FROM emt_email_templates WHERE emt_name IN ('newsletter-1', 'mailing_list_footer')");
	$edited = "<small>{mailing_list_id}Leave *mailing_list_string* here.{end mailing_list_id} Our own words.</small>";
	$set_default_footer->execute(array($edited));
	$up(DbConnector::get_instance());
	check($body_of('mailing_list_footer') === $edited, 'an edited default_footer with the list block becomes the campaign footer');
	check(is_string($body_of('newsletter-1')) && $body_of('newsletter-1') !== '', 'newsletter-1 is added');

	$db->exec("DELETE FROM emt_email_templates WHERE emt_name = 'mailing_list_footer'");
	$set_default_footer->execute(array($core_footer['body']));
	$up(DbConnector::get_instance());
	check($body_of('mailing_list_footer') === $plugin_footer, 'without the list block it is the plugin\'s file');

	$db->exec("UPDATE emt_email_templates SET emt_body = 'kept' WHERE emt_name IN ('newsletter-1', 'mailing_list_footer')");
	$up(DbConnector::get_instance());
	check($body_of('newsletter-1') === 'kept' && $body_of('mailing_list_footer') === 'kept', 'a row a site has is never changed');
} finally {
	$db->rollBack();
}

harness_finish();
