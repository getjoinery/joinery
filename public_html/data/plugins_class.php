<?php
require_once(__DIR__ . '/../includes/PathHelper.php');

require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

class PluginException extends SystemBaseException {}
class PluginNotSentException extends PluginException {};

/**
 * Plugin — a plugin's database row.
 *
 * @version 1.18 - files_missing_of(): the plugin whose files one that requires it waits for
 * @version 1.17 - was_installed(): whether the plugin made anything here
 * @version 1.16 - files_missing_since(): a plugin sync() switched off because its files were missing
 * @version 1.15 - plg_last_ids: the highest numbers an uninstalled plugin's records had, for its next install to go on from
 * @version 1.14 - removal_finished(): root has removed an uninstalled plugin's files, so files here since were put back
 * @version 1.13 - the update time is stamped on every save (stamp_on_save)
 * @version 1.11 - get_all_plugins_with_status() carries each plugin's uses list and the plugin it extends
 * @version 1.10 - the collection lists by the built-in query; it writes none of its own
 * @version 1.9 - plg_install_id: one id per install of the plugin, kept while it stays installed and replaced
 *               by the next install after an uninstall (PluginInstallIdentity, spec plugin_install_identity)
 * @version 1.8 - the list reads a not-yet-installed sandboxed plugin's manifest for its name, description and version
 * @version 1.7 - get_plugin_metadata() reads a sandboxed plugin's manifest.json (SandboxPluginManager)
 * @version 1.6 - get_status_badge() no longer asks plg_status whether a plugin is active: a row left at
 *               'active' that is switched off reaches the default branch, which says Inactive from is_active()
 * @version 1.5 - get_status_badge() says Active or Inactive from plg_active (is_active()), as the row's actions
 *               do; a plugin left at plg_status 'inactive' by a failed install and a repair read Inactive while it ran
 * @version 1.4 - is_active() reads plg_active, the flag the loaders read; plg_status can say stale
 *                while the plugin runs
 * @version 1.3 - save() forgets PluginHelper's per-request active set
 * @version 1.2 - the `uninstalled` status: uninstall keeps the row as the record
 *                (plg_uninstalled_time) while root removes the files
 *                (specs/post_release_fleet_defects.md B1)
 * @version 1.1 - plg_trust records who built the installed files (specs/package_signing.md WP3)
 */
class Plugin extends SystemBase {
	/** The status uninstall leaves behind (see plg_status). */
	const STATUS_UNINSTALLED = 'uninstalled';

