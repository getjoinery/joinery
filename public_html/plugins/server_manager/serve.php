<?php
/**
 * Server Manager plugin routes.
 *
 * The theme endpoint needs its own route because its script lives in
 * includes/, not views/admin/: the route names the file.
 */
$routes = [
	'dynamic' => [
		// Public: other sites' marketplaces fetch it with no session, so the
		// admin page check (declared_permissions 3.4) is turned off here.
		'/admin/server_manager/publish_theme' => [
			'view' => 'plugins/server_manager/includes/publish_theme',
			'admin_page_check' => false,
		],
	],
];

