<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class UrlException extends SystemBaseException {}

class Url extends SystemBase {
	public static $prefix = 'url';
	public static $tablename = 'url_urls';
	public static $access_class = 'config';
	public static $pkey_column = 'url_url_id';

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
	    'url_url_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'url_incoming' => array('type'=>'varchar(255)', 'required'=>true),
	    'url_redirect_url' => array('type'=>'varchar(255)'),
	    'url_redirect_file' => array('type'=>'varchar(255)'),
	    'url_type' => array('type'=>'int2'),
	    'url_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'url_delete_time' => array('type'=>'timestamp(6)'),
	);

	/**
	 * A typed redirect destination, kept as typed (the other site's paths may
	 * be case-sensitive): a full http(s) address, or a page on this site,
	 * which gets its leading slash when it was left out.
	 */
	public static function clean_destination($typed): string {
		$destination = trim((string)$typed);
		if (preg_match('~^(/|https?://)~i', $destination)) {
			return $destination;
		}
		return '/' . $destination;
	}
}

class MultiUrl extends SystemMultiBase {
	protected static $model_class = 'Url';
}

?>
