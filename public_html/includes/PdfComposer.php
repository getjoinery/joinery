<?php
/**
 * PdfComposer - builds a PDF inside the extraction subprocess.
 *
 * The only file that names the PDF library's document classes
 * (tecnickcom/tc-lib-pdf). PdfWriter is the door features call; it hands this
 * class a bundle through DocumentText::parseWith(), so every outside PDF and
 * every outside image is opened here, under the parser jail where one is
 * installed, and nowhere else.
 *
 * The bundle (PdfComposer::bundle() makes it, sandboxParse() reads it) is one
 * line of JSON, a newline, then the parts end to end: the source PDF if there
 * is one, then each image. The JSON says how long each part is.
 *
 * The answer is one line of JSON (each finished page's size in points, the
 * finished page each recipe page became, warnings, and, when a seal was
 * asked for, the byte range of the place left for it), a
 * newline, then the PDF as base64: DocumentText::finish() strips control
 * bytes from every answer, and base64 on its own line spares the caller a
 * second copy of it inside a decoded JSON document. The sealing
 * key is never here: this class leaves room, and PdfSeal signs in the caller.
 *
 * Positions are points from the top-left corner of the page as displayed. A
 * text mark's y is its baseline.
 *
 * An HTML mark that does not fit its page continues on pages the library
 * adds straight after it, so the finished file can have more pages than the
 * recipe. A page's HTML marks are drawn after its other marks, each starting
 * from the recipe's own page, and the page list answered is read back from
 * the library once everything is drawn.
 *
 * See docs/pdf_writer.md.
 *
 * @version 1.4 - leaves room for a timestamp when the seal is to carry one
 * @version 1.3 - a source page comes out as a reader shows it, wherever its boxes start and whichever way they are written
 * @version 1.2 - the images are dropped once drawn and the answer is encoded a piece at a time
 * @version 1.1
 */
class PdfComposer implements SandboxParserInterface {

	/** Where the font definitions live, under the code tree. */
	const FONT_FOLDER = 'includes/pdf_fonts';
	/** The font for text every character of which it has. */
	const FONT_PLAIN = 'helvetica';
	/** The font for everything else it has. */
	const FONT_WIDE = 'dejavusans';
	/** What a character neither font has is drawn as. */
	const MISSING = '?';
	/** The space an HTML mark keeps clear at the top of an added page and the bottom of every page, in points. */
	const HTML_CLEAR = 36.0;
	/** The least height an HTML mark's clear space may leave for writing, in points. */
	const HTML_LEAST_ROOM = 72.0;

	/**
	 * Windows-1252's characters above Latin-1: what the standard fonts draw
	 * besides U+0020-U+007E and U+00A0-U+00FF.
	 */
	const PLAIN_EXTRAS = array(0x20AC, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160,
		0x2039, 0x0152, 0x017D, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161,
		0x203A, 0x0153, 0x017E, 0x0178);

	/**
	 * tc-lib-file names these in class constants and will not load without
	 * them. The curl extension is not loaded in the subprocess, and nothing
	 * here fetches anything; the values are libcurl's.
	 */
	const CURL_NAMES = array('CURLOPT_CONNECTTIMEOUT' => 78, 'CURLOPT_MAXREDIRS' => 68, 'CURLOPT_PROTOCOLS' => 181,
		'CURLOPT_REDIR_PROTOCOLS' => 182, 'CURLOPT_TIMEOUT' => 13, 'CURLOPT_USERAGENT' => 10018,
		'CURLOPT_FAILONERROR' => 45, 'CURLOPT_RETURNTRANSFER' => 19913, 'CURLOPT_SSL_VERIFYHOST' => 81,
		'CURLOPT_SSL_VERIFYPEER' => 64, 'CURLPROTO_HTTPS' => 2, 'CURLPROTO_HTTP' => 1);

	/** The folder the fenced subprocess is granted besides code: the fonts. */
	public static function sandboxReads(): array {
		return array(PathHelper::getRootDir() . '/' . self::FONT_FOLDER);
	}

