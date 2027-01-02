<?php
/** @joinery-test
 * name: joinery_ai_use
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [plugins/joinery_ai/serve.php, plugins/joinery_ai/includes/ai_use_route.php, plugins/joinery_ai/includes/AiUse.php, plugins/joinery_ai/includes/AiUseAnswer.php, plugins/joinery_ai/includes/AiHostWait.php, plugins/joinery_ai/data/ai_host_jobs_class.php, plugins/joinery_ai/logic/ai_host_stream_logic.php, plugins/joinery_ai/logic/ai_use_remove_logic.php, plugins/joinery_ai/logic/ai_host_address_logic.php, plugins/joinery_ai/data/ai_hosts_class.php]
 * timeout: 120
 */
/**
 * A computer that uses this site's AI (specs/local_ai_app_from_anywhere.md).
 * A program asks the address over HTTP; a pretend computer takes the request
 * from the site and answers it, over HTTP too.
 *
 *  - reading an address, the model it is for, the list in Codex's form (pure)
 *  - who may have an address, and that its password opens nothing else and no
 *    other password opens it; a removed one is refused at once
 *  - the request arrives as the program wrote it, and only at a computer that
 *    answers programs
 *  - the answer comes as it is made, with the computer's own status and type
 *  - a part sent twice is added once; an error after the start is told in the
 *    form of the stream; a program that hangs up frees the computer
 *  - too many at once is refused, and only a request that is still there counts
 *  - nothing of it stays in the database, and no log row holds the password
 *  - the address a computer's own app shows: that computer's model answers for a
 *    name nobody has. The app gets it by itself, and only the computer does; the
 *    check-in says how it stands without its secret; a new one ends the one
 *    before; an admin ends it, and the app is told so; it ends with the computer,
 *    however that was removed
 */
require_once(__DIR__ . '/../../../tests/functional/api/api_test_harness.php');
api_test_boot($argv);

if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }
if (!function_exists('pcntl_fork')) { harness_skip('pcntl is not available to run the pretend computer'); harness_finish(); }
if ((string)Globalvars::get_instance()->get_setting('joinery_ai_paired_hosts_enabled') !== '1') {
	harness_skip('paired computers are switched off on this site'); harness_finish();
}
require_once(PathHelper::getIncludePath('logic/app_password_create_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_use_remove_logic.php'));

$db = DbConnector::get_instance()->get_db_link();
// Another run of this on the same site would take the places counted below. Given back with them.
$db->query("SELECT pg_advisory_lock(hashtext('joinery_ai_use_test'))");
$MODEL = 'usetest-' . substr(bin2hex(random_bytes(3)), 0, 6) . ':1b';
$default_before = (string)Globalvars::get_instance()->get_setting('joinery_ai_default_model');
harness_defer(function () use ($default_before) {
	if ((string)Globalvars::get_instance()->get_setting('joinery_ai_default_model') !== $default_before) {
		Setting::put('joinery_ai_default_model', $default_before);
	}
});

// ===========================================================================
section('Reading an address');
// ===========================================================================

$pw = 'jm-' . str_repeat('a', 16) . '-' . str_repeat('b', 52);
$read = function ($rest, $server = array()) { return AiUse::readAddress(AiUse::ROUTE . $rest, $server); };
check($read("/$pw/v1/responses") === array($pw, true, '/responses'), 'the password and what is asked for');
check($read("/$pw/responses") === array($pw, true, '/responses'), 'without /v1');
check($read("/$pw/v1/v1/messages") === array($pw, true, '/messages'), 'with /v1 twice');
check($read("/$pw/v1//models") === array($pw, true, '/models'), 'with a / too many');
check($read('/v1/models', array('HTTP_AUTHORIZATION' => "Bearer $pw")) === array($pw, false, '/models'), 'the password as a Bearer key');
check($read('/v1/messages', array('HTTP_X_API_KEY' => $pw)) === array($pw, false, '/messages'), 'or as x-api-key');
check($read("/$pw/v1/models", array('HTTP_AUTHORIZATION' => 'Bearer something'))[0] === $pw, 'one in the address wins over any key');

