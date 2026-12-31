<?php
/** @joinery-test
 * name: email_template_render
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Email template -> message rendering, offline (no mail sent).
 *
 * Locks the template processing path the whole email system depends on:
 * EmailMessage::fromTemplate() loads a named inner template (wrapped by the
 * seeded default outer + footer), substitutes *var* placeholders in the body,
 * extracts the template's subject, and derives a plain-text alternate from the
 * HTML. Then the fluent EmailMessage API composes recipients/from and lets a
 * caller override the subject.
 *
 * Uses throwaway templates it creates and deletes (registered for teardown), so
 * it never depends on a particular production template existing. It replaces the
 * subject/template coverage of the retired tests/email/suites framework, whose
 * assertions had gone stale (a removed CreateLegacyTemplate method, a
 * missing-subject "exception" the model never actually raised).
 *
 * @version 1.4 - braces and brackets that are only text; a template no email could be made of is refused when saved
 * @version 1.3 - a link written for a page ('/profile/...') arrives absolute on the site's address
 * @version 1.2 - a site with no name yet is named by its address
 * @version 1.1 - subjects and the outer template take placeholders; a soft-deleted
 *                template is not sent (spec email_template_defaults)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('data/email_templates_class.php'));
require_once(PathHelper::getIncludePath('includes/EmailTemplateRenderer.php'));
require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

/** Create a throwaway template (inner unless $type says otherwise) and register it for teardown. */
function tpl_fixture(string $subject_or_null, string $body, int $type = 2): string {
	$name = 'zz_rendertest_' . bin2hex(random_bytes(5));
	$t = new EmailTemplate(NULL);
	$t->set('emt_name', $name);
	$t->set('emt_type', $type);
	if ($subject_or_null !== '') { $t->set('emt_subject', $subject_or_null); }
	$t->set('emt_body', $body);
	$t->save();
	harness_register_row('emt_email_templates', 'emt_email_template_id', (int)$t->key);
	return $name;
}

// A template with a static subject and two body variables.
$tpl = tpl_fixture(
	'Ported Test Subject',
	'<h1>Hello *name*</h1><p>Your code is *act_code*.</p>'
);

section('template -> message: content + variable substitution');
$msg = EmailMessage::fromTemplate($tpl, ['name' => 'Ada', 'act_code' => 'CODE-XYZ']);
$html = (string)$msg->getHtmlBody();
$text = (string)$msg->getTextBody();
check($msg->getSubject() === 'Ported Test Subject', 'subject extracted from the template', 'got: ' . $msg->getSubject());
check($html !== '', 'HTML body is generated');
check(strpos($html, 'CODE-XYZ') !== false, 'body *var* substituted (act_code)', 'html had no CODE-XYZ');
check(strpos($html, 'Ada') !== false, 'body *var* substituted (name)');
check(strpos($html, '*act_code*') === false, 'no raw *var* placeholder survives in the body');
check($text !== '', 'plain-text alternate is derived from the HTML');
check(strpos($text, 'CODE-XYZ') !== false, 'text alternate carries the substituted value');

