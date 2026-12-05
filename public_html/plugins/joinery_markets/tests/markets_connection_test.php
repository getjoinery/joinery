<?php
/** @joinery-test
 * name: markets_connection
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [plugins/joinery_markets/includes/*.php, plugins/joinery_markets/includes/oauth_consumers/*.php, plugins/joinery_markets/includes/oauth_providers/*.php, plugins/joinery_markets/data/market_connections_class.php, plugins/joinery_markets/logic/*.php, includes/oauth/OAuth2Client.php]
 */
/**
 * PURPOSE: Pins the life of a member's brokerage sign-in, without a brokerage:
 * the token endpoint is answered from a list.
 *
 *   - the site's OAuth callback finds the plugin's receiver, and a granted
 *     token lands sealed on that member's row and nobody else's
 *   - a token that is still good is used as it is; one that has run out is
 *     renewed once, stored, and the app's credentials go in the header
 *   - a renewal the brokerage refuses ends the sign-in (the member signs in
 *     again); one that merely fails leaves it alone
 *   - the page is told the truth about each state, and opening the page never
 *     renews or saves anything
 *   - disconnecting forgets the tokens and goes back to demo data
 *
 * Run: php tests/run.php test-db --filter=markets_connection
 *
 * @version 1.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('includes/oauth/OAuth2Client.php'));
require_once(PathHelper::getIncludePath('includes/oauth/OAuth2ConsumerRegistry.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** An OAuth client whose token requests are answered from a list, and the list of what it asked. */
function mk_oauth(array $responses, array &$asked): OAuth2Client {
	$stack = HandlerStack::create(new MockHandler($responses));
	$stack->push(Middleware::history($asked));
	return new OAuth2Client(new Client(array('handler' => $stack)));
}

function mk_call(string $action, int $user_id, array $input): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/' . $action . '_logic.php'));
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	try {
		return call_user_func($action . '_logic', $input);
	} finally {
		$session->clear_api_user();
	}
}

function mk_reason(callable $fn): string {
	try {
		$fn();
	} catch (MarketSourceException $e) {
		return $e->reason();
	}
	return 'no failure';
}

$suffix = strtolower(LibraryFunctions::random_string(6));
$ann = (int)make_user('mkc_ann_' . $suffix)->key;
$bob = (int)make_user('mkc_bob_' . $suffix)->key;
harness_set_setting_mem('joinery_markets_active', '1');

$in = function (int $seconds): string { return gmdate('Y-m-d H:i:s', time() + $seconds); };

// =====================================================================
section('Before the site has a brokerage app');

// A blank held in memory falls through to the stored row, and the test database
// copies the site's settings, so a site with an app registered would answer
// for it. The stored rows are blanked here, on the test database only, and put
// back when the test ends.
foreach (array(SchwabOAuthProvider::SETTING_CLIENT_ID, SchwabOAuthProvider::SETTING_CLIENT_SECRET) as $name) {
	$kept = get_setting_raw($name);
	if ($kept !== null) {
		set_setting_raw($name, '');
		harness_defer(function () use ($name, $kept) { set_setting_raw($name, $kept); });
	}
	harness_set_setting_mem($name, '');
}
$state = MarketConnections::state($ann);
check($state['status'] === 'none' && $state['available'] === false, 'A member has no connection and is told connecting is not possible yet', json_encode($state));
check(Markets::sourceFor($ann) instanceof SampleMarketSource, 'Their prices are demo data');

harness_set_setting_mem(SchwabOAuthProvider::SETTING_CLIENT_ID, 'app-key-1');
harness_set_setting_mem(SchwabOAuthProvider::SETTING_CLIENT_SECRET, (new SecretBox())->seal(SchwabOAuthProvider::SETTING_CLIENT_SECRET, 'app-secret-1'));
check(SchwabOAuthProvider::isConfigured() && MarketConnections::state($ann)['available'] === true, 'Once an admin has entered the app key and secret, connecting is offered');

// =====================================================================
section('A granted sign-in');

