<?php
/**
 * install_bundle.php — turn on a named set of plugins on a fresh site.
 *
 * A published core archive ships an empty plugins directory — plugins are
 * distributed as their own archives — so a new install has no plugin files at
 * all and nothing installed or activated. This tool therefore does two things:
 * it downloads any of the bundle's plugins that are not on disk, each verified
 * as an upgrade verifies it before it is placed
 * (PluginManager::refreshFromUpstream), and then installs and activates them.
 * One whose verified package did not arrive is reported and not switched on.
 * Which plugins a deployment should start with is a product decision, not
 * a property of any one plugin, so it lives in `install_bundles.json` at the
 * public_html root — beside admin_menus.json and settings.json, where the
 * platform already keeps its declarative sets.
 *
 * Bundles are flat lists and never extend one another. They are alternative
 * products, not layers: the personal suite and a creator-hosting product
 * share nothing, so composition would buy indirection and no reuse.
 *
 * Usage (as root: the code tree is root's, and a fetched plugin is unpacked into it):
 *   sudo php install_bundle.php [--bundle=NAME] [--plugins=a,b] [--list] [--dry-run] [--help]
 *
 *   --bundle=NAME   Bundle from install_bundles.json. Default: personal.
 *   --plugins=a,b   Install exactly these, ignoring the file. For one-offs
 *                   and for testing; nothing in the install path uses it.
 *   --list          Print the available bundles and exit.
 *   --dry-run       Say what would be installed, change nothing.
 *   --help          Print this and exit. Any other option is refused, never ignored.
 *
 * Safe to re-run: a plugin that is already installed is left alone, and one
 * that is installed but inactive is activated.
 *
 * Root fetches and unpacks; it does not install or activate. Those steps run
 * the plugin's own code (its data classes, migrations and activate file), so
 * a root run hands each one to a child of this script running as the web user
 * (--switch-on=NAME, which is not for an operator to pass).
 *
 * It also fetches the themes a site cannot run without when they are not on
 * disk: the active theme (theme_template) and joinery-system, which the admin
 * pages use. install.sh downloads them before this runs; one that did not
 * arrive (the upgrade source unreachable at that moment) is fetched here,
 * verified as an upgrade verifies it (ThemeManager::refreshFromUpstream), and
 * a theme that still does not arrive is reported, so the install records it.
 *
 * It lives in sysadmin_tools/ rather than public_html/utils/ deliberately.
 * /utils/<name> is web-routable and the router applies no permission check of
 * its own, and a reachable endpoint that installs and activates plugins should
 * not be relying on its own guard to stay private.
 *
 * Validate with `php -l` only — never the file validator, which executes the
 * file it is checking.
 *
 * @version 1.8 - a plugin that is not on disk is fetched by PluginManager::refreshFromUpstream alone, verified in a
 *                folder of its own before it is placed; one whose fetch failed is not switched on
 * @version 1.7 - a root run hands each plugin's install and activation to a child running as the web user
 *                (--switch-on=NAME): that step runs the plugin's own code, which root does not run
 *                (specs/no_plugin_root.md B5)
 * @version 1.6 - fetches a required theme that is not on disk (the active theme and joinery-system), verified, and
 *                reports one that does not arrive; a run with every required theme in place settles themes=failed
 * @version 1.5 - a run that installs the whole bundle rewrites an install's plugins=failed record (InstallReport::settle),
 *                so the setup wizard stops reporting a failure that has been put right
 * @version 1.4 - the manifest is fetched by DeploymentHelper::fetchReleaseManifest: asked again on a failure that
 *                can pass, and a failure names its HTTP status or network error (B7 11-27)
 * @version 1.3 - the usage names root (as www-data a fetched plugin cannot be unpacked into the root-owned tree);
 *                --help prints the usage, and an option it does not know is refused instead of ignored
 * @version 1.2 - a plugin already switched on (plg_active) is reported active, whatever its status says
 * @version 1.1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once(__DIR__ . '/../../public_html/includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
require_once(PathHelper::getIncludePath('includes/PluginManager.php'));
require_once(PathHelper::getIncludePath('includes/DeploymentHelper.php'));
require_once(PathHelper::getIncludePath('includes/ThemeManager.php'));

const IB_DEFAULT_BUNDLE = 'personal';

/**
 * Fetch any of the wanted plugins that are not on disk.
 *
 * A published core archive ships an empty plugins directory -- plugins are
 * distributed as their own archives -- so on a fresh install the bundle's files
 * do not exist yet and there is nothing to activate. The upgrade source's
 * published-archives manifest, which answers anonymous callers, says which of
 * them it has; the files come through PluginManager::refreshFromUpstream(),
 * which checks a package against this machine's release keys in a folder of its
 * own and places it only then. Nothing else may put a plugin in the tree here:
 * the next step runs its code.
 *
 * Returns ['errors' => [name => why], 'planned' => [names], 'placed' => [names]].
 * 'errors' names the plugins that could not be fetched and 'placed' the ones
 * that were; 'planned' is only populated on a dry run, and names the ones a real
 * run would have downloaded, so the caller can report them as arriving rather
 * than as missing.
 */
