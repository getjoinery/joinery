<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarItemSourceRegistry.php'));
require_once(PathHelper::getIncludePath('data/entries_class.php'));
require_once(PathHelper::getIncludePath('data/calendar_preferences_class.php'));
require_once(PathHelper::getIncludePath('data/calendar_emails_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

/**
 * CalendarEmailEngine — computes and sends calendar reminder and summary
 * emails. All behavior of the CalendarEmails scheduled task lives here; the
 * task is a thin wrapper. The clock is injected so tests can drive it.
 *
 * Reminders: native entries only, at the entry's effective lead — the
 * per-entry cal_reminder_minutes override, else the owner's
 * cpr_reminder_default_minutes. Late-but-before-start sends immediately;
 * at-or-after-start never sends (a missed window is dropped, not queued).
 *
 * Summaries: the owner's aggregated calendar (every CalendarItemSource) over
 * the local day / next 7 days, sent once per period at the owner's chosen
 * local hour. An empty period claims its ledger row but sends nothing.
 *
 * Every send is claimed in cme_calendar_emails first — the unique dedup key
 * is the at-most-once guarantee.
 *
 * Sending is always ambient (EmailSender::sendTemplate, the platform sender):
 * this runs from cron, which can never hold a vault unlock window, so the
 * session-gated compose transport is structurally unavailable — never route
 * these through resolveOutboundTransport().
 *
 * @version 1.5 - a summary lists an item under each of its days; a reminder's end has its date when it is on another day
 * @version 1.4 - an entry's title, and the summary's locations, are escaped in the mail's body; the subject keeps the plain title
 * @version 1.3 - a sealed entry (Private calendar) reminds with its time only and lists in a
 *                summary as "Private entry": cron holds no window, so nothing is decrypted
 * @version 1.2 - reminderVars() carries location/link/notes (escaped); summary lines name the location
 * @version 1.1 - run() counts delivery failures ('failed') so the task can
 *                report them instead of a clean "Sent 0"
 */
class CalendarEmailEngine {

	/** Largest offered lead (minutes) — bounds the reminder scan window. */
	const MAX_LEAD_MINUTES = 60;
	/** Scan slack beyond the largest lead, covering cron tick jitter. */
	const WINDOW_SLACK_MINUTES = 5;

	/** @var string UTC 'Y-m-d H:i:s' the whole pass evaluates against. */
	private $now;

	/**
	 * Test/dry-run seam: when set, called as ($template_name, $to_email, $vars,
	 * $subject) instead of EmailSender::sendTemplate. Return bool.
	 * @var callable|null
	 */
	public $sender = null;

	/** @var array per-run caches */
	private $users = [];

	public function __construct(?string $now_utc = null) {
		$this->now = $now_utc ?: gmdate('Y-m-d H:i:s');
	}

	/**
	 * One full pass: reminders then summaries.
	 *
	 * @param bool $dry_run  Compute candidates only — no sends, no ledger writes.
	 * @return array ['reminders' => int, 'summaries' => int, 'failed' => int, 'preview' => string[]]
	 */
	public function run(bool $dry_run = false): array {
		$result = ['reminders' => 0, 'summaries' => 0, 'failed' => 0, 'preview' => []];

		foreach ($this->dueReminders() as $cand) {
			if ($dry_run) {
				if (!$this->alreadyClaimed($cand['dedup_key'])) {
					$result['reminders']++;
					$result['preview'][] = 'Reminder to ' . $cand['user']->get('usr_email')
						. ': "' . ($cand['entry']->rowIsSealed() ? self::PRIVATE_LABEL : ($cand['entry']->get('cal_title') ?: 'Busy')) . '" at '
						. $cand['occurrence_start_utc'] . ' UTC (lead ' . $cand['lead'] . 'm)';
				}
				continue;
			}
			$claim = CalendarEmail::claim(
				$cand['user']->key, CalendarEmail::KIND_REMINDER, $cand['dedup_key'],
				$cand['entry']->key, $cand['occurrence_start_utc']
			);
			if ($claim === NULL) {
				continue; // already handled
			}
			$vars    = $this->reminderVars($cand['entry'], $cand['occurrence_start_utc'], $cand['occurrence_end_utc'], $cand['user']);
			$subject = $this->reminderSubject($vars);
			if ($this->deliver('calendar_reminder', $cand['user']->get('usr_email'), $vars, $subject)) {
				$result['reminders']++;
			} else {
				$result['failed']++;
			}
		}

		foreach ($this->dueSummaries() as $cand) {
			if ($dry_run) {
				if (!$this->alreadyClaimed($cand['dedup_key'])) {
					$result['summaries']++;
					$result['preview'][] = ucfirst(str_replace('summary_', '', $cand['kind']))
						. ' summary to ' . $cand['user']->get('usr_email')
						. ' for ' . $cand['period_key'];
				}
				continue;
			}
			$claim = CalendarEmail::claim(
				$cand['user']->key, $cand['kind'], $cand['dedup_key'],
				null, null, $cand['period_key']
			);
			if ($claim === NULL) {
				continue;
			}
			$vars = $this->summaryVars($cand['user'], $cand['kind'], $cand['period_key'], $cand['timezone']);
			if ($vars === NULL) {
				continue; // empty period — ledger row claimed, nothing sent
			}
			if ($this->deliver('calendar_summary', $cand['user']->get('usr_email'), $vars, $vars['period_label'])) {
				$result['summaries']++;
			} else {
				$result['failed']++;
			}
		}

		return $result;
	}

	// ─── Reminders ──────────────────────────────────────────────────────────

	/**
	 * Every reminder due at $now: entry/occurrence pairs whose effective lead
	 * window contains the current instant. Excludes all-day entries, cancelled
	 * and soft-deleted entries, non-user subjects, and owners without email.
	 *
	 * @return array[] each ['entry','user','occurrence_start_utc','occurrence_end_utc','lead','dedup_key']
	 */
	public function dueReminders(): array {
		$window_minutes = self::MAX_LEAD_MINUTES + self::WINDOW_SLACK_MINUTES;
		$window_end = LibraryFunctions::time_shift($this->now, $window_minutes . ' minutes', 'Y-m-d H:i:s');

		// Occurrence candidates: [entry, start_utc, end_utc]
		$candidates = [];

		$single = new MultiCalendarEntry([
			'subject_type'       => CalendarSubject::TYPE_USER,
			'deleted'            => false,
			'non_recurring_only' => true,
			'start_utc_gte'      => $this->now,
			'start_utc_before'   => $window_end,
		]);
		$single->load();
		foreach ($single as $entry) {
			$candidates[] = [$entry, $entry->get('cal_start_utc'), $entry->get('cal_end_utc')];
		}

		// Recurring parents overlapping the window: series started, not ended.
		// The end-date bound backs off a day so timezone offsets can't clip a
		// series whose local end date is still today somewhere.
		$series_floor = LibraryFunctions::time_shift($this->now, '-1 day', 'Y-m-d');
		$parents = new MultiCalendarEntry([
			'subject_type'         => CalendarSubject::TYPE_USER,
			'deleted'              => false,
			'recurring_only'       => true,
			'start_utc_before'     => $window_end,
			'end_date_null_or_gte' => $series_floor,
		]);
		$parents->load();
		foreach ($parents as $parent) {
			foreach ($parent->get_instances_for_range($this->now, $window_end, CalendarItem::VIS_DETAILS) as $item) {
				$candidates[] = [$parent, $item->start_utc, $item->end_utc];
			}
		}

		// Resolve owner defaults in one query for every entry inheriting them.
		$need_default = [];
		foreach ($candidates as list($entry, $start, $end)) {
			$explicit = $entry->get('cal_reminder_minutes');
			if ($explicit === null || $explicit === '') {
				$need_default[(int)$entry->get('cal_subject_id')] = true;
			}
		}
		$defaults = $this->reminderDefaultsFor(array_keys($need_default));

		$now_ts = strtotime($this->now . ' UTC');
		$due = [];
		foreach ($candidates as list($entry, $start, $end)) {
			if ($entry->get('cal_all_day')) {
				continue; // all-day entries carry no timed reminder (summaries cover them)
			}
			if (($entry->get('cal_status') ?: 'confirmed') === 'cancelled') {
				continue;
			}

			$explicit = $entry->get('cal_reminder_minutes');
			$lead = ($explicit !== null && $explicit !== '')
				? (int)$explicit
				: ($defaults[(int)$entry->get('cal_subject_id')] ?? 0);
			if ($lead <= 0) {
				continue;
			}

			$start_ts = strtotime($start . ' UTC');
			if (!($now_ts >= $start_ts - $lead * 60 && $now_ts < $start_ts)) {
				continue; // outside the lead window, or already started (dropped, never late)
			}

			$user = $this->userFor((int)$entry->get('cal_subject_id'));
			if ($user === NULL) {
				continue;
			}

			$due[] = [
				'entry'                => $entry,
				'user'                 => $user,
				'occurrence_start_utc' => $start,
				'occurrence_end_utc'   => $end,
				'lead'                 => $lead,
				'dedup_key'            => CalendarEmail::reminderKey($entry->key, $start),
			];
		}
		return $due;
	}

	/** What a summary calls an entry it may not open (a sealed entry, from cron). */
	const PRIVATE_LABEL = 'Private entry';

	/**
	 * What a reminder email may say about an entry — the single chokepoint for
	 * content decisions. A sealed entry (a Private calendar's) keeps only the
	 * time vars: this runs from cron, which never holds a window, so no decrypt
	 * is attempted and the template's conditionals render the generic
	 * "You have a calendar entry coming up" form.
	 */
	public function reminderVars(CalendarEntry $entry, string $start_utc, string $end_utc, User $user): array {
		$tz = $entry->get('cal_timezone') ?: ($user->get('usr_timezone') ?: 'UTC');
		$sealed = $entry->rowIsSealed();
		$full = 'l, M j, Y g:i A T';
		$same_day = LibraryFunctions::convert_time($start_utc, 'UTC', $tz, 'Y-m-d') === LibraryFunctions::convert_time($end_utc, 'UTC', $tz, 'Y-m-d');
		return [
			'recipient'     => $user->export_as_array(),
			// Title and details are escaped HERE: the template renderer
			// substitutes raw, and an AI-extracted entry's words came from a
			// stranger's email. The link is http(s) by construction
			// (normalize_link()). notes keeps its newlines for the template's
			// |nl2br modifier. plain_title is the subject's, which is no HTML.
			'title'         => $sealed ? '' : htmlspecialchars((string)$entry->get('cal_title'), ENT_QUOTES, 'UTF-8'),
			'plain_title'   => $sealed ? '' : (string)$entry->get('cal_title'),
			'tentative'     => (($entry->get('cal_status') ?: 'confirmed') === 'tentative') ? '1' : '',
			'location'      => $sealed ? '' : htmlspecialchars((string)$entry->get('cal_location'), ENT_QUOTES, 'UTF-8'),
			'link'          => $sealed ? '' : htmlspecialchars((string)$entry->get('cal_link'), ENT_QUOTES, 'UTF-8'),
			'notes'         => $sealed ? '' : htmlspecialchars((string)$entry->get('cal_notes'), ENT_QUOTES, 'UTF-8'),
			'start_display' => LibraryFunctions::convert_time($start_utc, 'UTC', $tz, $full),
			'end_display'   => LibraryFunctions::convert_time($end_utc, 'UTC', $tz, $same_day ? 'g:i A T' : $full),
			'start_short'   => LibraryFunctions::convert_time($start_utc, 'UTC', $tz, 'g:i A'),
			'calendar_url'  => $this->baseUrl() . '/profile/calendar',
			'settings_url'  => $this->baseUrl() . '/profile/calendar_settings',
		];
	}

	private function reminderSubject(array $vars): string {
		$what = ($vars['plain_title'] !== '') ? $vars['plain_title'] : 'your calendar entry';
		return 'Reminder: ' . $what . ' at ' . $vars['start_short'];
	}

	// ─── Summaries ──────────────────────────────────────────────────────────

	/**
	 * Every summary due at $now: users whose preference row asks for one, whose
	 * local clock has reached their chosen hour (Monday only for weekly), keyed
	 * by the local period date.
	 *
	 * @return array[] each ['user','kind','period_key','timezone','dedup_key']
	 */
	public function dueSummaries(): array {
		$prefs = new MultiCalendarPreference(['summary_active' => true]);
		$prefs->load();

		$due = [];
		foreach ($prefs as $pref) {
			$user = $this->userFor((int)$pref->get('cpr_usr_user_id'));
			if ($user === NULL) {
				continue;
			}
			$tz = $user->get('usr_timezone') ?: 'America/New_York';
			$local_date = LibraryFunctions::convert_time($this->now, 'UTC', $tz, 'Y-m-d');
			$local_hour = (int)LibraryFunctions::convert_time($this->now, 'UTC', $tz, 'G');

			if ($local_hour < (int)$pref->get('cpr_summary_hour')) {
				continue;
			}
			$freq = $pref->get('cpr_summary_frequency');
			if ($freq === 'weekly') {
				$local_dow = (int)LibraryFunctions::convert_time($this->now, 'UTC', $tz, 'w');
				if ($local_dow !== 1) {
					continue; // weekly summaries go out on Mondays
				}
				$kind = CalendarEmail::KIND_SUMMARY_WEEKLY;
			} elseif ($freq === 'daily') {
				$kind = CalendarEmail::KIND_SUMMARY_DAILY;
			} else {
				continue;
			}

			$due[] = [
				'user'       => $user,
				'kind'       => $kind,
				'period_key' => $local_date,
				'timezone'   => $tz,
				'dedup_key'  => CalendarEmail::summaryKey($kind, $user->key, $local_date),
			];
		}
		return $due;
	}

	/**
	 * Template vars for a summary covering the local period starting at
	 * $period_key, or NULL when the period holds nothing (no email for an
	 * empty calendar). Items come from the full source aggregation — native
	 * entries, events, bookings — exactly what the calendar page shows. One
	 * over several days is listed under each of them that is in the period.
	 */
	public function summaryVars(User $user, string $kind, string $period_key, string $tz): ?array {
		$days_span = ($kind === CalendarEmail::KIND_SUMMARY_WEEKLY) ? 7 : 1;
		$start_utc = LibraryFunctions::convert_time($period_key . ' 00:00:00', $tz, 'UTC', 'Y-m-d H:i:s');
		$end_local = date('Y-m-d', strtotime($period_key . ' +' . $days_span . ' days'));
		$end_utc   = LibraryFunctions::convert_time($end_local . ' 00:00:00', $tz, 'UTC', 'Y-m-d H:i:s');

		$subject = CalendarSubject::user($user->key);
		$items = CalendarItemSourceRegistry::getItems($subject, $start_utc, $end_utc, CalendarItem::VIS_DETAILS);

		$items = array_filter($items, function ($item) {
			return $item->status !== 'cancelled';
		});
		usort($items, function ($a, $b) {
			return strcmp($a->start_utc, $b->start_utc);
		});

		// Group into per-day line lists, everything formatted in the user's zone.
		$last_of_period = date('Y-m-d', strtotime($period_key . ' +' . ($days_span - 1) . ' days'));
		$by_day = [];
		foreach ($items as $item) {
			// A locked item is a sealed entry this pass cannot open (cron has no
			// window): its time is real, its name is not for an email to carry.
			$line = ' — ' . ($item->locked ? self::PRIVATE_LABEL
				: ($item->title !== null && $item->title !== '' ? $item->title : 'Busy'));
			if (!$item->locked && $item->location !== null && $item->location !== '') {
				$line .= ' @ ' . $item->location;
			}
			if ($item->status === 'tentative') {
				$line .= ' (tentative)';
			}
			if ($item->type === CalendarItem::TYPE_EVENT) {
				$line .= ' · event';
			} elseif ($item->type === CalendarItem::TYPE_BOOKING) {
				$line .= ' · booking';
			}
			$span = $item->days($tz);
			for ($day = max($span[0], $period_key); $day <= min($span[1], $last_of_period); $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
				// Escaped here, as in reminderVars(): the template puts the line in as it is.
				$by_day[$day][] = ['text' => htmlspecialchars($this->timeOn($item, $span, $day, $tz) . $line, ENT_QUOTES, 'UTF-8')];
			}
		}
		// Asked after the days are known: an all-day item from another zone can be
		// fetched for the period without being on one of its days.
		if (!$by_day) {
			return NULL;
		}
		ksort($by_day);

		$days = [];
		foreach ($by_day as $day => $lines) {
			$days[] = [
				'label' => date('l, F j', strtotime($day)),
				'lines' => $lines,
			];
		}

		if ($kind === CalendarEmail::KIND_SUMMARY_WEEKLY) {
			$period_label = 'Your week ahead — ' . date('M j', strtotime($period_key))
				. ' to ' . date('M j', strtotime($period_key . ' +6 days'));
		} else {
			$period_label = 'Your calendar today — ' . date('l, F j', strtotime($period_key));
		}

		return [
			'recipient'    => $user->export_as_array(),
			'period_label' => $period_label,
			'days'         => $days,
			'calendar_url' => $this->baseUrl() . '/profile/calendar',
			'settings_url' => $this->baseUrl() . '/profile/calendar_settings',
		];
	}

	/** The time a summary gives for an item on one of its days; $span is its first and last day. */
	private function timeOn(CalendarItem $item, array $span, string $day, string $tz): string {
		if ($item->all_day) {
			return 'All day';
		}
		$start = LibraryFunctions::convert_time($item->start_utc, 'UTC', $tz, 'g:i A');
		$end   = LibraryFunctions::convert_time($item->end_utc, 'UTC', $tz, 'g:i A');
		if ($span[0] === $span[1]) {
			return $start . ' – ' . $end;
		}
		return $day === $span[0] ? 'from ' . $start : ($day === $span[1] ? 'until ' . $end : 'All day');
	}

	// ─── Shared plumbing ────────────────────────────────────────────────────

	/** cpr_reminder_default_minutes per user id, one query. Missing row = 0. */
	private function reminderDefaultsFor(array $user_ids): array {
		if (empty($user_ids)) {
			return [];
		}
		$defaults = [];
		$prefs = new MultiCalendarPreference(['user_ids' => $user_ids]);
		$prefs->load();
		foreach ($prefs as $pref) {
			$defaults[(int)$pref->get('cpr_usr_user_id')] = (int)$pref->get('cpr_reminder_default_minutes');
		}
		return $defaults;
	}

	/** Emailable user or NULL (missing, soft-deleted, or no address). Cached per run. */
	private function userFor(int $user_id): ?User {
		if (!array_key_exists($user_id, $this->users)) {
			$user = new User($user_id, TRUE);
			$ok = $user->key && !$user->get('usr_delete_time') && $user->get('usr_email');
			$this->users[$user_id] = $ok ? $user : NULL;
		}
		return $this->users[$user_id];
	}

	private function alreadyClaimed(string $dedup_key): bool {
		$multi = new MultiCalendarEmail(['dedup_key' => $dedup_key]);
		return $multi->count_all() > 0;
	}

	/** Send through the injected seam or the ambient platform path. */
	private function deliver(string $template, string $to, array $vars, string $subject): bool {
		if ($this->sender !== null) {
			return (bool)call_user_func($this->sender, $template, $to, $vars, $subject);
		}
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
		try {
			EmailSender::sendTemplate($template, $to, $vars, $subject);
			return true;
		} catch (Exception $e) {
			// send() queues transport failures itself; this catches template/config
			// errors. The ledger row stands — a broken template must not re-fire
			// the same reminder every minute once fixed mid-window.
			error_log('calendar email failed (' . $template . ' to ' . $to . '): ' . $e->getMessage());
			return false;
		}
	}

	private function baseUrl(): string {
		return rtrim(LibraryFunctions::get_absolute_url(''), '/');
	}
}
