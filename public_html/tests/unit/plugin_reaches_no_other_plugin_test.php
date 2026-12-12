<?php
/** @joinery-test
 * name: plugin_reaches_no_other_plugin
 * tier: safe
 * env: any
 * needs: []
 * timeout: 120
 * covers: [public_html/plugins/**.php, public_html/plugins/**plugin.json, public_html/tests/unit/plugin_reaches_no_other_plugin.json]
 */
/**
 * A plugin never names another plugin's classes, reads its tables, or
 * includes its files (docs/plugin_developer_guide.md, Public Contracts).
 *
 * The places that do so today are counted per pair of plugins in
 * plugin_reaches_no_other_plugin.json, beside this file. This test fails when
 * a pair's count rises or a new pair appears, and names the files. A count
 * that has fallen is reported, never failed: lower the number in the list
 * in the same change.
 *
 * Counted, in a plugin's own code (its tests/ folder is not read):
 *   - another plugin's class, interface or trait named in code
 *   - one named to class_exists(), interface_exists(), method_exists(),
 *     is_a(), is_subclass_of() or is_callable()
 *   - another plugin's table named in a string
 *   - a path under another plugin's folder in a string
 * Not counted: a class a plugin's own contract names as the one to implement
 * or extend (its `ownContracts`), which is the contract being used.
 *
 * Run: php tests/run.php --filter=plugin_reaches_no_other_plugin
 * Running this file directly: --verbose=PLUGIN prints every place of the
 * reaching plugin; --counts prints the counts as they stand, in the list's form.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = PathHelper::getIncludePath('plugins');
// A plugin is a folder with a plugin.json. A sandboxed plugin (manifest.json)
// runs in the jail and reaches the site only through asks core carries, and a
// sandbox suite may leave its fixture folder here while this test runs.
$plugins = array_values(array_filter(
	array_map('basename', (array)glob($root . '/*', GLOB_ONLYDIR)),
	function ($name) use ($root) { return is_file("$root/$name/plugin.json"); }
));

$php_files = function (string $dir): array {
	$out = array();
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $file) {
		$path = $file->getPathname();
		if (substr($path, -4) === '.php' && strpos($path, '/vendor/') === false
				&& strpos($path, '/node_modules/') === false && strpos($path, '/tests/') === false) {
			$out[] = $path;
		}
	}
	sort($out);
	return $out;
};
$skip_space = function (array $t, int $i, int $step): int {
	while (isset($t[$i]) && is_array($t[$i]) && $t[$i][0] === T_WHITESPACE) {
		$i += $step;
	}
	return $i;
};

// What each plugin owns: its classes, its tables, and the classes its own
// contracts name as the thing to implement.
$class_owner = array();
$table_owner = array();
$contract_class = array();
$tokens = array();
foreach ($plugins as $plugin) {
	$manifest = json_decode((string)@file_get_contents("$root/$plugin/plugin.json"), true);
	foreach ((array)(is_array($manifest) ? ($manifest['ownContracts'] ?? array()) : array()) as $contract) {
		foreach ((array)($contract['fields'] ?? array()) as $field) {
			foreach (array('implements', 'extends') as $word) {
				if (is_array($field) && is_string($field[$word] ?? null)) {
					$contract_class[$field[$word]] = true;
				}
			}
		}
	}
	foreach ($php_files("$root/$plugin") as $file) {
		$t = @token_get_all((string)file_get_contents($file));
		$tokens[$plugin][$file] = $t;
		foreach ($t as $i => $tok) {
			if (!is_array($tok)) {
				continue;
			}
			if (in_array($tok[0], array(T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM), true)) {
				if (is_array($t[$i - 1] ?? null) && $t[$i - 1][0] === T_DOUBLE_COLON) {
					continue;
				}
				$j = $skip_space($t, $i + 1, 1);
				if (is_array($t[$j] ?? null) && $t[$j][0] === T_STRING) {
					$class_owner[$t[$j][1]][$plugin] = true;
				}
			} elseif ($tok[0] === T_VARIABLE && $tok[1] === '$tablename' && strpos($file, '/data/') !== false) {
				for ($j = $i + 1; $j < $i + 6 && isset($t[$j]); $j++) {
					if (is_array($t[$j]) && $t[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
						$name = trim($t[$j][1], "'\"");
						if (preg_match('/^[a-z0-9]{2,5}_[a-z0-9_]+$/', $name)) {
							$table_owner[$name] = $plugin;
						}
						break;
					}
				}
			}
		}
	}
}
foreach ($class_owner as $class => $owners) {
	// A name two plugins both declare says nothing about who is reaching whom.
	if (count($owners) > 1 || isset($contract_class[$class])) {
		unset($class_owner[$class]);
	} else {
		$class_owner[$class] = key($owners);
	}
}
check(count($class_owner) > 500 && count($table_owner) > 100,
	'the plugins\' classes and tables were read', count($class_owner) . ' classes, ' . count($table_owner) . ' tables');

$table_pattern = '/\b(' . implode('|', array_map('preg_quote', array_keys($table_owner))) . ')\b/';
$asking = array('class_exists', 'interface_exists', 'method_exists', 'is_a', 'is_subclass_of', 'is_callable');
$found = array();   // "plugin -> owner" => list of "file:line what"
foreach ($tokens as $plugin => $files) {
	foreach ($files as $file => $t) {
		$short = substr($file, strlen($root) + 1);
		foreach ($t as $i => $tok) {
			if (!is_array($tok)) {
				continue;
			}
			if (in_array($tok[0], array(T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED), true)) {
				$name = ltrim($tok[1], '\\');
				$owner = $class_owner[$name] ?? $plugin;
				$before = $t[$i - 1] ?? null;
				if ($owner !== $plugin && !(is_array($before)
						&& in_array($before[0], array(T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST), true))) {
					$found["$plugin -> $owner"][] = "$short:{$tok[2]} class $name";
				}
				continue;
			}
			if ($tok[0] !== T_CONSTANT_ENCAPSED_STRING && $tok[0] !== T_ENCAPSED_AND_WHITESPACE) {
				continue;
			}
			$bare = trim($tok[1], "'\"");
			if (isset($class_owner[$bare]) && $class_owner[$bare] !== $plugin) {
				$k = $skip_space($t, $i - 1, -1);
				if (($t[$k] ?? null) === '(') {
					$k = $skip_space($t, $k - 1, -1);
					if (is_array($t[$k] ?? null) && in_array(strtolower(ltrim($t[$k][1], '\\')), $asking, true)) {
						$found["$plugin -> {$class_owner[$bare]}"][] = "$short:{$tok[2]} asks about class $bare";
					}
				}
			}
			if (preg_match_all($table_pattern, $tok[1], $m)) {
				foreach (array_unique($m[1]) as $table) {
					if ($table_owner[$table] !== $plugin) {
						$found["$plugin -> {$table_owner[$table]}"][] = "$short:{$tok[2]} table $table";
					}
				}
			}
			if (preg_match_all('#plugins/([a-z0-9_]+)/#', $tok[1], $m)) {
				foreach (array_unique($m[1]) as $other) {
					if ($other !== $plugin && in_array($other, $plugins, true)) {
						$found["$plugin -> $other"][] = "$short:{$tok[2]} path plugins/$other/";
					}
				}
			}
		}
	}
}
ksort($found);

$verbose = '';
foreach ($argv ?? array() as $arg) {
	if (strpos($arg, '--verbose=') === 0) {
		$verbose = substr($arg, 10);
	}
}
if (in_array('--counts', $argv ?? array(), true)) {
	// The counts as they stand, in the list's own form.
	echo json_encode(array_map('count', $found), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

// ---------------------------------------------------------------------------
section('No pair of plugins reaches further than the list allows');
// ---------------------------------------------------------------------------
$list_path = __DIR__ . '/plugin_reaches_no_other_plugin.json';
$list = json_decode((string)@file_get_contents($list_path), true);
$allowed = is_array($list) ? (array)($list['pairs'] ?? array()) : array();
check($allowed !== array(), 'the list of known places was read', $list_path);

$total = 0;
$fallen = array();
foreach ($found as $pair => $places) {
	$count = count($places);
	$total += $count;
	$limit = (int)($allowed[$pair] ?? 0);
	if ($count > $limit) {
		check(false, $limit === 0
			? "$pair: a plugin reaches another it did not reach before"
			: "$pair: $count places, the list allows $limit",
			'use a listed contract instead; ' . implode('; ', array_slice($places, 0, 12)) . ($count > 12 ? '; ...' : ''));
	} elseif ($count < $limit) {
		$fallen[] = "$pair $limit to $count";
	}
	if ($verbose !== '' && strpos($pair, $verbose . ' -> ') === 0) {
		echo "  $pair\n    " . implode("\n    ", $places) . "\n";
	}
}
foreach ($allowed as $pair => $limit) {
	if (!isset($found[$pair]) && (int)$limit > 0) {
		$fallen[] = "$pair $limit to 0";
	}
}
check(true, "counted $total places in " . count($found) . ' pairs of plugins; none rose');
if ($fallen !== array()) {
	harness_skip('counts have fallen: lower them in plugin_reaches_no_other_plugin.json', implode(', ', $fallen));
}

harness_finish();
