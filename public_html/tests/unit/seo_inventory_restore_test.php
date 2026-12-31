<?php
/** @joinery-test
 * name: seo_inventory_restore
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * An entity that drops off the public list (a page unpublished, a feature
 * switched off) has its SEO row soft-deleted by the sweep. When it comes back,
 * the sweep brings that row back, with the SEO copy the operator wrote, rather
 * than making a new empty one.
 *
 * The list is of pages. A visit adds nothing to it, and the sweep clears a row
 * with nothing written in it whose path is no public page. Without that, every
 * address a bot tried stood on the list as a page.
 *
 * Everything written is inside one transaction that is rolled back.
 *
 * Run: php tests/run.php db --filter=seo_inventory_restore
 *
 * @version 1.1 - only pages are on the list
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();

$db = DbConnector::get_instance()->get_db_link();
$restore = new ReflectionMethod('SeoPageMetadata', 'restore_entity_row');
$tag = 'seo-restore-' . getmypid();
$fake_id = -1 * getmypid();

$row = function ($id) use ($db) {
	$q = $db->prepare('SELECT spm_path, spm_title, spm_delete_time FROM spm_seo_page_metadata WHERE spm_seo_page_metadata_id = ?');
	$q->execute(array($id));
	return $q->fetch(PDO::FETCH_ASSOC);
};
$insert = function ($path, $type, $id, $title, $deleted) use ($db) {
	$q = $db->prepare('INSERT INTO spm_seo_page_metadata (spm_path, spm_entity_type, spm_entity_id, spm_title, spm_create_time, spm_delete_time)
		VALUES (?, ?, ?, ?, now(), ' . ($deleted ? 'now()' : 'NULL') . ') RETURNING spm_seo_page_metadata_id');
	$q->execute(array($path, $type, $id, $title));
	return (int)$q->fetchColumn();
};

$db->beginTransaction();
try {
	section('an entity that comes back gets its own row back');
	$old = $insert("/page/$tag-old", 'page', $fake_id, 'Kept title', true);
	$lazy = $insert("/page/$tag-new", null, null, null, false);
	$back = $restore->invoke(null, $db, array('path' => "/page/$tag-new", 'entity_type' => 'page', 'entity_id' => $fake_id));
	check($back === true, 'the soft-deleted row is restored');
	$r = $row($old);
	check($r['spm_delete_time'] === null, 'the row is live again');
	check($r['spm_path'] === "/page/$tag-new", 'it takes the entity\'s current path', $r['spm_path']);
	check($r['spm_title'] === 'Kept title', 'it keeps the SEO copy the operator wrote');
	check($row($lazy)['spm_delete_time'] !== null, 'an untyped row made at that path in between gives way');

	section('nothing to restore, or the path is another entity\'s');
	check($restore->invoke(null, $db, array('path' => "/page/$tag-none", 'entity_type' => 'page', 'entity_id' => $fake_id - 1)) === false,
		'an entity with no soft-deleted row restores nothing (the sweep inserts)');
	$gone = $insert("/page/$tag-held-old", 'page', $fake_id - 2, 'Old', true);
	$holder = $insert("/page/$tag-held", 'page', $fake_id - 3, 'Holder', false);
	check($restore->invoke(null, $db, array('path' => "/page/$tag-held", 'entity_type' => 'page', 'entity_id' => $fake_id - 2)) === false,
		'a path another entity\'s live row holds is left alone');
	check($row($gone)['spm_delete_time'] !== null && $row($holder)['spm_delete_time'] === null, 'both rows are as they were');

	section('the sweep keeps the list to pages');
	$empty = $insert("/blog/.env.$tag", null, null, null, false);
	$titled = $insert("/$tag-titled", null, null, 'Written by an operator', false);
	$hidden = $insert("/$tag-hidden", null, null, null, false);
	$db->prepare('UPDATE spm_seo_page_metadata SET spm_noindex = TRUE WHERE spm_seo_page_metadata_id = ?')->execute(array($hidden));
	$swept = SeoPageMetadata::sync_inventory();
	check($swept['errors'] === array(), 'it runs clean', implode('; ', $swept['errors']));
	check($row($empty)['spm_delete_time'] !== null && $swept['soft_deleted'] > 0, 'an empty row for no public page goes');
	check($row($titled)['spm_delete_time'] === null, 'one with a title an operator wrote stays');
	check($row($hidden)['spm_delete_time'] === null, 'and one marked noindex');
	$q = $db->prepare('SELECT COUNT(*) FROM spm_seo_page_metadata WHERE spm_path = ? AND spm_delete_time IS NULL');
	$q->execute(array('/site-directory'));
	check((int)$q->fetchColumn() === 1, 'a public page keeps its row, empty or not');
	$again = SeoPageMetadata::sync_inventory();
	check($again['soft_deleted'] === 0 && $again['inserted_static'] === 0, 'a second run changes nothing');

	$insert("/page/$tag-typed", 'page', $fake_id - 4, null, false);
	check(count(new MultiSeoPageMetadata(array('entity_type' => null, 'path' => "/page/$tag-typed"))) === 0
		&& count(new MultiSeoPageMetadata(array('entity_type' => null, 'path' => "/$tag-titled"))) === 1,
		'the "static only" filter leaves out a page of an entity');
} finally {
	$db->rollBack();
}

section('a visit adds nothing');
$count = function () use ($db) { return (int)$db->query('SELECT COUNT(*) FROM spm_seo_page_metadata')->fetchColumn(); };
$before = $count();
foreach (array('/documentation/cloud-storage' => 200, "/$tag-nothing-here" => 404) as $path => $expected) {
	$proc = proc_open(harness_child_php() . ' ' . implode(' ', array_map('escapeshellarg',
		array(PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php'), 'route', $path))),
		array(1 => array('file', '/dev/null', 'w'), 2 => array('pipe', 'w')), $pipes);
	$err = stream_get_contents($pipes[2]);
	proc_close($proc);
	check(strpos($err, "CHILD_STATUS=$expected") !== false && $count() === $before, "$path ($expected)", trim($err));
}

harness_finish();
