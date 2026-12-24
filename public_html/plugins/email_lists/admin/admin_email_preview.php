<?php
/** @joinery-admin class=content */
/**
 * admin_email_preview — raw HTML preview of an email, for the iframe preview on
 * the email admin pages. Document load (not a JSON action): echoes the email
 * body with no admin chrome. Query param: eml_email_id.
 */

require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));
require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

header('Content-type: text/html');

$session = SessionControl::get_instance();

$email = new Email($_GET['eml_email_id'] ?? null, TRUE);
$email->assert_found();

if ($email->get('eml_status') == Email::EMAIL_SENT) {
	echo $email->get('eml_message_html');
} else {
	echo CampaignSender::preview($email, new User($session->get_user_id(), TRUE));
}
?>
