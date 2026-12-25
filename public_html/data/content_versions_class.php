<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class ContentVersionException extends SystemBaseException {}

/**
 * ContentVersion — one saved edit of an entity (post, page, template, event,
 * location, item, agent file), keyed by cvn_type + cvn_foreign_key_id and
 * chained through cvn_previous_version_id / cvn_next_version_id.
 *
 * @version 1.6 - a version can hold its record's subject line (cvn_subject): an email template's was lost by every edit
 * @version 1.5 - type_of() reads a kind by its name, and delete_kind() deletes every version of one kind (a plugin's uninstall)
 * @version 1.4 - delete_with(): a record deleted for good takes its versions along; they kept its text (B606)
 * @version 1.3 - show_in_record(): an edit form shows a loaded version (the pages read it and then showed the live record)
 * @version 1.2 - foreign_key_id NULL (an unsaved record) matches no versions instead of every record's
 * @version 1.1 - prefix cvn, table cvn_content_versions: cnv is Conversation's alone
 *   (specs/implemented/shared_prefix_content_version.md)
 */
class ContentVersion extends SystemBase {
	public static $prefix = 'cvn';
	public static $tablename = 'cvn_content_versions';
	public static $access_class = 'content';
	public static $owner_column = false;
	public static $pkey_column = 'cvn_content_version_id';

	protected static $foreign_key_actions = array(
		'cvn_usr_user_id' => array('action' => 'set_value', 'value' => User::USER_DELETED),
	);

	const TYPE_POST = 1;
	const TYPE_PAGE_CONTENT = 2;
	const TYPE_EMAIL = 3;
	const TYPE_EMAIL_TEMPLATE = 4;
	const TYPE_EVENT = 5;
	const TYPE_PAGE = 6;
	const TYPE_LOCATION = 7;
	const TYPE_ITEM = 8;
	const TYPE_AGENT_FILE = 9;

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
	    'cvn_content_version_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'cvn_title' => array('type'=>'varchar(255)'),
	    'cvn_usr_user_id' => array('type'=>'int4'),
	    'cvn_description' => array('type'=>'varchar(255)'),
	    // The subject line, for a kind that has one; NULL where none was recorded.
	    'cvn_subject' => array('type'=>'varchar(255)'),
	    'cvn_type' => array('type'=>'varchar(255)'),
	    'cvn_foreign_key_id' => array('type'=>'int4', 'required'=>true),
	    'cvn_next_version_id' => array('type'=>'int4'),
	    'cvn_previous_version_id' => array('type'=>'int4'),
	    'cvn_content' => array('type'=>'text'),
	    'cvn_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'cvn_delete_time' => array('type'=>'timestamp(6)'),
	);

