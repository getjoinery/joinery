<?php
/**
 * IcsImporter — RFC 5545 iCalendar reader + importer.
 *
 * The read-side companion to IcsHelper (which writes .ics). Three stages, kept as
 * separate public static methods so each is independently testable and a future
 * sync feature can reuse the parser, but in one file because they are one
 * operation at this scale:
 *
 *   parse()              raw .ics text  → structured events (pure; no DB)
 *   translateRecurrence() parsed RRULE  → native cal_recurrence_* fields, or null
 *   import()             parsed events  → saved CalendarEntry rows + a summary
 *
 * nativeToRrule() is translateRecurrence() run backwards, kept beside it so the two
 * stay inverses: IcsExporter writes a native series with it.
 *
 * Import is one-directional, manual, owner-scoped: each VEVENT becomes a native
 * cal_entries row owned by the given CalendarSubject. See docs/calendar.md.
 *
 * importUpload() is the door both import forms use (the calendar page and the
 * setup wizard): the upload's checks, which calendar it goes into, then the three
 * stages.
 *
 * @version 1.8 - an all-day event with a DURATION ends at a midnight, also where the clocks change; an event that ends after the year 9999 is refused
 * @version 1.7 - an import goes into a calendar the member picks, or a new one, and can move
 *   the entries already here into it; the file's own name is read; an event id over 255
 *   characters is recognised when the file comes again
 * @version 1.6 - a time zone by an old name or Outlook's name is read as that zone, not the reader's own
 * @version 1.5
 * @changelog 1.5 - the import's run record (an EventLog row) is the server's own
 *   bookkeeping, written in server_initiated_write(): a member's import was refused it.
 * @changelog 1.4 - nativeToRrule(), the inverse of translateRecurrence(). A UTC UNTIL,
 *   EXDATE or RECURRENCE-ID counts in the series' zone: read as a UTC date it could
 *   land a day off. STATUS maps to cal_status. An entry downloaded from this calendar
 *   (UID cal-{id}@{site}) is already here and is skipped on a re-import.
 * @changelog 1.3 - LOCATION / DESCRIPTION / URL map to the entry's details
 * @changelog 1.3 - the file-scope requires are gone. parse() used none of them,
 *   and they are what put the site config inside the parser jail: any of them
 *   reaches LibraryFunctions, which pulls SystemBase, which pulls the errors
 *   model, which pulls the users model, which boots the settings singleton at
 *   file scope. The document extractor calls parse() to read a calendar
 *   attachment, and that subprocess has no config file and no database by
 *   design. Classes resolve by name, so nothing here needed a require.
 * @changelog 1.2 - parse(): repeated ATTENDEE lines collect into an 'attendees' list (like exdates) instead of overwriting one props slot
 */

// No file-scope requires. Classes resolve by name, so these bought nothing —
// and they cost the parser jail: the document extractor calls parse() to read a
// calendar attachment in a subprocess that has no config file and no database,
// and requiring a model here reached Globalvars before a line of the calendar
// was read (calendar_entry_class -> LibraryFunctions -> SystemBase ->
// general_errors_class -> users_class, which boots the settings singleton at
// file scope). The import half still resolves every one of these by name at the
// moment it uses them.

class IcsImporter {

	/** Hard cap on events processed from a single file (excess reported, never silent). */
	const MAX_EVENTS = 5000;

	/** The largest file either import form takes. */
	const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

	/** What the "Import into" choice sends for a calendar that is yet to be made. */
	const NEW_CALENDAR = 'new';

	// =========================================================================
	// The door for both import forms
	// =========================================================================

	/**
	 * Import an uploaded .ics file as either form asks for it.
	 *
	 * @param array|null $file  the $_FILES entry
	 * @param array      $input import_into (a calendar id, or NEW_CALENDAR), new_calendar_name, move_existing
	 * @return array import()'s summary, or ['error' => words for the member]
	 */
	public static function importUpload(?array $file, array $input, CalendarSubject $subject, string $tz): array {
		$tmp = (string)($file['tmp_name'] ?? '');
		if (!$file || $tmp === '' || !is_uploaded_file($tmp)) {
			return ['error' => 'Choose an .ics file to import.'];
		}
		if ($file['error'] !== UPLOAD_ERR_OK) {
			return ['error' => 'The file could not be uploaded. Please try again.'];
		}
		if ($file['size'] > self::MAX_UPLOAD_BYTES) {
			return ['error' => 'That file is too large (the limit is 5 MB).'];
		}
		return self::importText((string)file_get_contents($tmp), $input, $subject, $tz);
	}

	/** importUpload() from the file's text on. */
	public static function importText(string $contents, array $input, CalendarSubject $subject, string $tz): array {
		if (stripos($contents, 'BEGIN:VCALENDAR') === false) {
			return ['error' => 'That does not look like a calendar (.ics) file.'];
		}
		$into = $input['import_into'] ?? '';
		if (!is_scalar($into) || (string)$into === '') {
			return ['error' => 'Choose which calendar to import into.'];
		}
		$parsed = self::parse($contents);
		$live = Calendar::liveFor($subject);
		try {
			if ((string)$into === self::NEW_CALENDAR) {
				$name = trim((string)($input['new_calendar_name'] ?? ''));
				if ($name === '') {
					$name = trim(mb_substr(trim((string)($parsed['calendar']['X-WR-CALNAME'] ?? '')), 0, Calendar::NAME_MAX_LENGTH));
				}
				if ($name === '') {
					return ['error' => 'Give the new calendar a name.'];
				}
				$target = CalendarList::freeName($live, $name);
			} else {
				$target = CalendarList::one($live, (int)$into);
			}
		} catch (CalendarException $e) {
			return ['error' => $e->getMessage()];
		}
		return self::import($parsed, $subject, $tz, $target, !empty($input['move_existing']));
	}

	/** iCalendar weekday code → native day-of-week digit (0=Sun…6=Sat). */
	private static $DAY = ['SU'=>0, 'MO'=>1, 'TU'=>2, 'WE'=>3, 'TH'=>4, 'FR'=>5, 'SA'=>6];

