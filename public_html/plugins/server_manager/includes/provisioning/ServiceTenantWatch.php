<?php
/**
 * ServiceTenantWatch — the reconcile and the meter for the services a
 * self-hosted site rents from this plane, worked each tick
 * (specs/services_phase2_platform.md §3, §5, §10 item 3).
 *
 * One phase of ServerManagerAdvanceProvisioning, after the hosted watch. For
 * every tenant row that has ever been entitled:
 *
 *   1. The allowance is re-read from the plan setting and, for mail, the
 *      subaccount's limit is re-set when it changed — one number in one place
 *      governs every tenant.
 *   2. The ladder (core ServiceTenantLadder): the date is compared every pass,
 *      so no signal is needed. A passed date starts the grace window; past it
 *      the row is suspended — mail's subaccount closed, the backup storage broker
 *      refusing — and the retention clock starts. A new date at any point
 *      before the prune reactivates in place.
 *   3. The meter. Mail: the provider's own month-to-date count, read hourly,
 *      so a missed webhook cannot make the banner wrong. Shelf: the ledger,
 *      reconciled daily against a real listing — an object the listing does
 *      not have is dropped, one the ledger does not have is adopted at its
 *      listed size — so the figure is what is actually there.
 *   4. Abandoned runs: a run left open past ShelfBroker::STALE_RUN_HOURS is
 *      aborted on the plane's side (its open multipart cancelled with the
 *      plane's credential, its unfinished ledger rows dropped).
 *   5. Retention. In every active tenant's backup storage a backup is pruned
 *      only when nothing of it arrived in the last KEEP_DAYS days and it is not
 *      among the newest server_manager_services_shelf_keep_chains per profile
 *      (chains and standalone archives alike, counting only those whose files
 *      are all there), by the time each arrived here, chains whole, a chain with an open run never touched, and only as
 *      BackupSafety allows (the newest verified backup and everything newer
 *      stay, and so does the newest whole site; one goes a day after it was
 *      first found surplus). A suspended or released
 *      tenant whose prune-after day has come loses its whole prefix, once,
 *      and the row says so.
 *
 * The plane never deletes anything a box asked it to: every delete here is
 * the plane's own act under the service's retention promise.
 *
 * Every pass works STORAGE SPACE BY SPACE (specs/storage_targets.md §3, §5):
 * each space is listed, reconciled and pruned against its own target, and a
 * space that cannot be reached is reported and left alone, never read as
 * empty. A space the tenant was moved away from (draining) is kept whole
 * until the active space holds a verified run that could replace everything
 * filed in it, then ages out by the same
 * chain retention; once nothing is left in it, it is retired. An object
 * that goes keeps its ledger row, marked with when and why.
 *
 * A NODE-LINKED ROW is a Managed site that moved to its customer's own cloud
 * account (specs/managed_to_self_hosted_transfer.md §5a). It has no key, so
 * nothing on the box ever polls its status: the banner is composed here from
 * the node's rows and pushed when it changes, and the customer gets one email
 * when grace starts and one at suspension. Its backup storage is the node's
 * fleet backups — the figure is what they occupy, the allowance pauses them,
 * and a prune empties the node's prefix — so the broker's ledger, its stale
 * runs and its chain retention do not apply.
 *
 * @version 1.20 - a tenant's backup stays KEEP_DAYS days after it arrived, beside the newest N, and its age and place
 *                follow the ledger's clock, not the date in its name; its offloaded files stay as long
 * @version 1.19 - a mail release that did not land is tried again hourly, not at every run
 * @version 1.18 - a chain retention leans on is held against its own manifest, as a node's is (is_whole())
 * @version 1.17 - a backup is let go only by a verified one that could replace it, and that the ledger still holds whole; a
 *                verified standalone run is named by the archive it stored, and protects like a chain; leftovers of
 *                interrupted runs take none of the kept places; each draining space is released on its own, by what
 *                it holds
 * @version 1.16 - a node-linked site's backup storage row says it is switched on (backs_up), so its banner warns when the
 *                site has no recovery key
 * @version 1.15 - keep_chains() takes a whole number only; anything else is the shipped one
 * @version 1.14 - a row in service again, or holding copies newer than its last prune, is no longer marked pruned
 *                (its backups could not be read, nor pruned after a second stop); a node-linked mail row called
 *                verified with nobody having seen it verify is asked of the provider
 * @version 1.13 - no banner is pushed to a server a site copy keeps quiet
 * @version 1.12 - a node-linked mail row at domain_added is asked of the provider hourly until it verifies
 *                (an own-Linode site's mail, specs/own_linode_we_install.md B5)
 * @version 1.11 - a row paid by a subscription takes the line's period end every pass (JoineryServicesFulfillment::
 *                 follow_line), before the ladder compares the date; a self-hosted site's reminder emails
 *                 (ServicesNudge), once per event, a paid site never switched on included
 *                 (specs/services_phase3_selling_nudge.md §1, §2.3)
 * @version 1.10 - the re-review: the offloaded-file pass leaves a space alone while one of the tenant's runs is open
 *                 there (it may name what no kept index does yet); a draining space with no point left, once the
 *                 move's hold is released, drops its offloaded files so it can retire; a ledger time is read as UTC
 * @version 1.9 - retention files a tenant's backups into restore points as a node's are filed
 *                (FleetBackupRetention::group): a standalone archive with its sidecar and index is a point, the
 *                offloaded-file store is no point and is pruned by what the kept points still name, and points
 *                order by the stamp in their names. A self-hosted site's standalone archives and objects were
 *                never pruned, and objects/ took a keep slot (specs/easy_signup_completion.md WP4)
 * @version 1.8 - a released mail row whose domain or SMTP user is still at the provider is released again until both are gone
 * @version 1.7 - object lock (specs/storage_targets.md F8): retention keeps a chain the lock still holds whole, for a
 *                pass after its date; the lapse prune is finished (rows marked, tenant told) only once nothing
 *                the lock holds is left
 * @version 1.6 - the reconcile neither counts nor adopts the run ledger files in a space (specs/storage_targets.md F4),
 *                and says, rather than adopts, a size that differs under a row recorded with its hash
 * @version 1.5 - retention deletes only what BackupSafety allows (specs/storage_targets.md F1, F3): the newest
 *                verified chain and everything newer stay, the newest stays, and a chain goes only once a pass
 *                CONFIRM_HOURS earlier found it surplus (sps_surplus); a draining space is released by a verified
 *                run in the active space, not a finished one
 * @version 1.4 - a draining space is released only by a run finished with something stored since the active
 *                space was (re)opened
 * @version 1.3 - reconcile, retention and the lapse prune work space by space against each space's own
 *                target; pruned ledger rows are kept with their cause; a draining space is kept whole until
 *                the active one holds a finished run, then retired once empty
 * @version 1.2 - node-linked rows (a site moved off Managed): fleet-backup figure, allowance and prune;
 *                the banner pushed over the agent; grace and suspension emails
 * @version 1.1 - the reconcile aborts an open multipart at the provider before dropping its row
 */
class ServiceTenantWatch {

	/** How often the mail provider is asked for a tenant's month-to-date count. */
	const MAIL_FIGURE_SECONDS = 3600;

