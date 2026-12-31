<?php
/** @joinery-admin class=config */
/**
 * GoWild Search - one search of Frontier's site, with the options its own form
 * has: round trip or one way, any airport it sells from and to, the dates, the
 * travelers and their ages, a promo code, dollars or miles. Lists every flight
 * with every fare, and links to the same search on Frontier, where it is booked.
 *
 * @version 1.1.0 - tabs to the list and back
 * @version 1.0.0
 */
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/gowild_flights/admin/logic/admin_gowild_search_logic.php'));

$page_vars = process_logic(admin_gowild_search_logic($_GET));
extract($page_vars);

$self = '/plugins/gowild_flights/admin/admin_gowild_search';
$list = '/plugins/gowild_flights/admin/admin_gowild_flights';

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'gowild-search',
	'page_title' => 'GoWild Search',
	'readable_title' => 'Search Frontier flights',
	'breadcrumbs' => array('GoWild Flights' => $list, 'Search' => ''),
	'session' => $session,
));
echo AdminPage::tab_menu(array('GoWild list' => $list, 'GoWild Search' => $self), 'GoWild Search');

if (!$configured) {
	echo '<div class="alert alert-warning">Persona Browser has no address or token for the Mac, so nothing can be searched. '
		. '<a href="/admin/admin_settings_plugins?plugin=persona_browser">Open its settings</a></div>';
}
if (!$airports) {
	echo '<div class="alert alert-info">Frontier\'s list of airports has not been read yet. It comes with the next check, within a minute or two, '
		. 'while checking is on. <a href="' . $list . '">See GoWild Flights</a></div>';
	$page->admin_footer();
	return;
}
foreach ($problems as $problem) {
	echo '<div class="alert alert-danger">' . htmlspecialchars($problem) . '</div>';
}

// ---- the form ---------------------------------------------------------------
$origins = array();
$places = array();
$sold = array();
foreach ($airports as $code => $airport) {
	$places[$code] = $airport->label();
	if ($airport->sold_to()) {
		$origins[$code] = $places[$code];
		$sold[$code] = implode(' ', $airport->sold_to());
	}
}
$numbers = function (int $from, int $to): array { return array_combine(range($from, $to), range($from, $to)); };
/** How many children or lap infants; shows as many of the ages below. */
$how_many = function ($form, string $field, string $each, string $label, int $most, array $chosen) use ($numbers): void {
	$ages = array_map(function ($i) use ($each) { return $each . '_' . $i; }, range(1, $most));
	$rules = array();
	for ($n = 0; $n <= $most; $n++) {
		$rules[(string)$n] = array('show' => array_slice($ages, 0, $n), 'hide' => array_slice($ages, $n));
	}
	$form->dropinput($field, $label, array('options' => $numbers(0, $most), 'value' => count($chosen), 'visibility_rules' => $rules));
};
$ages = function ($form, string $each, string $label, int $most, int $oldest, array $chosen) use ($numbers): void {
	for ($i = 1; $i <= $most; $i++) {
		$form->dropinput($each . '_' . $i, "$label $i's age", array('options' => $numbers(0, $oldest), 'value' => $chosen[$i - 1] ?? 0));
	}
};

$form = $page->getFormWriter('gowild_search', array('method' => 'GET', 'action' => $self, 'class' => 'gowild-search', 'error_summary' => false,
	'data-sold-to' => json_encode($sold)));
$form->begin_form();
$form->hiddeninput('search', '', array('value' => '1'));
$form->radioinput('trip', 'Trip', array('options' => array('round' => 'Round trip', 'oneway' => 'One way'), 'value' => $search['return'] === null ? 'oneway' : 'round',
	'visibility_rules' => array('round' => array('show' => array('return')), 'oneway' => array('hide' => array('return')))));
$form->radioinput('pay', 'Search by', array('options' => array('dollars' => 'Dollars', 'miles' => 'Miles'), 'value' => $search['miles'] ? 'miles' : 'dollars'));
$form->dropinput('from', 'From', array('options' => $origins, 'value' => $search['from'], 'validation' => array('required' => true)));
$form->dropinput('to', 'To', array('options' => $places, 'value' => $search['to'], 'empty_option' => 'Choose', 'validation' => array('required' => true)));
$form->dateinput('leave', 'Leave', array('value' => $search['leave'], 'min' => $today, 'validation' => array('required' => true)));
$form->dateinput('return', 'Return', array('value' => (string)$search['return'], 'min' => max($today, $search['leave'])));
$form->dropinput('adults', 'Adults', array('options' => $numbers(1, GOWILD_SEARCH_TRAVELERS), 'value' => $search['adults']));
$how_many($form, 'children', 'child', 'Children (under 15)', GOWILD_SEARCH_TRAVELERS - 1, $search['children']);
$how_many($form, 'infants', 'infant', 'Lap infants (under 2)', GOWILD_SEARCH_TRAVELERS, $search['infants']);
$form->textinput('promo', 'Promo code', array('value' => $search['promo'], 'maxlength' => 30));
$ages($form, 'child', 'Child', GOWILD_SEARCH_TRAVELERS - 1, GOWILD_SEARCH_CHILD_AGE, $search['children']);
$ages($form, 'infant', 'Infant', GOWILD_SEARCH_TRAVELERS, GOWILD_SEARCH_INFANT_AGE, $search['infants']);
$form->submitbutton('btn_search', 'Search flights');
$form->end_form();
echo '<script defer src="/plugins/gowild_flights/assets/js/gowild-search.js?v='
	. (@filemtime(PathHelper::getIncludePath('plugins/gowild_flights/assets/js/gowild-search.js')) ?: '1') . '"></script>';

