<?php

/**
 * A member's list of calendars, as the calendar page shows it: their own
 * calendars, and the other sources (events, bookings, boards) that can put
 * something on the grid. Reading it, and every change to it
 * (docs/calendar.md § Several calendars).
 *
 * A change runs in one transaction that first holds the owner's calendars
 * (Calendar::lockFor()) and only then reads what it depends on, so two changes
 * at once cannot leave two defaults, none, or two calendars with one name. What
 * a person can put right is a CalendarException whose words are for them.
 *
 * @version 1.0
 */
class CalendarList {

	/**
	 * The list, in the shape the page and the calendar_list action hand out.
	 * Makes the first calendar for an owner who has none.
	 *
	 * @return array{calendars: array, sources: array}
	 */
	public static function forSubject(CalendarSubject $subject): array {
		Calendar::defaultFor($subject);
		$live = Calendar::liveFor($subject);
		$entries = self::entryCounts($subject, $live);
		$calendars = array();
		foreach ($live as $id => $calendar) {
			$calendars[] = array(
				'id'         => $id,
				'name'       => (string)$calendar->get('cln_name'),
				'color'      => (string)$calendar->get('cln_color'),
				'hex'        => $calendar->hex(),
				'hidden'     => (bool)$calendar->get('cln_is_hidden'),
				'is_default' => (bool)$calendar->get('cln_is_default'),
				'entries'    => $entries[$id] ?? 0,
			);
		}
		$hidden = self::hiddenSources($subject);
		$sources = array();
		foreach (CalendarItemSourceRegistry::labels($subject) as $key => $source) {
			$sources[] = array('key' => $key, 'name' => $source['label'], 'hex' => $source['hex'], 'hidden' => in_array($key, $hidden, true));
		}
		return array('calendars' => $calendars, 'sources' => $sources);
	}

	/** The owner's calendars as choices for a form, id => name, oldest first. */
	public static function options(CalendarSubject $subject): array {
		Calendar::defaultFor($subject);
		return array_map(function ($calendar) { return (string)$calendar->get('cln_name'); }, Calendar::liveFor($subject));
	}

