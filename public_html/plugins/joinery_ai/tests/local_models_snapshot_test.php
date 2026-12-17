<?php
/** @joinery-test
 * name: joinery_ai_local_models_snapshot
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The local endpoint lists what its server reports (AiLocalModels,
 * specs/joinery_ai_local_model_autodetect.md):
 *
 *  - an Ollama /api/tags answer is parsed: :latest stripped, embedding models,
 *    Ollama cloud models and ids another endpoint declares dropped, facts kept;
 *  - only a new digest costs an /api/show;
 *  - a server that does not answer keeps the snapshot and is never re-read
 *    through the /v1/models fallback; a 404 falls back, sending the key;
 *  - another address hides the snapshot; an empty address turns local off;
 *  - the list is capped and ordered measured, research, then the rest;
 *  - the upgrade seed keeps the typed list and its order;
 *  - a reference entry with trust cloud lowers a listed model's trust;
 *  - the chat picker hides known-basic local models but never the default,
 *    the chat's own model, or everything;
 *  - the offer model; /api/ps name matching without :latest.
 *
 * No network: a fake transport answers. Runs on the test database because the
 * refresh writes its managed settings as real rows.
 *
 * Run: php tests/run.php test-db --filter=joinery_ai_local_models_snapshot
 *
 * @version 1.2 - answering(): kept across requests, flips with the server
 * @version 1.1 - lastRefreshAnswered and the task's report on a sleeping server
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

const LMS_BASE = 'http://127.0.0.1:1/v1';

// Only the local endpoint is in play, so the picker and catalog are about it.
foreach (['joinery_ai_anthropic_api_key', 'joinery_ai_fireworks_api_key', 'joinery_ai_venice_api_key',
		'joinery_ai_hosted_api_key', 'joinery_ai_local_api_key'] as $k) {
	harness_set_setting_mem($k, '');
}
harness_set_setting_mem('joinery_ai_paired_hosts_enabled', '0');
harness_set_setting_mem('joinery_ai_default_model', '');
harness_set_setting_mem('joinery_ai_local_base_url', LMS_BASE);

/** Start from no snapshot at all. */
function lms_reset(): void {
	Setting::put(AiLocalModels::ANSWERING_SETTING, '1');
	Setting::put(AiLocalModels::SNAPSHOT_SETTING, '');
	Setting::put(AiLocalModels::OFFER_SETTING, '');
	AiEndpointRegistry::clearCache();
}
harness_defer('lms_reset');

/** A fake server. $tags: list for /api/tags, or an int status, or null (unreachable). */
function lms_server(&$calls, $tags, $v1 = null): callable {
	return function (string $method, string $url, array $opts) use (&$calls, $tags, $v1) {
		$calls[] = [$method, $url, $opts];
		if (substr($url, -9) === '/api/tags') {
			if ($tags === null) return null;
			if (is_int($tags)) return ['status' => $tags, 'body' => 'not found'];
			return ['status' => 200, 'body' => json_encode(['models' => $tags])];
		}
		if (substr($url, -9) === '/api/show') {
			return ['status' => 200, 'body' => json_encode([
				'capabilities' => ['completion'],
				'model_info' => ['llama.context_length' => 32768],
			])];
		}
		if (substr($url, -7) === '/models') {
			if ($v1 === null) return null;
			return ['status' => 200, 'body' => json_encode(['object' => 'list', 'data' => $v1])];
		}
		return ['status' => 404, 'body' => ''];
	};
}
function lms_count(array $calls, string $suffix): int {
	return count(array_filter($calls, function ($c) use ($suffix) { return substr($c[1], -strlen($suffix)) === $suffix; }));
}
function lms_tag(string $name, array $caps, string $digest, array $extra = []): array {
	return array_merge(['name' => $name, 'model' => $name, 'digest' => $digest, 'capabilities' => $caps], $extra);
}

$TAGS = [
	lms_tag('gemma4-31b-heretic:latest', ['completion', 'tools', 'thinking', 'vision'], 'd-gemma'),
	lms_tag('qwen3:4b', ['completion', 'tools'], 'd-qwen4b'),
	lms_tag('zeta-7b:latest', ['completion'], 'd-zeta'),
	lms_tag('alpha-13b', ['completion', 'tools'], 'd-alpha'),
	lms_tag('mytuned:latest', ['completion', 'tools'], 'd-mytuned'),
	lms_tag('claude-3-proxy', ['completion', 'tools'], 'd-claudeproxy'),
	lms_tag('gpt-oss:20b', ['completion', 'tools', 'thinking'], 'd-gptoss'),
	lms_tag('hf.co/someone/model-q4', ['completion'], 'd-hf'),
	lms_tag('nomic-embed-text:latest', ['embedding'], 'd-embed'),
	lms_tag('gpt-oss:120b-cloud', ['completion', 'tools'], 'd-cloud1', ['remote_host' => 'https://ollama.com:443']),
	lms_tag('deepseek-v4:cloud', ['completion'], 'd-cloud2'),
	lms_tag('claude-opus-5-5', ['completion', 'tools'], 'd-declared'),
];

