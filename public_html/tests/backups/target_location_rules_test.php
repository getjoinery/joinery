<?php
/** @joinery-test
 * name: target_location_rules
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The rules a backup target keeps (specs/storage_targets.md R1, R6, §5, WP2):
 *
 *   - a target's location (provider, endpoint, region, bucket, folder) is fixed
 *     once anything is stored in it; its name and key stay editable
 *   - it is not switched off while it is where new backups go or a node backs
 *     up to it, and not deleted while either holds or it still holds backups;
 *     each refusal is a sentence naming what still uses it
 *   - nothing is inferred from "the one enabled target": a node that names no
 *     target has none, and backup storage for customers has none until Where
 *     new backups go names one
 *   - a switched-off target is still read (listings, restores, pruning); only
 *     new backups need it switched on
 *   - a new node is given its storage space on the target Where new backups go names
 *   - no two targets share a name
 *
 * Fixture rows only; the deployment's real targets are untouched.
 *
 * Run: php tests/backups/target_location_rules_test.php
 *
 * @version 1.4 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.3 - the rule reads the Joinery checks: off, no folder even with an agent; on, one
 * @version 1.2 - a node only watched from outside is given no folder until an agent joins it
 * @version 1.1 - nodes back up through storage spaces; target names are unique
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// Eight bytes: these three suites (job_command_builder, node_install_states,
// target_location_rules) name nodes in one space, 'harnesstest-' + suffix,
// and run side by side. Three bytes collided on the unique slug.
$suffix = bin2hex(random_bytes(8));
harness_set_setting_mem('backup_target_id', '0');
harness_set_setting_mem('server_manager_backup_target_id', '0');

$make_target = function (string $label, bool $enabled = true) use ($suffix) {
	$t = new BackupTarget(NULL);
	$t->set('bkt_name', harness_fixture_name($label . ' ' . $suffix));
	$t->set('bkt_provider', 's3');
	$t->set('bkt_bucket', 'harness-' . strtolower($label) . '-' . $suffix);
	$t->set('bkt_path_prefix', 'joinery-backups');
	$t->set('bkt_credentials', array('access_key' => 'AKIAHARNESS', 'secret_key' => 'harness-secret',
		'region' => 'us-east-1', 'endpoint' => 'https://s3.us-east-1.amazonaws.com'));
	$t->set('bkt_enabled', $enabled);
	$t->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
	return new BackupTarget($t->key, TRUE);
};
$post = function (BackupTarget $t, array $extra = array()) {
	$c = $t->get_credentials();
	return array_merge(array(
		'bkt_name' => $t->get('bkt_name'), 'bkt_provider' => $t->get('bkt_provider'),
		'bkt_bucket' => $t->get('bkt_bucket'), 'bkt_path_prefix' => $t->get('bkt_path_prefix'),
		'access_key' => $c['access_key'], 'region' => $c['region'], 'bkt_enabled' => $t->get('bkt_enabled') ? '1' : '',
	), $extra);
};
$store_run = function (BackupTarget $t) {
	$h = new BackupHistory(NULL);
	$h->set('bkh_type', 'database');
	$h->set('bkh_outcome', 'success');
	$h->set('bkh_bkt_backup_target_id', (int)$t->key);
	$h->set('bkh_target_name', $t->get('bkt_name'));
	$h->set('bkh_upload_time', gmdate('Y-m-d H:i:s'));
	$h->save();
	harness_register_row('bkh_backup_history', 'bkh_backup_history_id', $h->key);
	return $h;
};

// ── The location is fixed once used ─────────────────────────────────────
section('A target\'s location is fixed once anything is stored in it');

$t = $make_target('Fresh');
check($t->location_refusal() === '', 'an unused target may change where it points');
$r = BackupTargetForm::apply($t, $post($t, array('bkt_bucket' => 'harness-moved-' . $suffix)));
check($r['ok'] && $t->get('bkt_bucket') === 'harness-moved-' . $suffix, 'its bucket changes', $r['message']);

$t = $make_target('Used');
$store_run($t);
$why = $t->location_refusal();
check(strpos($why, '1 backup was stored in it') !== false && strpos($why, 'add a target') !== false,
	'a used target says why its location is fixed and what to do instead', $why);
foreach (array(
	'bucket'   => array('bkt_bucket' => 'harness-elsewhere-' . $suffix),
	'folder'   => array('bkt_path_prefix' => 'other-folder'),
	'region'   => array('region' => 'eu-west-1'),
	'provider' => array('bkt_provider' => 'wasabi', 'region' => 'us-east-1'),
) as $what => $change) {
	$fresh = new BackupTarget($t->key, TRUE);
	$r = BackupTargetForm::apply($fresh, $post($fresh, $change));
	check(!$r['ok'] && strpos($r['message'], 'cannot change') !== false, "its $what is refused", $r['message']);
}
$fresh = new BackupTarget($t->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_name' => harness_fixture_name('Renamed ' . $suffix), 'access_key' => 'AKIAROTATED', 'secret_key' => 'rotated')));
check($r['ok'] && $fresh->get_credentials()['access_key'] === 'AKIAROTATED', 'its name and key stay editable', $r['message']);
$fresh = new BackupTarget($t->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_path_prefix' => '/joinery-backups/')));
check($r['ok'], 'the same folder written with slashes is the same location', $r['message']);

$lk = $make_target('Locks');
$lk->set('bkt_lock_days', 30);
$lk->save();
$lk = new BackupTarget($lk->key, TRUE);
$r = BackupTargetForm::apply($lk, $post($lk, array('bkt_lock_days' => '20')));
check($r['ok'] && (int)$lk->get('bkt_lock_days') === 20, 'an unused target may shorten its lock', $r['message']);
$lk->save();
$store_run($lk);
$fresh = new BackupTarget($lk->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_lock_days' => '35')));
check($r['ok'] && (int)$fresh->get('bkt_lock_days') === 35, 'a used target may lock for longer', $r['message']);
$fresh = new BackupTarget($lk->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_lock_days' => '10')));
check(!$r['ok'] && strpos($r['message'], 'cannot be made shorter than 20 days') !== false, 'and is refused a shorter lock, saying why', $r['message']);
check(strpos($fresh->location_refusal(), 'the lock can be made longer') !== false, 'its fixed-location note says the lock can be made longer', $fresh->location_refusal());

// ── Switching off and deleting ──────────────────────────────────────────
section('Switched off and deleted only when nothing needs it');

$why = $t->delete_refusal();
check(strpos($why, '1 backup is still stored in it') !== false, 'a target holding backups is not deleted, and says so', $why);
check($t->disable_refusal() === '', 'a target holding backups may be switched off: they stay readable');

$pruned_row = $store_run($t);
$db = DbConnector::get_instance()->get_db_link();
$db->prepare("UPDATE bkh_backup_history SET bkh_pruned_time = now(), bkh_delete_time = now() WHERE bkh_bkt_backup_target_id = ?")
	->execute(array((int)$t->key));
check($t->delete_refusal() === '', 'once retention has pruned its backups, it may be deleted');
check($t->location_refusal() !== '', 'its location stays fixed: the history still points there');

harness_set_setting_mem('backup_target_id', (string)$t->key);
check(strpos($t->disable_refusal(), 'where new backups go') !== false, 'the target new backups go to is not switched off', $t->disable_refusal());
check(strpos($t->delete_refusal(), 'where new backups go') !== false, 'the target new backups go to is not deleted', $t->delete_refusal());
$fresh = new BackupTarget($t->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_enabled' => '')));
check(!$r['ok'] && strpos($r['message'], 'cannot be switched off') !== false, 'the form refuses to switch it off', $r['message']);
harness_set_setting_mem('backup_target_id', '0');
$fresh = new BackupTarget($t->key, TRUE);
$r = BackupTargetForm::apply($fresh, $post($fresh, array('bkt_enabled' => '')));
check($r['ok'], 'once new backups go elsewhere, it may be switched off', $r['message']);

// ── Nodes, on a management node ─────────────────────────────────────────
if (class_exists('ManagedNode')) {
	section('A target nodes back up to');

	$nt = $make_target('NodeTarget');
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name('Node ' . $suffix));
	$node->set('mgn_slug', 'harnesstest-' . $suffix);
	$node->set('mgn_host', '192.0.2.10');
	$node->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $node->key);
	$space = StorageSpace::open($nt, StorageSpace::OWNER_NODE, (int)$node->key, 'harnesstest-' . $suffix);
	harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);

	$why = $nt->disable_refusal();
	check(strpos($why, harness_fixture_name('Node ' . $suffix)) !== false && strpos($why, 'move it') !== false,
		'it is not switched off while a node backs up to it, and the refusal names the node', $why);
	check(strpos($nt->delete_refusal(), harness_fixture_name('Node ' . $suffix)) !== false, 'nor deleted');
	check(strpos($nt->location_refusal(), 'backs up to it') !== false, 'and its location is fixed');

	// Reads go on when it is switched off; writes stop.
	$db->prepare("UPDATE bkt_backup_targets SET bkt_enabled = false WHERE bkt_backup_target_id = ?")->execute(array((int)$nt->key));
	$node = new ManagedNode($node->key, TRUE);
	$read = JobCommandBuilder::get_target($node);
	check($read && (int)$read->key === (int)$nt->key, 'a switched-off target is still read for the node');
	check(JobCommandBuilder::write_target($node) === null, 'and takes no new backup');

	section('Nothing is inferred');
	$bare = new ManagedNode(NULL);
	$bare->set('mgn_name', harness_fixture_name('Bare ' . $suffix));
	$bare->set('mgn_slug', 'harnesstest-bare-' . $suffix);
	$bare->set('mgn_host', '192.0.2.11');
	$bare->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $bare->key);
	check(JobCommandBuilder::get_target($bare) === null, 'a node with no storage space has no target, however many are enabled');
	check(JoineryServices::shelfTarget() === null, 'backup storage for customers has no target until Where new backups go names one');
	check($bare->open_default_backup_space() === null, 'nor is a new node given one');

	$def = $make_target('Default');
	harness_set_setting_mem('server_manager_backup_target_id', (string)$def->key);
	check(JoineryServices::shelfTarget() && (int)JoineryServices::shelfTarget()->key === (int)$def->key,
		'Where new backups go is the backup storage target');
	$born = $bare->open_default_backup_space();
	if ($born) { harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $born->key); }
	check($born && (int)$born->get('sps_bkt_backup_target_id') === (int)$def->key
		&& $born->base() === 'joinery-backups/harnesstest-bare-' . $suffix . '/',
		'a new node is given its own folder on the target Where new backups go names');
	$again = $node->open_default_backup_space();
	check($again && (int)$again->key === (int)$space->key, 'a node that already has a space keeps it');
	$watched = new ManagedNode(NULL);
	$watched->set('mgn_name', harness_fixture_name('Watched ' . $suffix));
	$watched->set('mgn_slug', 'harnesstest-watched-' . $suffix);
	$watched->set('mgn_host', '192.0.2.13');
	$watched->set('mgn_skip_joinery_checks', true);
	$watched->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $watched->key);
	check($watched->is_watched_only() && $watched->open_default_backup_space() === null,
		'a node only watched from outside is given no folder: nothing could back it up');
	$watched->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
	$watched->save();
	check($watched->open_default_backup_space() === null,
		'  nor once an agent joins it while its Joinery checks are off: it is never backed up');
	$watched->set('mgn_skip_joinery_checks', false);
	$watched->save();
	$joined = $watched->open_default_backup_space();
	if ($joined) { harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $joined->key); }
	check($joined && (int)$joined->get('sps_bkt_backup_target_id') === (int)$def->key,
		'  and with the checks on it is given one');
	$db->prepare("UPDATE bkt_backup_targets SET bkt_enabled = false WHERE bkt_backup_target_id = ?")->execute(array((int)$def->key));
	$late = new ManagedNode(NULL);
	$late->set('mgn_name', harness_fixture_name('Late ' . $suffix));
	$late->set('mgn_slug', 'harnesstest-late-' . $suffix);
	$late->set('mgn_host', '192.0.2.12');
	$late->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $late->key);
	check($late->open_default_backup_space() === null, 'a switched-off default is not given to a new node');
	check(JoineryServices::shelfTarget() === null, 'nor used for backup storage');
} else {
	harness_skip('A target nodes back up to', 'server_manager is not active here');
}

section('One name per target');
$dup = new BackupTarget(NULL);
$dup->set('bkt_name', harness_fixture_name('Fresh ' . $suffix));
$dup->set('bkt_provider', 's3');
$dup->set('bkt_bucket', 'harness-dup-' . $suffix);
$threw = '';
try { $dup->save(); } catch (BackupTargetException $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'already called') !== false, 'a second target may not take a name in use: a name says where a backup went', $threw);

harness_finish();
