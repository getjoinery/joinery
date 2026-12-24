<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/AbstractExtensionManager.php'));
require_once(PathHelper::getIncludePath('data/themes_class.php'));

/**
 * ThemeManager - Manages theme installation, activation, and configuration
 *
 * @version 1.8 - a look whose files are only missing is kept until they are back (clearStaleLook())
 * @version 1.7 - deleteTheme() queues a remove_theme root request, since the theme's files are root's to remove;
 *                dropRemoved() removes the row once they are gone
 * @version 1.6 - one refused component type no longer stops the component sync, or the sync it is part of; a type whose settings are unchanged is not written again
 * @version 1.5 - the stored display name is the manifest's display_name (ComponentBase::display_name_of)
 * @version 1.4 - statusWhenNotStaleSql(): a theme the source lists again goes back from stale to active or installed
 * @version 1.3 - component sync also scans each plugin's views/components/; a plugin component requires its plugin
 * @version 1.2 - writeManifestReceivesUpgrades() moves to the base class so a
 *                plugin's fork mark is written the same way (specs/package_replace_on_upload.md WP3)
 * @version 1.1 - style themes (specs/style_themes.md): the kind is recorded
 *                at registration; applyLook()/removeLook() write the look
 *                slot; activate() refuses a style theme; the sync clears a
 *                stale look. Activate writes theme_template through
 *                SettingsWriter so the vault gate the setting declares holds
 *                from the themes page too (B3).
 */
class ThemeManager extends AbstractExtensionManager {

    /** The sentence Activate answers on a style theme. */
    const STYLE_THEME_ACTIVATE_REFUSAL = 'it has no pages; apply it as a look instead';
    
    private static $instance = null;
    
    public function __construct() {
        parent::__construct();
        $this->extension_type = 'theme';
        $this->extension_dir = 'theme';
        $this->manifest_filename = 'theme.json';
        $this->table_prefix = 'thm';
        $this->model_class = 'Theme';
        $this->multi_model_class = 'MultiTheme';
    }
    
    /**
     * Get singleton instance
     * @return ThemeManager
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Get additional reserved names for themes
     * @return array
     */
    protected function getAdditionalReservedNames() {
        return array('plugins', 'plugin');
    }
    
    /**
     * Get default status for new themes
     * @return string
     */
    protected function getDefaultStatus() {
        return 'installed';
    }
    
    /**
     * Find and validate theme manifest
     * @param string $temp_dir Temporary directory containing extracted files
     * @return array Contains 'root', 'manifest', and 'name'
     */
    protected function findAndValidateManifest($temp_dir) {
        $manifest_path = null;
        $theme_name = null;
        $theme_root = null;
        
        // Check root directory first
        if (file_exists("$temp_dir/theme.json")) {
            $manifest_path = "$temp_dir/theme.json";
            $theme_root = $temp_dir;
        } else {
            // Look in first subdirectory
            $dirs = scandir($temp_dir);
            foreach ($dirs as $dir) {
                if ($dir == '.' || $dir == '..') continue;
                if (is_dir("$temp_dir/$dir") && file_exists("$temp_dir/$dir/theme.json")) {
                    $manifest_path = "$temp_dir/$dir/theme.json";
                    $theme_root = "$temp_dir/$dir";
                    $theme_name = $dir;
                    break;
                }
            }
        }
        
        if (!$manifest_path) {
            throw new Exception("No theme.json found in uploaded file");
        }
        
        $manifest = json_decode(file_get_contents($manifest_path), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Invalid theme.json: " . json_last_error_msg());
        }
        
        // Determine theme name from manifest if not from directory
        if (!$theme_name && isset($manifest['name'])) {
            $theme_name = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($manifest['name']));
            if (!preg_match('/^[a-zA-Z]/', $theme_name)) {
                $theme_name = 'theme_' . $theme_name;
            }
        }
        
        if (!$theme_name) {
            throw new Exception("Could not determine theme name");
        }
        
