<?php
/**
 * ServerRollout - one run that puts something on a server and hears back that
 * it is ready (specs/server_rollouts.md D1, D2).
 *
 * A run joins a target and a payload:
 *
 *   target   made     a server this site creates at a provider, through the
 *                     provider's driver (ComputeDriverRegistry)
 *            brought  a server the owner already has, set up by one command
 *                     the owner runs on it (specs/server_rollouts.md D4)
 *   payload  what goes on it, by its RolloutPayloadRegistry key
 *
 * Two kinds:
 *   provision  create a server and put the payload on it
 *   upgrade    re-image a server an earlier run made, keeping its address,
 *              after the payload says it may (beforeRebuild)
 *
 * Status flow (ServerRolloutRunner moves it):
 *   awaiting_grant  opened; waiting for a provider credential for this one act
 *   waiting         BROUGHT: the command is shown; no server has called yet
 *   confirming      BROUGHT: a server has called with the code; waiting for
 *                   the owner to confirm its address on the page
 *   ready           a credential is held; nothing created yet
 *   creating        one worker has claimed the run and is creating the server
 *   draining        UPGRADE: waiting for the payload to allow the re-image
 *   rebuilding      UPGRADE: cleared for the re-image
 *   reimaging       UPGRADE: one worker has claimed the re-image and is asking
 *                   the provider for it
 *   booting       created or re-imaged; waiting for running and an address
 *   provisioning    the server is building itself and will report in
 *   switching       UPGRADE by swap: the new server is believed; draining the
 *                   old one and swapping the two servers' addresses
 *   handing_over    UPGRADE by rename: the feature runs on the new server;
 *                   waiting for the name to move and the old one to empty
 *   done | failed   terminal. Both erase the provider token, the run token,
 *                   the one-time secret and the bundle copy.
 *
 * Grant-per-act custody: a pasted provider token, the one-time run token the
 * first-boot script presents, and the one value the server fetches once (a
 * first admin password, say) live SecretBox-sealed on the row only while the
 * run is live. A run that uses an account this site already holds records
 * the account's id instead of a token (sro_cloud_account_id).
 *
 * Every status move is a conditional update (moveStatus, failIfLive,
 * claimReport): a copy read before another worker or the server's own report
 * moved the run can never move it back, and save() writes only the columns a
 * copy changed, so it never writes the status at all.
 *
 * @version 1.7 - addressPlan(): a server's name at its own address, shared by a name move and a relay's first address
 * @version 1.6 - copyAgentKit() copies a kit packed once per set of agent files instead of packing it for every run
 * @version 1.5 - nameMovePlan(): the records an update by name move waits on, for the page's publish box
 * @version 1.4 - a brought target (D4): waiting and confirming, the code, the servers seen, the link value, the
 *                rerun update path
 * @version 1.3 - an update that replaces the server: sro_update_path, sro_replaces_*, sro_report, sro_switch_step,
 *                the switching and handing_over states (specs/server_rollouts.md D3a)
 * @version 1.2 - sro_report_claim_time: the guard against timing out a report being completed reads when it was
 *                claimed; a server may report while its re-image's answer is pending (reviewer2 W11, N1)
 * @version 1.1 - status moves are conditional updates; sro_status_time is the timeout clock; the reimaging
 *                claim; the report claims the token before the payload completes (reviewer2 W3, W4)
 * @version 1.0
 */

class ServerRolloutException extends SystemBaseException {}

class ServerRollout extends SystemBase {
	public static $prefix = 'sro';
	public static $tablename = 'sro_server_rollouts';
	public static $access_class = 'config';
	public static $pkey_column = 'sro_server_rollout_id';

	/** Where a run's bundle and agent kit copies live, under the site root. */
	const RUN_DIR = 'cache/server_rollouts';

	/** What the agent kit carries, from the deployment's agent_dist. */
	const AGENT_KIT_FILES = array('manifest.json', 'joinery-agent-linux-amd64.gz', 'joinery-agent-linux-arm64.gz', 'RELEASE_STATEMENT');

	const STATUSES = array('awaiting_grant', 'ready', 'creating', 'draining', 'rebuilding', 'reimaging', 'booting', 'provisioning',
		'switching', 'handing_over', 'waiting', 'confirming', 'done', 'failed');

	/** A brought server's command: how long its code lives, and how many servers seen calling with it are kept. */
	const BROUGHT_CODE_SECONDS = 7200;
	const SEEN_ADDRESSES_MAX = 5;

