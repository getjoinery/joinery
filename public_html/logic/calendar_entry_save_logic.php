<?php
/**
 * API action: calendar_entry_save — create or update a native calendar entry.
 *
 * POST /api/v1/action/calendar_entry_save (session key). Params:
 *   entry_id         int, optional — update when present, create otherwise
 *   occurrence_date  Y-m-d, optional — present when editing one occurrence of
 *                    a recurring series (entry_id is then the parent)
 *   scope            'this' | 'future' | 'all' — recurring edits only;
 *                    defaults to 'this' for occurrence edits
 *   date             Y-m-d (required)
 *   end_date         Y-m-d, optional: the day it ends on, which is the date of the
 *                    end time, or the last day when all_day. Left out, a new
 *                    entry ends the day it starts and an old one keeps its
 *                    length in days. (recurrence.end_date is the end of the repeating.)
 *   title            string
 *   all_day          bool
 *   blocks           bool (default true) — blocks booking availability
 *   start_time / end_time  'HH:MM' or 'HH:MM:SS' (required unless all_day)
 *   timezone         zone name the wall-clock values are in (America/Chicago,
 *                    any letter case); defaults to the profile timezone. An
 *                    offset (+05:00) is not a zone name and is refused.
 *   reminder_minutes optional reminder override; only applied when present.
 *                    '' = use my default, 0 = no reminder, else 60|30|15|5
 *                    minutes before start
 *   location / link / notes  optional details; each applied only when
 *                    present ('' clears). link must be an http(s) URL.
 *   calendar_id      optional: which of the member's calendars (calendar_list).
 *                    Left out, a new entry goes on the default and an old one
 *                    stays where it is
 *   recurrence       null, or { type: daily|weekly|monthly|yearly,
 *                    interval, days_of_week: [0-6] (weekly) or single 0-6
 *                    (monthly by-weekday), week_of_month: 1-4|-1,
 *                    ends: never|date|count, end_date: Y-m-d, count: int }
 *
 * Same save as the web calendar form: this file maps the request onto
 * _calendar_save_entry() in logic/calendar_logic.php, which does every check,
 * the field and repeat writes, and the scope-aware series splits.
 *
 * On a Private calendar a new entry seals with the owner's public key, so a
 * create works with the window closed; editing a sealed entry's content needs
 * the window, and a closed one answers an error carrying `locked: true`.
 *
 * @version 1.6.0
 * @changelog 1.6.0 - end_date: an entry over several days
 * @changelog 1.5.0 - calendar_id
 * @changelog 1.4.1 - the save is checked against the session, not a hand-built identity
 * @changelog 1.4.0 - every check and write is _calendar_save_entry() in logic/calendar_logic.php, shared with the calendar form
 * @changelog 1.3.0 - locked: editing sealed content with the window closed
 * @changelog 1.2.0 - location, link, notes (specs/calendar_entry_details.md)
 */

require_once(__DIR__ . '/../includes/PathHelper.php');

