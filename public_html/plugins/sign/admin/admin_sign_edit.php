<?php
/** @joinery-admin level=8 */
/**
 * Signatures editor - place the boxes on a draft, name the signers, send it.
 *
 * The page is drawn by plugins/sign/assets/js/sign-editor.js from the JSON
 * below; the PDF's pages are drawn by assets/js/joinery-pdf-pages.js.
 *
 * @version 1.0.0
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/sign/admin/logic/admin_sign_edit_logic.php'));

$page_vars = process_logic(admin_sign_edit_logic(array_merge($_GET, $_POST)));
extract($page_vars);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'sign-admin',
	'breadcrumbs' => array('Signatures' => '/plugins/sign/admin/admin_sign', (string)$request->get('snr_title') => ''),
	'session' => $session,
));

$asset = function (string $path): string {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
echo '<link rel="stylesheet" href="' . $asset('/plugins/sign/assets/css/sign-admin.css') . '">';
echo '<div class="jy-ui jy-sign-editor" id="sign-editor"><noscript><p>The editor needs JavaScript.</p></noscript></div>';
echo '<script id="sign-boot" type="application/json">'
	. json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
	. '</script>';
echo '<script src="' . $asset('/assets/js/joinery-pdf-pages.js') . '"></script>';
echo '<script src="' . $asset('/plugins/sign/assets/js/sign-editor.js') . '"></script>';

$page->admin_footer();
