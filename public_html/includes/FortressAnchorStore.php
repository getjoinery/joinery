<?php
/**
 * FortressAnchorStore — what the Fortress anchor keeps outside PostgreSQL
 * (specs/fortress_new_material_anchors.md § 3).
 *
 * A seal proves the server wrote a row once, not that the row is still
 * current. Someone holding an old copy of a row could put it back, seal and
 * all. So every seal that is replaced, and the last seal of every sealed row
 * deleted, is RETIRED here, and a check refuses a retired seal. This file also
 * keeps the two sets a missing row would otherwise erase without trace: the
 * Fortress addresses and the Fortress file ids. And it keeps the vault proof
 * records of clients that have no PHP session.
 *
 * It is an SQLite database in the site's own private storage folder, which a
 * database-only attacker cannot reach. Every entry is a hash or an id. Nothing
 * is ever pruned: a pruned entry is one that could be put back.
 *
 * ORDER AGAINST THE DATABASE COMMIT. A replacement is written here BEFORE the
 * PostgreSQL commit, as a pending entry naming the row, its old seal, its new
 * seal and the writer's transaction id (txid_current()). It is resolved by
 * asking PostgreSQL what became of that transaction (txid_status()), never by
 * reading the row, whose seal could be anyone's copy:
 *   - committed    -> the old seal is retired
 *   - aborted      -> the entry is dropped; the old seal stays live
 *   - in progress  -> the entry is left alone
 * A transaction too old for PostgreSQL to report (null) is treated as
 * committed: retiring a seal that turned out live only makes things stricter.
 * The writer resolves its entries right after its outermost commit; a check
 * resolves what it meets; a sweep resolves the rest.
 *
 * ONE STORE PER DATABASE. The live and the test database each have their
 * own file, so a check against one never resolves an entry of the other.
 *
 * @version 1.7 - processes that make the store at the same moment wait for each other
 *   (useWriteAheadLog()); a database name may hold a hyphen
 * @version 1.6 - putProof() drops spent and expired proof records and keeps at most $max_open per
 *   credential (reviewer2 WP2 B3)
 * @version 1.5 - address_of: the address listed for each mailbox
 * @version 1.4 - drain-owed marks (markDrain(), hasDrain(), clearDrain(); spec D3)
 * @version 1.3 - chmods only a store file it just created (another user's file refuses it)
 * @version 1.2 - the database name is asked once per connection (reviewer2 M3)
 * @version 1.1 - pending entries resolve by the writer's transaction id; one store per database
 * @version 1.0
 */
class FortressAnchorStore {

	const DIR = 'storage/fortress_anchor';

	/** What a deleted row's "new seal" is recorded as. */
	const DELETED = '-deleted-';

	const BUSY_TIMEOUT_MS = 5000;

	/** SQLite's code for 'database is locked'. */
	const SQLITE_BUSY = 5;

	/** @var SQLite3 */
	private $db;

	/** @var string */
	private $path;

	/** @var array<string, FortressAnchorStore> one per database name */
	private static $by_database = array();

	/** @var string|null a test's scratch store path, which wins; opened on first use */
	private static $override_path = null;

	/** @var FortressAnchorStore|null */
	private static $override = null;

	/** The store of the database this process is talking to now. */
	public static function instance(): self {
		if (self::$override_path !== null) {
			if (self::$override === null) {
				self::$override = new self(self::$override_path);
			}
			return self::$override;
		}
		$database = self::currentDatabase();
		if (!isset(self::$by_database[$database])) {
			self::$by_database[$database] = new self(self::pathFor($database));
		}
		return self::$by_database[$database];
	}

	/** Tests point the store at a scratch file. Null puts the database's own store back. */
	public static function useForTest(?string $path): void {
		self::$override_path = $path;
		self::$override = null;
	}

