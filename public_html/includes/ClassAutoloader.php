<?php
/**
 * ClassAutoloader — resolves platform classes by name.
 *
 * Core `includes/` classes are 1:1 with their filename. Model classes are not
 * (class `Product` lives in `data/products_class.php`), so the rest of the
 * answer comes from a class => filepath map built by tokenizing every core and
 * active-plugin `includes/` and `data/` file. Tokenizing means the map is built
 * without executing any of the mapped files.
 *
 * The map is cached (APCu under the web server, a JSON file under the site
 * root's cache/ directory on CLI, where APCu is not enabled) together with a
 * fingerprint of the tree it was built from. A lookup miss rebuilds the map
 * once and retries when the tree has changed since — so a class added after
 * the cache was written resolves without a cache flush — and costs only a
 * stat walk when it has not, which is what a probe for a class that does not
 * exist here (an inactive plugin's) comes to.
 *
 * @version 1.18.0 - only the account the cache directory belongs to writes the map there; any other keeps the map it
 *   built for its own run (cache_write())
 * @version 1.17.0 - a map built from a tree written to while it was scanned (from a second before the scan began
 *   to a second after it ended) is used for its request and never cached: file times have one-second grain, so a
 *   file still being written as the scan read it left a map without its class that every later check took as current
 * @version 1.16.0 - restrictToCore($plugin): a core-only process may name one plugin whose includes/ and data/
 *   classes resolve beside core's while that plugin is active, fixed by the first call; for root's tools that are a plugin's own
 *   (RootEntry::PLUGIN_PAIRS, specs/root_loads_no_plugin_class.md D5, WP9 part 3)
 * @version 1.15.0 - classesUnder(): the classes declared under given directories, read as text, for a caller
 *   that must know what a plugin declares before the plugin is active (PluginContracts, specs/declared_registration.md WP1)
 * @version 1.14.0 - a process running as root never reads or writes the cached map: it scans the tree itself
 *   (skips_cache()). The cache is a file the web user writes, and it named any plugin's file for any class to
 *   whoever read it; flush() still deletes it. Under restrictToCore() a cached map is cut down to core's
 *   classes (core_part()) and only a file under core includes/ or data/ is required (trusted_roots()), so a
 *   warm cache no longer hands a core-only process every plugin's classes
 *   (specs/root_loads_no_plugin_class.md WP3); useCacheFileForTest()
 * @version 1.13.0 - a process running as root takes a core includes/ class from core, never from the theme chain
 *   (theme_aware_path()); useRootForTest() (specs/no_plugin_root.md B8, second step)
 * @version 1.12.0 - a process running as root never loads a plugin's own vendor/ (loadPluginVendor(),
 *   requirePluginVendor()): root runs no library a plugin ships (specs/no_plugin_root.md B8, first step)
 * @version 1.11.1 - a miss raised while plugins' autoload.php files are being required (a files entry needing
 *   another plugin's class) is answered from the loaders already kept, not dropped (reviewer2 C10)
 * @version 1.11.0 - a library class that extends or implements another library class loads (the re-entry guard
 *   covers only the require phase); requirePluginVendor() for a function-only library; a loader a throwing `files`
 *   entry left registered is taken out; a plugin whose sandboxing cannot be asked is never loaded (reviewer2 C1-C3, C7)
 * @version 1.10.0 - loadPluginVendor(): a namespaced miss is offered to the libraries an active plugin ships in its
 *   own vendor/ (specs/plugin_own_vendor.md WP2). Never a sandboxed plugin's, never under restrictToCore(); each
 *   plugin's autoload.php is required once, in a try, its loader unregistered and asked after core's, by plugin
 *   name; forgetPlugin() parks a loader rather than dropping it
 * @version 1.9.0 - theme_aware_path() takes only a name some theme or plugin also ships to the theme chain
 *   (overridable()); every other core class resolves without a setting, so a cached page opens no database link
 * @version 1.8.0 - the map is read from APCu through ApcuStore::fetch(): a planted object is never built (unseal_daemon.md C4)
 * @version 1.7.0 - a mapped path is required only when it is a .php file whose real path lies under core
 *   includes/ or data/, or a plugin's includes/ or data/ (v1_key_retirement C1, 11-02). The map is data the
 *   web user writes (APCu, cache/class_map.json), so without the check a planted map entry named the file
 *   every request ran. A refused entry is logged once per process and makes the miss rebuild the map,
 *   which rewrites the cache from the tree, even after an ordinary miss spent the process's rebuild.
 * @version 1.6.0 - a miss is offered to SandboxModels last, which declares the
 *   models an active sandboxed plugin's manifest names (they have no file)
 * @version 1.5.0 - a cached map is a site's and a plugin set's (B47, 10-10). The APCu key names the site
 *   root: every site on a host shares one PHP-FPM pool, and two sites on one release fingerprint alike, so
 *   one site loaded its classes from the other's tree. The map carries the active plugins it was built
 *   for (PluginHelper::activePluginNames) and is used only while they are still the active set, so a map
 *   built for another set — by a request that could not read the set, by another site — is rebuilt on the
 *   next request instead of standing for its TTL; getjoinery's server_manager classes stopped resolving
 *   after a restart that way. A set that cannot be read is never cached (it used to read as "none"), and
 *   a rebuild's fingerprint is taken over the directories it scanned, not a second reading of the set:
 *   the two readings straddled Postgres coming up, so a map with no plugin classes was cached under the
 *   full set's fingerprint and every later check matched it.
 * @version 1.4.0 - allowPlugin()/forgetPlugin(): a plugin's own install lets its classes resolve while its
 *   migrations run, before it is active; nothing is cached, and every other caller keeps the rule
 * @version 1.3.0 - a lookup miss no longer rebuilds the map on every request:
 *   the cached map carries a fingerprint of the scanned tree (file count and
 *   mtimes, a 6 ms stat walk), and a miss rebuilds only when the tree has
 *   changed since the map was built — an absent class costs a walk, not a
 *   482 ms tokenize of every file. The TTL check also revalidates by
 *   fingerprint instead of rebuilding. The same scan records each model's
 *   `static $prefix`, served by modelPrefixes(), so FormWriter can find the
 *   model owning a field without loading every data class on the platform.
 * @version 1.2.0 - the cached map is cache/class_map.json, read with
 *   json_decode. It was cache/class_map.php, a PHP file the web user wrote and
 *   this class `include`d on every request — code the pool both writes and
 *   executes, which is what specs/implemented/read_only_tree.md removes. A class_map.php
 *   left by an earlier release is deleted on the first read.
 * @version 1.1.0 - restrictToCore(): the extraction subprocess resolves core
 *   classes only, never touching the theme chain or the plugin registry, both
 *   of which need the settings and the database it must not have
 * @version 1.0.0
 */
class ClassAutoloader {

