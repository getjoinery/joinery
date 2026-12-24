<?php
/**
 * Joinery AI routes: the address a computer that uses this site's AI is given
 * (includes/ai_use_route.php). The admin pages come from view auto-discovery.
 *
 * @version 1.0.0
 */
$routes = array(
	'dynamic' => array(
		'/joinery_ai/use/*' => array(
			'handler'      => 'includes/ai_use_route',
			'plugin'       => 'joinery_ai',
			'static_cache' => false,
			'valid_page'   => false,
		),
	),
);
