<?php
/**
 * GoWild Flights page logic: the stored fares, by destination, and whether the
 * checking is running. With ?from=PHL, only the ones from that home airport.
 * With ?route=PHL-ATL, one destination: each flight out with the flights back
 * that go with it. Reads stored rows only; the page never asks
 * Frontier, and its buttons only leave a request for the task. Flights over the
 * price chosen at the top (setting gowild_flights_max_price) are left out.
 *
 * @version 1.3.0 - more than one home airport
 * @version 1.2.0 - flights over a price are left out
 * @version 1.1.0 - the flights back
 * @version 1.0.0
 */
function admin_gowild_flights_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/gowild_flights/tasks/CheckGowildFlights.php'));
	$session = SessionControl::get_instance();
	$task = CheckGowildFlights::row();
	$homes = GowildSweep::homes();
	$from = is_string($input['from'] ?? null) && isset($homes[$input['from']]) ? $input['from'] : '';
	$route = $input['route'] ?? '';
	$chosen = is_string($route) && $route !== '' ? GowildDestination::GetByColumn('gwd_code', $route) : null;
	if ($chosen !== null && !isset($homes[$chosen->home()])) {
		$chosen = null;
	}

	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'start') {
		if ($task !== null && !$task->get('sct_is_active')) {
			$task->set('sct_is_active', true);
			$task->save();
		}
		return LogicResult::redirect('/plugins/gowild_flights/admin/admin_gowild_flights');
	}

	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'max_price') {
		SettingsWriter::reportTo(SettingsWriter::write(
			array('gowild_flights_max_price' => $input['gowild_flights_max_price'] ?? ''),
			array('page' => 'admin_gowild_flights', 'source' => 'gowild_flights')
		), '~/plugins/gowild_flights/admin/~');
		return LogicResult::redirect('/plugins/gowild_flights/admin/admin_gowild_flights'
			. ($chosen !== null ? '?route=' . $chosen->get('gwd_code') : ($from !== '' ? '?from=' . $from : '')));
	}

	$now = time();
	$max = (int)Globalvars::get_instance()->get_setting('gowild_flights_max_price', true, true);   // 0: every price
	$sweep = new GowildSweep(null, $now);
	$checks = GowildSweep::checks_by_day();

	if (LibraryFunctions::isFormSubmission() && ($input['action'] ?? '') === 'find_back') {
		if ($chosen === null) {
			return LogicResult::redirect('/plugins/gowild_flights/admin/admin_gowild_flights');
		}
		$out = gowild_flights_out($sweep, $chosen, $checks[$chosen->key] ?? array(), $now);
		$sweep->ask_for_way_back($chosen, $out ? $out[0]['date'] : $sweep->today($chosen));
		return LogicResult::redirect('/plugins/gowild_flights/admin/admin_gowild_flights?route=' . $chosen->get('gwd_code'));
	}

	$soon = array();
	$later = array();
	$abroad = array();
	$progress = array('domestic' => array('read' => 0, 'days' => 0), 'international' => array('read' => 0, 'days' => 0));
	$newest = 0;
	$hidden = 0;
	$unlisted = $from === '' ? $homes : array($from => $homes[$from]);

	foreach (new MultiGowildDestination(array(), array('gwd_city' => 'ASC')) as $destination) {
		if (!isset($homes[$destination->home()]) || ($from !== '' && $destination->home() !== $from)) {
			continue;
		}
		unset($unlisted[$destination->home()]);
		$international = (bool)$destination->get('gwd_is_international');
		$back = gowild_flights_way_back($sweep, $destination, $checks[$destination->key] ?? array(), $now, $max);
		$count = &$progress[$international ? 'international' : 'domestic'];
		foreach ($sweep->dates($destination) as $date) {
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
			foreach (gowild_flights_on_day($check, $date, $now) as $flight) {
				if (gowild_flights_too_dear($flight, $max)) {
					$hidden++;
					continue;
				}
				if ($flight['leaves'] <= $now + 86400) {
					gowild_flights_add($soon, $destination, $flight, $back);
				} elseif (!$international) {
					gowild_flights_add($later, $destination, $flight, $back);
				}
				if ($international) {
					gowild_flights_add($abroad, $destination, $flight, $back);
				}
			}
		}
		unset($count);
	}

	if ($chosen !== null) {
		$every = gowild_flights_out($sweep, $chosen, $checks[$chosen->key] ?? array(), $now);
		$out = array_values(array_filter($every, function ($flight) use ($max) { return !gowild_flights_too_dear($flight, $max); }));
		$back = gowild_flights_way_back($sweep, $chosen, $checks[$chosen->key] ?? array(), $now, $max);
		$hidden = count($every) - count($out) + ($back['hidden'] ?? 0);
	}

	return LogicResult::render(array(
		'chosen'     => $chosen === null ? null : array(
			'route' => (string)$chosen->get('gwd_code'),
			'home' => $chosen->home(),
			'code' => $chosen->airport(),
			'city' => (string)$chosen->get('gwd_city'),
			'international' => (bool)$chosen->get('gwd_is_international'),
			'out' => $out,
			'back' => $back,
		),
		'session'    => $session,
		'homes'      => $homes,
		'from'       => $from,
		'unlisted'   => $unlisted,   // homes whose destinations are still to be read
		'max'        => $max,
		'hidden'     => $hidden,
		'soon'       => gowild_flights_cheapest_first($soon),
		'later'      => gowild_flights_cheapest_first($later),
		'abroad'     => gowild_flights_cheapest_first($abroad),
		'progress'   => $progress,
		'newest'     => $newest,
		'configured' => (new PersonaBrowserClient())->is_configured(),
		'task'       => $task,
	));
}

