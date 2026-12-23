<?php
/** @joinery-test
 * name: joinery_calls
 * tier: db
 * env: any
 * needs: [site-data]
 */
/**
 * The rules of a Joinery call (specs/calls_plugin.md §12).
 *
 * What is pinned here is what two browsers on a screen cannot be trusted to
 * prove:
 *
 *  - who may start a call, the open-room cap, and ending one;
 *  - joining: a bad code, an ended room, a full one, and that people who
 *    closed their tabs do not make a room full;
 *  - the signal post office: a signal reaches only its recipient and is gone
 *    after one poll, its sender is the token's participant whatever the
 *    request says, and each bad signal is refused on its own;
 *  - presence: someone away who polls again is back with the same id, and a
 *    deliberate leave is reported so the others close that connection;
 *  - the TURN credential against a vector computed outside PHP, and the
 *    STUN and TURN line shapes, both as handed out and as refused on save;
 *  - the prune;
 *  - the guest request budget a calls action declares (ApiLogicEndpoint::guestBudget());
 *  - the two pages: the member's Calls page at /profile/call sends a visitor
 *    who is not signed in to sign in, and the call page points there;
 *  - members-only calls (joinery_calls_guests_may_join off) and the call
 *    role offered to other pages.
 *
 * Run: php tests/run.php db --filter=joinery_calls
 *
 * @version 1.3 - a guest's poll on a live token is counted for that person alone
 * @version 1.2 - members-only calls; the call role
 * @version 1.1 - the two pages: /profile/call and /call
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('joinery_calls')) {
	harness_skip('joinery_calls is not active on this site', 'activate it to run these checks');
	harness_finish();
	exit;
}

$suffix = strtoupper(LibraryFunctions::random_string(6));
$host  = make_user('CallH' . $suffix);
$other = make_user('CallO' . $suffix);

harness_set_setting_mem('joinery_calls_max_people', '3');
harness_set_setting_mem('joinery_calls_start_min_permission', '0');

/** Start a room for a member and register it for teardown. */
function calls_start(User $user): array {
	$room = Calls::start((int)$user->key, (int)$user->get('usr_permission'));
	$id = $room['room_id'];
	// The prune may have deleted it already; only a room still there is removed.
	harness_defer(function () use ($id) {
		if (calls_exists('clr_call_rooms', 'clr_call_room_id', $id)) {
			(new CallRoom($id, TRUE))->permanent_delete();
		}
	});
	return $room;
}

/** Whether a row is there, without loading it. */
function calls_exists(string $table, string $column, int $id): bool {
	$q = DbConnector::GetPreparedStatement("SELECT COUNT(*) FROM $table WHERE $column = ?");
	$q->execute(array($id));
	return (int)$q->fetchColumn() > 0;
}

/** The refusal message a call throws, or '' when it does not. */
function calls_refusal(callable $fn): string {
	try {
		$fn();
	} catch (CallRefusal $e) {
		return $e->getMessage();
	}
	return '';
}

/** Set a participant's last-seen time, as though they stopped polling then. */
function calls_seen_ago(int $participant_id, int $seconds): void {
	$p = new CallParticipant($participant_id, TRUE);
	$p->set('clp_last_seen_time', gmdate('Y-m-d H:i:s', time() - $seconds));
	SystemBase::rule_checked_write(function () use ($p) { $p->save(); });
}

/** A signal to send. */
function calls_signal($to, string $kind = 'candidate', ?string $payload = null): array {
	return array('to' => $to, 'kind' => $kind, 'payload' => $payload ?? json_encode(array('candidate' => 'c' . mt_rand())));
}

// =====================================================================
section('starting and ending a call');

check(calls_refusal(function () { Calls::start(0, 0); }) !== '', 'a guest cannot start a call');

harness_set_setting_mem('joinery_calls_start_min_permission', '5');
check(calls_refusal(function () use ($other) { Calls::start((int)$other->key, 0); }) !== '',
	'a member below the start level cannot start one');
