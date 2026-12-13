<?php
/**
 * AgentJoinRequest - a node's request to join this management node.
 *
 * Enrollment is node-initiated and shares no secret (spec A6 / Phase 1.5): the
 * node's root agent generates its Ed25519 keypair and sends only the public
 * half plus a claimed name. The row holds that request while a human decides.
 * Approval is what binds the public key to a managed-node record — nothing in
 * this table grants anything by itself.
 *
 * Everything in a pending row is attacker-supplied (anyone who can reach the
 * join endpoint can claim any name), which is why the approve UI leads with the
 * key fingerprint and tells the operator to compare it against what the node's
 * own panel shows.
 *
 * @version 1.8 - ajr_site_domain: the domain the joining machine's site says it is, and ajr_domain_check: whether
 *                that domain's addresses include one of the machine's (check_domains(), run by the AutoApproveJoins task)
 * @version 1.7 - a filter that carries a value binds it (SqlCondition); no value is joined into a condition
 * @version 1.6 - ajr_container: the joining agent says it runs inside a container
 * @version 1.5 - ajr_decided_by: 'auto' for a join JoinAutoApproval approved (the auto_approve_provisioned_joins spec)
 * @version 1.4 - ajr_web_root: the public_html directory the joining agent's site lives in, when it has one
 *                (agent 1.44.0), validated by ManagedNode::valid_web_root() on intake
 * @version 1.3 - ajr_addresses: every address the machine says it answers on, so approval can match
 *                the placement record whichever family the request travelled over (a dual-stack host
 *                joins over IPv6 while its placement is keyed by IPv4)
 * @version 1.2 - recently_rejected() and reopen(): a rejection is reversible for a day; the agent keeps asking with the same key
 * @version 1.1 - ajr_mgn_managed_node_id deletion action declared: a deleted node clears the pointer and
 *                keeps the introduction record; undeclared it registered as prevent
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class AgentJoinRequest extends SystemBase {
	public static $prefix = 'ajr';
	public static $tablename = 'ajr_agent_join_requests';
	public static $access_class = 'config';
	public static $pkey_column = 'ajr_agent_join_request_id';

	/** A pending request older than this is expired, not approvable. */
	const TTL_SECONDS = 3600;

	/** Ceiling on simultaneously pending rows — bounds what an unauthenticated endpoint can accumulate. */
	const MAX_PENDING = 20;

	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';
	const STATUS_REJECTED = 'rejected';

	/**
	 * Deleting the node an approved request was bound to clears the pointer and
	 * keeps the row. The request is the record of an introduction that happened
	 * — who asked, from where, with which key, and that a person approved it —
	 * and that record outliving the node is the point of keeping it. Undeclared,
	 * this registered as 'prevent' and a node with a join request in its history
	 * could not be deleted at all.
	 */
	public static $foreign_key_actions = array(
		'ajr_mgn_managed_node_id' => array('action' => 'null'),
		// A request outlives the account that claimed it; it just stops naming it.
		'ajr_usr_user_id' => array('action' => 'null'),
	);

	public static $field_specifications = array(
		'ajr_agent_join_request_id'            => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'ajr_claimed_name'  => array('type'=>'varchar(255)', 'is_nullable'=>false),
		'ajr_public_key'    => array('type'=>'varchar(64)', 'is_nullable'=>false, 'unique'=>true),
		'ajr_fingerprint'   => array('type'=>'varchar(16)', 'is_nullable'=>false),
		'ajr_source_ip'     => array('type'=>'varchar(64)'),
		'ajr_addresses'     => array('type'=>'varchar(1024)'),
		'ajr_agent_version' => array('type'=>'varchar(20)'),
		'ajr_web_root'      => array('type'=>'varchar(500)'),
		'ajr_container'     => array('type'=>'bool', 'default'=>false),
		// The domain the machine's site says it is: its own word, like the name.
		'ajr_site_domain'   => array('type'=>'varchar(253)'),
		// Where that domain points: '' not looked up, 'here' at one of the machine's
		// addresses, 'elsewhere', or 'none' when it has no address.
		'ajr_domain_check'  => array('type'=>'varchar(12)'),
		'ajr_status'        => array('type'=>'varchar(16)', 'is_nullable'=>false, 'default'=>'pending', 'allowed_values'=>array('pending', 'approved', 'rejected')),
		'ajr_mgn_managed_node_id'   => array('type'=>'int8'),
		// 'auto' when JoinAutoApproval approved it; empty when a person did.
		'ajr_decided_by'    => array('type'=>'varchar(12)'),
		// The account that claimed this request from the machine's own admin
		// console (JoinedServers::claim), so the node it becomes is theirs.
		'ajr_usr_user_id'   => array('type'=>'int4'),
		'ajr_create_time'   => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'ajr_update_time'   => array('type'=>'timestamp(6)'),
		'ajr_delete_time'   => array('type'=>'timestamp(6)'),
	);

	/**
	 * The short fingerprint both panels display: first 16 hex characters of
	 * SHA-256 over the RAW public key bytes. The agent computes the identical
	 * value; the contract is pinned in agent_channel_test.php and the agent's
	 * join tests, so a drift on either side fails a suite before it strands a
	 * fleet at mismatched fingerprints.
	 */
	/** Up to MAX_ADDRESSES addresses a machine may report at join. */
	const MAX_ADDRESSES = 16;

	/**
	 * The addresses a join can be matched by: what the machine reported, plus
	 * the address the request came from, the source first. Each is a valid
	 * address (intake refused anything else), de-duplicated, at most
	 * MAX_ADDRESSES + 1.
	 */
	public function addresses(): array {
		$out = [];
		$source = trim((string)$this->get('ajr_source_ip'));
		if ($source !== '' && filter_var($source, FILTER_VALIDATE_IP) !== false) {
			$out[] = $source;
		}
		foreach (explode(',', (string)$this->get('ajr_addresses')) as $a) {
			$a = trim($a);
			if ($a !== '' && filter_var($a, FILTER_VALIDATE_IP) !== false && !in_array($a, $out, true)) {
				$out[] = $a;
			}
			if (count($out) > self::MAX_ADDRESSES) {
				break;
			}
		}
		return $out;
	}

	const DOMAIN_HERE      = 'here';
	const DOMAIN_ELSEWHERE = 'elsewhere';
	const DOMAIN_NONE      = 'none';

	/**
	 * The domain a join named, lower-cased, or null when it is not a plain
	 * host name of at least two labels. An address is not a domain.
	 */
	public static function valid_site_domain($domain): ?string {
		if (!is_string($domain)) {
			return null;
		}
		$domain = strtolower(trim($domain));
		if ($domain === '' || strlen($domain) > 253 || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
			return null;
		}
		if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain)) {
			return null;
		}
		return $domain;
	}

	/**
	 * Whether the addresses a domain resolves to include one of this machine's:
	 * DOMAIN_HERE, DOMAIN_ELSEWHERE, or DOMAIN_NONE for a domain with none.
	 * Addresses are compared as addresses, either family.
	 */
	public function domain_verdict(array $resolved): string {
		$ours = [];
		foreach ($this->addresses() as $a) {
			$packed = @inet_pton($a);
			if ($packed !== false) {
				$ours[$packed] = true;
			}
		}
		$any = false;
		foreach ($resolved as $a) {
			$packed = is_string($a) ? @inet_pton($a) : false;
			if ($packed === false) {
				continue;
			}
			$any = true;
			if (isset($ours[$packed])) {
				return self::DOMAIN_HERE;
			}
		}
		return $any ? self::DOMAIN_ELSEWHERE : self::DOMAIN_NONE;
	}

	/**
	 * Look up where the domains of waiting requests point, at most $limit a
	 * call, and record it. Run from a scheduled task and never from a page or
	 * the join itself: the name is the asker's, and a lookup of a slow name
	 * holds whatever runs it. $resolve takes a domain and returns its
	 * addresses; the default asks DNS for A and AAAA records.
	 */
	public static function check_domains(int $limit = 5, ?callable $resolve = null): int {
		$resolve = $resolve ?: function (string $domain): array {
			$out = [];
			foreach ((@dns_get_record($domain, DNS_A | DNS_AAAA)) ?: [] as $r) {
				$out[] = (string)($r['ip'] ?? $r['ipv6'] ?? '');
			}
			return $out;
		};
		$done = 0;
		foreach (self::pending() as $request) {
			if ($done >= $limit) {
				break;
			}
			$domain = (string)$request->get('ajr_site_domain');
			if ($domain === '' || (string)$request->get('ajr_domain_check') !== '') {
				continue;
			}
			$request->set('ajr_domain_check', $request->domain_verdict($resolve($domain)));
			$request->save();
			$done++;
		}
		return $done;
	}

	public static function fingerprint(string $raw_public_key): string {
		return substr(hash('sha256', $raw_public_key), 0, 16);
	}

	/** Fingerprint grouped for eyes: 'ab12 cd34 ef56 7890'. */
	public static function display_fingerprint(string $fingerprint): string {
		return trim(chunk_split($fingerprint, 4, ' '));
	}

	public function is_expired(): bool {
		$cutoff = gmdate('Y-m-d H:i:s', time() - self::TTL_SECONDS);
		return (string)$this->get('ajr_create_time') < $cutoff;
	}

	/** Live pending requests: pending, not expired, not deleted. Newest first. */
	public static function pending(): array {
		$cutoff = gmdate('Y-m-d H:i:s', time() - self::TTL_SECONDS);
		$rows = new MultiAgentJoinRequest(
			['status' => self::STATUS_PENDING, 'created_after' => $cutoff, 'deleted' => FALSE],
			['ajr_create_time' => 'DESC']
		);
		$out = [];
		foreach ($rows as $row) {
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Requests rejected within the last day, newest first. A rejection can be
	 * a mis-click, and the machine keeps asking with the same key; reopening
	 * the row is what lets that ask be answered.
	 */
	const REJECTED_REOPEN_WINDOW_SECONDS = 86400;

	public static function recently_rejected(): array {
		$cutoff = gmdate('Y-m-d H:i:s', time() - self::REJECTED_REOPEN_WINDOW_SECONDS);
		$rows = new MultiAgentJoinRequest(
			['status' => self::STATUS_REJECTED, 'deleted' => FALSE],
			['ajr_update_time' => 'DESC']
		);
		$out = [];
		foreach ($rows as $row) {
			$when = (string)($row->get('ajr_update_time') ?: $row->get('ajr_create_time'));
			if ($when >= $cutoff) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** Put a rejected request back in front of the operator, with a fresh clock. */
	public function reopen(): void {
		$this->set('ajr_status', self::STATUS_PENDING);
		$this->set('ajr_create_time', gmdate('Y-m-d H:i:s'));
		$this->save();
	}

	/** Count of live pending requests, for the intake ceiling. */
	public static function pending_count(): int {
		$cutoff = gmdate('Y-m-d H:i:s', time() - self::TTL_SECONDS);
		$rows = new MultiAgentJoinRequest(
			['status' => self::STATUS_PENDING, 'created_after' => $cutoff, 'deleted' => FALSE]
		);
		return count($rows);
	}

	/** The row holding this public key, expired or not, or null. */
	public static function find_by_public_key(string $public_key_b64) {
		$rows = new MultiAgentJoinRequest(['public_key' => $public_key_b64, 'deleted' => FALSE], [], 1);
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}
}

class MultiAgentJoinRequest extends SystemMultiBase {
	protected static $model_class = 'AgentJoinRequest';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['status'])) {
			$filters['ajr_status'] = [$this->options['status'], PDO::PARAM_STR];
		}
		if (isset($this->options['public_key'])) {
			$filters['ajr_public_key'] = [$this->options['public_key'], PDO::PARAM_STR];
		}
		if (isset($this->options['created_after'])) {
			$filters['ajr_create_time'] = SqlCondition::bind('>= ?', (string)$this->options['created_after']);
		}

		return $this->_get_resultsv2('ajr_agent_join_requests', $filters, $this->order_by, $only_count, $debug);
	}
}
