<?php
/** @joinery-admin class=config */
/**
 * GoWild Flights - every GoWild fare out of Philadelphia the checking has
 * found and that has not left yet, by destination, cheapest first.
 *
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

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'gowild-flights',
	'page_title' => 'GoWild Flights',
	'readable_title' => 'GoWild Flights from Philadelphia',
	'breadcrumbs' => array('GoWild Flights' => ''),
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

echo '<p>Checked so far: ' . $progress['domestic']['read'] . ' of ' . $progress['domestic']['days'] . ' domestic days and '
	. $progress['international']['read'] . ' of ' . $progress['international']['days'] . ' international days. '
	. ($newest ? 'Last answer ' . htmlspecialchars($ago($newest)) . '. ' : '')
	. 'Times are local to each airport. Prices include taxes and fees; open a flight to check it and book.</p>';

/** One flight as a line of its destination's cell. */
$line = function (string $code, array $flight) {
	$left = $flight['seats'] === null ? ''
		: Markup::format(' <span class="gowild-few">%s left</span>', (string)(int)$flight['seats']);
	return Markup::format('<li><a href="%s" target="_blank" rel="noopener noreferrer"><span class="gowild-day">%s</span> %s</a>'
		. ' &rarr; %s%s <span class="gowild-muted">%s</span> $%s%s</li>',
		GowildFrontier::flights_url($code, $flight['date']),
		gmdate('D M j', (int)strtotime($flight['date'] . ' UTC')),
		$flight['leaves_at'],
		$flight['arrives_at'],
		$flight['days_later'] ? ' +' . (int)$flight['days_later'] . 'd' : '',
		$flight['stops'] ? 'via ' . implode(', ', $flight['stops']) : 'nonstop',
		number_format((float)$flight['price'], 2),
		$left);
};

$show = function (string $title, array $places, string $none) use ($page, $line, $ago) {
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
			Markup::format('<strong>%s</strong> %s<br><span class="gowild-muted">%s</span>', $place['city'], (string)$code, $place['region']),
			'$' . number_format((float)$place['from'], 2),
			Markup::format('<ul class="gowild-list">%s</ul>', Markup::join($lines)),
			$ago($place['read']),
		));
	}
	$page->endtable();
};

$show('Next 24 hours', $soon, 'No GoWild seats found yet for the next 24 hours.');
$show('International, next 10 days', $abroad, 'No international GoWild seats found yet.');
if ($later) {
	$show('Domestic, later tomorrow', $later, '');
}

$page->admin_footer();
