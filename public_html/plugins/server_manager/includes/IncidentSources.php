<?php
/**
 * IncidentSources — the registry of the conditions this management node
 * watches for (incident_triage.md, Types).
 *
 * A source is a class in includes/incident_sources/ that implements
 * IncidentSource and is not abstract: being there is all it needs (contract
 * server_manager.incident_source, found by folder). The reconciler, the pages
 * and the notifications never learn what any one source means.
 *
 * register() names one in code (a test's stand-in; it holds its name over a
 * source found in the folder).
 *
 * @version 1.1 - sources are found by folder; no bootstrap is loaded
 * @version 1.0
 */
class IncidentSources {

	const NAME_PATTERN = '/^plane:[a-z][a-z0-9_]{2,40}$/';

	/** @var array<string, IncidentSource> registered in code, by source name */
	private static $sources = array();

	/** Register a source in code. Registering the same name again replaces it. */
	public static function register(IncidentSource $source): void {
		$name = $source->name();
		if (!preg_match(self::NAME_PATTERN, $name)) {
			throw new InvalidArgumentException('An incident source is named plane:<name>, got ' . $name);
		}
		self::$sources[$name] = $source;
	}

	/**
	 * Every source, by name: those registered in code, then those found in
	 * the folder. A source whose name is not plane:<name>, or that another
	 * already holds, is logged and left out.
	 */
	public static function all(): array {
		$sources = self::$sources;
		try {
			$found_all = PluginContracts::instances('server_manager.incident_source');
		} catch (\Throwable $e) {
			error_log('[IncidentSources] the sources in the folder could not be read: ' . $e->getMessage());
			return $sources;
		}
		foreach ($found_all as $found) {
			// Each on its own: one source that cannot name itself does not
			// take the ones after it with it.
			try {
				$name = (string)$found['object']->name();
			} catch (\Throwable $e) {
				error_log('[IncidentSources] ' . get_class($found['object']) . ' is left out: name() threw ' . $e->getMessage());
				continue;
			}
			if (isset(self::$sources[$name])) {
				continue;
			}
			if (!preg_match(self::NAME_PATTERN, $name) || isset($sources[$name])) {
				error_log('[IncidentSources] ' . get_class($found['object']) . " is left out: its name '{$name}' is "
					. (isset($sources[$name]) ? 'held by ' . get_class($sources[$name]) : 'not plane:<name>'));
				continue;
			}
			$sources[$name] = $found['object'];
		}
		return $sources;
	}

	/** One source by name, or null. */
	public static function get(string $name): ?IncidentSource {
		return self::all()[$name] ?? null;
	}

	/** Forget every registration (tests only). */
	public static function resetForTests(): void {
		self::$sources = array();
	}
}
?>
