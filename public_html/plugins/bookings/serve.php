<?php
/**
 * Bookings plugin routes.
 *
 * The public booking pages live in the book area (plugin.json "areas"):
 * routed here at its internal address, reached at the area's word
 * (/book/{slug}, /book/manage). manage comes before {slug}; a booking page's
 * slug may not be 'manage' (BookingType::RESERVED_SLUGS). The manage page
 * opens one person's booking from the link they were mailed, so it is never
 * cached.
 *
 * @version 1.0.0
 */
$routes = array(
	'dynamic' => array(
		'/bookings/book/manage' => array('view' => 'views/booking_manage', 'check_setting' => 'bookings_active', 'static_cache' => false),
		'/bookings/book/{slug}' => array('view' => 'views/book',           'check_setting' => 'bookings_active'),
	),
);
