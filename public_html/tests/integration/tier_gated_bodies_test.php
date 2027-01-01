<?php
/** @joinery-test
 * name: tier_gated_bodies
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 240
 * covers: [public_html/plugins/joinery_blog/views/*.php, public_html/plugins/joinery_blog/data/posts_class.php, public_html/plugins/joinery_pages/views/page.php, public_html/plugins/event_manager/views/event.php, public_html/plugins/event_manager/logic/event_logic.php, public_html/plugins/store/views/product*.php, public_html/plugins/store/logic/product_logic.php, public_html/theme/**joinery_blog/views/*.php, public_html/theme/**joinery_pages/views/page.php, public_html/theme/scrolldaddy/plugins/store/views/product.php, public_html/theme/getjoinery/views/page_marketing.php, public_html/includes/tier_gate_prompt.php]
 */
/**
 * What a post, a page, an event or a product keeps for a subscription tier is
 * on none of its public pages for someone without it: not in the page, not in
 * the description search engines read, not in a list's excerpt, on the site's
 * own pages and on every theme's copy of them. In its place stands the offer
 * to sign in or upgrade.
 *
 * Also held here:
 *  - a date of a recurring event with no record of its own is kept for the
 *    series' tier;
 *  - a product kept for a tier is not bought without it: no form, and a form
 *    sent anyway adds nothing to the cart;
 *  - a page showing the offer is never kept as a copy, as the gate may lift by
 *    itself after its delay.
 *
 * Each page is rendered in a child process, signed out
 * (fixtures/route_in_child.php), first open and then gated: the open render is
 * what shows the body would be there.
 *
 * Run: php tests/integration/tier_gated_bodies_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();

$run = bin2hex(random_bytes(3));
$secret = 'TIERBODY' . $run;
$body = '<p>' . $secret . ' is what members read.</p>';
$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');
$base_settings = array('blog_active=1', 'events_active=1', 'products_active=1', 'page_contents_active=1', 'products_list_items_active=1', 'theme_template=default');

/** The page at $path as a visitor gets it. */
$render = function (string $path, array $settings = array()) use ($child, $base_settings): string {
	$cmd = harness_child_php() . ' ' . escapeshellarg($child) . ' route ' . escapeshellarg(ltrim($path, '/'));
	foreach (array_merge($base_settings, $settings) as $s) {
		$cmd .= ' ' . escapeshellarg($s);
	}
	return (string)shell_exec($cmd . ' 2>/dev/null');
};
/** The page open, then kept for a tier: the body is there first, and then the offer is, and nothing of the body. */
$gated = function (string $what, $record, string $column, string $path, array $settings = array(), bool $prompt = true) use ($render, $secret) {
	$set = function ($level) use ($record, $column) { $record->set($column, $level); $record->save(); $record->load(); };
	$set(null);
	$open = $render($path, $settings);
	check(substr_count($open, $secret) >= 1, "$what: open, the text is there", strlen($open) . ' bytes');
	$set(987);
	$html = $render($path, $settings);
	check(strpos($html, $secret) === false && strlen($html) > 500, "$what: kept for a tier, no part of it is", strlen($html) . ' bytes, ' . substr_count($html, $secret) . ' times: '
		. mb_substr(trim(preg_replace('/\s+/', ' ', (string)strstr(substr($html, max(0, (int)strpos($html, $secret) - 80)), '<'))), 0, 160));
	if ($prompt) {
		check(substr_count($html, 'class="tier-gate-prompt"') === 1, "$what: the offer stands in its place", substr_count($html, 'class="tier-gate-prompt"') . ' prompts');
	}
};
$has_theme = function (string $theme): bool { return is_dir(PathHelper::getIncludePath('theme/' . $theme)); };

