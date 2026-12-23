<?php
/** @joinery-test
 * name: api_keys_tab
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/server_manager/includes/node_detail_tabs/api_keys.php, public_html/plugins/server_manager/logic/node_detail_actions_logic.php, public_html/plugins/server_manager/includes/JobCommandBuilder.php, public_html/includes/management_api/health_handler.php]
 */
/**
 * The node page's API Keys tab, rendered for fixture nodes, and what saving a
 * credential and disconnecting the agent answer. No operation has an SSH
 * implementation and no job travels over the management API, so nothing here may
 * say that work goes by either.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('includes/AdminPage.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/node_detail_actions_logic.php'));
require_once(PathHelper::getIncludePath('includes/management_api/health_handler.php'));

$admin = make_user('ApiKeysTab', 10);
$session = SessionControl::get_instance();
$_SESSION['usr_user_id'] = $admin->key;
$_SESSION['permission'] = 10;
$_SESSION['loggedin'] = true;

$make = function (string $label, bool $paired) {
	$node = new ManagedNode(NULL);
	$node->set('mgn_name', harness_fixture_name($label . ' ' . getmypid()));
	$node->set('mgn_slug', 'harnesstest-' . $label . '-' . getmypid());
	$node->set('mgn_host', '192.0.2.45');
	if ($paired) {
		$node->set('mgn_agent_public_key', base64_encode(random_bytes(32)));
		$node->set('mgn_agent_version', AgentVocabulary::FLOOR);
	}
	$node->save();
	$node->load();
	harness_register_model('ManagedNode', $node->key);
	return $node;
};
/** The tab's HTML for $node, as node_detail.php includes it. */
$render = function (ManagedNode $node) use ($session) {
	$page = new AdminPage();
	$base_url = '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node->key;
	ob_start();
	try {
		require(PathHelper::getIncludePath('plugins/server_manager/includes/node_detail_tabs/api_keys.php'));
	} catch (Throwable $e) {
		ob_end_clean();
		return 'RENDER FAILED: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
	}
	return (string)ob_get_clean();
};
/** What the page says after $action is posted for $node. */
$post = function (ManagedNode $node, array $fields) use ($session) {
	$_SESSION['saved_messages'] = array();
	$_POST = $fields + array(SmAdminCsrf::FIELD => SmAdminCsrf::token());
	NodeDetailActions::dispatch($node, $session, '/admin/server_manager/node_detail?mgn_managed_node_id=' . $node->key, '/\/admin\/server_manager/');
	$_POST = array();
	return implode(' ', array_map(function ($m) { return (string)$m->message; }, $_SESSION['saved_messages']));
};

section('No operation goes over SSH');
$ssh = array_values(preg_grep('/^build_[a-z0-9_]+_ssh$/', get_class_methods('JobCommandBuilder')));
check($ssh === array(), 'JobCommandBuilder has no SSH implementation of any operation (with one, the words below need another look)', implode(', ', $ssh));

section('The tab says how the node is reached');
$paired = $make('paired', true);
$plain = $make('plain', false);
$html = $render($paired);
check(strpos($html, 'RENDER FAILED') === false && strpos($html, 'Agent Channel') !== false, 'it renders for a paired node', substr($html, 0, 300));
check(stripos($html, 'SSH') === false, 'and never names SSH');
check(strpos($html, 'jobs run through its agent and no other way') !== false && strpos($html, 'No job can run on it until its agent pairs again') !== false,
	'its jobs run through its agent, and stop with a disconnect');
$html = $render($plain);
check(strpos($html, 'RENDER FAILED') === false && stripos($html, 'SSH') === false, 'nor for a node with no agent', substr($html, 0, 300));
check(strpos($html, 'Not configured') !== false && strpos($html, 'The dashboard asks only whether the site answers') !== false,
	'with no credential, what is read without one is said');

section('And so do the two actions');
$said = $post($plain, array('action' => 'save_api_credential', 'mgn_api_public_key' => ''));
check(strpos($said, 'API credential saved.') === 0 && stripos($said, 'SSH') === false, 'saving no credential', $said);
$said = $post($paired, array('action' => 'unpair_agent'));
check($said === 'Agent disconnected. No job can run on this node until its agent pairs again.', 'disconnecting the agent', $said);
$paired->load();
check(!JobCommandBuilder::has_agent_channel($paired) && !JobCommandBuilder::can_run($paired, 'site_log'), 'which is so: the node can be asked nothing');

section('The health endpoint');
$meta = health_handler_api();
check(stripos($meta['description'], 'SSH') === false && array_keys(health_handler(null)) === array('ok', 'version')
	&& strpos($meta['description'], 'version') !== false, 'is described by what it answers', $meta['description']);

harness_finish();
