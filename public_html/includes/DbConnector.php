<?php
/**
 * @version 1.14 - connect(): a login setting missing from the config file is named, not asked of the database being opened
 * @version 1.13 - set_test_mode() holds the test database (TestDatabaseHelper::hold()), so no rebuild replaces it underneath
 * @version 1.12 - a link a web request opens carries PostgreSQL time limits (WEB_LIMITS); lift_time_limits() and
 *                without_time_limits() are for a page whose work, or whose wait, is long on purpose
 * @version 1.11 - open_transaction_on(): a link the server has closed holds no transaction, so transaction() and
 *                savepoint() rethrow the error that ended the work, and none is reported left open
 * @version 1.10 - the misspelt _destruct() that never ran is gone
 * @version 1.9 - savepoint_release() lets the anchor's savepoint mark go (reviewer2 R12)
 * @version 1.8 - savepoint() and savepoint_begin/release/rollback: every savepoint, and the anchor's entries with it
 * @version 1.7 - handle_query_error() is declared never and get_instance() returns self
 * @version 1.6 - connect(): over PostgreSQL's unix socket (config file db_socket_dir), TCP when it is
 *                missing or refuses the link
 * @version 1.5 - end_abandoned_transaction(): a transaction still open when the process ends, or
 *                when an uncaught error is about to be recorded, is logged and rolled back
 * @version 1.4 - transaction(): run work in one transaction that rolls back on any throw, Error
 *                included, and joins a transaction its caller already opened
 * @version 1.3 - fetch_query_row(): the row an executed statement returned, for UPDATE ... RETURNING
 * @version 1.2 - in_test_mode(): whether the links point at the test or the live database now, for work queued to run later
 * @version 1.1 - reconnect(): rebuild the current mode's link, for a long-running CLI process
 *                whose connection died under it
 */
require_once(__DIR__ . '/Globalvars.php');
require_once(__DIR__ . '/GuardedPdo.php');

//class SystemDatabaseException extends PDOException {}

class DbConnector {
	private static $instance;
	private $dblink;
	private $dblink_test;
	private $test_mode;
	private $test_mode_was_used = false;
	private $current_query;
	public $query_history = array();
	public $last_query_params = array();

	private function __construct() {
		$this->test_mode = false;
		$this->dblink = self::connect('');
		register_shutdown_function([self::class, 'end_abandoned_transaction'], 'the end of the process');
	}

	/**
	 * The class a link is built from. Always GuardedPdo in production code; the
	 * request profiler (maintenance_scripts/dev_tools/profile_request.php) sets
	 * a GuardedPdo subclass that times each statement.
	 */
	private static $link_class = 'GuardedPdo';

	/** How long a socket that could not be used is left alone before it is tried again. */
	const SOCKET_RETRY_SECONDS = 600;

	/**
	 * How long PostgreSQL lets a web request's link wait, in milliseconds.
	 *
	 * PHP's max_execution_time does not count time spent waiting on the
	 * database, and a site has as few as five PHP workers, so a handful of
	 * stuck queries would otherwise hold every one of them.
	 *
	 *   statement_timeout  one query, time spent waiting for a lock included
	 *                      (SQLSTATE 57014)
	 *   lock_timeout       one wait for a lock, an advisory lock included
	 *                      (SQLSTATE 55P03)
	 *   idle_in_transaction_session_timeout
	 *                      a transaction left open with nothing running in it.
	 *                      PostgreSQL closes the link, so it is longer than any
	 *                      outside call a page makes (a card charge waits 80
	 *                      seconds). A link idle outside a transaction has no
	 *                      limit: checkout holds advisory locks on one while a
	 *                      card is charged.
	 *
	 * The command line (upgrades, backups, scheduled tasks, workers) has none.
	 */
	const WEB_LIMITS = array(
		'statement_timeout' => 60000,
		'lock_timeout' => 30000,
		'idle_in_transaction_session_timeout' => 300000,
	);

	private static $limits_lifted = false;

	/** The time limits a link opened now carries, by PostgreSQL setting name; none on the command line. */
	public static function time_limits(): array {
		return (GuardedPdo::$sapi === 'cli' || self::$limits_lifted) ? array() : self::WEB_LIMITS;
	}

