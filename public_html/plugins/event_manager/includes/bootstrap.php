<?php
/**
 * Event Manager plugin bootstrap - the plugin's declared load point (the
 * top-level `bootstrap` key in plugin.json), loaded once per request or
 * command by PluginBootstraps whenever the plugin is active. Registrations
 * only.
 *
 * Registers the event_registration fulfilment provider (the store and
 * event_manager seam), so a product that sells event places is known to
 * every save of it, on a page or on the command line. Events and locations
 * are declared as SEO entities in plugin.json (contracts.seo_entity).
 *
 * @version 1.3 - events and locations are declared as SEO entities in plugin.json
 * @version 1.2 - SEO paths follow the events area's word
 * @version 1.1 - events and locations register as SEO entities here
 * @version 1.0
 */

if (class_exists('FulfillmentRegistry')) {
	require_once(PathHelper::getIncludePath('plugins/event_manager/includes/fulfillment_providers/EventRegistrationFulfillment.php'));
	FulfillmentRegistry::register(new EventRegistrationFulfillment());
}

