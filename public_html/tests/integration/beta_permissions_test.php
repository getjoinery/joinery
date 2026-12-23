<?php
/** @joinery-test
 * name: beta_permissions
 * tier: test-db
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/install.sh, maintenance_scripts/install_tools/_site_init.sh, includes/BetaPermissions.php, includes/setup_steps/beta_permissions.php, logic/setup_logic.php, views/terms-accept.php]
 */
/**
 * The setup wizard's Help from Joinery step (specs/wizard_help_from_getjoinery.md):
 * what the owner lets a management node do.
 *
 *   - the page reads its switches with the agent's spellings
 *   - the step is a site step after the welcome, with no "Not now", green
 *     once answered
 *   - its save writes log access and automatic problem reports
 *   - Connect saves no box and asks the agent to join services_url; its page
 *     shows each join state; both boxes show ticked until answered
 *   - a hosted site names the management node that manages it, on the step,
 *     in Connect's refusal and on the terms page
 *   - no setting, box or action offers emergency root access
 *     (specs/remove_emergency_root_access.md), and install.sh site
 *     --beta-root-access is accepted and does nothing
 *
 * Rows go to the test database and are deleted.
 *
 * @version 1.3 - a hosted site names the management node that manages it
 * @version 1.2 - emergency root access is gone: its cases go, and its absence is checked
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
foreach (array('agent_log_access', 'agent_log_access_notice_seen', 'problem_reports_auto_send',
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
section('The switches read as the agent reads them, and none offers emergency root access');
// ======================================================================
foreach (array('beta_root_access', 'beta_root_access_offered') as $gone_setting) {
	check(SettingsDeclarations::get($gone_setting) === null, $gone_setting . ' is not a setting');
}
foreach (array('root_access_offered', 'root_access_on', 'set_root_access') as $gone_method) {
	check(!method_exists('BetaPermissions', $gone_method), 'BetaPermissions::' . $gone_method . ' no longer exists');
}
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
check($stored('problem_reports_auto_send') === '0', 'automatic problem reports stay off unless ticked');
check(call_user_func($step['status'], null) === SetupSteps::STATUS_GREEN, 'the step is green once answered');

// ======================================================================
section('Ticked boxes are saved');
// ======================================================================
$root_row_before = $stored('beta_root_access');
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'keep_root_access' => '1', 'allow_log_access' => '1', 'allow_auto_reports' => '1'), 'POST');
$root_row_after = $stored('beta_root_access');
check($stored('agent_log_access') === '1' && $stored('problem_reports_auto_send') === '1', 'ticked, log access and automatic problem reports are on',
	'error: ' . var_export($res->error, true));
check($root_row_after === $root_row_before, 'and a keep_root_access sent with it writes no setting');
$_SERVER['REQUEST_URI'] = '/admin/admin_management_node';   // the page remembers where it was
$logic_src = (string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
check(strpos($logic_src, "'root_access_off'") === false && strpos($logic_src, "'root_access_on'") === false,
	'the Management Node page has no root access action');

// ======================================================================
section('Help from Joinery: Connect asks the agent to join getjoinery');
// ======================================================================
check($step && $step['title'] === 'Help from Joinery' && !empty($step['render_when_done']),
	'the step is Help from Joinery, and stays up once answered');
$db->prepare("DELETE FROM sud_setup_decisions WHERE sud_step_key = 'beta_permissions'")->execute();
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
// The name the step gives a management node: getjoinery for its own, else the host.
$named = function (string $url): string {
	$host = strtolower((string)parse_url($url, PHP_URL_HOST));
	return $host === 'getjoinery.com' ? 'getjoinery' : $host;
};
$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save', 'btn_help_connect' => '1', 'allow_log_access' => '1'), 'POST');
$req = json_decode((string)$stored('agent_join_request'), true);
check($res->redirect === '/setup?step=beta_permissions' && is_array($req) && ($req['url'] ?? '') === $services,
	'Connect records a join request for services_url and comes back to the step',
	'redirect: ' . var_export($res->redirect, true) . ' error: ' . var_export($res->error ?? null, true) . ' request: ' . $stored('agent_join_request'));
check($stored('agent_log_access') === '' && $stored('agent_log_access_notice_seen') === '', 'it saves no box: the log switch is untouched');
check($stored('manager_backups') === 'none', 'and records that the management node does not take its backups until the bundle shows');
check(!SetupSteps::hasDecision('beta_permissions', NULL), 'the step is not answered by Connect');
check((string)$stored('setup_progress_report') !== '', 'the save records the setup progress report');
$html = $render_step();
check(strpos($html, 'Connecting...') !== false, 'asked, no key yet: the page says it is connecting');
check(strpos($html, 'name="btn_help_connect"') === false && strpos($html, 'name="btn_beta_permissions"') !== false,
	'and Save and continue is now its one action');
check(strpos($html, 'keep_root_access') === false && stripos($html, 'root access') === false,
	'the step has no emergency root access box');
check(preg_match('/name="allow_log_access"[^>]*checked/', $html) === 1 && preg_match('/name="allow_auto_reports"[^>]*checked/', $html) === 1,
	'the log box and the reports box show ticked until the owner has answered them');
BetaPermissions::set_log_access(false);
check(preg_match('/name="allow_log_access"[^>]*checked/', $render_step()) !== 1,
	'a log box the owner turned off shows unticked');

Setting::put('agent_join_state', json_encode(array('status' => 'pending', 'url' => $services, 'fingerprint' => 'ab12cd34ef56ab78')));
$html = $render_step();
check(strpos($html, 'Finish connecting on ' . $named($services)) !== false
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
foreach (array('error' => 'could not reach ' . $named($services), 'rejected' => 'was rejected') as $failed_status => $words) {
	Setting::put('agent_join_state', json_encode(array('status' => $failed_status, 'url' => $services, 'error' => 'connection refused')));
	Setting::put('agent_join_request', json_encode(array('url' => $services, 'requested_time' => gmdate('Y-m-d H:i:s'))));
	$html = $render_step();
	check(strpos($html, $words) !== false && strpos($html, 'name="btn_help_connect"') !== false && strpos($html, 'Connecting...') === false,
		"a join that ended $failed_status says so and offers Connect again, never Connecting for ever");
}
Setting::put('agent_join_state', json_encode(array('status' => 'pending', 'url' => 'http://plain.example.org', 'fingerprint' => 'ab12cd34ef56ab78')));
check(strpos($render_step(), 'Finish connecting on') === false, 'a claim address on plain http gets no Finish link');

// The log box is a consent: it names who gets the logs.
$asks = function (string $html): string { return preg_match('/Let (\S+) read the site logs for troubleshooting\. We do not send any private data\./', $html, $m) ? $m[1] : ''; };
foreach (array('https://manage.example.org' => 'manage.example.org', 'https://dev.getjoinery.com' => 'dev.getjoinery.com', 'https://getjoinery.com' => 'getjoinery.com') as $joined => $reader) {
	harness_set_setting_mem('services_url', $reader === 'dev.getjoinery.com' ? $joined : $services);
	Setting::put('agent_join_state', json_encode(array('status' => 'connected', 'url' => $joined)));
	check($asks($render_step()) === $reader, "joined to $reader: the log box asks for $reader", $asks($render_step()));
}
harness_set_setting_mem('services_url', $services);
Setting::put('agent_join_state', json_encode(array('status' => 'pending', 'url' => 'https://manage.example.org', 'fingerprint' => 'ab12cd34ef56ab78')));
check(strpos($render_step(), 'Finish connecting on manage.example.org') !== false, 'a join waiting on another management node names it');
Setting::put('agent_join_state', json_encode(array('status' => 'error', 'url' => 'https://manage.example.org', 'error' => 'refused')));
check(strpos($render_step(), 'could not reach manage.example.org') !== false, 'and so does one that failed there');
Setting::put('agent_join_state', '');
Setting::put('agent_join_request', json_encode(array('url' => 'https://getjoinery.com', 'requested_time' => gmdate('Y-m-d H:i:s'))));
check($asks($render_step()) === 'getjoinery.com', 'asked, with no answer yet: the box asks for getjoinery.com');

$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
	array('action' => 'beta_permissions_save'), 'POST');
check(SetupSteps::hasDecision('beta_permissions', NULL), 'Save and continue answers the step');
Setting::put('agent_join_request', '');
Setting::put('agent_join_state', '');

// ======================================================================
section('A hosted site names the management node that manages it');
// ======================================================================
harness_set_setting_mem('hosted_plan_state', 'trial');
harness_set_setting_mem('hosted_plan_manage_url', 'https://sold.example.org/profile/server_manager/hosting');
check(HostedPlanNotice::hostedHere(), 'Setup: the site reads as hosted');
$connect = function (): string {
	$res = harness_call_logic('logic/setup_logic.php', 'setup_logic',
		array('action' => 'beta_permissions_save', 'btn_help_connect' => '1'), 'POST');
	return (string)($res->data['error'] ?? '');
};
foreach (array('https://dev.getjoinery.com' => 'dev.getjoinery.com', 'https://getjoinery.com' => 'getjoinery') as $joined => $name) {
	Setting::put('agent_join_state', json_encode(array('status' => 'connected', 'url' => $joined)));
	check(strpos($render_step(), '<strong>' . $name . ' manages this site.</strong>') !== false, "managed by $joined: the step says $name");
	check($connect() === $name . ' already manages this site.', '  and so does the refusal of Connect', $connect());
}
Setting::put('agent_join_state', '');
check(BetaPermissions::manager_name() === 'sold.example.org', 'its agent not connected: the management node its hosting plan came from', BetaPermissions::manager_name());
check(strpos((string)file_get_contents(PathHelper::getIncludePath('views/terms-accept.php')), 'BetaPermissions::manager_name()') !== false,
	'the terms page names it by the same reader');
harness_set_setting_mem('hosted_plan_state', '');
harness_set_setting_mem('hosted_plan_manage_url', '');

unset($_SESSION['usr_user_id'], $_SESSION['loggedin'], $_SESSION['permission']);
SetupSteps::resetViewer();

// ======================================================================
section('install.sh site --beta-root-access is accepted and does nothing');
// ======================================================================
$tools = PathHelper::getSiteRoot() . '/maintenance_scripts/install_tools/';
$install = (string)file_get_contents($tools . 'install.sh');
// Its code, without the version notes at its head, which name what it stopped reading.
$init = implode("\n", preg_grep('/^\s*#/', explode("\n", (string)file_get_contents($tools . '_site_init.sh')), PREG_GREP_INVERT));
check(preg_match('/--beta-root-access\)\s+(#[^\n]*\s+)*shift/', $install) === 1,
	'install.sh site still takes --beta-root-access, for a management node on an older release, and only shifts past it');
check(strpos($install, 'JOINERY_BETA_ROOT_ACCESS=') === false && preg_match('/SITE_INIT_ENV_INPUTS=\([^)]*JOINERY_BETA_ROOT_ACCESS/s', $install) === 0,
	'it exports nothing for it and lists nothing among a container\'s inputs');
check(strpos($init, 'beta_root_access_offered') === false && strpos($init, 'JOINERY_BETA_ROOT_ACCESS:-') === false,
	'and _site_init.sh writes no setting for it');

harness_finish();