	/**
	 * No time limits for the rest of this process, on any link. For a page
	 * whose whole job may be long: a schema update, a scheduled task run now.
	 */
	public static function lift_time_limits(): void {
		if (self::time_limits() === array()) {
			return;
		}
		if (self::$instance instanceof self) {
			foreach (array(self::$instance->dblink, self::$instance->dblink_test) as $link) {
				if ($link) {
					self::set_limits_off($link);
				}
			}
		}
		self::$limits_lifted = true;
	}

	/**
	 * Run $work with no time limits on the current link, then put them back.
	 * Returns what $work returns; rethrows what it throws. For a wait that may
	 * rightly be long: a lock whose holder is moving a large file. On the
	 * command line, which has no limits, $work just runs.
	 */
	public static function without_time_limits(callable $work) {
		if (self::time_limits() === array()) {
			return $work();
		}
		$link = self::get_instance()->get_db_link();
		self::set_limits_off($link);
		try {
			return $work();
		} finally {
			try {
				foreach (array_keys(self::WEB_LIMITS) as $name) {
					$link->exec('RESET ' . $name);
				}
			} catch (PDOException $e) {
				// A transaction $work's error ended takes no command: rolling it
				// back undoes the change with it. $work's own error stands.
			}
		}
	}

	private static function set_limits_off(PDO $link): void {
		foreach (array_keys(self::WEB_LIMITS) as $name) {
			$link->exec('SET ' . $name . ' = 0');
		}
	}

	/** $limits as a DSN's options, so a link has them from its first statement and RESET returns to them. */
	private static function dsn_options(array $limits): string {
		$options = array();
		foreach ($limits as $name => $milliseconds) {
			$options[] = '-c ' . $name . '=' . (int)$milliseconds;
		}
		return $options ? " options='" . implode(' ', $options) . "'" : '';
	}

	/**
	 * Open a link to the live database ($suffix '') or the test one ('_test').
	 *
	 * GuardedPdo is a PDO — everything downstream is unchanged — that runs the
	 * hot-turn rule over every write. See includes/SealedEgressGuard.php.
	 * Credentials go in as constructor arguments, never in the DSN: PDO quotes
	 * them for libpq, whereas a password pasted into the DSN has to avoid
	 * spaces, quotes and backslashes to survive the parse.
	 *
	 * The database runs beside the web server, so the link goes over
	 * PostgreSQL's unix socket, which connects faster than TCP to localhost.
	 * Where the socket is missing or refuses the link, TCP is used.
	 */
	private static function connect($suffix) {
		$settings = Globalvars::get_instance();
		$class = self::$link_class;
		// Never get_setting(): it asks the database, which is what is being opened.
		$login = array();
		foreach (array('dbname', 'dbusername', 'dbpassword') as $name) {
			$value = $settings->held_setting($name . $suffix);
			// A blank password is PostgreSQL's to judge: a sign-in by peer needs none.
			if ($value === null || ($value === '' && $name !== 'dbpassword')) {
				throw new RuntimeException("The site's config file (config/Globalvars_site.php) does not set '" . $name . $suffix . "', so the database cannot be opened.");
			}
			$login[$name] = (string)$value;
		}
		$database = ' port=5432 dbname=' . $login['dbname'] . self::dsn_options(self::time_limits());
		$username = $login['dbusername'];
		$password = $login['dbpassword'];
		$link = null;
		$socket_dir = self::socket_dir();
		if ($socket_dir !== '') {
			try {
				$link = new $class('pgsql:host=' . $socket_dir . $database, $username, $password);
			} catch (PDOException $e) {
				self::socket_unusable($socket_dir, $e->getMessage());
			}
		}
		if ($link === null) {
			$link = new $class('pgsql:host=localhost' . $database, $username, $password);
		}
		$link->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		return $link;
	}

