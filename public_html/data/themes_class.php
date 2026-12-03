<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/SystemBase.php'));

/**
 * Theme — a theme's database row.
 *
 * @version 1.2 - thm_kind: 'page' or 'style', decided by the theme's contents at
 *                registration (specs/style_themes.md WP1); is_style()
 * @version 1.1 - thm_trust records who built the installed files (specs/package_signing.md WP3)
 */
class Theme extends SystemBase {    public static $prefix = 'thm';
    public static $tablename = 'thm_themes';
    public static $access_class = 'config';
    public static $write_permission = 10;
    public static $pkey_column = 'thm_theme_id';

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
    
        'thm_theme_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),
    
        'thm_name' => array('type'=>'varchar(50)', 'is_nullable'=>false, 'required'=>true, 'unique'=>true),
    
        'thm_display_name' => array('type'=>'varchar(100)'),
    
        'thm_description' => array('type'=>'text'),
    
        'thm_version' => array('type'=>'varchar(20)'),
    
        'thm_author' => array('type'=>'varchar(100)'),
    
        'thm_is_active' => array('type'=>'bool', 'default'=>false),
    
        'thm_receives_upgrades' => array('type'=>'bool', 'default'=>true),

        'thm_is_system' => array('type'=>'bool', 'default'=>false),

        // Who built the files root installed: 'signed', 'unsigned' (installed
        // on the owner's acknowledgement of the warning) or 'unlogged' (signed
        // by us but not in the public release log; the same acknowledgement,
        // release_transparency D6). Set by root at install
        // from the verdict; NULL on a row that predates the record
        // (specs/package_signing.md WP3, R5). 'found'
        // (AbstractExtensionManager::TRUST_FOUND) is the one value a sync
        // writes: in the site's files, not Joinery's, acknowledged by nobody.
        'thm_trust' => array('type'=>'varchar(16)', 'is_nullable'=>true),

        // What the theme is: 'page' (views, logic, a page class — every theme
        // shipped today) or 'style' (stylesheets, fonts and images only, which
        // layers over the active page theme as the look). Set at registration
        // from ThemeHelper::styleThemeRefusal(), never by hand
        // (specs/style_themes.md).
        'thm_kind' => array('type'=>'varchar(8)', 'default'=>'page'),

        'thm_status' => array('type'=>'varchar(20)', 'default'=>'installed'),
    
        'thm_metadata' => array('type'=>'jsonb'),
    
        'thm_installed_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
    
        'thm_create_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),
    
        'thm_update_time' => array('type'=>'timestamp(6)', 'default'=>'now()'),

