<?php
/** @joinery-test
 * name: plugin_uninstall
 * tier: test-db
 * slow: true
 * alone: true
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/PluginRemoval.php, public_html/includes/PluginManager.php, public_html/logic/plugin_remover_run_logic.php, public_html/adm/admin_plugins.php, public_html/adm/logic/admin_plugins_logic.php, public_html/includes/VaultHealth.php]
 */
/**
 * PluginManager::uninstall() on a read-only tree (specs/post_release_fleet_defects.md B1).
 *
 * The web side cannot delete plugins/<name>, so uninstall keeps the row as the
 * record (`uninstalled`, stamped) and queues a `remove_plugin` root request
 * that the host timer carries out. What this pins, against a fixture plugin
 * written under plugins/ for the run and removed after it:
 *   - uninstall leaves the row `uninstalled` with the stamp set, the directory
 *     untouched, the tables dropped, and exactly one queued remove_plugin request
 *   - an is_system plugin is refused and queues nothing
 *   - sync() after uninstall adds no row and changes no status; the stale marker
 *     leaves the row alone too
 *   - activating an uninstalled plugin is refused
 *   - install after uninstall clears the stamp and the request record
 *   - the installed-plugin lists leave the row out
 *   - the app credentials of the purposes it declares (appAccess) are deleted,
 *     live and revoked alike; another purpose's, and a purpose an active
 *     plugin still declares, are kept
 *   - the Plugins page shows a removal request's transcript, and offers a
 *     removal that failed again; the fresh request carries the install id root
 *     holds it to (utils/root_request.php, run here as the test's own user)
 *   - files put back after a finished removal are offered Install, never
 *     removal, once root no longer keeps the request's outcome too
 *   - the vault health row names an unsigned plugin only while its files are here
 *   - the Plugins page asks before it switches a plugin off, for every plugin
 *   - a plugin whose files name another plugin's tables, settings and app
 *     credentials (a renamed copy, refused at install) takes none of them along
 *     when it is uninstalled, wherever the other's folder is; the other is
 *     still uninstalled whole while the copy lies there; and when it cannot be
 *     told whose they are, nothing goes
 *
 * Writes go to the test database; the fixture directory and the request file
 * are removed by the test itself.
 *
 * Run:  php tests/functional/plugins/plugin_uninstall_test.php
 *
 * @version 1.9 - uninstalling a copy of a plugin leaves what is the plugin's
 * @version 1.8 - Deactivate asks first
 * @version 1.7 - a finished removal is remembered past root's outcome, seen by the page or by a sync
 * @version 1.6 - a failed removal is asked for again from the page, its transcript shows, and an uninstalled plugin's
 *                record is not named as unsigned code
 * @version 1.5 - a removal request carries the install id (spec plugin_install_identity A10)
 * @version 1.4 - the queue is where RootState says (specs/shell_command_audit.md D1)
 * @version 1.3 - a plugin with a host_remover queues run_plugin_remover, one request for the remover and the files (specs/plugin_host_removal.md WP5)
 * @version 1.2 - uninstall deletes the plugin's app credentials
 * @version 1.1 - fixture plugins are written with the tree's modes (755/644), not group-writable
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/test_plugins.php');
require_once(__DIR__ . '/../../lib/page.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$site_root = PathHelper::getSiteRoot();
// The folder the harness stands in for root's queue: the real one is carried out by root within the minute.
$queue_dir = (string)RootRequest::$queue_stand_in;

$NAME = 'zzuninstallfix';
$SYS  = 'zzuninstallsys';
$APPS = 'zzuninstallapps';
$REM  = 'zzuninstallrem';
$ORIG = 'zzuninstallorig';
$COPY = 'zzuninstallcopy';
$PLAIN = 'zzuninstallplain';
$TABLE = 'zuf_fixture_rows';

/**
 * Write a fixture plugin under plugins/, with the modes the rest of the tree
 * has (directories 755, files 644). It sits in the live code tree while this
 * test runs, and a group-writable directory there is what the publish gate
 * (read_only_tree) refuses: a publish that ran beside this test was refused.
 */
