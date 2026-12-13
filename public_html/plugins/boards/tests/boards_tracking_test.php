<?php
/** @joinery-test
 * name: boards_tracking
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 */
/**
 * Boards as a place another feature's item is followed to done
 * (BoardsTracking, core Tracking), with a made-up source standing in for the
 * feature.
 *
 * Pinned here:
 *  - Make a card for a ticket: only for a person the source describes it to,
 *    and who can edit the board; a second ticket can go on a card by number;
 *  - the card back shows each ticket as that viewer may be told (open, closed,
 *    from a feature that is not on);
 *  - done is the card's tick: ticking it, or dropping the card on a list that
 *    means done, tells the ticket finished; the reverse tells it reopened;
 *  - a release ships the cards waiting in a done list when it was published,
 *    on a board the site's admin named: each moves to the shipped list,
 *    still ticked, once; a card that arrived later, or on a board that was
 *    not named, is left;
 *  - archiving or deleting an unfinished card, or deleting its board, lets
 *    the ticket go; archiving a finished one does not.
 *
 * Run: php tests/run.php test-db --filter=boards_tracking
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/boards_test_support.php');

$suffix = strtoupper(LibraryFunctions::random_string(5));
$w = boards_world($suffix);
$board = $w['board'];
$owner = (int)$w['owner']->key;
$editor = (int)$w['editor']->key;
$super = (int)$w['superadmin']->key;
BoardsManager::addUser($board, $super, 'editor');

$src = 'brdtest.s' . strtolower($suffix);
$heard = array();
$readers = array($owner, $super);   // who the made-up source describes its tickets to

function boards_tracking_cleanup(string $src): void {
	foreach (new MultiTrackingLink(array('trl_source' => $src)) as $link) {
		$link->permanent_delete();
	}
}
register_shutdown_function('boards_tracking_cleanup', $src);

/** Register the made-up source (again, after a reset). */
$register = function () use ($src, &$heard, &$readers) {
	$listen = function (string $event) use (&$heard) {
		return function (string $ref, array $link) use (&$heard, $event) { $heard[] = $event . ':' . $ref; };
	};
	Tracking::source($src, array(
		'label'    => 'Test faults',
		'describe' => function ($ref, $session) use (&$readers) {
			if (!in_array((int)$session->get_user_id(), $readers, true)) {
				return null;
			}
			return array('title' => 'Fault ' . $ref, 'text' => "What went wrong with $ref.", 'url' => '/admin/x?ref=' . $ref, 'state' => 'Needs you');
		},
		'linked'   => $listen('linked'),
		'finished' => $listen('finished'),
		'reopened' => $listen('reopened'),
		'released' => $listen('released'),
		'dropped'  => $listen('dropped'),
	));
};
$register();

/** Open the Make a card page as a person; $post submits it. */
function boards_track_page(int $user_id, string $source, string $ref, array $post = array()): array {
	require_once(PathHelper::getIncludePath('plugins/boards/logic/boards_track_logic.php'));
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	$saved = $_POST;
	$_POST = $post;
	try {
		$result = boards_track_logic(array('source' => $source, 'ref' => $ref) + $post);
	} finally {
		$_POST = $saved;
		$session->clear_api_user();
	}
	return is_array($result->data) ? $result->data : array();
}

/** The card back as a person sees it. */
function boards_tracking_detail(int $card_id, int $user_id): array {
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	try {
		list($card, $board) = Boards::cardFor($card_id, $user_id, 'viewer', true);
		return BoardsPayload::cardDetail($card, $board, $user_id, Boards::roleFor($board, $user_id));
	} finally {
		$session->clear_api_user();
	}
}

function boards_tracking_card(int $card_id): BoardCard {
	return new BoardCard($card_id, TRUE);
}

section('Boards is a tracker');
check(isset(Tracking::trackers()[BoardsTracking::TRACKER]), 'boards.card is declared by the plugin');
$buttons = Tracking::start_links($src, 'f1');
check(strpos($buttons, 'Make a card') !== false && strpos($buttons, '/profile/boards/track?source=') !== false, 'a source\'s page gets a Make a card link', $buttons);

