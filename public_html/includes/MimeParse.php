<?php
/**
 * MimeParse - read a raw MIME message, whatever its bytes are.
 *
 * A message comes from anybody, so reading one may not hang, take the server's
 * memory, or cost more than its size is worth. MimeParse goes through the text
 * itself, part by part, always forward, and gives back the mail library's own
 * tree (Horde_Mime_Part, the same part numbers). The library is never given
 * the message, nor its header block: it reads only the seven lines that
 * describe a part, one at a time and cut to a length.
 *
 * So the platform never calls Horde_Mime_Part::parseMessage(),
 * Horde_Mime_Part::getRawPartText() or Horde_Mime_Headers::parseHeaders() on a
 * message. It calls parseMessage() here.
 *
 * Nothing is left out silently: a multipart that holds text and no part, for
 * want of its border, is refused like one over a limit.
 *
 * A message over one of the limits below is refused with
 * MimeParseHazardException. Honest mail is far under them. A refused one still
 * arrives: with the text the older splitter finds, and the original message as
 * its one attachment (InboundEmailRouter).
 *
 * Three things are read more kindly than the library does: a part that begins
 * with the empty line has no header lines and keeps its text, blanks after a
 * border are nothing (RFC 2046, 5.1.1), and a last part with no border after
 * it is a part. isCutOff() tells the last kind apart: it may not be whole.
 *
 * @version 2.0 - goes through the parts itself, with limits; the library reads only the lines that describe a part
 * @version 1.0
 */

class MimeParseHazardException extends RuntimeException {
}

class MimeParse {

	/** Attached messages and multiparts inside one another. Fifteen forwards as attachments are 45. */
	const MAX_DEPTH = 50;

	/** Parts of one message, the multiparts counted. */
	const MAX_PARTS = 1000;

	/** The bytes of all parts together: this, or four times the message where that is more. */
	const COPY_FLOOR = 33554432;

	/** How often the message's size may be searched for borders, all levels together (never under twice COPY_FLOOR). */
	const LOOKS = 16;

	/** One describing line with its continuation lines; the rest of a longer one is left out. */
	const HEAD_LINE = 8192;

	/** Fields (;) of one such line. */
	const HEAD_FIELDS = 60;

	/** Describing lines of the whole message, in bytes. */
	const HEAD_ALL = 1048576;

	/** Lines that begin like a border and are none, in the whole message. */
	const FALSE_BORDERS = 100000;

	/** A message up to this size is remembered in a web request too, whose memory is small. */
	const KEEP_BYTES = 8388608;

	const DESCRIBING = array('MIME-Version', 'Content-Type', 'Content-Transfer-Encoding', 'Content-Description',
		'Content-Disposition', 'Content-Duration', 'Content-ID');

	/** The last message read: one that arrives is asked for its parts several times. */
	private static ?array $last = null;

	/**
	 * A raw RFC822 message as a Horde_Mime_Part tree. The same message asked
	 * for again is the same tree: read it, never change it.
	 *
	 * @throws MimeParseHazardException  when the message is over a limit
	 */
	public static function parseMessage(string $raw): Horde_Mime_Part {
		$key = strlen($raw) . ':' . hash('sha256', $raw);
		if (self::$last === null || self::$last['key'] !== $key) {
			self::$last = null;
			$read = self::read($raw);
			if (PHP_SAPI !== 'cli' && strlen($raw) > self::KEEP_BYTES) {
				return self::treeOf($read);
			}
			self::$last = array('key' => $key, 'read' => $read);
		}
		return self::treeOf(self::$last['read']);
	}

	/**
	 * Whether a part is the last of a message whose text ends before the
	 * border that would close it: a message cut off on its way, or one that
	 * never had its closing line. What is there may not be all of the part.
	 */
	public static function isCutOff(Horde_Mime_Part $part): bool {
		return (bool)$part->getMetadata('cut_off');
	}

