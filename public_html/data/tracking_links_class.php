<?php
/**
 * TrackingLink — one ticket being followed somewhere.
 *
 * A ticket is a thing a source has that may need following (a received fault,
 * an incident), named by the source's key and a ref only that source
 * understands. A tracked thing is where it is being followed (a card), named
 * by a tracker's key and a ref only that tracker understands. Neither side
 * names the other; this row is the only place the two meet.
 *
 * A ticket is followed in one place: (trl_source, trl_source_ref) is unique.
 * A tracked thing may hold many tickets.
 *
 * States:
 *   open  being followed
 *   done  the tracker said it is finished
 *
 * trl_detail is what a release recorded about it (for us, a version).
 *
 * Rows are written only by Tracking (includes/Tracking.php), after each side
 * has checked its own viewer. See docs/tracking.md.
 *
 * @version 1.0.0
 */

class TrackingLink extends SystemBase {
	public static $prefix = 'trl';
	public static $tablename = 'trl_tracking_links';
	public static $access_class = 'personal';
	public static $pkey_column = 'trl_tracking_link_id';

	const STATE_OPEN = 'open';
	const STATE_DONE = 'done';

	/** Longest ref either side may use. */
	const REF_MAX = 255;

	public static $field_specifications = array(
		'trl_tracking_link_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'trl_source'           => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		'trl_source_ref'       => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true),
		'trl_tracker'          => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		'trl_tracker_ref'      => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true),
		'trl_state'            => array('type' => 'varchar(16)', 'is_nullable' => false, 'default' => 'open',
			'allowed_values' => array(self::STATE_OPEN, self::STATE_DONE)),
		'trl_detail'           => array('type' => 'varchar(255)', 'is_nullable' => true),
		// Who linked it.
		'trl_usr_user_id'      => array('type' => 'int4', 'is_nullable' => true),
		'trl_create_time'      => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
		'trl_done_time'        => array('type' => 'timestamp(6)', 'is_nullable' => true),
	);

	public static $index_specifications = array(
		// A ticket is followed in one place.
		array('columns' => array('trl_source', 'trl_source_ref'), 'unique' => true),
		array('columns' => array('trl_tracker', 'trl_tracker_ref')),
	);

	protected static $foreign_key_actions = array(
		'trl_usr_user_id' => array('action' => 'null', 'source_table' => 'usr_users'),
	);

	/** The link as the callables receive it. */
	public function as_array(): array {
		return array(
			'source'      => (string)$this->get('trl_source'),
			'source_ref'  => (string)$this->get('trl_source_ref'),
			'tracker'     => (string)$this->get('trl_tracker'),
			'tracker_ref' => (string)$this->get('trl_tracker_ref'),
			'state'       => (string)$this->get('trl_state'),
			'detail'      => (string)$this->get('trl_detail'),
		);
	}
}

class MultiTrackingLink extends SystemMultiBase {
	protected static $model_class = 'TrackingLink';
}
