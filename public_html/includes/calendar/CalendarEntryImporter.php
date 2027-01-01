<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));

/**
 * Owner-fixed, provenance-deduped writer for AI-originated personal calendar
 * entries (specs/joinery_ai_calendar_ai_surface.md). The ONLY path an
 * AI-originated entry takes, in every mode: the agent-mode
 * `create_calendar_entry` action and the `EmailScheduleJob` pipeline job both
 * call `upsert()` rather than touching `CalendarEntry` directly.
 *
 * `CalendarEntry::authenticate_write()` allows any permission->=5 caller to
 * write any subject's entry (recipes are typically admin-configured), so
 * trusting model output with a raw write would let a prompt-injected email
 * or a compromised recipe aim at another user's calendar. This class is the
 * one place the subject is fixed by the CALLER's code — never by anything
 * the model produced — for every consumer.
 *
 * @version 1.3 - last_day: an all-day entry over several days; a time the calendar cannot hold is refused (isTime())
 * @version 1.2 - a time zone by an old name is taken (LibraryFunctions::time_zone_name())
 * @version 1.1
 * @changelog 1.1 - location, link, notes (specs/calendar_entry_details.md)
 */
class CalendarEntryImporter {

    /**
     * @param int    $owner_user_id subject; fixed by the CALLER's code, never model output
     * @param array  $fields  title, start_local, end_local (a timed entry's),
     *                        last_day (an all-day entry's, lastDay()), timezone,
     *                        all_day (bool), source, source_ref (nullable),
     *                        location, link, notes (all optional; a missing
     *                        key leaves an existing entry's value alone)
     * @return CalendarEntry the saved entry
     * @throws InvalidArgumentException on invalid timezone, unparseable
     *         times, end <= start, a last day that is no date or before the
     *         start, empty title, or a link that is not http(s)
     */
    public static function upsert(int $owner_user_id, array $fields): CalendarEntry {
        $title    = trim((string)($fields['title'] ?? ''));
        $tz       = (string)($fields['timezone'] ?? '');
        $all_day  = !empty($fields['all_day']);
        $start_local = (string)($fields['start_local'] ?? '');
        $end_local   = $fields['end_local'] ?? null;
        $source      = $fields['source'] ?? null;
        $source_ref  = $fields['source_ref'] ?? null;

        if ($title === '') {
            throw new InvalidArgumentException('title is required.');
        }
        $title = mb_substr($title, 0, 255);

        $named = $tz;
        $tz = LibraryFunctions::time_zone_name($named);
        if ($tz === '') {
            throw new InvalidArgumentException("timezone ('$named') is not a recognized IANA timezone.");
        }

        if (!self::isTime($start_local)) {
            throw new InvalidArgumentException('start_local must be ' . self::TIME_RULE . '.');
        }

        if ($all_day) {
            // Bounds derive from the dates exactly as the calendar editor does
            // (logic/calendar_logic.php save path) — end_local is ignored entirely.
            $last        = self::lastDay($start_local, $fields['last_day'] ?? null);
            $start_local = substr($start_local, 0, 10) . ' 00:00:00';
            $end_local   = LibraryFunctions::time_shift($last . ' 00:00:00', '1 day', 'Y-m-d H:i:s');
        } else {
            if ($end_local === null || !self::isTime((string)$end_local)) {
                throw new InvalidArgumentException('end_local is required when all_day is false, and must be ' . self::TIME_RULE . '.');
            }
            $end_local = (string)$end_local;
            if ($end_local <= $start_local) {
                throw new InvalidArgumentException('end_local must be after start_local.');
            }
        }

        $start_utc = LibraryFunctions::convert_time($start_local, $tz, 'UTC', 'Y-m-d H:i:s');
        $end_utc   = LibraryFunctions::convert_time($end_local,   $tz, 'UTC', 'Y-m-d H:i:s');

        $entry = null;
        if ($source_ref !== null) {
            $existing = new MultiCalendarEntry([
                'subject_type' => CalendarSubject::TYPE_USER,
                'subject_id'   => $owner_user_id,
                'deleted'      => false,
                'source'       => (string)$source,
                'source_ref'   => (string)$source_ref,
            ]);
            $existing->load();
            if (count($existing)) {
                $entry = $existing->get(0);
            }
        }

        if ($entry === null) {
            $entry = new CalendarEntry(NULL);
            $entry->set('cal_subject_type', CalendarSubject::TYPE_USER);
            $entry->set('cal_subject_id',   $owner_user_id);
            $entry->set('cal_type',         'personal');
            $entry->set('cal_source',            $source !== null ? (string)$source : null);
            $entry->set('cal_source_event_id',   $source_ref !== null ? (string)$source_ref : null);
        }

        $entry->set('cal_status', 'tentative');
        $entry->set_core_fields($title, $all_day, true, $start_local, $end_local, $start_utc, $end_utc, $tz);
        try {
            $entry->set_detail_fields(
                array_key_exists('location', $fields) ? $fields['location'] : $entry->get('cal_location'),
                array_key_exists('link',     $fields) ? $fields['link']     : $entry->get('cal_link'),
                array_key_exists('notes',    $fields) ? $fields['notes']    : $entry->get('cal_notes')
            );
        } catch (CalendarEntryException $e) {
            throw new InvalidArgumentException('link: ' . $e->getMessage());
        }

        $entry->prepare();
        $entry->save();

        return $entry;
    }

    /** What start_local and end_local have to be, for the sentence that refuses one. */
    const TIME_RULE = 'a real time in Y-m-d H:i:s format, in the years 1000 to 9998';

    /** Is this a wall-clock time an entry can start or end at? Month 13 is not. */
    public static function isTime(string $local): bool {
        return CalendarEntry::isDay(substr($local, 0, 10))
            && preg_match('/^ (([01]\d|2[0-3]):[0-5]\d:[0-5]\d|24:00:00)$/D', substr($local, 10));
    }

    /**
     * The last day (Y-m-d) of an all-day entry that starts at $start_local, from
     * the last_day a model gave: none (null or empty) is the day it starts.
     *
     * A field of its own, not end_local: the end of an all-day event in an .ics
     * file, and in cal_end_local, is the day after its last, and a model copies
     * what it reads.
     *
     * @throws InvalidArgumentException when it is no date, or before the start
     */
    public static function lastDay(string $start_local, $last_day): string {
        $first = substr($start_local, 0, 10);
        $last  = is_scalar($last_day) ? trim((string)$last_day) : '';
        if ($last === '') {
            return $first;
        }
        if (!CalendarEntry::isDay($last)) {
            throw new InvalidArgumentException('last_day must be a date in Y-m-d format, in the years 1000 to 9998.');
        }
        if ($last < $first) {
            throw new InvalidArgumentException('last_day must not be before the day of start_local.');
        }
        return $last;
    }

}