	/**
	 * The directory holding PostgreSQL's socket, or '' to connect over TCP.
	 *
	 * From the config file's db_socket_dir (default /var/run/postgresql; blank
	 * means TCP only). Read from the config file alone: this runs while the
	 * first link is being opened, so it cannot ask the database. '' as well
	 * when the socket file is not there, or was found unusable within the last
	 * SOCKET_RETRY_SECONDS.
	 */
	private static function socket_dir(): string {
		$dir = Globalvars::get_instance()->config_file_setting('db_socket_dir', '/var/run/postgresql');
		$dir = rtrim(trim((string)$dir), '/');
		if ($dir === '' || !preg_match('#^/[A-Za-z0-9_./-]+$#', $dir)) {
			return '';
		}
		try {
			if (RamStore::exists(self::socket_flag($dir))) {
				return '';
			}
		} catch (Throwable $e) {
			// No shared memory to ask: the socket is tried.
		}
		if (!@file_exists($dir . '/.s.PGSQL.5432')) {
			self::socket_unusable($dir, 'no socket file there');
			return '';
		}
		return $dir;
	}

	private static function socket_flag(string $dir): string {
		return 'db_socket_unusable:' . md5($dir);
	}

	/**
	 * Remember, for every process of this site, that the socket cannot be
	 * used, so the following requests go straight to TCP. Logged when first
	 * noticed, not on every request; where there is no shared memory to
	 * remember it in, the fallback is silent.
	 */
	private static function socket_unusable(string $dir, string $why): void {
		try {
			$flag = self::socket_flag($dir);
			if (!RamStore::exists($flag) && RamStore::set($flag, 1, self::SOCKET_RETRY_SECONDS)) {
				error_log('[DbConnector] PostgreSQL socket in ' . $dir . ' is not usable (' . $why
					. '); connecting over TCP and trying the socket again in ' . self::SOCKET_RETRY_SECONDS . ' seconds');
			}
		} catch (Throwable $e) {
			// Remembering is a saving, never a condition of connecting.
		}
	}

	/**
	 * Replace the current mode's link with a fresh one, from the same settings.
	 *
	 * For a long-running CLI process whose connection died under it — a backup
	 * that ran for an hour while PostgreSQL restarted — and which still has a
	 * row to write about it. Not a retry policy: nothing that runs inside a web
	 * request calls this, and a caller that does calls it once. Statements
	 * prepared on the old link are not carried over.
	 */
	public function reconnect() {
		if ($this->test_mode) {
			$this->dblink_test = NULL;
			$this->dblink_test = self::connect('_test');
		} else {
			$this->dblink = NULL;
			$this->dblink = self::connect('');
		}
		return true;
	}

	public static function get_instance(): self {
		if (!self::$instance instanceof self) {
			self::$instance = new self;
		}
		return(self::$instance);
	}

	// A bunch of helper functions taking advantage of the fact this database connection is a
	// singleton and we are always dealing with the one instance of it
	public static function GetPreparedStatement($sql) {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		return $dblink->prepare($sql);
	}

	public static function BeginTransaction() {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$dblink->beginTransaction();
	}

	public static function Commit() {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$dblink->commit();
	}
	
	public function prepare_query($sql){
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();	
		$this->current_query = $dblink->prepare($sql);
	}
	
	public function bind_value($name, $value, $type){
		$q = $this->current_query;
		if(is_null($value)) {
			$this->last_query_params[$name] = 'NULL';
		}
		else if($value === '') {
			$this->last_query_params[$name] = "''";
		}
		else if($value === FALSE) {
			$this->last_query_params[$name] = "FALSE";
		}
		else if($value === TRUE) {
			$this->last_query_params[$name] = "TRUE";
		}
		else  {
			$this->last_query_params[$name] = "$value";
		}
		$q->bindValue($name, $value, $type);
		return true;
	}
	
	/** How many recent statements the error-context history keeps. */
	const QUERY_HISTORY_LIMIT = 50;

