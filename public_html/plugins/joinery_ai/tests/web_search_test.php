<?php
/** @joinery-test
 * name: joinery_ai_web_search
 * tier: db
 * env: dev-only
 * needs: [dev-web]
 */
/**
 * The site's web search (WebSearch), for the assistant and for the programs
 * that use the AI of a paired computer.
 *
 *  - programs get it only with the switch on and a key, and the check-in says so
 *  - the action answers with the text of the pages; the switch is asked there too
 *  - each refusal of Brave is told in words, as a 422 and never as a 401 or 403,
 *    which a computer takes as its removal; only a wrong credential is one
 *  - the assistant's own search gives the model the same text as ever
 *
 * No request leaves the box: Brave's answers are prepared here.
 *
 * Run: php tests/run.php db --only=plugins/joinery_ai/tests/web_search_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/http.php');
harness_boot();
foreach (array('search', 'poll') as $f) {
	require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/ai_host_' . $f . '_logic.php'));
}
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/WebSearchTool.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/** What Brave is asked, and what it answers next. */
$asked = array();
$brave = function (...$answers) use (&$asked) {
	$asked = array();
	$stack = HandlerStack::create(new MockHandler($answers));
	$stack->push(Middleware::history($asked));
	WebSearch::$client = new Client(array('handler' => $stack));
};
harness_defer(function () { WebSearch::$client = null; });
WebSearch::$wait_ms = 0;
$json = fn(int $status, array $body) => new Response($status, array(), json_encode($body));
$found = array('grounding' => array('generic' => array(
	array('url' => 'https://a.example/1', 'title' => ' One ', 'snippets' => array('first', 'second', 7)),
	array('title' => 'no address', 'snippets' => array('x')),
	array('url' => 'https://a.example/2'),
)));

$boss = make_user('aiwsboss', 10);
harness_set_setting_mem('joinery_ai_paired_hosts_enabled', '1');
$made = ApiKey::CreateAppPassword((int)$boss->key, AiHost::PURPOSE, 'Search test');
$key = $made['api_key'];
harness_register_model('ApiKey', (int)$key->key);
$host = new AiHost(NULL);
$host->set('aih_name', 'Search test');
$host->set('aih_apk_api_key_id', (int)$key->key);
$host->set('aih_usr_user_id', (int)$boss->key);
$host->save();
harness_register_model('AiHost', (int)$host->key);

/** Call an action as the paired computer does, or with no computer behind it. */
$as = function (?ApiKey $credential, callable $call) {
	$current = new ReflectionProperty('ApiAuth', 'current_api_key');
	$current->setValue(null, $credential);
	try { return $call(); } finally { $current->setValue(null, null); }
};
$search = fn(array $input) => $as($key, fn() => ai_host_search_logic($input));
$status = fn(LogicResult $r) => (int)($r->data['http_status'] ?? 422);

section('Who gets it');
foreach (array(array('', '1', false), array('KEY', '0', false), array('KEY', '1', true)) as [$brave_key, $switch, $offered]) {
	harness_set_setting_mem('joinery_ai_brave_search_api_key', $brave_key);
	harness_set_setting_mem('joinery_ai_use_web_search', $switch);
	$brave($json(200, $found));
	$named = ($brave_key === '' ? 'no key' : 'a key') . ', switch ' . ($switch === '1' ? 'on' : 'off');
	$poll = $as($key, fn() => ai_host_poll_logic(array('report' => array('state' => 'preparing', 'platform' => 'macos'))));
	check(($poll->data['web_search'] ?? null) === $offered, "$named: the check-in says " . ($offered ? 'yes' : 'no'), json_encode($poll->data['web_search'] ?? null) . ' ' . $poll->error);
	$r = $search(array('query' => 'x'));
	check((bool)$r->error === !$offered && count($asked) === ($offered ? 1 : 0), "$named: a search is " . ($offered ? 'made' : 'refused, and Brave is not asked'), (string)$r->error);
	if (!$offered) check($status($r) === 422, 'and the refusal is a 422', (string)$status($r));
}
check(SettingsDeclarations::isDeclared('joinery_ai_use_web_search') && (string)get_setting_raw('joinery_ai_use_web_search') !== '1', 'the switch is declared, and off until somebody turns it on');

