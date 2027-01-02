<?php
/** @joinery-test
 * name: storage_spaces
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 300
 */
/**
 * Storage spaces on the management node (specs/storage_targets.md §3, §5, WP4),
 * over the loopback S3 fixture with two buckets standing in for two providers:
 *
 *   - an owner's folder on a target is a space; two owners never share or nest
 *     a folder on one target (customer t5 and a node slugged t5)
 *   - Move one owner: the new target opens a space, the old one drains, and
 *     moving back gives the old space back; new backups go only to the active
 *     space, reads still reach the draining one
 *   - a node's retention runs across its spaces, each point deleted from its
 *     own bucket; a draining space is kept whole until the active space holds
 *     a verified chain, then ages out and is retired once empty
 *   - emptying a node's backup storage deletes only what this management node
 *     took (manager/), never the site's own backups beside them (S22)
 *   - Move everyone off moves every active owner; a switched-off target takes
 *     nobody
 *   - an unclaimed folder is adopted as a draining space, once
 *   - a customer's ledger is reconciled against each space's own target, and
 *     retention keeps a draining space until the active one holds a finished
 *     run, then prunes it and keeps the ledger rows, marked
 *   - a target's refusals name the owners of its spaces
 *   - what counts as a backup in a node's retention: only one whose files are
 *     all in the listing releases an older one, by the newest verify of it,
 *     and only one that could replace it; each old space is let go by what
 *     it holds
 *
 * Run: php plugins/server_manager/tests/storage_spaces_test.php
 *
 * @version 1.6 - a backup's name is worked out from one clock, so a second that passes between two uses changes nothing
 * @version 1.5 - a node's backups are judged by what is there, by the last verify of each and by type: a deleted verified
 *                copy, leftovers of a delete, 250 newer verifies, a later failure, and two old spaces
 * @version 1.4 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.3 - an owner has one active space: opening one active on another target drains the other
 * @version 1.2 - a verified chain in a space that cannot be listed still sets the floor
 * @version 1.1 - prunes delete on the second pass a day apart; a customer's old space is released by a verified
 *                run (specs/storage_targets.md F1, F3)
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/s3_fixtures.php'));

$fx = s3fx_start(array('FIXTURE_LOCK' => 1));
if ($fx === null) {
	harness_skip('storage spaces', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function () use ($fx) { s3fx_stop($fx); });
$creds = s3fx_creds($fx);
$suffix = bin2hex(random_bytes(3));
harness_set_setting_mem('server_manager_backup_target_id', '0');

$make_target = function (string $label, string $bucket, bool $enabled = true) use ($creds, $suffix) {
	$t = new BackupTarget(NULL);
	$t->set('bkt_name', harness_fixture_name($label . ' ' . $suffix));
	$t->set('bkt_provider', 's3');
	$t->set('bkt_bucket', $bucket);
	$t->set('bkt_path_prefix', '/harness//spaces/');
	$t->set('bkt_credentials', $creds);
	$t->set('bkt_enabled', $enabled);
	$t->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
	return new BackupTarget($t->key, TRUE);
};
$make_node = function (string $label) use ($suffix) {
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('Space ' . $label . ' ' . $suffix));
	$n->set('mgn_slug', 'harnesssp-' . strtolower($label) . '-' . $suffix);
	$n->set('mgn_host', '192.0.2.40');
	$n->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	return new ManagedNode($n->key, TRUE);
};
$track = function (?StorageSpace $space) {
	if ($space && $space->key) {
		harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
	}
	return $space;
};
$put = function (string $bucket, string $key, string $bytes = 'x') use ($creds) {
	$f = tempnam(sys_get_temp_dir(), 'sps');
	file_put_contents($f, $bytes);
	S3Signer::put_file($creds, $bucket, '/' . $key, $f);
	@unlink($f);
};
$has = function (string $bucket, string $key) use ($fx) {
	return in_array($bucket . '/' . $key, s3fx_keys($fx), true);
};
/** A chain's manifest naming $files (name => bytes), as retention reads it. */
$manifest_of = function (string $chain, array $files): string {
	$artifacts = array();
	foreach ($files as $name => $bytes) { $artifacts[] = array('name' => $name, 'bytes' => $bytes); }
	return json_encode(array('version' => 1, 'chain_id' => $chain, 'envelope' => array('v' => 1), 'runs' => array(array('seq' => 0, 'artifacts' => $artifacts))));
};
/** Store a whole chain, one archive and a manifest naming it, in the folder $dir. */
$put_chain = function (string $bucket, string $dir, string $manifest = 'manifest.json') use ($put, $manifest_of) {
	$put($bucket, $dir . '/files-0000.tar.gz.enc');
	$put($bucket, $dir . '/' . $manifest, $manifest_of(basename($dir), array('files-0000.tar.gz.enc' => 1)));
};
/** What a verify in the space the node backs up to has proven, by the space's own listing. */
$proven = function ($node, StorageSpace $space) {
	list(, $c, $bucket) = $space->reach();
	$base = $space->base() . 'manager/';
	$objects = S3Signer::list($c, $bucket, $base);
	return FleetBackupRetention::active_verified($node, $space, FleetBackupRetention::group($objects, $base),
		function (string $name) use ($objects, $base, $space, $c, $bucket) {
			$present = array();
			foreach ($objects as $o) { if (dirname($o['key']) === $base . $name) { $present[basename($o['key'])] = $o['size']; } }
			return FleetBackupRetention::is_whole($name, $present, $base . $name . '/', (int)$space->key, FleetBackupRetention::shelf_reader($c, $bucket)) === true;
		});
};

$a = $make_target('A', 'spa');
$b = $make_target('B', 'spb');
check($a->get('bkt_path_prefix') === 'harness/spaces', 'a target\'s folder is stored in its one form (S11)', (string)$a->get('bkt_path_prefix'));

// ── Opening ─────────────────────────────────────────────────────────────
section('A space is one owner\'s folder on one target');
$node = $make_node('One');
$slug = (string)$node->get('mgn_slug');
$sa = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$node->key, $slug));
check($sa->base() === 'harness/spaces/' . $slug . '/' && $sa->folder() === $slug && $sa->prefix_part() === 'harness/spaces',
	'its base key is {target folder}/{owner folder}/', $sa->base());
check((int)JobCommandBuilder::get_target($node)->key === (int)$a->key, 'the node backs up to the target of its active space');

