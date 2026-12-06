<?php
/**
 * FortressAnchor — seals on the facts Fortress locks new material by
 * (specs/fortress_new_material_anchors.md).
 *
 * Every new Fortress message and file is locked according to facts the server
 * reads from the database at that moment: whose key, who else may read it, and
 * whether the mailbox or folder is Fortress at all. Someone who can write rows
 * could change any of them. So each such row carries a seal: an HMAC over one
 * fixed encoding of the fact, keyed by a secret the database does not hold
 * (SecretBox::purposeKey(), from the config file only). A row edited by hand no
 * longer matches its seal; a row put back from an old copy carries a seal the
 * store (FortressAnchorStore) has retired.
 *
 * THE FACTS. Each fact type has a fixed list of fields; encode() refuses a
 * missing or extra one, so a writer and a checker can never quietly seal and
 * check different things. A seal also covers the row id (a seal copied from
 * another row fails) and the row's seal counter, which goes up on every write
 * (a row changed and changed back gets a new seal, never a retired one).
 *
 * LOG-ONLY. While ENFORCE is false a failed check is recorded and nothing is
 * refused: that is the first release, which shows the fleet's write paths are
 * all sealing before any release refuses. ENFORCE is a constant, not a
 * setting, because a setting is a database row.
 *
 * STORE ERRORS IN THE LOG-ONLY RELEASE. While ENFORCE is false, nothing the
 * anchor does may break the request it runs in: a store it cannot open or
 * write is logged under [fortress-anchor] and the request goes on.
 *
 * @version 1.13 - "not yet sealed" and "not yet marked as draining" are logged once a day per row
 *   per node, not on every request that reads the row
 * @version 1.12 - PROOF_UNREAD: a proof the site had no session to look up, a site fault (reviewer2 WP2 B1)
 * @version 1.11 - PROOF_MISSING, PROOF_FAILED: a weakening change without the vault's proof (FortressProof)
 * @version 1.10 - forgetMark(): a released savepoint's mark is let go (reviewer2 R12)
 * @version 1.9 - onCommit(): store changes that take something away wait for their transaction's commit;
 *   a savepoint mark is a token covering entries and those actions (reviewer2 R5)
 * @version 1.8 - ADDRESS_UNMATCHED
 * @version 1.7 - drain-owed marks: lowered(), drained(), mayDrain(), UNMARKED_DRAIN (D3)
 * @version 1.6 - UNLISTED_READER
 * @version 1.5 - the model side lives in SystemBase; liveSeal() survives a missing seal column
 * @version 1.4 - savepointMark()/rolledBackTo(): a rollback to a savepoint drops its entries (reviewer2 M1)
 * @version 1.3 - the mailbox and domain facts carry Draft 10's fields (D2, Q2)
 * @version 1.2 - reviewer2 M2, M4: a failed txid_status() leaves the entry; a save does not reset failure reporting
 * @version 1.1 - reviewer2 L1-L7, L14: replacements resolve by the writer's transaction id
 *   (never by reading a row); settled right after the outermost commit; store errors are
 *   logged, not thrown, while log-only; a missing seal refuses once ENFORCE is on, whatever
 *   the migration marker says; each failure is reported once per row per request, a missing
 *   key once a day; check results expire after a minute; a reader listed twice is refused
 * @version 1.0
 */
class FortressAnchor {

	/** The refusing release flips this. Never a setting: settings are rows. */
	const ENFORCE = false;

	const KEY_PURPOSE = 'joinery.fortress-anchor.v1';
	const ENCODING = 'joinery.fortress-anchor|v1';
	const SEAL_PREFIX = 'fa1.';

	/** A vault row whose key is not set yet (VaultCeremonies fills it in later in the same setup). */
	const NOT_YET_KEYED = '-not-yet-keyed-';
	/** A reader or owner approved before they had a vault. */
	const NO_VAULT_YET = '-no-vault-yet-';