	/** How often a tenant's ledger is reconciled against a real listing. */
	const SHELF_RECONCILE_SECONDS = 86400;

	/** How often an unverified node-linked mail row's domain is asked about. */
	const MAIL_PROBE_SECONDS = 3600;

	/**
	 * Days every backup of a tenant stays, however many there are: what a
	 * site's own Backups page promises by default. Fixed: no setting shortens it.
	 */
	const KEEP_DAYS = BackupRunner::DEFAULT_KEEP_DAYS;

	/** @var Smtp2GoClient|null|false Resolved once per tick; false = not configured. */
	public $client = false;

	/** @var array Human-readable problems for the run summary. */
	private $errors = array();

	/** @var array node id => ['lapsed' => [service…], 'suspended' => [service…]] this tick. */
	private $node_transitions = array();

	/** The job type carrying a site's banner to it (the same primitive the hosted watch uses). */
	const BANNER_JOB_TYPE = 'hosted_plan_notice';

	public function run(array $config): array {
		$rows = new MultiServiceTenant(array(
			'states'  => array(ServiceTenant::STATE_PROVISIONING, ServiceTenant::STATE_ACTIVE,
				ServiceTenant::STATE_SUSPENDED, ServiceTenant::STATE_RELEASED),
			'deleted' => false,
		), array('svt_service_tenant_id' => 'ASC'));
		$rows->load();
		// Rows paid for whose site never enrolled (unpaid with a date): only
		// the reminders reach them.
		$idle_paid = array();
		$idle = new MultiServiceTenant(array('state' => ServiceTenant::STATE_UNPAID, 'deleted' => false),
			array('svt_service_tenant_id' => 'ASC'));
		foreach ($idle as $row) {
			if (trim((string)$row->get('svt_paid_until')) !== '') { $idle_paid[] = $row; }
		}
		if (count($rows) === 0 && !$idle_paid) {
			return array('status' => 'skipped', 'message' => 'No service tenants to watch.');
		}

		$acted = 0;
		$linked_nodes = array();
		foreach ($rows as $row) {
			try {
				$acted += $this->watch($row);
			} catch (Throwable $e) {
				$this->errors[] = $this->label($row) . ': ' . $e->getMessage();
				error_log('ServiceTenantWatch: ' . $this->label($row) . ': ' . $e->getMessage());
			}
			if ($row->is_node_linked()) {
				$linked_nodes[(int)$row->get('svt_mgn_managed_node_id')] = true;
			}
		}

		// A self-hosted site's owner hears by email at 80% and 100% of an
		// allowance, ahead of the date, when it passes and when it stops.
		try {
			$nudge_rows = $idle_paid;
			foreach ($rows as $row) { $nudge_rows[] = $row; }
			$acted += ServicesNudge::sendDue($nudge_rows, gmdate('Y-m-d H:i:s'));
		} catch (Throwable $e) {
			$this->errors[] = 'reminder emails: ' . $e->getMessage();
			error_log('ServiceTenantWatch: reminder emails: ' . $e->getMessage());
		}

		// A node-linked site hears about its services from here, not from a
		// status poll of its own: the transitions by email, the standing on its
		// banner.
		foreach (array_keys($linked_nodes) as $node_id) {
			try {
				$acted += $this->tell_node_customer($node_id);
				$node = new ManagedNode($node_id, TRUE);
				if ($node->key && !$node->get('mgn_delete_time') && $node->get('mgn_enabled')) {
					$acted += (self::push_node_banner($node) === 'filed') ? 1 : 0;
				}
			} catch (Throwable $e) {
				$this->errors[] = 'node #' . $node_id . ': ' . $e->getMessage();
				error_log('ServiceTenantWatch: node #' . $node_id . ': ' . $e->getMessage());
			}
		}

		$message = 'Service tenants: ' . $acted . ' change(s) across ' . count($rows) . ' row(s).';
		if ($this->errors) {
			$message .= ' ' . count($this->errors) . ' problem(s): ' . implode('; ', array_slice($this->errors, 0, 3));
			if (count($this->errors) > 3) { $message .= ' …'; }
			return array('status' => 'error', 'message' => $message);
		}
		return array('status' => 'success', 'message' => $message);
	}

	/** One row, one tick. Returns how many things changed. */
	public function watch(ServiceTenant $row, ?string $now = null): int {
		$now = $now ?? gmdate('Y-m-d H:i:s');
		$acted = 0;
		$service = (string)$row->get('svt_service');

		// A subscription's period end, before the ladder reads the date.
		if (class_exists('JoineryServicesFulfillment')) {
			$acted += JoineryServicesFulfillment::follow_line($row);
		}
		$acted += $this->refresh_allowance($row);
		if ($service === ServiceTenant::SERVICE_SHELF) {
			$acted += $this->forget_earlier_prune($row);
		}

		$client = $this->mail_client();

		// Called verified with nobody having seen it verify: asked below.
		if ($service === ServiceTenant::SERVICE_MAIL && $row->is_node_linked() && $client !== null
				&& (string)$row->get('svt_state') === ServiceTenant::STATE_ACTIVE && self::verified_unseen($row)) {
			$row->set('svt_mail_state', ServiceTenant::MAIL_DOMAIN_ADDED);
			$row->save();
		}

		// A node-linked mail row whose sending domain has not verified yet (an
		// own-Linode site built before its buyer added the email records, or a
		// Managed site moved before then) has no key, so the site's own status
		// poll never asks for it: ask here, once an hour, until the provider
		// says it verifies.
		if ($service === ServiceTenant::SERVICE_MAIL && $row->is_node_linked() && $client !== null
				&& (string)$row->get('svt_mail_state') === ServiceTenant::MAIL_DOMAIN_ADDED
				&& (string)$row->get('svt_state') === ServiceTenant::STATE_ACTIVE) {
			$probed = trim((string)$row->get('svt_mail_probed_time'));
			if ($probed === '' || strtotime($probed . ' UTC') <= strtotime($now . ' UTC') - self::MAIL_PROBE_SECONDS) {
				$row->set('svt_mail_probed_time', $now);
				$row->save();
				JoineryServices::probeMailDomain($row, $client);
				if ((string)$row->get('svt_mail_state') === ServiceTenant::MAIL_DOMAIN_VERIFIED) {
					$acted++;
				}
			}
		}

		// The ladder. The two acts are the service's own (JoineryServices).
		$state = (string)$row->get('svt_state');
		if ($state === ServiceTenant::STATE_ACTIVE || $state === ServiceTenant::STATE_SUSPENDED) {
			$step = ServiceTenantLadder::advance($row, array(
				'state'      => 'svt_state',
				'lapse_time' => 'svt_lapse_time',
				'check_time' => 'svt_checked_time',
			), $row->entitled($now), JoineryServices::graceDays(),
				function (ServiceTenant $r) use ($client, $now) { JoineryServices::suspend($r, $client, $now); },
				function (ServiceTenant $r) use ($client) { JoineryServices::reactivate($r, $client); },
				$now);
			if ($step === ServiceTenantLadder::STEP_SUSPENDED || $step === ServiceTenantLadder::STEP_REACTIVATED
					|| $step === ServiceTenantLadder::STEP_LAPSED) {
				$acted++;
			}
			if ($row->is_node_linked() && ($step === ServiceTenantLadder::STEP_LAPSED
					|| $step === ServiceTenantLadder::STEP_SUSPENDED)) {
				$kind = $step === ServiceTenantLadder::STEP_LAPSED ? 'lapsed' : 'suspended';
				$this->node_transitions[(int)$row->get('svt_mgn_managed_node_id')][$kind][] = $service;
			}
		} else {
			$row->set('svt_checked_time', $now);
			$row->save();
		}

		// A rung the ladder wrote whose provider act did not land (the mail
		// provider was unreachable): the row says so — suspended with no
		// revoked time, or active with one still set — and the act is retried
		// here until it lands.
		$state = (string)$row->get('svt_state');
		if ($state === ServiceTenant::STATE_SUSPENDED && $row->get('svt_revoked_time') === null) {
			JoineryServices::suspend($row, $client, $now);
			$acted++;
		} elseif ($state === ServiceTenant::STATE_ACTIVE && $row->get('svt_revoked_time') !== null) {
			JoineryServices::reactivate($row, $client);
			$acted++;
		} elseif ($state === ServiceTenant::STATE_RELEASED && $service === ServiceTenant::SERVICE_MAIL && $client !== null
				&& (trim((string)$row->get('svt_provider_user_id')) !== '' || trim((string)$row->get('svt_provider_domain')) !== '')) {
			// A release whose domain or user removal did not land, or a row
			// released before releases removed them. Hourly: each try reopens
			// and closes the subaccount.
			$probed = trim((string)$row->get('svt_mail_probed_time'));
			if ($probed === '' || strtotime($probed . ' UTC') <= strtotime($now . ' UTC') - self::MAIL_PROBE_SECONDS) {
				$row->set('svt_mail_probed_time', $now);
				$row->save();
				JoineryServices::finishMailRelease($row, $client);
				$acted++;
			}
		}

		if ($service === ServiceTenant::SERVICE_MAIL) {
			$acted += $this->meter_mail($row, $client, $now);
		} elseif ($row->is_node_linked()) {
			$acted += $this->watch_node_shelf($row, $now);
		} else {
			$acted += $this->abort_stale_runs($row, $now);
			$acted += $this->prune_if_due($row, $now);
			if ((string)$row->get('svt_state') === ServiceTenant::STATE_ACTIVE) {
				$acted += $this->reconcile_shelf($row, $now);
				$acted += $this->retain_chains($row, (int)strtotime($now . ' UTC'));
			}
		}
		return $acted;
	}

