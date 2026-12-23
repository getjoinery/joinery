<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));

class GroupMemberException extends SystemBaseException {}

class GroupMember extends SystemBase {	public static $prefix = 'grm';
	public static $tablename = 'grm_group_members';
	public static $access_class = 'content';
	public static $write_permission = 8;
	public static $pkey_column = 'grm_group_member_id';

	protected static $foreign_key_actions = [
		'grm_grp_group_id' => ['action' => 'cascade'],
		'grm_sbt_subscription_tier_id_given' => ['action' => 'null'],
	];

	// AI auto-discovery (read)
	// grm_foreign_key_id is polymorphic — its referent is determined by the parent
	// Group's category (user, event, etc.). The LLM can infer the type from context.
	public static $ai_readable        = true;
	public static $ai_description     = 'Membership join rows. grm_grp_group_id points to the Group; grm_foreign_key_id points to whatever the group contains (user, event, etc., depending on the group category).';
	public static $ai_excluded_fields = [];

	/**
	 * Field specifications define database column properties and validation rules
	 * 
	 * Database schema properties (used by update_database):
	 *   'type' => 'varchar(255)' | 'int4' | 'int8' | 'text' | 'timestamp' | 'bool' | etc.
	 *   'is_nullable' => true/false - Whether NULL values are allowed
	 *   'serial' => true/false - Auto-incrementing field
	 * 
	 * Validation and behavior properties (used by SystemBase):
	 *   'required' => true/false - Field must have non-empty value on save
	 *   'default' => mixed - Default value for new records (applied on INSERT only)
	 *   'zero_on_create' => true/false - Set to 0 when creating if NULL (INSERT only)
	 * 
	 * Note: Timestamp fields are auto-detected based on type for smart_get() and export_as_array()
	 */
	public static $field_specifications = array(
	    'grm_group_member_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'grm_grp_group_id' => array('type'=>'int4', 'required'=>true, 'unique_with'=>array (
  0 => 'grm_foreign_key_id',
)),
	    'grm_foreign_key_id' => array('type'=>'int8'),
	    // On a member's subscription tier membership alone: the tier an admin gave them by hand
	    // (SubscriptionTier::GetGivenTier()), which may be a lower one than this group's.
	    'grm_sbt_subscription_tier_id_given' => array('type'=>'int4'),
	);	

	function save($debug = false) {
		$result = parent::save($debug);
		self::forget_member_tier($this->get('grm_foreign_key_id'));
		return $result;
	}

	function permanent_delete($debug = false) {
		$member = $this->get('grm_foreign_key_id');
		$result = parent::permanent_delete($debug);
		self::forget_member_tier($member);
		return $result;
	}

function remove(){
		$this->guard_raw_write('soft_delete');
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		
		$q = $dblink->prepare('DELETE FROM grm_group_members WHERE grm_group_member_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		
		$success = $q->execute();
		self::forget_member_tier($this->get('grm_foreign_key_id'));
		
		return $success;		
	}	

	/**
	 * A subscription tier is held through a group, and the tier a user had is
	 * kept for the rest of the request: a membership that changes ends that.
	 * Nothing is kept until the tier class has been used.
	 */
	private static function forget_member_tier($foreign_key_id) {
		if (class_exists('SubscriptionTier', false)) {
			SubscriptionTier::clearUserCache((int)$foreign_key_id);
		}
	}

	// Unique constraints now handled automatically by SystemBase
	
}

class MultiGroupMember extends SystemMultiBase {
	protected static $model_class = 'GroupMember';
	function get_user_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $item) {
			$user = new User($item->get('grm_foreign_key_id'), TRUE);
			$items[$user->key] = $user->display_name();
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;
	}

	function get_event_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $item) {
			$event = new Event($item->get('grm_foreign_key_id'), TRUE);
			$items[$event->key] = $event->get('evt_name');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;
	}
	
	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['group_id'])) {
			$filters['grm_grp_group_id'] = [$this->options['group_id'], PDO::PARAM_INT];
		}

		if (isset($this->options['foreign_key_id'])) {
			$filters['grm_foreign_key_id'] = [$this->options['foreign_key_id'], PDO::PARAM_INT];
		}

		return $this->_get_resultsv2('grm_group_members', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
