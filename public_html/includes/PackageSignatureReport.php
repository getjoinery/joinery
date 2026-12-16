<?php
/**
 * PackageSignatureReport — what this site's signature check says of its own
 * code: one verdict for core, and one for each plugin and theme folder.
 *
 * It answers one question from a management node: is every Joinery package on
 * this site signed by a key the site trusts? PackageSignature judges each
 * folder exactly as an install or an upgrade would; this class decides what of
 * the answer may leave the site.
 *
 * WHAT LEAVES, and nothing else:
 *   - A verdict is a word from VERDICTS, PackageSignature's own closed list.
 *     Never its sentence, which names a file and part of a key.
 *   - A folder's NAME is sent only when the site itself knows the folder as a
 *     package: it has a row in the plugin or theme registry, or it carries its
 *     own manifest (plugin.json, theme.json), AND the name fits NAME_SHAPE.
 *     Any other folder is something a person put there by hand, and its name
 *     is theirs: it is counted by kind and verdict, never named.
 *   - On unknown_key, whether the signing key is one this site retired (yes or
 *     no). Never a key, a key id, a fingerprint, a path or a file name.
 *   - At most MAX_NAMED named rows, with a count of the rest.
 *
 * It reads and never writes. It is a report: nothing here refuses, installs,
 * removes or opens an incident.
 *
 * @version 1.0
 */
class PackageSignatureReport {

	const VERSION = 1;

	/** The most named packages one report carries. */
	const MAX_NAMED = 200;

	/** A name that may leave: what the platform names its own plugins and themes. */
	const NAME_SHAPE = '/^[a-z][a-z0-9_-]{0,62}$/';

	/** Every word a verdict may be: PackageSignature's list, written out so a new one is added here on purpose. */
	const VERDICTS = array(
		PackageSignature::SIGNED, PackageSignature::UNSIGNED, PackageSignature::UNKNOWN_KEY,
		PackageSignature::NO_KEYS, PackageSignature::TAMPERED, PackageSignature::EXTRA_FILE,
		PackageSignature::MISSING_FILE, PackageSignature::UNREADABLE, PackageSignature::UNLOGGED,
		PackageSignature::UNAUTHORIZED_KEYS, PackageSignature::WRONG_RELEASE,
	);

	/** The two kinds of package folder, and each one's own manifest file. */
	const MANIFESTS = array('plugin' => 'plugin.json', 'theme' => 'theme.json');

	/**
	 * The report.
	 *
	 * @param string|null $site_root  The site root; this site's when null
	 * @param string|null $keys_file  The key file; the site's own when null
	 * @param array|null  $registered ['plugin' => string[], 'theme' => string[]], the names in the two
	 *                                registries; read from the database when null
	 * @return array {version, core, packages: [{kind, name, verdict, retired?, style?}], more, unnamed: {kind: {verdict: n}}}
	 */
	public static function run(?string $site_root = null, ?string $keys_file = null, ?array $registered = null): array {
		$site_root = rtrim($site_root ?? PathHelper::getSiteRoot(), '/');
		$registered = $registered ?? self::registered();

		$core_verdict = null;
		$failures = PackageSignature::verifyTree($site_root, $keys_file, $style_themes, $passed_over, $core_verdict);

		// verifyTree() lists what failed; everything else it walked is signed.
		// Keyed by kind and folder so each folder below is looked up, not judged twice.
		$failed = array();
		foreach ($failures as $f) {
			if ($f['kind'] !== 'core') {
				$failed[$f['kind']][$f['name']] = $f['verdict'];
			}
		}
		$style = array_fill_keys(is_array($style_themes) ? $style_themes : array(), true);

		$named = array();
		$unnamed = array();
		foreach (PackageSignature::TREE_PACKAGE_DIRS as $kind => $rel) {
			$parent = $site_root . '/' . $rel;
			if (!is_dir($parent) || is_link($parent)) {
				continue;
			}
			$entries = @scandir($parent);
			foreach (is_array($entries) ? $entries : array() as $entry) {
				if ($entry === '.' || $entry === '..') {
					continue;
				}
				$path = $parent . '/' . $entry;
				$is_folder = is_dir($path) && !is_link($path);
				if (!$is_folder && !isset($failed[$kind][$entry])) {
					continue; // a file the walk leaves out (a .gitignore), in no package and not in question
				}
				$retired = false;
				if (isset($failed[$kind][$entry])) {
					$word = self::word($failed[$kind][$entry]->verdict);
					$retired = !empty($failed[$kind][$entry]->retired);
				} elseif (isset($style[$entry]) && $kind === 'theme') {
					$word = PackageSignature::UNSIGNED;
				} else {
					$word = PackageSignature::SIGNED;
				}
				if ($is_folder && self::mayBeNamed($kind, $entry, $path, $registered)) {
					$row = array('kind' => $kind, 'name' => $entry, 'verdict' => $word);
					if ($word === PackageSignature::UNKNOWN_KEY) {
						$row['retired'] = $retired;
					}
					if ($kind === 'theme' && isset($style[$entry])) {
						// An unsigned theme that holds nothing that runs: installed without the warning.
						$row['style'] = true;
					}
					$named[] = $row;
				} else {
					$unnamed[$kind][$word] = ($unnamed[$kind][$word] ?? 0) + 1;
				}
			}
		}

		usort($named, function ($a, $b) {
			// What is not signed first, so the cap never hides it; then by kind and name.
			$as = (int)($a['verdict'] === PackageSignature::SIGNED);
			$bs = (int)($b['verdict'] === PackageSignature::SIGNED);
			return array($as, $a['kind'], $a['name']) <=> array($bs, $b['kind'], $b['name']);
		});
		ksort($unnamed);
		foreach ($unnamed as &$by_verdict) {
			ksort($by_verdict);
		}
		unset($by_verdict);

		return array(
			'version'  => self::VERSION,
			'core'     => $core_verdict instanceof PackageVerdict ? self::word($core_verdict->verdict) : 'unknown',
			'packages' => array_slice($named, 0, self::MAX_NAMED),
			'more'     => max(0, count($named) - self::MAX_NAMED),
			'unnamed'  => (object)$unnamed,
		);
	}

	/** One line for the agent word: SIGNATURES= and the report as JSON. */
	public static function format_output(array $report): string {
		return 'SIGNATURES=' . json_encode($report, JSON_UNESCAPED_SLASHES) . "\n";
	}

	/** A verdict word from the closed list, or unknown. */
	private static function word($verdict): string {
		return in_array($verdict, self::VERDICTS, true) ? (string)$verdict : 'unknown';
	}

	/**
	 * Whether a folder's name may leave the site: the site knows it as a
	 * package (a registry row, or its own manifest file) and the name is one
	 * the platform would give a package.
	 */
	private static function mayBeNamed(string $kind, string $name, string $path, array $registered): bool {
		if (!preg_match(self::NAME_SHAPE, $name)) {
			return false;
		}
		if (in_array($name, $registered[$kind] ?? array(), true)) {
			return true;
		}
		$manifest = $path . '/' . self::MANIFESTS[$kind];
		return is_file($manifest) && !is_link($manifest);
	}

	/** The names in the plugin and theme registries. */
	private static function registered(): array {
		$out = array('plugin' => array(), 'theme' => array());
		foreach (new MultiPlugin(array()) as $plugin) {
			$out['plugin'][] = (string)$plugin->get('plg_name');
		}
		foreach (new MultiTheme(array()) as $theme) {
			$out['theme'][] = (string)$theme->get('thm_name');
		}
		return $out;
	}
}
