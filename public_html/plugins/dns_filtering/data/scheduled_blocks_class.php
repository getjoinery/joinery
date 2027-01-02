<?php
// PathHelper is already loaded by the time this file is included

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/includes/ScrollDaddyHelper.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_block_filters_class.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_block_services_class.php'));
require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/scheduled_block_rules_class.php'));

class SdScheduledBlockException extends SystemBaseException {}

class SdScheduledBlock extends SystemBase {

	public static $prefix = 'sdb';
	public static $tablename = 'sdb_scheduled_blocks';
	public static $access_class = 'config';
	public static $pkey_column = 'sdb_scheduled_block_id';

	protected static $foreign_key_actions = array(
		'sdb_sdd_device_id' => array('action' => 'permanent_delete'),
	);

	public static $field_specifications = array(
	    'sdb_scheduled_block_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'sdb_sdd_device_id' => array('type'=>'int4'),
	    'sdb_name' => array('type'=>'varchar(64)'),
	    'sdb_is_always_on' => array('type'=>'bool', 'default'=>false),
	    'sdb_schedule_start' => array('type'=>'varchar(5)'),
	    'sdb_schedule_end' => array('type'=>'varchar(5)'),
	    'sdb_schedule_days' => array('type'=>'varchar(128)'),
	    'sdb_schedule_timezone' => array('type'=>'varchar(64)', 'validation'=>array('time_zone'=>true)),
	    'sdb_is_active' => array('type'=>'bool', 'default'=>true),
	    'sdb_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'sdb_delete_time' => array('type'=>'timestamp(6)'),
	);


	/** The member a block's device belongs to (sdd_usr_user_id), or 0. */
	public static function ownerOfBlock(int $block_id): int {
		if ($block_id <= 0) return 0;
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT sdd.sdd_usr_user_id FROM sdb_scheduled_blocks sdb
			   JOIN sdd_devices sdd ON sdd.sdd_device_id = sdb.sdb_sdd_device_id
			  WHERE sdb.sdb_scheduled_block_id = ?');
		$q->execute(array($block_id));
		return (int)$q->fetchColumn();
	}

	/** The member a device belongs to, or 0. */
	public static function ownerOfDevice(int $device_id): int {
		if ($device_id <= 0) return 0;
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT sdd_usr_user_id FROM sdd_devices WHERE sdd_device_id = ?');
		$q->execute(array($device_id));
		return (int)$q->fetchColumn();
	}

	/**
	 * A block is its device's, so its device owner's. Read through the stored
	 * device id: moving a block onto your own device is the model's level.
	 */
	public function access_owner_is($user_id): bool {
		return (int)$user_id > 0
			&& self::ownerOfDevice((int)$this->access_stored('sdb_sdd_device_id')) === (int)$user_id;
	}