	/** Bump when the map's shape changes so stale caches are ignored. */
	const CACHE_KEY = 'joinery_class_map_v3';

	/** Seconds a cached map is trusted before its fingerprint is rechecked. */
	const CACHE_TTL = 600;

	/** APCu key of the overridable class names (overridable()). */
	const OVERRIDABLE_KEY = 'joinery_overridable_classes_v1';

	private static $registered = false;
	private static $map = null;
	/** prefix => class names declaring `static $prefix` with that value. */
	private static $prefixes = null;
	/** Fingerprint of the tree the current map was built from. */
	private static $stamp = null;
	/** The active plugins the current map was built for, sorted. */
	private static $plugins = null;
	/** Core class names a theme or plugin also ships (overridable()), per process. */
	private static $overridable = null;
	/** True while the cache is being read (entry()), against re-entry. */
	private static $entering = false;
	private static $rebuilt = false;
	private static $resolving_theme_chain = false;
	private static $core_only = false;
	/** The one plugin whose classes a core-only process also resolves (restrictToCore($plugin)), or null. */
	private static $core_plugin = null;
	/** True while a miss is being offered to SandboxModels, against re-entry. */
	private static $in_sandbox_lookup = false;
	/** class => filepath for plugins allowed in before activation (allowPlugin), never cached. */
	private static $allowed = array();
	/** plugin name => the classes allowPlugin() added for it. */
	private static $allowed_by_plugin = array();
	/** Real paths of the directories a mapped file may live under (trusted_roots()), per process. */
	private static $trusted_roots = null;
	/** True once this process refused a mapped path: the map is not the tree's, so a miss rebuilds it. */
	private static $refused = false;
	/** Paths already logged as refused, so a poisoned map logs once per process, not once per lookup. */
	private static $refused_logged = array();

	/** plugin name => composer ClassLoader for its own vendor/, unregistered, asked by loadPluginVendor(). */
	private static $vendor_loaders = array();
	/** plugin name => true once its vendor/autoload.php was tried, whatever came of it. */
	private static $vendor_tried = array();
	/** Plugin names with a vendor/autoload.php on disk, or null until looked. */
	private static $vendor_candidates = null;
	/** True while loadPluginVendor() works out who is eligible and requires their autoload.php, against re-entry. */
	private static $in_vendor_lookup = false;
	/** The eligible list the last completed lookup worked out, for a miss raised while requiring. */
	private static $vendor_last_eligible = array();
	/** @var array|null tests: ['plugins_dir' => path, 'eligible' => names or fn(): names, 'sandboxed' => names, 'root' => bool] */
	private static $vendor_test = null;
	/** @var bool|null tests: what runs_as_root() answers (useRootForTest()), or null for the real user. */
	private static $root_for_test = null;
	/** @var string|null tests: the cache file to use in place of the site's (useCacheFileForTest()). */
	private static $cache_file_for_test = null;

	/**
	 * Register the autoloader. Safe to call repeatedly.
	 */
	public static function register() {
		if (self::$registered) {
			return;
		}
		self::$registered = true;
		spl_autoload_register(array(__CLASS__, 'load'));
		// After load(), and after core's own composer loader, which composer
		// prepends: core's copy of a library always wins.
		spl_autoload_register(array(__CLASS__, 'loadPluginVendor'));
	}

	/**
	 * Offer a namespaced miss to the libraries plugins ship in their own
	 * vendor/ (specs/plugin_own_vendor.md).
	 *
	 * Which plugins: the active ones and any let in by allowPlugin(), never a
	 * sandboxed one (its code runs only in the jail, and composer's autoload.php
	 * runs a package's `files` entries the moment it is required). Nothing at
	 * all under restrictToCore(), and nothing in a process running as root
	 * (runs_as_root()). A site whose plugins carry no vendor/ pays one
	 * glob per request that has a namespaced miss (statics reset with each FPM
	 * request), and nothing more. Once any plugin ships a vendor/, such a miss
	 * reads the active plugins, so a cached page can then open a database link.
	 *
	 * Each plugin's autoload.php is required at most once per process, inside a
	 * try: a library that throws costs that plugin, logged once, never the
	 * request. The loader composer returns is unregistered at once (composer
	 * prepends it, which would put the plugin's copy of a shared library ahead
	 * of core's mid-request) and asked from here, in plugin-name order. A
	 * plugin's own ComposerAutoloaderInitJoineryPlugin_<name> class already
	 * declared by some other file means two trees collide; that plugin is
	 * skipped, since a second declaration is a fatal no catch stops.
	 *
	 * @param string $class
	 */
	public static function loadPluginVendor($class) {
		if (self::$core_only || strpos($class, '\\') === false || self::runs_as_root()) {
			return;
		}
		$candidates = self::vendor_candidates();
		if (empty($candidates) && empty(self::$vendor_loaders)) {
			return;
		}
		// The guard covers working out who is eligible and requiring their
		// autoload.php (a package's `files` entry may raise a miss of its own).
		// It does not cover asking the loaders: including a class that extends
		// or implements another library class raises a nested miss, which must
		// reach the same loaders (reviewer2 C1).
		if (self::$in_vendor_lookup) {
			$eligible = self::$vendor_last_eligible;
		} else {
			self::$in_vendor_lookup = true;
			try {
				$eligible = self::vendor_eligible();
				// Set before the requires: a files entry run by one of them may
				// need a class from a plugin already required (reviewer2 C10).
				self::$vendor_last_eligible = $eligible;
				foreach ($eligible as $name) {
					if (!isset(self::$vendor_tried[$name]) && isset($candidates[$name])) {
						self::$vendor_tried[$name] = true;
						self::require_plugin_vendor($name);
					}
				}
			} finally {
				self::$in_vendor_lookup = false;
			}
		}
		foreach ($eligible as $name) {
			if (isset(self::$vendor_loaders[$name]) && self::$vendor_loaders[$name]->loadClass($class)) {
				if (self::defined_now($class)) {
					return;
				}
			}
		}
	}

	/**
	 * Load a plugin's own vendor/ now, for a library used only through
	 * functions (composer's `files` entries), which no class miss would load.
	 * A plugin calls this; it never requires its vendor/autoload.php itself,
	 * since composer would then leave its loader first in line, ahead of
	 * core's (reviewer2 C2). Returns whether the plugin's libraries are loaded.
	 * Refused for a plugin that is not active or let in, or is sandboxed, and
	 * for any plugin in a process running as root.
	 */
	public static function requirePluginVendor($name) {
		$name = (string)$name;
		if (self::$core_only || self::runs_as_root() || !in_array($name, self::vendor_eligible(), true)) {
			return false;
		}
		if (!isset(self::$vendor_tried[$name])) {
			self::$vendor_tried[$name] = true;
			self::require_plugin_vendor($name);
		}
		return isset(self::$vendor_loaders[$name]);
	}

