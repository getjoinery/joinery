<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarSubject.php'));
require_once(PathHelper::getIncludePath('includes/calendar/CalendarItem.php'));

class CalendarEntryException extends SystemBaseException {}

/**
 * A native calendar entry (docs/calendar.md).
 *
 * PROTECTION LEVEL (docs/calendar.md § Protection level). A member's calendar
 * is Standard or Private (CalendarPreference::cpr_protection_level). On a
 * Private calendar the four CONTENT columns — title, location, link, notes —
 * seal to the member's vault through the generic Sealed Vault model hook
 * ($sealed_fields + the four convention columns; docs/sealed_vault.md). Every
 * other column stays plaintext on purpose: the times, zone, all-day and
 * busy/free flags describe the schedule rather than its content (the busy
 * projection and the booking pages read them with no window), and
 * cal_source / cal_source_event_id are the opaque dedup key an upsert must
 * find in plaintext. shouldSeal() decides per row at write time; creating a
 * sealed entry needs only the owner's public key, so an .ics import, the
 * quick-create popover, the API save and an approved AI proposal all work
 * with the window closed. Editing sealed content needs the window.
 *
 * @version 1.8.1 - the field the model test changes
 * @version 1.8 - isDay(): the days an entry can be on, asked by everything that writes one
 * @version 1.7 - every entry is saved onto one of its owner's calendars, the default when none is named
 * @version 1.6 - a time zone nobody knows is refused
 * @version 1.5 - an entry's own words are marked for the AI as somebody else's
 * @version 1.4 - an occurrence that began before the window and runs into it is found: past midnight, or over several days
 * @version 1.3 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.2 - recurrence arithmetic lives in RecurrenceRule; the public methods delegate to it
 * @version 1.1 - sealed content columns on a Private calendar; cal_level_attempt_time
 *   lets a level change pass by a row that just failed to convert
 */
class CalendarEntry extends SystemBase {
	public static $prefix = 'cal';
	public static $tablename = 'cal_entries';
	public static $access_class = 'personal';
	public static $pkey_column = 'cal_entry_id';

	/** The content a Private calendar seals; everything else describes the schedule. */
	public static $sealed_fields = array('cal_title', 'cal_location', 'cal_link', 'cal_notes');

	// AI model surface (joinery_ai) — plugins/joinery_ai/docs/overview.md
	public static $ai_readable = true;
	public static $ai_description = 'Native personal calendar entries: appointments and blocked-out time created directly on a subject\'s calendar.';
	// An entry can come from an invitation or an imported calendar, whose words are its sender's.
	public static $ai_untrusted_fields = ['cal_title', 'cal_location', 'cal_link', 'cal_notes', 'cal_uid',
		'cal_rrule_raw', 'cal_source_event_id'];
	// The owner is a CalendarSubject (cal_subject_type + cal_subject_id), not a
	// single owner column — declare the polymorphic form so OwnerScopeResolver
	// can still confine a member's reads to their own entries (type=user only;
	// resource/team/venue subjects are out of scope for AI reads).
	public static $ai_owner_field = ['polymorphic' => [
		'type_column' => 'cal_subject_type',
		'id_column'   => 'cal_subject_id',
		'type_value'  => 'user',
	]];

