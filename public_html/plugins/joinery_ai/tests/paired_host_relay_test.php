<?php
/** @joinery-test
 * name: joinery_ai_paired_host_relay
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [plugins/joinery_ai/includes/AiHostAction.php, plugins/joinery_ai/includes/AiHostProfiles.php, plugins/joinery_ai/logic/ai_host_offer_logic.php, plugins/joinery_ai/logic/ai_host_stream_logic.php]
 * timeout: 300
 */
/**
 * A computer paired with the site runs its AI (specs/joinery_ai_mac_host_installer.md).
 * A pretend Mac speaks the real API over HTTP; the site side runs in process.
 *
 *  - pairing: a device-link ceremony opened for `ai_host` is approved on the
 *    AI page, ends in an `ai_host` app credential and an AiHost row, and no
 *    SyncDevice; the Drive page cannot see its code; a purpose with no link
 *    page is refused; a typed app password for `ai_host` is refused
 *  - the credential reaches the computer actions and nothing else
 *  - a ready check-in puts its model in the catalog under `paired`, trust local
 *  - a request is relayed: the Mac takes it (the prompt leaves the row when
 *    its answer begins; a hand-over never received is made again, twice at
 *    most), streams the answer back, and the provider assembles it exactly as
 *    a direct stream; the row is gone afterwards
 *  - a failure on the Mac reaches the caller; a stop reaches the Mac
 *  - before the first word, a computer still heard from is left to work past
 *    the first-word limit; one not heard fails; the overall ceiling holds
 *  - its own model is always offered and its other models only when ticked
 *  - a request waits for a busy computer and the first word is timed from the
 *    hand-over
 *  - removing the computer revokes the credential and the model leaves the catalog
 */
require_once(__DIR__ . '/../../../tests/functional/api/api_test_harness.php');
api_test_boot($argv);

require_once(PathHelper::getIncludePath('includes/PluginHelper.php'));
if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }
if (!function_exists('pcntl_fork')) { harness_skip('pcntl is not available to run the pretend Mac'); harness_finish(); }
if ((string)Globalvars::get_instance()->get_setting('joinery_ai_paired_hosts_enabled') !== '1') {
	harness_skip('paired computers are switched off on this site'); harness_finish();
}

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_link_info_logic.php'));
require_once(PathHelper::getIncludePath('logic/app_password_create_logic.php'));
foreach (array('ai_host_link_approve', 'ai_host_link_info', 'ai_host_remove', 'ai_host_offer') as $f) {
	require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/' . $f . '_logic.php'));
}
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderFactory.php'));

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();
$MODEL = 'relaytest-' . substr(bin2hex(random_bytes(3)), 0, 6) . ':1b';

// The first ready computer may set the default chat model; put it back.
$default_before = (string)Globalvars::get_instance()->get_setting('joinery_ai_default_model');
harness_defer(function () use ($default_before) {
	if ((string)Globalvars::get_instance()->get_setting('joinery_ai_default_model') !== $default_before) {
		Setting::put('joinery_ai_default_model', $default_before);
	}
});

$admin = make_user('aihostadmin', 10);
$uid = (int)$admin->key;

// ===========================================================================
section('Pairing');
// ===========================================================================

$r = api_request('POST', '/api/v1/auth/device_link', array(), array('device_name' => 'Pretend Mac', 'platform' => 'macos', 'purpose' => 'mail'));
check($r['status'] === 400, 'a purpose with no link page is refused', substr($r['raw'], 0, 200));
$r = api_request('POST', '/api/v1/auth/device_link', array(), array('device_name' => 'Pretend Mac', 'platform' => 'macos',
	'purpose' => 'ai_host', 'device_pubkey' => base64_encode(random_bytes(1216))));
check($r['status'] === 400, 'an ai_host ceremony takes no device key', substr($r['raw'], 0, 200));

$r = api_request('POST', '/api/v1/auth/device_link', array(), array('device_name' => 'Pretend Mac', 'platform' => 'macos', 'purpose' => 'ai_host'));
$begin = $r['json']['data'] ?? array();
check($r['status'] === 200 && !empty($begin['link_code']) && !empty($begin['poll_token']), 'the app gets a code', substr($r['raw'], 0, 300));
check(strpos((string)($begin['verify_url'] ?? ''), '/admin/joinery_ai/computers?code=') !== false,
	'and is sent to the AI page to approve it', (string)($begin['verify_url'] ?? ''));

