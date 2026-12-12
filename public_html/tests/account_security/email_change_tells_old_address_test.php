<?php
/** @joinery-test
 * name: email_change_tells_old_address
 * tier: db
 * env: dev-only
 * needs: [db]
 */
/**
 * When an account's email changes, the address it had is told, whoever made
 * the change: that is how the real owner hears of one they did not make. The
 * notice is sent by User::save() itself, so no path can forget it. It shows
 * the new address masked.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_users_edit_logic.php'));

$sent = array();
EmailSender::$capture = function ($template, $to, $vars) use (&$sent) {
	$sent[] = array('template' => (string)$template, 'to' => strtolower((string)$to), 'vars' => (array)$vars);
	return true;
};
$notices = function () use (&$sent) {
	$out = array();
	foreach ($sent as $m) {
		if ($m['template'] === 'email_changed_notice') { $out[] = $m; }
	}
	$sent = array();
	return $out;
};
$suffix = bin2hex(random_bytes(3));

section('A change made by saving the account');
$user = make_user('oldaddr_' . $suffix);
$old = strtolower((string)$user->get('usr_email'));
$notices();
$new = harness_fixture_email('oldaddr_new_' . $suffix);
$user->set('usr_email', $new);
$user->save();
$got = $notices();
check(count($got) === 1 && $got[0]['to'] === $old, 'the old address is told, once', json_encode($got));
$line = (string)($got[0]['vars']['new_address_line'] ?? '');
check(strpos($line, 'It is now ' . strtolower($new)[0] . '***@') === 0 && stripos($line, $new) === false,
	'the new address is shown masked', $line);

section('What is not a change');
$user->set('usr_first_name', 'Other');
$user->save();
$user->set('usr_email', strtoupper($new));
$user->save();
check($notices() === array(), 'a save that leaves the address alone, or only changes its case, tells nobody');
$fresh = make_user('oldaddr_fresh_' . $suffix);
check($notices() === array(), 'a new account tells nobody');
$fresh_old = strtolower((string)$fresh->get('usr_email'));
$fresh->set('usr_email', harness_fixture_email('oldaddr_fresh2_' . $suffix));
$fresh->save();
$got = $notices();
check(count($got) === 1 && $got[0]['to'] === $fresh_old, 'a change on the same object that created the account does tell', json_encode($got));

section('The member\'s own confirmed change');
$second = harness_fixture_email('oldaddr_second_' . $suffix);
$code = Activation::getTempCode($user->key, '30 days', Activation::EMAIL_CHANGE, NULL, strtolower($second));
SystemBase::rule_checked_write(function () use ($code) { Activation::ChangeEmailUser($code); });
$got = $notices();
check(count($got) === 1 && $got[0]['to'] === strtolower($new), 'the address the link replaced is told', json_encode($got));

section('A staff edit');
$super = make_user('oldaddr_super_' . $suffix, 10);
$session = SessionControl::get_instance();
$_SERVER['REQUEST_METHOD'] = 'POST';
$session->set_api_user($super->key, null, 10);
$third = harness_fixture_email('oldaddr_third_' . $suffix);
admin_users_edit_logic(array('edit_primary_key_value' => $user->key, 'usr_email_new' => $third));
$session->clear_api_user();
unset($_SERVER['REQUEST_METHOD']);
$got = $notices();
check(count($got) === 1 && $got[0]['to'] === strtolower($second), 'the address the staff member replaced is told', json_encode($got));

section('An address taken off the account');
$user->load();
$third_now = strtolower((string)$user->get('usr_email'));
if (!$user->get('usr_username')) { $user->set('usr_username', 'oldaddr' . $suffix); }
$user->set('usr_email', NULL);
$user->save();
$got = $notices();
check(count($got) === 1 && $got[0]['to'] === $third_now && ($got[0]['vars']['new_address_line'] ?? '') === 'The account now has no email address.',
	'the address is told the account has none now', json_encode($got));
$user->set('usr_email', harness_fixture_email('oldaddr_back_' . $suffix));
$user->save();
check($notices() === array(), 'and an address given to an account that had none tells nobody');

section('A notice that cannot be sent');
EmailSender::$capture = function () { throw new RuntimeException('mail is down'); };
$user->load();
$user->set('usr_email', harness_fixture_email('oldaddr_fourth_' . $suffix));
$saved = true;
try { $user->save(); } catch (Throwable $e) { $saved = false; }
check($saved, 'does not fail the save');

EmailSender::$capture = null;
harness_finish();
