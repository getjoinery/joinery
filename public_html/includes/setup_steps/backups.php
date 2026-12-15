<?php
/**
 * Setup wizard step: Backups (specs/setup_wizard.md § Step 8).
 * Two questions, one at a time: where backups go (rows: Joinery's storage
 * when it is offered, or a storage account of the owner's own with its form;
 * save_target / test_target / services_shelf_use), then the
 * RecoveryKeySetupPanel embedded whole. Nightly activation has no section —
 * it happens by itself when the target and the proven key both exist
 * (BackupNightly::maybe_activate), which the step's intro copy promises. All
 * POSTs go to /setup and are forwarded to admin_backups_logic. Included by
 * views/setup.php with $page, $settings in scope.
 *
 * @version 2.12 - the storage popup says to turn on Object Lock, what it buys and which key permissions it needs: a new
 *                target locks where the bucket and key allow (BackupTargetForm 1.9)
 * @version 2.11 - one question a screen (assets/js/setup/backups.js): where backups go, as rows with Store them with Joinery
 *                first and chosen when it is offered, then the storage account's fields; the recovery key follows once
 *                that is answered; far fewer words, and the storage services are a popup
 * @version 2.10 - storing backups with getjoinery shows only on a site already linked (ServicesClient::offered)
 * @version 2.9 - the Connect offer says, before the press, that the storage is a paid service for a self-hosted site
 * @version 2.8 - a connected site is told getjoinery backup storage is a paid service for a self-hosted site, and where it is bought
 * @version 2.7 - getjoinery backup storage is offered first, before a bucket of the owner's own: Connect, then one
 *                button; a target there shows as the service, with no bucket (specs/easy_signup_completion.md WP4)
 * @version 2.6 - the bucket note says the form takes any listed service, not only the three it names
 * @version 2.5 - the target form is BackupTargetForm (every catalogue provider); a wizard target is saved enabled
 *                and becomes the scheduled one as it is saved; the step shows that target, never the newest enabled.
 *                The form posted no Enabled box, so the target it saved was disabled and never scheduled
 * @version 2.4 - shows and tests the target backups go to (backup_target_id), not the first by name
 * @version 2.3 - on a site a management node backs up, the target section states that
 *                (as the Backups admin page does) instead of offering a bucket form
 * @version 2.2
 */
require_once(PathHelper::getIncludePath('data/backup_targets_class.php'));
require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));

// The target the step shows and tests is the one backups go to: the
// backup_target_id setting. Before one is chosen, it is the newest enabled
// target, which is the one setup_logic chooses when the step is saved.
$setup_bk_target = null;
$setup_bk_chosen = (int)$settings->get_setting('backup_target_id');
if ($setup_bk_chosen > 0) {
	$setup_bk_row = new BackupTarget($setup_bk_chosen, TRUE);
	if ($setup_bk_row->key && !$setup_bk_row->get('bkt_delete_time')) {
		$setup_bk_target = $setup_bk_row;
	}
}
$setup_bk_recovery = BackupRecoveryKey::setup_state();
// A site whose backups a management node runs owes no bucket here — the same
// fact the Backups admin page states — so the target section says who runs
// them and the step is the recovery key alone.
// Managed for backups: the management node keeps backups for this site. A
// managed site whose node keeps none is offered the ordinary choice below.
$setup_bk_managed = class_exists('ManagementNodeStatus') && ManagementNodeStatus::backs_up_this_site();
$setup_bk_manager = $setup_bk_managed ? (string)ManagementNodeStatus::manager_url() : '';
// getjoinery's backup storage: a site linked to a getjoinery account stores
// its backups there with one button; one not linked yet connects first.
$setup_bk_services_connected = ServicesClient::connected();
$setup_bk_services_account = ServicesClient::account();
?>

<?php
// The recovery key follows the storage answer. It shows at once where there is
// no storage question (a managed site), and whenever a key is already there.
$setup_bk_show_key = $setup_bk_managed || $setup_bk_target !== null || $setup_bk_recovery['state'] !== 'unconfigured';
$setup_bk_offered = !$setup_bk_managed && $setup_bk_target === null && ServicesClient::offered(); // not on a site that installed itself
?>

