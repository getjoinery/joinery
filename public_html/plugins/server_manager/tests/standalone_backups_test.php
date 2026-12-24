<?php
/** @joinery-test
 * name: standalone_backups
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/NodeBackupShelf.php, public_html/plugins/server_manager/includes/BackupListHelper.php, public_html/plugins/server_manager/includes/BackupChainListHelper.php, public_html/plugins/server_manager/logic/backup_actions_logic.php, public_html/plugins/server_manager/includes/node_detail_tabs/backups.php, public_html/plugins/server_manager/assets/js/node-backups.js]
 */
/**
 * Standalone backups on the management node, over the loopback S3 fixture: one
 * archive in backup storage, with its key file and its offloaded-files index.
 *
 *   - they are listed as backups, all of them, beside the chains
 *   - a verify of one is recorded under the names retention reads it by, so a
 *     pass counts for the backup it was read from, and a failure undoes it
 *   - deleting one takes its own three files and nothing else: not a backup
 *     whose name begins the same, nothing at all when a file is locked, and
 *     what a failure half way leaves is still listed and can be deleted
 *   - the Backups tab shows them among the backups, with their buttons
 *
 * Run: php plugins/server_manager/tests/standalone_backups_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/s3_fixtures.php'));
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/backup_actions_logic.php'));

$fx = s3fx_start(array('FIXTURE_LOCK' => 1));
if ($fx === null) {
	harness_skip('standalone backups', 'could not start a local PHP HTTP server on 127.0.0.1');
	harness_finish();
}
harness_defer(function () use ($fx) { s3fx_stop($fx); });
harness_set_setting_mem('server_manager_backup_target_id', '0');

$admin = make_user('StandaloneBackups', 10);
$session = SessionControl::get_instance();
$_SESSION['usr_user_id'] = $admin->key;
$_SESSION['permission'] = 10;
$_SESSION['loggedin'] = true;

const SBT_BUCKET = 'sbt';
$suffix = bin2hex(random_bytes(3));
/** A backup target on the stand-in storage; two of them differ in their bucket only. */
$make_target = function (string $label, string $bucket) use ($suffix, $fx) {
	$t = new BackupTarget(NULL);
	$t->set('bkt_name', harness_fixture_name('Standalone ' . $label . ' ' . $suffix));
	$t->set('bkt_provider', 's3');
	$t->set('bkt_bucket', $bucket);
	$t->set('bkt_path_prefix', 'harness/standalone');
	$t->set('bkt_credentials', s3fx_creds($fx));
	$t->set('bkt_enabled', true);
	$t->save();
	harness_register_row('bkt_backup_targets', 'bkt_backup_target_id', $t->key);
	return new BackupTarget($t->key, TRUE);
};
$target = $make_target('A', SBT_BUCKET);