$session->set_api_user($uid);
$drive_view = drive_device_link_info_logic(array('code' => $begin['link_code']));
check($drive_view->error !== null, 'the Drive page cannot see an ai_host code');
$info = ai_host_link_info_logic(array('code' => $begin['link_code']));
check(!$info->error && ($info->data['name'] ?? '') === 'Pretend Mac', 'the AI page sees what is asking', (string)$info->error);
$typed = app_password_create_logic(array('purpose' => 'ai_host', 'device_name' => 'Typed'));
check($typed->error !== null, 'an ai_host password cannot be made by typing it');

$devices_before = (int)$db->query("SELECT COUNT(*) FROM sde_sync_devices WHERE sde_usr_user_id = $uid")->fetchColumn();
$mails = array();
EmailSender::$capture = function ($template, $to, $vars, $message) use (&$mails) { $mails[] = $message->getTextBody() . $message->getHtmlBody(); return true; };
$approved = ai_host_link_approve_logic(array('code' => $begin['link_code'], 'name' => 'Studio'));
EmailSender::$capture = null;
$session->clear_api_user();
check(count($mails) === 1 && strpos($mails[0], 'A computer was just added to run this site') !== false, 'the admin gets a mail about it', json_encode($mails));
check(!$approved->error && !empty($approved->data['host_id']), 'the admin approves it', (string)$approved->error);
$host_id = (int)($approved->data['host_id'] ?? 0);
harness_defer(function () use ($host_id) {
	// Removing the admin's credential (registered below) takes the row with it.
	foreach (new MultiAiHost(array('ai_host_id' => $host_id)) as $h) {
		$h->permanent_delete();
	}
});
check((int)$db->query("SELECT COUNT(*) FROM sde_sync_devices WHERE sde_usr_user_id = $uid")->fetchColumn() === $devices_before,
	'no Drive device row is made');

$r = api_request('POST', '/api/v1/auth/device_link/' . $begin['poll_token'], array(), array());
$collected = $r['json']['data'] ?? array();
check($r['status'] === 200 && ($collected['status'] ?? '') === 'approved' && ($collected['purpose'] ?? '') === 'ai_host'
	&& strpos((string)($collected['app_password'] ?? ''), 'jm-') === 0, 'the app collects an ai_host app password', substr($r['raw'], 0, 120));
$password = (string)($collected['app_password'] ?? '');
$key = new ApiKey((int)($collected['credential_id'] ?? 0), TRUE);
harness_register_model('ApiKey', (int)$key->key);
check($key->key && $key->purpose() === 'ai_host' && (int)$key->get('apk_usr_user_id') === $uid, 'the credential is the admin\'s, purpose ai_host');
$r = api_request('POST', '/api/v1/auth/device_link/' . $begin['poll_token'], array(), array());
check(empty($r['json']['data']['app_password']), 'and only once');

$H = array('X-Joinery-App-Secret: ' . $password);

// ===========================================================================
section('The credential reaches the computer actions and nothing else');
// ===========================================================================

$r = api_request('POST', '/api/v1/action/joinery_ai/test_connection', $H, array());
check($r['status'] >= 400 && $r['status'] < 500, 'another action refuses it', $r['status'] . ' ' . substr($r['raw'], 0, 160));
$r = api_request('GET', '/api/v1/User/' . $uid, $H);
check($r['status'] >= 400 && $r['status'] < 500, 'the model API refuses it', (string)$r['status']);

$report = array('app_version' => '0.1.0', 'ollama_version' => '0.40.21', 'chip' => 'Apple M1 Max', 'memory_gb' => 32,
	'free_disk_gb' => 500, 'on_ac' => true, 'platform' => 'macos', 'state' => 'preparing', 'state_detail' => 'Downloading 12 of 31 GB');
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $report));
$poll = $r['json']['data'] ?? array();
check($r['status'] === 200 && ($poll['host_id'] ?? 0) === $host_id, 'a check-in is answered for its own computer', substr($r['raw'], 0, 200));
check(($poll['profile']['model'] ?? '') === 'qwen4-35b-a3b-ud-q3kxl' && ($poll['profile']['source']['kind'] ?? '') === 'huggingface',
	'a 32 GB Mac is handed the 35B profile from Hugging Face', json_encode($poll['profile'] ?? null));
