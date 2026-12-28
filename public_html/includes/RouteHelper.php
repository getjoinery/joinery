<?php
/**
 * RouteHelper - Simplified routing and file serving utilities  
 * Handles route matching, parameter extraction, and file serving for serve.php refactoring
 * 
 * DEPENDENCY REQUIREMENTS:
 * - PathHelper is always available (loaded by serve.php as core dependency)
 * - All other dependencies loaded on-demand within methods to minimize overhead
 */

// PathHelper is guaranteed to be loaded by serve.php - no need to require it here

class RouteHelper {

    private static $current_plugin = null;

    /** The area word this request was rewritten from (getAreaRewrite()); null when none. */
    private static $area_rewrite = null;

    /**
     * Whether a path is in the member area — the signed-in app surfaces
     * (/profile, /drive, /notifications, and everything beneath them,
     * including plugin member namespaces like /profile/mailbox). The single
     * source for this boundary: the member nav
     * (PublicPageBase::in_member_area()) and the member-area app chrome pin
     * (PathHelper::getActiveThemeDirectory(), specs/member_area_app_chrome.md)
     * both consult it.
     */
    public static function isMemberAreaPath($path = null) {
        if ($path === null) {
            $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        }
        return (bool)preg_match('#^/(profile|drive|notifications)(/|$)#', $path);
    }

    // ========================================
    // MATCH-ONLY MODE (for route testing)
    // ========================================

    /**
     * When true, processRoutes returns match info instead of executing
     * Used by tests/lib/route.php to test routes
     */
    public static $match_only_mode = false;

    /**
     * Stores the match result when in match_only_mode
     */
    public static $match_only_result = null;

    // ========================================
    // ROUTE DEBUGGING CONFIGURATION
    // ========================================

    /**
     * Enable/disable route debugging
     * Set to true to enable comprehensive route debugging logs
     * Set to false for production (default)
     */
    private static $debug_enabled = false;
    
    /**
     * Debug levels for granular control
     */
    private static $debug_levels = [
        'request_parsing' => true,    // Log incoming request parsing
        'route_matching' => true,     // Log route pattern matching attempts
        'parameter_extraction' => true, // Log parameter extraction details
        'file_operations' => true,    // Log file existence checks and includes
        'plugin_loading' => true,     // Log plugin route loading
        'theme_loading' => true,      // Log theme route loading
        'handler_execution' => true,  // Log route handler execution
        'fallback_logic' => true,     // Log fallback attempts
    ];
    
    /**
     * Enable route debugging
     * Call this method to turn on debugging for the current request
     */
    public static function enableDebug($levels = null) {
        self::$debug_enabled = true;
        if ($levels !== null) {
            self::$debug_levels = array_merge(self::$debug_levels, $levels);
        }
    }
    
    /**
     * Quick enable debug - enables debugging if specific conditions are met
     * Call this to enable debugging based on query parameters or other conditions
     */
    public static function autoEnableDebug() {
        // ?debug_routes=1 or an X-Debug-Routes header asks for it; only a
        // signed-in superadmin gets it. Debugging writes every route decision
        // to the error log and checks the whole route table, which is not
        // something a visitor may switch on.
        $asked = (isset($_GET['debug_routes']) && $_GET['debug_routes'] == '1')
            || isset($_SERVER['HTTP_X_DEBUG_ROUTES']);
        if (!$asked || !Access::permits(10)) {
            return false;
        }
        self::enableDebug();
        return true;
    }
    
