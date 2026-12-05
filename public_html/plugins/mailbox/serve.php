<?php
/**
 * Mailbox plugin routes.
 *
 * /mailbox/forward-confirm is a name page (specs/plugin_page_addresses.md
 * §2.3, §7): it is mailed to people who are not members, and must answer for
 * as long as a confirmation can be pending, so it sits under the plugin's
 * name, which no area word changes. One recipient's link names both
 * addresses, so it is never cached. ForwardConfirmation::PAGE_PATH builds
 * links to it and must match the route.
 *
 * @version 1.0.0
 */
$routes = array(
	'dynamic' => array(
		'/mailbox/forward-confirm' => array('view' => 'views/forward_confirm', 'static_cache' => false),
	),
);
