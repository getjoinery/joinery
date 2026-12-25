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
 * its files; every other status is. Where something came back, update_database
 * runs once more as the web user, for the run before it switched off that
 * plugin (plugin_files_missing_test.php) or that theme's page blocks; where
 * nothing did, it does not.
 *
 * The script runs here as it is but for the site's folder, as the test's own
 * user, for a site of the test's own whose config names the test database.
 * `psql` is the real one, `php` the real one for the config and otherwise only
 * writes down what it was asked to fetch, and root's own sign-in beside the
 * script is an empty one, so nothing on this machine is read or changed.
 *
 * Run:  php tests/integration/reconcile_upgradable_assets_test.php
 *
 * @version 1.3 - the script reads the site's tables as the site's own user, from its config
 * @version 1.2 - a package from a newer release than the site is refused and the start goes on
 * @version 1.1 - update_database runs again where a plugin or theme came back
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

$site = $scratch . '/sites';
@mkdir($site . '/zznosuchsite/public_html/plugins', 0700, true);
@mkdir($site . '/zznosuchsite/public_html/theme', 0700, true);
@mkdir($site . '/zznosuchsite/config', 0700, true);
$settings = Globalvars::get_instance();
$config = "<?php\n";
foreach (array('dbname' => $database, 'dbusername' => (string)$settings->get_setting('dbusername'), 'dbpassword' => (string)$settings->get_setting('dbpassword')) as $key => $value) {
	$config .= "\$this->settings['$key'] = " . var_export($value, true) . ";\n";
}
file_put_contents($site . '/zznosuchsite/config/Globalvars_site.php', $config);
chmod($site . '/zznosuchsite/config/Globalvars_site.php', 0600);
$moved = str_replace('PUBLIC_HTML="/var/www/html/${SITENAME}/public_html"', 'PUBLIC_HTML="' . $site . '/${SITENAME}/public_html"',
	(string)file_get_contents($tools . '/_reconcile_upgradable_assets.sh'), $places);
check($places === 1, 'the script names the site folder in one place');
file_put_contents($scratch . '/moved.sh', $moved);
copy($tools . '/_site_db.sh', $scratch . '/_site_db.sh');
copy($tools . '/_config_value.php', $scratch . '/_config_value.php');
file_put_contents($scratch . '/_pg_admin.sh', "pg_peer_converge() { return 0; }\n");
@mkdir($scratch . '/bin', 0700);
$real_psql = trim((string)shell_exec('command -v psql'));
file_put_contents($scratch . '/bin/psql', "#!/bin/bash\n"
	. 'echo "$*" >> ' . escapeshellarg($scratch . '/signed_in') . "\n"
	. "case \"\$*\" in *upgrade_source*) echo https://source.invalid; exit 0;; esac\n"
	. 'exec ' . escapeshellarg($real_psql) . " \"\$@\"\n");
$php = function (string $fetch) use ($scratch) {
	file_put_contents($scratch . '/bin/php', "#!/bin/bash\ncase \"\$1\" in *_config_value.php) exec " . escapeshellarg(PHP_BINARY) . " \"\$@\";; esac\n" . $fetch . "\n");
	chmod($scratch . '/bin/php', 0700);
};
$php('echo "$2 $3 $4" >> ' . escapeshellarg($scratch . '/asked'));
chmod($scratch . '/bin/psql', 0700);

section('A start fetches what belongs here and has no files');

exec('SITENAME=zznosuchsite PATH=' . escapeshellarg($scratch . '/bin') . ':"$PATH" bash '
	. escapeshellarg($scratch . '/moved.sh') . ' 2>&1', $out, $code);
$asked = is_file($scratch . '/asked') ? file($scratch . '/asked', FILE_IGNORE_NEW_LINES) : array();
check($code === 0 && strpos(implode("\n", $out), 'asset sync complete') !== false && $asked !== array(),
	'the script runs to its end', implode(' | ', array_slice($out, 0, 6)));
foreach (array('plugin' => $plugins, 'theme' => $themes) as $type => $statuses) {
	foreach ($statuses as $status => $fetched) {
		check(in_array("$type " . $name($status) . ' --files-only', $asked, true) === $fetched,
			"a $type whose status is " . ($status === '' ? 'empty' : $status) . ' is ' . ($fetched ? 'fetched' : 'not fetched'));
	}
}
$signed_in = (string)@file_get_contents($scratch . '/signed_in');
check($signed_in !== '' && strpos($signed_in, '-U postgres') === false, 'the site\'s tables are read as the site\'s own user, never as postgres', $signed_in);
check(!in_array('plugin ' . $name('fork') . ' --files-only', $asked, true), 'a local fork is not fetched');

check(!is_file($scratch . '/ran_as'), 'with nothing fetched, update_database is not run again', (string)@file_get_contents($scratch . '/ran_as'));

section('Where something came back, update_database runs again');

// With a fetch that puts the folder there.
file_put_contents($scratch . '/bin/runuser', "#!/bin/bash\necho \"\$*\" >> " . escapeshellarg($scratch . '/ran_as') . "\n");
chmod($scratch . '/bin/runuser', 0700);
$start = function (string $fetch, array &$out = array(), ?int &$code = null) use ($scratch, $php): string {
	$php($fetch);
	@unlink($scratch . '/ran_as');
	$out = array();
	exec('SITENAME=zznosuchsite PATH=' . escapeshellarg($scratch . '/bin') . ':"$PATH" bash ' . escapeshellarg($scratch . '/moved.sh') . ' 2>&1', $out, $code);
	return trim((string)@file_get_contents($scratch . '/ran_as'));
};
$folder = escapeshellarg($site . '/zznosuchsite/public_html');
$ran = $start('exit 1');
check($ran === '', 'not when every fetch was refused', $ran);
// One from a newer release than the site: install_extension.php says so and ends with exit 4.
$sentence = 'refused: This theme is from release 0.8.810 and this site runs 0.8.797. Update the site first, then install it.';
$said = array();
$ran = $start('echo ' . escapeshellarg($sentence) . ' >&2; exit 4', $said, $code);
check($code === 0 && $ran === '', 'nor when each is from a newer release than the site; the start goes on', "exit $code $ran");
check(in_array('[sync]   ' . $sentence, $said, true) && in_array('[sync] Did not install ' . $name('active'), $said, true),
	'and the container\'s log says why', implode(' | ', array_slice($said, 0, 4)));
$as_web_user = function (string $ran): bool {
	return substr_count($ran, "\n") === 0 && strpos($ran, '-u www-data -- env -i ') === 0 && substr($ran, -strlen('/public_html/utils/update_database.php')) === '/public_html/utils/update_database.php';
};
$ran = $start('[ "$2" = theme ] && mkdir -p ' . $folder . '/theme/"$3"; exit 0');
check($as_web_user($ran) && is_dir($site . '/zznosuchsite/public_html/theme/' . $name('active')), 'once for the themes that came back, as the web user with a clean environment', $ran);
$ran = $start('[ "$2" = plugin ] && mkdir -p ' . $folder . '/plugins/"$3"; exit 0');
check($as_web_user($ran), 'once for the plugins that came back', $ran);
$ran = $start('exit 0');
check($ran === '', 'and at the next start, with everything there, not at all', $ran);

harness_finish();
