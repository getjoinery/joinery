<?php
/**
 * Joinery Calls routes.
 *
 * The one page lives in the call area (plugin.json "areas"): routed here at
 * its internal address and reached at the area's word, /call. The call's
 * code travels after '#', so it never reaches the server; the page is
 * never cached, since it differs for a signed-in member.
 *
 * @version 1.0
 */
$routes = array(
	'dynamic' => array(
		'/joinery_calls/call' => array('view' => 'views/call', 'check_setting' => 'joinery_calls_active', 'static_cache' => false),
	),
);
