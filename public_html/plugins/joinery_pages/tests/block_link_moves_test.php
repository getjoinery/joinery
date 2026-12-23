<?php
/** @joinery-test
 * name: block_link_moves
 * tier: db
 * env: any
 * needs: []
 * covers: includes/PluginAddressMoves.php
 */
/**
 * A link inside a page block's HTML follows a page that moved into its
 * plugin's area (PluginAddressMoves 1.7.0):
 *
 *  - a custom HTML block's link to an old address (/product/{link}) is
 *    rewritten to the address under the area's word, and a setting whose
 *    whole value is an old address still is;
 *  - text that only mentions an old address is left alone;
 *  - a site that had the moves before the blocks' HTML was read (stamp 5)
 *    has every move run over its blocks once more;
 *  - a site holding the newest stamp has nothing rewritten again.
 *
 * The blocks are written on the test database (harness_test_mode).
 *
 * @version 1.2 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.1 - a newer stamp than the blocks' HTML pass is allowed (email_lists adoption, stamp 7)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

if (!PluginAreas::declared('store') || !class_exists('PageContent')) {
	harness_skip('block links follow a moved page', 'the store or pages plugin is not on here');
	harness_finish();
}

$suffix = bin2hex(random_bytes(3));

/** A custom HTML block holding these settings, removed when the test ends. */
$make_block = function (array $config) use ($suffix): PageContent {
	static $n = 0;
	$block = new PageContent(NULL);
	$block->set('pac_location_name', 'harnesstest-blm-' . $suffix . '-' . (++$n));
	$block->set('pac_title', harness_fixture_name('block links'));
	$block->set('pac_config', $config);
	$block->save();
	$block->load();
	harness_register_model('PageContent', (int)$block->key);
	return $block;
};

/** The block's settings as stored now. */
$config_of = function (PageContent $block): array {
	$fresh = new PageContent($block->key, TRUE);
	$config = $fresh->get('pac_config');
	return is_array($config) ? $config : (array)json_decode((string)$config, true);
};

$products = PluginAreas::areaPath('store', 'products');
$checkout = PluginAreas::areaPath('store', 'cart', 'checkout');

check((int)PluginAddressMoves::STAMP >= PluginAddressMoves::BLOCK_HTML_STAMP,
	'a site at the newest stamp has had the blocks\' HTML read');

section('A site from before the blocks\' HTML was read (stamp 5)');
$html_block = $make_block(array(
	'html' => '<p><a class="btn" href="/product/founder-licence">Become a founder</a> or see /product/founder-licence</p>',
	'button_url' => '/checkout',
));
$changed = PluginAddressMoves::run(5);
$config = $config_of($html_block);
check(strpos((string)$config['html'], 'href="' . $products . '/founder-licence"') !== false,
	'a link inside the HTML goes to the address under the products word', (string)$config['html']);
check(strpos((string)$config['html'], 'or see /product/founder-licence') !== false,
	'text that only mentions the old address is left alone', (string)$config['html']);
check(($config['button_url'] ?? '') === $checkout, 'a setting whose whole value is an old address is rewritten too', (string)($config['button_url'] ?? ''));
check(($changed['pac_page_contents.pac_config'] ?? 0) >= 1, 'the run reports the blocks it changed', json_encode($changed));

$before = json_encode($config_of($html_block));
PluginAddressMoves::run(5);
check(json_encode($config_of($html_block)) === $before, 'a second run leaves a rewritten block as it is');

section('A site holding the newest stamp');
$later = $make_block(array('html' => '<a href="/product/standard-business-licence">Buy</a>'));
PluginAddressMoves::run((int)PluginAddressMoves::STAMP);
check(($config_of($later)['html'] ?? '') === '<a href="/product/standard-business-licence">Buy</a>',
	'has nothing rewritten again', (string)($config_of($later)['html'] ?? ''));

harness_finish();
