<?php
/**
 * GowildSweep - keeps the list of GoWild fares, one read of Frontier's site at
 * a time. Each step reads whatever is most overdue:
 *
 *   - the list of destinations, once a day;
 *   - every domestic destination, today and tomorrow (Frontier opens GoWild
 *     seats on them the day before);
 *   - every international destination, today and the ten days after it, leaving
 *     out the days its schedule says it does not fly.
 *
 * It stops itself, rather than trying again, when Frontier turns it away or
 * when reads keep failing: a person starts it again.
 *
 * @version 1.1.0 - domestic answers kept an hour, international ones six
 * @version 1.0.0
 */
class GowildSweep {
	const DOMESTIC_DAYS_AHEAD = 1;
	const INTERNATIONAL_DAYS_AHEAD = 10;

	// How old an answer may get before it is read again. Together they ask for
	// about three of the four reads a minute the task has, at the most.
	const DOMESTIC_SECONDS = 3600;
	const INTERNATIONAL_SECONDS = 6 * 3600;
	// A day with no flights at all is unlikely to gain one.
	const NO_FLIGHTS_FACTOR = 4;
	const PLACES_SECONDS = 86400;
	const SCHEDULE_SECONDS = 7 * 86400;

	const UP_TO_DATE = 'Everything is up to date.';

	const FAILURES_BEFORE_STOP = 5;
	const FAILURES_SETTING = 'gowild_flights_failures';

	/** @var callable fn(string $url, ?string $variable): array, PersonaBrowserClient::read_page()'s answer */
	private $read;
	private int $now;

	public function __construct(?callable $read = null, ?int $now = null) {
		$this->read = $read ?? array(new PersonaBrowserClient(), 'read_page');
		$this->now = $now ?? time();
	}

	/** One read, stored. @return array a scheduled task's result */
	public function step(): array {
		$this->prune();
		$next = $this->next();
		if ($next === null) {
			return self::result('success', self::UP_TO_DATE);
		}
		$destination = $next['destination'] ?? null;
		$code = $destination ? (string)$destination->get('gwd_code') : '';
		$date = $next['date'] ?? '';
		if ($next['read'] === 'places') {
			$what = 'the list of destinations';
			$page = ($this->read)(GowildFrontier::places_url(), null);
		} elseif ($next['read'] === 'schedule') {
			$what = "the schedule for $code";
			$page = ($this->read)(GowildFrontier::schedule_url($code), null);
		} else {
			$what = "$code on $date";
			$page = ($this->read)(GowildFrontier::flights_url($code, $date), GowildFrontier::FLIGHTS_VARIABLE);
		}

		// Nothing was asked of Frontier, so nothing is counted or marked as tried.
		if ($page['state'] === 'not_configured') {
			return self::result('skipped', 'The Persona Browser plugin has no address or token for the Mac.');
		}
		if ($page['state'] === 'unreachable') {
			return self::result('skipped', 'The Mac did not answer: ' . $page['error']);
		}
		if ($page['state'] === 'ok' && GowildFrontier::refused($page)) {
			return self::result('skipped', "Frontier turned the reader away (status {$page['status']}) at $what.", true);
		}

		try {
			if ($page['state'] !== 'ok') {
				throw new GowildUnreadable((string)$page['error']);
			}
			if ($next['read'] === 'places') {
				$found = $this->store_places(GowildFrontier::places($page['value'])) . ' destinations';
			} elseif ($next['read'] === 'schedule') {
				$this->store_schedule($destination, GowildFrontier::schedule($page['value']));
				$found = 'read';
			} else {
				$day = GowildFrontier::flights($page['value'], $code, $date);
				$this->store_flights($destination, $date, $day);
				$found = count($day['flights']) . ' of ' . $day['sold'] . ' flights have GoWild seats';
			}
		} catch (GowildUnreadable $e) {
			return $this->failed($next, $what, $e->getMessage());
		}
		$this->count_failures(0);
		return self::result('success', ucfirst($what) . ": $found.");
	}

	/** The days wanted for a destination, soonest first. */
	public function dates(bool $international): array {
		$dates = array();
		$today = (int)strtotime(GowildFrontier::today($this->now) . ' UTC');
		for ($i = 0; $i <= ($international ? self::INTERNATIONAL_DAYS_AHEAD : self::DOMESTIC_DAYS_AHEAD); $i++) {
			$dates[] = gmdate('Y-m-d', $today + $i * 86400);
		}
		return $dates;
	}

	/** What to read now, or null when nothing is due. */
	private function next(): ?array {
		$destinations = iterator_to_array(new MultiGowildDestination(array(), array('gwd_code' => 'ASC')), false);
		$listed = 0;
		foreach ($destinations as $destination) {
			$listed = max($listed, self::seconds($destination->get('gwd_listed_time')));
		}
		if ($this->now - $listed >= self::PLACES_SECONDS) {
			return array('read' => 'places');
		}

		$checks = self::checks_by_day();
		$best = null;
		$best_due = 1.0;
		foreach ($destinations as $destination) {
			$international = (bool)$destination->get('gwd_is_international');
			foreach ($this->dates($international) as $i => $date) {
				if ($international && !$destination->flies_on($date)) {
					continue;
				}
				// Among equals: a domestic city's two days, then the next city's;
				// abroad, every city's soonest day, then the next day.
				$due = $this->due($checks[$destination->key][$date] ?? null, $international) - ($international ? $i / 1000 : 0);
				if ($due > $best_due) {
					$best_due = $due;
					$best = array('read' => 'flights', 'destination' => $destination, 'date' => $date);
				}
			}
		}
		if ($best !== null && $best['destination']->get('gwd_is_international')
				&& $this->now - self::seconds($best['destination']->get('gwd_schedule_time')) >= self::SCHEDULE_SECONDS) {
			return array('read' => 'schedule', 'destination' => $best['destination']);
		}
		return $best;
	}

