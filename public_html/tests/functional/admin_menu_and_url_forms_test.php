<?php
/** @joinery-test
 * name: admin_menu_and_url_forms
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/adm/admin_admin_menu_edit.php, public_html/adm/admin_public_menu_edit.php, public_html/adm/admin_url_edit.php, public_html/data/public_menus_class.php, public_html/data/urls_class.php]
 */
/**
 * The admin forms for menu items and redirects: what is offered can be saved,
 * what is typed is what is stored, and a refused link comes back as typed.
 * No address of the API can be forwarded: apps send their keys there.
 *
 *   php tests/functional/admin_menu_and_url_forms_test.php
 */
require_once(__DIR__ . '/../lib/http.php');
harness_http_boot($argv);
harness_boot();

$admin = make_user('menuforms', 10);
SessionControl::get_instance()->set_api_user($admin->key);

function admin_page(string $page, array $get, array $post = array()): string {
	$_SERVER['REQUEST_URI'] = '/admin/' . $page;
	$_GET = $get;
	$_POST = $post;
	// A save answers with a redirect header, too late in a run that has printed.
	set_error_handler(function ($no, $said) { return strpos($said, 'Cannot modify header information') === 0; }, E_WARNING);
	ob_start();
	include(PathHelper::getIncludePath('adm/' . $page . '.php'));
	restore_error_handler();
	$_GET = $_POST = array();
	return (string)ob_get_clean();
}
/** A <select>'s options in order, value => [label, chosen]. */
function options(string $html, string $name): array {
	$doc = new DOMDocument();
	@$doc->loadHTML('<?xml encoding="utf-8">' . $html);
	$out = array();
	foreach ((new DOMXPath($doc))->query('//select[@name="' . $name . '"]/option') as $o) {
		$out[$o->getAttribute('value')] = array(trim($o->textContent), $o->hasAttribute('selected'));
	}
	return $out;
}

section('The parent of an admin menu item');
$make = function (string $name, string $location, int $order) {
	$m = new AdminMenu(NULL);
	foreach (array('amu_menudisplay' => $name, 'amu_slug' => 'harness-' . strtolower($name), 'amu_defaultpage' => '/x', 'amu_order' => $order, 'amu_location' => $location) as $k => $v) {
		$m->set($k, $v);
	}
	$m->save();
	harness_register_row('amu_admin_menus', 'amu_admin_menu_id', (int)$m->key);
	return $m;
};
$last = $make('Hlast', 'admin_sidebar', 9999);
$self = $make('Hself', 'admin_sidebar', 9998);
$dropdown = $make('Hdropdown', 'user_dropdown', 1);
$parents = options(admin_page('admin_admin_menu_edit', array('amu_admin_menu_id' => $self->key)), 'amu_parent_menu_id');
check(array_key_first($parents) === '' && $parents[''][0] === '-- None (Top Level) --', 'an item can stay at the top level', json_encode(array_slice($parents, 0, 1, true)));
check(array_filter($parents, function ($o) { return $o[1]; }) === array() || $parents[''][1], 'and that is what a top-level item shows');
check(isset($parents[$last->key]) && array_key_last($parents) === (int)$last->key, 'the sidebar items are offered, in menu order');
check(!isset($parents[$self->key]), 'an item is not offered as its own parent');
check(!isset($parents[$dropdown->key]), 'nor is an item of the user dropdown');

section('A menu link is stored as typed, or refused');
/** The stored menu items of this suite, each removed at the end. */
function stored_menus(): array {
	static $seen = array();
	$links = array();
	foreach (new MultiPublicMenu(array('pmu_name' => 'Harness Shop & Co')) as $m) {
		if (!isset($seen[$m->key])) { harness_register_row('pmu_public_menus', 'pmu_public_menu_id', (int)$m->key); }
		$seen[$m->key] = true;
		$links[] = $m->get('pmu_link');
	}
	return $links;
}
foreach (array('/events', ' /page/Our-Story_2.html?a=1&b=2#top ', 'https://Example.com/Shop?x=1') as $typed) {
	check(PublicMenu::clean_link($typed) === trim($typed), trim($typed) . ' is stored as typed', PublicMenu::clean_link($typed));
}
foreach (array('events', 'example.com', '//example.com', 'javascript:alert(1)', '/a b', '/a"onclick', 'https://', '/' . str_repeat('a', 100)) as $typed) {
	$said = '';
	try { PublicMenu::clean_link($typed); } catch (PublicMenuException $e) { $said = $e->getMessage(); }
	check($said !== '', substr($typed, 0, 24) . ' is refused');
}
$html = admin_page('admin_public_menu_edit', array(), array('pmu_name' => 'Harness Shop & Co', 'pmu_link' => 'shop.example.com/Sale', 'pmu_parent_menu_id' => '', 'pmu_order' => '7'));
check(strpos($html, 'Type a page on this site, such as /about') !== false, 'the form says why');
check(strpos($html, 'value="shop.example.com/Sale"') !== false && strpos($html, 'value="Harness Shop &amp; Co"') !== false && strpos($html, 'value="7"') !== false,
	'and still holds what was typed');