function calendar_entry_save_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
	require_once(PathHelper::getIncludePath('data/entries_class.php'));
	require_once(PathHelper::getIncludePath('data/entry_exceptions_class.php'));
	require_once(PathHelper::getIncludePath('logic/calendar_logic.php')); // shared _calendar_* helpers

	$session = SessionControl::get_instance();
	$user_id = $session->get_user_id();
	if (!$user_id) {
		return LogicResult::error('Sign in required.');
	}

	$subject = CalendarSubject::user($user_id);

	$in = [
		'entry_id'        => intval($input['entry_id'] ?? 0),
		'date'            => $input['date'] ?? '',
		'end_date'        => $input['end_date'] ?? null,
		'title'           => $input['title'] ?? '',
		'all_day'         => !empty($input['all_day']) && $input['all_day'] !== '0',
		// A missing flag means the entry blocks booking.
		'blocks'          => !isset($input['blocks']) || (!empty($input['blocks']) && $input['blocks'] !== '0'),
		'start_time'      => $input['start_time'] ?? '',
		'end_time'        => $input['end_time'] ?? '',
		'timezone'        => $input['timezone'] ?? '',
		'scope'           => $input['scope'] ?? '',
		'occurrence_date' => $input['occurrence_date'] ?? '',
		'calendar_id'     => $input['calendar_id'] ?? '',
		'details'         => [],
		'recurrence'      => null,
	];

	// Reminder override: only touched when the caller sends the field (the
	// quick-entry popover omits it, which must not clobber a stored choice).
	// '' = use my default (NULL); 0 = no reminder; else minutes before start.
	if (array_key_exists('reminder_minutes', $input)) {
		$in['reminder'] = _calendar_parse_reminder($input['reminder_minutes']);
	}

	// Details: only the keys the caller sent are applied (the popover sends
	// location alone; a quick edit must not clobber a stored link or notes).
	foreach (['location', 'link', 'notes'] as $k) {
		if (array_key_exists($k, $input)) {
			$in['details'][$k] = (string)$input[$k];
		}
	}

	// days_of_week is the weekday list of a weekly repeat, and the one weekday
	// (alone or first of a list) of a monthly-by-weekday repeat.
	if (isset($input['recurrence']) && is_array($input['recurrence'])) {
		$rec = $input['recurrence'];
		$dow = $rec['days_of_week'] ?? null;
		$in['recurrence'] = [
			'type'          => $rec['type'] ?? '',
			'interval'      => $rec['interval'] ?? 1,
			'days'          => (array)($dow ?? []),
			'week_of_month' => $rec['week_of_month'] ?? null,
			'weekday'       => is_array($dow) ? (count($dow) ? reset($dow) : null) : $dow,
			'ends'          => $rec['ends'] ?? 'never',
			'end_date'      => $rec['end_date'] ?? '',
			'count'         => $rec['count'] ?? 0,
		];
	}

	$saved = _calendar_save_entry($subject, $session, $session->get_timezone(), $in);
	if ($saved['errors']) {
		return LogicResult::error($saved['errors'][0], $saved['locked'] ? array('locked' => true) : array());
	}
	return LogicResult::render(array('saved' => true, 'entry_id' => $saved['entry_id']));
}

function calendar_entry_save_logic_descriptor(): array {
	// Inputs are declared but left optional: the logic already validates date,
	// times, and ownership and returns friendly ActionErrors, so boundary
	// validation stays out of the way (no new rejections for existing callers).
	return [
		'auth' => ['min_user_permission' => 0],
		'description' => 'Create or update a native calendar entry (recurrence and scope aware).',
		'mutates'     => true,
		'requires_session'        => true,
		'input'       => [
			'entry_id'        => ['type' => 'int',    'required' => false, 'label' => 'Entry ID (update when present)'],
			'date'            => ['type' => 'string', 'required' => false, 'label' => 'Entry date (Y-m-d)'],
			'end_date'        => ['type' => 'string', 'required' => false, 'label' => 'Day it ends on (Y-m-d): the date of the end time, or the last day of an all-day entry; left out: the length in days stays'],
			'title'           => ['type' => 'string', 'required' => false, 'label' => 'Title'],
			'all_day'         => ['type' => 'bool',   'required' => false, 'label' => 'All-day'],
			'blocks'          => ['type' => 'bool',   'required' => false, 'label' => 'Blocks booking availability'],
			'start_time'      => ['type' => 'string', 'required' => false, 'label' => 'Start time (HH:MM)'],
			'end_time'        => ['type' => 'string', 'required' => false, 'label' => 'End time (HH:MM)'],
			'timezone'        => ['type' => 'string', 'required' => false, 'label' => 'IANA timezone of the wall-clock values'],
			'occurrence_date' => ['type' => 'string', 'required' => false, 'label' => 'Occurrence date (recurring edit)'],
			'reminder_minutes'=> ['type' => 'string', 'required' => false, 'label' => 'Reminder override: empty = use my default, 0 = none, else 60|30|15|5 minutes before'],
			'location'        => ['type' => 'string', 'required' => false, 'max_length' => 255, 'label' => 'Location (free text)'],
			'link'            => ['type' => 'string', 'required' => false, 'max_length' => 2048, 'label' => 'Link to join or open (http/https)'],
			'notes'           => ['type' => 'string', 'required' => false, 'max_length' => 10000, 'label' => 'Notes (plain text)'],
			'scope'           => ['type' => 'string', 'required' => false, 'enum' => ['this', 'future', 'all'], 'label' => 'Recurring edit scope'],
			'calendar_id'     => ['type' => 'int',    'required' => false, 'label' => 'Which of your calendars; left out: the default for a new entry, no change for an old one'],
			// 'recurrence' is deliberately not declared: it is a single object
			// ({type, interval, days_of_week, ...}), and the schema's 'array'
			// type accepts only lists — declaring it rejects every recurring
			// save with a 422. Undeclared fields pass through untouched and
			// the logic validates the rule itself.
		],
	];
}

?>
