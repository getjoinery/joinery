<?php
/**
 * NodeMonitorHealth — is this node's uptime monitoring actually working?
 *
 * Distinct from whether the node is up. A node can be perfectly healthy while
 * its monitoring is dead: an api check with no credentials, or a check type
 * with nothing to probe, produces neither an up nor a down result. Those nodes
 * look identical to never-checked ones, so the failure hides.
 *
 * Every surface that reports monitoring state uses this class, so the
 * incidents, the node detail page and the uptime task cannot disagree.
 *
 * It also reports backup recovery problems on this management node
 * (backup_recovery_problems), which the dashboard shows.
 *
 * @version 1.40 - how long backups may be apart is BackupSafety::backup_gap_days(), asked by the node's schedule; a run
 *                 that does not wait for its slot (FleetBackupPolicy::is_due()) is not said to be scheduled for it
 * @version 1.39 - a node backed up from here whose clean-ups have not finished for days says so (kind uncleaned)
 * @version 1.38 - a node's run history is read without the runs that never started: a night of busy tries pushed the
 *                 failure before them out of the runs read, and the card lost its reason and its count
 * @version 1.37 - while the Fleet Backups task is off, a reported backup that never reached storage is not called the
 *                 last one that worked (nothing_landed())
 * @version 1.36 - backups that became possible again are waited for as a new node's first is (mgn_backups_resumed_time)
 * @version 1.35 - a node that reports good backups while its storage holds nothing from them says so (NOT_LANDING)
 * @version 1.34 - matches_last_commit() runs git with no optional locks, so it never writes to the checkout
 * @version 1.33 - fleet_backup_health() asks first whether the Fleet Backups task is on here: while it is paused
 *                 or off no run is sent, and the node reads as stopped at once, with reason TASK_OFF (the
 *                 publishing box took over two sites and backed up neither for two days, 2026-12-18)
 * @version 1.32 - a site we build on its buyer's own domain, installing or built, that waits for their address record
 *                 is pending, not misconfigured: it raised a monitoring incident on every new own-domain site (2026-12-15)
 * @version 1.31 - a daily backup is overdue two days and RUN_GRACE_SECONDS after the last success, not two days to the
 *                 second: one skipped night raised "Backups have stopped" for the four minutes the next night's run
 *                 took (dev.getjoinery.com, 2026-12-03)
 * @version 1.30 - a plugin or theme that cannot have its scripts verified is not the node's whole tree: classify_script_trust()
 *   leaves it to the job that asked, and unverifiable_artifact() names it (Joinerydemo, 2026-11-18)
 * @version 1.29 - local() writes UTC when no one signed in is looking: the incident pass keeps the text, and the
 *                 incident page shows it in its reader's zone
 * @version 1.28 - fleet_backup_health() names its no-recovery-key verdict with reason NO_RECOVERY_KEY, so the
 *                backups-stopped incident can give a new node time to set one up
 * @version 1.27 - an agent built without the release key is named as that, not as a node that cannot be managed (agent 1.82.0)
 * @version 1.26 - the untrusted_file health names the one-step repair and the node's own recipe (agent 1.79.0)
 * @version 1.25 - a refusal and the poll's file report are two findings, and each clears only itself: a completed
 *                job no longer clears deployment files the poll still names, and the poll's "none differ" no
 *                longer clears a refusal of a file it never checks. The poll's files get the same
 *                changed_here_after_publish() reading a refusal does, so this site's own commits are not an alarm
 * @version 1.24 - verify_state(): never verified and stale are problems a day past the node's verify interval
 *                 (FleetBackupPolicy::verify_alarm_days(), 8 days at the weekly default), not 45 and 60 days
 * @version 1.24 - note_reported_script_trust(): a node that looked at its deployment files (agent 1.71.0) names the
 *                differing ones, and its report that none differ clears an untrusted_file state it set; the
 *                health card lists the files and the repair
 * @version 1.23 - problems(), fleet_backup_problems() and script_trust_problems() are gone with the
 *                dashboard banners they fed; each condition is an incident (IncidentSource*)
 * @version 1.22 - unpublished_file also covers an edit in progress on this management node: a refused file
 *                in its checkout that the web server cannot write (changed_here_after_publish)
 * @version 1.21 - unpublished_file: on this management node, a refused file that is exactly its
 *                last commit was committed after the last publish, which re-signs it; not an alarm
 * @version 1.20 - note_reported_script_trust(): a poll's "ok" clears only an unusable manifest, never a
 *                file that does not match its release, which the poll does not check
 * @version 1.19 - fleet_backup_health() results carry a kind (failed, stopped, unverified, ok): which backup
 *                incident each belongs to (incident_triage.md WP3)
 * @version 1.18 - evaluate(): a node in an install state is not monitored and is no problem, as the
 *                 uptime task skips it (ManagedNode::is_operational())
 * @version 1.17 - backup_runs_from_here rows carry `level` and `bytes` (null when the run did not say);
 *                 backup_run_figures() words them for the Backups tab's run list
 * @version 1.16 - a skip after a pass is recognised by BackupVerifier::is_attempt_message, the one rule
 *                 the site page uses too
 * @version 1.15 - fleet_backup_health says whether the node's backups are verified restorable: a
 *                 shelf-check problem, a failed verify and a stale verify are problems in the node's
 *                 own words; never verified is information until 45 days after the first backup;
 *                 a healthy node's card carries the last verify beside the last backup
 * @version 1.14 - the trust-root check counts a management node's whole-site copy of this machine when
 *                  it is sealed to this site's own proven recovery key: the same key holder can open it
 * @version 1.13 - fleet backup outcome 'warning': the node kept a full backup a tenth the size of
 *                 its last one; the card says so with the node's own words instead of a green tick
 * @version 1.12 - note_reported_script_trust(): a node volunteers its own answer on every poll,
 *                  which is the only way to see one that is refusing with no job dispatched to it
 * @version 1.11 - script trust: classify_script_trust() tells a manifest that cannot be used from a
 *                  file that does not match it, note_script_trust() records the state on the node as
 *                  the refusal arrives, and script_trust_problems() puts it on the dashboard
 * @version 1.10 - a failed fleet backup is reported from the run history: since when it has been
 *                 failing, how many runs, when it last worked, and the reason the node gave —
 *                 backup_run_summary() over backup_runs_from_here() — with the failed job linked
 * @version 1.9 - fleet_backup_health leads with whether the node holds a verified recovery key of
 *                its own: backups seal to the node's key, read there, so a node without one will
 *                never back up and says so on the first pass instead of ageing into "never"
 * @version 1.8 - is_name_resolution_failure(): a probe that died in the monitoring host's own
 *                resolver is a statement about us, not about the node, so callers can decline
 *                to conclude instead of reporting the whole fleet down
 * @version 1.7 - fleet_backup_health cross-checks the node's claimed success against the bucket:
 *                a shelf listed after the claimed run that holds nothing new is a node whose
 *                backups are not landing, however healthy its own reports look
 * @version 1.6 - surfaces a fleet trust root whose only offsite copy (this site's own whole-site
 *                backup) does not exist yet — the implicit guarantee that replaced the signing-key
 *                escrow record is made checkable
 * @version 1.5 - backup_recovery_problems reports the one thing that can still be wrong: recovery
 *                itself is not set up. Per-node key rows are gone — a backup seals its own key as
 *                it is made, so a node holds nothing that can go missing
 * @version 1.2
 */

require_once(PathHelper::getIncludePath('plugins/server_manager/data/managed_nodes_class.php'));

class NodeMonitorHealth {

	/** Monitoring is off by choice. Not a problem. */
	const STATE_DISABLED = 'disabled';
	/** Configured, concluding, current. */
	const STATE_OK = 'ok';
	/** Enabled but can never conclude as configured — needs a human. */
	const STATE_MISCONFIGURED = 'misconfigured';
	/** Configured fine, but has not concluded in far too long. */
	const STATE_STALE = 'stale';
	/** Enabled and configured, simply not probed yet. */
	const STATE_PENDING = 'pending';

	/** A node is stale once it has not concluded in this many intervals. */
	const STALE_INTERVAL_MULTIPLE = 4;
	/** Floor for the stale window, for nodes with very short intervals. */
	const STALE_MINIMUM_SECONDS = 900;

	/** Curl error numbers, named locally so they read as themselves. */
	const CURLE_COULDNT_RESOLVE_PROXY = 5;
	const CURLE_COULDNT_RESOLVE_HOST  = 6;