	/** Live entries on each of $live, by calendar id. A series is one entry. */
	private static function entryCounts(CalendarSubject $subject, array $live): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT cal_cln_calendar_id, COUNT(*) AS entries FROM cal_entries
			 WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL GROUP BY cal_cln_calendar_id');
		$q->execute(array($subject->type, $subject->id));
		$counts = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$calendar = Calendar::onWhich($row['cal_cln_calendar_id'], $live);
			if ($calendar) {
				$counts[(int)$calendar->key] = ($counts[(int)$calendar->key] ?? 0) + (int)$row['entries'];
			}
		}
		return $counts;
	}

	/** The keys of the other sources the member has hidden. */
	public static function hiddenSources(CalendarSubject $subject): array {
		$user_id = $subject->getUserId();
		return $user_id ? CalendarPreference::get_for($user_id)->hidden_sources() : array();
	}

	/**
	 * Of these items, the ones on calendars and sources the member shows. Only
	 * what the member looks at goes through here: what takes up their time, the
	 * reminders and the summaries do not ask about a checkbox.
	 *
	 * @param CalendarItem[] $items at details visibility
	 * @return CalendarItem[]
	 */
	public static function shown(CalendarSubject $subject, array $items): array {
		$hidden = array();
		foreach (Calendar::liveFor($subject) as $id => $calendar) {
			if ($calendar->get('cln_is_hidden')) {
				$hidden[$id] = true;
			}
		}
		$sources = array_fill_keys(self::hiddenSources($subject), true);
		return array_values(array_filter($items, function ($item) use ($hidden, $sources) {
			return $item->source === 'native' ? !isset($hidden[(int)$item->calendar_id]) : !isset($sources[(string)$item->source]);
		}));
	}

	/**
	 * Make a calendar ($calendar_id 0), or change one. Only the keys present in
	 * $in are touched: name, color, hidden, is_default.
	 *
	 * @throws CalendarException in words for the member
	 */
	public static function save(CalendarSubject $subject, int $calendar_id, array $in): Calendar {
		return self::change($subject, function (array $live) use ($subject, $calendar_id, $in) {
			$calendar = $calendar_id ? self::one($live, $calendar_id) : new Calendar(NULL);
			if (!$calendar_id) {
				$calendar->set('cln_subject_type', $subject->type);
				$calendar->set('cln_subject_id', $subject->id);
			}
			if (!$calendar_id || array_key_exists('name', $in)) {
				$calendar->set('cln_name', self::freeName($live, (string)($in['name'] ?? ''), $calendar_id));
			}
			if (array_key_exists('color', $in)) {
				if (!isset(Calendar::COLORS[(string)$in['color']])) {
					throw new CalendarException('Choose one of the colors in the list.');
				}
				$calendar->set('cln_color', (string)$in['color']);
			} elseif (!$calendar_id) {
				$calendar->set('cln_color', self::nextColor($live));
			}
			if (array_key_exists('hidden', $in)) {
				$calendar->set('cln_is_hidden', (bool)$in['hidden']);
			}
			if (array_key_exists('is_default', $in)) {
				if ($in['is_default']) {
					// The old one goes first: the index allows one at every moment.
					foreach ($live as $id => $other) {
						if ($id !== $calendar_id && $other->get('cln_is_default')) {
							$other->set('cln_is_default', false);
							$other->save();
						}
					}
					$calendar->set('cln_is_default', true);
				} elseif ($calendar->get('cln_is_default')) {
					throw new CalendarException('To change the default, make another calendar the default.');
				}
			}
			$calendar->save();
			return $calendar;
		});
	}

	/**
	 * Delete a calendar; its entries move to $move_to, or are deleted with it
	 * when $move_to is null. Reads no entry's content, so it works on a Private
	 * calendar while it is locked.
	 *
	 * @throws CalendarException in words for the member
	 */
	public static function delete(CalendarSubject $subject, int $calendar_id, ?int $move_to): void {
		self::change($subject, function (array $live, PDO $db) use ($subject, $calendar_id, $move_to) {
			$calendar = self::one($live, $calendar_id);
			if ($calendar->get('cln_is_default')) {
				throw new CalendarException('This is your default calendar. Make another one the default first.');
			}
			if ($move_to === null) {
				self::deleteEntries($db, $subject, $calendar_id);
			} else {
				if ($move_to === $calendar_id) {
					throw new CalendarException('Choose another calendar to move the entries to.');
				}
				self::one($live, $move_to);
				$db->prepare('UPDATE cal_entries SET cal_cln_calendar_id = ?, cal_update_time = now()
					WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_cln_calendar_id = ?')
					->execute(array($move_to, $subject->type, $subject->id, $calendar_id));
			}
			$calendar->soft_delete();
		});
	}

	/**
	 * The entries on a calendar go to the trash, and nothing else does. An
	 * occurrence edited on its own that the member had put on another calendar
	 * stays, as an entry of its own: if it kept its series' id, importing the
	 * file again would find that id, call the series "already there" and never
	 * bring it back.
	 */
	private static function deleteEntries(PDO $db, CalendarSubject $subject, int $calendar_id): void {
		$owner = array($subject->type, $subject->id);
		// Occurrences of a series that goes.
		$db->prepare('UPDATE cal_entries SET cal_parent_entry_id = NULL, cal_parent_entry_date = NULL, cal_uid = NULL, cal_source_event_id = NULL
			WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL AND cal_cln_calendar_id IS DISTINCT FROM ?
			  AND cal_parent_entry_id IN (SELECT cal_entry_id FROM cal_entries
				WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL AND cal_cln_calendar_id = ?)')
			->execute(array_merge($owner, array($calendar_id), $owner, array($calendar_id)));
		// Occurrences of a repeat this calendar cannot express have no parent,
		// only the event's own id. The event is the oldest entry with that id.
		$db->prepare("UPDATE cal_entries SET cal_uid = NULL, cal_source_event_id = NULL
			WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL AND cal_cln_calendar_id IS DISTINCT FROM ?
			  AND cal_parent_entry_id IS NULL
			  AND cal_uid IN (SELECT event.cal_uid FROM cal_entries event
				JOIN (SELECT MIN(cal_entry_id) AS first_id FROM cal_entries
					WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL
					  AND cal_parent_entry_id IS NULL AND cal_uid IS NOT NULL AND cal_uid <> ''
					GROUP BY cal_uid) oldest ON oldest.first_id = event.cal_entry_id
				WHERE event.cal_cln_calendar_id = ?)")
			->execute(array_merge($owner, array($calendar_id), $owner, array($calendar_id)));
		$db->prepare('UPDATE cal_entries SET cal_delete_time = now(), cal_update_time = now()
			WHERE cal_subject_type = ? AND cal_subject_id = ? AND cal_delete_time IS NULL AND cal_cln_calendar_id = ?')
			->execute(array_merge($owner, array($calendar_id)));
	}

	/** Hide one of the other sources, or show it again. */
	public static function saveSource(CalendarSubject $subject, string $key, bool $hidden): void {
		if (!isset(CalendarItemSourceRegistry::labels($subject)[$key])) {
			throw new CalendarException('That is not on your calendar.');
		}
		$pref = CalendarPreference::get_for($subject->getUserId());
		$pref->set_source_hidden($key, $hidden);
		$pref->set('cpr_update_time', gmdate('Y-m-d H:i:s'));
		$pref->save();
	}

	/** One of $live by id, or the answer a calendar that is not the member's gets. */
	public static function one(array $live, int $calendar_id): Calendar {
		if (!isset($live[$calendar_id])) {
			throw new CalendarException('Calendar not found.');
		}
		return $live[$calendar_id];
	}

	/**
	 * A name as it is stored, refused when it is empty or another of $live has
	 * it, whatever the letter case. $except is the calendar being renamed.
	 */
	public static function freeName(array $live, string $name, int $except = 0): string {
		$name = trim((string)preg_replace('/\s+/u', ' ', $name));
		if ($name === '') {
			throw new CalendarException('Give the calendar a name.');
		}
		if (mb_strlen($name) > Calendar::NAME_MAX_LENGTH) {
			throw new CalendarException('A calendar name can be at most ' . Calendar::NAME_MAX_LENGTH . ' characters long.');
		}
		foreach ($live as $id => $other) {
			if ($id !== $except && mb_strtolower((string)$other->get('cln_name')) === mb_strtolower($name)) {
				throw new CalendarException('You already have a calendar called ' . $other->get('cln_name') . '.');
			}
		}
		return $name;
	}

	/** The first color none of $live has; the first of all once each is taken. */
	private static function nextColor(array $live): string {
		$taken = array_map(function ($calendar) { return (string)$calendar->get('cln_color'); }, $live);
		$free = array_diff(array_keys(Calendar::COLORS), $taken);
		return $free ? reset($free) : array_key_first(Calendar::COLORS);
	}

	/**
	 * Run a change to the list while holding it. $work gets the calendars as
	 * they are once the hold is ours, read by a query of its own: the rows a
	 * waiting request gets from the lock itself lack what was added meanwhile.
	 */
	private static function change(CalendarSubject $subject, callable $work) {
		return DbConnector::transaction(function ($db) use ($subject, $work) {
			Calendar::defaultFor($subject);
			Calendar::lockFor($subject);
			return $work(Calendar::liveFor($subject), $db);
		});
	}
}
