<?php
/**
 * The file origin tags, read from core and from every plugin's manifest.
 *
 * Every file row carries an origin tag (`fil_source`) saying what made it, and the
 * catalog says what each tag is called and whether listings show it. Core's own
 * tags are written in File::core_source_catalog(). A plugin lists its tags in
 * its `plugin.json` under contracts:
 *
 *   "contracts": {
 *     "file_source": [
 *       { "tag": "forum_attachment", "label": "Forum attachments", "internal": false, "default_view": false }
 *     ]
 *   }
 *
 *   tag          What the file rows carry. Required.
 *   label        Human name. Listing filters and pickers show it. Required.
 *   internal     A file the system made for its own use; no browse surface lists
 *                it. Optional, default false.
 *   default_view Included when a listing opens with no filter chosen. Optional,
 *                default false.
 *   owner_only   The file is as private as what it belongs to: no staff level
 *                opens or changes it, and the feature that made it decides who
 *                else sees it, on its own pages. Optional, default false.
 *
 * Every plugin on disk is read, active or not: an inactive plugin's files keep
 * their name, and an internal tag stays unlisted while its plugin is off.
 * This class is the reader and the checker of the contract: it does not go
 * through PluginContracts::entries(), which reads active plugins only, and
 * the rule for a tag two plugins claim is the one written here.
 *
 * Files outlive manifests. A manifest that still has the retired top-level
 * `fileSources` key (tag => declaration) is refused when its plugin is
 * validated, and is still read here, for the catalog, the flags and tagsOf()
 * alike: a plugin left behind by an upgrade keeps its internal tags unlisted
 * and its files' owner known. A tag listed both ways takes the entry.
 *
 * A tag core owns cannot be declared by a plugin, and two plugins cannot declare
 * the same tag. Either is reported by errorsFor() (run when a plugin is
 * validated, and on every sync); at runtime core's entry wins, and between
 * plugins the active one installed first keeps the tag (byPrecedence), so the
 * catalog is total whether or not the check has been run.
 *
 * A sandboxed plugin that takes uploads (manifest accept_uploads) has one tag,
 * sbx_{plugin}, labelled by its title (sandboxTags()). No native plugin may be
 * named sbx..., so it cannot collide.
 *
 * @version 1.6 - owner_only: files no staff level opens
 * @version 1.5 - tags are contracts.file_source entries; the retired fileSources key is refused and still read
 * @version 1.4 - tagsOf(): the tags one plugin's manifest declares
 * @version 1.3 - each installed sandboxed plugin that takes uploads names its files' tag (spec sandboxed_plugin_uploads)
 * @version 1.2 - a tag two plugins claim goes to the active plugin installed first, not to directory order
 * @changelog 1.1 - a usable tag with a stray key stays in the catalog as declared; errorsFor() can check against a set of plugins
 * @changelog 1.0
 */
class FileSourceDeclarations {

	/** A tag is lowercase letters, digits and underscores, and fits fil_source (varchar(64)). */
	const TAG_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

	/** @var array|null tag => spec, the merged catalog */
	private static $catalog = null;

	/** @var array|null plugin => tag => declaration from its manifest */
	private static $manifests = null;

	/** @var array plugin => true, for a plugin whose file_source list is malformed */
	private static $malformed = array();

	/** @var array tag => spec, declared at runtime by a test process */
	private static $test_declarations = array();

	/** @var string|null a test process's stand-in for the plugins directory */
	private static $test_plugin_dir = null;

	/**
	 * Core's tags, then every plugin's, then any a test declared. Keyed by tag.
	 *
	 * @return array<string,array{label:string,internal:bool,default_view:bool,owner_only?:bool}>
	 */
	public static function catalog(): array {
		if (self::$catalog !== null) return self::$catalog;

		$catalog = File::core_source_catalog();
		foreach (self::byPrecedence(self::manifests()) as $plugin => $declared) {
			foreach ($declared as $tag => $spec) {
				// Only an unusable tag or label drops a declaration: an internal
				// tag with a stray key must stay internal, never become listable.
				// errorsFor() still reports every shape problem.
				if (isset($catalog[$tag]) || !self::usable($tag, $spec)) {
					continue;
				}
				$catalog[$tag] = self::normalize($spec);
			}
		}
		foreach (self::sandboxTags() as $tag => $spec) {
			if (!isset($catalog[$tag])) $catalog[$tag] = $spec;
		}
		foreach (self::$test_declarations as $tag => $spec) {
			if (!isset($catalog[$tag])) $catalog[$tag] = $spec;
		}

		self::$catalog = $catalog;
		return self::$catalog;
	}

