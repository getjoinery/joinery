<?php
/** @joinery-admin level=8 */
/**
 * Signatures signing page - the signed-in admin signs a draft whose only
 * signer they are, and downloads it.
 *
 * Drawn by the signer page's own script (plugins/sign/assets/js/sign-signer.js)
 * from the JSON below; `alone` in it is what makes the script sign through the
 * admin's session instead of a link.
 *
 * @version 1.1.0 - passkeys.js, when their passkey confirms
 */

require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/sign/admin/logic/admin_sign_alone_logic.php'));

$page_vars = process_logic(admin_sign_alone_logic(array_merge($_GET, $_POST)));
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
echo '<link rel="stylesheet" href="' . $asset('/plugins/sign/assets/css/sign-signer.css') . '">';
echo '<div class="jy-ui jy-sign-app jy-sign-app--admin" id="sign-app"><noscript><p>Signing needs JavaScript.</p></noscript></div>';
echo '<script id="sign-boot" type="application/json">'
	. json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
	. '</script>';
echo '<script src="' . $asset('/assets/js/joinery-pdf-pages.js') . '"></script>';
if (!empty($boot['state']['passkey'])) {
	echo '<script src="' . $asset('/assets/js/passkeys.js') . '"></script>';
}
echo '<script src="' . $asset('/plugins/sign/assets/js/sign-signer.js') . '"></script>';

$page->admin_footer();
