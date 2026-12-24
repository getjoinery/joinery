<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));

class SurveyQuestionException extends SystemBaseException {}

class SurveyQuestion extends SystemBase {	public static $prefix = 'srq';
	public static $tablename = 'srq_survey_questions';
	public static $access_class = 'content';
	public static $pkey_column = 'srq_survey_question_id';

	protected static $foreign_key_actions = [
		'srq_svy_survey_id' => ['action' => 'cascade'],
		'srq_qst_question_id' => ['action' => 'cascade'],
	];

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner, and no public-row rule: not open to a member
	public static $ai_description     = 'Questions associated with a survey (joins Question to Survey).';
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
	    'srq_survey_question_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'srq_svy_survey_id' => array('type'=>'int4', 'is_nullable'=>false, 'required'=>true),
	    // A question is on a survey once: save() refuses a second live row.
	    'srq_qst_question_id' => array('type'=>'int4', 'required'=>true, 'unique_with'=>array('srq_svy_survey_id')),
	    'srq_order' => array('type'=>'int4'),
	    'srq_delete_time' => array('type'=>'timestamp(6)'),
	);


	
}

class MultiSurveyQuestion extends SystemMultiBase {
	protected static $model_class = 'SurveyQuestion';
	
	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        if (isset($this->options['survey_id'])) {
            $filters['srq_svy_survey_id'] = [$this->options['survey_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['question_id'])) {
            $filters['srq_qst_question_id'] = [$this->options['question_id'], PDO::PARAM_INT];
        }
        
        
        // A survey's questions come in the order they were placed, then the order
        // they were added; a list that sorts by a column of its own says so.
        $order = $this->order_by ?: array('srq_order' => 'ASC', 'srq_survey_question_id' => 'ASC');

        return $this->_get_resultsv2('srq_survey_questions', $filters, $order, $only_count, $debug);
    }

}

?>