	// check() outcomes.
	const OK             = 'ok';
	const MISSING        = 'missing';         // no seal on a row that should carry one
	const MISMATCH       = 'mismatch';        // the row does not match its seal
	const UNLISTED_READER = 'unlisted_reader'; // grants give a Fortress folder a reader its sealed list lacks
	const UNMARKED_DRAIN = 'unmarked_drain';   // an unseal pass would act where the app never lowered
	const ADDRESS_UNMATCHED = 'address_unmatched'; // mail for a Fortress address no live mailbox answers
	const PROOF_MISSING  = 'proof_missing';   // a weakening change came with no vault proof (FortressProof)
	const PROOF_FAILED   = 'proof_failed';    // its proof answered no live challenge for this change
	const PROOF_UNREAD   = 'proof_unread';    // a proof came but the site had no session to look it up in
	const RETIRED        = 'retired';         // a seal that was replaced, put back
	const NO_KEY         = 'no_key';          // the config file has no secret_box_key
	const NOT_YET_SEALED = 'not_yet_sealed';  // the migration has not reached this row yet

	/**
	 * Fact type => [table, primary key column, seal column, counter column, fields].
	 * The field list is the fact's encoding: order matters, and changing it is a
	 * new encoding version.
	 */
	const FACTS = array(
		'vault' => array('uev_user_encryption_vaults', 'uev_user_encryption_vault_id', 'uev_anchor_seal', 'uev_anchor_counter',
			array('user', 'scope', 'custody', 'generation', 'public_key', 'pending_generation', 'pending_key')),
		// address is the local part; the domain's sealed name completes it (D2).
		// level is the mailbox's own, or 'inherits'. delivery_mode and
		// destinations anchor Private forwarding (Q2).
		'mailbox' => array('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', 'iea_anchor_seal', 'iea_anchor_counter',
			array('domain', 'address', 'enabled', 'deleted', 'level', 'owner', 'owner_key', 'delivery_mode', 'destinations')),
		// level is the effective level, with the unconverted rule applied (L9).
		'domain' => array('ied_inbound_email_domains', 'ied_inbound_email_domain_id', 'ied_anchor_seal', 'ied_anchor_counter',
			array('name', 'enabled', 'level', 'owner', 'owner_key', 'catch_all_mode', 'catch_all_address',
				'reject_unmatched', 'relay_seals_to_owner')),
		'folder' => array('fol_folders', 'fol_folder_id', 'fol_anchor_seal', 'fol_anchor_counter',
			array('name', 'deleted', 'level', 'owner', 'owner_key', 'readers')),
		'file' => array('fil_files', 'fil_file_id', 'fil_anchor_seal', 'fil_anchor_counter',
			array('owner', 'folder', 'level', 'readers')),
	);

	/** @var string|null|false false = not read yet */
	private static $key = false;

	/** How long a check result is kept. A long-lived process must not trust an OK forever. */
	const MEMO_SECONDS = 60;

	/** @var array<string, array{0:string, 1:int}> check results by encoding + seal: [outcome, when] */
	private static $memo = array();

	/** @var array<int, true> pending entries this process still has to settle */
	private static $unsettled = array();

	/** @var array<int, array{0:string, 1:callable}> actions waiting on their transaction's commit, by sequence */
	private static $deferred = array();
	private static $deferred_seq = 0;

	/** @var array<int, array{0:int, 1:int}> savepoint tokens: [last entry id, last deferred sequence] */
	private static $marks = array();
	private static $mark_seq = 0;

	private static $shutdown_registered = false;

	/** @var array<string, true> failures already reported in this request, by fact:row:outcome */
	private static $reported = array();

	/** @var callable|null tests answer txid_status() themselves */
	private static $xid_status = null;

	// ── The key ──────────────────────────────────────────────────────

	/** The anchor key, or null when the config file has no secret_box_key. Never from stg_settings. */
	public static function key(): ?string {
		if (self::$key === false) {
			self::$key = SecretBox::purposeKey(self::KEY_PURPOSE);
		}
		return self::$key;
	}

	/** Tests set a key (or null: no key). forgetKey() reads the config file again. */
	public static function useKeyForTest(?string $raw_key): void {
		self::$key = $raw_key;
		self::$memo = array();
	}

	public static function forgetKey(): void {
		self::$key = false;
		self::$memo = array();
	}

