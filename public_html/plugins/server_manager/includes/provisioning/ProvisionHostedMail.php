<?php
/**
 * ProvisionHostedMail — outbound mail for a site this operator hosts.
 *
 * A hosted customer never opens an email-provider account. Their site sends
 * through the operator's SMTP2GO account, inside a SUBACCOUNT of their own,
 * with an SMTP user minted for them and nothing else standing. This leg is how
 * that gets built, one step per tick, each step stamped on the provision so a
 * crash resumes rather than repeats (specs/hosted_trial_provisioning.md §4.3).
 *
 * The order, and why:
 *
 *   pending             create the subaccount and set its monthly limit. The
 *                       cap is the PROVIDER's — it counts month-to-date sends
 *                       and refuses past the limit — because a cap written on
 *                       the customer's own box is advisory: they are permission
 *                       10 there and can edit it.
 *   subaccount_created  register the sending domain inside that subaccount and
 *                       keep the DNS records it asks for. They are kept on the
 *                       row, not just published, because where this plane does
 *                       NOT hold the zone they are what somebody has to publish
 *                       by hand, and a leg that forgot them would leave a
 *                       customer with no way to finish.
 *   domain_added        publish those records, where we hold the zone. Where we
 *                       do not, say so on the row and move on: waiting for
 *                       something nobody here can do is not a state, it is a
 *                       stall.
 *   records_published   ask the provider to verify. A wait, not a failure — DNS
 *                       takes minutes to be visible. Where we never published,
 *                       this passes through with the note standing.
 *   domain_verified     mint the SMTP user. This is the only credential that
 *                       reaches the customer's machine, it lives inside their
 *                       own subaccount, and it can be removed on its own.
 *   smtp_user_created   push the site's mail settings over the agent channel
 *                       (hosted_mail_settings). The password travels in the job,
 *                       is blanked when the node answers, and never appears in
 *                       job output.
 *   done                nothing further. The banners and the trial clock are
 *                       HostedTrialWatch's.
 *
 * NOTHING HERE EVER PUTS THE MASTER KEY ON A BOX. Every provider call is made
 * from this machine with the master key and carries subaccount_id; what crosses
 * to the customer is one username and one password, cut to their slice.
 *
 * A failure in this leg leaves a WORKING SITE. The site is already up by the
 * time this runs; mail is a step of setup, and an operator alert plus an honest
 * amber state on the wizard is the right answer to a provider outage — not a
 * failed provision.
 *
 * @version 1.20 - the alert emails are plain text whatever a name or a provider answer holds (EmailSender::sendText())
 * @version 1.19 - no mail settings are pushed to a server a site copy keeps quiet
 * @version 1.18 - a finished hosted site whose sending domain is unverified is asked about every hour until it verifies
 *                 (cvp_mail_verified_time, cvp_mail_probed_time), and keeps its note meanwhile: the provider refuses
 *                 every message from an unverified domain, so the buyer's records are what lets the site send
 * @version 1.17 - the wait for the provider to verify counts from cvp_mail_records_time: counted from the row's
 *                 last save, other work saving the row restarted it, and a domain whose records were never
 *                 published held the site's mail at records_published for good (dev w41, 2026-12-18)
 * @version 1.16 - the subaccount name carries the provision number: the provider keeps a closed one's name for good,
 *                 so a second site on a domain hosted before was refused its subaccount (dev w41, 2026-12-15)
 * @version 1.15 - the test-site mail trap stays with sites in our own test account (TestSiteDiscard::ours)
 * @version 1.14 - push_attempts() counts from the last Retry email setup, so a retry gets a fresh allowance (hosting_after_purchase B19)
 * @version 1.13 - the failure alert names Retry email setup on the node page (hosting_after_purchase E2)
 * @version 1.12 - a site on its buyer's own Linode paid with the email and backups bundle is set up too (own_linode_we_install W5)
 * @version 1.11 - dmarc_record(): a monitoring DMARC record for a hosted site's domain, published for a name we
 *                registered when it has none (hosting_paid_launch B4)
 * @version 1.10 - registrar_dns_driver() is public, shared with the site inbound records leg
 * @version 1.9 - the push allowance counts only attempts since the site last took one (B12)
 * @version 1.8 - the mail push carries the DKIM key name from the provider's records (dkim_key_name, B7)
 * @version 1.7 - a test site's mail goes to its plane's trap (server_manager_test_site_mail_trap), sent with
 *   its credential and confirmed by the site before the leg is done
 * @version 1.6 - the subaccount gets its own webhook (Smtp2GoLeg::ensureWebhook)
 * @version 1.5 - the sending domain is the site's own domain (Smtp2GoLeg 1.4, B165)
 * @version 1.4 - the subaccount is created at the allowance, with no buyer email (B160)
 * @version 1.3 - the provider acts are Smtp2GoLeg's, shared with the services tenant enrol
 * @version 1.2 - a test purchase's subaccount label and SMTP username start with test_
 * @version 1.1 - server_manager_smtp2go_sandbox_users: a rehearsal plane mints every customer SMTP user
 *                in the provider's sandbox status, so nothing it builds can email anyone
 * @version 1.0
 */

