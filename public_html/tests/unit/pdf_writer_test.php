<?php
/** @joinery-test
 * name: pdf_writer
 * tier: safe
 * env: any
 * needs: []
 * timeout: 300
 */
/**
 * PdfWriter - the one door for making and stamping PDFs - with PdfComposer
 * (the jailed builder) and PdfSeal (the signing).
 *
 * The checks that matter most are about what must not happen: a typed form
 * value silently missing from the stamped copy, a character silently dropped,
 * HTML reaching a file or a URL, the sealing key reaching the subprocess, a
 * byte range from that subprocess trusted without being checked, a memory
 * fatal no caller can catch, an HTML mark that runs past its page answering
 * a page list the file does not have.
 *
 * Fixtures are written by hand at run time (tests/fixtures/pdf/pdf_fixtures.php).
 *
 * Blank-document checks run on every box. Checks that start from an outside
 * PDF need the `qpdf` program and are skipped, by name, where it is absent.
 * Where the installed parser-jail launcher cannot hand a program a file
 * (older than 2.2.0), `qpdf` is run outside it for this suite only and the
 * suite says so. JOINERY_TEST_QPDF may name a `qpdf` to use where none is
 * installed.
 *
 * The seal uses an identity minted in memory. The stored identity, its
 * renewal and the certificate table are tests/functional/pdf_seal_identity_test.php.
 *
 * Run: php tests/unit/pdf_writer_test.php
 *
 * @version 1.1
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../fixtures/pdf/pdf_fixtures.php');

$scratch = harness_scratch_dir('pdf_writer');
$seam = function (string $class, string $property, $value): void {
	$p = new ReflectionProperty($class, $property);
	$p->setValue(null, $value);
};
$read = function (string $pdf): string {
	$r = DocumentText::extractBytes($pdf, 'application/pdf', 200000);
	return (string)$r['text'];
};
$run = function (array $cmd, string $stdin = ''): array {
	$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($proc)) return array('exit' => 127, 'out' => '', 'err' => 'could not start');
	fwrite($pipes[0], $stdin);
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	return array('exit' => proc_close($proc), 'out' => (string)$out, 'err' => (string)$err);
};

/**
 * Each page's drawn text, in file order: a list of [text, x, y-from-the-top]
 * per page that has any. Read from the content streams, which the library
 * writes one per page in page order.
 */
$texts = function (string $pdf, array $heights): array {
	$out = array();
	if (!preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m)) return $out;
	foreach ($m[1] as $raw) {
		$plain = @gzuncompress($raw);
		if ($plain === false) $plain = $raw;
		if (!preg_match_all('/([\d.]+) ([\d.]+) Td \((.*?)\) Tj/', $plain, $t, PREG_SET_ORDER)) continue;
		$h = (float)($heights[count($out)] ?? 0);
		$page = array();
		foreach ($t as $one) $page[] = array($one[3], (float)$one[1], round($h - (float)$one[2], 2));
		$out[] = $page;
	}
	return $out;
};
$has = function (array $page, string $text): bool {
	foreach ($page as $one) if ($one[0] === $text) return true;
	return false;
};

$sources = array(
	'includes/PdfWriter.php' => (string)file_get_contents(PathHelper::getIncludePath('includes/PdfWriter.php')),
	'includes/PdfComposer.php' => (string)file_get_contents(PathHelper::getIncludePath('includes/PdfComposer.php')),
	'includes/PdfSeal.php' => (string)file_get_contents(PathHelper::getIncludePath('includes/PdfSeal.php')),
);

// An identity of this run's own, never the site's.
$minted = PdfSeal::mint('pdf-writer.test');
check(is_array($minted), 'a sealing certificate and key can be minted with PHP\'s own OpenSSL');
$identity = PdfSeal::fromPem((string)$minted['certificate'], (string)$minted['key']);
check(is_array($identity) && $identity['name'] === 'pdf-writer.test document seal' && strlen($identity['fingerprint']) === 64,
	'it is named for the host and known by its fingerprint', json_encode($identity['name'] ?? null));
$other = PdfSeal::mint('other.test');
check(PdfSeal::fromPem((string)$minted['certificate'], (string)$other['key']) === null,
	'a certificate with somebody else\'s key is not an identity');
$seam('PdfSeal', 'identity', $identity);

$png = pdffix_signature_png();
$fonts_before = array();
$font_dir = PathHelper::getRootDir() . '/' . PdfComposer::FONT_FOLDER;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($font_dir, FilesystemIterator::SKIP_DOTS)) as $f) {
	$fonts_before[$f->getPathname()] = hash_file('sha256', $f->getPathname());
}
check(count($fonts_before) >= 20 && isset($fonts_before[$font_dir . '/core/LICENSE'], $fonts_before[$font_dir . '/dejavu/LICENSE']),
	'the font folder holds the definitions, each family with its licence', (string)count($fonts_before));

// ── A document of our own ─────────────────────────────────────────────────────
section('A document from blank pages');

