<?php
/**
 * The session files never turn into objects of a class the session did not
 * put there.
 *
 * The web user writes /var/lib/php/sessions, and PHP's session decoder builds
 * every object a session file names, with every class allowed, before any
 * code of ours runs. So code that ran once in a worker could plant an object
 * in a member's session file, and its magic methods would run in that
 * member's next request, the vault unlock included, with nothing on disk to
 * see (specs/unseal_daemon.md C4). A planted object of a class whose file
 * loads Composer would also switch on the whole vendor tree mid-decode.
 *
 * GuardedSessionHandler reads the file through PHP's own handler, then lists
 * the classes it names with a parser that builds nothing (classesIn()). A
 * session naming any class outside ALLOWED_CLASSES, or that does not parse,
 * is never decoded: the request starts an empty session, so the member signs
 * in again, and the refusal is logged with the class names.
 *
 * Every session in the platform starts through SessionGuard::start(); a test
 * fails on a bare session_start() in production code
 * (tests/security/stored_object_guards_test.php).
 *
 * @version 1.4 - a background request on an id that merely expired gets a fresh session cookie: the cookie is
 *   withheld only from an id rotate() replaced in the last two minutes (retired()). Withheld from every id
 *   with no file, a page left open past the session's life could never call the API again, and each refusal
 *   counted as a failed sign-in
 * @version 1.3 - sessions start in strict mode: an id this server did not issue gets a fresh one
 *   (GuardedSessionHandler::validateId)
 * @version 1.2 - start() starts nothing during a page_probe request: a form built on the probed page raised two
 *                "headers already sent" warnings, and one built before any output would have set a cookie
 *                (home.demona.org, /admin/admin_settings, 2026-12-01)
 * @version 1.1 - a malformed session cookie is forgotten before the session starts
 */
final class SessionGuard {

	/** The only objects a session holds: the flash messages (SessionControl::save_message()). */
	const ALLOWED_CLASSES = array('DisplayMessage');

	private static $installed = false;

	private static $stores_in_files = false;

	/** How long a replaced id is remembered: long enough for a request already on its way. */
	const RETIRED_FOR = 120;

	private static $cookie_withheld = false;

	/**
	 * Start the session with the guard installed. Takes session_start()'s
	 * options and returns what it returns; false, with nothing started, during
	 * a page_probe request.
	 */
	public static function start(array $options = array()): bool {
		// A page_probe request holds its viewer in memory for the one request
		// and has no session (PageProbe): nothing on the page may start one.
		if (class_exists('PageProbe', false) && PageProbe::active()) {
			return false;
		}
		self::install();
		self::dropMalformedCookie();
		// Only an id this server issued names a session: a cookie holding an
		// id someone else chose gets a fresh one, so nobody can hand a visitor
		// a session id in advance.
		ini_set('session.use_strict_mode', '1');
		// The site replaces a session id at sign-in and deletes the old one. A
		// background request the browser sent just before it learned the new
		// id arrives on the old one; answering it with a fresh session cookie
		// would overwrite the signed-in cookie and sign the member out. Such a
		// request runs on a session of its own and is sent no cookie. Only an
		// id replaced moments ago is treated so (retired()): one whose session
		// simply expired is the browser's current id, and the fresh cookie is
		// the only way its open pages get a working session back.
		$name = session_name();
		if (session_id() === '' && isset($_COOKIE[$name]) && !self::isPageNavigation()
				&& !self::issued((string)$_COOKIE[$name]) && self::retired((string)$_COOKIE[$name])) {
			$options['use_cookies'] = 0;
			self::$cookie_withheld = true;
		}
		return session_start($options);
	}

	/**
	 * Replace the session's id and delete the old session, as
	 * session_regenerate_id(true) does, remembering the old id for
	 * RETIRED_FOR seconds so a request still arriving on it is sent no cookie
	 * (start()). Every id change in the platform goes through here. False,
	 * with nothing changed, when no session is active.
	 */
	public static function rotate(): bool {
		if (session_status() !== PHP_SESSION_ACTIVE) {
			return false;
		}
		$old = (string)session_id();
		// Remembered first: once the old file is gone, a request on the old id
		// must already find it retired.
		if (self::isWellFormedId($old)) {
			RamStore::set(self::retiredKey($old), 1, self::RETIRED_FOR);
		}
		return session_regenerate_id(true);
	}

	/** Whether rotate() replaced this id within the last RETIRED_FOR seconds. */
	public static function retired(string $id): bool {
		return self::isWellFormedId($id) && RamStore::exists(self::retiredKey($id));
	}

	/** Whether start() gave this request a session of its own and sent the browser no cookie for it. */
	public static function cookieWithheld(): bool {
		return self::$cookie_withheld;
	}

