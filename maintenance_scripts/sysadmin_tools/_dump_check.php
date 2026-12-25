<?php
/**
 * _dump_check.php - Reads a plain SQL dump from the first byte to the last and
 * says whether it holds only what a Joinery backup holds. restore_database.sh
 * runs it before anything is dropped, and loads the file it writes; a backup's
 * verification (BackupVerifier) runs it too, so a backup a restore would refuse
 * is known long before one is needed.
 *
 * A backup is data: tables and their rows, sequences, indexes, constraints,
 * comments, and grants on them. A function, a trigger, a view, an extension, a
 * second schema or any other statement is not on the list and is refused by
 * name, so a file somebody wrote cannot carry code into the server, and a site
 * that made such an object hears of it before its database is gone.
 * docs/plugin_developer_guide.md (What a plugin may make in the database) is the same list for whoever
 * writes a plugin.
 *
 * It reads SQL as psql does (quotes, E strings, dollar quotes, COPY rows), so
 * the two never disagree about where a statement ends. Anything that could be
 * read in two ways is refused whatever the options: a psql command, a psql
 * variable, a carriage return or a block comment outside quotes, two
 * statements on one line. A dump opens and closes with a line of pg_dump's own;
 * without the last one it stopped part way, and tables are missing.
 *
 * Taken out of what it writes: `ALTER ... OWNER TO` (whoever loads the file
 * owns it all, and the restore hands it over after) and pg_dump's own
 * \restrict pair (the restore sets its own).
 *
 * Usage: php -n _dump_check.php --in FILE|- [--out FILE] [--roles FILE] [--allow-unlisted]
 *   --out             write the file to load here; without it the dump is only read
 *   --roles           write the roles its grants name here, one a line
 *   --allow-unlisted  let through statements that are not on the list
 *
 * Exit 0, one line of counts; 3, statements not on the list, named one a line;
 * 4, a file that cannot be read safely, with the reason; 5, one that is cut
 * short or damaged; 6, it could not be read or written; 1, wrong usage. What it
 * prints names statements and objects, never a row or a value.
 *
 * It loads no other file: a restore runs it as root.
 *
 * @version 1.0
 */

class DumpRefused extends Exception {}

class DumpCheck {

	const UNSAFE = 4;
	const DAMAGED = 5;
	const IO = 6;

	const NAME = '(?:"\d+"|[A-Za-z_\x80-\xff][\w\x80-\xff$]*)';
	const PRIVILEGE = '(?:SELECT|INSERT|UPDATE|DELETE|TRUNCATE|REFERENCES|TRIGGER|MAINTAIN|USAGE|CREATE|ALL)';

	/** The settings pg_dump opens a dump with, whole. */
	const SETTINGS = array(
		'(?:statement_timeout|lock_timeout|idle_in_transaction_session_timeout|transaction_timeout) = 0',
		"client_encoding = '(?:UTF8|SQL_ASCII)'",
		'standard_conforming_strings = on',
		'check_function_bodies = false',
		'xmloption = content',
		'client_min_messages = warning',
		'row_security = off',
		"default_tablespace = ''",
		'default_table_access_method = heap',
		'default_with_oids = false',
	);

	/** The first words a statement can be named by in a message; anything else could be a row's text. */
	const VERBS = array('ALTER', 'ANALYZE', 'BEGIN', 'CALL', 'COMMENT', 'COMMIT', 'COPY', 'CREATE', 'DELETE', 'DO', 'DROP', 'EXECUTE',
		'GRANT', 'IMPORT', 'INSERT', 'LOAD', 'LOCK', 'REASSIGN', 'REFRESH', 'RESET', 'REVOKE', 'SECURITY', 'SELECT', 'SET', 'TRUNCATE', 'UPDATE', 'VACUUM');

	private $in;
	private $out;
	private $pending = '';
	private $line = 0;
	private $opened = false;
	private $closed = false;

	/** The statement being read: its text, and the same with each quoted part replaced by its number. */
	private $sql = '';
	private $shape = '';
	private $first_line = 0;
	private $depth = 0;
	private $inside = '';
	private $names = array();
	private $strings = 0;

	public $unlisted = array();
	public $roles = array();
	public $owners = 0;
	public $statements = 0;
	public $rows = 0;

	public function __construct($in, $out) {
		$this->in = $in;
		$this->out = $out;
	}

