<?php
/** @joinery-test
 * name: backup_list_no_agent
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/logic/backup_actions_logic.php, public_html/plugins/server_manager/includes/node_detail_tabs/backups.php, public_html/plugins/server_manager/assets/js/node-backups.js, public_html/plugins/server_manager/includes/JobCommandBuilder.php, public_html/plugins/server_manager/includes/AgentVocabulary.php]
 */
/**
 * A machine with no agent cannot list or delete the files in its backup
 * folder. Asking says so; it is not an error of this site's, and the Backups
 * page does not ask by itself. One whose agent has not said yet what it can do
 * is told so, and is called too old only when it is.
 *
 * @version 1.2 - what is said of an agent that has not checked in, one below the floor, and one without the words
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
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
$node->set('mgn_name', harness_fixture_name('no agent ' . getmypid()));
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

section('With an agent, the words are true of that agent');
$ask = function (array $fields) use ($node) {
	foreach ($fields as $k => $v) { $node->set($k, $v); }
	$node->save();
	$said = array();
	foreach (array(array('action' => 'refresh_list'), array('action' => 'delete_file', 'local_path' => '/backups/a.sql.gz')) as $in) {
		$said[] = (string)(backup_actions_logic($in + array('node_id' => $node->key))->data['message'] ?? '');
	}
	return $said;
};
$cannot = array(', so its own backups cannot be listed.', ', so its own backups cannot be deleted.');
$expect = function (string $why) use ($cannot) { return array($why . $cannot[0], $why . $cannot[1]); };
// Pairing records the agent's key and version; its words come with its first check-in.
$said = $ask(array('mgn_agent_public_key' => base64_encode(random_bytes(32)), 'mgn_agent_version' => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => null));
check($said === $expect('The agent on this server has not said yet what it can do (it does at its next check-in)'),
	'paired and not checked in yet: that, and never that it is too old', json_encode($said));
$said = $ask(array('mgn_agent_version' => '1.0.0'));
check($said === $expect('The agent on this server is too old for it'), 'an agent below the floor is too old', json_encode($said));
$said = $ask(array('mgn_agent_version' => AgentVocabulary::FLOOR, 'mgn_agent_primitives' => 'check_status,host_report'));
check($said === $expect('The agent on this server does not offer it'),
	'one at the floor that named its words, without these, is not called too old', json_encode($said));
check($jobs() === 0, 'still no job was made', (string)$jobs());
$node->set('mgn_agent_primitives', 'check_status,list_backups,delete_backup');
check(JobCommandBuilder::no_backup_word($node, 'list_backups') === '' && JobCommandBuilder::no_backup_word($node, 'delete_backup') === '',
	'and one that has the words is not refused');
$node->set('mgn_agent_public_key', null);
$node->set('mgn_agent_primitives', null);
$node->save();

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
