<?php
/** @joinery-test
 * name: dns_blocklist_sources
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/dns_filtering/includes/BlocklistSources.php, public_html/plugins/dns_filtering/blocklist_sources.json]
 *
 * The list the DNS servers block from (blocklist_sources.json): what the file
 * ships with is usable, and a mistake in it is refused with the place named
 * rather than handed to a DNS server.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** The refusal BlocklistSources gives this file content, '' when it takes it. */
function sources_refusal(array $file): string {
	try {
		BlocklistSources::parse(json_encode($file));
		return '';
	} catch (BlocklistSourcesException $e) {
		return $e->getMessage();
	}
}

section('The file as it ships');
$sources = BlocklistSources::load();
check(count($sources['categories']) > 10, 'It names the categories', (string)count($sources['categories']));
$listed = array_unique(array_merge(...array_values($sources['categories'])));
check(($sources['mirrors'] ?? array()) !== array() && array_diff(array_keys($sources['mirrors']), $listed) === array(),
	'It names other addresses, each for a list a category has');
$again = array();
foreach ($sources['mirrors'] as $url => $others) {
	foreach ($others as $other) {
		if (in_array($other, $listed, true) || basename($other) !== basename($url)) {
			$again[] = $other;
		}
	}
}
check($again === array(), 'Each is another place for the same file', implode(', ', $again));

section('What a DNS server is handed');
$one = array('categories' => array('ads' => array('https://a.example/l.txt')));
check(BlocklistSources::parse(json_encode($one)) === $one + array('skip_domains' => array()),
	'With no mirrors the field is absent: an empty PHP array would reach the server as a list, not a map');
$two = $one + array('mirrors' => array('https://a.example/l.txt' => array('https://b.example/l.txt')), 'skip_domains' => array('LocalHost'));
$read = BlocklistSources::parse(json_encode($two));
check($read['mirrors'] === $two['mirrors'] && $read['skip_domains'] === array('localhost'), 'With mirrors they are carried, in order');

section('Mistakes are refused, with the place named');
check(strpos(sources_refusal($one + array('mirrors' => array('https://typo.example/l.txt' => array('https://b.example/l.txt')))), 'typo.example') !== false,
	'Mirrors of a URL no category lists');
check(strpos(sources_refusal($one + array('mirrors' => array('https://a.example/l.txt' => array('http://b.example/l.txt')))), 'not https') !== false,
	'A mirror that is not https');
check(strpos(sources_refusal($one + array('mirrors' => array('https://a.example/l.txt' => array()))), 'lists no URLs') !== false,
	'A URL with an empty list of mirrors');
check(strpos(sources_refusal(array('categories' => array('ads' => array('http://a.example/l.txt')))), 'not https') !== false,
	'A category URL that is not https');
check(strpos(sources_refusal(array('categories' => array('ads' => array()))), 'lists no URLs') !== false, 'A category with no URL');
check(strpos(sources_refusal(array('categories' => array('Not A Key' => array('https://a.example/l.txt')))), 'not a filter key') !== false,
	'A category key that is no filter key');
check(sources_refusal(array('nothing' => 1)) !== '', 'A file with no categories');

harness_finish();
