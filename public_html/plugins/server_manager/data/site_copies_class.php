<?php
/**
 * SiteCopy - one site copied onto a new server, and kept dormant there
 * (specs/site_copy.md WP8).
 *
 * The record of a copy from its start to its discard: which node is copied
 * (the source), the dormant copy's node row once it exists, the release the
 * copy was installed at, and the copy run in progress or the last one. A copy
 * run is several agent jobs over minutes or hours (the export waits for the
 * source owner's approval), so it is a tracked record like a staged rollout:
 * it survives a reload, shows where it is, and SiteCopyRunner moves it. This
 * class only holds it.
 *
 * scp_steps is the current or last run, in order, one entry per job:
 *   {op, on: source|copy|host|source_host|copy_host, job_id, verdict, reason}
 * (host is a container source's old host, holding its old container;
 * source_host and copy_host are the hosts of a copy onto a host, as the
 * switch-over recorded them before the rows swapped.)
 * verdict is one of pending | running | passed | failed | skipped.
 *
 * scp_status:
 *   waiting    - the copy's server is being created, or the owner's own server
 *                has not joined yet; the first run starts once it has
 *   copying    - a run is in progress
 *   dormant    - the last run passed; the copy is quiet and current as of it
 *   halted     - the last run stopped, and why is in scp_halt_reason
 *   discarded  - the owner discarded the copy; its server is theirs to delete
 *
 * and the switch-over's (WP7a), each a run of steps like a copy run:
 *   freezing   - the source is frozen and the final copy runs
 *   ready      - the final copy matched exactly; the source is still frozen,
 *                waiting for the owner to move the address
 *   starting   - the address points at the copy; it takes the source's node
 *                id and starts as the site
 *   switched   - the copy is the site; the way back is still open. A switch by
 *                DNS (dns, manual) watches the public resolvers here until the
 *                move has settled (scp_switch's watch)
 *   settling   - a DNS move has settled: the old server stops forwarding and
 *                the copy stops believing it
 *   undoing    - an address swap that did not prove itself is being undone;
 *                it ends ready again, with the source still frozen
 *   returning  - going back: the source is being started again
 *   finished   - the owner kept the switch-over; the old server is theirs to
 *                delete
 *
 * scp_switch is the switch-over's record: the phase it is in or stopped in
 * (freeze, start, settle, undo, return), how the address moves (proxied_origin,
 * ip_swap, dns, manual), the zone and each record moved (id, type, name, from, to)
 * or the swap's plan (each machine's instance, address and reverse DNS), and
 * when it was frozen, moved, proven and moved back.
 *
 * scp_from is whether the source is alive, whatever the target
 * (specs/site_copy_anything_to_anything.md D5): 'source', a running site,
 * frozen at the switch and copied one last time; or 'backups', a site whose
 * server is dead or will not come back, never asked anything. A copy of a dead
 * site gets its chain's key from the owner's recovery key, typed on the copy's
 * own page, and its census is judged alone.
 *
 * scp_mgh_managed_host_id is the host a copy is installed on as a container
 * (specs/site_container_engine.md D9), empty for a copy on a server of its
 * own; scp_install_job_id is the host's site_install job that made it, and
 * scp_expected_site_key the key its install printed for its agent. Such a
 * copy's runs always take the chain's key from the owner's recovery key, alive
 * source or dead (runs_from_backups()); a living source is still frozen and
 * copied once more at the switch.
 *
 * @version 1.9 - visitors_forwarded(): a copy that started before its address moved serves visitors through the old server
 * @version 1.8 - copy_is_the_site(): when nothing done on the copy is undone any more
 * @version 1.7 - frozen_for_visitors(): not once the copy answers, the letting go included
 * @version 1.6 - scp_dns_credential: the DNS token typed to start a switch-over, sealed, held until the
 *                switch-over is kept or gone back from, or DNS_CREDENTIAL_HOURS pass, so it is typed once
 * @version 1.5 - the settling status: a DNS move that has settled lets go of the old server's forward
 * @version 1.4 - scp_from says whether the source is alive, for every target; runs_from_backups(): how a run gets
 *                its data (specs/site_copy_anything_to_anything.md D5)
 * @version 1.3 - scp_mgh_managed_host_id and scp_install_job_id: a copy onto a host, as a container
 *                (specs/site_container_engine.md D9)
 * @version 1.2 - scp_from (a copy from backups, site_copy.md WP10) and the undoing status (an IP swap undone, WP12)
 * @version 1.1 - the switch-over's statuses and scp_switch (site_copy.md WP7a)
 * @version 1.0
 */

class SiteCopyException extends SystemBaseException {}