section('What the computer gets');
$brave($json(200, $found));
$r = $search(array('query' => "  newest\nPostgreSQL  ", 'tokens' => 4096));
check(($r->data['pages'] ?? null) === array(
	array('title' => 'One', 'url' => 'https://a.example/1', 'text' => array('first', 'second')),
	array('title' => '', 'url' => 'https://a.example/2', 'text' => array()),
), 'title, address and text of each page that has an address', json_encode($r->data));
$request = $asked[0]['request'];
parse_str($request->getUri()->getQuery(), $sent);
check($request->getUri()->getHost() === 'api.search.brave.com' && $request->getUri()->getPath() === '/res/v1/llm/context'
	&& $request->getHeaderLine('X-Subscription-Token') === 'KEY', 'Brave is asked for text of pages, with the site\'s key', (string)$request->getUri());
check($sent === array('q' => 'newest PostgreSQL', 'maximum_number_of_tokens' => '4096'), 'for the question and as much text as was asked', json_encode($sent));
foreach (array(array(5, 1024), array(100000, 8192)) as [$wanted, $given]) {
	$brave($json(200, $found));
	$search(array('query' => str_repeat('word ', 100) . str_repeat('é', 700), 'tokens' => $wanted));
	parse_str($asked[0]['request']->getUri()->getQuery(), $sent);
	check((int)$sent['maximum_number_of_tokens'] === $given && count(explode(' ', $sent['q'])) === 75, "$wanted tokens become $given, and a long question is cut to 75 words");
}
$brave($json(200, array('grounding' => array())));
check(($search(array('query' => 'x'))->data['pages'] ?? null) === array(), 'nothing found is an empty list, not an error');

section('What Brave refuses');
$refusal = fn(int $status, string $code) => $json($status, array('error' => array('code' => $code, 'detail' => 'Because.')));
$cases = array(
	'the month is used up'      => array($refusal(429, 'QUOTA_LIMITED'), 'The searches of this month are used up at Brave.'),
	'the limit set there'       => array($refusal(402, 'USAGE_LIMIT_EXCEEDED'), 'The searches of this month are used up at Brave.'),
	'too many at once'          => array($refusal(429, 'RATE_LIMITED'), 'Brave is asked too often at the moment.'),
	'a wrong key'               => array($refusal(422, 'SUBSCRIPTION_TOKEN_INVALID'), 'Brave does not know this site\'s key.'),
	'a wrong key, said with 401' => array($refusal(401, ''), 'Brave does not know this site\'s key.'),
	'a 403'                     => array($refusal(403, 'X'), 'Brave refused (403): Because.'),
	'an error page'             => array(new Response(500, array(), '<html>'), 'Brave refused (500).'),
	'an answer that is none'    => array(new Response(200, array(), '<html>'), 'Brave\'s answer could not be read.'),
	'no answer'                 => array(new ConnectException('x', new Request('GET', '/')), 'Brave could not be reached.'),
);
foreach ($cases as $what => [$answer, $told]) {
	$brave($answer, $answer);
	$r = $search(array('query' => 'x'));
	check($r->error === $told && $status($r) === 422, "$what is told in words, as a 422", $r->error . ' ' . $status($r));
	check(count($asked) === ($what === 'too many at once' ? 2 : 1), $what === 'too many at once' ? 'after it was tried once more' : 'at once', (string)count($asked));
}
$brave($refusal(429, 'RATE_LIMITED'), $json(200, $found));
check(count($search(array('query' => 'x'))->data['pages'] ?? array()) === 2, 'too many at once: the second try brings the pages');
$brave($json(200, $found));
check($search(array('query' => ' '))->error === 'The search had no question.' && !$asked, 'an empty question is refused without asking Brave');
$r = $as(null, fn() => ai_host_search_logic(array('query' => 'x')));
check(!empty($r->data['unpaired']) && !$asked, 'without a computer behind the credential nothing is searched');