$owner = make_user('SpaceOwner');
$tenant = new ServiceTenant(NULL);
$tenant->set('svt_usr_user_id', (int)$owner->key);
$tenant->set('svt_service', ServiceTenant::SERVICE_SHELF);
$tenant->set('svt_state', ServiceTenant::STATE_ACTIVE);
$tenant->set('svt_paid_until', '2036-01-01 00:00:00');
$tenant->set('svt_slug', $slug);
$tenant->set('svt_host', 'spaces-' . $suffix . '.example.com');
$tenant->save();
harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $tenant->key);
$why = '';
try { StorageSpace::open($a, StorageSpace::OWNER_TENANT, (int)$tenant->key, $slug); }
catch (StorageSpaceException $e) { $why = $e->getMessage(); }
check(strpos($why, 'Two owners never share a folder') !== false, 'a customer is refused a folder a node already has on the target', $why);
$tenant->set('svt_slug', 't' . (int)$tenant->key);
$tenant->save();

// ── Moving one owner ────────────────────────────────────────────────────
section('Move one owner');
$sb = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node->key, $b));
$sa = new StorageSpace($sa->key, TRUE);
check($sb->is_active() && (int)$sb->get('sps_bkt_backup_target_id') === (int)$b->key, 'the new target opens an active space');
check($sa->is_draining() && $sa->get('sps_draining_time') !== null, 'the old space starts draining');
check((int)JobCommandBuilder::write_target($node)->key === (int)$b->key, 'new backups go only to the new target');
check(JobCommandBuilder::node_space($node, (int)$sa->key) !== null, 'the old space is still read for the node');
check(strpos($a->delete_refusal(), 'older backups of HarnessTest Space One') !== false,
	'the old target is not deleted while it keeps the node\'s older backups', $a->delete_refusal());
check($a->disable_refusal() === '', 'it may be switched off: nothing new goes there', $a->disable_refusal());
check(strpos($b->disable_refusal(), 'HarnessTest Space One') !== false, 'the new target is not switched off while the node backs up to it');
$back = StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node->key, $a);
check((int)$back->key === (int)$sa->key && $back->is_active(), 'moving back gives the old space back, not a second record');
check((new StorageSpace($sb->key, TRUE))->is_draining(), 'and the other one drains');
StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node->key, $b);
$sa = new StorageSpace($sa->key, TRUE);
$sb = new StorageSpace($sb->key, TRUE);

// A download is signed in the space the backup is in, and checked against it.
$dl = JobCommandBuilder::build_download_backup_primitive($node, array('filename' => 'db.sql.gz.enc', 'profile' => 'manager',
	'space_id' => (int)$sa->key, 'cloud_path' => $sa->base() . 'manager/db.sql.gz.enc'));
check(strpos((string)$dl['params']['url'], '/spa/' . $sa->base()) !== false, 'a backup in the old space is signed against the old bucket');
$mm = '';
try {
	JobCommandBuilder::build_download_backup_primitive($node, array('filename' => 'db.sql.gz.enc', 'profile' => 'manager',
		'space_id' => (int)$sb->key, 'cloud_path' => 'harness/spaces/someone-else/manager/db.sql.gz.enc'));
} catch (Exception $e) { $mm = $e->getMessage(); }
check(strpos($mm, 'not in node') !== false, 'a key outside the named space is refused', $mm);
$mm = '';
try {
	JobCommandBuilder::build_download_backup_primitive($node, array('filename' => 'db.sql.gz.enc', 'profile' => 'site',
		'space_id' => (int)$sb->key, 'cloud_path' => $sb->base() . 'manager/db.sql.gz.enc'));
} catch (Exception $e) { $mm = $e->getMessage(); }
check(strpos($mm, "'manager' backup storage") !== false && strpos($mm, "'site' one") !== false,
	'a profile that disagrees with the object\'s own backup storage is refused', $mm);
$other = $make_node('Other');
$mm = '';
try {
	JobCommandBuilder::build_download_backup_primitive($other, array('filename' => 'db.sql.gz.enc', 'profile' => 'manager',
		'space_id' => (int)$sa->key, 'cloud_path' => $sa->base() . 'manager/db.sql.gz.enc'));
} catch (Exception $e) { $mm = $e->getMessage(); }
check(strpos($mm, 'is not node') !== false, 'one node cannot name another node\'s space', $mm);

$off = $make_target('Off', 'spoff', false);
$why = '';
try { StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node->key, $off); } catch (StorageSpaceException $e) { $why = $e->getMessage(); }
check(strpos($why, 'switched on') !== false, 'nobody is moved to a switched-off target', $why);

// ── A node's retention across its spaces ────────────────────────────────
section('Retention across spaces; the old space is kept until the new one verifies');
$old1 = 'chain-20200101_000000';
$old2 = 'chain-20200201_000000';
$new1 = 'chain-' . gmdate('Ymd_His', time() - 86400);
foreach (array($old1, $old2) as $c) {
	$put_chain('spa', $sa->base() . 'manager/' . $c);
}
$put('spa', $sa->base() . 'manager/objects/epoch-20200101_000000/envelope.json', '{}');
$put_chain('spb', $sb->base() . 'manager/' . $new1);

// The site's own newest backup, verified from the Backups tab: nothing of ours was opened.
$site_verify = new ManagementJob(NULL);
$site_verify->set('mjb_mgn_managed_node_id', (int)$node->key);
$site_verify->set('mjb_job_type', 'verify_backup');
$site_verify->set('mjb_status', 'completed');
$site_verify->set('mjb_commands', array());
$site_verify->set('mjb_parameters', json_encode(array('chain_id' => $new1, 'space_id' => (int)$sb->key, 'profile' => 'site')));
$site_verify->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$site_verify->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$site_verify->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $site_verify->key);
check(FleetBackupRetention::verified_chains($node) === array(), 'a verify of the site\'s own backup protects none of ours');
check($proven($node, $sb) === '', 'nor does it let the draining space go');

$r = FleetBackupRetention::prune($node, 7);
check($r['error'] === '' && $r['listed'] && (int)$r['space']->key === (int)$sb->key, 'the pass lists every space, the active one reported', $r['error']);
check($has('spa', $sa->base() . 'manager/' . $old1 . '/manifest.json'), 'before a verify, the draining space is kept whole');

$job = new ManagementJob(NULL);
$job->set('mjb_mgn_managed_node_id', (int)$node->key);
$job->set('mjb_job_type', 'verify_backup');
$job->set('mjb_status', 'completed');
$job->set('mjb_commands', array());
$job->set('mjb_parameters', json_encode(array('chain_id' => $new1, 'space_id' => (int)$sb->key, 'profile' => 'manager')));
$job->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$job->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
check($proven($node, $sb) === 'project', 'a passed verify naming the active space counts');

// A day on: the pass before already found the oldest chain surplus (BackupSafety, F3).
$r = FleetBackupRetention::prune($node, 7, null, time() + 21 * 3600);
check(!$has('spa', $sa->base() . 'manager/' . $old1 . '/manifest.json'), 'once verified, the old space ages out: its oldest chain is deleted from its own bucket');
check($has('spa', $sa->base() . 'manager/' . $old2 . '/manifest.json'), 'the newest point before the window is kept, wherever it is');
check($has('spb', $sb->base() . 'manager/' . $new1 . '/manifest.json'), 'the active space is untouched');
check((new StorageSpace($sa->key, TRUE))->is_draining(), 'a draining space that still holds a kept point is not retired');