	// =========================================================================
	// Stage 1 — parse (pure format reader)
	// =========================================================================

	/**
	 * Parse raw .ics text into a structured array.
	 *
	 * @return array ['calendar' => [name => value], 'events' => [ event, ... ]]
	 *   Each event: ['props' => [NAME => ['value'=>, 'params'=>]], 'exdates' => [...], 'attendees' => [...]]
	 *   EXDATE and ATTENDEE repeat legally, so each collects into its own list
	 *   rather than a props slot that would keep only the last one.
	 */
	public static function parse(string $ics_text): array {
		// Strip a leading UTF-8 BOM.
		if (substr($ics_text, 0, 3) === "\xEF\xBB\xBF") {
			$ics_text = substr($ics_text, 3);
		}
		// Unfold continuation lines (CRLF or LF followed by space/tab). Inverse of
		// IcsHelper::foldLines().
		$ics_text = preg_replace("/\r\n[ \t]/", '', $ics_text);
		$ics_text = preg_replace("/\n[ \t]/", '', $ics_text);
		// Normalize remaining line endings.
		$ics_text = str_replace("\r\n", "\n", $ics_text);
		$ics_text = str_replace("\r", "\n", $ics_text);
		$lines = explode("\n", $ics_text);

		$calendar   = [];
		$events     = [];
		$cur        = null; // current VEVENT being assembled
		$nested     = 0;    // depth of a component nested inside the VEVENT (e.g. VALARM)
		$skip_depth = 0;    // depth of a top-level non-VEVENT component (e.g. VTIMEZONE)

		foreach ($lines as $line) {
			if ($line === '') { continue; }
			$p = self::_parseContentLine($line);
			if ($p === null) { continue; }
			$name = $p['name'];
			$val  = $p['value'];

			if ($name === 'BEGIN') {
				$comp = strtoupper($val);
				if ($cur !== null) {
					$nested++; // a component inside the event (VALARM)
				} elseif ($comp === 'VCALENDAR') {
					// The file itself: its own lines (the calendar's name) are read below.
				} elseif ($comp === 'VEVENT') {
					$cur = ['props' => [], 'exdates' => [], 'attendees' => []];
					$nested = 0;
				} else {
					$skip_depth++; // VTIMEZONE / STANDARD / DAYLIGHT etc.
				}
				continue;
			}
			if ($name === 'END') {
				$comp = strtoupper($val);
				if ($cur !== null && $nested > 0) {
					$nested--;
				} elseif ($cur !== null && $comp === 'VEVENT') {
					$events[] = $cur;
					$cur = null;
				} elseif ($cur === null && $comp !== 'VCALENDAR' && $skip_depth > 0) {
					$skip_depth--;
				}
				continue;
			}

			if ($cur !== null && $nested === 0) {
				if ($name === 'EXDATE') {
					$cur['exdates'][] = ['value' => $val, 'params' => $p['params']];
				} elseif ($name === 'ATTENDEE') {
					$cur['attendees'][] = ['value' => $val, 'params' => $p['params']];
				} else {
					$value = in_array($name, ['SUMMARY', 'DESCRIPTION', 'LOCATION', 'COMMENT'], true)
						? self::unescapeText($val)
						: $val;
					$cur['props'][$name] = ['value' => $value, 'params' => $p['params']];
				}
			} elseif ($cur === null && $skip_depth === 0) {
				$calendar[$name] = $name === 'X-WR-CALNAME' ? self::unescapeText($val) : $val;
			}
		}

		// A VEVENT still open at EOF is truncated — report it rather than dropping
		// it on the floor, which would leave a gap no later stage could see.
		return ['calendar' => $calendar, 'events' => $events, 'truncated' => ($cur !== null)];
	}

	/** Unescape an RFC 5545 TEXT value. Inverse of IcsHelper::escapeText(). */
	public static function unescapeText($t) {
		if ($t === null) { return ''; }
		$out = '';
		$len = strlen($t);
		for ($i = 0; $i < $len; $i++) {
			$c = $t[$i];
			if ($c === '\\' && $i + 1 < $len) {
				$n = $t[$i + 1];
				if ($n === 'n' || $n === 'N') { $out .= "\n"; $i++; }
				elseif ($n === ',' || $n === ';' || $n === '\\') { $out .= $n; $i++; }
				else { $out .= $c; }
			} else {
				$out .= $c;
			}
		}
		return $out;
	}

	/** Split `NAME;PARAM=v;PARAM="q:v":VALUE` into name, params map, value. */
	private static function _parseContentLine($line) {
		$len = strlen($line);
		$inq = false;
		$colon = -1;
		for ($i = 0; $i < $len; $i++) {
			$c = $line[$i];
			if ($c === '"') { $inq = !$inq; }
			elseif ($c === ':' && !$inq) { $colon = $i; break; }
		}
		if ($colon === -1) { return null; }

		$namepart = substr($line, 0, $colon);
		$value    = substr($line, $colon + 1);

		$segs = self::_splitUnquoted($namepart, ';');
		$name = strtoupper(trim(array_shift($segs)));
		if ($name === '') { return null; }

		$params = [];
		foreach ($segs as $seg) {
			$eq = strpos($seg, '=');
			if ($eq === false) { continue; }
			$params[strtoupper(substr($seg, 0, $eq))] = trim(substr($seg, $eq + 1), '"');
		}
		return ['name' => $name, 'params' => $params, 'value' => $value];
	}

	/** Split on $delim, ignoring delimiters inside double quotes. */
	private static function _splitUnquoted($str, $delim) {
		$parts = [];
		$cur = '';
		$inq = false;
		$len = strlen($str);
		for ($i = 0; $i < $len; $i++) {
			$c = $str[$i];
			if ($c === '"') { $inq = !$inq; $cur .= $c; continue; }
			if ($c === $delim && !$inq) { $parts[] = $cur; $cur = ''; continue; }
			$cur .= $c;
		}
		$parts[] = $cur;
		return $parts;
	}

