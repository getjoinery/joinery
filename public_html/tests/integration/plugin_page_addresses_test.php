<?php
/** @joinery-test
 * name: plugin_page_addresses
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Where a plugin's pages answer (specs/plugin_page_addresses.md §4):
 *   - R1: a route for one address answers 404 with its feature off, rather
 *     than being found again by the view fallback with no gate;
 *   - B2: a plugin view an explicit route serves answers only there, not
 *     also at the plugin's own address /{plugin}/{view};
 *   - R2: a handler route finds its file in the plugin its address names;
 *   - B4: a theme's copy of a plugin view lives under the theme's
 *     plugins/{plugin}/ folder, and a theme's flat views/ copy of a file
 *     never stands in for a plugin's file of the same name;
 *   - step 3: core's route table names no plugin page; each moved page
 *     answers through its plugin at its area, 404 with its feature off;
 *     the old addresses answer nowhere; a theme copy is never a page of its
 *     own (R7); stored links are rewritten to the word the site got (R10);
 *   - step 4: /pricing is core's page, 404 with pricing_page off or no
 *     plugin selling tiers; the offers registry; the upgrade prompt's link.
 *
 * Read-only. Routing that ends in a 404 exits the process, so those requests
 * run in a child (fixtures/route_in_child.php) with settings changed in its
 * memory only.
 *
 * @version 1.4 - STAMP counts the blocks' HTML pass (PluginAddressMoves 1.7.0)
 * @version 1.3 - step 4 (+ review F1: no core or theme file loads a missing plugin file): core's plans page, the offers registry, the upgrade prompt; change-tier at the store's account area
 * @version 1.2 - step 3: the moved pages answer at their areas, old addresses nowhere, R7, the stored-link rewrite (R10)
 * @version 1.1 - core's route table is one return of literals and closures (review F11)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/');
$child = __DIR__ . '/fixtures/route_in_child.php';

/** Run the child; answers [status, stdout]. */
function ppa_child(string $child, array $args): array {
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child);
	foreach ($args as $a) {
		$cmd .= ' ' . escapeshellarg($a);
	}
	$proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	$status = preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0;
	return array($status, $out, $err);
}

/** What routing would do with a path, without doing it. */
function ppa_match(string $path): ?array {
	RouteHelper::$match_only_mode = true;
	RouteHelper::$match_only_result = null;
	$_REQUEST['__route'] = ltrim($path, '/');
	$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	// serve.php sends a version header, after this test has already printed.
	set_error_handler(function ($no, $msg) {
		return strpos($msg, 'Cannot modify header information') === 0;
	}, E_WARNING);
	try {
		include(PathHelper::getIncludePath('serve.php'));
	} finally {
		restore_error_handler();
	}
	RouteHelper::$match_only_mode = false;
	unset($_REQUEST['__route']);
	$GLOBALS['ppa_core_routes'] = $routes;
	return RouteHelper::$match_only_result;
}

// ── R1 ──────────────────────────────────────────────────────────────────────
section('R1: a route for one address answers 404 with its feature off');
$m = ppa_match('/drive');
check(!empty($m['matched']) && ($m['type'] ?? '') === 'dynamic' && ($m['config']['check_setting'] ?? '') === 'drive_active',
	'/drive is a route gated by drive_active', json_encode($m));
list($status, , $err) = ppa_child($child, array('route', 'drive', 'drive_active=0'));
check($status === 404, '/drive with drive_active off answers 404, not views/drive.php found again with no gate',
	"status $status\n" . substr($err, -500));

