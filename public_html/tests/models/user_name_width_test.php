<?php
/** @joinery-test
 * name: user_name_width
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * A long name never fails a save.
 *
 * A first or last name holds 64 characters, an organization 128 and a nickname
 * 32. A longer one is cut to fit by User::prepare(), in characters and not
 * bytes, because names also arrive where nobody can be asked again: a guest's
 * account is made after a hosted payment has been taken.
 *
 * Run: php tests/run.php test-db --filter=user_name_width
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

/** A name of exactly $length characters, in $letter, that UcName leaves alone. */
$name = function (int $length, string $first = 'A', string $letter = 'b'): string {
	return $first . str_repeat($letter, $length - 1);
};
$make = function (string $label, array $data) {
	$email = harness_fixture_email($label);
	try {
		$user = User::CreateNew($data + array('usr_email' => $email, 'send_emails' => false));
	} catch (\Throwable $e) {
		return $e->getMessage();
	}
	harness_register_user($user);
	return new User($user->key, TRUE);
};

section('A 60-character name is kept whole');
$sixty = $name(60);
$user = $make('width60', array('usr_first_name' => $sixty, 'usr_last_name' => $name(60, 'C')));
check($user instanceof User, 'the account is created', is_string($user) ? $user : '');
if ($user instanceof User) {
	check($user->get('usr_first_name') === $sixty && $user->get('usr_last_name') === $name(60, 'C'), 'first and last name as given');
	$user->set('usr_first_name', $name(60, 'D'));
	$user->set('usr_last_name', $name(60, 'E'));
	$user->set('usr_organization_name', $name(60, 'F'));
	$user->save();
	$again = new User($user->key, TRUE);
	check($again->get('usr_first_name') === $name(60, 'D') && $again->get('usr_last_name') === $name(60, 'E')
		&& $again->get('usr_organization_name') === $name(60, 'F'), 'and through an edit, with the organization');
}

section('Counted in characters, and cut when too long');
$user = $make('widthwide', array('usr_first_name' => $name(64, 'Ж', 'ж'), 'usr_last_name' => 'Kept'));
check($user instanceof User && $user->get('usr_first_name') === $name(64, 'Ж', 'ж'), '64 Cyrillic letters are kept whole',
	is_string($user) ? $user : (string)$user->get('usr_first_name'));
$user = $make('widthcut', array('usr_first_name' => $name(65, 'Ж', 'ж'), 'usr_last_name' => $name(300), 'usr_nickname' => $name(40, 'n', 'n')));
check($user instanceof User, 'a longer one is no error', is_string($user) ? $user : '');
if ($user instanceof User) {
	check($user->get('usr_first_name') === $name(64, 'Ж', 'ж'), '65 letters become 64');
	check($user->get('usr_last_name') === $name(64), '300 become 64');
	check($user->get('usr_nickname') === $name(32, 'n', 'n'), 'a 40-letter nickname becomes 32');
	check(mb_strlen($user->display_name()) <= 255, 'the display name fits the columns that copy it', (string)mb_strlen($user->display_name()));
	$user->set('usr_organization_name', $name(200));
	$user->save();
	check((new User($user->key, TRUE))->get('usr_organization_name') === $name(128), 'an organization is cut at 128');
}

section('The account a checkout makes');
$error = '';
$buyer = null;
try {
	$buyer = User::CreateCompleteNew(array('usr_first_name' => $name(90), 'usr_last_name' => $name(90, 'C'),
		'usr_email' => harness_fixture_email('widthbuyer')), false, false, false);
} catch (\Throwable $e) {
	$error = $e->getMessage();
}
check($buyer instanceof User && $buyer->key, 'a guest with a 90-character name gets their account', $error);
if ($buyer instanceof User && $buyer->key) {
	harness_register_user($buyer);
	check((new User($buyer->key, TRUE))->get('usr_first_name') === $name(64), 'with the name cut to 64');
}
$checkout = (string)file_get_contents(PathHelper::getIncludePath('plugins/store/views/checkout.php'));
check(preg_match_all('/<input type="text"[^>]*name="billing_(first|last)_name" maxlength="64"/', $checkout) === 4,
	'every name field at checkout stops at 64');

harness_finish();
