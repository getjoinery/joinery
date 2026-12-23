<?php
/** @joinery-admin class=content */
/**
 * Admin Components List
 *
 * List all component instances in the system.
 *
 * @see /specs/page_component_system.md
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('data/components_class.php'));

$session = SessionControl::get_instance();
$session->set_return();

// Handle delete action
if (isset($_POST['action']) && $_POST['action'] == 'delete') {
	$content = new PageContent($_POST['pac_page_content_id'], TRUE);
	$content->assert_found();
	$content->soft_delete();
	header("Location: /plugins/joinery_pages/admin/admin_components");
	exit();
}

// Searches title and slug
$searchterm = is_string($_GET['searchterm'] ?? null) ? trim($_GET['searchterm']) : '';

// Pagination
$numperpage = 25;
$offset = isset($_GET['offset']) ? intval($_GET['offset']) : 0;

// Build search options - only show component instances
$search_options = array(
	'deleted' => false,
	'components_only' => true
);
if ($searchterm !== '') {
	$search_options['any'] = array('title_like' => $searchterm, 'slug_like' => $searchterm);
}

// Load components
$contents = new MultiPageContent(
	$search_options,
	array('pac_title' => 'ASC'),
	$numperpage,
	$offset
);
$numrecords = $contents->count_all();
$contents->load();

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'pages',
	'page_title' => 'Components',
	'readable_title' => 'Components',
	'breadcrumbs' => array(
		'Pages' => '/plugins/joinery_pages/admin/admin_pages',
		'Components' => '',
	),
	'session' => $session,
));

// Table
$headers = array("Slug", "Title", "Type", "Actions");
$altlinks = array('Add Component' => '/plugins/joinery_pages/admin/admin_component_edit');
$pager = new Pager(array('numrecords' => $numrecords, 'numperpage' => $numperpage, 'offset' => $offset));
$table_options = array(
	'altlinks' => $altlinks,
	'title' => 'Components',
	'search_on' => TRUE
);
$page->tableheader($headers, $table_options, $pager);

foreach ($contents as $content) {
	$rowvalues = array();

	// Slug
	$slug = $content->get('pac_location_name');
	array_push($rowvalues, Markup::format('<code>%s</code>', (string)$slug));

	// Title
	$title = $content->get('pac_title') ?: '(no title)';
	array_push($rowvalues, $title);

	// Component Type
	$component_type = $content->get_component_type();
	if ($component_type) {
		$type_name = $component_type->get('com_title');
		$type_key = $component_type->get('com_type_key');
		array_push($rowvalues, Markup::format('%s <small class="text-muted">(%s)</small>', $type_name, $type_key));
	} else {
		array_push($rowvalues, Markup::of('<span class="text-muted">Unknown</span>'));
	}

	// Actions
	$edit_link = Markup::format('<a href="/plugins/joinery_pages/admin/admin_component_edit?pac_page_content_id=%d" class="btn btn-sm btn-outline-primary me-1">Edit</a>', $content->key);

	$delete_form = Markup::of(AdminPage::action_button('Delete', '', [
		'hidden'  => ['action' => 'delete', 'pac_page_content_id' => $content->key],
		'model'   => $content,
		'verb'    => 'soft_delete',
		'confirm' => 'Are you sure you want to delete this component?',
		'class'   => 'btn btn-sm btn-outline-danger',
	]));

	array_push($rowvalues, Markup::join(array($edit_link, $delete_form)));

	$page->disprow($rowvalues);
}

$page->endtable($pager);

$page->admin_footer();
?>
