<?php
/** @joinery-test
 * name: plugin_registers_by_declaring
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * A plugin registers by declaring: its plugin.json lists what it registers
 * under `contracts`, and no plugin code is run to register anything. This
 * test reads every plugin in the tree and fails on the ways back:
 *
 *   - a plugin with an includes/bootstrap.php, or a `bootstrap` key in its
 *     manifest (the key is retired: PluginContracts::errorsFor() refuses it);
 *   - a route file (serve.php) that holds anything but the $routes array;
 *   - a call, anywhere in a plugin's code, to one of the registration methods
 *     a declared contract stands in for. A plugin calling a registry that it
 *     defines itself is its own business and is passed over.
 *
 * A registry that gains a declared contract adds its registration call to
 * $registration_calls below.
 *
 * Run: php tests/run.php --filter=plugin_registers_by_declaring
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$plugin_dir = PathHelper::getIncludePath('plugins');
$plugins = array();
foreach ((array)glob($plugin_dir . '/*', GLOB_ONLYDIR) as $dir) {
	$plugins[] = basename((string)$dir);
}
check(count($plugins) > 10, 'the plugins are found', (string)count($plugins));

// ---------------------------------------------------------------------------
section('No plugin has a bootstrap');
// ---------------------------------------------------------------------------
$with_file = array();
$with_key = array();
foreach ($plugins as $plugin) {
	if (is_file("{$plugin_dir}/{$plugin}/includes/bootstrap.php")) {
		$with_file[] = $plugin;
	}
	$manifest = json_decode((string)@file_get_contents("{$plugin_dir}/{$plugin}/plugin.json"), true);
	if (is_array($manifest) && array_key_exists('bootstrap', $manifest)) {
		$with_key[] = $plugin;
	}
}
check($with_file === array(), 'no plugin has an includes/bootstrap.php', json_encode($with_file));
check($with_key === array(), 'no plugin.json carries the retired bootstrap key', json_encode($with_key));

// ---------------------------------------------------------------------------
section('A route file holds the routes and nothing else');
// ---------------------------------------------------------------------------
// Allowed: comments, the $routes variable, and array literals of strings,
// numbers, true, false and null. Any other name is code that runs on every
// request before routing.
$route_files = 0;
$strays = array();
foreach ($plugins as $plugin) {
	$file = "{$plugin_dir}/{$plugin}/serve.php";
	if (!is_file($file)) {
		continue;
	}
	$route_files++;
	foreach (token_get_all((string)file_get_contents($file)) as $token) {
		if (!is_array($token)) {
			if (strpos('=[],;()', $token) === false) {
				$strays[] = "{$plugin}/serve.php: {$token}";
			}
			continue;
		}
		list($id, $text) = $token;
		if (in_array($id, array(T_OPEN_TAG, T_CLOSE_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING,
				T_LNUMBER, T_DNUMBER, T_DOUBLE_ARROW, T_ARRAY, T_INLINE_HTML), true)) {
			if ($id === T_INLINE_HTML && trim($text) !== '') {
				$strays[] = "{$plugin}/serve.php: text outside the PHP tags";
			}
			continue;
		}
		if ($id === T_VARIABLE && $text === '$routes') {
			continue;
		}
		if ($id === T_STRING && in_array(strtolower($text), array('true', 'false', 'null'), true)) {
			continue;
		}
		$strays[] = "{$plugin}/serve.php line {$token[2]}: {$text}";
	}
}
check($route_files > 5, 'the route files are found', (string)$route_files);
check($strays === array(), 'every plugin route file holds only its $routes array', json_encode(array_slice($strays, 0, 12)));

// ---------------------------------------------------------------------------
section('No plugin code calls a registration method a contract stands in for');
// ---------------------------------------------------------------------------
$registration_calls = array(
	// search, photos, gated content, profile, access, admin panels
	'SeoPageMetadata::register_entity_class', 'EntityPhotoRegistry::register', 'TierGatedContentRegistry::register',
	'ProfileDashboardRegistry::register', 'AccessGateRegistry::register', 'AdminUserPanelRegistry::register',
	'AdminEntityPanelRegistry::register', 'RecipientGroupProviderRegistry::register', 'MessageContextRegistry::register',
	'ContactPreferencesRegistry::register', 'SignupFieldRegistry::register', 'PublicPageBase::register_header_menu_provider',
	'SiteLinkRegistry::offer', 'EmailListPreferences::register_preferences_section', 'EmailListPreferences::register_signup_field',
	// commerce, reports, menus, tracking, incidents
	'FulfillmentRegistry::register', 'ContentReportRegistry::register', 'AdminMenuCounts::register',
	'AbstractProductRequirement::register', 'TierOfferRegistry::register', 'AdminNotices::register',
	'Tracking::register', 'Tracking::source', 'Tracking::tracker', 'Tracking::add',
	'BoardsTracking::register', 'BugReportTracking::register', 'IncidentTracking::register', 'IncidentSources::register',
	'CostGuard::registerUsageCounter', 'SupportWidget::registerMemberFacts', 'SpaceAccess::registerType',
	'EmailTemplateVars::provide',
	// mail, Direct, uploads, setup, landing, Drive
	'MailIdentityGuard::registerDkimSigner', 'MailIdentityGuard::registerProtectedDomainCheck',
	'DirectSigningIdentity::registerAuthorityResolver', 'DirectSigningIdentity::registerDomainOwnerResolver',
	'DirectSigningIdentity::registerVaultOwnerResolver', 'DirectContactGate::registerLookup',
	'DirectRecipients::registerResolver', 'JoineryDirect::registerEgress', 'EmailSender::registerDirectAttempt',
	'UploadPurposeRegistry::register', 'SetupSteps::register', 'SetupSteps::quietOn',
	'Activation::registerLanding', 'DriveHelper::registerCreator', 'DriveHelper::registerOpener',
	// the vault
	'VaultUnlock::onReseal', 'VaultUnlock::onWipe', 'VaultUnlock::onWindowCaps', 'VaultUnlock::clientReseal',
	'VaultUnlock::onClientRotation', 'VaultUnlock::onClientRotationCommit', 'VaultDeferredWork::register',
	'File::registerDecryptHook', 'File::registerStreamingDecryptHook',
);

// Which plugin, if any, defines a class: a registry a plugin owns is its own.
$defined_in = array();
$code_files = array();
foreach ($plugins as $plugin) {
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$plugin_dir}/{$plugin}", FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $entry) {
		$path = $entry->getPathname();
		if (substr($path, -4) !== '.php' || preg_match('#/(tests|vendor|node_modules)/#', $path)) {
			continue;
		}
		$source = (string)file_get_contents($path);
		$code_files[$path] = array($plugin, $source);
		if (preg_match_all('/^\s*(?:abstract\s+|final\s+)*class\s+(\w+)/m', $source, $m)) {
			foreach ($m[1] as $class) {
				$defined_in[$class] = $plugin;
			}
		}
	}
}
check(count($code_files) > 500, 'the plugin code is read', (string)count($code_files));

$callers = array();
foreach ($code_files as $path => list($plugin, $source)) {
	foreach ($registration_calls as $call) {
		$class = explode('::', $call)[0];
		if (($defined_in[$class] ?? null) === $plugin) {
			continue;
		}
		if (strpos($source, $call . '(') === false) {
			continue;
		}
		$stripped = '';
		foreach (token_get_all($source) as $token) {
			if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML), true)) {
				continue;
			}
			$stripped .= is_array($token) ? $token[1] : $token;
		}
		if (strpos($stripped, $call . '(') !== false) {
			$callers[] = substr($path, strlen($plugin_dir) + 1) . ': ' . $call;
		}
	}
}
check($callers === array(), 'no plugin registers by running code', json_encode($callers));

// Every listed call names a class that exists, so a renamed registry cannot
// slip out of the list unnoticed. Plugin-owned ones resolve while that plugin
// is active.
$unknown = array();
foreach ($registration_calls as $call) {
	$class = explode('::', $call)[0];
	if (isset($defined_in[$class]) && !class_exists($class)) {
		continue;   // its plugin is off here
	}
	if (!class_exists($class)) {
		$unknown[] = $call;
	}
}
check($unknown === array(), 'every listed registry class exists', json_encode($unknown));

harness_finish();
