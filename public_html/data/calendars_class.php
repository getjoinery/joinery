<?php

class CalendarException extends SystemBaseException implements DisplayableErrorMessage {}

/**
 * One of a member's calendars (docs/calendar.md § Several calendars).
 *
 * A calendar is a name, a color and a checkbox over entries the member already
 * owns. Ownership stays with the entry's own subject columns; a calendar is
 * owned the same way, by subject type and id.
 *
 * One calendar per owner is the DEFAULT: what the system and the AI add goes
 * there, and so does a new entry for which nobody picked another. The database
 * holds it to at most one (the partial unique index below); defaultFor() sees
 * to it that there is one as soon as somebody asks.
 *
 * WHICH CALENDAR AN ENTRY IS ON is asked through onWhich() (an entry in hand)
 * or MultiCalendarEntry's on_calendar option (a query), never by reading
 * cal_cln_calendar_id alone: an entry that names no calendar, a deleted one or
 * somebody else's counts as on the default, so it is never lost from view.
 *
 * The list is changed through CalendarList, which holds the rules that span
 * rows (names, the one default, what happens to a deleted calendar's entries).
 *
 * @version 1.0
 */
class Calendar extends SystemBase {
	public static $prefix = 'cln';
	public static $tablename = 'cln_calendars';
	public static $access_class = 'personal';
	public static $pkey_column = 'cln_calendar_id';

	/**
	 * The ten colors, by the name that is stored. The grid writes white on
	 * them, so each has a contrast with white of at least 4.5
	 * (tests/calendar/calendars_test.php).
	 */
	const COLORS = array(
		'blue'   => '#2563eb',
		'sky'    => '#0369a1',
		'teal'   => '#0f766e',
		'green'  => '#15803d',
		'orange' => '#b45309',
		'red'    => '#b91c1c',
		'pink'   => '#be185d',
		'purple' => '#7e22ce',
		'brown'  => '#78350f',
		'gray'   => '#4b5563',
	);

	const NAME_MAX_LENGTH = 100;
	const FIRST_NAME = 'My Calendar';

	// AI model surface (joinery_ai) — plugins/joinery_ai/docs/overview.md
	public static $ai_readable = true;
	public static $ai_description = 'A person\'s calendars: name, color, whether it is shown, and which one is the default. An entry names its calendar in cal_cln_calendar_id; an entry that names none is on the default.';
	// A name can come from an imported file, whose words are its sender's.
	public static $ai_untrusted_fields = ['cln_name'];
	// Owned like an entry: see CalendarEntry::$ai_owner_field.
	public static $ai_owner_field = ['polymorphic' => [
		'type_column' => 'cln_subject_type',
		'id_column'   => 'cln_subject_id',
		'type_value'  => 'user',
	]];

	public static $field_specifications = array(
		'cln_calendar_id'  => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'cln_subject_type' => array('type'=>'varchar(32)', 'is_nullable'=>false, 'required'=>true),
		'cln_subject_id'   => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'cln_name'         => array('type'=>'varchar(100)', 'is_nullable'=>false, 'required'=>true),
		'cln_color'        => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'blue',
			'allowed_values'=>array('blue', 'sky', 'teal', 'green', 'orange', 'red', 'pink', 'purple', 'brown', 'gray')),
		// The checkbox. Hidden on the screen only: a hidden calendar still takes
		// up time, still sends reminders and is still in the summaries.
		'cln_is_hidden'    => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cln_is_default'   => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		'cln_create_time'  => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'cln_update_time'  => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'cln_delete_time'  => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	// At most one default per owner. defaultFor() names this index by its
	// columns and its condition, so the two change together.
	public static $index_specifications = array(
		array(
			'columns' => array('cln_subject_type', 'cln_subject_id'),
			'unique'  => true,
			'where'   => 'cln_is_default AND cln_delete_time IS NULL',
		),
		array('columns' => array('cln_subject_id', 'cln_subject_type')),
	);

	// Owned by a CalendarSubject, not a real usr_users FK: CalendarSubject::purge()
	// removes the calendars after the entries (docs/deletion_system.md).
	protected static $foreign_key_actions = array();

	// The owner rule reads the subject, as CalendarEntry's does.
	public function access_owner_is($user_id): bool {
		return (int)$user_id > 0
			&& $this->access_stored('cln_subject_type') === CalendarSubject::TYPE_USER
			&& (int)$this->access_stored('cln_subject_id') === (int)$user_id;
	}

	/** The CalendarSubject this calendar belongs to. */
	public function subject(): CalendarSubject {
		return new CalendarSubject((string)$this->get('cln_subject_type'), $this->get('cln_subject_id'));
	}

	/** The color as the screen draws it. */
	public function hex(): string {
		return self::COLORS[(string)$this->get('cln_color')] ?? self::COLORS['blue'];
	}