$write_plugin = function (string $name, array $manifest_extra = array(), bool $with_table = true) use ($TABLE) {
    $dir = PathHelper::getIncludePath('plugins/' . $name);
    @mkdir($dir . '/data', 0755, true);
    @chmod($dir, 0755);
    @chmod($dir . '/data', 0755);
    $manifest = array_merge(array(
        'name' => 'Uninstall fixture ' . $name,
        'version' => '1.0.0',
        'description' => 'Harness fixture; safe to delete',
    ), $manifest_extra);
    file_put_contents($dir . '/plugin.json', json_encode($manifest, JSON_PRETTY_PRINT));
    if ($with_table) {
        $class = 'ZufFixtureRow' . ucfirst($name);
        file_put_contents($dir . '/data/' . $name . '_rows_class.php', "<?php\n"
            . "class $class extends SystemBase {\n"
            . "\tpublic static \$prefix = 'zuf';\n"
            . "\tpublic static \$tablename = '$TABLE';\n"
            . "\tpublic static \$pkey_column = 'zuf_row_id';\n"
            . "\tpublic static \$field_specifications = array(\n"
            . "\t\t'zuf_row_id' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),\n"
            . "\t\t'zuf_label' => array('type'=>'varchar(64)'),\n"
            . "\t);\n"
            . "}\n");
    }
    foreach (glob($dir . '/{,data/}*', GLOB_BRACE) as $path) {
        if (is_file($path)) { @chmod($path, 0644); }
    }
    return $dir;
};
$rm_tree = function (string $dir) {
    if (!is_dir($dir)) { return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $p) {
        $p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname());
    }
    @rmdir($dir);
};
// The queued requests of one removal kind for a plugin: remove_plugin carries
// {name}, run_plugin_remover carries {plugin}.
$queued_removals = function (string $name = '', string $kind = 'remove_plugin') use ($queue_dir, $NAME) {
    $name = $name !== '' ? $name : $NAME;
    $field = $kind === 'run_plugin_remover' ? 'plugin' : 'name';
    $ids = array();
    foreach (glob($queue_dir . '/*.json') ?: array() as $f) {
        $r = json_decode((string)file_get_contents($f), true);
        if (is_array($r) && ($r['kind'] ?? '') === $kind && ($r['args'][$field] ?? '') === $name) {
            $ids[] = basename($f, '.json');
        }
    }
    return $ids;
};
$drop_queued = function () use ($queue_dir, $queued_removals, $APPS, $REM) {
    // The dev host timer would otherwise pick a fixture request up: root reads
    // the LIVE database, finds no row, and records a failed request.
    foreach (array_merge($queued_removals(), $queued_removals($APPS), $queued_removals($REM), $queued_removals($REM, 'run_plugin_remover')) as $id) {
        @unlink($queue_dir . '/' . $id . '.json');
    }
};
$table_exists = function () use ($db, $TABLE) {
    return (bool)$db->query("SELECT to_regclass('" . $TABLE . "') IS NOT NULL")->fetchColumn();
};
$row_count = function (string $name) use ($db) {
    $q = $db->prepare('SELECT COUNT(*) FROM plg_plugins WHERE plg_name = ?');
    $q->execute(array($name));
    return (int)$q->fetchColumn();
};
$throws = function (callable $fn) {
    try { $fn(); return ''; } catch (Exception $e) { return $e->getMessage() ?: '(empty)'; }
};

// Nothing of an earlier run may be lying about.
foreach (array($NAME, $SYS, $APPS, $REM, $ORIG, $COPY, $PLAIN) as $n) {
    $rm_tree(PathHelper::getIncludePath('plugins/' . $n));
    $db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($n));
}
$db->exec("DROP TABLE IF EXISTS $TABLE CASCADE");
$drop_queued();

harness_defer(function () use ($rm_tree, $db, $NAME, $SYS, $APPS, $REM, $ORIG, $COPY, $PLAIN, $TABLE, $drop_queued) {
    AppAccess::setDeclarationsForTests(null);
    foreach (array($NAME, $SYS, $APPS, $REM, $ORIG, $COPY, $PLAIN) as $n) {
        $rm_tree(PathHelper::getIncludePath('plugins/' . $n));
        $db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($n));
    }
    $db->exec("DROP TABLE IF EXISTS $TABLE CASCADE");
    $db->exec("DELETE FROM del_deletion_rules WHERE del_target_table = '$TABLE'");
    $db->exec("DELETE FROM stg_settings WHERE stg_name = 'zuf_fixture_key'");
    $drop_queued();
});

// ---------------------------------------------------------------------------
section('Install the fixture');

$dir = $write_plugin($NAME);
$manager->install($NAME, false);
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin !== null && $plugin->get('plg_status') === 'inactive', 'the fixture installs inactive');
check($table_exists(), 'and its table exists');
check($plugin->get('plg_uninstalled_time') === null, 'with no uninstalled stamp');

// ---------------------------------------------------------------------------
section('Uninstall keeps the row, drops the data, leaves the files to root');