	/**
	 * Is this node-linked mail row called verified though nobody saw the
	 * provider say so: not this watch, which stamps when it asks, nor the
	 * hosted mail setup before the move (cvp_mail_verified_time)?
	 */
	private static function verified_unseen(ServiceTenant $row): bool {
		if ((string)$row->get('svt_mail_state') !== ServiceTenant::MAIL_DOMAIN_VERIFIED
				|| trim((string)$row->get('svt_mail_probed_time')) !== '') {
			return false;
		}
		$provision = CustomerCloudProvision::latest_for_node((int)$row->get('svt_mgn_managed_node_id'));
		return $provision === null || trim((string)$provision->get('cvp_mail_verified_time')) === '';
	}

	/**
	 * "Pruned" describes the copies that were deleted, and refuses every read
	 * and a second prune. It is wrong on a row in service again, and on a
	 * stopped one that has stored copies since: both lose the mark.
	 */
	private function forget_earlier_prune(ServiceTenant $row): int {
		$pruned = trim((string)$row->get('svt_pruned_time'));
		if ($pruned === '') {
			return 0;
		}
		if ((string)$row->get('svt_state') !== ServiceTenant::STATE_ACTIVE) {
			if ($row->is_node_linked()) {
				$node = $row->linked_node();
				$newest = $node !== null ? trim((string)$node->get('mgn_backup_shelf_newest_time')) : '';
				$holds = $newest !== '' && strtotime($newest . ' UTC') > strtotime($pruned . ' UTC');
			} else {
				$holds = (new MultiShelfObject(array('tenant_id' => (int)$row->key, 'pruned' => false, 'deleted' => false)))->first() !== null;
			}
			if (!$holds) {
				return 0;
			}
		}
		$row->set('svt_pruned_time', null);
		$row->save();
		return 1;
	}

	// ── 1. The allowance ─────────────────────────────────────────────────────

	private function refresh_allowance(ServiceTenant $row): int {
		$service = (string)$row->get('svt_service');
		$allowance = JoineryServices::allowance($service);
		if ((int)$row->get('svt_allowance') === $allowance) {
			return 0;
		}
		if ($service === ServiceTenant::SERVICE_MAIL) {
			$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
			$client = $this->mail_client();
			if ($subaccount !== '' && $client !== null) {
				Smtp2GoLeg::setLimit($client, $subaccount, $allowance);
			}
		}
		$row->set('svt_allowance', $allowance);
		$row->save();
		return 1;
	}

	// ── Node-linked backup storage ───────────────────────────────────────────

	/**
	 * A site moved off Managed keeps its fleet backups: the figure is what
	 * they occupy, the allowance pauses them (and lifts its own pause), and
	 * once the retention day comes after a stop, the node's prefix is emptied.
	 */
	private function watch_node_shelf(ServiceTenant $row, string $now): int {
		$node = $row->linked_node();
		if ($node === null) {
			return 0;
		}
		$acted = 0;
		$bytes = NodeBackupShelf::bytes($node);
		if ((int)$row->get('svt_figure') !== $bytes) {
			$row->set('svt_figure', $bytes);
			$row->set('svt_figure_time', $now);
			$row->save();
		}
		if ((string)$row->get('svt_state') === ServiceTenant::STATE_ACTIVE) {
			$was = (string)$row->get('svt_notice');
			$acted_on = NodeBackupShelf::apply_allowance($node, (int)$row->get('svt_allowance'));
			if ($acted_on === 'paused') {
				$row->set('svt_notice', 'Offsite backups of this site are paused: it is using its whole '
					. JoineryServices::formatFigure(ServiceTenant::SERVICE_SHELF, (int)$row->get('svt_allowance'))
					. ' backup allowance. They start again on their own once backup storage comes back under it.');
				$row->save();
				$acted++;
			} elseif ($acted_on === 'resumed' && $was !== '') {
				$row->set('svt_notice', null);
				$row->save();
				$acted++;
			}
			return $acted;
		}

		$after = trim((string)$row->get('svt_prune_after_time'));
		if ($after === '' || $after > $now || $row->get('svt_pruned_time') !== null) {
			return $acted;
		}
		try {
			$deleted = NodeBackupShelf::prune($node);
		} catch (RuntimeException $e) {
			$this->errors[] = $this->label($row) . ': ' . $e->getMessage() . '.';
			return $acted;
		}
		if ($deleted === null) {
			return $acted;   // no target to reach yet; tried again next tick
		}
		$row->set('svt_figure', 0);
		$row->set('svt_figure_time', $now);
		$row->set('svt_pruned_time', $now);
		$row->set('svt_notice', 'The getjoinery backup storage copies of this site were pruned on ' . substr($now, 0, 10)
			. ', ' . ServiceTenant::RETENTION_DAYS . ' days after the service stopped.');
		$row->save();
		error_log('ServiceTenantWatch: pruned ' . $deleted . ' object(s) from backup storage of ' . $this->label($row) . '.');
		return $acted + 1;
	}

