<?php
/**
 * FortressGate - the changes that make a Fortress fact weaker, and the owner's
 * proof each one needs (specs/fortress_new_material_anchors.md § 2, the proof
 * table; WP3, D6).
 *
 * Every sealed write checks the row as stored first and re-seals it after,
 * inside a sealed unit (FortressAnchorRows::atomically()). As the outermost
 * unit ends, still inside its transaction, the gate compares each row's first
 * fact in the unit with its last: one judgement per row, whatever writes and
 * re-seals ran between. A change the proof table names
 * needs the proof of the key the fact's seal names (G2); a change it does not
 * name (a raise, a reader taken off, a move among folders with the same
 * readers) needs none. Because the gate sits in the re-seal, every path that
 * writes a sealed row reaches it: the admin mailbox editor, the IMAP editor's
 * rename, Setup's owner, the folder-level flip, finishLower() and any path
 * written later (D6).
 *
 * The proof itself is a FortressProof for the action '<fact>.change' on the
 * one row, with the weakened fields' new values. A reader list is named as
 * everyone but the owner, by user id, sorted and comma-separated. A client offers it with
 * FortressProof::offer() before the write.
 *
 * Two changes are made loud rather than blocked: a Fortress folder trashed or
 * renamed without its owner's proof (G7), and a Fortress mailbox deleted
 * (Decided, Q1). Each is a security event (the vault audit log, the error log,
 * the site's error reporting) and a notice to the owner and the site's admins.
 *
 * LOG-ONLY. While FortressAnchor::ENFORCE is false nothing is refused.
 *
 * @version 1.1 - judged once per row as the outermost sealed unit ends (FortressAnchorRows::atomically());
 *   a raise that lists anyone but the owner, and a Fortress domain's relay sealing switched off, need
 *   the proof; a mailbox's notice names no address (reviewer2 T3, T10, T11)
 * @version 1.0
 */
class FortressGate {

	/** The signal a loud change raises (signals.json). */
	const SIGNAL = 'fortress.unproven_change';

	/** @var array<string, true> loud changes already raised in this request, by fact:id:kind */
	private static $raised = array();

	/**
	 * Judge one row: $before is the fact it stated when the outermost sealed
	 * unit first checked it, $after the fact it states as the unit ends, as
	 * FortressAnchorRows::fields() builds them. Called inside the unit's
	 * transaction, so a refusal rolls the whole unit back.
	 *
	 * @throws FortressAnchorRefused only once ENFORCE is on
	 */
	public static function assess(string $fact, int $row_id, array $before, array $after): void {
		list($values, $loud) = self::weakened($fact, $row_id, $before, $after);
		if ($fact === 'mailbox' && isset($loud['deleted'])) {
			// Q1: a Fortress mailbox's delete is always loud, proof or not.
			self::mailboxDeleted($row_id, $before);
			unset($loud['deleted']);
		}
		if (!$values && !$loud) {
			return;
		}
		$prover = self::prover($fact, $before);
		$change = FortressProof::change($prover, $fact . '.change', array(array($fact, $row_id)), $values + $loud);
		$outcome = FortressProof::spend($change, FortressProof::offeredFor($change));
		if ($outcome === FortressAnchor::OK) {
			return;
		}
		if ($loud) {
			// A trash or a rename without proof goes through, loudly (G7).
			self::loud($fact, $row_id, $prover, isset($loud['deleted']) ? 'unproven_trash' : 'unproven_rename',
				isset($loud['deleted'])
					? 'A Fortress folder was moved to the trash without its owner\'s approval.'
					: 'A Fortress folder was renamed without its owner\'s approval.');
		}
		if ($values && FortressAnchor::failed($fact, $row_id, $outcome, $prover)) {
			throw new FortressAnchorRefused('This change needs its owner\'s vault open on their device. Ask them to make it.');
		}
	}