	function authenticate_write($data) {
		// Load the device to verify ownership
		require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));
		$device = new SdDevice($this->get('sdb_sdd_device_id'), TRUE);
		$device->authenticate_write($data);
	}

	function authenticate_read($data) {
		require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));
		$device = new SdDevice($this->get('sdb_sdd_device_id'), TRUE);
		$device->authenticate_read($data);
	}

	/**
	 * The filter and service rules a save of these values would leave on this block:
	 * array('filters' => key => action, 'services' => key => action). save_rules()
	 * writes them, and DeviceLock is asked about them first.
	 *
	 * Each key is sent as 'rule_{key}': 0 (block), 1 (allow), or '' (its rule is
	 * removed). One that is not sent has its rule removed if it is in $editable_keys,
	 * and is left alone otherwise.
	 *
	 * @param array $sent The form's values
	 * @param array $skip_keys Keys to leave untouched whatever was sent (a filter the member's plan lacks)
	 * @param array $editable_keys Keys the form could edit: not sent means removed there
	 */
	function rules_if_saved(array $sent, array $skip_keys, array $editable_keys): array {
		$rules = array('filters' => $this->get_filter_rules(), 'services' => $this->get_service_rules());
		$known = array(
			'filters' => array_keys(ScrollDaddyHelper::$filters),
			'services' => array_keys(array_merge(...array_values(ScrollDaddyHelper::$services))),
		);
		foreach ($known as $kind => $keys) {
			foreach (array_diff($keys, $skip_keys) as $key) {
				$value = $sent['rule_' . $key] ?? null;
				if ($value !== null && $value !== '') {
					$rules[$kind][$key] = (int)$value;
				} elseif ($value !== null || in_array($key, $editable_keys, true)) {
					unset($rules[$kind][$key]);
				}
			}
		}
		return $rules;
	}

	/** Write this block's filter and service rules as rules_if_saved() gave them. */
	function save_rules(array $rules): void {
		$this->save_rules_of_kind(new MultiSdScheduledBlockFilter(array('block_id' => $this->key)), 'SdScheduledBlockFilter', 'sbf', 'filter', $rules['filters']);
		$this->save_rules_of_kind(new MultiSdScheduledBlockService(array('block_id' => $this->key)), 'SdScheduledBlockService', 'sbs', 'service', $rules['services']);
	}

	private function save_rules_of_kind($stored, string $class, string $prefix, string $kind, array $rules): void {
		foreach ($stored as $row) {
			$key = $row->get($prefix . '_' . $kind . '_key');
			if (!isset($rules[$key])) {
				$row->permanent_delete();
			} elseif ((int)$row->get($prefix . '_action') !== $rules[$key]) {
				$row->set($prefix . '_action', $rules[$key]);
				$row->save();
			}
			unset($rules[$key]);
		}
		foreach ($rules as $key => $action) {
			$row = new $class(NULL);
			$row->set($prefix . '_sdb_scheduled_block_id', $this->key);
			$row->set($prefix . '_' . $kind . '_key', $key);
			$row->set($prefix . '_action', $action);
			$row->save();
		}
	}

	/**
	 * This block as DeviceLock compares it: its schedule and the rules in effect.
	 * With $filter_and_service_rules (from rules_if_saved()), as a save would leave it.
	 */
	function lock_state(?array $filter_and_service_rules = null): array {
		$sets = $filter_and_service_rules ?? array('filters' => $this->get_filter_rules(), 'services' => $this->get_service_rules());
		$rules = array();
		foreach ($sets as $kind => $actions) {
			foreach ($actions as $key => $action) {
				$rules[$kind . ' ' . $key] = $action;
			}
		}
		foreach (($this->key ? new MultiSdScheduledBlockRule(array('block_id' => $this->key, 'active' => true)) : array()) as $rule) {
			$rules['domain rule ' . $rule->key] = (int)$rule->get('sbr_action');
		}
		return array(
			'schedule' => array(
				'days' => json_decode((string)$this->get('sdb_schedule_days'), true) ?: array(),
				'start' => $this->get('sdb_schedule_start'),
				'end' => $this->get('sdb_schedule_end'),
			),
			'rules' => $rules,
		);
	}

	/**
	 * Check if this scheduled block is currently active based on time and day.
	 * Always-on blocks are active at all times.
	 */
	function is_active_now() {
		if (!$this->get('sdb_is_active')) {
			return false;
		}

		if ($this->get('sdb_is_always_on')) {
			return true;
		}

		$start = $this->get('sdb_schedule_start');
		$end = $this->get('sdb_schedule_end');
		$days_json = $this->get('sdb_schedule_days');
		$tz_string = $this->get('sdb_schedule_timezone');

		if (!$start || !$end || !$days_json || !$tz_string) {
			return false;
		}

		$days = json_decode($days_json, true);
		if (!is_array($days) || empty($days)) {
			return false;
		}

		try {
			$tz = LibraryFunctions::time_zone($tz_string);
		} catch (Exception $e) {
			return false;
		}

		$now = new DateTime('now', $tz);
		$today = strtolower($now->format('D'));
		$current_time = $now->format('H:i');

		$start_ts = strtotime($start);
		$end_ts = strtotime($end);
		$current_ts = strtotime($current_time);

		if ($end_ts < $start_ts) {
			// Overnight block
			if (in_array($today, $days) && $current_ts >= $start_ts) {
				return true;
			}
			// Check if yesterday was a scheduled day and we're in the continuation
			$yesterday = strtolower($now->modify('-1 day')->format('D'));
			if (in_array($yesterday, $days) && $current_ts < $end_ts) {
				return true;
			}
			return false;
		} else {
			// Normal daytime block
			if (in_array($today, $days) && $current_ts >= $start_ts && $current_ts < $end_ts) {
				return true;
			}
			return false;
		}
	}

	/**
	 * Get a human-readable schedule display string.
	 * e.g. "Mon-Fri, 9:00 PM - 7:00 AM" or "Every day, 9:00 PM - 7:00 AM"
	 */
	function get_schedule_display() {
		$start = $this->get('sdb_schedule_start');
		$end = $this->get('sdb_schedule_end');
		$days_json = $this->get('sdb_schedule_days');

		if (!$start || !$end || !$days_json) {
			return '';
		}

		$days = json_decode($days_json, true);
		if (!is_array($days) || empty($days)) {
			return '';
		}

		// Format times to 12-hour
		$start_display = date('g:i A', strtotime($start));
		$end_display = date('g:i A', strtotime($end));

		// Format days
		$all_days = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
		$weekdays = ['mon', 'tue', 'wed', 'thu', 'fri'];

		if (count($days) == 7) {
			$days_display = 'Every day';
		} elseif ($days == $weekdays) {
			$days_display = 'Mon–Fri';
		} else {
			$day_labels = ['mon'=>'Mon','tue'=>'Tue','wed'=>'Wed','thu'=>'Thu','fri'=>'Fri','sat'=>'Sat','sun'=>'Sun'];
			$labels = [];
			foreach ($all_days as $d) {
				if (in_array($d, $days)) {
					$labels[] = $day_labels[$d];
				}
			}
			$days_display = implode(', ', $labels);
		}

		return $days_display . ', ' . $start_display . ' – ' . $end_display;
	}

	/**
	 * Count the number of rules (filter + service rules) in this block.
	 */
	function count_rules() {
		$filter_count = (new MultiSdScheduledBlockFilter(['block_id' => $this->key]))->count_all();
		$service_count = (new MultiSdScheduledBlockService(['block_id' => $this->key]))->count_all();
		return $filter_count + $service_count;
	}

	/**
	 * Get all filter rules for this block as an associative array.
	 * @return array ['filter_key' => action_int, ...]
	 */
	function get_filter_rules() {
		if (!$this->key) {
			return array();   // an unsaved block has none, and no id to look by
		}
		$rules = new MultiSdScheduledBlockFilter(['block_id' => $this->key]);
		$rules->load();
		$result = [];
		foreach ($rules as $rule) {
			$result[$rule->get('sbf_filter_key')] = (int)$rule->get('sbf_action');
		}
		return $result;
	}

	/**
	 * Get all service rules for this block as an associative array.
	 * @return array ['service_key' => action_int, ...]
	 */
	function get_service_rules() {
		if (!$this->key) {
			return array();   // an unsaved block has none, and no id to look by
		}
		$rules = new MultiSdScheduledBlockService(['block_id' => $this->key]);
		$rules->load();
		$result = [];
		foreach ($rules as $rule) {
			$result[$rule->get('sbs_service_key')] = (int)$rule->get('sbs_action');
		}
		return $result;
	}

	/**
	 * Add a custom domain rule to this scheduled block.
	 *
	 * $hard_block marks the rule for client-side connection-level enforcement
	 * (tunnel/VPN layers); the DNS resolver ignores it. Callers gate where
	 * the flag is allowed (block-action rules on the always-on block).
	 */
	function add_rule($hostname, $action, $hard_block = false) {
		$hostname = SdScheduledBlockRule::clean_hostname($hostname);
		if ($hostname === '') {
			return false;
		}

		$rule = new SdScheduledBlockRule(NULL);
		$rule->set('sbr_sdb_scheduled_block_id', $this->key);
		$rule->set('sbr_hostname', $hostname);
		$rule->set('sbr_is_active', 1);
		$rule->set('sbr_action', $action);
		$rule->set('sbr_hard_block', $hard_block ? 1 : 0);
		$rule->save();
		$rule->load();
		return $rule;
	}

	function delete_rule($rule_id) {
		$rule = new SdScheduledBlockRule($rule_id, TRUE);
		$rule->permanent_delete();
		return true;
	}

	function permanent_delete_all_rules() {
		if (!$this->key) {
			return;   // no id to look by: the collection would hold every block's
		}
		$rules = new MultiSdScheduledBlockRule(['block_id' => $this->key]);
		$rules->load();
		foreach ($rules as $rule) {
			$rule->permanent_delete();
		}
	}

	function permanent_delete_all_filters() {
		if (!$this->key) {
			return;   // no id to look by: the collection would hold every block's
		}
		$filters = new MultiSdScheduledBlockFilter(['block_id' => $this->key]);
		$filters->load();
		foreach ($filters as $filter) {
			$filter->permanent_delete();
		}
	}

	function permanent_delete_all_services() {
		if (!$this->key) {
			return;   // no id to look by: the collection would hold every block's
		}
		$services = new MultiSdScheduledBlockService(['block_id' => $this->key]);
		$services->load();
		foreach ($services as $service) {
			$service->permanent_delete();
		}
	}

	function permanent_delete($debug = false) {
		if (!$this->key) {
			return true;   // never saved, or deleted already: nothing to remove
		}
		$this->permanent_delete_all_rules();
		$this->permanent_delete_all_filters();
		$this->permanent_delete_all_services();
		parent::permanent_delete($debug);
		return true;
	}

	/**
	 * Get or create the always-on block for a device.
	 * Every device has exactly one always-on block, created on demand if missing,
	 * by whichever page first lists the device: the server's own write, which asks
	 * nobody's right. A caller decides whose device it is before it calls.
	 */
	static function getOrCreateAlwaysOnBlock($device_id) {
		$existing = new MultiSdScheduledBlock(
			array('device_id' => $device_id, 'is_always_on' => true),
			array('sdb_scheduled_block_id' => 'ASC'),
			1
		);
		$existing->load();
		if (count($existing) > 0) {
			return $existing->get(0);
		}

		$block = new SdScheduledBlock(NULL);
		$block->set('sdb_sdd_device_id', $device_id);
		$block->set('sdb_name', 'Always-On Rules');
		$block->set('sdb_is_always_on', true);
		$block->set('sdb_is_active', true);
		SystemBase::server_initiated_write(function () use ($block) { $block->save(); });
		$block->load();
		return $block;
	}

}

class MultiSdScheduledBlock extends SystemMultiBase {
	protected static $model_class = 'SdScheduledBlock';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['device_id'])) {
            $filters['sdb_sdd_device_id'] = [$this->options['device_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['is_active'])) {
            $filters['sdb_is_active'] = $this->options['is_active'] ? "= TRUE" : "= FALSE";
        }

        if (isset($this->options['is_always_on'])) {
            $filters['sdb_is_always_on'] = $this->options['is_always_on'] ? "= TRUE" : "= FALSE";
        }

        if (isset($this->options['deleted'])) {
            $filters['sdb_delete_time'] = $this->options['deleted'] ? "IS NOT NULL" : "IS NULL";
        } else {
			// Default: exclude deleted
			$filters['sdb_delete_time'] = "IS NULL";
		}

        return $this->_get_resultsv2('sdb_scheduled_blocks', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
