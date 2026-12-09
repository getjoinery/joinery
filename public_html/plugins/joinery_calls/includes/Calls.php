<?php
/**
 * Calls — the rules of a browser call (specs/calls_plugin.md).
 *
 * The site does one job in a call: it hands the handshake from one browser to
 * the other. Audio and video then go straight between the browsers and never
 * reach it. A room is opened by a code in its link; a browser in a room is
 * named by a token it got when it joined. Neither is stored, only its hash.
 *
 * Every write here runs inside SystemBase::rule_checked_write(): the rules in
 * this class (the code, the token, the room's starter) are what admit it,
 * and a guest has no identity for the model check to read.
 *
 * @version 1.2 - budgetCaller(): a guest's check-ins are counted per person in the call
 * @version 1.1 - mayStart(); guestsMayJoin(): a guest is refused while joinery_calls_guests_may_join is off
 * @version 1.0
 */
class CallRefusal extends Exception {}

class Calls {

	/** Seconds since a browser's last poll within which it counts as present. */
	const PRESENT_SECONDS = 20;

	/** Open rooms one member may hold at once. */
	const MAX_OPEN_ROOMS = 5;

	/** Signals one sender may have waiting, unfetched, at once. */
	const MAX_WAITING_PER_SENDER = 100;

	/** Most signals one poll may carry. */
	const MAX_SIGNALS_PER_POLL = 200;

	/** The most people a call may hold, whatever the setting says. */
	const PEOPLE_CEILING = 6;

	/** How long a TURN credential lasts. */
	const TURN_CREDENTIAL_SECONDS = 7200;

	/** A room's last-active time is written at most this often. */
	const ROOM_TOUCH_SECONDS = 60;

	/** A signal nobody fetched in this long is pruned. */
	const SIGNAL_TTL_SECONDS = 300;

	// ------------------------------------------------------------------
	// Starting and ending
	// ------------------------------------------------------------------

	/** Whether this session's member may start a call: signed in, at joinery_calls_start_min_permission or above. */
	public static function mayStart(SessionControl $session): bool {
		if (!$session->is_logged_in()) {
			return false;
		}
		$needed = (int)Globalvars::get_instance()->get_setting('joinery_calls_start_min_permission');
		return Access::permits($needed, $session);
	}

	/** Whether someone who is not signed in may join a call (joinery_calls_guests_may_join). */
	public static function guestsMayJoin(): bool {
		return (bool)Globalvars::get_instance()->get_setting('joinery_calls_guests_may_join');
	}

	/**
	 * Start a room for a signed-in member. Returns the room's id and its
	 * link; the link is shown once and never again.
	 *
	 * @return array{room_id:int,code:string,url:string}
	 */
	public static function start(int $user_id, int $permission): array {
		if ($user_id <= 0) {
			throw new CallRefusal('Sign in to start a call.');
		}
		$needed = (int)Globalvars::get_instance()->get_setting('joinery_calls_start_min_permission');
		if ($permission < $needed) {
			throw new CallRefusal('Your account cannot start calls on this site.');
		}
		if (count(self::openRoomsOf($user_id)) >= self::MAX_OPEN_ROOMS) {
			throw new CallRefusal('You already have ' . self::MAX_OPEN_ROOMS . ' calls open. End one before starting another.');
		}

		$code = self::newSecret();
		$room = new CallRoom(NULL);
		$room->set('clr_code_hash', self::hash($code));
		$room->set('clr_usr_user_id', $user_id);
		SystemBase::rule_checked_write(function () use ($room) { $room->save(); });

		return array(
			'room_id' => (int)$room->key,
			'code'    => $code,
			'url'     => self::link($code),
		);
	}

	/**
	 * End a room the member started. Everyone in it is told on their next
	 * poll, and the link stops working.
	 */
	public static function end(int $user_id, int $room_id): void {
		$room = new CallRoom($room_id, TRUE);
		if (!$room->key || (int)$room->get('clr_usr_user_id') !== $user_id || $user_id <= 0) {
			throw new CallRefusal('That call is not one you started.');
		}
		if ($room->get('clr_ended_time')) {
			return;
		}
		$room->set('clr_ended_time', gmdate('Y-m-d H:i:s'));
		SystemBase::rule_checked_write(function () use ($room) { $room->save(); });
	}

