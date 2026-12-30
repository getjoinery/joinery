<?php
/** @joinery-test
 * name: joinery_actions_menu
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: [chrome]
 * covers: [public_html/assets/js/base.js, public_html/theme/joinery-system/assets/js/script.js, public_html/assets/css/base.css, public_html/assets/css/joinery-styles.css]
 * timeout: 90
 */
/**
 * PURPOSE: The kit's Actions menu (.jy-actions-dropdown) is never cut off by
 * the box it sits in. A table's sideways scroll box clips downwards too, so in
 * a table with one row the menu's items could not be reached. The admin theme's
 * dropdowns in a table's last row are held to the same.
 *
 * tests/fixtures/joinery_actions_menu/runner.html loads assets/js/base.js and
 * assets/css/joinery-styles.css, opens menus in and out of such a box, and
 * writes one <li data-result> per check. This runs it in headless Chrome and
 * reads the rows back.
 *
 * Run: php tests/run.php --only=tests/unit/joinery_actions_menu_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$runner = realpath(__DIR__ . '/../fixtures/joinery_actions_menu/runner.html');
check($runner !== false && is_file($runner), 'runner.html is present', (string)$runner);

$chrome = trim((string)shell_exec('command -v google-chrome 2>/dev/null'));
if ($chrome === '') {
	check(false, 'google-chrome is on PATH (declare/enforce needs:[chrome])');
	harness_finish();
}

section('Headless Chrome runs the fixtures to completion');
$cmd = 'timeout 60 ' . escapeshellarg($chrome)
	. ' --headless=new --disable-gpu --no-sandbox --disable-dev-shm-usage'
	. ' --virtual-time-budget=3000 --dump-dom ' . escapeshellarg('file://' . $runner) . ' 2>/dev/null';
$dom = (string)shell_exec($cmd);
check($dom !== '', 'Chrome returned a DOM', strlen($dom) . ' bytes');
check(strpos($dom, 'data-done="1"') !== false, 'the fixture script ran to its last line',
	'a missing marker means it threw before reporting; open runner.html in a browser');

section('Every browser-side fixture passed');
$rows = 0;
if (preg_match_all('/<li data-result="(pass|fail)" data-name="([^"]*)">(.*?)<\/li>/s', $dom, $m, PREG_SET_ORDER)) {
	foreach ($m as $row) {
		$rows++;
		check($row[1] === 'pass', html_entity_decode($row[2], ENT_QUOTES | ENT_HTML5), html_entity_decode(strip_tags($row[3]), ENT_QUOTES | ENT_HTML5));
	}
}
check($rows >= 12, 'the fixture set is the full one, not a page that half-loaded', $rows . ' rows');

harness_finish();