/** A node that can verify a standalone backup, with its storage space. */
$make = function (string $label) use ($suffix, $target) {
	$words = array();
	foreach (get_class_methods('JobCommandBuilder') as $m) {
		if (preg_match('/^build_([a-z0-9_]+)_primitive$/', $m, $mm)) { $words[] = $mm[1]; }
	}
	$n = new ManagedNode(NULL);
	$n->set('mgn_name', harness_fixture_name('Standalone ' . $label . ' ' . $suffix));
	$n->set('mgn_slug', 'harnesssbt-' . $label . '-' . $suffix);
	$n->set('mgn_host', '192.0.2.47');
	$n->set('mgn_web_root', '/var/www/html/sbt/public_html');
	$n->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
	$n->set('mgn_agent_version', JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION);
	$n->set('mgn_agent_primitives', implode(',', $words));
	$n->set('mgn_joinery_version', JobCommandBuilder::VERIFY_FILENAME_MIN_CORE_VERSION);
	$n->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);
	$space = StorageSpace::open($target, StorageSpace::OWNER_NODE, (int)$n->key, (string)$n->get('mgn_slug'));
	harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $space->key);
	return array(new ManagedNode($n->key, TRUE), $space);
};
$put = function (string $key, string $bytes = 'x', string $bucket = SBT_BUCKET) use ($fx) {
	$f = tempnam(sys_get_temp_dir(), 'sbt');
	file_put_contents($f, $bytes);
	S3Signer::put_file(s3fx_creds($fx), $bucket, '/' . $key, $f);
	@unlink($f);
};
/** Every key under $prefix, without it. */
$under = function (string $prefix, string $bucket = SBT_BUCKET) use ($fx) {
	$out = array();
	foreach (s3fx_keys($fx) as $k) {
		if (strpos($k, $bucket . '/' . $prefix) === 0) { $out[] = substr($k, strlen($bucket . '/' . $prefix)); }
	}
	return $out;
};
$lock = function (string $key, string $until) use ($fx) {
	$file = s3fx_object_file($fx['dir'], SBT_BUCKET, $key) . '.lock';
	$until === '' ? unlink($file) : file_put_contents($file, $until);
};
$ask = function ($node, array $input) { return (array)backup_actions_logic($input + array('node_id' => (int)$node->key))->data; };
$delete = function ($node, $space, string $key) use ($ask) {
	return $ask($node, array('action' => 'delete_file', 'target' => 'cloud', 'cloud_path' => $key, 'space_id' => (int)$space->key));
};
$last_job = function (array $data) {
	$job = new ManagementJob((int)$data['job_id'], TRUE);
	harness_register_row('mjb_management_jobs', 'mjb_management_job_id', $job->key);
	return $job;
};
/** The files of one whole standalone backup. */
$files_of = function (string $archive) { return array_values(BackupChainListHelper::archive_files($archive)); };

// ---------------------------------------------------------------------------
section('Every standalone backup is listed, and the chains as they were');

list($node, $space) = $make('list');
$mine = $space->base() . 'manager/';
$chain = 'chain-20260301_030000';
$put($mine . $chain . '/manifest-0000.json', json_encode(array('version' => 1, 'chain_id' => $chain, 'created' => '2026-03-01T03:00:00Z',
	'updated' => '2026-03-01T03:00:00Z', 'envelope' => array('v' => 1), 'runs' => array(array('seq' => 0, 'level' => 0, 'time' => '2026-03-01T03:00:00Z',
		'artifacts' => array('files' => array('name' => 'files-0000.tar.gz.enc', 'bytes' => 1)))))));
$put($mine . $chain . '/files-0000.tar.gz.enc');
$name_at = function (int $day, string $end = '.tar.gz.enc') { return 'jy-202609' . sprintf('%02d', $day) . '_030000' . $end; };
for ($d = 1; $d <= 25; $d++) {
	$put($mine . $name_at($d), str_repeat('a', 100));
	$put($mine . $name_at($d) . '.keys.json', '{}');
}
$index_file = gzencode(json_encode(array('version' => 1, 'profile' => 'manager', 'run' => $name_at(25), 'created' => '2026-09-25T03:00:00Z',
	'epochs' => array('epoch-20260901_000000'), 'objects' => array(array('name' => 'beach.jpg', 'epoch' => 'epoch-20260901_000000',
		'object_bytes' => 5, 'object_sha256' => str_repeat('a', 64), 'stored' => true)))));
$index_bytes = strlen($index_file);
$put($mine . 'jy-20260925_030000.objects.json.gz', $index_file);
$put($mine . $name_at(26));                                                       // no key file
$put($space->base() . 'site/' . $name_at(27));
$put($space->base() . 'site/' . $name_at(27) . '.keys.json', '{}');
$put($mine . 'objects/epoch-20260901_000000/' . $name_at(28));                     // an offloaded file with a backup's name
$put($mine . $chain . '/' . $name_at(29));

