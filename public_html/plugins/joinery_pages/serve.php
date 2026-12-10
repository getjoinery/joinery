<?php
/**
 * Joinery Pages request bootstrap and routes.
 *
 * Core loads this on every request while the plugin is active (inside a
 * discarded output buffer: only the static registrations and $routes persist).
 * Pages route at the page area's internal address (plugin.json "areas");
 * visitors reach them at the area's word: /page/{slug}.
 *
 * @version 1.0.0
 */

$routes = array(
	'dynamic' => array(
		'/joinery_pages/page/{slug}' => array('view' => 'views/page', 'check_setting' => 'page_contents_active'),
	),
);
