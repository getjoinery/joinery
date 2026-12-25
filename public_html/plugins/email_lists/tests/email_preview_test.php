<?php
/** @joinery-test
 * name: email_preview
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What a campaign holds is shown in the admin area and lets nothing in it act
 * there: the preview answers under a policy that runs no script, waiting or
 * sent, and the sent-mail page shows the message in a frame that allows
 * nothing. The preview needs the level the campaign's own page needs.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
harness_http_boot($argv);

$suffix = strtoupper(LibraryFunctions::random_string(6));
$script = '<script>parent.document.title = "' . $suffix . '";</script>';

function epv_campaign(string $label, int $status): Email {
	global $suffix, $script;
	$email = new Email(NULL);
	$email->set('eml_subject', harness_fixture_name($label . ' <i>' . $suffix . '</i>'));
	$email->set('eml_message_html', '<p>Hello ' . $suffix . '</p>' . $script);
	$email->set('eml_message_plain', 'Hello');
	$email->set('eml_message_template_html', 'blank_template');
	$email->set('eml_status', $status);
	$email->save();
	$email->load();
	harness_register_model('Email', (int)$email->key);
	return $email;
}

$open = function (string $jar, string $page, Email $email): array {
	$r = harness_request('GET', '/plugins/email_lists/admin/' . $page . '?eml_email_id=' . $email->key, array('jar' => $jar, 'accept' => null));
	return array($r['status'], (string)$r['body'], implode(' ', preg_replace('/^[^:]*:/', '', preg_grep('/^Content-Security-Policy:/i', $r['headers']))));
};

$jars = array();
foreach (array('content' => 5, 'personal' => 6) as $class => $level) {
	$user = make_user('Epv' . $level . $suffix, $level);
	$jars[$class] = harness_jar_new('epv' . $level);
	check(harness_web_login($jars[$class], $user->get('usr_email'), 'TestPassword_Epv' . $level . $suffix) !== null, "a level $level user signs in");
}

$sent = epv_campaign('sent', Email::EMAIL_SENT);
$draft = epv_campaign('draft', Email::EMAIL_CREATED);

foreach (array('a sent campaign' => $sent, 'one still being written' => $draft) as $what => $email) {
	section('the preview of ' . $what);
	list($status, $body, $policy) = $open($jars['personal'], 'admin_email_preview', $email);
	check($status === 200 && strpos($body, 'Hello ' . $suffix) !== false, 'it shows the message', $status . ' ' . substr($body, 0, 120));
	check((bool)preg_match('/(^|;)\s*sandbox\s*(;|$)/', $policy) && strpos($policy, 'script-src') === false, 'and runs nothing in it', $policy ?: 'no policy');
	list($status, $body) = $open($jars['content'], 'admin_email_preview', $email);
	check($status === 401 && strpos($body, 'Hello ' . $suffix) === false, 'below the level of the campaign page it is refused', (string)$status);
	list(, $body) = $open($jars['personal'], 'admin_email', $email);
	check((bool)preg_match('/<iframe[^>]*admin_email_preview[^>]*>/', $body, $frame) && strpos($frame[0], 'sandbox=""') !== false, 'the campaign page frames it with nothing allowed', $frame[0] ?? 'no frame');
}

section('the sent-mail page');

list($status, $body) = $open($jars['personal'], 'admin_email_view', $sent);
check($status === 200 && strpos($body, $script) === false, 'the message\'s script is not in the page', (string)$status);
check((bool)preg_match('/<iframe[^>]*srcdoc="[^"]*Hello ' . $suffix . '[^"]*"[^>]*>/', $body, $frame) && strpos($frame[0], 'sandbox=""') !== false, 'the message is in a frame that allows nothing');
check(strpos($body, '<i>' . $suffix) === false && strpos($body, '&lt;i&gt;' . $suffix) !== false, 'and the subject is text');

harness_finish();
