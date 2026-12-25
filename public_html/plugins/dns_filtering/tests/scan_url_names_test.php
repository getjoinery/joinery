<?php
/** @joinery-test
 * name: scan_url_names
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [public_html/plugins/dns_filtering/logic/scan_url_logic.php, public_html/plugins/dns_filtering/assets/js/domain-test.js, public_html/includes/UrlSafetyValidator.php]
 */
/**
 * A scanned page is a stranger's text, and the names it loads things from are
 * shown to the member who scanned it, each with a button that adds a rule.
 *
 *  - Only plain host names go into the answer (add_url_to_domains()).
 *  - The page's script escapes what it puts into markup, quotes included: a
 *    name sits inside a button's data-domain attribute.
 *
 * Run: php tests/run.php safe --filter=scan_url_names
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/dns_filtering/logic/scan_url_logic.php'));

/** The names listed for a page of example.com that loads $url. */
$listed = function (string $url): array {
	$found = array();
	add_url_to_domains($url, 'https', 'example.com', $found);
	return array_map('strval', array_keys($found));
};
$crafted = 'chosen.example" style="position:fixed;inset:0;opacity:0" x="y.doubleclick.net';

section('Only plain host names are listed');
foreach (array('https://' . $crafted . ':443/p.gif', "https://a'b.example/x", 'https://a<b>.example/x', 'https://a b.example/x', 'https://a%22b.example/x', 'https://192.0.2.7/x', 'https://[2001:db8::7]/x') as $url) {
	check($listed($url) === array(), 'nothing for ' . $url, implode(', ', $listed($url)));
}
foreach (array('https://cdn.other.example/a.css' => 'cdn.other.example', '//Tracker.Other.example/t.js' => 'tracker.other.example', 'https://my_cdn.other.example/x' => 'my_cdn.other.example',
	'https://xn--bcher-kva.example/x' => 'xn--bcher-kva.example', 'https://a.xn--p1ai/x' => 'a.xn--p1ai', 'http://dev.other.example:8080/x' => 'dev.other.example') as $url => $name) {
	check($listed($url) === array($name), 'and ' . $name . ' for ' . $url, implode(', ', $listed($url)));
}
check($listed('https://img.example.com/x') === array(), 'the page\'s own names are left out');

section('The script escapes quotes');
$script = (string)file_get_contents(PathHelper::getIncludePath('plugins/dns_filtering/assets/js/domain-test.js'));
$found = preg_match('/function escHtml\(s\) \{.*?\n\t\}/s', $script, $m);
check($found === 1, 'the escape helper is found');
$node = proc_open(array('node', '-e', ($m[0] ?? '') . "\nprocess.stdout.write(escHtml(process.argv[1]));", '--', $crafted . "'<b>&"), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
$out = (string)stream_get_contents($pipes[1]);
$err = (string)stream_get_contents($pipes[2]);
$status = proc_close($node);
check($status === 0 && $out === str_replace('&#039;', '&#39;', htmlspecialchars($crafted . "'<b>&", ENT_QUOTES)), 'a name cannot end the attribute it sits in', $out . substr($err, 0, 200));

harness_finish();
