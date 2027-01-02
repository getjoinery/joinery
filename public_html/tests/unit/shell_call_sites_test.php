<?php
/** @joinery-test
 * name: shell_call_sites
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/**, public_html/adm/**, public_html/plugins/**, public_html/utils/**, public_html/logic/**, public_html/data/**, public_html/views/**, public_html/ajax/**, public_html/api/**, public_html/migrations/**, public_html/serve.php, maintenance_scripts/dev_tools/list_shell_exec_sites.php]
 */
/**
 * A new shell command follows the rule in docs/shell_commands.md (WP3 of
 * specs/shell_command_audit.md).
 *
 * Every call to exec, shell_exec, system, passthru, proc_open, popen or
 * pcntl_exec in runtime PHP is classified by
 * maintenance_scripts/dev_tools/list_shell_exec_sites.php. A call is fine on
 * sight when its command is a literal, an argv array, or a string whose every
 * variable is escaped where it is used. The rest (VAR: a command built on an
 * earlier line, an interpolation, an escaped string handed to sh -c) were each
 * read in the audit and are counted here per file. A file whose count rises
 * fails: write the new call to the rule, or read it the way the audit did and
 * raise the count in the same change.
 *
 * Run: php tests/run.php --only=tests/unit/shell_call_sites_test.php
 *
 * @version 1.13 - DeploymentHelper and upgrade.php unpack through unpackArchive(), a command the classifier reads: 10 and 19
 * @version 1.12 - ForkCombine::run() read: the string command() built, every word escaped where it joins (1)
 * @version 1.11 - DeploymentHelper::runCompatibilityTool() read: asWebUser()'s command, every argument escaped (11)
 * @version 1.10 - DocumentText::jailProbe() read: an argv array, its caller's list fixed (3)
 * @version 1.9 - install_extension.php starts its web-user children through asWebUser() and an argument list:
 *                the hand-built runuser line and its two command -v probes are gone (3)
 * @version 1.8 - upgrade.php's keep-archive tool: the command comes from asWebUser() with every argument escaped,
 *                and the archive is an open handle, not a path (specs/root_loads_no_plugin_class.md WP8)
 * @version 1.7 - managed_domain_prepare.php's key script call is escaped where it is used: off the list
 * @version 1.6 - install_extension.php's staging copy-out and delete run as the web user, through asWebUser()
 * @version 1.5 - DeploymentHelper::schemaAhead()'s command comes from asWebUser() (specs/no_plugin_root.md G8)
 * @version 1.4 - InstallJobExecutor and RunInstallJobs are gone (a server installs itself from its first boot)
 * @version 1.3 - DocumentText::runTool() read; ImageDecoder starts no process itself any more
 * @version 1.2 - ComposerValidator's two prune calls and upgrade.php's three (specs/email_provider_sdk_removal.md WP8)
 * @version 1.1 - SandboxRunner's proc_open read: an argv array, no shell
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(dirname(PathHelper::getBasePath()) . '/maintenance_scripts/dev_tools/list_shell_exec_sites.php');

// File => calls whose command is not checkable on sight, every one read in the
// audit (specs/shell_command_audit_results.md, 2026-11-07).
$read = array(
	'includes/BackupRunner.php'                                     => 3,
	'includes/BackupVerifier.php'                                   => 1,
	'includes/BackupVerifyLauncher.php'                             => 1,
	// 3 read 2026-11-22: the prune's install into its copy and runShell() (email_provider_sdk_removal
	// WP8; every path escapeshellarg'd, owner and group integers), and installIfNeeded()'s install.
	// The reconcile's two calls left with plugin_own_vendor WP4.
	'includes/ComposerValidator.php'                                => 3,
	// 10 read 2026-12-06: schemaAhead() runs the command asWebUser() built (specs/no_plugin_root.md G8):
	// php and the script path, escapeshellarg'd, behind a fixed cd and runuser or su prefix.
	// 11 read 2026-12-19: runCompatibilityTool() runs the command asWebUser() built: timeout with a
	// constant integer, php, the tool's path and one of two fixed words, both escapeshellarg'd.
	// 10 on 2027-01-01: the package download's tar is unpackArchive()'s, readable where it is called.
	'includes/DeploymentHelper.php'                                 => 10,
	// 2 read 2026-11-24: run()'s proc_open and runTool()'s (specs/image_decode_in_the_jail.md). Both
	// take an argv array, so no shell reads the command; runTool()'s unfenced form names /bin/sh
	// with a fixed script whose only inserted value is an integer, the program and its arguments
	// following as separate arguments.
	// 3 read 2026-12-13: jailProbe()'s proc_open takes its array parameter as the argv, so no shell
	// reads it; its one production caller, jailRuns(), passes a fixed list (timeout, the launcher,
	// /usr/bin/id -u) with no value from a request in it.
	'includes/DocumentText.php'                                     => 3,
	// 1 read 2026-12-28 (specs/fork_combine_on_deploy.md D4): run()'s proc_open runs the string command()
	// built: each word of the argv escapeshellarg'd where it joins, behind a constant env -i prefix and,
	// for root, an escaped setpriv with an integer uid and gid; the suffix closing descriptor 9 is a constant.
	// The words are timeout with a constant and an integer, then diff3 or php with fixed options and fixed
	// file names inside the run's own folder.
	'includes/ForkCombine.php'                                      => 1,
	// 5 read 2026-12-11 (specs/root_loads_no_plugin_class.md WP8a part 2): officialGo()'s fetch and
	// goBuild()'s build, each every value escapeshellarg'd, alone or as the one escaped word asAccount()
	// hands /bin/sh behind a fixed runuser and env -i prefix (the account name pattern-checked), and
	// privateCacheRoot()'s mkdir and goBuild()'s rm of an escaped path, the same way. AgentDistPublisher's
	// build moved here.
	'includes/GoBinaryPublisher.php'                                => 5,
	// 3 read 2026-12-16: gitAnswer()'s proc_open runs the same gitCommand() string git() runs (every
	// argument escapeshellarg'd, the account from repoOwner()'s pattern check), with the two streams apart.
	'includes/ReleaseCommit.php'                                    => 3,
	'includes/ReleaseVerifier.php'                                  => 8,
	// proc_open of an argv array (no shell): the launcher and PHP by fixed path, the plugin's name checked by NAME_PATTERN.
	'includes/SandboxRunner.php'                                    => 1,
	'includes/TestDatabaseHelper.php'                               => 6,
	'plugins/joinery_ai/includes/ChatWorkerSpawner.php'             => 1,
	'plugins/joinery_ai/includes/RecipeWorkerSpawner.php'           => 1,
	// 1 read 2026-12-20 (specs/php_service_sandbox.md WP3): startChain()'s proc_open starts the background
	// worker; the script path, the action and the run's id are each escapeshellarg'd, and the one bare word
	// is the PHP program, which is the literal php or escapeshellarg(PHP_BINARY). The sudo call it replaces is gone.
	'plugins/mail_apps/includes/MailAppGateway.php'                 => 1,
	'plugins/mailbox/includes/InboundEmailSetupCheck.php'           => 1,
	'plugins/server_manager/includes/AgentLiveProofRun.php'         => 2,
	'plugins/server_manager/includes/NodeMonitorHealth.php'         => 2,
	'plugins/server_manager/includes/PublishTestGate.php'           => 1,
	'plugins/server_manager/includes/ReleaseStatementPublisher.php' => 1,
	'plugins/server_manager/includes/SupportBundlePublisher.php'    => 1,
	'plugins/server_manager/includes/publish_upgrade.php'           => 5,
	'plugins/server_manager/utils/write_commit_map.php'             => 2,
	'plugins/support_desk/includes/SupportDocIndex.php'             => 1,
	'utils/create_install_sql.php'                                  => 2,
	// +3 read 2026-12-09: install_extension_clear_staging() runs the two commands asWebUser() built
	// (rm -rf and rmdir of the staged package, each path escapeshellarg'd at the call), and
	// install_extension_copy_out() pipes the tar asWebUser() built into root's tar (both paths escapeshellarg'd).
	'utils/install_extension.php'                                   => 3,
	'utils/root_request.php'                                        => 5,
	// +3 read 2026-11-22 (email_provider_sdk_removal WP8): upgrade_reload_web_php()'s two calls,
	// whose $prefix is '' or the run's 'sudo -n ', and the prune script's run.
	// 1 read 2026-12-21 (batch nine): the retry of a database update the kernel killed (exit 137) runs
	// the same $update_cmd['command'] DeploymentHelper::asWebUser() built, every argument escaped.
	// 19 on 2027-01-01: the core archive's tar is DeploymentHelper::unpackArchive().
	'utils/upgrade.php'                                             => 19,
);

/** The class the classifier gives the one call in $php, placed in a scratch tree. */
function scs_class_of(string $php): string {
	static $n = 0;
	$root = harness_scratch_dir('shell_call_sites') . '/t' . (++$n);
	@mkdir($root . '/includes', 0755, true);
	file_put_contents($root . '/includes/x.php', "<?php\n" . $php . "\n");
	$rows = shell_exec_sites($root);
	return count($rows) === 1 ? $rows[0][3] : 'rows=' . count($rows);
}

