<?php
/**
 * SignLog - a request's event log, and the hash chain that holds it.
 *
 * Each entry's hash is the SHA-256 of the previous entry's hash and this
 * entry's request id, signer id, kind, time, address, browser and detail,
 * joined by line breaks, each exactly as its column reads back. The first
 * entry's previous hash is 64 zeros. Appends for one request are serialized
 * by locking the request's row.
 *
 * What the chain is worth: it catches a row edited or removed from the middle
 * by hand. verify() alone cannot see rows cut off the end, so the last hash at
 * the moment everyone had signed is kept on the request (and printed on the
 * certificate), and verify() compares the two. It does not stop whoever runs
 * the site, who holds the table; the evidence there is the finished copy each
 * party received.
 *
 * What an administrator does from inside another admin's account (Log in as
 * user) names them beside the account: administrator and administrator_id.
 *
 * @version 1.1.0 - names the administrator really there
 * @version 1.0.0
 */
class SignLog {

	const FIRST = '0000000000000000000000000000000000000000000000000000000000000000';
	/** copy_downloaded stops being logged after this many per signer. */
	const MAX_DOWNLOADS_LOGGED = 20;

	/**
	 * Append an entry. The caller is inside whatever rule admits the write (an
	 * admin's session, a signer's checked link, the task).
	 *
	 * @param array<string,scalar|null> $detail small facts; stored with keys sorted and every value a string
	 * @param bool $from_request true for a person's act: the caller's address and browser are recorded
	 */
	public static function append(int $request_id, ?int $signer_id, string $kind, array $detail = array(), bool $from_request = true): SignEvent {
		$facts = array();
		$account = $from_request ? (int)($detail['user_id'] ?? 0) : 0;
		$person = Access::person($account);
		if ($person !== $account) {
			$detail += array('administrator' => SignPeople::name($person), 'administrator_id' => $person);
		}
		foreach ($detail as $key => $value) {
			if ($value === null) continue;
			$facts[(string)$key] = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
		}
		ksort($facts, SORT_STRING);
		$json = json_encode((object)$facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		$ip = $from_request ? Sign::ip() : '';
		$agent = $from_request ? Sign::agent() : '';

		return DbConnector::transaction(function ($db) use ($request_id, $signer_id, $kind, $json, $ip, $agent) {
			$lock = $db->prepare('SELECT snr_sign_request_id FROM snr_sign_requests WHERE snr_sign_request_id = ? FOR UPDATE');
			$lock->execute(array($request_id));
			if ($lock->fetchColumn() === false) throw new SignRefusal('That request does not exist.');

			$last = $db->prepare('SELECT sne_hash FROM sne_sign_events WHERE sne_snr_sign_request_id = ? ORDER BY sne_sign_event_id DESC LIMIT 1');
			$last->execute(array($request_id));
			$prev = $last->fetchColumn();
			if ($prev === false) $prev = self::FIRST;

			$time = gmdate('Y-m-d H:i:s');
			$event = new SignEvent(NULL);
			$event->set('sne_snr_sign_request_id', $request_id);
			if ($signer_id) $event->set('sne_sns_sign_signer_id', $signer_id);
			$event->set('sne_kind', $kind);
			$event->set('sne_time', $time);
			$event->set('sne_ip', $ip);
			$event->set('sne_agent', $agent);
			$event->set('sne_detail', $json);
			$event->set('sne_prev_hash', (string)$prev);
			$event->set('sne_hash', self::hash((string)$prev, $request_id, $signer_id ?: null, $kind, $time, $ip, $agent, $json));
			$event->save();
			return $event;
		});
	}

	/** One entry's hash, from the previous one and its own columns as text. */
	public static function hash(string $prev, int $request_id, ?int $signer_id, string $kind, string $time, string $ip, string $agent, string $detail): string {
		return hash('sha256', implode("\n", array($prev, (string)$request_id, $signer_id === null ? '' : (string)$signer_id,
			$kind, $time, $ip, $agent, $detail)));
	}

	/** How many entries of one kind a request has, for one signer when given. */
	public static function count(int $request_id, string $kind, ?int $signer_id = null): int {
		$sql = 'SELECT COUNT(*) FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = ?';
		$args = array($request_id, $kind);
		if ($signer_id !== null) {
			$sql .= ' AND sne_sns_sign_signer_id = ?';
			$args[] = $signer_id;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
		$q->execute($args);
		return (int)$q->fetchColumn();
	}

	/** The request's last hash, or FIRST when it has no entry. */
	public static function lastHash(int $request_id): string {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT sne_hash FROM sne_sign_events WHERE sne_snr_sign_request_id = ? ORDER BY sne_sign_event_id DESC LIMIT 1');
		$q->execute(array($request_id));
		$hash = $q->fetchColumn();
		return $hash === false ? self::FIRST : (string)$hash;
	}

	/**
	 * Recompute the chain.
	 *
	 * @return array{ok:bool, entries:int, last_hash:string, bad_event_id:?int, problem:?string}
	 *   problem is in plain words; bad_event_id names the first entry that does not fit
	 */
	public static function verify(SignRequest $request): array {
		$request_id = (int)$request->key;
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM sne_sign_events WHERE sne_snr_sign_request_id = ? ORDER BY sne_sign_event_id ASC');
		$q->execute(array($request_id));
		$prev = self::FIRST;
		$entries = 0;
		$stored = (string)$request->get('snr_all_signed_hash');
		$found_all_signed = false;
		$out = array('ok' => true, 'entries' => 0, 'last_hash' => self::FIRST, 'bad_event_id' => null, 'problem' => null);
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			$entries++;
			$signer_id = $row['sne_sns_sign_signer_id'] === null ? null : (int)$row['sne_sns_sign_signer_id'];
			$expected = self::hash($prev, (int)$row['sne_snr_sign_request_id'], $signer_id, (string)$row['sne_kind'],
				(string)$row['sne_time'], (string)$row['sne_ip'], (string)$row['sne_agent'], (string)$row['sne_detail']);
			if ((string)$row['sne_prev_hash'] !== $prev) {
				$out['ok'] = false;
				$out['bad_event_id'] = (int)$row['sne_sign_event_id'];
				$out['problem'] = 'Entry ' . $entries . ' (' . $row['sne_kind'] . ', ' . $row['sne_time'] . ') does not follow the entry before it: an entry was removed, added or moved.';
				break;
			}
			if (!hash_equals($expected, (string)$row['sne_hash'])) {
				$out['ok'] = false;
				$out['bad_event_id'] = (int)$row['sne_sign_event_id'];
				$out['problem'] = 'Entry ' . $entries . ' (' . $row['sne_kind'] . ', ' . $row['sne_time'] . ') was changed after it was written.';
				break;
			}
			if ($stored !== '' && $row['sne_kind'] === 'all_signed' && hash_equals($stored, (string)$row['sne_hash'])) {
				$found_all_signed = true;
			}
			$prev = (string)$row['sne_hash'];
		}
		$out['entries'] = $entries;
		$out['last_hash'] = $prev;
		if ($out['ok'] && $stored !== '' && !$found_all_signed) {
			$out['ok'] = false;
			$out['problem'] = 'The log no longer holds the entry recorded when everyone had signed: entries were removed from its end.';
		}
		return $out;
	}
}