class ProvisionHostedMail {

	/** The states this leg advances, in order. 'done' and 'failed' are terminal. */
	const WORKING_STATES = array(
		'pending', 'subaccount_created', 'domain_added', 'records_published',
		'domain_verified', 'smtp_user_created',
	);

	/**
	 * How long the leg waits for the provider to verify a domain whose records
	 * this plane published before it moves on regardless.
	 *
	 * Moving on is right: the SMTP user and the site's settings do not depend on
	 * verification, so the site sends the moment the provider verifies, with no
	 * further step. Until then the provider refuses every message it sends.
	 */
	const VERIFY_PATIENCE_HOURS = 6;

	/** How often a finished site whose sending domain is unverified is asked about. */
	const VERIFY_PROBE_SECONDS = 3600;

	/** The note a site keeps while its sending domain is unverified. */
	const UNVERIFIED_NOTE = 'The provider has not verified this sending domain yet, so it refuses every message '
		. 'this site sends until the domain\'s records are in place. Setup continued, so the site sends as soon as '
		. 'the domain verifies; it is asked about every hour.';

	/** The job type carrying a site's mail credentials to it. */
	const JOB_TYPE = 'hosted_mail_settings';

	/** @var array Human-readable problems for the run summary. */
	private $errors = array();

	/** @var Smtp2GoClient|null Resolved once per tick. */
	private $client = null;

	public function run(array $config): array {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/registered_domains_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/Smtp2GoClient.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		require_once(PathHelper::getIncludePath('includes/dns/DnsReconciler.php'));
		require_once(PathHelper::getIncludePath('includes/dns/DnsDriverRegistry.php'));
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

		// Our hosted sites, and a site on its buyer's own Linode paid with the
		// email and backups bundle (specs/own_linode_we_install.md W5): its mail
		// is built the same way, then carried on as a Services row.
		$rows = array();
		$unverified = array();
		foreach (array(
			array('hosting_mode' => 'operator'),
			array('hosting_mode' => 'customer', 'has_services_order' => true),
		) as $options) {
			foreach (new MultiCustomerCloudProvision($options + array('mail_states' => self::WORKING_STATES,
					'deleted' => false)) as $provision) {
				$rows[] = $provision;
			}
		}
		// A hosted site that finished before the provider verified its domain:
		// asked about again every hour, never every tick. A site on its buyer's
		// own Linode is carried on as a Services row, whose watch asks instead
		// (ServiceTenantWatch).
		foreach (new MultiCustomerCloudProvision(array('hosting_mode' => 'operator', 'mail_states' => array('done'),
				'mail_unverified' => true, 'deleted' => false)) as $provision) {
			$probed = trim((string)$provision->get('cvp_mail_probed_time'));
			if ($probed === '' || strtotime($probed . ' UTC') <= time() - self::VERIFY_PROBE_SECONDS) {
				$unverified[] = $provision;
			}
		}
		if (count($rows) === 0 && count($unverified) === 0) {
			return array('status' => 'skipped', 'message' => 'No hosted mail to set up.');
		}

		$this->client = Smtp2GoClient::fromSettings();
		if ($this->client === null) {
			// Not a failure of any one provision: nobody has configured the
			// account yet, and every hosted site is waiting on the same thing.
			return array('status' => 'error', 'message' => count($rows)
				. ' hosted site(s) are waiting for outbound mail, and no SMTP2GO master key is '
				. 'configured. Set it on the Provisioning Setup page.');
		}

		$advanced = 0;
		foreach ($rows as $provision) {
			try {
				$advanced += $this->advance($provision);
			} catch (Smtp2GoException $e) {
				$this->note_transient($provision, $e->getMessage());
			} catch (Throwable $e) {
				$this->note_transient($provision, $e->getMessage());
				error_log('ProvisionHostedMail: ' . $provision->get('cvp_domain') . ': ' . $e->getMessage());
			}
		}

		$now_verified = 0;
		foreach ($unverified as $provision) {
			try {
				$now_verified += $this->probe_verification($provision);
			} catch (Throwable $e) {
				$this->note_transient($provision, $e->getMessage());
			}
		}

		$message = 'Hosted mail: ' . $advanced . ' step(s) taken across ' . count($rows) . ' site(s).';
		if ($unverified) {
			$message .= ' ' . $now_verified . ' of ' . count($unverified) . ' unverified sending domain(s) now verified.';
		}
		if ($this->errors) {
			$message .= ' ' . count($this->errors) . ' problem(s): ' . implode('; ', array_slice($this->errors, 0, 3));
			if (count($this->errors) > 3) { $message .= ' …'; }
			return array('status' => 'error', 'message' => $message);
		}
		return array('status' => 'success', 'message' => $message);
	}

