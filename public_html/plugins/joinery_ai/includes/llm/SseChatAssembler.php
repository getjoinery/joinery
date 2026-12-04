<?php
/**
 * SseChatAssembler — turns an OpenAI-compatible streamed chat answer (the
 * `data:` lines of /v1/chat/completions with stream on) into the canonical
 * response every provider returns.
 *
 * It knows nothing about where the bytes come from. OpenAiCompatibleProvider
 * feeds it from the socket of a direct call; PairedHostProvider feeds it from
 * what a paired computer relayed (AiHostJob). One reader, so the two paths
 * cannot drift: same thinking filter, same tool-call assembly, same usage
 * accounting, same stop reason.
 *
 * feed() takes any slice of the stream, whole lines or not; text deltas reach
 * $onTextDelta as they complete. finish() flushes and returns the canonical
 * response.
 *
 * @version 1.0.0 - split out of OpenAiCompatibleProvider::consumeStream
 */
class SseChatAssembler {

	/** @var callable */
	private $onTextDelta;
	private $buffer = '';
	private $text = '';
	/** @var array index => ['id'=>,'name'=>,'args'=>''] */
	private $tool_calls = array();
	private $finish = 'stop';
	private $usage = array('prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0);
	/** <think> filter state */
	private $think = array('in' => false, 'carry' => '');
	/** True once any stream bytes arrived. */
	private $started = false;

	public function __construct(callable $onTextDelta) {
		$this->onTextDelta = $onTextDelta;
	}

	/** Has any byte of the stream arrived yet? */
	public function started(): bool {
		return $this->started;
	}

	/** Take the next slice of the stream. */
	public function feed(string $data): void {
		if ($data === '') {
			return;
		}
		$this->started = true;
		$this->buffer .= $data;
		while (($pos = strpos($this->buffer, "\n")) !== false) {
			$line = rtrim(substr($this->buffer, 0, $pos), "\r");
			$this->buffer = substr($this->buffer, $pos + 1);
			$this->line($line);
		}
	}

	private function line(string $line): void {
		if (strncmp($line, 'data:', 5) !== 0) return; // skip blanks / comments
		$payload = ltrim(substr($line, 5));
		if ($payload === '' || $payload === '[DONE]') return;

		$chunk = json_decode($payload, true);
		if (!is_array($chunk)) return;

		$choice = $chunk['choices'][0] ?? null;
		if (is_array($choice)) {
			$delta = $choice['delta'] ?? array();
			if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
				$clean = $this->thinkPush($delta['content']);
				if ($clean !== '') { $this->text .= $clean; ($this->onTextDelta)($clean); }
			}
			foreach (($delta['tool_calls'] ?? array()) as $tc) {
				$idx = (int)($tc['index'] ?? 0);
				if (!isset($this->tool_calls[$idx])) $this->tool_calls[$idx] = array('id' => '', 'name' => '', 'args' => '');
				if (isset($tc['id'])) $this->tool_calls[$idx]['id'] = (string)$tc['id'];
				$fn = $tc['function'] ?? array();
				if (isset($fn['name']))      $this->tool_calls[$idx]['name'] .= (string)$fn['name'];
				if (isset($fn['arguments'])) $this->tool_calls[$idx]['args'] .= (string)$fn['arguments'];
			}
			if (!empty($choice['finish_reason'])) $this->finish = (string)$choice['finish_reason'];
		}
		if (isset($chunk['usage']) && is_array($chunk['usage'])) {
			$this->usage['prompt_tokens']     = (int)($chunk['usage']['prompt_tokens'] ?? $this->usage['prompt_tokens']);
			$this->usage['completion_tokens'] = (int)($chunk['usage']['completion_tokens'] ?? $this->usage['completion_tokens']);
			// Standard OpenAI cached-prompt count (Fireworks sends it; Ollama
			// doesn't). prompt_tokens already includes these.
			$this->usage['cached_tokens'] = (int)($chunk['usage']['prompt_tokens_details']['cached_tokens'] ?? $this->usage['cached_tokens']);
		}
	}

