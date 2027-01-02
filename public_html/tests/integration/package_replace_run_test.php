<?php
/** @joinery-test
 * name: package_replace_run
 * tier: test-db
 * env: dev-only
 * slow: true
 * needs: []
 * covers: [public_html/utils/install_extension.php, public_html/includes/DeploymentHelper.php, public_html/includes/PluginManager.php, public_html/includes/ForkOriginal.php, public_html/includes/RestoredPackages.php, public_html/utils/restored_packages.php]
 */
/**
 * A plugin that has a table is replaced by an upload: the whole of
 * utils/install_extension.php --replace, files and database half.
 *
 * The copy it replaces holds the same classes and tables as the new one, so
 * the database half is done only when that copy is out of the list of plugins
 * (DeploymentHelper::setAsidePackage()). Two replacements in a row, the second
 * adding a column; then a copy step that fails, a link where the copies go,
 * and an old copy with a parse error.
 *
 * The install program runs as it is, in a stand-in site of this test's own: a
 * copy of the code folders it reads, a release key made here and one signed
 * plugin. Its database is the test database.
 *
 * Run: php tests/run.php --slow --only=tests/integration/package_replace_run_test.php
 *
 * @version 1.2 - a plugin whose fork a restore kept: Joinery's copy makes way, and either answer puts the plugin on again
 * @version 1.1 - the original a fork starts from is kept beside the plugins, and Joinery's copy as shipped, replaced
 *                by an upload, is kept as .next (fork_combine_on_deploy.md D10)
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/test_plugins.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$database = (string)$db->query('SELECT current_database()')->fetchColumn();
if (strpos($database, 'test_') !== 0) { echo "Not the test database: $database\n"; exit(1); }
const REPLACE_RUN_PLUGIN = 'zzkeptplug';

// Not under the site: the key files' owner and modes are read (PackageSignature::keyFileRefusal()).
$tmp = harness_owned_scratch_dir('replace_run');
$sh = function (string $command): string { exec($command . ' 2>&1', $out, $rc); if ($rc !== 0) { throw new RuntimeException($command . ': ' . implode(' ', $out)); } return implode("\n", $out); };

$last_event = (int)$db->query('SELECT coalesce(max(evl_event_log_id), 0) FROM evl_event_logs')->fetchColumn();
$clean = function () use ($db, $last_event) {
	$db->exec('DROP TABLE IF EXISTS zkx_kept_things CASCADE');
	foreach (array('pld_plugin_dependencies' => 'pld_plugin_name', 'plm_plugin_migrations' => 'plm_plugin_name',
			'plv_plugin_versions' => 'plv_plugin_name', 'plg_plugins' => 'plg_name') as $table => $column) {
		if ($db->query('SELECT to_regclass(' . $db->quote("public.$table") . ')')->fetchColumn()) {
			$db->prepare("DELETE FROM $table WHERE $column = ?")->execute(array(REPLACE_RUN_PLUGIN));
		}
	}
	$db->prepare("DELETE FROM evl_event_logs WHERE evl_event_log_id > ? AND evl_note LIKE '%name=' || ? || ' %'")->execute(array($last_event, REPLACE_RUN_PLUGIN));
};
$clean(); // what a run that was killed left
harness_defer($clean);

// --- the stand-in site ------------------------------------------------------
$pair = sodium_crypto_sign_keypair();
$release_key = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$site = "$tmp/site";
$tree = "$site/public_html";
$parent = "$tree/plugins";
foreach (array($parent, "$tree/theme", "$site/config", "$site/uploads/staging", "$site/cache", "$site/logs", "$tmp/work") as $dir) { mkdir($dir, 0755, true); }
foreach (array('includes', 'data', 'utils', 'migrations') as $folder) {
	$sh('cp -a ' . escapeshellarg(PathHelper::getIncludePath($folder)) . ' ' . escapeshellarg("$tree/"));
}
foreach (glob(PathHelper::getRootDir() . '/*.json') as $file) { copy($file, $tree . '/' . basename($file)); }
symlink((string)realpath(PathHelper::getSiteRoot() . '/vendor'), "$site/vendor");
file_put_contents("$site/config/Globalvars_site.php", '<?php require ' . var_export(PathHelper::getSiteRoot() . '/config/Globalvars_site.php', true) . ";\n"
	. '$this->settings["dbname"] = ' . var_export($database, true) . ";\n"
	. '$this->settings["dbusername"] = $this->settings["dbusername_test"]; $this->settings["dbpassword"] = $this->settings["dbpassword_test"];' . "\n"
	. '$this->settings["webDir"] = "stand-in.invalid"; $this->settings["root_node"] = "origin.invalid"; $this->settings["upgrade_source"] = "http://127.0.0.1:9";' . "\n"
	. '$this->settings["system_version"] = "0.8.99";' . "\n");
file_put_contents("$site/config/release_verify_keys", base64_encode($release_key['public']) . "\n");
chmod("$site/config/release_verify_keys", 0644);
file_put_contents("$tree/VERSION", "0.8.99\n");

/** The signed plugin at $version: one table, with one column more when $extra; with a parse error in a view when $broken. */
$package = function (string $version, bool $extra = false, bool $broken = false) use ($tmp, $release_key): string {
	$dir = "$tmp/build/public_html/plugins/" . REPLACE_RUN_PLUGIN;
	harness_remove_tree($dir);
	mkdir("$dir/data", 0755, true);
	mkdir("$dir/views", 0755, true);
	file_put_contents("$dir/plugin.json", json_encode(array('name' => REPLACE_RUN_PLUGIN, 'version' => $version, 'description' => 'A test plugin', 'author' => 'Test')));
	file_put_contents("$dir/views/index.php", $broken ? "<?php if (\n" : "<?php\n");
	file_put_contents("$dir/data/zz_kept_things_class.php", "<?php\nclass ZzKeptThing extends SystemBase {\n"
		. "\tpublic static \$prefix = 'zkx';\n\tpublic static \$tablename = 'zkx_kept_things';\n\tpublic static \$pkey_column = 'zkx_kept_thing_id';\n"
		. "\tpublic static \$permissions = array('read' => 10, 'write' => 10);\n"
		. "\tpublic static \$field_specifications = array(\n\t\t'zkx_kept_thing_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),\n"
		. "\t\t'zkx_name' => array('type'=>'varchar(50)'),\n" . ($extra ? "\t\t'zkx_added' => array('type'=>'varchar(50)'),\n" : '')
		. "\t\t'zkx_delete_time' => array('type'=>'timestamp(6)'),\n\t);\n}\n"
		. "class MultiZzKeptThing extends SystemMultiBase {\n\tprotected static \$model_class = 'ZzKeptThing';\n}\n");
	TreeManifestPublisher::write($dir, "$tmp/build", $release_key);
	return $dir;
};
/** An upload of $dir: [exit code, what it said]. */
$install = function (string $dir, array $args = array(), string $script = 'install_extension.php') use ($site, $tree, $tmp, $sh): array {
	$staged = "$site/uploads/staging/" . bin2hex(random_bytes(4));
	mkdir($staged, 0755);
	$sh('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg("$staged/"));
	$out = array();
	exec('TMPDIR=' . escapeshellarg("$tmp/work") . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tree/utils/$script") . ' plugin '
		. escapeshellarg("--staged=$staged/" . REPLACE_RUN_PLUGIN) . ' ' . implode(' ', $args) . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
$row = function () use ($db): array {
	$q = $db->prepare('SELECT plg_active, plg_status, plg_install_error FROM plg_plugins WHERE plg_name = ?');
	$q->execute(array(REPLACE_RUN_PLUGIN));
	return $q->fetch(PDO::FETCH_ASSOC) ?: array();
};
$has_column = function (string $column) use ($db): bool {
	$q = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_name = 'zkx_kept_things' AND column_name = ?");
	$q->execute(array($column));
	return (bool)$q->fetchColumn();
};
$version_of = function (string $dir): string { return (string)(json_decode((string)@file_get_contents("$dir/plugin.json"), true)['version'] ?? ''); };
$live = $parent . '/' . REPLACE_RUN_PLUGIN;

section('A plugin with a table is installed');
list($rc, $said) = $install($package('1.0.0'));
check($rc === 0 && $has_column('zkx_name') && ($row()['plg_status'] ?? '') === 'inactive', 'installed, with its table', "exit $rc\n$said");
$db->exec("INSERT INTO zkx_kept_things (zkx_name) VALUES ('a row')");
$db->exec("UPDATE plg_plugins SET plg_status = 'active', plg_active = 1 WHERE plg_name = '" . REPLACE_RUN_PLUGIN . "'");

section('It is replaced by an upload, twice');
foreach (array('1.0.1' => false, '1.0.2' => true) as $version => $extra) {
	sleep(1); // a kept copy is named by the second
	list($rc, $said) = $install($package($version, $extra), array('--replace'));
	// plg_active is what says a plugin runs (Plugin::is_active()).
	check($rc === 0 && ($row()['plg_install_error'] ?? null) === null && ($row()['plg_status'] ?? 'error') !== 'error' && (int)($row()['plg_active'] ?? 0) === 1,
		"$version: the database half is done and the plugin is still on", "exit $rc " . json_encode($row()) . "\n$said");
	check($version_of($live) === $version, "$version: its files are live");
}
check($has_column('zkx_added'), 'the column the new version adds is made');
check((int)$db->query('SELECT count(*) FROM zkx_kept_things')->fetchColumn() === 1, 'the plugin\'s own rows are kept');
$kept = glob("$parent/.replaced/*") ?: array();
check(count($kept) === 1 && $version_of($kept[0]) === '1.0.1' && glob("$parent/*") === array($live),
	'one kept copy, the last one replaced, and nothing beside the plugin', json_encode(glob("$parent/{,.replaced/}*", GLOB_BRACE)));
// The original the fork starts from (ForkOriginal): by the new copy's own
// list, gathered from the copy just replaced and then from the new copy, so
// every file the upload left as shipped is kept. The replaced copy was a
// fork, so nothing becomes .next.
$original = "$parent/" . PackageSignature::ORIGINAL_DIR . '/' . REPLACE_RUN_PLUGIN;
check(is_dir("$original.start") && !is_link("$original.start")
	&& file_get_contents("$original.start/" . PackageSignature::MANIFEST_NAME) === file_get_contents("$live/" . PackageSignature::MANIFEST_NAME)
	&& is_file("$original.start/views/index.php") && is_file("$original.start/data/zz_kept_things_class.php")
	&& ForkOriginal::whole($parent, REPLACE_RUN_PLUGIN, ForkOriginal::START),
	'the original the fork starts from is kept beside the plugins: the new copy\'s list, and every file the upload left as shipped',
	json_encode(glob("$original.start/{,*/}*", GLOB_BRACE)) . "\n$said");
check(!file_exists("$original.next") && strpos($said, 'local fork: the original it started from is kept at plugins/' . PackageSignature::ORIGINAL_DIR . '/' . REPLACE_RUN_PLUGIN . '.start') !== false
	&& strpos($said, "Joinery's copy that was installed") === false,
	'the replaced copy was a fork, so nothing is kept as Joinery\'s copy, and the transcript says what was kept', $said);

section('A kept theme copy is no theme');
mkdir("$tree/theme/.replaced/zzkepttheme.20260101000000", 0755, true);
file_put_contents("$tree/theme/.replaced/zzkepttheme.20260101000000/theme.json", '{"name":"zzkepttheme"}');
mkdir("$tree/theme/zzlivetheme", 0755);
file_put_contents("$tree/theme/zzlivetheme/theme.json", '{"name":"zzlivetheme"}');
file_put_contents("$tree/utils/zz_list_themes.php", "<?php\nrequire_once(__DIR__ . '/../includes/PathHelper.php');\n"
	. "\$on_disk = array_filter(Theme::get_all_themes_with_status(), function (\$t) { return !empty(\$t['directory_exists']); });\n"
	. "echo 'THEMES=' . json_encode(array_values(array_column(\$on_disk, 'name'))) . \"\\n\";\n");
$listed = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tree/utils/zz_list_themes.php") . ' 2>&1');
check(strpos($listed, 'THEMES=["zzlivetheme"]') !== false, 'the list of themes holds the live one alone', substr($listed, 0, 400));

section('When the new files do not land, the old ones are back');
sleep(1);
$cut = str_replace('$copied = install_extension_copy_tree($dir, $target);', '$copied = install_extension_copy_tree($dir, $target) && false;',
	(string)file_get_contents("$tree/utils/install_extension.php"), $cuts);
file_put_contents("$tree/utils/install_extension_cut.php", $cut);
list($rc, $said) = $install($package('1.0.3', true), array('--replace'), 'install_extension_cut.php');
check($cuts === 1 && $rc === 1 && $version_of($live) === '1.0.2', 'the version that was live is live again', "exit $rc\n$said");
check(file_get_contents("$original.start/" . PackageSignature::MANIFEST_NAME) === file_get_contents("$live/" . PackageSignature::MANIFEST_NAME),
	'and the kept original is still that version\'s');

section('A link where the copies go is not followed');
harness_remove_tree("$parent/.replaced");
mkdir("$tmp/elsewhere", 0755);
symlink("$tmp/elsewhere", "$parent/.replaced");
list($rc, $said) = $install($package('1.0.4', true), array('--replace'));
check($rc === 1 && $version_of($live) === '1.0.2' && glob("$tmp/elsewhere/*") === array(), 'the replacement is refused and nothing moved', "exit $rc\n$said");
unlink("$parent/.replaced");

section('A replaced copy with a parse error does not fail the check a deploy ends with');
sleep(1);
list($rc_broken, $said) = $install($package('1.0.5', true, true), array('--replace'));
sleep(1);
list($rc_fixed, $said_fixed) = $install($package('1.0.6', true), array('--replace'));
$kept = glob("$parent/.replaced/*") ?: array();
check($rc_broken === 0 && $rc_fixed === 0 && count($kept) === 1 && $version_of($kept[0]) === '1.0.5', 'the broken version is the kept copy', "exit $rc_broken, $rc_fixed\n$said_fixed");
mkdir("$tree/tests/lib", 0755, true);
mkdir("$tree/tests/deploy", 0755);
$sh('cp -a ' . escapeshellarg(PathHelper::getIncludePath('tests/lib')) . '/. ' . escapeshellarg("$tree/tests/lib/"));
copy(PathHelper::getIncludePath('tests/deploy/syntax_sweep_test.php'), "$tree/tests/deploy/syntax_sweep_test.php");
$sweep = function () use ($tree): array {
	$out = array();
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tree/tests/deploy/syntax_sweep_test.php") . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
list($rc, $said) = $sweep();
check($rc === 0, 'the sweep passes with the broken copy kept', "exit $rc\n" . substr($said, -600));
file_put_contents("$live/views/index.php", "<?php if (\n");
list($rc, $said) = $sweep();
check($rc !== 0 && strpos($said, REPLACE_RUN_PLUGIN . '/views/index.php') !== false, 'the same error in the live plugin still fails it', "exit $rc\n" . substr($said, -600));

section('Joinery\'s copy as shipped, replaced by an upload, is kept as .next');
// The live copy put back to the bytes that were signed: what a deploy leaves
// of a package that takes updates.
$shipped = $package('1.0.6', true);
$sh('cp -a ' . escapeshellarg($shipped) . '/. ' . escapeshellarg("$live/"));
@unlink("$live/" . ForkRecord::FILE_NAME);
harness_remove_tree("$parent/" . PackageSignature::ORIGINAL_DIR);
clearstatcache();
$shipped_list = (string)file_get_contents("$live/" . PackageSignature::MANIFEST_NAME);
check(PackageSignature::verify($live, "$site/config/release_verify_keys")->signed(), 'the live copy is Joinery\'s as shipped',
	PackageSignature::verify($live, "$site/config/release_verify_keys")->line());
sleep(1);
list($rc, $said) = $install($package('1.0.7', true), array('--replace'));
clearstatcache();
check($rc === 0 && $version_of($live) === '1.0.7', 'it is replaced by an upload', "exit $rc\n$said");
check(is_dir("$original.next") && file_get_contents("$original.next/" . PackageSignature::MANIFEST_NAME) === $shipped_list
	&& $version_of("$original.next") === '1.0.6' && PackageSignature::verify("$original.next", "$site/config/release_verify_keys", array('name' => REPLACE_RUN_PLUGIN))->signed(),
	'Joinery\'s copy is kept whole as .next, and verifies as the package it is', "exit $rc\n$said");
check(file_get_contents("$original.start/" . PackageSignature::MANIFEST_NAME) === file_get_contents("$live/" . PackageSignature::MANIFEST_NAME)
	&& is_file("$original.start/views/index.php") && is_file("$original.start/data/zz_kept_things_class.php") && is_file("$original.start/plugin.json")
	&& ForkOriginal::whole($parent, REPLACE_RUN_PLUGIN, ForkOriginal::START),
	'and the fork\'s starting copy carries the new list, whole: the files the two releases share, and the rest from the new copy', json_encode(glob("$original.start/{,*/}*", GLOB_BRACE)));
check(strpos($said, "local fork: Joinery's copy that was installed is kept at plugins/" . PackageSignature::ORIGINAL_DIR . '/' . REPLACE_RUN_PLUGIN . '.next') !== false,
	'the transcript says so', $said);
// A kept original is a second copy of a package, which nothing loads: the sweep passes over it.
list($rc_clean, $said_clean) = $sweep();
file_put_contents("$original.next/views/index.php", "<?php if (\n");
list($rc, $said) = $sweep();
check($rc_clean === 0 && $rc === 0, 'a parse error in a kept original does not fail the check a deploy ends with', "exit $rc_clean, $rc\n" . substr($said, -600));

// ---------------------------------------------------------------------------
section('After a restore the backup\'s fork waits, and either answer puts the plugin on again');
// A restored database, this server's own code, and a fork in the backup
// (RestoredPackages). The stand-in site has the code of every other plugin the
// test database knows, so that a sync finds nothing of theirs missing.
harness_remove_tree("$parent/.replaced");
$sh('cd ' . escapeshellarg(PathHelper::getAbsolutePath('plugins')) . ' && tar --exclude=vendor --exclude=tests --exclude=assets --exclude=docs --exclude=agent_dist --exclude=.original --exclude=.replaced -cf ' . escapeshellarg("$tmp/plugins.tar") . ' . && tar -C ' . escapeshellarg($parent) . ' -xf ' . escapeshellarg("$tmp/plugins.tar"));
$others = function () use ($db): array {
	$q = $db->prepare("SELECT plg_name || ' ' || coalesce(plg_active, 0) FROM plg_plugins WHERE plg_name <> ? ORDER BY 1");
	$q->execute(array(REPLACE_RUN_PLUGIN));
	return $q->fetchAll(PDO::FETCH_COLUMN);
};
$others_before = $others();
$waits = "$site/uploads/restored_packages/plugin/" . REPLACE_RUN_PLUGIN;
$php = function (string $script, string ...$args) use ($tree, $tmp): array {
	$out = array();
	exec('TMPDIR=' . escapeshellarg("$tmp/work") . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$tree/utils/$script") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
file_put_contents("$tree/utils/zz_sync.php", "<?php\nrequire_once(__DIR__ . '/../includes/PathHelper.php');\nPluginManager::getInstance()->sync();\n");
$state = function () use ($db): string {
	$q = $db->prepare("SELECT CASE WHEN plg_active = 1 THEN 'on' ELSE 'off' END || CASE WHEN plg_receives_upgrades THEN ', updates' ELSE ', no updates' END FROM plg_plugins WHERE plg_name = ?");
	$q->execute(array(REPLACE_RUN_PLUGIN));
	return (string)$q->fetchColumn();
};
/** As it is once a restore has loaded the database: on, Joinery's 1.0.8 here as shipped, a changed 1.0.7 kept from the backup. */
$restored = function () use ($package, $sh, $parent, $live, $waits, $db) {
	harness_remove_tree("$parent/" . PackageSignature::ORIGINAL_DIR);
	harness_remove_tree($live);
	harness_remove_tree(dirname($waits));
	mkdir(dirname($waits), 0755, true);
	$sh('cp -a ' . escapeshellarg($package('1.0.7', true)) . ' ' . escapeshellarg($waits));
	file_put_contents("$waits/views/index.php", "<?php // the owner's\n");
	file_put_contents("$waits/plugin.json", json_encode(array('receives_upgrades' => false) + json_decode((string)file_get_contents("$waits/plugin.json"), true)));
	$sh('cp -a ' . escapeshellarg($package('1.0.8', true)) . ' ' . escapeshellarg($live));
	$db->prepare("UPDATE plg_plugins SET plg_active = 1, plg_status = 'active', plg_receives_upgrades = true, plg_metadata = NULL WHERE plg_name = ?")->execute(array(REPLACE_RUN_PLUGIN));
	clearstatcache();
};
$restored();
list($rc, $said) = $php('restored_packages.php', '--step-out', 'plugin:' . REPLACE_RUN_PLUGIN);
clearstatcache();
check($rc === 0 && !file_exists($live) && $version_of("$original.next") === '1.0.8', 'Joinery\'s copy makes way, and is kept as the copy the fork has not taken', "exit $rc\n$said");
list($rc, $said) = $php('restored_packages.php', '--say');
check($rc === 1 && strpos($said, 'NOT FINISHED: plugin ' . REPLACE_RUN_PLUGIN . ' is on') !== false, 'while the plugin is on with no files the restore is not finished, and says so', "exit $rc\n$said");
list(, $synced) = $php('zz_sync.php');
list($rc_hold, $said_hold) = $php('restored_packages.php', '--hold');
list($rc, $said) = $php('restored_packages.php', '--say');
check($rc_hold === 0 && $state() === 'off, no updates', 'once synced it is off, and no upgrade fetches Joinery\'s copy', $state() . "\n$synced\n$said_hold");
check($rc === 0 && strpos($said, 'WAITING: plugin ' . REPLACE_RUN_PLUGIN . ' 1.0.7 from the backup is kept and is off until you answer') !== false, 'and what waits is said', "exit $rc\n$said");

// Use Joinery's version: the upgrade source does not answer, and is not asked.
file_put_contents("$waits.shipped", '');
list($rc, $said) = $php('install_extension.php', 'plugin', REPLACE_RUN_PLUGIN);
clearstatcache();
check($rc === 0 && $version_of($live) === '1.0.8' && !file_exists("$original.next"), 'Joinery\'s version comes from the copy kept here', "exit $rc\n$said");
check($state() === 'on, updates', 'the plugin is on again and takes updates', $state() . "\n$said");
check(!file_exists($waits) && !file_exists("$waits.shipped"), 'and the backup\'s copy is gone');

// Put back: as an upload, with the owner's yes.
$restored();
$php('restored_packages.php', '--step-out', 'plugin:' . REPLACE_RUN_PLUGIN);
$php('zz_sync.php');
$php('restored_packages.php', '--hold');
list($rc, $said) = $install($waits);
clearstatcache();
check($rc === 3 && !file_exists($live) && is_dir($waits), 'without the owner\'s yes the changed copy is refused and goes on waiting', "exit $rc\n$said");
list($rc, $said) = $install($waits, array('--acknowledged'));
clearstatcache();
check($rc === 0 && $version_of($live) === '1.0.7' && file_get_contents("$live/views/index.php") === "<?php // the owner's\n" && $state() === 'on, no updates',
	'with it the fork is back, on, and a local fork', "exit $rc " . $state() . "\n$said");
check(!file_exists($waits) && $version_of("$original.next") === '1.0.8', 'nothing waits, and Joinery\'s copy is still kept beside it');

// Joinery's copy changed since it stepped out is not Joinery's.
$restored();
$php('restored_packages.php', '--step-out', 'plugin:' . REPLACE_RUN_PLUGIN);
file_put_contents("$original.next/views/index.php", "<?php // changed\n");
list($rc, $said) = $php('install_extension.php', 'plugin', REPLACE_RUN_PLUGIN);
clearstatcache();
check($rc !== 0 && !file_exists($live), 'a kept copy somebody changed is not put back', "exit $rc\n$said");
check((int)$db->query('SELECT count(*) FROM zkx_kept_things')->fetchColumn() === 1, 'through all of it the plugin\'s rows are kept');
check($others() === $others_before, 'and no other plugin was touched', json_encode(array_merge(array_diff($others(), $others_before), array_diff($others_before, $others()))));

harness_finish();
