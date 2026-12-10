<?php
require_once(__DIR__ . '/ComponentBase.php');

/**
 * PluginHelper - Manages plugin metadata and provides helper functions
 * Extends ComponentBase for common functionality
 *
 * @version 1.9.1 - validate() reports a dependency check that cannot be run as written (PluginProvisioning::errorsFor)
 * @version 1.9.0 - validate() reports a vault obligation with no entry, and an entry with no obligation (VaultDeclaredHooks, specs/declared_registration.md WP6)
 * @version 1.8.0 - validate() reports what is wrong with a "contracts" block; forgetActiveSet() drops PluginContracts' entries too (specs/declared_registration.md WP1)
 * @version 1.7.0 - url() and areaPath(): links to a plugin area's pages, built from the word the site gave the area (PluginAreas)
 * @version 1.6.0 - isPluginName() and activePluginRows(): a plg_plugins row whose name is not a folder name is never active and never becomes a path (unseal_daemon.md C3)
 * @version 1.5.0 - validate() refuses a menu entry's 'permission': who sees an entry is who may open its page
 * @version 1.4.0 - getAvailablePlugins() skips a sandboxed plugin's folder (SandboxPlugins): it has no
 *   plugin.json and nothing in it is loaded natively. isActiveOfEitherKind() for the few questions about any plugin
 * @version 1.3.0 - validate() reports malformed or colliding "fileSources" declarations
 * @version 1.2.0 - activePluginNames(): the active plugins, or an exception when they cannot be read. The
 *   class autoloader caches a map per active set, and "the database did not answer" read as "nothing is
 *   active" let it cache a map with no plugins in it: getjoinery's server_manager classes stopped
 *   resolving after a restart (B47, 10-10). isPluginActive() keeps answering false then, for its callers.
 * @version 1.1.0 - the active set is read once per request (activeSet()) and
 *   every isActive() answers from it; a request asked "is this plugin active?"
 *   some fifteen times (once per plugin dir just to list the active ones) and
 *   ran a COUNT for each. Plugin::save() forgets the set, so a row saved in
 *   this process is seen by the next ask.
 */
class PluginHelper extends ComponentBase {
    protected $componentType = 'plugin';
    
    private static $instances = [];

    /** plugin name => true for every row with plg_active = 1; null until read. */
    private static $active_set = null;
    
    /**
     * Private constructor for singleton pattern
     */
    private function __construct($pluginName) {
        $this->name = $pluginName;
        $this->basePath = "plugins/{$pluginName}";
        $this->manifestPath = PathHelper::getIncludePath("{$this->basePath}/plugin.json");
        
        // Load manifest (will throw exception if not found/invalid)
        $this->loadManifest();
    }
    
    /**
     * Get PluginHelper instance for a plugin (singleton pattern)
     */
    public static function getInstance($pluginName) {
        if (!$pluginName) {
            throw new Exception("Plugin name is required");
        }
        
        if (!isset(self::$instances[$pluginName])) {
            self::$instances[$pluginName] = new self($pluginName);
        }
        
        return self::$instances[$pluginName];
    }
    
    /**
     * Check if plugin is currently active
     */
    protected function isActive() {
        $settings = Globalvars::get_instance();

        // If this plugin is the active theme provider, it's always active
        $theme_template = $settings->get_setting('theme_template');
        $active_plugin = $settings->get_setting('active_theme_plugin');
        if ($theme_template === 'plugin' && $active_plugin === $this->name) {
            return true;
        }

        return isset(self::activeSet()[$this->name]);
    }