$consumer_class = OAuth2ConsumerRegistry::get(MarketConnections::PURPOSE);
check($consumer_class instanceof MarketConnectionConsumer, 'The site\'s OAuth callback finds the plugin\'s receiver');
$consumer = new MarketConnectionConsumer();
$back = $consumer->onTokenGranted(new OAuth2Token('access-1', 'refresh-1', $in(1800), ''), array('user_id' => $ann));
$row = MarketConnection::forUser($ann, 'schwab');
if ($row) { harness_register_model('MarketConnection', (int)$row->key); }
check($back === '/profile/joinery_markets?connected=1', 'The member is sent back to the chart', $back);
check($row !== null && $row->get('mkc_status') === 'active' && (string)$row->get('mkc_connected_time') !== '', 'Their row is active and stamped with when they connected');
$stored = $row ? (string)$row->get('mkc_access_token') . '|' . (string)$row->get('mkc_refresh_token') : '';
check($stored !== '|' && strpos($stored, 'access-1') === false && strpos($stored, 'refresh-1') === false, 'Neither token is stored in the clear');
check($row && $row->getToken()->getAccessToken() === 'access-1' && $row->getToken()->getRefreshToken() === 'refresh-1', 'Both open again for the plugin');
check(MarketConnection::forUser($bob, 'schwab') === null && MarketConnections::state($bob)['status'] === 'none', 'Nobody else gained a connection');
check($consumer->onTokenGranted(new OAuth2Token('x', 'y', $in(1800), ''), array()) === '/profile/joinery_markets' && MarketConnection::forUser(0, 'schwab') === null, 'A grant that names no member stores nothing');

$state = MarketConnections::state($ann);
check($state['status'] === 'active' && $state['label'] === 'Charles Schwab' && $state['days_left'] === 7, 'The page is told: connected, and seven days until the sign-in ends', json_encode($state));
check(Markets::sourceFor($ann) instanceof SchwabMarketSource && Markets::sourceFor($bob) instanceof SampleMarketSource, 'Their prices come from the brokerage; another member\'s stay demo');

$row->set('mkc_connected_time', gmdate('Y-m-d H:i:s', time() - 6 * 86400 - 3600));
$row->save();
check(MarketConnections::state($ann)['days_left'] === 1, 'Six days on, one day is left', json_encode(MarketConnections::state($ann)));

// =====================================================================
section('Keeping the token fresh');

$asked = array();
$client = mk_oauth(array(), $asked);
check(MarketConnections::accessToken($row, $client) === 'access-1' && count($asked) === 0, 'A token that is still good is used without asking the brokerage');

