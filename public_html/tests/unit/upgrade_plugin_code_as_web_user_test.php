<?php
/** @joinery-test
 * name: upgrade_plugin_code_as_web_user
 * tier: safe
 * env: any
 * needs: []
 * timeout: 30
 */

/**
 * An upgrade is run by root, and three of its steps load plugin code: the
 * schema added ahead of the swap, the database update, and the theme and
 * plugin sync. A plugin's data classes, migrations and hooks are the plugin's
 * own, so each step runs as the web user (specs/no_plugin_root.md G8, B3).
 * Pinned:
 *
 *   - DeploymentHelper::asWebUser() hands a process that is not root its
 *     command unchanged
 *   - each of the three steps builds its command through asWebUser()
 *   - none of the three still hands php a bare command
 *   - a refused switch stops the step; it never falls back to root
 *
 * What root actually runs the steps as is a live check: it needs root and a
 * second account.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** check() with the label first, so each pinned fact reads as a sentence. */
function ck(string $label, bool $holds): void {
	check($holds, $label);
}

$root = dirname(__DIR__, 2);
$helper = (string)file_get_contents($root . '/includes/DeploymentHelper.php');
$upgrade = (string)file_get_contents($root . '/utils/upgrade.php');

section('asWebUser()');
$is_root = function_exists('posix_geteuid') && posix_geteuid() === 0;
$command = '/usr/bin/php ' . escapeshellarg('/tmp/x.php') . ' --upgrade';
$as = DeploymentHelper::asWebUser($command, '/tmp');
if (!$is_root) {
	ck('a process that is not root gets its command unchanged', $as['command'] === $command && $as['refused'] === '');
} else {
	ck('a root process gets a command that switches to the web user, or a refusal',
		($as['refused'] === '' && strpos($as['command'], DeploymentHelper::WEB_USER) !== false && strpos($as['command'], $command) !== false)
		|| ($as['refused'] !== '' && $as['command'] === ''));
}
ck('the web user is www-data', DeploymentHelper::WEB_USER === 'www-data');
ck('a refusal returns no command to run',
	substr_count($helper, "array('command' => '', 'refused' =>") === 2);

section('The schema added ahead of the swap');
ck('schemaAhead() builds its command through asWebUser()',
	strpos($helper, "self::asWebUser('/usr/bin/php ' . escapeshellarg(\$script) . ' --schema-ahead'") !== false);
ck('schemaAhead() no longer runs php directly',
	strpos($helper, "exec('/usr/bin/php ' . escapeshellarg(\$script)") === false);
ck('a refused switch returns before anything runs',
	preg_match('/if \(\$as_web\[\'refused\'\] !== \'\'\) \{\s*\$give_back\(\);\s*\$result\[\'reason\'\] = \$as_web\[\'refused\'\];\s*return \$result;/', $helper) === 1);

section('The database update and the sync');
ck('the database update builds its command through asWebUser()',
	strpos($upgrade, "DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(\$update_db_script) . ' --upgrade'") !== false);
ck('the sync builds its command through asWebUser()',
	strpos($upgrade, 'DeploymentHelper::asWebUser($sync_cmd, $live_directory)') !== false);
ck('neither is handed to exec as a bare string',
	strpos($upgrade, 'exec($update_cmd . ') === false && strpos($upgrade, 'exec($sync_cmd . ') === false);
ck('a refused database update fails the step',
	preg_match('/if \(\$update_cmd\[\'refused\'\] !== \'\'\) \{[^}]*\$update_return = 1;/s', $upgrade) === 1);
ck('a refused sync fails the step',
	preg_match('/if \(\$sync_cmd\[\'refused\'\] !== \'\'\) \{[^}]*\$sync_return = 1;/s', $upgrade) === 1);
ck('upgrade.php names update_database.php and sync_extensions.php as scripts to run exactly once each',
	substr_count($upgrade, "\$live_directory . '/utils/update_database.php'") === 1
	&& substr_count($upgrade, "\$live_directory . '/utils/sync_extensions.php'") === 1);

harness_finish();