	// ── Encoding and sealing ─────────────────────────────────────────

	/**
	 * The one encoding of a fact. $fields must name exactly the fact's fields.
	 * Values: null stays null; true/false are '1'/'0'; numbers and strings are
	 * strings; a reader list is [[user_id, key fingerprint], ...] and is sorted
	 * by user id here, so the order a caller built it in never matters.
	 */
	public static function encode(string $fact, int $row_id, int $counter, array $fields): string {
		$names = self::fieldsOf($fact);
		$given = array_keys($fields);
		$missing = array_diff($names, $given);
		$extra = array_diff($given, $names);
		if ($missing || $extra) {
			throw new InvalidArgumentException('FortressAnchor: the ' . $fact . ' fact takes exactly '
				. implode(', ', $names) . ($missing ? '; missing ' . implode(', ', $missing) : '')
				. ($extra ? '; not part of it ' . implode(', ', $extra) : '') . '.');
		}
		if ($row_id <= 0 || $counter < 0) {
			throw new InvalidArgumentException('FortressAnchor: a fact needs its saved row id and a counter of 0 or more.');
		}
		$values = array();
		foreach ($names as $name) {
			$values[] = $name === 'readers' ? self::normaliseReaders($fields[$name]) : self::normaliseScalar($fields[$name], $fact, $name);
		}
		return self::ENCODING . '|' . $fact . '|' . $row_id . '|' . $counter . '|'
			. json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	/** The seal of a fact. Throws when there is no key: nothing is sealed without one. */
	public static function seal(string $fact, int $row_id, int $counter, array $fields): string {
		$key = self::key();
		if ($key === null) {
			throw new RuntimeException('FortressAnchor: config/Globalvars_site.php has no secret_box_key, so nothing can be sealed.');
		}
		return self::SEAL_PREFIX . self::b64url(hash_hmac('sha256', self::encode($fact, $row_id, $counter, $fields), $key, true));
	}

	/**
	 * Check a row's seal. Returns one of the outcome constants; OK only when the
	 * seal matches the fact, is not retired, and the key is there. Does not
	 * record anything: callers pass a failure to failed().
	 */
	public static function check(string $fact, int $row_id, int $counter, array $fields, ?string $stored): string {
		$encoding = self::encode($fact, $row_id, $counter, $fields);
		$memo_key = hash('sha256', $encoding . "\0" . (string)$stored);
		if (isset(self::$memo[$memo_key]) && self::$memo[$memo_key][1] > time() - self::MEMO_SECONDS) {
			return self::$memo[$memo_key][0];
		}
		$key = self::key();
		$table = self::FACTS[$fact][0];
		if ($key === null) {
			$outcome = self::NO_KEY;
		} elseif ($stored === null || $stored === '') {
			// Under ENFORCE an empty seal always fails: a store that is new or
			// lost must not switch enforcement off (only the root re-seal
			// command starts a fresh store).
			$outcome = (!self::ENFORCE && self::store()->getMeta('migrated.' . $fact) === null)
				? self::NOT_YET_SEALED : self::MISSING;
		} else {
			$expected = self::SEAL_PREFIX . self::b64url(hash_hmac('sha256', $encoding, $key, true));
			if (!hash_equals($expected, $stored)) {
				$outcome = self::MISMATCH;
			} else {
				// Settle what earlier writers of this row left, by what became
				// of their transactions; then is this seal one that was replaced?
				self::resolvePending($table, $row_id);
				$outcome = self::store()->isRetired($stored) ? self::RETIRED : self::OK;
			}
		}
		self::$memo[$memo_key] = array($outcome, time());
		return $outcome;
	}

	/** Forget the request's check results: a save changed something. */
	public static function forgetChecks(): void {
		self::$memo = array();
	}

	// ── Writing a new seal ───────────────────────────────────────────

	/**
	 * The counter and seal a write stores. $old_counter is the row's counter
	 * before this write (0 for a new row).
	 *
	 * @return array{0:int, 1:string}  [new counter, new seal]
	 */
	public static function next(string $fact, int $row_id, int $old_counter, array $fields): array {
		$counter = max(0, $old_counter) + 1;
		return array($counter, self::seal($fact, $row_id, $counter, $fields));
	}

	/**
	 * Call INSIDE the transaction that replaces $old_seal with $new_seal (or
	 * deletes the row: FortressAnchorStore::DELETED), before its commit. The
	 * entry names this transaction; once it commits the old seal is retired,
	 * and if it rolls back the entry is dropped. A write outside a
	 * transaction is refused: there would be no transaction to name.
	 */
	public static function replacing(string $fact, int $row_id, ?string $old_seal, string $new_seal): void {
		self::$memo = array();
		if ($old_seal === null || $old_seal === '') {
			return; // nothing sealed before: nothing to retire
		}
		$link = DbConnector::get_instance()->get_db_link();
		if (!$link->inTransaction()) {
			throw new LogicException('FortressAnchor::replacing() runs inside the transaction that writes the new seal.');
		}
		$xid = (string)$link->query('SELECT txid_current()')->fetchColumn();
		$entry = self::store()->beginReplace(self::FACTS[$fact][0], $row_id, $old_seal, $new_seal, $xid);
		self::$unsettled[$entry] = true;
		self::settleAtShutdown();
	}

	/**
	 * Settle the entries this process wrote whose transactions are over. The
	 * writer calls it right after its outermost commit (FortressAnchorRows::
	 * write(), SystemBase::save() for a model that names an $anchor_fact); the end of the process does it
	 * anyway. An entry whose transaction is still open is left for later.
	 */
	public static function settleNow(): void {
		self::runDeferred();
		if (!self::$unsettled) {
			return;
		}
		try {
			$entries = self::store()->pending(null, null, array_keys(self::$unsettled));
			foreach ($entries as $e) {
				$status = self::xidStatus($e['xid']);
				self::store()->resolveEntry($e['id'], $status);
				if ($status !== 'in progress') {
					unset(self::$unsettled[$e['id']]);
				}
			}
			// Entries already resolved by a check are no longer pending.
			$still = array();
			foreach ($entries as $e) {
				$still[$e['id']] = true;
			}
			foreach (array_keys(self::$unsettled) as $id) {
				if (!isset($still[$id])) {
					unset(self::$unsettled[$id]);
				}
			}
		} catch (\Throwable $e) {
			// Left pending: a check or the sweep resolves it by its transaction id.
			error_log('[fortress-anchor] could not settle seal replacements: ' . $e->getMessage());
		}
	}

	private static function settleAtShutdown(): void {
		if (self::$shutdown_registered) {
			return;
		}
		self::$shutdown_registered = true;
		register_shutdown_function(function () {
			self::settleNow();
		});
	}

	/** The newest pending entry this process wrote, for a savepoint to roll back to (DbConnector::savepoint()). */
	public static function savepointMark(): int {
		$token = ++self::$mark_seq;
		self::$marks[$token] = array(self::$unsettled ? max(array_keys(self::$unsettled)) : 0, self::$deferred_seq);
		return $token;
	}

	/**
	 * Run $action once the open transaction commits, never if it rolls back
	 * (whole, or to a savepoint opened before this): a change to the store
	 * that takes something away (an address off the Fortress set) must not
	 * outlive a write that did not happen (reviewer2 R5).
	 */
	public static function onCommit(callable $action): void {
		$db = DbConnector::get_instance()->get_db_link();
		if (!$db->inTransaction()) {
			$action();
			return;
		}
		$xid = (string)$db->query('SELECT txid_current()')->fetchColumn();
		self::$deferred[++self::$deferred_seq] = array($xid, $action);
		self::settleAtShutdown();
	}

	private static function runDeferred(): void {
		foreach (self::$deferred as $seq => $entry) {
			$status = self::xidStatus($entry[0]);
			if ($status === 'in progress') {
				continue;
			}
			unset(self::$deferred[$seq]);
			if ($status === 'aborted') {
				continue;
			}
			try {
				($entry[1])();
			} catch (\Throwable $e) {
				error_log('[fortress-anchor] an action after commit failed: ' . $e->getMessage());
			}
		}
	}

	/**
	 * A rollback to a savepoint took back every write since $mark. Their
	 * entries are dropped, not left to their transaction: the top-level
	 * transaction may still commit, and its "committed" would retire seals
	 * that are still the rows' seals.
	 */
	/** A savepoint released (its work kept): its mark is no longer needed. */
	public static function forgetMark(int $token): void {
		unset(self::$marks[$token]);
	}

	public static function rolledBackTo(int $token): void {
		list($mark, $deferred_mark) = self::$marks[$token] ?? array(PHP_INT_MAX, PHP_INT_MAX);
		unset(self::$marks[$token]);
		foreach (array_keys(self::$deferred) as $seq) {
			if ($seq > $deferred_mark) {
				unset(self::$deferred[$seq]);
			}
		}
		foreach (array_keys(self::$unsettled) as $id) {
			if ($id <= $mark) {
				continue;
			}
			try {
				self::store()->resolveEntry($id, 'aborted');
			} catch (\Throwable $e) {
				error_log('[fortress-anchor] could not drop a seal replacement rolled back to a savepoint: ' . $e->getMessage());
			}
			unset(self::$unsettled[$id]);
		}
		self::$memo = array();
	}

	/** Resolve every pending entry on one row by what became of its transaction. */
	private static function resolvePending(string $table, int $row_id): void {
		$store = self::store();
		foreach ($store->pending($table, $row_id) as $e) {
			$store->resolveEntry($e['id'], self::xidStatus($e['xid']));
		}
	}

	/** Resolve every pending entry in the store. A scheduled sweep calls this. */
	public static function sweepPending(): int {
		$n = 0;
		$store = self::store();
		foreach ($store->pending() as $e) {
			$status = self::xidStatus($e['xid']);
			if ($status !== 'in progress') {
				$store->resolveEntry($e['id'], $status);
				$n++;
			}
		}
		return $n;
	}

	/**
	 * What became of a transaction: 'committed', 'aborted', 'in progress', or
	 * null when PostgreSQL is too far past it to say (treated as committed).
	 */
	public static function xidStatus(string $xid): ?string {
		if (self::$xid_status !== null) {
			return (self::$xid_status)($xid);
		}
		try {
			$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT txid_status(?::bigint)');
			$q->execute(array($xid));
			$status = $q->fetchColumn();
			// Only a real NULL means "too old to report".
			return ($status === false || $status === null) ? null : (string)$status;
		} catch (\PDOException $e) {
			// Cannot tell (a broken connection, an aborted transaction, an id
			// from another cluster): leave the entry for a later look.
			error_log('[fortress-anchor] could not ask what became of transaction ' . $xid . ': ' . $e->getMessage());
			return 'in progress';
		}
	}

	/** Tests answer txid_status() themselves. Null asks PostgreSQL again. */
	public static function useXidStatusForTest(?callable $status): void {
		self::$xid_status = $status;
	}

	/** The seal a row carries now: '' when empty, null when the row is gone. */
	public static function liveSeal(string $fact, int $row_id): ?string {
		list($table, $pk, $seal_col) = self::FACTS[$fact];
		// SELECT *: on code newer than its schema the column is missing, and a
		// failed statement would abort the caller's whole transaction.
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM ' . $table . ' WHERE ' . $pk . ' = ?');
		$q->execute(array($row_id));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row === false || !isset($row[$seal_col])) {
			return null;
		}
		return (string)$row[$seal_col];
	}