	/** One step for one provision. Returns 1 when the row moved. */
	private function advance($provision): int {
		// The site has to exist before its mail can be set up: the settings push
		// travels to the node's own agent, and the sending identity is the
		// domain the site answers on.
		if ((string)$provision->get('cvp_status') !== 'done') {
			return 0;
		}

		switch ((string)$provision->get('cvp_mail_state')) {
			case 'pending':            return $this->create_subaccount($provision);
			case 'subaccount_created': return $this->add_domain($provision);
			case 'domain_added':       return $this->publish_records($provision);
			case 'records_published':  return $this->verify_domain($provision);
			case 'domain_verified':    return $this->create_smtp_user($provision);
			case 'smtp_user_created':  return $this->push_settings($provision);
		}
		return 0;
	}

	// ── Step 1: the subaccount ────────────────────────────────────────────────

	private function create_subaccount($provision): int {
		$domain = strtolower(trim((string)$provision->get('cvp_domain')));
		$id = trim((string)$provision->get('cvp_smtp2go_subaccount_id'));
		if ($id === '') {
			// Created before the id is stamped, and the row is saved
			// immediately: a crash between the two would otherwise leave an
			// orphan subaccount at the provider that this plane never names
			// again. It is one call, so a duplicate is recoverable by hand; a
			// forgotten one is not.
			// The provision's number makes the name unique: the provider keeps a
			// closed subaccount's name for good, so a second site on a domain
			// we hosted before (a returning buyer, a rebuild) would otherwise
			// be refused its subaccount and never send.
			$id = Smtp2GoLeg::createSubaccount($this->client,
				$provision->external_name_prefix() . 'Joinery hosted — ' . $domain . ' #' . (int)$provision->key,
				self::send_allowance());
			$provision->set('cvp_smtp2go_subaccount_id', $id);
			$provision->save();
		}
		Smtp2GoLeg::setLimit($this->client, $id, self::send_allowance());
		// The subaccount reports its sends here, which moves the site's sent
		// count. A gap is noted for the operator, never a stop: the site's mail
		// works without it.
		try {
			$gap = Smtp2GoLeg::ensureWebhook($this->client, $id);
		} catch (Smtp2GoException $e) {
			$gap = 'The mail provider refused the webhook: ' . $e->getMessage();
		}
		if ($gap !== '') {
			$this->errors[] = $domain . ': ' . $gap;
		}
		$provision->set('cvp_mail_state', 'subaccount_created');
		$provision->set('cvp_mail_error', null);
		$provision->save();
		return 1;
	}

	// ── Step 2: the sending domain ────────────────────────────────────────────

	/** The sending identity: the site's own domain (Smtp2GoLeg::sendingDomain). */
	public static function sending_domain(string $domain): string {
		return Smtp2GoLeg::sendingDomain($domain);
	}

	private function add_domain($provision): int {
		$sender = self::sending_domain((string)$provision->get('cvp_domain'));
		try {
			$result = Smtp2GoLeg::addSenderDomain($this->client,
				(string)$provision->get('cvp_smtp2go_subaccount_id'), $sender);
		} catch (Smtp2GoLegException $e) {
			// Zero records from the provider: the leg stops the line here
			// rather than marching on to a domain that never verifies.
			$this->fail_leg($provision, $e->getMessage());
			return 1;
		}

		$provision->set('cvp_smtp2go_domain_id', $result['id']);
		$provision->set('cvp_mail_records', json_encode($result['records']));
		$provision->set('cvp_mail_state', 'domain_added');
		$provision->set('cvp_mail_error', null);
		$provision->save();
		return 1;
	}

	// ── Step 3: publish what the provider asked for ───────────────────────────

