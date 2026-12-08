<?php
/** @joinery-test
 * name: collection_any_terms
 * tier: db
 * env: any
 * needs: []
 * covers: [includes/SystemBase.php, data/users_class.php, logic/user_search_logic.php]
 */
/**
 * A collection's 'any' option: a row matches when one of its terms does, and
 * every filter given outside it still has to hold, so a search can only
 * narrow what the other filters select.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();

$tag = 'Any' . bin2hex(random_bytes(4));
$make = function (string $first, string $last, bool $verified) use ($tag) {
	static $n = 0;
	$u = make_user('AnyTerm' . (++$n), 0);
	$u->set('usr_first_name', $first);
	$u->set('usr_last_name', $last);
	$u->set('usr_email_is_verified', $verified);
	$u->save();
	return $u;
};
$ana  = $make($tag . 'ana', 'Plain', true);      // matches on first name
$bo   = $make('Bo', $tag . 'borg', true);        // matches on last name
$cy   = $make($tag . 'cyd', 'Plain', false);     // matches, not verified
$dee  = $make('Dee', 'Plain', true);             // matches nothing
$gone = $make($tag . 'gone', 'Plain', true);     // matches, soft deleted
$gone->soft_delete();

$ids = function (array $options) {
	$out = array();
	foreach (new MultiUser($options, array('usr_user_id' => 'ASC')) as $u) {
		$out[] = (int)$u->key;
	}
	return $out;
};
$terms = array('first_name_like' => $tag, 'last_name_like' => $tag);
$mine = array((int)$ana->key, (int)$bo->key, (int)$cy->key, (int)$dee->key, (int)$gone->key);
$only_mine = function (array $found) use ($mine) { return array_values(array_intersect($found, $mine)); };

// ======================================================================
section('One of the terms must match');
// ======================================================================
$found = $ids(array('any' => $terms));
check($found === array((int)$ana->key, (int)$bo->key, (int)$cy->key, (int)$gone->key),
	'a row matching either term is found, a row matching neither is not', json_encode($found));

// ======================================================================
section('Every filter outside the group still holds');
// ======================================================================
$found = $ids(array('any' => $terms, 'deleted' => false));
check($found === array((int)$ana->key, (int)$bo->key, (int)$cy->key), 'live rows only', json_encode($found));
$found = $ids(array('any' => $terms, 'deleted' => false, 'email_verified' => true));
check($found === array((int)$ana->key, (int)$bo->key), 'a yes/no filter outside the group is not one of the terms', json_encode($found));
$found = $ids(array('any' => $terms, 'user_id' => (int)$dee->key));
check($found === array(), 'a row the outside filter picks but no term matches is not found', json_encode($found));
$found = $ids(array('any' => $terms, 'not_system_users' => true, 'usr_last_name' => 'Plain', 'deleted' => false));
check($found === array((int)$ana->key, (int)$cy->key), 'a column filter outside the group holds too', json_encode($found));

// ======================================================================
section('Terms');
// ======================================================================
$found = $ids(array('any' => array('user_id' => (int)$dee->key, 'user_id_list' => array((int)$ana->key), 'last_name_like' => $tag . 'borg')));
check($found === array((int)$ana->key, (int)$bo->key, (int)$dee->key), 'two terms on one column both count', json_encode($found));
$found = $ids(array('any' => array('name_like' => $tag . 'ana Plain', 'last_name_like' => $tag . 'borg')));
check($found === array((int)$ana->key), 'a full name is one term, first and last together', json_encode($found));
$found = $ids(array('any' => array('usr_first_name' => $tag . 'ana', 'last_name_like' => $tag . 'borg')));
check($found === array((int)$ana->key, (int)$bo->key), 'a model column is a term', json_encode($found));
$found = $only_mine($ids(array('any' => array('user_id_list' => array()), 'deleted' => false)));
check($found === array(), 'terms that come to nothing find nothing, not everything', json_encode($found));
$found = $only_mine($ids(array('any' => array(), 'deleted' => false)));
check(count($found) === 4, 'no terms at all is no search', json_encode($found));

$refused = function (array $options, string $class) use ($ids) {
	try { $ids($options); } catch (Throwable $e) { return $e instanceof $class; }
	return false;
};
check($refused(array('any' => array('frist_name_like' => 'x')), 'UnknownMultiOptionException'), 'a misspelled term is refused');
check($refused(array('any' => array('deleted' => false)), 'InvalidArgumentException'), 'deleted is not a term');
check($refused(array('any' => array('any' => $terms)), 'InvalidArgumentException'), 'a group inside a group is refused');
check($refused(array('any' => 'x'), 'InvalidArgumentException'), 'the group is a list');

// ======================================================================
section('An OR collection is not offered');
// ======================================================================
$threw = false;
try { new MultiUser($terms, array(), null, null, 'OR'); } catch (InvalidArgumentException $e) { $threw = true; }
check($threw, 'the constructor refuses it');
$threw = false;
try { $n = count(new MultiUser(array('user_id' => (int)$ana->key), array(), NULL, NULL, NULL)); } catch (Throwable $e) { $threw = true; }
check(!$threw && $n === 1, 'a NULL placeholder there is the default');

// ======================================================================
section('Two options on one column both hold');
// ======================================================================
$found = $ids(array('user_id' => (int)$ana->key, 'not_system_users' => true));
check($found === array((int)$ana->key), 'user_id with not_system_users is that user', json_encode(array_slice($found, 0, 5)));
$found = $ids(array('user_id' => (int)$ana->key, 'user_id_list' => array((int)$bo->key, (int)$cy->key)));
check($found === array(), 'user_id outside user_id_list finds no one', json_encode(array_slice($found, 0, 5)));
$found = $ids(array('user_id' => (int)$ana->key, 'usr_user_id' => (int)$ana->key));
check($found === array((int)$ana->key), 'an option and its column named together still run', json_encode(array_slice($found, 0, 5)));

// ======================================================================
section('The user search');
// ======================================================================
$staff = make_user('AnyTermStaff', 10);
$_SESSION['usr_user_id'] = (int)$staff->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
$search = function (array $input) use ($mine) {
	$res = harness_call_logic('logic/user_search_logic.php', 'user_search_logic', $input, 'POST');
	$out = array();
	foreach ((array)($res->data['items'] ?? array()) as $item) {
		$id = (int)(is_array($item) ? $item['id'] : $item->id);
		if (in_array($id, $mine, true)) { $out[] = $id; }
	}
	sort($out);
	return $out;
};
$found = $search(array('q' => $tag));
check($found === array((int)$ana->key, (int)$bo->key, (int)$cy->key), 'finds the live matches', json_encode($found));
$found = $search(array('q' => $tag, 'searchdeleted' => true));
check($found === array((int)$ana->key, (int)$bo->key, (int)$cy->key, (int)$gone->key), 'and the deleted one when asked', json_encode($found));
unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);

harness_finish();