	public static $prefix = 'plg';
	public static $tablename = 'plg_plugins';
	public static $access_class = 'config';
	public static $write_permission = 10;
	public static $pkey_column = 'plg_plugin_id';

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
	    'plg_plugin_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
	    'plg_name' => array('type'=>'varchar(128)', 'required'=>true, 'unique'=>true),
	    'plg_activated_time' => array('type'=>'timestamp(6)'),
	    'plg_active' => array('type'=>'int4', 'is_nullable'=>true),
	    'plg_installed_time' => array('type'=>'timestamp(6)'),
	    'plg_last_activated_time' => array('type'=>'timestamp(6)'),
	    'plg_last_deactivated_time' => array('type'=>'timestamp(6)'),
	    // active | inactive | error | stale | uninstalled. `uninstalled` is the
	    // record uninstall leaves: data gone, row kept, files removed by root
	    // (RootRequest 'remove_plugin'); the one action on it is Install.
	    'plg_status' => array('type'=>'varchar(20)'),
	    'plg_uninstalled_time' => array('type'=>'timestamp(6)', 'is_nullable'=>true),
	    'plg_install_error' => array('type'=>'text'),
	    'plg_metadata' => array('type'=>'text'),
	    'plg_receives_upgrades' => array('type'=>'bool', 'default'=>true),
	    'plg_is_system' => array('type'=>'bool', 'default'=>false),
	    // Who built the files root installed: 'signed' (our release key
	    // verified them, and the public release log where the node requires
	    // it), 'unsigned' (installed on the owner's acknowledgement of the
	    // warning), or 'unlogged' (signed by us but not in the public log;
	    // the same acknowledgement and restrictions, release_transparency D6). Set by root at install from the verdict, never by a
	    // page; NULL on a row that predates the record (specs/package_signing.md WP3).
	    // 'found' (AbstractExtensionManager::TRUST_FOUND) is the one value a sync
	    // writes: in the site's files, not Joinery's, acknowledged by nobody.
	    'plg_trust' => array('type'=>'varchar(16)', 'is_nullable'=>true),
	    // This install of the plugin (PluginInstallIdentity): made when install
	    // finds no row or an uninstalled one, kept through upgrades and
	    // activation, never reused. What one install leaves behind on purpose
	    // is keyed by it, and its ledger (pil_) by it, so the next install of
	    // the same name reaches neither.
	    'plg_install_id' => array('type'=>'varchar(32)', 'is_nullable'=>true),
	    // What the compatibility check knows about this plugin against the
	    // plugins it is built on (PluginCompatibilityState names the keys):
	    // the things it names that they lack, and whether the check switched
	    // it off. JSON; NULL when it fits.
	    'plg_compatibility' => array('type'=>'text', 'is_nullable'=>true),
	    // The highest number each of the plugin's sequences gave before an
	    // uninstall removed it, JSON: { "evt_events_evt_event_id_seq": 5321 }.
	    // Core's shared tables name a record by kind and number, so the next
	    // install goes on above these (PluginInstallIdentity::noteNumbers(),
	    // raiseNumbers()), which clears it. NULL when there is nothing to go on from.
	    'plg_last_ids' => array('type'=>'text', 'is_nullable'=>true),
	    'plg_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
	    'plg_update_time' => array('type'=>'timestamp(6)', 'default'=>'now()', 'stamp_on_save'=>true),
	);

	/**
	 * Check if plugin is currently active
	 * @return bool Active status
	 */
	public function is_active() {
		// plg_active is the flag every loader reads (PluginHelper's active set,
		// PluginManager::syncTables). plg_status is a lifecycle note that can
		// say 'stale' (no longer in the upgrade source's manifest) or 'error'
		// while the plugin is switched on and running, so it cannot answer.
		return (int)$this->get('plg_active') === 1;
	}
	
	/**
	 * Uninstalled: data removed, row kept as the record, files removed by root
	 * or already gone. Not an installed plugin for any list that means one.
	 * @return bool
	 */
	public function is_uninstalled() {
		return $this->get('plg_status') === self::STATUS_UNINSTALLED;
	}

	/**
	 * Whether this plugin holds anything here: it was installed or switched on,
	 * and not uninstalled since. A row a sync made for a folder it found, and
	 * one whose install was refused, never made a table or a setting.
	 * @return bool
	 */
	public function was_installed() {
		if ($this->is_active()) {
			return true;
		}
		return !$this->is_uninstalled() && !$this->get('plg_uninstalled_time')
			&& ($this->get('plg_installed_time') || $this->get('plg_last_activated_time'));
	}

	/**
	 * The root request that removes this plugin's files, recorded by
	 * PluginManager::uninstall() under a runtime key in plg_metadata (a `_`
	 * key survives sync's metadata refresh). '' when none was queued.
	 * @return string
	 */
	public function get_remove_request_id() {
		$meta = json_decode((string)$this->get('plg_metadata'), true);
		return is_array($meta) && isset($meta['_remove_request_id']) ? (string)$meta['_remove_request_id'] : '';
	}

	/**
	 * Whether this uninstalled plugin's files have been removed. Files here all
	 * the same were put back since, by someone who wants them. The row keeps the
	 * answer (PluginManager::recordFinishedRemovals()), because root keeps a
	 * request's outcome for 30 days.
	 * @return bool
	 */
	public function removal_finished() {
		if (!$this->is_uninstalled()) {
			return false;
		}
		$meta = json_decode((string)$this->get('plg_metadata'), true);
		return (is_array($meta) && !empty($meta['_removal_finished']))
			|| RootRequest::status($this->get_remove_request_id())['state'] === 'done';
	}

	/**
	 * Get plugin by plugin name
	 * @param string $plugin_name Plugin directory name
	 * @return Plugin|null
	 */
	public static function get_by_plugin_name($plugin_name) {
		$plugins = new MultiPlugin(
			array('plg_name' => $plugin_name)
		);
		$plugins->load();
		return $plugins->count() > 0 ? $plugins->get(0) : null;
	}
	
	/**
	 * Since when this plugin is off because its files were missing (UTC), or ''.
	 * PluginManager::sync() switched it off, and switches it on again once the
	 * files are back.
	 */
	public function files_missing_since(): string {
		$meta = json_decode((string)$this->get('plg_metadata'), true);
		return is_array($meta) ? (string)($meta['_files_missing_since'] ?? '') : '';
	}

	/** The plugin whose files are missing, when this one has its own and is off because it requires that one; or ''. */
	public function files_missing_of(): string {
		$meta = json_decode((string)$this->get('plg_metadata'), true);
		return is_array($meta) ? (string)($meta['_files_missing_of'] ?? '') : '';
	}

	/**
	 * Get formatted activation status for display
	 * @return string HTML badge showing status
	 */
	public function get_status_badge() {
		$status = $this->get('plg_status');
		$install_error = $this->get('plg_install_error');

		if ($install_error) {
			return '<span class="badge bg-danger">Error</span>';
		}

		// Switched on or off is plg_active, as every loader and the row's actions
		// read it; plg_status can still say 'inactive' for a plugin that runs.
		if ($status !== self::STATUS_UNINSTALLED) {
			if ($this->is_active()) {
				return '<span class="badge bg-success">Active</span>';
			}
		}

		switch ($status) {
			case 'inactive':
				return '<span class="badge bg-secondary">Inactive</span>';
			case 'installed':
				return '<span class="badge bg-info">Installed</span>';
			case 'error':
				return '<span class="badge bg-danger">Error</span>';
			case self::STATUS_UNINSTALLED:
				$when = $this->get('plg_uninstalled_time') ? ' ' . $this->get_local('plg_uninstalled_time', 'Y-m-d') : '';
				return '<span class="badge bg-secondary">Uninstalled' . htmlspecialchars($when) . '</span>';
			default:
				if ($this->is_active()) {
					return '<span class="badge bg-success">Active</span>';
				} else {
					return '<span class="badge bg-secondary">Inactive</span>';
				}
		}
	}
	
	/**
	 * Validate plugin name to prevent directory traversal
	 * @param string $plugin_name Plugin name to validate
	 * @return bool True if valid
	 */
	public static function is_valid_plugin_name($plugin_name) {
		// Only allow alphanumeric, underscore, and hyphen
		return preg_match('/^[a-zA-Z0-9_-]+$/', $plugin_name);
	}
	
	/**
	 * Check if plugin directory exists
	 * @return bool True if plugin directory exists
	 */
	public function plugin_directory_exists() {
		$plugin_name = $this->get('plg_name');
		if (!$plugin_name) {
			return false;
		}
		
		$plugin_dir = PathHelper::getIncludePath('plugins/' . $plugin_name);
		return is_dir($plugin_dir);
	}
	
	/**
	 * Get plugin metadata from plugin.json if it exists
	 * @return array|null Metadata array or null if not found
	 */
	public function get_plugin_metadata() {
		$plugin_name = $this->get('plg_name');
		if (!$plugin_name) {
			return null;
		}

		// A sandboxed plugin's metadata comes from its manifest.json.
		if (SandboxPlugins::isSandboxed((string)$plugin_name)) {
			return SandboxPluginManager::metadata((string)$plugin_name);
		}
		
		$metadata_file = PathHelper::getIncludePath('plugins/' . $plugin_name . '/plugin.json');
		if (!file_exists($metadata_file)) {
			return null;
		}
		
		$json_data = file_get_contents($metadata_file);
		$metadata = json_decode($json_data, true);
		
		// Return null if JSON is invalid
		if (json_last_error() !== JSON_ERROR_NONE) {
			return null;
		}
		
		return $metadata;
	}
	
	/**
	 * Get display name for plugin (from metadata or directory name)
	 * @return string Display name
	 */
	public function get_display_name() {
		$metadata = $this->get_plugin_metadata();
		if ($metadata && isset($metadata['name'])) {
			return $metadata['name'];
		}
		
		// Fallback to directory name
		return $this->get('plg_name');
	}
	
	/**
	 * Get description for plugin (from metadata)
	 * @return string|null Description or null if not available
	 */
	public function get_description() {
		$metadata = $this->get_plugin_metadata();
		if ($metadata && isset($metadata['description'])) {
			return $metadata['description'];
		}
		
		return null;
	}
	
	/**
	 * Get version for plugin (from metadata)
	 * @return string|null Version or null if not available
	 */
	public function get_version() {
		$metadata = $this->get_plugin_metadata();
		if ($metadata && isset($metadata['version'])) {
			return $metadata['version'];
		}
		
		return null;
	}
	
	/**
	 * Get author for plugin (from metadata)
	 * @return string|null Author or null if not available
	 */
	public function get_author() {
		$metadata = $this->get_plugin_metadata();
		if ($metadata && isset($metadata['author'])) {
			return $metadata['author'];
		}
		
		return null;
	}
	
	/**
	 * A saved row may have changed plg_active; the request-wide active set
	 * PluginHelper answers from is dropped so the next ask reads the row.
	 */
	public function save($debug = false) {
		$result = parent::save($debug);
		PluginHelper::forgetActiveSet();
		return $result;
	}

	/**
	 * Override prepare to add plugin name validation
	 */
	public function prepare() {
		$plugin_name = $this->get('plg_name');
		if ($plugin_name && !self::is_valid_plugin_name($plugin_name)) {
			throw new PluginException('Invalid plugin name: ' . $plugin_name);
		}
	}

	/**
	 * Whether this plugin accepts upgrade-payload replacement on deploy.
	 * @return bool True if the on-disk copy will be replaced from the upgrade payload
	 */
	public function receives_upgrades() {
		return (bool)$this->get('plg_receives_upgrades');
	}

	/**
	 * Load receives_upgrades from plugin.json metadata
	 */
	public function load_receives_upgrades() {
		$metadata = $this->get_plugin_metadata();
		if ($metadata && isset($metadata['receives_upgrades'])) {
			$this->set('plg_receives_upgrades', $metadata['receives_upgrades']);
		}
	}
}

