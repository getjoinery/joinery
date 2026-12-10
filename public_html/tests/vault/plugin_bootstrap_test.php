<?php
/** @joinery-test
 * name: plugin_bootstrap
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 120
 *
 * The plugin bootstrap key: every plugin gets a load point, not just vault
 * consumers. A plugin declares a top-level `bootstrap` in plugin.json;
 * PluginBootstraps loads it once per request, attributed, in consumer order —
 * and a plugin with no vaultConsumer block can register an upload purpose, a
 * File hook, a policy callable, without owing the vault anything.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('includes/VaultConsumers.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('includes/PluginBootstraps.php'));
require_once(PathHelper::getIncludePath('includes/UploadPurposeRegistry.php'));

// The fixture bootstraps stand in for plugins/{name}/includes/bootstrap.php;
// the seam's 'path' override points them into the test tree.
$probe_bootstrap          = PathHelper::getIncludePath('tests/vault/fixtures/probe_bootstrap.php');
$probe_consumer_bootstrap = PathHelper::getIncludePath('tests/vault/fixtures/probe_consumer_bootstrap.php');

// ---------------------------------------------------------------------------
section('A bootstrap-only plugin loads and can register an upload purpose');
// ---------------------------------------------------------------------------
VaultUnlock::resetForTests();
VaultConsumers::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array(
	'probe' => array(
		'declaration' => null,
		'active'      => true,
		'bootstrap'   => 'includes/bootstrap.php',
		'path'        => $probe_bootstrap,
	),
	'probe_consumer' => array(
		'declaration' => array('order' => 30, 'reseals' => true),
		'active'      => true,
		'bootstrap'   => 'includes/bootstrap.php',
		'path'        => $probe_consumer_bootstrap,
	),
));

$registered = VaultConsumers::registered();
check(isset($registered['probe']), 'the bootstrap-only plugin is a registered load point');
check($registered['probe']['reseals'] === false && $registered['probe']['caches'] === false,
	'with no vault obligations — consumership was never the price of a load point');
check($registered['probe']['order'] === VaultConsumers::DEFAULT_ORDER,
	'and the default order, after every consumer that declared one');

PluginBootstraps::load();

$spec = UploadPurposeRegistry::get('harness_probe_purpose');
check($spec !== null, 'its bootstrap ran and the upload purpose is registered');
check(($spec['label'] ?? '') === 'harness probe upload', 'with the spec the bootstrap declared');

$unmet = VaultConsumers::unmetObligations();
check(!isset($unmet['probe']), 'the bootstrap-only plugin owes the vault nothing');

// ---------------------------------------------------------------------------
section('A hook a plugin bootstrap registers in code runs, and meets no obligation');
// ---------------------------------------------------------------------------
$counts = VaultConsumers::registrationCounts();
check(($counts['probe_consumer']['reseals'] ?? 0) >= 1,
	'the consumer fixture\'s onReseal attributed to it through the loader');
check(isset($unmet['probe_consumer']), 'and it meets no obligation: a plugin\'s obligations are met by its manifest entries (VaultDeclaredHooks)');

// ---------------------------------------------------------------------------
section('A declared-but-missing bootstrap is skipped, logged, and fails the caps closed');
// ---------------------------------------------------------------------------
VaultUnlock::resetForTests();
VaultConsumers::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array(
	'ghostly' => array(
		'declaration' => array('reseals' => true),
		'active'      => true,
		'bootstrap'   => 'includes/nothing.php',
	),
));

PluginBootstraps::load();
check(in_array('ghostly', PluginBootstraps::notLoaded(), true),
	'the consumer whose bootstrap never ran is recorded');
check(!isset(PluginBootstraps::failed()['ghostly']), 'a missing bootstrap is not counted as one that failed');
$unmet = VaultConsumers::unmetObligations();
check(isset($unmet['ghostly']), 'its reseal obligation reads unmet, so a rotation would refuse');

$caps = VaultUnlock::capsForUser(1);
check($caps['idle'] === VaultUnlock::HARDENED_IDLE_CAP_SECONDS
		&& $caps['absolute'] === VaultUnlock::HARDENED_ABSOLUTE_CAP_SECONDS,
	'and unlock windows fail closed to the hardened caps while it is missing');

// ---------------------------------------------------------------------------
section('A bootstrap that throws is skipped, logged, and fails the caps closed');
// ---------------------------------------------------------------------------
// A plugin left behind by a newer core dies on a name core no longer has. That
// must not take down the request that loaded it — vault unlock among them —
// and must not pass for loaded either.
VaultUnlock::resetForTests();
VaultConsumers::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array(
	'halfway' => array(
		'declaration' => array('reseals' => true),
		'active'      => true,
		'bootstrap'   => 'includes/bootstrap.php',
		'path'        => PathHelper::getIncludePath('tests/vault/fixtures/throwing_consumer_bootstrap.php'),
	),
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

check($thrown === null, 'loading bootstraps does not throw' . ($thrown ? ': ' . $thrown->getMessage() : ''));
check(in_array('halfway', PluginBootstraps::notLoaded(), true), 'the consumer whose bootstrap threw is recorded as not loaded');
check(isset(PluginBootstraps::failed()['halfway']) && strpos(PluginBootstraps::failed()['halfway'], 'SOURCE_NO_SUCH_TAG') !== false,
	'and as failed, with its error, which is what the deploy tier refuses a release on');
check(strpos($logged, 'halfway') !== false && strpos($logged, 'SOURCE_NO_SUCH_TAG') !== false,
	'and the log names the consumer and the error');
$caps = VaultUnlock::capsForUser(1);
check($caps['idle'] === VaultUnlock::HARDENED_IDLE_CAP_SECONDS
		&& $caps['absolute'] === VaultUnlock::HARDENED_ABSOLUTE_CAP_SECONDS,
	'and unlock windows fail closed to the hardened caps');

// ---------------------------------------------------------------------------
section('A vaultConsumer without a bootstrap key is not a missing load, and keeps its obligations');
// ---------------------------------------------------------------------------
// A plugin with no bootstrap is the ordinary case: nothing to load, nothing
// missing. What it owes still stands until its manifest entries meet it.
VaultUnlock::resetForTests();
VaultConsumers::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array(
	'keyless' => array('declaration' => array('reseals' => true), 'active' => true),
));
PluginBootstraps::load();
check(!in_array('keyless', PluginBootstraps::notLoaded(), true),
	'a plugin with no bootstrap key is passed over by the loader, not counted as missing');
$unmet = VaultConsumers::unmetObligations();
check(isset($unmet['keyless']), 'and its reseal obligation still stands');

// ---------------------------------------------------------------------------
section('A plugin activated after the bootstraps loaded gets its own loaded');
// ---------------------------------------------------------------------------
// PluginManager::activate() then applies the plugin's content packs, which may
// save rows naming what its bootstrap registers (a fulfilment provider).
$late_bootstrap = PathHelper::getIncludePath('tests/vault/fixtures/late_bootstrap.php');
$late_entry = function (bool $active) use ($late_bootstrap) {
	return array('declaration' => null, 'active' => $active, 'bootstrap' => 'includes/bootstrap.php', 'path' => $late_bootstrap);
};
$probe_entry = array('declaration' => null, 'active' => true, 'bootstrap' => 'includes/bootstrap.php', 'path' => $probe_bootstrap);
VaultUnlock::resetForTests();
VaultConsumers::resetForTests();
PluginBootstraps::resetForTests();
VaultConsumers::setPluginDeclarationsForTests(array('probe' => $probe_entry, 'late' => $late_entry(false)));
PluginBootstraps::load();
check(UploadPurposeRegistry::get('harness_late_purpose') === null, 'an inactive plugin\'s bootstrap does not load');
VaultConsumers::setPluginDeclarationsForTests(array('probe' => $probe_entry, 'late' => $late_entry(true)));
PluginBootstraps::loadAfterActivation();
check(UploadPurposeRegistry::get('harness_late_purpose') !== null, 'once it is activated, loadAfterActivation() loads it');
$src = (string)file_get_contents(PathHelper::getIncludePath('includes/PluginManager.php'));
check(strpos($src, 'PluginBootstraps::loadAfterActivation();') !== false
	&& strpos($src, 'PluginBootstraps::loadAfterActivation();') < strpos($src, 'PluginContentPacks::apply_pending($name)'),
	'PluginManager::activate() calls it before applying the content packs');

VaultUnlock::resetForTests();
VaultConsumers::resetForTests();

harness_finish();
?>