        return array(
            'root' => $theme_root,
            'manifest' => $manifest,
            'name' => $theme_name
        );
    }
    
    /** The theme's readable name, cut to what thm_display_name holds. */
    private static function storedDisplayName(array $metadata, string $name): string {
        return mb_substr(ComponentBase::display_name_of($metadata, $name), 0, 100);
    }

    /**
     * Load metadata from theme.json into model.
     * Calls parent for manifest validation, then sets theme-specific fields.
     *
     * @param Theme $model Theme model object
     * @param string $name Theme name
     */
    protected function loadMetadataIntoModel($model, $name) {
        $metadata = parent::loadMetadataIntoModel($model, $name);
        if ($metadata === false) return; // Error already set by parent

        $model->set('thm_metadata', json_encode($metadata));
        $model->set('thm_display_name', self::storedDisplayName($metadata, $name));
        $model->set('thm_description', $metadata['description'] ?? '');
        $model->set('thm_version', $metadata['version'] ?? '1.0.0');
        $model->set('thm_author', $metadata['author'] ?? 'Unknown');
        $model->set('thm_receives_upgrades', $metadata['receives_upgrades'] ?? true);
        $model->set('thm_is_system', $metadata['is_system'] ?? false);
        $model->set('thm_kind', $this->kindOf($name, true));
    }

    /**
     * What kind of theme the directory holds, decided by its contents:
     * 'style' when ThemeHelper::styleThemeRefusal() finds nothing to refuse,
     * 'page' otherwise. With $say, the reason is logged, so a theme that was
     * meant to be a look and is not says why: at registration, and when the
     * kind changes, never on every sync.
     */
    protected function kindOf($name, $say = false) {
        $why = ThemeHelper::styleThemeRefusal($this->getExtensionPath($name));
        if ($why === null) {
            return 'style';
        }
        if ($say) {
            error_log("theme '$name' is a page theme: $why");
        }
        return 'page';
    }

    /**
     * Returns the Multi class filter options for active themes (used by sync() ghost detection).
     */
    protected function getActiveFilterOptions() {
        return array('thm_is_active' => true);
    }

    /**
     * Called inside activate() transaction. Validates theme classes, deactivates all
     * other themes, sets thm_is_active, and updates the theme_template setting.
     *
     * @param string $name Theme name
     * @param Theme $model Theme model
     * @param PDO $dblink Database connection
     * @throws Exception on validation failure
     */
    protected function onActivate($name, $model, $dblink) {
        self::refuseWhileRemoving($name, $model);

        // A style theme has no pages to activate; it is applied as the look.
        if ($model->is_style()) {
            throw new Exception("Cannot activate theme '$name': " . self::STYLE_THEME_ACTIVATE_REFUSAL);
        }

        // Requirements gate (mirrors the plugin path, which checks requires.* via
        // validatePlugin). Runs before any state mutation so the activate()
        // transaction rolls back cleanly on failure. checkRequirements() is
        // fail-closed against the VERSION file. Only fires on activation, so an
        // already-active theme that newly fails requirements keeps running
        // (grandfathered).
        $theme_helper = ThemeHelper::getInstance($name);
        $requirements = $theme_helper->checkRequirements();
        if ($requirements !== true) {
            throw new Exception("Cannot activate theme '$name': " . implode('; ', $requirements));
        }

        // requires_plugins: the theme's views/logic are coupled to these plugins,
        // so they must already be active. Mirrors the plugin-deactivation guard
        // (PluginManager blocks deactivating a plugin the active theme requires).
        $required_plugins = $theme_helper->get('requires_plugins', []);
        if (!empty($required_plugins)) {
            require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
            $missing = [];
            foreach ($required_plugins as $req_plugin) {
                if (!PluginHelper::isPluginActive($req_plugin)) {
                    $missing[] = $req_plugin;
                }
            }
            if (!empty($missing)) {
                throw new Exception("Cannot activate theme '$name': it requires these plugins to be active first: " . implode(', ', $missing));
            }
        }

        // Deactivate all other themes
        $q = $dblink->prepare(
            "UPDATE thm_themes SET thm_is_active = false, thm_status = 'installed' WHERE thm_is_active = true"
        );
        $q->execute();

        // Set this theme active
        $model->set('thm_is_active', true);

        // The theme_template setting is vault-gated, and the gate lives in
        // SettingsWriter: writing the row directly from here let Activate on
        // the themes page skip the unlock the settings page demands for the
        // same change. A refusal throws, so the transaction rolls back.
        $this->writeThemeSetting('theme_template', $name);
    }

    /**
     * Write one of the two theme slots through the one path that enforces
     * what the declaration says: the vault gate, the validation rule, and no
     * no-op writes. Throws with the operator's sentence when the write is
     * held back, so a caller inside a transaction rolls back.
     */
    protected function writeThemeSetting($setting, $value) {
        $result = SettingsWriter::write(array($setting => $value), array(
            'page'  => 'themes',
            'names' => array($setting),
        ));
        if (!empty($result['vault_blocked'])) {
            throw new Exception('Unlock your vault to change the ' . ($setting === 'theme_look' ? 'look' : 'active theme') . '.');
        }
        if (!empty($result['errors'])) {
            $lines = array();
            foreach ($result['errors'] as $field => $messages) {
                $lines[] = $field . ': ' . implode(' ', (array)$messages);
            }
            throw new Exception('The ' . $setting . ' setting refused the value: ' . implode(' | ', $lines));
        }
        if (!empty($result['refused'])) {
            throw new Exception("The $setting setting is not declared, so it cannot be written.");
        }
        Globalvars::get_instance()->forget_setting($setting);
    }

    /**
     * Apply a style theme as the site's look. The page theme stays active;
     * the look's stylesheets are emitted after it on every page.
     *
     * @param string $name Theme directory name
     * @throws Exception when the theme is not a registered style theme, or the vault gate holds the write back
     */
    public function applyLook($name) {
        $theme = Theme::get_by_theme_name($name);
        if (!$theme) {
            throw new Exception("Theme '$name' not found in database.");
        }
        if (!$theme->is_style()) {
            throw new Exception("Cannot apply theme '$name' as a look: it carries pages. Activate it instead.");
        }
        self::refuseWhileRemoving($name, $theme);
        if (!$this->isInstalled($name)) {
            throw new Exception("Theme '$name' is not on disk.");
        }
        $this->writeThemeSetting('theme_look', $name);
        $this->clearStaticPageCache();
    }

    /**
     * Remove the applied look. The page theme is untouched.
     * @throws Exception when the vault gate holds the write back
     */
    public function removeLook() {
        $this->writeThemeSetting('theme_look', '');
        $this->clearStaticPageCache();
    }

    /**
     * The applied look's name, or '' when there is none or the setting names
     * a theme that is not a registered style theme on disk. The sync is what
     * clears a stale value; this is what every reader sees meanwhile.
     */
    public function activeLook() {
        $look = trim((string)Globalvars::get_instance()->get_setting('theme_look', true, true));
        if ($look === '' || $this->lookStaleReason($look) !== null) {
            return '';
        }
        return $look;
    }

    /**
     * The chosen look while its files are missing, or ''. No page carries it
     * then (activeLook()); it stays chosen until they are back or someone
     * removes it, so the pages that show or change the choice ask for it here.
     */
    public function missingLook() {
        $look = trim((string)Globalvars::get_instance()->get_setting('theme_look', true, true));
        return $look !== '' && $this->lookFilesAreOnlyMissing($look) ? $look : '';
    }

    /** Whether the site still has $look as a style theme and only its files are not on disk. */
    protected function lookFilesAreOnlyMissing($look) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $look) || $this->isInstalled($look)) {
            return false;
        }
        $theme = Theme::get_by_theme_name($look);
        return $theme && $theme->is_style() && !$theme->is_uninstalled();
    }

    /**
     * Why theme_look's value no longer names a look, or null when it does:
     * the row is gone, the directory is gone, or the theme now carries pages.
     */
    protected function lookStaleReason($look) {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $look)) {
            return "'$look' is not a theme name";
        }
        $theme = Theme::get_by_theme_name($look);
        if (!$theme) {
            return "'$look' is not a registered theme";
        }
        if (!$theme->is_style()) {
            return "$look now carries pages, so it is no longer applied as the look";
        }
        if (!$this->isInstalled($look)) {
            return "'$look' is not on disk";
        }
        return null;
    }

    /**
     * Clear theme_look when it names a theme that is gone or is no longer a
     * style theme, and say so: one transcript line on a CLI run, one log
     * line always. Returns the reason when something was cleared, null
     * otherwise. Called by every sync, which is where a theme's kind is
     * re-read from disk.
     *
     * A look whose files are missing while the site still has the theme is
     * kept: pages go without it meanwhile (activeLook()), and it is on again
     * when the files are back.
     */
    public function clearStaleLook() {
        $look = trim((string)Globalvars::get_instance()->get_setting('theme_look', true, true));
        if ($look === '' || $this->lookFilesAreOnlyMissing($look)) {
            return null;
        }
        $why = $this->lookStaleReason($look);
        if ($why === null) {
            return null;
        }
        // Setting::put, not SettingsWriter: this is the platform keeping its
        // own record straight after a sync, not an operator's change, and it
        // happens on an upgrade with nobody's vault open.
        Setting::put('theme_look', '');
        error_log("theme_look cleared: $why");
        if (php_sapi_name() === 'cli') {
            echo "look cleared: $why\n";
        }
        $this->clearStaticPageCache();
        return $why;
    }

    /**
     * Post-commit hook: sync component types. Non-fatal — logged on failure.
     *
     * @param string $name Theme name
     * @param Theme $model Theme model
     */
    protected function afterActivate($name, $model) {
        $this->syncComponentTypes();
    }

    /**
     * Theme deactivation is not supported directly.
     * To change the active theme, activate a different one.
     *
     * @throws Exception always
     */
    protected function onDeactivate($name, $model, $dblink) {
        throw new Exception("Cannot deactivate a theme directly. Activate a different theme instead.");
    }
    
    /**
     * Refresh all manifest-derived columns from the live theme.json.
     *
     * Reads the manifest once and diffs every manifest-backed column
     * (display name, description, version, author, metadata, flags). Saves
     * only when something actually changed, and returns that boolean — the
     * contract sync() relies on to count "N theme(s) updated".
     *
     * A theme being deleted is left alone until root has carried the deletion
     * out. One still on disk after that (root refused or failed, or the files
     * were put back) is an installed theme again.
     *
     * @param Theme $model Theme model object
     * @param string $name Theme name
     * @return bool True if a column changed and the row was saved
     */
    protected function updateExistingMetadata($model, $name) {
        if ($model->removal_pending()) return false;

        $manifest_path = $this->getExtensionPath($name) . '/theme.json';
        if (!file_exists($manifest_path)) return false;

        $metadata = json_decode(file_get_contents($manifest_path), true);
        if (json_last_error() !== JSON_ERROR_NONE || !$metadata) return false;

        $desired = array(
            'thm_display_name' => self::storedDisplayName($metadata, $name),
            'thm_description'  => $metadata['description'] ?? '',
            'thm_version'      => $metadata['version'] ?? '1.0.0',
            'thm_author'       => $metadata['author'] ?? 'Unknown',
            'thm_metadata'     => json_encode($metadata),
            'thm_is_system'    => $metadata['is_system'] ?? false,
            'thm_kind'         => $this->kindOf($name),
        );

        // receives_upgrades is admin-toggleable (writeManifestReceivesUpgrades)
        // and set false on uploaded themes by utils/install_extension.php. Only refresh it when
        // the manifest actually declares it, so a silent manifest never clobbers
        // the preserve-on-deploy flag.
        if (isset($metadata['receives_upgrades'])) {
            $desired['thm_receives_upgrades'] = $metadata['receives_upgrades'];
        }
        if ($model->is_uninstalled()) {
            $desired['thm_status'] = $this->getDefaultStatus();
        }

        $changed = false;
        foreach ($desired as $column => $value) {
            if ($model->get($column) != $value) {
                if ($column === 'thm_kind') {
                    // Say why, the one time it changes.
                    $this->kindOf($name, true);
                }
                $model->set($column, $value);
                $changed = true;
            }
        }

        if ($changed) {
            $model->save();
            return true;
        }
        return false;
    }
    
    // Theme-specific public methods
    
    /**
     * Set the active theme (alias for activate())
     * @param string $theme_name Theme name to activate
     * @return bool Success status
     */
    public function setActiveTheme($theme_name) {
        // Auto-sync if theme is in filesystem but not in DB
        if (!Theme::get_by_theme_name($theme_name)) {
            $theme_path = $this->getExtensionPath($theme_name);
            if (is_dir($theme_path)) {
                parent::sync(array('judge_found' => true));
            }
        }
        $this->activate($theme_name);
        return true;
    }
    
    /**
     * Override sync to include component type discovery, active status sync and
     * the rows of deleted themes
     * @return array Result with theme and component sync counts
     */
    public function sync(array $options = array()) {
        $result = parent::sync($options);
        $this->dropRemoved();

        // Sync active status based on theme_template setting
        $this->syncActiveStatus();

        // A look whose theme is gone, or now carries pages, reads as none.
        $result['look_cleared'] = $this->clearStaleLook();

        $result['components'] = $this->syncComponentTypes();
        return $result;
    }

    /** A theme is the active one by thm_is_active; any other is 'installed' (the words activate() writes). */
    protected function statusWhenNotStaleSql() {
        return "CASE WHEN thm_is_active THEN 'active' ELSE 'installed' END";
    }

    /**
     * Sync the thm_is_active flag based on the theme_template setting
     * Ensures database active status matches the actual configured theme
     */
    protected function syncActiveStatus() {
        $settings = Globalvars::get_instance();
        $active_theme_name = $settings->get_setting('theme_template');

        if (empty($active_theme_name)) {
            return;
        }

        $dbconnector = DbConnector::get_instance();
        $dblink = $dbconnector->get_db_link();

        // Deactivate all themes
        $sql = "UPDATE thm_themes SET thm_is_active = false, thm_status = 'installed' WHERE thm_is_active = true";
        $q = $dblink->prepare($sql);
        $q->execute();

        // Activate the theme that matches theme_template setting
        $sql = "UPDATE thm_themes SET thm_is_active = true, thm_status = 'active' WHERE thm_name = ?";
        $q = $dblink->prepare($sql);
        $q->execute([$active_theme_name]);
    }

    /**
     * Sync component types from theme JSON files
     *
     * Scans base /views/components/, each plugin's views/components/ and the
     * active theme's views/components/ for JSON definition files with
     * matching PHP templates. A plugin's component requires its plugin.
     *
     * A type the database refuses is logged and named in 'failed', and the
     * rest go on.
     *
     * @return array Summary: ['created' => n, 'updated' => n, 'unchanged' => n, 'deactivated' => n,
     *               'failed' => [type key => error]]
     */
    public function syncComponentTypes() {
        require_once(PathHelper::getIncludePath('data/components_class.php'));

        $discovered = array();

        // Get active theme's CSS framework
        $settings = Globalvars::get_instance();
        $active_theme = $settings->get_setting('theme_template');
        $theme_framework = null;

        if ($active_theme) {
            $theme_manifest_path = PathHelper::getIncludePath("theme/{$active_theme}/theme.json");
            if (file_exists($theme_manifest_path)) {
                $theme_manifest = json_decode(file_get_contents($theme_manifest_path), true);
                if ($theme_manifest && isset($theme_manifest['cssFramework'])) {
                    $theme_framework = $theme_manifest['cssFramework'];
                }
            }
        }

        // Scan base /views/components/ first
        $base_path = PathHelper::getIncludePath('views/components');
        $discovered = $this->scanComponentDirectory($base_path, $discovered, $theme_framework, 'views/components');

        // Then every plugin's views/components/ (spec email_lists_plugin G10).
        // Every installed plugin, active or not: a plugin component names its
        // plugin in requires_plugin, so the renderer shows it only while the
        // plugin is active, and its row is not deactivated and recreated each
        // time the plugin is switched off and on.
        foreach (glob(PathHelper::getIncludePath('plugins') . '/*/views/components', GLOB_ONLYDIR) ?: array() as $plugin_components) {
            $plugin_name = basename(dirname(dirname($plugin_components)));
            if (preg_match('/^[A-Za-z0-9_-]+\z/', $plugin_name) !== 1) {
                continue;
            }
            $discovered = $this->scanComponentDirectory($plugin_components, $discovered, $theme_framework,
                "plugins/{$plugin_name}/views/components", $plugin_name);
        }

        // Then scan active theme (overrides base and plugins)
        if ($active_theme) {
            $theme_path = PathHelper::getIncludePath("theme/{$active_theme}/views/components");
            $discovered = $this->scanComponentDirectory($theme_path, $discovered, $theme_framework, "theme/{$active_theme}/views/components");
        }

        // Sync to database
        $summary = array('created' => 0, 'updated' => 0, 'unchanged' => 0, 'deactivated' => 0, 'failed' => array());
        $seen_keys = array();

        foreach ($discovered as $type_key => $def) {
            // Seen, refused or not: a refused one keeps the row it has.
            $seen_keys[] = $type_key;
            try {
                $did = DbConnector::savepoint('component_type', function () use ($type_key, $def) {
                    return $this->syncComponentType((string)$type_key, $def);
                });
                $summary[$did]++;
            } catch (Throwable $e) {
                // One type refused says so and stops nothing else: an upgrade
                // syncs the themes, then the plugins and their tables.
                $summary['failed'][$type_key] = $e->getMessage();
                error_log("ThemeManager: component type '$type_key' not registered: " . $e->getMessage());
            }
        }

        // Deactivate component types whose templates no longer exist or framework doesn't match
        $all_types = new MultiComponent(array('active' => true, 'deleted' => false), array());
        $all_types->load();

        foreach ($all_types as $type) {
            $type_key = $type->get('com_type_key');

            // Skip if we just processed this one
            if (in_array($type_key, $seen_keys)) {
                continue;
            }

            // Check if template exists
            $template = $type->get('com_template_file');
            if (strpos($template, '/') !== false) {
                // Full relative path
                $template_path = PathHelper::getIncludePath($template);
            } else {
                // Filename only (legacy)
                $template_path = PathHelper::getThemeFilePath($template, 'views/components');
            }

            $should_deactivate = false;

            if (!file_exists($template_path)) {
                $should_deactivate = true;
            } else {
                // Check framework compatibility
                $component_framework = $type->get('com_css_framework');
                if ($component_framework && $theme_framework && $component_framework !== $theme_framework) {
                    $should_deactivate = true;
                }
            }

            if ($should_deactivate) {
                $type->set('com_is_active', false);
                $type->save();
                $summary['deactivated']++;
            }
        }

        return $summary;
    }

    /**
     * Write one discovered component type to its row: made, changed or left.
     *
     * @return string created | updated | unchanged
     */
    private function syncComponentType(string $type_key, array $def): string {
        $existing = Component::GetByColumn('com_type_key', $type_key, true);

        if ($existing) {
            $changed = false;
            $fields = array('title', 'description', 'category', 'template_file',
                           'logic_function', 'requires_plugin', 'css_framework');

            foreach ($fields as $field) {
                $db_value = $existing->get('com_' . $field);
                $new_value = $def[$field];
                if ($db_value !== $new_value) {
                    $existing->set('com_' . $field, $new_value);
                    $changed = true;
                }
            }

            // Check config schema
            $existing_schema = $existing->get_json_decoded('com_config_schema');
            if (json_encode($existing_schema) !== json_encode($def['config_schema'])) {
                $existing->set('com_config_schema', $def['config_schema']);
                $changed = true;
            }

            // Check layout_defaults
            $existing_layout = $existing->get_json_decoded('com_layout_defaults');
            if (json_encode($existing_layout) !== json_encode($def['layout_defaults'])) {
                $existing->set('com_layout_defaults', $def['layout_defaults']);
                $changed = true;
            }

            // Reactivate if needed
            if (!$existing->get('com_is_active')) {
                $existing->set('com_is_active', true);
                $changed = true;
            }

            // Undelete if soft-deleted (filesystem is source of truth)
            if ($existing->get('com_delete_time')) {
                $existing->undelete();
                $changed = true;
            }

            if ($changed) {
                $existing->save();
                return 'updated';
            }
            return 'unchanged';
        } else {
            // Create new
            $component = new Component(null);
            $component->set('com_type_key', $type_key);
            $component->set('com_title', $def['title']);
            $component->set('com_description', $def['description']);
            $component->set('com_category', $def['category']);
            $component->set('com_template_file', $def['template_file']);
            $component->set('com_config_schema', $def['config_schema']);
            $component->set('com_logic_function', $def['logic_function']);
            $component->set('com_requires_plugin', $def['requires_plugin']);
            $component->set('com_css_framework', $def['css_framework']);
            $component->set('com_layout_defaults', $def['layout_defaults']);
            $component->set('com_is_active', true);
            $component->save();
            return 'created';
        }
    }

    /**
     * Scan a directory for component JSON files
     *
     * @param string $directory Absolute path to scan
     * @param array $discovered Already discovered components (to merge/override)
     * @param string|null $theme_framework Active theme's CSS framework
     * @param string $relative_path Relative path prefix for template_file (e.g., 'views/components' or 'theme/linka/views/components')
     * @return array Updated discovered components array
     */
    protected function scanComponentDirectory($directory, $discovered, $theme_framework = null, $relative_path = 'views/components', $owning_plugin = null) {
        if (!is_dir($directory)) {
            return $discovered;
        }

        $json_files = glob($directory . '/*.json');

        foreach ($json_files as $json_file) {
            $type_key = basename($json_file, '.json');
            $template_file = $directory . '/' . $type_key . '.php';

            // Skip if no matching template
            if (!file_exists($template_file)) {
                continue;
            }

            $metadata = json_decode(file_get_contents($json_file), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                error_log("Component sync: Invalid JSON in {$json_file}");
                continue;
            }

            if (empty($metadata['title']) || empty($metadata['config_schema'])) {
                error_log("Component sync: Missing required fields in {$json_file}");
                continue;
            }

            // Check framework compatibility
            $component_framework = $metadata['css_framework'] ?? null;
            if ($component_framework && $theme_framework && $component_framework !== $theme_framework) {
                // Framework doesn't match, skip this component
                continue;
            }

            // Build the relative template path (e.g., 'theme/linka-reference/views/components/linka_featured_grid.php')
            $relative_template_file = $relative_path . '/' . $type_key . '.php';

            // A plugin never takes over a core type key: an inactive plugin's
            // entry would replace the core component and then hide it.
            if ($owning_plugin !== null && isset($discovered[$type_key])) {
                error_log("Component sync: {$owning_plugin} declares {$type_key}, which core already has; ignored");
                continue;
            }

            // Theme definitions override base and plugins (scanned last). An
            // override keeps the plugin the component it replaces belongs to.
            $requires_plugin = $metadata['requires_plugin'] ?? $owning_plugin
                ?? ($discovered[$type_key]['requires_plugin'] ?? null);
            $discovered[$type_key] = array(
                'type_key' => $type_key,
                'title' => $metadata['title'],
                'description' => $metadata['description'] ?? null,
                'category' => $metadata['category'] ?? 'custom',
                'template_file' => $relative_template_file,
                'config_schema' => $metadata['config_schema'],
                'logic_function' => $metadata['logic_function'] ?? null,
                'requires_plugin' => $requires_plugin,
                'css_framework' => $component_framework,
                'layout_defaults' => $metadata['layout_defaults'] ?? null,
            );
        }

        return $discovered;
    }

    // ============================================
    // THEME MANAGEMENT HELPER METHODS
    // ============================================

    /**
     * Check if a theme is installed (files exist on disk)
     * @param string $theme_name Theme name to check
     * @return bool True if theme directory exists
     */
    public function isInstalled($theme_name) {
        $install_path = PathHelper::getAbsolutePath('theme/' . $theme_name);
        return is_dir($install_path);
    }

    /**
     * Delete a theme. Its files are in the code tree, which is root's, so the
     * row is marked uninstalled and a `remove_theme` root request is queued.
     * Root checks the name, the manifest, the row and the settings for itself
     * (ThemeRemoval::refusal()) and removes theme/<name>. The row goes once the
     * files are gone (dropRemoved()).
     *
     * @param string   $theme_name   Theme to delete
     * @param int|null $requested_by User id the request is recorded under
     * @return string The remove_theme request id, or '' when the files were already gone and the theme is deleted
     * @throws Exception If theme cannot be deleted
     */
    public function deleteTheme($theme_name, $requested_by = null) {
        $theme = Theme::get_by_theme_name($theme_name);

        if (!$theme) {
            throw new Exception("Theme not found: $theme_name");
        }

        $why = ThemeRemoval::keep_reason($theme_name, $theme, ThemeRemoval::in_use());
        if ($why !== '') {
            throw new Exception($why);
        }

        if (!$this->isInstalled($theme_name)) {
            $theme->permanent_delete();
            return '';
        }

        // What the files say, asked now so the admin hears it at once.
        $why = PluginRemoval::files_refusal($theme_name, PathHelper::getAbsolutePath('theme'), 'theme');
        if ($why !== '') {
            throw new Exception("Cannot delete theme '$theme_name': $why.");
        }

        if ($theme->removal_pending()) {
            return $theme->get_remove_request_id();
        }

        // The row first: root removes the files of an uninstalled theme only.
        $theme->set('thm_status', Theme::STATUS_UNINSTALLED);
        $theme->save();
        $request_id = RootRequest::submit('remove_theme', array('name' => $theme_name),
            $requested_by === null ? null : (int)$requested_by);
        $meta = json_decode((string)$theme->get('thm_metadata'), true);
        $theme->set('thm_metadata', json_encode(array('_remove_request_id' => $request_id) + (is_array($meta) ? $meta : array())));
        $theme->save();
        return $request_id;
    }

    /**
     * Remove the row of every deleted theme whose files root has removed. Asked
     * by each sync, and by the Themes page as it loads. Not by root as it removes
     * the files: a row goes through the deletion rules, which are database rows
     * and can have a plugin's model code loaded, and root loads no plugin's code.
     */
    public function dropRemoved() {
        foreach (new MultiTheme(array('thm_status' => Theme::STATUS_UNINSTALLED)) as $theme) {
            if (!$theme->removal_pending() && !$this->isInstalled($theme->get('thm_name'))) {
                $theme->permanent_delete();
            }
        }
    }

    /** A theme whose files root is about to remove is put to no use. */
    private static function refuseWhileRemoving($name, $theme) {
        if ($theme->removal_pending()) {
            throw new Exception("Theme '$name' is being deleted.");
        }
    }

}
?>