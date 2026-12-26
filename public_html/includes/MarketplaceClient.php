<?php
/**
 * Marketplace client — the consumer side of extension distribution.
 *
 * Fetches the theme/plugin catalogs a source site publishes and installs an
 * archive from them. The publishing side (catalog + archive serving) lives in
 * the server_manager plugin on the source site; this class ships in core so
 * every site can acquire extensions. It reads two settings: `upgrade_source`,
 * the site to fetch from, and `root_node`, which names the one deployment the
 * estate originates from — that site serves its own catalog, sees every
 * extension whatever audience it declares, and refuses an install that would
 * overwrite its working copy with an archive of itself. Used by the
 * /admin/admin_marketplace page and the marketplace_catalog /
 * marketplace_install API actions.
 *
 * @version 1.4.0 - published_security_fixes(): the security fixes the source lists for each package, kept in
 *                  the same copy; an ask of the source that fails is not repeated for an hour, and the copy is
 *                  parsed once for each state of its file (package_security_fixes.md D3)
 * @version 1.3.4 - local_names('theme') means present on disk too: a deleted theme reads as not installed
 * @version 1.3.3 - published_versions(): the remembered catalog's version for each
 *                  name, from the same day-old copy, so a page can say how far a
 *                  local fork is behind what is shipped (specs/package_replace_on_upload.md WP3)
 * @version 1.3.2 - published_names(): the catalog's names, remembered for a day in
 *                  cache/marketplace_<type>.json, for a page that must know whether
 *                  the source still publishes something without asking on every load
 * @version 1.3.1 - local_names('plugin') means present on disk, so an uninstalled
 *                  plugin's record does not read as installed (specs/post_release_fleet_defects.md B1)
 * @version 1.3.0 - install() queues a root request and returns its id; the
 *                  pool never downloads or extracts an archive
 *                  (specs/package_signing.md WP4)
 * @version 1.2.0
 */

class MarketplaceClient {

	/** Memoized root_node: the catalog asks per extension, each miss a query. */
	private static $root_node = null;

	/**
	 * The site to fetch catalogs and archives from, or null when unset.
	 *
	 * The root node is the origin of what it serves, so it answers with
	 * itself. `upgrade_source` records where a site was installed from,
	 * which on the root names a site running an older copy of the root's
	 * own code — reading a catalog from it would show the origin a stale
	 * mirror of itself, and offer to install yesterday's theme over today's.
	 */
	public static function source() {
		if (self::is_root()) {
			// Not get_absolute_url(): under 'auto' that sniffs $_SERVER, and
			// a plugin refresh runs from CLI too, where sniffing yields
			// http:// for an https-only site. Only an explicit setting of
			// 'http' means http.
			$scheme = Globalvars::get_instance()->get_setting('protocol_mode') === 'http'
				? 'http' : 'https';
			return $scheme . '://' . self::site_identity();
		}
		$source = Globalvars::get_instance()->get_setting('upgrade_source');
		return empty($source) ? null : rtrim($source, '/');
	}

	/**
	 * Domain of the deployment the whole estate originates from — where the
	 * code is written and the extensions are published. Empty when no site
	 * has been named, which is the ordinary case.
	 */
	public static function root_node() {
		if (self::$root_node === null) {
			self::$root_node = self::normalize_host(
				Globalvars::get_instance()->get_setting('root_node'));
		}
		return self::$root_node;
	}

	/**
	 * Whether this site is that origin.
	 *
	 * The setting names a domain rather than raising a flag so a clone or a
	 * restored backup carries it unchanged: it still names the origin, and
	 * still correctly concludes that it is not the origin itself.
	 */
	public static function is_root() {
		return DeploymentHelper::isOriginNode();
	}

	/**
	 * This site's own domain, as the catalog knows it — what an extension's
	 * `audience` list names. Empty when the site has no webDir configured,
	 * which reads as "some anonymous caller" and sees only public items.
	 */
	public static function site_identity() {
		return self::normalize_host(Globalvars::get_instance()->get_setting('webDir'));
	}