	/**
	 * Lowercase fragments that identify a name-resolution failure in an error
	 * message. Covers curl's own wording (both the stock resolver and c-ares),
	 * curl's timeout-during-resolution, and getaddrinfo as PHP's socket
	 * functions report it.
	 */
	const RESOLUTION_FAILURE_MARKERS = [
		'could not resolve',
		'couldn\'t resolve',
		'resolving timed out',
		'getaddrinfo',
		'name or service not known',
		'temporary failure in name resolution',
		'domain name not found',
	];

	/**
	 * Whether a node is a site we built on its buyer's own domain that waits
	 * for the buyer's address record: installing or built, the name not one
	 * we registered and published, no certificate issued (which would prove
	 * the name reaches the server), and the name not resolving to the server.
	 * The same test Your Sites uses to show the record (profile_sites_dns_record).
	 */
	public static function awaiting_buyer_address($node): bool {
		if ((string)$node->get('mgn_ssl_state') === 'active' || !class_exists('CustomerCloudProvision')) {
			return false;
		}
		$provision = CustomerCloudProvision::latest_for_node((int)$node->key);
		if ($provision === null || $provision->is_pre_payment()
				|| !in_array((string)$provision->get('cvp_status'), array('installing', 'done'), true)) {
			return false;
		}
		// Still installing, the records are not even listed for the buyer
		// yet: waiting all the same.
		if (!ProvisionBuyerDns::applies($provision)) {
			return false;
		}
		// Once the name points here it is checked, certificate or not: a
		// certificate that fails on its own is the monitor's to report.
		$packed = @inet_pton(JobResultProcessor::dns_target_ip($node));
		if ($packed === false) {
			return false;
		}
		try {
			$domain = (string)$provision->get('cvp_domain');
			$resolved = strlen($packed) === 16 ? DnsResolver::getAaaa($domain) : DnsResolver::getA($domain);
		} catch (DnsLookupException $e) {
			return true;
		}
		foreach ($resolved as $address) {
			if (@inet_pton($address) === $packed) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Evaluate one node.
	 *
	 * @return array{state:string, label:string, detail:string, is_problem:bool}
	 */
	public static function evaluate($node): array {
		if (!$node->get('mgn_enabled') || !$node->get('mgn_uptime_enabled')) {
			return self::result(self::STATE_DISABLED, 'Monitoring off',
				'Uptime monitoring is disabled for this node.', false);
		}
		if (!ManagedNode::is_operational_from($node)) {
			return self::result(self::STATE_DISABLED, 'Not monitored',
				'This node is not a working site (' . $node->get('mgn_install_state') . '), so its uptime is not checked.', false);
		}

		// A site we built on its buyer's own domain cannot be reached by name
		// until the buyer adds its address record, which can take days; Your
		// Sites is asking them. It is waiting, not broken, until its
		// certificate is issued.
		if (self::awaiting_buyer_address($node)) {
			return self::result(self::STATE_PENDING, 'Waiting for the address record',
				'The site is built and waits for its buyer to point the domain at it (Your Sites lists the record); it is checked once its certificate is issued.', false);
		}

		// Can this check type reach anything at all, as configured?
		$target = self::describe_target($node);
		if ($target['problem'] !== '') {
			return self::result(self::STATE_MISCONFIGURED, 'Monitoring misconfigured',
				$target['problem'], true);
		}

		// A recorded reason the check could not conclude outranks staleness —
		// it is the specific cause, and staleness is only its symptom.
		$last_error = trim((string)$node->get('mgn_uptime_last_error'));
		if ($last_error !== '') {
			return self::result(self::STATE_MISCONFIGURED, 'Monitoring misconfigured',
				$last_error, true);
		}

		$conclusive = trim((string)$node->get('mgn_uptime_last_conclusive'));
		if ($conclusive === '') {
			// Never concluded. If it has been attempted, something is wrong;
			// if never attempted, it is simply waiting for the next tick.
			$attempted = trim((string)$node->get('mgn_uptime_last_check'));
			if ($attempted === '') {
				return self::result(self::STATE_PENDING, 'Not yet checked',
					'Waiting for the first uptime check.', false);
			}
			return self::result(self::STATE_MISCONFIGURED, 'Monitoring misconfigured',
				'Checks are running but have never concluded up or down.', true);
		}

		$age = time() - strtotime($conclusive . ' UTC');
		$window = self::stale_window($node);
		if ($age > $window) {
			return self::result(self::STATE_STALE, 'Monitoring stale',
				sprintf('No conclusive check for %s (expected every %s).',
					self::humanize($age), self::humanize(self::interval($node))), true);
		}

		return self::result(self::STATE_OK, 'Monitoring OK',
			sprintf('Last conclusive check %s ago.', self::humanize($age)), false);
	}

	/**
	 * What this node's check type needs in order to probe anything, and what
	 * is missing. Returns ['problem' => string] — empty problem means usable.
	 */
	public static function describe_target($node): array {
		$type = self::effective_check_type($node);

		if ($type === 'tcp_port') {
			$host = trim((string)$node->get('mgn_host'));
			$port = (int)$node->get('mgn_uptime_tcp_port');
			if ($host === '') {
				return ['problem' => 'TCP check selected but the node has no host address.'];
			}
			if ($port <= 0 || $port > 65535) {
				return ['problem' => 'TCP check selected but no valid port is set.'];
			}
			return ['problem' => ''];
		}

		if ($type === 'http_status') {
			$url = trim((string)$node->get('mgn_health_check_url'));
			if ($url === '') { $url = trim((string)$node->get('mgn_site_url')); }
			if ($url === '') {
				return ['problem' => 'HTTP check selected but the node has no site URL or health check URL.'];
			}
			return ['problem' => ''];
		}

		// api
		if (trim((string)$node->get('mgn_site_url')) === '') {
			return ['problem' => 'API check selected but the node has no site URL.'];
		}
		return ['problem' => ''];
	}

	/**
	 * Stored type, with the skip-Joinery override applied.
	 *
	 * The override exists because the api check needs a Joinery install to talk
	 * to, so a node flagged as non-Joinery can never satisfy it. It therefore
	 * redirects away from `api` only — an explicitly chosen http_status or
	 * tcp_port is a deliberate statement about how this node proves it is
	 * alive, and overriding that would silently break checks the operator
	 * configured on purpose (a mail relay has no web endpoint to fall back to).
	 */
	public static function effective_check_type($node): string {
		$stored = $node->get('mgn_uptime_check_type') ?: 'http_status';
		if ($stored === 'api' && $node->get('mgn_skip_joinery_checks')) {
			return 'http_status';
		}
		return $stored;
	}

	public static function interval($node): int {
		$i = (int)$node->get('mgn_uptime_interval_seconds');
		return $i > 0 ? $i : 300;
	}

	/**
	 * Did a probe fail because THIS machine could not turn the node's hostname
	 * into an address?
	 *
	 * A monitoring host whose resolver breaks fails every probe at once and
	 * reports the entire fleet down while every node is serving traffic
	 * normally. The probe never reached the node, so it proves nothing about
	 * it; callers treat this as inconclusive rather than as a down result.
	 *
	 * Recognised from two sources. Curl names the condition outright with
	 * CURLE_COULDNT_RESOLVE_HOST / _PROXY, but a resolver that hangs instead of
	 * answering trips the connect timeout first and arrives as a generic
	 * CURLE_OPERATION_TIMEDOUT whose only distinguishing mark is the message
	 * ("Resolving timed out after..."). Socket probes have no error number to
	 * offer at all, only getaddrinfo's text. Both are therefore matched on
	 * message as well as number; pass $errno 0 where there is none.
	 */
	public static function is_name_resolution_failure(int $errno, string $message): bool {
		if ($errno === self::CURLE_COULDNT_RESOLVE_PROXY || $errno === self::CURLE_COULDNT_RESOLVE_HOST) {
			return true;
		}
		$haystack = strtolower($message);
		foreach (self::RESOLUTION_FAILURE_MARKERS as $marker) {
			if (strpos($haystack, $marker) !== false) {
				return true;
			}
		}
		return false;
	}

	private static function stale_window($node): int {
		return max(self::STALE_MINIMUM_SECONDS,
			self::interval($node) * self::STALE_INTERVAL_MULTIPLE);
	}

	/**
	 * Backup recovery problems on this management node, for the dashboard. A
	 * backup you cannot restore is as silent as monitoring that cannot alert, so
	 * it is surfaced where the operator lands.
	 *
	 * Two things can be wrong:
	 *   - recovery was never set up, in which case no node can take an encrypted
	 *     backup at all. Per-node key problems no longer exist — each backup
	 *     seals its own key to the recovery key as it is made, so a node holds
	 *     nothing that can go missing.
	 *   - the agent signing key (the fleet trust root) exists but this site has
	 *     never completed a whole-site backup. The key's only offsite copy is
	 *     inside this site's own encrypted project archive — that is the design,
	 *     replacing the old standalone recovery record — so until one such
	 *     backup is confirmed offsite, losing this machine loses the trust root
	 *     and every fleet agent must be re-keyed by hand.
	 *
	 * The state comes from BackupRecoveryKey::setup_state(), so the dashboard,
	 * the walkthrough, and the node Backups tab cannot disagree about what is
	 * outstanding.
	 */
	public static function backup_recovery_problems(): array {
		require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));

		$setup = BackupRecoveryKey::setup_state();
		if (!$setup['is_ready']) {
			return [[
				'node'   => null,
				'slug'   => 'management-node',
				'name'   => 'Management node',
				'id'     => 0,
				'link'   => BackupRecoveryKey::SETUP_URL,
				'health' => self::result('recovery', 'Backup key recovery not set up',
					BackupRecoveryKey::outstanding_summary($setup)
					. ' Encrypted backups do not run until it is set up.', true),
			]];
		}

		$problems = [];
		if (is_file(PathHelper::getSiteRoot() . '/config/agent_signing_key')
			&& !self::has_offsite_project_backup()) {
			$problems[] = [
				'node'   => null,
				'slug'   => 'management-node',
				'name'   => 'Management node',
				'id'     => 0,
				'link'   => '/admin/admin_backups',
				'health' => self::result('recovery', 'Fleet trust root not yet backed up',
					'The agent signing key lives only in config/ on this machine. Its offsite copy is a '
					. 'whole-site backup of this machine that this site\'s recovery key can open — one this '
					. 'site made itself, or one a management node made sealed to the same key — and none '
					. 'has completed. Until one is confirmed offsite, losing this machine loses the fleet '
					. 'trust root.', true),
			];
		}
		return $problems;
	}

