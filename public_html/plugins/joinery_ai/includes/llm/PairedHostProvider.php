<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/llm/OpenAiCompatibleProvider.php'));

/**
 * PairedHostProvider — sends a model request to a computer paired with this
 * site (Joinery Local AI), which the site cannot call.
 *
 * The request is built exactly as for a local Ollama (the parent's
 * translation), written to the relay table (AiHostJob), and taken by the
 * computer on its next check-in. The computer streams Ollama's answer back in
 * whole lines; this reads what is new a few times a second and feeds it to the
 * same stream reader a direct call uses (SseChatAssembler), so text reaches the
 * person as it arrives and the final answer is assembled identically.
 *
 * Errors read the way the local endpoint's do, so failover and the messages a
 * person sees treat a sleeping Mac like a sleeping Ollama: a computer that
 * does not take the job is "not reachable" (a network error, failover may move
 * on), one that goes quiet mid-answer is a timeout.
 *
 * Chat turns go ahead of background work on the computer: ChatTurn runs its
 * turn inside asInteractive().
 *
 * @version 1.0.0
 */
class PairedHostProvider extends OpenAiCompatibleProvider {

	/** Seconds between reads of the relayed answer. */
	const READ_INTERVAL_SECONDS = 0.25;

	/** How long a waiting request may sit before no computer counts as "not reachable". */
	const CLAIM_WAIT_SECONDS = 30;

	/** @var bool set while a chat turn runs */
	private static $interactive = false;

	/** @var int between-token bound for the relayed answer */
	private $inactivity_seconds;

	public function __construct(string $model, int $timeout = 300) {
		parent::__construct('paired://computer', $model, '', $timeout);
		$this->inactivity_seconds = max(10, $timeout);
	}

	/** Run $fn with this process's requests marked as a person waiting. */
	public static function asInteractive(callable $fn) {
		$was = self::$interactive;
		self::$interactive = true;
		try {
			return $fn();
		} finally {
			self::$interactive = $was;
		}
	}

	public function id(): string {
		return 'paired';
	}

	/** Up when some ready computer asked for work within the last minute. */
	public function reachabilityProbe(): ?string {
		foreach (array_keys(AiHost::servedModels()) as $id) {
			if (AiHost::reachableFor((string)$id) !== null) {
				return null;
			}
		}
		return $this->unreachableMessage();
	}

	protected function providerLabel(): string {
		return 'Your own computer';
	}

	protected function unreachableMessage(): string {
		return 'Your own computer is not reachable: it has not checked in with this site in the last minute. '
			. 'It may be asleep, off, or offline. (connection error)';
	}

	public function createMessageStreamed(array $params, callable $onTextDelta,
			?callable $shouldAbort = null): array {
		$body  = $this->toOpenAiRequest($params);
		$model = (string)$body['model'];
		if (AiHost::reachableFor($model) === null) {
			$seen = AiHost::lastSeenFor($model);
			throw new LlmProviderException('Your own computer is not reachable'
				. ($seen ? ' (' . $seen->get('aih_name') . ' last checked in ' . self::ago((int)$seen->secondsSincePoll()) . ')' : '')
				. '. It may be asleep, off, or offline. (connection error)', 0);
		}

		$job = AiHostJob::enqueue($model, json_encode($body),
			self::$interactive ? AiHostJob::PRIORITY_INTERACTIVE : AiHostJob::PRIORITY_BACKGROUND);
		$assembler = new SseChatAssembler($onTextDelta);
		$offset = 0;
		$queued = microtime(true);
		$last_progress = $queued;
		$last_abort_check = 0.0;
		$aborted = false;
		$finished = false;
		$first_token = $this->firstTokenTimeoutSeconds();

		try {
			while (true) {
				$now = microtime(true);
				if ($shouldAbort !== null && $now - $last_abort_check >= self::ABORT_POLL_SECONDS) {
					$last_abort_check = $now;
					if ($shouldAbort()) { $aborted = true; break; }
				}

				$r = AiHostJob::readFrom($job, $offset);
				if ($r === null) {
					throw new LlmProviderException('Your own computer is not reachable: the relayed request was removed. (connection error)', 0);
				}
				if ($r['text'] !== '') {
					$assembler->feed($r['text']);
					$offset = $r['offset'];
					$last_progress = microtime(true);
				}

				switch ($r['status']) {
					case AiHostJob::STATUS_DONE:
						$finished = true;
						break 2;
					case AiHostJob::STATUS_CANCELLED:
						$finished = true;
						$aborted = true;
						break 2;
					case AiHostJob::STATUS_FAILED:
						$finished = true;
						throw new LlmProviderException('Your own computer could not answer: '
							. ($r['error'] ?? 'it did not say why') . ' (server error)', 502);
					case AiHostJob::STATUS_WAITING:
						if ($now - $queued > self::CLAIM_WAIT_SECONDS) {
							throw new LlmProviderException($this->unreachableMessage(), 0);
						}
						break;
					default: // running
						$quiet = microtime(true) - $last_progress;
						if (!$assembler->started() && $first_token > 0 && $quiet > $first_token) {
							throw new LlmProviderException($this->firstTokenTimeoutMessage(), 0);
						}
						if ($quiet > $this->inactivity_seconds) {
							throw new LlmProviderException('Your own computer stopped responding mid-answer (connection timeout).', 0);
						}
				}
				usleep((int)(self::READ_INTERVAL_SECONDS * 1000000));
			}
		} finally {
			// Whatever ends the read, the computer is told to stop (a cancel it
			// sees on its next append) and the row, and the answer in it, go.
			if (!$finished) {
				AiHostJob::cancel($job);
			}
			AiHostJob::release($job);
		}
		return $assembler->finish($aborted);
	}

	private static function ago(int $seconds): string {
		if ($seconds < 120) return $seconds . ' seconds ago';
		if ($seconds < 7200) return (int)round($seconds / 60) . ' minutes ago';
		if ($seconds < 172800) return (int)round($seconds / 3600) . ' hours ago';
		return (int)round($seconds / 86400) . ' days ago';
	}
}
?>