$request_id = $manager->uninstall($NAME, 4500);
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin !== null, 'the row is still there');
check($plugin->is_uninstalled() && $plugin->get('plg_status') === Plugin::STATUS_UNINSTALLED, 'in the uninstalled state');
check($plugin->get('plg_uninstalled_time') !== null, 'with the stamp set', (string)$plugin->get('plg_uninstalled_time'));
check((int)$plugin->get('plg_active') === 0, 'and the active flag cleared');
check(!$table_exists(), 'the table is dropped');
check(is_dir($dir) && is_file($dir . '/plugin.json'), 'the directory is untouched (root removes it)');
$queued = $queued_removals();
check(count($queued) === 1, 'exactly one remove_plugin request is queued', implode(',', $queued));
check($request_id !== '' && $queued === array($request_id), 'and uninstall() returned its id');
check($plugin->get_remove_request_id() === $request_id, 'the row records the request id');
$body = json_decode((string)file_get_contents($queue_dir . '/' . $request_id . '.json'), true);
check(($body['args'] ?? null) === array('name' => $NAME, 'install_id' => (string)$plugin->get('plg_install_id'))
    && preg_match('/^[0-9a-f]{32}$/', (string)$plugin->get('plg_install_id')) && ($body['requested_by'] ?? 0) === 4500,
    'the request carries the name, the install id and who asked, nothing else', json_encode($body['args'] ?? null));
check(!$plugin->is_active(), 'is_active() is false');
check($queued_removals($NAME, 'run_plugin_remover') === array(), 'a plugin with no host_remover queues no run_plugin_remover request');
$drop_queued();

// ---------------------------------------------------------------------------
section('A plugin that declares a host_remover queues run_plugin_remover instead (specs/plugin_host_removal.md D6)');

// One request, not two: the remover runs and then the files go, in that order,
// which two requests submitted in the same second could not promise.
$rem_dir = $write_plugin($REM, array('host_remover' => 'provisioning/remove.sh'), false);
@mkdir($rem_dir . '/provisioning', 0755);
file_put_contents($rem_dir . '/provisioning/remove.sh', "#!/bin/bash\nexit 0\n");
@chmod($rem_dir . '/provisioning/remove.sh', 0644);
check(PluginRemoval::declared_remover($REM, PathHelper::getIncludePath('plugins')) === 'provisioning/remove.sh',
    'PluginRemoval::declared_remover() reads the manifest');
check(PluginRemoval::declared_remover($NAME, PathHelper::getIncludePath('plugins')) === '',
    'and answers nothing for a plugin that declares none');
$manager->install($REM, false);
$rem_request = $manager->uninstall($REM, 4500);
$rem_plugin = Plugin::get_by_plugin_name($REM);
check($rem_plugin !== null && $rem_plugin->is_uninstalled(), 'the row says uninstalled');
check($queued_removals($REM, 'remove_plugin') === array(), 'no remove_plugin request is queued for it');
$rem_queued = $queued_removals($REM, 'run_plugin_remover');
check($rem_queued === array($rem_request) && $rem_request !== '', 'exactly one run_plugin_remover request is, and uninstall() returned its id', implode(',', $rem_queued));
check($rem_plugin->get_remove_request_id() === $rem_request, 'the row records that id (one id, whichever kind)');
$rem_body = json_decode((string)file_get_contents($queue_dir . '/' . $rem_request . '.json'), true);
check(($rem_body['args'] ?? null) === array('plugin' => $REM, 'install_id' => (string)$rem_plugin->get('plg_install_id'))
    && ($rem_body['requested_by'] ?? 0) === 4500,
    'the request carries the plugin name, the install id and who asked, nothing else', json_encode($rem_body['args'] ?? null));
check(is_dir($rem_dir), 'the directory is untouched (root runs the remover, then removes it)');
$drop_queued();

// ---------------------------------------------------------------------------
section('Installed-plugin lists leave the record out');

$listed = MultiPlugin::get_all_plugins_with_status();
$entry = null;
foreach ($listed as $e) { if ($e['name'] === $NAME) { $entry = $e; } }
check($entry !== null && $entry['directory_exists'] && $entry['plugin']->is_uninstalled(),
    'the plugins page still lists it, as uninstalled, while the directory exists');
check(strpos($entry['status_badge'], 'Uninstalled') !== false, 'with an Uninstalled badge', $entry['status_badge']);
check(in_array($NAME, MarketplaceClient::local_names('plugin'), true),
    'the marketplace counts it present while its directory is still on disk');

$version_handler = PathHelper::getIncludePath('includes/management_api/version_handler.php');
require_once($version_handler);
$versions = version_handler(array());
check(!array_key_exists($NAME, $versions['plugin_versions']), 'the management API lists no version for it');

$refused = $throws(function () use ($manager, $NAME) { $manager->activate($NAME); });
check(strpos($refused, 'uninstalled') !== false, 'activating it is refused', $refused);

// ---------------------------------------------------------------------------
section('sync() after uninstall adds nothing and changes nothing');

$before = $row_count($NAME);
$base_sync = new ReflectionMethod('AbstractExtensionManager', 'sync');
$result = $base_sync->invoke($manager, array());
check(!in_array($NAME, $result['added'], true), 'the directory still on disk registers no new row');
check($row_count($NAME) === $before && $before === 1, 'one row, as before');
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->is_uninstalled(), 'and its status is unchanged');
check($plugin->get_remove_request_id() === $request_id, 'the metadata refresh kept the request record');

