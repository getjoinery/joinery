<?php
/**
 * HostedTrialWatch — the commercial half of a hosted site, worked each tick.
 *
 * The mail leg builds a hosted site's sending. This watches what happens to it
 * afterwards: whether a trial is running out, whether an allowance is nearly
 * gone, whether a payment failed and what falls due if it stays failed
 * (specs/hosted_trial_provisioning.md §4.6, §6, §7).
 *
 * Five things happen here, and nothing else:
 *
 *   1. A hosted provision that finished gets its billing row — on trial if a
 *      trial is configured, subscribed from day one if not.
 *   2. Every live row's banner is composed and, WHEN IT CHANGES, pushed to the
 *      site as managed settings. When it changes, not every tick: a banner that
 *      dispatched a job every fifteen minutes forever would be a load, a job
 *      log nobody can read, and no better a banner.
 *   3. A grace period that ran out shuts the instance down and raises a
 *      deletion task for a person. An instance already deleted at the provider
 *      counts as shut down, once its account proves it is gone
 *      (instance_not_gone()).
 *   4. A shelf whose keep-period ran out is pruned.
 *   5. Once per billing period, the operator is told if the ACCOUNT's outbound
 *      transfer pool is nearly spent.
 *
 * THE PLATFORM NEVER DELETES A CLOUD INSTANCE. Shutdown is the strongest
 * automatic action there is; the deletion that actually stops the bill is a
 * person at the provider, and this raises a signal asking for it. A billing
 * fact should not be able to destroy somebody's data unattended, and this is
 * where that rule is either kept or quietly lost.
 *
 * THE GRACE CLOCK ITSELF IS NOT SET HERE. HostedTrialSignals sets it, from the
 * store's own signals, because whether a subscription is paying is the store's
 * fact. An ending is announced once and can be lost, so each pass also has it
 * read the store's record of every running site's subscription. This only acts
 * on the dates that clock wrote, and asks the store's own record once more
 * before a date costs a site anything: a paying site is neither stopped nor its
 * backups pruned.
 *
 * WHAT IS NOT DONE HERE, ON PURPOSE: nothing about sending health. The mail
 * provider counts a customer's sends against their subaccount's monthly limit
 * and refuses past it, and its own abuse controls act on bounces and
 * complaints. Its webhook events reach this plane only to move the banner's
 * "sent this month" figure. A second enforcement here would be built on
 * unsigned events and would duplicate a decision the provider already makes
 * with better information.
 *
 * @version 1.20 - an instance deleted by hand at the provider counts as shut down, when the same account answers and does
 *                 not list it; its backups still wait the normal time (instance_not_gone, keep_shelf_wait)
 * @version 1.19 - each pass first moves a row to the line a plan change put in its line's place
 *                 (HostedTrialSignals::follow_plan_change)
 * @version 1.18 - a trial length that is no whole number is none
 * @version 1.17 - each pass starts the wind-down of a running site whose subscription is recorded as over and whose
 *                 announcement was lost (HostedTrialSignals::start_if_ended)
 * @version 1.16 - before a grace period's end stops a site, and before its backups are pruned, the paying line is asked
 *                 again (HostedTrialSignals::clear_if_paid); a container's stop counts only when it was asked for in
 *                 this grace period, so a second one stops the site again
 * @version 1.15 - no banner is pushed to a server a site copy keeps quiet
 * @version 1.14 - the disk row reads the data pool where the site has one: the root filesystem's figure counted the
 *                 pool's reserved image and read 82% on a new site (getjoinery T6, 2026-12-15)
 * @version 1.13 - the banner carries an AI credit row, with Buy more AI credit (specs/hosted_ai_credit.md)
 * @version 1.12 - the plan row records the paying line only when this site's store sold it, and reads its period end the same way (hosting_after_purchase B11)
 * @version 1.11 - a held Starter site whose backups were pruned is marked ready to remove (htr_remove_ready_time)
 *                and hosted.removal_ready tells the operator once; a site with no storage space has nothing to
 *                prune, and its keep-period ends with none (hosting_paid_launch B1); a shut-down site a person
 *                brought back is subscribed again once its host has started it (HostedLateReturn::settle, O3)
 * @version 1.10 - a suspended site gets no banner and no storage pause, and a Starter stop that did not take is asked
 *                 again (HostedSuspensions::recheck_hold); its grace still runs
 * @version 1.9 - a container site is recorded shut down only when its host's answer says the container is stopped
 *                and held (done, not the job's status); a hold that failed or did not take is asked again once
 *                an hour; hosted.container_held tells a person it still takes a place (reviewer2 F2-4, R2-1, R2-3)
 * @version 1.8 - a container site at the end of grace has its container stopped and held by its host's agent;
 *                nothing is owed at the provider, and an empty instance id is never read as already off
 * @version 1.7 - a new row catches up on a cancel or failed payment that came before it
 * @version 1.6 - the shutdown uses the driver of the account's own provider
 * @version 1.5 - a site is shut down with its own account's credential; the transfer pool watched is the default
 *                account's, where hosted orders go (cloud_accounts_list)
 * @version 1.4 - the keep-period prune empties what this operator took in each storage space, and a refused
 *                delete is reported with its reason
 * @version 1.3 - sold sites only (CustomerCloudProvision::is_sold): a site copy on the operator's account
 *                is never put on a trial (specs/site_copy.md B39)
 * @version 1.2 - the allowance pause and backup-storage prune are NodeBackupShelf's, shared with the
 *                Services watch for a site moved to its customer's own cloud account
 * @version 1.1
 */

class HostedTrialWatch {

	/** Percentage of an allowance at which the customer's banner warns. */
	const WARN_PERCENT = 80;