// ── B2 ──────────────────────────────────────────────────────────────────────
section('B2: a plugin view a route serves answers only at that route');
ppa_match('/');
$dynamic = array_merge(RouteHelper::loadPluginRoutes()['dynamic'] ?? array(), $GLOBALS['ppa_core_routes']['dynamic'] ?? array());
$checked = 0;
$twins = array();
$routed_missing = array();
foreach ($dynamic as $pattern => $route) {
	if (!is_array($route) || empty($route['view']) || !is_string($route['view']) || strpos($route['view'], '{') !== false) {
		continue;
	}
	$segments = array_values(array_filter(explode('/', trim(str_replace('*', '', $pattern), '/'))));
	$owner = $route['plugin'] ?? (in_array($segments[0] ?? '', array('profile', 'admin'), true) ? ($segments[1] ?? null) : ($segments[0] ?? null));
	$view = $route['view'];
	if (!$owner || strpos($view, 'views/') !== 0 || !PluginHelper::isPluginActive($owner)
			|| !is_file("$root/plugins/$owner/$view.php")) {
		continue;
	}
	// The address the view fallback would give it: /{plugin}/{view},
	// /profile/{plugin}/{view}, with index at the plugin's bare name.
	$rel = substr($view, strlen('views/'));
	if (strpos($rel, 'profile/') === 0) {
		$twin = "/profile/$owner/" . substr($rel, strlen('profile/'));
	} else {
		$twin = $rel === 'index' ? "/$owner" : "/$owner/$rel";
	}
	if ($twin === $pattern || ($twin === "/$owner" && $pattern === "/$owner")) {
		continue;
	}
	$checked++;
	$tm = ppa_match($twin);
	if (!empty($tm['matched']) && ($tm['type'] ?? '') === 'view_fallback') {
		$twins[] = "$twin (route $pattern)";
	}
	if (strpbrk($pattern, '{*') === false) {
		$rm = ppa_match($pattern);
		if (empty($rm['matched'])) {
			$routed_missing[] = $pattern;
		}
	}
}
check($checked > 0, "$checked routed plugin views found to check");
check($twins === array(), 'no routed plugin view answers again at its plugin address', implode("\n", $twins));
check($routed_missing === array(), 'each routed plugin view still answers at its route', implode("\n", $routed_missing));

// ── R2 ──────────────────────────────────────────────────────────────────────
section('R2: a handler route finds its file in the plugin its address names');
if (PluginHelper::isPluginActive('event_manager') && Globalvars::get_instance()->get_setting('events_active')) {
	list($status, $out) = ppa_child($child, array('handler', '/event_manager/calendar.ics', 'includes/ics_calendar_route'));
	check($status === 200 && strpos($out, 'BEGIN:VCALENDAR') === 0,
		"a handler route at /event_manager/... with no 'plugin' option runs plugins/event_manager/includes/ics_calendar_route.php",
		"status $status, starts: " . substr($out, 0, 80));
} else {
	harness_skip('event_manager is not on here');
}

// ── B4 ──────────────────────────────────────────────────────────────────────
section("B4: a theme's copy of a plugin view lives under its plugins/ folder");
$flat = 0;
$flat_wrong = array();
foreach (glob("$root/theme/*/views/*.php") ?: array() as $f) {
	$theme = basename(dirname(dirname($f)));
	$file = basename($f);
	foreach (glob("$root/plugins/*/views/$file") ?: array() as $pf) {
		$plugin = basename(dirname(dirname($pf)));
		if (is_file("$root/theme/$theme/plugins/$plugin/views/$file")) {
			continue;
		}
		$flat++;
		$got = PathHelper::getThemeFilePath($file, 'views', 'system', $theme, $plugin, false, false);
		if ($got !== $pf) {
			$flat_wrong[] = "$theme + $plugin + $file gave $got";
		}
	}
}
check($flat > 0, "$flat theme files share a name with a plugin view");
check($flat_wrong === array(), "a theme's flat views/ file never stands in for a plugin's view", implode("\n", $flat_wrong));

$copies = 0;
$copies_wrong = array();
foreach (glob("$root/theme/*/plugins/*/views/*.php") ?: array() as $f) {
	$plugin = basename(dirname(dirname($f)));
	$theme = basename(dirname(dirname(dirname(dirname($f)))));
	$file = basename($f);
	$copies++;
	$got = PathHelper::getThemeFilePath($file, 'views', 'system', $theme, $plugin, false, false);
	if ($got !== $f) {
		$copies_wrong[] = "$theme + $plugin + $file gave $got";
	}
	if (!is_file("$root/plugins/$plugin/views/$file")) {
		$copies_wrong[] = "$theme copies plugins/$plugin/views/$file, which the plugin does not have";
	}
}
check($copies > 0, "$copies per-plugin theme copies found");
check($copies_wrong === array(), "each per-plugin theme copy is the one found for its plugin's view", implode("\n", $copies_wrong));

$core_flat = PathHelper::getThemeFilePath('index.php', 'views', 'system', 'phillyzouk-html5', null, false, false);
check($core_flat === "$root/theme/phillyzouk-html5/views/index.php", "a core view still takes the theme's flat copy", (string)$core_flat);

