<?php
/**
 * BoardList — one column on a board. Archive hides it (and its cards stay put
 * inside it); there is no soft delete, because archive is the everyday undo.
 *
 * A list can mean something (bls_role): a card arriving in a "done" list is
 * ticked done, and a "shipped" list is where a release moves the cards that
 * were waiting in the done list. Most lists mean nothing and the role is
 * empty. See BoardsTracking.
 *
 * @version 1.1.0 - bls_role: a list can mean done, or shipped
 * @version 1.0.0
 */

class BoardList extends SystemBase {

	const ROLE_NONE = '';
	const ROLE_DONE = 'done';
	const ROLE_SHIPPED = 'shipped';

	/** The roles a board admin picks from, with their words. */
	const ROLES = array(
		self::ROLE_NONE    => 'Nothing special',
		self::ROLE_DONE    => 'Cards here are done',
		self::ROLE_SHIPPED => 'Released cards land here',
	);

	public static $prefix = 'bls';
	public static $tablename = 'bls_lists';
	public static $access_class = 'content';
	public static $pkey_column = 'bls_list_id';

	public static $field_specifications = array(
		'bls_list_id'       => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'bls_bbd_board_id'  => array('type' => 'int8', 'is_nullable' => false, 'required' => true, 'index' => true,
			'foreign_key' => array('table' => 'bbd_boards', 'column' => 'bbd_board_id', 'on_delete' => 'CASCADE')),
		'bls_name'          => array('type' => 'varchar(255)', 'is_nullable' => false, 'required' => true),
		// numeric(20,6), not a float: see Boards::MIN_POSITION_GAP.
		'bls_position'      => array('type' => 'numeric(20,6)', 'is_nullable' => false, 'default' => 0),
		'bls_archived_time' => array('type' => 'timestamp(6)', 'is_nullable' => true),
		// What the list means, if anything: NULL, 'done' or 'shipped'.
		'bls_role'          => array('type' => 'varchar(16)', 'is_nullable' => true),
		'bls_create_time'   => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
	);

	protected static $foreign_key_actions = array(
		'bls_bbd_board_id' => array('action' => 'permanent_delete'),
	);

	/** The list's role: '', 'done' or 'shipped'. */
	public function role(): string {
		$role = (string)$this->get('bls_role');
		return isset(self::ROLES[$role]) ? $role : self::ROLE_NONE;
	}

	public function boardId(): int {
		return (int)$this->get('bls_bbd_board_id');
	}

	function authenticate_read($data) {
		Boards::assertRoleForBoardId($this->boardId(), $data, 'viewer');
	}

	function authenticate_write($data) {
		Boards::assertRoleForBoardId($this->boardId(), $data, 'editor');
	}
}

class MultiBoardList extends SystemMultiBase {
	protected static $model_class = 'BoardList';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();
		if (isset($this->options['archived'])) {
			$filters['bls_archived_time'] = $this->options['archived'] ? 'IS NOT NULL' : 'IS NULL';
		}
		return $this->_get_resultsv2('bls_lists', $filters, $this->order_by, $only_count, $debug);
	}
}
