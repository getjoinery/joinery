<?php
function events_logic(array $input): LogicResult{
require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
	require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_types_class.php'));

	$session = SessionControl::get_instance();
	$page_vars['session'] = $session;

	$numperpage = 30;
	$swaoffset = 0;
	$swasort = 'start_time';
	$swasdirection = 'ASC';
	$searchterm = $input['searchterm'] ?? '';
	$user_id = $input['u'] ?? null;
	
	$searches = array();
	$searches['deleted'] = FALSE;
	$searches['visibility'] = 1;
	$swasdirection = 'DESC';	
	
	$settings = Globalvars::get_instance();
	if($settings->get_setting('events_label')){
		$page_vars['events_label'] = $settings->get_setting('events_label');
	}
	else{
		$page_vars['events_label'] = 'Events';
	}
	
	//GET ALL OF THE TYPES
	$event_types = new MultiEventType();
	$event_types->load();
	$type_names = array();
	foreach ($event_types as $event_type){
		$type_names[$event_type->key] = $event_type->get('ety_name');
	}

	//SEE IF WE ARE ON A TAB
	if(!isset($input['type']) || $input['type'] == 'future'){
		//ASSUME WE'RE JUST LISTING FUTURE EVENTS
		$searches['past'] = FALSE;
		$searches['status'] = Event::STATUS_ACTIVE;
	}	
	else if($input['type'] == 'past'){
		$searches['past'] = TRUE;		
	}
	else{
		$searches['past'] = FALSE;
		$searches['status'] = Event::STATUS_ACTIVE;
		if($input['type']){
			// A value that names no type finds no events; 0 is no type's id.
			$is_type = is_scalar($input['type']) && isset($type_names[$input['type']]);
			$searches['type'] = $is_type ? (int)$input['type'] : 0;
		}
		
	}

	// Expand recurring events on every tab of coming events; plain query for past
	$use_recurring = (($input['type'] ?? '') != 'past');
	if ($use_recurring) {
		$all_events = MultiEvent::getWithRepeatingEvents($searches, null, $numperpage);
	} else {
		$searches['exclude_recurring_parents'] = true;
		$events = new MultiEvent(
			$searches,
			array($swasort=>$swasdirection),
			$numperpage,
			$swaoffset,
			'AND');
		$events->load();
		$all_events = iterator_to_array($events);
	}

	$page_vars['events'] = $all_events;
	$numeventsrecords = count($all_events);
	$page_vars['numeventsrecords'] = $numeventsrecords;	
	
	
	//BUILD THE TAB MENU
	$tab_menus = array ('future' => 'Future '.$page_vars['events_label']);
	foreach ($type_names as $type_id => $type_name){
		$tab_menus[$type_id] = $type_name;
	}
	$tab_menus['past'] = 'Past '.$page_vars['events_label'];

	$page_vars['tab_menus'] = $tab_menus;
	// The page's own links, built here so a theme's copy of the view names
	// no plugin address: tab id => address, and the calendar feed.
	$page_vars['tab_urls'] = array();
	foreach (array_keys($tab_menus) as $tab_id) {
		$page_vars['tab_urls'][$tab_id] = PluginHelper::url('event_manager', 'events', 'events', array('type' => $tab_id));
	}
	$page_vars['calendar_url'] = PluginHelper::url('event_manager', 'events', 'calendar');
	return LogicResult::render($page_vars);
}
?>
