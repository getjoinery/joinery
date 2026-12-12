<?php
// Before any file is asked for by a bare name. PHP looks for require('X.php')
// along include_path first, and its default starts with '.', the directory the
// process was started in: a tool run from a folder someone else writes would
// load that folder's X.php in place of core's. Only entries that are whole
// paths are kept ('.', '', and any relative one all start at that directory);
// a bare name is then looked for beside the file that asks for it. Core's own
// requires name their file by __DIR__ and do not rely on this.
set_include_path(implode(PATH_SEPARATOR, array_values(array_filter(
	explode(PATH_SEPARATOR, (string)get_include_path()),
	function ($dir) { return $dir !== '' && $dir[0] === '/'; }
))));
require_once(__DIR__ . '/ThemeHelper.php');
require_once(__DIR__ . '/PluginHelper.php');
require_once(__DIR__ . '/Globalvars.php');

class PathHelper {
    private static $root_dir = null;
    private static $composer_vendor_override = null;
    
    public static function getRootDir() {
        if (self::$root_dir === null) {
            // Calculate root from this file's location
            self::$root_dir = dirname(__DIR__);
        }
        return self::$root_dir;
    }

    public static function getSiteRoot() {
        // Get the site root directory (one level up from public_html)
        // e.g., /var/www/html/sitename
        return dirname(self::getRootDir());
    }

    public static function getIncludePath($relativePath) {
        return self::getRootDir() . '/' . ltrim($relativePath, '/');
    }

    public static function getBasePath() {
        return self::getRootDir() . '/';
    }

    public static function getAbsolutePath($relativePath) {
        return self::getRootDir() . '/' . ltrim($relativePath, '/');
    }

    /**
     * Get the absolute path to Composer's vendor directory
     *
     * The composerAutoLoad setting is relative to public_html, but vendor/
     * lives at the site root. This method resolves the path correctly
     * regardless of the current working directory.
     *
     * @return string Absolute path to vendor directory (with trailing slash)
     */
    public static function getComposerVendorPath() {
        if (self::$composer_vendor_override !== null) {
            return self::$composer_vendor_override;
        }
        $problem = self::composerSettingProblem();
        if ($problem !== null) {
            // Never the stored path: the site's own vendor tree, the default.
            if (!self::$composer_problem_logged) {
                self::$composer_problem_logged = true;
                error_log('PathHelper: ' . $problem);
            }
            return self::getBasePath() . '../vendor/';
        }
        return self::getBasePath() . (string)Globalvars::get_instance()->get_setting('composerAutoLoad');
    }

    private static $composer_problem_logged = false;

    /**
     * What is wrong with the composerAutoLoad setting, or null when it is
     * ../vendor/ or vendor/. The value is handed to require, and the database
     * can be written without the settings form's check, so the sink holds the
     * same rule (settings.json, unseal_daemon.md C3). A refused value is never
     * loaded; Composer comes from ../vendor/ and ComposerValidator reports it.
     */
    public static function composerSettingProblem(): ?string {
        $setting = (string)Globalvars::get_instance()->get_setting('composerAutoLoad');
        if (preg_match('#^(?:\.\./)?vendor/\z#', $setting) === 1) {
            return null;
        }
        return "composerAutoLoad must be ../vendor/ or vendor/; ignoring '" . $setting . "' and loading Composer from ../vendor/";
    }

    /**
     * Pin the vendor directory for a process that must not read settings.
     * The extraction subprocess (utils/extract_document_text.php) is handed
     * the path by its parent, which has the setting; under the parser jail it
     * has neither the config file nor the database to resolve it itself.
     *
     * @param string $path Absolute vendor directory
     */
    public static function setComposerVendorPath($path) {
        self::$composer_vendor_override = rtrim((string)$path, '/') . '/';
    }

    /**
     * Get the absolute path to Composer's autoload.php
     *
     * @return string Absolute path to autoload.php
     */
    public static function getComposerAutoloadPath() {
        return self::getComposerVendorPath() . 'autoload.php';
    }

    /**
     * Check if file exists at given path
     * 
     * @param string $path Relative path from document root
     * @return bool True if file exists
     */
    public static function fileExists($path) {
        return file_exists(self::getAbsolutePath($path));
    }
    
