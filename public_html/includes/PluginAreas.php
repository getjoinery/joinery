<?php
/**
 * PluginAreas — plugin areas and the public words they answer at
 * (specs/plugin_page_addresses.md §2).
 *
 * A plugin divides its pages into areas, declared in plugin.json:
 *
 *     "areas": {
 *         "cart":    { "suggest": "cart", "pages": { "cart": "", "checkout": "checkout" } },
 *         "account": { "suggest": "billing", "scope": "profile" }
 *     }
 *
 * Each area answers at its internal address /{plugin}/{area}/... (profile
 * scope: /profile/{plugin}/{area}/...), which the plugin's serve.php routes
 * declare, and at a public word the site owner controls: /{word}/... (or
 * /profile/{word}/...). The router turns a word into the internal address
 * (route()); links are built from the area, never written as text (url(),
 * areaPath(), a model's $url_area, and the {area:PLUGIN.LABEL} token stored in
 * menu rows and publicPaths).
 *
 * Words live in paw_plugin_area_words (PluginAreaWord). Whether a word is free
 * is AddressSpace::holder()'s answer alone.
 *
 * @version 1.1 - review fixes: areas checked on every read, words of areas gone from the manifest freed at sync (a malformed area keeps its words), the losing area's SEO rows move, encoded forwards, cache cleared by assign and uninstall, token plugin part takes any plugin name
 * @version 1.0
 */
class PluginAreas {

	/** Area labels, words and page keys. */
	const LABEL_PATTERN = '/^[a-z0-9_-]+$/';

	/**
	 * A stored link to an area page: {area:PLUGIN.LABEL} followed by the rest
	 * of the address. The plugin part takes any plugin name
	 * (PluginHelper::isPluginName()).
	 */
	const TOKEN_PATTERN = '/^\{area:([A-Za-z0-9_-]+)\.([a-z0-9_-]+)\}(.*)$/s';

	/** Every row of the words table, read once per request; [] while the table does not exist. */
	private static $rows = null;

	// ── Reading ────────────────────────────────────────────────────────────

