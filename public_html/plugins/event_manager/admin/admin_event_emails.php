<?php
/** @joinery-admin class=personal */

	require_once(PathHelper::getIncludePath('includes/Activation.php'));

	require_once(PathHelper::getIncludePath('includes/AdminPage.php'));

	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/waiting_lists_class.php'));

	$session = SessionControl::get_instance();
	$session->set_return();

	$event = new Event($_REQUEST['evt_event_id'] ?? null, TRUE);
	$event->assert_found();

	//REGISTRANTS

	$rsearch_criteria = array();
	$rsearch_criteria['event_id'] = $event->key;

	$event_registrants = new MultiEventRegistrant(
		$rsearch_criteria,
		);
	$numregistrants = $event_registrants->count_all();
	$event_registrants->load();

	//WAITING LIST

	$wsearch_criteria = array();
	$wsearch_criteria['event_id'] = $event->key;
	$waiting_lists = new MultiWaitingList(
		$wsearch_criteria,);
	$numwaitinglist = $waiting_lists->count_all();
	$waiting_lists->load();

	$page = new AdminPage();
	$page->admin_header(
	array(
		'menu-id'=> 'events',
		'page_title' => 'Event',
		'readable_title' => 'Event',
		'breadcrumbs' => array(
			'Events'=>'/plugins/event_manager/admin/admin_events',
			$event->get('evt_name') => '/plugins/event_manager/admin/admin_event?evt_event_id='.$event->key,
			'Registrants'=>'',
		),
		'session' => $session,
	)
	);

	$settings = Globalvars::get_instance();
	$webDir = $settings->get_setting('webDir');

		$options['title'] = $event->get('evt_name');
		$options['altlinks'] = array();

	$pageoptions['title'] = "Emails of all registrants";
	$page->begin_box($pageoptions);
	$registrant_emails = '';
	foreach($event_registrants as $event_registrant){

		$registrant = new User($event_registrant->get('evr_usr_user_id'), TRUE);

		$registrant_emails .= htmlspecialchars((string)$registrant->display_name(), ENT_QUOTES, 'UTF-8') . ' &lt;'.htmlspecialchars($registrant->login_label()). '&gt;, ';
	}
	echo '<p>'.$registrant_emails. '</p>';
	$page->end_box();

	$pageoptions['title'] = "Emails of waiting list";
	$registrant_emails = '';
	foreach($waiting_lists as $waiting_list){

		$registrant = new User($waiting_list->get('ewl_usr_user_id'), TRUE);

		$registrant_emails .= htmlspecialchars((string)$registrant->display_name(), ENT_QUOTES, 'UTF-8') . ' &lt;'.htmlspecialchars($registrant->login_label()). '&gt;, ';
	}
	$page->begin_box($pageoptions);
	echo '<p>'.$registrant_emails. '</p>';
	$page->end_box();

	$page->admin_footer();

?>
