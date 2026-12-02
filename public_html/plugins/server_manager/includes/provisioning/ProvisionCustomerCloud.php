<?php
/**
 * ProvisionCustomerCloud - Advances cloud-instance provisions to running sites.
 *
 * Handles both origins: order-origin provisions created by hosting purchases
 * and admin-origin provisions created by the Install New Node form's
 * cloud-instance target. Install parameters (docker mode, fresh/bare/copy,
 * source node, port) ride on the provision row.
 *
 * Works the cvp_customer_cloud_provisions state machine each cron tick:
 *
 *   ready      -> open the site's run (SiteRolloutPayload) and create the
 *                 instance on the account with the run's first boot -> booting
 *   booting    -> wait for running + public IP -> create the ManagedNode -> installing
 *   installing -> the server installs itself and reports in; the run's end
 *                 decides -> done | failed
 *   done       -> fleet seeding, once the node's agent has paired (below), and
 *                 retiring the root password, once every agent the install
 *                 put on the machine has been admitted (below)
 *
 * Nothing signs in to a server this creates (specs/server_rollouts.md D9).
 * Every shape is installed by the same first-boot script: fresh, copy (a
 * dormant copy of another node's site, specs/site_copy.md) and bare (a
 * Docker host with no site, for infrastructure roles). The run's runner
 * (ServerRolloutRunner) polls the boot and keeps the report's window.
 *
 * Fleet enrollment seeding (the mailbox plugin's FleetProvisionSeeding) is a
 * primitive on the new site's own agent, so it waits for that agent to pair:
 * cvp_fleet_seed_state goes pending at completion, dispatched once the node
 * reports the fleet_enroll primitive, then done or failed by the job's answer.
 *
 * The buyer's welcome email goes out when the server reports the site
 * installed (SiteRolloutPayload::complete), and Provision Pending SSL takes
 * the node's certificate from there.
 *
 * Tokens are kept fresh via OAuth2Client::ensureFresh; a refresh failure or a
 * 401 from the provider flips the account to refresh_failed/revoked and parks
 * the provision back at pending_connect for the buyer to re-connect.
 *
 * Keyless: a machine we create never receives an SSH key of ours. It is made
 * with a root password we seal onto the provision row (cvp_root_pass_sealed),
 * which only the provider's console takes: the first boot turns SSH password
 * login off. It is held while the install may need it, kept while an install
 * has failed (for the console), and retired once the node's agents are
 * admitted (or kept for the beta, BreakGlassRootAccess). A server installed
 * over SSH by an earlier release may still take it over SSH: its own agent
 * turns root login off first (disable_root_login), and only then is it
 * retired.

 * Settings (Server Manager plugin settings):
 *   server_manager_customer_cloud_region  default region
 *   server_manager_customer_cloud_type    default instance type
 *   server_manager_customer_cloud_image   default OS image
 *
 * @version 2.35 - a first boot that stops before it reports still gets its node, failed, so Retry Install is offered;
 *   a pass that cannot ask the provider waits, as for a live run
 * @version 2.34 - the server installs itself from its first boot (SiteRolloutPayload, specs/server_rollouts.md D9):
 *                no install_node job, no SSH; the root password is console-only, erased once the agents are
 *                admitted, or turned off by the machine's own agent on a server installed over SSH before;
 *                Retry Install re-images (retry_install), a failed install only, forgetting the old server's agents;
 *                a release not served yet is retried, a server made but not handed to its run is attached next pass;
 *                a retry that makes a new server keeps the old one's address where the provider can (CloudAddressCarryOver)
 * @version 2.33 - a hosted site with its own mail server is told its mail hostname too (Managed receives at its own domain)
 * @version 2.32 - a build tells the site that this node is where it buys email and backups (services_url), when it sells them
 * @version 2.31 - a server the buyer's own account refused to make waits for its buyer with the provider's
 *   words (PROVIDER_REFUSED), not as a failure only an operator sees
 * @version 2.30 - a parked site this store sold is told by the buyer notices, not a second email here (hosting_after_purchase B24)
 * @version 2.29 - a ready site that already has its server resumes at booting (or installing, with a node) instead of
 *                creating a second one (hosting_after_purchase B3)
 * @version 2.28 - a free own-Linode site with no email and backups bundle is given no space on our backup storage (own_linode_we_install B8)
 * @version 2.27 - a starter host is born with ManagedHost::STARTER_PLACES (7) places (hosting_paid_launch B3)
 * @version 2.26 - seeding_applies() is public, takes the provision to FleetProvisionSeeding (a Starter site's plan
 *                grants its own relay slot, hosting_launch S5), and the Starter worker queues it too
 * @version 2.25 - a bare machine's node has no uptime check (no URL to fetch); its agent watches it (hosting_launch S3 run)
 * @version 2.24 - a starter host (bare, cvp_starter_host) installs with --site-engine --multi-tenant, and its finish
 *                makes its host record a starter host with 8 places, provisioning off (make_starter_host)
 * @version 2.23 - takes only rows that land on an instance of their own; a container site is its host's to install
 * @version 2.22 - a server whose data root we do not encrypt asks the provider's own disk encryption ON at create,
 *                 wherever the region offers it, rather than leaving it to the provider's default: the provider's
 *                 layer is the one every new server is born under
 * @version 2.21 - the install password may be kept for the beta (specs/implemented/beta_break_glass_root_access.md 3.2, 4.1): a fresh
 *                 install that may be kept passes beta_root_access and records cvp_root_access_offered; a held box whose
 *                 agents are admitted is kept (BreakGlassRootAccess::keep) instead of retired when every condition holds;
 *                 a kept row is left alone by the sweep, its node gone or not; the summary has a kept line
 * @version 2.20 - a join from a provision's machine may also be approved as a site in a container on it (B102)
 * @version 2.19 - with no plan chosen, the driver's default plan is the one sold in the provision's region (B31)
 * @version 2.18 - the provider's own layer is recorded for every server it creates, not only one we encrypt
 *                (specs/site_copy_final_test.md E4)
 * @version 2.17 - an encrypted data root in its owner's account is sealed to the key on its provision
 *                (cvp_recovery_public_key), its site's own, not this management node's
 * @version 2.16 - the driver is the account's provider's (ComputeDriverRegistry), ours and customers' alike; the
 *                Hosting tab's region, plan and image are Linode's, and any other provider starts from its driver's
 *                defaults (create_choices)
 * @version 2.15 - one layer of encryption, never two (specs/hosted_data_promise_disk_encryption.md D1a): a provision with
 *                 cvp_data_root_encrypted is refused before create without a proven recovery key or in a distributed
 *                 region, is created with disk_encryption disabled and swap_size 0, saves its instance id before
 *                 the provider's answer is checked (at create and again at booting), fails before install when the
 *                 provider's layer is on, and installs with --encrypted-data-root and the recovery public key
 * @version 2.14 - a server in one of our accounts is created with its own account's credential
 *                 (HeldCloudAccounts::provision_token); the single operator token is gone (cloud_accounts_list)
 * @version 2.13 - a provisioned node records where it is hosted (CloudAccounts::for_provision)
 * @version 2.12 - a provisioned node is given its storage space on the target Where new backups go names, once
 *                 saved; the provision is linked to its node as soon as the node is saved, and a retried pass takes
 *                 up its own node instead of failing it as a duplicate (B9)
 * @version 2.11 - the host agent's name in the waiting message is CustomerCloudProvision::host_agent_name()
 * @version 2.10 - a new node is given the target Where new backups go names
 * @version 2.9 - the retire job puts the provision's cvp_root_ssh_keys on root (none: root login off)
 * @version 2.8 - account_driver(): a connected account's driver, shared with MachineTransferWatch,
 *                which reads without marking a failed refresh
 * @version 2.7 - Clone is retired (site_copy.md WP9): no from_backup install, no source arming
 *                (arm_clone_source, release_clone_source, CLONE_ARM_TTL_DAYS) and no clone key
 * @version 2.6 - the region falls back to us-east
 * @version 2.5 - install mode copy (specs/site_copy.md WP8): the node row records its source and stays in state copy
 *               after a finished install; no admin password, no fleet seeding, no certificate wait
 * @version 2.4 - a test purchase's instance label and node name start with test_ (CustomerCloudProvision::external_name_prefix)
 * @version 2.3 - the instance's IPv6 is recorded at boot; join_approval_check accepts either address, takes a null node for the
 *                dashboard's host-join adoption, and machine_node_ids sees host records at either address
 * @version 2.2 - the seeding and retiring loops reload each provision before handling it: a stale copy's
 *                save was undoing the seeding state and re-dispatching fleet_enroll every pass
 * @version 2.1 - operator hosting mode (specs/hosted_trial_provisioning.md §4.1): a hosted provision
 *                resolves its driver from the plane's own cloud token instead of a buyer grant, and
 *                the bootstrap carries the buyer's admin email and a sealed first password
 * @version 2.0 - retiring the install password (specs/keyless_provisioning.md WP2/WP3/WP5): held from
 *                sealing, a retire_install_password job once every agent on the machine is admitted,
 *                erased only after the executor saw the machine refuse it; join_approval_check asks
 *                the provider whether a join really comes from a provision's running instance
 * @version 1.9 - review fixes: one clone per source at a time, arm once (not on every transient tick),
 *                disarm only when the source's latest arm is ours, blank the bootstrap's clone key at
 *                completion, and a failed provision releases its source after CLONE_ARM_TTL_DAYS
 * @version 1.8 - every shape provisions keyless: from_backup arms the source (clone_export_arm) and the
 *                clone travels over HTTPS in the bootstrap; bare is the bootstrap's docker half; fleet
 *                seeding is a primitive that waits for the node's agent to pair (specs/ssh_single_bootstrap.md)
 * @version 1.7 - fleet enrollment seeding reaches a keyless node over its sealed root password
 * @version 1.6 - handle_ready refuses what keyless cannot finish yet (bare, bare-metal, from_backup)
                 before an instance is created
 * @version 1.5 - keyless: seal a root password instead of installing a key
 */

class ProvisionCustomerCloud {

	const BOOT_TIMEOUT_SECONDS = 1800; // 30 min from instance create to running

	/** @var array Collected human-readable errors for the run summary. */
	private $errors = [];