harness_set_setting_mem('joinery_calls_start_min_permission', '0');

$room = calls_start($host);
check(preg_match('/^[A-Za-z0-9_-]{22}$/', $room['code']) === 1, 'the code is 128 random bits, URL-safe', $room['code']);
check(strpos($room['url'], '#' . $room['code']) !== false, 'the link carries the code after #', $room['url']);
$stored = new CallRoom($room['room_id'], TRUE);
check($stored->get('clr_code_hash') === hash('sha256', $room['code']), 'only the code\'s hash is stored');

for ($i = 0; $i < Calls::MAX_OPEN_ROOMS - 1; $i++) {
	calls_start($host);
}
check(count(Calls::openRoomsOf((int)$host->key)) === Calls::MAX_OPEN_ROOMS, 'a member can hold five open calls');
check(calls_refusal(function () use ($host) { calls_start($host); }) !== '', 'and not a sixth');

check(calls_refusal(function () use ($other, $room) { Calls::end((int)$other->key, $room['room_id']); }) !== '',
	'another member cannot end it');

// =====================================================================
section('joining');

check(calls_refusal(function () { Calls::join('not-a-real-code-at-all', 'Tom', 0); }) !== '', 'a wrong code is refused');
harness_set_setting_mem('joinery_calls_guests_may_join', '0');
$refused = calls_refusal(function () use ($room) { Calls::join($room['code'], 'Tom', 0); });
check(strpos($refused, 'Sign in') !== false, 'with guests turned off, a guest is asked to sign in', $refused);
harness_set_setting_mem('joinery_calls_guests_may_join', '1');
check(calls_refusal(function () use ($room) { Calls::join($room['code'], "  \x01 ", 0); }) !== '', 'a guest must give a name');

$tom = Calls::join($room['code'], "Tom\x07 Guest", 0);
check($tom['participant_id'] > 0 && strlen($tom['token']) === 22, 'a guest joins and gets a token');
check(!$tom['starter'], 'a guest is not the starter');
$names = array_column($tom['people'], 'name');
check($names === array('Tom Guest'), 'a guest\'s name is cleaned of control characters', json_encode($names));
$row = new CallParticipant($tom['participant_id'], TRUE);
check($row->get('clp_token_hash') === hash('sha256', $tom['token']), 'only the token\'s hash is stored');

$maria = Calls::join($room['code'], 'ignored', (int)$host->key);
check($maria['starter'], 'the member who started it is the starter');
check($maria['people'][count($maria['people']) - 1]['name'] === (string)$host->display_name(),
	'a member joins under their own name, not one they type');

$priya = Calls::join($room['code'], 'Priya', 0);
check(count($priya['people']) === 3, 'three people are in the call');
check(calls_refusal(function () use ($room) { Calls::join($room['code'], 'Dan', 0); }) !== '',
	'a fourth is refused when the limit is three');

calls_seen_ago($tom['participant_id'], Calls::PRESENT_SECONDS + 30);
calls_seen_ago($maria['participant_id'], Calls::PRESENT_SECONDS + 30);
calls_seen_ago($priya['participant_id'], Calls::PRESENT_SECONDS + 30);
$dan = Calls::join($room['code'], 'Dan', 0);
check($dan['participant_id'] > 0, 'three people who stopped polling do not make the room full');
check(count($dan['people']) === 1, 'and they are not shown as present', json_encode($dan['people']));

$poll = Calls::poll($tom['token'], array(), false);
$ids = array_column($poll['people'], 'id');
check(in_array($tom['participant_id'], $ids, true), 'someone away who polls again is present, with the same id');

// =====================================================================
section('the signal post office');

$tom_id = $tom['participant_id'];
$dan_id = $dan['participant_id'];
$maria_id = $maria['participant_id'];

