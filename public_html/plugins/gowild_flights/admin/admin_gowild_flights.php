<?php
/** @joinery-admin class=config */
/**
 * GoWild Flights - every GoWild fare out of the home airports the checking has
 * found and that has not left yet, by destination, cheapest first; with
 * ?from=PHL, out of that one alone. With ?route=PHL-ATL, one destination's
 * flights out, each with the flights back. The box at the top hides the ones
 * over a price, and stays as it was left.
 *
 * @version 1.4.0 - the search is a tab at the top; says when the international days are not read yet
 * @version 1.3.1 - a link to the search
 * @version 1.3.0 - more than one home airport
 * @version 1.2.0 - flights over a price can be hidden
 * @version 1.1.0 - the flights back
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/gowild_flights/admin/logic/admin_gowild_flights_logic.php'));

$page_vars = process_logic(admin_gowild_flights_logic(array_merge($_GET, $_POST)));
extract($page_vars);

$self = '/plugins/gowild_flights/admin/admin_gowild_flights';
$tz = $session->get_timezone();
$ago = function (int $time) use ($tz) {
	return LibraryFunctions::time_ago(gmdate('Y-m-d H:i:s', $time), $tz);
};

$looking = $chosen && $chosen['back'] && $chosen['back']['left'] > 0;
$updates = $looking && $configured && $task !== null && $task->get('sct_is_active');
if ($updates) {
	header('Refresh: 15');
}

/** "Philadelphia (PHL)" */
$named = function (string $home) use ($homes): string { return $homes[$home]['city'] . " ($home)"; };
$cities = array_unique(array_column($from === '' ? $homes : array($homes[$from]), 'city'));

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'gowild-list',
	'page_title' => 'GoWild Flights',
	'readable_title' => $chosen ? $homes[$chosen['home']]['city'] . ' to ' . $chosen['city'] . ' and back' : 'GoWild Flights from ' . implode(' and ', $cities),
	'breadcrumbs' => $chosen ? array('GoWild Flights' => $self, $chosen['city'] => '') : array('GoWild Flights' => ''),
	'session' => $session,
));
echo AdminPage::tab_menu(array('GoWild list' => $self, 'GoWild Search' => '/plugins/gowild_flights/admin/admin_gowild_search'), $chosen ? null : 'GoWild list');

if (!$configured) {
	echo '<div class="alert alert-warning">Persona Browser has no address or token for the Mac, so nothing can be checked. '
		. '<a href="/admin/admin_settings_plugins?plugin=persona_browser">Open its settings</a></div>';
} elseif ($task === null) {
	echo '<div class="alert alert-warning">Checking was switched off on the Scheduled Tasks page. '
		. '<a href="/admin/admin_scheduled_tasks">Switch it on there</a></div>';
} elseif (!$task->get('sct_is_active')) {
	echo '<div class="alert alert-warning"><strong>Checking has stopped.</strong> '
		. htmlspecialchars((string)$task->get('sct_last_run_message')) . ' '
		. AdminPage::action_button('Start again', $self, array('hidden' => array('action' => 'start'))) . '</div>';
}

if (!$chosen && count($homes) > 1) {
	$tabs = array('Both' => $self);
	foreach (array_keys($homes) as $home) {
		$tabs[$named($home)] = $self . '?from=' . $home;
	}
	echo AdminPage::subtab_menu($tabs, $from === '' ? 'Both' : $named($from));
}

