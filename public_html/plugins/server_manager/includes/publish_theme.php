<?php
/**
 * Theme and Plugin Distribution Endpoint
 *
 * Handles:
 *   ?list=themes       - List available themes (included_in_publish=true) with metadata
 *   ?list=plugins      - List available plugins (included_in_publish=true) with metadata
 *                        Both accept &site=DOMAIN, the caller's own domain. An
 *                        extension whose manifest declares an `audience` is
 *                        listed only for a site that audience names; one with
 *                        no audience is listed for everybody. Downloads stay
 *                        open by name — an audience is listing visibility, not
 *                        access control.

 *   ?download=name     - Download a theme archive
 *   ?download=name&type=plugin - Download a plugin archive
 *   ?core              - Redirect to core archive download
 *
 * Version: 1.8.0 - each catalog item carries security_fixes: the versions of the package that fixed a security
 *                  problem, from its manifest, and an empty object when it lists none (package_security_fixes.md D2)
 * Version: 1.7.1 - every answer is declared JSON with nosniff before any branch runs; an error that
 *                  echoed the requested name was served as text/html (reflected script)
 * Version: 1.7.0 - the catalog lists, and the download serves, the newest published archive; an extension
 *                  whose live directory has moved past its last release is offered at the released version
 * Version: 1.6.0 - serves only the archive publish built; never cuts one from the live directory
 */

// When loaded via route, core classes are pre-loaded.
// When loaded standalone (unlikely), bootstrap manually.
if (!class_exists('PathHelper')) {
    require_once(__DIR__ . '/../../../includes/PathHelper.php');
    require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
}
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

$settings = Globalvars::get_instance();
$baseDir = $settings->get_setting('baseDir');
$site_template = $settings->get_setting('site_template');
$full_site_dir = $baseDir . $site_template;

// Every answer here is JSON unless a branch says otherwise (the archive
// download, the core redirect). Declared once, before any branch, because
// the error answers echo the name the caller asked for: served as the
// default text/html, a name carrying markup would run as script on this
// origin for anyone who follows the link.
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

/**
 * Whether an extension declaring this `audience` is listed for this caller.
 *
 * method_exists, not a bare call: the catalog every site's marketplace reads
 * is served by this file, and a release can land it ahead of the core class
 * it calls. Without the guard that ordering fatals the catalog for every
 * site at once. Falling back to "list only what declares no audience" keeps
 * public extensions listed and errs toward hiding the rest.
 */
function catalog_audience_allows($audience, $requesting_site) {
    if (method_exists('MarketplaceClient', 'audience_allows')) {
        return MarketplaceClient::audience_allows($audience, $requesting_site);
    }
    return empty($audience);
}

/**
 * The versions of this package that fixed a security problem, for its catalog
 * item: an object of version => one line, empty when the manifest lists none.
 * Every entry is sent, whatever its number: a site compares this list with
 * the one in its own copy's manifest, never one version with another.
 *
 * null when core has no reader for it yet (the guard above explains the
 * ordering); the item then carries no key, which a site reads as "not known",
 * not as "none".
 */
function catalog_security_fixes(array $manifest) {
    if (!method_exists('ComponentBase', 'security_fixes_of')) {
        return null;
    }
    return (object)ComponentBase::security_fixes_of($manifest);
}

/**
 * The newest archive publish built for this extension, or null when none has
 * been: ['path' => ..., 'version' => ...].
 *
 * The catalog and the download both answer from here, never from the live
 * manifest. On the publishing box the live directory runs ahead of the last
 * release the moment a version is bumped, and a catalog that named the live
 * version offered an extension the download then refused to serve.
 */
function published_archive($archive_dir, $name) {
    $best = null;
    $pattern = '/^' . preg_quote($name, '/') . '-(\d[0-9A-Za-z.+~-]*)\.tar\.gz$/';
    foreach (glob($archive_dir . '/' . $name . '-*.tar.gz') ?: [] as $path) {
        if (preg_match($pattern, basename($path), $m)
                && ($best === null || version_compare($m[1], $best['version'], '>'))) {
            $best = ['path' => $path, 'version' => $m[1]];
        }
    }
    return $best;
}

// Handle ?list=themes
if (isset($_GET['list']) && $_GET['list'] === 'themes') {
    header('Content-Type: application/json');

    $themes = [];
    $theme_dir = $full_site_dir . '/public_html/theme';
    $requesting_site = $_GET['site'] ?? '';

    foreach (glob($theme_dir . '/*/theme.json') as $json_file) {
        $theme_data = json_decode(file_get_contents($json_file), true);
        if ($theme_data) {
            // Only include themes with included_in_publish=true and not deprecated
            $included = $theme_data['included_in_publish'] ?? true;
            $is_deprecated = !empty($theme_data['deprecated']);
            $audience = $theme_data['audience'] ?? null;
            if (!catalog_audience_allows($audience, $requesting_site)) {
                continue;
            }
            $published = published_archive($full_site_dir . '/static_files/themes', basename(dirname($json_file)));
            if ($included && !$is_deprecated && $published) {
                $item = [
                    'name' => $theme_data['name'] ?? basename(dirname($json_file)),
                    'directory_name' => basename(dirname($json_file)),
                    'display_name' => ComponentBase::display_name_of($theme_data, basename(dirname($json_file))),
                    'version' => $published['version'],
                    'description' => $theme_data['description'] ?? '',
                    'author' => $theme_data['author'] ?? '',
                    'is_system' => $theme_data['is_system'] ?? false,
                    'status' => $theme_data['status'] ?? 'stable',
                    'unlisted' => !empty($audience),
                    'included_in_publish' => true,
                ];
                $fixes = catalog_security_fixes($theme_data);
                if ($fixes !== null) {
                    $item['security_fixes'] = $fixes;
                }
                $themes[] = $item;
            }
        }
    }

    echo json_encode(['success' => true, 'themes' => $themes]);
    exit;
}