$sent = Calls::poll($tom['token'], array(
	array('to' => $dan_id, 'kind' => 'offer', 'payload' => '{"type":"offer","sdp":"x"}', 'from' => $maria_id),
), false);
check($sent['refused'] === array(), 'a good signal is accepted', json_encode($sent['refused']));

$for_maria = Calls::poll($maria['token'], array(), false);
check($for_maria['signals'] === array(), 'it does not reach anyone else');

$for_dan = Calls::poll($dan['token'], array(), false);
check(count($for_dan['signals']) === 1 && $for_dan['signals'][0]['kind'] === 'offer', 'it reaches its recipient');
check(($for_dan['signals'][0]['from'] ?? 0) === $tom_id, 'its sender is the token\'s participant, not the from the request named');
check($for_dan['signals'][0]['payload'] === '{"type":"offer","sdp":"x"}', 'the payload passes through untouched');
$again = Calls::poll($dan['token'], array(), false);
check($again['signals'] === array(), 'and it is gone after one poll');

check(calls_refusal(function () { Calls::poll('wrongtokenwrongtoken00', array(), false); }) !== '', 'a wrong token is refused');

$bad = Calls::poll($tom['token'], array(
	calls_signal($dan_id, 'offer', str_repeat('x', CallSignal::MAX_PAYLOAD_BYTES + 1)),
	calls_signal($dan_id, 'bye'),
	calls_signal($tom_id),
	calls_signal(999999999),
	calls_signal($dan_id),
), false);
$reasons = array_column($bad['refused'], 'index');
check($reasons === array(0, 1, 2, 3), 'a payload over 16 KB, an unlisted kind, oneself and a stranger are refused, each on its own', json_encode($bad['refused']));
$for_dan = Calls::poll($dan['token'], array(), false);
check(count($for_dan['signals']) === 1, 'and the good signal beside them still goes');

$batch = array();
for ($i = 0; $i < Calls::MAX_WAITING_PER_SENDER + 1; $i++) {
	$batch[] = calls_signal($dan_id);
}
$flood = Calls::poll($tom['token'], $batch, false);
check(count($flood['refused']) === 1 && $flood['refused'][0]['index'] === Calls::MAX_WAITING_PER_SENDER,
	'a sender\'s 101st waiting signal is refused', json_encode($flood['refused']));
$maria_sends = Calls::poll($maria['token'], array(calls_signal($dan_id, 'offer')), false);
check($maria_sends['refused'] === array(), 'and another sender is not held up by it');
$for_dan = Calls::poll($dan['token'], array(), false);
check(count($for_dan['signals']) === Calls::MAX_WAITING_PER_SENDER + 1, 'the recipient gets them all, oldest first',
	count($for_dan['signals']) . ' signals');

// =====================================================================
section('leaving and ending');

Calls::poll($dan['token'], array(), true);
$after = Calls::poll($tom['token'], array(), false);
check(in_array($dan_id, $after['left'], true), 'a deliberate leave is reported, so the others close that connection');
check(!in_array($dan_id, array_column($after['people'], 'id'), true), 'and they are no longer present');
check(calls_refusal(function () use ($dan) { Calls::poll($dan['token'], array(), false); }) !== '', 'a token that left is refused');

Calls::end((int)$host->key, $room['room_id']);
$ended = Calls::poll($tom['token'], array(), false);
check($ended['ended'] === true, 'everyone is told the call ended on their next poll');
check(calls_refusal(function () use ($room) { Calls::join($room['code'], 'Late', 0); }) !== '', 'and the link stops working');
check(count(Calls::openRoomsOf((int)$host->key)) === Calls::MAX_OPEN_ROOMS - 1, 'an ended call leaves the open list');

// =====================================================================
section('STUN and TURN');