	public function run(array $config): array {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_accounts_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/customer_cloud_provisions_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
		require_once(PathHelper::getIncludePath('includes/cloud_compute/LinodeComputeDriver.php'));
		require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Client.php'));
		require_once(PathHelper::getIncludePath('includes/EmailSender.php'));

		// A site that lands in a container on a shared host is installed by
		// that host's agent, never by creating an instance (starter_tier.md);
		// this processor creates instances, so it never takes such a row.
		$actionable = new MultiCustomerCloudProvision(array(
			'statuses' => array('ready', 'booting', 'installing', 'failed'),
			'landing'  => 'instance',
			'deleted'  => false,
		));
		$actionable->load();

		// Done provisions whose fleet seeding is still travelling: waiting for
		// the node's agent to pair, or for the seeding job to answer.
		$seeding = new MultiCustomerCloudProvision(array(
			'statuses'          => array('done'),
			'fleet_seed_states' => array('pending', 'dispatched'),
			'deleted'           => false,
		));
		$seeding->load();

		// Done provisions whose install password this plane still holds: waiting
		// for the machine's agents to be admitted, or for the retire job to
		// answer.
		$retiring = new MultiCustomerCloudProvision(array(
			'statuses'                => array('done'),
			'install_password_states' => CustomerCloudProvision::PASSWORD_HELD_STATES,
			'deleted'                 => false,
		));
		$retiring->load();

		if (count($actionable) === 0 && count($seeding) === 0 && count($retiring) === 0) {
			return ['status' => 'success', 'message' => 'No customer-cloud provisions to advance.'];
		}

		// A keyless provision places no SSH key on the machine, so the
		// customer-cloud key setting is no longer a precondition to run: the
		// instance is created with a root password we seal onto the row and use
		// for the install only. The pipeline is unblocked whether or not a key
		// path is configured.
		$advanced = 0;
		foreach ($actionable as $provision) {
			try {
				switch ($provision->get('cvp_status')) {
					case 'ready':      $advanced += $this->handle_ready($provision); break;
					case 'booting':    $advanced += $this->handle_booting($provision); break;
					case 'installing': $advanced += $this->handle_installing($provision); break;
					case 'failed':     $advanced += $this->handle_failed_recheck($provision); break;
				}
			} catch (Exception $e) {
				$this->errors[] = "Provision #{$provision->key} ({$provision->get('cvp_domain')}): " . $e->getMessage();
			}
		}
		// The three collections above hold SEPARATE copies of a provision that
		// is in more than one of them (done + seeding + retiring). A handler's
		// save writes its whole copy, so the second handler's stale copy would
		// put the first handler's state back — seeding was re-dispatched and a
		// key re-minted every pass that way. Each later loop works on a fresh
		// load so it saves what the pass has already written.
		foreach ($seeding as $provision) {
			$provision = new CustomerCloudProvision((int)$provision->key, TRUE);
			if (!$provision->key) { continue; }
			try {
				$advanced += $this->handle_seeding($provision);
			} catch (Exception $e) {
				$this->errors[] = "Provision #{$provision->key} ({$provision->get('cvp_domain')}): seeding: " . $e->getMessage();
			}
		}
		foreach ($retiring as $provision) {
			$provision = new CustomerCloudProvision((int)$provision->key, TRUE);
			if (!$provision->key) { continue; }
			try {
				$advanced += $this->handle_install_password($provision);
			} catch (Exception $e) {
				$this->errors[] = "Provision #{$provision->key} ({$provision->get('cvp_domain')}): install password: " . $e->getMessage();
			}
		}

		$msg = "Customer-cloud: {$advanced} provision(s) advanced of " . (count($actionable) + count($seeding) + count($retiring)) . " actionable.";
		if ($this->errors) {
			$msg .= ' ' . count($this->errors) . ' error(s): ' . implode('; ', array_slice($this->errors, 0, 3));
			if (count($this->errors) > 3) $msg .= ' …';
			return ['status' => 'error', 'message' => $msg];
		}
		return ['status' => 'success', 'message' => $msg];
	}

	/**
	 * ready -> booting: create the instance on the customer's account.
	 * Returns 1 if the provision advanced, 0 otherwise.
	 */
	protected function handle_ready($provision) {
		// A site sent back here with its server already made (a rejected grant
		// parks it at pending_connect mid-build, and a new grant sets it ready)
		// resumes where it was. Creating another would leave the first running,
		// unused, on the buyer's own cloud bill.
		if (trim((string)$provision->get('cvp_instance_id')) !== '') {
			$resume = (int)$provision->get('cvp_mgn_managed_node_id') > 0 ? 'installing' : 'booting';
			$provision->set('cvp_status', $resume);
			$provision->save();
			return 1;
		}
		$driver = $this->get_driver($provision);
		if ($driver === null) return 0;

		list($region, $type, $image) = self::create_choices($provision, $driver);

		// One layer of encryption, never two (specs/hosted_data_promise_disk_encryption.md D1a):
		// a data root we encrypt asks the provider's own disk encryption off at
		// create, and Linode's swap disk away, since it would be plain once that
		// layer is off (D10). Refused before anything is created when it cannot
		// be done: no recovery key to seal the volume's break-glass copy to, or
		// a region where the provider's layer cannot be turned off.
		$encrypted = (bool)$provision->get('cvp_data_root_encrypted');
		if ($encrypted) {
			$refusal = trim((string)$provision->get('cvp_recovery_public_key')) !== '' ? '' : self::recovery_key_refusal();
			if ($refusal !== '') {
				$this->alert_and_fail($provision, $refusal);
				return 1;
			}
			if ($driver instanceof CloudRegionFacts) {
				try {
					$facts = $driver->regionInfo((string)$region);
				} catch (CloudComputeException $e) {
					return $this->handle_compute_failure($provision, $e, 'ready');
				}
				if ($facts['site_type'] === 'distributed') {
					$this->alert_and_fail($provision, "Region {$region} is a distributed region, where the provider's own disk "
						. 'encryption is always on, and a data root encrypted by us must be the only layer. Nothing was created; '
						. 'choose a core region.');
					return 1;
				}
			}
		}

		// A dormant copy installs at its source's release, recording the
		// source's node id and agent key (specs/site_copy.md WP8). Checked
		// before anything is created.
		if (($provision->get('cvp_install_mode') ?: 'fresh') === 'copy') {
			$copy_source = $this->source_node($provision);
			if (!$copy_source) {
				$this->alert_and_fail($provision, 'The node this copy is of no longer exists. Nothing was created.');
				return 1;
			}
		}

		// The server is made with a root password and no SSH key of ours. Only
		// the provider's console takes it: the first boot turns SSH password
		// login off before it reports. Sealed BEFORE the instance exists, so a
		// crash between create and save never leaves a running box whose
		// console password nobody recorded.
		$root_pass = 'Aa1!' . bin2hex(random_bytes(20));
		$box = new SecretBox();
		$provision->set('cvp_root_pass_sealed',
			$box->seal('cvp_customer_cloud_provisions.cvp_root_pass_sealed', $root_pass));
		$provision->set('cvp_install_password', 'held');
		$provision->save();

		// The site's run: its first boot is the create's own data, and the
		// server installs itself from it (SiteRolloutPayload).
		try {
			$run = $this->site_run($provision);
			$first_boot = (new ServerRolloutRunner())->firstBootOptionsFor($run, $driver, (string)$region);
		} catch (CloudComputeException $e) {
			return $this->handle_compute_failure($provision, $e, 'ready');
		} catch (RuntimeException $e) {
			// The release could not be fetched or pinned (its stream briefly
			// unreachable, an archive not yet served): nothing was created,
			// and the next pass tries again. One that never clears (this site
			// has no https address) needs a person, so each new reason is
			// mailed once.
			$error = mb_substr('Transient (ready): ' . $e->getMessage(), 0, 4000);
			if ((string)$provision->get('cvp_error') !== $error) {
				$this->notify_ops('[customer-cloud] First boot not ready: ' . $provision->get('cvp_domain'),
					'The server for ' . $provision->get('cvp_domain') . " cannot be made yet; nothing was created.\n\n"
					. 'Reason: ' . $e->getMessage() . "\n\nIt is tried again every pass. This is sent once for this reason.\n");
			}
			$provision->set('cvp_error', $error);
			$provision->save();
			$this->errors[] = "Provision #{$provision->key}: the first boot could not be prepared yet, will retry.";
			return 0;
		} catch (Exception $e) {
			$this->alert_and_fail($provision, 'The server\'s first boot could not be prepared: ' . $e->getMessage() . ' Nothing was created.');
			return 1;
		}

		$create = array(
			// cvp id suffix keeps labels unique on the customer's account
			// across re-provisions of the same domain. A test purchase's
			// label starts with test_, so it is never mistaken for a
			// customer's machine in the provider's console.
			'label'           => $provision->external_name_prefix() . $provision->get('cvp_slug') . '-' . $provision->key,
			'region'          => $region,
			'type'            => $type,
			'image'           => $image,
			'root_pass'       => $root_pass,
			// No key of ours is installed on a machine we create.
		) + $first_boot;
		// A retried server's addresses, kept when the failed one was deleted.
		$kept = self::kept_addresses($provision);
		if ($kept && $driver instanceof CloudAddressCarryOver) {
			$create['kept_addresses'] = $kept;
		}
		if ($encrypted) {
			$create['disk_encryption'] = 'disabled';
			$create['swap_size'] = 0;
		} elseif ($driver instanceof CloudRegionFacts) {
			// Every other server is born under the provider's own disk
			// encryption, asked for by name wherever the region offers it
			// (Linode's "Disk Encryption"), never left to the provider's default.
			try {
				if (!empty($driver->regionInfo((string)$region)['disk_encryption'])) {
					$create['disk_encryption'] = 'enabled';
				}
			} catch (CloudComputeException $e) {
				return $this->handle_compute_failure($provision, $e, 'ready');
			}
		}
		try {
			$instance = $driver->createInstance($create);
		} catch (CloudComputeException $e) {
			if (isset($create['kept_addresses']) && (int)$e->getCode() !== 401) {
				// The kept address is still on the server being deleted, or
				// the provider would not make a server with it. Either way the
				// address is the site's and is never let go of here: the row
				// waits, tried again every pass, and a person is told once.
				$error = mb_substr('Waiting (ready): the new server could not be made with the kept address(es) '
					. implode(', ', $create['kept_addresses']) . ': ' . $e->getMessage(), 0, 4000);
				if ((string)$provision->get('cvp_error') !== $error) {
					$this->notify_ops('[customer-cloud] New server waits on its kept address: ' . $provision->get('cvp_domain'),
						$error . "\n\nIt is tried again every pass; this is sent once for this reason. Removing the site's node lets go of the address.\n");
				}
				$provision->set('cvp_error', $error);
				$provision->save();
				$this->errors[] = "Provision #{$provision->key}: the new server waits on its kept address.";
				return 0;
			}
			return $this->handle_compute_failure($provision, $e, 'ready');
		}

		$provision->set('cvp_instance_id',   $instance['id']);
		$provision->set('cvp_kept_address_ids', null);
		$provision->set('cvp_instance_ip',   $instance['ip']);
		$provision->set('cvp_instance_ipv6', (string)($instance['ipv6'] ?? ''));
		$provision->set('cvp_region',        $region);
		$provision->set('cvp_instance_type', $type);
		// The provider's own layer, recorded for every server: the node page
		// counts the layers its data sits under (one is the rule).
		$layer = CustomerCloudProvision::provider_layer_reported($instance);
		$provision->set('cvp_provider_disk_encryption', $layer);
		// The machine is named on the row the moment it exists: a pass that
		// stops before the run takes it resumes with this server (handle_booting
		// attaches it), never makes another, and a failed provision is found
		// and cleaned up by its instance.
		$provision->save();
		if ($encrypted && $layer === 'enabled') {
			$this->alert_and_fail($provision, CustomerCloudProvision::two_layers_reason((string)$instance['id']));
			return 1;
		}
		(new ServerRolloutRunner())->attachServer($run, $instance);
		$provision->set('cvp_status',        'booting');
		$provision->set('cvp_error',         null);
		$provision->save();
		return 1;
	}

