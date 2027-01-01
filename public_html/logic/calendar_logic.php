<?php

/**
 * Personal calendar logic: authoring native entries (cal_entries) for the logged-in
 * owner. Handles non-recurring and recurring entries (with edit-scope choices).
 */
function calendar_logic(array $input): LogicResult {

    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
    require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
    require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
    require_once(PathHelper::getIncludePath('data/entries_class.php'));
    require_once(PathHelper::getIncludePath('data/entry_exceptions_class.php'));

    $session = SessionControl::get_instance();
    $session->check_permission(0);
    $session->set_return();

    $user_id = $session->get_user_id();
    $subject = CalendarSubject::user($user_id);
    $tz      = $session->get_timezone();

    $page_vars = [
        'session'         => $session,
        'subject'         => $subject,
        'timezone'        => $tz,
        'errors'          => [],
        'entry'           => new CalendarEntry(NULL),
        'is_occurrence'   => false,
        'parent_entry'    => null,
        'occurrence_date' => null,
    ];


    // -------------------------------------------------------------------------
    // DELETE (scope-aware)
    // -------------------------------------------------------------------------
    if (isset($_POST['delete_entry'])) {
        $eid   = LibraryFunctions::fetch_variable_local($input, 'entry_id', NULL, 'required', 'Entry id required.', 'safemode', 'int');
        $scope = LibraryFunctions::fetch_variable_local($input, 'scope', 'all', '', '', 'safemode', NULL);
        $odate = LibraryFunctions::fetch_variable_local($input, 'occurrence_date', '', '', '', 'safemode', NULL);

        $entry = new CalendarEntry($eid, true);
        if ($entry->key) {
            $entry->assert_can_write($session);
            if ($entry->is_recurring_parent()) {
                _calendar_delete_recurring($entry, $scope, $odate);
            } else {
                $entry->soft_delete();
            }
        }
        return LogicResult::redirect('/profile/calendar?deleted=1' . _calendar_month_param($odate ?: $entry->get_local('cal_start_utc', 'Y-m-d')));
    }

    // -------------------------------------------------------------------------
    // IMPORT (.ics upload)
    // -------------------------------------------------------------------------
    if (isset($_POST['import_entries'])) {
        $session->save_session_item('calendar_import_summary',
            IcsImporter::importUpload($_FILES['ics_file'] ?? null, $input, $subject, $tz));
        return LogicResult::redirect('/profile/calendar?imported=1');
    }

    // -------------------------------------------------------------------------
    // SAVE (create / update, scope-aware)
    // -------------------------------------------------------------------------
    if (isset($_POST['save_entry'])) {
        $date = LibraryFunctions::fetch_variable_local($input, 'entry_date', '', 'required', 'A date is required.', 'safemode', NULL);

        // Recurrence fields — read from the declarative FormWriter inputs.
        // The "Repeats" checkbox gates everything.
        $recurrence = null;
        if (!empty($input['entry_repeats'])) {
            $by_week = LibraryFunctions::fetch_variable_local($input, 'rec_monthly_mode', 'day', '', '', 'safemode', NULL) === 'week';
            $recurrence = [
                'type'          => LibraryFunctions::fetch_variable_local($input, 'rec_frequency', '', '', '', 'safemode', NULL),
                'interval'      => LibraryFunctions::fetch_variable_local($input, 'rec_interval', 1, '', '', 'safemode', NULL),
                // rec_days[] is an array of weekday digits (0=Sun…6=Sat).
                'days'          => (isset($input['rec_days']) && is_array($input['rec_days'])) ? $input['rec_days'] : [],
                'week_of_month' => $by_week ? (int)LibraryFunctions::fetch_variable_local($input, 'rec_week', 1, '', '', 'safemode', NULL) : null,
                'weekday'       => $by_week ? LibraryFunctions::fetch_variable_local($input, 'rec_dow', '', '', '', 'safemode', NULL) : null,
                'ends'          => LibraryFunctions::fetch_variable_local($input, 'rec_ends', 'never', '', '', 'safemode', NULL),
                'end_date'      => LibraryFunctions::fetch_variable_local($input, 'rec_end_date', '', '', '', 'safemode', NULL),
                'count'         => LibraryFunctions::fetch_variable_local($input, 'rec_count', 0, '', '', 'safemode', NULL),
            ];
        }

        // The full form always sends the reminder and all three details.
        $saved = _calendar_save_entry($subject, $session, $tz, [
            'entry_id'        => LibraryFunctions::fetch_variable_local($input, 'entry_id', NULL, '', '', 'safemode', 'int'),
            'date'            => $date,
            'end_date'        => isset($input['entry_end_date']) ? LibraryFunctions::fetch_variable_local($input, 'entry_end_date', '', '', '', 'safemode', NULL) : null,
            'title'           => LibraryFunctions::fetch_variable_local($input, 'entry_title', '', '', '', 'safemode', NULL),
            'all_day'         => !empty($input['entry_all_day']),
            'blocks'          => !empty($input['entry_blocks']),
            'start_time'      => LibraryFunctions::fetch_variable_local($input, 'entry_start', '', '', '', 'safemode', NULL),
            'end_time'        => LibraryFunctions::fetch_variable_local($input, 'entry_end',   '', '', '', 'safemode', NULL),
            'timezone'        => LibraryFunctions::fetch_variable_local($input, 'entry_timezone', '', '', '', 'safemode', NULL),
            'scope'           => LibraryFunctions::fetch_variable_local($input, 'scope', '', '', '', 'safemode', NULL),
            'occurrence_date' => LibraryFunctions::fetch_variable_local($input, 'occurrence_date', '', '', '', 'safemode', NULL),
            // '' = use my default (stored NULL); 0 = no reminder; else minutes before start.
            'reminder'        => _calendar_parse_reminder(LibraryFunctions::fetch_variable_local($input, 'entry_reminder', '', '', '', 'safemode', NULL)),
            'details'         => [
                'location' => (string)LibraryFunctions::fetch_variable_local($input, 'entry_location', '', '', '', 'safemode', NULL),
                'link'     => (string)LibraryFunctions::fetch_variable_local($input, 'entry_link',     '', '', '', 'safemode', NULL),
                'notes'    => (string)($input['entry_notes'] ?? ''),
            ],
            'calendar_id'     => LibraryFunctions::fetch_variable_local($input, 'entry_calendar', '', '', '', 'safemode', NULL),
            'recurrence'      => $recurrence,
        ]);

        if (!$saved['errors']) {
            return LogicResult::redirect('/profile/calendar?saved=1' . _calendar_month_param($date));
        }
        // The form comes back with what was typed. A refused zone falls back
        // to the profile zone, so the picker shows a real choice.
        $tz = $saved['timezone'];
        $page_vars['entry_timezone'] = $tz;
        $page_vars['errors'] = $saved['locked']
            ? ['Unlock your vault to edit this entry, then save again.']
            : $saved['errors'];
    }

    // -------------------------------------------------------------------------
    // LOAD for editing
    // -------------------------------------------------------------------------
    $parent_id    = LibraryFunctions::fetch_variable_local($input, 'parent_id',      NULL, '', '', 'safemode', 'int');
    $occ_date     = LibraryFunctions::fetch_variable_local($input, 'occurrence_date', '',   '', '', 'safemode', NULL);
    $edit_id      = LibraryFunctions::fetch_variable_local($input, 'entry_id',        NULL, '', '', 'safemode', 'int');
    $edit_entry   = LibraryFunctions::fetch_variable_local($input, 'edit_entry',      NULL, '', '', 'safemode', 'int');

    // A failed occurrence save posts entry_id + occurrence_date; it re-renders
    // as the same occurrence edit, not as an edit of the whole series.
    if (!$parent_id && $edit_id && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occ_date)) {
        $parent_id = $edit_id;
    }

    if ($parent_id && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occ_date)) {
        // Virtual occurrence: /profile/calendar/entry/{parent_id}/occurrence/{date}
        $parent = new CalendarEntry($parent_id, true);
        if ($parent->key) {
            $parent->assert_can_read($session);
            if ($parent->is_recurring_parent() && $parent->date_matches_pattern($occ_date)) {
                $page_vars['parent_entry']     = $parent;
                $page_vars['occurrence_date']  = $occ_date;
                $page_vars['is_occurrence']    = true;
                $page_vars['entry']            = $parent; // pre-fill form from parent values
            }
        }
    } elseif ($edit_id) {
        // Standalone entry via /profile/calendar/entry/{entry_id}
        $entry = new CalendarEntry($edit_id, true);
        if ($entry->key) {
            $entry->assert_can_read($session);
            $page_vars['entry'] = $entry;
        }
    } elseif ($edit_entry) {
        // Existing ?edit_entry=ID query-string path
        $entry = new CalendarEntry($edit_entry, true);
        if ($entry->key) {
            $entry->assert_can_read($session);
            $page_vars['entry'] = $entry;
        }
    }

    // The list of calendars beside the grid, and the choices the entry form
    // offers: its owner's. A page view may be what makes the first calendar.
    $page_vars['calendar_list'] = CalendarList::forSubject($subject);
    $entry_owner = $page_vars['entry']->key ? $page_vars['entry']->subject() : $subject;
    $page_vars['entry_calendars'] = CalendarList::options($entry_owner);
    $entry_calendar = Calendar::onWhich($page_vars['entry']->get('cal_cln_calendar_id'), Calendar::liveFor($entry_owner));
    $page_vars['entry_calendar'] = $entry_calendar ? (int)$entry_calendar->key : null;

    $page_vars['saved']   = !empty($input['saved']);
    $page_vars['deleted'] = !empty($input['deleted']);

    // An entry opened for editing on a Private calendar with the window
    // closed: the form cannot show its content, so the page offers the
    // unlock instead (docs/calendar.md § Protection level).
    $page_vars['entry_locked'] = $page_vars['entry']->key ? $page_vars['entry']->content()['locked'] : false;

    // The owner's default reminder lead, so the entry form's "Use my default"
    // option can say what it currently means.
    require_once(PathHelper::getIncludePath('data/calendar_preferences_class.php'));
    $pref = CalendarPreference::get_for($user_id);
    $page_vars['reminder_default_minutes'] = (int)$pref->get('cpr_reminder_default_minutes');

    // The calendar's protection level, for the header chip, and the rows a
    // level change has still to converge — a change that stopped part-way
    // (the tab closed) carries on from this page as it does on a chat.
    require_once(PathHelper::getIncludePath('includes/calendar/CalendarLevel.php'));
    $page_vars['protection_level'] = $pref->protection_level();
    $page_vars['level_remaining']  = (new CalendarLevel($user_id))->remaining();

    // Has this subject authored (or imported) anything of its own yet? Drives the
    // first-run import prompt, which retires permanently on the first entry.
    // Counted account-wide rather than per visible month, so paging to an empty
    // month does not bring the prompt back.
    $own_entries = new MultiCalendarEntry([
        'subject_type' => $subject->type,
        'subject_id'   => $subject->id,
        'deleted'      => false,
    ]);
    $page_vars['has_own_entries'] = ($own_entries->count_all() > 0);

    // Import summary flash (set by the import branch before its redirect).
    $page_vars['import_summary'] = null;
    if (!empty($input['imported'])) {
        $sum = $session->get_saved_item('calendar_import_summary');
        $page_vars['import_summary'] = (is_array($sum) && !empty($sum)) ? $sum : null;
        $session->save_session_item('calendar_import_summary', array()); // clear
    }

    return LogicResult::render($page_vars);
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** `&m=Y-m-d` so the grid reopens on the month the reader was working in. */
function _calendar_month_param($date): string {
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date) ? '&m=' . $date : '';
}

