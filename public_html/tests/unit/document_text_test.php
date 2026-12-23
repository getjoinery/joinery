<?php
/** @joinery-test
 * name: document_text
 * tier: safe
 * env: any
 * alone: true   # it checks that no staged file is left in /dev/shm, whoever made it
 * needs: []
 * timeout: 180
 */
/**
 * DocumentText — the core "what does this file say?" extractor.
 *
 * Every fixture is generated at run time by
 * tests/fixtures/documents/generate_fixtures.php, so the suite carries no
 * binary blobs and each fixture's tricky bit stays visible in source.
 *
 * The assertions that matter most are the security ones. An extractor is a
 * program that runs attacker-chosen input through a parser, so the checks here
 * are less about "did it read the docx" and more about what it refuses:
 *
 *   - an XML entity pointing at /etc/passwd must not put /etc/passwd in the
 *     output — and the source-level flag check is what keeps it that way,
 *     because a single LIBXML_NOENT anywhere silently undoes it,
 *   - a 61KB zip expanding to 60MB must be refused before it is read,
 *   - RTF metadata (title, author) and HTML script/style bodies must not leak
 *     into text that a reader will believe is the document's words,
 *   - the output must always be valid UTF-8, because it crosses a JSON
 *     boundary that fails outright on a malformed sequence.
 *
 * Run: php tests/unit/document_text_test.php
 *
 * @version 1.4.0 - sandboxReads() (the allowlist, from inside the fence); runTool() handing a program a file
 * @version 1.3.0 - under the allowlist fence: no /etc/passwd, no /dev/shm, staging in
 *   the run's own folder
 * @version 1.2.0 - the jail: parseWith()/parseWithMany() contract, and the
 *   fence proven from inside where the launcher is installed
 * @version 1.1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../fixtures/documents/generate_fixtures.php');

$dir = sys_get_temp_dir() . '/joinery_docfixtures_' . getmypid();
docfix_generate($dir);
harness_defer(function () use ($dir) {
	foreach (glob($dir . '/*') as $f) { if (is_file($f)) @unlink($f); }
	@rmdir($dir);
});

/** Extract a fixture by name, declaring nothing about its type. */
$read = function (string $name, string $hint = '', int $max = 100000) use ($dir) {
	return DocumentText::extractPath($dir . '/' . $name, $hint, $max);
};

// ── Classification ───────────────────────────────────────────────────────────
section('Classification');
check(DocumentText::categoryForMime('application/pdf') === 'pdf', 'pdf routes to the pdf branch');
check(DocumentText::categoryForMime('APPLICATION/PDF; charset=binary') === 'pdf',
	'a MIME with case and parameters normalizes');
check(DocumentText::categoryForMime('text/x-log') === 'text',
	'an unlisted text/* type falls through to text');
check(DocumentText::categoryForMime('text/html') === 'html',
	'text/html keeps its own parser rather than falling through to text');
check(DocumentText::categoryForMime('application/octet-stream') === null,
	'octet-stream on its own names nothing readable');
check(!DocumentText::isExtractable('application/x-keepass'), 'an encrypted database is not extractable');
check(DocumentText::mimeForExtension('invoice.PDF') === 'application/pdf',
	'a filename resolves to a MIME, case-insensitively');
check(DocumentText::mimeForExtension('secrets.kdbx') === null, 'an unknown extension resolves to nothing');
check(DocumentText::bestMimeGuess('application/octet-stream', 'invoice.pdf') === 'application/pdf',
	'a lying declared type is overridden by the filename (the 71%-of-real-PDFs case)');
check(DocumentText::bestMimeGuess('text/plain', 'notes.pdf') === 'text/plain',
	'a declared type we understand is preferred over the extension');
check(DocumentText::canPreview('application/octet-stream', 'invoice.pdf'),
	'canPreview offers the button on the lying-sender case');
check(!DocumentText::canPreview('application/octet-stream', 'secrets.kdbx'),
	'canPreview withholds it from a type nothing here reads');

// ── Formats ──────────────────────────────────────────────────────────────────
section('Formats — the words come back');

$r = $read('sample.docx');
check($r['status'] === DocumentText::OK && $r['category'] === 'docx', 'docx extracts', json_encode($r['status']));
check(strpos($r['text'], 'Service Agreement') !== false, 'docx heading present');
check(strpos($r['text'], "Service Agreement\nThis agreement") !== false,
	'docx paragraphs are separated, not run together');
check(strpos($r['text'], 'Confidential Author') === false && strpos($r['text'], 'Hidden Doc Title') === false,
	'docx docProps metadata (author, title) stays out of the text');