$listed = BackupChainListHelper::for_node($node, 20);
$archives = array_column($listed['archives'], null, 'name');
check($listed['error'] === null && count($listed['archives']) === 27, 'all 27, past the 20 a page of chains holds', count($listed['archives']) . ' ' . $listed['error']);
check(array_column($listed['archives'], 'name')[0] === $name_at(27) && array_column($listed['archives'], 'name')[26] === $name_at(1), 'newest first');
check(!isset($archives[$name_at(28)]) && !isset($archives[$name_at(29)]), 'neither an offloaded file nor a file in a chain\'s folder is one');
$a = $archives[$name_at(25)];
check($a['key'] === $mine . $name_at(25) && $a['profile'] === 'manager' && $a['time'] === strtotime('2026-09-25 03:00:00 UTC') && $a['type'] === 'project'
	&& $a['encrypted'] && $a['complete'] && $a['bytes'] === 100 + $index_bytes && $a['index_bytes'] === $index_bytes && $a['space_id'] === (int)$space->key,
	'each says what it is, when, how big with its index, and where', json_encode($a));
check($archives[$name_at(26)]['complete'] === false && $archives[$name_at(27)]['profile'] === 'site', 'one with no key file is not whole; the site\'s own is the site\'s');
$c = $listed['chains'][0] ?? array();
check(count($listed['chains']) === 1 && ($c['chain_id'] ?? '') === $chain && ($c['runs'][0]['bytes'] ?? 0) === 1 && !isset($c['name']),
	'chains hold chains only, in the shape they had', json_encode($listed['chains']));

section('What is a backup is a row; every other file is listed beside them');
$files = BackupListHelper::get_for_node($node, $listed['listings'])['files'];
$shelf = BackupListHelper::backup_rows($listed['chains'], $listed['archives'], $files);
check(count($shelf['rows']) === 27, '26 whole archives and one run', (string)count($shelf['rows']));
check($shelf['rows'][0]['archive']['name'] === $name_at(27) && end($shelf['rows'])['run']['time'] === '2026-03-01T03:00:00Z' && end($shelf['rows'])['archive'] === null,
	'in one order by time, so the first is the last backup and the last the oldest');
check(array_column($shelf['rest'], 'filename') === array($name_at(26)), 'the rest is the archive nobody can open; key files and indexes of whole ones are not listed twice',
	json_encode(array_column($shelf['rest'], 'filename')));
check(BackupListHelper::rehearsal_bytes($a) === 300 + $index_bytes && BackupListHelper::rehearsal_bytes(array('type' => 'database') + $a) === 400 + $index_bytes,
	'a rehearsal needs the download and the site twice over, a dump three times');

// ---------------------------------------------------------------------------
section('A verify is recorded under the names retention reads it by');

$want = $name_at(25);
$data = $ask($node, array('action' => 'verify_backup', 'filename' => $want, 'chain_id' => '', 'profile' => 'manager', 'level' => 2));
check(($data['success'] ?? false) === true, 'the Verify button of a standalone backup sends a job', json_encode($data));
$job = $last_job($data);
$stored = (array)json_decode((string)$job->get('mjb_parameters'), true);
check(($stored['filename'] ?? '') === $want && ($stored['space_id'] ?? 0) === (int)$space->key && ($stored['profile'] ?? '') === 'manager' && !isset($stored['chain_id']),
	'it keeps the archive\'s name, the space it was found in and whose it is', json_encode(array_diff_key($stored, array('artifact_urls' => 1))));
$links = array_keys($stored['artifact_urls'] ?? array());
sort($links);
check($links === array('jy-20260925_030000.objects.json.gz', $want, $want . '.keys.json') && array_keys($stored['epoch_envelope_urls'] ?? array()) === array('epoch-20260901_000000'),
	'and its three links, and its offloaded files\' envelope', json_encode($links));
