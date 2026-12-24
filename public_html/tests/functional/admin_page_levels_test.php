<?php
/** @joinery-test
 * name: admin_page_levels
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/AdminPageAccess.php, public_html/adm/**, public_html/plugins/**admin/**]
 * timeout: 900
 */
/**
 * Every admin page opens at its level and is refused below it (spec
 * declared_permissions WP5; docs/permissions.md § Pages), for core and each
 * active plugin.
 *
 * A page's level is AdminPageAccess::levelForFile(): its header. For each page a user at that level must not be
 * refused (any answer but a 401 or the sign-in page: a page asked with no
 * row id may redirect or say so), and a user at the next level down must be
 * refused with a 401. A 500 is a failure either way. Pages are asked with a
 * GET, which writes nothing.
 *
 * Run: php tests/run.php --filter=admin_page_levels
 *
 * @version 1.1 - pages asked six at a time, two signed-in users per level
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/http.php');
harness_boot();
harness_http_boot($argv);

$suffix = strtoupper(LibraryFunctions::random_string(6));
$levels = array_keys(Access::levels());

/** The named level just below $level (0 for the lowest). */
function apl_below(array $levels, int $level): int {
	$below = 0;
	foreach ($levels as $l) {
		if ($l < $level && $l > $below) $below = $l;
	}
	return $below;
}

// Two signed-in users per level, so the pages are asked several at a time
// (harness_requests() never sends two at once on one sign-in).
const APL_USERS_PER_LEVEL = 2;
$jars = array();
foreach ($levels as $level) {
	for ($n = 0; $n < APL_USERS_PER_LEVEL; $n++) {
		$tag = $suffix . 'L' . $level . 'N' . $n;
		$user = make_user($tag, $level);
		$jar = harness_jar_new('apl' . $level . '_' . $n);
		if (harness_web_login($jar, $user->get('usr_email'), 'TestPassword_' . $tag) === null) {
			check(false, "a level $level user signs in");
			continue;
		}
		$jars[$level][] = $jar;
	}
}

$by_area = array();
foreach (AccessDeclarations::pages() as $url => $page) {
	if ($page['plugin'] !== 'core' && !PluginHelper::isPluginActive($page['plugin'])) continue;
	$by_area[$page['plugin']][$url] = $page;
}
ksort($by_area);

// Every page twice: at its level, and at the level below.
$jobs = array(); $turn = array();
$jar_for = function ($level) use (&$jars, &$turn) {
	if (empty($jars[$level])) return null;
	$i = $turn[$level] = (($turn[$level] ?? -1) + 1) % count($jars[$level]);
	return $jars[$level][$i];
};
foreach ($by_area as $area => $pages) {
	foreach ($pages as $url => $page) {
		$level = AdminPageAccess::levelForFile($page['file']);
		$below = apl_below($levels, $level);
		if ($jar = $jar_for($level)) {
			$jobs["at\t$url"] = array('GET', $url, array('jar' => $jar, 'follow' => false, 'timeout' => 60));
		}
		if ($level > 0 && ($jar = $jar_for($below))) {
			$jobs["below\t$url"] = array('GET', $url, array('jar' => $jar, 'follow' => false, 'timeout' => 60));
		}
	}
}
$answers = harness_requests($jobs, 6);

foreach ($by_area as $area => $pages) {
	section($area);
	$opens = 0; $refused = 0; $failures = array();
	foreach ($pages as $url => $page) {
		$level = AdminPageAccess::levelForFile($page['file']);
		$below = apl_below($levels, $level);
		if (isset($answers["at\t$url"])) {
			$r = $answers["at\t$url"];
			$to_login = $r['status'] === 302 && harness_header_matches($r['headers'], '#^Location:.*/login#i');
			if ($r['status'] === 401 || $to_login) {
				$failures[] = "$url: a level $level user is refused (status {$r['status']})";
			} elseif ($r['status'] >= 500 || $r['status'] === 0) {
				$failures[] = "$url: answers {$r['status']} at level $level" . ($r['error'] !== '' ? " ({$r['error']})" : '');
			} else {
				$opens++;
			}
		}
		if (isset($answers["below\t$url"])) {
			$r = $answers["below\t$url"];
			if ($r['status'] === 401) {
				$refused++;
			} else {
				$failures[] = "$url: a level $below user is not refused (status {$r['status']}; the page needs $level)";
			}
		}
	}
	check($failures === array(), count($pages) . " pages: $opens open at their level, $refused refuse the level below",
		implode("\n", $failures));
}

harness_finish();
