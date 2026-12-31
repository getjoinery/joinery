<?php
/** @joinery-admin class=config */
/**
 * GoWild Flights - every GoWild fare out of Philadelphia the checking has
 * found and that has not left yet, by destination, cheapest first. With
 * ?to=CODE, one destination's flights out, each with the flights back. The box
 * at the top hides the ones over a price, and stays as it was left.
 *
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

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'gowild-flights',
	'page_title' => 'GoWild Flights',
	'readable_title' => $chosen ? 'Philadelphia to ' . $chosen['city'] . ' and back' : 'GoWild Flights from Philadelphia',
	'breadcrumbs' => $chosen ? array('GoWild Flights' => $self, $chosen['city'] => '') : array('GoWild Flights' => ''),
	'session' => $session,
));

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

$at_most = $max ? ' at $' . number_format($max) . ' or less' : '';
$form = $page->getFormWriter('gowild_max_price', array('method' => 'POST', 'action' => $self, 'class' => 'gowild-filter', 'error_summary' => false));
$form->begin_form();
$form->hiddeninput('action', '', array('value' => 'max_price'));
$form->hiddeninput('to', '', array('value' => $chosen ? $chosen['code'] : ''));
SettingsFieldRenderer::renderGroup($form, 'gowild_flights', array(
	'source' => 'gowild_flights',
	'only' => array('gowild_flights_max_price'),
	'field_options' => array('gowild_flights_max_price' => array('helptext' => '', 'placeholder' => 'Any price', 'min' => 1)),
));
$form->submitbutton('btn_max_price', 'Apply');
$form->end_form();
if ($max) {
	echo '<div class="gowild-filter">' . ($hidden ?: 'No') . ($hidden === 1 ? ' flight' : ' flights') . ' hidden. '
		. AdminPage::action_button('Show all', $self, array('hidden' => array('action' => 'max_price', 'gowild_flights_max_price' => '', 'to' => $chosen ? $chosen['code'] : ''))) . '</div>';
}

$find_back = function (string $code, string $label) use ($self) {
	return Markup::of(AdminPage::action_button($label, $self, array('hidden' => array('action' => 'find_back', 'to' => $code))));
};
$day_name = function (string $date): string { return gmdate('D M j', (int)strtotime($date . ' UTC')); };

/** One flight, out or back, as a line of a cell. */
$line = function (string $code, array $flight, bool $back = false) use ($day_name) {
	$left = $flight['seats'] === null ? ''
		: Markup::format(' <span class="gowild-few">%s left</span>', (string)(int)$flight['seats']);
	return Markup::format('<li><a href="%s" target="_blank" rel="noopener noreferrer"><span class="gowild-day">%s</span> %s</a>'
		. ' &rarr; %s%s <span class="gowild-muted">%s</span> $%s%s</li>',
		GowildFrontier::flights_url($code, $flight['date'], $back),
		$day_name($flight['date']),
		$flight['leaves_at'],
		$flight['arrives_at'],
		$flight['days_later'] ? ' +' . (int)$flight['days_later'] . 'd' : '',
		$flight['stops'] ? 'via ' . implode(', ', $flight['stops']) : 'nonstop',
		number_format((float)$flight['price'], 2),
		$left);
};

if ($chosen) {
	$code = $chosen['code'];
	$back = $chosen['back'];
	echo '<p>';
	if (!$chosen['out']) {
		echo 'No flight out has GoWild seats' . $at_most . ' right now.';
	} elseif ($back === null) {
		echo 'The flights back have not been looked for in the last day. ' . $find_back($code, 'Find flights back');
	} elseif ($looking) {
		echo 'Looking for flights back: ' . ($back['days'] - $back['left']) . ' of ' . $back['days'] . ($back['days'] === 1 ? ' day' : ' days') . ' read.'
			. ($updates ? ' This page updates itself.' : '');
	} else {
		echo Markup::format('Looked for flights back %s, %s. ', $ago($back['asked']), $back['days'] === 1 ? 'for ' . $day_name($back['first'])
				: 'from ' . $day_name($back['first']) . ' to ' . $day_name($back['last']))
			. ($back['failed'] ? '<strong>' . $back['failed'] . ' of ' . $back['days'] . ' days could not be read.</strong> ' : '')
			. $find_back($code, 'Look again');
	}
	echo '</p><p>' . ($chosen['international']
		? 'Each flight out lists the flights back that leave after it lands, up to the last day Frontier sells GoWild seats on.'
		: 'Each flight out lists the flights back that leave after it lands and within 24 hours of setting out. Frontier opens GoWild seats the day before, so a flight out late tomorrow may have none yet.')
		. ' Times are local to each airport. Prices include taxes and fees; each way is booked on its own.</p>';
	if ($chosen['out']) {
		$page->tableheader(array('Flight out', 'Flights back with GoWild seats'), array('title' => 'Flights (' . count($chosen['out']) . ')'));
		foreach ($back['trips'] ?? array_map(function ($out) { return array('out' => $out, 'back' => array()); }, $chosen['out']) as $i => $trip) {
			$lines = array();
			foreach ($trip['back'] ?? array() as $flight) {
				$lines[] = $line($code, $flight, true);
			}
			$page->disprow(array(
				Markup::format('<ul class="gowild-list">%s</ul>', $line($code, $trip['out'])),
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

echo '<p>Checked so far: ' . $progress['domestic']['read'] . ' of ' . $progress['domestic']['days'] . ' domestic days and '
	. $progress['international']['read'] . ' of ' . $progress['international']['days'] . ' international days. '
	. ($newest ? 'Last answer ' . htmlspecialchars($ago($newest)) . '. ' : '')
	. 'Times are local to each airport. Prices include taxes and fees; open a flight to check it and book.</p>';

/** Under a destination: the button that asks for the flights back, or what the asking brought. */
$way_back = function (string $code, ?array $back) use ($self, $find_back, $at_most) {
	if ($back === null) {
		return $find_back($code, 'Find flights back');
	}
	return Markup::format('<a href="%s">%s</a>', $self . '?to=' . $code,
		$back['count'] ? $back['count'] . ' back from $' . number_format((float)$back['price'], 2)
			: ($back['left'] ? 'Looking for flights back' : ($back['unknown'] ? 'Flights back not known yet' : 'No flights back' . $at_most)));
};

$show = function (string $title, array $places, string $none) use ($page, $line, $ago, $way_back) {
	if (!$places) {
		$page->begin_box(array('title' => $title));
		echo '<p>' . htmlspecialchars($none) . '</p>';
		$page->end_box();
		return;
	}
	$page->tableheader(array('Destination', 'From', 'Flights with GoWild seats', 'Checked'), array('title' => $title . ' (' . count($places) . ')'));
	foreach ($places as $code => $place) {
		$lines = array();
		foreach ($place['flights'] as $flight) {
			$lines[] = $line((string)$code, $flight);
		}
		$page->disprow(array(
			Markup::format('<strong>%s</strong> %s<br><span class="gowild-muted">%s</span><br>%s', $place['city'], (string)$code, $place['region'],
				$way_back((string)$code, $place['back'])),
			'$' . number_format((float)$place['from'], 2),
			Markup::format('<ul class="gowild-list">%s</ul>', Markup::join($lines)),
			$ago($place['read']),
		));
	}
	$page->endtable();
};

$show('Next 24 hours', $soon, 'No GoWild seats' . $at_most . ' found yet for the next 24 hours.');
$show('International, next 10 days', $abroad, 'No international GoWild seats' . $at_most . ' found yet.');
if ($later) {
	$show('Domestic, later tomorrow', $later, '');
}

$page->admin_footer();
