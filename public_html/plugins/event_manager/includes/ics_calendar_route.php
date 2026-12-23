<?php
/**
 * ICS route handler: public calendar feed (/events/calendar.ics, the
 * events area's calendar page; routed in the plugin's serve.php).
 *
 * Plugin-active and events_active gating already ran in
 * RouteHelper::handleDynamicRoute. Emits upcoming public events, among them
 * the occurrences that have a record of their own, plus the other dates of each
 * recurring event over the next six months, each with its page address
 * (Event::page_url()).
 *
 * @version 1.1.1 - an occurrence with its own record appears once and by its own visibility;
 *                  tonight's occurrence stays in after midnight UTC
 * @version 1.1.0 - routed by the plugin; each entry's address from Event::page_url()
 */
require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));
require_once(PathHelper::getIncludePath('includes/IcsHelper.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

$vevents = [];

// Upcoming public events. An occurrence that has a record of its own is one of
// them: it is read here, by its own visibility, and not again with its series.
$events = new MultiEvent([
	'visibility' => Event::VISIBILITY_PUBLIC,
	'deleted' => false,
	'upcoming' => true,
	'exclude_recurring_parents' => true
], ['evt_start_time' => 'ASC']);
$events->load();

foreach ($events as $evt) {
	$vevent = IcsHelper::generateVevent($evt, null, Event::page_url($evt, null, true));
	if ($vevent) {
		$vevents[] = $vevent;
	}
}

// The other dates of each recurring event over the next 6 months.
$parents = new MultiEvent([
	'visibility' => Event::VISIBILITY_PUBLIC,
	'deleted' => false,
	'only_recurring_parents' => true
]);
$parents->load();

// An occurrence's date is its date where it takes place, which can be the day
// before the UTC one.
$range_start = date('Y-m-d', strtotime('-1 day'));
$range_end = date('Y-m-d', strtotime('+6 months'));

foreach ($parents as $parent) {
	$instances = $parent->get_instances_for_range($range_start, $range_end);
	foreach ($instances as $instance) {
		if ($instance instanceof SystemBase || Event::is_over($instance)) {
			continue;
		}
		$inst_date = $instance->instance_date ?? null;
		$vevent = IcsHelper::generateVevent($instance, $inst_date, Event::page_url($instance, $inst_date, true));
		if ($vevent) {
			$vevents[] = $vevent;
		}
	}
}

$vevents_string = implode("\r\n", $vevents);
$ics = IcsHelper::wrapInVcalendar($vevents_string, true);
IcsHelper::outputIcs($ics, 'calendar.ics', true);
return true;
