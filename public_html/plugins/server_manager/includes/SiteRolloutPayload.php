<?php
/**
 * SiteRolloutPayload - a site on a server this management node makes, as a
 * server rollout payload (specs/server_rollouts.md D9).
 *
 * ProvisionCustomerCloud decides everything about a site it provisions: the
 * order, the account and its driver, the one-layer encryption rule, the node
 * row, backups, fleet seeding, the buyer's notices. This is only how the
 * installer reaches the server: the server is created with this payload's
 * first-boot script (site_first_boot.sh), which installs the site and reports
 * in. Nothing logs in to it.
 *
 *   openRun()       the run, with every install option as a field of the
 *                   script and the site's first admin password as the one
 *                   value the server fetches once
 *   driver()        the provision's driver: a buyer's connected account or
 *                   one of ours, as the provision resolves it
 *   firstBoot()     site_first_boot.sh with the run's fields; the release it
 *                   installs is pinned by hash (pinRelease())
 *   verifyReport()  nothing beyond the token and the address but the report's
 *                   shape: the server is trusted with nothing yet
 *   complete()      what a finished install leaves on the node (its state,
 *                   its certificate wait, the container's port), the agents'
 *                   keys the install printed (for their automatic admission),
 *                   and the buyer's welcome email
 *
 * A failed run deletes nothing: the server stays for review. Nobody holds its
 * root password; the provider's console opens it after a password reset there.
 * Retry Install installs it again with a new run, re-imaging the server or
 * replacing it (ProvisionCustomerCloud::retry_install).
 *
 * A run's own values (sro_fields): provision_id, and first_boot (the script's
 * fields, none of them secret).
 *
 * @version 1.3 - the first boot is handed no BETA_ROOT_ACCESS: no root password is kept (specs/remove_emergency_root_access.md)
 * @version 1.2 - the class comment says a retry re-images or replaces the server
 * @version 1.1 - the fields are refused past FIELDS_MAX, so the first boot fits every provider's limit
 * @version 1.0
 */

class SiteRolloutPayload implements RolloutPayload {

	/** A Docker host plus a base-image build plus a site, or a whole server setup: ninety minutes. */
	const REPORT_TIMEOUT_SECONDS = 5400;
	/** The report's install lines, at most. */
	const INSTALL_LINES_MAX = 4096;

	/**
	 * The most the script's fields may come to, and the most the script may
	 * be: together, base64 and wrapped, under Hetzner's 32 KiB of user data.
	 */
	const FIELDS_MAX = 6144;
	const SCRIPT_MAX = 17000;
	/** Release archive hashes this node has worked out, by archive URL, under the run directory. */
	const RELEASE_HASH_CACHE = 'release_sha256.json';

	/** @var callable|null fn(string $stream_url, string $version): array{0:string,1:string} - test seam for pinRelease() */
	public static $release_pin = null;

	public static function key(): string {
		return 'site';
	}

	public static function label(): string {
		return 'Site';
	}

	public static function templatePath(): string {
		return PathHelper::getIncludePath('plugins/server_manager/provisioning/site_first_boot.sh');
	}

	// ------------------------------------------------------------ the run

	/**
	 * Open the run that installs $provision's server, linked from the
	 * provision (cvp_sro_server_rollout_id). It waits in awaiting_grant until
	 * the provision creates or re-images the server with its first boot.
	 * $admin_password is the site admin account's first password, handed to
	 * the server once; null installs with none.
	 *
	 * @throws InvalidArgumentException naming what cannot be installed
	 * @throws RuntimeException when the release cannot be pinned
	 */
	public static function openRun(CustomerCloudProvision $provision, ?string $admin_password, int $user_id = 0): ServerRollout {
		$fields = self::fields($provision, $admin_password !== null && $admin_password !== '');
		$run = new ServerRollout(NULL);
		$run->set('sro_payload', self::key());
		$run->set('sro_target', 'made');
		$run->set('sro_kind', 'provision');
		$run->set('sro_status', 'awaiting_grant');
		$run->set('sro_provider', substr((string)$provision->get('cvp_provider'), 0, 32));
		$run->set('sro_usr_user_id_started', $user_id > 0 ? $user_id : null);
		$run->set('sro_subject', substr((string)$provision->get('cvp_domain') ?: (string)$provision->get('cvp_slug'), 0, 255));
		$run->setFields(array('provision_id' => intval($provision->key), 'first_boot' => $fields));
		if ($admin_password !== null && $admin_password !== '') {
			$run->sealSecret($admin_password);
		}
		$run->save();
		$provision->set('cvp_sro_server_rollout_id', intval($run->key));
		$provision->save();
		return $run;
	}

