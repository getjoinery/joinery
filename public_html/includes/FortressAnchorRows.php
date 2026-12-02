<?php
/**
 * FortressAnchorRows — the Fortress facts as the database holds them
 * (specs/fortress_new_material_anchors.md; FortressAnchor seals and checks).
 *
 * For each fact type this builds the fact from its row (and the rows it names:
 * a mailbox's single owner, that owner's key), checks it, and writes a new
 * seal after a change.
 *
 * A WRITE NEVER LAUNDERS A HAND EDIT. Before a sealed row is changed, its
 * current state is checked; a row someone edited by hand fails there, before
 * an honest save could seal over it. The same holds for every fact that names
 * a key (a mailbox names its owner's mail key): when the key changes, those
 * facts are checked against the old key first, then re-sealed to the new one.
 *
 * @version 1.9 - the proof gate (FortressGate): each row's first fact in the outermost sealed unit
 *   (atomically()) is judged against its last as the unit ends, still inside its transaction
 *   (reviewer2 T1, T6, T8); provingOwner() names whose vault proves a change; a Fortress mailbox's
 *   permanent delete is loud; a store that cannot say whether a file is listed refuses once
 *   enforcing (T2); a folder below Fortress keeps no list once enforcing (T3)
 * @version 1.8 - reviewer2 R1-R5, R7, R8: a failing copy answers from the stored row that passed; a
 *   pre-write check reports readers the lists lack; no JSON cast in SQL; sealed writes run behind a
 *   savepoint inside a caller's transaction (atomically()); address removals wait for the commit;
 *   feedWrite(); an unchanged re-seal keeps its seal
 * @version 1.7 - the Fortress address set kept on every mailbox and domain re-seal (syncAddresses()),
 *   asked by the router (addressListed())
 * @version 1.6 - bulkWrite(), retire(), factForTable(), idsWhere(): writes that skip the models (D5)
 * @version 1.5 - the Fortress file fact: only Fortress or listed files carry it (applies()), the
 *   Fortress file set kept on every Fortress seal, a seal retired when a file stops carrying one
 * @version 1.4 - the folder fact, its reader list kept as the app leaves it while log-only
 *   (refreshList()); a Drive vault's dependents
 * @version 1.3 - verifyModel() checks a model with unsaved values as stored; the rows a fact reads
 *   are looked up once a minute; the owner for the audit row is found only on a failure
 * @version 1.2 - the mailbox and domain facts; a mail vault's dependents (its owner's mailboxes and
 *   domains), also for a vault not yet saved (dependentsOfRow())
 * @version 1.1 - reviewer2 L1-L4: store errors are logged, not thrown, while log-only; a
 *   re-seal always runs in a transaction; entries settle right after the outermost commit
 * @version 1.0
 */
class FortressAnchorRefused extends RuntimeException {}

class FortressAnchorRows {

	/** @var array<string, int> when verify() last found a row good, by fact:id:counter:seal:fields */
	private static $verified = array();

	/**
	 * @var array<string, array> the fact each row stated when the outermost
	 * sealed unit first checked it, by fact:id: what the unit's end judges its
	 * last state against (FortressGate). Only a row that checked is kept; a
	 * later failed check drops it.
	 */
	private static $before = array();

	/** How deep in sealed units (atomically()) this request is; the gate judges when the outermost ends. */
	private static $depth = 0;

	// ── Building a fact ──────────────────────────────────────────────

	/**
	 * The fact a row states. $col reads a column of the row (from a loaded
	 * model or a fetched array).
	 */
	public static function fields(string $fact, int $row_id, callable $col): array {
		switch ($fact) {
			case 'vault':
				$public = (string)$col('uev_public_key');
				$pending_gen = $col('uev_pending_key_generation');
				$pending_key = (string)$col('uev_pending_public_key');
				return array(
					'user'               => (int)$col('uev_usr_user_id'),
					'scope'              => (string)$col('uev_scope'),
					'custody'            => (string)$col('uev_custody'),
					'generation'         => (int)$col('uev_key_generation'),
					'public_key'         => $public === '' ? FortressAnchor::NOT_YET_KEYED : $public,
					'pending_generation' => $pending_gen === null ? null : (int)$pending_gen,
					'pending_key'        => $pending_key === '' ? null : $pending_key,
				);

			case 'mailbox':
				// The level is the mailbox's own, or "inherits": the domain's
				// sealed row supplies it, so a domain level change re-seals no
				// mailbox (G6). The owner is the single member, read from the
				// grants as the router reads it (singleOwnerUserId()).
				$level = strtolower(trim((string)$col('iea_security_level')));
				$owner = self::singleMember($row_id);
				return array(
					'domain'        => (int)$col('iea_ied_inbound_email_domain_id'),
					'address'       => strtolower(trim((string)$col('iea_alias'))),
					'enabled'       => self::flag($col('iea_is_enabled')),
					'deleted'       => trim((string)$col('iea_delete_time')) !== '',
					'level'         => $level === '' ? 'inherits' : $level,
					'owner'         => $owner,
					'owner_key'     => $owner > 0 ? self::mailKeyFingerprint($owner) : null,
					'delivery_mode' => (string)$col('iea_delivery_mode'),
					'destinations'  => trim((string)$col('iea_destinations')),
				);

			case 'domain':
				// The level as its readers compute it (L9): a 'fortress' row with
				// no ied_level_set_time reads as Private everywhere, so that is
				// what is sealed (InboundEmailDomain::security_level(),
				// InboundEmailAlias::effectiveLevelSql()).
				$level = strtolower(trim((string)$col('ied_security_level')));
				if ($level === 'fortress' && trim((string)$col('ied_level_set_time')) === '') {
					$level = 'private';
				}
				$owner = (int)$col('ied_owner_usr_user_id');
				return array(
					'name'                 => strtolower(trim((string)$col('ied_domain'))),
					'enabled'              => self::flag($col('ied_is_enabled')),
					'level'                => $level,
					'owner'                => $owner > 0 ? $owner : 0,
					'owner_key'            => $owner > 0 ? self::mailKeyFingerprint($owner) : null,
					'catch_all_mode'       => (string)$col('ied_catch_all_mode'),
					'catch_all_address'    => trim((string)$col('ied_catch_all_address')),
					'reject_unmatched'     => self::flag($col('ied_reject_unmatched')),
					'relay_seals_to_owner' => self::flag($col('ied_relay_seals_to_owner')),
				);

			case 'folder':
				// Every folder is sealed whatever its level (F1). A Fortress
				// folder's seal also names its owner's Drive key and its listed
				// readers, each with their Drive key (H5, F2).
				$level = ProtectionLevel::normalize($col('fol_protection_level'));
				$fortress = $level === ProtectionLevel::FORTRESS;
				$owner = (int)$col('fol_usr_user_id');
				return array(
					'name'      => (string)$col('fol_name'),
					'deleted'   => trim((string)$col('fol_delete_time')) !== '',
					'level'     => $level,
					'owner'     => $owner,
					'owner_key' => $fortress ? self::driveKeyFingerprint($owner) : null,
					'readers'   => $fortress ? self::readersWithKeys(self::listedReaders($col('fol_fortress_readers'))) : null,
				);

			case 'file':
				// Only Fortress files carry this fact (applies()). Its readers are
				// its own list: those beyond its folder's sealed list, or beyond
				// its owner alone in a folder below Fortress.
				return array(
					'owner'   => (int)$col('fil_usr_user_id'),
					'folder'  => (int)$col('fil_fol_folder_id'),
					'level'   => ProtectionLevel::normalize($col('fil_protection_level')),
					'readers' => self::readersWithKeys(self::listedReaders($col('fil_fortress_readers'))),
				);
		}
		throw new InvalidArgumentException('FortressAnchorRows: no row builder for the ' . $fact . ' fact yet.');
	}

