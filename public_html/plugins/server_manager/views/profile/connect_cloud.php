<?php
/**
 * Connect page — /profile/server_manager/connect_cloud
 *
 * A customer-cloud hosting buyer links (or re-links) their Linode account
 * here; their provisions and setup progress are shown below. The Connect
 * button is a single-button action form (no user-entered fields).
 *
 * @version 1.6 - Disconnect: a member takes the connection back
 * @version 1.5 - says the server's size and Linode's price, and what access is asked (walkthrough 65, 72)
 * @version 1.4 - buttons and colours follow the theme: the page sits in the jy-ui kit, buttons are btn btn-primary / btn-secondary, colours are theme tokens
 * @version 1.3 - the reload is data-jy-reload-after
 * @version 1.2 - not found where this site does not sell hosting (SmHosting)
 * @version 1.1 - an expired grant renders as expired with a Reconnect button, never as connected
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getThemeFilePath('PublicPage.php', 'includes'));
require_once(PathHelper::getThemeFilePath('profile_connect_cloud_logic.php', 'logic', 'system', null, 'server_manager'));

// A buyer's page exists only where this site sells hosting (SmHosting).
SmHosting::not_found_unless_enabled();

$page_vars = process_logic(profile_connect_cloud_logic(array_merge($_GET, $_POST, $params ?? [])));
extract($page_vars);

$status_labels = array(
	'pending_connect' => 'Waiting for your account connection',
	'ready'           => 'Queued. The whole build takes ' . SmHosting::BUILD_TIME,
	'booting'         => 'Your server is starting',
	'installing'      => 'Installing your site',
	'done'            => 'Ready',
	'failed'          => 'Needs attention — our team has been notified',
);

$page = new PublicPage();
$hoptions = array(
	'title' => 'Your Server Account',
	'breadcrumbs' => array(
		'Your Server Account' => '',
	),
);
$page->public_header($hoptions, NULL);

echo PublicPage::BeginPage('Your Server Account', $hoptions);
echo '<div class="jy-ui">';
?>

<?php if ($message): ?>
	<p class="smcc-message"><?php echo htmlspecialchars($message); ?></p>
<?php endif; ?>

<section class="smcc-connect">
<?php if ($account_connected && !empty($grant_expired)): ?>
	<p class="smcc-message">Your Linode grant expired<?php echo $grant_expires !== '' ? ' at ' . htmlspecialchars($grant_expires) . ' UTC' : ''; ?>. A grant lasts two hours and cannot be refreshed, so no server can be created until you reconnect.</p>
	<form method="post" action="/profile/server_manager/connect_cloud">
		<input type="hidden" name="action" value="connect">
		<button type="submit" class="btn btn-primary">Reconnect your Linode account</button>
	</form>
	<form method="post" action="/profile/server_manager/connect_cloud">
		<input type="hidden" name="action" value="disconnect">
		<button type="submit" class="smcc-reconnect-btn">Disconnect</button>
	</form>
<?php elseif ($account_connected): ?>
	<p class="smcc-connected">✓ Your Linode account is connected. Servers are created in your account and billed directly to you by Linode.</p>
	<form method="post" action="/profile/server_manager/connect_cloud">
		<input type="hidden" name="action" value="connect">
		<button type="submit" class="smcc-reconnect-btn">Reconnect</button>
	</form>
	<form method="post" action="/profile/server_manager/connect_cloud">
		<input type="hidden" name="action" value="disconnect">
		<button type="submit" class="smcc-reconnect-btn">Disconnect</button>
	</form>
<?php else: ?>
	<h2>Connect your Linode account</h2>
	<p>Your site runs on a server in your own Linode account — billed directly to you by Linode, with no markup from us. Connect your account and everything else is automatic.</p>
	<ul class="smcc-facts">
		<li><strong>The server:</strong> <?php echo htmlspecialchars(ManagedSiteDraft::OWN_LINODE_SERVER); ?></li>
		<?php
		// What the Connect button asks for (profile_connect_cloud_logic): server
		// access alone for a site waiting to be built, more for moving an address.
		$smcc_build_only = false;
		foreach ($provisions as $smcc_p) {
			if ((string)$smcc_p->get('cvp_status') === 'pending_connect' && ManagedSiteDraft::plan_of($smcc_p) === 'own_linode') { $smcc_build_only = true; }
		}
		?>
		<li><strong>What we ask Linode for:</strong>
			<?php if ($smcc_build_only): ?>permission to create and manage servers in your account, and nothing else.
			<?php else: ?>permission to create and manage servers and their IP addresses, and to read your firewalls.
			<?php endif; ?>
			We do not see your billing details. The permission ends on its own after two hours.</li>
	</ul>
	<?php if ($provider_configured): ?>
	<form method="post" action="/profile/server_manager/connect_cloud">
		<input type="hidden" name="action" value="connect">
		<button type="submit" class="btn btn-primary">Connect your Linode account</button>
	</form>
	<?php endif; ?>
	<?php if ($referral_url): ?>
	<p class="smcc-signup">Don't have a Linode account yet?
		<a href="<?php echo htmlspecialchars($referral_url); ?>" target="_blank" rel="noopener">Create one here</a>
		— new accounts get a $100 credit. Then come back and connect.</p>
	<?php endif; ?>
<?php endif; ?>
</section>

<?php if (count($provisions) > 0): ?>
<section class="smcc-provisions">
	<h2>Your sites</h2>
	<table class="smcc-table">
		<thead><tr><th>Domain</th><th>Status</th></tr></thead>
		<tbody>
		<?php foreach ($provisions as $provision): ?>
			<tr>
				<td><?php echo htmlspecialchars($provision->get('cvp_domain')); ?></td>
				<td><?php echo htmlspecialchars($status_labels[$provision->get('cvp_status')] ?? $provision->get('cvp_status')); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endif; ?>

<style>
.smcc-message { padding: 12px 16px; background: var(--jy-color-info-bg); border-radius: 4px; }
.smcc-connect { margin: 1.5em 0; }
.smcc-connected { color: var(--jy-color-success); font-weight: bold; }
.smcc-facts { margin: 1em 0; padding-left: 1.2em; }
.smcc-facts li { margin: .35em 0; }
.smcc-signup { color: var(--jy-color-text-muted); margin-top: 1em; }
.smcc-reconnect-btn { background: none; border: 0; color: var(--jy-color-link); cursor: pointer; padding: 0; text-decoration: underline; font-size: .9em; }
.smcc-table { border-collapse: collapse; width: 100%; }
.smcc-table th, .smcc-table td { text-align: left; padding: 8px 12px; border-bottom: 1px solid var(--jy-color-border); }
</style>

<?php if ($in_progress): ?>
<?php /* Follow setup progress while a provision is mid-pipeline. */ ?>
<span hidden data-jy-reload-after="30"></span>
<?php endif; ?>

<?php
echo '</div>';
echo PublicPage::EndPage($hoptions);
$page->public_footer();
?>