	// =========================================================================
	// Stage 2 — translate recurrence (pure)
	// =========================================================================

	/**
	 * Translate a parsed RRULE into native recurrence fields, or null when the
	 * rule is not expressible in the native model. This is the single source of
	 * truth for "is this rule natively expressible?"
	 *
	 * @param array       $rrule       e.g. ['FREQ'=>'WEEKLY','BYDAY'=>'MO,WE','INTERVAL'=>'2']
	 * @param string      $start_local Event local start 'Y-m-d H:i:s' (anchor for by-day / COUNT)
	 * @param string|null $tz          The series' zone, which a UTC UNTIL is read in
	 * @return array|null ['type','interval','days_of_week','week_of_month','end_date']
	 */
	public static function translateRecurrence(array $rrule, string $start_local, ?string $tz = null): ?array {
		$freq = isset($rrule['FREQ']) ? strtoupper($rrule['FREQ']) : '';
		$type_map = ['DAILY'=>'daily', 'WEEKLY'=>'weekly', 'MONTHLY'=>'monthly', 'YEARLY'=>'yearly'];
		if (!isset($type_map[$freq])) { return null; }
		$type = $type_map[$freq];
		$interval = isset($rrule['INTERVAL']) ? max(1, (int)$rrule['INTERVAL']) : 1;

		// Parts the native model cannot express at all.
		foreach (['BYSETPOS', 'BYWEEKNO', 'BYYEARDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND'] as $u) {
			if (isset($rrule[$u]) && $rrule[$u] !== '') { return null; }
		}

		$start_date  = substr($start_local, 0, 10);
		$start_dt    = new DateTime($start_date);
		$start_day   = (int)$start_dt->format('j');
		$start_month = (int)$start_dt->format('n');

		$days = null;  // weekly: comma DOW list; monthly-by-weekday: single DOW digit
		$week = null;  // monthly-by-weekday ordinal (1-4, -1)

		$has = function ($k) use ($rrule) { return isset($rrule[$k]) && $rrule[$k] !== ''; };

		switch ($type) {
			case 'daily':
				if ($has('BYDAY') || $has('BYMONTHDAY')) { return null; }
				break;

			case 'weekly':
				if ($has('BYDAY')) {
					$nums = [];
					foreach (explode(',', $rrule['BYDAY']) as $t) {
						if (!preg_match('/^([+-]?\d+)?(SU|MO|TU|WE|TH|FR|SA)$/', trim($t), $m)) { return null; }
						if (isset($m[1]) && $m[1] !== '') { return null; } // ordinal invalid for weekly
						$nums[] = self::$DAY[$m[2]];
					}
					sort($nums);
					$days = implode(',', array_values(array_unique($nums)));
				}
				break;

			case 'monthly':
				if ($has('BYDAY') && $has('BYMONTHDAY')) { return null; }
				if ($has('BYDAY')) {
					$toks = explode(',', $rrule['BYDAY']);
					if (count($toks) !== 1) { return null; }
					if (!preg_match('/^([+-]?\d+)(SU|MO|TU|WE|TH|FR|SA)$/', trim($toks[0]), $m)) { return null; }
					$ord = (int)$m[1];
					if (!in_array($ord, [1, 2, 3, 4, -1], true)) { return null; }
					$week = $ord;
					$days = (string)self::$DAY[$m[2]];
				} elseif ($has('BYMONTHDAY')) {
					$md = explode(',', $rrule['BYMONTHDAY']);
					// Native monthly-by-day uses the start date's day; only an exact match fits.
					if (count($md) !== 1 || (int)$md[0] !== $start_day) { return null; }
				}
				if ($has('BYMONTH')) { return null; }
				break;

			case 'yearly':
				if ($has('BYDAY')) { return null; }
				if ($has('BYMONTHDAY')) {
					$md = explode(',', $rrule['BYMONTHDAY']);
					if (count($md) !== 1 || (int)$md[0] !== $start_day) { return null; }
				}
				if ($has('BYMONTH')) {
					$bm = explode(',', $rrule['BYMONTH']);
					if (count($bm) !== 1 || (int)$bm[0] !== $start_month) { return null; }
				}
				break;
		}

		// End condition: UNTIL → end date; COUNT → walk to the Nth occurrence.
		$end_date = null;
		if ($has('UNTIL')) {
			$end_date = self::_untilDate($rrule['UNTIL'], $start_local, $tz);
		} elseif ($has('COUNT')) {
			$count = (int)$rrule['COUNT'];
			if ($count >= 1) {
				$probe = new CalendarEntry(NULL);
				$probe->set('cal_recurrence_type',          $type);
				$probe->set('cal_recurrence_interval',      $interval);
				$probe->set('cal_recurrence_days_of_week',  $days);
				$probe->set('cal_recurrence_week_of_month', $week);
				$probe->set('cal_start_local',              $start_local);
				$end_date = $probe->nth_occurrence_date($start_date, $count);
			}
		}

		return [
			'type'          => $type,
			'interval'      => $interval,
			'days_of_week'  => $days,
			'week_of_month' => $week,
			'end_date'      => $end_date,
		];
	}

