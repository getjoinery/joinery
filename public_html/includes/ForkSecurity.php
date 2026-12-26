<?php
/**
 * ForkSecurity — which local forks on this site lack a security fix their
 * original has, as the site records it once an hour and shows it
 * (fork_security_notice.md).
 *
 * A local fork takes no updates, so it does not get a fix the original gets.
 * ForkRecord::lacksFromSource() answers for one fork; this is the site's
 * whole answer: the forks, which of them are in use, what each lacks, the
 * record of that for the management node, and what of the record still
 * stands when a page shows it.
 *
 * The record is one section of the hourly report
 * (PluginProvisioning::recordFleetReport()):
 *
 *   "fork_security": {
 *     "lacking": [ { "type": "plugin", "name": "store", "version": "1.4.1",
 *                    "fixes": [ { "version": "1.4.2", "line": "...", "since": "2026-12-27 09:00:04" } ],
 *                    "more": 0 } ],
 *     "more": 0 }
 *
 * `more` counts what was left out for room, at each level. A section with an
 * empty `lacking` says "none"; a report without the section did not say.
 *
 * @version 1.0
 */
class ForkSecurity {

	/** The most forks one section names, and the most fixes for one fork. */
	const FORKS_MAX = 20;
	const FIXES_MAX = 5;
	/** The most a section may be, as JSON. The whole report rides every status report. */
	const SECTION_BYTES_MAX = 16384;
	/** The most a `more` may say. */
	const MORE_MAX = 1000;
	/** A package's folder name, as a record may carry it. */
	const NAME = '/^[A-Za-z0-9_-]{1,128}$/D';
	/** A recorded time: UTC 'Y-m-d H:i:s'. */
	const TIME = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D';

	/** What ends a lacking fix, in words for the person who can end it. */
	const WAY_OUT = 'Make the fix in this copy and list its version under security_fixes in its manifest. '
		. 'If this copy does not need the fix, list its version all the same. '
		. 'Or turn Updates from Joinery on to take the original again.';

	/** @var callable|null tests: stands in for forks() */
	private static $forks_stub = null;

	/** Answer forks() from $stub (tests); null puts the real answer back. */
	public static function forks_for_tests(?callable $stub): void {
		self::$forks_stub = $stub;
	}

	/**
	 * Every local fork on this site: type, name, dir, version, in_use. A
	 * plugin whose row has updates off, whose folder exists and which is not
	 * sandboxed; a theme whose row has updates off and whose folder exists
	 * (the rule of the Plugins and Themes pages, so each has a row that
	 * shows it).
	 *
	 * In use: a plugin that is switched on; a theme that is the active one,
	 * a system one, or the look in use. The site serves nothing of the rest.
	 */
	public static function forks(): array {
		if (self::$forks_stub !== null) {
			return (array)call_user_func(self::$forks_stub);
		}
		return self::forks_of(new MultiPlugin(array('plg_receives_upgrades' => false)), new MultiTheme(array('thm_receives_upgrades' => false)));
	}

	/**
	 * forks(), for these plugin and theme rows. The rule itself, apart from
	 * the two queries. $look is the style theme in use; null asks the site.
	 */
	public static function forks_of(iterable $plugins, iterable $themes, ?string $look = null): array {
		$out = array();
		foreach ($plugins as $plugin) {
			$name = (string)$plugin->get('plg_name');
			if ($name === '' || $plugin->receives_upgrades() || !$plugin->plugin_directory_exists() || SandboxPlugins::isSandboxed($name)) {
				continue;
			}
			$out[] = array('type' => 'plugin', 'name' => $name, 'dir' => PathHelper::getAbsolutePath('plugins/' . $name),
				'version' => (string)$plugin->get_version(), 'in_use' => (bool)$plugin->is_active());
		}
		foreach ($themes as $theme) {
			$name = (string)$theme->get('thm_name');
			$dir = PathHelper::getIncludePath('theme/' . $name);
			if ($name === '' || $theme->receives_upgrades() || !is_dir($dir)) {
				continue;
			}
			if ($look === null) {
				$look = (string)ThemeManager::getInstance()->activeLook();
			}
			$out[] = array('type' => 'theme', 'name' => $name, 'dir' => $dir, 'version' => (string)$theme->get('thm_version'),
				'in_use' => self::yes($theme->get('thm_is_active')) || self::yes($theme->get('thm_is_system')) || ($look !== '' && $name === $look));
		}
		return $out;
	}

