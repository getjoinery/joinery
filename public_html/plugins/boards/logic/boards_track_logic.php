<?php
/**
 * Page logic for "Make a card" for something another feature handed over
 * (/profile/boards/track?source=KEY&ref=REF).
 *
 * A feature that has things needing work (a received fault, an incident)
 * shows a Make a card button through core's Tracking (docs/tracking.md); the
 * button opens this page for one of its items, a ticket. The page reads the
 * ticket as its source describes it to this person, shows a picker (a list on
 * a board they can add cards to, a title prefilled from the ticket) and makes
 * the card with the ticket on it. A second ticket about the same fix can go
 * on a card that already exists, by its number.
 *
 * The page knows nothing about what a ticket is: its title and text are the
 * source's, and a person the source will not describe it to gets nothing.
 *
 * Not an API action: this is a page, so there is no descriptor.
 *
 * @version 1.0.0
 */

function boards_track_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$source = (string)($input['source'] ?? '');
	$ref = (string)($input['ref'] ?? '');
	$back = Tracking::same_site((string)($input['back'] ?? ''));
	$self = BoardsTracking::startUrl($source, $ref) . ($back !== '' ? '&back=' . rawurlencode($back) : '');

	if (!$session->get_user_id()) {
		return LogicResult::redirect('/login?return=' . urlencode($self));
	}

	$vars = array('session' => $session, 'self_url' => $self, 'back' => $back, 'source' => $source, 'ref' => $ref,
		'error' => null, 'info' => null, 'ticket' => null, 'kind' => '', 'targets' => array(), 'existing_url' => null,
		'made_url' => null, 'made_words' => '', 'default_title' => '', 'chosen_list' => 0, 'chosen_card' => '');

	try {
		$user_id = Boards::requireMember();
	} catch (BoardsRefusal $e) {
		$vars['error'] = $e->getMessage();
		return LogicResult::render($vars);
	}

	$ticket = Tracking::describe($source, $ref, $session);
	if ($ticket === null) {
		$vars['error'] = 'That item is not available to you, or is no longer there.';
		return LogicResult::render($vars);
	}
	$vars['ticket'] = $ticket;
	$vars['kind'] = Tracking::source_label($source);
	$vars['default_title'] = mb_substr($ticket['title'], 0, 255);

	if (Tracking::open_link_for($source, $ref) !== null) {
		$where = Tracking::where($source, $ref, $session);
		$vars['info'] = $where !== null && $where['available']
			? 'This is already being followed on ' . $where['label'] . '.'
			: 'This is already being followed, somewhere you cannot open.';
		$vars['existing_url'] = $where !== null ? $where['url'] : null;
		return LogicResult::render($vars);
	}

	$targets = BoardsPayload::moveTargets($user_id);
	$vars['targets'] = $targets;
	if (!$targets) {
		$vars['error'] = 'You are not an editor on any board yet, so there is nowhere to put a card. Ask a board admin to make you one, or start a board of your own.';
		return LogicResult::render($vars);
	}

	// ---- submit ----
	if (!empty($_POST) && !empty($input['boards_track'])) {
		$vars['default_title'] = (string)($input['title'] ?? $vars['default_title']);
		$vars['chosen_list'] = (int)($input['list_id'] ?? 0);
		$vars['chosen_card'] = trim((string)($input['card_number'] ?? ''));
		try {
			if ($vars['chosen_card'] !== '') {
				// A second ticket about the same fix, on a card that exists.
				if (!ctype_digit($vars['chosen_card'])) {
					throw new BoardsRefusal('A card number is digits only: the number on the card.');
				}
				list($card, $board) = Boards::cardFor((int)$vars['chosen_card'], $user_id, 'editor');
				BoardsTracking::addTicket($card, $board, $user_id, $source, $ref, $session);
				$vars['made_words'] = 'Added to card ' . (int)$card->key . '.';
			} else {
				if ($vars['chosen_list'] <= 0 || !BoardList::check_if_exists($vars['chosen_list'])) {
					throw new BoardsRefusal('Choose a list.');
				}
				$list = new BoardList($vars['chosen_list'], TRUE);
				$board = Boards::boardFor((int)$list->get('bls_bbd_board_id'), $user_id, 'editor');
				$list = BoardsCards::listOn($board, $vars['chosen_list']);
				$card = BoardsCards::create($board, $list, $user_id, $vars['default_title'], array(
					'description' => $ticket['text'],
					'at'          => 'top',
				));
				BoardsTracking::addTicket($card, $board, $user_id, $source, $ref, $session);
				$vars['made_words'] = 'Card ' . (int)$card->key . ' made.';
			}
			$vars['made_url'] = BoardsNotifier::cardUrl((int)$board->key, (int)$card->key);
			return LogicResult::render($vars);
		} catch (BoardsRefusal $e) {
			$vars['error'] = $e->getMessage();
		} catch (SystemBaseException $e) {
			$vars['error'] = $e->getMessage();
		}
	}

	return LogicResult::render($vars);
}