	/**
	 * How overdue a day's answer is: 1 is due now. A domestic day never read
	 * comes before everything; an international one takes its turn among the
	 * domestic days going stale, so filling in ten days does not hold those up.
	 */
	private function due(?GowildCheck $check, bool $international): float {
		if ($check === null || !$check->get('gwc_tried_time')) {
			return $international ? 1.5 : 1000.0;
		}
		$last = self::seconds($check->get('gwc_last_leaves_time'));
		if ($last > 0 && $last <= $this->now) {
			return 0.0;   // the day's last flight has left
		}
		$keep = $international ? self::INTERNATIONAL_SECONDS : self::DOMESTIC_SECONDS;
		if ($check->get('gwc_read_time') && (int)$check->get('gwc_flights_sold') === 0) {
			$keep *= self::NO_FLIGHTS_FACTOR;
		}
		return ($this->now - self::seconds($check->get('gwc_tried_time'))) / $keep;
	}

	/** @return array destination id => date => GowildCheck */
	public static function checks_by_day(): array {
		$checks = array();
		foreach (new MultiGowildCheck() as $check) {
			$checks[(int)$check->get('gwc_gwd_gowild_destination_id')][(string)$check->get('gwc_travel_date')] = $check;
		}
		return $checks;
	}

	/** A stored UTC time as Unix time; 0 for none. */
	public static function seconds($time): int {
		return $time ? (int)strtotime($time . ' UTC') : 0;
	}

	private function store_places(array $places): int {
		foreach (new MultiGowildDestination() as $row) {
			$code = (string)$row->get('gwd_code');
			if (!isset($places[$code])) {
				$row->permanent_delete();   // no longer sold; its checks go with it
				continue;
			}
			$this->store_place($row, $places[$code]);
			unset($places[$code]);
		}
		foreach ($places as $code => $place) {
			$row = new GowildDestination(NULL);
			$row->set('gwd_code', $code);
			$this->store_place($row, $place);
		}
		return count(new MultiGowildDestination());
	}

	private function store_place(GowildDestination $row, array $place): void {
		$row->set('gwd_city', $place['city']);
		$row->set('gwd_region', $place['region']);
		$row->set('gwd_is_international', $place['international']);
		$row->set('gwd_listed_time', $this->stamp());
		$row->save();
	}

	private function store_schedule(GowildDestination $destination, ?array $schedule): void {
		if ($schedule !== null) {
			$destination->set('gwd_schedule', json_encode($schedule));
		}
		$destination->set('gwd_schedule_time', $this->stamp());
		$destination->save();
	}

	/** @param ?array $day GowildFrontier::flights()'s answer; null records only the try */
	private function store_flights(GowildDestination $destination, string $date, ?array $day): void {
		$check = (new MultiGowildCheck(array('gwd_gowild_destination_id' => $destination->key, 'travel_date' => $date)))->first();
		if ($check === null) {
			$check = new GowildCheck(NULL);
			$check->set('gwc_gwd_gowild_destination_id', $destination->key);
			$check->set('gwc_travel_date', $date);
		}
		$check->set('gwc_tried_time', $this->stamp());
		if ($day !== null) {
			$check->set('gwc_read_time', $this->stamp());
			$check->set('gwc_flights', json_encode($day['flights']));
			$check->set('gwc_flights_sold', $day['sold']);
			$check->set('gwc_last_leaves_time', $day['last_leaves'] === null ? null : gmdate('Y-m-d H:i:s', $day['last_leaves']));
		}
		$check->save();
	}

	/**
	 * A read that brought nothing usable. What was tried goes to the back of
	 * the line, keeping the answer it had, and enough of these in a row stop
	 * the task: Frontier has changed its pages, or something else is broken.
	 */
	private function failed(array $next, string $what, string $why): array {
		if ($next['read'] === 'schedule') {
			$this->store_schedule($next['destination'], null);
		} elseif ($next['read'] === 'flights') {
			$this->store_flights($next['destination'], $next['date'], null);
		}
		$failures = 1 + (int)Globalvars::get_instance()->get_setting(self::FAILURES_SETTING, true, true);
		$stop = $failures >= self::FAILURES_BEFORE_STOP;
		$this->count_failures($stop ? 0 : $failures);
		return self::result('skipped', $stop
			? "$failures reads in a row brought nothing usable. The last was $what: $why."
			: ucfirst($what) . " could not be read: $why.", $stop);
	}

	private function count_failures(int $count): void {
		if ((int)Globalvars::get_instance()->get_setting(self::FAILURES_SETTING, true, true) !== $count) {
			Setting::put(self::FAILURES_SETTING, (string)$count);
		}
	}

	/** Days that are over. */
	private function prune(): void {
		foreach (new MultiGowildCheck(array('before_date' => GowildFrontier::today($this->now))) as $check) {
			$check->permanent_delete();
		}
	}

	private function stamp(): string {
		return gmdate('Y-m-d H:i:s', $this->now);
	}

	private static function result(string $status, string $message, bool $stop = false): array {
		return array('status' => $status, 'message' => $message, 'deactivate' => $stop, 'run_chain' => false);
	}
}
