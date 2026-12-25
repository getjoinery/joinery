<?php
/**
 * ManagedHost - the placement record for a Docker box: which container sites
 * live on which machine. The machine itself is a ManagedNode in machine posture
 * (no container name, no web root), named here by mgh_mgn_managed_node_id. A
 * bare machine is only a node — its box identity IS its node — and has no
 * record here.
 *
 * @version 1.16 - account(): a server a member added from their account is filed only with that member's own record,
 *                or with the record it already stands on
 * @version 1.15.1 - a name is judged among live hosts only
 * @version 1.15 - a host record made for a node is filed under the node's account, not this management node's default
 * @version 1.14 - starter_plan_refusal(): a starter host is made on a 4 GB plan or bigger, the size its 7 places are counted for;
 *   the refusal names the provider's own smallest plan that is big enough
 * @version 1.13 - a starter host takes sites only while its own agent's node is live: one whose node is hidden or
 *                gone has no agent to install them (pick_for_provisioning, starter_free_places)
 * @version 1.12 - STARTER_PLACES: a starter host takes 7 sites at 448m (hosting_paid_launch B3)
 * @version 1.11 - reserve_starter_place(): pick and record a Starter place under one lock (R2-2); starter_free_places()
 * @version 1.10 - places taken = the host's site nodes, not its own agent's node, plus paid starter sites reserved
 *                on it with no node yet (reviewer2 F2-2, F2-3); a starter host's address is its IPv4; a host's
 *                tier does not change while it holds sites or paid reservations
 * @version 1.9 - mgh_tier (general or starter): pick_for_provisioning(\$tier) places a site only on a host of its tier
 * @version 1.8 - link_host_node() also links the host record the machine is itself placed in, and runs on each host
 *                report too: getjoinery's docker-prod was never named its own host, so its six sites read 'host not
 *                known' and Install security updates everywhere could not replace them (fleet_security_patching B26)
 * @version 1.7 - retire_if_empty($id, true): a host whose own agent node was removed for good is retired even
 *                with Enable automated provisioning checked: with no agent, no site can be installed on it
 *                (site_container_engine B34, owner 2026-10-16)
 * @version 1.6 - retire_if_empty(): a record with no live site and no live host node is retired when the last one is removed
 * @version 1.5 - mgh_cloud_account: which cloud account the box is in (main or test); stamped when first saved
 * @version 1.4 - place_node(): the posture rule for the add/join writers — link an existing
 *                record at the address, mint one only for a container node
 * @version 1.3 - placement_for_addresses(): the live placement record keyed by any of a set of
 *                addresses, so a join over one family finds the record keyed by the other
 * @version 1.2 - link_host_node(): agent-join approval names a machine-posture node as its
 *                host's own agent (mgh_mgn_managed_node_id), so host-scope routing has a target
 * @version 1.1 - ensure_for_node(): the placement record is minted (or linked) the moment a
 *                container node needs one, so mgn_mgh_managed_host_id is the only sibling identity
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class ManagedHostException extends SystemBaseException {}

class ManagedHost extends SystemBase {
	/**
	 * The places a starter host is born with: 7 sites at the starter memory
	 * (448m) on a Linode 4 GB, leaving about 830 MB for the host itself.
	 */
	const STARTER_PLACES = 7;

	/** The smallest plan a starter host is made on: the 4 GB its places are counted for. */
	const STARTER_HOST_MIN_MEMORY_MB = 4096;

	/**
	 * Why $type in $region is too small to be made a starter host, or '' when
	 * it is big enough or the provider lists no sizes to check it against (the
	 * create then answers for a plan it does not sell).
	 */
	public static function starter_plan_refusal($driver, string $region, string $type): string {
		if (!$driver instanceof CloudInstanceTypes) {
			return '';
		}
		try {
			$plans = $driver->instanceTypes($region);
		} catch (CloudComputeException $e) {
			return '';
		}
		$chosen = null;
		$big_enough = null;
		foreach ($plans as $plan) {
			if ($plan['id'] === $type) {
				$chosen = $plan;
			}
			$mb = (int)$plan['memory_mb'];
			if ($mb >= self::STARTER_HOST_MIN_MEMORY_MB && ($big_enough === null || $mb < (int)$big_enough['memory_mb'])) {
				$big_enough = $plan;
			}
		}
		if ($chosen === null || (int)$chosen['memory_mb'] >= self::STARTER_HOST_MIN_MEMORY_MB) {
			return '';
		}
		return 'A Starter host holds ' . self::STARTER_PLACES . ' sites and needs a plan of at least '
			. (self::STARTER_HOST_MIN_MEMORY_MB / 1024) . ' GB; ' . $type . ' has ' . round((int)$chosen['memory_mb'] / 1024, 1)
			. ' GB.' . ($big_enough !== null ? ' The smallest plan here that is big enough is ' . $big_enough['id'] . '.' : '');
	}

	public static $prefix = 'mgh';
	public static $tablename = 'mgh_managed_hosts';
	public static $access_class = 'config';
	public static $pkey_column = 'mgh_managed_host_id';

	protected static $foreign_key_actions = [
		'mgh_mgn_managed_node_id' => ['action' => 'null'],
	];

	public static $field_specifications = array(
		'mgh_managed_host_id'                   => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'mgh_slug'                 => array('type'=>'varchar(50)', 'required'=>true, 'is_nullable'=>false, 'unique'=>true),
		'mgh_name'                 => array('type'=>'varchar(100)', 'required'=>true, 'is_nullable'=>false),
		'mgh_host'                 => array('type'=>'varchar(255)', 'required'=>true, 'is_nullable'=>false),
		'mgh_ssh_user'             => array('type'=>'varchar(50)', 'is_nullable'=>false, 'default'=>'root'),
		'mgh_ssh_key_path'         => array('type'=>'varchar(500)'),
		'mgh_ssh_port'             => array('type'=>'int4', 'default'=>'22'),
		// How many sites this box can hold, set by the operator from its memory and disk. Null = not set;
		// a host with provisioning on must have one (prepare()), and pick_for_provisioning skips a null.
		'mgh_max_sites'            => array('type'=>'int4'),
		// Which cloud account the box lives in: main or test (CloudAccounts). Empty reads as main.
		'mgh_cloud_account'        => array('type'=>'varchar(16)'),
		'mgh_provisioning_enabled' => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		// Which sites this host takes: starter sites (a sold $4.99 tier, the box
		// sized and walled for it) or general ones placed by an operator. A
		// starter site never lands on a general host, nor the other way round.
		'mgh_tier'                 => array('type'=>'varchar(12)', 'is_nullable'=>false, 'default'=>'general', 'allowed_values'=>array('general', 'starter')),
		// The host's own agent identity: the paired ManagedNode that host-scope
		// primitives (decommission_site, later certs and container install) are
		// addressed to. The host IS a node — a plain machine-posture one — so
		// the job table needs no second subject; this link is only the routing
		// step from a container victim's placement record to that node.
		'mgh_mgn_managed_node_id'     => array('type'=>'int8'),
		'mgh_notes'                => array('type'=>'text'),
		'mgh_create_time'          => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'mgh_update_time'          => array('type'=>'timestamp(6)', 'stamp_on_save'=>true),
		'mgh_delete_time'          => array('type'=>'timestamp(6)'),
	);

	/** Every path that makes a host saves it, so the account is stamped here, on first save. */
	function save($debug = false) {
		if (!$this->key) {
			CloudAccounts::stamp_new($this, 'mgh_cloud_account');
		}
		return parent::save($debug);
	}

	function prepare() {
		$slug = strtolower(trim($this->get('mgh_slug')));
		$slug = preg_replace('/[^a-z0-9-]/', '-', $slug);
		$slug = preg_replace('/-+/', '-', $slug);
		$slug = trim($slug, '-');
		$this->set('mgh_slug', $slug);

		if (empty($slug)) {
			throw new ManagedHostException('Host slug is required.');
		}
		if (empty($this->get('mgh_name'))) {
			throw new ManagedHostException('Host name is required.');
		}
		if (empty($this->get('mgh_host'))) {
			throw new ManagedHostException('Host IP/hostname is required.');
		}
		if (!in_array((string)($this->get('mgh_tier') ?: 'general'), array('general', 'starter'), true)) {
			throw new ManagedHostException("Unknown host tier '" . $this->get('mgh_tier') . "'.");
		}
		// A starter host's address is read as an address: the certificate
		// check compares the domain's A record to it, and the buyer's welcome
		// email names it as the record to add.
		// Like the slug and the places below, judged when it is written: what an
		// agent or a job stores about the host does not answer for an older row.
		if ((string)$this->get('mgh_tier') === 'starter'
				&& ($this->value_changes('mgh_tier') || $this->value_changes('mgh_host'))
				&& filter_var(trim((string)$this->get('mgh_host')), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
			throw new ManagedHostException('A starter host\'s Host address must be its public IPv4 address itself, not a hostname '
				. 'or an IPv6 address: a site\'s certificate waits for the domain\'s A record to name it, and the buyer is told to add that record.');
		}
		// A tier is what the host's places are sold as. Changed under sites
		// already there, a starter host turned general strands the paid sites
		// reserved on it, and a general host turned starter counts sites that
		// were never given the starter limits as sold places.
		if ($this->key) {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare('SELECT mgh_tier, mgh_mgn_managed_node_id FROM mgh_managed_hosts WHERE mgh_managed_host_id = ?');
			$q->execute(array((int)$this->key));
			$stored = $q->fetch(PDO::FETCH_ASSOC);
			if ($stored && (string)($stored['mgh_tier'] ?: 'general') !== (string)($this->get('mgh_tier') ?: 'general')) {
				$q = $db->prepare('SELECT
					(SELECT COUNT(*) FROM mgn_managed_nodes WHERE mgn_mgh_managed_host_id = ? AND mgn_delete_time IS NULL
						AND mgn_managed_node_id IS DISTINCT FROM ?) +
					(SELECT COUNT(*) FROM cvp_customer_cloud_provisions WHERE cvp_mgh_managed_host_id = ? AND cvp_delete_time IS NULL
						AND cvp_mgn_managed_node_id IS NULL AND cvp_status IN (\'ready\', \'held\', \'installing\'))');
				$q->execute(array((int)$this->key, $stored['mgh_mgn_managed_node_id'], (int)$this->key));
				$held = (int)$q->fetchColumn();
				if ($held > 0) {
					throw new ManagedHostException('This host holds ' . $held . ' site' . ($held === 1 ? '' : 's')
						. ' (placed or paid for and reserved), so its tier cannot change: a tier is what its places are sold as. '
						. 'To stop new sites landing here, switch Provisioning off instead.');
				}
			}
		}
		if (($this->value_changes('mgh_provisioning_enabled') || $this->value_changes('mgh_max_sites'))
				&& $this->get('mgh_provisioning_enabled') && (int)$this->get('mgh_max_sites') < 1) {
			throw new ManagedHostException('Set Max Sites before turning provisioning on: it is how many sites this host can hold, and new sites are only placed up to it.');
		}

		// Two live hosts never share a slug; a retired one keeps its own.
		if (!$this->get('mgh_delete_time') && ($this->value_changes('mgh_slug') || $this->value_changes('mgh_delete_time'))) {
			foreach (new MultiManagedHost(array('slug' => $slug, 'deleted' => false)) as $ex) {
				if ($ex->key != $this->key) {
					throw new ManagedHostException('A host with this slug already exists.');
				}
			}
		}

	}

	/**
	 * The host's own paired node record, or null if none is linked or the
	 * linked record is deleted.
	 */
	public function host_node() {
		$node_id = (int)$this->get('mgh_mgn_managed_node_id');
		if (!$node_id) return null;
		$node = new ManagedNode($node_id, TRUE);
		if (!$node->key || $node->get('mgn_delete_time')) return null;
		return $node;
	}

	/**
	 * Count active (non-deleted) nodes assigned to this host.
	 */
	public function count_sites() {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare("SELECT COUNT(*) FROM mgn_managed_nodes WHERE mgn_mgh_managed_host_id = ? AND mgn_delete_time IS NULL");
		$q->execute([$this->key]);
		return (int) $q->fetchColumn();
	}

	/**
	 * Retire a placement record when nothing is left on it: no live site and no
	 * live node of its own. A box this plane no longer manages is not a group
	 * the dashboard should keep listing, and the host page's own delete refuses
	 * only while something is still placed. A record that provisions new sites
	 * stays when a site leaves it: an empty box is what it is for. It goes too
	 * when its own agent node was removed for good ($agent_removed): with no
	 * agent, a site the provisioning task placed on it could never be
	 * installed. Restoring a node places it again (ManagedNode::undelete).
	 * Returns true when the record was retired.
	 */
	public static function retire_if_empty($host_id, bool $agent_removed = false): bool {
		$host_id = (int)$host_id;
		if ($host_id <= 0) {
			return false;
		}
		$host = new ManagedHost($host_id, TRUE);
		if (!$host->key || $host->get('mgh_delete_time')) {
			return false;
		}
		if ($host->get('mgh_provisioning_enabled') && !$agent_removed) {
			return false;
		}
		if ($host->count_sites() > 0 || $host->host_node()) {
			return false;
		}
		$host->soft_delete();
		return true;
	}

	/**
	 * The account this record's machine belongs to: the one every live node on
	 * it was added from (mgn_owner_usr_user_id, JoinedServers), or 0 when the
	 * machine is this management node's own. A record that takes new sites is
	 * always its own, and so is one no node says anything about.
	 */
	public function account(): int {
		if ($this->get('mgh_provisioning_enabled')) {
			return 0;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT DISTINCT COALESCE(mgn_owner_usr_user_id, 0) FROM mgn_managed_nodes
			WHERE (mgn_mgh_managed_host_id = ? OR mgn_managed_node_id = ?) AND mgn_delete_time IS NULL LIMIT 2");
		$q->execute([(int)$this->key, (int)$this->get('mgh_mgn_managed_node_id')]);
		$accounts = $q->fetchAll(PDO::FETCH_COLUMN);
		return count($accounts) === 1 ? (int)$accounts[0] : 0;
	}

	/**
	 * Whether a node added from this account (0: placed by an operator or by
	 * this management node) may be filed with this record. A member's own
	 * server goes only with that member's own record: what its machine says of
	 * itself never puts it on a host of ours, or on another member's.
	 */
	private function takes_node_of(int $account): bool {
		return $account === 0 || $this->account() === $account;
	}

	/** The live records at one address, oldest first; an IP address in any spelling. */
	private static function at_address(string $addr): array {
		$found = [];
		foreach (new MultiManagedHost(['deleted' => false], ['mgh_managed_host_id' => 'ASC']) as $host) {
			$its = trim((string)$host->get('mgh_host'));
			if ($its === $addr || IpAddress::same($its, $addr)) {
				$found[] = $host;
			}
		}
		return $found;
	}

	/**
	 * The live placement record whose host is any one of these addresses, or
	 * null. A dual-stack machine is one record: whichever address the join
	 * travelled over, the record keyed by its other address is the same box.
	 * For a server added from an account ($account), only that account's own.
	 */
	public static function placement_for_addresses(array $addresses, int $account = 0) {
		$wanted = [];
		foreach ($addresses as $a) {
			$a = trim((string)$a);
			if ($a !== '') {
				$wanted[$a] = true;
			}
		}
		if (count($wanted) === 0) {
			return null;
		}
		foreach (new MultiManagedHost(['deleted' => false], ['mgh_managed_host_id' => 'ASC']) as $host) {
			$its = trim((string)$host->get('mgh_host'));
			$here = isset($wanted[$its]);
			foreach ($here ? [] : array_keys($wanted) as $a) {
				$here = $here || IpAddress::same((string)$a, $its);
			}
			if ($here && $host->takes_node_of($account)) {
				return $host;
			}
		}
		return null;
	}

	/**
	 * Link a node to its placement record, creating the record if none exists.
	 *
	 * A container node names its host by mgn_mgh_managed_host_id and nothing else, so
	 * any path that is about to treat a node as a container (allocating it a
	 * port, addressing its host) calls this first. Matching is by the host
	 * address string once, here, at write time — never again at read time.
	 */
	public static function ensure_for_node($node) {
		$addr = trim((string)$node->get('mgn_host'));
		return self::attach_node($node, $addr, true);
	}

	/**
	 * The posture rule for the writers that see every kind of node — the manual
	 * add/edit form and agent-join approval. A container names its placement,
	 * and a record is minted for it when none exists. Any other node (a bare
	 * machine, a host's own agent) is linked to a record that already exists at
	 * its address and mints nothing: a bare machine's identity is its node, and
	 * a placement record with no containers on it is dead weight the dashboard
	 * would render as a one-site "host". Returns the record or null.
	 */
	public static function place_node($node) {
		$addr = trim((string)$node->get('mgn_host'));
		if ($addr === '') {
			return null;
		}
		$is_container = trim((string)$node->get('mgn_container_name')) !== '';
		return self::attach_node($node, $addr, $is_container);
	}

	private static function attach_node($node, $addr, $mint) {
		if ($addr === '') {
			throw new ManagedHostException('Cannot assign a host record: the node has no host address.');
		}

		// Oldest matching row wins, deterministically. Duplicate rows for one
		// address exist (the backfill grouped by SSH tuple, and a concurrent
		// create can race — there is no unique constraint on mgh_host), and
		// the port allocator unions siblings across same-address rows, so a
		// duplicate splits nothing that matters; picking by lowest id just
		// keeps every caller converging on the same record.
		$account = (int)$node->get('mgn_owner_usr_user_id');
		$host = null;
		foreach (self::at_address($addr) as $ex) {
			// The record it already stands on is right for it: a site that was
			// removed and is put back goes back where it was.
			if ($ex->takes_node_of($account) || (int)$ex->key === (int)$node->get('mgn_mgh_managed_host_id')) {
				$host = $ex;
				break;
			}
		}

		if (!$host && !$mint) {
			return null;
		}
		if (!$host) {
			// mgh_slug is DB-unique across deleted rows too, so probe with a suffix
			// loop the way the backfill migration did. The column is varchar(50);
			// the base is truncated to leave room for the loop's suffix, so a long
			// hostname mints a row instead of a database error.
			$db = DbConnector::get_instance()->get_db_link();
			$base_slug = substr('host-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($addr)), 0, 42);
			$base_slug = rtrim($base_slug, '-');
			$slug = $base_slug;
			$i = 1;
			$sq = $db->prepare("SELECT COUNT(*) FROM mgh_managed_hosts WHERE mgh_slug = ?");
			while (true) {
				$sq->execute([$slug]);
				if ((int)$sq->fetchColumn() === 0) break;
				$slug = $base_slug . '-' . $i++;
			}
			$host = new ManagedHost(NULL);
			$host->set('mgh_slug', $slug);
			$host->set('mgh_name', substr($addr, 0, 100));
			$host->set('mgh_host', $addr);
			$host->set('mgh_ssh_user', $node->get('mgn_ssh_user') ?: 'root');
			$host->set('mgh_ssh_key_path', $node->get('mgn_ssh_key_path') ?: null);
			$host->set('mgh_ssh_port', (int)($node->get('mgn_ssh_port') ?: 22));
			$host->set('mgh_provisioning_enabled', false);
			// The host is the node's own machine, so it is filed where the node
			// is. A saved node with no account reads as main; without this the
			// new record would take this management node's default account, and
			// on one whose default is the test account a production host and
			// every site on it would be filed as test boxes.
			$node_account = trim((string)$node->get('mgn_cloud_account'));
			if ($node_account !== '' || $node->key) {
				$host->set('mgh_cloud_account', CloudAccounts::normalize_hosted_at($node_account));
			}
			$host->prepare();
			$host->save();
			$host->load();
		}

		if ((int)$node->get('mgn_mgh_managed_host_id') !== (int)$host->key) {
			$node->set('mgn_mgh_managed_host_id', $host->key);
			if ($node->key) {
				$node->save();
			}
		}
		return $host;
	}

	/**
	 * Name a machine as a host's own agent: at agent-join approval, and again
	 * on each host report the machine sends (JobResultProcessor), so a host
	 * whose record appeared after its machine joined, or whose linked node was
	 * removed, is linked without a person.
	 *
	 * A host-scope primitive (decommission_site today; certificates and
	 * container install through the same door) is routed from a container
	 * victim's placement record to the host's paired node via
	 * mgh_mgn_managed_node_id. A host agent that pairs but is never named there is
	 * routed to by nothing, so this closes the gap the moment the human
	 * approves — no separate manual step to forget.
	 *
	 * Conservative by design: it links only a machine-posture node (no
	 * container name, no web root — a container node is a site on a host, not a
	 * host) to a ManagedHost that ALREADY EXISTS and has no live host node yet:
	 * the one for its address, or the one it is itself placed in
	 * (mgn_mgh_managed_host_id). Both are this plane's own records; nothing the
	 * machine reports about itself links it. A server a member added from their
	 * account is the agent of that member's own record only. A container provisioned on this
	 * host already minted that record (ensure_for_node); an arbitrary bare node
	 * with no host record mints nothing here. Returns the linked host, or null
	 * when nothing matched.
	 */
	public static function link_host_node($node) {
		// A host is a machine, not a site on one. A node carrying a container
		// name or a web root is the site; it is never its own host.
		if (trim((string)$node->get('mgn_container_name')) !== ''
				|| trim((string)$node->get('mgn_web_root')) !== '') {
			return null;
		}
		$addr = trim((string)$node->get('mgn_host'));
		if ($addr === '') {
			return null;
		}

		$account = (int)$node->get('mgn_owner_usr_user_id');

		// The record it is placed in first: that is this plane's own word that
		// the machine is that host. docker-prod joined over IPv6 while its
		// record was keyed by IPv4, approval minted a second, empty record for
		// it, and the record its sites are in never had a host node (B26).
		$placed = (int)$node->get('mgn_mgh_managed_host_id');
		if ($placed > 0) {
			try {
				$own = new ManagedHost($placed, TRUE);
			} catch (Exception $e) {
				$own = null;
			}
			if ($own && $own->key && !$own->get('mgh_delete_time') && !$own->host_node() && $own->takes_node_of($account)) {
				$own->set('mgh_mgn_managed_node_id', (int)$node->key);
				$own->save();
				return $own;
			}
		}
		// The record for its address, only while it is no record's agent yet,
		// and only the first: one already linked to a live node is left, and
		// nothing further is tried (first host node wins; re-pointing it, or
		// linking a later record at that address, on a second machine's join is
		// the takeover the approval ceremony exists to prevent: a server rebuilt
		// on the same address while its old node still lives, reviewer2 R1).
		foreach (new MultiManagedHost(['mgh_mgn_managed_node_id' => (int)$node->key, 'deleted' => false]) as $mine) {
			return null;
		}
		foreach (self::at_address($addr) as $host) {
			if (!$host->takes_node_of($account)) {
				continue;
			}
			if ($host->host_node()) {
				return null;
			}
			$host->set('mgh_mgn_managed_node_id', (int)$node->key);
			$host->save();
			return $host;
		}
		return null;
	}

	/**
	 * Select the least-loaded provisioning-enabled host of a tier with available capacity.
	 * Returns a ManagedHost or null if no capacity is available.
	 */
	public static function pick_for_provisioning(string $tier = 'general') {
		if (!in_array($tier, array('general', 'starter'), true)) {
			throw new ManagedHostException("Unknown host tier '{$tier}'.");
		}
		$db = DbConnector::get_instance()->get_db_link();
		// A place is taken by each site node on the host (the host's own agent
		// node is the machine, not a site) and by each paid starter site
		// reserved on it at payment whose node is not made yet: three buyers
		// paying for the last place must not all be promised it.
		$taken = self::places_taken_sql();
		$agent = $tier === 'starter' ? 'AND ' . self::starter_agent_live_sql() . ' ' : '';
		$q = $db->prepare(
			"SELECT mgh.mgh_managed_host_id FROM mgh_managed_hosts mgh " .
			"WHERE mgh.mgh_provisioning_enabled = true AND mgh.mgh_delete_time IS NULL AND mgh.mgh_tier = :tier " .
			"AND {$taken} < mgh.mgh_max_sites " . $agent .
			"ORDER BY {$taken} ASC, mgh.mgh_managed_host_id ASC " .
			"LIMIT 1"
		);
		$q->execute(array(':tier' => $tier));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) return null;
		return new ManagedHost($row['mgh_managed_host_id'], true);
	}

	/**
	 * SQL true when host row mgh's own agent node is live. A Starter site is
	 * installed only by its host's agent (site_create), so a host whose node
	 * was hidden or removed (its machine deleted, say) takes no sites: a site
	 * sent there would wait for an agent that never answers.
	 */
	private static function starter_agent_live_sql(): string {
		return "EXISTS (SELECT 1 FROM mgn_managed_nodes agent WHERE agent.mgn_managed_node_id = mgh.mgh_mgn_managed_node_id " .
			"AND agent.mgn_delete_time IS NULL)";
	}

	/**
	 * SQL for the places taken on host row mgh: each site node on the host (the
	 * host's own agent node is the machine, not a site) and each paid starter
	 * site reserved on it whose node is not made yet.
	 */
	private static function places_taken_sql(): string {
		return "((SELECT COUNT(*) FROM mgn_managed_nodes mgn WHERE mgn.mgn_mgh_managed_host_id = mgh.mgh_managed_host_id " .
			"AND mgn.mgn_delete_time IS NULL " .
			"AND mgn.mgn_managed_node_id IS DISTINCT FROM mgh.mgh_mgn_managed_node_id) + " .
			"(SELECT COUNT(*) FROM cvp_customer_cloud_provisions cvp WHERE cvp.cvp_mgh_managed_host_id = mgh.mgh_managed_host_id " .
			"AND cvp.cvp_delete_time IS NULL AND cvp.cvp_mgn_managed_node_id IS NULL " .
			"AND cvp.cvp_status IN ('ready', 'held', 'installing')))";
	}

	/** The lock every Starter place reservation takes, so two at once never share the last place. */
	const STARTER_PLACE_LOCK = 734211;

	/**
	 * Reserve a place for a Starter site: pick the starter host with the most
	 * room and record it on the provision, under one lock, so two payments (or
	 * a payment and the Starter worker) cannot both be given the last place.
	 * Null when no starter host has room; the provision is then unchanged.
	 */
	public static function reserve_starter_place($provision) {
		$db = DbConnector::get_instance()->get_db_link();
		$db->query('SELECT pg_advisory_lock(' . self::STARTER_PLACE_LOCK . ')');
		try {
			$host = self::pick_for_provisioning('starter');
			if ($host !== null) {
				$provision->set('cvp_mgh_managed_host_id', (int)$host->key);
				$provision->save();
			}
			return $host;
		} finally {
			$db->query('SELECT pg_advisory_unlock(' . self::STARTER_PLACE_LOCK . ')');
		}
	}

	/** Places free across the starter hosts taking sites (with a live agent node): their Max Sites less what pick_for_provisioning counts as taken. */
	public static function starter_free_places(): int {
		$db = DbConnector::get_instance()->get_db_link();
		$taken = self::places_taken_sql();
		$q = $db->query("SELECT COALESCE(SUM(GREATEST(mgh.mgh_max_sites - {$taken}, 0)), 0) FROM mgh_managed_hosts mgh " .
			"WHERE mgh.mgh_provisioning_enabled = true AND mgh.mgh_delete_time IS NULL AND mgh.mgh_tier = 'starter' " .
			"AND " . self::starter_agent_live_sql());
		return (int)$q->fetchColumn();
	}
}

class MultiManagedHost extends SystemMultiBase {
	protected static $model_class = 'ManagedHost';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['slug'])) {
			$filters['mgh_slug'] = [$this->options['slug'], PDO::PARAM_STR];
		}

		if (isset($this->options['host'])) {
			$filters['mgh_host'] = [$this->options['host'], PDO::PARAM_STR];
		}

		if (isset($this->options['provisioning_enabled'])) {
			$filters['mgh_provisioning_enabled'] = $this->options['provisioning_enabled'] ? "= true" : "= false";
		}


		return $this->_get_resultsv2('mgh_managed_hosts', $filters, $this->order_by, $only_count, $debug);
	}
}
?>