section('In a request of its own');
// This test loads the web client itself; the action has nobody else to do it.
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export(PathHelper::getIncludePath('includes/PathHelper.php'), true)
	. '; WebSearch::key(); echo class_exists("GuzzleHttp\\Client") ? "there" : "missing";') . ' 2>&1', $alone);
check(end($alone) === 'there', 'WebSearch brings the web client it asks Brave with', implode("\n", $alone));

section('Over the API');
harness_http_boot($argv);
$post = fn(string $action, array $headers, array $body) => harness_request('POST', '/api/v1/action/joinery_ai/' . $action, array('headers' => $headers, 'body' => $body));
// The site's own settings hold here: localdev has no key.
if (get_setting_raw('joinery_ai_brave_search_api_key') == '' && (string)get_setting_raw('joinery_ai_paired_hosts_enabled') === '1') {
	$r = $post('ai_host_search', array('X-Joinery-App-Secret: ' . $made['password']), array('query' => 'x'));
	check($r['status'] === 422 && strpos($r['body'], 'does not search the web') !== false, 'a paired computer is told that this site does not search', $r['status'] . ' ' . substr($r['body'], 0, 200));
} else {
	harness_skip('this site has a Brave key, or no paired computers');
}
$r = $post('ai_host_search', array('X-Joinery-App-Secret: ' . strrev($made['password'])), array('query' => 'x'));
check(in_array($r['status'], array(401, 403), true), 'a wrong credential gets a 401 or 403, which the app takes as its removal', (string)$r['status']);

section('The assistant\'s own search');
$tool = new WebSearchTool();
$ctx = (new ReflectionClass('RecipeRunContext'))->newInstanceWithoutConstructor();
$brave($json(200, array('web' => array('results' => array(
	array('title' => ' One ', 'url' => 'https://a.example/1', 'description' => 'Some <strong>words</strong>'),
	array('title' => 'Two', 'url' => 'https://a.example/2', 'description' => str_repeat('é', 301)),
	array('title' => 'Three', 'url' => 'https://a.example/3'),
)))));
$said = $tool->execute(array('query' => 'x', 'count' => 2), $ctx);
check($said === "Search results for \"x\":\n\n1. One\n   URL: https://a.example/1\n   Some words\n\n2. Two\n   URL: https://a.example/2\n   " . str_repeat('é', 300) . '…', 'gives the model the list it always gave', is_string($said) ? $said : json_encode($said));
parse_str($asked[0]['request']->getUri()->getQuery(), $sent);
check($asked[0]['request']->getUri()->getPath() === '/res/v1/web/search' && $sent === array('q' => 'x', 'count' => '2'), 'from the ordinary search', json_encode($sent));
$brave($refusal(429, 'RATE_LIMITED'));
$said = $tool->execute(array('query' => 'x'), $ctx);
check(!empty($said['is_error']) && strpos($said['content'], 'web_search HTTP error: ') === 0 && strpos($said['content'], ' — {"error"') !== false, 'a refusal is an error with Brave\'s words', json_encode($said));
$brave(new Response(200, array(), '<html>'));
check(($tool->execute(array('query' => 'x'), $ctx)['content'] ?? '') === 'web_search returned non-JSON response.', 'so is an answer that is none');
harness_set_setting_mem('joinery_ai_brave_search_api_key', '');
check(($tool->execute(array('query' => 'x'), $ctx)['content'] ?? '') === 'web_search not configured: joinery_ai_brave_search_api_key is empty.', 'and so is a site without a key');

harness_finish();