$new0 = 'chain-' . gmdate('Ymd_His', time() - 10 * 86400);
$put_chain('spb', $sb->base() . 'manager/' . $new0);
$r = FleetBackupRetention::prune($node, 7, null, time() + 22 * 3600);
check($has('spa', $sa->base() . 'manager/' . $old2 . '/manifest.json'), 'a point newly found surplus waits a day');
check(isset((new StorageSpace($sa->key, TRUE))->surplus_listed()[$old2]), 'and its space records it as found surplus');
$r = FleetBackupRetention::prune($node, 7, null, time() + 43 * 3600);
check(!$has('spa', $sa->base() . 'manager/' . $old2 . '/manifest.json')
	&& !$has('spa', $sa->base() . 'manager/objects/epoch-20200101_000000/envelope.json'),
	'when none of its points is kept, the rest of the old space goes too', json_encode(s3fx_keys($fx)));
check((new StorageSpace($sa->key, TRUE))->is_retired() && (int)$r['retired'] === 1, 'and the empty space is retired');
check($a->delete_refusal() === '', 'the old target then holds nothing of the node\'s and may be deleted', $a->delete_refusal());

// ── Emptying a node's backup storage (S22) ──────────────────────────────
section('Emptying takes only what this management node took');
$put('spb', $sb->base() . 'site/chain-20260101_000000/manifest.json', '{}');
$deleted = NodeBackupShelf::prune(new ManagedNode($node->key, TRUE));
check($deleted >= 2 && !$has('spb', $sb->base() . 'manager/' . $new1 . '/manifest.json'), 'the manager backups go', (string)$deleted);
check($has('spb', $sb->base() . 'site/chain-20260101_000000/manifest.json'), 'the site\'s own backups beside them stay');
$count = StorageSpace::owner_object_count(StorageSpace::OWNER_NODE, (int)$node->key);
check($count['count'] === 1 && !$count['unchecked'], 'the delete guard counts what the node\'s spaces still hold', json_encode($count));

// ── Move everyone off; adopt ────────────────────────────────────────────
section('Move everyone off, and adopt an unclaimed folder');
$node2 = $make_node('Two');
$s2 = $track($node2->open_default_backup_space());
check($s2 === null, 'with nothing named as where new backups go, a new node gets no space');
harness_set_setting_mem('server_manager_backup_target_id', (string)$b->key);
$s2 = $track($node2->open_default_backup_space());
check($s2 && (int)$s2->get('sps_bkt_backup_target_id') === (int)$b->key, 'a new node opens its space where new backups go');
harness_set_setting_mem('server_manager_backup_target_id', (string)$a->key);
$moved = StorageSpace::move_everyone_off($b, $a);
check(count($moved['moved']) === 2 && !$moved['refused'], 'every owner backing up to the target is moved', json_encode($moved));
check(!StorageSpace::holdings_of((int)$b->key)['active'], 'nobody backs up to it any more');
$track(StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node->key));
$track(StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node2->key));

$put('spa', 'harness/spaces/gone-site-' . $suffix . '/manager/chain-20250101_000000/manifest.json',
	json_encode(array('chain_id' => 'chain-20250101_000000', 'runs' => array(array('seq' => 0, 'level' => 0, 'time' => '2025-01-01 00:00:00', 'artifacts' => array())))));
$put('spa', 'harness/spaces/' . $slug . '/manager/chain-20260301_000000/manifest.json', '{}');
$groups = FleetBackups::list_grouped($a)['groups'];
check(in_array($groups['gone-site-' . $suffix]['status'] ?? '', array('unclaimed', 'orphaned'), true), 'a folder no space claims is unclaimed');
check(($groups[$slug]['status'] ?? '') === 'live', 'a folder an active space claims is live');
$adopted = $track(StorageSpace::adopt($a, 'gone-site-' . $suffix, StorageSpace::OWNER_NODE, (int)$node2->key));
check($adopted->is_draining() && $adopted->owner_id() === (int)$node2->key, 'it is adopted as the owner\'s draining space');
check(FleetBackups::list_grouped($a)['groups']['gone-site-' . $suffix]['status'] === 'draining', 'and listed as kept, aging out');
$why = '';
try { StorageSpace::adopt($a, 'gone-site-' . $suffix, StorageSpace::OWNER_NODE, (int)$node->key); } catch (StorageSpaceException $e) { $why = $e->getMessage(); }
check(strpos($why, 'already belongs') !== false, 'a folder is adopted once', $why);
$chains = BackupChainListHelper::for_node(new ManagedNode($node2->key, TRUE));
$ids = array_column($chains['chains'], 'space_id', 'chain_id');
check(($ids['chain-20250101_000000'] ?? 0) === (int)$adopted->key,
	'the adopted folder\'s chains are the node\'s to list, naming their space', json_encode($chains));

// ── A customer's ledger across its spaces ───────────────────────────────
section('A customer\'s ledger: each space against its own target');
$ta = $track(StorageSpace::open($a, StorageSpace::OWNER_TENANT, (int)$tenant->key, 't' . (int)$tenant->key));
$x_key = $ta->base() . 'site/chain-20260101_000000/manifest.json';
$put('spa', $x_key, str_repeat('a', 11));
$x = new ShelfObject(NULL);
$x->set('svo_svt_service_tenant_id', (int)$tenant->key);
$x->set('svo_sps_storage_space_id', (int)$ta->key);
$x->set('svo_key', $x_key);
$x->set('svo_bytes', 11);
$x->set('svo_chain', 'chain-20260101_000000');
$x->set('svo_completed_time', gmdate('Y-m-d H:i:s', time() - 40 * 86400));   // past its 28 days
$x->save();
harness_register_row('svo_shelf_objects', 'svo_shelf_object_id', $x->key);

$tb = $track(StorageSpace::move(StorageSpace::OWNER_TENANT, (int)$tenant->key, $b));
$y_key = $tb->base() . 'site/chain-20260201_000000/manifest.json';
$y_body = $manifest_of('chain-20260201_000000', array('manifest.json' => 0));
$put('spb', $y_key, $y_body);
$why = '';
try { ShelfBroker::beginRun($tenant, 'site', 'chain-20260101_000000', array(array('name' => 'chain-20260101_000000/more', 'bytes' => 1))); }
catch (ShelfBrokerException $e) { $why = $e->getMessage(); }
check(strpos($why, 'not extended') !== false, 'a chain left in the space it moved away from is not extended', $why);

