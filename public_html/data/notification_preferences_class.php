<?php
/**
 * NotificationPreference and MultiNotificationPreference classes
 *
 * Per-user, per-signal preferences for notification delivery. One row per
 * (user, signal) the user has explicitly configured — absence of a row means
 * defaults apply. Three meaningful booleans: subscribe/mute, also-email-me, and
 * push (on by default: a member with no browser or phone registered gets no
 * push either way).
 *
 * @version 1.4
 * @changelog 1.4 - save() refuses a subscription its owner may not hold (Notify::may_follow())
 * @changelog 1.3 - ntp_push_enabled
 * @changelog 1.2 - ntp_create_time is stamped when the row is made; it was left empty
 */

class NotificationPreferenceException extends SystemBaseException {}

class NotificationPreference extends SystemBase {
	public static $prefix = 'ntp';


	public static $tablename = 'ntp_notification_preferences';
	public static $access_class = 'personal';
	public static $pkey_column = 'ntp_notification_preference_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_owner_writes = array('create', 'update');

	protected static $foreign_key_actions = [
		'ntp_usr_user_id' => ['action' => 'permanent_delete'],
	];

	public static $field_specifications = array(
		'ntp_notification_preference_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true),
		'ntp_usr_user_id'   => array('type' => 'int4', 'required' => true),
		'ntp_signal_name'   => array('type' => 'varchar(100)', 'required' => true),
		'ntp_subscribed'    => array('type' => 'bool', 'default' => true),
		'ntp_email_enabled' => array('type' => 'bool', 'default' => false),
		'ntp_push_enabled'  => array('type' => 'bool', 'default' => true),
		'ntp_create_time'   => array('type' => 'timestamp(6)', 'default' => 'now()'),
		'ntp_delete_time'   => array('type' => 'timestamp(6)'),
	);

	/**
	 * A subscription to a topic is saved only for someone who may follow it
	 * (Notify::may_follow()), whoever saves it and by whatever door. Muting is
	 * open to everybody, and so is a signal that is not a topic.
	 */
	function save($debug = false) {
		$subscribed = $this->get('ntp_subscribed');
		$muted = $subscribed !== null && filter_var($subscribed, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
		if (!$muted && !$this->get('ntp_delete_time')) {
			$meta = Notify::notifiable_signals()[(string)$this->get('ntp_signal_name')] ?? null;
			if (!empty($meta['notify']['supports_topic'])) {
				$user = User::GetByColumn('usr_user_id', (int)$this->get('ntp_usr_user_id'));
				if (!$user || !Notify::may_follow($meta, $user)) {
					throw new DisplayableUserException('Only an admin account can follow this alert.');
				}
			}
		}
		return parent::save($debug);
	}

	/**
	 * Load the preference row for a (user, signal) pair, or NULL if none.
	 */
	public static function get_for($user_id, $signal_name) {
		$multi = new MultiNotificationPreference(
			array('user_id' => $user_id, 'signal_name' => $signal_name, 'deleted' => false),
			array(),
			1
		);
		$multi->load();
		foreach ($multi as $pref) {
			return $pref;
		}
		return NULL;
	}
}

class MultiNotificationPreference extends SystemMultiBase {
	protected static $model_class = 'NotificationPreference';

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = array();

		if (isset($this->options['user_id'])) {
			$filters['ntp_usr_user_id'] = array($this->options['user_id'], PDO::PARAM_INT);
		}

		if (isset($this->options['signal_name'])) {
			$filters['ntp_signal_name'] = array($this->options['signal_name'], PDO::PARAM_STR);
		}

		if (isset($this->options['subscribed'])) {
			$filters['ntp_subscribed'] = $this->options['subscribed'] ? "= true" : "= false";
		}


		return $this->_get_resultsv2('ntp_notification_preferences', $filters, $this->order_by, $only_count, $debug);
	}
}
