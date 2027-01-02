<?php
require_once(__DIR__ . '/../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/AbstractExtensionManager.php'));
require_once(PathHelper::getIncludePath('data/plugins_class.php'));
require_once(PathHelper::getIncludePath('data/plugin_dependencies_class.php'));
require_once(PathHelper::getIncludePath('data/plugin_migrations_class.php'));
require_once(PathHelper::getIncludePath('data/settings_class.php'));

/**
 * PluginManager - Comprehensive plugin management including installation,
 * activation, dependencies, and migrations
 *
 * This consolidated class replaces the previous multi-class structure with
 * a single cohesive manager that extends AbstractExtensionManager
 *
 * @version 1.56 - a plugin whose folder is missing is switched off whatever needs it: a plugin that requires it goes off
 *                first and comes back on with it, and the theme holds neither on
 * @version 1.55 - uninstall asks first whose the settings, tables and credential purposes in a plugin's files are, and
 *                leaves what core or another plugin holds; a refused install leaves the row's installed stamp as it was
 * @version 1.54 - what a backup cannot bring back (a view, a trigger, a function) is refused when a plugin's migration makes it at
 *                 install or activation, and named by every sync (BackupSchemaCheck)
 * @version 1.53 - uninstall puts a homepage setting that names one of the plugin's pages back to its default
 * @version 1.52 - a missing folder never costs a plugin its records: sync() switches one that is on off, marks its row and
 *                switches it on again once the files are back (filesCameBack()); it uninstalls only a row nobody ever
 *                installed (pluginsWithFilesGone()). Switching a plugin on again leaves a scheduled task an admin
 *                switched off as it is (plg_metadata._suspended_tasks)
 * @version 1.51 - uninstall notes the last number each of the plugin's sequences gave and install goes on above it; uninstall
 *                clears what the plugin's records left in shared tables (PluginSharedRows)
 * @version 1.50 - recordFinishedRemovals(): an uninstalled plugin's row remembers that its files were removed, past the
 *                30 days root keeps the request's outcome
 * @version 1.49 - requestRemoval(): the root request that removes an uninstalled plugin's files, asked by uninstall()
 *                and again by Run removal again, with the install id each time
 * @version 1.48 - a plugin with no stored manifest is synced without a deprecation notice
 * @version 1.47 - activation (after its commit) and sync register the page blocks a plugin ships (views/components/)
 * @version 1.46 - reading a manifest no longer stamps plg_installed_time: only install() does
 * @version 1.45 - statusWhenNotStaleSql(): a sync puts a plugin the source lists again back from stale to active or inactive
 * @version 1.44 - the compatibility check (PluginCompatibility, spec plugin_compatibility_check): a switch-on is refused
 *                 while the plugin names what a plugin it is built on lacks; install stores what is missing and
 *                 switches off the plugins a replaced one no longer fits (switchOffByCheck); a sync brings a plugin
 *                 the check switched off back on once it fits (compatibilityComeBack); uninstall clears what was stored
 * @version 1.43 - a plugin's kind, uses and extends lines are checked when it is validated (PluginRelations); an extension's parent
 *                counts as a plugin it depends on: required for activation, held on and installed while the extension is
 *                and sync warns of them for a plugin that is on
 * @version 1.42 - validation refuses, and sync warns of, a dependency check that cannot be run as written
 * @version 1.41 - validation refuses, and sync warns of, a vault obligation and vault hook entries that do not agree (VaultDeclaredHooks)
 * @version 1.40 - sync also names the internal contracts of a plugin Joinery did not build (PluginContracts::unreadFor)
 * @version 1.39 - sync names the contracts of an active plugin whose owner plugin is not installed (PluginContracts::uncheckedFor)
 * @version 1.38 - a plugin's "contracts" block is checked when it is validated, and reported for every active plugin on sync (PluginContracts, specs/declared_registration.md WP1)
 * @version 1.37 - status accepts 'development' (a version below 0.8)
 * @version 1.36 - sync() uninstalls a plugin that is off and whose folder is gone; uninstall() works from the row's
 *                stored manifest when the folder is gone
 * @version 1.35 - activation refuses a required extension that is not loaded and that host_apps.json does not
 *                approve for the plugin, and warns on an unapproved requires.packages name: the platform installs
 *                neither (ApprovedDependencies; specs/no_plugin_root.md B1)
 * @version 1.35 - sync ends with the once-per-site rewrite of links to moved plugin pages
 * @version 1.34 - sync follows each area's manifest word and fallback
 * @version 1.33 - areas (specs/plugin_page_addresses.md §2): install checks them and refuses a name a word holds; activation and sync give areas their words; sync reports words core now answers; uninstall deletes the words
 * @version 1.32 - activation refuses a plugin named like a core page only when the plugin also answers that page's address; sync warns when an active one starts to
 * @version 1.31 - uninstall retires the Fortress anchor seals of a sealed table before dropping it
 * @version 1.30 - migrations run behind DbConnector::savepoint_begin()/release()/rollback()
 * @version 1.29 - a sandboxed plugin's action descriptors are stored with its row at install (spec sandboxed_plugin_api_actions)
 * @version 1.28 - a sandboxed plugin's model files are read at sync and stored with its row at install (spec
 *                 sandboxed_plugin_model_files); install() refuses one while sandboxed plugins are switched off, and drops the
 *                 public pages an earlier install of its name left in the cache
 * @version 1.27 - activation refuses a plugin that requires an extension or package the platform does not run
 *                 (RefusedDependencies: ImageMagick)
 * @version 1.26 - activation refuses a plugin whose own vendor/ is not built as required, needs what this PHP
 *   lacks, or clashes with core's or another active plugin's libraries (specs/plugin_own_vendor.md WP3)
 * @version 1.25 - requires.composer is refused: a plugin ships its libraries in its own vendor/, so activation
 *   installs nothing and never needs root for them (specs/plugin_own_vendor.md WP4)
 * @version 1.24 - the menu prune counts a plugin on disk with no row as not active, so entries core declared before the plugin took them over do not outlive it
 * @version 1.23 - every install has an install id and a ledger of what it made (PluginInstallIdentity, spec
 *                plugin_install_identity): install finishes the earlier install's ledger before it makes its
 *                own id, each step records what it made, uninstall removes everything in the ledger, and the
 *                root removal request carries the id
 * @version 1.22 - activation runs the plugin's pending migrations, so one shipped while it was off does not wait for the next deploy; a migration whose up function returns false fails install and activation; lastActivationMigrations()
 * @version 1.21 - uninstall() queues run_plugin_remover in place of remove_plugin when the plugin's manifest declares a host_remover: one request runs the remover and then removes the files (specs/plugin_host_removal.md D6)
 * @version 1.20 - sync, syncTables, the namespace check and activation's hook pass iterate PluginHelper::activePluginRows(); runSyncHook() refuses a name that is not a plugin name (unseal_daemon.md C3)
 * @version 1.19 - activate() loads the newly active plugin's bootstrap before its content packs save anything
 * @version 1.19 - an uploaded sandboxed package is refused while sandboxed plugins are switched off (SandboxPlugins::enabled())
 * @version 1.18 - a plugin's content packs (content_packs/{pack}/) land once per install: after its activation
 *                commits, and at sync for one not yet applied (PluginContentPacks)
 * @version 1.17 - getDependents() reads each installed plugin's live manifest; the stored dependency rows missed a depends added after activation, so store could be deactivated under event_manager; deactivation counts only active dependents
 * @version 1.16 - sync()'s table_messages are the schema changes it made, and nothing else: every table step's errors and warnings go to warnings (routeTableStep)
 * @version 1.15 - sync() reports each plugin migration it ran with its outcome (migrations_run: applied, failed or deferred), and words a deferred or failed one as such instead of 'applied'
 * @version 1.14 - sync() takes every plugin that is not active out of the menus (pruneInactivePluginMenus): the slugs it recorded and the slugs its manifest declares
 * @version 1.13 - uninstall() deletes the app credentials of the purposes the plugin declares (appAccess)
 * @version 1.12 - RESERVED_NAMES (adds 'core'), shared with the sandboxed manifest; liveManifest() reads a sandboxed plugin's manifest.json; install() over an active sandboxed plugin reconciles what it owns with its new manifest
 * @version 1.11 - a sandboxed plugin (SandboxPlugins) is validated, described, activated, deactivated,
 *               uninstalled and synced through SandboxPluginManager where a native one reads plugin.json or PHP
 * @version 1.10 - fileSources are checked when a plugin is validated (a clash with core or an active plugin refuses it) and reported on every sync
 * @version 1.9 - sync() retries a plugin left in 'error' by a failed install once its files change (retryErroredPlugins),
 *               so a fix that ships does not leave the plugin waiting for someone to press Repair
 * @version 1.8 - a plugin's PHP migrations run with its own classes resolvable (ClassAutoloader::allowPlugin),
 *               so a first install, which migrates before activation, can use them
 * @version 1.7 - a dependency or conflict is judged active by plg_active (Plugin::is_active()),
 *                never plg_status, which can read 'stale' while the plugin runs
 * @version 1.6 - uninstall() prunes the deletion rules that named the tables it
 *                dropped; a rule about a table that is gone refuses every delete
 *                of its source (a file, a user) until the registry is rebuilt
 * @version 1.5 - uninstall() keeps the row as the record (`uninstalled`,
 *                plg_uninstalled_time) and asks root to remove the files
 *                (RootRequest 'remove_plugin'); refuses an is_system plugin;
 *                install() clears the record; getDependents() counts only
 *                installed plugins (specs/post_release_fleet_defects.md B1)
 * @version 1.4 - activate() creates the plugin's declared unique constraints
 *                and indexes, the pass sync() runs on every deploy; a plugin
 *                activated by hand no longer waits for the next deploy to get
 *                its unique_with indexes
 * @version 1.3 - refreshFromUpstream() and refuse_from_web() live on
 *                AbstractExtensionManager, so a theme fetches and verifies the
 *                same way (specs/package_signing.md WP4)
 * @version 1.2 - refreshFromUpstream() sets the old copy aside as
 *                plugins/.refresh-<name>-<pid> and sweeps stale ones first, so
 *                a crash mid-refresh leaves nothing plugin-shaped for a sync
 *                to register (review round 1, R2)
 * @version 1.1 - refreshFromUpstream() downloads into a root-owned working
 *                directory, verifies the package there (PackageSignature) and
 *                only then replaces plugins/<name>; anything but `signed`
 *                throws PackageUnverifiedException and the on-disk copy is
 *                untouched (specs/package_signing.md WP2). Returns whether it
 *                placed anything.
 */
class PluginManager extends AbstractExtensionManager {

    /**
     * Names no plugin of either kind may take: URL segments the system owns
     * (plugin names appear in /{name}/* and /profile/{name}/*), and 'core',
     * the source name of the core's own settings and declarations.
     */
    const RESERVED_NAMES = ['profile', 'admin', 'login', 'ajax', 'api', 'assets', 'theme',
                            'plugins', 'views', 'uploads', 'utils', 'tests', 'docs', 'specs',
                            'migrations', 'data', 'includes', 'logic', 'adm', 'core'];
    
    private static $instance = null;
    
    /** @var array<string,string> plugin => the install id install() is making, before its row is saved */
    private $installing_ids = array();

    /** @var array<string,bool> plugins being switched on with the compatibility check left out (see activateUnchecked()) */
    private $unchecked_activation = array();

    /** @var array<string,bool> plugins being switched off without their deactivate.php (see switchOffByCheck()) */
    private $hookless_deactivation = array();

    /** @var array<string,bool> plugins being switched off over missing files: the theme holds none of them on (see switchOffWithoutFiles()) */
    private $without_files = array();

    /** @var array<string,array> plugin => the state its row gets when the compatibility check switches it off, written in the same transaction */
    private $check_deactivation = array();

    public function __construct() {
        parent::__construct();
        $this->extension_type = 'plugin';
        $this->extension_dir = 'plugins';
        $this->manifest_filename = 'plugin.json';
        $this->table_prefix = 'plg';
        $this->model_class = 'Plugin';
        $this->multi_model_class = 'MultiPlugin';
    }
    
    /**
     * Get singleton instance
     * @return PluginManager
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    // ========== Base Class Implementation ==========
    
    /**
     * Get additional reserved names for plugins
     * @return array
     */
    protected function getAdditionalReservedNames() {
        return array('theme', 'themes', 'core', 'system');
    }
    
    /**
     * Get default status for new plugins
     * @return string
     */
    protected function getDefaultStatus() {
        return 'inactive';
    }
    
    /**
     * Find and validate plugin manifest
     * @param string $temp_dir Temporary directory containing extracted files
     * @return array Contains 'root', 'manifest', and 'name'
     */
    protected function findAndValidateManifest($temp_dir) {
        $manifest_path = null;
        $plugin_name = null;
        $plugin_root = null;

        // A sandboxed package, judged by its contents alone (exactly
        // manifest.json and src/), at the top or in one folder: named by
        // its validated manifest, never by anything else in it.
        $candidates = array($temp_dir);
        foreach (scandir($temp_dir) as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir("$temp_dir/$entry") && !is_link("$temp_dir/$entry")) {
                $candidates[] = "$temp_dir/$entry";
            }
        }
        foreach ($candidates as $candidate) {
            if (SandboxPlugins::isSandboxedDir($candidate)) {
                SandboxPlugins::demandEnabled();
                $sandbox = SandboxManifest::fromFile($candidate . '/' . SandboxManifest::FILE);
                // Said here, when the package is staged; root asks again before it moves it.
                $why = PluginInstallIdentity::installRefusal($sandbox->name(), $this->getExtensionPath($sandbox->name()), $candidate);
                if ($why !== '') {
                    throw new Exception($why);
                }
                return array('root' => $candidate, 'manifest' => $sandbox->toArray(), 'name' => $sandbox->name());
            }
        }
        
        // Check root directory first
        if (file_exists("$temp_dir/plugin.json")) {
            $manifest_path = "$temp_dir/plugin.json";
            $plugin_root = $temp_dir;
        } else {
            // Look in first subdirectory
            $dirs = scandir($temp_dir);
            foreach ($dirs as $dir) {
                if ($dir == '.' || $dir == '..') continue;
                if (is_dir("$temp_dir/$dir") && file_exists("$temp_dir/$dir/plugin.json")) {
                    $manifest_path = "$temp_dir/$dir/plugin.json";
                    $plugin_root = "$temp_dir/$dir";
                    $plugin_name = $dir;
                    break;
                }
            }
        }
        
        if (!$manifest_path) {
            throw new Exception("No plugin.json found in uploaded file");
        }
        
        $manifest = json_decode(file_get_contents($manifest_path), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Invalid plugin.json: " . json_last_error_msg());
        }
        
