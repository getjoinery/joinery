<?php
/**
 * /unlock_app: lets a phone open its person's Private content from now on.
 * The Joinery app opens it in the phone's own browser sheet, where nobody is
 * signed in; the request is in the address after the #, which no server sees
 * (AppUnlock, docs/sealed_vault.md). assets/js/unlock-app.js runs it.
 *
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));

if (!headers_sent()) {
	header('Cache-Control: no-store');
}

$page = new PublicPage();
$page->needs_vault_client();
$page->public_header(array(
	'title'                 => 'Private content on your phone',
	'header_only'           => true,
	'noindex'               => TRUE,
	'credential_in_address' => true,
	'consent_banner'        => false,
));
?>
<div class="jy-ui">
<div class="auth-page">
	<div class="auth-card" id="unlock-app">

		<div class="auth-logo"><?php $page->get_logo(); ?></div>

		<h3 id="unlock-app-title">Let this phone open your Private content from now on?</h3>
		<div id="unlock-app-ask" hidden>
			<p>Your mail, calendar and protected chats.</p>
			<p>Go on only if you just tapped Set Up in the app.</p>
			<p class="jy-auth-hint" id="unlock-app-name" hidden></p>

			<div id="unlock-app-passkey" hidden>
				<button type="button" class="btn btn-primary jy-w-full" id="unlock-app-passkey-btn">Use a Passkey</button>
			</div>

			<div id="unlock-app-passphrase" hidden>
				<?php
				$formwriter = $page->getFormWriter('unlock-app-form', array('action' => '', 'method' => 'POST'));
				$formwriter->begin_form();
				$formwriter->passwordinput('unlock_app_phrase', 'Passphrase', array('required' => true, 'autocomplete' => 'off'));
				?>
				<div id="unlock-app-code" hidden>
				<?php $formwriter->textinput('unlock_app_code', 'Code from your authenticator app', array('autocomplete' => 'one-time-code', 'inputmode' => 'text')); ?>
				</div>
				<div class="jy-form-actions">
				<?php $formwriter->submitbutton('unlock_app_submit', 'Continue', array('class' => 'btn btn-primary')); ?>
				</div>
				<?php $formwriter->end_form(); ?>
			</div>
		</div>

		<p id="unlock-app-status" role="status">One moment.</p>
		<p id="unlock-app-back" hidden><a class="btn btn-primary jy-w-full" id="unlock-app-back-link">Back to the App</a></p>
	</div>
</div>
</div>

<?php
echo PageScript::src('assets/js/unlock-app.js');
$page->public_footer(array('header_only' => true));
?>
