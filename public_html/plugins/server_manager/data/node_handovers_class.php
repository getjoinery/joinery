<?php
/**
 * NodeHandover — one machine handed from one management node to another
 * (specs/management_handover.md). The same table on both sides:
 *
 *   out  on the giver: the node leaving, the receiver's address and handover
 *        code (sealed), the receiver's node id, the move job, the state.
 *   in   on the receiver: the row it lands in (none yet for a new one), the
 *        slug and fingerprint it is expected to join with, the key that
 *        delivered it, what it carried (landed when its join is approved).
 *
 * ManagementHandover drives both; this is the record.
 *
 * @version 1.1 - the open filter writes each condition as one quoted string
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class NodeHandoverException extends SystemBaseException {}

class NodeHandover extends SystemBase {
	public static $prefix = 'nho';
	public static $tablename = 'nho_node_handovers';
	public static $access_class = 'config';
	public static $pkey_column = 'nho_node_handover_id';

	const OUT = 'out';
	const IN  = 'in';

	// Giver states.
	const STATE_SENDING  = 'sending';    // the bundle is still to reach the receiver
	const STATE_MOVE     = 'move';       // received there; the move is still to be asked
	const STATE_MOVING   = 'moving';     // move_to_plane queued; waiting on its fingerprint
	// Both sides.
	const STATE_VOUCHED  = 'vouched';    // the receiver knows the key to approve
	// Receiver states.
	const STATE_RECEIVED = 'received';   // the row is ready; no key vouched yet
	const STATE_JOINED   = 'joined';     // the agent is approved here; finishing steps owed
	// Both sides.
	const STATE_DONE      = 'done';
	const STATE_FAILED    = 'failed';
	const STATE_CANCELLED = 'cancelled';

	const OPEN_STATES = array(self::STATE_SENDING, self::STATE_MOVE, self::STATE_MOVING, self::STATE_VOUCHED,
		self::STATE_RECEIVED, self::STATE_JOINED);

	const CODE_LOCATOR = 'nho_node_handovers.nho_code_sealed';

	protected static $foreign_key_actions = array(
		'nho_mgn_managed_node_id' => array('action' => 'null'),
		'nho_mjb_management_job_id' => array('action' => 'null'),
		'nho_apk_api_key_id' => array('action' => 'null'),
		'nho_usr_user_id' => array('action' => 'null'),
	);

	public static $test_fixture = array(
		'values'       => array('nho_direction' => 'in', 'nho_state' => 'received', 'nho_slug' => 'fixture'),
		'update_field' => 'nho_message',
	);

	public static $json_vars = array('nho_bundle');

	public static $field_specifications = array(
		'nho_node_handover_id'     => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'nho_direction'            => array('type'=>'varchar(3)', 'is_nullable'=>false, 'allowed_values'=>array('out', 'in')),
		'nho_mgn_managed_node_id'  => array('type'=>'int8'),
		// The other management node's address, https://host[:port].
		'nho_peer_url'             => array('type'=>'varchar(255)'),
		// Sealed (SecretBox), cleared once the row ends. Giver: the handover code's key pair.
		// Receiver: the node's API key pair, until it lands.
		'nho_code_sealed'          => array('type'=>'text'),
		// Giver: the receiver's node id for this machine.
		'nho_peer_node_id'         => array('type'=>'int8'),
		// Receiver: the handover code's key that delivered this machine.
		'nho_apk_api_key_id'       => array('type'=>'int8'),
		'nho_slug'                 => array('type'=>'varchar(50)', 'is_nullable'=>false),
		// The new agent key's fingerprint (16 hex), from the move job; vouched to the receiver.
		'nho_fingerprint'          => array('type'=>'varchar(16)'),
		// Giver: the move_to_plane job.
		'nho_mjb_management_job_id' => array('type'=>'int8'),
		'nho_state'                => array('type'=>'varchar(12)', 'is_nullable'=>false),
		// What happened last, for the page: a wait, a refusal, what is still owed.
		'nho_message'              => array('type'=>'text'),
		// Receiver: what the giver sent (settings, spaces, cloud server, owner). Giver: none.
		'nho_bundle'               => array('type'=>'jsonb'),
		// Receiver: the row existed here before (hidden or uptime-only) and was taken back.
		'nho_reused'               => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'nho_reused_was_deleted'   => array('type'=>'bool', 'default'=>false, 'is_nullable'=>false),
		'nho_usr_user_id'          => array('type'=>'int4'),
		'nho_create_time'          => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'nho_update_time'          => array('type'=>'timestamp(6)'),
		'nho_done_time'            => array('type'=>'timestamp(6)'),
	);

	function save($debug = false) {
		if (!in_array((string)$this->get('nho_state'), array_merge(self::OPEN_STATES,
				array(self::STATE_DONE, self::STATE_FAILED, self::STATE_CANCELLED)), true)) {
			throw new NodeHandoverException('Unknown handover state: ' . $this->get('nho_state'));
		}
		// The code is needed only while the row can still call the receiver.
		if (!$this->is_open() && trim((string)$this->get('nho_code_sealed')) !== '') {
			$this->set('nho_code_sealed', null);
		}
		$this->set('nho_update_time', gmdate('Y-m-d H:i:s'));
		return parent::save($debug);
	}

	public function is_open(): bool {
		return in_array((string)$this->get('nho_state'), self::OPEN_STATES, true);
	}

	public function is_out(): bool {
		return (string)$this->get('nho_direction') === self::OUT;
	}

	public function bundle(): array {
		$b = $this->get('nho_bundle');
		if (is_string($b)) {
			$b = json_decode($b, true);
		}
		return is_array($b) ? $b : array();
	}

	public function set_code(array $code): void {
		$this->set('nho_code_sealed', (new SecretBox())->seal(self::CODE_LOCATOR,
			json_encode(array('public' => $code['public'], 'secret' => $code['secret']))));
	}

	/** The code's key pair, or null when it is gone or cannot be opened. */
	public function code(): ?array {
		$sealed = trim((string)$this->get('nho_code_sealed'));
		if ($sealed === '') {
			return null;
		}
		try {
			$opened = json_decode((string)((new SecretBox())->open($sealed)['value'] ?? ''), true);
		} catch (\Throwable $e) {
			return null;
		}
		return (is_array($opened) && !empty($opened['public']) && !empty($opened['secret'])) ? $opened : null;
	}

	public function node(): ?ManagedNode {
		$id = (int)$this->get('nho_mgn_managed_node_id');
		if ($id <= 0) {
			return null;
		}
		$node = new ManagedNode($id, TRUE);
		return $node->key ? $node : null;
	}

	/** The open row for a node in one direction, or null. */
	public static function open_for(int $node_id, string $direction): ?NodeHandover {
		foreach (new MultiNodeHandover(array('node_id' => $node_id, 'direction' => $direction, 'open' => true),
				array('nho_node_handover_id' => 'DESC'), 1) as $row) {
			return $row;
		}
		return null;
	}

	/** The newest row for a node in one direction, open or not, or null. */
	public static function latest_for(int $node_id, string $direction): ?NodeHandover {
		foreach (new MultiNodeHandover(array('node_id' => $node_id, 'direction' => $direction),
				array('nho_node_handover_id' => 'DESC'), 1) as $row) {
			return $row;
		}
		return null;
	}
}

class MultiNodeHandover extends SystemMultiBase {
	protected static $model_class = 'NodeHandover';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['direction'])) {
			$filters['nho_direction'] = array((string)$this->options['direction'], PDO::PARAM_STR);
		}
		if (isset($this->options['node_id'])) {
			$filters['nho_mgn_managed_node_id'] = array((int)$this->options['node_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['state'])) {
			$filters['nho_state'] = array((string)$this->options['state'], PDO::PARAM_STR);
		}
		if (isset($this->options['slug'])) {
			$filters['nho_slug'] = array((string)$this->options['slug'], PDO::PARAM_STR);
		}
		if (isset($this->options['api_key_id'])) {
			$filters['nho_apk_api_key_id'] = array((int)$this->options['api_key_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['open'])) {
			$filters['nho_state'] = $this->options['open']
				? SqlCondition::bind('IN (?)', NodeHandover::OPEN_STATES)
				: SqlCondition::bind('NOT IN (?)', NodeHandover::OPEN_STATES);
		}
		return $this->_get_resultsv2('nho_node_handovers', $filters, $this->order_by, $only_count, $debug);
	}
}