	/** The provision a run installs, or null. */
	public static function provisionOf(ServerRollout $run): ?CustomerCloudProvision {
		$id = intval($run->fields()['provision_id'] ?? 0);
		if ($id <= 0) {
			return null;
		}
		$provision = new CustomerCloudProvision($id, TRUE);
		return ($provision->key && !$provision->get('cvp_delete_time')) ? $provision : null;
	}

	/** The run a provision's server is installed by, or null (none yet, or installed over SSH by an earlier release). */
	public static function runOf(CustomerCloudProvision $provision): ?ServerRollout {
		$id = intval($provision->get('cvp_sro_server_rollout_id'));
		if ($id <= 0) {
			return null;
		}
		$run = new ServerRollout($id, TRUE);
		return $run->key ? $run : null;
	}

	/**
	 * When the install of a node's site ended, UTC, or '' while it has not:
	 * the run's done time, or for a site installed over SSH by an earlier
	 * release, its install job's finish.
	 */
	public static function installEnded(int $node_id): string {
		$provision = class_exists('CustomerCloudProvision') ? CustomerCloudProvision::latest_for_node($node_id) : null;
		$run = $provision ? self::runOf($provision) : null;
		if ($run !== null) {
			return (string)$run->get('sro_status') === 'done' ? trim((string)$run->get('sro_done_time')) : '';
		}
		$job = ManagementJob::latestForNode($node_id, 'install_node');
		return $job ? trim((string)$job->get('mjb_completed_time')) : '';
	}

	// --------------------------------------------------------- the fields

