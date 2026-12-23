<?php
require_once(__DIR__ . '/../../includes/PathHelper.php');

function admin_analytics_users_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	$session = SessionControl::get_instance();

	$range = AnalyticsRollup::date_range(
		LibraryFunctions::fetch_variable('startdate', '', 0, ''),
		LibraryFunctions::fetch_variable('enddate', '', 0, ''),
		'-1 years'
	);
	$mintotal = (int)LibraryFunctions::fetch_variable('mintotal', 2, 0, '');
	$usrdisabled = LibraryFunctions::fetch_variable("usr_is_disabled", 0, 0, '');

	//Get Data
	$sql_domains = "select substring(usr_email from '.*@(.*)') as edomain, count(*) as edomaincount from usr_users where usr_signup_date >= :startdate and usr_signup_date <= :enddate";
	if ($usrdisabled)
	{
		$sql_domains .= " and usr_is_disabled IS FALSE";
	}
	$sql_domains .= " group by edomain order by edomaincount DESC";

	$dbhelper = DbConnector::get_instance();
	$dblink = $dbhelper->get_db_link();

	try{
		$q = $dblink->prepare($sql_domains);
		$q->bindValue(':startdate', $range['from'], PDO::PARAM_STR);
		$q->bindValue(':enddate', $range['to'], PDO::PARAM_STR);
		$success = $q->execute();
		$q->setFetchMode(PDO::FETCH_OBJ);
	}
	catch(PDOException $e){
		return LogicResult::error('A database error occurred while loading domain data.');
	}

	$domains = $q->fetchAll();

	$domaincounts = array();
	foreach ($domains as $domain)
	{
		$domaincounts[$domain->edomain] = array('total' => $domain->edomaincount, 'vtotal' => 0);
	}

	$sql_verifieds = "select substring(usr_email from '.*@(.*)') as edomain, count(*) as edomaincount from usr_users where usr_signup_date >= :startdate and usr_signup_date <= :enddate and usr_email_is_verified is TRUE";
	if ($usrdisabled)
	{
		$sql_verifieds .= " and usr_is_disabled IS FALSE";
	}
	$sql_verifieds .= " group by edomain order by edomaincount DESC";

	try{
		$q = $dblink->prepare($sql_verifieds);
		$q->bindValue(':startdate', $range['from'], PDO::PARAM_STR);
		$q->bindValue(':enddate', $range['to'], PDO::PARAM_STR);
		$success = $q->execute();
		$q->setFetchMode(PDO::FETCH_OBJ);
	}
	catch(PDOException $e){
		return LogicResult::error('A database error occurred while loading verification data.');
	}

	$verifieds = $q->fetchAll();

	foreach ($verifieds as $verified)
	{
		$domaincounts[$verified->edomain]['vtotal'] = $verified->edomaincount;
	}
	// End Get Data

	// Return data for view
	$result = new LogicResult();
	$result->data = array(
		'startdate' => $range['start'],
		'enddate' => $range['end'],
		'mintotal' => $mintotal,
		'usrdisabled' => $usrdisabled,
		'domaincounts' => $domaincounts,
		'sql_domains' => $sql_domains,
		'sql_verifieds' => $sql_verifieds,
	);

	return $result;
}
?>