	/**
	 * Reduce a host to the form audience entries are compared in: no scheme,
	 * no path, no port, no leading www, lowercase. So an operator can write
	 * "https://www.ZoukPhilly.com/" and mean zoukphilly.com.
	 */
	public static function normalize_host($host) {
		if (!is_string($host) && !is_numeric($host)) {
			return '';
		}
		$host = strtolower(trim((string)$host));
		$host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
		$host = explode('/', $host)[0];
		$host = preg_replace('/:\d+$/', '', $host);
		$host = preg_replace('/^www\./', '', $host);
		return $host;
	}

	/**
	 * Whether a caller may see an extension whose manifest declares `audience`.
	 *
	 * No audience means public — every site sees it, which is what the great
	 * majority of extensions want and why the key is optional. An audience
	 * names the sites the extension was built for: everyone else is not shown
	 * it. A malformed audience hides the extension rather than publishing it,
	 * so a manifest typo cannot leak a site's private theme.
	 *
	 * This is listing visibility, not access control — the archive download is
	 * anonymous by design, so an audience keeps an extension out of catalogs
	 * and fresh installs, it does not keep a determined caller out.
	 *
	 * @param mixed  $audience        Manifest `audience` value (array, or absent)
	 * @param string $requesting_site Domain the caller claims
	 */
	public static function audience_allows($audience, $requesting_site) {
		if ($audience === null || $audience === '' || $audience === array()) {
			return true;
		}
		if (!is_array($audience)) {
			return false;
		}
		$want = self::normalize_host($requesting_site);
		if ($want === '') {
			return false;
		}
		// The origin holds every extension already and is where each one is
		// published from. It sees the whole catalog without every audience
		// having to name it, so no manifest carries a line about the box the
		// work is done on.
		if ($want === self::root_node()) {
			return true;
		}
		foreach ($audience as $entry) {
			if (self::normalize_host($entry) === $want) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fetch a catalog from the source site.
	 *
	 * Sends this site's own domain so the source can include extensions whose
	 * audience names it.
	 *
	 * @param string $type 'themes' or 'plugins'
	 * @return array Catalog items; empty on any failure (logged)
	 */
	public static function fetch_catalog($type) {
		$answer = self::catalog_answer($type);
		return $answer === null ? array() : $answer['items'];
	}

	/** A test's own source, called in place of the network; null asks the real one. */
	private static $catalog_fetcher = null;
	/** The address that test source stands at; null is a site with no source set. */
	private static $catalog_fetcher_source = null;

	/**
	 * Answer catalog asks from $fetcher: function ($type) giving
	 * ['items' => array, 'bytes' => int], or null for an ask that failed.
	 * $source is the address it stands at, null for a site with no source
	 * set. For tests; a null $fetcher puts the real source back. Either way
	 * this process forgets what it remembered, as a new request would.
	 */
	public static function catalog_fetcher(?callable $fetcher, ?string $source = 'https://source.test'): void {
		self::$catalog_fetcher = $fetcher;
		self::$catalog_fetcher_source = $fetcher === null ? null : $source;
		self::$failed_ask = array();
		self::$parsed_copy = array();
		self::$unwritten = array();
	}

	/**
	 * One ask of the source for a catalog: its items and the size of its
	 * answer, or null when the source is unset, did not answer, or answered
	 * with something that is not a catalog (logged).
	 *
	 * @return array{items:array, bytes:int}|null
	 */
	private static function catalog_answer($type) {
		if ($type !== 'themes' && $type !== 'plugins') {
			throw new InvalidArgumentException("Catalog type must be 'themes' or 'plugins', got '$type'");
		}
		if (self::$catalog_fetcher !== null) {
			if (self::$catalog_fetcher_source === null) {
				return null;
			}
			$answer = call_user_func(self::$catalog_fetcher, $type);
			return is_array($answer) && is_array($answer['items'] ?? null)
				? array('items' => $answer['items'], 'bytes' => (int)($answer['bytes'] ?? 0)) : null;
		}
		$source = self::source();
		if ($source === null) {
			return null;
		}

		$url = $source . '/admin/server_manager/publish_theme?list=' . urlencode($type)
			. '&site=' . urlencode(self::site_identity());

		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_SSL_VERIFYPEER => true,
		]);
		$response = curl_exec($ch);
		$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curl_error = curl_error($ch);

		if ($http_code !== 200 || !$response) {
			error_log("Marketplace: failed to fetch $type catalog from $url — HTTP $http_code, $curl_error");
			return null;
		}

		$data = json_decode($response, true);
		if (!$data || empty($data['success']) || !is_array($data[$type] ?? null)) {
			return null;
		}

		return array('items' => $data[$type], 'bytes' => strlen($response));
	}