	private function publish_records($provision): int {
		$records = self::records_of($provision);
		$domain  = strtolower(trim((string)$provision->get('cvp_domain')));

		if (!$records) {
			// Unreachable in practice — add_domain fails the leg on zero records
			// — but a row hand-edited back to this state must not be read as
			// "nothing to do" and marched on to a domain that will never verify.
			$this->fail_leg($provision,
				'This provision has no mail records to publish, so its sending domain cannot verify.');
			return 1;
		}

		$row = $this->registered_domain($domain);
		if ($row === null) {
			// The buyer brought their own domain, so this plane holds no
			// credential for its zone and never will. Say what has to be
			// published and by whom, and carry on — the site can still send.
			$provision->set('cvp_mail_error',
				'This domain is not registered through us, so its mail records have to be published in '
				. 'whoever holds the zone. Until they are, the mail provider refuses every message this '
				. 'site sends. The records are on this provision.');
			$provision->set('cvp_mail_state', 'records_published');
			$provision->set('cvp_mail_records_time', gmdate('Y-m-d H:i:s'));
			$provision->save();
			return 1;
		}

		$plan = new DnsRecordPlan($domain, 'server_manager');
		foreach ($records as $record) {
			$plan->addRecord($record['type'], $record['name'], $record['value'], null,
				$record['priority'] ?? null, (string)($record['note'] ?? ''));
		}

		$driver = $this->dns_driver();
		if ($driver === null) {
			$this->note_transient($provision,
				'No DNS driver for the configured registrar; the sending domain\'s records were not published.');
			return 0;
		}
		try {
			$results = (new DnsReconciler())->apply($driver, $domain, $plan,
				array(), DnsReconciler::APPLY_ADDITIVE);
		} catch (Throwable $e) {
			$this->note_transient($provision, 'Publishing the sending domain\'s records: ' . $e->getMessage());
			return 0;
		}
		$failed = array();
		foreach ($results as $result) {
			if (empty($result['ok'])) {
				$failed[] = trim((string)($result['reason'] ?? 'unknown reason'));
			}
		}
		if ($failed) {
			$this->note_transient($provision,
				'Publishing the sending domain\'s records: ' . implode('; ', $failed));
			return 0;
		}

		$provision->set('cvp_mail_state', 'records_published');
		$provision->set('cvp_mail_records_time', gmdate('Y-m-d H:i:s'));
		$provision->set('cvp_mail_error', null);
		$provision->save();
		self::publish_dmarc($driver, $domain);
		return 1;
	}

	/**
	 * Add the monitoring DMARC record to a zone we hold, where the domain has
	 * none. Its own plan, after the mail records are in: the provider never
	 * asked for it, so it can never fail or hold up the mail leg, and a
	 * refusal is only logged. Additive, so a DMARC record already in the zone
	 * (another value, or one the public lookup missed) is left alone, never
	 * doubled: two would make receivers ignore both. Returns whether it is in
	 * place or was added.
	 */
	public static function publish_dmarc($driver, string $domain): bool {
		if (self::has_dmarc($domain)) {
			return true;
		}
		$dmarc = self::dmarc_record($domain);
		$plan = new DnsRecordPlan($domain, 'server_manager');
		$plan->addRecord($dmarc['type'], $dmarc['name'], $dmarc['value'], null, null, $dmarc['note']);
		try {
			foreach ((new DnsReconciler())->apply($driver, $domain, $plan, array(), DnsReconciler::APPLY_ADDITIVE) as $result) {
				if (empty($result['ok'])) {
					error_log('ProvisionHostedMail: DMARC record for ' . $domain . ' not added: ' . trim((string)($result['reason'] ?? 'unknown reason')));
					return false;
				}
			}
		} catch (Throwable $e) {
			error_log('ProvisionHostedMail: DMARC record for ' . $domain . ' not added: ' . $e->getMessage());
			return false;
		}
		return true;
	}

	// ── Step 4: let the provider check them ───────────────────────────────────

	private function verify_domain($provision): int {
		$sender = self::sending_domain((string)$provision->get('cvp_domain'));
		$verified = $this->client->verifyDomain(
			(string)$provision->get('cvp_smtp2go_subaccount_id'), $sender);

		if ($verified) {
			$provision->set('cvp_mail_state', 'domain_verified');
			$provision->set('cvp_mail_verified_time', gmdate('Y-m-d H:i:s'));
			$provision->set('cvp_mail_error', null);
			$provision->save();
			return 1;
		}

		// Not yet. Wait a while — records take minutes to be visible — but not
		// forever: the SMTP user and the site's settings do not depend on this,
		// so finishing setup lets the site send the moment the provider
		// verifies, with no step left. probe_verification() keeps asking.
		// The wait counts from when the records were published, never from the
		// row's last save: other work saves the row, and each save would start
		// the wait again. A row that reached this step before the time was kept
		// counts from its creation.
		$since = strtotime((string)($provision->get('cvp_mail_records_time')
			?: $provision->get('cvp_create_time')) . ' UTC');
		if ($since !== false && (time() - $since) > self::VERIFY_PATIENCE_HOURS * 3600) {
			$provision->set('cvp_mail_state', 'domain_verified');
			$provision->set('cvp_mail_error', self::UNVERIFIED_NOTE);
			$provision->save();
			$this->errors[] = $provision->get('cvp_domain')
				. ': the sending domain is still unverified; setup continued without it.';
			return 1;
		}
		return 0;
	}

