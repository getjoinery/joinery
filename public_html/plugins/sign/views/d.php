<?php
/**
 * The signer's page (/sign/d?t=...): cover, consent, the document, adopt a
 * signature, finish, done; or a plain status once the link is no longer for
 * signing.
 *
 * Opening the page logs nothing and changes nothing: mail scanners open every
 * link in a message. The page is drawn by assets/js/sign-signer.js from where
 * the link stands, and everything after it is a sessionless API action that
 * carries the token.
 *
 * @version 1.2.0 - credential_in_address in place of its own referrer header, tracking switch and page-view switch
 * @version 1.1.0
 */

// No cache may keep the page: the token is in its address
// (credential_in_address, below, keeps the address from going anywhere).
header('Cache-Control: no-store');

require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
try {
	$state = SignSigning::state(SignSigning::resolve($token));
} catch (SignRefusal $e) {
	$state = array('step' => 'invalid', 'title' => '', 'sender' => '', 'name' => '');
}

$page = new PublicPage();
$page->public_header(array(
	'title'         => $state['title'] !== '' ? 'Sign: ' . $state['title'] : 'Sign a document',
	'header_only'   => true,
	// The token is in this page's address: no referrer, no analytics snippet,
	// no page-view row, not indexed.
	'credential_in_address' => true,
));

$asset = function (string $path): string {
	return $path . '?v=' . (@filemtime(PathHelper::getIncludePath(ltrim($path, '/'))) ?: '1');
};
?>
<link rel="stylesheet" href="<?php echo $asset('/plugins/sign/assets/css/sign-signer.css'); ?>">
<div class="jy-ui jy-sign-app" id="sign-app">
	<noscript><p>Signing needs JavaScript. Turn it on in your browser and reload this page.</p></noscript>
</div>
<script id="sign-boot" type="application/json"><?php
	echo json_encode(array('token' => $state['step'] === 'invalid' ? '' : $token, 'state' => $state),
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
?></script>
<script src="<?php echo $asset('/assets/js/joinery-pdf-pages.js'); ?>"></script>
<?php if (!empty($state['passkey'])) { // a signer who can confirm with a passkey ?>
<script src="<?php echo $asset('/assets/js/passkeys.js'); ?>"></script>
<?php } ?>
<script src="<?php echo $asset('/plugins/sign/assets/js/sign-signer.js'); ?>"></script>
<?php
$page->public_footer();
