<?php
/**
 * Full-bleed page template.
 *
 * Selected per page by setting the page's Template field to "page_marketing".
 * The default page template wraps content in a title bar, breadcrumbs and a
 * centred container, which is right for an ordinary content page and wrong for
 * a landing page whose blocks paint their own full-width bands. This one emits
 * the page's components and nothing else.
 *
 * Reached via views/page.php, which hands off here with $page already loaded.
 * Carries no page content of its own — every word on the rendered page comes
 * from the component blocks attached to the page record.
 *
 * @version 1.2 - a page kept for a subscription tier gives search engines no description from its text
 * @version 1.1 - a request for the template's own path (GET /page_marketing) answers
 *                404, as page_logic does for a page that does not exist; it used to
 *                die with a 500 on a null $page (specs/post_release_fleet_defects.md B4.9)
 * @version 1.0
 */

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

// A template, not a page: the route fallback resolves any bare path to a
// theme view, so this file can be reached with no page bound. No Page, no
// page - the same answer page_logic gives for a slug that matches nothing.
/** @var Page|null $page */
if (!isset($page) || !($page instanceof Page) || !$page->key) {
	require_once(LibraryFunctions::display_404_page());
}

$marketing_page = $page;
$marketing_body = $marketing_page->get_filled_content();
$marketing_access = $marketing_page->authenticate_tier(SessionControl::get_instance());

$marketing_options = array(
	'is_valid_page'    => $is_valid_page ?? TRUE,
	'showheader'       => TRUE,
	'title'            => $marketing_page->get('pag_title'),
	'entity_type'      => 'page',
	'entity_body_html' => $marketing_access['allowed'] ? $marketing_body : null,
);

// Same canonical rule as the default template: a published page answers at both
// /page/{link} and /{link}, and the short one is the real address.
if ($marketing_page->get('pag_link') && $marketing_page->get('pag_published_time') && !$marketing_page->get('pag_delete_time')) {
	$marketing_options['canonical_path'] = '/' . $marketing_page->get('pag_link');
}

$marketing_og = $marketing_page->get_picture_link('og_image') ?: $marketing_page->get_picture_link('hero');
if ($marketing_og) {
	$marketing_options['preview_image_url'] = $marketing_og;
}

$marketing_shell = new PublicPage();
$marketing_shell->public_header($marketing_options);

if ($marketing_access['allowed']) {
	echo $marketing_body;
} else {
	require_once(PathHelper::getIncludePath('includes/tier_gate_prompt.php'));
	render_tier_gate_prompt($marketing_access, ['preview_html' => get_tier_gate_preview_html($marketing_body)]);
}

$marketing_shell->public_footer(array('track' => TRUE));
?>
