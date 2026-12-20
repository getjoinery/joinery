<?php
/** @joinery-test
 * name: primary_photo_own
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/*_class.php, public_html/plugins/**data/*_class.php]
 */
/**
 * A thing's primary photo is one of its own photos.
 *
 * set_primary_photo() takes a photo id from the request. Every model that has
 * one asks EntityPhoto::fileOfPhotoFor(), so a photo of another user, of
 * another kind of thing, or a deleted one is refused and the picture is left
 * as it was.
 *
 * Run: php tests/run.php db --filter=primary_photo_own
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

$suffix = strtoupper(LibraryFunctions::random_string(6));
$admin = make_user($suffix . 'PA', 10);
$owner = make_user($suffix . 'PO');
$other = make_user($suffix . 'PX');
$session = SessionControl::get_instance();
$session->store_session_variables($admin);

$made = array();
$make_photo = function ($user) use (&$made) {
	$file = new File(NULL);
	$file->set('fil_name', 'primary_photo_own_' . $user->key . '_' . count($made) . '.jpg');
	$file->set('fil_usr_user_id', $user->key);
	$file->save();
	$photo = new EntityPhoto(NULL);
	$photo->set('eph_entity_type', 'user');
	$photo->set('eph_entity_id', $user->key);
	$photo->set('eph_fil_file_id', $file->key);
	$photo->save();
	$made[] = array($photo, $file);
	return $photo;
};
$own = $make_photo($owner);
$theirs = $make_photo($other);

section('a user\'s own photo becomes their picture');
$session->store_session_variables($owner);
$user = new User($owner->key, TRUE);
$user->set_primary_photo($own->key);
check((int)(new User($owner->key, TRUE))->get('usr_pic_picture_id') === (int)$own->get('eph_fil_file_id'), 'the picture is the photo\'s file');

section('anything else is refused, and the picture stays');
$refused = function ($label, $fn) use ($owner, $own) {
	$threw = '';
	try { $fn(); } catch (SystemDisplayablePermanentError $e) { $threw = $e->getMessage(); }
	check($threw !== '', $label . ' is refused', $threw);
	check((int)(new User($owner->key, TRUE))->get('usr_pic_picture_id') === (int)$own->get('eph_fil_file_id'), 'and the picture is unchanged');
};
$refused('another user\'s photo', function () use ($owner, $theirs) { (new User($owner->key, TRUE))->set_primary_photo($theirs->key); });
$refused('a photo id that names nothing', function () use ($owner) { (new User($owner->key, TRUE))->set_primary_photo(2147483000); });
check((function () use ($own, $owner) {
	try { EntityPhoto::fileOfPhotoFor($own->key, 'event', $owner->key); } catch (SystemDisplayablePermanentError $e) { return true; }
	return false;
})(), 'a user\'s photo is not an event\'s with the same id');

section('every model with a primary photo asks the one check');
$root = PathHelper::getIncludePath('');
$files = array_merge(glob($root . 'data/*_class.php'), glob($root . 'plugins/*/data/*_class.php'));
$defs = 0;
foreach ($files as $path) {
	$src = file_get_contents($path);
	if (!preg_match('/function set_primary_photo\(.*?\n\t\}/s', $src, $m)) continue;
	$defs++;
	check(strpos($m[0], 'EntityPhoto::fileOfPhotoFor(') !== false && strpos($m[0], 'new EntityPhoto(') === false,
		basename($path) . ' asks EntityPhoto::fileOfPhotoFor()');
}
check($defs >= 7, 'the models were found', (string)$defs);

$session->store_session_variables($admin);
foreach ($made as $pair) {
	$pair[0]->permanent_delete();
	$pair[1]->permanent_delete();
}

harness_finish();