class SiteCopy extends SystemBase {
	public static $prefix = 'scp';
	public static $tablename = 'scp_site_copies';
	public static $access_class = 'config';
	public static $pkey_column = 'scp_site_copy_id';

	public static $json_vars = array('scp_steps', 'scp_census', 'scp_switch');

	const STATUS_WAITING   = 'waiting';
	const STATUS_COPYING   = 'copying';
	const STATUS_DORMANT   = 'dormant';
	const STATUS_HALTED    = 'halted';
	const STATUS_DISCARDED = 'discarded';
	const STATUS_FREEZING  = 'freezing';
	const STATUS_READY     = 'ready';
	const STATUS_STARTING  = 'starting';
	const STATUS_SWITCHED  = 'switched';
	const STATUS_RETURNING = 'returning';
	const STATUS_FINISHED  = 'finished';
	const STATUS_UNDOING   = 'undoing';
	const STATUS_SETTLING  = 'settling';

	const FROM_SOURCE  = 'source';
	const FROM_BACKUPS = 'backups';

	/** The statuses in which a run of steps is moving. */
	const MOVING_STATUSES = array(self::STATUS_COPYING, self::STATUS_FREEZING, self::STATUS_STARTING, self::STATUS_UNDOING,
		self::STATUS_RETURNING, self::STATUS_SETTLING);

	/** The words each status shows. */
	const STATUS_LABELS = array(
		self::STATUS_WAITING   => 'Waiting for the new server',
		self::STATUS_COPYING   => 'Copying',
		self::STATUS_DORMANT   => 'Dormant copy, current',
		self::STATUS_HALTED    => 'Stopped',
		self::STATUS_DISCARDED => 'Discarded',
		self::STATUS_FREEZING  => 'Switching over: the final copy',
		self::STATUS_READY     => 'Switching over: ready to move the address',
		self::STATUS_STARTING  => 'Switching over: starting the copy as the site',
		self::STATUS_SWITCHED  => 'Switched over',
		self::STATUS_UNDOING   => 'Switching over: putting the address back',
		self::STATUS_RETURNING => 'Going back',
		self::STATUS_FINISHED  => 'Switch-over finished',
		self::STATUS_SETTLING  => 'Switched over: letting go of the old address',
	);

