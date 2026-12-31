<?php
/** @joinery-test
 * name: gowild_flights_search
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [plugins/gowild_flights/**.php]
 */
/**
 * The GoWild Search page: the options it takes, what it asks Frontier for, and
 * what it says when a search cannot be made. Frontier is a stand-in here; no
 * test reaches it.
 *
 * Run: php tests/run.php test-db --filter=gowild_flights_search
 *
 * @version 1.0.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
foreach (array('data/gowild_airports_class.php', 'data/gowild_destinations_class.php', 'includes/GowildFrontier.php', 'includes/GowildSweep.php', 'admin/logic/admin_gowild_search_logic.php') as $file) {
	require_once(PathHelper::getIncludePath('plugins/gowild_flights/' . $file));
}
$clear = function () {
	foreach (new MultiGowildAirport() as $row) { $row->permanent_delete(); }
	Setting::put('gowild_flights_home', 'PHL');
	Setting::put('gowild_flights_alternate_home', '');
};
$clear();
harness_defer($clear);

$asked = array();
$answer = array('value' => (string)file_get_contents(__DIR__ . '/fixtures/search_round.txt'));
$frontier = function (string $url, ?string $name) use (&$asked, &$answer): array {
	$asked[] = $url;
	return $answer + array('state' => 'ok', 'status' => 200, 'url' => $url, 'value' => null, 'start' => '', 'error' => null);
};
$now = strtotime('2026-12-31 20:00:00 UTC');
$page = function (array $input) use ($frontier, &$asked, $now): array {
	$asked = array();
	return admin_gowild_search_logic($input, $frontier, $now)->data;
};
$trip = array('search' => '1', 'trip' => 'round', 'pay' => 'dollars', 'from' => 'PHL', 'to' => 'MCO', 'leave' => '2027-01-12', 'return' => '2027-01-16',
	'adults' => '1', 'children' => '0', 'infants' => '0', 'promo' => '');

section('Before a search');
$empty = $page($trip);
check($empty['airports'] === array() && $empty['ways'] === null && $asked === array(), 'nothing is asked while the airports are not known');
foreach (GowildFrontier::airports((string)file_get_contents(__DIR__ . '/fixtures/places.json')) as $code => $airport) {
	$row = new GowildAirport(NULL);
	foreach (array('code' => $code, 'city' => $airport['city'], 'region' => $airport['region'], 'zone' => $airport['zone'], 'sold_to' => implode(' ', $airport['sold_to'])) as $field => $value) {
		$row->set('gwa_' . $field, $value);
	}
	$row->save();
}
$first = $page(array());
check($first['search'] === array('from' => 'PHL', 'to' => '', 'leave' => '', 'return' => '', 'adults' => 1, 'children' => array(), 'infants' => array(), 'promo' => '', 'miles' => false),
	'a round trip from the home airport for one adult, in dollars', json_encode($first['search']));
check($first['problems'] === array() && $first['ways'] === null && $asked === array(), 'opening the page asks nothing');
check($first['airports']['CUN']->label() === 'Cancun (CUN), Mexico' && $first['today'] === '2026-12-31', 'an airport by city and country');

section('A search');
$found = $page($trip);
check($asked === array('https://booking.flyfrontier.com/Flight/InternalSelect?o1=PHL&d1=MCO&dd1=2027-01-12&dd2=2027-01-16&r=true&ADT=1&umnr=false&mon=true&ftype=DD') && $found['url'] === $asked[0],
	'one read of Frontier\'s own search address, the one the page links to', json_encode($asked));
check(count($found['ways']) === 2 && count($found['ways'][0]['flights']) === 3 && $found['ways'][1]['from'] === 'MCO' && $found['ways'][1]['date'] === '2027-01-16' && count($found['ways'][1]['flights']) === 3,
	'the flights both ways');
$one = $page(array('trip' => 'oneway') + $trip);
check(count($one['ways']) === 1 && strpos($asked[0], 'dd2=') === false && $one['search']['return'] === null, 'one way, whatever the return field still says', $asked[0]);
$page(array('pay' => 'miles', 'adults' => '2', 'children' => '2', 'child_1' => '7', 'child_2' => '40', 'child_3' => '5', 'infants' => '1', 'infant_1' => '1', 'infant_2' => '1', 'promo' => ' SAVE20 ') + $trip);
check(strpos($asked[0], '&ADT=2&umnr=false&inl=1&loy=true&ftype=Miles&promo=SAVE20&ia=1&kids=7&kids=14') !== false && substr_count($asked[0], 'kids=') === 2,
	'by miles, a promo code, and the ages of as many as were chosen', $asked[0]);

section('What cannot be searched');
$refused = function (array $input, string $words) use ($page, $trip, &$asked): bool {
	$data = $page($input + $trip);
	return $asked === array() && $data['ways'] === null && strpos(implode(' ', $data['problems']), $words) !== false;
};
foreach (array(
	array(array('from' => ''), 'where to fly from'), array(array('to' => ''), 'where to fly to'), array(array('to' => array('MCO')), 'where to fly to'),
	array(array('from' => 'MCO', 'to' => 'PHL'), 'sells no flights from Orlando (MCO), Florida to Philadelphia'),
	array(array('leave' => ''), 'day to leave'), array(array('leave' => '2027-02-30'), 'day to leave'), array(array('leave' => '2026-12-30'), 'in the past'),
	array(array('return' => ''), 'day to return'), array(array('return' => '2027-01-11'), 'before the day to leave'),
	array(array('adults' => '5', 'children' => '5'), 'at most 9'), array(array('infants' => '2'), 'needs an adult'), array(array('promo' => 'A&loy=true'), 'letters and digits'),
) as list($input, $words)) {
	check($refused($input, $words), json_encode($input) . ': ' . $words . ', and Frontier is not asked');
}
check($page(array('return' => '2027-01-12') + $trip)['problems'] === array(), 'there and back on one day is a trip');

section('When Frontier or the Mac does not answer');
foreach (array(
	array(array('state' => 'unreachable', 'error' => 'timed out'), 'The Mac did not answer'),
	array(array('state' => 'failed', 'error' => 'no page'), 'could not be made'),
	array(array('status' => 403), 'turned the search away'),
	array(array('start' => '<script src="https://geo.captcha-delivery.com/c.js">'), 'turned the search away'),
	array(array('value' => 'x'), 'could not be read'),
) as list($answer, $words)) {
	$data = $page($trip);
	check($data['ways'] === null && $data['url'] === null && count($data['problems']) === 1 && strpos($data['problems'][0], $words) !== false, $words, json_encode($data['problems']));
}
$answer = array('value' => '{"journeys":[{"departureStation":"PHL","arrivalStation":"MCO","departureDate":"2027-01-12T00:00:00","flights":[]}]}');
$data = $page($trip);
check($data['problems'] === array() && $data['ways'][0]['flights'] === array() && $data['ways'][1]['flights'] === array(), 'a day with no flights is an answer');

harness_finish();