	// ── Failures ─────────────────────────────────────────────────────

	/**
	 * Record a failed check and say whether the caller must refuse. Every
	 * failure is a security event: the error log line under [fortress-anchor],
	 * the vault audit log, and the site's error reporting. A row the migration
	 * has not reached is logged apart, once a day per row, and never counts as a failure.
	 *
	 * @return bool true when the caller must refuse (only once ENFORCE is on)
	 */
	public static function failed(string $fact, int $row_id, string $outcome, int $owner_user_id = 0): bool {
		if ($outcome === self::OK) {
			return false;
		}
		$refuse = self::ENFORCE && $outcome !== self::NOT_YET_SEALED;
		// One report per row and outcome per request; a missing key once a day per node.
		$once = $outcome === self::NO_KEY ? 'no_key' : $fact . ':' . $row_id . ':' . $outcome;
		if (isset(self::$reported[$once])) {
			return $refuse;
		}
		self::$reported[$once] = true;
		if ($outcome === self::NO_KEY && !self::firstTodayOnNode('no_key')) {
			return $refuse;
		}
		if ($outcome === self::NOT_YET_SEALED) {
			// Expected until the migration reaches the row, and asked on every
			// request that reads it: the fleet read needs which rows, once a day.
			if (self::firstTodayOnNode('not_yet_sealed.' . $fact . '.' . $row_id)) {
				error_log('[fortress-anchor] not yet sealed: ' . $fact . ' ' . $row_id);
			}
			return false;
		}
		error_log('[fortress-anchor] ' . $outcome . ': ' . $fact . ' ' . $row_id
			. ($refuse ? ' (refused)' : ' (log-only release: not refused)'));
		VaultAudit::anchorFailed($owner_user_id, $fact, $row_id, $outcome, $refuse);
		$caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? array();
		if (class_exists('ErrorReference')) {
			// One place per checking function, so one kind of failure cannot hide another.
			ErrorReference::logWarning(new \ErrorException(
				'[fortress-anchor] ' . $outcome . ' on ' . ($outcome === self::NO_KEY ? 'this site' : $fact . ' ' . $row_id)
					. ($outcome === self::NO_KEY
						? ': config/Globalvars_site.php has no secret_box_key, so no Fortress fact can be sealed or checked.'
						: ($outcome === self::UNLISTED_READER
							? ': a reader reached this Fortress folder outside the application.'
							: ($outcome === self::UNMARKED_DRAIN
								? ': sealed content would be unsealed here, but the application never lowered it.'
								: ($outcome === self::ADDRESS_UNMATCHED
									? ': mail arrived for a Fortress address that no mailbox answers.'
									: ($outcome === self::PROOF_MISSING || $outcome === self::PROOF_FAILED
										? ': a change that weakens it came without proof that its owner\'s vault is open.'
										: ($outcome === self::PROOF_UNREAD
											? ': a change that weakens it came with a proof, but this request had no session to look it up in (a site fault: the action does not keep its session).'
											: ': this row was changed outside the application.')))))),
				0, E_USER_WARNING, (string)($caller['file'] ?? __FILE__), (int)($caller['line'] ?? __LINE__)));
		}
		return $refuse;
	}