/**
 * Save a native calendar entry: the one path the calendar form and the
 * calendar_entry_save action both take. Each caller maps its own field names
 * onto $in and words its own answer; every check and every write is here.
 *
 * $in:
 *   entry_id         int|null — update when set, create otherwise
 *   date             Y-m-d
 *   end_date         Y-m-d, the day it ends on: the date of the end time, or the
 *                    last day when all_day. null or absent = the length in days
 *                    stays as stored (a new entry ends the day it starts)
 *   title            string
 *   all_day, blocks  bool
 *   start_time, end_time  'HH:MM' or 'HH:MM:SS' (ignored when all_day)
 *   timezone         zone name the wall-clock values are in; '' = $default_tz
 *   scope            'this' | 'future' | 'all' — occurrence edits only; '' = 'this'
 *   occurrence_date  Y-m-d — set when editing one occurrence (entry_id is the parent)
 *   reminder         false = leave as stored; null = use my default; int = minutes
 *   details          any of location, link, notes — only the keys present are written
 *   calendar_id      which of the owner's calendars; '' or absent = the default
 *                    for a new entry, no change for an old one
 *   recurrence       null, or type (daily|weekly|monthly|yearly), interval,
 *                    days (weekly: list of 0-6), week_of_month + weekday
 *                    (monthly by weekday; week_of_month null = by day of month),
 *                    ends (never|date|count), end_date, count
 *
 * Returns errors (empty when saved), locked (the entry is sealed and the
 * owner's window is closed), entry_id, and timezone (the zone used; $default_tz
 * when the one sent was refused).
 */