$watch = new ServiceTenantWatch();
harness_set_setting_mem('server_manager_services_shelf_keep_chains', '1');
$watch->watch(new ServiceTenant($tenant->key, TRUE), gmdate('Y-m-d H:i:s'));
$xl = ShelfObject::forKey((int)$ta->key, $x_key);
$yl = ShelfObject::forKey((int)$tb->key, $y_key);
if ($yl) { harness_register_row('svo_shelf_objects', 'svo_shelf_object_id', $yl->key); }
check($xl !== null, 'the draining space\'s row is kept: its own bucket lists it');
check($yl !== null && (int)$yl->get('svo_bytes') === strlen($y_body), 'an object in the new space is adopted there at its listed size');
check(ShelfObject::completedBytes((int)$tenant->key) === 11 + strlen($y_body), 'the figure counts both spaces');
check($has('spa', $x_key), 'with no finished run in the new space, the old chain is kept whole');

$run = new ShelfRun(NULL);
$run->set('svr_svt_service_tenant_id', (int)$tenant->key);
$run->set('svr_sps_storage_space_id', (int)$tb->key);
$run->set('svr_chain', 'chain-20260201_000000');
$run->set('svr_base_key', $tb->base() . 'site/');
$run->set('svr_state', ShelfRun::STATE_FINISHED);
$run->save();
harness_register_row('svr_shelf_runs', 'svr_shelf_run_id', $run->key);
check(ServiceTenantWatch::holds_verified_run(new StorageSpace($tb->key, TRUE)) === '',
	'a finished run that stored nothing does not release the old space');
$yl->set('svo_svr_shelf_run_id', (int)$run->key);
$yl->save();
check(ServiceTenantWatch::holds_verified_run(new StorageSpace($tb->key, TRUE)) === '',
	'nor does one that stored something, until the site reports it verified');
ShelfBroker::verifiedRun(new ServiceTenant($tenant->key, TRUE), (int)$run->key);
check(ServiceTenantWatch::holds_verified_run(new StorageSpace($tb->key, TRUE)) === 'project', 'a verified run in the new space does');
$tenant = new ServiceTenant($tenant->key, TRUE);
$tenant->set('svt_reconciled_time', gmdate('Y-m-d H:i:s'));
$tenant->save();
// A day after the first pass found the old chain surplus (BackupSafety, F3).
$watch->watch($tenant, gmdate('Y-m-d H:i:s', time() + 21 * 3600));
check(!$has('spa', $x_key), 'once the new space holds a verified run, the old chain is pruned from its own bucket');
check($has('spb', $y_key), 'the new chain stays');
$xr = new ShelfObject($x->key, TRUE);
check($xr->get('svo_pruned_time') !== null && (string)$xr->get('svo_pruned_cause') === 'retention', 'its ledger row is kept, marked pruned by retention');
check((new StorageSpace($ta->key, TRUE))->is_retired(), 'and the emptied space is retired');

// ── Review fixes (reviewer1, 10-08) ─────────────────────────────────────
section('A run opened before a move writes nothing into the old space');
$open_run = ShelfBroker::beginRun($tenant, 'site', 'chain-20260301_000000', array(array('name' => 'chain-20260301_000000/db', 'bytes' => 1)));
harness_register_row('svr_shelf_runs', 'svr_shelf_run_id', (int)$open_run['run_id']);
$tc = $track(StorageSpace::move(StorageSpace::OWNER_TENANT, (int)$tenant->key, $a));
$why = '';
try { ShelfBroker::sign($tenant, (int)$open_run['run_id'], 'chain-20260301_000000/db', 'put', array('bytes' => 1)); }
catch (ShelfBrokerException $e) { $why = $e->getMessage(); }
check(strpos($why, 'moved to another target') !== false, 'a write for a run whose space is now draining is refused', $why);
check(StorageSpace::active_for(StorageSpace::OWNER_TENANT, (int)$tenant->key)->get('sps_opened_time')
	>= (new StorageSpace($tb->key, TRUE))->get('sps_draining_time'),
	'a space given back to its owner is stamped opened again');

section('One space that cannot be read does not stop the listing');
$bad = $make_target('Bad', 'spbad');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE bkt_backup_targets SET bkt_credentials = ? WHERE bkt_backup_target_id = ?")
	->execute(array(json_encode(array('enc' => 'v1.sodium.not-a-sealed-value')), (int)$bad->key));
$put('spb', $tb->base() . 'site/chain-20260201_000000/more', 'm');
$bad_space = $track(StorageSpace::adopt(new BackupTarget($bad->key, TRUE), 't' . (int)$tenant->key, StorageSpace::OWNER_TENANT, (int)$tenant->key));
$listed = ShelfBroker::listPrefix(new ServiceTenant($tenant->key, TRUE));
$errs = array_filter($listed['spaces'], function ($sp) { return !empty($sp['error']); });
$keys = array_column($listed['objects'], 'key');
check(count($errs) === 1 && in_array('site/chain-20260201_000000/more', $keys, true),
	'the unreadable space is named, and the others still list', json_encode($listed['spaces']));

section('Retention reads every space newest first');
$node3 = $make_node('Three');
$n3a = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$node3->key, (string)$node3->get('mgn_slug')));
$n3b = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node3->key, $b));
$n3a = new StorageSpace($n3a->key, TRUE);
$a35 = 'chain-' . gmdate('Ymd_His', time() - 35 * 86400);
$b45 = 'chain-' . gmdate('Ymd_His', time() - 45 * 86400);
$b01 = 'chain-' . gmdate('Ymd_His', time() - 86400);
$put_chain('spa', $n3a->base() . 'manager/' . $a35);
$put_chain('spb', $n3b->base() . 'manager/' . $b45);
$put_chain('spb', $n3b->base() . 'manager/' . $b01);
$put('spa', $n3a->base() . 'site/chain-20260101_000000/manifest.json', '{}');
$v3 = new ManagementJob(NULL);
$v3->set('mjb_mgn_managed_node_id', (int)$node3->key);
$v3->set('mjb_job_type', 'verify_backup');
$v3->set('mjb_status', 'completed');
$v3->set('mjb_commands', array());
$v3->set('mjb_parameters', json_encode(array('chain_id' => $b01, 'space_id' => (int)$n3b->key, 'profile' => 'manager')));
$v3->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$v3->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$v3->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $v3->key);
$r3 = FleetBackupRetention::prune($node3, 30);
check($has('spb', $n3b->base() . 'manager/' . $b45 . '/manifest.json'), 'the first pass deletes nothing', $r3['error']);
$r3 = FleetBackupRetention::prune($node3, 30, null, time() + 21 * 3600);
check($has('spa', $n3a->base() . 'manager/' . $a35 . '/manifest.json'), 'the newest point before the window is kept, though it is in the old space', $r3['error']);
check(!$has('spb', $n3b->base() . 'manager/' . $b45 . '/manifest.json'), 'an older one in the active space goes');

