<?php
/**
 * MarketWorkspace — how one member left their chart: the layout and the watchlist.
 *
 * One row per member. Both columns are JSON the page writes and reads back;
 * the server checks their size and shape (Markets::cleanLayout(),
 * Markets::cleanWatchlist()) and otherwise does not interpret the layout.
 *
 *   mkw_layout     { version, symbol, interval, extended, timezone, indicators[], panes{}, watchlist_open, ... }
 *   mkw_watchlist  ["SPY", "QQQ", ...] in the member's order
 *
 * @version 1.0.0
 */

class MarketWorkspace extends SystemBase {

	public static $prefix = 'mkw';
	public static $tablename = 'mkw_market_workspaces';
	public static $access_class = 'personal';
	public static $pkey_column = 'mkw_market_workspace_id';

	public static $field_specifications = array(
		'mkw_market_workspace_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'mkw_usr_user_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'unique' => true),
		'mkw_layout'      => array('type' => 'jsonb', 'is_nullable' => true),
		'mkw_watchlist'   => array('type' => 'jsonb', 'is_nullable' => true),
		'mkw_create_time' => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'mkw_update_time' => array('type' => 'timestamp(6)', 'stamp_on_save' => true),
	);

	protected static $foreign_key_actions = array(
		'mkw_usr_user_id' => array('action' => 'cascade'),
	);

	/** A member's workspace row, or null when they have never saved one. */
	public static function forUser(int $user_id): ?MarketWorkspace {
		$rows = new MultiMarketWorkspace(array('mkw_usr_user_id' => $user_id));
		foreach ($rows as $row) {
			return $row;
		}
		return null;
	}
}

class MultiMarketWorkspace extends SystemMultiBase {
	protected static $model_class = 'MarketWorkspace';
}