	public function execute_query() {
		$q = $this->current_query;
		// Record the SQL text, not the PDOStatement. A statement holds a
		// reference to the connection that prepared it, so keeping the objects
		// pinned every connection ever opened alive — a process that switches
		// test mode repeatedly (the model suite does it once per class) then
		// exhausted max_connections part-way through. The only consumer is
		// error context via print_r, which read the query string anyway.
		$sql = $q->queryString;
		if (!in_array($sql, $this->query_history, true)) {
			$this->query_history[] = $sql;
			if (count($this->query_history) > self::QUERY_HISTORY_LIMIT) {
				array_shift($this->query_history);
			}
		}
		$q->execute();
		return true;
	}

	/** The next row the last executed statement returned, or false when it returned none. */
	public function fetch_query_row() {
		return $this->current_query->fetch(PDO::FETCH_ASSOC);
	}

	public static function Rollback() {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();
		$dblink->rollBack();
	}

	/**
	 * Run $work in one transaction and return what it returns.
	 *
	 * Commits when $work returns. Rolls back when it throws anything, a PHP
	 * Error (TypeError, an undefined method) as well as an Exception, then
	 * rethrows: a transaction left open keeps its row locks, and whatever the
	 * request writes afterwards joins it and is lost when the connection
	 * closes. Called while a transaction is already open, $work runs inside
	 * that one, and committing or rolling back is left to whoever opened it.
	 *
	 * $work gets the PDO link. Catch what you mean to report outside the call;
	 * the rollback has already happened by then.
	 */
	public static function transaction(callable $work) {
		$dblink = self::get_instance()->get_db_link();
		if ($dblink->inTransaction()) {
			return $work($dblink);
		}
		$dblink->beginTransaction();
		try {
			$result = $work($dblink);
			$dblink->commit();
			return $result;
		} catch (Throwable $e) {
			if (self::open_transaction_on($dblink)) {
				try {
					$dblink->rollBack();
				} catch (PDOException $lost) {
					// The link was dead and nothing had noticed: the work's own error stands.
					if (self::open_transaction_on($dblink)) { throw $lost; }
				}
			}
			throw $e;
		}
	}

	/**
	 * Is there a transaction on this link to roll back? On a link the server
	 * has closed, PDO's inTransaction() answers yes, though whatever was open
	 * there ended with the connection.
	 */
	private static function open_transaction_on(PDO $link): bool {
		return $link->inTransaction() && $link->getAttribute(PDO::ATTR_CONNECTION_STATUS) !== 'Bad connection.';
	}

	/**
	 * Run $work behind a savepoint inside the caller's open transaction, so a
	 * refusal takes back $work alone; outside a transaction, $work just runs.
	 * Returns what $work returns; rethrows what it throws.
	 *
	 * Every savepoint goes through here (or savepoint_begin/release/rollback):
	 * a rollback to a savepoint must also drop the Fortress anchor's pending
	 * seal replacements written since it began, because the anchor names the
	 * top-level transaction, which may still commit
	 * (specs/fortress_new_material_anchors.md, Savepoints).
	 */
	public static function savepoint(string $name, callable $work) {
		$db = self::get_instance()->get_db_link();
		if (!$db->inTransaction()) {
			return $work($db);
		}
		$mark = self::savepoint_begin($name);
		try {
			$result = $work($db);
		} catch (Throwable $e) {
			self::savepoint_rollback($name, $mark);
			throw $e;
		}
		self::savepoint_release($name, $mark);
		return $result;
	}