section('A verified chain in a space that cannot be listed still protects what is newer');
$node4 = $make_node('Four');
$n4b = $track(StorageSpace::open($b, StorageSpace::OWNER_NODE, (int)$node4->key, (string)$node4->get('mgn_slug')));
$n4bad = $track(StorageSpace::adopt(new BackupTarget($bad->key, TRUE), 'gone4-' . $suffix, StorageSpace::OWNER_NODE, (int)$node4->key));
$v30 = 'chain-' . gmdate('Ymd_His', time() - 30 * 86400);
$b20 = 'chain-' . gmdate('Ymd_His', time() - 20 * 86400);
$b10 = 'chain-' . gmdate('Ymd_His', time() - 10 * 86400);
$b1  = 'chain-' . gmdate('Ymd_His', time() - 86400);
foreach (array($b20, $b10, $b1) as $c) { $put_chain('spb', $n4b->base() . 'manager/' . $c); }
$v4 = new ManagementJob(NULL);
$v4->set('mjb_mgn_managed_node_id', (int)$node4->key);
$v4->set('mjb_job_type', 'verify_backup');
$v4->set('mjb_status', 'completed');
$v4->set('mjb_commands', array());
$v4->set('mjb_parameters', json_encode(array('chain_id' => $v30, 'space_id' => (int)$n4bad->key, 'profile' => 'manager')));
$v4->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$v4->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$v4->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $v4->key);
$r4 = FleetBackupRetention::prune($node4, 7);
$r4 = FleetBackupRetention::prune($node4, 7, null, time() + 21 * 3600);
check($r4['error'] !== '', 'the space on the broken target is reported as unlisted', $r4['error']);
check($has('spb', $n4b->base() . 'manager/' . $b20 . '/manifest.json'),
	'a chain newer than the verified one survives two passes, though the verified chain\'s space could not be listed');

section('Evidence from before a space was given back does not release anything');
StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node3->key, $a);
StorageSpace::move(StorageSpace::OWNER_NODE, (int)$node3->key, $b);
check($proven($node3, StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node3->key)) === '',
	'a verify from an earlier time on the target does not count once the node comes back to it');

section('A space is retired only once its whole folder is empty');
$deleted3 = NodeBackupShelf::prune(new ManagedNode($node3->key, TRUE));
$n3a = new StorageSpace($n3a->key, TRUE);
check(!$has('spa', $n3a->base() . 'manager/' . $a35 . '/manifest.json') && $n3a->is_draining(),
	'emptying takes our backups but keeps the space while the site\'s own are beside them', (string)$deleted3);

section('A point object lock still holds is kept whole until its date');
$lt = $make_target('Lock', 'spl');
$lt->set('bkt_lock_days', 60);
$lt->save();
$lt = new BackupTarget($lt->key, TRUE);
$node5 = $make_node('Five');
$n5 = $track(StorageSpace::open($lt, StorageSpace::OWNER_NODE, (int)$node5->key, (string)$node5->get('mgn_slug')));
$l45 = 'chain-' . gmdate('Ymd_His', time() - 45 * 86400);
$l30 = 'chain-' . gmdate('Ymd_His', time() - 30 * 86400);   // the newest before the window, which retention keeps
$l01 = 'chain-' . gmdate('Ymd_His', time() - 86400);
$lkeys = array();
foreach (array($l45, $l30, $l01) as $c) {
	foreach (array('manifest-0000.json', 'data-0000.tar.gz.enc') as $name) {
		$f = tempnam(sys_get_temp_dir(), 'sps');
		file_put_contents($f, strpos($name, 'manifest') === 0 ? $manifest_of($c, array('data-0000.tar.gz.enc' => strlen($c . 'data-0000.tar.gz.enc'))) : $c . $name);
		S3Signer::put_file($lt->write_credentials(), 'spl', '/' . $n5->base() . 'manager/' . $c . '/' . $name, $f);
		@unlink($f);
		$lkeys[$c][] = $n5->base() . 'manager/' . $c . '/' . $name;
	}
}
$v5 = new ManagementJob(NULL);
$v5->set('mjb_mgn_managed_node_id', (int)$node5->key);
$v5->set('mjb_job_type', 'verify_backup');
$v5->set('mjb_status', 'completed');
$v5->set('mjb_commands', array());
$v5->set('mjb_parameters', json_encode(array('chain_id' => $l01, 'space_id' => (int)$n5->key, 'profile' => 'manager')));
$v5->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$v5->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$v5->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $v5->key);
FleetBackupRetention::prune($node5, 7);
$r5 = FleetBackupRetention::prune($node5, 7, null, time() + 21 * 3600);
check($r5['error'] === '' && $has('spl', $lkeys[$l45][0]) && $has('spl', $lkeys[$l45][1]) && $r5['pruned'] === 0
	&& isset((new StorageSpace($n5->key, TRUE))->surplus_listed()[$l45]),
	'a surplus chain written under a 60-day lock is left whole, still listed surplus, and the pass is not an error',
	json_encode($r5['error']) . ' ' . json_encode((new StorageSpace($n5->key, TRUE))->surplus_listed()));
foreach (array_merge($lkeys[$l45], $lkeys[$l30]) as $k) {
	file_put_contents(s3fx_object_file($fx['dir'], 'spl', '/' . $k) . '.lock', gmdate('Y-m-d\TH:i:s\Z', time() - 60));
}
$r5 = FleetBackupRetention::prune($node5, 7, null, time() + 61 * 86400);
check($r5['error'] === '' && !$has('spl', $lkeys[$l45][0]) && !$has('spl', $lkeys[$l45][1]) && $has('spl', $lkeys[$l01][0]),
	'once the lock has passed, a later pass deletes it, and the newest verified chain stays', json_encode($r5['error']));

