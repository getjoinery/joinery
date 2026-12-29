<?php
/**
 * PdfWriter - the one door for making and stamping PDFs.
 *
 * A feature hands over a description of a PDF (a recipe) and gets the
 * finished bytes back. The recipe can start from somebody else's PDF, put
 * pictures and text on its pages, add pages of its own, and ask for the
 * result to be sealed so any later change is detectable.
 *
 * Nothing here parses a PDF or an image. Outside bytes are opened in two
 * places only, both in the parser jail's subprocess where one is installed:
 * the `qpdf` program (through DocumentText::runTool()), which unlocks an
 * owner-restricted file and bakes form values into the page, and PdfComposer
 * (through DocumentText::parseWith()), which builds the document. The seal is
 * applied afterwards by PdfSeal, in this process, so the sealing key never
 * enters the subprocess.
 *
 * No call throws. Every answer has a `status`:
 *   ok           done
 *   secured      the PDF needs a password to open
 *   too_large    over a limit below; where the limit can be told beforehand, never parsed
 *   failed       damaged file, timeout, out of memory, or a refusal; `detail` says which
 *   unavailable  a piece is missing on this box, or the timestamp service
 *                asked for gave no timestamp; `detail` names it
 *
 * The only file that names the `qpdf` program.
 *
 * See docs/pdf_writer.md.
 *
 * @version 1.2 - a seal's timestamp
 */
class PdfWriter {

	const OK          = 'ok';
	const SECURED     = 'secured';
	const TOO_LARGE   = 'too_large';
	const FAILED      = 'failed';
	const UNAVAILABLE = 'unavailable';

	/** The largest outside PDF taken, in bytes. */
	const MAX_SOURCE_BYTES = 15728640;
	/** The most pages a document may have. */
	const MAX_PAGES = 500;
	/** The most a recipe's images may weigh together, in bytes. */
	const MAX_IMAGE_BYTES = 4194304;
	/** The most marks a recipe may carry. */
	const MAX_MARKS = 2000;

	/** A normalized file had its author's restrictions removed. */
	const WARN_RESTRICTIONS_REMOVED = 'restrictions_removed';
	/** A normalized file carried a digital signature, which rewriting it destroyed. */
	const WARN_SIGNATURE_REMOVED = 'signature_removed';
	/** A character no font here has was drawn as `?`. */
	const WARN_CHARACTERS_REPLACED = 'characters_replaced';

	/** Where the `qpdf` program is looked for. */
	const QPDF_PATHS = array('/usr/bin/qpdf', '/usr/local/bin/qpdf');
	const QPDF_TIMEOUT_SECONDS = 20;
	/**
	 * What the caller's own input file is called where no launcher stages
	 * one: Ubuntu's AppArmor profile for qpdf lets it read `*.pdf` in the
	 * temporary directory and little else.
	 */
	const INPUT_EXTENSION = 'pdf';

	/** @var ?string a `qpdf` to use instead of the installed one (tests) */
	private static $qpdf_override = null;
	/** @var bool false runs `qpdf` outside the launcher (tests, on a box whose launcher cannot hand over a file) */
	private static $tool_fenced = true;

	/**
	 * Whether this box can do everything: compose, take outside PDFs, seal.
	 * `sources` and `seal` say which of the two optional halves work; a recipe
	 * with no outside PDF and no seal needs neither.
	 *
	 * @return array{ok:bool, reason:?string, sources:bool, seal:bool}
	 */
	public static function available(): array {
		$library = self::libraryProblem();
		$sources = $library ?? self::sourceProblem();
		$seal = $library ?? (PdfSeal::usable() ? null : 'this site has no sealing identity yet (update_database mints it)');
		return array(
			'ok' => $library === null && $sources === null && $seal === null,
			'reason' => $library ?? $sources ?? $seal,
			'sources' => $sources === null,
			'seal' => $seal === null,
		);
	}