	/**
	 * The tags one plugin's own manifest declares, usable or not, whether the
	 * plugin is active or not. Empty for a plugin with no readable manifest.
	 *
	 * @return string[]
	 */
	public static function tagsOf(string $plugin): array {
		return array_map('strval', array_keys(self::manifests()[$plugin] ?? array()));
	}

	/**
	 * What is wrong with one plugin's declarations: a malformed entry, a tag core
	 * owns, or a tag another plugin also declares — any plugin on disk, or only
	 * those named in $against (activation checks against the active plugins, so
	 * a newcomer is refused rather than the plugin that already owns the tag).
	 * Empty when nothing is.
	 *
	 * @return string[]
	 */
	public static function errorsFor(string $plugin, ?array $against = null): array {
		$manifests = self::manifests();
		if (isset(self::$malformed[$plugin])) {
			return array("contracts 'file_source' must be a list of entries, each an object with a tag");
		}
		$declared = $manifests[$plugin] ?? array();

		$core = File::core_source_catalog();
		$errors = array();
		foreach ($declared as $tag => $spec) {
			foreach (self::shapeErrors($tag, $spec) as $error) {
				$errors[] = "contracts 'file_source' '{$tag}': {$error}";
			}
			if (isset($core[$tag])) {
				$errors[] = "contracts 'file_source' '{$tag}': core already owns this tag";
			}
			foreach ($manifests as $other => $other_declared) {
				if ($other === $plugin) continue;
				if ($against !== null && !in_array($other, $against, true)) continue;
				if (array_key_exists($tag, $other_declared)) {
					$errors[] = "contracts 'file_source' '{$tag}': also declared by plugin '{$other}'";
				}
			}
		}
		return $errors;
	}