	/** Percentage of the account transfer pool at which the OPERATOR is told. */
	const TRANSFER_WARN_PERCENT = 80;

	/** The job type carrying a site's hosting banner to it. */
	const JOB_TYPE = 'hosted_plan_notice';

	/** How long after a grace-end hold that did not take before its host is asked again. */
	const HOLD_RETRY_SECONDS = 3600;

	/** @var array Human-readable problems for the run summary. */
	private $errors = array();

	public function run(array $config): array {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/hosted_trials_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionHostedMail.php'));
		// Named explicitly: classes under a plugin's includes/provisioning/ are
		// not on the name-resolution path.
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/ProvisionCustomerCloud.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/HostedTrialSignals.php'));
		require_once(PathHelper::getIncludePath('includes/SignalBus.php'));

		$provisions = self::sold_sites();
		if (count($provisions) === 0) {
			return array('status' => 'skipped', 'message' => 'No hosted sites to watch.');
		}

		$acted = 0;
		foreach ($provisions as $provision) {
			try {
				$acted += $this->watch($provision);
			} catch (Throwable $e) {
				$this->errors[] = $provision->get('cvp_domain') . ': ' . $e->getMessage();
				error_log('HostedTrialWatch: ' . $provision->get('cvp_domain') . ': ' . $e->getMessage());
			}
		}

		try {
			$acted += $this->watch_transfer_pool();
		} catch (Throwable $e) {
			$this->errors[] = 'transfer pool: ' . $e->getMessage();
		}

		$message = 'Hosted sites: ' . $acted . ' change(s) across ' . count($provisions) . ' site(s).';
		if ($this->errors) {
			$message .= ' ' . count($this->errors) . ' problem(s): ' . implode('; ', array_slice($this->errors, 0, 3));
			if (count($this->errors) > 3) { $message .= ' …'; }
			return array('status' => 'error', 'message' => $message);
		}
		return array('status' => 'success', 'message' => $message);
	}

	/**
	 * The sites this watch bills: finished, on the operator's account, and
	 * sold. A relay shard and a site copy are on our accounts too, and a
	 * trial ending would shut a copy down: after a switch-over, that copy is
	 * the live site.
	 */
	public static function sold_sites(): array {
		$out = array();
		foreach (new MultiCustomerCloudProvision(array(
			'hosting_mode' => 'operator',
			'status'       => 'done',
			'deleted'      => false,
		)) as $provision) {
			if ($provision->is_sold()) {
				$out[] = $provision;
			}
		}
		return $out;
	}

	/** One site, one tick. Returns how many things changed. */
	private function watch($provision): int {
		$trial = HostedTrial::for_provision($provision->key);
		if ($trial === null) {
			$this->open_row($provision, self::trial_days());
			return 1;
		}
		$changed = (int)HostedTrialSignals::follow_plan_change($trial);
		if ((string)$trial->get('htr_state') === HostedTrial::STATE_SHUTDOWN) {
			// A held site a person brought back is subscribed again once its
			// host has started it (HostedLateReturn).
			if (HostedLateReturn::settle($provision, $trial) > 0) {
				return 1;
			}
			// Nor is it pruned while its host is starting it.
			if (HostedLateReturn::open_start_job($provision) !== null) {
				return $changed;
			}
			return $changed + $this->prune_shelf_if_due($provision, $trial);
		}

		// Before anything reads it: a month rolls whether or not a webhook
		// arrives to notice it, and a banner showing last month's sends against
		// this month's allowance is wrong for the whole of a quiet first week.
		$changed += $this->roll_count($trial);
		$changed += (int)HostedTrialSignals::start_if_ended($trial);
		$changed += $this->convert_if_trial_ended($trial);
		// A suspended site is stopped on purpose: nothing is sent to it, and its
		// node's backup policy is the suspension's to put back (HostedSuspensions).
		// A Starter stop that did not take is asked again; its grace still runs
		// out as any other's.
		if (HostedSuspension::open_for($provision->key) !== null) {
			return $changed + HostedSuspensions::recheck_hold($provision) + $this->shut_down_if_due($provision, $trial);
		}
		$changed += $this->enforce_storage_allowance($provision, $trial);
		$changed += $this->shut_down_if_due($provision, $trial);
		$changed += $this->push_banner($provision, $trial);
		return $changed;
	}

	// ── 1. The billing row ────────────────────────────────────────────────────

	/**
	 * A hosted site's first day.
	 *
	 * With a trial configured the row opens on trial, ending when the store
	 * says the subscription's first period does or, failing a date from the
	 * store, after the configured length — a date that is roughly right beats
	 * no date on a banner whose whole job is to say when something happens.
	 * With no trial the subscription has been charging since checkout and the
	 * row opens subscribed: there is nothing to count down to, so nothing is
	 * invented.
	 */
	private function open_row($provision, int $trial_days): void {
		$trial = new HostedTrial(NULL);
		$trial->set('htr_cvp_customer_cloud_provision_id', (int)$provision->key);
		// The paying line only when this site's store sold it: the store's
		// signals find the row by it, and another store's id is not one of ours.
		$paying = $provision->paying_line();
		$trial->set('htr_external_order_item_id', $paying !== null ? (int)$paying->key : null);
		if ($trial_days > 0) {
			$trial->set('htr_state', HostedTrial::STATE_TRIAL);
			$trial->set('htr_trial_ends_time', $this->trial_end_for($provision, $trial_days));
		} else {
			$trial->set('htr_state', HostedTrial::STATE_SUBSCRIBED);
		}
		$trial->set('htr_counts_reset_time', gmdate('Y-m-d H:i:s'));
		$trial->prepare();
		$trial->save();
		// A cancel or failed payment from before this row existed.
		HostedTrialSignals::catch_up($trial);
		error_log('HostedTrialWatch: hosting started for ' . $provision->get('cvp_domain')
			. ($trial_days > 0
				? '; the trial ends ' . $trial->get('htr_trial_ends_time') . ' UTC.'
				: '; billed from the first day.'));
	}

