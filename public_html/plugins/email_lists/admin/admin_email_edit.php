<?php
/** @joinery-admin class=personal */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/email_lists/admin/logic/admin_email_edit_logic.php'));

$page_vars = process_logic(admin_email_edit_logic(array_merge($_GET, $_POST)));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'emails-list',
	'breadcrumbs' => array(
		'Emails'=>'/plugins/email_lists/admin/admin_emails',
		'New Email' => '',
	),
	'session' => $session,
)
);

$pageoptions['title'] = "New Email";
$page->begin_box($pageoptions);

// On included email the campaign can be written and tested, not sent: say so first.
echo CampaignRules::banner();

// Editing an existing email
$formwriter = $page->getFormWriter('form1', [
	'model' => $email,
	'edit_primary_key_value' => $email->key
]);

$formwriter->begin_form();

$formwriter->textinput('eml_description', 'Description', [
	'validation' => ['required' => true, 'minlength' => 10]
]);
$formwriter->textinput('eml_subject', 'Subject', [
	'validation' => ['required' => true, 'minlength' => 10]
]);

$optionvals = $mailing_lists->get_dropdown_array();
$optionvals[''] = 'Custom';
$formwriter->dropinput("eml_mlt_mailing_list_id", "Mailing list or custom list", [
	'options' => $optionvals,
	'visibility_rules' => [
		'' => ['show' => ['service_notice']],
		'default' => ['hide' => ['service_notice']],
	],
]);

// A mailing list's subscribers can always leave, so this is for a custom list only.
$formwriter->checkboxinput('service_notice', 'Service notice: send to everyone, with no unsubscribe button', [
	'checked' => $email->is_service_notice(),
	'helptext' => 'For something people need to know, such as a changed venue. It also goes to people who opted out of your announcements.',
]);

$formwriter->textinput('eml_preview_text', 'Preview text');

$optionvals = array($defaultemail=>$defaultemail);
$formwriter->dropinput("eml_from_address", "From Address", [
	'options' => $optionvals
]);

$optionvals = array($defaultemailname=>$defaultemailname);
$formwriter->dropinput("eml_from_name", "From Name", [
	'options' => $optionvals
]);

$optionvals = array("blank_template"=>"Blank HTML Template", "newsletter-1"=>"Standard HTML Template");
$formwriter->dropinput("eml_message_template_html", "Template", [
	'options' => $optionvals
]);

$formwriter->textbox('eml_message_html', 'Email Body', [
	'htmlmode' => 'yes'
]);

$formwriter->submitbutton('btn_submit', 'Submit');
$formwriter->end_form();

$page->end_box();

$page->admin_footer();

?>