	/**
	 * Every word row: ['id', 'scope', 'word', 'plugin', 'area', 'status'].
	 * A database with no words table yet (an upgrade between its file swap
	 * and its schema step) has no words, and nothing throws: every area then
	 * answers at its fallback address (§2.4, R9).
	 */
	public static function rows(): array {
		if (self::$rows !== null) {
			return self::$rows;
		}
		$rows = array();
		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$exists = $dblink->query("SELECT to_regclass('paw_plugin_area_words') IS NOT NULL")->fetchColumn();
			if ($exists) {
				$q = $dblink->query('SELECT paw_plugin_area_word_id, paw_scope, paw_word, paw_plugin, paw_area, paw_status
					FROM paw_plugin_area_words ORDER BY paw_plugin_area_word_id');
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
					$rows[] = array('id' => (int)$r['paw_plugin_area_word_id'], 'scope' => $r['paw_scope'],
						'word' => $r['paw_word'], 'plugin' => $r['paw_plugin'], 'area' => $r['paw_area'],
						'status' => $r['paw_status']);
				}
			}
		} catch (PDOException $e) {
			return array();
		}
		self::$rows = $rows;
		return $rows;
	}

	/** Forget the rows read, so the next ask reads the table again. */
	public static function forget(): void {
		self::$rows = null;
	}

	/**
	 * A plugin's declared areas, label => ['scope', 'suggest', 'pages'].
	 * A plugin with none, a sandboxed one, or one whose manifest cannot be
	 * read has none. An area that breaks the manifest rules is left out (and
	 * logged): a manifest an upgrade delivered is not checked again until the
	 * next install, and nothing downstream may see a malformed area.
	 */
	public static function declared(string $plugin): array {
		return self::readDeclared($plugin) ?? array();
	}

	/**
	 * What is wrong with a manifest's areas; empty when nothing is. Install
	 * and activation refuse a plugin with any.
	 *
	 * @param string $plugin   The plugin's name
	 * @param array  $manifest Its plugin.json
	 * @return string[]
	 */
	public static function manifestErrors(string $plugin, array $manifest): array {
		if (!array_key_exists('areas', $manifest)) {
			return array();
		}
		$areas = $manifest['areas'];
		if (!is_array($areas) || ($areas !== array() && array_values($areas) === $areas)) {
			return array('plugin.json "areas" must be an object of area label => { "suggest": word }');
		}
		$errors = array();
		$suggested = array();
		foreach ($areas as $label => $area) {
			$errors = array_merge($errors, self::areaErrors($plugin, (string)$label, $area));
			if (is_array($area) && is_string($area['suggest'] ?? null)) {
				$key = ($area['scope'] ?? 'public') . ':' . $area['suggest'];
				if (isset($suggested[$key])) {
					$errors[] = "areas '{$suggested[$key]}' and '$label' suggest the same word '{$area['suggest']}'";
				}
				$suggested[$key] = (string)$label;
			}
		}
		return $errors;
	}

	/** What is wrong with one declared area; empty when nothing is. */
	private static function areaErrors(string $plugin, string $label, $area): array {
		$errors = array();
		if (!preg_match(self::LABEL_PATTERN, $label)) {
			$errors[] = "area label '$label' may hold only lowercase letters, digits, _ and -";
		}
		if (!is_array($area)) {
			$errors[] = "area '$label' must be an object";
			return $errors;
		}
		$scope = $area['scope'] ?? 'public';
		if (!in_array($scope, AddressSpace::SCOPES, true)) {
			$errors[] = "area '$label': scope must be public or profile";
		}
		$suggest = $area['suggest'] ?? null;
		if (!is_string($suggest) || !preg_match(self::LABEL_PATTERN, $suggest)) {
			$errors[] = "area '$label': suggest must be a word of lowercase letters, digits, _ and -";
		} elseif ($suggest === $plugin) {
			$errors[] = "area '$label': a word may not be the plugin's own name";
		}
		if (array_key_exists('pages', $area)) {
			$pages = $area['pages'];
			if (!is_array($pages) || ($pages !== array() && array_values($pages) === $pages)) {
				$errors[] = "area '$label': pages must be an object of page key => sub-path";
				return $errors;
			}
			foreach ($pages as $key => $sub) {
				if (!preg_match(self::LABEL_PATTERN, (string)$key)) {
					$errors[] = "area '$label': page key '$key' may hold only lowercase letters, digits, _ and -";
				}
				if (!is_string($sub) || ($sub !== '' && !preg_match('#^[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+)*$#', $sub))) {
					$errors[] = "area '$label': page '$key' must be a sub-path with no leading slash, or \"\" for the area itself";
				}
			}
		}
		return $errors;
	}

	/** Every area label the manifest names, well-formed or not; null when it cannot be read. */
	private static function rawLabels(string $plugin): ?array {
		try {
			$areas = PluginHelper::getInstance($plugin)->get('areas', array());
		} catch (Exception $e) {
			return null;
		}
		return is_array($areas) ? array_map('strval', array_keys($areas)) : null;
	}

	/** The plugin's well-formed areas, or null when its manifest cannot be read. */
	private static function readDeclared(string $plugin): ?array {
		if (!PluginHelper::isPluginName($plugin) || SandboxPlugins::isSandboxed($plugin)) {
			return array();
		}
		try {
			$areas = PluginHelper::getInstance($plugin)->get('areas', array());
		} catch (Exception $e) {
			return null;
		}
		$out = array();
		foreach ((array)$areas as $label => $area) {
			$label = (string)$label;
			$errors = self::areaErrors($plugin, $label, $area);
			if (!empty($errors)) {
				error_log("PluginAreas: plugin '$plugin' area left out: " . implode('; ', $errors));
				continue;
			}
			$out[$label] = array(
				'scope'   => (string)($area['scope'] ?? 'public'),
				'suggest' => (string)$area['suggest'],
				'pages'   => is_array($area['pages'] ?? null) ? $area['pages'] : array(),
			);
		}
		return $out;
	}

	/** The active word of an area, or null while it answers at its fallback address. */
	public static function activeWord(string $plugin, string $area): ?string {
		foreach (self::rows() as $row) {
			if ($row['plugin'] === $plugin && $row['area'] === $area && $row['status'] === 'active') {
				return $row['word'];
			}
		}
		return null;
	}

	/**
	 * The public address of an area: /{word} (profile: /profile/{word}), or
	 * while it has no word its fallback /{plugin}/{area} (/profile/{plugin}/{area}).
	 *
	 * @throws InvalidArgumentException for an area the plugin does not declare
	 */
	public static function basePath(string $plugin, string $area): string {
		$declared = self::declared($plugin);
		if (!isset($declared[$area])) {
			throw new InvalidArgumentException("Plugin '$plugin' declares no area '$area'");
		}
		return self::baseFor($declared[$area]['scope'], $plugin, $area);
	}

	/**
	 * The public address of a path under an area: basePath() plus $rest.
	 *
	 * @param string $rest The rest of the address under the area, '' for the area itself
	 */
	public static function areaPath(string $plugin, string $area, string $rest = ''): string {
		$rest = ltrim($rest, '/');
		return self::basePath($plugin, $area) . ($rest !== '' ? '/' . $rest : '');
	}

	/**
	 * The public address of a page an area lists in its "pages", or null while
	 * the plugin is not active, so a caller shows no link.
	 *
	 * @throws InvalidArgumentException for an undeclared area or page key
	 */
	public static function url(string $plugin, string $area, string $page, array $query = array(), bool $absolute = false): ?string {
		if (!PluginHelper::isPluginActive($plugin)) {
			return null;
		}
		$declared = self::declared($plugin);
		if (!isset($declared[$area])) {
			throw new InvalidArgumentException("Plugin '$plugin' declares no area '$area'");
		}
		if (!array_key_exists($page, $declared[$area]['pages'])) {
			throw new InvalidArgumentException("Plugin '$plugin' area '$area' lists no page '$page'");
		}
		$path = self::areaPath($plugin, $area, (string)$declared[$area]['pages'][$page]);
		if (!empty($query)) {
			$path .= '?' . http_build_query($query);
		}
		return $absolute ? LibraryFunctions::get_absolute_url($path) : $path;
	}

	// ── Stored links ───────────────────────────────────────────────────────

	/**
	 * A link as it is shown: a {area:PLUGIN.LABEL}/rest token becomes the
	 * area's current address plus the rest; any other link is returned as
	 * it is. Null when the token's plugin is not active, or no longer has the
	 * area, so the caller hides the link.
	 */
	public static function resolveLink(?string $link): ?string {
		$link = (string)$link;
		if (strpos($link, '{area:') !== 0) {
			return $link;
		}
		if (!preg_match(self::TOKEN_PATTERN, $link, $m)) {
			error_log("PluginAreas: '$link' is not a well-formed {area:PLUGIN.LABEL} link");
			return null;
		}
		list(, $plugin, $area, $rest) = $m;
		if ($rest !== '' && strpos('/?#', $rest[0]) === false) {
			error_log("PluginAreas: link '$link' must go on with /, ? or # after its area");
			return null;
		}
		if (!PluginHelper::isPluginActive($plugin)) {
			return null;
		}
		$declared = self::declared($plugin);
		if (!isset($declared[$area])) {
			error_log("PluginAreas: link '$link' names an area plugin '$plugin' does not declare");
			return null;
		}
		return self::basePath($plugin, $area) . $rest;
	}

	/**
	 * A link a plugin's manifest declares, as it is stored: {area:LABEL} is
	 * written {area:PLUGIN.LABEL}, so the row names its plugin.
	 */
	public static function expandToken(string $plugin, string $link): string {
		return preg_replace('/^\{area:([a-z0-9_-]+)\}/', '{area:' . $plugin . '.$1}', $link);
	}

	// ── Routing (§2.6) ─────────────────────────────────────────────────────

	/**
	 * What the router does with a request path before it matches a route:
	 *   - a retired word: ['redirect' => the area's current address + rest];
	 *   - the internal address of an area that has a word: ['redirect' => /{word}/rest];
	 *   - an active word: ['rewrite' => the internal address];
	 *   - anything else: null.
	 * The caller keeps the query string on a redirect.
	 */
	public static function route(string $path): ?array {
		$rows = self::rows();
		if (empty($rows)) {
			return null;
		}
		$segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
		if (empty($segments)) {
			return null;
		}
		if ($segments[0] === 'profile') {
			if (!isset($segments[1])) {
				return null;
			}
			$scope = 'profile';
			$prefix = '/profile';
			$segments = array_slice($segments, 1);
		} else {
			$scope = 'public';
			$prefix = '';
		}
		$first = $segments[0];
		$rest = count($segments) > 1 ? '/' . implode('/', array_slice($segments, 1)) : '';
		// A forward is a new URL: the decoded path is encoded again, segment
		// by segment, so a %3F or %23 in it stays part of the path.
		$encoded = function (array $parts): string {
			return count($parts) ? '/' . implode('/', array_map('rawurlencode', $parts)) : '';
		};

		foreach ($rows as $row) {
			if ($row['scope'] !== $scope || $row['word'] !== $first) {
				continue;
			}
			if ($row['status'] === 'retired') {
				return array('redirect' => self::baseFor($scope, $row['plugin'], $row['area']) . $encoded(array_slice($segments, 1)));
			}
			return array('rewrite' => $prefix . '/' . $row['plugin'] . '/' . $row['area'] . $rest);
		}

		// The internal address of an area that has a word: one public address per page.
		if (isset($segments[1])) {
			foreach ($rows as $row) {
				if ($row['scope'] === $scope && $row['status'] === 'active'
						&& $row['plugin'] === $first && $row['area'] === $segments[1]) {
					return array('redirect' => $prefix . '/' . $row['word'] . $encoded(array_slice($segments, 2)));
				}
			}
		}
		return null;
	}

	// ── Assigning words ────────────────────────────────────────────────────

	/**
	 * Give each declared area that has no word its suggested word, where the
	 * gatekeeper says it is free. Run at activation and at every sync. Never
	 * fails over a word: an area whose suggestion is taken answers at its
	 * fallback address.
	 *
	 * @return string[] one line per area left at its fallback, saying why
	 */
	public static function assign(string $plugin): array {
		$notes = array();
		if (!self::tableExists()) {
			return $notes;
		}
		$declared = self::readDeclared($plugin);
		if ($declared === null) {
			return $notes;
		}
		$changed = false;
		// A word held for an area the plugin no longer declares (dropped or
		// relabelled) reaches nothing and nobody could release it: it goes, so
		// a relabelled area can take it below.
		// Only a label gone from the manifest counts: an area left out because
		// its entry is malformed keeps its words (the owner's renames) until
		// the entry is fixed.
		$labels = self::rawLabels($plugin);
		foreach (self::rows() as $row) {
			if ($row['plugin'] === $plugin && $labels !== null && !in_array($row['area'], $labels, true)) {
				$orphan = self::findRow($row['scope'], $row['word']);
				if ($orphan !== null) {
					$orphan->permanent_delete();
					$changed = true;
					$notes[] = "$plugin no longer has an area '{$row['area']}': its word '{$row['word']}' is free";
				}
			}
		}
		self::forget();
		foreach ($declared as $label => $area) {
			if (self::activeWord($plugin, $label) !== null || $area['suggest'] === '') {
				continue;
			}
			$holder = AddressSpace::holder($area['scope'], $area['suggest']);
			if ($holder === null) {
				self::insert($area['scope'], $area['suggest'], $plugin, $label, 'active');
				$changed = true;
			} elseif ($holder['kind'] === 'word' && $holder['plugin'] === $plugin && $holder['area'] === $label) {
				self::setRow($area['scope'], $area['suggest'], $plugin, $label, 'active');
				$changed = true;
			} else {
				$notes[] = "$plugin area '$label' answers at " . self::baseFor($area['scope'], $plugin, $label)
					. " because '{$area['suggest']}' is taken: {$holder['reason']}";
			}
		}
		// A cached page is answered before the word step: it must not outlive the change.
		if ($changed) {
			StaticPageCache::clearAll();
		}
		return $notes;
	}

	/**
	 * Rename an area's word. The old word is kept as retired and forwards to
	 * the new one. Clears the page cache and moves the SEO rows under the old
	 * address to the new one.
	 *
	 * @throws InvalidArgumentException when the word is not well formed or not free
	 */
	public static function rename(string $plugin, string $area, string $word): void {
		$declared = self::declared($plugin);
		if (!isset($declared[$area])) {
			throw new InvalidArgumentException("Plugin '$plugin' declares no area '$area'");
		}
		self::assertWord($word, $plugin);
		$scope = $declared[$area]['scope'];
		$current = self::activeWord($plugin, $area);
		if ($current === $word) {
			return;
		}
		$holder = AddressSpace::holder($scope, $word);
		$own_retired = $holder !== null && $holder['kind'] === 'word' && $holder['plugin'] === $plugin && $holder['area'] === $area;
		if ($holder !== null && !$own_retired) {
			throw new InvalidArgumentException("'$word' is taken: {$holder['reason']}");
		}
		$old_base = self::baseFor($scope, $plugin, $area);
		DbConnector::transaction(function () use ($scope, $word, $plugin, $area, $current, $own_retired) {
			if ($current !== null) {
				self::setRow($scope, $current, $plugin, $area, 'retired');
			}
			if ($own_retired) {
				self::setRow($scope, $word, $plugin, $area, 'active');
			} else {
				self::insert($scope, $word, $plugin, $area, 'active');
			}
		});
		self::afterChange($old_base, self::baseFor($scope, $plugin, $area));
	}

	/**
	 * Give a word another area holds (active or retired) to this area. The
	 * area that held it falls back to its internal address; this area's own
	 * word, if it had one, is kept as retired and forwards here.
	 *
	 * @throws InvalidArgumentException when the word is free (rename instead) or held by core or a plugin name
	 */
	public static function give(string $scope, string $word, string $plugin, string $area): void {
		$declared = self::declared($plugin);
		if (!isset($declared[$area])) {
			throw new InvalidArgumentException("Plugin '$plugin' declares no area '$area'");
		}
		if ($declared[$area]['scope'] !== $scope) {
			throw new InvalidArgumentException("Plugin '$plugin' area '$area' is in the {$declared[$area]['scope']} scope, not $scope");
		}
		self::assertWord($word, $plugin);
		$holder = AddressSpace::holder($scope, $word);
		if ($holder === null) {
			throw new InvalidArgumentException("'$word' is free: rename the area to it instead");
		}
		if ($holder['kind'] !== 'word') {
			throw new InvalidArgumentException("'$word' cannot be given: {$holder['reason']}");
		}
		if ($holder['plugin'] === $plugin && $holder['area'] === $area) {
			self::rename($plugin, $area, $word);
			return;
		}
		$current = self::activeWord($plugin, $area);
		$old_base = self::baseFor($scope, $plugin, $area);
		// The area losing an active word keeps its pages' SEO text: its rows
		// under the word move to its fallback before this area's move in.
		$loser = $holder['status'] === 'active' ? array($holder['plugin'], $holder['area'], self::baseFor($scope, $holder['plugin'], $holder['area'])) : null;
		DbConnector::transaction(function () use ($scope, $word, $plugin, $area, $current) {
			if ($current !== null) {
				self::setRow($scope, $current, $plugin, $area, 'retired');
			}
			$row = self::findRow($scope, $word);
			$row->set('paw_plugin', $plugin);
			$row->set('paw_area', $area);
			$row->set('paw_status', 'active');
			$row->save();
			self::forget();
		});
		if ($loser !== null) {
			self::afterChange($loser[2], self::baseFor($scope, $loser[0], $loser[1]));
		}
		self::afterChange($old_base, self::baseFor($scope, $plugin, $area));
	}

	/**
	 * Free a retired word: its forwarding stops and anyone may take it.
	 *
	 * @throws InvalidArgumentException when the word is not a retired word
	 */
	public static function free(string $scope, string $word): void {
		$row = self::findRow($scope, $word);
		if ($row === null || $row->get('paw_status') !== 'retired') {
			throw new InvalidArgumentException("'$word' is not a retired word");
		}
		$row->permanent_delete();
		self::forget();
		StaticPageCache::clearAll();
	}

	/** Delete every word of a plugin, retired ones included (uninstall). */
	public static function deleteForPlugin(string $plugin): void {
		if (!self::tableExists()) {
			return;
		}
		$deleted = false;
		foreach (new MultiPluginAreaWord(array('paw_plugin' => $plugin)) as $row) {
			$row->permanent_delete();
			$deleted = true;
		}
		self::forget();
		if ($deleted) {
			StaticPageCache::clearAll();
		}
	}

	// ── What the owner sees ────────────────────────────────────────────────

	/**
	 * A plugin's areas as the Plugins page shows them: label =>
	 * ['scope', 'suggest', 'word' (or null), 'address', 'retired' => [words],
	 * 'reason' (why it is at its fallback, or null)].
	 */
	public static function status(string $plugin): array {
		$out = array();
		foreach (self::declared($plugin) as $label => $area) {
			$word = self::activeWord($plugin, $label);
			$retired = array();
			foreach (self::rows() as $row) {
				if ($row['plugin'] === $plugin && $row['area'] === $label && $row['status'] === 'retired') {
					$retired[] = $row['word'];
				}
			}
			$reason = null;
			if ($word === null && $area['suggest'] !== '') {
				$holder = AddressSpace::holder($area['scope'], $area['suggest']);
				$reason = $holder !== null ? "'{$area['suggest']}' is taken: {$holder['reason']}" : null;
			}
			$out[$label] = array('scope' => $area['scope'], 'suggest' => $area['suggest'], 'word' => $word,
				'address' => self::baseFor($area['scope'], $plugin, $label), 'retired' => $retired, 'reason' => $reason);
		}
		return $out;
	}

	/**
	 * Words a site gave an area that core now answers too (§2.8): the site
	 * keeps its word, and the owner is told so they can rename.
	 *
	 * @param string|null $root A public_html tree to read core from (the incoming release in the upgrade preflight)
	 * @return string[]
	 */
	public static function coreClashes(?string $root = null): array {
		$out = array();
		foreach (self::rows() as $row) {
			$core = AddressSpace::coreHolds($row['scope'], $row['word'], $root);
			if ($core !== null) {
				$where = ($row['scope'] === 'profile' ? '/profile/' : '/') . $row['word'];
				$out[] = "$where is the {$row['plugin']} area '{$row['area']}'" . ($row['status'] === 'retired' ? ' (retired)' : '')
					. ", and core now answers it too ($core). The site keeps its word, so core's page is not reachable there: rename the area on the Plugins page.";
			}
		}
		return $out;
	}

	/** Why a plugin may not be installed under this name, or null (R11). */
	public static function nameRefusal(string $name): ?string {
		foreach (self::rows() as $row) {
			if ($row['word'] === $name) {
				return "Plugin name '$name' is " . ($row['status'] === 'active' ? 'the word of' : 'a retired word of')
					. " the {$row['plugin']} area '{$row['area']}', so its pages would answer there. Choose a distinctive plugin name, or free the word on the Plugins page.";
			}
		}
		return null;
	}

	// ── Internals ──────────────────────────────────────────────────────────

	private static function baseFor(string $scope, string $plugin, string $area): string {
		$prefix = $scope === 'profile' ? '/profile' : '';
		$word = null;
		foreach (self::rows() as $row) {
			if ($row['scope'] === $scope && $row['plugin'] === $plugin && $row['area'] === $area && $row['status'] === 'active') {
				$word = $row['word'];
				break;
			}
		}
		return $word !== null ? $prefix . '/' . $word : $prefix . '/' . $plugin . '/' . $area;
	}

	private static function assertWord(string $word, string $plugin): void {
		if (!preg_match(self::LABEL_PATTERN, $word)) {
			throw new InvalidArgumentException("'$word' may hold only lowercase letters, digits, _ and -");
		}
		if ($word === $plugin) {
			throw new InvalidArgumentException("A word may not be the plugin's own name");
		}
	}

	private static function tableExists(): bool {
		try {
			return (bool)DbConnector::get_instance()->get_db_link()
				->query("SELECT to_regclass('paw_plugin_area_words') IS NOT NULL")->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}

	private static function findRow(string $scope, string $word): ?PluginAreaWord {
		foreach (new MultiPluginAreaWord(array('paw_scope' => $scope, 'paw_word' => $word)) as $row) {
			return $row;
		}
		return null;
	}

	private static function insert(string $scope, string $word, string $plugin, string $area, string $status): void {
		$row = new PluginAreaWord(null);
		$row->set('paw_scope', $scope);
		$row->set('paw_word', $word);
		$row->set('paw_plugin', $plugin);
		$row->set('paw_area', $area);
		$row->set('paw_status', $status);
		$row->save();
		self::forget();
	}

	private static function setRow(string $scope, string $word, string $plugin, string $area, string $status): void {
		$row = self::findRow($scope, $word);
		if ($row === null || $row->get('paw_plugin') !== $plugin || $row->get('paw_area') !== $area) {
			throw new RuntimeException("PluginAreas: no row for '$word' held by $plugin area '$area'");
		}
		$row->set('paw_status', $status);
		$row->save();
		self::forget();
	}

	/**
	 * After a word changes: the page cache is cleared (cached pages are served
	 * before routing, so a copy at an old word would keep answering), and the
	 * SEO rows under the old address move to the new one (§2.5).
	 */
	private static function afterChange(string $old_base, string $new_base): void {
		StaticPageCache::clearAll();
		if ($old_base === $new_base) {
			return;
		}
		$dblink = DbConnector::get_instance()->get_db_link();
		$q = $dblink->prepare(
			'SELECT spm_seo_page_metadata_id FROM spm_seo_page_metadata WHERE spm_path = ? OR starts_with(spm_path, ?)');
		$taken = $dblink->prepare('SELECT 1 FROM spm_seo_page_metadata WHERE spm_path = ?');
		$q->execute(array($old_base, $old_base . '/'));
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
			$seo = new SeoPageMetadata((int)$id, TRUE);
			$path = (string)$seo->get('spm_path');
			$new_path = $new_base . substr($path, strlen($old_base));
			$taken->execute(array($new_path));
			if ($taken->fetchColumn()) {
				error_log("PluginAreas: SEO row for $path not moved: $new_path already has one");
				continue;
			}
			$seo->set('spm_path', $new_path);
			$seo->save();
		}
	}
}
