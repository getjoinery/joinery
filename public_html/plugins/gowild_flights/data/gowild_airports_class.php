<?php
/**
 * GowildAirport - one airport on Frontier's list, and the airports it sells
 * flights to from there, any number of stops. GowildSweep reads the list daily.
 *
 * @version 1.0.0
 */
class GowildAirport extends SystemBase {
	public static $prefix = 'gwa';
	public static $tablename = 'gwa_gowild_airports';
	public static $access_class = 'config';
	public static $pkey_column = 'gwa_gowild_airport_id';

	public static $field_specifications = array(
		'gwa_gowild_airport_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true, 'is_primary_key'=>true),
		'gwa_code'        => array('type'=>'varchar(3)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
		'gwa_city'        => array('type'=>'varchar(100)', 'is_nullable'=>false, 'required'=>true),
		// The state for a domestic airport, the country for any other.
		'gwa_region'      => array('type'=>'varchar(100)', 'is_nullable'=>true),
		// Its time zone, when it can be a home airport (domestic, and flown from); else null.
		'gwa_zone'        => array('type'=>'varchar(40)', 'is_nullable'=>true),
		// Codes with a space between them: "ATL CUN MCO". Empty when none are sold from there.
		'gwa_sold_to'     => array('type'=>'text', 'is_nullable'=>true),
		'gwa_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	/** @return string[] codes */
	public function sold_to(): array {
		return preg_split('/ /', (string)$this->get('gwa_sold_to'), -1, PREG_SPLIT_NO_EMPTY);
	}

	/** "San Jose (SJC), California": where a narrow field cuts it off, the code still shows. */
	public function label(): string {
		return $this->get('gwa_city') . ' (' . $this->get('gwa_code') . ')' . ($this->get('gwa_region') ? ', ' . $this->get('gwa_region') : '');
	}
}

class MultiGowildAirport extends SystemMultiBase {
	protected static $model_class = 'GowildAirport';

	/** Every airport, by city. @return GowildAirport[] by code */
	public static function by_code(): array {
		$airports = array();
		foreach (new self(array(), array('gwa_city' => 'ASC')) as $airport) {
			$airports[(string)$airport->get('gwa_code')] = $airport;
		}
		return $airports;
	}
}
