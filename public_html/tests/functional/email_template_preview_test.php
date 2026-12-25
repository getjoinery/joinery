<?php
/** @joinery-test
 * name: email_template_preview
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The preview of an email template shows the template and lets nothing in it
 * act in the admin's session: the answer carries a policy that gives it an
 * origin of its own and runs no script, also when it is opened by itself, and
 * the page that frames it says the same.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/http.php');
harness_boot();
harness_http_boot($argv);

$suffix = strtoupper(LibraryFunctions::random_string(6));
$body = '<p>Hello ' . $suffix . '</p><script>parent.document.title = "' . $suffix . '";</script>';

$template = new EmailTemplate(NULL);
$template->set('emt_name', harness_fixture_name('preview ' . $suffix));
$template->set('emt_type', 2);
$template->set('emt_body', $body);
$template->save();
harness_register_model('EmailTemplate', (int)$template->key);

$admin = make_user('Prev' . $suffix, 10);
$jar = harness_jar_new('preview');
check(harness_web_login($jar, $admin->get('usr_email'), 'TestPassword_Prev' . $suffix) !== null, 'an admin signs in');

section('the preview opened by itself');

$page = harness_request('GET', '/admin/admin_email_template_preview?emt_email_template_id=' . $template->key, array('jar' => $jar, 'accept' => null));
$policy = implode(' ', preg_replace('/^[^:]*:/', '', preg_grep('/^Content-Security-Policy:/i', $page['headers'])));
check($page['status'] === 200 && $page['body'] === $body, 'it shows the template as it was written', $page['status'] . ' ' . substr((string)$page['body'], 0, 120));
check((bool)preg_match('/(^|;)\s*sandbox\s*(;|$)/', $policy), 'in an origin of its own, with no script allowed', $policy ?: 'no policy');
check(strpos($policy, "default-src 'none'") !== false && strpos($policy, 'script-src') === false, 'and nothing it names is fetched but pictures, styles and fonts', $policy ?: 'no policy');

section('the page that frames it');

$page = harness_request('GET', '/admin/admin_email_template?emt_email_template_id=' . $template->key, array('jar' => $jar, 'accept' => null));
check((bool)preg_match('/<iframe[^>]*admin_email_template_preview[^>]*>/', (string)$page['body'], $frame), 'it frames the preview', (string)$page['status']);
check(strpos($frame[0] ?? '', 'sandbox=""') !== false, 'the frame allows nothing', $frame[0] ?? '');

harness_finish();