$mark = new ReflectionMethod('AbstractExtensionManager', 'markStaleAgainstManifest');
$mark->invoke($manager, array('some_other_plugin'));
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->is_uninstalled(), 'the stale marker leaves an uninstalled row alone');

// Once the directory is gone the row is the record.
$rm_tree($dir);
$result = $base_sync->invoke($manager, array());
check($row_count($NAME) === 1 && Plugin::get_by_plugin_name($NAME)->is_uninstalled(),
    'with the directory gone, sync has nothing to do and the record stays');
check(!in_array($NAME, MarketplaceClient::local_names('plugin'), true),
    'the marketplace no longer counts it present');
$listed = MultiPlugin::get_all_plugins_with_status();
$entry = null;
foreach ($listed as $e) { if ($e['name'] === $NAME) { $entry = $e; } }
check($entry !== null && !$entry['directory_exists'] && strpos($entry['status_badge'], 'Uninstalled') !== false
    && strpos($entry['status_badge'], 'Missing') === false,
    'the plugins page shows the record as Uninstalled, not Missing', $entry['status_badge'] ?? '(absent)');

// ---------------------------------------------------------------------------
section('Install after uninstall clears the record');

$write_plugin($NAME);
$manager->install($NAME, false);
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->get('plg_status') === 'inactive', 'the row is inactive again');
check($plugin->get('plg_uninstalled_time') === null, 'the stamp is cleared');
check($plugin->get_remove_request_id() === '', 'and so is the request record');
check($table_exists(), 'the table is back');
check($row_count($NAME) === 1, 'still one row');

// Uninstall once more with the directory already gone: nothing to queue.
$manager->uninstall($NAME);
$drop_queued();
$rm_tree(PathHelper::getIncludePath('plugins/' . $NAME));
$second = $manager->uninstall($NAME);
check($second === '' && $queued_removals() === array(), 'uninstalling with no directory queues no request');

// ---------------------------------------------------------------------------
section('An is_system plugin cannot be uninstalled');

$sys_dir = $write_plugin($SYS, array('is_system' => true), false);
$manager->install($SYS, false);
$sys = Plugin::get_by_plugin_name($SYS);
check($sys !== null && (bool)$sys->get('plg_is_system'), 'the fixture installs with plg_is_system from its manifest');
$before_queue = count(glob($queue_dir . '/*.json') ?: array());
$refused = $throws(function () use ($manager, $SYS) { $manager->uninstall($SYS); });
check(strpos($refused, 'is_system') !== false, 'uninstall is refused naming is_system', $refused);
$sys = Plugin::get_by_plugin_name($SYS);
check($sys->get('plg_status') === 'inactive' && $sys->get('plg_uninstalled_time') === null, 'the row is untouched');
check(count(glob($queue_dir . '/*.json') ?: array()) === $before_queue, 'and nothing was queued');
check(is_dir($sys_dir), 'the directory is untouched');

// The row flag alone is enough, even with a manifest that no longer says so.
file_put_contents($sys_dir . '/plugin.json', json_encode(array('name' => 'Sys', 'version' => '1.0.0')));
$refused = $throws(function () use ($manager, $SYS) { $manager->uninstall($SYS); });
check(strpos($refused, 'is_system') !== false, 'a row flagged is_system is refused whatever the manifest says now', $refused);

// ---------------------------------------------------------------------------
section('Uninstall deletes the app credentials of the purposes it declares');

$PURPOSE = 'zzfixapps';
$OTHER = 'zzotherapps';
$write_plugin($APPS, array('appAccess' => array($PURPOSE => array('label' => 'Fixture apps'))), false);
$person = make_user('uninstall_apps');
$mint = function (string $purpose, string $device) use ($person) {
    return ApiKey::CreateAppPassword((int)$person->key, $purpose, $device)['api_key'];
};
$exists = function ($key) use ($db) {
    $q = $db->prepare('SELECT COUNT(*) FROM apk_api_keys WHERE apk_api_key_id = ?');
    $q->execute(array((int)$key->key));
    return (int)$q->fetchColumn() === 1;
};
// Standing in for the fixture's declaration while it would be active, and for
// another plugin's purpose.
AppAccess::setDeclarationsForTests(array(
    $APPS => array($PURPOSE => array('label' => 'Fixture apps')),
    'zzotherplugin' => array($OTHER => array('label' => 'Other apps')),
));
$live = $mint($PURPOSE, 'Laptop');
$revoked = $mint($PURPOSE, 'Old phone');
$revoked->soft_delete();
$other = $mint($OTHER, 'Tablet');

