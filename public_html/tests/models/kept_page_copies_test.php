<?php
/** @joinery-test
 * name: kept_page_copies
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/SystemBase.php, public_html/includes/StaticPageCache.php, public_html/data/seo_page_metadata_class.php, public_html/data/videos_class.php, public_html/data/entity_photos_class.php, public_html/plugins/joinery_pages/data/pages_class.php, public_html/plugins/joinery_blog/data/posts_class.php, public_html/plugins/joinery_blog/data/comments_class.php, public_html/plugins/store/data/products_class.php, public_html/plugins/store/data/product_versions_class.php, public_html/plugins/event_manager/data/events_class.php, public_html/plugins/event_manager/data/event_sessions_class.php]
 */
/**
 * A record that visitors can see leaves no kept copy of the pages it shows on
 * when it is saved, unpublished, renamed or deleted: its own page, whatever
 * query the copy was asked for with, its list, and the homepage
 * (SystemBase::kept_page_roots(), drop_kept_pages()).
 *
 * @version 1.2 - a page's search settings (SeoPageMetadata) leave no kept copy of that page
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir('kept_page_copies') . '/run-' . getmypid();
StaticPageCache::setCacheDirForTests($scratch);
$kept_uri = $_SERVER['REQUEST_URI'] ?? null;
$mark = bin2hex(random_bytes(4));

/** Keep a copy of each address, '?ref=x' among them; what is kept of them after. */
$keep = function (array $addresses) {
	foreach ($addresses as $address) {
		parse_str((string)parse_url($address, PHP_URL_QUERY), $params);
		$_SERVER['REQUEST_URI'] = $address;
		StaticPageCache::createCache(parse_url($address, PHP_URL_PATH), $params, '<html><body>the old page</body></html>');
	}
};
$left = function (array $addresses) {
	return array_values(array_filter($addresses, function ($address) {
		parse_str((string)parse_url($address, PHP_URL_QUERY), $params);
		return StaticPageCache::checkCache(parse_url($address, PHP_URL_PATH), $params) !== false;
	}));
};
$elsewhere = '/harness-elsewhere-' . $mark;

$owner = make_user('KeptCopies', 10);
$makes = array(
	'Video' => array(null, 'vid', function ($r) use ($owner) { $r->set('vid_usr_user_id', $owner->key); }),
	'Post' => array('joinery_blog', 'pst', function ($r) use ($owner) { $r->set('pst_body', 'x'); $r->set('pst_usr_user_id', $owner->key); }),
	'Product' => array('store', 'pro', function ($r) { $r->set('pro_description', 'x'); }),
	'Event' => array('event_manager', 'evt', function ($r) { $r->set('evt_description', 'x'); }),
	'Page' => array('joinery_pages', 'pag', function ($r) use ($owner) { $r->set('pag_usr_user_id', $owner->key); }),
);
$kept = array();
foreach ($makes as $class => list($plugin, $prefix, $fill)) {
	section($class);
	if ($plugin !== null && !PluginHelper::isPluginActive($plugin)) {
		check((new Video(NULL))->kept_page_roots() === array('/video'), $plugin . ' is off here: nothing to look at');
		continue;
	}
	$make = function (string $link) use ($class, $prefix, $fill) {
		$record = new $class(NULL);
		$title = in_array($prefix, array('pro', 'evt'), true) ? $prefix . '_name' : $prefix . '_title';
		$record->set($title, harness_fixture_name('kept copies'));
		$record->set($prefix . '_link', $link);
		$fill($record);
		$record->save();
		harness_register_model($class, $record->key);
		return $record;
	};
	$record = $make('harnesstest-kept-' . $mark);
	$kept[$class] = $record;
	$page = $record->get_url();
	$list = $record->kept_page_roots()[0];
	$pages = array($page, $page . '?ref=x', $list, '/');

	$keep(array_merge($pages, array($elsewhere)));
	check($left($pages) === $pages, "its page, the page with a query, $list and / are kept", json_encode($left($pages)));
	$column = $prefix . '_is_published';
	$record = new $class($record->key, TRUE);
	if (array_key_exists($column, $class::$field_specifications)) {
		$record->set($column, false);
	} else {
		$record->set($prefix . '_link', 'harnesstest-kept-' . $mark); // a save with nothing changed
	}
	$record->save();
	check($left($pages) === array(), 'a save leaves none of them', json_encode($left($pages)));

	$keep($pages);
	$record = new $class($record->key, TRUE);
	$record->set($prefix . '_link', 'harnesstest-renamed-' . $mark);
	$record->save();
	check($left($pages) === array() && $record->get_url() !== $page, 'a changed link leaves nothing at the old address', json_encode($left($pages)));

	$page = $record->get_url();
	$pages = array($page, $page . '?ref=x', $list, '/');
	$keep($pages);
	(new $class($record->key, TRUE))->soft_delete();
	check($left($pages) === array(), 'nor does the trash', json_encode($left($pages)));
	$keep($pages);
	(new $class($record->key, TRUE))->permanent_delete();
	check($left($pages) === array(), 'nor a delete for good', json_encode($left($pages)));
	check($left(array($elsewhere)) === array($elsewhere), 'a page elsewhere stays kept through it all');

	$record = $make('harnesstest-again-' . $mark);
	$kept[$class] = $record;
}

