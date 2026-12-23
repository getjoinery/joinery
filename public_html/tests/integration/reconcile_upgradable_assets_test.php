<?php
/** @joinery-test
 * name: reconcile_upgradable_assets
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [maintenance_scripts/install_tools/_reconcile_upgradable_assets.sh]
 */
/**
 * What a container's start fetches back from the upgrade source.
 *
 * _reconcile_upgradable_assets.sh fetches each registered plugin and theme that
 * takes upgrades and has no files. One an admin took off (its row says
 * uninstalled) is not among them, whatever became of the request that removes
 * its files; every other status is.
 *
 * The script runs here as it is, as the test's own user, for a site that does
 * not exist: `psql` is the real one pointed at the test database, `php` only
 * writes down what it was asked to fetch, and the sign-in helper beside the
 * script is an empty one, so nothing on this machine is read or changed.
 *
 * Run:  php tests/integration/reconcile_upgradable_assets_test.php
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$database = (string)DbConnector::get_instance()->get_db_link()->query('SELECT current_database()')->fetchColumn();
$tag = substr(bin2hex(random_bytes(4)), 0, 8);
$scratch = harness_scratch_dir('reconcile_upgradable');
$tools = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools';

// status (null: none) => fetched?
$plugins = array('active' => true, 'inactive' => true, 'error' => true, 'stale' => true, '' => true, 'uninstalled' => false);
$themes = array('active' => true, 'installed' => true, 'stale' => true, '' => true, 'uninstalled' => false);
$name = function (string $status) use ($tag) { return 'zzrec_' . $tag . '_' . ($status === '' ? 'none' : $status); };
$make = function (string $class, string $prefix, string $row_name, ?string $status, bool $upgrades = true) {
	$row = new $class(NULL);
	$row->set($prefix . '_name', $row_name);
	$row->set($prefix . '_receives_upgrades', $upgrades);
	$row->save();
	harness_register_model($class, (int)$row->key);
	// Past the model, which gives a new row a status of its own.
	$class::updateColumns((int)$row->key, array($prefix . '_status' => $status));
};
foreach (array_keys($plugins) as $status) { $make('Plugin', 'plg', $name($status), $status === '' ? null : $status); }
foreach (array_keys($themes) as $status) { $make('Theme', 'thm', $name($status), $status === '' ? null : $status); }
$make('Plugin', 'plg', $name('fork'), 'inactive', false);

copy($tools . '/_reconcile_upgradable_assets.sh', $scratch . '/_reconcile_upgradable_assets.sh');
file_put_contents($scratch . '/_pg_admin.sh', "pg_peer_converge() { return 0; }\npg_admin_auth() { return 0; }\n");
@mkdir($scratch . '/bin', 0700);
$real_psql = trim((string)shell_exec('command -v psql'));
file_put_contents($scratch . '/bin/psql', "#!/bin/bash\n"
	. "case \"\$*\" in *upgrade_source*) echo https://source.invalid; exit 0;; esac\n"
	. "args=(); for a in \"\$@\"; do [ \"\$a\" = zznosuchsite ] && a=" . escapeshellarg($database) . "; args+=(\"\$a\"); done\n"
	. 'exec ' . escapeshellarg($real_psql) . " \"\${args[@]}\"\n");
file_put_contents($scratch . '/bin/php', "#!/bin/bash\necho \"\$2 \$3 \$4\" >> " . escapeshellarg($scratch . '/asked') . "\n");
chmod($scratch . '/bin/psql', 0700);
chmod($scratch . '/bin/php', 0700);

section('A start fetches what belongs here and has no files');

exec('SITENAME=zznosuchsite PATH=' . escapeshellarg($scratch . '/bin') . ':"$PATH" bash '
	. escapeshellarg($scratch . '/_reconcile_upgradable_assets.sh') . ' 2>&1', $out, $code);
$asked = is_file($scratch . '/asked') ? file($scratch . '/asked', FILE_IGNORE_NEW_LINES) : array();
check($code === 0 && strpos(implode("\n", $out), 'asset sync complete') !== false && $asked !== array(),
	'the script runs to its end', implode(' | ', array_slice($out, 0, 6)));
foreach (array('plugin' => $plugins, 'theme' => $themes) as $type => $statuses) {
	foreach ($statuses as $status => $fetched) {
		check(in_array("$type " . $name($status) . ' --files-only', $asked, true) === $fetched,
			"a $type whose status is " . ($status === '' ? 'empty' : $status) . ' is ' . ($fetched ? 'fetched' : 'not fetched'));
	}
}
check(!in_array('plugin ' . $name('fork') . ' --files-only', $asked, true), 'a local fork is not fetched');

harness_finish();
