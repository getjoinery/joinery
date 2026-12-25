<?php
/** @joinery-test
 * name: image_list
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/logic/image_list_logic.php, public_html/data/files_class.php, public_html/plugins/joinery_blog/admin/admin_post_edit.php, public_html/plugins/joinery_pages/admin/admin_page_edit.php, public_html/plugins/event_manager/admin/admin_event_edit.php, public_html/plugins/event_manager/admin/admin_location_edit.php, public_html/plugins/event_manager/admin/logic/admin_event_edit_logic.php]
 */
/**
 * The image picker in the page editor offers the site's own images.
 *
 * Any admin who may edit a page opens it, so it lists what the Files page opens
 * on, and never a member's private picture: not one from their Drive, a mail
 * attachment or a problem report, and not a private upload.
 *
 * The post, event, location and page edit pages offer the same ones in their
 * "Main image" list, and the picture the record holds. A picture's name is
 * printed there as text: a member types it.
 *
 * Run: php tests/functional/files/image_list_test.php
 *
 * @version 1.1 - the edit pages' list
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
$private = $make('upload_private', File::SOURCE_USER_UPLOAD, array('fil_private' => true));
$make('legacy_private', null, array('fil_private' => true));
check($list(array()) === array(array($legacy, $photo, $upload), 3, false), 'Drive files, problem reports and private files stay out, and out of the count', json_encode($list(array())));
check($list(array('limit' => 2)) === array(array($legacy, $photo), 3, true) && $list(array('limit' => 2, 'offset' => 2)) === array(array($upload), 3, false),
	'and the pages are full ones');

section('The edit pages\' "Main image" list offers the same ones');
$ours = function (array $options) use ($run): array {
	return array_keys(array_filter($options, function ($label) use ($run) { return strpos((string)$label, $run) !== false; }));
};
check($ours(MultiFile::pictures_to_pick()->get_image_dropdown_array()) === array($legacy, $photo, $upload), 'no member\'s and no private one', json_encode($ours(MultiFile::pictures_to_pick()->get_image_dropdown_array())));
check($ours(MultiFile::pictures_to_pick($photo)->get_image_dropdown_array()) === array($legacy, $photo, $upload), 'the one the record holds is there once');
$with = $ours(MultiFile::pictures_to_pick($private)->get_image_dropdown_array());
check($with === array($legacy, $photo, $upload, $private), 'and is there even when it is private, so that saving keeps it', json_encode($with));
$pages = array('plugins/joinery_blog/admin/admin_post_edit.php', 'plugins/joinery_pages/admin/admin_page_edit.php',
	'plugins/event_manager/admin/admin_location_edit.php', 'plugins/event_manager/admin/logic/admin_event_edit_logic.php');
foreach ($pages as $page) {
	$src = (string)file_get_contents(PathHelper::getIncludePath($page));
	check(preg_match('/MultiFile::pictures_to_pick\(\$\w+->get\(\'\w+_fil_file_id\'\)\)/', $src) === 1 && strpos($src, 'new MultiFile(') === false, "$page lists them");
}

section('A picture\'s name is text there');
$planted = new File($photo, TRUE);
$planted->set('fil_title', $run . '"></label></div></form><form method="post" action="/planted"><input name="planted">');
$planted->save();
$fw = new FormWriterV2HTML5('pick_form');
ob_start();
$fw->imageinput('pick_image', 'Main image', array('options' => MultiFile::pictures_to_pick()->get_image_dropdown_array()));
$html = (string)ob_get_clean();
$doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><body><form id="own">' . $html . '</form></body>', LIBXML_NOERROR);
check(strpos($html, $run) !== false && $doc->querySelectorAll('form')->length === 1 && $doc->querySelector('[name="planted"]') === null,
	'a name with a form in it adds no form and no field', $doc->querySelectorAll('form')->length . ' forms');

harness_finish();
