<?php
/** @joinery-test
 * name: gowild_flights_sweep
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [plugins/gowild_flights/**.php]
 */
/**
 * What GowildSweep reads and when, what it stores, when it stops, and the
 * lists the page makes of it. Frontier is a stand-in here; no test reaches it.
 *
 * Run: php tests/run.php test-db --filter=gowild_flights_sweep
 *
 * @version 1.4.0 - every airport on the list is kept
 * @version 1.3.0 - more than one home airport
 * @version 1.2.0 - flights over a price are hidden
 * @version 1.1.0 - the flights back
 * @version 1.0.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
foreach (array('data/gowild_airports_class.php', 'data/gowild_destinations_class.php', 'data/gowild_checks_class.php', 'includes/GowildFrontier.php', 'includes/GowildSweep.php') as $file) {
	require_once(PathHelper::getIncludePath('plugins/gowild_flights/' . $file));
}
$clear = function () {
	foreach (new MultiGowildDestination() as $row) { $row->permanent_delete(); }
	foreach (new MultiGowildAirport() as $row) { $row->permanent_delete(); }
	Setting::put(GowildSweep::FAILURES_SETTING, '0');
	Setting::put('gowild_flights_max_price', '');
	Setting::put('gowild_flights_home', 'PHL');
	Setting::put('gowild_flights_alternate_home', '');
};
$clear();
harness_defer($clear);

// ---- the stand-in -----------------------------------------------------------
$places = (string)file_get_contents(__DIR__ . '/fixtures/places.json');
$back_leaves = '23:30:00';   // and each day's one flight back, or any to Philadelphia
$schedule = (string)file_get_contents(__DIR__ . '/fixtures/schedule.json');
$asked = array();
$answer = null;         // set to answer every read the same way
$leaves = '23:00:00';   // when each day's one flight leaves, UTC
$frontier = function (string $url, ?string $name) use (&$asked, &$answer, &$places, &$leaves, &$back_leaves, &$schedule): array {
	parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
	$page = array('state' => 'ok', 'status' => 200, 'url' => $url, 'value' => null, 'start' => '', 'error' => null);
	if (strpos($url, 'GetMarkets')) { $asked[] = 'places'; $page['value'] = $places; }
	elseif (strpos($url, 'RetrieveSchedule')) { $asked[] = 'schedule'; $page['value'] = $schedule; }
	else {
		$date = gmdate('Y-m-d', strtotime($q['dd1'] . ' UTC'));
		$home = $q['d1'] === 'PHL';
		$asked[] = $q['o1'] . '-' . $q['d1'] . ' ' . $date;
		$off = strtotime($date . ' ' . ($home ? $back_leaves : $leaves) . ' UTC');
		$leg = array('departureDateUtc' => gmdate('Y-m-d\TH:i:s\Z', $off), 'arrivalDateUtc' => gmdate('Y-m-d\TH:i:s\Z', $off + 7200), 'departureDateFormatted' => '6:00 PM', 'arrivalDate' => "{$date}T21:00:00",
			'arrivalDateFormatted' => '9:00 PM', 'arrivalStation' => $q['d1'], 'flightNumber' => 1);
		$page['value'] = htmlspecialchars(json_encode(array('journeys' => array(array('departureStation' => $q['o1'], 'arrivalStation' => $q['d1'],
			'departureDate' => "{$date}T00:00:00", 'flights' => array(array('isGoWildFareEnabled' => true, 'goWildFare' => $q['d1'] === 'ATL' ? 15.41 : 40, 'legs' => array($leg))))))));
	}
	return $answer === null ? $page : $answer + $page;
};
$step = function (int $now) use ($frontier): array { return (new GowildSweep($frontier, $now))->step(); };
$drain = function (int $now) use ($step, &$asked): array {
	$asked = array();
	for ($i = 0; $i < 60 && $step($now)['message'] !== GowildSweep::UP_TO_DATE; $i++);
	return $asked;
};
$check_of = function (string $code, string $date): ?GowildCheck {
	return (new MultiGowildCheck(array('gwd_gowild_destination_id' => GowildDestination::GetByColumn('gwd_code', 'PHL-' . $code)->key, 'travel_date' => $date)))->first();
};
$now = strtotime('2026-12-29 02:00:00 UTC');   // 9 PM on the 28th in Philadelphia
$hour = 3600;

section('The first pass');
$leaves = '23:00:00';
$order = $drain($now);
check($order[0] === 'places', 'the destinations come first');
check(array_slice($order, 1, 6) === array('PHL-ATL 2026-12-28', 'PHL-ATL 2026-12-29', 'PHL-MCO 2026-12-28', 'PHL-MCO 2026-12-29', 'PHL-SJU 2026-12-28', 'PHL-SJU 2026-12-29'),
	'then today and tomorrow for each domestic city', json_encode(array_slice($order, 1, 6)));
check($order[7] === 'schedule', 'then the international schedule, before any of its days');
$abroad = array_slice($order, 8);
check($abroad[0] === 'PHL-CUN 2026-12-28' && end($abroad) === 'PHL-CUN 2027-01-07', 'then today to ten days ahead', json_encode($abroad));
check(count($abroad) === 9 && !array_intersect(array('PHL-CUN 2027-01-05', 'PHL-CUN 2027-01-06'), $abroad), 'without the days it does not fly');
$check = $check_of('ATL', '2026-12-29');
check((float)$check->get_json_decoded('gwc_flights')[0]['price'] === 15.41 && (int)$check->get('gwc_flights_sold') === 1, 'the fares are stored');
check(count(new MultiGowildCheck()) === 15, 'one row for each destination and day');
$airports = MultiGowildAirport::by_code();
check(array_keys($airports) === array('ATL', 'CUN', 'MCO', 'PHL', 'SJU') && $airports['PHL']->sold_to() === array('ATL', 'CUN', 'MCO', 'SJU') && $airports['CUN']->sold_to() === array(),
	'and one for each airport on the list, with where it is sold to', json_encode(array_keys($airports)));
foreach ($airports as $code => $airport) { if ($code !== 'PHL') { $airport->permanent_delete(); } }
$extra = new GowildAirport(NULL);
$extra->set('gwa_code', 'ZZZ'); $extra->set('gwa_city', 'Nowhere'); $extra->save();
check($drain($now) === array(), 'some missing is not a reason to read the list again');
foreach (new MultiGowildAirport() as $airport) { $airport->permanent_delete(); }
check($drain($now) === array('places') && array_keys(MultiGowildAirport::by_code()) === array_keys($airports), 'none at all is', json_encode($asked));
$extra = new GowildAirport(NULL);
$extra->set('gwa_code', 'ZZZ'); $extra->set('gwa_city', 'Nowhere'); $extra->save();

section('Reading again');
$later = $drain($now + 3 * $hour + 60);   // a minute past midnight: a new day
check(in_array('PHL-ATL 2026-12-29', $later, true) && in_array('PHL-ATL 2026-12-30', $later, true), 'a domestic day after its hour, and the new tomorrow', json_encode($later));
check(!array_filter($later, function ($a) { return strpos($a, 'PHL-CUN') === 0 && $a !== 'PHL-CUN 2027-01-08'; }), 'an international one not yet, but for the new tenth day');
check(count(new MultiGowildCheck(array('before_date' => '2026-12-29'))) === 0, 'and yesterday is gone');
$evening = $drain($now + 22 * $hour + 60);   // 7 PM on the 29th, after the 6 PM flights
check(!in_array('PHL-ATL 2026-12-29', $evening, true) && in_array('PHL-ATL 2026-12-30', $evening, true), 'a day whose last flight has left is not read again', json_encode($evening));

section('The flights back, when asked for');
$at = $now + 23 * $hour;   // 8 PM on the 29th
$drain($at);
$ask = function (string $code, string $from, int $when) use ($frontier) {
	(new GowildSweep($frontier, $when))->ask_for_way_back(GowildDestination::GetByColumn('gwd_code', 'PHL-' . $code), $from);
};
$ask('CUN', '2027-01-03', $at + 60);
$ask('MCO', '2026-12-29', $at + 30);
$order = $drain($at + 7 * $hour);   // much else is due by now
check(array_slice($order, 0, 1) === array('MCO-PHL 2026-12-30'), 'come before everything else, the first asked for first; a day already over is left out', json_encode(array_slice($order, 0, 9)));
check(array_slice($order, 1, 6) === array('CUN-PHL 2027-01-03', 'CUN-PHL 2027-01-04', 'CUN-PHL 2027-01-05', 'CUN-PHL 2027-01-06', 'CUN-PHL 2027-01-07', 'CUN-PHL 2027-01-08'),
	'from the day asked for to ten days from the asking, the days with no flights out included');
$row = $check_of('CUN', '2027-01-05');
check(count((array)$row->get_json_decoded('gwc_back_flights')) === 1 && $row->get('gwc_read_time') === null, 'stored beside the flights out, which are left as they were');
$reads_back = function (array $order): int { return count(array_filter($order, function ($a) { return strpos($a, '-PHL ') !== false; })); };
check(in_array('places', $order, true) && !isset(MultiGowildAirport::by_code()['ZZZ']), 'a day later the list of airports is read again, and one no longer on it goes');
check($reads_back($drain($at + 14 * $hour)) === 0, 'and read once');
$ask('MCO', '2026-12-30', $at + 14 * $hour);
$answer = array('value' => 'changed');
$asked = array();
$step($at + 14 * $hour + 1);
$answer = null;
check($asked === array('MCO-PHL 2026-12-30') && $reads_back($drain($at + 14 * $hour + 2)) === 1, 'asking again reads them again; one that brought nothing is not tried twice');

section('When Frontier turns it away');
$at = $now + 60 * $hour;
$answer = array('status' => 403);
$result = $step($at);
check($result['deactivate'] === true && strpos($result['message'], 'turned the reader away') !== false, 'it stops at once', $result['message']);

section('When the Mac does not answer');
$answer = array('state' => 'unreachable', 'error' => 'no route');
$before = count(new MultiGowildCheck());
$result = $step($at);
check($result['deactivate'] === false && $result['status'] === 'skipped', 'it goes on');
check(count(new MultiGowildCheck()) === $before && (int)Globalvars::get_instance()->get_setting(GowildSweep::FAILURES_SETTING, true, true) === 0, 'and nothing is marked as tried');

section('When a read brings nothing usable');
$answer = null;
$step($at);   // the destinations, a day old
$fares = function (): int {
	$n = 0;
	foreach (new MultiGowildCheck() as $row) { $n += count((array)$row->get_json_decoded('gwc_flights')); }
	return $n;
};
$had = $fares();
$answer = array('value' => 'changed');
$asked = array();
for ($i = 1; $i < GowildSweep::FAILURES_BEFORE_STOP; $i++) {
	$result = $step($at);
	check($result['deactivate'] === false, "$i in a row: it goes on", $result['message']);
}
check(count(array_unique($asked)) === count($asked), 'with another one each time', json_encode($asked));
check($had > 0 && $fares() === $had, 'and the fares already known are kept');
$answer = null;
$step($at);
$answer = array('value' => 'changed');
check($step($at)['deactivate'] === false, 'one good read starts the count again');
for ($i = 2; $i < GowildSweep::FAILURES_BEFORE_STOP; $i++) { $step($at); }
$result = $step($at);
check($result['deactivate'] === true && strpos($result['message'], '5 reads in a row') === 0, 'five in a row stop it', $result['message']);
$answer = null;

section('A destination no longer sold');
$all = $places;
$places = str_replace('"ATL"', '"XXX"', $all);
$gone = (int)GowildDestination::GetByColumn('gwd_code', 'PHL-ATL')->key;
$step($at + 25 * $hour);
check(GowildDestination::GetByColumn('gwd_code', 'PHL-ATL') === null, 'goes');
check(count(new MultiGowildCheck(array('gwd_gowild_destination_id' => $gone))) === 0, 'and its fares with it');
$places = $all;

section('The page');
$clear();
$real = time();
$schedule = '{"calendarSelectableDays":{"disabledDates":[],"lastAvailableDate":""}}';
$leaves = gmdate('H:i:s', $real + 7200);   // each day's flight leaves two hours from now, by the clock
$drain($real);
require_once(PathHelper::getIncludePath('plugins/gowild_flights/admin/logic/admin_gowild_flights_logic.php'));
$page = admin_gowild_flights_logic(array())->data;
$dates = function (array $list, string $code): int { return count($list[$code]['flights'] ?? array()); };
check(array_key_first($page['soon']) === 'PHL-ATL', 'the cheapest destination is first', json_encode(array_keys($page['soon'])));
check(isset($page['soon']['PHL-CUN']), 'the next 24 hours hold the international ones too');
check($dates($page['abroad'], 'PHL-CUN') > 5 && !isset($page['abroad']['PHL-ATL']), 'the ten days hold only those');
$left = true;
foreach (array('soon', 'later', 'abroad') as $list) {
	foreach ($page[$list] as $place) {
		foreach ($place['flights'] as $flight) { $left = $left && $flight['leaves'] > $real; }
	}
}
check($left, 'no flight that has left is shown');
check($page['progress']['domestic']['read'] === $page['progress']['domestic']['days'] && $page['progress']['domestic']['days'] === 6, 'and it says how far the checking is', json_encode($page['progress']));

section('The page: the flights back');
$press = function (array $input) {
	$method = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$result = admin_gowild_flights_logic($input);
	$_SERVER['REQUEST_METHOD'] = $method;
	return $result;
};
check($page['soon']['PHL-ATL']['back'] === null && $page['chosen'] === null, 'nothing is said before anybody asks');
admin_gowild_flights_logic(array('action' => 'find_back', 'route' => 'PHL-ATL'));
check(GowildDestination::GetByColumn('gwd_code', 'PHL-ATL')->get('gwd_back_asked_time') === null, 'opening an address asks for nothing');
$pressed = $press(array('action' => 'find_back', 'route' => 'PHL-ATL'));
check(substr((string)$pressed->redirect, -14) === '?route=PHL-ATL', 'the button opens that destination', (string)$pressed->redirect);
check($press(array('action' => 'find_back', 'route' => 'nowhere'))->redirect === '/plugins/gowild_flights/admin/admin_gowild_flights', 'one that does not exist opens the list');
check(admin_gowild_flights_logic(array('route' => ''))->data['chosen'] === null, 'and so does an address naming none');
$trip = function (string $code): array { return admin_gowild_flights_logic(array('route' => 'PHL-' . $code))->data['chosen']; };
$back = $trip('ATL')['back'];
check($back['left'] === $back['days'] && $back['count'] === 0, 'it says it is looking', json_encode($back));
$press(array('action' => 'find_back', 'route' => 'PHL-CUN'));
$back_leaves = gmdate('H:i:s', $real + 6 * $hour);   // six hours from now, by the clock
$drain(time());
foreach (array('ATL' => false, 'CUN' => true) as $code => $international) {
	$back = $trip($code)['back'];
	$right = $back['left'] === 0 && $back['failed'] === 0 && $back['count'] > 0;
	foreach ($back['trips'] as $one) {
		foreach ($one['back'] as $flight) {
			$right = $right && $flight['leaves'] > $one['out']['lands'] && ($international || $flight['leaves'] <= $one['out']['leaves'] + 86400);
		}
	}
	check($right, $international ? 'abroad: every flight back after landing' : 'domestic: every flight back after landing and within 24 hours of setting out', json_encode($back));
	if ($international) {
		check(count($back['trips'][0]['back']) > 5 && count($back['trips'][0]['back']) > count(end($back['trips'])['back']), 'up to the tenth day');
	}
}
$out = array('leaves' => 1000, 'lands' => 8200);
check(!gowild_flights_go_together($out, array('leaves' => 8200), true) && gowild_flights_go_together($out, array('leaves' => 8201), false), 'a flight that leaves before the other lands is no way back');
check(gowild_flights_go_together($out, array('leaves' => 87400), false) && !gowild_flights_go_together($out, array('leaves' => 87401), false)
	&& gowild_flights_go_together($out, array('leaves' => 87401), true), '24 hours is the limit for a domestic trip only');
$known = array();
foreach (new MultiGowildCheck(array('gwd_gowild_destination_id' => GowildDestination::GetByColumn('gwd_code', 'PHL-ATL')->key)) as $row) {
	$known[$row->key] = $row->get_json_decoded('gwc_flights');
	$row->set('gwc_flights', json_encode(array_map(function ($flight) { unset($flight['lands']); return $flight; }, $known[$row->key])));
	$row->save();
}
$back = $trip('ATL')['back'];
check($back['count'] === 0 && $back['unknown'] === count($back['trips']) && $back['trips'][0]['back'] === null, 'a flight out with no landing time is matched with none', json_encode($back));
foreach ($known as $key => $flights) {
	$row = new GowildCheck($key, true);
	$row->set('gwc_flights', json_encode($flights));
	$row->save();
}
$list = admin_gowild_flights_logic(array())->data;
check($list['soon']['PHL-ATL']['back']['count'] > 0 && $list['soon']['PHL-MCO']['back'] === null, 'the list says what was found, for the ones asked about');

section('The page: flights over a price');
$max = function () { return (string)Globalvars::get_instance()->get_setting('gowild_flights_max_price', true, true); };
$set = function (string $price, string $route = '') use ($press) {
	return (string)$press(array('action' => 'max_price', 'gowild_flights_max_price' => $price, 'route' => $route))->redirect;
};
$all = $list;   // ATL costs 15.41, every other flight, out or back, 40
$count = function (array $list): int { return array_sum(array_map(function ($place) { return count($place['flights']); }, $list)); };
check($all['max'] === 0 && $all['hidden'] === 0, 'none is hidden before a price is chosen');
admin_gowild_flights_logic(array('action' => 'max_price', 'gowild_flights_max_price' => '20'));
check($max() === '', 'opening an address chooses none');
check($set('20') === '/plugins/gowild_flights/admin/admin_gowild_flights' && $max() === '20', 'the box does, and it is kept', $max());
$list = admin_gowild_flights_logic(array())->data;
check(array_keys($list['soon']) === array('PHL-ATL') && $list['abroad'] === array() && !array_diff_key($list['later'], array('PHL-ATL' => 1)), 'only the flights at or under it are listed', json_encode(array_keys($list['soon'])));
$ids = array();
foreach (array('soon', 'later', 'abroad') as $name) {
	foreach ($all[$name] as $code => $place) {
		foreach ($place['flights'] as $flight) { if ($flight['price'] > 20) { $ids[$code . $flight['leaves']] = true; } }
	}
}
check(count($ids) > 5 && $list['hidden'] === count($ids), 'the hidden are counted, one in two lists once', $list['hidden'] . ' and ' . count($ids));
check($list['progress'] === $all['progress'], 'how far the checking is stays the same');
$here = admin_gowild_flights_logic(array('route' => 'PHL-ATL'))->data;
check(count($here['chosen']['out']) > 0 && $here['chosen']['back']['count'] === 0 && $here['hidden'] === $all['soon']['PHL-ATL']['back']['count'], 'a flight back over it is hidden too', $here['hidden'] . ' and ' . $all['soon']['PHL-ATL']['back']['count']);
$here = admin_gowild_flights_logic(array('route' => 'PHL-CUN'))->data;
check($here['chosen']['out'] === array() && $here['chosen']['back']['trips'] === array() && $here['hidden'] > 5, 'and a flight out, with its flights back', (string)$here['hidden']);
check($set('40', 'PHL-CUN') === '/plugins/gowild_flights/admin/admin_gowild_flights?route=PHL-CUN', 'chosen on a destination\'s page, it opens that page again');
$list = admin_gowild_flights_logic(array())->data;
check($list['hidden'] === 0 && $count($list['abroad']) === $count($all['abroad']), 'a flight at exactly the price is shown');
foreach (array('0', '-5', 'cheap', '39.50') as $wrong) {
	$set($wrong);
	check($max() === '40', "'$wrong' is refused, and the price stays", $max());
}
$set('');
check($max() === '' && admin_gowild_flights_logic(array())->data['hidden'] === 0, 'Show all shows them all again');

section('Two home airports');
check(array_keys(GowildSweep::homes()) === array('PHL') && $all['homes']['PHL']['city'] === 'Philadelphia' && $all['unlisted'] === array(), 'one until an alternate is chosen');
check(GowildSweep::airport_choices() === array('ATL' => 'Atlanta (ATL)', 'PHL' => 'Philadelphia (PHL)'), 'the choices are the airports Frontier flies from', json_encode(GowildSweep::airport_choices()));
Setting::put('gowild_flights_alternate_home', 'ATL');
$list = admin_gowild_flights_logic(array())->data;
check(array_keys($list['homes']) === array('PHL', 'ATL') && array_keys($list['unlisted']) === array('ATL') && $count($list['abroad']) === $count($all['abroad']),
	'the page says a new one has not been read, and goes on showing the other');
$at = time();
$order = $drain($at);
check($order[0] === 'places' && strpos($order[1], 'ATL-CUN') !== 0 && in_array('ATL-MCO ' . GowildFrontier::today($at, 'America/New_York'), $order, true), 'its destinations are read at once, and then its fares', json_encode(array_slice($order, 0, 4)));
check(!array_filter($order, function ($a) { return strpos($a, 'PHL-') === 0; }), 'the other one\'s are not read again for that', json_encode($order));
check(GowildDestination::GetByColumn('gwd_code', 'PHL-MCO') !== null && GowildDestination::GetByColumn('gwd_code', 'ATL-MCO') !== null, 'a destination of both has a row for each');
$list = admin_gowild_flights_logic(array())->data;
check(isset($list['soon']['PHL-MCO'], $list['soon']['ATL-MCO']) && $list['soon']['ATL-MCO']['home'] === 'ATL' && $list['soon']['ATL-MCO']['code'] === 'MCO' && $list['unlisted'] === array(), 'the page lists both', json_encode(array_keys($list['soon'])));
$one = admin_gowild_flights_logic(array('from' => 'ATL'))->data;
$homes_of = function (array $page): array {
	$homes = array();
	foreach (array('soon', 'later', 'abroad') as $name) { foreach ($page[$name] as $place) { $homes[$place['home']] = true; } }
	return array_keys($homes);
};
check($homes_of($one) === array('ATL') && $one['progress']['domestic']['days'] < $list['progress']['domestic']['days'], 'or one of them');
check(admin_gowild_flights_logic(array('from' => 'DEN'))->data['from'] === '', 'an airport that is not home is not one of them');
check((string)$press(array('action' => 'max_price', 'gowild_flights_max_price' => '', 'from' => 'ATL'))->redirect === '/plugins/gowild_flights/admin/admin_gowild_flights?from=ATL', 'choosing a price keeps to it');
$press(array('action' => 'find_back', 'route' => 'ATL-MCO'));
$order = $drain(time());
check($order && !array_filter($order, function ($a) { return strpos($a, 'MCO-ATL ') !== 0; }), 'the flights back are to the airport it left from', json_encode($order));
Setting::put('gowild_flights_alternate_home', 'PHL');
check(array_keys(GowildSweep::homes()) === array('PHL'), 'the same airport twice is one');
Setting::put('gowild_flights_home', 'ATL');
Setting::put('gowild_flights_alternate_home', '');
$list = admin_gowild_flights_logic(array('route' => 'PHL-MCO'))->data;
check($homes_of($list) === array('ATL') && $list['chosen'] === null, 'an airport that is home no longer is off the page at once');
$drain(time());
$left = array();
foreach (new MultiGowildDestination() as $row) { $left[$row->home()] = true; }
check(array_keys($left) === array('ATL') && count(GowildSweep::checks_by_day()) === count(new MultiGowildDestination()), 'and what was read from it is deleted', json_encode($left));
$places = str_replace('"fromStation": "ATL"', '"fromStation": "YYY"', $places);
$result = $step(time() + 25 * $hour);
check($result['status'] === 'skipped' && strpos($result['message'], 'Frontier lists no flights from ATL') !== false && GowildDestination::GetByColumn('gwd_code', 'ATL-MCO') !== null,
	'a home Frontier no longer flies from is said to be so, and nothing is deleted', $result['message']);
$places = (string)file_get_contents(__DIR__ . '/fixtures/places.json');

section('The day at another airport');
$denver = MultiGowildAirport::by_code()['DEN'] ?? new GowildAirport(NULL);
$denver->set('gwa_code', 'DEN'); $denver->set('gwa_city', 'Denver'); $denver->set('gwa_zone', 'America/Denver');
$denver->save();
Setting::put('gowild_flights_home', 'DEN');
Setting::put('gowild_flights_alternate_home', 'PHL');
$sweep = new GowildSweep($frontier, strtotime('2026-12-29 06:00:00 UTC'));
$days = array();
foreach (array('DEN', 'PHL') as $home) {
	$row = new GowildDestination(NULL);
	$row->set('gwd_code', $home . '-MCO');
	$days[$home] = $sweep->dates($row);
}
check($days === array('DEN' => array('2026-12-28', '2026-12-29'), 'PHL' => array('2026-12-29', '2026-12-30')), 'is that airport\'s own: 11 PM in Denver, 1 AM in Philadelphia', json_encode($days));
$clear();

section('The pace');
$run = function (array $answers, float $takes = 2.0) {
	$at = 1000.0;
	$starts = array();
	$task = new CheckGowildFlights(
		function () use (&$at, &$starts, &$answers, $takes) {
			$starts[] = (int)round($at - 1000);
			$at += $takes;
			return (count($answers) > 1 ? array_shift($answers) : $answers[0]) + array('deactivate' => false);
		},
		function () use (&$at) { return $at; },
		function (float $seconds) use (&$at) { $at += $seconds; });
	$result = $task->run(array());
	return array($starts, $result);
};
$good = array('status' => 'success', 'message' => 'read');
check($run(array($good))[0] === array(0, 15, 30, 45), 'four reads a minute, 15 seconds apart');
check($run(array($good), 20.0)[0] === array(0, 20, 40), 'slow ones follow each other, and none starts late in the minute');
check(count($run(array(array('status' => 'success', 'message' => GowildSweep::UP_TO_DATE)))[0]) === 1, 'nothing due: the run is over');
$refused = $run(array($good, array('status' => 'skipped', 'message' => 'no', 'deactivate' => true), $good));
check($refused[0] === array(0, 15) && $refused[1]['deactivate'] === true, 'a read that did not work ends it, and its answer is the run\'s', json_encode($refused));

section('The Start again button');
$row = CheckGowildFlights::row();
if ($row === null) {
	$row = new ScheduledTask(NULL);
	$row->set('sct_name', 'Check GoWild Flights');
	$row->set('sct_task_class', 'CheckGowildFlights');
	$row->set('sct_plugin_name', 'gowild_flights');
	$row->set('sct_frequency', 'every_run');
}
$row->set('sct_is_active', false);
$row->save();
harness_register_row('sct_scheduled_tasks', 'sct_scheduled_task_id', (int)$row->key);
admin_gowild_flights_logic(array('action' => 'start'));
check(!CheckGowildFlights::row()->get('sct_is_active'), 'opening an address does not start a stopped task');
$method = $_SERVER['REQUEST_METHOD'] ?? null;
$_SERVER['REQUEST_METHOD'] = 'POST';
$answer_to_button = admin_gowild_flights_logic(array('action' => 'start'));
$_SERVER['REQUEST_METHOD'] = $method;
check((bool)CheckGowildFlights::row()->get('sct_is_active') && $answer_to_button->redirect !== null, 'the Start again button does');

harness_finish();