$there = array(3 => array(array('id' => 'own'), array('id' => 'other')), 5 => array(array('id' => 'far')));
check(AiUse::modelFor('far', $there) === 'far' && AiUse::modelFor('gpt-5', $there) === 'own', 'a model nobody offers is answered by the first computer\'s own');
check(AiUse::modelFor('gpt-5', $there, 'far') === 'far' && AiUse::modelFor('other', $there, 'far') === 'other', 'or by the site\'s default, when a computer has it');
$list = AiUse::models(array(3 => array(array('id' => 'own', 'context' => 262144, 'loaded_context' => 65536, 'vision' => true))), true);
$m = $list['models'][0] ?? array();
check(($m['slug'] ?? '') === 'own' && $m['context_window'] === 65536 && $m['visibility'] === 'list' && $m['input_modalities'] === array('text', 'image'),
	'Codex is told the model with the window it really has', json_encode($m));
$facts = function ($id, $window) { return array('id' => $id, 'context' => 1048576, 'loaded_context' => $window); };
$list = AiUse::models(array(3 => array($facts('own', 131072), $facts('unsaid', null)), 5 => array($facts('own', 24576), $facts('unsaid', null)), 7 => array($facts('own', null))), false);
check(array_column($list['data'], 'context_length', 'id') === array('own' => 24576), 'any other program too: the smallest window of the computers that have the model, and none that nobody said', json_encode($list));
$list = AiUse::models(array(3 => array($facts('own', null)), 5 => array($facts('own', 131072))), true);
check(($list['models'][0]['context_window'] ?? 0) === 131072, 'a computer that does not say its window does not hide the one that does', json_encode($list['models'][0]['context_window'] ?? null));

check(AiUse::workersIn("[www]\npm = ondemand\npm.max_children = 5\n[other]\npm.max_children = 40\n; pm.max_children = 9\n[www]\npm.max_children = 8\n[global]\n") === 8
	&& AiUse::workersIn("[global]\n;[www]\npm.max_children = 4\n") === null, 'the site\'s PHP workers are read as PHP reads them');
harness_set_setting_mem('joinery_ai_use_at_once', '10');
check(array_map(array('AiUse', 'atOnce'), array(1, 3, 5, 8, 17, 48)) === array(1, 1, 2, 3, 6, 10), 'programs hold a third of them at most, and one always',
	json_encode(array_map(array('AiUse', 'atOnce'), array(1, 3, 5, 8, 17, 48))));

// ===========================================================================
section('An answer begun before the computer said anything');
// ===========================================================================

$written = function (callable $play) {
	ob_start();
	$play(new AiUseAnswer(true));
	return (string)ob_get_clean();
};
$out = $written(function ($a) {
	$a->begin(200, 'text/event-stream', true);
	$a->begin(400, 'application/json');
	$a->piece('{"error":{"message":"too long"}}');
	$a->end('/v1/responses');
});
check(trim($out) === "event: error\ndata: " . '{"type":"error","code":"server_error","message":"too long","param":null}', 'a refusal after that is told in the form of what was asked', $out);
$out = $written(function ($a) {
	$a->begin(200, 'application/json', true);
	$a->piece('{"text":"for x');
	usleep((int)(AiUse::SIGN_OF_LIFE_SECONDS * 1000000) + 50000);
	$a->alive();
	$a->piece(' in y"}');
	$a->end('/v1/chat/completions');
});
$empty = $written(function ($a) {
	$a->begin(200, 'text/event-stream', true);
	$a->begin(200, 'text/event-stream');
	$a->end('/v1/chat/completions');
});
check(strpos($empty, 'gave no answer') !== false, 'an answer that ends with nothing in it says so there too', $empty);
check($out === '{"text":"for x in y"}', 'nothing is put into the middle of an answer in one piece', preg_replace('/ {100,}/', '<8 KB of spaces>', $out));

// ===========================================================================
section('Who may have one');
// ===========================================================================

$session = SessionControl::get_instance();
$admin = make_user('aiuseadmin', 8);
$member = make_user('aiusemember', 0);
$uid = (int)$admin->key;
$refused = '';
try { ApiKey::CreateAppPassword((int)$member->key, AiUse::PURPOSE, 'Not me'); } catch (ApiKeyException $e) { $refused = $e->getMessage(); }
check($refused !== '', 'a member may not', $refused);
$made = ApiKey::CreateAppPassword($uid, AiUse::PURPOSE, 'Pretend PC');
harness_register_model('ApiKey', (int)$made['api_key']->key);
$pw = $made['password'];
$pc = '/joinery_ai/use/' . $pw . '/v1';
check(isset(AiUse::computers()[(int)$made['api_key']->key]), 'an admin may, and the computer is on the list');
check(strpos(AiUse::address($pw), 'http') === 0 && substr(AiUse::address($pw), -strlen($pc)) === $pc, 'and its address is the whole of it');