	/**
	 * The provision's run, waiting for its server: the one it opened on an
	 * earlier pass whose create did not happen, else a new one. The site's
	 * first admin password is minted and sealed here when the site is to have
	 * one (sealed BEFORE the server exists, for the same reason the root
	 * password is); the run hands it to the server once. A COPY gets none: it
	 * carries its source's accounts, so a password minted here would open
	 * nothing. Already revealed means the buyer has it and the site makes
	 * them change it; a retry then installs without one, and the site's
	 * forgot-password is the way in.
	 */
	private function site_run($provision): ServerRollout {
		$open = SiteRolloutPayload::runOf($provision);
		if ($open !== null && (string)$open->get('sro_status') === 'awaiting_grant') {
			return $open;
		}
		$admin_pass = self::admin_password_for_install($provision);
		$run = SiteRolloutPayload::openRun($provision, $admin_pass, 0);
		// The beta's emergency root access (4.1): only an install that offered
		// it to the site's owner may be kept.
		$offered = ((array)($run->fields()['first_boot'] ?? array()))['BETA_ROOT_ACCESS'] ?? '';
		$provision->set('cvp_root_access_offered', $offered === '1');
		$provision->save();
		return $run;
	}

	/**
	 * The first admin password the site's install is handed, minted and
	 * sealed on the provision when it has none yet, or null when the site
	 * gets none (no buyer address, a bare server, a copy, or already revealed).
	 */
	public static function admin_password_for_install($provision): ?string {
		$mode = $provision->get('cvp_install_mode') ?: 'fresh';
		if (trim((string)$provision->get('cvp_buyer_email')) === '' || $mode !== 'fresh') {
			return null;
		}
		$state = $provision->admin_password_state();
		if ($state === 'revealed') {
			return null;
		}
		if ($state === 'none') {
			$admin_pass = self::mint_admin_password();
			$provision->set('cvp_admin_pass_sealed', (new SecretBox())->seal(
				'cvp_customer_cloud_provisions.cvp_admin_pass_sealed', $admin_pass));
			$provision->save();
			return $admin_pass;
		}
		$opened = (new SecretBox())->open((string)$provision->get('cvp_admin_pass_sealed'));
		return ($opened['state'] ?? '') === 'ok' && (string)$opened['value'] !== '' ? (string)$opened['value'] : null;
	}

	/** The provider the Hosting tab's region, plan and image settings are for. */
	const CLOUD_SETTINGS_PROVIDER = 'linode';

	/**
	 * Where, at what size and from which image the instance is created: what
	 * the provision chose, else the Hosting tab's settings where they are for
	 * its provider (a hosted order, a customer's own account), else the
	 * driver's own defaults (specs/site_copy_anything_to_anything.md D2).
	 *
	 * @return array{0: string, 1: string, 2: string} region, type, image
	 */
	public static function create_choices($provision, $driver): array {
		$settings = Globalvars::get_instance();
		$ours = (string)$provision->get('cvp_provider') === self::CLOUD_SETTINGS_PROVIDER;
		$setting = function (string $name) use ($settings, $ours): string {
			return $ours ? trim((string)$settings->get_setting($name)) : '';
		};
		$defaults = $driver instanceof CloudInstanceTypes ? $driver : null;
		$region = trim((string)$provision->get('cvp_region')) ?: ($setting('server_manager_customer_cloud_region')
			?: ($defaults ? $defaults->defaultRegion() : ''));
		$type = trim((string)$provision->get('cvp_instance_type')) ?: ($setting('server_manager_customer_cloud_type')
			?: ($defaults ? $defaults->defaultInstanceType($region) : ''));
		$image = $setting('server_manager_customer_cloud_image') ?: ($defaults ? $defaults->defaultImage() : '');
		return array($region, $type, $image);
	}

	/** A free own-Linode site with no email and backups bundle: nothing of our storage is its. */
	public static function own_linode_without_bundle(CustomerCloudProvision $provision): bool {
		return (string)$provision->get('cvp_plan') === 'own_linode' && !(int)$provision->get('cvp_services_order_item_id');
	}

	/**
	 * Why an encrypted data root cannot be made from here, or '' when it can:
	 * the volume's break-glass copy is sealed to this management node's own
	 * recovery key (D2), so that key must be set up and proven first.
	 */
	public static function recovery_key_refusal(): string {
		try {
			BackupRecoveryKey::public_key();
			return '';
		} catch (BackupRecoveryKeyException $e) {
			return 'An encrypted data root is sealed to this management node\'s recovery key, and that key is not ready: '
				. $e->getMessage() . ' Nothing was created; set it up on the Backups page (' . BackupRecoveryKey::SETUP_URL
				. '), then provision again.';
		}
	}

	/** The node a copy provision names in cvp_source_node_id, or null. */
	private function source_node($provision) {
		$id = (int)$provision->get('cvp_source_node_id');
		if (!$id) return null;
		$source = new ManagedNode($id, TRUE);
		return ($source->key && !$source->get('mgn_delete_time')) ? $source : null;
	}

