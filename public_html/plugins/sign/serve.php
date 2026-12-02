<?php
/**
 * Joinery Sign routes.
 *
 * The admin pages come from plugin admin discovery (/plugins/sign/admin/*).
 * The one route here is the signer's page, /sign/d?t={token}:
 *
 * - static_cache off: a signed-out page would otherwise be cached, and this
 *   one is made for one person.
 * - valid_page false: a valid page records a page view. The token is the
 *   signer's only credential; it goes after the `?`, which a page view does
 *   not store, and the page is kept out of statistics altogether. The same
 *   option makes the page noindex.
 *
 * @version 1.0.0
 */

$routes = array(
	'dynamic' => array(
		'/sign/d' => array(
			'view'          => 'views/d',
			'plugin'        => 'sign',
			'check_setting' => 'sign_active',
			'static_cache'  => false,
			'valid_page'    => false,
		),
	),
);