section('A post');
if (PluginHelper::isPluginActive('joinery_blog')) {
	$author = make_user('TgAuthor');
	$post = new Post(NULL);
	$post->set('pst_title', harness_fixture_name('tier post'));
	$post->set('pst_link', 'harnesstest-tier-post-' . $run);
	$post->set('pst_body', $body);
	$post->set('pst_usr_user_id', $author->key);
	$post->set('pst_is_published', true);
	$post->set('pst_is_on_homepage', true);
	$post->set('pst_is_pinned', true);
	$post->set('pst_published_time', gmdate('Y-m-d H:i:s'));
	$post->save();
	$post->load();
	harness_register_model('Post', $post->key);
	$blog = PluginAreas::pagePath('joinery_blog', 'blog', 'blog');
	foreach (array('default', 'phillyzouk-html5', 'galactictribune-html5', 'jeremytunnell-html5') as $theme) {
		if (!$has_theme($theme) && $theme !== 'default') {
			harness_skip($theme, 'theme not on this deployment');
			continue;
		}
		$gated("post page, $theme", $post, 'pst_tier_min_level', $post->get_url(), array('theme_template=' . $theme));
		$gated("blog list, $theme", $post, 'pst_tier_min_level', $blog, array('theme_template=' . $theme), false);
	}
	$html = $render($post->get_url(), array('tier_gate_preview_length=8'));
	check(strpos($html, 'TIERBODY&hellip;') !== false && strpos($html, $secret) === false, 'with a preview length set, the page shows that much');
	check($post->bodyExcerpt(300) === '' , 'the excerpt a list shows is empty with no preview length');
	harness_set_setting_mem('tier_gate_preview_length', '8');
	check($post->bodyExcerpt(300) === 'TIERBODY…', 'and as long as the preview with one', $post->bodyExcerpt(300));
	harness_set_setting_mem('tier_gate_preview_length', '0');

	// 'Make public after': the tier is asked until that many hours after publishing.
	$post->set('pst_published_time', gmdate('Y-m-d H:i:s', time() - 7200));
	foreach (array(3 => false, 1 => true) as $hours => $opens) {
		$post->set('pst_tier_public_after_hours', $hours);
		$post->save();
		$post->load();
		check((strpos($render($post->get_url()), $secret) !== false) === $opens,
			"published two hours ago and public after $hours: " . ($opens ? 'everyone reads it' : 'still kept'));
	}
} else {
	harness_skip('post', 'the blog is not on here');
}

section('A page');
if (PluginHelper::isPluginActive('joinery_pages')) {
	$block = new PageContent(NULL);
	$block->set('pac_location_name', 'harnesstest-tier-' . $run);
	$block->set('pac_title', harness_fixture_name('tier block'));
	$type = (new MultiComponent(array('com_type_key' => 'custom_html')))->first();
	if (!$type) {   // a database with no content has no block types
		$type = new Component(NULL);
		foreach (array('com_type_key' => 'custom_html', 'com_title' => 'Custom HTML', 'com_template_file' => 'views/components/custom_html.php', 'com_is_active' => true) as $k => $v) { $type->set($k, $v); }
		$type->save();
		harness_register_model('Component', $type->key);
	}
	$block->set('pac_com_component_id', $type->key);
	$block->set('pac_config', array('html' => $body));
	$block->set('pac_body', $body);
	$block->save();
	$block->load();
	harness_register_model('PageContent', $block->key);
	$page = new Page(NULL);
	$page->set('pag_title', harness_fixture_name('tier page'));
	$page->set('pag_link', 'harnesstest-tier-page-' . $run);
	$page->set('pag_published_time', gmdate('Y-m-d H:i:s'));
	$page->set('pag_component_layout', array((int)$block->key));
	$page->save();
	$page->load();
	harness_register_model('Page', $page->key);
	foreach (array('default', 'xandyliberato-html5', 'scrolldaddy') as $theme) {
		if (!$has_theme($theme) && $theme !== 'default') {
			harness_skip($theme, 'theme not on this deployment');
			continue;
		}
		$gated("page, $theme", $page, 'pag_tier_min_level', $page->get_url(), array('theme_template=' . $theme));
	}
	if ($has_theme('getjoinery')) {
		harness_set_setting_mem('theme_template', 'getjoinery');   // whose template it is: a page names only one its site has
		$page->set('pag_template', 'page_marketing');
		$gated('page, getjoinery\'s full-width template', $page, 'pag_tier_min_level', $page->get_url(), array('theme_template=getjoinery'));
	}
} else {
	harness_skip('page', 'pages are not on here');
}

