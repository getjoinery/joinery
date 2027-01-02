<?php
// PathHelper is already loaded by the time this file is included

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/device_backups_class.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_blocks_class.php'));

class SdDeviceException extends SystemBaseException {}

class SdDevice extends SystemBase {

	public static $prefix = 'sdd';
	public static $tablename = 'sdd_devices';
	public static $access_class = 'personal';
	public static $pkey_column = 'sdd_device_id';

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'DNS-filtering devices the user has registered.';
	public static $ai_excluded_fields = ['sdd_deactivation_pin', 'sdd_resolver_uid'];
	public static $ai_untrusted_fields = ['sdd_device_name', 'sdd_device_type', 'sdd_timezone'];

	protected static $foreign_key_actions = [
		'sdd_usr_user_id' => ['action' => 'permanent_delete'],
	];

	/** What anybody but its owner needs to read a device's query log: it lists every site a person visits, so more than the device's own personal:read. */
	const LOG_READ = 'restricted:read';

	/** The event-log row of a query log somebody asked to empty: who asked, and in the note whose device. */
	const LOG_ERASE_EVENT = 'dns_query_log_erase';

	public static $field_specifications = array(
	    'sdd_device_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'sdd_device_name' => array('type'=>'varchar(64)'),
	    'sdd_device_type' => array('type'=>'varchar(32)'),
	    'sdd_usr_user_id' => array('type'=>'int4'),
	    'sdd_is_active' => array('type'=>'bool'),
	    'sdd_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'sdd_delete_time' => array('type'=>'timestamp(6)'),
	    'sdd_deactivation_pin' => array('type'=>'varchar(10)'),
	    'sdd_timezone' => array('type'=>'varchar(64)', 'validation'=>array('time_zone'=>true)),
	    'sdd_allow_device_edits' => array('type'=>'int4'),
	    'sdd_activate_time' => array('type'=>'timestamp(6)'),
	    'sdd_resolver_uid' => array('type'=>'varchar(32)'),
	    'sdd_log_queries' => array('type'=>'bool', 'default'=>false),
	);

	static function createDevice($device, $user, $post_vars){
		// The owner types this on the device to turn filtering off, so it must not be guessable.
		$deactivation_pin = random_int(100000, 999999);

		$device_name = 'user'.$user->key . '-' . trim(preg_replace("/[^a-zA-Z0-9\s'-]/", "", $post_vars['device_name']));
		$device_type = trim(preg_replace("/[^a-zA-Z0-9\s'-]/", "", $post_vars['device_type']));

		// Generate a unique 32-char hex resolver UID for DoH/DoT routing
		$resolver_uid = bin2hex(random_bytes(16));

		$device->set('sdd_timezone', strip_tags($post_vars['sdd_timezone']));
		$device->set('sdd_usr_user_id', $user->key);
		$device->set('sdd_is_active', true);
		$device->set('sdd_allow_device_edits', $post_vars['sdd_allow_device_edits']);
		$device->set('sdd_deactivation_pin', $deactivation_pin);
		$device->set('sdd_device_type', $device_type);
		$device->set('sdd_device_name', $device_name);
		$device->set('sdd_resolver_uid', $resolver_uid);
		$device->set('sdd_activate_time', gmdate('Y-m-d H:i:s'));

		$device->prepare();
		$device->save();

		// Every device gets an always-on block for its baseline policy
		SdScheduledBlock::getOrCreateAlwaysOnBlock($device->key);

		return $device;
	}

	/**
	 * A schedule runs by the time zone on its own row, which is its device's. So
	 * saving a device gives its zone to its schedules, in the same transaction.
	 */
	function save($debug=false){
		$db = DbConnector::get_instance()->get_db_link();
		$own = !$db->inTransaction();
		if($own){ $db->beginTransaction(); }
		try{
			$result = parent::save($debug);
			$zone = (string)$this->get('sdd_timezone');
			foreach(($zone !== '' ? new MultiSdScheduledBlock(['device_id' => $this->key]) : array()) as $block){
				if($block->get('sdb_schedule_start') && $block->get('sdb_schedule_timezone') !== $zone){
					$block->set('sdb_schedule_timezone', $zone);
					$block->save();
				}
			}
			if($own){ $db->commit(); }
			return $result;
		}
		catch(Throwable $e){
			if($own && $db->inTransaction()){ $db->rollBack(); }
			throw $e;
		}
	}

	// No external activation needed - devices are always active once created
	function check_activate(){
		return true;
	}

	/** Whether the session may read this device's query log: its owner, or LOG_READ. */
	function can_read_log($session): bool {
		return $this->access_owner_is($session->get_user_id()) || Access::decide(self::LOG_READ, $session);
	}

	function get_readable_name(){
		return preg_replace('/^user\d+-/', '', $this->get('sdd_device_name'));
	}

	// Sunday-only impulse-lock for the recovery audience: prevents a user from
	// removing their own filters at 2am. Opt out via sdd_allow_device_edits.
	// Whether the lock is open; DeviceLock says what it holds while it is not.
	// Edits are also permitted for 24 hours after the device is created or activated.
	function are_filters_editable(){
		if($this->get('sdd_allow_device_edits')){
			return true;
		}

		foreach(array('sdd_create_time', 'sdd_activate_time') as $column){
			if($this->get($column) && time() - strtotime($this->get($column) . ' UTC') < 24 * 60 * 60){
				return true;
			}
		}

		$weekday = 'Sunday';
		$timezone = LibraryFunctions::time_zone_name($this->get('sdd_timezone')) ?: 'America/New_York';

		$weekday = strtolower($weekday);
		$currentDay = strtolower((new DateTime('now', LibraryFunctions::time_zone($timezone)))->format('l'));
		return $weekday === $currentDay;
	}

	function permanent_delete($debug = false){
		if (!$this->key) {
			return true;   // never saved, or deleted already: no id to find its blocks by
		}
		// Delete all scheduled blocks for this device
		$blocks = new MultiSdScheduledBlock(['device_id' => $this->key]);
		$blocks->load();
		foreach ($blocks as $block) {
			$block->permanent_delete();
		}

		// Save deactivation pin history
		$device_backup = new SdDeviceBackup(NULL);
		$device_backup->set('sbk_device_backup_name', $this->get('sdd_device_name'));
		$device_backup->set('sbk_usr_user_id', $this->get('sdd_usr_user_id'));
		$device_backup->set('sbk_deactivation_pin', $this->get('sdd_deactivation_pin'));
		$device_backup->save();

		parent::permanent_delete();
		return true;
	}

}

class MultiSdDevice extends SystemMultiBase {
	protected static $model_class = 'SdDevice';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $sddevice) {
			$items[$sddevice->key] = '('.$sddevice->key.') '.$sddevice->get('sdd_device_name');
		}
		if ($include_new) {
			$items['Enter New Below'] = 'new';
		}
		return $items;
	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['sdd_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['active'])) {
            $filters['sdd_is_active'] = $this->options['active'] ? "= TRUE" : "= FALSE";
        }


        return $this->_get_resultsv2('sdd_devices', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
