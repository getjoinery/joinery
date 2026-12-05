<?php
/**
 * list_dependencies.php - the dependency resolver (spec plugin_dependency_installation).
 *
 * Emits the union of dependencies the platform declares, for consumption by
 * the root-moment install tooling (Dockerfile build step, install.sh,
 * upgrade.php). Sources of truth:
 *
 *   - PHP extensions: root composer.json `ext-*` requires (core) plus every
 *     bundled plugin's plugin.json `requires.extensions` that host_apps.json
 *     approves for that plugin.

 * A plugin's PHP libraries are not listed here: a plugin ships them in its
 * own vendor/ (specs/plugin_own_vendor.md).
 *   - System packages beyond extensions: root composer.json
 *     `extra.joinery-system-packages` plus every plugin's `requires.packages`
 *     that host_apps.json approves for that plugin; emitted by --apt only,
 *     as "name|name".
 *
 * DELIBERATELY ZERO-BOOTSTRAP: this script runs at Docker image build time,
 * where there is no database, no site config, and no framework. It parses
 * JSON files relative to its own location and nothing else. The one flag
 * that needs the database (--active-only) bootstraps lazily and fails with
 * a clear message when no site is initialised.
 *
 * Usage:
 *   php utils/list_dependencies.php                    # extensions, one per line
 *   php utils/list_dependencies.php --apt              # mapped to apt package names
 *   php utils/list_dependencies.php --active-only ...  # restrict plugin scan to active plugins (needs DB)
 *   php utils/list_dependencies.php --json ...         # JSON object output instead of lines
 *   php utils/list_dependencies.php --refused          # 'refuse-extension NAME' per extension the platform does not run
 *
 * Exit codes: 0 success, 1 usage/parse error, 2 --active-only without a
 * reachable database.
 *
 * @version 1.7 - a plugin's package or extension is emitted only when host_apps.json approves it for that
 *                plugin (ApprovedDependencies), and only a directory named as a plugin is read, so the kept
 *                copy of a replaced plugin is not (specs/no_plugin_root.md B1)
 * @version 1.6 - an extension or package on RefusedDependencies' list (ImageMagick) is dropped, with the reason on stderr;
 *                --refused lists those extension names
 * @version 1.5 - no --composer or --orphans: plugins ship their libraries in their own vendor/ (specs/plugin_own_vendor.md)
 * @version 1.4 - a name ending in a dash is dropped too: to apt-get install, NAME- means remove NAME (reviewer1 B2)
 * @version 1.3 - an extension name that is not a plain apt-safe name is dropped, as a system package already
 *                was: the installer hands these to apt as root (specs/shell_command_audit.md U3)
 * @version 1.2 - --apt also emits declared system packages (extra.joinery-system-packages,
 *                plugin requires.packages), so djpeg and the like converge at every root moment
 * @version 1.1 - --active-only means plg_active = 1; plg_status can read 'stale' while a plugin runs
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') {
	http_response_code(403);
	die('This script can only be run from the command line.');
}

$public_html = dirname(__DIR__);

// What the platform does not install, whoever declares it. Required by path:
// there is no class loader here. Without the list nothing is resolved, so a
// tree missing the file installs nothing rather than everything.
if (!is_file($public_html . '/includes/RefusedDependencies.php')) {
	fwrite(STDERR, "list_dependencies: includes/RefusedDependencies.php is missing; nothing resolved\n");
	exit(1);
}
require_once($public_html . '/includes/RefusedDependencies.php');
// Which plugin may ask for which package or extension (host_apps.json). The
// class fails closed on its own: no readable list, no plugin name approved.
if (!is_file($public_html . '/includes/ApprovedDependencies.php')) {
	fwrite(STDERR, "list_dependencies: includes/ApprovedDependencies.php is missing; nothing resolved\n");
	exit(1);
}
require_once($public_html . '/includes/ApprovedDependencies.php');

$args = array_slice($argv ?? ($_SERVER['argv'] ?? array()), 1);
$mode = 'extensions';
$as_apt = false;
$as_json = false;
$active_only = false;
foreach ($args as $arg) {
	switch ($arg) {
		case '--extensions': $mode = 'extensions'; break;
		case '--apt':        $mode = 'extensions'; $as_apt = true; break;
		case '--refused':    $mode = 'refused'; break;
		case '--json':       $as_json = true; break;
		case '--active-only': $active_only = true; break;
		case '--help': case '-h':
			echo "Usage: php utils/list_dependencies.php [--extensions|--apt] [--active-only] [--json]\n";
			exit(0);
		default:
			fwrite(STDERR, "Unknown option: {$arg}\n");
			exit(1);
	}
}

/**
 * Read and decode a JSON file; returns array or null (missing/invalid are
 * both reported to STDERR only for invalid - a plugin without a manifest key
 * is normal, a malformed manifest is a bug worth surfacing).
 */
