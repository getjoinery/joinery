<?php
/**
 * /joinery_sso/start — begin a sign-in through a site this site accepts. It sends the browser on; the page is seen only when the sign-in cannot start.
 *
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_start_logic.php'));

$page_vars = process_logic(sso_start_logic(array_merge($_GET, $params ?? array())));

$page = new PublicPage();
$hoptions = array('title' => 'Sign in');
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
