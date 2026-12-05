<?php
/**
 * CallRoom — one call a member started. The link that opens it carries a
 * code; only the code's hash is kept, so a copy of the database hands out no
 * working links (specs/calls_plugin.md §3).
 *
 * Rows are written by Calls (includes/Calls.php) after its own rules have
 * admitted the caller: a guest has no identity for the model check to read.
 *
 * @version 1.0
 */
class CallRoom extends SystemBase {
	public static $prefix = 'clr';
	public static $tablename = 'clr_call_rooms';
	public static $access_class = 'personal';
	public static $pkey_column = 'clr_call_room_id';

	public static $field_specifications = array(
		'clr_call_room_id'     => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'clr_code_hash'        => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'clr_usr_user_id'      => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'clr_create_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'clr_last_active_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'clr_ended_time'       => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	// docs/deletion_system.md: a room goes with the member who started it,
	// and takes its participants and waiting signals with it.
	protected static $foreign_key_actions = array(
		'clr_usr_user_id' => array('action' => 'permanent_delete'),
	);

	/** A member's open rooms; the prune's idle sweep. */
	public static $index_specifications = array(
		array('columns' => array('clr_usr_user_id', 'clr_ended_time')),
		array('columns' => array('clr_last_active_time')),
	);
}

class MultiCallRoom extends SystemMultiBase {
	protected static $model_class = 'CallRoom';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['user_id'])) {
			$filters['clr_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['code_hash'])) {
			$filters['clr_code_hash'] = array($this->options['code_hash'], PDO::PARAM_STR);
		}
		if (!empty($this->options['open'])) {
			$filters['clr_ended_time'] = "IS NULL";
		}
		if (!empty($this->options['ended'])) {
			$filters['clr_ended_time'] = "IS NOT NULL";
		}
		if (isset($this->options['active_since'])) {
			$filters['clr_last_active_time'] = SqlCondition::bind('>= ?', (string)$this->options['active_since']);
		}
		if (isset($this->options['idle_before'])) {
			$filters['clr_last_active_time'] = SqlCondition::bind('< ?', (string)$this->options['idle_before']);
		}
		return $this->_get_resultsv2('clr_call_rooms', $filters, $this->order_by, $only_count, $debug);
	}
}
