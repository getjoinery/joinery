<?php
/**
 * Event Manager plugin request bootstrap.
 *
 * Core loads this on every request for the active event_manager plugin (inside
 * an output buffer that is discarded — only the static registrations persist).
 * It wires the events toolkit into the platform's extension points, and
 * routes the plugin's pages at its areas' internal addresses (plugin.json
 * "areas"); visitors reach them at the words the site gave the areas
 * (/events, /profile/events).
 *
 * The calendar item source (includes/calendar_item_sources/EventItemSource.php)
 * needs no registration here — CalendarItemSourceRegistry auto-discovers it by
 * scanning plugin item-source directories.
 *
 * @version 1.3.0 - the event pages route here, at the events and my_events areas
 * @version 1.2.0 - the event and location SEO entities register from includes/bootstrap.php
 * @version 1.1.0 - the event_registration fulfilment provider registers from includes/bootstrap.php
 * @version 1.0.0
 */

// ---- Pages: the events and my_events areas ----
// Fixed pages and the .ics feeds come before /events/{slug}..., which would
// otherwise take them, the .ics suffix inside {slug}. Event slugs may not be
// a fixed page's word (Event::RESERVED_SLUGS).
$routes = array(
	'dynamic' => array(
		'/event_manager/events/calendar.ics'        => array('handler' => 'includes/ics_calendar_route', 'check_setting' => 'events_active'),
		'/event_manager/events/location/{slug}'     => array('view' => 'views/location',           'check_setting' => 'events_active'),
		'/event_manager/events/waiting_list'        => array('view' => 'views/event_waiting_list', 'check_setting' => 'events_active'),
		'/event_manager/events/{slug}/{date}.ics'   => array('handler' => 'includes/ics_event_route', 'check_setting' => 'events_active'),
		'/event_manager/events/{slug}.ics'          => array('handler' => 'includes/ics_event_route', 'check_setting' => 'events_active'),
		'/event_manager/events/{slug}/{date}'       => array('view' => 'views/event',              'check_setting' => 'events_active'),
		'/event_manager/events/{slug}'              => array('view' => 'views/event',              'check_setting' => 'events_active'),
		'/event_manager/events'                     => array('view' => 'views/events',             'check_setting' => 'events_active'),

		'/profile/event_manager/my_events'                 => array('view' => 'views/profile/events',                'check_setting' => 'events_active'),
		'/profile/event_manager/my_events/sessions'        => array('view' => 'views/profile/event_sessions',        'check_setting' => 'events_active'),
		'/profile/event_manager/my_events/sessions_course' => array('view' => 'views/profile/event_sessions_course', 'check_setting' => 'events_active'),
		'/profile/event_manager/my_events/withdraw'        => array('view' => 'views/profile/event_withdraw',        'check_setting' => 'events_active'),
	),
);