function _calendar_save_entry(CalendarSubject $subject, $session, string $default_tz, array $in): array {
    $out = ['errors' => [], 'locked' => false, 'entry_id' => null, 'timezone' => $default_tz];

    $eid     = (int)($in['entry_id'] ?? 0);
    $date    = trim((string)($in['date'] ?? ''));
    $end_date = isset($in['end_date']) ? trim((string)$in['end_date']) : null;
    $title   = trim((string)($in['title'] ?? ''));
    $all_day = !empty($in['all_day']);
    $blocks  = !empty($in['blocks']);
    $scope   = (string)($in['scope'] ?? '');
    $odate   = trim((string)($in['occurrence_date'] ?? ''));
    $reminder = array_key_exists('reminder', $in) ? $in['reminder'] : false;
    $details  = (isset($in['details']) && is_array($in['details'])) ? $in['details'] : [];

    // The zone the wall-clock times are in. An unknown name is an error, never
    // a silent fallback that would store the times in the wrong zone. Known
    // means a name in this server's zone data; an offset (+05:00) is not one.
    $tz = trim((string)($in['timezone'] ?? ''));
    if ($tz === '') {
        $tz = $default_tz;
    } else {
        // Matched whatever its letter case or age; stored by its current name.
        $known = LibraryFunctions::time_zone_name($tz);
        if ($known === '') {
            $out['errors'][] = 'Unknown time zone.';
        }
        $tz = $known !== '' ? $known : $default_tz;
    }
    $out['timezone'] = $tz;

    if (array_key_exists('link', $details)) {
        try {
            CalendarEntry::normalize_link((string)$details['link']);
        } catch (CalendarEntryException $e) {
            $out['errors'][] = $e->getMessage();
        }
    }

    $date_ok = CalendarEntry::isDay($date);
    if (!$date_ok) {
        $out['errors'][] = 'Enter a valid date, in the years 1000 to 9998.';
    }
    $bad_end = 'Enter a valid end date, in the years 1000 to 9998.';
    if ($end_date !== null && !CalendarEntry::isDay($end_date)) {
        $out['errors'][] = $bad_end;
    } elseif ($end_date !== null && $date_ok && $end_date < $date) {
        $out['errors'][] = 'The end date is before the start date.';
    }
    if ($out['errors']) {
        return $out;
    }

    // The stored entry comes first: an edit that names no end date keeps its
    // length in days, and an edit of a whole series starts from the day the series started.
    try {
        $entry = $eid ? new CalendarEntry($eid, true) : new CalendarEntry(NULL);
        if ($eid) {
            if (!$entry->key || $entry->get('cal_delete_time')) {
                $out['errors'][] = 'Entry not found.';
                return $out;
            }
            $entry->assert_can_write($session);
        }
    } catch (SystemAuthenticationError $e) {
        $out['errors'][] = 'Entry not found.';
        return $out;
    }

    // The calendar picked for it, one of the entry's owner. Refused here,
    // before anything is written: an edit of some occurrences has long changed
    // the series by the time the entry itself is saved.
    $owner       = $eid ? $entry->subject() : $subject;
    $calendars   = Calendar::liveFor($owner);
    $picked      = $in['calendar_id'] ?? '';
    $calendar_id = null;
    if ($picked !== '') {
        $calendar_id = is_scalar($picked) ? (int)$picked : 0;
        if (!isset($calendars[$calendar_id])) {
            $out['errors'][] = 'Calendar not found.';
            return $out;
        }
    }

    // An occurrence edit is identified by the occurrence_date, not by the
    // scope (which page script sets and can be absent); with no scope it
    // is the safe 'this occurrence only', never a whole-series rewrite.
    $is_occurrence = $eid && preg_match('/^\d{4}-\d{2}-\d{2}$/', $odate) && $entry->is_recurring_parent();
    if (!$is_occurrence) {
        $scope = '';
    } elseif ($scope === '') {
        $scope = 'this';
    } elseif ($scope !== 'this' && $scope !== 'future') {
        $scope = 'all';
    }

    $rec     = (isset($in['recurrence']) && is_array($in['recurrence'])) ? $in['recurrence'] : null;
    $repeats = $rec && in_array(($rec['type'] ?? ''), ['daily', 'weekly', 'monthly', 'yearly'], true);

    // The days a series moves by: how far the occurrence's date was moved.
    // The whole series moves that far from the day it started; every other
    // save, a series that stops repeating included, starts on the date typed.
    $moved = ($repeats && ($scope === 'future' || $scope === 'all')) ? _calendar_days_between($odate, $date) : 0;
    $first = ($repeats && $scope === 'all')
        ? _calendar_add_days(substr(_calendar_local_span($entry)[0], 0, 10), $moved) : $date;

    // How many days after its first day it ends; null when the caller did not say.
    $days_sent = $end_date !== null ? _calendar_days_between($date, $end_date) : null;

    if ($all_day) {
        $last        = _calendar_add_days($first, $days_sent ?? _calendar_days_kept($entry, true));
        $start_local = $first . ' 00:00:00';
        $end_local   = _calendar_add_days($last, 1) . ' 00:00:00';
    } else {
        $start_t = _calendar_normalize_time($in['start_time'] ?? '');
        $end_t   = _calendar_normalize_time($in['end_time'] ?? '');
        $days    = $days_sent ?? _calendar_days_kept($entry, false, $start_t, $end_t);
        $no_time = $start_t === '' || $end_t === '';
        if ($no_time || ($days === 0 && $end_t <= $start_t)) {
            $out['errors'][] = ($no_time || $days_sent === null)
                ? 'Enter a start and end time (end after start), or mark it all-day.'
                : 'The end has to be after the start. If it runs past midnight, set the end date to the next day.';
            return $out;
        }
        $last        = _calendar_add_days($first, $days);
        $start_local = $first . ' ' . $start_t;
        $end_local   = $last . ' ' . $end_t;
    }
    // A length that was kept can lead past the last day there is.
    if (!CalendarEntry::isDay($last)) {
        $out['errors'][] = $bad_end;
        return $out;
    }
    // RecurrenceRule walks a series from its own length before the days shown,
    // and stops after RANGE_WALK_LIMIT days: one that lasts longer is nowhere on
    // the calendar. One occurrence on its own is saved as a single entry.
    if ($repeats && $scope !== 'this' && $end_local > _calendar_add_days($first, 366) . substr($start_local, 10)) {
        $out['errors'][] = 'A repeating entry can last a year at most.';
        return $out;
    }
    $start_utc = LibraryFunctions::convert_time($start_local, $tz, 'UTC', 'Y-m-d H:i:s');
    $end_utc   = LibraryFunctions::convert_time($end_local,   $tz, 'UTC', 'Y-m-d H:i:s');

    // ── Recurrence ──────────────────────────────────────────────────────────
    $rec_type     = null;
    $rec_interval = 1;
    $rec_days     = null;   // weekly: comma DOW list; monthly-by-weekday: single DOW digit
    $rec_week     = null;   // monthly-by-weekday ordinal (1-4, -1)
    $rec_end_date = null;

    if ($repeats) {
        $rec_type     = $rec['type'];
        $rec_interval = max(1, (int)($rec['interval'] ?? 1));

        if ($rec_type === 'weekly') {
            $days = [];
            foreach ((array)($rec['days'] ?? []) as $d) {
                $d = (int)$d;
                if ($d >= 0 && $d <= 6) {
                    $days[] = $d;
                }
            }
            $days = array_values(array_unique($days));
            sort($days);
            $rec_days = $days ? implode(',', $days) : null;
        } elseif ($rec_type === 'monthly' && isset($rec['week_of_month']) && $rec['week_of_month'] !== '') {
            $rec_week = (int)$rec['week_of_month'];
            $weekday  = $rec['weekday'] ?? null;
            if ($weekday !== null && $weekday !== '') {
                $rec_days = (string)max(0, min(6, (int)$weekday));
            }
        }

        // A repeat left as it was moves with the occurrence: a Monday entry
        // moved to Tuesday repeats on Tuesdays. Days picked anew stand.
        if ($moved && $rec_type === 'weekly' && $entry->get('cal_recurrence_type') === 'weekly') {
            $stored = (string)$entry->get('cal_recurrence_days_of_week');
            $stored = $stored === ''
                ? [(int)date('w', strtotime(_calendar_local_span($entry)[0]))]
                : array_map('intval', explode(',', $stored));
            sort($stored);
            if ($rec_days === implode(',', $stored)) {
                $days = array_map(function ($d) use ($moved) { return ((($d + $moved) % 7) + 7) % 7; }, $stored);
                sort($days);
                $rec_days = implode(',', $days);
            }
        }

        // Ends: never / on date / after N occurrences. A count becomes a
        // stored end date: walk the pattern on a throwaway entry carrying the
        // same repeat and start, so the recurrence engine alone decides the dates.
        $ends = (string)($rec['ends'] ?? 'never');
        if ($ends === 'date') {
            $d = (string)($rec['end_date'] ?? '');
            $rec_end_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
            // An end left as it was moves too, or the last occurrence falls off.
            if ($moved && $rec_end_date !== null && $rec_end_date === substr((string)$entry->get('cal_recurrence_end_date'), 0, 10)) {
                $rec_end_date = _calendar_add_days($rec_end_date, $moved);
            }
        } elseif ($ends === 'count' && (int)($rec['count'] ?? 0) >= 1) {
            $probe = _calendar_series_probe($start_local, $rec_type, $rec_interval, $rec_days, $rec_week, null);
            $rec_end_date = $probe->nth_occurrence_date($first, (int)$rec['count']);
        }

        // The date typed has to be one the moved series falls on ("the second
        // Tuesday" does not follow an entry moved to a Wednesday).
        if ($moved && !_calendar_series_probe($start_local, $rec_type, $rec_interval, $rec_days, $rec_week, $rec_end_date)->date_matches_pattern($date)) {
            $out['errors'][] = 'This repeat does not fall on ' . date('F j, Y', strtotime($date)) . '. Change the repeat to match'
                . ($scope === 'all' && $rec_week === null ? ', or save the change for this and future occurrences.' : '.');
            return $out;
        }
    }

    try {
        if ($is_occurrence) {
            $saved = _calendar_save_recurring_scope(
                $entry, $scope, $odate, $moved, $title, $all_day, $blocks,
                $start_local, $end_local, $start_utc, $end_utc, $tz,
                $rec_type, $rec_interval, $rec_days, $rec_week, $rec_end_date,
                $owner, $calendar_id, $calendars, $reminder, $details
            );
            $out['entry_id'] = (int)$entry->key;
            Calendar::show((int)$saved->get('cal_cln_calendar_id'));
            return $out;
        }

        // Create new, or update a standalone entry or a whole recurring parent.
        if (!$eid) {
            $entry->set('cal_subject_type', $subject->type);
            $entry->set('cal_subject_id',   $subject->id);
            $entry->set('cal_type',         'personal');
        }
        _calendar_set_fields($entry, $title, $all_day, $blocks, $start_local, $end_local, $start_utc, $end_utc, $tz);
        _calendar_set_recurrence($entry, $rec_type, $rec_interval, $rec_days, $rec_week, $rec_end_date);
        if ($reminder !== false) {
            $entry->set('cal_reminder_minutes', $reminder);
        }
        _calendar_apply_details($entry, $details);
        $was = Calendar::onWhich($entry->get('cal_cln_calendar_id'), $calendars);
        if ($calendar_id !== null) {
            $entry->set('cal_cln_calendar_id', $calendar_id);
        }
        $entry->save();
        $out['entry_id'] = (int)$entry->key;
        _calendar_replacements_follow($entry, $was, $calendars);
        Calendar::show((int)$entry->get('cal_cln_calendar_id'));
    } catch (SystemAuthenticationError $e) {
        $out['errors'][] = 'Entry not found.';
    } catch (VaultLockedException $e) {
        // Editing a sealed entry's content (a Private calendar) needs the owner's window.
        $out['errors'][] = 'Unlock your vault to edit this entry.';
        $out['locked']   = true;
    }
    return $out;
}