$cred = Calls::turnCredential('s3cret', 1000000000);
check($cred['username'] === '1000007200', 'the user name is the expiry, two hours on');
// printf 1000007200 | openssl dgst -sha1 -hmac s3cret -binary | base64
check($cred['credential'] === 'OG/YrIy4PcA1MIZLBquf49534Hs=', 'the password matches a vector computed with openssl', $cred['credential']);

check(Calls::iceLines("stun:stun.l.google.com:19302\n  stun:[2001:db8::1]:3478 \nhttp://evil\nstun:a.com javascript:x\nturn:x.com\n", array('stun'))
	=== array('stun:stun.l.google.com:19302', 'stun:[2001:db8::1]:3478'), 'only STUN lines of the right shape are handed out');
check(Calls::iceLines("turn:relay.example.com:3478?transport=udp\r\nturns:relay.example.com:5349\nturn:x.com:99999\n", array('turn', 'turns'))
	=== array('turn:relay.example.com:3478?transport=udp', 'turns:relay.example.com:5349'), 'and TURN lines likewise, with a real port');

harness_set_setting_mem('joinery_calls_stun_urls', 'stun:stun.example.com');
harness_set_setting_mem('joinery_calls_turn_urls', 'turn:relay.example.com:3478');
harness_set_setting_mem('joinery_calls_turn_secret', 's3cret');
$servers = Calls::iceServers(1000000000);
check(count($servers) === 2 && ($servers[1]['credential'] ?? '') === 'OG/YrIy4PcA1MIZLBquf49534Hs=',
	'with a relay and secret set, a joiner gets a relay credential', json_encode($servers));
check(strpos(json_encode($servers), 's3cret') === false, 'the secret never reaches the browser');

$manifest = json_decode(file_get_contents(PathHelper::getIncludePath('plugins/joinery_calls/plugin.json')), true);
$patterns = array();
foreach ($manifest['settings'] as $s) {
	if (isset($s['validation']['pattern'])) { $patterns[$s['name']] = $s['validation']['pattern']; }
}
check(preg_match($patterns['joinery_calls_stun_urls'], "stun:stun.l.google.com:19302\nstun:b.example.com") === 1, 'the STUN box accepts STUN lines');
check(preg_match($patterns['joinery_calls_stun_urls'], "stun:a.com javascript:alert(1)") === 0
	&& preg_match($patterns['joinery_calls_stun_urls'], "turn:a.com") === 0, 'and refuses another shape on save');
check(preg_match($patterns['joinery_calls_turn_urls'], "turn:r.example.com:3478?transport=tcp\nturns:r.example.com:5349") === 1, 'the TURN box accepts TURN lines');
check(preg_match($patterns['joinery_calls_turn_urls'], "https://r.example.com") === 0, 'and refuses another shape on save');

// =====================================================================
section('the prune');

$doomed = calls_start($other);
$p1 = Calls::join($doomed['code'], 'One', 0);
$p2 = Calls::join($doomed['code'], 'Two', 0);
Calls::poll($p1['token'], array(calls_signal($p2['participant_id'])), false);
Calls::end((int)$other->key, $doomed['room_id']);
Calls::prune();
check(!calls_exists('clr_call_rooms', 'clr_call_room_id', $doomed['room_id']), 'an ended call is deleted');
check(!calls_exists('clp_call_participants', 'clp_call_participant_id', $p1['participant_id']), 'with its people');
check((new MultiCallSignal(array('from_id' => $p1['participant_id'])))->count_all() === 0, 'and its waiting signals');

// =====================================================================
section('the guest request budget');

require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/call_poll_logic.php'));
$meta = call_poll_logic_descriptor();
harness_set_setting_mem('joinery_calls_guest_rate_limit_requests', '6000');
harness_set_setting_mem('joinery_calls_guest_rate_limit_window', '3600');
$budget = ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $meta, false);
check($budget === array('action:joinery_calls', 6000, 3600, null), 'a calls action gives guests the plugin\'s own budget', json_encode($budget));

