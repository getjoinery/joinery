<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/content_versions_class.php'));
require_once(PathHelper::getIncludePath('data/groups_class.php'));

class QuestionOptionException extends SystemBaseException {}

class QuestionOption extends SystemBase {	public static $prefix = 'qop';
	public static $tablename = 'qop_question_options';
	public static $access_class = 'content';
	public static $pkey_column = 'qop_question_option_id';

	protected static $foreign_key_actions = [
		'qop_qst_question_id' => ['action' => 'cascade'],
	];

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;

	/** A lookup row with no hidden state: every row is public (PublicRows). */
	public function is_public_row(): bool {
		return true;
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array();
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Answer choices for multiple-choice questions.';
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
	    'qop_question_option_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'qop_qst_question_id' => array('type'=>'int4', 'required'=>true),
	    'qop_question_option_label' => array('type'=>'varchar(255)'),
	    'qop_question_option_value' => array('type'=>'varchar(255)'),
	    'qop_edited_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'qop_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

}

class MultiQuestionOption extends SystemMultiBase {
	protected static $model_class = 'QuestionOption';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $question_option) {
			$items[$question_option->get('qop_question_option_value')] = $question_option->get('qop_question_option_label');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		// Note: Invalid filters removed - qop_usr_user_id and qop_is_published fields do not exist in model

		if (isset($this->options['question_id'])) {
			$filters['qop_qst_question_id'] = [$this->options['question_id'], PDO::PARAM_INT];
		}

		return $this->_get_resultsv2('qop_question_options', $filters, $this->order_by, $only_count, $debug);
	}
}

?>