// The pretend computer that runs AI.
// The computer that runs the AI is paired by a 10; the one that uses it may be added by an 8.
$boss = make_user('aiuseboss', 10);
$made = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, 'Pretend Mac');
harness_register_model('ApiKey', (int)$made['api_key']->key);
$H = array('X-Joinery-App-Secret: ' . $made['password']);
$host = new AiHost(NULL);
$host->set('aih_name', 'Pretend Mac');
$host->set('aih_usr_user_id', (int)$boss->key);
$host->set('aih_apk_api_key_id', (int)$made['api_key']->key);
$host->save();
$host_id = (int)$host->key;
harness_defer(function () use ($host_id) {
	foreach (new MultiAiHost(array('ai_host_id' => $host_id)) as $h) $h->permanent_delete();
});
$report = array('app_version' => '0.2.10', 'chip' => 'Apple M1 Max', 'memory_gb' => 32, 'on_ac' => true, 'platform' => 'macos',
	'state' => 'ready', 'own_model' => $MODEL, 'answers_programs' => false,
	'models' => array(array('id' => $MODEL, 'tools' => true, 'thinking' => 'optional', 'vision' => false, 'context' => 262144, 'loaded_context' => 65536)));
$poll = function (array $changes = array(), bool $want = false) use ($H, $report) {
	$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', $H, array('report' => $changes + $report, 'want_job' => $want));
	return $r['json']['data'] ?? array();
};
$others = array_diff(array_keys(AiHost::forPrograms()), array($host_id));

$r = api_request('GET', '/api/v1/User/' . $uid, array('X-Joinery-App-Secret: ' . $pw));
check($r['status'] >= 400, 'its password opens nothing else', (string)$r['status']);
$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_poll', array('X-Joinery-App-Secret: ' . $pw), array('report' => $report));
check($r['status'] >= 400, 'not the work of a computer that runs AI either', (string)$r['status']);
$r = api_request('GET', '/joinery_ai/use/' . $made['password'] . '/v1/models');
check($r['status'] === 400 && strpos($r['raw'], 'Your Computers') !== false && strpos($r['raw'], $made['password']) === false,
	'and another password does not open this: a 400 that says where to go, without the password', $r['status'] . ' ' . $r['raw']);
$r = api_request('GET', '/joinery_ai/use/v1/models', array('Authorization: Bearer nonsense'));
check($r['status'] === 401, 'a wrong key in a header is a 401', $r['status'] . ' ' . $r['raw']);
$r = api_request('GET', '/joinery_ai/use/v1/models', array('Authorization: Bearer ' . $pw));
check($r['status'] === 200, 'the password as a key works', $r['status'] . ' ' . $r['raw']);

// ===========================================================================
section('An app that answers this site alone is given none of it');
// ===========================================================================

$poll();
if (!$others) {
	$r = api_request('POST', $pc . '/responses', array(), array('model' => $MODEL, 'input' => 'x'));
	check($r['status'] === 400 && strpos($r['raw'], 'older Joinery Local AI') !== false, 'the program is told the app is too old', $r['status'] . ' ' . $r['raw']);
}
$job = AiHostJob::enqueueForProgram($MODEL, '/v1/responses', '{"model":"' . $MODEL . '"}');
check($poll(array(), true)['job'] === null, 'such an app is not handed the request');
$got = $poll(array('answers_programs' => true), true)['job'];
check(($got['id'] ?? 0) === $job && $got['path'] === '/v1/responses' && $got['body'] === '{"model":"' . $MODEL . '"}' && !isset($got['request']),
	'one that answers programs is, as it was written', json_encode($got));
$say = function (array $input) use ($H) {
	return api_request('POST', '/api/v1/action/joinery_ai/ai_host_stream', $H, $input)['json']['data']['status'] ?? null;
};
$say(array('job_id' => $job, 'lines' => 'one é ', 'at' => 0, 'code' => 200, 'type' => 'text/event-stream'));
$again = $say(array('job_id' => $job, 'lines' => 'one é ', 'at' => 0));
$say(array('job_id' => $job, 'lines' => 'two', 'at' => 6));
$r = AiHostJob::readFrom($job, 0);
check($r['text'] === 'one é two' && $again === 'running' && $r['code'] === 200 && $r['type'] === 'text/event-stream', 'a part sent twice is added once', json_encode($r));
AiHostJob::release($job);

