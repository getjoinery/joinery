<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/users_class.php'));

class SurveyAnswerException extends SystemBaseException {}

class SurveyAnswer extends SystemBase {	public static $prefix = 'sva';

	public static $tablename = 'sva_survey_answers';
	public static $access_class = 'personal';
	public static $pkey_column = 'sva_survey_answer_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'The user\'s answers to survey questions.';
	public static $ai_excluded_fields = [];
	public static $ai_untrusted_fields = ['sva_answer'];

	protected static $foreign_key_actions = [
		// No person, not the shared deleted account: one person has one answer to a question.
		'sva_usr_user_id' => ['action' => 'null'],
		'sva_svy_survey_id' => ['action' => 'cascade'],
		'sva_qst_question_id' => ['action' => 'cascade']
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
	    'sva_survey_answer_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'sva_svy_survey_id' => array('type'=>'int4', 'is_nullable'=>false, 'required'=>true, 'unique_with'=>array (
  0 => 'sva_qst_question_id',
  1 => 'sva_usr_user_id',
)),
	    'sva_qst_question_id' => array('type'=>'int4', 'required'=>true),
	    'sva_usr_user_id' => array('type'=>'int4'),
	    'sva_answer' => array('type'=>'text'),
	    'sva_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	);

	static function get_answer($survey_id, $question_id, $user_id) {
		
		$answer = new MultiSurveyAnswer(array(
			'survey_id' => $survey_id,
			'question_id' => $question_id,
			'user_id' => $user_id,
		));
		 
		return $answer->first() ?: false;
	}	

	/**
	 * Keep this person's answer to a question of a survey. One person has one
	 * answer to it, so answering again changes the answer already there.
	 */
	static function record($survey_id, $question_id, $user_id, $answer): SurveyAnswer {
		$survey_answer = self::get_answer($survey_id, $question_id, $user_id);
		if (!$survey_answer) {
			$survey_answer = new SurveyAnswer(NULL);
			$survey_answer->set('sva_svy_survey_id', $survey_id);
			$survey_answer->set('sva_qst_question_id', $question_id);
			$survey_answer->set('sva_usr_user_id', $user_id);
		}
		$survey_answer->set('sva_answer', $answer);
		$survey_answer->save();
		return $survey_answer;
	}

	/** Whose answer it is, by name. It outlives a deleted account, without the person. */
	public function person_name(): string {
		$user_id = (int)$this->get('sva_usr_user_id');
		return $user_id ? (new User($user_id, TRUE))->display_name() : 'Deleted account';
	}

	// Unique constraints now handled automatically by SystemBase
	
}

class MultiSurveyAnswer extends SystemMultiBase {
	protected static $model_class = 'SurveyAnswer';
	function get_user_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $item) {
			$user = new User($item->get('sva_usr_user_id'), TRUE);
			$items[$user->key] = $user->display_name();
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;
	}
	
	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        if (isset($this->options['survey_id'])) {
            $filters['sva_svy_survey_id'] = [$this->options['survey_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['question_id'])) {
            $filters['sva_qst_question_id'] = [$this->options['question_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['user_id'])) {
            $filters['sva_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }
        
        return $this->_get_resultsv2('sva_survey_answers', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
