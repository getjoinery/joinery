<?php
/** @joinery-test
 * name: joinery_ai_local_detect
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Looking for an AI server on this site's own server (AiLocalDetect):
 *
 *  - every usual port is asked once, at the loopback address, for /v1/models;
 *  - a port that answers with a model list is reported with its address, its
 *    usual name, its count and its first names; embedding models and repeats
 *    are left out;
 *  - a server with an empty list is reported with a count of zero;
 *  - no answer, an error status and an answer that is not a model list are
 *    not reported;
 *  - the action is owner only and takes no input.
 *
 * No network: a fake transport answers.
 *
 * Run: php tests/run.php safe --filter=joinery_ai_local_detect
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

section('What is asked');
$asked = array();
$prev = AiLocalDetect::useTransport(function (string $url) use (&$asked) {
	$asked[] = $url;
	return null;
});
$found = AiLocalDetect::scan();
check($found === array(), 'nothing answering finds nothing', json_encode($found));
check(count($asked) === count(AiLocalDetect::PORTS) && count(array_unique($asked)) === count($asked),
	'each usual port is asked once', json_encode($asked));
check(count(preg_grep('#^http://localhost:\d+/v1/models$#', $asked)) === count($asked),
	'only this server\'s own address is asked, for its model list', json_encode($asked));
check(in_array('http://localhost:11434/v1/models', $asked, true) && in_array('http://localhost:1234/v1/models', $asked, true),
	'Ollama\'s and LM Studio\'s ports are among them');

section('What is reported');
$many = array();
for ($i = 1; $i <= 12; $i++) { $many[] = array('id' => 'model-' . $i); }
$answers = array(
	'http://localhost:11434/v1/models' => array('status' => 200, 'body' => json_encode(array('data' => array(
		array('id' => 'qwen3:14b'), array('id' => 'nomic-embed-text'), array('id' => 'qwen3:14b'), array('id' => ' gemma3 '), 'junk')))),
	'http://localhost:1234/v1/models'  => array('status' => 200, 'body' => json_encode(array('data' => array()))),
	'http://localhost:8080/v1/models'  => array('status' => 200, 'body' => '<html>some other program</html>'),
	'http://localhost:8000/v1/models'  => array('status' => 401, 'body' => json_encode(array('data' => array(array('id' => 'x'))))),
	'http://localhost:1337/v1/models'  => array('status' => 200, 'body' => json_encode(array('models' => array(array('id' => 'x'))))),
	'http://localhost:5000/v1/models'  => array('status' => 200, 'body' => json_encode(array('data' => $many))),
);
AiLocalDetect::useTransport(function (string $url) use ($answers) { return $answers[$url] ?? null; });
$found = AiLocalDetect::scan();
$by_url = array_column($found, null, 'url');
check(array_keys($by_url) === array('http://localhost:11434/v1', 'http://localhost:1234/v1', 'http://localhost:5000/v1'),
	'only the ports that answered with a model list are reported, in port order', json_encode(array_keys($by_url)));
$ollama = $by_url['http://localhost:11434/v1'] ?? array();
check(($ollama['name'] ?? '') === 'Ollama' && ($ollama['models'] ?? null) === array('qwen3:14b', 'gemma3') && ($ollama['count'] ?? 0) === 2,
	'a found server carries its usual name and its chat models, without embedding models or repeats', json_encode($ollama));
check(($by_url['http://localhost:1234/v1']['count'] ?? -1) === 0 && ($by_url['http://localhost:1234/v1']['models'] ?? null) === array(),
	'a server with nothing on it yet is still reported');
$big = $by_url['http://localhost:5000/v1'] ?? array();
check(($big['count'] ?? 0) === 12 && count($big['models'] ?? array()) === AiLocalDetect::MAX_NAMES,
	'the count is the whole list; the names are the first few', json_encode($big));
AiLocalDetect::useTransport($prev);

section('The action');
require_once(PathHelper::getIncludePath('plugins/joinery_ai/logic/detect_local_logic.php'));
$d = detect_local_logic_descriptor();
check($d['mutates'] === false && $d['input'] === array() && (int)$d['auth']['min_user_permission'] === 10
	&& !empty($d['auth']['requires_browser_session']), 'owner only, from a signed-in browser, no input, saves nothing', json_encode($d));

harness_finish();