	/**
	 * The owner's calendars that are not deleted, oldest first, by id. Empty for
	 * an owner nobody has asked defaultFor() about; this never makes one.
	 *
	 * @return Calendar[]
	 */
	public static function liveFor(CalendarSubject $subject): array {
		$live = array();
		foreach (new MultiCalendar(array('cln_subject_type' => $subject->type, 'cln_subject_id' => $subject->id, 'deleted' => false),
				array('cln_calendar_id' => 'ASC')) as $calendar) {
			$live[(int)$calendar->key] = $calendar;
		}
		return $live;
	}

	/**
	 * Which of the owner's calendars ($live, from liveFor()) an entry that
	 * names $calendar_id is on: that one, or the default when it names none, a
	 * deleted one or somebody else's. Null only when the owner has no default.
	 */
	public static function onWhich($calendar_id, array $live): ?Calendar {
		if (isset($live[(int)$calendar_id])) {
			return $live[(int)$calendar_id];
		}
		foreach ($live as $calendar) {
			if ($calendar->get('cln_is_default')) {
				return $calendar;
			}
		}
		return null;
	}

	/**
	 * The owner's default calendar. An owner without a calendar gets "My
	 * Calendar" and every entry of theirs that names none goes onto it, in one
	 * statement: a second request at the same moment waits for the first and
	 * then reads its calendar. Asked by whatever needs a calendar first, the
	 * calendar page included, so the writing is the server's own
	 * (server_initiated_write).
	 */
	public static function defaultFor(CalendarSubject $subject): Calendar {
		$found = self::storedDefault($subject);
		if ($found === null) {
			if (!self::liveFor($subject)) {
				self::makeFirst($subject);
			} else {
				self::makeOldestDefault($subject);
			}
			$found = self::storedDefault($subject);
		}
		if ($found === null) {
			throw new CalendarException('Your calendars could not be read. Please try again.');
		}
		return $found;
	}

	private static function storedDefault(CalendarSubject $subject): ?Calendar {
		return (new MultiCalendar(array('cln_subject_type' => $subject->type, 'cln_subject_id' => $subject->id,
			'cln_is_default' => true, 'deleted' => false)))->first();
	}

	private static function makeFirst(CalendarSubject $subject): void {
		SystemBase::server_initiated_write(function () use ($subject) {
			DbConnector::get_instance()->get_db_link()->prepare(
				'WITH made AS (
					INSERT INTO cln_calendars (cln_subject_type, cln_subject_id, cln_name, cln_color, cln_is_hidden, cln_is_default, cln_create_time, cln_update_time)
					VALUES (?, ?, ?, ?, FALSE, TRUE, now(), now())
					ON CONFLICT (cln_subject_type, cln_subject_id) WHERE cln_is_default AND cln_delete_time IS NULL DO NOTHING
					RETURNING cln_calendar_id
				)
				UPDATE cal_entries SET cal_cln_calendar_id = made.cln_calendar_id FROM made
				WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_cln_calendar_id IS NULL'
			)->execute(array($subject->type, $subject->id, self::FIRST_NAME, 'blue', $subject->type, $subject->id));
		});
	}

	/** Calendars but no default: nothing leaves them so, and if something did, the oldest it is. */
	private static function makeOldestDefault(CalendarSubject $subject): void {
		SystemBase::server_initiated_write(function () use ($subject) {
			DbConnector::transaction(function ($db) use ($subject) {
				self::lockFor($subject);
				$live = self::liveFor($subject);
				if ($live && self::storedDefault($subject) === null) {
					$db->prepare('UPDATE cln_calendars SET cln_is_default = TRUE, cln_update_time = now() WHERE cln_calendar_id = ?')
						->execute(array(array_key_first($live)));
				}
			});
		});
	}

	/**
	 * Hold the owner's calendars, for a change to the list, until the caller's
	 * transaction ends. Deleted ones too, so that two changes always have a row
	 * in common. A request that waited here sees what the other one did only in
	 * a query it makes afterwards: read what the change depends on after this.
	 */
	public static function lockFor(CalendarSubject $subject): void {
		DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT cln_calendar_id FROM cln_calendars WHERE cln_subject_type = ? AND cln_subject_id = ? ORDER BY cln_calendar_id FOR UPDATE'
		)->execute(array($subject->type, $subject->id));
	}

	/**
	 * Show a calendar again, after something was put on it by hand: an entry
	 * saved or imported onto a hidden calendar would look lost. Call it after
	 * the entry is saved and any transaction around that has ended; inside it,
	 * this and a delete of the calendar could each wait for the other.
	 */
	public static function show(int $calendar_id): void {
		DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE cln_calendars SET cln_is_hidden = FALSE, cln_update_time = now()
			 WHERE cln_calendar_id = ? AND cln_is_hidden AND cln_delete_time IS NULL'
		)->execute(array($calendar_id));
	}
}

class MultiCalendar extends SystemMultiBase {
	protected static $model_class = 'Calendar';
}