section('Make a card for a ticket');
$page = boards_track_page($editor, $src, 'f1');
check(!empty($page['error']) && empty($page['targets']), 'a person the source will not describe the ticket to gets nothing', (string)($page['error'] ?? ''));
$page = boards_track_page($owner, $src, 'f1');
check(empty($page['error']) && $page['default_title'] === 'Fault f1' && count($page['targets']) >= 1, 'a reader who edits a board gets the picker, title prefilled');
$page = boards_track_page($owner, $src, 'f1', array('boards_track' => '1', 'list_id' => (int)$w['todo']->key, 'title' => 'Fix fault f1'));
check(!empty($page['made_url']) && empty($page['error']), 'submitting makes the card', (string)($page['error'] ?? ''));
$link = Tracking::link_for($src, 'f1');
check($link !== null && $link->get('trl_tracker') === BoardsTracking::TRACKER, 'the ticket is linked to a card');
$card_id = $link !== null ? (int)$link->get('trl_tracker_ref') : 0;
$card = boards_tracking_card($card_id);
check((string)$card->get('bcd_title') === 'Fix fault f1' && strpos((string)$card->get('bcd_description'), 'What went wrong with f1.') !== false, 'the card has the title and the ticket\'s text');
check($heard === array('linked:f1'), 'the source heard linked', implode(' | ', $heard));
$page = boards_track_page($owner, $src, 'f1');
check(!empty($page['info']) && strpos((string)$page['info'], 'Card ' . $card_id) !== false, 'a ticket already followed says where', (string)($page['info'] ?? ''));

section('A second ticket on the same card');
$page = boards_track_page($owner, $src, 'f2', array('boards_track' => '1', 'card_number' => 'abc'));
check(!empty($page['error']), 'a card number that is not a number is refused');
$page = boards_track_page($owner, $src, 'f2', array('boards_track' => '1', 'card_number' => (string)$card_id));
check(!empty($page['made_url']) && count(Tracking::links_of(BoardsTracking::TRACKER, (string)$card_id)) === 2, 'by number, a second ticket joins the card', (string)($page['error'] ?? ''));
$summary = BoardsPayload::cardSummary($card_id);
check((int)$summary['tickets'] === 2, 'the card front counts what it follows');

section('The card back, per viewer');
$tickets = boards_tracking_detail($card_id, $owner)['tickets'];
check(count($tickets) === 2 && $tickets[0]['state'] === 'open' && $tickets[0]['title'] === 'Fault f1' && $tickets[0]['kind'] === 'Test faults', 'a reader sees the ticket as its source describes it');
$tickets = boards_tracking_detail($card_id, $editor)['tickets'];
check($tickets[0]['state'] === 'closed' && $tickets[0]['title'] === '' && $tickets[0]['url'] === '', 'a board editor the source will not tell sees only that something is there');

section('Where the ticket is followed');
$session = SessionControl::get_instance();
$session->set_api_user($owner, null);
$where = Tracking::where($src, 'f1');
$session->clear_api_user();
check($where !== null && $where['available'] && $where['label'] === 'Card ' . $card_id . ', in To do', 'someone on the board is told the card and its list', (string)($where['label'] ?? ''));
$session->set_api_user((int)$w['stranger']->key, null);
$where = Tracking::where($src, 'f1');
$session->clear_api_user();
check($where !== null && !$where['available'], 'someone who cannot open the board is told only that it is followed');

section('Done is the tick');
$heard = array();
BoardsCards::update($card, $board, $owner, array('is_done' => true));
check($heard === array('finished:f1', 'finished:f2'), 'ticking the card done tells both tickets finished', implode(' | ', $heard));
$heard = array();
BoardsCards::update($card, $board, $owner, array('title' => 'Renamed'));
check($heard === array(), 'another change says nothing');
BoardsCards::update($card, $board, $owner, array('is_done' => false));
check($heard === array('reopened:f1', 'reopened:f2'), 'unticking tells them reopened', implode(' | ', $heard));

section('A list can mean done');
$done_list = BoardsManager::createList($board, $owner, 'Done');
boards_refused(boards_call('boards_list_save', $editor, array('op' => 'set_role', 'list_id' => (int)$done_list->key, 'role' => 'done')), 'an editor cannot say what a list means');
$r = boards_ok(boards_call('boards_list_save', $owner, array('op' => 'set_role', 'list_id' => (int)$done_list->key, 'role' => 'done')), 'a board admin can');
check(($r['list']['role'] ?? '') === 'done', 'the list reports its role');
boards_refused(boards_call('boards_list_save', $owner, array('op' => 'set_role', 'list_id' => (int)$done_list->key, 'role' => 'banana')), 'a role that does not exist is refused');
$done_list = new BoardList((int)$done_list->key, TRUE);
$heard = array();
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => $card_id, 'list_id' => (int)$done_list->key)), 'drop the card on the done list');
check(Boards::flag(boards_tracking_card($card_id)->get('bcd_is_done')) && $heard === array('finished:f1', 'finished:f2'), 'it is ticked done and the tickets hear', implode(' | ', $heard));
$heard = array();
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => $card_id, 'list_id' => (int)$w['doing']->key)), 'drag it back out');
check(!Boards::flag(boards_tracking_card($card_id)->get('bcd_is_done')) && $heard === array('reopened:f1', 'reopened:f2'), 'it is unticked and the tickets hear', implode(' | ', $heard));