    /**
     * Whether a handler that returned true with an empty body meant to answer that way.
     *
     * An empty 200 that says nothing else is the silent failure the empty-output
     * guard exists for (specs/homepage_route_blank_response_fix.md). A redirect,
     * a status the handler set itself (304, 204, 416), a Content-Length it
     * declared (a zero-byte file is 200 with Content-Length: 0) and an answer to
     * HEAD are all answers.
     *
     * @param array $headers headers_list()
     * @param int|false $status http_response_code()
     */
    public static function empty_response_is_deliberate(array $headers, $status, $method) {
        if (strtoupper((string)$method) === 'HEAD') {
            return true;
        }
        if ($status !== false && (int)$status !== 200) {
            return true;
        }
        foreach ($headers as $hdr) {
            if (stripos($hdr, 'Location:') === 0 || stripos($hdr, 'Content-Length:') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Debug logging method with level control
     * @param string $level Debug level (e.g., 'route_matching', 'parameter_extraction')
     * @param string $message Debug message
     * @param mixed $data Optional data to log (will be var_exported)
     */
    private static function debugLog($level, $message, $data = null) {
        if (!self::$debug_enabled || !isset(self::$debug_levels[$level]) || !self::$debug_levels[$level]) {
            return;
        }
        
        $log_message = "[ROUTE_DEBUG:{$level}] {$message}";
        if ($data !== null) {
            $log_message .= " | Data: " . var_export($data, true);
        }
        
        error_log($log_message);
    }
    
    /** How long a browser may keep an asset whose URL carries its version (?v=): a year. */
    const VERSIONED_ASSET_SECONDS = 31536000;

    /**
     * Serve static file with proper HTTP caching headers and MIME type detection
     * 
     * This method handles serving static files (CSS, JS, images, fonts, etc.) with appropriate
     * caching headers for performance. It includes security validation to prevent serving
     * PHP files as static assets. Supports excluding certain file types from long-term caching.
     * 
     * @param string $file_path Path to file to serve
     * @param int $cache_seconds Cache time in seconds (default: 43200 = 12 hours)
     * @param array $exclude_from_cache File extensions to exclude from long caching
     * @param bool $versioned The URL carries the file's version, so the file behind it never changes:
     *                        served for a year and marked immutable (unless its type is excluded)
     * @param bool $uploaded  The file is a public upload, not one of ours: its type comes from its
     *                        stored name alone (uploadedFileHeaders()), never from its content
     * @return bool True if file served, false if rejected or not found
     */
    public static function serveStaticFile($file_path, $cache_seconds = 43200, $exclude_from_cache = [], $versioned = false, $uploaded = false) {
        if (!file_exists($file_path) || is_dir($file_path)) {
            return false;
        }
        
        $file_extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        
        // SECURITY: Only serve actual static assets - never execute PHP files
        if ($file_extension === 'php') {
            error_log("RouteHelper: SECURITY - Rejecting PHP file in static route: {$file_path}");
            return false; // Hard rejection - no execution
        }
        
        $actual_cache_seconds = $cache_seconds;
        $cache_control = null;
        if ($versioned && $cache_seconds > 0) {
            $actual_cache_seconds = self::VERSIONED_ASSET_SECONDS;
            $cache_control = 'public, max-age=' . self::VERSIONED_ASSET_SECONDS . ', immutable';
        }
        
        // Check if this file type should be excluded from long caching
        foreach ($exclude_from_cache as $excluded_ext) {
            if (strpos($excluded_ext, '.') === 0) {
                $excluded_ext = substr($excluded_ext, 1); // Remove leading dot
            }
            if ($file_extension === strtolower($excluded_ext)) {
                $actual_cache_seconds = 300; // 5 minutes for excluded files
                $cache_control = null;
                break;
            }
        }
        
        // Set caching headers
        $ts = gmdate("D, d M Y H:i:s", time() + $actual_cache_seconds) . " GMT";
        header("Expires: $ts");
        header("Pragma: cache");
        header("Cache-Control: " . ($cache_control ?? "max-age=$actual_cache_seconds"));

        // Say when the file last changed, and answer a browser that already
        // holds this exact file with "not modified" and no body. Both come
        // from the file as it is on disk now, so a replaced file is sent
        // whole and a withdrawn one never reaches here.
        clearstatcache(true, $file_path);
        $mtime = (int)@filemtime($file_path);
        $size = @filesize($file_path);
        if ($mtime > 0 && $size !== false) {
            $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
            header('ETag: ' . $etag);
            if (self::browserHoldsFile($etag, $mtime)) {
                header('X-Content-Type-Options: nosniff');
                http_response_code(304);
                return true;
            }
        }

        // A public upload is a stranger's bytes under a name we minted. Its type
        // is read from that name and nothing else, and only pictures, sound,
        // video and PDF are shown in place; see uploadedFileHeaders().
        if ($uploaded) {
            foreach (self::uploadedFileHeaders($file_path) as $line) {
                header($line);
            }
            self::sendFileBody($file_path, $size, $etag ?? null, $mtime);
            return true;
        }

        // Set content type
        $content_type = self::getMimeType($file_path);
        header("Content-type: $content_type");

        // Never let the browser sniff a served asset into a more dangerous type,
        // and never render a script-capable document (SVG/HTML/XML) inline from
        // our origin — that is stored XSS. This function serves first-party
        // theme/plugin assets and the pre-boot fast path for public uploads,
        // where the File model is deliberately not loaded; every gated or
        // signed uploaded-file stream goes through File::serve_from_path(),
        // whose inline allowlist is the authority. Raster images, CSS, JS,
        // fonts and PDFs serve inline here.
        header('X-Content-Type-Options: nosniff');
        $dangerous_inline = array('image/svg+xml', 'text/html', 'text/xml', 'application/xml');
        if (in_array($content_type, $dangerous_inline, true)) {
            header('Content-Disposition: attachment; filename="' . basename($file_path) . '"');
        }

        // Serve file
        self::sendFileBody($file_path, $size, $etag ?? null, $mtime);
        return true;
    }

    /**
     * Send a static file's bytes: the whole file, or the one range a client
     * asked for, so a large download that broke off resumes where it stopped.
     * A range is honoured only while the file is the one the client began
     * with (If-Range names its tag or its time); otherwise it is sent whole.
     */
    private static function sendFileBody($file_path, $size, $etag, $mtime) {
        if ($size === false) {
            readfile($file_path);
            return;
        }
        $size = (int)$size;
        header('Accept-Ranges: bytes');
        // The static path runs before classes load by name.
        if (!class_exists('ByteRange', false)) {
            require_once(__DIR__ . '/ByteRange.php');
        }
        $range = ByteRange::parse($_SERVER['HTTP_RANGE'] ?? null, $size);
        $if_range = trim((string)($_SERVER['HTTP_IF_RANGE'] ?? ''));
        if ($range !== null && $if_range !== '') {
            $same = ($etag !== null && $if_range === $etag)
                || ($mtime > 0 && strtotime($if_range) === $mtime);
            if (!$same) {
                $range = null;
            }
        }
        if ($range === false) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            return;
        }
        if ($range === null) {
            header('Content-Length: ' . $size);
            readfile($file_path);
            return;
        }
        $length = $range['end'] - $range['start'] + 1;
        http_response_code(206);
        header('Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $size);
        header('Content-Length: ' . $length);
        $fh = fopen($file_path, 'rb');
        if ($fh === false) {
            return;
        }
        fseek($fh, $range['start']);
        $left = $length;
        while ($left > 0 && !feof($fh)) {
            $chunk = fread($fh, min(1048576, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($fh);
    }
    
    
    /**
     * Whether the browser says it already holds this file. Its tag for the
     * file decides when it sent one (If-None-Match); otherwise the date it
     * was given (If-Modified-Since). Only a GET or HEAD is ever answered so.
     */
    private static function browserHoldsFile(string $etag, int $mtime): bool {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        $held = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if (is_string($held) && $held !== '') {
            foreach (explode(',', $held) as $tag) {
                $tag = trim($tag);
                if (strncmp($tag, 'W/', 2) === 0) {
                    $tag = substr($tag, 2);
                }
                // Apache adds "-gzip" inside the tag of a response it compressed.
                if ($tag === '*' || $tag === $etag || $tag === substr($etag, 0, -1) . '-gzip"') {
                    return true;
                }
            }
            return false;
        }
        $since = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
        if (is_string($since) && $since !== '') {
            $since_time = strtotime($since);
            return $since_time !== false && $since_time >= $mtime;
        }
        return false;
    }

    /**
     * Where a stored redirect sends this request: its target, carrying the
     * words the visitor's address had after the ?. A word the target sets
     * itself stays as the target has it.
     */
    public static function redirectTarget(string $target, array $query): string {
        unset($query['__route']);
        $fragment = '';
        if (($at = strpos($target, '#')) !== false) {
            $fragment = substr($target, $at);
            $target = substr($target, 0, $at);
        }
        $own = array();
        parse_str((string)parse_url($target, PHP_URL_QUERY), $own);
        $query = array_diff_key($query, $own);
        if ($query) {
            $target .= (strpos($target, '?') === false ? '?' : '&') . http_build_query($query);
        }
        return $target . $fragment;
    }

    /**
     * Check for database-stored URL redirects and perform redirect if found
     * 
     * This method queries the url_urls table for custom URL redirects configured 
     * through the admin interface. Supports both 301 (permanent) and 302 (temporary)
     * redirects. If a matching URL is found but has no redirect configured, it will
     * display a 404 page. Only runs if the urls_active setting is enabled.
     * 
     * @param string $path Current request path
     * @param object $settings Globalvars settings object
     * @return bool True if redirect was performed, false otherwise
     */
    public static function checkUrlRedirects($path, $settings) {
        // Validate path first
        $sanitized_path = self::validatePath($path);
        if ($sanitized_path === false) {
            return false;
        }
        
        // Only check redirects if URLs feature is active
        if (!$settings->get_setting('urls_active')) {
            return false;
        }
        
        // Load URL redirect system - only if needed
        try {
            require_once(PathHelper::getIncludePath('data/urls_class.php'));
        } catch (Exception $e) {
            return false;
        }
        
        // Look for matching URL redirect
        $urls = new MultiUrl(
            array('deleted' => false, 'incoming' => mb_convert_encoding($sanitized_path, 'UTF-8', 'UTF-8')),
            NULL,
            1,  // Limit to 1 result
            0,  // No offset
            'AND'
        );
        $urls->load();
        
        // One stored for an address that a key or a code arrives at is not
        // followed: it would hand them on.
        if ($urls->count() && !Url::brings_a_secret($sanitized_path, $_GET)) {
            $url = $urls->get(0);
            
            // Check if there's a redirect URL configured
            if ($url->get('url_redirect_url')) {
                // Determine redirect type (301 or 302)
                $redirect_type = $url->get('url_type');
                if ($redirect_type == 301) {
                    header("HTTP/1.1 301 Moved Permanently");
                } else {
                    header("HTTP/1.1 302 Found");
                }
                
                header('Location: ' . self::redirectTarget((string)$url->get('url_redirect_url'), $_GET));
                exit();
            } else {
                // URL found but no redirect configured - show 404
                require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                LibraryFunctions::display_404_page();
                exit();
            }
        }
        
        return false; // No redirect found
    }
    
    /**
     * Validate and sanitize request path for security
     * 
     * Checks for common security issues in request paths including:
     * - Path traversal attempts (../, ..\)
     * - Null byte injection (\0)
     * - Backslash directory separators
     * - Leading/trailing slashes (normalizes to clean relative paths)
     * - Encoded path traversal sequences
     * 
     * @param string $path Request path to validate (relative, no leading slash)
     * @return string|false Sanitized path if valid, false if invalid/dangerous
     */
    public static function validatePath($path) {
        // Basic type check - empty string is valid (root path)
        if (!is_string($path)) {
            return false;
        }
        
        // Handle empty path (root)
        if (empty($path)) {
            return '';
        }
        
        // Remove any leading/trailing slashes (normalize to relative path)
        $path = trim($path, '/');
        
        // A control character names nothing, and one in a log is a line of the
        // sender's own.
        if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return false;
        }
        
        // Check for backslashes (Windows-style paths not allowed)
        if (strpos($path, '\\') !== false) {
            return false;
        }

        // Every name a path can match (a route, a view, a stored file name, a
        // slug) is UTF-8, and the database refuses a lookup with bytes that
        // are not, so a path that is not UTF-8 names nothing.
        if (!mb_check_encoding($path, 'UTF-8')) {
            return false;
        }
        
        // A '..' segment anywhere is a traversal: leading, trailing, or between
        // separators of either kind. 'foo..bar' is a name, not a traversal.
        if (self::hasParentSegment($path)) {
            return false;
        }
        
        // Check for encoded path traversal sequences. Decode ITERATIVELY: a
        // single urldecode() misses double-encoded payloads (%252e%252e%252f →
        // %2e%2e%2f), which any component that decodes a second time would turn
        // back into "../". Loop until the string stops changing (bounded), and
        // reject if a traversal sequence appears at any decoding depth.
        $decoded_path = $path;
        for ($i = 0; $i < 6; $i++) {
            $next = urldecode($decoded_path);
            if (self::hasParentSegment($next) || strpos($next, '\\') !== false || strpos($next, "\0") !== false) {
                return false;
            }
            if ($next === $decoded_path) break; // fully decoded, stable
            $decoded_path = $next;
        }
        
        // Check for double slashes (normalize to single)
        $path = preg_replace('#/+#', '/', $path);
        
        return $path;
    }

    /**
     * True when $path holds a '..' segment: at either end, or between
     * separators of either kind (/ or \).
     */
    private static function hasParentSegment($path) {
        return preg_match('#(^|[/\\\\])\.\.($|[/\\\\])#', $path) === 1;
    }

    /**
     * Match route pattern against request path and return route configuration
     * 
     * This is the core routing method that iterates through route patterns and finds
     * the first match using wildcard (*) and parameter ({slug}) matching. When a route
     * matches, it automatically sets the global $is_valid_page flag (respecting the
     * 'valid_page' option) and returns the route configuration merged with the pattern 
     * and path for further processing.
     * 
     * @param string $path Request path (already normalized by caller)
     * @param array $routes Routes configuration
     * @return array|false Route configuration if matched, false otherwise
     */
    private static function matchRoute($path, $routes) {
        // No validation needed - callers provide normalized paths
        foreach ($routes as $pattern => $config) {
            if (self::matchesPattern($pattern, $path)) {
                // Check permissions before processing route
                if (is_array($config) && isset($config['min_permission'])) {
                    $session = SessionControl::get_instance();
                    $session->check_permission($config['min_permission']);
                }
                
                // Auto-set valid page when route matches (unless explicitly disabled)
                global $is_valid_page;
                $is_valid_page = ($config['valid_page'] ?? true) ? true : false;
                return array_merge($config, ['pattern' => $pattern, 'path' => $path]);
            }
        }
        return false;
    }
    
    /**
     * Refuse an admin page below its level (AdminPageAccess), as
     * check_permission() refuses: the sign-in page when no one is signed in,
     * the IP-change logout (an admin session used from another network is
     * ended and sent to sign in), a 401 below the level. A dynamic route that
     * names its view is checked against that file; a route that says
     * 'admin_page_check' => false is public by its own declaration (other
     * sites fetch publish_theme with no session). A path that serves no page
     * file is left to 404.
     */
    private static function enforceAdminPage(string $path, array $routes, $session): void {
        $view = null;
        foreach (array('custom', 'dynamic') as $type) {
            foreach (($routes[$type] ?? array()) as $pattern => $config) {
                if (!self::matchesPattern($pattern, $path)) continue;
                if (is_array($config) && array_key_exists('admin_page_check', $config) && $config['admin_page_check'] === false) {
                    return;
                }
                if ($type === 'dynamic' && is_array($config) && !empty($config['view']) && strpos($config['view'], '{') === false) {
                    $view = $config['view'];
                }
                break 2;
            }
        }
        $level = AdminPageAccess::levelForPath($path, $view);
        if ($level !== null) {
            $session->check_permission($level);
        }
    }

    /**
     * Handle static file routes with caching and plugin activation checks
     * 
     * Processes ONLY static asset files (CSS, JS, images, fonts, etc.) with proper
     * caching headers and MIME type detection. This method should NEVER handle PHP
     * files or dynamic content - it only serves actual static assets using readfile().
     * Used for routes like '/theme/*' and '/plugins/ * /assets/*'.
     * 
     * @param array $route Route configuration
     * @param array $params URL parameters  
     * @param string $template_directory Theme directory
     * @return bool True if handled successfully
     */
    public static function handleStaticRoute($route, $params, $template_directory) {
        $path = $route['path'];
        
        // An inactive plugin's assets are not served. Static routes are answered
        // before the request's dependencies load, so the classes the check
        // needs are loaded here, for a plugin's asset only: it costs that
        // request a database read, which every other static file is spared.
        if (preg_match('#^/plugins/([^/]+)/#', $path, $matches)) {
            $plugin_name = $matches[1];
            require_once(__DIR__ . '/PathHelper.php');
            require_once(__DIR__ . '/Globalvars.php');
            if (!PluginHelper::isPluginActive($plugin_name)) {
                error_log("RouteHelper: BLOCKED inactive plugin access: {$path}");
                return false; // Always block inactive plugins - no exceptions
            }
        }
        
        // Static routes should NEVER handle view files - that's dynamic content
        // View files should be handled by simple or content routes
        
        // Build file path manually without PathHelper
        // Don't use PathHelper here - use basic PHP
        $base_path = dirname(__DIR__); // Get to public_html
        
        // Handle the path - remove leading slash if present
        $clean_path = ltrim($path, '/');

        // This handler serves files under public_html and nothing else. The
        // door in processRoutes() refuses a malformed path before any route is
        // matched; the same rule holds here so the promise does not depend on
        // who called.
        if (self::validatePath($clean_path) === false) {
            return false;
        }
        $file_path = $base_path . '/' . $clean_path;
        
        // Use basic file_exists instead of PathHelper
        if (file_exists($file_path)) {
            $cache_seconds = $route['cache'] ?? 43200;
            $exclude_from_cache = $route['exclude_from_cache'] ?? [];
            // A theme, plugin or system asset asked for with a version (?v=)
            // is a URL that changes when the file does, so a browser may keep
            // it for good. Only these paths: an uploaded file can be replaced
            // or withdrawn under the same URL.
            $versioned = $cache_seconds > 0
                && isset($_GET['v']) && is_string($_GET['v']) && $_GET['v'] !== ''
                && preg_match('#^/(?:assets|plugins/[^/]+/assets|theme/[^/]+/assets)/#', $path) === 1;
            // An upload reached through this route (a host whose web server
            // hands /static_files to PHP) is an upload all the same: typed by
            // its stored name, never by its content.
            $uploaded = (strpos($clean_path, 'static_files/uploads/') === 0 || strpos($clean_path, 'uploads/') === 0);
            return self::serveStaticFile($file_path, $cache_seconds, $exclude_from_cache, $versioned, $uploaded);
        }
        
        return false;
    }
    
    /**
     * Handle dynamic routes with theme override support
     *
     * This unified method handles all dynamic content routes:
     * 1. Simple view routes ('/login' => ['view' => 'views/login'])
     * 2. System routes with placeholders ('/admin/*' => ['view' => 'adm/{path}'])
     * 3. Slug-based content routes ('/video/{slug}' => ['view' => 'views/video'])
     *
     * @param array $route Route configuration
     * @param array $params URL parameters
     * @param string $template_directory Theme directory
     * @return bool True if handled successfully
     */
    public static function handleDynamicRoute($route, $params, $template_directory) {
        $pattern = $route['pattern'];
        $path = $route['path'];

        // Plugin-delegated route: a core-declared route whose view/handler and
        // auto-loaded logic resolve from a plugin directory. This is the
        // authoritative inactivity guard, and it MUST run before check_setting:
        // the gating setting row is seeded at plugin activation, so on a fresh
        // (never-activated) install it does not exist. If check_setting ran
        // first it would soft-fall-through to the theme view fallback and leak a
        // store/event page. Inactive/absent plugin 404s here instead.
        $forced_plugin = null;
        if (!empty($route['plugin'])) {
            if (!class_exists('PluginHelper')) {
                require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
            }
            if (!PluginHelper::isPluginActive($route['plugin'])) {
                // A plugin-delegated route is exclusively owned by its plugin. With
                // the plugin inactive the URL must 404 outright — it must NOT fall
                // through to a theme/base view of the same name (which would leak a
                // store/event page on a plugin-less install). Match-only callers
                // (route introspection) just get a non-match.
                if (self::$match_only_mode) {
                    return false;
                }
                self::show404('Plugin-delegated route: plugin \'' . $route['plugin'] . '\' is inactive');
            }
            $forced_plugin = $route['plugin'];
        }

        // A route that must never be cached (every query is its own page).
        if (isset($route['static_cache']) && $route['static_cache'] === false) {
            StaticPageCache::skipThisRequest();
        }

        // Check setting requirement if specified. For plugin-delegated routes this
        // now runs only after the plugin is confirmed active (so its settings exist).
        if (!empty($route['check_setting'])) {
            $settings = Globalvars::get_instance();
            if (!$settings->get_setting($route['check_setting'])) {
                // A route for one address answers 404 with its feature off,
                // so the page is never found again by the view fallback
                // with no gate (spec plugin_page_addresses R1). A wildcard
                // route falls through: other pages share its prefix.
                if (strpos($pattern, '*') === false) {
                    self::show404('Route gated off by setting \'' . $route['check_setting'] . '\'');
                }
                return false;
            }
        }

        // Extract route parameters for view use, and rebind $params so views/logic
        // see the named placeholder map ({slug => 'foo'}) rather than the raw
        // request-segment array passed in by processRoutes().
        $route_params = self::extractRouteParams($pattern, $path);
        $params = $route_params;

        // Handler form of a route: resolve a handler file from the route's
        // plugin, named by 'plugin' or by the address as the view form does
        // (theme → plugins/{plugin}/ → core chain), and run it. The
        // handler reads its named params from the rebound $params ($params['slug'],
        // $params['date']). Used by the ICS endpoints.
        if (!empty($route['handler'])) {
            $handler_path = $route['handler'];
            if (substr($handler_path, -4) !== '.php') {
                $handler_path .= '.php';
            }
            $handler_plugin = $forced_plugin ?: self::extractPluginNameFromPattern($pattern);
            $handler_full = PathHelper::getThemeFilePath(basename($handler_path), dirname($handler_path), 'system', null, $handler_plugin, false, false);
            if ($handler_full) {
                require_once($handler_full);
                return true;
            }
            return false;
        }

        // DETERMINE VIEW PATH
        if (empty($route['view'])) {
            error_log("RouteHelper: ERROR - 'view' must be specified for dynamic routes");
            return false;
        }

        $view_path = $route['view'];

        // Handle dynamic placeholders in view path
        if (strpos($view_path, '{path}') !== false) {
            $pattern_prefix = rtrim(str_replace('*', '', $pattern), '/');
            $remaining_path = substr($path, strlen($pattern_prefix));
            $remaining_path = ltrim($remaining_path, '/');
            // A bare wildcard request ('/tests/', '/tests') serves the index view.
            if ($remaining_path === '') $remaining_path = 'index';
            $view_path = str_replace('{path}', $remaining_path, $view_path);
        }

        if (strpos($view_path, '{file}') !== false) {
            $path_parts = explode('/', ltrim($path, '/'));
            $file = end($path_parts);
            $view_path = str_replace('{file}', $file, $view_path);
        }

        // Replace other route parameters in view path
        foreach ($route_params as $key => $value) {
            $view_path = str_replace('{' . $key . '}', $value, $view_path);
        }

        // HANDLE SPECIAL ROUTE TYPES

        // Admin routes - direct inclusion, no theme overrides
        if (strpos($view_path, 'adm/') === 0) {
            $admin_file = PathHelper::getAbsolutePath($view_path . '.php');
            if (file_exists($admin_file)) {
                // The level of the file about to run, asked here as well as
                // at the admin gate (enforceAdminPage).
                SessionControl::get_instance()->check_permission(AdminPageAccess::levelForFile($view_path . '.php'));
                extract(['params' => $route_params], EXTR_SKIP);
                require_once($admin_file);
                return true;
            }
            return false;
        }

        // Test/Utils/Ajax routes - allow plugin overrides, no theme overrides
        if (strpos($view_path, 'tests/') === 0 || strpos($view_path, 'utils/') === 0 || strpos($view_path, 'ajax/') === 0) {
            if (strpos($view_path, 'tests/') === 0) {
                $route_type = 'tests';
            } elseif (strpos($view_path, 'utils/') === 0) {
                $route_type = 'utils';
            } else {
                $route_type = 'ajax';
            }

            // Check for plugin override
            if (preg_match('#^/' . $route_type . '/(.+)$#', $path, $matches)) {
                $file = $matches[1];

                if (!class_exists('PluginHelper')) {
                    require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
                }

                $activePlugins = PluginHelper::getActivePlugins();
                foreach ($activePlugins as $pluginName => $pluginHelper) {
                    if ($pluginHelper->includeFile($route_type . '/' . $file . '.php')) {
                        return true;
                    }
                }
            }

            // Fall back to base file
            $base_file = PathHelper::getAbsolutePath($view_path . '.php');
            if (file_exists($base_file)) {
                extract(['params' => $route_params], EXTR_SKIP);
                require_once($base_file);
                return true;
            }
            return false;
        }

        // STANDARD VIEW LOADING with theme overrides

        global $is_valid_page;

        // Ensure view_path has .php extension for PathHelper::getThemeFilePath
        if (substr($view_path, -4) !== '.php') {
            $view_path .= '.php';
        }

        // Include view with explicit variables.
        // Extract plugin name from URL pattern so getThemeFilePath can look in the
        // correct plugin directory — no plugin_specify field needed.
        // A `plugin`-delegated route names its owning plugin explicitly; otherwise
        // fall back to inferring it from the URL pattern.
        $plugin_name_for_view = $forced_plugin ?: self::extractPluginNameFromPattern($pattern);
        $full_path = PathHelper::getThemeFilePath(basename($view_path), dirname($view_path), 'system', null, $plugin_name_for_view, false, false);
        if ($full_path) {
            extract([
                'params' => $route_params,
                'is_valid_page' => $is_valid_page,
            ], EXTR_SKIP);
            require_once($full_path);
            return true;
        }

        return false;
    }
    
    
    
    /**
     * Get MIME type for file using hybrid approach
     * 
     * Uses fast extension-based detection for common web assets (CSS, JS, images, fonts)
     * and falls back to content-based detection for unknown file types. This provides
     * optimal performance for static file serving while maintaining accuracy for uploads
     * and unknown file types. Falls back to 'application/octet-stream' for undetectable types.
     * 
     * @param string $filename File name or path
     * @return string MIME type
     */
    /**
     * What a public upload may be shown as in place, by the extension of its
     * stored name: plain pictures, sound, video and PDF. None of these types
     * is one a browser runs as a script or a page.
     */
    const UPLOADED_INLINE_TYPES = [
        'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jpe' => 'image/jpeg',
        'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg',
        'flac' => 'audio/flac', 'aac' => 'audio/aac', 'opus' => 'audio/ogg',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'pdf' => 'application/pdf',
    ];

    /**
     * The headers a public upload is served with on the pre-boot fast path,
     * where the File model is not loaded.
     *
     * The type comes from the stored name's extension and never from the
     * file's content: a content sniff called a file of JavaScript stored as
     * x.bin application/javascript, and served in place from our own origin
     * that is a script the site's script policy trusts. So a name on
     * UPLOADED_INLINE_TYPES is shown in place as that type; an SVG is typed
     * as one (a page's <img> still draws it) but handed over as a download
     * under a sandbox, since opened as a page it runs script; and every
     * other name is a download of unnamed bytes. Sniffing is off throughout.
     *
     * @return string[] header lines
     */
    public static function uploadedFileHeaders($file_path) {
        $extension = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        $name = str_replace(['"', '\\', "\r", "\n"], '', basename($file_path));
        $headers = ['X-Content-Type-Options: nosniff'];
        if (isset(self::UPLOADED_INLINE_TYPES[$extension])) {
            $headers[] = 'Content-type: ' . self::UPLOADED_INLINE_TYPES[$extension];
        } elseif ($extension === 'svg') {
            $headers[] = 'Content-type: image/svg+xml';
            $headers[] = "Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'";
            $headers[] = 'Content-Disposition: attachment; filename="' . $name . '"';
        } else {
            $headers[] = 'Content-type: application/octet-stream';
            $headers[] = 'Content-Disposition: attachment; filename="' . $name . '"';
        }
        return $headers;
    }

    public static function getMimeType($filename) {
        // For performance, try extension-based first for common web assets
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        $web_mime_types = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            // A module script runs only when served as JavaScript, and a
            // browser compiles WebAssembly as it arrives only from this type.
            'mjs' => 'application/javascript',
            'wasm' => 'application/wasm',
            'json' => 'application/json',
            'xml' => 'text/xml',
            'html' => 'text/html',
            'htm' => 'text/html',
            'txt' => 'text/plain',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            'gif' => 'image/gif',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'eot' => 'application/vnd.ms-fontobject',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mp3' => 'audio/mpeg',
            'ogg' => 'audio/ogg'
        ];
        
        if (isset($web_mime_types[$extension])) {
            return $web_mime_types[$extension];
        }
        
        // For unknown extensions, check the actual file content if it exists
        if (file_exists($filename) && function_exists('mime_content_type')) {
            $detected = mime_content_type($filename);
            if ($detected) {
                return $detected;
            }
        }
        
        return 'application/octet-stream';
    }
    
    /**
     * Extract parameters from route pattern and actual request path
     * 
     * Converts route patterns like '/plugins/{plugin}/assets/*' or '/video/{slug}' 
     * into regex patterns and extracts the parameter values from the actual request path. 
     * Handles both semantic placeholders (single segments) and wildcards (multi-segment).
     * For example:
     * - pattern '/video/{slug}' with path '/video/intro' returns ['slug' => 'intro']
     * - pattern '/plugins/{plugin}/assets/*' with path '/plugins/controld/assets/css/style.css' 
     *   returns ['plugin' => 'controld', 'path' => 'css/style.css']
     * Essential for content routes and static routes that need URL parameters.
     * 
     * @param string $pattern Route pattern with {param} placeholders and/or wildcards
     * @param string $path Actual request path
     * @return array Extracted parameters
     */
    public static function extractRouteParams($pattern, $path) {
        $params = [];
        
        // Normalize paths - ensure both have leading slash for comparison
        if ($pattern[0] !== '/') $pattern = '/' . $pattern;
        if ($path[0] !== '/') $path = '/' . $path;
        
        // Build regex pattern with named capture groups
        $final_pattern = self::buildRouteRegex($pattern, true);
        
        // Match against the path and extract named groups
        if (preg_match($final_pattern, $path, $matches)) {
            // Extract only named capture groups (not numbered ones)
            foreach ($matches as $key => $value) {
                if (!is_numeric($key)) {
                    $params[$key] = $value;
                }
            }
        }
        
        return $params;
    }
    
    /**
     * Display a 404 error page and exit
     * 
     * Centralizes the 404 error handling logic used throughout route processing.
     * Ensures consistent error handling and reduces code duplication.
     * 
     * @param string $reason Optional reason for the 404 (for logging)
     * @param array $debug_context Optional debug context for logging
     * @return never This method always exits
     */
    private static function show404($reason = 'Route not found', $debug_context = []) {
        // 404s are normal HTTP events (recorded in access.log with their status code),
        // not server errors — don't spam error.log. Routing 404 detail is available via
        // RouteHelper debug logging when explicitly enabled.
        self::debugLog('fallback_logic', "Showing 404: {$reason}", $debug_context);
        
        // Load LibraryFunctions if not already loaded
        require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
        
        // Display the 404 page
        LibraryFunctions::display_404_page();
        
        // Exit to prevent further processing
        exit();
    }

    /**
     * Build a regex pattern from a route pattern
     * 
     * Converts route patterns with placeholders and wildcards into regex patterns.
     * Centralizes the pattern conversion logic used by both matchesPattern() and extractRouteParams().
     * 
     * Examples:
     * - '/video/{slug}' becomes '#^/video/([^/]+)$#' (unnamed) or '#^/video/(?P<slug>[^/]+)$#' (named)
     * - '/admin/*' becomes '#^/admin/(.*)$#'
     * - '/user/{id}/posts/{postId}' works with ANY placeholder names
     * 
     * @param string $pattern Route pattern (e.g., '/video/{slug}', '/admin/*')
     * @param bool $named_groups Whether to use named capture groups (for parameter extraction)
     * @return string Regex pattern ready for preg_match
     */
    private static function buildRouteRegex($pattern, $named_groups = false) {
        // Quote the pattern for regex safety
        $regex_pattern = preg_quote($pattern, '#');
        
        if ($named_groups) {
            // Replace semantic placeholders with named capture groups for extraction
            // This captures ANY placeholder name, not just predefined ones
            $regex_pattern = preg_replace('/\\\\{([^}]+)\\\\}/', '(?P<$1>[^/]+)', $regex_pattern);
        } else {
            // Replace semantic placeholders with simple capture groups for matching
            // Support ANY placeholder name, not just predefined ones
            // This fixes the bug where matchesPattern() only worked with hardcoded names
            $regex_pattern = preg_replace('/\\\\{[^}]+\\\\}/', '([^/]+)', $regex_pattern);
        }
        
        // Replace wildcards with multi-segment captures
        $regex_pattern = str_replace('\\*', '(.*)', $regex_pattern);
        
        // Return complete regex pattern with delimiters
        return '#^' . $regex_pattern . '$#';
    }

    /**
     * Check if route pattern matches the request path
     * 
     * This method handles pattern matching with semantic placeholders:
     * 1. Exact matches: '/admin' matches '/admin' 
     * 2. Semantic placeholders: '/plugins/{plugin}/assets/*' - {plugin} = single segment, * = multi-segment
     * 3. Parameter patterns: '/video/{slug}' matches '/video/intro'
     * 4. Wildcard patterns: '/admin/*' matches '/admin/settings/users' (multi-segment)
     * Core pattern matching logic used by matchRoute().
     * 
     * @param string $pattern Route pattern
     * @param string $path Request path
     * @return bool True if pattern matches
     */
    public static function matchesPattern($pattern, $path) {
        // Handle exact matches
        if ($pattern === $path) {
            return true;
        }
        
        // Handle patterns with wildcards or parameters
        if (strpos($pattern, '*') !== false || strpos($pattern, '{') !== false) {
            // Build regex pattern without named groups (just for matching)
            $final_pattern = self::buildRouteRegex($pattern, false);
            
            return (bool) preg_match($final_pattern, $path);
        }
        
        return false;
    }
    
    /**
     * The area word this request's path was rewritten from, or null:
     * ['from' => public path, 'to' => internal path] (PluginAreas::route()).
     */
    public static function getAreaRewrite() {
        return self::$area_rewrite;
    }

    /**
     * Get the currently active plugin based on route
     */
    public static function getCurrentPlugin() {
        return self::$current_plugin;
    }
    
    /**
     * Detect which plugin owns the current route (optimized)
     */
    private static function detectPluginByRoute($path) {
        // 1. FASTEST: Check standard /plugins/{name}/ pattern first
        if (preg_match('#^/plugins/([^/]+)/#', $path, $matches)) {
            // Just check directory exists, don't load metadata
            if (is_dir(PathHelper::getIncludePath("plugins/{$matches[1]}"))) {
                return $matches[1];
            }
        }
        
        return null;
    }
    
    /**
     * Extract plugin name from a URL path or route pattern.
     *
     * Handles the three plugin namespace prefixes:
     *   /{plugin}/...             → plugin name = segments[0]
     *   /profile/{plugin}/...     → plugin name = segments[1]
     *   /admin/{plugin}/...       → plugin name = segments[1]
     *
     * Wildcards ('*') are stripped before processing, so both exact paths
     * ('/profile/scrolldaddy/devices') and wildcard patterns
     * ('/profile/scrolldaddy/*') work correctly.
     *
     * Returns null for paths with fewer than one segment.
     *
     * @param string $pattern URL path or route pattern
     * @return string|null Plugin directory name, or null if not determinable
     */
    private static function extractPluginNameFromPattern($pattern) {
        $path     = rtrim(str_replace('*', '', $pattern), '/');
        $segments = array_values(array_filter(explode('/', ltrim($path, '/'))));

        if (empty($segments)) {
            return null;
        }

        if (($segments[0] === 'profile' || $segments[0] === 'admin') && isset($segments[1])) {
            return $segments[1];
        }

        return $segments[0];
    }

    /**
     * Whether an explicit dynamic route serves this plugin view, so the
     * view fallback must not serve it at a second address. A route's view
     * belongs to the plugin its 'plugin' option names, or else the plugin
     * its address names, as handleDynamicRoute() resolves it. A view path
     * built from the address ({path}, {slug}) names no one view.
     *
     * @param array  $dynamic_routes The merged dynamic routes
     * @param string $plugin_name    The plugin the address names
     * @param string $view_file      The view, relative to the plugin: 'views/cart.php'
     */
    private static function explicitRouteServesPluginView($dynamic_routes, $plugin_name, $view_file) {
        $wanted = preg_replace('/\.php$/', '', $view_file);
        foreach ($dynamic_routes as $pattern => $route) {
            if (!is_array($route) || empty($route['view']) || !is_string($route['view'])) {
                continue;
            }
            $view = preg_replace('/\.php$/', '', $route['view']);
            if (strpos($view, '{') !== false) {
                continue;
            }
            $owner = !empty($route['plugin']) ? $route['plugin'] : self::extractPluginNameFromPattern($pattern);
            if (preg_match('#^plugins/([^/]+)/(.+)$#', $view, $m)) {
                $owner = $m[1];
                $view = $m[2];
            }
            if ($owner === $plugin_name && $view === $wanted) {
                return true;
            }
        }
        return false;
    }

    /**
     * REQUEST_URI as an address on this site: a proxy's absolute form
     * (https://host/path) without its host, and always a leading slash.
     */
    private static function originForm(string $uri): string {
        $uri = preg_replace('#^[a-z][a-z0-9+.\-]*://[^/?]*#i', '', $uri);
        return ($uri === '' || $uri[0] !== '/') ? '/' . $uri : $uri;
    }

    /** The path of a clean address, decoded once: what routing goes by. */
    public static function pathAsked(string $uri): string {
        return '/' . ltrim(rawurldecode(explode('?', $uri, 2)[0]), '/');
    }

    /**
     * The clean spelling of a request address (path and query as the client
     * sent them): no empty segment and no '.' segment, so one leading slash,
     * and no letter, digit, '-', '.', '_' or '~' written as a %-code.
     * Returns null when the address is already clean or is not a path
     * (a proxy's absolute form), the clean address when it is not, and false
     * for one no client has reason to send: a '..' segment, plain or encoded,
     * which Apache had to work out before the path could be served.
     * Every other code is left as it was sent. The result is clean when asked
     * again.
     *
     * @param string $uri REQUEST_URI
     * @return string|null|false
     */
    public static function cleanRequestUri($uri) {
        $uri = (string)$uri;
        if ($uri === '' || $uri[0] !== '/') {
            return null;
        }
        $query_at = strpos($uri, '?');
        $path = $query_at === false ? $uri : substr($uri, 0, $query_at);
        $query = $query_at === false ? '' : substr($uri, $query_at);
        $kept = array();
        foreach (explode('/', $path) as $segment) {
            $decoded = $segment;
            for ($i = 0; $i < 3 && strpos($decoded, '%') !== false; $i++) {
                $decoded = rawurldecode($decoded);
            }
            if ($decoded === '..') {
                return false;
            }
            if ($segment !== '' && $decoded !== '.') {
                do {
                    $segment = preg_replace_callback('/%(?:2[DE]|3[0-9]|[46][1-9A-F]|[57][0-9A]|5F|7E)/i', function ($m) {
                        return rawurldecode($m[0]);
                    }, $segment, -1, $plain);
                } while ($plain > 0);
                $kept[] = $segment;
            }
        }
        $clean = '/' . implode('/', $kept) . (($kept && substr($path, -1) === '/') ? '/' : '');
        return $clean === $path ? null : $clean . $query;
    }

    /**
     * A plugin's view file as its admin page, a clean path relative to
     * public_html (plugins/{plugin}/views/admin/...), or null when it is not
     * one. The second opinion to the address: a file the address does not
     * place in views/admin/ but which really lies there. A null here never
     * removes a gate the address asked for.
     */
    private static function pluginAdminViewRel($plugin_name, $plugin_rel) {
        $real = realpath(PathHelper::getAbsolutePath($plugin_rel));
        $admin_dir = realpath(PathHelper::getAbsolutePath('plugins/' . $plugin_name . '/views/admin'));
        if ($real === false || $admin_dir === false || strpos($real, $admin_dir . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return 'plugins/' . $plugin_name . '/views/admin/' . substr($real, strlen($admin_dir) + 1);
    }

    /**
     * Validate route configuration for common mistakes
     * ONLY runs in debug mode to avoid performance impact
     * @param array $routes Routes array to validate
     * @param string $source Source of routes (for error messages)
     * @throws Exception if validation fails
     */
    private static function validateRoutes($routes, $source = 'unknown') {
        // Only validate in debug mode - no performance impact in production
        if (!self::$debug_enabled) {
            return;
        }
        
        foreach (['static', 'dynamic', 'custom'] as $type) {
            if (!isset($routes[$type])) continue;
            
            foreach ($routes[$type] as $pattern => $config) {
                // Skip closures in custom routes
                if ($type === 'custom' && is_callable($config)) continue;
                
                // Validate dynamic routes
                if ($type === 'dynamic' && is_array($config)) {
                    // Check for .php extension in view path
                    if (isset($config['view']) && substr($config['view'], -4) === '.php') {
                        throw new Exception(
                            "Route validation error in {$source}:\n" .
                            "  Route: {$pattern}\n" .
                            "  Problem: View path '{$config['view']}' contains .php extension\n" .
                            "  Solution: Remove .php extension - use 'view' => '" . substr($config['view'], 0, -4) . "'\n" .
                            "  Explanation: The system automatically adds .php extension to view paths"
                        );
                    }

                    // A dynamic route answers with a view or with a handler file.
                    if (!isset($config['view']) && !isset($config['handler'])) {
                        throw new Exception(
                            "Route validation error in {$source}:\n" .
                            "  Route: {$pattern}\n" .
                            "  Problem: Dynamic route must specify 'view' or 'handler'\n" .
                            "  Solution: Add 'view' => 'template_name' to the route configuration"
                        );
                    }
                }
                
                // Check for .php in route patterns (common mistake)
                if (strpos($pattern, '.php') !== false) {
                    throw new Exception(
                        "Route validation error in {$source}:\n" .
                        "  Problem: Route pattern '{$pattern}' contains .php extension\n" .
                        "  Solution: Remove .php from the pattern - use '" . str_replace('.php', '', $pattern) . "'\n" .
                        "  Explanation: Routes should use clean URLs without file extensions"
                    );
                }
            }
        }
    }
    
    /**
     * Merge routes arrays without duplicates (first wins)
     */
    private static function mergeRoutes($existing, $new) {
        foreach (['static', 'custom', 'dynamic'] as $type) {
            if (isset($new[$type])) {
                foreach ($new[$type] as $pattern => $config) {
                    // Only add if pattern doesn't already exist (first wins)
                    if (!isset($existing[$type][$pattern])) {
                        $existing[$type][$pattern] = $config;
                    }
                }
            }
        }
        return $existing;
    }
    
    /**
     * Is this a page someone navigates to, as opposed to a JSON endpoint (the
     * /api/ family and legacy /ajax/), a file download (/uploads/) or an asset?
     * The navigation gates apply only to the first.
     */
    public static function isNavigationPath($path) {
        foreach (array('/api/', '/ajax/', '/uploads/', '/assets/', '/theme/', '/static_files/') as $prefix) {
            if (strpos((string)$path, $prefix) === 0) {
                return false;
            }
        }
        return !preg_match('#^/plugins/[^/]+/assets/#', (string)$path);
    }

    /**
     * Process all routes and handle the request
     * 
     * This is the main routing method that processes routes in the correct order:
     * 0. .php extension handling - Redirects /file.php to /file with monitoring
     * 1. Database URL redirects (if enabled)
     * 2. Static asset routes
     * 3. Custom routes with complex logic
     * 4. Dynamic view routes (with optional URL placeholders)
     * 5. View directory fallback (automatic theme-aware view lookup)
     * 6. Plugin routes (backward compatibility)
     * 7. 404 fallback
     *
     * @param array $routes Route configuration array
     * @return void Exits on successful route match, or stores result in $match_only_result if $match_only_mode is true
     */
    public static function processRoutes($routes) {

        // Every answer says a browser must not guess its type: bytes sent
        // without it run in a script tag even as text/plain.
        if (!self::$match_only_mode && !headers_sent()) {
            header('X-Content-Type-Options: nosniff');
        }

        // __route is what the Apache rewrite writes beside the path
        // (RewriteRule ^(.*)$ serve.php?__route=$1). Routing does not read it
        // (it goes by REQUEST_URI below), and it must not reach page logic
        // ($input = array_merge($_GET, $_POST)) — otherwise `if($input)` style
        // submission guards misfire on every GET. So it is stripped from the
        // request superglobals at dispatch entry.
        unset($_GET['__route'], $_POST['__route'], $_REQUEST['__route']);

        // Initialize global variables
        global $is_valid_page;
        if (!isset($is_valid_page)) {
            $is_valid_page = false;
        }
        // The address asked for, in one spelling, and the path routing goes by
        // taken from it. Everything that asks where this request is (the
        // navigation gates, the canonical link, paging, the way back after a
        // sign-in) reads REQUEST_URI, so the page shown and the address it
        // believes it has cannot be two different things. It arrives as it was
        // typed: //login, /./login and /%6cogin are /login, and '//host/...'
        // read as an address is another site. From here on REQUEST_URI is the
        // clean spelling.
        $asked_uri = self::originForm((string)($_SERVER['REQUEST_URI'] ?? ''));
        $clean_uri = self::cleanRequestUri($asked_uri);
        $request_path = self::pathAsked(is_string($clean_uri) ? $clean_uri : $asked_uri);

        // The door. A malformed path (a '..' segment, a backslash, a control
        // character, a traversal encoded at any depth, as in the doubly encoded
        // /assets/%252e%252e/%252e%252e/logs/error.log) is refused once, here,
        // before it is written to a log, before any route is matched and before
        // any file is looked up. Every name check further in is then only ever
        // catching programmer error.
        if ($clean_uri === false || self::validatePath($request_path) === false) {
            if (self::$match_only_mode) {
                self::$match_only_result = ['matched' => false, 'type' => 'malformed', 'path' => $request_path];
                return;
            }
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "404 Not Found\n";
            exit();
        }

        // Handle .php extension - strict 404 policy
        if (substr($request_path, -4) === '.php') {
            if (self::$match_only_mode) {
                self::$match_only_result = ['matched' => false, 'type' => 'php_extension', 'path' => $request_path];
                return;
            }
            $clean_path = substr($request_path, 0, -4);
            // Log error for monitoring
            error_log("ROUTING ERROR: .php extension in URL - returning 404: {$request_path} (should be: {$clean_path})");

            // Return 404 with helpful error message
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "404 Not Found\n\n";
            echo "URLs should not include .php extensions.\n\n";
            echo "Requested: {$request_path}\n";
            echo "Expected:  {$clean_path}\n\n";
            echo "Please update all links to use clean URLs without file extensions.";
            exit();
        }
        
        // A browser asking for a page is sent to the clean spelling, so the
        // address bar agrees.
        if (!self::$match_only_mode && isset($_SERVER['REQUEST_URI'])) {
            $_SERVER['REQUEST_URI'] = $clean_uri ?? $asked_uri;
            if ($clean_uri !== null && in_array($_SERVER['REQUEST_METHOD'] ?? '', array('GET', 'HEAD'), true)
                    && stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false) {
                header('Cache-Control: no-store');
                header('Location: ' . $clean_uri, true, 301);
                exit();
            }
        }

        // Parse request parameters internally
        $params = explode("/", $request_path);
        $full_path = $request_path;
        $static_routes_path = rtrim($request_path, '/');
        $static_routes_path = ltrim($static_routes_path, '/');
        
        // The one stylesheet that carries every active plugin's declared
        // styles is built, not a file in the tree (PluginStyleBundle). A
        // bundle already built is sent without a database read.
        if ($full_path === '/assets/plugin-styles.css' && !self::$match_only_mode) {
            require_once(__DIR__ . '/PathHelper.php');
            require_once(__DIR__ . '/Globalvars.php');
            if (PluginStyleBundle::serve((string)($_GET['v'] ?? ''))) {
                exit();
            }
        }

        // STEP 1: Check static routes FIRST (before loading any dependencies)
        // This optimization allows static assets to be served without loading PHP dependencies
        if ($route = self::matchRoute($full_path, $routes['static'] ?? [])) {
            if (self::$match_only_mode) {
                self::$match_only_result = [
                    'matched' => true,
                    'type' => 'static',
                    'pattern' => $route['pattern'] ?? $full_path,
                    'config' => $route,
                    'source' => 'main',
                    'params' => $params
                ];
                return;
            }
            if (self::handleStaticRoute($route, $params, null)) {
                exit();
            }
            // Static route matched but failed - continue to load dependencies and show 404
        }

        // STEP 1.5: Fast-serve check for uploads
        // If the file exists in static_files/uploads/, serve it without loading dependencies.
        // The file's presence there means it has no permission restrictions.
        if (strpos($full_path, '/uploads/') === 0) {
            $base_path = dirname(dirname(__DIR__));  // project root (parent of public_html)
            $fast_dir = $base_path . '/static_files/uploads';
            $fast_path = $fast_dir . substr($full_path, 8);  // strip '/uploads' prefix

            // Security: verify resolved path is within the fast-serve directory
            $real_path = realpath($fast_path);
            $real_dir = realpath($fast_dir);
            if ($real_path && $real_dir && strpos($real_path, $real_dir . '/') === 0) {
                // PHP remembers a resolved path for a while (realpath_cache_ttl), so
                // the file may have been deleted or made private since. Then nothing
                // was sent, and the /uploads/* route further down answers.
                $sent = self::serveStaticFile($real_path, 43200, [], false, true);
                if ($sent) {
                    exit();
                }
            }
        }

        // STEP 2: Not a static route - now load core dependencies
        require_once(__DIR__ . '/PathHelper.php');
        require_once(__DIR__ . '/Globalvars.php');
        require_once(__DIR__ . '/SessionControl.php');
        require_once(__DIR__ . '/CurrencyHelper.php');

        // Route debugging, for a superadmin who asked. It starts here, where
        // the session can be read; a static file is served before this and
        // is never debugged.
        if (self::autoEnableDebug()) {
            error_log("[ROUTE_DEBUG] Debugging enabled for this request");
            self::debugLog('request_parsing', "Request parsing completed", [
                'original_request_path' => $request_path,
                'normalized_full_path' => $full_path,
                'static_routes_path' => $static_routes_path,
                'params_array' => $params,
                'params_count' => count($params)
            ]);
        }

        // Register ErrorManager for comprehensive error handling (exceptions + fatal errors)
        require_once(PathHelper::getIncludePath('includes/ErrorHandler.php'));
        $errorManager = ErrorManager::getInstance();
        $errorManager->register();

        // Load StaticPageCache for caching functionality
        require_once(PathHelper::getIncludePath('includes/StaticPageCache.php'));

        // CORE GUARANTEES: These are now available for all subsequent code
        // - PathHelper: File path resolution and loading
        // - Globalvars: Configuration and settings access
        // - SessionControl: Session management and authentication

        // Navigation gates (docs/account_security.md): a signed-in person who
        // owes a password change, terms, setup or a second factor is held on the
        // page that settles it. Run here for every signed-in page request, so a
        // page whose logic checks only is_logged_in() cannot step around them.
        // JSON and file surfaces keep their own rules and are left alone.
        if (!self::$match_only_mode && self::isNavigationPath($full_path)
                && SessionControl::get_instance()->is_logged_in()) {
            SessionControl::get_instance()->enforce_navigation_gates();
        }

        // STATIC PAGE CACHE CHECK - For non-authenticated users only
        $cache_status = null;
        $cache_buffer_started = false;
        // Read further down beside $cache_buffer_started; set here so it has a
        // value on a request the cache is never asked about (signed in, or not a GET).
        $cache_result = null;

        // A visitor's own __route is a word of the query like any other: the
        // page's links may repeat it, so its copy is its own.
        $cache_params = $_GET;
        parse_str(explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[1] ?? '', $asked_query);
        if (isset($asked_query['__route'])) {
            $cache_params['__route'] = $asked_query['__route'];
        }

        // A match-only call asks where an address goes; it never serves a cached copy.
        if (!self::$match_only_mode && !SessionControl::get_instance()->is_logged_in() && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $cache_result = StaticPageCache::checkCache($request_path, $cache_params);

            if ($cache_result === 'nostatic') {
                // This URL is marked as non-cacheable
                // Re-evaluate occasionally (1% chance) to see if it has become cacheable
                // This handles cases where a page was temporarily uncacheable (e.g., error state)
                // (never for a campaign-tagged request: it is uncacheable by rule, not by verdict)
                if (rand(1, 100) === 1 && !StaticPageCache::carriesCampaign($cache_params)) {
                    // Clear the nostatic marking and ask again: 'not cached' now
                    // means the marking was all that held the page back, so it is
                    // built and judged like any other. Still nostatic means a rule
                    // does (the cache is switched off, say), and nothing is saved.
                    StaticPageCache::invalidateUrl($request_path, $cache_params);
                    $cache_result = StaticPageCache::checkCache($request_path, $cache_params);
                    if ($cache_result === false) {
                        ob_start();
                        $cache_buffer_started = true;
                    }
                }
                // Otherwise continue normal processing without caching
            } elseif ($cache_result !== false) {
                // Random invalidation to keep all pages fresh
                // 1% chance = ~100 page views average before refresh
                // Adjust the 100 to change freshness (50 = more fresh, 200 = less fresh)
                if (rand(1, 100) === 1) {
                    // Invalidate this cache and regenerate
                    StaticPageCache::invalidateUrl($request_path, $cache_params);
                    // Nothing is saved any more, so the page built now is
                    $cache_result = false;
                    ob_start();
                    $cache_buffer_started = true;
                } elseif (StaticPageCache::serve($cache_result, $request_path, $cache_params)) {
                    // Served from the cache, with the security headers the page was built with.
                    exit();
                } else {
                    // The cache can't answer this one (an entry saved without its
                    // headers, or plain HTTP on a site that redirects to HTTPS):
                    // build the page, and save it again.
                    $cache_result = false;
                    ob_start();
                    $cache_buffer_started = true;
                }
            } else {
                // Not cached yet - start buffering for potential caching
                // Note: This works fine with FormWriter's ob_start/ob_get_clean pairs
                // since those are self-contained and return strings. Nested output
                // buffering is handled correctly by PHP.
                ob_start();
                $cache_buffer_started = true;
            }

        }

        // Note which protocol real requests arrive on, so headless code can build
        // correct links. A scheduled task or CLI script has no request to detect
        // from, and guessing http would mail out plain-HTTP links from a TLS-only
        // site. Every request the page cache did not answer passes here; a
        // cached page is served above without reading a setting, so that it
        // never opens a database connection. The recording is a no-op once the
        // answer has not changed.
        require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
        LibraryFunctions::observe_protocol();

        // A handler that streams a file leaves every buffer (File::leave_output_buffers);
        // below this level the cache buffer is gone and there is nothing to cache.
        $cache_buffer_level = ob_get_level();

        // Plugin area words (specs/plugin_page_addresses.md §2.6): an area's
        // internal address forwards to its word; the word becomes the
        // internal address the plugin's routes declare. Only the path route matching reads is rewritten: the page
        // cache, the URL redirect table and REQUEST_URI keep the public one.
        self::$area_rewrite = null;
        $area_route = PluginAreas::route($full_path);
        if ($area_route !== null && isset($area_route['redirect'])) {
            $query = $_GET;
            unset($query['__route']);
            $location = $area_route['redirect'] . (!empty($query) ? '?' . http_build_query($query) : '');
            // 301 for a read; 308 for anything else, so a form or webhook
            // posting to the internal address keeps its method and body. Never
            // kept by the browser (no-store): a plugin update can change the
            // area's word, and a remembered forward would then lead nowhere.
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $status = in_array($method, ['GET', 'HEAD'], true) ? 301 : 308;
            if (self::$match_only_mode) {
                self::$match_only_result = [
                    'matched' => true,
                    'type' => 'area_redirect',
                    'pattern' => null,
                    'config' => ['location' => $location, 'status' => $status],
                    'source' => 'plugin_areas',
                    'params' => $params
                ];
                return;
            }
            if ($cache_buffer_started) {
                ob_end_clean();
            }
            header('Cache-Control: no-store');
            header('Location: ' . $location, true, $status);
            exit();
        }
        if ($area_route !== null && isset($area_route['rewrite'])) {
            self::$area_rewrite = ['from' => $full_path, 'to' => $area_route['rewrite']];
            $full_path = $area_route['rewrite'];
            $params = explode('/', $full_path);
        }

        // Detect current plugin based on route (now that PathHelper is available).
        // An inactive plugin owns no route: its serve.php is not run and its
        // views are not looked up, so its URLs fall through to a 404.
        self::$current_plugin = self::detectPluginByRoute($request_path);
        if (self::$current_plugin && !PluginHelper::isPluginActive(self::$current_plugin)) {
            self::$current_plugin = null;
        }
        
        // Now use PathHelper for other dependencies
        try {
            require_once(PathHelper::getIncludePath('includes/ThemeHelper.php'));
        } catch (Exception $e) {
            error_log("  ✗ Failed to load ThemeHelper: " . $e->getMessage());
        }
        
        try {
            require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
        } catch (Exception $e) {
            error_log("  ✗ Failed to load PluginHelper: " . $e->getMessage());
        }
        
        $settings = Globalvars::get_instance();
        $session = SessionControl::get_instance();

        // A query word a plugin declared (the store's ?coupon=CODE): its
        // method runs only when this request's address carries the word.
        RequestWords::run();

        // Build complete route array with proper priority
        $all_routes = ['static' => [], 'custom' => [], 'dynamic' => []];
        $original_routes = $routes; // Save the original routes passed to this method
        
        // 1. Theme routes have highest priority
        $theme = ThemeHelper::getActive();
        $theme_routes_file = "theme/{$theme}/serve.php";
        if (file_exists(PathHelper::getIncludePath($theme_routes_file))) {
            $routes = [];
            include PathHelper::getIncludePath($theme_routes_file);
            if (!empty($routes)) {
                // Validate routes in debug mode only
                self::validateRoutes($routes, "theme/{$theme}/serve.php");
                $all_routes = self::mergeRoutes($all_routes, $routes);
            }
        }
        
        // 2. Plugin routes, the current plugin's among them, are put ahead of
        // these below by loadPluginRoutes(), each held to its own namespace.

        // 3. Main routes have lowest priority
        // Validate main routes in debug mode only
        self::validateRoutes($original_routes, "main serve.php");
        $all_routes = self::mergeRoutes($all_routes, $original_routes);
        
        // Use merged routes for processing
        $routes = $all_routes;
        
        /**
         * Template Directory Resolution
         * Uses PathHelper's centralized theme methods to determine the correct
         * template directory for loading view files.
         */
        
        try {
            // Use PathHelper's centralized method to get the active theme directory
            // This handles both regular themes and plugin themes automatically
            // PathHelper::getActiveThemeDirectory() answers null when the theme's
            // directory is not on disk: core's own views then serve the request
            $theme_dir = PathHelper::getActiveThemeDirectory();
            // (null on every member-area page): there is then no theme directory.
            $template_directory = $theme_dir !== null ? PathHelper::getIncludePath($theme_dir) : null;
        } catch (Exception $e) {
            // Plugin theme configuration error - log and throw
            error_log("Template directory error: " . $e->getMessage());
            throw $e; // Re-throw to prevent system from running in broken state
        }

        // 3. Check for database-stored URL redirects
        if (self::checkUrlRedirects($static_routes_path, $settings)) {
            exit(); // Redirect handled
        }
        
        // Static routes were already checked before loading dependencies
        // If we got here and there was a matched static route that failed,
        // we should show 404
        if ($route = self::matchRoute($full_path, $routes['static'] ?? [])) {
            self::show404('Static route matched but handler failed', [
                'route' => $route,
                'path' => $full_path
            ]);
        }
        
        // 3. Load and merge plugin routes (pull approach)
        $plugin_routes = self::loadPluginRoutes();
        if (!empty($plugin_routes)) {
            foreach ($plugin_routes as $type => $plugin_type_routes) {
                if (!isset($routes[$type])) {
                    $routes[$type] = [];
                }
                // MERGE #2: PREPEND all plugin routes before main routes
                // This ensures plugins can override core functionality
                // Order: [all plugin routes] then [main routes]
                $routes[$type] = array_merge($plugin_type_routes, $routes[$type]);
            }
        }
        
        // 3.5 Admin pages (spec declared_permissions 3.4): before any page
        // code runs, an admin page needs the level its header declares, in
        // every URL family and in a plugin's dynamic routes inside /admin/.
        if (!self::$match_only_mode && AdminPageAccess::isAdminPath($full_path)) {
            self::enforceAdminPage($full_path, $routes, $session);
        }

        // 4. Check custom routes (complex logic)
        self::debugLog('route_matching', "Starting custom route processing", [
            'available_routes' => array_keys($routes['custom'] ?? []),
            'request_path' => $full_path
        ]);
        
        if (!empty($routes['custom'])) {
            foreach ($routes['custom'] as $pattern => $handler) {
                self::debugLog('route_matching', "Testing pattern: {$pattern}", [
                    'pattern' => $pattern,
                    'path' => $full_path,
                    'params_before_handler' => $params
                ]);
                
                if (self::matchesPattern($pattern, $full_path)) {
                    self::debugLog('handler_execution', "Custom route matched, calling handler", [
                        'matched_pattern' => $pattern,
                        'params_passed_to_handler' => $params,
                        'handler_type' => gettype($handler)
                    ]);

                    if (self::$match_only_mode) {
                        self::$match_only_result = [
                            'matched' => true,
                            'type' => 'custom',
                            'pattern' => $pattern,
                            'config' => '[Closure]',
                            'source' => 'main',
                            'params' => $params
                        ];
                        return;
                    }

                    // Defense in depth: wrap handler invocation in an output buffer
                    // so we can detect handlers that return true but produced no output
                    // and no redirect (a silent failure mode — see specs/homepage_route_blank_response_fix.md).
                    ob_start();
                    $guard_level = ob_get_level();
                    $handler_returned = $handler($params, $settings, $session, $template_directory);
                    // A handler that streamed a body left this buffer, and the cache's, behind it.
                    $handler_output = (ob_get_level() >= $guard_level) ? ob_get_clean() : '';
                    if ($cache_buffer_started && ob_get_level() < $cache_buffer_level) {
                        $cache_buffer_started = false;
                    }

                    if ($handler_returned) {
                        if (trim($handler_output) === ''
                            && !self::empty_response_is_deliberate(headers_list(), http_response_code(), $_SERVER['REQUEST_METHOD'] ?? 'GET')) {
                            error_log("ROUTING ERROR: custom route handler for pattern '{$pattern}' returned true but produced no output and no redirect. Path: {$full_path}. Refusing to serve empty 200; falling back to 500.");
                            self::debugLog('handler_execution', "Handler returned true with empty output and no redirect — treating as bug", [
                                'pattern' => $pattern,
                                'path' => $full_path,
                            ]);
                            http_response_code(500);
                            header('Content-Type: text/html; charset=utf-8');
                            echo "<!doctype html><title>500</title><h1>Server Error</h1><p>A handler claimed to handle this request but produced no output. Please check the server logs.</p>";
                            exit();
                        }

                        // Replay buffered output to the response (or to the outer cache buffer).
                        echo $handler_output;
                        self::debugLog('handler_execution', "Handler succeeded, exiting");
                        // Save cache before exiting
                        if ($cache_buffer_started && $cache_result === false) {
                            $content = ob_get_contents();
                            if (StaticPageCache::shouldCache($request_path, $cache_params, $content)) {
                                StaticPageCache::createCache($request_path, $cache_params, $content);
                            } else if (!StaticPageCache::shouldIgnore($request_path, $cache_params)) {
                                // Only mark as nostatic if it's not spam/malicious
                                StaticPageCache::markAsNostatic($request_path, $cache_params);
                            }
                            // If shouldIgnore() returns true, do nothing (ignore completely)
                        }
                        exit();
                    } else {
                        // Replay any partial output before show404 (so debug content isn't lost).
                        echo $handler_output;
                        self::show404('Custom route handler failed', [
                            'pattern' => $pattern,
                            'path' => $full_path
                        ]);
                    }
                } else {
                    self::debugLog('route_matching', "Pattern did not match");
                }
            }
        }
        
        // 5. Check dynamic routes (unified content + simple)
        if ($route = self::matchRoute($full_path, $routes['dynamic'] ?? [])) {
            if (self::$match_only_mode) {
                self::$match_only_result = [
                    'matched' => true,
                    'type' => 'dynamic',
                    'pattern' => $route['pattern'] ?? $full_path,
                    'config' => $route,
                    'source' => 'main',
                    'params' => $params
                ];
                return;
            }
            if (self::handleDynamicRoute($route, $params, $template_directory)) {
                // Save cache before exiting
                if ($cache_buffer_started && $cache_result === false) {
                    $content = ob_get_contents();
                    if (StaticPageCache::shouldCache($request_path, $cache_params, $content)) {
                        StaticPageCache::createCache($request_path, $cache_params, $content);
                    } else if (!StaticPageCache::shouldIgnore($request_path, $cache_params)) {
                        // Only mark as nostatic if it's not spam/malicious
                        StaticPageCache::markAsNostatic($request_path, $cache_params);
                    }
                    // If shouldIgnore() returns true, do nothing (ignore completely)
                }
                exit();
            }
            // Handler returned false — fall through to view fallback (step 6).
            // This allows auto-discovery to handle plugin-namespaced URLs like
            // /profile/{plugin}/... that a wildcard route matched but couldn't resolve.
        }

        // 6. View directory fallback (automatic theme-aware view lookup)
        // Try to find view file for any remaining paths
        $view_file = 'views/' . trim($request_path, '/') . '.php';

        // Detect plugin namespace patterns for auto-discovery.
        // URLs matching /{plugin}/*, /profile/{plugin}/*, or /admin/{plugin}/*
        // where {plugin} is an active plugin name resolve via the plugin's views directory.
        $view_full_path = null;
        $admin_view_checked = false;
        // A '.' names no directory: dropped here, so the path built from the
        // address below is the clean one (the door already refused every '..').
        $segments = array_values(array_filter(explode('/', trim($request_path, '/')), function ($segment) {
            return $segment !== '' && $segment !== '.';
        }));
        $plugin_ns = null;

        if (!empty($segments)) {
            try {
                $active_plugin_names = array_keys(PluginHelper::getActivePlugins());
            } catch (Exception $e) {
                $active_plugin_names = [];
            }

            if (count($segments) >= 2 && $segments[0] === 'profile' && in_array($segments[1], $active_plugin_names)) {
                $plugin_ns = ['plugin_name' => $segments[1], 'view_subdir' => 'profile', 'remaining' => implode('/', array_slice($segments, 2))];
            } elseif (count($segments) >= 2 && $segments[0] === 'admin' && in_array($segments[1], $active_plugin_names)) {
                $plugin_ns = ['plugin_name' => $segments[1], 'view_subdir' => 'admin',   'remaining' => implode('/', array_slice($segments, 2))];
            } elseif (in_array($segments[0], $active_plugin_names)) {
                $plugin_ns = ['plugin_name' => $segments[0], 'view_subdir' => '',        'remaining' => implode('/', array_slice($segments, 1))];
            }
        }

        if ($plugin_ns !== null) {
            $plugin_name = $plugin_ns['plugin_name'];
            $view_subdir = $plugin_ns['view_subdir'];
            $remaining   = $plugin_ns['remaining'] !== '' ? $plugin_ns['remaining'] : 'index';
            // The plugin's page at its own address: a theme's copy of it
            // (theme/{theme}/plugins/{plugin}/views/...) or the plugin's file.
            // A page an explicit route serves answers only there, never here
            // too with no gate (spec plugin_page_addresses B2); and only a page
            // the plugin has answers here, never a theme or core file that
            // happens to share its name.
            $plugin_view_file = 'views/' . ($view_subdir ? $view_subdir . '/' : '') . $remaining . '.php';
            if (!self::explicitRouteServesPluginView($routes['dynamic'] ?? [], $plugin_name, $plugin_view_file)) {
                $found = PathHelper::getThemeFilePath(basename($plugin_view_file), dirname($plugin_view_file), 'system', null, $plugin_name, false, false);
                if ($found && file_exists(PathHelper::getAbsolutePath('plugins/' . $plugin_name . '/' . $plugin_view_file))) {
                    // A plugin's admin page: the level of the plugin's file,
                    // asked here as well as at the admin gate (enforceAdminPage).
                    // A theme's copy of the page ($found) runs at the level the
                    // plugin's own file declares, as the gate reads it.
                    // Which file was found decides, never the shape of the
                    // address: /{plugin}/admin/{page} reaches the same file as
                    // /admin/{plugin}/{page} and is asked the same level.
                    // It is an admin page when the address names views/admin/
                    // or the file really lies there; either says so alone, and
                    // neither can take the gate away.
                    $admin_rel = (strpos($plugin_view_file, 'views/admin/') === 0)
                        ? 'plugins/' . $plugin_name . '/' . $plugin_view_file
                        : self::pluginAdminViewRel($plugin_name, 'plugins/' . $plugin_name . '/' . $plugin_view_file);
                    if ($admin_rel !== null && !self::$match_only_mode) {
                        $session->check_permission(AdminPageAccess::levelForFile($admin_rel));
                    }
                    $admin_view_checked = ($admin_rel !== null);
                    $view_full_path = $found;
                }
            }

            // 3. Base fallback at full URL path (e.g. views/profile/scrolldaddy/devices.php — unlikely for plugin pages)
            if (!$view_full_path) {
                $base_abs = PathHelper::getAbsolutePath($view_file);
                if (file_exists($base_abs)) {
                    $view_full_path = $base_abs;
                }
            }
        } else {
            // No plugin namespace match: theme, then core. A theme's copy of a
            // plugin's view is never a page of its own (spec
            // plugin_page_addresses R7): only core's views answer here, so a
            // flat theme copy of e.g. the store's cart cannot answer at /cart
            // with no gate, whether or not the plugin is on.
            $view_full_path = PathHelper::getThemeFilePath(basename($view_file), dirname($view_file), 'system', null, null, false, false);
            if ($view_full_path && !file_exists(PathHelper::getAbsolutePath($view_file))
                    && glob(PathHelper::getAbsolutePath('plugins') . '/*/' . $view_file)) {
                $view_full_path = null;
            }
        }

        // A page block (views/components/) is a piece a page includes with its
        // own data, never a page: its file has no address.
        if ($view_full_path && strpos(str_replace('\\', '/', $view_full_path), '/views/components/') !== false) {
            $view_full_path = null;
        }

        // Under an admin address only a page AdminPageAccess names is served,
        // and its level was asked above: a theme's or core's views/admin/ file
        // the gate maps to nothing never answers there.
        if ($view_full_path && empty($admin_view_checked) && AdminPageAccess::isAdminPath('/' . trim($request_path, '/'))) {
            $view_full_path = null;
        }

        // A sandboxed plugin's page anyone can open, at its own address
        // /{plugin}/{slug} as a native plugin's views are: only where nothing
        // else on the site answers, so it never takes a page the site has
        // (spec sandboxed_plugin_public_pages).
        if (!$view_full_path && SandboxPublicPages::forPath($request_path) !== null) {
            $view_full_path = PathHelper::getAbsolutePath('views/sandbox_public_page.php');
        }

        if (self::$match_only_mode && $view_full_path) {
            self::$match_only_result = [
                'matched' => true,
                'type' => 'view_fallback',
                'pattern' => $view_file,
                'config' => ['view' => $view_file],
                'source' => 'fallback',
                'params' => $params
            ];
            return;
        }

        $is_valid_page = true; // Set before include

        if ($view_full_path) {
            try {
                require_once($view_full_path);
            } catch (\Throwable $e) {
                // A throw mid-render leaves partial page output in the
                // static-cache buffer. Discard it — an error response must
                // never be cached, and the URL must not be marked nostatic
                // for having errored once.
                if ($cache_buffer_started) {
                    ob_end_clean();
                }
                // One behavior for every route type: the registered error
                // handler (ErrorManager). A missing view never reaches this
                // block — $view_full_path is only set for a file that exists
                // — so a throw here is the page erroring, not a 404.
                throw $e;
            }
            // Save cache before exiting — success path only
            if ($cache_buffer_started && $cache_result === false) {
                $content = ob_get_contents();
                if (StaticPageCache::shouldCache($request_path, $cache_params, $content)) {
                    StaticPageCache::createCache($request_path, $cache_params, $content);
                } else if (!StaticPageCache::shouldIgnore($request_path, $cache_params)) {
                    // Only mark as nostatic if it's not spam/malicious
                    StaticPageCache::markAsNostatic($request_path, $cache_params);
                }
                // If shouldIgnore() returns true, do nothing (ignore completely)
            }
            exit();
        }
        
        // 7. Final fallback - 404
        if (self::$match_only_mode) {
            self::$match_only_result = [
                'matched' => false,
                'type' => null,
                'pattern' => null,
                'config' => null,
                'source' => null,
                'params' => $params
            ];
            return;
        }
        self::show404('No matching route found', ['path' => $request_path]);
    }
    
    /**
     * Load routes from all active plugin serve.php files (pull approach)
     * 
     * This method discovers active plugins, includes their serve.php files,
     * and extracts route definitions without requiring plugins to register
     * themselves. Each plugin serve.php should simply define a $routes variable.
     * 
     * @return array Combined routes from all active plugins
     */
    /**
     * The plugin page an address names, for serving it somewhere else (the
     * homepage set to a plugin's page). The address is taken through the
     * area words first, so /blog finds the blog area's route.
     *
     * Returns null when no installed plugin owns the address; otherwise
     * ['plugin' => name, 'route' => the matched dynamic route, ready for
     * handleDynamicRoute(), or null, 'off' => whether the page is switched
     * off]. 'off' is true while the plugin is off or the matched route's
     * check_setting is; the route is then null. Both are null and false when
     * none of the plugin's dynamic routes matches (a page the view fallback
     * serves).
     */
    public static function pluginPageAt(string $address): ?array {
        [$plugin, $path] = self::pluginAddressed($address);
        if ($plugin === null || !PluginHelper::isPluginName($plugin)
            || !is_dir(PathHelper::getIncludePath('plugins/' . $plugin))) {
            return null;
        }
        $found = ['plugin' => $plugin, 'route' => null, 'off' => false];
        if (!PluginHelper::isPluginActive($plugin)) {
            $found['off'] = true;
            return $found;
        }
        $serve_file = PathHelper::getIncludePath('plugins/' . $plugin . '/serve.php');
        if (!file_exists($serve_file)) {
            return $found;
        }
        ob_start();
        $routes = [];
        include $serve_file;
        ob_end_clean();
        $kept = is_array($routes) ? self::filterPluginRoutes($plugin, $routes) : ['dynamic' => []];
        foreach ($kept['dynamic'] as $pattern => $config) {
            if (!is_array($config) || !self::matchesPattern($pattern, $path)) {
                continue;
            }
            if (!empty($config['check_setting'])
                && !Globalvars::get_instance()->get_setting($config['check_setting'])) {
                $found['off'] = true;
                return $found;
            }
            $found['route'] = array_merge($config, ['pattern' => $pattern, 'path' => $path]);
            return $found;
        }
        return $found;
    }

    /**
     * The plugin an address is under if it is under one, and the address its
     * routes declare: [name, path]. The name comes from the area word
     * (/blog), or is the segment a plugin's own name would be in (/forum,
     * /profile/mailbox); whether there is such a plugin is not asked, so
     * /login gives 'login'. [null, path] when there is no such segment.
     */
    private static function pluginAddressed(string $address): array {
        $path = (string)parse_url($address, PHP_URL_PATH);
        if ($path === '' || $path[0] !== '/') {
            return [null, $path];
        }
        $path = PluginAreas::route($path)['rewrite'] ?? $path;
        return [self::extractPluginNameFromPattern($path), $path];
    }

    /**
     * Put each homepage setting that names a page of this plugin back to its
     * default. Uninstall asks, while the plugin still has its area words: the
     * page goes with the plugin, and without the words nothing tells its
     * address from one this site answers, so '/' would forward to a 404.
     * Another site's address stays, whatever its path (memberHomepage()).
     */
    public static function resetHomepagesOf(string $plugin): void {
        $site = LibraryFunctions::get_absolute_url('/');
        foreach (['alternate_homepage', 'alternate_loggedin_homepage'] as $setting) {
            $address = (string)Globalvars::get_instance()->get_setting($setting);
            $here = strpos($address, $site) === 0 || SessionControl::is_local_path($address);
            if ($here && self::pluginAddressed($address)[0] === $plugin) {
                Setting::put($setting, SettingsDeclarations::get($setting)['default'] ?? '');
            }
        }
    }

    /**
     * What '/' does for one homepage setting (alternate_homepage, or a
     * member's alternate_loggedin_homepage). The '/' route acts on this answer
     * and the sitemap reads it, so a homepage that only forwards is not listed.
     *
     *   ['route' => a plugin page's route, 'forward' => null]  that page is drawn at '/'
     *   ['route' => null, 'forward' => the address]            '/' sends the visitor there
     *   ['route' => null, 'forward' => null]                   the welcome page: the setting is
     *       blank or /welcome, or names a page that is switched off or whose
     *       plugin moved out of core and is not on this site
     *
     * A plugin page may be named by its full address (https://this.site/blog);
     * only a path is forwarded to.
     */
    public static function homepageAnswer(string $address): array {
        $welcome = ['route' => null, 'forward' => null];
        $plugin_page = self::pluginPageAt($address);
        if ($plugin_page !== null && $plugin_page['route'] !== null) {
            return ['route' => $plugin_page['route'], 'forward' => null];
        }
        // A page of a plugin that moved out of core and is not on this site
        // (/page/about with no Joinery Pages): not a forward to a 404.
        $gone = $plugin_page !== null ? $plugin_page['off']
            : PluginAddressMoves::absentPluginWord(explode('/', $address)[1] ?? '') !== null;
        if ($gone || $address === '' || $address === '/' || $address === '/welcome' || $address[0] !== '/') {
            return $welcome;
        }
        return ['route' => null, 'forward' => $address];
    }

    /**
     * Where a member goes who has signed in and asked for no page: the
     * signed-in homepage (alternate_loggedin_homepage), or /profile when it is
     * blank. Every way of signing in asks here.
     *
     * A page '/' draws is reached at '/', which shows the welcome page while
     * that page is not there (deleted, or switched off): its own address would
     * be a 404. An address '/' only forwards to is returned as it is, and so
     * is another site's.
     */
    public static function memberHomepage(): string {
        $address = (string)Globalvars::get_instance()->get_setting('alternate_loggedin_homepage');
        if ($address === '') {
            return '/profile';
        }
        $site = LibraryFunctions::get_absolute_url('/');
        $path = strpos($address, $site) === 0 ? '/' . substr($address, strlen($site)) : $address;
        if (!SessionControl::is_local_path($path)) {
            return $address;
        }
        if (!SessionControl::is_safe_return($path)) {
            // /login sends a signed-in member here again.
            return '/profile';
        }
        // The page drawn at '/' reads what the address asks of it (?board=3).
        return self::homepageAnswer($path)['forward'] ?? '/' . strpbrk($path, '?#');
    }

    public static function loadPluginRoutes() {
        $all_plugin_routes = ['static' => [], 'dynamic' => [], 'custom' => []];
        
        // Get active plugins
        if (!class_exists('PluginHelper')) {
            require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
        }
        
        try {
            $activePlugins = PluginHelper::getActivePlugins();
        } catch (Exception $e) {
            error_log("RouteHelper: Failed to get active plugins: " . $e->getMessage());
            return $all_plugin_routes;
        }
        
        foreach ($activePlugins as $pluginName => $pluginHelper) {
            $serve_file = $pluginHelper->getIncludePath('serve.php');
            
            if (file_exists($serve_file)) {
                try {
                    // Use output buffering to prevent any output from plugin files
                    ob_start();
                    
                    // Initialize routes variable
                    $routes = [];
                    
                    // Include the plugin serve.php file
                    include $serve_file;
                    
                    // Clean up any output
                    ob_end_clean();
                    
                    if (is_array($routes)) {
                        foreach (self::filterPluginRoutes($pluginName, $routes) as $type => $kept) {
                            $all_plugin_routes[$type] = array_merge($all_plugin_routes[$type], $kept);
                        }
                    } else {
                        error_log("RouteHelper: Plugin '{$pluginName}' serve.php did not define routes array");
                    }
                    
                } catch (Exception $e) {
                    ob_end_clean();
                    error_log("RouteHelper: Failed to load routes from plugin '{$pluginName}': " . $e->getMessage());
                }
            }
        }
        
        return $all_plugin_routes;
    }

    /**
     * The routes a plugin's serve.php may have. Dynamic and custom routes are
     * held to the plugin's own name (/{plugin}, /profile/{plugin},
     * /admin/{plugin}); one outside it is logged and dropped. Static routes
     * are never served, since core's static routes are matched before plugin
     * routes are merged: they are logged and dropped.
     *
     * @param string $pluginName
     * @param array $routes The plugin's $routes, by type
     * @return array ['static' => [], 'dynamic' => [...], 'custom' => [...]]
     */
    public static function filterPluginRoutes($pluginName, array $routes) {
        $kept = ['static' => [], 'dynamic' => [], 'custom' => []];
        $valid_prefixes = [
            '/' . $pluginName,
            '/profile/' . $pluginName,
            '/admin/' . $pluginName,
        ];
        foreach ($routes as $type => $type_routes) {
            if (!isset($kept[$type]) || !is_array($type_routes)) {
                continue;
            }
            if ($type === 'static') {
                foreach (array_keys($type_routes) as $pattern) {
                    error_log("RouteHelper: Plugin '$pluginName' static route '$pattern' ignored: a plugin's static routes are never served. Put its files under /plugins/$pluginName/assets/.");
                }
                continue;
            }
            foreach ($type_routes as $pattern => $config) {
                $in_namespace = false;
                foreach ($valid_prefixes as $prefix) {
                    if ($pattern === $prefix || strpos($pattern, $prefix . '/') === 0) {
                        $in_namespace = true;
                        break;
                    }
                }
                if ($in_namespace) {
                    $kept[$type][$pattern] = $config;
                } else {
                    error_log("RouteHelper: Plugin '$pluginName' $type route '$pattern' is outside its namespace. Use one of: /" . $pluginName . "/*, /profile/" . $pluginName . "/*, /admin/" . $pluginName . "/*. Route ignored.");
                }
            }
        }
        return $kept;
    }

}