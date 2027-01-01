<?php
/**
 * RelayRolloutPayload - a mail relay as a server rollout payload
 * (specs/server_rollouts.md WP2; the relay itself: specs/relay_without_a_shell.md).
 *
 * The server rollout core (ServerRolloutRunner) creates or re-images the
 * server, hands it provisioning/relay_first_boot.sh, serves it the run's own
 * support bundle and agent kit, and checks the run token and the server's
 * address. This class is what is particular to a relay:
 *
 *   firstBoot()     the relay's hostname and this deployment's relay client
 *                   public key; the bundle, pinned by hash
 *   verifyReport()  the birth report's signature verifies against the
 *                   identity key it carries, its fingerprint is that key's,
 *                   and a pinned ping to the server's address answers with it
 *   complete()      the relay row takes the pin and the address, the address
 *                   list is pushed (the gate: a relay with no list routes
 *                   nothing), reverse DNS is asked, and the relay is a
 *                   ManagedNode in the disposable posture when Server Manager
 *                   is active
 *   beforeRebuild() an update drains the relay's spool first, because the
 *                   re-image destroys it
 *
 * A run's own values (sro_fields): mail_hostname, and relay_id on an update.
 *
 * @version 1.7 - mail that fails here, and Joinery Direct deliveries that wait, are kept sealed on this server before a
 *                relay is replaced and no longer stop it; the words for mail that waits say what it waits for
 * @version 1.6 - a birth on an enabled relay row stores the receive mode 'relay', as Enable relay does
 * @version 1.5 - afterDone(): a done run tests the relay's health (the Test Relay Health check); a shard does not
 * @version 1.4 -a name move also waits until the name answers no IPv6 address but the new server's
 * @version 1.3 - a brought server's relay row is found by its confirmed address, then its mail hostname
 * @version 1.2 - a refused completion of a replacing update puts the relay row back; the old server is the drain
 *                source after a swap too, at its new address; a shared relay is not replaced by name move; the old
 *                server is kept for the record's time to live after the name moves (reviewer2 X1, X2, X4, X12)
 * @version 1.1 - addressName() and handOver(): an update that replaces the server and moves the mail hostname
 *                keeps collecting from the old one until the name points at the new one and it is empty
 * @version 1.0
 */

class RelayRolloutPayload implements RolloutPayload {

	/**
	 * Drain passes allowed before an update gives up. Each is a network round
	 * trip: a spool still filling after this many is not draining.
	 */
	const DRAIN_MAX_PASSES = 12;

	/** The relay row's columns a replacing update's completion writes, put back when it is refused. */
	const ROW_COLUMNS = array('mrl_name', 'mrl_public_ip', 'mrl_identity_fingerprint', 'mrl_identity_public_key',
		'mrl_tenant_slug', 'mrl_mx_hostname', 'mrl_authserv_id', 'mrl_last_health_failure', 'mrl_cloud_provider',
		'mrl_cloud_instance_id', 'mrl_sro_server_rollout_id', 'mrl_map_content_hash', 'mrl_drain_public_ip',
		'mrl_drain_identity_fingerprint', 'mrl_drain_authserv_id');

	/** The least time the old server is kept after the name moves, for senders still holding the old record. */
	const NAME_MOVE_WAIT_SECONDS = 300;

	public static function key(): string {
		return 'relay';
	}

	public static function label(): string {
		return 'Mail relay';
	}

	public static function templatePath(): string {
		return PathHelper::getIncludePath('plugins/mailbox/provisioning/relay_first_boot.sh');
	}

	public function firstBoot(ServerRollout $run): array {
		$host = $this->mailHostname($run);
		return array(
			'template' => self::templatePath(),
			'bundle'   => true,
			'fields'   => array(
				'MAIL_HOSTNAME'       => $host,
				'AUTHSERV_ID'         => $host,
				'CLIENT_PUBLIC_KEY'   => RelayClientIdentity::publicKey(RelayClientIdentity::KIND_CLIENT),
				'OPERATOR_PUBLIC_KEY' => '',
				'SKELETON_ONLY'       => '0',
			),
		);
	}