	/**
	 * The first line of each name in a message's header block, its
	 * continuation lines joined, at most HEAD_LINE bytes: [name in small letters => text].
	 */
	public static function headerLines(string $raw, array $names): array {
		$text = str_replace(array("\r\n", "\r"), "\n", substr($raw, 0, self::HEAD_ALL));
		$end = strpos($text, "\n\n");
		$out = array();
		foreach (self::lines($text, 0, $end === false ? strlen($text) : $end, $names) as $line) {
			[$name, $value] = explode(':', $line, 2);
			$out[strtolower(rtrim($name))] ??= trim($value);
		}
		return $out;
	}

	/** @return Horde_Mime_Part|MimeParseHazardException */
	private static function read(string $raw) {
		require_once(PathHelper::getComposerAutoloadPath());
		$text = str_replace(array("\r\n", "\r"), "\n", $raw);
		$size = strlen($text);
		$left = array(
			'parts' => self::MAX_PARTS,
			'bytes' => max(self::COPY_FLOOR, 4 * $size),
			'looks' => max(2 * self::COPY_FLOOR, self::LOOKS * $size),
			'head'  => self::HEAD_ALL,
			'false' => self::FALSE_BORDERS,
			'blank' => array(0, -1),
		);
		try {
			$message = self::part($text, 0, $size, 'text/plain', 0, true, false, $left);
		} catch (MimeParseHazardException $e) {
			return $e;
		}
		$message->buildMimeIds();
		return $message;
	}

	private static function treeOf($read): Horde_Mime_Part {
		if ($read instanceof MimeParseHazardException) {
			throw new MimeParseHazardException($read->getMessage());
		}
		return $read;
	}

	/**
	 * The part that stands between two offsets of the text. $open: nothing
	 * marks its end but the end of the text. $cut: a border should have.
	 */
	private static function part(string $text, int $from, int $to, string $default_type, int $depth, bool $open, bool $cut,
			array &$left): Horde_Mime_Part {
		if ($depth > self::MAX_DEPTH) {
			throw new MimeParseHazardException('its parts stand in one another more than ' . self::MAX_DEPTH . ' deep');
		}
		if (--$left['parts'] < 0) {
			throw new MimeParseHazardException('it has more than ' . self::MAX_PARTS . ' parts');
		}
		if ($depth > 0 && $from < $to && $text[$from] === "\n") {
			$head_end = $from; // it begins with the empty line: no header lines
			$body = $from + 1;
		} else {
			$blank = self::blankLine($text, $from, $left);
			$all = $blank < 0 || $blank >= $to; // no empty line: all of it is header
			$head_end = $all ? $to : $blank;
			$body = $all ? $to : min($to, $blank + 2);
		}
		$lines = self::describe($text, $from, $head_end, $left);

		$part = new Horde_Mime_Part();
		if ($cut) {
			$part->setMetadata('cut_off', true);
		}
		if ($depth === 0 && !isset($lines['MIME-Version'])) {
			$part->setType('text/plain');
			self::fill($part, $text, $body, $to, '', $left);
			return $part;
		}
		if ($line = $lines['Content-Type']) {
			$part->setType($line->value);
			foreach ($line->params as $name => $value) {
				$part->setContentTypeParameter($name, $value);
			}
		} else {
			$part->setType($default_type);
		}
		$encoding = '';
		if ($line = $lines['Content-Transfer-Encoding']) {
			$encoding = strtolower(trim(strval($line)));
			$part->setTransferEncoding(strval($line));
		}
		if ($line = $lines['Content-Description']) {
			$part->setDescription(strval($line));
		}
		if ($line = $lines['Content-Disposition']) {
			$part->setDisposition($line->value);
			foreach ($line->params as $name => $value) {
				$part->setDispositionParameter($name, $value);
			}
		}
		if ($line = $lines['Content-Duration']) {
			$part->setDuration(strval($line));
		}
		if ($line = $lines['Content-ID']) {
			$part->setContentId(strval($line));
		}

		if ($part->getPrimaryType() === 'multipart') {
			$border = $part->getContentTypeParameter('boundary'); // where none is named, the library makes one up
			if ($border !== null) {
				$inner = $part->getSubType() === 'digest' ? 'message/rfc822' : 'text/plain';
				[$stretches, $ended] = self::between($text, $body, $to, '--' . $border, $left);
				$last = count($stretches) - 1;
				foreach ($stretches as $i => $stretch) {
					$ends_open = $open && !$ended && $i === $last;
					$part[] = self::part($text, $stretch[0], $stretch[1], $inner, $depth + 1, $ends_open, $ends_open, $left);
				}
			}
			return $part;
		}
		self::fill($part, $text, $body, $to, $encoding, $left);
		if ($part->getPrimaryType() === 'message' && $part->getSubType() === 'rfc822') {
			$part[] = self::part($text, $body, $to, 'text/plain', $depth + 1, $open, $cut, $left);
		}
		return $part;
	}

