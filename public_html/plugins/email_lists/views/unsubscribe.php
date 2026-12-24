<?php
/**
 * The unsubscribe page of a campaign (/email_lists/unsubscribe?t=...).
 * See logic/unsubscribe_logic.php.
 *
 * @version 1.1 - announcements, for a campaign that did not go to a list
 * @version 1.0
 */
	require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
	require_once(PathHelper::getThemeFilePath('unsubscribe_logic.php', 'logic', 'system', null, 'email_lists', false));

	// A mail service posts to the link itself, so its token is in the address;
	// the page's own form carries it as a field.
	$page_vars = process_logic(unsubscribe_logic(array(
		't'       => $_POST['t'] ?? $_GET['t'] ?? '',
		'confirm' => LibraryFunctions::isFormSubmission(),
	)));
	$page = new PublicPage();
	$page->public_header([
		'title'         => 'Unsubscribe',
		'credential_in_address' => true,
		'header_only'   => true,
	]);
	$name = '<strong>' . htmlspecialchars(html_entity_decode($page_vars['name'], ENT_QUOTES, 'UTF-8')) . '</strong>';
	$what = $page_vars['announcements'] ? 'announcements from ' . $name : $name . ' emails';
?>

<div class="jy-ui">
<div class="auth-page">
	<div class="auth-card">
		<div class="text-center">
			<?php if ($page_vars['state'] === 'ask'): ?>
				<h3>Unsubscribe</h3>
				<p class="text-muted">Stop getting <?php echo $what; ?>?</p>
				<?php
				$formwriter = $page->getFormWriter('form1', ['action' => CampaignUnsubscribe::PAGE_PATH]);
				$formwriter->begin_form();
				$formwriter->hiddeninput('t', '', ['value' => $page_vars['token']]);
				$formwriter->submitbutton('btn_submit', 'Unsubscribe');
				echo $formwriter->end_form();
				?>
			<?php elseif ($page_vars['state'] === 'done'): ?>
				<h3>You're Unsubscribed</h3>
				<p class="text-muted">You will not get <?php echo $what; ?>.</p>
				<?php if ($page_vars['announcements']): ?>
				<p class="text-muted">Mailing lists you joined, and notices about your account or an event you signed up for, are separate.</p>
				<?php endif; ?>
				<a href="/" class="btn btn-primary">Go to the site</a>
			<?php else: ?>
				<h3>This Link Does Not Work</h3>
				<p class="text-muted">It may be incomplete. Try the link at the bottom of the email, or sign in to choose which emails you get.</p>
				<a href="/profile/contact_preferences" class="btn btn-primary">Email preferences</a>
			<?php endif; ?>
		</div>
	</div>
</div>
</div>

<?php
	$page->public_footer(['header_only' => true]);
?>