	/**
	 * Whether this process runs as root. Root loads no plugin's vendor/ (a
	 * composer autoload.php runs a package's `files` entries the moment it is
	 * required) and takes no core includes/ class from the theme chain: the
	 * web user can write a theme's and a plugin's folder. A tool that needs
	 * either runs as the web user. Tests set it with useRootForTest(), or the
	 * 'root' key of usePluginVendorForTest().
	 */
	private static function runs_as_root() {
		if (self::$root_for_test !== null) {
			return self::$root_for_test;
		}
		if (self::$vendor_test !== null && array_key_exists('root', self::$vendor_test)) {
			return (bool)self::$vendor_test['root'];
		}
		return function_exists('posix_geteuid') && posix_geteuid() === 0;
	}

	/** Plugin names whose folder holds vendor/autoload.php, looked for once per process (allowPlugin() looks again). */
	private static function vendor_candidates() {
		if (self::$vendor_candidates === null) {
			$found = array();
			foreach ((array)glob(self::vendor_plugins_dir() . '/*/vendor/autoload.php') as $path) {
				$found[basename(dirname(dirname($path)))] = true;
			}
			self::$vendor_candidates = $found;
		}
		return self::$vendor_candidates;
	}

	/**
	 * The plugins whose vendor/ may answer now, sorted: active or allowed in,
	 * not sandboxed. Asked on every miss, so a plugin activated or allowed in
	 * mid-process is seen; an active set that cannot be read counts only the
	 * allowed plugins, and nothing is remembered from that answer.
	 */
	private static function vendor_eligible() {
		if (self::$vendor_test !== null) {
			$eligible = self::$vendor_test['eligible'] ?? array();
			$names = (array)(is_callable($eligible) ? $eligible() : $eligible);
		} else {
			$complete = true;
			$names = self::active_plugins($complete);
		}
		$names = array_merge($names, array_keys(self::$allowed_by_plugin));
		$out = array();
		foreach (array_unique($names) as $name) {
			$name = (string)$name;
			if ($name === '' || $name[0] === '.' || $name !== basename($name)) {
				continue;
			}
			if (self::vendor_is_sandboxed($name)) {
				continue;
			}
			$out[] = $name;
		}
		sort($out, SORT_STRING);
		return $out;
	}

	private static function vendor_is_sandboxed($name) {
		if (self::$vendor_test !== null) {
			return in_array($name, (array)(self::$vendor_test['sandboxed'] ?? array()), true);
		}
		if (!class_exists('SandboxPlugins')) {
			// The question cannot be asked: never load it (reviewer2 C7).
			return true;
		}
		return SandboxPlugins::isSandboxedDir(self::vendor_plugins_dir() . '/' . $name);
	}

	private static function vendor_plugins_dir() {
		return self::$vendor_test !== null
			? rtrim((string)self::$vendor_test['plugins_dir'], '/')
			: rtrim(PathHelper::getIncludePath('plugins'), '/');
	}

	/** Require one plugin's vendor/autoload.php under its own trust rule, and keep its loader. */
	private static function require_plugin_vendor($name) {
		$plugin_dir = self::vendor_plugins_dir() . '/' . $name;
		$vendor = $plugin_dir . '/vendor';
		$autoload = $vendor . '/autoload.php';
		$real_plugin = realpath($plugin_dir);
		$real_vendor = realpath($vendor);
		// Computed, never read from the map: the path must be this plugin's own
		// vendor/autoload.php, and neither vendor nor autoload.php a link.
		if ($real_plugin === false || $real_vendor === false || is_link($vendor) || is_link($autoload)
				|| $real_vendor !== $real_plugin . '/vendor'
				|| realpath($autoload) !== $real_vendor . '/autoload.php' || !is_file($autoload)) {
			error_log('[ClassAutoloader] plugin ' . $name . ': vendor/autoload.php is not the plugin\'s own file; not loaded');
			return;
		}
		$init = 'ComposerAutoloaderInitJoineryPlugin_' . $name;
		try {
			if (class_exists($init, false)) {
				// Declared already: by this plugin requiring its own autoload.php
				// (keep that loader), or by another tree (a collision: skip).
				$file = (new ReflectionClass($init))->getFileName();
				if ($file === false || realpath($file) !== $real_vendor . '/composer/autoload_real.php') {
					error_log('[ClassAutoloader] plugin ' . $name . ': ' . $init . ' is already declared by another file; its vendor/ is not loaded');
					return;
				}
				$loader = $init::getLoader();
			} else {
				$loader = require $autoload;
			}
			if (!is_object($loader) || !method_exists($loader, 'loadClass')) {
				error_log('[ClassAutoloader] plugin ' . $name . ': vendor/autoload.php returned no class loader; not used');
				return;
			}
			if (method_exists($loader, 'unregister')) {
				$loader->unregister();
			}
			self::$vendor_loaders[$name] = $loader;
		} catch (Throwable $e) {
			// Composer registers its loader (first in line) before it runs the
			// `files` entries, so a throwing entry leaves it registered: take it
			// out again (reviewer2 C3). The plugin's loader is not used after a
			// failed `files` entry: its libraries are half set up.
			if (class_exists($init, false)) {
				try {
					$file = (new ReflectionClass($init))->getFileName();
					if ($file !== false && realpath($file) === $real_vendor . '/composer/autoload_real.php') {
						$stuck = $init::getLoader();
						if (is_object($stuck) && method_exists($stuck, 'unregister')) {
							$stuck->unregister();
						}
					}
				} catch (Throwable $ignored) {
				}
			}
			error_log('[ClassAutoloader] plugin ' . $name . ': loading vendor/ failed (' . get_class($e) . ': '
				. $e->getMessage() . '); skipped');
		}
	}

	/**
	 * Whether this process builds its map itself and leaves the cached one
	 * alone: a process running as root. The cached map is data the web user
	 * writes (APCu under the web server, cache/class_map.json on the command
	 * line), and whoever reads it requires the file it names for a class.
	 * Root must not take a file name from the web user. It writes no map
	 * either: its file would be one the web user's processes could not
	 * replace.
	 */
	private static function skips_cache() {
		return self::runs_as_root();
	}

	/**
	 * A cached map cut down to core: the entries whose file is under core
	 * includes/ or data/, and the prefixes of the models that remain. What a
	 * core-only process takes from a map built for the whole site. The check
	 * that counts is trusted_path() when a file is required; this keeps the
	 * map itself truthful (a plugin's class is not in it).
	 */
	private static function core_part(array $cached) {
		$starts = array();
		foreach (array('includes', 'data') as $sub) {
			$dir = PathHelper::getIncludePath($sub);
			$starts[rtrim($dir, '/') . '/'] = true;
			$real = realpath($dir);
			if ($real !== false) {
				$starts[$real . '/'] = true;
			}
		}
		$map = array();
		foreach ($cached['map'] as $class => $path) {
			if (!is_string($path) || strpos($path, '/../') !== false) {
				continue;
			}
			foreach ($starts as $start => $unused) {
				if (strncmp($path, $start, strlen($start)) === 0) {
					$map[$class] = $path;
					break;
				}
			}
		}
		$prefixes = array();
		foreach ($cached['prefixes'] as $prefix => $classes) {
			$kept = array_values(array_filter((array)$classes, function ($class) use ($map) {
				return is_string($class) && isset($map[$class]);
			}));
			if ($kept) {
				$prefixes[$prefix] = $kept;
			}
		}
		$cached['map'] = $map;
		$cached['prefixes'] = $prefixes;
		return $cached;
	}

