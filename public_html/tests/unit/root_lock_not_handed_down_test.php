<?php
/** @joinery-test
 * name: root_lock_not_handed_down
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/outbound_limits.sh, maintenance_scripts/install_tools/_plugin_installers_start.sh, maintenance_scripts/install_tools/_remove_refused_packages.sh, maintenance_scripts/install_tools/_install_declared_dependencies.sh, maintenance_scripts/sysadmin_tools/restore_chain.sh, maintenance_scripts/sysadmin_tools/restore_database.sh, maintenance_scripts/sysadmin_tools/reconcile_site.sh]
 */
/**
 * A lock root holds is not handed to a process that runs as the web server's
 * user (specs/root_loads_no_plugin_class.md WP9).
 *
 * Root's shell scripts hold their locks on descriptor 9, which every child
 * inherits. A child that runs as the web server's user, or a site script that
 * goes on as that user (RootEntry), could hold the lock after the run or let
 * it go during it. Each call below starts such a child where descriptor 9 can
 * be open, and closes it for that child alone (9>&-).
 *
 * This holds these lines and cannot see another call added later: a new
 * call of the kind is added here with its script, and the way to look for one
 * is the recorder run in the spec's WP9 lock descriptor results.
 *
 * Run: php tests/run.php --only=tests/unit/root_lock_not_handed_down_test.php
 *
 * @version 1.1 - a restore's three calls and Apache's, which close the pipe on 8 as well
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$tools = dirname(PathHelper::getBasePath()) . '/maintenance_scripts/';

// Script, what the call's line holds besides the closing, and what it closes: a
// restore also has the pipe of its growing data root, on 8 (host_runner_lock.sh).
$calls = array(
	array('install_tools/outbound_limits.sh', 'runuser -u "$WEB_USER" -- timeout 20 php', '9>&-'),
	array('install_tools/_plugin_installers_start.sh', 'php "${RESOLVER}" --apt', '9>&-'),
	array('install_tools/_remove_refused_packages.sh', '"$RESOLVER" --refused', '9>&-'),
	array('install_tools/_install_declared_dependencies.sh', 'php "$RESOLVER" --apt', '9>&-'),
	array('sysadmin_tools/restore_chain.sh', 'php "$OBJECTS_ENGINE"', '9>&- 8>&-'),
	array('sysadmin_tools/restore_chain.sh', '"${RUN_AS[@]}" test -r "$INDEX_FILE"', '9>&- 8>&-'),
	array('sysadmin_tools/restore_database.sh', '"$public_html" "$DB_NAME"', '9>&- 8>&-'),
	array('sysadmin_tools/reconcile_site.sh', 'apache2ctl graceful', '9>&- 8>&-'),
);

section('The call closes the lock for its child');
foreach ($calls as list($script, $needle, $closes)) {
	$lines = is_file($tools . $script) ? file($tools . $script, FILE_IGNORE_NEW_LINES) : array();
	$found = array();
	foreach ($lines as $line) {
		$code = ltrim($line);
		if ($code === '' || $code[0] === '#' || strpos($code, 'print_') === 0) { continue; }
		if (strpos($line, $needle) !== false) { $found[] = $line; }
	}
	check(count($found) === 1, $script . ': ' . $needle . ' is there, once', count($found) . ' lines hold it');
	check(count($found) === 1 && strpos($found[0], ' ' . $closes) !== false, $script . ': it closes ' . $closes, (string)($found[0] ?? ''));
}

harness_finish();
