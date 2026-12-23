<?php
/** @joinery-test
 * name: recovery_readiness_limit
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/adm/logic/admin_recovery_readiness_logic.php, public_html/adm/admin_recovery_readiness.php]
 */
/**
 * The Recovery Readiness page after ten failed checks from one address: the
 * next one is refused, and the page still opens and says so.
 *
 * What a check itself does is recovery_readiness_test.php's.
 *
 * Run: php tests/account_security/recovery_readiness_limit_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();

$address = '192.0.2.78';
$_SERVER['REMOTE_ADDR'] = $address;
harness_defer(function () use ($address) {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM rql_request_logs WHERE rql_ip_address = ?')->execute(array($address));
});

$admin = make_user('ReadinessLimit' . bin2hex(random_bytes(3)), 10);
$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$post = array('action' => 'no_such_action');
$ask = function () use ($post) {
	$_SESSION['saved_messages'] = array();
	return harness_call_logic('adm/logic/admin_recovery_readiness_logic.php', 'admin_recovery_readiness_logic', $post);
};

section('Ten failed checks, then one more');
for ($i = 1; $i <= 10; $i++) { $last = $ask(); }
check($last->error === 'Unknown action.' && isset($last->data['items']), 'the tenth is still answered', (string)$last->error);
$result = $ask();
$said = SessionControl::get_instance()->get_messages('/admin/admin_recovery_readiness');
check($result->error === null && $result->redirect === '/admin/admin_recovery_readiness', 'the next goes back to the page', $result->error . ' ' . $result->redirect);
check(count($said) === 1 && strpos($said[0]->message, 'Wait 15 minutes') !== false, 'which says how long to wait', json_encode($said));

list($html, $status, $errors) = harness_page_in_child('adm/admin_recovery_readiness.php', array(
	'uri' => '/admin/admin_recovery_readiness', 'post' => $post, 'user' => (int)$admin->key, 'level' => 10, 'server' => array('REMOTE_ADDR' => $address)));
check($status === 302 && stripos($errors, 'Fatal') === false, 'the page itself does not fail', $status . ' ' . substr($errors, 0, 300));

unset($_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['loggedin'], $_SESSION['saved_messages']);
harness_finish();
