<?php
/** @joinery-admin class=content */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('adm/logic/admin_analytics_stats_logic.php'));

$session = SessionControl::get_instance();

$page_vars = process_logic(admin_analytics_stats_logic(array_merge($_GET, $_POST)));

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'web-statistics',
	'breadcrumbs' => array(
		'Statistics'=>'',
	),
	'session' => $session,
)
);

$altlinks = array();

$formwriter = $page->getFormWriter('form1');
echo $formwriter->begin_form();
$formwriter->textinput('startdate', 'Start Date', [
	'value' => $page_vars['startdate']
]);
$formwriter->textinput('enddate', 'End Date', [
	'value' => $page_vars['enddate']
]);
$formwriter->submitbutton('btn_submit', 'Submit');

echo $formwriter->end_form();

echo '<br />';

if (!empty($page_vars['statistics_off'])) {
	echo '<p style="margin:0 0 1em;padding:.6em .9em;background:#fff8e1;border:1px solid #e6d8a8;border-radius:4px;font-size:.9em;">'
		. 'Visitor statistics are off, so no new visits are being recorded. Turn them on under '
		. '<a href="/admin/admin_settings">Settings</a> &rarr; Visitor tracking.</p>';
}

if (!empty($page_vars['rollup_notice'])) {
	echo '<p style="margin:0 0 1em;padding:.6em .9em;background:#fff8e1;border:1px solid #e6d8a8;border-radius:4px;font-size:.9em;">'
		. htmlspecialchars($page_vars['rollup_notice']) . '</p>';
}

?>
<div style="position: relative; max-width: 1000px; height: 500px;">
<script src="/assets/vendor/chart.js/chart.umd.min.js"></script>
<canvas id="myChart" data-jy-chart="analytics-stats-chart"></canvas>
</div>
<?php echo PageScript::json('analytics-stats-chart', array(
	'type'     => 'line',
	'labels'   => $page_vars['xvals'],
	'datasets' => array(array(
		'label'           => 'Daily Unique Visitors',
		'backgroundColor' => 'rgb(51, 153, 255)',
		'borderColor'     => 'rgb(0, 0, 204)',
		'fill'            => true,
		'tension'         => 0.4,
		'data'            => $page_vars['yvals'],
	)),
)), PageScript::src('assets/js/admin-analytics.js'); ?>

<?php

$headers = array("Page", "Visits");
$box_vars =	array(
	'altlinks' => $altlinks,
	'title' => 'Top Pages',
);
$page->tableheader($headers, $box_vars);

$rowtotals = array(Markup::of("<b>Totals</b>"), 0);

foreach ($page_vars['page_visitors'] as $page_visitor => $values)
{
	if($values->visitorcount <= 10){
		break;
	}
	$rowvalues = array();

	array_push($rowvalues, $values->page);
	array_push($rowvalues, $values->visitorcount);

	$rowtotals[1] += $values->visitorcount;

	$page->disprow($rowvalues);
}

$page->disprow($rowtotals);

$page->endtable();

$headers = array("404 Pages", "Tries");
$box_vars =	array(
	'altlinks' => $altlinks,
	'title' => '404 Pages',
);
$page->tableheader($headers, $box_vars);

$rowtotals = array(Markup::of("<b>Totals</b>"), 0);

foreach ($page_vars['t404_pages'] as $t404_page => $values)
{
	$rowvalues = array();
	if($values->visitorcount <= 5){
		break;
	}

	array_push($rowvalues, $values->page);
	array_push($rowvalues, $values->visitorcount);

	$rowtotals[1] += $values->visitorcount;

	$page->disprow($rowvalues);
}

$page->disprow($rowtotals);

$page->endtable();

$page->admin_footer();

?>
