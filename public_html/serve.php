<?php
// serve.php - Hybrid routing system with RouteHelper
// Core dependencies (PathHelper, Globalvars, SessionControl) are loaded by RouteHelper after static route check
// @version 1.21.0 — every answer carries X-Joinery: 1, which names no release.
// @version 1.20.0 — the route is the path of the address asked for (REQUEST_URI, read by RouteHelper), never a
// __route a request can carry itself.
// @version 1.19.1 — route examples name core pages only.
// @version 1.19.0 — the route table lives in includes/core_routes.php, which returns it.
// @version 1.18.0 — /profile/devices/link answers with Drive off: a phone reading end-to-end mail is linked there
// too, and the page itself refuses when there is nothing to hand a device (DeviceLink::linking_available()).
// @version 1.17.0 — /mail/forward-confirm is never cached: each link is one recipient's, and a confirmed page names
// both addresses (static_cache false).
// @version 1.16.0 — /drive is gated on drive_active: 404 with Drive off, not an error page.
// @version 1.15.0 — /drive/zip/{folder_id}: a Drive folder as a zip (includes/drive_zip_route.php).
// @version 1.14.0 — /manifest.webmanifest: the site's web app manifest (views/manifest.php).
// @version 1.13.0 — Thunderbird autoconfig paths route to the mail_apps plugin while it is active.
// @version 1.12.0 — an offloaded file streams from the file store its record names (specs/storage_targets.md WP6).
// @version 1.11.0 — /plugins/{plugin}/admin/* 404s while the plugin is inactive, like every other /plugins/* path.
// @version 1.10.0 — /mail/forward-confirm: the mailbox plugin's forwarding confirmation page
// (specs/relay_receive_only_forwarding.md).
// @version 1.9.0 — /uploads/* never redirects to a bucket: a cloud file is a
// private file, gate-streamed through this server (specs/implemented/cloud_storage_private_only.md).
// @version 1.8.0 — /services/authorize is the server_manager plugin's Connect
// approval page (specs/services_phase2_platform.md §4).
// @version 1.7.0 — a signed /uploads request may carry a serve grant
// (includes/FileServeGrant.php): redeemed only behind a verified signature, it
// lets the sealed decrypt hooks run without a session — the reader's sandboxed
// iframe and sessionless native clients (specs/bugfix_sealed_inline_images.md).
// @version 1.6.0 — /sm-ssl-probe.txt serves the SSL routing probe token, so a
// management node's Cloudflare-branch provisioning can prove a domain routes here.
// @version 1.5.0 — /profile/conversation(s) hand off to the messenger app when
// its plugin is active, and serve the older thread views when it is not.

// RouteHelper handles all routing and dependency loading
require_once(__DIR__ . '/includes/RouteHelper.php');

