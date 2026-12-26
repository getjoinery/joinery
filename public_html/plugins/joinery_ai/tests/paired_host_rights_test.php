<?php
/** @joinery-test
 * name: joinery_ai_paired_host_rights
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Who may choose the computer that runs this site's AI, and what a chosen
 * computer may call its models.
 *
 *  - every action that pairs, sets up or removes a computer, the computer's
 *    own actions and the row ask for the level that may change keys; the page
 *    opens at 8 and changes that list only for them
 *  - a computer paired by an admin who no longer has it is refused
 *  - a model name another endpoint declares stays that endpoint's, whatever a
 *    computer reports, and is not made the site's default by a check-in
 *
 * Run: php tests/run.php db --filter=paired_host_rights
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
foreach (array('link_approve', 'link_info', 'link_deny', 'offer', 'remove', 'poll', 'stream', 'finish', 'unlink') as $f) {
	require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_' . $f . '_logic.php'));
}

section('Only the level that may change keys');
foreach (array('link_approve', 'link_info', 'link_deny', 'offer', 'remove', 'poll', 'stream', 'finish', 'unlink') as $f) {
	$needs = ('ai_host_' . $f . '_logic_descriptor')()['auth']['min_user_permission'] ?? 0;
	check(!Access::allows($needs, 9) && Access::allows($needs, 10), "ai_host_$f: 10, not 9", json_encode($needs));
}

$boss = make_user('aihrboss', 10);
harness_set_setting_mem('joinery_ai_paired_hosts_enabled', '1');
$key = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, 'Rights test')['api_key'];
harness_register_model('ApiKey', (int)$key->key);
$host = new AiHost(NULL);
$host->set('aih_name', 'Rights test');
$host->set('aih_apk_api_key_id', (int)$key->key);
$host->set('aih_usr_user_id', (int)$boss->key);
$host->set('aih_state', AiHost::STATE_READY);
$host->set('aih_last_poll_time', gmdate('Y-m-d H:i:s'));
$host->set('aih_own_model', 'rights-own');
$host->set('aih_profile', 'gemma4-e2b');
$host->set('aih_models', array(array('id' => 'rights-own'), array('id' => 'extra-model')));
$host->save();
harness_register_model('AiHost', (int)$host->key);

$other = make_user('aihrother', 5);
foreach (array(9 => true, 10 => false) as $level => $refused) {
	$_SESSION = array('usr_user_id' => (int)$other->key, 'loggedin' => true, 'permission' => $level);
	$row = new AiHost((int)$host->key, TRUE);
	$row->set('aih_name', 'Named by ' . $level);
	$told = '';
	try { $row->assert_can_write(SessionControl::get_instance()); } catch (Throwable $e) { $told = $e->getMessage(); }
	check(($told !== '') === $refused, "a level $level session " . ($refused ? 'cannot' : 'can') . ' write another admin\'s computer', $told);
}
$_SESSION = array();

section('The page, for a level 8 and a level 10');
$run_id = bin2hex(random_bytes(3));
$pages = '/admin/joinery_ai/computers';
harness_http_boot($argv);
$seen = array();
foreach (array(8, 10) as $level) {
	$admin = make_user('Aihrpage' . $level . $run_id, $level);
	$jar = harness_jar_new('aihr' . $level);
	harness_web_login($jar, $admin->get('usr_email'), 'TestPassword_Aihrpage' . $level . $run_id);
	$seen[$level] = harness_request('GET', $pages, array('jar' => $jar));
	foreach (array('offer', 'remove') as $action) {
		$body = array('action' => $action, 'host_id' => (int)$host->key, 'offer' => array('extra-model'));
		if ($level === 10 && $action === 'remove') break;
		$r = harness_request('POST', $pages, array('jar' => $jar, 'encode' => 'form', 'body' => $body));
		$row = new AiHost((int)$host->key, TRUE);
		$kept = !$row->get('aih_delete_time') && (new ApiKey((int)$key->key, TRUE))->get('apk_is_active') && !(new ApiKey((int)$key->key, TRUE))->get('apk_delete_time');
		if ($level === 8) {
			check($r['status'] === 302 && $kept && $row->offeredModels() === array(), "level 8: $action changes nothing, and the computer's credential goes on working", $r['status'] . ' ' . json_encode($row->offeredModels()));
		} else {
			check($row->offeredModels() === array('extra-model'), "level 10: $action is saved", json_encode($row->offeredModels()));
		}
	}
}
check($seen[8]['status'] === 200 && strpos($seen[8]['body'], 'computers?add"') !== false && strpos($seen[8]['body'], 'computers?code"') === false
	&& strpos($seen[8]['body'], 'id="aihPairBox"') === false
	&& strpos($seen[8]['body'], 'are changed by level 10') !== false, 'a level 8 opens it, may add a computer that uses AI, and is told who adds one that runs it', (string)$seen[8]['status']);
check($seen[10]['status'] === 200 && strpos($seen[10]['body'], 'computers?code"') !== false && strpos($seen[10]['body'], 'id="aihPairBox"') !== false
	&& strpos($seen[10]['body'], 'are changed by level 10') === false, 'a level 10 may add either');
foreach ($seen as $level => $page) {
	check(substr_count($page['body'], 'Too small to check mail for phishing.') >= 1 && strpos($page['body'], 'rights-own') !== false,
		"level $level: the row of a computer with the smallest model names it and says what it is too small for");
}

section('A name another endpoint declares');
$declared = 'accounts/fireworks/models/gpt-oss-120b';
$mine = 'rights-test-' . bin2hex(random_bytes(4));
harness_set_setting_mem('joinery_ai_fireworks_api_key', 'test-key-not-real');
$host->set('aih_own_model', $mine);
$host->set('aih_models', array(array('id' => $mine, 'tools' => true), array('id' => $declared, 'tools' => true), array('id' => 'claude-opus-5-5')));
$host->set('aih_offered_models', array($declared, 'claude-opus-5-5'));
$host->save();
AiEndpointRegistry::clearCache();
check((AiEndpointRegistry::model($mine)['endpoint'] ?? '') === 'paired' && AiEndpointRegistry::model($mine)['trust'] === 'local', 'a computer\'s own model is served by it');
$entry = AiEndpointRegistry::model($declared);
check(($entry['endpoint'] ?? '') === 'fireworks' && ($entry['trust'] ?? '') === 'trusted', 'a Fireworks model stays with Fireworks', json_encode(array($entry['endpoint'] ?? null, $entry['trust'] ?? null)));
check(!in_array('claude-opus-5-5', array_keys(AiEndpointRegistry::modelsFor('paired')), true), 'and the paired list names no Claude model', implode(', ', array_keys(AiEndpointRegistry::modelsFor('paired'))));

section('A first check-in that names one');
// What a computer reports the first time it is ready may become the site's
// default model, and its own model only. The setting is the site's own, which
// other suites read, so it changes only inside a transaction rolled back.
$db = DbConnector::get_instance()->get_db_link();
$calling = new ReflectionProperty('ApiAuth', 'current_api_key');
foreach (array($declared => false, $mine => true) as $own => $becomes) {
	$db->beginTransaction();
	$host->load();
	$host->set('aih_state', AiHost::STATE_PREPARING);
	$host->save();
	Setting::put('joinery_ai_default_model', '');
	harness_set_setting_mem('joinery_ai_default_model', '  ');
	$calling->setValue(null, $key);
	SessionControl::get_instance()->set_api_user((int)$boss->key);
	$r = ai_host_poll_logic(array('report' => array('platform' => 'macos', 'chip' => 'Apple M1 Max', 'memory_gb' => 32, 'state' => 'ready',
		'own_model' => $own, 'models' => array(array('id' => $own, 'tools' => true)))));
	SessionControl::get_instance()->clear_api_user();
	$calling->setValue(null, null);
	$q = $db->query("SELECT stg_value FROM stg_settings WHERE stg_name = 'joinery_ai_default_model'");
	$now = trim((string)$q->fetchColumn());
	$db->rollBack();
	Globalvars::get_instance()->forget_setting('joinery_ai_default_model');
	check(!$r->error && ($now === $own) === $becomes, ($becomes ? 'its own model becomes' : 'a declared name does not become') . ' the default', $now . ' ' . (string)$r->error);
}
harness_finish();
