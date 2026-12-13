<?php
/** @joinery-test
 * name: publish_plugin_off
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * A root tool that is one of this plugin's own files (RootEntry::PLUGIN_PAIRS)
 * resolves the plugin's classes only while the plugin is active. With it off,
 * the tool says so before it does anything, instead of stopping part-way on
 * the first class that does not resolve: the publisher once died uncaught at
 * its deploy gate.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/publish_plugin_off_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('tests/lib/harness.php'));
harness_boot();

section('A paired tool whose plugin is off says so first');
$dir = PathHelper::getIncludePath('plugins/server_manager/includes');
$publisher = (string)file_get_contents($dir . '/publish_upgrade.php');
$guard_at = strpos($publisher, "if (!class_exists('PublishTestGate')) {\n\t\t\tfwrite(STDERR, \"publish_upgrade: the Server Manager plugin is not active on this site");
$first_use = strpos($publisher, 'Globalvars::get_instance()');
check($guard_at !== false && $first_use !== false && $guard_at < $first_use,
	'the publisher checks before it reads a setting or names a plugin class');
check($guard_at !== false && strpos(substr($publisher, $guard_at, 400), 'exit(1);') !== false,
	'and ends with a failing exit code, so nothing reads it as a publish');
check(strpos((string)file_get_contents($dir . '/package_fix_auto.php'), "if (!class_exists('PackageFixAuto')) {") !== false,
	'the package fix runner checks the same way');
check(class_exists('PublishTestGate'), 'here, where the plugin is active, the class the check asks for resolves');

harness_finish();