function ld_read_json($path) {
	if (!is_file($path)) {
		return null;
	}
	$decoded = json_decode(file_get_contents($path), true);
	if ($decoded === null) {
		fwrite(STDERR, "WARNING: invalid JSON in {$path} - skipped\n");
	}
	return $decoded;
}

/** All bundled plugin directories (plugins/{name}/plugin.json present). */
function ld_plugin_manifests($public_html) {
	$manifests = array();
	foreach (glob($public_html . '/plugins/*/plugin.json') as $path) {
		// Only a directory named as a plugin is one. The kept copy of a
		// replaced plugin (<name>.replaced.<time>, install_extension.php) is
		// not, and is not read.
		if (!preg_match('/^[a-z][a-z0-9_]{1,49}$/', basename(dirname($path)))) {
			continue;
		}
		$data = ld_read_json($path);
		if (is_array($data)) {
			$manifests[basename(dirname($path))] = $data;
		}
	}
	ksort($manifests);
	return $manifests;
}

/**
 * Restrict a manifest map to active plugins. Requires an initialised site;
 * exits 2 with a clear message when the framework or database is unavailable
 * so build-time callers never trip over it accidentally.
 */
function ld_filter_active($public_html, $manifests) {
	if (!is_file($public_html . '/includes/PathHelper.php')) {
		fwrite(STDERR, "--active-only: framework not found\n");
		exit(2);
	}
	try {
		require_once($public_html . '/includes/PathHelper.php');
		require_once(PathHelper::getIncludePath('includes/Globalvars.php'));
		require_once(PathHelper::getIncludePath('includes/DbConnector.php'));
		$dblink = DbConnector::get_instance()->get_db_link();
		$stmt = $dblink->prepare("SELECT plg_name FROM plg_plugins WHERE plg_active = 1");
		$stmt->execute();
		$active = $stmt->fetchAll(PDO::FETCH_COLUMN);
	} catch (Throwable $e) {
		fwrite(STDERR, "--active-only: database unavailable (" . $e->getMessage() . ")\n");
		exit(2);
	}
	return array_intersect_key($manifests, array_flip($active));
}

/** Union of required extension names, lowercased, sorted. */
function ld_extensions($public_html, $manifests) {
	$extensions = array();
	$composer = ld_read_json($public_html . '/composer.json');
	if (is_array($composer)) {
		foreach (array_keys($composer['require'] ?? array()) as $package) {
			if (strpos($package, 'ext-') === 0) {
				$extensions[] = strtolower(substr($package, 4));
			}
		}
	}
	foreach ($manifests as $plugin => $manifest) {
		foreach (($manifest['requires']['extensions'] ?? array()) as $ext) {
			// A name on the refused list is left for that filter below, which
			// says the more specific reason.
			$why = RefusedDependencies::extension($ext) === null ? ApprovedDependencies::extension((string)$plugin, $ext) : null;
			if ($why !== null) {
				fwrite(STDERR, "list_dependencies: {$plugin}: not installed: {$why}\n");
				continue;
			}
			$extensions[] = strtolower(trim($ext));
		}
	}
	// An extension name becomes half of an apt package name on the resolver's
	// output, and the installing side runs that through apt as root. A name that
	// is not plain letters, digits and the characters apt allows is dropped here,
	// exactly as ld_system_packages drops a package (specs/shell_command_audit.md U3).
	// A trailing dash is apt's remove, so a name ends in a letter, digit or +.
	$extensions = array_values(array_unique(array_filter($extensions, function ($e) {
		if ($e === '' || !preg_match('/^[a-z0-9][a-z0-9+._-]*[a-z0-9+]$/', $e)) {
			return false;
		}
		$why = RefusedDependencies::extension($e);
		if ($why !== null) {
			fwrite(STDERR, "list_dependencies: refused extension {$e}: {$why}\n");
			return false;
		}
		return true;
	})));
	sort($extensions);
	return $extensions;
}