	public static $field_specifications = array(
		'cal_entry_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'cal_subject_type' => array('type'=>'varchar(32)', 'is_nullable'=>false, 'required'=>true),
		'cal_subject_id' => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'cal_start_utc' => array('type'=>'timestamp(6)', 'is_nullable'=>false, 'required'=>true),
		'cal_end_utc' => array('type'=>'timestamp(6)', 'is_nullable'=>false, 'required'=>true),
		'cal_start_local' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'cal_end_local' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'cal_timezone' => array('type'=>'varchar(64)', 'is_nullable'=>true, 'validation'=>array('time_zone'=>true)),
		'cal_tzdata_version' => array('type'=>'varchar(10)', 'is_nullable'=>true),
		'cal_all_day' => array('type'=>'bool', 'default'=>false),
		// text, not varchar: a sealed value (base64 + AEAD overhead) outgrows
		// any varchar cap. The plaintext caps live in the setters.
		'cal_title' => array('type'=>'text'),
		'cal_blocks_availability' => array('type'=>'bool', 'default'=>true),
		// Firmness axis (specs/joinery_ai_calendar_ai_surface.md), distinct from
		// busy/free (cal_blocks_availability). tentative | confirmed | cancelled.
		// AI/pipeline-authored entries land tentative; every human-authored path
		// (the calendar form, .ics import) keeps the confirmed default.
		'cal_status' => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'confirmed'),
		// Reminder email override: NULL = inherit the owner's default
		// (cpr_reminder_default_minutes), 0 = no reminder for this entry,
		// else minutes before start (60|30|15|5). On a recurring parent it
		// applies to every occurrence. Consumed by CalendarEmailEngine.
		'cal_reminder_minutes' => array('type'=>'int4', 'is_nullable'=>true),
		// Details (specs/calendar_entry_details.md): where it is, the one
		// link that gets the owner in (join/ticket/confirmation; http(s)
		// only), and plain-text notes. Written only via set_detail_fields().
		'cal_location' => array('type'=>'text',         'is_nullable'=>true),
		'cal_link'     => array('type'=>'text',         'is_nullable'=>true),
		'cal_notes'    => array('type'=>'text',         'is_nullable'=>true),
		// Sealed Vault convention columns (docs/sealed_vault.md): a Private
		// calendar's entries hold ciphertext in the four content columns above,
		// under a per-row DEK sealed to the owner's vault public key.
		'cal_content_sealed'       => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cal_sealed_key'           => array('access_class' => 'keys', 'type'=>'text', 'is_nullable'=>true),
		'cal_sealed_owner_user_id' => array('type'=>'int8', 'is_nullable'=>true),
		'cal_key_generation'       => array('type'=>'int4', 'is_nullable'=>false, 'default'=>0),
		// A level change stamps a row whose conversion failed, so the next pass
		// takes the rows behind it for a while (CalendarLevel::RETRY_SECONDS).
		'cal_level_attempt_time'   => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'cal_visibility' => array('type'=>'varchar(16)', 'default'=>'details'),
		'cal_type' => array('type'=>'varchar(16)', 'default'=>'personal'),
		'cal_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'cal_update_time' => array('type'=>'timestamp(6)'),
		'cal_delete_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),

		// Which of the owner's calendars it is on (Calendar; docs/calendar.md
		// § Several calendars). Empty, or a calendar that is gone, counts as on
		// the default: ask Calendar::onWhich() or the on_calendar option. No
		// 'foreign_key' here: a key in the database would make a change to the
		// list of calendars and a plain save of an entry wait for each other.
		'cal_cln_calendar_id'         => array('type' => 'int8',         'is_nullable' => true, 'index' => true),

		// Recurrence (null = non-recurring; non-null = this is a recurring parent)
		'cal_recurrence_type'         => array('type' => 'varchar(20)',  'is_nullable' => true),
		// Values: 'daily' | 'weekly' | 'monthly' | 'yearly'
		'cal_recurrence_interval'     => array('type' => 'int4',         'default' => 1),
		'cal_recurrence_days_of_week' => array('type' => 'varchar(20)',  'is_nullable' => true),
		// Weekly only: comma-separated 0=Sun…6=Sat, e.g. "1,3,5"
		'cal_recurrence_week_of_month'=> array('type' => 'int4',         'is_nullable' => true),
		// Monthly by-week: 1=first…4=fourth, -1=last. NULL + monthly = same day-of-month as cal_start_local.
		'cal_recurrence_end_date'     => array('type' => 'date',         'is_nullable' => true),

		// Exception replacement link (set on standalone entries that replace one skipped occurrence)
		'cal_parent_entry_id'         => array('type' => 'int8',         'is_nullable' => true),
		'cal_parent_entry_date'       => array('type' => 'date',         'is_nullable' => true),