class MultiPlugin extends SystemMultiBase {
	protected static $model_class = 'Plugin';

    /**
     * Get all available plugins from filesystem with their activation status
     * @return array Array of plugin data with activation info
     */
    public static function get_all_plugins_with_status() {
        $plugins_dir = PathHelper::getIncludePath('plugins');
        $plugins = array();
        
        if (!is_dir($plugins_dir)) {
            return $plugins;
        }
        
        // Get all plugin directories
        $plugin_dirs = array_diff(scandir($plugins_dir), array('.', '..'));
        
        // Load all plugin records at once for efficiency
        $all_plugins = new MultiPlugin();
        $all_plugins->load();
        
        // Create lookup array for plugins
        $plugins_lookup = array();
        foreach ($all_plugins as $plugin) {
            $plugins_lookup[$plugin->get('plg_name')] = $plugin;
        }
        
        // Process each plugin directory
        foreach ($plugin_dirs as $plugin_name) {
            $plugin_path = $plugins_dir . '/' . $plugin_name;
            
            if (!is_dir($plugin_path)) {
                continue;
            }
            
            // Skip invalid plugin names
            if (!Plugin::is_valid_plugin_name($plugin_name)) {
                continue;
            }
            
            $plugin_data = array(
                'name' => $plugin_name,
                'directory_exists' => true,
                'deprecated' => false,
                'superseded_by' => null,
                'maturity' => null,
                'audience' => array(),
                'uses' => array(),
                'extends' => null,
                'compatibility' => array(),
            );

            // Read manifest for deprecation metadata
            $metadata_file = $plugin_path . '/plugin.json';
            $metadata = null;
            if (file_exists($metadata_file)) {
                $metadata = json_decode(file_get_contents($metadata_file), true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $metadata = null;
                }
            } elseif (SandboxPlugins::isSandboxedDir($plugin_path)) {
                // A sandboxed plugin's manifest.json, in the same keys.
                $metadata = SandboxPluginManager::metadata($plugin_name);
            }

            if ($metadata) {
                $plugin_data['deprecated'] = !empty($metadata['deprecated']);
                $plugin_data['superseded_by'] = $metadata['superseded_by'] ?? null;
                $plugin_data['requires_joinery'] = $metadata['requires']['joinery'] ?? null;
                $plugin_data['maturity'] = $metadata['status'] ?? null;
                $plugin_data['audience'] = is_array($metadata['audience'] ?? null) ? $metadata['audience'] : array();
                // The plugins it reaches into, and the one it is an extension of.
                $plugin_data['uses'] = PluginRelations::uses($metadata);
                $plugin_data['extends'] = PluginRelations::parent($metadata);
            } else {
                $plugin_data['requires_joinery'] = null;
            }

            // Get plugin record if it exists
            if (isset($plugins_lookup[$plugin_name])) {
                $plugin = $plugins_lookup[$plugin_name];
                $plugin_data['plugin'] = $plugin;
                // What the compatibility check stored on its row.
                $plugin_data['compatibility'] = PluginCompatibilityState::read($plugin);
                $plugin_data['is_active'] = $plugin->is_active();
                $plugin_data['status_badge'] = $plugin->get_status_badge();
                $plugin_data['display_name'] = $plugin->get_display_name();
                $plugin_data['description'] = $plugin->get_description();
                $plugin_data['version'] = $plugin->get_version();
                $plugin_data['author'] = $plugin->get_author();
            } else {
                // No plugin record — the plugin is on disk but not installed.
                // The badge says so with the same three-state vocabulary (and
                // color) as the stats bar: Install creates schema, Activate
                // does not, and the row must tell those apart at a glance.
                $plugin_data['plugin'] = null;
                $plugin_data['is_active'] = false;
                $plugin_data['status_badge'] = '<span class="badge bg-info">Not Installed</span>';

                if ($metadata) {
                    $plugin_data['display_name'] = $metadata['name'] ?? $plugin_name;
                    $plugin_data['description'] = $metadata['description'] ?? null;
                    $plugin_data['version'] = $metadata['version'] ?? null;
                    $plugin_data['author'] = $metadata['author'] ?? null;
                } else {
                    $plugin_data['display_name'] = $plugin_name;
                    $plugin_data['description'] = null;
                    $plugin_data['version'] = null;
                    $plugin_data['author'] = null;
                }
            }

            $plugins[] = $plugin_data;
        }
        
        // Check for orphaned database records (plugins in DB but not on filesystem).
        // An uninstalled row with no directory is not an orphan: it is the
        // record uninstall leaves once root has removed the files.
        foreach ($plugins_lookup as $plugin_name => $plugin) {
            $plugin_path = $plugins_dir . '/' . $plugin_name;
            if (!is_dir($plugin_path)) {
                $uninstalled = $plugin->is_uninstalled();
                $plugin_data = array(
                    'name' => $plugin_name,
                    'directory_exists' => false,
                    'deprecated' => false,
                    'superseded_by' => null,
                    'maturity' => null,
                    'audience' => array(),
                    'plugin' => $plugin,
                    'is_active' => $plugin->is_active(),
                    'status_badge' => $uninstalled ? $plugin->get_status_badge() : '<span class="badge bg-warning">Missing</span>',
                    'display_name' => $plugin->get_display_name(),
                    'description' => $uninstalled ? 'Data and files removed' : 'Plugin directory not found',
                    'version' => null,
                    'author' => null
                );
                $plugins[] = $plugin_data;
            }
        }
        
        // Sort plugins: deprecated last, then alphabetical
        usort($plugins, function($a, $b) {
            $a_dep = !empty($a['deprecated']);
            $b_dep = !empty($b['deprecated']);
            if ($a_dep !== $b_dep) return $a_dep ? 1 : -1;
            return strcasecmp($a['display_name'], $b['display_name']);
        });
        
        return $plugins;
    }
}

?>