<?php if ($setup_bk_managed) { ?>
	<p><span class="badge badge-success">Managed</span>
		Backups are taken by <?php echo $setup_bk_manager !== '' ? '<code>' . htmlspecialchars($setup_bk_manager) . '</code>' : 'a management node'; ?>, which sets where they go and how often.</p>
<?php } elseif ($setup_bk_target !== null) { ?>
	<p>
		<span class="badge badge-success">Set</span>
<?php if ($setup_bk_target->is_service()) { ?>
		Backups go to Joinery<?php echo $setup_bk_services_account !== '' ? ', for ' . htmlspecialchars($setup_bk_services_account) : ''; ?>, encrypted before they leave this site.
<?php } else { ?>
		Backups go to <?php echo htmlspecialchars($setup_bk_target->get('bkt_name')); ?>
		(<?php echo htmlspecialchars(StorageProvider::label((string)$setup_bk_target->get('bkt_provider'))); ?>,
		bucket <code><?php echo htmlspecialchars((string)$setup_bk_target->get('bkt_bucket')); ?></code>).
<?php } ?>
	</p>
	<form method="POST" action="/setup">
		<input type="hidden" name="action" value="test_target">
		<input type="hidden" name="step" value="backups">
		<input type="hidden" name="bkt_backup_target_id" value="<?php echo (int)$setup_bk_target->key; ?>">
		<button type="submit" class="btn btn-secondary"><?php echo $setup_bk_target->is_service() ? 'Check it is taking backups' : 'Test the connection'; ?></button>
	</form>
<?php } else {
	// Where backups go, one question a screen (assets/js/setup/backups.js draws
	// the screens over these two forms; without it both simply show). Opens on
	// the storage account's fields when this render answers its save.
?>
<?php
	// Each sign-up link goes by the operator, which adds its referral link
	// where it has one (ServicesClient::signupUrl); with no operator, the
	// service's own address.
	$setup_bk_signup = function (string $service, string $own): string {
		$by_operator = ServicesClient::signupUrl($service);
		return htmlspecialchars($by_operator !== '' ? $by_operator : $own);
	};
?>
	<div class="setup-flow" data-backup-flow data-start="<?php echo ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? '2' : '1'; ?>">
		<div class="setup-choices d-none" role="radiogroup" aria-label="Where backups go" data-bk-rows>
<?php if ($setup_bk_offered) { ?>
			<button type="button" class="setup-choice" role="radio" aria-checked="true" value="joinery">
				<span class="setup-choice-label">Store them with Joinery <span class="setup-choice-badge">Recommended</span></span>
				<span class="setup-choice-note">Nothing to set up. Encrypted on this site before they leave, so Joinery cannot read them.</span>
			</button>
<?php } ?>
			<button type="button" class="setup-choice" role="radio" aria-checked="<?php echo $setup_bk_offered ? 'false' : 'true'; ?>" value="own">
				<span class="setup-choice-label">A storage account of my own</span>
				<span class="setup-choice-note">Backblaze B2, Amazon S3, Linode and others.</span>
			</button>
		</div>

<?php if ($setup_bk_offered) { ?>
		<form method="POST" action="/setup" data-bk-joinery>
			<input type="hidden" name="action" value="<?php echo $setup_bk_services_connected ? 'services_shelf_use' : 'services_connect'; ?>">
			<input type="hidden" name="step" value="backups">
			<button type="submit" class="btn btn-primary"><?php echo $setup_bk_services_connected ? 'Store backups with Joinery' : 'Connect your Joinery account'; ?></button>
		</form>
<?php } ?>

		<div data-bk-own>
			<p><button type="button" class="jy-help-trigger" aria-haspopup="dialog" data-jy-help="setup-bk-services-help">Help me set up storage</button></p>
			<template id="setup-bk-services-help">
				<div class="jy-help-guide">
					<h3 class="jy-help-guide-title">Set up a storage account</h3>
					<p>1. Open an account at a storage service. Any service in the Provider list works the same; these three are the most common:</p>
					<ul class="jy-help-guide-steps">
						<li>Backblaze B2 (recommended): the first 10&nbsp;GB are free, then about $0.006 per GB a month.
							<a href="<?php echo $setup_bk_signup('backblaze', 'https://www.backblaze.com/sign-up/cloud-storage'); ?>" target="_blank" rel="noopener noreferrer">Open Backblaze</a></li>
						<li>Amazon S3: about $0.023 per GB a month, with 5&nbsp;GB free for the first year.
							<a href="<?php echo $setup_bk_signup('amazon_s3', 'https://portal.aws.amazon.com/billing/signup'); ?>" target="_blank" rel="noopener noreferrer">Open Amazon S3</a></li>
						<li>Linode Object Storage: a flat $5 a month for the first 250&nbsp;GB, then $0.02 per GB.
							<a href="<?php echo $setup_bk_signup('linode', 'https://login.linode.com/signup'); ?>" target="_blank" rel="noopener noreferrer">Open Linode</a></li>
					</ul>
					<p>2. Create a private bucket there, used for nothing else. Turn on Object Lock as you create it; it cannot be turned on later.
						Backups in a bucket with Object Lock are locked for <?php echo (int)BackupTarget::suggested_lock_days(); ?> days, so nobody who breaks in to this site can erase them.
						Without it they are saved unlocked, and this page says so.</p>
					<p>3. Create a key for that bucket only, that can list, read, write and delete.
						Backblaze: listFiles, readFiles, writeFiles, deleteFiles, and for the lock readBucketRetentions, readFileRetentions, writeFileRetentions.
						Amazon: s3:ListBucket, s3:GetObject, s3:PutObject, s3:DeleteObject.</p>
					<p>4. Paste the bucket's name and the key's two parts here.</p>
				</div>
			</template>
<?php
	$setup_bk_form = $page->getFormWriter('setup-backup-target', array('action' => '/setup', 'method' => 'POST'));
	$setup_bk_form->begin_form();
	$setup_bk_form->hiddeninput('action', '', array('value' => 'save_target'));
	$setup_bk_form->hiddeninput('step', '', array('value' => 'backups'));
	$setup_bk_form->hiddeninput('bkt_backup_target_id', '', array('value' => ''));
	BackupTargetForm::render($setup_bk_form, null, array('wizard' => true));
	echo '<div data-bk-save>';
	echo $setup_bk_form->submitbutton('btn_save_target', 'Save and test', array('class' => 'btn btn-primary'));
	echo '</div>';
	$setup_bk_form->end_form();
?>
		</div>
	</div>
<?php } // managed / set / to choose ?>

<?php if ($setup_bk_show_key) { ?>
	<div class="jy-fieldset jy-mt-3">
		<h4>The recovery key</h4>
<?php
require_once(PathHelper::getIncludePath('includes/RecoveryKeySetupPanel.php'));
RecoveryKeySetupPanel::render($page, array('state' => $setup_bk_recovery));
?>
	</div>
<?php } ?>