		// External calendar interop (iCalendar import / future sync)
		'cal_uid'                     => array('type' => 'varchar(255)', 'is_nullable' => true),
		'cal_rrule_raw'               => array('type' => 'text',         'is_nullable' => true),
		'cal_source'                  => array('type' => 'varchar(50)',  'is_nullable' => true),
		'cal_source_event_id'         => array('type' => 'varchar(255)', 'is_nullable' => true),
	);

	// The owner column (cal_subject_id) is polymorphic, so it does not match the
	// FK auto-detection convention and no generic cascade can be built for it.
	// Owner cleanup is handled subject-aware in CalendarSubject::purge() — see
	// docs/calendar.md and docs/deletion_system.md.
	protected static $foreign_key_actions = array(
		'cal_cln_calendar_id' => array('action' => 'prevent', 'message' => 'entries are still on this calendar'),
	);

	// The model test changes one field of a saved entry. Not the first one, half of
	// its owner: an entry does not change owner while it is on a calendar
	// (settle_calendar()).
	public static $test_fixture = array('update_field' => 'cal_title');

	// Cleanup when permanent_delete() runs on a row of this model — docs/deletion_system.md

	// Polymorphic ownership: a native entry is owned by a CalendarSubject, not a
	// real usr_users FK. Only a user-typed subject maps to a user id; reserved
	// subject types (resource/team/venue) have no per-user owner yet and are
	// level-only. Mirrors Schedule.
	// The owner rule (spec declared_permissions 3.2) reads the subject.
	public function access_owner_is($user_id): bool {
		return (int)$user_id > 0 && $this->user_owns($user_id);
	}

	/** True when this entry's subject is the given user. */
	private function user_owns($user_id) {
		return $this->access_stored('cal_subject_type') === CalendarSubject::TYPE_USER
			&& (int)$this->access_stored('cal_subject_id') === (int)$user_id;
	}

	/** The CalendarSubject this entry belongs to. */
	function subject() {
		return new CalendarSubject($this->get('cal_subject_type'), $this->get('cal_subject_id'));
	}

	/**
	 * Every entry in use is on one of its owner's calendars. This is the one
	 * place the default is filled in, and every way of writing an entry comes
	 * through it: the form, the API, the phones, an import, the AI.
	 *
	 * Not in prepare(): CalendarEntryImporter calls that on its own before it
	 * saves, where an entry whose calendar was deleted would be refused.
	 */
	function save($debug=false) {
		$this->settle_calendar();
		return parent::save($debug);
	}

	private function settle_calendar(): void {
		// A row in the trash, or going there, is left as it is: a delete is
		// never refused and never makes a calendar. In a sandboxed plugin's
		// process the save is an ask to core, which settles it there.
		if (self::$remote_store !== null || $this->get('cal_delete_time')
				|| !$this->get('cal_subject_type') || !$this->get('cal_subject_id')) {
			return;
		}
		$calendar_id = (int)$this->get('cal_cln_calendar_id');
		if ($calendar_id) {
			$calendar = new Calendar($calendar_id, true);
			if ($calendar->key && !$calendar->subject()->equals($this->subject())) {
				throw new CalendarEntryException('Calendar not found.');
			}
			if ($calendar->key && !$calendar->get('cln_delete_time')) {
				return;
			}
		}
		$this->set('cal_cln_calendar_id', (int)Calendar::defaultFor($this->subject())->key);
	}

	/**
	 * Per-row sealing policy: a row seals when its subject is a member whose
	 * calendar is Private and who holds a vault (CalendarLevel::sealsFor()).
	 * Reserved subject types have no calendar of their own and stay Standard.
	 */
	protected static function shouldSeal(array $row): bool {
		if (($row['cal_subject_type'] ?? '') !== CalendarSubject::TYPE_USER) {
			return false;
		}
		return CalendarLevel::sealsFor((int)($row['cal_subject_id'] ?? 0));
	}

	/** Whose vault: the owner recorded at seal time, else the user subject. */
	protected static function sealedOwnerUserIdFor(array $row): ?int {
		$owner = parent::sealedOwnerUserIdFor($row);
		if ($owner !== null) {
			return $owner;
		}
		if (($row['cal_subject_type'] ?? '') !== CalendarSubject::TYPE_USER) {
			return null;
		}
		$id = (int)($row['cal_subject_id'] ?? 0);
		return $id > 0 ? $id : null;
	}

	/**
	 * The entry's content as a reader may show it: title, location, link and
	 * notes, or — when the owner's window is closed — `locked` true with the
	 * placeholder title and nothing else. A closed window is a state, never an
	 * error, and this is the one place the four reads are wrapped.
	 *
	 * @return array{title:?string, location:?string, link:?string, notes:?string, locked:bool}
	 */
	public function content(): array {
		try {
			return array(
				'title'    => $this->get('cal_title'),
				'location' => $this->get('cal_location'),
				'link'     => $this->get('cal_link'),
				'notes'    => $this->get('cal_notes'),
				'locked'   => false,
			);
		} catch (VaultLockedException $e) {
			return array(
				'title'    => CalendarItem::LOCKED_TITLE,
				'location' => null,
				'link'     => null,
				'notes'    => null,
				'locked'   => true,
			);
		}
	}

	/**
	 * Is this (Y-m-d) a day an entry can be on? February 31 is not. Nor is one
	 * after the year 9998: times are kept and compared as text with a year of four
	 * digits, and the day after the last one has to fit too, in every zone.
	 */
	public static function isDay(string $date): bool {
		return preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $date, $m)
			&& (int)$m[1] <= 9998 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}

	/**
	 * Set the core time/title/visibility fields shared by every write path
	 * (the calendar form's _calendar_set_fields() delegates here; so does
	 * CalendarEntryImporter). Does not touch subject, type, status, or
	 * recurrence — callers set those themselves.
	 */
	public function set_core_fields(
		string $title,
		bool $all_day,
		bool $blocks,
		?string $start_local,
		?string $end_local,
		?string $start_utc,
		?string $end_utc,
		string $tz
	): void {
		$this->set('cal_start_utc',   $start_utc);
		$this->set('cal_end_utc',     $end_utc);
		$this->set('cal_start_local', $start_local);
		$this->set('cal_end_local',   $end_local);
		$this->set('cal_timezone',    $tz);
		$this->set('cal_tzdata_version', '2026a');
		$this->set('cal_all_day',     $all_day);
		$this->set('cal_title',       $title);
		$this->set('cal_blocks_availability', $blocks);
		$this->set('cal_visibility',  'details');
		$this->set('cal_update_time', gmdate('Y-m-d H:i:s'));
	}

	const LINK_MAX_LENGTH  = 2048;
	const NOTES_MAX_LENGTH = 10000;

	/**
	 * The link rule, on its own for callers that must validate before they
	 * save. '' / NULL -> NULL. A non-empty value must be an absolute http(s)
	 * URL of at most LINK_MAX_LENGTH characters, else CalendarEntryException
	 * — a link is refused, never silently kept or silently dropped.
	 */
	public static function normalize_link(?string $raw): ?string {
		$link = trim((string)$raw);
		if ($link === '') {
			return null;
		}
		if (mb_strlen($link) > self::LINK_MAX_LENGTH
				|| !preg_match('#^https?://#i', $link)
				|| filter_var($link, FILTER_VALIDATE_URL) === false) {
			throw new CalendarEntryException('The link must be a full web address starting with http:// or https://.');
		}
		return $link;
	}

	/**
	 * Set the detail fields — location, link, notes — for every write path
	 * (the calendar form and API, the .ics importer, CalendarEntryImporter).
	 * Empty and NULL both mean "no value". Location and notes are trimmed and
	 * capped; the link goes through normalize_link() and throws when invalid.
	 */
	public function set_detail_fields(?string $location, ?string $link, ?string $notes): void {
		$location = trim((string)$location);
		$notes    = trim((string)$notes);
		$this->set('cal_link',     self::normalize_link($link));
		$this->set('cal_location', $location === '' ? null : mb_substr($location, 0, 255));
		$this->set('cal_notes',    $notes === '' ? null : mb_substr($notes, 0, self::NOTES_MAX_LENGTH));
	}

	/** True when this entry is a recurring parent. */
	public function is_recurring_parent(): bool {
		return !empty($this->get('cal_recurrence_type'));
	}

	/**
	 * Check whether a specific date (Y-m-d) matches the recurrence pattern.
	 * Uses cal_start_local as the anchor: wall-clock is the source of truth.
	 * A date that does not exist in a month (the 31st in November) never matches;
	 * there is no clamping.
	 */
	public function date_matches_pattern(string $date): bool {
		$rule = $this->recurrence_rule();
		return $rule !== null && $rule->matches($date);
	}

	/**
	 * This entry's recurrence as a RecurrenceRule (the one copy of the date
	 * arithmetic), anchored on its local start date. Null when this isn't a usable
	 * recurring parent. Built on each call so a changed field is never stale.
	 */
	private function recurrence_rule(): ?RecurrenceRule {
		if (!$this->is_recurring_parent()) {
			return null;
		}
		// Anchor date from local wall-clock (not UTC), falling back to UTC if local not set.
		$local_start = $this->get('cal_start_local') ?: $this->get('cal_start_utc');
		if (!$local_start) {
			return null;
		}
		return RecurrenceRule::fromArray(
			$this->get('cal_recurrence_type'),
			$this->get('cal_recurrence_interval'),
			$this->get('cal_recurrence_days_of_week'),
			$this->get('cal_recurrence_week_of_month'),
			$this->get('cal_recurrence_end_date'),
			$local_start,
			RecurrenceRule::MONTH_END_SKIP
		);
	}

	/**
	 * All dates in [start_date, end_date] (Y-m-d, inclusive) that match the pattern.
	 * Walks day-by-day; safe for bounded calendar windows (months/quarters).
	 * @return string[]  Y-m-d
	 */
	public function compute_dates_in_range(string $start_date, string $end_date): array {
		$rule = $this->recurrence_rule();
		return $rule === null ? [] : $rule->datesInRange($start_date, $end_date);
	}

	/**
	 * Date (Y-m-d) of the Nth matching occurrence, walking forward from
	 * $anchor_date inclusive. Used to convert an "ends after N occurrences"
	 * choice into a stored end date — the recurrence engine is the single
	 * source of truth for which dates the pattern lands on, so the conversion
	 * lives here rather than being reimplemented in the browser.
	 *
	 * The recurrence fields and cal_start_local must already be set on this
	 * entry. Returns null if the entry isn't a recurring parent or $count < 1.
	 *
	 * The walk is bounded so a sparse pattern can't loop unbounded. The bound
	 * allows ~4 years per occurrence (covering the widest realistic gap — a
	 * Feb-29 yearly series only lands on leap years), capped at ~1100 years so
	 * even a max count terminates quickly. The loop early-exits the instant the
	 * Nth match is found, so dense patterns are cheap; if the cap is somehow
	 * reached first (only with nonsensical interval/count combinations), the
	 * last match found is returned.
	 *
	 * @param string $anchor_date Y-m-d to start counting from (the entry's start date)
	 * @param int    $count       1-based occurrence number to find
	 */
	public function nth_occurrence_date(string $anchor_date, int $count): ?string {
		$rule = $this->recurrence_rule();
		return $rule === null ? null : $rule->nthOccurrence($count, $anchor_date);
	}

	/**
	 * Compute CalendarItem instances for the given UTC window.
	 * Loads exceptions from the DB, skips those dates, and builds CalendarItem
	 * value objects with DST-safe times (wall-clock H:i:s + per-instance UTC conversion).
	 * An occurrence already under way when the window opens is in it.
	 *
	 * @param string $start_utc   Y-m-d H:i:s UTC
	 * @param string $end_utc     Y-m-d H:i:s UTC
	 * @param string $visibility  'details' | 'busy'
	 * @param array|null $exceptions  Pre-loaded exception dates keyed by Y-m-d (true).
	 *                                Pass to avoid a per-parent query when a caller
	 *                                expands many parents (see NativeCalendarItemSource).
	 *                                When null, this method loads its own exceptions.
	 * @param Calendar[]|null $calendars  The owner's calendars (Calendar::liveFor()), for the
	 *                                color and calendar_id of each item. Null: neither, and no
	 *                                query for them (the reminder pass expands every series).
	 * @return CalendarItem[]
	 */
	public function get_instances_for_range(string $start_utc, string $end_utc, string $visibility, ?array $exceptions = null, ?array $calendars = null): array {
		if (!$this->is_recurring_parent()) {
			return [];
		}

		$tz = $this->get('cal_timezone') ?: 'UTC';

		// Extract local wall-clock times from cal_start_local / cal_end_local.
		$local_start = $this->get('cal_start_local') ?: $this->get('cal_start_utc');
		$local_end   = $this->get('cal_end_local')   ?: $this->get('cal_end_utc');
		$start_time  = $local_start ? substr($local_start, 11) : '00:00:00'; // H:i:s
		$end_time    = $local_end   ? substr($local_end,   11) : '00:00:00';

		// Does the entry span multiple days? Compute the day offset from start to end.
		$local_start_date = $local_start ? substr($local_start, 0, 10) : null;
		$local_end_date   = $local_end   ? substr($local_end,   0, 10) : null;
		$day_offset       = 0;
		if ($local_start_date && $local_end_date && $local_end_date > $local_start_date) {
			$day_offset = (int)(new DateTime($local_start_date))->diff(new DateTime($local_end_date))->days;
		}

		// Convert UTC window to local dates for the date-pattern walk. It begins
		// the entry's own length before the window, where an occurrence that
		// runs into it started; the overlap test below drops the rest.
		$start_date = LibraryFunctions::convert_time($start_utc, 'UTC', $tz, 'Y-m-d');
		$end_date   = LibraryFunctions::convert_time($end_utc,   'UTC', $tz, 'Y-m-d');
		if ($day_offset > 0) {
			$start_date = date('Y-m-d', strtotime($start_date . ' -' . $day_offset . ' days'));
		}

		$dates = $this->compute_dates_in_range($start_date, $end_date);
		if (empty($dates)) {
			return [];
		}

		// Exception dates: use the caller-supplied set, or load this parent's own.
		if ($exceptions === null) {
			require_once(PathHelper::getIncludePath('data/entry_exceptions_class.php'));
			$exc_rows = new MultiCalEntryException(['cal_entry_id' => $this->key]);
			$exc_rows->load();
			$exceptions = [];
			foreach ($exc_rows as $row) {
				$exceptions[$row->get('cex_exception_date')] = true;
			}
		}

		$items = [];
		$event_tz = LibraryFunctions::time_zone($tz);
		$utc_tz   = new DateTimeZone('UTC');
		$all_day  = (bool)$this->get('cal_all_day');
		$parent_id = $this->key;
		// Content is read once for the series, and only where it may be shown;
		// a closed window makes every occurrence a locked item.
		$details = ($visibility === CalendarItem::VIS_DETAILS);
		$content = $details ? $this->content()
			: array('title' => null, 'location' => null, 'link' => null, 'notes' => null, 'locked' => false);
		$calendar = ($details && $calendars) ? Calendar::onWhich($this->get('cal_cln_calendar_id'), $calendars) : null;

		foreach ($dates as $date) {
			if (isset($exceptions[$date])) {
				continue;
			}

			if ($all_day) {
				$inst_start_utc = LibraryFunctions::convert_time($date . ' ' . $start_time, $tz, 'UTC', 'Y-m-d H:i:s');
				$end_date_str   = $day_offset > 0
					? date('Y-m-d', strtotime($date . ' +' . $day_offset . ' days'))
					: $date;
				$inst_end_utc = LibraryFunctions::convert_time($end_date_str . ' ' . $end_time, $tz, 'UTC', 'Y-m-d H:i:s');
			} else {
				// DST-safe: combine instance date with wall-clock H:i:s, convert fresh to UTC.
				$inst_start = new DateTime($date . ' ' . $start_time, $event_tz);
				$inst_start->setTimezone($utc_tz);
				$inst_start_utc = $inst_start->format('Y-m-d H:i:s');

				$end_date_str = $day_offset > 0
					? date('Y-m-d', strtotime($date . ' +' . $day_offset . ' days'))
					: $date;
				$inst_end = new DateTime($end_date_str . ' ' . $end_time, $event_tz);
				$inst_end->setTimezone($utc_tz);
				$inst_end_utc = $inst_end->format('Y-m-d H:i:s');
			}

			// Skip if the instance doesn't actually overlap the requested UTC window.
			if (!($inst_start_utc < $end_utc && $inst_end_utc > $start_utc)) {
				continue;
			}

			$items[] = new CalendarItem([
				'start_utc'           => $inst_start_utc,
				'end_utc'             => $inst_end_utc,
				'all_day'             => $all_day,
				'type'                => $this->get('cal_type') ?: CalendarItem::TYPE_PERSONAL,
				'title'               => $details ? ($content['title'] ?: 'Busy') : null,
				// A locked occurrence keeps its edit coordinates (a tap offers
				// the unlock) but no url: the url carries nothing the title does not.
				'url'                 => ($details && !$content['locked'])
					? '/profile/calendar/entry/' . $parent_id . '/occurrence/' . $date
					: null,
				'location'            => $details ? $content['location'] : null,
				'link'                => $details ? $content['link'] : null,
				'locked'              => $content['locked'],
				'blocks_availability' => (bool)$this->get('cal_blocks_availability'),
				'status'              => (string)($this->get('cal_status') ?: 'confirmed'),
				'visibility'          => $visibility,
				'source'              => 'native',
				'source_key'          => 'native:cal-' . $parent_id . '-' . $date,
				'entry_id'            => (int)$parent_id,
				'occurrence_date'     => $date,
				'timezone'            => $this->get('cal_timezone') ?: null,
				'calendar_id'         => $calendar ? (int)$calendar->key : null,
				'color'               => $calendar ? $calendar->hex() : null,
			]);
		}

		return $items;
	}

	/**
	 * Human-readable recurrence description.
	 * e.g. "Every Monday and Wednesday" or "Every month on the 15th"
	 */
	public function get_recurrence_description(): string {
		$rule = $this->recurrence_rule();
		return $rule === null ? '' : $rule->describe();
	}

	/**
	 * Model test. Runs the generic CRUD/validation pass, then pins the recurrence
	 * date math — it's pure, edge-dense (DST, month lengths, week intervals, leap
	 * years), and silently feeds the booking availability projection, so a wrong
	 * expansion quietly un-blocks time a user meant to protect. Runs in read-only
	 * mode too (no DB writes), so it executes on the deploy-time model test pass.
	 */
	static function test($debug = false, $verbose = false, $read_only = false): bool {
		$ok = parent::test($debug, $verbose, $read_only);

		// Build a transient recurring parent (no save) and assert its expanded dates.
		$check = function($label, array $spec, $start, $from, $to, array $expected) use (&$ok, $verbose) {
			$e = new CalendarEntry(NULL);
			$e->set('cal_recurrence_type',     $spec['type']);
			$e->set('cal_recurrence_interval', $spec['interval'] ?? 1);
			if (isset($spec['days']))  { $e->set('cal_recurrence_days_of_week',  $spec['days']); }
			if (isset($spec['week']))  { $e->set('cal_recurrence_week_of_month', $spec['week']); }
			$e->set('cal_start_local', $start . ' 09:00:00');
			$e->set('cal_start_utc',   $start . ' 09:00:00');
			$got = $e->compute_dates_in_range($from, $to);
			if ($got !== $expected) {
				$ok = false;
				echo 'CalendarEntry recurrence FAIL [' . $label . ']: got '
				   . json_encode($got) . ' expected ' . json_encode($expected) . "<br>\n";
			} elseif ($verbose) {
				echo 'CalendarEntry recurrence PASS [' . $label . "]<br>\n";
			}
		};

		// daily every 2 days
		$check('daily/2', ['type' => 'daily', 'interval' => 2], '2026-06-01', '2026-06-01', '2026-06-07',
			['2026-06-01', '2026-06-03', '2026-06-05', '2026-06-07']);
		// weekly every 2 weeks on Mon+Wed
		$check('weekly/2 Mon,Wed', ['type' => 'weekly', 'interval' => 2, 'days' => '1,3'], '2026-06-01', '2026-06-01', '2026-06-30',
			['2026-06-01', '2026-06-03', '2026-06-15', '2026-06-17', '2026-06-29']);
		// monthly 2nd Tuesday
		$check('monthly 2nd Tue', ['type' => 'monthly', 'days' => '2', 'week' => 2], '2026-06-09', '2026-06-01', '2026-08-31',
			['2026-06-09', '2026-07-14', '2026-08-11']);
		// monthly last Friday
		$check('monthly last Fri', ['type' => 'monthly', 'days' => '5', 'week' => -1], '2026-06-26', '2026-06-01', '2026-07-31',
			['2026-06-26', '2026-07-31']);
		// monthly by day-of-month 31 — months without a 31st are skipped, not clamped
		$check('monthly 31st skip', ['type' => 'monthly'], '2026-01-31', '2026-01-01', '2026-04-30',
			['2026-01-31', '2026-03-31']);
		// yearly on Feb 29 — only leap years produce an occurrence
		$check('yearly Feb29 leap-only', ['type' => 'yearly'], '2024-02-29', '2024-01-01', '2028-12-31',
			['2024-02-29', '2028-02-29']);

		return $ok;
	}
}