$r = $read('sample.xlsx');
check($r['status'] === DocumentText::OK && $r['category'] === 'xlsx', 'xlsx extracts');
check(strpos($r['text'], 'Widget, large') !== false,
	'xlsx cell text resolves through sharedStrings (an index, not the text)');
check(strpos($r['text'], "Widget, large\t17") !== false, 'xlsx rows are tab-separated');
check(strpos($r['text'], 'Q3 Orders') !== false, 'xlsx sheets are labelled with their real name');

$r = $read('sample.pptx');
check($r['status'] === DocumentText::OK && $r['category'] === 'pptx', 'pptx extracts');
check(strpos($r['text'], 'Quarterly Review') !== false && strpos($r['text'], 'Supply chain') !== false,
	'pptx text from every slide');
check(strpos($r['text'], 'renewal deadline') !== false, 'pptx speaker notes are included');
check(strpos($r['text'], '[Slide 2]') !== false, 'pptx slides are labelled');

$r = $read('sample.odt');
check($r['status'] === DocumentText::OK && $r['category'] === 'odf', 'odt extracts');
check(strpos($r['text'], "Meeting Notes\nAttendees") !== false, 'odt heading and paragraph are separated');
check(strpos($r['text'], 'ship the preview feature') !== false, 'odt inline spans join into one sentence');

$r = $read('sample.epub');
check($r['status'] === DocumentText::OK && $r['category'] === 'epub', 'epub extracts');
check(strpos($r['text'], 'stormy night') !== false && strpos($r['text'], 'next morning') !== false,
	'epub reads every chapter');

$r = $read('sample.html');
check($r['status'] === DocumentText::OK && $r['category'] === 'html', 'html extracts');
check(strpos($r['text'], "Chapter One\n\nIt was a dark") !== false,
	'a heading does not abut the paragraph after it (the textContent defect)', $r['text']);
check(strpos($r['text'], "Item\tPrice") !== false, 'table cells are tab-separated');

$r = $read('sample.rtf');
check($r['status'] === DocumentText::OK && $r['category'] === 'rtf', 'rtf extracts');
check(strpos($r['text'], 'INV-2291') !== false, 'rtf body text survives');
check(strpos($r['text'], '£') !== false, 'rtf hex escapes decode');
check(strpos($r['text'], '—') !== false, 'rtf unicode escapes decode');
check(strpos($r['text'], 'Overdue notice') !== false, 'rtf text inside a colour group survives');

$r = $read('sample.xml');
check($r['status'] === DocumentText::OK && $r['category'] === 'xml', 'xml extracts');
check(strpos($r['text'], "Ada Lovelace\nAnalytical Engine") !== false,
	'xml values land on their own lines rather than running together');

$r = $read('sample.svg');
check($r['status'] === DocumentText::OK, 'svg extracts');
check(trim($r['text']) === 'Quarterly chart label', 'svg yields its text and no markup', $r['text']);

$r = $read('sample.eml');
check($r['status'] === DocumentText::OK && $r['category'] === 'eml', 'eml extracts');
check(strpos($r['text'], 'Subject: Engine delivery schedule') !== false, 'eml carries the headers a reader wants');
check(strpos($r['text'], 'ships on the fourteenth') !== false, 'eml carries the body');

$r = $read('sample.ics');
check($r['status'] === DocumentText::OK && $r['category'] === 'ics', 'ics extracts');
check(strpos($r['text'], 'Event: Quarterly planning call') !== false, 'ics reads as an event summary');
check(strpos($r['text'], 'Location: Room 4B') !== false, 'ics carries the location');
check(strpos($r['text'], 'Attendee: ada@example.com') !== false, 'ics strips the mailto: prefix');
check(strpos($r['text'], 'charles@example.com') !== false && strpos($r['text'], 'grace@example.com') !== false,
	'ics keeps every attendee, not just the last one on the invite', $r['text']);

foreach (array('sample.txt' => 'shipment', 'sample.md' => 'alignment bug',
		'sample.csv' => 'Gadget', 'sample.json' => 'INV-2291') as $file => $needle) {
	$r = $read($file);
	check($r['status'] === DocumentText::OK && $r['category'] === 'text' && strpos($r['text'], $needle) !== false,
		$file . ' reads as text', $r['status']);
}

$r = $read('sample.zip');
check($r['status'] === DocumentText::OK && $r['category'] === 'archive', 'a zip yields a manifest');
check(strpos($r['text'], 'invoices/march.pdf') !== false, 'the manifest names entries');
check(strpos($r['text'], '3 items') !== false, 'the manifest counts entries');
check(strpos($r['text'], 'Archive of quarterly invoices') === false,
	'nothing inside the archive is decompressed into the preview');

// ── Security ─────────────────────────────────────────────────────────────────
section('Security — what it refuses');

