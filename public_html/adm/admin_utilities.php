<?php
/** @joinery-admin class=config */

require_once(PathHelper::getIncludePath('adm/logic/admin_utilities_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

$page_vars = process_logic(admin_utilities_logic(array_merge($_GET, $_POST)));

$session = $page_vars['session'];

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> NULL,
	'page_title' => 'Utilities',
	'readable_title' => 'Utilities',
	'breadcrumbs' => array(
		'Utilities'=>'',
	),
	'session' => $session,
)
);

$pageoptions['title'] = "Utilities";
$page->begin_box($pageoptions);

echo '<h3>General Utilities</h3>';

echo '<h4>Update database script</h4>';
// Buttons (POST), not links: a link is a GET any other site can make the browser follow.
echo '<div style="display: flex; flex-direction: column; align-items: flex-start; gap: 6px;">';
echo AdminPage::action_button('Update database', '/utils/update_database', array('class' => 'btn btn-secondary btn-wrap'));
echo AdminPage::action_button('Update database (verbose)', '/utils/update_database', array(
	'hidden' => array('verbose' => 1), 'class' => 'btn btn-secondary btn-wrap'));
echo AdminPage::action_button('Upgrade database (fix mismatched column types)', '/utils/update_database', array(
	'hidden' => array('upgrade' => 1), 'class' => 'btn btn-secondary btn-wrap'));
echo AdminPage::action_button('Cleanup database (delete unused fields)', '/utils/update_database', array(
	'hidden' => array('cleanup' => 1), 'class' => 'btn btn-danger btn-wrap',
	'confirm' => 'Delete every column no data class declares? Their data is gone for good.', 'confirm_style' => 'danger'));
echo '</div>';

echo '<h4>Pictures</h4>';
echo '<p>Makes every size of every stored picture again, and tries again the ones that were too large. A site with many pictures runs <code>php utils/regenerate_image_sizes.php</code> on the server: a run from here ends at the web time limit, and the next one starts over.</p>';
echo AdminPage::action_button('Make picture sizes again', '/utils/regenerate_image_sizes', array('class' => 'btn btn-secondary btn-wrap', 'requires' => 8));

echo '<h4>Record numbers</h4>';
echo '<p>Moves each table\'s number counter past its highest record, after records were brought in with their own numbers.</p>';
echo AdminPage::action_button('Fix record numbers', '/utils/fix_sequences', array('class' => 'btn btn-secondary btn-wrap', 'requires' => 10));

$page->end_box();

$page->admin_footer();

?>
