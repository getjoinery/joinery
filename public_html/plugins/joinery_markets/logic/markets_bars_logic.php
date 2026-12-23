<?php
/**
 * API action: joinery_markets/markets_bars — price bars for one symbol.
 *
 * POST /api/v1/action/joinery_markets/markets_bars
 *
 * Params:
 *   symbol    what to chart
 *   interval  1m 5m 15m 30m D W (the page rolls 1h and 4h up from 30m itself)
 *   to        newest bar wanted, epoch seconds; absent means now
 *   count     how many bars ending there (default 1500, at most 5000)
 *   from      instead of count: every bar from this time on. Used to refresh
 *             the newest few bars when one closes.
 *   extended  include pre-market and after-hours bars
 *
 * Answers { bars: [[t, o, h, l, c, v], ...], source, demo, more }. `more` says
 * whether older bars may exist beyond the ones returned: with `count`, it is
 * true until an answer comes back empty. Fewer bars than asked for do not mean
 * the end, since a quiet symbol has no bar for a stretch without a trade.
 *
 * @version 1.1.1 - `more` is true whenever older bars may exist, not only when the count was met
 * @version 1.1.0 - 1-minute bars read kept days (MarketSavedBars)
 * @version 1.0.0
 */

function markets_bars_logic(array $input): LogicResult {
	return MarketsAction::run(function (int $user_id) use ($input) {
		$symbol   = Markets::symbol($input['symbol'] ?? '');
		$interval = Markets::interval($input['interval'] ?? '');
		$extended = !empty($input['extended']);
		$now      = time();
		$to       = !empty($input['to']) ? min((int)$input['to'], $now) : $now;
		$count    = max(1, min(Markets::MAX_BARS, (int)($input['count'] ?? 0) ?: Markets::DEFAULT_BARS));

		$source = Markets::sourceFor($user_id);
		if (!empty($input['from'])) {
			$bars = $source->bars($symbol, $interval, (int)$input['from'], $to, $extended);
			$more = false;
			if (count($bars) > Markets::MAX_BARS) {
				$bars = array_slice($bars, -Markets::MAX_BARS);
			}
		} elseif ($interval === MarketSavedBars::INTERVAL && $source::minuteReachDays() !== null) {
			// 1-minute bars reach back past the source through the days kept
			// for this member (MarketsSaveBars).
			$saved = MarketSavedBars::bars($user_id, $source, $symbol, Markets::reachFor($interval, $count, $to, $extended), $to, $extended, $count, $now);
			$bars = $saved['bars'];
			$more = $bars || $saved['older'];
			if (count($bars) > $count) {
				$bars = array_slice($bars, -$count);
			}
		} else {
			try {
				$bars = $source->bars($symbol, $interval, Markets::reachFor($interval, $count, $to, $extended), $to, $extended);
			} catch (MarketSourceException $e) {
				// Asked for bars older than the first there is: the end, not a fault.
				if ($e->reason() !== MarketSourceException::NO_HISTORY || empty($input['to'])) {
					throw $e;
				}
				$bars = array();
			}
			$more = (bool)$bars;
			if (count($bars) > $count) {
				$bars = array_slice($bars, -$count);
			}
		}

		return array(
			'ok'       => true,
			'symbol'   => $symbol,
			'interval' => $interval,
			'bars'     => $bars,
			'more'     => $more,
			'source'   => $source::key(),
			'demo'     => Markets::isDemo($source),
		);
	});
}

function markets_bars_logic_descriptor(): array {
	return array(
		'description'      => 'Price bars for one symbol at one interval, from the calling member\'s price source.',
		'requires_session' => true,
		'requires_setting' => 'joinery_markets_active',
		'mutates'          => false,
		'input'            => array(
			'symbol'   => array('type' => 'string', 'required' => true, 'max_length' => 32, 'label' => 'Symbol'),
			'interval' => array('type' => 'string', 'required' => true, 'enum' => array('1m', '5m', '15m', '30m', 'D', 'W'), 'label' => 'Interval'),
			'to'       => array('type' => 'int', 'required' => false, 'label' => 'Newest bar time'),
			'count'    => array('type' => 'int', 'required' => false, 'min' => 1, 'max' => 5000, 'label' => 'Bars'),
			'from'     => array('type' => 'int', 'required' => false, 'label' => 'Oldest bar time'),
			'extended' => array('type' => 'bool', 'required' => false, 'default' => false, 'label' => 'Extended hours'),
		),
		'auth'             => array('min_user_permission' => 0, 'capability' => 'read'),
	);
}
