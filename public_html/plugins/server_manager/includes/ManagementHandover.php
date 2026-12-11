<?php
/**
 * ManagementHandover — hand machines from one management node (the giver) to
 * another (the receiver), with what each needs to keep working there
 * (specs/management_handover.md).
 *
 * THE TRUST STEP. The receiver's admin makes a handover code: its address and
 * a machine API key scoped to the three handover actions, ending in a day.
 * The giver's admin pastes it. From then on the giver, which already trusts
 * each machine's agent, tells the receiver which new agent key to expect for
 * each machine (the fingerprint move_to_plane reports), and the receiver
 * approves exactly that key under exactly that name. No person compares a
 * fingerprint, because the party that knows the machine vouches for it.
 *
 * WHAT CROSSES. Configuration: the node's settings, its backup folders (as
 * bucket + prefix + folder, matched to the receiver's own targets), its cloud
 * server (provider + instance, adopted there from the receiver's own
 * account), its owner (as an email). No key: backups seal to the node's own
 * keys, the receiver reaches the bucket with its own credential, and the
 * agent mints a fresh keypair for the receiver. History (jobs, incidents,
 * uptime) stays readable on the giver; a row the receiver had before for the
 * same slug is taken back, with its own older history.
 *
 * Both sides are driven by advance(), from the AdvanceHandovers task.
 *
 * @version 1.6 - letting go of the last node on a host removes the host record, so no empty unpaired host is left on the giver;
 *   Advance Management Handovers removes one left by an earlier handover (retire_handed_over_hosts)
 * @version 1.5 - place_spaces leaves draining an older active folder to StorageSpace::open
 * @version 1.4 - a node only watched from outside sends only folders that hold backups: an empty one
 *                is not carried, so it is neither refused for want of a target nor opened there
 * @version 1.3 - issue_code asks Access whether the owner is an administrator
 * @version 1.2 - Advance Management Handovers refuses a join filed for an arrival that already ended (refuse_stray_joins)
 * @version 1.1 - a row only watched from outside is never the management node's own machine, even at its address
 * @version 1.0
 */

class ManagementHandoverException extends Exception {}

class ManagementHandover {

	/** The actions a handover code's key may call. */
	const SCOPE = 'server_manager/handover_check,server_manager/handover_receive,server_manager/handover_vouch,server_manager/handover_withdraw';

	/** How long a handover code works. */
	const CODE_HOURS = 24;

	/** The node columns a handover carries as they are. */
	const CARRIED = array(
		'mgn_name', 'mgn_host', 'mgn_ssh_user', 'mgn_ssh_port', 'mgn_port',
		'mgn_container_name', 'mgn_container_user', 'mgn_web_root', 'mgn_site_url',
		'mgn_health_check_url', 'mgn_tls_insecure', 'mgn_auto_reboot', 'mgn_delete_local_after_upload',
		'mgn_skip_joinery_checks', 'mgn_alerts', 'mgn_rollout_first', 'mgn_notes',
		'mgn_uptime_enabled', 'mgn_uptime_check_type', 'mgn_uptime_interval_seconds', 'mgn_uptime_tcp_port',
		'mgn_is_relay', 'mgn_agent_test_build', 'mgn_backup_policy', 'mgn_never_do',
		'mgn_last_backup_time', 'mgn_last_backup_outcome',
		'mgn_backup_verify_time', 'mgn_backup_verify_level', 'mgn_backup_verify_outcome', 'mgn_backup_verify_message',
	);

	/** A giver that has sent a bundle waits this long for the agent's goodbye before saying so. */
	const SLOW_SECONDS = 7200;

	// ══ The handover code (receiver) ═════════════════════════════════════════

	/**
	 * Mint a handover code for $owner, the admin who asked. Returns the one line
	 * to give the giver's admin; it is shown once.
	 */
	public static function issue_code(User $owner): string {
		if (!$owner->key || !Access::allows(10, (int)$owner->get('usr_permission'))) {
			throw new ManagementHandoverException('A handover code belongs to an administrator (permission 10).');
		}
		$secret = 'secret_' . bin2hex(random_bytes(24));
		$public = 'public_' . bin2hex(random_bytes(12));
		$key = new ApiKey(NULL);
		$key->set('apk_usr_user_id', (int)$owner->key);
		$key->set('apk_name', 'Management handover');
		$key->set('apk_public_key', $public);
		$key->set('apk_secret_key', ApiKey::GenerateKey($secret));
		$key->set('apk_type', ApiKey::TYPE_MACHINE);
		$key->set('apk_permission', 4);
		$key->set('apk_scope', self::SCOPE);
		$key->set('apk_expires_time', gmdate('Y-m-d H:i:s', time() + self::CODE_HOURS * 3600));
		$key->set('apk_is_active', TRUE);
		$key->save();
		return self::own_url() . '|' . $public . '|' . $secret;
	}