check(($poll['ollama_env']['OLLAMA_NO_CLOUD'] ?? '') === 'true', 'with Ollama\'s cloud switched off');
check(($poll['ollama_env']['OLLAMA_CONTEXT_LENGTH'] ?? '') === '131072', 'and the window its profile names', json_encode($poll['ollama_env'] ?? null));
AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::model($MODEL) === null, 'nothing is offered while it is getting ready');

$small = $report; $small['memory_gb'] = 4;
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $small));
check($r['status'] === 200 && array_key_exists('profile', $r['json']['data'] ?? array()) && $r['json']['data']['profile'] === null, 'a 4 GB Mac is handed no profile', substr($r['raw'], 0, 200));
check((string)(new AiHost($host_id, TRUE))->get('aih_state') === AiHost::STATE_PROBLEM, 'and is shown as needing attention');
check(($r['json']['data']['shortfall'] ?? '') === 'This Mac needs 8 GB of memory or more (it has 4).'
	&& (string)(new AiHost($host_id, TRUE))->get('aih_state_detail') === 'This Mac needs 8 GB of memory or more (it has 4).',
	'and told what it lacks, in the answer and on its row', json_encode($r['json']['data']['shortfall'] ?? null));

$pc = $report; $pc['platform'] = 'windows'; $pc['chip'] = 'Intel i9-13900T'; $pc['memory_gb'] = 64; $pc['gpu'] = 'NVIDIA T1000 8GB'; $pc['gpu_memory_gb'] = 8;
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $pc));
$row = new AiHost($host_id, TRUE);
check(($r['json']['data']['profile']['model'] ?? '') === 'qwen4-35b-a3b-ud-q3kxl' && array_key_exists('shortfall', $r['json']['data'] ?? array()) && $r['json']['data']['shortfall'] === null
	&& (string)$row->get('aih_gpu') === 'NVIDIA T1000 8GB' && (int)$row->get('aih_gpu_memory_gb') === 8,
	'a PC with an 8 GB NVIDIA card and 64 GB is handed the 35B, its card recorded', substr($r['raw'], 0, 200));
$pc['memory_gb'] = 32;
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $pc));
check(($r['json']['data']['profile']['model'] ?? '') === 'qwen3.5:9b-q4km' && ($r['json']['data']['shortfall'] ?? '') === '',
	'one with 32 GB is handed the 9B', json_encode($r['json']['data']['profile']['key'] ?? null));
$pc['gpu'] = 'NVIDIA T400'; $pc['gpu_memory_gb'] = 2; $pc['memory_gb'] = 8;
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $pc));
check(array_key_exists('profile', $r['json']['data'] ?? array()) && $r['json']['data']['profile'] === null
	&& ($r['json']['data']['shortfall'] ?? '') === 'This PC needs 16 GB of main memory or more (it has 8), or an NVIDIA graphics card with 4 GB or more (its card has 2 GB).',
	'one with a small card and 8 GB is handed none and told why', json_encode($r['json']['data']['shortfall'] ?? null));
$pc['memory_gb'] = 16; $pc['gpu'] = null; $pc['gpu_memory_gb'] = null;
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $pc));
check(($r['json']['data']['profile']['key'] ?? '') === 'gemma4-e2b' && ($r['json']['data']['shortfall'] ?? '') === '',
	'one with no card and 16 GB is handed Gemma E2B', json_encode($r['json']['data']['profile']['key'] ?? null));

$ready = $report;
$ready['state'] = 'ready';
$ready['state_detail'] = '';
$ready['models'] = array(array('id' => $MODEL, 'tools' => true, 'thinking' => 'optional', 'vision' => false, 'context' => 262144, 'loaded_context' => 24576));
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $ready));
check($r['status'] === 200 && array_key_exists('job', $r['json']['data'] ?? array()) && $r['json']['data']['job'] === null, 'a ready check-in with nothing waiting takes nothing', substr($r['raw'], 0, 200));

// ===========================================================================
section('Its model is in the catalog');
// ===========================================================================

