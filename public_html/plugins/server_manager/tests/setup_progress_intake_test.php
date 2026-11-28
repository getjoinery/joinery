<?php
/** @joinery-test
 * name: setup_progress_intake
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/includes/AgentChannelEndpoint.php, plugins/server_manager/includes/SetupProgressView.php, plugins/server_manager/data/managed_nodes_class.php]
 */
/**
 * A site's setup progress on the management node
 * (specs/wizard_help_from_getjoinery.md, section 3): the poll may carry
 * setup_progress, bounded; what is stored is rebuilt from closed sets as if
 * from an attacker; the node's Overview shows it as one Setup line.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

// ======================================================================
section('The poll may carry it, bounded');
// ======================================================================
$spec = AgentChannelEndpoint::claim_request_spec();
check(($spec['setup_progress']['type'] ?? '') === 'object' && (int)($spec['setup_progress']['max'] ?? 0) === 8192,
	'setup_progress is a declared object, with twice the room the agent ever sends (4 KiB)');
$claim = array('node_id' => 7, 'agent_version' => '1.138.0',
	'setup_progress' => array('checked' => '2026-11-28 18:00:00', 'steps' => array(array('key' => 'welcome', 'state' => 'done')), 'install' => array()));
check(AgentChannelEndpoint::validation_error($claim, $spec) === null, 'a claim carrying it is accepted',
	(string)AgentChannelEndpoint::validation_error($claim, $spec));
$claim['setup_progress'] = array('steps' => array(array('key' => str_repeat('a', 4100), 'state' => 'done')));
check(AgentChannelEndpoint::validation_error($claim, $spec) === null, 'a record a little past the agent\'s bound still passes');
$claim['setup_progress'] = array('steps' => array(array('key' => str_repeat('a', 9000), 'state' => 'done')));
check(AgentChannelEndpoint::validation_error($claim, $spec) !== null, 'one past the plane\'s cap is refused');

// ======================================================================
section('What is stored is rebuilt from closed sets');
// ======================================================================
$stored = json_decode(AgentChannelEndpoint::setup_progress_of(array(
	'checked' => '2026-11-28 18:00:00',
	'steps' => array(
		array('key' => 'welcome', 'state' => 'done'),
		array('key' => 'mail_send', 'state' => 'open'),
		array('key' => '<b>x</b>', 'state' => 'done'),
		array('key' => 'backups', 'state' => 'exploded'),
		'not a row',
	),
	'install' => array(array('key' => 'plugins', 'outcome' => 'failed', 'text' => 'words'), array('key' => 'mail', 'outcome' => 'odd')),
	'extra' => 'dropped',
)), true);
check($stored['steps'] === array(array('key' => 'welcome', 'state' => 'done'), array('key' => 'mail_send', 'state' => 'open')),
	'only steps with a safe key and a known state are kept', json_encode($stored['steps']));
check($stored['install'] === array(array('key' => 'plugins', 'outcome' => 'failed')), 'only install lines with a known outcome, and no text');
check(!isset($stored['extra']) && $stored['checked'] === '2026-11-28 18:00:00', 'nothing else rides along');
check(json_decode(AgentChannelEndpoint::setup_progress_of(array('checked' => 'yesterday')), true)['checked'] === '',
	'a time in any other shape is dropped');
$nl = json_decode(AgentChannelEndpoint::setup_progress_of(array('checked' => "2026-11-28 18:00:00\n",
	'steps' => array(array('key' => "welcome\n", 'state' => 'done')))), true);
check($nl['checked'] === '' && $nl['steps'] === array(), 'a trailing newline is not let through, in a key or the time');

// ======================================================================
section('The Setup line');
// ======================================================================
$node = new ManagedNode(NULL);
$node->set('mgn_site_url', 'https://site.example.org');
$row = SetupProgressView::row($node);
check($row !== null && $row['tone'] === 'info' && strpos($row['summary'], 'Not reported') === 0, 'nothing reported yet: grey, says so');

$node->set('mgn_setup_progress', AgentChannelEndpoint::setup_progress_of(array('steps' => array(
	array('key' => 'welcome', 'state' => 'done'), array('key' => 'mail_send', 'state' => 'open'),
	array('key' => 'backups', 'state' => 'partly'), array('key' => 'calendar', 'state' => 'skipped')))));
$row = SetupProgressView::row($node);
$mail_title = SetupProgressView::title('mail_send');
check($row['tone'] === 'warn' && strpos($row['summary'], '2 of 4 steps open: ' . htmlspecialchars($mail_title)) === 0,
	'open steps: amber, counted and named by their titles', $row['summary']);

$node->set('mgn_setup_progress', AgentChannelEndpoint::setup_progress_of(array(
	'steps' => array(array('key' => 'welcome', 'state' => 'done')),
	'install' => array(array('key' => 'plugins', 'outcome' => 'failed')))));
$row = SetupProgressView::row($node);
check($row['tone'] === 'bad' && strpos($row['summary'], 'Plugins did not install') === 0, 'an install failure: red, in words', $row['summary']);

$node->set('mgn_setup_progress', AgentChannelEndpoint::setup_progress_of(array('steps' => array(
	array('key' => 'welcome', 'state' => 'done'), array('key' => 'calendar', 'state' => 'skipped')))));
check(SetupProgressView::row($node)['tone'] === 'ok', 'all done or skipped: green');
$node->set('mgn_setup_progress', AgentChannelEndpoint::setup_progress_of(array(
	'steps' => array(array('key' => 'welcome', 'state' => 'done')),
	'install' => array(array('key' => 'mail', 'outcome' => 'partial')))));
$row = SetupProgressView::row($node);
check($row['tone'] === 'warn' && strpos($row['summary'], 'Email partly set up at install') === 0, 'an install line left partial: amber, named', $row['summary']);
check(SetupProgressView::title('no_such_step') === 'No such step', 'a step this site does not know is named by its key');

$bare = new ManagedNode(NULL);
check(SetupProgressView::row($bare) === null, 'a node with no site has no Setup line');
$joined = new ManagedNode(NULL);
$joined->set('mgn_setup_progress', AgentChannelEndpoint::setup_progress_of(array('steps' => array(array('key' => 'welcome', 'state' => 'open')))));
check(SetupProgressView::row($joined) !== null, 'a just-joined server with a report but no site address yet has its Setup line');
$rooted = new ManagedNode(NULL);
$rooted->set('mgn_web_root', '/var/www/html/x/public_html');
check(SetupProgressView::row($rooted)['tone'] === 'info', 'and one with only a web root says not reported yet');

harness_finish();
