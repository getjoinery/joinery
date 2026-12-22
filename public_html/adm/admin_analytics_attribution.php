<?php
/** @joinery-admin class=content */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('adm/logic/admin_analytics_attribution_logic.php'));

$session = SessionControl::get_instance();

$page_vars = process_logic(admin_analytics_attribution_logic(array_merge($_GET, $_POST)));

$settings = Globalvars::get_instance();
$currency = $settings->get_setting('site_currency');
$currency_symbol = Markup::of(CurrencyHelper::symbol($currency));

$page = new AdminPage();
$page->admin_header(array(
	'menu-id'     => 'web-statistics',
	'breadcrumbs' => array(
		'Statistics'  => '/admin/admin_analytics_stats',
		'Attribution' => '',
	),
	'session' => $session,
));

if (!empty($page_vars['store_missing'])) {
	echo '<p>Attribution counts sales, so it needs the store plugin. Switch the store on in <a href="/admin/admin_plugins">Plugins</a> to see which sources and campaigns bring orders.</p>';
	$page->admin_footer();
	return;
}

$formwriter = $page->getFormWriter('form1');
echo $formwriter->begin_form();
$formwriter->textinput('startdate', 'Start Date', ['value' => $page_vars['startdate']]);
$formwriter->textinput('enddate',   'End Date',   ['value' => $page_vars['enddate']]);
$formwriter->textinput('source',    'Source (optional)',   ['value' => $page_vars['source']]);
$formwriter->textinput('campaign',  'Campaign (optional)', ['value' => $page_vars['campaign']]);
$formwriter->checkboxinput('include_test', 'Include test orders', [
	'value'   => 1,
	'checked' => $page_vars['include_test'],
]);
$formwriter->submitbutton('btn_submit', 'Submit');
echo $formwriter->end_form();

echo '<br />';

if (!empty($page_vars['rollup_notice'])) {
	echo '<p style="margin:0 0 1em;padding:.6em .9em;background:#fff8e1;border:1px solid #e6d8a8;border-radius:4px;font-size:.9em;">'
		. htmlspecialchars($page_vars['rollup_notice']) . '</p>';
}

// === Section 1: Channels table ===
$headers = array('Source', 'Visits', 'Signups', 'List Signups', 'Cart-adds', 'Checkouts', 'Purchases', 'Revenue', 'Visit&rarr;Purchase');
$page->tableheader($headers, array('title' => 'Channels'));

foreach ($page_vars['channels'] as $ch) {
	$conv_rate = '-';
	if ($ch->visits > 0) {
		$conv_rate = round(($ch->purchases / $ch->visits) * 100, 2) . '%';
	}
	$row = array(
		$ch->src,
		(int)$ch->visits,
		(int)$ch->signups,
		(int)$ch->list_signups,
		(int)$ch->cart_adds,
		(int)$ch->checkouts,
		(int)$ch->purchases,
		Markup::format('%s%s', $currency_symbol, number_format((float)$ch->revenue, 2, '.', ',')),
		$conv_rate,
	);
	$page->disprow($row);
}
$page->endtable();

// === Section 2: Time-series chart ===
$palette = array(
	'rgb(51, 153, 255)',
	'rgb(255, 99, 132)',
	'rgb(75, 192, 192)',
	'rgb(255, 159, 64)',
	'rgb(153, 102, 255)',
);
$datasets = array();
$i = 0;
foreach ($page_vars['time_series'] as $src => $points) {
	$datasets[] = array(
		'label'           => $src,
		'backgroundColor' => $palette[$i % count($palette)],
		'borderColor'     => $palette[$i % count($palette)],
		'fill'            => false,
		'data'            => array_values($points),
	);
	$i++;
}
?>
<h3>Visits over time — top sources</h3>
<div style="position: relative; max-width: 1000px; height: 400px;">
<script src="/assets/vendor/chart.js-2.8.0/Chart.min.js"></script>
<canvas id="attributionChart" data-jy-chart="analytics-attribution-chart"></canvas>
</div>
<?php echo PageScript::json('analytics-attribution-chart', array(
	'type'     => 'line',
	'labels'   => $page_vars['xvals'],
	'datasets' => $datasets,
	'options'  => array('scales' => array('yAxes' => array(array('ticks' => array('beginAtZero' => true))))),
)), PageScript::src('assets/js/admin-analytics.js'); ?>
<?php

// === Section 4: Campaign drilldown ===
$headers = array('Source', 'Campaign', 'Visits', 'Signups', 'List Signups', 'Cart-adds', 'Checkouts', 'Purchases');
$page->tableheader($headers, array('title' => 'Campaign Drilldown'));
foreach ($page_vars['campaigns'] as $c) {
	$row = array(
		$c->src,
		$c->campaign,
		(int)$c->visits,
		(int)$c->signups,
		(int)$c->list_signups,
		(int)$c->cart_adds,
		(int)$c->checkouts,
		(int)$c->purchases,
	);
	$page->disprow($row);
}
$page->endtable();

$page->admin_footer();
?>