/** 'HH:MM' or 'HH:MM:SS' → 'HH:MM:SS'; anything else → ''. */
function _calendar_normalize_time($raw): string {
    $t = trim((string)$raw);
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
        return $t . ':00';
    }
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $t)) {
        return $t;
    }
    return '';
}

/** Whole days from one Y-m-d to another; negative when $to is the earlier. */
function _calendar_days_between(string $from, string $to): int {
    return (int)round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400);
}

/** Y-m-d, $days later (or earlier, when negative). */
function _calendar_add_days(string $date, int $days): string {
    return date('Y-m-d', strtotime($date . sprintf(' %+d days', $days)));
}

/** A stored entry's wall-clock [start, end], 'Y-m-d H:i:s' in its own zone; $tz is for an old one that has none. */
function _calendar_local_span(CalendarEntry $entry, string $tz = 'UTC'): array {
    $span = [];
    foreach (['start', 'end'] as $which) {
        $local = $entry->get('cal_' . $which . '_local')
            ?: LibraryFunctions::convert_time($entry->get('cal_' . $which . '_utc'), 'UTC', $entry->get('cal_timezone') ?: $tz, 'Y-m-d H:i:s');
        $span[] = substr((string)$local, 0, 19);
    }
    return $span;
}

/**
 * What a form shows of a stored entry: date, start_time, end_date, end_time, in
 * its own zone ($tz for an old one that has none). The end date of an all-day
 * entry is its last day, as in a save.
 */
