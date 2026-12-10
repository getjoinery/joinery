<?php
/**
 * Server Manager plugin bootstrap - the plugin's declared load point (the
 * top-level `bootstrap` key in plugin.json), loaded once per request by the
 * plugin bootstrap loader (PluginBootstraps) whenever the plugin is active.
 * Registrations only: no request work, no output, nothing that assumes a
 * signed-in user.
 *
 * Registers incidents with core's Tracking (IncidentTracking: the admin
 * header's sentence about incidents, the inbox's rows, and following an
 * incident to done), the count beside the Incidents menu entry (AdminMenuCounts),
 * and the conditions this management node watches on every node as incident
 * sources (IncidentSources), which the Reconcile Incidents task turns into
 * incidents (incident_triage.md). All read stored facts and never probe.
 *
 * @version 1.40 - the plane:docker_series incident source (a newer Docker release series than a host's automatic updates take)
 * @version 1.39 - the plane:parser_jail incident source (the parser jail cannot run where the site runs)
 * @version 1.38 - the plane:connection_table incident source (a connection table nearly full, or connections dropped)
 * @version 1.37 - the hosted_ai_credit fulfillment provider (AI credit for one of the buyer's sites; specs/hosted_ai_credit.md)
 * @version 1.36 - plane:reboot_not_back (a machine asked to reboot that has not come back; specs/automatic_reboot_when_quiet.md WP3)
 * @version 1.35 - plane:fix_ahead_of_ubuntu and plane:package_fix_ubuntu_newer (specs/package_fixes_ahead_of_ubuntu.md WP5)
 * @version 1.34 - plane:site_build_failed: an ordered site stopped on a failed build
 * @version 1.33 - plane:site_no_relay_slot: a built site whose plan brings a relay slot and has none
 * @version 1.32 - the support desk is told a signed-in buyer's sites (SupportWidget::registerMemberFacts)
 * @version 1.31 - a buyer who confirms their email lands on Your Sites (Activation::registerLanding)
 * @version 1.30 - two incident sources: a built site whose agent was never let in, and an email to a buyer that failed for good
 * @version 1.29 - Your Sites and the pages under it are quiet for the setup wizard too: a buyer reads the
 *                password shown once and the DNS records there straight after paying
 * @version 1.29 - /services/authorize is quiet for the setup wizard: a site's Connect landed its owner in the wizard
 * @version 1.28 - the hosting configure page is quiet for the setup wizard (SetupSteps::quietOn): a buyer who
 *                 signed up configures and pays before the wizard starts
 * @version 1.27 - the joinery_services fulfilment provider registers beside customer_cloud (specs/services_phase3_selling_nudge.md §1)
 * @version 1.26 - plane:unseal_daemon: a node whose unseal daemon is down, on its previous build, held or unlocked
 * @version 1.25 - plane:never_do: the never-do list's unexplained items (node_unexplained_root first slice)
 * @version 1.24 - the customer_cloud fulfilment provider registers here, so every save of a product knows it
 * @version 1.23 - plane:break_glass_attention and plane:break_glass_no_holder, and the vault re-seal of kept root passwords
 *                (CustomerCloudProvision), so a key rotation of the holder's vault re-wraps them
 *                (specs/implemented/beta_break_glass_root_access.md 3.3, 3.7)
 * @version 1.22 - plane:security_fix_pending (a critical fix waiting over an hour, any fix over a day, no check in
 *                three hours) and plane:old_code_serving (php-fpm or a site service on replaced code)
 *                (fleet_security_patching WP6)
 * @version 1.21 - plane:two_layers (a machine under our encryption and its provider's both, management nodes aside;
 *                 specs/site_copy_final_test.md E4)
 * @version 1.20 - plane:site_refresh: a host's nightly replacement of its site containers left a site down, was
 *                rolled back, could not build its base, or has not checked for fixes in two days (IncidentSourceSiteRefresh)
 * @version 1.19 - plane:kernel_warning (a shared host's kernel logged a warning) and plane:kernel_settings (a pinned
 *                kernel setting does not hold), specs/multi_tenant_host_hardening.md D7, D1
 * @version 1.18 - plane:data_root_stopped: a data root stopped by hand (reviewer2 B17 D2)
 * @version 1.17 - plane:cloud_account_key: an encrypted machine's cloud account key does not work, or expires soon (B77)
 * @version 1.16 - plane:site_code_unverified (specs/host_restrictions.md D8)
 * @version 1.15 - plane:mail_gateway (IncidentSourceMailGateway)
 * @version 1.14 - plane:data_root_locked (specs/hosted_data_promise_disk_encryption.md D2b)
 * @version 1.13 - plane:customer_backups (specs/storage_targets.md F1, F2)
 * @version 1.12 - plane:agent_bundle_refused (spec release_transparency, WP7 review)
 * @version 1.11 - plane:release_log_entry and plane:release_log_tail_blind (spec release_transparency, O5)
 * @version 1.10 - plane:agent_update_refused (spec release_transparency, O7)
 * @version 1.9 - plane:test_cloud_cleanup (specs/test_cloud_account_and_prod_management.md WP3)
 * @version 1.8 - plane:release_log and plane:release_log_blind (spec release_transparency, O6)
 * @version 1.7 - plane:machine_transfer (specs/node_outbound_and_transfer.md WP1)
 * @version 1.7 - incidents register with core's Tracking (IncidentTracking); the fleet_incidents notice is gone,
 *                its sentence being Tracking's
 * @version 1.6 - incident analysis registers its token spend with joinery_ai's CostGuard
 * @version 1.5 - every plane source (backups three ways, failed units, certificates, agent silent,
 *                unmanageable, monitoring broken); the fleet_failed_units, fleet_failing_recipes and
 *                fleet_failed_backups notices are gone, their conditions now incidents
 * @version 1.4 - the incident sources this management node watches: plane:site_down
 * @version 1.3 - fleet_incidents replaces fleet_open_cases; the Incidents menu entry counts what needs a person
 * @version 1.2 - fleet_failed_backups
 * @version 1.1 - fleet_failing_recipes
 * @version 1.0
 */

