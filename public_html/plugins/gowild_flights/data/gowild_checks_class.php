<?php
/**
 * GowildCheck - what Frontier last said about one destination on one day: the
 * flights out, and the flights back when somebody asked for them. Each read
 * replaces the one before it, and the row goes when its day is past.
 *
 * @version 1.1.0 - the flights back
 * @version 1.0.0
 */
class GowildCheck extends SystemBase {
	public static $prefix = 'gwc';
	public static $tablename = 'gwc_gowild_checks';
	public static $access_class = 'config';
	public static $pkey_column = 'gwc_gowild_check_id';

	public static $field_specifications = array(
		'gwc_gowild_check_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'gwc_gwd_gowild_destination_id' => array('type'=>'int8', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array('gwc_travel_date')),
		// The day the flight leaves, where it leaves from.
		'gwc_travel_date'     => array('type'=>'date', 'is_nullable'=>false, 'required'=>true),
		// Flights out: the last try, and the last one that brought an answer.
		'gwc_tried_time'      => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'gwc_read_time'       => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// The flights with a GoWild seat, as GowildFrontier::flights() lists them.
		'gwc_flights'         => array('type'=>'jsonb', 'is_nullable'=>true),
		// Every flight Frontier sold that day, GoWild or not, and when the last one leaves.
		'gwc_flights_sold'    => array('type'=>'int4', 'is_nullable'=>false, 'default'=>'0'),
		'gwc_last_leaves_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// Flights back to the home airport, the same way; null unless asked for.
		'gwc_back_tried_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'gwc_back_read_time'  => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'gwc_back_flights'    => array('type'=>'jsonb', 'is_nullable'=>true),
		'gwc_create_time'     => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	protected static $foreign_key_actions = array(
		'gwc_gwd_gowild_destination_id' => array('action' => 'permanent_delete'),
	);
}

class MultiGowildCheck extends SystemMultiBase {
	protected static $model_class = 'GowildCheck';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['before_date'])) {
			$filters['gwc_travel_date'] = SqlCondition::bind('< ?', (string)$this->options['before_date']);
		}
		return $this->_get_resultsv2('gwc_gowild_checks', $filters, $this->order_by, $only_count, $debug);
	}
}
