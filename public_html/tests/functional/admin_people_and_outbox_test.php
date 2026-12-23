<?php
/** @joinery-test
 * name: admin_people_and_outbox
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/adm/logic/admin_users_logic.php, public_html/adm/logic/admin_users_edit_logic.php, public_html/adm/logic/admin_outbox_logic.php, public_html/data/users_class.php]
 */
/**
 * What an admin types on the user list, the user form and the outbox: a name
 * in any alphabet finds its person, an organization can be emptied, and a day
 * picked is a day in the admin's own timezone, as the list prints it.
 *
 * Run: php tests/run.php db --filter=admin_people_and_outbox
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_users_logic.php'));
require_once(PathHelper::getIncludePath('adm/logic/admin_users_edit_logic.php'));
require_once(PathHelper::getIncludePath('adm/logic/admin_outbox_logic.php'));

$admin = make_user('people_admin', 10);
SessionControl::get_instance()->set_api_user($admin->key);

section('Finding a user by name');
$token = 'q' . bin2hex(random_bytes(3));
$person = function (string $suffix, string $first, string $last): int {
	$user = make_user($suffix);
	$user->set('usr_first_name', $first);
	$user->set('usr_last_name', $last);
	$user->save();
	return (int)$user->key;
};
$olga = $person('people_olga', 'Ольга' . $token, 'Иванова' . $token);
$zoe = $person('people_zoe', 'Zoë' . $token, 'Müller' . $token);
$found = function (string $typed): array {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_REQUEST = array('searchterm' => $typed);
	$ids = array();
	foreach (admin_users_logic($_REQUEST)->data['users'] as $user) { $ids[] = (int)$user->key; }
	$_REQUEST = array();
	return $ids;
};
check($found('Müller' . $token) === array($zoe), 'a last name finds its person');
check($found(' Müller' . $token . ' ') === array($zoe), 'with a space left before or after it too', json_encode($found(' Müller' . $token . ' ')));
check($found('Zoë' . $token . ' Müller' . $token) === array($zoe), 'a full name with accents', json_encode($found('Zoë' . $token . ' Müller' . $token)));
check($found('Ольга' . $token . ' Иванова' . $token) === array($olga), 'a full name in Cyrillic', json_encode($found('Ольга' . $token . ' Иванова' . $token)));
$ids = array();
foreach (new MultiUser(array('user_name_fulltext' => 'Иванова' . $token)) as $user) { $ids[] = (int)$user->key; }
check($ids === array($olga), 'the word search reads it as well', json_encode($ids));

section('The organization on the user form');
$_SERVER['REQUEST_METHOD'] = 'POST';
$organization = function (array $sent) use ($zoe): string {
	$res = admin_users_edit_logic($sent + array('edit_primary_key_value' => $zoe));
	return $res->error ? 'refused: ' . $res->error : (string)(new User($zoe, TRUE))->get('usr_organization_name');
};
check($organization(array('usr_organization_name' => ' Harness Ltd ')) === 'Harness Ltd', 'is saved');
check($organization(array('usr_first_name' => 'Zoe')) === 'Harness Ltd', 'stays when the form does not send it');
check($organization(array('usr_organization_name' => '')) === '', 'and can be emptied', $organization(array()));

section('The outbox day filter');
$_SESSION['timezone'] = 'America/Los_Angeles';
// Found by template: a site in email test mode changes the address of a row it saves.
$template = 'harness_' . $token;
$mail = array();
// Los Angeles is 8 hours behind UTC in January, 7 from 8 March 2026.
foreach (array('9 Jan, 11:30 PM' => '2026-01-10 07:30:00', '10 Jan, 12:30 AM' => '2026-01-10 08:30:00', '10 Jan, 11:30 PM' => '2026-01-11 07:30:00', '11 Jan, 12:30 AM' => '2026-01-11 08:30:00',
	'8 Mar, 11:30 PM' => '2026-03-09 06:30:00', '9 Mar, 12:30 AM' => '2026-03-09 07:30:00') as $local => $utc) {
	$row = new QueuedEmail(NULL);
	foreach (array('equ_from' => 'harness@example.com', 'equ_from_name' => 'Harness', 'equ_to' => 'harness@example.com', 'equ_to_name' => 'Harness', 'equ_template' => $template, 'equ_subject' => $local, 'equ_status' => QueuedEmail::SENT, 'equ_timestamp' => $utc) as $column => $value) {
		$row->set($column, $value);
	}
	$row->save();
	harness_register_row('equ_queued_emails', 'equ_queued_email_id', $row->key);
	$mail[(int)$row->key] = $local;
}
$listed = function (string $since, string $until) use ($template, $mail): array {
	$out = array();
	foreach (admin_outbox_logic(array('template' => $template, 'since' => $since, 'until' => $until))->data['emails'] as $email) { $out[] = $mail[(int)$email->key]; }
	return array_reverse($out);
};
check($listed('2026-01-10', '2026-01-10') === array('10 Jan, 12:30 AM', '10 Jan, 11:30 PM'), 'one day is the admin\'s whole day', json_encode($listed('2026-01-10', '2026-01-10')));
check($listed('', '2026-01-09') === array('9 Jan, 11:30 PM'), 'an end alone', json_encode($listed('', '2026-01-09')));
check($listed('2026-03-09', '') === array('9 Mar, 12:30 AM'), 'a start alone, the day after the clocks change', json_encode($listed('2026-03-09', '')));
check($listed('2026-03-08', '2026-03-08') === array('8 Mar, 11:30 PM'), 'and the day they change', json_encode($listed('2026-03-08', '2026-03-08')));
check(count($listed('2026-02-31', '')) === 6, 'a date that does not exist is left out of the search');

harness_finish();