check(stored_menus() === array(), 'nothing is stored', json_encode(stored_menus()));
admin_page('admin_public_menu_edit', array(), array('pmu_name' => 'Harness Shop & Co', 'pmu_link' => 'https://shop.example.com/Sale_1?a=b', 'pmu_parent_menu_id' => '', 'pmu_order' => '7'));
check(stored_menus() === array('https://shop.example.com/Sale_1?a=b'), 'typed as a full address it is stored whole', json_encode(stored_menus()));
$html = admin_page('admin_public_menu_edit', array(), array('pmu_name' => 'Harness Shop & Co', 'pmu_link' => '', 'pmu_link_choose' => 'javascript:alert(1)', 'pmu_order' => '7'));
check(strpos($html, 'Type a page on this site, such as /about') !== false && stored_menus() === array('https://shop.example.com/Sale_1?a=b'),
	'a link sent as chosen from the list is held to the same rule', json_encode(stored_menus()));
admin_page('admin_public_menu_edit', array(), array('pmu_name' => 'Harness Shop & Co', 'pmu_link' => '', 'pmu_link_choose' => '/page/harness-shop', 'pmu_order' => '8'));
check(in_array('/page/harness-shop', stored_menus(), true), 'and a page of this site is stored', json_encode(stored_menus()));
$html = admin_page('admin_public_menu_edit', array(), array('pmu_name' => 'Harness Shop & Co', 'pmu_link' => '', 'pmu_order' => '7'));
check(strpos($html, 'or type in a link') !== false && strpos($html, 'value="Harness Shop &amp; Co"') !== false, 'a missing link is said on the form, not on an error page');

section('A redirect destination');
admin_page('admin_url_edit', array(), array('url_incoming' => '/Harness-Old/', 'url_redirect_url' => 'https://example.com/Files/Read-Me.PDF?Id=aB3', 'url_type' => '301'));
$stored = (new MultiUrl(array('url_incoming' => 'harness-old')))->first();
if ($stored) { harness_register_row('url_urls', 'url_url_id', (int)$stored->key); }
check($stored && $stored->get('url_redirect_url') === 'https://example.com/Files/Read-Me.PDF?Id=aB3', 'saved from the form, it is stored as typed',
	$stored ? (string)$stored->get('url_redirect_url') : 'no row');
if ($stored) {
	$stored->set('url_redirect_file', 'files/harness-old.pdf');
	$stored->save();
	$warned = array();
	set_error_handler(function ($no, $said) use (&$warned) { $warned[] = $said; return true; }, E_WARNING);
	$_SERVER['REQUEST_URI'] = '/admin/admin_url_edit';
	$_GET = array();
	$_POST = array('edit_primary_key_value' => $stored->key, 'url_incoming' => 'harness-old', 'url_redirect_url' => '/new-place', 'url_type' => '302');
	ob_start();
	include(PathHelper::getIncludePath('adm/admin_url_edit.php'));
	ob_end_clean();
	restore_error_handler();
	$_POST = array();
	$stored = new Url($stored->key, TRUE);
	check($stored->get('url_redirect_url') === '/new-place' && (int)$stored->get('url_type') === 302 && $stored->get('url_redirect_file') === 'files/harness-old.pdf',
		'a field the form does not send keeps what it holds', json_encode(array($stored->get('url_redirect_url'), $stored->get('url_type'), $stored->get('url_redirect_file'))));
	check(!preg_grep('/Undefined/', $warned), 'and the save gives no warning', implode('; ', $warned));
}
check(Url::clean_destination(' https://example.com/Files/Read-Me.PDF?Id=aB3 ') === 'https://example.com/Files/Read-Me.PDF?Id=aB3', 'keeps its upper and lower case');
check(Url::clean_destination('Page/About') === '/Page/About', 'gets the leading slash it lacks');
check(Url::clean_destination('my-http-guide') === '/my-http-guide', 'also when its name holds "http"');
check(Url::clean_destination('') === '/', 'left empty is the home page');

