<?php
/** @joinery-test
 * name: markets_saved_bars
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [plugins/joinery_markets/includes/MarketSavedBars.php, plugins/joinery_markets/data/market_bar_days_class.php, plugins/joinery_markets/tasks/MarketsSaveBars.php, plugins/joinery_markets/logic/markets_bars_logic.php, plugins/joinery_markets/includes/MarketSessions.php]
 */
/**
 * PURPOSE: Pins how the chart reaches past the price source's 1-minute reach,
 * with a made-up source that serves 10 days and counts what it is asked.
 *
 *   - the days missing are worked out from the table, and filled a few days
 *     per request, within a request budget; a holiday is kept empty
 *   - a day once kept is never asked for again
 *   - the chart's bars come from kept days where they can, and from the
 *     source only from the first day that is not kept
 *   - past the reach, a gap nobody kept is stepped over, so the chart always
 *     moves back; extended hours off drops the kept pre- and after-hours bars
 *   - the task works member by member, asks nothing (not even a sign-in
 *     renewal) for a member with nothing missing, and skips one whose
 *     sign-in has lapsed
 *
 * Run: php tests/run.php test-db --filter=markets_saved_bars
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/joinery_markets/tasks/MarketsSaveBars.php'));

/** A source with a 10-day reach whose bars are made from their own time. */
class FakeMinuteSource implements MarketDataSource {
	public static $calls = array();
	public static $holiday = null;
	public static $fail = null;
	public static $starts_at = null;
	public static function key(): string { return 'schwab'; }
	public static function label(): string { return 'Fake'; }
	public static function minuteReachDays(): ?int { return 10; }
	public function bars(string $symbol, string $interval, int $from, int $to, bool $extended): array {
		self::$calls[] = array($symbol, $interval, $from, $to, $extended);
		if (self::$fail !== null) {
			throw new MarketSourceException(self::$fail, 'made up');
		}
		$out = array();
		$d = MarketSessions::dayStart($from);
		if (!MarketSessions::isTradingDay($d)) {
			$d = MarketSessions::nextTradingDay($d);
		}
		for (; $d <= $to; $d = MarketSessions::nextTradingDay($d)) {
			if ($d === self::$holiday || (self::$starts_at !== null && $d < self::$starts_at)) {
				continue;
			}
			$start = $d + ($extended ? MarketSessions::PRE_OPEN : MarketSessions::OPEN);
			$end = $d + ($extended ? MarketSessions::POST_CLOSE : MarketSessions::CLOSE);
			for ($t = $start; $t < $end; $t += 60) {
				if ($t >= $from && $t <= $to) {
					$p = 100 + ($t % 1000) / 100;
					$out[] = array($t, $p, $p + 0.1, $p - 0.1, $p, 10.0);
				}
			}
		}
		return $out;
	}
	public function quotes(array $symbols): array { return array(); }
}

$no_pause = function () {};
$suffix = strtolower(LibraryFunctions::random_string(6));
$ann = (int)make_user('mkb_ann_' . $suffix)->key;
$bob = (int)make_user('mkb_bob_' . $suffix)->key;
harness_set_setting_mem('joinery_markets_active', '1');
$source = new FakeMinuteSource();

// Wednesday 2026-12-02, 10:00 New York.
$now = gmmktime(15, 0, 0, 12, 2, 2026);
$today = MarketSessions::dayStart($now);

// =====================================================================
section('Filling the days the source still has');

$missing = MarketSavedBars::missingDays($ann, 'schwab', 10, 'SPY', $now);
$expect = array();
for ($d = MarketSessions::previousTradingDay($today); $d >= MarketSessions::dayStart($now - 10 * 86400); $d = MarketSessions::previousTradingDay($d)) {
	array_unshift($expect, $d);
}
check($missing === $expect && count($missing) === 7, 'Every finished weekday inside the reach is missing, today not among them', count($missing) . ' ' . json_encode(array_map('MarketBarDay::dateOf', $missing)));

FakeMinuteSource::$holiday = $missing[2];
$budget = 1;
$kept = MarketSavedBars::fill($ann, $source, 'SPY', $missing, $budget, $no_pause);
check(count(FakeMinuteSource::$calls) === 1 && $budget === 0, 'A budget of one request makes one request');
check(FakeMinuteSource::$calls[0][1] === '1m' && FakeMinuteSource::$calls[0][4] === true && FakeMinuteSource::$calls[0][2] === $missing[0] + MarketSessions::PRE_OPEN,
	'for 1-minute bars with every session, from the first missing day\'s 04:00', json_encode(FakeMinuteSource::$calls[0]));
check($kept === 7, 'Ten trading days fit in one request, so all seven are kept', (string)$kept);

