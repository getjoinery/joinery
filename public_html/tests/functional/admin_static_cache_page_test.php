<?php
/** @joinery-test
 * name: admin_static_cache_page
 * tier: db
 * env: dev-only
 * needs: []
 * covers: adm/admin_static_cache.php, includes/StaticPageCache.php
 */
/**
 * The Static Cache page's buttons do what they say: a page marked as
 * non-cacheable stays marked through Invalidate and Clear All Cache, is listed
 * as an admin's, and goes with Delete. An address that cannot be marked says so.
 *
 * Each press is a POST in a process of its own, with the page cache pointed at
 * a scratch directory: the site's own cache is neither read nor written.
 *
 * Run: php tests/run.php db --filter=admin_static_cache_page
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();

$dir = harness_scratch_dir('admin_static_cache');
harness_defer(function () use ($dir) {
	StaticPageCache::setCacheDirForTests(null);
	foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: array() as $f) { if (is_file($f)) @unlink($f); }
	@rmdir($dir);
});
$admin = make_user('StaticCacheAdmin', 10);
$open = function (array $post = array()) use ($dir, $admin): array {
	$request = array('uri' => '/admin/admin_static_cache', 'user' => (int)$admin->key, 'level' => 10,
		'code' => 'StaticPageCache::setCacheDirForTests(' . var_export($dir, true) . ');'
			. 'require PathHelper::getIncludePath("adm/admin_static_cache.php");');
	return harness_page_in_child('', $request + ($post ? array('post' => $post) : array()));
};
$entry = function (string $path) use ($dir): string {
	StaticPageCache::setCacheDirForTests($dir);
	foreach (StaticPageCache::listEntries() as $e) {
		if ($e['url'] === $path) return $e['status'] . ($e['by_admin'] ? ' by admin' : '');
	}
	return 'none';
};
$html = '<!DOCTYPE html><html><head><title>x</title></head><body>x</body></html>';
StaticPageCache::setCacheDirForTests($dir);
StaticPageCache::createCache('/mine', array(), $html, array());
StaticPageCache::createCache('/other', array(), $html, array());

section('Mark as Non-Cacheable');
list($page, , $err) = $open(array('action' => 'mark_nostatic', 'url' => '/mine'));
check($entry('/mine') === 'nostatic by admin', 'marks the page, as an admin', $entry('/mine') . ' ' . substr($err, 0, 300));
list($page, $status, $err) = $open();
check($status === 200 && strpos($page, 'Not Cacheable (set by an admin)') !== false && strpos($page, '/other') !== false,
	'the page lists the mark as an admin\'s, beside what is cached', $status . ' ' . substr($err, 0, 300));
$open(array('action' => 'invalidate_url', 'url' => '/mine'));
check($entry('/mine') === 'nostatic by admin', 'Invalidate leaves the mark', $entry('/mine'));
$open(array('action' => 'clear_all'));
check($entry('/mine') === 'nostatic by admin' && !file_exists($dir . '/other.html'), 'Clear All Cache leaves it, and drops the saved pages', $entry('/mine'));
list($page) = $open(array('action' => 'mark_nostatic', 'url' => '/mine?utm_source=x'));
check($entry('/mine?utm_source=x') === 'none' && strpos($page, 'Not marked: /mine?utm_source=x') !== false, 'an address that cannot be marked says so');

$open(array('action' => 'mark_nostatic', 'url' => '/schedule/10:30'));
$open(array('action' => 'mark_nostatic', 'url' => ' /pricing '));
check($entry('/schedule/10:30') === 'nostatic by admin' && $entry('/pricing') === 'nostatic by admin' && $entry('/') === 'none',
	'an address ending in a time, or pasted with a space, marks that page and not the homepage', $entry('/schedule/10:30') . ', ' . $entry('/pricing') . ', ' . $entry('/'));

section('Delete');
StaticPageCache::setCacheDirForTests($dir);
StaticPageCache::markAsNostatic('/', array(), true);
$open(array('action' => 'delete_from_index', 'url' => '/schedule/10:30'));
check($entry('/schedule/10:30') === 'none' && $entry('/') === 'nostatic by admin', 'takes away the mark it is beside, and no other', $entry('/schedule/10:30') . ', ' . $entry('/'));
$open(array('action' => 'delete_from_index', 'url' => '/mine'));
check($entry('/mine') === 'none', 'takes the mark away', $entry('/mine'));

harness_finish();