$r = $read('xxe.xml');
check(strpos($r['text'], 'root:') === false && strpos($r['text'], '/bin/') === false,
	'XXE: an entity pointing at /etc/passwd does not put /etc/passwd in the output',
	substr($r['text'], 0, 120));
check($r['status'] !== DocumentText::OK, 'XXE: the document is refused outright', $r['status']);

// The flags are the whole defence, and they are invisible at runtime when
// correct — so they are asserted at the source level too. One LIBXML_NOENT
// anywhere in either file silently turns the check above into a false pass.
$sources = array(
	'includes/DocumentText.php'       => file_get_contents(PathHelper::getIncludePath('includes/DocumentText.php')),
	'utils/extract_document_text.php' => file_get_contents(PathHelper::getIncludePath('utils/extract_document_text.php')),
);
$extract_src = $sources['utils/extract_document_text.php'];
check(strpos($extract_src, 'ClassAutoloader::restrictToCore()') !== false,
	'the extractor resolves core classes only (never the theme chain or the plugin registry)');
check(strpos($extract_src, 'PathHelper::setComposerVendorPath(') !== false,
	'the extractor is handed the vendor path rather than reading the setting');
check(strpos($extract_src, 'Globalvars') === false,
	'the extractor never names Globalvars: under the jail the config file is not readable');
check(strpos($extract_src, 'DocumentText::sweepStaleStaged()') !== false,
	'the stale-staging sweep runs in the child, whose files they are');
foreach ($sources as $label => $src) {
	// The constant's own name appears in this file's comments, so match the
	// token as code would use it, not as prose mentions it.
	foreach (array('LIBXML_NOENT', 'LIBXML_DTDLOAD', 'LIBXML_PARSEHUGE') as $flag) {
		check(!preg_match('/^[^*\n]*\b' . $flag . '\b/m', $src),
			$label . ' passes no ' . $flag);
	}
}
check(substr_count($sources['includes/DocumentText.php'], 'LIBXML_NONET') >= 2,
	'every XML/HTML parse in DocumentText passes LIBXML_NONET');
check(preg_match_all('/->loadXML\s*\(/', $sources['includes/DocumentText.php']) === 1,
	'exactly ONE loadXML call exists — the hardened parse cannot drift into copies');
check(preg_match('/loadXML\s*\(/', $sources['utils/extract_document_text.php']) === 0,
	'the CLI script parses nothing itself — it dispatches to the one XML door');
check(strpos($sources['utils/extract_document_text.php'], "php_sapi_name() !== 'cli'") !== false,
	'the extractor refuses any non-CLI SAPI');

$r = $read('bomb.docx');
check($r['status'] === DocumentText::FAILED, 'zip bomb: a 61KB file expanding to 60MB is refused', $r['status']);
check(strpos((string)$r['detail'], 'too large') !== false, 'zip bomb: the refusal names the reason', (string)$r['detail']);

$r = $read('sample.rtf');
foreach (array('Secret Title' => 'the \\info title', 'Someone Private' => 'the \\info author',
		'Helvetica' => 'the font table', 'Riched20' => 'the generator string') as $needle => $what) {
	check(strpos($r['text'], $needle) === false, 'rtf: ' . $what . ' does not leak into the text');
}

// A skip-list word NESTED inside an already-skipped group (a \pict inside the
// font table) must not shrink the skip to its own depth — the regression leaked
// the rest of the font table into the text as body words.
$r = DocumentText::extractBytes(
	"{\\rtf1{\\fonttbl{\\f0 Helvetica{\\pict deadbeef}LEAKED}}BODY}", 'application/rtf');
check(strpos($r['text'], 'LEAKED') === false && strpos($r['text'], 'Helvetica') === false,
	'rtf: a \\pict nested in the font table does not end the font-table skip', $r['text']);
check(strpos($r['text'], 'BODY') !== false, 'rtf: body text after the nested skip still extracts', $r['text']);

// A \uN whose fallback is a \'hh hex escape — the form Word emits — is ONE
// fallback character; treating the backslash as a stopper rendered every
// non-ASCII character twice.
$r = DocumentText::extractBytes("{\\rtf1\\ansi\\uc1 a\\u8217\\'92b}", 'application/rtf');
check($r['text'] === "a\u{2019}b",
	'rtf: a hex-escape \\u fallback is consumed as the fallback, not rendered as a second character', $r['text']);

$r = $read('sample.html');
check(strpos($r['text'], 'alert(1)') === false, 'html: script bodies are removed, not flattened into text');
check(strpos($r['text'], 'color:red') === false, 'html: style bodies are removed');
check(strpos($r['text'], 'Ignore me') === false, 'html: the head (and its title) is removed');

$r = $read('sample.epub');
check(strpos($r['text'], 'alert(1)') === false && strpos($r['text'], 'color:red') === false,
	'epub: chapter scripts and styles are removed');