$manager->install($APPS, false);
AppAccess::setDeclarationsForTests(array('zzotherplugin' => array($OTHER => array('label' => 'Other apps'))));
$manager->uninstall($APPS);
check(!$exists($live), 'a live app password of its purpose is deleted');
check(!$exists($revoked), 'and a revoked one');
check($exists($other), 'another purpose\'s app password is kept');

// A purpose an active plugin still declares is not this plugin's to sweep.
$manager->install($APPS, false);
$kept = $mint($OTHER, 'Desk');
$write_plugin($APPS, array('appAccess' => array($OTHER => array('label' => 'Other apps'))), false);
$manager->uninstall($APPS);
check($exists($kept) && $exists($other), 'a purpose an active plugin declares keeps its app passwords');
AppAccess::setDeclarationsForTests(null);
$drop_queued();

// ---------------------------------------------------------------------------
section('A removal that failed is asked for again from the page');

// Root's whole folder is a scratch one here, so a request can be moved to where
// the runner would leave it.
$root = harness_scratch_dir('plugin_uninstall');
foreach (array('running', 'done', 'failed') as $state) { @mkdir($root . '/root_request_outcomes/' . $state, 0770, true); }
$stand_in = RootRequest::$queue_stand_in;
RootState::$override = $root;
RootRequest::$queue_stand_in = null;
harness_defer(function () use ($stand_in) { RootState::$override = null; RootRequest::$queue_stand_in = $stand_in; });

$in_child = '$db = DbConnector::get_instance(); $db->set_test_mode(); RootState::$override = ' . var_export($root, true) . ';';
$waiting = function () use ($root) {
    return array_map(function ($f) { return basename($f, '.json'); }, glob($root . '/root_requests/*.json') ?: array());
};
$body_of = function (string $id) use ($root) { return json_decode((string)@file_get_contents("$root/root_requests/$id.json"), true) ?: array(); };
$end = function (string $id, string $state, string $from = 'root_requests') use ($root) {
    rename("$root/$from/$id.json", "$root/root_request_outcomes/$state/$id.json");
    if ($state !== 'running') { file_put_contents("$root/root_request_outcomes/$state/$id.exit", $state === 'done' ? "0\n" : "1\n"); }
};
// The dispatcher root runs, for one waiting request, in a process of its own.
$carry_out = function (string $id) use ($in_child, $end) {
    $end($id, 'running');
    list($out, , $err) = harness_page_in_child('', array('code' => $in_child
        . '$argv = array("root_request.php", "remove_plugin", "--request=' . $id . '"); require(PathHelper::getIncludePath("utils/root_request.php"));'));
    $end($id, strpos($out, 'removed plugins/') !== false ? 'done' : 'failed', 'root_request_outcomes/running');
    return $out . $err;
};
$admin = make_user('uninstall_admin', 10);
$lower = make_user('uninstall_lower', 8);
$page = function (array $get = array(), $who = null) use ($in_child, $admin, $NAME) {
    $who = $who ?? $admin;
    list($html, , $err) = harness_page_in_child('', array('uri' => '/admin/admin_plugins', 'get' => $get, 'user' => $who->key,
        'level' => (int)$who->get('usr_permission'), 'code' => $in_child . 'require(PathHelper::getIncludePath("adm/admin_plugins.php"));'));
    $cell = '';
    foreach (preg_split('~(?=<tr\b)~', $html) as $tr) {
        if (strpos($tr, $NAME) !== false) { $cell = (string)strstr($tr . '</tr>', '</tr>', true); }
    }
    return array($cell, $html, $err);
};
$ask_again = function (string $name) use ($admin) {
    $_SESSION['loggedin'] = true;
    $_SESSION['usr_user_id'] = $admin->key;
    $_SESSION['permission'] = 10;
    return plugin_remover_run_logic(array('plugin' => $name));
};
require_once(PathHelper::getIncludePath('logic/plugin_remover_run_logic.php'));

$dir = $write_plugin($NAME);
$manager->install($NAME, false);
$first = $manager->uninstall($NAME, (int)$admin->key);
$install_id = (string)Plugin::get_by_plugin_name($NAME)->get('plg_install_id');
list($cell, , $err) = $page();
check(strpos($cell, 'files being removed by the host (request queued; ') !== false && strpos($cell, 'data-run-remover') === false,
    'while the request waits the page says so and offers nothing', $cell !== '' ? $cell : substr($err, 0, 400));
