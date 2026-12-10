<?php
/** @joinery-test
 * name: markets_actions
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [plugins/joinery_markets/logic/*.php, plugins/joinery_markets/includes/*.php, plugins/joinery_markets/data/*.php, plugins/joinery_markets/includes/oauth_providers/*.php, includes/oauth/OAuth2ProviderRegistry.php]
 */
/**
 * PURPOSE: Pins what the Markets page's API actions do for the member who
 * calls them, and that one member can never reach another's chart.
 *
 * Every action runs here the way the API runs it: its logic function, under a
 * session for a given person.
 *
 *   - bars: the count asked for, older bars by paging back, a refusal for
 *     something that is not a symbol or an interval
 *   - quotes: one per symbol, and the state of the price source
 *   - the layout and watchlist save and come back when the page opens
 *   - a line can be drawn, moved, restyled and deleted by its owner, and by
 *     nobody else; what is stored is only what the page understands
 *   - every kind of drawing takes its own number of anchors; levels are kept
 *     clean and capped
 *   - nobody signed in gets nothing
 *   - the plugin's brokerage sign-in is offered by the site's OAuth registry
 *
 * Run: php tests/run.php test-db --filter=markets_actions
 *
 * @version 1.2
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

/** Run a Markets action as a person (0 = nobody) and return its LogicResult. */
function markets_call(string $action, int $user_id, array $input): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/' . $action . '_logic.php'));
	$session = SessionControl::get_instance();
	if ($user_id) {
		$session->set_api_user($user_id, null);
	}
	try {
		return call_user_func($action . '_logic', $input);
	} finally {
		if ($user_id) {
			$session->clear_api_user();
		}
	}
}

function markets_ok(LogicResult $result, string $label): array {
	check($result->error === null, $label, (string)$result->error);
	return is_array($result->data) ? $result->data : array();
}

function markets_refused(LogicResult $result, string $label, string $expect = ''): void {
	$message = (string)$result->error;
	check($result->error !== null && ($expect === '' || stripos($message, $expect) !== false), $label, $message === '' ? 'it was allowed' : $message);
}

$suffix = strtolower(LibraryFunctions::random_string(6));
$ann = (int)make_user('mk_ann_' . $suffix)->key;
$bob = (int)make_user('mk_bob_' . $suffix)->key;
harness_set_setting_mem('joinery_markets_active', '1');

// =====================================================================
section('Bars');

$bars = markets_ok(markets_call('markets_bars', $ann, array('symbol' => 'spy', 'interval' => '5m', 'count' => 200, 'extended' => true)), 'A member gets bars');
check(($bars['symbol'] ?? '') === 'SPY', 'The symbol comes back upper-cased', (string)($bars['symbol'] ?? ''));
check(count($bars['bars'] ?? array()) === 200 && ($bars['more'] ?? false) === true, 'Exactly the count asked for, and word that there is more', (string)count($bars['bars'] ?? array()));
check(($bars['demo'] ?? false) === true && ($bars['source'] ?? '') === 'sample', 'With nothing connected the bars are demo data, and say so');
$oldest = $bars['bars'][0][0] ?? 0;
$older = markets_ok(markets_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => '5m', 'to' => $oldest - 1, 'count' => 100, 'extended' => true)), 'Older bars can be asked for');
check(count($older['bars'] ?? array()) === 100 && end($older['bars'])[0] === $oldest - 300, 'They end at the bar just before the oldest one held', json_encode(array(count($older['bars'] ?? array()), end($older['bars'])[0] ?? null, $oldest)));
$recent = markets_ok(markets_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => '5m', 'from' => $bars['bars'][197][0], 'extended' => true)), 'The newest bars can be asked for again');
check(array_column($recent['bars'] ?? array(), 0) === array_column(array_slice($bars['bars'], 197), 0), 'From a time, the answer starts at that bar', json_encode(array_column($recent['bars'] ?? array(), 0)));
$default = markets_ok(markets_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => 'D')), 'Daily bars with no count');
check(count($default['bars'] ?? array()) === Markets::DEFAULT_BARS, 'No count means the default number of bars', (string)count($default['bars'] ?? array()));