// =========================================================================
section('An Ollama answer');
// =========================================================================
lms_reset();
$calls = [];
AiLocalModels::useTransport(lms_server($calls, $TAGS));
$snap = AiLocalModels::refresh();
$ids = array_keys(AiLocalModels::models());

check(($snap['source'] ?? '') === 'ollama', 'the answer came from /api/tags');
check(in_array('gemma4-31b-heretic', $ids, true) && !in_array('gemma4-31b-heretic:latest', $ids, true),
	':latest is stripped', implode(', ', $ids));
check(!in_array('nomic-embed-text', $ids, true), 'a model without completion (embedding) is dropped');
check(!in_array('gpt-oss:120b-cloud', $ids, true) && !in_array('deepseek-v4:cloud', $ids, true),
	'Ollama cloud models are dropped (remote_host, :cloud)');
check(!in_array('claude-opus-5-5', $ids, true), 'an id another endpoint declares is not taken over');
check($ids === ['qwen3:4b', 'claude-3-proxy', 'gemma4-31b-heretic', 'alpha-13b', 'gpt-oss:20b', 'hf.co/someone/model-q4', 'mytuned', 'zeta-7b'],
	'order: measured, then research, then the rest, each by id', implode(', ', $ids));
check(lms_count($calls, '/api/show') === 8, 'one /api/show per new model kept, none for a dropped one', (string)lms_count($calls, '/api/show'));
check(lms_count($calls, '/models') === 0, 'no fallback when Ollama answered');

$gemma = AiEndpointRegistry::model('gemma4-31b-heretic');
check($gemma !== null && $gemma['attachments']['vision'] === true && $gemma['tools'] === true
	&& $gemma['context'] === 32768 && $gemma['thinking'] === 'optional',
	'facts come from the report: vision, tools, thinking, context from /api/show');
check(($gemma['trust'] ?? '') === 'local' && ($gemma['tier'] ?? '') === 'capable', 'gemma4 31b: local, capable');
check((AiEndpointRegistry::model('claude-3-proxy')['trust'] ?? '') === 'cloud',
	'a cloud-only name (claude*) listed by the server is graded cloud');
check((AiEndpointRegistry::model('gpt-oss:20b')['trust'] ?? '') === 'local', 'gpt-oss (open weights) stays local');
check((AiEndpointRegistry::model('hf.co/someone/model-q4')['trust'] ?? '') === 'local',
	'an hf.co/... id with slashes stays local');
check(AiEndpointRegistry::isAvailable('local'), 'the local endpoint is available');

// =========================================================================
section('A steady server, a sleeping one');
// =========================================================================
$calls = [];
AiLocalModels::refresh();
check(lms_count($calls, '/api/show') === 0, 'known digests cost no /api/show');
check(AiLocalModels::lastRefreshAnswered(), 'an answered refresh says so');
check(AiLocalModels::answering(), 'and the server is kept as answering');

$before = AiLocalModels::current();
$calls = [];
AiLocalModels::useTransport(lms_server($calls, null, [['id' => 'leak-me']]));
AiLocalModels::refresh();
check(AiLocalModels::current() == $before, 'no answer keeps the snapshot');
check(lms_count($calls, '/models') === 0, 'no answer never falls back to /v1/models');
check(!AiLocalModels::lastRefreshAnswered(), 'a refresh with no answer says so, though it returns the kept list');
check(!AiLocalModels::answering(), 'and the server is kept as not answering');
require_once(PathHelper::getIncludePath('plugins/joinery_ai/tasks/RefreshLocalModels.php'));
$task = (new RefreshLocalModels())->run([]);
check(($task['status'] ?? '') === 'skipped' && strpos((string)($task['message'] ?? ''), 'No answer from the server; kept the last list') === 0,
	'the task reports a sleeping server as skipped, naming the kept list', json_encode($task));

// =========================================================================
section('A server that is not Ollama');
// =========================================================================
harness_set_setting_mem('joinery_ai_local_api_key', 'fixture-local-key');
$calls = [];
AiLocalModels::useTransport(lms_server($calls, 404, [
	['id' => 'served-model:latest'], ['id' => 'text-embedding-3'], ['id' => 'openai/gpt-5'],
]));
$snap = AiLocalModels::refresh();
$ids = array_keys(AiLocalModels::models());
$v1call = array_values(array_filter($calls, function ($c) { return substr($c[1], -7) === '/models'; }))[0] ?? null;
check(($snap['source'] ?? '') === 'openai', 'a 404 on /api/tags falls back to /v1/models');
check($v1call !== null && ($v1call[2]['headers']['Authorization'] ?? '') === 'Bearer fixture-local-key',
	'the fallback sends the local API key');
check(in_array('served-model:latest', $ids, true), ':latest is kept off the Ollama path');
check(!in_array('text-embedding-3', $ids, true), 'an embed id is dropped on the fallback');
check((AiEndpointRegistry::model('openai/gpt-5')['trust'] ?? '') === 'cloud', 'openai/* is graded cloud');
check(AiEndpointRegistry::model('served-model:latest')['tools'] === true
	&& AiEndpointRegistry::model('served-model:latest')['context'] === null,
	'fallback models take the stated defaults');