	/** How long a remembered catalog answers for before the source is asked again. */
	const PUBLISHED_NAMES_MAX_AGE = 86400;
	/** After an ask that failed, how long before the source is asked again. */
	const FAILED_ASK_WAIT = 3600;
	/** A remembered catalog older than this still gives the security fixes it knows, but no longer says "none". */
	const SECURITY_FIXES_NONE_MAX_AGE = 604800;
	/** A package listing more security fixes than this is not kept: it reads as not known. */
	const SECURITY_FIXES_MAX_ENTRIES = 1000;
	/** From a catalog answer larger than this, no security fixes are kept. */
	const CATALOG_MAX_BYTES = 4194304;

	/**
	 * The directory names the source publishes for a type, from a copy kept
	 * for a day in cache/marketplace_<type>.json.
	 *
	 * For a page that only needs "is this still published?" (the Plugins
	 * page, for an uninstalled plugin's record). An ask of the source is a
	 * remote call with a 15 second timeout; made on every page load it would
	 * make the page depend on the source being up, for as long as the record
	 * exists. The copy is refreshed when it is older than a day, or when
	 * there is none; an ask that fails leaves the copy where it is and is
	 * not repeated for an hour, and where there is no copy either the answer
	 * is null: unknown.
	 *
	 * @param string $type 'themes' or 'plugins'
	 * @return array|null Directory names, or null when nothing is known
	 */
	public static function published_names($type) {
		$remembered = self::remembered_catalog($type);
		return $remembered === null ? null : $remembered['names'];
	}

	/**
	 * The version the source publishes for each directory name of a type,
	 * name => version, from the same day-old copy published_names() keeps.
	 * null when nothing is known. A copy written before versions were kept
	 * answers names but not versions; it is refreshed on its own schedule.
	 *
	 * @param string $type 'themes' or 'plugins'
	 * @return array|null
	 */
	public static function published_versions($type) {
		$remembered = self::remembered_catalog($type);
		return $remembered === null ? null : $remembered['versions'];
	}

	/**
	 * The security fixes the source lists for each package of a type, from
	 * the same copy: name => (version => one line). null when no catalog is
	 * remembered.
	 *
	 * Only packages the source SAID something about are in the answer. An
	 * empty list means the source said there are none. A name that is
	 * missing means not known: security_fixes_not_known() says why. A copy
	 * more than a week old still gives the fixes it knows, but a "none" that
	 * old is no longer believed, and is left out.
	 *
	 * A list may be short: an entry the source sent that this site could not
	 * read is not in it. security_fixes_not_known() says so for that
	 * package, and then a copy that lists every entry here is not known to
	 * lack none.
	 *
	 * @param string $type 'themes' or 'plugins'
	 * @return array|null
	 */
	public static function published_security_fixes($type) {
		$remembered = self::remembered_catalog($type);
		if ($remembered === null) {
			return null;
		}
		$fixes = $remembered['security_fixes'];
		if (time() - $remembered['fetched'] > self::SECURITY_FIXES_NONE_MAX_AGE) {
			$fixes = array_filter($fixes, function ($entries) { return $entries !== array(); });
		}
		return $fixes;
	}

