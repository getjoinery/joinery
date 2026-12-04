<?php
/** @joinery-admin level=5 */
/**
 * The Help window: the Help panel (assets/js/support_panel.js) in a browser
 * window of its own, opened by the panel's Pop out button. The panel finds
 * [data-support-window] here and fills the window; the admin header's Help
 * menu brings its script.
 *
 * @version 1.0.0
 */

$page = new AdminPage();
$page->admin_header(array(
	'page_title'     => 'Help',
	'readable_title' => 'Help',
	'breadcrumbs'    => array('Help' => ''),
	'session'        => SessionControl::get_instance(),
));
$offered = class_exists('SiteSupportThread') && SupportChatClient::enabled();
?>
<div class="jy-ui" data-support-window>
	<p><?php echo $offered ? 'Opening Help…' : 'Help is not offered on this site.'; ?></p>
</div>
<?php
$page->admin_footer();