// ── Core's route table ─────────────────────────────────────────────────────
section("Core's route table is one return of literals and closures");
// The upgrade preflight includes the incoming release's copy in the running
// release's process (AddressSpace::coreWords()): anything run at the top level
// could name what only the new release has.
$tokens = PhpToken::tokenize((string)file_get_contents("$root/includes/core_routes.php"));
$depth = 0;
$top_statements = 0;
$first = null;
$top_calls = array();
foreach ($tokens as $i => $t) {
	if ($t->isIgnorable() || $t->id === T_OPEN_TAG) {
		continue;
	}
	if ($first === null) {
		$first = $t->id;
	}
	if (in_array($t->text, array('(', '[', '{'), true) || $t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES) {
		$depth++;
	} elseif (in_array($t->text, array(')', ']', '}'), true)) {
		$depth--;
	} elseif ($t->text === ';' && $depth === 0) {
		$top_statements++;
	}
}
// Outside closure bodies: no call, no new, no static access, no constant but true/false/null.
$in_function = 0;
$fdepth = array();
$depth = 0;
foreach ($tokens as $i => $t) {
	if ($t->isIgnorable()) {
		continue;
	}
	if ($t->id === T_FUNCTION || $t->id === T_FN) {
		$in_function++;
		$fdepth[] = null;
		continue;
	}
	if ($t->text === '{') {
		$depth++;
		if (!empty($fdepth) && end($fdepth) === null) {
			$fdepth[count($fdepth) - 1] = $depth;
		}
		continue;
	}
	if ($t->text === '}') {
		if (!empty($fdepth) && end($fdepth) === $depth) {
			array_pop($fdepth);
			$in_function--;
		}
		$depth--;
		continue;
	}
	if ($in_function > 0) {
		continue;
	}
	if ($t->id === T_NEW || $t->id === T_DOUBLE_COLON
			|| ($t->id === T_STRING && !in_array(strtolower($t->text), array('true', 'false', 'null'), true))) {
		$top_calls[] = "line {$t->line}: {$t->text}";
	}
}
check($first === T_RETURN && $top_statements === 1, 'the file is a single return statement',
	'first token ' . ($first === null ? 'none' : token_name($first)) . ", $top_statements top-level statements");
check($top_calls === array(), 'and runs nothing outside its closures', implode("\n", $top_calls));

// ── Step 3: the moves ───────────────────────────────────────────────────────
section("Core's route table names no plugin page");
// Left in core on purpose: addresses held outside the site, handed to a
// plugin (§7).
$core_kept = array('/mail/config-v1.1.xml', '/.well-known/autoconfig/mail/config-v1.1.xml', '/services/authorize');
$named = array();
foreach (array('static', 'dynamic', 'custom') as $type) {
	foreach ((array)($GLOBALS['ppa_core_routes'][$type] ?? array()) as $pattern => $route) {
		if (!is_array($route) || in_array($pattern, $core_kept, true)) {
			continue;
		}
		if (isset($route['plugin']) || strpos((string)($route['view'] ?? ''), 'plugins/') === 0) {
			$named[] = $pattern;
		}
	}
}
check($named === array(), 'no core route hands a page to a plugin, beyond the ones kept on purpose', implode("\n", $named));

