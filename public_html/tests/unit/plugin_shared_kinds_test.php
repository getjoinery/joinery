<?php
/** @joinery-test
 * name: plugin_shared_kinds
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/PluginSharedRows.php, public_html/data/content_versions_class.php, public_html/contracts.json, public_html/plugins/**plugin.json, public_html/plugins/**.php]
 */
/**
 * The kinds of record a plugin declares are the ones its code writes under in
 * core's shared tables, or an uninstall would leave them behind
 * (PluginSharedRows, spec plugin_uninstall_shared_rows). Read from the source:
 *   - a plugin class that saves or deletes versions (ContentVersion) has its
 *     kind in the plugin's contracts.content_versions, and every kind
 *     declared there is one ContentVersion has a number for
 *   - a plugin that writes attachments or reactions under a kind of its own
 *     declares it in a contract that table is cleared by
 *   - every number in ContentVersion is core's or one plugin's
 *   - the kinds contracts.json reserves are core's kinds in PluginSharedRows
 *   - the tables and columns PluginSharedRows names are the models' own
 *
 * Run: php tests/unit/plugin_shared_kinds_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$root = PathHelper::getIncludePath('plugins');
$manifests = array();
foreach (harness_plugin_manifests() as $path => $manifest) {
	if (is_array($manifest)) {
		$manifests[basename(dirname($path))] = $manifest;
	}
}
/** Every PHP file of a plugin, its tests left out: path => source. */
$sources = function (string $plugin) use ($root) {
	$out = array();
	foreach (tree_walk($root . '/' . $plugin) as $f) {
		$inside = substr($f->getPathname(), strlen($root . '/' . $plugin));
		if ($f->getExtension() === 'php' && !preg_match('~^/(tests|vendor)/~', $inside)) {
			$out[$plugin . $inside] = (string)file_get_contents($f->getPathname());
		}
	}
	return $out;
};

// ---------------------------------------------------------------------------
section('Saved versions');
// ---------------------------------------------------------------------------
$holders = array();
$missing = array();
$calls = 0;
foreach ($manifests as $plugin => $manifest) {
	$declared = PluginSharedRows::kinds($manifest, array('content_versions'));
	foreach ($declared as $kind) {
		check(ContentVersion::type_of($kind) !== null, "$plugin: ContentVersion has a number for '$kind'");
		$holders[$kind][] = $plugin;
	}
	foreach ($sources($plugin) as $file => $source) {
		preg_match_all('/ContentVersion::(?:delete_with|NewVersion)\(\s*([^,]+),/', $source, $m);
		foreach ($m[1] as $argument) {
			$calls++;
			$kind = preg_match('/^ContentVersion::TYPE_([A-Z_]+)$/', trim($argument), $t) ? strtolower($t[1]) : null;
			if ($kind === null || !in_array($kind, $declared, true)) {
				$missing[] = $file . ': ' . trim($argument);
			}
		}
	}
}
check($calls >= 12, 'the calls are found', (string)$calls);
check($missing === array(), "every plugin class that saves or deletes versions has its kind in the plugin's contracts.content_versions", implode('; ', $missing));
$unowned = array();
foreach ((new ReflectionClass('ContentVersion'))->getConstants() as $constant => $number) {
	if (strpos($constant, 'TYPE_') !== 0) { continue; }
	$kind = strtolower(substr($constant, 5));
	if (in_array($kind, PluginSharedRows::CORE_KINDS, true) + count($holders[$kind] ?? array()) !== 1) {
		$unowned[] = $kind;
	}
}
check($unowned === array(), "every number in ContentVersion is core's or one plugin's", implode(', ', $unowned));