	/** True the first time $what is asked on this node today (kept in the store). */
	private static function firstTodayOnNode(string $what): bool {
		try {
			$store = self::store();
			$today = gmdate('Y-m-d');
			if ($store->getMeta('reported.' . $what) === $today) {
				return false;
			}
			$store->setMeta('reported.' . $what, $today);
		} catch (\Throwable $e) {
			// No store either: report, the error log line is all there is.
		}
		return true;
	}

	/** Start a new request's reporting (a long-lived process calls this between items). */
	public static function newRequest(): void {
		self::$reported = array();
		self::$memo = array();
	}

	// ── Helpers for the facts ────────────────────────────────────────

	/** A key's fingerprint for a fact: SHA-256 of the public key as stored, or NO_VAULT_YET. */
	public static function fingerprint(?string $public_key): string {
		if ($public_key === null || $public_key === '') {
			return self::NO_VAULT_YET;
		}
		return hash('sha256', $public_key);
	}

	/**
	 * The store's entry for an address: an HMAC under the anchor key, since
	 * addresses are guessable. $normalised is the address as the router finds
	 * a mailbox by it.
	 */
	public static function addressHash(string $normalised): string {
		$key = self::key();
		if ($key === null) {
			throw new RuntimeException('FortressAnchor: config/Globalvars_site.php has no secret_box_key.');
		}
		return hash_hmac('sha256', 'address|' . strtolower(trim($normalised)), $key);
	}