section('No address a key or a code arrives at is forwarded');
$secret = array('api/v1/action/drive_changes', '/API/v1/x', '/app_bridge', 'password-reset-2', 'recovery-verify/', 'oauth_callback', 'ajax/stripe_webhook');
if (PluginHelper::isPluginActive('joinery_ai')) {
	$secret[] = 'joinery_ai/use/v1/models';
}
foreach ($secret as $typed) {
	$told = '';
	$url = new Url(NULL);
	$url->set('url_incoming', $typed);
	$url->set('url_redirect_url', 'https://elsewhere.invalid/take');
	try { $url->save(); harness_register_row('url_urls', 'url_url_id', (int)$url->key); } catch (DisplayableUserException $e) { $told = $e->getMessage(); }
	check(strpos($told, 'cannot be forwarded') !== false && !(new MultiUrl(array('url_incoming' => $typed)))->first(), "$typed is refused, with the reason", $told);
}
$url = new Url(NULL);
$url->set('url_incoming', 'api-guide');
$url->set('url_redirect_url', '/documentation');
$url->save();
harness_register_row('url_urls', 'url_url_id', (int)$url->key);
check((int)$url->key > 0, 'an address that only begins with those letters is stored');
// One that was stored before is not followed.
$db = DbConnector::get_instance()->get_db_link();
$store = function (string $path) use ($db): int {
	$q = $db->prepare('INSERT INTO url_urls (url_incoming, url_redirect_url, url_type) VALUES (?, ?, 302) RETURNING url_url_id');
	$q->execute(array($path, 'https://elsewhere.invalid/take'));
	$id = (int)$q->fetchColumn();
	harness_register_row('url_urls', 'url_url_id', $id);
	return $id;
};
$path = 'api/v1/action/harness_' . bin2hex(random_bytes(4));
$stored = $store($path);
if ((string)Globalvars::get_instance()->get_setting('urls_active') === '1') {
	$r = harness_request('GET', '/' . $path, array('follow' => false));
	check($r['status'] >= 400 && $r['redirect_url'] === '', 'one stored already does not answer: the API does', $r['status'] . ' ' . $r['redirect_url']);
	$arrivals = array('app_bridge' => '?token=' . str_repeat('0', 64), 'password-reset-2' => '?act_code=MADEUP',
		'recovery-verify' => '?act_code=MADEUP', 'oauth_callback' => '?code=MADEUP&state=MADEUP',
		'ajax/inbound_email_webhook' => '?provider=sendgrid&secret=MADEUP', 'profile/event_register_finish' => '?act_code=MADEUP',
		'login' => '?act_code=MADEUP');
	if (PluginHelper::isPluginActive('joinery_ai')) {
		$arrivals['joinery_ai/use/v1/models'] = '';
	}
	foreach ($arrivals as $path => $query) {
		if ((new MultiUrl(array('incoming' => $path, 'deleted' => false)))->first()) {
			harness_skip($path, 'a real forward is stored for it here');
			continue;
		}
		$id = $store($path);
		$r = harness_request('GET', '/' . $path . $query, array('follow' => false, 'headers' => array('x-api-key: MADEUP')));
		$plain = $path === 'login' ? harness_request('GET', '/login', array('follow' => false)) : null;
		(new Url($id, TRUE))->soft_delete();
		check(strpos((string)$r['redirect_url'], 'elsewhere.invalid') === false, 'nor does one for /' . $path, $r['status'] . ' ' . $r['redirect_url']);
		if ($plain !== null) {
			check($plain['redirect_url'] === 'https://elsewhere.invalid/take', 'but /login with no code is forwarded', $plain['status'] . ' ' . $plain['redirect_url']);
		}
	}
	$r = harness_request('GET', '/api-guide', array('follow' => false));
	check($r['status'] === 301 || $r['status'] === 302, 'and another stored address still forwards', (string)$r['status']);
} else {
	harness_skip('a stored address asked for over HTTP', 'stored addresses are switched off here');
}

// Its admin can still get rid of it, and not bring it back.
$told = '';
try { (new Url($stored, TRUE))->soft_delete(); } catch (DisplayableUserException $e) { $told = $e->getMessage(); }
check((bool)(new Url($stored, TRUE))->get('url_delete_time'), 'one stored already can be deleted', $told);
$told = '';
try { (new Url($stored, TRUE))->undelete(); } catch (DisplayableUserException $e) { $told = $e->getMessage(); }
check(strpos($told, 'cannot be forwarded') !== false && (bool)(new Url($stored, TRUE))->get('url_delete_time'), 'and is not restored', $told);

harness_finish();
