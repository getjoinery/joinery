<?php

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_session_files_class.php'));
require_once(PathHelper::getIncludePath('data/session_analytics_class.php'));

require_once(PathHelper::getIncludePath('includes/calendar-links/Exceptions/InvalidLink.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Link.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generator.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Google.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Ics.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Yahoo.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/WebOutlook.php'));
use Spatie\CalendarLinks\Link;

class EventSessionsException extends SystemBaseException {}
class DisplayableEventSessionsException extends EventSessionsException implements DisplayableErrorMessage {}
class DisplayablePermanentEventSessionsException extends EventSessionsException implements DisplayablePermanentErrorMessage {}

/*
class EventSessionsUnviewableDisplayException extends EventSessionsException implements CustomErrorPage {
	function __construct($title, $error_message) {
		$this->title = $title;
		$this->error_message = $error_message;
		parent::__construct($error_message);
	}

	function display_error_page() {
		PublicPage::OutputGenericPublicPage(
			$this->title,
			$this->title,
			$this->error_message,
			array(
				'noindex' => TRUE
			));
	}
}
*/

class EventSession extends SystemBase {
	protected static $model_class = 'EventSessions';

	public static $prefix = 'evs';
	public static $tablename = 'evs_event_sessions';
	public static $access_class = 'content';
	public static $pkey_column = 'evs_event_session_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;

	public static $public_area_settings = array('events_active');

	/** The fields fields_held_from() may hold (PublicRows). */
	public static $held_fields = array('evs_links', 'evs_vid_video_id', 'evs_content');

	/** A session shows where its event does (PublicRows). */
	public function is_public_row(): bool {
		if ($this->get('evs_delete_time')) {
			return false;
		}
		$event = $this->event_of();
		return $event !== null && $event->is_public_row();
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('deleted' => FALSE, 'event_is_shown' => TRUE);
	}

	/**
	 * The event page shows a visitor a session's title, times and text with
	 * its links taken out; the links and the video are for registrants
	 * (Event::materials_open_to()).
	 */
	public function fields_held_from($session): array {
		$event = $this->event_of();
		if ($event !== null && $event->materials_open_to($session)) {
			return array();
		}
		return array(
			'evs_links' => null,
			'evs_vid_video_id' => null,
			'evs_content' => preg_replace('#<a.*?>(.*?)</a>#is', '\\1', (string)$this->get('evs_content')),
		);
	}

	/** The session's event, loaded once for this row; null when it is gone. */
	private function event_of(): ?Event {
		if ($this->event_of_row === false) {
			$id = (int)$this->get('evs_evt_event_id');
			try {
				$this->event_of_row = $id ? new Event($id, TRUE) : null;
			} catch (Exception $e) {
				$this->event_of_row = null;
			}
		}
		return $this->event_of_row;
	}

	/** @var Event|null|false false until asked */
	private $event_of_row = false;
	// Derived keys export_as_array() injects that may leave over the API (fail-closed allowlist).
	public static $api_derived_fields = array('key');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Sessions within an event (e.g. day 1, day 2 of a multi-day workshop). Each session has its own start/end time, content, and tier gating.';
	public static $ai_excluded_fields = [];

	protected static $foreign_key_actions = [
		'evs_vid_video_id' => ['action' => 'prevent', 'message' => 'Cannot delete video - event sessions exist'],
		'evs_evt_event_id' => ['action' => 'permanent_delete']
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
	    'evs_event_session_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'evs_evt_event_id' => array('type'=>'int4', 'required'=>true),
	    'evs_title' => array('type'=>'varchar(255)'),
	    'evs_content' => array('type'=>'text'),
	    'evs_start_time' => array('type'=>'timestamp(6)'),
	    'evs_start_time_local' => array('type'=>'timestamp(6)'),
	    'evs_end_time' => array('type'=>'timestamp(6)'),
	    'evs_end_time_local' => array('type'=>'timestamp(6)'),
	    'evs_links' => array('type'=>'text'),
	    'evs_picture_link' => array('type'=>'varchar(255)'),
	    'evs_is_public' => array('type'=>'bool', 'default'=>false),
	    'evs_order' => array('type'=>'int2'),
	    'evs_vid_video_id' => array('type'=>'int4'),
	    'evs_session_number' => array('type'=>'int2'),
	    'evs_delete_time' => array('type'=>'timestamp(6)'),
	    'evs_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'evs_tzdata_version' => array('type'=>'varchar(10)', 'is_nullable'=>true),
	);

public static function GetBySessionNumber($event_id, $session_number){
		$results = new MultiEventSession(array('event_id' => $event_id, 'session_number' => $session_number));
		$results->load();

		if(count($results)){	
			return $results->get(0);	
		}
		else{
			return false;
		}		
	}

