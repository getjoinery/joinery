<?php
/**
 * Joinery Calls routes.
 *
 * Two pages, each in an area (plugin.json "areas"), routed here at their
 * internal addresses and reached at the areas' words:
 *   - /call (the call area): the call itself, for anyone holding its link.
 *     The call's code travels after '#', so it never reaches the server.
 *   - /profile/call (the home area): a member's Calls page, to start a call
 *     and see the calls they started that are still open.
 * Neither is cached: both differ for a signed-in member.
 *
 * Calls also fills the 'call' role of SiteLinkRegistry, so another page (the
 * Call button in a conversation) can start a call without naming this
 * plugin; it is offered only to a member who may start one.
 *
 * @version 1.1 - the member's Calls page, /profile/call
 * @version 1.0
 */
SiteLinkRegistry::offer('call', 'joinery_calls', function () {
	if (!Globalvars::get_instance()->get_setting('joinery_calls_active')) {
		return null;
	}
	$session = SessionControl::get_instance();
	if (!Calls::mayStart($session)) {
		return null;
	}
	$home = PluginHelper::url('joinery_calls', 'home', 'home');
	return $home === null ? null : array('label' => 'Call', 'url' => $home, 'action' => 'joinery_calls/call_start');
});

$routes = array(
	'dynamic' => array(
		'/joinery_calls/call' => array('view' => 'views/call', 'check_setting' => 'joinery_calls_active', 'static_cache' => false),
		'/profile/joinery_calls/home' => array('view' => 'views/profile/calls', 'check_setting' => 'joinery_calls_active', 'static_cache' => false),
	),
);