section('Each moved page answers through its plugin, at its area');
// plugin => [area, page, a sub-path for a slug page or null, the gate]
$moved_pages = array(
	array('store', 'products', 'products', null, 'products_list_items_active'),
	array('store', 'cart', 'cart', null, 'products_active'),
	array('store', 'cart', 'checkout', null, 'products_active'),
	array('store', 'cart', 'charge', null, 'products_active'),
	array('store', 'cart', 'confirm', null, 'products_active'),
	array('store', 'cart', 'clear', null, 'products_active'),
	array('store', 'account', 'orders', null, 'products_active'),
	// What a buyer already has is theirs to see, pay for and cancel while the
	// store is on; only the tiers wait for subscriptions_active.
	array('store', 'account', 'billing', null, 'products_active'),
	array('store', 'account', 'subscriptions', null, 'products_active'),
	array('store', 'account', 'recurring_action', null, 'products_active'),
	array('store', 'account', 'change_tier', null, 'subscriptions_active'),
	array('store', 'products', null, 'any-product', 'products_active'),
	array('event_manager', 'events', 'events', null, 'events_active'),
	array('event_manager', 'events', 'waiting_list', null, 'events_active'),
	array('event_manager', 'events', null, 'location/any-place', 'events_active'),
	array('event_manager', 'events', null, 'any-event', 'events_active'),
	array('event_manager', 'events', null, 'any-event/2030-01-01', 'events_active'),
	array('event_manager', 'my_events', 'withdraw', null, 'events_active'),
	array('email_lists', 'lists', 'lists', null, null),
	array('email_lists', 'lists', 'confirm', null, null),
	array('email_lists', 'lists', null, 'any-list', null),
	array('bookings', 'book', 'manage', null, 'bookings_active'),
	array('bookings', 'book', null, 'any-page', 'bookings_active'),
);
$answered = 0;
foreach ($moved_pages as list($plugin, $area, $page, $sub, $gate)) {
	if (!PluginHelper::isPluginActive($plugin)) {
		continue;
	}
	$address = $page !== null ? PluginHelper::url($plugin, $area, $page) : PluginAreas::areaPath($plugin, $area, $sub);
	$internal = (PluginAreas::declared($plugin)[$area]['scope'] === 'profile' ? '/profile' : '') . "/$plugin/$area";
	$m = ppa_match($address);
	$ok = !empty($m['matched']) && ($m['type'] ?? '') === 'dynamic' && strpos((string)$m['pattern'], $internal) === 0
		&& ($gate === null || ($m['config']['check_setting'] ?? '') === $gate);
	check($ok, "$address answers through $plugin's route under $internal" . ($gate ? ", gated by $gate" : ''), json_encode($m));
	$answered++;
}
check($answered > 0, "$answered moved pages checked");
if (PluginHelper::isPluginActive('mailbox')) {
	$m = ppa_match('/mailbox/forward-confirm');
	check(!empty($m['matched']) && ($m['pattern'] ?? '') === '/mailbox/forward-confirm' && ($m['config']['static_cache'] ?? null) === false,
		'/mailbox/forward-confirm is the mailbox name page, never cached', json_encode($m));
}

section('A moved page answers 404 with its feature off (R1)');
foreach (array(array('store', 'cart', 'cart', 'products_active'), array('event_manager', 'events', 'events', 'events_active'),
		array('store', 'account', 'change_tier', 'subscriptions_active'),
		array('bookings', 'book', 'manage', 'bookings_active')) as list($plugin, $area, $page, $gate)) {
	if (!PluginHelper::isPluginActive($plugin)) {
		continue;
	}
	$address = PluginHelper::url($plugin, $area, $page);
	list($status) = ppa_child($child, array('route', $address, "$gate=0"));
	check($status === 404, "$address with $gate off answers 404", "status $status");
}

if (PluginHelper::isPluginActive('store')) {
	section('No page links to the product list while it is off');
	$list = 'href="' . PluginHelper::url('store', 'products', 'products') . '"';
	foreach (array('cart', 'checkout') as $page) {
		$address = PluginHelper::url('store', 'cart', $page);
		list($status, $off) = ppa_child($child, array('route', $address, 'products_list_items_active=0', 'products_list_events_active=1'));
		check($status === 200 && strpos($off, 'Your cart is empty') !== false && strpos($off, $list) === false,
			"$address, empty, has no link to a list that is a 404", "status $status");
		list($status, $on) = ppa_child($child, array('route', $address, 'products_list_items_active=1'));
		check($status === 200 && strpos($on, $list) !== false, "$address links to the list while it is on", "status $status");
	}
}

section("Today's old addresses answer nowhere");
foreach (array('/product/any-product', '/checkout', '/cart_charge', '/cart_confirm', '/cart_clear', '/event/any-event',
		'/event/any-event.ics', '/location/any-place', '/event_waiting_list', '/list/any-list', '/email_lists/confirm',
		'/booking/manage', '/mail/forward-confirm') as $old) {
	$m = ppa_match($old);
	check(empty($m['matched']), "$old matches no route or view", json_encode($m));
}

// The old change-tier address falls to the /profile/* wildcard, which finds
// no view there.
list($status) = ppa_child($child, array('route', '/profile/change-tier'));
check($status === 404, '/profile/change-tier answers 404', "status $status");