	public function run(): void {
		while (($line = fgets($this->in)) !== false) {
			$this->line++;
			if (!$this->opened && !preg_match('/^(?:--[^\0]*|\\\\restrict [A-Za-z0-9]+|[ \t]*)\n?$/D', $line)) {
				throw new DumpRefused('it does not look like a PostgreSQL dump', self::DAMAGED);
			}
			if (strpos($line, "\0") !== false) {
				throw new DumpRefused('line ' . $this->line . ' holds a zero byte, which no dump does', self::DAMAGED);
			}
			if ($this->sql === '') {
				if (trim($line, " \t\n") === '') { $this->write($line); continue; }
				if (strncmp($line, '--', 2) === 0) {
					if (strpos($line, "\r") !== false) { $this->unsafe('a carriage return in a comment'); }
					$comment = rtrim($line, "\n");
					if ($comment === '-- PostgreSQL database dump') { $this->opened = true; }
					if ($comment === '-- PostgreSQL database dump complete') { $this->closed = $this->opened; }
					$this->write($line);
					continue;
				}
				if (preg_match('/^\\\\(?:un)?restrict [A-Za-z0-9]+\n?$/D', $line)) { continue; }
				$this->first_line = $this->line;
				$this->closed = false;
			}
			$this->read($line);
		}
		if (!feof($this->in)) {
			throw new DumpRefused('it could not be read to its end', self::IO);
		}
		if ($this->sql !== '') {
			throw new DumpRefused('it ends in the middle of the statement at line ' . $this->first_line, self::DAMAGED);
		}
		if (!$this->opened) {
			throw new DumpRefused('it does not look like a PostgreSQL dump', self::DAMAGED);
		}
		if (!$this->closed) {
			throw new DumpRefused('it stops before the line a PostgreSQL dump ends with, so rows or tables are missing', self::DAMAGED);
		}
		$this->flush();
	}

	/** One line of a statement. */
	private function read(string $line): void {
		$length = strlen($line);
		$at = 0;
		while ($at < $length) {
			if ($this->inside !== '') { $at = $this->read_quoted($line, $at); continue; }
			if (!preg_match('/[\'"$\\\\\r;():]|--|\/\*/', $line, $m, PREG_OFFSET_CAPTURE, $at)) {
				$this->shape .= substr($line, $at);
				break;
			}
			list($mark, $found) = $m[0];
			$this->shape .= substr($line, $at, $found - $at);
			$at = $found + strlen($mark);
			switch ($mark) {
				case "'":
					$tail = substr($this->shape, -4);
					$prefix = preg_match('/(?<![\w\x80-\xff$.])([eEbBxXnN]|[uU]&)$/D', $tail, $p) ? strtoupper($p[1]) : '';
					if ($prefix === '' && preg_match('/[\w\x80-\xff$]$/D', $tail)) { $this->unsafe('a quote inside a name'); }
					if (substr(rtrim($this->shape), -1) === "'") { $this->unsafe('two strings side by side'); }
					$this->inside = ($prefix === 'E') ? 'E' : "'";
					$this->shape .= "'" . $this->strings++ . "'";
					break;
				case '"':
					$this->inside = '"';
					$this->shape .= '"' . count($this->names) . '"';
					$this->names[] = '';
					break;
				case '$':
					if (preg_match('/\G\$(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*)?\$/', $line, $tag, 0, $found)) {
						// After a number or another such string psql starts one here, and inside a name it does not: pg_dump writes neither.
						if (preg_match('/[\w\x80-\xff$]$/D', substr($this->shape, -1))) { $this->unsafe('a dollar quote against what stands before it'); }
						$this->inside = $tag[0];
						$at = $found + strlen($tag[0]);
						$this->shape .= '$$';
					} else {
						$this->shape .= '$';
					}
					break;
				case ':':
					$next = $line[$at] ?? '';
					if ($next === ':' || $next === '=') { $this->shape .= ':' . $next; $at++; break; }
					if (preg_match('/[A-Za-z_\'"{\x80-\xff]/', $next)) { $this->unsafe('a psql variable'); }
					$this->shape .= ':';
					break;
				case '(': $this->depth++; $this->shape .= '('; break;
				case ')':
					if (--$this->depth < 0) { $this->unsafe('a bracket that closes nothing'); }
					$this->shape .= ')';
					break;
				case ';':
					if ($this->depth !== 0) { $this->unsafe('a statement inside another'); }
					if (trim(substr($line, $at), " \t\n") !== '') { $this->unsafe('more than one statement on a line'); }
					$this->shape .= ';';
					$this->sql .= $line;
					$this->finish();
					return;
				case '\\': $this->unsafe('a psql command');
				case "\r": $this->unsafe('a carriage return outside quotes');
				default: $this->unsafe('a comment inside a statement');
			}
		}
		$this->sql .= $line;
	}