// Handle ?list=plugins
if (isset($_GET['list']) && $_GET['list'] === 'plugins') {
    header('Content-Type: application/json');

    $plugins = [];
    $plugin_dir = $full_site_dir . '/public_html/plugins';
    $requesting_site = $_GET['site'] ?? '';

    foreach (glob($plugin_dir . '/*/plugin.json') as $json_file) {
        $plugin_data = json_decode(file_get_contents($json_file), true);
        if ($plugin_data) {
            // Only include plugins with included_in_publish=true and not deprecated
            $included = $plugin_data['included_in_publish'] ?? true;
            $is_deprecated = !empty($plugin_data['deprecated']);
            $audience = $plugin_data['audience'] ?? null;
            if (!catalog_audience_allows($audience, $requesting_site)) {
                continue;
            }
            $published = published_archive($full_site_dir . '/static_files/plugins', basename(dirname($json_file)));
            if ($included && !$is_deprecated && $published) {
                $item = [
                    'name' => basename(dirname($json_file)),
                    'directory_name' => basename(dirname($json_file)),
                    'display_name' => $plugin_data['name'] ?? basename(dirname($json_file)),
                    'version' => $published['version'],
                    'description' => $plugin_data['description'] ?? '',
                    'author' => $plugin_data['author'] ?? '',
                    'is_system' => $plugin_data['is_system'] ?? false,
                    'license' => $plugin_data['license'] ?? null,
                    'status' => $plugin_data['status'] ?? 'stable',
                    'unlisted' => !empty($audience),
                    'requires_entitlement' => $plugin_data['requires_entitlement'] ?? false,
                    'included_in_publish' => true,
                ];
                $fixes = catalog_security_fixes($plugin_data);
                if ($fixes !== null) {
                    $item['security_fixes'] = $fixes;
                }
                $plugins[] = $item;
            }
        }
    }

    echo json_encode(['success' => true, 'plugins' => $plugins]);
    exit;
}

// Handle ?download=name (theme download)
if (isset($_GET['download'])) {
    $item_name = basename($_GET['download']); // Sanitize
    $type = $_GET['type'] ?? 'theme';

    if ($type === 'plugin') {
        $archive_dir = $full_site_dir . '/static_files/plugins';
        $source_dir = $full_site_dir . '/public_html/plugins/' . $item_name;
        $manifest_file = $source_dir . '/plugin.json';
    } else {
        $archive_dir = $full_site_dir . '/static_files/themes';
        $source_dir = $full_site_dir . '/public_html/theme/' . $item_name;
        $manifest_file = $source_dir . '/theme.json';
    }

    // Verify item exists
    if (!is_dir($source_dir) || !file_exists($manifest_file)) {
        http_response_code(404);
        echo json_encode(['error' => ucfirst($type) . ' not found: ' . $item_name]);
        exit;
    }

    // Only publish builds an archive: it carries exactly what its signed
    // manifest lists, and the release statement records that manifest. A
    // tarball cut here from the live directory would carry whatever sits in
    // it - an uncommitted edit, an ignored file - under a manifest that does
    // not describe it. So the newest published archive is served, whatever
    // version the live directory has moved on to, and one never published
    // is not available.
    $published = published_archive($archive_dir, $item_name);
    if (!$published) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['error' => ucfirst($type) . ' ' . $item_name . ' has not been published here']);
        exit;
    }
    $archive_path = $published['path'];
    $archive_filename = basename($archive_path);

    // Serve the archive
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $archive_filename . '"');
    header('Content-Length: ' . filesize($archive_path));
    header('Cache-Control: no-cache, must-revalidate');

    while (ob_get_level()) {
        ob_end_clean();
    }
    readfile($archive_path);
    exit;
}

// Handle ?core - redirect to core archive
if (isset($_GET['core'])) {
    require_once(PathHelper::getIncludePath('data/upgrades_class.php'));

    // Get latest upgrade
    $upgrades = new MultiUpgrade([], ['upgrade_id' => 'DESC'], 1);
    $upgrades->load();

    if ($upgrades->count() === 0) {
        http_response_code(404);
        echo json_encode(['error' => 'No core archive available']);
        exit;
    }

    $upgrade = $upgrades->get(0);
    $version = $upgrade->get('upg_major_version') . '.' . $upgrade->get('upg_minor_version');

    // Check for core-only archive first
    $core_filename = 'joinery-core-' . $version . '.tar.gz';
    $core_path = $full_site_dir . '/static_files/' . $core_filename;

    if (file_exists($core_path)) {
        $location = LibraryFunctions::get_absolute_url('/static_files/' . $core_filename);
    } else {
        // Fall back to full archive if core-only doesn't exist
        $full_filename = $upgrade->get('upg_name');
        $location = LibraryFunctions::get_absolute_url('/static_files/' . $full_filename);
    }

    header('Location: ' . $location);
    exit;
}

// Invalid request
http_response_code(400);
echo json_encode([
    'error' => 'Invalid request',
    'usage' => [
        '?list=themes' => 'List available themes',
        '?list=plugins' => 'List available plugins',
        '?download=name' => 'Download a theme archive',
        '?download=name&type=plugin' => 'Download a plugin archive',
        '?core' => 'Redirect to core archive',
    ]
]);
