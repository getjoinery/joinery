<?php
/**
 * PageContent - Component Instances
 *
 * Stores component instances. Components are identified by pac_location_name (slug)
 * and rendered via ComponentRenderer. Membership on a page is expressed by
 * Page::pag_component_layout (an ordered array of pac_page_content_id values) —
 * components themselves no longer carry a parent page FK.
 *
 * @see /specs/ab_testing_framework.md
 *
 * @version 2.0.3 - the list searches: title_like, slug_like, and an any group of its options; every option of one
 *                 column holds (component_id beside components_only)
 * @version 2.0.2 - a refused block type is named by its title, with why it is off
 * @version 2.0.1 - a block saved drops the kept copies of every page
 * @version 2.0.0 - in the Joinery Pages plugin; script_check_html() (was ContentScriptCheck::component_html())
 */

// Note: DbConnector, Globalvars, SessionControl are always available - no require needed
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SingleRowAccessor.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));
require_once(PathHelper::getIncludePath('includes/Validator.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/content_versions_class.php'));

class PageContentException extends SystemBaseException {}

class PageContent extends SystemBase {
	public static $prefix = 'pac';
	public static $tablename = 'pac_page_contents';
	public static $access_class = 'content';
	public static $pkey_column = 'pac_page_content_id';

	// REST CRUD exposure (Layer 1): read and written at the content level. A
	// visitor gets a block as part of its page, never as a row.
	public static $api_readable = true;
	public static $api_writable = true;

	// AI auto-discovery (read)
	public static $ai_readable        = true;
	public static $ai_owner_field     = false; // no owner, and no public-row rule: not open to a member
	public static $ai_description     = 'Component blocks rendered on public pages.';
	public static $ai_excluded_fields = [];

	// A/B testing opt-in. pac_config is deferred for now (component-specific schema).
	public static $ab_testable = true;
	public static $ab_testable_fields = array('pac_body');