	/**
	 * Why published_security_fixes() has no answer for a package, or not
	 * the whole one, in words for a page. '' when it has all of it.
	 *
	 * @param string $type 'themes' or 'plugins'
	 * @param string $name The package's directory name
	 */
	public static function security_fixes_not_known($type, $name): string {
		$remembered = self::remembered_catalog($type);
		if ($remembered === null) {
			return 'this site has no list of packages from its upgrade source';
		}
		$name = (string)$name;
		if (in_array($name, $remembered['unread'], true)) {
			return 'the upgrade source lists security fixes for it that this version of Joinery cannot read';
		}
		if (isset($remembered['security_fixes'][$name])) {
			if ($remembered['security_fixes'][$name] === array()
					&& time() - $remembered['fetched'] > self::SECURITY_FIXES_NONE_MAX_AGE) {
				return 'the list from the upgrade source is from ' . gmdate('Y-m-d', $remembered['fetched']) . ', too old to say there are none';
			}
			return '';
		}
		if (!in_array($name, $remembered['names'], true)) {
			return 'the upgrade source does not offer this ' . ($type === 'themes' ? 'theme' : 'plugin');
		}
		return 'the upgrade source did not say (it may run an older version of Joinery)';
	}

	/** The last ask that failed in this process, type => ['at' => time, 'of' => the address asked]. */
	private static $failed_ask = array();
	/** The copy as last parsed in this process, type => [file stamp, value]. */
	private static $parsed_copy = array();
	/** An answer the copy could not be written from, kept for this process: type => value. */
	private static $unwritten = array();

	/**
	 * The remembered catalog for a type: names, versions (name => version),
	 * security_fixes (name => entries, for the items that carried the key),
	 * unread (the names with an entry this site could not read) and fetched,
	 * the time the copy was written. null when nothing is known.
	 *
	 * Fresh from the copy when it is under a day old, otherwise asked again.
	 * An ask that fails, or that names no package, leaves the copy standing
	 * and is not repeated for an hour: its time is kept in a file of its own
	 * beside the copy, so the copy's own time stays the time it was written.
	 * One page makes this call several times, and each failed ask can wait
	 * 15 seconds. The file holds the address asked: a site given a source,
	 * or a corrected one, is asked at once.
	 */
	private static function remembered_catalog($type) {
		if ($type !== 'themes' && $type !== 'plugins') {
			throw new InvalidArgumentException("Catalog type must be 'themes' or 'plugins', got '$type'");
		}
		$file = PathHelper::getSiteRoot() . '/cache/marketplace_' . $type . '.json';
		$failed_file = PathHelper::getSiteRoot() . '/cache/marketplace_' . $type . '.failed';
		$remembered = self::read_copy($type, $file);
		if ($remembered !== null && time() - $remembered['fetched'] < self::PUBLISHED_NAMES_MAX_AGE) {
			return $remembered;
		}
		if (isset(self::$unwritten[$type])) {
			return self::$unwritten[$type];
		}
		// No source set is nobody to ask, and so no failed ask on record.
		$asked_of = self::$catalog_fetcher !== null ? self::$catalog_fetcher_source : self::source();
		if ($asked_of === null || self::failed_ask_age($type, $failed_file, $asked_of) < self::FAILED_ASK_WAIT) {
			return $remembered;
		}

		$dir = dirname($file);
		$writable = is_dir($dir) || @mkdir($dir, 0770, true) || is_dir($dir);
		$answer = self::catalog_answer($type);

		$names = array();
		$versions = array();
		$fixes = array();
		$unread = array();
		$keep_fixes = $answer !== null && $answer['bytes'] <= self::CATALOG_MAX_BYTES;
		foreach ($answer === null ? array() : $answer['items'] as $item) {
			$name = is_array($item) ? (string)($item['directory_name'] ?? $item['name'] ?? '') : '';
			if ($name === '') {
				continue;
			}
			$names[] = $name;
			$versions[$name] = (string)($item['version'] ?? '');
			// The catalog is signed by nobody: what it says goes through the
			// same reader a manifest does. An item with no key says nothing.
			if ($keep_fixes && is_array($item['security_fixes'] ?? null)
					&& count($item['security_fixes']) <= self::SECURITY_FIXES_MAX_ENTRIES) {
				$kept = ComponentBase::security_fixes_of($item);
				// An entry this site cannot read is not "none": the package
				// is remembered as holding one, and an empty list is kept
				// only when the source sent an empty one.
				if (count($kept) < count($item['security_fixes'])) {
					$unread[] = $name;
				}
				if ($kept !== array() || $item['security_fixes'] === array()) {
					$fixes[$name] = $kept;
				}
			}
		}
		if ($names === array()) {
			// No answer, or one naming no package: the copy stands. Written
			// over it, an empty catalog would say nothing is published.
			self::$failed_ask[$type] = array('at' => time(), 'of' => $asked_of);
			if ($writable) {
				@file_put_contents($failed_file, $asked_of . "\n", LOCK_EX);
			}
			return $remembered;
		}
		unset(self::$failed_ask[$type]);
		$fresh = array('names' => $names, 'versions' => $versions, 'security_fixes' => $fixes, 'unread' => $unread, 'fetched' => time());
		$as_objects = array_map(function ($entries) { return (object)$entries; }, $fixes);
		$written = $writable && @file_put_contents($file, json_encode(array('fetched' => time(), 'names' => $names,
			'versions' => $versions, 'security_fixes' => (object)$as_objects, 'security_fixes_unread' => $unread)), LOCK_EX) !== false;
		if ($written) {
			@unlink($failed_file);
		} else {
			// The answer is good and the copy could not be written: this
			// process keeps it, so one page does not ask again and again.
			self::$unwritten[$type] = $fresh;
		}
		return $fresh;
	}