if ($ways === null) {
	$page->admin_footer();
	return;
}

// ---- what it brought --------------------------------------------------------
$dollars = function (float $amount): string { return '$' . number_format($amount, 2); };
$cost = function (?array $fare) use ($dollars) {
	if ($fare === null) {
		return Markup::of('<span class="gowild-muted">Unavailable</span>');
	}
	if ($fare['miles'] !== null) {
		return number_format($fare['miles']) . ' miles + ' . $dollars($fare['price']);
	}
	return Markup::format('%s%s', $dollars($fare['price']),
		$fare['den'] === null ? '' : Markup::format('<br><span class="gowild-muted gowild-den">Den %s</span>', $dollars($fare['den'])));
};

echo '<p><a href="' . htmlspecialchars($url) . '" target="_blank" rel="noopener noreferrer"><strong>Open this search on Frontier to book</strong></a></p>'
	. '<p>Prices are for one person, one way, with taxes and fees. Times are local to each airport.'
	. ($search['miles'] ? '' : ' <em>Den</em> is the price for Discount Den members; a GoWild fare needs a GoWild pass.')
	. ($search['promo'] === '' ? '' : ' Frontier does not say whether a promo code counted: search without it to compare.') . '</p>';

$titles = array();
echo '<ul class="gowild-list">';
foreach ($ways as $i => $way) {
	$titles[$i] = $airports[$way['from']]->get('gwa_city') . ' to ' . $airports[$way['to']]->get('gwa_city') . ', ' . gmdate('D M j', (int)strtotime($way['date'] . ' UTC'));
	$basic = array_filter(array_column(array_column($way['flights'], 'fares'), 'basic'));
	usort($basic, function ($a, $b) { return array($a['miles'], $a['price']) <=> array($b['miles'], $b['price']); });
	$gowild = array_column(array_filter(array_column($way['flights'], 'gowild')), 'price');
	echo Markup::format('<li><span class="gowild-day">%s:</span> %s%s%s</li>', $titles[$i],
		$way['flights'] ? count($way['flights']) . (count($way['flights']) === 1 ? ' flight' : ' flights') : 'no flights',
		$basic ? ' from ' . ($basic[0]['miles'] === null ? '' : number_format($basic[0]['miles']) . ' miles + ') . $dollars($basic[0]['price']) : '',
		$search['miles'] || !$way['flights'] ? '' : ($gowild ? ', ' . count($gowild) . ' with GoWild fares from ' . $dollars(min($gowild)) : ', none with a GoWild fare'));
}
echo '</ul>';

foreach ($ways as $i => $way) {
	$title = $titles[$i];
	if (!$way['flights']) {
		$page->begin_box(array('title' => $title));
		echo '<p>Frontier sells no flights on this day.</p>';
		$page->end_box();
		continue;
	}
	$columns = array('Flight');
	if (!$search['miles']) {
		$columns[] = 'GoWild';
	}
	array_push($columns, 'Basic', 'Economy', 'Premium', 'Business');
	$page->tableheader($columns, array('title' => $title . ' (' . count($way['flights']) . ')'));
	foreach ($way['flights'] as $flight) {
		$cells = array(Markup::format('<span class="gowild-day">%s</span> &rarr; <span class="gowild-day">%s</span>%s<br><span class="gowild-muted">%s, %s, flight %s</span>',
			$flight['leaves_at'], $flight['arrives_at'], $flight['days_later'] ? ' +' . (int)$flight['days_later'] . 'd' : '',
			$flight['stops'] ? 'via ' . implode(', ', $flight['stops']) : 'nonstop', $flight['duration'], implode(' and ', $flight['numbers'])));
		if (!$search['miles']) {
			$gowild = $flight['gowild'];
			$cells[] = $gowild === null ? $cost(null) : Markup::format('<strong>%s</strong>%s', $dollars($gowild['price']),
				$gowild['seats'] === null ? '' : Markup::format('<br><span class="gowild-few">%s left</span>', (string)(int)$gowild['seats']));
		}
		foreach ($flight['fares'] as $fare) {
			$cells[] = $cost($fare);
		}
		$page->disprow($cells);
	}
	$page->endtable();
}

$page->admin_footer();
