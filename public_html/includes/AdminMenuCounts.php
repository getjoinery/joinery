<?php
/**
 * AdminMenuCounts — a number beside an admin menu entry: how many things wait
 * on its page (Server Manager → Incidents: how many need a person).
 *
 * A plugin declares a counter for a menu slug in its plugin.json:
 *
 *   "contracts": { "admin_menu_count": [
 *       { "slug": "support-desk", "class": "SupportThread", "method": "waitingCount" } ] }
 *
 * The method is public and static, takes no arguments and returns an int; the
 * menu asks here for each entry it draws and never learns what a count means.
 * 0 shows nothing, so a quiet menu is the normal state.
 *
 * Counters run on every admin page load, so they read STORED facts and never
 * probe. A counter that throws is logged and shows nothing: a menu never
 * fails to draw because a count could not be had.
 *
 * Core's own counters are fixed (coreCounters()) and hold their slugs.
 * register() is for a test's stand-in, which holds its slug over a declared
 * counter.
 *
 * @version 1.3 - plugin counters are declared in plugin.json (contract admin_menu_count); no bootstrap is loaded
 * @version 1.2 - core counters: the tracking inbox
 * @version 1.1 - core counters: open content reports
 * @version 1.0
 */
class AdminMenuCounts {
	/** @var array<string, callable> counters registered in code, by menu slug */
	private static $counters = array();

	/** Core counters, by menu slug. Each is a callable returning an int. */
	private static function coreCounters(): array {
		return array(
			// Content members reported, waiting for an admin to look.
			'content-reports' => array('ContentReport', 'open_count'),
			// Everything that waits for a person, across the sources that
			// have things to follow.
			'tracking-inbox'  => array('Tracking', 'menu_count'),
		);
	}

	/** Register the counter for a menu slug in code. Registering again replaces it. */
	public static function register(string $slug, callable $counter): void {
		self::$counters[$slug] = $counter;
	}

	/**
	 * The count for every slug that has a counter: slug => int, zeros left
	 * out. Core's counters, then those registered in code, then the declared
	 * ones in active-plugin order; the first to hold a slug keeps it.
	 */
	public static function all(): array {
		$counters = self::coreCounters() + self::$counters;
		try {
			foreach (PluginContracts::entries('admin_menu_count') as $entry) {
				if (isset($counters[$entry['slug']])) {
					continue;
				}
				$counter = PluginContracts::callableOf($entry);
				if ($counter !== null) {
					$counters[$entry['slug']] = $counter;
				}
			}
		} catch (\Throwable $e) {
			// Every admin page draws the menu: it draws without plugin counts.
			error_log('[AdminMenuCounts] declared counters could not be read: ' . $e->getMessage());
		}
		$out = array();
		foreach ($counters as $slug => $counter) {
			try {
				$n = (int)call_user_func($counter);
			} catch (\Throwable $e) {
				error_log('[AdminMenuCounts] count for "' . $slug . '" failed: ' . $e->getMessage());
				continue;
			}
			if ($n > 0) {
				$out[$slug] = $n;
			}
		}
		return $out;
	}

	/** Forget every registration made in code (tests only). */
	public static function resetForTests(): void {
		self::$counters = array();
	}
}
?>