$r = PdfWriter::compose(array(
	'pages' => array(array('blank' => array(612, 792)), array('blank' => array(792, 612))),
	'images' => array('sig' => $png),
	'marks' => array(
		array('page' => 1, 'kind' => 'image', 'image' => 'sig', 'x' => 72, 'y' => 60, 'w' => 150, 'h' => 50),
		array('page' => 1, 'kind' => 'text', 'text' => 'Signed by Jane Example', 'x' => 72, 'y' => 130, 'size' => 10, 'color' => '#0000a0'),
		array('page' => 1, 'kind' => 'text', 'text' => 'Café “quoted” €5', 'x' => 72, 'y' => 150),
		array('page' => 2, 'kind' => 'html', 'html' => '<h2>Certificate of completion</h2><table border="1"><tr><td>Signer</td><td>Jane Tabular</td></tr></table>', 'x' => 72, 'y' => 72, 'w' => 468),
	),
	'title' => 'Service agreement',
));
check($r['status'] === PdfWriter::OK && strncmp((string)$r['bytes'], '%PDF-', 5) === 0, 'a recipe with no outside PDF composes', $r['status'] . ' ' . (string)$r['detail']);
check($r['pages'] === array(array('width' => 612.0, 'height' => 792.0), array('width' => 792.0, 'height' => 612.0)),
	'and reports each page\'s size', json_encode($r['pages']));
check($r['seal'] === null && $r['warnings'] === array(), 'unsealed, with nothing to warn about', json_encode($r['warnings']));
$words = $read((string)$r['bytes']);
check(strpos($words, 'Signed by Jane Example') !== false, 'a text mark is on the page', substr($words, 0, 200));
check(strpos($words, 'Café “quoted” €5') !== false, 'accents, curly quotes and the euro sign survive in the plain font', substr($words, 0, 200));
check(strpos($words, 'Certificate of completion') !== false && strpos($words, 'Jane Tabular') !== false, 'an HTML mark is on its page, table included');
check(strpos((string)$r['bytes'], '/Subtype /Image') !== false || strpos((string)$r['bytes'], '/Subtype/Image') !== false, 'an image mark put an image in the file');
check(strpos((string)$r['bytes'], 'Service agreement') !== false, 'the title is the document\'s');
$plain_bytes = (string)$r['bytes'];

section('Characters a font lacks');

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'text', 'text' => 'Łukasz Ωμέγα Привет', 'x' => 72, 'y' => 100),
)));
$words = $read((string)$r['bytes']);
check($r['status'] === PdfWriter::OK && $r['warnings'] === array() && strpos($words, 'Łukasz') !== false && strpos($words, 'Привет') !== false,
	'Polish, Greek and Cyrillic are drawn (the wide font), with no warning', json_encode($r['warnings']) . ' ' . substr($words, 0, 80));
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'text', 'text' => 'Signer 王小明 Ltd', 'x' => 72, 'y' => 100),
)));
$words = $read((string)$r['bytes']);
check($r['status'] === PdfWriter::OK && in_array(PdfWriter::WARN_CHARACTERS_REPLACED, $r['warnings'], true),
	'a character neither font has is a warning, never a silent loss', json_encode($r['warnings']));
check($r['replaced'] === '王小明', 'and the answer names the characters', $r['replaced']);
check(strpos($words, 'Signer ??? Ltd') !== false, 'each is drawn as a question mark', substr($words, 0, 80));

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'text', 'text' => "John Smith\n", 'x' => 72, 'y' => 100),
	array('page' => 1, 'kind' => 'text', 'text' => "left\tright", 'x' => 72, 'y' => 120),
)));
$words = $read((string)$r['bytes']);
check($r['status'] === PdfWriter::OK && $r['warnings'] === array() && $r['replaced'] === '' && strpos($words, 'John Smith') !== false && strpos($words, 'left right') !== false,
	'a line break or a tab in a text mark is a space, not a missing character (a typed value ends in a newline)', json_encode($r['warnings']) . ' ' . json_encode($words));

section('HTML reads no file and no URL');

$picture = $scratch . '/picture.png';
file_put_contents($picture, $png);
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'x' => 72, 'y' => 72, 'w' => 400,
		'html' => '<p>Before</p><img src="' . $picture . '" width="100" height="40"><img src="file://' . $picture . '"><img src="'
			. $font_dir . '/../../config/x.png"><img src="http://127.0.0.1:9/x.png"><img src="https://example.invalid/x.png"><p>After</p>'),
)));
check($r['status'] === PdfWriter::OK, 'a mark naming pictures by path and by URL still composes', $r['status'] . ' ' . (string)$r['detail']);
check(strpos((string)$r['bytes'], '/Subtype /Image') === false && strpos((string)$r['bytes'], '/Subtype/Image') === false,
	'and no picture was read into the document');
$words = $read((string)$r['bytes']);
check(strpos($words, 'Before') !== false && strpos($words, 'After') !== false, 'the words around them are drawn');

section('An HTML mark that runs past its page');

$rows = '';
for ($i = 1; $i <= 120; $i++) $rows .= '<tr><td>Row ' . $i . '</td><td>value ' . $i . '</td></tr>';
$long = '<h2>Certificate</h2><table border="1">' . $rows . '</table>';
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792)), array('blank' => array(792, 612))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'html' => $long, 'x' => 72, 'y' => 72, 'w' => 468),
	array('page' => 1, 'kind' => 'text', 'text' => 'Listed after', 'x' => 300, 'y' => 50),
	array('page' => 2, 'kind' => 'text', 'text' => 'On recipe page two', 'x' => 300, 'y' => 50),
)));
check($r['status'] === PdfWriter::OK, 'a table too long for its page composes', $r['status'] . ' ' . (string)$r['detail']);
$letter = array('width' => 612.0, 'height' => 792.0);
check($r['pages'] === array($letter, $letter, $letter, array('width' => 792.0, 'height' => 612.0)),
	'the page list answered is the finished file\'s: added pages the size of the page they continue, straight after it', json_encode($r['pages']));