$r = api_request('GET', $pc . '/models');
check($r['status'] === 200 && (array_column($r['json']['data'] ?? array(), 'context_length', 'id')[$MODEL] ?? 0) === 65536, 'the list names its model, and how much it takes in', substr($r['raw'], 0, 200));
$r = api_request('GET', $pc . '/models?client_version=0.180.0');
check(in_array($MODEL, array_column($r['json']['models'] ?? array(), 'slug'), true), 'to Codex in its own form', substr($r['raw'], 0, 200));

// ===========================================================================
// The pretend computer, in a child process: check in until a request comes,
// then play $script($job, $say, $finish). It speaks HTTP only.
// ===========================================================================
$computer = function (callable $script) use ($poll, $say, $H) {
	$pid = pcntl_fork();
	if ($pid !== 0) return $pid;
	$ok = false;
	try {
		$until = microtime(true) + 15;
		do {
			$job = $poll(array('answers_programs' => true), true)['job'] ?? null;
			if (!$job) usleep(100000);
		} while (!$job && microtime(true) < $until);
		$at = 0;
		$send = function (string $lines, array $more = array()) use ($job, $say, &$at) {
			$status = $say($more + array('job_id' => $job['id'], 'lines' => $lines, 'at' => $at));
			$at += mb_strlen($lines);
			return $status;
		};
		$finish = function (bool $good, string $why = '') use ($job, $H) {
			$r = api_request('POST', '/api/v1/action/joinery_ai/ai_host_finish', $H, array('job_id' => $job['id'], 'ok' => $good, 'error' => $why));
			return !empty($r['json']['data']['finished']);
		};
		$ok = $job && $script($job, $send, $finish);
	} catch (Throwable $e) {
		$ok = false;
	}
	posix_kill(getmypid(), $ok ? SIGUSR1 : SIGUSR2);
	exit(0);
};
$went_right = function ($pid) {
	pcntl_waitpid($pid, $status);
	return pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGUSR1;
};
/** A program's request, with when each part of the answer came. $hang_up: seconds after which it leaves. */
$program = function (string $path, string $body, float $hang_up = 0) use ($pc) {
	$out = array('text' => '', 'parts' => array(), 'type' => '', 'status' => 0);
	$t = microtime(true);
	// The harness's own handle, so the request reaches the site this suite runs from, a private copy too.
	list($c) = harness_request_handle('POST', $pc . $path, array('headers' => array('Content-Type: application/json'), 'body' => $body, 'encode' => 'raw', 'timeout' => 40));
	curl_setopt_array($c, array(
		CURLOPT_WRITEFUNCTION => function ($c, $data) use (&$out, $t) {
			$plain = preg_replace('/^: +\n\n/m', '', $data);
			$out['text'] .= $data;
			if (trim($plain, " :\n") !== '') $out['parts'][] = round(microtime(true) - $t, 1);
			return strlen($data);
		},
		CURLOPT_NOPROGRESS => false,
		CURLOPT_PROGRESSFUNCTION => function () use ($t, $hang_up) { return $hang_up > 0 && microtime(true) - $t > $hang_up ? 1 : 0; },
	));
	curl_exec($c);
	$out['status'] = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
	$out['type'] = (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE);
	$out['text'] = preg_replace('/^: *\n\n/m', '', $out['text']);
	return $out;
};
$rows = function () use ($db, $MODEL) {
	return (int)$db->query('SELECT COUNT(*) FROM aij_ai_host_jobs WHERE aij_model = ' . $db->quote($MODEL))->fetchColumn();
};
$mine = $others ? null : 'gpt-5';	// a name nobody has goes to the first computer, which is this one only when it is alone

// ===========================================================================
section('The answer comes as it is made');
// ===========================================================================