	/**
	 * booting -> installing: once the instance is running with a public IP,
	 * create the managed node and dispatch the bootstrap.
	 */
	protected function handle_booting($provision) {
		$run = SiteRolloutPayload::runOf($provision);
		if ($run === null) {
			$this->alert_and_fail($provision, 'This server has no install run: it was created by a release that installed over SSH, '
				. 'which no longer exists. The instance is left in place on the provider\'s account; delete it there and provision again.');
			return 1;
		}
		// A pass that made the server but stopped before its run took it:
		// the server already has its first boot, and the run takes it now.
		if ((string)$run->get('sro_status') === 'awaiting_grant') {
			(new ServerRolloutRunner())->attachServer($run, array(
				'id'   => (string)$provision->get('cvp_instance_id'),
				'ip'   => (string)$provision->get('cvp_instance_ip'),
				'ipv6' => (string)$provision->get('cvp_instance_ipv6'),
			));
			$run->load();
		}
		// A first boot that stopped before it reported in. The server is up and
		// ran its script, so it still gets its node, failed: Retry Install on
		// that node is how a failed install is retried. Without a running server
		// to name, the provision fails on its own. A pass that cannot ask the
		// provider (no driver, a provider error) rules as for a live run, so a
		// failed run still gets its node on the pass that can.
		$run_failed = (string)$run->get('sro_status') === 'failed';
		$stopped = 'The server\'s install stopped: ' . trim((string)$run->get('sro_error'));
		$driver = $this->get_driver($provision);
		if ($driver === null) {
			return 0;
		}

		try {
			$instance = $driver->getInstance((string)$provision->get('cvp_instance_id'));
		} catch (CloudComputeException $e) {
			return $this->handle_compute_failure($provision, $e, 'booting');
		}

		if ($run_failed && ($instance['status'] !== 'running' || $instance['ip'] === '')) {
			$this->alert_and_fail($provision, $stopped . ' The instance is left in place for review; its root password opens it at the provider\'s console.');
			return 1;
		}
		if ($instance['status'] !== 'running' || $instance['ip'] === '') {
			// Not up yet — give up after the boot timeout (measured from the
			// ready->booting transition, the last time this row was saved).
			$since = $provision->get('cvp_update_time') ?: $provision->get('cvp_create_time');
			if ($since && (time() - strtotime($since . ' UTC')) > self::BOOT_TIMEOUT_SECONDS) {
				$this->alert_and_fail($provision,
					"Instance {$provision->get('cvp_instance_id')} did not reach running+IP within " .
					(self::BOOT_TIMEOUT_SECONDS / 60) . " minutes (status: {$instance['status']}). " .
					"Instance left in place on the customer's account for manual review.");
				return 1;
			}
			return 0;
		}

		// One layer, never two (D1a), asked again now the machine is up and
		// before anything is installed on it. A definite answer is recorded; an
		// absent one never overwrites the answer the create gave.
		$encrypted = (bool)$provision->get('cvp_data_root_encrypted');
		if ($encrypted) {
			$layer = CustomerCloudProvision::provider_layer_reported($instance);
			if ($layer !== 'unknown' || !in_array((string)$provision->get('cvp_provider_disk_encryption'), array('enabled', 'disabled'), true)) {
				$provision->set('cvp_provider_disk_encryption', $layer);
			}
			if ($layer === 'enabled') {
				$this->alert_and_fail($provision, CustomerCloudProvision::two_layers_reason((string)$provision->get('cvp_instance_id')));
				return 1;
			}
		}

		$domain       = $provision->get('cvp_domain');
		$slug         = $provision->get('cvp_slug');
		$docker_mode  = $provision->get('cvp_docker_mode')  ?: 'docker';
		$install_mode = $provision->get('cvp_install_mode') ?: 'fresh';
		$sitename     = $provision->get('cvp_sitename')     ?: $slug;
		$port         = (int)($provision->get('cvp_port')   ?: 8080);
		$is_bare      = ($install_mode === 'bare');

		// A dormant copy's node records its source (specs/site_copy.md WP8).
		$copy_source = null;
		if ($install_mode === 'copy') {
			$copy_source = $this->source_node($provision);
			if (!$copy_source) {
				$this->alert_and_fail($provision, 'The node this copy is of no longer exists. The instance is left in place for manual review.');
				return 1;
			}
		}

		// Same duplicate-slug rule as shared-host fulfillment: an existing
		// non-failed node with this slug needs manual resolution — unless it is
		// this provision's own, made by an earlier pass of this step that did
		// not finish, which the step takes up again.
		$existing_multi = new MultiManagedNode(['slug' => $slug, 'deleted' => false]);
		$existing_multi->load();
		$node = null;
		$own_id = (int)$provision->get('cvp_mgn_managed_node_id');
		foreach ($existing_multi as $ex) {
			if ($own_id > 0 && (int)$ex->key === $own_id) {
				$node = $ex;
				break;
			}
			if ($ex->get('mgn_install_state') !== 'install_failed') {
				$this->alert_and_fail($provision, "Domain '{$domain}' is already provisioned (slug: {$slug}) — manual resolution required.");
				return 1;
			}
			$node = $ex; // reuse the failed node record
		}

		if ($node === null) {
			$node = new ManagedNode(NULL);
			// The board's name for the node; a test purchase's starts with
			// test_, so the fleet board tells a rehearsal from a customer.
			$node->set('mgn_name', $provision->external_name_prefix() . $domain);
			$node->set('mgn_slug', $slug);
		}
		if ($copy_source) {
			$node->set('mgn_name', $copy_source->get('mgn_name') . ' (copy)');
			$node->set('mgn_copy_of_node_id', (int)$copy_source->key);
		}

		$node->set('mgn_host',          $instance['ip']);
		// Nothing signs in to the machine: its agent is the way in.
		$node->set('mgn_ssh_key_path',  null);
		$node->set('mgn_install_state', 'installing');
		if ($is_bare) {
			// No site on the box: nothing for Joinery status checks to probe,
			// no domain to certify. The domain is the node's name/DNS identity
			// (e.g. a relay MX hostname), not a site.
			$node->set('mgn_skip_joinery_checks', true);
			// Nor any URL for an uptime check to fetch: the machine's own agent
			// is what watches it, and a silent one is an incident (plane:agent_silent).
			$node->set('mgn_uptime_enabled', false);
		} else {
			$node->set('mgn_web_root',  "/var/www/html/{$sitename}/public_html");
			$node->set('mgn_site_url',  'https://' . $domain);
			// A copy's certificate is its source's, and arrives with the export.
			$node->set('mgn_ssl_state', $copy_source ? null : 'pending');
			if ($docker_mode === 'docker') {
				// The port the first boot pins, and the container's name: the
				// site name this node chose. install.sh moves off a busy port
				// and the report says which it took.
				$node->set('mgn_port', $port);
				$node->set('mgn_container_name', $sitename);
			}
		}
		$node->set('mgn_enabled',       true);
		// In one of our accounts, the machine is main or test by that
		// account's flag; on the customer's connected account, it is the customer's.
		$node->set('mgn_cloud_account', CloudAccounts::for_provision($provision));
		if (!$node->key) {
			$node->prepare();
		}
		$node->save();
		$node->load();
		// Linked the moment the node exists, so a failure anywhere below
		// leaves a provision that finds its own node on the next pass, never
		// one the duplicate guard takes for somebody else's.
		$provision->set('cvp_mgn_managed_node_id', $node->key);
		$provision->save();
		// Its backups go where new backups go: a node without its space is
		// given one, on this pass or a retried one. A copy's backups are its
		// source's (ManagedNode::backup_node_of), so it is given none. A free
		// site on its buyer's own Linode gets our backup storage only with the
		// email and backups bundle, whose leg opens it then
		// (specs/own_linode_we_install.md B8, W5).
		if (!$copy_source && !self::own_linode_without_bundle($provision)) {
			$node->open_default_backup_space();
		}

		// A container on a shared host needs its placement record now. It is the
		// only sibling identity (mgn_mgh_managed_host_id), the port pool unions siblings
		// through it, and — once the host's own agent joins — it is the record
		// link_host_node fills so host-scope work (decommission_site, certs,
		// rebuild) can be routed.
		if ($docker_mode === 'docker' && !$is_bare) {
			ManagedHost::ensure_for_node($node);
		}

		$provision->set('cvp_mgn_managed_node_id', $node->key);
		$provision->set('cvp_instance_ip', $instance['ip']);
		$provision->set('cvp_instance_ipv6', (string)($instance['ipv6'] ?? ''));
		$provision->set('cvp_status',      'installing');
		$provision->save();
		if ($run_failed) {
			$this->fail_install($provision, $node, $stopped);
		}
		return 1;
	}

	/**
	 * installing -> done|failed by the site's run: the server reports in when
	 * it is installed (SiteRolloutPayload::complete records it on the node),
	 * or posts the end of its log when it stops, or is silent past its window.
	 */
	private function handle_installing($provision) {
		$run = SiteRolloutPayload::runOf($provision);
		$node = new ManagedNode($provision->get('cvp_mgn_managed_node_id'), TRUE);
		if ($run === null) {
			$this->fail_install($provision, $node, 'This install was started by a release that installed over SSH, which no longer exists. '
				. 'Retry Install on its node re-images the server and installs it from its first boot.');
			return 1;
		}
		$status = (string)$run->get('sro_status');
		if ($status === 'done') {
			$node->load();
			if (self::installed($provision, $node)) {
				$this->complete($provision, $node);
			} else {
				$this->fail_install($provision, $node, "Run #{$run->key} reported the install done, but the node's install state is '"
					. $node->get('mgn_install_state') . "'.");
			}
			return 1;
		}
		if ($status === 'failed') {
			$this->fail_install($provision, $node, 'The install stopped: ' . trim((string)$run->get('sro_error')));
			return 1;
		}
		return 0; // the server is still installing itself
	}

	/** The install failed: the node says so, and the provision fails with the server left for review. */
	private function fail_install($provision, $node, string $reason): void {
		if ($node->key && $node->get('mgn_install_state') !== 'install_failed') {
			$node->set('mgn_install_state', 'install_failed');
			$node->save();
		}
		$this->alert_and_fail($provision, $reason . ' The server is left in place for review; its root password opens it at the '
			. 'provider\'s console, its log is /var/log/joinery-first-boot.log, and Retry Install on its node installs it again.');
	}