check($r['recipe_pages'] === array(1, 4), 'and each recipe page is told which finished page it became', json_encode($r['recipe_pages']));
$seen = $texts((string)$r['bytes'], array_column($r['pages'], 'height'));
check(count($seen) === 4 && $has($seen[0], 'Row 1') && !$has($seen[0], 'Row 120') && $has($seen[2], 'Row 120'),
	'the table runs from its page through the added ones, in order', (string)count($seen));
check($has($seen[0], 'Listed after'), 'a mark listed after it on the same page is drawn on that page, not on an added one');
check(count($seen) === 4 && $has($seen[3], 'On recipe page two') && count($seen[3]) === 1, 'and a later recipe page keeps its own marks');
$clear = function (array $seen, array $touched, float $top, float $bottom, float $height): bool {
	foreach ($touched as $n => $at) {
		foreach ($seen[$at] as $one) {
			if (strncmp($one[0], 'Row', 3) !== 0 && strncmp($one[0], 'value', 5) !== 0) continue;
			if ($n > 0 && $one[2] < $top) return false;
			if ($one[2] > $height - $bottom) return false;
		}
	}
	return true;
};
check($clear($seen, array(0, 1, 2), 36, 36, 792), 'with nothing said, 36 points stay clear at the top of an added page and the bottom of every page');

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'html' => $long, 'x' => 72, 'y' => 72, 'w' => 468, 'top' => 100, 'bottom' => 120),
)));
$seen = $texts((string)$r['bytes'], array_column($r['pages'], 'height'));
check($r['status'] === PdfWriter::OK && count($r['pages']) === 3 && count($seen) === 3 && $clear($seen, array(0, 1, 2), 100, 120, 792) && !$clear($seen, array(0, 1, 2), 100, 300, 792),
	'top and bottom set the clear space', json_encode($r['pages']));

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792)), array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'html' => $long, 'x' => 36, 'y' => 72, 'w' => 250),
	array('page' => 1, 'kind' => 'html', 'html' => '<p>Second column</p>' . str_repeat('<p>More of it</p>', 80), 'x' => 320, 'y' => 72, 'w' => 250),
)));
$seen = $texts((string)$r['bytes'], array_column($r['pages'], 'height'));
check($r['status'] === PdfWriter::OK && $r['recipe_pages'] === array(1, count($r['pages'])) && $has($seen[0], 'Row 1') && $has($seen[0], 'Second column') && $has($seen[1], 'More of it'),
	'a second HTML mark on the page starts on that page too, and continues on the pages already added', json_encode($r['recipe_pages']));

$many = array_fill(0, PdfWriter::MAX_PAGES - 1, array('blank' => array(612, 792)));
$many[] = array('blank' => array(612, 792));
$r = PdfWriter::compose(array('pages' => $many, 'marks' => array(
	array('page' => PdfWriter::MAX_PAGES, 'kind' => 'html', 'html' => $long, 'x' => 72, 'y' => 72, 'w' => 468))));
check($r['status'] === PdfWriter::TOO_LARGE && strpos((string)$r['detail'], 'pages') !== false && $r['bytes'] === null,
	'pages an HTML mark adds count toward the page limit', $r['status'] . ' ' . (string)$r['detail']);
unset($many);

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'html' => '<p>x</p>', 'x' => 72, 'y' => 72, 'w' => 468, 'top' => 400, 'bottom' => 380))));
check($r['status'] === PdfWriter::FAILED && strpos((string)$r['detail'], 'no room') !== false, 'clear space that leaves no room to write is refused', $r['status'] . ' ' . (string)$r['detail']);
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'html', 'html' => '<p>x</p>', 'x' => 72, 'y' => 72, 'w' => 468, 'bottom' => -5))));
check($r['status'] === PdfWriter::FAILED, 'and so is clear space below zero', $r['status'] . ' ' . (string)$r['detail']);

section('What a recipe may not ask for');

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(array('page' => 2, 'kind' => 'text', 'text' => 'x', 'x' => 1, 'y' => 1))));
check($r['status'] === PdfWriter::FAILED && strpos((string)$r['detail'], 'page 2 of 1') !== false, 'a mark on a page that is not there is refused, with the reason', (string)$r['detail']);
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'images' => array('gif' => "GIF89a\x01\x00\x01\x00"), 'marks' => array(
	array('page' => 1, 'kind' => 'image', 'image' => 'gif', 'x' => 1, 'y' => 1, 'w' => 10, 'h' => 10))));
check($r['status'] === PdfWriter::FAILED && strpos((string)$r['detail'], 'neither PNG nor JPEG') !== false, 'an image that is neither PNG nor JPEG is refused before the library sees it', (string)$r['detail']);
$r = PdfWriter::compose(array('marks' => array()));
check($r['status'] === PdfWriter::FAILED, 'a recipe with neither a source nor pages is refused', $r['status']);
$r = PdfWriter::compose(array('pages' => array(array('source' => 1))));
check($r['status'] === PdfWriter::FAILED, 'a source page with no source is refused', $r['status'] . ' ' . (string)$r['detail']);

section('Limits: told before anything is opened');

