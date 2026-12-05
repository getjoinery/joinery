<?php
/**
 * ApprovedDependencies - which plugin may ask root to install which apt
 * package or PHP extension (host_apps.json at the public_html root).
 *
 * A manifest's requires.packages and requires.extensions are installed as
 * root at every root moment (utils/list_dependencies.php). A name is
 * installed for a plugin only when host_apps.json lists it with that plugin
 * in its `for`; anything else is dropped by the resolver and refused at
 * activation, with the reason. So a plugin directory root reads but never
 * vetted (an upload installed unsigned, a deactivated plugin, the kept copy
 * of a replaced one) can at worst ask for something already approved.
 *
 * Fails closed: when host_apps.json is missing or unreadable, nothing a
 * plugin declares is approved.
 *
 * No dependencies and no settings: the resolver runs where there is no site
 * (the Docker image build), and requires this file by path, as it does
 * RefusedDependencies.
 *
 * @version 1.0 (specs/no_plugin_root.md WP1, B1)
 */
class ApprovedDependencies {
	/** @var array|null|false decoded host_apps.json; false when unreadable */
	private static $catalog = null;
	/** @var string|null a catalog file other than host_apps.json (tests) */
	private static $override = null;

	/** The catalog's path. */
	public static function path(): string {
		return dirname(__DIR__) . '/host_apps.json';
	}

	/** Use another catalog file (tests). */
	public static function useFile(?string $path): void {
		self::$catalog = null;
		self::$override = $path;
	}

	private static function catalog() {
		if (self::$catalog === null) {
			$file = self::$override ?? self::path();
			$data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
			self::$catalog = is_array($data) ? $data : false;
		}
		return self::$catalog;
	}

	/** Why $plugin may not ask for apt package $name, or null when it may. */
	public static function package(string $plugin, $name): ?string {
		return self::check('packages', 'system package', $plugin, $name);
	}

	/** Why $plugin may not ask for PHP extension $name, or null when it may. */
	public static function extension(string $plugin, $name): ?string {
		return self::check('extensions', 'PHP extension', $plugin, $name);
	}

	private static function check(string $kind, string $what, string $plugin, $name): ?string {
		$catalog = self::catalog();
		if ($catalog === false) {
			return 'the approved list (host_apps.json) is missing or unreadable, so no plugin may ask for one';
		}
		$name = strtolower(trim((string)$name));
		$entry = $catalog[$kind][$name] ?? null;
		if (!is_array($entry)) {
			return "{$what} '{$name}' is not on the approved list (host_apps.json)";
		}
		if (!in_array($plugin, (array)($entry['for'] ?? array()), true)) {
			return "{$what} '{$name}' is approved only for " . implode(', ', (array)($entry['for'] ?? array()))
				. ", not for {$plugin} (host_apps.json)";
		}
		return null;
	}
}