	/**
	 * Can the holder of this site's proven recovery key open a backup row of the
	 * given profile, sealed to the given recovery fingerprint? The site's own
	 * runs always can; a management node's copy only when it was sealed to the
	 * very key this site has proven, and never when nothing is proven here.
	 */
	public static function copy_opens_here(string $profile, string $row_fpr, string $proven_fpr): bool {
		if ($profile === BackupProfile::SITE) { return true; }
		if ($proven_fpr === '' || $row_fpr === '') { return false; }
		return hash_equals($proven_fpr, $row_fpr);
	}

	/**
	 * Is there a whole-site backup of this machine in a bucket that the holder
	 * of THIS site's recovery key can open?
	 *
	 * This site's own runs always qualify. A copy a management node took of
	 * this machine qualifies only when it was sealed to the same recovery key
	 * this site has proven possession of: the management node's runs execute as
	 * root, so they carry config/agent_signing_key, and a matching fingerprint
	 * means the person holding this site's key can open them. A copy sealed to
	 * some other party's key lives in that party's backup storage under that party's
	 * custody and is not evidence that the trust root here is recoverable.
	 */
	private static function has_offsite_project_backup(): bool {
		try {
			require_once(PathHelper::getIncludePath('data/backup_history_class.php'));
			require_once(PathHelper::getIncludePath('includes/BackupRecoveryKey.php'));
			$own = new MultiBackupHistory(
				array('type' => 'project', 'outcome' => 'success', 'offsite' => true, 'deleted' => false,
				      'profile' => BackupProfile::SITE),
				array('bkh_start_time' => 'DESC'), 1, 0);
			$own->load();
			foreach ($own as $r) { return true; }

			$proven_fpr = (string)Globalvars::get_instance()->get_setting(BackupRecoveryKey::PROOF_SETTING);
			if ($proven_fpr !== '') {
				$taken = new MultiBackupHistory(
					array('type' => 'project', 'outcome' => 'success', 'offsite' => true, 'deleted' => false,
					      'profile' => BackupProfile::MANAGER),
					array('bkh_start_time' => 'DESC'), 50, 0);
				$taken->load();
				foreach ($taken as $r) {
					if (self::copy_opens_here((string)$r->get('bkh_profile'), (string)$r->get('bkh_recovery_fpr'), $proven_fpr)) {
						return true;
					}
				}
			}
		} catch (\Throwable $e) {
			// An unreadable history must not paint a false problem row.
			error_log('NodeMonitorHealth: backup history check failed: ' . $e->getMessage());
			return true;
		}
		return false;
	}

	/**
	 * Does this refusal mean the node can no longer verify its own scripts?
	 *
	 * The agent refuses a script primitive when it cannot prove the file it is
	 * about to run as root is the file the publisher signed. Two very different
	 * things produce that refusal, and reading them as one is the mistake worth
	 * designing against:
	 *
	 *   - THE MANIFEST is missing, unsigned, unparseable, or signed by a key this
	 *     agent does not carry. Nothing is known about any file, so everything is
	 *     refused. Delivering a correct manifest fixes it.
	 *   - A FILE does not match its signed hash, or is not listed at all. The
	 *     manifest is fine and is doing its job: the file on disk is not the file
	 *     that was published. Delivering a manifest would paper over exactly the
	 *     event the check exists to catch.
	 *
	 * Returns NULL for any other refusal — a node declining a primitive it does
	 * not carry, a policy refusal — which must not colour the node red for this.
	 *
	 * Matching is on the agent's own wording. That is a coupling, and the honest
	 * failure mode of getting it wrong is a state that is not reported, never one
	 * that is reported falsely: an unmatched refusal is simply not a trust event.
	 */
	public static function classify_script_trust(string $reason): ?string {
		if ($reason === '') { return null; }

		// A modified or unlisted file. Checked FIRST: this wording also travels
		// inside a refusal that mentions verification, and mistaking it for a
		// manifest problem would recommend the one remedy that must not be
		// applied to it.
		if (stripos($reason, 'has been modified since release') !== false
			|| stripos($reason, 'does not match its signed hash') !== false
			|| stripos($reason, 'is not in the signed release manifest') !== false) {
			return 'untrusted_file';
		}

		// One plugin's or theme's scripts, not the node's. Each ships its own
		// manifest, so one that has none — or is not installed at all, which
		// the agent words the same way — leaves core and every other artifact
		// verifying. Calling that "refuses every script primitive" raised a
		// critical incident on a node that could still upgrade and back up.
		// The job that asked reports its own failure.
		if (self::unverifiable_artifact($reason) !== '') {
			return null;
		}

		// The manifest itself could not be used. Both the "no manifest at all"
		// and the "signature does not verify" wordings carry this phrase.
		if (stripos($reason, 'can be verified before running as root') !== false) {
			return 'untrusted_manifest';
		}

		return null;
	}

	/**
	 * Is this refusal the publishing site's own tree being ahead of its last
	 * publish, rather than a file nobody published?
	 *
	 * The site that signs releases runs from the tree it signs, and its live
	 * manifest is rewritten only when it publishes. A script changed in between
	 * fails its hash (or, new, is not listed) until the next publish. That is
	 * the cost of signing ahead of time and not tampering, but it produces the
	 * same refusal tampering does.
	 *
	 * So the evidence is checked, never assumed: the node must be this plane's
	 * own, this site must re-sign its own tree when it publishes, and the
	 * refused file must be one of two things.
	 *
	 * Exactly what its last commit holds: a commit made after the publish.
	 *
	 * Or a file in this site's git checkout that this process — the web server,
	 * which is what handles agent results — cannot write, nor any folder from
	 * it up to the site root, so it cannot be replaced by renaming either. The
	 * check exists because a web-layer compromise could rewrite a script the
	 * agent runs as root; a file the web user cannot reach was changed by an
	 * account on this machine. That is an edit in progress, and the agent still
	 * refuses to run it, so nothing is trusted that was not before. A tree the
	 * web user owns, as every node a release installs, keeps the alarm, and so
	 * does a process that can write the file, root included.
	 *
	 * Without git, or anything that cannot be read, the answer is no.
	 *
	 * $site_dir is for the tests; the default is this site's own root.
	 */
	public static function changed_here_after_publish($node, string $reason, ?string $site_dir = null): bool {
		return self::file_changed_here_after_publish($node, self::refused_path($reason), $site_dir);
	}

