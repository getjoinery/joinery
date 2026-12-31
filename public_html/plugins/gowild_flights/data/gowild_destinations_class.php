<?php
/**
 * GowildDestination - one airport Frontier sells flights to from a home
 * airport, and, for an international one, the days it has no flights. An
 * airport sold to from both homes has a row for each.
 *
 * @version 1.2.0 - more than one home airport
 * @version 1.1.0 - asking for the flights back
 * @version 1.0.0
 */
class GowildDestination extends SystemBase {
	public static $prefix = 'gwd';
	public static $tablename = 'gwd_gowild_destinations';
	public static $access_class = 'config';
	public static $pkey_column = 'gwd_gowild_destination_id';

	public static $field_specifications = array(
		'gwd_gowild_destination_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		// The route: the home airport and the destination, "PHL-ATL".
		'gwd_code'             => array('type'=>'varchar(7)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'gwd_city'             => array('type'=>'varchar(100)', 'is_nullable'=>false, 'required'=>true),
		// The state for a domestic airport, the country for any other.
		'gwd_region'           => array('type'=>'varchar(100)', 'is_nullable'=>true),
		'gwd_is_international' => array('type'=>'bool', 'is_nullable'=>false, 'default'=>false),
		// {"none": ["2027-01-05", ...], "last": "2027-08-16"}; null until read.
		'gwd_schedule'         => array('type'=>'jsonb', 'is_nullable'=>true),
		'gwd_schedule_time'    => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// When Frontier's list of destinations last named it.
		'gwd_listed_time'      => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		// When somebody last asked for the flights back, and the first day wanted.
		'gwd_back_asked_time'  => array('type'=>'timestamp(6)', 'is_nullable'=>true),
		'gwd_back_from'        => array('type'=>'date', 'is_nullable'=>true),
		'gwd_create_time'      => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** The home airport's code. */
	public function home(): string {
		return substr((string)$this->get('gwd_code'), 0, 3);
	}

	/** The destination's code. */
	public function airport(): string {
		return substr((string)$this->get('gwd_code'), 4);
	}

	/** False only for a day the schedule says has no flights. */
	public function flies_on(string $date): bool {
		$schedule = $this->get_json_decoded('gwd_schedule');
		if (!is_array($schedule)) {
			return true;
		}
		$last = $schedule['last'] ?? null;
		return !in_array($date, (array)($schedule['none'] ?? array()), true) && ($last === null || $date <= $last);
	}
}

class MultiGowildDestination extends SystemMultiBase {
	protected static $model_class = 'GowildDestination';
}
