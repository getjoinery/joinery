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

// ---- Pages as links: homepage choices (published) and the menu editor (all) ----
$joinery_pages_links = function (bool $published_only, string $prefix) {
	if (!Globalvars::get_instance()->get_setting('page_contents_active')) {
		return null;
	}
	$options = array('deleted' => false, 'has_link' => true);
	if ($published_only) {
		$options['published'] = true;
	}
	$links = array();
	foreach (new MultiPage($options, array('pag_title' => 'ASC')) as $page) {
		$url = $page->get_url();
		if ($url) {
			$links[] = array('label' => $prefix . $page->get('pag_title'), 'url' => $url);
		}
	}
	return $links;
};
SiteLinkRegistry::offer('homepage', 'joinery_pages', function () use ($joinery_pages_links) {
	return $joinery_pages_links(true, 'Page - ');
});
SiteLinkRegistry::offer('menu_link', 'joinery_pages', function () use ($joinery_pages_links) {
	return $joinery_pages_links(false, '');
});

$routes = array(
	'dynamic' => array(
		'/joinery_pages/page/{slug}' => array('view' => 'views/page', 'check_setting' => 'page_contents_active'),
	),
);