AiEndpointRegistry::clearCache();
$entry = AiEndpointRegistry::model($MODEL);
check($entry !== null && $entry['endpoint'] === 'paired' && $entry['trust'] === 'local', 'served by the paired endpoint, trust local', json_encode($entry));
check($entry && $entry['tools'] === true && $entry['thinking'] === 'optional' && $entry['context'] === 262144,
	'with the facts the computer reported');

// The site's own server lists the same model. While that server answers, the
// model is its; once it stops answering, the paired computer has it.
$own_server = 'http://127.0.0.1:1/v1';
harness_set_setting_mem('joinery_ai_local_base_url', $own_server);
harness_set_setting_mem(AiLocalModels::SNAPSHOT_SETTING, json_encode(array('base_url' => $own_server, 'source' => 'ollama',
	'models' => array(array('id' => $MODEL), array('id' => 'only-on-the-server')))));
harness_set_setting_mem(AiLocalModels::ANSWERING_SETTING, '1');
AiLocalModels::clearCache(); AiEndpointRegistry::clearCache();
check((AiEndpointRegistry::model($MODEL)['endpoint'] ?? '') === 'local', 'a model the site\'s own server also lists goes to that server while it answers');
harness_set_setting_mem(AiLocalModels::ANSWERING_SETTING, '0');
AiLocalModels::clearCache(); AiEndpointRegistry::clearCache();
check((AiEndpointRegistry::model($MODEL)['endpoint'] ?? '') === 'paired', 'and to the paired computer once the server stops answering');
check((AiEndpointRegistry::model('only-on-the-server')['endpoint'] ?? '') === 'local', 'a model only the server has stays listed there');
harness_set_setting_mem('joinery_ai_local_base_url', '');
harness_set_setting_mem(AiLocalModels::SNAPSHOT_SETTING, '');
harness_set_setting_mem(AiLocalModels::ANSWERING_SETTING, '1');
AiLocalModels::clearCache(); AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::liveContextWindow('paired', $MODEL) === 24576, 'and the window it is loaded with');

// ===========================================================================
section('The prompt leaves the row when the answer begins');
// ===========================================================================

// One tool takes no parameters: its {} is what a PHP array would send as [].
$probe_request = '{"model":"x","messages":[{"role":"user","content":"secret words"}],"tools":[{"type":"function",'
	. '"function":{"name":"node_overview","parameters":{"type":"object","properties":{}}}}],"options":{},"stop":[]}';
$probe_job = AiHostJob::enqueue($MODEL, $probe_request);
$claimed = AiHostJob::claimFor($host_id, array($MODEL));
check($claimed && $claimed['id'] === $probe_job && json_encode($claimed['request']) === $probe_request,
	'the computer gets the request exactly as it was written, a tool with no parameters included (dev, 2026-12-22)', json_encode($claimed));
