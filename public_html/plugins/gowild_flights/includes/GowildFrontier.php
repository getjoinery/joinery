<?php
/**
 * GowildFrontier - the addresses of Frontier's public search pages and how to
 * read what they answer. Everything known about Frontier's site is here.
 *
 *   GetMarkets        every airport, and where each one is sold to (JSON)
 *   RetrieveSchedule  one route's days with no flights (JSON)
 *   InternalSelect    one route on one day; the page's script holds every
 *                     flight and its GoWild fare in a variable, FlightData
 *
 * A reader throws GowildUnreadable when the answer is not what it expects.
 *
 * @version 1.2.0 - from any airport, and the airports there are
 * @version 1.1.0 - the flights back, and when a flight lands
 * @version 1.0.0
 */
class GowildUnreadable extends RuntimeException {}

class GowildFrontier {
	const SITE = 'https://booking.flyfrontier.com';
	const FLIGHTS_VARIABLE = 'FlightData';

	/** Sold as domestic, with the domestic booking window: the day before. */
	const DOMESTIC = array('US', 'PR', 'VI');

	// Frontier names an airport's state and not its time zone. These are the
	// states that are not on Eastern time, and the airports not on their state's.
	const EASTERN = 'America/New_York';
	const ZONES = array(
		'America/Chicago'     => 'AL AR IA IL KS LA MN MO MS ND NE OK SD TN TX WI PNS VPS ECP',
		'America/Denver'      => 'CO ID MT NM UT WY ELP RAP',
		'America/Phoenix'     => 'AZ',
		'America/Los_Angeles' => 'CA NV OR WA',
		'America/Anchorage'   => 'AK',
		'Pacific/Honolulu'    => 'HI',
		'America/Puerto_Rico' => 'PR VI',
		self::EASTERN         => 'TYS CHA TRI',
	);

	public static function places_url(): string {
		return self::SITE . '/Resource/GetMarkets';
	}

	public static function schedule_url(string $from, string $to): string {
		return self::SITE . '/Flight/RetrieveSchedule?' . http_build_query(array(
			'calendarSelectableDays.Origin' => $from,
			'calendarSelectableDays.Destination' => $to,
		), '', '&', PHP_QUERY_RFC3986);
	}

	/** The search page itself, which a person can open to book. */
	public static function flights_url(string $from, string $to, string $date): string {
		return self::SITE . '/Flight/InternalSelect?' . http_build_query(array(
			'o1' => $from,
			'd1' => $to,
			'dd1' => gmdate('M d, Y', (int)strtotime($date . ' UTC')),
			'ADT' => 1,
			'mon' => 'true',
			'promo' => '',
		), '', '&', PHP_QUERY_RFC3986);
	}

