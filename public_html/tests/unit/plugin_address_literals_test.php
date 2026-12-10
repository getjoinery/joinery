<?php
/** @joinery-test
 * name: plugin_address_literals
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/store/plugin.json, public_html/plugins/event_manager/plugin.json, public_html/plugins/email_lists/plugin.json, public_html/plugins/bookings/plugin.json, public_html/includes/PluginAreas.php, public_html/includes/PluginHelper.php, public_html/includes/PluginAddressMoves.php]
 */
/**
 * No address of a plugin page is written down in code
 * (specs/plugin_page_addresses.md §8.2, W2a, W2b).
 *
 * A plugin's pages answer at the words its areas got on this site, which are
 * the manifest's word, its fallback, or the internal address. So a link
 * written as text ('/cart', '/profile/events') is right only on a site where
 * the area got its first word, and silently wrong elsewhere. Links are built
 * from the area: PluginHelper::url(), a plugin's own areaPath()/pagePath(), a
 * model's $url_area, a stored {area:...} token, or a link a plugin offers
 * through SiteLinkRegistry.
 *
 * Three checks, over every PHP, JS, JSON and HTML file a link can hide in
 * (core, every plugin, every theme, component JSON, email templates), tests,
 * specs and migrations aside:
 *   1. who builds links to a plugin's pages: url()/areaPath()/pagePath()
 *      name a literal plugin and area, the plugin is the caller's own or one
 *      it depends on, never from core or a theme, and the area and page keys
 *      are declared;
 *   2. no literal of an area's word (or fallback) as an address, outside
 *      plugin.json "areas";
 *   3. no literal of an address that moved into an area in §11 step 3.
 *
 * @version 1.1.0 - a theme's copy of a plugin's page counts as the plugin's
 * @version 1.0.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = rtrim(PathHelper::getIncludePath(''), '/');

/**
 * Files that may name a plugin's addresses, each with why.
 */
$allowed_files = array(
	// The record of the step 3 move: it maps each old address to its area.
	'includes/PluginAddressMoves.php' => 'the record of the move',
	// Mail providers' own APIs, not our pages.
	'plugins/email_lists/includes/mailing_list_providers/MailChimpProvider.php' => "MailChimp's /lists API",
);

/**
 * A plugin that may build links to another plugin it does not depend on, each
 * with why. Keep this short: a new pairing means a plugin needs a page of
 * another and should either depend on it or ask a registry.
 */
$allowed_pairs = array(
	// B1: a hosting buyer's billing links are the store's pages; a management
	// node runs server_manager without the store, so no dependency. Each link
	// is shown only while url() returns one.
	'server_manager>store' => 'hosting buyer billing links (§5 B1)',
);

// ── Every plugin's manifest ──────────────────────────────────────────────

$manifests = array();
foreach (glob("$root/plugins/*/plugin.json") as $file) {
	$name = basename(dirname($file));
	$manifest = json_decode((string)file_get_contents($file), true);
	if (is_array($manifest)) {
		$manifests[$name] = $manifest;
	}
}

// ── The files a link can hide in ────────────────────────────────────────

$skip_dirs = '#/(vendor|node_modules|specs|tests|migrations|uploads|static_files|cache|logs|\.git)(/|$)#';
$files = array();
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($walk as $file) {
	$path = $file->getPathname();
	$rel = substr($path, strlen($root) + 1);
	if (preg_match($skip_dirs, '/' . dirname($rel) . '/')) {
		continue;
	}
	if (!preg_match('/\.(php|js|json|html)$/', $rel) || preg_match('/\.min\.js$/', $rel)) {
		continue;
	}
	if (preg_match('#(^|/)[^/]*_test\.php$#', $rel)) {
		continue;
	}
	$files[$rel] = $path;
}
ksort($files);
check(count($files) > 500, 'the walk found the code (' . count($files) . ' files)');

/** The text of a file as it is checked: a plugin.json without its areas. */
$text_of = function (string $rel, string $path): string {
	$text = (string)file_get_contents($path);
	if (preg_match('#^plugins/[^/]+/plugin\.json$#', $rel)) {
		$manifest = json_decode($text, true);
		if (is_array($manifest)) {
			unset($manifest['areas']);
			$text = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		}
	}
	return $text;
};

/**
 * The plugin a file belongs to, or null for core and themes. A theme's copy
 * of a plugin's page (theme/{theme}/plugins/{plugin}/) is that plugin's: it
 * is served only by the plugin's own route, in the plugin's place.
 */
$owner_of = function (string $rel): ?string {
	return preg_match('#^(?:theme/[^/]+/)?plugins/([^/]+)/#', $rel, $m) ? $m[1] : null;
};

