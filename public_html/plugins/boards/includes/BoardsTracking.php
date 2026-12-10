<?php
/**
 * BoardsTracking — a card as a place something is followed to done.
 *
 * Core's Tracking (docs/tracking.md) lets a feature that has things needing
 * work (a received fault, an incident on a server) hand one over as a ticket:
 * a title, some text, a link back and a ref only that feature understands.
 * Boards is a tracker (BoardsCardTracker at the foot of this file, declared
 * in plugin.json under contracts.tracking_tracker), so the ticket becomes a card. Boards
 * never learns what a ticket is. It keeps the ticket on the card, shows it as
 * its source describes it to each viewer, and says when the card is finished.
 *
 * Finished is the card's done tick (bcd_is_done). A column can set it: a card
 * arriving in a list whose role is "done" is ticked, and one leaving such a
 * list for another is unticked (applyListRole()). A list whose role is
 * "shipped" is where a card goes when a release names it (released()).
 *
 * Archiving or deleting a card that is not finished lets its tickets go, so
 * each returns to its source's own list of things that need a person.
 *
 * @version 1.1.0 - the tracker is a declared class (BoardsCardTracker); nothing registers from the bootstrap
 * @version 1.0.0
 */
class BoardsTracking {
	const TRACKER = 'boards.card';

	const VERB_NOTE = 'tracked.note';
	const VERB_LINKED = 'tracked.linked';
	const VERB_UNLINKED = 'tracked.unlinked';
	const VERB_RELEASED = 'tracked.released';

	/** The page that makes a card for a ticket, or adds the ticket to a card. */
	public static function startUrl(string $source, string $ref): string {
		return '/profile/boards/track?source=' . rawurlencode($source) . '&ref=' . rawurlencode($ref);
	}

	/** A live card and its board, or null. Access is the caller's to check. */
	private static function cardAndBoard(string $ref): ?array {
		if (!ctype_digit($ref) || !BoardCard::check_if_exists((int)$ref)) {
			return null;
		}
		$card = new BoardCard((int)$ref, TRUE);
		if ($card->get('bcd_delete_time') || !Board::check_if_exists((int)$card->get('bcd_bbd_board_id'))) {
			return null;
		}
		$board = new Board((int)$card->get('bcd_bbd_board_id'), TRUE);
		if ($board->get('bbd_delete_time')) {
			return null;
		}
		return array($card, $board);
	}

	/**
	 * Where a card is, for a viewer who can open its board: "Card 412, in
	 * Building". Null for anyone else, and for a card that is gone.
	 */
	public static function describe(string $ref, $session): ?array {
		$found = self::cardAndBoard($ref);
		$user_id = $session ? (int)$session->get_user_id() : 0;
		if ($found === null || $user_id <= 0 || Boards::roleFor($found[1], $user_id) === null) {
			return null;
		}
		list($card, $board) = $found;
		$list_id = (int)$card->get('bcd_bls_list_id');
		$list = BoardList::check_if_exists($list_id) ? (string)(new BoardList($list_id, TRUE))->get('bls_name') : '';
		return array(
			'label' => 'Card ' . (int)$card->key . ($list !== '' ? ', in ' . $list : '')
				. ($card->get('bcd_archived_time') ? ' (archived)' : ''),
			'url'   => BoardsNotifier::cardUrl((int)$board->key, (int)$card->key),
		);
	}

	/** A line from a ticket's source, written into the card's history and told to its watchers. */
	public static function note(string $ref, string $text): void {
		$found = self::cardAndBoard($ref);
		if ($found === null) {
			return;
		}
		list($card, $board) = $found;
		Boards::log((int)$board->key, (int)$card->key, null, self::VERB_NOTE, array('text' => mb_substr($text, 0, 2000)));
		BoardsNotifier::activity($board, $card, 0, $text);
	}

