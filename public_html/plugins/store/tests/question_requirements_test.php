<?php
/** @joinery-test
 * name: question_requirements
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Questions asked on a product page: one attached to the product
 * (QuestionRequirement) and a survey's (SurveyRequirement).
 *
 * The fields are the ones Question::output_question() draws, so the test
 * draws the form and posts the names it finds there: a requirement that reads
 * another name refuses every buyer, or keeps nothing of what they typed.
 *
 * Run: php tests/run.php db --filter=question_requirements
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!class_exists('Product')) {
	harness_skip('the store plugin is not active here', 'Product does not resolve');
	harness_finish();
	exit;
}
require_once(PathHelper::getIncludePath('plugins/store/includes/requirements/AbstractProductRequirement.php'));

$warnings = array();
set_error_handler(function ($no, $said) use (&$warnings) { $warnings[] = $said; return true; }, E_WARNING | E_DEPRECATED | E_NOTICE);

function qr_question(string $text, $type, array $columns = array(), array $options = array()): Question {
	$q = new Question(NULL);
	foreach (array('qst_question' => $text, 'qst_type' => $type) + $columns as $column => $value) {
		$q->set($column, $value);
	}
	$q->save();
	harness_register_row('qst_questions', 'qst_question_id', $q->key);
	foreach ($options as $value => $label) {
		$o = new QuestionOption(NULL);
		$o->set('qop_qst_question_id', $q->key);
		$o->set('qop_question_option_label', $label);
		$o->set('qop_question_option_value', $value);
		$o->save();
		harness_register_row('qop_question_options', 'qop_question_option_id', $o->key);
	}
	return new Question($q->key, TRUE);
}
function qr_draw($requirement, array $data): string {
	ob_start();
	$requirement->render_fields(new FormWriterV2HTML5('product_form'), new Product(NULL), $data);
	return (string)ob_get_clean();
}

$product = new Product(NULL);
$text = qr_question('Your shirt size?', Question::TYPE_SHORT_TEXT, array('qst_is_required' => true));
$age = qr_question('Your age?', Question::TYPE_SHORT_TEXT, array('qst_validate' => serialize(array('integer' => 1, 'min_value' => 1))));
$ticks = qr_question('Which days?', Question::TYPE_CHECKBOX_LIST, array(), array('fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'));

section('A question attached to a product');
$one = AbstractProductRequirement::createInstance('QuestionRequirement', array('question_id' => $age->key));
check($one->validate(array('question_' . $age->key => ''), $product) === array(), 'an optional number may be left blank', json_encode($one->validate(array('question_' . $age->key => ''), $product)));
check(count($one->validate(array('question_' . $age->key => 'old'), $product)) === 1, 'words in it are refused');
$list = AbstractProductRequirement::createInstance('QuestionRequirement', array('question_id' => $ticks->key));
$posted = array('question_' . $ticks->key => array('fri', 'sun'));
check($list->validate($posted, $product) === array(), 'ticked boxes are accepted');
list($kept) = $list->process($posted, $product, null, null);
check($kept['question_' . $ticks->key]['answer'] === 'Friday(fri), Sunday(sun)', 'and kept by their labels', json_encode($kept));
check(preg_match_all('~<input[^>]*checked~', qr_draw($list, $posted)) === 2, 'a refused form shows them still ticked');

section('The survey of an event or product');
$survey = new Survey(NULL);
$survey->set('svy_name', harness_fixture_name('product survey'));
$survey->save();
harness_register_row('svy_surveys', 'svy_survey_id', $survey->key);
foreach (array($text, $age, $ticks) as $i => $question) {
	$link = new SurveyQuestion(NULL);
	$link->set('srq_svy_survey_id', $survey->key);
	$link->set('srq_qst_question_id', $question->key);
	$link->set('srq_order', $i + 1);
	$link->save();
	harness_register_row('srq_survey_questions', 'srq_survey_question_id', $link->key);
}
$asked = new SurveyRequirement(array('survey_id' => $survey->key));
preg_match_all('~name="([^"]*?\d+)(\[\])?"~', qr_draw($asked, array()), $names);
$names = array_values(array_unique($names[1]));
check(count($names) === 3, 'the form draws the three questions', json_encode($names));
$post = array_combine($names, array('Large', '', array('fri', 'sun')));
check($asked->validate($post, $product) === array(), 'a buyer who answers the fields drawn is let through', json_encode($asked->validate($post, $product)));
check(count($asked->validate(array($names[0] => '') + $post, $product)) === 1, 'one who leaves the required question blank is not');
list($kept, $shown) = $asked->process($post, $product, null, null);
$line = array_merge($post, $kept);
check(($line['survey_q_' . $text->key]['answer'] ?? '') === 'Large' && ($line['survey_q_' . $ticks->key]['answer'] ?? '') === 'Friday(fri), Sunday(sun)',
	'the answers are kept on the line under survey_q_N', json_encode($kept));
check($shown['Your shirt size?'] === 'Large', 'and shown to the buyer');
check(!array_filter($line, function ($value) { return is_array($value) && !isset($value['question']); }), 'nothing on the line is a bare list, which the order could not store', json_encode($line));
$html = qr_draw($asked, $line);
check(strpos($html, 'value="Large"') !== false && preg_match_all('~<input[^>]*checked~', $html) === 2, 'editing the cart line shows them again');
$html = qr_draw($asked, $post);
check(strpos($html, 'value="Large"') !== false && preg_match_all('~<input[^>]*checked~', $html) === 2, 'so does a refused form');

section('After the purchase');
$buyer = make_user('qr_buyer');
SessionControl::get_instance()->set_api_user($buyer->key);
$answers = function () use ($survey, $buyer) {
	$out = array();
	foreach (new MultiSurveyAnswer(array('survey_id' => $survey->key, 'user_id' => $buyer->key)) as $answer) {
		$out[(int)$answer->get('sva_qst_question_id')] = $answer->get('sva_answer');
	}
	ksort($out);
	return $out;
};
$asked->post_purchase($line, null, $buyer, null);
check($answers() === array((int)$text->key => 'Large', (int)$ticks->key => 'Friday(fri), Sunday(sun)'), 'the answers given are survey answers, a blank one is not', json_encode($answers()));
$again = array_combine($names, array('Small', '41', ''));
list($kept) = $asked->process($again, $product, null, null);
$refused = '';
try { $asked->post_purchase(array_merge($again, $kept), null, $buyer, null); } catch (Exception $e) { $refused = $e->getMessage(); }
check($refused === '' && $answers() === array((int)$text->key => 'Small', (int)$age->key => '41', (int)$ticks->key => 'Friday(fri), Sunday(sun)'),
	'buying again changes them', $refused . json_encode($answers()));

check($warnings === array(), 'no PHP warning on the way', implode('; ', array_unique($warnings)));
harness_finish();