function ib_fetch_missing(array $wanted, $dry_run = false) {
    $missing = [];
    foreach ($wanted as $name) {
        if (!is_dir(PathHelper::getIncludePath('plugins/' . $name))) {
            $missing[] = $name;
        }
    }
    if (empty($missing)) {
        return ['errors' => [], 'planned' => [], 'placed' => []];
    }

    $settings = Globalvars::get_instance();
    $source = rtrim((string)$settings->get_setting('upgrade_source'), '/');
    if ($source === '') {
        return [
            'errors'  => array_fill_keys($missing, 'no upgrade_source is configured, so there is nowhere to fetch from'),
            'planned' => [],
            'placed'  => [],
        ];
    }

    fwrite(STDOUT, "Fetching from {$source}: " . implode(', ', $missing) . "\n");

    // Asked again on a failure that can pass (DeploymentHelper::fetchReleaseManifest).
    $fetched = DeploymentHelper::fetchReleaseManifest($source);
    $manifest = $fetched['manifest'];
    if (!is_array($manifest)) {
        return [
            'errors'  => array_fill_keys($missing, "could not read the published-archives manifest at {$fetched['url']}: {$fetched['error']}"),
            'planned' => [],
            'placed'  => [],
        ];
    }

    // published_plugins is [{name, version, url}, ...].
    $published = array_column((array)($manifest['published_plugins'] ?? []), 'name');

    $errors = [];
    $planned = [];
    $placed = [];
    foreach ($missing as $name) {
        if (!in_array($name, $published, true)) {
            // The release site does not publish it. Nothing the deployer can do
            // about this, so say where the gap is rather than what they should try.
            $errors[$name] = "{$source} does not publish a {$name} archive";
            continue;
        }
        if ($dry_run) {
            fwrite(STDOUT, "  {$name}: would download\n");
            $planned[] = $name;
            continue;
        }
        try {
            if ((new PluginManager())->refreshFromUpstream($name) && is_dir(PathHelper::getIncludePath('plugins/' . $name))) {
                fwrite(STDOUT, "  {$name}: downloaded\n");
                $placed[] = $name;
            } else {
                $errors[$name] = "it could not be fetched from {$source}";
            }
        } catch (Exception $e) {
            $errors[$name] = $e->getMessage();
        }
    }
    return ['errors' => $errors, 'planned' => $planned, 'placed' => $placed];
}

/**
 * The themes this site cannot run without: its active theme and the admin
 * pages' joinery-system.
 *
 * @return string[]
 */
function ib_required_themes() {
    $names = ['joinery-system'];
    $active = trim((string)Globalvars::get_instance()->get_setting('theme_template'));
    if ($active !== '' && preg_match('/^[a-z0-9_-]+$/i', $active)) {
        array_unshift($names, $active);
    }
    return array_values(array_unique($names));
}

/**
 * Fetch each required theme that is not on disk, verified before it is
 * placed. Returns [name => why] for the ones still missing; on a dry run,
 * names what a real run would fetch and fetches nothing.
 */