	/**
	 * A release shipped what the card was for. The card says so, and moves to
	 * its board's "shipped" list when there is one. A card with nothing left
	 * to check (no unfinished checklist item) is ticked done instead, since
	 * nothing waits on a person.
	 */
	public static function released(string $ref, string $detail): void {
		$found = self::cardAndBoard($ref);
		if ($found === null) {
			return;
		}
		list($card, $board) = $found;
		if ($card->get('bcd_archived_time') || $board->get('bbd_archived_time')) {
			return;
		}
		Boards::log((int)$board->key, (int)$card->key, null, self::VERB_RELEASED, array('detail' => $detail));

		$q = DbConnector::GetPreparedStatement(
			'SELECT COUNT(*) FROM bci_checklist_items bci JOIN bck_checklists bck ON bck.bck_checklist_id = bci.bci_bck_checklist_id
			  WHERE bck.bck_bcd_card_id = ? AND bci.bci_is_done = false');
		$q->execute(array((int)$card->key));
		$waiting = (int)$q->fetchColumn() > 0;

		$shipped = self::listWithRole((int)$board->key, BoardList::ROLE_SHIPPED);
		if ($waiting && $shipped !== null && (int)$card->get('bcd_bls_list_id') !== (int)$shipped->key) {
			BoardsCards::move($card, $board, $shipped, 0, null, null);
		} elseif (!$waiting && !Boards::flag($card->get('bcd_is_done'))) {
			$done = self::listWithRole((int)$board->key, BoardList::ROLE_DONE);
			if ($done !== null && (int)$card->get('bcd_bls_list_id') !== (int)$done->key) {
				BoardsCards::move($card, $board, $done, 0, null, null);
			} else {
				BoardsCards::update($card, $board, 0, array('is_done' => true));
			}
		}
	}

	/** The board's first live list with a role, or null. */
	public static function listWithRole(int $board_id, string $role): ?BoardList {
		$q = DbConnector::GetPreparedStatement(
			'SELECT bls_list_id FROM bls_lists WHERE bls_bbd_board_id = ? AND bls_role = ? AND bls_archived_time IS NULL ORDER BY bls_position, bls_list_id LIMIT 1');
		$q->execute(array($board_id, $role));
		$id = (int)$q->fetchColumn();
		return $id > 0 ? new BoardList($id, TRUE) : null;
	}

	// ------------------------------------------------------------------
	// What the card's changes mean
	// ------------------------------------------------------------------

	/** The done tick changed: the card's tickets hear finished or reopened. */
	public static function doneChanged(BoardCard $card, bool $is_done): void {
		if ($is_done) {
			Tracking::finished(self::TRACKER, (string)(int)$card->key);
		} else {
			Tracking::reopened(self::TRACKER, (string)(int)$card->key);
		}
	}

	/**
	 * The card went from a list with one role to a list with another. Into a
	 * "done" list ticks it; out of one, to a list that is not, unticks it.
	 */
	public static function applyListRole(BoardCard $card, Board $board, string $from_role, string $to_role, int $user_id): void {
		$is_done = Boards::flag($card->get('bcd_is_done'));
		if ($to_role === BoardList::ROLE_DONE && !$is_done) {
			BoardsCards::update($card, $board, $user_id, array('is_done' => true));
		} elseif ($from_role === BoardList::ROLE_DONE && $to_role !== BoardList::ROLE_DONE && $is_done) {
			BoardsCards::update($card, $board, $user_id, array('is_done' => false));
		}
	}

	/**
	 * The card left the board (archived or deleted). An unfinished card's
	 * tickets are let go; a finished card's stay when it is only archived.
	 */
	public static function cardGone(BoardCard $card, bool $deleted): void {
		if ($deleted || !Boards::flag($card->get('bcd_is_done'))) {
			Tracking::dropped(self::TRACKER, (string)(int)$card->key);
		}
	}

	/** A whole board was deleted: every ticket on its cards is let go. */
	public static function boardGone(int $board_id): void {
		$q = DbConnector::GetPreparedStatement(
			"SELECT DISTINCT trl.trl_tracker_ref FROM trl_tracking_links trl
			   JOIN bcd_cards bcd ON bcd.bcd_card_id::text = trl.trl_tracker_ref
			  WHERE trl.trl_tracker = ? AND bcd.bcd_bbd_board_id = ?");
		$q->execute(array(self::TRACKER, $board_id));
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $ref) {
			Tracking::dropped(self::TRACKER, (string)$ref);
		}
	}

	/** How many tickets a card is still following: what an archive or delete would let go. */
	public static function openTicketCount(int $card_id): int {
		$n = 0;
		foreach (Tracking::links_of(self::TRACKER, (string)$card_id) as $link) {
			if ($link->get('trl_state') === TrackingLink::STATE_OPEN) {
				$n++;
			}
		}
		return $n;
	}

	// ------------------------------------------------------------------
	// Tickets on a card
	// ------------------------------------------------------------------

	/**
	 * The card's tickets, each as its source describes it to this viewer:
	 * source, ref, kind (the source's name), state ('open' the viewer can read
	 * it, 'closed' they cannot or it is gone, 'away' the feature it came from
	 * is not on), title, url, words (how it stands, by its source), done,
	 * detail (what a release recorded).
	 */
	public static function tickets(int $card_id, $session): array {
		$out = array();
		foreach (Tracking::links_of(self::TRACKER, (string)$card_id) as $link) {
			$source = (string)$link->get('trl_source');
			$ref = (string)$link->get('trl_source_ref');
			$row = array(
				'source' => $source,
				'ref'    => $ref,
				'kind'   => Tracking::source_label($source),
				'state'  => 'away',
				'title'  => '',
				'url'    => '',
				'words'  => '',
				'done'   => $link->get('trl_state') === TrackingLink::STATE_DONE,
				'detail' => (string)$link->get('trl_detail'),
			);
			if (Tracking::has_source($source)) {
				$d = Tracking::describe($source, $ref, $session);
				if ($d === null) {
					$row['state'] = 'closed';
				} else {
					$row['state'] = 'open';
					$row['title'] = $d['title'];
					$row['url'] = $d['url'];
					$row['words'] = $d['state'];
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Put a ticket on a card, as a person who can read the ticket and edit the
	 * card's board. The caller has checked the board role.
	 *
	 * @throws BoardsRefusal
	 */
	public static function addTicket(BoardCard $card, Board $board, int $user_id, string $source, string $ref, $session): void {
		$d = Tracking::describe($source, $ref, $session);
		if ($d === null) {
			throw new BoardsRefusal('That item is not available to you.');
		}
		try {
			Tracking::link($source, $ref, self::TRACKER, (string)(int)$card->key, $user_id);
		} catch (TrackingException $e) {
			throw new BoardsRefusal($e->getMessage());
		}
		Boards::log((int)$board->key, (int)$card->key, $user_id, self::VERB_LINKED, array('title' => mb_substr($d['title'], 0, 255)));
		// A ticket added to a card that is already finished is finished too.
		if (Boards::flag($card->get('bcd_is_done'))) {
			Tracking::finished(self::TRACKER, (string)(int)$card->key);
		}
	}

	/**
	 * Take one ticket off a card. Its source hears it was let go.
	 *
	 * @throws BoardsRefusal when the ticket is not on this card
	 */
	public static function removeTicket(BoardCard $card, Board $board, int $user_id, string $source, string $ref): void {
		$link = Tracking::link_for($source, $ref);
		if ($link === null || $link->get('trl_tracker') !== self::TRACKER || (string)$link->get('trl_tracker_ref') !== (string)(int)$card->key) {
			throw new BoardsRefusal('That item is not on this card.');
		}
		Tracking::unlink($source, $ref);
		Boards::log((int)$board->key, (int)$card->key, $user_id, self::VERB_UNLINKED, array());
	}
}

/** A card, as core's Tracking reads it: declared in plugin.json (contracts.tracking_tracker). */
class BoardsCardTracker implements TrackingTracker {
	public function key(): string { return BoardsTracking::TRACKER; }
	public function label(): string { return 'Make a card'; }
	public function start(string $source, string $ref): string { return BoardsTracking::startUrl($source, $ref); }
	public function describe(string $ref, $session): ?array { return BoardsTracking::describe($ref, $session); }
	public function note(string $ref, string $text): void { BoardsTracking::note($ref, $text); }
	public function released(string $ref, string $detail): void { BoardsTracking::released($ref, $detail); }
}