list(, $html) = $page();
preg_match_all('~<button[^>]*>Deactivate</button>~', $html, $switch_off);
$asks = array_filter($switch_off[0], function ($b) {
    return strpos($b, 'type="button"') !== false && strpos($b, 'data-jy-confirm="Its pages and background work stop. Its data stays."') !== false;
});
check($asks && count($asks) === count($switch_off[0]), 'Deactivate asks first, for every plugin that is on', count($asks) . ' of ' . count($switch_off[0]));
list(, $html) = $page(array('installer_request' => $first));
check(strpos($html, 'data-request="' . $first . '"') !== false, 'its transcript link shows the remove_plugin request');
$answer = $ask_again($NAME);
check(($answer->data['request_id'] ?? '') === $first && $waiting() === array($first), 'asked again while it waits, the same request answers', (string)$answer->error);

$end($first, 'failed');
list($cell) = $page();
check(strpos($cell, 'its files are still here (request failed, exit 1; ') !== false && strpos($cell, 'Files not removed') !== false
    && strpos($cell, 'data-run-remover="' . $NAME . '"') !== false, 'a failed one says so and offers Run removal again', $cell);
list($cell) = $page(array(), $lower);
check($cell !== '' && strpos($cell, 'data-run-remover') === false, 'to a superadmin only');

$answer = $ask_again($NAME);
$second = (string)($answer->data['request_id'] ?? '');
$body = $body_of($second);
check($second !== '' && $second !== $first && $waiting() === array($second), 'asked again, one new request is queued', (string)$answer->error);
check(($body['kind'] ?? '') === 'remove_plugin' && ($body['args'] ?? null) === array('name' => $NAME, 'install_id' => $install_id)
    && ($body['requested_by'] ?? 0) === (int)$admin->key, 'it is the uninstall\'s own request: the name and the install id', json_encode($body));
check(Plugin::get_by_plugin_name($NAME)->get_remove_request_id() === $second, 'and the row names it');

// The install id rule: a retry is for the install that was removed.
$row = Plugin::get_by_plugin_name($NAME);
Plugin::updateColumns((int)$row->key, array('plg_install_id' => str_repeat('a', 32)));
$said = $carry_out($second);
check(strpos($said, 'was installed again since this removal was asked for') !== false && is_dir($dir),
    'root refuses it once the row holds another install\'s id', $said);
Plugin::updateColumns((int)$row->key, array('plg_install_id' => $install_id));

foreach (glob($root . '/root_request_outcomes/failed/*') as $f) { unlink($f); }
list($cell) = $page();
check(strpos($cell, 'its files are still here (request unknown)') !== false && strpos($cell, 'data-run-remover="' . $NAME . '"') !== false,
    'a request root no longer keeps (30 days) leaves the offer standing', $cell);

// An unsigned plugin is named while its files are here, and not by its record.
Plugin::updateColumns((int)$row->key, array('plg_trust' => 'unsigned'));
check(strpos((string)VaultHealth::checkUnsignedExtensions()['reason'], $NAME) !== false, 'the vault health row names it while its files are here');
$third = (string)($ask_again($NAME)->data['request_id'] ?? '');
$said = $carry_out($third);
check(strpos($said, "removed plugins/$NAME (") !== false && !file_exists($dir), 'root carries the new request out', $said);
$row = Plugin::get_by_plugin_name($NAME);
check($row->is_uninstalled() && $row->get('plg_trust') === 'unsigned'
    && strpos((string)VaultHealth::checkUnsignedExtensions()['reason'], $NAME) === false, 'the vault health row does not name its record');
$answer = $ask_again($NAME);
check($answer->error !== null && $waiting() === array(), 'with the files gone there is nothing to ask for', (string)$answer->error);

// ---------------------------------------------------------------------------
section('Files put back after a finished removal are there to stay');

$forget = function () use ($root) { foreach (glob($root . '/root_request_outcomes/*/*') as $f) { unlink($f); } };
$remembered = function () use ($NAME) {
    $meta = json_decode((string)Plugin::get_by_plugin_name($NAME)->get('plg_metadata'), true);
    return !empty($meta['_removal_finished']);
};
$offers_install = function (string $cell) use ($NAME) {
    return strpos($cell, 'its files were put back after the removal') !== false && strpos($cell, '>Install<') !== false
        && strpos($cell, 'data-run-remover') === false;
};

// Seen by the page: put back while root keeps the outcome, looked at once, by
// an admin who may not write the row.
$write_plugin($NAME);
check(RootRequest::status($third)['state'] === 'done' && !$remembered(), 'its files are put back while root still keeps the outcome');
list($cell, , $err) = $page(array(), $lower);
check($cell !== '' && $remembered(), 'a view of the page notes on the row that the removal finished', $cell !== '' ? $cell : substr($err, 0, 400));
$forget();
check(RootRequest::status($third)['state'] === 'unknown', 'root no longer keeps the outcome');
list($cell) = $page();
check($offers_install($cell), 'the page still offers Install, and no removal', $cell);
$answer = $ask_again($NAME);
check($answer->error !== null && strpos((string)$answer->error, 'put back') !== false && $waiting() === array() && is_dir($dir),
    'and a removal asked for all the same is refused', (string)$answer->error);

