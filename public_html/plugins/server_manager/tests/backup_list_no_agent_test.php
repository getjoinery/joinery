<?php
/** @joinery-test
 * name: backup_list_no_agent
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/logic/backup_actions_logic.php, public_html/plugins/server_manager/includes/node_detail_tabs/backups.php, public_html/plugins/server_manager/assets/js/node-backups.js]
 */
/**
 * A machine with no agent cannot list or delete the files in its backup
 * folder. Asking says so; it is not an error of this site's, and the Backups
 * page does not ask by itself.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/backup_actions_logic.php'));

$admin = make_user('BackupListNoAgent', 10);
$session = SessionControl::get_instance();
$_SESSION['usr_user_id'] = $admin->key;
$_SESSION['permission'] = 10;
$_SESSION['loggedin'] = true;

$node = new ManagedNode(NULL);
$node->set('mgn_name', 'HarnessTest no agent ' . getmypid());
$node->set('mgn_slug', 'harnesstest-no-agent-' . getmypid());
$node->set('mgn_host', '192.0.2.44');
$node->save();
harness_register_model('ManagedNode', $node->key);
$jobs = function () use ($node) { return (new MultiManagementJob(array('node_id' => $node->key)))->count_all(); };

section('Asking says why, and files nothing');
$no_agent = 'This server has no agent connected, so its own backups cannot be ';
$got = backup_actions_logic(array('action' => 'refresh_list', 'node_id' => $node->key))->data;
check($got['success'] === false && $got['message'] === $no_agent . 'listed.', 'a scan', json_encode($got));
$got = backup_actions_logic(array('action' => 'delete_file', 'node_id' => $node->key, 'local_path' => '/backups/a.sql.gz'))->data;
check($got['success'] === false && $got['message'] === $no_agent . 'deleted.', 'a delete on the server', json_encode($got));
check($jobs() === 0, 'no job was made', (string)$jobs());

section('A file in both places: refused before the cloud copy is touched');
// This node has no storage, so the cloud half, had it run first, would say so.
$got = backup_actions_logic(array('action' => 'delete_file', 'node_id' => $node->key, 'target' => 'both',
	'local_path' => '/backups/a.sql.gz', 'cloud_path' => 'joinery-backups/x/a.sql.gz'))->data;
check($got['success'] === false && $got['message'] === $no_agent . 'deleted.', 'the refusal is the server\'s, not the storage\'s', json_encode($got));
$got = backup_actions_logic(array('action' => 'delete_file', 'node_id' => $node->key, 'target' => 'cloud',
	'local_path' => '/backups/a.sql.gz', 'cloud_path' => 'joinery-backups/x/a.sql.gz'))->data;
check(strpos($got['message'], 'no backup storage') !== false, 'the cloud copy alone still goes to the storage', json_encode($got));

section('The page says it, and does not ask by itself');
$tab = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/backups.php'));
$js = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/assets/js/node-backups.js'));
check((bool)preg_match("/\\\$scan_by_itself = JobCommandBuilder::no_backup_word\\(\\\$node, 'list_backups'\\) === ''\\s*&& !\\(\\\$bk_last/", $tab)
	&& strpos($tab, "'scan_by_itself'") !== false && strpos($js, 'BK.scan_by_itself') !== false,
	'only a server that can scan, and whose last scan did not fail, is asked');

harness_finish();