function _calendar_form_times(CalendarEntry $entry, string $tz): array {
    [$start, $end] = _calendar_local_span($entry, $tz);
    $end_date = substr($end, 0, 10);
    if ($entry->get('cal_all_day') && substr($end, 11) === '00:00:00') {
        $end_date = _calendar_add_days($end_date, -1);
    }
    $date = substr($start, 0, 10);
    return ['date' => $date, 'start_time' => substr($start, 11), 'end_date' => max($date, $end_date), 'end_time' => substr($end, 11)];
}

/**
 * How many days after its first day an entry ends: 0 when it ends the day it
 * starts, 1 for a night shift or a two-day trip. A save that names no end date
 * takes this from the stored entry; a new entry has none.
 *
 * $all_day is what the entry is being saved as. An all-day entry ends at the
 * midnight after its last day, so that midnight is not a day of its own.
 *
 * An entry shorter than a day that runs past midnight ends the next day only
 * while its end time is the earlier of the two: moved to 9:00-10:00, it is an
 * hour long, not twenty-five.
 */
function _calendar_days_kept(CalendarEntry $entry, bool $all_day, string $start_t = '', string $end_t = ''): int {
    if (!$entry->key) {
        return 0;
    }
    [$start, $end] = _calendar_local_span($entry);
    $days = max(0, _calendar_days_between(substr($start, 0, 10), substr($end, 0, 10)));
    if ($all_day || $entry->get('cal_all_day')) {
        return ($days > 0 && substr($end, 11) === '00:00:00') ? $days - 1 : $days;
    }
    if ($days === 1 && substr($end, 11) <= substr($start, 11) && $end_t > $start_t) {
        return 0;
    }
    return $days;
}