// ── 1. Who builds links to a plugin's pages ─────────────────────────────

section('Links to plugin pages are built only by the plugin or one that depends on it');

$own_entry_calls = array();
$call_re = '/\b(PluginHelper|PluginAreas)::(url|pagePath|areaPath)\(\s*([^,)]*)(?:,\s*([^,)]*))?(?:,\s*([^,)]*))?/';
$calls = 0;
$bad = array();
foreach ($files as $rel => $path) {
	if (substr($rel, -4) !== '.php' || isset($allowed_files[$rel])
		|| in_array($rel, array('includes/PluginAreas.php', 'includes/PluginHelper.php', 'includes/SystemBase.php'), true)) {
		continue;
	}
	$text = (string)file_get_contents($path);
	if (!preg_match_all($call_re, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
		continue;
	}
	$caller = $owner_of($rel);
	foreach ($all as $m) {
		$line = substr_count(substr($text, 0, $m[0][1]), "\n") + 1;
		// A mention in a comment or docblock ("PluginHelper::url()") is not a call.
		$bol = strrpos(substr($text, 0, $m[0][1]), "\n");
		$bol = $bol === false ? 0 : $bol + 1;
		$line_start = ltrim(substr($text, $bol, $m[0][1] - $bol));
		if (preg_match('#^(\*|//|/\*|\#)#', $line_start) || trim($m[3][0]) === '') {
			continue;
		}
		$calls++;
		$where = "$rel:$line";
		$plugin_arg = trim($m[3][0]);
		$area_arg = trim($m[4][0] ?? '');
		$page_arg = trim($m[5][0] ?? '');
		if ($caller === null && $m[2][0] === 'pagePath' && $plugin_arg === "\$entry['_plugin']") {
			// Core building a page of the plugin whose own manifest entry it
			// is reading (PluginContracts tags each entry with its plugin):
			// core names nobody. The entries are held to the plugin's own
			// areas below.
			$own_entry_calls[] = $where;
			continue;
		}
		if (!preg_match('/^([\'"])([A-Za-z0-9_-]+)\1$/', $plugin_arg, $pm)) {
			$bad[] = "$where: the plugin is not written as a literal ($plugin_arg), so nothing can check who it names";
			continue;
		}
		$plugin = $pm[2];
		if ($caller === null) {
			$bad[] = "$where: core or a theme names the plugin '$plugin'; ask a registry the plugin fills (SiteLinkRegistry)";
			continue;
		}
		if ($m[2][0] !== 'url' && $plugin !== $caller) {
			$bad[] = "$where: {$m[2][0]}() is for a plugin's own pages, and this is $caller naming '$plugin'; use PluginHelper::url()";
			continue;
		}
		if ($plugin !== $caller) {
			$depends = array_keys((array)($manifests[$caller]['depends'] ?? array()));
			if (!in_array($plugin, $depends, true) && !isset($allowed_pairs["$caller>$plugin"])) {
				$bad[] = "$where: $caller names '$plugin', which its plugin.json does not list in depends";
				continue;
			}
		}
		$areas = (array)($manifests[$plugin]['areas'] ?? array());
		if (!preg_match('/^([\'"])([a-z0-9_-]+)\1$/', $area_arg, $am)) {
			// A plugin's own wrapper may pass its area through (PluginAreas
			// still refuses an undeclared one); naming another plugin's area
			// is checked, so it is written out.
			if ($plugin !== $caller) {
				$bad[] = "$where: the area is not written as a literal ($area_arg)";
			}
			continue;
		}
		if (!isset($areas[$am[2]])) {
			$bad[] = "$where: '$plugin' declares no area '{$am[2]}'";
			continue;
		}
		if ($m[2][0] !== 'areaPath' && preg_match('/^([\'"])([a-z0-9_-]+)\1$/', $page_arg, $gm)
			&& !array_key_exists($gm[2], (array)($areas[$am[2]]['pages'] ?? array()))) {
			$bad[] = "$where: '$plugin' area '{$am[2]}' lists no page '{$gm[2]}'";
		}
	}
}
check($calls > 30, "the calls were found ($calls)");
check(count($own_entry_calls) === 1 && strpos($own_entry_calls[0], 'includes/SetupSteps.php:') === 0,
	'one place in core builds a plugin\'s own page from its manifest entry: the setup wizard\'s quiet pages', json_encode($own_entry_calls));
$quiet_bad = array();
foreach ($manifests as $name => $manifest) {
	foreach ((array)($manifest['contracts']['setup_quiet_page'] ?? array()) as $index => $entry) {
		$has_path = isset($entry['path']);
		$has_page = isset($entry['area']) || isset($entry['page']);
		if ($has_path === $has_page) {
			$quiet_bad[] = "$name entry " . ($index + 1) . ': gives a path, or an area and a page';
		} elseif ($has_page && !array_key_exists((string)($entry['page'] ?? ''), (array)($manifest['areas'][(string)($entry['area'] ?? '')]['pages'] ?? array()))) {
			$quiet_bad[] = "$name entry " . ($index + 1) . ": '$name' area '" . ($entry['area'] ?? '') . "' lists no page '" . ($entry['page'] ?? '') . "'";
		}
	}
}
check($quiet_bad === array(), 'every quiet page a plugin declares by area names a page of its own areas', implode("\n", $quiet_bad));
check(empty($bad), 'every link to a plugin page is built by a plugin allowed to name it, from declared keys',
	implode("\n", $bad));

// ── 2 and 3. No address written as text ─────────────────────────────────

/**
 * An address as a literal: right after a quote, a backtick, or an email
 * template's *web_dir*, and ended by a quote, /, ?, # or the end of the text.
 */
$literal = function (string $address_re): string {
	return '#(?:[\'"`]|\*web_dir\*)(' . $address_re . ')(?=[\'"`/?\#]|$)#m';
};

$words = array();
foreach ($manifests as $name => $manifest) {
	foreach ((array)($manifest['areas'] ?? array()) as $label => $area) {
		$prefix = (($area['scope'] ?? 'public') === 'profile') ? '/profile/' : '/';
		foreach (array('word', 'fallback') as $key) {
			if (!empty($area[$key])) {
				$words[$prefix . $area[$key]] = "$name area '$label'";
			}
		}
	}
}
check(isset($words['/cart'], $words['/events'], $words['/profile/billing'], $words['/lists'], $words['/book']),
	'the moved plugins declare their areas (' . count($words) . ' words)');

// The step 3 moves (§3): an address that changed. Those that kept their
// address are area words, checked above.
$moved = array('/product/', '/checkout', '/cart_charge', '/cart_confirm', '/cart_clear',
	'/profile/orders', '/profile/subscriptions', '/profile/orders_recurring_action',
	'/event/', '/location/', '/event_waiting_list', '/profile/event_sessions',
	'/profile/event_sessions_course', '/profile/event_withdraw',
	'/list/', '/email_lists/confirm', '/booking/manage', '/mail/forward-confirm');

$checks = array(
	'area words' => $literal(implode('|', array_map(function ($w) { return preg_quote($w, '#'); }, array_keys($words)))),
	'moved addresses' => '#(?:[\'"`]|\*web_dir\*)(' . implode('|', array_map(function ($a) {
		return substr($a, -1) === '/' ? preg_quote($a, '#') : preg_quote($a, '#') . '(?=[\'"`/?\#]|$)';
	}, $moved)) . ')#m',
);

foreach ($checks as $what => $re) {
	section("No literal $what in code");
	$found = array();
	foreach ($files as $rel => $path) {
		if (isset($allowed_files[$rel])) {
			continue;
		}
		$text = $text_of($rel, $path);
		if (!preg_match_all($re, $text, $all, PREG_OFFSET_CAPTURE)) {
			continue;
		}
		foreach ($all[1] as $hit) {
			// A string joined onto something before it ($dir . '/events') is
			// a piece of a path, not an address: an address starts a string.
			$before = rtrim(substr($text, 0, max(0, $hit[1] - 1)));
			if (substr($before, -1) === '.') {
				continue;
			}
			$line = substr_count(substr($text, 0, $hit[1]), "\n") + 1;
			$found[] = "$rel:$line {$hit[0]}";
		}
	}
	check(empty($found), "no file writes $what as an address", implode("\n", $found));
}

// ── The checks catch what they are for ──────────────────────────────────

section('The checks catch a written address');
check(preg_match($checks['area words'], "\$link = '/cart';") === 1, "'/cart' is caught");
check(preg_match($checks['area words'], "href=\"/profile/billing?x=1\"") === 1, '"/profile/billing?x=1" is caught');
check(preg_match($checks['area words'], "'/cartography'") === 0, "'/cartography' is not");
check(preg_match($checks['area words'], "'/api/v1/events'") === 0, "'/api/v1/events' is not");
check(preg_match($checks['moved addresses'], "<a href=\"*web_dir*/profile/event_withdraw?x\">") === 1, 'an email template\'s *web_dir*/profile/event_withdraw is caught');
check(preg_match($checks['moved addresses'], "'/product/' . \$slug") === 1, "'/product/' . \$slug is caught");
check(preg_match($checks['area words'], "\$state . '/events'") === 1, "(a joined path piece matches the pattern; the walk skips it as joined)");

harness_finish();