$row = function ($id) use ($db) {
	return $db->query("SELECT aij_status AS status, aij_request IS NULL AS gone, aij_handovers, aij_error, EXTRACT(EPOCH FROM aij_claim_time) AS claimed
		FROM aij_ai_host_jobs WHERE aij_ai_host_job_id = " . (int)$id)->fetch(PDO::FETCH_ASSOC);
};
$j = $row($probe_job);
check($j['status'] === 'running' && !$j['gone'] && (int)$j['aij_handovers'] === 1, 'the row keeps it until the answer begins', json_encode($j));
check(AiHostJob::hostBusy($host_id), 'and the computer counts as busy here');
check(AiHostJob::statusFor($probe_job, $host_id) === 'running' && !$row($probe_job)['gone'], 'a quiet ask (no lines) leaves it');

// A computer asks for work only when it holds none: the hand-over was lost.
usleep(20000);
$again = AiHostJob::claimFor($host_id, array($MODEL));
$k = $row($probe_job);
check($again && $again['id'] === $probe_job && json_encode($again['request']) === $probe_request
	&& (int)$k['aij_handovers'] === 2 && (float)$k['claimed'] > (float)$j['claimed'],
	'a hand-over never received is made again, with a new claim time', json_encode($k));
check(AiHostJob::claimFor($host_id, array($MODEL)) === null, 'the third time it is not handed over');
$k = $row($probe_job);
check($k['status'] === 'failed' && $k['gone'] && strpos((string)$k['aij_error'], 'never began to answer') !== false, 'it is failed, and its text is gone', json_encode($k));
AiHostJob::release($probe_job);

$probe_job = AiHostJob::enqueue($MODEL, '{"model":"x","messages":[{"role":"user","content":"secret words"}]}');
AiHostJob::claimFor($host_id, array($MODEL));
check(AiHostJob::append($probe_job, $host_id, "data: x\n\n") === 'running' && $row($probe_job)['gone'], 'the first lines of the answer take the prompt off the row');
check(AiHostJob::claimFor($host_id, array($MODEL)) === null && $row($probe_job)['status'] === 'running',
	'an ask for work arriving just after the hand-over (an old one, reached late) leaves the answering job alone');
DbConnector::get_instance()->get_db_link()->prepare("UPDATE aij_ai_host_jobs SET aij_claim_time = now() - interval '61 seconds' WHERE aij_ai_host_job_id = ?")->execute(array($probe_job));
check(AiHostJob::claimFor($host_id, array($MODEL)) === null, 'a job part way through whose computer asks for work again a minute on is not handed over');
$k = $row($probe_job);
check($k['status'] === 'failed' && strpos((string)$k['aij_error'], 'stopped part way') !== false, 'it is failed with that reason', json_encode($k));
check(!AiHostJob::hostBusy($host_id), 'and the computer is free');
AiHostJob::release($probe_job);

/**
 * The pretend Mac, in a child process: check in until a job arrives, then
 * play $script. Exit 0 when it went as the script expects. It speaks HTTP
 * only; the parent's database connection is never touched here.
 */
$mac = function (string $mode, int $after = 0) use ($H, $ready) {
	$pid = pcntl_fork();
	if ($pid !== 0) return $pid;
	$ok = false;
	try {
		if ($after > 0) sleep($after);
		$job = null;
		$deadline = microtime(true) + 20;
		while (!$job && microtime(true) < $deadline) {
			$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $ready, 'want_job' => true));
			$job = $r['json']['data']['job'] ?? null;
			if (!$job) usleep(200000);
		}
		if ($job) {
			$id = (int)$job['id'];
			$chunk = function ($content) {
				return 'data: ' . json_encode(array('choices' => array(array('index' => 0, 'delta' => array('content' => $content))))) . "\n\n";
			};
			if ($mode === 'answer') {
				$last = end($job['request']['messages']);
				$sent = ($last['content'] ?? '') === 'Say hello' && ($job['request']['stream'] ?? false) === true;
				$a = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H,
					array('job_id' => $id, 'lines' => $chunk('<think>pondering</think>Hello ') . $chunk('from ')));
				$b = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H,
					array('job_id' => $id, 'lines' => $chunk('the Mac')
						. 'data: ' . json_encode(array('choices' => array(array('index' => 0, 'delta' => new stdClass(), 'finish_reason' => 'stop')),
							'usage' => array('prompt_tokens' => 11, 'completion_tokens' => 5))) . "\n\ndata: [DONE]\n\n"));
				$f = api_request('POST', '/api/v1/action/joinery_ai/ai_host_finish', $H, array('job_id' => $id, 'ok' => true));
				$ok = $sent && ($a['json']['data']['status'] ?? '') === 'running' && ($b['json']['data']['status'] ?? '') === 'running'
					&& !empty($f['json']['data']['finished']);
			} elseif ($mode === 'fail' || $mode === 'refuse') {
				$f = api_request('POST', '/api/v1/action/joinery_ai/ai_host_finish', $H, array('job_id' => $id, 'ok' => false,
					'error' => $mode === 'fail' ? 'the model ran out of memory' : 'the model refused the request (400): prompt is too long'));
				$ok = !empty($f['json']['data']['finished']);
			} elseif ($mode === 'slow') {
				// Working before its first word (a model loading): ask every
				// second whether to go on, past the first-word limit, then answer.
				$until = microtime(true) + 11;
				$going = true;
				while ($going && microtime(true) < $until) {
					$a = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H, array('job_id' => $id, 'lines' => ''));
					$going = ($a['json']['data']['status'] ?? '') === 'running';
					usleep(1000000);
				}
				$b = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H, array('job_id' => $id, 'lines' => $chunk('late hello') . "data: [DONE]\n\n"));
				$f = api_request('POST', '/api/v1/action/joinery_ai/ai_host_finish', $H, array('job_id' => $id, 'ok' => true));
				$ok = $going && ($b['json']['data']['status'] ?? '') === 'running' && !empty($f['json']['data']['finished']);
			} elseif ($mode === 'silent') {
				// Takes the job, then is never heard from again (crashed).
				$ok = true;
			} elseif ($mode === 'forever') {
				// Keeps asking, never sends a word, until the site says stop.
				for ($i = 0; $i < 40 && !$ok; $i++) {
					$a = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H, array('job_id' => $id, 'lines' => ''));
					$ok = ($a['json']['data']['status'] ?? 'unknown') !== 'running';
					usleep(1000000);
				}
			} elseif ($mode === 'stop') {
				// Keep streaming until the site says stop.
				for ($i = 0; $i < 100 && !$ok; $i++) {
					$a = api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H, array('job_id' => $id, 'lines' => $chunk('word ')));
					$status = $a['json']['data']['status'] ?? 'unknown';
					$ok = $status !== 'running';
					usleep(200000);
				}
			}
		}
	} catch (Throwable $e) {
		$ok = false;
	}
	// Leave without running the parent's shutdown work (its deferred cleanup,
	// its database connection).
	posix_kill(getmypid(), $ok ? SIGUSR1 : SIGUSR2);
	exit(0);
};
$mac_went_right = function ($pid) {
	pcntl_waitpid($pid, $status);
	return pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGUSR1;
};