	/**
	 * The RRULE for native recurrence fields: translateRecurrence() run backwards, so a
	 * rule written here reads back as the same fields.
	 *
	 * @param array       $native      ['type','interval','days_of_week','week_of_month','end_date']
	 * @param string      $start_local The series' local start 'Y-m-d H:i:s'
	 * @param string|null $tz          The series' zone, or null for an all-day series. The end
	 *                                 date is written as a date for an all-day series, else as
	 *                                 the UTC instant of its last second in $tz (RFC 5545 asks
	 *                                 for UTC beside a TZID start)
	 * @return string '' when the type is not one the native model has
	 */
	public static function nativeToRrule(array $native, string $start_local, ?string $tz): string {
		$freq = ['daily'=>'DAILY', 'weekly'=>'WEEKLY', 'monthly'=>'MONTHLY', 'yearly'=>'YEARLY'];
		$type = (string)($native['type'] ?? '');
		if (!isset($freq[$type])) { return ''; }
		$parts = ['FREQ=' . $freq[$type]];
		$interval = max(1, (int)($native['interval'] ?? 1));
		if ($interval > 1) { $parts[] = 'INTERVAL=' . $interval; }

		$code = array_flip(self::$DAY);
		$days = trim((string)($native['days_of_week'] ?? ''));
		$week = $native['week_of_month'] ?? null;
		if ($type === 'weekly' && $days !== '') {
			$parts[] = 'BYDAY=' . implode(',', array_map(function ($d) use ($code) { return $code[(int)$d]; }, explode(',', $days)));
		} elseif ($type === 'monthly' && $week !== null && $week !== '') {
			// The weekday is the stored digit, else the one the series starts on.
			$dow = $days !== '' ? (int)$days : (int)date('w', strtotime(substr($start_local, 0, 10)));
			$parts[] = 'BYDAY=' . (int)$week . $code[$dow];
		}
		// A monthly series by date and a yearly one repeat on the start's day and month,
		// which is what an RRULE with no BYMONTHDAY or BYMONTH means.

		if (!empty($native['end_date'])) {
			$end = substr((string)$native['end_date'], 0, 10);
			$parts[] = 'UNTIL=' . ($tz === null
				? str_replace('-', '', $end)
				: str_replace(['-', ':', ' '], ['', '', 'T'], LibraryFunctions::convert_time($end . ' 23:59:59', $tz, 'UTC', 'Y-m-d H:i:s')) . 'Z');
		}
		return implode(';', $parts);
	}

	/**
	 * The last date a series may land on, from its UNTIL. A date is that date. A time
	 * counts in the series' zone: a UTC time (what RFC 5545 asks for) is moved into $tz
	 * first, and when it falls earlier in the day than the series starts, that day's
	 * occurrence is past it and the series ends the day before.
	 */
	private static function _untilDate(string $until, string $start_local, ?string $tz): ?string {
		$u = self::_parseDt($until);
		if ($u === null) { return null; }
		if ($u['is_date']) { return $u['date']; }
		$local = $u['date'] . ' ' . $u['time'];
		if ($u['is_utc'] && $tz !== null) {
			$local = LibraryFunctions::convert_time($local, 'UTC', $tz, 'Y-m-d H:i:s');
		}
		$day = substr($local, 0, 10);
		return substr($local, 11, 8) < substr($start_local, 11, 8)
			? date('Y-m-d', strtotime($day . ' -1 day'))
			: $day;
	}

	/** The date a parsed DATE or DATE-TIME falls on in $tz: a UTC time is moved into $tz first. */
	private static function _localDate(array $dt, string $tz): string {
		if ($dt['is_utc'] && !$dt['is_date']) {
			return LibraryFunctions::convert_time($dt['date'] . ' ' . $dt['time'], 'UTC', $tz, 'Y-m-d');
		}
		return $dt['date'];
	}

	// =========================================================================
	// Stage 3 — import (persist + summarize)
	// =========================================================================

