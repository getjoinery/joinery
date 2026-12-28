<?php
/**
 * Notification and MultiNotification classes
 *
 * In-app notification system for user-facing events.
 *
 * @version 1.4 - its owner sets only the read marks over the API; its words are marked for the AI as somebody else's
 * @version 1.3
 * @changelog 1.3 - a notification about a message names it (ntf_msg_message_id): the text it quotes goes when the message is deleted
 * @changelog 1.2 - ntf_create_time is stamped when the row is made; it was left empty
 */

class NotificationException extends SystemBaseException {}

class Notification extends SystemBase {
	public static $prefix = 'ntf';


	public static $tablename = 'ntf_notifications';
	public static $access_class = 'personal';
	public static $pkey_column = 'ntf_notification_id';

	// Retention: only READ notifications age out. An unread notification is
	// still owed to its recipient however old it is, so the qualifier is part
	// of the rule rather than a cutoff the operator has to get right.
	// 0 in the setting means never purge.
	public static $retention_policy = array(
		'label'          => 'Read notifications',
		'age_column'     => 'ntf_create_time',
		'age_unit'       => 'days',
		'only_where'     => 'ntf_is_read = true',
		'window_setting' => 'notification_retention_days',
	);

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	// A person marks their own notification read or clears it; making one is the site's.
	public static $api_owner_writes = array('update', 'delete');
	public static $api_owner_writable_fields = array('ntf_is_read', 'ntf_read_time');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = 'ntf_usr_user_id'; // recipient (not ntf_source_usr_user_id, the actor)
	public static $ai_description     = 'Notifications addressed to the user.';
	public static $ai_excluded_fields = [];
	// The words of a notification name the person who caused it and quote what they wrote.
	public static $ai_untrusted_fields = ['ntf_title', 'ntf_body'];

	protected static $foreign_key_actions = [
		'ntf_usr_user_id' => ['action' => 'permanent_delete'],
		// 'source' doesn't fit the {prefix}_{owner_prefix}_..._id convention
		// (the actor's own prefix isn't the column's first segment), so it
		// needs an explicit source table.
		'ntf_source_usr_user_id' => ['action' => 'null', 'source_table' => 'usr_users'],
		'ntf_msg_message_id' => ['action' => 'cascade', 'source_class' => 'Message'],
	];

	public static $field_specifications = array(
		'ntf_notification_id'       => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		// The badge count is "unread rows for this member": one index answers it.
		'ntf_usr_user_id'           => array('type' => 'int4', 'required' => true, 'index_with' => array('ntf_is_read')),
		'ntf_type'                  => array('type' => 'varchar(50)', 'required' => true),
		'ntf_title'                 => array('type' => 'varchar(255)', 'required' => true),
		'ntf_body'                  => array('type' => 'text'),
		'ntf_link'                  => array('type' => 'varchar(255)'),
		'ntf_is_read'               => array('type' => 'bool', 'default' => false),
		'ntf_read_time'             => array('type' => 'timestamp(6)'),
		'ntf_source_usr_user_id'    => array('type' => 'int4'),
		// The message ntf_body quotes, so the words go when it is deleted (Message::save()).
		'ntf_msg_message_id'        => array('type' => 'int8', 'is_nullable' => true, 'index' => true),
		'ntf_create_time'           => array('type' => 'timestamp(6)', 'default' => 'now()'),
		'ntf_delete_time'           => array('type' => 'timestamp(6)'),
	);

	/**
	 * Get unread notification count for a user — lightweight, no model instantiation
	 */
	public static function get_unread_count($user_id) {
		$dbconnector = DbConnector::get_instance();
		$dblink = $dbconnector->get_db_link();
		$sql = "SELECT COUNT(*) FROM ntf_notifications
				WHERE ntf_usr_user_id = ? AND ntf_is_read = false AND ntf_delete_time IS NULL";
		$q = $dblink->prepare($sql);
		$q->execute([$user_id]);
		return (int)$q->fetchColumn();
	}

	/**
	 * Factory method — creates and saves a notification. Telling a person
	 * something is the platform's doing whoever's request caused it, so the
	 * row is written past the model write-path check.
	 */
	public static function create_notification($recipient_user_id, $type, $title, $body, $link = null, $source_user_id = null, $message_id = null) {
		require_once(PathHelper::getIncludePath('data/notifications_class.php'));
		$ntf = new Notification(NULL);
		$ntf->set('ntf_usr_user_id', $recipient_user_id);
		$ntf->set('ntf_type', $type);
		$ntf->set('ntf_title', $title);
		$ntf->set('ntf_body', $body);
		$ntf->set('ntf_link', $link);
		$ntf->set('ntf_source_usr_user_id', $source_user_id);
		$ntf->set('ntf_msg_message_id', $message_id);
		SystemBase::rule_checked_write(function () use ($ntf) { $ntf->save(); });

		// Invalidate session cache if the recipient is the current user
		$session = SessionControl::get_instance();
		if ($session->get_user_id() == $recipient_user_id) {
			$_SESSION['notification_unread_count'] = null;
		}

		return $ntf;
	}

	function display_title() {
		return $this->get('ntf_title') ?: '';
	}
}

class MultiNotification extends SystemMultiBase {
	protected static $model_class = 'Notification';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['user_id'])) {
			$filters['ntf_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['unread_only']) && $this->options['unread_only']) {
			$filters['ntf_is_read'] = "= false";
		}

		if (isset($this->options['type'])) {
			$filters['ntf_type'] = [$this->options['type'], PDO::PARAM_STR];
		}


		return $this->_get_resultsv2('ntf_notifications', $filters, $this->order_by, $only_count, $debug);
	}
}
