<?php
/** @joinery-test
 * name: beta_permissions
 * tier: test-db
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/install.sh, maintenance_scripts/install_tools/_site_init.sh, includes/BetaPermissions.php, includes/setup_steps/beta_permissions.php, logic/setup_logic.php]
 */
/**
 * The site's side of specs/implemented/beta_break_glass_root_access.md (4.1, 4.2): what
 * the owner lets a management node keep while Joinery is in beta.
 *
 *   - beta_root_access (on) and beta_root_access_offered (empty) are declared
 *     managed; the page reads them with the agent's spellings
 *   - the Beta permissions step is a site step after the welcome, with no
 *     "Not now", green once answered
 *   - its save writes log access, and emergency root access only where the
 *     install offered it; off is permanent, and a save asking for it back is
 *     refused
 *   - the Management Node page's root_access_off turns it off, and nothing
 *     there turns it on
 *   - install.sh site --beta-root-access reaches _site_init.sh on Docker and
 *     on bare metal, which writes beta_root_access_offered
 *   - the step is Help from Joinery (specs/wizard_help_from_getjoinery.md):
 *     Connect saves the log box alone and asks the agent to join services_url;
 *     its page shows each join state; every box starts unticked
 *
 * Rows go to the test database and are deleted.
 *
 * @version 1.1 - Help from getjoinery: Connect, the join states on the page (failed and rejected too), every box unticked until answered
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
harness_test_mode();
require_once(PathHelper::getIncludePath('includes/BetaPermissions.php'));
require_once(PathHelper::getIncludePath('includes/SettingsDeclarations.php'));

$db = DbConnector::get_instance()->get_db_link();
$stored = function (string $name) use ($db) {
	$q = $db->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$q->execute(array($name));
	$v = $q->fetchColumn();
	return $v === false ? null : (string)$v;
};
$before = array();
foreach (array('beta_root_access', 'beta_root_access_offered', 'agent_log_access', 'agent_log_access_notice_seen', 'problem_reports_auto_send',
		'agent_join_request', 'agent_join_state', 'setup_progress_report', 'manager_backups') as $name) {
	$before[$name] = $stored($name);
}
harness_defer(function () use ($before) {
	foreach ($before as $name => $value) {
		Setting::put($name, $value ?? '');
	}
	$q = DbConnector::get_instance()->get_db_link()->prepare("DELETE FROM sud_setup_decisions WHERE sud_step_key = 'beta_permissions'");
	$q->execute();
});
// A run starts from the factory state: no answer yet.
$db->prepare("DELETE FROM sud_setup_decisions WHERE sud_step_key = 'beta_permissions'")->execute();
Setting::put('beta_root_access', '1');
Setting::put('beta_root_access_offered', '');
Setting::put('agent_log_access', '1');
Setting::put('agent_join_request', '');
Setting::put('agent_join_state', '');
Setting::put('manager_backups', '');

// The step's page as the wizard includes it, for the state it is in now.
$render_step = function () {
	$page = new class { public function getFormWriter($id = 'form1', $options = array()) { return new FormWriterV2HTML5($id, $options); } };
	$settings = Globalvars::get_instance();
	ob_start();
	include(PathHelper::getIncludePath('includes/setup_steps/beta_permissions.php'));
	return (string)ob_get_clean();
};

// ======================================================================
section('The settings are declared managed, on and not offered by default');
// ======================================================================
$d = SettingsDeclarations::get('beta_root_access');
check($d && !empty($d['managed']) && (string)$d['default'] === '1', 'beta_root_access is managed and on by default');
$d = SettingsDeclarations::get('beta_root_access_offered');
check($d && !empty($d['managed']) && (string)$d['default'] === '', 'beta_root_access_offered is managed and empty by default');
foreach (array('1', 'true', 'yes', 'on', ' On ') as $v) {
	check(BetaPermissions::switch_on($v), "'$v' reads on, as the agent reads it");
}
foreach (array('', '0', 'off', 'no', 'false') as $v) {
	check(!BetaPermissions::switch_on($v), "'$v' reads off, as the agent reads it");
}

// ======================================================================
section('The Beta permissions step');
// ======================================================================
$step = SetupSteps::get('beta_permissions');
check($step && ($step['scope'] ?? '') === 'site', 'a site step, for the owner only');
$welcome = SetupSteps::get('welcome');
$https = SetupSteps::get('https');
check($step && (int)$step['order'] > (int)$welcome['order'] && (int)$step['order'] < (int)$https['order'], 'right after the welcome');
check($step && empty($step['decision']), 'with no "Not now": the step is itself the question');
check($step && call_user_func($step['status'], null) === SetupSteps::STATUS_NONE, 'not green before it is answered');

$owner = make_user('BetaPerm', 10);
$_SESSION['usr_user_id'] = (int)$owner->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 10;
SetupSteps::resetViewer();

// ======================================================================
section('A self-hosted site: log access only');
// ======================================================================
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic', array('action' => 'beta_permissions_save'), 'POST');
check(is_string($res->redirect) && strpos($res->redirect, '/setup?step=') === 0, 'the save moves to the next step',
	'redirect: ' . var_export($res->redirect, true) . ' error: ' . var_export($res->error, true));
check($stored('agent_log_access') === '' && $stored('agent_log_access_notice_seen') === '1',
	'an unchecked log access turns it off, and counts as having seen its notice');
check($stored('beta_root_access') === '1', 'emergency root access is not touched where the install did not offer it');
check($stored('problem_reports_auto_send') === '0', 'automatic problem reports stay off unless ticked');
check(call_user_func($step['status'], null) === SetupSteps::STATUS_GREEN, 'the step is green once answered');

// ======================================================================
section('Offered: on until the owner unchecks it, and off for good');
// ======================================================================
Setting::put('beta_root_access_offered', '1');
check(BetaPermissions::root_access_offered(), 'the install offered it');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'keep_root_access' => '1', 'allow_log_access' => '1'), 'POST');
check($stored('beta_root_access') === '1' && $stored('agent_log_access') === '1', 'kept checked, both stay on',
	'error: ' . var_export($res->error, true));
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'keep_root_access' => '1', 'allow_log_access' => '1', 'allow_auto_reports' => '1'), 'POST');
check($stored('problem_reports_auto_send') === '1', 'ticked, automatic problem reports are on');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'allow_log_access' => '1'), 'POST');
check($stored('beta_root_access') === '0' && !BetaPermissions::root_access_on(), 'unchecked, emergency root access is off');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'keep_root_access' => '1', 'allow_log_access' => '1'), 'POST');
check($stored('beta_root_access') === '0', 'a save asking for it back leaves it off');
check(BetaPermissions::set_root_access(true) !== null, 'and the writer refuses it, saying it cannot be undone');

// ======================================================================
section('The Management Node page turns it off, and nothing there turns it on');
// ======================================================================
Setting::put('beta_root_access', '1');
$_SERVER['REQUEST_URI'] = '/admin/admin_management_node';   // the page remembers where it was
$res = harness_call_logic('adm/logic/admin_management_node_logic.php', 'admin_management_node_logic',
	array('action' => 'root_access_off'), 'POST');
check($res->redirect === '/admin/admin_management_node?root=off' && $stored('beta_root_access') === '0',
	'root_access_off turns it off', 'redirect: ' . var_export($res->redirect, true));
$logic_src = (string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
check(strpos($logic_src, "'root_access_on'") === false, 'there is no root_access_on action');

// ======================================================================
section('Help from Joinery: Connect asks the agent to join getjoinery');
// ======================================================================
check($step && $step['title'] === 'Help from Joinery' && !empty($step['render_when_done']),
	'the step is Help from Joinery, and stays up once answered');
$db->prepare("DELETE FROM sud_setup_decisions WHERE sud_step_key = 'beta_permissions'")->execute();
Setting::put('beta_root_access', '1');
Setting::put('beta_root_access_offered', '1');
Setting::put('agent_log_access', '');
$html = $render_step();
check(strpos($html, 'Connect to getjoinery') !== false && strpos($html, 'name="btn_help_connect"') !== false,
	'not connected: the page offers Connect');
check(strpos($html, 'What we can do') !== false && strpos($html, 'class="is-no"') !== false
	&& strpos($html, 'Joinery can do automatic updates and maintenance') === false,
	'what it sees and does shows as two groups, with no intro above them');
check(strpos($html, 'name="allow_log_access"') === false && strpos($html, 'name="btn_beta_permissions"') === false,
	'and Connect is its one action: no boxes and no Save and continue until the site has asked to connect');
Setting::put('agent_log_access_notice_seen', '');
Setting::put('problem_reports_auto_send', '0');
$services = rtrim((string)Globalvars::get_instance()->get_setting('services_url'), '/');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'btn_help_connect' => '1', 'allow_log_access' => '1'), 'POST');
$req = json_decode((string)$stored('agent_join_request'), true);
check($res->redirect === '/setup?step=beta_permissions' && is_array($req) && ($req['url'] ?? '') === $services,
	'Connect records a join request for services_url and comes back to the step',
	'redirect: ' . var_export($res->redirect, true) . ' error: ' . var_export($res->error ?? null, true) . ' request: ' . $stored('agent_join_request'));
check($stored('agent_log_access') === '' && $stored('agent_log_access_notice_seen') === '', 'it saves no box: the log switch is untouched');
check($stored('manager_backups') === 'none', 'and records that the management node does not take its backups until the bundle shows');
check($stored('beta_root_access') === '1', 'and leaves emergency root access alone: Connect never retires the password');
check(!SetupSteps::hasDecision('beta_permissions', NULL), 'the step is not answered by Connect');
check((string)$stored('setup_progress_report') !== '', 'the save records the setup progress report');
$html = $render_step();
check(strpos($html, 'Connecting...') !== false, 'asked, no key yet: the page says it is connecting');
check(strpos($html, 'name="btn_help_connect"') === false && strpos($html, 'name="btn_beta_permissions"') !== false,
	'and Save and continue is now its one action');
check(preg_match('/name="keep_root_access"[^>]*checked/', $html) !== 1,
	'emergency root access starts unticked until the step is answered');
check(preg_match('/name="allow_log_access"[^>]*checked/', $html) === 1 && preg_match('/name="allow_auto_reports"[^>]*checked/', $html) === 1,
	'the log box and the reports box show ticked until the owner has answered them');
BetaPermissions::set_log_access(false);
check(preg_match('/name="allow_log_access"[^>]*checked/', $render_step()) !== 1,
	'a log box the owner turned off shows unticked');

Setting::put('agent_join_state', json_encode(array('status' => 'pending', 'url' => $services, 'fingerprint' => 'ab12cd34ef56ab78')));
$html = $render_step();
check(strpos($html, 'Finish connecting on getjoinery') !== false
	&& strpos($html, htmlspecialchars($services . '/profile/server_manager?claim=ab12cd34ef56ab78')) !== false,
	'waiting: the page links to getjoinery to finish, with the fingerprint');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'btn_help_connect' => '1'), 'POST');
check($res->redirect === null && strpos((string)($res->data['error'] ?? ''), 'already') !== false,
	'a second Connect while one waits is refused, saying why', var_export($res->data['error'] ?? null, true));

Setting::put('agent_join_state', json_encode(array('status' => 'connected', 'url' => $services)));
check(strpos($render_step(), 'Connected to getjoinery.') !== false, 'connected to getjoinery: the page says so');
Setting::put('agent_join_state', json_encode(array('status' => 'connected', 'url' => 'https://manage.example.org')));
$html = $render_step();
check(strpos($html, 'Managed by <code>manage.example.org</code>') !== false && strpos($html, 'name="btn_help_connect"') === false,
	'another management node: named, with no Connect');
foreach (array('error' => 'could not reach getjoinery', 'rejected' => 'was rejected') as $failed_status => $words) {
	Setting::put('agent_join_state', json_encode(array('status' => $failed_status, 'url' => $services, 'error' => 'connection refused')));
	Setting::put('agent_join_request', json_encode(array('url' => $services, 'requested_time' => gmdate('Y-m-d H:i:s'))));
	$html = $render_step();
	check(strpos($html, $words) !== false && strpos($html, 'name="btn_help_connect"') !== false && strpos($html, 'Connecting...') === false,
		"a join that ended $failed_status says so and offers Connect again, never Connecting for ever");
}
Setting::put('agent_join_state', json_encode(array('status' => 'pending', 'url' => 'http://plain.example.org', 'fingerprint' => 'ab12cd34ef56ab78')));
check(strpos($render_step(), 'Finish connecting on getjoinery') === false, 'a claim address on plain http gets no Finish link');

$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'keep_root_access' => '1'), 'POST');
check(BetaPermissions::root_access_on() && SetupSteps::hasDecision('beta_permissions', NULL), 'kept on Save and continue');
check(preg_match('/name="keep_root_access"[^>]*checked/', $render_step()) === 1, 'answered and kept: the box shows ticked');
Setting::put('agent_join_request', '');
Setting::put('agent_join_state', '');

unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
SetupSteps::resetViewer();

// ======================================================================
section('install.sh site --beta-root-access reaches _site_init.sh');
// ======================================================================
$tools = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/';
$install = (string)file_get_contents($tools . 'install.sh');
$init = (string)file_get_contents($tools . '_site_init.sh');
check(preg_match('/--beta-root-access\)\s+BETA_ROOT_ACCESS=1/', $install) === 1, 'install.sh site takes --beta-root-access');
check(strpos($install, 'export JOINERY_BETA_ROOT_ACCESS=1') !== false, 'and exports it for _site_init.sh on bare metal');
check(preg_match('/SITE_INIT_ENV_INPUTS=\([^)]*JOINERY_BETA_ROOT_ACCESS/s', $install) === 1,
	'and lists it among the inputs a container\'s env file carries');
check(strpos($init, "\"UPDATE stg_settings SET stg_value = '1' WHERE stg_name = 'beta_root_access_offered';\"") !== false
	&& strpos($init, "SELECT 'beta_root_access_offered', '1'") !== false,
	'_site_init.sh writes beta_root_access_offered = 1, update then insert');

harness_finish();
