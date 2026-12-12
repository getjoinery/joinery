<?php
/**
 * /joinery_sso/approve — the home site asks its signed-in person, once per
 * site, whether to sign them in there. Continue is a POST; after the first
 * time the page passes straight through.
 *
 * @version 1.0
 */
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getIncludePath('plugins/joinery_sso/logic/sso_approve_logic.php'));

$page_vars = process_logic(sso_approve_logic(array_merge($_GET, $_POST, $params ?? array())));

$page = new PublicPage();
$hoptions = array('title' => 'Sign in to another site');
$page->public_header($hoptions, NULL);
echo PublicPage::BeginPage('Sign in to another site', $hoptions);
?>
<div class="jy-ui">
<?php if (!empty($page_vars['refusal'])): ?>
	<p role="alert"><?php echo htmlspecialchars((string)$page_vars['refusal'], ENT_QUOTES, 'UTF-8'); ?></p>
<?php else:
	$site = $page_vars['site'];
	$user = $page_vars['user'];
?>
	<p>Sign in to <strong><?php echo htmlspecialchars($site->host(), ENT_QUOTES, 'UTF-8'); ?></strong> as <?php echo htmlspecialchars($user->display_name(), ENT_QUOTES, 'UTF-8'); ?>?</p>
	<p>It will be told your name and your email address (<?php echo htmlspecialchars((string)$user->get('usr_email'), ENT_QUOTES, 'UTF-8'); ?>), now and each time you sign in there. It is not told your password, and you will not be asked again for this site.</p>
	<?php
	$formwriter = $page->getFormWriter('sso_approve', array('action' => '/joinery_sso/approve', 'method' => 'POST'));
	$formwriter->begin_form();
	$formwriter->hiddeninput('site', '', array('value' => (string)$site->get('jss_address')));
	$formwriter->hiddeninput('ticket', '', array('value' => (string)$page_vars['ticket']));
	$formwriter->hiddeninput('challenge', '', array('value' => (string)$page_vars['challenge']));
	$formwriter->hiddeninput('approve', '', array('value' => '1'));
	$formwriter->submitbutton('btn_submit', 'Continue', array('class' => 'btn btn-primary'));
	$formwriter->end_form();
	?>
	<p>Not you? <a href="/logout">Sign out</a> and start again from the other site.</p>
<?php endif; ?>
</div>
<?php
echo PublicPage::EndPage($hoptions);
$page->public_footer(array('track' => FALSE));
