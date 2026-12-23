<?php
/**
 * PluginAreas — plugin areas and the public words they answer at
 * (specs/plugin_page_addresses.md §2).
 *
 * A plugin divides its pages into areas, declared in plugin.json:
 *
 *     "areas": {
 *         "cart":    { "word": "cart", "fallback": "basket", "pages": { "cart": "", "checkout": "checkout" } },
 *         "account": { "word": "billing", "scope": "profile" }
 *     }
 *
 * Each area answers at its internal address /{plugin}/{area}/... (profile
 * scope: /profile/{plugin}/{area}/...), which the plugin's serve.php routes
 * declare, and at a public word: /{word}/... (or /profile/{word}/...). The
 * word comes from the manifest alone: the area takes its "word" when that is
 * free, else its "fallback" when that is, else it answers at its internal
 * address. Nobody changes a word on a site. The router turns a word into the internal address
 * (route()); links are built from the area, never written as text (url(),
 * areaPath(), a model's $url_area, and the {area:PLUGIN.LABEL} token stored in
 * menu rows and publicPaths).
 *
 * Which area got which word lives in paw_plugin_area_words (PluginAreaWord),
 * so an area keeps the word it got: a plugin activated later never takes it.
 * Whether a word is free is AddressSpace::holder()'s answer alone.
 *
 * @version 1.5 - assign() is one process at a time: two syncs at once met on one word and one of them stopped
 * @version 1.4 - rows() reads the words table without first asking whether it exists (one statement a request, not two); the question is still asked first inside an open transaction
 * @version 1.3 - pagePath(): a listed page's address for the plugin's own code, never null
 * @version 1.2 - words come from the manifest only: word, then fallback, then the internal address; no renames, retired words or Addresses page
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
	 * Every word row: ['id', 'scope', 'word', 'plugin', 'area'].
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
			// The table is simply read: every request asks, and asking first
			// whether it exists was a second statement on each of them. Inside
			// an open transaction the question is still asked first, because a
			// statement that fails there spoils every statement after it.
			$exists = true;
			if ($dblink->inTransaction()) {
				$exists = (bool)$dblink->query("SELECT to_regclass('paw_plugin_area_words') IS NOT NULL")->fetchColumn();
			}
			if ($exists) {
				$q = $dblink->query('SELECT paw_plugin_area_word_id, paw_scope, paw_word, paw_plugin, paw_area
					FROM paw_plugin_area_words ORDER BY paw_plugin_area_word_id');
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
					$rows[] = array('id' => (int)$r['paw_plugin_area_word_id'], 'scope' => $r['paw_scope'],
						'word' => $r['paw_word'], 'plugin' => $r['paw_plugin'], 'area' => $r['paw_area']);
				}
			}
		} catch (PDOException $e) {
			// No such table (SQLSTATE 42P01) is the answer "no words", kept for
			// the request like any other; anything else is no answer at all.
			if ($e->getCode() !== '42P01') {
				return array();
			}
			$rows = array();
		}
		self::$rows = $rows;
		return $rows;
	}

	/** Forget the rows read, so the next ask reads the table again. */
	public static function forget(): void {
		self::$rows = null;
	}

	/**
	 * A plugin's declared areas, label => ['scope', 'word', 'fallback' (or null), 'pages'].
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
			return array('plugin.json "areas" must be an object of area label => { "word": word }');
		}
		$errors = array();
		$named = array();
		foreach ($areas as $label => $area) {
			$errors = array_merge($errors, self::areaErrors($plugin, (string)$label, $area));
			if (!is_array($area)) {
				continue;
			}
			foreach (array('word', 'fallback') as $key) {
				if (!is_string($area[$key] ?? null)) {
					continue;
				}
				$where = ($area['scope'] ?? 'public') . ':' . $area[$key];
				if (isset($named[$where]) && $named[$where] !== (string)$label) {
					$errors[] = "areas '{$named[$where]}' and '$label' both name the word '{$area[$key]}'";
				}
				$named[$where] = (string)$label;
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
		foreach (array('word' => true, 'fallback' => false) as $key => $required) {
			if (!$required && !array_key_exists($key, $area)) {
				continue;
			}
			$word = $area[$key] ?? null;
			if (!is_string($word) || !preg_match(self::LABEL_PATTERN, $word)) {
				$errors[] = "area '$label': $key must be a word of lowercase letters, digits, _ and -";
			} elseif ($word === $plugin) {
				$errors[] = "area '$label': $key may not be the plugin's own name";
			}
		}
		if (isset($area['word'], $area['fallback']) && $area['word'] === $area['fallback']) {
			$errors[] = "area '$label': fallback must differ from word";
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
				'scope'    => (string)($area['scope'] ?? 'public'),
				'word'     => (string)$area['word'],
				'fallback' => isset($area['fallback']) ? (string)$area['fallback'] : null,
				'pages'    => is_array($area['pages'] ?? null) ? $area['pages'] : array(),
			);
		}
		return $out;
	}

	/** The word an area answers at, or null while it answers at its internal address. */
	public static function activeWord(string $plugin, string $area): ?string {
		foreach (self::rows() as $row) {
			if ($row['plugin'] === $plugin && $row['area'] === $area) {
				return $row['word'];
			}
		}
		return null;
	}

	/**
	 * The public address of an area: /{word} (profile: /profile/{word}), or
	 * while it has no word its internal address /{plugin}/{area} (/profile/{plugin}/{area}).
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
		return self::pagePath($plugin, $area, $page, $query, $absolute);
	}

	/**
	 * The public address of a page an area lists in its "pages", whether or
	 * not the plugin is active: for the plugin's own code, which runs only
	 * while it is, and needs a plain string (a redirect, a form action).
	 * Others call url(), which is null while the plugin is off.
	 *
	 * @throws InvalidArgumentException for an undeclared area or page key
	 */
	public static function pagePath(string $plugin, string $area, string $page, array $query = array(), bool $absolute = false): string {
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

		foreach ($rows as $row) {
			if ($row['scope'] === $scope && $row['word'] === $first) {
				return array('rewrite' => $prefix . '/' . $row['plugin'] . '/' . $row['area'] . $rest);
			}
		}

		// The internal address of an area that has a word: one public address
		// per page. A forward is a new URL: the decoded path is encoded again,
		// segment by segment, so a %3F or %23 in it stays part of the path.
		if (isset($segments[1])) {
			foreach ($rows as $row) {
				if ($row['scope'] === $scope && $row['plugin'] === $first && $row['area'] === $segments[1]) {
					$under = array_slice($segments, 2);
					return array('redirect' => $prefix . '/' . $row['word']
						. (count($under) ? '/' . implode('/', array_map('rawurlencode', $under)) : ''));
				}
			}
		}
		return null;
	}

	// ── Assigning words ────────────────────────────────────────────────────

	/**
	 * Give each declared area that has no word the first of its "word" and
	 * "fallback" the gatekeeper says is free; with neither free it answers at
	 * its internal address. Run at activation and at every sync. An area keeps
	 * the word it got while its manifest still names it, so links to it stay
	 * good; a word the manifest no longer names for that area is let go first.
	 *
	 * One process at a time gives out words. Two at once (an upgrade's sync and an
	 * admin's) would both read a word as free, and the second insert would be
	 * refused as a duplicate and end that sync. Inside a transaction the turn
	 * lasts until it ends, because its rows are seen by nobody before that.
	 *
	 * @return string[] one line per area not at its word, saying why
	 */
	public static function assign(string $plugin): array {
		if (!self::tableExists()) {
			return array();
		}
		$db = DbConnector::get_instance()->get_db_link();
		$in_transaction = $db->inTransaction();
		try {
			$db->query('SELECT ' . ($in_transaction ? 'pg_advisory_xact_lock' : 'pg_advisory_lock') . "(hashtext('plugin_area_words'))");
		} catch (PDOException $e) {
			// 55P03: the wait ran out (DbConnector's lock_timeout). In a transaction
			// nothing more can run after it, so there it ends the activation.
			if ($in_transaction || $e->getCode() !== '55P03') {
				throw $e;
			}
			return array("$plugin: its areas were not looked at, because another plugin change is still under way. Run Sync again.");
		}
		self::forget();   // what was read before our turn may be old
		try {
			return self::giveWords($plugin);
		} finally {
			if (!$in_transaction) {
				$db->query("SELECT pg_advisory_unlock(hashtext('plugin_area_words'))");
			}
		}
	}

	/** assign(), in its turn. */
	private static function giveWords(string $plugin): array {
		$notes = array();
		$declared = self::readDeclared($plugin);
		$labels = self::rawLabels($plugin);
		if ($declared === null || $labels === null) {
			return $notes;
		}
		// Let go of a word the manifest no longer gives that area: the area
		// was dropped or relabelled, or its word and fallback changed. An area
		// left out because its entry is malformed keeps its word until the
		// entry is fixed.
		$moved = array();
		foreach (self::rows() as $row) {
			if ($row['plugin'] !== $plugin) {
				continue;
			}
			$area = $declared[$row['area']] ?? null;
			$gone = !in_array($row['area'], $labels, true);
			$renamed = $area !== null && ($area['scope'] !== $row['scope']
				|| !in_array($row['word'], array($area['word'], $area['fallback']), true));
			if ($gone || $renamed) {
				$old = self::findRow($row['scope'], $row['word']);
				if ($old !== null) {
					$old->permanent_delete();
				}
				$moved[$row['area']] = ($row['scope'] === 'profile' ? '/profile/' : '/') . $row['word'];
				if ($gone) {
					$notes[] = "$plugin no longer has an area '{$row['area']}': its word '{$row['word']}' is free";
				}
			}
		}
		self::forget();
		$changed = !empty($moved);
		foreach ($declared as $label => $area) {
			if (self::activeWord($plugin, $label) !== null) {
				continue;
			}
			$why = array();
			foreach (array($area['word'], $area['fallback']) as $word) {
				if ($word === null) {
					continue;
				}
				$holder = AddressSpace::holder($area['scope'], $word);
				if ($holder === null) {
					self::insert($area['scope'], $word, $plugin, $label);
					$changed = true;
					break;
				}
				$why[] = "'$word' is taken: {$holder['reason']}";
			}
			if (!empty($why)) {
				$notes[] = "$plugin area '$label' answers at " . self::baseFor($area['scope'], $plugin, $label)
					. ' because ' . implode('; ', $why);
			}
			if (isset($moved[$label])) {
				self::moveSeo($moved[$label], self::baseFor($area['scope'], $plugin, $label));
			}
		}
		// A cached page is answered before the word step: it must not outlive the change.
		if ($changed) {
			StaticPageCache::clearAll();
		}
		return $notes;
	}

	/** Delete every word of a plugin (uninstall). */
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

	// ── What the Plugins page shows ────────────────────────────────────────

	/**
	 * A plugin's areas as the Plugins page shows them: label =>
	 * ['scope', 'word' (the one it answers at, or null), 'address',
	 * 'reason' (why it is not at its manifest word, or null)].
	 */
	public static function status(string $plugin): array {
		$out = array();
		foreach (self::declared($plugin) as $label => $area) {
			$word = self::activeWord($plugin, $label);
			$reason = null;
			if ($word !== $area['word']) {
				$holder = AddressSpace::holder($area['scope'], $area['word']);
				$reason = $holder !== null ? "'{$area['word']}' is taken: {$holder['reason']}" : null;
			}
			$out[$label] = array('scope' => $area['scope'], 'word' => $word,
				'address' => self::baseFor($area['scope'], $plugin, $label), 'reason' => $reason);
		}
		return $out;
	}

	/**
	 * Words an area holds that core now answers too (§2.8): the area keeps
	 * its word, so core's page is not reachable there, and this says so.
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
				$out[] = "$where is the {$row['plugin']} area '{$row['area']}', and core now answers it too ($core). "
					. "The area keeps its word, so core's page is not reachable there.";
			}
		}
		return $out;
	}

	/** Why a plugin may not be installed under this name, or null (R11). */
	public static function nameRefusal(string $name): ?string {
		foreach (self::rows() as $row) {
			if ($row['word'] === $name) {
				return "Plugin name '$name' is the word of the {$row['plugin']} area '{$row['area']}', so its pages "
					. "would answer there. Choose a distinctive plugin name.";
			}
		}
		return null;
	}

	// ── Internals ──────────────────────────────────────────────────────────

	private static function baseFor(string $scope, string $plugin, string $area): string {
		$prefix = $scope === 'profile' ? '/profile' : '';
		$word = null;
		foreach (self::rows() as $row) {
			if ($row['scope'] === $scope && $row['plugin'] === $plugin && $row['area'] === $area) {
				$word = $row['word'];
				break;
			}
		}
		return $word !== null ? $prefix . '/' . $word : $prefix . '/' . $plugin . '/' . $area;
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

	private static function insert(string $scope, string $word, string $plugin, string $area): void {
		$row = new PluginAreaWord(null);
		$row->set('paw_scope', $scope);
		$row->set('paw_word', $word);
		$row->set('paw_plugin', $plugin);
		$row->set('paw_area', $area);
		$row->save();
		self::forget();
	}

	/** After an area's address changes, the SEO rows under the old one move to the new one. */
	private static function moveSeo(string $old_base, string $new_base): void {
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