	/**
	 * Persist parsed events as native entries owned by $subject.
	 * Best-effort per event: one bad VEVENT is recorded and skipped.
	 *
	 * @param Calendar|string|null $into the owner's calendar they go onto; a string is the name
	 *               of one to make, just before the first entry goes onto it, so a file with
	 *               nothing new in it leaves no empty calendar; null is the default
	 * @param bool $move an event that is here already, on another calendar, moves to $into
	 * @return array summary: created, moved, skipped_duplicate, imported_as_single,
	 *               warnings[], failed[], failed_reasons[], read, capped,
	 *               calendar_id (null when nothing went onto it), calendar_name
	 */
	public static function import(array $parsed, CalendarSubject $subject, string $tz, $into = null, bool $move = false): array {
		$summary = [
			'created'            => 0,
			'move'               => $move,
			'moved'              => 0, // events in the file that were here and changed calendar
			'skipped_duplicate'  => 0,
			'imported_as_single' => 0,
			'warnings'           => [],
			'failed'             => [],
			'failed_reasons'     => [], // reason => count, for display and the run record
			'read'               => count($parsed['events'] ?? []), // VEVENTs the parser assembled
			'capped'             => 0,
			'calendar_id'        => null,
			'calendar_name'      => $into instanceof Calendar ? (string)$into->get('cln_name') : (string)$into,
		];
		// The calendar's id, asked for only when something is about to go onto it.
		$target = function () use (&$into, &$summary, $subject): int {
			if (!$into instanceof Calendar) {
				try {
					$into = $into === null ? Calendar::defaultFor($subject) : CalendarList::save($subject, 0, ['name' => $into]);
				} catch (CalendarException $e) {
					// The name was free when the import began. Said without the name: this goes in the run's record.
					throw new CalendarException('The new calendar could not be made. Choose it in "Import into" and try again.');
				}
				$summary['calendar_name'] = (string)$into->get('cln_name');
			}
			$summary['calendar_id'] = (int)$into->key;
			return (int)$into->key;
		};

		if (!empty($parsed['truncated'])) {
			$summary['read']++; // an event was present in the file, just unreadable
			$summary['failed'][] = ['uid' => '(none)', 'reason' => 'The file ended in the middle of an event; it may be incomplete.'];
		}

		$events = $parsed['events'] ?? [];
		if (count($events) > self::MAX_EVENTS) {
			$summary['capped'] = count($events) - self::MAX_EVENTS;
			$events = array_slice($events, 0, self::MAX_EVENTS);
		}

		if ($into === null && $move) {
			$into = Calendar::defaultFor($subject);   // a move has to know where from the start
		}
		$existing     = self::_existing($subject); // what is on this subject's calendars already
		$created_uids = [];                        // uid => saved parent (for override matching)
		$moved_uids   = [];                        // uid => true: here already, and moved by this run

		// Separate modified-occurrence overrides (RECURRENCE-ID) from normal events.
		$normal = [];
		$overrides = [];
		foreach ($events as $ev) {
			if (isset($ev['props']['RECURRENCE-ID'])) { $overrides[] = $ev; }
			else { $normal[] = $ev; }
		}

		// --- Pass A: normal events (series parents and one-off entries) ---
		foreach ($normal as $ev) {
			$uid = isset($ev['props']['UID']) ? $ev['props']['UID']['value'] : null;
			try {
				if ($uid !== null && isset($created_uids[$uid])) {
					$summary['skipped_duplicate']++;
					continue;
				}
				if ($uid !== null && isset($existing['uids'][self::_storedUid($uid)])) {
					if ($move && self::_moveEvent($existing, $uid, $subject, $into, $target)) {
						$summary['moved']++;
						$moved_uids[$uid] = true;
					} else {
						$summary['skipped_duplicate']++;
					}
					continue;
				}
				$entry = self::_buildEntry($ev, $subject, $tz, $summary, false);
				if ($entry === null) { continue; }
				$entry->set('cal_cln_calendar_id', $target());
				$entry->save();
				$summary['created']++;
				if ($uid !== null) { $created_uids[$uid] = $entry; }
				if ($entry->is_recurring_parent() && !empty($ev['exdates'])) {
					self::_applyExdates($entry, $ev['exdates']);
				}
			} catch (Throwable $e) {
				$summary['failed'][] = ['uid' => $uid ?? '(none)', 'reason' => $e->getMessage()];
			}
		}

		// --- Pass B: modified occurrences (RECURRENCE-ID) ---
		foreach ($overrides as $ev) {
			$uid = isset($ev['props']['UID']) ? $ev['props']['UID']['value'] : null;
			try {
				$parent = ($uid !== null && isset($created_uids[$uid])) ? $created_uids[$uid] : null;

				// Parent already imported in a prior run → skip the override too. It
				// went wherever its series went, so it counts as its series did.
				if ($parent === null && $uid !== null && isset($existing['uids'][self::_storedUid($uid)])) {
					$summary[isset($moved_uids[$uid]) ? 'moved' : 'skipped_duplicate']++;
					continue;
				}

				$rep = self::_buildEntry($ev, $subject, $tz, $summary, true); // skip recurrence
				if ($rep === null) { continue; }

				$rid    = $ev['props']['RECURRENCE-ID'];
				$rid_dt = self::_parseDt($rid['value']);

				if ($parent !== null && $parent->is_recurring_parent() && $rid_dt !== null) {
					$rid_date = self::_localDate($rid_dt, $parent->get('cal_timezone') ?: $tz);
					$exc = new CalEntryException(NULL);
					$exc->set('cex_cal_entry_id',   $parent->key);
					$exc->set('cex_exception_date', $rid_date);
					$exc->save();
					$rep->set('cal_parent_entry_id',   $parent->key);
					$rep->set('cal_parent_entry_date', $rid_date);
				} else {
					$summary['warnings'][] = 'An edited occurrence had no matching series in the file; it was imported as a standalone entry.';
				}
				$rep->set('cal_cln_calendar_id', $target());
				$rep->save();
				$summary['created']++;
			} catch (Throwable $e) {
				$summary['failed'][] = ['uid' => $uid ?? '(none)', 'reason' => $e->getMessage()];
			}
		}

		// Roll individual failures up by reason — 40 events failing the same way is
		// one thing to fix, not 40. Individual UIDs stay in $summary['failed'] and
		// go to the error log.
		foreach ($summary['failed'] as $f) {
			$r = $f['reason'];
			$summary['failed_reasons'][$r] = ($summary['failed_reasons'][$r] ?? 0) + 1;
		}
		arsort($summary['failed_reasons']);

		// What just came in is to be seen.
		if ($summary['created'] + $summary['moved'] > 0) {
			Calendar::show((int)$summary['calendar_id']);
		}

		self::_recordRun($subject, $summary);

		return $summary;
	}

	/**
	 * Persist the outcome of one import run: an EventLog row (durable, queryable,
	 * survives the one-shot on-page summary) plus error-log lines carrying the
	 * per-event detail that is too bulky for the log row.
	 *
	 * Never allowed to break an import that otherwise succeeded.
	 */
	private static function _recordRun(CalendarSubject $subject, array $summary): void {
		$failed_count = count($summary['failed']);
		$unaccounted  = $summary['read']
			- $summary['created'] - $summary['moved'] - $summary['skipped_duplicate'] - $failed_count - $summary['capped'];

		$parts = [
			'read ' . $summary['read'],
			'created ' . $summary['created'],
			'duplicates ' . $summary['skipped_duplicate'],
			'failed ' . $failed_count,
		];
		if ($summary['moved'] > 0)              { $parts[] = 'moved ' . $summary['moved']; }
		// The calendar by its id: its name is the member's own words.
		if ($summary['calendar_id'] !== null)   { $parts[] = 'into calendar ' . $summary['calendar_id']; }
		if ($summary['imported_as_single'] > 0) { $parts[] = 'advanced-repeat-as-single ' . $summary['imported_as_single']; }
		if ($summary['capped'] > 0)             { $parts[] = 'over cap ' . $summary['capped']; }
		if ($unaccounted != 0)                  { $parts[] = 'unaccounted ' . $unaccounted; }

		$note = 'subject ' . $subject->getKey() . ': ' . implode(', ', $parts) . '.';
		foreach ($summary['failed_reasons'] as $reason => $count) {
			$note .= "\n  x{$count}: {$reason}";
		}
		foreach (array_unique($summary['warnings']) as $w) {
			$note .= "\n  warning: {$w}";
		}

		$success = ($failed_count === 0 && $summary['capped'] === 0 && $unaccounted == 0);

		// Error log: summary line always, then per-event detail, bounded so a
		// pathological file cannot flood the log.
		error_log('calendar_ics_import: ' . str_replace("\n  ", ' | ', $note));
		$shown = 0;
		foreach ($summary['failed'] as $f) {
			if ($shown++ >= 100) {
				error_log('calendar_ics_import: ... and ' . ($failed_count - 100) . ' further failed event(s) not listed.');
				break;
			}
			error_log('calendar_ics_import: failed UID ' . $f['uid'] . ' — ' . $f['reason']);
		}

		try {
			$log = new EventLog(NULL);
			$log->set('evl_event',       'calendar_ics_import');
			$log->set('evl_was_success', $success);
			$log->set('evl_note',        $note);
			if ($subject->type === CalendarSubject::TYPE_USER) {
				$log->set('evl_usr_user_id', $subject->id);
			}
			// The audit row no person asked for; the member's own import above
			// is what they did.
			SystemBase::server_initiated_write(function () use ($log) { $log->save(); });
		} catch (Throwable $e) {
			// The import itself succeeded; losing its audit row must not fail it.
			error_log('calendar_ics_import: could not write the run record — ' . $e->getMessage());
		}
	}

