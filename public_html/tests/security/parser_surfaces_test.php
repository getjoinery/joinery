<?php
/** @joinery-test
 * name: parser_surfaces
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/_plugin_installers_start.sh]
 */
/**
 * No C parser opens outside bytes in the pool (specs/parser_jail.md).
 *
 * libzip (ZipArchive), zlib (gzdecode, inflate_init), libxml2 (DOMDocument,
 * loadHTML, loadXML, simplexml_load_string) and PharData are named only in
 * the extraction subprocess's code — DocumentText's sandbox side, the
 * extractor script, and every SandboxParserInterface class — or in a file on
 * the list below, each with the reason its bytes are not a stranger's. A new
 * file naming one of them fails here until it is either a sandbox parser or
 * on the list with a reason.
 *
 * Also pinned: the launcher is the second core host installer, the extractor
 * never reads settings, and DocumentText names the launcher outside the tree.
 *
 * Run: php tests/security/parser_surfaces_test.php
 *
 * @version 1.9 - the page views of staff-written content are listed where joinery_pages serves them
 * @version 1.8 - PDFs: the library's document classes only in PdfComposer, its signing classes only in PdfSeal,
 *   qpdf only from PdfWriter (specs/pdf_writer.md C4)
 * @version 1.7 - copyAgentKit() lives in the server rollout run (data/server_rollouts_class.php)
 * @version 1.6 - libmagic (finfo, mime_content_type) is a parser token: a file's type is asked outside the worker
 *   (MimeSniffer, specs/mime_sniff_outside_the_worker.md)
 * @version 1.5 - images: GD's readers, the header read and the EXIF reader are parser tokens; only
 *   ImageCutter's fenced side opens an image (specs/image_decode_in_the_jail.md)
 * @version 1.4 - Route53DnsDriver reads its own API's XML answers (specs/email_provider_sdk_removal.md WP7)
 * @version 1.3 - SeoPageMetadata parses staff-written bodies only; no view outside the listed ones hands it a body
 * @version 1.2 - ReleaseVerifier: verify_release.php's CLI unzips the agent binaries of the release it checks
 * @version 1.1 - BackupObjects reads this site's own gzipped objects index back off its backup storage
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getRootDir();
$site = PathHelper::getSiteRoot();

// ---------------------------------------------------------------------------
section('C parsers on outside bytes run only in the extraction subprocess');

$tokens = array('ZipArchive', 'PharData', 'DOMDocument', 'loadHTML', 'loadXML',
	'simplexml_load_string', 'simplexml_load_file', 'gzdecode', 'inflate_init', 'gzinflate', 'gzuncompress',
	// An image is a stranger's bytes too: GD's readers, the header read and the EXIF reader.
	'imagecreatefromstring', 'imagecreatefromjpeg', 'imagecreatefrompng', 'imagecreatefromgif', 'imagecreatefromwebp',
	'imagecreatefromavif', 'imagecreatefrombmp', 'getimagesize', 'getimagesizefromstring', 'exif_read_data',
	// And so is asking what kind of file some bytes are: libmagic.
	'finfo_open', 'finfo_file', 'finfo_buffer', 'mime_content_type');

// Files that may name a parser in the pool, and why the bytes are not a stranger's.
$allowed = array(
	'includes/DocumentText.php'                          => 'the sandbox side lives in the same class as the parent side',
	'utils/extract_document_text.php'                    => 'the extraction subprocess itself',
	'includes/RouteHelper.php'                           => 'getMimeType() on the site\'s own theme and plugin assets only: a public upload is typed by its stored name (uploadedFileHeaders(), checked below)',
	'includes/ImageDecoder.php'                          => 'ImageCutter\'s engine: called only from ImageCutter::sandboxParse(), inside the subprocess (checked below)',
	'includes/AbstractExtensionManager.php'              => 'a theme or plugin package the owner installed or we signed (S9)',
	'utils/upgrade.php'                                  => 'our own signed release archive',
	'includes/ReleaseVerifier.php'                       => 'utils/verify_release.php only, a CLI never in a request: the agent binaries of a release it is checking against that release\'s statement',
	'plugins/server_manager/includes/publish_upgrade.php' => 'the archive we are building',
	'data/server_rollouts_class.php'                     => 'copyAgentKit() packs our own release\'s agent_dist into the archive we are building; it never opens one',
	'includes/EmailTemplateRenderer.php'                         => 'the deployment\'s own email templates',
	'includes/dns/drivers/NamecheapDnsDriver.php'        => 'the DNS provider\'s API response under our own credentials',
	'includes/dns/drivers/Route53DnsDriver.php'          => 'the DNS provider\'s API response under our own credentials',
	'plugins/server_manager/includes/domain_registrar/NamecheapRegistrar.php' => 'the registrar\'s API response under our own credentials',
	'plugins/mailbox/includes/import/ZipReader.php'      => 'an archive the owner uploaded to import, once, under their eye',
	'plugins/mailbox/includes/import/TarReader.php'      => 'an archive the owner uploaded to import, once, under their eye',
	'includes/ContentPack.php'                           => 'a content pack a superadmin uploaded and reads the plan of before anything applies, at most 2 MB and each member size-checked before it is read',
	'utils/sandbox_plugin.php'                           => 'a CLI never in a request: the zip a plugin author validates on their own site',
	'data/seo_page_metadata_class.php'                   => 'page, post, product and event bodies the site\'s own staff wrote, read to write a search description; a member\'s forum post goes to summarize_untrusted_html(), which never parses',
	'includes/BackupObjects.php'                         => 'this site\'s own objects index, read back off its own backup storage (site credential, or a link its management node signed), size-capped',
);

$dirs = array('includes', 'data', 'logic', 'utils', 'adm', 'views', 'api', 'ajax', 'plugins', 'theme');
$offenders = array();
$sandbox_parsers = array();
$seen_allowed = array();
foreach ($dirs as $dir) {
	$base = $root . '/' . $dir;
	if (!is_dir($base)) continue;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
		$path = $f->getPathname();
		$rel = substr($path, strlen($root) + 1);
		// Tests, fixtures and bundled libraries are not the pool's request path.
		if (preg_match('#(^|/)(tests|fixtures|vendor|node_modules)/#', $rel)) continue;
		$src = @file_get_contents($path);
		if ($src === false) continue;
		if (preg_match('/\bimplements\b[^{]*\bSandboxParserInterface\b/', $src)) {
			$sandbox_parsers[] = $rel;
			continue;
		}
		$hits = array();
		foreach ($tokens as $t) {
			// The three patterns below each need the token's text: a file
			// without it is passed over before they run on it.
			if (stripos($src, $t) === false) continue;
			// Code, not prose: the token as a call or a type, on a line that is not a comment.
			if (preg_match('/^[^*\n]*(?<![A-Za-z0-9_$\\\\])' . preg_quote($t, '/') . '\s*(\(|::|;|,|\)|$)/m', $src)
					|| preg_match('/^[^*\n]*\bnew\s+\\\\?' . preg_quote($t, '/') . '\b/m', $src)
					|| preg_match('/^[^*\n]*->' . preg_quote($t, '/') . '\s*\(/m', $src)) {
				$hits[] = $t;
			}
		}
		if (!$hits) continue;
		if (isset($allowed[$rel])) {
			$seen_allowed[$rel] = true;
			continue;
		}
		$offenders[] = $rel . ' (' . implode(', ', $hits) . ')';
	}
}
check(count($offenders) === 0,
	'every file naming a C parser is a sandbox parser or on the list with a reason',
	$offenders ? implode('; ', $offenders) : count($sandbox_parsers) . ' sandbox parsers, ' . count($seen_allowed) . ' listed');
foreach ($allowed as $rel => $why) {
	if ($rel === 'includes/DocumentText.php' || $rel === 'utils/extract_document_text.php') continue;
	check(isset($seen_allowed[$rel]) || !is_file($root . '/' . $rel),
		'listed exception still names a parser (or is gone): ' . $rel);
}
// The image decoder is on the list because its one caller in the tree is the
// fenced side of ImageCutter. Nothing else may ask it to open an image.
$decoder_callers = array();
foreach ($dirs as $dir) {
	$base = $root . '/' . $dir;
	if (!is_dir($base)) continue;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
		$rel = substr($f->getPathname(), strlen($root) + 1);
		if (preg_match('#(^|/)(tests|fixtures|vendor|node_modules)/#', $rel) || $rel === 'includes/ImageDecoder.php') continue;
		if (preg_match('/^[^*\n]*ImageDecoder::(open|open_bytes|open_shrunk|read_header|read_header_bytes)\s*\(/m', (string)@file_get_contents($f->getPathname()))) {
			$decoder_callers[] = $rel;
		}
	}
}
check($decoder_callers === array('includes/ImageCutter.php'), 'only ImageCutter asks ImageDecoder to open an image', implode(', ', $decoder_callers));
$cutter_src = (string)file_get_contents($root . '/includes/ImageCutter.php');
$fenced_at = strpos($cutter_src, 'THE FENCED SIDE');
check($fenced_at !== false && !preg_match('/ImageDecoder::(open|open_bytes|open_shrunk|read_header)/', substr($cutter_src, 0, $fenced_at)),
	'and ImageCutter asks only on its fenced side: the caller\'s side hands the bytes to the subprocess');
check(in_array('includes/ImageCutter.php', $sandbox_parsers, true), 'includes/ImageCutter.php is a sandbox parser');
check(in_array('includes/MimeSniffer.php', $sandbox_parsers, true), 'includes/MimeSniffer.php is a sandbox parser');
$route_src = (string)file_get_contents($root . '/includes/RouteHelper.php');
check(preg_match('/if \(\$uploaded\) \{.*?return true;\s*\}\s*\/\/ Set content type\s*\$content_type = self::getMimeType/s', $route_src) === 1
	&& substr_count($route_src, 'self::getMimeType(') === 1,
	'RouteHelper asks a file\'s content for its type in one place, after an upload has already been answered');
check(in_array('gd', DocumentText::PARSER_EXTENSIONS, true) && in_array('exif', DocumentText::PARSER_EXTENSIONS, true),
	'the fenced PHP loads gd and exif');

foreach (array('plugins/mailbox/includes/DeliverabilityReportParser.php', 'plugins/mailbox/includes/MailboxHtmlSanitizer.php',
		'plugins/mailbox/includes/GmailFilterExportParser.php', 'plugins/joinery_ai/includes/FetchUrlReader.php',
		'plugins/dns_filtering/includes/ScanUrlPageResources.php', 'plugins/persona_browser/includes/FacebookFeedExtractor.php') as $rel) {
	check(in_array($rel, $sandbox_parsers, true), $rel . ' is a sandbox parser');
}

// SeoPageMetadata parses what it is handed as entity_body_html in the pool, so
// only a view of staff-written content may hand it one. A body a member wrote
// goes in as entity_body_untrusted_html, which is never parsed.
$staff_bodies = array(
	'adm/logic/admin_seo_page_edit_logic.php', 'plugins/email_lists/views/list.php', 'plugins/event_manager/views/event.php',
	'plugins/event_manager/views/location.php', 'plugins/store/views/product.php', 'theme/getjoinery/views/page_marketing.php',
	'theme/xandyliberato-html5/plugins/joinery_pages/views/page.php', 'plugins/joinery_pages/views/page.php', 'plugins/joinery_blog/views/post.php', 'views/video.php',
);
$passes_body = array();
foreach ($dirs as $dir) {
	if (!is_dir($root . '/' . $dir)) continue;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (substr($f->getFilename(), -4) !== '.php' || strpos($f->getPathname(), '/tests/') !== false) continue;
		$rel = substr($f->getPathname(), strlen($root) + 1);
		if ($rel === 'data/seo_page_metadata_class.php') continue;
		if (preg_match('/[\'"]entity_body_html[\'"]/', (string)file_get_contents($f->getPathname()))) $passes_body[] = $rel;
	}
}
sort($passes_body);
sort($staff_bodies);
check($passes_body === $staff_bodies, 'entity_body_html is passed only by the listed views of staff-written content',
	implode(', ', array_merge(array_diff($passes_body, $staff_bodies), array_diff($staff_bodies, $passes_body))));
check(strpos((string)file_get_contents($root . '/plugins/forum/views/topic.php'), 'entity_body_untrusted_html') !== false,
	'a forum topic hands its opening post over as untrusted');
$src = (string)file_get_contents($root . '/data/seo_page_metadata_class.php');
preg_match('/function summarize_untrusted_html.*?\n\t}\n/s', $src, $fn);
check(!empty($fn[0]) && strpos($fn[0], 'visible_dom') === false && strpos($fn[0], 'DOMDocument') === false,
	'summarize_untrusted_html() never reaches the parser');

// ---------------------------------------------------------------------------
section('PDFs are written in one place, sealed in another, and qpdf is run from a third');

// specs/pdf_writer.md C4. The PDF library opens outside PDFs and images, so
// its document classes are named only by the sandbox parser PdfComposer. Its
// signing classes hold the key, so they are named only by PdfSeal, which
// parses nothing. The qpdf program opens outside PDFs, so only PdfWriter
// names it, and only through DocumentText::runTool().
$pdf_rules = array(
	'the PDF library\'s document classes' => array('/^[^*\n]*Com\\\\Tecnick\\\\Pdf\\\\(?!Sign\b)/m', array('includes/PdfComposer.php')),
	'importing an outside PDF' => array('/^[^*\n]*\bsetImportSource(Data|File)\s*\(/m', array('includes/PdfComposer.php')),
	'the PDF library\'s signing classes' => array('/^[^*\n]*Com\\\\Tecnick\\\\Pdf\\\\Sign\b/m', array('includes/PdfSeal.php')),
	'the qpdf program' => array('/^[^*\n]*[\'"\/]qpdf[\'"]/m', array('includes/PdfWriter.php')),
);
$pdf_named = array_fill_keys(array_keys($pdf_rules), array());
foreach ($dirs as $dir) {
	$base = $root . '/' . $dir;
	if (!is_dir($base)) continue;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
		$rel = substr($f->getPathname(), strlen($root) + 1);
		if (preg_match('#(^|/)(tests|fixtures|vendor|node_modules)/#', $rel)) continue;
		$src = (string)@file_get_contents($f->getPathname());
		foreach ($pdf_rules as $what => $rule) {
			if (preg_match($rule[0], $src)) $pdf_named[$what][] = $rel;
		}
	}
}
foreach ($pdf_rules as $what => $rule) {
	sort($pdf_named[$what]);
	check($pdf_named[$what] === $rule[1], $what . ': named only in ' . implode(', ', $rule[1]), implode(', ', $pdf_named[$what]));
}
check(in_array('includes/PdfComposer.php', $sandbox_parsers, true), 'includes/PdfComposer.php is a sandbox parser');
$pdf_writer_src = (string)file_get_contents($root . '/includes/PdfWriter.php');
check(!preg_match('/^[^*\n]*\b(proc_open|exec|shell_exec|passthru|system|popen)\s*\(/m', $pdf_writer_src)
	&& preg_match_all('/^[^*\n]*DocumentText::runTool\(/m', $pdf_writer_src) === 2,
	'PdfWriter starts qpdf through DocumentText::runTool() and no other way');
check(!in_array('curl', DocumentText::PARSER_EXTENSIONS, true), 'the subprocess that parses PDFs is not given the curl extension');

// ---------------------------------------------------------------------------
section('The one XML door');
$door_users = 0;
foreach ($sandbox_parsers as $rel) {
	$src = file_get_contents($root . '/' . $rel);
	check(!preg_match('/^[^*\n]*->loadXML\s*\(/m', $src), $rel . ' parses XML through DocumentText::xmlDoc(), never loadXML() itself');
	foreach (array('LIBXML_NOENT', 'LIBXML_DTDLOAD', 'LIBXML_PARSEHUGE') as $flag) {
		check(!preg_match('/^[^*\n]*\b' . $flag . '\b/m', $src), $rel . ' passes no ' . $flag);
	}
	if (preg_match('/^[^*\n]*->loadHTML\s*\(/m', $src)) {
		check(preg_match('/^[^*\n]*->loadHTML\s*\([^;]*LIBXML_NONET/ms', $src) === 1, $rel . ' loads HTML with LIBXML_NONET');
	}
}

// ---------------------------------------------------------------------------
section('The subprocess and its launcher');
$extract = file_get_contents($root . '/utils/extract_document_text.php');
check(strpos($extract, 'Globalvars') === false, 'the extractor never names Globalvars');
check(strpos($extract, 'ClassAutoloader::restrictToCore()') !== false, 'the extractor resolves core classes only');
check(strpos($extract, 'is_subclass_of($class, \'SandboxParserInterface\'') !== false,
	'the extractor runs only a SandboxParserInterface class');
check(strpos($extract, "strpos(\$real, \$root . '/') !== 0") !== false,
	'and only from a file inside the code tree');

$dt = file_get_contents($root . '/includes/DocumentText.php');
check(strpos($dt, "const JAIL_LAUNCHER = '/usr/local/sbin/joinery-jail'") !== false, 'the launcher lives outside the tree');
check(preg_match('/^[^*\n]*proc_open\s*\(/m', $dt) === 1, 'DocumentText spawns exactly one way');

$runner = @file_get_contents($site . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
$installer = $site . '/maintenance_scripts/install_tools/install_parser_jail.sh';
check($runner !== false && preg_match('/CORE_INSTALLERS="[^"]*install_parser_jail\.sh/', $runner) === 1,
	'the launcher installer is a core host installer, run at every root moment');
check(is_file($installer), 'install_parser_jail.sh ships beside the runner');
foreach (array('x86_64', 'aarch64') as $arch) {
	check(is_file($site . '/maintenance_scripts/install_tools/joinery_jail/bin/joinery-jail-' . $arch),
		'a prebuilt launcher for ' . $arch . ' ships in the tree');
}
$publish = file_get_contents($root . '/plugins/server_manager/includes/publish_upgrade.php');
check(strpos($publish, 'ParserJailPublisher::publish($full_site_dir') !== false
	&& strpos($publish, 'ParserJailPublisher::STATUS_FAILED') !== false,
	'a publish builds the launcher and refuses the release when it cannot');

harness_finish();