	// ── Step 5: the one credential that reaches the box ───────────────────────

	private function create_smtp_user($provision): int {
		// ASKED BEFORE ANYTHING IS MINTED. A node that cannot take the mail
		// settings cannot be handed the credential, and minting one anyway would create
		// an SMTP user per tick inside the customer's subaccount for as long as
		// its agent stayed old. The wait is transient by nature — an agent
		// update fixes it — so this notes and returns rather than failing.
		if (!$this->node_can_take_settings($provision)) {
			return 0;
		}
		$user = Smtp2GoLeg::mintSmtpUser($this->client, (string)$provision->get('cvp_smtp2go_subaccount_id'),
			(string)$provision->get('cvp_slug'), $provision->external_name_prefix());

		// The username is recorded so the credential can be revoked by name;
		// the password is NOT stored. It exists for exactly as long as it takes
		// to push it to the box, and a replacement is one call away — which is
		// a better property than a copy of it sitting in this database.
		$provision->set('cvp_smtp2go_user_id', $user['username'] !== '' ? $user['username'] : $user['id']);
		$provision->set('cvp_mail_state', 'smtp_user_created');
		$provision->save();

		return $this->dispatch_settings($provision, $user['username'], $user['password']) ? 1 : 0;
	}

	// ── Step 6: tell the site how to send ─────────────────────────────────────

	/**
	 * How many times the credential is re-minted before this leg gives up.
	 *
	 * A retry HAS to mint: the password was never stored, so there is nothing
	 * to re-send. That makes an unbounded retry a machine that creates one SMTP
	 * user every fifteen minutes, forever, inside the customer's subaccount —
	 * and the causes that would drive it are all permanent ones, not blips: an
	 * agent too old for the primitive, a site release without the pushable
	 * flags, a deleted node. Three attempts distinguish a transient failure
	 * from a broken configuration; past that a person is what is needed.
	 */
	const MAX_PUSH_ATTEMPTS = 3;

	/**
	 * smtp_user_created is where the row sits while the push travels. Each
	 * outcome is read from the job, not from a stamp: queued or running is a
	 * wait, completed is done, failed mints a fresh credential and pushes again
	 * — up to MAX_PUSH_ATTEMPTS, after which the leg FAILS and says so rather
	 * than minting for ever.
	 */
	private function push_settings($provision): int {
		$node = $this->node_of($provision);
		if ($node === null) {
			$this->fail_leg($provision, 'This provision has no node to push mail settings to.');
			return 1;
		}
		$job = ManagementJob::latestForNode($node->key, self::JOB_TYPE);
		if ($job && in_array((string)$job->get('mjb_status'), array('queued', 'pending', 'running'), true)) {
			return 0;
		}
		if ($job && (string)$job->get('mjb_status') === 'completed') {
			if (self::trap_of_job($job) !== '' && strpos(self::output_of_job($job), 'test_trap=on') === false) {
				// The site took a credential and did not say its mail is
				// trapped: a rehearsal that may now email the people it names.
				$this->fail_leg($provision, 'The site took its mail settings but did not confirm that its mail goes to '
					. self::trap_of_job($job) . ' (job #' . $job->key . '). Check Email test mode on the site '
					. 'before anything there sends mail.');
				return 1;
			}
			$provision->set('cvp_mail_state', 'done');
			// An unverified domain keeps its note: the site cannot send until it verifies.
			$provision->set('cvp_mail_error',
				trim((string)$provision->get('cvp_mail_verified_time')) === '' ? self::UNVERIFIED_NOTE : null);
			$provision->save();
			error_log('ProvisionHostedMail: outbound mail configured for ' . $provision->get('cvp_domain'));
			return 1;
		}

		if (!$this->node_can_take_settings($provision)) {
			return 0;
		}

		$attempts = $this->push_attempts($node, $provision);
		if ($attempts >= self::MAX_PUSH_ATTEMPTS) {
			$this->fail_leg($provision, 'The site would not take its mail settings after '
				. $attempts . ' attempts' . ($job ? ' (job #' . $job->key . ': '
					. trim((string)$job->get('mjb_error_message')) . ')' : '')
				. '. Its agent may predate the hosted_mail_settings primitive, or its release may not '
				. 'carry the node-side script that owns those setting names. The subaccount and '
				. 'sending domain are set up; only the handover to the box is outstanding.');
			return 1;
		}

		// Mint afresh: the previous password was never kept, so there is nothing
		// to re-send. A spare SMTP user inside the customer's own subaccount is
		// a cost worth paying for a site that can send — bounded by the attempt
		// count above so it stays a cost and not a leak.
		$user = Smtp2GoLeg::mintSmtpUser($this->client, (string)$provision->get('cvp_smtp2go_subaccount_id'),
			(string)$provision->get('cvp_slug'), $provision->external_name_prefix());
		$provision->set('cvp_smtp2go_user_id', $user['username'] !== '' ? $user['username'] : $user['id']);
		$provision->save();
		return $this->dispatch_settings($provision, $user['username'], $user['password']) ? 1 : 0;
	}

