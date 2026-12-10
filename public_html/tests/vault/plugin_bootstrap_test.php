<?php
/** @joinery-test
 * name: plugin_bootstrap
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 120
 * covers: [includes/PluginBootstraps.php, includes/VaultConsumers.php]
 *
 * The loader of core's vault consumer files (PluginBootstraps), and the
 * retired plugin `bootstrap` key: no plugin file is run, and an active
 * plugin that still carries the key counts as not loaded, so the unlock
 * window takes the hardened caps and a rotation is refused by name.
 *
 * The fixture files stand in for a core consumer's file: they are added to
 * vault_consumers.json's entries through VaultConsumers::addCoreConsumersForTests().
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$hardened = function (): bool {
	$caps = VaultUnlock::capsForUser(1);
	return $caps['idle'] === VaultUnlock::HARDENED_IDLE_CAP_SECONDS
		&& $caps['absolute'] === VaultUnlock::HARDENED_ABSOLUTE_CAP_SECONDS;
};
$fresh = function (): void {
	VaultUnlock::resetForTests();
	VaultConsumers::resetForTests();
	VaultConsumers::setPluginDeclarationsForTests(array());
};

// ---------------------------------------------------------------------------
section('A core consumer file loads through the loader and its registrations attribute to it');
// ---------------------------------------------------------------------------
$fresh();
VaultConsumers::addCoreConsumersForTests(array(
	'probe_consumer' => array('bootstrap' => 'tests/vault/fixtures/probe_consumer_bootstrap.php', 'order' => 30, 'reseals' => true),
));
PluginBootstraps::load();
check(!in_array('probe_consumer', PluginBootstraps::notLoaded(), true), 'the file ran');
check((VaultConsumers::registrationCounts()['probe_consumer']['reseals'] ?? 0) >= 1, 'its onReseal is attributed to it');
check(!isset(VaultConsumers::unmetObligations()['probe_consumer']), 'which meets a core consumer\'s reseal obligation');

// ---------------------------------------------------------------------------
section('A declared-but-missing file is skipped, logged, and fails the caps closed');
// ---------------------------------------------------------------------------
$fresh();
VaultConsumers::addCoreConsumersForTests(array(
	'ghostly' => array('bootstrap' => 'tests/vault/fixtures/nothing_here.php', 'reseals' => true),
));
PluginBootstraps::load();
check(in_array('ghostly', PluginBootstraps::notLoaded(), true), 'the consumer whose file never ran is recorded');
check(!isset(PluginBootstraps::failed()['ghostly']), 'a missing file is not counted as one that failed');
check(isset(VaultConsumers::unmetObligations()['ghostly']), 'its reseal obligation reads unmet, so a rotation would refuse');
check($hardened(), 'and unlock windows fail closed to the hardened caps while it is missing');

// ---------------------------------------------------------------------------
section('A file that throws is skipped, logged, and fails the caps closed');
// ---------------------------------------------------------------------------
// It must not take down the request that loaded it, vault unlock among them,
// and must not pass for loaded either.
$fresh();
VaultConsumers::addCoreConsumersForTests(array(
	'halfway' => array('bootstrap' => 'tests/vault/fixtures/throwing_consumer_bootstrap.php', 'reseals' => true),
));
$log_path = tempnam(sys_get_temp_dir(), 'bootlog');
$previous_log = ini_get('error_log');
ini_set('error_log', $log_path);
$thrown = null;
try {
	PluginBootstraps::load();
} catch (Throwable $e) {
	$thrown = $e;
} finally {
	ini_set('error_log', $previous_log === false ? '' : $previous_log);
}
$logged = (string)@file_get_contents($log_path);
@unlink($log_path);

check($thrown === null, 'loading does not throw' . ($thrown ? ': ' . $thrown->getMessage() : ''));
check(in_array('halfway', PluginBootstraps::notLoaded(), true), 'the consumer whose file threw is recorded as not loaded');
check(isset(PluginBootstraps::failed()['halfway']) && strpos(PluginBootstraps::failed()['halfway'], 'SOURCE_NO_SUCH_TAG') !== false,
	'and as failed, with its error, which is what the deploy tier refuses a release on');
check(strpos($logged, 'halfway') !== false && strpos($logged, 'SOURCE_NO_SUCH_TAG') !== false,
	'and the log names the consumer and the error');
check($hardened(), 'and unlock windows fail closed to the hardened caps');

// ---------------------------------------------------------------------------
section('A plugin has no file to load');
// ---------------------------------------------------------------------------
$fresh();
VaultConsumers::setPluginDeclarationsForTests(array(
	'keyless' => array('declaration' => array('reseals' => true), 'active' => true),
));
PluginBootstraps::load();
check(!in_array('keyless', PluginBootstraps::notLoaded(), true), 'a plugin is passed over by the loader, not counted as missing');
check(VaultConsumers::registered()['keyless']['path'] === '', 'and has no path');
check(isset(VaultConsumers::unmetObligations()['keyless']), 'what it owes still stands until its manifest entries meet it');

// ---------------------------------------------------------------------------
section('The retired bootstrap key: the file is not run, and the plugin counts as not loaded');
// ---------------------------------------------------------------------------
// The file named is a real one that registers a re-seal; were it run, the
// count below would not be zero.
$fresh();
VaultConsumers::setPluginDeclarationsForTests(array(
	'oldstyle'  => array('declaration' => null, 'active' => true, 'bootstrap' => '../../tests/vault/fixtures/probe_consumer_bootstrap.php'),
	'oldasleep' => array('declaration' => null, 'active' => false, 'bootstrap' => 'includes/bootstrap.php'),
));
$log_path = tempnam(sys_get_temp_dir(), 'bootlog');
$previous_log = ini_get('error_log');
ini_set('error_log', $log_path);
PluginBootstraps::load();
PluginBootstraps::loadAfterActivation();
ini_set('error_log', $previous_log === false ? '' : $previous_log);
$logged = (string)@file_get_contents($log_path);
@unlink($log_path);

check(VaultConsumers::registered()['oldstyle']['path'] === '' && VaultConsumers::registered()['oldstyle']['retired_bootstrap'] === true,
	'the key gives the plugin no path');
check((VaultConsumers::registrationCounts()['oldstyle']['reseals'] ?? 0) === 0 && count(VaultConsumers::registrationCounts()) === 0,
	'nothing it names was run');
check(PluginBootstraps::notLoaded() === array('oldstyle'), 'it counts as not loaded, once however many passes run; a switched-off one does not',
	json_encode(PluginBootstraps::notLoaded()));
check(substr_count($logged, '"oldstyle" carries a "bootstrap" key') === 1, 'the log says why, once');
check($hardened(), 'so unlock windows take the hardened caps until the key is removed');

$fixtures = harness_scratch_dir('plugin_bootstrap_retired');
@mkdir($fixtures . '/pbt_old', 0755, true);
file_put_contents($fixtures . '/pbt_old/plugin.json', json_encode(array('name' => 'pbt_old', 'bootstrap' => 'includes/bootstrap.php')));
@mkdir($fixtures . '/pbt_new', 0755, true);
file_put_contents($fixtures . '/pbt_new/plugin.json', json_encode(array('name' => 'pbt_new')));
PluginContracts::useForTest($fixtures, array('pbt_old', 'pbt_new'));
$errors = PluginContracts::errorsFor('pbt_old');
check(count($errors) === 1 && strpos($errors[0], '"bootstrap" key is retired') !== false,
	'a manifest that carries the key is refused when the plugin is switched on', json_encode($errors));
check(PluginContracts::errorsFor('pbt_new') === array(), 'one without it is not');
PluginContracts::resetForTests();

// ---------------------------------------------------------------------------
section('Activation reads the active set again before the content packs');
// ---------------------------------------------------------------------------
$src = (string)file_get_contents(PathHelper::getIncludePath('includes/PluginManager.php'));
check(strpos($src, 'PluginBootstraps::loadAfterActivation();') !== false
	&& strpos($src, 'PluginBootstraps::loadAfterActivation();') < strpos($src, 'PluginContentPacks::apply_pending($name)'),
	'PluginManager::activate() calls loadAfterActivation() before applying the content packs');

VaultUnlock::resetForTests();
VaultConsumers::resetForTests();

harness_finish();
