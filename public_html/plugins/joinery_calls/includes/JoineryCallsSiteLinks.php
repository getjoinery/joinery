<?php
/**
 * The link Calls offers for the 'call' role (SiteLinkRegistry), so another
 * page (the Call button in a conversation) can start a call without naming
 * this plugin. Named in plugin.json under contracts.site_link.
 *
 * @version 1.0
 */
class JoineryCallsSiteLinks {

	/** Offered only to a member who may start a call. */
	public static function call(): ?array {
		if (!Globalvars::get_instance()->get_setting('joinery_calls_active')) {
			return null;
		}
		if (!Calls::mayStart(SessionControl::get_instance())) {
			return null;
		}
		$home = PluginHelper::url('joinery_calls', 'home', 'home');
		return $home === null ? null : array('label' => 'Call', 'url' => $home, 'action' => 'joinery_calls/call_start');
	}
}
