<?php
/**
 * A stand-in OpenAI-style model server, started by StandInAi::serve()
 * (stand_in_ai.php) as
 * `php -S 127.0.0.1:PORT stand_in_model.php`.
 *
 * The first call of a turn asks for a tool nobody offered (100 tokens in, 20
 * out), so the loop comes back with its result. What the second call gets is
 * the model's name: `breaks` answers 500, `works` answers in words (50 in, 5 out).
 * `garbles` answers words where a verdict is asked for (30 in, 7 out), and 500
 * when it is asked again. `calls_NAME` asks for the tool NAME. `judges` gives a mail summary as its verdict (40 in, 9 out).
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/v1/chat/completions') {
	http_response_code($path === '/v1/models' ? 200 : 404);
	header('Content-Type: application/json');
	echo json_encode(array('data' => array()));
	return true;
}

$body = json_decode((string)file_get_contents('php://input'), true) ?: array();
$roles = array_column($body['messages'] ?? array(), 'role');
$garbles = ($body['model'] ?? '') === 'garbles';
$second = in_array('tool', $roles, true);
if (($second && ($body['model'] ?? '') === 'breaks') || ($garbles && in_array('assistant', $roles, true))) {
	http_response_code(500);
	header('Content-Type: application/json');
	echo json_encode(array('error' => array('message' => 'stand-in failure')));
	return true;
}

header('Content-Type: text/event-stream');
$chunk = function (array $delta, ?string $finish = null, ?array $usage = null) {
	$c = array('choices' => array(array('index' => 0, 'delta' => $delta ?: new stdClass(), 'finish_reason' => $finish)));
	if ($usage !== null) $c['usage'] = $usage;
	echo 'data: ' . json_encode($c) . "\n\n";
};
if (($body['model'] ?? '') === 'judges') {
	$chunk(array('content' => json_encode(array('summary' => 'A summary from the stand-in.'))));
	$chunk(array(), 'stop', array('prompt_tokens' => 40, 'completion_tokens' => 9));
} elseif ($garbles) {
	$chunk(array('content' => 'No verdict from me.'));
	$chunk(array(), 'stop', array('prompt_tokens' => 30, 'completion_tokens' => 7));
} elseif ($second) {
	$chunk(array('content' => 'All done.'));
	$chunk(array(), 'stop', array('prompt_tokens' => 50, 'completion_tokens' => 5));
} else {
	$chunk(array('tool_calls' => array(array('index' => 0, 'id' => 'call_1', 'type' => 'function',
		'function' => array('name' => strncmp($body['model'] ?? '', 'calls_', 6) === 0 ? substr($body['model'], 6) : 'nobody_offered_this', 'arguments' => '{}')))));
	$chunk(array(), 'tool_calls', array('prompt_tokens' => 100, 'completion_tokens' => 20));
}
echo "data: [DONE]\n\n";
return true;
