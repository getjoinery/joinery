<?php
/** @joinery-test
 * name: agent_log_access
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The node side of specs/agent_log_access.md: the owner's switch and the
 * one-time notice, and the mailbox log named in the consent (agent 1.141.0).
 *
 * The agent and the page read agent_log_access with the same spellings; the switch is off
 * until the owner turns it on (owner's decision 2026-10-28); and the notice is due under
 * exactly three stored facts and silent otherwise. The notice's acknowledgement
 * is a POST: nothing here writes on a page view.
 *
 * Runs offline, no DB.
 * Run: php tests/unit/agent_log_access_test.php
 *
 * @version 1.2 - the agent's on/off switch is gone; log access is the one switch here
 * @version 1.1 - agent_log_access defaults to off: the owner turns it on (specs/easy_signup_completion.md Q8)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));

// ---------------------------------------------------------------------------
section('A. The switch and its notice flag are declared managed, off by default');

$declared = json_decode(file_get_contents(PathHelper::getIncludePath('settings.json')), true);
$by_name = array();
foreach ($declared['settings'] as $s) { $by_name[$s['name']] = $s; }

check(isset($by_name['agent_log_access']), 'agent_log_access is declared in settings.json');
check(($by_name['agent_log_access']['default'] ?? null) === '', 'agent_log_access defaults to off: the owner turns it on, nothing ticks it for them');
check(!empty($by_name['agent_log_access']['managed']), 'agent_log_access is a managed setting, set from the Management Node page');
check(isset($by_name['agent_log_access_notice_seen']), 'agent_log_access_notice_seen is declared');
check(($by_name['agent_log_access_notice_seen']['default'] ?? null) === '', 'the notice flag defaults to empty: due until acknowledged');
check(!isset($by_name['agent_enabled']), 'there is no agent on/off setting: the agent runs on every machine');

// ---------------------------------------------------------------------------
section('B. The page reads the switch with the agent\'s spellings');

foreach (array('1', 'true', 'yes', 'on', ' On ') as $v) {
	check(admin_management_node_agent_switch_on($v), "'$v' reads as on");
}
foreach (array('', '0', 'false', 'no', 'off', 'maybe') as $v) {
	check(!admin_management_node_agent_switch_on($v), "'$v' reads as off");
}
check(function_exists('admin_management_node_log_access'), 'the page has a log-access reader');

$logic_src = file_get_contents(PathHelper::getIncludePath('adm/logic/admin_management_node_logic.php'));
foreach (array('log_access_on', 'log_access_off', 'log_access_notice_seen') as $action) {
	check(strpos($logic_src, "if (\$action === '$action')") !== false, "the page handles the $action action");
}
check(preg_match('/Setting::put\(\'agent_log_access_notice_seen\'/', $logic_src) === 1
	&& preg_match('/LogicResult::render\(/', $logic_src) === 1
	&& strpos($logic_src, "notice_seen', '1');\n\t\treturn LogicResult::redirect") !== false,
	'the notice flag is written only inside an action that redirects, never on the render path');

// ---------------------------------------------------------------------------
section('C. The one-time notice is due under three stored facts, and silent otherwise');

$connected = json_encode(array('status' => 'connected', 'url' => 'https://plane.example', 'fingerprint' => 'abcd'));
$pending   = json_encode(array('status' => 'pending', 'url' => 'https://plane.example'));

check(AgentLogAccessNotice::due($connected, '1', ''), 'connected + on + unseen: due');
check(!AgentLogAccessNotice::due($connected, '1', '1'), 'acknowledged: silent');
check(!AgentLogAccessNotice::due($connected, '', ''), 'switch off: silent (there is nothing to tell)');
check(!AgentLogAccessNotice::due($pending, '1', ''), 'a join still pending is not a connection: silent');
check(!AgentLogAccessNotice::due('', '1', ''), 'never connected: silent');
check(!AgentLogAccessNotice::due('not json', '1', ''), 'an unreadable join state is not a connection');
check(AgentLogAccessNotice::due($connected, 'on', 'no'), 'the spellings are the switch\'s: on / no');

$notices_src = file_get_contents(PathHelper::getIncludePath('includes/AdminNotices.php'));
check(strpos($notices_src, "'agent_log_access' => array('AgentLogAccessNotice', 'render')") !== false,
	'the notice is a core notice, registered in AdminNotices');

$notice_src = file_get_contents(PathHelper::getIncludePath('includes/AgentLogAccessNotice.php'));
check(strpos($notice_src, 'method="POST"') !== false && strpos($notice_src, 'log_access_notice_seen') !== false,
	'the notice acknowledges itself with a POST to the Management Node page');
check(strpos($notice_src, 'Setting::put') === false, 'the notice itself writes nothing');

section('D. The mailbox log is named wherever the owner agrees to log access, and an earlier yes is asked again');

$page_src = (string)file_get_contents(PathHelper::getIncludePath('adm/admin_management_node.php'));
$declared = json_decode((string)file_get_contents(PathHelper::getIncludePath('settings.json')), true);
$helptext = '';
foreach ((array)($declared['settings'] ?? $declared) as $row) {
	if (is_array($row) && ($row['name'] ?? '') === 'agent_log_access') { $helptext = (string)($row['helptext'] ?? ''); }
}
// The Management Node page links to the full list (docs/management_node_log_access.md) where it asks.
$doc_src = (string)file_get_contents(PathHelper::getIncludePath('docs/management_node_log_access.md'));
check(strpos($page_src, "DocsScanner::published_address('management_node_log_access')") !== false, 'the Management Node page links to the list of what is read');
foreach (array('the list the Management Node page links to' => $doc_src, 'the switch\'s helptext' => $helptext, 'the notice' => $notice_src) as $where => $text) {
	check(stripos($text, 'Mailbox plugin') !== false && stripos($text, 'never who wrote, what about, or any address') !== false,
		$where . ' names the mailbox log and what it never sends');
}
$migrations_src = (string)file_get_contents(PathHelper::getIncludePath('migrations/migrations.php'));
check(preg_match("/database_version'\] = '251'.*?UPDATE stg_settings SET stg_value = '' WHERE stg_name = 'agent_log_access_notice_seen'.*?stg_name = 'agent_log_access' AND lower\(trim\(s\.stg_value\)\) IN \('1', 'true', 'yes', 'on'\)/s", $migrations_src) === 1,
	'migration 251 shows the notice again only where log access is on');

harness_finish();