$at_most = $max ? ' at $' . number_format($max) . ' or less' : '';
$form = $page->getFormWriter('gowild_max_price', array('method' => 'POST', 'action' => $self, 'class' => 'gowild-filter', 'error_summary' => false));
$form->begin_form();
$form->hiddeninput('action', '', array('value' => 'max_price'));
$form->hiddeninput('route', '', array('value' => $chosen ? $chosen['route'] : ''));
$form->hiddeninput('from', '', array('value' => $from));
SettingsFieldRenderer::renderGroup($form, 'gowild_flights', array(
	'source' => 'gowild_flights',
	'only' => array('gowild_flights_max_price'),
	'field_options' => array('gowild_flights_max_price' => array('helptext' => '', 'placeholder' => 'Any price', 'min' => 1)),
));
$form->submitbutton('btn_max_price', 'Apply');
$form->end_form();
if ($max) {
	echo '<div class="gowild-filter">' . ($hidden ?: 'No') . ($hidden === 1 ? ' flight' : ' flights') . ' hidden. '
		. AdminPage::action_button('Show all', $self, array('hidden' => array('action' => 'max_price', 'gowild_flights_max_price' => '', 'route' => $chosen ? $chosen['route'] : '', 'from' => $from))) . '</div>';
}

$find_back = function (string $route, string $label) use ($self) {
	return Markup::of(AdminPage::action_button($label, $self, array('hidden' => array('action' => 'find_back', 'route' => $route))));
};
$day_name = function (string $date): string { return gmdate('D M j', (int)strtotime($date . ' UTC')); };

/** One flight as a line of a cell. */
$line = function (string $leaves_from, string $goes_to, array $flight) use ($day_name) {
	$left = $flight['seats'] === null ? ''
		: Markup::format(' <span class="gowild-few">%s left</span>', (string)(int)$flight['seats']);
	return Markup::format('<li><a href="%s" target="_blank" rel="noopener noreferrer"><span class="gowild-day">%s</span> %s</a>'
		. ' &rarr; %s%s <span class="gowild-muted">%s</span> $%s%s</li>',
		GowildFrontier::flights_url($leaves_from, $goes_to, $flight['date']),
		$day_name($flight['date']),
		$flight['leaves_at'],
		$flight['arrives_at'],
		$flight['days_later'] ? ' +' . (int)$flight['days_later'] . 'd' : '',
		$flight['stops'] ? 'via ' . implode(', ', $flight['stops']) : 'nonstop',
		number_format((float)$flight['price'], 2),
		$left);
};

if ($chosen) {
	$home = $chosen['home'];
	$code = $chosen['code'];
	$back = $chosen['back'];
	echo '<p>';
	if (!$chosen['out']) {
		echo 'No flight out has GoWild seats' . $at_most . ' right now.';
	} elseif ($back === null) {
		echo 'The flights back have not been looked for in the last day. ' . $find_back($chosen['route'], 'Find flights back');
	} elseif ($looking) {
		echo 'Looking for flights back: ' . ($back['days'] - $back['left']) . ' of ' . $back['days'] . ($back['days'] === 1 ? ' day' : ' days') . ' read.'
			. ($updates ? ' This page updates itself.' : '');
	} else {
		echo Markup::format('Looked for flights back %s, %s. ', $ago($back['asked']), $back['days'] === 1 ? 'for ' . $day_name($back['first'])
				: 'from ' . $day_name($back['first']) . ' to ' . $day_name($back['last']))
			. ($back['failed'] ? '<strong>' . $back['failed'] . ' of ' . $back['days'] . ' days could not be read.</strong> ' : '')
			. $find_back($chosen['route'], 'Look again');
	}
	echo '</p><p>' . ($chosen['international']
		? 'Each flight out lists the flights back to ' . htmlspecialchars($named($home)) . ' that leave after it lands, up to the last day Frontier sells GoWild seats on.'
		: 'Each flight out lists the flights back to ' . htmlspecialchars($named($home)) . ' that leave after it lands and within 24 hours of setting out. Frontier opens GoWild seats the day before, so a flight out late tomorrow may have none yet.')
		. ' Times are local to each airport. Prices include taxes and fees; each way is booked on its own.</p>';
	if ($chosen['out']) {
		$page->tableheader(array('Flight out', 'Flights back with GoWild seats'), array('title' => 'Flights (' . count($chosen['out']) . ')'));
		foreach ($back['trips'] ?? array_map(function ($out) { return array('out' => $out, 'back' => array()); }, $chosen['out']) as $i => $trip) {
			$lines = array();
			foreach ($trip['back'] ?? array() as $flight) {
				$lines[] = $line($code, $home, $flight);
			}
			$page->disprow(array(
				Markup::format('<ul class="gowild-list">%s</ul>', $line($home, $code, $trip['out'])),
				$lines
					? Markup::format('<details class="gowild-back"%s><summary>%d from $%s</summary><ul class="gowild-list">%s</ul></details>',
						Markup::of($i === 0 ? ' open' : ''), count($lines), number_format((float)min(array_column($trip['back'], 'price')), 2), Markup::join($lines))
					: ($back === null ? 'Not looked for' : ($trip['back'] === null ? 'Known when this flight is next checked' : ($looking ? 'None yet' : 'None found' . $at_most))),
			));
		}
		$page->endtable();
	}
	$page->admin_footer();
	return;
}