	/**
	 * What a write weakened: [values a proof must name, loud-only values].
	 * Values are the weakened fields' new values, as text.
	 *
	 * @return array{0: array<string, string>, 1: array<string, string>}
	 */
	public static function weakened(string $fact, int $row_id, array $before, array $after): array {
		$values = array();
		$loud = array();
		switch ($fact) {
			case 'folder':
				if (($before['level'] ?? null) !== ProtectionLevel::FORTRESS) {
					// A raise starts with the owner alone (§ 2): anyone else it
					// lists was added, and needs the owner's proof (reviewer2 T3).
					if (($after['level'] ?? null) === ProtectionLevel::FORTRESS) {
						$readers = array_values(array_diff(self::ids($after['readers'] ?? array()), array((int)$after['owner'])));
						if ($readers) {
							$values['readers'] = self::others($readers, (int)$after['owner']);
						}
					}
					break;
				}
				if ((int)$after['owner'] !== (int)$before['owner']) {
					$values['owner'] = (string)(int)$after['owner'];
				}
				if (($after['level'] ?? null) !== ProtectionLevel::FORTRESS) {
					$values['level'] = (string)$after['level'];
				}
				// A new owner is the owner change, not an added reader.
				$readers = self::ids($after['readers'] ?? array());
				if (array_diff($readers, self::ids($before['readers'] ?? array()), array((int)$after['owner']))) {
					$values['readers'] = self::others($readers, (int)$after['owner']);
				}
				if (empty($before['deleted']) && !empty($after['deleted'])) {
					$loud['deleted'] = '1';
				}
				if ((string)$after['name'] !== (string)$before['name']) {
					$loud['name'] = (string)$after['name'];
				}
				break;

			case 'file':
				if (($before['level'] ?? null) !== ProtectionLevel::FORTRESS) {
					break;
				}
				if (($after['level'] ?? null) !== ProtectionLevel::FORTRESS) {
					$values['level'] = (string)$after['level'];
				}
				// Who can read it: its base (its Fortress folder's list and owner,
				// or its owner alone) and its own list. Any new name is a weakening;
				// a move among folders with the same readers, or fewer, is not (H3).
				$old = self::fileReaders($before);
				$new = self::fileReaders($after);
				if (array_diff($new, $old)) {
					$values['readers'] = self::others($new, (int)$after['owner']);
					if ((int)$after['folder'] !== (int)$before['folder']) {
						$values['folder'] = (string)(int)$after['folder'];
					}
				}
				break;

			case 'mailbox':
				if (self::mailboxLevel($before) !== ProtectionLevel::FORTRESS) {
					break;
				}
				if (empty($before['deleted']) && !empty($after['deleted'])) {
					// A delete is loud, whatever else went with it (Q1).
					$loud['deleted'] = '1';
					break;
				}
				if (self::ownerChanged($before, $after)) {
					$values['owner'] = (string)(int)$after['owner'];
				}
				if ((int)$after['domain'] !== (int)$before['domain'] || (string)$after['address'] !== (string)$before['address']) {
					$values['domain'] = (string)(int)$after['domain'];
					$values['address'] = (string)$after['address'];
				}
				if (self::mailboxLevel($after) !== ProtectionLevel::FORTRESS) {
					$values['level'] = (string)$after['level'];
				}
				break;

			case 'domain':
				if (($before['level'] ?? null) !== ProtectionLevel::FORTRESS) {
					break;
				}
				if (self::ownerChanged($before, $after)) {
					$values['owner'] = (string)(int)$after['owner'];
				}
				foreach (array('level', 'catch_all_mode', 'catch_all_address') as $f) {
					if ((string)$after[$f] !== (string)$before[$f]) {
						$values[$f] = (string)$after[$f];
					}
				}
				// Sealing at the relay switched off lets new mail cross the relay
				// readable: a lowering in all but name (reviewer2 T11).
				if (!empty($before['relay_seals_to_owner']) && empty($after['relay_seals_to_owner'])) {
					$values['relay_seals_to_owner'] = '0';
				}
				break;
		}
		return array($values, $loud);
	}

	/**
	 * A mailbox's or domain's owner changed in a way the owner must prove: from
	 * someone to anyone else, no one included (or "no one, then the attacker"
	 * would need no proof). A first owner, where there was none, is setup:
	 * there is no one whose vault could prove it.
	 */
	private static function ownerChanged(array $before, array $after): bool {
		return (int)$before['owner'] > 0 && (int)$after['owner'] !== (int)$before['owner'];
	}

