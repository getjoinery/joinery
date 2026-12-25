<?php
/**
 * StaticPageCache - High-performance static HTML caching for public pages
 *
 * This class handles all caching operations for the static page cache system.
 * It works in conjunction with RouteHelper to cache and serve static HTML versions
 * of public pages, dramatically improving performance for anonymous users.
 *
 * @version 2.12 - serve() sends a header the router has already sent once, not twice
 * @version 2.11 - a mark a person set (markAsNostatic() with $by_admin) stays until deleteEntry(); listEntries();
 *                splitAddress() reads every address, /schedule/10:30 too; serve() builds a page whose copy has just gone
 * @version 2.10 - a page asked for by another spelling of its address is served the copy and never makes it
 * @version 2.9 - a path keeps at most MAX_QUERY_COPIES entries made by query strings: a request with a new
 *                query past that is built and served but adds no copy and no index entry
 * @version 2.8 - a path holding anything but letters, digits, hyphens and slashes carries its hash in the
 *                cache key, so /a/b and /a_b are two entries
 * @version 2.7 - Strict-Transport-Security is decided per request: an entry records the site's value ('hsts')
 *                and serve() sends it to a request that came over HTTPS, whichever way the saved copy was
 *                built; an entry without it is built afresh. A plugin's admin page at /{plugin}/admin/{page}
 *                is an excluded path.
 * @version 2.6 - a page's security headers are kept once per distinct set (HEADERS_KEY) and an entry names its
 *                set, so an entry is a few lines, not a few kilobytes; every change to the index is made
 *                under a lock on a fresh read (changeIndex()), so two requests saving at once keep both
 *                changes; a request with a click id (?fbclid=) is served the page's own copy and never saved, and a request carrying
 *                campaign tags (?utm_source=) is always built, so its visit is recorded
 * @version 2.5 - no store paths: the store's cart routes carry static_cache => false
 * @version 2.4 - a query whose names or values lose characters to the file name carries a hash of the real query,
 *                so ?id=1-2 and ?id=12 are two pages, not one
 * @version 2.3 - invalidatePath() inside a sandboxed plugin's fence asks the site (joinery_fence_page_refresh());
 *                countPath(): how many copies of one path are cached
 * @version 2.1 - the URL in the cached page's comment is escaped: a path holding --> can't close it
 * @version 2.2 - no nonce code: pages carry none (specs/strict_script_policy.md WP10)
 * @version 2.0 - a page that already holds NONCE_PLACEHOLDER is never cached (a stored script could claim the nonce)
 * @version 1.9 - a page built with a CspNonce is saved with NONCE_PLACEHOLDER in its place and served with a
 *                fresh one, in its CSP header and its scripts
 * @version 1.8 - a cached page carries the security headers it was built with: createCache() records
 *                them in its index entry and serve() sends them again, so a cache hit is no longer
 *                served without its Content-Security-Policy, X-Frame-Options, nosniff and HSTS. An
 *                entry saved before this has no headers recorded and is built afresh. A page built
 *                under protocol_mode https_redirect is not served from the cache over plain HTTP.
 * @version 1.7 - /verify-email is an excluded path: its page shows the activation code it was opened with
 * @version 1.6 - /copy-key is an excluded path: it shows what this machine's agent is waiting for, so a
 *                copy saved a moment before the agent asked said "not waiting" for the whole wait
 * @version 1.5 - the sign-in and password-reset steps are excluded paths: a visitor halfway through
 *                one is not signed in, so /verify-totp was cached with one account's factor choices
 *                and served to every later sign-in
 * @version 1.4 - skipThisRequest(): a page that must never be cached (a route's
 *                'static_cache' => false, or the view itself) leaves no file and
 *                no index entry — a search page would otherwise add one per query
 * @version 1.3 - invalidatePath(): every cached copy of a path, whatever its query
 *                string, and optionally everything under it (a forum thread's
 *                later pages go stale with its first)
 * @version 1.2 - the index and every page are written through a temporary name of the writer's own
 *                (tempName()), not a shared "{file}.tmp": two requests saving at once renamed each
 *                other's temporary away, and the loser failed on a file that was no longer there
 * @version 1.1 - three defects (specs/post_release_fleet_defects.md B4.5): the
 *                index written by root (an agent-run upgrade's cache clear) is
 *                given back to the cache's owner, a CLI clearAll() deletes files
 *                and never rewrites the index, and an unreadable index turns the
 *                cache off for the request with one log line; a request with an
 *                array query parameter is never served from or written to the
 *                cache (its key collapsed, so ?a[]=1 and ?a[]=2 shared a file);
 *                the config lives under a key no URL can produce (CONFIG_KEY),
 *                so a request for /_config can no longer overwrite it and turn
 *                the cache off site-wide.
 */
class StaticPageCache {
    private static $index = null;
    private static $index_path = null;
    private static $cache_dir = null;

    /**
     * Where the cache's own settings live in the index. generateCacheKey()
     * emits only [A-Za-z0-9_-], so a key with a '.' in it can never be a page
     * entry, and no request can reach or overwrite the config.
     */
    const CONFIG_KEY = '.config';

    /** The key older indexes kept the config under - and the key /_config produces. */
    const LEGACY_CONFIG_KEY = '_config';

    /**
     * Where the index keeps the security headers pages were built with: each
     * distinct set once, under a short name an entry carries as 'headers_id'.
     * Almost every page of a site is built with the same set, and it is the
     * bulk of an entry (the Content-Security-Policy alone is near a kilobyte),
     * so keeping it per entry made the index a thousand pages' worth of one
     * repeated string, read whole on every anonymous page view. Like
     * CONFIG_KEY, a key no URL can produce.
     */
    const HEADERS_KEY = '.headers';

    /**
     * Query parameters an advertiser or a mail tool adds to a link to say
     * which click this was. Each is unique to a click and nothing here reads
     * them, so they are not part of a page's name: /pricing?fbclid=abc is
     * served the copy of /pricing (and never makes it, carriesClickId()), not
     * a new copy nobody asks for again.
     */
    const CLICK_ID_PARAMS = [
        'fbclid', 'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid', 'msclkid', 'yclid', 'ttclid', 'twclid',
        'li_fat_id', 'igshid', 'mc_cid', 'mc_eid', '_hsenc', '_hsmi', '_ga', '_gl',
    ];

    /** The site's own short forms of the campaign tags (SessionControl::save_visitor_event()). */
    const CAMPAIGN_SHORT_PARAMS = ['vs', 'vc', 'vm', 'vt'];

