<?php
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_registrants_class.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/data/event_sessions_class.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/content_versions_class.php'));
require_once(PathHelper::getIncludePath('data/groups_class.php'));
require_once(PathHelper::getIncludePath('plugins/event_manager/data/waiting_lists_class.php'));

require_once(PathHelper::getIncludePath('includes/calendar-links/Exceptions/InvalidLink.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Link.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generator.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Google.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Ics.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/Yahoo.php'));
require_once(PathHelper::getIncludePath('includes/calendar-links/Generators/WebOutlook.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
use Spatie\CalendarLinks\Link;

class EventException extends SystemBaseException {}
class DisplayableEventException extends EventException implements DisplayableErrorMessage {}
class DisplayablePermanentEventException extends EventException implements DisplayablePermanentErrorMessage {}

/*
class EventUnviewableDisplayException extends EventException implements CustomErrorPage {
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

class Event extends SystemBase {	public static $prefix = 'evt';
	public static $tablename = 'evt_events';
	public static $access_class = 'content';
	public static $pkey_column = 'evt_event_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('events_active');

	/** The fields fields_held_from() may hold (PublicRows). */
	public static $held_fields = array('evt_private_info');

	/** Held back while the event's subscription tier is not met (PublicRows). */
	public static $tier_gated_fields = array('evt_description');

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('evt_visibility') && !$this->get('evt_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('visibility' => self::VISIBILITY_PUBLIC, 'deleted' => FALSE);
	}

	/**
	 * Whether the session gets the event's materials (its private notes, its
	 * sessions' links and videos): someone who may read the event anyway, or
	 * a registrant whose registration has not expired.
	 */
	public function materials_open_to($session): bool {
		if (!$session->get_user_id()) {
			return false;
		}
		if ($this->can_read($session)) {
			return true;
		}
		$registrant = EventRegistrant::check_if_registrant_exists($session->get_user_id(), $this->key);
		if (!$registrant) {
			return false;
		}
		$expires = $registrant->get('evr_expires_time');
		return !$expires || $expires >= gmdate('Y-m-d H:i:s');
	}

	/** The notes for registrants are theirs alone (PublicRows). */
	public function fields_held_from($session): array {
		return $this->materials_open_to($session) ? array() : array('evt_private_info' => null);
	}
	// Derived keys export_as_array() injects that may leave over the API (fail-closed allowlist).
	public static $api_derived_fields = array('key');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Events on the platform (workshops, meetups, classes, etc.). Recurring or one-off.';
	public static $ai_excluded_fields = ['evt_private_info'];
	// An event's page is /{events word}/{evt_link} (plugin.json "areas").
	public static $url_area = array('event_manager', 'events', '');

	/**
	 * Slugs an event may not have: the events area's fixed pages sit beside
	 * /events/{slug}, and the calendar feed is /events/calendar.ics, which
	 * /events/{slug}.ics would also match.
	 */
	const RESERVED_SLUGS = array('location', 'waiting_list', 'calendar');

	protected static $foreign_key_actions = [
		'evt_usr_user_id_leader' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'evt_ety_event_type_id' => ['action' => 'prevent', 'message' => 'Cannot delete event type - events exist'],
		'evt_loc_location_id' => ['action' => 'null'],
		'evt_fil_file_id' => ['action' => 'null'],
		// A survey attached to an event for response collection is optional -
		// deleting the survey should just detach it, not delete the event.
		'evt_svy_survey_id' => ['action' => 'null'],
		'evt_grp_group_id' => ['action' => 'prevent', 'message' => 'events still use this group for access control'],
	];

	const STATUS_ACTIVE = 1;
	const STATUS_COMPLETED = 2;
	const STATUS_CANCELED = 3;
	
	const DISPLAY_CONDENSED = 1;
	const DISPLAY_SEPARATE = 2;
	
	const VISIBILITY_PRIVATE = 0;
	const VISIBILITY_PUBLIC = 1;
	const VISIBILITY_PUBLIC_UNLISTED = 2;

	// Fields to skip when copying parent to materialized instance
	const RECURRENCE_FIELDS = [
		'evt_recurrence_type', 'evt_recurrence_interval', 'evt_recurrence_days_of_week',
		'evt_recurrence_week_of_month', 'evt_recurrence_end_date'
	];

	/**
	 * The events the sitemap and SEO inventory list: public and not deleted, while events are switched on. event_logic also shows an unlisted event to anyone with its link; an unlisted event is not advertised, so it is not listed.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Event', 'evt_visibility = ' . self::VISIBILITY_PUBLIC, array('events_active'));
	}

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
	    'evt_event_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'evt_name' => array('type'=>'varchar(255)', 'required'=>true),
	    'evt_description' => array('type'=>'text'),
	    'evt_short_description' => array('type'=>'text'),
	    'evt_usr_user_id_leader' => array('type'=>'int4'),
	    'evt_location' => array('type'=>'varchar(255)'),
	    'evt_start_time' => array('type'=>'timestamp(6)'),
	    'evt_start_time_local' => array('type'=>'timestamp(6)'),
	    'evt_end_time' => array('type'=>'timestamp(6)'),
	    'evt_end_time_local' => array('type'=>'timestamp(6)'),
	    'evt_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'evt_external_register_link' => array('type'=>'varchar(255)'),
	    'evt_timezone' => array('type'=>'varchar(32)', 'default'=>'America/New_York', 'validation'=>array('time_zone'=>true)),
	    'evt_is_accepting_signups' => array('type'=>'bool'),
	    'evt_picture_link' => array('type'=>'varchar(255)'),
	    'evt_grp_group_id' => array('type'=>'int4'),
	    'evt_private_info' => array('type'=>'text'),
	    'evt_status' => array('type'=>'int4', 'default'=>1),
	    'evt_max_signups' => array('type'=>'int4'),
	    'evt_allow_waiting_list' => array('type'=>'bool'),
	    'evt_session_display_type' => array('type'=>'int4'),
	    'evt_visibility' => array('type'=>'int4', 'default'=>1),
	    'evt_fil_file_id' => array('type'=>'int4'),
	    'evt_link' => array('type'=>'varchar(255)'),
	    'evt_show_add_to_calendar_link' => array('type'=>'bool', 'default'=>true),
	    'evt_ety_event_type_id' => array('type'=>'int4'),
	    'evt_delete_time' => array('type'=>'timestamp(6)'),
	    'evt_svy_survey_id' => array('type'=>'int4'),
	    'evt_survey_display' => array('type'=>'varchar(30)', 'default'=>'none'),
	    'evt_loc_location_id' => array('type'=>'int4'),
	    'evt_custom_registration_message' => array('type'=>'varchar(255)', 'is_nullable'=>true),

	    // Recurrence pattern fields (set on parent events)
	    'evt_recurrence_type' => array('type'=>'varchar(20)', 'is_nullable'=>true),
	    'evt_recurrence_interval' => array('type'=>'integer', 'default'=>1),
	    'evt_recurrence_days_of_week' => array('type'=>'varchar(20)', 'is_nullable'=>true),
	    'evt_recurrence_week_of_month' => array('type'=>'integer', 'is_nullable'=>true),
	    'evt_recurrence_end_date' => array('type'=>'date', 'is_nullable'=>true),

	    // Instance relationship fields (set on materialized instances).
	    // Both columns are NULL on standalone events and on recurring parents, so
	    // the constraints below apply only to instance rows — Postgres permits
	    // repeated NULLs in a unique index, and a NULL FK is unconstrained.
	    //
	    // An instance is meaningless without its parent: it carries no recurrence
	    // pattern of its own and exists only to override one date of a series.
	    // The cascade makes that ownership real at the database level, so an
	    // instance cannot outlive its parent when deletion bypasses the models.
	    'evt_parent_event_id' => array('type'=>'integer', 'is_nullable'=>true,
	        'foreign_key'=>array('table'=>'evt_events', 'column'=>'evt_event_id', 'on_delete'=>'CASCADE')),
	    // One materialized instance per parent per date. This is a uniqueness
	    // rule, so it belongs in the database rather than in a check-then-insert:
	    // materialize_instance() reads before it writes, and two concurrent calls
	    // for the same date could both pass the read.
	    'evt_materialized_instance_date' => array('type'=>'date', 'is_nullable'=>true,
	        'unique_with'=>array('evt_parent_event_id')),
	    'evt_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'evt_tier_public_after_hours' => array('type'=>'int4', 'is_nullable'=>true),
	    'evt_tzdata_version' => array('type'=>'varchar(10)', 'is_nullable'=>true),
	);

function get_leader() {
		if($this->get('evt_usr_user_id_leader')){
			$leader = new User($this->get('evt_usr_user_id_leader'), TRUE);
			return $leader->display_name();
		}
		else{
			return 'TBA';
		}
	}	
	
	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'original')
	 * @return string|false URL or false if no picture
	 */
	function get_picture_link($size_key='original'){
		if($this->get('evt_fil_file_id')){
			$file = new File($this->get('evt_fil_file_id'), TRUE);
			return $file->get_url($size_key, 'full');
		}
		else if($this->get('evt_picture_link')){
			return $this->get('evt_picture_link');
		}
		else{
			return false;
		}
	}
	
	function get_add_to_calendar_links(){
		$session = SessionControl::get_instance();
		$calendar_links = array();

		//CALENDAR LINKS
		//FROM https://github.com/spatie/calendar-links
		if($this->get('evt_start_time') && $this->get('evt_show_add_to_calendar_link')){
			$start_time_obj = new DateTime($this->get_event_start_time($session->get_timezone()), LibraryFunctions::time_zone($session->get_timezone()));
			$end_time_obj = new DateTime($this->get_event_end_time($session->get_timezone()), LibraryFunctions::time_zone($session->get_timezone()));
			// A row saved before the save rule refused an end before the start
			// has no time range a calendar can hold: it offers no links.
			if ($end_time_obj < $start_time_obj) {
				return $calendar_links;
			}

			// Build location: Location object address preferred, fallback to evt_location text
			$address = '';
			if ($this->get('evt_loc_location_id')) {
				require_once(PathHelper::getIncludePath('plugins/event_manager/data/locations_class.php'));
				if (Location::check_if_exists($this->get('evt_loc_location_id'))) {
					$loc = new Location($this->get('evt_loc_location_id'), TRUE);
					$loc_addr = $loc->get('loc_address');
					if ($loc_addr) {
						$address = $loc_addr;
					}
				}
			}
			if (!$address && $this->get('evt_location')) {
				$address = $this->get('evt_location');
			}
			if (!$address) {
				$address = LibraryFunctions::get_absolute_url($this->get_url());
			}

			$link = Link::create($this->get('evt_name'), $start_time_obj, $end_time_obj)
				->description((string)$this->get('evt_short_description'))
				->address($address);
			$calendar_links['google'] =  $link->google();
			$calendar_links['yahoo'] = $link->yahoo();
			$calendar_links['outlook'] = $link->webOutlook();
			// Use downloadable .ics endpoint instead of Spatie data URI
			$calendar_links['ics'] = PluginAreas::areaPath('event_manager', 'events', $this->get('evt_link') . '.ics');
		}

		return $calendar_links;
	}
	
	/**
	 * The buttons that lead to a registration for this event, each with a label
	 * and a link: one named $label for the event's external registration link,
	 * or for the one product that sells it; with several products (a member and
	 * a guest price), one per product, named after it. A sold-out product gets
	 * no button. An empty list: there is nowhere to register.
	 *
	 * @param bool $to_pay for somebody registered already, who comes back only
	 *        to pay: a product that costs nothing gets no button either
	 * @return array{label: string, link: string}[]
	 */
	public function registration_buttons(string $label, bool $to_pay = false): array {
		if($this->get('evt_external_register_link')){
			return array(array('label' => $label, 'link' => $this->get('evt_external_register_link')));
		}
		// Purchasable registration lives in the store plugin; without it there is
		// only the external link, and no store class to ask.
		if (!class_exists('PluginHelper') || !PluginHelper::isPluginActive('store')) {
			return array();
		}
		$products = new MultiProduct(array('fulfillment_provider' => 'event_registration',
			'fulfillment_ref' => $this->key, 'is_active' => true, 'deleted' => false), array('pro_name' => 'ASC'));
		$buttons = array();
		foreach ($products as $product){
			if(!$product->is_sold_out() && !($to_pay && $product->is_free())){
				$buttons[] = array('label' => count($products) > 1 ? (string)$product->get('pro_name') : $label,
					'link' => $product->get_url());
			}
		}
		return $buttons;
	}

	function get_next_session(){
		$searches = array();
		$searches['event_id'] = $this->key;
		$searches['deleted'] = false;
		$searches['future'] = 'now()';
		$event_sessions_future = new MultiEventSession($searches,
			array('start_time'=>'ASC'), 1,
		0);
		$num_future_sessions = $event_sessions_future->count_all();
		$event_sessions_future->load();	
		if($num_future_sessions){
			return $event_sessions_future->get(0);
		}
		else{
			return false;
		}
	}
	
	function get_number_of_sessions(){
		$searches = array();
		$searches['event_id'] = $this->key;
		$searches['deleted'] = false;
		$event_sessions = new MultiEventSession($searches);
		return $event_sessions->count_all();
	}

	public function get_all_valid_session_numbers(){
		$results = new MultiEventSession(array('event_id' => $this->key, 'deleted' => false));
		$results->load();

		$existing_numbers = array();
		$available_numbers = array();
		foreach ($results as $result){
			if($result->get('evs_session_number')){
				array_push($existing_numbers, $result->get('evs_session_number'));
			}
		}
		
		//NOW GET THE AVAILABLE ONESl
		if(empty($existing_numbers)){
			$max_value = 1;
		}
		else{
			$max_value = max($existing_numbers)+1;
		}

		for($x=1; $x<=$max_value; $x++){
			if(!in_array($x, $existing_numbers)){
				array_push($available_numbers, $x);
			}
		}
		
		$out_array = array();
		foreach($available_numbers as $available_number){
			$out_array[$available_number] = $available_number;
		}

		return $out_array;

	}
	
	/**
	 * Register a person for this event, or carry on the registration they
	 * have. Whether they may, and whether there is a place, is asked before
	 * this (EventRegistrationFulfillment).
	 *
	 * With $days_until_expire the access is timed. Days bought while an earlier
	 * access still runs are added to its end; once that has passed they start
	 * now. A purchase without days gives access with no end, and access with
	 * no end keeps having none.
	 *
	 * A registration belongs to the order line that made it, or that brought it
	 * back after it ran out: that line's refund ends it. A line that adds to one
	 * still running does not take it over, whoever gave it.
	 */
	function add_registrant($usr_user_id, $order_item=NULL, $bundle_id=NULL, $days_until_expire=NULL){
		$days = (int)$days_until_expire;
		$now = gmdate('Y-m-d H:i:s');

		$event_registrant = EventRegistrant::check_if_registrant_exists($usr_user_id, $this->get('evt_event_id'));
		$is_new = !$event_registrant;
		if($is_new){
			$event_registrant = new EventRegistrant(NULL);
			$event_registrant->set('evr_usr_user_id', $usr_user_id);
			$event_registrant->set('evr_evt_event_id', $this->get('evt_event_id'));
		}
		$until = (string)$event_registrant->get('evr_expires_time');
		$ran_out = $until !== '' && $until < $now;

		if($order_item && ($is_new || $ran_out)){
			$event_registrant->set('evr_ord_order_id', $order_item->get('odi_ord_order_id'));
			$event_registrant->set('evr_odi_order_item_id', $order_item->key);
			$event_registrant->set('evr_grp_group_id', $bundle_id ?: NULL);
		}

		if($days > 0){
			if($is_new || $until !== ''){
				$event_registrant->set('evr_expires_time',
					LibraryFunctions::time_shift($is_new || $ran_out ? $now : $until, $days . ' days', 'Y-m-d H:i:s'));
			}
		}
		else if($order_item || $ran_out){
			$event_registrant->set('evr_expires_time', NULL);
		}

		$event_registrant->save();
		if($is_new){
			$event_registrant->load();
		}
		return $event_registrant;
	}
	
	function remove_registrant($usr_user_id){
		if($event_registrant = EventRegistrant::check_if_registrant_exists($usr_user_id, $this->get('evt_event_id'))){
			return $event_registrant->remove();
		}
		return FALSE;
	}	

	function get_event_start_time($tz='event', $format='M j, Y g:i a T') {
		// Convert from UTC to target timezone
		if($tz == 'event' || !$tz){
			return LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $this->get('evt_timezone'), $format);
		}
		else{
			return LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $tz, $format);
		}
	}

	function get_event_end_time($tz='event', $format='M j, Y g:i a T') {
		// Convert from UTC to target timezone
		if($tz == 'event' || !$tz){
			return LibraryFunctions::convert_time($this->get('evt_end_time'), 'UTC', $this->get('evt_timezone'), $format);
		}
		else{
			return LibraryFunctions::convert_time($this->get('evt_end_time'), 'UTC', $tz, $format);
		}
	}	
	
	function get_time_string($tz='event', $dayformat = 'D, M j,', $timeformat = 'g:i a'){

		if(!$this->get('evt_start_time') && !$this->get('evt_end_time')){
			return '';
		}

		// Convert from UTC to target timezone
		if($tz == 'event' || !$tz){
			$target_tz = $this->get('evt_timezone');
		}
		else{
			$target_tz = $tz;
		}

		$start_day = LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $target_tz, $dayformat);
		$start_time = LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $target_tz, $timeformat);
		$timezone = LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $target_tz, 'T');

		if(!$this->get('evt_end_time')){
			return $start_day . ' ' . $start_time . ' ' . $timezone;
		}
		$end_day = LibraryFunctions::convert_time($this->get('evt_end_time'), 'UTC', $target_tz, $dayformat);
		$end_time = LibraryFunctions::convert_time($this->get('evt_end_time'), 'UTC', $target_tz, $timeformat);
		if($start_day == $end_day){
			return $start_day . ' ' . $start_time . ' - ' . $end_time . ' ' . $timezone;
		}
		else{
			return $start_day . ' ' . $start_time . ' - ' . $end_day . ' ' . $end_time . ' ' . $timezone;
		}

	}	


	function output_product_dropdown($formwriter, $currentvalue, $extra_data=array()) {
		$products = new MultiProduct(
			array(
			)); 
		$products->load();
		if ($products) {
			$version_dropdown = array();
			foreach ($products as $product) {
				$output_string = $product->get('pro_name');
				$version_dropdown[$product->key] = $output_string;
			}
			
			echo $formwriter->dropinput(
				'evt_pro_product_id',
				'Registration product for this event',
				array(
					'options' => $version_dropdown,
					'value' => $currentvalue,
					'required' => TRUE
				));
		}

		/*
		$form_javascript = array();
		foreach ($this->get_product_requirements() as $product_requirement) {
			$product_requirement->get_form($formwriter, $user);	
		}
		*/
		
		return TRUE;
	}	

	/**
	 * A slug for this event, as SystemBase::create_url() makes one, never a
	 * reserved one: 'calendar' becomes 'calendar1', as a taken slug does.
	 */
	function create_url($input_url) {
		$slug = parent::create_url($input_url);
		if (in_array($slug, self::RESERVED_SLUGS, true)) {
			$slug = parent::create_url($slug . '1');
		}
		return $slug;
	}

	function prepare() {
		// Refused when the link is set; a row stored before the rule keeps
		// saving until its owner renames it.
		if ((!$this->key || in_array('evt_link', $this->changed_columns(), true))
			&& in_array((string)$this->get('evt_link'), self::RESERVED_SLUGS, true)) {
			throw new SystemDisplayableErrorNoLog("An event's link may not be '" . $this->get('evt_link') . "': the events pages use it. Choose another link.");
		}
		// Both local times are in the event's own timezone, so they compare
		// directly. Judged when one of them is set: a row stored before the rule
		// keeps saving until its times are touched.
		$start = (string)$this->get('evt_start_time_local');
		$end = (string)$this->get('evt_end_time_local');
		if (($this->value_changes('evt_start_time_local') || $this->value_changes('evt_end_time_local'))
			&& $start !== '' && $end !== '' && strtotime($end) < strtotime($start)) {
			throw new SystemDisplayableErrorNoLog('The event ends before it starts. Set the end time after the start time.');
		}
	}

	function export_as_array($session=NULL) { 
		$output_array = parent::export_as_array();
		//$output_array['travel_text'] = $this->get_travel_text();
		return $output_array;
	}

	/** Its saved versions go with it. */
	function permanent_delete($debug = false) {
		return EntityPhoto::delete_with('event', $this->key, function () use ($debug) {
			return ContentVersion::delete_with(ContentVersion::TYPE_EVENT, $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
		}, $debug);
	}

	function save($debug=false) {

		if ($this->key) {
			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(ContentVersion::TYPE_EVENT, $this->key, $this->access_stored('evt_description'), $this->access_stored('evt_name'), $this->access_stored('evt_name'));
		}

		// Derive UTC from local + timezone. Local is the source of truth; UTC is the
		// derived cache. Each runs on a new row or when this save sets its own
		// local time or the timezone: an update writes only the columns it set,
		// so a UTC derived from an unchanged, possibly stale, local copy would
		// disagree with the local time stored. Code that writes UTC directly
		// (e.g. materialize_instance) is not disturbed either.
		$changed = $this->changed_columns();
		$derive_start = !$this->key || array_intersect(array('evt_start_time_local', 'evt_timezone'), $changed);
		$derive_end = !$this->key || array_intersect(array('evt_end_time_local', 'evt_timezone'), $changed);
		// A local time this save clears takes its UTC copy with it. One that was
		// empty already is not cleared: the UTC time is then all the row has.
		foreach (array('evt_start_time', 'evt_end_time') as $time) {
			if ($this->key && !$this->get($time . '_local') && $this->value_changes($time . '_local')) {
				$this->set($time, NULL);
			}
		}
		// The rule on the column (save_row()) comes after this conversion, which
		// a zone nobody knows would end with PHP's own error.
		if ((($derive_start && $this->get('evt_start_time_local')) || ($derive_end && $this->get('evt_end_time_local')))
			&& $this->get('evt_timezone') && LibraryFunctions::time_zone_name($this->get('evt_timezone')) === '') {
			throw new DisplayableUserException('The timezone you entered is invalid.');
		}
		if ($derive_start && $this->get('evt_start_time_local') && $this->get('evt_timezone')) {
			$this->set('evt_start_time', LibraryFunctions::convert_time(
				$this->get('evt_start_time_local'),
				$this->get('evt_timezone'),
				'UTC',
				'Y-m-d H:i:s'
			));
		}
		if ($derive_end && $this->get('evt_end_time_local') && $this->get('evt_timezone')) {
			$this->set('evt_end_time', LibraryFunctions::convert_time(
				$this->get('evt_end_time_local'),
				$this->get('evt_timezone'),
				'UTC',
				'Y-m-d H:i:s'
			));
		}
		$this->set('evt_tzdata_version', '2026a');

		parent::save($debug);

	}
	
	// Event has no permanent_delete() override: registrants, sessions, and
	// waiting-list rows are cascaded by the deletion rules for evt_events. See
	// docs/deletion_system.md.

	function copy() {
		// Returns a copy of this event, with history, etc reset so it can be used
		$event = new event(NULL);
		foreach (self::$field_specifications as $field => $spec) { 
			$event->set($field, $this->get($field));
		}
		$event->set('evt_created_time', 'NOW');
		$event->set('evt_expires_time', NULL);
		$event->set('evt_needed_time', NULL);
		$event->set('evt_cl_post_link', NULL);
		$event->set('evt_close_reason', NULL);
		$event->set('evt_status', event::ACTIVE);
		$event->set('evt_copy_evt_event_id', $this->key);
		$event->prepare();
		$event->save();
		$event->load();

		return $event;
	}

	// ===== Entity Photo Methods =====

	/**
	 * Set a photo as the primary photo for this event
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this event's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('evt_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'event', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this event
	 */
	function clear_primary_photo() {
		$this->set('evt_fil_file_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this event
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'event', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	/**
	 * Get the primary photo EntityPhoto object
	 *
	 * @return EntityPhoto|null
	 */
	function get_primary_photo() {
		$file_id = $this->get('evt_fil_file_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'event', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	// ===== Recurring Event Methods =====

	/**
	 * Check if this is the parent/template of a recurring series
	 *
	 * @return bool
	 */
	public function is_recurring_parent() {
		return !empty($this->get('evt_recurrence_type'));
	}

	/**
	 * Check if this event is a materialized instance of a recurring series
	 *
	 * @return bool
	 */
	public function is_instance() {
		return !empty($this->get('evt_parent_event_id'));
	}

	/**
	 * Get the parent event if this is a materialized instance
	 *
	 * @return Event|null
	 */
	public function get_parent_event() {
		if (!$this->is_instance()) {
			return null;
		}
		$parent = new Event($this->get('evt_parent_event_id'), TRUE);
		return $parent;
	}

	/**
	 * Check if a specific date matches the recurrence pattern
	 *
	 * @param string $date Date to check (Y-m-d)
	 * @return bool
	 */
	public function date_matches_pattern($date) {
		$rule = $this->recurrence_rule();
		return $rule !== null && $rule->matches(date('Y-m-d', strtotime($date)));
	}

	/**
	 * This event's recurrence as a RecurrenceRule (the one copy of the date
	 * arithmetic), anchored on its start date in the event's own timezone. A day
	 * that is missing from a month (the 31st in November, February 29 in a common
	 * year) lands on the month's last day, so a series never loses a month.
	 * Null when this is not a recurring parent. Built on each call so a changed
	 * field is never stale.
	 */
	private function recurrence_rule() {
		if (!$this->is_recurring_parent()) {
			return null;
		}
		$tz = $this->get('evt_timezone') ?: 'America/New_York';
		return RecurrenceRule::fromArray(
			$this->get('evt_recurrence_type'),
			(int) $this->get('evt_recurrence_interval') ?: 1,
			$this->get('evt_recurrence_days_of_week'),
			$this->get('evt_recurrence_week_of_month'),
			$this->get('evt_recurrence_end_date'),
			LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $tz, 'Y-m-d'),
			RecurrenceRule::MONTH_END_CLAMP
		);
	}

	/**
	 * Compute the next N occurrence dates from a starting point
	 *
	 * @param string $from_date Starting date (Y-m-d)
	 * @param int $count Number of dates to compute
	 * @return array Array of date strings (Y-m-d)
	 */
	public function compute_occurrence_dates($from_date, $count) {
		$rule = $this->recurrence_rule();
		return ($rule === null || $count <= 0) ? [] : $rule->nextDates($from_date, $count);
	}

	/**
	 * Today's date where this event takes place (Y-m-d). A series' dates are
	 * dates in the event's own timezone, so "from today" is asked from this one.
	 */
	public function local_today(): string {
		return LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s'), 'UTC', $this->get('evt_timezone') ?: 'America/New_York', 'Y-m-d');
	}

	/**
	 * Whether an event, or a virtual instance, is over: past its end, or past
	 * its start when it has no end. One with no time is not over.
	 *
	 * @param Event|stdClass $event
	 */
	public static function is_over($event): bool {
		$read = function ($field) use ($event) {
			return $event instanceof SystemBase ? $event->get($field) : ($event->$field ?? null);
		};
		$ends = $read('evt_end_time') ?: $read('evt_start_time');
		return $ends && $ends <= gmdate('Y-m-d H:i:s');
	}

	/**
	 * The page of an event, or of one occurrence of a recurring one:
	 * /{events word}/{link}, plus /{date} when a date is given. Takes an Event
	 * or a virtual instance (create_virtual_instance(), which carries its
	 * parent's link and its own instance_date). An occurrence with its own
	 * record has a link of its own, so its address carries no date.
	 *
	 * @param Event|stdClass $event
	 * @param string|null    $date     The occurrence (Y-m-d); a virtual instance's own when null
	 * @param bool           $absolute A full URL with the site's address
	 * @return string|null null when the event has no link
	 */
	public static function page_url($event, ?string $date = null, bool $absolute = false): ?string {
		if ($event instanceof SystemBase) {
			$link = (string)$event->get('evt_link');
			if ($event->is_instance()) {
				$date = null;
			}
		} else {
			$link = (string)($event->evt_link ?? '');
			$date = $date ?: ($event->instance_date ?? null);
		}
		if ($link === '') {
			return null;
		}
		$path = PluginAreas::areaPath('event_manager', 'events', $link . ($date ? '/' . $date : ''));
		return $absolute ? LibraryFunctions::get_absolute_url($path) : $path;
	}

	/**
	 * The member's page for this event's sessions: the course page for an
	 * event shown as a course (evt_session_display_type 2), else the sessions
	 * page, both in the my_events area.
	 *
	 * @param bool $absolute A full URL with the site's address
	 * @return string|null null while event_manager is off
	 */
	public function sessions_page_url(bool $absolute = false): ?string {
		return PluginHelper::url('event_manager', 'my_events',
			$this->get('evt_session_display_type') == 2 ? 'sessions_course' : 'sessions',
			array('evt_event_id' => $this->key), $absolute);
	}

	/**
	 * Create a virtual instance object for a given date
	 *
	 * @param string $instance_date The occurrence date (Y-m-d)
	 * @return stdClass Virtual event object
	 */
	public function create_virtual_instance($instance_date) {
		$virtual = new stdClass();
		$virtual->is_virtual = true;
		$virtual->parent_event_id = $this->key;
		$virtual->instance_date = $instance_date;

		// Copy all display fields from parent
		foreach (self::$field_specifications as $field => $spec) {
			$virtual->$field = $this->get($field);
		}

		// Clear the row id AFTER the copy above, which would otherwise hand the
		// virtual instance the parent's id. A virtual instance has no row, and
		// anything reading an id off one would be pointed at the parent event —
		// linking to, or registering for, the series template instead of the
		// occurrence in hand.
		$virtual->evt_event_id = null;

		// Adjust start/end times to the instance date (timezone-aware)
		if ($this->get('evt_start_time')) {
			$tz = $this->get('evt_timezone') ?: 'America/New_York';
			$event_tz = LibraryFunctions::time_zone($tz);
			$utc_tz = new DateTimeZone('UTC');

			// Convert parent start to event timezone to extract local time-of-day
			$parent_start = new DateTime($this->get('evt_start_time'), $utc_tz);
			$parent_start->setTimezone($event_tz);
			$parent_local_date = $parent_start->format('Y-m-d');
			$parent_local_time = $parent_start->format('H:i:s');

			// Build instance start in event timezone, then convert to UTC
			$inst_start = new DateTime($instance_date . ' ' . $parent_local_time, $event_tz);
			$inst_start->setTimezone($utc_tz);
			$virtual->evt_start_time = $inst_start->format('Y-m-d H:i:s');

			if ($this->get('evt_end_time')) {
				$parent_end = new DateTime($this->get('evt_end_time'), $utc_tz);
				$parent_end->setTimezone($event_tz);
				$day_diff = (new DateTime($parent_local_date))->diff(new DateTime($parent_end->format('Y-m-d')))->days;
				$end_date = new DateTime($instance_date);
				if ($day_diff > 0) {
					$end_date->modify('+' . $day_diff . ' days');
				}
				$inst_end = new DateTime($end_date->format('Y-m-d') . ' ' . $parent_end->format('H:i:s'), $event_tz);
				$inst_end->setTimezone($utc_tz);
				$virtual->evt_end_time = $inst_end->format('Y-m-d H:i:s');
			}
		}

		// Set the parent slug for URL generation
		$virtual->evt_link = $this->get('evt_link');

		// Clear recurrence fields on virtual instance
		foreach (self::RECURRENCE_FIELDS as $field) {
			$virtual->$field = null;
		}

		// Set parent reference
		$virtual->evt_parent_event_id = $this->key;
		$virtual->evt_materialized_instance_date = $instance_date;

		return $virtual;
	}

	/**
	 * Get all materialized instances from the database
	 *
	 * @param string $start_date Optional start filter (Y-m-d)
	 * @param string $end_date Optional end filter (Y-m-d)
	 * @return MultiEvent
	 */
	public function get_materialized_instances($start_date = null, $end_date = null) {
		$options = ['parent_event_id' => $this->key, 'deleted' => false];
		$instances = new MultiEvent($options, ['evt_materialized_instance_date' => 'ASC']);
		$instances->load();

		// Filter by date range if specified
		if ($start_date || $end_date) {
			$filtered = [];
			foreach ($instances as $instance) {
				$inst_date = $instance->get('evt_materialized_instance_date');
				if ($start_date && $inst_date < $start_date) continue;
				if ($end_date && $inst_date > $end_date) continue;
				$filtered[] = $instance;
			}
			return $filtered;
		}

		return $instances;
	}

	/**
	 * Compute virtual instances for a date range, merged with materialized instances
	 *
	 * @param string $start_date Start of range (Y-m-d)
	 * @param string $end_date End of range (Y-m-d)
	 * @return array Array of Event objects (materialized) and stdClass objects (virtual)
	 */
	public function get_instances_for_range($start_date, $end_date) {
		if (!$this->is_recurring_parent()) {
			return [];
		}

		// 1. Compute all occurrence dates in the range
		$dates = [];
		$current = new DateTime($start_date);
		$end_dt = new DateTime($end_date);
		$tz = $this->get('evt_timezone') ?: 'America/New_York';
		$event_start = LibraryFunctions::convert_time($this->get('evt_start_time'), 'UTC', $tz, 'Y-m-d');

		// Don't generate dates before event creation
		if ($current->format('Y-m-d') < $event_start) {
			$current = new DateTime($event_start);
		}

		$max_iterations = 1000; // Safety limit
		$iterations = 0;
		while ($current <= $end_dt && $iterations < $max_iterations) {
			$iterations++;
			$date_str = $current->format('Y-m-d');

			// Check end date
			$rec_end = $this->get('evt_recurrence_end_date');
			if ($rec_end && $date_str > $rec_end) {
				break;
			}

			if ($this->date_matches_pattern($date_str)) {
				$dates[] = $date_str;
			}
			$current->modify('+1 day');
		}

		// 2. Load materialized instances in this range
		$materialized_list = $this->get_materialized_instances($start_date, $end_date);
		$materialized_by_date = [];
		if (is_array($materialized_list)) {
			foreach ($materialized_list as $instance) {
				$materialized_by_date[$instance->get('evt_materialized_instance_date')] = $instance;
			}
		} else {
			foreach ($materialized_list as $instance) {
				$materialized_by_date[$instance->get('evt_materialized_instance_date')] = $instance;
			}
		}

		// 3. Merge: use materialized if exists, otherwise virtual
		$instances = [];
		foreach ($dates as $date) {
			if (isset($materialized_by_date[$date])) {
				$instances[] = $materialized_by_date[$date];
			} else {
				$instances[] = $this->create_virtual_instance($date);
			}
		}

		return $instances;
	}

	/**
	 * Materialize a virtual instance into a real database record
	 *
	 * @param string $instance_date The occurrence date to materialize (Y-m-d)
	 * @return Event The materialized Event object
	 */
	public function materialize_instance($instance_date) {
		if (!$this->is_recurring_parent()) {
			throw new EventException('Cannot materialize: this event is not a recurring parent.');
		}

		// Check if already materialized
		$existing = $this->_get_materialized_instance_for_date($instance_date);
		if ($existing) {
			return $existing;
		}

		// Verify date matches pattern
		if (!$this->date_matches_pattern($instance_date)) {
			throw new EventException('Date does not match recurrence pattern: ' . $instance_date);
		}

		// Copy all parent fields except recurrence fields (same pattern as Event::copy())
		$instance = new Event(NULL);
		foreach (self::$field_specifications as $field => $spec) {
			if (in_array($field, self::RECURRENCE_FIELDS)) {
				continue;
			}
			if ($field === 'evt_event_id' || $field === 'evt_create_time' || $field === 'evt_delete_time') {
				continue;
			}
			$instance->set($field, $this->get($field));
		}

		// Explicitly clear recurrence fields (avoid empty string vs NULL issues)
		foreach (self::RECURRENCE_FIELDS as $rf) {
			$instance->set($rf, null);
		}

		// Set instance-specific fields
		$instance->set('evt_parent_event_id', $this->key);
		$instance->set('evt_materialized_instance_date', $instance_date);

		// Adjust start/end times to the instance date (timezone-aware)
		if ($this->get('evt_start_time')) {
			$tz = $this->get('evt_timezone') ?: 'America/New_York';
			$event_tz = LibraryFunctions::time_zone($tz);
			$utc_tz = new DateTimeZone('UTC');

			// Convert parent start to event timezone to extract local time-of-day
			$parent_start = new DateTime($this->get('evt_start_time'), $utc_tz);
			$parent_start->setTimezone($event_tz);
			$parent_local_date = $parent_start->format('Y-m-d');
			$parent_local_time = $parent_start->format('H:i:s');

			// Build instance start in event timezone, then convert to UTC
			$inst_start_local = new DateTime($instance_date . ' ' . $parent_local_time, $event_tz);
			$inst_start = clone $inst_start_local;
			$inst_start->setTimezone($utc_tz);
			$instance->set('evt_start_time_local', $inst_start_local->format('Y-m-d H:i:s'));
			$instance->set('evt_start_time', $inst_start->format('Y-m-d H:i:s'));

			if ($this->get('evt_end_time')) {
				$parent_end = new DateTime($this->get('evt_end_time'), $utc_tz);
				$parent_end->setTimezone($event_tz);
				$day_diff = (new DateTime($parent_local_date))->diff(new DateTime($parent_end->format('Y-m-d')))->days;
				$end_date = new DateTime($instance_date);
				if ($day_diff > 0) {
					$end_date->modify('+' . $day_diff . ' days');
				}
				$inst_end_local = new DateTime($end_date->format('Y-m-d') . ' ' . $parent_end->format('H:i:s'), $event_tz);
				$inst_end = clone $inst_end_local;
				$inst_end->setTimezone($utc_tz);
				$instance->set('evt_end_time_local', $inst_end_local->format('Y-m-d H:i:s'));
				$instance->set('evt_end_time', $inst_end->format('Y-m-d H:i:s'));
			}
		}

		// Generate unique link for the instance
		$instance->set('evt_link', $instance->create_url($this->get('evt_name') . '-' . $instance_date));

		$instance->prepare();
		try {
			$instance->save();
		} catch (Exception $e) {
			// The read at the top of this method and this write are not one
			// atomic step, so a concurrent call for the same date can pass that
			// read too. Uniqueness is refused in two different places depending
			// on how the calls interleave — save()'s own unique_with pre-check
			// throws a DisplayableUserException, while a true race gets past
			// that and is stopped by the database constraint, arriving as a
			// wrapped DatabaseException — so this deliberately does not try to
			// classify the exception. It asks the question that actually
			// matters instead: is the row there now?
			//
			// If it is, someone else created it between our read and our write,
			// and returning it is the idempotent answer the guard at the top
			// already promises callers. If it is not, the save failed for some
			// other reason and that error is not ours to swallow.
			$winner = $this->_get_materialized_instance_for_date($instance_date);
			if ($winner) {
				return $winner;
			}
			throw $e;
		}
		$instance->load();

		return $instance;
	}

	/**
	 * Resolve the occurrence of this series that falls on a requested date.
	 *
	 * Every public entry point that accepts a date in the URL — the event page,
	 * the per-event ICS download — resolves it here, so a date that is a real
	 * occurrence on one is a real occurrence on all of them. Answering that
	 * question in each route separately is how they drift: a URL that 404s as a
	 * page while serving a calendar entry describes an event that does not exist.
	 *
	 * Returns the materialized row when one exists (it wins even if the pattern
	 * has since changed, because people may already be registered against it), a
	 * virtual instance when the date is a genuine occurrence, and null when the
	 * date is not an occurrence at all — malformed, impossible, outside the
	 * series, or off-pattern.
	 *
	 * @param string $date Y-m-d
	 * @return Event|stdClass|null
	 */
	public function resolve_instance_for_date($date) {
		if (!$this->is_recurring_parent()) {
			return null;
		}

		// Shape first. A well-formed but impossible date (2026-02-31) must be
		// rejected here rather than reaching the DateTime construction inside
		// create_virtual_instance, and a date that is merely parseable is not
		// good enough: strtotime rolls 2026-02-31 forward to March 3, which
		// would serve one date's occurrence under another date's URL.
		if (!$date || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
			return null;
		}
		if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}

		$materialized = $this->_get_materialized_instance_for_date($date);
		if ($materialized) {
			return $materialized;
		}

		if (!$this->date_matches_pattern($date)) {
			return null;
		}

		return $this->create_virtual_instance($date);
	}

	/**
	 * Get a materialized instance for a specific date
	 *
	 * @param string $date Y-m-d
	 * @return Event|null
	 */
	public function _get_materialized_instance_for_date($date) {
		// Validate date format to prevent SQL errors from bot-generated garbage URLs
		if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			return null;
		}
		$dbconnector = DbConnector::get_instance();
		$dblink = $dbconnector->get_db_link();
		$sql = "SELECT evt_event_id FROM evt_events WHERE evt_parent_event_id = ? AND evt_materialized_instance_date = ? AND evt_delete_time IS NULL LIMIT 1";
		$q = $dblink->prepare($sql);
		$q->execute([$this->key, $date]);
		$result = $q->fetch(PDO::FETCH_ASSOC);
		if ($result) {
			return new Event($result['evt_event_id'], TRUE);
		}
		return null;
	}

	/**
	 * End the recurring series from a given date forward
	 *
	 * @param string $end_date Stop generating instances on/after this date (Y-m-d). NULL = today
	 */
	public function end_series($end_date = null) {
		if (!$this->is_recurring_parent()) {
			return;
		}
		if ($end_date === null) {
			$end_date = $this->local_today();
		}
		$this->set('evt_recurrence_end_date', $end_date);
		$this->save();
	}

	/**
	 * Get a human-readable description of the recurrence pattern
	 *
	 * @return string
	 */
	public function get_recurrence_description() {
		$rule = $this->recurrence_rule();
		return $rule === null ? '' : $rule->describe();
	}

}

class MultiEvent extends SystemMultiBase {
	protected static $model_class = 'Event';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $entry) {
			$option_display = LibraryFunctions::convert_time($entry->get('evt_start_time'), "UTC", "UTC", 'M j, Y') . ' ' . $entry->get('evt_name');
			$items[$entry->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['event_id'])) {
            $filters['evt_event_id'] = [$this->options['event_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['name_like'])) {
            $filters['evt_name'] = SqlCondition::bind('ILIKE ?', '%' . (string)$this->options['name_like'] . '%');
        }
        
        if (isset($this->options['user_id_leader'])) {
            $filters['evt_usr_user_id_leader'] = [$this->options['user_id_leader'], PDO::PARAM_INT];
        }

        if (isset($this->options['link'])) {
            $filters['evt_link'] = [$this->options['link'], PDO::PARAM_STR];
        }

        if (isset($this->options['status'])) {
            $filters['evt_status'] = [$this->options['status'], PDO::PARAM_INT];
        }

        if (isset($this->options['type'])) {
            $filters['evt_ety_event_type_id'] = [$this->options['type'], PDO::PARAM_INT];
        }

        if (isset($this->options['status_not_cancelled'])) {
            $filters['(evt_status'] = '= 1 OR evt_status = 2)';
        }


        if (isset($this->options['upcoming']) && $this->options['upcoming']) {
            $filters['(evt_end_time'] = "> now() OR (evt_end_time IS NULL AND evt_start_time > now()))";
        }

        if (isset($this->options['past'])) {
            if ($this->options['past']) {
                $filters['(evt_end_time'] = "< now() OR (evt_end_time IS NULL AND evt_start_time < now()))";
            } else {
                $filters['(evt_end_time'] = "> now() OR (evt_end_time IS NULL AND evt_start_time > now()) OR (evt_end_time IS NULL AND evt_start_time IS NULL))";
            }
        }
        
        if (isset($this->options['name'])) {
            $filters['evt_name'] = SqlCondition::bind('ILIKE ?', '%' . (string)$this->options['name'] . '%');
        }
    
        if (isset($this->options['visibility'])) {
            $filters['evt_visibility'] = [$this->options['visibility'], PDO::PARAM_INT];
        }

        if (isset($this->options['parent_event_id'])) {
            $filters['evt_parent_event_id'] = [$this->options['parent_event_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['exclude_recurring_parents']) && $this->options['exclude_recurring_parents']) {
            $filters['(evt_recurrence_type'] = "IS NULL OR evt_recurrence_type = '')";
        }

        if (isset($this->options['only_recurring_parents']) && $this->options['only_recurring_parents']) {
            $filters['evt_recurrence_type'] = "IS NOT NULL AND evt_recurrence_type != ''";
        }

        if (isset($this->options['exclude_materialized_instances']) && $this->options['exclude_materialized_instances']) {
            $filters['evt_parent_event_id'] = "IS NULL";
        }

        if (isset($this->options['exclude_past_materialized']) && $this->options['exclude_past_materialized']) {
            $filters['(evt_parent_event_id'] = "IS NULL OR evt_start_time > now() OR evt_start_time IS NULL)";
        }

        if (isset($this->options['recurring_or_future']) && $this->options['recurring_or_future']) {
            $filters['((evt_recurrence_type'] = "IS NOT NULL AND evt_recurrence_type != '') OR evt_end_time > now() OR (evt_end_time IS NULL AND evt_start_time > now()) OR (evt_end_time IS NULL AND evt_start_time IS NULL))";
        }

        if (isset($this->options['max_visible_tier_level'])) {
            $level = intval($this->options['max_visible_tier_level']);
            $filters['(evt_tier_min_level'] = SqlCondition::bind('<= ? OR evt_tier_min_level IS NULL)', $level);
        }

        return $this->_get_resultsv2('evt_events', $filters, $this->order_by, $only_count, $debug);
    }

	/**
	 * Get events with repeating (recurring) series expanded into individual instances.
	 *
	 * Returns a merged, sorted array of standalone Event objects, materialized
	 * instances, and virtual stdClass instances. Handles all deduplication so
	 * callers don't need to know about recurring internals. Occurrences that are
	 * over are left out.
	 *
	 * @param array  $options    MultiEvent filter options (deleted, visibility, status, upcoming, past, etc.)
	 *                           visibility, type and status_not_cancelled are also asked of each occurrence.
	 *                           Do NOT pass exclude_recurring_parents/exclude_materialized_instances/only_recurring_parents — they are managed internally.
	 * @param string $range_end  End date for recurring expansion (Y-m-d). Default: +6 months from today.
	 * @param int    $limit      Max events to return. Default: null (no limit).
	 * @return array  Mixed array of Event objects and virtual stdClass instances, sorted by start time ASC.
	 */
	static function getWithRepeatingEvents($options = [], $range_end = null, $limit = null) {
		if (!$range_end) {
			$range_end = date('Y-m-d', strtotime('+6 months'));
		}
		// An occurrence's date is its date where it takes place, which can be the
		// day before the UTC one. Those that are over are dropped below.
		$range_start = date('Y-m-d', strtotime('-1 day'));

		// 1. Get standalone events (exclude parents and materialized instances)
		$standalone_options = $options;
		$standalone_options['exclude_recurring_parents'] = true;
		$standalone_options['exclude_materialized_instances'] = true;
		$standalone_events = new MultiEvent($standalone_options, ['evt_start_time' => 'ASC']);
		$standalone_events->load();
		$all_events = iterator_to_array($standalone_events);

		// 2. Get recurring parents and expand into instances
		$parent_options = [
			'deleted' => $options['deleted'] ?? false,
			'visibility' => $options['visibility'] ?? null,
			'only_recurring_parents' => true,
			'status' => Event::STATUS_ACTIVE,
		];
		// Remove null values
		$parent_options = array_filter($parent_options, function($v) { return $v !== null; });

		$parents = new MultiEvent($parent_options, []);
		$parents->load();

		$required_visibility = isset($options['visibility']) ? $options['visibility'] : null;
		$required_type = isset($options['type']) ? (int)$options['type'] : null;
		$no_cancelled = isset($options['status_not_cancelled']);

		foreach ($parents as $parent) {
			$parent_pic = $parent->get_picture_link();
			$instances = $parent->get_instances_for_range($range_start, $range_end);
			foreach ($instances as $instance) {
				if (Event::is_over($instance)) {
					continue;
				}
				$is_virtual = is_object($instance) && isset($instance->is_virtual) && $instance->is_virtual;
				// Materialized instances can have a different visibility than the parent (e.g., edited individually).
				// Filter them to match the requested visibility so private instances don't appear in public listings.
				// The same goes for a cancelled one, and for the event type.
				if (!$is_virtual && $required_visibility !== null) {
					if ($instance->get('evt_visibility') != $required_visibility) {
						continue;
					}
				}
				if (!$is_virtual && $no_cancelled && $instance->get('evt_status') == Event::STATUS_CANCELED) {
					continue;
				}
				$type = $is_virtual ? $instance->evt_ety_event_type_id : $instance->get('evt_ety_event_type_id');
				// One with no type is of no type asked for, as in the query above.
				if ($required_type !== null && (!$type || (int)$type !== $required_type)) {
					continue;
				}
				if ($is_virtual) {
					$instance->_picture_link = $parent_pic;
				}
				$all_events[] = $instance;
			}
		}

		// 3. Sort by start time
		usort($all_events, function($a, $b) {
			$a_virtual = is_object($a) && isset($a->is_virtual) && $a->is_virtual;
			$b_virtual = is_object($b) && isset($b->is_virtual) && $b->is_virtual;
			$a_time = $a_virtual ? $a->evt_start_time : $a->get('evt_start_time');
			$b_time = $b_virtual ? $b->evt_start_time : $b->get('evt_start_time');
			return strcmp((string)$a_time, (string)$b_time); // an event with no start time sorts first
		});

		// 4. Apply limit
		if ($limit) {
			$all_events = array_slice($all_events, 0, $limit);
		}

		return $all_events;
	}

}

?>