	/** The user whose vault proves a change to this fact, from the fact as it stood (G2). */
	public static function prover(string $fact, array $before): int {
		if ($fact === 'file') {
			$folder = (int)($before['folder'] ?? 0);
			if ($folder > 0) {
				$row = FortressAnchorRows::row('folder', $folder);
				if ($row !== null && ProtectionLevel::normalize($row['fol_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
					return (int)$row['fol_usr_user_id'];
				}
			}
		}
		return (int)($before['owner'] ?? 0);
	}

	/** @return int[] the user ids of a sealed reader list ([[uid, key fingerprint], ...]), sorted */
	private static function ids($readers): array {
		$out = array();
		foreach ((array)$readers as $r) {
			$out[] = (int)(is_array($r) ? $r[0] : $r);
		}
		$out = array_values(array_unique($out));
		sort($out, SORT_NUMERIC);
		return $out;
	}

	/** A reader list as a proof names it: everyone but the owner, by id, sorted, comma-separated. */
	private static function others(array $ids, int $owner): string {
		return implode(',', array_values(array_diff($ids, array($owner))));
	}

	/** @return int[] everyone a Fortress file's fact lets read it, sorted */
	private static function fileReaders(array $f): array {
		$ids = array_merge(FortressAnchorRows::fileBaseReaders((int)$f['owner'], (int)$f['folder']), self::ids($f['readers'] ?? array()));
		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	/** A mailbox fact's effective level: its own, or its domain's as sealed. */
	private static function mailboxLevel(array $f): string {
		$level = (string)($f['level'] ?? '');
		if ($level !== 'inherits') {
			return $level;
		}
		$domain = FortressAnchorRows::row('domain', (int)($f['domain'] ?? 0));
		if ($domain === null) {
			return '';
		}
		return (string)FortressAnchorRows::fields('domain', (int)$f['domain'], function ($c) use ($domain) {
			return $domain[$c] ?? null;
		})['level'];
	}

	// ── Loud changes ─────────────────────────────────────────────────

	/**
	 * A Fortress mailbox stops answering (Q1): its soft delete here, its
	 * permanent delete from FortressAnchorRows::retire(). $f is the fact as it
	 * stood.
	 */
	public static function mailboxDeleted(int $row_id, array $f): void {
		if (!empty($f['deleted']) || self::mailboxLevel($f) !== ProtectionLevel::FORTRESS) {
			return;
		}
		// The notice goes to every admin (level 5 up), so it names no address
		// (reviewer2 T10); the vault audit log has the row.
		self::loud('mailbox', $row_id, (int)$f['owner'], 'mailbox_deleted',
			'A Fortress mailbox was deleted. Mail already stored stays sealed to its owner.');
	}

	/**
	 * A security event that never refuses: the error log, the vault audit log,
	 * the site's error reporting, and, once the write commits, a notice to the
	 * owner and the site's admins.
	 */
	public static function loud(string $fact, int $row_id, int $owner_user_id, string $kind, string $what): void {
		$once = $fact . ':' . $row_id . ':' . $kind;
		if (isset(self::$raised[$once])) {
			return;
		}
		self::$raised[$once] = true;
		error_log('[fortress-anchor] ' . $kind . ': ' . $fact . ' ' . $row_id . ' (goes through, loudly)');
		VaultAudit::anchorFailed($owner_user_id, $fact, $row_id, $kind, false);
		if (class_exists('ErrorReference')) {
			ErrorReference::logWarning(new \ErrorException('[fortress-anchor] ' . $kind . ' on ' . $fact . ' ' . $row_id . ': ' . $what,
				0, E_USER_WARNING, __FILE__, __LINE__));
		}
		FortressAnchor::onCommit(function () use ($owner_user_id, $what) {
			SignalBus::dispatch(self::SIGNAL, array(
				'what'       => $what,
				'recipients' => $owner_user_id > 0 ? array($owner_user_id) : array(),
				'link'       => '/profile/security',
			));
		});
	}

	/** Tests: forget the loud changes this request raised. */
	public static function forget(): void {
		self::$raised = array();
	}
}
?>