markets_refused(markets_call('markets_bars', $ann, array('symbol' => 'SP Y;', 'interval' => '5m')), 'Something that is not a symbol is refused', 'not a symbol');
markets_refused(markets_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => '7m')), 'An interval the source does not have is refused');
markets_refused(markets_call('markets_bars', 0, array('symbol' => 'SPY', 'interval' => '5m')), 'Nobody signed in gets no bars', 'sign in');

// =====================================================================
section('Quotes');

$quotes = markets_ok(markets_call('markets_quotes', $ann, array('symbols' => array('spy', 'QQQ', 'SPY'))), 'A member gets quotes');
check(array_keys((array)($quotes['quotes'] ?? array())) === array('SPY', 'QQQ'), 'One quote per distinct symbol', json_encode(array_keys((array)($quotes['quotes'] ?? array()))));
check(($quotes['connection']['status'] ?? '') === 'none' && abs(($quotes['server_time'] ?? 0) - time()) < 5, 'The answer says no price source is connected, and what time the server has');
$none = markets_ok(markets_call('markets_quotes', $ann, array()), 'Asking about no symbols is allowed');
check(json_encode($none['quotes'] ?? null) === '{}', 'and answers with an empty set, not a list', json_encode($none['quotes'] ?? null));
$many = array();
for ($i = 0; $i < 52; $i++) { $many[] = 'SYM' . $i; }
markets_refused(markets_call('markets_quotes', $ann, array('symbols' => $many)), 'More symbols than a watchlist can hold is refused', 'too many');
markets_refused(markets_call('markets_quotes', 0, array('symbols' => array('SPY'))), 'Nobody signed in gets no quotes', 'sign in');

// =====================================================================
section('Layout and watchlist');

$page = markets_ok(markets_call('markets_page', $ann, array()), 'The page opens for a member');
check(array_key_exists('layout', $page['boot'] ?? array()) && $page['boot']['layout'] === null && $page['boot']['watchlist'] === null, 'A member who has saved nothing gets no layout, so the page uses its defaults');

$layout = array('version' => 1, 'symbol' => 'QQQ', 'interval' => '15m', 'extended' => false,
	'indicators' => array(array('id' => 'i1', 'type' => 'ma', 'params' => array('length' => 21))));
markets_ok(markets_call('markets_workspace_save', $ann, array('layout' => $layout)), 'A layout saves');
markets_ok(markets_call('markets_workspace_save', $ann, array('watchlist' => array('qqq', 'IWM', 'QQQ', 'BRK.B'))), 'A watchlist saves on its own');
$workspace = MarketWorkspace::forUser($ann);
if ($workspace) { harness_register_model('MarketWorkspace', (int)$workspace->key); }
$page = markets_ok(markets_call('markets_page', $ann, array()), 'The page opens again');
check(($page['boot']['layout'] ?? null) == $layout, 'The layout comes back as saved (the watchlist save did not disturb it)', json_encode($page['boot']['layout'] ?? null));
check(($page['boot']['watchlist'] ?? null) === array('QQQ', 'IWM', 'BRK.B'), 'The watchlist comes back in order, upper-cased, without repeats', json_encode($page['boot']['watchlist'] ?? null));
check(($page['boot']['user_id'] ?? 0) === $ann && ($page['boot']['demo'] ?? false) === true && ($page['boot']['settings']['poll_seconds'] ?? 0) >= 2, 'The page is told who it is for, that prices are demo, and how often to ask');
$rows = new MultiMarketWorkspace(array('mkw_usr_user_id' => $ann));
check($rows->count() === 1, 'Two saves made one row for the member', (string)$rows->count());

$other = markets_ok(markets_call('markets_page', $bob, array()), 'The page opens for a second member');
check(array_key_exists('layout', $other['boot'] ?? array()) && $other['boot']['layout'] === null, 'who sees none of the first member\'s layout');
markets_refused(markets_call('markets_workspace_save', $ann, array()), 'A save of nothing is refused', 'nothing to save');
markets_refused(markets_call('markets_workspace_save', $ann, array('watchlist' => array('OK', 'not a symbol'))), 'A watchlist holding something that is not a symbol is refused', 'not a symbol');
markets_refused(markets_call('markets_workspace_save', $ann, array('layout' => array('blob' => str_repeat('x', 70000)))), 'A layout too large to be one is refused', 'too large');
markets_refused(markets_call('markets_workspace_save', 0, array('layout' => $layout)), 'Nobody signed in saves nothing', 'sign in');
$signed_out = markets_call('markets_page', 0, array());
check(!is_array($signed_out->data) || empty($signed_out->data['boot']), 'Nobody signed in is sent to sign in, with no page data');