function ib_fetch_missing_themes($dry_run = false) {
    $missing = [];
    foreach (ib_required_themes() as $name) {
        if (!is_dir(PathHelper::getIncludePath('theme/' . $name))) {
            $missing[] = $name;
        }
    }
    if (empty($missing)) {
        return [];
    }
    $source = rtrim((string)Globalvars::get_instance()->get_setting('upgrade_source'), '/');
    if ($source === '') {
        return array_fill_keys($missing, 'no upgrade_source is configured, so there is nowhere to fetch from');
    }
    fwrite(STDOUT, "Fetching theme(s) from {$source}: " . implode(', ', $missing) . "\n");
    if ($dry_run) {
        foreach ($missing as $name) {
            fwrite(STDOUT, "  theme {$name}: would download\n");
        }
        return [];
    }
    $themes = ThemeManager::getInstance();
    $errors = [];
    $placed = false;
    foreach ($missing as $name) {
        try {
            if ($themes->refreshFromUpstream($name) && is_dir(PathHelper::getIncludePath('theme/' . $name))) {
                fwrite(STDOUT, "  theme {$name}: downloaded\n");
                $placed = true;
            } else {
                $errors[$name] = "it could not be fetched from {$source}";
            }
        } catch (Exception $e) {
            $errors[$name] = $e->getMessage();
        }
    }
    if ($placed) {
        try {
            $themes->sync();
        } catch (Exception $e) {
            fwrite(STDERR, "  themes were placed, but the theme list could not be refreshed: " . $e->getMessage() . "\n");
        }
    }
    return $errors;
}

/** The usage, from this file's own header. */
function ib_usage() {
    $src = (string)file_get_contents(__FILE__);
    if (preg_match('#\n \* Usage[^\n]*\n(.*?)\n \*\n \* Safe to re-run#s', $src, $m)) {
        return preg_replace('/^ \* ?/m', '', " * Usage (as root: the code tree is root's, and a fetched plugin is unpacked into it):\n" . $m[1]) . "\n";
    }
    return "Usage: sudo php install_bundle.php [--bundle=NAME] [--plugins=a,b] [--list] [--dry-run] [--help]\n";
}

/**
 * Minimal --flag / --flag=value parser. An option it does not know is
 * refused: ignored, a mistyped --dry-run would run for real.
 */
function ib_opts(array $argv) {
    $known = ['bundle' => true, 'plugins' => true, 'list' => false, 'dry-run' => false, 'help' => false, 'switch-on' => true];
    $opts = [];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (strpos($arg, '--') !== 0) {
            fwrite(STDERR, "ERROR: unexpected argument '{$arg}'.\n" . ib_usage());
            exit(2);
        }
        $body = substr($arg, 2);
        $has_value = strpos($body, '=') !== false;
        list($key, $value) = $has_value ? explode('=', $body, 2) : [$body, true];
        if (!array_key_exists($key, $known) || $known[$key] !== $has_value) {
            fwrite(STDERR, "ERROR: '{$arg}' is not an option of this tool. Nothing was changed.\n" . ib_usage());
            exit(2);
        }
        $opts[$key] = $value;
    }
    if (isset($opts['help'])) {
        fwrite(STDOUT, ib_usage());
        exit(0);
    }
    return $opts;
}

/** Read install_bundles.json, or exit with a readable reason. */
function ib_load_bundles() {
    $path = PathHelper::getIncludePath('install_bundles.json');
    if (!is_readable($path)) {
        fwrite(STDERR, "ERROR: install_bundles.json not found at {$path}\n");
        exit(1);
    }
    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded)) {
        fwrite(STDERR, "ERROR: install_bundles.json is not valid JSON: " . json_last_error_msg() . "\n");
        exit(1);
    }
    $bundles = [];
    foreach ($decoded as $name => $definition) {
        // Keys starting with an underscore are notes to whoever edits the file.
        if (strpos((string)$name, '_') === 0 || !is_array($definition)) {
            continue;
        }
        $bundles[$name] = $definition;
    }
    return $bundles;
}

/**
 * Install (when it has no row) and activate one plugin that is on disk.
 *
 * Both steps run the plugin's own code, so root never does them here: a root
 * run starts this script again as the web user for that one plugin and reads
 * its verdict. Any other caller does them in this process.
 *
 * Installing a plugin that was on disk before this run starts by asking for
 * newer files of it, verified against this machine's release keys
 * (PluginManager::refreshFromUpstream); when none come, the files on disk stay
 * as somebody put them there. That writes the code tree and runs none of the
 * plugin, so on a root run it stays root's, done here before the child starts;
 * the child is told the files are in place ($refresh false).
 *
 * @param string $name    The plugin's directory name
 * @param bool   $install Whether it has no row yet and needs installing first
 * @param bool   $refresh Whether installing asks for newer files first; false when this run has just placed them
 * @throws Exception with the reason when a step fails
 */