// ── Contract ─────────────────────────────────────────────────────────────────
section('Contract');

$r = DocumentText::extractPath($dir . '/nope-does-not-exist.pdf', 'application/pdf');
check($r['status'] === DocumentText::FAILED, 'an unreadable path fails rather than throwing');

$r = DocumentText::extractBytes(random_bytes(4096), 'application/octet-stream');
check($r['status'] === DocumentText::SKIPPED, 'unrecognizable bytes are skipped, not failed', $r['status']);

$r = $read('latin1.txt');
check(mb_check_encoding($r['text'], 'UTF-8'), 'a Latin-1 file comes back as valid UTF-8');
check(json_encode(array('t' => $r['text'])) !== false, 'the extracted text survives json_encode');
check(strpos($r['text'], 'Café') !== false, 'the Latin-1 accents are preserved, not stripped', $r['text']);

$r = $read('sample.docx', '', 40);
check(DocumentText::wasTruncated($r['text']), 'text over the ceiling is truncated and says so');
check(mb_check_encoding($r['text'], 'UTF-8'), 'truncation never splits a UTF-8 sequence');
check(mb_strlen($r['text']) <= 40 + mb_strlen(DocumentText::TRUNCATION_MARKER),
	'truncation respects the character ceiling');

$fromPath = $read('sample.docx');
$fromBytes = DocumentText::extractBytes(file_get_contents($dir . '/sample.docx'), '', 100000);
check($fromPath['text'] === $fromBytes['text'], 'extractPath and extractBytes agree on the same document');
check($fromPath['category'] === $fromBytes['category'], 'and on its category');

check(strpos(DocumentText::toUtf8("Caf\xE9 line", 'unknown-8bit'), 'Café') === 0,
	'a nonsense sender-declared charset falls back to detection rather than failing the extraction');

// A killed child runs none of its own cleanup, so the next child sweeps stale
// staging at startup. Simulate what a SIGKILLed child leaves. Under the jail
// the child is another user and /dev/shm is sticky, so a file THIS user made
// is not its to remove — the property holds for the jail's own files, which
// the gate covers from the outside.
$stale = '/dev/shm/joinery_doctext_staletest';
if (DocumentText::jailAvailable()) {
	harness_skip('a staged file left by a killed child is swept by the next extraction',
		'the jail user cannot remove this user\'s file; the same sweep runs for its own');
} elseif (@file_put_contents($stale, 'x') !== false) {
	@touch($stale, time() - 120);
	DocumentText::extractBytes("plain words\n", 'text/plain');
	check(!file_exists($stale), 'a staged file left by a killed child is swept by the next extraction');
	@unlink($stale);
}

check(count(glob('/dev/shm/joinery_doctext_*')) === 0,
	'container staging leaves nothing behind in /dev/shm');
check(count(glob(sys_get_temp_dir() . '/joinery_doctext_*')) === 0,
	'and nothing in the system temp dir');

// A big input handed to a child that will refuse it must come back promptly.
// The regression this guards: a parent that writes all of stdin before reading
// deadlocks against a child blocked on a full output pipe, and `timeout` turns
// that into a guaranteed 20-second stall on every bad file.
$t0 = microtime(true);
$r = DocumentText::extractBytes(random_bytes(12 * 1024 * 1024), 'application/octet-stream');
$elapsed = microtime(true) - $t0;
check($elapsed < 10, 'a large refused input returns promptly (no stdin/stdout deadlock)',
	round($elapsed, 2) . 's');

// Container disambiguation: a docx that sniffs as a plain zip must still be a
// docx by the time a parser sees it.
check(DocumentText::sniff(file_get_contents($dir . '/sample.docx')) !== '',
	'sniff() answers for a real file');
$refined = DocumentText::refineContainerMime($dir . '/sample.docx', 'application/zip');
check(DocumentText::categoryForMime($refined) === 'docx',
	'a docx sniffed as application/zip is resolved by its members', $refined);
$refined = DocumentText::refineContainerMime($dir . '/sample.zip', 'application/zip');
check(DocumentText::categoryForMime($refined) === 'archive',
	'a plain zip stays a plain zip', $refined);

// ── The parser jail ──────────────────────────────────────────────────────────
section('Sandbox parsers — the same subprocess, a class of the caller\'s');

require_once(__DIR__ . '/../fixtures/documents/JailProbeParser.php');

$r = DocumentText::parseWith('JailProbeParser', 'the bytes', array('marker' => 'm1'));
check($r['status'] === DocumentText::OK && $r['category'] === 'JailProbeParser', 'a parser class runs and names itself', $r['status'] . ' ' . (string)$r['detail']);
$probe = json_decode((string)$r['text'], true);
check(is_array($probe) && ($probe['echo'] ?? null) === 'the bytes', 'the bytes reach sandboxParse() unchanged');
check(is_array($probe) && ($probe['option'] ?? null) === 'm1', 'the options reach it too');

