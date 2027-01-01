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
 *  - no name is taken from the page's address
 *  - a model name another endpoint declares stays that endpoint's, whatever a
 *    computer reports, and is not made the site's default by a check-in
 *
 * Run: php tests/run.php db --filter=paired_host_rights
 *
 * @version 1.2 - what the page's address may say
 * @version 1.1 - reads its own computer's row, whatever other computers the site has
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
foreach (array('link_approve', 'link_info', 'link_deny', 'offer', 'remove', 'update', 'poll', 'stream', 'finish', 'search', 'address', 'unlink') as $f) {
	require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_' . $f . '_logic.php'));
}

section('Only the level that may change keys');
foreach (array('link_approve', 'link_info', 'link_deny', 'offer', 'remove', 'update', 'poll', 'stream', 'finish', 'search', 'address', 'unlink') as $f) {
	$needs = ('ai_host_' . $f . '_logic_descriptor')()['auth']['min_user_permission'] ?? 0;
	check(!Access::allows($needs, 9) && Access::allows($needs, 10), "ai_host_$f: 10, not 9", json_encode($needs));
}

$boss = make_user('aihrboss', 10);
harness_set_setting_mem('joinery_ai_paired_hosts_enabled', '1');
$run_id = bin2hex(random_bytes(3));
$name = 'Rights test ' . $run_id;
$key = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, $name)['api_key'];
harness_register_model('ApiKey', (int)$key->key);
$host = new AiHost(NULL);
$host->set('aih_name', $name);
$host->set('aih_apk_api_key_id', (int)$key->key);
$host->set('aih_usr_user_id', (int)$boss->key);
$host->set('aih_state', AiHost::STATE_READY);
$host->set('aih_last_poll_time', gmdate('Y-m-d H:i:s'));
$host->set('aih_own_model', 'rights-own');
$host->set('aih_profile', 'gemma4-e2b');
$host->set('aih_models', array(array('id' => 'rights-own'), array('id' => 'extra-model')));
$host->set('aih_updates', array(array('name' => 'app', 'version' => '9.0.0', 'state' => 'offered'), array('name' => 'ollama', 'version' => '9.40.26', 'state' => 'offered')));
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
$pages = '/admin/joinery_ai/computers';
// This site may have real computers, with updates of their own: read only the test's row.
$own_row = function (string $body) use ($name): string {
	$rows = array_values(array_filter(explode('<tr', $body), fn($r) => strpos($r, '<strong>' . $name . '</strong>') !== false));
	return count($rows) === 1 ? $rows[0] : '';
};
harness_http_boot($argv);
$seen = array();
foreach (array(8, 10) as $level) {
	$admin = make_user('Aihrpage' . $level . $run_id, $level);
	$jar = harness_jar_new('aihr' . $level);
	harness_web_login($jar, $admin->get('usr_email'), 'TestPassword_Aihrpage' . $level . $run_id);
	$seen[$level] = harness_request('GET', $pages, array('jar' => $jar));
	foreach (array('offer', 'update', 'remove') as $action) {
		$body = array('action' => $action, 'host_id' => (int)$host->key, 'offer' => array('extra-model'), 'version' => '9.40.26');
		if ($level === 10 && $action === 'remove') break;
		$r = harness_request('POST', $pages, array('jar' => $jar, 'encode' => 'form', 'body' => $body));
		$row = new AiHost((int)$host->key, TRUE);
		$kept = !$row->get('aih_delete_time') && (new ApiKey((int)$key->key, TRUE))->get('apk_is_active') && !(new ApiKey((int)$key->key, TRUE))->get('apk_delete_time');
		if ($level === 8) {
			check($r['status'] === 302 && $kept && $row->offeredModels() === array() && !$row->get('aih_update_asked'), "level 8: $action changes nothing, and the computer's credential goes on working", $r['status'] . ' ' . json_encode($row->offeredModels()));
		} elseif ($action === 'update') {
			check($row->get('aih_update_asked') === '9.40.26', 'level 10: the update is asked for', (string)$row->get('aih_update_asked'));
			$told = $own_row(harness_request('GET', $pages, array('jar' => $jar))['body']);
			check(strpos($told, 'Updating to Ollama 9.40.26.') !== false && strpos($told, 'value="update"') === false, 'and the page says it is under way, with no second button');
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
	$shown = $own_row($page['body']);
	check(strpos($shown, 'Ollama 9.40.26 is ready.') !== false && strpos($shown, 'Joinery Local AI 9.0.0 is ready. Update it on that computer.') !== false
		&& substr_count($shown, 'value="update"') === ($level === 10 ? 1 : 0), "level $level: is told of the newer versions" . ($level === 10 ? ', with one button, for Ollama' : ', without a button'));
	check(substr_count($page['body'], 'Too small to check mail for phishing.') >= 1 && strpos($page['body'], 'rights-own') !== false,
		"level $level: the row of a computer with the smallest model names it and says what it is too small for");
}

section('What the address of the page may say');
// The app opens the page with a code. Anybody can write such a link, so a name
// in it is not shown, and what was added is read from its row.
$jar = harness_jar_new('aihraddress');
harness_web_login($jar, $boss->get('usr_email'), 'TestPassword_aihrboss');
$made_up = 'Made up ' . $run_id;
$shown = array();
foreach (array('code=ABCD-EFGH&name=', 'add=', 'added=') as $query) {
	$r = harness_request('GET', $pages . '?' . $query . rawurlencode($made_up), array('jar' => $jar));
	if ($r['status'] !== 200 || strpos($r['body'], 'id="aihPairBox"') === false) $shown[] = $query . ' did not open: ' . $r['status'];
	if (strpos($r['body'], $made_up) !== false || strpos($r['body'], ' was added. ') !== false) $shown[] = $query;
}
check($shown === array(), 'no name in the address is shown, nor a computer said to be added', implode(', ', $shown));
$r = harness_request('GET', $pages . '?added=' . (int)$host->key, array('jar' => $jar));
check(strpos($r['body'], $name . ' was added. ') !== false, 'a computer that was added is named by its row');
$r = harness_request('GET', $pages . '?code=ABCD-EFGH', array('jar' => $jar));
check(strpos($r['body'], 'mail and files included') !== false, 'and the popup says what an added computer is sent');

section('An update an admin asked for');
$calling = new ReflectionProperty('ApiAuth', 'current_api_key');
$poll = function ($updates, bool $busy = false) use ($calling, $key, $boss, $host) {
	$calling->setValue(null, $key);
	SessionControl::get_instance()->set_api_user((int)$boss->key);
	$r = ai_host_poll_logic(array('report' => array('platform' => 'macos', 'chip' => 'Apple M1 Max', 'memory_gb' => 32, 'state' => 'preparing', 'updates' => $updates, 'busy' => $busy)));
	SessionControl::get_instance()->clear_api_user();
	$calling->setValue(null, null);
	$host->load();
	return $r->error ? 'refused: ' . $r->error : $r->data['do_update'];
};
$offer = function ($version, $state = 'offered') { return array(array('name' => 'ollama', 'version' => $version, 'state' => $state)); };
$ask = function ($version) use ($host) {
	$host->load();
	return ai_host_update_logic(array('host_id' => (int)$host->key, 'version' => $version))->error;
};
check($poll($offer('9.40.26'), true) === null && $host->get('aih_update_asked') === '9.40.26', 'is not handed over in the middle of a job, when only the last answer is read');
check($poll($offer('9.40.26')) === '9.40.26' && !$host->get('aih_update_asked'), 'it is at the next check-in');
check($poll($offer('9.40.26', 'updating')) === null, 'and once');
check($ask('9.40.26') !== null, 'it is not asked for while it is under way');
$poll($offer('9.40.26', 'undone'));
check($ask('9.40.26') !== null, 'nor once it did not work there');
$poll($offer('9.40.27', 'failed'));
check($ask('9.40.27') === null && $ask('9.40.28') !== null, 'one that could not be fetched may be asked for again, and no version the computer does not offer');
check($poll($offer('9.40.28')) === null && !$host->get('aih_update_asked'), 'an update that is no longer the one on offer is forgotten');
foreach (array('text', array('ollama'), $offer('../x'), $offer('9.40-rc1'), $offer(array(1)), $offer('9.40.26', 'other'), array(array('name' => 'splash', 'version' => '9.1.0', 'state' => 'offered')), array(array('name' => array(), 'version' => '9.1.0', 'state' => 'offered'))) as $nonsense) {
	check($poll($nonsense) === null && $host->updates() === array(), 'a report that names no update it knows leaves none', json_encode($nonsense));
}
check($poll(null) === null && $host->updates() === array(), 'nor does an app that reports none');
$host->set('aih_state', AiHost::STATE_READY);
$host->save();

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