$t = microtime(true);
$r = PdfWriter::compose(array('source' => str_repeat('x', PdfWriter::MAX_SOURCE_BYTES + 1)));
check($r['status'] === PdfWriter::TOO_LARGE, 'a source one byte over is too large (and was never read: it is not even a PDF)', $r['status'] . ' ' . (string)$r['detail']);
$r = PdfWriter::normalize(str_repeat('x', PdfWriter::MAX_SOURCE_BYTES + 1));
check($r['status'] === PdfWriter::TOO_LARGE && $r['bytes'] === null, 'normalize() says the same');
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'images' => array('a' => str_repeat('x', PdfWriter::MAX_IMAGE_BYTES), 'b' => 'x')));
check($r['status'] === PdfWriter::TOO_LARGE, 'images over the limit together are too large', $r['status']);
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array_fill(0, PdfWriter::MAX_MARKS + 1, array('page' => 1, 'kind' => 'text', 'text' => 'x', 'x' => 1, 'y' => 1))));
check($r['status'] === PdfWriter::TOO_LARGE, 'one mark too many is too large', $r['status']);
$r = PdfWriter::compose(array('pages' => array_fill(0, PdfWriter::MAX_PAGES + 1, array('blank' => array(612, 792)))));
check($r['status'] === PdfWriter::TOO_LARGE, 'one page too many is too large', $r['status']);
check(microtime(true) - $t < 2.0, 'and none of those started a subprocess', (string)round(microtime(true) - $t, 2));
$r = PdfWriter::normalize('this is not a pdf at all');
check($r['status'] === PdfWriter::FAILED && $r['detail'] === 'not a PDF', 'bytes that do not say they are a PDF are not handed to anything', (string)$r['detail']);

// ── The seal ──────────────────────────────────────────────────────────────────
section('The seal');

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => array(
	array('page' => 1, 'kind' => 'text', 'text' => 'Sealed words', 'x' => 72, 'y' => 100)), 'seal' => true, 'seal_reason' => 'Document completed'));
check($r['status'] === PdfWriter::OK && ($r['seal']['fingerprint'] ?? '') === $identity['fingerprint'],
	'a sealed recipe answers with the certificate\'s fingerprint', $r['status'] . ' ' . (string)$r['detail']);
$sealed = (string)$r['bytes'];
check(PdfWriter::carriesSignature($sealed), 'the sealed file carries a signature');
check(!PdfWriter::carriesSignature($plain_bytes), 'and an unsealed one does not');
check(strpos($sealed, 'ETSI.CAdES.detached') !== false && strpos($sealed, mb_convert_encoding('Document completed', 'UTF-16BE', 'UTF-8')) !== false,
	'it is a PAdES seal stating the reason given');
check(strpos($read($sealed), 'Sealed words') !== false, 'the sealed file still reads');