$r = DocumentText::parseWith('JailProbeParser', 'boom');
check($r['status'] === DocumentText::FAILED && strpos((string)$r['detail'], 'boom') !== false,
	'a DocumentTextException from the class is the caller\'s failed result, with its reason', $r['status']);

$r = DocumentText::parseWith('DocumentText', 'x');
check($r['status'] === DocumentText::FAILED, 'a class that is not a SandboxParserInterface is refused before any spawn', $r['status']);
$r = DocumentText::parseWith('NoSuchClassAnywhere', 'x');
check($r['status'] === DocumentText::FAILED, 'an unknown class is refused', $r['status']);

$many = DocumentText::parseWithMany('JailProbeParser', array('a' => 'one', 7 => 'boom', 'c' => 'three'), array('marker' => 'm2'));
check(array_keys($many) === array('a', 7, 'c'), 'parseWithMany keeps the caller\'s keys in order', json_encode(array_keys($many)));
check(is_string($many['a']) && (json_decode($many['a'], true)['echo'] ?? null) === 'one', 'each input is parsed');
check($many[7] === null, 'a failing input is null, and does not take the batch with it');
check(is_string($many['c']) && (json_decode($many['c'], true)['option'] ?? null) === 'm2', 'and the rest still answer');
check(DocumentText::parseWithMany('JailProbeParser', array()) === array(), 'an empty batch spawns nothing and returns nothing');

section('The jail — the fence, from inside');

$here = function_exists('posix_geteuid') ? posix_geteuid() : null;
if (DocumentText::jailAvailable()) {
	$jail = function_exists('posix_getpwnam') ? posix_getpwnam('joinery-jail') : false;
	check(is_array($jail) && (int)$probe['uid'] === (int)$jail['uid'], 'the subprocess is the joinery-jail user', json_encode($probe['uid'] ?? null));
	if (DocumentText::jailFenced()) {
		// The allowlist fence grants no /etc/passwd, so the name is not
		// knowable from inside; the number above is the check.
		check(($probe['passwd_readable'] ?? true) === false, 'it cannot read /etc/passwd (the allowlist fence)');
		check(($probe['shm_writable'] ?? true) === false, 'it cannot write /dev/shm itself, only its own run folder');
		check(($probe['staged_in_run_folder'] ?? false) === true, 'and stages in that run folder');
	} else {
		check(($probe['user'] ?? '') === 'joinery-jail', 'by name as well as number');
	}
	check($probe['socket'] === false, 'it cannot open a socket');
	check($probe['fork'] === false, 'it cannot start a process');
	// Hard on every box, the developer's included: there is no world-writable
	// tree anywhere any more (specs/read_only_tree.md). This used to skip on a
	// 777 tree, which is the state that made the check worth having.
	check($probe['wrote_tree'] === false, 'it cannot write the code tree');
	check(($probe['config_readable'] ?? true) === false,
		'and cannot read the site config',
		'config/Globalvars_site.php is root:www-data 0640; a parser that can read it can read the database password');
	check($probe['staged_mode'] === '0600', 'what it stages is 0600, its own', (string)$probe['staged_mode']);
	check(VaultHealth::checkParserJail()['state'] === 'verified', 'VaultHealth reports the jail verified');
} else {
	check($here === null || (int)$probe['uid'] === (int)$here, 'without the launcher the subprocess is this user (the advisory fallback)');
	check(VaultHealth::checkParserJail()['state'] === 'unmet', 'and VaultHealth says so');
	harness_skip('the fence from inside', 'launcher not installed on this box: run ' . VaultHealth::parserJailInstallCommand());
}
// With or without the launcher: the subprocess cannot give itself an
// extension. dl() is on by default in the command-line PHP, and under `php -n`
// it loaded any extension on the machine by name.
check(is_array($probe) && array_key_exists('dl_loaded', $probe) && $probe['dl_loaded'] === null
	&& in_array((string)($probe['enable_dl'] ?? '1'), array('0', ''), true),
	'the subprocess cannot load an extension it was not started with (enable_dl=0)', json_encode(array($probe['dl_loaded'] ?? null, $probe['enable_dl'] ?? null)));
check(strpos((string)file_get_contents(PathHelper::getIncludePath('includes/SandboxRunner.php')), "'-n', '-d', 'enable_dl=0'") !== false,
	'and a sandboxed plugin\'s PHP is started the same way');
// ── A handler's own data folder ───────────────────────────────────────────────
section('A handler names folders its subprocess may read (sandboxReads)');