	/**
	 * The one treatment every outside PDF gets before anything else looks at
	 * it: an owner-restricted file is unlocked, and form values and annotation
	 * appearances are baked into the page. Store the result once and use it
	 * both to show the document and to stamp it, so what was seen is what
	 * gets stamped. Normalizing a normalized file is harmless.
	 *
	 * @return array{status:string, bytes:?string, warnings:string[], detail:?string}
	 */
	public static function normalize(string $pdf): array {
		$answer = function (string $status, ?string $detail = null, ?string $bytes = null, array $warnings = array()): array {
			return array('status' => $status, 'bytes' => $bytes, 'warnings' => $warnings, 'detail' => $detail);
		};
		try {
			if (strlen($pdf) > self::MAX_SOURCE_BYTES) {
				return $answer(self::TOO_LARGE, 'the PDF is over ' . self::megabytes(self::MAX_SOURCE_BYTES));
			}
			// A PDF says so in its first kilobyte. Anything else is not handed on.
			if (strpos(substr($pdf, 0, 1024), '%PDF-') === false) {
				return $answer(self::FAILED, 'not a PDF');
			}
			$problem = self::sourceProblem();
			if ($problem !== null) return $answer(self::UNAVAILABLE, $problem);
			$qpdf = (string)self::qpdfPath();
			$limit = (int)DocumentText::JAIL_ADDRESS_SPACE_BYTES;
			$warnings = array();

			// Does it need a password to open? The exit code is the answer.
			$r = DocumentText::runTool(array($qpdf, '--requires-password', DocumentText::STDIN_FILE_TOKEN),
				$pdf, self::QPDF_TIMEOUT_SECONDS, $limit, self::$tool_fenced, 65536, array(), self::INPUT_EXTENSION);
			if (!empty($r['unavailable'])) return $answer(self::UNAVAILABLE, (string)$r['stderr']);
			if ($r['exit'] === 0) return $answer(self::SECURED, 'the PDF needs a password to open');
			if ($r['exit'] === 3) {
				$warnings[] = self::WARN_RESTRICTIONS_REMOVED;
			} elseif ($r['exit'] !== 2) {
				return $answer(self::FAILED, self::toolWords($r));
			}
			if (self::carriesSignature($pdf)) $warnings[] = self::WARN_SIGNATURE_REMOVED;

			$r = DocumentText::runTool(array($qpdf, '--decrypt', '--generate-appearances', '--flatten-annotations=all',
				DocumentText::STDIN_FILE_TOKEN, '-'),
				$pdf, self::QPDF_TIMEOUT_SECONDS, $limit, self::$tool_fenced, (int)DocumentText::MAX_ANSWER_BYTES, array(), self::INPUT_EXTENSION);
			if (!empty($r['unavailable'])) return $answer(self::UNAVAILABLE, (string)$r['stderr']);
			if (!empty($r['overflow'])) return $answer(self::TOO_LARGE, 'the PDF grew past what can be handled');
			// 0 is clean, 3 is "done, with warnings". Either must have written a PDF.
			if (($r['exit'] !== 0 && $r['exit'] !== 3) || strncmp((string)$r['stdout'], '%PDF-', 5) !== 0) {
				return $answer(self::FAILED, self::toolWords($r));
			}
			return $answer(self::OK, null, (string)$r['stdout'], $warnings);
		} catch (Throwable $e) {
			return $answer(self::FAILED, self::words($e));
		}
	}

	/**
	 * Each page's size, in points, as displayed (rotation applied).
	 *
	 * @return array{status:string, pages:array<int,array{width:float,height:float}>, warnings:string[], detail:?string}
	 */
	public static function describe(string $pdf): array {
		$answer = function (string $status, ?string $detail = null, array $pages = array(), array $warnings = array()): array {
			return array('status' => $status, 'pages' => $pages, 'warnings' => $warnings, 'detail' => $detail);
		};
		try {
			$library = self::libraryProblem();
			if ($library !== null) return $answer(self::UNAVAILABLE, $library);
			$n = self::normalize($pdf);
			if ($n['status'] !== self::OK) return $answer($n['status'], $n['detail']);
			$bundle = PdfComposer::bundle(array('mode' => 'describe', 'max_pages' => self::MAX_PAGES), $n['bytes'], array());
			$warnings = $n['warnings'];
			unset($n);
			$built = self::build($bundle, 1048576);
			if ($built['status'] !== self::OK) return $answer($built['status'], $built['detail']);
			return $answer(self::OK, null, $built['pages'], $warnings);
		} catch (Throwable $e) {
			return $answer(self::FAILED, self::words($e));
		}
	}