// =====================================================================
section('Lines');

$hline = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'qqq', 'kind' => 'hline',
	'points' => array(array('p' => 401.25, 't' => null)), 'style' => array('color' => '#e53935', 'width' => 2, 'bogus' => 'x', 'onclick' => 'alert(1)'))), 'A horizontal line saves');
$hid = (int)($hline['drawing']['id'] ?? 0);
if ($hid) { harness_register_model('MarketDrawing', $hid); }
check($hid > 0 && ($hline['drawing']['symbol'] ?? '') === 'QQQ' && ($hline['drawing']['points'] ?? null) == array(array('p' => 401.25)), 'It comes back with an id, its symbol and its one price', json_encode($hline['drawing'] ?? null));
check(($hline['drawing']['style'] ?? null) == array('color' => '#e53935', 'width' => 2), 'Only the style the page understands is kept', json_encode($hline['drawing']['style'] ?? null));

$t1 = gmmktime(15, 0, 0, 12, 1, 2026);
$ray = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'line',
	'points' => array(array('t' => $t1, 'p' => 400.0), array('t' => $t1 + 3600, 'p' => 402.5)), 'style' => array('extend_right' => true, 'dash' => 'dot', 'text' => str_repeat('a', 200)))), 'A ray saves');
$rid = (int)($ray['drawing']['id'] ?? 0);
if ($rid) { harness_register_model('MarketDrawing', $rid); }
check(($ray['drawing']['points'] ?? null) == array(array('t' => $t1, 'p' => 400.0), array('t' => $t1 + 3600, 'p' => 402.5)), 'It keeps both anchors, each a time and a price', json_encode($ray['drawing']['points'] ?? null));
check(($ray['drawing']['style']['extend_right'] ?? false) === true && ($ray['drawing']['style']['dash'] ?? '') === 'dot' && strlen($ray['drawing']['style']['text'] ?? '') === 80, 'and its extension, dash and a label cut to length', json_encode($ray['drawing']['style'] ?? null));

$moved = markets_ok(markets_call('markets_drawing_save', $ann, array('id' => $hid, 'kind' => 'line', 'symbol' => 'ZZZ', 'points' => array(array('p' => 399.5)), 'style' => array('color' => '#111827'))), 'A line can be moved and restyled');
check(($moved['drawing']['id'] ?? 0) === $hid && ($moved['drawing']['kind'] ?? '') === 'hline' && ($moved['drawing']['symbol'] ?? '') === 'QQQ' && ($moved['drawing']['points'][0]['p'] ?? 0) == 399.5,
	'The same line moves; its kind and symbol do not change with it', json_encode($moved['drawing'] ?? null));

$list = markets_ok(markets_call('markets_drawings', $ann, array('symbol' => 'QQQ')), 'A chart\'s lines can be listed');
$ids = array_map('intval', array_column($list['drawings'] ?? array(), 'id'));
sort($ids);
check($ids === array($hid, $rid), 'Both lines are on the chart they were drawn on', json_encode($ids));
$elsewhere = markets_ok(markets_call('markets_drawings', $ann, array('symbol' => 'SPY')), 'Another symbol\'s chart');
check(($elsewhere['drawings'] ?? null) === array(), 'holds none of them');
$page = markets_ok(markets_call('markets_page', $ann, array()), 'The page opens on the saved symbol');
check(($page['boot']['drawings_symbol'] ?? '') === 'QQQ' && count($page['boot']['drawings'] ?? array()) === 2, 'with that chart\'s lines already in hand', json_encode($page['boot']['drawings_symbol'] ?? null));

markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'line', 'points' => array(array('t' => $t1, 'p' => 1.0)))), 'A line with one anchor is refused', 'not complete');
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'line', 'points' => array(array('p' => 1.0), array('p' => 2.0)))), 'A line whose anchors have no time is refused', 'not complete');
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'spiralgalaxy', 'points' => array(array('p' => 1.0)))), 'A kind of drawing that does not exist is refused', 'unknown kind');

