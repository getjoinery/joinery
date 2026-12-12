<?php
/** @joinery-test
 * name: admin_set_email_unconfirmed
 * tier: db
 * env: dev-only
 * needs: [db]
 */
/**
 * An address a staff member types onto an account was proved by nobody, so
 * the account stops counting as having a confirmed email until its owner
 * confirms it. Left confirmed, the typed address would pass as proved
 * wherever a confirmed address is trusted (single sign-on links accounts on
 * other sites by it).
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_users_edit_logic.php'));

$session = SessionControl::get_instance();
$_SERVER['REQUEST_METHOD'] = 'POST';

section('A staff-typed address is not a confirmed one');
$super = make_user('setmail_super', 10);
$target = make_user('setmail_target', 0);
$target->email_verify_user(TRUE, TRUE);
$target->load();
check($target->get('usr_is_activated') && $target->get('usr_email_is_verified'), 'the account starts with a confirmed email');

$session->set_api_user($super->key, null, 10);
$typed = harness_fixture_email('setmail_typed_' . bin2hex(random_bytes(3)));
$res = admin_users_edit_logic(array('edit_primary_key_value' => $target->key, 'usr_email_new' => $typed));
$after = new User($target->key, TRUE);
check(strtolower((string)$after->get('usr_email')) === strtolower($typed), 'the address is changed', (string)$res->error);
check(!$after->get('usr_is_activated') && !$after->get('usr_email_is_verified'), 'and the account no longer counts as confirmed');

section('An edit that leaves the address alone leaves it confirmed');
$after->email_verify_user(TRUE, TRUE);
admin_users_edit_logic(array('edit_primary_key_value' => $target->key, 'usr_email_new' => $typed, 'usr_first_name' => 'Same'));
$same = new User($target->key, TRUE);
check($same->get('usr_is_activated') && $same->get('usr_email_is_verified'), 'the same address typed again changes nothing');

section('No API write marks an address confirmed');
check(User::is_unwritable_field('usr_is_activated') && User::is_unwritable_field('usr_email_is_verified'),
	'neither flag that says the email was proved can be set through the API');

$session->clear_api_user();
unset($_SERVER['REQUEST_METHOD']);
harness_finish();
