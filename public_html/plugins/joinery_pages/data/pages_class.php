<?php
/**
 * Page: a page an admin writes, at /{page area word}/{pag_link}, built from
 * blocks (PageContent) placed by pag_component_layout.
 *
 * @version 2.0.0 - in the Joinery Pages plugin; the page address is the page area's
 */

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));

require_once(PathHelper::getIncludePath('data/content_versions_class.php'));

class PageException extends SystemBaseException {}

class Page extends SystemBase {	public static $prefix = 'pag';
	public static $tablename = 'pag_pages';
	public static $access_class = 'content';
	public static $pkey_column = 'pag_page_id';

	// REST CRUD exposure (Layer 1). Public catalog content (Bucket A): readable,
	// writable, and world-readable; writes inherit the deny-by-default scope.
	public static $api_readable = true;
	public static $api_writable = true;
	public static $api_public_read = true;
	public static $public_area_settings = array('page_contents_active');

	/** The row its page shows a visitor (PublicRows). */
	public function is_public_row(): bool {
		return (bool)$this->get('pag_published_time') && !$this->get('pag_delete_time');
	}

	/** What its listing passes the collection (PublicRows). */
	public static function public_list_options(): array {
		return array('published' => TRUE, 'deleted' => FALSE);
	}

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner: a member reads the rows the site shows (PublicRows)
	public static $ai_description     = 'Pages on the public site.';
	public static $ai_excluded_fields = [];
	// A page lives at /{page area word}/{pag_link}: /page/about.
	public static $url_area = array('joinery_pages', 'page', '');

	public static $ab_testable = true;
	public static $ab_testable_fields = array('pag_title', 'pag_component_layout');

	// Content packs (content_pack_feature.md): a page is found by its link.
	// Its blocks are refs in the layout; each block is a PageContent entry.
	public static $content_pack_keys = [['pag_link']];

	/**
	 * The pages the sitemap and SEO inventory list: published and not deleted,
	 * while pages are switched on, the same rule page_logic applies before
	 * showing one.
	 */
	public static function seo_public_records(): array {
		return SeoPageMetadata::public_link_records('Page', 'pag_published_time IS NOT NULL', array('page_contents_active'));
	}
	public static $content_pack_fields = ['pag_title', 'pag_template', 'pag_component_layout', 'pag_published_time'];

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
	// A template must exist on the site; none is a page without one.
	public static $test_fixture = array('values' => array('pag_template' => null), 'formats' => array('pag_link' => 'slug'));

	public static $field_specifications = array(
	    'pag_page_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'pag_title' => array('type'=>'varchar(255)'),
	    'pag_link' => array('type'=>'varchar(255)'),
		    'pag_usr_user_id' => array('type'=>'int4'),
	    'pag_published_time' => array('type'=>'timestamp(6)'),
	    'pag_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'pag_fil_file_id' => array('type'=>'int4'),
	    'pag_delete_time' => array('type'=>'timestamp(6)'),
	    'pag_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	    'pag_tier_public_after_hours' => array('type'=>'int4', 'is_nullable'=>true),
	    'pag_component_layout' => array('type'=>'json', 'is_nullable'=>true),
	    'pag_template' => array('type'=>'varchar(128)', 'is_nullable'=>true),
	);

	protected static $foreign_key_actions = [
		'pag_fil_file_id' => ['action' => 'null'],
		'pag_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED]
	];

/**
	 * A/B testing: URLs to invalidate from the static cache when this page's
	 * test lifecycle changes state. Scoped per-page so activation/pause/crown
	 * don't wipe unrelated cached pages.
	 */
	function get_tested_cache_urls() {
		$url = $this->get_url();
		return $url ? [$url] : [];
	}

	/**
	 * Get typed component-layout array. Tolerates both raw JSON strings
	 * (fresh-loaded rows) and already-decoded arrays (after a set()).
	 *
	 * @return array Ordered list of pac_page_content_id values, empty if unset
	 */
	function get_component_layout() {
		$layout = $this->get_json_decoded('pag_component_layout');
		return is_array($layout) ? $layout : [];
	}

	function get_filled_content() {
		$layout = $this->get_component_layout();

		if (empty($layout)) {
			return '';
		}

		require_once(PathHelper::getIncludePath('includes/ComponentRenderer.php'));

		$dblink = DbConnector::get_instance()->get_db_link();
		$placeholders = implode(',', array_fill(0, count($layout), '?'));
		$sql = 'SELECT * FROM pac_page_contents
				WHERE pac_page_content_id IN (' . $placeholders . ')
				  AND pac_delete_time IS NULL';
		$q = $dblink->prepare($sql);
		$q->execute(array_map('intval', $layout));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);

		$fields = array_keys(PageContent::$field_specifications);
		$by_id = [];
		foreach ($rows as $row) {
			$component = new PageContent($row['pac_page_content_id']);
			$component->load_from_data($row, $fields);
			$by_id[(int)$row['pac_page_content_id']] = $component;
		}

