<?php
/** @joinery-test
 * name: site_icon
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/favicon.ico, public_html/includes/core_routes.php]
 */
/**
 * A browser that opens a page naming no icon asks for /favicon.ico. Core ships
 * one, so a theme without an icon of its own still has one in the browser tab.
 *
 * Run: php tests/unit/site_icon_test.php
 */

// The answer under test sends headers, which PHP refuses once anything has been
// printed: hold this test's own output until it ends.
ob_start();

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/route.php');
harness_boot();

section('The browser asks for /favicon.ico');

$match = harness_match_route('/favicon.ico');
check(($match['type'] ?? null) === 'static', 'the address is a static file\'s', json_encode($match['type'] ?? null));

ob_start();
$served = RouteHelper::handleStaticRoute(array('path' => '/favicon.ico', 'cache' => 43200), array(), '');
$body = (string)ob_get_clean();
check($served === true && $body !== '', 'a file is sent');
check(RouteHelper::getMimeType(PathHelper::getIncludePath('favicon.ico')) === 'image/x-icon', 'as an icon');

$head = strlen($body) >= 6 ? unpack('vreserved/vtype/vcount', $body) : array('reserved' => null, 'type' => null, 'count' => 0);
check($head['reserved'] === 0 && $head['type'] === 1 && $head['count'] > 0, 'and it is one', json_encode($head));
$sizes = array();
for ($i = 0; $i < $head['count']; $i++) {
	$entry = unpack('Cw/Ch/Ccolors/Creserved/vplanes/vbits/Vsize/Vat', $body, 6 + 16 * $i);
	$drawn = @getimagesizefromstring(substr($body, $entry['at'], $entry['size']));
	if (is_array($drawn) && $drawn[0] === $entry['w'] && $drawn[1] === $entry['h']) $sizes[] = $entry['w'];
}
check(count($sizes) === $head['count'] && in_array(16, $sizes, true) && in_array(32, $sizes, true), 'every picture in it opens, a tab\'s sizes among them', json_encode($sizes));

harness_finish();