	// ── Node-linked sites: the banner and the two emails ─────────────────────

	/**
	 * The services banner a node-linked site shows, as the five values the
	 * node script writes: the same shape a self-hosted site composes for
	 * itself from its status poll (ServicesStatusPoll::writeBanner). No row
	 * still in service means the banner clears.
	 */
	public static function node_banner_settings(int $node_id): array {
		$rows = array();
		$until = '';
		$notices = array();
		$tenants = new MultiServiceTenant(array('node_id' => $node_id, 'deleted' => false),
			array('svt_service_tenant_id' => 'ASC'));
		foreach ($tenants as $tenant) {
			$s = JoineryServices::statusOf($tenant);
			if (in_array((string)$s['state'], array(ServiceTenant::STATE_UNPAID, ServiceTenant::STATE_RELEASED), true)) {
				continue;
			}
			$rows[] = array(
				'label'        => (string)$s['label'],
				'used'         => (string)$s['used_label'],
				'allowance'    => (string)$s['allowance_label'],
				'percent'      => (int)$s['percent'],
				'action_label' => (string)$s['action_label'],
				'action_url'   => (string)$s['action_url'],
				'backs_up'     => (string)$s['service'] === ServiceTenant::SERVICE_SHELF && (string)$s['state'] === ServiceTenant::STATE_ACTIVE,
			);
			$paid = trim((string)$s['paid_until']);
			if ($paid !== '' && ($until === '' || $paid < $until)) {
				$until = $paid;
			}
			$notice = trim((string)$s['notice']);
			if ($notice !== '' && !in_array($notice, $notices, true)) {
				$notices[] = $notice;
			}
		}
		if (!$rows) {
			// Bought with the site and still being set up: the rows are made
			// once its email is built, which waits on the owner's own DNS
			// records. The site is told now, so its setup pages say "included,
			// being set up" instead of asking for a provider and storage.
			$pending = CustomerCloudProvision::latest_for_node($node_id);
			if ($pending && (string)$pending->get('cvp_status') === 'done' && !$pending->is_operator_hosted()
					&& (int)$pending->get('cvp_services_order_item_id') > 0) {
				return array(
					'state'      => 'services',
					'until_time' => '',
					'notice'     => '',
					'allowances' => json_encode(array(
						array('label' => 'Email', 'used' => 'Being set up', 'allowance' => '', 'percent' => 0,
							'service' => 'mail', 'pending' => true),
						array('label' => 'Backups', 'used' => 'Being set up', 'allowance' => '', 'percent' => 0,
							'service' => 'shelf', 'pending' => true),
					)),
					'manage_url' => JoineryServices::manageUrl(),
				);
			}
			return array('state' => '', 'until_time' => '', 'notice' => '', 'allowances' => '', 'manage_url' => '');
		}
		return array(
			'state'      => 'services',
			'until_time' => $until,
			'notice'     => implode(' ', $notices),
			'allowances' => json_encode($rows),
			'manage_url' => JoineryServices::manageUrl(),
		);
	}

	/**
	 * File the banner for a node-linked site when what it should show has
	 * changed. Returns 'filed', 'same' (the node has it, or it is on its way),
	 * 'busy' (another push is in flight), 'quiet' (a site copy keeps the server
	 * quiet; a later pass sends it) or 'unable: <why>' — an agent without
	 * the primitive, or an older release that does not render the services
	 * state, is a note on the rows, not a failure.
	 *
	 * The digest rides on the job, and a job that completed with this digest
	 * is the node showing it; a failed one is an attempt, so it is filed again.
	 */
	public static function push_node_banner(ManagedNode $node): string {
		// A server a site copy keeps quiet refuses it: sent by a later pass.
		if ($node->quiet_in_site_copy()) {
			return 'quiet';
		}
		$settings = self::node_banner_settings((int)$node->key);
		$digest = hash('sha256', json_encode($settings));
		$latest = ManagementJob::latestForNode($node->key, self::BANNER_JOB_TYPE);
		if ($latest) {
			$params = $latest->get('mjb_parameters');
			if (is_string($params)) { $params = json_decode($params, true); }
			$status = (string)$latest->get('mjb_status');
			$same = is_array($params) && (string)($params['digest'] ?? '') === $digest;
			if ($same && in_array($status, array('completed', 'queued', 'pending', 'running'), true)) {
				return 'same';
			}
			if (in_array($status, array('queued', 'pending', 'running'), true)) {
				return 'busy';
			}
		}
		try {
			$built = JobCommandBuilder::build_hosted_plan_notice($node, $settings);
		} catch (Throwable $e) {
			$note = 'The site cannot show its services banner yet — ' . $e->getMessage();
			foreach (new MultiServiceTenant(array('node_id' => (int)$node->key, 'deleted' => false)) as $tenant) {
				if ((string)$tenant->get('svt_note') !== $note) {
					$tenant->set('svt_note', $note);
					$tenant->save();
				}
			}
			return 'unable: ' . $e->getMessage();
		}
		ManagementJob::createFromBuild($node->key, self::BANNER_JOB_TYPE, $built,
			array('digest' => $digest, 'services' => true), null);
		return 'filed';
	}

	/**
	 * One email per node per transition this tick: grace started, or the
	 * service stopped. Both rows of a site lapse on the same date, so they
	 * arrive together and are told together.
	 */
	private function tell_node_customer(int $node_id): int {
		$told = 0;
		foreach (array('lapsed', 'suspended') as $kind) {
			$services = $this->node_transitions[$node_id][$kind] ?? array();
			if (!$services) {
				continue;
			}
			$provision = CustomerCloudProvision::latest_for_node($node_id);
			if ($provision === null) {
				continue;
			}
			$to = trim((string)$provision->get('cvp_buyer_email'));
			if ($to === '') {
				continue;
			}
			$names = array();
			foreach (array_unique($services) as $service) {
				$names[] = $service === ServiceTenant::SERVICE_MAIL ? 'outbound email' : 'backup storage';
			}
			$grace_ends = '';
			if ($kind === 'lapsed') {
				$row = ServiceTenant::forNode($node_id, $services[0]);
				$grace_ends = $row ? (string)ServiceTenantLadder::graceEnds($row, 'svt_lapse_time', JoineryServices::graceDays()) : '';
			}
			try {
				EmailSender::sendTemplate($kind === 'lapsed' ? 'services_moved_grace' : 'services_moved_suspended', $to, array(
					'recipient'  => InstanceTransfers::recipient_for($provision),
					'domain'     => (string)$provision->get('cvp_domain'),
					'buyer_name' => (string)($provision->get('cvp_buyer_name') ?: 'there'),
					'services'   => implode(' and ', $names),
					'grace_ends' => $grace_ends !== '' ? gmdate('F j, Y', strtotime($grace_ends . ' UTC')) : '',
					'retention_days' => ServiceTenant::RETENTION_DAYS,
					'manage_url' => JoineryServices::manageUrl(),
				));
				$told++;
			} catch (Throwable $e) {
				$this->errors[] = 'node #' . $node_id . ': the ' . $kind . ' email could not be sent: ' . $e->getMessage();
			}
		}
		return $told;
	}