	/** Use this file as the cached map for the rest of the process, or null for the site's. CLI only. */
	public static function useCacheFileForTest(?string $file) {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('ClassAutoloader::useCacheFileForTest is for test processes only.');
		}
		self::$cache_file_for_test = $file;
	}

	/** Answer runs_as_root() with this for the rest of the process, or null for the real user. CLI only. */
	public static function useRootForTest(?bool $root) {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('ClassAutoloader::useRootForTest is for test processes only.');
		}
		self::$root_for_test = $root;
	}

	/**
	 * Point loadPluginVendor() at a fixture plugins folder with a fixed list of
	 * eligible and sandboxed plugins, or null to go back to the site's. Forgets
	 * every loader it kept. CLI only.
	 */
	public static function usePluginVendorForTest(?array $setup) {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('ClassAutoloader::usePluginVendorForTest is for test processes only.');
		}
		self::$vendor_test = $setup;
		self::$vendor_candidates = null;
		self::$vendor_loaders = array();
		self::$vendor_tried = array();
		self::$vendor_last_eligible = array();
	}

	/**
	 * Answer for core classes only, from the filesystem alone. For a process
	 * that must never read settings or open the database — the extraction
	 * subprocess (utils/extract_document_text.php) — the theme chain and the
	 * active-plugin set are both off limits: resolving either loads Globalvars,
	 * and under the parser jail the config file is not readable, so that load
	 * is a fatal error rather than an exception. A plugin's sandbox parser is
	 * handed to that process by file path instead.
	 *
	 * A core-only process that is not root still reads the cached map, cut
	 * down to core (core_part()). That is sound only while such a process is
	 * no more privileged than whoever writes the cache; root never reads it
	 * (skips_cache()). From here on only core's two directories are trusted,
	 * so allowPlugin() after this call loads nothing: its classes are refused
	 * by trusted_path(), and each ask costs a scan.
	 *
	 * $plugin names one plugin whose includes/ and data/ classes resolve
	 * beside core's, for a tool that is that plugin's own entry file and has
	 * to stay core-only otherwise (RootEntry::PLUGIN_PAIRS). They resolve only
	 * while the plugin is active, as in any other process, so class_exists()
	 * of one of them is still the answer to "is this plugin switched on
	 * here": the active set is read when the map is first built, not here,
	 * which is before the database can be asked. Where the set cannot be read
	 * the map is core's alone for the run, and that is logged. Core still
	 * wins a name both declare. Nothing else of the plugin is let in: not its
	 * vendor/, not a theme. The first call in a process fixes the
	 * answer: a later call cannot add a plugin or change which one, so code
	 * that runs afterwards cannot widen what the process loads.
	 *
	 * @param string|null $plugin the plugin's directory name, or null for core alone
	 */
	public static function restrictToCore($plugin = null) {
		if (!self::$core_only) {
			$name = $plugin === null ? '' : (string)$plugin;
			self::$core_plugin = preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]*$/', $name) === 1 ? $name : null;
		}
		self::$core_only = true;
		// Only core's two directories, and the named plugin's, are trusted from here on.
		self::$trusted_roots = null;
		self::$map = null;
		self::$prefixes = null;
		self::$stamp = null;
		self::$plugins = null;
	}

	/**
	 * Let one plugin's classes resolve before it is active, for this process,
	 * until forgetPlugin(). The one caller is the plugin's own install: its
	 * migrations run before activation and use its classes. Everything else
	 * keeps the rule that an inactive plugin's classes do not resolve. Has no
	 * effect under restrictToCore(), which trusts core's directories alone.
	 *
	 * @param string $plugin the plugin's directory name
	 */
	public static function allowPlugin($plugin) {
		$plugin = basename((string)$plugin);
		if ($plugin === '' || isset(self::$allowed_by_plugin[$plugin])) {
			return;
		}
		// The plugin's directory may be newer than this process's list of
		// trusted directories (unpacked, then installed, in one script).
		self::$trusted_roots = null;
		$map = array();
		$prefixes = array();
		foreach (array('includes', 'data') as $sub) {
			$dir = PathHelper::getIncludePath('plugins/' . $plugin . '/' . $sub);
			if (is_dir($dir)) {
				self::scan_directory($dir, $map, $prefixes);
			}
		}
		self::$allowed_by_plugin[$plugin] = array_keys($map);
		self::$allowed = array_merge(self::$allowed, $map);
		// A plugin unpacked since this process looked may carry a vendor/.
		self::$vendor_candidates = null;
	}

	/**
	 * End allowPlugin() for this plugin. Classes already loaded stay loaded.
	 * Its vendor/ loader is parked, not dropped: kept but not asked until the
	 * plugin is eligible again (activated in the same process, say), when it
	 * answers without a second require.
	 */
	public static function forgetPlugin($plugin) {
		$plugin = basename((string)$plugin);
		foreach (self::$allowed_by_plugin[$plugin] ?? array() as $class) {
			unset(self::$allowed[$class]);
		}
		unset(self::$allowed_by_plugin[$plugin]);
	}

	/**
	 * Resolve one class name to a file and require it.
	 *
	 * @param string $class
	 */
	public static function load($class) {
		// Namespaced code brings its own loader; this map is flat by design.
		if (strpos($class, '\\') !== false) {
			return;
		}
		if ($class === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class)) {
			return;
		}

		// Fast path: classes under includes/ are 1:1 by filename, so most core
		// classes resolve without building the map at all.
		//
		// The lookup goes through the theme chain rather than straight to the
		// core file, because a handful of these classes are the ones a theme
		// replaces by shipping its own includes/{Class}.php — PublicPage and
		// FormWriter. Loading the core file for those would silently install
		// the wrong markup for the whole request.
		$direct = self::theme_aware_path($class);
		if ($direct !== null) {
			require_once($direct);
			if (self::defined_now($class)) {
				return;
			}
		}

		$map = self::map();
		if (isset($map[$class]) && ($path = self::trusted_path($map[$class])) !== null) {
			require_once($path);
			if (self::defined_now($class)) {
				return;
			}
		}

		// A plugin let in before activation (allowPlugin): its own install.
		if (isset(self::$allowed[$class]) && ($path = self::trusted_path(self::$allowed[$class])) !== null) {
			require_once($path);
			if (self::defined_now($class)) {
				return;
			}
		}

		// Miss against a cached map: the class may have been added since the
		// map was written — or it may simply not exist (a probe for an
		// optional plugin's class). Only a tree that has changed since the map
		// was built can hold a class the map does not know, so an unchanged
		// tree answers the miss with a stat walk rather than a rebuild. A map
		// that named a file outside the tree is not the tree's map whatever its
		// fingerprint says, and is rebuilt too, which rewrites the cache. Once
		// per process either way.
		if (!self::$rebuilt) {
			self::$rebuilt = true;
			if (self::$stamp === null || self::$refused || self::fingerprint() !== self::$stamp) {
				$map = self::rebuild();
				if (isset($map[$class]) && ($path = self::trusted_path($map[$class])) !== null) {
					require_once($path);
				}
			}
		}

		// A model an active sandboxed plugin declares in its manifest has no
		// file: it is declared on first use (SandboxModels). Never nested, so
		// a class the lookup itself needs cannot loop back here.
		if (!self::$core_only && !self::$in_sandbox_lookup && !self::defined_now($class)) {
			self::$in_sandbox_lookup = true;
			try {
				SandboxModels::autoload($class);
			} catch (Throwable $e) {
				error_log('[ClassAutoloader] sandboxed model lookup for ' . $class . ' failed: ' . $e->getMessage());
			} finally {
				self::$in_sandbox_lookup = false;
			}
		}
	}

	/**
	 * The real path of a mapped file when it may be required, NULL when not.
	 *
	 * The map is data the web user writes — APCu under the web server,
	 * cache/class_map.json on CLI — and this class requires whatever file it
	 * names. Code that ran once in a worker could store a map naming its own
	 * file for a class every request loads, and run again in every request on
	 * every worker. So a path is required only when it has the shape the map
	 * is built from (scan_roots()): a .php file whose real path lies under
	 * core includes/ or data/, or a plugin's includes/ or data/. Real paths on
	 * both sides, so `..` and symlinks resolve first and a site root reached
	 * through a symlink still matches. The .php suffix keeps out the data files
	 * those directories also hold, which require would echo into the response.
	 * The check is on the shape, not on the active-plugin list, because that
	 * list comes from the database, which the same code could write.
	 *
	 * @param mixed $path
	 * @return string|null
	 */
	private static function trusted_path($path) {
		if (!is_string($path) || $path === '' || strtolower(substr($path, -4)) !== '.php') {
			self::refuse($path);
			return null;
		}
		$real = realpath($path);
		if ($real === false || !is_file($real)) {
			// No file there. Under a trusted directory that is a stale map (a
			// file removed since it was built, which the fingerprint answers);
			// anywhere else it is a planted entry whose file is not written yet,
			// and the map is rebuilt now rather than when the file appears.
			$dir = realpath(dirname($path));
			if ($dir === false || !self::under_trusted_root($dir . '/')) {
				self::refuse($path);
			}
			return null;
		}
		if (self::under_trusted_root($real)) {
			return $real;
		}
		self::refuse($path);
		return null;
	}

	/** True when a real path lies under one of trusted_roots(). */
	private static function under_trusted_root($real) {
		foreach (self::trusted_roots() as $root) {
			if (strncmp($real, $root . '/', strlen($root) + 1) === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Real paths of core includes/ and data/ and of every plugin directory's
	 * includes/ and data/, active or not: activity is the database's answer,
	 * and the shape check must not lean on it. A core-only process trusts
	 * core's two alone, and those of the one plugin it named
	 * (restrictToCore($plugin)), so a map entry naming any other plugin's
	 * file is refused there whoever wrote the map.
	 *
	 * @return string[]
	 */
	private static function trusted_roots() {
		if (self::$trusted_roots === null) {
			$dirs = array(PathHelper::getIncludePath('includes'), PathHelper::getIncludePath('data'));
			$plugin_dirs = self::$core_only
				? (self::$core_plugin === null ? array() : array(PathHelper::getIncludePath('plugins/' . self::$core_plugin)))
				: (array)glob(PathHelper::getIncludePath('plugins') . '/*', GLOB_ONLYDIR);
			foreach ($plugin_dirs as $plugin_dir) {
				$dirs[] = $plugin_dir . '/includes';
				$dirs[] = $plugin_dir . '/data';
			}
			$roots = array();
			foreach ($dirs as $dir) {
				$real = realpath($dir);
				if ($real !== false && is_dir($real)) {
					$roots[] = $real;
				}
			}
			self::$trusted_roots = $roots;
		}
		return self::$trusted_roots;
	}

	/**
	 * Note a refused map entry: logged once per path per process, and the miss
	 * it causes rebuilds. The once-per-process rebuild is handed back here even
	 * when an ordinary miss earlier in the process spent it, so a request that
	 * probed for an absent class first still loads the class and heals the
	 * cache (reviewer2 B1). A rebuilt map comes from the tree and refuses
	 * nothing, so this cannot loop.
	 */
	private static function refuse($path) {
		self::$refused = true;
		self::$rebuilt = false;
		$key = is_string($path) ? $path : gettype($path);
		if (!isset(self::$refused_logged[$key])) {
			self::$refused_logged[$key] = true;
			error_log('[ClassAutoloader] refused a mapped path outside the tree\'s includes/ and data/: ' . substr($key, 0, 300));
		}
	}

	/**
	 * Where an `includes/{Class}.php` file resolves for this request: the
	 * active theme's copy if it has one, then a plugin's, then core's. Returns
	 * NULL when no such file exists anywhere.
	 *
	 * @param string $class
	 * @return string|null
	 */
	private static function theme_aware_path($class) {
		$file = $class . '.php';
		$core = PathHelper::getIncludePath('includes/' . $file);

		// A name with no core file is not an includes/ class at all — a model,
		// or nothing. Checked first so the theme chain is only consulted for
		// the couple of hundred names it could possibly answer for.
		if (!is_file($core)) {
			return null;
		}

		// Resolving the theme chain reads settings and theme metadata, which can
		// itself want a class. One level in, answer from core rather than
		// recursing. A core-only process never consults the chain at all, and
		// neither does one running as root: a theme's or plugin's copy of a
		// core class is a file the web user can write.
		if (self::$resolving_theme_chain || self::$core_only || self::runs_as_root()) {
			return $core;
		}

		// Only a name some theme or plugin also ships can resolve anywhere but
		// core. Every other name is answered here, without the theme chain and
		// so without the setting it reads: a request served from the page
		// cache loads core classes and never opens a database connection.
		if (!isset(self::overridable()[$class])) {
			return $core;
		}

		self::$resolving_theme_chain = true;
		try {
			return PathHelper::getThemeFilePath($file, 'includes');
		} catch (Throwable $e) {
			return $core;
		} finally {
			self::$resolving_theme_chain = false;
		}
	}

	/**
	 * The core includes/ class names that some theme or plugin also ships as
	 * includes/{Class}.php, as name => true: the only names theme_aware_path()
	 * takes to the theme chain. Every theme and every plugin directory counts,
	 * active or not, so the answer needs no setting and no database.
	 *
	 * Kept in APCu for CACHE_TTL seconds, so a theme's first override of a
	 * core class can go unseen that long, the same wait as a new class file.
	 * rebuild() and flush() drop it. Without APCu it is scanned once per
	 * process.
	 *
	 * @return array
	 */
	private static function overridable() {
		if (self::$overridable !== null) {
			return self::$overridable;
		}
		$apcu = self::apcu_available();
		if ($apcu) {
			$ok = false;
			require_once(__DIR__ . '/ApcuStore.php');
			$cached = ApcuStore::fetch(self::overridable_key(), $ok);
			if ($ok && is_array($cached)) {
				return self::$overridable = $cached;
			}
		}
		$names = array();
		foreach (array('theme', 'plugins') as $kind) {
			foreach ((array)glob(PathHelper::getIncludePath($kind) . '/*/includes/*.php') as $file) {
				$name = basename($file, '.php');
				if (is_file(PathHelper::getIncludePath('includes/' . $name . '.php'))) {
					$names[$name] = true;
				}
			}
		}
		if ($apcu) {
			apcu_store(self::overridable_key(), $names, self::CACHE_TTL);
		}
		return self::$overridable = $names;
	}

	private static function overridable_key() {
		return self::OVERRIDABLE_KEY . ':' . md5(PathHelper::getSiteRoot());
	}

	private static function forget_overridable() {
		self::$overridable = null;
		if (self::apcu_available()) {
			apcu_delete(self::overridable_key());
		}
	}

	/**
	 * The class => filepath map, from cache when available.
	 *
	 * @return array
	 */
	public static function map() {
		if (self::$map === null) {
			self::entry();
		}
		return self::$map ?? array();
	}

	/**
	 * Every class, interface, trait and enum declared under the given
	 * directories, name => path, first declaration winning. Files are
	 * tokenized, never executed, and nothing is cached or added to the map: a
	 * caller asks this about a plugin that is not active, whose classes the
	 * map deliberately leaves out.
	 *
	 * @param string[] $directories
	 * @return array name => path
	 */
	public static function classesUnder(array $directories) {
		$found = array();
		$prefixes = array();
		foreach ($directories as $directory) {
			self::scan_directory((string)$directory, $found, $prefixes);
		}
		return $found;
	}

	/**
	 * Model prefix => the class names declaring `static $prefix` with that
	 * value, for every model the map covers (core and active plugins). A
	 * prefix shared by several models lists each of them; the caller decides
	 * which owns the field it holds.
	 *
	 * @return array
	 */
	public static function modelPrefixes() {
		if (self::$prefixes === null) {
			self::entry();
		}
		return self::$prefixes ?? array();
	}

	/**
	 * Populate the map, prefixes and stamp from the cache, or by scanning.
	 */
	private static function entry() {
		// Reading the cache asks for the active plugin set (settings, the
		// database). A class that asking needs, and that is not a 1:1 includes/
		// file, must not re-enter here and loop: it gets an empty map for that
		// one nested lookup, and the outer read carries on.
		if (self::$entering) {
			return;
		}
		self::$entering = true;
		try {
			self::entry_once();
		} finally {
			self::$entering = false;
		}
	}

	private static function entry_once() {
		// A core-only process that also loads one plugin scans too: the
		// cached map is cut down to core for it, and would lack that plugin.
		if (self::skips_cache() || self::$core_plugin !== null) {
			self::rebuild();
			return;
		}
		$cached = self::cache_read();
		if (is_array($cached) && self::$core_only) {
			$cached = self::core_part($cached);
		}
		if (is_array($cached)) {
			self::$map = $cached['map'];
			self::$prefixes = $cached['prefixes'];
			self::$stamp = $cached['stamp'];
			self::$plugins = $cached['plugins'];
			return;
		}
		self::rebuild();
	}

	/**
	 * Scan the tree, rebuild the map, and write it to the cache.
	 *
	 * @return array
	 */
	public static function rebuild() {
		// When the scan began: a file written from a second before this to
		// the end of the scan may have been read before its last write.
		$started = time();
		$map = array();
		$prefixes = array();
		$complete = true;
		// A rebuild answers this process's one allowed miss-rebuild: a map
		// built moments ago is not made stale by a miss.
		self::$rebuilt = true;
		self::$refused = false;
		// The tree is being read again, so the names a theme or plugin
		// overrides are read again too.
		self::forget_overridable();

		$plugins = array();
		$roots = self::scan_roots($complete, $plugins);
		foreach ($roots as $directory) {
			self::scan_directory($directory, $map, $prefixes);
		}

		self::$map = $map;
		self::$prefixes = $prefixes;
		self::$plugins = $plugins;

		// A core-only map is never cached: it is deliberately missing its
		// plugin half, and it belongs to a process that cannot write here.
		// Nor is root's: it leaves no file of its own where the web user's
		// processes keep theirs.
		if (self::$core_only || self::skips_cache()) {
			// Root has no cached map to fall back on, so a set it could not
			// read leaves it without its plugin classes: said once, since a
			// tool that probes with class_exists() would skip a step quietly.
			if (!$complete && (!self::$core_only || self::$core_plugin !== null)) {
				error_log('[ClassAutoloader] a process running as root could not read the active plugin set; '
					. 'its class map covers core only for this run');
			}
			self::$stamp = null;
			return $map;
		}

		// The stamp describes the directories just scanned, never a second
		// reading of the active set: the set read twice straddled Postgres
		// coming up on getjoinery, and a map with no plugin classes was cached
		// under the full set's fingerprint, which every later check then
		// matched (B47).
		self::$stamp = self::fingerprint($roots);

		// A tree written to while it was scanned may have been read before a
		// write finished: a file made and filled within one second keeps the
		// mtime the scan read, so the fingerprint would not change and a map
		// that missed its class would pass every later check. Such a map
		// serves this request only; the next one builds again.
		if (!self::stampIsSettled(self::$stamp, $started)) {
			self::$stamp = null;
			return $map;
		}

		// A map missing its plugin half would poison every later lookup, so it
		// is used for this request only and never written to the cache.
		if ($complete) {
			self::cache_write(self::payload());
		}

		return $map;
	}

	/**
	 * The directories the map is built from: core includes/ and data/, then
	 * each active plugin's, in that order (first declaration wins, so core
	 * cannot be shadowed). A core-only process stops after core, or after
	 * the one plugin it named where that plugin is active.
	 *
	 * @param bool $complete set FALSE when the active plugin set is unknown
	 * @return string[]
	 */
	private static function scan_roots(&$complete, &$plugins = null) {
		$roots = array(
			PathHelper::getIncludePath('includes'),
			PathHelper::getIncludePath('data'),
		);
		$plugins = array();
		if (self::$core_only) {
			// After core, so core wins a name both declare; and only while
			// it is active, the rule every other process's map follows.
			if (self::$core_plugin !== null && in_array(self::$core_plugin, self::active_plugins($complete), true)) {
				$plugin_root = PathHelper::getIncludePath('plugins/' . self::$core_plugin);
				$roots[] = $plugin_root . '/includes';
				$roots[] = $plugin_root . '/data';
			}
			return $roots;
		}
		$plugins = self::active_plugins($complete);
		foreach ($plugins as $plugin) {
			$plugin_root = PathHelper::getIncludePath('plugins/' . $plugin);
			$roots[] = $plugin_root . '/includes';
			$roots[] = $plugin_root . '/data';
		}
		return $roots;
	}

	/**
	 * Whether a fingerprint can be trusted to change on the next write: no
	 * file's newest time falls from one second before the scan began to one
	 * second after it ended. The second before covers the kernel's file clock
	 * trailing time(); a time further ahead (a release unpacked on a node whose
	 * clock is behind) is no write in progress, and a later real write stamps
	 * the present, which changes the fingerprint anyway.
	 *
	 * @param string   $stamp   what fingerprint() returned
	 * @param int      $started time() when the scan began
	 * @param int|null $now     the time the scan ended (tests); now when null
	 */
	public static function stampIsSettled(string $stamp, int $started, ?int $now = null): bool {
		$parts = explode(':', $stamp);
		if (count($parts) !== 3) {
			return false;
		}
		$newest = (int)$parts[1];
		return $newest < $started - 1 || $newest > ($now ?? time()) + 1;
	}

	/**
	 * A cheap identity for the scanned tree: how many PHP files it holds and
	 * when they were last written. Any file added, removed or edited changes
	 * it; nothing else does. One stat per file — about 6 ms for the platform.
	 *
	 * @return string
	 */
	private static function fingerprint(?array $roots = null) {
		$complete = true;
		$count = 0;
		$newest = 0;
		$sum = 0;
		foreach ($roots ?? self::scan_roots($complete) as $directory) {
			if (!is_dir($directory)) {
				continue;
			}
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
			);
			foreach ($iterator as $file) {
				if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
					continue;
				}
				$mtime = $file->getMTime();
				$count++;
				$sum += $mtime;
				if ($mtime > $newest) {
					$newest = $mtime;
				}
			}
		}
		return $count . ':' . $newest . ':' . $sum;
	}

	/**
	 * What the cache holds: the map, the prefix index, the fingerprint of the
	 * tree they describe, and when they were built.
	 */
	private static function payload() {
		return array(
			'map'      => self::$map,
			'prefixes' => self::$prefixes,
			'stamp'    => self::$stamp,
			'plugins'  => self::$plugins,
			'built'    => time(),
		);
	}

	/**
	 * Active plugin names that have a directory here, sorted. Sets $complete
	 * to FALSE when the active set cannot be read (early bootstrap, no
	 * database) — the caller then treats the map as request-scoped rather than
	 * caching a core-only answer. The set comes from activePluginNames(), which
	 * throws rather than answer "none" when it cannot tell: isPluginActive()'s
	 * false-on-error let a map with no plugins be cached as complete.
	 *
	 * @param bool $complete
	 * @return array
	 */
	private static function active_plugins(&$complete) {
		$plugins_dir = PathHelper::getIncludePath('plugins');
		if (!is_dir($plugins_dir)) {
			return array();
		}

		try {
			if (!class_exists('PluginHelper', false)) {
				require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
			}
			$active = array();
			foreach (PluginHelper::activePluginNames() as $name) {
				$name = basename((string)$name);
				if ($name !== '' && $name[0] !== '.' && is_dir($plugins_dir . '/' . $name)) {
					$active[] = $name;
				}
			}
			return $active;
		} catch (Throwable $e) {
			$complete = false;
			return array();
		}
	}

	/**
	 * Add every class, interface, trait and enum declared under a directory to
	 * the map, and every `static $prefix` a class declares to the prefix
	 * index. Files are tokenized, never executed.
	 *
	 * @param string $directory
	 * @param array $map
	 * @param array $prefixes
	 */
	private static function scan_directory($directory, &$map, &$prefixes) {
		if (!is_dir($directory)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
		);

		foreach ($iterator as $file) {
			if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
				continue;
			}
			$path = $file->getPathname();
			foreach (self::declarations_in($path) as $name => $prefix) {
				// First declaration of a name wins: core before plugins, so a
				// plugin cannot shadow a core class by reusing its name.
				if (isset($map[$name])) {
					continue;
				}
				$map[$name] = $path;
				if ($prefix !== null) {
					$prefixes[$prefix][] = $name;
				}
			}
		}
	}

	/**
	 * Type names declared in one file, each mapped to the string its class
	 * assigns to `static $prefix` (a model's column prefix), or null when it
	 * declares none. A file declaring a namespace returns nothing —
	 * namespaced code (bundled libraries) loads through its own mechanism.
	 *
	 * @param string $path
	 * @return array name => prefix|null
	 */
	private static function declarations_in($path) {
		$source = @file_get_contents($path);
		if ($source === false || strpos($source, '<?php') === false) {
			return array();
		}

		// Cheap pre-filter: files with no declaration keyword are the majority
		// of misses and never need tokenizing.
		if (!preg_match('/\b(class|interface|trait|enum)\s/i', $source)) {
			return array();
		}

		try {
			$tokens = @token_get_all($source);
		} catch (Throwable $e) {
			return array();
		}
		if (!is_array($tokens)) {
			return array();
		}

		$names = array();
		$current = null;
		$count = count($tokens);
		$skip  = array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT);

		for ($i = 0; $i < $count; $i++) {
			if (!is_array($tokens[$i])) {
				continue;
			}
			$id = $tokens[$i][0];

			if ($id === T_NAMESPACE) {
				return array();
			}

			// `static $prefix = 'usr';` inside the class declared last: the
			// model's column prefix, recorded without executing the file.
			if ($id === T_VARIABLE && $tokens[$i][1] === '$prefix' && $current !== null) {
				$before = self::meaningful($tokens, $i, -1, $skip);
				$eq     = self::meaningful($tokens, $i, 1, $skip);
				$value  = $eq === null ? null : self::meaningful($tokens, $eq, 1, $skip);
				if ($before !== null && is_array($tokens[$before]) && $tokens[$before][0] === T_STATIC
						&& $eq !== null && $tokens[$eq] === '='
						&& $value !== null && is_array($tokens[$value])
						&& $tokens[$value][0] === T_CONSTANT_ENCAPSED_STRING) {
					$names[$current] = trim($tokens[$value][1], '\'"');
				}
				continue;
			}

			$is_declaration = ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT);
			if (!$is_declaration && defined('T_ENUM') && $id === T_ENUM) {
				$is_declaration = true;
			}
			if (!$is_declaration) {
				continue;
			}

			// `Foo::class` is not a declaration.
			if ($id === T_CLASS) {
				$before = self::meaningful($tokens, $i, -1, $skip);
				if ($before !== null && is_array($tokens[$before]) && $tokens[$before][0] === T_DOUBLE_COLON) {
					continue;
				}
			}

			// The declared name is the next meaningful token; an anonymous
			// class has none.
			$j = self::meaningful($tokens, $i, 1, $skip);
			if ($j !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
				$current = $tokens[$j][1];
				$names[$current] = null;
			}
		}

		return $names;
	}

	/**
	 * Index of the nearest token in $direction from $from that is not
	 * whitespace or a comment, or null at either end of the stream.
	 */
	private static function meaningful(array $tokens, $from, $direction, array $skip) {
		$count = count($tokens);
		for ($j = $from + $direction; $j >= 0 && $j < $count; $j += $direction) {
			if (is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true)) {
				continue;
			}
			return $j;
		}
		return null;
	}

	// ---- cache -------------------------------------------------------------

	private static function apcu_available() {
		return function_exists('apcu_enabled') && apcu_enabled();
	}

	/** The APCu key: one site's, since every site on a host shares one pool. */
	private static function cache_key() {
		return self::CACHE_KEY . ':' . md5(PathHelper::getSiteRoot());
	}

	private static function cache_file() {
		if (self::$cache_file_for_test !== null) {
			return self::$cache_file_for_test;
		}
		return PathHelper::getSiteRoot() . '/cache/class_map.json';
	}

	/**
	 * The map used to be a PHP file this class `include`d on every request —
	 * a file the web user writes, executed by the web user, which is the one
	 * shape specs/implemented/read_only_tree.md exists to remove. A cache is data; it is
	 * read with json_decode and never executed. Named so a site upgraded from
	 * a release that wrote the old file can have it removed.
	 */
	private static function legacy_cache_file() {
		return PathHelper::getSiteRoot() . '/cache/class_map.php';
	}

	private static function cache_read() {
		// Before the backend check, not after: a site running APCu never reaches
		// the file path at all, and it is exactly as entitled to have an
		// executable file the web user owns removed from its cache directory.
		self::drop_legacy_cache();

		if (self::apcu_available()) {
			$ok = false;
			// The read itself must not load a class, and ApcuStore cannot be
			// autoloaded from inside the autoloader's own cache read.
			require_once(__DIR__ . '/ApcuStore.php');
			$value = ApcuStore::fetch(self::cache_key(), $ok);
			if (!$ok) {
				$value = null;
			}
		} else {
			$file = self::cache_file();
			$raw = is_file($file) ? @file_get_contents($file) : false;
			$value = ($raw === false || $raw === '') ? null : json_decode($raw, true);
		}
		if (!is_array($value) || !isset($value['map'], $value['prefixes'], $value['stamp'], $value['built'], $value['plugins'])
				|| !is_array($value['map']) || !is_array($value['prefixes']) || !is_array($value['plugins'])) {
			return null;
		}

		// A map is for the plugin set it was built from. One built for another
		// set — by a request that could not read it, by a site whose set
		// differs — is rebuilt now, not trusted for its TTL. When the set
		// cannot be read the map is used as it is (the last good answer) and
		// nothing is written. A core-only process never reads the set.
		if (!self::$core_only) {
			$complete = true;
			$current = self::active_plugins($complete);
			if (!$complete) {
				// Unreadable now (Postgres restarting): the last good map is the
				// best answer, past its TTL too — the TTL check below would walk
				// a core-only tree, never match, and throw it away for a
				// plugin-less one (reviewer2 F4).
				return $value;
			}
			if ($current !== $value['plugins']) {
				return null;
			}
		}

		// Past the TTL the map is not thrown away but checked against the
		// tree: an unchanged tree keeps it for another TTL at the cost of a
		// stat walk, and only a changed tree pays the rebuild.
		if ((time() - intval($value['built'])) > self::CACHE_TTL) {
			if (self::fingerprint() !== $value['stamp']) {
				return null;
			}
			$value['built'] = time();
			self::cache_write($value);
		}
		return $value;
	}

	/**
	 * Remove a class_map.php left by an earlier release. It is inert the moment
	 * cache_file() stops naming it, but an executable file the web user owns
	 * does not get to sit in the tree's cache directory because nothing happens
	 * to read it today.
	 */
	private static function drop_legacy_cache() {
		$legacy = self::legacy_cache_file();
		if (is_file($legacy)) {
			@unlink($legacy);
		}
	}

	private static function cache_write($payload) {
		if (self::apcu_available()) {
			// No APCu TTL: expiry is the payload's own `built`, checked by
			// cache_read(), so a stale-by-age map is revalidated, not dropped.
			apcu_store(self::cache_key(), $payload);
			return;
		}

		$file = self::cache_file();
		$dir  = dirname($file);
		if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
			return;
		}
		// The directory is the web user's. What another account wrote there
		// would go through whatever lies under the name it uses, so such a run
		// keeps its map to itself, as root does.
		if (function_exists('posix_geteuid') && @fileowner($dir) !== posix_geteuid()) {
			return;
		}

		// Written atomically: a half-written map would be read by another
		// process as malformed JSON and thrown away, costing it a rebuild.
		$json = json_encode($payload);
		if ($json === false) {
			return;
		}
		$temp = $file . '.' . getmypid() . '.tmp';
		if (@file_put_contents($temp, $json) !== false) {
			// 0660, not 0666: a world-writable cache file is something any
			// local account can corrupt on every request.
			@chmod($temp, 0660);
			// The cache directory's group, not the writer's primary group, so
			// every account the directory is open to can read the map.
			$group = @filegroup($dir);
			if ($group !== false && @filegroup($temp) !== $group) {
				@chgrp($temp, $group);
			}
			@rename($temp, $file);
		}
	}

	/**
	 * Discard the cached map. Called when the tree changes underneath a
	 * long-lived cache (plugin activation, upgrade).
	 */
	public static function flush() {
		self::$refused = false;
		self::$map = null;
		self::$prefixes = null;
		self::$stamp = null;
		self::$plugins = null;
		self::$rebuilt = false;
		self::forget_overridable();
		if (self::apcu_available()) {
			apcu_delete(self::cache_key());
		}
		$file = self::cache_file();
		if (is_file($file)) {
			@unlink($file);
		}
		self::drop_legacy_cache();
	}

	private static function defined_now($class) {
		return class_exists($class, false)
			|| interface_exists($class, false)
			|| trait_exists($class, false)
			|| (function_exists('enum_exists') && enum_exists($class, false));
	}
}
