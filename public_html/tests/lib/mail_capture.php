<?php
/**
 * What a piece of code mails, for a test that needs a link or a code out of it:
 * nothing is sent. A mailed code is only in the mail (Activation keeps its
 * digest), so this is the way to have one.
 *
 * @version 1.0
 */

/**
 * Run $do and return its mails, each array('to' => address, 'vars' => template
 * values, 'text' => plain body).
 */
function harness_captured_mail(callable $do): array {
	$settings = Globalvars::get_instance();
	$dry_run = $settings->get_setting('email_dry_run');
	$capture = EmailSender::$capture;
	$mails = array();
	EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mails) {
		$mails[] = array('to' => (string)$to, 'vars' => (array)$vars, 'text' => (string)$message->getTextBody());
		return true;
	};
	harness_set_setting_mem('email_dry_run', '0');
	try {
		$do();
	} finally {
		harness_set_setting_mem('email_dry_run', (string)$dry_run);
		EmailSender::$capture = $capture;
	}
	return $mails;
}