    /**
     * Remove a file, a link, or a directory and everything in it.
     *
     * A symbolic link is removed as a link: nothing it points to is opened or
     * deleted, whether the link is the path itself or sits anywhere inside it.
     * Failures are not raised; the answer says whether anything is left.
     * The filesystem root is never a path to delete.
     *
     * @param string $path Absolute path
     * @return bool True when nothing is left at the path
     */
    public static function deleteTree($path): bool {
        // Without its trailing slash: PHP reads 'link/' as the directory the
        // link points to. An empty path, and so '/', is refused.
        $path = rtrim((string)$path, '/');
        if ($path === '') {
            return false;
        }
        if (is_link($path) || !is_dir($path)) {
            if (is_link($path) || file_exists($path)) {
                @unlink($path);
            }
            return !is_link($path) && !file_exists($path);
        }
        foreach (@scandir($path) ?: array() as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::deleteTree($path . '/' . $entry);
        }
        @rmdir($path);
        return !file_exists($path);
    }

    /**
     * Get file extension from path
     * 
     * @param string $path File path
     * @return string File extension (without dot)
     */
    public static function getExtension($path) {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }
    
    /** Whether this request has logged its missing theme directory. */
    private static $missing_theme_noted = false;

    /**
     * The active theme's directory is not on disk: a copy onto a host before
     * its restore brings the site's themes, or a theme folder removed by hand.
     * Its pages resolve through plugin and core paths, core's own views and
     * page class, as with no theme at all, rather than every request failing.
     * Logged once per request.
     */
    private static function noteMissingTheme(string $dir): void {
        if (!self::$missing_theme_noted) {
            self::$missing_theme_noted = true;
            error_log("Theme directory {$dir} not found; pages resolve through core's own views.");
        }
    }

    /**
     * Get the active theme directory path (handles both regular and plugin themes)
     * @return string Theme directory relative path (e.g., 'theme/falcon' or 'plugins/controld')
     * @throws Exception if plugin theme is active but plugin not found
     */
    public static function getActiveThemeDirectory() {
        $settings = Globalvars::get_instance();

        // Member-area app chrome (specs/member_area_app_chrome.md): member/app
        // surfaces (/profile, /drive) render with the core page class and kit
        // styling instead of the public theme, so app UIs (calendar, mail,
        // drive) get full-width chrome on every theme. Returning null makes
        // every getThemeFilePath() call resolve past the theme to plugin/core
        // paths. Web requests only — CLI has no request path to scope by.
        // Only an explicit '0' turns the pin off; a missing row is the
        // factory default (on).
        if (isset($_SERVER['REQUEST_URI']) && class_exists('RouteHelper')
                && RouteHelper::isMemberAreaPath()) {
            try {
                if ((string)$settings->get_setting('member_area_app_chrome', false, true) !== '0') {
                    return null;
                }
            } catch (Exception $e) {
                // Settings unavailable (install/update) — fall through to the theme.
            }
        }

        // Try to get theme_template, with fallback handling during database updates
        try {
            $theme_template = $settings->get_setting('theme_template', true, true);
        } catch (Exception $e) {
            // During database updates when settings table might not be available
            return null;
        }

        // Validate theme_template is not empty/blank — no theme means use base paths directly
        if (empty(trim($theme_template))) {
            return null;
        }

        if ($theme_template === 'plugin') {
            // Get the active plugin - this should always be set when plugin theme is active
            try {
                $active_plugin = $settings->get_setting('active_theme_plugin', true, true);
            } catch (Exception $e) {
                // If setting doesn't exist, throw error - plugin theme should not be active without a plugin selected
                throw new Exception("Plugin theme is active but active_theme_plugin setting is missing.");
            }
            
            if (!$active_plugin) {
                throw new Exception("Plugin theme is active but no plugin selected. Please contact administrator.");
            }
            
            self::assertThemeName($active_plugin);
            $plugin_dir = self::getIncludePath("plugins/$active_plugin");
            if (!is_dir($plugin_dir)) {
                self::noteMissingTheme("plugins/$active_plugin");
                return null;
            }
            
            return "plugins/$active_plugin";
        }
        
        // Validate regular theme exists
        self::assertThemeName($theme_template);
        $theme_dir = self::getIncludePath("theme/$theme_template");
        if (!is_dir($theme_dir)) {
            self::noteMissingTheme("theme/$theme_template");
            return null;
        }
        
        return "theme/$theme_template";
    }
    
    /**
     * A theme or plugin is named by its folder and nothing else. The name
     * comes from a setting (theme_template, active_theme_plugin) and is
     * prefixed onto every file the theme chain requires, so a name carrying
     * a slash or a dot-dot would make a setting into a require path
     * (specs/security_inventory.md S2). The 'theme/x' and 'plugins/x' forms
     * getActiveThemeDirectory() returns are the only prefixes allowed.
     */
    public static function assertThemeName($name) {
        if (!self::isThemeName($name)) {
            throw new Exception("Theme name must be a plain folder name (letters, digits, _ and -). Given: '" . (is_string($name) ? $name : gettype($name)) . "'");
        }
    }