$three = array(array('t' => $t1, 'p' => 400.0), array('t' => $t1 + 600, 'p' => 404.0), array('t' => $t1 + 1200, 'p' => 398.0));
$fork = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'pitchfork', 'points' => $three, 'style' => array('fill' => 'false'))), 'A pitchfork saves with its three anchors');
$fid = (int)($fork['drawing']['id'] ?? 0);
if ($fid) { harness_register_model('MarketDrawing', $fid); }
check(count($fork['drawing']['points'] ?? array()) === 3 && ($fork['drawing']['style']['fill'] ?? null) === false, 'All three anchors and its switch come back', json_encode($fork['drawing'] ?? null));
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'channel', 'points' => array_slice($three, 0, 2))), 'A parallel channel with two anchors is refused', 'not complete');

$levels = array(array('v' => 0.618, 'on' => true, 'c' => '#089981'), array('v' => 'x', 'on' => true), array('v' => 1.5, 'on' => 'false', 'c' => 'red;'));
for ($k = 0; $k < 40; $k++) { $levels[] = array('v' => $k, 'on' => true, 'c' => '#000000'); }
$fib = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'fib', 'points' => array_slice($three, 0, 2), 'style' => array('levels' => $levels, 'reverse' => 1))), 'A Fib retracement saves');
$bid = (int)($fib['drawing']['id'] ?? 0);
if ($bid) { harness_register_model('MarketDrawing', $bid); }
$kept = $fib['drawing']['style']['levels'] ?? array();
check(count($kept) === Markets::MAX_LEVELS && ($kept[0] ?? null) == array('v' => 0.618, 'on' => true, 'c' => '#089981'), 'Its levels are kept, cut to the most one list may hold', json_encode(array_slice($kept, 0, 2)));
check(($kept[1] ?? null) == array('v' => 1.5, 'on' => false, 'c' => '#787b86') && ($fib['drawing']['style']['reverse'] ?? null) === true, 'A level that is not a number is dropped, a bad colour becomes grey, and switches read as yes or no', json_encode(array($kept[1] ?? null, $fib['drawing']['style']['reverse'] ?? null)));

// =====================================================================
$pos = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'long', 'points' => $three, 'style' => array('account' => '5000', 'risk' => 500, 'rows' => 2.6, 'va' => 'x'))), 'A long position saves with its three anchors');
$pid = (int)($pos['drawing']['id'] ?? 0);
if ($pid) { harness_register_model('MarketDrawing', $pid); }
check(($pos['drawing']['style'] ?? null) == array('account' => 5000.0, 'risk' => 100.0, 'rows' => 5), 'Number settings are held to their limits, whole numbers rounded, and one that is not a number dropped', json_encode($pos['drawing']['style'] ?? null));
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'long', 'points' => array_slice($three, 0, 1))), 'A long position saved with only its entry is refused', 'not complete');
$six = array_merge($three, $three);
$wave = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'elliottimpulse', 'points' => $six, 'style' => array('degree' => 'minor'))), 'An Elliott impulse wave saves with its six anchors');
$wid = (int)($wave['drawing']['id'] ?? 0);
if ($wid) { harness_register_model('MarketDrawing', $wid); }
check(($wave['drawing']['style']['degree'] ?? null) === 'minor', 'A wave keeps its degree', json_encode($wave['drawing']['style'] ?? null));
$odd = markets_ok(markets_call('markets_drawing_save', $ann, array('id' => $wid, 'symbol' => 'QQQ', 'kind' => 'elliottimpulse', 'points' => $six, 'style' => array('degree' => 'galactic'))), 'A wave given a degree that does not exist still saves');
check(!array_key_exists('degree', (array)($odd['drawing']['style'] ?? array())), 'A degree that does not exist is dropped', json_encode($odd['drawing']['style'] ?? null));