	/** Flush and assemble the canonical response. */
	public function finish(bool $aborted): array {
		if ($this->buffer !== '') {
			$this->line(rtrim($this->buffer, "\r"));
			$this->buffer = '';
		}
		$tail = $this->thinkFlush();
		if ($tail !== '') { $this->text .= $tail; ($this->onTextDelta)($tail); }

		// Canonical content: a text block (if any) then tool_use blocks.
		$content = array();
		$text = trim($this->text);
		if ($text !== '') $content[] = array('type' => 'text', 'text' => $text);

		$calls = $this->tool_calls;
		ksort($calls);
		foreach ($calls as $tc) {
			$input = json_decode($tc['args'] === '' ? '{}' : $tc['args'], true);
			if (!is_array($input)) $input = array();
			$content[] = array('type' => 'tool_use', 'id' => $tc['id'], 'name' => $tc['name'], 'input' => $input);
		}

		return array(
			'stop_reason' => $aborted ? 'aborted' : self::mapStopReason($this->finish, $content),
			'content'     => $content,
			// Usage in the interface's one shape: cached tokens outside
			// input_tokens. An OpenAI-style host counts them inside prompt_tokens.
			'usage'       => array(
				'input_tokens'                => max(0, $this->usage['prompt_tokens'] - $this->usage['cached_tokens']),
				'output_tokens'               => $this->usage['completion_tokens'],
				'cache_creation_input_tokens' => 0,
				'cache_read_input_tokens'     => $this->usage['cached_tokens'],
			),
		);
	}

	/**
	 * Streaming <think> filter: returns only the answer text outside
	 * <think>…</think>, holding back any partial tag that straddles a chunk
	 * boundary.
	 */
	private function thinkPush(string $piece): string {
		$state = &$this->think;
		$state['carry'] .= $piece;
		$out = '';
		while (true) {
			if (!$state['in']) {
				$p = strpos($state['carry'], '<think>');
				if ($p !== false) {
					$out .= substr($state['carry'], 0, $p);
					$state['carry'] = substr($state['carry'], $p + 7);
					$state['in'] = true;
					continue;
				}
				$keep = self::partialTagSuffix($state['carry'], '<think>');
				$emit = strlen($state['carry']) - $keep;
				$out .= substr($state['carry'], 0, $emit);
				$state['carry'] = substr($state['carry'], $emit);
				break;
			}
			$p = strpos($state['carry'], '</think>');
			if ($p !== false) {
				$state['carry'] = substr($state['carry'], $p + 8);
				$state['in'] = false;
				continue;
			}
			$keep = self::partialTagSuffix($state['carry'], '</think>');
			$state['carry'] = substr($state['carry'], strlen($state['carry']) - $keep);
			break;
		}
		return $out;
	}

	/** Any leftover outside a think block is answer text. */
	private function thinkFlush(): string {
		$out = $this->think['in'] ? '' : $this->think['carry'];
		$this->think['carry'] = '';
		return $out;
	}

	/** Longest k (1..len-1) where the suffix of $s equals the prefix of $tag. */
	private static function partialTagSuffix(string $s, string $tag): int {
		$max = min(strlen($s), strlen($tag) - 1);
		for ($k = $max; $k > 0; $k--) {
			if (substr($s, -$k) === substr($tag, 0, $k)) return $k;
		}
		return 0;
	}

	/**
	 * The canonical stop reason. A model that emitted tool calls always reports
	 * tool_use, since some servers report "stop" alongside tool_calls; anything
	 * else (stop, length) is end_turn so the runner treats the partial text as
	 * the answer.
	 */
	private static function mapStopReason(string $finish, array $content): string {
		foreach ($content as $b) {
			if (($b['type'] ?? '') === 'tool_use') return 'tool_use';
		}
		if ($finish === 'tool_calls') return 'tool_use';
		return 'end_turn';
	}
}
?>