/** A throwaway entry carrying a repeat and its start, to ask which dates it falls on. */
function _calendar_series_probe(string $start_local, ?string $type, int $interval, ?string $days, ?int $week, ?string $end_date): CalendarEntry {
    $probe = new CalendarEntry(NULL);
    _calendar_set_recurrence($probe, $type, $interval, $days, $week, $end_date);
    $probe->set('cal_start_local', $start_local);
    return $probe;
}

/**
 * A series that moved by $moved days takes its skipped dates with it, and the
 * occurrences edited on their own go on standing in for the dates they replaced.
 */
function _calendar_move_exceptions(CalendarEntry $series, int $moved): void {
    // One date per series may be held once: the end the series moves toward goes first.
    $order = ['cex_exception_date' => $moved > 0 ? 'DESC' : 'ASC'];
    foreach (new MultiCalEntryException(['cal_entry_id' => $series->key], $order) as $exc) {
        $exc->set('cex_exception_date', _calendar_add_days(substr($exc->get('cex_exception_date'), 0, 10), $moved));
        $exc->save();
    }
    foreach (new MultiCalendarEntry(['cal_parent_entry_id' => $series->key]) as $replacement) {
        if ($replacement->get('cal_parent_entry_date')) {
            $replacement->set('cal_parent_entry_date', _calendar_add_days(substr($replacement->get('cal_parent_entry_date'), 0, 10), $moved));
            $replacement->save();
        }
    }
}

function _calendar_set_fields(
    CalendarEntry $entry,
    string $title,
    bool $all_day,
    bool $blocks,
    ?string $start_local,
    ?string $end_local,
    ?string $start_utc,
    ?string $end_utc,
    string $tz
): void {
    // A row still sealed on a calendar lowered to Standard is opened before
    // the edit (owner's window), so the new content lands as plaintext.
    require_once(PathHelper::getIncludePath('includes/calendar/CalendarLevel.php'));
    CalendarLevel::settleBeforeEdit($entry);
    $entry->set_core_fields($title, $all_day, $blocks, $start_local, $end_local, $start_utc, $end_utc, $tz);
}

/**
 * Apply submitted detail fields — location, link, notes — to an entry. Only
 * the keys present in $details are touched: the quick-entry popover sends
 * location alone, and a quick edit must not clobber a stored link or notes.
 * The link has been validated by the caller (normalize_link()); the setter's
 * own check is the backstop.
 */
function _calendar_apply_details(CalendarEntry $entry, array $details): void {
    if (!$details) {
        return;
    }
    $entry->set_detail_fields(
        array_key_exists('location', $details) ? $details['location'] : $entry->get('cal_location'),
        array_key_exists('link',     $details) ? $details['link']     : $entry->get('cal_link'),
        array_key_exists('notes',    $details) ? $details['notes']    : $entry->get('cal_notes')
    );
}

/**
 * Normalize a submitted reminder choice for cal_reminder_minutes.
 * '' (use my default) → null; a valid lead choice (0 = no reminder, else
 * minutes before start) → int; anything else → null.
 */