require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/call_join_logic.php'));
$budget_room = calls_start($host);
$live = Calls::join($budget_room['code'], 'Budget guest', 0);
$mine = ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $meta, false, array('token' => $live['token']));
check($mine[0] === 'action:joinery_calls:each' && is_string($mine[3]) && strpos($mine[3], 'caller:') === 0,
	'a poll on a live token is counted for that person alone', json_encode($mine));
check(strpos((string)$mine[3], $live['token']) === false, 'under a key that is not the token');
$other_guest = Calls::join($budget_room['code'], 'Second guest', 0);
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $meta, false, array('token' => $other_guest['token']))[3] !== $mine[3],
	'each person has their own count');
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $meta, false, array('token' => 'madeuptokenmadeuptoken'))[3] === null,
	'a made-up token stays on the address count');
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_join', call_join_logic_descriptor(), false, array('token' => $live['token']))[3] === null,
	'joining is still counted by address');

$sneaky = $meta;
$sneaky['guest_rate_limit']['bucket'] = 'api_auth';
$sneaky['guest_rate_limit']['feature'] = 'api_auth';
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $sneaky, false)[0] === 'action:joinery_calls',
	'a descriptor cannot choose the bucket\'s name');

$foreign = $meta;
$foreign['guest_rate_limit']['requests_setting'] = 'api_session_rate_limit_requests';
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $foreign, false)[0] === 'api',
	'a setting the plugin does not declare is ignored');
check(ApiLogicEndpoint::guestBudget('joinery_calls/call_poll', $meta, true)[0] === 'api', 'a sandboxed plugin\'s action gets none');
check(ApiLogicEndpoint::guestBudget('consent_record', $meta, false)[0] === 'api', 'nor a core action');

// =====================================================================
section('the two pages');

require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/calls_home_logic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_calls/logic/call_page_logic.php'));
check(PluginHelper::url('joinery_calls', 'home', 'home') === '/profile/call', 'the member\'s Calls page is /profile/call',
	(string)PluginHelper::url('joinery_calls', 'home', 'home'));
check(PluginHelper::url('joinery_calls', 'call', 'call') === '/call', 'and the call itself is /call',
	(string)PluginHelper::url('joinery_calls', 'call', 'call'));
if (SessionControl::get_instance()->is_logged_in()) {
	harness_skip('the Calls page sends a visitor who is not signed in to sign in', 'this run has a signed-in session');
} else {
	check(calls_home_logic(array())->redirect === '/login', 'the Calls page sends a visitor who is not signed in to sign in');
}
check(call_page_logic(array())->data['home_url'] === '/profile/call', 'the call page links a member to their Calls page');
harness_set_setting_mem('joinery_calls_guests_may_join', '0');
check(call_page_logic(array())->data['guests_may_join'] === false, 'the call page knows when guests must sign in');
harness_set_setting_mem('joinery_calls_guests_may_join', '1');

// The call role other pages start a call through (serve.php fills it).
$routes = array();
include(PathHelper::getIncludePath('plugins/joinery_calls/serve.php'));
$saved_session = $_SESSION ?? array();
$_SESSION = array();
check(!Calls::mayStart(SessionControl::get_instance()), 'someone not signed in may not start a call');
check(SiteLinkRegistry::link('call') === null, 'so nothing is offered to start one from elsewhere');
SessionControl::get_instance()->store_session_variables($host);
$offer = SiteLinkRegistry::link('call');
check(($offer['action'] ?? '') === 'joinery_calls/call_start' && ($offer['url'] ?? '') === '/profile/call',
	'a member who may start one is offered the action that starts it', json_encode($offer));
harness_set_setting_mem('joinery_calls_start_min_permission', '10');
check((int)$host->get('usr_permission') >= 10 || SiteLinkRegistry::link('call') === null,
	'and a member below the start level is offered nothing');
harness_set_setting_mem('joinery_calls_start_min_permission', '0');
$_SESSION = $saved_session;

harness_finish();
