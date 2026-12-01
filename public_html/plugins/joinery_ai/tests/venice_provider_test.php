<?php
/** @joinery-test
 * name: joinery_ai_venice_provider
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The Venice endpoint:
 *
 *  - unavailable while joinery_ai_venice_api_key is empty, available once set;
 *  - its catalog models are trusted (Venice's private models only), each with
 *    its tier and price, and a reasoning level a model does not take maps to
 *    one it does;
 *  - the factory builds a VeniceProvider for it;
 *  - every request turns off Venice's own system prompt, and thinking off also
 *    sets venice_parameters.disable_thinking (no network: a mocked HTTP
 *    client records what was sent).
 *
 * The key is set in memory only; nothing is written.
 *
 * Run: php tests/run.php --filter=joinery_ai_venice_provider
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/LlmProviderFactory.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/VeniceProvider.php'));

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

harness_defer(function () { AiEndpointRegistry::clearCache(); });

// ===========================================================================
section('No key: unavailable. A key: available');
// ===========================================================================

harness_set_setting_mem('joinery_ai_venice_api_key', '');
AiEndpointRegistry::clearCache();
check(!AiEndpointRegistry::isAvailable('venice'), 'with no key the Venice endpoint is not available');
check(AiEndpointRegistry::model('zai-org-glm-5-2') === null, 'and its models are not in the catalog');

harness_set_setting_mem('joinery_ai_venice_api_key', 'venice-test-key');
AiEndpointRegistry::clearCache();
check(AiEndpointRegistry::isAvailable('venice'), 'with a key the Venice endpoint is available');

$expect = [
	'openai-gpt-oss-120b'      => ['capable', 0.07, 0.30],
	'deepseek-v4-1-flash-1017' => ['capable', 0.30, 1.20],
	'zai-org-glm-5-2'          => ['frontier', 1.40, 4.40],
];
$served = array_keys(AiEndpointRegistry::modelsFor('venice'));
check(array_slice($served, 0, 3) === array_keys($expect), 'it serves the three original private models first', json_encode($served));
check(count($served) === 15, 'and fifteen in all (the curated set)', (string)count($served));

// Private models keep the endpoint's grade; the ones Venice passes to their
// maker are cloud, each by its own declaration.
$private = ['z-ai-glm-5-3', 'kimi-k3-1-pro', 'qwen-4-max', 'deepseek-v4-pro', 'venice-uncensored-1-2'];
$passed_on = ['venice/claude-opus-5-5', 'venice/claude-sonnet-5-5', 'venice/claude-haiku-5-5',
	'openai-gpt-62-sol', 'openai-gpt-6-luna', 'gemini-4-carbon', 'gemini-3-8-flash'];
check(count(array_filter($private, function ($id) { return AiEndpointRegistry::trustForModel($id) === 'trusted'; })) === count($private),
	'Venice\'s private models are trusted');
check(count(array_filter($passed_on, function ($id) { return AiEndpointRegistry::trustForModel($id) === 'cloud'; })) === count($passed_on),
	'its Claude, GPT and Gemini models are cloud: Venice passes the text to their maker');
$opus = AiEndpointRegistry::model('venice/claude-opus-5-5');
check($opus !== null && $opus['wire_id'] === 'claude-opus-5-5' && $opus['endpoint'] === 'venice',
	'Claude through Venice has its own catalog id and sends Venice\'s name', json_encode($opus['wire_id'] ?? null));
$direct = AiEndpointRegistry::endpoint('anthropic');
check($direct !== null && in_array('claude-opus-5-5', array_column($direct['models'], 'id'), true),
	'and the plain id stays Anthropic\'s own');
$res = AiModelResolver::resolve(AiModelRequirement::make()->withPurpose('the test')->withPin('venice/claude-opus-5-5')
	->withTrustFloor(AiModelRequirement::TRUST_ANY));
check($res->modelId() === 'venice/claude-opus-5-5' && $res->wireId() === 'claude-opus-5-5',
	'a pin to it resolves, and the request carries the wire name', $res->wireId());
$refused = AiModelResolver::tryResolve(AiModelRequirement::make()->withPurpose('the test')
	->withPin('venice/claude-opus-5-5')->withTrustFloor(AiModelRequirement::TRUST_TRUSTED), $why);
check($refused === null || $refused->trust() !== 'cloud', 'a trusted floor never runs a cloud Venice model', (string)$why);
foreach ($expect as $id => [$tier, $in, $out]) {
	$e = AiEndpointRegistry::model($id);
	check($e !== null && $e['endpoint'] === 'venice' && $e['trust'] === 'trusted' && $e['tier'] === $tier
		&& $e['tools'] === true,
		"$id: venice, trusted, $tier, takes tools", json_encode($e));
	check($e !== null && (float)$e['cost']['input'] === $in && (float)$e['cost']['output'] === $out,
		"$id: priced at \$$in/M in and \$$out/M out", json_encode($e['cost'] ?? null));
}

$glm = AiEndpointRegistry::model('zai-org-glm-5-2');
$d = AiModelResolver::thinkingDirectiveFor($glm ?? [], AiModelRequirement::make()->withThinkingLevel('low'));
check($d['enabled'] === true && $d['effort'] === 'high',
	'GLM 5.2 takes high and max only, so low reasoning runs at high', json_encode($d));
$d = AiModelResolver::thinkingDirectiveFor($glm ?? [], AiModelRequirement::make());
check($d['enabled'] === false, 'and no reasoning asked turns it off', json_encode($d));

$provider = LlmProviderFactory::forEndpoint('venice');
check($provider instanceof VeniceProvider && $provider->id() === 'venice',
	'the factory builds a VeniceProvider for it', get_class($provider));
check($provider->reachabilityProbe() === null, 'a cloud host: no pre-flight probe');

// ===========================================================================
section('What every request carries');
// ===========================================================================

$sse = 'data: ' . json_encode(['choices' => [['delta' => ['content' => 'ok'], 'finish_reason' => 'stop']]]) . "\n\n"
	. 'data: ' . json_encode(['choices' => [], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1]]) . "\n\n"
	. "data: [DONE]\n\n";
$sent = [];
$responses = [];
for ($i = 0; $i < 2; $i++) {
	$responses[] = new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($sse));
}
$stack = HandlerStack::create(new MockHandler($responses));
$stack->push(Middleware::history($sent));
$venice = new VeniceProvider('venice-test-key', VeniceProvider::DEFAULT_BASE_URL,
	'zai-org-glm-5-2', 30, new Client(['handler' => $stack]));

$base = ['model' => 'zai-org-glm-5-2', 'max_tokens' => 16, 'system' => [['type' => 'text', 'text' => 'sys']],
	'messages' => [['role' => 'user', 'content' => 'hi']]];

$answer = $venice->createMessage($base);
$body = json_decode((string)end($sent)['request']->getBody(), true);
check(($answer['content'][0]['text'] ?? '') === 'ok', 'the answer reads back');
check(($body['venice_parameters']['include_venice_system_prompt'] ?? null) === false,
	'Venice\'s own system prompt is turned off', json_encode($body['venice_parameters'] ?? null));
check(($body['venice_parameters']['disable_thinking'] ?? null) === true && ($body['reasoning_effort'] ?? null) === 'none',
	'thinking off: disable_thinking and reasoning_effort none', json_encode($body));
$last = end($sent)['request'];
check((string)$last->getUri() === 'https://api.venice.ai/api/v1/chat/completions'
	&& $last->getHeaderLine('authorization') === 'Bearer venice-test-key',
	'sent to Venice with the key as a Bearer token', (string)$last->getUri());

$venice->createMessage($base + ['thinking' => ['enabled' => true, 'effort' => 'high', 'level' => 'high']]);
$body = json_decode((string)end($sent)['request']->getBody(), true);
check(($body['reasoning_effort'] ?? null) === 'high' && !isset($body['venice_parameters']['disable_thinking'])
	&& ($body['venice_parameters']['include_venice_system_prompt'] ?? null) === false,
	'thinking on: the effort is sent, thinking is not disabled, the system prompt stays off', json_encode($body));

harness_finish();