	/**
	 * A stored boolean as a boolean. The driver hands back true/false, a model
	 * may hold 't'/'f' or '1'/'0'; encode() keeps a string as a string (L14d).
	 */
	private static function flag($v): bool {
		return $v === true || $v === 1 || $v === 't' || $v === 'true' || $v === '1';
	}

	/**
	 * @var array<string, array{0:int, 1:mixed}> the other rows a fact reads
	 * (a mailbox's members, an owner's key), by what was asked: kept as long
	 * as a check result is, and forgotten on every write.
	 */
	private static $lookups = array();

	private static function lookup(string $what, callable $read) {
		if (isset(self::$lookups[$what]) && self::$lookups[$what][0] > time() - FortressAnchor::MEMO_SECONDS) {
			return self::$lookups[$what][1];
		}
		$value = $read();
		self::$lookups[$what] = array(time(), $value);
		return $value;
	}

	/** A mailbox's single member, or 0 when it has none or several (InboundEmailMessage::singleOwnerUserId()). */
	private static function singleMember(int $alias_id): int {
		return self::lookup('member:' . $alias_id, function () use ($alias_id) {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT ieg_usr_user_id FROM ieg_inbound_email_mailbox_grants WHERE ieg_iea_inbound_email_alias_id = ?');
			$q->execute(array($alias_id));
			$ids = $q->fetchAll(PDO::FETCH_COLUMN);
			return count($ids) === 1 ? (int)$ids[0] : 0;
		});
	}

	/** The fingerprint of a user's `mail` vault key, or "no vault yet". */
	private static function mailKeyFingerprint(int $user_id): string {
		return self::lookup('mailkey:' . $user_id, function () use ($user_id) {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT uev_public_key FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ? AND uev_scope = 'mail'");
			$q->execute(array($user_id));
			$key = $q->fetchColumn();
			return FortressAnchor::fingerprint($key === false ? null : (string)$key);
		});
	}

