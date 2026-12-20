<?php
/** @joinery-test
 * name: backup_target_switch
 * tier: test-db
 * env: any
 * needs: [test-db]
 * covers: [public_html/adm/logic/admin_backups_logic.php]
 */
/**
 * Send backups here: the Backups page moves a site's backups to another of its
 * targets only when that target passes its test.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
harness_test_mode();

$make = function (string $name, array $set) {
	$target = new BackupTarget(NULL);
	foreach ($set + array('bkt_name' => $name, 'bkt_enabled' => true) as $k => $v) { $target->set($k, $v); }
	$target->save();
	harness_register_model('BackupTarget', (int)$target->key);
	return $target;
};
$admin = make_user('BkSwitch', 10);
if (session_status() === PHP_SESSION_NONE) { @session_start(); }
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
$use = function (BackupTarget $target) {
	harness_call_logic('adm/logic/admin_backups_logic.php', 'admin_backups_logic',
		array('action' => 'use_target', 'bkt_backup_target_id' => (int)$target->key), 'POST');
	return (int)Globalvars::get_instance()->get_setting('backup_target_id', false, true);
};

section('A target that cannot be used leaves backups where they go');
$own = array('bkt_provider' => 's3', 'bkt_bucket' => 'harness-no-key', 'bkt_path_prefix' => 'x');
$first = $make('First', $own);
$empty = $make('No key', $own);
$off = $make('Off', array('bkt_enabled' => false) + $own);
Setting::put('backup_target_id', (string)(int)$first->key);
check($use($empty) === (int)$first->key, 'one that fails its test is not chosen');
check($use($off) === (int)$first->key, 'nor one that is switched off');
harness_finish();