require_once(__DIR__ . '/../fixtures/parsers/ReadsProbeParser.php');
require_once(__DIR__ . '/../fixtures/parsers/NoReadsProbeParser.php');

$tree = realpath(PathHelper::getRootDir());
$fonts = $tree . '/includes/pdf_fonts';
$scratch_reads = harness_owned_scratch_dir('document_text_reads');
@symlink($fonts, $scratch_reads . '/fonts_link');

ReadsProbeParser::$declare = array($fonts);
$verdict = DocumentText::sandboxReadFolders('ReadsProbeParser');
check($verdict['refused'] === null && $verdict['folders'] === array($fonts), 'a real folder under includes/ is accepted', json_encode($verdict));
ReadsProbeParser::$declare = array($fonts . '/', $fonts . '/core');
$verdict = DocumentText::sandboxReadFolders('ReadsProbeParser');
check($verdict['refused'] === null && $verdict['folders'] === array($fonts, $fonts . '/core'), 'a trailing slash and a folder beneath one are too', json_encode($verdict));
check(DocumentText::sandboxReadFolders('NoReadsProbeParser') === array('folders' => array(), 'refused' => null), 'a handler that declares nothing gets nothing');

$refused_shapes = array(
	'a folder outside the tree' => array('/etc'),
	'includes/ itself' => array($tree . '/includes'),
	'the whole tree' => array($tree),
	'the site\'s config folder' => array(dirname($tree) . '/config'),
	'a folder of code outside includes/' => array($tree . '/data'),
	'the folder the handler sits in' => array($tree . '/tests/fixtures/parsers'),
	'a file' => array($fonts . '/README.md'),
	'a folder that is not there' => array($fonts . '/no_such_folder'),
	'a link to an allowed folder' => array($scratch_reads . '/fonts_link'),
	'a name that climbs back out' => array($fonts . '/../../config'),
	'a relative name' => array('includes/pdf_fonts'),
	'something that is not a name' => array(array($fonts)),
	'one bad entry among good ones' => array($fonts, '/etc'),
);
foreach ($refused_shapes as $what => $declared) {
	ReadsProbeParser::$declare = $declared;
	$verdict = DocumentText::sandboxReadFolders('ReadsProbeParser');
	check($verdict['folders'] === array() && is_string($verdict['refused']) && strpos($verdict['refused'], 'ReadsProbeParser::sandboxReads()') === 0,
		'refused: ' . $what, json_encode($verdict));
}
$r = DocumentText::parseWith('ReadsProbeParser', 'x', array('path' => '/etc/hostname'));
check($r['status'] === DocumentText::FAILED && strpos((string)$r['detail'], 'sandboxReads()') !== false,
	'a refused declaration fails the parse before anything is started, with the reason', $r['status'] . ' ' . (string)$r['detail']);
check(DocumentText::parseWithMany('ReadsProbeParser', array('a' => 'x')) === array('a' => null), 'and a batch the same way');

ReadsProbeParser::$declare = array($fonts);
$r = DocumentText::parseWith('ReadsProbeParser', 'x', array('path' => $fonts . '/core/helvetica.json'));
$seen = json_decode((string)$r['text'], true);
check($r['status'] === DocumentText::OK && ($seen['readable'] ?? false) === true && $seen['bytes'] > 100,
	'the handler that declared the folder reads a data file in it', $r['status'] . ' ' . (string)$r['detail']);
if (DocumentText::jailAvailable() && DocumentText::jailFenced()) {
	$r = DocumentText::parseWith('NoReadsProbeParser', 'x', array('path' => $fonts . '/core/helvetica.json'));
	$seen = json_decode((string)$r['text'], true);
	check($r['status'] === DocumentText::OK && ($seen['readable'] ?? true) === false,
		'inside the fence, a handler that declared nothing cannot read the same file', (string)$r['text']);
	$r = DocumentText::parseWith('ReadsProbeParser', 'x', array('path' => dirname($tree) . '/config/Globalvars_site.php'));
	$seen = json_decode((string)$r['text'], true);
	check($r['status'] === DocumentText::OK && ($seen['readable'] ?? true) === false, 'and the declaring one still cannot read the site config');
} else {
	harness_skip('a handler that declared nothing cannot read the folder', 'the allowlist fence is not installed on this box');
}

// ── A program that reads a file, not its standard input ───────────────────────
section('runTool() hands a program its input as a file');

check(DocumentText::featuresIn('usage ... JOINERY_JAIL_INTERFACE=2 JOINERY_JAIL_FEATURES=watch-fd,stdin-file ...') === array('watch-fd', 'stdin-file'),
	'the launcher\'s features are the names after its mark');
