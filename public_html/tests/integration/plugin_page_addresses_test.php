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
 *     never stands in for a plugin's file of the same name.
 *
 * Read-only. Routing that ends in a 404 exits the process, so those requests
 * run in a child (fixtures/route_in_child.php) with settings changed in its
 * memory only.
 *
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

harness_finish();