	/** From $at, inside quotes, to just after the closing one, or to the end of the line. */
	private function read_quoted(string $line, int $at): int {
		$length = strlen($line);
		if ($this->inside[0] === '$') {
			$end = strpos($line, $this->inside, $at);
			if ($end === false) { return $length; }
			$at = $end + strlen($this->inside);
			$this->inside = '';
			return $at;
		}
		$quote = ($this->inside === '"') ? '"' : "'";
		while ($at < $length) {
			$run = strcspn($line, ($this->inside === 'E') ? "'\\" : $quote, $at);
			if ($quote === '"') { $this->names[count($this->names) - 1] .= substr($line, $at, $run); }
			$at += $run;
			if ($at >= $length) { return $length; }
			if ($line[$at] === '\\') { $at += 2; continue; }
			if (($line[$at + 1] ?? '') === $quote) {
				if ($quote === '"') { $this->names[count($this->names) - 1] .= '"'; }
				$at += 2;
				continue;
			}
			$this->inside = '';
			return $at + 1;
		}
		return $length;
	}

	/** A whole statement: written on, dropped, or named as one a backup does not hold. */
	private function finish(): void {
		$this->statements++;
		$shape = trim($this->shape);
		$name = self::NAME . '(?:\.' . self::NAME . ')*';
		if (preg_match('/^ALTER [A-Z ]+ .+ OWNER TO ' . self::NAME . ';$/Ds', $shape)) {
			$this->owners++;
		} elseif (preg_match('/^COPY ' . $name . ' (?:\(' . self::NAME . '(?:, ' . self::NAME . ')*\))? ?FROM stdin;$/D', $shape)) {
			$this->write($this->sql);
			$this->copy_rows();
		} else {
			// Its rows follow in the file, and only psql would take them for rows.
			if (preg_match('/^COPY\b.*\bSTDIN\b/is', $shape)) { $this->unsafe('rows in another form than pg_dump writes'); }
			if (!$this->listed($shape, trim($this->sql), $name)) {
				$this->unlisted[] = $this->describe($shape, $name) . ' (line ' . $this->first_line . ')';
			}
			$this->write($this->sql);
		}
		$this->sql = $this->shape = '';
		$this->names = array();
		$this->strings = 0;
	}

	private function listed(string $shape, string $sql, string $name): bool {
		if (preg_match('/^SET (?:' . implode('|', self::SETTINGS) . ');$/D', $sql)
			|| $sql === "SELECT pg_catalog.set_config('search_path', '', false);") {
			return true;
		}
		$on = '(?: (?:TABLE|SEQUENCE|SCHEMA))? ' . $name;
		$one = self::PRIVILEGE . '(?:\(' . self::NAME . '(?:, ?' . self::NAME . ')*\))?';
		$privileges = $one . '(?:, ?' . $one . ')*';
		$people = '(' . self::NAME . '(?:, ?' . self::NAME . ')*)';
		if (preg_match('/^GRANT ' . $privileges . ' ON' . $on . ' TO ' . $people . '(?: WITH GRANT OPTION)?;$/D', $shape, $m)
			|| preg_match('/^REVOKE (?:GRANT OPTION FOR )?' . $privileges . ' ON' . $on . ' FROM ' . $people . ';$/D', $shape, $m)) {
			foreach (preg_split('/, ?/', $m[1]) as $role) {
				$role = ($role[0] === '"') ? $this->names[(int)trim($role, '"')] : strtolower($role);
				if (strpbrk($role, "\n\r") !== false) { $this->unsafe('a line break in the name of a role'); }
				if (!in_array($role, array('public', 'current_user', 'current_role', 'session_user'), true)) { $this->roles[$role] = true; }
			}
			return true;
		}
		foreach (array(
			'SELECT pg_catalog\.setval\(\'\d+\', -?\d+, (?:true|false)\);$',
			'CREATE (?:UNLOGGED )?TABLE ' . $name . ' ?\(',
			'CREATE SEQUENCE ' . $name . '\s',
			'CREATE (?:UNIQUE )?INDEX ' . $name . ' ON (?:ONLY )?' . $name . ' USING ',
			'ALTER TABLE (?:ONLY )?' . $name . '\s+(?:ADD CONSTRAINT|ALTER COLUMN|CLUSTER ON|REPLICA IDENTITY)\s',
			'ALTER SEQUENCE ' . $name . ' OWNED BY ' . $name . ';$',
			'COMMENT ON (?:SCHEMA|TABLE|COLUMN|SEQUENCE|INDEX|CONSTRAINT) .+ IS (?:E?\'\d+\'|NULL);$',
		) as $allowed) {
			if (preg_match('/^' . $allowed . '/Ds', $shape)) { return true; }
		}
		return false;
	}