	/**
	 * The bytes to hand DocumentText::parseWith(): the plan as one JSON line,
	 * then the source and the images. Called by PdfWriter, in the caller's
	 * process; it opens nothing.
	 *
	 * @param array   $plan   JSON-safe: mode, pages, marks, title, seal, seal_name, seal_reason
	 * @param ?string $source the normalized source PDF, or null
	 * @param array<string,string> $images name => bytes
	 */
	public static function bundle(array $plan, ?string $source, array $images): string {
		$plan['source_bytes'] = $source === null ? null : strlen($source);
		$plan['image_bytes'] = array();
		foreach ($images as $name => $bytes) {
			$plan['image_bytes'][(string)$name] = strlen((string)$bytes);
		}
		$head = json_encode($plan, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($head === false) $head = '{}';
		return $head . "\n" . ($source ?? '') . implode('', array_map('strval', $images));
	}

	public static function sandboxParse(string $bytes, array $options): string {
		$brk = strpos($bytes, "\n");
		$plan = $brk === false ? null : json_decode(substr($bytes, 0, $brk), true);
		if (!is_array($plan)) {
			throw new DocumentTextException('pdf: the bundle has no plan');
		}
		$at = $brk + 1;
		$source = null;
		if (isset($plan['source_bytes'])) {
			$n = (int)$plan['source_bytes'];
			$source = substr($bytes, $at, $n);
			if ($n < 0 || strlen($source) !== $n) throw new DocumentTextException('pdf: the bundle is short of its source');
			$at += $n;
		}
		$images = array();
		foreach ((array)($plan['image_bytes'] ?? array()) as $name => $n) {
			$n = (int)$n;
			$part = substr($bytes, $at, $n);
			if ($n < 0 || strlen($part) !== $n) throw new DocumentTextException('pdf: the bundle is short of an image');
			$images[(string)$name] = $part;
			$at += $n;
		}
		if ($at !== strlen($bytes)) throw new DocumentTextException('pdf: the bundle is longer than its parts');
		unset($bytes);

		$pdf = self::document();
		$warnings = array();
		$replaced = array();

		$src = null;
		$source_pages = 0;
		$visible = array();
		if ($source !== null) {
			try {
				$visible = self::visibleBoxes($source);
				$src = $pdf->setImportSourceData($source);
				$source_pages = (int)$pdf->getSourcePageCount($src);
			} catch (Throwable $e) {
				throw new DocumentTextException('pdf: the source could not be read: ' . self::words($e));
			}
			unset($source);
		}

		// The pages of the output, in order. Default: every source page.
		$pages = $plan['pages'] ?? null;
		if (!is_array($pages)) {
			$pages = array();
			for ($i = 1; $i <= $source_pages; $i++) $pages[] = array('source' => $i);
		}
		if (!count($pages)) throw new DocumentTextException('pdf: nothing to put in the document');
		$limit = (int)($plan['max_pages'] ?? 0);
		if ($limit > 0 && count($pages) > $limit) {
			throw new DocumentTextException('pdf: more than ' . $limit . ' pages', DocumentText::SKIPPED);
		}

		$marks_by_page = array();
		foreach ((array)($plan['marks'] ?? array()) as $mark) {
			if (!is_array($mark)) continue;
			$on = (int)($mark['page'] ?? 0);
			if ($on < 1 || $on > count($pages)) {
				throw new DocumentTextException('pdf: a mark names page ' . $on . ' of ' . count($pages));
			}
			$marks_by_page[$on][] = $mark;
		}

		$describe = ($plan['mode'] ?? 'compose') === 'describe';
		$title = (string)($plan['title'] ?? '');
		if ($title !== '') $pdf->setTitle($title);

		$image_ids = array();
		$recipe_pages = array();
		foreach (array_values($pages) as $index => $page) {
			$number = $index + 1;
			// The room this page's HTML marks may write in. A page the library
			// adds for an HTML mark is a copy of this one, margins included, so
			// the clear space is the page's: the largest any of its marks asks.
			$margin = $describe ? null : self::htmlMargin($marks_by_page[$number] ?? array());
			$extra = $margin === null ? array() : array('margin' => $margin);
			try {
				if (is_array($page) && isset($page['source'])) {
					$from = (int)$page['source'];
					if ($src === null || $from < 1 || $from > $source_pages) {
						throw new DocumentTextException('pdf: page ' . $number . ' names source page ' . $from . ' of ' . $source_pages);
					}
					// What the library's addPageFromImport() does, with margins.
					// The library places any box at 0,0 as if it started there, so
					// the whole page is imported and put where its visible part
					// fills the new page, whose edge crops the rest.
					$tpl = $pdf->importPage($src, $from, array('box' => 'MediaBox'));
					list($w, $h, $right, $down) = array_map(array($pdf, 'toUnit'), self::placement($tpl, $visible[$from - 1]));
					$pdf->addPage(array('format' => '', 'width' => $w, 'height' => $h, 'orientation' => $w > $h ? 'L' : 'P') + $extra);
					$pdf->useImportedPage($tpl, $right, $down);
				} elseif (is_array($page) && is_array($page['blank'] ?? null)) {
					$w = (float)($page['blank'][0] ?? 0);
					$h = (float)($page['blank'][1] ?? 0);
					if ($w < 72 || $h < 72 || $w > 14400 || $h > 14400) {
						throw new DocumentTextException('pdf: page ' . $number . ' has an impossible size');
					}
					$pdf->addPage(array('format' => '', 'width' => $w, 'height' => $h, 'orientation' => $w > $h ? 'L' : 'P') + $extra);
				} else {
					throw new DocumentTextException('pdf: page ' . $number . ' is neither a source page nor a blank one');
				}
			} catch (DocumentTextException $e) {
				throw $e;
			} catch (Throwable $e) {
				throw new DocumentTextException('pdf: page ' . $number . ' could not be added: ' . self::words($e));
			}
			$now = $pdf->page->getPage();
			$pid = (int)$now['pid'];
			$recipe_pages[] = $pid + 1;
			if ($describe) continue;
			if ($margin !== null && (float)$now['height'] - $margin['CT'] - $margin['CB'] < self::HTML_LEAST_ROOM) {
				throw new DocumentTextException('pdf: the clear space of an html mark on page ' . $number . ' leaves no room to write');
			}
			// HTML last: a mark that runs over leaves the library on a page it
			// added, and nothing else of this page's may land there.
			$ordered = array();
			foreach ($marks_by_page[$number] ?? array() as $mark) {
				if (($mark['kind'] ?? '') !== 'html') $ordered[] = $mark;
			}
			foreach ($marks_by_page[$number] ?? array() as $mark) {
				if (($mark['kind'] ?? '') === 'html') $ordered[] = $mark;
			}
			foreach ($ordered as $mark) {
				try {
					$pdf->page->setCurrentPage($pid);
					self::draw($pdf, $mark, $images, $image_ids, (float)$now['height'], $replaced);
				} catch (DocumentTextException $e) {
					throw $e;
				} catch (Throwable $e) {
					throw new DocumentTextException('pdf: a mark on page ' . $number . ' could not be drawn: ' . self::words($e));
				}
				// Before the next mark, not after the last: a mark that never
				// stops adding pages is stopped by the page limit.
				if ($limit > 0 && count($pdf->page->getPages()) > $limit) {
					throw new DocumentTextException('pdf: more than ' . $limit . ' pages', DocumentText::SKIPPED);
				}
			}
		}

		unset($images);
		// The finished file's pages, as the library holds them now.
		$sizes = array();
		foreach ($pdf->page->getPages() as $made) {
			$sizes[] = array(round((float)$made['width'], 2), round((float)$made['height'], 2));
		}
		if ($replaced) $warnings[] = 'characters_replaced';
		$answer = array('pages' => $sizes, 'recipe_pages' => $recipe_pages, 'warnings' => $warnings,
			'replaced' => implode('', array_keys($replaced)));
		if ($describe) {
			return (string)json_encode($answer, JSON_UNESCAPED_UNICODE);
		}

		try {
			if (!empty($plan['seal'])) {
				// Room for a seal, and no key: PdfSeal signs in the caller.
				$pdf->signature()->external()->configure(array(
					'profile' => 'pades-b-b',
					'digest_algorithm' => 'sha256',
					'signcert' => '',
					'privkey' => '',
					'password' => '',
					'cert_type' => 2,
					'info' => array(
						'Name' => self::plain((string)($plan['seal_name'] ?? '')),
						'Reason' => self::plain((string)($plan['seal_reason'] ?? '')),
						'Location' => '',
						'ContactInfo' => '',
					),
				));
				// A timestamp makes the signature larger. The library takes its
				// being switched on as the word to leave more room; nothing is
				// asked of the address here, and nothing here could ask.
				if (!empty($plan['seal_timestamp'])) {
					$pdf->setSignTimeStamp(array('enabled' => true, 'host' => 'https://timestamp.invalid'));
				}
				$prepared = $pdf->signature()->external()->prepare('sha256');
				$answer['range'] = array_map('intval', array_values((array)$prepared['byte_range']));
				$out = (string)$prepared['prepared_pdf'];
				unset($prepared);
			} else {
				$out = $pdf->getOutPDFString();
			}
			unset($pdf);
		} catch (Throwable $e) {
			throw new DocumentTextException('pdf: the document could not be written: ' . self::words($e));
		}
		// Encoded a piece at a time onto the one answer: encoding the whole and
		// then joining it to the line above holds it twice. A piece's length
		// divides by three, so the pieces join into one valid base64 text.
		$text = (string)json_encode($answer, JSON_UNESCAPED_UNICODE) . "\n";
		$length = strlen($out);
		for ($at = 0; $at < $length; $at += 786432) {
			$text .= base64_encode(substr($out, $at, 786432));
		}
		return $text;
	}

	/**
	 * What a reader shows of each source page: its crop box, cut to its media
	 * box, or the media box when that leaves nothing. In the page's own
	 * coordinates, before it is turned.
	 *
	 * @return array<int, array{0:float,1:float,2:float,3:float}> left, bottom, right, top; page 1 first
	 */
	private static function visibleBoxes(string $source): array {
		$document = new \Com\Tecnick\Pdf\Import\SourceDocument($source);
		$resolver = new \Com\Tecnick\Pdf\Import\PageResolver();
		$index = $resolver->buildPageIndex($document);
		$boxes = array();
		foreach (array_keys($index) as $i) {
			$page = $resolver->resolveFromIndex($document, $index, $i + 1);
			$media = self::cornersInOrder($page['mediaBox']);
			$crop = self::cornersInOrder($page['cropBox']);
			$both = array(max($media[0], $crop[0]), max($media[1], $crop[1]), min($media[2], $crop[2]), min($media[3], $crop[3]));
			$boxes[] = ($both[2] > $both[0] && $both[3] > $both[1]) ? $both : $media;
		}
		return $boxes;
	}

	/** A box as left, bottom, right, top: a file may name any two opposite corners. */
	private static function cornersInOrder(array $box): array {
		return array(min($box[0], $box[2]), min($box[1], $box[3]), max($box[0], $box[2]), max($box[1], $box[3]));
	}

	/**
	 * Where an imported page goes so that its visible box fills the new page.
	 * The library turns the page about 0,0; the last two are how far the
	 * turned page moves to bring the visible box's corner to the new page's.
	 *
	 * @param array $visible visibleBoxes()'s answer for the page
	 * @return array{0:float,1:float,2:float,3:float} the new page's width and height, then right and down, in points
	 */
	private static function placement($tpl, array $visible): array {
		list($left, $bottom, $right, $top) = $visible;
		list($x0, $y0, $x1, $y1) = $tpl->getMediaBox();
		$across = $right - $left;
		$up = $top - $bottom;
		switch ((($tpl->getRotation() % 360) + 360) % 360) {
			case 90:  list($w, $h, $x, $y) = array($up, $across, $bottom, ($x1 - $x0) - $right); break;
			case 180: list($w, $h, $x, $y) = array($across, $up, ($x1 - $x0) - $right, ($y1 - $y0) - $top); break;
			case 270: list($w, $h, $x, $y) = array($up, $across, ($y1 - $y0) - $top, $left); break;
			default:  list($w, $h, $x, $y) = array($across, $up, $left, $bottom);
		}
		// $x, $y is the visible box's lower left corner as turned; the library
		// measures down from the new page's top to the imported page's.
		return array((float)$w, (float)$h, (float)-$x, (float)($h - $tpl->getHeight() + $y));
	}

	/** A new library document: points, subset fonts, and no file or host it may read but the fonts. */
	private static function document() {
		foreach (self::CURL_NAMES as $name => $value) {
			if (!defined($name)) define($name, $value);
		}
		require_once(PathHelper::getComposerAutoloadPath());
		$fonts = realpath(PathHelper::getRootDir() . '/' . self::FONT_FOLDER);
		if ($fonts === false) throw new DocumentTextException('pdf: the font folder is missing');
		if (!defined('K_PATH_FONTS')) define('K_PATH_FONTS', $fonts);
		return new \Com\Tecnick\Pdf\Tcpdf(
			unit: 'pt',
			subsetfont: true,
			// HTML may name no file (markupAllowedPaths) and no host
			// (allowedHosts is left at its default, none).
			fileOptions: array('allowedPaths' => array($fonts), 'markupAllowedPaths' => array()),
		);
	}

	/**
	 * The margins of a page that carries HTML marks, or null for a page with
	 * none: `top` is where writing starts on a page the library adds, `bottom`
	 * is where it stops on every page.
	 *
	 * @return ?array{CT:float, CB:float}
	 */
	private static function htmlMargin(array $marks): ?array {
		$top = null;
		$bottom = null;
		foreach ($marks as $mark) {
			if (($mark['kind'] ?? '') !== 'html') continue;
			$t = isset($mark['top']) && is_numeric($mark['top']) ? (float)$mark['top'] : self::HTML_CLEAR;
			$b = isset($mark['bottom']) && is_numeric($mark['bottom']) ? (float)$mark['bottom'] : self::HTML_CLEAR;
			if ($t < 0 || $b < 0) throw new DocumentTextException('pdf: an html mark has a clear space below zero');
			$top = $top === null ? $t : max($top, $t);
			$bottom = $bottom === null ? $b : max($bottom, $b);
		}
		return $top === null ? null : array('CT' => $top, 'CB' => $bottom);
	}

	/** Draw one mark on the current page. */
	private static function draw($pdf, array $mark, array $images, array &$image_ids, float $page_height, array &$replaced): void {
		$x = (float)($mark['x'] ?? 0);
		$y = (float)($mark['y'] ?? 0);
		$kind = (string)($mark['kind'] ?? '');
		if ($kind === 'image') {
			$name = (string)($mark['image'] ?? '');
			if (!isset($images[$name])) throw new DocumentTextException('pdf: a mark names an image that was not sent: ' . $name);
			$w = (float)($mark['w'] ?? 0);
			$h = (float)($mark['h'] ?? 0);
			if ($w <= 0 || $h <= 0) throw new DocumentTextException('pdf: an image mark needs a width and a height');
			if (!isset($image_ids[$name])) {
				$head = substr($images[$name], 0, 8);
				if ($head !== "\x89PNG\r\n\x1a\n" && substr($head, 0, 3) !== "\xFF\xD8\xFF") {
					throw new DocumentTextException('pdf: image ' . $name . ' is neither PNG nor JPEG');
				}
				$image_ids[$name] = $pdf->image->add('@' . $images[$name]);
			}
			$pdf->page->addContent($pdf->image->getSetImage($image_ids[$name], $x, $y, $w, $h, $page_height));
			return;
		}
		$color = (string)($mark['color'] ?? '#000000');
		if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#000000';
		$size = (float)($mark['size'] ?? 10);
		if ($size < 2 || $size > 400) $size = 10;
		$style = !empty($mark['bold']) ? 'B' : '';
		if ($kind === 'text') {
			// One line: a tab or a line break (a typed value's trailing newline)
			// is a space here, never a character some font lacks.
			$text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)($mark['text'] ?? '')));
			$text = self::coverable($text, $family, $replaced);
			if ($text === '') return;
			$font = $pdf->font->insert($pdf->pon, $family, $style, $size);
			$pdf->page->addContent($font['out']);
			$pdf->page->addContent($pdf->color->getPdfFillColor($color));
			$pdf->page->addContent($pdf->getTextLine($text, $x, $y));
			return;
		}
		if ($kind === 'html') {
			$html = self::coverable((string)($mark['html'] ?? ''), $family, $replaced, true);
			if ($html === '') return;
			$w = (float)($mark['w'] ?? 0);
			if ($w <= 0) throw new DocumentTextException('pdf: an html mark needs a width');
			$font = $pdf->font->insert($pdf->pon, $family, '', $size);
			$pdf->page->addContent($font['out']);
			$pdf->page->addContent($pdf->color->getPdfFillColor($color));
			$pdf->addHTMLCell(html: $html, posx: $x, posy: $y, width: $w);
			return;
		}
		throw new DocumentTextException('pdf: a mark of no known kind: ' . $kind);
	}

	/**
	 * Text ready to draw, and which font draws it. The library draws a
	 * character its font lacks as `?`, or drops it, and says nothing; so the
	 * choice is made here. Plain font when every character is in it, wide
	 * font otherwise, and a character neither has becomes MISSING and is
	 * recorded in $replaced.
	 *
	 * @param bool $markup true for HTML: tabs and line breaks are the markup's own and stay
	 */
	private static function coverable(string $text, ?string &$family, array &$replaced, bool $markup = false): string {
		if (!mb_check_encoding($text, 'UTF-8')) $text = mb_scrub($text, 'UTF-8');
		$family = self::FONT_PLAIN;
		if ($text === '' || !preg_match('/[^\x20-\x7E]/', $text)) return $text;
		$chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
		if ($chars === false) return '';
		static $extras = null;
		if ($extras === null) $extras = array_flip(self::PLAIN_EXTRAS);
		$plain = true;
		foreach ($chars as $ch) {
			$o = mb_ord($ch, 'UTF-8');
			if (($o >= 0x20 && $o <= 0x7E) || ($o >= 0xA0 && $o <= 0xFF) || isset($extras[$o])) continue;
			if ($markup && ($o === 9 || $o === 10 || $o === 13)) continue;
			$plain = false;
			break;
		}
		if ($plain) return $text;
		$family = self::FONT_WIDE;
		$has = self::wideCoverage();
		$out = '';
		foreach ($chars as $ch) {
			$o = mb_ord($ch, 'UTF-8');
			if ($markup && ($o === 9 || $o === 10 || $o === 13)) { $out .= $ch; continue; }
			if (isset($has[$o])) { $out .= $ch; continue; }
			$replaced[$ch] = true;
			$out .= self::MISSING;
		}
		return $out;
	}

	/** The wide font's characters, from its definition's width table. */
	private static function wideCoverage(): array {
		static $has = null;
		if ($has !== null) return $has;
		$has = array();
		$file = PathHelper::getRootDir() . '/' . self::FONT_FOLDER . '/dejavu/' . self::FONT_WIDE . '.json';
		$def = json_decode((string)@file_get_contents($file), true);
		foreach ((array)($def['cw'] ?? array()) as $code => $width) {
			$code = (int)$code;
			if ($code >= 0x20) $has[$code] = true;
		}
		return $has;
	}

	/** One line with no control characters, for the seal's Name and Reason. */
	private static function plain(string $s): string {
		$s = mb_scrub($s, 'UTF-8');
		$s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
		return mb_substr(trim($s), 0, 200, 'UTF-8');
	}

	/** A throwable's message, short, for a refusal's reason. */
	private static function words(Throwable $e): string {
		$m = (string)preg_replace('/\s+/', ' ', $e->getMessage());
		return substr($m, 0, 160);
	}
}