	/**
	 * Retry Install on a node whose install failed: its server is installed
	 * again from a new first boot. Where the provider re-images a server with
	 * a new first boot (Linode), the same server and address are re-imaged and
	 * everything on them is erased; elsewhere (Hetzner), and for a data root
	 * we encrypt, the server is deleted and the provision makes a new one,
	 * keeping its addresses where the provider can carry them over
	 * (CloudAddressCarryOver), otherwise at a new address. Either way the
	 * server gets a new root password, sealed here first. Returns what the
	 * page tells the operator.
	 *
	 * @throws Exception naming why it cannot be retried; nothing was touched
	 */
	public static function retry_install($provision, int $user_id): string {
		if (!$provision || !$provision->key) {
			throw new Exception('This node was not installed by a provision of this management node, so there is nothing to retry from.');
		}
		if ((string)$provision->get('cvp_install_password') === 'kept') {
			throw new Exception('This install cannot be retried while its root password is kept for the beta: re-imaging gives the server '
				. 'a new one. The holder clicks Retire on the dashboard first.');
		}
		$instance_id = trim((string)$provision->get('cvp_instance_id'));
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		if ($node_id <= 0) {
			throw new Exception('This provision has no server to install on yet.');
		}
		$run = SiteRolloutPayload::runOf($provision);
		if ($run !== null && $run->isLive()) {
			throw new Exception('The server is still installing itself (run #' . $run->key . ', ' . $run->get('sro_status') . ').');
		}
		// Only a failed install is retried: a retry erases the server.
		$node = new ManagedNode($node_id, TRUE);
		if (!$node->key || (string)$node->get('mgn_install_state') !== 'install_failed'
				|| (string)$provision->get('cvp_status') !== 'failed') {
			throw new Exception('Only a failed install can be retried: a retry erases the server, and this one\'s install has not failed.');
		}
		if ($instance_id === '') {
			// A retry whose new server was never made: the next pass makes
			// it, at the kept address where one was kept.
			$same = (bool)self::kept_addresses($provision);
			$provision->set('cvp_status', 'ready');
			$provision->set('cvp_error', null);
			$provision->save();
			$node->set('mgn_install_state', 'installing');
			$node->save();
			return 'A new server is made and installed at the next provisioning pass, '
				. ($same ? 'at the same address.' : 'at a new address.');
		}
		$driver = self::driver_for_provision($provision);

		// A re-image keeps the provider's own disk settings and brings back a
		// swap disk, so a data root we encrypt (one layer, swap off) is made
		// again from scratch; so is a server whose provider cannot re-image
		// with a new first boot.
		if (!($driver instanceof CloudRebuildFirstBoot) || (bool)$provision->get('cvp_data_root_encrypted')) {
			// Where the provider can, the failed server's addresses are kept
			// for the one made in its place, so the site's address, and every
			// DNS record naming it, stay as they are.
			$kept = array();
			if ($driver instanceof CloudAddressCarryOver) {
				try {
					$kept = $driver->keepAddresses($instance_id);
				} catch (CloudComputeException $e) {
					throw new Exception('The provider would not keep the failed server\'s address for the new one: ' . $e->getMessage()
						. ' Nothing was touched.');
				}
			} else {
				// A domain we registered for the site already names the failed
				// server's address, and its records are only ever added to,
				// never changed, without a person reading the change: a new
				// address would leave the domain pointing at a deleted server.
				$published = self::published_held_domain($provision, $node);
				if ($published !== '') {
					throw new Exception('This retry would make a new server at a new address, and ' . $published . ', which this management '
						. 'node registered for the site, already points at the failed one. Nothing was touched.');
				}
			}
			try {
				$driver->deleteInstance($instance_id);
			} catch (CloudComputeException $e) {
				if ((int)$e->getCode() !== 404) {
					if ($kept) {
						try {
							$driver->letGoOfAddresses($kept);
						} catch (CloudComputeException $e2) {
							error_log('ProvisionCustomerCloud: the addresses of ' . $instance_id . ' stay kept past its deletion: ' . $e2->getMessage());
						}
					}
					throw new Exception('The provider would not delete the failed server ' . $instance_id . ': ' . $e->getMessage());
				}
			}
			$provision->set('cvp_instance_id', null);
			if ($kept) {
				// The address stays the site's: the new server takes it.
				$provision->set('cvp_kept_address_ids', implode(',', $kept));
			} else {
				$provision->set('cvp_instance_ip', null);
				$provision->set('cvp_instance_ipv6', null);
			}
			$provision->set('cvp_root_pass_sealed', null);
			$provision->set('cvp_install_password', null);
			$provision->set('cvp_status', 'ready');
			$provision->set('cvp_error', null);
			$provision->save();
			self::forget_machine($provision, $node, !$kept);
			$node->set('mgn_install_state', 'installing');
			$node->save();
			return $kept
				? 'The failed server was deleted. A new one is made and installed at the next provisioning pass, at the same address.'
				: 'The failed server was deleted. A new one is made and installed at the next provisioning pass; its address is new.';
		}

		// The failed server's console password stays on the row until the
		// provider has taken the new one: a re-image refused leaves the
		// server, and the password that opens it, as they were.
		$old_sealed = $provision->get('cvp_root_pass_sealed');
		$old_state = $provision->get('cvp_install_password');
		$admin_pass = self::admin_password_for_install($provision);
		$run = SiteRolloutPayload::openRun($provision, $admin_pass, $user_id);
		$offered = ((array)($run->fields()['first_boot'] ?? array()))['BETA_ROOT_ACCESS'] ?? '';
		$provision->set('cvp_root_access_offered', $offered === '1');
		$provision->save();
		list($region, , $image) = self::create_choices($provision, $driver);
		$region = trim((string)$provision->get('cvp_region')) ?: $region;
		$runner = new ServerRolloutRunner();
		$root_pass = 'Aa1!' . bin2hex(random_bytes(20));
		$sent = false;
		try {
			$opts = array('image' => $image, 'root_pass' => $root_pass) + $runner->firstBootOptionsFor($run, $driver, $region);
			// Sealed before the call, so a crash inside it never leaves a
			// re-imaged server whose password nobody recorded.
			$provision->set('cvp_root_pass_sealed', (new SecretBox())->seal('cvp_customer_cloud_provisions.cvp_root_pass_sealed', $root_pass));
			$provision->set('cvp_install_password', 'held');
			$provision->save();
			$sent = true;
			$instance = $driver->rebuildInstance($instance_id, $opts);
		} catch (Exception $e) {
			$run->failIfLive('The re-image could not be started: ' . $e->getMessage());
			$code = (int)$e->getCode();
			$refused = !$sent || ($e instanceof CloudComputeException && $code >= 400 && $code < 500);
			if ($refused) {
				$provision->set('cvp_root_pass_sealed', $old_sealed);
				$provision->set('cvp_install_password', $old_state);
				$provision->save();
				throw new Exception('The server could not be re-imaged: ' . $e->getMessage() . ' It is as it was, and its console password is unchanged.');
			}
			throw new Exception('The provider did not answer the re-image clearly: ' . $e->getMessage() . ' If the server was re-imaged, '
				. 'its console password is the new one on record; Retry Install again once it has stopped.');
		}
		// The re-imaged server's agents ask to join with new keys.
		self::forget_machine($provision, $node, false);
		// The server and its addresses survive a re-image.
		$runner->attachServer($run, array(
			'id'   => $instance_id,
			'ip'   => (string)($instance['ip'] ?? '') ?: (string)$provision->get('cvp_instance_ip'),
			'ipv6' => (string)($instance['ipv6'] ?? '') ?: (string)$provision->get('cvp_instance_ipv6'),
		));
		$node->set('mgn_install_state', 'installing');
		$node->save();
		$provision->set('cvp_status', 'installing');
		$provision->set('cvp_error', null);
		$provision->save();
		return 'The server is being re-imaged and installs the site from a new first boot; everything that was on it is erased.';
	}

	/**
	 * The failed server's agents are forgotten, for the agents of the server
	 * installed in its place ask to join with new keys, and the keys its
	 * install printed are no longer the ones expected. When the server itself
	 * is gone ($server_gone), so are the machine's own node and the placement
	 * record at its old address, where nothing else lives on them.
	 */
	private static function forget_machine($provision, $node, bool $server_gone): void {
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		$host = $host_id ? new ManagedHost($host_id, TRUE) : null;
		$host = ($host && $host->key && !$host->get('mgh_delete_time')) ? $host : null;
		$host_node = $host ? $host->host_node() : null;
		if ($host_node && (int)$host_node->key === (int)$node->key) {
			$host_node = null;
		}
		AgentChannelEndpoint::forgetAgent($node);
		$provision->set('cvp_expected_site_key', null);
		$provision->set('cvp_expected_host_key', null);
		$provision->set('cvp_keys_captured_time', null);
		$provision->save();
		if (!$server_gone) {
			if ($host_node) {
				AgentChannelEndpoint::forgetAgent($host_node);
			}
			return;
		}
		if (!$host) {
			return;
		}
		$node->set('mgn_mgh_managed_host_id', null);
		$node->save();
		foreach (new MultiManagedNode(array('mgn_mgh_managed_host_id' => (int)$host->key, 'deleted' => false)) as $other) {
			if (!$host_node || (int)$other->key !== (int)$host_node->key) {
				return; // another site lives at that address
			}
		}
		if ($host_node) {
			$host_node->soft_delete();
		}
		$host->soft_delete();
	}

	/** The ids of the addresses kept for this provision's next server (CloudAddressCarryOver). */
	private static function kept_addresses($provision): array {
		return array_values(array_filter(array_map('trim', explode(',', (string)$provision->get('cvp_kept_address_ids'))), 'strlen'));
	}

	/**
	 * Let go of the addresses kept for $provision's next server (its node is
	 * being removed for good, so no server will take them): none is left
	 * billed. Returns '' when done or when nothing is kept, else why not.
	 * $save false for a row already deleted with its node.
	 */
	public static function let_go_of_kept_addresses($provision, bool $save = true): string {
		$kept = self::kept_addresses($provision);
		if (!$kept || trim((string)$provision->get('cvp_instance_id')) !== '') {
			return '';
		}
		try {
			$driver = self::driver_for_provision($provision);
			if (!($driver instanceof CloudAddressCarryOver)) {
				return 'its provider cannot let go of kept addresses';
			}
			$driver->letGoOfAddresses($kept);
		} catch (Exception $e) {
			return $e->getMessage();
		}
		if ($save) {
			$provision->set('cvp_kept_address_ids', null);
			$provision->set('cvp_instance_ip', null);
			$provision->set('cvp_instance_ipv6', null);
			$provision->save();
		}
		return '';
	}

	/** A domain this management node registered for the site whose address records are published, or ''. */
	private static function published_held_domain($provision, $node): string {
		if (!class_exists('MultiRegisteredDomain')) {
			return '';
		}
		$found = array();
		foreach (new MultiRegisteredDomain(array('rdm_mgn_managed_node_id' => (int)$node->key, 'deleted' => false)) as $row) {
			$found[(int)$row->key] = $row;
		}
		$item = (int)$provision->get('cvp_external_order_item_id');
		if ($item > 0) {
			foreach (new MultiRegisteredDomain(array('rdm_external_order_item_id' => $item, 'deleted' => false)) as $row) {
				$found[(int)$row->key] = $row;
			}
		}
		foreach ($found as $row) {
			if (trim((string)$row->get('rdm_dns_bootstrap_time')) !== '') {
				return (string)$row->get('rdm_domain');
			}
		}
		return '';
	}

	/**
	 * Whether the install finished: the node's install state is what a
	 * finished install leaves, which is none for a site and `copy` for a
	 * dormant copy.
	 */
	private static function installed($provision, $node): bool {
		$state = $node->get('mgn_install_state');
		if (($provision->get('cvp_install_mode') ?: 'fresh') === 'copy') {
			return $state === 'copy';
		}
		return $state === null;
	}

	/**
	 * A failed provision is not a dead end: the admin can Retry Install from
	 * the node detail page, which re-images the server with a new run. When
	 * that run finishes the NODE recovers (install_state clears) — so each
	 * tick re-checks failed provisions against their node and completes them
	 * once the node is healthy. Silent while the node is still broken: the
	 * failure was already alerted once.
	 */
	private function handle_failed_recheck($provision) {
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		if (!$node_id) {
			return 0; // failed before a node existed — nothing to recover from
		}
		$node = new ManagedNode($node_id, TRUE);
		if (!$node->key || !self::installed($provision, $node)) {
			return 0; // node gone or still broken — stay failed, no re-alert
		}
		$run = SiteRolloutPayload::runOf($provision);
		if ($run === null || (string)$run->get('sro_status') !== 'done') {
			return 0;
		}
		$this->complete($provision, $node);
		return 1;
	}

	/**
	 * The install is done: mark it, and queue the fleet seeding that waits for
	 * the node's agent.
	 */
	private function complete($provision, $node): void {
		if ($provision->get('cvp_starter_host')) {
			self::make_starter_host($provision, $node);
		}
		$provision->set('cvp_status', 'done');
		$provision->set('cvp_error',  null);
		$provision->set('cvp_fleet_seed_state', self::seeding_applies($provision) ? 'pending' : null);
		$provision->save();
	}

	/**
	 * A starter host's install finished: its host record is the starter
	 * host's. Made from the machine's own address (the instance's IPv4), its
	 * own node named as the host's agent, ManagedHost::STARTER_PLACES places (a
	 * Linode 4 GB at the starter limits), and provisioning left off: an
	 * operator turns it on from the host's Edit page once the host agent is
	 * connected and its report says its sites run on the site container engine.
	 */
	public static function make_starter_host($provision, $node): ?ManagedHost {
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_hosts_class.php'));
		$host = ManagedHost::ensure_for_node($node);
		if ($host === null) {
			return null;
		}
		// The machine is the host's own agent, saved first: until it is, the
		// tier rule reads the machine's own node as a site placed on the host.
		if ((int)$host->get('mgh_mgn_managed_node_id') === 0) {
			$host->set('mgh_mgn_managed_node_id', (int)$node->key);
			$host->save();
		}
		if ((string)$host->get('mgh_tier') !== 'starter') {
			$host->set('mgh_tier', 'starter');
		}
		if ((int)$host->get('mgh_max_sites') < 1) {
			$host->set('mgh_max_sites', ManagedHost::STARTER_PLACES);
		}
		$host->set('mgh_name', substr('Starter ' . (string)$node->get('mgn_name'), 0, 100));
		$host->set('mgh_cloud_account', (string)$node->get('mgn_cloud_account') ?: $host->get('mgh_cloud_account'));
		$host->prepare();
		$host->save();
		return $host;
	}