$stroke = array(array('t' => $t1, 'p' => 1.0, 'f' => 0.25), array('t' => $t1, 'p' => 2.0, 'f' => 0.9), array('t' => $t1 + 60, 'p' => 3.0, 'f' => 'x'));
$brush = markets_ok(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'brush', 'points' => $stroke, 'style' => array('width' => 99))), 'A brush stroke saves with its three points');
$sid = (int)($brush['drawing']['id'] ?? 0);
if ($sid) { harness_register_model('MarketDrawing', $sid); }
check(array_column($brush['drawing']['points'] ?? array(), 'f') === array(0.25, 0.5), 'Each point keeps where it sits in its bar, held within half a bar, and a nonsense one is dropped', json_encode($brush['drawing']['points'] ?? null));
check(($brush['drawing']['style']['width'] ?? null) === 40, 'A stroke is at most 40 pixels wide', json_encode($brush['drawing']['style'] ?? null));
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'path', 'points' => array_slice($stroke, 0, 1))), 'A path of one point is refused', 'not complete');
$long_stroke = array_fill(0, MarketDrawing::MAX_POINTS, array('t' => $t1, 'p' => 1.0, 'f' => 0.25));
$through_api = DescriptorValidator::coerce(markets_drawing_save_logic_descriptor(), array('symbol' => 'QQQ', 'kind' => 'brush', 'points' => $long_stroke));
check(count($through_api['points']) === MarketDrawing::MAX_POINTS && ($through_api['points'][0]['f'] ?? null) === 0.25, 'The API takes a stroke of the most points a drawing holds, each keeping its place within its bar', json_encode(array_slice($through_api['points'], 0, 1)));
markets_refused(markets_call('markets_drawing_save', $ann, array('symbol' => 'QQQ', 'kind' => 'brush', 'points' => array_fill(0, MarketDrawing::MAX_POINTS + 1, $stroke[0]))), 'A stroke of more points than a drawing holds is refused', 'not complete');
$poly = markets_ok(markets_call('markets_drawing_save', $ann, array('id' => $sid, 'symbol' => 'QQQ', 'kind' => 'polyline', 'points' => $stroke, 'style' => array('closed' => 'true'))), 'A polyline saves');
check(($poly['drawing']['style']['closed'] ?? null) === true, 'and keeps that it is closed', json_encode($poly['drawing']['style'] ?? null));

section('One member cannot reach another\'s lines');

$theirs = markets_ok(markets_call('markets_drawings', $bob, array('symbol' => 'QQQ')), 'A second member lists the same symbol');
check(($theirs['drawings'] ?? null) === array(), 'and sees none of the first member\'s lines');
markets_refused(markets_call('markets_drawing_save', $bob, array('id' => $hid, 'points' => array(array('p' => 1.0)))), 'They cannot move one');
markets_refused(markets_call('markets_drawing_delete', $bob, array('id' => $hid)), 'They cannot delete one');
markets_refused(markets_call('markets_drawing_delete', 0, array('id' => $hid)), 'Nobody signed in deletes nothing', 'sign in');
$still = new MarketDrawing($hid, TRUE);
check((float)($still->payload()['points'][0]['p'] ?? 0) === 399.5, 'The line is where its owner left it', json_encode($still->payload()['points'] ?? null));
$model_refused = false;
SessionControl::get_instance()->set_api_user($bob, null);
try {
	$still->assert_can_write(SessionControl::get_instance());
} catch (Throwable $e) {
	$model_refused = true;
} finally {
	SessionControl::get_instance()->clear_api_user();
}
check($model_refused, 'The model itself refuses a write by someone who does not own the line');

markets_ok(markets_call('markets_drawing_delete', $ann, array('id' => $rid)), 'The owner deletes a line');
$after = markets_ok(markets_call('markets_drawings', $ann, array('symbol' => 'QQQ')), 'The list after');
check(array_map('intval', array_column($after['drawings'] ?? array(), 'id')) === array_values(array_filter(array($hid, $fid, $bid, $pid, $wid, $sid))), 'It is gone, and the other drawings are not', json_encode(array_column($after['drawings'] ?? array(), 'id')));
markets_refused(markets_call('markets_drawing_delete', $ann, array('id' => $rid)), 'Deleting it twice is refused');

// =====================================================================
section('The brokerage sign-in is offered by the site');

$provider = OAuth2ProviderRegistry::get('schwab');
check($provider === 'SchwabOAuthProvider', 'The OAuth registry finds the provider the plugin ships', json_encode($provider));
check($provider && is_subclass_of($provider, 'OAuth2TokenBasicAuth'), 'It is marked as sending its app credentials in the Authorization header');
check(Markets::connectionState($ann)['status'] === 'none', 'A member who has connected nothing has no connection');

harness_finish();