$body = '{"model":"' . ($mine ?? $MODEL) . '","stream":true,"input":[{"role":"user","content":"Say é"}],"tools":[{"parameters":{}}]}';
$pid = $computer(function ($job, $send, $finish) use ($body) {
	$same = $job['path'] === '/v1/responses' && $job['body'] === $body;
	$send("event: a\ndata: {\"n\":\"é\"}\n\nevent: b\n", array('code' => 200, 'type' => 'text/event-stream'));
	usleep(900000);
	$send("data: {\"n\":2}\n\n");
	return $finish(true) && $same;
});
$a = $program('/responses', $body);
check($went_right($pid), 'the computer got the request byte for byte');
check($a['status'] === 200 && strpos($a['type'], 'text/event-stream') === 0, 'the program gets its status and type', $a['status'] . ' ' . $a['type']);
check($a['text'] === "event: a\ndata: {\"n\":\"é\"}\n\nevent: b\ndata: {\"n\":2}\n\n", 'and its words, whole', json_encode($a['text']));
check(count($a['parts']) >= 2 && end($a['parts']) - $a['parts'][0] >= 0.5, 'the first part long before the last', json_encode($a['parts']));

$pid = $computer(function ($job, $send, $finish) {
	$send('{"error":{"message":"no such tool"}}', array('code' => 422, 'type' => 'application/json'));
	return $finish(true);
});
$a = $program('/chat/completions', '{"model":"' . $MODEL . '","messages":[]}');
$went_right($pid);
check($a['status'] === 400 && $a['text'] === '{"error":{"message":"no such tool"}}', 'a refusal of the computer\'s is passed on, as a 400', $a['status'] . ' ' . $a['text']);

// Other computers may be paired with this site, and it may have a default model.
$shown = $host->newProgramAddress();
$host->load();
harness_register_model('ApiKey', (int)$host->get('aih_programs_apk_id'));
$pid = $computer(function ($job, $send, $finish) use ($MODEL) {
	$send('{"n":1}', array('code' => 200, 'type' => 'application/json'));
	return $finish(true) && $job['model'] === $MODEL;
});
$r = api_request('POST', '/joinery_ai/use/' . $shown . '/v1/chat/completions', array(), array('model' => 'gpt-5', 'messages' => array()));
check($went_right($pid) && $r['raw'] === '{"n":1}', 'over the address its app shows, this computer answers for a name nobody has', $r['status'] . ' ' . $r['raw']);

// ===========================================================================
section('When it goes wrong');
// ===========================================================================

$pid = $computer(function ($job, $send, $finish) { return $finish(false, 'the model ran out of memory'); });
$a = $program('/responses', '{"model":"' . $MODEL . '","stream":true}');
$went_right($pid);
check($a['status'] === 400 && strpos($a['text'], 'the model ran out of memory') !== false, 'a failure before the first word is a refusal with the reason', $a['status'] . ' ' . $a['text']);

$pid = $computer(function ($job, $send, $finish) { return $finish(true); });
$a = $program('/responses', '{"model":"' . $MODEL . '"}');
$went_right($pid);
check($a['status'] === 400 && strpos($a['text'], 'gave no answer') !== false, 'an answer with nothing in it is not passed on as a good one', $a['status'] . ' ' . $a['text']);

$pid = $computer(function ($job, $send, $finish) {
	$send("event: a\ndata: {}\n\n", array('code' => 200, 'type' => 'text/event-stream'));
	return $finish(false, 'its answer broke off');
});
$a = $program('/messages', '{"model":"' . $MODEL . '","stream":true}');
$went_right($pid);
check(strpos($a['text'], "event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"api_error\",\"message\":\"its answer broke off\"}}\n\n") !== false,
	'one after it is told in the form of the stream', $a['text']);

$pid = $computer(function ($job, $send, $finish) {
	$status = $send("data: {}\n\n", array('code' => 200, 'type' => 'text/event-stream'));
	for ($i = 0; $i < 40 && $status === 'running'; $i++) { usleep(250000); $status = $send(''); }
	return $status !== 'running' && $i < 30;
});
$program('/responses', '{"model":"' . $MODEL . '","stream":true}', 1.5);
check($went_right($pid), 'a program that hangs up frees the computer within seconds');
for ($i = 0; $i < 30 && $rows(); $i++) usleep(100000);
check($rows() === 0, 'nothing of any request is left in the database');

$most = AiUse::atOnce();
// Is a request let in? It waits for a computer then, and is ended here by taking its row away.
$let_in = function () use ($program, $db, $MODEL) {
	$a = $program('/responses', '{"model":"' . $MODEL . '"}', 1);
	$ids = $db->query('SELECT aij_ai_host_job_id FROM aij_ai_host_jobs WHERE aij_model = ' . $db->quote($MODEL))->fetchAll(PDO::FETCH_COLUMN);
	foreach ($ids as $id) AiHostJob::release((int)$id);
	return $a['status'] === 0 && count($ids) === 1;
};