function _calendar_parse_reminder($raw): ?int {
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return null;
    }
    require_once(PathHelper::getIncludePath('data/calendar_preferences_class.php'));
    $v = (int)$raw;
    return in_array($v, CalendarPreference::REMINDER_MINUTE_CHOICES, true) ? $v : null;
}

/**
 * Write an entry's repeat, the one path every form and API save takes. When the
 * repeat changes, the rule the entry was imported with (cal_rrule_raw) is dropped:
 * it means "the repeat as it came in, untouched", and the calendar download gives
 * it back to other calendars (IcsExporter), which must never undo the member's change.
 */
function _calendar_set_recurrence(
    CalendarEntry $entry,
    ?string $type,
    int $interval,
    ?string $days_of_week,
    ?int $week_of_month,
    ?string $end_date
): void {
    // Weekly: store comma-separated DOW list. Monthly-by-week: store single DOW digit.
    // Clear for all other types.
    $store_days = null;
    if ($type === 'weekly') {
        $store_days = $days_of_week;
    } elseif ($type === 'monthly' && $week_of_month !== null) {
        $store_days = $days_of_week; // single digit like "2" for Tuesday
    }
    $repeat = array(
        'cal_recurrence_type'          => $type,
        'cal_recurrence_interval'      => $type ? max(1, $interval) : 1,
        'cal_recurrence_days_of_week'  => $store_days,
        'cal_recurrence_week_of_month' => ($type === 'monthly') ? $week_of_month : null,
        'cal_recurrence_end_date'      => $end_date,
    );
    $changed = false;
    foreach ($repeat as $column => $value) {
        $stored = $entry->get($column);
        // A stored date may carry a time; a stored interval may be NULL on an old row.
        if ($column === 'cal_recurrence_end_date' && $stored !== null) { $stored = substr((string)$stored, 0, 10); }
        if ($column === 'cal_recurrence_interval') { $stored = $stored === null ? 1 : (int)$stored; }
        if (($stored === null ? null : (string)$stored) !== ($value === null ? null : (string)$value)) {
            $changed = true;
        }
        $entry->set($column, $value);
    }
    if ($changed && $entry->get('cal_rrule_raw') !== null) {
        $entry->set('cal_rrule_raw', null);
    }
}

/**
 * The occurrences of a series that were edited on their own, each an entry of
 * its own, standing in for the date $from (Y-m-d) or a later one; all of them
 * without $from. The date counted is the one replaced, not where it was moved to.
 */
function _calendar_replacements(CalendarEntry $series, string $from = ''): array {
    $found = [];
    foreach (new MultiCalendarEntry(['cal_parent_entry_id' => $series->key, 'deleted' => false]) as $replacement) {
        if ($from === '' || substr((string)$replacement->get('cal_parent_entry_date'), 0, 10) >= $from) {
            $found[] = $replacement;
        }
    }
    return $found;
}

/**
 * A series that went to another calendar takes along the occurrences edited on
 * their own. One that was not on the calendar the series came from ($was) had
 * been put elsewhere by the member, and stays there.
 */
function _calendar_replacements_follow(CalendarEntry $series, ?Calendar $was, array $calendars): void {
    $now = Calendar::onWhich($series->get('cal_cln_calendar_id'), $calendars);
    if (!$was || !$now || (int)$was->key === (int)$now->key) {
        return;
    }
    foreach (_calendar_replacements($series) as $replacement) {
        $on = Calendar::onWhich($replacement->get('cal_cln_calendar_id'), $calendars);
        if ($on && (int)$on->key === (int)$was->key) {
            $replacement->set('cal_cln_calendar_id', (int)$now->key);
            $replacement->save();
        }
    }
}

/**
 * Delete one occurrence of a series, it and the ones after it, or all of them.
 * The occurrences edited on their own go with the dates they stand in for.
 */
function _calendar_delete_recurring(CalendarEntry $entry, string $scope, string $odate): void {
    switch ($scope) {
        case 'this':
            // Skip this single occurrence.
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $odate)) {
                return;
            }
            $exc = new CalEntryException(NULL);
            $exc->set('cex_cal_entry_id',    $entry->key);
            $exc->set('cex_exception_date',  $odate);
            $exc->save();
            break;

        case 'future':
            // End series one day before this occurrence.
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $odate)) {
                return;
            }
            foreach (_calendar_replacements($entry, $odate) as $replacement) {
                $replacement->soft_delete();
            }
            $prev = date('Y-m-d', strtotime($odate . ' -1 day'));
            $entry->set('cal_recurrence_end_date', $prev);
            $entry->set('cal_update_time', gmdate('Y-m-d H:i:s'));
            $entry->save();
            break;

        case 'all':
        default:
            foreach (_calendar_replacements($entry) as $replacement) {
                $replacement->soft_delete();
            }
            $entry->soft_delete();
            break;
    }
}

/**
 * Save an edit made on one occurrence of a series, for the occurrences $scope
 * names. Returns the entry that now holds them.
 */