$end = function (ManagementJob $job, string $result, string $status, string $run) {
	$job->set('mjb_output', "VERIFY_RESULT={$result}\nVERIFY_LEVEL=2\nVERIFY_RUN={$run}\nVERIFY_RUN_TIME=2026-09-25 03:00:00\nVERIFY_ARTIFACTS=1\n"
		. "VERIFY_BYTES=100\nVERIFY_FILES=9\nVERIFY_DURATION=1\n" . ($result === 'fail' ? "VERIFY_REASON=damaged\n" : ''));
	$job->set('mjb_status', $status);
	$job->set('mjb_completed_time', gmdate('Y-m-d H:i:s'));
	$job->save();
	JobResultProcessor::process($job);
};
$end($job, 'pass', 'completed', $want);
$node->load();
check((string)$node->get('mgn_backup_verify_outcome') === 'pass' && strpos((string)$node->get('mgn_backup_verify_message'), '2026-09-25 03:00 UTC') !== false,
	'the node\'s answer is on its card', (string)$node->get('mgn_backup_verify_message'));
check(FleetBackupRetention::verified_chains($node) === array((int)$space->key . '|' . $want => true), 'retention counts it, for that backup in that space',
	json_encode(FleetBackupRetention::verified_chains($node)));
$groups = FleetBackupRetention::group($listed['listings'][(int)$space->key], $mine);
check(FleetBackupRetention::active_verified($node, new StorageSpace($space->key, TRUE), $groups, function () { return true; }) === 'project',
	'as a whole site proven in the space the node backs up to');
$job = $last_job($ask($node, array('action' => 'verify_backup', 'filename' => $want, 'level' => 2, 'space_id' => (int)$space->key)));
$end($job, 'fail', 'failed', $want);
check(FleetBackupRetention::verified_chains($node) === array((int)$space->key . '|' . $want => false), 'a later failure of the same backup undoes it',
	json_encode(FleetBackupRetention::verified_chains($node)));
$job = $last_job($ask($node, array('action' => 'verify_backup', 'filename' => $name_at(27), 'profile' => 'site', 'level' => 2)));
$end($job, 'pass', 'completed', $name_at(27));
check(!isset(FleetBackupRetention::verified_chains($node)[(int)$space->key . '|' . $name_at(27)]), 'and the site\'s own backup counts for none of ours');
$node->set('mgn_agent_version', '1.156.2');
$node->save();
$jobs = (new MultiManagementJob(array('node_id' => $node->key)))->count_all();
$data = $ask($node, array('action' => 'verify_backup', 'filename' => $want, 'profile' => 'manager', 'level' => 2));
check($data['success'] === false && strpos((string)$data['message'], 'cannot verify a standalone backup. Update its agent') !== false
	&& (new MultiManagementJob(array('node_id' => $node->key)))->count_all() === $jobs, 'an agent too old: the sentence, and no job', json_encode($data));
$node->set('mgn_agent_version', JobCommandBuilder::VERIFY_FILENAME_MIN_AGENT_VERSION);
$node->save();

// ---------------------------------------------------------------------------
section('Deleting a standalone backup takes its own files and nothing else');

list($del, $dspace) = $make('delete');
list($other, $ospace) = $make('delete2');
$dir = $dspace->base() . 'manager/';
$it = 'jy-20260901_030000.tar.gz.enc';
$key_file = $it . '.keys.json';
$index = 'jy-20260901_030000.objects.json.gz';
// Everything here begins like it, is another party's, or is a chain's.
$near = array('jy-20260901_030000.1.tar.gz.enc', 'jy-20260901_030000.1.tar.gz.enc.keys.json', 'jy-20260901_030000.1.objects.json.gz',
	'jy-20260901_030000.tar.gz.enc.1', 'jy-20260901_030000.tar.gz.enc.keys.json.old', 'jy-20260901_030000.objects.json.gz.old',
	'jy-20260901_0300001.tar.gz.enc', 'jy-20260901_030000-b.tar.gz.enc', 'jy-20260901_030000.tar.gz.enc.keys.json/deep',
	'chain-20260901_030000/jy-20260901_030000.tar.gz.enc', 'objects/epoch-20260901_000000/jy-20260901_030000.tar.gz.enc.enc');