$row->set('mkc_token_expires', $in(-60));
$row->save();
$asked = array();
$client = mk_oauth(array(new Response(200, array('Content-Type' => 'application/json'),
	json_encode(array('access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 1800, 'token_type' => 'Bearer')))), $asked);
$token = MarketConnections::accessToken($row, $client);
check($token === 'access-2' && count($asked) === 1, 'One that has run out is renewed with one request', $token);
$request = $asked[0]['request'] ?? null;
parse_str($request ? (string)$request->getBody() : '', $form);
check($request && (string)$request->getUri() === 'https://api.schwabapi.com/v1/oauth/token' && ($form['grant_type'] ?? '') === 'refresh_token' && ($form['refresh_token'] ?? '') === 'refresh-1', 'by redeeming the refresh token at the brokerage\'s token address', json_encode($form));
check($request && $request->getHeaderLine('Authorization') === 'Basic ' . base64_encode('app-key-1:app-secret-1') && !isset($form['client_secret']), 'with the app\'s key and secret in the header, not the form');
$reread = new MarketConnection($row->key, TRUE);
check($reread->getToken()->getAccessToken() === 'access-2' && $reread->getToken()->getRefreshToken() === 'refresh-2' && !$reread->getToken()->isExpired(), 'The new tokens are stored');
$asked = array();
check(MarketConnections::accessToken($row, mk_oauth(array(), $asked)) === 'access-2' && count($asked) === 0, 'A request still holding the old row finds the stored token and does not renew twice');

$reread->set('mkc_token_expires', $in(-60));
$reread->save();
$asked = array();
$reason = mk_reason(function () use ($reread, &$asked) { MarketConnections::accessToken($reread, mk_oauth(array(new Response(503, array(), 'busy')), $asked)); });
$after = new MarketConnection($row->key, TRUE);
check($reason === 'unavailable' && $after->get('mkc_status') === 'active' && $after->getToken() !== null, 'A renewal that fails for the moment leaves the sign-in alone', $reason . ' ' . $after->get('mkc_status'));

$asked = array();
$reason = mk_reason(function () use ($after, &$asked) { MarketConnections::accessToken($after, mk_oauth(array(new Response(400, array('Content-Type' => 'application/json'), '{"error":"invalid_grant"}')), $asked)); });
$ended = new MarketConnection($row->key, TRUE);
check($reason === 'reconnect' && $ended->get('mkc_status') === 'reconnect_needed', 'A renewal the brokerage refuses ends the sign-in', $reason . ' ' . $ended->get('mkc_status'));
check((string)$ended->get('mkc_access_token') === '' && (string)$ended->get('mkc_refresh_token') === '' && (string)$ended->get('mkc_last_error') !== '', 'The dead tokens are dropped and the reason is kept');

// =====================================================================
section('A sign-in that has ended');

$state = MarketConnections::state($ann);
check($state['status'] === 'reconnect' && $state['label'] === 'Charles Schwab', 'The page is told to ask the member to sign in again', json_encode($state));
$asked = array();
check(mk_reason(function () use ($ended, &$asked) { MarketConnections::accessToken($ended, mk_oauth(array(), $asked)); }) === 'reconnect' && count($asked) === 0, 'The brokerage is not asked again');
$bars = mk_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => '5m'));
check($bars->error === null && ($bars->data['ok'] ?? null) === false && ($bars->data['reason'] ?? '') === 'reconnect' && ($bars->data['connection']['status'] ?? '') === 'reconnect', 'The bars action answers "reconnect", not an error and not demo bars', json_encode($bars->data));
$quotes = mk_call('markets_quotes', $ann, array('symbols' => array('SPY')));
check(($quotes->data['reason'] ?? '') === 'reconnect', 'So does the quotes action', json_encode($quotes->data));
$saved = mk_call('markets_workspace_save', $ann, array('watchlist' => array('SPY')));
$workspace = MarketWorkspace::forUser($ann);
if ($workspace) { harness_register_model('MarketWorkspace', (int)$workspace->key); }
check($saved->error === null && ($saved->data['ok'] ?? false) === true, 'Saving a layout or watchlist still works');
check(mk_call('markets_bars', $bob, array('symbol' => 'SPY', 'interval' => '5m'))->data['demo'] === true, 'Another member is untouched');

// =====================================================================
section('Opening the page saves nothing');

$consumer->onTokenGranted(new OAuth2Token('access-3', 'refresh-3', $in(-60), ''), array('user_id' => $ann));
$before = (new MarketConnection($row->key, TRUE))->get('mkc_access_token');
$page = mk_call('markets_page', $ann, array());
check(($page->data['boot']['connection']['status'] ?? '') === 'active' && ($page->data['boot']['demo'] ?? null) === false, 'Signing in again makes the row active, and the page says so', json_encode($page->data['boot']['connection'] ?? null));
check((new MarketConnection($row->key, TRUE))->get('mkc_access_token') === $before, 'A page view with a run-out token renews nothing: that waits for the first price request');
$rows = new MultiMarketConnection(array('mkc_usr_user_id' => $ann));
check($rows->count() === 1, 'Signing in again reused the member\'s one row', (string)$rows->count());

// =====================================================================
section('Disconnecting');

$out = mk_call('markets_disconnect', $ann, array());
$gone = new MarketConnection($row->key, TRUE);
check($out->error === null && ($out->data['connection']['status'] ?? '') === 'none', 'The action answers that nothing is connected', json_encode($out->data));
check($gone->get('mkc_status') === 'disconnected' && (string)$gone->get('mkc_access_token') === '' && (string)$gone->get('mkc_refresh_token') === '', 'The tokens are forgotten');
check(Markets::sourceFor($ann) instanceof SampleMarketSource && mk_call('markets_bars', $ann, array('symbol' => 'SPY', 'interval' => '5m'))->data['demo'] === true, 'The chart is back on demo data');
check(mk_call('markets_disconnect', $bob, array())->error === null && MarketConnection::forUser($bob, 'schwab') === null, 'Disconnecting with nothing connected is harmless');
$nobody = SessionControl::get_instance();
require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/markets_disconnect_logic.php'));
check(markets_disconnect_logic(array())->error !== null, 'Nobody signed in disconnects nothing');

// =====================================================================
section('The Connect button');

require_once(PathHelper::getIncludePath('plugins/joinery_markets/logic/markets_connect_logic.php'));
check(markets_connect_logic(array())->error !== null, 'Nobody signed in starts no sign-in');
$start = mk_call('markets_connect', $ann, array());
$go = (string)($start->data['url'] ?? '');
parse_str((string)parse_url($go, PHP_URL_QUERY), $sent);
check($start->error === null && strpos($go, 'https://api.schwabapi.com/v1/oauth/authorize?') === 0 && ($sent['client_id'] ?? '') === 'app-key-1' && ($sent['response_type'] ?? '') === 'code'
	&& substr($sent['redirect_uri'] ?? '', -15) === '/oauth_callback' && ($sent['state'] ?? '') !== '' && strpos($go, 'app-secret-1') === false,
	'Pressing it answers with the brokerage\'s sign-in address: the app key, the callback address and a one-time state, and never the secret', $go . ' ' . (string)$start->error);
harness_set_setting_mem(SchwabOAuthProvider::SETTING_CLIENT_ID, '');
$none = mk_call('markets_connect', $ann, array());
check($none->error !== null && stripos((string)$none->error, 'register a brokerage app') !== false, 'With no brokerage app registered the member is told so', (string)$none->error);

harness_finish();