	/**
	 * The script's fields for $provision: every install option, checked here
	 * so a bad one fails before anything is created. None is secret: the
	 * admin password travels through the secret call, and a recovery key and
	 * root keys are public.
	 *
	 * @throws InvalidArgumentException naming what cannot be installed
	 * @throws RuntimeException when the release cannot be pinned
	 */
	public static function fields(CustomerCloudProvision $provision, bool $fetch_password): array {
		$mode  = (string)$provision->get('cvp_install_mode') ?: 'fresh';
		$shape = (string)$provision->get('cvp_docker_mode') ?: 'docker';
		if (!in_array($shape, array('docker', 'bare-metal'), true)) {
			throw new InvalidArgumentException("A site is installed in a container (docker) or on the server itself (bare-metal), not '{$shape}'.");
		}
		if (!in_array($mode, array('fresh', 'bare', 'copy'), true)) {
			throw new InvalidArgumentException("A server is installed fresh, bare or as a copy, not '{$mode}'.");
		}
		if ($mode === 'bare' && $shape !== 'docker') {
			throw new InvalidArgumentException('A bare server is a Docker host with no site; it has no bare-metal shape.');
		}
		// The site name becomes a container name, a directory and a database
		// name on the server, so it is a shape, not an escaped string.
		$sitename = trim((string)$provision->get('cvp_sitename')) ?: trim((string)$provision->get('cvp_slug'));
		if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,49}$/', $sitename)) {
			throw new InvalidArgumentException("The site name '{$sitename}' is not a plain slug (2 to 50 lowercase letters, digits, _ and -).");
		}
		$domain = strtolower(trim((string)$provision->get('cvp_domain')));
		if ($mode !== 'bare' && ($domain === '' || !preg_match('/^[a-z0-9.-]+$/', $domain))) {
			throw new InvalidArgumentException('A site needs the domain it will answer on.');
		}

		// A dormant copy (specs/site_copy.md): bare metal only, at its source's
		// exact release, recording the source's node id and agent key.
		$copy_of = '';
		$copy_key = '';
		$copy_release = '';
		if ($mode === 'copy') {
			if ($shape !== 'bare-metal') {
				throw new InvalidArgumentException('A copy is installed on bare metal only; a container target is not supported.');
			}
			$source_id = intval($provision->get('cvp_source_node_id'));
			$source = $source_id > 0 ? new ManagedNode($source_id, TRUE) : null;
			if (!$source || !$source->key || $source->get('mgn_delete_time')) {
				throw new InvalidArgumentException('The node this copy is of no longer exists.');
			}
			$copy_key = trim((string)$source->get('mgn_agent_public_key'));
			if (!preg_match('#^[A-Za-z0-9+/]{43}=$#', $copy_key)) {
				throw new InvalidArgumentException("The copy's source '" . $source->get('mgn_slug') . "' has no agent key on record, and a copy checks every export by it.");
			}
			$copy_release = trim((string)$provision->get('cvp_release'));
			if (!preg_match('/^\d+\.\d+\.\d+$/', $copy_release)) {
				throw new InvalidArgumentException('A copy needs its source\'s release (X.Y.Z); it is installed at exactly that release.');
			}
			$copy_of = (string)intval($source->key);
		}

		// The buyer's address becomes the site's admin account: a fresh site
		// only (a bare server has no site, a copy takes its source's accounts).
		$admin_email = '';
		$first = $last = $timezone = '';
		if ($mode === 'fresh') {
			$admin_email = strtolower(trim((string)$provision->get('cvp_buyer_email')));
			if ($admin_email !== '' && (!filter_var($admin_email, FILTER_VALIDATE_EMAIL) || preg_match('/["$`\\\\\s}]/', $admin_email))) {
				throw new InvalidArgumentException("'{$admin_email}' is not an address the site's admin account can be created with.");
			}
			$buyer_id = intval($provision->get('cvp_usr_user_id'));
			if ($admin_email !== '' && $buyer_id > 0 && (string)$provision->get('cvp_origin') === 'buyer') {
				$buyer = new User($buyer_id, TRUE);
				if ($buyer->key) {
					// The owner's name and timezone: the site's first screen does
					// not greet them as "Admin" in UTC.
					$first = self::plainWords((string)$buyer->get('usr_first_name'));
					$last = self::plainWords((string)$buyer->get('usr_last_name'));
					// The new server knows only the current names (_site_init.sh drops any other).
					$timezone = LibraryFunctions::time_zone_name($buyer->get('usr_timezone'));
				}
			}
		}
		$fetch_password = $fetch_password && $admin_email !== '';

		// An encrypted data root (specs/hosted_data_promise_disk_encryption.md):
		// its break-glass copy sealed to the site's own proven key in its
		// owner's account, else to this management node's.
		$recovery_key = '';
		if ((bool)$provision->get('cvp_data_root_encrypted')) {
			$recovery_key = trim((string)$provision->get('cvp_recovery_public_key'));
			if ($recovery_key === '') {
				$recovery_key = base64_encode(BackupRecoveryKey::public_key());
			}
			if (!preg_match('#^[A-Za-z0-9+/]{1622}==$#', $recovery_key) || strlen((string)base64_decode($recovery_key, true)) !== XWing::PUBLIC_KEY_BYTES) {
				throw new InvalidArgumentException('An encrypted data root needs the recovery public key its break-glass copy is sealed to '
					. '(base64 of a 1216-byte X-Wing key).');
			}
		}

		$services_url = '';
		if (SmHosting::enabled()) {
			$services_url = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
			if (!preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#', $services_url)) {
				$services_url = '';
			}
		}
		$no_mail = $shape === 'bare-metal' && (bool)$provision->get('cvp_no_mail_server');
		// A server of its own with its own mail server receives at its own
		// domain from the start (walkthrough Q39).
		$mail_hostname = ($shape === 'bare-metal' && !$no_mail && $mode !== 'bare') ? $domain : '';

		// This management node, for the agents to join, from the webDir
		// setting. It passes the same rule as the Management Node page, so a
		// bad webDir fails here rather than as a join that never arrives.
		$webdir = (string)Globalvars::get_instance()->get_setting('webDir');
		require_once(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
		$plane_url = 'https://' . preg_replace('#^https?://#', '', rtrim($webdir, '/'));
		$refusal = admin_management_node_url_refusal($plane_url);
		if ($refusal !== null) {
			throw new InvalidArgumentException("This management node's own address ({$plane_url}) cannot be given to the server to join: {$refusal}");
		}
		// Where the server takes its release and its upgrades from: this node
		// when it publishes them, else where this node takes its own.
		$stream_url = ReleaseStream::source_for($plane_url, $copy_release);
		list($release_url, $release_sha) = self::pinRelease($stream_url, $copy_release);

		$root_keys = JobCommandBuilder::root_key_lines((string)$provision->get('cvp_root_ssh_keys'));

		$host_agent_name = $shape === 'docker' ? ($mode === 'bare' ? $sitename : $sitename . '-host') : $sitename;
		$fields = array(
			'MODE'                 => $mode,
			'SHAPE'                => $shape,
			'SITENAME'             => $sitename,
			'DOMAIN'               => $domain,
			'PORT'                 => ($shape === 'docker' && $mode !== 'bare') ? (string)(intval($provision->get('cvp_port')) ?: 8080) : '',
			'HOST_AGENT_NAME'      => $host_agent_name,
			'MANAGEMENT_NODE'      => $plane_url,
			'STREAM_URL'           => $stream_url,
			'RELEASE_URL'          => $release_url,
			'RELEASE_SHA256'       => $release_sha,
			'ADMIN_EMAIL'          => $admin_email,
			'ADMIN_FIRST_NAME'     => $first,
			'ADMIN_LAST_NAME'      => $last,
			'ADMIN_TIMEZONE'       => $timezone,
			'ADMIN_PASSWORD_FETCH' => $fetch_password ? '1' : '',
			'ENCRYPTED_DATA_ROOT'  => $recovery_key !== '' ? '1' : '',
			'RECOVERY_PUBLIC_KEY'  => $recovery_key,
			'STARTER_HOST'         => ($mode === 'bare' && (bool)$provision->get('cvp_starter_host')) ? '1' : '',
			'NO_MAIL_SERVER'       => $no_mail ? '1' : '',
			// On its buyer's own cloud account with no backups bought: this node keeps none for it.
			'NO_MANAGER_BACKUPS'   => ($shape === 'bare-metal' && ProvisionCustomerCloud::own_linode_without_bundle($provision)) ? '1' : '',
			'SERVICES_URL'         => $shape === 'bare-metal' ? $services_url : '',
			'MAIL_HOSTNAME'        => $mail_hostname,
			'COPY_OF'              => $copy_of,
			'COPY_OF_KEY'          => $copy_key,
			'OUTBOUND_FLAGS'       => trim(JobCommandBuilder::outbound_install_flags()),
			'ROOT_KEYS'            => $root_keys ? base64_encode(implode("\n", $root_keys) . "\n") : '',
		);
		// The script and its fields go to the provider whole, and Hetzner's
		// limit (32 KiB) is the smallest; there they travel base64, a third
		// larger. The script is kept under SCRIPT_MAX, the fields under this.
		$size = strlen(implode('', $fields));
		if ($size > self::FIELDS_MAX) {
			throw new InvalidArgumentException('The install options come to ' . $size . ' characters, more than the ' . self::FIELDS_MAX
				. ' a first boot can carry; the root SSH keys given are the likely cause (' . strlen($fields['ROOT_KEYS']) . ').');
		}
		return $fields;
	}

	/** A name or a timezone as the script may carry it: no character that would end its quoting, at most 32. */
	private static function plainWords(string $value): string {
		$value = (string)preg_replace('/["$`\\\\}\x00-\x1f\x7f]/', '', $value);
		return trim(mb_substr(trim($value), 0, 32));
	}

	/**
	 * The release archive the server installs, and its sha256: [url, sha256].
	 * This node's own archive when it publishes releases (hashed from disk),
	 * else the one its release stream's utils/latest_release leads to, hashed
	 * once as it is read and remembered by its address.
	 *
	 * @throws RuntimeException when no archive can be found or read
	 */
	public static function pinRelease(string $stream_url, string $version = ''): array {
		if (self::$release_pin !== null) {
			return call_user_func(self::$release_pin, $stream_url, $version);
		}
		$stream_url = rtrim($stream_url, '/');
		$own = rtrim('https://' . preg_replace('#^https?://#', '', rtrim((string)Globalvars::get_instance()->get_setting('webDir'), '/')), '/');
		if ($stream_url === $own && ReleaseStream::serves_releases($version)) {
			$static_dir = PathHelper::getSiteRoot() . '/static_files/';
			$filters = array();
			if ($version !== '' && preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $p)) {
				$filters = array('major_version' => (int)$p[1], 'minor_version' => (int)$p[2], 'patch_version' => (int)$p[3]);
			}
			foreach (new MultiUpgrade($filters, array('upg_upgrade_id' => 'DESC'), 10) as $upgrade) {
				$name = (string)$upgrade->get('upg_name');
				if ($name !== '' && basename($name) === $name && is_file($static_dir . $name)) {
					return array($stream_url . '/static_files/' . $name, (string)hash_file('sha256', $static_dir . $name));
				}
			}
			throw new RuntimeException('This management node publishes releases but has no archive on disk for '
				. ($version !== '' ? 'release ' . $version : 'its newest release') . '.');
		}
		$entry = $stream_url . '/utils/latest_release' . ($version !== '' ? '?version=' . rawurlencode($version) : '');
		$archive = self::finalUrl($entry);
		$cache = self::hashCache();
		if (isset($cache[$archive]) && preg_match('/^[0-9a-f]{64}$/', (string)$cache[$archive])) {
			return array($archive, (string)$cache[$archive]);
		}
		$sha = self::hashUrl($archive);
		$cache[$archive] = $sha;
		self::saveHashCache($cache);
		return array($archive, $sha);
	}

	/** Where a release URL leads, its redirects followed. */
	private static function finalUrl(string $url): string {
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS));
		curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$err = curl_error($ch);
		if ($code !== 200 || stripos($final, 'https://') !== 0) {
			throw new RuntimeException('The release at ' . $url . ' could not be found (HTTP ' . $code . ($err !== '' ? ', ' . $err : '') . ').');
		}
		return $final;
	}

	/** The sha256 of what a URL serves, read through once. */
	private static function hashUrl(string $url): string {
		$ctx = hash_init('sha256');
		$ch = curl_init($url);
		curl_setopt_array($ch, array(CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_WRITEFUNCTION => function ($ch, $data) use ($ctx) {
				hash_update($ctx, $data);
				return strlen($data);
			}));
		$ok = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$err = curl_error($ch);
		if ($ok === false || $code !== 200) {
			throw new RuntimeException('The release at ' . $url . ' could not be read to pin it (HTTP ' . $code . ($err !== '' ? ', ' . $err : '') . ').');
		}
		return hash_final($ctx);
	}

	private static function hashCachePath(): string {
		return PathHelper::getSiteRoot() . '/' . ServerRollout::RUN_DIR . '/' . self::RELEASE_HASH_CACHE;
	}

	private static function hashCache(): array {
		$raw = @file_get_contents(self::hashCachePath());
		$cache = $raw !== false ? json_decode($raw, true) : null;
		return is_array($cache) ? $cache : array();
	}

	private static function saveHashCache(array $cache): void {
		$path = self::hashCachePath();
		if (!is_dir(dirname($path))) {
			@mkdir(dirname($path), 0750, true);
		}
		// The newest few: one per release a server was installed from.
		@file_put_contents($path, json_encode(array_slice($cache, -20, null, true), JSON_UNESCAPED_SLASHES), LOCK_EX);
	}

	// --------------------------------------------------- the payload contract

	/** The provision's own driver: a buyer's connected account, or one of ours. */
	public function driver(ServerRollout $run): CloudComputeProvider {
		$provision = self::provisionOf($run);
		if ($provision === null) {
			throw new CloudComputeException('The site this run installs is gone.', 400);
		}
		return ProvisionCustomerCloud::driver_for_provision($provision);
	}

	public function firstBoot(ServerRollout $run): array {
		return array(
			'template' => self::templatePath(),
			'bundle'   => false,
			'fields'   => (array)($run->fields()['first_boot'] ?? array()),
		);
	}

	/** The report's shape: its install lines are text, and not more than a few. */
	public function verifyReport(ServerRollout $run, array $report, string $signature): void {
		$lines = $report['install_lines'] ?? '';
		if (!is_string($lines) || strlen($lines) > self::INSTALL_LINES_MAX + 64) {
			throw new RolloutRefused('The report\'s install lines are not what the first boot sends.');
		}
		if (self::provisionOf($run) === null) {
			throw new RolloutRefused('The site this run installs is gone.');
		}
	}

	/**
	 * The site is installed: its node leaves the installing state, awaits its
	 * certificate, takes the port the container publishes, and the agents'
	 * keys the install printed are kept for their admission. The buyer's
	 * welcome email goes out for a site sold through a store. Refused, for
	 * the server to report again, while the provision has not yet made its
	 * node (it does that on the pass after the server is running).
	 */
	public function complete(ServerRollout $run, array $report): void {
		$provision = self::provisionOf($run);
		if ($provision === null) {
			throw new RolloutRefused('The site this run installs is gone.');
		}
		$node_id = intval($provision->get('cvp_mgn_managed_node_id'));
		$node = $node_id > 0 ? new ManagedNode($node_id, TRUE) : null;
		if (!$node || !$node->key || $node->get('mgn_delete_time')) {
			throw new RolloutRefused('The management node has not recorded this server yet; report again shortly.');
		}
		$lines = str_replace("\r", '', (string)($report['install_lines'] ?? ''));

		// A dormant copy's install ends quiet, and its row stays a copy.
		$is_copy = intval($node->get('mgn_copy_of_node_id')) > 0;
		$node->set('mgn_install_state', $is_copy ? 'copy' : null);
		// A bare server has no domain to certify; a copy gets its source's
		// certificate with the export; everything else awaits its own.
		if (!$is_copy && $node->get('mgn_ssl_state') !== 'active' && !$node->get('mgn_skip_joinery_checks')) {
			$node->set('mgn_ssl_state', 'pending');
		}
		// install.sh moves off a pinned port that is busy, and prints the one it took.
		if (preg_match_all('/CONTAINER_PORT=(\d{2,5})\b/', $lines, $pm)) {
			$port = intval(end($pm[1]));
			if ($port > 0 && $port <= 65535 && $port !== intval($node->get('mgn_port'))) {
				$node->set('mgn_port', $port);
			}
		}
		$node->save();

		// The agents' keys, for the automatic approval of their joins. A miss
		// leaves those joins for a person.
		$keys = JoinAutoApproval::keys_from_install_output($lines, $provision);
		if ($keys['site'] !== null || $keys['host'] !== null) {
			$provision->set('cvp_expected_site_key', $keys['site']);
			$provision->set('cvp_expected_host_key', $keys['host']);
			$provision->set('cvp_keys_captured_time', gmdate('Y-m-d H:i:s'));
			$provision->save();
		}

		$fields = $run->fields();
		$fields['install_lines'] = mb_substr($lines, 0, self::INSTALL_LINES_MAX);
		$run->setFields($fields);
		$run->save();

		if (trim((string)$provision->get('cvp_external_order_item_id')) !== '') {
			try {
				JobResultProcessor::send_welcome_for_provision($provision, $node);
			} catch (\Throwable $e) {
				// A welcome that could not be sent must never cost the site its install.
				error_log('SiteRolloutPayload: the welcome email for ' . $provision->get('cvp_domain') . ' was not sent: ' . $e->getMessage());
			}
		}
	}

	/** A Retry Install re-images a failed install's server: nothing on it is worth keeping. */
	public function beforeRebuild(ServerRollout $run): string {
		return '';
	}

	public function minimumMemoryMb(): int {
		return 1024;
	}

	/** A failed install's server stays for review. Nobody holds its root password: the provider's console opens it after a password reset there. */
	public function deleteOnFailure(): bool {
		return false;
	}

	public function reportTimeoutSeconds(): int {
		return self::REPORT_TIMEOUT_SECONDS;
	}

	public function beforeCommandNotice(): string {
		return '';
	}

	public function addressName(ServerRollout $run): string {
		$first_boot = (array)($run->fields()['first_boot'] ?? array());
		return (string)($first_boot['DOMAIN'] ?? '');
	}

	public function handOver(ServerRollout $run, array $old): string {
		throw new RolloutRefused('A site is not moved to another server by a rollout; its Copy tab moves it.');
	}
}