	/**
	 * The member's rooms that are still open (not ended, not idle past the
	 * limit), newest first, each with how many people are in it now. No link:
	 * it was shown once, when the call started.
	 *
	 * @return array<int,array{room_id:int,started:string,people:int}>
	 */
	public static function openRoomsOf(int $user_id): array {
		$rooms = new MultiCallRoom(
			array('user_id' => $user_id, 'open' => true, 'active_since' => self::idleCutoff()),
			array('clr_call_room_id' => 'DESC'));
		$out = array();
		foreach ($rooms as $room) {
			$out[] = array(
				'room_id' => (int)$room->key,
				'started' => (string)$room->get('clr_create_time'),
				'people'  => count(self::presentIn((int)$room->key)),
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Joining
	// ------------------------------------------------------------------

	/**
	 * Join the room a link's code opens. A member joins under their own
	 * name; a guest gives one, and is refused while guests may not join.
	 *
	 * @return array{participant_id:int,token:string,room_id:int,starter:bool,ice_servers:array,people:array,max_people:int}
	 */
	public static function join(string $code, string $name, int $user_id): array {
		$room = self::roomForCode($code);
		if ($room === null) {
			throw new CallRefusal('This call link does not work. It may have ended, or the link may be incomplete.');
		}
		if ($user_id <= 0 && !self::guestsMayJoin()) {
			throw new CallRefusal('Calls on this site are for its members. Sign in to join.');
		}

		if ($user_id > 0) {
			$user = new User($user_id, TRUE);
			$name = $user->key ? (string)$user->display_name() : $name;
		}
		$name = self::cleanName($name);
		if ($name === '') {
			throw new CallRefusal('Type the name the others will see.');
		}

		$max = self::maxPeople();
		if (count(self::presentIn((int)$room->key)) >= $max) {
			throw new CallRefusal('This call is full (' . $max . ' people).');
		}

		$token = self::newSecret();
		$participant = new CallParticipant(NULL);
		$participant->set('clp_clr_call_room_id', (int)$room->key);
		$participant->set('clp_token_hash', self::hash($token));
		$participant->set('clp_usr_user_id', $user_id > 0 ? $user_id : NULL);
		$participant->set('clp_name', $name);
		$now = gmdate('Y-m-d H:i:s');
		$room->set('clr_last_active_time', $now);
		SystemBase::rule_checked_write(function () use ($participant, $room) {
			$participant->save();
			$room->save();
		});

		return array(
			'participant_id' => (int)$participant->key,
			'token'          => $token,
			'room_id'        => (int)$room->key,
			'starter'        => $user_id > 0 && (int)$room->get('clr_usr_user_id') === $user_id,
			'ice_servers'    => self::iceServers(),
			'people'         => self::presentIn((int)$room->key, (int)$participant->key),
			'max_people'     => $max,
		);
	}

	// ------------------------------------------------------------------
	// Polling: the handshake's post office
	// ------------------------------------------------------------------

	/**
	 * One poll from a browser in a call: store the signals it sends, mark it
	 * seen, and hand it who is here and the signals waiting for it (which
	 * are then deleted). With $leave, mark it gone instead.
	 *
	 * The sender of every signal is the participant the token names, never
	 * a value from the request.
	 *
	 * @param array $outgoing list of ['to' => id, 'kind' => ..., 'payload' => string]
	 * `left` names the participants who left on purpose: a browser closes
	 * its connection to one of those. Someone merely not seen lately keeps
	 * their connection (presentIn()).
	 *
	 * @return array{ended:bool,you:int,people:array,left:int[],signals:array,refused:array}
	 */
	public static function poll(string $token, array $outgoing, bool $leave): array {
		$me = self::participantForToken($token);
		if ($me === null) {
			throw new CallRefusal('This browser is not in the call. Join again.');
		}
		$room = new CallRoom((int)$me->get('clp_clr_call_room_id'), TRUE);
		$my_id = (int)$me->key;
		$room_id = (int)$room->key;

		if (!$room->key || $room->get('clr_ended_time')) {
			return array('ended' => true, 'you' => $my_id, 'people' => array(), 'left' => array(), 'signals' => array(), 'refused' => array());
		}

		$now = gmdate('Y-m-d H:i:s');
		if ($leave) {
			$me->set('clp_left_time', $now);
			SystemBase::rule_checked_write(function () use ($me) { $me->save(); });
			return array('ended' => false, 'you' => $my_id, 'people' => array(), 'left' => array(), 'signals' => array(), 'refused' => array());
		}

		// Everyone who ever joined this room, read once: who may be sent a
		// signal, who is present, and who left on purpose.
		$roster = self::roster($room_id, $my_id);

		// Store what this browser sends. Each signal is checked on its own:
		// one bad one does not cost the others.
		$refused = array();
		$to_store = array();
		if ($outgoing) {
			$members = $roster['members'];
			$waiting = (new MultiCallSignal(array('from_id' => $my_id)))->count_all();
			foreach (array_slice(array_values($outgoing), 0, self::MAX_SIGNALS_PER_POLL) as $i => $signal) {
				$reason = self::signalRefusal($signal, $members, $my_id, $waiting + count($to_store));
				if ($reason !== null) {
					$refused[] = array('index' => $i, 'reason' => $reason);
					continue;
				}
				$row = new CallSignal(NULL);
				$row->set('cls_clr_call_room_id', $room_id);
				$row->set('cls_from_clp_id', $my_id);
				$row->set('cls_to_clp_id', (int)$signal['to']);
				$row->set('cls_kind', (string)$signal['kind']);
				$row->set('cls_payload', (string)$signal['payload']);
				$to_store[] = $row;
			}
		}

		// Seen now; back if it had been away. The room's last-active time is
		// written at most once a minute.
		$me->set('clp_last_seen_time', $now);
		$touch_room = strtotime((string)$room->get('clr_last_active_time') . ' UTC') < time() - self::ROOM_TOUCH_SECONDS;
		if ($touch_room) {
			$room->set('clr_last_active_time', $now);
		}

		// What is waiting for this browser, oldest first; fetched means gone.
		$waiting_for_me = new MultiCallSignal(array('to_id' => $my_id), array('cls_call_signal_id' => 'ASC'), self::MAX_SIGNALS_PER_POLL);
		$signals = array();
		$fetched = array();
		foreach ($waiting_for_me as $row) {
			$signals[] = array(
				'from'    => (int)$row->get('cls_from_clp_id'),
				'kind'    => (string)$row->get('cls_kind'),
				'payload' => (string)$row->get('cls_payload'),
			);
			$fetched[] = $row;
		}

		SystemBase::rule_checked_write(function () use ($me, $room, $touch_room, $to_store, $fetched) {
			$me->save();
			if ($touch_room) {
				$room->save();
			}
			foreach ($to_store as $row) {
				$row->save();
			}
			foreach ($fetched as $row) {
				$row->permanent_delete();
			}
		});

		return array(
			'ended'   => false,
			'you'     => $my_id,
			'people'  => $roster['present'],
			'left'    => $roster['left'],
			'signals' => $signals,
			'refused' => $refused,
		);
	}

	/**
	 * Why one outgoing signal is refused, or null when it is fine.
	 *
	 * @param array<int,bool> $members ids of the room's participants not gone
	 */
	public static function signalRefusal($signal, array $members, int $my_id, int $already_waiting): ?string {
		if (!is_array($signal)) {
			return 'not a signal';
		}
		$kind = $signal['kind'] ?? null;
		if (!is_string($kind) || !in_array($kind, CallSignal::KINDS, true)) {
			return 'unknown kind';
		}
		$to = $signal['to'] ?? null;
		if (!is_numeric($to) || (int)$to === $my_id || !isset($members[(int)$to])) {
			return 'recipient not in the call';
		}
		$payload = $signal['payload'] ?? null;
		if (!is_string($payload) || $payload === '') {
			return 'empty payload';
		}
		if (strlen($payload) > CallSignal::MAX_PAYLOAD_BYTES) {
			return 'payload over ' . CallSignal::MAX_PAYLOAD_BYTES . ' bytes';
		}
		if ($already_waiting >= self::MAX_WAITING_PER_SENDER) {
			return 'too many signals waiting';
		}
		return null;
	}

	/**
	 * Who is in the room now: seen in the last PRESENT_SECONDS and not gone.
	 * This is what the page shows and what "full" counts; it never closes a
	 * connection (the browsers decide that from the connection itself).
	 *
	 * @return array<int,array{id:int,name:string,you:bool}>
	 */
	public static function presentIn(int $room_id, int $my_id = 0): array {
		return self::roster($room_id, $my_id)['present'];
	}

	/**
	 * One read of a room's participants: who is present (presentIn()), who
	 * has not left (may be sent a signal), and who left on purpose.
	 *
	 * The caller counts as present: it is polling now, and its own seen
	 * time is written after this read.
	 *
	 * @return array{present:array,members:array<int,bool>,left:int[]}
	 */
	public static function roster(int $room_id, int $my_id = 0): array {
		$cutoff = strtotime(LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-' . self::PRESENT_SECONDS . ' seconds', 'Y-m-d H:i:s') . ' UTC');
		$out = array('present' => array(), 'members' => array(), 'left' => array());
		$people = new MultiCallParticipant(array('room_id' => $room_id), array('clp_call_participant_id' => 'ASC'));
		foreach ($people as $p) {
			$id = (int)$p->key;
			if ($p->get('clp_left_time')) {
				$out['left'][] = $id;
				continue;
			}
			$out['members'][$id] = true;
			$seen = strtotime((string)$p->get('clp_last_seen_time') . ' UTC');
			if ($id === $my_id || $seen >= $cutoff) {
				$out['present'][] = array(
					'id'   => $id,
					'name' => (string)$p->get('clp_name'),
					'you'  => $id === $my_id,
				);
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// STUN and TURN
	// ------------------------------------------------------------------

	/**
	 * The list a browser's RTCPeerConnection is given: the STUN servers, and
	 * the operator's TURN relay with a credential good for two hours when
	 * one is set. Only lines of the expected shape are handed out.
	 */
	public static function iceServers(?int $now = null): array {
		$settings = Globalvars::get_instance();
		$servers = array();
		$stun = self::iceLines((string)$settings->get_setting('joinery_calls_stun_urls'), array('stun'));
		if ($stun) {
			$servers[] = array('urls' => $stun);
		}
		$turn = self::iceLines((string)$settings->get_setting('joinery_calls_turn_urls'), array('turn', 'turns'));
		$secret = (string)$settings->get_setting('joinery_calls_turn_secret');
		if ($turn && $secret !== '') {
			$credential = self::turnCredential($secret, $now ?? time());
			$servers[] = array('urls' => $turn) + $credential;
		}
		return $servers;
	}

	/**
	 * coturn's use-auth-secret credential: the user name is the expiry time,
	 * the password base64(HMAC-SHA1(secret, user name)).
	 *
	 * @return array{username:string,credential:string}
	 */
	public static function turnCredential(string $secret, int $now): array {
		$username = (string)($now + self::TURN_CREDENTIAL_SECONDS);
		return array(
			'username'   => $username,
			'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true)),
		);
	}

	/**
	 * The lines of a STUN or TURN box that have the expected shape: a scheme
	 * from $schemes, a host name or bracketed IPv6 address, an optional
	 * port, and for TURN an optional transport. Anything else is dropped.
	 *
	 * @return string[]
	 */
	public static function iceLines(string $text, array $schemes): array {
		$out = array();
		foreach (preg_split('/\r?\n/', $text) as $line) {
			$line = trim($line);
			if ($line !== '' && self::isIceLine($line, $schemes)) {
				$out[] = $line;
			}
		}
		return $out;
	}

	public static function isIceLine(string $line, array $schemes): bool {
		if (!preg_match('/^([a-z]+):(\[[0-9a-fA-F:]+\]|[A-Za-z0-9.-]+)(:([0-9]{1,5}))?(\?transport=(udp|tcp))?$/', $line, $m)) {
			return false;
		}
		if (!in_array($m[1], $schemes, true)) {
			return false;
		}
		if (!empty($m[5]) && $m[1] === 'stun') {
			return false;
		}
		if (isset($m[4]) && $m[4] !== '' && ((int)$m[4] < 1 || (int)$m[4] > 65535)) {
			return false;
		}
		return true;
	}

	// ------------------------------------------------------------------
	// Small pieces
	// ------------------------------------------------------------------

	public static function maxPeople(): int {
		$n = (int)Globalvars::get_instance()->get_setting('joinery_calls_max_people');
		return max(2, min(self::PEOPLE_CEILING, $n ?: 4));
	}

	public static function idleHours(): int {
		$n = (int)Globalvars::get_instance()->get_setting('joinery_calls_idle_hours');
		return $n > 0 ? $n : 24;
	}

	/** Rooms last active before this are idle past the limit. */
	public static function idleCutoff(): string {
		return LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-' . self::idleHours() . ' hours', 'Y-m-d H:i:s');
	}

	/** The page's address with the code after '#', which no browser sends to a server. */
	public static function link(string $code): string {
		return PluginAreas::pagePath('joinery_calls', 'call', 'call', array(), true) . '#' . $code;
	}

	/** 128 random bits, URL-safe. */
	public static function newSecret(): string {
		return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
	}

	public static function hash(string $secret): string {
		return hash('sha256', $secret);
	}

	/** A guest's name: printable, single-line, at most 60 characters. */
	public static function cleanName(string $name): string {
		$name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '';
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		return mb_substr($name, 0, 60);
	}

	/** The open, not idle room a code opens, or null. */
	public static function roomForCode(string $code): ?CallRoom {
		if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $code)) {
			return null;
		}
		$rooms = new MultiCallRoom(array('code_hash' => self::hash($code), 'open' => true, 'active_since' => self::idleCutoff()));
		foreach ($rooms as $room) {
			return $room;
		}
		return null;
	}

	/**
	 * Who a guest's check-in comes from, for its request budget
	 * (ApiLogicEndpoint::guestBudget(), 'per'): the person a live token
	 * names, so each person in a call is counted on their own and guests
	 * sharing one address do not share one count. Null for a token that names
	 * no one, which stays on the address count.
	 */
	public static function budgetCaller(array $input): ?string {
		$me = self::participantForToken((string)($input['token'] ?? ''));
		return $me === null ? null : 'participant:' . (int)$me->key;
	}

	/** The participant a token names, if it has not left. */
	public static function participantForToken(string $token): ?CallParticipant {
		if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) {
			return null;
		}
		$found = new MultiCallParticipant(array('token_hash' => self::hash($token), 'not_left' => true));
		foreach ($found as $p) {
			return $p;
		}
		return null;
	}

	// ------------------------------------------------------------------
	// Cleanup (tasks/PruneCalls.php)
	// ------------------------------------------------------------------

	/**
	 * Delete rooms that ended or went idle past the limit (their people and
	 * signals go with them), and signals nobody fetched in five minutes.
	 *
	 * @return array{rooms:int,signals:int}
	 */
	public static function prune(): array {
		$rooms = 0;
		foreach (new MultiCallRoom(array('ended' => true)) as $room) {
			$room->permanent_delete();
			$rooms++;
		}
		foreach (new MultiCallRoom(array('idle_before' => self::idleCutoff())) as $room) {
			$room->permanent_delete();
			$rooms++;
		}
		$signals = 0;
		$cutoff = LibraryFunctions::time_shift(gmdate('Y-m-d H:i:s'), '-' . self::SIGNAL_TTL_SECONDS . ' seconds', 'Y-m-d H:i:s');
		foreach (new MultiCallSignal(array('created_before' => $cutoff)) as $signal) {
			$signal->permanent_delete();
			$signals++;
		}
		return array('rooms' => $rooms, 'signals' => $signals);
	}
}