$rows = MarketBarDay::barsFor($ann, 'schwab', 'SPY', '1m', $missing[0], $missing[6]);
check(count($rows) === 7 && count($rows[$missing[0]]) === 960 && $rows[$missing[2]] === array(), 'A kept day holds its 960 bars from 04:00 to 20:00, and the holiday is kept empty', json_encode(array_map('count', $rows)));
check(MarketBarDay::barsFor($bob, 'schwab', 'SPY', '1m', $missing[0], $missing[6]) === array(), 'Another member has none of them');

FakeMinuteSource::$calls = array();
check(MarketSavedBars::missingDays($ann, 'schwab', 10, 'SPY', $now) === array(), 'Afterwards nothing is missing, the holiday included');
$budget = 5;
check(MarketSavedBars::fill($ann, $source, 'SPY', array($missing[0]), $budget, $no_pause) === 0 && count(MarketBarDay::keptDays($ann, 'schwab', 'SPY', '1m', $missing[0], $missing[0])) === 1,
	'A day already kept is not kept twice');

// A source whose history ends sooner than it says: the days before its first
// bar are not kept as holidays, and are asked for again.
$eve = (int)make_user('mkb_eve_' . $suffix)->key;
FakeMinuteSource::$holiday = null;
FakeMinuteSource::$starts_at = $missing[2];
$budget = 5;
MarketSavedBars::fill($eve, $source, 'SPY', $missing, $budget, $no_pause);
FakeMinuteSource::$starts_at = null;
check(MarketSavedBars::missingDays($eve, 'schwab', 10, 'SPY', $now) === array($missing[0], $missing[1]),
	'Empty days before the source\'s first bar are left for the next run, not kept as holidays', json_encode(array_map('MarketBarDay::dateOf', MarketSavedBars::missingDays($eve, 'schwab', 10, 'SPY', $now))));

// A wider reach is filled in requests of about ten trading days.
FakeMinuteSource::$calls = array();
FakeMinuteSource::$holiday = null;
$wide = MarketSavedBars::missingDays($bob, 'schwab', 40, 'QQQ', $now);
$budget = 2;
$pauses = 0;
MarketSavedBars::fill($bob, $source, 'QQQ', $wide, $budget, function () use (&$pauses) { $pauses++; });
$left = MarketSavedBars::missingDays($bob, 'schwab', 40, 'QQQ', $now);
check(count($wide) === 28 && count(FakeMinuteSource::$calls) === 2 && $pauses === 2 && count($left) === 8 && $left[0] > $wide[0],
	'Forty days is several requests; a budget of two keeps the oldest twenty days and leaves the rest for the next run', count($wide) . ' ' . count($left));

// =====================================================================
section('The chart reads kept days');

// A month later, every one of Ann's kept days is out of the source's reach.
$later = $now + 30 * 86400;
FakeMinuteSource::$calls = array();
$day = $missing[3];
$got = MarketSavedBars::bars($ann, $source, 'SPY', $day, $day + 86399, false, 390, $later);
$times = array_column($got['bars'], 0);
check(count($got['bars']) === 390 && $times[0] === $day + MarketSessions::OPEN && end($times) === $day + MarketSessions::CLOSE - 60,
	'A kept day past the reach comes back, regular session only with extended hours off', count($got['bars']));
check(FakeMinuteSource::$calls === array(), 'and the source is not asked for days it no longer has');
check($got['older'] === true, 'Older kept days are said to exist');
$ext = MarketSavedBars::bars($ann, $source, 'SPY', $day, $day + 86399, true, 960, $later);
check(count($ext['bars']) === 960, 'With extended hours on, the kept day\'s every session comes back', (string)count($ext['bars']));

// The window holds only the holiday: the chart steps back to the kept day before it.
$holiday = $missing[2];
$gap = MarketSavedBars::bars($ann, $source, 'SPY', $holiday, $holiday + 86399, false, 390, $later);
$newest = array_slice($gap['bars'], -390);
$gap_days = array_values(array_unique(array_map('MarketSessions::dayStart', array_column($newest, 0))));
check($gap_days === array($missing[1]), 'A window holding nothing kept steps back to the newest kept day before it', json_encode(array_map('MarketBarDay::dateOf', $gap_days)));
$first = MarketSavedBars::bars($ann, $source, 'SPY', $missing[0], $missing[0] + 86399, false, 390, $later);
check($first['older'] === false, 'At the oldest kept day, no older ones are said to exist');