	/**
	 * Build an unsaved CalendarEntry from a parsed VEVENT, or null on failure
	 * (recording the reason into $summary['failed']).
	 */
	private static function _buildEntry($ev, CalendarSubject $subject, $tz, array &$summary, $skip_recurrence) {
		$props = $ev['props'];
		$uid   = isset($props['UID']) ? $props['UID']['value'] : '(none)';

		if (!isset($props['DTSTART'])) {
			$summary['failed'][] = ['uid' => $uid, 'reason' => 'Event has no start time (DTSTART).'];
			return null;
		}
		$map = self::_mapTimes($props, $tz);
		if ($map === null) {
			$summary['failed'][] = ['uid' => $uid, 'reason' => 'Could not read the event start/end time.'];
			return null;
		}
		// Times are compared as text: an entry that ends in the year 10000 would be on no day.
		if (strlen($map['end_utc']) > 19) {
			$summary['failed'][] = ['uid' => $uid, 'reason' => 'The event ends after the year 9999.'];
			return null;
		}
		if (!empty($map['warning'])) { $summary['warnings'][] = $map['warning']; }

		$entry = new CalendarEntry(NULL);
		$entry->set('cal_subject_type', $subject->type);
		$entry->set('cal_subject_id',   $subject->id);
		$entry->set('cal_type',         'personal');
		$entry->set('cal_visibility',   'details');

		$title = isset($props['SUMMARY']) ? trim($props['SUMMARY']['value']) : '';
		if ($title === '') { $title = '(no title)'; }
		$entry->set('cal_title', mb_substr($title, 0, 255));

		$entry->set('cal_all_day',        $map['all_day']);
		$entry->set('cal_start_utc',      $map['start_utc']);
		$entry->set('cal_end_utc',        $map['end_utc']);
		$entry->set('cal_start_local',    $map['start_local']);
		$entry->set('cal_end_local',      $map['end_local']);
		$entry->set('cal_timezone',       $map['timezone']);
		$entry->set('cal_tzdata_version', '2026a');

		// TRANSP: OPAQUE (or absent) blocks availability; TRANSPARENT does not.
		$transp = isset($props['TRANSP']) ? strtoupper(trim($props['TRANSP']['value'])) : 'OPAQUE';
		$entry->set('cal_blocks_availability', $transp !== 'TRANSPARENT');

		// STATUS: what the calendar it came from says (absent = confirmed).
		$status = isset($props['STATUS']) ? strtoupper(trim($props['STATUS']['value'])) : '';
		$entry->set('cal_status', $status === 'TENTATIVE' ? 'tentative' : ($status === 'CANCELLED' ? 'cancelled' : 'confirmed'));

		// Details: LOCATION, DESCRIPTION (as plain-text notes), URL. A URL that
		// is not http(s) is dropped and reported rather than refusing the event.
		$link = isset($props['URL']) ? trim((string)$props['URL']['value']) : '';
		try {
			$link = CalendarEntry::normalize_link($link);
		} catch (CalendarEntryException $e) {
			$summary['warnings'][] = 'A link on an event was not a web address and was left out.';
			$link = null;
		}
		$entry->set_detail_fields(
			isset($props['LOCATION'])    ? (string)$props['LOCATION']['value']    : null,
			$link,
			isset($props['DESCRIPTION']) ? (string)$props['DESCRIPTION']['value'] : null
		);

		if (isset($props['UID'])) {
			$entry->set('cal_uid',             self::_storedUid($props['UID']['value']));
			$entry->set('cal_source_event_id', self::_storedUid($props['UID']['value']));
		}
		$entry->set('cal_source', 'ical_import');

		if (!$skip_recurrence && isset($props['RRULE'])) {
			$raw = $props['RRULE']['value'];
			$entry->set('cal_rrule_raw', $raw); // always preserved
			$native = self::translateRecurrence(self::parseRrule($raw), $map['start_local'], $map['timezone']);
			if ($native !== null) {
				$entry->set('cal_recurrence_type',          $native['type']);
				$entry->set('cal_recurrence_interval',      $native['interval']);
				$entry->set('cal_recurrence_days_of_week',  $native['days_of_week']);
				$entry->set('cal_recurrence_week_of_month', $native['week_of_month']);
				$entry->set('cal_recurrence_end_date',      $native['end_date']);
			} else {
				// Not natively expressible: kept as a single entry, raw rule retained.
				$summary['imported_as_single']++;
			}
		}

		return $entry;
	}

