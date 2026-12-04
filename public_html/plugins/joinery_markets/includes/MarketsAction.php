<?php
/**
 * MarketsAction — the wrapper every Markets API action runs inside.
 *
 * An action finds out who is asking, does its work, and returns the array the
 * page needs. What can go wrong becomes one of three answers:
 *
 *   a refusal the member can read (MarketsRefusal, a model's validation)
 *       an error result with that message
 *   the member's sign-in to the price source has lapsed
 *       a normal result, { ok: false, reason: 'reconnect' }: nothing is wrong
 *       with the request, and the page stops asking until they sign in again
 *   the source is busy, down, or has no bars for the symbol
 *       an error result carrying the reason, so the page's poll loop backs off
 *
 * Anything else is a real fault and propagates to the API's own handling.
 *
 * @version 1.1.0
 */

class MarketsAction {

	/**
	 * @param callable $work function (int $user_id): array
	 */
	public static function run(callable $work): LogicResult {
		try {
			$user_id = Markets::requireMember();
			return LogicResult::render($work($user_id));
		} catch (MarketsRefusal $e) {
			return LogicResult::error($e->getMessage());
		} catch (MarketSourceException $e) {
			if ($e->reason() === MarketSourceException::RECONNECT) {
				// The brokerage turned the token away mid-request: remember it,
				// so the next request does not ask again.
				$row = isset($user_id) ? MarketConnections::usable($user_id) : null;
				if ($row !== null && $row->get('mkc_status') === MarketConnection::STATUS_ACTIVE) {
					MarketConnections::lapsed($row, $e->getMessage());
				}
				return LogicResult::render(array(
					'ok' => false, 'reason' => $e->reason(),
					'connection' => isset($user_id) ? MarketConnections::state($user_id) : null,
				));
			}
			return LogicResult::error(self::message($e->reason()), array('reason' => $e->reason()));
		} catch (SystemBaseException $e) {
			return LogicResult::error($e->getMessage());
		}
	}

	private static function message(string $reason): string {
		switch ($reason) {
			case MarketSourceException::SLOW_DOWN:
				return 'The price source asked us to slow down. Trying again shortly.';
			case MarketSourceException::NO_HISTORY:
				return 'The price source has no chart history for this symbol.';
			default:
				return 'The price source is not answering right now.';
		}
	}
}
