<?php
/** @joinery-test
 * name: persona_media_cache_location
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/plugins/persona_browser/plugin.json, public_html/plugins/persona_browser/tasks/FetchFeedTask.php, public_html/plugins/persona_browser/admin/admin_persona_media.php]
 */
/**
 * The feed images this plugin downloads are data, and they live outside the code.
 *
 * FetchFeedTask fetches images from a stranger's server and writes them to disk.
 * They live in {site}/cache/persona_browser, never inside the directory the web
 * server runs (specs/read_only_tree.md): whatever else has to go wrong for one
 * of those files to be executed, none of it can matter if the file is not in the
 * tree. The plugin's own streamer serves them through readfile() behind a
 * session, never Apache. The plugin makes the folder itself, as the web user,
 * and has no part that root runs.
 *
 * Run: php plugins/persona_browser/tests/media_cache_location_test.php
 *
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

section('The cache is outside the code tree');

$dir  = PersonaFeedItem::media_cache_dir();
$tree = PathHelper::getRootDir();

check(strpos($dir, rtrim($tree, '/') . '/') !== 0,
	'the cache directory is not under public_html', $dir);
check(strpos($dir, PathHelper::getSiteRoot() . '/cache/') === 0,
	'it is under the site cache directory', $dir);
check(is_dir($dir), 'and it exists (created on first use)');

section('Every caller asks the one accessor');

// Three places touch these bytes — the fetch task that writes them, the sweep
// that expires them, and the view that streams them. A second literal path in
// any of them is a second answer to where the cache lives, and the one that
// gets missed is the one still writing into the tree.
$files = array(
	'tasks/FetchFeedTask.php',
	'data/persona_feed_items_class.php',
	'admin/admin_persona_media.php',
);
foreach ($files as $rel) {
	$src = (string)file_get_contents(PathHelper::getIncludePath('plugins/persona_browser/' . $rel));
	check(strpos($src, "plugins/persona_browser/media_cache") === false,
		$rel . ' names no in-tree cache path');
}

$task = (string)file_get_contents(PathHelper::getIncludePath('plugins/persona_browser/tasks/FetchFeedTask.php'));
check(strpos($task, 'PersonaFeedItem::media_cache_dir()') !== false,
	'the fetch task asks the accessor');
$view = (string)file_get_contents(PathHelper::getIncludePath('plugins/persona_browser/admin/admin_persona_media.php'));
check(strpos($view, 'PersonaFeedItem::media_cache_dir()') !== false,
	'so does the streamer');

section('Downloaded bytes are not left writable by the whole machine');

// These files are fetched from a remote server and streamed back to a browser. A
// world-writable cache lets any local account replace one after it is fetched.
check(preg_match('/chmod\s*\([^)]*0666/', $task) !== 1,
	'the fetch task chmods nothing to 0666');

section('Nothing of this plugin runs as root');

$manifest = json_decode((string)file_get_contents(PathHelper::getIncludePath('plugins/persona_browser/plugin.json')), true);
check(is_array($manifest) && array_intersect(array_keys($manifest), array('host_installer', 'host_remover', 'host_helper')) === array(),
	'plugin.json declares no host part');
check(!is_dir(PathHelper::getIncludePath('plugins/persona_browser') . '/provisioning'), 'and ships none');

harness_finish();