	/**
	 * Does this plane mint its customers' SMTP users in the provider's sandbox
	 * status (accepted, counted, never delivered)? On for a rehearsal plane, so
	 * a site built to prove the pipeline can email nobody; off for real.
	 */
	public static function sandbox_users(): bool {
		return Smtp2GoLeg::sandboxUsers();
	}

	/**
	 * Can this node be handed settings at all?
	 *
	 * The question is asked before a credential is minted rather than after,
	 * because the answer is stable — an agent below 1.20.0 does not start
	 * offering the primitive between two ticks — and every tick that asked it
	 * the other way round would leave a spent SMTP user behind.
	 */
	private function node_can_take_settings($provision): bool {
		$node = $this->node_of($provision);
		if ($node === null) {
			$this->note_transient($provision, 'This provision has no node to push mail settings to.');
			return false;
		}
		// A server a site copy keeps quiet refuses them: nothing is minted, and
		// no attempt counted, until it runs again.
		if ($node->quiet_in_site_copy()) {
			return false;
		}
		if (!JobCommandBuilder::has_primitive($node, self::JOB_TYPE)) {
			$this->note_transient($provision,
				'This site\'s agent does not offer the hosted_mail_settings primitive yet, so its mail '
				. 'credentials cannot be handed over. Apply an update to the node; setup resumes on '
				. 'its own. Nothing has been minted for it in the meantime.');
			return false;
		}
		return true;
	}

	/**
	 * How many mail-settings pushes this node has been sent since it last took
	 * one. A push the site took ends the run of attempts, so a later re-push (a
	 * new credential, a new key name) starts with its full allowance. So does
	 * Retry email setup: only pushes after the provision's last retry count.
	 */
	private function push_attempts($node, $provision = null): int {
		$retry = $provision ? trim((string)$provision->get('cvp_mail_retry_time')) : '';
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT COUNT(*) FROM mjb_management_jobs j
			 WHERE j.mjb_mgn_managed_node_id = ? AND j.mjb_job_type = ? AND j.mjb_delete_time IS NULL
			   AND j.mjb_management_job_id > COALESCE((
				SELECT MAX(c.mjb_management_job_id) FROM mjb_management_jobs c
				 WHERE c.mjb_mgn_managed_node_id = j.mjb_mgn_managed_node_id
				   AND c.mjb_job_type = j.mjb_job_type AND c.mjb_delete_time IS NULL
				   AND c.mjb_status = 'completed'), 0)
			   AND (CAST(? AS timestamp) IS NULL OR j.mjb_create_time > CAST(? AS timestamp))");
		$q->execute(array((int)$node->key, self::JOB_TYPE, $retry !== '' ? $retry : null, $retry !== '' ? $retry : null));
		return (int)$q->fetchColumn();
	}

	/**
	 * The mail settings a hosted site runs on.
	 *
	 * VALUES ONLY. Which settings these land in is decided by
	 * utils/hosted_mail_settings.php on the node — this end cannot express a
	 * setting name, and that is what stops the same channel being able to
	 * redirect the mail of any other node this plane manages.
	 */
	private function dispatch_settings($provision, string $username, string $password): bool {
		$node = $this->node_of($provision);
		if ($node === null) {
			$this->note_transient($provision, 'The provision has no node to push mail settings to.');
			return false;
		}
		$sender = self::sending_domain((string)$provision->get('cvp_domain'));

		try {
			// The same values a services tenant is handed back in its enrol
			// response; here they travel to the node's own settings script.
			$built = JobCommandBuilder::build_hosted_mail_settings($node,
				Smtp2GoLeg::sendValues($username, $password, $sender)
					+ array('test_recipient' => self::test_trap($provision),
						'dkim_key_name' => self::dkim_key_name($provision)));
		} catch (Throwable $e) {
			$this->note_transient($provision, 'Cannot push mail settings — ' . $e->getMessage());
			return false;
		}
		// createFromBuild, not createJob: this is a primitive envelope, and only
		// that entry point stores one correctly.
		ManagementJob::createFromBuild($node->key, self::JOB_TYPE, $built,
			array('provision_id' => (int)$provision->key), null);
		return true;
	}