// ===========================================================================
section('A request is relayed and answered');
// ===========================================================================

$provider = LlmProviderFactory::forEndpoint('paired');
check($provider instanceof PairedHostProvider && $provider->reachabilityProbe() === null, 'the paired provider finds the computer up');
$pid = $mac('answer');
$deltas = array();
$res = null; $err = '';
try {
	$res = $provider->createMessageStreamed(array('model' => $MODEL, 'max_tokens' => 64,
		'messages' => array(array('role' => 'user', 'content' => 'Say hello'))),
		function ($d) use (&$deltas) { $deltas[] = $d; });
} catch (Throwable $e) { $err = $e->getMessage(); }
check($mac_went_right($pid), 'the Mac took the request, saw the prompt, and its answer was accepted');
check($res !== null && ($res['content'][0]['text'] ?? '') === 'Hello from the Mac' && $res['stop_reason'] === 'end_turn',
	'the answer comes back assembled, thinking removed', $err . json_encode($res));
check(implode('', $deltas) === 'Hello from the Mac', 'and streamed as it arrived', json_encode($deltas));
check(($res['usage']['input_tokens'] ?? 0) === 11 && ($res['usage']['output_tokens'] ?? 0) === 5, 'with its token counts');
check((int)$db->query("SELECT COUNT(*) FROM aij_ai_host_jobs WHERE aij_model = " . $db->quote($MODEL))->fetchColumn() === 0,
	'and nothing of it is left in the database');

// ===========================================================================
section('A failure on the Mac reaches the caller');
// ===========================================================================

$pid = $mac('fail');
$err = '';
try {
	$provider->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
} catch (LlmProviderException $e) { $err = $e->getMessage(); }
$mac_went_right($pid);
check(strpos($err, 'the model ran out of memory') !== false, 'the Mac\'s reason is the error', $err);
$pid = $mac('refuse');
$code = '';
try {
	$provider->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
} catch (LlmProviderException $e) { $code = LlmProviderException::classify($e); $err = $e->getMessage(); }
$mac_went_right($pid);
check($code === 'api_request_too_large', 'a request its model refused reads as that refusal, not as a broken server', $code . ' ' . $err);

// ===========================================================================
section('A stop reaches the Mac');
// ===========================================================================

$pid = $mac('stop');
$n = 0;
$res = null;
try {
	$res = $provider->createMessageStreamed(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))),
		function ($d) {}, function () use (&$n) { return ++$n > 6; });
} catch (Throwable $e) { $err = $e->getMessage(); }
check($res !== null && $res['stop_reason'] === 'aborted', 'the caller stops', json_encode($res));
check($mac_went_right($pid), 'and the Mac is told to stop');

// ===========================================================================
section('Waiting for the first word counts from when the computer was last heard');
// ===========================================================================