/**
 * Map an extension name to the apt package to install. Versioned package
 * first (php8.3-{ext}), unversioned fallback (php-{ext}) - emitted as
 * "primary|fallback" so shell callers can try in order. Extensions compiled
 * into php8.3-common/cli (json, pdo, sodium on Ubuntu) map to no package.
 */
function ld_apt_map($extensions) {
	// Extensions bundled with the base php packages - nothing to install.
	$bundled = array('json', 'pdo', 'sodium', 'openssl', 'pcre', 'spl', 'session',
		'ctype', 'fileinfo', 'filter', 'hash', 'iconv', 'tokenizer', 'zlib',
		'posix', 'ftp', 'calendar', 'exif', 'gettext', 'shmop', 'sockets',
		'sysvmsg', 'sysvsem', 'sysvshm');
	// Derive the versioned package prefix from the PHP actually running this
	// script - it is the PHP that will load the extensions, and hardcoding
	// (e.g. "php8.3") would silently rot on the next PHP bump.
	$php = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	$lines = array();
	foreach ($extensions as $ext) {
		if (in_array($ext, $bundled, true)) {
			continue;
		}
		$lines[] = "{$php}-{$ext}|php-{$ext}";
	}
	return $lines;
}

/**
 * System packages the platform needs beyond PHP extensions: root composer.json
 * `extra.joinery-system-packages` (core) plus every plugin's
 * `requires.packages`. Plain apt package names, installed at the same root
 * moments as extensions. A plugin whose host needs more than a package (a
 * daemon, config under /etc) ships a `host_installer` instead.
 */
function ld_system_packages($public_html, $manifests) {
	$packages = array();
	$composer = ld_read_json($public_html . '/composer.json');
	if (is_array($composer)) {
		foreach (($composer['extra']['joinery-system-packages'] ?? array()) as $pkg) {
			$packages[] = strtolower(trim((string)$pkg));
		}
	}
	foreach ($manifests as $plugin => $manifest) {
		foreach (($manifest['requires']['packages'] ?? array()) as $pkg) {
			$why = RefusedDependencies::package($pkg) === null ? ApprovedDependencies::package((string)$plugin, $pkg) : null;
			if ($why !== null) {
				fwrite(STDERR, "list_dependencies: {$plugin}: not installed: {$why}\n");
				continue;
			}
			$packages[] = strtolower(trim((string)$pkg));
		}
	}
	$packages = array_values(array_unique(array_filter($packages, function ($p) {
		if ($p === '' || !preg_match('/^[a-z0-9][a-z0-9+.-]*[a-z0-9+]$/', $p)) {
			return false;
		}
		$why = RefusedDependencies::package($p);
		if ($why !== null) {
			fwrite(STDERR, "list_dependencies: refused package {$p}: {$why}\n");
			return false;
		}
		return true;
	})));
	sort($packages);
	return $packages;
}

$manifests = ld_plugin_manifests($public_html);
if ($active_only) {
	$manifests = ld_filter_active($public_html, $manifests);
}

switch ($mode) {
	case 'extensions':
		$extensions = ld_extensions($public_html, $manifests);
		$output = $extensions;
		if ($as_apt) {
			// Declared system packages ride on the same apt line format, with
			// no fallback name: the one name is the package.
			$output = ld_apt_map($extensions);
			foreach (ld_system_packages($public_html, $manifests) as $pkg) {
				$output[] = $pkg . '|' . $pkg;
			}
		}
		if ($as_json) {
			echo json_encode($output, JSON_PRETTY_PRINT) . "\n";
		} else {
			foreach ($output as $line) {
				echo $line . "\n";
			}
		}
		break;
	case 'refused':
		// The extension names the platform does not run, for the root step
		// that removes one an earlier install left (_remove_refused_packages.sh).
		$names = array_keys(RefusedDependencies::EXTENSIONS);
		sort($names);
		if ($as_json) {
			echo json_encode($names, JSON_PRETTY_PRINT) . "\n";
		} else {
			// One recognisable line each: the reader acts on these as root,
			// and takes no other line of this output for a name.
			foreach ($names as $name) {
				echo 'refuse-extension ' . $name . "\n";
			}
		}
		break;
}
exit(0);
