<?php
/**
 * PluginRelations - what a plugin's manifest says about other plugins and
 * about itself: its kind, the plugins it reaches into, and the plugin it is
 * an extension of.
 *
 *   "kind": "contract"        a contract plugin; no line is an unrestricted
 *                             plugin, which may do anything
 *   "uses": ["store"]         this plugin names that plugin's classes, tables
 *                             or files directly. It does not say the other
 *                             plugin must be installed (that is "depends"),
 *                             and two plugins may each name the other
 *   "extends": "mailbox"      this plugin is an optional part of that one:
 *                             it may name its parent's classes, and its
 *                             parent must be installed and on
 *
 * Reads manifests only: nothing here loads a plugin's code or touches the
 * database. A caller hands in the way to read another plugin's manifest, so
 * the rules are the same over a site's plugins and over fixtures.
 *
 * @version 1.0
 */
class PluginRelations {

	const KIND_CONTRACT = 'contract';
	const KIND_UNRESTRICTED = 'unrestricted';

	/** The plugin's kind. A manifest with no kind line is unrestricted. */
	public static function kind(array $manifest): string {
		return (($manifest['kind'] ?? null) === self::KIND_CONTRACT) ? self::KIND_CONTRACT : self::KIND_UNRESTRICTED;
	}

	/**
	 * The plugins this one says it reaches into. A line that is not a list
	 * of names reads as none here; errorsFor() is what refuses it.
	 *
	 * @return string[]
	 */
	public static function uses(array $manifest): array {
		$uses = $manifest['uses'] ?? null;
		if (!is_array($uses) || !array_is_list($uses)) {
			return array();
		}
		$names = array();
		foreach ($uses as $name) {
			if (self::isName($name)) {
				$names[$name] = true;
			}
		}
		return array_keys($names);
	}

	/** The plugin this one is an extension of, or null. */
	public static function parent(array $manifest): ?string {
		$parent = $manifest['extends'] ?? null;
		return self::isName($parent) ? $parent : null;
	}

	/**
	 * The plugins that must be installed and on for this one to be on:
	 * each "depends" entry as written, plus the parent of an extension.
	 *
	 * @return array plugin name => version rule ('*' where none is stated)
	 */
	public static function required(array $manifest): array {
		$required = array();
		if (isset($manifest['depends']) && is_array($manifest['depends'])) {
			foreach ($manifest['depends'] as $name => $rule) {
				$required[(string)$name] = $rule;
			}
		}
		$parent = self::parent($manifest);
		if ($parent !== null && !array_key_exists($parent, $required)) {
			$required[$parent] = '*';
		}
		return $required;
	}

	/**
	 * What is wrong with the kind, uses and extends lines of a plugin's
	 * manifest. Run when a plugin is validated, at install and at activation.
	 *
	 * @param string   $plugin      The plugin's name
	 * @param array    $manifest    Its manifest
	 * @param callable $manifest_of Reads another plugin's manifest by name:
	 *                              an array, or null where it cannot be read
	 * @return string[]
	 */
	public static function errorsFor(string $plugin, array $manifest, callable $manifest_of): array {
		$errors = array();

		// kind
		$kind_stated = array_key_exists('kind', $manifest);
		if ($kind_stated && $manifest['kind'] !== self::KIND_CONTRACT) {
			$errors[] = "kind: the only value is 'contract'; leave the line out for a plugin that is not one";
		}
		$kind = self::kind($manifest);
		if ($kind === self::KIND_CONTRACT) {
			$errors[] = "kind: contract plugins are not available yet, so a plugin that says 'contract' cannot be installed or switched on";
		}

		// uses
		if (array_key_exists('uses', $manifest)) {
			$uses = $manifest['uses'];
			if (!is_array($uses) || !array_is_list($uses)) {
				$errors[] = 'uses: must be a list of plugin names, e.g. ["store"]';
			} else {
				$seen = array();
				foreach ($uses as $name) {
					if (!self::isName($name)) {
						$errors[] = 'uses: each entry is a plugin name';
						continue;
					}
					if (isset($seen[$name])) {
						$errors[] = "uses: '$name' is listed twice";
						continue;
					}
					$seen[$name] = true;
					if ($name === $plugin) {
						$errors[] = 'uses: a plugin does not list itself';
						continue;
					}
					if ($name === self::parent($manifest)) {
						$errors[] = "uses: '$name' is the plugin this one extends, which already allows it";
						continue;
					}
					$other = $manifest_of($name);
					if (is_array($other) && self::parent($other) === $plugin) {
						$errors[] = "uses: '$name' is an extension of this plugin, and a plugin never reaches into its own extension";
					}
				}
				if ($kind === self::KIND_CONTRACT && $uses !== array()) {
					$errors[] = 'uses: a contract plugin reaches another plugin only through public contracts';
				}
			}
		}

		// extends
		if (array_key_exists('extends', $manifest)) {
			$parent = $manifest['extends'];
			if (!self::isName($parent)) {
				$errors[] = 'extends: must be one plugin name, e.g. "mailbox"';
			} elseif ($parent === $plugin) {
				$errors[] = 'extends: a plugin does not extend itself';
			} else {
				$parent_manifest = $manifest_of($parent);
				if (is_array($parent_manifest)) {
					if (self::parent($parent_manifest) !== null) {
						$errors[] = "extends: '$parent' is itself an extension, and an extension has no extensions";
					}
					if (self::kind($parent_manifest) !== $kind) {
						$errors[] = "extends: an extension is the same kind of plugin as '$parent'";
					}
				}
			}
		}

		return $errors;
	}

	private static function isName($name): bool {
		return is_string($name) && preg_match('/^[a-zA-Z0-9_-]+$/', $name) === 1;
	}
}
