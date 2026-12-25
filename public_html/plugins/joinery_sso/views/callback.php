<?php
/**
 * /joinery_sso/callback — the browser is back from the home site. It signs the person in and sends them on; the page is seen only when the sign-in was refused.
 *
 * @version 1.1 - credential_in_address: the sign-in code goes nowhere from this page
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_callback_logic.php'));

$page_vars = process_logic(sso_callback_logic(array_merge($_GET, $params ?? array())));

$page = new PublicPage();
$hoptions = array('title' => 'Sign in', 'credential_in_address' => true);
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Sign in', $hoptions);
?>
<div class="jy-ui">
	<p role="alert"><?php echo htmlspecialchars((string)($page_vars['refusal'] ?? 'This sign-in could not be finished.'), ENT_QUOTES, 'UTF-8'); ?></p>
	<p><a class="btn btn-primary" href="/login">Back to the sign-in page</a></p>
</div>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(array('track' => FALSE));