    public static function isThemeName($name) {
        return is_string($name) && preg_match('/^(?:(?:theme|plugins)\/)?[A-Za-z0-9_-]+\z/', $name) === 1;
    }

    /**
     * Get the full system path to a theme file with complete override chain support
     *
     * Resolution order:
     * 1. Theme override: /theme/{theme}/{path}, or for a file the plugin has,
     *    /theme/{theme}/plugins/{plugin}/{path}
     * 2. Plugin context: /plugins/{plugin}/{path}
     * 3. Base fallback: /{path}
     *
     * @param string $filename Filename only with .php extension (e.g., 'profile.php', 'PublicPage.php')
     * @param string $subdirectory Subdirectory path without leading/trailing slashes (e.g., 'includes', 'assets/css')
     * @param string $path_format 'system' for absolute paths, 'web' for URL paths
     * @param string|null $theme_name Theme to use (null = current theme)
     * @param string|null $plugin_name Plugin name (null = auto-detect from RouteHelper)
     * @param bool $debug Enable debug output
     * @param bool $throw_on_fail If true, throws exception when file not found; if false, returns false
     * @return string|false Path to file, or false if not found and $throw_on_fail is false
     * @throws Exception If file not found and $throw_on_fail is true
     */
    public static function getThemeFilePath($filename, $subdirectory='', $path_format='system', $theme_name=NULL, $plugin_name=NULL, $debug = false, $throw_on_fail = true) {

        // STRICT INPUT VALIDATION - Enforce consistent format across codebase

        // 1. Filename validation
        if (empty($filename)) {
            throw new Exception("Filename cannot be empty");
        }

        // Removed PHP-only restriction to allow CSS, JS, and other asset files

        // A name of the wrong shape names no file. Routing asks with names
        // taken from the URL (throw_on_fail false): a probe like /foo..bar or
        // /a%5Cb is not found rather than a 500. Any other caller gets the
        // refusal, which is a bug in the caller.
        $refusal = null;

        // Filename cannot contain any directory separators
        if (strpos($filename, '/') !== false || strpos($filename, '\\') !== false) {
            $refusal = "Filename cannot contain slashes. Use subdirectory parameter for path. Given: '$filename'";
        }

        // 2. Subdirectory validation
        elseif (!empty($subdirectory) && (substr($subdirectory, 0, 1) === '/' || substr($subdirectory, -1) === '/')) {
            $refusal = "Subdirectory cannot have leading or trailing slashes. Given: '$subdirectory'. Use format: 'includes' or 'assets/css'";
        }
        elseif (!empty($subdirectory) && strpos($subdirectory, '//') !== false) {
            $refusal = "Subdirectory cannot contain double slashes. Given: '$subdirectory'";
        }
        // No backslashes allowed (use forward slashes for nested paths)
        elseif (!empty($subdirectory) && strpos($subdirectory, '\\') !== false) {
            $refusal = "Subdirectory must use forward slashes. Given: '$subdirectory'";
        }

        // 3. Security validation - prevent path traversal
        elseif (strpos($filename, '..') !== false || strpos($subdirectory, '..') !== false) {
            $refusal = "Path traversal attempt detected ('..') in filename or subdirectory";
        }

        if ($refusal !== null) {
            if (!$throw_on_fail) {
                return false;
            }
            throw new Exception($refusal);
        }

        // 4. Build clean path with exactly one slash between components
        if ($subdirectory !== '') {
            $relative_path = $subdirectory . '/' . $filename;
        } else {
            $relative_path = $filename;
        }

        // Get theme name if not specified
        if ($theme_name === NULL) {
            $theme_name = self::getActiveThemeDirectory();
        }

        // Auto-detect plugin name if not specified
        if ($plugin_name === null && class_exists('RouteHelper')) {
            $plugin_name = RouteHelper::getCurrentPlugin();
        }
        // The theme name comes from a setting, so a bad one is refused loudly.
        // The plugin name is a URL segment the router guessed (/sitemap.xml
        // names no plugin), so a name that could not be a folder simply is
        // not a plugin, and the chain falls through to core.
        if ($theme_name) {
            self::assertThemeName($theme_name);
        }
        if ($plugin_name && !self::isThemeName($plugin_name)) {
            $plugin_name = null;
        }


        // Get the base directory - for 'system' we need full path, for 'web' we need URL path
        $base_dir = self::getBasePath(); // Always need full path for file_exists checks

        // A file the plugin has is the plugin's, and a theme's copy of it
        // lives under the theme's plugins/{plugin}/ folder. The theme's flat
        // folders hold copies of core files only, so a theme's homepage
        // views/index.php never stands in for a plugin's views/index.php.
        $theme_relative_path = $relative_path;
        if ($plugin_name && file_exists($base_dir . 'plugins/' . $plugin_name . '/' . $relative_path)) {
            $theme_relative_path = 'plugins/' . $plugin_name . '/' . $relative_path;
        }

        // 1. Try theme override first
        if ($theme_name) {
            // getActiveThemeDirectory() returns "theme/falcon" or "plugins/pluginname"
            // If it starts with "theme/" or "plugins/", use as-is, otherwise prepend "theme/"
            if (strpos($theme_name, 'theme/') === 0 || strpos($theme_name, 'plugins/') === 0) {
                $theme_check_path = $base_dir . $theme_name . '/' . $theme_relative_path;
                $theme_return_path = ($path_format === 'web') ? '/' . $theme_name . '/' . $theme_relative_path : $theme_check_path;
            } else {
                $theme_check_path = $base_dir . 'theme/' . $theme_name . '/' . $theme_relative_path;
                $theme_return_path = ($path_format === 'web') ? '/theme/' . $theme_name . '/' . $theme_relative_path : $theme_check_path;
            }
            if ($debug) {
                error_log("getThemeFilePath: Checking theme path: $theme_check_path");
            }
            if (file_exists($theme_check_path)) {
                if ($debug) {
                    error_log("getThemeFilePath: Found in theme, returning: $theme_return_path");
                }
                return $theme_return_path;
            }
        }

        // 2. Try plugin path if plugin name exists
        if ($plugin_name) {
            $plugin_check_path = $base_dir . 'plugins/' . $plugin_name . '/' . $relative_path;
            $plugin_return_path = ($path_format === 'web') ? '/plugins/' . $plugin_name . '/' . $relative_path : $plugin_check_path;
            if ($debug) {
                error_log("getThemeFilePath: Checking plugin path: $plugin_check_path");
            }
            if (file_exists($plugin_check_path)) {
                if ($debug) {
                    error_log("getThemeFilePath: Found in plugin, returning: $plugin_return_path");
                }
                return $plugin_return_path;
            }
        }

        // 3. Fall back to base directory
        $base_check_path = $base_dir . $relative_path;
        $base_return_path = ($path_format === 'web') ? '/' . $relative_path : $base_check_path;
        if ($debug) {
            error_log("getThemeFilePath: Checking base path: $base_check_path");
        }
        if (file_exists($base_check_path)) {
            if ($debug) {
                error_log("getThemeFilePath: Found in base, returning: $base_return_path");
            }
            return $base_return_path;
        }

        // File not found - return false or throw based on $throw_on_fail
        if (!$throw_on_fail) {
            if ($debug) {
                error_log("getThemeFilePath: File not found (returning false): $relative_path");
            }
            return false;
        }

        // Build error message for exception
        $error_msg = "File not found: $relative_path\n";
        $error_msg .= "Searched locations:\n";
        if ($theme_name) {
            $error_msg .= "  Theme: " . (isset($theme_check_path) ? $theme_check_path : 'none') . "\n";
        }
        if ($plugin_name) {
            $error_msg .= "  Plugin: " . (isset($plugin_check_path) ? $plugin_check_path : 'none') . "\n";
        }
        $error_msg .= "  Base: $base_check_path";

        if ($debug) {
            error_log("getThemeFilePath: " . $error_msg);
        }

        throw new Exception($error_msg);
    }
}

// Platform classes resolve by name from here on. PathHelper is the one file
// every entry point loads first, so this is the single registration point.
require_once(__DIR__ . '/ClassAutoloader.php');
ClassAutoloader::register();

// A script root started that is not one of root's own tools is noted, and
// carries on (RootEntry, specs/root_loads_no_plugin_class.md D8). Asked here
// so no tool can forget to; a web request stops at the first test. A report
// is never why a tool fails: not even when RootEntry itself will not load.
if (PHP_SAPI === 'cli' && function_exists('posix_geteuid') && posix_geteuid() === 0) {
	try {
		RootEntry::check();
	} catch (Throwable $e) {
	}
}

// The rule itself (D1): where it is switched on, such a script becomes the
// web user here, before anything else of the site loads, or stops. Outside
// the try on purpose, the opposite of the report: whatever goes wrong in
// here ends the process, because the other outcome is carrying on as root.
if (PHP_SAPI === 'cli' && RootEntry::ACTS) {
	RootEntry::act();
}
?>