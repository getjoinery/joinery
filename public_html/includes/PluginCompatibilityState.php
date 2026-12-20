<?php
/**
 * What the compatibility check knows about one plugin, kept on its row in
 * plg_compatibility (JSON), and the reading of this site's plugin folders
 * behind it. PluginManager decides and switches; this class reads and stores.
 * See docs/plugin_developer_guide.md, "Reaching core and other plugins".
 *
 * The stored keys:
 *   items         what the plugin names that a plugin it is built on lacks
 *   off_by_check  true while the check's own switch-off stands; any switch a
 *                 person makes clears it, so only a plugin nobody has touched
 *                 since comes back on by itself
 *   left_on       true while the plugin runs over a target it no longer fits
 *                 because it could not be switched off (the active theme
 *                 needs it, or needs one that requires it)
 *   because_of    the plugin whose switch-off took this one down with it
 *   overridden    items a superadmin switched it on over: these never switch
 *                 it off and never refuse a switch-on
 *   from_release  set by an upgrade's switch-off: the release that was
 *   before_run    running, and this column as it was, so an upgrade that
 *                 does not land can put both back
 *   time          when the check last wrote the row (UTC)
 *   note          one line for the admin, with note_kind 'back' (it came back
 *                 on) or 'failed' (it could not)
 *
 * @version 1.0
 */
class PluginCompatibilityState {

	/** @var array<string,array> plugin name => surface, for this request */
	private static $surfaces = array();
	/** @var array|null core's two surfaces */
	private static $core = null;

	/** The stored state of a plugin's row, as an array (empty when it fits). */
	public static function read($row): array {
		if (!$row) {
			return array();
		}
		$state = json_decode((string)$row->get('plg_compatibility'), true);
		return is_array($state) ? $state : array();
	}

	/**
	 * The column value for a state: empty keys are left out, and a state with
	 * nothing in it is NULL.
	 */
	public static function encode(array $state): ?string {
		foreach ($state as $key => $value) {
			if ($value === null || $value === false || $value === '' || $value === array()) {
				unset($state[$key]);
			}
		}
		if (isset($state['time']) && count($state) === 1) {
			unset($state['time']);
		}
		if (isset($state['note_kind']) && !isset($state['note'])) {
			unset($state['note_kind']);
		}
		return $state ? json_encode($state, JSON_UNESCAPED_SLASHES) : null;
	}

	/** Store a state on a plugin's row and save the row. */
	public static function write($row, array $state): void {
		$row->set('plg_compatibility', self::encode($state));
		$row->save();
	}

	/** $state without the marks of the check's own switch-off. */
	public static function withoutCheckMarks(array $state): array {
		unset($state['off_by_check'], $state['left_on'], $state['because_of'], $state['from_release'], $state['before_run']);
		return $state;
	}

	/** The items of $state that are not overridden. */
	public static function openItems(array $state): array {
		return PluginCompatibility::withoutOverridden((array)($state['items'] ?? array()), (array)($state['overridden'] ?? array()));
	}

	/** $a and $b as one list, one entry per distinct item. */
	public static function mergeItems(array $a, array $b): array {
		$out = array();
		foreach (array_merge($a, $b) as $item) {
			if (!is_array($item)) {
				continue;
			}
			foreach ($out as $have) {
				if (PluginCompatibility::sameItem($have, $item)) {
					continue 2;
				}
			}
			$out[] = $item;
		}
		return $out;
	}

	/** The release this site is running, from its VERSION file. */
	public static function runningRelease(): string {
		return trim((string)@file_get_contents(PathHelper::getAbsolutePath('VERSION')));
	}

	/** The plugins a manifest says this one is built on: its uses list and its parent. */
	public static function targetsOf(?array $manifest): array {
		if (!is_array($manifest)) {
			return array();
		}
		$targets = PluginRelations::uses($manifest);
		$parent = PluginRelations::parent($manifest);
		if ($parent !== null) {
			$targets[] = $parent;
		}
		return array_values(array_unique($targets));
	}

	/** Whether a plugin is installed here: its folder is present and its row is not an uninstalled one. */
	public static function isInstalled(string $name): bool {
		if (!is_dir(PathHelper::getAbsolutePath('plugins/' . $name))) {
			return false;
		}
		$row = Plugin::get_by_plugin_name($name);
		return $row && !$row->is_uninstalled();
	}

	/** The surface of one of this site's plugin folders. */
	public static function surfaceOf(string $name): array {
		if (!isset(self::$surfaces[$name])) {
			self::$surfaces[$name] = PluginCompatibility::surface(PathHelper::getAbsolutePath('plugins/' . $name));
		}
		return self::$surfaces[$name];
	}

	/** Core's surfaces: used to follow a plugin class's parents into core. */
	public static function core(): array {
		if (self::$core === null) {
			self::$core = array(
				PluginCompatibility::surface(PathHelper::getAbsolutePath('includes')),
				PluginCompatibility::surface(PathHelper::getAbsolutePath('data')),
			);
		}
		return self::$core;
	}

	/**
	 * What a plugin's classes may have for parents outside it: core, and the
	 * plugins that plugin is itself built on or requires (an extension's
	 * classes extend its parent's).
	 */
	public static function othersFor(string $target): array {
		$others = self::core();
		$manifest = json_decode((string)@file_get_contents(PathHelper::getAbsolutePath('plugins/' . $target . '/plugin.json')), true);
		if (is_array($manifest)) {
			$names = array_unique(array_merge(self::targetsOf($manifest), array_keys(PluginRelations::required($manifest))));
			foreach ($names as $name) {
				if ($name !== $target && is_dir(PathHelper::getAbsolutePath('plugins/' . $name))) {
					$others[] = self::surfaceOf((string)$name);
				}
			}
		}
		return $others;
	}

	/** Forget one plugin's surface: its files were replaced. */
	public static function forget(string $name): void {
		unset(self::$surfaces[$name]);
	}

	/** Forget what was read: files changed (an install, a sync). */
	public static function reset(): void {
		self::$surfaces = array();
		self::$core = null;
	}

	/**
	 * Every item that holds for a plugin against the files as they are now:
	 * what the reading without a before finds against each installed plugin
	 * it is built on, and those of its stored items that still hold. An item
	 * about a plugin that is not installed is dropped. Overridden items are
	 * included: the caller takes them out where they must not count.
	 *
	 * @param string     $name     the plugin
	 * @param array|null $manifest its plugin.json
	 * @param array      $stored   the items on its row
	 */
	public static function itemsFor(string $name, ?array $manifest, array $stored): array {
		$targets = array();
		foreach (self::targetsOf($manifest) as $target) {
			if ($target !== $name && self::isInstalled($target)) {
				$targets[$target] = true;
			}
		}
		$stored_by_target = array();
		foreach ($stored as $item) {
			if (is_array($item) && isset($item['target']) && self::isInstalled((string)$item['target'])) {
				$stored_by_target[(string)$item['target']][] = $item;
			}
		}
		if (!$targets && !$stored_by_target) {
			return array();
		}
		$uses = PluginCompatibility::uses(PathHelper::getAbsolutePath('plugins/' . $name));
		$items = array();
		foreach (array_keys($targets) as $target) {
			$items = self::mergeItems($items, PluginCompatibility::conflicts($uses, null, self::surfaceOf($target), self::othersFor($target)));
		}
		foreach ($stored_by_target as $target => $list) {
			$items = self::mergeItems($items, PluginCompatibility::stillLost($list, $uses, self::surfaceOf((string)$target), self::othersFor((string)$target)));
		}
		return $items;
	}
}