foreach (array_keys($unlisted) as $home) {
	echo '<div class="alert alert-info">Nothing has been read for ' . htmlspecialchars($named($home)) . ' yet. Its list starts at the next check and fills up over a few hours.</div>';
}

echo '<p>Checked so far: ' . $progress['domestic']['read'] . ' of ' . $progress['domestic']['days'] . ' domestic days and '
	. $progress['international']['read'] . ' of ' . $progress['international']['days'] . ' international days. '
	. ($newest ? 'Last answer ' . htmlspecialchars($ago($newest)) . '. ' : '')
	. 'Times are local to each airport. Prices include taxes and fees; open a flight to check it and book. '
	. '<a href="/admin/admin_settings_plugins?plugin=gowild_flights">Change the home airports</a></p>';

/** Under a destination: the button that asks for the flights back, or what the asking brought. */
$way_back = function (string $route, ?array $back) use ($self, $find_back, $at_most) {
	if ($back === null) {
		return $find_back($route, 'Find flights back');
	}
	return Markup::format('<a href="%s">%s</a>', $self . '?route=' . $route,
		$back['count'] ? $back['count'] . ' back from $' . number_format((float)$back['price'], 2)
			: ($back['left'] ? 'Looking for flights back' : ($back['unknown'] ? 'Flights back not known yet' : 'No flights back' . $at_most)));
};

$which = $from === '' && count($homes) > 1;   // each row says which airport it is from
$show = function (string $title, array $places, string $none) use ($page, $line, $ago, $way_back, $which, $named) {
	if (!$places) {
		$page->begin_box(array('title' => $title));
		echo '<p>' . htmlspecialchars($none) . '</p>';
		$page->end_box();
		return;
	}
	$page->tableheader(array('Destination', 'Lowest fare', 'Flights with GoWild seats', 'Checked'), array('title' => $title . ' (' . count($places) . ')'));
	foreach ($places as $route => $place) {
		$lines = array();
		foreach ($place['flights'] as $flight) {
			$lines[] = $line($place['home'], $place['code'], $flight);
		}
		$page->disprow(array(
			Markup::format('<strong>%s</strong> %s<br><span class="gowild-muted">%s</span><br>%s%s', $place['city'], $place['code'], $place['region'],
				$which ? Markup::format('from %s<br>', $named($place['home'])) : '', $way_back((string)$route, $place['back'])),
			'$' . number_format((float)$place['from'], 2),
			Markup::format('<ul class="gowild-list">%s</ul>', Markup::join($lines)),
			$ago($place['read']),
		));
	}
	$page->endtable();
};

$show('Next 24 hours', $soon, 'No GoWild seats' . $at_most . ' found yet for the next 24 hours.');
$show('International, next 10 days', $abroad, $progress['international']['read']
	? 'No international GoWild seats' . $at_most . ' found yet.'
	: 'Not checked yet. International days are read once every domestic day has been.');
if ($later) {
	$show('Domestic, later tomorrow', $later, '');
}

$page->admin_footer();
