<?php

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

class LocationException extends SystemBaseException {}

class Location extends SystemBase {	public static $prefix = 'loc';
	public static $tablename = 'loc_locations';
	public static $access_class = 'content';
	public static $pkey_column = 'loc_location_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('events_active');

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('loc_is_published') && !$this->get('loc_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('published' => TRUE, 'deleted' => FALSE);
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Venues where events take place.';
	public static $ai_excluded_fields = [];
	// A location's page is /{events word}/location/{loc_link} (plugin.json "areas").
	public static $url_area = array('event_manager', 'events', 'location');

	protected static $foreign_key_actions = [
		'loc_fil_file_id' => ['action' => 'null'],
	];

	/**
	 * The locations the sitemap and SEO inventory list: published and not deleted, while events are switched on (the route's setting).
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Location', 'loc_is_published = TRUE', array('events_active'));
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
	    'loc_location_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'loc_name' => array('type'=>'varchar(255)', 'required'=>true),
	    'loc_link' => array('type'=>'varchar(255)', 'required'=>true),
	    'loc_address' => array('type'=>'varchar(255)'),
	    'loc_website' => array('type'=>'varchar(255)'),
	    'loc_description' => array('type'=>'text'),
	    'loc_short_description' => array('type'=>'varchar(255)'),
	    'loc_fil_file_id' => array('type'=>'int4'),
	    'loc_is_published' => array('type'=>'bool'),
	    'loc_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'loc_delete_time' => array('type'=>'timestamp(6)'),
	);

	function save($debug=false) {
		if ($this->key) {
			//SAVE THE OLD VERSION IN THE CONTENT_VERSION TABLE
			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(ContentVersion::TYPE_LOCATION, $this->key, $this->access_stored('loc_description'), $this->access_stored('loc_name'), $this->access_stored('loc_name'));
		}
		parent::save($debug);
	}

	/** Its saved versions go with it. */
	function permanent_delete($debug = false) {
		return EntityPhoto::delete_with('location', $this->key, function () use ($debug) {
			return ContentVersion::delete_with(ContentVersion::TYPE_LOCATION, $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
		}, $debug);
	}

	// ===== Entity Photo Methods =====

	/**
	 * Set a photo as the primary photo for this location
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this location's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('loc_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'location', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this location
	 */
	function clear_primary_photo() {
		$this->set('loc_fil_file_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this location
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'location', 'entity_id' => $this->key, 'deleted' => false],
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
		$file_id = $this->get('loc_fil_file_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'location', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'original')
	 * @return string|false URL or false if no picture
	 */
	function get_picture_link($size_key = 'original') {
		$file_id = $this->get('loc_fil_file_id');
		if (!$file_id) {
			return false;
		}
		$file = new File($file_id, TRUE);
		return $file->get_url($size_key, 'full');
	}

}

class MultiLocation extends SystemMultiBase {
	protected static $model_class = 'Location';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $location) {
			$items[$location->key] = $location->get('loc_name');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['link'])) {
			$filters['loc_link'] = [$this->options['link'], PDO::PARAM_STR];
		}

		if (isset($this->options['published'])) {
			$filters['loc_is_published'] = $this->options['published'] ? "= TRUE" : "= FALSE";
		}


		return $this->_get_resultsv2('loc_locations', $filters, $this->order_by, $only_count, $debug);
	}

}

?>