	function get_start_time($tz='event', $format='M j, Y g:i a T') {
		$event = new Event($this->get('evs_evt_event_id'), TRUE);
		if($tz == 'event' || !$tz){
			
			return LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), $format);
		}
		else{
			return LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $tz, $format);
		}
	}

	function get_end_time($tz='event', $format='M j, Y g:i a T') {
		$event = new Event($this->get('evs_evt_event_id'), TRUE);
		// A session with no end time set ends when it starts.
		$end_local = $this->get('evs_end_time_local') ?: $this->get('evs_start_time_local');
		if($tz == 'event' || !$tz){
			return LibraryFunctions::convert_time($end_local, $event->get('evt_timezone'), $event->get('evt_timezone'), $format);
		}
		else{
			return LibraryFunctions::convert_time($end_local, $event->get('evt_timezone'), $tz, $format);
		}
	}

	function get_time_string($tz='event', $dayformat = 'M j,', $timeformat = 'g:i a'){
		$event = new Event($this->get('evs_evt_event_id'), TRUE);
		if($tz == 'event' || !$tz){
			$start_day =  LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), $dayformat);
			$start_time =  LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), $timeformat);
			if($this->get('evs_end_time')){
				$end_day =  LibraryFunctions::convert_time($this->get('evs_end_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), $dayformat);
				$end_time =  LibraryFunctions::convert_time($this->get('evs_end_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), $timeformat);
			}
			$timezone = LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $event->get('evt_timezone'), 'T');
		}
		else{
			$start_day =  LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $tz, $dayformat);
			$start_time =  LibraryFunctions::convert_time($this->get('evs_start_time_local'), $event->get('evt_timezone'), $tz, $timeformat);
			if($this->get('evs_end_time')){
				$end_day =  LibraryFunctions::convert_time($this->get('evs_end_time_local'), $event->get('evt_timezone'), $tz, $dayformat);
				$end_time =  LibraryFunctions::convert_time($this->get('evs_end_time_local'), $event->get('evt_timezone'), $tz, $timeformat);
			}
			$timezone = LibraryFunctions::convert_time($this->get('evs_end_time_local'), $event->get('evt_timezone'), $tz, 'T');
		}
		
		if(!$this->get('evs_end_time')){
			return $start_day . ' ' . $start_time . ' ' . $timezone;
		}
		else if($start_day == $end_day){
			return $start_day . ' ' . $start_time . ' - ' . $end_time . ' ' . $timezone;
		}
		else{
			return $start_day . ' ' . $start_time . ' - ' . $end_day . ' ' . $end_time . ' ' . $timezone;
		}
		
	}
	
	function get_add_to_calendar_links(){
		$session = SessionControl::get_instance();
		$calendar_links = array();

		//CALENDAR LINKS
		//FROM https://github.com/spatie/calendar-links	
		if($this->get('evs_start_time')){
			$start_time_obj = new DateTime($this->get_start_time($session->get_timezone()), new DateTimeZone($session->get_timezone()));
			$end_time_obj = new DateTime($this->get_end_time($session->get_timezone()), new DateTimeZone($session->get_timezone()));
			// A session that ends before it starts has no time range a
			// calendar can hold: it offers no links.
			if ($end_time_obj < $start_time_obj) {
				return $calendar_links;
			}
			$settings = Globalvars::get_instance();
			$cal_link = (string)PluginHelper::url('event_manager', 'my_events', 'sessions', array('evt_event_id' => $this->get('evs_evt_event_id')), true);
			$link = Link::create($this->get('evs_title'), $start_time_obj, $end_time_obj)
				->description($this->get('evs_title'))
				->address($cal_link);
				//->address('Kruikstraat 22, 2018 Antwerpen');
			$calendar_links['google'] =  $link->google();
			$calendar_links['yahoo'] = $link->yahoo();
			$calendar_links['outlook'] = $link->webOutlook();
			$calendar_links['ics'] = $link->ics();	
		}	
		
		return $calendar_links;
	}
	


	/** A session has no page of its own: it stands on its event's. */
	public function kept_page_roots(): array {
		return self::area_roots('event_manager', 'events');
	}

	function prepare() {
		// Both local times are in the parent event's timezone, so they compare directly.
		$start = (string)$this->get('evs_start_time_local');
		$end = (string)$this->get('evs_end_time_local');
		if ($start !== '' && $end !== '' && strtotime($end) < strtotime($start)) {
			throw new SystemDisplayableErrorNoLog('The session ends before it starts. Set the end time after the start time.');
		}
	}

	function save($debug=false) {
		// Derive UTC from local + the parent event's timezone (local is source of
		// truth). Each runs on a new row or when this save sets its own local time
		// or the event: an update writes only the columns it set, so a UTC derived
		// from an unchanged, possibly stale, local copy would disagree with the
		// local time stored. Direct UTC writes are not disturbed either.
		$changed = $this->changed_columns();
		$derive_start = !$this->key || array_intersect(array('evs_start_time_local', 'evs_evt_event_id'), $changed);
		$derive_end = !$this->key || array_intersect(array('evs_end_time_local', 'evs_evt_event_id'), $changed);
		if (($derive_start || $derive_end) && $this->get('evs_evt_event_id')) {
			require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
			$event = new Event($this->get('evs_evt_event_id'), TRUE);
			$tz = $event->get('evt_timezone');
			if ($tz) {
				if ($derive_start && $this->get('evs_start_time_local')) {
					$this->set('evs_start_time', LibraryFunctions::convert_time(
						$this->get('evs_start_time_local'), $tz, 'UTC', 'Y-m-d H:i:s'
					));
				}
				if ($derive_end && $this->get('evs_end_time_local')) {
					$this->set('evs_end_time', LibraryFunctions::convert_time(
						$this->get('evs_end_time_local'), $tz, 'UTC', 'Y-m-d H:i:s'
					));
				}
			}
		}
		$this->set('evs_tzdata_version', '2026a');
		parent::save($debug);
	}

	function record_analytic($user_id, $type=1){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// Analytics rows carry the generic entity pair: entity_type 'event_session'
		// and the session id. The event is recoverable by joining evs_event_sessions.
		$q = $dblink->prepare('INSERT INTO sev_session_analytics (sev_entity_type, sev_entity_id, sev_type, sev_usr_user_id, sev_time) VALUES (?, ?, ?, ?, ?)');
		$q->bindValue(1, 'event_session', PDO::PARAM_STR);
		$q->bindValue(2, $this->key, PDO::PARAM_INT);
		$q->bindValue(3, $type, PDO::PARAM_INT);
		$q->bindValue(4, $user_id, PDO::PARAM_INT);
		$q->bindValue(5, 'now()', PDO::PARAM_STR);
		// A visit counted as the page is shown: the platform's bookkeeping of a
		// view, not anything the viewer asked to change, so it is declared as
		// the server's own write and not refused or logged as a GET write.
		SystemBase::server_initiated_write(function () use ($q) { $q->execute(); });

		return true;
	}

	function get_last_visited_session_id_for_user($user_id){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// Recover "last visited session for this event" by joining the generic
		// analytics rows (entity_type='event_session') back to their sessions.
		$q = $dblink->prepare('SELECT sev.sev_entity_id FROM sev_session_analytics sev
			JOIN evs_event_sessions evs ON evs.evs_event_session_id = sev.sev_entity_id
			WHERE sev.sev_usr_user_id=? AND sev.sev_entity_type=\'event_session\' AND evs.evs_evt_event_id=?
			ORDER BY sev.sev_entity_id DESC');
		$q->bindValue(1, $user_id, PDO::PARAM_INT);
		$q->bindValue(2, $this->get('evs_evt_event_id'), PDO::PARAM_INT);
		$q->execute();
		$q->setFetchMode(PDO::FETCH_OBJ);

		$results = $q->fetch();

		return $results ? $results->sev_entity_id : null;
	}

	function get_last_visited_time_for_user($user_id){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$q = $dblink->prepare('SELECT sev_time FROM sev_session_analytics WHERE sev_usr_user_id=? AND sev_entity_type=\'event_session\' AND sev_entity_id=? ORDER BY sev_time DESC');
		$q->bindValue(1, $user_id, PDO::PARAM_INT);
		$q->bindValue(2, $this->key, PDO::PARAM_INT);

		$q->execute();
		$q->setFetchMode(PDO::FETCH_OBJ);

		$results = $q->fetch();

		if($results){
			return $results->sev_time;
		}
		else{
			return false;
		}
	}

	function get_number_visits_for_user($user_id){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$q = $dblink->prepare('SELECT count(*) as totalcount FROM sev_session_analytics WHERE sev_usr_user_id=? AND sev_entity_type=\'event_session\' AND sev_entity_id=?');
		$q->bindValue(1, $user_id, PDO::PARAM_INT);
		$q->bindValue(2, $this->key, PDO::PARAM_INT);

		$q->execute();
		$q->setFetchMode(PDO::FETCH_OBJ);
		
		$results = $q->fetch();

		return $results->totalcount;

	}	

	function add_file($fil_file_id){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		
		$q = $dblink->prepare('SELECT esf_fil_file_id FROM esf_event_session_files WHERE esf_evs_event_session_id=? AND esf_fil_file_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		$q->bindValue(2, $fil_file_id, PDO::PARAM_INT);
		$q->execute();
		
		$results = $q->fetchAll();
		
		if($results){
			//DON'T DO IT TWICE
			return false;
		}
		else{
			$q = $dblink->prepare('INSERT INTO esf_event_session_files (esf_evs_event_session_id, esf_fil_file_id) VALUES (?, ?)');
			$q->bindValue(1, $this->key, PDO::PARAM_INT);
			$q->bindValue(2, $fil_file_id, PDO::PARAM_INT);
			$q->execute();			
		}
		return true;
	}

	function remove_all_files(){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		
		$q = $dblink->prepare('DELETE FROM esf_event_session_files WHERE esf_evs_event_session_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		$success = $q->execute();
		
		return $success;
	}
	
	function remove_file($fil_file_id){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		
		$q = $dblink->prepare('DELETE FROM esf_event_session_files WHERE esf_evs_event_session_id=? AND esf_fil_file_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		$q->bindValue(2, $fil_file_id, PDO::PARAM_INT);
		$success = $q->execute();
		
		return $success;
	}	
	
	function get_files(){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$q = $dblink->prepare('SELECT count(1) FROM esf_event_session_files WHERE esf_evs_event_session_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		$q->execute();	
		$counter = $q->fetch();
		if($counter['count'] == 0){
			// Every caller iterates the result: no files is an empty collection.
			return new MultiFile(array('file_ids' => array()));
		}
		
		$q = $dblink->prepare('SELECT esf_fil_file_id FROM esf_event_session_files WHERE esf_evs_event_session_id=?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		$q->execute();
		
		$results = $q->fetchAll();

		$multilist = new MultiFile(NULL); // hand-built: a session with no files lists none, never every file
		foreach ($results as $result){
			$multilist_item = new File($result['esf_fil_file_id'], TRUE);	
			$multilist->add($multilist_item);
		}
		
		return $multilist;

		/*
		$file_list = array();
		foreach($results as $result) {
			$file_list[] = $result['esf_fil_file_id'];
		}
		return $file_list;
		*/
	}		

	function export_as_array($session=NULL) { 
		$output_array = parent::export_as_array();
		//$output_array['travel_text'] = $this->get_travel_text();
		return $output_array;
	}

}

class MultiEventSession extends SystemMultiBase {
	protected static $model_class = 'EventSession';

	function get_sessions_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $session) {
			$event = new Event($session->get('evs_evt_event_id'), TRUE);
			$option_display = $event->get('evt_name').' - '.$session->get('evs_title');
			$items[$session->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        if (isset($this->options['event_id'])) {
            $filters['evs_evt_event_id'] = [$this->options['event_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['session_number'])) {
            $filters['evs_session_number'] = [$this->options['session_number'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['title_like'])) {
            $filters['evs_title'] = SqlCondition::bind('ILIKE ?', '%' . (string)$this->options['title_like'] . '%');
        }
        
        
        if (isset($this->options['future'])) {
            $filters['evs_end_time'] = SqlCondition::bind('> ?', (string)$this->options['future']);
        }
        
        if (isset($this->options['future_or_none'])) {
            $filters['(evs_end_time'] = '> now() OR evs_start_time IS NULL)';
        }
        
        if (isset($this->options['past'])) {
            $filters['evs_end_time'] = SqlCondition::bind('< ?', (string)$this->options['past']);
        }
        
        if (isset($this->options['past_or_none'])) {
            $filters['(evs_end_time'] = '< now() OR evs_start_time IS NULL)';
        }
        
        // Sessions of events a visitor may open (Event::is_public_row()).
        if (!empty($this->options['event_is_shown'])) {
            $filters['(evs_evt_event_id'] = 'IN (SELECT evt_event_id FROM evt_events WHERE evt_visibility <> 0 AND evt_delete_time IS NULL))';
        }

        if (isset($this->options['public'])) {
            $filters['evs_is_public'] = $this->options['public'] ? "= TRUE" : "= FALSE";
        }
        
        return $this->_get_resultsv2('evs_event_sessions', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
