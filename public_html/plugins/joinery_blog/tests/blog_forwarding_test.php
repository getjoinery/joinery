<?php
/** @joinery-test
 * name: blog_forwarding
 * tier: db
 * env: any
 * needs: []
 * covers: includes/PluginAddressMoves.php
 */
/**
 * When the blog moved into the Joinery Blog plugin, a post's old address
 * (/post/{slug}) and the old feed (/rss20_feed) were kept working by
 * forwarding rows in url_urls (specs/blog_plugin.md §5), written once by
 * PluginAddressMoves after the words are assigned:
 *
 *  - a 301 row for each post there was, to its address under the blog word,
 *    and one for the feed, each stored without its leading slash, as the
 *    router asks for it;
 *  - a second run writes no row again;
 *  - an address an admin already forwards is left alone;
 *  - a post written later gets no row (it never had the old address);
 *  - on this site, the old addresses answer 301.
 *
 * The rows are written on the test database (harness_test_mode), and the
 * plugin's state and urls_active there are put back when it ends.
 *
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
require_once(__DIR__ . '/../../../tests/lib/test_plugins.php');
harness_boot();

$NAME = 'joinery_blog';
$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');
$site_has_blog = PluginHelper::isPluginActive($NAME);

/** Run the child router; answers its status. */
function bf_child_status(string $child, string $path): int {
	$cmd = harness_child_php() . ' ' . escapeshellarg($child) . ' route ' . escapeshellarg($path);
	$proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	return preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0;
}

harness_hold_test_plugins();
harness_test_mode();
PluginHelper::forgetActiveSet();
$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$row = Plugin::get_by_plugin_name($NAME);
$had_row = (bool)$row;
$was_active = $had_row && $row->is_active();
$urls_was = (string)Globalvars::get_instance()->get_setting('urls_active', true, true);
$suffix = bin2hex(random_bytes(3));
$incoming_like = 'post/bf-' . $suffix . '%';
$admin_from = 'post/bf-' . $suffix . '-admin';

harness_defer(function () use ($manager, $db, $NAME, $had_row, $was_active, $urls_was, $incoming_like) {
	$db->prepare('DELETE FROM url_urls WHERE url_incoming LIKE ?')->execute(array($incoming_like));
	if ((string)Globalvars::get_instance()->get_setting('urls_active', true, true) !== $urls_was) {
		Setting::put('urls_active', $urls_was);
	}
	if ($had_row) {
		if ($was_active && !PluginHelper::isPluginActive($NAME)) {
			$manager->activate($NAME);
		} elseif (!$was_active && PluginHelper::isPluginActive($NAME)) {
			$manager->deactivate($NAME);
		}
		return;
	}
	if (PluginHelper::isPluginActive($NAME)) {
		$manager->deactivate($NAME);
	}
	$db->prepare('DELETE FROM pil_plugin_install_ledger WHERE pil_plugin = ?')->execute(array($NAME));
	$db->prepare('DELETE FROM plm_plugin_migrations WHERE plm_plugin_name = ?')->execute(array($NAME));
	$db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($NAME));
});

$error = '';
try {
	if (!$had_row || Plugin::get_by_plugin_name($NAME)->is_uninstalled()) {
		$manager->install($NAME, false);
	}
	if (!PluginHelper::isPluginActive($NAME)) {
		$manager->activate($NAME);
	}
} catch (Exception $e) {
	$error = $e->getMessage();
}
check($error === '' && PluginHelper::isPluginActive($NAME), 'the plugin is on', $error);
PluginAreas::forget();
$base = PluginAreas::areaPath($NAME, 'blog');

/** A post with this slug, removed when the test ends. */
$make_post = function (string $slug): Post {
	$author = make_user('BlogFwd', 5);
	$post = new Post(NULL);
	$post->set('pst_title', harness_fixture_name('forwarding ' . $slug));
	$post->set('pst_link', $slug);
	$post->set('pst_usr_user_id', (int)$author->key);
	$post->set('pst_body', 'Body');
	$post->save();
	$post->load();
	harness_register_model('Post', (int)$post->key);
	return $post;
};

/** The forwarding row the router would find for an incoming address, or null. */
$forward_of = function (string $incoming): ?array {
	$urls = new MultiUrl(array('deleted' => false, 'incoming' => $incoming), NULL, 1, 0, 'AND');
	if (!count($urls)) {
		return null;
	}
	$url = $urls->get(0);
	return array('to' => $url->get('url_redirect_url'), 'type' => (int)$url->get('url_type'));
};

section('The first run forwards every post there was, and the feed');
$old = $make_post('bf-' . $suffix . '-old');
$make_post('bf-' . $suffix . '-admin');
$admin = new Url(NULL);
$admin->set('url_incoming', $admin_from);
$admin->set('url_redirect_url', '/somewhere-the-admin-chose');
$admin->set('url_type', 302);
$admin->save();
$admin->load();
harness_register_model('Url', (int)$admin->key);
$feed_before = $forward_of('rss20_feed');

$changed = PluginAddressMoves::run(2);
check(($changed['url_urls.forwards'] ?? 0) >= 1, 'the run reports the rows it wrote', json_encode($changed));
$f = $forward_of('post/' . $old->get('pst_link'));
check($f === array('to' => $base . '/post/' . $old->get('pst_link'), 'type' => 301),
	'an old post address forwards, 301, to its address under the blog word', json_encode($f));
$f = $forward_of('rss20_feed');
if ($feed_before === null) {
	// The run's own feed row goes when the test ends.
	harness_defer(function () use ($db) { $db->exec("DELETE FROM url_urls WHERE url_incoming = 'rss20_feed'"); });
}
check($feed_before !== null || $f === array('to' => $base . '/rss20_feed', 'type' => 301),
	'the old feed forwards to the blog\'s feed', json_encode($f));
check($forward_of($admin_from) === array('to' => '/somewhere-the-admin-chose', 'type' => 302),
	'an address an admin already forwards is left alone');
check((int)$db->query("SELECT count(*) FROM url_urls WHERE url_incoming LIKE '/%'")->fetchColumn() === 0,
	'no row is stored with a leading slash, which the router would never find');
check((string)Globalvars::get_instance()->get_setting('urls_active', true, true) === '1', 'forwarding is switched on');

section('A second run writes nothing');
// This run's own posts and the feed: another suite can write a post on the same database meanwhile.
$count = function () use ($db, $incoming_like): int {
	$q = $db->prepare("SELECT count(*) FROM url_urls WHERE url_incoming LIKE ? OR url_incoming = 'rss20_feed'");
	$q->execute(array($incoming_like));
	return (int)$q->fetchColumn();
};
$before = $count();
$again = PluginAddressMoves::run(2);
check($before >= 3 && $count() === $before, 'no row is written twice', $before . ' -> ' . $count() . ' ' . json_encode($again));

section('A later post gets no row');
$new = $make_post('bf-' . $suffix . '-new');
check($forward_of('post/' . $new->get('pst_link')) === null, 'a post written after the move has no old address to forward');
check($new->get_url() === $base . '/post/' . $new->get('pst_link'), 'its address is under the blog word');

section('On this site, the old addresses answer 301');
DbConnector::get_instance()->close_test_mode();
$site_feed = $site_has_blog ? $forward_of('rss20_feed') : null;
DbConnector::get_instance()->set_test_mode();
if ($site_feed === null) {
	harness_skip('the old feed answers 301', 'this site has no blog forwarding rows');
} else {
	check(bf_child_status($child, '/rss20_feed') === 301, 'the old feed address answers 301');
}

harness_finish();
