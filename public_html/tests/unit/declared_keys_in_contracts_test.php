<?php
/** @joinery-test
 * name: declared_keys_in_contracts
 * tier: safe
 * env: any
 * needs: []
 * covers: [includes/PluginContracts.php, contracts.json, includes/SignalBus.php, includes/joinery_direct/DirectKinds.php, includes/server_rollout/RolloutPayloadRegistry.php, includes/PluginProvisioning.php, public_html/plugins/**plugin.json]
 */
/**
 * Signal subscribers, Direct kinds, rollout payloads and dependency checks
 * are entries under `contracts` in plugin.json, read by their registries
 * from fixture manifests here. The seven top-level keys they used to live
 * under are refused by the manifest check and not read. (File tags:
 * file_source_declarations_test. The mailbox's two: boards_email_test.)
 *
 * Run: php tests/run.php --filter=declared_keys_in_contracts
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

class DkcSubscriber {
	public static $heard = array();
	public static function hear($signal, array $payload): void {
		self::$heard[] = $signal;
	}
}

$dir = harness_scratch_dir('declared_keys_in_contracts') . '/' . bin2hex(random_bytes(4));
mkdir($dir, 0770, true);
$write = function (string $plugin, array $manifest) use ($dir) {
	@mkdir("$dir/$plugin", 0770, true);
	file_put_contents("$dir/$plugin/plugin.json", json_encode(array('name' => $plugin) + $manifest));
};
$fresh = function (array $active) use ($dir) {
	PluginContracts::resetForTests();
	PluginContracts::useForTest($dir, $active);
	foreach (array('subscribers_cache', 'signals_cache') as $cache) {
		(new ReflectionProperty('SignalBus', $cache))->setValue(null, null);
	}
	DirectKinds::resetForTests();
	RolloutPayloadRegistry::forget();
};

// ---------------------------------------------------------------------------
section('Signal subscribers');
// ---------------------------------------------------------------------------
$write('dkc_a', array('contracts' => array('signal_subscriber' => array(
	array('name' => 'dkc_listener', 'class' => 'DkcSubscriber', 'method' => 'hear', 'signals' => array('dkc.happened')),
	array('name' => 'dkc_broken', 'class' => 'DkcSubscriber', 'signals' => array('dkc.happened')),
))));
$write('dkc_b', array('contracts' => array('signal_subscriber' => array(
	array('name' => 'dkc_listener', 'class' => 'DkcSubscriber', 'method' => 'hear', 'signals' => array('dkc.other')),
	array('name' => 'notify', 'class' => 'DkcSubscriber', 'method' => 'hear', 'signals' => array('*')),
))));
$write('dkc_old', array('signalSubscribers' => array(
	'dkc_old_listener' => array('file' => 'includes/x.php', 'class' => 'DkcSubscriber', 'method' => 'hear', 'signals' => array('dkc.happened')),
)));
$fresh(array('dkc_a', 'dkc_b', 'dkc_old'));
$subs = SignalBus::subscribers();
check(isset($subs['dkc_listener']) && $subs['dkc_listener']['signals'] === array('dkc.happened'),
	'a listed subscriber is known, and a name is the first plugin\'s to hold it', json_encode($subs['dkc_listener'] ?? null));
check(!isset($subs['dkc_broken']), 'an entry missing its method is left out');
check(isset($subs['notify']['file']), "core's own subscriber is not replaced by a plugin entry of its name", json_encode($subs['notify'] ?? null));
check(!isset($subs['dkc_old_listener']), 'a subscriber under the retired signalSubscribers key is not read');
SignalBus::dispatch('dkc.happened', array());
check(DkcSubscriber::$heard === array('dkc.happened'), 'the subscriber is called, once, its class found by name', json_encode(DkcSubscriber::$heard));
$errors = implode(' | ', PluginContracts::errorsFor('dkc_b', array('dkc_a', 'dkc_b')));
check(strpos($errors, "core already holds 'name' 'notify'") !== false, "the manifest check refuses a core subscriber's name", $errors);

// ---------------------------------------------------------------------------
section('Direct kinds');
// ---------------------------------------------------------------------------
$write('dkc_a', array('contracts' => array('direct_kind' => array(
	array('kind' => 'dkc_note', 'class' => 'DkcSubscriber', 'gate' => 'contacts', 'recipient' => 'owner'),
	array('kind' => 'dkc_typo', 'class' => 'DkcSubscriber', 'recipient' => 'anyone_at_all'),
))));
$write('dkc_b', array('contracts' => array('direct_kind' => array(
	array('kind' => 'dkc_note', 'class' => 'DkcSubscriber'),
))));
$write('dkc_old', array('directKinds' => array('dkc_oldkind' => array('handler' => 'includes/X.php', 'class' => 'DkcSubscriber'))));
$fresh(array('dkc_a', 'dkc_b', 'dkc_old'));
$served = DirectKinds::served();
check(($served['dkc_note']['plugin'] ?? '') === 'dkc_a' && $served['dkc_note']['gate'] === 'contacts' && $served['dkc_note']['recipient'] === 'owner',
	'a listed kind is served, and a kind already served is not taken over', json_encode($served['dkc_note'] ?? null));
check(!DirectKinds::isServed('dkc_typo'), 'a kind with an unknown recipient word is not served');
check(!DirectKinds::isServed('dkc_oldkind'), 'a kind under the retired directKinds key is not served');
check(DirectKinds::handler('dkc_note') === null, 'a class that is not a DirectKindHandler gives no handler');

// ---------------------------------------------------------------------------
section('Rollout payloads');
// ---------------------------------------------------------------------------
$write('dkc_a', array('contracts' => array('rollout_payload' => array(
	array('key' => 'dkc_box', 'class' => 'ManagementNodeRolloutPayload'),
	array('key' => 'management_node', 'class' => 'DkcSubscriber'),
))));
$write('dkc_old', array('rolloutPayloads' => array('dkc_oldbox' => 'ManagementNodeRolloutPayload')));
$fresh(array('dkc_a', 'dkc_old'));
$all = RolloutPayloadRegistry::all();
check(($all['dkc_box'] ?? null) === 'ManagementNodeRolloutPayload', 'a listed payload is known');
check($all['management_node'] === 'ManagementNodeRolloutPayload', "core's payload key is not taken over");
check(!isset($all['dkc_oldbox']), 'a payload under the retired rolloutPayloads key is not read');
PluginContracts::useNotOursForTest(array('dkc_a'));
RolloutPayloadRegistry::forget();
check(!isset(RolloutPayloadRegistry::all()['dkc_box']), 'the contract is internal: a plugin Joinery did not build is not read');
PluginContracts::useNotOursForTest(null);

// ---------------------------------------------------------------------------
section('Dependency checks');
// ---------------------------------------------------------------------------
$good = array('key' => 'dkc_ok', 'label' => 'A check', 'check' => array('type' => 'code', 'call' => 'DkcSubscriber::hear'));
$write('dkc_a', array('contracts' => array('provisioner' => array(
	$good,
	array('key' => 'dkc_notype', 'label' => 'No type', 'check' => array('call' => 'X::y')),
	array('key' => 'dkc_badcall', 'label' => 'Bad call', 'check' => array('type' => 'code', 'call' => 'not_a_call')),
	array('key' => 'dkc_probe', 'label' => 'Probe', 'check' => array('type' => 'probe')),
	array('key' => 'dkc_fixed', 'label' => 'Fixed', 'check' => array('type' => 'code', 'call' => 'X::y'), 'fixed_by_installer' => true),
	array('key' => 'dkc_script', 'label' => 'Script', 'check' => array('type' => 'code', 'call' => 'X::y'), 'script' => 'x.sh'),
	'not an object',
))));
$fresh(array('dkc_a'));
$errors = PluginProvisioning::errorsFor('dkc_a');
check(count($errors) === 6, 'each check that cannot be run as written is refused when the plugin is validated', json_encode($errors));
check(strpos(implode(' | ', $errors), "'dkc_ok'") === false, 'and a good one is not');
$shape = implode(' | ', PluginContracts::errorsFor('dkc_a'));
check(strpos($shape, "unknown field 'script'") !== false && strpos($shape, "'check' must be an object") === false,
	'the shape check passes an object check and refuses an unknown field', $shape);
$write('dkc_c', array('contracts' => array('provisioner' => array(array('key' => 'dkc_flat', 'label' => 'Flat', 'check' => 'InboundEmailHealth::x')))));
$fresh(array('dkc_c'));
check(strpos(implode(' | ', PluginContracts::errorsFor('dkc_c')), "'check' must be an object") !== false, 'a check that is not an object is refused');

// ---------------------------------------------------------------------------
section('The retired keys');
// ---------------------------------------------------------------------------
$retired = array();
foreach (array_keys(PluginContracts::RETIRED_KEYS) as $key) {
	$retired[$key] = array('x' => array('label' => 'x'));
}
$write('dkc_every', $retired);
$fresh(array('dkc_every'));
$errors = PluginContracts::errorsFor('dkc_every');
check(count($errors) === 7, 'each of the seven is refused', json_encode($errors));
foreach (PluginContracts::RETIRED_KEYS as $key => $contract) {
	check(strpos(implode(' | ', $errors), "\"{$key}\" key is retired and not read: list its entries under \"contracts\" as '{$contract}'") !== false,
		"{$key} names {$contract}");
}
PluginContracts::resetForTests();
$with = array();
foreach (array_keys(harness_plugin_manifests(PathHelper::getIncludePath('plugins'))) as $path) {
	$manifest = json_decode((string)file_get_contents($path), true);
	foreach (array_keys(PluginContracts::RETIRED_KEYS) as $key) {
		if (is_array($manifest) && array_key_exists($key, $manifest)) {
			$with[] = basename(dirname($path)) . ': ' . $key;
		}
	}
}
check($with === array(), 'no plugin in the tree carries one', json_encode($with));

$fresh(array());
PluginContracts::resetForTests();
foreach (array('subscribers_cache', 'signals_cache') as $cache) {
	(new ReflectionProperty('SignalBus', $cache))->setValue(null, null);
}
DirectKinds::resetForTests();
RolloutPayloadRegistry::forget();
harness_finish();
