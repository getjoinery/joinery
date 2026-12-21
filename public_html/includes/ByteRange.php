<?php
/**
 * ByteRange - reading an HTTP Range request header (RFC 7233).
 *
 * Plain code with no model behind it, so the static file path, which runs
 * before the File model loads, answers ranges by the same rules as an
 * uploaded file.
 *
 * Single ranges only. A multi-range request, an unparseable header, or a
 * unit we do not speak all come back as "no range": a server may ignore a
 * Range it cannot honour, and serving the whole thing is always a correct
 * answer. Only a syntactically valid range that falls outside the object is
 * a refusal, because that one is the client being wrong about the file.
 *
 * @version 1.0
 */
class ByteRange {

	/**
	 * @param string|null $header the raw Range header value
	 * @param int         $total  the full object size in bytes
	 * @return array{start:int,end:int}|null|false range, null to ignore, false = unsatisfiable (416)
	 */
	public static function parse($header, $total) {
		if (!is_string($header) || trim($header) === '') {
			return null;
		}
		$total = (int)$total;
		if (!preg_match('/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $m)) {
			return null; // multi-range, another unit, or malformed: serve it whole
		}
		$first = $m[1];
		$last  = $m[2];
		if ($first === '' && $last === '') {
			return null;
		}

		if ($first === '') {
			// Suffix form: the last N bytes. N of 0 asks for nothing, which is
			// the one suffix form that cannot be satisfied.
			$suffix = (int)$last;
			if ($suffix <= 0 || $total <= 0) {
				return false;
			}
			$start = max(0, $total - $suffix);
			return array('start' => $start, 'end' => $total - 1);
		}

		$start = (int)$first;
		if ($total <= 0 || $start >= $total) {
			return false;
		}
		$end = ($last === '') ? $total - 1 : (int)$last;
		if ($end < $start) {
			return false;
		}
		if ($end > $total - 1) {
			$end = $total - 1; // a client may ask past the end; clamp, do not refuse
		}
		return array('start' => $start, 'end' => $end);
	}
}
