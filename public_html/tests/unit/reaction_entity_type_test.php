<?php
/** @joinery-test
 * name: reaction_entity_type
 * tier: safe
 * env: any
 * needs: []
 * covers: [data/reactions_class.php, contracts.json]
 */
/**
 * Which entity types the reaction actions answer for. Core answers for
 * `file`; a plugin declares its own under contracts.reaction_entity_type,
 * naming a method that says whether the viewer can see the entity. A type
 * nothing declares, one whose method cannot be called and one whose plugin
 * list cannot be read are all refused.
 *
 * Run: php tests/run.php --filter=reaction_entity_type
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

class RetFixtureHooks {
	public static $asked = array();
	public static function canSee(int $entity_id, $session): bool {
		self::$asked[] = $entity_id;
		return $entity_id === 7;
	}
}

$dir = harness_scratch_dir('reaction_entity_type');
$write = function (string $plugin, array $entries) use ($dir) {
	@mkdir($dir . '/' . $plugin, 0755, true);
	file_put_contents($dir . '/' . $plugin . '/plugin.json',
		json_encode(array('name' => $plugin, 'contracts' => array('reaction_entity_type' => $entries))));
};
$write('ret_a', array(array('type' => 'ret_recipe', 'class' => 'RetFixtureHooks', 'method' => 'canSee')));
$write('ret_b', array(array('type' => 'ret_broken', 'class' => 'RetFixtureHooks', 'method' => 'noSuchMethod')));
$write('ret_c', array(array('type' => 'file', 'class' => 'RetFixtureHooks', 'method' => 'canSee')));

section('A declared type');
PluginContracts::useForTest($dir, array('ret_a', 'ret_b'));
check(Reaction::viewer_can_see('ret_recipe', 7, null) === true, 'the declared method is asked, and yes is yes');
check(Reaction::viewer_can_see('ret_recipe', 8, null) === false, 'and no is no');
check(RetFixtureHooks::$asked === array(7, 8), 'with the entity id');
check(Reaction::viewer_can_see('ret_recipe', 0, null) === false, 'an id of zero is refused before anything is asked');

section('What is refused');
check(Reaction::viewer_can_see('ret_nobody', 7, null) === false, 'a type nothing declares');
check(Reaction::viewer_can_see('ret_broken', 7, null) === false, 'a type whose method cannot be called');
PluginContracts::useForTest($dir, array('ret_b'));
check(Reaction::viewer_can_see('ret_recipe', 7, null) === false, 'a type whose plugin is switched off');
PluginContracts::useForTest($dir, array('ret_a'));
PluginContracts::useUnreadableActiveSetForTest(true);
check(Reaction::viewer_can_see('ret_recipe', 7, null) === false, 'any type while the active plugins cannot be read');
PluginContracts::useUnreadableActiveSetForTest(false);
PluginContracts::useForTest($dir, array('ret_a'));
PluginContracts::useNotOursForTest(array('ret_a'));
check(Reaction::viewer_can_see('ret_recipe', 7, null) === false, 'a type from a plugin Joinery did not build: the contract is internal');
PluginContracts::useNotOursForTest(null);

section('The core type cannot be taken');
PluginContracts::useForTest($dir, array('ret_c'));
$errors = PluginContracts::errorsFor('ret_c');
check(strpos(implode(' | ', $errors), "core already holds 'type' 'file'") !== false, 'a plugin declaring `file` is refused', json_encode($errors));

PluginContracts::resetForTests();
harness_finish();