	/**
	 * The versions a fork's own manifest lists as fixed, or null when the
	 * manifest cannot be read.
	 *
	 * @return string[]|null
	 */
	public static function own_fixes(string $dir, string $type): ?array {
		$manifest = json_decode((string)@file_get_contents(rtrim($dir, '/') . '/' . ($type === 'theme' ? 'theme.json' : 'plugin.json')), true);
		if (!is_array($manifest)) {
			return null;
		}
		return array_map('strval', array_keys(ComponentBase::security_fixes_of($manifest)));
	}

	/**
	 * What each fork in use lacks, asked now: type, name, version, known,
	 * fixes (version => line; empty when none or not known) and own (the
	 * versions its manifest lists, or null). A fork that is not in use is
	 * not asked about. This is what makes a site with a fork ask its source
	 * when the copy it remembers is over a day old.
	 */
	public static function survey(): array {
		$out = array();
		foreach (self::forks() as $fork) {
			if (empty($fork['in_use'])) {
				continue;
			}
			$lacks = ForkRecord::lacksFromSource((string)$fork['dir'], (string)$fork['type'], (string)$fork['name']);
			$known = !empty($lacks['known']);
			$out[] = array('type' => (string)$fork['type'], 'name' => (string)$fork['name'], 'version' => (string)$fork['version'],
				'known' => $known, 'fixes' => $known ? (array)($lacks['missing'] ?? array()) : array(),
				'own' => self::own_fixes((string)$fork['dir'], (string)$fork['type']));
		}
		return $out;
	}

