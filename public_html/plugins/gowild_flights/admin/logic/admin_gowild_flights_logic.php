<?php
/**
 * GoWild Flights page logic: the stored fares, by destination, and whether the
 * checking is running. Reads stored rows only; the page never asks Frontier.
 *
 * @version 1.0.0
 */
function admin_gowild_flights_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/gowild_flights/tasks/CheckGowildFlights.php'));
	$session = SessionControl::get_instance();
	$task = CheckGowildFlights::row();

	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'start') {
		if ($task !== null && !$task->get('sct_is_active')) {
			$task->set('sct_is_active', true);
			$task->save();
		}
		return LogicResult::redirect('/plugins/gowild_flights/admin/admin_gowild_flights');
	}

	$now = time();
	$sweep = new GowildSweep(null, $now);
	$checks = GowildSweep::checks_by_day();
	$soon = array();
	$later = array();
	$abroad = array();
	$progress = array('domestic' => array('read' => 0, 'days' => 0), 'international' => array('read' => 0, 'days' => 0));
	$newest = 0;

	foreach (new MultiGowildDestination(array(), array('gwd_city' => 'ASC')) as $destination) {
		$international = (bool)$destination->get('gwd_is_international');
		$count = &$progress[$international ? 'international' : 'domestic'];
		foreach ($sweep->dates($international) as $date) {
			if ($international && !$destination->flies_on($date)) {
				continue;
			}
			$count['days']++;
			$check = $checks[$destination->key][$date] ?? null;
			$read = $check ? GowildSweep::seconds($check->get('gwc_read_time')) : 0;
			if ($read === 0) {
				continue;
			}
			$count['read']++;
			$newest = max($newest, $read);
			foreach ((array)$check->get_json_decoded('gwc_flights') as $flight) {
				if (!is_array($flight) || $flight['leaves'] <= $now) {
					continue;
				}
				$flight['date'] = $date;
				$flight['read'] = $read;
				if ($flight['leaves'] <= $now + 86400) {
					gowild_flights_add($soon, $destination, $flight);
				} elseif (!$international) {
					gowild_flights_add($later, $destination, $flight);
				}
				if ($international) {
					gowild_flights_add($abroad, $destination, $flight);
				}
			}
		}
		unset($count);
	}

	return LogicResult::render(array(
		'session'    => $session,
		'soon'       => gowild_flights_cheapest_first($soon),
		'later'      => gowild_flights_cheapest_first($later),
		'abroad'     => gowild_flights_cheapest_first($abroad),
		'progress'   => $progress,
		'newest'     => $newest,
		'configured' => (new PersonaBrowserClient())->is_configured(),
		'task'       => $task,
	));
}

/** Put a flight under its destination in one of the page's lists. */
function gowild_flights_add(array &$list, GowildDestination $destination, array $flight): void {
	$code = (string)$destination->get('gwd_code');
	if (!isset($list[$code])) {
		$list[$code] = array(
			'code' => $code,
			'city' => (string)$destination->get('gwd_city'),
			'region' => (string)$destination->get('gwd_region'),
			'from' => $flight['price'],
			'read' => $flight['read'],
			'flights' => array(),
		);
	}
	$list[$code]['from'] = min($list[$code]['from'], $flight['price']);
	$list[$code]['read'] = min($list[$code]['read'], $flight['read']);
	$list[$code]['flights'][] = $flight;
}

/** Cheapest destination first, then by city. */
function gowild_flights_cheapest_first(array $list): array {
	uasort($list, function ($a, $b) {
		return $a['from'] <=> $b['from'] ?: strcasecmp($a['city'], $b['city']);
	});
	return $list;
}
