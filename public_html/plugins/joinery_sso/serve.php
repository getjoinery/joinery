<?php
/**
 * Joinery Single Sign-On routes (specs/single_sign_on.md).
 *
 *   /joinery_sso/start     arriving site: begins a sign-in through a site on
 *                          the accept list and sends the browser there.
 *   /joinery_sso/approve   home site: the signed-in person agrees, and is
 *                          sent back with a one-time code.
 *   /joinery_sso/callback  arriving site: redeems the code and signs in.
 *   /joinery_sso/finish    arriving site: finishes an arrival that waited on
 *                          the local account's second factor.
 *
 * None is cached: each differs per visitor and per request.
 *
 * @version 1.0
 */
$routes = array(
	'dynamic' => array(
		'/joinery_sso/start'    => array('view' => 'views/start', 'static_cache' => false),
		'/joinery_sso/approve'  => array('view' => 'views/approve', 'static_cache' => false),
		'/joinery_sso/callback' => array('view' => 'views/callback', 'static_cache' => false),
		'/joinery_sso/finish'   => array('view' => 'views/finish', 'static_cache' => false),
	),
);