	/** The configured trial length in days. Zero means hosting is billed from checkout. */
	public static function trial_days(): int {
		return LibraryFunctions::whole_number(Globalvars::get_instance()->get_setting('server_manager_hosted_trial_days', true, true), 0);
	}

	/** When the free period ends, from the store's own dates where there are any. */
	private function trial_end_for($provision, int $days): string {
		// The store lives on another site in some deployments. The configured
		// length is the answer then, and it is a good one.
		$item = $provision->paying_line();
		if ($item !== null) {
			$end = trim((string)$item->get('odi_subscription_period_end'));
			if ($end !== '') {
				return $end;
			}
		}
		return gmdate('Y-m-d H:i:s', time() + ($days * 86400));
	}

	/**
	 * Roll the month's sending count when the calendar has moved on.
	 *
	 * The webhook resets it too, on the first event of a new month — but a
	 * customer who sends nothing in the first week of a month would otherwise
	 * carry last month's total on their banner. Both places reset; whichever
	 * gets there first is right, and neither depends on the other having run.
	 */
	private function roll_count($trial): int {
		$reset = trim((string)$trial->get('htr_counts_reset_time'));
		if ($reset !== '' && gmdate('Y-m', strtotime($reset . ' UTC')) === gmdate('Y-m')) {
			return 0;
		}
		$trial->set('htr_sent_count', 0);
		$trial->set('htr_counts_reset_time', gmdate('Y-m-d H:i:s'));
		$trial->save();
		return 1;
	}

	/**
	 * The free period ended and nothing went wrong: the customer is a
	 * subscriber.
	 *
	 * Nothing else in the platform says so. The store dispatches
	 * subscription.payment_recovered only for an item that was actually in
	 * trouble, and a first successful charge at the end of a trial is not that
	 * — so a site left to itself would sit at `trial` forever with a banner
	 * counting down to a date that has passed. The failure path is unaffected:
	 * a charge that failed has already moved this row to `grace`, and grace is
	 * not a state this converts out of.
	 */
	private function convert_if_trial_ended($trial): int {
		if ((string)$trial->get('htr_state') !== HostedTrial::STATE_TRIAL) {
			return 0;
		}
		$ends = trim((string)$trial->get('htr_trial_ends_time'));
		if ($ends === '' || strtotime($ends . ' UTC') > time()) {
			return 0;
		}
		$trial->set('htr_state', HostedTrial::STATE_SUBSCRIBED);
		$trial->save();
		return 1;
	}

	// ── 2. The banner ─────────────────────────────────────────────────────────

	/**
	 * Compose what this site's admins should see, and push it if it differs
	 * from what they are already seeing.
	 *
	 * The digest is over the composed VALUES, so a change of a single
	 * percentage point does dispatch a job — which is right: the numbers are
	 * the reason anyone reads the thing. What it stops is the identical banner
	 * being re-sent every quarter of an hour for the life of the site.
	 */
	private function push_banner($provision, $trial): int {
		$node = $this->node_of($provision);
		if ($node === null) {
			return 0;
		}
		$settings = $this->banner_settings($provision, $trial);
		$digest = hash('sha256', json_encode($settings));

		// THE DIGEST RECORDS WHAT THE SITE IS ACTUALLY SHOWING, so it is stamped
		// when the node answers — not when the job is filed. Stamped at dispatch,
		// a refused push would be remembered as delivered and nothing would ever
		// retry it: for a subscribed site with steady allowances the values never
		// change again, so "never" is the honest length of that wait.
		$mine = ManagementJob::latestForNode($node->key, self::JOB_TYPE);
		if ($mine && (string)$mine->get('mjb_status') === 'completed'
				&& (string)$trial->get('htr_pushed_digest') !== $digest
				&& (string)$this->job_digest($mine) === $digest) {
			// The node has this exact banner. Record it and stop re-sending.
			$trial->set('htr_pushed_digest', $digest);
			$trial->set('htr_pushed_time', gmdate('Y-m-d H:i:s'));
			$trial->save();
			return 1;
		}
		if ($digest === (string)$trial->get('htr_pushed_digest')) {
			return 0;
		}
		// One in flight at a time: two banner pushes queued together would
		// arrive in an order nobody chose, and the older one would land last.
		if ($mine && in_array((string)$mine->get('mjb_status'),
				array('queued', 'pending', 'running'), true)) {
			return 0;
		}
		// A server a site copy keeps quiet refuses the push. It is sent once
		// the row names a working site again.
		if ($node->quiet_in_site_copy()) {
			return 0;
		}
		// Anything else — a failed push, or none at all — means the site is not
		// showing this banner, so one is filed. A failure is an attempt, not an
		// outcome.
		try {
			$built = JobCommandBuilder::build_hosted_plan_notice($node, $settings);
		} catch (Throwable $e) {
			// An agent too old to carry the primitive. Worth saying once on the
			// row, never worth an alert per tick: the site works, its owner
			// simply is not being told about their hosting.
			$trial->set('htr_note', 'The site cannot show its hosting banner yet — ' . $e->getMessage());
			$trial->save();
			return 0;
		}
		ManagementJob::createFromBuild($node->key, self::JOB_TYPE, $built,
			array('provision_id' => (int)$provision->key, 'digest' => $digest), null);
		return 1;
	}

