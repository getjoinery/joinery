<?php
/** @joinery-test
 * name: agent_site_user_env_parity
 * tier: safe
 * parallel: true
 * env: dev-only
 * needs: []
 */
/**
 * A command run as the site's web user starts with the same environment
 * whoever starts it: the site's own code (DeploymentHelper::WEB_USER_ENV, an
 * upgrade's database step among its callers) or the node agent (scriptEnv in
 * primitives/script.go, for every word that runs as the site user). Both give
 * it a PATH, a HOME and a locale and nothing of root's environment, which can
 * hold keys and passwords. Two copies of one PATH drift, so they are pinned
 * equal here, and the agent's list is held to those three names.
 *
 * Reads the Go source from the agent checkout the management node publishes
 * from, as agent_redactor_parity_test does, and skips where there is none.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$settings = Globalvars::get_instance();
$source = trim((string)$settings->get_setting('server_manager_agent_source_path'));
if ($source === '') {
	$source = '/home/user1/joinery-agent';
}
$script_go = rtrim($source, '/') . '/primitives/script.go';

section('The agent and the site start a web-user command alike');

if (!is_file($script_go)) {
	check(true, 'skipped: no agent checkout at ' . $script_go . ' (nothing to compare on this box)');
	harness_finish();
	return;
}
$go = (string)file_get_contents($script_go);

check(preg_match('/^const siteUserPath = "([^"]+)"$/m', $go, $agent_path) === 1, 'the agent names the web user\'s PATH once');
check(preg_match('/ -i PATH=(\S+) HOME=(\S+) LANG=(\S+)$/', DeploymentHelper::WEB_USER_ENV, $site) === 1,
	'the site starts a web-user command from nothing: a PATH, a HOME and a locale', DeploymentHelper::WEB_USER_ENV);
check(($agent_path[1] ?? '') === ($site[1] ?? null), 'the two PATHs are the same',
	($agent_path[1] ?? '') . ' vs ' . ($site[1] ?? ''));
check(substr_count($go, 'env = []string{"PATH=" + siteUserPath, "HOME=" + siteHome, "LANG=' . ($site[3] ?? '') . '"}') === 1,
	'the agent gives a script run as the site user exactly a PATH, that user\'s HOME and the same locale');
check(substr_count($go, 'cmd.Env = ') === 1 && substr_count($go, 'cmd.Env = scriptEnv(os.Environ(), siteHome, proxyURL)') === 1,
	'a script word\'s environment is built in one place');

harness_finish();