section('The search settings of a page');
foreach (array('/harness-seo-' . $mark => '/harness-seo-' . $mark, '/harness seo ' . $mark => '/harness%20seo%20' . $mark,
	'/harness-caps-' . $mark => '/Harness-CAPS-' . $mark) as $path => $page) {
	$pages = array($page, $page . '?ref=x');
	$keep(array_merge($pages, array($elsewhere)));
	$row = new SeoPageMetadata(NULL);
	$row->set('spm_path', $path);
	$row->save();
	harness_register_model('SeoPageMetadata', $row->key);
	$keep($pages);
	$row = new SeoPageMetadata($row->key, TRUE);
	$row->set('spm_noindex', true);
	$row->save();
	check($left($pages) === array(), "$page: hiding it from search engines leaves no kept copy", json_encode($left($pages)));
	$keep($pages);
	(new SeoPageMetadata($row->key, TRUE))->soft_delete();
	check($left($pages) === array() && $left(array($elsewhere)) === array($elsewhere), 'nor does deleting the settings; a page elsewhere stays kept', json_encode($left($pages)));
}

section('A record shown on another\'s page');
$parts = array(
	'Comment' => array('Post', function ($post) {
		$c = new Comment(NULL);
		$c->set('cmt_pst_post_id', $post->key); $c->set('cmt_body', 'x'); $c->set('cmt_author_name', 'Goes with its post'); $c->set('cmt_is_approved', true);
		return $c;
	}),
	'ProductVersion' => array('Product', function ($product) {
		$v = new ProductVersion(NULL);
		$v->set('prv_pro_product_id', $product->key); $v->set('prv_version_name', 'Goes with its product'); $v->set('prv_version_price', 5); $v->set('prv_price_type', 'single'); $v->set('prv_status', 1);
		return $v;
	}),
	'EventSession' => array('Event', function ($event) {
		$s = new EventSession(NULL);
		$s->set('evs_evt_event_id', $event->key); $s->set('evs_title', 'Goes with its event');
		return $s;
	}),
);
foreach ($parts as $class => list($parent, $make)) {
	if (!isset($kept[$parent])) {
		continue;
	}
	$pages = array($kept[$parent]->get_url(), $kept[$parent]->kept_page_roots()[0], '/');
	$keep($pages);
	$part = $make($kept[$parent]);
	$part->save();
	harness_register_model($class, $part->key);
	check($left($pages) === array(), "a new $class leaves no kept copy of its $parent", json_encode($left($pages)));
	$keep($pages);
	(new $class($part->key, TRUE))->permanent_delete();
	check($left($pages) === array(), 'nor does deleting it', json_encode($left($pages)));
}
$photo = new EntityPhoto(NULL);
check($photo->kept_page_roots() === array(), 'a photo of nothing names no page');
if (isset($kept['Event'])) {
	$photo->set('eph_entity_type', 'event');
	check($photo->kept_page_roots() === $kept['Event']->kept_page_roots(), 'a photo of an event names the events');
}
check($owner->kept_page_roots() === array(), 'a record no visitor sees names none');

section('A save taken back');
$db = DbConnector::get_instance()->get_db_link();
$video = $kept['Video'];
$pages = array($video->get_url(), '/');
$keep($pages);
$db->beginTransaction();
$video = new Video($video->key, TRUE);
$video->set('vid_title', harness_fixture_name('never'));
$video->save();
$db->rollBack();
check($left($pages) === array(), 'only costs the pages a rebuild', json_encode($left($pages)));
check((new Video($video->key, TRUE))->get('vid_title') === harness_fixture_name('kept copies'), 'and the record is as it was');

if ($kept_uri === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $kept_uri; }
StaticPageCache::setCacheDirForTests(null);
array_map('unlink', array_merge(glob($scratch . '/*') ?: array(), glob($scratch . '/.index.lock') ?: array()));
@rmdir($scratch);

harness_finish();