	/** The banner digest a filed notice job carries, or ''. */
	private function job_digest($job): string {
		$params = $job->get('mjb_parameters');
		if (is_string($params)) { $params = json_decode($params, true); }
		return is_array($params) ? (string)($params['digest'] ?? '') : '';
	}

	/**
	 * The five VALUES a hosted site's banner renders from.
	 *
	 * Values, not setting names: which settings they land in is decided by
	 * utils/hosted_plan_notice.php on the node.
	 */
	public function banner_settings($provision, $trial): array {
		$state = (string)$trial->get('htr_state');
		$until = '';
		switch ($state) {
			case HostedTrial::STATE_TRIAL: $until = (string)$trial->get('htr_trial_ends_time'); break;
			case HostedTrial::STATE_GRACE: $until = (string)$trial->get('htr_grace_ends_time'); break;
		}
		$settings = Globalvars::get_instance();
		// One sentence, carrying whatever has actually been done to this site.
		// A paused shelf is not a billing state, and a pause the customer is
		// never told about is a backup that silently stops.
		return array(
			'state'      => $state,
			'until_time' => $until,
			'notice'     => $this->storage_pause_notice($provision),
			'allowances' => json_encode($this->allowances($provision, $trial)),
			'manage_url' => trim((string)$settings->get_setting('server_manager_hosted_manage_url')),
		);
	}

	/**
	 * Each allowance, what is used of it, and the ONE action for that service.
	 *
	 * The action is always "open your own account", never a bigger plan —
	 * there is no bigger plan, and a customer who has outgrown the hosting is
	 * better served by their own provider. Each figure comes from the party
	 * that actually counts it: the mail provider counts sends, the retention
	 * pass sizes backup storage, the node reports its own disk. None of them is
	 * copied into a meter here that could disagree with the thing that decides.
	 */
	public function allowances($provision, $trial): array {
		$settings = Globalvars::get_instance();
		$out = array();

		$send_allowance = ProvisionHostedMail::send_allowance();
		$sent = (int)$trial->get('htr_sent_count');
		$out[] = array(
			'label'        => 'Email sent this month',
			'used'         => number_format($sent),
			'allowance'    => number_format($send_allowance),
			'percent'      => $send_allowance > 0 ? (int)round(100 * $sent / $send_allowance) : 0,
			'action_label' => 'Use your own email account',
			'action_url'   => trim((string)$settings->get_setting('server_manager_smtp2go_referral_url')),
		);

		$node = $this->node_of($provision);
		$shelf_allowance_gb = max(1, (int)$settings->get_setting('server_manager_hosted_shelf_allowance_gb', true, true));
		$shelf_bytes = $node ? (int)$node->get('mgn_backup_shelf_bytes') : 0;
		$shelf_gb = $shelf_bytes / 1073741824;
		$out[] = array(
			'label'        => 'Backups stored',
			'used'         => self::gb($shelf_gb),
			'allowance'    => $shelf_allowance_gb . ' GB',
			'percent'      => (int)round(100 * $shelf_gb / $shelf_allowance_gb),
			'action_label' => 'Use your own storage',
			'action_url'   => trim((string)$settings->get_setting('server_manager_storage_referral_url')),
		);

		$ai = self::ai_allowance($provision);
		if ($ai !== null) {
			$out[] = $ai;
		}

		// Disk is the node's own figure, already badged on its overview. There
		// is no action here that is not "move to your own server", and a full
		// disk stops the site on its own long before anything we could do.
		$disk = $node ? self::disk_percent($node) : null;
		if ($disk !== null) {
			$out[] = array(
				'label'        => 'Disk used',
				'used'         => $disk . '%',
				'allowance'    => '100%',
				'percent'      => $disk,
				'action_label' => 'Move to your own server',
				'action_url'   => trim((string)$settings->get_setting('server_manager_linode_referral_url')),
			);
		}
		return $out;
	}

	/**
	 * The AI credit row (specs/hosted_ai_credit.md §3.5 step 5), or null when
	 * the site has no working AI credit yet.
	 *
	 * Its action differs from the others on purpose: buying more from us is
	 * the off-ramp here (the site can also enter its own provider key on its
	 * AI settings page). What is used is rounded down to the quarter dollar and
	 * the percentage to the nearest 10 (the allowance moves only at a purchase
	 * or the month's roll), so an hourly usage read re-pushes the
	 * banner only when what it shows has moved.
	 */
	public static function ai_allowance($provision): ?array {
		$account = HostedAiAccount::for_provision($provision->key);
		return $account === null ? null : self::ai_allowance_of($account);
	}

	public static function ai_allowance_of(HostedAiAccount $account): ?array {
		if (!in_array((string)$account->get('hai_state'),
				array(HostedAiAccount::STATE_DONE, HostedAiAccount::STATE_DISABLED), true)) {
			return null;
		}
		$allowance = (int)$account->get('hai_allowance') + (int)$account->get('hai_purchased');
		$spent = min($account->spent_this_month(), $allowance);
		$quarter = 250000;
		$shown_spent = (int)(floor($spent / $quarter) * $quarter);
		$percent = $allowance > 0 ? (int)(round(10 * $spent / $allowance) * 10) : 100;
		$url = trim((string)Globalvars::get_instance()->get_setting('server_manager_hosted_ai_credit_url'));
		if ($url !== '') {
			$url .= (strpos($url, '?') === false ? '?' : '&') . 'ai_site=' . (int)$account->key;
		}
		return array(
			'label'        => 'AI credit this month',
			'used'         => HostedAiCap::dollars($shown_spent),
			'allowance'    => HostedAiCap::dollars($allowance),
			'percent'      => $percent,
			'action_label' => 'Buy more AI credit',
			'action_url'   => $url,
		);
	}

