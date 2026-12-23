<?php
/** @joinery-test
 * name: thread_list_background
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/plugins/mailbox/assets/mailbox_reader.js, public_html/plugins/mailbox/assets/mailbox_fortress.js]
 */
/**
 * The list refresh the mail page makes when background work finishes is not
 * the person reading mail: thread_list asked with background reads under
 * VaultDeferredWork::withBackgroundWork(), so a long backlog never keeps the
 * unlock window open on its own. Only that refresh asks so.
 *
 * Run: php plugins/mailbox/tests/thread_list_background_test.php
 *
 * @version 1.1 - mail this device filed or moved refreshes the unread numbers with the list
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/thread_list_logic.php'));

section('A background refresh reads without counting as activity');

$src = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/logic/thread_list_logic.php'));
$wrap_at = strpos($src, 'return VaultDeferredWork::withBackgroundWork(function () use ($input) {');
$viewer_at = strpos($src, '$viewer = MailboxViewer::fromSession($session);');
check($wrap_at !== false && $viewer_at !== false && $wrap_at < $viewer_at,
	'asked with background, the list is built inside withBackgroundWork, before anything reads mail');

$user = make_user('thread_list_bg');
$session = SessionControl::get_instance();
$session->store_session_variables($user);
harness_defer(function () { $_SESSION = array(); });

foreach (array('1' => true, 'true' => true, '0' => false, 'false' => false, '' => false) as $value => $_) {
	$threw = null;
	try {
		$r = thread_list_logic(array('background' => $value));
	} catch (Throwable $e) {
		$threw = $e->getMessage();
		$r = null;
	}
	check($r !== null && $r->error === null, "background='$value' answers a list", (string)($threw ?? ($r->error ?? '')));
	check(!VaultUnlock::isActivitySuppressed(), "and leaves activity counting as it found it (background='$value')");
}

section('Only the refresh after background work asks as background');

$js = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/assets/mailbox_reader.js'));
check(substr_count($js, "background: '1'") === 2, 'the list load sends background on both its request paths, and nowhere else');
check(preg_match("/addEventListener\('joinery:vault-work-done'.*?listLoad\(true, true, true\)/s", $js) === 1,
	'the vault-work-done handler is what loads the list as background');
check(preg_match('/function refreshThreads\(\) \{ listLoad\(true, true\); \}/', $js) === 1,
	'a refresh the person causes is still activity');

section('Mail this device filed or moved brings the unread numbers with it');

check(strpos($js, 'function refreshMail() { refreshMailboxes(); refreshList(); }') !== false
	&& strpos($js, 'refreshMail: refreshMail') !== false, 'the reader offers one refresh of the list and the numbers');
$fortress_js = (string)file_get_contents(PathHelper::getIncludePath('plugins/mailbox/assets/mailbox_fortress.js'));
check(preg_match('/if \(stored && .{0,80}MailboxReader\.refreshMail\(\)/', $fortress_js) === 1, 'opening relay-sealed mail uses it');
check(preg_match('/if \(applied && .{0,80}MailboxReader\.refreshMail\(\)/', $fortress_js) === 1, 'a rule run over existing mail uses it');

harness_finish();