// ── Step 4: the plans page is core's ──────────────────────────────────────
/** Change a setting in this process's memory only. */
function ppa_setting(string $name, $value): void {
	$gv = Globalvars::get_instance();
	$gv->get_setting($name);
	$ref = new ReflectionProperty('Globalvars', 'settings');
	$arr = (array)$ref->getValue($gv);
	$arr[$name] = $value;
	$ref->setValue($gv, $arr);
}

section('/pricing is core\'s page, gated on pricing_page (§6)');
$pricing_route = $GLOBALS['ppa_core_routes']['dynamic']['/pricing'] ?? null;
check(is_array($pricing_route) && ($pricing_route['view'] ?? '') === 'views/pricing' && !isset($pricing_route['plugin'])
	&& ($pricing_route['check_setting'] ?? '') === 'pricing_page', 'the route is core\'s view, gated on pricing_page', json_encode($pricing_route));
check(is_file("$root/views/pricing.php") && is_file("$root/logic/pricing_logic.php")
	&& !is_file("$root/plugins/store/views/pricing.php") && !is_file("$root/plugins/store/logic/pricing_logic.php"),
	'the page and its logic are core\'s files, and the store has none');
list($status) = ppa_child($child, array('route', '/pricing', 'pricing_page=0'));
check($status === 404, '/pricing with pricing_page off answers 404', "status $status");
list($status) = ppa_child($child, array('route', '/pricing', 'pricing_page=1', 'subscriptions_active=0'));
check($status === 404, '/pricing with no plugin selling tiers answers 404', "status $status");
if (PluginHelper::isPluginActive('store')) {
	list($status, $out) = ppa_child($child, array('route', '/pricing', 'pricing_page=1', 'products_active=1', 'subscriptions_active=1'));
	check($status === 200 && $out !== '', '/pricing answers while the store sells tiers', "status $status");
}

section('The offers registry: one provider, buy / switch / current');
// The store is the declared provider only while it sells tiers: with
// subscriptions off there is none.
ppa_setting('subscriptions_active', '0');
TierOfferRegistry::forget();
$fake_tier = new SubscriptionTier(null);
$fake_tier->set('sbt_name', 'fake');
check(TierOfferRegistry::offers($fake_tier, 'month', null) === array(), 'no provider: no offers');
$seen = array();
TierOfferRegistry::register(function (SubscriptionTier $tier, string $period, ?int $user_id) use (&$seen) {
	$seen[] = array($period, $user_id);
	return array(array('name' => 'P', 'summary' => '', 'description' => '', 'price' => '$1', 'period_suffix' => '/' . $period,
		'url' => '/x', 'action' => $user_id ? 'switch' : 'buy'));
}, function () { return '<b>hi</b>'; });
ppa_setting('pricing_page', '1');
check(TierOfferRegistry::isLive() && TierOfferRegistry::plansUrl() === '/pricing', 'live with a provider and pricing_page on');
$offers = TierOfferRegistry::offers($fake_tier, 'weekly-nonsense', 7);
check($seen === array(array('month', 7)) && $offers[0]['action'] === 'switch', 'the period is month or year; the viewer reaches the provider', json_encode($seen));
check(TierOfferRegistry::notice() === '<b>hi</b>', 'the provider\'s notice comes through');
ppa_setting('pricing_page', '0');
check(!TierOfferRegistry::isLive() && TierOfferRegistry::plansUrl() === null, 'not live with pricing_page off');

section('The upgrade prompt links the admin\'s address, else the plans page, else the contact line');
require_once(PathHelper::getIncludePath('includes/tier_gate_prompt.php'));
ppa_setting('pricing_page', '1');
check(tier_gate_upgrade_url('') === '/pricing', 'no address set, plans page live: /pricing');
check(tier_gate_upgrade_url(' /my-offer ') === '/my-offer', 'an admin\'s address wins');
ppa_setting('pricing_page', '0');
check(tier_gate_upgrade_url('') === '', 'plans page not shown: no link (the contact line)');
TierOfferRegistry::forget();
ppa_setting('pricing_page', '1');
check(tier_gate_upgrade_url('') === '', 'no provider: no link (the contact line)');
// The rendered prompt uses that address, or the contact line without one.
ppa_setting('tier_upgrade_url', '/my-offer');
ob_start();
render_tier_gate_prompt(array('reason' => 'tier_too_low', 'required_tier' => null, 'user_level' => 0));
$html = (string)ob_get_clean();
check(strpos($html, 'href="/my-offer"') !== false && strpos($html, 'Contact us') === false, 'the prompt links the address it is given');
$tier_gate_src = (string)file_get_contents("$root/includes/tier_gate_prompt.php");
check(stripos($tier_gate_src, 'store') === false && strpos($tier_gate_src, 'TierBilling') === false, 'the prompt names no plugin');

