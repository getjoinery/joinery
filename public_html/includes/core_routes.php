<?php
/**
 * Core's route table: every address core itself answers, read by serve.php
 * for each request and by AddressSpace (which first segments core holds)
 * without running the router. It returns the table and does nothing else.
 * Route types and options are described in serve.php.
 *
 * It holds one statement, `return [...]`, of literals and closures only:
 * the upgrade preflight includes the incoming release's copy inside the
 * running release's process (AddressSpace::coreWords()), so a top-level
 * call or constant only the new release has would stop the upgrade.
 * tests/integration/plugin_page_addresses_test.php holds it to that.
 *
 * @version 1.4.4 — the page shown at / is a valid page there, a plugin's or a theme's own (indexed, counted as a visit); robots.txt and the SSL probe are never cached.
 * @version 1.4.3 — /profile/conversations and /profile/conversation serve the older pages where the messenger is off.
 * @version 1.4.2 — /tests goes to /tests/, the dashboard's address.
 * @version 1.4.1 — a plugin admin page's file is AdminPageAccess's answer, and its level is asked before it runs.
 * @version 1.4.0 — pages leave for the Joinery Pages plugin; a homepage naming a moved plugin that is not here is the welcome page (pages_plugin spec §4).
 * @version 1.3.0 — the blog leaves for the Joinery Blog plugin; the homepage renders any active plugin's page (blog_plugin spec §3).
 * @version 1.2.0 — /pricing is core's page (TierOfferRegistry); /profile/change-tier is the store's (§11 step 4).
 * @version 1.1.0 — plugin pages leave: store, event_manager, email_lists, bookings and mailbox route their own (§11 step 3).
 * @version 1.0.1 — literals-and-closures note.
 * @version 1.0.0 — the table moved here from serve.php (specs/plugin_page_addresses.md §2.4).
 */

