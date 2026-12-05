<?php
/**
 * CallParticipant — one browser tab in a call. Joining mints a token the tab
 * keeps; only its hash is stored. The token is what tells guests apart: they
 * have no account (specs/calls_plugin.md §3).
 *
 * @version 1.0
 */
class CallParticipant extends SystemBase {
	public static $prefix = 'clp';
	public static $tablename = 'clp_call_participants';
	public static $access_class = 'personal';
	public static $pkey_column = 'clp_call_participant_id';

	public static $field_specifications = array(
		'clp_call_participant_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'clp_clr_call_room_id'    => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'clp_token_hash'          => array('type'=>'varchar(64)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		// Null for a guest.
		'clp_usr_user_id'         => array('type'=>'int8', 'is_nullable'=>true),
		'clp_name'                => array('type'=>'varchar(80)', 'is_nullable'=>false, 'required'=>true),
		'clp_join_time'           => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'clp_last_seen_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'clp_left_time'           => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	);

	// The user column records who joined, not who owns the row: the room's
	// rules (Calls) decide who may touch it.
	public static $owner_column = false;

	protected static $foreign_key_actions = array(
		'clp_clr_call_room_id' => array('action' => 'permanent_delete'),
		'clp_usr_user_id'      => array('action' => 'null'),
	);

	/** Every poll reads its room's roster. */
	public static $index_specifications = array(
		array('columns' => array('clp_clr_call_room_id')),
	);
}

class MultiCallParticipant extends SystemMultiBase {
	protected static $model_class = 'CallParticipant';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['room_id'])) {
			$filters['clp_clr_call_room_id'] = array($this->options['room_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['token_hash'])) {
			$filters['clp_token_hash'] = array($this->options['token_hash'], PDO::PARAM_STR);
		}
		if (!empty($this->options['not_left'])) {
			$filters['clp_left_time'] = "IS NULL";
		}
		if (isset($this->options['seen_since'])) {
			$filters['clp_last_seen_time'] = SqlCondition::bind('>= ?', (string)$this->options['seen_since']);
		}
		return $this->_get_resultsv2('clp_call_participants', $filters, $this->order_by, $only_count, $debug);
	}
}