function get_previous_version(){
		if($this->get('cvn_previous_version_id')){
			return new ContentVersion($this->get('cvn_previous_version_id'), TRUE);
		}
		else{
			return false;
		}
	}

	function get_next_version(){
		if($this->get('cvn_next_version_id')){
			return new ContentVersion($this->get('cvn_next_version_id'), TRUE);
		}
		else{
			return false;
		}
	}	
	
	const MAX_VERSIONS_PER_ITEM = 100;

	/**
	 * Show a saved version in an edit form: put its content (and title and
	 * subject, when given a column for them) onto $record in memory, so a form
	 * built from the record shows that version. Nothing is saved until the
	 * editor submits. A version that holds no subject leaves the record's.
	 * A version of another record, or of another kind, is ignored.
	 * Returns the version shown, or NULL.
	 */
	static function show_in_record($version_id, SystemBase $record, $type, $content_column, $title_column = NULL, $subject_column = NULL) {
		if (!$version_id || !$record->key) {
			return NULL;
		}
		$version = new ContentVersion($version_id, TRUE);
		if (!$version->key || (int)$version->get('cvn_type') !== (int)$type
				|| (int)$version->get('cvn_foreign_key_id') !== (int)$record->key) {
			return NULL;
		}
		if ($content_column !== NULL) {
			$record->set($content_column, $version->get('cvn_content'));
		}
		if ($title_column !== NULL && (string)$version->get('cvn_title') !== '') {
			$record->set($title_column, $version->get('cvn_title'));
		}
		if ($subject_column !== NULL && $version->get('cvn_subject') !== NULL) {
			$record->set($subject_column, $version->get('cvn_subject'));
		}
		return $version;
	}

	/**
	 * Record a version of a row being saved. Its caller's own write rule has
	 * already decided (the model asks guard_raw_write('write') first, or calls
	 * this after its save), so the version rows are that save's bookkeeping.
	 */
	static function NewVersion($type, $foreign_key_id, $content, $description=NULL, $title=NULL, $subject=NULL){
		return SystemBase::rule_checked_write(function () use ($type, $foreign_key_id, $content, $description, $title, $subject) {
			return self::write_version($type, $foreign_key_id, $content, $description, $title, $subject);
		});
	}

	private static function write_version($type, $foreign_key_id, $content, $description, $title, $subject){
		$session = SessionControl::get_instance();
		$results = new MultiContentVersion(array('type' => $type, 'foreign_key_id' => $foreign_key_id), array('content_version_id' => 'DESC'));
		$last_item = $results->first();

		if($last_item){
			$new_item = new ContentVersion(NULL);
			$new_item->set('cvn_title', $title);
			$new_item->set('cvn_description', $description);
			$new_item->set('cvn_subject', $subject);
			$new_item->set('cvn_type', $type);
			$new_item->set('cvn_content', $content);
			$new_item->set('cvn_foreign_key_id', $foreign_key_id);
			$new_item->set('cvn_previous_version_id', $last_item->key);
			if($session->get_user_id()){
				$new_item->set('cvn_usr_user_id', $session->get_user_id());
			}
			$new_item->prepare();
			$new_item->save();
			$new_item->load();

			$last_item->set('cvn_next_version_id', $new_item->key);
			$last_item->save();

		}
		else{
			$new_item = new ContentVersion(NULL);
			$new_item->set('cvn_title', $title);
			$new_item->set('cvn_description', $description);
			$new_item->set('cvn_subject', $subject);
			$new_item->set('cvn_type', $type);
			$new_item->set('cvn_content', $content);
			$new_item->set('cvn_foreign_key_id', $foreign_key_id);
			if($session->get_user_id()){
				$new_item->set('cvn_usr_user_id', $session->get_user_id());
			}
			$new_item->prepare();
			$new_item->save();
			$new_item->load();
		}

		// Prune old versions if over limit
		self::pruneOldVersions($type, $foreign_key_id);
	}

	/**
	 * Delete a record for good ($delete, which asks the record's own rule) and
	 * every version of it, as one write. Each model that saves versions deletes
	 * through this: a version holds the record's text.
	 *
	 * @return mixed what $delete returned
	 */
	static function delete_with($type, $foreign_key_id, callable $delete, $debug = false) {
		if (!$foreign_key_id || $debug) {
			return $delete();
		}
		return DbConnector::transaction(function () use ($type, $foreign_key_id, $delete) {
			$done = $delete();
			DbConnector::get_instance()->get_db_link()
				->prepare('DELETE FROM cvn_content_versions WHERE cvn_type = ? AND cvn_foreign_key_id = ?')
				->execute(array((string)$type, (int)$foreign_key_id));
			return $done;
		});
	}

	/** @var array<string,int> a test process's own kinds, beside the constants */
	private static $test_types = array();

	/** Give a test process a kind of its own, so that its versions are no real kind's. */
	static function useTypeForTest(string $kind, int $type): void {
		self::$test_types[$kind] = $type;
	}

	/**
	 * The number a kind of record is stored under, by the kind's name: 'event'
	 * is TYPE_EVENT. Null for a name that is none of them.
	 */
	static function type_of(string $kind): ?int {
		if (isset(self::$test_types[$kind])) {
			return self::$test_types[$kind];
		}
		$constant = self::class . '::TYPE_' . strtoupper($kind);
		return preg_match('/^[a-z][a-z0-9_]*$/D', $kind) && defined($constant) ? (int)constant($constant) : null;
	}

	/**
	 * Delete every version of one kind of record in one statement, as
	 * delete_with() does for one record: the records' table is going
	 * (PluginSharedRows).
	 *
	 * @return int how many were deleted
	 */
	static function delete_kind(string $kind): int {
		$type = self::type_of($kind);
		if ($type === null) {
			throw new ContentVersionException("No kind of record named '" . $kind . "' has saved versions.");
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM cvn_content_versions WHERE cvn_type = ?');
		$q->execute(array((string)$type));
		return $q->rowCount();
	}

	/**
	 * Delete oldest versions if count exceeds MAX_VERSIONS_PER_ITEM
	 */
	static function pruneOldVersions($type, $foreign_key_id) {
		$versions = new MultiContentVersion(
			array('type' => $type, 'foreign_key_id' => $foreign_key_id),
			array('content_version_id' => 'ASC') // Oldest first
		);
		$count = $versions->count_all();

		if ($count > self::MAX_VERSIONS_PER_ITEM) {
			$to_delete = $count - self::MAX_VERSIONS_PER_ITEM;
			$versions->load();

			for ($i = 0; $i < $to_delete; $i++) {
				$old_version = $versions->get($i);
				if ($old_version) {
					// Keeping the history to its cap is the platform's bookkeeping,
					// whoever's save added the newest version.
					SystemBase::server_initiated_write(function () use ($old_version) { $old_version->permanent_delete(); });
				}
			}
		}
	}

	function permanent_delete($debug=false){
		DbConnector::transaction(function () {
			$next_version = $this->get_next_version();
			$previous_version = $this->get_previous_version();

			if($next_version && $previous_version){
				$next_version->set('cvn_previous_version_id', $previous_version->key);
				$next_version->save();

				$previous_version->set('cvn_next_version_id', $next_version->key);
				$previous_version->save();			
			}
			else if($previous_version){
				$previous_version->set('cvn_next_version_id', NULL);
				$previous_version->save();	
			}
			else if($next_version){
				$next_version->set('cvn_previous_version_id', NULL);
				$next_version->save();	
			}

			parent::permanent_delete();
		});

		return true;
	}

}

class MultiContentVersion extends SystemMultiBase {
	protected static $model_class = 'ContentVersion';

	function get_dropdown_array($session, $include_new=FALSE) {
		$items = array();
		foreach($this as $content_version) {
			if($content_version->get('cvn_description')){
				$items[$content_version->key] = $content_version->get('cvn_description'). ' - ' .  $content_version->get_local('cvn_create_time');
			}
			else{
				$items[$content_version->key] = $content_version->get_local('cvn_create_time');
			}
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];

        if (isset($this->options['user_id'])) {
            $filters['cvn_usr_user_id'] = [$this->options['user_id'], PDO::PARAM_INT];
        }
        
        if (isset($this->options['type'])) {
            $filters['cvn_type'] = [$this->options['type'], PDO::PARAM_INT];
        }

        // A NULL record id is a record not saved yet: it has no versions, so it
        // matches none, never every record's.
        if (array_key_exists('foreign_key_id', $this->options)) {
            $filters['cvn_foreign_key_id'] = [$this->options['foreign_key_id'], PDO::PARAM_INT];
        }

        return $this->_get_resultsv2('cvn_content_versions', $filters, $this->order_by, $only_count, $debug);
    }

}

?>