	/**
	 * Declare a tag for the life of this process. Tests use it so a core test
	 * never depends on a plugin being installed; nothing outside a test process
	 * calls it, and a web request cannot.
	 *
	 * @throws LogicException outside the CLI, or for a tag already in the catalog
	 */
	public static function declareForTest(string $tag, array $spec): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('FileSourceDeclarations::declareForTest is for test processes only.');
		}
		$errors = self::shapeErrors($tag, $spec);
		if ($errors !== array()) {
			throw new LogicException("Test file source '{$tag}': " . implode('; ', $errors));
		}
		if (isset(self::catalog()[$tag])) {
			throw new LogicException("Test file source '{$tag}' is already in the catalog.");
		}
		self::$test_declarations[$tag] = self::normalize($spec);
		self::$catalog = null;
	}

	/**
	 * Read plugin manifests from $dir instead of plugins/ for the rest of this
	 * process, or from plugins/ again when $dir is null. Tests use it to stand up
	 * colliding and malformed manifests without touching the tree.
	 *
	 * @throws LogicException outside the CLI
	 */
	public static function usePluginDirForTest(?string $dir): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('FileSourceDeclarations::usePluginDirForTest is for test processes only.');
		}
		self::$test_plugin_dir = $dir;
		self::$catalog = null;
		self::$manifests = null;
		self::$malformed = array();
	}

	/** Drop the cached manifests (a sync or an activation changed them). */
	public static function reset(): void {
		self::$catalog = null;
		self::$manifests = null;
		self::$malformed = array();
	}

	/** reset(), and drop what a test process declared or pointed at. */
	public static function resetForTests(): void {
		self::reset();
		self::$test_declarations = array();
		self::$test_plugin_dir = null;
		self::$test_rank = null;
	}

	/** @var array|null plugin => installed time, standing in for plg_plugins in a test process */
	private static $test_rank = null;

	/**
	 * Treat these plugins as active, installed at these times, instead of reading
	 * plg_plugins — so a test can stand up a clash between active plugins.
	 *
	 * @param array<string,string> $rank plugin => installed time
	 * @throws LogicException outside the CLI
	 */
	public static function usePluginRankForTest(array $rank): void {
		if (php_sapi_name() !== 'cli') {
			throw new LogicException('FileSourceDeclarations::usePluginRankForTest is for test processes only.');
		}
		self::$test_rank = $rank;
		self::$catalog = null;
	}

	// ── internals ───────────────────────────────────────────────────────────

	/**
	 * plugin => tag => declaration, every plugin on disk, in directory order.
	 * A plugin whose file_source list is not a list of entries with a tag is
	 * noted in $malformed, and what could be read of it is still kept.
	 */
	/**
	 * The tag of each installed sandboxed plugin whose manifest takes uploads:
	 * sbx_{plugin} => "{title} files", listed, not in the default view.
	 *
	 * @return array<string,array{label:string,internal:bool,default_view:bool}>
	 */
	private static function sandboxTags(): array {
		$out = array();
		try {
			foreach (SandboxPlugins::installedOnDisk() as $name) {
				try {
					$manifest = SandboxPlugins::manifest($name);
				} catch (SandboxManifestException $e) {
					continue;
				}
				if ($manifest->acceptsUploads()) {
					$out['sbx_' . $name] = array('label' => $manifest->title() . ' files', 'internal' => false, 'default_view' => false);
				}
			}
		} catch (Throwable $e) {
			// No database (a CLI tool before it is configured): no sandboxed plugin is installed.
		}
		return $out;
	}

	private static function manifests(): array {
		if (self::$manifests !== null) return self::$manifests;

		$out = array();
		self::$malformed = array();
		$plugin_dir = self::$test_plugin_dir ?? PathHelper::getIncludePath('plugins');
		foreach ((array)glob($plugin_dir . '/*/plugin.json') as $path) {
			$plugin = basename(dirname($path));
			$data = json_decode((string)@file_get_contents($path), true);
			if (!is_array($data)) continue;
			$declared = array();
			$found = false;
			// The retired key first, so an entry for the same tag stands over it.
			if (array_key_exists('fileSources', $data) && is_array($data['fileSources'])
					&& ($data['fileSources'] === array() || !array_is_list($data['fileSources']))) {
				$declared = $data['fileSources'];
				$found = true;
			}
			$block = is_array($data['contracts'] ?? null) ? $data['contracts'] : array();
			if (array_key_exists('file_source', $block)) {
				$entries = $block['file_source'];
				if (!is_array($entries) || ($entries !== array() && !array_is_list($entries))) {
					self::$malformed[$plugin] = true;
				} else {
					foreach ($entries as $entry) {
						if (!is_array($entry) || !isset($entry['tag']) || !is_string($entry['tag'])) {
							self::$malformed[$plugin] = true;
							continue;
						}
						$tag = $entry['tag'];
						unset($entry['tag']);
						$declared[$tag] = $entry;
					}
					$found = true;
				}
			}
			if ($found) {
				$out[$plugin] = $declared;
			}
		}

		self::$manifests = $out;
		return self::$manifests;
	}

	/**
	 * Manifests in the order a tag two plugins claim is settled: active plugins
	 * first, earliest installed first — the plugin that already owned the tag
	 * keeps it when a newcomer claims it — then the rest by name.
	 */
	private static function byPrecedence(array $manifests): array {
		$rank = array();
		if (self::$test_rank !== null) {
			$rank = self::$test_rank;
		} else {
			try {
				$q = DbConnector::GetPreparedStatement('SELECT plg_name, plg_active, plg_installed_time FROM plg_plugins');
				$q->execute();
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
					if ((int)$row['plg_active'] === 1) {
						$rank[$row['plg_name']] = (string)($row['plg_installed_time'] ?? '9999');
					}
				}
			} catch (Throwable $e) {
				// No plugin table to read (a fresh install): directory order.
			}
		}
		uksort($manifests, function ($a, $b) use ($rank) {
			$ra = isset($rank[$a]);
			$rb = isset($rank[$b]);
			if ($ra !== $rb) {
				return $ra ? -1 : 1;
			}
			if ($ra && $rank[$a] !== $rank[$b]) {
				return strcmp($rank[$a], $rank[$b]);
			}
			return strcmp($a, $b);
		});
		return $manifests;
	}

	/** @return string[] */
	private static function shapeErrors($tag, $spec): array {
		$errors = array();
		if (!is_string($tag) || !preg_match(self::TAG_PATTERN, $tag)) {
			$errors[] = 'a tag is lowercase letters, digits and underscores, starting with a letter, at most 64 characters';
		}
		if (!is_array($spec)) {
			$errors[] = 'the declaration must be an object';
			return $errors;
		}
		if (!isset($spec['label']) || !is_string($spec['label']) || trim($spec['label']) === '') {
			$errors[] = "'label' is required";
		}
		foreach (array('internal', 'default_view', 'owner_only') as $flag) {
			if (array_key_exists($flag, $spec) && !is_bool($spec[$flag])) {
				$errors[] = "'{$flag}' must be true or false";
			}
		}
		foreach (array_keys($spec) as $key) {
			if (!in_array($key, array('label', 'internal', 'default_view', 'owner_only'), true)) {
				$errors[] = "unknown key '{$key}'";
			}
		}
		return $errors;
	}

	/** A tag and label good enough to list under, whatever else is wrong. */
	private static function usable($tag, $spec): bool {
		return is_string($tag) && preg_match(self::TAG_PATTERN, $tag)
			&& is_array($spec) && isset($spec['label']) && is_string($spec['label']) && trim($spec['label']) !== '';
	}

	private static function normalize(array $spec): array {
		return array(
			'label'        => (string)$spec['label'],
			'internal'     => !empty($spec['internal']),
			'default_view' => !empty($spec['default_view']),
			'owner_only'   => !empty($spec['owner_only']),
		);
	}
}