section('the text version says what the HTML says');
$both = tpl_fixture('Text version', '<style type="text/css">/* p, red */</style><!-- a note --><p>Fish &amp; chips&nbsp;for *name*,<br>today.</p>
<p><a class="b" href="*web_dir*/profile/billing?a=1&amp;b=2">Update Payment Method</a></p><p><a href="https://shop.example/x?utm=1">https://shop.example/x</a></p>
<a href="https://shop.example/logo"><img src="l.png"></a><ul><li>One</li><li>Two</li></ul>');
$web = LibraryFunctions::get_absolute_url('');
$want = "Fish & chips for O'Neil <o@x.example>,\ntoday.\n\nUpdate Payment Method (" . rtrim($web, '/') . "/profile/billing?a=1&b=2)\n\nhttps://shop.example/x\n\nhttps://shop.example/logo\nOne\nTwo";
$got = (string)EmailMessage::fromTemplate($both, ['name' => "O'Neil &lt;o@x.example&gt;"])->getTextBody();
check(strpos($got, $want) === 0, 'entities are characters, a link keeps its address, styles and comments are gone', json_encode($got));
$direct = (new EmailMessage())->html('<p>Q &amp; A: <a href="https://shop.example/q">read it</a></p>')->getTextBody();
check($direct === 'Q & A: read it (https://shop.example/q)', 'and so for a message given its HTML', json_encode($direct));
check(LibraryFunctions::htmlToText('<p><a href="https://example.com/buy"><img src="b.png" alt="Buy &amp; go"></a></p>') === 'Buy & go (https://example.com/buy)'
	&& LibraryFunctions::htmlToText('<a href="https://example.com/buy"><img src="b.png" alt=""></a>') === 'https://example.com/buy'
	&& LibraryFunctions::htmlToText('<a href="https://example.com/buy"><div><img src="b.png" alt="Shop now"></div></a>') === 'Shop now (https://example.com/buy)'
	&& LibraryFunctions::htmlToText('Hi<a href="https://example.com/x"></a>') === 'Hi', 'a link around a picture goes by its description, or its address alone');
$blocks = LibraryFunctions::htmlToText('Your order:<table><tr><td>Tea</td><td>$3</td></tr><tr><td><div><b>Cup</b></div></td><td>$9</td></tr></table>Thanks<ul><li>One</li></ul><div><div>Bye</div></div>');
check($blocks === "Your order:\nTea $3\nCup\n$9\n\nThanks\nOne\n\nBye", 'words beside a list, a box or a cell are not run together', json_encode($blocks));
$foreign = "Årsmöte\nhälsar Åsa. Всё хорошо: хлеб, чай ✅ à la carte… 中央";
check(LibraryFunctions::htmlToText('<p>' . $foreign . '</p>') === str_replace("\n", ' ', $foreign), 'letters of every language come through whole',
	json_encode(LibraryFunctions::htmlToText('<p>' . $foreign . '</p>'), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));

section('fluent compose: recipients, from, getters');
$msg->from('from@dev.example', 'From Name')->to('rcpt@dev.example', 'Recipient');
check($msg->getFrom() === 'from@dev.example', 'getFrom returns the sender address');
check($msg->getFromName() === 'From Name', 'getFromName returns the sender name');
$recips = $msg->getRecipients();
check(is_array($recips) && count($recips) === 1, 'getRecipients returns one recipient', 'count: ' . count($recips));
check(($recips[0]['email'] ?? '') === 'rcpt@dev.example', 'recipient address recorded');
check($msg->getSubject() !== null && $msg->getHtmlBody() !== null && $msg->getTextBody() !== null,
	'core getters never return null after composition');

section('subject override beats the template subject');
$msg2 = EmailMessage::fromTemplate($tpl, ['name' => 'Bo', 'act_code' => 'X']);
check($msg2->getSubject() === 'Ported Test Subject', 'starts with the template subject');
$msg2->subject('Explicit Override');
check($msg2->getSubject() === 'Explicit Override', 'subject() overrides the template subject');

section('a subjectless template renders content with an empty subject');
$tpl_nosub = tpl_fixture('', '<p>Body only, no subject *act_code*.</p>');
$msg3 = EmailMessage::fromTemplate($tpl_nosub, ['act_code' => 'NOSUB']);
check((string)$msg3->getHtmlBody() !== '', 'subjectless template still produces content');
check(strpos((string)$msg3->getHtmlBody(), 'NOSUB') !== false, 'its body variable is substituted');
check((string)$msg3->getSubject() === '', 'no subject is extracted (empty, not an error)', 'got: ' . var_export($msg3->getSubject(), true));

section('the subject takes placeholders');
$site_name = (string)Globalvars::get_instance()->get_setting('site_name');
$tpl_sub = tpl_fixture('Reset your *site_name* password, *name*', '<p>Body *act_code*.</p>');
$msg4 = EmailMessage::fromTemplate($tpl_sub, ['name' => 'Ada', 'act_code' => 'X']);
check($msg4->getSubject() === 'Reset your ' . $site_name . ' password, Ada', 'subject placeholders are substituted', 'got: ' . $msg4->getSubject());
$tpl_blank = tpl_fixture('*subject*', '<p>*body*</p>');
$msg5 = EmailMessage::fromTemplate($tpl_blank, ['subject' => 'Given Subject', 'body' => 'B']);
check($msg5->getSubject() === 'Given Subject', 'a *subject* subject renders the subject value');
$msg6 = EmailMessage::fromTemplate($tpl_blank, ['body' => 'B']);
check((string)$msg6->getSubject() === '', 'with no subject value it renders empty, not the literal placeholder', 'got: ' . var_export($msg6->getSubject(), true));

section('a site with no name yet is named by its address, not a blank');
// A blank setting in memory falls through to stg_settings, so the row is
// blanked too, inside a transaction that is rolled back.
$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
try {
	$db->exec("UPDATE stg_settings SET stg_value = '' WHERE stg_name = 'site_name'");
	harness_set_setting_mem('site_name', '');
	$host = (string)parse_url(LibraryFunctions::get_absolute_url(''), PHP_URL_HOST);
	$msg7 = EmailMessage::fromTemplate($tpl_sub, ['name' => 'Ada', 'act_code' => 'X']);
	check($host !== '' && $msg7->getSubject() === 'Reset your ' . $host . ' password, Ada', 'the subject names the site by its address', 'got: ' . $msg7->getSubject());
} finally {
	$db->rollBack();
	harness_set_setting_mem('site_name', $site_name);
}

section('the outer template takes placeholders around the body');
$outer = tpl_fixture('', '<html><head><title>*site_name*</title></head><body>*!**mail_body**!*</body></html>', EmailTemplate::TEMPLATE_TYPE_OUTER);
$renderer = new EmailTemplateRenderer($tpl, $outer);
$renderer->fill_template(['name' => 'Cy', 'act_code' => 'OUTER-OK']);
$outer_html = (string)$renderer->getHtml();
check(strpos($outer_html, '<title>' . $site_name . '</title>') !== false, 'the outer title names the site', substr($outer_html, 0, 200));
check(strpos($outer_html, 'OUTER-OK') !== false, 'the body still lands inside the outer template');

section('a soft-deleted template is not sent');
$tpl_gone = tpl_fixture('Gone', '<p>Retired</p>');
$gone = new MultiEmailTemplate(['email_template_name' => $tpl_gone]);
foreach ($gone as $g) {
	DbConnector::get_instance()->get_db_link()->prepare('UPDATE emt_email_templates SET emt_delete_time = NOW() WHERE emt_email_template_id = ?')->execute([(int)$g->key]);
}
$threw_gone = false;
try {
	EmailMessage::fromTemplate($tpl_gone, []);
} catch (\Throwable $e) {
	$threw_gone = true;
}
check($threw_gone, 'fromTemplate on a soft-deleted template throws, as for a missing one');

section('quickSend\'s HTML path keeps the body');
$quick = new EmailTemplateRenderer('blank_template', (string)Globalvars::get_instance()->get_setting('default_email_template'), 'blank_footer');
$quick_msg = $quick->createMessage(['subject' => 'Q', 'body' => '<p>QUICK-BODY</p>']);
check(strpos((string)$quick_msg->getHtmlBody(), 'QUICK-BODY') !== false, 'the blank inner template inside the default outer carries the body');

section('a page link in an email is made absolute');
$site = rtrim(LibraryFunctions::get_absolute_url(''), '/');
$link_tpl = tpl_fixture('Links', '<p><a href="/profile/server_manager">your sites</a> <a href="https://elsewhere.example/x">out</a> <a href="//cdn.example/y">cdn</a> *after*</p>');
$link_html = (string)EmailMessage::fromTemplate($link_tpl, ['after' => '<a href="/profile/server_manager/services">connected</a>'])->getHtmlBody();
check(strpos($link_html, 'href="' . $site . '/profile/server_manager"') !== false, 'a root-relative link in the template gets the site address', $link_html);
check(strpos($link_html, 'href="' . $site . '/profile/server_manager/services"') !== false, 'and one in a substituted value (a product\'s after-purchase message)');
check(strpos($link_html, 'href="https://elsewhere.example/x"') !== false, 'a full link is left alone');
check(strpos($link_html, 'href="//cdn.example/y"') !== false, 'a protocol-relative link is left alone');
check(strpos($link_html, 'href="/profile') === false, 'no root-relative link survives');

section('braces and brackets that hold no condition are text');
$sent = function (string $body, array $values = array()): string {
	$values += array('code' => 'CODE-9', 'on' => true, 'n' => 5);
	try {
		return (string)EmailMessage::fromTemplate(tpl_fixture('Text', $body), $values)->getHtmlBody();
	} catch (\Throwable $e) {
		return 'STOPPED: ' . $e->getMessage();
	}
};
foreach (array(
	'a CSS rule' => 'p {color:red}',
	'a CSS rule over lines' => "p {\n  color: red;\n  margin: 0;\n}",
	'a media rule' => '@media (max-width: 600px) { p > a {color:red} .b {width:100%} }',
	'a media rule written tight' => '@media screen {p > a {color:red}}',
	'an Outlook comment' => '<!--[if mso]><table><tr><td><![endif]-->',
	'a note in brackets' => '[see our site, it helps]',
	'words in braces' => '{your name here}',
) as $what => $text) {
	$html = $sent($text . '<p>*code*</p>');
	check(strpos($html, $text) !== false && strpos($html, 'CODE-9') !== false, $what . ' goes out as written', substr($html, 0, 200));
}
$html = $sent('p {color:red}{on}<b>YES</b>{end}{~on}<b>NO</b>{end}{n > 3}<b>MORE</b>{end}{n == "x:y"}<b>COLON</b>{end}*code*');
check(strpos($html, 'YES') !== false && strpos($html, 'MORE') !== false && !preg_match('/NO<|COLON|\{on|\{end/', $html), 'conditions beside a CSS rule still hold', $html);
$html = $sent('[count=5][count-=2]{count == 3}<b>THREE</b>{end}[more+=2]{more == 2}<b>TWO</b>{end}');
check(strpos($html, 'THREE') !== false && strpos($html, 'TWO') !== false, '[name-=2] takes away, and [name+=2] starts from nothing', $html);

section('what would stop every email made of a template is refused when it is saved');
$never = array(
	'a name with no end' => 'Dear {name}, *code*',
	'a condition left open' => '<p>Hi</p>{~on}<p>*code*</p>',
	'a loop left open' => '{loop items as item}<p>*item*</p>',
	'an end too many' => '<p>*code*</p>{end}',
);
foreach ($never as $what => $body) {
	$said = '';
	try {
		tpl_fixture('Refused', $body);
	} catch (EmailTemplateException $e) {
		$said = $e->getMessage();
	}
	check($said !== '' && strpos($said, '{end}') !== false, $what . ', and the reason names what is missing', $said);
}
$render = new ReflectionMethod('EmailTemplateRenderer', '_render_string');
$blank = new EmailTemplateRenderer('blank_template');
$agree = true;
foreach ($never + array('p {color:red}', '{on}x{end}', '{loop items as item}{on}*item*{end}{end}', '/** {on} **/ x', '{a}{b}x{end}{end}', '{a}{end}{end}') as $body) {
	try {
		$render->invoke($blank, $body, array('on' => true, 'items' => array('i'), 'a' => 1, 'b' => 1));
		$goes = true;
	} catch (EmailTemplateError $e) {
		$goes = false;
	}
	if ($goes !== (EmailTemplateRenderer::fault_in($body) === null)) {
		$agree = $body;
	}
}
check($agree === true, 'the rule refuses exactly what the mailer stops on', (string)$agree);
$outer = tpl_fixture('Outer', '<style>p {color:red} {x}</style>*!**mail_body**!*', EmailTemplate::TEMPLATE_TYPE_OUTER);
check($outer !== '', 'an outer template has no conditions: any braces are saved');
$old = (new MultiEmailTemplate(array('email_template_name' => tpl_fixture('Old', '<p>Hi</p>'))))->first();
DbConnector::get_instance()->get_db_link()->prepare('UPDATE emt_email_templates SET emt_body = ? WHERE emt_email_template_id = ?')->execute(array('Dear {name}', $old->key));
$old->load();
$old->set('emt_subject', 'New subject');
$old->save();
check((new EmailTemplate($old->key, TRUE))->get('emt_subject') === 'New subject', 'one stored before the rule still takes a new subject');

section('the edit page says why, and keeps what was written');
require_once(__DIR__ . '/../lib/page.php');
$edited = (new MultiEmailTemplate(array('email_template_name' => tpl_fixture('Edited', '<p>Before</p>'))))->first();
$as = array('user' => (int)make_user('TplEditor', 10)->key, 'level' => 10);
$form = array('edit_primary_key_value' => (string)$edited->key, 'emt_name' => $edited->get('emt_name'), 'emt_subject' => 'Edited', 'emt_type' => '2');
list($page, , $errors) = harness_page_in_child('adm/admin_email_template_edit.php', $as + array('post' => $form + array('emt_body' => '<p>After, dear {name}</p>')));
check(strpos($page, 'Not saved.') !== false && strpos($page, '{name} has no {end}') !== false, 'the page says it was not saved and why', substr($errors, -300));
check(strpos($page, 'After, dear {name}') !== false, 'with the text still in the form');
check((new EmailTemplate($edited->key, TRUE))->get('emt_body') === '<p>Before</p>', 'and the template as it was');
harness_page_in_child('adm/admin_email_template_edit.php', $as + array('post' => $form + array('emt_body' => '<p>After, dear *name*</p>')));
check((new EmailTemplate($edited->key, TRUE))->get('emt_body') === '<p>After, dear *name*</p>', 'put right, it is saved');

section('a missing template fails loudly');
$threw = false;
try {
	EmailMessage::fromTemplate('zz_does_not_exist_' . bin2hex(random_bytes(4)), []);
} catch (\Throwable $e) {
	$threw = true;
}
check($threw, 'fromTemplate on an unknown template throws (fail-loud, not a silent empty send)');

harness_finish();