section('A point held longer than the target says is kept whole by its objects\' own dates');
// What another management node wrote under a longer lock: the target here
// says 30 days, the objects say otherwise.
$st = $make_target('Lock short', 'sps');
$st->set('bkt_lock_days', 30);
$st->save();
$st = new BackupTarget($st->key, TRUE);
$node_h = $make_node('Held');
$n_h = $track(StorageSpace::open($st, StorageSpace::OWNER_NODE, (int)$node_h->key, (string)$node_h->get('mgn_slug')));
$s45 = 'chain-' . gmdate('Ymd_His', time() - 45 * 86400);
$s30 = 'chain-' . gmdate('Ymd_His', time() - 30 * 86400);
$s01 = 'chain-' . gmdate('Ymd_His', time() - 86400);
$skeys = array();
foreach (array($s45, $s30, $s01) as $c) {
	foreach (array('data-0000.tar.gz.enc', 'manifest-0000.json') as $name) {
		$f = tempnam(sys_get_temp_dir(), 'sps');
		file_put_contents($f, strpos($name, 'manifest') === 0 ? $manifest_of($c, array('data-0000.tar.gz.enc' => strlen($c . 'data-0000.tar.gz.enc'))) : $c . $name);
		S3Signer::put_file($st->get_credentials(), 'sps', '/' . $n_h->base() . 'manager/' . $c . '/' . $name, $f);
		@unlink($f);
		$skeys[$c][] = $n_h->base() . 'manager/' . $c . '/' . $name;
	}
}
// Written 45 days ago, so the target's 30 days have passed for both.
foreach ($skeys[$s45] as $k) {
	touch(s3fx_object_file($fx['dir'], 'sps', '/' . $k), time() - 45 * 86400);
}
// The old chain's first object is free; its second is held five more days.
file_put_contents(s3fx_object_file($fx['dir'], 'sps', '/' . $skeys[$s45][0]) . '.lock', gmdate('Y-m-d\TH:i:s\Z', time() - 86400));
file_put_contents(s3fx_object_file($fx['dir'], 'sps', '/' . $skeys[$s45][1]) . '.lock', gmdate('Y-m-d\TH:i:s\Z', time() + 5 * 86400));
$v_h = new ManagementJob(NULL);
$v_h->set('mjb_mgn_managed_node_id', (int)$node_h->key);
$v_h->set('mjb_job_type', 'verify_backup');
$v_h->set('mjb_status', 'completed');
$v_h->set('mjb_commands', array());
$v_h->set('mjb_parameters', json_encode(array('chain_id' => $s01, 'space_id' => (int)$n_h->key, 'profile' => 'manager')));
$v_h->set('mjb_result', json_encode(array('verify_status' => 'pass', 'level' => 2)));
$v_h->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
$v_h->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $v_h->key);
FleetBackupRetention::prune($node_h, 7);
$r_h = FleetBackupRetention::prune($node_h, 7, null, time() + 21 * 3600);
check($r_h['error'] === '' && $has('sps', $skeys[$s45][0]) && $has('sps', $skeys[$s45][1]) && $r_h['pruned'] === 0
	&& isset((new StorageSpace($n_h->key, TRUE))->surplus_listed()[$s45]),
	'a surplus chain with one object still held loses none of its objects, and stays listed surplus',
	json_encode($r_h) );
file_put_contents(s3fx_object_file($fx['dir'], 'sps', '/' . $skeys[$s45][1]) . '.lock', gmdate('Y-m-d\TH:i:s\Z', time() - 60));
$r_h = FleetBackupRetention::prune($node_h, 7, null, time() + 31 * 86400);
check($r_h['error'] === '' && !$has('sps', $skeys[$s45][0]) && !$has('sps', $skeys[$s45][1]) && $has('sps', $skeys[$s01][0]),
	'once every object is free, a later pass deletes the chain whole', json_encode($r_h['error']));

section('A node removed from the dashboard takes no new backups');
$node2 = new ManagedNode($node2->key, TRUE);
$node2->soft_delete();
check(StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node2->key) === null, 'its active space drains');
check(!in_array($node2->get('mgn_name'), StorageSpace::holdings_of((int)$a->key)['active'], true),
	'and no target names it as backing up there');

section('An owner has one active space, on any target');
$node6 = $make_node('Six');
$slug6 = (string)$node6->get('mgn_slug');
$n6a = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$node6->key, $slug6));
$n6b = $track(StorageSpace::open($b, StorageSpace::OWNER_NODE, (int)$node6->key, $slug6));
$n6a = new StorageSpace($n6a->key, TRUE);
check($n6a->base() === $n6b->base(), 'the same folder name on two targets', $n6a->base() . ' ' . $n6b->base());
check($n6b->is_active() && $n6a->is_draining() && $n6a->get('sps_draining_time') !== null,
	'opening it active on the second target drains the first', $n6a->get('sps_state'));
check((int)StorageSpace::active_for(StorageSpace::OWNER_NODE, (int)$node6->key)->key === (int)$n6b->key,
	'and the new one takes the backups');
$n6a2 = StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$node6->key, $slug6);
$n6b = new StorageSpace($n6b->key, TRUE);
check((int)$n6a2->key === (int)$n6a->key && $n6a2->is_active() && $n6b->is_draining(),
	'given back the first, the second drains', $n6b->get('sps_state'));
StorageSpace::open($b, StorageSpace::OWNER_NODE, (int)$node6->key, $slug6, StorageSpace::STATE_DRAINING);
check((new StorageSpace($n6a->key, TRUE))->is_active(), 'opening one draining leaves the active one alone');

// ── What counts as a backup, in a node's retention ─────────────────────
// Every case is one node of its own, window 28 days. A pass 21 hours after the
// first deletes what the first found surplus.
// One clock for the file: a name asked for twice is the same name, whatever second it is.
$at_now = time();
$at = function (int $days) use ($at_now) { return gmdate('Ymd_His', $at_now - $days * 86400); };
$chain_at = function (int $days) use ($at) { return 'chain-' . $at($days); };
$whole_at = function (int $days) use ($at) { return 'jy-' . $at($days) . '.tar.gz.enc'; };
$dump_at = function (int $days) use ($at) { return 'jy-' . $at($days) . '.sql.gz.enc'; };
$bucket_of = function (StorageSpace $space) { return (string)(new BackupTarget((int)$space->get('sps_bkt_backup_target_id'), TRUE))->get('bkt_bucket'); };
/** Store one backup whole: a chain with its manifest, an archive with its key file. */
$store = function (StorageSpace $space, string $name) use ($put, $put_chain, $bucket_of) {
	$base = $space->base() . 'manager/' . $name;
	if (strpos($name, 'chain-') === 0) {
		$put_chain($bucket_of($space), $base, 'manifest-0000.json');
		return;
	}
	$put($bucket_of($space), $base);
	$put($bucket_of($space), $base . '.keys.json', '{}');
};
/** One finished verify of the backup $name, as the job row records it. */
$verify = function ($node, StorageSpace $space, string $name, array $result = array(), string $status = 'completed', string $profile = 'manager') {
	$job = new ManagementJob(NULL);
	$job->set('mjb_mgn_managed_node_id', (int)$node->key);
	$job->set('mjb_job_type', 'verify_backup');
	$job->set('mjb_status', $status);
	$job->set('mjb_commands', array());
	$job->set('mjb_parameters', json_encode(array((strpos($name, 'chain-') === 0 ? 'chain_id' : 'filename') => $name,
		'space_id' => (int)$space->key, 'profile' => $profile)));
	$job->set('mjb_result', json_encode($result + array('verify_status' => 'pass', 'verdict' => true, 'level' => 2, 'run' => $name . '/0')));
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->save();
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
};
$failed = array('verify_status' => 'fail');
$no_verdict = array('verify_status' => 'fail', 'verdict' => false, 'level' => 0, 'run' => '');
/** What the space records as found surplus, newest first: what the next pass may delete. */
$surplus_of = function (StorageSpace $space) {
	$names = array_map('strval', array_keys((new StorageSpace($space->key, TRUE))->surplus_listed()));
	usort($names, function ($x, $y) { return FleetBackupRetention::start_time_of($y) <=> FleetBackupRetention::start_time_of($x); });
	return $names;
};
$stored = function (StorageSpace $space, string $name) use ($fx, $bucket_of) {
	return (bool)preg_grep('#^' . preg_quote($bucket_of($space) . '/' . $space->base() . 'manager/' . $name, '#') . '#', s3fx_keys($fx));
};
$on_b = function (string $label) use ($make_node, $track, $b) {
	$node = $make_node($label);
	return array($node, $track(StorageSpace::open($b, StorageSpace::OWNER_NODE, (int)$node->key, (string)$node->get('mgn_slug'))));
};
$later = time() + 21 * 3600;

