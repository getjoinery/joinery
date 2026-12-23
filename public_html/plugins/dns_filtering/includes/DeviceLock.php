<?php
/**
 * The 'only on Sundays' lock of a device (sdd_allow_device_edits off): on a day
 * the lock is closed, its member may make the device stricter and not looser.
 *
 * refuses() is the one place that decides. Every action that can change a device,
 * a schedule or a rule asks it before it writes anything, with what the change
 * touches as it is and as it would be, and the pages ask it what to offer. A
 * change that is partly looser is refused whole.
 *
 * A change is two arrays, before and after, of the same parts. A part that is in
 * neither is not changed:
 *   'active'   => bool      the device exists and filters
 *   'any_day'  => bool      the lock is off
 *   'timezone' => string
 *   'schedule' => array     'days' (mon..sun), 'start' and 'end' (HH:MM)
 *   'rules'    => array     name => 0 (block) or 1 (allow); a name that is missing has no rule
 *
 * @version 1.0
 */
class DeviceLock {

	/** What a member is told, by the server when it refuses and by the pages beside what they leave out. */
	const MESSAGE = 'Changes that loosen this device open again on Sunday.';

	const DAYS = array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun');

	/**
	 * Whether the lock is closed to this person today. It holds the device's own
	 * member; staff who may write another member's device are not held.
	 */
	public static function holds(SdDevice $device, $session): bool {
		return (int)$device->get('sdd_usr_user_id') === (int)$session->get_user_id()
			&& !$device->are_filters_editable();
	}

	/** Whether this change must wait for a day the lock is open. */
	public static function refuses(SdDevice $device, $session, array $before, array $after): bool {
		return self::holds($device, $session) && self::loosens($before, $after);
	}

	/** Whether any part of a change leaves the device filtering less than before. */
	private static function loosens(array $before, array $after): bool {
		if (!empty($before['active']) && empty($after['active'])) {
			return true;
		}
		if (empty($before['any_day']) && !empty($after['any_day'])) {
			return true;
		}
		if (($before['timezone'] ?? '') !== ($after['timezone'] ?? '')) {
			return true;   // it moves every hour a schedule runs, and Sunday itself
		}

		$rules_before = $before['rules'] ?? array();
		$rules_after = $after['rules'] ?? array();
		foreach ($rules_before + $rules_after as $name => $action) {
			if (self::strictness($rules_after, $name) < self::strictness($rules_before, $name)) {
				return true;
			}
		}

		$covered_before = self::covered($before['schedule'] ?? array());
		$covered_after = self::covered($after['schedule'] ?? array());
		if (array_diff_key($covered_before, $covered_after)) {
			return true;
		}
		// More hours are stricter, unless an Allow rule runs in them too.
		return array_diff_key($covered_after, $covered_before)
			&& array_filter($rules_after, function ($action) { return $action !== 0; });
	}

	/** Block is stricter than no rule, and no rule than Allow. */
	private static function strictness(array $rules, $name): int {
		if (!array_key_exists($name, $rules)) {
			return 1;
		}
		return $rules[$name] === 0 ? 2 : 0;
	}

	/**
	 * The minutes of a week a schedule runs, counted from Monday 00:00, as keys.
	 * None when a day or a time is missing: such a schedule never runs. One that
	 * ends before it starts runs into the next day, as the DNS server reads it.
	 */
	public static function covered(array $schedule): array {
		$start = self::minuteOfDay($schedule['start'] ?? '');
		$end = self::minuteOfDay($schedule['end'] ?? '');
		$days = array_intersect(self::DAYS, (array)($schedule['days'] ?? array()));
		if ($start === null || $end === null) {
			return array();
		}
		if ($end < $start) {
			$end += 1440;
		}
		$covered = array();
		foreach (array_keys($days) as $day) {
			for ($minute = $start; $minute < $end; $minute++) {
				$covered[($day * 1440 + $minute) % 10080] = true;
			}
		}
		return $covered;
	}

	/** The minute of the day an 'HH:MM' names, or null when it names none. */
	public static function minuteOfDay($time): ?int {
		return is_string($time) && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m) ? $m[1] * 60 + $m[2] : null;
	}

}
?>
