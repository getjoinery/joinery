<?php
/** @joinery-test
 * name: joinery_ai_paired_host_app
 * tier: db
 * slow: true
 * env: dev-only
 * needs: [dev-web, installed-site]
 * timeout: 240
 * covers: [sync/jla/**, sync/jd-platform/**]
 */
/**
 * The Joinery Local AI app itself (sync/jla), end to end against this site,
 * with a stand-in Ollama (fixtures/mock_ollama.php) in place of a model.
 *
 *  - started with --pair, the app opens a ceremony and shows a code
 *  - an admin approves it; the app collects its credential, checks in, gets
 *    its profile, finds the model and reports ready
 *  - a request through the paired provider reaches the app, the stand-in
 *    answers, and the answer comes back streamed and assembled
 *  - a failure in Ollama reaches the caller with Ollama's reason
 *  - a stop reaches the app, which drops its request to Ollama
 *  - the app gets its address for programs from the site by itself, and it works
 *  - a program that asks through the site gets the stand-in's stream as it is,
 *    its next request waits for no ordinary check-in, and a failure is told
 *  - removing the computer on the site stops the app, which says so
 *
 * The app says it has 16 GB, so it runs the small profile's model: a computer
 * really paired with this site runs a larger one, and neither takes the other's
 * requests.
 *
 * Skipped unless the app is built (`cargo build -p jla` in sync/).
 */
require_once(__DIR__ . '/../../../tests/functional/api/api_test_harness.php');
require_once(__DIR__ . '/../../../tests/lib/tree_walk.php');
api_test_boot($argv);

$bin = dirname(PathHelper::getBasePath()) . '/sync/target/debug/joinery-local-ai';
if (!is_executable($bin)) { harness_skip('the app is not built', 'cargo build -p jla in sync/'); harness_finish(); }
// The suite tests the built app, so a build older than its source would pass
// on code that is no longer there: say so instead of testing it.
$newest = 0;
foreach (array('jla', 'jd-platform') as $crate) {
	$dir = dirname(PathHelper::getBasePath()) . '/sync/' . $crate;
	foreach (tree_walk($dir) as $f) {
		$newest = max($newest, $f->getMTime());
	}
}
if ($newest > filemtime($bin)) { harness_skip('the built app is older than its source', 'cargo build -p jla in sync/'); harness_finish(); }
if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }
if ((string)Globalvars::get_instance()->get_setting('joinery_ai_paired_hosts_enabled') !== '1') {
	harness_skip('paired computers are switched off on this site'); harness_finish();
}
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_link_approve_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_remove_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/PairedHostProvider.php'));

$home = harness_scratch_dir('jla-home');
$ollama_log = $home . '/ollama-prompts.log';
$port = 0;
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);

$default_before = (string)Globalvars::get_instance()->get_setting('joinery_ai_default_model');
harness_defer(function () use ($default_before) {
	if ((string)Globalvars::get_instance()->get_setting('joinery_ai_default_model') !== $default_before) {
		Setting::put('joinery_ai_default_model', $default_before);
	}
});

$spawn = function (array $cmd, array $env) {
	$p = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array_merge(getenv(), $env));
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);
	harness_defer(function () use ($p) {
		$st = proc_get_status($p);
		if ($st['running']) posix_kill($st['pid'], SIGTERM);
		usleep(300000);
		$st = proc_get_status($p);
		if ($st['running']) posix_kill($st['pid'], SIGKILL);
	});
	return array($p, $pipes);
};

list($mock, $mock_pipes) = $spawn(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/mock_ollama.php'),
	array('MOCK_OLLAMA_LOG' => $ollama_log, 'PHP_CLI_SERVER_WORKERS' => '4'));
usleep(500000);

list($app, $pipes) = $spawn(array($bin, '--headless', '--pair', harness_http_base_url()),
	array('JLA_HOME' => $home, 'JLA_OLLAMA_URL' => 'http://127.0.0.1:' . $port, 'JLA_MEMORY_GB' => '16'));