		$output = '';
		foreach ($layout as $pac_id) {
			$pac_id = (int)$pac_id;
			if (isset($by_id[$pac_id])) {
				$output .= ComponentRenderer::render_component($by_id[$pac_id]);
			}
		}
		return $output;
	}
	
	/**
	 * Get picture URL for display
	 *
	 * @param string $size_key Image size key (default 'original')
	 * @return string|false URL or false if no picture
	 */
	function get_picture_link($size_key='original'){
		if($this->get('pag_fil_file_id')){
			require_once(PathHelper::getIncludePath('data/files_class.php'));
			$file = new File($this->get('pag_fil_file_id'), TRUE);
			return $file->get_url($size_key, 'full');
		}
		return false;
	}

	/**
	 * Set a photo as the primary photo for this page
	 *
	 * @param int $photo_id EntityPhoto ID to set as primary
	 */
	function set_primary_photo($photo_id) {
		// Only one of this page's own photos (EntityPhoto::fileOfPhotoFor()).
		$this->set('pag_fil_file_id', EntityPhoto::fileOfPhotoFor($photo_id, 'page', $this->key));
		$this->save();
	}

	/**
	 * Clear the primary photo for this page
	 */
	function clear_primary_photo() {
		$this->set('pag_fil_file_id', NULL);
		$this->save();
	}

	/**
	 * Get all photos for this page
	 *
	 * @return MultiEntityPhoto
	 */
	function get_photos() {
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'page', 'entity_id' => $this->key, 'deleted' => false],
			['eph_sort_order' => 'ASC']
		);
		$photos->load();
		return $photos;
	}

	function get_primary_photo() {
		$file_id = $this->get('pag_fil_file_id');
		if (!$file_id) return null;
		require_once(PathHelper::getIncludePath('data/entity_photos_class.php'));
		$photos = new MultiEntityPhoto(
			['entity_type' => 'page', 'entity_id' => $this->key, 'file_id' => $file_id, 'deleted' => false],
			[], 1
		);
		$photos->load();
		return $photos->count() > 0 ? $photos->get(0) : null;
	}

	/**
	 * The page form's rules for the link and the template, here so every
	 * writer (the API, a content pack) meets them. Each checks a value only
	 * when this save changes it, so a stored row that predates a rule still
	 * saves untouched.
	 */
	function prepare() {

		$link = (string)$this->get('pag_link');
		if ($link !== '' && $this->value_changes('pag_link') && $link !== SystemBase::slug_form($link)) {
			throw new SystemDisplayableError('A page link may hold only lower-case letters, digits and single dashes, like "'
				. SystemBase::slug_form($link) . '".');
		}

		// A template is a view named page_..., required by views/page.php.
		$template = (string)$this->get('pag_template');
		if ($template !== '' && $this->value_changes('pag_template')
			&& (!preg_match('/^page_[a-z0-9_]+$/', $template)
				|| !PathHelper::getThemeFilePath($template . '.php', 'views', 'system', NULL, NULL, false, false))) {
			throw new SystemDisplayableError('There is no page template called "' . $template . '" on this site. '
				. 'A template is a view named page_... in the theme, a plugin or the core views.');
		}
	}

	function save($debug=false) {

		//CHECK FOR DUPLICATES
		if($this->check_for_duplicate('pag_link')){
			throw new SystemAuthenticationError(
					'This page link is a duplicate.');
		}

		if ($this->key) {
			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(ContentVersion::TYPE_PAGE, $this->key, $this->get_filled_content(), $this->access_stored('pag_title'), $this->access_stored('pag_title'));
		}

		parent::save($debug);

		// The save above clears /page/{link}; the home page may show it too.
		$this->invalidate_home_copy();
	}

	/**
	 * Clear every cached copy of this page: /page/{link}, and / when the
	 * alternate_homepage setting shows this page there. A block's save calls
	 * it for each page the block is on.
	 */
	function invalidate_cached_copies() {
		if (!class_exists('StaticPageCache')) {
			return;
		}
		$url = $this->get_url();
		if ($url) {
			StaticPageCache::invalidateUrl($url);
		}
		$this->invalidate_home_copy();
	}

	private function invalidate_home_copy() {
		$link = (string)$this->get('pag_link');
		if ($link !== '' && class_exists('StaticPageCache')
			&& rtrim((string)Globalvars::get_instance()->get_setting('alternate_homepage'), '/') === (string)$this->get_url()) {
			StaticPageCache::invalidateUrl('/');
		}
	}

}

class MultiPage extends SystemMultiBase {
	protected static $model_class = 'Page';

	function get_dropdown_array($include_new=FALSE) {
		$items = array();
		foreach($this as $entry) {
			$option_display = $entry->get('pag_title');
			$items[$entry->key] = $option_display;
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	function get_dropdown_array_link($include_new=FALSE) {
		$items = array();
		foreach($this as $page) {
			$items[$page->get_url()] = $page->get('pag_title');
		}
		if ($include_new) {
			$items['new'] = 'Enter New Below';
		}
		return $items;

	}

	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = [];

		if (isset($this->options['link'])) {
			$filters['pag_link'] = [$this->options['link'], PDO::PARAM_STR];
		}

		if (isset($this->options['has_link'])) {
			$filters['pag_link'] = "IS NOT NULL AND pag_link != ''";
		}


		if (isset($this->options['published'])) {
			$filters['pag_published_time'] = $this->options['published'] ? "IS NOT NULL" : "IS NULL";
		}

		return $this->_get_resultsv2('pag_pages', $filters, $this->order_by, $only_count, $debug);
	}

	// CHANGED: Updated load method

	// NEW: Added count_all method
}

?>
