<?php
/** @joinery-test
 * name: session_signed_in_user
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The session's one copy of the signed-in user.
 *
 * A signed-in page used to read the visitor's own row three times: the
 * session's standing check, the page, and the header menu. The session now
 * keeps the row it read and hands out copies (SessionControl::get_user()).
 * A held row is only worth having while it is the row in the table, so this
 * pins the three ways it could stop being that: a caller changing its copy,
 * a write to the row, and the signed-in identity moving to someone else.
 *
 * Run: php tests/unit/session_signed_in_user_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$session = SessionControl::get_instance();
$sign_in = function ($user) {
	$_SESSION['usr_user_id'] = (int)$user->key;
	$_SESSION['loggedin'] = 1;
	SessionControl::forget_user();
};
$statements = function (callable $fn) {
	// How many times the user row is read while $fn runs, by the held copy's identity.
	$held = (new ReflectionClass('SessionControl'))->getProperty('_signed_in_user');
	$held->setAccessible(true);
	$before = $held->getValue();
	$fn();
	return $held->getValue() === $before;
};
harness_defer(function () {
	unset($_SESSION['usr_user_id'], $_SESSION['loggedin']);
	SessionControl::forget_user();
});

$ann = make_user('SessUserAnn', 0);
$bob = make_user('SessUserBob', 0);

section('Nobody signed in');

unset($_SESSION['usr_user_id'], $_SESSION['loggedin']);
SessionControl::forget_user();
check($session->get_user() === null, 'get_user() is null');

section('A copy of a model has a row of its own');

$original = new User($ann->key, TRUE);
$copy = clone $original;
$copy->set('usr_first_name', 'Changed-On-The-Copy');
check($original->get('usr_first_name') !== 'Changed-On-The-Copy', 'a set() on the copy does not reach the original');
check($copy->get('usr_first_name') === 'Changed-On-The-Copy', 'and the copy holds it');

section('The signed-in user is read once and handed out as copies');

$sign_in($ann);
$first = $session->get_user();
check($first instanceof User && (int)$first->key === (int)$ann->key, 'get_user() is the signed-in user');
check($statements(function () use ($session) { $session->get_user(); $session->get_user(); }),
	'asking again reads nothing: the same held row answers');
$second = $session->get_user();
check($first !== $second, 'each caller gets an object of its own');
$first->set('usr_first_name', 'One-Callers-Edit');
check($session->get_user()->get('usr_first_name') === $ann->get('usr_first_name'),
	'what one caller sets and never saves is not what the next caller reads');

section('A write to the row is read back');

$editor = new User($ann->key, TRUE);
$editor->set('usr_first_name', 'Renamed');
$editor->save();
check($session->get_user()->get('usr_first_name') === 'Renamed', 'after User::save()');
User::updateColumns((int)$ann->key, array('usr_first_name' => 'Renamed-By-Column'));
check($session->get_user()->get('usr_first_name') === 'Renamed-By-Column', 'after User::updateColumns()');
$other = new User($bob->key, TRUE);
$other->set('usr_first_name', 'Someone-Else');
$other->save();
check($statements(function () use ($session) { $session->get_user(); }),
	'a write to another user\'s row leaves the held row alone');

section('The held row never outlives the identity it was read for');

$sign_in($ann);
$session->get_user();
$_SESSION['usr_user_id'] = (int)$bob->key;   // as Log in as user does, inside one request
check((int)$session->get_user()->key === (int)$bob->key, 'a session moved to another user reads that user');
$session->set_api_user((int)$ann->key);
check((int)$session->get_user()->key === (int)$ann->key, 'an API identity is the one read while it stands');
$session->clear_api_user();
$restored = $session->get_user();
check($restored !== null && (int)$restored->key === (int)$bob->key, 'and the session\'s own user again once it is cleared');
unset($_SESSION['usr_user_id'], $_SESSION['loggedin']);
check($session->get_user() === null, 'signed out: null, whoever was held');

harness_finish();