// What a request whose PHP was killed leaves behind is a row, and no request.
$left_behind = array();
for ($i = 0; $i < $most; $i++) $left_behind[] = AiHostJob::enqueueForProgram('nobody-has-this', '/v1/responses', '{}');
$in = $let_in();
foreach ($left_behind as $id) AiHostJob::release($id);
check($in, 'rows left by requests that were killed take no place');

// The places are database locks: hold them as requests of other programs would.
$lock = $db->prepare('SELECT pg_try_advisory_lock(hashtext(?), ?)');
$hold = function (int $n) use ($lock) {
	for ($i = 0; $i < 50; $i++) {
		$lock->execute(array(AiUse::PLACES, $n));
		if ($lock->fetchColumn()) return true;
		usleep(100000);
	}
	return false;
};
$held = true;
for ($n = 1; $n < $most; $n++) $held = $hold($n) && $held;
check($held, 'a request that is over gave its place back');
check($let_in(), 'the web server lets in as many as this side counts, so it reads the workers too');
check($hold($most), 'and the last place is given back as well');
$a = $program('/responses', '{"model":"' . $MODEL . '"}');
$db->query('SELECT pg_advisory_unlock_all()');
check($a['status'] === 503 && strpos($a['text'], 'busy') !== false, 'one more than the site takes at once is told to come back, with the code programs do that at', $a['status'] . ' ' . $a['text']);

// ===========================================================================
section('Removed');
// ===========================================================================

$id = 0;
foreach (AiUse::computers() as $k => $c) if ((string)$c->get('apk_name') === 'Pretend PC' && (int)$c->get('apk_usr_user_id') === $uid) $id = $k;
$session->set_api_user($uid);
$bad = ai_use_remove_logic(array('credential_id' => (int)$made['api_key']->key));
$good = ai_use_remove_logic(array('credential_id' => $id));
$session->clear_api_user();
check($bad->error !== null, 'the list removes no other kind of password');
check(!$good->error && !isset(AiUse::computers()[$id]), 'a computer is removed', (string)$good->error);
$r = api_request('GET', $pc . '/models');
check($r['status'] === 400, 'and its address refused at once', $r['status'] . ' ' . $r['raw']);
$secret = ApiKey::SplitAppPassword($pw)['secret_key'];
$left = $db->prepare('SELECT COUNT(*) FROM rql_request_logs WHERE rql_create_time > now() - interval \'10 minutes\' AND rql_request_logs::text ILIKE ?');
$left->execute(array('%' . $secret . '%'));
check((int)$left->fetchColumn() === 0, 'and no row of the request log holds the password');

// ===========================================================================
section('The address a computer\'s own app shows (ai_host_address)');
// ===========================================================================

$run_id = bin2hex(random_bytes(3));
$name = 'Address test ' . $run_id;
$boss = make_user('Aihaddr' . $run_id, 10);
$made = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, $name);
harness_register_model('ApiKey', (int)$made['api_key']->key);
$host = new AiHost(NULL);
$host->set('aih_name', $name);
$host->set('aih_apk_api_key_id', (int)$made['api_key']->key);
$host->set('aih_usr_user_id', (int)$boss->key);
$host->save();
harness_register_model('AiHost', (int)$host->key);

$call = function (string $action, string $password, array $body = array()) {
	$r = harness_request('POST', '/api/v1/action/joinery_ai/' . $action, array('headers' => array('X-Joinery-App-Secret: ' . $password), 'body' => $body));
	return array($r['status'], json_decode($r['body'], true)['data'] ?? array(), $r['body']);
};
$stands = fn() => $call('ai_host_poll', $made['password'], array('report' => array('state' => 'preparing', 'platform' => 'macos', 'memory_gb' => 32)))[1]['program_address'] ?? null;
$get = function () use ($call, &$made, &$host) {
	list($status, $data, $body) = $call('ai_host_address', $made['password']);
	$host->load();
	if ($host->get('aih_programs_apk_id')) harness_register_model('ApiKey', (int)$host->get('aih_programs_apk_id'));
	return $status === 200 ? (string)($data['password'] ?? '') : 'refused: ' . $body;
};
$opens = fn(string $password) => harness_request('GET', AiUse::ROUTE . '/' . $password . '/v1/models');