	/**
	 * Put a part's bytes in, decoded. uuencode is taken apart here: the
	 * library gives nothing at all for a file over some 500 KB.
	 */
	private static function fill(Horde_Mime_Part $part, string $text, int $from, int $to, string $encoding, array &$left): void {
		if ($to <= $from) {
			return;
		}
		if (($left['bytes'] -= $to - $from) < 0) {
			throw new MimeParseHazardException('its parts hold the same text too many times over');
		}
		$bytes = substr($text, $from, $to - $from);
		if (in_array($encoding, array('uuencode', 'x-uuencode', 'x-uue'), true)) {
			$part->setContents(self::uudecode($bytes), array('encoding' => 'binary'));
			return;
		}
		$part->setContents($bytes);
	}

	/** The first uuencoded file in $text, or '' when there is none. */
	private static function uudecode(string $text): string {
		if (preg_match('/^begin [0-7]{3} [^\n]+\n/m', $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
			return '';
		}
		$from = $m[0][1] + strlen($m[0][0]);
		$end = strpos($text, "\nend", $from - 1);
		return $end === false ? '' : (string)@convert_uudecode(substr($text, $from, $end + 1 - $from));
	}

	/**
	 * Where the next empty line begins at or after $from, -1 for none. Parts
	 * are asked in the order they stand, and the answer is remembered, so the
	 * text is gone through once.
	 */
	private static function blankLine(string $text, int $from, array &$left): int {
		[$asked, $found] = $left['blank'];
		if ($found === -2 && $from >= $asked) {
			return -1;
		}
		if ($found >= $from && $from >= $asked) {
			return $found;
		}
		$at = strpos($text, "\n\n", $from);
		$left['blank'] = array($from, $at === false ? -2 : $at);
		return $at === false ? -1 : $at;
	}

	/**
	 * What the describing lines of a header block say. The library reads them
	 * one at a time, the first of each name; one it cannot read counts as not
	 * there.
	 */
	private static function describe(string $text, int $from, int $to, array &$left): Horde_Mime_Headers {
		$headers = new Horde_Mime_Headers();
		foreach (self::lines($text, $from, $to, self::DESCRIBING) as $line) {
			$colon = strpos($line, ':');
			$name = rtrim(substr($line, 0, $colon));
			if (isset($headers[$name])) {
				continue;
			}
			if (substr_count($line, ';') > self::HEAD_FIELDS
					&& preg_match('/^(?:[^;]*+;){' . self::HEAD_FIELDS . '}/', $line, $m) === 1) {
				$line = $m[0];
			}
			if (($left['head'] -= strlen($line)) < 0) {
				throw new MimeParseHazardException('its parts describe themselves in more than ' . self::HEAD_ALL . ' bytes');
			}
			try {
				$headers->addHeader($name, trim(substr($line, $colon + 1)));
			} catch (\Horde_Exception $e) {
				continue; // a comment that never closes, for one
			}
		}
		return $headers;
	}

	/** The lines of a header block that have one of these names, joined with their continuation lines; twenty at most. */
	private static function lines(string $text, int $from, int $to, array $names): array {
		$wanted = '/^(?:' . implode('|', array_map('preg_quote', $names)) . ')[ \t]*:/i';
		$shortest = min(array_map('strlen', $names));
		$letters = implode('', array_map(function ($name) { return strtolower($name[0]) . strtoupper($name[0]); }, $names));
		$out = array();
		$line = null; // the wanted one that is being put together
		for ($at = $from; $at < $to && count($out) < 20; $at = $end + 1) {
			$end = strpos($text, "\n", $at);
			if ($end === false || $end > $to) {
				$end = $to;
			}
			if ($end === $at) {
				break; // an empty line first: no header lines
			}
			if ($at !== $from && ($text[$at] === ' ' || $text[$at] === "\t")) {
				if ($line !== null && strlen($line) < self::HEAD_LINE) {
					$line .= ' ' . ltrim(substr($text, $at, min($end - $at, self::HEAD_LINE)));
				}
				continue;
			}
			if ($line !== null) {
				$out[] = substr($line, 0, self::HEAD_LINE);
				$line = null;
			}
			if ($end - $at > $shortest && strpos($letters, $text[$at]) !== false
					&& preg_match($wanted, substr($text, $at, min($end - $at, 40))) === 1) {
				$line = substr($text, $at, min($end - $at, self::HEAD_LINE));
			}
		}
		if ($line !== null) {
			$out[] = substr($line, 0, self::HEAD_LINE);
		}
		return $out;
	}

	/**
	 * The stretches between a multipart's border lines, as [[from, to], ...],
	 * and whether the last of them ends at a border. A line that begins with
	 * the mark and goes on with anything else is text. Only the part's own text is
	 * searched, each place in it once. Text with no border in it is no empty
	 * multipart: whoever stores the message has to keep the whole of it.
	 */
	private static function between(string $text, int $from, int $to, string $mark, array &$left): array {
		if (($left['looks'] -= $to - $from) < 0) {
			throw new MimeParseHazardException('too many of its parts stand round one another');
		}
		$region = "\n" . substr($text, $from, $to - $from);
		$out = array();
		$start = null;
		$at = 0;
		$length = strlen($mark) + 1;
		while (($at = strpos($region, "\n" . $mark, $at)) !== false) {
			$line_end = $at + $length;
			$next = $region[$line_end] ?? "\n";
			if ($next === ' ' || $next === "\t") {
				$line_end += strspn($region, " \t", $line_end);
				$next = $region[$line_end] ?? "\n";
				if ($next !== "\n") {
					$next = ''; // text, not a closing line
				}
			}
			$closes = $next === '-' && preg_match('/\G--[ \t]*(?:\n|\z)/', $region, $m, 0, $line_end) === 1;
			if ($next !== "\n" && !$closes) { // another border may begin like this one, and go on with a dash
				if (--$left['false'] < 0) {
					throw new MimeParseHazardException('it has too many lines like its border');
				}
				$at += $length;
				continue;
			}
			if ($start !== null) {
				$out[] = array($from + $start, $from + max($start, $at - 1));
				if (count($out) > $left['parts']) {
					throw new MimeParseHazardException('it has more than ' . self::MAX_PARTS . ' parts');
				}
			}
			if ($closes) {
				if (!$out && trim(substr($region, 0, $at) . substr($region, $line_end + 2)) !== '') {
					throw new MimeParseHazardException('there is text in it, but no part');
				}
				return array($out, true);
			}
			$at = $start = $line_end; // the line end: the next border may follow at once
		}
		if ($start !== null && $from + $start < $to) {
			$out[] = array($from + $start, $to);
			return array($out, false);
		}
		if (!$out && trim($region) !== '') {
			throw new MimeParseHazardException('none of its borders is in it');
		}
		return array($out, true);
	}
}
?>
