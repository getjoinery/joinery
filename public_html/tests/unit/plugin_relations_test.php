<?php
/** @joinery-test
 * name: plugin_relations
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What a plugin's manifest says about other plugins (PluginRelations):
 * its kind, the plugins it reaches into (uses) and the plugin it is an
 * extension of (extends). Fixture manifests only; no plugin is read.
 *
 * Run: php tests/unit/plugin_relations_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$fixtures = array(
	'parent_a'  => array('name' => 'parent_a'),
	'part_a'    => array('name' => 'part_a', 'extends' => 'parent_a'),
	'other'     => array('name' => 'other'),
);
$manifest_of = function ($name) use (&$fixtures) {
	return $fixtures[$name] ?? null;
};
$errors = function (string $plugin, array $manifest) use ($manifest_of) {
	return PluginRelations::errorsFor($plugin, $manifest, $manifest_of);
};
$has = function (array $errors, string $needle) {
	foreach ($errors as $e) {
		if (strpos($e, $needle) !== false) {
			return true;
		}
	}
	return false;
};

section('A manifest that says none of the three is in order');
check($errors('other', array('name' => 'other')) === array(), 'no kind, uses or extends: no error');
check(PluginRelations::kind(array()) === PluginRelations::KIND_UNRESTRICTED, 'no kind line is an unrestricted plugin');
check(PluginRelations::uses(array()) === array(), 'no uses line reaches into nothing');
check(PluginRelations::parent(array()) === null, 'no extends line has no parent');
check(PluginRelations::required(array()) === array(), 'nothing is required');

section('uses');
check($errors('a', array('uses' => array('other', 'missing_plugin'))) === array(), 'a list of names is in order, an absent plugin included');
check(PluginRelations::uses(array('uses' => array('other', 'store'))) === array('other', 'store'), 'the names are read back');
check($has($errors('a', array('uses' => 'other')), 'must be a list'), 'a string is refused');
check($has($errors('a', array('uses' => array('other' => '>=1.0'))), 'must be a list'), 'a name => rule map is refused');
check($has($errors('a', array('uses' => array('other', 7))), 'each entry is a plugin name'), 'an entry that is not a name is refused');
check($has($errors('a', array('uses' => array('other', 'other'))), 'listed twice'), 'a repeated name is refused');
check($has($errors('a', array('uses' => array('a'))), 'does not list itself'), 'a plugin naming itself is refused');
check($has($errors('part_a', array('extends' => 'parent_a', 'uses' => array('parent_a'))), 'already allows it'), 'an extension naming its parent is refused');
check($has($errors('parent_a', array('uses' => array('part_a'))), 'own extension'), 'a parent naming its extension is refused');
check(PluginRelations::uses(array('uses' => 'other')) === array(), 'a malformed line reads as none');

section('extends');
check($errors('part_a', $fixtures['part_a']) === array(), 'an extension of a plain plugin is in order');
check(PluginRelations::parent($fixtures['part_a']) === 'parent_a', 'the parent is read back');
check($errors('x', array('extends' => 'missing_plugin')) === array(), 'a parent that cannot be read is left to the required-plugin check');
check($has($errors('x', array('extends' => array('parent_a'))), 'one plugin name'), 'a list is refused');
check($has($errors('x', array('extends' => 'x')), 'does not extend itself'), 'a plugin extending itself is refused');
check($has($errors('x', array('extends' => 'part_a')), 'itself an extension'), 'an extension of an extension is refused');

section('What must be installed and on');
check(PluginRelations::required(array('depends' => array('store' => '>=1.0.0'))) === array('store' => '>=1.0.0'), 'depends entries as written');
check(PluginRelations::required(array('extends' => 'parent_a')) === array('parent_a' => '*'), 'an extension requires its parent, any version');
check(PluginRelations::required(array('extends' => 'parent_a', 'depends' => array('parent_a' => '>=1.0.0'))) === array('parent_a' => '>=1.0.0'),
	'an extension that also says depends keeps the rule it wrote');
check(PluginRelations::required(array('uses' => array('store'))) === array(), 'uses requires nothing');

section('kind');
check($has($errors('a', array('kind' => 'system')), "only value is 'contract'"), 'a value other than contract is refused');
check($has($errors('a', array('kind' => 'contract')), 'not available yet'), 'contract is refused until it can be checked');
check(!$has($errors('a', array('kind' => 'contract')), 'only value'), 'and is not called an unknown value');
check($has($errors('a', array('kind' => 'contract', 'uses' => array('other'))), 'only through public contracts'), 'a contract plugin with a uses list is refused for that too');
$fixtures['contract_parent'] = array('name' => 'contract_parent', 'kind' => 'contract');
check($has($errors('x', array('extends' => 'contract_parent')), 'same kind'), 'an extension of another kind than its parent is refused');

harness_finish();