	/** The store never holds a session id, only its hash. */
	private static function retiredKey(string $id): string {
		return 'session_retired:' . hash('sha256', $id);
	}

	/**
	 * A session cookie PHP could never have issued (a scanner's, another
	 * program's on the same domain) is forgotten before the session starts,
	 * so the visitor gets a fresh session. Left in place, PHP refuses to read
	 * it with two warnings and the request runs with no session at all.
	 * PHP issues ids of A-Z, a-z, 0-9, comma and hyphen, at most 256 long.
	 */
	private static function dropMalformedCookie(): void {
		if (session_id() !== '') {
			return;
		}
		$name = session_name();
		if (isset($_COOKIE[$name]) && !self::isWellFormedId($_COOKIE[$name])) {
			unset($_COOKIE[$name]);
		}
	}

	/** Could PHP have issued this session id? */
	public static function isWellFormedId($id): bool {
		return is_string($id) && preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $id) === 1;
	}

	/** Put the guarded handler in front of PHP's own, once per process. */
	/** Whether PHP's own handler, which the guarded one wraps, keeps sessions in files. */
	public static function storesInFiles(): bool {
		return self::$stores_in_files;
	}

	/**
	 * Whether this server issued a session id: a session file is there for
	 * it. Only PHP's files handler is known here; with another one every id
	 * counts as issued (it is not checked).
	 */
	public static function issued(string $id): bool {
		if (!self::$stores_in_files) {
			return true;
		}
		if (!self::isWellFormedId($id)) {
			return false;
		}
		// session.save_path is "path" or "depth;[mode;]path"; with a depth the
		// file sits that many directories down, one per leading character.
		$parts = explode(';', (string)session_save_path());
		$dir = rtrim((string)end($parts), '/');
		if ($dir === '') {
			$dir = sys_get_temp_dir();
		}
		$depth = count($parts) > 1 ? (int)$parts[0] : 0;
		for ($i = 0; $i < $depth && $i < strlen($id); $i++) {
			$dir .= '/' . $id[$i];
		}
		return is_file($dir . '/sess_' . $id);
	}

	/**
	 * Whether the request is a browser opening a page, as opposed to a page's
	 * own background request (a poll, an API call, an image). A browser says
	 * which with Sec-Fetch-Dest; a client that does not say counts as a page.
	 */
	private static function isPageNavigation(): bool {
		$dest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
		if ($dest !== '') {
			return $dest === 'document';
		}
		return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest';
	}

	public static function install(): void {
		if (self::$installed || session_status() === PHP_SESSION_ACTIVE) {
			return;
		}
		if (!in_array(ini_get('session.serialize_handler'), array('php', 'php_serialize'), true)) {
			// classesIn() reads those two formats only; a box on another one
			// keeps PHP's plain decode, and says so.
			error_log('[SessionGuard] session.serialize_handler is ' . ini_get('session.serialize_handler') . '; sessions are not guarded');
			self::$installed = true;
			return;
		}
		// Read before the guarded handler goes in: PHP names it 'user' after.
		self::$stores_in_files = ini_get('session.save_handler') === 'files';
		session_set_save_handler(new GuardedSessionHandler(), true);
		self::$installed = true;
	}

	/**
	 * Whether a stored session may be decoded: it parses, and every class it
	 * names is allowed. $why says what was wrong.
	 */
	public static function mayDecode(string $data, ?string &$why = null): bool {
		$classes = self::classesIn($data);
		if ($classes === null) {
			$why = 'it does not parse as a session';
			return false;
		}
		$foreign = array_values(array_diff($classes, self::ALLOWED_CLASSES));
		if ($foreign !== array()) {
			$why = 'it names ' . implode(', ', array_unique($foreign));
			return false;
		}
		return true;
	}

	/**
	 * Every class name a session string names (PHP's 'php' session format,
	 * name|value..., or 'php_serialize', one serialized array; $format
	 * defaults to session.serialize_handler), in objects (O:), custom-serialized objects (C:)
	 * and enums (E:), or null when it does not parse. Reads the bytes only.
	 */
	public static function classesIn(string $data, ?string $format = null): ?array {
		$classes = array();
		$pos = 0;
		$len = strlen($data);
		if (($format ?? ini_get('session.serialize_handler')) === 'php_serialize') {
			// One serialized array holds the whole session.
			return self::value($data, $pos, $classes, 0) && $pos === $len ? $classes : null;
		}
		while ($pos < $len) {
			$bar = strpos($data, '|', $pos);
			if ($bar === false) {
				return null;
			}
			$name = substr($data, $pos, $bar - $pos);
			$pos = $bar + 1;
			if ($name !== '' && $name[0] === '!') {
				continue;   // an undefined variable carries no value
			}
			if (!self::value($data, $pos, $classes, 0)) {
				return null;
			}
		}
		return $classes;
	}

	/** Walk one serialized value at $pos, advancing past it. */
	private static function value(string $d, int &$pos, array &$classes, int $depth): bool {
		if ($depth > 64 || $pos >= strlen($d)) {
			return false;
		}
		$type = $d[$pos];
		switch ($type) {
			case 'N':
				return self::expect($d, $pos, 'N;');
			case 'b':
				return self::scalar($d, $pos, '/\Gb:[01];/');
			case 'i':
				return self::scalar($d, $pos, '/\Gi:[+-]?\d+;/');
			case 'd':
				return self::scalar($d, $pos, '/\Gd:(?:[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|INF|-INF|NAN);/');
			case 'r':
			case 'R':
				return self::scalar($d, $pos, '/\G[rR]:\d+;/');
			case 's':
				return self::string($d, $pos, 's') !== null && self::expect($d, $pos, ';');
			case 'E':
				$enum = self::string($d, $pos, 'E');
				if ($enum === null || !self::expect($d, $pos, ';')) return false;
				$classes[] = strstr($enum, ':', true) ?: $enum;
				return true;
			case 'a':
				if (!preg_match('/\Ga:(\d+):\{/', $d, $m, 0, $pos)) return false;
				$pos += strlen($m[0]);
				return self::members($d, $pos, (int)$m[1], $classes, $depth);
			case 'O':
				$class = self::string($d, $pos, 'O');
				if ($class === null || !preg_match('/\G:(\d+):\{/', $d, $m, 0, $pos)) return false;
				$classes[] = $class;
				$pos += strlen($m[0]);
				return self::members($d, $pos, (int)$m[1], $classes, $depth);
			case 'C':
				$class = self::string($d, $pos, 'C');
				if ($class === null || !preg_match('/\G:(\d+):\{/', $d, $m, 0, $pos)) return false;
				$classes[] = $class;
				$pos += strlen($m[0]) + (int)$m[1];
				return self::expect($d, $pos, '}');
			default:
				return false;   // S: and anything else is refused
		}
	}

	/** n key/value pairs, then the closing brace. */
	private static function members(string $d, int &$pos, int $n, array &$classes, int $depth): bool {
		for ($i = 0; $i < $n; $i++) {
			if (!self::value($d, $pos, $classes, $depth + 1) || !self::value($d, $pos, $classes, $depth + 1)) {
				return false;
			}
		}
		return self::expect($d, $pos, '}');
	}

	/** T:len:"bytes" at $pos; returns the bytes and leaves $pos after the closing quote. */
	private static function string(string $d, int &$pos, string $type): ?string {
		if (!preg_match('/\G' . $type . ':(\d+):"/', $d, $m, 0, $pos)) return null;
		$start = $pos + strlen($m[0]);
		$n = (int)$m[1];
		if ($start + $n + 1 > strlen($d) || $d[$start + $n] !== '"') return null;
		$pos = $start + $n + 1;
		return substr($d, $start, $n);
	}

	private static function scalar(string $d, int &$pos, string $pattern): bool {
		if (!preg_match($pattern, $d, $m, 0, $pos)) return false;
		$pos += strlen($m[0]);
		return true;
	}

	private static function expect(string $d, int &$pos, string $token): bool {
		if (substr($d, $pos, strlen($token)) !== $token) return false;
		$pos += strlen($token);
		return true;
	}
}

/**
 * PHP's own session handler (files on every box), with each read checked by
 * SessionGuard::mayDecode() before PHP decodes it.
 */
class GuardedSessionHandler extends SessionHandler implements SessionUpdateTimestampHandlerInterface {
	/**
	 * Whether this server issued the id (session.use_strict_mode asks): a
	 * session file is there for it. PHP then gives any other id a fresh one.
	 * Only the files handler is known here; another one is not checked.
	 */
	public function validateId(string $id): bool {
		return SessionGuard::issued($id);
	}

	/** A session read and left unchanged is kept alive by writing it again. */
	public function updateTimestamp(string $id, string $data): bool {
		return (bool)$this->write($id, $data);
	}

	#[\ReturnTypeWillChange]
	public function read($id) {
		$data = parent::read($id);
		if (!is_string($data) || $data === '') {
			return $data;
		}
		if (!SessionGuard::mayDecode($data, $why)) {
			error_log('[SessionGuard] refused a stored session (' . substr(hash('sha256', (string)$id), 0, 12) . '): ' . $why . '; it starts empty');
			return '';
		}
		return $data;
	}
}