$said = '';
$wait_for = function (string $pattern, int $seconds) use (&$said, $pipes) {
	$deadline = microtime(true) + $seconds;
	while (microtime(true) < $deadline) {
		$said .= (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
		if (preg_match($pattern, $said, $m)) return $m;
		usleep(200000);
	}
	return null;
};

section('Pairing');
$m = $wait_for('/Approve code (\w{4}-\w{4}) at (\S+)/', 20);
check($m !== null, 'the app shows a code to approve', substr($said, -400));
check($m && strpos($m[2], '/admin/joinery_ai/computers?code=') !== false, 'and the page to approve it on');

$admin = make_user('jlaadmin', 10);
SessionControl::get_instance()->set_api_user((int)$admin->key);
$approved = $m ? ai_host_link_approve_logic(array('code' => $m[1], 'name' => 'Stand-in Mac')) : LogicResult::error('no code');
SessionControl::get_instance()->clear_api_user();
check(!$approved->error, 'the admin approves it', (string)$approved->error);
$host_id = (int)($approved->data['host_id'] ?? 0);
harness_defer(function () use ($host_id) {
	foreach (new MultiAiHost(array('ai_host_id' => $host_id)) as $h) $h->permanent_delete();
});
$host = new AiHost($host_id, TRUE);
harness_register_model('ApiKey', (int)$host->get('aih_apk_api_key_id'));

$m = $wait_for('/Ready, running (\S+)/', 60);
check($m !== null, 'the app checks in, prepares its model and is ready', substr($said, -600));
$model = $m[1] ?? '';
foreach (new MultiAiHost(array('deleted' => false)) as $other) {
	if ((int)$other->key !== $host_id && in_array($model, array_column($other->offeredFacts(), 'id'), true)) {
		harness_skip('a computer really paired with this site serves ' . $model . ' too', 'it would take this test\'s requests');
		harness_finish();
	}
}
// The app says ready, then its next check-in tells the site.
$deadline = microtime(true) + 20;
do {
	$host = new AiHost($host_id, TRUE);
	if ((string)$host->get('aih_state') === AiHost::STATE_READY) break;
	usleep(200000);
} while (microtime(true) < $deadline);
check((string)$host->get('aih_state') === AiHost::STATE_READY && (int)$host->get('aih_memory_gb') === 16
	&& (string)$host->get('aih_ollama_version') === '0.0.0-stand-in', 'the site has its report', json_encode(array($host->get('aih_state'), $host->get('aih_memory_gb'), $host->get('aih_ollama_version'))));
$served = array_column($host->models(), null, 'id');
check(isset($served[$model]) && $served[$model]['tools'] === true && $served[$model]['context'] === 32768,
	'with the model and the facts Ollama gave', json_encode($host->models()));
check((string)$host->get('aih_own_model') === $model && $host->ownModel() === $model && $host->get('aih_busy_time') === null,
	'the app names that model as its own, and is not busy', json_encode(array($host->get('aih_own_model'), $host->get('aih_busy_time'))));
check(array_keys($served) === array($model, 'handmade') && array_column($host->offeredFacts(), 'id') === array($model)
	&& AiEndpointRegistry::model('handmade') === null,
	'a model put into its Ollama by hand is reported after its own, and not offered until ticked', json_encode(array_keys($served)));
// Its own pick is ready before the site has answered; it follows the site from
// the first answer, which may be held for a moment.
$deadline = microtime(true) + 10;
do {
	$config = json_decode((string)@file_get_contents($home . '/config.json'), true);
	if (($config['followed']['site'] ?? '') !== '') break;
	usleep(200000);
} while (microtime(true) < $deadline);
check(count($config['sites'] ?? array()) === 1 && ($config['sites'][0]['base'] ?? '') === harness_http_base_url()
	&& ($config['followed']['site'] ?? '') === ($config['sites'][0]['id'] ?? 'x')
	&& strpos((string)@file_get_contents($home . '/api-secret.secret'), '"' . ($config['sites'][0]['id'] ?? 'x') . '"') !== false,
	'the app keeps the site in its list, follows it, and keeps its password under the site\'s id', json_encode($config['sites'] ?? null));

section('A request is relayed');
$provider = new PairedHostProvider($model);
$deltas = array(); $res = null; $err = '';
try {
	$res = $provider->createMessageStreamed(array('model' => $model, 'messages' => array(array('role' => 'user', 'content' => 'Say hi'))),
		function ($d) use (&$deltas) { $deltas[] = $d; });
} catch (Throwable $e) { $err = $e->getMessage(); }
check(($res['content'][0]['text'] ?? '') === 'Hello from the stand-in' && $res['stop_reason'] === 'end_turn', 'the stand-in\'s answer comes back', $err . json_encode($res));
check(implode('', $deltas) === 'Hello from the stand-in' && count($deltas) >= 1, 'streamed', json_encode($deltas));
check(strpos((string)@file_get_contents($ollama_log), 'Say hi') !== false, 'the prompt reached Ollama');

section('A failure in Ollama reaches the caller');
$err = '';
try {
	$provider->createMessage(array('model' => $model, 'messages' => array(array('role' => 'user', 'content' => 'FAIL please'))));
} catch (LlmProviderException $e) { $err = $e->getMessage(); }
check(strpos($err, 'stand-in failure') !== false, 'with Ollama\'s reason', $err);

section('A stop reaches Ollama');
$res = null; $words = 0;
try {
	$res = $provider->createMessageStreamed(array('model' => $model, 'messages' => array(array('role' => 'user', 'content' => 'SLOW please'))),
		function ($d) use (&$words) { $words++; }, function () use (&$words) { return $words >= 3; });
} catch (Throwable $e) { $err = $e->getMessage(); }
check($res !== null && $res['stop_reason'] === 'aborted', 'the caller stops after a few words', json_encode($res));
$deadline = microtime(true) + 15;
while (microtime(true) < $deadline && strpos((string)@file_get_contents($ollama_log), 'ABORTED') === false) usleep(300000);
check(strpos((string)@file_get_contents($ollama_log), 'ABORTED') !== false, 'and the app drops its request to Ollama', (string)@file_get_contents($ollama_log));
check($wait_for('/Ready, running/', 10) !== null, 'the app is ready again');

section('A program on another computer asks through the site');
// The address the app shows, which it got by itself once it was ready.
$kept = function () use ($home) { return json_decode((string)@file_get_contents($home . '/site_addresses.json'), true) ?: array(); };
$deadline = microtime(true) + 10;
while (!$kept() && microtime(true) < $deadline) usleep(200000);
$host = new AiHost($host_id, TRUE);
harness_register_model('ApiKey', (int)$host->get('aih_programs_apk_id'));
$pc = array('password' => (string)($kept()[$config['sites'][0]['id'] ?? ''] ?? ''));
check($host->programAddress()['state'] === 'live' && strpos($pc['password'], $host->programAddress()['id'] . '-') === 0 && strpos($said, $pc['password']) === false,
	'the app has the address of this site for programs, and prints nothing of it', json_encode($host->programAddress()));
$ask = function (string $prompt, bool $streamed = true) use ($pc, $model) {
	return api_request('POST', '/joinery_ai/use/' . $pc['password'] . '/v1/chat/completions', array(),
		array('model' => $model, 'stream' => $streamed, 'messages' => array(array('role' => 'user', 'content' => $prompt))));
};
check(array_column(AiHost::forPrograms()[$host_id] ?? array(), 'id') === array($model), 'the app says it answers programs');
$r = $ask('Say hi to the program');
check($r['status'] === 200 && strpos($r['raw'], 'data: [DONE]') !== false && strpos($r['raw'], 'stand-in') !== false,
	'the program gets the stand-in\'s own stream', $r['status'] . ' ' . substr(preg_replace('/^: *$/m', '', $r['raw']), 0, 400));
$t = microtime(true);
$again = $ask('Say hi again');
check($again['status'] === 200 && microtime(true) - $t < 1.8, 'the next request does not wait for the app\'s ordinary check-in', round(microtime(true) - $t, 2) . ' s');
$r = $ask('FAIL please');
check($r['status'] === 400 && strpos($r['raw'], 'stand-in failure') !== false, 'a failure in Ollama reaches the program with its reason', $r['status'] . ' ' . substr($r['raw'], 0, 300));

section('Removing the computer');
SessionControl::get_instance()->set_api_user((int)$admin->key);
$removed = ai_host_remove_logic(array('host_id' => $host_id));
SessionControl::get_instance()->clear_api_user();
check(!$removed->error, 'the admin removes it', (string)$removed->error);
check($wait_for('/removed this computer/', 15) !== null, 'the app says which site removed it', substr($said, -300));
check(!file_exists($home . '/api-secret.secret') || trim((string)@file_get_contents($home . '/api-secret.secret')) === '',
	'and forgets its credential');
$config = json_decode((string)@file_get_contents($home . '/config.json'), true);
check(is_array($config) && ($config['sites'] ?? null) === array(), 'and the site is gone from its list', json_encode($config));
check($kept() === array() && $ask('Say hi')['status'] === 400, 'the address for programs is gone from the app, and ended');

harness_finish();
