<?php
/** @joinery-test
 * name: gowild_flights_reader
 * tier: safe
 * env: any
 * needs: []
 * covers: [plugins/gowild_flights/includes/GowildFrontier.php]
 */
/**
 * Reading Frontier's three answers (GowildFrontier), from samples cut down from
 * real replies of 2026-12-28 and 2026-12-31 (tests/fixtures).
 *
 * Run: php tests/run.php safe --filter=gowild_flights_reader
 *
 * @version 1.3.0 - a search with every option, and every fare
 * @version 1.2.0 - from any airport
 * @version 1.1.0 - the way back
 * @version 1.0.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/gowild_flights/includes/GowildFrontier.php'));

$sample = function (string $name): string { return (string)file_get_contents(__DIR__ . '/fixtures/' . $name); };
$unreadable = function (callable $read): bool {
	try { $read(); } catch (GowildUnreadable $e) { return true; }
	return false;
};

section('Addresses');
check(GowildFrontier::flights_url('PHL', 'CUN', '2027-01-07') === 'https://booking.flyfrontier.com/Flight/InternalSelect?o1=PHL&d1=CUN&dd1=Jan%2007%2C%202027&ADT=1&mon=true&promo=',
	'a search page', GowildFrontier::flights_url('PHL', 'CUN', '2027-01-07'));
check(strpos(GowildFrontier::schedule_url('PHL', 'CUN'), 'Origin=PHL&calendarSelectableDays.Destination=CUN') !== false, 'a schedule', GowildFrontier::schedule_url('PHL', 'CUN'));
$search = array('from' => 'PHL', 'to' => 'MCO', 'leave' => '2027-01-12', 'return' => null, 'adults' => 1, 'children' => array(), 'infants' => array(), 'promo' => '', 'miles' => false);
$site = 'https://booking.flyfrontier.com/Flight/InternalSelect?o1=PHL&d1=MCO&dd1=2027-01-12';
check(GowildFrontier::search_url($search) === $site . '&ADT=1&umnr=false&mon=true&ftype=DD', 'a search one way', GowildFrontier::search_url($search));
$every = array('return' => '2027-01-16', 'adults' => 2, 'children' => array(7, 0), 'infants' => array(1, 0), 'promo' => 'SAVE20', 'miles' => true) + $search;
check(GowildFrontier::search_url($every) === $site . '&dd2=2027-01-16&r=true&ADT=2&umnr=false&inl=2&loy=true&ftype=Miles&promo=SAVE20&ia=1&ia=0&kids=7&kids=0', 'one with every option', GowildFrontier::search_url($every));
check(GowildFrontier::today(strtotime('2026-12-29 04:59:00 UTC'), 'America/New_York') === '2026-12-28' && GowildFrontier::today(strtotime('2026-12-29 05:00:00 UTC'), 'America/New_York') === '2026-12-29',
	'the day turns at midnight where the flights leave');

section('Destinations');
$airports = GowildFrontier::airports($sample('places.json'));
$places = GowildFrontier::places($airports, 'PHL');
$codes = array_keys($places);
sort($codes);
check($codes === array('ATL', 'CUN', 'MCO', 'SJU'), 'the ones sold from Philadelphia', implode(' ', $codes));
check($places['MCO'] === array('city' => 'Orlando', 'region' => 'Florida', 'international' => false), 'a domestic one', json_encode($places['MCO']));
check($places['CUN'] === array('city' => 'Cancun', 'region' => 'Mexico', 'international' => true), 'an international one', json_encode($places['CUN']));
check($places['SJU']['international'] === false, 'Puerto Rico is domestic');
check($unreadable(function () use ($airports) { GowildFrontier::places($airports, 'CUN'); }), 'an airport nothing is sold from is not taken as one with no destinations');

section('Airports');
check(array_keys($airports) === array('ATL', 'CUN', 'MCO', 'PHL', 'SJU'), 'every one on the list, by city', json_encode(array_keys($airports)));
check($airports['PHL'] === array('city' => 'Philadelphia', 'region' => 'Pennsylvania', 'international' => false, 'zone' => 'America/New_York', 'sold_to' => array('ATL', 'CUN', 'MCO', 'SJU')),
	'one, with where it is sold to', json_encode($airports['PHL']));
check(array_keys(array_filter($airports, function ($airport) { return $airport['zone'] !== null; })) === array('ATL', 'PHL'), 'the ones flown from can be home');
$zone = function (string $code, string $state, string $country = 'US', array $to = array('ATL')) {
	$text = json_encode(array('marketDetails' => array(array('stationCode' => $code, 'stationName' => 'City', 'stateCode' => $state, 'countryCode' => $country),
		array('stationCode' => 'ATL', 'stationName' => 'Atlanta', 'stateCode' => 'GA', 'countryCode' => 'US')),
		'markets' => array(array('fromStation' => $code, 'toStations' => $to), array('fromStation' => 'ATL', 'toStations' => array($code)))));
	return GowildFrontier::airports($text)[$code]['zone'] ?? null;
};
$zones = array($zone('DEN', 'CO'), $zone('ELP', 'TX'), $zone('DFW', 'TX'), $zone('PNS', 'FL'), $zone('PHX', 'AZ'), $zone('SEA', 'WA'), $zone('SJU', '', 'PR'), $zone('EWR', 'NJ'));
check($zones === array('America/Denver', 'America/Denver', 'America/Chicago', 'America/Chicago', 'America/Phoenix', 'America/Los_Angeles', 'America/Puerto_Rico', 'America/New_York'),
	'each with its time zone, by its state or its own', json_encode($zones));
foreach (array_keys(GowildFrontier::ZONES) as $name) { check(in_array($name, DateTimeZone::listIdentifiers(), true), "$name is a time zone"); }
check($zone('CUN', '', 'MX') === null && $zone('PBI', 'FL', 'US', array()) === null, 'one abroad cannot be home, nor one with no flights');
check($unreadable(function () { GowildFrontier::airports('{"markets":[]}'); }), 'a list with none is not taken as an empty one');

section('A schedule');
$schedule = GowildFrontier::schedule($sample('schedule.json'));
check($schedule['none'][0] === '2027-01-05' && $schedule['last'] === '2027-08-16', 'the days with no flights and the last day', json_encode($schedule));

section('A day of flights');
$day = GowildFrontier::flights($sample('flights_mco.txt'), 'PHL', 'MCO', '2026-12-29');
check($day['sold'] === 4 && count($day['flights']) === 2, 'four flights, two with GoWild seats', json_encode($day));
check($day['last_leaves'] === strtotime('2026-12-30 03:20:00 UTC'), 'when the last one leaves');
check($day['flights'][0] == array('leaves' => strtotime('2026-12-29 11:32:00 UTC'), 'lands' => strtotime('2026-12-29 18:45:00 UTC'), 'leaves_at' => '6:32 AM', 'arrives_at' => '1:45 PM', 'days_later' => 0,
	'stops' => array('ATL'), 'numbers' => $day['flights'][0]['numbers'], 'price' => 227.19, 'seats' => null) && count($day['flights'][0]['numbers']) === 2,
	'a flight, with no seat count given', json_encode($day['flights'][0]));
check($day['flights'][1]['days_later'] === 1, 'one that lands after midnight');
$seats = GowildFrontier::flights($sample('flights_las_from_den.txt'), 'DEN', 'LAS', '2026-12-30');
check(array_column($seats['flights'], 'seats') === array(3, 1, 3), 'the seats left where Frontier says', json_encode(array_column($seats['flights'], 'seats')));
$other = GowildFrontier::flights($sample('flights_mco.txt'), 'PHL', 'MCO', '2026-12-30');
check($other === array('sold' => 0, 'last_leaves' => null, 'flights' => array()), 'an answer for another day counts for nothing');

check(GowildFrontier::flights($sample('flights_las_from_den.txt'), 'LAS', 'DEN', '2026-12-30')['sold'] === 0, 'one way is not taken for the other');

section('A search, with every fare');
$out = GowildFrontier::fares($sample('search_round.txt'), 'PHL', 'MCO', '2027-01-12');
$back = GowildFrontier::fares($sample('search_round.txt'), 'MCO', 'PHL', '2027-01-16');
check(count($out) === 3 && count($back) === 3 && $out[0]['leaves_at'] === '5:06 AM' && $back[0]['leaves_at'] === '6:00 AM', 'both ways of a round trip, each its own', json_encode(array(count($out), count($back))));
check($out[0]['fares'] === array(
	'basic' => array('price' => 102.48, 'den' => 97.48, 'miles' => null), 'economy' => array('price' => 147.48, 'den' => 133.48, 'miles' => null),
	'premium' => array('price' => 177.48, 'den' => 163.48, 'miles' => null), 'business' => array('price' => 227.48, 'den' => 222.48, 'miles' => null)),
	'the four fares, with and without Discount Den', json_encode($out[0]['fares']));
check($out[0]['gowild'] === array('price' => 38.99, 'seats' => null) && $out[2]['gowild'] === null, 'the GoWild fare, where there is one', json_encode(array_column($out, 'gowild')));
check($back[2]['gowild'] === array('price' => 73.39, 'seats' => 2), 'and the seats left', json_encode($back[2]['gowild']));
check($out[1]['fares']['business'] === null && $out[1]['fares']['premium'] !== null, 'Business has a price even where it cannot be had: it is left out');
check($out[2]['stops'] === array('SJU') && $out[2]['days_later'] === 1 && $out[2]['duration'] === '1 day 7 hrs 12 min', 'a stop, and the time it takes', json_encode($out[2]));
$miles = GowildFrontier::fares($sample('search_miles.txt'), 'PHL', 'MCO', '2027-01-12');
check(array_column($miles[0]['fares'], 'miles') === array(10000, 12000, 14000, 18000) && array_unique(array_column($miles[0]['fares'], 'price')) === array(5.6) && $miles[0]['gowild'] === null,
	'by miles: what Frontier shows, 10,000 to 18,000 and $5.60', json_encode($miles[0]['fares']));
check($miles[1]['fares']['business'] === null && $miles[2]['fares']['basic'] === array('price' => 11.2, 'den' => null, 'miles' => 10000), 'and there too Business can be missing', json_encode($miles[1]['fares']));
check(GowildFrontier::fares('{"journeys":[{"departureStation":"PHL","arrivalStation":"SJO","departureDate":"2027-01-05T00:00:00","flights":[]}]}', 'PHL', 'SJO', '2027-01-05') === array(), 'a day with no flights');

section('Not an answer');
foreach (array('no variable' => null, 'not JSON' => 'x', 'no journeys' => '{}') as $what => $text) {
	check($unreadable(function () use ($text) { GowildFrontier::fares($text, 'PHL', 'MCO', '2026-12-29'); }), $what . ', in a search');
	check($unreadable(function () use ($text) { GowildFrontier::flights($text, 'PHL', 'MCO', '2026-12-29'); }), $what);
}
$page = array('status' => 200, 'start' => '<html><title>Select | Frontier Airlines</title>');
check(!GowildFrontier::refused($page), 'an ordinary page is not a refusal');
foreach (array(array('status' => 403), array('status' => 429), array('start' => '<script src="https://geo.captcha-delivery.com/c.js">'),
		array('start' => '<title>Access Denied</title>')) as $turned_away) {
	check(GowildFrontier::refused($turned_away + $page), 'a refusal: ' . json_encode($turned_away, JSON_UNESCAPED_SLASHES));
}
harness_finish();
