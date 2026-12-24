<?php
function event_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_sessions_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/waiting_lists_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));

	$session = SessionControl::get_instance();
	$page_vars = [];
	$page_vars['session'] = $session;
	$page_vars['is_virtual'] = false;

	$event = null;
	if (!empty($input['slug'])) {
		$event = Event::get_by_link($input['slug']);
	} elseif (!empty($input['evt_event_id'])) {
		$event = new Event($input['evt_event_id'], TRUE);
	}
	if (!$event || !$event->key) {
		return LogicResult::not_found();
	}

	$instance_date = $input['date'] ?? $input['instance_date'] ?? null;

	// Handle recurring event instance resolution
	if ($instance_date && !strtotime($instance_date)) {
		return LogicResult::not_found();
	}

	if ($instance_date && $event->is_recurring_parent()) {
		// Shared with the ICS route so a date resolves the same way in both.
		$resolved = $event->resolve_instance_for_date($instance_date);
		if ($resolved instanceof Event) {
			// A materialized instance is a real event; handle it as one.
			$event = $resolved;
		} else if ($resolved) {
			// Virtual instance — display only, registration not yet open. A
			// date of an event the visitor may not open is not there either.
			if (!PublicRows::mayView($event, $session)) {
				return LogicResult::not_found();
			}
			$virtual = $resolved;
			$page_vars['event'] = $virtual;
			// A date with no record of its own is kept for the series' tier.
			$page_vars['tier_access'] = $event->authenticate_tier($session);
			$page_vars['is_virtual'] = true;
			$page_vars['registration_message'] = 'Registration is not yet open for this date.';
			$page_vars['view_course_link'] = '';
			$page_vars['register_link'] = '';
			$page_vars['waiting_list_link'] = '';
			$page_vars['if_registered_message'] = '';
			$page_vars['is_registered'] = 0;
			$page_vars['register_urls'] = array();
			$page_vars['show_sessions_block'] = false;
			$page_vars['location_string'] = $virtual->evt_location;

			if ($virtual->evt_loc_location_id) {
				$location = new Location($virtual->evt_loc_location_id, true);
				$page_vars['location_object'] = $location;
				if ($location->get('loc_fil_file_id')) {
					$file = new File($location->get('loc_fil_file_id'), true);
					$page_vars['location_picture'] = $file->get_url('content','full');
				}
			} else {
				$page_vars['location_object'] = null;
				$page_vars['location_picture'] = null;
			}

			return LogicResult::render($page_vars);
		} else {
			// Date doesn't match pattern — 404
			return LogicResult::not_found();
		}
	} else if ($instance_date && !$event->is_recurring_parent()) {
		// Slug belongs to a non-recurring event but date was provided — 404
		return LogicResult::not_found();
	} else if (!$instance_date && $event->is_recurring_parent()) {
		// Bare parent URL — redirect to next upcoming instance
		$next_dates = $event->compute_occurrence_dates($event->local_today(), 1);
		if (!empty($next_dates)) {
			return LogicResult::redirect(Event::page_url($event, $next_dates[0]));
		}
		// No upcoming instances — 404
		return LogicResult::not_found();
	}

	$page_vars['event'] = $event;
	if (!PublicRows::mayView($event, $session)) {
		return LogicResult::not_found();
	}
	$page_vars['tier_access'] = $event->authenticate_tier($session);

		
	//FIGURE OUT WHETHER THE USER CAN REGISTER OR NOT, WHAT ARE THE OPTIONS
	$registrants = new MultiEventRegistrant(
		array('event_id'=>$event->key, 'expired' => false)
	);
	$numregistrants = $registrants->count_all();
	
	$registration_message = '';
	$view_course_link = '';
	$register_link = '';
	$waiting_list_link ='';
	$if_registered_message ='';
	$is_registered = 0;
	$register_urls = array();
	$on_waiting_list = WaitingList::CheckIfExists($session->get_user_id(), $event->key);
	if($session->get_user_id()){
		$is_registered = EventRegistrant::check_if_registrant_exists($session->get_user_id(), $event->key);
	}
	
	if($is_registered){
		// With registration closed the store sells nothing here; an outside page decides for itself.
		$register_urls = $event->get('evt_is_accepting_signups') || $event->get('evt_external_register_link')
			? $event->registration_buttons('Make a payment', true) : array();
		$register_urls[] = array('label' => 'View Course', 'link' => $event->sessions_page_url());
	}
	else{
		$registration_buttons = $event->registration_buttons('Register Now');
		if($event->get('evt_status') == Event::STATUS_COMPLETED){
			$registration_message = 'This event is complete.';
		}	
		else if($event->get('evt_status') == Event::STATUS_CANCELED){
			$registration_message = 'This event has been cancelled.';
		}						
		else if($event->get('evt_is_accepting_signups') && $registration_buttons){	
			if($event->get('evt_allow_waiting_list') && ($event->get('evt_max_signups') && $numregistrants >= $event->get('evt_max_signups'))){
				if($session->get_user_id() && $on_waiting_list){
					$registration_message = 'You are on the waiting list.';			
				}
				else{
					$registration_message = 'Registration is full, but you may add yourself to the waiting list.';
					$register_urls[] = array('label' => 'Join Waiting List', 'link' => PluginHelper::url('event_manager', 'events', 'waiting_list', array('event_id' => $event->key)));	
				}
			}
			else if($event->get('evt_max_signups') && $numregistrants >= $event->get('evt_max_signups')){
				$registration_message = 'This event is full.';
			}
			else{
				$register_urls = $registration_buttons;
			}
		}
		else if($event->get('evt_allow_waiting_list')){
				if($session->get_user_id() && $on_waiting_list){
					$registration_message = 'You are on the waiting list.';			
				}
				else{
					$registration_message = 'Registration is not open yet, but you may add yourself to the waiting list.';
					$register_urls[] = array('label' => 'Join Waiting List', 'link' => PluginHelper::url('event_manager', 'events', 'waiting_list', array('event_id' => $event->key)));
				}
		}
		else{
			$registration_message = 'There is no registration for this event at this time.';
		}
	
		if($numregistrants){
			$if_registered_message .= 'If you are registered, you can access the course link, info, videos, and materials <a href="' . htmlspecialchars((string)$event->sessions_page_url(), ENT_QUOTES, 'UTF-8') . '">in the my profile section of the website</a>.';
		}
	}

	// Custom registration message: replaces auto-generated message in "dead end" states
	// (no register/waitlist buttons, not completed/cancelled)
	$custom_reg_msg = $event->get('evt_custom_registration_message');
	if ($custom_reg_msg) {
		$custom_reg_msg = htmlspecialchars($custom_reg_msg);
		if ($registration_message && empty($register_urls) && !$is_registered
			&& $event->get('evt_status') != Event::STATUS_COMPLETED
			&& $event->get('evt_status') != Event::STATUS_CANCELED) {
			// Dead end states: replace the generic message
			$registration_message = $custom_reg_msg;
		} elseif (empty($registration_message) && !$is_registered) {
			// Open + not full: show as supplementary text alongside Register button
			$registration_message = $custom_reg_msg;
		}
	}

	$page_vars['registration_message'] = $registration_message;
	$page_vars['view_course_link'] = $view_course_link;
	$page_vars['register_link'] = $register_link;
	$page_vars['waiting_list_link'] = $waiting_list_link;
	$page_vars['if_registered_message'] = $if_registered_message;
	$page_vars['is_registered'] = $is_registered;
	$page_vars['register_urls'] = $register_urls;

	//CHECK FOR SESSIONS
	// Each branch counts only its own kind; the other counts stay zero.
	$numsessions = 0;
	$future_numsessions = 0;
	$past_numsessions = 0;
	if($event->get('evt_session_display_type')== Event::DISPLAY_SEPARATE){
		$searches = array();
		$searches['event_id'] = $event->key;
		$searches['deleted'] = false;
		$event_sessions = new MultiEventSession($searches,
			array('evs_start_time'=>'ASC', 'evs_session_number'=>'ASC')); 
		$event_sessions->load();	
		$page_vars['event_sessions'] = $event_sessions;
		$numsessions = $event_sessions->count_all();
		$page_vars['numsessions'] = $numsessions;

	}
	else{

		$searches = array();
		$searches['event_id'] = $event->key;
		$searches['deleted'] = false;
		$searches['future_or_none'] = true;
		$future_event_sessions = new MultiEventSession($searches,
			array('evs_start_time'=>'ASC', 'evs_session_number'=>'ASC')); 
		$future_event_sessions->load();	
		$page_vars['future_event_sessions'] = $future_event_sessions;
		$future_numsessions = $future_event_sessions->count_all();
		$page_vars['future_numsessions'] = $future_numsessions;
	
		$searches = array();
		$searches['event_id'] = $event->key;
		$searches['deleted'] = false;
		$searches['past'] = 'now()';
		$past_event_sessions = new MultiEventSession($searches,
			array('evs_start_time'=>'DESC', 'evs_session_number'=>'DESC'));
		$past_numsessions = $past_event_sessions->count_all();
		$page_vars['past_numsessions'] = $past_numsessions;
		$past_event_sessions->load();
		$page_vars['past_event_sessions'] = $past_event_sessions;		
	}
	
	$page_vars['show_sessions_block'] = false;
	if(($event->get('evt_session_display_type') == Event::DISPLAY_SEPARATE && $numsessions > 0) || $future_numsessions || $past_numsessions){
		$page_vars['show_sessions_block'] = true;
	}
	
	$page_vars['location_object'] = null;
	$page_vars['location_picture'] = null;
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
?>
