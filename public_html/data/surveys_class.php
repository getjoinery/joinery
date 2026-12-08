<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/survey_answers_class.php'));

class SurveyException extends SystemBaseException {}

class Survey extends SystemBase {	public static $prefix = 'svy';
	public static $tablename = 'svy_surveys';
	public static $access_class = 'content';
	public static $pkey_column = 'svy_survey_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return !$this->get('svy_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('deleted' => FALSE);
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Admin-curated surveys.';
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
	    'svy_survey_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'svy_name' => array('type'=>'varchar(255)'),
	    'svy_edited_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'svy_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'svy_delete_time' => array('type'=>'timestamp(6)'),
	);

function get_users_who_answered() {

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$sql = 'SELECT count(*) as count, sva_usr_user_id FROM sva_survey_answers WHERE sva_svy_survey_id = ? GROUP BY sva_usr_user_id';
		$q = $dblink->prepare($sql);
		$success = $q->execute([$this->key]);
		$q->setFetchMode(PDO::FETCH_OBJ);

		return $q;
	}	

	function get_num_users_who_answered() {

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$sql = 'SELECT COUNT(DISTINCT sva_usr_user_id) as count FROM sva_survey_answers WHERE sva_svy_survey_id = ?';
		$q = $dblink->prepare($sql);
		$success = $q->execute([$this->key]);
		$q->setFetchMode(PDO::FETCH_OBJ);

		return $q->fetch()->count;;
	}	
	
}

class MultiSurvey extends SystemMultiBase {
	protected static $model_class = 'Survey';

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        
        return $this->_get_resultsv2('svy_surveys', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