// A first-word limit of 8 s and a 13 s ceiling. The stand-in computer asks
// every second and a check-in is recorded at most every 5 s, so one that is
// working is last heard at most ~6.3 s ago: under the limit, with room for a
// slow request. Any shorter and a working computer would read as silent.
class PairedHostProviderShortLimits extends PairedHostProvider {
	protected function firstTokenTimeoutSeconds(): int { return 8; }
}
$short = new PairedHostProviderShortLimits($MODEL, 13);
$ask = function () use ($short, $MODEL) {
	$t = microtime(true); $res = null; $err = '';
	try {
		$res = $short->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
	} catch (LlmProviderException $e) { $err = $e->getMessage(); }
	return array($res, $err, microtime(true) - $t);
};

$pid = $mac('slow');
list($res, $err, $took) = $ask();
check($mac_went_right($pid), 'a computer heard every second while it loads is left to work');
check($res !== null && ($res['content'][0]['text'] ?? '') === 'late hello' && $took > 9,
	'and its answer arrives after the first-word limit has passed', $err . ' ' . round($took, 1) . ' s ' . json_encode($res));

$pid = $mac('silent');
list($res, $err, $took) = $ask();
$mac_went_right($pid);
check($res === null && strpos($err, 'not heard from') !== false && $took < 13,
	'a computer not heard from fails after the first-word limit', $err . ' ' . round($took, 1) . ' s');

$pid = $mac('forever');
list($res, $err, $took) = $ask();
check($res === null && strpos($err, 'did not start responding') !== false && $took >= 13 && $took < 21,
	'one heard but never starting fails at the ceiling', $err . ' ' . round($took, 1) . ' s');
check($mac_went_right($pid), 'and is told to stop');

// ===========================================================================
section('A request waits for a busy computer');
// ===========================================================================

// Taken within 3 s or not reachable, unless a computer is busy; a 13 s ceiling.
class PairedHostProviderShortWait extends PairedHostProviderShortLimits {
	const CLAIM_WAIT_SECONDS = 3;
}
$short_wait = new PairedHostProviderShortWait($MODEL, 13);
$ask = function () use ($short_wait, $MODEL) {
	$t = microtime(true); $res = null; $err = '';
	try {
		$res = $short_wait->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
	} catch (LlmProviderException $e) { $err = $e->getMessage(); }
	return array($res, $err, microtime(true) - $t);
};
$busy = $ready; $busy['busy'] = true;
$say = function ($report) use ($H) { return api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $report)); };

$say($ready);
check(!(new AiHost($host_id, TRUE))->busy() && !AiHost::busyFor($MODEL), 'a computer that says nothing of it is not busy');
list($res, $err, $took) = $ask();
check($res === null && strpos($err, 'not reachable') !== false && $took >= 5 && $took < 11,
	'with no computer busy, a request nobody takes is not reachable', $err . ' ' . round($took, 1) . ' s');

$r = $say($busy);
$h = new AiHost($host_id, TRUE);
check($r['status'] === 200 && $h->busy() && AiHost::busyFor($MODEL) && (string)$h->get('aih_state') === AiHost::STATE_READY
	&& AiEndpointRegistry::model($MODEL) !== null, 'a computer working for another site says busy, and stays ready with its model');
list($res, $err, $took) = $ask();
check($res === null && strpos($err, 'busy with other work') !== false && $took >= 13 && $took < 20,
	'a request waits for a busy computer, up to the ceiling', $err . ' ' . round($took, 1) . ' s');

// Taken after 8 s of waiting, then 11 s to its first word: 19 s in all,
// past the 13 s ceiling, and answered, because each wait has its own clock.
$say($busy);
$pid = $mac('slow', 8);
list($res, $err, $took) = $ask();
check($mac_went_right($pid), 'a request taken late is worked');
check($res !== null && ($res['content'][0]['text'] ?? '') === 'late hello' && $took > 17,
	'and its first word is timed from the hand-over, not from when it was queued', $err . ' ' . round($took, 1) . ' s');
$say($ready);
check(!(new AiHost($host_id, TRUE))->busy(), 'a check-in that does not say busy clears it');

// ===========================================================================
section('Its own model is always offered, its other models only when ticked');
// ===========================================================================