foreach (array_merge($files_of($it), $near) as $name) { $put($dir . $name); }
foreach ($files_of($it) as $name) { $put($dspace->base() . 'site/' . $name); $put($ospace->base() . 'manager/' . $name); }
$left = $near;
sort($left);
$data = $delete($del, $dspace, $dir . $it);
check(($data['success'] ?? false) === true && $under($dir) === $left, 'the archive, its key file and its index go; every name that only begins the same stays',
	json_encode(array($data, array_diff($under($dir), $left), array_diff($left, $under($dir)))));
check(count($under($dspace->base() . 'site/')) === 3 && count($under($ospace->base() . 'manager/')) === 3, 'and so do the same names in the site\'s folder and another node\'s');
$data = $delete($del, $dspace, $ospace->base() . 'manager/' . $it);
check($data['success'] === false && count($under($ospace->base() . 'manager/')) === 3, 'another node\'s backup is refused', json_encode($data));
$data = $delete($del, $dspace, $dir . $it);
check($data['success'] === false && strpos($data['message'], 'is no longer in backup storage') !== false && $under($dir) === $left, 'asked again, it says it is gone', json_encode($data));

// Two archives of one time share the index's name.
$dump = 'jy-20260901_030000.sql.gz.enc';
foreach (array_merge($files_of($it), array($dump, $dump . '.keys.json')) as $name) { $put($dir . $name); }
$delete($del, $dspace, $dir . $dump);
$here = array_values(array_diff($under($dir), $near));
$whole = $files_of($it);
sort($whole);
check($here === $whole, 'a dump of the same time goes with its key file, and leaves the site backup its index', json_encode($here));
$put($dir . $dump);
$put($dir . $dump . '.keys.json');
$delete($del, $dspace, $dir . $it);
$here = array_values(array_diff($under($dir), $near));
check($here === array($dump, $dump . '.keys.json'), 'and the site backup takes its index though the dump is there', json_encode($here));
$plain = 'jy-20260901_030000.tar.gz';
foreach (array_merge($files_of($it), array($plain)) as $name) { $put($dir . $name); }
$delete($del, $dspace, $dir . $it);
check(in_array($index, $under($dir), true) && in_array($plain, $under($dir), true) && !in_array($it, $under($dir), true),
	'but not where another whole-site archive has the same one', json_encode(array_diff($under($dir), $near)));
foreach (array($dump, $plain) as $name) { $delete($del, $dspace, $dir . $name); }
foreach ($files_of($it) as $name) { $put($dir . $name); }

section('A file nobody may delete yet refuses the whole delete');
$until = gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 86400);
foreach ($files_of($it) as $locked) {
	$lock($dir . $locked, $until);
	$data = $delete($del, $dspace, $dir . $it);
	check($data['success'] === false && strpos($data['message'], $locked . ' is locked in backup storage until ' . substr($until, 0, 10)) !== false
		&& !array_diff($files_of($it), $under($dir)), $locked . ' locked: said with its date, and all three are still there', json_encode($data));
	$lock($dir . $locked, '');
}

section('A failure half way leaves nothing hidden');
// A line break after the date: no header can carry it, so storage enforces
// this lock and does not tell of it, as for a key that may not read locks.
$lock($dir . $key_file, $until . "\nunsaid");
$data = $delete($del, $dspace, $dir . $it);
check($data['success'] === false && strpos($data['message'], 'Still in backup storage: ' . $key_file . ', ' . $index . '.') !== false,
	'the message names what is still there', json_encode($data));
check(!in_array($it, $under($dir), true) && in_array($key_file, $under($dir), true) && in_array($index, $under($dir), true), 'the archive went first: no archive is left that nobody can open');
$now = BackupChainListHelper::for_node($del);
$shelf = BackupListHelper::backup_rows($now['chains'], $now['archives'], BackupListHelper::get_for_node($del, $now['listings'])['files']);
$rest = array_column($shelf['rest'], null, 'cloud_path');
check(isset($rest[$dir . $key_file], $rest[$dir . $index]) && !in_array($dir . $it, array_column(array_filter(array_column($shelf['rows'], 'archive')), 'key'), true),
	'both are listed under Other backup files, beside the site\'s backup of the same name, and the backup is no row', json_encode(array_keys($rest)));