    /**
     * The names of every active plugin, read from plg_plugins once per
     * request. Not a cache across requests: nothing outlives the process.
     *
     * @return array name => true
     */
    private static function activeSet() {
        if (self::$active_set !== null) {
            return self::$active_set;
        }
        $set = [];
        // SAFETY: plg_plugins may not exist yet (initial setup, migrations) —
        // then nothing is active, and the empty answer is not kept, so the
        // table appearing later in the same process is seen.
        try {
            $dblink = DbConnector::get_instance()->get_db_link();
            $q = $dblink->query("SELECT plg_name FROM plg_plugins WHERE plg_active = 1");
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) {
                if (self::isPluginName($name)) $set[$name] = true;
            }
        } catch (PDOException $e) {
            return [];
        }
        self::$active_set = $set;
        return $set;
    }

    /**
     * The names of the active plugins, sorted: every plg_plugins row with
     * plg_active = 1, and the active theme provider, which is always active.
     *
     * Unlike isPluginActive(), which answers false when it cannot tell, this
     * throws: a caller that keeps the answer (the class autoloader's cached
     * map) must be able to tell "nothing is active" from "the database did not
     * answer".
     *
     * @return string[]
     * @throws RuntimeException when the active set cannot be read
     */
    public static function activePluginNames() {
        if (self::$active_set === null) {
            try {
                $dblink = DbConnector::get_instance()->get_db_link();
                $q = $dblink->query("SELECT plg_name FROM plg_plugins WHERE plg_active = 1");
                $set = [];
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) {
                    if (self::isPluginName($name)) $set[$name] = true;
                }
                self::$active_set = $set;
            } catch (Throwable $e) {
                throw new RuntimeException('The active plugins cannot be read: ' . $e->getMessage(), 0, $e);
            }
        }
        $names = array_keys(self::$active_set);
        try {
            $settings = Globalvars::get_instance();
            $provider = $settings->get_setting('theme_template') === 'plugin'
                ? (string)$settings->get_setting('active_theme_plugin') : '';
        } catch (Throwable $e) {
            throw new RuntimeException('The active theme provider cannot be read: ' . $e->getMessage(), 0, $e);
        }
        if ($provider !== '' && !in_array($provider, $names, true)) {
            $names[] = $provider;
        }
        sort($names);
        return $names;
    }

    /**
     * Drop the remembered active set. Plugin::save() calls it, so an
     * activation or deactivation in this process is seen by the next ask.
     */
    public static function forgetActiveSet() {
        self::$active_set = null;
        PluginContracts::forgetActiveSet();
    }
    
    /**
     * The public address of a page a plugin area lists in its "pages"
     * (plugin.json "areas"), built from the word the site gave the area, or
     * null while the plugin is not active so the caller shows no link. Only
     * the plugin itself and plugins that list it in requires_plugins name it;
     * core and themes never do (specs/plugin_page_addresses.md §2.7).
     *
     * @param string $plugin   The plugin
     * @param string $area     The area's label
     * @param string $page     A key of the area's "pages"
     * @param array  $query    Query string values
     * @param bool   $absolute A full URL with the site's address
     * @return string|null
     * @throws InvalidArgumentException for an area or page key the plugin does not declare
     */
    public static function url(string $plugin, string $area, string $page, array $query = [], bool $absolute = false): ?string {
        return PluginAreas::url($plugin, $area, $page, $query, $absolute);
    }

    /**
     * The public address of a path under one of this plugin's areas, for the
     * plugin's own code: the area's word (or its fallback /{plugin}/{area})
     * plus $rest.
     *
     * @throws InvalidArgumentException for an area the plugin does not declare
     */
    public function areaPath(string $area, string $rest = ''): string {
        return PluginAreas::areaPath($this->name, $area, $rest);
    }

    /**
     * Validate plugin structure and requirements
     */
    public function validate() {
        $errors = [];
        
        // Check requirements
        $reqCheck = $this->checkRequirements();
        if ($reqCheck !== true) {
            $errors = array_merge($errors, $reqCheck);
        }
        
        // Check for plugin directory
        if (!is_dir(PathHelper::getIncludePath($this->basePath))) {
            $errors[] = "Plugin directory not found: {$this->basePath}";
        }
        
        // Manifest is mandatory and already validated in loadManifest()
        
        // Check for required manifest fields
        if (empty($this->manifestData['name'])) {
            $errors[] = "Plugin manifest missing required field: name";
        }
        
        // Check that plugin doesn't claim to provide theme functionality
        if (isset($this->manifestData['provides']) && in_array('theme', $this->manifestData['provides'])) {
            $errors[] = "Plugins cannot provide theme functionality. Use a separate theme in /theme/ directory.";
        }
        
        // Validate admin menu items if present
        $menuItems = $this->getAdminMenuItems();
        $seen_slugs = [];
        foreach ($menuItems as $index => $item) {
            $prefix = "adminMenu[{$index}]";

            if (empty($item['slug']) || !is_string($item['slug'])) {
                $errors[] = "{$prefix}: missing required field 'slug'";
            } elseif (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $item['slug'])) {
                $errors[] = "{$prefix}: slug must contain only lowercase letters, numbers, and hyphens";
            } elseif (strlen($item['slug']) > 32) {
                $errors[] = "{$prefix}: slug exceeds 32 characters";
            } elseif (strpos($item['slug'], 'core-') === 0) {
                $errors[] = "{$prefix}: slug must not start with 'core-' (reserved for core menu items)";
            } elseif (in_array($item['slug'], $seen_slugs)) {
                $errors[] = "{$prefix}: duplicate slug '{$item['slug']}'";
            } else {
                $seen_slugs[] = $item['slug'];
            }

            if (empty($item['title']) || !is_string($item['title'])) {
                $errors[] = "{$prefix}: missing required field 'title'";
            } elseif (strlen($item['title']) > 32) {
                $errors[] = "{$prefix}: title exceeds 32 characters";
            }

            if (!isset($item['order']) || !is_int($item['order'])) {
                $errors[] = "{$prefix}: missing or non-integer 'order'";
            }

            if (isset($item['url']) && is_string($item['url']) && preg_match('/\.php/', $item['url'])) {
                $errors[] = "{$prefix}: url must not contain .php extension";
            }

            if (array_key_exists('permission', $item)) {
                $errors[] = "{$prefix}: a menu entry has no 'permission': it shows to whoever may open its page";
            }

            if (isset($item['parent']) && isset($item['items'])) {
                $errors[] = "{$prefix}: cannot have both 'parent' and 'items'";
            }

            // Validate nested items
            if (isset($item['items']) && is_array($item['items'])) {
                foreach ($item['items'] as $childIndex => $child) {
                    $childPrefix = "{$prefix}.items[{$childIndex}]";

                    if (empty($child['slug']) || !is_string($child['slug'])) {
                        $errors[] = "{$childPrefix}: missing required field 'slug'";
                    } elseif (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $child['slug'])) {
                        $errors[] = "{$childPrefix}: slug must contain only lowercase letters, numbers, and hyphens";
                    } elseif (strpos($child['slug'], 'core-') === 0) {
                        $errors[] = "{$childPrefix}: slug must not start with 'core-' (reserved for core menu items)";
                    } elseif (in_array($child['slug'], $seen_slugs)) {
                        $errors[] = "{$childPrefix}: duplicate slug '{$child['slug']}'";
                    } else {
                        $seen_slugs[] = $child['slug'];
                    }

                    if (empty($child['title']) || !is_string($child['title'])) {
                        $errors[] = "{$childPrefix}: missing required field 'title'";
                    }

                    if (!isset($child['order']) || !is_int($child['order'])) {
                        $errors[] = "{$childPrefix}: missing or non-integer 'order'";
                    }

                    if (isset($child['url']) && is_string($child['url']) && preg_match('/\.php/', $child['url'])) {
                        $errors[] = "{$childPrefix}: url must not contain .php extension";
                    }
                }
            }
        }

        // Validate profile and settings menu items if present. Both are flat
        // lists; profile/settings entries may name a 'parent' slug (one level)
        // but never nest 'items'.
        $flat_menus = [
            'profileMenu'  => $this->getProfileMenuItems(),
            'settingsMenu' => $this->getSettingsMenuItems(),
        ];
        foreach ($flat_menus as $menu_kind => $flat_items) {
        foreach ($flat_items as $index => $item) {
            $prefix = "{$menu_kind}[{$index}]";

            if (empty($item['slug']) || !is_string($item['slug'])) {
                $errors[] = "{$prefix}: missing required field 'slug'";
            } elseif (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $item['slug'])) {
                $errors[] = "{$prefix}: slug must contain only lowercase letters, numbers, and hyphens";
            } elseif (strlen($item['slug']) > 32) {
                $errors[] = "{$prefix}: slug exceeds 32 characters";
            } elseif (strpos($item['slug'], 'core-') === 0) {
                $errors[] = "{$prefix}: slug must not start with 'core-' (reserved for core menu items)";
            } elseif (in_array($item['slug'], $seen_slugs)) {
                $errors[] = "{$prefix}: duplicate slug '{$item['slug']}'";
            } else {
                $seen_slugs[] = $item['slug'];
            }

            if (empty($item['title']) || !is_string($item['title'])) {
                $errors[] = "{$prefix}: missing required field 'title'";
            } elseif (strlen($item['title']) > 32) {
                $errors[] = "{$prefix}: title exceeds 32 characters";
            }

            if (!isset($item['order']) || !is_int($item['order'])) {
                $errors[] = "{$prefix}: missing or non-integer 'order'";
            }

            if (empty($item['url']) || !is_string($item['url'])) {
                $errors[] = "{$prefix}: missing required field 'url'";
            } elseif (preg_match('/\.php/', $item['url'])) {
                $errors[] = "{$prefix}: url must not contain .php extension";
            }

            if (array_key_exists('permission', $item)) {
                $errors[] = "{$prefix}: a menu entry has no 'permission': it shows to whoever may open its page";
            }

            if (isset($item['visibility']) && !in_array($item['visibility'], ['in', 'out', 'both'], true)) {
                $errors[] = "{$prefix}: visibility must be 'in', 'out', or 'both'";
            }

            if (isset($item['items'])) {
                $errors[] = "{$prefix}: {$menu_kind} items must be flat — nested 'items' are not supported";
            }
            if (isset($item['parent']) && (!is_string($item['parent']) || $item['parent'] === '')) {
                $errors[] = "{$prefix}: 'parent' must be a non-empty slug string";
            }
        }
        }

        // File origin tags: well-formed, not core's, not another plugin's
        foreach (FileSourceDeclarations::errorsFor($this->name) as $error) {
            $errors[] = $error;
        }

        // What the plugin implements: every contract declared, every entry well formed
        foreach (PluginContracts::errorsFor($this->name) as $error) {
            $errors[] = $error;
        }

        // What it owes the vault and what it lists for it agree
        foreach (VaultDeclaredHooks::errorsFor($this->name) as $error) {
            $errors[] = $error;
        }

        // Each dependency check it lists can be run as written
        foreach (PluginProvisioning::errorsFor($this->name) as $error) {
            $errors[] = $error;
        }

        // Validate API endpoints if present
        $endpoints = $this->getApiEndpoints();
        foreach ($endpoints as $index => $endpoint) {
            if (empty($endpoint['path']) || empty($endpoint['method'])) {
                $errors[] = "API endpoint {$index} missing required fields (path, method)";
            }
        }
        
        return empty($errors) ? true : $errors;
    }
    
    /**
     * Remove all deletion rules for this plugin's models
     * Public so it can be called during plugin uninstall
     */
    public function removePluginDeletionRules() {
        require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));

        try {
            // Get all model files for this plugin
            $plugin_data_dir = $this->getIncludePath('data');
            if (!is_dir($plugin_data_dir)) {
                return; // No data models to clean up
            }

            $db = DbConnector::get_instance()->get_db_link();

            // Find all *_class.php files in plugin's data directory
            $files = glob($plugin_data_dir . '/*_class.php');
            foreach ($files as $file) {
                require_once($file);

                // Extract class name from filename
                $basename = basename($file, '.php');
                $class_name = str_replace('_class', '', $basename);
                $class_name = implode('', array_map('ucfirst', explode('_', $class_name)));

                // Check if class exists and has tablename
                if (class_exists($class_name)) {
                    $reflection = new ReflectionClass($class_name);
                    if ($reflection->hasProperty('tablename')) {
                        $table = $reflection->getStaticPropertyValue('tablename');

                        // Delete all rules where this table is the target
                        $stmt = $db->prepare("DELETE FROM del_deletion_rules WHERE del_target_table = ?");
                        $stmt->execute([$table]);
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Failed to remove deletion rules for plugin {$this->name}: " . $e->getMessage());
        }
    }

    /**
     * Register deletion rules for all active plugins
     * This is useful when rebuilding the deletion rules system
     *
     * @return array Warning strings from DeletionRule::registerModelsFromDiscovery()
     *   for any declared $foreign_key_actions override that couldn't be registered
     */
    public static function registerAllActiveDeletionRules() {
        require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));
        require_once(PathHelper::getIncludePath('data/plugins_class.php'));

        // Get all active plugins
        $plugins = self::activePluginRows();

        $warnings = [];
        foreach ($plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            try {
                $warnings = array_merge($warnings, DeletionRule::registerModelsFromDiscovery([
                    'include_plugins' => true,
                    'plugin_filter' => $plugin_name
                ]));
            } catch (Exception $e) {
                error_log("Failed to register deletion rules for plugin {$plugin_name}: " . $e->getMessage());
            }
        }
        return $warnings;
    }

    // Plugin-specific getters

    /**
     * Get plugin admin menu items declared in plugin.json
     * @return array The adminMenu array from the manifest
     */
    public function getAdminMenuItems() {
        return $this->manifestData['adminMenu'] ?? [];
    }

    /**
     * Get plugin profile (user dropdown) menu items declared in plugin.json
     * @return array The profileMenu array from the manifest
     */
    public function getProfileMenuItems() {
        return $this->manifestData['profileMenu'] ?? [];
    }

    /**
     * Get plugin member-settings rail items declared in plugin.json.
     * These render in the /profile/settings hub's left nav.
     * @return array The settingsMenu array from the manifest
     */
    public function getSettingsMenuItems() {
        return $this->manifestData['settingsMenu'] ?? [];
    }

    /**
     * Get plugin setting declarations from plugin.json.
     * Returns [['name' => 'foo_bar', 'default' => '1'], ...].
     */
    public function getDeclaredSettings() {
        return $this->manifestData['settings'] ?? [];
    }

    /**
     * Get plugin API endpoints
     */
    protected function getApiEndpoints() {
        return $this->manifestData['apiEndpoints'] ?? [];
    }

    /**
     * Setting names this plugin declares as vault-gated — changing them redirects
     * protected mail's plaintext, so the core settings-save refuses them without
     * an open unlock window (specs/mailbox_security_levels.md § Vault-Gated
     * Settings). Declared in plugin.json under `vaultGatedSettings`.
     * @return string[]
     */
    public function getVaultGatedSettings() {
        return $this->manifestData['vaultGatedSettings'] ?? [];
    }
    
    /**
     * Get all available plugins with their helpers
     */
    public static function getAvailablePlugins() {
        $plugins = [];
        $pluginDir = PathHelper::getIncludePath('plugins');
        
        if (is_dir($pluginDir)) {
            $directories = glob($pluginDir . '/*', GLOB_ONLYDIR);
            foreach ($directories as $dir) {
                $pluginName = basename($dir);
                // A sandboxed plugin has no plugin.json: native loading
                // takes nothing from its folder (SandboxPlugins).
                if (SandboxPlugins::isSandboxedDir($dir)) {
                    continue;
                }
                try {
                    $plugins[$pluginName] = self::getInstance($pluginName);
                } catch (Exception $e) {
                    // Skip plugins without valid manifests
                    error_log("Plugin {$pluginName} skipped: " . $e->getMessage());
                    continue;
                }
            }
        }
        
        return $plugins;
    }
    
    /**
     * Get all active plugins
     */
    public static function getActivePlugins() {
        $activePlugins = [];
        $allPlugins = self::getAvailablePlugins();
        
        foreach ($allPlugins as $name => $plugin) {
            if ($plugin->isActive()) {
                $activePlugins[$name] = $plugin;
            }
        }
        
        return $activePlugins;
    }
    
    /**
     * Get plugin display name for UI
     */
    public function getPluginName() {
        // Use plugin's display name from manifest, or plugin directory name
        return $this->get('name', $this->name);
    }
    
    /**
     * Build <link> tags for the stylesheets declared by every active plugin.
     *
     * A plugin opts a stylesheet into global loading by listing it under the
     * "styles" key of its plugin.json (paths relative to the plugin root, e.g.
     * "assets/css/myplugin.css"). Each declared sheet loads on every page while
     * the plugin is active. The sheets are sent as one file,
     * /assets/plugin-styles.css, whose URL changes when any sheet does
     * (PluginStyleBundle); a sheet that cannot be joined into it is linked on
     * its own, cache-busted by file mtime. Sheets are expected to scope their
     * rules (.jy-ui .jy-{plugin}-* or a distinctive prefix) so global loading
     * is inert until the markup opts in.
     *
     * Emitted after the kit (render_base_assets) and before the theme stylesheet,
     * so plugin rules sit on the kit tokens and the theme can still override.
     *
     * @return string Concatenated <link> tags (empty string if none).
     */
    public static function renderActivePluginStyleLinks() {
        return PluginStyleBundle::links();
    }


    /**
     * Check if a plugin is active (static convenience method)
     */
    /**
     * Whether a string can name a plugin: a plain folder name. A plugin's name
     * is prefixed onto files that get required (sync.php, data/*_class.php),
     * and a plg_plugins row can be written without the installer's check, so
     * every name read from a row is held to this before it becomes a path
     * (unseal_daemon.md C3).
     */
    public static function isPluginName($name): bool {
        return is_string($name) && preg_match('/^[A-Za-z0-9_-]+\z/', $name) === 1;
    }

    /**
     * The active plg_plugins rows whose name is a plugin name. A row that is
     * not is logged and left out: nothing is built from it.
     *
     * @return Plugin[]
     */
    public static function activePluginRows(): array {
        $rows = array();
        foreach (new MultiPlugin(['plg_active' => 1]) as $row) {
            $name = $row->get('plg_name');
            if (!self::isPluginName($name)) {
                error_log('[plugins] an active plg_plugins row names ' . json_encode($name) . ', which is not a plugin name; it is skipped');
                continue;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public static function isPluginActive($pluginName) {
        try {
            $plugin = self::getInstance($pluginName);
            return $plugin->isActive();
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Whether a plugin of either kind, native or sandboxed (SandboxPlugins),
     * is active. For the questions asked of any plugin: its declared
     * settings, its API models, its secrets. A check for a plugin by name
     * means its PHP is here, and asks isPluginActive(), which a sandboxed
     * plugin never answers.
     */
    public static function isActiveOfEitherKind($pluginName) {
        return self::isPluginActive($pluginName) || SandboxPlugins::isActive((string)$pluginName);
    }
    
    /**
     * Check if this plugin is currently the active theme provider
     * @return bool
     */
    public function isActiveThemeProvider() {
        $settings = Globalvars::get_instance();
        $theme_template = $settings->get_setting('theme_template');
        $active_plugin = $settings->get_setting('active_theme_plugin');
        
        return $theme_template === 'plugin' && $active_plugin === $this->name;
    }
    
}