check(DocumentText::featuresIn('JOINERY_JAIL_FEATURES=watch-fd,stdin-fileusage') === array(), 'a list that does not end at a space is not believed');
check(DocumentText::featuresIn('JOINERY_JAIL_FEATURES=watch-fd usage') === array('watch-fd') && DocumentText::featuresIn('JOINERY_JAIL_INTERFACE=2') === array(),
	'an older launcher names fewer, and the first allowlist launcher none');
check(is_array(DocumentText::jailFeatures()) && (DocumentText::jailAvailable() || DocumentText::jailFeatures() === array()), 'with no launcher there are none');
check(DocumentText::featuresIn('JOINERY_JAIL_INTERFACE=2 JOINERY_JAIL_FEATURES=watch-fd,stdin-file,socket usage') === array('watch-fd', 'stdin-file', 'socket'),
	'a launcher with a daemon names the socket');

// The launcher has two entrances, and the kept "it runs" answer is one per entrance.
$status_was = PhpSandbox::$status_path;
$status_file = tempnam(sys_get_temp_dir(), 'dt_status_');
file_put_contents($status_file, "Name:\tphp\nNoNewPrivs:\t1\nSeccomp:\t2\n");
PhpSandbox::$status_path = $status_file;
$as_fenced = DocumentText::jailEntrance();
file_put_contents($status_file, "Name:\tphp\nNoNewPrivs:\t0\n");
$as_free = DocumentText::jailEntrance();
PhpSandbox::$status_path = $status_was;
unlink($status_file);
check($as_fenced === 'socket' && $as_free === 'direct', 'a process that may not gain privileges uses the socket entrance, any other the direct one');
$dt_source = (string)file_get_contents(PathHelper::getIncludePath('includes/DocumentText.php'));
check(strpos($dt_source, "php_uname('r') . ':' . \$entrance") !== false && strpos($dt_source, "'/cache/parser_jail_runs_' . \$entrance . '.json'") !== false,
	'jailRuns() keeps its answer under the entrance, in memory and in the cache folder, so one entrance never answers for the other');
check(strpos($sources['includes/SandboxRunner.php'] ?? (string)file_get_contents(PathHelper::getIncludePath('includes/SandboxRunner.php')), "DocumentText::jailFeatures()") !== false
	&& strpos((string)file_get_contents(PathHelper::getIncludePath('includes/SandboxRunner.php')), 'JOINERY_JAIL_FEATURES') === false,
	'SandboxRunner asks that one reader, and keeps no copy of the mark');

$tool_argv = array('/bin/cat', DocumentText::STDIN_FILE_TOKEN);
$plan = DocumentText::toolCommand($tool_argv, 10, 268435456, array(), true, true, true, array('watch-fd', 'stdin-file'));
check($plan['mode'] === 'fence' && in_array('--stdin-file=1', $plan['cmd'], true) && in_array(DocumentText::STDIN_FILE_TOKEN, $plan['cmd'], true)
	&& $plan['own_file'] === false && array_search('--stdin-file=1', $plan['cmd'], true) < array_search('--', $plan['cmd'], true),
	'a launcher with the feature is asked to stage the file, and the token is left for it', json_encode($plan['cmd']));
foreach (array('an allowlist launcher without the feature' => array(true, array('watch-fd')), 'the deny-list launcher' => array(false, array())) as $what => $installed) {
	$plan = DocumentText::toolCommand($tool_argv, 10, 268435456, array(), true, true, $installed[0], $installed[1]);
	check($plan['mode'] === 'unavailable' && $plan['cmd'] === array(), $what . ' starts nothing: unavailable', json_encode($plan));
}
$plan = DocumentText::toolCommand($tool_argv, 10, 268435456, array(), true, false, false, array());
check($plan['mode'] === 'plain' && $plan['own_file'] === true && $plan['cmd'][0] === 'timeout', 'with no launcher the caller stages its own file', json_encode($plan['cmd']));
$plan = DocumentText::toolCommand(array('/bin/cat', 'x' . DocumentText::STDIN_FILE_TOKEN), 10, 268435456, array(), true, false, false, array());
check($plan['mode'] === 'refused', 'a command with nowhere to put the file is refused', json_encode($plan));
$plan = DocumentText::toolCommand(array('/bin/cat'), 10, 268435456, array(), false, true, true, array('watch-fd'));
check($plan['mode'] === 'fence' && !in_array('--stdin-file=1', $plan['cmd'], true), 'a tool that reads standard input is run as before, whatever the launcher\'s age');

$every_byte = '';
for ($i = 0; $i < 256; $i++) $every_byte .= chr($i);
$payload = str_repeat($every_byte, 300);
$tool = DocumentText::runTool(array('/bin/sh', '-c', 'cat "$1"; stat -c " %a %n" "$1" >&2; wc -c >&2', 'x', DocumentText::STDIN_FILE_TOKEN),
	$payload, 10, 268435456, false, 200000, array(), 'pdf');