	/** changed_here_after_publish() for a tree-relative path rather than a refusal's wording. */
	public static function file_changed_here_after_publish($node, string $rel, ?string $site_dir = null): bool {
		if (!$node || !$node->is_self()) { return false; }
		if (!self::is_tree_path($rel)) { return false; }
		if ($site_dir === null) {
			$settings = Globalvars::get_instance();
			$site_dir = (string)$settings->get_setting('baseDir') . (string)$settings->get_setting('site_template');
		}
		if ($site_dir === '' || !is_dir($site_dir . '/.git') || !TreeManifestPublisher::signsItsOwnTree($site_dir)) {
			return false;
		}
		return self::matches_last_commit($site_dir, $rel) || self::beyond_this_process($site_dir, $rel);
	}

	/**
	 * The tree-relative path a file refusal names, or '' when it names none
	 * this code will hand to git: a relative path of ordinary characters, with
	 * no '..' segment.
	 */
	/**
	 * The plugin or theme a refusal says none of whose scripts can be verified
	 * (public_html/plugins/NAME or public_html/theme/NAME), or '' when the
	 * refusal is about something else. The agent says this both when the
	 * artifact ships no manifest and when it is not on the node at all.
	 */
	public static function unverifiable_artifact(string $reason): string {
		if (!preg_match('#no script from (public_html/(?:plugins|theme)/[A-Za-z0-9._-]+) can be verified before running as root#', $reason, $m)) {
			return '';
		}
		return self::is_tree_path($m[1]) ? $m[1] : '';
	}

	public static function refused_path(string $reason): string {
		if (!preg_match('/(?:has been modified since release|is not in the signed release manifest):\s*(\S+)/', $reason, $m)) {
			return '';
		}
		return self::is_tree_path($m[1]) ? $m[1] : '';
	}

	/** Is $rel a relative path of ordinary characters with no '..' segment, safe to hand to git? */
	private static function is_tree_path(string $rel): bool {
		return $rel !== '' && preg_match('#^[A-Za-z0-9._/-]+$#', $rel) && $rel[0] !== '/'
			&& !in_array('..', explode('/', $rel), true);
	}

	/** Is $rel tracked in the git checkout at $dir, and identical to its last commit? */
	public static function matches_last_commit(string $dir, string $rel): bool {
		if (!is_dir($dir . '/.git') || !is_file($dir . '/' . $rel)) { return false; }
		// The checkout belongs to whoever deployed it; the web pool may not.
		// No optional locks: a diff never tries to refresh the index of a
		// checkout this process cannot, and should not, write.
		$git = 'GIT_OPTIONAL_LOCKS=0 git -c safe.directory=' . escapeshellarg($dir) . ' -C ' . escapeshellarg($dir);
		exec($git . ' ls-files --error-unmatch -- ' . escapeshellarg($rel) . ' 2>/dev/null', $out, $tracked);
		if ($tracked !== 0) { return false; }
		exec($git . ' diff --quiet HEAD -- ' . escapeshellarg($rel) . ' 2>/dev/null', $out, $differs);
		return $differs === 0;
	}

	/**
	 * Can this process neither write $rel nor replace it — no write on the
	 * file, and none on any folder from it up to and including $dir? A path
	 * that resolves outside $dir, or does not resolve, is no.
	 */
	public static function beyond_this_process(string $dir, string $rel): bool {
		$root = realpath($dir);
		$path = realpath($dir . '/' . $rel);
		if ($root === false || $path === false || !is_file($path) || strpos($path, $root . '/') !== 0) {
			return false;
		}
		clearstatcache();
		if (is_writable($path)) { return false; }
		for ($folder = dirname($path); ; $folder = dirname($folder)) {
			if (is_writable($folder)) { return false; }
			if ($folder === $root) { return true; }
		}
	}

	/**
	 * Record what a finished job says about this node's ability to run scripts.
	 *
	 * Called on every terminal agent result, so the state is current the moment a
	 * node refuses rather than the next time somebody reads a job.
	 *
	 * CLEARING keys on the job type that refused, not on a list of which
	 * primitives are script-backed. The plane holds no such list and must not
	 * invent one — it does not get to guess a node vocabulary (the first
	 * apply_update rollout is the standing lesson). A job type that once refused
	 * here on trust grounds, completing now, is the node's own evidence that it
	 * can verify scripts again, and that evidence needs no list to read.
	 */
	public static function note_script_trust($node, $job, ?string $site_dir = null): void {
		if (!$node || !$node->key) { return; }
		$outcome = (string)$job->get('mjb_agent_outcome');
		$type    = (string)$job->get('mjb_job_type');

		if ($outcome === 'refused') {
			if (self::classify_script_trust((string)$job->get('mjb_error_message')) === null) { return; }
			$node->set('mgn_script_trust_reason', (string)$job->get('mjb_error_message'));
			$node->set('mgn_script_trust_job_type', $type);
			self::settle_script_trust($node, self::script_trust_files($node), $site_dir);
			$node->save();
			return;
		}

		if ($outcome !== 'completed') { return; }
		$current = (string)$node->get('mgn_script_trust');
		if ($current === '' || $current === 'ok') { return; }

		// Only this node's own history clears it, and only a job type that has
		// actually refused here on trust grounds. A completed ssl_probe proves
		// nothing about script verification.
		if (!self::type_ever_trust_refused((int)$node->key, $type)) { return; }

		// It clears the refusal, and only the refusal: deployment files the
		// poll still names as differing were never this job's to vouch for.
		// A script job that ran proves the manifest usable.
		if ($current === 'untrusted_manifest') {
			$node->set('mgn_script_trust', 'ok');
		}
		$node->set('mgn_script_trust_reason', '');
		$node->set('mgn_script_trust_job_type', '');
		self::settle_script_trust($node, self::script_trust_files($node), $site_dir);
		$node->save();
	}

	/** How bad each state is; the worse finding is the node's state. */
	const SCRIPT_TRUST_RANK = ['ok' => 0, 'unpublished_file' => 1, 'untrusted_file' => 2, 'untrusted_manifest' => 3];

	/**
	 * Set the state from the two findings the columns hold, the worse one
	 * winning. A refusal on record (a job type beside it) names the script the
	 * agent would not run; the poll's file list names the deployment files it
	 * found differing. Each is read as this site's own unpublished change when
	 * the evidence says so (file_changed_here_after_publish()), which is only
	 * ever on this management node's own record. Nothing on record is ok, which
	 * releases every column.
	 *
	 * An untrusted_manifest the poll reported has no finding behind it in the
	 * columns, so it stands until the poll says the manifest is usable again.
	 */
	private static function settle_script_trust($node, array $files, ?string $site_dir = null): void {
		$state = (string)$node->get('mgn_script_trust') === 'untrusted_manifest'
			&& trim((string)$node->get('mgn_script_trust_job_type')) === '' ? 'untrusted_manifest' : 'ok';

		if (trim((string)$node->get('mgn_script_trust_job_type')) !== '') {
			$reason  = (string)$node->get('mgn_script_trust_reason');
			$refused = self::classify_script_trust($reason) ?? 'ok';
			if ($refused === 'untrusted_file' && self::changed_here_after_publish($node, $reason, $site_dir)) {
				$refused = 'unpublished_file';
			}
			$state = self::worse_script_trust($state, $refused);
		}

		if ($files) {
			$found = 'unpublished_file';
			foreach ($files as $rel) {
				if (!self::file_changed_here_after_publish($node, (string)$rel, $site_dir)) {
					$found = 'untrusted_file';
					break;
				}
			}
			$state = self::worse_script_trust($state, $found);
		}

		if ($state === 'ok') {
			$node->set('mgn_script_trust', 'ok');
			$node->set('mgn_script_trust_since', null);
			$node->set('mgn_script_trust_reason', '');
			$node->set('mgn_script_trust_job_type', '');
			$node->set('mgn_script_trust_files', '');
			return;
		}
		// Keep the first sighting: how long a node has been unmanageable is
		// the number that makes it urgent, and re-stamping it on every
		// nightly refusal would report every such node as new today.
		if ((string)$node->get('mgn_script_trust') !== $state) {
			$node->set('mgn_script_trust_since', gmdate('Y-m-d H:i:s'));
		}
		$node->set('mgn_script_trust', $state);
		$node->set('mgn_script_trust_files', $files ? json_encode(array_values($files)) : '');
		// A state with no refusal behind it says plainly where it came from
		// rather than leaving the reason blank.
		if (trim((string)$node->get('mgn_script_trust_reason')) === '') {
			$node->set('mgn_script_trust_reason', $files
				? 'The node reported that these deployment files differ from its signed release: ' . implode(', ', $files) . '.'
				: 'The node reported on its poll that it cannot verify its own scripts.');
		}
	}