	protected static $foreign_key_actions = [
		'pac_usr_user_id' => ['action' => 'set_value', 'value' => User::USER_DELETED],
		'pac_com_component_id' => ['action' => 'prevent', 'message' => 'page content still places this component - remove it from pages first']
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
	// A component type must be an active one on the site; none is a plain block.
	public static $test_fixture = array('values' => array('pac_com_component_id' => null), 'formats' => array('pac_location_name' => 'slug'));

	public static $field_specifications = array(
		'pac_page_content_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
		'pac_com_component_id' => array('type'=>'int4'),
		'pac_location_name' => array('type'=>'varchar(255)', 'unique'=>true),
		'pac_title' => array('type'=>'varchar(255)'),
		'pac_usr_user_id' => array('type'=>'int4'),
		'pac_body' => array('type'=>'text'),
		'pac_config' => array('type'=>'json'),
		'pac_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
		'pac_delete_time' => array('type'=>'timestamp(6)'),
		'pac_max_width' => array('type'=>'varchar(50)', 'is_nullable'=>true),
		'pac_max_height' => array('type'=>'varchar(50)', 'is_nullable'=>true),
		'pac_vertical_margin' => array('type'=>'varchar(20)', 'is_nullable'=>true),
		'pac_tier_min_level' => array('type'=>'int4', 'is_nullable'=>true),
	);

	public static $json_vars = array('pac_config');

	// Content packs (content_pack_feature.md): a block is found by its slug.
	// Its type is a ref to a "find" entry for the Component; pac_config is
	// written with {"merge": {...}}, one key at a time.
	public static $content_pack_keys = [['pac_location_name']];
	public static $content_pack_fields = ['pac_title', 'pac_com_component_id', 'pac_config'];

	/**
	 * Get component by slug (location_name)
	 *
	 * @param string $slug The component slug
	 * @return PageContent|null The component or null if not found
	 */
	/**
	 * Every string in this block's stored body and config, joined, for
	 * ContentScriptCheck::problems(). The config is JSON whose text fields may
	 * hold HTML.
	 */
	public function script_check_html(): string {
		$parts = array((string)$this->get('pac_body'));
		$config = $this->get('pac_config');
		if (is_string($config)) {
			$config = json_decode($config, true);
		}
		if (is_array($config)) {
			array_walk_recursive($config, function ($v) use (&$parts) {
				if (is_string($v) && strpos($v, '<') !== false) $parts[] = $v;
			});
		}
		return implode("\n", $parts);
	}

	public static function get_by_slug($slug) {
		return static::GetByColumn('pac_location_name', $slug);
	}

	/**
	 * Check if this is a component (has component type) vs legacy content
	 *
	 * @return bool True if this is a component instance
	 */
	public function is_component() {
		return !empty($this->get('pac_com_component_id'));
	}

	/**
	 * Get the component type definition
	 *
	 * @return Component|null The component type or null if not a component
	 */
	public function get_component_type() {
		if (!$this->is_component()) {
			return null;
		}
		require_once(PathHelper::getIncludePath('data/components_class.php'));
		$component = new Component($this->get('pac_com_component_id'), true);
		if ($component->key) {
			return $component;
		}
		return null;
	}

	/**
	 * Get config as array
	 *
	 * @return array Configuration array
	 */
	public function get_config() {
		$config = $this->get('pac_config');
		if (is_string($config)) {
			return json_decode($config, true) ?: array();
		}
		return $config ?: array();
	}

	/**
	 * Set config from array
	 *
	 * @param array $config Configuration array
	 */
	public function set_config($config) {
		$this->set('pac_config', $config);
	}

	/**
	 * Check if component is visible (not deleted)
	 *
	 * @return bool True if visible
	 */
	public function is_visible() {
		return !$this->get('pac_delete_time');
	}

	/**
	 * A/B testing: every page that includes this component in its
	 * pag_component_layout. Used by the admin panel's shared-entity
	 * disclosure to warn admins that a test here will affect multiple pages.
	 *
	 * @param int|null $exclude_page_id Page id to omit from the result (e.g. the
	 *                                  page currently being deleted, so its own
	 *                                  exclusive components aren't counted as shared).
	 * @return array [ ['label' => Page title, 'url' => deep-link], ... ]
	 */
	function get_test_contexts($exclude_page_id = NULL) {
		if (!$this->key) return [];
		$dblink = DbConnector::get_instance()->get_db_link();
		try {
			$sql = "SELECT pag_page_id, pag_title
					  FROM pag_pages
					 WHERE pag_component_layout IS NOT NULL
					   AND pag_component_layout::jsonb @> to_jsonb(?::int)
					   AND pag_delete_time IS NULL";
			$params = [(int)$this->key];
			if ($exclude_page_id !== NULL) {
				$sql .= " AND pag_page_id <> ?";
				$params[] = (int)$exclude_page_id;
			}
			$sql .= " ORDER BY pag_title ASC";
			$q = $dblink->prepare($sql);
			$q->execute($params);
			$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		} catch (\Throwable $e) {
			error_log('PageContent::get_test_contexts error: ' . $e->getMessage());
			return [];
		}
		$out = [];
		foreach ($rows as $row) {
			$out[] = [
				'label' => $row['pag_title'],
				'url'   => '/plugins/joinery_pages/admin/admin_page?pag_page_id=' . (int)$row['pag_page_id'],
			];
		}
		return $out;
	}

	/**
	 * Get visible body content.
	 *
	 * @return string Content body or empty string if deleted
	 */
	function get_content() {
		if (!$this->get('pac_delete_time')) {
			return $this->get('pac_body');
		}
		return '';
	}

	function save($debug = false) {
		if ($this->key) {
			// SAVE THE OLD VERSION IN THE CONTENT_VERSION TABLE
			// pac_config comes back decoded (an array); the version table holds text,
			// and the component edit page json_decodes it when loading a version.
			// The version keeps the block as it was before this save, so loading
			// it restores the earlier content.
			$config = $this->access_stored('pac_config');
			if (is_string($config) && $config !== '') {
				$decoded = json_decode($config, true);
				$config = is_array($decoded) ? $decoded : $config;
			}
			if (is_array($config)) {
				$config = $config ? json_encode($config) : null;
			}
			$version_content = $config ?: $this->access_stored('pac_body');

			// This save's own rule first: the version below is its bookkeeping.
			$this->guard_raw_write('write');
			ContentVersion::NewVersion(
				ContentVersion::TYPE_PAGE_CONTENT,
				$this->key,
				$version_content,
				$this->access_stored('pac_title'),
				$this->access_stored('pac_title')
			);
		}

		parent::save($debug);

		// Each page showing this block is cached with it; a page's own save
		// clears only that page.
		$this->invalidate_placing_pages();
	}

	/** Its saved versions go with it. */
	function permanent_delete($debug = false) {
		return ContentVersion::delete_with(ContentVersion::TYPE_PAGE_CONTENT, $this->key, function () use ($debug) { return parent::permanent_delete($debug); }, $debug);
	}

	/**
	 * The block form's rules for the slug and the type, here so every writer
	 * (the API, a content pack) meets them. Each checks a value only when this
	 * save changes it, so a stored row that predates a rule still saves.
	 */
	function prepare() {

		$slug = (string)$this->get('pac_location_name');
		if ($slug !== '' && $this->value_changes('pac_location_name') && $slug !== $this->generate_slug($slug)) {
			throw new SystemDisplayableError('A component slug may hold only lower-case letters, digits and single dashes, like "'
				. $this->generate_slug($slug) . '".');
		}

		$type_id = $this->get('pac_com_component_id');
		if ($type_id && $this->value_changes('pac_com_component_id')) {
			$type = new Component((int)$type_id, TRUE);
			if (!$type->key || $type->get('com_delete_time') || !$type->get('com_is_active')) {
				$named = $type->key ? '"' . $type->get('com_title') . '"' : '#' . (int)$type_id;
				throw new SystemDisplayableError('The component type ' . $named . ' is not active on this site: its files are missing, or it does not fit the active theme. If its files were just added, press Sync with Filesystem on the Plugins page.');
			}
		}
	}

	/** When a live page's layout holds this block, drop the pages' kept copies. */
	private function invalidate_placing_pages() {
		if (!$this->key) {
			return;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT pag_page_id FROM pag_pages
			  WHERE pag_component_layout IS NOT NULL
			    AND pag_component_layout::jsonb @> to_jsonb(?::int)
			    AND pag_delete_time IS NULL
			  LIMIT 1");
		$q->execute(array((int)$this->key));
		if ($q->fetchColumn() !== false) {
			(new Page(NULL))->drop_kept_pages();
		}
	}

	/**
	 * Generate a URL-safe slug from a string
	 *
	 * @param string $input Input string
	 * @return string URL-safe slug
	 */
	public function generate_slug($input) {
		$slug = strtolower($input);
		$slug = preg_replace('/[^a-z0-9\-]/', '-', $slug);
		$slug = preg_replace('/-+/', '-', $slug);
		$slug = trim($slug, '-');
		return $slug;
	}
}

class MultiPageContent extends SystemMultiBase {
	protected static $model_class = 'PageContent';

	/**
	 * 'any' => [option => value, ...] takes this collection's own options as
	 * terms of which at least one must match (a search over title and slug),
	 * beside every option given outside it.
	 */
	protected function getMultiResults($only_count = false, $debug = false) {
		$filters = $this->option_filters();
		$any = $this->any_option_filters('pac_page_contents', $this->options['any'] ?? null, function () {
			return $this->option_filters();
		});
		return $this->_get_resultsv2('pac_page_contents', $filters, $this->order_by, $only_count, $debug, $any);
	}

	/** What $this->options asks for, as a list of [column, condition] pairs. */
	private function option_filters() {
		$filters = array();

		if (isset($this->options['user_id'])) {
			$filters[] = ['pac_usr_user_id', [$this->options['user_id'], PDO::PARAM_INT]];
		}

		// Filter by component type
		if (isset($this->options['component_id'])) {
			$filters[] = ['pac_com_component_id', [$this->options['component_id'], PDO::PARAM_INT]];
		}

		// Filter for components only (has component type)
		if (isset($this->options['components_only']) && $this->options['components_only']) {
			$filters[] = ['pac_com_component_id', "IS NOT NULL"];
		}

		// Filter by slug
		if (isset($this->options['slug'])) {
			$filters[] = ['pac_location_name', [$this->options['slug'], PDO::PARAM_STR]];
		}

		// Part of a slug or of a title
		if (isset($this->options['slug_like'])) {
			$filters[] = ['pac_location_name', SqlCondition::bind('ILIKE ?', '%' . $this->options['slug_like'] . '%')];
		}
		if (isset($this->options['title_like'])) {
			$filters[] = ['pac_title', SqlCondition::bind('ILIKE ?', '%' . $this->options['title_like'] . '%')];
		}

		return $filters;
	}

	/**
	 * Get dropdown array for select fields
	 *
	 * @param bool $include_empty Include empty option at start
	 * @return array Associative array of id => title
	 */
	public function get_dropdown_array($include_empty = false) {
		$items = array();
		if ($include_empty) {
			$items[''] = '-- Select Component --';
		}
		foreach ($this as $content) {
			$title = $content->get('pac_title') ?: $content->get('pac_location_name');
			$items[$content->key] = $title;
		}
		return $items;
	}
}

?>