    /**
     * Whether the request carries a click id. It is served the page's copy,
     * but the page built for it is never saved as that copy and no verdict is
     * written down: a view may print the address it was asked for (a form's
     * action), and the copy every later visitor is served must have been
     * built from the page's own address, not from one a visitor chose.
     */
    public static function carriesClickId($params): bool {
        if (!is_array($params)) {
            return false;
        }
        foreach (self::CLICK_ID_PARAMS as $name) {
            if (array_key_exists($name, $params)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether this request asked for the page by another spelling of its
     * address (/products/ or /products%2F for /products). Such a request is
     * served the page's copy and never makes it, for the reason a click id
     * never does (carriesClickId()): the page's links and its canonical
     * address are built from the address asked for.
     */
    public static function askedByAnotherAddress($url): bool {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        return $uri !== '' && explode('?', $uri, 2)[0] !== '/' . trim((string)$url, '/');
    }

    /** The query a page is looked up by: the request's, less its click ids. */
    private static function pageParams($params) {
        if (!is_array($params) || !$params) {
            return $params;
        }
        foreach (self::CLICK_ID_PARAMS as $name) {
            unset($params[$name]);
        }
        return $params;
    }

    /**
     * Whether the request carries campaign tags (utm_source and the like, or
     * the site's short forms). The visit they describe is recorded when the
     * page is built (save_visitor_event()), so such a request is always built:
     * never served from a copy, never saved as one, and never written down.
     */
    public static function carriesCampaign($params): bool {
        if (!is_array($params)) {
            return false;
        }
        foreach ($params as $name => $value) {
            $name = strtolower((string)$name);
            if (strncmp($name, 'utm_', 4) === 0 || in_array($name, self::CAMPAIGN_SHORT_PARAMS, true)) {
                return true;
            }
        }
        return false;
    }

    /** The headers an entry's page was built with, or null when none were recorded. */
    private static function entryHeaders(array $index, array $entry): ?array {
        if (isset($entry['headers']) && is_array($entry['headers'])) {
            return $entry['headers'];   // an entry saved before sets were shared
        }
        $id = $entry['headers_id'] ?? null;
        if (is_string($id) && isset($index[self::HEADERS_KEY][$id]) && is_array($index[self::HEADERS_KEY][$id])) {
            return $index[self::HEADERS_KEY][$id];
        }
        return null;
    }

    /**
     * The index as it is written: every entry names its header set, a set no
     * entry names is dropped, and an entry still carrying its own headers
     * (saved before sets were shared) is moved onto a set.
     */
    private static function compactIndex(array $index): array {
        $sets = (isset($index[self::HEADERS_KEY]) && is_array($index[self::HEADERS_KEY])) ? $index[self::HEADERS_KEY] : array();
        $used = array();
        foreach ($index as $key => $entry) {
            if ($key === self::CONFIG_KEY || $key === self::HEADERS_KEY || !is_array($entry)) {
                continue;
            }
            if (isset($entry['headers']) && is_array($entry['headers'])) {
                $lines = array_values(array_map('strval', $entry['headers']));
                $id = substr(hash('sha256', implode("\n", $lines)), 0, 16);
                $sets[$id] = $lines;
                unset($index[$key]['headers']);
                $index[$key]['headers_id'] = $id;
                $used[$id] = true;
            } elseif (isset($entry['headers_id']) && is_string($entry['headers_id'])) {
                $used[$entry['headers_id']] = true;
            }
        }
        unset($index[self::HEADERS_KEY]);
        $sets = array_intersect_key($sets, $used);
        if ($sets) {
            $index[self::HEADERS_KEY] = $sets;
        }
        return $index;
    }

    /**
     * Change the index: $change is handed the index as it is on disk now and
     * returns it changed, or null to leave it alone. The read, the change and
     * the write happen under one lock, so a request never writes back a copy
     * it read before another request's change and loses that change with it.
     * Where the lock file cannot be opened at all the change is made without
     * it, as every change once was. The flushes that empty this directory
     * (utils/upgrade.php, reconcile_site.sh) leave the lock file in place: one
     * removed while held would let the next request lock a new file beside it.
     */
    private static function changeIndex(callable $change): void {
        self::init();
        if (self::$cache_dir === null || self::indexUnavailable()) {
            return;
        }
        $lock_path = self::$cache_dir . '.index.lock';
        $is_new = !file_exists($lock_path);
        $lock = @fopen($lock_path, 'c');
        if ($lock === false) {
            // One this process may not write (left by a root run) locks as well.
            $lock = @fopen($lock_path, 'r');
        }
        if ($lock !== false) {
            if ($is_new) {
                self::ownLikeCacheDir($lock_path, 0664);
            }
            @flock($lock, LOCK_EX);
        }
        try {
            self::$index = null;
            $changed = $change(self::loadIndex());
            if (is_array($changed)) {
                self::$index = self::compactIndex($changed);
                self::saveIndex();
            }
        } finally {
            if ($lock !== false) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** Logged once per process when the index cannot be read. */
    private static $unreadable_logged = false;

    /**
     * Point the cache at a directory of a test's choosing (null: back to the
     * site's). Tests only: every static is reset, so nothing a test wrote is
     * read back by the next one.
     */
    public static function setCacheDirForTests(?string $dir): void {
        self::$index = null;
        self::$skip_request = false;
        self::$unreadable_logged = false;
        if ($dir === null) {
            self::$cache_dir = null;
            self::$index_path = null;
            return;
        }
        self::$cache_dir = rtrim($dir, '/') . '/';
        self::$index_path = self::$cache_dir . 'index.json';
        if (!is_dir(self::$cache_dir)) {
            @mkdir(self::$cache_dir, 0775, true);
        }
    }

    /**
     * Initialize cache paths (called once)
     */
    private static function init() {
        if (self::$cache_dir === null) {
            self::$cache_dir = PathHelper::getSiteRoot() . '/cache/static_pages/';
            self::$index_path = self::$cache_dir . 'index.json';

            // Create cache directory if it doesn't exist
            if (!is_dir(self::$cache_dir)) {
                // Use recursive creation with proper error handling
                // The 'true' parameter creates parent directories as needed
                // Use 0775 to give group write permissions
                if (!@mkdir(self::$cache_dir, 0775, true)) {
                    // Check if directory was created by another process (race condition)
                    if (!is_dir(self::$cache_dir)) {
                        error_log("StaticPageCache: Failed to create cache directory: " . self::$cache_dir . " - " . error_get_last()['message']);
                        self::$cache_dir = null; // Disable caching
                        return;
                    }
                }

                // Ensure proper permissions (775 = rwxrwxr-x)
                @chmod(self::$cache_dir, 0775);

                // Log successful creation
                error_log("StaticPageCache: Successfully created cache directory: " . self::$cache_dir);
            }

            // Auto-fix permissions if directory is not writable by group
            if (!is_writable(self::$cache_dir)) {
                // Try to fix permissions - use 775 for directories (group needs write)
                @chmod(self::$cache_dir, 0775);

                // If still not writable, log and continue without caching
                if (!is_writable(self::$cache_dir)) {
                    error_log("StaticPageCache: Cache directory not writable, caching disabled: " . self::$cache_dir);
                    self::$cache_dir = null; // Disable caching
                    return;
                }
            }
        }
    }

    /**
     * Load the cache index from disk
     */
    private static function loadIndex() {
        self::init();

        // If cache directory couldn't be initialized, return disabled config
        if (self::$cache_dir === null) {
            return [self::CONFIG_KEY => ['enabled' => false]];
        }

        if (self::$index === null) {
            if (file_exists(self::$index_path)) {
                // An index the pool cannot open (written by root and never
                // re-owned) turns the cache off for this request, said once in
                // the log rather than as a warning on every page.
                if (!is_readable(self::$index_path)) {
                    if (!self::$unreadable_logged) {
                        self::$unreadable_logged = true;
                        error_log('StaticPageCache: ' . self::$index_path . ' is not readable by this process; '
                            . 'the static page cache is off until it is (fix_permissions.sh re-owns cache/)');
                    }
                    return [self::CONFIG_KEY => ['enabled' => false]];
                }
                $content = file_get_contents(self::$index_path);
                $decoded = json_decode((string)$content, true);
                self::$index = is_array($decoded) ? $decoded : [self::CONFIG_KEY => ['enabled' => true]];
            } else {
                self::$index = [self::CONFIG_KEY => ['enabled' => true]];
            }
            self::$index = self::migrateLegacyConfig(self::$index);
        }
        return self::$index;
    }

    /**
     * Move an older index's config from `_config` to CONFIG_KEY. `_config` is
     * also the key a request for /_config produces, so an entry there that
     * carries a page status is a page entry and is left where it is; only a
     * config-shaped one (no status, an `enabled` flag) moves, and only when
     * nothing lives under CONFIG_KEY yet.
     */
    private static function migrateLegacyConfig(array $index): array {
        if (isset($index[self::LEGACY_CONFIG_KEY]) && is_array($index[self::LEGACY_CONFIG_KEY])
                && !isset($index[self::LEGACY_CONFIG_KEY]['status'])) {
            if (!isset($index[self::CONFIG_KEY])) {
                $index[self::CONFIG_KEY] = ['enabled' => (bool)($index[self::LEGACY_CONFIG_KEY]['enabled'] ?? true)];
            }
            unset($index[self::LEGACY_CONFIG_KEY]);
        }
        if (!isset($index[self::CONFIG_KEY]) || !is_array($index[self::CONFIG_KEY])) {
            $index[self::CONFIG_KEY] = ['enabled' => true];
        }
        return $index;
    }

    /**
     * True when the index exists and this process cannot read it. Nothing is
     * written while that holds: a save would replace the index the pool owns
     * with one built from the "off for this request" placeholder, and turn
     * the cache off for good.
     */
    private static function indexUnavailable(): bool {
        return self::$index_path !== null && file_exists(self::$index_path) && !is_readable(self::$index_path);
    }

    /** Whether the cache is switched on, read from the index's config entry. */
    private static function configEnabled(array $index): bool {
        return (bool)($index[self::CONFIG_KEY]['enabled'] ?? false);
    }

    /**
     * A request with an array query parameter (?a[]=1) is never served from or
     * written to the cache: the key cannot carry the value, so two such requests
     * would share one file. A page asked for that way is a filter or a search,
     * and a miss is the safe answer.
     */
    /** The most index entries (copies or never-cache marks) query strings may make for one path. */
    const MAX_QUERY_COPIES = 200;

    /**
     * Whether this request would be a new entry past its path's cap. Every
     * made-up query string (?x=1, ?x=2, ...) is otherwise one more file and
     * one more index entry, and the index is rewritten whole on every save.
     * A request with no query, and one whose entry exists already, is never
     * held back.
     */
    private static function queryCopiesFull($url, $params): bool {
        if (empty($params)) {
            return false;
        }
        $index = self::loadIndex();
        if (isset($index[self::generateCacheKey($url, $params)])) {
            return false;
        }
        return self::countPath(self::splitAddress((string)$url)[0]) >= self::MAX_QUERY_COPIES;
    }

    /**
     * The path and the query string of an address, whole or from its first
     * slash. Not parse_url(): that gives up on a path that ends in a colon and
     * digits (/schedule/10:30), which then reads as the homepage.
     *
     * @return string[] [path, query string]
     */
    public static function splitAddress(string $address): array {
        $address = (string)preg_replace('~^(?:[a-z][a-z0-9+.\-]*:)?//[^/?#]*~i', '', $address);
        $parts = explode('?', explode('#', $address, 2)[0], 2);
        return array($parts[0] === '' ? '/' : $parts[0], $parts[1] ?? '');
    }

    private static function hasArrayParam($params): bool {
        if (!is_array($params)) {
            return false;
        }
        foreach ($params as $value) {
            if (is_array($value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Files this class writes belong to the cache's owner. Under a root process
     * (an agent-run upgrade's cache clear, a CLI run) a file would otherwise be
     * root's, and the pool could not open it: the cache would be silently off
     * on that node until the next permissions pass.
     */
    private static function ownLikeCacheDir(string $path, int $mode): void {
        @chmod($path, $mode);
        $gid = @filegroup(self::$cache_dir);
        if ($gid !== false && $gid !== 0) {
            // Any process may give the file to a group it belongs to (a
            // developer's CLI run is in the web group); root may give it to any.
            @chgrp($path, $gid);
        }
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $uid = @fileowner(self::$cache_dir);
            if ($uid !== false && $uid !== 0) {
                @chown($path, $uid);
            }
        }
    }

    /**
     * A temporary name beside $path that belongs to this write alone. The
     * rename onto $path is what makes a write atomic, and it only is when no
     * other writer can be holding the same temporary. Ends in .tmp, which is
     * how a listing of the cache leaves temporaries out.
     */
    private static function tempName($path) {
        return $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
    }

    /**
     * Save the cache index to disk (atomic operation)
     */
    private static function saveIndex() {
        self::init();

        // If cache directory couldn't be initialized, skip saving
        if (self::$cache_dir === null || self::indexUnavailable()) {
            return;
        }

        if (self::$index !== null) {
            $temp = self::tempName(self::$index_path);
            $json = json_encode(self::$index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new Exception("Failed to encode cache index to JSON");
            }

            if (@file_put_contents($temp, $json, LOCK_EX) === false) {
                throw new Exception("Failed to write cache index to temp file: " . $temp);
            }

            if (!@rename($temp, self::$index_path)) {
                @unlink($temp); // Clean up temp file
                throw new Exception("Failed to update cache index file: " . self::$index_path);
            }
            self::ownLikeCacheDir(self::$index_path, 0664);
        }
    }

    /**
     * Generate a cache key from URL and parameters
     * Uses simple, Apache-friendly filenames instead of hashes
     */
    private static function generateCacheKey($url, $params) {
        $params = self::pageParams($params);
        // Handle root path
        if ($url === '/' || $url === '') {
            $safe_name = 'index';
        } else {
            // Remove leading/trailing slashes and replace path separators
            $path = trim($url, '/');
            // Replace slashes with underscores for filesystem safety
            $safe_name = str_replace('/', '_', $path);
            // Replace other problematic characters
            $safe_name = preg_replace('/[^a-zA-Z0-9_\-]/', '-', $safe_name);
            // Replacing can make two paths one name (/a/b and /a_b, /a.b and
            // /a-b); the real path's hash keeps them apart. A path of letters,
            // digits, hyphens and slashes maps to a name nothing else maps to.
            if (preg_match('/[^a-zA-Z0-9\-\/]/', $path)) {
                // Joined with a dot, which no plain name holds, so no other
                // path can spell this key.
                $safe_name .= '.' . substr(hash('sha256', $path), 0, 12);
            }
        }

        // Handle query parameters if present
        if (!empty($params)) {
            // Sort for consistency
            ksort($params);
            // Build parameter string
            $param_parts = [];
            $changed = false;
            foreach ($params as $key => $value) {
                // Sanitize parameter names and values
                $raw_value = is_scalar($value) ? (string)$value : '';
                $safe_key = preg_replace('/[^a-zA-Z0-9]/', '', (string)$key);
                $safe_value = preg_replace('/[^a-zA-Z0-9]/', '', $raw_value);
                $changed = $changed || $safe_key !== (string)$key || $safe_value !== $raw_value;
                $param_parts[] = $safe_key . '-' . $safe_value;
            }
            $safe_name .= '__' . implode('_', $param_parts);
            // Stripping can make two queries one name (?id=1-2 and ?id=12);
            // the real query's hash keeps them apart.
            if ($changed) {
                $safe_name .= '_' . substr(hash('sha256', http_build_query($params)), 0, 12);
            }
        }

        // Truncate if too long (filesystem limit is usually 255 chars)
        // Leave room for .html extension
        if (strlen($safe_name) > 200) {
            // For very long URLs, fall back to hash just for those
            $safe_name = substr($safe_name, 0, 150) . '_' . substr(hash('sha256', $url . '?' . http_build_query($params)), 0, 16);
        }

        return $safe_name;
    }

    /**
     * Whether a request path is categorically excluded from the page cache
     * (dynamic/personalized pages). Each pattern excludes the bare path AND
     * everything under it. Enforced on both the store side (shouldCache) and
     * the serve side (checkCache), so an entry cached before a path joined
     * this list can never be served. A plugin's page that is one visitor's
     * own (a cart) says so on its route instead ('static_cache' => false).
     */
    public static function isExcludedPath($request_path) {
        $excluded_patterns = [
            '/login',
            '/logout',
            '/register',
            '/reset-password',
            // The steps of a sign-in or a password reset. A visitor halfway
            // through one is not signed in, so nothing else keeps these pages
            // out of the cache, and each renders that visitor's own pending
            // state: which second factors their account holds, the reset their
            // emailed link opened. One copy served to the next visitor offers
            // them the wrong factors, and can leave them no way to finish.
            '/verify-totp',
            '/profile/verify-stepup',
            '/password-reset-1',
            '/password-reset-2',
            '/password-reset-2fa',
            '/password-reset-totp',
            '/password-set',
            '/recovery-verify',
            '/verify-email',
            // A copy's key page shows the request this machine's agent has
            // staged, which comes and goes with no edit to the site. One
            // saved a moment before the agent asked says "not waiting" to
            // every later visit, and the copy waits for a key nobody can give.
            '/copy-key',
            '/ajax',
            '/api',
            '/admin',
            '/utils',
            '/test',
            '/account',
            '/profile',
            // File bytes, not pages. A signed upload URL carries its own
            // signature and expiry, so every request for the same file is a
            // different URL: nothing can ever hit, and each miss stores another
            // copy of the file plus another index entry. One soak rig reached
            // 59,977 cached downloads, a 1.6 GB cache and a 27 MB index that
            // exhausted PHP's memory limit on every write -- which is served to
            // the client as a 500 on the file it was trying to fetch.
            '/uploads',
            '/files',
            '/media'
        ];
        foreach ($excluded_patterns as $pattern) {
            if ($request_path === $pattern || strpos($request_path, $pattern . '/') === 0) {
                return true;
            }
        }
        // A plugin's admin page at the plugin's own address,
        // /{plugin}/admin/{page}: the same file /admin/{plugin}/{page} serves,
        // and as little a page for everyone. Any segment named admin below the
        // first counts, so no spelling of the address keeps a saved copy.
        foreach (array_slice(explode('/', trim((string)$request_path, '/')), 1) as $segment) {
            if (strtolower(rawurldecode($segment)) === 'admin') {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if a URL is cached and return the file path if it exists
     * @return string|false Returns file path if cached, 'nostatic' if marked non-cacheable, or false if not cached
     */
    public static function checkCache($url, $params = []) {
        self::init();

        // If cache directory couldn't be initialized, disable caching
        if (self::$cache_dir === null) {
            return 'nostatic';
        }

        $index = self::loadIndex();

        // Check if caching is enabled
        if (!self::configEnabled($index)) {
            return 'nostatic';
        }

        if (self::hasArrayParam($params) || self::carriesCampaign($params)) {
            return 'nostatic';
        }

        $hash = self::generateCacheKey($url, $params);

        // Serve-side exclusion: an excluded path must never be served from
        // cache even when an entry exists — entries created before a path
        // joined the exclusion list (or under an older matching rule) would
        // otherwise keep serving one visitor's session-state HTML to everyone.
        // Drop any such stale entry so the index self-heals on every deploy.
        if (self::isExcludedPath($url)) {
            if (isset($index[$hash]) && !self::isAdminMark($index[$hash])) {
                self::invalidateUrl($url, $params);
            }
            return 'nostatic';
        }

        // Check index status
        if (isset($index[$hash]) && is_array($index[$hash])) {
            $entry = $index[$hash];
            $status = $entry['status'] ?? '';

            if ($status === 'nostatic') {
                return 'nostatic';
            }
            if ($status === 'cached') {
                // Determine file extension from index or guess from URL
                $extension = isset($entry['extension']) ? $entry['extension'] : '.html';
                $cache_file = self::$cache_dir . $hash . $extension;

                // Verify file still exists and return path
                if (file_exists($cache_file)) {
                    return $cache_file;
                }
                // File missing, update index
                self::changeIndex(function (array $index) use ($hash) {
                    if (!isset($index[$hash]) || self::isAdminMark($index[$hash])) {
                        return null;
                    }
                    unset($index[$hash]);
                    return $index;
                });
            }
        }

        return false;  // Not cached
    }

    /**
     * The response headers a cached page must carry again when it is served:
     * the ones PublicPageBase::send_transport_headers() sets. A cache hit is
     * answered before any page object exists, so these are recorded with the
     * page when it is saved and sent again from the index (serve()).
     * Strict-Transport-Security is not one: it depends on how this request
     * arrived, so the site's value is recorded ('hsts') and serve() sends it
     * to a request that came over HTTPS.
     */
    const TRANSPORT_HEADERS = [
        'content-security-policy',
        'content-security-policy-report-only',
        'x-content-type-options',
        'x-permitted-cross-domain-policies',
        'x-frame-options',
        'referrer-policy',
    ];

    /**
     * What this response has said about transport so far, as createCache()
     * records it: the TRANSPORT_HEADERS lines already sent, whether the
     * site redirects plain HTTP to HTTPS (a page built under that mode must
     * never be served from the cache over plain HTTP, which the full page
     * would have redirected).
     *
     * 'hsts' is the Strict-Transport-Security value the site sends over
     * HTTPS ('' for none), whichever way this request arrived.
     *
     * @return array{headers: string[], https_redirect: bool, hsts: string}
     */
    public static function currentTransport(): array {
        $headers = array();
        foreach (headers_list() as $line) {
            $name = strtolower(trim(strtok($line, ':')));
            if (in_array($name, self::TRANSPORT_HEADERS, true)) {
                $headers[] = $line;
            }
        }
        $settings = class_exists('Globalvars', false) ? Globalvars::get_instance() : null;
        $mode = $settings ? $settings->get_setting('protocol_mode', false, true) : null;
        return array(
            'headers' => $headers,
            'https_redirect' => ($mode === 'https_redirect'),
            'hsts' => $settings ? LibraryFunctions::hsts_policy($settings) : '',
        );
    }

    /**
     * Answer this request from a cached file, with the headers the page was
     * built with. Returns false, having sent nothing, when the page must be
     * built instead: an entry saved before headers or the site's HSTS value
     * were recorded (it is dropped, so the build replaces it), or a plain-HTTP
     * visit to a site that redirects to HTTPS. No setting is read here: a
     * cached page is answered without the database.
     */
    public static function serve(string $cache_file, $url, $params = []): bool {
        $entry = self::getCacheMetadata($url, $params);
        if (!$entry || !isset($entry['headers']) || !is_array($entry['headers']) || !isset($entry['hsts'])) {
            self::invalidateUrl($url, $params);
            return false;
        }
        $secure = LibraryFunctions::isSecure();
        if (!empty($entry['https_redirect']) && !$secure) {
            return false;
        }
        // The copy can go between the look and the read (a refresh, a mark): the
        // page is built then, never answered empty.
        $body = @file_get_contents($cache_file);
        if ($body === false) {
            return false;
        }
        $headers = array_map('strval', $entry['headers']);
        $sent = array();
        foreach ($headers as $line) {
            $name = strtolower(trim(strtok($line, ':')));
            if (in_array($name, self::TRANSPORT_HEADERS, true)) {
                // The first of a name takes the place of what the router already
                // sent; the next is added: two CSP headers are two policies.
                header($line, !isset($sent[$name]));
                $sent[$name] = true;
            }
        }
        if ($secure && (string)$entry['hsts'] !== '') {
            header('Strict-Transport-Security: ' . $entry['hsts']);
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Cache: HIT');
        header('X-Cache-Created: ' . gmdate('c', $entry['time']));
        header('X-Cache-Age: ' . (time() - $entry['time']));
        header('Content-Length: ' . strlen($body));
        echo $body;
        return true;
    }

    /**
     * Create a cache file for a URL
     *
     * @param array|null $transport what currentTransport() returns; null reads
     *                              it from this response (tests pass their own)
     */
    public static function createCache($url, $params, $content, ?array $transport = null) {
        if (self::$skip_request) {
            return false;
        }
        self::init();

        // If cache directory couldn't be initialized, skip caching
        if (self::$cache_dir === null || self::indexUnavailable()) {
            return false;
        }
        if (self::hasArrayParam($params) || self::carriesCampaign($params) || self::carriesClickId($params)
                || self::askedByAnotherAddress($url) || self::queryCopiesFull($url, $params)) {
            return false;
        }

        if ($transport === null) {
            $transport = self::currentTransport();
        }

        $hash = self::generateCacheKey($url, $params);
        $url_with_params = $url;
        if (!empty($params)) {
            $url_with_params .= '?' . http_build_query($params);
        }

        // Determine appropriate file extension based on URL
        $extension = '.html'; // Default to HTML
        if (preg_match('/\.([a-z0-9]+)$/i', $url, $matches)) {
            $url_extension = strtolower($matches[1]);
            // Only use specific extensions we want to cache
            if (in_array($url_extension, ['txt', 'xml', 'json'])) {
                $extension = '.' . $url_extension;
            }
        }

        $file = self::$cache_dir . $hash . $extension;

        // Determine if this is HTML content that should get debug comments
        $is_html = ($extension === '.html' &&
                   (stripos(trim($content), '<!DOCTYPE') === 0 ||
                    stripos(trim($content), '<html') === 0 ||
                    (stripos(trim($content), '<!--') === 0 && stripos($content, '<html') !== false)));

        if ($is_html) {
            // HTML content - add debug comment
            // Trim any leading whitespace/newlines before the DOCTYPE
            $content = ltrim($content);

            // Insert comment after <head> tag for best compatibility
            // The URL is the visitor's, decoded: escaped so no "-->" or "--!>"
            // in it can close the comment.
            $comment_url = htmlspecialchars($url_with_params, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $comment = "\n    <!-- Cached: {$comment_url} | Created: " . gmdate('c') . " -->";

            // Try to insert after <head> tag
            if (preg_match('/(<head[^>]*>)/i', $content, $matches, PREG_OFFSET_CAPTURE)) {
                // Insert comment right after <head> tag
                $head_pos = $matches[0][1] + strlen($matches[0][0]);
                $content_with_comment = substr($content, 0, $head_pos) . $comment . substr($content, $head_pos);
            } else {
                // Fallback: if no <head> found, don't add comment at all to avoid breaking HTML
                $content_with_comment = $content;
            }
        } else {
            // Non-HTML content - preserve exactly as-is
            $content_with_comment = $content;
        }

        // Atomic write
        $temp = self::tempName($file);
        if (@file_put_contents($temp, $content_with_comment, LOCK_EX) === false) {
            // Non-fatal - just log and continue without caching
            error_log("StaticPageCache: Failed to write cache file: " . $temp);
            return false;
        }

        if (!@rename($temp, $file)) {
            @unlink($temp); // Clean up temp file
            error_log("StaticPageCache: Failed to rename cache file: " . $temp . " to " . $file);
            return false;
        }
        self::ownLikeCacheDir($file, 0664);

        // Update index
        try {
            // Stored under its key; compactIndex() moves the headers onto
            // the set the site's other pages share.
            $entry = [
                'status' => 'cached',
                'url' => $url_with_params,
                'time' => time(),
                'extension' => $extension,
                'headers' => array_values(array_map('strval', (array)($transport['headers'] ?? array()))),
                'https_redirect' => !empty($transport['https_redirect']),
                'hsts' => (string)($transport['hsts'] ?? ''),
            ];
            $kept_out = false;
            self::changeIndex(function (array $index) use ($hash, $entry, &$kept_out) {
                // A person marked the page while this copy was being built.
                if (self::isAdminMark($index[$hash] ?? null)) {
                    $kept_out = true;
                    self::deleteSavedPage($hash, $entry);
                    return null;
                }
                $index[$hash] = $entry;
                return $index;
            });
            if ($kept_out) {
                return false;
            }
        } catch (Exception $e) {
            // Index update failed, but cache file exists - non-fatal
            error_log("StaticPageCache: Index update failed: " . $e->getMessage());
        }

        return true;
    }

    /**
     * Check if URL should be completely ignored (spam/malicious)
     * Returns true for URLs that should not be cached OR tracked
     */
    /** Set by skipThisRequest(): this response is neither cached nor recorded. */
    private static $skip_request = false;

    /**
     * This response must not be cached, and must not leave an index entry
     * either — for pages whose every query string is a different page (search).
     * Routes ask for it with 'static_cache' => false; a view may call it itself.
     */
    public static function skipThisRequest(): void {
        self::$skip_request = true;
    }

    public static function shouldIgnore($request_path = '', $params = []) {
        if (self::$skip_request) {
            return true;
        }
        // Permanently uncacheable by its nature: an excluded path, or a link
        // signed for one recipient. Ignoring means not even writing down the
        // decision, and that distinction is the whole point here.
        //
        // `markAsNostatic` records a verdict against the exact URL, so a URL
        // that is never requested twice leaves an entry nothing will ever read.
        // Signed download links are all unique, and the index is rewritten in
        // full on every save -- so each download made the next one slower until
        // `json_encode` needed 27 MB, blew PHP's memory limit, and every file
        // request started answering 500. Sixty thousand entries, and not one of
        // them could ever have been useful.
        if (self::isExcludedPath($request_path)) {
            return true;
        }
        // A campaign-tagged request is always built (carriesCampaign()), and
        // one carrying a click id never makes the copy (carriesClickId()): no
        // verdict about either is worth keeping. Nor one about another spelling
        // of the address (askedByAnotherAddress()).
        if (self::carriesCampaign($params) || self::carriesClickId($params) || self::askedByAnotherAddress($request_path)) {
            return true;
        }
        if (isset($params['sig']) || isset($params['signature'])
            || isset($params['expires']) || isset($params['token'])) {
            return true;
        }

        // Check User-Agent for obvious spam/bots
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (empty($user_agent)) {
            return true; // No User-Agent = likely automated spam
        }

        $blocked_user_agents = [
            'phpstorm', 'xdebug', 'postman', 'insomnia',
            'nmap', 'nikto', 'sqlmap', 'dirb', 'gobuster', 'wfuzz',
            'bot', 'crawler', 'spider', 'scraper',
            'curl', 'wget', 'python-requests', 'libwww-perl'
        ];

        $user_agent_lower = strtolower($user_agent);
        foreach ($blocked_user_agents as $blocked) {
            if (strpos($user_agent_lower, $blocked) !== false) {
                return true;
            }
        }

        // Check for sensitive keywords in path
        $sensitive_keywords = ['phpinfo', 'phpmyadmin', 'adminer', 'wp-admin', 'wp-includes'];
        foreach ($sensitive_keywords as $keyword) {
            if (strpos(strtolower($request_path), $keyword) !== false) {
                return true;
            }
        }

        // Check for spam/malicious query parameters
        if (!empty($params)) {
            $spam_params = [
                'xdebug_session_start', 'xdebug_session_stop', 'xdebug_profile',
                'phpinfo', 'phpmyadmin', 'adminer', 'wp-admin', 'wp-includes',
                'union', 'select', 'insert', 'delete', 'drop', 'exec',
                'test', 'debug', 'admin', 'login', 'pass', 'passwd', 'password',
                'bot', 'crawler', 'spider', 'scan',
                '%3c', '%3e', '%22', '%27', 'script', 'alert', 'onload'
            ];

            foreach ($params as $key => $value) {
                $key_lower = strtolower($key);
                $value_lower = strtolower(is_array($value) ? implode(',', $value) : (string)$value);

                foreach ($spam_params as $spam) {
                    if (strpos($key_lower, $spam) !== false || strpos($value_lower, $spam) !== false) {
                        return true;
                    }
                }

                // Check for suspicious values
                if (strlen($value) > 100 ||
                    preg_match('/[<>"\']/', $value) ||
                    preg_match('/%[0-9a-f]{2}/i', $value)) {
                    return true;
                }
            }
        }

        return false; // Not spam - process normally
    }

    /**
     * Check if current response should be cached
     * @param bool $detailed If true, returns array with detailed results instead of boolean
     */
    public static function shouldCache($request_path = '', $params = [], $content = '', $detailed = false) {
        $reasons = [];
        $passed = true;
        if (self::$skip_request && !$detailed) {
            return false;
        }
        // 1. Check HTTP status - only cache successful responses
        $response_code = http_response_code();
        // If no response code has been set, assume 200 (PHP's default)
        if ($response_code === false) {
            $response_code = 200;
        }
        if ($response_code !== 200) {
            if ($detailed) {
                $reasons[] = "❌ HTTP status code is $response_code (must be 200)";
                $passed = false;
            } else {
                return false;
            }
        } else if ($detailed) {
            $reasons[] = '✅ HTTP status code is 200';
        }

        // 2. Check excluded URL patterns (truly dynamic/personalized pages).
        if (self::isExcludedPath($request_path)) {
            if ($detailed) {
                $reasons[] = "❌ Path matches an excluded pattern";
                $passed = false;
            } else {
                return false;
            }
        } else if ($detailed) {
            $reasons[] = '✅ Path does not match any excluded patterns';
        }

        // 3. Check for sensitive keywords anywhere in the URL path
        $sensitive_keywords = ['phpinfo', 'phpmyadmin', 'adminer', 'wp-admin', 'wp-includes'];
        $keyword_found = false;
        foreach ($sensitive_keywords as $keyword) {
            if (strpos(strtolower($request_path), $keyword) !== false) {
                if ($detailed) {
                    $reasons[] = "❌ Path contains sensitive keyword: $keyword";
                    $passed = false;
                    $keyword_found = true;
                    break;
                } else {
                    return false;
                }
            }
        }
        if ($detailed && !$keyword_found) {
            $reasons[] = '✅ Path does not contain sensitive keywords';
        }

        // 3b. Never cache a URL that is signed for one recipient.
        //
        // `sig` plus `expires` is a link minted for one person and one moment.
        // Caching it is wasted work by construction -- the signature differs on
        // every issue, so a second request never matches the first -- and it
        // puts a private file's bytes in a shared cache, which is not a place
        // they belong however hard the key is to guess.
        $signed = isset($params['sig']) || isset($params['signature'])
            || isset($params['expires']) || isset($params['token']);
        if ($signed) {
            if ($detailed) {
                $reasons[] = '❌ URL is signed or expiring (one recipient, one moment)';
                $passed = false;
            } else {
                return false;
            }
        } else if ($detailed) {
            $reasons[] = '✅ URL carries no signature or expiry';
        }

        // 4. Check User-Agent for bots and development tools
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

        // Don't cache requests from suspicious/development User-Agents
        $blocked_user_agents = [
            // Development tools
            'phpstorm', 'xdebug', 'postman', 'insomnia',
            // Security scanners
            'nmap', 'nikto', 'sqlmap', 'dirb', 'gobuster', 'wfuzz',
            // Generic bots (legitimate crawlers usually identify themselves properly)
            'bot', 'crawler', 'spider', 'scraper',
            // Suspicious patterns
            'curl', 'wget', 'python-requests', 'libwww-perl'
        ];

        $user_agent_lower = strtolower($user_agent);
        $user_agent_blocked = false;
        foreach ($blocked_user_agents as $blocked) {
            if (strpos($user_agent_lower, $blocked) !== false) {
                if ($detailed) {
                    $reasons[] = "❌ User-Agent contains blocked pattern: $blocked";
                    $passed = false;
                    $user_agent_blocked = true;
                    break;
                } else {
                    return false;
                }
            }
        }

        // Don't cache requests with no User-Agent (often automated)
        if (empty($user_agent)) {
            if ($detailed) {
                $reasons[] = '❌ User-Agent is empty (often automated requests)';
                $passed = false;
                $user_agent_blocked = true;
            } else {
                return false;
            }
        }

        if ($detailed && !$user_agent_blocked) {
            $reasons[] = '✅ User-Agent is acceptable';
        }

        // 5. Check for known spam/malicious query parameters
        if (!empty($params)) {
            $spam_params = [
                // XDebug and development
                'xdebug_session_start', 'xdebug_session_stop', 'xdebug_profile',
                // Sensitive system info
                'phpinfo', 'phpmyadmin', 'adminer',
                // WordPress admin areas
                'wp-admin', 'wp-includes',
                // Common injection attempts
                'union', 'select', 'insert', 'delete', 'drop', 'exec',
                // Security scanning
                'test', 'debug', 'admin', 'login', 'pass', 'passwd', 'password',
                // Bot fingerprinting
                'bot', 'crawler', 'spider', 'scan',
                // Suspicious encoded content
                '%3c', '%3e', '%22', '%27', 'script', 'alert', 'onload'
            ];

            $spam_detected = false;
            foreach ($params as $key => $value) {
                $key_lower = strtolower($key);
                $value_lower = strtolower(is_array($value) ? implode(',', $value) : (string)$value);

                // Check parameter names
                foreach ($spam_params as $spam) {
                    if (strpos($key_lower, $spam) !== false || strpos($value_lower, $spam) !== false) {
                        if ($detailed) {
                            $reasons[] = "❌ Query parameter contains spam/malicious pattern: $spam (in $key=$value)";
                            $passed = false;
                            $spam_detected = true;
                            break 2;
                        } else {
                            return false;
                        }
                    }
                }

                // Check for obviously encoded/suspicious values
                if (strlen($value) > 100) {
                    if ($detailed) {
                        $reasons[] = "❌ Query parameter value too long: $key (length: " . strlen($value) . ")";
                        $passed = false;
                        $spam_detected = true;
                        break;
                    } else {
                        return false;
                    }
                }

                if (preg_match('/[<>"\']/', $value)) {
                    if ($detailed) {
                        $reasons[] = "❌ Query parameter contains suspicious characters: $key=$value";
                        $passed = false;
                        $spam_detected = true;
                        break;
                    } else {
                        return false;
                    }
                }

                if (preg_match('/%[0-9a-f]{2}/i', $value)) {
                    if ($detailed) {
                        $reasons[] = "❌ Query parameter contains URL encoding: $key=$value";
                        $passed = false;
                        $spam_detected = true;
                        break;
                    } else {
                        return false;
                    }
                }
            }

            if ($detailed && !$spam_detected) {
                $reasons[] = '✅ Query parameters are acceptable';
            }
        } else if ($detailed) {
            $reasons[] = '✅ No query parameters to check';
        }

        // 6. Check headers for disqualifiers. Cache-Control is not one: PHP's
        // session start sends 'no-store, no-cache, must-revalidate' on every
        // page. A page that must never be cached says so with its route's
        // 'static_cache' => false or skipThisRequest().
        $headers = headers_list();

        foreach ($headers as $header) {
            // Don't cache redirects
            if (stripos($header, 'Location:') === 0) {
                if ($detailed) {
                    $reasons[] = '❌ Response contains a redirect';
                    $passed = false;
                } else {
                    return false;
                }
            }

            // Check if setting NEW cookies (not just passing existing session)
            if (stripos($header, 'Set-Cookie:') === 0) {
                // Check if it's just refreshing existing session vs creating new data.
                // joinery_api_csrf is per-visitor transport like the session cookie
                // itself (the CSRF mirror SessionControl sets so cached pages can
                // call /api/v1) — it never appears in the cached body, so it must
                // not disqualify the page.
                if (strpos($header, 'PHPSESSID') === false
                    && strpos($header, 'joinery_api_csrf=') === false) {
                    // Non-session cookie being set - don't cache
                    if ($detailed) {
                        $cookie_name = trim(substr($header, 11)); // Remove 'Set-Cookie: '
                        $reasons[] = "❌ Response sets non-session cookie: $cookie_name";
                        $passed = false;
                    } else {
                        return false;
                    }
                }
            }

            // Don't cache JSON/XML API responses
            if (stripos($header, 'Content-Type: application/json') === 0) {
                if ($detailed) {
                    $reasons[] = '❌ Content-Type is application/json';
                    $passed = false;
                } else {
                    return false;
                }
            }
            if (stripos($header, 'Content-Type: application/xml') === 0) {
                if ($detailed) {
                    $reasons[] = '❌ Content-Type is application/xml';
                    $passed = false;
                } else {
                    return false;
                }
            }
        }

        // 7. Check if content looks like HTML (headers may not be set yet)
        $is_html = false;

        // Check headers first
        foreach ($headers as $header) {
            if (stripos($header, 'Content-Type: text/html') === 0) {
                $is_html = true;
                break;
            }
        }

        // If no Content-Type header yet, check if content looks like HTML
        if (!$is_html && !empty($content)) {
            $trimmed = trim($content);
            if (stripos($trimmed, '<!DOCTYPE') === 0 ||
                stripos($trimmed, '<html') === 0 ||
                stripos($trimmed, '<!--') === 0 && stripos($trimmed, '<html') !== false) {
                $is_html = true;
            }
        }

        // Check if this is a cacheable file type based on URL extension
        $is_cacheable_file = $is_html; // HTML is always cacheable

        if (!$is_html) {
            // Allow specific file extensions to be cached
            $cacheable_extensions = ['txt', 'xml', 'json'];
            if (preg_match('/\.([a-z0-9]+)$/i', $request_path, $matches)) {
                $url_extension = strtolower($matches[1]);
                if (in_array($url_extension, $cacheable_extensions)) {
                    $is_cacheable_file = true;
                }
            }
            // The extension is the URL's claim, not the body's. A file a user
            // uploaded and called `notes.txt` may hold anything at all, and a
            // NUL byte says plainly that this is not a text page whatever it is
            // named. The rig had 1.6 GB of other people's binary files sitting
            // in a cache meant for public HTML.
            if ($is_cacheable_file && $content !== '' && strpos($content, "\0") !== false) {
                $is_cacheable_file = false;
                if ($detailed) {
                    $reasons[] = '❌ Body contains NUL bytes, so it is not the text page the extension claims';
                }
            }
        }

        if (!$is_cacheable_file) {
            if ($detailed) {
                $reasons[] = '❌ Content is not HTML and not a cacheable file type (.txt, .xml, .json)';
                $passed = false;
            } else {
                return false;
            }
        } else if ($detailed) {
            if ($is_html) {
                $reasons[] = '✅ Content is HTML';
            } else {
                $reasons[] = '✅ Non-HTML content but cacheable file type';
            }
        }

        // 8. Check for CSRF tokens in forms (don't cache protected forms)
        if (!empty($content) && strpos($content, '<form') !== false) {
            // Check for common CSRF token patterns
            if (strpos($content, 'csrf_token') !== false ||
                strpos($content, '_token') !== false ||
                strpos($content, 'authenticity_token') !== false ||
                strpos($content, 'form_token') !== false) {
                if ($detailed) {
                    $reasons[] = '❌ Page contains forms with CSRF tokens';
                    $passed = false;
                } else {
                    return false; // Don't cache pages with CSRF-protected forms
                }
            } else if ($detailed) {
                $reasons[] = '✅ Page contains forms but no CSRF tokens detected';
            }
        } else if ($detailed) {
            $reasons[] = '✅ No forms detected on page';
        }

        // Return results
        if ($detailed) {
            if ($passed) {
                $reasons[] = '✅ All caching criteria met';
            }
            return [
                'cacheable' => $passed,
                'reasons' => $reasons
            ];
        }

        // All checks passed - this is cacheable
        return true;
    }

    /**
     * Whether an index entry is a mark a person set on the Static Cache page.
     * The site's own marks are a verdict on one response, and are dropped and
     * judged again; a person's is an instruction, and stays through every
     * refresh and flush until they delete it (deleteEntry()).
     */
    private static function isAdminMark($entry): bool {
        return is_array($entry) && ($entry['status'] ?? '') === 'nostatic' && ($entry['set_by'] ?? '') === 'admin';
    }

    /** Delete the saved page of an index entry, if there is one. */
    private static function deleteSavedPage(string $hash, $entry): void {
        $file = self::$cache_dir . $hash . (is_array($entry) ? ($entry['extension'] ?? '.html') : '.html');
        if (file_exists($file)) {
            @unlink($file);
        }
    }

    /**
     * Mark a URL as non-cacheable
     *
     * @param bool $by_admin a person asked for it: the mark stays until
     *                       deleteEntry(), and the page's saved copy goes now
     * @return bool false when it was not marked
     */
    public static function markAsNostatic($url, $params = [], bool $by_admin = false) {
        if (self::$skip_request && !$by_admin) {
            return false;   // a never-cached page leaves no index entry
        }
        self::init();

        // If cache directory couldn't be initialized, skip operation
        if (self::$cache_dir === null) {
            return false;
        }

        if (self::hasArrayParam($params) || self::carriesCampaign($params) || self::carriesClickId($params)
                || self::indexUnavailable() || (!$by_admin && self::queryCopiesFull($url, $params))) {
            return false;
        }

        $hash = self::generateCacheKey($url, $params);

        // Store both status and URL info
        $url_with_params = $url;
        if (!empty($params)) {
            $url_with_params .= '?' . http_build_query($params);
        }

        $entry = [
            'status' => 'nostatic',
            'url' => $url_with_params,
            'time' => time()
        ];
        if ($by_admin) {
            $entry['set_by'] = 'admin';
        }
        self::changeIndex(function (array $index) use ($hash, $entry, $by_admin) {
            if ($by_admin) {
                self::deleteSavedPage($hash, $index[$hash] ?? null);
            } elseif (self::isAdminMark($index[$hash] ?? null)) {
                return null;
            }
            $index[$hash] = $entry;
            return $index;
        });
        return true;
    }

    /**
     * Invalidate (delete) a cached URL. A mark a person set stays.
     */
    public static function invalidateUrl($url, $params = []) {
        return self::dropEntry($url, $params, false);
    }

    /**
     * Forget everything the index holds about a URL, a person's mark too: the
     * Static Cache page's Delete.
     */
    public static function deleteEntry($url, $params = []) {
        return self::dropEntry($url, $params, true);
    }

    private static function dropEntry($url, $params, bool $admin_mark_too) {
        self::init();

        // If cache directory couldn't be initialized, skip operation
        if (self::$cache_dir === null) {
            return false;
        }

        $hash = self::generateCacheKey($url, $params);

        self::changeIndex(function (array $index) use ($hash, $admin_mark_too) {
            self::deleteSavedPage($hash, $index[$hash] ?? null);

            // Nothing written down about this URL, or a mark that stays:
            // nothing to rewrite.
            if (!isset($index[$hash]) || (!$admin_mark_too && self::isAdminMark($index[$hash]))) {
                return null;
            }
            unset($index[$hash]);
            return $index;
        });

        return true;
    }

    /**
     * Invalidate every cached copy of a path, whatever its query string — a
     * page's ?page=2 goes stale with its first page. With $with_children, also
     * every path under it ($path . '/...'). A mark a person set stays. Returns
     * how many entries went.
     *
     * invalidateUrl() removes one exact URL; this is for content whose change
     * reaches every variant of its pages.
     */
    public static function invalidatePath($path, $with_children = false) {
        // Inside a sandboxed plugin's fence there is no cache to reach: the
        // site drops the copies, of the plugin's own pages only (SandboxRelay
        // page.refresh), when the fence's runtime defines this.
        if (function_exists('joinery_fence_page_refresh')) {
            return joinery_fence_page_refresh((string)$path, (bool)$with_children);
        }
        return $with_children ? self::invalidatePaths(array(), array($path)) : self::invalidatePaths(array($path), array());
    }

    /**
     * invalidatePath() for several at once, in one pass over the index: every
     * cached copy of each path in $paths, and of each path in $trees together
     * with everything under it.
     *
     * @param string[] $paths
     * @param string[] $trees
     * @return int how many entries went
     */
    public static function invalidatePaths(array $paths, array $trees) {
        self::init();
        if (self::$cache_dir === null || self::indexUnavailable()) {
            return 0;
        }
        // Without capitals and %-codes: a record names its page one way, and a
        // copy is kept under the address as it was asked for. One copy too many
        // costs a rebuild.
        $norm = function ($p) { return strtolower(rawurldecode('/' . trim((string)$p, '/'))); };
        $exact = array();
        foreach ($paths as $p) {
            $exact[$norm($p)] = true;
        }
        $roots = array();
        foreach ($trees as $p) {
            $p = $norm($p);
            $exact[$p] = true;
            $roots[] = rtrim($p, '/') . '/';
        }
        $removed = 0;
        self::changeIndex(function (array $index) use (&$removed, $exact, $roots, $norm) {
        foreach ($index as $hash => $entry) {
            if ($hash === self::CONFIG_KEY || $hash === self::HEADERS_KEY || !is_array($entry) || !isset($entry['url'])
                    || self::isAdminMark($entry)) {
                continue;
            }
            $entry_path = $norm(self::splitAddress((string)$entry['url'])[0]);
            $hit = isset($exact[$entry_path]);
            if (!$hit) {
                foreach ($roots as $root) {
                    if (strpos($entry_path, $root) === 0) {
                        $hit = true;
                        break;
                    }
                }
            }
            if (!$hit) {
                continue;
            }
            self::deleteSavedPage((string)$hash, $entry);
            unset($index[$hash]);
            $removed++;
        }
        return $removed > 0 ? $index : null;
        });
        return $removed;
    }

    /**
     * How many copies of one path (any query string) the index holds. A page
     * whose every query is a new copy stops being cached at a cap of its own
     * (a sandboxed plugin's public page, SandboxPublicPages::MAX_COPIES).
     */
    public static function countPath($path) {
        self::init();
        if (self::$cache_dir === null || self::indexUnavailable()) {
            return 0;
        }
        $path = '/' . trim((string)$path, '/');
        $n = 0;
        foreach (self::loadIndex() as $hash => $entry) {
            if ($hash !== self::CONFIG_KEY && $hash !== self::HEADERS_KEY && is_array($entry) && isset($entry['url'])
                    && '/' . trim(self::splitAddress((string)$entry['url'])[0], '/') === $path) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Return index metadata for a cached URL, or null if not cached
     */
    public static function getCacheMetadata($url, $params = []) {
        self::init();
        if (self::$cache_dir === null) return null;
        $index = self::loadIndex();
        $hash = self::generateCacheKey($url, $params);
        $entry = $index[$hash] ?? null;
        if (is_array($entry) && ($entry['status'] ?? '') === 'cached') {
            // Handed out with its headers in place, wherever the index keeps them.
            $headers = self::entryHeaders($index, $entry);
            unset($entry['headers'], $entry['headers_id']);
            if ($headers !== null) {
                $entry['headers'] = $headers;
            }
            return $entry;
        }
        return null;
    }

    /**
     * Clear all cached files. A mark a person set stays.
     */
    public static function clearAll() {
        self::init();

        // If cache directory couldn't be initialized, return 0
        if (self::$cache_dir === null) {
            return 0;
        }

        // Get all cached files (any extension)
        $cache_files = glob(self::$cache_dir . '*.*');
        // Filter out temp files and index
        $cache_files = array_filter($cache_files, function($file) {
            $basename = basename($file);
            return $basename !== 'index.json' && !str_ends_with($basename, '.tmp');
        });

        $count = 0;
        foreach ($cache_files as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }

        // From the command line (an upgrade, a plugin sync, a CLI run - often
        // root) the index is not rewritten: every entry whose file is gone
        // drops out on the next request that asks for it (checkCache), and the
        // index stays the pool's file. A web request clears the entries too.
        if (php_sapi_name() === 'cli') {
            self::$index = null;
            return $count;
        }

        // Clear index entries except config and the marks a person set
        self::changeIndex(function (array $index) {
            return [self::CONFIG_KEY => ($index[self::CONFIG_KEY] ?? ['enabled' => true])]
                + array_filter($index, [self::class, 'isAdminMark']);
        });

        return $count;
    }

    /**
     * Enable or disable caching
     */
    public static function setEnabled($enabled) {
        self::init();

        // If cache directory couldn't be initialized, skip operation
        if (self::$cache_dir === null) {
            return false;
        }

        self::changeIndex(function (array $index) use ($enabled) {
            $index[self::CONFIG_KEY]['enabled'] = (bool)$enabled;
            return $index;
        });
        return true;
    }

    /**
     * What the index holds, for the Static Cache page: the marks a person set
     * first, since each stays until it is deleted there, then the newest.
     *
     * @return array [['url' =>, 'status' =>, 'by_admin' =>, 'size' =>, 'modified' =>], ...]
     */
    public static function listEntries(): array {
        $entries = array();
        foreach (self::loadIndex() as $hash => $entry) {
            if ($hash === self::CONFIG_KEY || $hash === self::HEADERS_KEY || !is_array($entry) || !isset($entry['status'], $entry['url'])) {
                continue;
            }
            $size = 0;
            if ($entry['status'] === 'cached') {
                $file = self::$cache_dir . $hash . ($entry['extension'] ?? '.html');
                if (!file_exists($file)) {
                    continue;
                }
                $size = (int)filesize($file);
            }
            $entries[] = array(
                'url' => (string)$entry['url'],
                'status' => (string)$entry['status'],
                'by_admin' => self::isAdminMark($entry),
                'size' => $size,
                'modified' => (int)($entry['time'] ?? 0),
            );
        }
        usort($entries, function ($a, $b) {
            return array($b['by_admin'], $b['modified']) <=> array($a['by_admin'], $a['modified']);
        });
        return $entries;
    }

    /**
     * Get cache statistics
     */
    public static function getCacheStats() {
        self::init();

        // If cache directory couldn't be initialized, return disabled stats
        if (self::$cache_dir === null) {
            return [
                'enabled' => false,
                'file_count' => 0,
                'total_size' => 0,
                'total_size_mb' => 0,
                'cached_urls' => 0,
                'nostatic_urls' => 0
            ];
        }

        $files = glob(self::$cache_dir . '*.html');
        $total_size = 0;

        foreach ($files as $file) {
            $total_size += filesize($file);
        }

        $index = self::loadIndex();
        $nostatic_count = 0;
        $cached_count = 0;

        foreach ($index as $key => $value) {
            if ($key === self::CONFIG_KEY || $key === self::HEADERS_KEY) continue;
            $status = is_array($value) ? ($value['status'] ?? '') : $value;
            if ($status === 'nostatic') $nostatic_count++;
            if ($status === 'cached') $cached_count++;
        }

        return [
            'enabled' => self::configEnabled($index),
            'file_count' => count($files),
            'total_size' => $total_size,
            'total_size_mb' => round($total_size / 1048576, 2),
            'cached_urls' => $cached_count,
            'nostatic_urls' => $nostatic_count
        ];
    }

    /**
     * Diagnose why a URL would or wouldn't be cached
     */
    public static function diagnoseCacheability($url, $fetch_content = false) {
        $result = [
            'url' => $url,
            'is_cacheable' => false,
            'reasons' => [],
            'status' => 'not_checked'
        ];

        // Parse URL
        list($path, $query) = self::splitAddress((string)$url);
        parse_str($query, $params);

        // Check if already cached or marked nostatic
        $hash = self::generateCacheKey($path, $params);
        $index = self::loadIndex();

        if (isset($index[$hash]) && is_array($index[$hash])) {
            $entry = $index[$hash];
            if (($entry['status'] ?? '') === 'cached') {
                $result['status'] = 'already_cached';
                $result['cache_file'] = self::$cache_dir . $hash . '.html';
                $result['reasons'][] = '✅ URL is already cached';
                $result['is_cacheable'] = true;
                return $result;
            } elseif (($entry['status'] ?? '') === 'nostatic') {
                $result['status'] = 'marked_nostatic';
                $result['reasons'][] = '❌ URL is marked as non-cacheable (nostatic)';
                return $result;
            }
        }

        // If requested, fetch the content and do full analysis
        if ($fetch_content) {
            // Temporarily store original User-Agent
            $original_user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

            // The URL comes from a live admin request parameter, so this diagnostic
            // fetch — which reads the response body back — goes through
            // SafeHttpClient: without the IP pin a CSRF or reflected-XSS on the admin
            // session could turn it into a read-back probe of an internal host
            // (specs/safe_http_client.md, MIGRATE-NOW). Redirects are followed, every
            // hop re-validated and re-pinned.
            require_once(PathHelper::getIncludePath('includes/SafeHttpClient.php'));
            $client = new SafeHttpClient([
                'allowed_ports'   => [80, 443],
                'allow_redirects' => true,
                'timeout'         => 10,
                'user_agent'      => 'StaticPageCache/1.0 Diagnostic',
            ]);
            try {
                $response = $client->get($url);
            } catch (Throwable $e) {
                $result['reasons'][] = '❌ Failed to fetch URL';
                return $result;
            }
            $http_code = $response->status;
            $content = $response->body;

            // Set up environment to simulate the actual request
            $_SERVER['HTTP_USER_AGENT'] = 'StaticPageCache/1.0 Diagnostic';

            // Set response code for shouldCache() to read
            http_response_code($http_code);

            // Now test using the actual shouldCache() logic with detailed results
            $detailed_result = self::shouldCache($path, $params, $content, true);

            // Restore original User-Agent
            $_SERVER['HTTP_USER_AGENT'] = $original_user_agent;

            $result['is_cacheable'] = $detailed_result['cacheable'];
            $result['reasons'] = $detailed_result['reasons'];
            $result['status'] = $detailed_result['cacheable'] ? 'cacheable' : 'not_cacheable';
        } else {
            // For partial check without fetching content, test what we can with detailed mode
            // We can't test headers/content, but we can test path and parameters
            $partial_result = self::shouldCache($path, $params, '', true);

            $result['is_cacheable'] = $partial_result['cacheable'];
            $result['reasons'] = $partial_result['reasons'];
            $result['reasons'][] = 'ℹ️ Partial check only - some criteria require fetching content';
            $result['status'] = $partial_result['cacheable'] ? 'partial_check' : 'not_cacheable';
        }

        return $result;
    }

    /**
     * Get list of cached URLs (for admin interface)
     */
    public static function getCachedUrls($limit = 100) {
        self::init();

        // If cache directory couldn't be initialized, return empty array
        if (self::$cache_dir === null) {
            return [];
        }

        $urls = [];
        $files = glob(self::$cache_dir . '*.html');

        foreach (array_slice($files, 0, $limit) as $file) {
            // Read first line to get URL from comment
            $handle = fopen($file, 'r');
            $first_line = fgets($handle);
            fclose($handle);

            if (preg_match('/<!-- Cached: (.+?) -->/', $first_line, $matches)) {
                $urls[] = [
                    'url' => $matches[1],
                    'file' => basename($file),
                    'size' => filesize($file),
                    'modified' => filemtime($file)
                ];
            }
        }

        return $urls;
    }

}