	/**
	 * Build a PDF from a recipe:
	 *
	 *   source       an outside PDF to start from (optional; always normalized first)
	 *   pages        the output's pages in order, each ['source' => n] or
	 *                ['blank' => [width, height]]; default: every source page
	 *   images       name => PNG or JPEG bytes
	 *   marks        each has `page` (of the output, from 1), `kind`, `x`, `y`,
	 *                in points from the top-left corner of the page as displayed:
	 *                  image: `image` (a name), `w`, `h`
	 *                  text:  `text`, `size`, `color` (#rrggbb), `bold`; y is the baseline
	 *                  html:  `html` (headings, paragraphs, tables; no file or URL
	 *                         is read), `w`, `size`, `color`, `top`, `bottom`.
	 *                         One that does not fit continues on added pages.
	 *   title        the document's title
	 *   seal         true to seal the result with this site's certificate
	 *   seal_reason  the reason the seal states
	 *   timestamp    the timestamp service the seal must carry a timestamp from
	 *                (PdfSeal::timestampUrl()), or '' for none
	 *
	 * `pages` in the answer is the finished file's pages; `recipe_pages` is, for
	 * each page of the recipe in order, the finished page it became (from 1).
	 *
	 * @return array{status:string, bytes:?string, pages:array, recipe_pages:int[], warnings:string[], seal:?array, detail:?string, replaced:string}
	 */
	public static function compose(array $recipe): array {
		$answer = function (string $status, ?string $detail = null): array {
			return array('status' => $status, 'bytes' => null, 'pages' => array(), 'recipe_pages' => array(),
				'warnings' => array(), 'seal' => null, 'detail' => $detail, 'replaced' => '');
		};
		try {
			$library = self::libraryProblem();
			if ($library !== null) return $answer(self::UNAVAILABLE, $library);

			// The limits that can be told before anything is opened.
			$source = $recipe['source'] ?? null;
			if ($source !== null && !is_string($source)) return $answer(self::FAILED, 'the source is not bytes');
			if ($source !== null && strlen($source) > self::MAX_SOURCE_BYTES) {
				return $answer(self::TOO_LARGE, 'the PDF is over ' . self::megabytes(self::MAX_SOURCE_BYTES));
			}
			$images = array();
			$image_bytes = 0;
			foreach ((array)($recipe['images'] ?? array()) as $name => $bytes) {
				if (!is_string($bytes)) return $answer(self::FAILED, 'image ' . $name . ' is not bytes');
				$images[(string)$name] = $bytes;
				$image_bytes += strlen($bytes);
			}
			if ($image_bytes > self::MAX_IMAGE_BYTES) {
				return $answer(self::TOO_LARGE, 'the images are over ' . self::megabytes(self::MAX_IMAGE_BYTES) . ' together');
			}
			$marks = array_values((array)($recipe['marks'] ?? array()));
			if (count($marks) > self::MAX_MARKS) {
				return $answer(self::TOO_LARGE, 'more than ' . self::MAX_MARKS . ' marks');
			}
			$pages = $recipe['pages'] ?? null;
			if ($pages !== null && !is_array($pages)) return $answer(self::FAILED, 'pages is not a list');
			if (is_array($pages) && count($pages) > self::MAX_PAGES) {
				return $answer(self::TOO_LARGE, 'more than ' . self::MAX_PAGES . ' pages');
			}
			if ($source === null && !is_array($pages)) return $answer(self::FAILED, 'a recipe needs a source or pages');

			$seal = !empty($recipe['seal']);
			$timestamp_url = $seal ? trim((string)($recipe['timestamp'] ?? '')) : '';
			$identity = null;
			if ($seal) {
				$identity = PdfSeal::identity();
				if ($identity === null) {
					return $answer(self::UNAVAILABLE, 'this site has no sealing identity yet (update_database mints it)');
				}
			}

			$warnings = array();
			$normalized = null;
			if ($source !== null) {
				$n = self::normalize($source);
				if ($n['status'] !== self::OK) return $answer($n['status'], $n['detail']);
				$normalized = $n['bytes'];
				$warnings = $n['warnings'];
				unset($n);
			}
			// The recipe's copies are done with: each stage frees what it replaced.
			unset($source, $recipe['source'], $recipe['images']);

			$plan = array(
				'mode' => 'compose',
				'max_pages' => self::MAX_PAGES,
				'marks' => $marks,
				'title' => (string)($recipe['title'] ?? ''),
				'seal' => $seal,
				'seal_name' => $seal ? (string)$identity['name'] : '',
				'seal_reason' => (string)($recipe['seal_reason'] ?? ''),
				'seal_timestamp' => $timestamp_url !== '',
			);
			if (is_array($pages)) $plan['pages'] = array_values($pages);
			unset($marks, $recipe);

			// Each stage frees what it replaced: the parts once they are one
			// bundle, the bundle once the subprocess has it (build()).
			$bundle = PdfComposer::bundle($plan, $normalized, $images);
			unset($normalized, $images, $plan);
			$built = self::build($bundle, (int)DocumentText::MAX_ANSWER_BYTES);
			if ($built['status'] !== self::OK) return $answer($built['status'], $built['detail']);
			foreach ($built['warnings'] as $w) $warnings[] = $w;

			$out = $answer(self::OK);
			$out['pages'] = $built['pages'];
			$out['recipe_pages'] = $built['recipe_pages'];
			$out['warnings'] = array_values(array_unique($warnings));
			$out['replaced'] = $built['replaced'];
			if (!$seal) {
				$out['bytes'] = $built['bytes'];
				return $out;
			}
			// What came back parsed a stranger's file. PdfSeal checks it before signing.
			$sealed = PdfSeal::apply((string)$built['bytes'], (array)$built['range'], $identity, $timestamp_url);
			unset($built);
			if (!$sealed['ok']) {
				return $sealed['later'] ? $answer(self::UNAVAILABLE, $sealed['detail'])
					: $answer(self::FAILED, 'the seal could not be applied: ' . $sealed['detail']);
			}
			$out['bytes'] = $sealed['bytes'];
			$out['seal'] = array('fingerprint' => $sealed['fingerprint'], 'timestamp' => $sealed['timestamp']);
			return $out;
		} catch (Throwable $e) {
			return $answer(self::FAILED, self::words($e));
		}
	}