	/**
	 * The statuses in which the server may call back and report: booting and
	 * provisioning, and reimaging, whose server and addresses are known even
	 * when the provider's answer to the re-image was lost.
	 */
	const REPORTING = array('reimaging', 'booting', 'provisioning');

	/** A report claimed this long ago whose completion never finished no longer holds off a timeout. */
	const REPORT_CLAIM_MINUTES = 60;

	protected static $foreign_key_actions = array(
		'sro_usr_user_id_started' => array('action' => 'null'),
	);

	public static $field_specifications = array(
		'sro_server_rollout_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		// The payload's RolloutPayloadRegistry key.
		'sro_payload'         => array('type'=>'varchar(40)', 'is_nullable'=>false),
		'sro_target'          => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'made', 'allowed_values'=>array('made', 'brought')),
		'sro_kind'            => array('type'=>'varchar(10)', 'is_nullable'=>false, 'default'=>'provision', 'allowed_values'=>array('provision', 'upgrade')),
		'sro_status'          => array('type'=>'varchar(20)', 'is_nullable'=>false, 'default'=>'awaiting_grant'),
		// When the status last moved: the clock every timeout reads. Stamped
		// only by a status move (moveStatus, failIfLive), never by a save, so a
		// retried provider call or a fetch does not restart a window.
		'sro_status_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
		// What the payload names the server: shown in the provider's console
		// (the instance label) and on pages.
		'sro_subject'         => array('type'=>'varchar(255)'),
		// The payload's own values, JSON. No secret goes in it: the one value a
		// server fetches once is sro_sealed_secret.
		'sro_fields'          => array('type'=>'text'),
		// A made target: the provider, and where the credential comes from.
		'sro_provider'        => array('type'=>'varchar(32)'),
		'sro_cloud_account_id'=> array('type'=>'int8'),
		'sro_sealed_token'    => array('type'=>'text'),
		'sro_region'          => array('type'=>'varchar(50)'),
		'sro_instance_type'   => array('type'=>'varchar(50)'),
		'sro_instance_id'     => array('type'=>'varchar(50)'),
		// The server's public addresses, as the provider gave them. A report
		// and a secret fetch are believed only from one of these.
		'sro_instance_ip'     => array('type'=>'varchar(64)'),
		'sro_instance_ipv6'   => array('type'=>'varchar(64)'),
		// The one-time run token the first-boot script presents, sealed; when
		// it stops being valid; whether the report spent it.
		'sro_sealed_run_token'=> array('type'=>'text'),
		'sro_run_token_expires'=> array('type'=>'timestamp(6)'),
		'sro_run_token_spent' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// When a report claimed the token (claimReport); cleared when it is
		// given back. A run whose report was claimed less than
		// REPORT_CLAIM_MINUTES ago is not timed out: it is being completed.
		'sro_report_claim_time' => array('type'=>'timestamp(6)'),
		// The one value the `secret` call hands over, once.
		'sro_sealed_secret'   => array('type'=>'text'),
		'sro_bundle_sha256'   => array('type'=>'varchar(64)'),
		'sro_agent_sha256'    => array('type'=>'varchar(64)'),
		// An update: how the server is replaced (D3a): reimage in place, or a
		// new server and then swap the addresses, or move the name.
		'sro_update_path'     => array('type'=>'varchar(10)', 'allowed_values'=>array('reimage', 'swap', 'rename', 'rerun')),
		// A brought server (D4): the servers seen calling with the run's code,
		// JSON [{ip, match, time}], newest last, at most SEEN_ADDRESSES_MAX; and
		// the value handed over the confirmed address for linking the server's
		// other address family.
		'sro_seen_addresses'  => array('type'=>'text'),
		'sro_link_value'      => array('type'=>'varchar(64)'),
		// The server a swap or rename update replaces, and its addresses.
		'sro_replaces_instance_id' => array('type'=>'varchar(50)'),
		'sro_replaces_ip'     => array('type'=>'varchar(64)'),
		'sro_replaces_ipv6'   => array('type'=>'varchar(64)'),
		// A swap update: the new server's verified report, held until the
		// addresses have moved, and the switch-over step reached.
		'sro_report'          => array('type'=>'text'),
		'sro_switch_step'     => array('type'=>'varchar(20)'),
		'sro_error'           => array('type'=>'text'),
		// The last lines of the first-boot log, when the script reported a failure.
		'sro_failed_log'      => array('type'=>'text'),
		'sro_usr_user_id_started' => array('type'=>'int4'),
		'sro_done_time'       => array('type'=>'timestamp(6)'),
		'sro_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'sro_update_time'     => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'sro_delete_time'     => array('type'=>'timestamp(6)'),
	);

	// ------------------------------------------------------------ the payload

	/** @throws RolloutRefused when this site has no such payload (its plugin is off) */
	public function payload(): RolloutPayload {
		return RolloutPayloadRegistry::get((string)$this->get('sro_payload'));
	}

	/** The payload's own values. */
	public function fields(): array {
		$decoded = json_decode((string)$this->get('sro_fields'), true);
		return is_array($decoded) ? $decoded : array();
	}

	/** Replace the payload's own values (not saved). */
	public function setFields(array $fields): void {
		$this->set('sro_fields', json_encode($fields, JSON_UNESCAPED_SLASHES));
	}

	/** One of the payload's own values, '' when unset. */
	public function field(string $name): string {
		return (string)($this->fields()[$name] ?? '');
	}

	// -------------------------------------------------------- the credentials

	/** Seal a provider token pasted for this one act onto the row (not saved). */
	public function sealToken(string $access_token): void {
		$this->set('sro_sealed_token', (new SecretBox())->seal('sro_server_rollouts.sro_sealed_token', $access_token));
	}

	/** @return string '' when no token is held (or it is unreadable here). */
	public function unsealToken(): string {
		$stored = (string)$this->get('sro_sealed_token');
		if ($stored === '') {
			return '';
		}
		return (string)((new SecretBox())->open($stored)['value'] ?? '');
	}

	/**
	 * Mint the one-time run token: 32 random bytes, hex. Sealed on the row
	 * (not saved); returned once, for the first-boot script. Live until
	 * $ttl_seconds from now, or until the report spends it.
	 */
	public function issueRunToken(int $ttl_seconds): string {
		$token = bin2hex(random_bytes(32));
		$this->set('sro_sealed_run_token', (new SecretBox())->seal('sro_server_rollouts.sro_sealed_run_token', $token));
		$this->set('sro_run_token_expires', gmdate('Y-m-d H:i:s', time() + max(60, $ttl_seconds)));
		$this->set('sro_run_token_spent', false);
		return $token;
	}

	/**
	 * Is $presented this run's live, unspent token? Constant-time compare; a
	 * run that is done or failed, or whose token expired, never matches.
	 */
	public function runTokenMatches(string $presented): bool {
		$presented = trim($presented);
		if ($presented === '' || !$this->isLive() || (bool)$this->get('sro_run_token_spent')) {
			return false;
		}
		$expires = (string)$this->get('sro_run_token_expires');
		if ($expires === '' || strtotime($expires . ' UTC') < time()) {
			return false;
		}
		$sealed = (string)$this->get('sro_sealed_run_token');
		if ($sealed === '') {
			return false;
		}
		$opened = (new SecretBox())->open($sealed);
		if ($opened['value'] === null) {
			return false;
		}
		return hash_equals((string)$opened['value'], $presented);
	}

	/**
	 * Seal the one value the server fetches once with its run token (not
	 * saved). A payload sets it before the server is created; a retried run
	 * seals it again, since a server that fetched it and then died could not
	 * otherwise be tried again.
	 */
	public function sealSecret(string $value): void {
		$this->set('sro_sealed_secret', (new SecretBox())->seal('sro_server_rollouts.sro_sealed_secret', $value));
	}

	/** Is a one-time value waiting to be fetched. */
	public function holdsSecret(): bool {
		return (string)$this->get('sro_sealed_secret') !== '';
	}

	/**
	 * Hand over the one-time value and erase it, in one conditional update, so
	 * of two fetches exactly one gets it. Null when there is none (already
	 * fetched, never set, or unreadable here).
	 */
	public function takeSecret(): ?string {
		$sealed = (string)$this->get('sro_sealed_secret');
		if ($sealed === '' || !$this->key) {
			return null;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE sro_server_rollouts SET sro_sealed_secret = NULL, sro_update_time = now() AT TIME ZONE 'UTC'
			 WHERE sro_server_rollout_id = ? AND sro_sealed_secret = ?");
		$q->execute(array(intval($this->key), $sealed));
		if ($q->rowCount() !== 1) {
			return null;
		}
		$this->set_as_stored('sro_sealed_secret', null);
		$opened = (new SecretBox())->open($sealed);
		return $opened['value'] === null ? null : (string)$opened['value'];
	}

	// ------------------------------------------------- the bundle and the kit

	/**
	 * Where this run's own copy of the support bundle lives. A publish keeps
	 * one bundle on a deployment, so the run serves the bytes it was created
	 * against, whatever lands in agent_dist later. Under cache/: derived state
	 * the site backup skips.
	 */
	public function bundlePath(): string {
		return PathHelper::getSiteRoot() . '/' . self::RUN_DIR . '/' . intval($this->key) . '/support_bundle.tar.gz';
	}

	/** The run's agent kit, beside its bundle copy. */
	public function agentKitPath(): string {
		return dirname($this->bundlePath()) . '/agent_kit.tar.gz';
	}

	/**
	 * Copy the deployment's support bundle onto the run and record its sha256
	 * (not saved). Returns the hash. Throws when there is none to copy.
	 */
	public function copyBundle(): string {
		$source = PathHelper::getIncludePath('agent_dist/support_bundle.tar.gz');
		if (!is_file($source)) {
			throw new RuntimeException('This site carries no support bundle (agent_dist/support_bundle.tar.gz), '
				. 'which this server is built from; install a release that ships one first.');
		}
		$dest = $this->bundlePath();
		if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0750, true)) {
			throw new RuntimeException('Cannot create the run directory ' . dirname($dest));
		}
		if (!copy($source, $dest)) {
			throw new RuntimeException('Cannot copy the support bundle onto run ' . $this->key);
		}
		$sha = hash_file('sha256', $dest);
		$this->set('sro_bundle_sha256', $sha);
		return $sha;
	}

	/**
	 * Pack the deployment's agent artifact onto the run and record its sha256
	 * (not saved): the server installs its unjoined agent from it. Returns the
	 * hash, or '' when the release carries no agent artifact.
	 */
	public function copyAgentKit(): string {
		$dist = PathHelper::getIncludePath('agent_dist');
		$present = array();
		foreach (self::AGENT_KIT_FILES as $f) {
			if (is_file($dist . '/' . $f)) {
				$present[] = $f;
			}
		}
		if (!in_array('manifest.json', $present, true) || !in_array('RELEASE_STATEMENT', $present, true)
				|| !array_intersect(array('joinery-agent-linux-amd64.gz', 'joinery-agent-linux-arm64.gz'), $present)) {
			$this->set('sro_agent_sha256', null);
			return '';
		}
		$dest = $this->agentKitPath();
		if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0750, true)) {
			throw new RuntimeException('Cannot create the run directory ' . dirname($dest));
		}
		@unlink($dest);
		$packed = self::packedAgentKit($dist, $present);
		if ($packed === null) {
			// No kit kept (its directory belongs to another user, as where tests
			// and the site run as different ones): packed for this run alone.
			self::packAgentKit($dist, $present, $dest);
		} elseif (!copy($packed, $dest)) {
			throw new RuntimeException('Cannot copy the agent kit onto run ' . $this->key);
		}
		$sha = hash_file('sha256', $dest);
		$this->set('sro_agent_sha256', $sha);
		return $sha;
	}

	/**
	 * The agent kit packed from these files of agent_dist, packed once for each
	 * set of them (16 MB of binaries take most of a second to pack, and every
	 * run of a release would pack the same ones). Kept in the run directory's
	 * parent, named for the files' names, sizes and times; a kit of files no
	 * longer there is removed when another is packed.
	 */
	private static function packedAgentKit(string $dist, array $present): ?string {
		$sig = array();
		foreach ($present as $f) {
			clearstatcache(true, $dist . '/' . $f);
			$sig[] = $f . ':' . filesize($dist . '/' . $f) . ':' . filemtime($dist . '/' . $f);
		}
		$dir = PathHelper::getSiteRoot() . '/' . self::RUN_DIR . '/agent_kits';
		$kit = $dir . '/' . substr(hash('sha256', implode("\n", $sig)), 0, 32) . '.tar.gz';
		if (is_file($kit)) {
			return $kit;
		}
		if ((!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) || !is_writable($dir)) {
			return null;
		}
		// Packed under a name of its own and renamed into place, so two runs
		// packing at once each see a whole kit or none.
		$packing = $dir . '/packing-' . bin2hex(random_bytes(6)) . '.tar.gz';
		self::packAgentKit($dist, $present, $packing);
		if (!rename($packing, $kit)) {
			@unlink($packing);
			return null;
		}
		foreach (glob($dir . '/*.tar.gz') ?: array() as $old) {
			if ($old !== $kit && filemtime($old) < time() - 3600) { @unlink($old); }
		}
		return $kit;
	}

	/** Pack these files of agent_dist into $target, a path ending .tar.gz. */
	private static function packAgentKit(string $dist, array $present, string $target): void {
		$tar = substr($target, 0, -3);
		@unlink($tar);
		@unlink($target);
		$archive = new PharData($tar);
		foreach ($present as $f) {
			$archive->addFile($dist . '/' . $f, $f);
		}
		$archive->compress(Phar::GZ);
		unset($archive);
		@unlink($tar);
		if (!is_file($target)) {
			throw new RuntimeException('Cannot pack the agent kit into ' . $target);
		}
	}

	/** Remove the run's bundle copy, its agent kit and its directory. */
	public function eraseBundle(): void {
		$dest = $this->bundlePath();
		@unlink($dest);
		@unlink($this->agentKitPath());
		@rmdir(dirname($dest));
	}

	/** Erase every credential the run holds and its copies. Saves. */
	public function eraseCredentials(): void {
		$this->set('sro_sealed_token', null);
		$this->set('sro_sealed_run_token', null);
		$this->set('sro_sealed_secret', null);
		$this->eraseBundle();
		$this->save();
	}

	/**
	 * Record a terminal failure and erase the credentials, when the run is
	 * still live and no report is being completed (a report claimed more than
	 * REPORT_CLAIM_MINUTES ago, whose completion never finished, no longer
	 * counts). One conditional update: a copy read before the run was done
	 * cannot fail it. True when this call failed it; the caller deletes the
	 * server only then.
	 */
	public function failIfLive(string $message): bool {
		if (!$this->key) {
			return false;
		}
		$message = mb_substr($message, 0, 4000);
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE sro_server_rollouts SET sro_status = 'failed', sro_error = ?,
				sro_status_time = now() AT TIME ZONE 'UTC', sro_update_time = now() AT TIME ZONE 'UTC'
			 WHERE sro_server_rollout_id = ? AND sro_status NOT IN ('done', 'failed')
			   AND (sro_status NOT IN ('reimaging', 'booting', 'provisioning')
				OR sro_run_token_spent = false OR sro_report_claim_time IS NULL
				OR sro_report_claim_time < (now() AT TIME ZONE 'UTC') - make_interval(mins => ?))");
		$q->execute(array($message, intval($this->key), self::REPORT_CLAIM_MINUTES));
		if ($q->rowCount() !== 1) {
			$this->load();
			return false;
		}
		$this->set_as_stored('sro_status', 'failed');
		$this->set_as_stored('sro_error', $message);
		$this->eraseCredentials();
		return true;
	}

	// ----------------------------------------------------------------- state

	/**
	 * Move the status from one of $from to $to in one conditional update, so
	 * of two workers (or a worker and the server's report) exactly one moves
	 * it. True for the winner, whose copy now reads $to; false leaves the
	 * copy reloaded to what the row holds.
	 *
	 * @param string|string[] $from
	 */
	public function moveStatus($from, string $to): bool {
		if (!$this->key || !in_array($to, self::STATUSES, true)) {
			return false;
		}
		$from = array_values((array)$from);
		$marks = implode(', ', array_fill(0, count($from), '?'));
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE sro_server_rollouts SET sro_status = ?, sro_status_time = now() AT TIME ZONE 'UTC',
				sro_update_time = now() AT TIME ZONE 'UTC'
			 WHERE sro_server_rollout_id = ? AND sro_status IN ($marks) AND sro_delete_time IS NULL");
		$q->execute(array_merge(array($to, intval($this->key)), $from));
		if ($q->rowCount() !== 1) {
			$this->load();
			return false;
		}
		$this->set_as_stored('sro_status', $to);
		$this->set_as_stored('sro_status_time', gmdate('Y-m-d H:i:s'));
		return true;
	}

	/** Claim the run for creating its server: ready -> creating. */
	public function claimForCreate(): bool {
		return $this->moveStatus('ready', 'creating');
	}

	/**
	 * Claim the report: spend the run token in one conditional update, so of
	 * two reports at once exactly one goes on to the payload. The run stays
	 * live while the payload completes; releaseReport() gives the token back
	 * when the payload refuses.
	 */
	public function claimReport(): bool {
		if (!$this->key) {
			return false;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE sro_server_rollouts SET sro_run_token_spent = true, sro_report_claim_time = now() AT TIME ZONE 'UTC',
				sro_update_time = now() AT TIME ZONE 'UTC'
			 WHERE sro_server_rollout_id = ? AND sro_run_token_spent = false
			   AND sro_status IN ('" . implode("', '", self::REPORTING) . "')");
		$q->execute(array(intval($this->key)));
		if ($q->rowCount() !== 1) {
			return false;
		}
		$this->set_as_stored('sro_run_token_spent', true);
		$this->set_as_stored('sro_report_claim_time', gmdate('Y-m-d H:i:s'));
		return true;
	}

	/** Give a claimed report's token back, for the server's next report. */
	public function releaseReport(): void {
		if (!$this->key) {
			return;
		}
		DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE sro_server_rollouts SET sro_run_token_spent = false, sro_report_claim_time = NULL
			 WHERE sro_server_rollout_id = ? AND sro_status IN ('" . implode("', '", self::REPORTING) . "')")
			->execute(array(intval($this->key)));
		$this->set_as_stored('sro_run_token_spent', false);
		$this->set_as_stored('sro_report_claim_time', null);
	}

	/** True while the run is neither done nor failed. */
	public function isLive(): bool {
		return !in_array((string)$this->get('sro_status'), array('done', 'failed'), true);
	}

	/**
	 * The run's live token, unsealed: for the code a brought server's owner
	 * pastes, and the first-boot script it is handed. '' when none is held.
	 */
	public function unsealRunToken(): string {
		$sealed = (string)$this->get('sro_sealed_run_token');
		if ($sealed === '') {
			return '';
		}
		return (string)((new SecretBox())->open($sealed)['value'] ?? '');
	}

	/**
	 * The code a brought server's owner pastes at the script's prompt: the run
	 * id and its token, so it names the run as well as proving it. '' when the
	 * run holds no token.
	 */
	public function code(): string {
		$token = $this->unsealRunToken();
		return $token === '' ? '' : intval($this->key) . '-' . $token;
	}

	/** [run id, token] from a pasted code, or null when it is not one. */
	public static function parseCode(string $code): ?array {
		return preg_match('/^\s*([0-9]{1,18})-([0-9a-f]{64})\s*$/', $code, $m) ? array($m[1], $m[2]) : null;
	}

	/** Keep the live token alive until $seconds from now (not saved). */
	public function extendRunToken(int $seconds): void {
		$this->set('sro_run_token_expires', gmdate('Y-m-d H:i:s', time() + max(60, $seconds)));
	}

	/** The servers seen calling with the code: [{ip, match, time}], newest last. */
	public function seen(): array {
		$decoded = json_decode((string)$this->get('sro_seen_addresses'), true);
		return is_array($decoded) ? array_values($decoded) : array();
	}

	/**
	 * Record a server calling with the code (not saved): its address and the
	 * short code it shows. A repeat call updates its entry; only the newest
	 * SEEN_ADDRESSES_MAX are kept.
	 */
	public function noteSeen(string $ip, string $match): void {
		// One entry per caller: an IPv6 caller by its /64, so a host with a
		// block of addresses cannot crowd the owner's server off the page.
		$key = IpAddress::network($ip);
		$seen = array();
		foreach ($this->seen() as $entry) {
			if (IpAddress::network((string)($entry['ip'] ?? '')) !== $key) {
				$seen[] = $entry;
			}
		}
		$seen[] = array('ip' => $ip, 'match' => $match, 'time' => gmdate('Y-m-d H:i:s'));
		$this->set('sro_seen_addresses', json_encode(array_slice($seen, -self::SEEN_ADDRESSES_MAX)));
	}

	/** The server a swap or rename update replaces: instance_id, ip, ipv6. */
	public function replaced(): array {
		return array(
			'instance_id' => (string)$this->get('sro_replaces_instance_id'),
			'ip'          => (string)$this->get('sro_replaces_ip'),
			'ipv6'        => (string)$this->get('sro_replaces_ipv6'),
		);
	}

	/**
	 * The records an update by name move waits on, while it waits: the
	 * payload's address name (addressName()) pointing at the new server only,
	 * for the page to offer in its publish box. Null at any other time.
	 *
	 * The A record names the new IPv4 address. An IPv6 record is planned only
	 * where the name answers one now: the new server's address when it has
	 * one, else none at all, so the old server's never outlives it.
	 */
	public function nameMovePlan(): ?DnsRecordPlan {
		if (!$this->isUpgrade() || (string)$this->get('sro_update_path') !== 'rename'
				|| (string)$this->get('sro_status') !== 'handing_over') {
			return null;
		}
		$new_ip = trim((string)$this->get('sro_instance_ip'));
		try {
			$host = strtolower(trim($this->payload()->addressName($this)));
		} catch (\Throwable $e) {
			return null;
		}
		if ($host === '' || $new_ip === '') {
			return null;
		}
		return self::addressPlan($host, (string)$this->get('sro_payload'), $new_ip, trim((string)$this->get('sro_instance_ipv6')),
			'The new server. The old one is deleted once this is the only answer.');
	}

	/**
	 * The records that point $host at one server and nowhere else: its A
	 * record, and an AAAA record only where the name answers one now (the
	 * server's own, or none when it has no IPv6 address).
	 */
	public static function addressPlan(string $host, string $owner, string $ip, string $ipv6, string $note): DnsRecordPlan {
		require_once(PathHelper::getIncludePath('includes/dns/DnsRecordPlan.php'));
		$plan = new DnsRecordPlan($host, $owner);
		$plan->addRecord('A', $host, $ip, null, null, $note);
		try {
			$aaaa = DnsResolver::getAaaa($host);
		} catch (\Throwable $e) {
			$aaaa = array();
		}
		if ($aaaa) {
			if ($ipv6 !== '') {
				$plan->addRecord('AAAA', $host, $ipv6, null, null, 'The server\'s IPv6 address.');
			} else {
				$plan->addAbsent('AAAA', $host, DnsRecord::ANY_VALUE, 'The server has no IPv6 address, so this name '
					. 'must not answer one.');
			}
		}
		return $plan;
	}

	/** True when this update replaces its server with a new one (swap or rename). */
	public function replacesServer(): bool {
		return in_array((string)$this->get('sro_update_path'), array('swap', 'rename'), true);
	}

	/** True when this run re-images a server rather than creating one. */
	public function isUpgrade(): bool {
		return (string)$this->get('sro_kind') === 'upgrade';
	}

	/** The server's addresses as the run knows them, without blanks. */
	public function addresses(): array {
		return array_values(array_filter(array(
			trim((string)$this->get('sro_instance_ip')),
			trim((string)$this->get('sro_instance_ipv6')),
		), 'strlen'));
	}

	/** Did a call from $remote come from this run's server? */
	public function cameFrom(string $remote): bool {
		foreach ($this->addresses() as $address) {
			if (IpAddress::same($remote, $address)) {
				return true;
			}
		}
		return false;
	}

	/** The newest live run of any of $payloads (one key or a list), or null. */
	public static function liveFor($payload): ?ServerRollout {
		$multi = new MultiServerRollout(array('payloads' => (array)$payload, 'live' => true, 'deleted' => false),
			array('sro_server_rollout_id' => 'DESC'), 1);
		foreach ($multi as $run) {
			return $run;
		}
		return null;
	}

	/** The most recent run of any of $payloads (one key or a list), of any state, or null. */
	public static function latestFor($payload): ?ServerRollout {
		$multi = new MultiServerRollout(array('payloads' => (array)$payload, 'deleted' => false),
			array('sro_server_rollout_id' => 'DESC'), 1);
		foreach ($multi as $run) {
			return $run;
		}
		return null;
	}
}

class MultiServerRollout extends SystemMultiBase {
	protected static $model_class = 'ServerRollout';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['payload'])) {
			$filters['sro_payload'] = [$this->options['payload'], PDO::PARAM_STR];
		}

		if (isset($this->options['payloads'])) {
			$filters['sro_payload'] = SqlCondition::bind('IN (?)', array_values((array)$this->options['payloads']));
		}

		if (isset($this->options['status'])) {
			$filters['sro_status'] = [$this->options['status'], PDO::PARAM_STR];
		}

		if (isset($this->options['live'])) {
			$filters['sro_status'] = $this->options['live']
				? "NOT IN ('done', 'failed')" : "IN ('done', 'failed')";
		}

		return $this->_get_resultsv2('sro_server_rollouts', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