function _calendar_save_recurring_scope(
    CalendarEntry $parent,
    string $scope,
    string $odate,
    int $moved,
    string $title,
    bool $all_day,
    bool $blocks,
    ?string $start_local,
    ?string $end_local,
    ?string $start_utc,
    ?string $end_utc,
    string $tz,
    ?string $rec_type,
    int $rec_interval,
    ?string $rec_days,
    ?int $rec_week,
    ?string $rec_end_date,
    CalendarSubject $owner,
    ?int $calendar_id,
    array $calendars,
    $reminder = false,
    array $details = []
): CalendarEntry {
    // $calendar_id: the calendar picked, null = not submitted (the series' own).
    // $moved: the days the occurrence's date was moved by, which the skipped
    // dates of a series move by too.
    // $reminder: false = not submitted (keep/copy what the row has),
    // null = "use my default", int = explicit choice (0 = no reminder).
    // $details: the location/link/notes keys the save sent (any subset);
    // a replacement row or split-off parent copies the parent's values
    // first, then applies what was sent.
    $copy_details = function (CalendarEntry $target) use ($parent, $details): void {
        $target->set('cal_location', $parent->get('cal_location'));
        $target->set('cal_link',     $parent->get('cal_link'));
        $target->set('cal_notes',    $parent->get('cal_notes'));
        _calendar_apply_details($target, $details);
    };
    $was = Calendar::onWhich($parent->get('cal_cln_calendar_id'), $calendars);
    $goes_on = $calendar_id ?? $parent->get('cal_cln_calendar_id');
    switch ($scope) {
        case 'this':
            // Add exception for the original date.
            $exc = new CalEntryException(NULL);
            $exc->set('cex_cal_entry_id',   $parent->key);
            $exc->set('cex_exception_date', $odate);
            $exc->save();

            // Create a standalone replacement entry.
            $rep = new CalendarEntry(NULL);
            $rep->set('cal_subject_type', $owner->type);
            $rep->set('cal_subject_id',   $owner->id);
            $rep->set('cal_cln_calendar_id', $goes_on);
            $rep->set('cal_type',         $parent->get('cal_type') ?: 'personal');
            $rep->set('cal_parent_entry_id',   $parent->key);
            $rep->set('cal_parent_entry_date', $odate);
            _calendar_set_fields($rep, $title, $all_day, $blocks, $start_local, $end_local, $start_utc, $end_utc, $tz);
            $rep->set('cal_reminder_minutes', ($reminder === false) ? $parent->get('cal_reminder_minutes') : $reminder);
            $copy_details($rep);
            $rep->save();
            return $rep;

        case 'future':
            // Truncate original series one day before the split date.
            $prev = date('Y-m-d', strtotime($odate . ' -1 day'));
            $parent->set('cal_recurrence_end_date', $prev);
            $parent->set('cal_update_time', gmdate('Y-m-d H:i:s'));
            $parent->save();

            // Copy exceptions on/after split date to the new parent.
            $exc_rows = new MultiCalEntryException(['cal_entry_id' => $parent->key]);
            $exc_rows->load();
            $future_exceptions = [];
            foreach ($exc_rows as $ex) {
                if ($ex->get('cex_exception_date') >= $odate) {
                    $future_exceptions[] = _calendar_add_days($ex->get('cex_exception_date'), $moved);
                }
            }

            // Create new recurring parent starting from the split date.
            $new_parent = new CalendarEntry(NULL);
            $new_parent->set('cal_subject_type', $owner->type);
            $new_parent->set('cal_subject_id',   $owner->id);
            $new_parent->set('cal_cln_calendar_id', $goes_on);
            $new_parent->set('cal_type',         $parent->get('cal_type') ?: 'personal');
            _calendar_set_fields($new_parent, $title, $all_day, $blocks, $start_local, $end_local, $start_utc, $end_utc, $tz);
            _calendar_set_recurrence($new_parent, $rec_type, $rec_interval, $rec_days, $rec_week, $rec_end_date);
            $new_parent->set('cal_reminder_minutes', ($reminder === false) ? $parent->get('cal_reminder_minutes') : $reminder);
            $copy_details($new_parent);
            $new_parent->save();

            foreach ($future_exceptions as $ex_date) {
                $new_exc = new CalEntryException(NULL);
                $new_exc->set('cex_cal_entry_id',   $new_parent->key);
                $new_exc->set('cex_exception_date', $ex_date);
                $new_exc->save();
            }
            // So do the occurrences edited on their own: they belong to the new
            // series from here, and go with it when it is deleted.
            foreach (_calendar_replacements($parent, $odate) as $replacement) {
                $replacement->set('cal_parent_entry_id', $new_parent->key);
                $replacement->set('cal_parent_entry_date',
                    _calendar_add_days(substr($replacement->get('cal_parent_entry_date'), 0, 10), $moved));
                $replacement->save();
            }
            _calendar_replacements_follow($new_parent, $was, $calendars);
            return $new_parent;

        case 'all':
        default:
            // Update the parent in place; its exceptions stay, moved when it moved.
            _calendar_set_fields($parent, $title, $all_day, $blocks, $start_local, $end_local, $start_utc, $end_utc, $tz);
            _calendar_set_recurrence($parent, $rec_type, $rec_interval, $rec_days, $rec_week, $rec_end_date);
            if ($reminder !== false) {
                $parent->set('cal_reminder_minutes', $reminder);
            }
            _calendar_apply_details($parent, $details);
            $parent->set('cal_cln_calendar_id', $goes_on);
            $parent->save();
            if ($moved) {
                _calendar_move_exceptions($parent, $moved);
            }
            _calendar_replacements_follow($parent, $was, $calendars);
            return $parent;
    }
}