	/** Mark a fact type's migration finished: from then on an empty seal is a failure, not "not yet sealed". */
	public static function markMigrated(string $fact): void {
		self::fieldsOf($fact);
		self::store()->setMeta('migrated.' . $fact, (string)time());
		self::$memo = array();
	}

	// ── Drain-owed marks (D3) ────────────────────────────────────────

	/**
	 * The app lowered this row (a domain, a mailbox, a folder): an unseal
	 * pass may act on what it covers until the drain ends. Written before the
	 * commit with no pending entry: a mark left by a lowering that rolled back
	 * sits on a row that still seals, and a pass never acts there.
	 */
	public static function lowered(string $fact, int $row_id): void {
		try {
			self::store()->markDrain($fact, $row_id);
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not mark ' . $fact . ' ' . $row_id . ' as draining: ' . $e->getMessage());
			if (self::ENFORCE) {
				throw new FortressAnchorRefused('This change could not be recorded safely just now. Try again shortly.');
			}
		}
	}

	/** A raise, or a pass that found nothing left after its last batch committed: the drain is over. */
	public static function drained(string $fact, int $row_id): void {
		try {
			self::store()->clearDrain($fact, $row_id);
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not end the drain of ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * May an unseal pass act on sealed content this row covers? Only where the
	 * app lowered it. A row moved by hand into a lowered pair is unsealed only
	 * while that pair drains; one moved into a pair that was never lowered is
	 * reported (and, once refusing, left sealed). Before the rollout marks the
	 * drains already under way, a missing mark is logged apart, not counted.
	 */
	public static function mayDrain(string $fact, int $row_id, int $owner_user_id = 0): bool {
		try {
			if (self::store()->hasDrain($fact, $row_id)) {
				return true;
			}
			$migrated = self::store()->getMeta('migrated.drains') !== null;
		} catch (\Throwable $e) {
			error_log('[fortress-anchor] could not read the drain mark of ' . $fact . ' ' . $row_id . ': ' . $e->getMessage());
			return !self::ENFORCE;
		}
		if (!$migrated) {
			if (!isset(self::$reported['unmarked:' . $fact . ':' . $row_id])) {
				self::$reported['unmarked:' . $fact . ':' . $row_id] = true;
				if (self::firstTodayOnNode('unmarked_drain.' . $fact . '.' . $row_id)) {
					error_log('[fortress-anchor] not yet marked as draining: ' . $fact . ' ' . $row_id);
				}
			}
			return !self::ENFORCE;
		}
		return !self::failed($fact, $row_id, self::UNMARKED_DRAIN, $owner_user_id);
	}

	/** The rollout has marked every drain under way: from now on a missing mark is a failure. */
	public static function markDrainsMigrated(): void {
		self::store()->setMeta('migrated.drains', (string)time());
	}

	public static function store(): FortressAnchorStore {
		return FortressAnchorStore::instance();
	}

	/** @return string[] */
	public static function fieldsOf(string $fact): array {
		if (!isset(self::FACTS[$fact])) {
			throw new InvalidArgumentException('FortressAnchor: no fact type "' . $fact . '".');
		}
		return self::FACTS[$fact][4];
	}

	private static function normaliseScalar($value, string $fact, string $name): ?string {
		if ($value === null) {
			return null;
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}
		if (is_int($value) || is_string($value)) {
			return (string)$value;
		}
		throw new InvalidArgumentException('FortressAnchor: ' . $fact . '.' . $name . ' must be a string, a whole number, a boolean or null.');
	}

	private static function normaliseReaders($readers): array {
		if ($readers === null) {
			return array();
		}
		if (!is_array($readers)) {
			throw new InvalidArgumentException('FortressAnchor: readers is a list of [user id, key fingerprint].');
		}
		$out = array();
		foreach ($readers as $r) {
			if (!is_array($r) || count($r) !== 2 || !is_int($r[0] ?? null) || !is_string($r[1] ?? null)) {
				throw new InvalidArgumentException('FortressAnchor: each reader is [user id, key fingerprint].');
			}
			if (isset($out[(int)$r[0]])) {
				throw new InvalidArgumentException('FortressAnchor: reader ' . (int)$r[0] . ' is listed twice.');
			}
			$out[(int)$r[0]] = array((string)$r[0], (string)$r[1]);
		}
		ksort($out, SORT_NUMERIC);
		return array_values($out);
	}

	private static function b64url(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}
}