	/**
	 * Seconds since the last ask of $asked_of that failed, or PHP_INT_MAX
	 * when none is on record. The record is this process's own and the file
	 * beside the copy, which holds the address that was asked. One for
	 * another address, or dated in the future, is no record.
	 */
	private static function failed_ask_age($type, $failed_file, $asked_of): int {
		// The file is read trimmed, so the address is compared trimmed: one
		// saved with a space at an end would never match its own record.
		$asked_of = trim((string)$asked_of);
		$at = 0;
		clearstatcache(true, $failed_file);
		$marker_at = (int)@filemtime($failed_file);
		if ($marker_at > 0 && $marker_at <= time() && trim((string)@file_get_contents($failed_file)) === $asked_of) {
			$at = $marker_at;
		}
		$own = self::$failed_ask[$type] ?? null;
		if (is_array($own) && trim((string)$own['of']) === $asked_of && $own['at'] <= time()) {
			$at = max($at, (int)$own['at']);
		}
		return $at > 0 ? time() - $at : PHP_INT_MAX;
	}

	/**
	 * The copy on disk, parsed once for each state of the file in a process:
	 * the same shape remembered_catalog() gives, or null when there is no
	 * copy or it is not one. `fetched` is the file's own time.
	 */
	private static function read_copy($type, $file) {
		clearstatcache(true, $file);
		if (!is_file($file)) {
			unset(self::$parsed_copy[$type]);
			return null;
		}
		$stamp = $file . ':' . (int)@filemtime($file) . ':' . (int)@filesize($file);
		if (isset(self::$parsed_copy[$type]) && self::$parsed_copy[$type][0] === $stamp) {
			return self::$parsed_copy[$type][1];
		}
		$copy = null;
		$decoded = json_decode((string)@file_get_contents($file), true);
		if (is_array($decoded) && isset($decoded['names']) && is_array($decoded['names'])) {
			$versions = isset($decoded['versions']) && is_array($decoded['versions'])
				? array_map('strval', $decoded['versions']) : array();
			$fixes = array();
			foreach (is_array($decoded['security_fixes'] ?? null) ? $decoded['security_fixes'] : array() as $name => $entries) {
				if (is_array($entries)) {
					$fixes[(string)$name] = ComponentBase::security_fixes_of(array('security_fixes' => $entries));
				}
			}
			$unread = is_array($decoded['security_fixes_unread'] ?? null)
				? array_values(array_filter($decoded['security_fixes_unread'], 'is_string')) : array();
			$copy = array('names' => array_map('strval', $decoded['names']), 'versions' => $versions,
				'security_fixes' => $fixes, 'unread' => $unread, 'fetched' => (int)@filemtime($file));
		}
		self::$parsed_copy[$type] = array($stamp, $copy);
		return $copy;
	}