$do = function (string $fn, array $args) { return ' data-t="' . htmlspecialchars($fn . json_encode($args), ENT_QUOTES) . '"'; };
check(strpos(BackupListHelper::file_buttons($rest[$dir . $key_file], true, $do), 'deleteBackup') !== false, 'each with its Delete button');
$lock($dir . $key_file, '');
$data = $delete($del, $dspace, $dir . $it);
check(($data['success'] ?? false) === true && $under($dir) === $left, 'asked again for the backup, the two go', json_encode($data));
foreach (array($key_file, $index) as $name) { $put($dir . $name); }
$delete($del, $dspace, $dir . $key_file);
check(in_array($index, $under($dir), true) && !in_array($key_file, $under($dir), true), 'and one of them by its own name goes alone');
$delete($del, $dspace, $dir . $index);
check($under($dir) === $left, 'as does the other');

section('A file that is not a standalone backup goes alone');
$in_chain = 'chain-20260901_030000/jy-20260901_030000.tar.gz.enc';
$put($dir . $in_chain . '.keys.json');
$delete($del, $dspace, $dir . $in_chain);
check(!in_array($in_chain, $under($dir), true) && in_array($in_chain . '.keys.json', $under($dir), true), 'one inside a chain\'s folder takes nothing with it');

section('One path in two storage spaces is two files');
// A bucket copied to another provider, and the node moved there: the same
// paths in both, each backup with its own Delete.
list($moved, $old) = $make('moved');
$new = StorageSpace::move(StorageSpace::OWNER_NODE, (int)$moved->key, $make_target('B', 'sbt2'));
harness_register_row('sps_storage_spaces', 'sps_storage_space_id', $new->key);
$both = $new->base() . 'manager/';
foreach ($files_of($it) as $name) { $put($both . $name); $put($both . $name, 'x', 'sbt2'); }
$put($both . $dump . '.keys.json');                                // a leftover, in the old space only
$now = BackupChainListHelper::for_node($moved);
$shelf = BackupListHelper::backup_rows($now['chains'], $now['archives'], BackupListHelper::get_for_node($moved, $now['listings'])['files']);
$spaces = array_map(function ($r) { return array($r['archive']['space_id'], $r['file']['space_id'], $r['file']['cloud_path']); }, $shelf['rows']);
sort($spaces);
$expected = array(array((int)$old->key, (int)$old->key, $both . $it), array((int)$new->key, (int)$new->key, $both . $it));
sort($expected);
check($old->base() === $new->base() && $spaces === $expected, 'both copies are rows, each with the space it is in', json_encode($spaces));
check(array_column($shelf['rest'], 'space_id', 'filename') === array($dump . '.keys.json' => (int)$old->key), 'and what is left of another is listed once', json_encode($shelf['rest']));
$args = array();
foreach ($shelf['rows'] as $r) {
	BackupListHelper::file_buttons($r['file'], true, function (string $fn, array $a) use (&$args) { $args[$fn][] = $a; return ''; });
}
check(array_column($args['deleteBackup'], 4) === array_column(array_column($shelf['rows'], 'file'), 'space_id')
	&& array_column($args['downloadBackup'], 2) === array_column($args['deleteBackup'], 4), 'its buttons name that space', json_encode($args));
$data = $delete($moved, $old, $both . $it);
check(($data['success'] ?? false) === true && $under($both) === array($dump . '.keys.json') && count($under($both, 'sbt2')) === 3,
	'and a delete reaches that bucket alone', json_encode(array($data, $under($both), $under($both, 'sbt2'))));

// ---------------------------------------------------------------------------
section('The Backups tab shows them among the backups');