	/** Today's date in a time zone. */
	public static function today(int $now, string $zone): string {
		return LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $now), 'UTC', $zone, 'Y-m-d');
	}

	/** Whether an answer is Frontier turning the reader away (its bot check, or a refusal). */
	public static function refused(array $page): bool {
		return in_array((int)$page['status'], array(401, 403, 429), true)
			|| preg_match('/captcha-delivery|<title>[^<]*(captcha|access denied)/i', (string)$page['start']) === 1;
	}

	/**
	 * The airports that can be a home: the ones flown from where the domestic
	 * booking window holds, by city.
	 *
	 * @return array[] code => {city, zone}
	 */
	public static function airports(?string $text): array {
		$data = self::json($text);
		$known = self::details($data);
		$airports = array();
		foreach ((array)($data['markets'] ?? array()) as $market) {
			$code = (string)($market['fromStation'] ?? '');
			$place = $known[$code] ?? null;
			if ($place === null || empty($market['toStations']) || !preg_match('/^[A-Z]{3}$/D', $code)
					|| !in_array($place['countryCode'] ?? '', self::DOMESTIC, true)) {
				continue;
			}
			$airports[$code] = array(
				'city' => mb_substr((string)($place['stationName'] ?? $code), 0, 100),
				'zone' => self::zone($code) ?? self::zone((string)(($place['stateCode'] ?? '') ?: $place['countryCode'])) ?? self::EASTERN,
			);
		}
		if (!$airports) {
			throw new GowildUnreadable('the list of destinations names no airport to fly from');
		}
		uasort($airports, function ($a, $b) { return strcasecmp($a['city'], $b['city']); });
		return $airports;
	}

	private static function zone(string $code): ?string {
		foreach (self::ZONES as $zone => $codes) {
			if (in_array($code, explode(' ', $codes), true)) {
				return $zone;
			}
		}
		return null;
	}

	/** What Frontier's list says about each airport, by code. */
	private static function details(array $data): array {
		$known = array();
		foreach ((array)($data['marketDetails'] ?? array()) as $place) {
			if (is_array($place) && isset($place['stationCode'])) {
				$known[(string)$place['stationCode']] = $place;
			}
		}
		return $known;
	}

	/**
	 * The airports sold to from one airport.
	 *
	 * @return array[] code => {city, region, international}
	 */
	public static function places(?string $text, string $from): array {
		$data = self::json($text);
		$known = self::details($data);
		$places = array();
		foreach ((array)($data['markets'] ?? array()) as $market) {
			if (($market['fromStation'] ?? null) !== $from) {
				continue;
			}
			foreach ((array)($market['toStations'] ?? array()) as $code) {
				$place = is_string($code) ? ($known[$code] ?? null) : null;
				if ($place === null || !preg_match('/^[A-Z]{3}$/', $code)) {
					continue;
				}
				$international = !in_array($place['countryCode'] ?? '', self::DOMESTIC, true);
				// "Mexico, United Mexican States" is Mexico to everybody.
				$country = explode(',', (string)($place['countryHeader'] ?? ''))[0];
				$places[$code] = array(
					'city' => mb_substr((string)($place['stationName'] ?? $code), 0, 100),
					'region' => mb_substr($international ? $country : (string)($place['state'] ?? ''), 0, 100),
					'international' => $international,
				);
			}
		}
		if (!$places) {
			throw new GowildUnreadable("Frontier lists no flights from $from");
		}
		return $places;
	}

	/** @return array {none: string[] days with no flights, last: ?string the last day on sale} */
	public static function schedule(?string $text): array {
		$calendar = self::json($text)['calendarSelectableDays'] ?? null;
		if (!is_array($calendar)) {
			throw new GowildUnreadable('the schedule has no calendar');
		}
		$none = array();
		foreach ((array)($calendar['disabledDates'] ?? array()) as $day) {
			if (is_string($day) && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $day, $m)) {
				$none[] = sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
			}
		}
		$last = (string)($calendar['lastAvailableDate'] ?? '');
		return array('none' => $none, 'last' => preg_match('/^2\d{3}-\d\d-\d\d/', $last) ? substr($last, 0, 10) : null);
	}

	/**
	 * One day's flights from one airport to another.
	 *
	 * @param ?string $written FlightData as the page writes it: JSON, HTML-encoded
	 * @return array {sold: int, last_leaves: ?int, flights: array[]}, where
	 *   flights are the ones with a GoWild seat, each {leaves, lands (Unix
	 *   times; lands is null when not given), leaves_at, arrives_at, days_later, stops: codes, numbers, price, seats:
	 *   ?int}; seats is null when Frontier gives no count.
	 */
	public static function flights(?string $written, string $from, string $to, string $date): array {
		$data = self::json($written === null ? null : html_entity_decode($written, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$out = array('sold' => 0, 'last_leaves' => null, 'flights' => array());
		$answered = false;
		foreach ((array)($data['journeys'] ?? array()) as $journey) {
			// Frontier may answer for another day when it has nothing on this one.
			if (!is_array($journey) || ($journey['departureStation'] ?? null) !== $from
					|| ($journey['arrivalStation'] ?? null) !== $to
					|| substr((string)($journey['departureDate'] ?? ''), 0, 10) !== $date) {
				continue;
			}
			$answered = true;
			foreach ((array)($journey['flights'] ?? array()) as $flight) {
				$legs = is_array($flight) ? array_values(array_filter((array)($flight['legs'] ?? array()), 'is_array')) : array();
				$leaves = $legs ? strtotime((string)($legs[0]['departureDateUtc'] ?? '')) : false;
				if ($leaves === false) {
					throw new GowildUnreadable('a flight has no departure time');
				}
				$out['sold']++;
				$out['last_leaves'] = max($leaves, (int)$out['last_leaves']);
				$price = $flight['goWildFare'] ?? null;
				if (empty($flight['isGoWildFareEnabled']) || !is_numeric($price) || $price <= 0) {
					continue;
				}
				$arrival = end($legs);
				$lands = strtotime((string)($arrival['arrivalDateUtc'] ?? ''));
				$out['flights'][] = array(
					'leaves' => $leaves,
					'lands' => $lands === false ? null : $lands,
					'leaves_at' => mb_substr((string)($legs[0]['departureDateFormatted'] ?? ''), 0, 10),
					'arrives_at' => mb_substr((string)($arrival['arrivalDateFormatted'] ?? ''), 0, 10),
					'days_later' => self::days_between($date, substr((string)($arrival['arrivalDate'] ?? ''), 0, 10)),
					'stops' => array_map(function ($leg) { return mb_substr((string)($leg['arrivalStation'] ?? ''), 0, 3); }, array_slice($legs, 0, -1)),
					'numbers' => array_map(function ($leg) { return (int)($leg['flightNumber'] ?? 0); }, $legs),
					'price' => round((float)$price, 2),
					'seats' => preg_match('/^\s*(\d+)/', (string)($flight['goWildFareSeatsRemaining'] ?? ''), $m) ? (int)$m[1] : null,
				);
			}
		}
		if (!$answered && !isset($data['journeys'])) {
			throw new GowildUnreadable('the flight page lists no journeys');
		}
		usort($out['flights'], function ($a, $b) { return $a['leaves'] <=> $b['leaves'] ?: $a['price'] <=> $b['price']; });
		return $out;
	}

	private static function days_between(string $from, string $to): int {
		$end = strtotime($to . ' UTC');
		if (strlen($to) !== 10 || $end === false) {
			return 0;
		}
		return max(0, min(3, intdiv($end - (int)strtotime($from . ' UTC'), 86400)));
	}

	private static function json(?string $text): array {
		$data = $text === null ? null : json_decode(preg_replace('/^\x{FEFF}/u', '', $text) ?? '', true);
		if (!is_array($data)) {
			throw new GowildUnreadable('the page does not hold the data it used to');
		}
		return $data;
	}
}