	// ── 3. The meter ─────────────────────────────────────────────────────────

	/** The provider's own count, hourly; the webhook only nudges between reads. */
	private function meter_mail(ServiceTenant $row, ?Smtp2GoClient $client, string $now): int {
		$subaccount = trim((string)$row->get('svt_provider_subaccount_id'));
		if ($subaccount === '' || $client === null) {
			return 0;
		}
		$measured = trim((string)$row->get('svt_figure_time'));
		if ($measured !== '' && substr($measured, 0, 7) === substr($now, 0, 7)
				&& (strtotime($now . ' UTC') - strtotime($measured . ' UTC')) < self::MAIL_FIGURE_SECONDS) {
			return 0;
		}
		$sent = $client->monthToDateSends($subaccount);
		$row->set('svt_figure', $sent);
		$row->set('svt_figure_time', $now);
		$row->save();
		return 1;
	}

	/**
	 * The ledger against a listing, daily, space by space. What is in backup
	 * storage is the truth; each space's rows are brought to its own listing
	 * in both directions, and the figure follows. A space that cannot be
	 * listed is reported and its rows left as they are.
	 */
	private function reconcile_shelf(ServiceTenant $row, string $now): int {
		$last = trim((string)$row->get('svt_reconciled_time'));
		if ($last !== '' && (strtotime($now . ' UTC') - strtotime($last . ' UTC')) < self::SHELF_RECONCILE_SECONDS) {
			return 0;
		}
		$spaces = StorageSpace::of_owner(StorageSpace::OWNER_TENANT, (int)$row->key);
		if (!$spaces) {
			return 0;
		}
		$row->set('svt_reconciled_time', $now);
		$row->save();

		// Keys with an open run are in flight: neither dropped nor adopted.
		$in_flight = array();
		$open = new MultiShelfRun(array('tenant_id' => (int)$row->key, 'state' => ShelfRun::STATE_OPEN, 'deleted' => false));
		foreach ($open as $run) {
			$in_flight[(int)$run->key] = true;
		}

		$changed = 0;
		foreach ($spaces as $space) {
			$listed = $this->listing($row, $space);
			if ($listed === null) {
				continue;
			}
			$known = array();
			$ledger = new MultiShelfObject(array('space_id' => (int)$space->key, 'pruned' => false, 'deleted' => false));
			foreach ($ledger as $object) {
				$key = (string)$object->get('svo_key');
				$known[$key] = true;
				if (isset($in_flight[(int)$object->get('svo_svr_shelf_run_id')])) {
					continue;
				}
				if (!isset($listed[$key])) {
					// Signed (or once completed) and not in backup storage:
					// nothing to count. A multipart still open at the provider
					// is aborted there; the row is kept, marked.
					if (ShelfBroker::abortObject($object, ShelfObject::PRUNED_RECONCILE, $now)) {
						$changed++;
					}
					continue;
				}
				if ((string)$object->get('svo_sha256') !== '' && (int)$object->get('svo_bytes') !== $listed[$key]) {
					// Its run recorded its size and hash; another size there is
					// something other than that run's bytes. Said, never adopted.
					$this->errors[] = $this->label($row) . ': ' . $key . ' is ' . $listed[$key] . ' bytes in backup storage, but its run '
						. 'recorded ' . (int)$object->get('svo_bytes') . ' bytes and a hash: it is not the object that run wrote.';
					continue;
				}
				if ($object->get('svo_completed_time') === null || (int)$object->get('svo_bytes') !== $listed[$key]) {
					$object->set('svo_bytes', $listed[$key]);
					$object->set('svo_completed_time', $object->get('svo_completed_time') ?? $now);
					$object->set('svo_upload_id', null);
					$object->save();
					$changed++;
				}
			}
			foreach ($listed as $key => $size) {
				if (isset($known[$key])) {
					continue;
				}
				// In backup storage and unknown to the ledger: it occupies the
				// tenant's allowance whoever wrote it, so it is counted.
				$object = new ShelfObject(NULL);
				$object->set('svo_svt_service_tenant_id', (int)$row->key);
				$object->set('svo_sps_storage_space_id', (int)$space->key);
				$object->set('svo_key', $key);
				$object->set('svo_bytes', $size);
				$object->set('svo_chain', self::chain_of_key($key, $space->base()));
				$object->set('svo_signed_time', $now);
				$object->set('svo_completed_time', $now);
				$object->save();
				$changed++;
			}
		}
		ShelfBroker::refreshFigure($row);
		return $changed ? 1 : 0;
	}

	/**
	 * One space's listing as [key => bytes], or null (said in the run's
	 * problems) when its target cannot be reached or listed.
	 */
	private function listing(ServiceTenant $row, StorageSpace $space): ?array {
		try {
			list($target, $creds, $bucket) = $space->reach();
			$listed = array();
			// The run ledger files are the plane's own record of the space,
			// written with its key: never a customer's object to count or adopt.
			$ledger = $space->base() . ShelfBroker::LEDGER_DIR . '/';
			foreach (S3Signer::list($creds, $bucket, $space->base()) as $object) {
				$key = (string)($object['key'] ?? '');
				if ($space->holds_key($key) && strpos($key, $ledger) !== 0) {
					$listed[$key] = (int)($object['size'] ?? 0);
				}
			}
			return $listed;
		} catch (\Throwable $e) {
			$this->errors[] = $this->label($row) . ': ' . $space->describe() . ' could not be listed: ' . $e->getMessage();
			return null;
		}
	}

	// ── 4. Abandoned runs ────────────────────────────────────────────────────

	private function abort_stale_runs(ServiceTenant $row, string $now): int {
		$aborted = 0;
		$stale = new MultiShelfRun(array('tenant_id' => (int)$row->key, 'state' => ShelfRun::STATE_OPEN,
			'stale_hours' => ShelfBroker::STALE_RUN_HOURS, 'deleted' => false));
		foreach ($stale as $run) {
			ShelfBroker::abortRun($run, 'The site never finished this run within ' . ShelfBroker::STALE_RUN_HOURS
				. ' hours; the plane cancelled what it had signed.');
			$aborted++;
		}
		return $aborted;
	}

	// ── 5. Retention ─────────────────────────────────────────────────────────

