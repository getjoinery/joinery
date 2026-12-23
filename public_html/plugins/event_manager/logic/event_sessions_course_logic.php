<?php

function event_sessions_course_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/Activation.php'));
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));

	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('includes/SessionControl.php'));

	require_once(PathHelper::getIncludePath('data/users_class.php'));
	require_once(PathHelper::getIncludePath('data/videos_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_sessions_class.php'));
	require_once(PathHelper::getIncludePath('data/files_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));

	$settings = Globalvars::get_instance();
	$session = SessionControl::get_instance();
	$page_vars['settings'] = $settings;
	if(!$settings->get_setting('events_active')){
		return LogicResult::error('This feature is turned off');
	}

	//ACCEPT EITHER VARIABLE
	if(!empty($input['evt_event_id'])){
		$event_id = LibraryFunctions::fetch_variable_local($input, 'evt_event_id', 0, 'required', 'Event id is required.', 'safemode', 'int');
	}
	else if (!empty($input['event_id'])){
		$event_id = LibraryFunctions::fetch_variable_local($input, 'event_id', 0, 'required', 'Event id is required.', 'safemode', 'int');
	}
	else{
		return LogicResult::not_found();
	}

	$event = new Event($event_id, TRUE);
	$page_vars['event'] = $event;
	if($event->get('evt_session_display_type') != 2){
		//REDIRECT
		return LogicResult::redirect($event->sessions_page_url());
	}

	if ($event && $session->get_user_id() && $event->can_read($session)) {
		//SHOW IT EVEN IF UNPUBLISHED OR DELETED
	}
	else {
		if($event->get('evt_visibility') == Event::VISIBILITY_PRIVATE || $event->get('evt_delete_time')){
			return LogicResult::not_found();
		}
	}

	$page_vars['session'] = $session;
	$session->check_permission(0);
	$session->set_return();

	$user = new User($session->get_user_id(), TRUE);
	$page_vars['user'] = $user;

	//ALL SESSIONS FOR THIS EVENT
	$searches = array();
	$searches['event_id'] = $event->key;
	$searches['deleted'] = false;
	$event_sessions = new MultiEventSession($searches,
		array('session_number'=>'ASC'));
	$event_sessions->load();
	$page_vars['event_sessions'] = $event_sessions;
	$numsessions = $event_sessions->count_all();
	$page_vars['numsessions'] = $numsessions;

	$event_registrant = EventRegistrant::check_if_registrant_exists($user->key, $event->key);

	// A visitor who may not see the materials gets the reason and nothing
	// else: the page and the API action both return only error_message.
	if(!$event->can_read($session) && !$event_registrant){
		return LogicResult::render(['error_message' => '<p><strong>You are not registered for this event or your registration has expired, so you cannot access the event materials.</strong></p>
		<p><strong><a href="'.$event->get_url().'">Register for the event here</a>.</strong></p>']);
	}
	if(!$event->can_read($session) && $event_registrant->get('evr_expires_time') && $event_registrant->get('evr_expires_time') < date("Y-m-d H:i:s")){
		return LogicResult::render(['error_message' => '		<a class="back-link" href="/profile/profile">Back to My Profile</a>
		<p><strong>Your registration has expired, so you cannot access the event materials.</strong></p>
		<p><strong><a href="'.$event->get_url().'">Register for the event here</a>.</strong></p>']);
	}

	// The session asked for by its number, or the first one.
	$event_session = null;
	foreach($event_sessions as $candidate){
		if(!isset($input['session_number']) || (int)$candidate->get('evs_session_number') === (int)$input['session_number']){
			$event_session = $candidate;
			break;
		}
	}
	if(!$event_session){
		if($numsessions){
			return LogicResult::not_found();
		}
		return LogicResult::render(['error_title' => 'No Sessions Yet',
			'error_message' => '<p><strong>This course has no sessions yet.</strong> They appear here once they are added.</p>
		<p><a href="'.$event->get_url().'">Back to the event</a></p>']);
	}
	$page_vars['session_number'] = $event_session->get('evs_session_number');
	$page_vars['event_session'] = $event_session;
	$event_session->record_analytic($session->get_user_id());

	if($event_session->get('evs_vid_video_id')){
		$page_vars['video'] = new Video($event_session->get('evs_vid_video_id'), TRUE);
	}
	else{
		$page_vars['video'] = new Video(NULL);
	}

	// The page reads all three; a location record, or the event's own text, fills them.
	$page_vars['location_object'] = null;
	$page_vars['location_picture'] = null;
	$page_vars['location_string'] = null;
	if($event->get('evt_loc_location_id')){
		$location = new Location($event->get('evt_loc_location_id'), true);
		$page_vars['location_object'] = $location;
		if($location->get('loc_fil_file_id')){
			$file = new File($location->get('loc_fil_file_id'), true);
			$page_vars['location_picture'] = $file->get_url('content','full');
		}
	}
	else{
		$page_vars['location_string'] = $event->get('evt_location');
	}

	return LogicResult::render($page_vars);
}

function event_sessions_course_logic_descriptor() {
    return [
        'auth' => ['min_user_permission' => 0],
        'requires_session' => true,
        'description' => 'Select course sessions',
        'input' => [
            'evt_event_id' => ['type' => 'int', 'required' => false, 'label' => 'Event ID'],
            'event_id' => ['type' => 'int', 'required' => false, 'label' => 'Event ID (alias)'],
            'session_number' => ['type' => 'int', 'required' => false, 'label' => 'Session number (defaults to the lowest)'],
        ],
    ];
}
?>