section("A theme's copy of a plugin view is never a page of its own (R7)");
// The router refuses a flat theme copy of a plugin's view at a bare address;
// and no theme ships one: its copies live under theme/{theme}/plugins/{plugin}/.
$flat = array();
foreach (glob("$root/theme/*/views/*.php") ?: array() as $file) {
	$name = basename($file);
	if (!is_file("$root/views/$name") && glob("$root/plugins/*/views/$name")) {
		$flat[] = substr($file, strlen($root) + 1);
	}
}
check($flat === array(), 'no theme has a flat views/ copy of a plugin view', implode("\n", $flat));
// A plugin file core or a theme loads by path must exist: a page moved or
// deleted in a plugin otherwise fatals every page that still loads it.
$dangling = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
	$rel = substr($file->getPathname(), strlen($root) + 1);
	if (substr($rel, -4) !== '.php' || preg_match('#^(plugins|tests|vendor|specs|docs|node_modules)/#', $rel)) {
		continue;
	}
	$src = (string)file_get_contents($file->getPathname());
	if (preg_match_all("#(?:require|include)(?:_once)?\\s*\\(?\\s*PathHelper::getIncludePath\\('(plugins/[^']+\\.php)'\\)#", $src, $mm)) {
		foreach ($mm[1] as $target) {
			if (!is_file("$root/$target")) {
				$dangling[] = "$rel loads $target";
			}
		}
	}
}
check($dangling === array(), 'no core or theme file loads a plugin file that does not exist', implode("\n", $dangling));
check(strpos((string)file_get_contents("$root/includes/RouteHelper.php"), "glob(PathHelper::getAbsolutePath('plugins') . '/*/' . \$view_file)") !== false,
	'the view fallback refuses a theme file a plugin has a view of');

section('Every sender of a subscription email gets its links');
if (PluginHelper::isPluginActive('store')) {
	foreach (array('subscription_cancelled', 'subscription_downgraded', 'subscription_expired',
			'subscription_payment_failed', 'subscription_reactivated', 'subscription_upgraded',
			'subscription_renewal_receipt', 'subscription_renewal_reminder') as $template) {
		$file = is_file("$root/email_templates/$template.html") ? "$root/email_templates/$template.html" : "$root/plugins/store/email_templates/$template.html";
		$body = (string)file_get_contents($file);
		$vars = EmailTemplateVars::merge($template, array());
		$needed = array();
		preg_match_all('/\*(billing_url|subscriptions_url)\*/', $body, $mm);
		$missing = array_diff(array_unique($mm[1]), array_keys(array_filter($vars)));
		check(!empty($mm[1]) && $missing === array(), "$template names its links as variables, and the store supplies them to every sender",
			implode(', ', $missing));
	}
	check(EmailTemplateVars::merge('subscription_cancelled', array('subscriptions_url' => 'mine'))['subscriptions_url'] === 'mine',
		"a sender's own value wins");
} else {
	harness_skip('the store is not on here');
}

