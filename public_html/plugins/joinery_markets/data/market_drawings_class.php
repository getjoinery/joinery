<?php
/**
 * MarketDrawing — one thing a member drew on a symbol's chart.
 *
 * A drawing belongs to a member and a symbol and shows on every interval.
 *
 *   mkd_kind    which tool drew it (KINDS, with how many anchors each takes;
 *               0 is any number from two to MAX_POINTS, for the brushes, the
 *               path, the polyline and the ghost feed). hline's one anchor is a price alone,
 *               {p}; every other anchor is a time and a price, {t, p}, and a
 *               brush point may add f, where it sits within its bar. The trendline, ray and
 *               extended line are all `line`, told apart by their style.
 *   mkd_style   what Markets::cleanStyle() keeps: colour, width, dash, the
 *               tool's switches, its levels, its text
 *
 * A time is epoch seconds UTC. A member deletes their own drawing as a soft
 * delete (mkd_delete_time); the page's undo puts one back by saving it again
 * as a new row.
 *
 * @version 1.5.0
 */

class MarketDrawing extends SystemBase {

	/** Every kind of drawing, and how many anchors it has. Matches markets-tools.js. */
	const KINDS = array(
		'line' => 2, 'info' => 2, 'angle' => 2, 'hline' => 1, 'hray' => 1, 'vline' => 1, 'cross' => 1,
		'channel' => 3, 'regression' => 2, 'flat' => 3, 'disjoint' => 3,
		'pitchfork' => 3, 'schiff' => 3, 'mschiff' => 3, 'ipitchfork' => 3,
		'fib' => 2, 'fibext' => 3, 'fibchannel' => 3, 'fibtime' => 2, 'fibfan' => 2, 'fibtrendtime' => 3,
		'fibcircles' => 2, 'fibspiral' => 2, 'fibarcs' => 2, 'fibwedge' => 3, 'pitchfan' => 3,
		'gannbox' => 2, 'gannfixed' => 2, 'gannsquare' => 2, 'gannfan' => 2,
		'xabcd' => 5, 'cypher' => 5, 'headshoulders' => 7, 'abcd' => 4, 'trianglepattern' => 4, 'threedrives' => 6,
		'elliottimpulse' => 6, 'elliottcorrect' => 4, 'elliotttriangle' => 6, 'elliottdouble' => 4, 'elliotttriple' => 6,
		'cycliclines' => 2, 'timecycles' => 2, 'sineline' => 2,
		'long' => 3, 'short' => 3, 'forecast' => 2, 'barspattern' => 3, 'ghostfeed' => 0, 'sector' => 3,
		'avwap' => 1, 'fixedvp' => 2, 'anchoredvp' => 1,
		'pricerange' => 2, 'daterange' => 2, 'datepricerange' => 2,
		'brush' => 0, 'highlighter' => 0, 'arrowmarker' => 2, 'arrowline' => 2, 'arrowmarkup' => 1, 'arrowmarkdown' => 1,
		'rectangle' => 2, 'rotatedrect' => 3, 'path' => 0, 'circle' => 2, 'ellipse' => 3, 'polyline' => 0,
		'triangle' => 3, 'arc' => 3, 'curve' => 3, 'doublecurve' => 4,
	);

	/** The most points a drawing of any number of points holds. Matches markets-drawings.js. */
	const MAX_POINTS = 2000;

	public static $prefix = 'mkd';
	public static $tablename = 'mkd_market_drawings';
	public static $access_class = 'personal';
	public static $pkey_column = 'mkd_market_drawing_id';

	public static $field_specifications = array(
		'mkd_market_drawing_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'mkd_usr_user_id' => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true),
		'mkd_symbol'      => array('type' => 'varchar(32)', 'is_nullable' => false, 'required' => true, 'index' => true),
		'mkd_kind'        => array('type' => 'varchar(16)', 'is_nullable' => false, 'required' => true),
		'mkd_points'      => array('type' => 'jsonb', 'is_nullable' => false),
		'mkd_style'       => array('type' => 'jsonb', 'is_nullable' => true),
		'mkd_create_time' => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'mkd_update_time' => array('type' => 'timestamp(6)', 'stamp_on_save' => true),
		'mkd_delete_time' => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	protected static $foreign_key_actions = array(
		'mkd_usr_user_id' => array('action' => 'cascade'),
	);

	/** The drawing as the page holds it. */
	public function payload(): array {
		return array(
			'id'     => (int)$this->key,
			'symbol' => (string)$this->get('mkd_symbol'),
			'kind'   => (string)$this->get('mkd_kind'),
			'points' => $this->get_json_decoded('mkd_points') ?: array(),
			'style'  => $this->get_json_decoded('mkd_style') ?: new stdClass(),
		);
	}
}

class MultiMarketDrawing extends SystemMultiBase {
	protected static $model_class = 'MarketDrawing';
}