        // Determine plugin name from manifest if not from directory
        if (!$plugin_name && isset($manifest['name'])) {
            $plugin_name = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($manifest['name']));
            if (!preg_match('/^[a-zA-Z]/', $plugin_name)) {
                $plugin_name = 'plugin_' . $plugin_name;
            }
        }
        
        if (!$plugin_name) {
            throw new Exception("Could not determine plugin name");
        }
        
        return array(
            'root' => $plugin_root,
            'manifest' => $manifest,
            'name' => $plugin_name
        );
    }
    
    /**
     * The installed copy's manifest: plugin.json, or a sandboxed plugin's
     * validated manifest.json (which carries no fork or system mark).
     */
    public function liveManifest($name) {
        if (SandboxPlugins::isSandboxedDir($this->getExtensionPath($name))) {
            try {
                return SandboxPlugins::manifest((string)$name)->toArray();
            } catch (SandboxManifestException $e) {
                return null;
            }
        }
        return parent::liveManifest($name);
    }

    /**
     * Load metadata from plugin.json into model.
     * Calls parent for manifest validation, then sets plugin-specific fields.
     *
     * @param Plugin $model Plugin model object
     * @param string $name Plugin name
     */
    protected function loadMetadataIntoModel($model, $name) {
        if (SandboxPlugins::isSandboxed((string)$name)) {
            $metadata = SandboxPluginManager::metadata((string)$name);
            if ($metadata === null) {
                $model->set('plg_install_error', 'Invalid ' . SandboxManifest::FILE);
                return;
            }
            // Its runtime keys stay (the tables it made, its menus), and the
            // model files read for this install are stored with the row.
            $stored = json_decode((string)$model->get('plg_metadata'), true);
            foreach (is_array($stored) ? $stored : array() as $key => $value) {
                if (is_string($key) && isset($key[0]) && $key[0] === '_') {
                    $metadata[$key] = $value;
                }
            }
            $read = SandboxModels::pending((string)$name);
            if ($read !== null) {
                $metadata[SandboxModels::METADATA_KEY] = $read;
            }
            // And its action descriptors, read with them.
            $actions = SandboxActions::pending((string)$name);
            if ($actions !== null) {
                $metadata[SandboxActions::METADATA_KEY] = $actions;
                SandboxActions::markStored((string)$name);
            }
            $model->set('plg_install_error', null);
        } else {
            $metadata = parent::loadMetadataIntoModel($model, $name);
            if ($metadata === false) return; // Error already set by parent
        }

        $json = json_encode($metadata);
        if ($json === false) {
            // Never a row's metadata replaced by nothing.
            throw new Exception("Plugin '$name': its metadata cannot be stored (" . json_last_error_msg() . ').');
        }
        $model->set('plg_metadata', $json);
        $model->set('plg_receives_upgrades', $metadata['receives_upgrades'] ?? true);
        $model->set('plg_is_system', $metadata['is_system'] ?? false);
        // plg_installed_time is install()'s alone: a row the sync registers
        // for a folder on disk was never installed.
    }

    /**
     * Returns the Multi class filter options for active plugins (used by sync() ghost detection).
     */
    protected function getActiveFilterOptions() {
        return array('plg_active' => 1);
    }
    
    /**
     * Refresh manifest-derived DB state from the live plugin.json.
     *
     * Replaces the plg_metadata cache with the live manifest, but preserves
     * runtime-only keys (prefixed with '_', e.g. _menu_slugs written by
     * saveMenuSlugsToMetadata()) carried over from the stored cache. Also
     * refreshes plg_is_system, and plg_receives_upgrades when the manifest
     * declares it (an absent key never clobbers the admin/preserve-on-deploy
     * flag). Saves only on change and returns that boolean — the contract
     * sync() relies on to count "N plugin(s) updated".
     *
     * @param Plugin $model Plugin model object
     * @param string $name Plugin name
     * @return bool True if a column changed and the row was saved
     */
    protected function updateExistingMetadata($model, $name) {
        $manifest = $model->get_plugin_metadata();
        if (!$manifest) return false;

        // Carry runtime-only '_'-prefixed keys over from the stored cache;
        // replace everything else with the live manifest.
        $merged = $manifest;
        $stored = json_decode((string)$model->get('plg_metadata'), true);
        if (is_array($stored)) {
            foreach ($stored as $key => $value) {
                if (is_string($key) && isset($key[0]) && $key[0] === '_') {
                    $merged[$key] = $value;
                }
            }
        }

        $desired = array(
            'plg_metadata'  => json_encode($merged),
            'plg_is_system' => $manifest['is_system'] ?? false,
        );
        if (isset($manifest['receives_upgrades'])) {
            $desired['plg_receives_upgrades'] = $manifest['receives_upgrades'];
        }

        $changed = false;
        foreach ($desired as $column => $value) {
            if ($model->get($column) != $value) {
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
    
    /**
     * Re-run the install of each named plugin that a failed install left in
     * 'error'. Only called with plugins whose files changed since the last sync,
     * so a plugin that keeps failing is tried once per change, never every sync.
     * A plugin that installs comes back inactive (activation stays with a person);
     * one that fails again keeps its error, now the newest message. A failure
     * here never stops the sync it runs in.
     *
     * @param string[] $names plugin names whose metadata changed
     * @return array plugin name => 'installed' or the error message
     */
    public function retryErroredPlugins(array $names) {
        $retried = array();
        foreach ($names as $name) {
            $plugin = Plugin::get_by_plugin_name($name);
            if (!$plugin || $plugin->get('plg_status') !== 'error') {
                continue;
            }
            try {
                $this->install($name, false);
                $retried[$name] = 'installed';
                error_log("Plugin '$name' was in error; its files changed and the install was retried: installed (inactive).");
            } catch (Throwable $e) {
                $retried[$name] = $e->getMessage();
                error_log("Plugin '$name' was in error; its files changed and the install was retried and failed again: " . $e->getMessage());
            }
        }
        return $retried;
    }

    // ========== Migration Handling ==========
    
    /**
     * Run all pending migrations for a plugin.
     * Supports both .sql files and PHP migrations.php (return [] with up/down closures).
     *
     * @param string $plugin_name Plugin name
     * @return array Results of migration runs
     */
    protected function runPendingMigrations($plugin_name) {
        require_once(PathHelper::getIncludePath('data/plugin_migrations_class.php'));

        $results = array();
        $migration_dir = PathHelper::getAbsolutePath("plugins/{$plugin_name}/migrations");

        if (!is_dir($migration_dir)) {
            return $results;
        }

        // What a migration makes (a table no class file names) goes in the
        // install's ledger, so uninstall drops it (PluginInstallIdentity).
        $install_id = $this->installing_ids[$plugin_name] ?? PluginInstallIdentity::idOf((string)$plugin_name);
        $relations_before = $install_id !== null ? PluginInstallIdentity::relations() : null;
        try {
            $results = $this->runPendingMigrationFiles($plugin_name, $migration_dir);
        } finally {
            if ($install_id !== null && $relations_before !== null) {
                PluginInstallIdentity::recordNewRelations((string)$plugin_name, $install_id, $relations_before);
            }
        }
        return $results;
    }

    /** runPendingMigrations()'s two runners, PHP then SQL. */
    private function runPendingMigrationFiles($plugin_name, $migration_dir) {
        $results = array();

        // Run PHP migrations (migrations.php with return [] format). They run
        // before the plugin is activated on its first install, and they use
        // the plugin's own classes, so those resolve for the length of the run.
        $php_migration_file = $migration_dir . '/migrations.php';
        if (file_exists($php_migration_file)) {
            ClassAutoloader::allowPlugin($plugin_name);
            try {
                $php_results = $this->runPhpMigrations($plugin_name, $php_migration_file);
            } finally {
                ClassAutoloader::forgetPlugin($plugin_name);
            }
            $results = array_merge($results, $php_results);
        }

        // Run SQL migration files
        $sql_files = glob($migration_dir . '/*.sql');
        if (!empty($sql_files)) {
            sort($sql_files);
            foreach ($sql_files as $file) {
                $sql_result = $this->runSqlMigration($plugin_name, $file);
                if ($sql_result !== null) {
                    $results[] = $sql_result;
                }
            }
        }

        return $results;
    }

    /**
     * Run PHP migrations from a migrations.php file.
     * Format: return [ ['id' => '...', 'version' => '...', 'up' => function($dbconnector) {...}], ... ]
     *
     * @param string $plugin_name Plugin name
     * @param string $file Path to migrations.php
     * @return array Results of migration runs
     */
    /**
     * Delete every app credential (an app password, say) of the purposes a
     * plugin declares under `appAccess`. Deactivating the plugin only makes
     * them refused (AppAccess); installing and activating it again would make
     * each one work again, so uninstall removes them. A purpose an active
     * plugin still declares is not this plugin's to sweep, nor is one in $kept,
     * which another plugin holds (purpose => holder).
     *
     * @return int how many were deleted
     */
    private function deleteAppCredentials($manifest, array $kept = array()) {
        $declared = (is_array($manifest) && is_array($manifest['appAccess'] ?? null)) ? $manifest['appAccess'] : array();
        $deleted = 0;
        foreach (array_keys($declared) as $purpose) {
            $purpose = (string)$purpose;
            if (!preg_match(AppAccess::NAME_PATTERN, $purpose) || AppAccess::isDeclared($purpose) || isset($kept[$purpose])) {
                continue;
            }
            foreach (new MultiApiKey(array('purpose' => $purpose)) as $key) {
                $key->permanent_delete();
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * What became of one migration a runner reported, and the line that says
     * so: deferred (nothing recorded, the next pass runs it), failed (an error,
     * or an up function that returned false), or applied.
     *
     * @return array [outcome, message]
     */
    /** The migrations the last activate() applied: [['plugin','id','outcome'], ...]. */
    private $activation_migrations = array();

    public function lastActivationMigrations(): array {
        return $this->activation_migrations;
    }

    private static function migrationOutcome($plugin_name, array $m) {
        $id = (string)($m['id'] ?? '');
        if (!empty($m['deferred'])) {
            return array('deferred', "$plugin_name: deferred $id to the next pass");
        }
        if (empty($m['success'])) {
            return array('failed', "$plugin_name: $id failed - " . ($m['error'] ?? 'its up function returned false'));
        }
        return array('applied', "$plugin_name: applied $id");
    }

    private function runPhpMigrations($plugin_name, $file) {
        $results = array();

        try {
            $migrations = require($file);
        } catch (Exception $e) {
            $results[] = array('success' => false, 'id' => 'load_error', 'error' => 'Failed to load migrations.php: ' . $e->getMessage());
            return $results;
        }

        if (!is_array($migrations)) {
            return $results;
        }

        $dbconnector = DbConnector::get_instance();

        foreach ($migrations as $migration) {
            $migration_id = $migration['id'] ?? null;
            $version = $migration['version'] ?? '0.0.0';

            if (!$migration_id) {
                continue;
            }

            // Check if already applied
            if ($this->isMigrationApplied($plugin_name, $migration_id)) {
                continue;
            }

            // Run the up function. Inside a wrapping transaction (install()),
            // a failed statement aborts the whole transaction in Postgres, which
            // would both mask the real error (every later statement reports
            // "current transaction is aborted") and block recording the failure.
            // A savepoint per migration keeps a failure contained to itself.
            $result = array('success' => false, 'id' => $migration_id);

            $dblink = $dbconnector->get_db_link();
            $use_savepoint = $dblink->inTransaction();
            $savepoint_mark = $use_savepoint ? DbConnector::savepoint_begin('plugin_migration') : 0;
            try {
                $up = $migration['up'] ?? null;
                if (is_callable($up)) {
                    $up_result = $up($dbconnector);
                    // A migration may return 'defer' when it cannot run yet —
                    // typically because it needs a plugin column that this same
                    // update_database pass only creates AFTER migrations run.
                    // Deferring records nothing, so the migration stays pending
                    // and the next pass runs it for real. Returning normally
                    // from a guard branch instead would mark it applied and it
                    // would never complete.
                    if ($up_result === 'defer') {
                        if ($use_savepoint) {
                            DbConnector::savepoint_release('plugin_migration', $savepoint_mark);
                        }
                        $results[] = array('success' => true, 'id' => $migration_id, 'deferred' => true);
                        continue;
                    }
                    $result['success'] = ($up_result !== false);
                } else {
                    $result['success'] = true; // No up function — nothing to do
                }
                if ($use_savepoint) {
                    DbConnector::savepoint_release('plugin_migration', $savepoint_mark);
                }
            } catch (Throwable $e) {
                $result['success'] = false;
                $result['error'] = $e->getMessage();
                if ($use_savepoint) {
                    DbConnector::savepoint_rollback('plugin_migration', $savepoint_mark);
                }
            }

            // Record the migration
            $record = new PluginMigration(NULL);
            $record->set('plm_plugin_name', $plugin_name);
            $record->set('plm_migration_id', $migration_id);
            $record->set('plm_version', $version);
            $record->set('plm_applied_time', gmdate('Y-m-d H:i:s'));
            $record->set('plm_status', $result['success'] ? 'applied' : 'error');
            if (!empty($result['error'])) {
                $record->set('plm_error_message', $result['error']);
            }
            $record->save();

            $results[] = $result;
        }

        return $results;
    }

    /**
     * Run a single .sql migration file if not already applied.
     *
     * @param string $plugin_name Plugin name
     * @param string $file Path to .sql file
     * @return array|null Result, or null if already applied
     */
    private function runSqlMigration($plugin_name, $file) {
        $filename = basename($file);
        $migration_id = 'sql_' . $filename;

        // Check if already applied
        if ($this->isMigrationApplied($plugin_name, $migration_id)) {
            return null;
        }

        $result = array('success' => false, 'id' => $migration_id);

        // Savepoint per migration for the same reason as runPhpMigrations: a
        // failure inside a wrapping transaction must not poison the transaction
        // or mask its own error message.
        $dblink = DbConnector::get_instance()->get_db_link();
        $use_savepoint = $dblink->inTransaction();
        $savepoint_mark = $use_savepoint ? DbConnector::savepoint_begin('plugin_migration') : 0;
        try {
            $sql = file_get_contents($file);
            if (empty(trim($sql))) {
                $result['success'] = true;
            } else {
                $dblink->exec($sql);
                $result['success'] = true;
            }
            if ($use_savepoint) {
                DbConnector::savepoint_release('plugin_migration', $savepoint_mark);
            }
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
            if ($use_savepoint) {
                DbConnector::savepoint_rollback('plugin_migration', $savepoint_mark);
            }
        }

        // Record the migration
        $record = new PluginMigration(NULL);
        $record->set('plm_plugin_name', $plugin_name);
        $record->set('plm_migration_id', $migration_id);
        $record->set('plm_version', '0.0.0');
        $record->set('plm_applied_time', gmdate('Y-m-d H:i:s'));
        $record->set('plm_status', $result['success'] ? 'applied' : 'error');
        if (!empty($result['error'])) {
            $record->set('plm_error_message', $result['error']);
        }
        $record->save();

        return $result;
    }

    /**
     * Check if a migration has already been applied.
     *
     * @param string $plugin_name Plugin name
     * @param string $migration_id Migration identifier
     * @return bool
     */
    private function isMigrationApplied($plugin_name, $migration_id) {
        $db = DbConnector::get_instance()->get_db_link();
        $sql = "SELECT COUNT(*) as cnt FROM plm_plugin_migrations
                WHERE plm_plugin_name = ? AND plm_migration_id = ? AND plm_status = 'applied'";
        $stmt = $db->prepare($sql);
        $stmt->execute([$plugin_name, $migration_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ($row['cnt'] > 0);
    }
    
    // ========== Dependency Validation ==========
    
    /**
     * Validate all dependencies for a plugin
     * @param string $plugin_name Plugin name to validate
     * @return array Validation results with 'valid', 'errors', and 'warnings'
     */
    protected function validatePlugin($plugin_name) {
        if (SandboxPlugins::isSandboxed((string)$plugin_name)) {
            return SandboxPluginManager::validate((string)$plugin_name);
        }
        $results = array(
            'valid' => true,
            'errors' => array(),
            'warnings' => array()
        );
        
        // Get plugin manifest
        $manifest_path = PathHelper::getAbsolutePath("plugins/{$plugin_name}/plugin.json");
        if (!file_exists($manifest_path)) {
            $results['valid'] = false;
            $results['errors'][] = "Plugin manifest not found";
            return $results;
        }
        
        $manifest = json_decode(file_get_contents($manifest_path), true);
        if (json_last_error() !== JSON_ERROR_NONE || !$manifest) {
            $results['valid'] = false;
            $results['errors'][] = "Invalid plugin manifest";
            return $results;
        }

        // File origin tags: well formed, not core's, and not a tag an active
        // plugin already owns — two owners would silently hide one plugin's
        // files from every file listing.
        require_once(PathHelper::getIncludePath('includes/FileSourceDeclarations.php'));
        FileSourceDeclarations::reset();
        $active_others = array_values(array_diff(array_keys(PluginHelper::getActivePlugins()), array($plugin_name)));
        foreach (FileSourceDeclarations::errorsFor($plugin_name, $active_others) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // What the plugin implements ("contracts"): a contract nobody declared,
        // a missing or mistyped field, a class the plugin does not have, or a
        // name an active plugin already holds is refused before the plugin runs.
        PluginContracts::reset();
        foreach (PluginContracts::errorsFor((string)$plugin_name, $active_others) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // What the plugin owes the vault (vaultConsumer) and the vault hooks
        // it lists must agree: a re-seal promised and not listed would refuse
        // every key rotation, and one listed and not promised is one the
        // rotation guard cannot count while the plugin is switched off.
        foreach (VaultDeclaredHooks::errorsFor((string)$plugin_name) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // A dependency check written wrong would never run.
        foreach (PluginProvisioning::errorsFor((string)$plugin_name) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // What the plugin says of other plugins: its kind, the plugins it
        // reaches into (uses) and the plugin it is an extension of (extends).
        foreach (PluginRelations::errorsFor((string)$plugin_name, $manifest, function ($other) {
            return $this->liveManifest($other);
        }) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // A plugin's libraries live in its own vendor/, which its signature
        // covers (specs/plugin_own_vendor.md). The shared vendor/ is core's.
        if (isset($manifest['requires']['composer'])) {
            $results['valid'] = false;
            $results['errors'][] = "plugin.json has requires.composer: ship the library in the plugin's own vendor/ "
                . '(composer install in the plugin folder) and remove requires.composer';
        }

        // Areas (specs/plugin_page_addresses.md §2.2): labels, words and pages well formed.
        foreach (PluginAreas::manifestErrors((string)$plugin_name, $manifest) as $error) {
            $results['valid'] = false;
            $results['errors'][] = $error;
        }

        // Maturity status is honest labeling only and gates nothing, but an
        // unknown value is a manifest error, not a silently ignored string.
        if (isset($manifest['status'])
            && !in_array($manifest['status'], array('development', 'experimental', 'beta', 'stable', 'deprecated'), true)) {
            $results['valid'] = false;
            $results['errors'][] = "Unknown status '" . $manifest['status'] . "' — must be one of: development, experimental, beta, stable, deprecated";
        }

        // An audience is a list of site domains. A string or object here would
        // silently hide the plugin from every catalog, so it fails loudly.
        if (isset($manifest['audience'])) {
            $audience = $manifest['audience'];
            $audience_valid = is_array($audience) && $audience === array_values($audience);
            if ($audience_valid) {
                foreach ($audience as $audience_entry) {
                    if (!is_string($audience_entry) || trim($audience_entry) === '') {
                        $audience_valid = false;
                        break;
                    }
                }
            }
            if (!$audience_valid) {
                $results['valid'] = false;
                $results['errors'][] = "Invalid audience — must be a list of site domains, e.g. [\"example.com\"]";
            }
        }

        // Check PHP version requirement
        if (isset($manifest['requires']['php'])) {
            $required_php = $manifest['requires']['php'];
            if (!$this->checkVersionConstraint(PHP_VERSION, $required_php)) {
                $results['valid'] = false;
                $results['errors'][] = "PHP version " . PHP_VERSION . " does not meet requirement: " . $required_php;
            }
        }

        // Check Joinery version requirement — read from the canonical VERSION file.
        // Fail-closed: if we can't determine Joinery's version, reject.
        if (isset($manifest['requires']['joinery'])) {
            require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
            $required_joinery = $manifest['requires']['joinery'];
            $joinery_version = LibraryFunctions::get_joinery_version();
            if ($joinery_version === '') {
                $results['valid'] = false;
                $results['errors'][] = "Joinery $required_joinery required, but installed Joinery version could not be determined";
            } elseif (!$this->checkVersionConstraint($joinery_version, $required_joinery)) {
                $results['valid'] = false;
                $results['errors'][] = "Joinery version $joinery_version does not meet requirement: $required_joinery";
            }
        }
        
        // Check required PHP extensions
        if (isset($manifest['requires']['extensions']) && is_array($manifest['requires']['extensions'])) {
            foreach ($manifest['requires']['extensions'] as $ext) {
                // An extension the platform does not run is refused whether or
                // not this machine happens to have it (RefusedDependencies).
                $refused = is_string($ext) ? RefusedDependencies::extension($ext) : null;
                if ($refused !== null) {
                    $results['valid'] = false;
                    $results['errors'][] = "PHP extension '{$ext}' cannot be required: " . $refused;
                    continue;
                }
                if (!extension_loaded($ext)) {
                    // Root installs only what host_apps.json approves for this
                    // plugin, so a missing extension that is not approved never
                    // arrives (specs/no_plugin_root.md B1). One already loaded
                    // needs nothing installed, approved or not.
                    $unapproved = is_string($ext) ? ApprovedDependencies::extension((string)$plugin_name, $ext) : null;
                    if ($unapproved !== null) {
                        $results['valid'] = false;
                        $results['errors'][] = "Required PHP extension not loaded, and the platform will not install it: " . $unapproved;
                        continue;
                    }
                    $results['valid'] = false;
                    $results['errors'][] = "Required PHP extension not loaded: " . $ext;
                }
            }
        }
        
        // A system package the platform does not run is refused too.
        foreach ((array)($manifest['requires']['packages'] ?? array()) as $pkg) {
            $refused = is_string($pkg) ? RefusedDependencies::package($pkg) : null;
            if ($refused !== null) {
                $results['valid'] = false;
                $results['errors'][] = "System package '{$pkg}' cannot be required: " . $refused;
                continue;
            }
            // Not approved: the platform will not install it. The plugin may
            // still run where an operator installed it by hand, and its code
            // must handle its absence anyway (docs/plugin_developer_guide.md 2b).
            $unapproved = is_string($pkg) ? ApprovedDependencies::package((string)$plugin_name, $pkg) : null;
            if ($unapproved !== null) {
                $results['warnings'][] = "System package '{$pkg}' will not be installed by the platform: " . $unapproved;
            }
        }

        // Check plugin dependencies: each depends entry, and the parent of
        // an extension (PluginRelations::required()).
        foreach (PluginRelations::required($manifest) as $dep_name => $dep_version) {
            $dep_plugin = Plugin::get_by_plugin_name($dep_name);
            
            if (!$dep_plugin) {
                $results['valid'] = false;
                $results['errors'][] = "Required plugin not found: " . $dep_name;
                continue;
            }
            
            if (!$dep_plugin->is_active()) {
                $results['valid'] = false;
                $results['errors'][] = "Required plugin not active: " . $dep_name;
            }

            // Check version constraint if specified. Read the dependency's
            // live plugin.json (get_version()) rather than the plg_metadata
            // cache — enforcement should never trust a cache when the source
            // file is on the same disk.
            if ($dep_version && $dep_version !== '*') {
                $installed_version = $dep_plugin->get_version() ?? '0.0.0';
                // Parse constraint like ">=1.0.0"
                if (preg_match('/^([<>=!]+)(.+)$/', $dep_version, $m)) {
                    if (!version_compare($installed_version, trim($m[2]), $m[1])) {
                        $results['valid'] = false;
                        $results['errors'][] = "Plugin '$dep_name' version $installed_version does not satisfy constraint $dep_version";
                    }
                }
            }
        }
        
        // Check for conflicts
        if (isset($manifest['conflicts']) && is_array($manifest['conflicts'])) {
            foreach ($manifest['conflicts'] as $conflict_name) {
                $conflict_plugin = Plugin::get_by_plugin_name($conflict_name);
                
                if ($conflict_plugin && $conflict_plugin->is_active()) {
                    $results['valid'] = false;
                    $results['errors'][] = "Conflicting plugin is active: " . $conflict_name;
                }
            }
        }
        
        // Scan all existing data classes (core + installed plugins, excluding self)
        $existing_classes = $existing_tables = $existing_prefixes = [];
        $scan_dirs = [PathHelper::getAbsolutePath('data')];
        $plugins_dir = PathHelper::getAbsolutePath('plugins');
        foreach (glob($plugins_dir . '/*/data') ?: [] as $dir) {
            if (strpos($dir, "plugins/{$plugin_name}/") === false) {
                $scan_dirs[] = $dir;
            }
        }
        foreach ($scan_dirs as $dir) {
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $content = file_get_contents($file);
                preg_match_all('/^\s*class\s+([A-Za-z_]\w*)/m', $content, $cm);
                preg_match_all('/\$tablename\s*=\s*[\'"]([a-z0-9_]+)[\'"]/', $content, $tm);
                preg_match_all('/\$prefix\s*=\s*[\'"]([a-z0-9_]+)[\'"]/', $content, $pm);
                $existing_classes = array_merge($existing_classes, $cm[1]);
                foreach ($tm[1] as $t) $existing_tables[$t] = basename(dirname($dir));
                foreach ($pm[1] as $p) $existing_prefixes[$p] = basename(dirname($dir));
            }
        }

        // Scan the incoming plugin
        $incoming_classes = $incoming_tables = $incoming_prefixes = [];
        $data_dir = PathHelper::getAbsolutePath("plugins/{$plugin_name}/data");
        foreach (glob($data_dir . '/*.php') ?: [] as $file) {
            $content = file_get_contents($file);
            preg_match_all('/^\s*class\s+([A-Za-z_]\w*)/m', $content, $cm);
            preg_match_all('/\$tablename\s*=\s*[\'"]([a-z0-9_]+)[\'"]/', $content, $tm);
            preg_match_all('/\$prefix\s*=\s*[\'"]([a-z0-9_]+)[\'"]/', $content, $pm);
            $incoming_classes = array_merge($incoming_classes, $cm[1]);
            $incoming_tables = array_merge($incoming_tables, $tm[1]);
            $incoming_prefixes = array_merge($incoming_prefixes, $pm[1]);
        }

        // Check collisions
        foreach ($incoming_classes as $cls) {
            if (in_array($cls, $existing_classes)) {
                $results['valid'] = false;
                $results['errors'][] = "Class name collision: '{$cls}' is already defined";
            }
        }
        foreach ($incoming_tables as $tbl) {
            if (isset($existing_tables[$tbl])) {
                $results['valid'] = false;
                $results['errors'][] = "Table name collision: '{$tbl}' is already used by {$existing_tables[$tbl]}";
            }
        }
        foreach ($incoming_prefixes as $pfx) {
            if (isset($existing_prefixes[$pfx]) && empty(array_intersect($incoming_tables, array_keys($existing_tables)))) {
                $results['warnings'][] = "Table prefix '{$pfx}' is also used by {$existing_prefixes[$pfx]} — consider a more distinctive prefix";
            }
        }

        // Store dependencies in database if valid
        if ($results['valid']) {
            $this->storeDependencies($plugin_name, $manifest);
        }
        
        return $results;
    }
    
    /**
     * Check if a version satisfies a constraint
     * @param string $version Current version
     * @param string $constraint Version constraint (e.g., ">=7.4")
     * @return bool True if constraint is satisfied
     */
    private function checkVersionConstraint($version, $constraint) {
        // Simple implementation - can be enhanced with composer/semver library
        if (strpos($constraint, '>=') === 0) {
            $required = substr($constraint, 2);
            return version_compare($version, $required, '>=');
        } elseif (strpos($constraint, '>') === 0) {
            $required = substr($constraint, 1);
            return version_compare($version, $required, '>');
        } elseif (strpos($constraint, '<=') === 0) {
            $required = substr($constraint, 2);
            return version_compare($version, $required, '<=');
        } elseif (strpos($constraint, '<') === 0) {
            $required = substr($constraint, 1);
            return version_compare($version, $required, '<');
        } else {
            // Exact version
            return version_compare($version, $constraint, '=');
        }
    }
    
    /**
     * Store plugin dependencies in database
     * @param string $plugin_name Plugin name
     * @param array $manifest Plugin manifest
     */
    private function storeDependencies($plugin_name, $manifest) {
        // Clear existing dependencies
        $existing = new MultiPluginDependency(array('plugin_name' => $plugin_name));
        $existing->load();
        foreach ($existing as $dep) {
            $dep->permanent_delete();
        }
        
        // Store new dependencies
        foreach (PluginRelations::required($manifest) as $dep_name => $dep_version) {
            $dependency = new PluginDependency(null);
            $dependency->set('pld_plugin_name', $plugin_name);
            $dependency->set('pld_depends_on', $dep_name);
            $dependency->set('pld_version_constraint', $dep_version);
            $dependency->save();
        }
    }
    
    // ========== Lifecycle: onActivate / onDeactivate / install / uninstall ==========

    /**
     * Called inside activate() transaction. Validates dependencies, runs plugin table updates,
     * runs activate.php hook, registers deletion rules, sets plg_active and timestamps,
     * and resumes suspended scheduled tasks.
     *
     * @param string $name Plugin name
     * @param Plugin $model Plugin model
     * @param PDO $dblink Database connection
     * @throws Exception to roll back the transaction
     */
    /**
     * Whether plugin $name would take a core page's address. A plugin answers
     * /{name} through its views/index.php or a serve.php route, and
     * /profile/{name} through its views/profile/index.php or a serve.php
     * route, and the router reaches the plugin before core there. Sharing a
     * core view's name is harmless while the plugin answers neither.
     *
     * @param string $name Plugin name
     * @param string|null $plugin_dir The plugin's folder; plugins/{name} when null
     * @return string|null the reason it clashes, or null
     */
    public static function coreViewClash($name, $plugin_dir = null) {
        $plugin_dir = $plugin_dir ?? PathHelper::getAbsolutePath('plugins/' . $name);
        $has_serve  = file_exists($plugin_dir . '/serve.php');
        $checks = [
            'views/' . $name . '.php'         => 'views/index.php',
            'views/profile/' . $name . '.php' => 'views/profile/index.php',
        ];
        foreach ($checks as $core_view => $plugin_index) {
            if (!file_exists(PathHelper::getAbsolutePath($core_view))) {
                continue;
            }
            if ($has_serve || file_exists($plugin_dir . '/' . $plugin_index)) {
                $answers = $has_serve ? 'serve.php' : $plugin_index;
                return "Plugin name '$name' conflicts with the system page $core_view: the plugin's $answers would answer its address. Choose a distinctive plugin name.";
            }
        }
        return null;
    }

    protected function onActivate($name, $model, $dblink) {
        $was_on = $model->is_active();
        // What this activation applies, and nothing from an earlier one.
        $this->activation_migrations = array();
        // An uninstalled row has no tables: activating it would run the plugin
        // over nothing. Install is the way back.
        if ($model->is_uninstalled()) {
            throw new Exception("Plugin '$name' is uninstalled. Install it before activating it.");
        }
        // Reject plugin names that conflict with system URL segments.
        // Plugin names appear directly in URLs (/{name}/*, /profile/{name}/*),
        // so they must not collide with existing system paths.
        if (in_array($name, self::RESERVED_NAMES, true)) {
            throw new Exception("Plugin name '$name' is reserved and conflicts with system URLs. Choose a distinctive plugin name.");
        }
        // A plugin named like a word a plugin area holds would have its pages
        // swallowed by that word (specs/plugin_page_addresses.md §2.4, R11).
        $word_refusal = PluginAreas::nameRefusal((string)$name);
        if ($word_refusal !== null) {
            throw new Exception($word_refusal);
        }
        // 'sbx' begins every name the sandboxed tier derives (its settings,
        // tables and classes), so no native plugin may start with it.
        if (!SandboxPlugins::isSandboxed($name) && preg_match('~^sbx(_|$)~', $name)) {
            throw new Exception("Plugin name '$name' is reserved: names starting 'sbx' belong to sandboxed plugins' data.");
        }
        // A plugin that would take a core page's address is refused.
        $view_clash = self::coreViewClash($name);
        if ($view_clash !== null) {
            throw new Exception($view_clash);
        }

        // A sandboxed plugin has no PHP, composer packages or plugin.json:
        // its own steps are SandboxPluginManager's, and it shares only the
        // row's flags, its suspended runs and its menu with a native one.
        if (SandboxPlugins::isSandboxed($name)) {
            SandboxPluginManager::activate($name);
            $now = gmdate('Y-m-d H:i:s');
            $model->set('plg_active', 1);
            $model->set('plg_activated_time', $now);
            $model->set('plg_last_activated_time', $now);
            $model->set('plg_install_error', null);
            $this->syncMenus($name, SandboxPluginManager::menus($name));
            $this->keepStoredMetadata($model);
            $this->setFilesMissing($model, '');
            if (!$was_on) { $this->resumePluginTasks($name, $model); }
            PluginInstallIdentity::snapshot($name);
            return;
        }

        // Re-validate dependencies
        $validation = $this->validatePlugin($name);
        if (!$validation['valid']) {
            throw new Exception("Cannot activate plugin '$name': " . implode('; ', $validation['errors']));
        }

        // The compatibility check: refused while it names what a plugin it is
        // built on does not have. An item a superadmin switched it on over
        // does not count. activate() stores the items after this refusal has
        // rolled the switch-on back. A switch-on is a person's act (or the
        // check's own, which marks the row again after it): the check's marks
        // go, the items it was switched on over stay.
        $compatibility = PluginCompatibilityState::read($model);
        if (empty($this->unchecked_activation[$name])) {
            $open = PluginCompatibility::withoutOverridden(
                PluginCompatibilityState::itemsFor($name, $this->liveManifest($name), (array)($compatibility['items'] ?? array())),
                (array)($compatibility['overridden'] ?? array())
            );
            if (!empty($open)) {
                throw new PluginCompatibilityRefusal($name, $open);
            }
        }
        $this->setCompatibility($model, array('overridden' => (array)($compatibility['overridden'] ?? array())));

        // A plugin's own libraries (specs/plugin_own_vendor.md): its vendor/
        // is built as the platform requires, needs nothing this PHP lacks,
        // and holds no library core or another active plugin has at another
        // build. Nothing is installed: the libraries came with the plugin.
        $plugin_dir = PathHelper::getAbsolutePath('plugins/' . $name);
        if (is_dir($plugin_dir . '/vendor')) {
            $vendor_problems = ComposerValidator::pluginVendorProblems($plugin_dir, true);
            $vendor_problems = array_merge($vendor_problems, (new ComposerValidator())->pluginActivationClashes($plugin_dir));
            if ($vendor_problems) {
                throw new Exception("Cannot activate plugin '$name': its vendor/: " . implode('; ', $vendor_problems));
            }
        }

        // Run plugin table updates — picks up schema changes since install
        require_once(PathHelper::getIncludePath('includes/DatabaseUpdater.php'));
        $database_updater = new DatabaseUpdater();
        $table_result = $database_updater->runPluginTablesOnly($name);
        if (!$table_result['success']) {
            throw new Exception("Plugin '$name' table update failed: " . implode('; ', $table_result['errors']));
        }

        $plugin_classes = LibraryFunctions::discover_model_classes([
            'require_tablename' => true,
            'require_field_specifications' => true,
            'include_plugins' => true,
            'plugin_filter' => $name
        ]);

        // The unique constraints and indexes a plugin's classes declare
        // (`unique` / `unique_with` / `index_with`) are the same pass sync()
        // runs on every deploy, and they need an upgrade-mode updater to be
        // created at all. Without this step here, a plugin activated by hand
        // ran with its at-most-once rules enforced only by the model layer
        // until the next deploy or Sync — an ON CONFLICT against the declared
        // key failed on a table that looked complete. The tables are new or
        // already in sync, so the upgrade gating is safe.
        $schema_updater = new DatabaseUpdater(false, true /* upgrade */, false);
        $constraint_result = $schema_updater->manageUniqueConstraints($plugin_classes);
        if (!empty($constraint_result['errors'])) {
            throw new Exception("Plugin '$name' unique constraint sync failed: " . implode('; ', $constraint_result['errors']));
        }
        $index_result = $schema_updater->manageIndexes($plugin_classes);
        if (!empty($index_result['errors'])) {
            throw new Exception("Plugin '$name' index sync failed: " . implode('; ', $index_result['errors']));
        }

        // Its pending migrations. sync() runs them only for active plugins, so
        // one shipped while the plugin was off (or a plugin activated by the
        // upgrade itself) would otherwise wait for the next deploy. Before the
        // foreign keys, as at install, so a data fix can clear orphans first.
        // A failed one (an error, or an up function that returned false) stops
        // the activation; what was applied is kept for the caller to report.
        $migration_errors = array();
        $unrestorable_before = BackupSchemaCheck::refused();
        foreach ($this->runPendingMigrations($name) as $migration_result) {
            list($outcome, $message) = self::migrationOutcome($name, $migration_result);
            if ($outcome === 'failed') {
                $migration_errors[] = $message;
            } elseif ($outcome === 'applied') {
                $this->activation_migrations[] = array('plugin' => $name, 'id' => (string)($migration_result['id'] ?? ''), 'outcome' => 'applied');
            }
        }
        if ($migration_errors) {
            $this->activation_migrations = array();
            throw new Exception("Plugin '$name' migration failed: " . implode('; ', $migration_errors));
        }
        try {
            BackupSchemaCheck::demandNothingNew("Plugin '$name'", $unrestorable_before);
        } catch (Exception $e) {
            $this->activation_migrations = array();
            throw $e;
        }

        // Materialize declared foreign keys on the plugin's tables
        $fk_result = $database_updater->manageForeignKeys($plugin_classes);
        if (!empty($fk_result['errors'])) {
            throw new Exception("Plugin '$name' foreign key sync failed: " . implode('; ', $fk_result['errors']));
        }

        // Seed declared default settings from plugin.json
        $this->syncSettings($name);

        // Run activate.php hook if it exists
        $activate_file = PathHelper::getAbsolutePath("plugins/{$name}/activate.php");
        if (file_exists($activate_file)) {
            require_once($activate_file);
            $activate_fn = $name . '_activate';
            if (function_exists($activate_fn)) {
                $activate_fn();
            }
        }

        // Register deletion rules (non-fatal)
        require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));
        try {
            DeletionRule::registerModelsFromDiscovery([
                'include_plugins' => true,
                'plugin_filter' => $name
            ]);
        } catch (Exception $e) {
            error_log("Failed to register deletion rules for plugin '$name': " . $e->getMessage());
        }

        // Set active flag and timestamps
        $now = gmdate('Y-m-d H:i:s');
        $model->set('plg_active', 1);
        $model->set('plg_activated_time', $now);
        $model->set('plg_last_activated_time', $now);
        $model->set('plg_install_error', null);

        // Create rows for this plugin's tasks declaring activate_on_install.
        // Runs before the resume step below so a task added to the plugin since
        // it was last active lands activated rather than waiting for a click.
        require_once(PathHelper::getIncludePath('includes/ScheduledTaskRegistry.php'));
        try {
            ScheduledTaskRegistry::activateDeclared($name);
        } catch (Throwable $e) {
            error_log("Failed to activate declared tasks for plugin '$name': " . $e->getMessage());
        }

        // Same sync.php hook the full sync runs, so a plugin's declared rows
        // land at activation rather than waiting for the next sync.
        //
        // EVERY active plugin's hook, not just this one's. A declaration can be
        // held back waiting on a plugin that is not installed yet — joinery_ai's
        // email recipes need mailbox — and the plugin that has been waiting is
        // the one just activated, so running only its own hook is the one case
        // guaranteed to miss. Hooks are required to be idempotent, so re-running
        // the others costs a no-op each.
        // $name is included explicitly rather than relied upon to appear in the
        // active list — this runs alongside the status flip, and which side of
        // it we are on is not a detail this should depend on.
        $hook_targets = array($name);
        try {
            foreach (PluginHelper::activePluginRows() as $active_plugin) {
                $active_name = (string)$active_plugin->get('plg_name');
                if ($active_name !== '' && !in_array($active_name, $hook_targets, true)) {
                    $hook_targets[] = $active_name;
                }
            }
        } catch (Throwable $e) {
            error_log("Could not enumerate active plugins while activating '$name': " . $e->getMessage());
        }
        foreach ($hook_targets as $hook_target) {
            foreach ($this->runSyncHook($hook_target) as $message) {
                error_log("Plugin sync hook (activating '$name'): " . $message);
            }
        }

        // Each area without a word takes its suggested word where it is free;
        // one that is taken answers at its fallback address. Never fails.
        foreach (PluginAreas::assign($name) as $note) {
            error_log("Plugin activation ('$name'): $note");
        }

        // Sync declarative menus (admin sidebar + user dropdown) from plugin.json
        $this->syncMenus($name);
        $this->keepStoredMetadata($model);
        $this->setFilesMissing($model, '');
        if (!$was_on) { $this->resumePluginTasks($name, $model); }

        // What the activation made (settings, tasks, rules, menus), into the
        // install's ledger.
        PluginInstallIdentity::snapshot($name);
    }

    /**
     * After the activation has committed: the page blocks the plugin ships,
     * so the page editor offers them at once. Outside the transaction, as one
     * block the database refuses would undo the activation, and the sync
     * reads every plugin's blocks.
     */
    protected function afterActivate($name, $model) {
        $this->registerPageBlocks(array($name));
    }

    /**
     * Register the page blocks (views/components/) of these plugins, when any
     * of them ships some. Never throws.
     *
     * @param string[] $names
     * @return string|null what went wrong, or null
     */
    protected function registerPageBlocks(array $names): ?string {
        $ship = array_filter($names, function ($name) {
            return is_dir(PathHelper::getAbsolutePath("plugins/{$name}/views/components"));
        });
        if (!$ship) {
            return null;
        }
        try {
            $failed = ThemeManager::getInstance()->syncComponentTypes()['failed'];
            return $failed ? 'page blocks not registered: ' . implode(', ', array_keys($failed)) : null;
        } catch (Throwable $e) {
            error_log('PluginManager: page blocks not registered (' . implode(', ', $ship) . '): ' . $e->getMessage());
            return 'page blocks not registered: ' . $e->getMessage();
        }
    }

    /**
     * Resume the scheduled tasks that suspendPluginTasks() switched off, when
     * the plugin is activated again. One an admin had switched off stays off.
     * A row that says nothing of its tasks was switched off before that was
     * noted, so all of them resume. A retired task is left alone: it is off
     * because its code file is gone, not because the plugin was, and resuming
     * it would put back a row that cannot run.
     *
     * @param Plugin $model the plugin's row, saved by the caller
     */
    protected function resumePluginTasks($name, $model) {
        $meta = json_decode((string)$model->get('plg_metadata'), true);
        $meta = is_array($meta) ? $meta : array();
        $ours = isset($meta['_suspended_tasks']) ? array_map('intval', (array)$meta['_suspended_tasks']) : null;
        unset($meta['_suspended_tasks']);
        if ($ours !== null) {
            $model->set('plg_metadata', json_encode($meta));
        }
        require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
        $suspended = new MultiScheduledTask(array('plugin_name' => $name, 'active' => false, 'deleted' => false));
        $suspended->load();
        foreach ($suspended as $task) {
            if ($task->get('sct_last_run_status') === 'retired' || ($ours !== null && !in_array((int)$task->key, $ours, true))) {
                continue;
            }
            $task->set('sct_is_active', true);
            $task->save();
        }
    }

    /**
     * Called inside deactivate() transaction. Checks theme provider and dependents,
     * runs deactivate.php hook, removes deletion rules, sets plg_active=0 and timestamps,
     * and suspends scheduled tasks.
     *
     * @param string $name Plugin name
     * @param Plugin $model Plugin model
     * @param PDO $dblink Database connection
     * @throws Exception to roll back the transaction
     */
    protected function onDeactivate($name, $model, $dblink) {
        $was_on = $model->is_active();
        // A sandboxed plugin is no theme provider and nothing depends on it.
        if (SandboxPlugins::isSandboxed($name)) {
            SandboxPluginManager::deactivate($name);
            $this->syncMenus($name, ['admin' => [], 'profile' => []]);
            $this->keepStoredMetadata($model);
            $model->set('plg_active', 0);
            $model->set('plg_activated_time', null);
            $model->set('plg_last_deactivated_time', gmdate('Y-m-d H:i:s'));
            $this->suspendPluginTasks($name, $model, $was_on);
            return;
        }

        // Block if this plugin provides the active theme, or the active
        // theme requires it.
        $theme_hold = $this->themeHold($name);
        if ($theme_hold !== '' && empty($this->without_files[$name])) {
            throw new Exception($theme_hold);
        }

        // Block if other active plugins depend on this one
        $dependents = $this->getDependents($name, true);
        if (!empty($dependents)) {
            throw new Exception("Cannot deactivate plugin '$name': other plugins depend on it: " . implode(', ', $dependents));
        }

        // Run deactivate.php hook if it exists
        $deactivate_file = PathHelper::getAbsolutePath("plugins/{$name}/deactivate.php");
        if (file_exists($deactivate_file) && empty($this->hookless_deactivation[$name])) {
            require_once($deactivate_file);
            $deactivate_fn = $name . '_deactivate';
            if (function_exists($deactivate_fn)) {
                // TRUE when the compatibility check or a folder that is missing
                // switches it off, and it comes back on by itself; false when a
                // person does.
                $deactivate_fn(isset($this->check_deactivation[$name]) || !empty($this->without_files[$name]));
            }
        }

        // Remove deletion rules
        try {
            $plugin_helper_instance = PluginHelper::getInstance($name);
            $plugin_helper_instance->removePluginDeletionRules();
        } catch (Exception $e) {
            error_log("Failed to remove deletion rules for plugin '$name': " . $e->getMessage());
        }

        // Remove declarative menus (both admin sidebar + user dropdown)
        $this->syncMenus($name, ['admin' => [], 'profile' => []]);
        $this->keepStoredMetadata($model);

        // Set inactive flag and timestamps
        $model->set('plg_active', 0);
        $model->set('plg_activated_time', null);
        $model->set('plg_last_deactivated_time', gmdate('Y-m-d H:i:s'));

        // A switch-off by a person clears the compatibility check's marks,
        // so the plugin does not come back on by itself; what it lost stays
        // on the row. The check's own switch-off writes its marks here, in
        // the same transaction as the switch-off.
        $this->setCompatibility($model, $this->check_deactivation[$name]
            ?? PluginCompatibilityState::withoutCheckMarks(PluginCompatibilityState::read($model)));

        $this->suspendPluginTasks($name, $model, $was_on);
    }

    /**
     * Put a compatibility state on a row about to be saved. Written only
     * where it differs from what is stored, so a row with nothing stored is
     * never touched for it.
     */
    private function setCompatibility($model, array $state): void {
        $encoded = PluginCompatibilityState::encode($state);
        $stored = $model->get('plg_compatibility');
        if (($stored === null || $stored === '') ? $encoded !== null : $encoded !== $stored) {
            $model->set('plg_compatibility', $encoded);
        }
    }

    /**
     * Why a plugin cannot be switched off for the site's theme: it provides
     * the active theme, or the active theme requires it. '' when neither.
     * onDeactivate() refuses with this text, and the compatibility check asks
     * it first, so the two can never differ.
     */
    public function themeHold($name): string {
        if (SandboxPlugins::isSandboxed($name)) {
            return '';
        }
        try {
            if (PluginHelper::getInstance($name)->isActiveThemeProvider()) {
                return "Cannot deactivate plugin '$name': it is the active theme provider. Switch to a different theme first.";
            }
        } catch (Exception $e) {
            // Plugin helper unavailable: it provides no theme.
        }
        try {
            $active_theme_name = Globalvars::get_instance()->get_setting('theme_template', true, true);
            if ($active_theme_name && $active_theme_name !== 'plugin') {
                $required_plugins = ThemeHelper::getInstance($active_theme_name)->get('requires_plugins', []);
                if (is_array($required_plugins) && in_array($name, $required_plugins)) {
                    return "Cannot deactivate plugin '{$name}': the active theme '{$active_theme_name}' requires it. Switch to a different theme first.";
                }
            }
        } catch (Exception $e) {
            // Theme helper unavailable or no theme configured: nothing requires it.
        }
        return '';
    }

    /**
     * syncMenus() records a plugin's menu slugs in its stored plg_metadata.
     * The row activate() and deactivate() hold in memory predates that write
     * and is saved after it, which would put the old metadata back and lose
     * the slugs a later deactivation prunes by (its menu entries would stay
     * until the next full sync). Take the stored value first.
     */
    private function keepStoredMetadata($model) {
        if (!$model || !$model->key) {
            return;
        }
        $q = DbConnector::get_instance()->get_db_link()->prepare('SELECT plg_metadata FROM plg_plugins WHERE plg_plugin_id = ?');
        $q->execute(array((int)$model->key));
        $stored = $q->fetchColumn();
        if ($stored !== false) {
            $model->set('plg_metadata', $stored);
        }
    }

    /**
     * Suspend the scheduled tasks that belong to a plugin, when it is
     * deactivated, and note on its row which (plg_metadata._suspended_tasks),
     * for resumePluginTasks().
     *
     * @param Plugin $model the plugin's row, saved by the caller
     */
    protected function suspendPluginTasks($name, $model, $was_on) {
        require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
        $active_tasks = new MultiScheduledTask(array('plugin_name' => $name, 'active' => true, 'deleted' => false));
        $active_tasks->load();
        $meta = json_decode((string)$model->get('plg_metadata'), true);
        $meta = is_array($meta) ? $meta : array();
        // Switched off twice: what the first time noted still stands.
        $ours = array_map('intval', (array)($meta['_suspended_tasks'] ?? array()));
        foreach ($active_tasks as $task) {
            $task->set('sct_is_active', false);
            $task->save();
            $ours[] = (int)$task->key;
        }
        if ($was_on || isset($meta['_suspended_tasks'])) {
            $meta['_suspended_tasks'] = array_values(array_unique($ours));
            $model->set('plg_metadata', json_encode($meta));
        }
    }

    /**
     * Install a plugin — creates tables, runs migrations, sets status=inactive.
     * Transaction-wrapped. Validates first; rolls back on failure.
     *
     * @param string $name Plugin name
     * @throws Exception on failure
     */
    /**
     * @param string $name          Plugin directory name
     * @param bool   $refresh_files Fetch the plugin's files from the upgrade
     *   source first. True for an install by name, which is what fetching means.
     *   FALSE when the files are already in place and are the ones wanted — a
     *   package the operator just installed from a staged upload. refreshFromUpstream()
     *   does not skip an existing directory, so refreshing there downloads
     *   upstream over the operator's own copy.
     */
    /**
     * Activate a plugin, then apply the content packs it ships that have not
     * landed since it was installed. They run after the activation commits,
     * because only then do the plugin's own classes load; a pack that fails
     * is recorded and logged and never undoes the activation, and the next
     * sync tries it again.
     */
    public function activate($name) {
        try {
            parent::activate($name);
        } catch (PluginCompatibilityRefusal $refusal) {
            // The refusal rolled the switch-on back, and anything stored
            // inside it. Store what it lost now, so the Plugins page can show
            // it and a superadmin can switch it on over it.
            try {
                $row = Plugin::get_by_plugin_name($name);
                if ($row) {
                    $state = PluginCompatibilityState::read($row);
                    $state['items'] = PluginCompatibilityState::mergeItems($refusal->getItems(), array());
                    $state['time'] = gmdate('Y-m-d H:i:s');
                    PluginCompatibilityState::write($row, $state);
                }
            } catch (Throwable $e) {
                error_log("Plugin activation ('$name'): what the compatibility check found was not stored: " . $e->getMessage());
            }
            throw $refusal;
        }
        if (SandboxPlugins::isSandboxed($name)) {
            return;
        }
        // Its registrations exist before its content packs save anything
        // that names them (a product sold through its fulfilment provider).
        PluginBootstraps::loadAfterActivation();
        try {
            foreach (PluginContentPacks::apply_pending($name) as $message) {
                error_log("Plugin activation ('$name'): " . $message);
            }
        } catch (Throwable $e) {
            error_log("Plugin activation ('$name'): content packs not applied: " . $e->getMessage());
        }
    }

    public function install($name, $refresh_files = true) {
        if (!$this->validateName($name)) {
            throw new Exception("Invalid plugin name: $name");
        }
        // A sandboxed plugin installs only where they are switched on.
        if (SandboxPlugins::isSandboxed((string)$name)) {
            SandboxPlugins::demandEnabled();
        }

        // Plugins with included_in_publish=true on the upgrade server get fresh
        // code on every install; plugins not in the catalog 404 silently and
        // install proceeds with on-disk files.
        // Our publisher builds native plugins only; a sandboxed one is
        // never fetched from upstream.
        if ($refresh_files && !SandboxPlugins::isSandboxed($name)) {
            $this->refreshFromUpstream($name);
        }

        $plugin_path = $this->getExtensionPath($name);
        if (!is_dir($plugin_path)) {
            throw new Exception("Plugin directory not found: $name");
        }

        // Get or create plugin record
        $plugin = Plugin::get_by_plugin_name($name);
        if (!$plugin) {
            $plugin = new Plugin(null);
            $plugin->set('plg_name', $name);
        }

        // The install id: kept on an upgrade; on a fresh install the earlier
        // install's ledger is finished first (refused when it cannot be), and
        // a new id is made (spec plugin_install_identity).
        $install_id = PluginInstallIdentity::begin($plugin, (string)$name);
        $this->installing_ids[$name] = $install_id;
        $stamps = array('plg_installed_time' => $plugin->get('plg_installed_time'), 'plg_uninstalled_time' => $plugin->get('plg_uninstalled_time'));

        try {
            DbConnector::transaction(function () use ($name, $plugin, $install_id) {
                $plugin->set('plg_install_id', $install_id);
                // Validate dependencies
                $validation = $this->validatePlugin($name);
                if (!$validation['valid']) {
                    throw new Exception("Plugin validation failed: " . implode('; ', $validation['errors']));
                }
                $word_refusal = PluginAreas::nameRefusal((string)$name);
                if ($word_refusal !== null) {
                    throw new Exception($word_refusal);
                }

                // Create plugin tables
                require_once(PathHelper::getIncludePath('includes/DatabaseUpdater.php'));
                $relations_before = PluginInstallIdentity::relations();
                $database_updater = new DatabaseUpdater();
                $table_result = $database_updater->runPluginTablesOnly($name);
                if (!$table_result['success']) {
                    throw new Exception("Plugin table creation failed: " . implode('; ', $table_result['errors']));
                }

                // A number an earlier install of this name gave is never given
                // again: shared tables may still name that record. Set before a
                // migration can add a row.
                $above = PluginInstallIdentity::raiseNumbers((string)$name, $install_id, $relations_before);

                // Run migrations
                $unrestorable_before = BackupSchemaCheck::refused();
                $migration_results = $this->runPendingMigrations($name);
                $migration_errors = array();
                foreach ($migration_results as $result) {
                    list($outcome, $message) = self::migrationOutcome($name, $result);
                    if ($outcome === 'failed') {
                        $migration_errors[] = $message;
                    }
                }
                if (!empty($migration_errors)) {
                    throw new Exception("Plugin migration failed: " . implode('; ', $migration_errors));
                }
                BackupSchemaCheck::demandNothingNew("Plugin '$name'", $unrestorable_before);
                // And the sequence of a table a migration made.
                PluginInstallIdentity::raiseNumbers((string)$name, $install_id, $relations_before, $above);
                PluginInstallIdentity::clearNote((string)$name);

                // Materialize declared foreign keys on the plugin's tables (after
                // migrations, so a data-fix migration can clear orphans first)
                $fk_result = $database_updater->manageForeignKeys(LibraryFunctions::discover_model_classes([
                    'require_tablename' => true,
                    'require_field_specifications' => true,
                    'include_plugins' => true,
                    'plugin_filter' => $name
                ]));
                if (!empty($fk_result['errors'])) {
                    throw new Exception("Plugin foreign key sync failed: " . implode('; ', $fk_result['errors']));
                }

                // What a switch-off noted on the row of an installed plugin outlives
                // new files; an uninstall ended it.
                $noted = $plugin->is_uninstalled() ? array() : array_intersect_key((array)json_decode((string)$plugin->get('plg_metadata'), true),
                    array('_files_missing_since' => 1, '_files_missing_of' => 1, '_suspended_tasks' => 1));
                // Load metadata
                $this->loadMetadataIntoModel($plugin, $name);

                // Update status. A row left by an uninstall comes back as an
                // installed plugin: the stamp and the removal request are cleared.
                $plugin->set('plg_installed_time', gmdate('Y-m-d H:i:s'));
                $plugin->set('plg_status', 'inactive');
                $plugin->set('plg_uninstalled_time', null);
                $plugin->set('plg_install_error', null);
                $this->setRemoveRequestId($plugin, '');
                $plugin->set('plg_metadata', json_encode($noted + (array)json_decode((string)$plugin->get('plg_metadata'), true)));
                $plugin->save();

                // A copy of a public page an earlier install of this name
                // left is never this one's.
                if (SandboxPlugins::isSandboxed($name)) {
                    SandboxPublicPages::dropCache($name);
                }

                // An active sandboxed plugin whose files were replaced: what it
                // owns follows its new manifest at once, within what was approved
                // (anything more waits on an admin's approval).
                if (SandboxPlugins::isSandboxed($name) && $plugin->is_active()) {
                    SandboxPluginManager::reconcile($name);
                    $this->syncMenus($name, SandboxPluginManager::menus($name));
                    $this->keepStoredMetadata($plugin);
                }

                // What this install holds now, into its ledger.
                PluginInstallIdentity::snapshot($name, $install_id);
            });
            unset($this->installing_ids[$name]);
            // After the commit, never inside it: a switch-off here would join
            // the install's transaction and could fail the install.
            $this->compatibilityAfterInstall((string)$name);
        } catch (Throwable $e) {
            unset($this->installing_ids[$name]);
            // Record error on plugin. Everything the install made was rolled
            // back, so the row says no more than before that it was installed
            // (Plugin::was_installed()).
            try {
                foreach ($stamps as $column => $value) {
                    $plugin->set($column, $value);
                }
                $plugin->set('plg_status', 'error');
                $plugin->set('plg_install_error', $e->getMessage());
                $plugin->save();
            } catch (Throwable $save_error) {
                // Ignore save errors during error reporting
            }
            throw $e;
        }
    }

    /**
     * Uninstall a plugin — destructive. Notes the last number each of its
     * sequences gave (plg_last_ids), deletes the app credentials of the
     * purposes it declares (appAccess), removes scaffolding (settings, menus,
     * deletion rules, scheduled tasks, version/dependency/migration records),
     * runs the plugin's optional uninstall.php hook, clears what the plugin's
     * records left in shared tables (PluginSharedRows), drops plugin tables, marks
     * the plg_plugins row `uninstalled` (the row stays as the record), and asks
     * root to remove the files: the tree is root's, so the web side queues a
     * `remove_plugin` root request that the host timer carries out on its next
     * tick, minutes not releases. Root checks the row is `uninstalled` and the
     * manifest is not is_system before it deletes anything (PluginRemoval).
     *
     * Plugin must be inactive before calling. A plugin marked is_system (on
     * its row or in its manifest) is refused: it is the mark that means this
     * node cannot be without it, and the upgrade fetches it for that reason.
     *
     * Hook failure is fatal: if the hook throws or returns false, the table
     * drop and the status change are skipped. Scaffolding cleanup (steps 0-5)
     * is idempotent, so the operator can fix the hook and re-run uninstall.
     *
     * @param string   $name         Plugin name
     * @param int|null $requested_by Who asked, recorded on the root request
     * @return string The remove_plugin request id, or '' when the directory was already gone
     * @throws Exception on failure
     */
    public function uninstall($name, $requested_by = null) {
        $plugin = Plugin::get_by_plugin_name($name);
        if (!$plugin) {
            throw new Exception("Plugin '$name' not found in database.");
        }

        if ($plugin->is_active()) {
            throw new Exception("Cannot uninstall active plugin '$name'. Deactivate it first.");
        }

        // A plugin whose folder is gone is uninstalled from what its row kept
        // of its manifest: its settings and menus are named there.
        $files_gone = !is_dir($this->getExtensionPath($name));
        $manifest = $plugin->get_plugin_metadata();
        if ($manifest === null && $files_gone) {
            $manifest = json_decode((string)$plugin->get('plg_metadata'), true);
        }
        if ((bool)$plugin->get('plg_is_system') || (is_array($manifest) && !empty($manifest['is_system']))) {
            throw new Exception("Cannot uninstall system plugin '$name'. It is marked is_system: this site cannot run without it.");
        }

        $dependents = $this->getDependents($name);
        if (!empty($dependents)) {
            throw new Exception("Cannot uninstall plugin '$name': other plugins depend on it: " . implode(', ', $dependents));
        }

        // Whose the things its files name are, asked once, before any of them
        // goes: a copy of another plugin names that plugin's settings and
        // tables. What is not this plugin's stays, and so does everything when
        // it could not be told.
        $sandboxed = SandboxPlugins::isSandboxed($name);
        $installed = $sandboxed || $plugin->was_installed();
        $this->kept_at_uninstall = array();
        try {
            $not_ours = $sandboxed ? array('setting' => array(), 'app_purpose' => array(), 'table' => array())
                : PluginInstallIdentity::notItsOwn($plugin, is_array($manifest) ? $manifest : array());
        } catch (Throwable $e) {
            error_log("Plugin uninstall ('$name'): " . $e->getMessage() . ($e->getPrevious() ? ': ' . $e->getPrevious()->getMessage() : ''));
            throw new Exception("Could not tell whose the tables and settings of plugin '$name' are"
                . ($e instanceof DomainException ? ', for ' . $e->getMessage() : '') . '. Nothing was removed.');
        }
        foreach ($not_ours as $kind => $things) {
            foreach (array_count_values(array_filter($things, 'strlen')) as $holder => $count) {
                $this->kept_at_uninstall[$holder][$kind] = $count;
            }
        }

        // The install's id and what it holds, so the ledger names everything
        // the steps below and finish() remove. A row from before ids existed
        // gets one here.
        $install_id = PluginInstallIdentity::idOf((string)$name);
        if ($install_id === null) {
            $install_id = PluginInstallIdentity::newId();
            Plugin::updateColumns((int)$plugin->key, array('plg_install_id' => $install_id));
            $plugin->set('plg_install_id', $install_id);
        }
        // A thing another install's ledger holds is that install's: it stays
        // out of this ledger and is not removed here (snapshot() refuses it).
        try {
            if ($installed) {
                PluginInstallIdentity::snapshot((string)$name, $install_id);
            }
        } catch (Throwable $e) {
            error_log("Plugin uninstall ('$name'): " . $e->getMessage());
        }
        // The last number each of its sequences gave, noted on the row before
        // anything can drop one: the next install goes on above it.
        PluginInstallIdentity::noteNumbersOf((string)$name, $install_id);

        // Step 0: Delete the app credentials of the purposes it declares. First,
        // so a refusal leaves everything else in place for a retry.
        $this->deleteAppCredentials($manifest, $not_ours['app_purpose']);

        // A homepage setting that names one of its pages. Before the words go:
        // they are what says whose page /events is.
        RouteHelper::resetHomepagesOf((string)$name);

        // Its area words, retired ones included: the words are free again
        // (specs/plugin_page_addresses.md §2.4).
        PluginAreas::deleteForPlugin((string)$name);

        // A sandboxed plugin has no plugin.json or PHP: its settings, menu,
        // tables and the rest of what it owns are SandboxPluginManager's to
        // remove (steps 1-3 and 6-7 below are a native plugin's).
        $own_settings = function (array $declared) use ($not_ours) {
            return array_values(array_filter($declared, function ($d) use ($not_ours) {
                return !is_array($d) || !is_string($d['name'] ?? null) || !isset($not_ours['setting'][$d['name']]);
            }));
        };
        if ($sandboxed) {
            $this->syncMenus($name, ['admin' => [], 'profile' => []]);
        } elseif ($files_gone) {
            // No plugin.json to read: its stored manifest names the settings,
            // and the rules naming its tables go with the tables (below).
            try {
                Setting::unseed_declared($own_settings(is_array($manifest) ? ($manifest['settings'] ?? array()) : array()));
            } catch (Exception $e) {
                error_log("Failed to remove declared settings for plugin '$name' during uninstall: " . $e->getMessage());
            }
            $this->syncMenus($name, ['admin' => [], 'profile' => []]);
        } else {
            require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
            $plugin_helper = PluginHelper::getInstance($name);

            // Step 1: Delete declared settings. Settings previously declared and
            // since removed from the manifest are left as orphans by design.
            try {
                $declared_settings = $plugin_helper->getDeclaredSettings();
                Setting::unseed_declared($own_settings($declared_settings));
            } catch (Exception $e) {
                error_log("Failed to remove declared settings for plugin '$name' during uninstall: " . $e->getMessage());
            }

            // Step 2: Delete menus (admin sidebar + user dropdown)
            $this->syncMenus($name, ['admin' => [], 'profile' => []]);

            // Step 3: Remove deletion rules
            try {
                $plugin_helper->removePluginDeletionRules(array_keys($not_ours['table']));
            } catch (Exception $e) {
                error_log("Failed to remove deletion rules for plugin '$name' during uninstall: " . $e->getMessage());
            }
        }

        // Step 4: Delete scheduled task records
        require_once(PathHelper::getIncludePath('data/scheduled_tasks_class.php'));
        $tasks = new MultiScheduledTask(array('plugin_name' => $name, 'deleted' => false));
        $tasks->load();
        foreach ($tasks as $task) {
            $task->permanent_delete();
        }

        // Step 5: Delete version, dependency, and migration records
        require_once(PathHelper::getIncludePath('data/plugin_versions_class.php'));
        $versions = new MultiPluginVersion(array('plugin_name' => $name));
        $versions->load();
        foreach ($versions as $version) {
            $version->permanent_delete();
        }

        require_once(PathHelper::getIncludePath('data/plugin_dependencies_class.php'));
        $deps = new MultiPluginDependency(array('plugin_name' => $name));
        $deps->load();
        foreach ($deps as $dep) {
            $dep->permanent_delete();
        }

        require_once(PathHelper::getIncludePath('data/plugin_migrations_class.php'));
        $migrations = new MultiPluginMigration(array('plugin_name' => $name));
        $migrations->load();
        foreach ($migrations as $migration) {
            $migration->permanent_delete();
        }

        $cleared = array('removed' => array(), 'failed' => array());
        if ($sandboxed) {
            // Its manifest has no contracts to name a kind of record by, so no
            // shared row is known to be its own: nothing is cleared, and its
            // numbers are noted like any plugin's (above).
            SandboxPluginManager::teardown($name);
        } elseif ($installed) {
            // Step 6: Run uninstall hook. Runs after scaffolding cleanup but before
            // tables are dropped, so the hook can still query the plugin's own
            // tables for external teardown (e.g. revoking cached API keys).
            $uninstall_file = PathHelper::getAbsolutePath("plugins/{$name}/uninstall.php");
            if (file_exists($uninstall_file)) {
                require_once($uninstall_file);
                $uninstall_fn = $name . '_uninstall';
                if (function_exists($uninstall_fn)) {
                    $result = call_user_func($uninstall_fn);
                    if ($result === false) {
                        throw new Exception("Plugin '$name' uninstall script returned failure.");
                    }
                }
            }

            // Step 6b: What its records left in core's shared tables, which name
            // them by kind and number (photos, saved versions, search texts,
            // attachments, reactions, reports).
            $cleared = PluginSharedRows::clear((string)$name, is_array($manifest) ? $manifest : array());

            // Step 7: Drop plugin tables, less those that are not its own. Their
            // names are read from its class files as text, which loads none of
            // them (avoids missing-dep issues when the plugin's code path is
            // partially torn down). Also drops orphan sequences — Joinery's
            // sequences aren't column-owned in pg_depend, so DROP TABLE CASCADE
            // doesn't sweep them automatically.
            $dblink = DbConnector::get_instance()->get_db_link();
            foreach (array_diff(PluginInstallIdentity::declaredTables((string)$name), array_keys($not_ours['table'])) as $tablename) {
                // A table whose rows carry a Fortress anchor seal (the
                // mailbox's mailboxes and domains) retires every seal in
                // the transaction that drops it (FortressAnchorRows, D5).
                $anchor_fact = FortressAnchorRows::factForTable($tablename);
                $anchor_ids = array();
                if ($anchor_fact !== null
                        && $dblink->query("SELECT to_regclass('public." . $tablename . "') IS NOT NULL")->fetchColumn()) {
                    $anchor_ids = $dblink->query('SELECT ' . FortressAnchor::FACTS[$anchor_fact][1] . ' FROM ' . $tablename)
                        ->fetchAll(PDO::FETCH_COLUMN);
                }
                if ($anchor_ids) {
                    FortressAnchorRows::bulkWrite($anchor_fact, $anchor_ids, function () use ($dblink, $tablename) {
                        $dblink->exec("DROP TABLE IF EXISTS " . $tablename . " CASCADE");
                    }, true);
                } else {
                    $dblink->exec("DROP TABLE IF EXISTS " . $tablename . " CASCADE");
                }

                $seq_stmt = $dblink->prepare(
                    "SELECT relname FROM pg_class WHERE relkind = 'S' AND relname LIKE ?"
                );
                $seq_stmt->execute([$tablename . '\_%']);
                foreach ($seq_stmt->fetchAll(PDO::FETCH_COLUMN) as $seqname) {
                    // A sequence of a longer-named table that is still
                    // there (abc_things_archive_id_seq beside abc_things)
                    // is that table's, not this one's.
                    $owner = PluginInstallIdentity::tableOfSequence((string)$seqname);
                    if ($owner !== null && strlen($owner) > strlen($tablename)) {
                        continue;
                    }
                    if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $seqname)) {
                        $dblink->exec("DROP SEQUENCE IF EXISTS " . $seqname . " CASCADE");
                    }
                }
            }

            // The rules that named those tables go with them. permanent_delete()
            // counts rows in every rule's table first, so a rule left behind would
            // refuse every delete of its source until the next update_database.
            DeletionRule::pruneOrphanedRules();
        }

        // Step 7b: Everything else the install's ledger names: settings an
        // earlier version declared, credentials of a purpose it no longer
        // declares, tables a migration made, records under its name, and its
        // classes and actions in hand-made API key scopes. What could not be
        // removed stays in the ledger, and the next install of this name
        // finishes it before it begins (PluginInstallIdentity::begin()).
        $left = PluginInstallIdentity::finish($install_id);
        if ($files_gone) {
            // Its tables went with the ledger, so their rules go now.
            DeletionRule::pruneOrphanedRules();
        }
        // The note was written to the row beside this copy of it.
        $plugin->set_as_stored('plg_last_ids', Plugin::get_by_plugin_name($name)->get('plg_last_ids'));

        // Step 8: The row stays, as the record. Data is gone; the files are
        // root's to remove. sync() leaves an uninstalled row alone, so the
        // directory sitting there until root's next tick registers nothing.
        // The row keeps the install id, which the removal request names and
        // the next install's begin() reads.
        $plugin->set('plg_status', Plugin::STATUS_UNINSTALLED);
        $plugin->set('plg_active', 0);
        // What the compatibility check stored was about this install.
        $this->setCompatibility($plugin, array());
        $plugin->set('plg_uninstalled_time', gmdate('Y-m-d H:i:s'));
        $problems = array();
        if (!empty($left)) {
            $problems[] = 'Uninstall could not remove: ' . implode(', ', $left) . '. The next install of this plugin removes them first.';
            error_log("Plugin uninstall ('$name'): could not remove " . implode(', ', $left));
        }
        if (!empty($cleared['failed'])) {
            $problems[] = 'Uninstall could not clear everything its records left in: ' . implode(', ', array_keys($cleared['failed']))
                . '. Those rows stay, and no new record is given their numbers.';
            error_log("Plugin uninstall ('$name'): shared rows not cleared: " . json_encode($cleared['failed']));
        }
        if (!empty($cleared['removed'])) {
            error_log("Plugin uninstall ('$name'): shared rows cleared: " . json_encode($cleared['removed']));
        }
        $plugin->set('plg_install_error', $problems ? implode(' ', $problems) : null);

        // Step 9: Ask root to remove the files.
        return $this->requestRemoval($plugin, $requested_by === null ? null : (int)$requested_by);
    }

    /** @var array<string,array<string,int>> what the last uninstall() left because another holds it */
    private $kept_at_uninstall = array();

    /**
     * What the last uninstall() found named in the plugin's files and left
     * where it is, because core or another plugin holds it.
     *
     * @return array<string,array<string,int>> holder ('core' or a plugin) => kind (setting, app_purpose, table) => how many
     */
    public function keptAtUninstall(): array {
        return $this->kept_at_uninstall;
    }

    /**
     * Ask root to remove an uninstalled plugin's files, and save the row with
     * the request's id: the one the Plugins page shows. uninstall() asks, and
     * Run removal again (plugin_remover_run) asks again when that failed.
     *
     * The request carries the name and the row's install id;
     * PluginRemoval::refusal() is what root checks, and it refuses once the row
     * holds another install's id. A plugin whose manifest declares a
     * host_remover gets one request that runs the remover (what its installer
     * put on the machine goes) and then removes the files: one request, not
     * two, because two from one call run in random order
     * (specs/plugin_host_removal.md D6).
     *
     * @return string The request's id, or '' when the directory is already gone
     */
    public function requestRemoval(Plugin $plugin, ?int $requested_by = null): string {
        $name = (string)$plugin->get('plg_name');
        $install_id = (string)$plugin->get('plg_install_id');
        $request_id = '';
        if (is_dir(PathHelper::getAbsolutePath("plugins/{$name}"))) {
            if (PluginRemoval::declared_remover($name, PathHelper::getAbsolutePath('plugins')) !== '') {
                $request_id = RootRequest::submit('run_plugin_remover', array('plugin' => $name, 'install_id' => $install_id), $requested_by);
            } else {
                $request_id = RootRequest::submit('remove_plugin', array('name' => $name, 'install_id' => $install_id), $requested_by);
            }
        }
        $this->setRemoveRequestId($plugin, $request_id);
        $plugin->save();
        return $request_id;
    }

    /**
     * Note on the row of every uninstalled plugin whose removal has finished
     * that it has (Plugin::removal_finished()): its request says done, or
     * nothing is queued and the folder is gone. Asked by each sync, and by the
     * Plugins page as it loads. Kept like the request's id, and cleared with it.
     */
    public function recordFinishedRemovals(): void {
        foreach (new MultiPlugin(array('plg_status' => Plugin::STATUS_UNINSTALLED)) as $plugin) {
            $name = (string)$plugin->get('plg_name');
            $meta = json_decode((string)$plugin->get('plg_metadata'), true);
            $meta = is_array($meta) ? $meta : array();
            if (!empty($meta['_removal_finished'])) {
                continue;
            }
            if ($plugin->removal_finished()
                    || (!is_dir($this->getExtensionPath($name)) && !PluginInstallIdentity::removalPending($name))) {
                $meta['_removal_finished'] = true;
                Plugin::updateColumns((int)$plugin->key, array('plg_metadata' => json_encode($meta)));
            }
        }
    }

    /**
     * Record (or clear, with '') the removal request on the row, under a
     * runtime key of plg_metadata so sync()'s metadata refresh carries it over.
     * Either way no earlier removal's finish stands for this one, and files
     * that were missing are not waited for any more.
     */
    protected function setRemoveRequestId(Plugin $plugin, string $request_id): void {
        $meta = json_decode((string)$plugin->get('plg_metadata'), true);
        if (!is_array($meta)) {
            $meta = array();
        }
        unset($meta['_removal_finished'], $meta['_files_missing_since'], $meta['_files_missing_of'], $meta['_suspended_tasks']);
        if ($request_id === '') {
            unset($meta['_remove_request_id']);
        } else {
            $meta['_remove_request_id'] = $request_id;
        }
        $plugin->set('plg_metadata', json_encode($meta));
    }

    // ========== Public API Methods (Backward Compatibility) ==========

    /**
     * The plugins of this site, uninstalled ones left out, whose folder is not
     * there, in two lists of names:
     *
     *   'on'     those that are on. The folder may be back within the minute
     *            (a container that fetches it at its start) or with the next
     *            upgrade, so sync() switches one off and marks its row.
     *   'found'  those nobody ever installed or switched on: a row sync() made
     *            for a folder it found. There is nothing of theirs to lose, so
     *            sync() uninstalls them.
     *
     * One that was installed and is off is in neither. A folder can be missing
     * because the upgrade source did not answer, and uninstalling deletes a
     * plugin's records: that is a person's to ask for, on the Plugins page.
     *
     * @return array{on: string[], found: string[]}
     */
    public function pluginsWithFilesGone(): array {
        $out = array('on' => array(), 'found' => array());
        foreach (new MultiPlugin(array()) as $plugin) {
            $name = (string)$plugin->get('plg_name');
            if ($name === '' || $plugin->is_uninstalled() || is_dir($this->getExtensionPath($name))) {
                continue;
            }
            if ($plugin->is_active()) {
                $out['on'][] = $name;
            } elseif (!$plugin->get('plg_installed_time') && !$plugin->get('plg_last_activated_time') && !$plugin->get('plg_install_id')) {
                $out['found'][] = $name;
            }
        }
        return $out;
    }

    /**
     * Switch off each plugin that is on and has no folder, and with it every
     * plugin that is on and requires it, those that require others first.
     * Nothing holds one on: its code is not there to run, whatever the theme
     * or another plugin asks for. Each row is marked
     * (plg_metadata._files_missing_since), so filesCameBack() switches it on
     * again; one that has its own files is marked with the plugin it waits for
     * (_files_missing_of). Switching it on, by whoever, and uninstalling it
     * end the mark.
     *
     * @param string[] $names the plugins that are on and have no folder
     * @return string[] a line for each, for the sync's result
     */
    private function switchOffWithoutFiles(array $names): array {
        $lines = array();
        foreach ($names as $gone) {
            foreach (array_merge($this->activeDependentsDeepestFirst($gone), array($gone)) as $name) {
                $plugin = Plugin::get_by_plugin_name($name);
                if (!$plugin || !$plugin->is_active()) {
                    continue;
                }
                $has_files = is_dir($this->getExtensionPath($name));
                $why = $has_files ? "it requires '$gone', whose files are missing" : 'its files are missing';
                $this->without_files[$name] = true;
                try {
                    try {
                        $this->deactivate($name);
                    } catch (Throwable $e) {
                        // Its deactivate.php may need the code that is gone.
                        error_log("PluginManager sync: '$name' is switched off without its deactivate.php, which failed: " . $e->getMessage());
                        $this->hookless_deactivation[$name] = true;
                        $this->deactivate($name);
                    }
                } catch (Throwable $e) {
                    $lines[] = "Plugin '$name': $why, and it could not be switched off - " . $e->getMessage();
                    continue;
                } finally {
                    unset($this->without_files[$name], $this->hookless_deactivation[$name]);
                }
                $plugin = Plugin::get_by_plugin_name($name);
                $this->setFilesMissing($plugin, gmdate('Y-m-d H:i:s'), $has_files ? $gone : '');
                $plugin->save();
                $lines[] = "Plugin '$name': $why, so it was switched off. Its records are kept, and it comes back on once "
                    . ($has_files ? 'those' : 'its') . ' files are back.';
            }
        }
        return $lines;
    }

    /** Write (or, with '', end) the mark of a plugin switched off because its files were missing. The caller saves the row. */
    private function setFilesMissing($plugin, string $since, string $of = ''): void {
        $meta = json_decode((string)$plugin->get('plg_metadata'), true);
        $meta = is_array($meta) ? $meta : array();
        unset($meta['_files_missing_since'], $meta['_files_missing_of']);
        if ($since !== '') {
            $meta['_files_missing_since'] = $since;
        }
        if ($of !== '') {
            $meta['_files_missing_of'] = $of;
        }
        $plugin->set('plg_metadata', json_encode($meta));
    }

    /**
     * Switch on again each plugin a sync switched off because its folder was
     * missing, once the folder is there. One that requires another waits for
     * it, so the rows are gone round again while a round switched one on. One
     * that cannot be switched on keeps its mark and is tried by the next sync.
     *
     * @return string[] lines for the sync's result
     */
    private function filesCameBack(): array {
        $lines = array();
        $waiting = array();
        foreach (new MultiPlugin(array(), array('plg_name' => 'ASC')) as $plugin) {
            $name = (string)$plugin->get('plg_name');
            $of = $plugin->files_missing_of();
            if ($plugin->files_missing_since() !== '' && !$plugin->is_active() && !$plugin->is_uninstalled()
                    && is_dir($this->getExtensionPath($name)) && ($of === '' || is_dir($this->getExtensionPath($of)))) {
                $waiting[$name] = '';
            }
        }
        do {
            $progress = false;
            foreach (array_keys($waiting) as $name) {
                try {
                    $this->activate($name);
                } catch (Throwable $e) {
                    $waiting[$name] = $e->getMessage();
                }
                // On, whatever a step after the switch-on threw.
                if (Plugin::get_by_plugin_name($name)->is_active()) {
                    unset($waiting[$name]);
                    $lines[] = "Plugin '$name': its files are back, so it was switched on again.";
                    $progress = true;
                }
            }
        } while ($progress && $waiting);
        foreach ($waiting as $name => $why) {
            $lines[] = "Plugin '$name': its files are back, but it could not be switched on again; the next sync tries again - $why";
        }
        return $lines;
    }

    /**
     * Comprehensive plugin sync: filesystem scan, table updates, migrations, deletion rules.
     *
     * Overrides the base sync() so that every caller (upgrade.php, the installer,
     * marketplace, admin UI) automatically gets the full behaviour.
     *
     * @return array Sync result with keys: added, updated, total, table_messages (the schema changes
     *               made, each one a change), migration_messages, migrations_run (each plugin migration
     *               run: plugin, id, outcome applied|failed|deferred), warnings (what needs attention,
     *               a table step's errors among them)
     */
    /**
     * Fail the sync when two active participants (core or an active plugin) declare
     * the same basename inside a flat, globally-resolved directory (ajax/, utils/,
     * tests/). Those files resolve at a shared global URL, so their basenames must be
     * unique across core and every active plugin. Newly discovered plugins register
     * inactive and therefore never trip this check until they are activated.
     *
     * @throws Exception on the first duplicate found, naming both participants.
     */
    protected function validateFlatNamespaceCollisions(): void {
        require_once(PathHelper::getIncludePath('data/plugins_class.php'));

        $dir_types = ['ajax', 'utils', 'tests'];
        $base = PathHelper::getIncludePath('');
        // Map "{dir_type}/{basename}" => owning participant name.
        $seen = [];

        $collect = function (string $participant, string $dir_abs) use (&$seen, $dir_types) {
            foreach ($dir_types as $dir_type) {
                $dir = rtrim($dir_abs, '/') . '/' . $dir_type;
                if (!is_dir($dir)) {
                    continue;
                }
                foreach (glob($dir . '/*.php') as $file) {
                    $key = $dir_type . '/' . basename($file);
                    if (isset($seen[$key]) && $seen[$key] !== $participant) {
                        throw new Exception(
                            "Plugin sync aborted: flat-namespace collision on {$key} — declared by both "
                            . "'{$seen[$key]}' and '{$participant}'. Files in ajax/, utils/, and tests/ resolve "
                            . "at a shared global URL, so their basenames must be unique across core and all "
                            . "active plugins. Rename one file."
                        );
                    }
                    $seen[$key] = $participant;
                }
            }
        };

        // Core first, then each active plugin.
        $collect('core', $base);

        foreach (PluginHelper::activePluginRows() as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            $collect($plugin_name, $base . 'plugins/' . $plugin_name);
        }
    }

    /**
     * Create missing tables and add missing columns for every active plugin's
     * data classes — the additive half of what sync() does to plugin schema,
     * and nothing else (no constraint, index, foreign-key or migration work).
     *
     * update_database runs this BEFORE core migrations. Plugin schema otherwise
     * lands only in sync(), which runs after them, so a migration that read or
     * wrote a new plugin column failed on its first run with "column does not
     * exist" and passed on the second — an ordering fault that looked like a
     * flaky migration. sync() repeats the same pass afterwards; the repeat is
     * a no-op because everything it would add is already there.
     *
     * @return array ['messages' => string[], 'errors' => string[]]
     */
    public function syncTables() {
        require_once(PathHelper::getIncludePath('includes/DatabaseUpdater.php'));
        require_once(PathHelper::getIncludePath('data/plugins_class.php'));
        $database_updater = new DatabaseUpdater(false, true /* upgrade */, false);
        $messages = array();
        $errors = array();
        foreach (PluginHelper::activePluginRows() as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            $table_result = $database_updater->runPluginTablesOnly($plugin_name);
            foreach (($table_result['messages'] ?? []) as $m) {
                $messages[] = $m;
            }
            foreach (($table_result['errors'] ?? []) as $e) {
                $errors[] = "$plugin_name: $e";
            }
        }
        return array('messages' => $messages, 'errors' => $errors);
    }

    /** A plugin is switched on by plg_active, the flag every loader reads: active or inactive by it. */
    protected function statusWhenNotStaleSql() {
        return "CASE WHEN COALESCE(plg_active, 0) = 1 THEN 'active' ELSE 'inactive' END";
    }

    /**
     * One table step's result, split for sync(): what the step changed goes in
     * table_messages, each one a schema change; what it could not do or wants
     * looked at (an error, a warning) goes in warnings, named for the plugin.
     */
    public static function routeTableStep($plugin_name, $step, array $step_result, array &$table_messages, array &$warnings) {
        foreach (($step_result['messages'] ?? []) as $message) {
            $table_messages[] = $message;
        }
        foreach (($step_result['warnings'] ?? []) as $warning) {
            $warnings[] = "$plugin_name: $warning";
        }
        foreach (($step_result['errors'] ?? []) as $error) {
            $warnings[] = "$plugin_name: $step error - $error";
        }
    }

    public function sync(array $options = array()) {
        // Before the parent's pass, which would switch one off without what
        // needs it, or leave it on where something does.
        $gone = $this->pluginsWithFilesGone();
        $off_lines = $this->switchOffWithoutFiles($gone['on']);

        $result = parent::sync($options);

        foreach ($off_lines as $line) {
            error_log("PluginManager sync: {$line}");
            $result['warnings'][] = $line;
        }

        foreach ($gone['found'] as $gone_name) {
            try {
                $this->uninstall($gone_name);
                $result['removed_gone'][] = $gone_name;
                error_log("PluginManager sync: plugin '{$gone_name}' was never installed and its folder is gone; uninstalled.");
            } catch (Throwable $e) {
                $result['warnings'][] = "Plugin '{$gone_name}': its folder is gone, and uninstalling it failed - " . $e->getMessage();
                error_log("PluginManager sync: plugin '{$gone_name}' folder gone, uninstall failed: " . $e->getMessage());
            }
        }

        $this->recordFinishedRemovals();

        // A plugin whose install failed stays in 'error' after the fix for the
        // failure ships, because nothing re-runs the install. Its files changing
        // is the sign the fix may have arrived, so try the install again here.
        $retried = $this->retryErroredPlugins($result['updated'] ?? array());
        if (!empty($retried)) {
            $result['retried_install'] = $retried;
        }

        // Guard the flat global namespace (ajax/, utils/, tests/) against basename
        // collisions across core and all active plugins BEFORE any schema mutation.
        // The active-plugin set is fresh here and nothing has been written yet, so a
        // collision aborts the whole sync with no partial state.
        $this->validateFlatNamespaceCollisions();

        // Areas: each active plugin's areas follow their manifest (a word it no
        // longer names is let go; an area without a word tries its word, then
        // its fallback), and a word core now answers too is reported; the area
        // keeps it (§2.4, §2.8).
        foreach (array_keys(PluginHelper::getActivePlugins()) as $active_name) {
            foreach (PluginAreas::assign((string)$active_name) as $note) {
                error_log("PluginManager sync: {$note}");
                $result['area_notes'][] = $note;
            }
        }
        foreach (PluginAreas::coreClashes() as $clash) {
            error_log("PluginManager sync: {$clash}");
            $result['warnings'][] = $clash;
        }

        // A core page clash refuses activation, but an upgrade can give an
        // active plugin a serve.php or index.php later: report it here.
        foreach (array_keys(PluginHelper::getActivePlugins()) as $active_name) {
            $view_clash = self::coreViewClash($active_name);
            if ($view_clash !== null) {
                error_log("PluginManager sync: {$view_clash}");
                $result['warnings'][] = $view_clash;
            }
        }

        // File origin tags across the active plugins: reported, not fatal — the
        // catalog keeps the first owner, and the operator must see the clash.
        require_once(PathHelper::getIncludePath('includes/FileSourceDeclarations.php'));
        FileSourceDeclarations::reset();
        $active_names = array_keys(PluginHelper::getActivePlugins());
        foreach ($active_names as $active_name) {
            foreach (FileSourceDeclarations::errorsFor($active_name, $active_names) as $error) {
                error_log("PluginManager sync: plugin '{$active_name}': {$error}");
                $result['warnings'][] = "Plugin '{$active_name}': {$error}";
            }
        }

        // The same for what each active plugin implements: an entry that is
        // not usable is left out by the reader, and the operator must see why.
        PluginContracts::reset();
        foreach ($active_names as $active_name) {
            foreach (PluginContracts::errorsFor($active_name, $active_names) as $error) {
                error_log("PluginManager sync: plugin '{$active_name}': {$error}");
                $result['warnings'][] = "Plugin '{$active_name}': {$error}";
            }
            // A warning here too, never a refusal: the vault's read sites fail
            // closed on their own for a plugin whose hooks do not add up.
            foreach (VaultDeclaredHooks::errorsFor($active_name) as $error) {
                error_log("PluginManager sync: plugin '{$active_name}': {$error}");
                $result['warnings'][] = "Plugin '{$active_name}': {$error}";
            }
            foreach (PluginProvisioning::errorsFor($active_name) as $error) {
                error_log("PluginManager sync: plugin '{$active_name}': {$error}");
                $result['warnings'][] = "Plugin '{$active_name}': {$error}";
            }
            // Its kind, uses and extends lines: refused when it is next
            // installed or switched on, so the operator hears of it now.
            $active_manifest = $this->liveManifest($active_name);
            if (is_array($active_manifest) && !SandboxPlugins::isSandboxed((string)$active_name)) {
                foreach (PluginRelations::errorsFor((string)$active_name, $active_manifest, function ($other) {
                    return $this->liveManifest($other);
                }) as $error) {
                    error_log("PluginManager sync: plugin '{$active_name}': {$error}");
                    $result['warnings'][] = "Plugin '{$active_name}': {$error}";
                }
            }
            // Entries nothing reads: under a contract whose owner is not
            // installed (a misspelled owner looks the same), or under an
            // internal contract in a plugin Joinery did not build.
            foreach (PluginContracts::unreadFor($active_name) as $notice) {
                $result['warnings'][] = "Plugin '{$active_name}': {$notice}";
            }
        }

        // Update database tables and run migrations for all active plugins.
        //
        // DatabaseUpdater is instantiated with upgrade=true so unique
        // constraints declared via `unique` / `unique_with` in plugin data
        // classes are created automatically — the core update_database
        // pipeline excludes plugin classes, so without this step a plugin
        // table's unique constraints are never created. New plugin tables
        // are empty so the upgrade gating is safe.
        require_once(PathHelper::getIncludePath('includes/DatabaseUpdater.php'));
        require_once(PathHelper::getIncludePath('data/plugins_class.php'));
        $database_updater = new DatabaseUpdater(false, true /* upgrade */, false);
        $active_plugins = PluginHelper::activePluginRows();
        $table_messages = [];
        $migration_messages = [];
        $migrations_run = [];
        $result['warnings'] = $result['warnings'] ?? [];
        foreach ($active_plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');

            // A sandboxed plugin's model files, read again in the parser jail
            // and stored on its row. A file gone bad keeps the stored copy,
            // and its fenced calls are refused until it reads clean.
            if (SandboxPlugins::isSandboxed($plugin_name)) {
                try {
                    SandboxModels::refresh($plugin_name);
                    SandboxModels::storePending($plugin_name);
                } catch (Exception $e) {
                    $result['warnings'][] = "$plugin_name: its model files were not read again, so the site keeps what it read before - " . $e->getMessage();
                }
            }

            // Update tables (adds missing columns, creates new tables)
            self::routeTableStep($plugin_name, 'table', $database_updater->runPluginTablesOnly($plugin_name),
                $table_messages, $result['warnings']);

            // Add unique constraints declared via `unique` / `unique_with`
            // on plugin classes. Discover classes the same way
            // runPluginTablesOnly does and run constraint sync against them.
            try {
                $plugin_classes = LibraryFunctions::discover_model_classes([
                    'require_tablename' => true,
                    'require_field_specifications' => true,
                    'include_plugins' => true,
                    'plugin_filter' => $plugin_name,
                ]);

                // Column modifications (type/length widening, nullability) for existing
                // plugin columns — the same pass core tables get from
                // update_database --upgrade. upgrade=true / cleanup=false on this updater
                // means specs are applied but columns are never dropped here.
                self::routeTableStep($plugin_name, 'column modification',
                    $database_updater->processAdvancedColumnOperations($plugin_classes),
                    $table_messages, $result['warnings']);

                self::routeTableStep($plugin_name, 'unique constraint',
                    $database_updater->manageUniqueConstraints($plugin_classes),
                    $table_messages, $result['warnings']);

                // Apply declarative indexes (index / index_with / $index_specifications)
                // on plugin classes, same gating as the core updater.
                self::routeTableStep($plugin_name, 'index',
                    $database_updater->manageIndexes($plugin_classes),
                    $table_messages, $result['warnings']);

                // Materialize declared foreign keys ('foreign_key' field-spec key)
                // on plugin classes — same pass core tables get from update_database.
                self::routeTableStep($plugin_name, 'foreign key',
                    $database_updater->manageForeignKeys($plugin_classes),
                    $table_messages, $result['warnings']);
            } catch (Exception $e) {
                $result['warnings'][] = "$plugin_name: constraint/index sync error - " . $e->getMessage();
            }

            // Run pending migrations
            try {
                $migration_results = $this->runPendingMigrations($plugin_name);
                foreach ($migration_results as $m) {
                    list($outcome, $message) = self::migrationOutcome($plugin_name, $m);
                    $migration_messages[] = $message;
                    $migrations_run[] = ['plugin' => $plugin_name, 'id' => (string)($m['id'] ?? ''), 'outcome' => $outcome];
                }
            } catch (Exception $e) {
                $migration_messages[] = "$plugin_name: migration error - " . $e->getMessage();
                $migrations_run[] = ['plugin' => $plugin_name, 'id' => '', 'outcome' => 'failed'];
            }
        }
        $result['table_messages'] = $table_messages;
        $result['migration_messages'] = $migration_messages;
        $result['migrations_run'] = $migrations_run;

        // Register deletion rules for ALL active plugins
        require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
        $deletion_rule_messages = PluginHelper::registerAllActiveDeletionRules();

        // Prune any rule referencing a table no currently-loaded model (core or
        // plugin) declares. Safe to run unconditionally - core rules were just
        // re-registered earlier in this same request (utils/update_database.php
        // Step 3.5) and every active plugin's rules were just re-registered above,
        // so this is the point where the full picture is freshest.
        require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));
        $deletion_rule_messages = array_merge($deletion_rule_messages, DeletionRule::pruneOrphanedRules());
        if (!empty($deletion_rule_messages)) {
            $result['deletion_rule_messages'] = $deletion_rule_messages;
        }

        // Sync declarative menus (admin sidebar + user dropdown) for all active plugins
        foreach ($active_plugins as $plugin) {
            $this->syncMenus($plugin->get('plg_name'));
        }
        $menu_messages = $this->pruneInactivePluginMenus($active_plugins);
        if (!empty($menu_messages)) {
            $result['menu_messages'] = $menu_messages;
        }

        // Sync declarative settings for all active plugins — seeds any that
        // were added in a newer manifest version
        $settings_messages = [];
        foreach ($active_plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            try {
                $this->syncSettings($plugin_name);
            } catch (Exception $e) {
                $settings_messages[] = "$plugin_name: " . $e->getMessage();
                error_log("syncSettings skipped for '$plugin_name': " . $e->getMessage());
            }
        }
        if (!empty($settings_messages)) {
            $result['settings_messages'] = $settings_messages;
        }

        // Activate declared tasks for all active plugins — picks up a task added
        // to a plugin that was already active, which no activate cycle would.
        // Runs after syncSettings so a task's settings exist before it can run.
        require_once(PathHelper::getIncludePath('includes/ScheduledTaskRegistry.php'));
        $task_messages = [];
        foreach ($active_plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            try {
                $activated = ScheduledTaskRegistry::activateDeclared($plugin_name);
                foreach ($activated as $task_name) {
                    $task_messages[] = "$plugin_name: activated '$task_name'";
                }
            } catch (Throwable $e) {
                $task_messages[] = "$plugin_name: task activation failed — " . $e->getMessage();
                error_log("activateDeclared skipped for '$plugin_name': " . $e->getMessage());
            }
        }
        if (!empty($task_messages)) {
            $result['task_messages'] = $task_messages;
        }

        // Run each active plugin's sync.php hook. Last, so a hook that seeds
        // rows can rely on its tables, settings and tasks all being current.
        $sync_hook_messages = [];
        foreach ($active_plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            foreach ($this->runSyncHook($plugin_name) as $message) {
                $sync_hook_messages[] = "$plugin_name: $message";
            }
        }
        if (!empty($sync_hook_messages)) {
            $result['sync_hook_messages'] = $sync_hook_messages;
        }

        // Whoever made it: every backup of the site is refused while it is there.
        $unrestorable = BackupSchemaCheck::warning();
        if ($unrestorable !== '') {
            $result['warnings'][] = $unrestorable;
        }

        // The page blocks the active plugins ship: one added in a new version
        // of a plugin that is on. Before the content packs, which may name it.
        $blocks_error = $this->registerPageBlocks(array_map(function ($plugin) {
            return (string)$plugin->get('plg_name');
        }, is_array($active_plugins) ? $active_plugins : iterator_to_array($active_plugins)));
        if ($blocks_error !== null) {
            $result['warnings'][] = $blocks_error;
        }

        // Each active plugin's content packs not yet applied since its install:
        // one added in a new version of the plugin, or one that failed before.
        // After the hooks, so a pack can rely on whatever they seed.
        $content_pack_messages = [];
        foreach ($active_plugins as $plugin) {
            $plugin_name = $plugin->get('plg_name');
            if (SandboxPlugins::isSandboxed($plugin_name)) {
                continue;
            }
            try {
                foreach (PluginContentPacks::apply_pending($plugin_name) as $message) {
                    $content_pack_messages[] = "$plugin_name: $message";
                }
            } catch (Throwable $e) {
                $content_pack_messages[] = "$plugin_name: content packs not applied: " . $e->getMessage();
                error_log("PluginManager sync: content packs for '$plugin_name' not applied: " . $e->getMessage());
            }
        }
        if (!empty($content_pack_messages)) {
            $result['content_pack_messages'] = $content_pack_messages;
        }

        // What each active plugin holds after the sync, into its install's
        // ledger. A conflict (a thing another install's ledger holds) is a
        // warning here; install and activation refuse it.
        foreach (PluginHelper::activePluginRows() as $plugin) {
            $plugin_name = (string)$plugin->get('plg_name');
            try {
                PluginInstallIdentity::snapshot($plugin_name);
            } catch (Throwable $e) {
                $result['warnings'][] = "$plugin_name: install ledger - " . $e->getMessage();
            }
        }

        // Once per site, after the areas have their words: stored links to the
        // addresses that moved into plugin areas follow them (PluginAddressMoves).
        try {
            $moved = PluginAddressMoves::runOnce();
            if (!empty($moved)) {
                $result['address_moves'] = $moved;
            }
        } catch (Throwable $e) {
            $result['warnings'][] = 'Stored links to moved plugin pages were not rewritten; the next sync tries again - ' . $e->getMessage();
            error_log('PluginManager sync: PluginAddressMoves: ' . $e->getMessage());
        }

        // A plugin that was switched off because its files were missing comes
        // back on once they are there. First, for one the check below holds
        // off may require it.
        try {
            foreach ($this->filesCameBack() as $line) {
                error_log("PluginManager sync: {$line}");
                $result['warnings'][] = $line;
            }
        } catch (Throwable $e) {
            $result['warnings'][] = 'Plugins whose files are back were not all switched on again - ' . $e->getMessage();
            error_log('PluginManager sync: plugins whose files are back: ' . $e->getMessage());
        }

        // A plugin the compatibility check switched off comes back on once
        // it fits again.
        try {
            foreach ($this->compatibilityComeBack() as $line) {
                error_log("PluginManager sync: {$line}");
                $result['warnings'][] = $line;
            }
        } catch (Throwable $e) {
            $result['warnings'][] = 'The compatibility check did not finish - ' . $e->getMessage();
            error_log('PluginManager sync: compatibility check: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Run a plugin's optional sync.php hook.
     *
     * The counterpart to activate.php for work that must happen on every sync,
     * not just at activation: seeding rows a plugin declares on disk (the way
     * plugin.json declares settings and a task's .json declares its schedule),
     * reconciling on-disk assets against database records, and similar.
     *
     * The hook is `plugins/{name}/sync.php` defining `{name}_sync()`. It returns
     * an array of human-readable messages, surfaced in the sync result. It must
     * be idempotent — sync runs on every deploy and on demand from the admin.
     *
     * Failure is never fatal: a broken hook logs and the rest of the sync
     * completes, because sync is also how an operator repairs a broken install.
     *
     * @param string $plugin_name
     * @return string[] messages from the hook
     */
    public function runSyncHook($plugin_name) {
        if (!PluginHelper::isPluginName($plugin_name)) {
            error_log('sync.php hook refused for ' . json_encode($plugin_name) . ': not a plugin name');
            return array();
        }
        $sync_file = PathHelper::getAbsolutePath("plugins/{$plugin_name}/sync.php");
        if (!file_exists($sync_file)) return array();

        try {
            require_once($sync_file);
            $sync_fn = $plugin_name . '_sync';
            if (!function_exists($sync_fn)) return array();
            $messages = $sync_fn();
            return is_array($messages) ? $messages : array();
        } catch (Throwable $e) {
            error_log("sync.php hook failed for plugin '$plugin_name': " . $e->getMessage());
            return array('sync hook failed — ' . $e->getMessage());
        }
    }

    /**
     * The account that owns the code tree — root on a node, the developer's
     * account on a development box. Read off public_html rather than named,
     * because it differs per machine and a hardcoded name would be wrong on
     * whichever kind this is not.
     *
     * Used to tell an operator which account to run an install as.
     */
    public static function tree_owner_name() {
        $uid = @fileowner(PathHelper::getRootDir());
        if ($uid === false) {
            return 'root';
        }
        $pw = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;
        return is_array($pw) && !empty($pw['name']) ? (string)$pw['name'] : 'root';
    }

    /**
     * Get all plugins that depend on a given plugin
     * @param string $plugin_name Plugin name
     * @param bool $active_only Only dependents that are active: deactivation
     *        asks this, since an inactive dependent runs nothing and its own
     *        activation refuses while what it needs is off. Uninstall counts
     *        every installed dependent, whose data may still point at the
     *        tables uninstall drops.
     * @return array Array of dependent plugin names
     */
    protected function getDependents($plugin_name, $active_only = false) {
        $dependents = array();

        // Each installed plugin's live manifest is asked, not the stored
        // dependency rows: those are written only when a plugin is validated,
        // so a depends added to plugin.json after its activation was never
        // recorded, and the plugin it names could be deactivated under it.
        // An uninstalled plugin depends on nothing any more.
        foreach (new MultiPlugin() as $row) {
            $dependent = (string)$row->get('plg_name');
            if ($dependent === $plugin_name || $row->is_uninstalled()
                || ($active_only && !$row->is_active())) {
                continue;
            }
            $manifest = $this->liveManifest($dependent);
            // An extension counts as depending on its parent.
            if (is_array($manifest) && array_key_exists($plugin_name, PluginRelations::required($manifest))) {
                $dependents[] = $dependent;
            }
        }

        return array_unique($dependents);
    }

    // ========== The compatibility check ==========
    //
    // A plugin built on another (it names it under "uses", or "extends" it)
    // is read against that plugin's files by PluginCompatibility. What is
    // known about each plugin is on its row (PluginCompatibilityState).

    /**
     * Switch a plugin off because it names things a plugin it is built on
     * does not have.
     *
     * The plugins that require it go with it, and none of them is touched
     * until all of them can go: where the active theme needs one of them, the
     * whole group is left on and the plugin's row says so (left_on).
     * A plugin that is already off only has the items stored, so its
     * switch-on is refused for them. An item a superadmin switched it on over
     * counts for nothing.
     *
     * @param string      $name         the plugin
     * @param array       $items        what it lost (PluginCompatibility items)
     * @param string|null $from_release set by an upgrade: the release running
     *                                  now, so a run that does not land can put
     *                                  the row back (backOnAfterFailedUpgrade())
     * @return array{outcome:string,off:array,lines:array} outcome is one of
     *   'nothing' (no item counts), 'stored' (it was off), 'off', 'left_on'
     */
    public function switchOffByCheck($name, array $items, $from_release = null) {
        $out = array('outcome' => 'nothing', 'off' => array(), 'lines' => array());
        $row = Plugin::get_by_plugin_name($name);
        if (!$row || $row->is_uninstalled() || SandboxPlugins::isSandboxed((string)$name)) {
            return $out;
        }
        $state = PluginCompatibilityState::read($row);
        $open = PluginCompatibility::withoutOverridden($items, (array)($state['overridden'] ?? array()));
        if (empty($open)) {
            return $out;
        }
        $now = gmdate('Y-m-d H:i:s');
        $mark_run = function (array $new_state, array $old_state) use ($from_release) {
            unset($new_state['from_release'], $new_state['before_run']);
            $old_mark = (string)($old_state['from_release'] ?? '');
            // A mark counts only for the release it names: one left by an
            // earlier upgrade that landed says nothing about this run.
            $release = ($from_release !== null && $from_release !== '')
                ? (string)$from_release
                : ($old_mark !== '' && $old_mark === PluginCompatibilityState::runningRelease() ? $old_mark : '');
            if ($release === '') {
                return $new_state;
            }
            $new_state['from_release'] = $release;
            if ($old_mark === $release) {
                // Already marked by a run of this upgrade (one that was
                // killed): what the row held before that run is what counts.
                $new_state['before_run'] = $old_state['before_run'] ?? array('none' => true);
            } else {
                unset($old_state['from_release'], $old_state['before_run']);
                $new_state['before_run'] = $old_state ? $old_state : array('none' => true);
            }
            return $new_state;
        };
        $what = implode('; ', array_map(array('PluginCompatibility', 'describe'), $open));

        if (!$row->is_active()) {
            $new = $state;
            $new['items'] = $open;
            $new['time'] = $now;
            PluginCompatibilityState::write($row, $mark_run($new, $state));
            $out['outcome'] = 'stored';
            $out['lines'][] = "$name is off and stays off until it fits: $what";
            return $out;
        }

        // The group: the plugin and every plugin that is on and requires it,
        // those that require others first.
        $group = $this->activeDependentsDeepestFirst((string)$name);
        $group[] = (string)$name;
        foreach ($group as $member) {
            $hold = $this->themeHold($member);
            if ($hold !== '') {
                return $this->leaveOnByCheck($row, $state, $open, $mark_run, $out,
                    "$name no longer fits and STAYS ON, because " . ($member === $name ? 'it' : "$member, which requires it,")
                    . " cannot be switched off (" . $hold . "). It lost: $what");
            }
        }

        $switched = array();
        foreach ($group as $member) {
            $member_state = PluginCompatibilityState::read(Plugin::get_by_plugin_name($member));
            $new = PluginCompatibilityState::withoutCheckMarks($member_state);
            $new['off_by_check'] = true;
            $new['time'] = $now;
            unset($new['note'], $new['note_kind']);
            if ($member === $name) {
                $new['items'] = $open;
            } else {
                $new['because_of'] = (string)$name;
            }
            // The marks go on the row in the switch-off's own transaction.
            $this->check_deactivation[$member] = $mark_run($new, $member_state);
            $failure = '';
            try {
                try {
                    $this->deactivate($member);
                } catch (Throwable $e) {
                    // Left on it is a plugin running over what it no longer
                    // fits: off without its deactivate.php.
                    $failure = $e->getMessage();
                    $this->hookless_deactivation[$member] = true;
                    $this->check_deactivation[$member]['note'] = 'Switched off without its deactivate.php, which failed: ' . $failure;
                    $this->check_deactivation[$member]['note_kind'] = 'failed';
                    $this->deactivate($member);
                    error_log("Compatibility check: '$member' was switched off without its deactivate.php, which failed: $failure");
                }
            } catch (Throwable $e2) {
                unset($this->hookless_deactivation[$member], $this->check_deactivation[$member]);
                // It cannot go, so none of them goes: the ones already
                // switched off are switched back on, last first.
                foreach (array_reverse($switched) as $done) {
                    try {
                        $before = $done['state'];
                        $this->activateUnchecked($done['name']);
                        PluginCompatibilityState::write(Plugin::get_by_plugin_name($done['name']), $before);
                    } catch (Throwable $e3) {
                        error_log("Compatibility check: '{$done['name']}' could not be switched back on: " . $e3->getMessage());
                    }
                }
                $out['off'] = array();
                $out['lines'] = array();
                return $this->leaveOnByCheck($row, $state, $open, $mark_run, $out,
                    "$name no longer fits and STAYS ON, because " . ($member === $name ? 'it' : $member)
                    . " could not be switched off (" . $e2->getMessage() . "). It lost: $what");
            }
            unset($this->hookless_deactivation[$member], $this->check_deactivation[$member]);
            $switched[] = array('name' => $member, 'state' => $member_state);
            $out['off'][] = $member;
            $out['lines'][] = $member === $name
                ? "$name was switched off: $what"
                : "$member was switched off with $name, which it requires";
        }
        $out['outcome'] = 'off';
        return $out;
    }

    /** switchOffByCheck()'s other ending: the plugin stays on, and its row says why. */
    private function leaveOnByCheck($row, array $state, array $open, callable $mark_run, array $out, string $line) {
        $new = $state;
        $new['items'] = $open;
        $new['left_on'] = true;
        $new['time'] = gmdate('Y-m-d H:i:s');
        PluginCompatibilityState::write(Plugin::get_by_plugin_name((string)$row->get('plg_name')), $mark_run($new, $state));
        $out['outcome'] = 'left_on';
        $out['lines'][] = $line;
        return $out;
    }

    /** Every plugin that is on and requires $name, directly or through another, those that require others first. */
    private function activeDependentsDeepestFirst(string $name, array &$seen = array()): array {
        $out = array();
        $seen[$name] = true;
        foreach ($this->getDependents($name, true) as $dependent) {
            if (isset($seen[$dependent])) {
                continue;
            }
            foreach ($this->activeDependentsDeepestFirst($dependent, $seen) as $deeper) {
                $out[] = $deeper;
            }
            $out[] = $dependent;
        }
        return array_values(array_unique($out));
    }

    /** Switch a plugin on with the compatibility check left out: putting back what a failed upgrade switched off. */
    private function activateUnchecked(string $name): void {
        $this->unchecked_activation[$name] = true;
        try {
            $this->activate($name);
        } finally {
            unset($this->unchecked_activation[$name]);
        }
    }

    /**
     * After a plugin's files were installed or replaced outside an upgrade:
     * its own side (what it names against the plugins it is built on) and the
     * other side (each plugin that is on and built on it). An install is never
     * refused for this and never fails for it.
     */
    private function compatibilityAfterInstall(string $name): void {
        try {
            if (SandboxPlugins::isSandboxed($name)) {
                return;
            }
            PluginCompatibilityState::forget($name);
            $row = Plugin::get_by_plugin_name($name);
            if ($row && !$row->is_uninstalled()) {
                $state = PluginCompatibilityState::read($row);
                $items = PluginCompatibilityState::itemsFor($name, $this->liveManifest($name), (array)($state['items'] ?? array()));
                if (!empty($items)) {
                    foreach ($this->switchOffByCheck($name, $items)['lines'] as $line) {
                        error_log("Plugin install ('$name'): compatibility check: $line");
                    }
                } elseif (!empty($state['items']) && empty($state['off_by_check']) && empty($state['left_on'])) {
                    // Its new files name nothing that is missing.
                    unset($state['items']);
                    PluginCompatibilityState::write($row, $state);
                }
            }
            foreach (new MultiPlugin() as $other_row) {
                $other = (string)$other_row->get('plg_name');
                if ($other === $name || !$other_row->is_active() || SandboxPlugins::isSandboxed($other)) {
                    continue;
                }
                if (!in_array($name, PluginCompatibilityState::targetsOf($this->liveManifest($other)), true)) {
                    continue;
                }
                $found = PluginCompatibility::conflicts(
                    PluginCompatibility::uses(PathHelper::getAbsolutePath('plugins/' . $other)),
                    null, PluginCompatibilityState::surfaceOf($name), PluginCompatibilityState::othersFor($name)
                );
                if (!empty($found)) {
                    foreach ($this->switchOffByCheck($other, $found)['lines'] as $line) {
                        error_log("Plugin install ('$name'): compatibility check: $line");
                    }
                }
            }
        } catch (Throwable $e) {
            error_log("Plugin install ('$name'): the compatibility check did not finish: " . $e->getMessage());
        }
    }

    /**
     * At the end of a sync: a plugin the check switched off comes back on once
     * nothing it lost is still missing, and a plugin left on has its items
     * cleared once it fits (or is switched off after all, once the theme no
     * longer needs it).
     *
     * A plugin is tried only when every plugin it requires is on, and the
     * rows are gone round again while a round switched something on, so a
     * chain comes back in one sync whatever order the rows are in. One try:
     * a switch-on that fails for any reason leaves the plugin off as an
     * ordinary plugin that is off, with a note saying why. A row an upgrade
     * marked for the release still running is left alone: that upgrade has
     * not landed, and its target is still the old one.
     *
     * @return array lines for the sync's result
     */
    public function compatibilityComeBack(): array {
        $lines = array();
        PluginCompatibilityState::reset();
        $release = PluginCompatibilityState::runningRelease();
        $pending = array();
        foreach (new MultiPlugin() as $row) {
            $state = PluginCompatibilityState::read($row);
            if (!$state || $row->is_uninstalled() || (empty($state['off_by_check']) && empty($state['left_on']))) {
                continue;
            }
            if (isset($state['from_release']) && $release !== '' && $state['from_release'] === $release) {
                continue;
            }
            $pending[] = (string)$row->get('plg_name');
        }
        $today = gmdate('j M Y');
        do {
            $progress = false;
            foreach ($pending as $index => $name) {
                $row = Plugin::get_by_plugin_name($name);
                $state = PluginCompatibilityState::read($row);
                $open = PluginCompatibility::withoutOverridden(
                    PluginCompatibilityState::itemsFor($name, $this->liveManifest($name), (array)($state['items'] ?? array())),
                    (array)($state['overridden'] ?? array())
                );

                if (!empty($state['left_on'])) {
                    unset($pending[$index]);
                    if ($row->is_active() && !empty($open)) {
                        // Still missing: switched off now if the theme no
                        // longer holds its group, left on again if it does.
                        $again = $this->switchOffByCheck($name, $open);
                        if ($again['outcome'] === 'off') {
                            $lines = array_merge($lines, $again['lines']);
                        }
                        continue;
                    }
                    $clear = PluginCompatibilityState::withoutCheckMarks($state);
                    unset($clear['items']);
                    PluginCompatibilityState::write($row, $clear);
                    $lines[] = "$name fits the plugins it is built on again";
                    continue;
                }
                if ($row->is_active()) {
                    // Switched on by something that did not clear the mark.
                    unset($pending[$index]);
                    PluginCompatibilityState::write($row, PluginCompatibilityState::withoutCheckMarks($state));
                    continue;
                }

                // Every plugin it requires must be on. One that the check
                // holds off may come back in this sync: wait for it. One that
                // is off for any other reason is not coming back by itself.
                $give_up = '';
                $wait = false;
                foreach (array_keys(PluginRelations::required((array)$this->liveManifest($name))) as $needed) {
                    $needed_row = Plugin::get_by_plugin_name($needed);
                    if ($needed_row && !$needed_row->is_uninstalled() && $needed_row->is_active()) {
                        continue;
                    }
                    if ($needed_row && !$needed_row->is_uninstalled() && !empty(PluginCompatibilityState::read($needed_row)['off_by_check'])) {
                        $wait = true;
                    } else {
                        $give_up = "$needed, which it requires, is not coming back on by itself";
                    }
                }
                if ($give_up === '' && $wait) {
                    continue; // its turn comes when that one is back
                }
                if ($give_up === '' && !empty($open)) {
                    unset($pending[$index]);
                    $state['items'] = $open;
                    PluginCompatibilityState::write($row, $state);
                    continue;
                }
                unset($pending[$index]);
                if ($give_up === '') {
                    try {
                        $this->activate($name);
                    } catch (Throwable $e) {
                        $give_up = $e->getMessage();
                    }
                }
                $row = Plugin::get_by_plugin_name($name);
                if ($row->is_active()) {
                    // On, whatever a step after the switch-on threw.
                    if ($give_up !== '') {
                        error_log("PluginManager sync: '$name' came back on, and a step after its switch-on failed: $give_up");
                    }
                    $back = PluginCompatibilityState::read($row);
                    $back['note'] = "Came back on by itself on $today: nothing it uses is missing now.";
                    $back['note_kind'] = 'back';
                    $back['time'] = gmdate('Y-m-d H:i:s');
                    PluginCompatibilityState::write($row, $back);
                    $lines[] = "$name came back on: nothing it uses is missing now";
                    $progress = true;
                    continue;
                }
                $off = PluginCompatibilityState::withoutCheckMarks(PluginCompatibilityState::read($row));
                $off['note'] = "Could not come back on by itself on $today: $give_up";
                $off['note_kind'] = 'failed';
                $off['time'] = gmdate('Y-m-d H:i:s');
                PluginCompatibilityState::write($row, $off);
                $lines[] = "$name could not come back on and stays off: $give_up";
                $progress = true; // one that waited on it is now given up too
            }
        } while ($progress && $pending);
        return $lines;
    }

    /**
     * Put back what an upgrade's switch-off did when that upgrade did not
     * land: every row marked for the release still running gets its stored
     * state back, and each plugin of them that the check still holds off is
     * switched on again, without the check. Nothing is judged: the files are
     * the ones the plugin ran over before the upgrade began.
     *
     * A row a person has touched since carries no mark and is not one of
     * them. A plugin named in $keep_off (it is in the findings of the run now
     * starting) is left as it is. A plugin is switched on once every plugin
     * it requires is on, so a chain comes back whatever order the rows are in.
     *
     * @param array $keep_off plugin names to leave off
     * @return array lines for the transcript
     */
    public function backOnAfterFailedUpgrade(array $keep_off = array()): array {
        $lines = array();
        $release = PluginCompatibilityState::runningRelease();
        if ($release === '') {
            return $lines;
        }
        $marked = array();
        foreach (new MultiPlugin() as $row) {
            $state = PluginCompatibilityState::read($row);
            if (($state['from_release'] ?? null) === $release) {
                $marked[] = (string)$row->get('plg_name');
            }
        }
        // A plugin that requires one that stays off, directly or through
        // another, stays as it is too: it cannot come on, and its mark is what
        // brings it back when the one it requires does.
        $keep_off = array_values(array_map('strval', $keep_off));
        do {
            $grew = false;
            foreach ($marked as $name) {
                if (in_array($name, $keep_off, true)) {
                    continue;
                }
                foreach (array_keys(PluginRelations::required((array)$this->liveManifest($name))) as $needed) {
                    if (in_array((string)$needed, $keep_off, true)) {
                        $keep_off[] = $name;
                        $grew = true;
                        break;
                    }
                }
            }
        } while ($grew);
        $pending = array_values(array_diff($marked, $keep_off));
        $put_back = function (string $name, bool $last_round) use (&$lines) {
            $row = Plugin::get_by_plugin_name($name);
            $state = PluginCompatibilityState::read($row);
            $before = (array)($state['before_run'] ?? array());
            unset($before['none']);
            // Off by this run, not by an earlier one whose state is put back.
            if (!empty($state['off_by_check']) && empty($before['off_by_check']) && !$row->is_active()) {
                if (!$last_round) {
                    foreach (array_keys(PluginRelations::required((array)$this->liveManifest($name))) as $needed) {
                        $needed_row = Plugin::get_by_plugin_name($needed);
                        if (!$needed_row || !$needed_row->is_active()) {
                            return false; // after the plugin it requires
                        }
                    }
                }
                $error = '';
                try {
                    $this->activateUnchecked($name);
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
                $row = Plugin::get_by_plugin_name($name);
                if ($row->is_active()) {
                    $lines[] = "$name was switched back on: the upgrade it was switched off for did not land";
                    if ($error !== '') {
                        error_log("Compatibility check: '$name' was switched back on, and a step after its switch-on failed: $error");
                    }
                } else {
                    $lines[] = "$name could not be switched back on: $error";
                    $before['note'] = 'Switched off for an upgrade that did not land, and could not be switched back on: ' . $error;
                    $before['note_kind'] = 'failed';
                }
            }
            PluginCompatibilityState::write($row, $before);
            return true;
        };
        do {
            $progress = false;
            foreach ($pending as $index => $name) {
                if ($put_back($name, false)) {
                    unset($pending[$index]);
                    $progress = true;
                }
            }
        } while ($progress && $pending);
        foreach ($pending as $name) {
            $put_back($name, true); // what it requires never came on: try, and say why not
        }
        return $lines;
    }

    /**
     * What an upgrade's reading found, acted on before the swap: the body of
     * utils/plugin_compatibility.php --off. It begins by putting back what an
     * earlier run that was killed left switched off (every plugin but those
     * in these findings: one of them is not switched on and straight off
     * again), then hands each plugin named to switchOffByCheck().
     *
     * $payload is what the incoming release's upgrade hands over, a fixed
     * format: array('format' => 1, 'release' => the release being applied,
     * 'findings' => plugin name => list of items). A format this release does
     * not know switches nothing off and is said. A run that applies the
     * release already running marks no row: were it to fail there would be
     * nothing to put back to.
     *
     * @param mixed         $payload
     * @param callable|null $say  called with each line as it happens
     * @param callable|null $done called with (plugin, outcome) as each finding is handled
     */
    public function applyUpgradeFindings($payload, ?callable $say = null, ?callable $done = null): void {
        $say = $say ?? function ($line) {};
        $done = $done ?? function ($name, $outcome) {};
        $findings = array();
        if (!is_array($payload) || ($payload['format'] ?? null) !== 1) {
            $say('The findings of the compatibility check came in a format this release does not know, so no plugin was switched off for them.');
        } else {
            foreach ((array)($payload['findings'] ?? array()) as $name => $items) {
                if (!is_string($name) || !preg_match('/^[a-z0-9_\-]+$/', $name) || !is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $clean = array();
                    foreach (array('target', 'kind', 'name', 'where') as $key) {
                        $clean[$key] = mb_substr((string)($item[$key] ?? ''), 0, 300);
                    }
                    if ($clean['target'] !== '' && $clean['kind'] !== '' && $clean['name'] !== '') {
                        $findings[$name][] = $clean;
                    }
                }
            }
        }
        $running = PluginCompatibilityState::runningRelease();
        $incoming = is_array($payload) ? trim((string)($payload['release'] ?? '')) : '';
        $from_release = ($running !== '' && $incoming !== $running) ? $running : null;

        foreach ($this->backOnAfterFailedUpgrade(array_keys($findings)) as $line) {
            $say($line);
        }
        foreach ($findings as $name => $items) {
            try {
                $result = $this->switchOffByCheck($name, $items, $from_release);
                foreach ($result['lines'] as $line) {
                    $say($line);
                }
                $done($name, (string)$result['outcome']);
            } catch (Throwable $e) {
                $say("$name no longer fits and could not be switched off: " . $e->getMessage());
            }
        }
    }

    /**
     * An admin's "Keep it off": the plugin the check switched off stays off
     * until a person switches it on. What it lost stays on its row.
     */
    public function keepOffByChoice($name): void {
        $row = Plugin::get_by_plugin_name($name);
        if ($row) {
            PluginCompatibilityState::write($row, PluginCompatibilityState::withoutCheckMarks(PluginCompatibilityState::read($row)));
        }
    }

    /**
     * A superadmin's "Switch on anyway" (or, for a plugin that was left on,
     * "Keep it on anyway"): everything the plugin lost is recorded as
     * overridden, and it is switched on where it is off. Those items never
     * switch it off again and never refuse it.
     */
    public function activateOverridingCheck($name): void {
        $row = Plugin::get_by_plugin_name($name);
        if (!$row) {
            throw new Exception("Plugin '$name' not found in database.");
        }
        $state = PluginCompatibilityState::read($row);
        $items = PluginCompatibilityState::itemsFor((string)$name, $this->liveManifest($name), (array)($state['items'] ?? array()));
        $state = PluginCompatibilityState::withoutCheckMarks($state);
        $state['overridden'] = PluginCompatibilityState::mergeItems((array)($state['overridden'] ?? array()), $items);
        unset($state['items'], $state['note'], $state['note_kind']);
        PluginCompatibilityState::write($row, $state);
        if (!$row->is_active()) {
            $this->activate($name);
        }
    }

    /** An admin dismissed the one line the check left on a plugin's row. */
    public function dismissCompatibilityNote($name): void {
        $row = Plugin::get_by_plugin_name($name);
        if ($row) {
            $state = PluginCompatibilityState::read($row);
            unset($state['note'], $state['note_kind']);
            PluginCompatibilityState::write($row, $state);
        }
    }

    // ========== Declarative Admin Menus ==========

    /**
     * Seed a plugin's declared default settings into stg_settings.
     *
     * Reads the 'settings' array from plugin.json, validates it, then inserts
     * any rows that don't already exist (seed-only — existing values are
     * preserved).
     *
     * @param string $plugin_name Plugin directory name
     * @throws Exception if validation fails
     */
    public function syncSettings($plugin_name) {
        if (SandboxPlugins::isSandboxed((string)$plugin_name)) {
            SandboxPluginManager::syncSettings((string)$plugin_name);
            return;
        }
        try {
            $helper = PluginHelper::getInstance($plugin_name);
        } catch (Exception $e) {
            error_log("syncSettings: could not read plugin.json for '$plugin_name': " . $e->getMessage());
            return;
        }

        $declared = $helper->getDeclaredSettings();
        if (empty($declared)) return;

        $this->validateDeclaredSettings($plugin_name, $declared);
        Setting::seed_declared($declared);
    }

    /**
     * Validate a plugin's declared settings against the two design rules:
     *   1. Every declared 'name' must start with the plugin's directory name.
     *   2. No declared 'name' may collide with a core setting in settings.json.
     *
     * Also rejects non-string defaults (e.g. JSON booleans or numbers) — values
     * in stg_settings are always strings, so the manifest must match.
     *
     * @param string $plugin_name
     * @param array $declared
     * @throws Exception on any rule violation
     */
    protected function validateDeclaredSettings($plugin_name, array $declared) {
        $prefix = $plugin_name . '_';

        // Load core setting names as a lookup map for collision checks.
        $core_names = [];
        $core_path = PathHelper::getIncludePath('settings.json');
        if (file_exists($core_path)) {
            $core_data = json_decode(file_get_contents($core_path), true);
            foreach ($core_data['settings'] ?? [] as $entry) {
                if (!empty($entry['name'])) $core_names[$entry['name']] = true;
            }
        }

        foreach ($declared as $i => $entry) {
            if (!is_array($entry) || empty($entry['name'])) {
                throw new Exception("Plugin '$plugin_name' settings entry #$i is missing a 'name'.");
            }
            $name = $entry['name'];

            // Settings carried over from core by a plugin extraction keep their
            // original (unprefixed) names on purpose — menu settingActivate keys,
            // existing stg_settings rows, and code all reference the old name. Such
            // an entry opts out of the prefix rule with "legacy_core": true. It is
            // still subject to the settings.json collision + string-default rules
            // (the name must have been REMOVED from settings.json when it moved).
            $legacy_core = !empty($entry['legacy_core']);

            if (!$legacy_core && strpos($name, $prefix) !== 0) {
                throw new Exception("Plugin '$plugin_name' declares setting '$name' — must start with the plugin's directory name ('$prefix') or be marked \"legacy_core\": true.");
            }

            if (isset($core_names[$name])) {
                throw new Exception("Plugin '$plugin_name' declares setting '$name' — collides with a core setting in settings.json.");
            }

            if (array_key_exists('default', $entry) && !is_string($entry['default'])) {
                throw new Exception("Plugin '$plugin_name' setting '$name' has non-string default — use \"0\"/\"1\" for booleans and \"42\" for numbers.");
            }
        }

        // The field spec itself — type, options, validation, secret, managed.
        // Checked here so a malformed declaration is reported when the plugin
        // syncs, rather than when a page tries to render it.
        require_once(PathHelper::getIncludePath('includes/SettingsDeclarations.php'));
        SettingsDeclarations::reset();
        FileSourceDeclarations::reset();
        $schema_errors = array();
        foreach (SettingsDeclarations::schemaErrors() as $error) {
            if (strpos($error, $plugin_name . ':') === 0) $schema_errors[] = $error;
        }
        if (!empty($schema_errors)) {
            throw new Exception("Plugin '$plugin_name' has malformed setting declarations:\n  "
                . implode("\n  ", $schema_errors));
        }
    }

    /**
     * Sync menus (admin sidebar + user dropdown + member settings rail) from a
     * declared source — either a plugin's plugin.json or the core
     * admin_menus.json.
     *
     * Handles creation, update, and removal. Pass
     * ['admin' => [], 'profile' => [], 'settings' => []] to remove all menus
     * owned by the source (plugin deactivate/uninstall).
     *
     * @param string $source_name Plugin directory name, or 'core' for core menus.
     * @param array|null $declared When null, reads from plugin.json (plugins only;
     *                             throws for source_name='core'). When an array,
     *                             must use shape ['admin' => [...], 'profile' => [...],
     *                             'settings' => [...]]. Missing keys are treated
     *                             as empty arrays.
     * @param array $options ['overwrite' => bool, 'prune' => bool]. Defaults:
     *                       overwrite=true, prune=true (preserves plugin behavior).
     *                       Core caller passes overwrite=false, prune=false to
     *                       preserve admin customizations to existing rows.
     */
    public function syncMenus(string $source_name, ?array $declared = null, array $options = []): void {
        require_once(PathHelper::getIncludePath('data/admin_menus_class.php'));

        $overwrite = $options['overwrite'] ?? true;
        $prune     = $options['prune']     ?? true;

        // Read declared menus from plugin.json if not explicitly provided.
        // Core has no plugin.json — caller must always pass $declared.
        if ($declared === null) {
            if ($source_name === 'core') {
                throw new InvalidArgumentException(
                    "syncMenus('core'): \$declared is required for source_name='core' (no plugin.json to read from)."
                );
            }
            if (SandboxPlugins::isSandboxed($source_name)) {
                // A sandboxed plugin's menus come from its manifest.json.
                $declared = SandboxPluginManager::menus($source_name);
            } else {
                try {
                    $helper = PluginHelper::getInstance($source_name);
                    $declared = [
                        'admin'    => $helper->getAdminMenuItems(),
                        'profile'  => $helper->getProfileMenuItems(),
                        'settings' => $helper->getSettingsMenuItems(),
                    ];
                } catch (Exception $e) {
                    error_log("syncMenus: could not read plugin.json for '$source_name': " . $e->getMessage());
                    $declared = ['admin' => [], 'profile' => [], 'settings' => []];
                }
            }
        }

        $admin_items    = $declared['admin']    ?? [];
        $profile_items  = $declared['profile']  ?? [];
        $settings_items = $declared['settings'] ?? [];

        // === Strict per-entry validation up front (before any DB work). ===
        // Required fields per entry: slug, title, order. Who sees an entry is
        // whoever may open the page it links to (MultiAdminMenu::visible_entries()),
        // so an entry carries no permission; one that still does is ignored.
        $validate = function (array $entry, string $kind, string $idx_path) use ($source_name) {
            foreach (['slug', 'title', 'order'] as $field) {
                if (!array_key_exists($field, $entry)) {
                    throw new InvalidArgumentException(
                        "syncMenus('$source_name'): {$kind}[$idx_path] missing required field '$field'"
                    );
                }
            }
            if (!is_string($entry['slug']) || $entry['slug'] === '') {
                throw new InvalidArgumentException(
                    "syncMenus('$source_name'): {$kind}[$idx_path] field 'slug' must be a non-empty string"
                );
            }
            if (!is_string($entry['title']) || $entry['title'] === '') {
                throw new InvalidArgumentException(
                    "syncMenus('$source_name'): {$kind}[$idx_path] (slug='{$entry['slug']}') field 'title' must be a non-empty string"
                );
            }
            if (!is_int($entry['order'])) {
                throw new InvalidArgumentException(
                    "syncMenus('$source_name'): {$kind}[$idx_path] (slug='{$entry['slug']}') field 'order' must be an integer"
                );
            }
        };

        // Reserved-slug gate: only 'core' may declare core-* slugs.
        $reserved_check = function (array $entry, string $kind, string $idx_path) use ($source_name) {
            if ($source_name !== 'core' && strpos($entry['slug'], 'core-') === 0) {
                throw new InvalidArgumentException(
                    "syncMenus('$source_name'): {$kind}[$idx_path] (slug='{$entry['slug']}') reserved slug 'core-*' is for core only"
                );
            }
        };

        foreach ($admin_items as $idx => $item) {
            $validate($item, 'adminMenu', (string)$idx);
            $reserved_check($item, 'adminMenu', (string)$idx);
            if (!empty($item['items']) && is_array($item['items'])) {
                foreach ($item['items'] as $cidx => $child) {
                    $validate($child, 'adminMenu', "$idx.items.$cidx");
                    $reserved_check($child, 'adminMenu', "$idx.items.$cidx");
                }
            }
        }
        foreach ($profile_items as $idx => $item) {
            $validate($item, 'profileMenu', (string)$idx);
            $reserved_check($item, 'profileMenu', (string)$idx);
        }
        foreach ($settings_items as $idx => $item) {
            $validate($item, 'settingsMenu', (string)$idx);
            $reserved_check($item, 'settingsMenu', (string)$idx);
        }

        // === Build flat entry list ===
        $admin_parents  = [];
        $admin_children = [];
        foreach ($admin_items as $item) {
            $entry = [
                'slug' => $item['slug'],
                'title' => $item['title'],
                'url' => $item['url'] ?? '',
                'order' => $item['order'],
                'icon' => $item['icon'] ?? null,
                'settingActivate' => $item['settingActivate'] ?? null,
                'disabled' => $item['disabled'] ?? false,
                'parent_slug' => $item['parent'] ?? null,
                'location' => 'admin_sidebar',
                'visibility' => 'in',
            ];

            if (!empty($item['items']) && is_array($item['items'])) {
                $admin_parents[] = $entry;
                foreach ($item['items'] as $child) {
                    $admin_children[] = [
                        'slug' => $child['slug'],
                        'title' => $child['title'],
                        'url' => $child['url'] ?? '',
                        'order' => $child['order'],
                        'icon' => $child['icon'] ?? null,
                        'settingActivate' => $child['settingActivate'] ?? null,
                        'disabled' => $child['disabled'] ?? false,
                        'parent_slug' => $item['slug'],
                        'location' => 'admin_sidebar',
                        'visibility' => 'in',
                    ];
                }
            } elseif (!empty($item['parent'])) {
                $admin_children[] = $entry;
            } else {
                $admin_parents[] = $entry;
            }
        }

        $flat_map = function (array $item, string $location): array {
            return [
                'slug' => $item['slug'],
                'title' => $item['title'],
                'url' => $item['url'] ?? '',
                'order' => $item['order'],
                'icon' => $item['icon'] ?? null,
                'settingActivate' => $item['settingActivate'] ?? null,
                'disabled' => $item['disabled'] ?? false,
                // A parented profile entry (e.g. AI Memory under AI) belongs to
                // its section, not the top-level member nav.
                'parent_slug' => $item['parent'] ?? null,
                'location' => $location,
                'visibility' => $item['visibility'] ?? 'in',
                // App platform: names the native screen apps render for this
                // entry (web page stays the fallback for older builds).
                'nativeScreen' => $item['nativeScreen'] ?? null,
            ];
        };

        $profile_entries = [];
        foreach ($profile_items as $item) {
            $profile_entries[] = $flat_map($item, 'user_dropdown');
        }
        // Member settings rail (the /profile/settings hub's left nav).
        foreach ($settings_items as $item) {
            $profile_entries[] = $flat_map($item, 'member_settings');
        }
        // Parents before children so a freshly-inserted parent's id is
        // available when its child's parent slug is resolved.
        usort($profile_entries, function ($a, $b) {
            return (int)!empty($a['parent_slug']) <=> (int)!empty($b['parent_slug']);
        });

        $flat_entries = array_merge($admin_parents, $admin_children, $profile_entries);
        $declared_slugs = array_column($flat_entries, 'slug');

        $dblink = DbConnector::get_instance()->get_db_link();

        // Previous slugs only meaningful for plugins (core has no plg_plugins row).
        $previous_slugs = ($source_name === 'core') ? [] : $this->getMenuSlugsFromMetadata($source_name);

        // === Upsert ===
        foreach ($flat_entries as $entry) {
            $parent_menu_id = null;

            // Resolve parent slug to ID (admin items only). Throw on missing parent.
            if (!empty($entry['parent_slug'])) {
                $q = $dblink->prepare("SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = ?");
                $q->execute([$entry['parent_slug']]);
                $parent_menu_id = $q->fetchColumn();

                if ($parent_menu_id === false) {
                    throw new InvalidArgumentException(
                        "syncMenus('$source_name'): entry (slug='{$entry['slug']}') references parent slug '{$entry['parent_slug']}' which does not exist"
                    );
                }
            }

            // Check if row already exists
            $q = $dblink->prepare("SELECT amu_admin_menu_id FROM amu_admin_menus WHERE amu_slug = ?");
            $q->execute([$entry['slug']]);
            $existing_id = $q->fetchColumn();

            // A plugin's {area:LABEL} link is stored naming the plugin,
            // {area:PLUGIN.LABEL}, and resolved when shown (PluginAreas::resolveLink()).
            $url = $source_name === 'core' ? ($entry['url'] ?? '') : PluginAreas::expandToken($source_name, (string)($entry['url'] ?? ''));
            $icon = $entry['icon'];
            $setting_activate = $entry['settingActivate'];
            $disabled = (!empty($entry['disabled'])) ? 1 : 0;
            $native_screen = $entry['nativeScreen'] ?? null;

            if ($existing_id !== false) {
                if (!$overwrite) continue;
                $q = $dblink->prepare(
                    "UPDATE amu_admin_menus SET
                        amu_menudisplay = ?,
                        amu_defaultpage = ?,
                        amu_parent_menu_id = ?,
                        amu_order = ?,
                        amu_icon = ?,
                        amu_native_screen = ?,
                        amu_setting_activate = ?,
                        amu_disable = ?,
                        amu_location = ?,
                        amu_visibility = ?
                    WHERE amu_admin_menu_id = ?"
                );
                $q->execute([
                    $entry['title'],
                    $url,
                    $parent_menu_id,
                    $entry['order'],
                    $icon,
                    $native_screen,
                    $setting_activate,
                    $disabled,
                    $entry['location'],
                    $entry['visibility'],
                    $existing_id
                ]);
            } else {
                $q = $dblink->prepare(
                    "INSERT INTO amu_admin_menus
                        (amu_menudisplay, amu_slug, amu_defaultpage, amu_parent_menu_id, amu_order, amu_icon, amu_native_screen, amu_setting_activate, amu_disable, amu_location, amu_visibility)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $q->execute([
                    $entry['title'],
                    $entry['slug'],
                    $url,
                    $parent_menu_id,
                    $entry['order'],
                    $icon,
                    $native_screen,
                    $setting_activate,
                    $disabled,
                    $entry['location'],
                    $entry['visibility']
                ]);
            }
        }

        // === Prune (gated) ===
        if ($prune) {
            $slugs_to_remove = array_diff($previous_slugs, $declared_slugs);
            if (!empty($slugs_to_remove)) {
                $placeholders = implode(',', array_fill(0, count($slugs_to_remove), '?'));
                $q = $dblink->prepare(
                    "DELETE FROM amu_admin_menus WHERE amu_slug IN ({$placeholders})
                     AND amu_parent_menu_id IS NOT NULL"
                );
                $q->execute(array_values($slugs_to_remove));

                $q = $dblink->prepare(
                    "DELETE FROM amu_admin_menus WHERE amu_slug IN ({$placeholders})"
                );
                $q->execute(array_values($slugs_to_remove));
            }
        }

        // Plugins track their declared slugs in plg_metadata; core has no row to write.
        if ($source_name !== 'core') {
            $this->saveMenuSlugsToMetadata($source_name, $declared_slugs);
        }
    }

    /**
     * Take every plugin that is not active out of the menus. Its pages do not
     * load, so an entry left behind is a link to a 404. A deactivation removes
     * the slugs the plugin's last sync recorded; a node whose record was lost
     * (before keepStoredMetadata) kept the entries, so this also removes the
     * slugs the plugin's manifest declares. Not active includes a plugin on disk
     * with no row at all: a site that never registered it still holds the
     * entries core declared before the plugin took them over. A slug core or an
     * active plugin declares is never touched.
     *
     * @param iterable $active_plugins the active Plugin rows
     * @return string[] one line per plugin whose entries were removed
     */
    private function pruneInactivePluginMenus($active_plugins): array {
        $core = json_decode((string)@file_get_contents(PathHelper::getIncludePath('admin_menus.json')), true);
        if (!is_array($core)) {
            // Without core's list nothing can be proven safe to remove.
            return array();
        }
        $keep = $this->menuSlugsOf(array(
            'admin'    => $core['adminMenu'] ?? array(),
            'profile'  => $core['profileMenu'] ?? array(),
            'settings' => $core['settingsMenu'] ?? array(),
        ));
        foreach ($active_plugins as $plugin) {
            $keep = array_merge($keep, $this->menuSlugsOf($this->declaredMenus($plugin->get('plg_name'))));
        }
        $keep = array_flip($keep);

        $messages = array();
        $dblink = DbConnector::get_instance()->get_db_link();
        // Not active is anything but 1: a row registered and never switched on holds NULL.
        $inactive = $dblink->query("SELECT plg_name FROM plg_plugins WHERE plg_active IS DISTINCT FROM 1")->fetchAll(PDO::FETCH_COLUMN);
        // A plugin on disk with no row is not active either.
        $active_names = array();
        foreach ($active_plugins as $plugin) {
            $active_names[$plugin->get('plg_name')] = true;
        }
        foreach (array_keys(PluginHelper::getAvailablePlugins()) as $name) {
            if (!isset($active_names[$name]) && !in_array($name, $inactive, true)) {
                $inactive[] = $name;
            }
        }
        foreach ($inactive as $name) {
            $recorded = $this->getMenuSlugsFromMetadata($name);
            $slugs = array_values(array_filter(
                array_unique(array_merge($recorded, $this->menuSlugsOf($this->declaredMenus($name)))),
                function ($slug) use ($keep) { return !isset($keep[$slug]); }
            ));
            if (!empty($slugs)) {
                $placeholders = implode(',', array_fill(0, count($slugs), '?'));
                // Children first, so no row is left pointing at a removed parent.
                $q = $dblink->prepare("DELETE FROM amu_admin_menus WHERE amu_slug IN ({$placeholders}) AND amu_parent_menu_id IS NOT NULL");
                $q->execute($slugs);
                $removed = $q->rowCount();
                $q = $dblink->prepare("DELETE FROM amu_admin_menus WHERE amu_slug IN ({$placeholders})");
                $q->execute($slugs);
                $removed += $q->rowCount();
                if ($removed > 0) {
                    $messages[] = "{$name}: removed {$removed} menu entr" . ($removed === 1 ? 'y' : 'ies') . " of a plugin that is not active";
                }
            }
            if (!empty($recorded)) {
                $this->saveMenuSlugsToMetadata($name, array());
            }
        }
        return $messages;
    }

    /** A plugin's menus as its manifest declares them; none when it cannot be read. */
    private function declaredMenus(string $name): array {
        if (SandboxPlugins::isSandboxed($name)) {
            return SandboxPluginManager::menus($name);
        }
        try {
            $helper = PluginHelper::getInstance($name);
            return array(
                'admin'    => $helper->getAdminMenuItems(),
                'profile'  => $helper->getProfileMenuItems(),
                'settings' => $helper->getSettingsMenuItems(),
            );
        } catch (Exception $e) {
            return array();
        }
    }

    /** Every slug in a declared menu set, an admin section's items included. */
    private function menuSlugsOf(array $declared): array {
        $slugs = array();
        foreach (array('admin', 'profile', 'settings') as $kind) {
            foreach (($declared[$kind] ?? array()) as $item) {
                if (!empty($item['slug']) && is_string($item['slug'])) {
                    $slugs[] = $item['slug'];
                }
                foreach ((is_array($item['items'] ?? null) ? $item['items'] : array()) as $child) {
                    if (!empty($child['slug']) && is_string($child['slug'])) {
                        $slugs[] = $child['slug'];
                    }
                }
            }
        }
        return $slugs;
    }

    /**
     * Get the previously synced menu slugs from the plugin's plg_metadata.
     *
     * @param string $plugin_name Plugin name
     * @return array List of slug strings
     */
    private function getMenuSlugsFromMetadata($plugin_name) {
        $plugin = Plugin::get_by_plugin_name($plugin_name);
        if (!$plugin) {
            return [];
        }

        $metadata_raw = $plugin->get('plg_metadata');
        if (empty($metadata_raw)) {
            return [];
        }

        $metadata = json_decode($metadata_raw, true);
        if (!is_array($metadata)) {
            return [];
        }

        return $metadata['_menu_slugs'] ?? [];
    }

    /**
     * Save the current declared menu slugs into the plugin's plg_metadata.
     *
     * @param string $plugin_name Plugin name
     * @param array $slugs List of slug strings
     */
    private function saveMenuSlugsToMetadata($plugin_name, $slugs) {
        $plugin = Plugin::get_by_plugin_name($plugin_name);
        if (!$plugin) {
            return;
        }

        $metadata_raw = $plugin->get('plg_metadata');
        $metadata = [];
        if (!empty($metadata_raw)) {
            $decoded = json_decode($metadata_raw, true);
            if (is_array($decoded)) {
                $metadata = $decoded;
            }
        }

        if (empty($slugs)) {
            unset($metadata['_menu_slugs']);
        } else {
            $metadata['_menu_slugs'] = array_values($slugs);
        }

        $plugin->set('plg_metadata', json_encode($metadata));
        $plugin->save();
    }
}
?>