	/** The installed `qpdf`, or null. */
	public static function qpdfPath(): ?string {
		if (self::$qpdf_override !== null) {
			return is_file(self::$qpdf_override) && is_executable(self::$qpdf_override) ? self::$qpdf_override : null;
		}
		foreach (self::QPDF_PATHS as $path) {
			if (is_file($path) && is_executable($path)) return $path;
		}
		return null;
	}

	/**
	 * Whether these bytes carry a digital signature a person would miss. A
	 * signature's dictionary names the bytes it covers (`/ByteRange [a b c d]`)
	 * and cannot sit inside a compressed object, because the range is measured
	 * on the file itself; so the name is in the file's own bytes, and finding
	 * it is a search, not a parse. The bytes the range leaves out are the
	 * signature, in hex. Two things that look like one are not counted:
	 * a place reserved and still filled with zeros (nothing was signed), and
	 * Adobe's usage-rights signature (`/TransformMethod /UR3`), which many
	 * fillable forms (the IRS's) carry to let Reader save them and which says
	 * nothing about who approved the document.
	 */
	public static function carriesSignature(string $pdf): bool {
		$at = 0;
		$length = strlen($pdf);
		while (($at = strpos($pdf, '/ByteRange', $at)) !== false) {
			$here = $at;
			$at += 10;
			if (!preg_match('/^\/ByteRange\s*\[\s*(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})\s+(\d{1,12})\s*\]/', substr($pdf, $here, 256), $m)) continue;
			$from = (int)$m[1] + (int)$m[2];
			$to = (int)$m[3];
			if ($to <= $from + 2 || $to > $length || $to - $from > 1048576) continue;
			$hex = substr($pdf, $from + 1, $to - $from - 2);
			if (strspn($hex, "0 \r\n\t") === strlen($hex)) continue;
			// The dictionary itself: from the object's start to its end, which
			// lie within a few kilobytes of the range's name and of the hex.
			$lo = max(0, min($here, $from) - 4096);
			$hi = min($length, max($here, $to) + 4096);
			$before = substr($pdf, $lo, min($here, $from) - $lo);
			$cut = strrpos($before, 'endobj');
			if ($cut !== false) $before = substr($before, $cut + 6);
			$after = substr($pdf, max($here, $to), $hi - max($here, $to));
			$cut = strpos($after, 'endobj');
			if ($cut !== false) $after = substr($after, 0, $cut);
			$between = $here < $from ? substr($pdf, $here, $from - $here) : substr($pdf, $to, $here - $to + 120);
			if (preg_match('/\/TransformMethod\s*\/UR/', $before . ' ' . $between . ' ' . $after)) continue;
			return true;
		}
		return false;
	}

	// ── inside ───────────────────────────────────────────────────────────────

