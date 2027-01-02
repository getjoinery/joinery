<?php

require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('plugins/items/data/items_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

class ItemRelationException extends SystemBaseException {}

class ItemRelation extends SystemBase {
	public static $prefix = 'itr';
	public static $tablename = 'itr_item_relations';
	public static $access_class = 'content';
	/** Its user column names the author; writing it is the level's (SystemBase::$owner_writes). */
	public static $owner_writes = false;
	public static $pkey_column = 'itr_item_relation_id';

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'Relationships the user has defined between items.';
	public static $ai_excluded_fields = [];
	public static $url_namespace = 'item_relation';  //SUBDIRECTORY WHERE ITEMS ARE LOCATED EXAMPLE: DOMAIN.COM/URL_NAMESPACE/THIS_ITEM

	protected static $foreign_key_actions = [
		'itr_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'itr_itm_item_id_left' => ['action' => 'cascade'],
		'itr_itm_item_id_right' => ['action' => 'cascade'],
		'itr_itt_item_relation_type_id' => ['action' => 'prevent', 'message' => 'item relations of this type exist - retype or delete them first']
	];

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
	    'itr_item_relation_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'itr_itm_item_id_left' => array('type'=>'int4'),
	    'itr_itm_item_id_right' => array('type'=>'int4'),
	    'itr_external_link' => array('type'=>'text'),
	    'itr_itt_item_relation_type_id' => array('type'=>'int4'),
	    'itr_usr_user_id' => array('type'=>'int4'),
	    'itr_published_time' => array('type'=>'timestamp(6)'),
	    'itr_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'itr_delete_time' => array('type'=>'timestamp(6)'),
	);

	public static $field_constraints = array();	

	function save($debug=false) {
		
		parent::save($debug);
	}
	
}

class MultiItemRelation extends SystemMultiBase {
	protected static $model_class = 'ItemRelation';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        
        return $this->_get_resultsv2('itr_item_relations', $filters, $this->order_by, $only_count, $debug);
    }
}

?>
