<?php
/**
 * AddressSpace — the one answer to "is this first segment free, and if not,
 * who holds it" (specs/plugin_page_addresses.md §2.4, W5).
 *
 * Every first segment of a public address, and every segment after
 * /profile/, belongs to at most one holder: core, a plugin's name, or a
 * plugin area's word (active or retired). Install, activation, sync, a word
 * change on the Plugins page and the upgrade preflight all ask holder(), and
 * nothing else decides, so no two holders ever answer one address.
 *
 * Core's segments are read from its files, never by running the router.
 * Theme views do not count.
 *
 * @version 1.1 - plugin folders on disk hold their names
 * @version 1.0
 */
class AddressSpace {

	const SCOPES = array('public', 'profile');

	/**
	 * Words core keeps for itself beyond today's pages (§2.8), so core can
	 * add pages under them later without taking a word from any site.
	 */
	const RESERVED_WORDS = array('search', 'help', 'account', 'members', 'support', 'status',
		'feed', 'tag', 'about', 'contact', 'terms', 'privacy');

	/** root => scope => word => reason; core's words, read once per process. */
	private static $core_words = array();

	/**
	 * Who holds a segment in a scope, or null when it is free.
	 *
	 * @param string $scope   'public' (/{segment}/...) or 'profile' (/profile/{segment}/...)
	 * @param string $segment The segment
	 * @return array|null ['kind' => 'core'|'plugin'|'word', 'plugin' => ?string,
	 *                     'area' => ?string, 'status' => ?string, 'reason' => string]
	 */
	public static function holder(string $scope, string $segment): ?array {
		self::assertScope($scope);
		$core = self::coreHolds($scope, $segment);
		if ($core !== null) {
			return array('kind' => 'core', 'plugin' => null, 'area' => null, 'status' => null, 'reason' => $core);
		}
		if (in_array($segment, self::pluginNames(), true)) {
			return array('kind' => 'plugin', 'plugin' => $segment, 'area' => null, 'status' => null,
				'reason' => "it is the name of the plugin '$segment'");
		}
		foreach (PluginAreas::rows() as $row) {
			if ($row['scope'] === $scope && $row['word'] === $segment) {
				$what = $row['status'] === 'active' ? 'the word of' : 'a retired word of';
				return array('kind' => 'word', 'plugin' => $row['plugin'], 'area' => $row['area'],
					'status' => $row['status'], 'reason' => "it is $what the {$row['plugin']} area '{$row['area']}'");
			}
		}
		return null;
	}

	/**
	 * Why core holds a segment, or null when it does not.
	 *
	 * @param string      $scope
	 * @param string      $segment
	 * @param string|null $root A public_html tree to read core from; the running one when null
	 */
	public static function coreHolds(string $scope, string $segment, ?string $root = null): ?string {
		self::assertScope($scope);
		$words = self::coreWords($scope, $root);
		return $words[$segment] ?? null;
	}

	/**
	 * Every segment core holds in a scope, with the reason: word => reason.
	 *
	 * Public scope: the first segment of any core route, a core
	 * views/{word}.php or views/{word}/, a top-level file or folder of
	 * public_html, a reserved plugin name, and a reserved word. Profile
	 * scope: a core /profile/{word} route, views/profile/{word}.php or
	 * views/profile/{word}/.
	 *
	 * @param string      $scope
	 * @param string|null $root A public_html tree to read core from (the upgrade
	 *                          preflight reads the incoming release); the running one when null
	 * @return array word => reason
	 */
	public static function coreWords(string $scope, ?string $root = null): array {
		self::assertScope($scope);
		$root = rtrim($root ?? PathHelper::getIncludePath(''), '/');
		if (isset(self::$core_words[$root][$scope])) {
			return self::$core_words[$root][$scope];
		}
		$public = array();
		$profile = array();
		$routes_file = $root . '/includes/core_routes.php';
		$routes = is_file($routes_file) ? (include $routes_file) : array();
		foreach ((array)$routes as $type_routes) {
			foreach (array_keys((array)$type_routes) as $pattern) {
				$segments = explode('/', trim((string)$pattern, '/'));
				$first = $segments[0] ?? '';
				if ($first !== '' && strpbrk($first, '{*') === false) {
					$public[$first] = $public[$first] ?? "core answers $pattern";
				}
				if ($first === 'profile' && isset($segments[1]) && strpbrk($segments[1], '{*') === false) {
					$profile[$segments[1]] = $profile[$segments[1]] ?? "core answers $pattern";
				}
			}
		}
		foreach (self::entries($root . '/views') as $entry => $is_dir) {
			$word = $is_dir ? $entry : preg_replace('/\.php$/', '', $entry);
			if ($is_dir || substr($entry, -4) === '.php') {
				$public[$word] = $public[$word] ?? 'core has the page views/' . $entry;
			}
		}
		foreach (self::entries($root . '/views/profile') as $entry => $is_dir) {
			$word = $is_dir ? $entry : preg_replace('/\.php$/', '', $entry);
			if ($is_dir || substr($entry, -4) === '.php') {
				$profile[$word] = $profile[$word] ?? 'core has the page views/profile/' . $entry;
			}
		}
		foreach (self::entries($root) as $entry => $is_dir) {
			$public[$entry] = $public[$entry] ?? "public_html has the " . ($is_dir ? 'folder ' : 'file ') . $entry;
		}
		foreach (PluginManager::RESERVED_NAMES as $name) {
			$public[$name] = $public[$name] ?? "'$name' is a reserved name";
		}
		foreach (self::RESERVED_WORDS as $word) {
			$public[$word] = $public[$word] ?? "core keeps '$word' for itself";
		}
		self::$core_words[$root] = array('public' => $public, 'profile' => $profile);
		return self::$core_words[$root][$scope];
	}

	/**
	 * The names of every installed plugin, sandboxed ones included, and of
	 * every plugin folder on disk: each answers (or will, once installed)
	 * /{name}/... and /profile/{name}/..., so no word may equal one.
	 *
	 * @return string[]
	 */
	public static function pluginNames(): array {
		$names = array();
		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$q = $dblink->prepare('SELECT plg_name FROM plg_plugins WHERE plg_status IS DISTINCT FROM ?');
			$q->execute(array(Plugin::STATUS_UNINSTALLED));
			$names = $q->fetchAll(PDO::FETCH_COLUMN);
		} catch (PDOException $e) {
			// plg_plugins not there yet (first install): no plugin holds anything.
		}
		foreach (self::entries(PathHelper::getAbsolutePath('plugins')) as $entry => $is_dir) {
			if ($is_dir && PluginHelper::isPluginName($entry)) {
				$names[] = $entry;
			}
		}
		return array_values(array_unique(array_map('strval', $names)));
	}

	/** Forget what was read, for a process that changes core's files or the plugin rows. */
	public static function forget(): void {
		self::$core_words = array();
	}

	/** name => is a folder, for the entries of a folder; empty when it is not there. */
	private static function entries(string $dir): array {
		$out = array();
		if (!is_dir($dir)) {
			return $out;
		}
		foreach (scandir($dir) ?: array() as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$out[$entry] = is_dir($dir . '/' . $entry);
		}
		return $out;
	}

	private static function assertScope(string $scope): void {
		if (!in_array($scope, self::SCOPES, true)) {
			throw new InvalidArgumentException("Unknown address scope '$scope': use public or profile");
		}
	}
}