function ib_switch_on($name, $install, $refresh = true) {
    $is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
    if (!$is_root) {
        $manager = new PluginManager();
        if ($install) {
            $manager->install($name, $refresh);
        }
        $manager->activate($name);
        return;
    }
    if ($install && $refresh && !SandboxPlugins::isSandboxed($name)) {
        (new PluginManager())->refreshFromUpstream($name);
    }
    $as_web = DeploymentHelper::asWebUser(
        '/usr/bin/php ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--switch-on=' . $name),
        PathHelper::getIncludePath(''));
    if ($as_web['refused'] !== '') {
        throw new Exception($as_web['refused']);
    }
    $said = array();
    $rc = 0;
    exec($as_web['command'] . ' 2>&1', $said, $rc);
    if ($rc !== 0) {
        $why = trim(implode(' ', array_filter(array_map('trim', $said), 'strlen')));
        throw new Exception($why !== '' ? mb_substr($why, 0, 600) : 'the step run as the web user stopped with exit ' . $rc);
    }
}

$opts = ib_opts($argv);

// The child a root run starts for one plugin (ib_switch_on). Never root's.
if (isset($opts['switch-on'])) {
    $name = (string)$opts['switch-on'];
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        fwrite(STDERR, "--switch-on runs a plugin's own code and is not run as root.\n");
        exit(2);
    }
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{1,63}$/', $name) || !is_dir(PathHelper::getIncludePath('plugins/' . $name))) {
        fwrite(STDERR, "there is no plugin named '{$name}' on disk\n");
        exit(2);
    }
    try {
        $existing = Plugin::get_by_plugin_name($name);
        ib_switch_on($name, !$existing, false);
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

$bundles = ib_load_bundles();

if (isset($opts['list'])) {
    fwrite(STDOUT, "Available bundles:\n");
    foreach ($bundles as $name => $definition) {
        $label = isset($definition['label']) ? $definition['label'] : $name;
        $plugins = isset($definition['plugins']) && is_array($definition['plugins'])
            ? implode(', ', $definition['plugins']) : '(none)';
        fwrite(STDOUT, "  {$name} — {$label}\n      {$plugins}\n");
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Decide what to install
// ---------------------------------------------------------------------------

$dry_run = isset($opts['dry-run']);
$wanted = [];
$source = '';

if (isset($opts['plugins']) && is_string($opts['plugins'])) {
    foreach (explode(',', $opts['plugins']) as $name) {
        $name = trim($name);
        if ($name !== '') {
            $wanted[] = $name;
        }
    }
    $source = '--plugins';
} else {
    $bundle_name = isset($opts['bundle']) && is_string($opts['bundle'])
        ? trim($opts['bundle']) : IB_DEFAULT_BUNDLE;

    // A name nobody defined is a hard error. Installing nothing and reporting
    // success would leave a site missing the product it was meant to be, with
    // an exit code that said everything went fine.
    if (!isset($bundles[$bundle_name])) {
        fwrite(STDERR, "ERROR: no bundle named '{$bundle_name}' in install_bundles.json.\n");
        fwrite(STDERR, "Available: " . (empty($bundles) ? '(none)' : implode(', ', array_keys($bundles))) . "\n");
        exit(1);
    }

    $definition = $bundles[$bundle_name];
    if (isset($definition['plugins']) && is_array($definition['plugins'])) {
        $wanted = $definition['plugins'];
    }
    $source = "bundle '{$bundle_name}'";
}

// The themes first: whatever this run installs, a site without its theme
// shows no pages of its own.
$theme_errors = ib_fetch_missing_themes($dry_run);
foreach ($theme_errors as $name => $why) {
    fwrite(STDERR, "  theme {$name}: FAILED — {$why}\n");
}
if (!$dry_run && !$theme_errors
    && InstallReport::settle('themes', 'done: the site\'s themes were installed on a later run')) {
    fwrite(STDOUT, "The install record's theme failure is cleared.\n");
}
// Said last, after the plugins, so the install reads both verdicts at the end.
$report_themes = function () use ($theme_errors) {
    if ($theme_errors) {
        fwrite(STDERR, count($theme_errors) . " theme(s) did not install: " . implode(', ', array_keys($theme_errors)) . "\n");
        fwrite(STDERR, "Until they do, pages show without a theme. Run this again once the upgrade source answers.\n");
    }
};

if (empty($wanted)) {
    fwrite(STDOUT, "Nothing to install for {$source}.\n");
    $report_themes();
    exit($theme_errors ? 1 : 0);
}

fwrite(STDOUT, "Installing {$source}: " . implode(', ', $wanted) . "\n");

// ---------------------------------------------------------------------------
// Fetch whatever is not here yet
// ---------------------------------------------------------------------------

$fetch = ib_fetch_missing($wanted, $dry_run);
$fetch_errors = $fetch['errors'];
$fetch_planned = $fetch['planned'];
$fetch_placed = $fetch['placed'];

// ---------------------------------------------------------------------------
// Install and activate
// ---------------------------------------------------------------------------

$failed = [];

foreach ($wanted as $name) {
    $path = PathHelper::getIncludePath('plugins/' . $name);
    if (isset($fetch_errors[$name]) || !is_dir($path)) {
        // On a dry run the download did not happen, so a plugin the fetch would
        // have brought down is on its way, not missing. Reporting it as missing
        // would make a healthy dry run look like the failure it is meant to rule out.
        if ($dry_run && in_array($name, $fetch_planned, TRUE)) {
            fwrite(STDOUT, "  {$name}: would download, install and activate\n");
            continue;
        }
        $why = $fetch_errors[$name] ?? 'no plugin directory on disk';
        fwrite(STDERR, "  {$name}: {$why} — skipped\n");
        $failed[] = $name;
        continue;
    }

    if ($dry_run) {
        fwrite(STDOUT, "  {$name}: would install and activate\n");
        continue;
    }

    try {
        $existing = Plugin::get_by_plugin_name($name);

        if (!$existing) {
            ib_switch_on($name, true, !in_array($name, $fetch_placed, true));
            fwrite(STDOUT, "  {$name}: installed and activated\n");
            continue;
        }

        // A row already exists, so this is not the fresh install this tool is
        // built for. Switched on (plg_active, whatever the status says) is
        // left as it is. Otherwise only the plainly-safe transition is taken:
        // inactive means installed and switched off, which is what activating
        // is for. Any other status — stale, failed — is a state somebody or
        // something else established, and a bundle install has no business
        // overriding it silently.
        $status = (string)$existing->get('plg_status');
        if ($existing->is_active()) {
            fwrite(STDOUT, "  {$name}: already active\n");
        } else if ($status === 'inactive') {
            ib_switch_on($name, false);
            fwrite(STDOUT, "  {$name}: activated\n");
        } else {
            fwrite(STDOUT, "  {$name}: left alone (status '{$status}') — review it at /admin/admin_plugins\n");
        }
    } catch (Exception $e) {
        // One plugin failing should not cost the site the others. The install
        // reports it and keeps going; the operator can install it by hand.
        fwrite(STDERR, "  {$name}: FAILED — " . $e->getMessage() . "\n");
        $failed[] = $name;
    }
}

if (!empty($failed)) {
    fwrite(STDERR, "\n" . count($failed) . " plugin(s) did not install: " . implode(', ', $failed) . "\n");
    fwrite(STDERR, "The site is usable without them. Install from /admin/admin_plugins.\n");
    $report_themes();
    exit(1);
}

// Only a whole bundle settles it: --plugins=a,b may be a part of what failed.
if (!$dry_run && isset($bundle_name)
    && InstallReport::settle('plugins', "done: the '{$bundle_name}' bundle installed on a later run")) {
    fwrite(STDOUT, "The install record's plugin failure is cleared.\n");
}
if ($theme_errors) {
    fwrite(STDOUT, "Bundle installed.\n");
    $report_themes();
    exit(1);
}
fwrite(STDOUT, $dry_run ? "Dry run — nothing was changed.\n" : "Bundle installed.\n");
exit(0);
