<?php
/**
 * Setup wizard step: Help from getjoinery (specs/wizard_help_from_getjoinery.md;
 * the beta permissions of specs/implemented/beta_break_glass_root_access.md 4.2).
 * Included by views/setup.php with $page, $viewer, $permission, $settings in scope.
 *
 * Top to bottom: connecting this site to getjoinery for management (the same
 * credential-free request the Management Node page makes), the log box right
 * under it, automatic problem reports, and emergency root access where the
 * install offered it. Every box starts unticked; emergency root access shows
 * ticked only once the owner has answered the step and kept it. Once off it
 * shows as off, with no checkbox: it cannot be turned back on.
 *
 * Connect saves the log box and nothing else: the other boxes are answered by
 * Save and continue, so pressing Connect never retires the root password.
 *
 * @version 2.1 - a join that failed or was rejected says so and offers Connect again; a pending join offers its
 *                claim link on https only, as the Management Node page does (reviewer2 B1, B7)
 * @version 2.0 - Help from getjoinery: the Connect block, by the site's join state, above the log box; every box
 *                starts unticked (owner's copy, 2026-11-28)
 * @version 1.3 - offers automatic problem reports (problem_reports_auto_send), unticked unless already on
 * @version 1.2 - log access reads as one plain sentence, no help text
 * @version 1.1 - the line saying nothing reads the logs yet shows only on a site not yet connected (reviewer2 B1)
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('includes/BetaPermissions.php'));

$beta_offered  = BetaPermissions::root_access_offered();
$beta_root_on  = BetaPermissions::root_access_on();
$beta_answered = SetupSteps::hasDecision('beta_permissions', NULL);
$beta_hosted   = HostedPlanNotice::hostedHere();
$beta_state    = BetaPermissions::join_state();
$beta_request  = BetaPermissions::join_request();
$beta_status   = (string)($beta_state['status'] ?? '');
$beta_fpr      = (string)($beta_state['fingerprint'] ?? '');
$beta_services = rtrim(trim((string)$settings->get_setting('services_url')), '/');
$beta_join_host = BetaPermissions::join_host();
$beta_ours     = $beta_join_host !== '' && $beta_join_host === BetaPermissions::services_host();

$formwriter = $page->getFormWriter('setup-beta-permissions', array('action' => '/setup', 'method' => 'POST'));
$formwriter->begin_form();
$formwriter->hiddeninput('action', '', array('value' => 'beta_permissions_save'));
$formwriter->hiddeninput('step', '', array('value' => 'beta_permissions'));
?>
<h4>Joinery can do automatic updates and maintenance</h4>
<p>These settings help us keep your site running and help you when something goes wrong. You can change or turn off any of them later.</p>

<div class="jy-fieldset">
	<h5>Connect this site to getjoinery for management</h5>
	<p>Joinery installs upgrades and security patches for you, watches your site's health, and fixes problems it finds, such as restarting a stuck service.</p>
	<ul style="list-style:disc; padding-left:1.25rem">
		<li><strong>What we see:</strong> things like whether your services are running, versions, disk space, certificates, error counts and types, and how far setup has got.</li>
		<li><strong>What we never see:</strong> your emails, members, messages, files or keys.</li>
		<li><strong>What we can do:</strong> install upgrades and security patches, restart a stuck service, or restart the server, which may make your site unavailable for a minute or two.</li>
		<li><strong>What we can't do:</strong> change or delete your content, prevent you from logging in to your site, access the content of backups, or change passwords or passkeys.</li>
	</ul>
<?php
if ($beta_hosted) {
	echo '<p><strong>getjoinery manages this site.</strong></p>';
} elseif ($beta_status === 'connected') {
	if ($beta_ours) {
		echo '<p><strong>Connected to getjoinery.</strong> To disconnect, use the <a href="/admin/admin_management_node">Management Node page</a>.</p>';
	} else {
		echo '<p><strong>Managed by <code>' . htmlspecialchars($beta_join_host) . '</code>.</strong> The log box below applies to it. '
			. 'Its connection is on the <a href="/admin/admin_management_node">Management Node page</a>.</p>';
	}
} elseif ($beta_status === 'pending' && $beta_fpr !== '') {
	// Waiting for the owner to claim it. The link is offered on https only,
	// as the Management Node page offers it: the owner signs in there.
	$beta_claim_at = rtrim((string)($beta_state['url'] ?? $beta_request['url'] ?? ''), '/');
	echo '<p>Almost there: sign in to getjoinery to finish connecting this site. It is connected as soon as you do.</p>';
	if (preg_match('#^https://[^/\s]+$#', $beta_claim_at)) {
		echo '<p><a class="btn btn-primary" target="_blank" rel="noopener" href="'
			. htmlspecialchars($beta_claim_at . '/profile/server_manager?claim=' . rawurlencode($beta_fpr)) . '">Finish connecting on getjoinery</a> '
			. '<a href="/setup?step=beta_permissions">Refresh</a></p>';
	} else {
		echo '<p>Finish on the <a href="/admin/admin_management_node">Management Node page</a>.</p>';
	}
} elseif ($beta_status === '' && !empty($beta_request)) {
	echo '<p>Connecting... This takes a few seconds. <a href="/setup?step=beta_permissions">Refresh</a></p>';
} else {
	// Not connected: never asked, or an ask that failed or was rejected,
	// which says why. Connect asks afresh.
	if ($beta_status === 'rejected') {
		echo '<div class="jy-alert jy-alert-error">The request to connect was rejected. You can ask again.</div>';
	} elseif ($beta_status === 'error') {
		echo '<div class="jy-alert jy-alert-error">This site could not reach getjoinery: '
			. htmlspecialchars((string)($beta_state['error'] ?? 'no answer')) . '. It keeps trying; you can also ask again.</div>';
	}
	echo '<div class="jy-mt-2" style="margin-bottom:12px">';
	$formwriter->submitbutton('btn_help_connect', 'Connect to getjoinery', array('value' => '1', 'class' => 'btn btn-primary'));
	echo '</div>';
}

echo $formwriter->checkboxinput('allow_log_access', "Also let getjoinery read this site's logs. When something breaks, the error logs usually say why. "
	. 'We are very careful not to allow any of your personal data to leave your site.', array(
	'checked' => BetaPermissions::log_access_on(),
));
?>
</div>

<h5>Automatic problem reports</h5>
<?php
// Automatic problem reports: off until the owner ticks it here or in Settings.
echo $formwriter->checkboxinput('allow_auto_reports', 'Send us a report automatically when something breaks. It says what failed and where, never who or what data.', array(
	'checked' => (bool)(int)$settings->get_setting('problem_reports_auto_send', true, true),
));

if ($beta_offered) {
	echo '<h5>Emergency root access</h5>';
	if ($beta_root_on) {
		// Unticked until the owner has answered the step and kept it: saving
		// the step with it unticked retires the password, as unticking does.
		echo $formwriter->checkboxinput('keep_root_access', 'Allow emergency (full) access to this box only as a last resort. '
			. 'The password is encrypted and locked and you will be notified if we access it. '
			. 'This is a beta-only service and all passwords will be deleted at the end of the beta.', array(
			'checked' => $beta_answered,
		));
	} else {
		?>
<p class="jy-muted">Emergency root access is off. It cannot be turned back on.</p>
		<?php
	}
}
?>
<div class="jy-mt-2">
	<?php echo $formwriter->submitbutton('btn_beta_permissions', 'Save and continue', array('class' => 'btn btn-primary')); ?>
</div>
<?php
$formwriter->end_form();