check($stands() === array('state' => 'none'), 'before that the check-in says there is none', json_encode($stands()));
$first = $get();
check(ApiKey::SplitAppPassword($first) !== null, 'it is given a password', preg_replace('/-[a-z2-7]{52}$/', '-…', $first));
$now = $stands();
check(($now['state'] ?? '') === 'live' && strpos($first, ($now['id'] ?? '?') . '-') === 0 && strlen($first) - strlen($now['id']) === 53,
	'the check-in says it is live, by what it begins with and no more', json_encode($now));
check($opens($first)['status'] === 200, 'it opens this site\'s AI');
$r = $call('ai_host_poll', $first, array('report' => array()));
check(in_array($r[0], array(401, 403), true), 'and nothing of the computer\'s own', (string)$r[0]);
$r = $call('ai_host_address', $first);
check(in_array($r[0], array(401, 403), true), 'so it gets no other address either', (string)$r[0]);

// ===========================================================================
section('Another in its place');
// ===========================================================================

$second = $get();
$r = $opens($first);
check($r['status'] === 400 && strpos($r['body'], 'Copy the address again from Joinery Local AI') !== false && strpos($r['body'], $first) === false,
	'the old one is refused, and says where the new one is', $r['status'] . ' ' . substr($r['body'], 0, 300));
check($opens($second)['status'] === 200 && strpos($second, $stands()['id'] . '-') === 0, 'the new one works, and is the one the check-in names');

// ===========================================================================
section('It on Your Computers');
// ===========================================================================

$jar = harness_jar_new('aihaddr');
harness_web_login($jar, $boss->get('usr_email'), 'TestPassword_Aihaddr' . $run_id);
$page = harness_request('GET', '/admin/joinery_ai/computers', array('jar' => $jar))['body'];
check(substr_count($page, 'With the address Joinery Local AI shows on ' . $name . '.') === 1, 'the list says which computer it came from');
$removed = ai_use_remove_logic(array('credential_id' => (int)$host->get('aih_programs_apk_id')));
check(!$removed->error && $opens($second)['status'] === 400, 'an admin ends it there', (string)$removed->error);
check($stands() === array('state' => 'ended'), 'the app is told that it was ended, so it does not get another by itself', json_encode($stands()));
(new ApiKey((int)$host->get('aih_programs_apk_id'), TRUE))->permanent_delete();
check($stands() === array('state' => 'ended'), 'also once that credential was deleted for good', json_encode($stands()));
$third = $get();
check($opens($third)['status'] === 200 && $stands()['state'] === 'live', 'a person who asks for one there gets one');

// ===========================================================================
section('It ends with the computer');
// ===========================================================================

$credential = new ApiKey((int)$made['api_key']->key, TRUE);
$credential->set('apk_is_active', false);
$credential->save();
$r = $opens($third);
check($r['status'] === 400 && strpos($r['body'], 'was removed from this site') !== false, 'its credential revoked elsewhere: refused', $r['status'] . ' ' . substr($r['body'], 0, 200));
$credential->set('apk_is_active', true);
$credential->save();
check($opens($third)['status'] === 200, 'and not otherwise');
// Removed by an answer that was slow: this object does not know of the address.
$host->load();
$late = new AiHost((int)$host->key, TRUE);
$fourth = $get();
$late->remove();
$credentials = (new MultiApiKey(array('usr_user_id' => (int)$boss->key, 'purpose' => AiUse::PURPOSE, 'deleted' => false)))->count();
check($opens($fourth)['status'] === 400 && $credentials === 0, 'removed: no address of it is left', (string)$credentials);
$told = '';
try { $late->newProgramAddress(); } catch (ApiKeyException $e) { $told = $e->getMessage(); }
check($told !== '', 'and a removed one gets none', $told);

// The computer's own credential deleted for good (API Keys, Permanent Delete) takes the computer along.
$made = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, $name . ' b');
$host = new AiHost(NULL);
$host->set('aih_name', $name . ' b');
$host->set('aih_apk_api_key_id', (int)$made['api_key']->key);
$host->set('aih_usr_user_id', (int)$boss->key);
$host->save();
$fifth = $get();
$worked = $opens($fifth)['status'];
(new ApiKey((int)$made['api_key']->key, TRUE))->permanent_delete();
$left = (new MultiAiHost(array('ai_host_id' => (int)$host->key)))->count();
check($worked === 200 && $left === 0 && $opens($fifth)['status'] === 400, 'its credential deleted for good: the address ends too', $worked . ', computers left ' . $left);

harness_finish();