	// ── Shared ────────────────────────────────────────────────────────────────

	/**
	 * Where a test site's mail goes: this plane's trap address when the
	 * provision's server is in a test cloud account of ours (the account Discard
	 * test site works on), else ''. A site built to rehearse a purchase then
	 * sends every email there, through its email test mode, and nobody it names
	 * hears from it.
	 */
	public static function test_trap($provision): string {
		$trap = trim((string)Globalvars::get_instance()->get_setting('server_manager_test_site_mail_trap', false, true));
		if ($trap === '' || !filter_var($trap, FILTER_VALIDATE_EMAIL)) {
			return '';
		}
		return (TestSiteDiscard::ours($provision) && TestSiteDiscard::test_account($provision) !== null) ? $trap : '';
	}

	/** The trap a settings job carried, or ''. */
	private static function trap_of_job($job): string {
		$raw = $job->get('mjb_commands');
		$decoded = is_string($raw) ? json_decode($raw, true) : $raw;
		return is_array($decoded) ? trim((string)($decoded['params']['test_recipient'] ?? '')) : '';
	}

	/** What the node answered, as stored: the script's lines are in it whatever the envelope. */
	private static function output_of_job($job): string {
		return (string)($job->get('mjb_output') ?: '');
	}

	/** The monthly send allowance every hosted subaccount is capped at. */
	public static function send_allowance(): int {
		return Smtp2GoLeg::sendAllowance();
	}

	/**
	 * The DMARC record a hosted site's domain gets when it has none: policy
	 * none, so other servers report but still deliver while the owner sets up.
	 * Not stored with the provider's records (cvp_mail_records): the provider
	 * never asked for it, and the domain's verification never waits on it.
	 */
	public static function dmarc_record(string $domain): array {
		return array(
			'type'  => 'TXT',
			'name'  => '_dmarc.' . strtolower(trim($domain)),
			'value' => 'v=DMARC1; p=none',
			'note'  => 'Tells other servers what to do with mail that pretends to be from you. Add it only if your domain has no DMARC record yet.',
		);
	}

	/**
	 * Whether a DMARC record governs $domain: its own, or its parent domain's,
	 * which a subdomain follows. A failed lookup reads as none.
	 */
	public static function has_dmarc(string $domain): bool {
		try {
			return DnsAuthChecker::governingDmarc($domain)['record'] !== '';
		} catch (DnsLookupException $e) {
			// Unknown: listed again for the buyer, which is harmless; for a zone
			// we hold the additive publish leaves any DMARC record in place.
			return false;
		}
	}

	/** The DNS records the provider described, as stored. */
	public static function records_of($provision): array {
		$raw = $provision->get('cvp_mail_records');
		if (is_string($raw)) { $raw = json_decode($raw, true); }
		return is_array($raw) ? $raw : array();
	}

