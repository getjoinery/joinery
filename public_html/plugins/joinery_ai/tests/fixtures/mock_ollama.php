<?php
/**
 * A stand-in Ollama for the Joinery Local AI app's end-to-end test
 * (paired_host_app_test.php), served by `php -S 127.0.0.1:PORT mock_ollama.php`.
 *
 * Every model is present. A chat answers "Hello from the stand-in" in three
 * streamed pieces; a prompt containing SLOW streams a word every 0.3 s for a
 * minute, so a stop can reach it. A prompt containing FAIL answers 500.
 * Each chat's prompt is appended to MOCK_OLLAMA_LOG when that is set.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string)file_get_contents('php://input'), true) ?: array();

function out_json($v, int $code = 200): void {
	http_response_code($code);
	header('Content-Type: application/json');
	echo json_encode($v);
}

switch ($path) {
	case '/api/version':
		out_json(array('version' => '0.0.0-stand-in'));
		return true;
	case '/api/show':
		out_json(array(
			'capabilities' => array('completion', 'tools', 'thinking'),
			'model_info'   => array('stand.context_length' => 32768),
		));
		return true;
	case '/api/tags':
		// One model someone put there by hand, beside whatever the app prepared.
		out_json(array('models' => array(array('name' => 'handmade:latest'))));
		return true;
	case '/api/ps':
		out_json(array('models' => array(array('name' => (string)($body['model'] ?? ''), 'context_length' => 8192))));
		return true;
	case '/v1/chat/completions':
		$last = end($body['messages']);
		$prompt = is_array($last) ? (is_string($last['content'] ?? null) ? $last['content'] : json_encode($last['content'])) : '';
		if (getenv('MOCK_OLLAMA_LOG')) {
			file_put_contents(getenv('MOCK_OLLAMA_LOG'), $prompt . "\n", FILE_APPEND);
		}
		if (strpos($prompt, 'FAIL') !== false) {
			out_json(array('error' => array('message' => 'stand-in failure')), 500);
			return true;
		}
		header('Content-Type: text/event-stream');
		while (ob_get_level()) ob_end_flush();
		$chunk = function ($content, $finish = null) {
			$c = array('choices' => array(array('index' => 0, 'delta' => $content === null ? new stdClass() : array('content' => $content), 'finish_reason' => $finish)));
			if ($finish) $c['usage'] = array('prompt_tokens' => 7, 'completion_tokens' => 3);
			echo 'data: ' . json_encode($c) . "\n\n";
			flush();
		};
		if (strpos($prompt, 'SLOW') !== false) {
			// Keep running when the client goes, so the going can be recorded.
			ignore_user_abort(true);
			for ($i = 0; $i < 200 && !connection_aborted(); $i++) {
				$chunk('word ');
				usleep(300000);
			}
			if (getenv('MOCK_OLLAMA_LOG')) {
				file_put_contents(getenv('MOCK_OLLAMA_LOG'), (connection_aborted() ? 'ABORTED' : 'RAN-OUT') . "\n", FILE_APPEND);
			}
			return true;
		}
		$chunk('Hello ');
		usleep(200000);
		$chunk('from the ');
		usleep(200000);
		$chunk('stand-in');
		$chunk(null, 'stop');
		echo "data: [DONE]\n\n";
		return true;
	default:
		out_json(array('error' => 'not in the stand-in: ' . $path), 404);
		return true;
}
