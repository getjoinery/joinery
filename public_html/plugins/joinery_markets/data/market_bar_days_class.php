<?php
/**
 * MarketBarDay — one exchange day of one symbol's bars, kept for one member.
 *
 * A price source serves only so many days of 1-minute bars (Schwab about 47).
 * The MarketsSaveBars task keeps each finished day it fetches here, so the
 * chart can scroll back past that reach. One row holds a whole day, every
 * session (04:00-20:00 New York); markets_bars filters it to the regular
 * session when extended hours are off.
 *
 *   mkb_bars       [[t, o, h, l, c, v], ...] oldest first, t in epoch seconds
 *   mkb_bar_count  how many; 0 for a weekday the source had no bars for
 *                  (a holiday), so it is not asked again
 *
 * Rows are written by the task only, never by a page request. Prices from a
 * member's own account are theirs: rows are per member, like every other
 * price the plugin shows.
 *
 * @version 1.0.0
 */

class MarketBarDay extends SystemBase {

	public static $prefix = 'mkb';
	public static $tablename = 'mkb_market_bar_days';
	public static $access_class = 'personal';
	public static $pkey_column = 'mkb_market_bar_day_id';

	public static $field_specifications = array(
		'mkb_market_bar_day_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'mkb_usr_user_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true,
			'unique_with' => array('mkb_source', 'mkb_symbol', 'mkb_interval', 'mkb_day')),
		'mkb_source'      => array('type' => 'varchar(32)', 'is_nullable' => false, 'required' => true),
		'mkb_symbol'      => array('type' => 'varchar(32)', 'is_nullable' => false, 'required' => true),
		'mkb_interval'    => array('type' => 'varchar(8)', 'is_nullable' => false, 'required' => true),
		'mkb_day'         => array('type' => 'date', 'is_nullable' => false, 'required' => true),
		'mkb_bars'        => array('type' => 'jsonb', 'is_nullable' => true),
		'mkb_bar_count'   => array('type' => 'int4', 'is_nullable' => false, 'default' => '0'),
		'mkb_create_time' => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
	);

	protected static $foreign_key_actions = array(
		'mkb_usr_user_id' => array('action' => 'cascade'),
	);

	/** An exchange day ($day_start from MarketSessions::dayStart()) as the date stored. */
	public static function dateOf(int $day_start): string {
		return gmdate('Y-m-d', $day_start + 43200);
	}

	/** A stored date back to its exchange day. */
	public static function dayOf(string $date): int {
		$noon = strtotime($date . ' 12:00:00 UTC');
		return MarketSessions::dayStart((int)$noon);
	}

	/** Keep one finished day. A day already kept is left as it is. */
	public static function keep(int $user_id, string $source, string $symbol, string $interval, int $day_start, array $bars): bool {
		if (self::keptDays($user_id, $source, $symbol, $interval, $day_start, $day_start)) {
			return false;
		}
		$row = new MarketBarDay(null);
		$row->set('mkb_usr_user_id', $user_id);
		$row->set('mkb_source', $source);
		$row->set('mkb_symbol', $symbol);
		$row->set('mkb_interval', $interval);
		$row->set('mkb_day', self::dateOf($day_start));
		$row->set('mkb_bars', array_values($bars));
		$row->set('mkb_bar_count', count($bars));
		$row->save();
		return true;
	}

	/**
	 * Which days in a range are kept, as a set of day starts. Reads the dates
	 * only, not the bars.
	 */
	public static function keptDays(int $user_id, string $source, string $symbol, string $interval, int $first_day, int $last_day): array {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT mkb_day FROM mkb_market_bar_days
			WHERE mkb_usr_user_id = ? AND mkb_source = ? AND mkb_symbol = ? AND mkb_interval = ? AND mkb_day BETWEEN ? AND ?');
		$q->execute(array($user_id, $source, $symbol, $interval, self::dateOf($first_day), self::dateOf($last_day)));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $date) {
			$out[self::dayOf((string)$date)] = true;
		}
		return $out;
	}

	/** The kept bars for each kept day in a range, keyed by day start. */
	public static function barsFor(int $user_id, string $source, string $symbol, string $interval, int $first_day, int $last_day): array {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT mkb_day, mkb_bars FROM mkb_market_bar_days
			WHERE mkb_usr_user_id = ? AND mkb_source = ? AND mkb_symbol = ? AND mkb_interval = ? AND mkb_day BETWEEN ? AND ?');
		$q->execute(array($user_id, $source, $symbol, $interval, self::dateOf($first_day), self::dateOf($last_day)));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[self::dayOf((string)$row['mkb_day'])] = (array)(json_decode((string)$row['mkb_bars'], true) ?? array());
		}
		ksort($out);
		return $out;
	}

	/**
	 * The newest $limit kept days with bars before this one, keyed by day
	 * start, oldest first. A gap of days nobody kept is stepped over.
	 */
	public static function keptBefore(int $user_id, string $source, string $symbol, string $interval, int $day_start, int $limit): array {
		$db = DbConnector::get_instance()->get_db_link();
		$q = $db->prepare('SELECT mkb_day, mkb_bars FROM mkb_market_bar_days
			WHERE mkb_usr_user_id = ? AND mkb_source = ? AND mkb_symbol = ? AND mkb_interval = ? AND mkb_day < ? AND mkb_bar_count > 0
			ORDER BY mkb_day DESC LIMIT ' . max(1, $limit));
		$q->execute(array($user_id, $source, $symbol, $interval, self::dateOf($day_start)));
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$out[self::dayOf((string)$row['mkb_day'])] = (array)(json_decode((string)$row['mkb_bars'], true) ?? array());
		}
		ksort($out);
		return $out;
	}
}

class MultiMarketBarDay extends SystemMultiBase {
	protected static $model_class = 'MarketBarDay';
}