	/**
	 * One run of PdfComposer on a bundle, which is emptied as soon as the
	 * subprocess has it: the bundle and the answer are each tens of megabytes
	 * at the limits, and a web worker's memory does not hold both.
	 *
	 * @return array{status:string, detail:?string, bytes:?string, pages:array, recipe_pages:int[], warnings:string[], replaced:string, range:?array}
	 */
	private static function build(string &$bundle, int $max_answer): array {
		$answer = function (string $status, ?string $detail = null): array {
			return array('status' => $status, 'detail' => $detail, 'bytes' => null, 'pages' => array(),
				'recipe_pages' => array(), 'warnings' => array(), 'replaced' => '', 'range' => null);
		};
		$r = DocumentText::parseWithConsuming('PdfComposer', $bundle, array(), $max_answer);
		$bundle = '';
		if ($r['status'] === DocumentText::SKIPPED) return $answer(self::TOO_LARGE, (string)$r['detail']);
		if ($r['status'] !== DocumentText::OK) {
			$detail = (string)$r['detail'];
			return $answer($detail === 'answer too large' ? self::TOO_LARGE : self::FAILED, $detail);
		}
		$text = (string)$r['text'];
		unset($r);
		$brk = strpos($text, "\n");
		$head = json_decode($brk === false ? $text : substr($text, 0, $brk), true);
		if (!is_array($head) || !is_array($head['pages'] ?? null)) return $answer(self::FAILED, 'the composer answered nothing readable');
		$out = $answer(self::OK);
		foreach ($head['pages'] as $size) {
			$out['pages'][] = array('width' => (float)($size[0] ?? 0), 'height' => (float)($size[1] ?? 0));
		}
		$out['recipe_pages'] = array_values(array_map('intval', (array)($head['recipe_pages'] ?? array())));
		$out['warnings'] = array_values(array_filter((array)($head['warnings'] ?? array()), 'is_string'));
		$out['replaced'] = (string)($head['replaced'] ?? '');
		if ($brk === false) {
			return $out; // a description: sizes only, no document
		}
		// Decoded a piece at a time: one more whole copy of the answer here is
		// 27 MB of a web worker's memory at the limits.
		$bytes = '';
		$length = strlen($text);
		for ($at = $brk + 1; $at < $length; $at += 1048576) {
			$piece = base64_decode(substr($text, $at, 1048576), true);
			if ($piece === false) {
				unset($text, $bytes);
				return $answer(self::FAILED, 'the composer answered no PDF');
			}
			$bytes .= $piece;
		}
		unset($text, $piece);
		if (strncmp($bytes, '%PDF-', 5) !== 0) return $answer(self::FAILED, 'the composer answered no PDF');
		$out['bytes'] = $bytes;
		$out['range'] = is_array($head['range'] ?? null) ? array_values($head['range']) : null;
		return $out;
	}

	/** What stops this box composing at all, or null. */
	private static function libraryProblem(): ?string {
		$vendor = rtrim((string)PathHelper::getComposerVendorPath(), '/');
		if (!is_file($vendor . '/tecnickcom/tc-lib-pdf/src/Tcpdf.php')) {
			return 'the PDF library is not installed (composer install)';
		}
		if (!is_file(PathHelper::getRootDir() . '/' . PdfComposer::FONT_FOLDER . '/core/helvetica.json')) {
			return 'the PDF fonts are missing from ' . PdfComposer::FONT_FOLDER;
		}
		return null;
	}

	/**
	 * What stops this box taking an outside PDF, or null. Decided from what
	 * is installed, before anything runs; never read from an exit code.
	 */
	private static function sourceProblem(): ?string {
		if (self::qpdfPath() === null) return 'the qpdf program is not installed';
		if (self::$tool_fenced && DocumentText::jailAvailable()
			&& !(DocumentText::jailFenced() && in_array('stdin-file', DocumentText::jailFeatures(), true))) {
			return 'the installed joinery-jail launcher cannot hand qpdf a file; the next root step installs one that can';
		}
		return null;
	}

	/** Why a run of qpdf did not work, in a line. */
	private static function toolWords(array $r): string {
		if ($r['exit'] === 124) return 'timed out';
		if ($r['exit'] === 137) return 'ran out of memory';
		$said = trim((string)preg_replace('/\s+/', ' ', (string)$r['stderr']));
		$said = (string)preg_replace('#/\S+/joinery[-_]\S+#', 'the file', $said);
		if ($r['exit'] === 125) return 'the parser jail launcher refused: ' . substr($said, 0, 200);
		return 'the PDF could not be read' . ($said !== '' ? ': ' . substr($said, 0, 200) : '');
	}

	private static function megabytes(int $bytes): string {
		return (int)round($bytes / 1048576) . ' MB';
	}

	private static function words(Throwable $e): string {
		return substr((string)preg_replace('/\s+/', ' ', $e->getMessage()), 0, 200);
	}
}