	/**
	 * The section to record, from a survey() and the section recorded last.
	 * Pure.
	 *
	 * A fork whose answer is known is listed with what the answer names. One
	 * whose answer is not known keeps the fixes the last section listed for
	 * it, each until its own manifest lists that version, and the count of
	 * those it did not name: a source that is down, or a remembered list that
	 * is gone, takes no warning away. `since`
	 * is when this site first recorded the fix, carried from the last
	 * section.
	 *
	 * Bounds: FORKS_MAX forks in name order; for each its FIXES_MAX newest
	 * fixes by version, so a new fix is always one of those named; the
	 * section at most SECTION_BYTES_MAX as JSON. `more` counts the rest.
	 *
	 * @param array      $survey   survey()'s answer
	 * @param array|null $previous the section recorded last, as recorded
	 * @param string     $now      UTC 'Y-m-d H:i:s'
	 */
	public static function section(array $survey, ?array $previous, string $now): array {
		$before = array();
		$before_more = array();
		$read = self::normalize($previous);
		foreach ($read === null ? array() : $read['lacking'] as $entry) {
			$before_more[$entry['type'] . '/' . $entry['name']] = (int)$entry['more'];
			foreach ($entry['fixes'] as $fix) {
				$before[$entry['type'] . '/' . $entry['name']][$fix['version']] = $fix;
			}
		}
		usort($survey, function ($a, $b) {
			return array((string)($a['name'] ?? ''), (string)($a['type'] ?? '')) <=> array((string)($b['name'] ?? ''), (string)($b['type'] ?? ''));
		});
		$all = array();
		foreach ($survey as $fork) {
			$type = (string)($fork['type'] ?? '');
			$name = (string)($fork['name'] ?? '');
			if (($type !== 'plugin' && $type !== 'theme') || !preg_match(self::NAME, $name) || isset($all[$type . '/' . $name])) {
				continue;
			}
			$held = $before[$type . '/' . $name] ?? array();
			$fixes = array();
			// What the last section counted and did not name. It is kept
			// with the named ones while the answer is not known: nobody can
			// say which they were, so the copy listing the named ones does
			// not make the record say "none".
			$unnamed = 0;
			if (!empty($fork['known'])) {
				foreach ((array)($fork['fixes'] ?? array()) as $version => $line) {
					$fixes[(string)$version] = (string)$line;
				}
			} else {
				$unnamed = $before_more[$type . '/' . $name] ?? 0;
				$own = $fork['own'] ?? null;
				foreach ($held as $version => $fix) {
					if (!is_array($own) || !in_array((string)$version, $own, true)) {
						$fixes[(string)$version] = (string)$fix['line'];
					}
				}
			}
			foreach (array_keys($fixes) as $version) {
				if (!preg_match(ComponentBase::SECURITY_FIX_VERSION, (string)$version)) {
					unset($fixes[$version]);
				}
			}
			if ($fixes === array() && $unnamed === 0) {
				continue;
			}
			uksort($fixes, 'version_compare');
			$entry = array('type' => $type, 'name' => $name, 'version' => self::text($fork['version'] ?? '', 20),
				'fixes' => array(), 'more' => min(self::MORE_MAX, max(0, count($fixes) - self::FIXES_MAX) + $unnamed));
			foreach (array_slice($fixes, -self::FIXES_MAX, null, true) as $version => $line) {
				$was = (string)($held[$version]['since'] ?? '');
				$entry['fixes'][] = array('version' => (string)$version, 'line' => self::text($line, ComponentBase::SECURITY_FIX_LINE_MAX),
					'since' => preg_match(self::TIME, $was) ? $was : $now);
			}
			$all[$type . '/' . $name] = $entry;
		}
		$all = array_values($all);
		$out = array('lacking' => array(), 'more' => 0);
		foreach ($all as $entry) {
			if (count($out['lacking']) >= self::FORKS_MAX) {
				break;
			}
			$try = $out;
			$try['lacking'][] = $entry;
			$try['more'] = min(self::MORE_MAX, count($all) - count($try['lacking']));
			if (strlen((string)json_encode($try)) > self::SECTION_BYTES_MAX) {
				break;
			}
			$out = $try;
		}
		$out['more'] = min(self::MORE_MAX, count($all) - count($out['lacking']));
		return $out;
	}

	/**
	 * The section for this hour's report: section() of a survey taken now.
	 * When working it out throws, the error is logged and the last section
	 * is given again as it was; with none, null (the report then carries no
	 * section, which says "not said").
	 */
	public static function for_report(?array $previous, string $now): ?array {
		try {
			return self::section(self::survey(), $previous, $now);
		} catch (Throwable $e) {
			error_log('[ForkSecurity] what the local forks lack could not be worked out: ' . $e->getMessage());
			return $previous;
		}
	}

	/**
	 * A recorded section held to its shape and bounds: lacking (each type,
	 * name, version, fixes, more), more, and unreadable (how many entries
	 * did not fit and were left out). Null for what is not a section. A
	 * management node reads another site's words through this, so nothing in
	 * it is taken as given.
	 */
	public static function normalize($raw): ?array {
		if (!is_array($raw) || !isset($raw['lacking']) || !is_array($raw['lacking'])) {
			return null;
		}
		$out = array('lacking' => array(), 'more' => self::whole($raw['more'] ?? 0), 'unreadable' => 0);
		$seen = array();
		foreach ($raw['lacking'] as $entry) {
			$type = is_array($entry) ? ($entry['type'] ?? null) : null;
			$name = is_array($entry) ? ($entry['name'] ?? null) : null;
			if (($type !== 'plugin' && $type !== 'theme') || !is_string($name) || !preg_match(self::NAME, $name) || isset($seen[$type . '/' . $name])) {
				$out['unreadable'] = min(self::MORE_MAX, $out['unreadable'] + 1);
				continue;
			}
			if (count($out['lacking']) >= self::FORKS_MAX) {
				$out['more'] = min(self::MORE_MAX, $out['more'] + 1);
				continue;
			}
			$fork = array('type' => $type, 'name' => $name, 'version' => self::text($entry['version'] ?? '', 20),
				'fixes' => array(), 'more' => self::whole($entry['more'] ?? 0));
			$versions = array();
			foreach (is_array($entry['fixes'] ?? null) ? $entry['fixes'] : array() as $fix) {
				$version = is_array($fix) ? ($fix['version'] ?? null) : null;
				if (!is_string($version) || !preg_match(ComponentBase::SECURITY_FIX_VERSION, $version) || isset($versions[$version])) {
					$out['unreadable'] = min(self::MORE_MAX, $out['unreadable'] + 1);
					continue;
				}
				if (count($fork['fixes']) >= self::FIXES_MAX) {
					$fork['more'] = min(self::MORE_MAX, $fork['more'] + 1);
					continue;
				}
				$versions[$version] = true;
				$since = $fix['since'] ?? '';
				$fork['fixes'][] = array('version' => $version, 'line' => self::text($fix['line'] ?? '', ComponentBase::SECURITY_FIX_LINE_MAX),
					'since' => is_string($since) && preg_match(self::TIME, $since) ? $since : '');
			}
			if ($fork['fixes'] === array() && $fork['more'] === 0) {
				continue;
			}
			$seen[$type . '/' . $name] = true;
			$out['lacking'][] = $fork;
		}
		return $out;
	}