section('The classifier');
check(scs_class_of("exec('uptime');") === 'CONST', 'a literal command is CONST');
check(scs_class_of("exec('ls ' . escapeshellarg(\$dir));") === 'ESCAPED', 'a variable inside escapeshellarg() is ESCAPED');
check(scs_class_of("exec('kill ' . (int)\$pid);") === 'ESCAPED', 'an (int) cast is ESCAPED');
check(scs_class_of("exec('rm ' . implode(' ', array_map('escapeshellarg', \$paths)));") === 'ESCAPED',
	'array_map(\'escapeshellarg\', ...) is ESCAPED');
check(scs_class_of("proc_open(['git', 'log', \$ref], \$spec, \$pipes);") === 'ARGV', 'proc_open with an array is ARGV');
check(scs_class_of("exec('ls ' . \$dir);") === 'VAR', 'a bare variable in the command is VAR');
check(scs_class_of("exec(\"ls \$dir\");") === 'VAR', 'an interpolation is VAR');
check(scs_class_of("exec(\$cmd);") === 'VAR', 'a command built on an earlier line is VAR');
check(scs_class_of("exec('ls ' . escapeshellarg(\$a) . ' ' . \$b);") === 'VAR', 'one unescaped variable beside an escaped one is VAR');
check(scs_class_of("exec('bash -c ' . escapeshellarg(\$cmd));") === 'VAR', 'an escaped string handed to bash -c is VAR: it is parsed again');
check(scs_class_of("\$pdo->exec(\$sql);") === 'rows=0', 'a method named exec is not a shell call');

section('No call site outside the read ones');
$now = array();
foreach (shell_exec_sites(PathHelper::getBasePath()) as $r) {
	if ($r[3] === 'VAR') $now[$r[0]][] = $r[1] . ': ' . $r[4];
}
$grew = array();
foreach ($now as $file => $sites) {
	if (count($sites) > ($read[$file] ?? 0)) {
		$grew[] = $file . ' has ' . count($sites) . ' (read: ' . ($read[$file] ?? 0) . ') - ' . implode(' | ', $sites);
	}
}
check(count($grew) === 0, 'no file holds more unescaped shell commands than the audit read', implode("\n", $grew));

$shrank = array();
foreach ($read as $file => $count) {
	if (count($now[$file] ?? array()) < $count) $shrank[] = $file . ' ' . count($now[$file] ?? array()) . ' < ' . $count;
}
check(count($shrank) === 0, 'every count above is still true (lower one that fell, so the room is not reused)', implode(', ', $shrank));

harness_finish();
