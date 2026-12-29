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
 * @version 1.0.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
foreach (array('data/gowild_destinations_class.php', 'data/gowild_checks_class.php', 'includes/GowildFrontier.php', 'includes/GowildSweep.php') as $file) {
	require_once(PathHelper::getIncludePath('plugins/gowild_flights/' . $file));
}
$clear = function () {
	foreach (new MultiGowildDestination() as $row) { $row->permanent_delete(); }
	Setting::put(GowildSweep::FAILURES_SETTING, '0');
};
$clear();
harness_defer($clear);

// ---- the stand-in -----------------------------------------------------------
$places = (string)file_get_contents(__DIR__ . '/fixtures/places.json');
$schedule = (string)file_get_contents(__DIR__ . '/fixtures/schedule.json');
$asked = array();
$answer = null;         // set to answer every read the same way
$leaves = '23:00:00';   // when each day's one flight leaves, UTC
$frontier = function (string $url, ?string $name) use (&$asked, &$answer, &$places, &$leaves, &$schedule): array {
	parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
	$page = array('state' => 'ok', 'status' => 200, 'url' => $url, 'value' => null, 'start' => '', 'error' => null);
	if (strpos($url, 'GetMarkets')) { $asked[] = 'places'; $page['value'] = $places; }
	elseif (strpos($url, 'RetrieveSchedule')) { $asked[] = 'schedule'; $page['value'] = $schedule; }
	else {
		$date = gmdate('Y-m-d', strtotime($q['dd1'] . ' UTC'));
		$asked[] = $q['d1'] . ' ' . $date;
		$leg = array('departureDateUtc' => "{$date}T{$leaves}Z", 'departureDateFormatted' => '6:00 PM', 'arrivalDate' => "{$date}T21:00:00",
			'arrivalDateFormatted' => '9:00 PM', 'arrivalStation' => $q['d1'], 'flightNumber' => 1);
		$page['value'] = htmlspecialchars(json_encode(array('journeys' => array(array('departureStation' => 'PHL', 'arrivalStation' => $q['d1'],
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
	return (new MultiGowildCheck(array('gwd_gowild_destination_id' => GowildDestination::GetByColumn('gwd_code', $code)->key, 'travel_date' => $date)))->first();
};
$now = strtotime('2026-12-29 02:00:00 UTC');   // 9 PM on the 28th in Philadelphia
$hour = 3600;

section('The first pass');
$leaves = '23:00:00';
$order = $drain($now);
check($order[0] === 'places', 'the destinations come first');
check(array_slice($order, 1, 6) === array('ATL 2026-12-28', 'ATL 2026-12-29', 'MCO 2026-12-28', 'MCO 2026-12-29', 'SJU 2026-12-28', 'SJU 2026-12-29'),
	'then today and tomorrow for each domestic city', json_encode(array_slice($order, 1, 6)));
check($order[7] === 'schedule', 'then the international schedule, before any of its days');
$abroad = array_slice($order, 8);
check($abroad[0] === 'CUN 2026-12-28' && end($abroad) === 'CUN 2027-01-07', 'then today to ten days ahead', json_encode($abroad));
check(count($abroad) === 9 && !array_intersect(array('CUN 2027-01-05', 'CUN 2027-01-06'), $abroad), 'without the days it does not fly');
$check = $check_of('ATL', '2026-12-29');
check((float)$check->get_json_decoded('gwc_flights')[0]['price'] === 15.41 && (int)$check->get('gwc_flights_sold') === 1, 'the fares are stored');
check(count(new MultiGowildCheck()) === 15, 'one row for each destination and day');

section('Reading again');
$later = $drain($now + 3 * $hour + 60);   // a minute past midnight: a new day
check(in_array('ATL 2026-12-29', $later, true) && in_array('ATL 2026-12-30', $later, true), 'a domestic day after its hour, and the new tomorrow', json_encode($later));
check(!array_filter($later, function ($a) { return strpos($a, 'CUN') === 0 && $a !== 'CUN 2027-01-08'; }), 'an international one not yet, but for the new tenth day');
check(count(new MultiGowildCheck(array('before_date' => '2026-12-29'))) === 0, 'and yesterday is gone');
$evening = $drain($now + 22 * $hour + 60);   // 7 PM on the 29th, after the 6 PM flights
check(!in_array('ATL 2026-12-29', $evening, true) && in_array('ATL 2026-12-30', $evening, true), 'a day whose last flight has left is not read again', json_encode($evening));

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
$gone = (int)GowildDestination::GetByColumn('gwd_code', 'ATL')->key;
$step($at + 25 * $hour);
check(GowildDestination::GetByColumn('gwd_code', 'ATL') === null, 'goes');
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
check(array_key_first($page['soon']) === 'ATL', 'the cheapest destination is first', json_encode(array_keys($page['soon'])));
check(isset($page['soon']['CUN']), 'the next 24 hours hold the international ones too');
check($dates($page['abroad'], 'CUN') > 5 && !isset($page['abroad']['ATL']), 'the ten days hold only those');
$left = true;
foreach (array('soon', 'later', 'abroad') as $list) {
	foreach ($page[$list] as $place) {
		foreach ($place['flights'] as $flight) { $left = $left && $flight['leaves'] > $real; }
	}
}
check($left, 'no flight that has left is shown');
check($page['progress']['domestic']['read'] === $page['progress']['domestic']['days'] && $page['progress']['domestic']['days'] === 6, 'and it says how far the checking is', json_encode($page['progress']));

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