// ---------------------------------------------------------------------------
section('Attachments and reactions');
// ---------------------------------------------------------------------------
// Each table by the calls that name a kind to it: removeAllFor(kind, id), forEntity(kind, id),
// forEntities(kind, ids), and toggle(user, kind, id, ...).
$writes = array(
	'eat_entity_attachments' => '/(?<!\w)EntityAttachment::(?:removeAllFor|forEntity|forEntities)\(\s*([^,]+),/',
	'rct_reactions'          => '/(?<!\w)Reaction::toggle\(\s*[^,]+,\s*([^,]+),/',
);
$calls = 0;
$missing = array();
foreach ($manifests as $plugin => $manifest) {
	$all = implode("\n", $sources($plugin));
	foreach ($writes as $table => $pattern) {
		// Declared where this table's kinds are read from: a kind another contract names is not cleared here.
		$declared = array_merge(PluginSharedRows::kinds($manifest, PluginSharedRows::CLEARED[$table]['contracts']), PluginSharedRows::CORE_KINDS);
		preg_match_all($pattern, $all, $m);
		foreach ($m[1] as $argument) {
			$calls++;
			$argument = trim($argument);
			if (preg_match("/^'([a-z0-9_]+)'$/", $argument, $literal)) {
				$kind = $literal[1];
			} elseif (preg_match('/^(\w+)::(\w+)$/', $argument, $named)
					&& preg_match('/class ' . $named[1] . '\b.*?const ' . $named[2] . "\s*=\s*'([a-z0-9_]+)'/s", $all, $value)) {
				$kind = $value[1];
			} else {
				$kind = null;
			}
			if ($kind === null || !in_array($kind, $declared, true)) {
				$missing[] = "$plugin, $table: $argument";
			}
		}
	}
}
check($calls >= 3, 'the calls are found', (string)$calls);
check($missing === array(), 'every kind a plugin writes them under is declared for that table, or core\'s', implode('; ', $missing));

// ---------------------------------------------------------------------------
section("Core's kinds");
// ---------------------------------------------------------------------------
$contracts = json_decode((string)file_get_contents(PathHelper::getIncludePath('contracts.json')), true);
foreach (PluginSharedRows::KIND_CONTRACTS as $contract => $field) {
	$declaration = $contracts[$contract] ?? null;
	check(is_array($declaration) && isset($declaration['fields'][$field]), "contracts.json declares $contract, whose entries name a kind under '$field'");
	$strange = array_diff((array)($declaration['reserved'] ?? array()), PluginSharedRows::CORE_KINDS);
	check($strange === array(), "what $contract reserves is among core's kinds", implode(', ', $strange));
}
$reserved = $contracts['record_kinds']['reserved'];
$core = PluginSharedRows::CORE_KINDS;
sort($reserved);
sort($core);
check($reserved === $core, 'record_kinds reserves every one of them, so a manifest that names one is refused', implode(', ', $reserved));
$taken = array();
foreach ($manifests as $plugin => $manifest) {
	foreach (array_intersect(PluginSharedRows::kinds($manifest), $core) as $kind) { $taken[] = "$plugin: $kind"; }
}
check($taken === array(), 'and no plugin here does', implode('; ', $taken));

// ---------------------------------------------------------------------------
section('A manifest that says nothing usable');
// ---------------------------------------------------------------------------
check(PluginSharedRows::kinds(array()) === array(), 'no contracts: no kinds');
check(PluginSharedRows::kinds(array('contracts' => array('record_kinds' => 'zsr_thing', 'entity_photo' => array('zsr_thing', array('type' => ''), array('type' => 7), array('kind' => 'x'))))) === array(),
	'entries that are not objects naming a kind: no kinds');
check(PluginSharedRows::kinds(array('contracts' => array('access_gate' => array(array('key' => 'zsr_gate')),
	'record_kinds' => array(array('type' => 'zsr_thing'), array('type' => 'zsr_thing'))))) === array('zsr_thing', 'zsr_gate'), 'good entries: each kind once');
check(PluginSharedRows::highestNumber(array(), array()) === 0, 'and no kind has no highest number');

// ---------------------------------------------------------------------------
section('The tables');
// ---------------------------------------------------------------------------
$specs = array();
foreach (LibraryFunctions::discover_model_classes(array('require_tablename' => true, 'include_plugins' => false)) as $class) {
	$specs[$class::$tablename] = $class::$field_specifications;
}
$bad = array();
foreach (PluginSharedRows::CLEARED as $table => $spec) {
	if ($spec['model']::$tablename !== $table || !isset($specs[$table][$spec['kind']], $specs[$table][$spec['number']])
			|| array_diff($spec['contracts'], array_keys(PluginSharedRows::KIND_CONTRACTS))) {
		$bad[] = $table;
	}
}
check($bad === array(), 'each table uninstall clears has its model, its two columns and known contracts', implode(', ', $bad));
$bad = array();
foreach (PluginSharedRows::KEPT as list($from, $kind, $number)) {
	$fields = array();
	foreach (preg_split('/\s+/', $from) as $word) { $fields += $specs[$word] ?? array(); }
	if (!isset($fields[$kind], $fields[$number])) { $bad[] = $from; }
}
check($bad === array(), 'and each table it leaves has the two columns read', implode(', ', $bad));

harness_finish();
