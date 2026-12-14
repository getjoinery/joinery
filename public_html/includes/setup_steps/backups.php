<?php
/**
 * Setup wizard step: Backups (specs/setup_wizard.md § Step 8).
 * A signup-and-costs list of the three providers (shown until a target
 * exists), then two sections: the target form (save_target / test_target)
 * and the RecoveryKeySetupPanel embedded whole. Nightly activation has no section —
 * it happens by itself when the target and the proven key both exist
 * (BackupNightly::maybe_activate), which the step's intro copy promises. All
 * POSTs go to /setup and are forwarded to admin_backups_logic. Included by
 * views/setup.php with $page, $settings in scope.
 *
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

<?php if ($setup_bk_managed) { ?>
	<div class="jy-fieldset">
		<h4>1 &middot; Where backups go</h4>
		<p><span class="badge badge-success">Managed</span>
			This site's backups are taken by <?php echo $setup_bk_manager !== '' ? '<code>' . htmlspecialchars($setup_bk_manager) . '</code>' : 'a management node'; ?>.
			Where they go, how often they run, and how many are kept are set there, not here.</p>
	</div>
<?php } else { ?>
	<div class="jy-fieldset">
		<h4>1 &middot; Where backups go</h4>
<?php if ($setup_bk_target === null) { ?>
<?php if (ServicesClient::offered()) { // not on a site that installed itself ?>
		<h5>Store them with getjoinery</h5>
		<p>No storage account to open and no keys to copy. Backups are encrypted here, with the recovery key below,
			before they leave this site, so getjoinery keeps them without being able to read them.</p>
<?php if ($setup_bk_services_connected) { ?>
		<form method="POST" action="/setup">
			<input type="hidden" name="action" value="services_shelf_use">
			<input type="hidden" name="step" value="backups">
			<button type="submit" class="btn btn-primary">Store backups with getjoinery</button>
		</form>
		<p class="jy-muted small">This site is connected to getjoinery<?php echo $setup_bk_services_account !== '' ? ' as <strong>' . htmlspecialchars($setup_bk_services_account) . '</strong>' : ''; ?>.
			For a self-hosted site it is a paid service, with email included, bought for this site on your connected sites at
			getjoinery; the button says so if it is not paid for yet.</p>
<?php } else { ?>
		<form method="POST" action="/setup">
			<input type="hidden" name="action" value="services_connect">
			<input type="hidden" name="step" value="backups">
			<button type="submit" class="btn btn-primary">Connect your getjoinery account</button>
		</form>
		<p class="jy-muted small">Nothing is typed: getjoinery asks you to sign in there and sends this site back here, connected.
			Connecting costs nothing. For a self-hosted site the storage is a paid service, with email included, and you
			see its price there before you buy it.</p>
<?php } ?>
		<h5 class="jy-mt-3">Or use a storage account of your own</h5>
<?php } else { ?>
		<h5>Use a storage account of your own</h5>
<?php } ?>
	<p class="mb-1">You need a bucket at a storage service. Any service in the list below works the same here; these three are the most common:</p>
	<ul class="small">
		<li><a href="https://www.backblaze.com/sign-up/cloud-storage" target="_blank" rel="noopener">Backblaze B2</a>
			(recommended) — the first 10&nbsp;GB are free, then about $0.006 per GB per month.</li>
		<li><a href="https://portal.aws.amazon.com/billing/signup" target="_blank" rel="noopener">Amazon S3</a>
			— about $0.023 per GB per month, with 5&nbsp;GB free for the first year.</li>
		<li><a href="https://login.linode.com/signup" target="_blank" rel="noopener">Linode Object Storage</a>
			— a flat $5 per month for the first 250&nbsp;GB, then $0.02 per GB.</li>
	</ul>
<?php } ?>

<?php if ($setup_bk_target !== null && $setup_bk_target->is_service()) { ?>
		<p>
			<span class="badge badge-success">Set</span>
			getjoinery backup storage<?php echo $setup_bk_services_account !== '' ? ', for ' . htmlspecialchars($setup_bk_services_account) : ''; ?>.
			Backups are encrypted here before they leave, and getjoinery keeps them.
		</p>
		<form method="POST" action="/setup">
			<input type="hidden" name="action" value="test_target">
			<input type="hidden" name="step" value="backups">
			<input type="hidden" name="bkt_backup_target_id" value="<?php echo (int)$setup_bk_target->key; ?>">
			<button type="submit" class="btn btn-secondary">Check it is taking backups</button>
		</form>
<?php } elseif ($setup_bk_target !== null) { ?>
		<p>
			<span class="badge badge-success">Set</span>
			<?php echo htmlspecialchars($setup_bk_target->get('bkt_name')); ?>
			(<?php echo htmlspecialchars(StorageProvider::label((string)$setup_bk_target->get('bkt_provider'))); ?>,
			bucket <code><?php echo htmlspecialchars((string)$setup_bk_target->get('bkt_bucket')); ?></code>)
		</p>
		<form method="POST" action="/setup">
			<input type="hidden" name="action" value="test_target">
			<input type="hidden" name="step" value="backups">
			<input type="hidden" name="bkt_backup_target_id" value="<?php echo (int)$setup_bk_target->key; ?>">
			<button type="submit" class="btn btn-secondary">Test the connection</button>
		</form>
<?php } else {
	$setup_bk_form = $page->getFormWriter('setup-backup-target', array('action' => '/setup', 'method' => 'POST'));
	$setup_bk_form->begin_form();
	$setup_bk_form->hiddeninput('action', '', array('value' => 'save_target'));
	$setup_bk_form->hiddeninput('step', '', array('value' => 'backups'));
	$setup_bk_form->hiddeninput('bkt_backup_target_id', '', array('value' => ''));
	BackupTargetForm::render($setup_bk_form, null, array('wizard' => true));
	echo $setup_bk_form->submitbutton('btn_save_target', 'Save and test', array('class' => 'btn btn-primary'));
	$setup_bk_form->end_form();
} ?>
	</div>
<?php } // managed / self-run ?>

	<div class="jy-fieldset jy-mt-3">
		<h4>2 &middot; The recovery key</h4>
<?php
require_once(PathHelper::getIncludePath('includes/RecoveryKeySetupPanel.php'));
RecoveryKeySetupPanel::render($page, array('state' => $setup_bk_recovery));
?>
	</div>