return [
    // Static file routes - ONLY for actual assets (CSS, JS, images, fonts, etc.)
    'static' => [
        '/assets/*' => ['cache' => 43200],  // Global system assets
        // Semantic placeholders for clear segment control
        '/plugins/{plugin}/assets/*' => ['cache' => 43200],
        '/theme/{theme}/assets/*' => ['cache' => 43200],
        '/static_files/*' => ['cache' => 43200, 'exclude_from_cache' => ['.upg.zip']],
        '/favicon.ico' => ['cache' => 43200],
        // The push service worker: at the root so its scope is the whole site;
        // never cached, so a new version reaches browsers on their next check.
        '/service-worker.js' => ['cache' => 0],
        // TEMPORARY: content staging area for copy editing — remove when done
        '/content_staging/*' => ['cache' => 0],
        // REMOVED: '/plugins/ * /includes/*' - All plugins now use /assets/
        // REMOVED: '/includes/*' - No static files should be in /includes/ anymore
        // REMOVED: '/adm/includes/*' - Admin should use proper asset organization
        // REMOVED: '/theme/*' - Too broad, use specific /theme/{theme}/assets/* instead
    ],
    
    // Dynamic routes (unified content + simple routes)
    'dynamic' => [
        // Drive public share links (anonymous-safe; the link is the grant).
        '/s/{token}'           => ['view' => 'views/share', 'check_setting' => 'drive_active'],
        // Drive itself: with Drive off the page is not there (404), as every
        // other Drive URL is, rather than an error page.
        '/drive'                 => ['view' => 'views/drive', 'check_setting' => 'drive_active'],
        // A Drive folder as a zip, streamed as it is built (includes/DriveZip.php).
        '/drive/zip/{folder_id}' => ['handler' => 'includes/drive_zip_route', 'check_setting' => 'drive_active', 'valid_page' => false],
        '/video/{slug}'        => ['view' => 'views/video', 'check_setting' => 'videos_active'],
        // mail_apps: Thunderbird autoconfig, at the two places a mail program
        // looks for it (the plugin answers only for mail domains this site hosts).
        '/mail/config-v1.1.xml'                         => ['view' => 'views/autoconfig', 'plugin' => 'mail_apps'],
        '/.well-known/autoconfig/mail/config-v1.1.xml' => ['view' => 'views/autoconfig', 'plugin' => 'mail_apps'],


        // The plans page: core's, with each tier's offers from the plugin
        // that sells tiers (TierOfferRegistry); 404 while none does.
        '/pricing'     => ['view' => 'views/pricing', 'check_setting' => 'pricing_page'],

        // Joinery-run services — a self-hosted site's owner approves the link
        // between their site and their account here; the site's key travels
        // back in the redirect (specs/services_phase2_platform.md §4).
        '/services/authorize' => ['view' => 'views/services/authorize', 'plugin' => 'server_manager'],

        // Joinery Direct — the instance-to-instance endpoint (docs/joinery_direct.md).
        // A route rather than a service: the box already terminates TLS for its
        // own web traffic, so Direct needs no second stack, no extra certificate
        // and no port to bind, which is what makes it work on shared hosting too.
        // Callers are other instances authenticated by an Ed25519 instance
        // signature, never a session.
        '/.well-known/joinery-direct' => ['view' => 'ajax/joinery_direct'],

        // The Android apps this site vouches for (PasskeyService::androidApps()):
        // without it Android offers an app none of this site's passkeys.
        '/.well-known/assetlinks.json' => ['handler' => 'includes/assetlinks_route', 'valid_page' => false],

        // The answer root asks a site for after it fences the PHP service
        // (PhpSandbox::proof()); not-found to anyone but root's own request.
        '/php_sandbox_proof' => ['handler' => 'includes/php_sandbox_proof_route', 'valid_page' => false],

        // SSL routing probe — serves the one-time token a management node's SSL
        // provisioning job drops in the webroot, proving the domain routes to
        // this installation. Without this route the front controller would 404
        // the file and a Cloudflare-proxied domain could never verify routing.
        // See views/sm_ssl_probe.php.
        '/sm-ssl-probe.txt' => ['view' => 'views/sm_ssl_probe', 'static_cache' => false],

        // Simple view routes (explicit view files)
        // Never cached: the page cache sends what it holds as HTML, and a changed
        // robots.txt must reach a crawler at once.
        '/robots.txt' => ['view' => 'views/robots', 'static_cache' => false],
        '/sitemap.xml' => ['view' => 'views/sitemap'],
        '/manifest.webmanifest' => ['view' => 'views/manifest', 'valid_page' => false],
        '/index' => ['view' => 'views/index'],
        '/register' => ['view' => 'views/register'],
        
        // System routes with placeholders
        '/api/v1/*' => ['view' => 'api/apiv1'],
        '/admin/*' => ['view' => 'adm/{path}', 'min_permission' => 5],
        '/ajax/*' => ['view' => 'ajax/{file}'],
        '/utils/upgrade' => ['view' => 'utils/upgrade'],              // Public API: own auth via plugin activation / CLI
        '/utils/*' => ['view' => 'utils/{file}'],
        '/tests/*' => ['view' => 'tests/{path}', 'min_permission' => 10],
        
        // Optional: Explicit route for views directory access (if needed)
        '/views/*' => ['view' => 'views/{path}'],
        
        // Routes with special features
        '/profile' => ['view' => 'views/profile/profile'],
        // Recurring calendar occurrence edit — must precede the wildcard.
        '/profile/calendar/entry/{parent_id}/occurrence/{occurrence_date}' => ['view' => 'views/profile/calendar'],
        '/profile/calendar/entry/{entry_id}' => ['view' => 'views/profile/calendar'],
        // Device-link approval. Explicit because the path has a segment the
        // /profile/* wildcard would not resolve to a flat view file, and the URL
        // is printed on another screen for the user to type — it has to be the
        // readable one.
        '/profile/devices/link' => ['view' => 'views/profile/devices_link'],
        '/profile/*' => ['view' => 'views/profile/{path}'],
        
        // A page with no placeholder, gate or option needs no route: '/login',
        // '/survey', '/password-set' and the like resolve to views/{name}.php.
        // A plugin's pages are routed by the plugin, at its areas' words.
    ],
    
    // Routes with custom handling (complex logic preserved)
    'custom' => [
        // Admin landing: /admin has no page of its own — the users list is
        // the entry point (permission is enforced by the target page).
        '/admin' => function($params, $settings, $session, $template_directory) {
            header('Location: /admin/admin_users');
            exit;
        },

        // The test dashboard's own address is /tests/ (its links are relative
        // to it); the bare word goes there.
        '/tests' => function($params, $settings, $session, $template_directory) {
            header('Location: /tests/');
            exit;
        },

        // One messaging surface. With the messenger installed AND switched on it
        // IS the member's messages app, so the older thread pages hand off to it
        // rather than running alongside and drifting. Without the plugin — or
        // with its messenger_active switch off — these routes serve the older
        // pages themselves (a custom route that declines is a 404, not a fall
        // through to the page), so messaging never loses its last working
        // surface to a redirect into an app that refuses.
        '/profile/conversations' => function($params, $settings, $session, $template_directory) {
            if (!PluginHelper::isPluginActive('messenger') || !$settings->get_setting('messenger_active', true, true)) {
                require_once(PathHelper::getThemeFilePath('conversations.php', 'views/profile'));
                return true;
            }
            header('Location: /profile/messenger');
            exit;
        },
        '/profile/conversation' => function($params, $settings, $session, $template_directory) {
            if (!PluginHelper::isPluginActive('messenger') || !$settings->get_setting('messenger_active', true, true)) {
                require_once(PathHelper::getThemeFilePath('conversation.php', 'views/profile'));
                return true;
            }
            $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            header('Location: /profile/messenger' . ($id ? '?c=' . $id : ''));
            exit;
        },
        // Plugin admin discovery
        '/plugins/{plugin}/admin/*' => function($params, $settings, $session, $template_directory) {
            // $params is URL segments: [0]="", [1]="plugins", [2]="scrolldaddy", [3]="admin", [4]="admin_ctld_account"
            // The page file comes from AdminPageAccess, the same answer the
            // router's admin gate read, so the file checked and the file run
            // are one: a path it maps to no file (an inactive plugin, a page
            // that is not there, a segment after the page name) is a 404.
            $admin_file = AdminPageAccess::fileForPath(implode('/', $params));
            if ($admin_file === null) {
                return false;
            }
            // The level is asked of the file about to run, here as well as at
            // the gate, so nothing between the two can open a page.
            $session->check_permission(AdminPageAccess::levelForFile($admin_file));

            $is_valid_page = true;
            require_once(PathHelper::getIncludePath($admin_file));
            return true;
        },

        // Plugin tests discovery (requires superadmin)
        '/plugins/{plugin}/tests/*' => function($params, $settings, $session, $template_directory) {
            // Require superadmin permission for tests (level 10)
            $session->check_permission(10);

            $plugin = $params[2] ?? '';
            $test_page = $params[4] ?? 'run';
            $test_file = "plugins/{$plugin}/tests/{$test_page}.php";

            // As with its admin pages: an inactive plugin's classes do not resolve.
            if (!PluginHelper::isPluginActive($plugin)) {
                return false;
            }

            if (file_exists($test_file)) {
                $is_valid_page = true;
                require_once($test_file);
                return true;
            }
            return false;
        },
        
        // Homepage with alternate-homepage routing
        // The alternate_loggedin_homepage / alternate_homepage settings can hold:
        //   - a plugin's page  -> render it here (an address one of an active
        //                         plugin's routes answers, such as /blog); while
        //                         that plugin or the page's setting is off, the
        //                         welcome page; a page of a plugin that moved
        //                         out of core and is not on this site
        //                         (PluginAddressMoves::absentPluginWord), the
        //                         welcome page too
        //   - "/welcome"       -> the welcome page (views/index.php, or the theme's own) here
        //   - any other URL    -> 302 redirect to it (so the front controller routes it normally)
        // Factory defaults are /welcome and /profile: a visitor sees a plain
        // front door for a private site, a member their account. Both blank
        // renders views/index.php too.
        '/' => function($params, $settings, $session, $template_directory) {
            $alternate_page = '';
            if($session->is_logged_in()){
                $alternate_page = (string)$settings->get_setting('alternate_loggedin_homepage');
            }
            if($alternate_page === ''){
                $alternate_page = (string)$settings->get_setting('alternate_homepage');
            }

            $template_file = '';
            $base_file = '';

            if($alternate_page !== ''){
                $page_pieces = explode('/', $alternate_page);
                $first_segment = $page_pieces[1] ?? '';
                $plugin_page = RouteHelper::pluginPageAt($alternate_page);
                if($plugin_page !== null && $plugin_page['route'] !== null){
                    // The router marks the page of a route it matched itself; it
                    // never saw this one. Unmarked, the homepage tells search
                    // engines not to index it and its visits are not counted.
                    $GLOBALS['is_valid_page'] = (bool)($plugin_page['route']['valid_page'] ?? true);
                    return RouteHelper::handleDynamicRoute($plugin_page['route'], $params, $template_directory);
                } else if($plugin_page !== null && $plugin_page['off']){
                    // The plugin, or the page's setting, is off: the welcome
                    // page, not a forward to a 404.
                } else if($plugin_page === null && PluginAddressMoves::absentPluginWord($first_segment) !== null){
                    // A page of a plugin that moved out of core and is not
                    // on this site (/page/about with no Joinery Pages): the
                    // welcome page, not a forward to a 404.
                } else if($alternate_page === '/welcome'){
                    // The welcome page renders here: the fallback below.
                } else if($alternate_page !== '/' && $alternate_page[0] === '/'){
                    header('Location: '.$alternate_page, true, 302);
                    return true;
                }
            }

            // Default homepage: also used as fallback when the alternate settings
            // don't resolve to a real file (prevents silent blank 200 responses).
            if($template_file === '' || !file_exists($template_file)){
                $template_file = $template_directory.'/views/index.php';
            }
            if($base_file === '' || !file_exists($base_file)){
                $base_file = PathHelper::getIncludePath('views/index.php');
            }

            // A theme's own homepage reads this; no matched route set it for a page
            // drawn here, and without it the homepage goes out as noindex.
            $is_valid_page = true;

            if(file_exists($template_file)){
                require_once($template_file);
            } else if(file_exists($base_file)){
                require_once($base_file);
            }
            return true; // Handled
        },
        
        // Uploads with authentication
        '/uploads/*' => function($params, $settings, $session) {
            if(!$settings->get_setting('files_active')) return false;

            $upload_dir = $settings->get_setting('upload_dir');
            $fast_dir = dirname($upload_dir) . '/static_files/uploads';
            // Build the full path from all params after "uploads"
            // params[0] is empty, params[1] is "uploads", params[2+] is the subpath
            $subpath_parts = array_slice($params, 2);
            $subpath = implode('/', $subpath_parts);
            $basename = basename($subpath);

            require_once(PathHelper::getIncludePath('data/files_class.php'));

            // Cloud-stored files: bytes live in a bucket.
            //  - PUBLIC files honor /uploads/<filename> URLs by 302-redirecting
            //    to the world-readable bucket URL (browser caches the redirect
            //    24h, so subsequent hits skip PHP).
            //  - PRIVATE files are NEVER 302'd: the bucket URL is forbidden and
            //    exposing it is itself the leak. They are streamed through PHP
            //    from the verified-private bucket, gated by the same is_viewable()
            //    check the local path uses — the bytes never bypass the gate.
            $file_obj = File::get_by_name($basename);

            // Size key from the URL path: '/uploads/<size>/<file>' or '/uploads/<file>'.
            $size_key = (count($subpath_parts) > 1) ? $subpath_parts[0] : 'original';

            // Signed request? A valid, unexpired signature authorizes on its
            // own — minting is the authorization statement (see
            // docs/file_signed_urls.md). Anything less falls through to the
            // normal is_viewable() gate, never an error of its own.
            $signed_ok = false;
            if ($file_obj && isset($_GET['expires'], $_GET['sig'])) {
                $signed_ok = $file_obj->verify_signed_request($size_key, $_GET['expires'], $_GET['sig']);
            }

            // Serve grant (includes/FileServeGrant.php): a sealed file's signed
            // URL may carry a decryption grant minted in-window beside the
            // signature, so a cookie-less fetch (the reader's sandboxed iframe,
            // a sessionless native client) can decrypt what the signature
            // already authorizes it to fetch. Redeemed ONLY behind a verified
            // signature — a grant can never widen who may fetch, and a failed
            // redeem just leaves the vault-window behavior (423) as it was.
            if ($signed_ok && isset($_GET['grant'])) {
                FileServeGrant::redeemAndActivate(intval($file_obj->key), $size_key, $_GET['grant']);
            }

            // A cloud file is a private file: only private blobs move to the
            // bucket, and one made public is pulled home before its record
            // flips. Gate first (404, never 403, to avoid confirming
            // existence — same as the local restricted path), then stream
            // the bytes through this server; a bucket URL is never exposed.
            if ($file_obj && $file_obj->storage_driver() === 'cloud') {
                if (!$signed_ok && !$file_obj->is_viewable($session)) {
                    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                    LibraryFunctions::display_404_page();
                    return true;
                }
                // Read from the store the file's record names, never the one new offloads go to.
                $driver = $file_obj->cloud_driver();
                if ($driver) {
                    // A Range request is answered by the bucket, not by
                    // pulling the object down and throwing most of it away.
                    // Only the original variant qualifies: its size is known
                    // from the blob without a round trip, and nobody
                    // range-requests a thumbnail.
                    // A sealed file's stored bytes are a container, so a
                    // bucket range over them would be a range of ciphertext
                    // at the wrong offsets. The whole object comes down and
                    // the container answers the range honestly against
                    // PLAINTEXT offsets (File::serve_from_path's streaming
                    // branch). Local blobs — every blob until a site turns on
                    // offload — never take this path at all.
                    $range = null;
                    if ($size_key === 'original' && !$file_obj->is_sealed()) {
                        $total = (int)$file_obj->size_bytes();
                        $parsed = File::parse_range_header($_SERVER['HTTP_RANGE'] ?? null, $total);
                        if ($parsed === false) {
                            http_response_code(416);
                            header('Accept-Ranges: bytes');
                            header('Content-Range: bytes */' . $total);
                            header('Content-Length: 0');
                            return true;
                        }
                        if (is_array($parsed)) {
                            $range = $parsed + array('total' => $total);
                        }
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'fil_priv_');
                    $got = false;
                    if ($tmp !== false) {
                        try {
                            if ($range !== null) {
                                $driver->get_range($file_obj->remote_key_for($size_key), $tmp, $range['start'], $range['end']);
                            } else {
                                $driver->get($file_obj->remote_key_for($size_key), $tmp);
                            }
                            $got = true;
                        } catch (Exception $e) {
                            error_log('Private cloud serve: GET failed for fil=' . $file_obj->key . ' — ' . $e->getMessage());
                        }
                    }
                    if ($got) {
                        $file_obj->serve_from_path($tmp, 'private, max-age=0, no-store', $range, $size_key);
                        @unlink($tmp);
                        return true;
                    }
                    if ($tmp !== false) { @unlink($tmp); }
                    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                    LibraryFunctions::display_404_page();
                    return true;
                }
                // Store unconfigured: fall through to the local check (degraded).
            }

            // Resolve the local bytes through the blob (keyed on the physical
            // stored name), so a dedup secondary — whose fil_name has no file of
            // its own — still finds the shared bytes. Fall back to the raw URL
            // subpath only when there is no File row to resolve through.
            $file = null;
            if ($file_obj) {
                $candidate = $file_obj->get_filesystem_path($size_key);
                if (file_exists($candidate)) {
                    $file = $candidate;
                }
            }
            if ($file === null) {
                if (file_exists($upload_dir . '/' . $subpath)) {
                    $file = $upload_dir . '/' . $subpath;
                } elseif (file_exists($fast_dir . '/' . $subpath)) {
                    $file = $fast_dir . '/' . $subpath;
                }
            }

            // The original is here but this variant was never generated: make
            // it now, and only it. Variants are opt-in at ingestion, so any
            // subsystem that stores an image without asking for them (an
            // inbound mail attachment, a chat upload) has bytes whose variant
            // URLs point at nothing. Building the one size that was requested
            // is what keeps those URLs honest, without writing every registered
            // size for files nobody ever opens.
            //
            // Authorize BEFORE generating. Resizing is real CPU, and the
            // requested name is attacker-chosen, so an anonymous caller must
            // not be able to spend it on files it may not even see. A viewer
            // who fails the check falls through to the same 404 as always.
            if ($file === null && $file_obj && $size_key !== 'original'
                && ($signed_ok || $file_obj->is_viewable($session))) {
                $generated = $file_obj->ensure_variant($size_key);
                if ($generated !== false) {
                    $file = $generated;
                }
            }

            if($file){
                if(!$file_obj){
                    $file_obj = File::get_by_name($basename);
                }

                if($file_obj && ($signed_ok || $file_obj->is_viewable($session))){
                    if ($signed_ok) {
                        // Signed grant: the response must not outlive it, so
                        // stream with no-store instead of a cacheable posture
                        // (same as the private-cloud branch).
                        $file_obj->serve_from_path($file, 'private, no-store', null, $size_key);
                        return true;
                    }
                    // Gated (or not-yet-offloaded) local file: File owns the
                    // serve-back headers; permission-restricted bytes must not
                    // land in shared caches.
                    $cache_control = $file_obj->is_public() ? 'public, max-age=43200' : 'private, max-age=43200';
                    $file_obj->serve_from_path($file, $cache_control, null, $size_key);
                    return true;
                } else {
                    require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
                    LibraryFunctions::display_404_page();
                    return true;
                }
            }
            return false;
        },

    ],
];