	/**
	 * The DKIM key name (selector) the provider signs this site's mail with:
	 * the label before ._domainkey. in its DKIM record (SMTP2GO's s<id>), or ''.
	 * The site's mail check looks for the key there (hosting_launch B7).
	 */
	public static function dkim_key_name($provision): string {
		foreach (self::records_of($provision) as $record) {
			$name = strtolower(trim((string)($record['name'] ?? '')));
			$at = strpos($name, '._domainkey.');
			if ($at !== false && $at > 0) {
				$label = substr($name, 0, $at);
				if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
					return $label;
				}
			}
		}
		return '';
	}

	/** The managed-domain row for this domain, or null when we do not hold it. */
	private function registered_domain(string $domain) {
		$rows = new MultiRegisteredDomain(array('domain' => $domain, 'deleted' => false));
		foreach ($rows as $row) {
			if (in_array((string)$row->get('rdm_status'),
					array(RegisteredDomain::STATUS_REGISTERED, RegisteredDomain::STATUS_ACTIVE), true)) {
				return $row;
			}
		}
		return null;
	}

	/** The provision's node, or null. */
	private function node_of($provision) {
		$id = (int)$provision->get('cvp_mgn_managed_node_id');
		if (!$id) { return null; }
		$node = new ManagedNode($id, TRUE);
		return ($node->key && !$node->get('mgn_delete_time')) ? $node : null;
	}

	/** The registrar's DNS driver, or null. Overridable for tests. */
	protected function dns_driver() {
		return self::registrar_dns_driver();
	}

	/** The DNS driver of the registrar names are registered through, or null when none is configured. */
	public static function registrar_dns_driver() {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/domain_registrar/DomainRegistrarRegistry.php'));
		require_once(PathHelper::getIncludePath('includes/dns/DnsDriverRegistry.php'));
		$registrar = DomainRegistrarRegistry::firstConfigured();
		if ($registrar === null) { return null; }
		$class = DnsDriverRegistry::get($registrar->dnsDriverKey());
		return $class === null ? null : new $class($registrar->dnsCredential());
	}

	/**
	 * Ask the provider again about a finished site's unverified sending domain.
	 * Returns 1 when it is now verified. Still unverified is not a problem of
	 * this run: the buyer's records are what it waits on, and the note on the
	 * row and the buyer's own page say so.
	 */
	private function probe_verification($provision): int {
		$provision->set('cvp_mail_probed_time', gmdate('Y-m-d H:i:s'));
		$provision->save();
		$verified = $this->client->verifyDomain((string)$provision->get('cvp_smtp2go_subaccount_id'),
			self::sending_domain((string)$provision->get('cvp_domain')));
		if (!$verified) {
			if (trim((string)$provision->get('cvp_mail_error')) === '') {
				$provision->set('cvp_mail_error', self::UNVERIFIED_NOTE);
				$provision->save();
			}
			return 0;
		}
		$provision->set('cvp_mail_verified_time', gmdate('Y-m-d H:i:s'));
		$provision->set('cvp_mail_error', null);
		$provision->save();
		error_log('ProvisionHostedMail: sending domain verified for ' . $provision->get('cvp_domain'));
		return 1;
	}

	/** Record a problem and leave the row where it is, to be retried. */
	private function note_transient($provision, string $reason): void {
		$provision->set('cvp_mail_error', mb_substr($reason, 0, 4000));
		$provision->save();
		$this->errors[] = $provision->get('cvp_domain') . ': ' . $reason;
	}

	/**
	 * Stop this leg, once, and tell somebody.
	 *
	 * The alternative to a terminal state is a leg that reports the same error
	 * on every tick for ever, which is how an operator learns to stop reading
	 * the provisioning summary. The site itself is unaffected — it is up, and
	 * only its outbound mail is outstanding — so this is an alert, not a failed
	 * provision. Clearing cvp_mail_state back to 'pending' by hand is what
	 * restarts it once the cause is fixed.
	 */
	private function fail_leg($provision, string $reason): void {
		$provision->set('cvp_mail_state', 'failed');
		$provision->set('cvp_mail_error', mb_substr($reason, 0, 4000));
		$provision->save();
		$this->errors[] = $provision->get('cvp_domain') . ': mail setup FAILED — ' . $reason;
		error_log('ProvisionHostedMail: mail setup failed for ' . $provision->get('cvp_domain')
			. ': ' . $reason);
		$this->notify_ops('[hosted] Outbound mail not set up: ' . $provision->get('cvp_domain'),
			"This site is up, but its outbound mail was not finished.\n\n"
			. 'Domain: ' . $provision->get('cvp_domain') . "\n"
			. 'Buyer: ' . $provision->get('cvp_buyer_email') . "\n"
			. 'Reason: ' . $reason . "\n\n"
			. "Until it sends, this customer cannot reset their own password. Once the cause is fixed, "
			. "press Retry email setup on the site's node page.\n");
	}

	/**
	 * Alert recipient chain, the same one the compute pipeline uses:
	 * provisioning_admin_alert_email -> webmaster_email -> first superadmin.
	 */
	private function notify_ops(string $subject, string $body): void {
		$settings = Globalvars::get_instance();
		$to = trim((string)$settings->get_setting('server_manager_provisioning_admin_alert_email'));
		if ($to === '') {
			$to = trim((string)$settings->get_setting('webmaster_email'));
		}
		if ($to === '') {
			$admins = new MultiUser(array('permission_range' => array(10, 10), 'deleted' => false,
				'not_system_users' => true), array('usr_user_id' => 'ASC'), 1);
			foreach ($admins as $admin) {
				$to = trim((string)$admin->get('usr_email'));
				break;
			}
		}
		if ($to === '') {
			return;
		}
		try {
			EmailSender::sendText($to, $subject, $body);
		} catch (\Throwable $e) {
			error_log('ProvisionHostedMail: alert send failed: ' . $e->getMessage());
		}
	}
}