section('A release');
$shipped_a = BoardsManager::createList($board, $owner, 'Released');
$shipped_b = BoardsManager::createList($board, $owner, 'Released again');
BoardsManager::setListRole($board, $shipped_a, $owner, BoardList::ROLE_SHIPPED);
BoardsManager::setListRole($board, $shipped_b, $owner, BoardList::ROLE_SHIPPED);
check((new BoardList((int)$shipped_a->key, TRUE))->role() === '' && (new BoardList((int)$shipped_b->key, TRUE))->role() === 'shipped', 'a board has one shipped list: the newer choice takes it');
$heard = array();
Tracking::released(BoardsTracking::TRACKER, (string)$card_id, '0.8.750');
$card = boards_tracking_card($card_id);
check($heard === array('released:f1', 'released:f2'), 'the tickets hear released', implode(' | ', $heard));
check((int)$card->get('bcd_bls_list_id') === (int)$shipped_b->key && !Boards::flag($card->get('bcd_is_done')), 'the card moves to the shipped list, its tick untouched');
$verbs = array_column(boards_tracking_detail($card_id, $owner)['activity'], 'verb');
check(in_array('tracked.released', $verbs, true), 'the card\'s history says it was released');
$tickets = boards_tracking_detail($card_id, $owner)['tickets'];
check($tickets[0]['detail'] === '0.8.750', 'and the ticket shows the version');

section('A release ships what waits in the done list');
$db_now = function (): string {
	return (string)DbConnector::get_instance()->get_db_link()->query('SELECT clock_timestamp()::timestamp')->fetchColumn();
};
$was_boards = (string)Globalvars::get_instance()->get_setting(BoardsTracking::RELEASE_BOARDS_SETTING);
harness_defer(function () use ($was_boards) { Setting::put(BoardsTracking::RELEASE_BOARDS_SETTING, $was_boards); });
Setting::put(BoardsTracking::RELEASE_BOARDS_SETTING, '');
$plain = BoardsCards::create($board, $w['todo'], $owner, 'Waits for a release', array('notify' => false));
$plain_ref = (string)(int)$plain->key;
Tracking::link($src, 'f3', BoardsTracking::TRACKER, $plain_ref, $owner);
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => (int)$plain->key, 'list_id' => (int)$done_list->key)), 'drop it on the done list');
check(BoardsTracking::finishedBefore($db_now()) === array(), 'with no board named, a release ships nothing anywhere');
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => (int)$plain->key, 'list_id' => (int)$w['todo']->key)), 'put it back');

Setting::put(BoardsTracking::RELEASE_BOARDS_SETTING, ' ' . (int)$board->key . ', x, 0');
check(BoardsTracking::releaseBoards() === array((int)$board->key), 'the setting names boards by number; anything else in it is ignored');
check(!in_array($plain_ref, BoardsTracking::finishedBefore($db_now()), true), 'a card that is not in a done list is not shipped');
$before_done = $db_now();
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => (int)$plain->key, 'list_id' => (int)$done_list->key)), 'drop it on the done list again');
$after_done = $db_now();
check(!in_array($plain_ref, BoardsTracking::finishedBefore($before_done), true), 'a release published before it got there does not ship it');
check(BoardsTracking::finishedBefore($after_done) === array($plain_ref), 'a release published after does, and only it');

// A board nobody named follows nothing to a release, whatever its lists mean.
$lone = BoardsManager::createBoard($owner, 'Not named ' . $suffix);
harness_register_model('Board', (int)$lone->key);
$lone_done = BoardsManager::createList($lone, $owner, 'Done');
BoardsManager::setListRole($lone, $lone_done, $owner, BoardList::ROLE_DONE);
$lone_shipped = BoardsManager::createList($lone, $owner, 'Released');
BoardsManager::setListRole($lone, $lone_shipped, $owner, BoardList::ROLE_SHIPPED);
$lone_card = BoardsCards::create($lone, new BoardList((int)$lone_done->key, TRUE), $owner, 'Done elsewhere', array('notify' => false));
check(!in_array((string)(int)$lone_card->key, BoardsTracking::finishedBefore($db_now()), true), 'a board that was not named ships nothing');
check(BoardsTracking::finishedBefore($db_now(), array((int)$lone->key)) === array((string)(int)$lone_card->key), 'named, it would');

