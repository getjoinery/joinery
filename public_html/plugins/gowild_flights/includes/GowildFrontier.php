<?php
/**
 * GowildFrontier - the addresses of Frontier's public search pages and how to
 * read what they answer. Everything known about Frontier's site is here.
 *
 *   GetMarkets        every airport, and where each one is sold to (JSON)
 *   RetrieveSchedule  one route's days with no flights (JSON)
 *   InternalSelect    one route on one day; the page's script holds every
 *                     flight and its fares in a variable, FlightData; the same
 *                     address takes every option of Frontier's search form
 *
 * A reader throws GowildUnreadable when the answer is not what it expects.
 *
 * @version 1.3.0 - a search with every option, and every fare it brings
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

	/**
	 * A search with the options of Frontier's own form.
	 *
	 * @param array $search {from, to, leave: Y-m-d, return: ?Y-m-d for a round
	 *   trip, adults, children: ages, infants: ages, promo, miles: bool}
	 */
	public static function search_url(array $search): string {
		$options = array('o1' => $search['from'], 'd1' => $search['to'], 'dd1' => $search['leave']);
		if ($search['return'] !== null) {
			$options += array('dd2' => $search['return'], 'r' => 'true');
		}
		$options += array('ADT' => $search['adults'], 'umnr' => 'false');
		if ($search['infants']) {
			$options['inl'] = count($search['infants']);
		}
		$options += $search['miles'] ? array('loy' => 'true', 'ftype' => 'Miles') : array('mon' => 'true', 'ftype' => 'DD');
		if ($search['promo'] !== '') {
			$options['promo'] = $search['promo'];
		}
		$url = self::SITE . '/Flight/InternalSelect?' . http_build_query($options, '', '&', PHP_QUERY_RFC3986);
		foreach (array('ia' => $search['infants'], 'kids' => $search['children']) as $name => $ages) {   // once for each, by name
			foreach ($ages as $age) {
				$url .= "&$name=" . (int)$age;
			}
		}
		return $url;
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
	 * Every airport on the list, by city.
	 *
	 * @return array[] code => {city, region, international, zone: its time zone
	 *   when it can be a home airport, one flown from where the domestic booking
	 *   window holds; else null, sold_to: codes}
	 */
	public static function airports(?string $text): array {
		$data = self::json($text);
		$known = array();
		foreach ((array)($data['marketDetails'] ?? array()) as $place) {
			if (is_array($place) && is_string($place['stationCode'] ?? null) && preg_match('/^[A-Z]{3}$/D', $place['stationCode'])) {
				$known[$place['stationCode']] = $place;
			}
		}
		$sold = array();
		foreach ((array)($data['markets'] ?? array()) as $market) {
			$sold[(string)($market['fromStation'] ?? '')] = array_values(array_filter((array)($market['toStations'] ?? array()),
				function ($code) use ($known) { return is_string($code) && isset($known[$code]); }));
		}
		$airports = array();
		foreach ($known as $code => $place) {
			$domestic = in_array($place['countryCode'] ?? '', self::DOMESTIC, true);
			// "Mexico, United Mexican States" is Mexico to everybody.
			$country = explode(',', (string)($place['countryHeader'] ?? ''))[0];
			$airports[$code] = array(
				'city' => mb_substr((string)($place['stationName'] ?? $code), 0, 100),
				'region' => mb_substr($domestic ? (string)($place['state'] ?? '') : $country, 0, 100),
				'international' => !$domestic,
				'zone' => $domestic && !empty($sold[$code])
					? self::zone($code) ?? self::zone((string)(($place['stateCode'] ?? '') ?: $place['countryCode'])) ?? self::EASTERN : null,
				'sold_to' => $sold[$code] ?? array(),
			);
		}
		if (!array_filter(array_column($airports, 'zone'))) {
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

	/**
	 * The airports sold to from one airport.
	 *
	 * @param array[] $airports airports()'s answer
	 * @return array[] code => {city, region, international}
	 */
	public static function places(array $airports, string $from): array {
		$places = array();
		foreach ($airports[$from]['sold_to'] ?? array() as $code) {
			$places[$code] = array_intersect_key($airports[$code], array('city' => true, 'region' => true, 'international' => true));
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
	 * One day's flights from one airport to another, with the GoWild seats.
	 *
	 * @param ?string $written FlightData as the page writes it: JSON, HTML-encoded
	 * @return array {sold: int, last_leaves: ?int, flights: array[]}, where
	 *   flights are the ones with a GoWild seat, each as day() describes it and
	 *   with {price, seats: ?int}; seats is null when Frontier gives no count.
	 *   Soonest first.
	 */
	public static function flights(?string $written, string $from, string $to, string $date): array {
		$out = array('sold' => 0, 'last_leaves' => null, 'flights' => array());
		foreach (self::day($written, $from, $to, $date) as list($flight, $told)) {
			$out['sold']++;
			$out['last_leaves'] = max($flight['leaves'], (int)$out['last_leaves']);
			$gowild = self::gowild($told);
			if ($gowild !== null) {
				$out['flights'][] = $flight + $gowild;
			}
		}
		usort($out['flights'], function ($a, $b) { return $a['leaves'] <=> $b['leaves'] ?: $a['price'] <=> $b['price']; });
		return $out;
	}

	/**
	 * The same day's flights with every fare each is sold at, for one person, in
	 * the order Frontier lists them.
	 *
	 * @return array[] each as day() describes it, and {duration: "2 hrs 48 min",
	 *   gowild: ?{price, seats}, fares: basic, economy, premium and business =>
	 *   {price: dollars, den: ?dollars with Discount Den, miles: ?int}, or null
	 *   when it cannot be had}. In a search by miles, price is what is paid on
	 *   top of them, and there is no GoWild or Discount Den.
	 */
	public static function fares(?string $written, string $from, string $to, string $date): array {
		$flights = array();
		foreach (self::day($written, $from, $to, $date) as list($flight, $told, $by_miles)) {
			$amount = function (string $field) use ($told): ?float {
				$value = $told[$field] ?? null;
				return is_numeric($value) && $value > 0 ? round((float)$value, 2) : null;
			};
			$fares = array();
			foreach ($by_miles
				? array('basic' => null, 'economy' => 'milesBundleFareEcob', 'premium' => 'milesBundleFarePrem', 'business' => 'milesBundleFareBusi')
				: array('basic' => array('standardFare', 'discountDenFare'), 'economy' => array('basicEconomyFare', 'economyFare'),
					'premium' => array('basicPremiumFare', 'premiumFare'), 'business' => array('basicBusinessFare', 'businessFare')) as $name => $fields) {
				if ($by_miles) {
					// standardFare is miles here, a bundle's fare is the miles it adds, and milesFare is the taxes.
					$miles = $amount('standardFare');
					$adds = $fields === null ? 0.0 : $amount($fields);
					$fare = $miles === null || $adds === null ? null : array('price' => (float)$amount('milesFare'), 'den' => null, 'miles' => (int)($miles + $adds));
				} else {
					$price = $amount($fields[0]);
					$fare = $price === null ? null : array('price' => $price, 'den' => $amount($fields[1]), 'miles' => null);
				}
				$fares[$name] = $name === 'business' && empty($told['isBusinessAvailable']) ? null : $fare;
			}
			$flights[] = $flight + array('duration' => mb_substr(str_replace('day(s)', 'day', (string)($told['duration'] ?? '')), 0, 40),
				'gowild' => $by_miles ? null : self::gowild($told), 'fares' => $fares);
		}
		return $flights;
	}

	/** A flight's GoWild fare, when it has one. @return ?array {price, seats: ?int} */
	private static function gowild(array $told): ?array {
		$price = $told['goWildFare'] ?? null;
		if (empty($told['isGoWildFareEnabled']) || !is_numeric($price) || $price <= 0) {
			return null;
		}
		return array(
			'price' => round((float)$price, 2),
			'seats' => preg_match('/^\s*(\d+)/', (string)($told['goWildFareSeatsRemaining'] ?? ''), $m) ? (int)$m[1] : null,
		);
	}

	/**
	 * One day's flights one way, in the order the page has them.
	 *
	 * @return array[] each [{leaves, lands (Unix times; lands is null when not
	 *   given), leaves_at, arrives_at, days_later, stops: codes, numbers}, what
	 *   Frontier says of the flight, whether the search was by miles]
	 */
	private static function day(?string $written, string $from, string $to, string $date): array {
		$data = self::json($written === null ? null : html_entity_decode($written, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if (!isset($data['journeys'])) {
			throw new GowildUnreadable('the flight page lists no journeys');
		}
		$day = array();
		foreach ((array)$data['journeys'] as $journey) {
			// Frontier may answer for another day when it has nothing on this one.
			if (!is_array($journey) || ($journey['departureStation'] ?? null) !== $from
					|| ($journey['arrivalStation'] ?? null) !== $to
					|| substr((string)($journey['departureDate'] ?? ''), 0, 10) !== $date) {
				continue;
			}
			foreach ((array)($journey['flights'] ?? array()) as $told) {
				$legs = is_array($told) ? array_values(array_filter((array)($told['legs'] ?? array()), 'is_array')) : array();
				$leaves = $legs ? strtotime((string)($legs[0]['departureDateUtc'] ?? '')) : false;
				if ($leaves === false) {
					throw new GowildUnreadable('a flight has no departure time');
				}
				$arrival = end($legs);
				$lands = strtotime((string)($arrival['arrivalDateUtc'] ?? ''));
				$day[] = array(array(
					'leaves' => $leaves,
					'lands' => $lands === false ? null : $lands,
					'leaves_at' => mb_substr((string)($legs[0]['departureDateFormatted'] ?? ''), 0, 10),
					'arrives_at' => mb_substr((string)($arrival['arrivalDateFormatted'] ?? ''), 0, 10),
					'days_later' => self::days_between($date, substr((string)($arrival['arrivalDate'] ?? ''), 0, 10)),
					'stops' => array_map(function ($leg) { return mb_substr((string)($leg['arrivalStation'] ?? ''), 0, 3); }, array_slice($legs, 0, -1)),
					'numbers' => array_map(function ($leg) { return (int)($leg['flightNumber'] ?? 0); }, $legs),
				), $told, !empty($journey['isMilesBooking']));
			}
		}
		return $day;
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