section('Stored links are rewritten to the word the site got (R10)');
// In memory only: the words table as a site where the cart area is at its
// fallback and the events area has no word at all.
$rows_prop = new ReflectionProperty('PluginAreas', 'rows');
$plan_prop = new ReflectionProperty('PluginAddressMoves', 'plan');
$saved_rows = $rows_prop->getValue();
if (PluginAreas::declared('store') && PluginAreas::declared('event_manager')) {
	$rows_prop->setValue(null, array(
		array('id' => 1, 'scope' => 'public', 'word' => 'basket', 'plugin' => 'store', 'area' => 'cart'),
		array('id' => 2, 'scope' => 'profile', 'word' => 'billing', 'plugin' => 'store', 'area' => 'account'),
	));
	$plan_prop->setValue(null, null);
	check(PluginAddressMoves::rewriteLink('/checkout?x=1') === '/basket/checkout?x=1', 'an old cart address goes to the fallback word the cart got');
	check(PluginAddressMoves::rewriteLink('/cart') === '/basket', 'and the cart itself');
	check(PluginAddressMoves::rewriteLink('/event/some-event') === '/event_manager/events/some-event', 'an area with no word gets its internal address');
	check(PluginAddressMoves::rewriteLink('/profile/orders') === '/profile/billing/orders', 'a profile page goes under its profile word');
	check(PluginAddressMoves::rewriteHtml('<a href="/cart_confirm">x</a> /cart_confirm') === '<a href="/basket/confirm">x</a> /cart_confirm',
		'only a link is rewritten, never text that mentions the address');
	check(PluginAddressMoves::rewriteLink('https://elsewhere.example/event/x') === null, "another site's link is left alone");
	// A site that holds stamp 1 runs only the moves that arrived after it (review F4).
	$after = new ReflectionProperty('PluginAddressMoves', 'after');
	$plan = new ReflectionProperty('PluginAddressMoves', 'plan');
	$after->setValue(null, 1);
	$plan->setValue(null, null);
	check(PluginAddressMoves::rewriteLink('/profile/orders') === null && PluginAddressMoves::rewriteLink('/profile/billing') === null
		&& PluginAddressMoves::rewriteLink('/profile/change-tier?period=year') === PluginHelper::url('store', 'account', 'change_tier') . '?period=year'
		&& PluginAddressMoves::templateVariables('default_footer') === array(),
		'after stamp 1, only /profile/change-tier moves', (string)PluginAddressMoves::rewriteLink('/profile/change-tier'));
	$after->setValue(null, 0);
	$plan->setValue(null, null);
	$max = 0;
	foreach (PluginAddressMoves::MOVES as $move) {
		$max = max($max, (int)$move[4]);
	}
	foreach (PluginAddressMoves::ADOPT as $adopt) {
		$max = max($max, (int)$adopt[2]);
	}
	$max = max($max, PluginAddressMoves::BLOCK_HTML_STAMP);
	check((string)$max === PluginAddressMoves::STAMP, 'STAMP is the newest stamp a move, an adoption or the blocks\' HTML pass carries');
	check(PluginAddressMoves::rewriteHtml('<form action="/checkout"><a href=/cart_confirm>x</a></form>') === '<form action="/basket/checkout"><a href=/basket/confirm>x</a></form>',
		'a form action and an unquoted link are rewritten too, the unquoted one left unquoted');
	check(PluginAddressMoves::rewriteHtml('see ?action=/checkout now <img src="/x?action=/checkout">') === 'see ?action=/checkout now <img src="/x?action=/checkout">',
		'action= or href= inside a query string or text is not a link');
	check(PluginAddressMoves::rewriteLink('*web_dir*/cart_clear') === '*web_dir*/basket/clear', "an email template's *web_dir* link is the site's own");
	check(PluginAddressMoves::rewriteHtml('<a href="*web_dir*/profile/event_withdraw?evr_event_registrant_id=*evr_event_registrant_id*">Leave</a>',
		PluginAddressMoves::templateVariables('event_bulk_footer')) === '<a href="*event_withdraw_url*">Leave</a>', 'a reworded withdraw link in a footer still becomes its variable');
	check(PluginAddressMoves::rewriteHtml('<a href="*web_dir*/profile/billing">Pay</a>', PluginAddressMoves::templateVariables('subscription_renewal_receipt'))
		=== '<a href="*billing_url*">Pay</a>', 'a subscription email\'s billing link becomes the variable the store supplies');
	check(PluginAddressMoves::rewriteHtml('<a href="*web_dir*/profile/billing">Pay</a>', PluginAddressMoves::templateVariables('a_site_template'))
		=== '<a href="*web_dir*/profile/billing">Pay</a>', 'a template nothing supplies the variable to keeps its link at the area\'s word');
	$moved_flag = false;
	$walk = new ReflectionMethod('PluginAddressMoves', 'rewriteValues');
	$walked = $walk->invokeArgs(null, array(json_decode('{"a":{},"link":"/checkout"}'), &$moved_flag));
	check(json_encode($walked, JSON_UNESCAPED_SLASHES) === '{"a":{},"link":"/basket/checkout"}' && $moved_flag,
		'a component setting keeps its empty objects when a link in it is rewritten');
	$rows_prop->setValue(null, $saved_rows);
	$plan_prop->setValue(null, null);
} else {
	harness_skip('the store and event_manager are not installed here');
}

harness_finish();
