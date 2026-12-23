<?php

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));

class EventRegistrantException extends SystemBaseException {}
class DisplayableEventRegistrantException extends EventRegistrantException implements DisplayableErrorMessage {}
class DisplayablePermanentEventRegistrantException extends EventRegistrantException implements DisplayablePermanentErrorMessage {}

/*
class EventRegistrantUnviewableDisplayException extends EventRegistrantException implements CustomErrorPage {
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

class EventRegistrant extends SystemBase {	public static $prefix = 'evr';

	public static $tablename = 'evr_event_registrants';
	public static $access_class = 'personal';
	public static $pkey_column = 'evr_event_registrant_id';

	// REST CRUD exposure (Layer 1). User-owned (Bucket B): readable + writable
	// under the deny-by-default owner-or-staff row scope.
	public static $api_readable = true;
	public static $api_writable = true;
	// Derived keys export_as_array() injects that may leave over the API (fail-closed allowlist).
	public static $api_derived_fields = array('key');

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_description     = 'The user\'s registrations for events.';
	public static $ai_excluded_fields = [];

	protected static $foreign_key_actions = [
		'evr_grp_group_id' => ['action' => 'prevent', 'message' => 'Cannot delete group - event registrations exist'],
		'evr_ord_order_id' => ['action' => 'null'],
		'evr_odi_order_item_id' => ['action' => 'null'],
		'evr_evt_event_id' => ['action' => 'permanent_delete'],
		'evr_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED]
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
	    'evr_event_registrant_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'evr_evt_event_id' => array('type'=>'int4', 'required'=>true),
	    'evr_usr_user_id' => array('type'=>'int4', 'required'=>true),
	    'evr_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'evr_ord_order_id' => array('type'=>'int4'),
	    'evr_expires_time' => array('type'=>'timestamp(6)'),
	    'evr_odi_order_item_id' => array('type'=>'int4'),
	    'evr_delete_time' => array('type'=>'timestamp(6)'),
	    'evr_grp_group_id' => array('type'=>'int4'),
	    'evr_survey_completed' => array('type'=>'bool', 'default'=>false),
	    // When the post-event survey email went out (SendPostEventSurveys sends it once).
	    'evr_survey_sent_time' => array('type'=>'timestamp(6)'),
	);

	/** A registration has no page of its own: whether a place is left stands on its event's. */
	public function kept_page_roots(): array {
		return self::area_roots('event_manager', 'events');
	}

static function check_if_registrant_exists($userid, $eventid){
		$sql = 'SELECT * FROM evr_event_registrants WHERE evr_usr_user_id = ? AND evr_evt_event_id = ?';

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
			
		try {
			$q = $dblink->prepare($sql);
			$q->bindValue(1, $userid, PDO::PARAM_INT);
			$q->bindValue(2, $eventid, PDO::PARAM_INT);
			$q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch (PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		if ($q->rowCount()) {
			$event_registrant = new EventRegistrant($q->fetch()->evr_event_registrant_id, TRUE);
			return $event_registrant;
		}	
		else{
			return FALSE;
		}
	}

	/** Whether this registration's timed access has passed: it holds no place. */
	public function has_run_out(): bool {
		$until = (string)$this->get('evr_expires_time');
		return $until !== '' && $until < gmdate('Y-m-d H:i:s');
	}

	/**
	 * End this registration and free its place: a person withdrawing, or the
	 * refund of the line that made it. Returns the payload of the
	 * event.withdrawn signal, which the caller sends once this is kept.
	 */
	public function withdraw(): array {
		$event = new Event($this->get('evr_evt_event_id'), TRUE);
		$this->remove();
		return array(
			'event_id'       => $event->key,
			'event_name'     => $event->get('evt_name'),
			'user_id'        => $this->get('evr_usr_user_id'),
			'source_user_id' => $this->get('evr_usr_user_id'),
		);
	}

	function remove(){
		$this->guard_raw_write('soft_delete');
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		
		$q = $dblink->prepare('DELETE FROM evr_event_registrants WHERE evr_event_registrant_id =?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		
		$success = $q->execute();

		$q = $dblink->prepare('UPDATE odi_order_items SET odi_evr_event_registrant_id = NULL WHERE odi_evr_event_registrant_id = ?');
		$q->bindValue(1, $this->key, PDO::PARAM_INT);
		
		$success = $q->execute();
		// A full event's page has a place to offer again.
		$this->drop_kept_pages();
		
		return $success;		
	}	

	function export_as_array($session=NULL) { 
		$output_array = parent::export_as_array();
		//$output_array['travel_text'] = $this->get_travel_text();
		return $output_array;
	}

	function save($debug=false) {
		if(!$this->key){
			$dbhelper = DbConnector::get_instance();
			$dblink = $dbhelper->get_db_link();
			//MAKE SURE NO DUPLICATES
			$sql = "SELECT COUNT(*) AS numfound FROM evr_event_registrants WHERE evr_evt_event_id=:event_registrants AND evr_usr_user_id=:user";
			$numfound = 0;
			$event_id = $this->get('evr_evt_event_id');
			$user_id = $this->get('evr_usr_user_id');
			try{
				$q = $dblink->prepare($sql);
				$q->bindParam(':event_registrants', $event_id, PDO::PARAM_INT);
				$q->bindParam(':user', $user_id, PDO::PARAM_INT);
				$q->execute();
				$numfound = (int)$q->fetchColumn();
			}
			catch(PDOException $e){
				$dbhelper->handle_query_error($e);
			}

			if($numfound){
				throw new DisplayableEventRegistrantException('You cannot register twice for the same event.');
			}
		}
		parent::save($debug);
	}

}

class MultiEventRegistrant extends SystemMultiBase {
	protected static $model_class = 'EventRegistrant';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $entry) {
			$user = new User($entry->get('evr_usr_user_id'), TRUE);
			$event = new Event($entry->get('evr_evt_event_id'), TRUE);
			$option_display = $user->display_name() . ' - ' . $event->get('evt_name');
			$items[$entry->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['event_registrant_id'])) {
            $filters['evr_event_registrant_id'] = [$this->options['event_registrant_id'], PDO::PARAM_INT];
        }

        if (isset($this->options['event_id'])) {
            $filters['evr_evt_event_id'] = [$this->options['event_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['user_id'])) {
            $filters['evr_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }
        

        if (isset($this->options['expired'])) {
            if($this->options['expired'] == true){
                $filters['evr_expires_time'] = "< now()";
            }
            else{
                // Need parentheses to ensure proper precedence when combined with AND
                $filters['(evr_expires_time'] = ">= now() OR evr_expires_time IS NULL)";
            }
        }

        return $this->_get_resultsv2('evr_event_registrants', $filters, $this->order_by, $only_count, $debug);
    }

}
