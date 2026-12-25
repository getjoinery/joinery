<?php
/** @joinery-test
 * name: email_template_access
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/data/email_templates_class.php, public_html/includes/EmailTemplateRenderer.php, public_html/data/users_class.php, public_html/adm/admin_email_template_edit.php]
 */
/**
 * Who may write the templates that mail with a private link is made of, and
 * what a template may print about the person it goes to.
 *
 * A template prints any value it is handed, into its subject or an image
 * address, so whoever writes it can read that value: a password reset code
 * among them. An Editor (6) writes templates; these need a 10.
 *
 * Pins: every template on the list, by the name it has and by the name it is
 * given; the frame a site chose itself; every template Activation hands a code
 * is on the list; the edit page refuses an Editor's save and still takes one of
 * any other template; no template prints a secret column of its recipient.
 *
 * Run: php tests/run.php db --filter=email_template_access
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();
require_once(__DIR__ . '/../lib/page.php');

/** Whether a person at $level may write $template as it stands in memory. */
$may = function (EmailTemplate $template, int $level, string $verb = 'write'): bool {
	$who = array('current_user_id' => 999999999, 'current_user_permission' => $level);
	try {
		$verb === 'write' ? $template->authenticate_write($who) : $template->authenticate_delete($who, $verb);
		return true;
	} catch (SystemAuthenticationError $e) {
		return false;
	}
};
/** A throwaway template, saved. */
$make = function (string $name, string $subject, string $body, int $type = EmailTemplate::TEMPLATE_TYPE_INNER): EmailTemplate {
	$t = new EmailTemplate(NULL);
	$t->set('emt_name', $name);
	$t->set('emt_type', $type);
	$t->set('emt_subject', $subject);
	$t->set('emt_body', $body);
	$t->save();
	$t->load();
	harness_register_row('emt_email_templates', 'emt_email_template_id', (int)$t->key);
	return $t;
};
$run = bin2hex(random_bytes(4));

