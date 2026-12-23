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
		if ($type !== 'themes' && $type !== 'plugins') {
			throw new InvalidArgumentException("Catalog type must be 'themes' or 'plugins', got '$type'");
		}
		$source = self::source();
		if ($source === null) {
			return array();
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
			return array();
		}

		$data = json_decode($response, true);
		if (!$data || empty($data['success'])) {
			return array();
		}

		return $data[$type] ?? array();
	}

	/** How long a remembered catalog answers for before the source is asked again. */
	const PUBLISHED_NAMES_MAX_AGE = 86400;

	/**
	 * The directory names the source publishes for a type, from a copy kept
	 * for a day in cache/marketplace_<type>.json.
	 *
	 * For a page that only needs "is this still published?" (the Plugins
	 * page, for an uninstalled plugin's record). fetch_catalog() is a remote
	 * call with a 15 second timeout; asked on every page load it would make
	 * the page depend on the source being up, for as long as the record
	 * exists. The copy is refreshed when it is older than a day, or when
	 * there is none; a fetch that fails leaves the copy where it is, and
	 * where there is no copy either the answer is null: unknown.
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
	 * The remembered catalog for a type: ['names' => string[], 'versions' => string[name]].
	 * Fresh from the copy when it is under a day old, otherwise re-fetched;
	 * a fetch that fails leaves the copy standing. null when nothing is known.
	 */
	private static function remembered_catalog($type) {
		if ($type !== 'themes' && $type !== 'plugins') {
			throw new InvalidArgumentException("Catalog type must be 'themes' or 'plugins', got '$type'");
		}
		$file = PathHelper::getSiteRoot() . '/cache/marketplace_' . $type . '.json';
		$remembered = null;
		if (is_file($file)) {
			$decoded = json_decode((string)@file_get_contents($file), true);
			if (is_array($decoded) && isset($decoded['names']) && is_array($decoded['names'])) {
				$versions = isset($decoded['versions']) && is_array($decoded['versions'])
					? array_map('strval', $decoded['versions']) : array();
				$remembered = array('names' => array_map('strval', $decoded['names']), 'versions' => $versions);
				if (time() - (int)@filemtime($file) < self::PUBLISHED_NAMES_MAX_AGE) {
					return $remembered;
				}
			}
		}
		$catalog = self::fetch_catalog($type);
		if ($catalog === array()) {
			return $remembered;
		}
		$names = array();
		$versions = array();
		foreach ($catalog as $item) {
			$name = (string)($item['directory_name'] ?? $item['name'] ?? '');
			if ($name !== '') {
				$names[] = $name;
				$versions[$name] = (string)($item['version'] ?? '');
			}
		}
		$dir = dirname($file);
		if (is_dir($dir) || @mkdir($dir, 0770, true) || is_dir($dir)) {
			@file_put_contents($file, json_encode(array('fetched' => time(), 'names' => $names, 'versions' => $versions)), LOCK_EX);
		}
		return array('names' => $names, 'versions' => $versions);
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