// Seen by a sync alone, after the files went and before they were put back.
$manager->install($NAME, false);
check(!$remembered(), 'an install starts afresh');
$fourth = $manager->uninstall($NAME, (int)$admin->key);
$manager->sync();
check(!$remembered() && PluginInstallIdentity::removalPending($NAME), 'a removal that waits is not a finished one');
harness_remove_tree($dir);
$manager->sync();
check(!$remembered(), 'nor is one that waits with the files gone already: root has yet to look');
$write_plugin($NAME);
$carry_out($fourth);
check(!file_exists($dir), 'root removes the files');
$forget();
$manager->sync();
$write_plugin($NAME);
list($cell) = $page();
check($offers_install($cell), 'a sync that found the files gone is enough, with no outcome and no earlier view of the page', $cell);
check(strpos((string)$ask_again($NAME)->error, 'put back') !== false && $waiting() === array(), 'and its removal is not asked for again');

// A new uninstall is a new removal, whatever became of the last.
$manager->install($NAME, false);
$fifth = $manager->uninstall($NAME, (int)$admin->key);
$end($fifth, 'failed');
$forget();
$manager->sync();
list($cell) = $page();
check(!$remembered() && strpos($cell, 'data-run-remover="' . $NAME . '"') !== false, 'one that failed is still offered again', $cell);

// One with a host remover is asked for again as its own kind, held to its install.
$manager->uninstall($REM, 4500);
foreach ($waiting() as $id) { $end($id, 'failed'); }
$answer = $ask_again($REM);
$body = $body_of((string)($answer->data['request_id'] ?? ''));
check(($body['kind'] ?? '') === 'run_plugin_remover' && ($body['args'] ?? null)
    === array('plugin' => $REM, 'install_id' => (string)Plugin::get_by_plugin_name($REM)->get('plg_install_id')),
    'a plugin with a host remover runs it again, with the install id', json_encode($body));

// ---------------------------------------------------------------------------
section('A copy of an installed plugin takes nothing of it along');