	/**
	 * Every backup stays KEEP_DAYS days after its last file arrived, and the
	 * newest N per profile stay however old, chains and standalone archives
	 * alike, counted across the tenant's spaces. What is older and not among
	 * them goes whole, each from its own space's target. Both are judged by the
	 * ledger's clock: the site writes the date in a backup's name, so a name can
	 * make its backup older than it is, never newer than its first file here.
	 * And they go only as BackupSafety allows: the newest
	 * verified backup and everything newer stay, the newest and the newest whole
	 * site stay, and one goes only once a pass CONFIRM_HOURS earlier found it
	 * surplus too (recorded on its space). The ledger says which are whole
	 * (FleetBackupRetention::is_complete()): what an interrupted run left behind
	 * counts for none of this. A space the tenant moved away from is kept whole
	 * until the active space holds a verified run that could replace everything
	 * filed in it, so there is never a night with no copy to restore. A draining
	 * space left empty is retired.
	 */
	private function retain_chains(ServiceTenant $row, ?int $now = null): int {
		$now = $now ?? time();
		$keep = self::keep_chains();
		$cutoff = $now - self::KEEP_DAYS * 86400;
		$spaces = array();
		$active = null;
		foreach (StorageSpace::of_owner(StorageSpace::OWNER_TENANT, (int)$row->key) as $space) {
			$spaces[(int)$space->key] = $space;
			if ($space->is_active()) { $active = $space; }
		}
		if (!$spaces) {
			return 0;
		}
		$objects = new MultiShelfObject(array('tenant_id' => (int)$row->key, 'completed' => true, 'pruned' => false,
			'deleted' => false));
		// The ledger as a listing per space and profile, filed into restore
		// points exactly as a node's storage is (FleetBackupRetention::group):
		// a chain by its directory, a standalone archive with its sidecar and
		// index. The offloaded-file store (objects/) is no point; it is pruned
		// after the points, by what the kept ones still name.
		$listing = array();    // space id => profile => [['key', 'size', 'last_modified']]
		$rows_by_key = array();
		foreach ($objects as $object) {
			$space = $spaces[(int)$object->get('svo_sps_storage_space_id')] ?? null;
			if ($space === null) {
				continue;
			}
			$key = (string)$object->get('svo_key');
			if (!$space->holds_key($key)) {
				continue;
			}
			$rel = substr($key, strlen($space->base()));
			$slash = strpos($rel, '/');
			if ($slash === false || substr($rel, 0, $slash) === ShelfBroker::LEDGER_DIR) {
				continue; // not under a profile, or a run's ledger file
			}
			$sid = (int)$space->key;
			// The ledger's times are UTC without a zone: said so, so the object
			// prune's comparison with an index's creation is not shifted by
			// this machine's timezone.
			$completed_time = trim((string)$object->get('svo_completed_time'));
			$listing[$sid][substr($rel, 0, $slash)][] = array('key' => $key, 'size' => (int)$object->get('svo_bytes'),
				'last_modified' => $completed_time !== '' ? $completed_time . ' UTC' : '');
			$rows_by_key[$sid][$key] = $object;
		}
		// profile => "point|space" => ['chain' (the point's name), 'space', 'group', 'objects' => [ShelfObject],
		// 'time' (when it was taken, as far as the ledger bears it out), 'landed' (when its last file arrived)]
		$families = array();
		foreach ($listing as $sid => $profiles) {
			foreach ($profiles as $profile => $list) {
				foreach (FleetBackupRetention::group($list, $spaces[$sid]->base() . $profile . '/') as $name => $group) {
					$rows = array();
					$time = FleetBackupRetention::start_time_of($name);
					$landed = 0;
					foreach ($group['keys'] as $key) {
						$rows[] = $rows_by_key[$sid][$key];
						$arrived = (int)strtotime($rows_by_key[$sid][$key]->get('svo_completed_time') . ' UTC');
						$time = min($time, $arrived);
						$landed = max($landed, $arrived);
					}
					$families[$profile][$name . '|' . $sid] = array('chain' => (string)$name, 'space' => $spaces[$sid],
						'group' => $group, 'objects' => $rows, 'time' => $time, 'landed' => $landed);
				}
			}
		}
		$busy = array();
		$open_in = array();   // space id => true while a run of this tenant is open there
		$runs = new MultiShelfRun(array('tenant_id' => (int)$row->key, 'state' => ShelfRun::STATE_OPEN, 'deleted' => false));
		foreach ($runs as $run) {
			$busy[(string)$run->get('svr_chain')] = true;
			$open_in[(int)$run->get('svr_sps_storage_space_id')] = true;
		}
		$verified = array();   // profile => "point|space" => true
		$passes = array();     // profile => every verified backup as a point that may only hold: its files may be gone
		foreach (self::verified_backups((int)$row->key) as $v) {
			$verified[$v['profile']][$v['name'] . '|' . $v['space_id']] = true;
			$t = FleetBackupRetention::start_time_of($v['name']);
			if ($t > 0) {
				$passes[$v['profile']][] = array('item' => $v['name'], 'time' => $t,
					'type' => FleetBackupRetention::type_of($v['name']), 'verified' => true, 'complete' => false);
			}
		}
		// Each space the tenant was moved away from is let go on its own, by
		// what is filed in it.
		$passed = null;
		$held = array();   // space id => true for a draining space kept whole
		foreach ($spaces as $sid => $space) {
			if (!$space->is_draining()) { continue; }
			$passed = $passed ?? self::holds_verified_run($active);
			$types = array();
			foreach ($families as $chains) {
				foreach ($chains as $family) {
					if ((int)$family['space']->key === $sid) { $types[] = FleetBackupRetention::type_of($family['chain']); }
				}
			}
			if (!BackupSafety::releases($passed, $types)) { $held[$sid] = true; }
		}

		// Each space's surplus listing, by "profile/chain".
		$listed_before = array();
		foreach ($spaces as $sid => $space) {
			foreach ($space->surplus_listed() as $name => $first) {
				$listed_before[$sid][$name] = $first;
			}
		}
		$listed = array();
		$deleting = array();   // profile => [id]
		foreach ($families as $profile => $chains) {
			// Newest first by when each was taken: a name sort would order
			// chains and standalone archives by family instead of by age.
			uksort($chains, function ($a, $b) use ($chains) {
				return $chains[$b]['time'] <=> $chains[$a]['time'] ?: strcmp($b, $a);
			});
			$families[$profile] = $chains;
			$points = array();
			$before = array();
			$surplus = array();
			$have = 0;
			foreach ($chains as $id => $family) {
				$sid = (int)$family['space']->key;
				$complete = FleetBackupRetention::is_complete($family['group']);
				$points[] = array('item' => $id, 'time' => $family['time'],
					'type' => FleetBackupRetention::type_of($family['chain']), 'complete' => $complete,
					'verified' => isset($verified[$profile][$id]));
				// Everything older than the newest N whole backups that is also
				// past its days; what is not whole takes none of those places.
				if ($have < $keep) {
					if ($complete) { $have++; }
				} elseif ($family['landed'] < $cutoff) {
					$surplus[] = $id;
				}
				if (isset($listed_before[$sid][$profile . '/' . $family['chain']])) {
					$before[$id] = $listed_before[$sid][$profile . '/' . $family['chain']];
				}
			}
			$whole = function (string $id) use ($chains): ?bool {
				$keys = array();
				foreach ($chains[$id]['objects'] as $object) { $keys[(string)$object->get('svo_key')] = (int)$object->get('svo_bytes'); }
				return self::is_whole($chains[$id]['space'], $chains[$id]['chain'], $keys);
			};
			$decision = BackupSafety::confirm($points, $surplus, $before, $now, $passes[$profile] ?? array(), $whole);
			if (in_array('unseen', $decision['held'], true)) {
				$this->errors[] = $this->label($row) . ': the newest ' . $profile . ' backups could not be read in backup storage, so none was let go';
			}
			foreach ($decision['listed'] as $id => $first) {
				$listed[(int)$chains[$id]['space']->key][$profile . '/' . $chains[$id]['chain']] = $first;
			}
			$deleting[$profile] = $decision['delete'];
		}

		$pruned = 0;
		$gone = array();   // profile => [point id => true], the points deleted this pass
		foreach ($deleting as $profile => $ids) {
			foreach ($ids as $id) {
				$family = $families[$profile][$id];
				$space = $family['space'];
				if (isset($busy[$family['chain']]) || isset($held[(int)$space->key])) {
					continue;
				}
				try {
					list($target, $creds, $bucket) = $space->reach();
					// Deleted whole or not at all: while object lock holds any
					// of it, it stays surplus for a pass after that date (F8).
					if ($target->held_until($family['landed']) > $now) {
						continue;
					}
					$stopped = false;
					foreach ($family['objects'] as $object) {
						if (!$this->delete_object($creds, $bucket, (string)$object->get('svo_key'))) {
							// The clocks disagree by more than the margin: the
							// chain waits, still surplus and unmarked, for a
							// later pass; what was deleted answers 404 then.
							$stopped = true;
							break;
						}
					}
					if ($stopped) {
						continue;
					}
					// Only once every object is gone are the rows marked: a
					// half-deleted chain must keep looking like one that still
					// needs deleting.
					foreach ($family['objects'] as $object) {
						$object->markPruned(ShelfObject::PRUNED_RETENTION);
					}
					unset($listed[(int)$space->key][$profile . '/' . $family['chain']]);
					$gone[$profile][$id] = true;
					$pruned++;
				} catch (\Throwable $e) {
					$this->errors[] = $this->label($row) . ': retention of ' . $profile . '/' . $family['chain'] . ' in '
						. $space->describe() . ' failed: ' . $e->getMessage();
					error_log('ServiceTenantWatch: retention of ' . $family['chain'] . ' for ' . $this->label($row) . ' failed: ' . $e->getMessage());
				}
			}
		}
		// The third family: offloaded files no kept point names any more, judged
		// per space and profile from the points that are LEFT, by the rule a
		// node's storage is pruned by (FleetBackupRetention::prune_objects), and
		// each of them stays its KEEP_DAYS days like a backup does: until the next
		// real run has named it, backup storage may hold its only other copy. A
		// space held while the tenant moves keeps everything.
		$pruned_objects = 0;
		foreach ($listing as $sid => $profiles) {
			$space = $spaces[$sid];
			// Held while the tenant moves; and left alone while a run is open
			// there, whose index (not yet uploaded) may name what no kept one does.
			if (isset($held[$sid]) || isset($open_in[$sid])) {
				continue;
			}
			foreach ($profiles as $profile => $list) {
				$kept = array();
				foreach ($families[$profile] ?? array() as $id => $family) {
					if ((int)$family['space']->key === $sid && !isset($gone[$profile][$id])) {
						$kept[] = $family['group'];
					}
				}
				try {
					list($target, $creds, $bucket) = $space->reach();
					$delete = function ($key) use ($creds, $bucket, $sid, $rows_by_key) {
						if (!$this->delete_object($creds, $bucket, (string)$key)) {
							return false; // object lock still holds it: a later pass
						}
						if (isset($rows_by_key[$sid][$key])) {
							$rows_by_key[$sid][$key]->markPruned(ShelfObject::PRUNED_RETENTION);
						}
					};
					if ($space->is_draining() && !$kept) {
						// A space the tenant moved away from with no point left:
						// nothing in it is needed, and no run in the new space
						// names what is here. Its offloaded files go with it, as
						// a node's do, so it can retire.
						foreach ($list as $o) {
							if ($delete($o['key']) !== false) { $pruned_objects++; }
						}
						continue;
					}
					$pruned_objects += count(FleetBackupRetention::prune_objects($list, $space->base() . $profile . '/', $kept,
						FleetBackupRetention::shelf_reader($creds, $bucket), $delete, $cutoff));
				} catch (\Throwable $e) {
					$this->errors[] = $this->label($row) . ': retention of the offloaded files in ' . $space->describe()
						. ' failed: ' . $e->getMessage();
				}
			}
		}

		foreach ($spaces as $sid => $space) {
			try {
				$space->record_surplus($listed[$sid] ?? array());
			} catch (\Throwable $e) {
				$this->errors[] = $this->label($row) . ': ' . $space->describe() . ' could not record what is surplus: ' . $e->getMessage();
			}
		}
		if ($pruned || $pruned_objects) {
			ShelfBroker::refreshFigure($row);
		}
		foreach ($spaces as $sid => $space) {
			if ($space->is_draining() && !isset($held[$sid])) {
				$pruned += $this->retire_if_empty($row, $space);
			}
		}
		return $pruned;
	}

