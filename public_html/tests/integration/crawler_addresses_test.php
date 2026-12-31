<?php
/** @joinery-test
 * name: crawler_addresses
 * tier: safe
 * env: any
 * needs: []
 * covers: data/seo_page_metadata_class.php, views/documentation.php, views/robots.php, views/sitemap.php, views/license.php, docs/**.md, plugins/**.md, includes/PublicPageBase.php, includes/core_routes.php, includes/DocsScanner.php, theme/**index.php
 */
/**
 * What a search engine is told about the pages that share one path:
 *
 *  - each document has one address, /documentation/cloud-storage, and any other
 *    spelling of it (?doc=cloud_storage) is a permanent forward to that one;
 *  - it names one address as the canonical one: its own at the site the
 *    documentation is published at, whichever site serves it, with nothing of
 *    the query string. When they all named /documentation, a search engine kept
 *    one page of the whole manual; when each site named itself, every site's
 *    copy competed. The license page does the same;
 *  - the sitemap lists every document and the license at that site, and none at
 *    any other;
 *  - every link in the documentation leads somewhere;
 *  - a document that does not exist is a 404 marked noindex;
 *  - robots.txt is never written to the page cache, which would send it back
 *    as HTML and go on sending it after a change; nor is the SSL probe;
 *  - the homepage a theme draws itself (alternate_homepage = /welcome) is not
 *    marked noindex, and says it is a valid page, which is what counts its
 *    visits. A plugin's page at / is pages_wiring's to check;
 *  - a homepage that only sends visitors to another page (/login) is not in
 *    the sitemap; one that shows a page is.
 *
 * Read-only: each request runs in a child process (fixtures/route_in_child.php)
 * with settings changed in its memory only, and with no user agent, so it is
 * taken for a crawler and never counted as a visit.
 *
 * Run: php tests/run.php safe --filter=crawler_addresses
 *
 * @version 1.2 - an address for each document; one license page
 * @version 1.1 - a homepage that forwards is not in the sitemap
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();

/** Ask for a page under settings changed in memory; answers [status, canonical address, whether noindex, the body]. */
function ca_child(string $path, string $query = '', array $settings = array()): array {
	$argv = array_merge(array('', 'route', $path . ($query === '' ? '' : '?' . $query)), $settings);
	$code = '$_GET = array(); parse_str(' . var_export($query, true) . ', $_GET);'
		. '$argv = ' . var_export($argv, true) . ';'
		. 'require ' . var_export(PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php'), true) . ';';
	$proc = proc_open(harness_child_php() . ' -r ' . escapeshellarg($code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	proc_close($proc);
	$status = preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0;
	$canonical = preg_match('/<link rel="canonical" href="([^"]*)"/', $out, $m) ? html_entity_decode($m[1]) : '';
	return array($status, $canonical, (bool)preg_match('/<meta name="robots"[^>]*noindex/i', $out), $out);
}

$base = SupportChatClient::PUBLIC_DOCS_URL;
$own = LibraryFunctions::get_absolute_url('/documentation');

section('Each document has an address of its own');
list($status, $canonical, $noindex) = ca_child('/documentation');
check($status === 200 && $canonical === $base && !$noindex, 'the index names the published one', "$status $canonical");
list($status, $canonical, $noindex) = ca_child('/documentation', 'doc=index');
check($status === 200 && $canonical === $base && !$noindex, 'and so does the same text asked for by its file name', "$status $canonical");
list($status, $canonical, $noindex, $html) = ca_child('/documentation/cloud-storage', 'utm_source=newsletter');
check($status === 200 && $canonical === $base . '/cloud-storage' && !$noindex,
	'a document names its published address, and nothing else the address carried', "$status $canonical");
check(strpos($html, 'class="active" href="/documentation/cloud-storage"') !== false && strpos($html, '/documentation?doc=') === false,
	'its page links the documents at their addresses');
list($status, $canonical, $noindex) = ca_child('/documentation/plugin/mailbox/using-your-own-model');
check($status === 200 && $canonical === $base . '/plugin/mailbox/using-your-own-model' && !$noindex,
	"a plugin's document has one too", "$status $canonical");

check(DocsScanner::published_address('plugin/no_such_plugin/first_steps') === $own . '/plugin/no-such-plugin/first-steps',
	"the documentation of a plugin Joinery does not publish is this site's");
check(DocsScanner::address('/admin/admin_help', 'cloud_storage') === '/admin/admin_help?doc=cloud_storage',
	'the admin viewer takes the document by name');

$lost = array();
$slugs = array();
$tree = DocsScanner::scan_all(PathHelper::getIncludePath('docs'));
foreach ($tree as $docs) {
	foreach ($docs as $doc) {
		$slug = substr(DocsScanner::address(DocsScanner::PUBLIC_PATH, $doc['key']), strlen(DocsScanner::PUBLIC_PATH) + 1);
		$slugs[] = $slug;
		if (DocsScanner::key_for_slug($slug, $tree) !== $doc['key']) $lost[] = $doc['key'];
	}
}
check(count($slugs) > 50 && $lost === array() && count(array_unique($slugs)) === count($slugs),
	'every document is found again by its address, and no two share one', count($slugs) . ' read; ' . implode(', ', $lost));

section('Any other spelling goes to that address');
require_once(PathHelper::getIncludePath('logic/documentation_logic.php'));
foreach (array(
	array('/documentation', 'doc=cloud_storage', '/documentation/cloud-storage'),
	array('/documentation', 'doc=plugin/mailbox/overview&utm_source=newsletter', '/documentation/plugin/mailbox/overview'),
	array('/documentation/cloud_storage', '', '/documentation/cloud-storage'),
	array('/documentation/Cloud-Storage', '', '/documentation/cloud-storage'),
	array('/documentation/index', '', '/documentation'),
	array('/documentation/cloud-storage', '', ''),
	array('/documentation', '', ''),
) as list($path, $query, $expected)) {
	parse_str($query, $asked);
	$asked['doc_path'] = substr($path, strlen(DocsScanner::PUBLIC_PATH));
	$moved_to = documentation_logic($asked)->data['moved_to'];
	list($status) = ca_child($path, $query);
	check($moved_to === $expected && $status === ($expected === '' ? 200 : 301),
		$path . ($query === '' ? '' : "?$query") . ($expected === '' ? ' is one itself' : " to $expected"), "$status $moved_to");
}

section('The sitemap lists the documentation and the license where they are published');
$docs_host = parse_url($base, PHP_URL_HOST);
foreach (array($docs_host => true, 'example.com' => false) as $host => $published) {
	list($status, , , $xml) = ca_child('/sitemap.xml', '', array('webDir=' . $host, 'urls_active=0'));
	$doc = @simplexml_load_string($xml);
	$listed = array();
	foreach ($doc ? $doc->url : array() as $url) {
		if (preg_match('~/(documentation|license)\b~', (string)$url->loc)) $listed[] = (string)$url->loc;
	}
	check($status === 200 && $doc !== false, "$host: the sitemap is valid XML", "$status");
	if ($published) {
		check(in_array($base, $listed, true) && in_array($base . '/cloud-storage', $listed, true)
			&& in_array($base . '/plugin/mailbox/overview', $listed, true), "$host: the index, core's documents and the plugins'", count($listed) . ' listed');
		check(in_array(SupportChatClient::PUBLIC_LICENSE_URL, $listed, true), "$host: the license");
	} else {
		check($listed === array(), "$host: none of its copy", implode(' ', array_slice($listed, 0, 3)));
	}
}

section('Links in the documentation');
$root = rtrim(PathHelper::getIncludePath(''), '/');
$dead = array();
$read = 0;
foreach (DocsScanner::scan_all($root . '/docs') as $docs) {
	foreach (array_merge($docs, $read === 0 ? array(array('key' => 'index')) : array()) as $entry) {
		$loaded = DocsScanner::load_doc($entry['key'], $root . '/docs');
		$html = MarkdownRenderer::rewrite_doc_links(MarkdownRenderer::render($loaded['content']),
			DocsScanner::link_dir($entry['key'], $root . '/docs'), '/documentation');
		$read++;
		preg_match_all('/href="([^"]*)"/', $html, $m);
		foreach ($m[1] as $href) {
			// Another document, a place on the page, another site, or the license page.
			if (!preg_match('~^(/documentation(/|#|$)|#|https?://|mailto:|/license(#|$))~', $href)) $dead[] = $entry['key'] . ': ' . $href;
		}
	}
}
check($read > 50 && $dead === array(), 'each leads to a document that is there', $read . ' read; ' . implode(', ', $dead));
list($status, $canonical, , $html) = ca_child('/license');
check($status === 200 && strpos($html, 'href="LICENSE.md"') === false && strpos($html, 'id="plugin-and-theme-exception"') !== false,
	'the license page has the heading the guide links to, and no link to a file', "$status");
check($canonical === SupportChatClient::PUBLIC_LICENSE_URL, 'and names the published one', $canonical);

section('A document that is not there');
foreach (array(array('/documentation/no-such-document', ''), array('/documentation/plugin/mailbox', ''), array('/documentation', 'doc=no_such_document')) as list($path, $query)) {
	list($status, $canonical, $noindex) = ca_child($path, $query);
	check($status === 404 && $noindex, "$path" . ($query === '' ? '' : "?$query") . ' is a 404 and is not indexed', "$status");
}
list($status, $canonical, $noindex) = ca_child('/documentation', 'doc[]=x');
check($status === 404 && $noindex && $canonical === $own, 'a name sent as a list is a 404, not an error', "$status $canonical");

section('robots.txt');
$routes = require(PathHelper::getIncludePath('includes/core_routes.php'));
check(($routes['dynamic']['/robots.txt']['static_cache'] ?? null) === false, 'is never kept in the page cache');
check(($routes['dynamic']['/sm-ssl-probe.txt']['static_cache'] ?? null) === false, 'nor is the SSL probe, whose answer lasts one check');

$text = "User-agent: *\nDisallow: /admin";
list($status, , , $body) = ca_child('/robots.txt', '', array('robots_text=' . $text));
check($status === 200 && $body === $text . "\n\nSitemap: " . LibraryFunctions::get_absolute_url('/sitemap.xml') . "\n",
	"answers the site's text and the sitemap's address", substr($body, 0, 200));

section('The homepage in the sitemap');
foreach (array('/login' => false, '/welcome' => true) as $homepage => $shown) {
	$settings = array('alternate_homepage=' . $homepage, 'urls_active=0', 'webDir=example.com');
	list($status) = ca_child('/', '', $settings);
	check($status === ($shown ? 200 : 302), "$homepage: / " . ($shown ? 'shows a page' : 'forwards'), "$status");
	list($status, , , $xml) = ca_child('/sitemap.xml', '', $settings);
	$doc = @simplexml_load_string($xml);
	$paths = array();
	foreach ($doc ? $doc->url : array() as $url) $paths[] = parse_url((string)$url->loc, PHP_URL_PATH);
	check($status === 200 && in_array('/site-directory', $paths, true), "$homepage: the sitemap lists the site's pages", "$status");
	check(in_array('/', $paths, true) === $shown, "$homepage: / is " . ($shown ? 'one of them' : 'not one of them'), implode(' ', array_slice($paths, 0, 3)));
}

section('The homepage a theme draws itself');
$views = glob(PathHelper::getIncludePath('theme') . '/*/views/index.php');
check(count($views) > 0, 'some themes have one');
foreach ($views as $view) {
	$theme = basename(dirname($view, 2));
	if ($theme === 'phillyzouk-html5' && !PluginHelper::isPluginActive('event_manager')) {
		harness_skip("$theme: /", 'its homepage lists events, and the event plugin is off here');
		continue;
	}
	list($status, , $noindex) = ca_child('/', '', array('theme_template=' . $theme, 'alternate_homepage=/welcome'));
	check($status === 200 && !$noindex, "$theme: / is not marked noindex", "$status");
	check(strpos((string)file_get_contents($view), "'is_valid_page' => \$is_valid_page") !== false, "$theme: / says it is a valid page");
}

harness_finish();