	/**
	 * The birth report, beyond the token and the address: the signature, the
	 * fingerprint, then the machine at the address proving it holds the key.
	 */
	public function verifyReport(ServerRollout $run, array $report, string $signature): void {
		$public_key = trim((string)($report['identity_public_key'] ?? ''));
		$fingerprint = trim((string)($report['identity_fingerprint'] ?? ''));
		$decoded_key = base64_decode($public_key, true);
		$decoded_pin = base64_decode($fingerprint, true);
		if ($decoded_key === false || strlen($decoded_key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
				|| $decoded_pin === false || strlen($decoded_pin) !== 32) {
			throw new RolloutRefused('Malformed relay identity.');
		}
		if (!DirectSigningIdentity::verify(RelayProtocol::bornSigningBytes($report), $signature, $public_key)) {
			throw new RolloutRefused('The birth report signature does not verify.');
		}
		// The pin must be the pin OF that key: the SPKI of an Ed25519 key is a
		// fixed 12-byte prefix plus the raw key, so it is computed, not trusted.
		if (!hash_equals(self::spkiFingerprint($decoded_key), $fingerprint)) {
			throw new RolloutRefused('The identity fingerprint is not the fingerprint of the identity key.');
		}
		$public_ip = trim((string)($report['public_ip'] ?? ''));
		try {
			$ping = $this->probe($public_ip, $fingerprint)->ping();
		} catch (RelayClientException $e) {
			throw new RolloutRefused('The relay at ' . $public_ip . ' did not answer a pinned ping ('
				. $e->failure_class . '): ' . $e->getMessage());
		}
		$answered = (string)($ping['identity']['identity_fingerprint'] ?? '');
		if ($answered !== '' && $answered !== $fingerprint) {
			throw new RolloutRefused('The relay answered with a different identity than its report carried.');
		}
	}

	/** The pinned client the ping is signed as: tenant main, with this deployment's client identity. */
	protected function probe(string $public_ip, string $fingerprint): RelayClient {
		return new RelayClient($public_ip, $fingerprint, 'main', RelayClientIdentity::KIND_CLIENT);
	}

	/**
	 * The relay is believed: write its row, push its address list (the gate),
	 * ask reverse DNS, attach its dashboard card. A refused push leaves no new
	 * relay row behind and throws, so the relay's next report starts clean.
	 */
	public function complete(ServerRollout $run, array $report): void {
		$public_ip = trim((string)$report['public_ip']);
		$host = $this->mailHostname($run);
		$existing = $this->existingRowFor($run);
		$had_row = $existing !== null;
		$before = null;
		if ($existing !== null && $run->isUpgrade() && $run->replacesServer()) {
			// The old server stops being this site's relay only here. A relay
			// that serves other deployments is never replaced: the old server
			// is deleted at the end (the swap path asks in its drain step).
			if ((string)$run->get('sro_update_path') === 'rename' && (($existing->pollHealth()['sole'] ?? null) === false)) {
				throw new RolloutRefused('The relay being replaced serves other deployments as well as this one, so it is '
					. 'not replaced: deleting it would destroy their mail and their configuration.');
			}
			// What the row says now, put back if this completion is refused.
			$before = array();
			foreach (self::ROW_COLUMNS as $column) {
				$before[$column] = $existing->get($column);
			}
			// The old server keeps taking mail until it goes: it becomes the
			// drain source the spool pull also collects from, at the address
			// it holds now (after a swap, the new server's first address).
			// handOver() ends it.
			$existing->set('mrl_drain_public_ip', $run->replaced()['ip']);
			$existing->set('mrl_drain_identity_fingerprint', (string)$existing->get('mrl_identity_fingerprint'));
			$existing->set('mrl_drain_authserv_id', (string)$existing->get('mrl_authserv_id'));
			$existing->save();
		}
		$relay = $this->registerBornRelay($run, $public_ip, trim((string)$report['identity_fingerprint']),
			trim((string)$report['identity_public_key']), $host);

		$relay->set('mrl_map_content_hash', null);
		$relay->save();
		$push = RelayMapSync::push($relay, true);
		if (($push['status'] ?? '') !== 'success') {
			if (!$had_row) {
				$relay->permanent_delete();
			} elseif ($before !== null) {
				// A replacing update: the old server is still this site's relay.
				foreach ($before as $column => $value) {
					$relay->set($column, $value);
				}
				$relay->save();
			}
			throw new RolloutRefused('The relay answered, but the address list did not land on it: '
				. (string)($push['message'] ?? 'unknown reason'));
		}
		if ((bool)$relay->get('mrl_is_enabled')) {
			// As Enable relay does. An earlier Disable stored 'direct', and mail
			// would then not be collected on request (receive_mode.php).
			Setting::put('mailbox_receive_mode', 'relay');
		}
		try {
			$relay->pollHealth();
		} catch (\Throwable $e) {
			error_log('RelayRolloutPayload: post-birth health poll failed: ' . $e->getMessage());
		}
		$this->askReverseDns($run, $public_ip, $host);
		self::attachManagedNode($relay, (string)($report['relay_version'] ?? ''));
	}

	/**
	 * The run is done: Test Relay Health on the relay it made or updated, so the
	 * Relay section shows a fresh answer and a leak test under way, not the
	 * faults the old server or the update itself left behind. Only when that
	 * relay is the one in use; the probe goes through it.
	 */
	public function afterDone(ServerRollout $run): void {
		$relay = MailboxRelay::active();
		if ($relay === null || intval($relay->get('mrl_sro_server_rollout_id')) !== intval($run->key)) {
			return;
		}
		$relay->testHealth();
	}

	/**
	 * An update drains the relay's spool before the re-image, because the
	 * re-image destroys whatever is left on it. A relay that serves other
	 * deployments is never re-imaged. Mail that waits for something here (a
	 * domain, an owner, room) stops the update with nothing changed, and so does
	 * a drain that does not finish. Mail that fails here and Joinery Direct
	 * deliveries that wait are kept on this server instead, sealed, and tried
	 * again from there (RelaySpoolConsumer::setRestAside()).
	 */
	public function beforeRebuild(ServerRollout $run): string {
		$relay = $this->relayOf($run);
		if ($relay === null) {
			throw new RolloutRefused('The relay this update targets no longer exists.');
		}
		// Asked live: a tenant can have been added since the relay last spoke.
		$health = $relay->pollHealth();
		if (($health['sole'] ?? null) === false) {
			throw new RolloutRefused('This relay serves other deployments as well as this one. Rebuilding it would '
				. 'destroy their mail and their configuration, so it has been stopped. Nothing has been changed on the relay.');
		}
		$consumer = new RelaySpoolConsumer($relay);
		for ($pass = 1; $pass <= self::DRAIN_MAX_PASSES; $pass++) {
			$left = $this->drainOnce($consumer);
			if ($left['failed'] !== '') {
				return 'Drain failed, trying again: ' . $left['failed'];
			}
			if ($left['held'] > 0) {
				throw new RolloutRefused($left['held'] . ' message(s) on the relay cannot be stored here yet, and a rebuild would '
					. 'destroy them. ' . RelayWaiting::sentences(array('direct' => 0, 'mail' => 0, 'aside' => 0) + RelayWaiting::counts(intval($relay->key)))
					. ' Start the update again when they are stored.');
			}
			if ($left['stuck'] > 0) {
				throw new RolloutRefused($left['stuck'] . ' message(s) on the relay could not be stored here, nor kept on this server '
					. 'instead (is its disk full?), and a rebuild would destroy them. Nothing has been changed on the relay.');
			}
			if ($left['empty']) {
				return '';
			}
		}
		throw new RolloutRefused('The relay still had mail after ' . self::DRAIN_MAX_PASSES . ' drain passes. Nothing '
			. 'has been changed on the relay; try the update again when it is quieter.');
	}

	/**
	 * One pull, and what it could not store for good kept on this server.
	 *
	 * @return array{failed:string,held:int,stuck:int,empty:bool} why the relay was not collected from, or '';
	 *   ordinary mail that waits for something here; messages that could be neither stored nor kept; nothing was left on it
	 */
	private function drainOnce(RelaySpoolConsumer $consumer): array {
		$result = $consumer->pull();
		$left = array('failed' => '', 'held' => 0, 'stuck' => 0, 'empty' => false);
		if (empty($result['reached'])) {
			$left['failed'] = (string)($result['message'] ?? '') ?: 'the relay was not asked';
			return $left;
		}
		$left['held'] = $result['held'] - $result['held_direct'];
		$rest = $result['errors'] + $result['held_direct'];
		if ($left['held'] === 0 && $rest > 0) {
			try {
				$left['stuck'] = $consumer->setRestAside() > 0 ? 0 : $rest;
			} catch (RelayClientException $e) {
				$left['failed'] = $e->getMessage();
			}
		}
		$left['empty'] = $result['seals'] === 0;
		return $left;
	}

	public function minimumMemoryMb(): int {
		return 1024;
	}

	/** A relay can go on a server its owner brings (specs/server_rollouts.md D4). */
	public function acceptsBroughtServer(): bool {
		return true;
	}

	/** The mail hostname, which the domains' MX records name. */
	public function addressName(ServerRollout $run): string {
		return $this->mailHostname($run);
	}

	/**
	 * An update by name move: the relay runs on the new server and the old
	 * one is its drain source. The old server may go once the mail hostname
	 * resolves to the new address and not the old, and its spool has been
	 * pulled empty since.
	 */
	public function handOver(ServerRollout $run, array $old): string {
		$relay = $this->relayOf($run);
		if ($relay === null) {
			throw new RolloutRefused('The relay this update moved no longer exists.');
		}
		if ((string)$run->get('sro_update_path') === 'rename') {
			$host = $this->mailHostname($run);
			$new_ip = trim((string)$run->get('sro_instance_ip'));
			try {
				$found = DnsResolver::getA($host);
			} catch (\Throwable $e) {
				$found = array();
			}
			// An IPv6 answer counts too: a sender that prefers it would still
			// reach whatever server holds it.
			try {
				$found6 = DnsResolver::getAaaa($host);
			} catch (\Throwable $e) {
				$found6 = array();
			}
			$new_ipv6 = trim((string)$run->get('sro_instance_ipv6'));
			$stray6 = array();
			foreach ($found6 as $address) {
				if ($new_ipv6 === '' || !IpAddress::same($address, $new_ipv6)) {
					$stray6[] = $address;
				}
			}
			if (!in_array($new_ip, $found, true) || in_array($old['ip'], $found, true) || $stray6) {
				return 'Point ' . $host . ' at the new server only: its A record at ' . $new_ip
					. ($found6 ? ', and its AAAA record ' . ($new_ipv6 !== '' ? 'at ' . $new_ipv6 : 'removed') : '')
					. '. It answers ' . (($found || $found6) ? implode(', ', array_merge($found, $found6)) : 'nothing')
					. ' now. Mail reaching the old server is still collected; until the name moves, the old server keeps '
					. 'the address list it had, so an address added now is refused there and one removed is still accepted.';
			}
			// Senders that looked the name up before it moved still hold the old
			// address until their copy expires: keep the old server that long.
			$fields = $run->fields();
			if (empty($fields['name_moved_at'])) {
				$ttl = 0;
				foreach ((array)@dns_get_record($host, DNS_A) as $record) {
					$ttl = max($ttl, intval($record['ttl'] ?? 0));
				}
				$fields['name_moved_at'] = time();
				$fields['name_ttl'] = max(self::NAME_MOVE_WAIT_SECONDS, $ttl);
				$run->setFields($fields);
				$run->save();
			}
			$left = intval($fields['name_moved_at']) + intval($fields['name_ttl']) - time();
			if ($left > 0) {
				return $host . ' points at the new server. The old one is kept ' . max(1, intval(ceil($left / 60)))
					. ' more minute(s), for senders still holding the old address.';
			}
		}
		$drain = $relay->drainSource();
		if ($drain === null) {
			return '';
		}
		$consumer = new RelaySpoolConsumer($relay, $drain);
		for ($pass = 1; $pass <= self::DRAIN_MAX_PASSES; $pass++) {
			$left = $this->drainOnce($consumer);
			if ($left['failed'] !== '') {
				return 'Collecting the last mail from the old server: ' . $left['failed'];
			}
			if ($left['held'] + $left['stuck'] > 0) {
				return ($left['held'] + $left['stuck']) . ' message(s) on the old server cannot be stored here yet; it is kept '
					. 'until they can. ' . RelayWaiting::sentences(RelayWaiting::counts(intval($relay->key)));
			}
			if ($left['empty']) {
				foreach (array('mrl_drain_public_ip', 'mrl_drain_identity_fingerprint', 'mrl_drain_authserv_id') as $field) {
					$relay->set($field, null);
				}
				$relay->save();
				return '';
			}
		}
		return 'Still collecting mail from the old server.';
	}

	public function deleteOnFailure(): bool {
		return true;
	}

	public function reportTimeoutSeconds(): int {
		return 1800;
	}

	public function beforeCommandNotice(): string {
		return 'This server\'s SSH access will be removed: its SSH server, root\'s keys and every account\'s keys. '
			. 'Only your provider\'s console will reach it afterwards, so use this server for nothing else.';
	}

	// ------------------------------------------------------------- the relay

	/** The relay's mail hostname: the run's own value, else its subject. */
	protected function mailHostname(ServerRollout $run): string {
		$host = $run->field('mail_hostname');
		return strtolower(trim($host !== '' ? $host : (string)$run->get('sro_subject')));
	}

	/** The relay an update names, or null. */
	public function relayOf(ServerRollout $run): ?MailboxRelay {
		$id = intval($run->field('relay_id'));
		if ($id <= 0) {
			return null;
		}
		try {
			$relay = new MailboxRelay($id, TRUE);
		} catch (\Throwable $e) {
			return null;
		}
		return ($relay->key && !$relay->get('mrl_delete_time')) ? $relay : null;
	}

	/** The relay row a run already belongs to: an update's, or the one carrying this server. Null for a first birth. */
	private function existingRowFor(ServerRollout $run): ?MailboxRelay {
		$relay = $run->isUpgrade() ? $this->relayOf($run) : null;
		if ($relay === null && (string)$run->get('sro_target') === 'brought') {
			// A brought server has no provider id: its row is the one at its
			// confirmed address, else the one under its mail hostname.
			$host = $this->mailHostname($run);
			$by_host = null;
			foreach (new MultiMailboxRelay(array('deleted' => false)) as $row) {
				if ((bool)$row->get('mrl_is_hosted')) {
					continue;
				}
				foreach ($run->addresses() as $address) {
					if (IpAddress::same((string)$row->get('mrl_public_ip'), $address)) {
						return $row;
					}
				}
				// By hostname only a row with no cloud server: a made relay is
				// never taken over by a server under the same name.
				if ($by_host === null && strtolower((string)$row->get('mrl_mx_hostname')) === $host
						&& trim((string)$row->get('mrl_cloud_instance_id')) === '') {
					$by_host = $row;
				}
			}
			return $by_host;
		}
		if ($relay === null && (string)$run->get('sro_instance_id') !== '') {
			foreach (new MultiMailboxRelay(array('deleted' => false)) as $row) {
				if ((string)$row->get('mrl_cloud_instance_id') === (string)$run->get('sro_instance_id')
						&& (string)$row->get('mrl_cloud_provider') === (string)$run->get('sro_provider')) {
					return $row;
				}
			}
		}
		return $relay;
	}

	/**
	 * The relay row: reused (an update's, or one carrying this server), else
	 * a fresh one, born enabled so it starts pulling and receives its address
	 * list before any MX points at it. Names the run that gave it its identity.
	 */
	public function registerBornRelay(ServerRollout $run, string $public_ip, string $fingerprint,
			string $identity_public_key, string $mail_hostname): MailboxRelay {
		$relay = $this->existingRowFor($run);
		if ($relay === null) {
			$relay = new MailboxRelay(NULL);
			$relay->set('mrl_is_enabled', true);
		}
		$relay->set('mrl_name', $mail_hostname);
		$relay->set('mrl_public_ip', substr($public_ip, 0, 64));
		$relay->set('mrl_identity_fingerprint', substr($fingerprint, 0, 64));
		$relay->set('mrl_identity_public_key', substr($identity_public_key, 0, 64));
		$relay->set('mrl_tenant_slug', 'main');
		$relay->set('mrl_mx_hostname', substr($mail_hostname, 0, 255));
		$relay->set('mrl_authserv_id', substr($mail_hostname, 0, 255));
		$relay->set('mrl_last_health_failure', null);
		$relay->set('mrl_cloud_provider', (string)$run->get('sro_provider'));
		$relay->set('mrl_cloud_instance_id', (string)$run->get('sro_instance_id'));
		$relay->set('mrl_sro_server_rollout_id', intval($run->key));
		$relay->save();
		$relay->ensureTransportKeypair();
		return $relay;
	}

	/**
	 * Reverse DNS through the provider. Providers want the forward A record
	 * first, usually unpublished at this moment: a refusal is expected, and
	 * the Setup tab's PTR check carries the instruction from here.
	 */
	protected function askReverseDns(ServerRollout $run, string $public_ip, string $host): void {
		if ((string)$run->get('sro_instance_id') === '' || (string)$run->get('sro_target') !== 'made') {
			return;
		}
		try {
			(new ServerRolloutRunner())->driverFor($run)->setReverseDns((string)$run->get('sro_instance_id'), $public_ip, $host);
		} catch (\Throwable $e) {
			error_log('RelayRolloutPayload: setReverseDns deferred (' . $e->getMessage()
				. ') - expected until the mail hostname A record resolves.');
		}
	}

	/** base64(SHA-256(SPKI DER)) of a raw Ed25519 public key - curl's pin. */
	public static function spkiFingerprint(string $raw_public_key): string {
		return base64_encode(hash('sha256', hex2bin('302a300506032b6570032100') . $raw_public_key, true));
	}

	// ------------------------------------------------ the dashboard card

	/**
	 * The relay as a ManagedNode when Server Manager is active: disposable (no
	 * agent, no key path), watched by uptimeCheckFor(), Update and Delete its
	 * only acts. $relay_version '' falls back to the relay's last answer.
	 */
	public static function attachManagedNode(MailboxRelay $relay, string $relay_version = ''): void {
		self::attachNode($relay, array(
			'relay_version' => $relay_version !== '' ? $relay_version : $relay->provisionedVersion(),
			'node_column' => 'mrl_mgn_managed_node_id',
			'hostname'    => (string)$relay->get('mrl_mx_hostname') ?: (string)$relay->get('mrl_name'),
			'host'        => (string)$relay->get('mrl_public_ip'),
			'name'        => 'Relay ',
			'slug'        => 'relay-',
			'notes'       => 'Disposable relay (specs/relay_without_a_shell.md): no shell, no agent. '
				. 'Its only acts are Update and Delete on the mailbox Server tab.',
		));
	}

	/**
	 * A relay or a shard as a ManagedNode in the disposable posture. Reuses the
	 * node the row names, else a fresh one; a failure is logged, never raised.
	 */
	protected static function attachNode(SystemBase $row, array $d): void {
		if (!PluginHelper::isPluginActive('server_manager') || !class_exists('ManagedNode')) {
			return;
		}
		try {
			$node = null;
			$node_id = intval($row->get($d['node_column']));
			if ($node_id > 0) {
				$node = new ManagedNode($node_id, TRUE);
				if (!$node->key || (string)$node->get('mgn_delete_time') !== '') {
					$node = null;
				}
			}
			$hostname = $d['hostname'];
			if ($node === null) {
				$node = new ManagedNode(NULL);
				$node->set('mgn_name', substr($d['name'] . $hostname, 0, 100));
				$node->set('mgn_slug', class_exists('AgentChannelEndpoint')
					? AgentChannelEndpoint::freeSlug($d['slug'] . $hostname)
					: substr($d['slug'] . preg_replace('/[^a-z0-9-]+/', '-', strtolower($hostname)) . '-' . intval($row->key), 0, 50));
			}
			$node->set('mgn_host', substr($d['host'], 0, 255));
			$node->set('mgn_is_relay', true);
			$node->set('mgn_skip_joinery_checks', true);
			$node->set('mgn_enabled', true);
			$node->set('mgn_ssh_key_path', null);
			$node->set('mgn_uptime_enabled', true);
			foreach (self::uptimeCheckFor($hostname, $d['relay_version']) as $column => $value) {
				$node->set($column, $value);
			}
			$node->set('mgn_notes', $d['notes']);
			$node->save();
			$row->set($d['node_column'], intval($node->key));
			$row->save();
		} catch (\Throwable $e) {
			error_log('RelayRolloutPayload: could not attach a ManagedNode to ' . get_class($row) . ' '
				. intval($row->key) . ': ' . $e->getMessage());
		}
	}

	/**
	 * How the plane watches a relay, as the node columns to set. A relay that
	 * answers GET /health (RelayVersion::ANSWERS_HEALTH) is asked there over
	 * HTTPS; no machine of ours dials port 25, so an older relay keeps the port
	 * 25 check only until its update re-attaches it. A port of 0 is no port.
	 *
	 * @return array<string, mixed>
	 */
	public static function uptimeCheckFor(string $hostname, string $relay_version): array {
		$hostname = trim($hostname);
		if ($hostname !== '' && RelayVersion::answersHealth($relay_version)) {
			return array(
				'mgn_uptime_check_type' => 'http_status',
				'mgn_health_check_url'  => 'https://' . $hostname . '/health',
				'mgn_uptime_tcp_port'   => 0,
			);
		}
		return array(
			'mgn_uptime_check_type' => 'tcp_port',
			'mgn_uptime_tcp_port'   => 25,
			'mgn_health_check_url'  => null,
		);
	}
}

/**
 * RelayShardRolloutPayload - a hosted relay fleet shard: the relay born
 * skeleton only (no tenant main; the operator identity's public key answers to
 * the tenant routes), its birth landing on the MailboxFleetShard row the run
 * names (sro_fields shard_id). Tenants arrive through fleet enrollment.
 */
class RelayShardRolloutPayload extends RelayRolloutPayload {