$covers = false;
$cms = '';
$covered = '';
if (preg_match('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $sealed, $m)) {
	list($a, $b, $c, $d) = array((int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]);
	$covers = $a === 0 && $c + $d === strlen($sealed) && $sealed[$b] === '<' && $sealed[$c - 1] === '>';
	$covered = substr($sealed, 0, $b) . substr($sealed, $c);
	$cms = (string)hex2bin(rtrim(substr($sealed, $b + 1, $c - $b - 2), '0') . (strlen(rtrim(substr($sealed, $b + 1, $c - $b - 2), '0')) % 2 ? '0' : ''));
}
check($covers, 'the signature covers the whole file: everything but its own place', json_encode($m ?? null));
$openssl = trim((string)@shell_exec('command -v openssl 2>/dev/null'));
if ($openssl !== '' && $cms !== '') {
	// DER carries its own length; the zero padding after it is not part of it.
	$len = ord($cms[1]) === 0x82 ? 4 + (ord($cms[2]) << 8) + ord($cms[3]) : strlen($cms);
	file_put_contents($scratch . '/seal.der', substr((string)hex2bin(substr($sealed, $b + 1, $len * 2)), 0, $len));
	file_put_contents($scratch . '/covered.bin', $covered);
	file_put_contents($scratch . '/cert.pem', $identity['certificate']);
	$verify = array($openssl, 'cms', '-verify', '-binary', '-inform', 'DER', '-in', $scratch . '/seal.der',
		'-content', $scratch . '/covered.bin', '-CAfile', $scratch . '/cert.pem', '-purpose', 'any', '-out', '/dev/null');
	$v = $run($verify);
	check($v['exit'] === 0, 'openssl verifies the signature over those bytes against the certificate', trim($v['err']));
	$changed = $covered;
	$changed[100] = $changed[100] === 'x' ? 'y' : 'x';
	file_put_contents($scratch . '/covered.bin', $changed);
	$v = $run($verify);
	check($v['exit'] !== 0, 'and refuses it after one byte changes', trim($v['err']));
} else {
	harness_skip('openssl verifies the seal', 'no openssl program on this box');
}

section('The seal: nothing from the subprocess is taken on trust');

// 600 bytes ending in the signature's key, then 400 more: the room goes between.
$prepared = str_pad('/ByteRange [0 0 0 0] ', 591, 'A', STR_PAD_LEFT) . '/Contents' . str_repeat('B', 400);
$good = array(0, 600, 600 + 12000, 400);
$ok = PdfSeal::apply($prepared, $good, $identity);
check($ok['ok'] && strlen((string)$ok['bytes']) === 1000 + 12000 && $ok['bytes'][600] === '<' && $ok['bytes'][600 + 11999] === '>',
	'a range that describes the bytes exactly is sealed, the signature in its place', (string)$ok['detail']);
$bad = array(
	'three numbers' => array(0, 600, 12600),
	'five numbers' => array(0, 600, 12600, 400, 1),
	'a negative number' => array(0, 600, 12600, -400),
	'a number that is text' => array(0, '600', 12600, 400),
	'a start that is not the first byte' => array(1, 599, 12600, 400),
	'a range shorter than the document' => array(0, 600, 12600, 399),
	'a range longer than the document' => array(0, 601, 12601, 400),
	'room of an odd size' => array(0, 600, 600 + 12001, 400),
	'room too large' => array(0, 600, 600 + PdfSeal::MAX_GAP + 2, 400),
	'no room' => array(0, 600, 600, 400),
	'room behind the first part' => array(0, 600, 500, 400),
	'room the signature does not fit' => array(0, 600, 600 + 64, 400),
	'room that is not where a signature goes' => array(0, 500, 500 + 12000, 500),
);
foreach ($bad as $what => $range) {
	$no = PdfSeal::apply($prepared, $range, $identity);
	check($no['ok'] === false && $no['bytes'] === null && is_string($no['detail']), 'refused: ' . $what, (string)$no['detail']);
}

section('The key stays out of the subprocess');

check(strpos($sources['includes/PdfWriter.php'], "['key']") === false && strpos($sources['includes/PdfWriter.php'], '["key"]') === false,
	'PdfWriter never reads the key out of the identity');
check(preg_match('/DocumentText::parseWithConsuming\(\'PdfComposer\', \$bundle, array\(\), /', $sources['includes/PdfWriter.php']) === 1
	&& preg_match_all('/^[^*\n]*DocumentText::parseWith/m', $sources['includes/PdfWriter.php']) === 1,
	'it hands the composer a bundle and no options');
check(preg_match_all("/'privkey' => ''/", $sources['includes/PdfComposer.php']) === 1 && strpos($sources['includes/PdfComposer.php'], 'PdfSeal') === strpos($sources['includes/PdfComposer.php'], 'PdfSeal signs'),
	'PdfComposer configures the seal with an empty key and calls nothing of PdfSeal');
$key_body = (string)preg_replace('/-----[A-Z ]+-----|\s+/', '', $identity['key']);
$bundle = PdfComposer::bundle(array('mode' => 'compose', 'seal' => true, 'seal_name' => $identity['name'], 'seal_reason' => 'x'), null, array('sig' => $png));
check(strpos($bundle, substr($key_body, 0, 40)) === false && strpos($bundle, 'PRIVATE KEY') === false, 'a bundle carries the seal\'s name and nothing of the key');
check(strpos($sources['includes/PdfSeal.php'], 'Com\\Tecnick\\Pdf\\Tcpdf') === false && strpos($sources['includes/PdfSeal.php'], 'setImportSource') === false,
	'and PdfSeal parses no PDF');

// ── The subprocess ────────────────────────────────────────────────────────────
section('The composer runs with exactly the fence\'s extensions');

$ext_dir = (string)ini_get('extension_dir');
$cmd = array(PHP_BINARY, '-n');
foreach (DocumentText::PARSER_EXTENSIONS as $ext) {
	if (is_file($ext_dir . '/' . $ext . '.so')) { $cmd[] = '-d'; $cmd[] = 'extension=' . $ext; }
}
$cmd = array_merge($cmd, array('-d', 'memory_limit=' . DocumentText::MEMORY_LIMIT, '-d', 'display_errors=stderr',
	PathHelper::getIncludePath('utils/extract_document_text.php'), PathHelper::getComposerVendorPath(),
	'parser', PathHelper::getIncludePath('includes/PdfComposer.php'), 'PdfComposer', '{}'));
$bundle = PdfComposer::bundle(array('mode' => 'compose', 'seal' => true, 'seal_name' => 'n', 'seal_reason' => 'r',
	'pages' => array(array('blank' => array(612, 792))),
	'marks' => array(
		array('page' => 1, 'kind' => 'image', 'image' => 'sig', 'x' => 72, 'y' => 60, 'w' => 150, 'h' => 50),
		array('page' => 1, 'kind' => 'text', 'text' => 'Łukasz', 'x' => 72, 'y' => 130),
		array('page' => 1, 'kind' => 'html', 'html' => '<p>Row</p>', 'x' => 72, 'y' => 150, 'w' => 300),
	)), null, array('sig' => $png));
$v = $run($cmd, $bundle);
$head = json_decode((string)strtok(substr($v['out'], (int)strpos($v['out'], "\n\n") + 2), "\n"), true);
check($v['exit'] === 0 && is_array($head) && count($head['range'] ?? array()) === 4,
	'php -n with PARSER_EXTENSIONS and nothing else composes and leaves room for a seal', 'exit ' . $v['exit'] . ' ' . trim($v['err']));
check(!in_array('curl', DocumentText::PARSER_EXTENSIONS, true), 'curl is not among them');
check(count(PdfComposer::CURL_NAMES) === 12, 'the library\'s twelve curl names are defined instead');
$reads = DocumentText::sandboxReadFolders('PdfComposer');
check($reads['refused'] === null && $reads['folders'] === array(realpath($font_dir)), 'the composer\'s one extra folder is the fonts, and it passes the allowlist', json_encode($reads));

// ── Outside PDFs ──────────────────────────────────────────────────────────────
section('Outside PDFs');

$qpdf = PdfWriter::qpdfPath();
if ($qpdf === null && is_string(getenv('JOINERY_TEST_QPDF')) && is_executable((string)getenv('JOINERY_TEST_QPDF'))) {
	$qpdf = (string)getenv('JOINERY_TEST_QPDF');
	$seam('PdfWriter', 'qpdf_override', $qpdf);
}
$fenced = true;
if ($qpdf !== null && !PdfWriter::available()['sources']) {
	// qpdf is here but the launcher cannot hand it a file yet.
	$r = PdfWriter::normalize(pdffix_simple('Hello'));
	check($r['status'] === PdfWriter::UNAVAILABLE && strpos((string)$r['detail'], 'launcher') !== false,
		'with a launcher that cannot hand qpdf a file, an outside PDF is unavailable, never run outside the fence', $r['status'] . ' ' . (string)$r['detail']);
	$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792)))));
	check($r['status'] === PdfWriter::OK, 'while a recipe with no outside PDF still composes');
	harness_skip('qpdf under the fence', 'the installed launcher is older than 2.2.0 (no stdin-file); qpdf runs outside it for the checks below');
	$seam('PdfWriter', 'tool_fenced', false);
	$fenced = false;
}