	// ── 3. The storage allowance ──────────────────────────────────────────────

	/**
	 * A shelf over its allowance stops being extended.
	 *
	 * This is the one limit with no provider backstop — no storage provider
	 * caps a prefix — so it is enforced here, and enforced by switching the
	 * node's fleet policy off with the reason recorded. Not by deleting
	 * anything: the customer's existing backups are their backups, and the
	 * answer to "you are using too much" is never "so we removed some".
	 */
	private function enforce_storage_allowance($provision, $trial): int {
		$node = $this->node_of($provision);
		if ($node === null) {
			return 0;
		}
		$allowance_gb = max(1, (int)Globalvars::get_instance()->get_setting(
			'server_manager_hosted_shelf_allowance_gb', true, true));
		$used_gb = NodeBackupShelf::bytes($node) / 1073741824;

		// Resumed when backup storage comes down — retention prunes it every
		// cycle, so a customer who deletes a large upload gets their backups
		// back without asking. Only a pause this put there is lifted.
		$acted = NodeBackupShelf::apply_allowance($node, $allowance_gb * 1073741824);
		if ($acted === 'paused') {
			$trial->set('htr_note', 'Backups paused on ' . gmdate('Y-m-d') . ': backup storage at '
				. self::gb($used_gb) . ' of ' . $allowance_gb . ' GB.');
			$trial->save();
			error_log('HostedTrialWatch: fleet backups paused for ' . $provision->get('cvp_domain')
				. ' — backup storage at ' . self::gb($used_gb) . ' of ' . $allowance_gb . ' GB.');
			return 1;
		}
		if ($acted === 'resumed') {
			$trial->set('htr_note', null);
			$trial->save();
			error_log('HostedTrialWatch: fleet backups resumed for ' . $provision->get('cvp_domain')
				. ' — backup storage back to ' . self::gb($used_gb) . '.');
			return 1;
		}
		return 0;
	}

	/** Did the allowance pause a node's backups, rather than a person? See NodeBackupShelf. */
	public static function paused_for_shelf($node): bool {
		return NodeBackupShelf::paused_for_shelf($node);
	}

	/**
	 * The sentence a customer's banner carries while their backups are paused
	 * for backup storage allowance, or ''.
	 */
	private function storage_pause_notice($provision): string {
		$node = $this->node_of($provision);
		if ($node === null || !self::paused_for_shelf($node)) {
			return '';
		}
		$allowance_gb = max(1, (int)Globalvars::get_instance()->get_setting(
			'server_manager_hosted_shelf_allowance_gb', true, true));
		return 'Offsite backups of this site are paused: it is using its whole '
			. $allowance_gb . ' GB backup allowance. They start again on their own once the '
			. 'backup storage comes back under it, or move to your own storage to lift the limit.';
	}

	// ── 4. The end of a grace period ──────────────────────────────────────────

	/**
	 * The grace ran out. Power the instance off and ask a person to delete it.
	 *
	 * Powering off is the whole of what happens automatically. The instance
	 * keeps billing until somebody deletes it at the provider, and that cost is
	 * the price of the rule — a subscription lapsing must not be able to
	 * destroy a customer's machine without a person looking at it.
	 */
	private function shut_down_if_due($provision, $trial): int {
		if ((string)$trial->get('htr_state') !== HostedTrial::STATE_GRACE) {
			return 0;
		}
		$ends = trim((string)$trial->get('htr_grace_ends_time'));
		if ($ends === '' || strtotime($ends . ' UTC') > time()) {
			return 0;
		}
		if (HostedTrialSignals::clear_if_paid($trial)) {
			error_log('HostedTrialWatch: the grace of ' . $provision->get('cvp_domain')
				. ' ended, but its subscription pays; it is subscribed again and nothing was stopped.');
			return 1;
		}

		if ($provision->is_container()) {
			return $this->hold_container_if_due($provision, $trial);
		}

		$instance_id = trim((string)$provision->get('cvp_instance_id'));
		$gone = false;
		if ($instance_id !== '') {
			try {
				$held = HeldCloudAccounts::provision_token($provision);
				if ($held['token'] === '') {
					throw new Exception($held['reason']);
				}
				$driver = OperatorCloudAccount::driver_for($held['token'], $held['provider']);
				try {
					$driver->shutdownInstance($instance_id);
				} catch (CloudComputeException $e) {
					if ((int)$e->getCode() !== 404) {
						throw $e;
					}
					// Not found: deleted there by hand, or a token that reaches
					// another account. Only the first is a shutdown.
					$doubt = InstanceTransfer::open_for_provision((int)$provision->key) !== null
						? 'It is being handed to its customer\'s account.'
						: self::instance_not_gone($driver, $instance_id, $held['account']);
					if ($doubt !== '') {
						throw new Exception($e->getMessage() . ' ' . $doubt);
					}
					$gone = true;
				}
			} catch (Throwable $e) {
				// The date has passed and the machine is still on. Say so and
				// try again next tick — the deletion task below would be
				// misleading if it went out while the instance still ran.
				$this->errors[] = $provision->get('cvp_domain')
					. ': could not shut the instance down (' . $e->getMessage() . ').';
				return 0;
			}
		}

		$trial->set('htr_state', HostedTrial::STATE_SHUTDOWN);
		$trial->set('htr_shutdown_time', gmdate('Y-m-d H:i:s'));
		if ($gone) {
			$trial->set('htr_shelf_ends_time', self::keep_shelf_wait((string)$trial->get('htr_shelf_ends_time')) ?: null);
		}
		$trial->save();

		// A powered-off machine is not a broken one, and everything that watches
		// nodes has to be told the difference. Left as it was, this node would
		// fail its fleet backup every cycle, hold a pending run forever, and
		// trip a down-alert every few minutes — burying the one thing that IS
		// actionable (the deletion below) under noise about a machine somebody
		// turned off on purpose.
		$node = $this->node_of($provision);
		if ($node !== null) {
			try {
				$node->set('mgn_backup_policy', json_encode(array('enabled' => false)));
				$node->set('mgn_uptime_enabled', false);
				$node->set('mgn_notes', trim((string)$node->get('mgn_notes') . "\n"
					. 'Hosting ended unpaid on ' . gmdate('Y-m-d') . '; '
					. ($gone ? 'the instance was already deleted at the provider.' : 'instance powered off and awaiting deletion at the provider.')
					. ' Backups and uptime checks switched off here.'));
				$node->save();
			} catch (Throwable $e) {
				$this->errors[] = $provision->get('cvp_domain')
					. ': the instance is off but its monitoring could not be quietened (' . $e->getMessage() . ').';
			}
		}

		$kept = NodeBackupShelf::kept_note($provision, trim((string)$trial->get('htr_shelf_ends_time')));
		if ($gone && !NodeBackupShelf::of_site($provision)) {
			$kept = 'No backup of it is stored.';
		}
		// Nothing is owed at the provider for an instance that is not there; the
		// operator still hears, while its backups are kept.
		SignalBus::dispatch($gone ? 'hosted.instance_gone' : 'hosted.deletion_required', array(
			'provision_id'    => (int)$provision->key,
			'domain'          => (string)$provision->get('cvp_domain'),
			'instance_id'     => $instance_id,
			'buyer_email'     => (string)$provision->get('cvp_buyer_email'),
			'shelf_ends_time' => (string)$trial->get('htr_shelf_ends_time'),
			'backups'         => $kept,
		));
		error_log('HostedTrialWatch: ' . $provision->get('cvp_domain')
			. ($gone ? ' was already deleted at the provider when its grace period ended; recorded as shut down.'
				: ' shut down after its grace period; deletion is owed to a person at the provider.'));
		return 1;
	}