	private static function worse_script_trust(string $a, string $b): string {
		return (self::SCRIPT_TRUST_RANK[$a] ?? 0) >= (self::SCRIPT_TRUST_RANK[$b] ?? 0) ? $a : $b;
	}

	/**
	 * Record what a node says about itself on its poll.
	 *
	 * Distinct from note_script_trust(), which reads a refusal. This is the node
	 * volunteering the answer, which covers the case a refusal cannot: a node
	 * that is refusing but has no job dispatched to it never produces one.
	 *
	 * A node's own account of itself is the better evidence and wins, in both
	 * directions — including clearing a manifest state set from an old refusal,
	 * which is the node saying it can verify scripts again without having to be
	 * sent a job of the right type first. Only the caller decides whether it was
	 * said at all; an absent answer never reaches here.
	 *
	 * The poll looks at the manifest and at the five deployment files
	 * (ReleaseManifestSource::SELF_UPDATE_FILES), and at nothing else. An agent
	 * that checks the files names the differing ones, or sends an empty list
	 * when none differ; an older one sends no list, and its "ok" is about the
	 * manifest alone. So the poll's word clears what it looked at and nothing
	 * more: a refusal of any other script clears only when the job type that
	 * refused completes, as the poll's files clear only on its own empty list.
	 * Letting either clear the other flips the node every few minutes, opening
	 * and closing the same critical incident while the file stays modified.
	 *
	 * Does not save. The claim handler saves the node once, after folding
	 * everything the poll reported.
	 */
	public static function note_reported_script_trust($node, string $reported, ?array $files = null, ?string $site_dir = null): void {
		if (!$node || !$node->key) { return; }
		if (!in_array($reported, ['ok', 'untrusted_manifest', 'untrusted_file'], true)) { return; }

		$current = (string)$node->get('mgn_script_trust');

		if ($reported === 'untrusted_manifest') {
			if ($current !== $reported) {
				$node->set('mgn_script_trust_since', gmdate('Y-m-d H:i:s'));
				$node->set('mgn_script_trust', $reported);
			}
			// Its own report carries no wording. A reason already recorded from
			// a refusal is the more useful of the two and is kept.
			if (trim((string)$node->get('mgn_script_trust_reason')) === '') {
				$node->set('mgn_script_trust_reason', 'The node reported on its poll that it cannot verify its own scripts.');
			}
			return;
		}

		if ($reported === 'ok') {
			if ($current === 'untrusted_manifest') {
				// The manifest is usable: whatever said otherwise, refusal or
				// poll, no longer holds, and the files are looked at afresh.
				$node->set('mgn_script_trust', 'ok');
				$node->set('mgn_script_trust_reason', '');
				$node->set('mgn_script_trust_job_type', '');
				$node->set('mgn_script_trust_files', '');
				self::settle_script_trust($node, $files ?? array(), $site_dir);
				return;
			}
			// Only an agent that checks its deployment files says a list; an
			// older agent says nothing and its "ok" is about the manifest alone.
			if ($files !== array() || ($current !== 'untrusted_file' && $current !== 'unpublished_file')) { return; }
			// Every deployment file matches. That answers for a refusal of one
			// of them too; a refusal of any other script stands until its own
			// job type completes, because the poll never looked at it.
			if (in_array(self::refused_path((string)$node->get('mgn_script_trust_reason')), ReleaseManifestSource::SELF_UPDATE_FILES, true)) {
				$node->set('mgn_script_trust_reason', '');
				$node->set('mgn_script_trust_job_type', '');
			}
			self::settle_script_trust($node, array(), $site_dir);
			return;
		}

		// untrusted_file. The names, when the node gave them, are what the
		// incident lists and what the repair is offered for; an untrusted_file
		// with no names cannot be read for this site's own change.
		if ($files === null || $files === array()) {
			if ($current !== 'untrusted_manifest' && $current !== $reported) {
				$node->set('mgn_script_trust_since', gmdate('Y-m-d H:i:s'));
				$node->set('mgn_script_trust', $reported);
			}
			if (trim((string)$node->get('mgn_script_trust_reason')) === '') {
				$node->set('mgn_script_trust_reason', 'The node reported that a deployment file differs from its signed release.');
			}
			return;
		}
		self::settle_script_trust($node, $files, $site_dir);
	}

	/** The deployment files a node reported as differing from its release, or []. */
	public static function script_trust_files($node): array {
		$raw = trim((string)$node->get('mgn_script_trust_files'));
		$list = $raw === '' ? [] : json_decode($raw, true);
		if (!is_array($list)) { return []; }
		return array_values(array_intersect(array_map('strval', $list), ReleaseManifestSource::SELF_UPDATE_FILES));
	}

	/**
	 * Does this node's site run from source code? Its agent then leaves the
	 * deployment files alone, by itself and when asked, and says so by reporting
	 * its release_files recipe as not applicable (joinery-agent release_files.go).
	 * A machine with no site reports it so too: ask only about a node that named
	 * differing files (script_trust_files()).
	 */
	public static function runs_from_source($node): bool {
		return (AgentChannelEndpoint::recipes_of($node)['release_files'] ?? '') === 'not-applicable';
	}

