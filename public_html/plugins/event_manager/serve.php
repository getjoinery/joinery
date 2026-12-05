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

// ---- Tier gated-content summary: Events (moved out of core defaults) ----
require_once(PathHelper::getIncludePath('includes/TierGatedContentRegistry.php'));
TierGatedContentRegistry::register('Events', 'evt_events', 'evt_tier_min_level', 'evt_delete_time');

// ---- Entity photos: event + location (moved out of core EntityPhotoRegistry defaults) ----
require_once(PathHelper::getIncludePath('includes/EntityPhotoRegistry.php'));
EntityPhotoRegistry::register('event', 'Event', 'plugins/event_manager/data/events_class.php');
EntityPhotoRegistry::register('location', 'Location', 'plugins/event_manager/data/locations_class.php');

// ---- Email recipient-group providers: event + event waiting list ----
require_once(PathHelper::getIncludePath('includes/RecipientGroupProviderRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/includes/recipient_group_providers/EventRecipientProvider.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/includes/recipient_group_providers/EventWaitingListRecipientProvider.php'));
RecipientGroupProviderRegistry::register(new EventRecipientProvider());
RecipientGroupProviderRegistry::register(new EventWaitingListRecipientProvider());

// ---- Content access gate: event registration (files/videos gated on registration) ----
require_once(PathHelper::getIncludePath('includes/AccessGateRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/includes/access_gate_providers/EventRegistrationGate.php'));
AccessGateRegistry::register(new EventRegistrationGate());

// ---- Message context resolver: event (labels entity-attached messages) ----
require_once(PathHelper::getIncludePath('includes/MessageContextRegistry.php'));
MessageContextRegistry::register('event', function (int $id): ?array {
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	try {
		$event = new Event($id, TRUE);
	} catch (\Throwable $e) {
		return null;
	}
	if (!$event->key) {
		return null;
	}
	return [
		'label' => '(' . $event->key . ') ' . $event->get('evt_name'),
		'url'   => '/plugins/event_manager/admin/admin_event?evt_event_id=' . $event->key,
	];
});

// ---- Profile dashboard sections: upcoming events + pending surveys ----
// The web profile and the native-app dashboard summary iterate this registry;
// with event_manager inactive nothing is contributed and the sections are absent.
require_once(PathHelper::getIncludePath('includes/ProfileDashboardRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/includes/profile_dashboard_provider.php'));
ProfileDashboardRegistry::register('upcoming_events', 'event_manager_dashboard_upcoming_events');
ProfileDashboardRegistry::register('pending_surveys', 'event_manager_dashboard_pending_surveys');

// ---- Admin-user detail panel: event registrations (add/remove + session visits) ----
require_once(PathHelper::getIncludePath('includes/AdminUserPanelRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/includes/admin_user_panels/EventsPanel.php'));
AdminUserPanelRegistry::register(new EventsPanel());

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
