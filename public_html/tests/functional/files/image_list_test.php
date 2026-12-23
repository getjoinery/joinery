<?php
/** @joinery-test
 * name: image_list
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/logic/image_list_logic.php, public_html/data/files_class.php]
 */
/**
 * The image picker in the page editor offers the site's own images.
 *
 * Any admin who may edit a page opens it, so it lists what the Files page opens
 * on, and never a member's private picture: not one from their Drive, a mail
 * attachment or a problem report, and not a private upload.
 *
 * Run: php tests/functional/files/image_list_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/logic.php');
harness_boot();

$run   = 'pick' . bin2hex(random_bytes(5));
$owner = make_user('Pick' . $run);
$make = function (string $tag, ?string $source, array $columns = array()) use ($run, $owner): int {
	$file = File::createFromBytes(harness_unique_png(), $run . '_' . $tag . '.png', 'image/png', (int)$owner->key,
		$columns + ($source !== null ? array('fil_source' => $source) : array()));
	harness_register_model('File', $file->key);
	return (int)$file->key;
};
$list = function (array $input) use ($run): array {
	$r = harness_call_logic('logic/image_list_logic.php', 'image_list_logic', $input + array('q' => $run));
	return array(array_column($r->data['images'], 'id'), (int)$r->data['total'], $r->data['hasMore']);
};

section('The site\'s own images are offered');
$upload = $make('upload', File::SOURCE_USER_UPLOAD);
$photo  = $make('photo', File::SOURCE_ENTITY_PHOTO);
$legacy = $make('legacy', null);
check($list(array()) === array(array($legacy, $photo, $upload), 3, false), 'uploads, photos and images from before origins were kept, newest first', json_encode($list(array())));

section('A member\'s are not');
$make('drive', File::SOURCE_DRIVE);
$make('report', File::SOURCE_PROBLEM_REPORT);
$make('drive_private', File::SOURCE_DRIVE, array('fil_private' => true));
$make('upload_private', File::SOURCE_USER_UPLOAD, array('fil_private' => true));
$make('legacy_private', null, array('fil_private' => true));
check($list(array()) === array(array($legacy, $photo, $upload), 3, false), 'Drive files, problem reports and private files stay out, and out of the count', json_encode($list(array())));
check($list(array('limit' => 2)) === array(array($legacy, $photo), 3, true) && $list(array('limit' => 2, 'offset' => 2)) === array(array($upload), 3, false),
	'and the pages are full ones');

harness_finish();