	/** The live handover codes here: ApiKey rows, newest first. */
	public static function codes(): array {
		$out = array();
		foreach (new MultiApiKey(array('apk_scope' => self::SCOPE, 'deleted' => false),
				array('apk_api_key_id' => 'DESC')) as $key) {
			$expires = strtotime((string)$key->get('apk_expires_time') . ' UTC');
			if ($expires !== false && $expires > time()) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * End a code. Arrivals it sent that have not joined end with it; the
	 * giver's next call with the code is refused, which ends its row there
	 * too (code_refused), to be started again with a new code.
	 * Returns how many arrivals ended.
	 */
	public static function withdraw_code(int $key_id): int {
		$key = new ApiKey($key_id, TRUE);
		if (!$key->key || (string)$key->get('apk_scope') !== self::SCOPE) {
			throw new ManagementHandoverException('That is not a handover code.');
		}
		$ended = 0;
		foreach (new MultiNodeHandover(array('direction' => NodeHandover::IN, 'api_key_id' => $key_id, 'open' => true)) as $row) {
			if (in_array((string)$row->get('nho_state'), array(NodeHandover::STATE_RECEIVED, NodeHandover::STATE_VOUCHED), true)) {
				self::cancel_in($row, 'Its handover code was withdrawn here.');
				$ended++;
			}
		}
		$key->soft_delete();
		return $ended;
	}

	/**
	 * A pasted code as [url, public, secret], or an exception naming what is wrong.
	 */
	public static function parse_code(string $code): array {
		$parts = array_map('trim', explode('|', trim($code)));
		if (count($parts) !== 3 || !preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]{1,5})?$#', rtrim($parts[0], '/'))
				|| !preg_match('/^public_[0-9a-f]{24}$/', $parts[1]) || !preg_match('/^secret_[0-9a-f]{48}$/', $parts[2])) {
			throw new ManagementHandoverException('That is not a handover code. Make one on the receiving management node\'s '
				. 'Handover page and paste the whole line.');
		}
		$url = rtrim($parts[0], '/');
		if (strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)parse_url(self::own_url(), PHP_URL_HOST)) === 0) {
			throw new ManagementHandoverException('That code is this management node\'s own. Paste it on the management node '
				. 'the machines are leaving.');
		}
		return array('url' => $url, 'public' => $parts[1], 'secret' => $parts[2]);
	}

	private static function own_url(): string {
		return rtrim((string)LibraryFunctions::get_absolute_url(), '/');
	}

	// ══ The giver: what may go, and what goes ════════════════════════════════

	/** Is this node a machine with an agent (as opposed to a row that is only watched from outside)? */
	public static function has_agent(ManagedNode $node): bool {
		return trim((string)$node->get('mgn_agent_public_key')) !== '';
	}

	/** What kind of machine the node is, as the check lists it. */
	public static function kind_label(ManagedNode $node): string {
		if ($node->agent_moved_away() !== null) {
			return 'Agent (moved away)';
		}
		if (self::has_agent($node)) {
			return 'Agent';
		}
		return $node->get('mgn_skip_joinery_checks') ? 'Watched from outside' : 'No agent';
	}

	/** Why this node cannot be handed over from here, each in a sentence; empty when it can. */
	public static function giver_refusals(ManagedNode $node): array {
		$why = array();
		if ($node->get('mgn_delete_time')) {
			return array('It is removed from the dashboard.');
		}
		if (!$node->get('mgn_enabled')) {
			$why[] = 'It is disabled.';
		}
		if (!$node->is_operational()) {
			$why[] = 'It is still being installed.';
		}
		if ($node->agent_moved_away() !== null) {
			return array('Its agent already moved to ' . ($node->agent_moved_away()['to'] ?: 'another management node') . '.');
		}
		if (self::has_agent($node)) {
			if (!JobCommandBuilder::has_primitive($node, 'move_to_plane')) {
				$why[] = 'Its agent cannot move itself (it needs a newer agent).';
			}
		} elseif (!$node->get('mgn_skip_joinery_checks')) {
			$why[] = 'It has no agent, and it is not a row watched only from outside, so nothing can move it.';
		}
		foreach (new MultiCustomerCloudProvision(array('node_id' => (int)$node->key, 'deleted' => false)) as $p) {
			if ($p->is_sold()) {
				$why[] = 'It was sold here (provision #' . (int)$p->key . '): its billing stays with this store.';
			}
			if (trim((string)$p->get('cvp_root_pass_sealed')) !== '' || trim((string)$p->get('cvp_root_pass_vault_sealed')) !== '') {
				$why[] = 'Its root password is kept here (provision #' . (int)$p->key . '). Retire it, or reveal it and keep it '
					. 'yourself, first: it is sealed to this management node and cannot travel.';
			}
			foreach (new MultiHostedTrial(array('htr_cvp_customer_cloud_provision_id' => (int)$p->key, 'deleted' => false)) as $t) {
				$why[] = 'It has a hosted trial here.';
				break;
			}
		}
		foreach (new MultiServiceTenant(array('svt_mgn_managed_node_id' => (int)$node->key, 'deleted' => false)) as $t) {
			if ((string)$t->get('svt_state') !== ServiceTenant::STATE_RELEASED) {
				$why[] = 'It holds a paid service here (' . $t->get('svt_service') . '): its billing stays with this store.';
				break;
			}
		}
		foreach (new MultiRegisteredDomain(array('rdm_mgn_managed_node_id' => (int)$node->key, 'deleted' => false)) as $d) {
			$why[] = 'A domain registered here belongs to it (' . $d->get('rdm_domain') . ').';
			break;
		}
		foreach (new MultiInstanceTransfer(array('itx_mgn_managed_node_id' => (int)$node->key)) as $x) {
			if (!in_array((string)$x->get('itx_state'), array(InstanceTransfer::STATE_DONE, InstanceTransfer::STATE_CANCELED,
					InstanceTransfer::STATE_FAILED), true)) {
				$why[] = 'A server transfer is under way for it.';
				break;
			}
		}
		foreach (new MultiDataRootEscrow(array('node' => (int)$node->key, 'live' => true)) as $e) {
			$why[] = 'This management node holds its data root key. Moving that key is a new enrolment with the receiver, '
				. 'which a handover does not do yet.';
			break;
		}
		return $why;
	}

	/** The node's storage spaces that still hold or take backups, as the receiver matches them. */
	private static function spaces_of(ManagedNode $node): array {
		$out = array();
		$watched = $node->is_watched_only();
		foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key) as $space) {
			if ($space->is_retired() || ($watched && $space->is_empty())) {
				continue;
			}
			$target = $space->target();
			if (!$target) {
				continue;
			}
			try {
				$creds = $target->get_credentials();
			} catch (\Throwable $e) {
				$creds = array();
			}
			$out[] = array(
				'provider' => (string)$target->get('bkt_provider'),
				'endpoint' => (string)(is_array($creds) ? ($creds['endpoint'] ?? '') : ''),
				'bucket'   => (string)$target->get('bkt_bucket'),
				'prefix'   => $target->prefix(),
				'folder'   => $space->folder(),
				'state'    => $space->is_active() ? StorageSpace::STATE_ACTIVE : StorageSpace::STATE_DRAINING,
			);
		}
		return $out;
	}

	/** The node's cloud server, as provider + instance, or null. */
	private static function cloud_of(ManagedNode $node): ?array {
		$p = CloudServerAdoption::existing($node);
		if (!$p) {
			return null;
		}
		return array('provider' => (string)$p->get('cvp_provider'), 'instance_id' => (string)$p->get('cvp_instance_id'));
	}

	/** What the receiver needs to check a node: its name, kind, folders, server, owner. */
	public static function summary(ManagedNode $node): array {
		$owner = '';
		if ((int)$node->get('mgn_owner_usr_user_id') > 0) {
			$u = new User((int)$node->get('mgn_owner_usr_user_id'), TRUE);
			$owner = $u->key ? (string)$u->get('usr_email') : '';
		}
		return array(
			'slug'   => (string)$node->get('mgn_slug'),
			'name'   => (string)$node->get('mgn_name'),
			'kind'   => self::has_agent($node) ? 'agent' : 'watched',
			'spaces' => self::spaces_of($node),
			'cloud'  => self::cloud_of($node),
			'owner'  => $owner,
		);
	}

	/** Everything the receiver writes: the summary plus the settings. */
	public static function bundle(ManagedNode $node): array {
		$settings = array();
		foreach (self::CARRIED as $column) {
			$settings[$column] = $node->get($column);
		}
		$out = self::summary($node) + array('settings' => $settings);
		if (trim((string)$node->get('mgn_api_public_key')) !== '') {
			$out['api_public_key'] = (string)$node->get('mgn_api_public_key');
			$out['api_secret_key'] = (string)$node->api_secret_key();
		}
		return $out;
	}

	/**
	 * The giver's whole check: every live node, with what stops it here and what
	 * the receiver said. Each row: node, refusals, warnings, plan, open (a row
	 * already handing it over).
	 */
	public static function check(string $code): array {
		$c = self::parse_code($code);
		$rows = array();
		$ask = array();
		foreach (new MultiManagedNode(array('deleted' => false), array('mgn_name' => 'ASC')) as $node) {
			$open = NodeHandover::open_for((int)$node->key, NodeHandover::OUT);
			$refusals = $open ? array() : self::giver_refusals($node);
			$rows[(string)$node->get('mgn_slug')] = array('node' => $node, 'refusals' => $refusals, 'warnings' => array(),
				'plan' => '', 'open' => $open);
			if (!$open && !$refusals) {
				$ask[] = self::summary($node);
			}
		}
		// Always asked, even with nothing to ask about: the answer proves the code works.
		$answer = (new HandoverClient($c['url'], $c['public'], $c['secret']))->call('handover_check', array('nodes' => $ask));
		if ($ask) {
			foreach ((array)($answer['nodes'] ?? array()) as $slug => $said) {
				if (!isset($rows[$slug])) {
					continue;
				}
				$rows[$slug]['refusals'] = array_map('strval', (array)($said['refusals'] ?? array()));
				$rows[$slug]['warnings'] = array_map('strval', (array)($said['warnings'] ?? array()));
				$rows[$slug]['plan'] = (string)($said['plan'] ?? '');
			}
		}
		return array_values($rows);
	}

	/**
	 * Start handing over the named nodes. Each is checked again (here and there)
	 * first; a node that fails either check is left out and named.
	 *
	 * @return array{started: string[], left: array<string,string>}
	 */
	public static function start(string $code, array $node_ids, int $user_id): array {
		$c = self::parse_code($code);
		$wanted = array_flip(array_map('intval', $node_ids));
		$out = array('started' => array(), 'left' => array());
		foreach (self::check($code) as $row) {
			$node = $row['node'];
			if (!isset($wanted[(int)$node->key]) || $row['open']) {
				continue;
			}
			$name = (string)$node->get('mgn_name');
			if ($row['refusals']) {
				$out['left'][$name] = implode(' ', $row['refusals']);
				continue;
			}
			$h = new NodeHandover(NULL);
			$h->set('nho_direction', NodeHandover::OUT);
			$h->set('nho_mgn_managed_node_id', (int)$node->key);
			$h->set('nho_peer_url', $c['url']);
			$h->set_code($c);
			$h->set('nho_slug', (string)$node->get('mgn_slug'));
			$h->set('nho_state', NodeHandover::STATE_SENDING);
			$h->set('nho_usr_user_id', $user_id);
			$h->save();
			$out['started'][] = $name;
		}
		return $out;
	}

	// ══ The giver: moving each node along ════════════════════════════════════

	/**
	 * Is this node the giver's own machine (the management node itself)? Only a
	 * machine with an agent: a row watching this management node's address from
	 * outside shares its site address and is not it.
	 */
	private static function is_own_node(ManagedNode $node): bool {
		if (!self::has_agent($node)) {
			return false;
		}
		$own = strtolower((string)parse_url(self::own_url(), PHP_URL_HOST));
		$site = strtolower((string)parse_url((string)$node->get('mgn_site_url'), PHP_URL_HOST));
		return $own !== '' && $site === $own;
	}

	/** Why this out row must wait for another before its machine moves, or ''. */
	private static function waits_for(NodeHandover $row, ManagedNode $node): string {
		// A container site follows its Docker host, so the host's record is there when it arrives.
		$host_id = (int)$node->get('mgn_mgh_managed_host_id');
		if ($host_id > 0 && trim((string)$node->get('mgn_container_name')) !== '') {
			$host = new ManagedHost($host_id, TRUE);
			$host_node = $host->key ? $host->host_node() : null;
			if ($host_node && (int)$host_node->key !== (int)$node->key
					&& NodeHandover::open_for((int)$host_node->key, NodeHandover::OUT)) {
				return 'Waiting for its Docker host (' . $host_node->get('mgn_name') . ') to arrive first.';
			}
		}
		// This management node's own machine goes last: its agent is what publishes releases here.
		if (self::is_own_node($node)) {
			foreach (new MultiNodeHandover(array('direction' => NodeHandover::OUT, 'open' => true)) as $other) {
				if ((int)$other->key !== (int)$row->key) {
					return 'This management node\'s own machine goes last; waiting for the others.';
				}
			}
		}
		return '';
	}

	private static function client(NodeHandover $row): HandoverClient {
		$code = $row->code();
		if ($code === null) {
			throw new ManagementHandoverException('The handover code is gone or cannot be opened here; cancel and start again with a new one.');
		}
		return new HandoverClient((string)$row->get('nho_peer_url'), $code['public'], $code['secret']);
	}

	/** Ask the receiver where this machine's arrival stands (vouching again for the same key). */
	private static function ask_receiver(NodeHandover $row, string $action, string $fingerprint): array {
		$said = (array)self::client($row)->call($action, array('node_id' => (int)$row->get('nho_peer_node_id'),
			'slug' => (string)$row->get('nho_slug'), 'fingerprint' => $fingerprint));
		if ((int)($said['node_id'] ?? 0) > 0 && (int)$row->get('nho_peer_node_id') !== (int)$said['node_id']) {
			// A new machine's row there is made when it lands.
			$row->set('nho_peer_node_id', (int)$said['node_id']);
			$row->save();
		}
		return $said;
	}

	/** Is $url the receiver this row hands to (same host)? */
	private static function is_peer(NodeHandover $row, string $url): bool {
		$to = strtolower((string)parse_url($url, PHP_URL_HOST));
		return $to !== '' && $to === strtolower((string)parse_url((string)$row->get('nho_peer_url'), PHP_URL_HOST));
	}

	/** One step for one giver row. Never throws: a failure is said on the row and tried again next tick. */
	public static function advance_out(NodeHandover $row): void {
		$node = $row->node();
		if (!$node) {
			self::finish($row, NodeHandover::STATE_FAILED, 'The node was deleted here.');
			return;
		}
		try {
			switch ((string)$row->get('nho_state')) {
				case NodeHandover::STATE_SENDING:
					$wait = self::waits_for($row, $node);
					if ($wait !== '') {
						self::say($row, $wait);
						return;
					}
					$answer = self::client($row)->call('handover_receive', array('bundle' => self::bundle($node)));
					if (!is_array($answer) || !array_key_exists('node_id', $answer)) {
						throw new ManagementHandoverException('The receiver did not say which row it lands in.');
					}
					$peer = (int)$answer['node_id'];
					$row->set('nho_peer_node_id', $peer);
					if (!self::has_agent($node)) {
						// Watched only from outside: nothing on the machine moves.
						self::let_go($node, (string)$row->get('nho_peer_url'));
						self::finish($row, NodeHandover::STATE_DONE, 'Handed over (watched from there now).');
						return;
					}
					$row->set('nho_state', NodeHandover::STATE_MOVE);
					self::say($row, 'Received there' . ($peer > 0 ? ', to land in node #' . $peer : ', to land in a new node') . '.');
					return;

				case NodeHandover::STATE_MOVE:
					$built = JobCommandBuilder::build_move_to_plane($node, (string)$row->get('nho_peer_url'));
					$job = ManagementJob::createFromBuild($node->key, 'move_to_plane', $built, null,
						(int)$row->get('nho_usr_user_id') ?: null);
					$row->set('nho_mjb_management_job_id', (int)$job->key);
					$row->set('nho_state', NodeHandover::STATE_MOVING);
					self::say($row, 'Asked the machine to move.');
					return;

				case NodeHandover::STATE_MOVING:
					$job = new ManagementJob((int)$row->get('nho_mjb_management_job_id'), TRUE);
					$status = (string)$job->get('mjb_status');
					if (in_array($status, array('failed', 'cancelled'), true)) {
						self::ask_receiver($row, 'handover_withdraw', '');
						self::finish($row, NodeHandover::STATE_FAILED, 'The move job ' . $status . ': '
							. trim((string)$job->get('mjb_error_message')) . ' The machine stays here and the receiver was told. '
							. 'Start again when ready.');
						return;
					}
					if ($status !== 'completed') {
						self::say($row, 'Waiting for the machine to answer the move (job #' . (int)$job->key . ').');
						return;
					}
					$fp = self::job_fingerprint($job);
					if ($fp === '') {
						self::ask_receiver($row, 'handover_withdraw', '');
						self::finish($row, NodeHandover::STATE_FAILED, 'The move job finished without a key fingerprint. '
							. 'The machine stays here and the receiver was told; start again.');
						return;
					}
					// Asked again after an answer that never came, it answers the same.
					$said = self::ask_receiver($row, 'handover_vouch', $fp);
					$row->set('nho_fingerprint', $fp);
					if (self::receiver_ended($row, $said)) {
						return;
					}
					$row->set('nho_state', NodeHandover::STATE_VOUCHED);
					self::say($row, 'Vouched for key ' . $fp . '; waiting for the machine to leave.');
					return;

				case NodeHandover::STATE_VOUCHED:
					$moved = $node->agent_moved_away();
					if ($moved !== null) {
						if (!self::is_peer($row, (string)$moved['to'])) {
							// It left, but not for the receiver: nobody holds it now. Say so; leave the row as it is.
							try {
								self::ask_receiver($row, 'handover_withdraw', (string)$row->get('nho_fingerprint'));
							} catch (\Throwable $e) {
								// Said below either way.
							}
							self::finish($row, NodeHandover::STATE_FAILED, 'Its agent ' . ($moved['to'] !== '' ? 'left for ' . $moved['to']
								: 'disconnected itself') . ' instead of joining the receiver. Nothing was let go here.');
							return;
						}
						// The move job completes when the join is filed, so a plain leave after it
						// also names the receiver: only the receiver can say the machine joined.
						$said = self::ask_receiver($row, 'handover_vouch', (string)$row->get('nho_fingerprint'));
						if (!in_array((string)($said['state'] ?? ''), array(NodeHandover::STATE_JOINED, NodeHandover::STATE_DONE), true)) {
							try {
								self::ask_receiver($row, 'handover_withdraw', (string)$row->get('nho_fingerprint'));
							} catch (\Throwable $e) {
								// Said below either way.
							}
							self::finish($row, NodeHandover::STATE_FAILED, 'Its agent left here, but it has not joined the receiver ('
								. ($said['state'] ?? '?') . ' there). Nothing was let go here; nobody manages the machine until it joins one.');
							return;
						}
						self::let_go($node, (string)$row->get('nho_peer_url'));
						self::finish($row, NodeHandover::STATE_DONE, 'Handed over on ' . $moved['time'] . '.');
						return;
					}
					$said = self::ask_receiver($row, 'handover_vouch', (string)$row->get('nho_fingerprint'));
					if (self::receiver_ended($row, $said)) {
						return;
					}
					if (!empty($said['heard'])) {
						// It joined there and checks in there: its goodbye here was lost. Forget it as one would have.
						AgentChannelEndpoint::recordLeave($node);
						$node = new ManagedNode((int)$node->key, TRUE);
						self::let_go($node, (string)$row->get('nho_peer_url'));
						self::finish($row, NodeHandover::STATE_DONE, 'Handed over (it checks in there; its goodbye never came here).');
						return;
					}
					$since = strtotime((string)$row->get('nho_update_time') . ' UTC');
					if ($since !== false && time() - $since > self::SLOW_SECONDS) {
						self::say($row, 'Still waiting for the machine to leave. There: ' . ($said['message'] ?? ''), false);
					}
					return;
			}
		} catch (HandoverCodeRefusedException $e) {
			self::code_refused($row, $e->getMessage());
		} catch (\Throwable $e) {
			self::say($row, 'Not yet: ' . $e->getMessage() . ' (tried again in a minute)');
		}
	}

	/**
	 * The receiver refused the code (withdrawn there, which also ended every
	 * arrival it sent that had not joined): the row ends; start it again with a
	 * new code. A queued move job is called off so the machine files no join.
	 */
	private static function code_refused(NodeHandover $row, string $why): void {
		$state = (string)$row->get('nho_state');
		if ($state === NodeHandover::STATE_MOVING) {
			$job = new ManagementJob((int)$row->get('nho_mjb_management_job_id'), TRUE);
			if ($job->key && in_array((string)$job->get('mjb_status'), array('queued', 'pending'), true)) {
				$job->set('mjb_status', 'cancelled');
				$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
				$job->save();
			}
		}
		$after = $state === NodeHandover::STATE_VOUCHED
			? ' If the machine shows as arrived on the receiver, remove it here; otherwise it stays here.'
			: ' The machine stays here.';
		self::finish($row, NodeHandover::STATE_FAILED, $why . $after . ' Start it again with a new code.');
	}

	/** The fingerprint a completed move job reported, or ''. */
	private static function job_fingerprint(ManagementJob $job): string {
		$result = json_decode((string)$job->get('mjb_result'), true);
		$fp = is_array($result) ? (string)($result['fingerprint'] ?? '') : '';
		return preg_match('/^[0-9a-f]{16}$/', $fp) ? $fp : '';
	}

	/** When the receiver ended its side (cancelled or failed), end this row too; the machine stays. True when ended. */
	private static function receiver_ended(NodeHandover $row, array $said): bool {
		$state = (string)($said['state'] ?? '');
		if ($state !== NodeHandover::STATE_CANCELLED && $state !== NodeHandover::STATE_FAILED) {
			return false;
		}
		self::finish($row, $state, 'The receiver ended it: ' . ($said['message'] ?? '') . ' The machine stays here.');
		return true;
	}

	/**
	 * The giver lets go of a node that now lives elsewhere: its incidents close,
	 * its checks stop, it is disabled, its backup folders are drained so nothing
	 * here writes to them again. The row, its jobs and its history stay.
	 */
	public static function let_go(ManagedNode $node, string $to): void {
		$folders = array();
		foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$node->key) as $space) {
			if (!$space->is_retired()) {
				$folders[] = $space->base();
			}
		}
		IncidentReconciler::close_for_node((int)$node->key, 'Handed over to ' . $to . '; watched from there now.');
		StorageSpace::drain_owner(StorageSpace::OWNER_NODE, (int)$node->key);
		$node->set('mgn_uptime_enabled', false);
		$node->set('mgn_enabled', false);
		$note = 'Handed over to ' . $to . ' on ' . gmdate('Y-m-d') . '.';
		if ($folders) {
			$note .= ' Its backup folders (' . implode(', ', $folders) . ') are managed there now: never delete them from '
				. 'Stored Backups here.';
		}
		$node->set('mgn_notes', trim((string)$node->get('mgn_notes') . "\n" . $note));
		$node->save();
		self::retire_emptied_hosts($node);
	}

	/**
	 * A host record is where containers are placed. Once its own machine and
	 * every site on it have been let go, nothing is placed there from here,
	 * and left live it would show on the dashboard as a host with no sites
	 * and an agent that is not paired. It is removed with the last of them;
	 * the nodes' rows and history stay.
	 */
	private static function retire_emptied_hosts(ManagedNode $node): void {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT mgh_managed_host_id FROM mgh_managed_hosts
			 WHERE mgh_delete_time IS NULL AND (mgh_managed_host_id = ? OR mgh_mgn_managed_node_id = ?)');
		$q->execute(array((int)$node->get('mgn_mgh_managed_host_id'), (int)$node->key));
		$left = $db->prepare('SELECT COUNT(*) FROM mgn_managed_nodes
			 WHERE mgn_delete_time IS NULL AND mgn_enabled = true AND (mgn_mgh_managed_host_id = ? OR mgn_managed_node_id = ?)');
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $host_id) {
			$host = new ManagedHost((int)$host_id, TRUE);
			$left->execute(array((int)$host->key, (int)$host->get('mgh_mgn_managed_node_id')));
			if ((int)$left->fetchColumn() === 0) {
				$host->soft_delete();
			}
		}
	}

	/**
	 * Stop handing a machine over. The receiver is told, and refuses the join
	 * if one was filed; a machine that already joined there is not taken back.
	 */
	public static function cancel_out(NodeHandover $row): void {
		if (!$row->is_out() || !$row->is_open()) {
			throw new ManagementHandoverException('That handover is not under way here.');
		}
		$fp = (string)$row->get('nho_fingerprint');
		if ((string)$row->get('nho_state') === NodeHandover::STATE_MOVING) {
			$job = new ManagementJob((int)$row->get('nho_mjb_management_job_id'), TRUE);
			$status = (string)$job->get('mjb_status');
			if ($status === 'running') {
				throw new ManagementHandoverException('The machine is answering the move right now; try again in a minute.');
			}
			if (in_array($status, array('queued', 'pending'), true)) {
				$job->set('mjb_status', 'cancelled');
				$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
				$job->save();
			} elseif ($status === 'completed' && $fp === '') {
				$fp = self::job_fingerprint($job);
			}
		}
		$note = '';
		// A row still sending has nothing there, or only what ages out there unused.
		if ((string)$row->get('nho_state') !== NodeHandover::STATE_SENDING) {
			try {
				$said = self::ask_receiver($row, 'handover_withdraw', $fp);
				if (in_array((string)($said['state'] ?? ''), array(NodeHandover::STATE_JOINED, NodeHandover::STATE_DONE), true)) {
					throw new ManagementHandoverException('It already joined the receiver; it finishes here by itself.');
				}
			} catch (ManagementHandoverException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$note = ' The receiver could not be told (' . $e->getMessage() . '); cancel it there too.';
			}
		}
		self::finish($row, NodeHandover::STATE_CANCELLED, 'Cancelled here.' . $note);
	}

	// ══ The receiver ═════════════════════════════════════════════════════════
	//
	// Nothing lands on a row here until the machine's join is approved: until
	// then the giver still manages it, and a row that changed early would watch
	// it twice, or keep the giver's settings after a cancel. A row watched only
	// from outside has no join to wait for and lands as it is received.

	/** A receiver row older than this that no giver has vouched for is given up. */
	const STALE_DAYS = 7;

	/**
	 * The row a slug would land in here: ['node' => ManagedNode|null, 'refusal' => ''].
	 * A live row is taken back only when no machine is on it or on its way to it:
	 * one watched only from outside, or one whose agent left. Otherwise the
	 * newest hidden row with that slug is taken back, else a new one is made.
	 */
	public static function find_row(string $slug): array {
		foreach (new MultiManagedNode(array('slug' => $slug, 'deleted' => false)) as $live) {
			if (self::has_agent($live)) {
				return array('node' => null, 'refusal' => 'This management node already manages a machine named "' . $slug
					. '" (node #' . (int)$live->key . ').');
			}
			if (!$live->is_operational()) {
				return array('node' => null, 'refusal' => 'A machine named "' . $slug . '" is being installed here (node #'
					. (int)$live->key . ').');
			}
			if (!$live->get('mgn_skip_joinery_checks') && $live->agent_moved_away() === null) {
				return array('node' => null, 'refusal' => 'Node #' . (int)$live->key . ' here, named "' . $slug
					. '", is waiting for its own agent.');
			}
			return array('node' => $live, 'refusal' => '');
		}
		foreach (new MultiManagedNode(array('slug' => $slug, 'deleted' => true), array('mgn_managed_node_id' => 'DESC'), 1) as $old) {
			return array('node' => $old, 'refusal' => '');
		}
		return array('node' => null, 'refusal' => '');
	}

	/** The backup target here that is the same bucket and folder, or null. */
	public static function match_target(array $space): ?BackupTarget {
		foreach (new MultiBackupTarget(array('deleted' => false, 'enabled' => true, 'provider' => (string)($space['provider'] ?? ''))) as $t) {
			try {
				$creds = $t->get_credentials();
			} catch (\Throwable $e) {
				continue;
			}
			$endpoint = is_array($creds) ? (string)($creds['endpoint'] ?? '') : '';
			if (BucketCheck::same_bucket((string)$t->get('bkt_bucket'), $endpoint, (string)($space['bucket'] ?? ''), (string)($space['endpoint'] ?? ''))
					&& $t->prefix() === BackupTarget::normalise_prefix((string)($space['prefix'] ?? ''))) {
				return $t;
			}
		}
		return null;
	}

	/** Is this handover code key no longer usable (withdrawn, switched off or past its time)? */
	private static function key_dead(int $key_id): bool {
		if ($key_id <= 0) {
			return true;
		}
		try {
			$key = new ApiKey($key_id, TRUE);
		} catch (\Throwable $e) {
			return true;
		}
		if (!$key->key || $key->get('apk_delete_time') || !$key->get('apk_is_active')) {
			return true;
		}
		$expires = strtotime((string)$key->get('apk_expires_time') . ' UTC');
		return $expires !== false && $expires <= time();
	}

	/** May the code with $key_id act on this row? Only the code that delivered it. */
	private static function answers_to(NodeHandover $row, int $key_id): bool {
		return $key_id > 0 && (int)$row->get('nho_apk_api_key_id') === $key_id;
	}

	/** What the receiver says about one node: plan, refusals, warnings. */
	public static function receiver_check_one(array $n, int $key_id): array {
		$slug = (string)($n['slug'] ?? '');
		$refusals = array();
		$warnings = array();
		if (!preg_match('/^[a-z0-9-]{1,50}$/', $slug)) {
			return array('plan' => '', 'refusals' => array('Its name "' . $slug . '" is not one this management node can use.'), 'warnings' => array());
		}
		$open = self::open_in($slug);
		if ($open && (int)$open->get('nho_apk_api_key_id') !== $key_id) {
			$refusals[] = 'Another handover of a machine named "' . $slug . '" is under way here.';
		}
		$found = self::find_row($slug);
		if ($found['refusal'] !== '') {
			$refusals[] = $found['refusal'];
		}
		$row = $found['node'];
		$plan = $row ? 'Takes back node #' . (int)$row->key . ($row->get('mgn_delete_time') ? ' (hidden here)' : '') : 'New node';

		foreach ((array)($n['spaces'] ?? array()) as $space) {
			$target = self::match_target((array)$space);
			$where = ($space['bucket'] ?? '') . '/' . ($space['prefix'] ?? '');
			if (!$target) {
				if (($space['state'] ?? '') === StorageSpace::STATE_ACTIVE) {
					$refusals[] = 'No backup target here holds ' . $where . ', where its backups go. Add that target first.';
				} else {
					$warnings[] = 'Older backups in ' . $where . '/' . ($space['folder'] ?? '') . ' stay there, unmanaged: no target here holds that bucket.';
				}
				continue;
			}
			if (!StorageSpace::valid_folder((string)($space['folder'] ?? ''))) {
				$refusals[] = 'Its backup folder "' . ($space['folder'] ?? '') . '" is not a folder name this management node can use.';
				continue;
			}
			$base = StorageSpace::base_for($target, (string)$space['folder']);
			$mine = 0;
			if ($row) {
				foreach (StorageSpace::of_owner(StorageSpace::OWNER_NODE, (int)$row->key) as $s) {
					if ((int)$s->get('sps_bkt_backup_target_id') === (int)$target->key && $s->base() === $base) {
						$mine = (int)$s->key;
					}
				}
			}
			$why = StorageSpace::overlap_refusal((int)$target->key, $base, $mine);
			if ($why !== '') {
				$refusals[] = $why;
			}
		}
		if (!empty($n['cloud']['provider'])) {
			$held = false;
			foreach (new MultiOperatorCloudAccount(array('provider' => (string)$n['cloud']['provider'], 'deleted' => false)) as $acct) {
				if ($acct->usable()) {
					$held = true;
					break;
				}
			}
			if (!$held) {
				$warnings[] = 'This management node holds no usable ' . $n['cloud']['provider'] . ' account, so its server '
					. '(instance ' . ($n['cloud']['instance_id'] ?? '?') . ') will not be on record here: reverse DNS and an address '
					. 'swap wait until the account is added and the server adopted.';
			}
		}
		// Whether its owner has an account here is not said: a code would learn
		// which addresses do. The arrived row's list says it.
		return array('plan' => $plan, 'refusals' => $refusals, 'warnings' => $warnings);
	}

	/** The live account with this email, or null. */
	private static function live_user(string $email): ?User {
		if (trim($email) === '') {
			return null;
		}
		$u = User::GetByEmail($email);
		return ($u && $u->key && !$u->get('usr_delete_time')) ? $u : null;
	}

	/** The open receiver row for a slug, or null. */
	public static function open_in(string $slug): ?NodeHandover {
		foreach (new MultiNodeHandover(array('direction' => NodeHandover::IN, 'slug' => $slug, 'open' => true),
				array('nho_node_handover_id' => 'DESC'), 1) as $row) {
			return $row;
		}
		return null;
	}

	/** The newest receiver row for a slug, in any state, or null. */
	private static function latest_in(string $slug): ?NodeHandover {
		foreach (new MultiNodeHandover(array('direction' => NodeHandover::IN, 'slug' => $slug),
				array('nho_node_handover_id' => 'DESC'), 1) as $row) {
			return $row;
		}
		return null;
	}

	/**
	 * Take a machine in. Its row is chosen and checked now; what it carries is
	 * kept on the receiver row and lands when its join is approved (a row
	 * watched only from outside lands now). Called again for the same slug by
	 * the same code, it answers the same and writes nothing twice.
	 *
	 * @return array{node_id: int} the row it lands in, 0 for a new one
	 */
	public static function receive(array $b, int $key_id, int $user_id): array {
		$slug = (string)($b['slug'] ?? '');
		$latest = self::latest_in($slug);
		if ($latest && !in_array((string)$latest->get('nho_state'), array(NodeHandover::STATE_CANCELLED, NodeHandover::STATE_FAILED), true)
				&& self::answers_to($latest, $key_id)) {
			return array('node_id' => (int)$latest->get('nho_mgn_managed_node_id'));
		}
		$check = self::receiver_check_one($b, $key_id);
		if ($check['refusals']) {
			throw new ManagementHandoverException(implode(' ', $check['refusals']));
		}

		return DbConnector::transaction(function () use ($b, $slug, $key_id, $user_id) {
			$found = self::find_row($slug);
			$watched = ($b['kind'] ?? '') !== 'agent';
			$h = new NodeHandover(NULL);
			$h->set('nho_direction', NodeHandover::IN);
			$h->set('nho_apk_api_key_id', $key_id);
			$h->set('nho_slug', $slug);
			$stored = $b;
			unset($stored['api_secret_key']);
			$h->set('nho_bundle', json_encode($stored));
			if (!empty($b['api_public_key']) && !empty($b['api_secret_key'])) {
				// The node's API key pair waits sealed until it lands.
				$h->set_code(array('public' => (string)$b['api_public_key'], 'secret' => (string)$b['api_secret_key']));
			}
			$h->set('nho_reused', $found['node'] !== null);
			$h->set('nho_reused_was_deleted', $found['node'] && $found['node']->get('mgn_delete_time'));
			$h->set('nho_mgn_managed_node_id', $found['node'] ? (int)$found['node']->key : null);
			$h->set('nho_usr_user_id', $user_id);
			$h->set('nho_state', NodeHandover::STATE_RECEIVED);
			$h->set('nho_message', 'Waiting for the giver to vouch for the machine\'s new key.');
			$h->save();
			if ($watched) {
				$node = self::land($h);
				self::finish($h, NodeHandover::STATE_DONE, 'Arrived; watched from here.');
				return array('node_id' => (int)$node->key);
			}
			return array('node_id' => $found['node'] ? (int)$found['node']->key : 0);
		});
	}

	/**
	 * Land a received machine on its row: the row taken back or made, the
	 * giver's settings, owner, API key pair and backup folders. Returns the node.
	 */
	private static function land(NodeHandover $row): ManagedNode {
		$b = $row->bundle();
		$slug = (string)$row->get('nho_slug');
		$found = self::find_row($slug);
		if ($found['refusal'] !== '') {
			throw new ManagementHandoverException($found['refusal']);
		}
		$node = $found['node'];
		$planned = (int)$row->get('nho_mgn_managed_node_id');
		if ($planned > 0 && (!$node || (int)$node->key !== $planned)) {
			throw new ManagementHandoverException('Node #' . $planned . ', which it was to land in, changed here since it was received.');
		}
		$was_deleted = $node && $node->get('mgn_delete_time');
		if ($node === null) {
			$node = new ManagedNode(NULL);
			$node->set('mgn_slug', $slug);
		}
		foreach (self::CARRIED as $column) {
			if (array_key_exists($column, (array)($b['settings'] ?? array()))) {
				$node->set($column, $b['settings'][$column]);
			}
		}
		$node->set('mgn_enabled', true);
		// A row taken back may say its agent left; it is arriving now.
		$node->set('mgn_agent_left_time', null);
		$node->set('mgn_agent_left_to', null);
		$owner = self::live_user((string)($b['owner'] ?? ''));
		if ($owner) {
			$node->set('mgn_owner_usr_user_id', (int)$owner->key);
		}
		$node->save();
		$node->load();
		if ($was_deleted) {
			$node->undelete();
			$node = new ManagedNode((int)$node->key, TRUE);
		}
		$pair = $row->code();
		if (!empty($b['api_public_key'])) {
			$node->set('mgn_api_public_key', (string)$b['api_public_key']);
			$node->set_api_secret_key($pair['secret'] ?? null);
			$node->save();
		}
		self::place_spaces($node, (array)($b['spaces'] ?? array()));
		if ($node->get('mgn_web_root') && !StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node->key)) {
			$node->open_default_backup_space();
		}
		$row->set('nho_mgn_managed_node_id', (int)$node->key);
		return $node;
	}

	/**
	 * Open the giver's folders here: the active one takes the node's new
	 * backups (anything active here on another target drains), a draining one
	 * stays listable, restorable and pruned by retention.
	 */
	private static function place_spaces(ManagedNode $node, array $spaces): void {
		foreach ($spaces as $space) {
			$target = self::match_target((array)$space);
			if (!$target) {
				continue;
			}
			$active = ($space['state'] ?? '') === StorageSpace::STATE_ACTIVE;
			StorageSpace::open($target, StorageSpace::OWNER_NODE, (int)$node->key, (string)$space['folder'],
				$active ? StorageSpace::STATE_ACTIVE : StorageSpace::STATE_DRAINING);
		}
	}

	/** The receiver row a giver's code is asking about, or an exception. */
	private static function asked_row(int $node_id, string $slug, int $key_id): NodeHandover {
		$row = self::latest_in($slug);
		// A new machine was answered as 0, and gets its row only when it lands: 0 still names it after.
		$mine = $row ? (int)$row->get('nho_mgn_managed_node_id') : 0;
		if (!$row || !self::answers_to($row, $key_id) || ($node_id > 0 && $mine !== $node_id)) {
			throw new ManagementHandoverException('No handover of "' . $slug . '" by this code is on record here.');
		}
		return $row;
	}

	/**
	 * The giver vouches for the key the machine will join with, and asks after
	 * it: asked again, it answers where the arrival stands. The join itself is
	 * approved by Advance Management Handovers, within the minute.
	 *
	 * @return array{state: string, message: string, heard: bool, node_id: int}
	 */
	public static function vouch(int $node_id, string $slug, string $fingerprint, int $key_id): array {
		if (!preg_match('/^[0-9a-f]{16}$/', $fingerprint)) {
			throw new ManagementHandoverException('A fingerprint is 16 hex characters.');
		}
		$row = self::asked_row($node_id, $slug, $key_id);
		$state = (string)$row->get('nho_state');
		if ($state === NodeHandover::STATE_RECEIVED || $state === NodeHandover::STATE_VOUCHED) {
			if ((string)$row->get('nho_fingerprint') !== $fingerprint) {
				$row->set('nho_fingerprint', $fingerprint);
				$row->set('nho_state', NodeHandover::STATE_VOUCHED);
				$row->set('nho_message', 'Expecting key ' . $fingerprint . '.');
				$row->save();
			}
			// A handover started again keeps the agent's staged key, whose join an
			// earlier cancel refused, and the agent does not file a refused one again.
			foreach (new MultiAgentJoinRequest(array('ajr_fingerprint' => $fingerprint, 'status' => AgentJoinRequest::STATUS_REJECTED,
					'deleted' => false)) as $refused) {
				if ((string)$refused->get('ajr_claimed_name') === $slug) {
					$refused->reopen();
				}
			}
		} elseif (in_array($state, array(NodeHandover::STATE_JOINED, NodeHandover::STATE_DONE), true)
				&& (string)$row->get('nho_fingerprint') !== $fingerprint) {
			throw new ManagementHandoverException('"' . $slug . '" already joined here with another key.');
		}
		return self::standing($row);
	}

	/**
	 * The giver takes a machine back before it joined: its receiver row ends,
	 * and its join (by the fingerprint given or vouched) is refused, so the
	 * agent stays where it is. A machine that already joined is not undone.
	 *
	 * @return array{state: string, message: string, heard: bool}
	 */
	public static function withdraw(int $node_id, string $slug, string $fingerprint, int $key_id): array {
		$row = self::asked_row($node_id, $slug, $key_id);
		if (in_array((string)$row->get('nho_state'), array(NodeHandover::STATE_RECEIVED, NodeHandover::STATE_VOUCHED), true)) {
			self::cancel_in($row, 'Withdrawn by the giver.', $fingerprint);
		}
		return self::standing($row);
	}

	/** Where a receiver row stands, for the giver. heard: the agent has polled here since it joined. */
	private static function standing(NodeHandover $row): array {
		$state = (string)$row->get('nho_state');
		$heard = false;
		if (in_array($state, array(NodeHandover::STATE_JOINED, NodeHandover::STATE_DONE), true) && ($node = $row->node())) {
			$heard = self::has_agent($node) && trim((string)$node->get('mgn_agent_last_poll')) !== '';
		}
		return array('state' => $state, 'message' => (string)$row->get('nho_message'), 'heard' => $heard,
			'node_id' => (int)$row->get('nho_mgn_managed_node_id'));
	}

	/** The pending join this receiver row vouches for, or null. */
	public static function vouched_request(NodeHandover $row, string $fingerprint = ''): ?AgentJoinRequest {
		$fingerprint = $fingerprint !== '' ? $fingerprint : (string)$row->get('nho_fingerprint');
		if ($fingerprint === '') {
			return null;
		}
		foreach (AgentJoinRequest::pending() as $request) {
			if ((string)$request->get('ajr_fingerprint') === $fingerprint
					&& (string)$request->get('ajr_claimed_name') === (string)$row->get('nho_slug')
					&& !$request->is_expired()) {
				return $request;
			}
		}
		return null;
	}

	/** One step for one receiver row. Never throws. */
	public static function advance_in(NodeHandover $row): void {
		try {
			switch ((string)$row->get('nho_state')) {
				case NodeHandover::STATE_RECEIVED:
					$made = strtotime((string)$row->get('nho_create_time') . ' UTC');
					if ($made !== false && time() - $made > self::STALE_DAYS * 86400) {
						self::cancel_in($row, 'Given up: the giver did not vouch for a key within ' . self::STALE_DAYS . ' days.');
					}
					return;

				case NodeHandover::STATE_VOUCHED:
					$request = self::vouched_request($row);
					if (!$request) {
						self::say($row, 'Expecting key ' . $row->get('nho_fingerprint') . '; its join has not arrived yet.');
						return;
					}
					DbConnector::transaction(function () use ($row, $request) {
						$node = self::land($row);
						if (self::has_agent($node)) {
							throw new ManagementHandoverException('Node #' . (int)$node->key . ' has an agent here already; nothing was approved.');
						}
						AgentChannelEndpoint::approveJoin($request, $node);
						$request = new AgentJoinRequest((int)$request->key, TRUE);
						$request->set('ajr_decided_by', 'handover');
						$request->save();
						$row->set('nho_state', NodeHandover::STATE_JOINED);
						self::say($row, 'Joined.');
					});
					error_log('JOIN APPROVED BY HANDOVER: "' . $row->get('nho_slug') . '" key ' . $row->get('nho_fingerprint')
						. ' onto node #' . (int)$row->get('nho_mgn_managed_node_id'));
					return;

				case NodeHandover::STATE_JOINED:
					$node = $row->node();
					if (!$node) {
						self::finish($row, NodeHandover::STATE_FAILED, 'The node was deleted here.');
						return;
					}
					$owed = self::finish_arrival($node, $row);
					self::finish($row, NodeHandover::STATE_DONE, $owed ? implode(' ', $owed) : 'Arrived.');
					return;
			}
		} catch (\Throwable $e) {
			$row = new NodeHandover((int)$row->key, TRUE);
			self::say($row, 'Not yet: ' . $e->getMessage() . ' (tried again in a minute)');
		}
	}

	/** After the join: its cloud server on record here, and a status check. Returns what is still owed. */
	private static function finish_arrival(ManagedNode $node, NodeHandover $row): array {
		$owed = array();
		$cloud = $row->bundle()['cloud'] ?? null;
		if (is_array($cloud) && !empty($cloud['instance_id'])) {
			$refused = CloudServerAdoption::refusals($node);
			if (!$refused) {
				try {
					CloudServerAdoption::adopt($node, (int)$row->get('nho_usr_user_id'), (string)$cloud['instance_id']);
				} catch (\Throwable $e) {
					$owed[] = 'Its cloud server is not on record here: ' . $e->getMessage();
				}
			} elseif (($mismatch = self::cloud_mismatch($node, $row)) !== '') {
				$owed[] = $mismatch;
			}
		}
		try {
			ManagementJob::createFromBuild($node->key, 'check_status', JobCommandBuilder::build_check_status($node), null,
				(int)$row->get('nho_usr_user_id') ?: null);
		} catch (\Throwable $e) {
			// The hourly check asks anyway.
		}
		return $owed;
	}

	/** A sentence when the node's cloud record here names another server than the one the giver named, else ''. */
	private static function cloud_mismatch(ManagedNode $node, NodeHandover $row): string {
		$want = (string)($row->bundle()['cloud']['instance_id'] ?? '');
		$have = CloudServerAdoption::existing($node) ?: HeldCloudAccounts::host_server_record($node);
		if ($want === '' || !$have || (string)$have->get('cvp_instance_id') === $want) {
			return '';
		}
		return 'Its cloud record here (provision #' . (int)$have->key . ') names instance ' . $have->get('cvp_instance_id')
			. ', but it came from instance ' . $want . '. Retire that record, then Adopt cloud server on its page.';
	}

	/**
	 * End an arrival that has not joined. Nothing had landed on a row, so
	 * nothing is put back; its join (by the vouched fingerprint, or the one the
	 * giver names) is refused, so the machine stays with the giver.
	 */
	public static function cancel_in(NodeHandover $row, string $why = 'Cancelled here.', string $fingerprint = ''): void {
		if ($row->is_out() || !in_array((string)$row->get('nho_state'), array(NodeHandover::STATE_RECEIVED, NodeHandover::STATE_VOUCHED), true)) {
			throw new ManagementHandoverException('Only an arrival that has not joined can be cancelled.');
		}
		$refused = 0;
		foreach (array_unique(array_filter(array((string)$row->get('nho_fingerprint'), $fingerprint))) as $fp) {
			if (preg_match('/^[0-9a-f]{16}$/', $fp) && ($request = self::vouched_request($row, $fp))) {
				$request->set('ajr_status', AgentJoinRequest::STATUS_REJECTED);
				$request->save();
				$refused++;
			}
		}
		self::finish($row, NodeHandover::STATE_CANCELLED, $why . ($refused ? ' Its join was refused.' : ''));
	}

	/** What is still owed for an arrived node, one sentence each. */
	public static function owed(NodeHandover $row): array {
		$node = $row->node();
		if (!$node || $node->get('mgn_delete_time')) {
			return array();
		}
		$owed = array();
		$b = $row->bundle();
		if (!empty($b['cloud']['instance_id']) && trim((string)$node->get('mgn_container_name')) === '') {
			if (!CloudServerAdoption::existing($node) && !HeldCloudAccounts::host_server_record($node)) {
				$owed[] = 'Its cloud server is not on record: add the account, then Adopt cloud server on its page.';
			} elseif (($mismatch = self::cloud_mismatch($node, $row)) !== '') {
				$owed[] = $mismatch;
			}
		}
		if (!empty($b['owner']) && !(int)$node->get('mgn_owner_usr_user_id')) {
			$owed[] = 'Its owner (' . $b['owner'] . ') has no account here.';
		}
		if (($b['kind'] ?? '') === 'agent') {
			if (!self::has_agent($node)) {
				$owed[] = 'Its agent has not joined.';
			} elseif (!$node->get('mgn_agent_last_poll')) {
				$owed[] = 'Its agent has not been heard from yet.';
			}
			if ($node->get('mgn_web_root') && !StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node->key)) {
				$owed[] = 'Its backups have nowhere to go here.';
			}
		}
		return $owed;
	}

	/**
	 * A code stays good while a machine it delivered is still arriving: the
	 * giver needs it to vouch, and its own machine goes after the others.
	 */
	private static function keep_codes_alive(): void {
		$until = time() + self::CODE_HOURS * 3600;
		$seen = array();
		foreach (new MultiNodeHandover(array('direction' => NodeHandover::IN, 'open' => true)) as $row) {
			$id = (int)$row->get('nho_apk_api_key_id');
			if ($id <= 0 || isset($seen[$id]) || self::key_dead($id)) {
				continue;
			}
			$seen[$id] = true;
			$key = new ApiKey($id, TRUE);
			$expires = strtotime((string)$key->get('apk_expires_time') . ' UTC');
			if ($expires === false || $expires < $until - 3600) {
				$key->set('apk_expires_time', gmdate('Y-m-d H:i:s', $until));
				$key->save();
			}
		}
	}

	// ══ Both ═════════════════════════════════════════════════════════════════

	/** Every open row, one step each. Returns how many were looked at. */
	public static function advance(): int {
		self::keep_codes_alive();
		$n = 0;
		foreach (new MultiNodeHandover(array('open' => true), array('nho_node_handover_id' => 'ASC')) as $row) {
			$n++;
			if ($row->is_out()) {
				self::advance_out($row);
			} else {
				self::advance_in($row);
			}
		}
		self::refuse_stray_joins();
		self::retire_handed_over_hosts();
		return $n;
	}

	/**
	 * Remove every host record all of whose machines were handed over from
	 * here. let_go() does this as the last node goes; this catches a host
	 * emptied by a handover that finished before that was so, and one whose
	 * removal was interrupted. Returns how many were removed.
	 */
	public static function retire_handed_over_hosts(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare(
			"SELECT h.mgh_managed_host_id FROM mgh_managed_hosts h
			  WHERE h.mgh_delete_time IS NULL
			    AND EXISTS (SELECT 1 FROM mgn_managed_nodes n JOIN nho_node_handovers o ON o.nho_mgn_managed_node_id = n.mgn_managed_node_id
			                 WHERE (n.mgn_mgh_managed_host_id = h.mgh_managed_host_id OR n.mgn_managed_node_id = h.mgh_mgn_managed_node_id)
			                   AND o.nho_direction = ? AND o.nho_state = ?)
			    AND NOT EXISTS (SELECT 1 FROM mgn_managed_nodes n
			                     WHERE (n.mgn_mgh_managed_host_id = h.mgh_managed_host_id OR n.mgn_managed_node_id = h.mgh_mgn_managed_node_id)
			                       AND n.mgn_delete_time IS NULL AND n.mgn_enabled = true)");
		$q->execute(array(NodeHandover::OUT, NodeHandover::STATE_DONE));
		$removed = 0;
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $host_id) {
			(new ManagedHost((int)$host_id, TRUE))->soft_delete();
			$removed++;
		}
		return $removed;
	}

	/**
	 * Refuse the join a machine filed for an arrival that already ended here.
	 * The giver can ask a machine to move just before it hears that the arrival
	 * was cancelled, or after its code was withdrawn, and an agent renews an
	 * unanswered join for ever. Only a pending join under the arrival's name,
	 * filed since the arrival was received, while no other arrival of that name
	 * is open; a later handover of the machine reopens it (vouch). Returns how
	 * many were refused.
	 */
	public static function refuse_stray_joins(): int {
		$refused = 0;
		$recent = time() - self::STALE_DAYS * 86400;
		foreach (array(NodeHandover::STATE_CANCELLED, NodeHandover::STATE_FAILED) as $state) {
			foreach (new MultiNodeHandover(array('direction' => NodeHandover::IN, 'state' => $state)) as $row) {
				$ended = strtotime((string)($row->get('nho_done_time') ?: $row->get('nho_update_time')) . ' UTC');
				$slug = (string)$row->get('nho_slug');
				if ($ended === false || $ended < $recent || self::open_in($slug)) {
					continue;
				}
				foreach (new MultiAgentJoinRequest(array('status' => AgentJoinRequest::STATUS_PENDING, 'ajr_claimed_name' => $slug,
						'created_after' => (string)$row->get('nho_create_time'), 'deleted' => false)) as $request) {
					$request->set('ajr_status', AgentJoinRequest::STATUS_REJECTED);
					$request->save();
					$refused++;
				}
			}
		}
		return $refused;
	}

	private static function say(NodeHandover $row, string $message, bool $touch = true): void {
		if (!$touch) {
			// Said without moving the clock a slow wait is measured from.
			NodeHandover::updateColumns((int)$row->key, array('nho_message' => $message));
			return;
		}
		$row->set('nho_message', $message);
		$row->save();
	}

	private static function finish(NodeHandover $row, string $state, string $message): void {
		$row->set('nho_state', $state);
		$row->set('nho_message', $message);
		if ($state === NodeHandover::STATE_DONE) {
			$row->set('nho_done_time', gmdate('Y-m-d H:i:s'));
		}
		$row->save();
	}
}