// Incidents are followed to done, and counted in the admin header's one line, through core's Tracking.
IncidentTracking::register();
AdminMenuCounts::register('server-manager-incidents', array('IncidentNotice', 'menu_count'));
foreach (array('IncidentSourceSiteDown', 'IncidentSourceBackupFailed', 'IncidentSourceBackupsStopped', 'IncidentSourceBackupUnverified',
	'IncidentSourceFailedUnits', 'IncidentSourceCertificate', 'IncidentSourceAgentSilent', 'IncidentSourceUnmanageable',
	'IncidentSourceMonitoringBroken', 'IncidentSourceMachineTransfer', 'IncidentSourceReleaseLog', 'IncidentSourceReleaseLogBlind',
	'IncidentSourceTestCloudCleanup', 'IncidentSourceAgentUpdateRefused', 'IncidentSourceAgentBundleRefused',
	'IncidentSourceReleaseLogEntry', 'IncidentSourceReleaseLogTailBlind', 'IncidentSourceCustomerBackups',
	'IncidentSourceDataRootLocked', 'IncidentSourceMailGateway', 'IncidentSourceSiteCodeUnverified',
	'IncidentSourceCloudAccountKey', 'IncidentSourceDataRootStopped', 'IncidentSourceKernelWarning',
	'IncidentSourceKernelSettings', 'IncidentSourceConnectionTable', 'IncidentSourceSiteRefresh', 'IncidentSourceTwoLayers',
	'IncidentSourceSecurityFixPending', 'IncidentSourceOldCodeServing',
	'IncidentSourceBreakGlassAttention', 'IncidentSourceBreakGlassNoHolder', 'IncidentSourceNeverDo',
	'IncidentSourceUnsealDaemon', 'IncidentSourceAgentNotAdmitted', 'IncidentSourceBuyerMailFailed',
	'IncidentSourceSiteNoRelaySlot', 'IncidentSourceSiteBuildFailed', 'IncidentSourceFixAheadOfUbuntu',
	'IncidentSourcePackageFixUbuntuNewer', 'IncidentSourceRebootNotBack', 'IncidentSourceParserJail', 'IncidentSourceDockerSeries') as $incident_source) {
	IncidentSources::register(new $incident_source());
}
// A kept root password is sealed to its holder's vault (beta_break_glass_root_access
// 3.3): a key rotation of that vault re-wraps it. plugin.json declares
// reseals, so a rotation refuses wherever this does not load.
VaultUnlock::onReseal(VaultUnlock::modelReseal(array(CustomerCloudProvision::class)));
// Incident analysis spends model tokens through joinery_ai; they count toward
// its monthly ceiling.
if (class_exists('CostGuard') && method_exists('CostGuard', 'registerUsageCounter')) {
	CostGuard::registerUsageCounter('incident_analysis', array('IncidentAnalyst', 'usage_since'));
}

// Product fulfilment: customer-cloud server (the store and server_manager
// seam), when the store plugin is active. Picking it on a product is the
// entire product-side setup for cloud hosting: the provider contributes the
// one requirement its line carries (ManagedSiteRequirement, the site the
// buyer configured on /profile/server_manager/configure).
if (class_exists('FulfillmentRegistry')) {
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/fulfillment_providers/CustomerCloudFulfillment.php'));
	FulfillmentRegistry::register(new CustomerCloudFulfillment());
	// getjoinery services for a self-hosted site: a plan number on the
	// product, the site's row id on the line, a paid-through date at payment.
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/fulfillment_providers/JoineryServicesFulfillment.php'));
	FulfillmentRegistry::register(new JoineryServicesFulfillment());
	// AI credit for one of the buyer's sites: the amount they typed, less the
	// markup, added to that site's TrustedRouter cap (specs/hosted_ai_credit.md).
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/fulfillment_providers/HostedAiCreditFulfillment.php'));
	FulfillmentRegistry::register(new HostedAiCreditFulfillment());
}

// ---- Setup wizard: a hosting purchase under way is not interrupted, and nor
// is the page a buyer reads straight after paying (Your Sites: the password
// shown once, the DNS records to add, the Linode connection) ----
SetupSteps::quietOn('/profile/server_manager');
SetupSteps::quietOn('/profile/server_manager/*');
// A self-hosted site's owner, sent here by their own site to link it to their
// account for email and backups: the link is finished before the wizard starts.
SetupSteps::quietOn('/services/authorize');

// ---- A buyer who confirms their email lands on Your Sites: where the site
// they are setting up, or just bought, is ----
Activation::registerLanding(function (User $user): string {
	$sites = new MultiCustomerCloudProvision(array('user_id' => (int)$user->key, 'deleted' => false));
	return $sites->count() > 0 ? '/profile/server_manager' : '';
});

// ---- The support desk knows a signed-in buyer's sites: the assistant answers
// about the right one, and a conversation handed to a person names them ----
if (class_exists('SupportWidget')) {
	SupportWidget::registerMemberFacts(array('SmHosting', 'support_lines'));
}
