<?php
/**
 * PDF fixtures for tests/unit/pdf_writer_test.php, written by hand at run
 * time so the suite carries no binary blobs and each fixture's point stays
 * visible in source.
 *
 * @version 1.0
 */

/** A PDF from numbered object bodies; object 1 is the catalog. */
function pdffix_file(array $objects): string {
	ksort($objects);
	$out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
	$offsets = array();
	foreach ($objects as $n => $body) {
		$offsets[$n] = strlen($out);
		$out .= $n . " 0 obj\n" . $body . "\nendobj\n";
	}
	$count = max(array_keys($objects)) + 1;
	$xref = strlen($out);
	$out .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
	for ($n = 1; $n < $count; $n++) {
		$out .= isset($offsets[$n]) ? sprintf("%010d 00000 n \n", $offsets[$n]) : "0000000000 65535 f \n";
	}
	return $out . "trailer\n<< /Size " . $count . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
}

function pdffix_stream(string $dict, string $data): string {
	return '<< ' . $dict . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
}

/** One Letter page saying $words; $page_extra goes into the page dictionary (a /Rotate). */
function pdffix_simple(string $words, string $page_extra = ''): string {
	return pdffix_file(array(
		1 => '<< /Type /Catalog /Pages 2 0 R >>',
		2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> ' . $page_extra . ' >>',
		4 => pdffix_stream('', 'BT /F1 14 Tf 72 720 Td (' . $words . ') Tj ET'),
		5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
	));
}

/**
 * A fillable form somebody typed into: a text field whose value is $typed
 * and which has NO appearance stream, the state a browser's PDF viewer
 * leaves. The words are on the page only once something draws the field.
 */
function pdffix_form(string $typed): string {
	return pdffix_file(array(
		1 => '<< /Type /Catalog /Pages 2 0 R /AcroForm << /Fields [6 0 R] /NeedAppearances true /DA (/Helv 12 Tf 0 g) /DR << /Font << /Helv 5 0 R >> >> >> >>',
		2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> /Annots [6 0 R] >>',
		4 => pdffix_stream('', 'BT /F1 14 Tf 72 720 Td (Name of applicant) Tj ET'),
		5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		6 => '<< /Type /Annot /Subtype /Widget /FT /Tx /T (applicant) /V (' . $typed . ') /Rect [72 660 400 684] /P 3 0 R /DA (/Helv 12 Tf 0 g) /F 4 >>',
	));
}

/**
 * $pages pages, each showing its own uncompressible gray image, sized so the
 * file weighs just under $bytes.
 */
function pdffix_heavy(int $pages, int $bytes): string {
	$per = (int)floor(($bytes - 262144) / $pages) - 400;
	$side = (int)floor(sqrt(max(64, $per)));
	$objects = array(1 => '<< /Type /Catalog /Pages 2 0 R >>');
	$kids = array();
	$n = 3;
	for ($i = 0; $i < $pages; $i++) {
		$page = $n++; $content = $n++; $image = $n++;
		$kids[] = $page . ' 0 R';
		$objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ' . $content . ' 0 R /Resources << /XObject << /Im ' . $image . ' 0 R >> >> >>';
		$objects[$content] = pdffix_stream('', 'q 400 0 0 400 106 196 cm /Im Do Q');
		$objects[$image] = pdffix_stream('/Type /XObject /Subtype /Image /Width ' . $side . ' /Height ' . $side . ' /ColorSpace /DeviceGray /BitsPerComponent 8', random_bytes($side * $side));
	}
	$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pages . ' >>';
	return pdffix_file($objects);
}

/** A PNG of noise weighing close to $bytes (never over). */
function pdffix_noise_png(int $bytes): string {
	$side = (int)floor(sqrt($bytes / 3.05));
	do {
		$im = imagecreatetruecolor($side, $side);
		for ($y = 0; $y < $side; $y++) {
			$row = random_bytes($side * 3);
			for ($x = 0; $x < $side; $x++) {
				imagesetpixel($im, $x, $y, (ord($row[$x * 3]) << 16) | (ord($row[$x * 3 + 1]) << 8) | ord($row[$x * 3 + 2]));
			}
		}
		ob_start();
		imagepng($im, null, 0);
		$png = (string)ob_get_clean();
		$side = (int)floor($side * 0.97);
	} while (strlen($png) > $bytes);
	return $png;
}

/** A small PNG with a visible mark: a stand-in for a drawn signature. */
function pdffix_signature_png(): string {
	$im = imagecreatetruecolor(300, 100);
	imagesavealpha($im, true);
	imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
	$ink = imagecolorallocate($im, 10, 10, 120);
	imagesetthickness($im, 3);
	$px = 10; $py = 60;
	for ($x = 10; $x < 290; $x += 6) {
		$y = 50 + (int)(30 * sin($x / 14) * cos($x / 37));
		imageline($im, $px, $py, $x, $y, $ink);
		$px = $x; $py = $y;
	}
	ob_start();
	imagepng($im);
	return (string)ob_get_clean();
}