	// ── Fleet enrollment seeding (specs/mailbox_relay_shared_fleet.md § Follow-up) ──
	//
	// When the buyer's tier carries the fleet-slot feature, the finished site
	// gets the fleet-service settings seeded so its owner lands on a one-click
	// Enroll. It travels as the fleet_enroll primitive on the new site's own
	// agent, so it waits for that agent to pair. Best-effort — the site is up
	// either way and the owner can always enter the credentials manually — so
	// a seeding failure alerts ops but never fails the provision. Bare
	// instances have no site to seed.

	public static function seeding_applies($provision): bool {
		// A bare box has nothing to seed; a copy takes everything from its source.
		if (in_array($provision->get('cvp_install_mode') ?: 'fresh', array('bare', 'copy'), true)) {
			return false;
		}
		$seeder = PathHelper::getIncludePath('plugins/mailbox/includes/FleetProvisionSeeding.php');
		if (!is_file($seeder) || !PluginHelper::isPluginActive('mailbox')) {
			return false;
		}
		try {
			require_once($seeder);
			return FleetProvisionSeeding::applies($provision);
		} catch (\Throwable $e) {
			error_log('ProvisionCustomerCloud: fleet seeding gate failed: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * pending -> dispatched once the node's agent has paired and reports
	 * fleet_enroll; dispatched -> done | failed by the job's answer.
	 */
	private function handle_seeding($provision) {
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		$node = $node_id ? new ManagedNode($node_id, TRUE) : null;
		if (!$node || !$node->key || $node->get('mgn_delete_time')) {
			$provision->set('cvp_fleet_seed_state', 'failed');
			$provision->save();
			return 1;
		}
		require_once(PathHelper::getIncludePath('plugins/mailbox/includes/FleetProvisionSeeding.php'));

		if ($provision->get('cvp_fleet_seed_state') === 'pending') {
			if (!FleetProvisionSeeding::nodeReady($node)) {
				return 0; // the agent has not paired yet, or is older than fleet_enroll
			}
			$result = FleetProvisionSeeding::seedNode($node, $provision);
			if (!$result['ok']) {
				$this->fail_seeding($provision, $result['message']);
				return 1;
			}
			$provision->set('cvp_fleet_seed_state', 'dispatched');
			$provision->save();
			return 1;
		}

		$outcome = FleetProvisionSeeding::outcome($node);
		if ($outcome['state'] === 'pending') {
			return 0;
		}
		if ($outcome['state'] === 'seeded') {
			$provision->set('cvp_fleet_seed_state', 'done');
			$provision->save();
			error_log('ProvisionCustomerCloud: fleet enrollment seeded for provision #'
				. $provision->key . ' (' . $provision->get('cvp_domain') . ')');
			return 1;
		}
		$this->fail_seeding($provision, $outcome['message']);
		return 1;
	}

	private function fail_seeding($provision, string $message): void {
		$provision->set('cvp_fleet_seed_state', 'failed');
		$provision->save();

		$reason = 'Fleet enrollment seeding failed for ' . $provision->get('cvp_domain') . ': ' . $message;
		error_log('ProvisionCustomerCloud: ' . $reason);
		$this->errors[] = "Provision #{$provision->key}: {$reason}";
		$to = $this->resolve_alert_recipient();
		if ($to) {
			try {
				EmailSender::quickSend($to, '[customer-cloud] Fleet seeding failed: ' . $provision->get('cvp_domain'),
					"The site installed fine, but seeding its hosted-relay credentials failed.\n\n"
					. "Domain: " . $provision->get('cvp_domain') . "\n"
					. "Reason: " . $message . "\n\n"
					. "The owner can still connect manually: mint an API key for their account and "
					. "enter it with this deployment's URL on their mailbox Settings tab.\n");
			} catch (\Throwable $e) {
				error_log('ProvisionCustomerCloud: fleet seeding alert send failed: ' . $e->getMessage());
			}
		}
	}

	/**
	 * Build a driver carrying a fresh access token for the provision's linked
	 * account. Returns null (after parking the provision appropriately) when
	 * no usable grant exists.
	 */
	protected function get_driver($provision) {
		$resolved = $this->resolve_driver($provision);
		if ($resolved['driver'] !== null) {
			return $resolved['driver'];
		}
		if ($resolved['park']) {
			$this->park_for_reconnect($provision, $resolved['reason']);
		} else {
			$this->errors[] = "Provision #{$provision->key}: " . $resolved['reason'];
		}
		return null;
	}

	/**
	 * Resolve the compute driver for a provision's linked account without
	 * changing the provision: ['driver' => provider|null, 'reason' => why not,
	 * 'park' => whether the buyer has to re-grant]. get_driver() is the
	 * pipeline's view (it parks the provision); join approval uses this
	 * directly, because a refused approval must not move a provision.
	 */
	protected function resolve_driver($provision): array {
		// One of our accounts: the instance is created there with the
		// credential this node holds for that account. There is no buyer
		// grant, nothing to refresh and nothing to park for — an account not
		// held is an operator's configuration gap, not something the buyer
		// can act on, so it is reported rather than mailed to them.
		if ($provision->is_operator_hosted()) {
			$held = HeldCloudAccounts::provision_token($provision);
			if ($held['token'] === '') {
				return ['driver' => null, 'park' => false, 'reason' => $held['reason']
					. ($held['account'] === null ? ' Add a cloud account and make it the default on the Hosting tab of '
						. 'Provisioning Setup.' : '') . ' The pipeline resumes on its own once it is fixed.'];
			}
			try {
				return ['driver' => OperatorCloudAccount::driver_for($held['token'], $held['provider']), 'reason' => '', 'park' => false];
			} catch (CloudComputeException $e) {
				return ['driver' => null, 'park' => false, 'reason' => $e->getMessage()];
			}
		}

		$account_id = (int)$provision->get('cvp_cca_customer_cloud_account_id');
		$account = $account_id ? new CustomerCloudAccount($account_id, TRUE) : null;
		return self::account_driver($account);
	}

	/**
	 * The provision's driver, for the site's run to poll its server with
	 * (SiteRolloutPayload::driver). Never moves the provision: a credential
	 * that cannot be used is the provision's pipeline's to act on.
	 *
	 * @throws CloudComputeException when there is none
	 */
	public static function driver_for_provision($provision): CloudComputeProvider {
		$resolved = (new static())->resolve_driver($provision);
		if ($resolved['driver'] === null) {
			throw new CloudComputeException('No usable credential for the site\'s cloud account: ' . $resolved['reason']);
		}
		return $resolved['driver'];
	}

	/**
	 * The compute driver for a connected cloud account, refreshing its token
	 * where the provider issues refresh tokens: ['driver' => provider|null,
	 * 'reason' => why not, 'park' => whether its owner has to re-grant]. A
	 * failed refresh marks the account refresh_failed when $mark_failed: the
	 * provisioning pipeline, which then asks the owner to re-grant. A
	 * read-only caller passes false, so a passing outage at the provider
	 * never parks an account.
	 */
	public static function account_driver($account, bool $mark_failed = true): array {
		if (!$account || !$account->key || $account->get('cca_status') !== 'active') {
			return ['driver' => null, 'reason' => 'Account link missing or not active.', 'park' => true];
		}

		$token = $account->getToken();
		if ($token === null) {
			return ['driver' => null, 'reason' => 'No stored token on the account link.', 'park' => true];
		}

		$client = new OAuth2Client();
		$provider_class = OAuth2ProviderRegistry::get($account->get('cca_provider'));
		if ($provider_class === null) {
			return ['driver' => null, 'reason' => "unknown provider '{$account->get('cca_provider')}'.", 'park' => false];
		}

		try {
			$fresh = $client->ensureFresh($provider_class, $token);
		} catch (OAuth2Exception $e) {
			if ($mark_failed) {
				$account->set('cca_status', 'refresh_failed');
				$account->save();
			}
			return ['driver' => null, 'reason' => 'Token refresh failed: ' . $e->getMessage(), 'park' => true];
		}

		if ($fresh->getAccessToken() !== $token->getAccessToken()) {
			$account->storeToken($fresh);
			$account->save();
		}

		return ['driver' => ComputeDriverRegistry::driver((string)$account->get('cca_provider'), $fresh->getAccessToken()),
			'reason' => '', 'park' => false];
	}

	// ── Retiring the root password (specs/server_rollouts.md D9) ──

	/**
	 * held -> retired once every agent the install put on the machine has
	 * been admitted (or kept for the beta, BreakGlassRootAccess). A server
	 * installed from its first boot never took the password over SSH, so it
	 * is simply erased. One installed over SSH by an earlier release may
	 * still take it: its own agent turns root login off first
	 * (disable_root_login; held -> retiring), and that job's result retires
	 * it (JobResultProcessor::process_disable_root_login), or fails it
	 * (retire_failed, the password kept; re-running the job tries again).
	 */
	protected function handle_install_password($provision) {
		$state = (string)$provision->get('cvp_install_password');
		// Kept for the beta: only its holder's Retire moves it, back to held.
		// Before the node-gone check, which would mark it retire_failed while
		// the SecretBox copy that state expects is gone.
		if ($state === 'kept') {
			return 0;
		}
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		$node = $node_id ? new ManagedNode($node_id, TRUE) : null;
		if (!$node || !$node->key || $node->get('mgn_delete_time')) {
			if ($state === 'retire_failed') {
				return 0;
			}
			$this->fail_retire($provision, 'The provision\'s node no longer exists, so its agents were never seen to be admitted.');
			return 1;
		}

		if ($state === 'held') {
			$agents = self::machine_agents($provision, $node);
			if (!$agents['ready']) {
				return 0;
			}
			// Kept instead of retired while every condition holds (3.2). A keep
			// that does not hold falls back to held, never to a password left
			// in the clear, and the next pass retires it.
			if (BreakGlassRootAccess::keep_refusal($provision, $node) === null) {
				$kept = BreakGlassRootAccess::keep($provision);
				if (!$kept['kept']) {
					$this->errors[] = "Provision #{$provision->key}: " . $kept['reason'];
				}
				return 1;
			}
			if ((int)$provision->get('cvp_sro_server_rollout_id') > 0) {
				// Installed from its first boot: SSH never took it, and only the
				// provider's console would.
				$provision->set('cvp_root_pass_sealed', null);
				$provision->set('cvp_install_password', 'retired');
				$provision->set('cvp_error', null);
				$provision->save();
				return 1;
			}
			$machine = $agents['machine'];
			try {
				$job = ManagementJob::createFromBuild($machine->key, 'disable_root_login',
					JobCommandBuilder::build_disable_root_login($machine), ['provision_id' => (int)$provision->key], null);
			} catch (Exception $e) {
				$this->fail_retire($provision, 'Its agent could not be asked to turn root login off: ' . $e->getMessage());
				return 1;
			}
			$provision->set('cvp_install_password', 'retiring');
			$provision->set('cvp_error', null);
			$provision->save();
			return 1;
		}

		// retiring, or retire_failed: the newest root-login job on the machine
		// decides. A completed one has already retired it, when it worked.
		$machine = self::machine_agents($provision, $node)['machine'] ?? $node;
		$job = ManagementJob::latestForNode($machine->key, 'disable_root_login');
		if (!$job) {
			// No job was filed. A failure that said why (an agent too old for the
			// word) is asked again only once the agent can take it, so it is not
			// re-alerted every pass.
			if ($state === 'retire_failed' && !JobCommandBuilder::has_primitive($machine, 'disable_root_login')) {
				return 0;
			}
			$provision->set('cvp_install_password', 'held');
			$provision->save();
			return 1;
		}
		$status = (string)$job->get('mjb_status');
		if (!in_array($status, array('completed', 'failed', 'cancelled'), true)) {
			return 0; // waiting for the agent
		}
		if (!$job->get('mjb_result')) {
			JobResultProcessor::process($job);
		}
		$provision->load();
		if ((string)$provision->get('cvp_install_password') === 'retired') {
			return 1;
		}
		// The failure already recorded names its job; a re-run that fails
		// again is a new job and is recorded (and alerted) afresh.
		if ($state === 'retire_failed' && strpos((string)$provision->get('cvp_error'), 'job #' . $job->key . ' ') !== false) {
			return 0;
		}
		$this->fail_retire($provision, 'Root login job #' . $job->key . ' did not turn root login off: '
			. (trim((string)$job->get('mjb_error_message')) ?: 'the machine\'s sshd did not read PermitRootLogin no') . ' ');
		return 1;
	}

	/**
	 * The site admin account's first password.
	 *
	 * Long and mixed, because it is typed by nobody: the buyer reads it once,
	 * signs in with it, and the site immediately makes them choose their own
	 * (reset_admin_password.php sets usr_force_password_change). Shaped to pass
	 * an ordinary complexity rule so the install never has to argue with one.
	 */
	public static function mint_admin_password(): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$out = '';
		for ($i = 0; $i < 20; $i++) {
			$out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
		}
		return 'Jy' . $out . '!7';
	}

	/**
	 * Which agents must be admitted before the root password can go, and
	 * whether they are: ['ready' => bool, 'reason' => what is still waited
	 * for, and when ready 'machine' => the machine's own node]. The unit is
	 * the machine: a docker box runs the site's agent in the container and the
	 * host's own agent beside it, and the password is the only way to reach
	 * either until both are admitted.
	 */
	public static function machine_agents($provision, $node): array {
		$docker_mode  = $provision->get('cvp_docker_mode')  ?: 'docker';
		$install_mode = $provision->get('cvp_install_mode') ?: 'fresh';
		$required = [];
		if ($docker_mode === 'docker' && $install_mode !== 'bare') {
			$required[] = ['node' => $node, 'role' => 'the site\'s agent'];
			$host_id = (int)$node->get('mgn_mgh_managed_host_id');
			$host = $host_id ? new ManagedHost($host_id, TRUE) : null;
			$host_node = ($host && $host->key) ? $host->host_node() : null;
			if (!$host_node) {
				return ['ready' => false, 'reason' => 'waiting for the host\'s own agent to be admitted (its join names the machine as ' . $provision->host_agent_name() . ')'];
			}
			$required[] = ['node' => $host_node, 'role' => 'the host\'s own agent'];
		} else {
			$required[] = ['node' => $node, 'role' => 'the machine\'s agent'];
		}
		foreach ($required as $r) {
			if (trim((string)$r['node']->get('mgn_agent_public_key')) === '') {
				return ['ready' => false, 'reason' => 'waiting for ' . $r['role'] . ' to be admitted'];
			}
		}
		// The machine itself: the host's node on a docker box, else the node.
		return ['ready' => true, 'reason' => '', 'machine' => end($required)['node']];
	}

	/**
	 * The nodes a provision's machine may legitimately join as: its site node,
	 * and on a docker box the machine-posture node at its address (the host).
	 */
	public static function machine_node_ids($provision): array {
		$ids = [];
		$site_id = (int)$provision->get('cvp_mgn_managed_node_id');
		if ($site_id) {
			$ids[] = $site_id;
		}
		foreach ($provision->machine_addresses() as $ip) {
			foreach (new MultiManagedNode(['host' => $ip, 'deleted' => false]) as $n) {
				if (trim((string)$n->get('mgn_container_name')) === '' && trim((string)$n->get('mgn_web_root')) === '') {
					$ids[] = (int)$n->key;
				}
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * The nodes a join from a provision's machine may be approved as: the
	 * machine's own (machine_node_ids()), and each site in a container on it,
	 * whose agent reaches this plane from the machine's address.
	 */
	public static function join_node_ids($provision): array {
		$ids = self::machine_node_ids($provision);
		foreach ($provision->machine_addresses() as $ip) {
			foreach (new MultiManagedNode(['host' => $ip, 'deleted' => false]) as $n) {
				if (trim((string)$n->get('mgn_container_name')) !== '') {
					$ids[] = (int)$n->key;
				}
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * One line for the dashboard: where the install password stands.
	 */
	public static function install_password_summary($provision): string {
		$state = (string)$provision->get('cvp_install_password');
		$status = (string)$provision->get('cvp_status');
		switch ($state) {
			case 'held':
				if ($status === 'done') {
					$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
					$node = $node_id ? new ManagedNode($node_id, TRUE) : null;
					if ($node && $node->key && !$node->get('mgn_delete_time')) {
						$agents = self::machine_agents($provision, $node);
						return 'Held — ' . ($agents['ready'] ? 'retiring on the next pass' : $agents['reason']);
					}
					return 'Held — the node record is gone';
				}
				if ($status === 'failed') {
					return 'Held — kept while the install is unfinished, for the provider\'s console';
				}
				return 'Held for the install';
			case 'kept':
				$line = 'Kept for the beta (holder: '
					. BreakGlassRootAccess::holder_name((int)$provision->get('cvp_sealed_owner_user_id')) . ')';
				$node = BreakGlassRootAccess::live_node($provision);
				if ($node === null) {
					$line .= ' — the node record is gone';
				} elseif (BreakGlassRootAccess::owner_asked_off($node)) {
					$line .= ' — owner asked to remove it';
				}
				return $line;
			case 'retiring':      return 'Retiring — the machine\'s agent is turning root SSH login off';
			case 'retired':       return 'Retired';
			case 'retire_failed': return 'NOT retired — kept so the machine stays reachable; see detail';
		}
		return '—';
	}

	/**
	 * A join request from a provision's own instance address is that machine
	 * asking to be managed, and the plane created the machine — so before a
	 * human's fingerprint comparison stands alone, the claim is checked
	 * against the provider (specs/keyless_provisioning.md WP5): the instance
	 * must be running and its current address must be the join's source.
	 *
	 * Returns ['provision' => row|null, 'ok' => bool, 'reason' => string,
	 * 'instance' => provider record|null]. No provision at that address means
	 * nothing to check (ok). Never moves the provision.
	 */
	public function join_approval_check(string $source_ip, $node): array {
		$provision = CustomerCloudProvision::for_machine_address($source_ip);
		if (!$provision) {
			return ['provision' => null, 'ok' => true, 'reason' => '', 'instance' => null];
		}
		$out = ['provision' => $provision, 'ok' => false, 'reason' => '', 'instance' => null];

		// A null node means "is this the provision's machine?" only — the
		// dashboard's adoption of a provision's HOST join asks that before it
		// makes the host node.
		if ($node !== null && !in_array((int)$node->key, self::join_node_ids($provision), true)) {
			$out['reason'] = "This join comes from provision #{$provision->key}'s machine ({$provision->get('cvp_domain')}), "
				. 'but this node is neither that provision\'s site, a host record at its address, nor a site in a container on it. '
				. 'Approve it against the right node, or reject it.';
			return $out;
		}

		$resolved = $this->resolve_driver($provision);
		if ($resolved['driver'] === null) {
			$out['reason'] = "Cannot ask the provider about provision #{$provision->key}'s instance: {$resolved['reason']} "
				. 'Re-connect the cloud account at /profile/server_manager/connect_cloud, then approve.';
			return $out;
		}
		try {
			$instance = $resolved['driver']->getInstance((string)$provision->get('cvp_instance_id'));
		} catch (CloudComputeException $e) {
			$out['reason'] = "The provider could not report instance {$provision->get('cvp_instance_id')}: " . $e->getMessage();
			return $out;
		}
		$out['instance'] = $instance;
		if (($instance['status'] ?? '') !== 'running') {
			$out['reason'] = "Instance {$provision->get('cvp_instance_id')} is '" . ($instance['status'] ?? 'unknown')
				. "' at the provider, not running. A join from a machine the provider says is not running is not that machine.";
			return $out;
		}
		$reported = array_values(array_filter([
			CustomerCloudProvision::normalize_address((string)($instance['ip'] ?? '')),
			CustomerCloudProvision::normalize_address((string)($instance['ipv6'] ?? '')),
		]));
		if (!in_array(CustomerCloudProvision::normalize_address($source_ip), $reported, true)) {
			$out['reason'] = "The provider says instance {$provision->get('cvp_instance_id')} is at "
				. (implode(' / ', $reported) ?: '?') . ", but this join came from {$source_ip}.";
			return $out;
		}
		$out['ok'] = true;
		return $out;
	}

	/** retire_failed: keep the password, say why on the row, and tell ops. */
	private function fail_retire($provision, string $reason): void {
		// A server installed from its first boot never let SSH take the
		// password; only one installed over SSH by an earlier release may.
		$first_boot = (int)$provision->get('cvp_sro_server_rollout_id') > 0;
		$provision->set('cvp_install_password', 'retire_failed');
		$provision->set('cvp_error', 'Root password NOT retired — kept so the machine stays reachable. ' . $reason
			. ($first_boot ? ' It opens the server only at the provider\'s console.' : ' Re-run the root login job from its detail page to try again.'));
		$provision->save();
		$line = 'Root password not retired for ' . $provision->get('cvp_domain') . ': ' . $reason;
		error_log('ProvisionCustomerCloud: ' . $line);
		$this->errors[] = "Provision #{$provision->key}: {$line}";
		$this->notify_ops('[customer-cloud] Root password not retired: ' . $provision->get('cvp_domain'),
			($first_boot
				? "The root password of this site's server is still sealed on its provision row.\n\n"
				: "The site is up, but its server, installed over SSH by an earlier release, did not turn root SSH login off.\n\n")
			. "Domain: " . $provision->get('cvp_domain') . "\n"
			. "Instance: " . $provision->get('cvp_instance_id') . " (" . $provision->get('cvp_instance_ip') . ")\n"
			. "Reason: " . $reason . "\n\n"
			. ($first_boot
				? "SSH never takes it: the server's first boot turned password login off. It opens the server only at the provider's console.\n"
				: "The password is still sealed on the provision row, and root SSH login may still take it. "
					. "Re-run the disable_root_login job from its detail page once the cause is fixed.\n"));
	}

	/** Mail the ops address; a send failure is logged, never thrown. */
	protected function notify_ops(string $subject, string $body): void {
		$to = $this->resolve_alert_recipient();
		if (!$to) {
			return;
		}
		try {
			EmailSender::quickSend($to, $subject, $body);
		} catch (\Throwable $e) {
			error_log('ProvisionCustomerCloud: alert send failed: ' . $e->getMessage());
		}
	}

	/**
	 * Compute-API failure policy: 401 revokes the grant and parks the
	 * provision for re-connect; other 4xx (bad request/validation) are
	 * terminal; 5xx/network stay put and retry next tick.
	 * Returns 1 when the provision changed state, 0 for retry.
	 */
	private function handle_compute_failure($provision, CloudComputeException $e, $phase) {
		$code = (int)$e->getCode();
		if ($code === 401) {
			// A hosted provision has no grant to revoke and no buyer who could
			// re-grant one: the token is the operator's. Parking it at
			// pending_connect would strand it forever behind a page nobody will
			// visit. It stays where it is, says why, and resumes on its own once
			// the token is fixed — which is the only action that helps.
			if ($provision->is_operator_hosted()) {
				$account = HeldCloudAccounts::provision_account($provision);
				$reason = 'The provider rejected the credential for ' . ($account ? $account->label() : 'our cloud account')
					. ' (401) during ' . $phase . '. Replace it on the Hosting tab of Provisioning Setup; this provision resumes on its own.';
				$provision->set('cvp_error', mb_substr($reason, 0, 4000));
				$provision->save();
				$this->errors[] = "Provision #{$provision->key}: {$reason}";
				$this->notify_ops('[hosted] Cloud account credential rejected: ' . $provision->get('cvp_domain'), $reason . "\n");
				return 0;
			}
			$account_id = (int)$provision->get('cvp_cca_customer_cloud_account_id');
			if ($account_id) {
				$account = new CustomerCloudAccount($account_id, TRUE);
				if ($account->key) {
					$account->set('cca_status', 'revoked');
					$account->save();
				}
			}
			$this->park_for_reconnect($provision, 'Provider rejected the grant (401).');
			return 1;
		}
		if ($code >= 400 && $code < 500 && $code !== 429 && $phase === 'ready'
				&& !$provision->is_operator_hosted() && trim((string)$provision->get('cvp_instance_id')) === '') {
			// The buyer's own account would not make the server (its limit of
			// services, an unpaid balance, a plan it may not use). Nobody here
			// can put that right, so it is not a failure waiting on us: the
			// site waits for its buyer, who is shown the provider's words and
			// connects again once it is fixed.
			$words = trim((string)$e->provider_reason) !== '' ? trim((string)$e->provider_reason) : $e->getMessage();
			$this->park_for_reconnect($provision, CustomerCloudProvision::PROVIDER_REFUSED . $words);
			return 1;
		}
		if ($code >= 400 && $code < 500 && $code !== 429) {
			$this->alert_and_fail($provision, "Provider API error during {$phase}: " . $e->getMessage());
			return 1;
		}
		// Transient — record and retry next tick.
		$provision->set('cvp_error', mb_substr('Transient (' . $phase . '): ' . $e->getMessage(), 0, 4000));
		$provision->save();
		$this->errors[] = "Provision #{$provision->key}: transient provider error ({$phase}), will retry.";
		return 0;
	}

	/**
	 * The install credential — the sealed root password — exists for a
	 * running instance, and only for the length of its install. When a
	 * provision ends (or parks) with no instance created, there is no machine
	 * it opens — so it is released now rather than held indefinitely, which
	 * would be the shared-key defect in miniature. A provision that failed
	 * WITH a live instance keeps it: that is the WP3 recovery decision, made
	 * where the instance actually exists.
	 */
	private function release_credentials_if_no_instance($provision) {
		if (trim((string)$provision->get('cvp_instance_id')) !== '') {
			return;
		}
		if (trim((string)$provision->get('cvp_root_pass_sealed')) !== '') {
			$provision->set('cvp_root_pass_sealed', null);
		}
		$provision->set('cvp_install_password', null);
	}

	/** The provision's run, failed (its credentials erased) when it is still live. */
	private static function end_site_run($provision, string $why): void {
		$run = SiteRolloutPayload::runOf($provision);
		if ($run !== null && $run->isLive()) {
			$run->failIfLive($why);
		}
	}

	/**
	 * Park a provision back at pending_connect (the buyer must re-grant) and
	 * note why. The Connect page doubles as the re-connect page; the consumer
	 * flips it to ready again on the next grant.
	 */
	private function park_for_reconnect($provision, $reason) {
		$provision->set('cvp_status', 'pending_connect');
		$provision->set('cvp_error',  mb_substr($reason, 0, 4000));
		$this->release_credentials_if_no_instance($provision);
		$provision->save();
		// A run still waiting for its server holds the site's first password
		// for a server that may never come; the next create opens a new one.
		if (trim((string)$provision->get('cvp_instance_id')) === '') {
			self::end_site_run($provision, 'Waiting for the buyer to connect their account again: ' . $reason);
		}
		$this->errors[] = "Provision #{$provision->key}: parked for re-connect — {$reason}";

		// The buyer must act (re-grant) or the provision waits forever — tell them.
		// A site this store sold is told by the buyer notices, once, as any
		// wait for a connection is (HostingBuyerNotices); only another
		// store's site is told here (hosting_after_purchase B24).
		if ((string)$provision->get('cvp_origin') === 'buyer' && $provision->local_order_item() !== null) {
			return;
		}
		$to = trim((string)$provision->get('cvp_buyer_email'));
		if ($to === '') return;
		$connect_url = LibraryFunctions::get_absolute_url('/profile/server_manager/connect_cloud');
		$body = "Hi " . ($provision->get('cvp_buyer_name') ?: 'there') . ",\n\n"
		      . "Setting up " . $provision->get('cvp_domain') . " needs a fresh connection to your Linode account.\n"
		      . "Please reconnect here and setup will resume automatically:\n\n"
		      . $connect_url . "\n\n"
		      . "— The Get Joinery Team\n";
		try {
			EmailSender::quickSend($to, 'Action needed: reconnect your account to finish ' . $provision->get('cvp_domain'), $body);
		} catch (\Throwable $e) {
			error_log('ProvisionCustomerCloud: reconnect email send failed: ' . $e->getMessage());
		}
	}

	/**
	 * Terminal failure: record it and alert the ops address.
	 */
	protected function alert_and_fail($provision, $reason) {
		// A node still waiting for its install can be retried from its page.
		$node_id = (int)$provision->get('cvp_mgn_managed_node_id');
		if ($node_id > 0) {
			$node = new ManagedNode($node_id, TRUE);
			if ($node->key && (string)$node->get('mgn_install_state') === 'installing') {
				$node->set('mgn_install_state', 'install_failed');
				$node->save();
			}
		}
		// Release before fail()'s save so a no-instance failure carries no
		// dangling credential; a failure with a live instance keeps them (WP3 recovery).
		$this->release_credentials_if_no_instance($provision);
		$provision->fail($reason);
		$this->errors[] = "Provision #{$provision->key}: FAILED — {$reason}";

		$to = $this->resolve_alert_recipient();
		if (!$to) {
			error_log('ProvisionCustomerCloud: no alert recipient resolved for provision ' . $provision->key);
			return;
		}
		$body = "Customer-cloud provision failed.\n\n"
		      . "Domain: " . $provision->get('cvp_domain') . "\n"
		      . "Order item: " . $provision->get('cvp_external_order_item_id') . "\n"
		      . "Buyer: " . $provision->get('cvp_buyer_email') . "\n"
		      . "Instance: " . ($provision->get('cvp_instance_id') ?: 'not created') . "\n"
		      . "Reason: {$reason}\n";
		try {
			EmailSender::quickSend($to, '[customer-cloud] Provision failed: ' . $provision->get('cvp_domain'), $body);
		} catch (\Throwable $e) {
			error_log('ProvisionCustomerCloud: alert send failed: ' . $e->getMessage());
		}
	}

	/**
	 * Alert recipient fallback chain (same as RunNodeUptimeChecks):
	 * provisioning_admin_alert_email -> webmaster_email -> first superadmin.
	 */
	private function resolve_alert_recipient(): string {
		$settings = Globalvars::get_instance();
		$email = trim((string)$settings->get_setting('server_manager_provisioning_admin_alert_email'));
		if ($email !== '') return $email;

		$email = trim((string)$settings->get_setting('webmaster_email'));
		if ($email !== '') return $email;

		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$admins = new MultiUser([
			'permission_range' => [10, 10],
			'deleted'          => false,
			'not_system_users' => true,
		], ['usr_user_id' => 'ASC'], 1);
		$admins->load();
		if (count($admins) > 0) {
			$email = trim((string)$admins->get(0)->get('usr_email'));
			if ($email !== '') return $email;
		}
		return '';
	}
}
?>