	/**
	 * Resolve DTSTART / DTEND / DURATION to UTC instants and local wall-clock.
	 * @return array|null ['all_day','start_local','end_local','start_utc','end_utc','timezone','warning']
	 */
	private static function _mapTimes($props, $user_tz) {
		$ds    = $props['DTSTART'];
		$start = self::_parseDt($ds['value']);
		if ($start === null) { return null; }

		$all_day = $start['is_date']
			|| (!empty($ds['params']['VALUE']) && strtoupper($ds['params']['VALUE']) === 'DATE');
		$warning = null;

		if ($all_day) {
			$tz_store    = $user_tz;
			$start_local = $start['date'] . ' 00:00:00';
			$start_utc   = LibraryFunctions::convert_time($start_local, $user_tz, 'UTC', 'Y-m-d H:i:s');
		} elseif ($start['is_utc']) {
			$tz_store    = $user_tz;
			$start_utc   = $start['date'] . ' ' . $start['time'];
			$start_local = LibraryFunctions::convert_time($start_utc, 'UTC', $user_tz, 'Y-m-d H:i:s');
		} else {
			list($tz_store, $warning) = self::_resolveTz($ds, $user_tz);
			$start_local = $start['date'] . ' ' . $start['time'];
			$start_utc   = LibraryFunctions::convert_time($start_local, $tz_store, 'UTC', 'Y-m-d H:i:s');
		}

		// End time: DTEND, else DURATION, else a sensible default.
		$end_local = null;
		$end_utc   = null;

		if (isset($props['DTEND'])) {
			$de  = $props['DTEND'];
			$end = self::_parseDt($de['value']);
			if ($end !== null) {
				$end_all_day = $end['is_date']
					|| (!empty($de['params']['VALUE']) && strtoupper($de['params']['VALUE']) === 'DATE');
				if ($end_all_day) {
					$end_local = $end['date'] . ' 00:00:00';
					$end_utc   = LibraryFunctions::convert_time($end_local, $user_tz, 'UTC', 'Y-m-d H:i:s');
				} elseif ($end['is_utc']) {
					$end_utc   = $end['date'] . ' ' . $end['time'];
					$end_local = LibraryFunctions::convert_time($end_utc, 'UTC', $tz_store, 'Y-m-d H:i:s');
				} else {
					list($etz) = self::_resolveTz($de, $user_tz);
					$end_local = $end['date'] . ' ' . $end['time'];
					$end_utc   = LibraryFunctions::convert_time($end_local, $etz, 'UTC', 'Y-m-d H:i:s');
				}
			}
		}

		if ($end_utc === null && isset($props['DURATION'])) {
			$secs = self::_durationToSeconds($props['DURATION']['value']);
			if ($secs !== null && $all_day) {
				// Counted in dates: a day is not 86400 seconds where the clocks change.
				$end_local = LibraryFunctions::time_shift($start_local, self::wholeDays($secs) . ' days', 'Y-m-d H:i:s');
				$end_utc   = LibraryFunctions::convert_time($end_local, $user_tz, 'UTC', 'Y-m-d H:i:s');
			} elseif ($secs !== null) {
				$end_utc   = LibraryFunctions::time_shift($start_utc, $secs . ' seconds', 'Y-m-d H:i:s');
				$end_local = LibraryFunctions::convert_time($end_utc, 'UTC', $tz_store, 'Y-m-d H:i:s');
			}
		}

		if ($end_utc === null) {
			if ($all_day) {
				$next      = date('Y-m-d', strtotime($start['date'] . ' +1 day'));
				$end_local = $next . ' 00:00:00';
				$end_utc   = LibraryFunctions::convert_time($end_local, $user_tz, 'UTC', 'Y-m-d H:i:s');
			} else {
				$end_local = $start_local;
				$end_utc   = $start_utc;
			}
		}

		return [
			'all_day'     => $all_day,
			'start_local' => $start_local,
			'end_local'   => $end_local,
			'start_utc'   => $start_utc,
			'end_utc'     => $end_utc,
			'timezone'    => $tz_store,
			'warning'     => $warning,
		];
	}

	/** Resolve a date-time property's timezone (TZID param), falling back to the user's tz. */
	private static function _resolveTz($prop, $user_tz) {
		if (!empty($prop['params']['TZID'])) {
			$tzid = $prop['params']['TZID'];
			$zone = LibraryFunctions::time_zone_name($tzid);   // Outlook's names and old ones included
			if ($zone !== '') { return [$zone, null]; }
			return [$user_tz, 'A time zone in the file ("' . $tzid . '") was not recognized; those times were read in your time zone (' . $user_tz . ').'];
		}
		return [$user_tz, null]; // floating time
	}

