<?php
/** @joinery-test
 * name: plugin_sync_message
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What the Plugins page says after Sync with Filesystem: green only when there
 * is nothing to fix, and a failed migration is never 'up to date'.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('adm/logic/admin_plugins_logic.php'));

$run = function (string $id, string $outcome) { return array('plugin' => 'probe', 'id' => $id, 'outcome' => $outcome); };

section('The sync\'s own words');
list($m, $type) = admin_plugins_sync_message(array());
check($type === 'success' && $m === 'Sync complete. Everything is up to date.', 'nothing to do', $type . ': ' . $m);
list($m, $type) = admin_plugins_sync_message(array('migrations_run' => array($run('a', 'applied'), $run('b', 'applied'), $run('c', 'deferred')),
	'migration_messages' => array('probe: applied a', 'probe: applied b', 'probe: deferred c to the next pass')));
check($type === 'success' && strpos($m, 'Sync complete: 2 migration(s) applied.') === 0 && strpos($m, 'deferred c') !== false,
	'only the applied migrations are counted; one waiting is named', $type . ': ' . $m);

section('A failed migration');
list($m, $type) = admin_plugins_sync_message(array('migrations_run' => array($run('a', 'failed')),
	'migration_messages' => array('probe: a failed - <no>')));
check($type === 'warning' && strpos($m, 'up to date') === false && strpos($m, 'complete') === false
	&& strpos($m, '1 migration(s) failed') !== false && strpos($m, 'a failed - &lt;no&gt;') !== false,
	'alone: yellow, counted, named, its error escaped', $type . ': ' . $m);
list($m, $type) = admin_plugins_sync_message(array('migrations_run' => array($run('a', 'applied'), $run('b', 'failed')),
	'migration_messages' => array(), 'warnings' => array('a clash')));
check($type === 'warning' && strpos($m, '1 migration(s) applied') !== false && strpos($m, 'a clash') !== false && strpos($m, '1 migration(s) failed') !== false,
	'beside one that applied and another warning: all three said', $type . ': ' . $m);

harness_finish();
