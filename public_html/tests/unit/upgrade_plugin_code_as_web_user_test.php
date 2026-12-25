<?php
/** @joinery-test
 * name: upgrade_plugin_code_as_web_user
 * tier: safe
 * env: any
 * needs: []
 * timeout: 30
 * covers: [maintenance_scripts/sysadmin_tools/install_bundle.php, maintenance_scripts/install_tools/_reconcile_upgradable_assets.sh, public_html/utils/install_extension.php, maintenance_scripts/install_tools/_site_start.sh, maintenance_scripts/install_tools/_site_init.sh, maintenance_scripts/install_tools/build_dev_from_source.sh]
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
 * @version 1.6 - a killed database update is retried once before the rollback
 * @version 1.5 - build_dev_from_source.sh keeps the old maintenance_scripts and its rollbacks put them back;
 *                its exit trap rolls back only a backup the run made
 * @version 1.4 - build_dev_from_source.sh rolls back in its exit trap only
 * @version 1.3 - no web-user child is handed a lock: asWebUser() and the bootstrap test close descriptor 9, the
 *                upgrade lock is opened close-on-exec
 * @version 1.2 - a clean environment at every switch; the plugin bundle, the email setup tool and the
 *                start-time reconcile (reviewer2 F1-F6)
 * @version 1.1 - the install scripts: every run of update_database.php switches to www-data (B5)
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
// Root's shell scripts hold their locks on descriptor 9; a web-user child is
// never handed it (specs/root_loads_no_plugin_class.md WP9, lock descriptors).
ck('a root process\'s command closes descriptor 9 for its child, in both forms',
	DeploymentHelper::NO_RUNNER_LOCK === ' 9>&-'
	&& strpos($helper, "self::WEB_USER_ENV . ' ' . \$command . self::NO_RUNNER_LOCK, 'refused' => '')") !== false
	&& strpos($helper, "escapeshellarg(self::WEB_USER_ENV . ' ' . \$command) . self::NO_RUNNER_LOCK, 'refused' => '')") !== false);
if ($is_root && $as['refused'] === '') {
	ck('and the command it returns ends with it', substr($as['command'], -5) === ' 9>&-');
}
ck('the bootstrap test, which loads the staged site, is started with it closed too',
	strpos($helper, 'exec(self::cliPhp() . " " . escapeshellarg($test_script) . " 2>&1" . self::NO_RUNNER_LOCK, $output, $return_var);') !== false);
ck('the upgrade lock is opened close-on-exec: no step a run starts inherits it',
	substr_count($upgrade, "\$handle = @fopen(\$lock_path, 'ce');") === 2 && strpos($upgrade, "\$handle = @fopen(\$path, 'rne')") !== false);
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

section('The install scripts run the database update as the web user too (B5)');
// Every line of an install script that runs update_database.php, comments
// and messages aside, switches to www-data first, with a clean environment.
// This reads install_tools/*.sh for update_database.php only: the other
// root-run tools that load plugin code are their own checks below.
$tools = dirname($root) . '/maintenance_scripts/install_tools';
$clean_env = 'env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8';
$ran = 0;
$bare = array();
foreach (glob($tools . '/*.sh') ?: array() as $script) {
	$source = (string)file_get_contents($script);
	$sets_switch = strpos($source, 'AS_WEB_USER=(runuser -u www-data -- ' . $clean_env . ')') !== false;
	// _site_init.sh's web_user_run: counted only where the script defines it
	// with the switch and the clean environment.
	$has_runner = preg_match('/\nweb_user_run\(\) \{.*?runuser -u www-data -- ' . preg_quote($clean_env, '/') . ' \/bin\/bash -c/s', $source) === 1;
	foreach (explode("\n", $source) as $n => $line) {
		$trimmed = ltrim($line);
		if ($trimmed === '' || $trimmed[0] === '#' || strpos($line, 'update_database.php') === false) {
			continue;
		}
		// Only a line that hands the script to php runs it; a message naming
		// the command, or a test that the file exists, does not.
		if (preg_match('/(^|[\s;&|(])(\/usr\/bin\/)?php\s+"?[^\s"]*update_database\.php/', $line) !== 1
				|| preg_match('/^\s*(echo|log|log_error|print_\w+)\s/', $line) === 1) {
			continue;
		}
		$ran++;
		$inline = strpos($line, 'runuser -u www-data -- ' . $clean_env . ' ') !== false;
		$by_array = $sets_switch && strpos($line, '"${AS_WEB_USER[@]}"') !== false;
		$by_runner = $has_runner && preg_match('/(^|[\s(])web_user_run( [A-Z_]+)* -- php /', $line) === 1;
		if (!$inline && !$by_array && !$by_runner) {
			$bare[] = basename($script) . ':' . ($n + 1);
		}
	}
}
check($ran >= 4, 'the install scripts run update_database.php in at least four places', (string)$ran);
check($bare === array(), 'and none runs it without switching to www-data with a clean environment', implode(', ', $bare));
$dev_build = (string)file_get_contents($tools . '/build_dev_from_source.sh');
ck('build_dev_from_source.sh switches whenever it is root',
	preg_match('/if \[ "\$EUID" -eq 0 \]; then\s*AS_WEB_USER=\(runuser -u www-data -- env -i /', $dev_build) === 1);
// A failed deploy is rolled back by the script's exit trap, in shell. An inline
// php -r that loads the site is the web user under the rule, and cannot.
ck('build_dev_from_source.sh rolls back in its exit trap only, never from inline PHP',
	strpos($dev_build, 'DeploymentHelper::performRollback(') === false
	&& strpos($dev_build, "trap cleanup_and_rollback EXIT") !== false);
// The rollback puts back the whole previous version: the maintenance_scripts the
// deploy replaced are kept with the code backup first, and go back with it.
ck('build_dev_from_source.sh keeps the old maintenance_scripts and both its rollbacks put them back',
	substr_count($dev_build, 'keep_previous_maintenance_scripts "') === 1
	&& substr_count($dev_build, 'restore_previous_maintenance_scripts "') === 2
	&& strpos($dev_build, 'PREVIOUS_RELEASE_DIR="' . DeploymentHelper::PREVIOUS_RELEASE_DIR . '"') !== false);
// A public_html_last an earlier run left is not this run's to put back.
ck('and its exit trap rolls back only a backup this run made',
	preg_match('/keep_previous_maintenance_scripts "[^\n]+\n(?:[^\n]*\n){3}\s*BACKUP_MADE=true\n/', $dev_build) === 1
	&& substr_count($dev_build, 'BACKUP_MADE=true') === 1
	&& strpos($dev_build, 'if [ "$BACKUP_MADE" = false ]; then') !== false);
ck('asWebUser() starts its command with the same clean environment',
	strpos($helper, "const WEB_USER_ENV = '/usr/bin/" . $clean_env . "';") !== false
	&& substr_count($helper, 'self::WEB_USER_ENV . \' \' . $command') === 2);

section('The other install steps that load plugin code');
$site_init = (string)file_get_contents($tools . '/_site_init.sh');
$bundle = (string)file_get_contents(dirname($root) . '/maintenance_scripts/sysadmin_tools/install_bundle.php');
$reconcile = (string)file_get_contents($tools . '/_reconcile_upgradable_assets.sh');
$installer = (string)file_get_contents($root . '/utils/install_extension.php');

// The plugin bundle: root fetches; installing and activating are the plugin's
// own code and go to a child running as the web user.
ck('install_bundle.php installs and activates in one place only, ib_switch_on()',
	substr_count($bundle, '->install($name') === 1 && substr_count($bundle, '->activate($name)') === 1
	&& preg_match('/function ib_switch_on\(.*?if \(!\$is_root\) \{\s*\$manager = new PluginManager\(\);.*?\$manager->activate\(\$name\);\s*return;\s*\}.*?\$as_web = DeploymentHelper::asWebUser\(/s', $bundle) === 1);
ck('the verified re-fetch of the files stays root\'s, and the child is told they are in place',
	strpos($bundle, '(new PluginManager())->refreshFromUpstream($name);') !== false
	&& strpos($bundle, 'ib_switch_on($name, !$existing, false);') !== false);
ck('a refused switch fails that plugin; it never falls back to root',
	preg_match('/if \(\$as_web\[\'refused\'\] !== \'\'\) \{\s*throw new Exception\(\$as_web\[\'refused\'\]\);/', $bundle) === 1);
ck('the child that does the step refuses to be root',
	preg_match('/if \(isset\(\$opts\[\'switch-on\'\]\)\) \{.*?posix_geteuid\(\) === 0\) \{[^}]*exit\(2\);/s', $bundle) === 1);

// The email setup tool loads the active plugins' DNS drivers.
ck('_site_init.sh runs install_mail_provider.php through web_user_run, with its four inputs alone',
	preg_match('/web_user_run JOINERY_MAIL_API_KEY JOINERY_MAIL_PROVIDER JOINERY_MAIL_FROM JOINERY_ADMIN_EMAIL \\\\\n\s*-- php "\$MAIL_TOOL"/', $site_init) === 1
	&& preg_match('/\(php "\$MAIL_TOOL"/', $site_init) === 0);
ck('web_user_run hands variables over on standard input, never on a command line',
	strpos($site_init, 'printf \'%s\\0\' "${!v:-}"') !== false && strpos($site_init, 'IFS= read -r -d "" value; export "$name=$value"') !== false);

// The start-time reconcile puts nothing in the tree unverified, and runs no
// database half as root.
ck('_reconcile_upgradable_assets.sh unpacks no archive itself',
	preg_match('/^[^#\n]*\b(tar|unzip)\b/m', $reconcile) === 0 && preg_match('/^[^#\n]*\bcurl\b/m', $reconcile) === 0);
ck('it fetches through install_extension.php --files-only',
	strpos($reconcile, 'php "${PUBLIC_HTML}/utils/install_extension.php" "${type_label}" "${name}" --files-only') !== false);
ck('--files-only stops before the database half, after the verified files are in place',
	($files_only_pos = strpos($installer, "if (\$files_only) {\n\t\techo \"files in place")) !== false
	&& $files_only_pos < strpos($installer, '// ---- the database half')
	&& $files_only_pos > strpos($installer, '$refreshed = $manager->refreshFromUpstream($name);'));

// A database update the kernel killed (out of memory) runs once more before
// the upgrade gives up its new code over a schema already moved on.
$retry_at = strpos($upgrade, 'if ($update_return === 137) {');
$rollback_at = strpos($upgrade, "apply_result_rolled_back('migrations', true);");
check($retry_at !== false && $rollback_at !== false && $retry_at < $rollback_at
	&& strpos(substr($upgrade, $retry_at, 2500), "exec(\$update_cmd['command'] . ' 2>&1', \$retry_output, \$update_return);") !== false,
	'a killed database update is run once more, as the web user, before the rollback');
$retry_block = $retry_at !== false ? substr($upgrade, $retry_at, 2500) : '';
$lock_at = strpos($retry_block, "prepare('SELECT pg_try_advisory_lock(99999)')");
check($lock_at !== false && strpos($retry_block, "query('SELECT pg_advisory_unlock(99999)')") !== false
	&& $lock_at < strpos($retry_block, '$retry_output, $update_return')
	&& strpos($retry_block, '$waited < 120') !== false && strpos($retry_block, 'if ($lock_free) {') !== false,
	'the retry first waits for the killed run\'s update lock to come free (up to two minutes) and lets it go at once');

harness_finish();