harness_set_setting_mem('joinery_ai_local_api_key', '');

// =========================================================================
section('Address');
// =========================================================================
harness_set_setting_mem('joinery_ai_local_base_url', 'http://127.0.0.1:2/v1');
AiEndpointRegistry::clearCache();
check(AiLocalModels::current() === null && !AiLocalModels::hasModels(), 'another address hides the old snapshot');
check(!AiEndpointRegistry::isAvailable('local'), 'and the local endpoint is not available');
// A blank in-memory setting falls through to the table, so the empty address
// is written as the real row on the test database, and put back after.
$lms_q = DbConnector::get_instance()->get_db_link()->prepare("SELECT stg_value FROM stg_settings WHERE stg_name = ?");
$lms_q->execute(['joinery_ai_local_base_url']);
$lms_stored_base = (string)$lms_q->fetchColumn();
Setting::put('joinery_ai_local_base_url', '');
AiEndpointRegistry::clearCache();
$calls = [];
check(AiLocalModels::refresh() === null && $calls === [], 'an empty address is off: nothing is asked');
Setting::put('joinery_ai_local_base_url', $lms_stored_base);
harness_set_setting_mem('joinery_ai_local_base_url', LMS_BASE);
AiEndpointRegistry::clearCache();

// =========================================================================
section('Cap');
// =========================================================================
$many = [];
for ($i = 0; $i < 250; $i++) $many[] = lms_tag(sprintf('m%03d-7b', $i), ['completion'], "d-many-$i");
$calls = [];
AiLocalModels::useTransport(lms_server($calls, $many));
AiLocalModels::refresh();
check(count(AiLocalModels::models()) === AiLocalModels::MAX_MODELS, 'the list is capped', (string)count(AiLocalModels::models()));

// =========================================================================
section('Upgrade seed');
// =========================================================================
lms_reset();
check(AiLocalModels::seedFromTyped('zz-typed-9b, aa-typed-9b, zz-typed-9b') === true, 'the typed list seeds an empty snapshot');
check(array_keys(AiLocalModels::models()) === ['zz-typed-9b', 'aa-typed-9b'], 'typed order kept, duplicates dropped');
check((AiLocalModels::current()['source'] ?? '') === 'typed', 'source: typed');
check(AiLocalModels::seedFromTyped('other-9b') === false, 'an existing snapshot is never overwritten by a seed');

// =========================================================================
section('Chat picker and offer model');
// =========================================================================
lms_reset();
$calls = [];
AiLocalModels::useTransport(lms_server($calls, $TAGS));
AiLocalModels::refresh();
$chat = LlmProviderFactory::chatModels();
check(!isset($chat['qwen3:4b']) && isset(LlmProviderFactory::allModels()['qwen3:4b']),
	'a known-basic local model is hidden from chat, not from recipes');
check(isset($chat['mytuned']), 'a name with no size and no entry is shown');
check(isset(LlmProviderFactory::chatModels('qwen3:4b')['qwen3:4b']), "the chat's own model is always shown");
harness_set_setting_mem('joinery_ai_default_model', 'qwen3:4b');
check(isset(LlmProviderFactory::chatModels()['qwen3:4b']), 'the site default is always shown');
check(AiLocalModels::offerModel() === 'gemma4-31b-heretic',
	'offer model: a hidden default and a cloud-graded name are not offered; the first shown local model is',
	AiLocalModels::offerModel());
harness_set_setting_mem('joinery_ai_default_model', 'alpha-13b');
check(AiLocalModels::offerModel() === 'alpha-13b', 'offer model: the default when shown');
harness_set_setting_mem('joinery_ai_default_model', '');
AiLocalModels::useTransport(lms_server($calls, [lms_tag('qwen3:4b', ['completion'], 'd-only')]));
lms_reset();
AiLocalModels::refresh();
// Only provable where nothing else is configured: a stored cloud key on this
// database would leave the picker non-empty (a blank in-memory key falls
// through to the table).
if (count(LlmProviderFactory::allModels()) === 1) {
	check(isset(LlmProviderFactory::chatModels()['qwen3:4b']), 'a filter that would leave nothing leaves everything');
} else {
	check(!isset(LlmProviderFactory::chatModels()['qwen3:4b']), 'other models configured here: the known-basic one is still hidden');
}

// =========================================================================
section('/api/ps names');
// =========================================================================
check(AiEndpointRegistry::sameOllamaName('qwen4-35b-a3b-ud-q3kxl:latest', 'qwen4-35b-a3b-ud-q3kxl'),
	'name:latest matches the bare id');
check(!AiEndpointRegistry::sameOllamaName('qwen3.5:9b', 'qwen3.5:9b-nvfp4'), 'a different tag does not match');

AiLocalModels::useTransport(null);
harness_finish();