	public static function pathFor(string $database): string {
		// A name that cannot leave the folder; an older site's may hold a hyphen.
		if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_-]{0,62}$/D', $database)) {
			throw new RuntimeException('FortressAnchorStore: unexpected database name.');
		}
		return rtrim((string)PathHelper::getSiteRoot(), '/') . '/' . self::DIR . '/' . $database . '.sqlite';
	}

	/** @var WeakMap|null database name by connection object; a freed connection drops out */
	private static $database_of = null;

	/** The name of the database the current connection talks to, asked once per connection. */
	private static function currentDatabase(): string {
		$link = DbConnector::get_instance()->get_db_link();
		if (self::$database_of === null) {
			self::$database_of = new WeakMap();
		}
		if (!isset(self::$database_of[$link])) {
			self::$database_of[$link] = (string)$link->query('SELECT current_database()')->fetchColumn();
		}
		return self::$database_of[$link];
	}

	public function __construct(string $path) {
		if (!class_exists('SQLite3')) {
			throw new RuntimeException('FortressAnchorStore: the sqlite3 extension is not loaded.');
		}
		$dir = dirname($path);
		if (!is_dir($dir)) {
			if (!@mkdir($dir, 0770, true) && !is_dir($dir)) {
				throw new RuntimeException('FortressAnchorStore: could not create ' . $dir . '.');
			}
			// Setgid, as the mail index's folder: php-fpm and the CLI both write here.
			@chmod($dir, 02770);
		}
		$this->path = $path;
		$fresh = !file_exists($path);
		$this->db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
		$this->db->enableExceptions(true);
		$this->db->busyTimeout(self::BUSY_TIMEOUT_MS);
		if ($fresh) {
			// Only the process that made the file may change its mode; php-fpm
			// and the CLI run as different users and open each other's.
			@chmod($path, 0660);
		}
		$this->useWriteAheadLog();
		$this->db->exec('PRAGMA synchronous = FULL');
		$this->db->exec('CREATE TABLE IF NOT EXISTS retired (h TEXT PRIMARY KEY, at INTEGER NOT NULL)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS pending (id INTEGER PRIMARY KEY AUTOINCREMENT,
			tbl TEXT NOT NULL, row_id INTEGER NOT NULL, old_h TEXT NOT NULL, new_h TEXT NOT NULL, xid TEXT NOT NULL, at INTEGER NOT NULL)');
		$this->db->exec('CREATE INDEX IF NOT EXISTS pending_row ON pending (tbl, row_id)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS addresses (h TEXT PRIMARY KEY, at INTEGER NOT NULL)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS files (fil_id INTEGER PRIMARY KEY, at INTEGER NOT NULL)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS proofs (id TEXT PRIMARY KEY, credential TEXT NOT NULL,
			change_h TEXT NOT NULL, bytes_h TEXT NOT NULL, expires INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0)');
		$this->db->exec('CREATE INDEX IF NOT EXISTS proofs_credential ON proofs (credential, expires)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS address_of (row_id INTEGER PRIMARY KEY, h TEXT NOT NULL)');
		$this->db->exec('CREATE TABLE IF NOT EXISTS drains (fact TEXT NOT NULL, row_id INTEGER NOT NULL, at INTEGER NOT NULL,
			PRIMARY KEY (fact, row_id))');
	}

	/**
	 * Write-ahead logging, so a check never waits for a write. SQLite does not
	 * wait its busy time for this one statement: it reads the file, then writes
	 * in it, and while another process is writing in the file it has just made
	 * the answer is 'database is locked' at once, and the write this store was
	 * opened for would be lost. So it is asked again until that time is up. In a
	 * file that has it already it changes nothing.
	 */
	private function useWriteAheadLog(): void {
		$until = microtime(true) + self::BUSY_TIMEOUT_MS / 1000;
		while (true) {
			try {
				$this->db->exec('PRAGMA journal_mode = WAL');
				return;
			} catch (\Exception $e) {
				if ($this->db->lastErrorCode() !== self::SQLITE_BUSY || microtime(true) >= $until) {
					throw $e;
				}
				usleep(random_int(1000, 10000));
			}
		}
	}

	public function path(): string {
		return $this->path;
	}

	/** The store never keeps a seal itself, only its hash. */
	public static function hashOf(string $seal): string {
		return hash('sha256', $seal);
	}

	// ── Retired seals ────────────────────────────────────────────────

	public function isRetired(string $seal): bool {
		$q = $this->db->prepare('SELECT 1 FROM retired WHERE h = :h');
		$q->bindValue(':h', self::hashOf($seal), SQLITE3_TEXT);
		return $q->execute()->fetchArray(SQLITE3_NUM) !== false;
	}

	private function retireHash(string $h, int $now): void {
		$q = $this->db->prepare('INSERT OR IGNORE INTO retired (h, at) VALUES (:h, :at)');
		$q->bindValue(':h', $h, SQLITE3_TEXT);
		$q->bindValue(':at', $now, SQLITE3_INTEGER);
		$q->execute();
	}

	/** Retire a seal now. For a seal nothing will ever write again (a test, the re-seal command's old state). */
	public function retire(string $seal): void {
		$this->retireHash(self::hashOf($seal), time());
	}

	/**
	 * Record, before the database commit, that $old_seal on ($table, $row_id)
	 * is being replaced by $new_seal (or deleted: FortressAnchorStore::DELETED)
	 * in transaction $xid (txid_current()). Returns the entry id.
	 */
	public function beginReplace(string $table, int $row_id, string $old_seal, string $new_seal, string $xid): int {
		if (!preg_match('/^[0-9]{1,20}$/', $xid)) {
			throw new InvalidArgumentException('FortressAnchorStore: a transaction id is a whole number.');
		}
		$q = $this->db->prepare('INSERT INTO pending (tbl, row_id, old_h, new_h, xid, at) VALUES (:t, :r, :o, :n, :x, :at)');
		$q->bindValue(':t', $table, SQLITE3_TEXT);
		$q->bindValue(':r', $row_id, SQLITE3_INTEGER);
		$q->bindValue(':o', self::hashOf($old_seal), SQLITE3_TEXT);
		$q->bindValue(':n', $new_seal === self::DELETED ? self::DELETED : self::hashOf($new_seal), SQLITE3_TEXT);
		$q->bindValue(':x', $xid, SQLITE3_TEXT);
		$q->bindValue(':at', time(), SQLITE3_INTEGER);
		$q->execute();
		return (int)$this->db->lastInsertRowID();
	}

	/**
	 * Pending entries: those on one row, those with given ids, or all.
	 *
	 * @return array<int, array{id:int, tbl:string, row_id:int, xid:string}>
	 */
	public function pending(?string $table = null, ?int $row_id = null, ?array $ids = null): array {
		if ($ids !== null) {
			$ids = array_values(array_filter(array_map('intval', $ids)));
			if (!$ids) {
				return array();
			}
			$res = $this->db->query('SELECT id, tbl, row_id, xid FROM pending WHERE id IN (' . implode(',', $ids) . ')');
		} elseif ($table !== null) {
			$q = $this->db->prepare('SELECT id, tbl, row_id, xid FROM pending WHERE tbl = :t AND row_id = :r');
			$q->bindValue(':t', $table, SQLITE3_TEXT);
			$q->bindValue(':r', (int)$row_id, SQLITE3_INTEGER);
			$res = $q->execute();
		} else {
			$res = $this->db->query('SELECT id, tbl, row_id, xid FROM pending');
		}
		$out = array();
		while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
			$out[] = array('id' => (int)$row['id'], 'tbl' => (string)$row['tbl'],
				'row_id' => (int)$row['row_id'], 'xid' => (string)$row['xid']);
		}
		return $out;
	}

	/**
	 * Settle one entry by what became of its transaction: 'committed' (or
	 * null, too old to report) retires the old seal; 'aborted' drops the
	 * entry; 'in progress' leaves it.
	 */
	public function resolveEntry(int $id, ?string $status): void {
		if ($status === 'in progress') {
			return;
		}
		$q = $this->db->prepare('SELECT old_h FROM pending WHERE id = :id');
		$q->bindValue(':id', $id, SQLITE3_INTEGER);
		$row = $q->execute()->fetchArray(SQLITE3_ASSOC);
		if ($row === false) {
			return;
		}
		$this->db->exec('BEGIN IMMEDIATE');
		try {
			if ($status !== 'aborted') {
				$this->retireHash((string)$row['old_h'], time());
			}
			$this->drop($id);
			$this->db->exec('COMMIT');
		} catch (\Throwable $e) {
			$this->db->exec('ROLLBACK');
			throw $e;
		}
	}

	public function pendingCount(): int {
		return (int)$this->db->querySingle('SELECT COUNT(*) FROM pending');
	}

	private function drop(int $id): void {
		$q = $this->db->prepare('DELETE FROM pending WHERE id = :id');
		$q->bindValue(':id', $id, SQLITE3_INTEGER);
		$q->execute();
	}

	// ── The Fortress address set (§ 4) ───────────────────────────────

	/** $h is FortressAnchor::addressHash(): an HMAC under the anchor key, never a bare address. */
	public function addAddress(string $h): void {
		$q = $this->db->prepare('INSERT OR IGNORE INTO addresses (h, at) VALUES (:h, :at)');
		$q->bindValue(':h', $h, SQLITE3_TEXT);
		$q->bindValue(':at', time(), SQLITE3_INTEGER);
		$q->execute();
	}

	public function hasAddress(string $h): bool {
		$q = $this->db->prepare('SELECT 1 FROM addresses WHERE h = :h');
		$q->bindValue(':h', $h, SQLITE3_TEXT);
		return $q->execute()->fetchArray(SQLITE3_NUM) !== false;
	}

	/** Only a proven lowering, a proven address change, or the loud mailbox delete takes one off. */
	public function removeAddress(string $h): void {
		$q = $this->db->prepare('DELETE FROM addresses WHERE h = :h');
		$q->bindValue(':h', $h, SQLITE3_TEXT);
		$q->execute();
	}

	/** The address listed for a mailbox, so the app's own rename, lowering or delete can take it off. */
	public function addressOf(int $row_id): ?string {
		$q = $this->db->prepare('SELECT h FROM address_of WHERE row_id = :id');
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		$r = $q->execute()->fetchArray(SQLITE3_NUM);
		return $r === false ? null : (string)$r[0];
	}

	public function setAddressOf(int $row_id, ?string $h): void {
		if ($h === null) {
			$q = $this->db->prepare('DELETE FROM address_of WHERE row_id = :id');
		} else {
			$q = $this->db->prepare('INSERT OR REPLACE INTO address_of (row_id, h) VALUES (:id, :h)');
			$q->bindValue(':h', $h, SQLITE3_TEXT);
		}
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		$q->execute();
	}

	/** Whether another mailbox has the same address listed (a domain with two rows of one name). */
	public function addressListedForOther(string $h, int $row_id): bool {
		$q = $this->db->prepare('SELECT 1 FROM address_of WHERE h = :h AND row_id <> :id');
		$q->bindValue(':h', $h, SQLITE3_TEXT);
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		return $q->execute()->fetchArray(SQLITE3_NUM) !== false;
	}

	// ── The Fortress file set (§ 1) ──────────────────────────────────

	public function addFile(int $fil_id): void {
		$q = $this->db->prepare('INSERT OR IGNORE INTO files (fil_id, at) VALUES (:id, :at)');
		$q->bindValue(':id', $fil_id, SQLITE3_INTEGER);
		$q->bindValue(':at', time(), SQLITE3_INTEGER);
		$q->execute();
	}

	public function hasFile(int $fil_id): bool {
		$q = $this->db->prepare('SELECT 1 FROM files WHERE fil_id = :id');
		$q->bindValue(':id', $fil_id, SQLITE3_INTEGER);
		return $q->execute()->fetchArray(SQLITE3_NUM) !== false;
	}

	/** Only a proven lowering of the file's own level takes one off. A permanent delete never does (K3). */
	public function removeFile(int $fil_id): void {
		$q = $this->db->prepare('DELETE FROM files WHERE fil_id = :id');
		$q->bindValue(':id', $fil_id, SQLITE3_INTEGER);
		$q->execute();
	}

	// ── Drain-owed marks (D3) ────────────────────────────────────────

	/** The app lowered this row: an unseal pass may act on what it covers. Written plainly, before the commit. */
	public function markDrain(string $fact, int $row_id): void {
		$q = $this->db->prepare('INSERT OR REPLACE INTO drains (fact, row_id, at) VALUES (:f, :id, :at)');
		$q->bindValue(':f', $fact, SQLITE3_TEXT);
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		$q->bindValue(':at', time(), SQLITE3_INTEGER);
		$q->execute();
	}

	public function hasDrain(string $fact, int $row_id): bool {
		$q = $this->db->prepare('SELECT 1 FROM drains WHERE fact = :f AND row_id = :id');
		$q->bindValue(':f', $fact, SQLITE3_TEXT);
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		return $q->execute()->fetchArray(SQLITE3_NUM) !== false;
	}

	/** @return int[] the rows of $fact owing a drain now */
	public function drainsOf(string $fact): array {
		$q = $this->db->prepare('SELECT row_id FROM drains WHERE fact = :f ORDER BY row_id');
		$q->bindValue(':f', $fact, SQLITE3_TEXT);
		$res = $q->execute();
		$out = array();
		while ($r = $res->fetchArray(SQLITE3_NUM)) {
			$out[] = (int)$r[0];
		}
		return $out;
	}

	/** A raise, or a pass that found nothing left, ends the drain. */
	public function clearDrain(string $fact, int $row_id): void {
		$q = $this->db->prepare('DELETE FROM drains WHERE fact = :f AND row_id = :id');
		$q->bindValue(':f', $fact, SQLITE3_TEXT);
		$q->bindValue(':id', $row_id, SQLITE3_INTEGER);
		$q->execute();
	}

	// ── Vault proof records of clients with no session (§ 2) ─────────

	/**
	 * Keep a proof record. Spent and expired records go first, from every
	 * credential, and a credential keeps at most $max_open open: its oldest
	 * goes, so the table never grows past what is live.
	 */
	public function putProof(string $id, string $credential, string $change_h, string $bytes_h, int $expires,
			int $max_open = 16, ?int $now = null): void {
		$this->db->exec('BEGIN IMMEDIATE');
		try {
			$d = $this->db->prepare('DELETE FROM proofs WHERE used = 1 OR expires < :now');
			$d->bindValue(':now', $now ?? time(), SQLITE3_INTEGER);
			$d->execute();
			$q = $this->db->prepare('INSERT INTO proofs (id, credential, change_h, bytes_h, expires, used)
				VALUES (:id, :c, :ch, :bh, :e, 0)');
			$q->bindValue(':id', $id, SQLITE3_TEXT);
			$q->bindValue(':c', $credential, SQLITE3_TEXT);
			$q->bindValue(':ch', $change_h, SQLITE3_TEXT);
			$q->bindValue(':bh', $bytes_h, SQLITE3_TEXT);
			$q->bindValue(':e', $expires, SQLITE3_INTEGER);
			$q->execute();
			$c = $this->db->prepare('DELETE FROM proofs WHERE credential = :c AND id NOT IN
				(SELECT id FROM proofs WHERE credential = :c ORDER BY expires DESC, rowid DESC LIMIT :n)');
			$c->bindValue(':c', $credential, SQLITE3_TEXT);
			$c->bindValue(':n', max(1, $max_open), SQLITE3_INTEGER);
			$c->execute();
			$this->db->exec('COMMIT');
		} catch (\Throwable $e) {
			$this->db->exec('ROLLBACK');
			throw $e;
		}
	}

	/** Proof records kept for $credential (tests). */
	public function proofCount(string $credential): int {
		$q = $this->db->prepare('SELECT COUNT(*) FROM proofs WHERE credential = :c');
		$q->bindValue(':c', $credential, SQLITE3_TEXT);
		return (int)$q->execute()->fetchArray(SQLITE3_NUM)[0];
	}

	/**
	 * Take a proof record for one use: returns it and marks it used, or null
	 * when it is unknown, used, expired or belongs to another credential.
	 */
	public function takeProof(string $id, string $credential, ?int $now = null): ?array {
		$this->db->exec('BEGIN IMMEDIATE');
		try {
			$q = $this->db->prepare('SELECT id, credential, change_h, bytes_h, expires, used FROM proofs WHERE id = :id');
			$q->bindValue(':id', $id, SQLITE3_TEXT);
			$row = $q->execute()->fetchArray(SQLITE3_ASSOC);
			if ($row === false || (int)$row['used'] !== 0 || (int)$row['expires'] < ($now ?? time())
				|| !hash_equals((string)$row['credential'], $credential)) {
				$this->db->exec('COMMIT');
				return null;
			}
			$u = $this->db->prepare('UPDATE proofs SET used = 1 WHERE id = :id');
			$u->bindValue(':id', $id, SQLITE3_TEXT);
			$u->execute();
			$this->db->exec('COMMIT');
			return $row;
		} catch (\Throwable $e) {
			$this->db->exec('ROLLBACK');
			throw $e;
		}
	}

	// ── Meta: which fact types the migration has finished ────────────

	public function getMeta(string $k): ?string {
		$q = $this->db->prepare('SELECT v FROM meta WHERE k = :k');
		$q->bindValue(':k', $k, SQLITE3_TEXT);
		$row = $q->execute()->fetchArray(SQLITE3_NUM);
		return $row === false ? null : (string)$row[0];
	}

	public function setMeta(string $k, string $v): void {
		$q = $this->db->prepare('INSERT INTO meta (k, v) VALUES (:k, :v) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
		$q->bindValue(':k', $k, SQLITE3_TEXT);
		$q->bindValue(':v', $v, SQLITE3_TEXT);
		$q->execute();
	}
}