/** The Backups tab's HTML for $node. */
$render = function (ManagedNode $node) {
	$session = SessionControl::get_instance();
	$page = new AdminPage();
	$base_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node->key;
	$page_regex = '/\/admin\/server_manager/';
	$node_name = htmlspecialchars($node->get('mgn_name'));
	$skip_joinery = $node->get('mgn_skip_joinery_checks');
	$may_change = true;
	$dns_box = null;
	$tab = 'backups';
	ob_start();
	try {
		require(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/backups.php'));
	} catch (Throwable $e) {
		ob_end_clean();
		return 'RENDER FAILED: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
	}
	return ob_get_clean();
};
$put($mine . $name_at(24, '.sql.gz.enc'), str_repeat('d', 50));
$put($mine . $name_at(24, '.sql.gz.enc') . '.keys.json', '{}');
$html = $render(new ManagedNode($node->key, TRUE));
check(strpos($html, 'RENDER FAILED') === false, 'the tab renders', substr($html, 0, 400));
/** The table row that holds $text. */
$row = function (string $text) use ($html) {
	foreach (explode('<tr>', $html) as $r) { if (strpos($r, $text) !== false) { return $r; } }
	return '';
};
check(strpos($row('<th>Last backup</th>'), '2026-09-27 03:00') !== false || strpos($row('<th>Last backup</th>'), '2026-09-27T03:00') !== false,
	'Last backup is the newest archive, not the old chain', $row('<th>Last backup</th>'));
check(strpos($row('<th>Oldest backup held</th>'), '2026-03-01') !== false, 'and the oldest is still the chain', $row('<th>Oldest backup held</th>'));
$r25 = $row('<div class="text-muted small svm-break">' . $name_at(25) . '</div>');
check(strpos($r25, '<td>Full') !== false && strpos($r25, '<td>' . BackupChainListHelper::format_size(100 + $index_bytes) . '</td>') !== false, 'its row says Full, with its size', $r25);
check(strpos($r25, 'badge bg-danger">failed') !== false, 'and its newest verify, found by the archive\'s name', $r25);
check(strpos($r25, 'openArchiveVerifyModal') !== false && strpos($r25, '>Verify</button>') !== false && strpos($r25, '>Delete</button>') !== false
	&& strpos($r25, '>Bring back to node</button>') !== false, 'and has Verify, Bring back to node and Delete', $r25);
check(strpos(html_entity_decode($r25, ENT_QUOTES), '["' . $name_at(25) . '","manager",' . (int)$space->key . ',') !== false,
	'Verify names the archive, whose it is and its space', $r25);
check(strpos($r25, 'openChainRestoreModal') === false && strpos($r25, 'stageChain') === false, 'and nothing that asks for a chain');
check(strpos($row($name_at(24, '.sql.gz.enc') . '</div>'), 'Full, database only') !== false, 'a dump says that it is the database only');
check(substr_count($html, 'id="verifyNewestBtn"') === 1 && strpos($row('id="verifyNewestBtn"'), $name_at(27)) !== false, 'one button is the newest backup\'s Verify, and it is that archive\'s');
$rest_box = substr($html, (int)strpos($html, 'Other backup files'));
$rest_box = substr($rest_box, 0, (int)strpos($rest_box, '</table>'));
check(strpos($rest_box, $name_at(26)) !== false && strpos($rest_box, $name_at(25)) === false && substr_count($rest_box, '<tr') === 2,
	'Other backup files holds the archive with no key file, and none of the backups above', $rest_box);

$js = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/assets/js/node-backups.js'));
$missing = array();
preg_match_all('/data-sm-do="([A-Za-z]+)"/', $html, $m);
foreach (array_unique($m[1]) as $fn) { if (!preg_match('/\b' . $fn . '\s*:/', $js)) { $missing[] = $fn; } }
check($m[1] && !$missing, 'every button calls a function the page\'s script has', json_encode($missing));

// Both start hidden, and [hidden] wins over a style: only the attribute shows them.
$js = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/assets/js/node-backups.js'));
check(strpos($js, 'status.style.display') === false && strpos($js, 'err.style.display') === false && strpos($js, 'status.hidden = false') !== false,
	'what a button answers, and the note that nothing was chosen to restore, can be seen');

harness_finish();