section('A verified backup that somebody deleted releases nothing');
list($nd, $sp) = $on_b('Gone');
foreach (array(1, 20, 35, 50, 60, 70) as $d) { $store($sp, $chain_at($d)); }
$c = array(50 => $chain_at(50), 60 => $chain_at(60), 70 => $chain_at(70));
$verify($nd, $sp, $c[60]);
$verify($nd, $sp, $chain_at(40));
FleetBackupRetention::prune($nd, 28);
check($surplus_of($sp) === array($c[70]), 'day 60, the only verified one left, is not found surplus, nor is what is newer than it', json_encode($surplus_of($sp)));
FleetBackupRetention::prune($nd, 28, null, $later);
check($stored($sp, $c[60]) && $stored($sp, $c[50]) && !$stored($sp, $c[70]), 'and is still there a day on');

section('A chain deleted by hand that kept its manifest releases nothing');
foreach (array('all but the manifest' => array('files-0000.tar.gz.enc'), 'the first archive alone' => array('code-0000.tar.gz.enc')) as $what => $lost) {
	list($nd, $sp) = $on_b('Gutted ' . strlen($what));
	foreach (array(1, 35, 50, 60, 70) as $d) { $store($sp, $chain_at($d)); }
	$c = array(40 => $chain_at(40), 50 => $chain_at(50), 60 => $chain_at(60), 70 => $chain_at(70));
	$dir = $sp->base() . 'manager/' . $c[40];
	foreach (array('code-0000.tar.gz.enc', 'files-0000.tar.gz.enc') as $name) { if (!in_array($name, $lost, true)) { $put('spb', $dir . '/' . $name); } }
	$put('spb', $dir . '/manifest-0000.json', $manifest_of($c[40], array('code-0000.tar.gz.enc' => 1, 'files-0000.tar.gz.enc' => 1)));
	$verify($nd, $sp, $c[60]);
	$verify($nd, $sp, $c[40]);
	FleetBackupRetention::prune($nd, 28);
	check($surplus_of($sp) === array($c[70]), $what . ' gone: the older verified one stays, with what is newer than it', json_encode($surplus_of($sp)));
	FleetBackupRetention::prune($nd, 28, null, $later);
	check($stored($sp, $c[60]) && $stored($sp, $c[50]) && !$stored($sp, $c[70]), 'and is there a day on');
}
$nd = $make_node('Gutted new');
$old = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$nd->key, (string)$nd->get('mgn_slug')));
$store($old, $chain_at(90));
$sp = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$nd->key, $b));
$put('spb', $sp->base() . 'manager/' . $chain_at(1) . '/manifest-0000.json', $manifest_of($chain_at(1), array('files-0000.tar.gz.enc' => 1)));
$verify($nd, $sp, $chain_at(1));
check($proven($nd, $sp) === '', 'nor does it answer for an old storage space');
FleetBackupRetention::prune($nd, 28);
FleetBackupRetention::prune($nd, 28, null, $later);
check($stored($old, $chain_at(90)) && (new StorageSpace($old->key, TRUE))->is_draining(), 'which keeps what it holds');
list($nd, $sp) = $on_b('Unread');
foreach (array(1, 35, 50, 60) as $d) { $store($sp, $chain_at($d)); }
$verify($nd, $sp, $chain_at(1));
$refuse = function ($key) { throw new Exception('HTTP 503', 503); };
FleetBackupRetention::prune($nd, 28, $refuse);
$r = FleetBackupRetention::prune($nd, 28, $refuse, $later);
check($stored($sp, $chain_at(60)) && $stored($sp, $chain_at(50)) && strpos($r['error'], 'none was let go') !== false,
	'a manifest that storage does not hand over lets nothing go on that pass, and the pass says so', $r['error']);

section('What a deleted backup left behind is no backup');
list($nd, $sp) = $on_b('Leftover');
$left = $whole_at(40);
foreach (array($dump_at(1), $dump_at(30), $whole_at(60), $whole_at(70)) as $name) { $store($sp, $name); }
$w60 = $whole_at(60);
$put('spb', $sp->base() . 'manager/' . $left . '.keys.json', '{}');
FleetBackupRetention::prune($nd, 28);
check(!in_array($w60, $surplus_of($sp), true) && count($surplus_of($sp)) === 2,
	'a newer key file alone does not take the newest whole site\'s place', json_encode($surplus_of($sp)));
FleetBackupRetention::prune($nd, 28, null, $later);
check($stored($sp, $w60) && !$stored($sp, $left), 'the whole site stays a day on, and the leftover itself is deleted');

foreach (array('an encrypted archive without its key file' => 'archive', 'a chain without its manifest' => 'chain') as $what => $kind) {
	list($nd, $sp) = $on_b('Half ' . $kind);
	foreach (array(1, 35, 50, 60, 70) as $d) { $store($sp, $chain_at($d)); }
	$c = array(60 => $chain_at(60), 70 => $chain_at(70));
	$half = ($kind === 'archive') ? $whole_at(5) : $chain_at(5);
	$put('spb', $sp->base() . 'manager/' . $half . ($kind === 'archive' ? '' : '/files-0000.tar.gz.enc'));
	$verify($nd, $sp, $c[60]);
	$verify($nd, $sp, $half);
	FleetBackupRetention::prune($nd, 28);
	check($surplus_of($sp) === array($c[70]), $what . ' releases nothing, though it passed once', json_encode($surplus_of($sp)));
}

section('A pass does not drop out of view behind newer ones');
$nd = $make_node('Many');
$old = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$nd->key, (string)$nd->get('mgn_slug')));
$w90 = $chain_at(90);
$store($old, $w90);
$sp = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$nd->key, $b));
$old = new StorageSpace($old->key, TRUE);
$m = array(1 => $dump_at(1), 30 => $dump_at(30), 50 => $chain_at(50), 60 => $chain_at(60), 70 => $chain_at(70));
foreach ($m as $name) { $store($sp, $name); }
$verify($nd, $sp, $m[60]);
for ($i = 0; $i < 250; $i++) { $verify($nd, $sp, $m[1]); }
check((FleetBackupRetention::verified_chains($nd)[(int)$sp->key . '|' . $m[60]] ?? false) === true,
	'a whole site that passed before 250 database-only passes still counts as verified');
