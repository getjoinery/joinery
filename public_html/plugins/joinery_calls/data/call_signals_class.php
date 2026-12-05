<?php
/**
 * CallSignal — one handshake message waiting for its recipient: an offer, an
 * answer or a candidate address. The site never reads the payload; it checks
 * the size and passes it on. A row is deleted once its recipient has fetched
 * it (specs/calls_plugin.md §3, §4).
 *
 * @version 1.0
 */
class CallSignal extends SystemBase {
	public static $prefix = 'cls';
	public static $tablename = 'cls_call_signals';
	public static $access_class = 'personal';
	public static $pkey_column = 'cls_call_signal_id';

	const KINDS = array('offer', 'answer', 'candidate');
	const MAX_PAYLOAD_BYTES = 16384;

	public static $field_specifications = array(
		'cls_call_signal_id'   => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'cls_clr_call_room_id' => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'cls_from_clp_id'      => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'cls_to_clp_id'        => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true),
		'cls_kind'             => array('type'=>'varchar(16)', 'is_nullable'=>false, 'required'=>true),
		'cls_payload'          => array('type'=>'text', 'is_nullable'=>false, 'required'=>true),
		'cls_create_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'cls_clr_call_room_id' => array('action' => 'cascade'),
		'cls_from_clp_id'      => array('action' => 'cascade', 'source_class' => 'CallParticipant'),
		'cls_to_clp_id'        => array('action' => 'cascade', 'source_class' => 'CallParticipant'),
	);

	/** Every poll reads what waits for its caller, and counts what the caller has waiting. */
	public static $index_specifications = array(
		array('columns' => array('cls_to_clp_id', 'cls_call_signal_id')),
		array('columns' => array('cls_from_clp_id')),
		array('columns' => array('cls_create_time')),
	);
}

class MultiCallSignal extends SystemMultiBase {
	protected static $model_class = 'CallSignal';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['room_id'])) {
			$filters['cls_clr_call_room_id'] = array($this->options['room_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['to_id'])) {
			$filters['cls_to_clp_id'] = array($this->options['to_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['from_id'])) {
			$filters['cls_from_clp_id'] = array($this->options['from_id'], PDO::PARAM_INT);
		}
		if (isset($this->options['created_before'])) {
			$filters['cls_create_time'] = SqlCondition::bind('< ?', (string)$this->options['created_before']);
		}
		return $this->_get_resultsv2('cls_call_signals', $filters, $this->order_by, $only_count, $debug);
	}
}