	/** Has this job type ever refused on this node for a trust reason? */
	private static function type_ever_trust_refused(int $node_id, string $type): bool {
		if ($node_id <= 0 || $type === '') { return false; }
		$db = DbConnector::get_instance()->get_db_link();
		$sql = 'SELECT mjb_error_message FROM mjb_management_jobs
				WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_agent_outcome = ?
				ORDER BY mjb_management_job_id DESC LIMIT 50';
		$stmt = $db->prepare($sql);
		$stmt->execute([$node_id, $type, 'refused']);
		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $message) {
			if (self::classify_script_trust((string)$message) !== null) { return true; }
		}
		return false;
	}

	/**
	 * Is this refusal an agent built by hand without the release key (agent
	 * 1.82.0 says so in its refusal)? The release on the node is fine and a
	 * manifest would change nothing; the agent itself has to be replaced.
	 */
	public static function agent_lacks_release_key(string $reason): bool {
		return stripos($reason, 'agent build has no release key') !== false
			|| stripos($reason, "agent build's release key is malformed") !== false;
	}

	/** Where one node's script trust stands, phrased for someone who has to act. */
	public static function script_trust_health($node): array {
		$state = (string)$node->get('mgn_script_trust');
		if ($state !== 'untrusted_manifest' && $state !== 'untrusted_file' && $state !== 'unpublished_file') {
			return self::result('ok', 'Scripts verify', '', false);
		}

		$since = $node->get('mgn_script_trust_since');
		$for   = '';
		if ($since) {
			$age = time() - strtotime($since . ' UTC');
			if ($age > 0) { $for = ' for ' . self::humanize($age); }
		}

		$reason = trim((string)$node->get('mgn_script_trust_reason'));
		$type   = (string)$node->get('mgn_script_trust_job_type');

		if ($state === 'unpublished_file') {
			return self::result('unpublished', 'A script was changed here after the last publish' . $for,
				'This site signs its own tree when it publishes, and the differing file was changed in its '
				. 'own checkout: it is exactly its last commit, or the web server cannot write it or any '
				. 'folder above it, so an account on this machine changed it, not the site. The agent will '
				. 'not run it as root until the next publish re-signs the tree.'
				. (self::script_trust_files($node) ? ' Differing deployment files: ' . implode(', ', self::script_trust_files($node)) . '.' : '')
				. ($type !== '' ? ' First seen refusing: ' . $type . '.' : '')
				. ($reason !== '' ? ' The node said: ' . $reason : ''), false);
		}

		if ($state === 'untrusted_file') {
			$files = self::script_trust_files($node);
			return self::result('script_trust', 'A file on this node does not match the release' . $for,
				'The signed manifest is good and a file on disk does not match it, so the agent will '
				. 'not run it as root. This is not fixed by re-delivering a manifest — find out why the '
				. 'file differs before anything else.'
				. ($files && self::runs_from_source($node) ? ' Differing: ' . implode(', ', $files) . '. This site runs from source code, where these '
					. 'files may differ from the last release, so nothing puts them back.' : '')
				. ($files && !self::runs_from_source($node) ? ' Differing: ' . implode(', ', $files) . '. These are deployment files; an upgrade that stopped, '
					. 'or a rollback under a newer release\'s manifest, leaves them so. Put them all back (or Restore signed copy, one at a time) '
					. 'writes the release\'s own bytes and keeps what it replaced, and an agent from 1.79.0 does the same on its own '
					. 'within about twenty minutes (recipe release_files).' : '')
				. ($type !== '' ? ' First seen refusing: ' . $type . '.' : '')
				. ($reason !== '' ? ' The node said: ' . $reason : ''), true);
		}

		if (self::agent_lacks_release_key($reason)) {
			return self::result('script_trust', 'This node\'s agent was built without the release key' . $for,
				'With no release key it cannot check any signature, so it refuses every script '
				. 'primitive — upgrades and backups included. The release on the node is not the problem, '
				. 'and delivering a manifest changes nothing: install a released agent on the machine, '
				. 'which carries the key.'
				. ($type !== '' ? ' First seen refusing: ' . $type . '.' : '')
				. ($reason !== '' ? ' The node said: ' . $reason : ''), true);
		}

		return self::result('script_trust', 'This node can no longer be managed' . $for,
			'Its agent cannot verify the scripts it would run as root, so it refuses every script '
			. 'primitive — upgrades and backups included. It cannot repair itself through the agent, '
			. 'because the upgrade that would fix it is refused by the same check.'
			. ($type !== '' ? ' First seen refusing: ' . $type . '.' : '')
			. ($reason !== '' ? ' The node said: ' . $reason : ''), true);
	}

	/** Where one node's fleet backups stand. */
	/** A result with the incident kind it belongs to. */
	private static function kind(array $result, string $kind): array {
		$result['kind'] = $kind;
		return $result;
	}

	/**
	 * Where one node's fleet backups stand. Besides the card's state, label,
	 * detail and is_problem, 'kind' says which incident it is: failed (the last
	 * run failed), stopped (backups are not happening: the task is off, no recovery key, never,
	 * not landing, or overdue), unverified (taken, but not proven whole: a
	 * suspiciously small run, an incomplete stored backup, or verification
	 * failed, stale or never done), uncleaned (backed up, but clean-ups after
	 * the node's runs have not finished for days: said here, and no incident),
	 * or ok.
	 */
	/** fleet_backup_health()'s 'reason' for a node that holds no proven recovery key of its own. */
	const NO_RECOVERY_KEY = 'no_recovery_key';

	/** fleet_backup_health()'s 'reason' when this management node's Fleet Backups task is paused or off. */
	const TASK_OFF = 'task_off';

	/** fleet_backup_health()'s 'reason' when the node reports successes and its storage holds nothing from them. */
	const NOT_LANDING = 'not_landing';

	/** fleet_backup_health()'s 'reason' when backups are possible and the next run is waited for. */
	const NEXT_RUN_DUE = 'next_run_due';

	/** How many of a node's latest runs, skipped ones aside, backup_runs_from_here() reads unless asked for more. */
	const RUNS_READ = 60;

	/** How long the run that follows one missed night has to finish before a daily node's backups count as stopped. */
	const RUN_GRACE_SECONDS = 10800;

	public static function fleet_backup_health($node, array $policy): array {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/RecoveryKeyFleet.php'));

		$last    = $node->get('mgn_last_backup_time');
		$outcome = (string)$node->get('mgn_last_backup_outcome');

		// Asked before anything about the node. The schedule is carried out by
		// one task on this management node, and while that task is paused or
		// off no run is ever sent: a recent last backup is only how long ago
		// it stopped. Said at once, with the one place it is put right, and
		// not two days later as an overdue node.
		$task = FleetBackupPolicy::task_state();
		if ($task !== 'on') {
			$is = $task === 'paused' ? 'paused' : 'switched off';
			$r = self::kind(self::result('backups', 'Cannot be backed up: the Fleet Backups task is ' . $is . ' here',
				'This management node sends no scheduled backup to any node while its Fleet Backups task is ' . $is . '. '
				. ($task === 'paused' ? 'Resume' : 'Activate') . ' it under Admin > System > Scheduled Tasks. '
				. (!$last ? 'This node has never been backed up from here.'
					: (($good = self::last_good_backup($node)) !== null
						? 'The last backup of this node from here that worked was ' . self::humanize(time() - strtotime($good . ' UTC')) . ' ago.'
						: 'No recent backup of this node from here has worked.')), true), 'stopped');
			$r['reason'] = self::TASK_OFF;
			return $r;
		}

		// Asked first, and without a grace period. Every backup seals to the
		// recovery key the NODE holds and has proven — nothing is supplied from
		// here — so a node without one is not a node whose backups are late. It
		// is a node whose backups will never run, and it should read that way
		// from the first pass rather than as "never backed up" two days later,
		// which invites someone to wait.
		$rk = RecoveryKeyFleet::node_state($node);
		if ($rk['state'] !== 'n/a' && !RecoveryKeyFleet::has_own_key($rk)) {
			$r = self::kind(self::result('backups', 'Cannot be backed up: no verified recovery key on the node',
				RecoveryKeyFleet::blocker_summary($rk), $rk['state'] !== 'unknown'), 'stopped');
			$r['reason'] = self::NO_RECOVERY_KEY;
			return $r;
		}

		// When backups last became possible: a run already due is work under
		// way, not a backup that stopped.
		$resumed_raw = trim((string)$node->get('mgn_backups_resumed_time'));
		$resumed = $resumed_raw !== '' ? (int)strtotime($resumed_raw . ' UTC') : 0;

		// A daily node that missed one night starts its next run exactly two days
		// after its last success, and that run needs time to finish before the
		// node counts as stopped.
		$window = BackupSafety::backup_gap_days($policy['frequency']) * 86400
			+ ($policy['frequency'] === 'weekly' ? 0 : self::RUN_GRACE_SECONDS);
		// A node with no run since its newest slot does not wait for the next one.
		$slug = (string)$node->get('mgn_slug');
		$next_run = FleetBackupPolicy::next_run_text($policy, $slug);
		$next_run = !$last || strtotime($last . ' UTC') < FleetBackupPolicy::newest_slot($policy, $slug, time())
			? 'starts as soon as the node is free, and later ones are scheduled for ' . $next_run
			: 'is scheduled for ' . $next_run;

		if (!$last) {
			// Never yet, which is normal until its first run is over and a real
			// problem after that: the same wait as after any run.
			$age = max($resumed, (int)strtotime((string)$node->get('mgn_create_time') . ' UTC'));
			if ((time() - $age) < $window) {
				return self::kind(self::result('backups', 'No backup yet',
					'This node has not been backed up from here yet. Its first run ' . $next_run . '.', false), 'ok')
					+ array('reason' => self::NEXT_RUN_DUE);
			}
			return self::kind(self::result('backups', 'Never backed up',
				'This node could have been backed up for ' . ($policy['frequency'] === 'weekly' ? 'more than a week' : 'more than two days')
				. ' and no backup taken from here has ever completed.', true), 'stopped');
		}

		$age = time() - strtotime($last . ' UTC');

		if ($outcome === 'warning') {
			// The node kept the run but does not vouch for it: its files archive
			// was a tenth the size of the previous full, or smaller. Not a green
			// tick, and not "failed" either — the archive exists. Said in the
			// node's own words, which name both sizes.
			$summary = isset($node->key) && $node->key
				? self::backup_run_summary(self::backup_runs_from_here((int)$node->key))
				: self::backup_run_summary(array());
			$r = self::result('backups', 'Last backup is suspiciously small',
				'The most recent backup taken from here (' . self::humanize($age) . ' ago) completed, but '
				. ($summary['reason'] !== '' ? 'the node said: ' . $summary['reason']
					: 'its files archive was a tenth the size of the previous full, or smaller. Check it before trusting it.'),
				true);
			$r['kind'] = 'unverified';
			if (!empty($summary['job_id'])) {
				$r['job_id'] = $summary['job_id'];
			}
			return $r;
		}

		if ($outcome !== 'success') {
			// The stamp says it failed; the runs say since when, how often, and
			// why. A node whose backups have been failing for a month must not
			// read like one that failed once last night, and the reason the node
			// gave is the thing an operator needs in order to fix it.
			$summary = isset($node->key) && $node->key
				? self::backup_run_summary(self::backup_runs_from_here((int)$node->key))
				: self::backup_run_summary(array());
			$r = self::result('backups', 'Last backup failed',
				self::failed_backup_detail($summary, $age), true);
			$r['kind'] = 'failed';
			if (!empty($summary['job_id'])) {
				$r['job_id'] = $summary['job_id'];
			}
			return $r;
		}

		// Backups became possible again after that run: the next one is waited
		// for as a new node's first is, and nothing is said of the time between.
		if ($resumed > (int)strtotime($last . ' UTC') && time() - $resumed < $window) {
			return self::kind(self::result('backups', 'Next backup is scheduled',
				'Backups of this node were off or not possible until ' . self::humanize(time() - $resumed) . ' ago. The next run '
				. $next_run . '. The last one before that was '
				. self::humanize($age) . ' ago.', false), 'ok') + array('reason' => self::NEXT_RUN_DUE);
		}

		// The node's report and the bucket disagree. The storage is the one
		// witness a compromised or misconfigured node cannot talk into its
		// story, so this is the only check that catches a node lying by omission.
		if (self::nothing_landed($node)) {
			$r = self::kind(self::result('backups', 'Backups are not landing',
				'This node reports its backups succeeding, but its backup storage was listed '
				. self::humanize(time() - strtotime($node->get('mgn_backup_shelf_checked_time') . ' UTC')) . ' ago and nothing has actually arrived since the '
				. 'run it reported. The archive either never uploaded or went somewhere else.', true), 'stopped');
			$r['reason'] = self::NOT_LANDING;
			return $r;
		}

		if ($age > $window) {
			return self::kind(self::result('backups', 'Backups have stopped',
				'The last successful backup from here was ' . self::humanize($age) . ' ago, which is longer '
				. 'than this node\'s schedule allows for.', true), 'stopped');
		}

		// Backed up. Whether it is VERIFIED restorable is the next question,
		// and it has four answers — see verify_state().
		$verify = self::verify_state($node, $policy);
		if ($verify['is_problem']) {
			return self::kind(self::result('backups', $verify['label'], $verify['detail'], true), 'unverified');
		}
		$newest = isset($node->key) && $node->key ? self::backup_runs_from_here((int)$node->key, 1) : array();
		if (($newest[0]['cleanup'] ?? '') !== '') {
			return self::kind(self::result('backups', 'Backed up, but clearing away what is past its time does not finish',
				'Last backup ' . self::humanize($age) . ' ago. Not finished on this node: ' . $newest[0]['cleanup'] . '. '
				. BackupCleanup::MEANWHILE, true), 'uncleaned');
		}
		return self::kind(self::result('backups', 'Backed up',
			'Last backup ' . self::humanize($age) . ' ago. ' . $verify['detail'], false), 'ok');
	}

	/**
	 * Is this node's backup verified restorable, and what to say about it.
	 *
	 * Four answers, in the order they are checked:
	 *
	 *   shelf problem   the fleet pass's backup storage check found a backup on the
	 *                   shelf that is not whole (an artifact missing or short,
	 *                   a manifest with no envelope). A problem, in the pass's
	 *                   words — this is the one a level 2 would fail on.
	 *   verify failed   the node opened its newest backup and could not read it
	 *                   to the end, or a rehearsal did not restore. A problem,
	 *                   in the node's own words, surfaced exactly like a failed
	 *                   backup and never acted on automatically.
	 *   stale           the last pass is older than the node's schedule allows
	 *                   (FleetBackupPolicy::verify_alarm_days()). A
	 *                   problem: the schedule should have verified again by now,
	 *                   and retention is keeping every backup since that pass.
	 *   never           information for the same number of days after the
	 *                   first backup from here, a problem after that.
	 *
	 * A verify that was SKIPPED (not enough disk, a busy machine) stamps only
	 * the message, so the last real result still stands and the skip's reason
	 * rides beside it.
	 *
	 * $first_backup is when the node was first backed up from here, as a
	 * timestamp; left null it is read from the job history (first_backup_time).
	 *
	 * @return array{is_problem:bool,label:string,detail:string}
	 */
	public static function verify_state($node, array $policy, $first_backup = null): array {
		$shelf = trim((string)$node->get('mgn_backup_shelf_problem'));
		if ($shelf !== '') {
			return array('is_problem' => true, 'label' => 'A stored backup is incomplete',
				'detail' => 'The last listing of this node\'s backup storage found ' . $shelf
					. '. A restore that reached that backup would stop there.');
		}

		$time_raw = trim((string)$node->get('mgn_backup_verify_time'));
		$time     = ($time_raw !== '') ? strtotime($time_raw . ' UTC') : false;
		$outcome  = (string)$node->get('mgn_backup_verify_outcome');
		$level    = (int)$node->get('mgn_backup_verify_level');
		$message  = trim((string)$node->get('mgn_backup_verify_message'));
		$level_words = BackupVerifier::level_name($level) ?: 'verified';

		if ($time === false) {
			$first = ($first_backup === null) ? self::first_backup_time($node) : $first_backup;
			$alarm_days = FleetBackupPolicy::verify_alarm_days($policy);
			$grace = $alarm_days * 86400;
			$every = (int)($policy['verify_every_days'] ?? 0);
			if ($every <= 0) {
				return array('is_problem' => false, 'label' => 'Not verified',
					'detail' => 'Not verified restorable: verification is switched off for this node.'
						. ($message !== '' ? ' ' . $message : ''));
			}
			if ($first !== false && (time() - $first) > $grace) {
				return array('is_problem' => true, 'label' => 'Backups never verified restorable',
					'detail' => 'This node has been backed up from here for more than '
						. $alarm_days . ' days and no backup has ever been '
						. 'opened and read to prove it restorable.' . ($message !== '' ? ' Last attempt: ' . $message : ''));
			}
			return array('is_problem' => false, 'label' => 'Not yet verified',
				'detail' => 'Not yet verified restorable; the newest backup will be opened and read on schedule.'
					. ($message !== '' ? ' ' . $message : ''));
		}

		$since = time() - $time;
		if ($outcome !== 'pass') {
			return array('is_problem' => true, 'label' => 'Backup verification failed',
				'detail' => 'The newest backup was ' . $level_words . ' ' . self::humanize($since)
					. ' ago and did not prove restorable. The node said: '
					. ($message !== '' ? $message : 'no reason given')
					. ' Nothing is retried automatically; verify again from the Backups tab once the cause is fixed.');
		}
		$alarm_days = FleetBackupPolicy::verify_alarm_days($policy);
		if ($alarm_days > 0 && $since > $alarm_days * 86400) {
			return array('is_problem' => true, 'label' => 'Backup verification is stale',
				'detail' => 'The last backup verified restorable (' . $level_words . ') was '
					. self::humanize($since) . ' ago, longer than ' . $alarm_days
					. ' days; the schedule should have verified again by now. Every backup since then is kept '
					. 'until a newer one passes.');
		}
		return array('is_problem' => false, 'label' => 'Verified restorable',
			'detail' => 'Verified restorable ' . self::humanize($since) . ' ago (' . $level_words . ').'
				. (BackupVerifier::is_attempt_message($message) ? ' Since then: ' . $message : ''));
	}

	/**
	 * When this node was first backed up from here, as a timestamp, or false.
	 * The oldest successful run in the job history when there is one; a
	 * stand-in node with no key falls back to the last backup stamp, which is
	 * at least as recent as the first.
	 */
	private static function first_backup_time($node) {
		$oldest = false;
		if (isset($node->key) && $node->key) {
			foreach (self::backup_runs_from_here((int)$node->key, 400) as $row) {
				if (($row['outcome'] ?? '') === 'success' && !empty($row['time'])) {
					$ts = strtotime($row['time'] . ' UTC');
					if ($ts !== false) { $oldest = $ts; }   // rows are newest first
				}
			}
		}
		if ($oldest === false) {
			$last = trim((string)$node->get('mgn_last_backup_time'));
			$oldest = ($last !== '') ? strtotime($last . ' UTC') : false;
		}
		return $oldest;
	}

	/** The sentence the card shows for a failing fleet backup, from the run summary. */
	private static function failed_backup_detail(array $summary, $age): string {
		if ($summary['failures'] === 0) {
			return 'The most recent backup taken from here failed (' . self::humanize($age) . ' ago).';
		}
		if ($summary['failures'] === 1) {
			$text = 'The most recent backup taken from here failed (' . self::humanize($age) . ' ago).';
		} else {
			$text = 'Every backup taken from here since ' . self::local($summary['since']) . ' has failed ('
				. $summary['failures'] . ' runs).';
		}
		$text .= $summary['last_success'] !== null
			? ' The last one that worked was ' . self::local($summary['last_success']) . ' ('
				. self::humanize(time() - strtotime($summary['last_success'] . ' UTC')) . ' ago).'
			: (($summary['read'] ?? 0) >= self::RUNS_READ
				? ' None of the last ' . self::RUNS_READ . ' runs worked.'
				: ' None taken from here has ever worked.');
		if ($summary['reason'] !== '') {
			$text .= ' The node said: ' . $summary['reason'];
		}
		return $text;
	}

	/**
	 * A stored UTC time for a person: in the viewer's timezone when someone
	 * signed in is looking, the way the rest of the admin shows one. With no
	 * viewer (the scheduled pass that files incidents), in UTC: the text is
	 * kept and read later by whoever opens it, and the incident page shows
	 * it in that reader's zone (IncidentViews::localize_times).
	 */
	private static function local(string $utc): string {
		$session = SessionControl::get_instance();
		if (!$session->get_user_id()) {
			$t = strtotime($utc . ' UTC');
			return $t === false ? $utc : gmdate('Y-m-d H:i', $t) . ' UTC';
		}
		return LibraryFunctions::convert_time($utc, 'UTC', $session->get_timezone(), 'M j, Y g:i A T');
	}

	/**
	 * This management node's backup runs of one node, newest first, as the
	 * rows backup_run_summary() reads: id, outcome, time, message; and what the
	 * run printed of itself: level, bytes, cleanup.
	 *
	 * Read from the job table rather than the node's stamp because the stamp
	 * holds one outcome and the question is a history. Each row's outcome is
	 * what process_backup_run recorded — 'success', 'skipped', or a failure —
	 * and a terminal job the sweep has not read yet has no outcome at all.
	 *
	 * Runs that were skipped are left out unless $with_skipped asks for them:
	 * they say nothing about whether backups work, and one busy night makes
	 * two dozen of them, which would fill $limit in place of the runs that do.
	 */
	public static function backup_runs_from_here(int $node_id, int $limit = self::RUNS_READ, bool $with_skipped = false): array {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			'SELECT mjb_management_job_id, mjb_status, mjb_result, mjb_error_message, mjb_completed_time, mjb_create_time '
			. 'FROM mjb_management_jobs '
			. 'WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ? AND mjb_delete_time IS NULL '
			. "AND mjb_status IN ('completed', 'failed') "
			. ($with_skipped ? '' : "AND mjb_result->>'backup_status' IS DISTINCT FROM 'skipped' ")
			. 'ORDER BY mjb_management_job_id DESC LIMIT ' . (int)$limit
		);
		$q->execute(array($node_id, 'backup_run'));
		$rows = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$result = is_string($row['mjb_result']) ? json_decode($row['mjb_result'], true) : $row['mjb_result'];
			$outcome = is_array($result) && isset($result['backup_status']) ? (string)$result['backup_status'] : '';
			$message = is_array($result) && !empty($result['message'])
				? (string)$result['message'] : trim((string)$row['mjb_error_message']);
			$time = (string)($row['mjb_completed_time'] ?: $row['mjb_create_time']);
			$rows[] = array(
				'id'      => (int)$row['mjb_management_job_id'],
				'outcome' => $outcome,
				'time'    => preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $time, $m) ? $m[1] : $time,
				'message' => $message,
				'level'   => (is_array($result) && isset($result['level'])) ? (int)$result['level'] : null,
				'bytes'   => (is_array($result) && isset($result['bytes'])) ? (int)$result['bytes'] : null,
				'cleanup' => is_array($result) ? (string)($result['cleanup'] ?? '') : '',
			);
		}
		return $rows;
	}

	/**
	 * A run's level and size as the run list shows them — "Full, 5.8 GB",
	 * "Incremental, 41 MB" — or '' when the run printed neither (a failure,
	 * or a node whose runner predates the lines). Pure.
	 */
	public static function backup_run_figures(array $row): string {
		$parts = array();
		if (isset($row['level']) && $row['level'] !== null) {
			$parts[] = ((int)$row['level'] === 0) ? 'Full' : 'Incremental';
		}
		if (isset($row['bytes']) && $row['bytes'] !== null) {
			$parts[] = BackupChainListHelper::format_size((int)$row['bytes']);
		}
		return implode(', ', $parts);
	}

	/**
	 * What a run history says about the current failure, pure so it can be
	 * asserted directly:
	 *
	 *   failures     consecutive failed runs since the last success
	 *   since        start of the oldest of those runs
	 *   last_success time of the newest run that worked, or null
	 *   reason       the newest failed run's message
	 *   job_id       that run's job, for the link
	 *   read         how many rows were given
	 *
	 * Rows are newest first. 'skipped' runs and rows with no outcome (a job the
	 * sweep has not read) are neither success nor failure and are stepped over;
	 * everything else that is not 'success' is a failure, which is exactly how
	 * the node stamp reads them.
	 */
	public static function backup_run_summary(array $rows): array {
		$summary = array('failures' => 0, 'since' => null, 'last_success' => null, 'reason' => '', 'job_id' => null, 'read' => count($rows));
		foreach ($rows as $row) {
			$outcome = (string)($row['outcome'] ?? '');
			if ($outcome === '' || $outcome === 'skipped') continue;
			if ($outcome === 'success') {
				$summary['last_success'] = (string)$row['time'];
				break;
			}
			$summary['failures']++;
			$summary['since'] = (string)$row['time'];
			if ($summary['job_id'] === null) {
				$summary['job_id'] = (int)$row['id'];
				$summary['reason'] = trim((string)($row['message'] ?? ''));
			}
		}
		return $summary;
	}

	/**
	 * Whether this node's backup storage, listed from here with this management
	 * node's own credential after the node's last run, holds nothing written
	 * since that run. An hour of slack absorbs clock skew between the node and
	 * the storage provider. No listing since the run: false, nothing is known.
	 */
	private static function nothing_landed($node): bool {
		// Empty columns stay false: strtotime(' UTC') on a bare timezone reads
		// as "now", which would make an empty backup storage look freshly written to.
		$at = function (string $column) use ($node) {
			$raw = trim((string)$node->get($column));
			return $raw !== '' ? strtotime($raw . ' UTC') : false;
		};
		$ran     = $at('mgn_last_backup_time');
		$checked = $at('mgn_backup_shelf_checked_time');
		$newest  = $at('mgn_backup_shelf_newest_time');
		return $ran !== false && $checked !== false && $checked > $ran
			&& ($newest === false || $newest < $ran - 3600);
	}

	/**
	 * When this node was last backed up from here for certain, or null. Its
	 * stamp (mgn_last_backup_time) is the last RUN, good or bad, so it answers
	 * only when that run succeeded; otherwise the run history does. A success
	 * the node reported and its storage does not hold is no backup.
	 */
	public static function last_good_backup($node, ?array $rows = null): ?string {
		if ((string)$node->get('mgn_last_backup_outcome') === 'success') {
			return self::nothing_landed($node) ? null : (trim((string)$node->get('mgn_last_backup_time')) ?: null);
		}
		$rows = $rows ?? (isset($node->key) && $node->key ? self::backup_runs_from_here((int)$node->key) : array());
		return self::backup_run_summary($rows)['last_success'];
	}

	private static function result($state, $label, $detail, $is_problem): array {
		return ['state' => $state, 'label' => $label, 'detail' => $detail, 'is_problem' => $is_problem];
	}

	/** Rough, readable duration. Public because the node page formats a probed
	 *  machine's service uptime with it, and two spellings of 'up 34 days' on one
	 *  page is how they drift. */
	public static function humanize($seconds): string {
		$seconds = (int)$seconds;
		if ($seconds < 90)    return $seconds . 's';
		if ($seconds < 5400)  return round($seconds / 60) . ' min';
		if ($seconds < 172800) return round($seconds / 3600) . ' hr';
		return round($seconds / 86400) . ' days';
	}
}
