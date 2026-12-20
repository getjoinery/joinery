<?php
/**
 * ServerManagerAdvanceProvisioning - Scheduled Task
 *
 * The customer provisioning pipeline, start to finish, in one pass.
 *
 * The phases are stages of one journey and have a real order:
 *
 *  0. Drafts        expire the site drafts nobody came back for, and thaw the
 *                   frozen ones whose domain quote has gone stale.
 *  1. Poll orders   ask getjoinery for newly paid hosting orders and start an
 *                   install job (or a customer-cloud provision row) for each.
 *  2. Customer cloud  work the customer-cloud provision state machine.
 *  3. SSL           provision certificates for hosts that are ready for them.
 *  4. Domains       register managed domains, wire their DNS to the box, set PTR.
 *  5. Domain watch  keep expiry current and move custody toward the buyer.
 *  6. Transfers     follow a Managed site's server on its way to its
 *                   customer's own Linode account, and finish the move once
 *                   the provider says it is done. Before the hosted phases, so
 *                   a site that just left stops being hosted before they look.
 *  7. Hosted mail   build outbound mail for a site this operator hosts: the
 *                   customer's own subaccount, its sending domain and records,
 *                   the one SMTP credential that reaches their box.
 *  7a. Hosted AI   AI credit for a hosted or bundle site: its own capped
 *                   TrustedRouter key, the push that hands it over, and the
 *                   hourly watch that rolls the month and moves the cap.
 *  8. Hosted watch  the commercial half of a hosted site: the trial clock, the
 *                   allowance banners, and what falls due when a payment fails.
 *  9. Services      the self-hosted sites renting our mail and backup storage:
 *                   the paid-through date against the ladder, the meters, the
 *                   shelf ledger against a listing, and retention.
 *
 * The hosted phases come last on purpose. Both act on a site that is already
 * up, so a slow provider or an unconfigured account there must not sit in front
 * of a customer waiting for their machine to be created.
 *
 * Running them together means one place to look when a customer's site is
 * stuck, instead of separate tasks where a stalled stage is invisible from the
 * others. A phase that throws is caught and recorded; the later phases still
 * run, so a getjoinery API outage cannot stop SSL from being issued for a site
 * provisioned an hour ago.
 *
 * RunNodeUptimeChecks stays a SEPARATE task deliberately: it is monitoring, not
 * provisioning, and its up/down alerting must not sit behind a provisioning
 * call that hangs.
 *
 * @version 1.12 - a run with a failed phase names the failed phases only, so one lasting problem reads the same every run
 * @version 1.11 - Hosted AI: each hosted and bundle site's AI credit key and its cap (ProvisionHostedAi, specs/hosted_ai_credit.md)
 * @version 1.10 - Buyer DNS: a buyer's own-domain DNS list is completed with the site's own records (ProvisionBuyerDns)
 * @version 1.9 - Buyer notices run last: each paid site's buyer is told, once, a state they need to know
 *                (HostingBuyerNotices, specs/hosting_after_purchase.md WP2)
 * @version 1.8 - Own Linode: forget the buyer's grant after the build, and carry a bundle site into its Services rows
 *                (ProvisionOwnLinode, specs/own_linode_we_install.md)
 * @version 1.7 - Inbound mail: a Starter site's MX and ownership TXT for its relay slot (ProvisionSiteInboundMail, S5)
 * @version 1.6 - Starter sites: a paid Starter site is installed in a container on a starter host
 * @version 1.5 - server transfers to the customer's own Linode account run before the hosted phases
 *                (specs/managed_to_self_hosted_transfer.md)
 * @version 1.4 - the services reconcile runs last (specs/services_phase2_platform.md §10 item 3)
 * @version 1.3 - the site-draft sweep runs first (specs/managed_hosting_phase1_purchase.md §10 item 5)
 * @version 1.2 - the hosted tier runs as two more phases, last: mail for a site this operator hosts,
 *                then the trial clock and allowance banners (specs/hosted_trial_provisioning.md)
 * @version 1.1 - the managed-domain leg runs as two more phases
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class ServerManagerAdvanceProvisioning implements ScheduledTaskInterface {

	public function run(array $config) {
		$base = 'plugins/server_manager/includes/provisioning/';
		$phases = array(
			'Drafts'         => array($base . 'SweepSiteDrafts.php', 'SweepSiteDrafts'),
			'Orders'         => array($base . 'PollHostingOrders.php', 'PollHostingOrders'),
			'Customer cloud' => array($base . 'ProvisionCustomerCloud.php', 'ProvisionCustomerCloud'),
			'Starter sites'  => array($base . 'ProvisionStarterSites.php', 'ProvisionStarterSites'),
			'SSL'            => array($base . 'ProvisionPendingSsl.php', 'ProvisionPendingSsl'),
			'Domains'        => array($base . 'ProvisionManagedDomains.php', 'ProvisionManagedDomains'),
			'Domain watch'   => array($base . 'ManagedDomainWatch.php', 'ManagedDomainWatch'),
			'Transfers'      => array($base . 'PollInstanceTransfers.php', 'PollInstanceTransfers'),
			'Hosted mail'    => array($base . 'ProvisionHostedMail.php', 'ProvisionHostedMail'),
			'Hosted AI'      => array($base . 'ProvisionHostedAi.php', 'ProvisionHostedAi'),
			'Inbound mail'   => array($base . 'ProvisionSiteInboundMail.php', 'ProvisionSiteInboundMail'),
			'Buyer DNS'      => array($base . 'ProvisionBuyerDns.php', 'ProvisionBuyerDns'),
			'Own Linode'     => array($base . 'ProvisionOwnLinode.php', 'ProvisionOwnLinode'),
			'Hosted watch'   => array($base . 'HostedTrialWatch.php', 'HostedTrialWatch'),
			'Services'       => array($base . 'ServiceTenantWatch.php', 'ServiceTenantWatch'),
			'Buyer notices'  => array($base . 'HostingBuyerNotices.php', 'HostingBuyerNotices'),
		);

		$worked = array();
		$failed = array();

		foreach ($phases as $label => $phase) {
			list($file, $class) = $phase;
			try {
				require_once(PathHelper::getIncludePath($file));
				$runner = new $class();
				$result = $runner->run($config);

				$status = $result['status'] ?? 'error';
				if ($status === 'skipped') {
					continue; // not configured, or nothing to do
				}
				$line = $label . ': ' . ($result['message'] ?? $status);
				if ($status === 'error') {
					$failed[] = $line;
				} else {
					$worked[] = $line;
				}
			} catch (Throwable $e) {
				// Isolated deliberately — one stalled stage must not strand the
				// customers already waiting at a later one.
				$failed[] = $label . ': FAILED — ' . $e->getMessage();
				error_log('ServerManagerAdvanceProvisioning: ' . $label . ' failed: ' . $e->getMessage());
			}
		}

		return self::result($worked, $failed);
	}

	/**
	 * The run's result. With a failure, the failed phases alone: what the others
	 * did changes from run to run, and would make one lasting problem read as a
	 * new one each time. Pure.
	 */
	public static function result(array $worked, array $failed): array {
		if ($failed) {
			return array('status' => 'error', 'message' => implode('; ', $failed));
		}
		if (!$worked) {
			return array('status' => 'skipped', 'message' => 'Nothing to provision');
		}
		return array('status' => 'success', 'message' => implode('; ', $worked));
	}
}