	public static $field_specifications = array(
		'scp_site_copy_id'       => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'scp_source_node_id'     => array('type'=>'int8'),
		'scp_copy_node_id'       => array('type'=>'int8'),
		// The provision when the management node creates the copy's server;
		// empty when the owner brings their own.
		'scp_cvp_customer_cloud_provision_id' => array('type'=>'int8'),
		// The host a copy is installed on as a container (see the header), and
		// that host's site_install job.
		'scp_mgh_managed_host_id' => array('type'=>'int8'),
		'scp_install_job_id'     => array('type'=>'int8'),
		// The fingerprint of the key the copy's site agent was made with, as its
		// install printed it: its join is approved when it carries that key.
		'scp_expected_site_key'  => array('type'=>'varchar(16)'),
		'scp_release'            => array('type'=>'varchar(20)', 'required'=>true, 'is_nullable'=>false),
		'scp_status'             => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'waiting'),
		// Where the copy comes from: the live source, or its backups (see the header).
		'scp_from'               => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'source'),
		'scp_steps'              => array('type'=>'jsonb'),
		'scp_chain_id'           => array('type'=>'varchar(64)'),
		// The newest upload time of the chain the run applied: what the copy is
		// current as of.
		'scp_chain_time'         => array('type'=>'varchar(40)'),
		// The last run's census comparison (SiteCensus::compare's verdict).
		'scp_census'             => array('type'=>'jsonb'),
		// The path that sets the copy's look cookie, as its import reported it.
		'scp_look_path'          => array('type'=>'varchar(64)'),
		'scp_halt_reason'        => array('type'=>'text'),
		// The switch-over's record (see the header).
		'scp_switch'             => array('type'=>'jsonb'),
		'scp_dns_credential'     => array('type'=>'text'),
		'scp_run_started_time'   => array('type'=>'timestamp(6)'),
		'scp_last_copied_time'   => array('type'=>'timestamp(6)'),
		'scp_created_by'         => array('type'=>'int8'),
		'scp_create_time'        => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'scp_update_time'        => array('type'=>'timestamp(6)'),
		'scp_delete_time'        => array('type'=>'timestamp(6)'),
	);

	protected static $foreign_key_actions = [
		'scp_created_by'     => ['action' => 'null', 'source_table' => 'usr_users'],
		'scp_source_node_id' => ['action' => 'null', 'source_table' => 'mgn_managed_nodes'],
		'scp_copy_node_id'   => ['action' => 'null', 'source_table' => 'mgn_managed_nodes'],
		'scp_cvp_customer_cloud_provision_id' => ['action' => 'null', 'source_table' => 'cvp_customer_cloud_provisions'],
		'scp_mgh_managed_host_id' => ['action' => 'null', 'source_table' => 'mgh_managed_hosts'],
	];

	/** The run's steps as an array. */
	public function steps(): array {
		$steps = $this->get('scp_steps');
		if (is_string($steps)) {
			$steps = json_decode($steps, true);
		}
		return is_array($steps) ? array_values($steps) : array();
	}

	public function set_steps(array $steps): void {
		$this->set('scp_steps', array_values($steps));
	}

	/** The last run's census verdict, or null. */
	public function census(): ?array {
		$c = $this->get('scp_census');
		if (is_string($c)) {
			$c = json_decode($c, true);
		}
		return is_array($c) ? $c : null;
	}

	/** The switch-over's record, or an empty array before one starts. */
	public function switch_record(): array {
		$s = $this->get('scp_switch');
		if (is_string($s)) {
			$s = json_decode($s, true);
		}
		return is_array($s) ? $s : array();
	}

	/**
	 * Whether the copy is the site now: the site's address is at it, the old
	 * server passes its visitors to it, or its last steps, after the switch,
	 * are running or stopped. Open to everyone, so nothing done there is
	 * undone. A switch gone back puts the address at the source again.
	 */
	public function copy_is_the_site(): bool {
		$switch = $this->switch_record();
		return ($switch['phase'] ?? '') === 'settle' || ($switch['address_at'] ?? '') === 'copy' || $this->visitors_forwarded();
	}

	/**
	 * Does the old server pass visitors to the copy, which answers them as the
	 * site: its forward is on, and the certificate the copy was to be issued
	 * is there. True before the address has moved, where the copy starts first.
	 */
	public function visitors_forwarded(): bool {
		$switch = $this->switch_record();
		if (empty($switch['start_first']) || ($switch['phase'] ?? '') !== 'start') {
			return false;
		}
		$forwards = false;
		foreach ($this->steps() as $s) {
			if ($s['op'] === 'site_quiet' && ($s['arg'] ?? '') === 'forward') {
				$forwards = $s['verdict'] === 'passed';
			} elseif ($s['op'] === 'provision_certificate' && $s['verdict'] !== 'passed') {
				return false;
			}
		}
		return $forwards;
	}

	public function set_switch_record(array $record): void {
		$this->set('scp_switch', $record);
	}

	/** How long a switch-over's DNS token is held at most. */
	const DNS_CREDENTIAL_HOURS = 72;

	/**
	 * Hold the DNS token typed to start a switch-over, so its later presses
	 * (move the address, go back, keep) do not ask again. Sealed with this
	 * site's secret key, in a column of its own and never in scp_switch, which
	 * pages and reports print. Where this install has no secret key nothing
	 * is held, and every press asks: a token is never stored readable.
	 *
	 * @return bool whether it is held
	 */
	public function hold_dns_credential(string $driver_class, array $credential): bool {
		try {
			$box = new SecretBox();
		} catch (\Throwable $e) {
			return false;
		}
		try {
			$sealed = $box->seal('scp_site_copies.scp_dns_credential',
				json_encode(array('class' => $driver_class, 'credential' => $credential, 'held' => time())));
		} catch (\Throwable $e) {
			// The press this follows has already worked: not holding the token
			// costs a second entry, and must not read as the press failing.
			error_log('[site_copy] the DNS token for copy ' . (int)$this->key . ' was not held: ' . $e->getMessage());
			return false;
		}
		$this->set('scp_dns_credential', $sealed);
		$this->save();
		return true;
	}

	/**
	 * The held token, for the driver class asked: array(class, credential,
	 * held) or null. One that is past its hours, cannot be opened, or is for
	 * another DNS host is no token.
	 */
	public function held_dns_credential(string $driver_class = ''): ?array {
		$stored = trim((string)$this->get('scp_dns_credential'));
		if ($stored === '' || !SecretBox::looksEncrypted($stored)) {
			return null;
		}
		try {
			$opened = (new SecretBox())->open($stored);
		} catch (\Throwable $e) {
			return null;
		}
		$held = $opened['value'] !== null ? json_decode($opened['value'], true) : null;
		if (!is_array($held) || !is_array($held['credential'] ?? null) || empty($held['class'])
				|| time() - (int)($held['held'] ?? 0) > self::DNS_CREDENTIAL_HOURS * 3600
				|| ($driver_class !== '' && $held['class'] !== $driver_class)) {
			return null;
		}
		return $held;
	}

	/** Erase the held token. */
	public function drop_dns_credential(): void {
		if (trim((string)$this->get('scp_dns_credential')) !== '') {
			$this->set('scp_dns_credential', null);
			$this->save();
		}
	}

	/** Is this a copy installed on a host as a container (D9)? */
	public function on_host(): bool {
		return (int)$this->get('scp_mgh_managed_host_id') > 0;
	}

	/** Is the source dead (or never coming back), so it is asked nothing? */
	public function from_backups(): bool {
		return (string)$this->get('scp_from') === self::FROM_BACKUPS;
	}

	/** Is the source a running site, frozen and copied once more at the switch? */
	public function source_alive(): bool {
		return !$this->from_backups();
	}

	/**
	 * Whether visitors of the source's name meet its maintenance page: it was
	 * frozen for the switch-over and the copy does not answer for it yet. Not
	 * once the address names the copy and it is starting, or the old server
	 * passes them to it, nor from then on, while the old server is let go
	 * (settle) included.
	 */
	public function frozen_for_visitors(): bool {
		$switch = $this->switch_record();
		$dead_source = $this->from_backups() && !$this->on_host();
		return !$dead_source && !empty($switch['frozen_time'])
			&& ($switch['phase'] ?? '') !== 'settle'
			&& !($this->status() === self::STATUS_STARTING && ($switch['address_at'] ?? '') === 'copy')
			&& !$this->visitors_forwarded()
			&& !in_array($this->status(), array(self::STATUS_SWITCHED, self::STATUS_RETURNING), true);
	}

	/**
	 * Do this copy's runs take their data from backups with the owner's
	 * recovery key (a dead source, or any copy onto a host), rather than
	 * from the source's own export?
	 */
	public function runs_from_backups(): bool {
		return $this->from_backups() || $this->on_host();
	}

	public function status(): string {
		return (string)$this->get('scp_status');
	}

	public function status_label(): string {
		if ($this->status() === self::STATUS_READY && !empty($this->switch_record()['start_first'])) {
			return 'Switching over: ready to start the copy';
		}
		return self::STATUS_LABELS[$this->status()] ?? $this->status();
	}

	/** Whether this copy is still the source's copy (anything but discarded or finished). */
	public function is_live(): bool {
		return !in_array($this->status(), array(self::STATUS_DISCARDED, self::STATUS_FINISHED), true)
			&& !$this->get('scp_delete_time');
	}

	/** The source's live copy, or null. There is at most one. */
	public static function live_for_source(int $source_id): ?SiteCopy {
		foreach (new MultiSiteCopy(array('source_node_id' => $source_id, 'deleted' => false),
				array('scp_site_copy_id' => 'DESC')) as $c) {
			if ($c->is_live()) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * The source's most recent copy that ended (discarded, or a switch-over
	 * kept) within $days, or null: its server is still the owner's to delete.
	 */
	public static function recently_ended_for_source(int $source_id, int $days = 7): ?SiteCopy {
		foreach (new MultiSiteCopy(array('source_node_id' => $source_id, 'deleted' => false),
				array('scp_update_time' => 'DESC'), 1) as $c) {
			$when = strtotime((string)$c->get('scp_update_time') . ' UTC');
			return (!$c->is_live() && $when && time() - $when < $days * 86400) ? $c : null;
		}
		return null;
	}

	/** The live copy whose copy row is this node, or null. */
	public static function live_for_copy_node(int $node_id): ?SiteCopy {
		foreach (new MultiSiteCopy(array('copy_node_id' => $node_id, 'deleted' => false),
				array('scp_site_copy_id' => 'DESC')) as $c) {
			if ($c->is_live()) {
				return $c;
			}
		}
		return null;
	}

	public function save($debug = false) {
		$this->set('scp_update_time', gmdate('Y-m-d H:i:s'));
		return parent::save($debug);
	}
}

class MultiSiteCopy extends SystemMultiBase {
	protected static $model_class = 'SiteCopy';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];
		if (isset($this->options['status'])) {
			$filters['scp_status'] = [$this->options['status'], PDO::PARAM_STR];
		}
		if (isset($this->options['source_node_id'])) {
			$filters['scp_source_node_id'] = [(int)$this->options['source_node_id'], PDO::PARAM_INT];
		}
		if (isset($this->options['copy_node_id'])) {
			$filters['scp_copy_node_id'] = [(int)$this->options['copy_node_id'], PDO::PARAM_INT];
		}
		return $this->_get_resultsv2('scp_site_copies', $filters, $this->order_by, $only_count, $debug);
	}
}
