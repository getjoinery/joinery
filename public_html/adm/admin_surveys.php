<?php
/** @joinery-admin class=content */

require_once(PathHelper::getIncludePath('adm/logic/admin_surveys_logic.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('data/survey_questions_class.php'));

$page_vars = process_logic(admin_surveys_logic(array_merge($_GET, $_POST)));

$session = $page_vars['session'];
$surveys = $page_vars['surveys'];
$numrecords = $page_vars['numrecords'];
$numperpage = $page_vars['numperpage'];

$page = new AdminPage();
$page->admin_header(
array(
	'menu-id'=> 'surveys',
	'page_title' => 'Add User',
	'readable_title' => 'Add User',
	'breadcrumbs' => array(
		'Surveys'=>''
	),
	'session' => $session,
)
);

$headers = array("Survey", "# Questions", "Last Update", "Action");
$altlinks = array();
$altlinks += array('Add Survey'=> '/admin/admin_survey_edit');
$pager = new Pager(array('numrecords'=>$numrecords, 'numperpage'=> $numperpage));
$table_options = array(
	'altlinks' => $altlinks,
	'title' => 'Surveys',
);
$page->tableheader($headers, $table_options, $pager);

foreach ($surveys as $survey){
	// Only counted, so no order.
	$survey_questions = new MultiSurveyQuestion(array('survey_id' => $survey->key));
	$num_questions = $survey_questions->count_all();

	$rowvalues = array();

	array_push($rowvalues, Markup::format("%s <a href='/admin/admin_survey?svy_survey_id=%d'>[edit]</a>", $survey->get('svy_name'), $survey->key));

	array_push($rowvalues, $num_questions." questions ");

	array_push($rowvalues, Markup::format('<a href="/admin/admin_survey_users?svy_survey_id=%d">%d answers</a>', $survey->key, $survey->get_num_users_who_answered()));

	if($survey->get('svy_delete_time')){
		array_push($rowvalues, Markup::of('<b>Deleted</b>'));
	}
	else{
		$delform = Markup::of(AdminPage::action_button('Delete', '/admin/admin_survey', [
			'hidden'  => ['action' => 'removesurvey', 'svy_survey_id' => $survey->key],
			'model'   => $survey,
			'verb'    => 'permanent_delete',
			'confirm' => 'Are you sure you want to delete this survey?',
		]));
		array_push($rowvalues, $delform);
	}

	$page->disprow($rowvalues);
}

$page->endtable($pager);
$page->admin_footer();
?>
