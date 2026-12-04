<?php
/**
 * MarketSourceException — a price source could not answer, and why.
 *
 *   reconnect    the member's sign-in to the source has lapsed
 *   slow_down    the source's own rate limit was reached
 *   no_history   the source quotes this symbol but has no bars for it
 *   unavailable  anything else: the source is down, or answered nonsense
 *
 * @version 1.0.0
 */

class MarketSourceException extends Exception {

	const RECONNECT   = 'reconnect';
	const SLOW_DOWN   = 'slow_down';
	const NO_HISTORY  = 'no_history';
	const UNAVAILABLE = 'unavailable';

	/** @var string */
	private $reason;

	public function __construct(string $reason, string $message = '') {
		parent::__construct($message !== '' ? $message : $reason);
		$this->reason = $reason;
	}

	public function reason(): string {
		return $this->reason;
	}
}