	/** Parse an iCal DATE or DATE-TIME value (basic format). */
	private static function _parseDt($value) {
		$value  = trim($value);
		$is_utc = false;
		if ($value !== '' && substr($value, -1) === 'Z') {
			$is_utc = true;
			$value  = substr($value, 0, -1);
		}
		if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
			return ['date' => "$m[1]-$m[2]-$m[3]", 'time' => '00:00:00', 'is_utc' => $is_utc, 'is_date' => true];
		}
		if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})$/', $value, $m)) {
			return ['date' => "$m[1]-$m[2]-$m[3]", 'time' => "$m[4]:$m[5]:$m[6]", 'is_utc' => $is_utc, 'is_date' => false];
		}
		return null;
	}

	/** ISO 8601 duration → seconds (signed), or null if unparseable. */
	private static function _durationToSeconds($d) {
		if (!preg_match('/^([+-]?)P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', trim($d), $m)) {
			return null;
		}
		$sign = ($m[1] === '-') ? -1 : 1;
		$secs = ((int)($m[2] ?? 0) * 7 + (int)($m[3] ?? 0)) * 86400
		      + (int)($m[4] ?? 0) * 3600
		      + (int)($m[5] ?? 0) * 60
		      + (int)($m[6] ?? 0);
		return $sign * $secs;
	}

	/** How many days an all-day event of this length is on: rounded up, at least one. */
	public static function wholeDays(int $seconds): int {
		return max(1, (int)ceil($seconds / 86400));
	}

	/** Parse an RRULE value string into an uppercase-keyed assoc. */
	public static function parseRrule($val) {
		$out = [];
		foreach (explode(';', $val) as $pair) {
			if ($pair === '') { continue; }
			$eq = strpos($pair, '=');
			if ($eq === false) { continue; }
			$out[strtoupper(substr($pair, 0, $eq))] = substr($pair, $eq + 1);
		}
		return $out;
	}

	/** How an import went, in one line for the member. $summary is import()'s. */
	public static function resultLine(array $summary): string {
		$line = 'Imported ' . (int)$summary['created'] . ((int)$summary['created'] === 1 ? ' entry' : ' entries')
			. ($summary['calendar_id'] !== null ? ' into ' . $summary['calendar_name'] : '') . '.';
		if (!empty($summary['moved']))             { $line .= ' ' . (int)$summary['moved'] . ' moved there.'; }
		if (!empty($summary['skipped_duplicate'])) { $line .= ' ' . (int)$summary['skipped_duplicate'] . (empty($summary['move']) ? ' already on your calendars.' : ' already there.'); }
		return $line;
	}

	/** An event's id as an entry holds it: the column takes 255 characters. */
	private static function _storedUid(string $uid): string {
		return mb_substr($uid, 0, 255);
	}

	/**
	 * What is on a subject's calendars already.
	 *
	 *   uids       every id an event of the file is recognised by: what an import
	 *              stored, and the cal-{id}@{site} an entry of this calendar is
	 *              downloaded with (IcsExporter), so a downloaded file uploaded
	 *              again adds nothing
	 *   events     id => the entry that IS that event: the one whose own
	 *              cal-{id} it is, else the oldest imported entry with that id that
	 *              is no occurrence of a series (an import saves an event before its
	 *              edited occurrences)
	 *   on         entry id => the calendar it names
	 *   parts      entry id => the occurrences of it that were edited on their own
	 *   same_uid   uid => the entries with it that are no occurrence of a series
	 *   uid_of     entry id => its uid, '' for none
	 *   calendars  the owner's calendars (Calendar::liveFor())
	 */
	private static function _existing(CalendarSubject $subject): array {
		$found = ['uids' => [], 'events' => [], 'on' => [], 'parts' => [], 'same_uid' => [], 'uid_of' => [], 'calendars' => Calendar::liveFor($subject)];
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT cal_entry_id, cal_cln_calendar_id, cal_parent_entry_id, cal_uid, cal_source, cal_source_event_id
			 FROM cal_entries WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL ORDER BY cal_entry_id');
		$q->execute([$subject->type, $subject->id]);
		$own = [];
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$id = (int)$row['cal_entry_id'];
			$parent = (int)$row['cal_parent_entry_id'];
			$found['on'][$id] = $row['cal_cln_calendar_id'];
			$found['uid_of'][$id] = (string)$row['cal_uid'];
			if ($parent) {
				$found['parts'][$parent][] = $id;
			} elseif ($found['uid_of'][$id] !== '') {
				$found['same_uid'][$found['uid_of'][$id]][] = $id;
			}
			$own[IcsHelper::uid('cal', $id)] = $id;
			$imported = (string)$row['cal_source_event_id'];
			if ($row['cal_source'] === 'ical_import' && $imported !== '') {
				$found['uids'][$imported] = true;
				if (!$parent && !isset($found['events'][$imported])) {
					$found['events'][$imported] = $id;
				}
			}
		}
		$found['events'] = $own + $found['events'];
		$found['uids'] += array_fill_keys(array_keys($own), true);
		return $found;
	}

	/**
	 * Move an event of the file that is here already onto the import's calendar,
	 * with its occurrences that were edited on their own. One the member had put on
	 * another calendar than the event's stays there. All in one update: a move that
	 * stopped half-way would leave occurrences that look put elsewhere, for good.
	 *
	 * @return bool false when there is nothing to move: it is on that calendar, or
	 *              what carries the id is an occurrence of a series split since
	 */
	private static function _moveEvent(array &$existing, string $uid, CalendarSubject $subject, $into, callable $target): bool {
		$id = $existing['events'][self::_storedUid($uid)] ?? null;
		if ($id === null) {
			return false;
		}
		$on = function (int $entry_id) use (&$existing): int {
			$calendar = Calendar::onWhich($existing['on'][$entry_id], $existing['calendars']);
			return $calendar ? (int)$calendar->key : 0;
		};
		$from = $on($id);
		if ($into instanceof Calendar && $from === (int)$into->key) {
			return false;
		}
		// The occurrences of a repeat this calendar cannot express have no parent,
		// only the event's uid. They go along with the event itself, which is the
		// first with that uid: one of them, or an edited occurrence of a series, that
		// is moved on its own takes none. Most entries have no uid, and take none.
		$same = $existing['same_uid'][$existing['uid_of'][$id]] ?? [];
		$parts = array_merge($existing['parts'][$id] ?? [], ($same[0] ?? null) === $id ? $same : []);
		$ids = [$id];
		foreach (array_unique($parts) as $part) {
			if ($part !== $id && $on($part) === $from) {
				$ids[] = $part;
			}
		}
		$to = $target();
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE cal_entries SET cal_cln_calendar_id = ?, cal_update_time = now()
			 WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL
			   AND cal_entry_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
		$q->execute(array_merge([$to, $subject->type, $subject->id], $ids));
		if (!isset($existing['calendars'][$to])) {
			$existing['calendars'] = Calendar::liveFor($subject);   // it was made just now
		}
		foreach ($ids as $moved) {
			$existing['on'][$moved] = $to;
		}
		return true;
	}

	/** Create exception rows for a recurring parent's EXDATE values. */
	private static function _applyExdates(CalendarEntry $entry, $exdates) {
		foreach ($exdates as $ex) {
			foreach (explode(',', $ex['value']) as $v) {
				$dt = self::_parseDt(trim($v));
				if ($dt === null) { continue; }
				$exc = new CalEntryException(NULL);
				$exc->set('cex_cal_entry_id',   $entry->key);
				$exc->set('cex_exception_date', self::_localDate($dt, $entry->get('cal_timezone') ?: 'UTC'));
				$exc->save();
			}
		}
	}
}
