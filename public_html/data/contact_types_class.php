<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class ContactTypeException extends SystemBaseException {}

class ContactType extends SystemBase {	public static $prefix = 'ctt';
	public static $tablename = 'ctt_contact_types';
	public static $access_class = 'content';
	public static $pkey_column = 'ctt_contact_type_id';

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
	    'ctt_contact_type_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'ctt_name' => array('type'=>'varchar(255)', 'required'=>true),
	    'ctt_description' => array('type'=>'varchar(255)'),
	    'ctt_delete_time' => array('type'=>'timestamp(6)'),
	    'ctt_provider_list_id' => array('type'=>'varchar(255)'),
	);

public static function ToReadable($ctt_contact_type_id){
		// A deleted type still has a name, for the rows that carry it.
		$contact_type = ContactType::GetByColumn('ctt_contact_type_id', (int)$ctt_contact_type_id, true);
		return $contact_type ? $contact_type->get('ctt_name') : '';
	}

}

class MultiContactType extends SystemMultiBase {
	protected static $model_class = 'ContactType';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $contact_type) {
			$items[$contact_type->key] = $contact_type->get('ctt_name');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        

        return $this->_get_resultsv2('ctt_contact_types', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