check($tool['exit'] === 0 && $tool['stdout'] === $payload && $tool['unavailable'] === false && $tool['fenced'] === false,
	'not fenced: the program finds every byte in a file named where the token stood', 'exit ' . $tool['exit'] . ' ' . strlen($tool['stdout']));
check(preg_match('#^ 600 (' . preg_quote(rtrim(sys_get_temp_dir(), '/'), '#') . '/' . DocumentText::TOOL_INPUT_PREFIX . '[0-9a-f]{24}\.pdf)\n0\s*$#', $tool['stderr'], $staged) === 1,
	'the file is 0600, in the temporary directory, carries the extension asked for, and standard input is empty', $tool['stderr']);
check(isset($staged[1]) && !file_exists($staged[1]), 'and it is gone when the program ends');
$tool = DocumentText::runTool($tool_argv, 'abc', 10, 268435456, true, 4096, array(), true);
if (DocumentText::jailAvailable() && !in_array('stdin-file', DocumentText::jailFeatures(), true)) {
	check($tool['unavailable'] === true && $tool['stdout'] === '' && $tool['exit'] === 125, 'fenced, with this box\'s older launcher: unavailable, and nothing ran', json_encode($tool));
} else {
	check($tool['unavailable'] === false && $tool['exit'] === 0 && $tool['stdout'] === 'abc', 'fenced (or with no launcher at all): the program reads the file', json_encode($tool));
}

$stale = rtrim(sys_get_temp_dir(), '/') . '/' . DocumentText::TOOL_INPUT_PREFIX . 'stale_' . getmypid();
$fresh = rtrim(sys_get_temp_dir(), '/') . '/' . DocumentText::TOOL_INPUT_PREFIX . 'fresh_' . getmypid();
file_put_contents($stale, 'left by a killed worker');
touch($stale, time() - 600);
file_put_contents($fresh, 'in use by another worker');
$mine = DocumentText::toolInputFile('x', 10);
check(is_string($mine) && !file_exists($stale), 'a file of the caller\'s own prefix older than a run could be using is swept');
check(file_exists($fresh), 'and a fresh one is left alone');
@unlink($fresh);
if (is_string($mine)) @unlink($mine);

check(strpos($sources['includes/DocumentText.php'], "JAIL_LAUNCHER = '/usr/local/sbin/joinery-jail'") !== false,
	'the launcher lives outside the tree, where the web user cannot replace it');
check(strpos($sources['includes/DocumentText.php'], 'JAIL_REQUIRED = false') !== false,
	'a missing launcher is advisory in this release (the flip is one constant)');

section('A class map removed as a read starts');
if (!DocumentText::jailAvailable()) {
	harness_skip('The launcher\'s own refusal', 'the parser jail is not installed here');
} else {
	// The real launcher's words for a file that is gone, and for another refusal.
	$launch = function (string $grant): array {
		$proc = proc_open(array(DocumentText::JAIL_LAUNCHER, '--timeout=5', '--read=' . $grant, '--', '/bin/true'),
			array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('pipe', 'w')), $pipes);
		$said = (string)stream_get_contents($pipes[2]);
		fclose($pipes[2]);
		return array(proc_close($proc), $said);
	};
	list($exit, $said) = $launch('/nonexistent/cache/class_map.json');
	check(DocumentText::classMapWentAway($exit, $said), 'the launcher refusing over a missing class map is known, and the read runs again', $exit . ' ' . trim($said));
	list($exit, $said) = $launch('/nonexistent/cache/other.json');
	check($exit === 125 && !DocumentText::classMapWentAway($exit, $said), 'a refusal over any other file is not', $exit . ' ' . trim($said));
	check(!DocumentText::classMapWentAway(1, 'grant /x/class_map.json: no such file or directory'), 'nor the same words from a parser that ran');
}

section('What a child that never read its input leaves to run again');
$pump = new ReflectionMethod('DocumentText', 'pump');
$pumped = function (string $script, string $input) use ($pump): array {
	$proc = proc_open(array('/bin/sh', '-c', $script), array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes);
	$args = array($pipes, &$input, 0);
	$out = $pump->invokeArgs(null, $args);
	proc_close($proc);
	return array(strlen($input), strlen($out['stdout']));
};
check($pumped('exit 125', str_repeat('x', 5000))[0] === 5000, 'a small input is still whole');
check($pumped('exit 125', str_repeat('x', 3000000))[0] === 3000000, 'and so is a large one');
check($pumped('cat', str_repeat('x', 3000000)) === array(0, 3000000), 'a large one that was read is let go, and its answer is whole');

harness_finish();