if ($qpdf === null) {
	$r = PdfWriter::compose(array('source' => pdffix_simple('Hello')));
	check($r['status'] === PdfWriter::UNAVAILABLE && strpos((string)$r['detail'], 'qpdf') !== false, 'without qpdf a recipe with a source is unavailable, and says what is missing', (string)$r['detail']);
	check(PdfWriter::available()['sources'] === false && PdfWriter::available()['ok'] === false, 'and available() says so');
	foreach (array('a typed form value survives', 'an owner-restricted PDF', 'a password-to-open PDF', 'an earlier signature', 'a rotated page',
		'every limit at once in 128 MB') as $what) {
		harness_skip($what, 'the qpdf program is not installed on this box');
	}
} else {
	$r = PdfWriter::normalize(pdffix_simple('Plain outside words'));
	check($r['status'] === PdfWriter::OK && $r['warnings'] === array() && strncmp((string)$r['bytes'], '%PDF-', 5) === 0, 'a plain PDF normalizes with nothing to warn about', $r['status'] . ' ' . (string)$r['detail']);
	$again = PdfWriter::normalize((string)$r['bytes']);
	check($again['status'] === PdfWriter::OK && $again['warnings'] === array(), 'normalizing it again is harmless');

	$r = PdfWriter::compose(array('source' => pdffix_simple('Plain outside words'), 'marks' => array(
		array('page' => 1, 'kind' => 'text', 'text' => 'Stamped on top', 'x' => 72, 'y' => 200))));
	$words = $read((string)$r['bytes']);
	check($r['status'] === PdfWriter::OK && strpos($words, 'Plain outside words') !== false && strpos($words, 'Stamped on top') !== false,
		'an outside page is copied and a mark drawn on it', $r['status'] . ' ' . (string)$r['detail']);

	$r = PdfWriter::compose(array('source' => pdffix_simple('Plain outside words'), 'marks' => array(
		array('page' => 1, 'kind' => 'html', 'html' => $long, 'x' => 72, 'y' => 300, 'w' => 468))));
	$words = $read((string)$r['bytes']);
	check($r['status'] === PdfWriter::OK && count($r['pages']) > 1 && $r['recipe_pages'] === array(1) && substr_count($words, 'Plain outside words') === 1 && strpos($words, 'Row 120') !== false,
		'a page added to continue an HTML mark on an outside page is blank, not a second copy of that page', json_encode($r['pages']) . ' ' . substr_count($words, 'Plain outside words'));

	// The typed value: the failure this guards against is silent.
	$form = pdffix_form('Typed Value Zebra');
	check(strpos($read($form), 'Typed Value Zebra') === false, 'fixture: the typed value is not drawn on the form\'s page');
	$r = PdfWriter::compose(array('source' => $form, 'seal' => true));
	check($r['status'] === PdfWriter::OK && strpos($read((string)$r['bytes']), 'Typed Value Zebra') !== false,
		'a value typed into a fillable form is on the stamped page', $r['status'] . ' ' . (string)$r['detail']);
	check(!in_array(PdfWriter::WARN_SIGNATURE_REMOVED, $r['warnings'], true), 'a form nobody signed gives no signature warning', json_encode($r['warnings']));

	// What we sealed, fed back in.
	$resealed = PdfWriter::compose(array('source' => (string)$r['bytes']));
	check($resealed['status'] === PdfWriter::OK && in_array(PdfWriter::WARN_SIGNATURE_REMOVED, $resealed['warnings'], true),
		'a PDF that already carries a signature composes, and the caller is told the signature is gone', json_encode($resealed['warnings']));
	check(!PdfWriter::carriesSignature((string)$resealed['bytes']), 'and it is gone');
	// Places for a signature that are not signatures, each with a true byte range.
	$with_place = function (string $hex, string $extra = '') {
		$before = str_replace('%%EOF', '', pdffix_simple('x')) . "\n9 0 obj\n<< /Type /Sig " . $extra . " /Contents ";
		$after = " /ByteRange [0 " . str_pad((string)strlen($before), 8) . ' ' . str_pad((string)(strlen($before) + strlen($hex) + 2), 8) . " 20] >>\nendobj\n%%EOF\n";
		return $before . '<' . $hex . '>' . $after;
	};
	check(PdfWriter::carriesSignature($with_place('3082' . str_repeat('ab', 30))), 'fixture: a filled place with a true byte range reads as a signature');
	check(!PdfWriter::carriesSignature($with_place(str_repeat('0', 64))), 'a place reserved for a signature and still all zeros is not one');
	check(!PdfWriter::carriesSignature($with_place('3082' . str_repeat('ab', 30), '/Reference [<< /Type /SigRef /TransformMethod /UR3 >>]')),
		'nor is Adobe\'s usage-rights signature, which fillable forms carry so Reader can save them');

	// Locked files. qpdf makes them, in the temporary directory under names
	// ending .pdf: a distribution's AppArmor profile (Ubuntu's) lets it read
	// and write little else.
	$tmp = harness_owned_scratch_dir('pdf_writer');
	file_put_contents($tmp . '/plain.pdf', pdffix_simple('Locked words'));
	$v = $run(array($qpdf, '--encrypt', '', 'owner-secret', '256', '--modify=none', '--', $tmp . '/plain.pdf', $tmp . '/owner.pdf'));
	$v2 = $run(array($qpdf, '--encrypt', 'open-secret', 'owner-secret', '256', '--', $tmp . '/plain.pdf', $tmp . '/user.pdf'));
	if ($v['exit'] === 0 && $v2['exit'] === 0) {
		$r = PdfWriter::compose(array('source' => (string)file_get_contents($tmp . '/owner.pdf')));
		check($r['status'] === PdfWriter::OK && in_array(PdfWriter::WARN_RESTRICTIONS_REMOVED, $r['warnings'], true)
			&& strpos($read((string)$r['bytes']), 'Locked words') !== false,
			'a PDF its author locked against editing composes, and the caller is told the restriction was removed', $r['status'] . ' ' . json_encode($r['warnings']) . ' ' . (string)$r['detail']);
		$r = PdfWriter::compose(array('source' => (string)file_get_contents($tmp . '/user.pdf')));
		check($r['status'] === PdfWriter::SECURED && $r['bytes'] === null, 'a PDF that needs a password to open is secured', $r['status'] . ' ' . (string)$r['detail']);
		$d = PdfWriter::describe((string)file_get_contents($tmp . '/user.pdf'));
		check($d['status'] === PdfWriter::SECURED && $d['pages'] === array(), 'describe() says the same');
	} else {
		check(false, 'fixture: qpdf could lock a PDF', trim($v['err'] . ' ' . $v2['err']));
	}

	// A page stored sideways.
	$rotated = pdffix_simple('Sideways words', '/Rotate 90');
	$d = PdfWriter::describe($rotated);
	check($d['status'] === PdfWriter::OK && $d['pages'] === array(array('width' => 792.0, 'height' => 612.0)),
		'a rotated page is described at the size it is displayed', json_encode($d['pages']));
	$r = PdfWriter::compose(array('source' => $rotated, 'marks' => array(array('page' => 1, 'kind' => 'text', 'text' => 'Upright mark', 'x' => 700, 'y' => 100))));
	check($r['status'] === PdfWriter::OK && $r['pages'] === array(array('width' => 792.0, 'height' => 612.0))
		&& preg_match('/\/Rotate\s+(90|270)/', (string)$r['bytes']) !== 1,
		'it comes out upright, so a mark placed on the displayed page (x = 700) lands on it', json_encode($r['pages']) . ' ' . (string)$r['detail']);
	$words = $read((string)$r['bytes']);
	check(strpos($words, 'Upright mark') !== false && strpos($words, 'Sideways words') !== false, 'with its own words and the mark');

	// A page a reader shows only part of, or whose boxes start away from 0,0
	// or are written back to front. Where the visible box's corners come out,
	// followed through the turn and the placing, has to be the new page's own
	// corners: nothing moved, nothing cut.
	$lands = function (string $bytes, array $visible) use ($tmp, $run, $qpdf): array {
		@unlink($tmp . '/lands-plain.pdf');
		file_put_contents($tmp . '/lands.pdf', $bytes);
		$run(array($qpdf, '--qdf', '--object-streams=disable', $tmp . '/lands.pdf', $tmp . '/lands-plain.pdf'));
		$plain = (string)@file_get_contents($tmp . '/lands-plain.pdf');
		$numbers = function (string $s): array { return array_map('floatval', preg_split('/\\s+/', trim($s))); };
		if (!preg_match('/\\/Matrix \\[(.*?)\\]/s', $plain, $turn) || !preg_match('/q ([-\\d. ]+) cm/', $plain, $put)) {
			return array();
		}
		$at = array_chunk($visible, 2);
		foreach (array($numbers($turn[1]), $numbers($put[1])) as $m) {
			foreach ($at as $i => $p) {
				$at[$i] = array($m[0] * $p[0] + $m[2] * $p[1] + $m[4], $m[1] * $p[0] + $m[3] * $p[1] + $m[5]);
			}
		}
		return array_map('intval', array_map('round', array(min($at[0][0], $at[1][0]), min($at[0][1], $at[1][1]),
			max($at[0][0], $at[1][0]), max($at[0][1], $at[1][1]))));
	};
	$letter = '[0 0 612 792]';
	$crop = '/CropBox [100 200 500 700]';
	foreach (array(
		array('a plain page', $letter, '', array(0, 0, 612, 792), 612, 792),
		array('a cropped page', $letter, $crop, array(100, 200, 500, 700), 400, 500),
		array('a cropped page turned 90', $letter, $crop . ' /Rotate 90', array(100, 200, 500, 700), 500, 400),
		array('a cropped page turned 180', $letter, $crop . ' /Rotate 180', array(100, 200, 500, 700), 400, 500),
		array('a cropped page turned 270', $letter, $crop . ' /Rotate 270', array(100, 200, 500, 700), 500, 400),
		array('a page starting away from 0,0', '[-90 30 522 822]', '', array(-90, 30, 522, 822), 612, 792),
		array('a page box written back to front', '[0 792 612 0]', '', array(0, 0, 612, 792), 612, 792),
		array('a crop box written back to front', $letter, '/CropBox [500 700 100 200]', array(100, 200, 500, 700), 400, 500),
		array('a crop reaching outside the page', $letter, '/CropBox [-90 100 800 999]', array(0, 100, 612, 792), 612, 692),
		array('one turned 270', $letter, '/CropBox [-90 100 800 999] /Rotate 270', array(0, 100, 612, 792), 692, 612),
		array('a crop wholly outside the page', $letter, '/CropBox [700 800 900 900]', array(0, 0, 612, 792), 612, 792),
	) as list($what, $media, $extra, $visible, $w, $h)) {
		$source = str_replace($letter, $media, pdffix_simple('Some words', $extra));
		$size = array(array('width' => (float)$w, 'height' => (float)$h));
		$d = PdfWriter::describe($source);
		$r = PdfWriter::compose(array('source' => $source));
		$on = $lands((string)$r['bytes'], $visible);
		check($d['pages'] === $size && $r['pages'] === $size && $on === array(0, 0, $w, $h),
			$what . ' comes out as a reader shows it, at the size it was described', json_encode(array($d['pages'], $r['pages'], $on)));
	}

	$r = PdfWriter::compose(array('source' => pdffix_simple('One page'), 'pages' => array(array('source' => 1), array('blank' => array(612, 792)), array('source' => 1))));
	check($r['status'] === PdfWriter::OK && count($r['pages']) === 3, 'pages can be chosen, repeated and mixed with blank ones', $r['status'] . ' ' . (string)$r['detail']);
	$r = PdfWriter::compose(array('source' => "%PDF-1.4\nthis is damage, not a document\n%%EOF\n"));
	check($r['status'] === PdfWriter::FAILED && is_string($r['detail']) && $r['detail'] !== '', 'a damaged PDF is failed, with a reason', $r['status'] . ' ' . (string)$r['detail']);

	// A launcher refusal (125) is a failure with its words, never "unavailable".
	$standin = $scratch . '/qpdf-125';
	file_put_contents($standin, "#!/bin/sh\necho 'joinery-jail: input is larger than the scratch folder allows' >&2\nexit 125\n");
	chmod($standin, 0700);
	$seam('PdfWriter', 'qpdf_override', $standin);
	$seam('PdfWriter', 'tool_fenced', false);
	$r = PdfWriter::normalize(pdffix_simple('x'));
	check($r['status'] === PdfWriter::FAILED && strpos((string)$r['detail'], 'larger than the scratch folder') !== false,
		'exit 125 is failed, with the launcher\'s words: it also means an oversize input or a full /dev/shm', $r['status'] . ' ' . (string)$r['detail']);
	$seam('PdfWriter', 'qpdf_override', $scratch . '/no-such-qpdf');
	$r = PdfWriter::compose(array('source' => pdffix_simple('x')));
	check($r['status'] === PdfWriter::UNAVAILABLE, 'with qpdf hidden a recipe with a source is unavailable', $r['status']);
	$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792)))));
	check($r['status'] === PdfWriter::OK, 'and one without a source still composes');
	$seam('PdfWriter', 'qpdf_override', PdfWriter::QPDF_PATHS[0] === $qpdf || in_array($qpdf, PdfWriter::QPDF_PATHS, true) ? null : $qpdf);
	$seam('PdfWriter', 'tool_fenced', $fenced);

	section('Every limit at once, in a web worker\'s memory');

	file_put_contents($scratch . '/heavy.pdf', pdffix_heavy(PdfWriter::MAX_PAGES, PdfWriter::MAX_SOURCE_BYTES));
	file_put_contents($scratch . '/heavy.png', pdffix_noise_png(PdfWriter::MAX_IMAGE_BYTES));
	file_put_contents($scratch . '/id.pem', $identity['certificate']);
	file_put_contents($scratch . '/id.key', $identity['key']);
	chmod($scratch . '/id.key', 0600);
	$size = filesize($scratch . '/heavy.pdf');
	check($size > PdfWriter::MAX_SOURCE_BYTES - 524288 && $size <= PdfWriter::MAX_SOURCE_BYTES, 'fixture: a ' . PdfWriter::MAX_PAGES . '-page source just under the limit', (string)$size);
	check(filesize($scratch . '/heavy.png') > PdfWriter::MAX_IMAGE_BYTES * 0.8, 'fixture: an image near the limit', (string)filesize($scratch . '/heavy.png'));
	$v = $run(array(PHP_BINARY, '-d', 'memory_limit=128M', PathHelper::getIncludePath('tests/fixtures/pdf/limits_child.php'),
		PathHelper::getComposerVendorPath(), $scratch . '/heavy.pdf', $scratch . '/heavy.png', $scratch . '/id.pem', $scratch . '/id.key',
		in_array($qpdf, PdfWriter::QPDF_PATHS, true) ? '-' : $qpdf, $fenced ? '1' : '0'));
	$limits = json_decode(trim($v['out']), true);
	check($v['exit'] === 0 && is_array($limits) && $limits['status'] === PdfWriter::OK && $limits['pages'] === PdfWriter::MAX_PAGES,
		'a 15 MB, 500-page source with 4 MB of images and 2,000 marks composes and seals in a process held to 128 MB',
		'exit ' . $v['exit'] . ' ' . substr(trim($v['out'] . ' ' . $v['err']), 0, 300));
	// 128 MB less a caller's own copy of the source and the images, and room to spare.
	check(is_array($limits) && $limits['peak_mb'] <= 80, 'the calling process peaks under 80 MB, leaving room for a caller that still holds what it passed in',
		is_array($limits) ? $limits['peak_mb'] . ' MB for ' . $limits['bytes'] . ' bytes' : '');
}

section('Nothing writes to the font folder');

$fonts_after = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($font_dir, FilesystemIterator::SKIP_DOTS)) as $f) {
	$fonts_after[$f->getPathname()] = hash_file('sha256', $f->getPathname());
}
check($fonts_after === $fonts_before, 'after every compose above the font folder is byte for byte as it was');

harness_finish();