        'thm_install_error' => array('type'=>'text', 'is_nullable'=>true),

    );

    public static $json_vars = array('thm_metadata');

    /**
     * Get theme by name
     */
    public static function get_by_theme_name($theme_name) {
        return static::GetByColumn('thm_name', $theme_name);
    }

    /**
     * Get all themes from filesystem with their database status.
     * Scans the theme/ directory and merges with database records.
     * Unregistered filesystem themes appear with metadata from theme.json.
     *
     * @return array Array of theme data arrays (name, directory_exists, theme, is_active, etc.)
     */
    public static function get_all_themes_with_status() {
        $themes_dir = PathHelper::getAbsolutePath('theme');
        $themes = array();

        if (!is_dir($themes_dir)) {
            return $themes;
        }

        // Load all DB records at once
        $all_themes = new MultiTheme(array(), array('thm_name' => 'ASC'));
        $all_themes->load();

        $themes_lookup = array();
        foreach ($all_themes as $theme) {
            $themes_lookup[$theme->get('thm_name')] = $theme;
        }

        // Process each theme directory
        $dirs = array_diff(scandir($themes_dir), array('.', '..'));
        foreach ($dirs as $theme_name) {
            $theme_path = $themes_dir . '/' . $theme_name;
            if (!is_dir($theme_path)) continue;

            $theme_data = array(
                'name' => $theme_name,
                'directory_exists' => true,
                'deprecated' => false,
                'superseded_by' => null,
                'status' => 'stable',
                'audience' => array(),
            );

            // Read manifest for deprecation metadata
            $manifest_path = $theme_path . '/theme.json';
            $metadata = null;
            if (file_exists($manifest_path)) {
                $metadata = json_decode(file_get_contents($manifest_path), true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $metadata = null;
                }
            }

            if ($metadata) {
                $theme_data['deprecated'] = !empty($metadata['deprecated']);
                $theme_data['superseded_by'] = $metadata['superseded_by'] ?? null;
                $theme_data['status'] = $metadata['status'] ?? 'stable';
                $theme_data['audience'] = is_array($metadata['audience'] ?? null) ? $metadata['audience'] : array();
                $theme_data['requires_joinery'] = $metadata['requires']['joinery'] ?? null;
            } else {
                $theme_data['requires_joinery'] = null;
            }

            if (isset($themes_lookup[$theme_name])) {
                $theme = $themes_lookup[$theme_name];
                $theme_data['theme'] = $theme;
                $theme_data['kind'] = $theme->is_style() ? 'style' : 'page';
                $theme_data['is_active'] = (bool)$theme->get('thm_is_active');
                $theme_data['display_name'] = $theme->get('thm_display_name') ?: $theme_name;
                $theme_data['description'] = $theme->get('thm_description');
                $theme_data['version'] = $theme->get('thm_version') ?: '1.0.0';
                $theme_data['author'] = $theme->get('thm_author') ?: 'Unknown';
            } else {
                // Not in DB — read from theme.json directly, and ask the
                // directory what kind it is, as the sync will.
                $theme_data['theme'] = null;
                $theme_data['kind'] = ThemeHelper::styleThemeRefusal($theme_path) === null ? 'style' : 'page';
                $theme_data['is_active'] = false;
                if ($metadata) {
                    $theme_data['display_name'] = $metadata['name'] ?? $theme_name;
                    $theme_data['description'] = $metadata['description'] ?? null;
                    $theme_data['version'] = $metadata['version'] ?? '1.0.0';
                    $theme_data['author'] = $metadata['author'] ?? 'Unknown';
                } else {
                    $theme_data['display_name'] = $theme_name;
                    $theme_data['description'] = null;
                    $theme_data['version'] = null;
                    $theme_data['author'] = null;
                }
            }

            $themes[] = $theme_data;
        }

        // Add orphaned DB records (in DB but not on filesystem)
        foreach ($themes_lookup as $theme_name => $theme) {
            $theme_path = $themes_dir . '/' . $theme_name;
            if (!is_dir($theme_path)) {
                $themes[] = array(
                    'name' => $theme_name,
                    'directory_exists' => false,
                    'deprecated' => false,
                    'superseded_by' => null,
                    'status' => 'stable',
                    'audience' => array(),
                    'theme' => $theme,
                    'kind' => $theme->is_style() ? 'style' : 'page',
                    'is_active' => (bool)$theme->get('thm_is_active'),
                    'display_name' => $theme->get('thm_display_name') ?: $theme_name,
                    'description' => 'Theme directory not found',
                    'version' => $theme->get('thm_version'),
                    'author' => $theme->get('thm_author'),
                );
            }
        }

        usort($themes, function($a, $b) {
            $a_dep = !empty($a['deprecated']);
            $b_dep = !empty($b['deprecated']);
            if ($a_dep !== $b_dep) return $a_dep ? 1 : -1;
            return strcasecmp($a['display_name'], $b['display_name']);
        });

        return $themes;
    }

    /**
     * A style theme: stylesheets, fonts and images with no pages of its own.
     * It is applied as the look over the active page theme, never activated.
     */
    public function is_style() {
        return (string)$this->get('thm_kind') === 'style';
    }

    /**
     * Check if theme directory exists
     */
    public function theme_files_exist() {
        $theme_name = $this->get('thm_name');
        $theme_path = PathHelper::getAbsolutePath("theme/$theme_name");
        return is_dir($theme_path);
    }

    /**
     * Whether this theme accepts upgrade-payload replacement on deploy.
     * @return bool True if the on-disk copy will be replaced from the upgrade payload
     */
    public function receives_upgrades() {
        return (bool)$this->get('thm_receives_upgrades');
    }

    /**
     * Permanently delete theme - removes database record and files
     * Note: Themes don't have uninstall scripts (no database components to clean up)
     * @return array Results with success, errors, messages
     */
    public function permanent_delete_with_files() {
        $results = array(
            'success' => false,
            'errors' => array(),
            'messages' => array(),
            'warnings' => array()
        );

        try {
            $theme_name = $this->get('thm_name');
            $theme_dir = PathHelper::getAbsolutePath('theme/' . $theme_name);

            // Check if system theme
            if ($this->get('thm_is_system')) {
                $results['errors'][] = "Cannot delete system theme '$theme_name'. System themes are required for the platform to function.";
                return $results;
            }

            // Check if active theme
            $settings = Globalvars::get_instance();
            if ($settings->get_setting('theme_template') === $theme_name) {
                $results['errors'][] = "Cannot delete active theme '$theme_name'. Switch to another theme first.";
                return $results;
            }
            if (trim((string)$settings->get_setting('theme_look', true, true)) === $theme_name) {
                $results['errors'][] = "Cannot delete '$theme_name' while it is the applied look. Remove the look first.";
                return $results;
            }

            // Pre-flight check: verify we can delete files before making any changes
            if (is_dir($theme_dir)) {
                require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                $perm_check = LibraryFunctions::check_directory_deletable($theme_dir);
                if (!$perm_check['can_delete']) {
                    $results['errors'][] = "Permission denied. Cannot delete: " . implode(', ', array_slice($perm_check['errors'], 0, 3));
                    if (count($perm_check['errors']) > 3) {
                        $results['errors'][0] .= ' (and ' . (count($perm_check['errors']) - 3) . ' more)';
                    }
                    return $results;
                }
            }

            // Delete files first
            if (is_dir($theme_dir)) {
                if (LibraryFunctions::delete_directory($theme_dir)) {
                    $results['messages'][] = "Deleted theme directory";
                } else {
                    $results['errors'][] = "Failed to delete theme directory";
                    return $results;
                }
            } else {
                $results['messages'][] = "Theme directory already removed";
            }

            // Delete theme database record only after files are confirmed deleted
            $this->permanent_delete();
            $results['messages'][] = "Removed theme from database";
            $results['success'] = true;

        } catch (Exception $e) {
            $results['errors'][] = $e->getMessage();
        }

        return $results;
    }
}

class MultiTheme extends SystemMultiBase {
	protected static $model_class = 'Theme';
    public static $table_name = 'thm_themes';
    public static $table_primary_key = 'thm_theme_id';
    protected static $default_options = array();
    
    protected function getMultiResults($only_count = false, $debug = false) {
        $filters = [];
        
        if (isset($this->options['thm_is_active'])) {
            $filters['thm_is_active'] = [$this->options['thm_is_active'], PDO::PARAM_BOOL];
        }
        
        if (isset($this->options['thm_receives_upgrades'])) {
            $filters['thm_receives_upgrades'] = [$this->options['thm_receives_upgrades'], PDO::PARAM_BOOL];
        }

        if (isset($this->options['thm_is_system'])) {
            $filters['thm_is_system'] = [$this->options['thm_is_system'], PDO::PARAM_BOOL];
        }

        if (isset($this->options['thm_status'])) {
            $filters['thm_status'] = [$this->options['thm_status'], PDO::PARAM_STR];
        }
        
        return $this->_get_resultsv2('thm_themes', $filters, $this->order_by, $only_count, $debug);
    }
}
?>