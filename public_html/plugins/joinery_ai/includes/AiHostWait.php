<?php
/**
 * AiHostWait — how long a request may wait to be taken by a paired computer.
 *
 * With no computer there, a request nobody takes within CLAIM_WAIT_SECONDS is
 * given up. While a computer that serves the model is there and busy (with this
 * site's work or another's, AiHost::busyFor) it waits longer, up to a limit.
 *
 * Asked by everything that waits for a job to be taken (PairedHostProvider,
 * AiUse), once per look at the queue.
 *
 * @version 1.0.0
 */
class AiHostWait {

	/** How long a waiting request may sit before no computer counts as "not reachable". */
	const CLAIM_WAIT_SECONDS = 30;

	/** How often a request still waiting asks whether a computer is busy. */
	const BUSY_CHECK_SECONDS = 2.0;

	const NOBODY = 'nobody';
	const BUSY   = 'busy';

	private $model;
	private $limit;
	private $claim_wait;
	private $queued;
	private $last_check = 0.0;
	private $idle_readings = 0;

	/** @param float $limit seconds a request waits for a busy computer */
	public function __construct(string $model, float $limit, float $claim_wait = self::CLAIM_WAIT_SECONDS) {
		$this->model = $model;
		$this->limit = $limit;
		$this->claim_wait = $claim_wait;
		$this->queued = microtime(true);
	}

	/** Seconds since the request was queued. */
	public function seconds(): float {
		return microtime(true) - $this->queued;
	}

	/** Null to go on waiting; NOBODY when no computer is there to take it, BUSY when one was busy too long. */
	public function over(): ?string {
		$now = microtime(true);
		if ($now - $this->queued <= $this->claim_wait || $now - $this->last_check < self::BUSY_CHECK_SECONDS) {
			return null;
		}
		$this->last_check = $now;
		// Between two jobs a computer is busy with nothing for a moment, so one
		// such reading proves nothing: two in a row is nobody working and
		// nobody taking this.
		if (AiHost::busyFor($this->model)) {
			$this->idle_readings = 0;
		} elseif (++$this->idle_readings >= 2) {
			return self::NOBODY;
		}
		return $now - $this->queued > $this->limit ? self::BUSY : null;
	}
}