/*
 * UNIFIED ROUTING SYSTEM DOCUMENTATION
 * 
 * IMPORTANT: 
 * - Routes should be unique across all categories (static, dynamic, custom)
 * - The system processes routes in order: static → plugins → custom → dynamic → view fallback → 404
 * - If the same pattern exists in multiple categories, only the first match will be processed
 * - NEVER include .php extensions in route configurations - RouteHelper adds them automatically
 * 
 * Route types and their options:
 * 
 * STATIC ROUTES - Serve ONLY static assets (CSS, JS, images, fonts) with caching
 * '/favicon.ico' => ['cache' => 43200]         // Static asset file
 * '/theme/{theme}/assets/*' => ['cache' => 43200]            // Theme assets with caching
 * '/static_files/*' => ['cache' => 43200, 'exclude_from_cache' => ['.upg.zip']]  // Don't cache upgrade files
 * '/plugins/{plugin}/assets/*' => ['cache' => 43200]  // Plugin activation always automatic (non-overridable)
 * NOTE: Static routes should NEVER serve PHP files or dynamic content
 * 
 * DYNAMIC ROUTES - View-based routing with optional URL placeholders
 * '/login' => ['view' => 'views/login']        // Simple view file
 * '/robots.txt' => ['view' => 'views/robots']  // Dynamic content (PHP-generated)
 * '/api/v1/*' => ['view' => 'api/apiv1']       // Explicit view file
 * '/admin/*' => ['view' => 'adm/{path}']       // {path} placeholder for dynamic part
 * '/profile/*' => ['view' => 'views/profile/{path}']
 * '/ajax/*' => ['view' => 'ajax/{file}']       // Plugin override automatic
 * '/utils/*' => ['view' => 'utils/{file}']     // Plugin override automatic
 * '/video/{slug}' => ['view' => 'views/video', 'check_setting' => 'videos_active']  // {slug} captured into $params['slug']
 * '/profile/calendar/entry/{parent_id}/occurrence/{occurrence_date}' => ['view' => 'views/profile/calendar']  // Multiple URL placeholders
 *
 * NOTE: All routes set $is_valid_page = true by default
 * Use ['valid_page' => false] to override for non-tracked pages
 *
 * CUSTOM ROUTES - Complex logic with PHP closures
 * '/complex' => function($params, $settings, $session, $template_directory) {
 *     // Custom logic here
 *     // Return true if handled, false if not
 * }
 *
 * PATH RESOLUTION RULES:
 * - {path} placeholder: /admin/users/edit with 'adm/{path}' -> adm/users/edit
 * - {file} placeholder: /ajax/endpoint with 'ajax/{file}' -> ajax/endpoint
 * - {slug}, {id}, etc.: extracted into $params and made available to the view
 * - Static files -> serve directly with proper MIME types and caching
 * - Plugin overrides: ajax/utils routes automatically check plugins first, then main files
 * - View directory fallback: /login -> theme/falcon/views/login (theme) OR views/login (base)
 *
 * AUTOMATIC FEATURES:
 * - Plugin activation checking (automatic for ALL /plugins/* paths - non-overridable)
 * - Database URL redirect checking (before route processing)
 * - Path validation with helpful error messages (prevents common path mistakes)
 * - $is_valid_page = true (unless 'valid_page' => false)
 * - Theme override checking (theme files before base files)
 * - Plugin override checking (plugins checked first for all routes)
 * - Parameter extraction from {slug}, {id}, etc. into $params
 * - Feature flag checking via 'check_setting'
 * - MIME type detection and HTTP caching headers
 * - View directory fallback (automatic theme-aware lookup for any path)
 *
 * ROUTE OPTIONS:
 * Static routes:
 * - 'cache' => 43200 - Cache time in seconds for static files
 * - 'exclude_from_cache' => ['.ext'] - File extensions to not cache (short cache instead)
 *
 * Dynamic routes:
 * - 'view' => 'path/file' - View file to serve (required)
 * - 'check_setting' => 'setting_name' - Only serve if setting is active
 * - 'valid_page' => false - Don't count this route for statistics (default: true)
 * - 'min_permission' => 10 - Minimum permission level required to access route (uses SessionControl)
 *
 * Custom routes:
 * - PHP closure that returns true if handled, false otherwise
 */

// ROUTE DEFINITIONS: core's table (includes/core_routes.php)
$routes = require(__DIR__ . '/includes/core_routes.php');

// Every answer that came through PHP says so, with no release number: a health
// check tells it from Apache's own error page, and a server switch-over tells
// another Joinery server from a CDN's page.
header('X-Joinery: 1');

// The release, for agents and management nodes on a release before the agent
// reported it (agent 1.156.0). It goes once every server runs that agent.
$_vjv_file = __DIR__ . '/VERSION';
if (is_file($_vjv_file) && ($v = trim(@file_get_contents($_vjv_file))) !== '') {
    header('X-Joinery-Version: ' . $v);
}
unset($_vjv_file, $v);

// ROUTE PROCESSING - All logic moved to RouteHelper::processRoutes()
RouteHelper::processRoutes($routes);