$KEY = 'zuf_fixture_key';
$shared = array('settings' => array(array('name' => $KEY, 'default' => '')), 'appAccess' => array($PURPOSE => array('label' => 'Fixture apps')));
harness_remove_tree(PathHelper::getIncludePath('plugins/' . $NAME));
$dir = PathHelper::getIncludePath('plugins/' . $ORIG);
$write_plugin($ORIG, $shared);
$manager->install($ORIG, false);
$db->exec("INSERT INTO $TABLE (zuf_label) VALUES ('kept')");
$setting = Setting::GetByColumn('stg_name', $KEY) ?? new Setting(NULL);
$setting->set('stg_name', $KEY);
$setting->set('stg_value', 'typed by an admin');
$setting->save();
AppAccess::setDeclarationsForTests(array($ORIG => array($PURPOSE => array('label' => 'Fixture apps'))));
$password = $mint($PURPOSE, 'Phone');
AppAccess::setDeclarationsForTests(null);
$db->exec("INSERT INTO del_deletion_rules (del_source_table, del_target_table, del_target_column, del_action, del_plugin)
	VALUES ('usr_users', '$TABLE', 'zuf_label', 'cascade', '$ORIG') ON CONFLICT DO NOTHING");
$there = function () use ($db, $TABLE, $KEY, $table_exists, $exists, $password) {
    $out = array();
    if ($table_exists()) { $out[] = $db->query("SELECT count(*) FROM $TABLE WHERE zuf_label = 'kept'")->fetchColumn() . ' row'; }
    if ($db->query("SELECT count(*) FROM stg_settings WHERE stg_name = '$KEY' AND stg_value = 'typed by an admin'")->fetchColumn()) { $out[] = 'setting'; }
    if ($exists($password)) { $out[] = 'app password'; }
    if ($db->query("SELECT count(*) FROM del_deletion_rules WHERE del_target_table = '$TABLE'")->fetchColumn()) { $out[] = 'delete rule'; }
    return implode(', ', $out);
};
$all = '1 row, setting, app password, delete rule';
check($there() === $all, 'the plugin has a table with a row, a setting, an app password and a delete rule', $there());

// Refused: its table's name is taken. Its classes have other names here.
$write_plugin($COPY, $shared);
$refused = $throws(function () use ($manager, $COPY) { $manager->install($COPY, false); });
$copy = Plugin::get_by_plugin_name($COPY);
check(strpos($refused, 'collision') !== false && $copy && $copy->get('plg_status') === 'error' && !$copy->was_installed(), 'a copy of it is refused at install', $refused);
$manager->uninstall($COPY);
check($there() === $all, 'and uninstalled, leaving all of them', $there());
check(Plugin::get_by_plugin_name($COPY)->is_uninstalled(), 'its row reads uninstalled');
check($manager->keptAtUninstall() === array($ORIG => array('setting' => 1, 'app_purpose' => 1, 'table' => 1)), 'what was left, and whose it is, is told', json_encode($manager->keptAtUninstall()));

// One whose row says it was installed, as when new files were put over it.
Plugin::updateColumns((int)$copy->key, array('plg_status' => 'error', 'plg_uninstalled_time' => null, 'plg_installed_time' => '2026-01-01 00:00:00'));
$manager->uninstall($COPY);
check($there() === $all, 'one that was installed once leaves them as well', $there());

// The same files under another name, classes and all, from the page's own button.
foreach (array('', '/data') as $part) {
    @mkdir(PathHelper::getIncludePath('plugins') . "/$PLAIN$part", 0755);
    foreach (glob($dir . $part . '/*') as $f) {
        if (is_file($f)) { copy($f, PathHelper::getIncludePath('plugins') . "/$PLAIN$part/" . basename($f)); }
    }
}
$throws(function () use ($manager, $PLAIN) { $manager->install($PLAIN, false); });
list($cell, $html) = $page();
check(preg_match('~data-jy-confirm="Nothing of this plugin was installed[^"]*"~', $html) === 1, 'the page says beforehand that no data goes');
list($html, , $err) = harness_page_in_child('', array('uri' => '/admin/admin_plugins', 'post' => array('action' => 'uninstall', 'plugin_name' => $PLAIN),
    'user' => $admin->key, 'level' => 10, 'code' => $in_child . 'class_exists("ZufFixtureRow' . ucfirst($ORIG) . '") || require(PathHelper::getIncludePath("plugins/' . $ORIG . '/data/' . $ORIG . '_rows_class.php"));'
        . 'require(PathHelper::getIncludePath("adm/admin_plugins.php"));'));
check(Plugin::get_by_plugin_name($PLAIN)->is_uninstalled() && $there() === $all, 'a copy with the same class names goes from the page, leaving all of them', $there() . ' ' . substr($err, 0, 300));
check(strpos($html, "Kept, because they belong to $ORIG: 1 table, 1 setting, 1 kind of app password.") !== false, 'and the page says what stayed', substr(strip_tags((string)strstr($html, 'uninstalled: ')), 0, 300));

// The folder moved to another name: nothing but the ledger knows whose they are.
harness_remove_tree(PathHelper::getIncludePath('plugins/' . $PLAIN));
harness_remove_tree(PathHelper::getIncludePath('plugins/' . $COPY));
harness_remove_tree($dir);
$write_plugin($COPY, $shared);
$refused = $throws(function () use ($manager, $COPY) { $manager->install($COPY, false); });
$copy = Plugin::get_by_plugin_name($COPY);
check(strpos($refused, "belongs to plugin '$ORIG'") !== false && !$copy->was_installed(), 'with the plugin\'s folder gone its ledger refuses the copy', $refused);
$manager->uninstall($COPY);
check($there() === $all, 'and uninstalling the copy leaves them too', $there());

// A folder a sync found, and that went again: sync() uninstalls it by itself.
Plugin::updateColumns((int)$copy->key, array('plg_status' => 'inactive', 'plg_uninstalled_time' => null, 'plg_installed_time' => null,
    'plg_last_activated_time' => null, 'plg_install_id' => null));
harness_remove_tree(PathHelper::getIncludePath('plugins/' . $COPY));
check(in_array($COPY, $manager->pluginsWithFilesGone()['found'], true), 'a copy that was only ever found, its folder gone');
$manager->uninstall($COPY);
check($there() === $all, 'leaves them', $there());

// Whose they are cannot be told.
$write_plugin($ORIG, $shared);
$write_plugin($COPY, $shared);
$throws(function () use ($manager, $COPY) { $manager->install($COPY, false); });
$db->exec('ALTER TABLE pil_plugin_install_ledger RENAME TO zuf_ledger_away');
try {
    $refused = $throws(function () use ($manager, $COPY) { $manager->uninstall($COPY); });
} finally {
    $db->exec('ALTER TABLE zuf_ledger_away RENAME TO pil_plugin_install_ledger');
}
check(strpos($refused, 'Nothing was removed') !== false && $there() === $all && !Plugin::get_by_plugin_name($COPY)->is_uninstalled(),
    'when it cannot be told whose they are, the uninstall stops before it removes anything', $refused . ' ' . $there());

// The other way round: the plugin itself goes whole, its refused copy beside it.
$manager->uninstall($ORIG);
check($there() === '' && Plugin::get_by_plugin_name($ORIG)->is_uninstalled(), 'the plugin itself is uninstalled whole while a refused copy lies beside it', $there());
check($manager->keptAtUninstall() === array(), 'with nothing kept', json_encode($manager->keptAtUninstall()));

harness_finish();
