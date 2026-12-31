<?php
/**
 * GoWild Search page logic: one search of Frontier's site with the options of
 * its own form, made while the page loads and kept nowhere. The Mac opens one
 * page at a time, so a search waits for the checking's read to be over, and the
 * other way round.
 *
 * @version 1.0.0
 */

/** The most travelers Frontier's form takes, lap infants aside; and the oldest child and lap infant. */
const GOWILD_SEARCH_TRAVELERS = 9;
const GOWILD_SEARCH_CHILD_AGE = 14;
const GOWILD_SEARCH_INFANT_AGE = 1;

/** @param ?callable $read fn(string $url, ?string $variable): array, PersonaBrowserClient::read_page() unless a test says otherwise */
function admin_gowild_search_logic(array $input, ?callable $read = null, ?int $now = null): LogicResult {
	$airports = MultiGowildAirport::by_code();
	$client = new PersonaBrowserClient();
	$configured = $read !== null || $client->is_configured();
	$search = gowild_search_options($input, (string)(array_key_first(GowildSweep::homes()) ?? ''));
	$origin = $airports[$search['from']] ?? null;
	$today = GowildFrontier::today($now ?? time(), (string)($origin ? $origin->get('gwa_zone') : '') ?: GowildFrontier::EASTERN);

	$problems = array();
	$ways = null;   // null until something was found out
	if (!empty($input['search']) && $airports) {
		$problems = gowild_search_problems($search, $airports, $today);
		if (!$problems && $configured) {
			$page = ($read ?? array($client, 'read_page'))(GowildFrontier::search_url($search), GowildFrontier::FLIGHTS_VARIABLE);
			try {
				$ways = gowild_search_ways($search, $page);
			} catch (GowildUnreadable $e) {
				$problems[] = $e->getMessage();
			}
		}
	}

	return LogicResult::render(array(
		'session'    => SessionControl::get_instance(),
		'configured' => $configured,
		'airports'   => $airports,
		'search'     => $search,
		'today'      => $today,
		'problems'   => $problems,
		'ways'       => $ways,
		'url'        => $ways === null ? null : GowildFrontier::search_url($search),
	));
}

/**
 * The options chosen, or the form's own to begin with: a round trip from the
 * home airport for one adult, in dollars.
 *
 * @return array what GowildFrontier::search_url() takes
 */
function gowild_search_options(array $input, string $home): array {
	$text = function (string $name, string $default = '') use ($input): string {
		return is_string($input[$name] ?? null) ? trim($input[$name]) : $default;
	};
	$ages = function (string $each, string $how_many, int $most, int $oldest) use ($text): array {
		$ages = array();
		for ($i = 1; $i <= min($most, (int)$text($how_many)); $i++) {
			$ages[] = max(0, min($oldest, (int)$text($each . '_' . $i)));
		}
		return $ages;
	};
	return array(
		'from'     => $text('from', $home),
		'to'       => $text('to'),
		'leave'    => $text('leave'),
		'return'   => $text('trip', 'round') === 'round' ? $text('return') : null,
		'adults'   => max(1, min(GOWILD_SEARCH_TRAVELERS, (int)$text('adults', '1'))),
		'children' => $ages('child', 'children', GOWILD_SEARCH_TRAVELERS - 1, GOWILD_SEARCH_CHILD_AGE),
		'infants'  => $ages('infant', 'infants', GOWILD_SEARCH_TRAVELERS, GOWILD_SEARCH_INFANT_AGE),
		'promo'    => $text('promo'),
		'miles'    => $text('pay') === 'miles',
	);
}

/** What stops a search from being made. @param GowildAirport[] $airports by code @return string[] */
function gowild_search_problems(array $search, array $airports, string $today): array {
	$is_day = function (string $date): bool {
		return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	};
	$from = $airports[$search['from']] ?? null;
	$to = $airports[$search['to']] ?? null;
	$problems = array();
	if ($from === null) {
		$problems[] = 'Choose where to fly from.';
	}
	if ($to === null) {
		$problems[] = 'Choose where to fly to.';
	} elseif ($from !== null && !in_array($search['to'], $from->sold_to(), true)) {
		$problems[] = 'Frontier sells no flights from ' . $from->label() . ' to ' . $to->label() . '.';
	}
	if (!$is_day($search['leave'])) {
		$problems[] = 'Choose the day to leave.';
	} elseif ($search['leave'] < $today) {
		$problems[] = 'The day to leave is in the past.';
	}
	if ($search['return'] !== null && !$is_day($search['return'])) {
		$problems[] = 'Choose the day to return, or a one-way trip.';
	} elseif ($search['return'] !== null && $search['return'] < $search['leave']) {
		$problems[] = 'The return is before the day to leave.';
	}
	if ($search['adults'] + count($search['children']) > GOWILD_SEARCH_TRAVELERS) {
		$problems[] = 'Frontier takes at most ' . GOWILD_SEARCH_TRAVELERS . ' adults and children in one search.';
	}
	if (count($search['infants']) > $search['adults']) {
		$problems[] = 'Each lap infant needs an adult.';
	}
	if (!preg_match('/^[A-Za-z0-9]{0,30}$/D', $search['promo'])) {
		$problems[] = 'A promo code is letters and digits only.';
	}
	return $problems;
}

/**
 * What the search brought, or a GowildUnreadable that says in a sentence why
 * it brought nothing.
 *
 * @return array[] one or two of {from, to, date, flights: GowildFrontier::fares()}
 */
function gowild_search_ways(array $search, array $page): array {
	if ($page['state'] === 'unreachable') {
		throw new GowildUnreadable('The Mac did not answer, so nothing was searched. ' . $page['error']);
	}
	if ($page['state'] === 'ok' && GowildFrontier::refused($page)) {
		throw new GowildUnreadable("Frontier turned the search away (status {$page['status']}). Try again later, or search on its own site.");
	}
	if ($page['state'] !== 'ok') {
		throw new GowildUnreadable('The search could not be made: ' . $page['error']);
	}
	$ways = array(array('from' => $search['from'], 'to' => $search['to'], 'date' => $search['leave']));
	if ($search['return'] !== null) {
		$ways[] = array('from' => $search['to'], 'to' => $search['from'], 'date' => $search['return']);
	}
	foreach ($ways as &$way) {
		try {
			$way['flights'] = GowildFrontier::fares($page['value'], $way['from'], $way['to'], $way['date']);
		} catch (GowildUnreadable $e) {
			throw new GowildUnreadable("Frontier's answer could not be read: " . $e->getMessage() . '.');
		}
	}
	return $ways;
}
