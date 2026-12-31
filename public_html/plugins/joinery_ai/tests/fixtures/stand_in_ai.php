<?php
/**
 * An AI model of the test's own, so what a test finds never depends on which
 * AI this install has set up or whether it answers just now.
 *
 *   StandInAi::catalog(array('works'));   // the only models this process knows
 *   StandInAi::serve();                   // and a server that answers for them
 *
 * catalog() alone is enough to save a recipe: a save picks a model and calls
 * none. serve() starts stand_in_model.php, whose models are listed there; call
 * it first when something is to run. Both are undone when the test ends. They
 * reach this process only, not a page asked over HTTP.
 *
 * @version 1.0
 */
class StandInAi {

	/** Nothing listens here until serve() has run. */
	private static $url = 'http://127.0.0.1:1/v1';

	private static $changed = false;

	public static function serve(): void {
		$sock = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
		fclose($sock);
		$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/stand_in_model.php'),
			array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
		harness_defer(function () use ($server) { proc_terminate($server); proc_close($server); });
		for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port, $en, $es, 0.2)); $i++) usleep(100000);
		if ($up) fclose($up);
		self::$url = 'http://127.0.0.1:' . $port . '/v1';
	}

	/** Serve these models and no others, so there is no sibling to fall over to. An empty list is an install with no AI. */
	public static function catalog(array $ids, string $trust = 'cloud'): void {
		$dir = harness_scratch_dir('stand_in_ai');
		file_put_contents($dir . '/ai_endpoints.json', json_encode(array('endpoints' => array(array(
			'key' => 'standin', 'label' => 'Stand-in', 'dialect' => 'openai', 'base_url' => self::$url,
			'api_key_setting' => null, 'trust' => $trust, 'trust_note' => 'A stand-in.',
			'models' => array_map(function (string $id): array {
				return array('id' => $id, 'label' => 'Stand-in ' . $id, 'tier' => 'capable', 'thinking' => 'none', 'tools' => true,
					'context' => 32768, 'max_output' => 4096, 'cost' => array('input' => 10, 'output' => 50));
			}, $ids))))));
		file_put_contents($dir . '/ai_model_reference.json', '[]');
		$was = AiEndpointRegistry::useCatalogFiles($dir . '/ai_endpoints.json', $dir . '/ai_model_reference.json');
		if (!self::$changed) {
			self::$changed = true;
			harness_defer(function () use ($was) {
				AiEndpointRegistry::useCatalogFiles($was[0] ?? null, $was[1] ?? null);
			});
		}
	}
}