class MultiCalendarEntry extends SystemMultiBase {
	protected static $model_class = 'CalendarEntry';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];
		if (isset($this->options['subject_type'])) {
			$filters['cal_subject_type'] = [$this->options['subject_type'], PDO::PARAM_STR];
		}
		if (isset($this->options['subject_id'])) {
			$filters['cal_subject_id'] = [$this->options['subject_id'], PDO::PARAM_INT];
		}
		// Provenance lookup (CalendarEntryImporter dedup) — both must be given
		// together; there is no case for matching one without the other.
		if (isset($this->options['source']) && isset($this->options['source_ref'])) {
			$filters['cal_source'] = [$this->options['source'], PDO::PARAM_STR];
			$filters['cal_source_event_id'] = [$this->options['source_ref'], PDO::PARAM_STR];
		}
		// The entries on one calendar (a Calendar), its owner's only. An entry
		// that names no calendar, or none of the owner's live ones, is on the
		// default (Calendar::onWhich() for an entry in hand), so the default's
		// are all those on none of the others; with no others, all of them.
		if (isset($this->options['on_calendar'])) {
			$calendar = $this->options['on_calendar'];
			$filters['cal_subject_type'] = [$calendar->get('cln_subject_type'), PDO::PARAM_STR];
			$filters['cal_subject_id'] = [$calendar->get('cln_subject_id'), PDO::PARAM_INT];
			if (!$calendar->get('cln_is_default')) {
				$filters['cal_cln_calendar_id'] = [(int)$calendar->key, PDO::PARAM_INT];
			} else {
				$others = array_values(array_diff(array_keys(Calendar::liveFor($calendar->subject())), [(int)$calendar->key]));
				if ($others) {
					$filters['(cal_cln_calendar_id'] = SqlCondition::bind('IS NULL OR cal_cln_calendar_id NOT IN (?))', $others);
				}
			}
		}
		if (!empty($this->options['recurring_only'])) {
			$filters['cal_recurrence_type'] = "IS NOT NULL";
		}
		if (!empty($this->options['non_recurring_only'])) {
			$filters['cal_recurrence_type'] = "IS NULL";
		}
		// Window lower bound (reminder scans). Parenthesized so it keys separately
		// from start_utc_before's plain cal_start_utc condition. Value must be a
		// UTC timestamp from server code — format validated, never user input.
		if (isset($this->options['start_utc_gte'])) {
			$ts = $this->options['start_utc_gte'];
			if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}:\d{2})?$/', $ts)) {
				$filters['(cal_start_utc'] = SqlCondition::bind('>= ?)', (string)$ts);
			}
		}
		// Recurring-parent window pre-filter: parent must start before window end.
		// Value must be a UTC timestamp from server code — format validated, never user input.
		if (isset($this->options['start_utc_before'])) {
			$ts = $this->options['start_utc_before'];
			if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}:\d{2})?$/', $ts)) {
				$filters['cal_start_utc'] = SqlCondition::bind('<= ?', (string)$ts);
			}
		}
		// Recurring-parent window pre-filter: series must reach window start. Its
		// last occurrence reaches as many days past the end date as an entry of
		// it is long (cal_end_local's date less cal_start_local's).
		// Value must be a date from server code — format validated, never user input.
		if (isset($this->options['end_date_null_or_gte'])) {
			$d = $this->options['end_date_null_or_gte'];
			if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
				$filters['(cal_recurrence_end_date'] = SqlCondition::bind(
					'IS NULL OR cal_recurrence_end_date + COALESCE(cal_end_local::date - cal_start_local::date, cal_end_utc::date - cal_start_utc::date, 0) >= ?)', (string)$d);
			}
		}

		return $this->_get_resultsv2('cal_entries', $filters, $this->order_by, $only_count, $debug);
	}
}
?>