check($proven($nd, $sp) === 'project', 'and still answers for the old storage space');
FleetBackupRetention::prune($nd, 28);
check($surplus_of($sp) === array($m[70]) && $surplus_of($old) === array($w90), 'so it and what is newer stay, and only what is older is found surplus',
	json_encode(array($surplus_of($sp), $surplus_of($old))));
FleetBackupRetention::prune($nd, 28, null, $later);
check($stored($sp, $m[60]) && !$stored($old, $w90) && (new StorageSpace($old->key, TRUE))->is_retired(), 'and the old space is emptied and retired');

section('The last verify of a backup is the one that counts');
$five = function (string $label) use ($on_b, $store, $chain_at) {
	list($nd, $sp) = $on_b($label);
	$c = array();
	foreach (array(1, 35, 50, 60, 70) as $d) { $c[$d] = $chain_at($d); $store($sp, $c[$d]); }
	return array($nd, $sp, $c);
};
list($nd, $sp, $c) = $five('Failed');
$verify($nd, $sp, $c[60]);
$verify($nd, $sp, $c[50]);
$verify($nd, $sp, $c[50], $failed, 'failed');
FleetBackupRetention::prune($nd, 28);
check($surplus_of($sp) === array($c[70]), 'one that passed and then failed releases nothing', json_encode($surplus_of($sp)));

list($nd, $sp, $c) = $five('Failed before');
$verify($nd, $sp, $c[60]);
$verify($nd, $sp, $c[50], $failed, 'failed');
$verify($nd, $sp, $c[50]);
$verify($nd, $sp, $c[50], array('verify_status' => 'skipped'));
$verify($nd, $sp, $c[50], $no_verdict, 'failed');
$verify($nd, $sp, $c[50], array('verdict' => null) + $no_verdict, 'failed');
FleetBackupRetention::prune($nd, 28);
check($surplus_of($sp) === array($c[60], $c[70]), 'one that failed and then passed counts, and a skip or a job that timed out after it changes nothing',
	json_encode($surplus_of($sp)));

list($nd, $sp, $c) = $five('Runs');
$verify($nd, $sp, $c[50], array('run' => $c[50] . '/2'));
$verify($nd, $sp, $c[50], array('run' => $c[50] . '/1') + $failed, 'failed');
check(FleetBackupRetention::verified_chains($nd) === array((int)$sp->key . '|' . $c[50] => true), 'a chain stands while one of its runs does');
$verify($nd, $sp, $c[50], array('run' => $c[50] . '/2', 'verdict' => null) + $failed, 'failed');
check(FleetBackupRetention::verified_chains($nd) === array((int)$sp->key . '|' . $c[50] => false), 'and not once that one failed too');
FleetBackupRetention::prune($nd, 28);
check($surplus_of($sp) === array($c[60], $c[70]), 'where the only pass failed later, it and what is newer than it stay', json_encode($surplus_of($sp)));

section('A verified copy that cannot be listed releases nothing');
list($nd, $sp, $c) = $five('Unlisted');
$far = $track(StorageSpace::adopt(new BackupTarget($bad->key, TRUE), 'gone5-' . $suffix, StorageSpace::OWNER_NODE, (int)$nd->key));
$verify($nd, $sp, $c[60]);
$verify($nd, $far, $chain_at(40));
$r = FleetBackupRetention::prune($nd, 28);
check($r['error'] !== '' && $surplus_of($sp) === array($c[70]), 'an older verified one that can be listed stays, with what is newer than it',
	json_encode($surplus_of($sp)));

section('A database-only backup releases databases, and an old space only of databases');
$c_target = $make_target('C', 'spc');
$nd = $make_node('Kinds');
$slug_k = (string)$nd->get('mgn_slug');
$old_w = $track(StorageSpace::open($a, StorageSpace::OWNER_NODE, (int)$nd->key, $slug_k));
$old_d = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$nd->key, $c_target));
$sp = $track(StorageSpace::move(StorageSpace::OWNER_NODE, (int)$nd->key, $b));
$k = array('d1' => $dump_at(1), 'w2' => $whole_at(2), 'd30' => $dump_at(30), 'd50' => $dump_at(50), 'd55' => $dump_at(55),
	'w60' => $whole_at(60), 'w70' => $whole_at(70));
foreach (array('d1', 'd30') as $n) { $store($sp, $k[$n]); }
foreach (array('d50', 'd55') as $n) { $store($old_d, $k[$n]); }
foreach (array('w60', 'w70') as $n) { $store($old_w, $k[$n]); }
$verify($nd, $sp, $k['d1']);
check($proven($nd, $sp) === 'database', 'a passed job that names an archive counts, as what the archive is');
FleetBackupRetention::prune($nd, 28);
check($surplus_of($old_d) === array($k['d50'], $k['d55']) && $surplus_of($old_w) === array($k['w70']),
	'the older databases are found surplus; the newest whole site is not', json_encode(array($surplus_of($old_d), $surplus_of($old_w))));
$r = FleetBackupRetention::prune($nd, 28, null, $later);
check(!$stored($old_d, 'jy-') && (new StorageSpace($old_d->key, TRUE))->is_retired(), 'the old space of databases is emptied and retired', $r['error']);
check($stored($old_w, $k['w60']) && $stored($old_w, $k['w70']) && (new StorageSpace($old_w->key, TRUE))->is_draining(),
	'in the same pass the one holding whole sites loses nothing, a surplus one neither');
$store($sp, $k['w2']);
$verify($nd, $sp, $k['w2'], array(), 'completed', 'site');
check($proven($nd, $sp) === 'database', 'a verify of the site\'s own copy of a whole site changes nothing');
FleetBackupRetention::prune($nd, 28, null, $later + 3600);
check($stored($old_w, $k['w70']) && $stored($old_w, $k['w60']), 'and releases nothing');
$verify($nd, $sp, $k['w2']);
FleetBackupRetention::prune($nd, 28, null, $later + 2 * 3600);
check(!$stored($old_w, $k['w70']) && $stored($old_w, $k['w60']), 'one of ours that opened a whole site lets the old space age out');
FleetBackupRetention::prune($nd, 28, null, $later + 24 * 3600);
check(!$stored($old_w, 'jy-') && (new StorageSpace($old_w->key, TRUE))->is_retired(), 'and a day later that space is emptied and retired too');
check($stored($sp, $k['w2']) && $stored($sp, $k['d1']) && $stored($sp, $k['d30']), 'the space in use keeps its own');

harness_finish();