$heard = array();
$told = Tracking::release_finished(BoardsTracking::TRACKER, '0.8.751', $after_done);
$plain = boards_tracking_card((int)$plain->key);
check($told['things'] === 1 && $heard === array('released:f3'), 'its ticket hears released, and nothing else', implode(' | ', $heard) . ' ' . json_encode($told));
check((int)$plain->get('bcd_bls_list_id') === (int)$shipped_b->key && Boards::flag($plain->get('bcd_is_done')), 'the card moves to the shipped list and stays ticked');
check(Tracking::link_for($src, 'f3')->get('trl_detail') === '0.8.751', 'the ticket records the version');
$heard = array();
Tracking::release_finished(BoardsTracking::TRACKER, '0.8.752', $db_now());
check($heard === array(), 'the next release tells it nothing', implode(' | ', $heard));

// Back on the done list by hand, it waits for the next release.
boards_ok(boards_call('boards_card_move', $owner, array('card_id' => (int)$plain->key, 'list_id' => (int)$done_list->key)), 'drag it back to the done list');
check(Boards::flag(boards_tracking_card((int)$plain->key)->get('bcd_is_done')), 'it is still ticked');
check(in_array($plain_ref, BoardsTracking::finishedBefore($db_now()), true), 'and the next release ships it again');
$plain = boards_tracking_card((int)$plain->key);

section('Notes from the source');
check(Tracking::note($src, 'f1', 'Reported again on 0.8.751'), 'a note is accepted');
$activity = boards_tracking_detail($card_id, $owner)['activity'];
check($activity[0]['verb'] === 'tracked.note' && $activity[0]['data']['text'] === 'Reported again on 0.8.751' && $activity[0]['user'] === null, 'it is in the card\'s history, by nobody');

section('Unlinking on the card');
boards_refused(boards_call('boards_card_save', $owner, array('op' => 'unlink_ticket', 'card_id' => (int)$plain->key, 'source' => $src, 'ref' => 'f2')), 'a ticket that is on another card is refused');
$heard = array();
boards_ok(boards_call('boards_card_save', $owner, array('op' => 'unlink_ticket', 'card_id' => $card_id, 'source' => $src, 'ref' => 'f2')), 'an editor unlinks a ticket');
check($heard === array('dropped:f2') && Tracking::link_for($src, 'f2') === null, 'its source hears it was let go', implode(' | ', $heard));

section('Archive and delete');
$heard = array();
BoardsCards::archive($plain, $board, $owner);
check($heard === array() && Tracking::link_for($src, 'f3') !== null, 'archiving a finished card keeps its ticket');
BoardsCards::archive(boards_tracking_card($card_id), $board, $owner);
check($heard === array('dropped:f1') && Tracking::link_for($src, 'f1') === null, 'archiving an unfinished card lets its ticket go', implode(' | ', $heard));
BoardsCards::restore(boards_tracking_card($card_id), $board, $owner);
check(Tracking::link_for($src, 'f1') === null, 'restoring the card does not take the ticket back');
$heard = array();
BoardsCards::restore($plain, $board, $owner);
BoardsCards::delete(boards_tracking_card((int)$plain->key), $board, $owner);
check($heard === array() && Tracking::link_for($src, 'f3') === null, 'deleting a finished card removes the link and tells nobody', implode(' | ', $heard));

section('Deleting the board');
$other = BoardsManager::createBoard($owner, 'Second board ' . $suffix);
harness_register_model('Board', (int)$other->key);
$other_list = BoardsManager::createList($other, $owner, 'To do');
$other_card = BoardsCards::create($other, $other_list, $owner, 'On the doomed board', array('notify' => false));
Tracking::link($src, 'f4', BoardsTracking::TRACKER, (string)(int)$other_card->key, $owner);
$heard = array();
$session->set_api_user($owner, null);
$_SERVER['REQUEST_METHOD'] = 'POST';
$other->soft_delete();
$session->clear_api_user();
check($heard === array('dropped:f4') && Tracking::link_for($src, 'f4') === null, 'the tickets on its cards are let go', implode(' | ', $heard));

section('A feature that is switched off');
Tracking::link($src, 'f5', BoardsTracking::TRACKER, (string)$card_id, $owner);
Tracking::resetForTests();
Tracking::add(new BoardsCardTracker());
$tickets = boards_tracking_detail($card_id, $owner)['tickets'];
check(count($tickets) === 1 && $tickets[0]['state'] === 'away', 'its ticket shows as from a part of the site that is not on');
$register();

harness_finish();