	/**
	 * Why "not found" does not prove an instance deleted, or '' when it does.
	 * A token for another account finds none of ours either, so the account is
	 * asked, in the same pass: it answers its list of instances without this
	 * one, and it is the account on record, by the provider's name for it, or,
	 * where the provider names none (a Hetzner project), by another server of
	 * ours it lists when the record has any.
	 */
	public static function instance_not_gone($driver, string $instance_id, ?OperatorCloudAccount $account): string {
		if ($account === null || !($driver instanceof CloudMachineTransfer)) {
			return 'Whether it was deleted cannot be checked with this account.';
		}
		try {
			$listed = array();
			foreach ($driver->listInstances() as $i) {
				$listed[(string)$i['id']] = true;
			}
			if (isset($listed[$instance_id])) {
				return 'The account still lists it.';
			}
			if ($driver instanceof CloudAccountIdentity) {
				$name = trim($driver->accountName());
				$ours = trim((string)$account->get('oca_account_name'));
				return ($name !== '' && $name === $ours) ? ''
					: 'The token answers for ' . ($name !== '' ? $name : 'an account with no name') . ', and the account on record is '
						. ($ours !== '' ? $ours : 'not named') . ': check it on the Hosting tab of Provisioning Setup.';
			}
		} catch (CloudComputeException $e) {
			return 'Its account could not be asked whether it was deleted (' . $e->getMessage() . ').';
		}
		$others = 0;
		foreach (new MultiCustomerCloudProvision(array('cvp_oca_operator_cloud_account_id' => (int)$account->key, 'deleted' => false)) as $p) {
			$id = trim((string)$p->get('cvp_instance_id'));
			if ($id === '' || $id === $instance_id) {
				continue;
			}
			if (isset($listed[$id])) {
				return '';
			}
			$others++;
		}
		return $others === 0 ? '' : 'The token lists none of the servers on record in this account: check it on the Hosting tab of Provisioning Setup.';
	}

	/**
	 * When the backups of an instance found deleted go: the day on record, and
	 * never sooner than the days that normally lie between a shutdown and the
	 * prune. A deletion noticed late would otherwise be followed by the prune
	 * on the next pass. '' when no day is on record.
	 */
	public static function keep_shelf_wait(string $shelf_ends): string {
		$shelf_ends = trim($shelf_ends);
		if ($shelf_ends === '') {
			return '';
		}
		$wait = max(0, HostedTrialSignals::shelf_days() - HostedTrialSignals::grace_days());
		$earliest = gmdate('Y-m-d H:i:s', time() + $wait * 86400);
		return strtotime($shelf_ends . ' UTC') < strtotime($earliest . ' UTC') ? $earliest : $shelf_ends;
	}

