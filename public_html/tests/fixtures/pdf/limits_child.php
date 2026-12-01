<?php
/**
 * One compose at every limit at once, in a process held to a web worker's
 * memory by whoever starts it (php -d memory_limit=128M). Started by
 * tests/unit/pdf_writer_test.php, which reads the one JSON line this prints.
 *
 * argv: <vendor dir> <source.pdf> <image.png> <certificate.pem> <key.pem> <qpdf or -> <fenced 0|1>
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../includes/PathHelper.php');
ClassAutoloader::restrictToCore();
PathHelper::setComposerVendorPath((string)$argv[1]);

$set = function (string $class, string $property, $value): void {
	$p = new ReflectionProperty($class, $property);
	$p->setAccessible(true);
	$p->setValue(null, $value);
};
if ($argv[6] !== '-') $set('PdfWriter', 'qpdf_override', $argv[6]);
$set('PdfWriter', 'tool_fenced', $argv[7] === '1');
$set('PdfSeal', 'identity', PdfSeal::fromPem((string)file_get_contents($argv[4]), (string)file_get_contents($argv[5])));

$marks = array();
for ($i = 0; $i < PdfWriter::MAX_MARKS; $i++) {
	$marks[] = $i % 50 === 0
		? array('page' => 1 + ($i % PdfWriter::MAX_PAGES), 'kind' => 'image', 'image' => 'big', 'x' => 40, 'y' => 40, 'w' => 60, 'h' => 60)
		: array('page' => 1 + ($i % PdfWriter::MAX_PAGES), 'kind' => 'text', 'text' => 'Mark ' . $i, 'x' => 72, 'y' => 100 + ($i % 40) * 14);
}
$r = PdfWriter::compose(array(
	'source' => (string)file_get_contents($argv[2]),
	'images' => array('big' => (string)file_get_contents($argv[3])),
	'marks' => $marks,
	'seal' => true,
	'seal_reason' => 'Limits',
));
echo json_encode(array(
	'status' => $r['status'],
	'detail' => $r['detail'],
	'pages' => count($r['pages']),
	'bytes' => strlen((string)$r['bytes']),
	'peak_mb' => round(memory_get_peak_usage(true) / 1048576),
)), "\n";
