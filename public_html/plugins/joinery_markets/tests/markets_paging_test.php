<?php
/** @joinery-test
 * name: markets_paging
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * PURPOSE: Paging back through a chart reaches the symbol's first bar.
 *
 * A quiet symbol has no bar for a stretch without a trade, so the window
 * searched for 3,000 bars holds far fewer. That is not the end of its history:
 * `more` stays true until an answer comes back empty, and a page that asks
 * again from its oldest bar, as the chart does, gets every one.
 *
 * The price source is a stand-in loaded under the brokerage driver's name, so
 * the action picks it for a member with a connection; nothing leaves this
 * machine. Runs on the test database.
 *
 * Run:  php tests/run.php test-db --filter=markets_paging
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

/** One bar every other hour of the regular session, from a first day on. */
class SchwabMarketSource implements MarketDataSource {
	public static $first = 0;
	public static $calls = 0;
	/** What a window wholly before the first bar gets: an empty answer, or a refusal. */
	public static $refuses_before_first = false;
	public function __construct(string $access_token) {}
	public static function key(): string { return 'schwab'; }
	public static function label(): string { return 'Stand-in'; }
	public static function minuteReachDays(): ?int { return 36; }
	public function quotes(array $symbols): array { return array(); }
	public function bars(string $symbol, string $interval, int $from, int $to, bool $extended): array {
		self::$calls++;
		if ($to < self::$first && self::$refuses_before_first) {
			throw new MarketSourceException(MarketSourceException::NO_HISTORY, 'made up');
		}
		$out = array();
		$start = MarketSessions::dayStart(max($from, self::$first));
		for ($d = MarketSessions::isTradingDay($start) ? $start : MarketSessions::nextTradingDay($start); $d <= $to; $d = MarketSessions::nextTradingDay($d)) {
			for ($t = $d + MarketSessions::OPEN; $t < $d + MarketSessions::CLOSE; $t += 7200) {
				if ($t >= $from && $t <= $to) $out[] = array($t, 10.0, 10.1, 9.9, 10.0, 5.0);
			}
		}
		return $out;
	}
}

require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/markets_bars_logic.php'));
harness_set_setting_mem('joinery_markets_active', '1');
$ann = (int)make_user('mk_paging')->key;
(new MarketConnectionConsumer())->onTokenGranted(new OAuth2Token('stand-in', 'stand-in', gmdate('Y-m-d H:i:s', time() + 3600), ''), array('user_id' => $ann));
harness_register_model('MarketConnection', (int)MarketConnection::forUser($ann, 'schwab')->key);

/** Open the chart and page back as markets-app.js does: [bars gathered, answers, last answer]. */
function mpt_page_back(int $user_id, string $interval, int $count): array {
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	try {
		$raw = array();
		for ($asked = 1; $asked <= 40; $asked++) {
			$input = array('symbol' => 'QUIET', 'interval' => $interval, 'count' => $count);
			if ($raw) $input['to'] = $raw[0][0] - 1;
			$result = markets_bars_logic($input);
			$data = is_array($result->data) ? $result->data : array();
			if ($result->error !== null) return array($raw, $asked, 'error: ' . $result->error);
			$raw = array_merge($data['bars'], $raw);
			if (!$data['more'] || !$data['bars']) return array($raw, $asked, $data);
		}
		return array($raw, $asked, 'never ended');
	} finally {
		$session->clear_api_user();
	}
}

$first_day = MarketSessions::nextTradingDay(MarketSessions::dayStart(time() - 400 * 86400));
SchwabMarketSource::$first = $first_day;
$all = (new SchwabMarketSource(''))->bars('QUIET', '30m', $first_day, time(), false);

foreach (array(false => 'a source that answers with nothing before the first bar', true => 'a source that refuses to look there') as $refuses => $label) {
	section('Paging back on ' . $label);
	SchwabMarketSource::$refuses_before_first = (bool)$refuses;
	list($raw, $asked, $last) = mpt_page_back($ann, '30m', 500);
	check(count($raw) === count($all) && ($raw[0][0] ?? 0) === $first_day + MarketSessions::OPEN, 'every bar arrives, back to the first',
		count($raw) . ' of ' . count($all) . ' in ' . $asked . ' requests; ' . (is_string($last) ? $last : ''));
	check(is_array($last) && $last['bars'] === array() && $last['more'] === false, 'and the empty answer after it says there are no more',
		is_string($last) ? $last : json_encode(array(count($last['bars']), $last['more'])));
}

section('A symbol with no history at all');
SchwabMarketSource::$first = time() + 86400;
SchwabMarketSource::$refuses_before_first = true;
list($raw, , $last) = mpt_page_back($ann, '30m', 500);
check($raw === array() && $last === 'error: The price source has no chart history for this symbol.', 'is still told so when the chart opens', json_encode($last));

section('1-minute bars inside the source\'s reach');
SchwabMarketSource::$first = $first_day;
SchwabMarketSource::$refuses_before_first = false;
list($raw, $asked, $last) = mpt_page_back($ann, '1m', 1500);
check(($raw[0][0] ?? PHP_INT_MAX) < time() - 30 * 86400, 'page back past thirty days, though the count is never met',
	count($raw) . ' bars in ' . $asked . ' requests, back to ' . gmdate('Y-m-d', $raw[0][0] ?? 0));

harness_finish();