	/** Open a savepoint in the current transaction; returns the mark savepoint_rollback() needs. */
	public static function savepoint_begin(string $name): int {
		if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name)) {
			throw new InvalidArgumentException('DbConnector: a savepoint name is lower-case letters, digits and underscores.');
		}
		$mark = FortressAnchor::savepointMark();
		self::get_instance()->get_db_link()->exec('SAVEPOINT ' . $name);
		return $mark;
	}

	/** Release the savepoint; $mark (from savepoint_begin()) is let go with it. */
	public static function savepoint_release(string $name, int $mark = 0): void {
		self::get_instance()->get_db_link()->exec('RELEASE SAVEPOINT ' . $name);
		FortressAnchor::forgetMark($mark);
	}

	/** Roll back to the savepoint (when the transaction is still there) and drop what the anchor wrote since $mark. */
	public static function savepoint_rollback(string $name, int $mark): void {
		$db = self::get_instance()->get_db_link();
		if (self::open_transaction_on($db)) {
			try {
				$db->exec('ROLLBACK TO SAVEPOINT ' . $name);
			} catch (PDOException $lost) {
				if (self::open_transaction_on($db)) { throw $lost; }
			}
		}
		FortressAnchor::rolledBackTo($mark);
	}

	/**
	 * Roll back a transaction nothing is going to finish, and log that it happened.
	 *
	 * Nothing carries a transaction past an uncaught error or the end of the
	 * process, so one still open there was leaked by the code that opened it.
	 * Its writes are lost either way, but anything written after it (the error
	 * row the error page links to, a dying task's status) would join it and be
	 * lost too. Runs at shutdown, and first thing wherever something is about
	 * to be recorded about a failure. $where names that place in the
	 * TRANSACTION_LEFT_OPEN line. Never connects just to look; returns whether
	 * a transaction was open.
	 */
	public static function end_abandoned_transaction($where) {
		if (!self::$instance instanceof self) {
			return false;
		}
		if (isset($_SERVER['REQUEST_URI'])) {
			$request = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . GuardedPdo::addressShown((string)$_SERVER['REQUEST_URI']);
		} else {
			$request = implode(' ', array_slice($_SERVER['argv'] ?? [], 0, 2));
		}
		$ended = false;
		foreach ([self::$instance->dblink, self::$instance->dblink_test] as $link) {
			if (!$link) {
				continue;
			}
			try {
				if (!self::open_transaction_on($link)) {
					continue;
				}
				$link->rollBack();
				$ended = true;
				error_log('TRANSACTION_LEFT_OPEN at ' . $where . ' (' . $request . '): rolled back');
			} catch (Throwable $e) {
				error_log('TRANSACTION_LEFT_OPEN at ' . $where . ' (' . $request . '): the rollback failed: ' . $e->getMessage());
			}
		}
		return $ended;
	}

	public function get_db_link() {
		if($this->test_mode){
			return $this->dblink_test;
		}
		else{
			return $this->dblink;
		}
	}

	public function set_test_mode() {
		// Before the connection: a rebuild replaces the database and ends every link to it.
		TestDatabaseHelper::hold();
		$this->dblink_test = self::connect('_test');
		$this->test_mode = true;
		// The next setting read is the test database's, not a copy of the live table.
		Globalvars::forget_stored_settings();
		$this->test_mode_was_used = true;
		return true;
	}

	/**
	 * Whether this process ever entered test mode, regardless of whether it has
	 * since closed it. Lets the test harness refuse a test-db-tier suite whose
	 * writes silently went to the live database.
	 */
	public function test_mode_was_used() {
		return $this->test_mode_was_used;
	}

	/**
	 * Whether the link points at the test database right now. Work queued to run
	 * later (a deferred blob reclaim) records it, so it never runs on the other
	 * database once test mode has closed.
	 */
	public function in_test_mode() {
		return (bool)$this->test_mode;
	}

	public function close_test_mode() {
		$this->test_mode = false;
		Globalvars::forget_stored_settings();
		// Release the connection set_test_mode() opened. Dropping the last
		// reference is what actually closes a PDO handle; leaving it set meant
		// every open/close cycle held a server connection until the process
		// ended, so a run that switches test mode many times (the model suite
		// does it once per class) exhausts max_connections part-way through.
		$this->dblink_test = NULL;
		return true;
	}

	function handle_query_error($e): never {
		require_once(__DIR__ . '/ErrorClasses.php');
		
		$error_context = "DATABASE ERROR CONTEXT:\n";
		
		// Include last query parameters (already collected!)
		if(count($this->last_query_params)){
			$error_context .= "\nLast Query Parameters:\n";
			foreach($this->last_query_params as $param => $value) {
				$error_context .= "  $param => $value\n";
			}
		}
		
		// Create DatabaseException with context
		$dbException = new DatabaseException($e->getMessage(), (int)$e->getCode(), $e);
		$dbException->setContext(['query_params' => $this->last_query_params]);
		
		throw $dbException;
	}
}

?>