	/** A shard is no deployment's own relay: its tenants test their own. */
	public function afterDone(ServerRollout $run): void {
	}

	public static function key(): string {
		return 'relay_shard';
	}

	public static function label(): string {
		return 'Relay fleet shard';
	}

	public function firstBoot(ServerRollout $run): array {
		$boot = parent::firstBoot($run);
		$boot['fields']['CLIENT_PUBLIC_KEY'] = '';
		$boot['fields']['OPERATOR_PUBLIC_KEY'] = RelayClientIdentity::publicKey(RelayClientIdentity::KIND_OPERATOR);
		$boot['fields']['SKELETON_ONLY'] = '1';
		return $boot;
	}

	protected function probe(string $public_ip, string $fingerprint): RelayClient {
		return RelayClient::forOperator($public_ip, $fingerprint);
	}

	/** The shard row takes the pin and the address and becomes active. No relay row, no map push. */
	public function complete(ServerRollout $run, array $report): void {
		$shard = $this->shardOf($run);
		if ($shard === null) {
			throw new RolloutRefused('The shard this run was for no longer exists.');
		}
		$public_ip = trim((string)$report['public_ip']);
		$shard->set('mfs_public_ip', substr($public_ip, 0, 64));
		$shard->set('mfs_identity_fingerprint', substr(trim((string)$report['identity_fingerprint']), 0, 64));
		$shard->set('mfs_cloud_provider', (string)$run->get('sro_provider'));
		$shard->set('mfs_cloud_instance_id', (string)$run->get('sro_instance_id'));
		$shard->set('mfs_region', (string)$run->get('sro_region'));
		if ((string)($report['relay_version'] ?? '') !== '') {
			$shard->set('mfs_provisioned_version', substr((string)$report['relay_version'], 0, 20));
		}
		$shard->set('mfs_is_active', true);
		$shard->save();
		$this->askReverseDns($run, $public_ip, (string)$shard->get('mfs_hostname'));
		self::attachNode($shard, array(
			'relay_version' => (string)$shard->get('mfs_provisioned_version'),
			'node_column' => 'mfs_mgn_managed_node_id',
			'hostname'    => (string)$shard->get('mfs_hostname'),
			'host'        => (string)$shard->get('mfs_public_ip'),
			'name'        => 'Relay shard ',
			'slug'        => 'shard-',
			'notes'       => 'Disposable fleet shard (specs/relay_without_a_shell.md): no shell, no agent.',
		));
	}

	/** A shard is not updated by a rollout: it is retired and a new one born. */
	public function beforeRebuild(ServerRollout $run): string {
		throw new RolloutRefused('A fleet shard is not updated in place: move its tenants to a new shard and retire it.');
	}

	/** A shard is made by the operator at a provider only. */
	public function acceptsBroughtServer(): bool {
		return false;
	}

	/** A shard is never updated, so it has no name for an update to move. */
	public function addressName(ServerRollout $run): string {
		return '';
	}

	public function handOver(ServerRollout $run, array $old): string {
		throw new RolloutRefused('A fleet shard is not updated in place.');
	}

	public function shardOf(ServerRollout $run): ?MailboxFleetShard {
		$id = intval($run->field('shard_id'));
		if ($id <= 0) {
			return null;
		}
		try {
			$shard = new MailboxFleetShard($id, TRUE);
		} catch (\Throwable $e) {
			return null;
		}
		return $shard->key ? $shard : null;
	}
}