	/** The fingerprint of a user's `drive` vault key, or "no vault yet". */
	private static function driveKeyFingerprint(int $user_id): string {
		return self::lookup('drivekey:' . $user_id, function () use ($user_id) {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				"SELECT uev_public_key FROM uev_user_encryption_vaults WHERE uev_usr_user_id = ? AND uev_scope = 'drive'");
			$q->execute(array($user_id));
			$key = $q->fetchColumn();
			return FortressAnchor::fingerprint($key === false ? null : (string)$key);
		});
	}

	/**
	 * A stored reader list (a JSON list of user ids) as ints, in the order
	 * stored. Anything else reads as no one.
	 *
	 * @return int[]
	 */
	public static function listedReaders($stored): array {
		$list = json_decode((string)$stored, true);
		if (!is_array($list)) {
			return array();
		}
		$out = array();
		foreach ($list as $uid) {
			if (is_int($uid) || (is_string($uid) && ctype_digit($uid))) {
				$out[] = (int)$uid;
			}
		}
		return $out;
	}

	/** @param int[] $user_ids  @return array<int, array{0:int, 1:string}> */
	private static function readersWithKeys(array $user_ids): array {
		$out = array();
		foreach ($user_ids as $uid) {
			$out[] = array((int)$uid, self::driveKeyFingerprint((int)$uid));
		}
		return $out;
	}

	/**
	 * Whether a row carries its fact. Every vault, mailbox, domain and folder
	 * does (F1). A file does when it is at Fortress, or when the store lists
	 * it as Fortress whatever its row now says (G5): a listed file lowered by
	 * hand still has its seal checked, and fails.
	 */
	public static function applies(string $fact, int $row_id, callable $col): bool {
		if ($fact !== 'file') {
			return true;
		}
		if (ProtectionLevel::normalize($col('fil_protection_level')) === ProtectionLevel::FORTRESS) {
			return true;
		}
		return (bool)self::lookup('fileset:' . $row_id, function () use ($row_id) {
			try {
				return FortressAnchor::store()->hasFile($row_id);
			} catch (\Throwable $e) {
				// No store. Log-only: the checks of Fortress rows report that.
				// Enforcing: "cannot tell" never reads as "not listed", or a file
				// lowered while the store is down would carry no seal (reviewer2 T2).
				if (FortressAnchor::ENFORCE) {
					throw new FortressAnchorRefused('This file\'s settings could not be checked just now. Try again shortly.');
				}
				return false;
			}
		});
	}

	/**
	 * The readers a Fortress file has without a list of its own: its folder's
	 * sealed list when the folder is Fortress, else its owner alone (J2).
	 *
	 * @return int[]
	 */
	public static function fileBaseReaders(int $owner_id, int $folder_id): array {
		if ($folder_id > 0) {
			$folder = self::row('folder', $folder_id);
			if ($folder !== null && ProtectionLevel::normalize($folder['fol_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
				$listed = self::listedReaders($folder['fol_fortress_readers'] ?? null);
				$listed[] = $owner_id;
				return array_values(array_unique($listed));
			}
		}
		return array($owner_id);
	}

	/**
	 * The log-only release keeps a Fortress folder's reader list as the app
	 * leaves it: every write the app makes through a model is an approval, so
	 * the list is the readers its grants give it now
	 * (DriveHelper::granted_readers_of_folder()), and a reader who arrives any
	 * other way (a grant or a parent pointer written by hand) is off the list
	 * and reported. A folder below Fortress carries no list. Once refusing, a
	 * list changes only by the owner's proof, so this does nothing then.
	 */
	private static function refreshList(string $fact, int $row_id, array $row): void {
		if (FortressAnchor::ENFORCE) {
			// A folder below Fortress carries no list: one written there by hand
			// is outside its seal, and a raise would seal it in (reviewer2 T3).
			// A raise therefore starts with the owner alone.
			if ($fact === 'folder' && array_key_exists('fol_fortress_readers', $row) && $row['fol_fortress_readers'] !== null
					&& ProtectionLevel::normalize($row['fol_protection_level'] ?? null) !== ProtectionLevel::FORTRESS) {
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE fol_folders SET fol_fortress_readers = NULL WHERE fol_folder_id = ?')->execute(array($row_id));
			}
			return;
		}
		if ($fact === 'file' && array_key_exists('fil_fortress_readers', $row)) {
			// A Fortress file's own list: the readers its grants give it beyond its base.
			if (ProtectionLevel::normalize($row['fil_protection_level'] ?? null) !== ProtectionLevel::FORTRESS) {
				return;   // a listed file lowered by hand keeps the list it was sealed with
			}
			$owner = (int)$row['fil_usr_user_id'];
			$folder_id = (int)($row['fil_fol_folder_id'] ?? 0);
			$granted = DriveHelper::granted_readers_of_file($row_id, $owner, $folder_id);
			$own = array_values(array_diff($granted, self::fileBaseReaders($owner, $folder_id)));
			sort($own, SORT_NUMERIC);
			$list = json_encode(array_map('intval', $own));
			if ($list !== ($row['fil_fortress_readers'] ?? null)) {
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE fil_files SET fil_fortress_readers = ? WHERE fil_file_id = ?')->execute(array($list, $row_id));
			}
			return;
		}
		if ($fact !== 'folder' || !array_key_exists('fol_fortress_readers', $row)) {
			return;
		}
		$list = null;
		if (ProtectionLevel::normalize($row['fol_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
			$ids = DriveHelper::granted_readers_of_folder($row_id, (int)$row['fol_usr_user_id']);
			sort($ids, SORT_NUMERIC);
			$list = json_encode(array_values(array_map('intval', $ids)));
		}
		if ($list !== ($row['fol_fortress_readers'] ?? null)) {
			DbConnector::get_instance()->get_db_link()->prepare(
				'UPDATE fol_folders SET fol_fortress_readers = ? WHERE fol_folder_id = ?')->execute(array($list, $row_id));
		}
	}

	/** The columns the anchor writes on a fact's row: its seal, counter and (folders) reader list. */
	public static function anchorColumns(string $fact): array {
		$cols = array(FortressAnchor::FACTS[$fact][2], FortressAnchor::FACTS[$fact][3]);
		if ($fact === 'folder') {
			$cols[] = 'fol_fortress_readers';
		} elseif ($fact === 'file') {
			$cols[] = 'fil_fortress_readers';
		}
		return $cols;
	}

	/** Whether a seal was retired (a row put back): a re-seal then replaces it even when nothing changed. */
	private static function sealRetired(string $seal): bool {
		try {
			return FortressAnchor::store()->isRetired($seal);
		} catch (\Throwable $e) {
			return true;   // cannot tell: replace it, as before
		}
	}

	/** A row by id, as an array, or null when it is gone. $lock takes FOR UPDATE (inside a transaction). */
	public static function row(string $fact, int $row_id, bool $lock = false): ?array {
		list($table, $pk) = FortressAnchor::FACTS[$fact];
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM ' . $table . ' WHERE ' . $pk . ' = ?' . ($lock ? ' FOR UPDATE' : ''));
		$q->execute(array($row_id));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row === false ? null : $row;
	}

	// ── Checking ─────────────────────────────────────────────────────

	/**
	 * Check a row the caller is about to act on. Returns the outcome; a failure
	 * is recorded (FortressAnchor::failed()) and, once the refusing release is
	 * out, thrown as FortressAnchorRefused.
	 *
	 * $col reads the row as the caller holds it, so what is checked is exactly
	 * what the caller will use.
	 */
	public static function verify(string $fact, int $row_id, callable $col, ?int $owner_user_id = null, bool $report = true): string {
		if (SystemBase::$remote_store !== null) {
			return FortressAnchor::OK;   // inside a sandboxed plugin's fence: core checks when it acts
		}
		list(, , $seal_col, $counter_col) = FortressAnchor::FACTS[$fact];
		if (!self::applies($fact, $row_id, $col)) {
			return FortressAnchor::OK;   // a plain file: nothing sealed to check
		}
		$seal = $col($seal_col);
		$counter = (int)$col($counter_col);
		$memo = $fact . ':' . $row_id . ':' . $counter . ':' . (string)$seal;
		$fields = self::fields($fact, $row_id, $col);
		$memo .= ':' . hash('sha256', json_encode($fields));
		if (isset(self::$verified[$memo]) && self::$verified[$memo] > time() - FortressAnchor::MEMO_SECONDS) {
			return FortressAnchor::OK;
		}
		try {
			$outcome = FortressAnchor::check($fact, $row_id, $counter, $fields, $seal === null ? null : (string)$seal);
		} catch (\Throwable $e) {
			// The store could not be opened or written. Log-only: the request
			// goes on. Enforcing: a fact that cannot be checked is refused.
			error_log('[fortress-anchor] could not check ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
			if (FortressAnchor::ENFORCE) {
				throw new FortressAnchorRefused('This ' . $fact . '\'s settings could not be checked just now. Try again shortly.');
			}
			return 'store_error';
		}
		if ($outcome === FortressAnchor::OK) {
			self::$verified[$memo] = time();
			return $outcome;
		}
		if (!$report) {
			return $outcome;
		}
		if (FortressAnchor::failed($fact, $row_id, $outcome, $owner_user_id ?? self::ownerOf($fact, $row_id, $col))) {
			throw new FortressAnchorRefused('This ' . $fact . '\'s settings failed a security check, and the site admin has been told.');
		}
		return $outcome;
	}

	/**
	 * Check a model object as loaded. One not saved yet has no seal to check;
	 * one carrying values set() gave it and no save has written yet is checked
	 * as the database holds it (its unsaved values are no hand edit).
	 */
	public static function verifyModel(string $fact, SystemBase $row, ?int $owner_user_id = null): string {
		if (!$row->key || SystemBase::$remote_store !== null) {
			return FortressAnchor::OK;
		}
		if ($row->has_unsaved_changes()) {
			// The unsaved values are the caller's; every other column must be
			// the stored row's, and that row must check (reviewer2 R1).
			list($outcome, $stored) = self::verifyStoredRow($fact, (int)$row->key);
			if ($outcome === FortressAnchor::OK && $stored !== null) {
				self::refreshCopy($row, $stored);
			}
			return $outcome;
		}
		$col = function ($c) use ($row) {
			return $row->get($c);
		};
		$outcome = self::verify($fact, (int)$row->key, $col, $owner_user_id, false);
		if ($outcome === FortressAnchor::OK || $outcome === 'store_error') {
			return $outcome;
		}
		// The copy fails. A copy loaded before the app re-sealed the row (a
		// grant change, a level flip) holds a seal since retired: when the row
		// as stored checks, the copy takes the stored row's values, so the
		// caller answers from the row that passed, never from the copy
		// (reviewer2 R1).
		// The copy takes exactly the row that was checked, never a second read (reviewer2 R10).
		list($stored_outcome, $stored) = self::verifyStoredRow($fact, (int)$row->key);
		if ($stored_outcome === FortressAnchor::OK && $stored !== null) {
			self::refreshCopy($row, $stored);
			return FortressAnchor::OK;
		}
		return self::verify($fact, (int)$row->key, $col, $owner_user_id);
	}

	/** A model copy takes $stored's values (the row that was checked) for every column it has not set. */
	private static function refreshCopy(SystemBase $row, array $stored): void {
		$changed = array_flip($row->changed_columns());
		foreach ($stored as $c => $v) {
			if (!isset($changed[$c])) {
				$row->set_as_stored($c, $v);
			}
		}
	}

	/** Check a row as the database holds it now. A row that is gone checks as OK: there is nothing to act on. */
	public static function verifyStored(string $fact, int $row_id, bool $lock = false): string {
		return self::verifyStoredRow($fact, $row_id, $lock)[0];
	}

	/**
	 * verifyStored(), handing back the row it checked (null when gone), so a
	 * caller acts on exactly that read (reviewer2 R10).
	 *
	 * @return array{0:string, 1:?array}
	 */
	private static function verifyStoredRow(string $fact, int $row_id, bool $lock = false): array {
		if ($lock && self::$depth === 0) {
			// A locked check is the start of a sealed write, and only a sealed
			// unit judges what the write weakened (reviewer2 U2): outside one, the
			// change would never be judged at all.
			throw new LogicException('FortressAnchorRows: a check before a write (lock) must run inside FortressAnchorRows::atomically().');
		}
		if (SystemBase::$remote_store !== null) {
			return array(FortressAnchor::OK, null);
		}
		$row = self::row($fact, $row_id, $lock);
		if ($row === null) {
			return array(FortressAnchor::OK, null);
		}
		$outcome = self::verify($fact, $row_id, function ($c) use ($row) {
			return $row[$c] ?? null;
		});
		if ($lock && $outcome === FortressAnchor::OK) {
			// Before a write: a reader the grants give that the list lacks
			// arrived outside the app, and is reported now, before the re-seal
			// that follows the write lists them (reviewer2 R2).
			self::reportUnlisted($fact, $row_id, $row);
			// The first state of this row in the outermost sealed unit is what
			// the unit's end judges against (FortressGate).
			$k = $fact . ':' . $row_id;
			if (self::$depth > 0 && !isset(self::$before[$k])) {
				$col = function ($c) use ($row) {
					return $row[$c] ?? null;
				};
				if (self::applies($fact, $row_id, $col)) {
					self::$before[$k] = self::fields($fact, $row_id, $col);
				}
			}
		} elseif ($lock) {
			// A row that fails is reported; nothing is judged against it (reviewer2 T6).
			unset(self::$before[$fact . ':' . $row_id]);
		}
		return array($outcome, $row);
	}

	/** Report a Fortress folder's or file's reader that its grants give and its sealed lists lack. */
	private static function reportUnlisted(string $fact, int $row_id, array $row): void {
		if ($fact === 'folder' && ProtectionLevel::normalize($row['fol_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
			$owner = (int)$row['fol_usr_user_id'];
			$granted = DriveHelper::granted_readers_of_folder($row_id, $owner);
			$listed = array_merge(self::listedReaders($row['fol_fortress_readers'] ?? null), array($owner));
		} elseif ($fact === 'file' && ProtectionLevel::normalize($row['fil_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
			$owner = (int)$row['fil_usr_user_id'];
			$folder_id = (int)($row['fil_fol_folder_id'] ?? 0);
			$granted = DriveHelper::granted_readers_of_file($row_id, $owner, $folder_id);
			$listed = array_merge(self::fileBaseReaders($owner, $folder_id), self::listedReaders($row['fil_fortress_readers'] ?? null));
		} else {
			return;
		}
		if (array_diff(array_map('intval', $granted), array_map('intval', $listed))) {
			FortressAnchor::failed($fact, $row_id, FortressAnchor::UNLISTED_READER, $owner);
		}
	}

	// ── Writing ──────────────────────────────────────────────────────

	/**
	 * Re-seal a row from what the database now holds, in the caller's
	 * transaction. The previous seal is retired once the transaction commits.
	 * Returns [counter, seal], or null when the row is gone or there is no key.
	 */
	public static function reseal(string $fact, int $row_id): ?array {
		return DbConnector::transaction(function () use ($fact, $row_id) {
			return self::resealInTransaction($fact, $row_id);
		});
	}

	private static function resealInTransaction(string $fact, int $row_id): ?array {
		self::$verified = array();
		self::$lookups = array();
		FortressAnchor::forgetChecks();
		if (FortressAnchor::key() === null) {
			error_log('[fortress-anchor] no secret_box_key in the config file: ' . $fact . ' ' . $row_id . ' was saved without a seal');
			return null;
		}
		list($table, $pk, $seal_col, $counter_col) = FortressAnchor::FACTS[$fact];
		$row = self::row($fact, $row_id, true);
		if ($row === null) {
			return null;
		}
		if (array_key_exists($seal_col, $row)) {
			self::refreshList($fact, $row_id, $row);
			$row = self::row($fact, $row_id, true);
		}
		if (!array_key_exists($seal_col, $row)) {
			// The code is newer than the schema (an upgrade between its files
			// and its update_database): the row is saved unsealed, never refused.
			error_log('[fortress-anchor] ' . $table . ' has no ' . $seal_col . ' column yet: ' . $fact . ' ' . $row_id . ' was saved without a seal');
			return null;
		}
		$rowcol = function ($c) use ($row) {
			return $row[$c] ?? null;
		};
		if (!self::applies($fact, $row_id, $rowcol)) {
			// A file that is not Fortress carries no seal; one it had is retired.
			if (isset($row[$seal_col]) && (string)$row[$seal_col] !== '') {
				try {
					FortressAnchor::replacing($fact, $row_id, (string)$row[$seal_col], FortressAnchorStore::DELETED);
				} catch (\Throwable $e) {
					error_log('[fortress-anchor] could not record the dropped seal of ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
					if (FortressAnchor::ENFORCE) {
						throw new FortressAnchorRefused('This change could not be recorded safely just now. Try again shortly.');
					}
				}
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE ' . $table . ' SET ' . $seal_col . ' = NULL WHERE ' . $pk . ' = ?')->execute(array($row_id));
			}
			return null;
		}
		if ($fact === 'file') {
			// The Fortress file set (G5): a file sealed at Fortress is listed for good.
			try {
				FortressAnchor::store()->addFile($row_id);
				self::$lookups['fileset:' . $row_id] = array(time(), true);
			} catch (\Throwable $e) {
				error_log('[fortress-anchor] could not list Fortress file ' . $row_id . ': ' . $e->getMessage());
				if (FortressAnchor::ENFORCE) {
					throw new FortressAnchorRefused('This change could not be recorded safely just now. Try again shortly.');
				}
			}
		}
		$fields = self::fields($fact, $row_id, $rowcol);
		// A write that changed nothing the fact covers keeps its seal: no
		// counter step, no retired hash, no address pass (reviewer2 R8).
		$stored_seal = isset($row[$seal_col]) ? (string)$row[$seal_col] : '';
		$stored_counter = (int)($row[$counter_col] ?? 0);
		if ($stored_seal !== '' && $stored_counter > 0
				&& hash_equals($stored_seal, FortressAnchor::seal($fact, $row_id, $stored_counter, $fields))
				&& !self::sealRetired($stored_seal)) {
			return array($stored_counter, $stored_seal);
		}
		list($counter, $seal) = FortressAnchor::next($fact, $row_id, (int)($row[$counter_col] ?? 0), $fields);
		try {
			FortressAnchor::replacing($fact, $row_id, isset($row[$seal_col]) ? (string)$row[$seal_col] : null, $seal);
		} catch (\Throwable $e) {
			// The old seal could not be recorded for retirement. Log-only: the
			// row is still re-sealed. Enforcing: the write is refused, since an
			// old seal left live could be put back.
			error_log('[fortress-anchor] could not record the replaced seal of ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
			if (FortressAnchor::ENFORCE) {
				throw new FortressAnchorRefused('This change could not be recorded safely just now. Try again shortly.');
			}
		}
		DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE ' . $table . ' SET ' . $seal_col . ' = ?, ' . $counter_col . ' = ? WHERE ' . $pk . ' = ?')
			->execute(array($seal, $counter, $row_id));
		if ($fact === 'mailbox' || $fact === 'domain') {
			self::syncAddresses($fact, $row_id);
		}
		return array($counter, $seal);
	}

	// ── The Fortress address set (section 4) ─────────────────────────

	/**
	 * Keep the Fortress address set as the app leaves a mailbox, or every
	 * mailbox of a domain: a live mailbox at Fortress (its own level, or its
	 * domain's) has its address listed, switched off or not. While the anchor
	 * only logs, the app's own rename, lowering or delete takes the old address
	 * off; once refusing, only the proven ones do, so here an address only ever
	 * goes on.
	 */
	public static function syncAddresses(string $fact, int $row_id): void {
		if (!class_exists('InboundEmailAlias')) {
			return;
		}
		try {
			$where = $fact === 'mailbox' ? 'a.iea_inbound_email_alias_id = ?' : 'a.iea_ied_inbound_email_domain_id = ?';
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT a.iea_inbound_email_alias_id AS id, a.iea_alias, a.iea_delete_time, d.ied_domain, d.ied_delete_time, '
				. InboundEmailAlias::effectiveLevelSql('a', 'd') . ' AS lvl
				 FROM iea_inbound_email_aliases a
				 JOIN ied_inbound_email_domains d ON d.ied_inbound_email_domain_id = a.iea_ied_inbound_email_domain_id
				 WHERE ' . $where);
			$q->execute(array($row_id));
			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$listed = $r['lvl'] === 'fortress' && trim((string)$r['iea_delete_time']) === '' && trim((string)$r['ied_delete_time']) === '';
				// A domain's re-seal reads its mailboxes unchecked: before it takes
				// one's address off, that mailbox must check (a lowering by SQL
				// is reported and keeps its address; reviewer2 R5).
				if (!$listed && $fact === 'domain'
						&& self::verifyStored('mailbox', (int)$r['id']) !== FortressAnchor::OK) {
					continue;
				}
				self::listAddress((int)$r['id'], $listed ? FortressAnchor::addressHash($r['iea_alias'] . '@' . $r['ied_domain']) : null);
			}
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not keep the Fortress address set for ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
			if (FortressAnchor::ENFORCE) {
				throw new FortressAnchorRefused('This change could not be recorded safely just now. Try again shortly.');
			}
		}
	}

	/** A mailbox's listed address, now $h (null: none). */
	private static function listAddress(int $alias_id, ?string $h): void {
		$store = FortressAnchor::store();
		$old = $store->addressOf($alias_id);
		if ($h !== null) {
			$store->addAddress($h);   // adding is safe at once: it only makes things stricter
		}
		if ($old === $h || ($h === null && FortressAnchor::ENFORCE)) {
			return;
		}
		// Which address a mailbox has, and what comes off, change only once
		// this write commits: a rename that rolls back must not leave the
		// record naming an address the mailbox never had (reviewer2 R5, R11).
		// Two writes in one transaction each queue one; at the commit each
		// takes off what the record then holds as well as what it saw.
		FortressAnchor::onCommit(function () use ($alias_id, $old, $h) {
			$store = FortressAnchor::store();
			$current = $store->addressOf($alias_id);
			if ($h !== null || !FortressAnchor::ENFORCE) {
				$store->setAddressOf($alias_id, $h);
			}
			if (FortressAnchor::ENFORCE) {
				return;
			}
			foreach (array_unique(array_filter(array($current, $old))) as $gone) {
				if ($gone !== $h && !$store->addressListedForOther($gone, $alias_id)) {
					$store->removeAddress($gone);
				}
			}
		});
	}

	/**
	 * Is this address, or its part before a `+`, a Fortress address? Asked by
	 * the router for mail that found no live mailbox: such mail is held, never
	 * sent to the catch-all. Lower-cased, as the router finds a mailbox.
	 */
	public static function addressListed(string $local_part, string $domain): bool {
		$local_part = strtolower(trim($local_part));
		$domain = strtolower(trim($domain));
		$candidates = array($local_part);
		$plus = strpos($local_part, '+');
		if ($plus !== false && $plus > 0) {
			$candidates[] = substr($local_part, 0, $plus);
		}
		$store = FortressAnchor::store();
		foreach ($candidates as $local) {
			if ($store->hasAddress(FortressAnchor::addressHash($local . '@' . $domain))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Change a sealed row with the caller's own SQL. In one transaction: lock
	 * and check the row (and every fact that names its key), run $write, then
	 * re-seal them all. A row edited by hand fails the check before the write
	 * could seal over it.
	 *
	 * @return mixed what $write returns
	 */
	public static function write(string $fact, int $row_id, callable $write) {
		$result = self::atomically(function () use ($fact, $row_id, $write) {
			$dependents = self::dependentsOf($fact, $row_id);
			self::verifyStored($fact, $row_id, true);
			foreach ($dependents as $d) {
				self::verifyStored($d[0], $d[1], true);
			}
			$result = $write();
			self::reseal($fact, $row_id);
			foreach ($dependents as $d) {
				self::reseal($d[0], $d[1]);
			}
			return $result;
		});
		self::afterCommit();
		return $result;
	}

	/**
	 * Run a sealed write as one unit: its own transaction, or, inside one the
	 * caller holds, a savepoint. A write refused part way (a 'prevent' rule,
	 * an access check, a dependent's own delete) then takes back the store
	 * entries it made even when the caller catches the refusal and commits:
	 * a nested DbConnector::transaction() is a plain call (reviewer2 R4).
	 *
	 * @return mixed what $work returns
	 */
	public static function atomically(callable $work) {
		$outer = self::$depth === 0;
		self::$depth++;
		try {
			// The outermost unit judges every row it touched, first state
			// against last, before it commits, so a refusal rolls it all back:
			// one judgement per row, whatever order the writes inside ran in
			// and however many re-seals they made (reviewer2 T1, T8).
			$unit = function () use ($work, $outer) {
				$result = $work();
				if ($outer) {
					self::judge();
				}
				return $result;
			};
			if (DbConnector::get_instance()->get_db_link()->inTransaction()) {
				return DbConnector::savepoint('fortress_anchor', $unit);
			}
			return DbConnector::transaction($unit);
		} finally {
			self::$depth--;
			if ($outer) {
				self::$before = array();
				FortressGate::forget();
			}
		}
	}

	/** Judge each row the unit checked: its first fact against the one it states now (FortressGate). */
	private static function judge(): void {
		self::$lookups = array();
		while (self::$before) {
			$k = array_key_first(self::$before);
			$before = self::$before[$k];
			unset(self::$before[$k]);
			list($fact, $id) = explode(':', $k);
			$row = self::row($fact, (int)$id);
			if ($row === null) {
				continue;   // deleted: retire() judged what a delete needs
			}
			// Judged whether or not the row still carries a seal: one that had a
			// "before" was sealed, and a lowering is exactly what takes it off (T2).
			FortressGate::assess($fact, (int)$id, $before, self::fields($fact, (int)$id, function ($c) use ($row) {
				return $row[$c] ?? null;
			}));
		}
	}

	/**
	 * Whether a model write can touch a sealed fact at all, from one narrow
	 * read: a file that is not at Fortress, was not stored at Fortress and is
	 * not on the Fortress file set carries nothing, so its save skips the
	 * anchor (reviewer2 R9). Every other fact always applies.
	 */
	public static function writeApplies(string $fact, $key, array $current): bool {
		if ($fact !== 'file') {
			return true;
		}
		if (ProtectionLevel::normalize($current['fil_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
			return true;
		}
		if (!$key) {
			return false;
		}
		return self::applyingIds('file', array((int)$key)) !== array();
	}

	/**
	 * The ids among $ids whose rows carry their fact: for files, those at
	 * Fortress or on the Fortress file set; for every other fact, all.
	 *
	 * @param int[] $ids @return int[]
	 */
	public static function applyingIds(string $fact, array $ids): array {
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if ($fact !== 'file' || !$ids) {
			return $ids;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT fil_file_id, fil_protection_level FROM fil_files WHERE fil_file_id IN ('
			. implode(',', array_fill(0, count($ids), '?')) . ')');
		$q->execute($ids);
		$out = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$id = (int)$r['fil_file_id'];
			$level = $r['fil_protection_level'];
			if (self::applies('file', $id, function ($c) use ($level) {
				return $c === 'fil_protection_level' ? $level : null;
			})) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** The fact a table's rows carry, or null for a table the anchor does not seal. */
	public static function factForTable(string $table): ?string {
		foreach (FortressAnchor::FACTS as $fact => $def) {
			if ($def[0] === $table) {
				return $fact;
			}
		}
		return null;
	}

	/**
	 * A write by the caller's own SQL to many rows of a fact table (a raw
	 * cascade, a purge, a sweep), in one transaction (D5). For a delete, each
	 * row's last seal is retired; otherwise each row is checked as stored
	 * first and re-sealed after.
	 *
	 * @param int[] $ids the rows $write will touch
	 * @return mixed what $write returns
	 */
	public static function bulkWrite(string $fact, array $ids, callable $write, bool $deleting) {
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids) {
			return $write();
		}
		$result = self::atomically(function () use ($fact, $ids, $write, $deleting) {
			foreach ($ids as $id) {
				if ($deleting) {
					self::retire($fact, $id);
				} else {
					self::verifyStored($fact, $id, true);
				}
			}
			$result = $write();
			if (!$deleting) {
				foreach ($ids as $id) {
					self::reseal($fact, $id);
				}
			}
			return $result;
		});
		self::afterCommit();
		return $result;
	}

	/**
	 * A write by the caller's own SQL to rows that feed facts (grants deleted
	 * by a raw cascade or a sweep): each fed row is checked first and
	 * re-sealed after, so a list shrinks with the grants it came from
	 * (reviewer2 R7).
	 *
	 * @param array<int, array{0:string, 1:int}> $fed
	 * @return mixed what $write returns
	 */
	public static function feedWrite(array $fed, callable $write) {
		if (!$fed) {
			return $write();
		}
		$result = self::atomically(function () use ($fed, $write) {
			foreach ($fed as $f) {
				self::verifyStored($f[0], (int)$f[1], true);
			}
			$result = $write();
			foreach ($fed as $f) {
				self::reseal($f[0], (int)$f[1]);
			}
			return $result;
		});
		self::afterCommit();
		return $result;
	}

	/** Retire a row's last seal in the caller's transaction, as its delete is about to commit. */
	public static function retire(string $fact, int $row_id): void {
		unset(self::$before[$fact . ':' . $row_id]);
		if ($fact === 'mailbox') {
			// Q1: a Fortress mailbox deleted is loud (FortressGate).
			$row = self::row('mailbox', $row_id);
			if ($row !== null) {
				FortressGate::mailboxDeleted($row_id, self::fields('mailbox', $row_id, function ($c) use ($row) {
					return $row[$c] ?? null;
				}));
			}
			// The app's own delete takes a Fortress address off while the anchor only logs.
			try {
				self::listAddress($row_id, null);
			} catch (\Throwable $e) {
				error_log('[fortress-anchor] could not update the Fortress address set for mailbox ' . $row_id . ': ' . $e->getMessage());
			}
		}
		$live = FortressAnchor::liveSeal($fact, $row_id);
		if ($live === null || $live === '') {
			return;
		}
		try {
			FortressAnchor::replacing($fact, $row_id, $live, FortressAnchorStore::DELETED);
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not record the deleted seal of ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
			if (FortressAnchor::ENFORCE) {
				throw new FortressAnchorRefused('This delete could not be recorded safely just now. Try again shortly.');
			}
		}
	}

	/** The ids of a fact's rows where $column = $value. */
	public static function idsWhere(string $fact, string $column, $value): array {
		list($table, $pk) = FortressAnchor::FACTS[$fact];
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT ' . $pk . ' FROM ' . $table . ' WHERE ' . $column . ' = ?');
		$q->execute(array($value));
		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	/** After a write: if no transaction is open any more, it committed; settle its entries now. */
	public static function afterCommit(): void {
		if (!DbConnector::get_instance()->get_db_link()->inTransaction()) {
			FortressAnchor::settleNow();
		}
	}

	/** Check a stored row before a model save writes over it. New rows have nothing to check. */
	public static function checkBeforeSave(string $fact, $row_id): void {
		if ($row_id) {
			self::verifyStored($fact, (int)$row_id, true);
		}
	}

	/**
	 * The facts that name this row's key, which a change of the key must
	 * re-seal: a vault's dependents are the mailboxes, domains, folders and
	 * Fortress files that carry its owner's key fingerprint.
	 *
	 * @return array<int, array{0:string, 1:int}>
	 */
	public static function dependentsOf(string $fact, int $row_id): array {
		$row = self::row($fact, $row_id);
		return $row === null ? array() : self::dependentsOfRow($fact, $row);
	}

	/**
	 * dependentsOf() for a row as given: a vault about to be created has no id
	 * yet, and its first key changes every fact that named "no vault yet".
	 *
	 * @return array<int, array{0:string, 1:int}>
	 */
	public static function dependentsOfRow(string $fact, array $row): array {
		$scope = (string)($row['uev_scope'] ?? '');
		$user_id = (int)($row['uev_usr_user_id'] ?? 0);
		if ($fact !== 'vault' || $user_id <= 0 || ($scope !== 'mail' && $scope !== 'drive')) {
			return array();
		}
		$db = DbConnector::get_instance()->get_db_link();
		$out = array();
		if ($scope === 'drive') {
			// A Fortress folder names its owner's Drive key and each listed
			// reader's; a Fortress file each reader on its own list. The lists
			// are matched here, not cast in SQL: one an attacker filled with
			// anything but JSON must not abort this save (reviewer2 R3).
			if (self::columnExists('fol_folders', 'fol_fortress_readers')) {
				$q = $db->prepare("SELECT fol_folder_id, fol_usr_user_id, fol_fortress_readers FROM fol_folders
					WHERE fol_protection_level = 'fortress' AND (fol_usr_user_id = ? OR fol_fortress_readers IS NOT NULL)
					ORDER BY 1");
				$q->execute(array($user_id));
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
					if ((int)$r['fol_usr_user_id'] === $user_id || in_array($user_id, self::listedReaders($r['fol_fortress_readers']), true)) {
						$out[] = array('folder', (int)$r['fol_folder_id']);
					}
				}
			}
			if (self::columnExists('fil_files', 'fil_fortress_readers')) {
				$q = $db->prepare("SELECT fil_file_id, fil_fortress_readers FROM fil_files
					WHERE fil_fortress_readers IS NOT NULL AND fil_fortress_readers <> '[]' ORDER BY 1");
				$q->execute();
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
					if (in_array($user_id, self::listedReaders($r['fil_fortress_readers']), true)) {
						$out[] = array('file', (int)$r['fil_file_id']);
					}
				}
			}
			return $out;
		}
		// A mailbox names its single member's mail key; every mailbox the user
		// is a member of is re-sealed (one with other members too names no key,
		// and re-sealing it changes nothing but its counter).
		foreach (array(
			array('mailbox', 'SELECT DISTINCT ieg_iea_inbound_email_alias_id FROM ieg_inbound_email_mailbox_grants WHERE ieg_usr_user_id = ? ORDER BY 1'),
			array('domain', 'SELECT ied_inbound_email_domain_id FROM ied_inbound_email_domains WHERE ied_owner_usr_user_id = ? ORDER BY 1'),
		) as $source) {
			if (!self::tableExists(FortressAnchor::FACTS[$source[0]][0])) {
				continue;   // the mailbox plugin is not installed
			}
			$q = $db->prepare($source[1]);
			$q->execute(array($user_id));
			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
				$out[] = array($source[0], (int)$id);
			}
		}
		return $out;
	}

	/** @var array<string, bool> */
	private static $tables = array();

	private static function columnExists(string $table, string $column): bool {
		$k = $table . '.' . $column;
		if (!isset(self::$tables[$k])) {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
			$q->execute(array($table, $column));
			self::$tables[$k] = (bool)$q->fetchColumn();
		}
		return self::$tables[$k];
	}

	private static function tableExists(string $table): bool {
		if (!isset(self::$tables[$table])) {
			$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT to_regclass(?) IS NOT NULL');
			$q->execute(array('public.' . $table));
			self::$tables[$table] = (bool)$q->fetchColumn();
		}
		return self::$tables[$table];
	}

	/** The user a fact belongs to, for the audit row. $col reads the row. */
	public static function ownerOf(string $fact, int $row_id, callable $col): int {
		switch ($fact) {
			case 'vault':
				return (int)$col('uev_usr_user_id');
			case 'mailbox':
				return self::singleMember($row_id);
			case 'domain':
				return (int)$col('ied_owner_usr_user_id');
			case 'folder':
				return (int)$col('fol_usr_user_id');
			case 'file':
				return (int)$col('fil_usr_user_id');
		}
		return 0;
	}

	/** Forget the request's checks (a test, or after a write). */
	public static function forget(): void {
		self::$verified = array();
		self::$lookups = array();
		self::$before = array();
		FortressAnchor::forgetChecks();
	}

	/**
	 * Whose vault proves a change to this row (G2): [owner user id, vault
	 * scope, whether the seal holds]. The seal names the owner's key as it was
	 * sealed; it checks only while that is still the owner's key, so a row
	 * that fails (a vault replaced, a row edited) can take no proof. A Fortress
	 * file is proven by its Fortress folder's owner, whose folder must check
	 * too, or by its own owner when its folder is below Fortress.
	 *
	 * @return array{0:int, 1:string, 2:bool}|null null when the row is gone
	 */
	public static function provingOwner(string $fact, int $row_id): ?array {
		$row = self::row($fact, $row_id);
		if ($row === null) {
			return null;
		}
		$ok = self::verifyStored($fact, $row_id) === FortressAnchor::OK;
		$f = self::fields($fact, $row_id, function ($c) use ($row) {
			return $row[$c] ?? null;
		});
		switch ($fact) {
			case 'folder':
				return array((int)$f['owner'], 'drive', $ok);
			case 'file':
				$folder_id = (int)$f['folder'];
				if ($folder_id > 0) {
					$folder = self::row('folder', $folder_id);
					if ($folder !== null && ProtectionLevel::normalize($folder['fol_protection_level'] ?? null) === ProtectionLevel::FORTRESS) {
						return array((int)$folder['fol_usr_user_id'], 'drive',
							$ok && self::verifyStored('folder', $folder_id) === FortressAnchor::OK);
					}
				}
				return array((int)$f['owner'], 'drive', $ok);
			case 'mailbox':
			case 'domain':
				return array((int)$f['owner'], 'mail', $ok);
		}
		return null;
	}
}