/** One day's stored flights that have not left yet, out or back, each with its day and when it was read. */
function gowild_flights_on_day(?GowildCheck $check, string $date, int $now, bool $back = false): array {
	$which = $back ? 'gwc_back_' : 'gwc_';
	$flights = array();
	foreach ($check === null ? array() : (array)$check->get_json_decoded($which . 'flights') as $flight) {
		if (is_array($flight) && $flight['leaves'] > $now) {
			$flights[] = array('date' => $date, 'read' => GowildSweep::seconds($check->get($which . 'read_time'))) + $flight;
		}
	}
	return $flights;
}

/** Whether a flight costs more than the page shows. @param int $max dollars, 0 for every price */
function gowild_flights_too_dear(array $flight, int $max): bool {
	return $max > 0 && $flight['price'] > $max;
}

/** Every flight out to a destination that has not left yet, at any price, soonest first. @param array $checks its rows, by day */
function gowild_flights_out(GowildSweep $sweep, GowildDestination $destination, array $checks, int $now): array {
	$flights = array();
	foreach ($sweep->dates($destination) as $date) {
		array_push($flights, ...gowild_flights_on_day($checks[$date] ?? null, $date, $now));
	}
	return $flights;
}

/**
 * What the last asking for the flights back brought, or null when nobody asked
 * lately. Flights over $max dollars, out or back, are left out (0: none are).
 *
 * @return ?array {asked: Unix time, first, last: the days asked for, days: how
 *   many, left: still to be read, failed: could not be read, trips: [{out:
 *   flight, back: flights, or null while its landing time is not known}],
 *   unknown: how many of those, count: how many flights back go with any
 *   flight out, price: the cheapest of those or null, hidden: how many more
 *   would go with one but for their price}
 */
function gowild_flights_way_back(GowildSweep $sweep, GowildDestination $destination, array $checks, int $now, int $max = 0): ?array {
	$dates = $sweep->back_dates($destination);
	if (!$dates) {
		return null;
	}
	$asked = GowildSweep::seconds($destination->get('gwd_back_asked_time'));
	$left = 0;
	$failed = 0;
	$back = array();
	foreach ($dates as $date) {
		$check = $checks[$date] ?? null;
		if (GowildSweep::back_is_due($destination, $check)) {
			$left++;
		} elseif (GowildSweep::seconds($check->get('gwc_back_read_time')) < $asked) {
			$failed++;
		} else {
			array_push($back, ...gowild_flights_on_day($check, $date, $now, true));
		}
	}
	$trips = array();
	$unknown = 0;
	$prices = array();   // by flight, so each counts once; and so for the hidden
	$hidden = array();
	foreach (gowild_flights_out($sweep, $destination, $checks, $now) as $out) {
		if (gowild_flights_too_dear($out, $max)) {
			continue;
		}
		if (!isset($out['lands'])) {
			$trips[] = array('out' => $out, 'back' => null);
			$unknown++;
			continue;
		}
		$fits = array_filter($back, function ($flight) use ($out, $destination) {
			return gowild_flights_go_together($out, $flight, (bool)$destination->get('gwd_is_international'));
		});
		$dear = array_filter($fits, function ($flight) use ($max) { return gowild_flights_too_dear($flight, $max); });
		$fits = array_diff_key($fits, $dear);
		$hidden += $dear;
		$trips[] = array('out' => $out, 'back' => array_values($fits));
		$prices += array_map(function ($flight) { return $flight['price']; }, $fits);
	}
	return array('asked' => $asked, 'first' => $dates[0], 'last' => end($dates), 'days' => count($dates), 'left' => $left, 'failed' => $failed,
		'trips' => $trips, 'unknown' => $unknown, 'count' => count($prices), 'price' => $prices ? min($prices) : null,
		'hidden' => count($hidden));
}

/**
 * Whether a flight back can follow a flight out: it leaves after the other has
 * landed and, for a domestic trip, within 24 hours of setting out.
 */
function gowild_flights_go_together(array $out, array $back, bool $international): bool {
	return $back['leaves'] > $out['lands']
		&& ($international || $back['leaves'] <= $out['leaves'] + 86400);
}

/** Put a flight under its route in one of the page's lists. */
function gowild_flights_add(array &$list, GowildDestination $destination, array $flight, ?array $back): void {
	$route = (string)$destination->get('gwd_code');
	if (!isset($list[$route])) {
		$list[$route] = array(
			'home' => $destination->home(),
			'code' => $destination->airport(),
			'city' => (string)$destination->get('gwd_city'),
			'region' => (string)$destination->get('gwd_region'),
			'from' => $flight['price'],
			'read' => $flight['read'],
			'flights' => array(),
			'back' => $back,
		);
	}
	$list[$route]['from'] = min($list[$route]['from'], $flight['price']);
	$list[$route]['read'] = min($list[$route]['read'], $flight['read']);
	$list[$route]['flights'][] = $flight;
}

/** Cheapest destination first, then by city. */
function gowild_flights_cheapest_first(array $list): array {
	uasort($list, function ($a, $b) {
		return $a['from'] <=> $b['from'] ?: strcasecmp($a['city'], $b['city']);
	});
	return $list;
}
