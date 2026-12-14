<?php
/**
 * Setup wizard step: Help from Joinery (specs/wizard_help_from_getjoinery.md;
 * the beta permissions of specs/implemented/beta_break_glass_root_access.md 4.2).
 * Included by views/setup.php with $page, $viewer, $permission, $settings in scope.
 *
 * Top to bottom: connecting this site to getjoinery for management (the same
 * credential-free request the Management Node page makes), with what it sees
 * and does as two groups of a tick and a cross, then the log box and the
 * automatic problem reports box together, and emergency root access where the
 * install offered it. The log and reports boxes show ticked until the owner
 * has answered them; emergency root access shows ticked only once the owner
 * has answered the step and kept it. Once off it shows as off, with no
 * checkbox: it cannot be turned back on.
 *
 * One action button at a time: Connect alone until the site has asked to
 * connect, then the boxes with Save and continue. Connect saves nothing, so
 * pressing it never retires the root password.
 *
 * @version 2.3 - one action button: Connect alone until the site has asked to connect, then the boxes and Save and
 *                continue; titled Help from Joinery (owner, 2026-12-13)
 * @version 2.2 - no intro and no frame; what we see and do drawn as two groups (tick, cross); the log and reports boxes sit
 *                together, reworded, and show ticked until answered (owner, 2026-12-13)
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

// One action at a time. Until the site has asked to connect, the step offers
// Connect and nothing else; once it has (asking, waiting, connected, or
// managed by getjoinery already) it offers the boxes and Save and continue.
$beta_asked = true;

$formwriter = $page->getFormWriter('setup-beta-permissions', array('action' => '/setup', 'method' => 'POST'));
$formwriter->begin_form();
$formwriter->hiddeninput('action', '', array('value' => 'beta_permissions_save'));
$formwriter->hiddeninput('step', '', array('value' => 'beta_permissions'));
?>
<h5>Connect this site to getjoinery for management</h5>
<p>Joinery installs upgrades and security patches for you, watches your site's health, and fixes problems it finds, such as restarting a stuck service.</p>
<div class="setup-facts">
	<section>
		<h6>What we see</h6>
		<ul>
			<li class="is-yes">Things like whether your services are running, versions, disk space, certificates, error counts and types, and how far setup has got.</li>
			<li class="is-no"><strong>Never</strong> your emails, members, messages, files or keys.</li>
		</ul>
	</section>
	<section>
		<h6>What we can do</h6>
		<ul>
			<li class="is-yes">Install upgrades and security patches, restart a stuck service, or restart the server, which may make your site unavailable for a minute or two.</li>
			<li class="is-no"><strong>Never</strong> change or delete your content, prevent you from logging in to your site, access the content of backups, or change passwords or passkeys.</li>
		</ul>
	</section>
</div>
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
	$beta_asked = false;
	if ($beta_status === 'rejected') {
		echo '<div class="jy-alert jy-alert-error">The request to connect was rejected. You can ask again.</div>';
	} elseif ($beta_status === 'error') {
		echo '<div class="jy-alert jy-alert-error">This site could not reach getjoinery: '
			. htmlspecialchars((string)($beta_state['error'] ?? 'no answer')) . '. It keeps trying; you can also ask again.</div>';
	}
	echo '<div class="jy-mt-2">';
	$formwriter->submitbutton('btn_help_connect', 'Connect to getjoinery', array('value' => '1', 'class' => 'btn btn-primary'));
	echo '</div>';
}

if ($beta_asked) {
	// Both boxes show ticked until the owner has answered them: the log box
	// until its switch is first used, the reports box
	// until the step is answered. After that each shows what was saved.
	$beta_log_unused = (string)$settings->get_setting('agent_log_access_notice_seen', true, true) === '';
	echo $formwriter->checkboxinput('allow_log_access', 'Let getjoinery.com read the site logs for troubleshooting. We do not send any private data.', array(
		'checked' => BetaPermissions::log_access_on() || $beta_log_unused,
	));
	echo $formwriter->checkboxinput('allow_auto_reports', 'Send automatic problem reports if something goes wrong', array(
		'checked' => !$beta_answered || (bool)(int)$settings->get_setting('problem_reports_auto_send', true, true),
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
	echo '<div class="jy-mt-2">';
	echo $formwriter->submitbutton('btn_beta_permissions', 'Save and continue', array('class' => 'btn btn-primary'));
	echo '</div>';
}
$formwriter->end_form();