	/** The section this site recorded last, normalize()d, or null when it recorded none. */
	public static function recorded(): ?array {
		$report = PluginProvisioning::recordedFleetReport();
		return is_array($report) && array_key_exists('fork_security', $report) ? self::normalize($report['fork_security']) : null;
	}

	/**
	 * What of a normalize()d section still stands now: a recorded fix stays
	 * while its package is still a fork in use and its own manifest does not
	 * list the version. The record is up to an hour old; a person who just
	 * made the fix, switched the plugin off or turned updates back on is not
	 * shown it again. Reads the fork rows and the forks' manifests, and asks
	 * nothing of the source. A section that names nothing reads nothing.
	 */
	public static function standing(array $section): array {
		$out = array('lacking' => array(), 'more' => (int)($section['more'] ?? 0));
		if (empty($section['lacking'])) {
			return $out;
		}
		$forks = array();
		foreach (self::forks() as $fork) {
			$forks[$fork['type'] . '/' . $fork['name']] = $fork;
		}
		foreach ($section['lacking'] as $entry) {
			$fork = $forks[$entry['type'] . '/' . $entry['name']] ?? null;
			if ($fork === null || empty($fork['in_use'])) {
				continue;
			}
			$own = self::own_fixes((string)$fork['dir'], (string)$fork['type']);
			$fixes = array();
			foreach ($entry['fixes'] as $fix) {
				if ($own === null || !in_array($fix['version'], $own, true)) {
					$fixes[] = $fix;
				}
			}
			if ($fixes === array() && (int)$entry['more'] === 0) {
				continue;
			}
			$out['lacking'][] = array('type' => $entry['type'], 'name' => $entry['name'],
				'version' => (string)$fork['version'] !== '' ? (string)$fork['version'] : $entry['version'],
				'fixes' => $fixes, 'more' => (int)$entry['more']);
		}
		return $out;
	}

	/** The name of one fix of one fork: "plugin/store/1.4.2". A ticket's ref, and an incident's part. */
	public static function ref(string $type, string $name, string $version): string {
		return $type . '/' . $name . '/' . $version;
	}

	/** A stored yes: a boolean column reads as true or as 't', by the driver. */
	private static function yes($value): bool {
		return $value === true || $value === 't' || $value === 1 || $value === '1';
	}

	/** A whole number from 0 to MORE_MAX, from whatever a record carries. */
	private static function whole($value): int {
		if (is_int($value) || (is_string($value) && ctype_digit($value))) {
			return max(0, min(self::MORE_MAX, (int)$value));
		}
		return 0;
	}

	/** One line of plain text of at most $max characters: no control characters. */
	private static function text($value, int $max): string {
		if (!is_scalar($value)) {
			return '';
		}
		$text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub((string)$value, 'UTF-8'));
		return mb_substr(trim((string)$text), 0, $max);
	}
}
