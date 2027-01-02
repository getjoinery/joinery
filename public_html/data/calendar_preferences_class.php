<?php
/**
 * CalendarPreference and MultiCalendarPreference classes
 *
 * Per-user calendar preferences: the calendar's protection level, summary
 * frequency + send hour, and the default reminder lead applied to entries that
 * don't carry their own override. One row per user; absence of a row means the
 * factory defaults (Standard, everything off). Edited on
 * /profile/calendar_settings; consumed by CalendarEmailEngine and CalendarLevel.
 *
 * @version 1.4 - cpr_protection_level is closed to API writes: a site admin's key could open a member's Private calendar
 * @version 1.3 - cpr_hidden_sources: the calendar sources whose checkbox is clear
 * @version 1.2 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.1 - cpr_protection_level: the member's calendar is Standard or Private
 *   (docs/calendar.md § Protection level); CalendarLevel reads and flips it
 * @version 1.0
 */

class CalendarPreferenceException extends SystemBaseException {}

class CalendarPreference extends SystemBase {
	public static $prefix = 'cpr';
	public static $tablename = 'cpr_calendar_preferences';
	public static $access_class = 'personal';
	public static $pkey_column = 'cpr_calendar_preference_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	// Lowering it opens every entry for good, so it changes only through
	// CalendarLevel, never by writing the column.
	public static $api_unwritable_fields = array('cpr_protection_level');

	protected static $foreign_key_actions = [
		'cpr_usr_user_id' => ['action' => 'permanent_delete'],
	];

	/** Reminder leads the platform offers, minutes before start. 0 = off. */
	const REMINDER_MINUTE_CHOICES = [0, 60, 30, 15, 5];
	const SUMMARY_FREQUENCIES = ['none', 'daily', 'weekly'];

	public static $field_specifications = array(
		'cpr_calendar_preference_id'   => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'cpr_usr_user_id'              => array('type' => 'int4', 'required' => true, 'unique' => true),
		// The calendar's protection level: standard | private (ProtectionLevel).
		// Private seals every entry's title, location, link and notes to the
		// member's vault (CalendarEntry::$sealed_fields); times stay plaintext.
		'cpr_protection_level'         => array('type' => 'varchar(10)', 'is_nullable' => false, 'default' => 'standard'),
		// none | daily | weekly
		'cpr_summary_frequency'        => array('type' => 'varchar(10)', 'default' => 'none'),
		// Local hour (0-23, in the user's usr_timezone) summaries go out at.
		'cpr_summary_hour'             => array('type' => 'int4', 'default' => 7),
		// Default lead applied to entries with cal_reminder_minutes NULL. 0 = off.
		'cpr_reminder_default_minutes' => array('type' => 'int4', 'default' => 0),
		// The sources other than the member's own calendars (events, bookings,
		// boards) whose checkbox is clear, as a list of source keys. Read and
		// written through hidden_sources() and set_source_hidden() only.
		'cpr_hidden_sources'           => array('type' => 'jsonb'),
		'cpr_create_time'              => array('type' => 'timestamp(6)', 'default' => 'now()'),
		'cpr_update_time'              => array('type' => 'timestamp(6)'),
	);

	/**
	 * The preference row for a user, or an unsaved defaults object when the user
	 * has never touched calendar settings — callers read effective values from
	 * the return without branching on row existence. Check ->key to tell them apart.
	 */
	public static function get_for($user_id): CalendarPreference {
		$multi = new MultiCalendarPreference(array('user_id' => $user_id), array(), 1);
		$multi->load();
		foreach ($multi as $pref) {
			return $pref;
		}
		$pref = new CalendarPreference(NULL);
		$pref->set('cpr_usr_user_id', (int)$user_id);
		$pref->set('cpr_protection_level', ProtectionLevel::STANDARD);
		$pref->set('cpr_summary_frequency', 'none');
		$pref->set('cpr_summary_hour', 7);
		$pref->set('cpr_reminder_default_minutes', 0);
		return $pref;
	}

	/**
	 * The keys of the sources the member has hidden. Whatever is stored, a list
	 * of short words comes back: this row can be written over REST.
	 *
	 * @return string[]
	 */
	public function hidden_sources(): array {
		$stored = $this->get_json_decoded('cpr_hidden_sources');
		if (!is_array($stored)) {
			return array();
		}
		return array_values(array_unique(array_filter($stored, function ($key) {
			return is_string($key) && preg_match('/^[a-z0-9_]{1,40}$/', $key);
		})));
	}

	/** Hide a source, or show it again. The caller saves. */
	public function set_source_hidden(string $key, bool $hidden): void {
		$keys = array_diff($this->hidden_sources(), array($key));
		if ($hidden) {
			$keys[] = $key;
		}
		$this->set('cpr_hidden_sources', array_values($keys));
	}

	/** This calendar's protection level — the one read of cpr_protection_level. */
	public function protection_level(): string {
		return ProtectionLevel::normalize($this->get('cpr_protection_level'));
	}
}

class MultiCalendarPreference extends SystemMultiBase {
	protected static $model_class = 'CalendarPreference';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['user_id'])) {
			$filters['cpr_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
		}

		// Batch lookup for many owners at once (reminder pass default resolution).
		// IDs are server-supplied row keys, cast to int — safe to inline as IN (...).
		if (isset($this->options['user_ids']) && is_array($this->options['user_ids'])) {
			$ids = array_values(array_filter(array_map('intval', $this->options['user_ids'])));
			if ($ids) {
				$filters['cpr_usr_user_id'] = SqlCondition::bind('IN (?)', $ids);
			} else {
				$filters['cpr_usr_user_id'] = '= -1';
			}
		}

		// Users who asked for a summary at all (the summary pass worklist).
		if (!empty($this->options['summary_active'])) {
			$filters['cpr_summary_frequency'] = "IN ('daily', 'weekly')";
		}

		return $this->_get_resultsv2('cpr_calendar_preferences', $filters, $this->order_by, $only_count, $debug);
	}
}