	/**
	 * The tenant's backups its site reported verified, by the name each is
	 * filed under: a chain's folder, or the archive a standalone run stored
	 * (such a run names no chain, so its ledger rows name it, kept ones and
	 * pruned ones alike). Whether the files are still there is not said here.
	 * 'proves' is whether the run speaks for its space as it is now: finished
	 * there with something stored, since the space became active.
	 *
	 * @return array list of ['profile' => string, 'space_id' => int, 'name' => string, 'proves' => bool]
	 */
	private static function verified_backups(int $tenant_id): array {
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT DISTINCT r.svr_profile AS profile,
				r.svr_sps_storage_space_id AS space_id, r.svr_chain AS chain, substr(o.svo_key, length(r.svr_base_key) + 1) AS file,
				CASE WHEN r.svr_state = 'finished' AND r.svr_create_time >= s.sps_opened_time
				  AND EXISTS (SELECT 1 FROM svo_shelf_objects x WHERE x.svo_svr_shelf_run_id = r.svr_shelf_run_id
				              AND x.svo_completed_time IS NOT NULL AND x.svo_delete_time IS NULL) THEN 1 ELSE 0 END AS proves
			FROM svr_shelf_runs r
			LEFT JOIN sps_storage_spaces s ON s.sps_storage_space_id = r.svr_sps_storage_space_id
			LEFT JOIN svo_shelf_objects o ON o.svo_svr_shelf_run_id = r.svr_shelf_run_id AND COALESCE(r.svr_chain, '') = ''
				AND o.svo_completed_time IS NOT NULL AND o.svo_delete_time IS NULL
				AND strpos(substr(o.svo_key, length(r.svr_base_key) + 1), '/') = 0
			WHERE r.svr_svt_service_tenant_id = ? AND r.svr_verified_time IS NOT NULL AND r.svr_delete_time IS NULL");
		$q->execute(array($tenant_id));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$name = (string)$r['chain'] !== '' ? (string)$r['chain'] : (string)$r['file'];
			// Beside a standalone archive the run stored its key file and index.
			if ((string)$r['chain'] === '' && !BackupNaming::is_backup($name)) { continue; }
			$out[] = array('profile' => (string)$r['profile'], 'space_id' => (int)$r['space_id'], 'name' => $name, 'proves' => (int)$r['proves'] === 1);
		}
		return $out;
	}

	/**
	 * Whether a restore point the ledger calls complete holds what its manifest
	 * names (FleetBackupRetention::is_whole()): the manifest is read from the
	 * space, its files are the ledger's.
	 *
	 * @param array $keys the point's files in the ledger, key => bytes
	 */
	private static function is_whole(StorageSpace $space, string $name, array $keys): ?bool {
		$present = array();
		$dir_key = '';
		foreach ($keys as $key => $bytes) {
			$present[basename((string)$key)] = $bytes > 0 ? (int)$bytes : null;
			$dir_key = dirname((string)$key) . '/';
		}
		return FleetBackupRetention::is_whole($name, $present, $dir_key, (int)$space->key, function (string $key) use ($space) {
			list(, $creds, $bucket) = $space->reach();
			return FleetBackupRetention::shelf_reader($creds, $bucket)($key);
		});
	}

	/**
	 * What the space has proven since it became active: 'project' when it holds
	 * a whole-site backup the site has since verified restorable, 'database'
	 * when only a database-only one, '' for none. The ledger must still hold
	 * the backup's files, all its manifest names: an unverified run, one from
	 * an earlier time the tenant was here, or one whose files are gone or could
	 * not be read proves nothing about now.
	 */
	public static function holds_verified_run(?StorageSpace $space): string {
		$passed = '';
		if ($space === null) {
			return $passed;
		}
		$keys = null;
		$groups = array();
		foreach (self::verified_backups($space->owner_id()) as $v) {
			if (!$v['proves'] || $v['space_id'] !== (int)$space->key) { continue; }
			if ($keys === null) {
				$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT svo_key, svo_bytes FROM svo_shelf_objects WHERE svo_sps_storage_space_id = ?
					AND svo_completed_time IS NOT NULL AND svo_pruned_time IS NULL AND svo_delete_time IS NULL");
				$q->execute(array((int)$space->key));
				$keys = $q->fetchAll(PDO::FETCH_KEY_PAIR);
			}
			$groups[$v['profile']] = $groups[$v['profile']] ?? FleetBackupRetention::group(array_keys($keys), $space->base() . $v['profile'] . '/');
			$group = $groups[$v['profile']][$v['name']] ?? null;
			if ($group === null || !FleetBackupRetention::is_complete($group)
					|| self::is_whole($space, $v['name'], array_intersect_key($keys, array_flip($group['keys']))) !== true) { continue; }
			$type = FleetBackupRetention::type_of($v['name']);
			if ($type === 'project') {
				return $type;
			}
			$passed = $type;
		}
		return $passed;
	}

	/** A draining space whose ledger and listing are both empty is retired. 1 when it was. */
	private function retire_if_empty(ServiceTenant $row, StorageSpace $space): int {
		$live = new MultiShelfObject(array('space_id' => (int)$space->key, 'pruned' => false, 'deleted' => false));
		if (count($live) > 0) {
			return 0;
		}
		$listed = $this->listing($row, $space);
		if ($listed === null || $listed) {
			return 0;
		}
		$space->retire();
		return 1;
	}

	/**
	 * The prune-after day has come for a stopped tenant: everything in every
	 * one of its spaces goes, once, each from its own target, and the ledger
	 * rows are kept, marked as a lapse. A space that cannot be reached leaves
	 * the prune undone (said in the run's problems) for the next pass, and so
	 * does an object object lock still holds (F8): the prune is finished, the
	 * rows marked and the tenant told, only once nothing is left.
	 */
	private function prune_if_due(ServiceTenant $row, string $now): int {
		$after = trim((string)$row->get('svt_prune_after_time'));
		if ($after === '' || $after > $now || $row->get('svt_pruned_time') !== null) {
			return 0;
		}
		$state = (string)$row->get('svt_state');
		if ($state !== ServiceTenant::STATE_SUSPENDED && $state !== ServiceTenant::STATE_RELEASED) {
			return 0;
		}
		$spaces = StorageSpace::of_owner(StorageSpace::OWNER_TENANT, (int)$row->key);
		$deleted = 0;
		$held = 0;   // latest date object lock holds anything left until
		$clock = (int)strtotime($now . ' UTC');
		foreach ($spaces as $space) {
			try {
				list($target, $creds, $bucket) = $space->reach();
				$objects = array();
				$newest = 0;
				foreach (S3Signer::list($creds, $bucket, $space->base()) as $object) {
					$key = (string)($object['key'] ?? '');
					if ($space->holds_key($key)) {
						$objects[] = $key;
						$newest = max($newest, (int)strtotime((string)($object['last_modified'] ?? '')));
					}
				}
				// While the lock holds what was written last, the space waits
				// whole: no delete is tried that the provider would refuse.
				$until = $objects ? $target->held_until($newest ?: $clock) : 0;
				if ($until > $clock) {
					$held = max($held, $until);
					continue;
				}
				foreach ($objects as $key) {
					if ($this->delete_object($creds, $bucket, $key)) {
						$deleted++;
					} else {
						$held = max($held, $clock + 86400);   // the clocks disagree: a day on
					}
				}
			} catch (\Throwable $e) {
				$this->errors[] = $this->label($row) . ': the lapse prune of ' . $space->describe() . ' failed: ' . $e->getMessage();
				return 0;
			}
		}
		if ($held > 0) {
			error_log('ServiceTenantWatch: the lapse prune of ' . $this->label($row) . ' deleted ' . $deleted
				. ' object(s); object lock holds the rest until ' . gmdate('Y-m-d H:i', $held) . ' UTC, and a pass after that finishes it.');
			return 0;
		}
		$ledger = new MultiShelfObject(array('tenant_id' => (int)$row->key, 'pruned' => false, 'deleted' => false));
		foreach ($ledger as $object) {
			$object->markPruned(ShelfObject::PRUNED_LAPSE, $now);
		}
		foreach ($spaces as $space) {
			if ($space->is_draining()) {
				$space->retire();
			}
		}
		$row->set('svt_figure', 0);
		$row->set('svt_figure_time', $now);
		$row->set('svt_pruned_time', $now);
		$row->set('svt_notice', 'The getjoinery backup storage copies of this site were pruned on ' . substr($now, 0, 10)
			. ', ' . ServiceTenant::RETENTION_DAYS . ' days after the service stopped.');
		$row->save();
		error_log('ServiceTenantWatch: pruned ' . $deleted . ' object(s) from backup storage of ' . $this->label($row) . '.');
		return 1;
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/** The backups kept per profile on every active tenant's backup storage, however old. */
	public static function keep_chains(): int {
		return LibraryFunctions::whole_number(Globalvars::get_instance()->get_setting('server_manager_services_shelf_keep_chains', false, true), 4, 1);
	}

	/** The chain segment of a key under the tenant prefix, or ''. */
	public static function chain_of_key(string $key, string $base): string {
		$parts = explode('/', substr($key, strlen($base)));
		return count($parts) >= 3 ? (string)$parts[1] : '';
	}

	/** Delete one object; false when object lock still holds it. */
	private function delete_object(array $creds, string $bucket, string $key): bool {
		$resp = S3Signer::delete($creds, $bucket, '/' . ltrim($key, '/'));
		$status = (int)($resp['status'] ?? 0);
		if ($status === S3Signer::LOCKED) {
			return false;
		}
		if (($status < 200 || $status >= 300) && $status !== 404) {
			throw new RuntimeException('HTTP ' . $status . ' deleting ' . $key);
		}
		return true;
	}

	private function mail_client(): ?Smtp2GoClient {
		if ($this->client === false) {
			$this->client = Smtp2GoClient::fromSettings();
		}
		return $this->client;
	}

	private function label(ServiceTenant $row): string {
		return (string)$row->get('svt_service') . ' tenant ' . (string)$row->get('svt_slug')
			. ' (' . (string)$row->get('svt_host') . ')';
	}
}
