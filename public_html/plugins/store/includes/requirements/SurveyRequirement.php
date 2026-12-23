<?php
/**
 * SurveyRequirement
 *
 * Auto-activating requirement for events with evt_survey_display = 'required_before_purchase'.
 * Renders all survey questions on the product page.
 * Config: {"survey_id": N, "event_id": N}
 *
 * A question's field is question_N, as Question::output_question() names it;
 * what the order keeps of it is survey_q_N.
 *
 * @version 1.4 - a registration's survey is marked completed only by a purchase that was asked it
 * @version 1.3 - a question a QuestionRequirement on the same product also asks is read as given, not as shown
 * @version 1.2 - reads the fields the form posts (question_N), ticked lists included; buying again changes the answers already there
 * @version 1.1 - EventRegistrant resolves by name; no require of the event plugin's file
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));
require_once(PathHelper::getIncludePath('data/survey_questions_class.php'));
require_once(PathHelper::getIncludePath('data/questions_class.php'));
require_once(PathHelper::getIncludePath('data/survey_answers_class.php'));

class SurveyRequirement extends AbstractProductRequirement {

    const LABEL = 'Survey';

    public function getFormGroup() { return 'questions'; }

    /** @var array Cached SurveyQuestion objects */
    private $survey_questions = null;

    private function getSurveyQuestions() {
        if ($this->survey_questions === null) {
            $this->survey_questions = array();
            if (!empty($this->config['survey_id'])) {
                $sq = new MultiSurveyQuestion(
                    array('survey_id' => $this->config['survey_id'], 'deleted' => false),
                    array('srq_order' => 'ASC')
                );
                $sq->load();
                foreach ($sq as $survey_question) {
                    $question_id = $survey_question->get('srq_qst_question_id');
                    $question = new Question($question_id, true);
                    $this->survey_questions[] = $question;
                }
            }
        }
        return $this->survey_questions;
    }

    /** What the buyer entered for a question: text, or a list of ticked boxes. */
    private static function answer(array $data, Question $question) {
        // A QuestionRequirement on the same product may already keep it.
        return QuestionRequirement::given_answer($data['question_' . $question->key] ?? '') ?? '';
    }

    public function render_fields($formwriter, $product, $existing_data = []) {
        foreach ($this->getSurveyQuestions() as $question) {
            $value = self::answer($existing_data, $question);
            if ($question->get('qst_type') == Question::TYPE_CHECKBOX_LIST && !is_array($value)) {
                $value = explode(',', $value);
            }
            $question->output_question($formwriter, $value === '' ? null : $value);
        }
    }

    public function validate($post_data, $product) {
        $errors = array();
        $questions = $this->getSurveyQuestions();
        foreach ($questions as $question) {
            $answer = self::answer($post_data, $question);

            if ($question->get('qst_type') == Question::TYPE_CONFIRMATION) {
                if (empty($answer)) {
                    $errors[] = 'You must agree to: ' . $question->get('qst_question');
                }
                continue;
            }

            $result = $question->validate_answers($answer);
            if ($result !== 'valid') {
                $errors[] = $result;
            }
        }
        return $errors;
    }

    public function process($post_data, $product, $order_detail, $user) {
        $data_array = array();
        $display_array = array();
        $questions = $this->getSurveyQuestions();

        foreach ($questions as $question) {
            $field_name = 'survey_q_' . $question->key;
            $answer = self::answer($post_data, $question);
            $readable = $question->get_answer_readable($answer, false);
            // The cart line keeps ticked boxes joined, as a survey answer does. A
            // QuestionRequirement's own record of the question stays as it is.
            if (is_array($answer) && !isset($post_data['question_' . $question->key]['answer'])) {
                $data_array['question_' . $question->key] = implode(',', $answer);
            }

            $data_array[$field_name] = array(
                'name' => $field_name,
                'question_id' => $question->key,
                'question' => $question->get('qst_question'),
                'answer' => $readable,
                'survey_id' => $this->config['survey_id'],
            );

            $display_array[$question->get('qst_question')] = $readable;
        }

        return array($data_array, $display_array);
    }

    public function post_purchase($data, $order_item, $user, $order) {
        $questions = $this->getSurveyQuestions();
        $survey_id = $this->config['survey_id'];
        $asked = false;

        foreach ($questions as $question) {
            $field_name = 'survey_q_' . $question->key;
            $asked = $asked || isset($data[$field_name]);
            $answer = trim((string)($data[$field_name]['answer'] ?? ''));
            if ($user && $answer !== '') {
                SurveyAnswer::record($survey_id, $question->key, $user->key, $answer);
            }
        }

        // Mark survey completed on the event registrant if applicable. The
        // evr_survey_completed column and the EventRegistrant class belong to the
        // event_manager plugin, so this only runs when that plugin is active —
        // which is exactly when a product carries an event survey requirement.
        if ($asked && !empty($this->config['event_id']) && $user
            && class_exists('PluginHelper') && PluginHelper::isPluginActive('event_manager')) {
            $registrant = EventRegistrant::check_if_registrant_exists($user->key, $this->config['event_id']);
            if ($registrant) {
                $registrant->set('evr_survey_completed', true);
                $registrant->save();
            }
        }
    }
}

// Register with the requirement system
AbstractProductRequirement::register('SurveyRequirement', __FILE__);