	/**
	 * The grace ran out for a site in a container: its host's agent stops the
	 * container and keeps it stopped. The host and its other sites are not
	 * touched, and nothing is deleted.
	 *
	 * Recorded as shut down only once the host says the container is stopped
	 * and held: its answer's `done`, not the job's status, because the host's
	 * script ends cleanly when the stop did not finish. Until then the site may
	 * still be serving, so the trial stays in grace and nothing downstream (the
	 * backup prune) treats it as ended. A hold that failed, was cancelled, was
	 * lost or did not take is asked for again, once an hour
	 * (HOLD_RETRY_SECONDS): a host that keeps refusing (the container removed
	 * by hand, or being replaced) is said on every tick but not sent a job on
	 * every tick. Once held, a person is told it still takes a place on the host.
	 *
	 * Only a hold asked for since this grace began counts: a site brought back
	 * after an earlier one runs again, whatever that finished job says.
	 */
	private function hold_container_if_due($provision, $trial): int {
		$node = $this->node_of($provision);
		$name = $node ? trim((string)$node->get('mgn_container_name')) : '';
		if ($node === null || $name === '') {
			$this->errors[] = $provision->get('cvp_domain')
				. ': the grace has ended but the site has no container on record to stop.';
			return 0;
		}
		try {
			$host_node = JobCommandBuilder::decommission_host_node_for($node);
		} catch (Throwable $e) {
			$this->errors[] = $provision->get('cvp_domain') . ': cannot find its host\'s agent (' . $e->getMessage() . ').';
			return 0;
		}

		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT mjb_management_job_id, mjb_status, mjb_error_message,
				EXTRACT(EPOCH FROM (now() - COALESCE(mjb_completed_time, mjb_create_time)))::int AS age
			FROM mjb_management_jobs
			WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = 'hold_container' AND mjb_delete_time IS NULL
			  AND mjb_parameters->>'provision_id' = ? AND mjb_parameters->>'grace_end' = '1'
			  AND mjb_create_time >= COALESCE(?::timestamp, '-infinity')
			ORDER BY mjb_management_job_id DESC LIMIT 1");
		$q->execute(array((int)$host_node->key, (string)(int)$provision->key,
			trim((string)$trial->get('htr_payment_failed_time')) ?: null));
		$last = $q->fetch(PDO::FETCH_ASSOC);
		$status = $last ? (string)$last['mjb_status'] : '';

		if (in_array($status, array('pending', 'queued', 'running'), true)) {
			return 0;   // asked; the host has not answered yet
		}
		$held = false;
		if ($status === 'completed') {
			$job = new ManagementJob((int)$last['mjb_management_job_id'], TRUE);
			if (!$job->get('mjb_result')) {
				JobResultProcessor::process($job);
				$job->load();
			}
			$result = $job->get('mjb_result');
			$result = is_string($result) ? json_decode($result, true) : $result;
			$held = is_array($result) && ($result['action'] ?? '') === 'stop' && ($result['done'] ?? false) === true;
		}
		if (!$held) {
			if ($status !== '') {
				$this->errors[] = $provision->get('cvp_domain') . ': its host did not hold the container (job #'
					. (int)$last['mjb_management_job_id'] . ': '
					. ($status === 'completed' ? 'it answered, but the container is not stopped and held'
						: $status . (trim((string)$last['mjb_error_message']) !== '' ? ': ' . trim((string)$last['mjb_error_message']) : ''))
					. '); asked again once an hour.';
				if ((int)$last['age'] < self::HOLD_RETRY_SECONDS) {
					return 0;
				}
			}
			try {
				$built = JobCommandBuilder::build_hold_container($host_node, $name, 'stop');
				ManagementJob::createFromBuild($host_node->key, 'hold_container', $built, array(
					'reason'       => 'Hosting ended unpaid on ' . gmdate('Y-m-d') . '.',
					'provision_id' => (int)$provision->key,
					'grace_end'    => '1',
				), null);
			} catch (Throwable $e) {
				$this->errors[] = $provision->get('cvp_domain')
					. ': could not ask its host to stop the container (' . $e->getMessage() . ').';
			}
			return 0;
		}

		$trial->set('htr_state', HostedTrial::STATE_SHUTDOWN);
		$trial->set('htr_shutdown_time', gmdate('Y-m-d H:i:s'));
		$trial->save();

		try {
			$node->set('mgn_backup_policy', json_encode(array('enabled' => false)));
			$node->set('mgn_uptime_enabled', false);
			$node->set('mgn_notes', trim((string)$node->get('mgn_notes') . "\n"
				. 'Hosting ended unpaid on ' . gmdate('Y-m-d') . '; container stopped and held on its host. '
				. 'Backups and uptime checks switched off here.'));
			$node->save();
		} catch (Throwable $e) {
			$this->errors[] = $provision->get('cvp_domain')
				. ': the container is held but its monitoring could not be quietened (' . $e->getMessage() . ').';
		}
		$host = new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE);
		SignalBus::dispatch('hosted.container_held', array(
			'provision_id'    => (int)$provision->key,
			'domain'          => (string)$provision->get('cvp_domain'),
			'host'            => (string)($host->key ? $host->get('mgh_name') : ''),
			'container'       => $name,
			'buyer_email'     => (string)$provision->get('cvp_buyer_email'),
			'shelf_ends_time' => (string)$trial->get('htr_shelf_ends_time'),
			'backups'         => NodeBackupShelf::kept_note($provision, trim((string)$trial->get('htr_shelf_ends_time'))),
		));
		error_log('HostedTrialWatch: ' . $provision->get('cvp_domain')
			. ' container held after its grace period.');
		return 1;
	}

	// ── 5. Backup storage, afterwards ──────────────────────────────────────────────

	/**
	 * Prune a shut-down customer's backup storage once the keep-period is up.
	 *
	 * Between the shutdown and this, a returning customer is recoverable: a
	 * fresh install plus restore-over-agent, which needs THEIR recovery key.
	 * After it they are not, which is why the date is on their banner from the
	 * day the payment failed rather than announced when it arrives.
	 */
	private function prune_shelf_if_due($provision, $trial): int {
		$ends = trim((string)$trial->get('htr_shelf_ends_time'));
		if ($ends === '' || strtotime($ends . ' UTC') > time()) {
			return 0;
		}
		$node = $this->node_of($provision);
		if ($node === null) {
			return 0;
		}
		if (HostedTrialSignals::clear_if_paid($trial)) {
			// Shut down, yet paid for: a person brings it back or ends the
			// subscription, and its backups are what it comes back from.
			$this->errors[] = $provision->get('cvp_domain') . ': shut down, but its subscription pays. Its backups were due '
				. 'to be pruned and are kept until a person brings the site back, or refunds the payment and cancels the subscription.';
			return 0;
		}
		// Everything this operator took of the site, in each of its storage
		// spaces: kept under this operator's promise, and now due to go.
		try {
			$deleted = NodeBackupShelf::prune($node);
		} catch (RuntimeException $e) {
			$this->errors[] = $provision->get('cvp_domain') . ': backup storage could not be emptied (' . $e->getMessage() . ').';
			return 0;
		}
		// No storage space at all: the site was never backed up here (no
		// recovery key, or held before its first backup), so nothing is kept
		// and the keep-period ends with nothing to empty. Its backups were
		// switched off at the shutdown, so no space can appear later.
		$deleted = $deleted ?? 0;
		$trial->set('htr_shelf_ends_time', null);
		$trial->set('htr_note', 'Backup storage was pruned on ' . gmdate('Y-m-d') . '.');
		// A Starter site still holds its place on its host. With its backups
		// gone nothing of it is wanted, and a person removes it from its node
		// page; the platform never removes a customer's site on its own.
		$held = $provision->is_container();
		if ($held) {
			$trial->set('htr_remove_ready_time', gmdate('Y-m-d H:i:s'));
		}
		$trial->save();
		error_log('HostedTrialWatch: pruned ' . $deleted . ' object(s) from backup storage of '
			. $provision->get('cvp_domain') . ' after its keep-period ended.');
		if ($held) {
			$host = new ManagedHost((int)$node->get('mgn_mgh_managed_host_id'), TRUE);
			SignalBus::dispatch('hosted.removal_ready', array(
				'provision_id' => (int)$provision->key,
				'node_id'      => (int)$node->key,
				'domain'       => (string)$provision->get('cvp_domain'),
				'host'         => (string)($host->key ? $host->get('mgh_name') : ''),
				'container'    => (string)$node->get('mgn_container_name'),
				'host_accepts_date' => JobCommandBuilder::held_removal_accepted_date($trial),
			));
		}
		return 1;
	}

	// ── 6. The account's transfer pool ────────────────────────────────────────

	/**
	 * ONE alert, for the operator, when the ACCOUNT's outbound transfer is
	 * nearly spent.
	 *
	 * Account-wide because that is how it is billed: instances draw on one pool
	 * and overage is charged against the pool, so a per-customer figure would be
	 * a number with no bill behind it and an alarm per site would be the same
	 * fact said forty times. Once per billing period, because that is how often
	 * the fact changes in a way anyone can act on.
	 */
	private function watch_transfer_pool(): int {
		$settings = Globalvars::get_instance();
		$last = trim((string)$settings->get_setting('server_manager_hosted_transfer_alerted_time', false, true));
		if ($last !== '' && gmdate('Y-m', strtotime($last . ' UTC')) === gmdate('Y-m')) {
			return 0;   // already said, this period
		}
		// The default account: where hosted orders go, so whose pool they draw on.
		$account = OperatorCloudAccount::default_account();
		if ($account === null || !$account->usable()) {
			return 0;
		}
		$transfer = $account->driver()->getTransfer();
		$quota = (float)($transfer['quota_gb'] ?? 0);
		$used  = (float)($transfer['used_gb'] ?? 0);
		if ($quota <= 0) {
			return 0;
		}
		$percent = (int)round(100 * $used / $quota);
		if ($percent < self::TRANSFER_WARN_PERCENT) {
			return 0;
		}
		SignalBus::dispatch('hosted.transfer_pool_high', array(
			'used_gb'  => round($used, 1),
			'quota_gb' => round($quota, 1),
			'percent'  => $percent,
		));
		Setting::put('server_manager_hosted_transfer_alerted_time', gmdate('Y-m-d H:i:s'));
		return 1;
	}

	// ── Shared ────────────────────────────────────────────────────────────────

	/** The provision's node, or null. */
	private function node_of($provision) {
		$id = (int)$provision->get('cvp_mgn_managed_node_id');
		if (!$id) { return null; }
		$node = new ManagedNode($id, TRUE);
		return ($node->key && !$node->get('mgn_delete_time')) ? $node : null;
	}

	/** The site's disk figure: its data pool's from the last host report, else the node's from its last status check, or null. */
	public static function disk_percent($node) {
		// A server whose site lives on a data pool (a whole-disk data root)
		// keeps the site's files and database there. The root filesystem holds
		// the pool's reserved image as well, so its figure reads nearly full on
		// a new site; the pool's is the one the buyer's site fills.
		$report = json_decode((string)$node->get('mgn_last_host_report'), true);
		$pool = is_array($report) ? ($report['disk_pool'] ?? null) : null;
		if (is_array($pool) && is_numeric($pool['total_bytes'] ?? null) && (float)$pool['total_bytes'] > 0
				&& is_numeric($pool['used_bytes'] ?? null)) {
			return (int)round(100 * (float)$pool['used_bytes'] / (float)$pool['total_bytes']);
		}
		$status = json_decode((string)$node->get('mgn_last_status_data'), true);
		if (!is_array($status)) {
			return null;
		}
		foreach (array('disk_usage_percent', 'disk_percent') as $key) {
			if (isset($status[$key]) && is_numeric($status[$key])) {
				return (int)round((float)$status[$key]);
			}
		}
		return null;
	}

	/** A gigabyte figure, said the way a person would. */
	private static function gb(float $gb): string {
		if ($gb < 0.1) {
			return round($gb * 1024) . ' MB';
		}
		return round($gb, 1) . ' GB';
	}
}