// Inside the reach: kept days come from the table, the rest from the source.
FakeMinuteSource::$calls = array();
$span = MarketSavedBars::bars($ann, $source, 'SPY', $missing[5], $now, false, 5000, $now);
check(count(FakeMinuteSource::$calls) === 1 && FakeMinuteSource::$calls[0][2] === $today, 'Inside the reach the source is asked only from the first day not kept (today)', json_encode(FakeMinuteSource::$calls));
$days_seen = array_values(array_unique(array_map('MarketSessions::dayStart', array_column($span['bars'], 0))));
check($days_seen === array($missing[5], $missing[6], $today) && count($span['bars']) === 390 * 2 + 31, 'and the answer runs on from the kept days into today, in order', count($span['bars']));

// The action itself, for a member on demo data, never reads kept days.
require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/markets_bars_logic.php'));
$session = SessionControl::get_instance();
$session->set_api_user($ann, null);
try {
	$demo = markets_bars_logic(array('symbol' => 'SPY', 'interval' => '1m', 'count' => 100));
} finally {
	$session->clear_api_user();
}
check(($demo->data['demo'] ?? null) === true && count($demo->data['bars'] ?? array()) === 100, 'A member on demo data gets demo bars, never kept ones', json_encode(array_intersect_key((array)$demo->data, array_flip(array('demo', 'source', 'more')))));

// =====================================================================
section('The task');

$cat = (int)make_user('mkb_cat_' . $suffix)->key;
$workspace = new MarketWorkspace(null);
$workspace->set('mkw_usr_user_id', $cat);
$workspace->set('mkw_layout', array('version' => 1, 'symbol' => 'aapl'));
$workspace->set('mkw_watchlist', array('SPY', 'AAPL', 'not a symbol!'));
$workspace->save();
harness_register_model('MarketWorkspace', (int)$workspace->key);
check(MarketsSaveBars::symbolsFor($cat) === array('AAPL', 'SPY'), 'A member\'s symbols are the open chart\'s and the watchlist\'s, each once, and only real symbols', json_encode(MarketsSaveBars::symbolsFor($cat)));

$connection = new MarketConnection(null);
$connection->set('mkc_usr_user_id', $cat);
$connection->set('mkc_source', 'schwab');
$connection->set('mkc_status', MarketConnection::STATUS_ACTIVE);
$connection->save();
harness_register_model('MarketConnection', (int)$connection->key);

$built = array();
$task = new MarketsSaveBars(function (int $user_id) use (&$built, $source) { $built[] = $user_id; return $source; }, $now);
FakeMinuteSource::$calls = array();
$result = $task->run(array('requests_per_run' => 10, 'seconds_between_requests' => 0));
$reach = SchwabMarketSource::minuteReachDays();
$expected = 2 * count(MarketSavedBars::missingDays(0, 'schwab', $reach, 'AAPL', $now));
check(($result['status'] ?? '') === 'success' && $built === array($cat) && strpos((string)$result['message'], $expected . ' day(s) kept for 1 member') === 0
	&& MarketSavedBars::missingDays($cat, 'schwab', $reach, 'AAPL', $now) === array() && MarketSavedBars::missingDays($cat, 'schwab', $reach, 'SPY', $now) === array(),
	'A run keeps every missing day of each of the member\'s symbols', json_encode($result));

$built = array();
FakeMinuteSource::$calls = array();
$again = $task->run(array('seconds_between_requests' => 0));
check($built === array() && FakeMinuteSource::$calls === array(), 'A second run finds nothing missing and does not even renew the sign-in', json_encode($again));

$dan = (int)make_user('mkb_dan_' . $suffix)->key;
$workspace = new MarketWorkspace(null);
$workspace->set('mkw_usr_user_id', $dan);
$workspace->set('mkw_watchlist', array('IWM'));
$workspace->save();
harness_register_model('MarketWorkspace', (int)$workspace->key);
$connection = new MarketConnection(null);
$connection->set('mkc_usr_user_id', $dan);
$connection->set('mkc_source', 'schwab');
$connection->set('mkc_status', MarketConnection::STATUS_ACTIVE);
$connection->save();
harness_register_model('MarketConnection', (int)$connection->key);
FakeMinuteSource::$fail = MarketSourceException::RECONNECT;
$lapsed = $task->run(array('seconds_between_requests' => 0));
FakeMinuteSource::$fail = null;
check(($lapsed['status'] ?? '') === 'success' && strpos((string)($lapsed['message'] ?? ''), 'member ' . $dan . ': reconnect') !== false
	&& MarketBarDay::keptDays($dan, 'schwab', 'IWM', '1m', $missing[0], $missing[6]) === array(),
	'A member whose sign-in has lapsed is skipped and said so; nothing is kept for them', json_encode($lapsed));

harness_set_setting_mem('joinery_markets_active', '0');
$off = $task->run(array());
harness_set_setting_mem('joinery_markets_active', '1');
check(($off['status'] ?? '') === 'skipped', 'With Markets turned off the task does nothing');

harness_finish();
