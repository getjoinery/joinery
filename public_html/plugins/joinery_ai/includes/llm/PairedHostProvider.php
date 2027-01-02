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
 * person sees treat a sleeping computer like a sleeping Ollama: a computer that
 * does not take the job is "not reachable" (a network error, failover may move
 * on), one that goes quiet mid-answer is a timeout.
 *
 * Waiting for the first word counts from when the computer was last heard
 * from, not from when the job started: while it waits for its model (a cold
 * load, a long prompt) its app asks every couple of seconds whether to go on,
 * and each ask marks it heard. The read fails before the first word only when
 * the computer has not been heard for joinery_ai_local_first_token_timeout_seconds
 * (it stopped, crashed or went offline), or when the first word has not come
 * within joinery_ai_local_timeout_seconds of the computer being handed it.
 *
 * Waiting to be taken has its own bound (AiHostWait): a request nobody takes is
 * "not reachable" unless a computer serving the model is there and busy; then it
 * waits, up to joinery_ai_local_timeout_seconds from when it was queued.
 *
 * Chat turns go ahead of background work on the computer: ChatTurn runs its
 * turn inside asInteractive().
 *
 * @version 1.3.1 - a request the model itself refused (400, 413) carries that status
 * @version 1.3.0 - the wait to be taken is AiHostWait's, shared with AiUse
 * @version 1.2.0 - a request waits for a busy computer instead of failing at 30 seconds; the first-word limit counts from the hand-over
 * @version 1.1.0 - the first-word wait counts from when the computer was last heard from
 * @version 1.0.0
 */
class PairedHostProvider extends OpenAiCompatibleProvider {

	/** Seconds between reads of the relayed answer. */
	const READ_INTERVAL_SECONDS = 0.25;

	/** Seconds between reads of the computer's last-heard time while waiting for the first word. */
	const HEARD_CHECK_SECONDS = 1.0;

	/** How long a waiting request may sit before no computer counts as "not reachable". */
	const CLAIM_WAIT_SECONDS = AiHostWait::CLAIM_WAIT_SECONDS;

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
		$wait = new AiHostWait($model, $this->inactivity_seconds, static::CLAIM_WAIT_SECONDS);
		$assembler = new SseChatAssembler($onTextDelta);
		$offset = 0;
		$queued = microtime(true);
		$last_progress = $queued;
		$last_abort_check = 0.0;
		$last_heard_check = 0.0;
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
						$why = (string)($r['error'] ?? 'it did not say why');
						// What the model refused about the request itself it would
						// refuse again; anything else is the computer's trouble.
						$refused = preg_match('/^the model refused the request \((400|413)\)/', $why, $m) === 1;
						throw new LlmProviderException('Your own computer could not answer: ' . $why
							. ($refused ? '' : ' (server error)'), $refused ? (int)$m[1] : 502);
					case AiHostJob::STATUS_WAITING:
						$over = $wait->over();
						if ($over === AiHostWait::NOBODY) {
							throw new LlmProviderException($this->unreachableMessage(), 0);
						}
						if ($over === AiHostWait::BUSY) {
							throw new LlmProviderException('Your own computer was busy with other work for '
								. (int)$wait->seconds() . ' seconds and did not get to this request (connection timeout).', 0);
						}
						break;
					default: // running
						if (!$assembler->started()) {
							// Before the first word: a computer still asking whether
							// to go on is working (loading the model, reading a long
							// prompt). Fail only when it has gone quiet for the
							// first-word limit, or when the whole wait passes the
							// per-call ceiling.
							if ($r['host_id'] !== null && $first_token > 0 && $now - $last_heard_check >= self::HEARD_CHECK_SECONDS) {
								$last_heard_check = $now;
								$age = AiHost::lastPollAge((int)$r['host_id']);
								if ($age === null || $age > $first_token) {
									throw new LlmProviderException('Your own computer is not reachable: it took the request, then was not heard from for '
										. ($age === null ? 'a while' : (int)$age . ' seconds') . ' before its first word (first-token timeout).', 0);
								}
							}
							// Counted from when the computer was handed it, not from
							// when it was queued: the wait to be taken has its own bound.
							if (($r['claimed_seconds'] ?? ($now - $queued)) > $this->inactivity_seconds) {
								throw new LlmProviderException($this->firstTokenTimeoutMessage(), 0);
							}
						} elseif ($now - $last_progress > $this->inactivity_seconds) {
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

	public static function ago(int $seconds): string {
		if ($seconds < 120) return $seconds . ' seconds ago';
		if ($seconds < 7200) return (int)round($seconds / 60) . ' minutes ago';
		if ($seconds < 172800) return (int)round($seconds / 3600) . ' hours ago';
		return (int)round($seconds / 86400) . ' days ago';
	}
}
?>
