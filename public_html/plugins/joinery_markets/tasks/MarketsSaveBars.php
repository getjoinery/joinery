<?php
/**
 * MarketsSaveBars — Scheduled Task
 *
 * Keeps finished days of 1-minute bars for each member with a connected
 * brokerage account, for the symbols on their watchlist and the one their
 * chart was left on (MarketSavedBars). Not activated on install: it needs a
 * connected account, and it spends the brokerage's request allowance.
 *
 * What is missing is worked out from the table first; a member with nothing
 * missing costs no brokerage request, not even a token renewal. Requests are
 * paced and capped per run; whatever a run does not reach, the next one does.
 *
 *   reconnect    the member's sign-in has lapsed: skipped until they sign in again
 *   slow_down    the brokerage asked for fewer requests: the run stops there
 *   no_history   the brokerage has no bars for the symbol: that symbol is skipped
 *   unavailable  the brokerage failed: that member is skipped this run
 *
 * @version 1.0.0
 */

require_once(PathHelper::getIncludePath('includes/ScheduledTaskInterface.php'));

class MarketsSaveBars implements ScheduledTaskInterface {

	const DEFAULT_REQUESTS = 60;
	const DEFAULT_PAUSE_SECONDS = 2;

	/** @var callable|null fn(int $user_id): MarketDataSource, for tests */
	private $source_for;
	/** @var int|null a fixed clock, for tests */
	private $now;

	public function __construct(?callable $source_for = null, ?int $now = null) {
		$this->source_for = $source_for;
		$this->now = $now;
	}

	public function run(array $config) {
		if (!Globalvars::get_instance()->get_setting('joinery_markets_active', true, true)) {
			return array('status' => 'skipped', 'message' => 'Markets is turned off.');
		}
		$budget = (int)($config['requests_per_run'] ?? 0) ?: self::DEFAULT_REQUESTS;
		$pause_seconds = isset($config['seconds_between_requests']) && $config['seconds_between_requests'] !== ''
			? max(0, (float)$config['seconds_between_requests']) : self::DEFAULT_PAUSE_SECONDS;
		$first = true;
		$pause = function () use (&$first, $pause_seconds) {
			if (!$first && $pause_seconds > 0) {
				usleep((int)($pause_seconds * 1000000));
			}
			$first = false;
		};
		$now = $this->now ?? time();
		$class = Markets::CONNECTED_SOURCE;
		$reach = $class::minuteReachDays();
		if ($reach === null) {
			return array('status' => 'success', 'message' => 'The connected source has no reach to keep bars past.', 'run_chain' => false);
		}

		$members = 0;
		$days = 0;
		$notes = array();
		$stopped = false;
		$connections = new MultiMarketConnection(array('mkc_source' => MarketConnections::SOURCE, 'mkc_status' => MarketConnection::STATUS_ACTIVE));
		foreach ($connections as $connection) {
			if ($stopped || $budget <= 0) {
				break;
			}
			$user_id = (int)$connection->get('mkc_usr_user_id');
			$todo = array();
			foreach (self::symbolsFor($user_id) as $symbol) {
				$missing = MarketSavedBars::missingDays($user_id, $class::key(), $reach, $symbol, $now);
				if ($missing) {
					$todo[$symbol] = $missing;
				}
			}
			if (!$todo) {
				continue;
			}
			$members++;
			try {
				$source = $this->source_for ? call_user_func($this->source_for, $user_id) : Markets::sourceFor($user_id);
				foreach ($todo as $symbol => $missing) {
					if ($budget <= 0) {
						break;
					}
					try {
						$days += MarketSavedBars::fill($user_id, $source, $symbol, $missing, $budget, $pause);
					} catch (MarketSourceException $e) {
						if ($e->reason() !== MarketSourceException::NO_HISTORY) {
							throw $e;
						}
						$notes[] = 'no bars for ' . $symbol;
					}
				}
			} catch (MarketSourceException $e) {
				$notes[] = 'member ' . $user_id . ': ' . $e->reason();
				if ($e->reason() === MarketSourceException::SLOW_DOWN) {
					$stopped = true;
				}
			}
		}

		$message = $days . ' day(s) kept for ' . $members . ' member(s)';
		if ($budget <= 0) {
			$message .= '; request limit reached, the next run continues';
		}
		if ($notes) {
			$message .= '; ' . implode(', ', $notes);
		}
		return array('status' => 'success', 'message' => $message . '.', 'run_chain' => false);
	}

	/** The member's watchlist and the symbol their chart was left on, each once. */
	public static function symbolsFor(int $user_id): array {
		$workspace = MarketWorkspace::forUser($user_id);
		if ($workspace === null) {
			return array();
		}
		$symbols = array();
		$layout = $workspace->get_json_decoded('mkw_layout');
		$list = (array)($workspace->get_json_decoded('mkw_watchlist') ?? array());
		if (is_array($layout) && !empty($layout['symbol'])) {
			array_unshift($list, $layout['symbol']);
		}
		foreach ($list as $symbol) {
			try {
				$symbols[Markets::symbol($symbol)] = true;
			} catch (MarketsRefusal $e) {
				continue;
			}
		}
		return array_keys($symbols);
	}
}
