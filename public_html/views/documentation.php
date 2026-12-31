<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('logic/documentation_logic.php'));

$page_vars = process_logic(documentation_logic(array_merge($_GET, array(
	'doc_path' => substr(RouteHelper::pathAsked((string)$_SERVER['REQUEST_URI']), strlen(DocsScanner::PUBLIC_PATH)),
))));

// One address for each document: any other spelling, ?doc=KEY included, goes to it.
if ($page_vars['moved_to'] !== '') {
	header('Location: ' . RouteHelper::redirectTarget($page_vars['moved_to'], array_diff_key($_GET, array('doc' => ''))), true, 301);
	exit;
}

$session = $page_vars['session'];
$doc_tree = $page_vars['doc_tree'];
$selected_doc = $page_vars['selected_doc'];
$rendered_html = $page_vars['rendered_html'];
$page_title = $page_vars['page_title'];
$error = $page_vars['error'];
$base_url = $page_vars['base_url'];
$meta_description = $page_vars['meta_description'];

// A document that is not there is a 404, with the list of the ones that are.
if ($error !== '') {
	http_response_code(404);
	$is_valid_page = false;
}

$page = new PublicPage();
$header_options = array(
	'is_valid_page' => $is_valid_page ?? true,
	'title' => empty($selected_doc) ? 'Documentation' : ($page_title . ' | Documentation'),
);
if ($error === '') {
	$header_options['canonical_url'] = DocsScanner::published_address(empty($selected_doc) ? '' : $selected_doc);
}
if (!empty($meta_description)) {
	$header_options['meta_description'] = $meta_description;
} elseif (empty($selected_doc)) {
	$header_options['meta_description'] = 'Platform documentation.';
}
$page->public_header($header_options);
?>

<div class="jy-ui">

<!-- Generated subsystem CSS (markdown renderer + docs viewer layout); not hand-written
     page styling, so it remains inline rather than moving into the kit stylesheet. -->
<style>
	<?php echo MarkdownRenderer::get_css(); ?>
	<?php echo DocsScanner::get_layout_css(); ?>
</style>

<section class="jy-docs-section">
	<div class="container">
		<?php echo DocsScanner::render_viewer($doc_tree, $selected_doc, $rendered_html, $error, $base_url); ?>
	</div>
</section>

</div>

<?php
$page->public_footer(array('track' => true));
?>