	/**
	 * Directory names of locally present extensions of a type, whatever their
	 * install/active state — presence on disk is what "installed" means to
	 * the catalog display.
	 *
	 * @param string $type 'theme' or 'plugin'
	 * @return array Directory names
	 */
	public static function local_names($type) {
		// Presence on disk: a row whose directory is gone (an uninstalled
		// plugin's record, a deleted theme's) is not installed here.
		$all = $type === 'plugin' ? MultiPlugin::get_all_plugins_with_status() : Theme::get_all_themes_with_status();
		$present = array_filter($all, function ($entry) {
			return !empty($entry['directory_exists']);
		});
		return array_values(array_column($present, 'name'));
	}

	/**
	 * Mark each catalog item installed / not_installed against the local list.
	 *
	 * @param array  $remote_items Catalog items from fetch_catalog()
	 * @param array  $local_names  Directory names from local_names()
	 * @param string $type         'theme' or 'plugin'
	 * @return array Items with 'type' and 'install_status' added
	 */
	public static function enrich_with_local_status($remote_items, $local_names, $type) {
		$result = array();
		foreach ($remote_items as $item) {
			$dir_name = $item['directory_name'] ?? $item['name'];
			$item['type'] = $type;
			$item['install_status'] = in_array($dir_name, $local_names) ? 'installed' : 'not_installed';
			$result[] = $item;
		}
		return $result;
	}

	/**
	 * Ask root to fetch an extension from the source and install it.
	 *
	 * The tree belongs to root and the pool cannot write it, so this queues an
	 * install_plugin / install_theme root request and returns its id; the
	 * caller watches RootRequest::status() and the transcript. Root downloads
	 * into a working directory of its own, verifies the archive against the
	 * release key (PackageSignature), and only then puts it in place — a
	 * marketplace archive that does not verify is refused outright, since the
	 * marketplace is first-party (specs/package_signing.md WP4).
	 *
	 * @param string   $type    'theme' or 'plugin'
	 * @param string   $name    Directory name as listed in the catalog
	 * @param int|null $user_id Who asked, recorded on the request
	 * @return string The root request id
	 * @throws InvalidArgumentException on a bad type or name; Exception on the origin
	 */
	public static function install($type, $name, $user_id = null) {
		if ($type !== 'theme' && $type !== 'plugin') {
			throw new InvalidArgumentException("Install type must be 'theme' or 'plugin', got '$type'");
		}
		$name = basename((string)$name);
		if ($name === '' || $name === '.' || $name === '..') {
			throw new InvalidArgumentException('No item specified.');
		}
		$manager = ($type === 'plugin') ? new PluginManager() : new ThemeManager();
		if (!$manager->validateName($name)) {
			throw new InvalidArgumentException("Invalid $type name: $name");
		}
		// On the origin the catalog is this site's own disk, so every entry in
		// it is already installed and an install can only mean overwriting the
		// working tree with a cached archive of itself — which the publisher
		// caches per version, so an edit made without a version bump would be
		// replaced by the code it replaced.
		if (self::is_root()) {
			throw new Exception('This site publishes the marketplace catalog, so its extensions are already here. Installing one would overwrite the working copy with an archive of itself.');
		}
		if (self::source() === null) {
			throw new Exception('No upgrade source configured. Set the upgrade_source setting to use the marketplace.');
		}
		return RootRequest::submit($type === 'plugin' ? 'install_plugin' : 'install_theme',
			array('name' => $name), $user_id === null ? null : (int)$user_id);
	}
}
?>