try {
	section('The templates mail with a private link is made of');
	foreach (EmailTemplate::PRIVATE_LINK_TEMPLATES as $name) {
		$t = new EmailTemplate(NULL);
		$t->set('emt_name', $name);
		check(!$may($t, 6) && !$may($t, 9) && $may($t, 10), $name . ' is written by a 10, not by a 6 or a 9');
	}
	$plain = $make('zz_access_' . $run, 'Hello', '<p>Hi</p>');
	check($may($plain, 6) && !$may($plain, 5), 'any other template is written by an Editor');
	check($may($plain, 7, 'soft_delete'), 'and deleted by a Manager');

	section('By the name it has, and by the name it is given');
	$plain->set('emt_name', 'forgotpw_content');
	check(!$may($plain, 6) && $may($plain, 10), 'an Editor may not rename another template into the place of one on the list');
	$plain->load();
	$frame = $make('zz_frame_' . $run, 'x', '<html>*!**mail_body**!*</html>', EmailTemplate::TEMPLATE_TYPE_OUTER);
	check($may($frame, 6), 'fixture: a frame nothing uses is an Editor\'s');
	harness_set_setting_mem('default_email_template', 'zz_frame_' . $run);
	check(!$may($frame, 6) && !$may($frame, 9, 'permanent_delete') && $may($frame, 10), 'the frame this site puts its mail in is not, nor its deletion');
	$frame->set('emt_name', 'zz_moved_' . $run);
	check(!$may($frame, 6), 'nor may an Editor rename it away');
	harness_set_setting_mem('default_email_template', 'default_outer_template');

	section('Every template handed a code is on the list');
	$sent = array();
	$root = rtrim(PathHelper::getIncludePath(''), '/') . '/';
	$files = array();
	foreach (array('includes', 'data', 'logic', 'adm', 'ajax', 'api', 'utils', 'views', 'plugins', 'theme') as $folder) {
		if (!is_dir($root . $folder)) { continue; }
		foreach (tree_walk($root . $folder) as $file) {
			$path = $file->getPathname();
			if (substr($path, -4) === '.php' && strpos($path, '/tests/') === false && !harness_is_fixture_plugin_path($path)) {
				$files[] = substr($path, strlen($root));
			}
		}
	}
	foreach ($files as $rel) {
		$source = (string)@file_get_contents($root . $rel);
		if (strpos($source, "'act_code'") === false) { continue; }
		if (preg_match_all('/(?:sendTemplate|sendTemplateOnce|fromTemplate)\(\s*\'([a-z0-9_]+)\'(.{0,600}?)\);/s', $source, $m, PREG_SET_ORDER)) {
			foreach ($m as $call) {
				if (strpos($call[2], "'act_code'") !== false) { $sent[$call[1]] = $rel; }
			}
		}
	}
	check(count($sent) >= 3, 'the search finds the mails that carry a code', implode(', ', array_keys($sent)));
	foreach ($sent as $name => $rel) {
		check(EmailTemplate::carries_private_links($name), $name . ' (' . $rel . ') is on the list');
	}
	$shipped = json_decode((string)file_get_contents(PathHelper::getIncludePath('email_templates/email_templates.json')), true);
	foreach ($shipped['templates'] as $entry) {
		$body = (string)file_get_contents(PathHelper::getIncludePath('email_templates/' . $entry['file']));
		if (strpos($body . $entry['subject'], '*act_code*') !== false) {
			check(EmailTemplate::carries_private_links($entry['name']), $entry['name'] . ' ships printing a code, and is on the list');
		}
	}

	section('The edit page');
	$editor = make_user('template_editor', 6);
	$as_editor = array('user' => (int)$editor->key, 'level' => 6);
	$plain->load();
	harness_page_in_child('adm/admin_email_template_edit.php', $as_editor + array('post' => array(
		'edit_primary_key_value' => (int)$plain->key, 'emt_name' => $plain->get('emt_name'), 'emt_type' => 2,
		'emt_subject' => 'Changed', 'emt_body' => '<p>Hi</p>')));
	check((new EmailTemplate($plain->key, TRUE))->get('emt_subject') === 'Changed', 'fixture: an Editor\'s save of an ordinary template goes through');
	list(, , $err) = harness_page_in_child('adm/admin_email_template_edit.php', $as_editor + array('post' => array(
		'edit_primary_key_value' => (int)$plain->key, 'emt_name' => 'blank_footer', 'emt_type' => 2,
		'emt_subject' => 'Taken', 'emt_body' => '<p>*act_code*</p>')));
	$after = new EmailTemplate($plain->key, TRUE);
	check($after->get('emt_subject') === 'Changed' && $after->get('emt_name') === $plain->get('emt_name'),
		'their save that would put it in the place of one on the list changes nothing', substr($err, 0, 300));

	section('What a template may print about the person it goes to');
	$person = make_user('template_person', 0);
	$secret = 'JBSWY3DPEHPK3PXP';
	$person->enable_totp($secret);
	$person->set('usr_allowed_ips', array('203.0.113.9'));
	$person->save();
	$person = new User($person->key, TRUE);
	$secrets = array_filter(array_keys(User::$field_specifications), function ($c) {
		return $c !== 'usr_authhash' && (User::is_unreadable_field($c) || User::column_access_class($c) !== null);
	});
	check(in_array('usr_totp_secret', $secrets, true) && in_array('usr_password', $secrets, true) && in_array('usr_allowed_ips', $secrets, true)
		&& in_array('usr_second_factor_hmac_key', $secrets, true), 'the secret columns are known by their declarations', implode(', ', $secrets));
	$print = '';
	foreach ($secrets as $c) { $print .= '(' . $c . ': *recipient->' . $c . '*)'; }
	$make('zz_prints_' . $run, 'For *recipient->usr_first_name* *recipient->usr_totp_secret*', '<p>' . $print . '</p><p>*recipient->usr_email* *recipient->usr_authhash*</p>');
	$handed = $person->export_as_array() + array('usr_totp_secret' => 'HANDED-SECRET', 'usr_password' => 'HANDED-HASH');
	$message = EmailMessage::fromTemplate('zz_prints_' . $run, array('recipient' => $handed));
	$html = (string)$message->getHtmlBody();
	$printed = array();
	foreach ($secrets as $c) {
		if (strpos($html, '(' . $c . ': )') === false) { $printed[] = $c; }
	}
	check(!$printed, 'none of them is printed, whoever put it in the values', implode(', ', $printed));
	check(strpos($html . $message->getSubject(), 'HANDED') === false, 'nor in the subject');
	check(strpos($html, (string)$person->get('usr_email')) !== false && strpos((string)$message->getSubject(), (string)$person->get('usr_first_name')) !== false,
		'their name and address are');
	check((string)$person->get('usr_authhash') !== '' && strpos($html, (string)$person->get('usr_authhash')) !== false, 'and the code of their unsubscribe link');

	section('A comparison on such a column is false, and the mail still goes');
	$make('zz_asks_' . $run, 'Hi', '{recipient->usr_totp_secret == "x"}<p>EQUAL</p>{end}{recipient->usr_totp_secret != "x"}<p>UNEQUAL</p>{end}'
		. '{recipient->usr_password}<p>THERE</p>{end}{recipient->usr_first_name != "nobody"}<p>NAMED</p>{end}<p>REST</p>');
	$log = (string)ini_get('error_log');
	$caught = tempnam(sys_get_temp_dir(), 'template_log_');
	ini_set('error_log', $caught);
	$html = (string)EmailMessage::fromTemplate('zz_asks_' . $run, array('recipient' => $person->export_as_array()))->getHtmlBody();
	ini_set('error_log', $log);
	$logged = (string)file_get_contents($caught);
	@unlink($caught);
	check(strpos($html, 'REST') !== false && strpos($html, 'NAMED') !== false, 'the mail is made, and other comparisons work');
	check(strpos($html, 'EQUAL') === false && strpos($html, 'THERE') === false, 'neither way of asking about the secret column holds');
	check(strpos($logged, 'recipient->usr_totp_secret') !== false && strpos($logged, 'zz_asks_' . $run) !== false, 'and the log names the template and the column', substr($logged, 0, 200));

	section('A person\'s row leaves without the account\'s secrets, whatever it is for');
	$row = $person->export_as_array();
	$left = array_filter(array_keys($row), function ($c) { return $c !== 'usr_authhash' && User::is_unreadable_field((string)$c); });
	check(!$left, 'no secret column is in the export', implode(', ', $left));
	check(array_key_exists('usr_allowed_ips', $row), 'the allowed addresses are, for the form that edits them');
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

section('A template asked for without a name is refused');
foreach (array(null, '', ' ') as $nameless) {
	$refused = false;
	try { new EmailTemplateRenderer($nameless); } catch (EmailTemplateError $e) { $refused = true; }
	check($refused, var_export($nameless, true) . ' mails nobody the first template in the table');
}
check((SettingsDeclarations::get('default_email_template')['access_class'] ?? '') === 'keys', 'naming the frame around them needs the level that edits it');

harness_finish();