$EXTRA = 'relayextra-' . substr(bin2hex(random_bytes(3)), 0, 6) . ':1b';
$both = $ready;
$both['models'][] = array('id' => $EXTRA, 'tools' => false, 'thinking' => 'none', 'vision' => false, 'context' => 8192);
$both['own_model'] = $MODEL;
$say($both);
AiEndpointRegistry::clearCache();
$h = new AiHost($host_id, TRUE);
check($h->ownModel() === $MODEL && array_column($h->offeredFacts(), 'id') === array($MODEL), 'the computer names its own model');
check(AiEndpointRegistry::model($MODEL) !== null && AiEndpointRegistry::model($EXTRA) === null, 'another model it serves is not offered');
$extra_job = AiHostJob::enqueue($EXTRA, '{"model":"x","messages":[]}');
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $both, 'want_job' => true));
check($r['status'] === 200 && ($r['json']['data']['job'] ?? null) === null, 'and a job for it is not handed over', substr($r['raw'], 0, 200));

$offer = ai_host_offer_logic(array('host_id' => $host_id, 'models' => array($EXTRA, $MODEL, 'not-a-model')));
check(!$offer->error && ($offer->data['offered'] ?? null) === array($EXTRA), 'an admin ticks it (its own model and unknown ids are no part of the choice)', json_encode($offer->data));
check(AiEndpointRegistry::model($EXTRA) !== null, 'now it is offered');
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $both, 'want_job' => true));
check((int)($r['json']['data']['job']['id'] ?? 0) === $extra_job, 'and its job is handed over');
AiHostJob::release($extra_job);

// The own model is the one named, wherever it is in the list; an app that
// names none (an older one) has the first it reported.
$swapped = $both; $swapped['models'] = array_reverse($both['models']);
$say($swapped);
check((new AiHost($host_id, TRUE))->ownModel() === $MODEL, 'the model named is its own wherever it comes in the list');
$unnamed = $swapped; unset($unnamed['own_model']);
$say($unnamed);
check((new AiHost($host_id, TRUE))->ownModel() === $EXTRA, 'an app that names none has the first it reported');
ai_host_offer_logic(array('host_id' => $host_id, 'models' => array()));
$say($ready);
AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::model($EXTRA) === null && AiEndpointRegistry::model($MODEL) !== null, 'unticked, and no longer reported, it is gone');

// ===========================================================================
section('A computer that stops checking in leaves the catalog');
// ===========================================================================

$minutes = (int)Globalvars::get_instance()->get_setting('joinery_ai_paired_host_stale_minutes') ?: 10;
$db->prepare("UPDATE aih_ai_hosts SET aih_last_poll_time = now() - (INTERVAL '1 minute' * ?) WHERE aih_ai_host_id = ?")
	->execute(array($minutes + 1, $host_id));
AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::model($MODEL) === null, 'past the stale window its model is no longer offered');
$db->prepare("UPDATE aih_ai_hosts SET aih_last_poll_time = now() - INTERVAL '5 minutes' WHERE aih_ai_host_id = ?")->execute(array($host_id));
AiEndpointRegistry::clearCache();
$err = '';
try {
	$provider->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
} catch (LlmProviderException $e) { $err = $e->getMessage(); }
check(AiEndpointRegistry::model($MODEL) !== null && strpos($err, 'last checked in 5 minutes ago') !== false
	&& LlmProviderException::classify($e) === 'api_network_error',
	'within it the model is offered, but a request is refused at once, saying when it was last heard from', $err);
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $ready));
AiEndpointRegistry::clearCache();
check($r['status'] === 200 && AiEndpointRegistry::model($MODEL) !== null && $provider->reachabilityProbe() === null, 'a check-in brings it back');

// ===========================================================================
section('Removing the computer');
// ===========================================================================

$session->set_api_user($uid);
$removed = ai_host_remove_logic(array('host_id' => $host_id));
$session->clear_api_user();
check(!$removed->error, 'the admin removes it', (string)$removed->error);
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $ready));
check($r['status'] >= 400 && $r['status'] < 500, 'its credential no longer works', (string)$r['status']);
AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::model($MODEL) === null, 'its model leaves the catalog');
$err = '';
try {
	(new PairedHostProvider($MODEL))->createMessage(array('model' => $MODEL, 'messages' => array(array('role' => 'user', 'content' => 'x'))));
} catch (LlmProviderException $e) { $err = LlmProviderException::classify($e); }
check($err === 'api_network_error', 'a request for it is a network error, so failover may move on', $err);

harness_finish();