section('An event, and the dates of a recurring one');
if (PluginHelper::isPluginActive('event_manager')) {
	$start = new DateTime('tomorrow 18:00', new DateTimeZone('UTC'));
	$event = new Event(NULL);
	foreach (array('evt_name' => harness_fixture_name('tier event'), 'evt_link' => 'harnesstest-tier-event-' . $run, 'evt_timezone' => 'UTC',
		'evt_start_time' => $start->format('Y-m-d H:i:s'), 'evt_start_time_local' => $start->format('Y-m-d H:i:s'),
		'evt_end_time' => $start->format('Y-m-d 19:00:00'), 'evt_end_time_local' => $start->format('Y-m-d 19:00:00'),
		'evt_status' => Event::STATUS_ACTIVE, 'evt_visibility' => Event::VISIBILITY_PUBLIC, 'evt_description' => $body) as $k => $v) {
		$event->set($k, $v);
	}
	$event->save();
	$event->load();
	harness_register_row('evt_events', 'evt_event_id', $event->key);
	$gated('event page', $event, 'evt_tier_min_level', Event::page_url($event));
	$event->set('evt_recurrence_type', 'daily');
	$event->set('evt_recurrence_interval', 1);
	$gated('a date of a recurring event', $event, 'evt_tier_min_level', Event::page_url($event, (clone $start)->modify('+2 days')->format('Y-m-d')));
	check(strpos($render(PluginHelper::url('event_manager', 'events', 'events')), $secret) === false, 'the events list shows none of it');

	// The edit form saves it (admin_event_edit_logic).
	$_SESSION['usr_user_id'] = (int)make_user('TgAdmin', 10)->key;
	$_SESSION['loggedin'] = true;
	$_SESSION['permission'] = 10;
	$form = array_fill_keys(array('evt_short_description', 'evt_fil_file_id', 'evt_usr_user_id_leader', 'evt_max_signups', 'evt_loc_location_id'), '')
		+ array('evt_is_accepting_signups' => '0', 'edit_primary_key_value' => $event->key, 'evt_name' => $event->get('evt_name'), 'evt_link' => $event->get('evt_link'), 'evt_description' => $body);
	$save = function (array $extra) use ($form, $event) {
		harness_call_logic('plugins/event_manager/admin/logic/admin_event_edit_logic.php', 'admin_event_edit_logic', $extra + $form);
		$event->load();
		return array($event->get('evt_tier_min_level'), $event->get('evt_tier_public_after_hours'));
	};
	$got = $save(array('evt_tier_min_level' => '20', 'evt_tier_public_after_hours' => '72'));
	check($got == array(20, 72), 'the edit form stores the level and the delay', json_encode($got));
	$got = $save(array());
	check($got == array(20, 72), 'a form without them keeps them', json_encode($got));
	$got = $save(array('evt_tier_min_level' => '', 'evt_tier_public_after_hours' => ''));
	check($got === array(null, null), 'left empty, there is no gate', json_encode($got));
	$_SESSION = array();
} else {
	harness_skip('event', 'events are not on here');
}

section('A product');
if (PluginHelper::isPluginActive('store')) {
	$product = new Product(NULL);
	$product->set('pro_name', harness_fixture_name('tier product'));
	$product->set('pro_link', 'harnesstest-tier-product-' . $run);
	$product->set('pro_description', $body);
	$product->set('pro_is_active', true);
	$product->save();
	$product->load();
	harness_register_model('Product', $product->key);
	$version = new ProductVersion(NULL);
	$version->set('prv_pro_product_id', $product->key);
	$version->set('prv_version_name', 'one');
	$version->set('prv_version_price', '0.00');
	$version->set('prv_status', 1);
	$version->set('prv_price_type', 'single');
	$version->save();
	$version->load();
	harness_register_model('ProductVersion', $version->key);
	foreach (array('default', 'scrolldaddy') as $theme) {
		if (!$has_theme($theme) && $theme !== 'default') {
			harness_skip($theme, 'theme not on this deployment');
			continue;
		}
		$gated("product page, $theme", $product, 'pro_tier_min_level', $product->get_url(), array('theme_template=' . $theme));
		check(strpos($render($product->get_url(), array('theme_template=' . $theme)), 'Add to Cart</button>') === false, "product page, $theme: no form to buy it");
	}
	$gated('products list', $product, 'pro_tier_min_level', StoreAddress::get('products', 'products'), array(), false);
	check(PublicRows::heldBack($product, SessionControl::get_instance())['fields'] === array_fill_keys(array_merge(array('pro_description'), Product::$held_fields), null),
		'the API holds it back as the page does');

	$cart_count = function () { return count(ShoppingCart::current()->items); };
	$send = function () use ($product, $version) {
		return harness_call_logic('plugins/store/logic/product_logic.php', 'product_logic',
			array('product_id' => $product->key, 'product_version' => $version->key, 'btn_submit' => 'Add to Cart'));
	};
	harness_set_setting_mem('products_active', '1');
	harness_set_setting_mem('checkout_type', 'none');
	$before = $cart_count();
	$result = $send();
	check($cart_count() === $before && empty($result->redirect), 'a form sent anyway adds nothing', ($cart_count() - $before) . ' lines added');
	$product->set('pro_tier_min_level', null);
	$product->save();
	$result = $send();
	check($cart_count() === $before + 1 && !empty($result->redirect), 'with no gate the same form adds it',
		($cart_count() - $before) . ' lines added; ' . json_encode(array($result->error, $result->data['form_error'] ?? null, $result->data['tier_access'] ?? null)));
	ShoppingCart::current()->clear_cart();
} else {
	harness_skip('product', 'the store is not on here');
}

section('A page with the offer on it is not kept as a copy');
require_once(PathHelper::getIncludePath('includes/tier_gate_prompt.php'));
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64)';   // a browser: no copy is kept for anything else
$before = StaticPageCache::shouldCache('/harnesstest-tier', array(), '<html></html>');
ob_start();
render_tier_gate_prompt(array('allowed' => false, 'reason' => 'not_logged_in', 'required_level' => 987, 'user_level' => null, 'required_tier' => null));
ob_end_clean();
check($before === true && StaticPageCache::shouldCache('/harnesstest-tier', array(), '<html></html>') === false, 'drawing it leaves the response out of the page cache');

harness_finish();