	/** What a statement is and names, from its first words: never its values. */
	private function describe(string $shape, string $name): string {
		if (!preg_match('/^((?:[A-Z]+\s+){0,5}[A-Z]+)(?:\s+(' . $name . '))?/', $shape, $m)
			|| !in_array(preg_split('/\s/', $m[1])[0], self::VERBS, true)) {
			return 'a statement this does not know';
		}
		$object = preg_replace_callback('/"(\d+)"/', function ($n) { return '"' . $this->names[(int)$n[1]] . '"'; }, $m[2] ?? '');
		return substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', preg_replace('/\s+/', ' ', $m[1]) . ($object !== '' ? ' ' . $object : '')), 0, 160);
	}

	/** The rows of a COPY, up to the line that ends them, a long one in pieces. */
	private function copy_rows(): void {
		$at_start = true;
		while (($part = fgets($this->in, 1048576)) !== false) {
			if ($at_start) {
				$this->line++;
				if ($part === "\\.\n" || $part === '\\.') { $this->write($part); return; }
				// psql ends the rows here too, and the server never would.
				if (rtrim($part, "\r\n") === '\\.') { $this->unsafe('a carriage return after the end of a table'); }
				$this->rows++;
			}
			if (strpos($part, "\0") !== false) {
				throw new DumpRefused('line ' . $this->line . ' holds a zero byte, which no dump does', self::DAMAGED);
			}
			$this->write($part);
			$at_start = (substr($part, -1) === "\n");
		}
		throw new DumpRefused('it ends in the middle of the table at line ' . $this->first_line, self::DAMAGED);
	}

	private function unsafe(string $what): void {
		throw new DumpRefused('line ' . $this->line . ' holds ' . $what . ', which no backup does', self::UNSAFE);
	}

	private function write(string $text): void {
		if ($this->out === null) { return; }
		$this->pending .= $text;
		if (strlen($this->pending) > 1048576) { $this->flush(); }
	}

	private function flush(): void {
		if ($this->out !== null && $this->pending !== '' && @fwrite($this->out, $this->pending) !== strlen($this->pending)) {
			throw new DumpRefused('the file to load could not be written (disk full?)', self::IO);
		}
		$this->pending = '';
	}
}

$options = getopt('', array('in:', 'out:', 'roles:', 'allow-unlisted'));
if (empty($options['in']) || !is_string($options['in'])) {
	fwrite(STDERR, "usage: php -n _dump_check.php --in FILE|- [--out FILE] [--roles FILE] [--allow-unlisted]\n");
	exit(1);
}
$in = ($options['in'] === '-') ? STDIN : @fopen($options['in'], 'rb');
$out = isset($options['out']) ? @fopen($options['out'], 'wb') : null;
if ($in === false || $out === false) {
	echo "it could not be opened\n";
	exit(DumpCheck::IO);
}
$check = new DumpCheck($in, $out);
try {
	$check->run();
} catch (DumpRefused $e) {
	echo $e->getMessage(), "\n";
	// Whatever writes to this is let finish: a pipe closed on it would look like its failure.
	while ($options['in'] === '-' && !feof($in) && fread($in, 1048576) !== false) {}
	exit($e->getCode());
}
if ($out !== null && !fclose($out)) {
	echo "the file to load could not be written (disk full?)\n";
	exit(DumpCheck::IO);
}
if ($check->unlisted && !isset($options['allow-unlisted'])) {
	foreach (array_slice($check->unlisted, 0, 20) as $statement) { echo '  - ', $statement, "\n"; }
	if (count($check->unlisted) > 20) { echo '  - and ', count($check->unlisted) - 20, " more\n"; }
	exit(3);
}
if (isset($options['roles'])
	&& @file_put_contents($options['roles'], $check->roles ? implode("\n", array_map('strval', array_keys($check->roles))) . "\n" : '') === false) {
	echo "the roles it names could not be written\n";
	exit(DumpCheck::IO);
}
printf("%d statements, %d rows, %d ownership statements taken out, %d not on the list\n",
	$check->statements, $check->rows, $check->owners, count($check->unlisted));
