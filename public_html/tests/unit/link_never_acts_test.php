<?php
/** @joinery-test
 * name: link_never_acts
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/adm/**, public_html/ajax/**, public_html/logic/**, public_html/views/**, public_html/includes/**, public_html/plugins/**, public_html/theme/**, public_html/utils/**]
 */
/**
 * Following a link never acts.
 *
 * A link is a GET, any site can make a browser follow one, and the session
 * cookie goes with it. So a page acts only on a form submission: the branch
 * that saves, deletes, sends or charges sits behind a method test
 * (LibraryFunctions::isFormSubmission(), REQUEST_METHOD, or $_POST itself).
 *
 * The walk below starts at every page a visitor can open and follows the
 * plain functions it calls (its logic function and the helpers behind it),
 * keeping track of which variables carry the merged GET and POST and of the
 * code that runs only on a POST. Outside that code it reports
 *
 *  - a read of an action name (action, op, do, cmd, confirm) out of the
 *    request, written as [action], and
 *  - a model write (save, soft_delete, undelete, permanent_delete), written as
 *    ->save.
 *
 * It does not look inside methods: those are held at run time, by the log line
 * GuardedPdo writes for a save during a page view.
 *
 * Run: php tests/unit/link_never_acts_test.php
 *      LINK_ACTS_ROOT=/other/public_html reads another tree.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Reads source; one instance per tree. */
class LinkActsReader {
	const ACTION_KEYS = array('action', 'op', 'do', 'cmd', 'confirm');
	const WRITES = array('save', 'soft_delete', 'undelete', 'permanent_delete');

	/** @var array<string, array{0: string, 1: array}> function => [file, tokens from its name to its closing brace] */
	private $functions = array();
	/** @var array<string, true> */
	private $walked = array();
	/** @var array<string, array<string, int>> file => what => line */
	public $found = array();

	private $file = '';
	private $t = array();
	/** @var array<string, string> variable => post (set only on a POST) | request (merged GET and POST) | empty | [action] (names one, whatever the method) */
	private $vars = array();
	/** The read "$action = $input['action']" makes: it acts on nothing yet, so it is judged where $action is used. */
	private $naming = -1;

	/** The source as [id, text, line] without what a reader skips; the end of a PHP block ends its statement. */
	private static function tokens(string $source): array {
		$out = array();
		foreach (PhpToken::tokenize($source) as $token) {
			if ($token->is(array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML))) {
				continue;
			}
			$out[] = $token->is(T_CLOSE_TAG) ? array(0, ';', $token->line) : array($token->id, $token->text, $token->line);
		}
		return $out;
	}

	/** The index of the bracket that closes the one at $i. */
	private static function closing(array $t, int $i): int {
		$depth = 0;
		for ($n = count($t); $i < $n; $i++) {
			if (in_array($t[$i][1], array('(', '[', '{', '${', '{$'), true) && $t[$i][0] !== T_CONSTANT_ENCAPSED_STRING) {
				$depth++;
			} elseif (in_array($t[$i][1], array(')', ']', '}'), true) && --$depth === 0) {
				return $i;
			}
		}
		return $n - 1;
	}

	/** Learn the plain functions a file declares. */
	public function learn(string $file, string $source): void {
		$t = self::tokens($source);
		for ($i = 0, $n = count($t); $i < $n; $i++) {
			if (in_array($t[$i][0], array(T_CLASS, T_TRAIT, T_INTERFACE), true) && ($t[$i - 1][0] ?? 0) !== T_DOUBLE_COLON) {
				while ($i < $n && $t[$i][1] !== '{') { $i++; }
				$i = self::closing($t, $i);
			} elseif ($t[$i][0] === T_FUNCTION && ($t[$i + 1][0] ?? 0) === T_STRING) {
				$open = $i;
				while ($open < $n && $t[$open][1] !== '{') { $open++; }
				$end = self::closing($t, $open);
				$this->functions[strtolower($t[$i + 1][1])] = array($file, array_slice($t, $i + 2, $end - $i - 1));
				$i = $end;
			}
		}
	}

	/** Read a page from its first line, as a followed link runs it. */
	public function page(string $file, string $source): void {
		$this->file = $file;
		$this->t = self::tokens($source);
		$this->vars = array();
		$this->block(0, count($this->t), false);
	}

	private function note(string $what, int $line): void {
		$this->found[$this->file][$what] = $this->found[$this->file][$what] ?? $line;
	}

	/** Tokens $from to $to split where one of $marks stands outside every bracket. */
	private function split(int $from, int $to, array $marks): array {
		$parts = array();
		$start = $from;
		for ($i = $from; $i < $to; $i++) {
			if (in_array($this->t[$i][1], array('(', '[', '{'), true)) {
				$i = self::closing($this->t, $i);
			} elseif (in_array(strtolower($this->t[$i][1]), $marks, true)) {
				$parts[] = array($start, $i);
				$start = $i + 1;
			}
		}
		$parts[] = array($start, $to);
		return $parts;
	}

	private function text(int $from, int $to): string {
		return implode(' ', array_column(array_slice($this->t, $from, max(0, $to - $from)), 1));
	}

	private static function isEmptyValue(string $text): bool {
		return in_array(strtolower($text), array("''", '""', 'null', 'false', '0', 'array ( )', '[ ]'), true);
	}

	/** True when this expression being true (or having a value at all) means the request is a POST. */
	private function meansPost(int $from, int $to): bool {
		if ($from >= $to) { return false; }
		// Loosest first, as PHP reads them: ?:, then ??, then ||, then &&.
		$parts = $this->split($from, $to, array('?', ':'));
		if (count($parts) === 3) {
			list($if, $then, $else) = $parts;
			if ($then[0] === $then[1]) { $then = $if; }
			$quiet = function (array $p) { return self::isEmptyValue($this->text($p[0], $p[1])) || $this->meansPost($p[0], $p[1]); };
			return ($quiet($then) || $this->meansPost($if[0], $if[1])) && ($quiet($else) || $this->meansNotPost($if[0], $if[1]));
		}
		$parts = $this->split($from, $to, array('??'));
		if (count($parts) > 1) {
			$some = false;
			foreach ($parts as $p) {
				if ($this->meansPost($p[0], $p[1])) { $some = true; }
				elseif (!self::isEmptyValue($this->text($p[0], $p[1]))) { return false; }
			}
			return $some;
		}
		$parts = $this->split($from, $to, array('||', 'or'));
		if (count($parts) > 1) {
			foreach ($parts as $p) { if (!$this->meansPost($p[0], $p[1])) { return false; } }
			return true;
		}
		$parts = $this->split($from, $to, array('&&', 'and'));
		if (count($parts) > 1) {
			foreach ($parts as $p) { if ($this->meansPost($p[0], $p[1])) { return true; } }
			return false;
		}
		if ($this->t[$from][1] === '(' && self::closing($this->t, $from) === $to - 1) {
			return $this->meansPost($from + 1, $to - 1);
		}
		if ($this->t[$from][1] === '!') {
			return $this->meansNotPost($from + 1, $to);
		}
		$text = $this->text($from, $to);
		if (preg_match('/REQUEST_METHOD/', $text)) {
			return preg_match("/={2,3} '(POST|post)'|'(POST|post)' ={2,3} /", $text) === 1;
		}
		if (stripos($text, 'isFormSubmission') !== false) {
			return true;
		}
		if ($this->t[$from][0] === T_EMPTY || preg_match("/(={2,3}) (''|null|false|0|array \( \)|\[ \])$/i", $text)) {
			return false;
		}
		if (preg_match('/\$_(GET|REQUEST)\b/', $text)) {
			return false;
		}
		for ($i = $from; $i < $to; $i++) {
			if ($this->t[$i][0] === T_VARIABLE && $this->kind($i) === 'post') { return true; }
		}
		return false;
	}

	/** True when this expression being true means the request is no POST. */
	private function meansNotPost(int $from, int $to): bool {
		if ($from >= $to) { return false; }
		$parts = $this->split($from, $to, array('||', 'or'));
		if (count($parts) > 1) {
			foreach ($parts as $p) { if ($this->meansNotPost($p[0], $p[1])) { return true; } }
			return false;
		}
		if ($this->t[$from][1] === '(' && self::closing($this->t, $from) === $to - 1) {
			return $this->meansNotPost($from + 1, $to - 1);
		}
		if ($this->t[$from][1] === '!') {
			return $this->meansPost($from + 1, $to);
		}
		$text = $this->text($from, $to);
		if (preg_match('/REQUEST_METHOD/', $text)) {
			return preg_match("/!={1,2} '(POST|post)'/", $text) === 1;
		}
		if ($text === "php_sapi_name ( ) !== 'cli'" || $text === "PHP_SAPI !== 'cli'") {
			return true;   // a script for the command line turns a browser away here
		}
		if ($this->t[$from][0] === T_EMPTY) {
			return $this->meansPost($from + 1, $to);
		}
		$parts = $this->split($from, $to, array('===', '=='));
		return count($parts) === 2 && self::isEmptyValue($this->text($parts[1][0], $parts[1][1])) && $this->meansPost($parts[0][0], $parts[0][1]);
	}

	private function kind(int $i): ?string {
		$name = $this->t[$i][1];
		if ($name === '$_POST' || $name === '$_FILES') { return 'post'; }
		if ($name === '$_GET' || $name === '$_REQUEST') { return 'request'; }
		return $this->vars[$name] ?? null;
	}

	/** What an expression hands on: the whole request, something only a POST has, nothing, or neither. */
	private function carries(int $from, int $to): ?string {
		if (self::isEmptyValue($this->text($from, $to))) { return 'empty'; }
		if ($this->meansPost($from, $to)) { return 'post'; }
		for ($i = $from; $i < $to; $i++) {
			if ($this->t[$i][0] === T_VARIABLE && $this->kind($i) === 'request' && ($this->t[$i + 1][1] ?? '') !== '[') { return 'request'; }
		}
		return null;
	}

	/** The action name the variable at $i reads from the request or was given from it: [action], [op], ... */
	private function names(int $i): ?string {
		$kind = $this->kind($i);
		if ($kind === 'request' && ($this->t[$i + 1][1] ?? '') === '[') {
			$key = trim((string)($this->t[$i + 2][1] ?? ''), '\'"');
			return in_array($key, self::ACTION_KEYS, true) ? '[' . $key . ']' : null;
		}
		return $kind !== null && $kind[0] === '[' ? $kind : null;
	}

	/** Report what an expression reads and calls. */
	private function expression(int $from, int $to, bool $posted): void {
		for ($i = $from; $i < $to; $i++) {
			list($id, $text, $line) = $this->t[$i];
			$next = $this->t[$i + 1][1] ?? '';
			if ($id === T_VARIABLE && !$posted) {
				$names = $this->names($i);
				if ($names !== null && $i !== $this->naming) { $this->note($names, $line); }
			}
			if ($id !== T_STRING || $next !== '(') { continue; }
			$before = $this->t[$i - 1][0] ?? 0;
			if ($before === T_OBJECT_OPERATOR || $before === T_NULLSAFE_OBJECT_OPERATOR) {
				if (!$posted && in_array(strtolower($text), self::WRITES, true)) { $this->note('->' . strtolower($text), $line); }
			} elseif (!in_array($before, array(T_DOUBLE_COLON, T_NEW, T_FUNCTION), true)) {
				$this->call(strtolower($text), $i + 1, $posted);
			}
		}
	}

	/** Go on into a function the page calls, unless it is only ever reached on a POST. */
	private function call(string $name, int $open, bool $posted): void {
		if ($posted || !isset($this->functions[$name])) { return; }
		$close = self::closing($this->t, $open);
		$given = array();
		if ($close > $open + 1) {
			foreach ($this->split($open + 1, $close, array(',')) as $p) { $given[] = $this->carries($p[0], $p[1]); }
		}
		$key = $name . '|' . implode(',', array_map('strval', $given));
		if (isset($this->walked[$key])) { return; }
		$this->walked[$key] = true;

		$here = array($this->file, $this->t, $this->vars);
		list($this->file, $this->t) = $this->functions[$name];
		$this->vars = array();
		$end = self::closing($this->t, 0);
		$n = 0;
		foreach ($this->split(1, $end, array(',')) as $p) {
			for ($i = $p[0]; $i < $p[1]; $i++) {
				if ($this->t[$i][0] === T_VARIABLE) {
					if (isset($given[$n])) { $this->vars[$this->t[$i][1]] = $given[$n]; }
					break;
				}
			}
			$n++;
		}
		while ($this->t[$end][1] !== '{') { $end++; }
		$this->block($end, count($this->t), false);
		list($this->file, $this->t, $this->vars) = $here;
	}

	/** Where the statement at $i ends: past its semicolon, its block, or the whole of an if chain. */
	private function statementEnd(int $i, int $to): int {
		$id = $this->t[$i][0];
		if ($this->t[$i][1] === '{') { return self::closing($this->t, $i) + 1; }
		if (in_array($id, array(T_IF, T_ELSEIF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH), true)) {
			$body = self::closing($this->t, $i + 1) + 1;
			if (($this->t[$body][1] ?? '') === ':') { return $this->colonEnd($i, $to) + 2; }
			$end = $this->statementEnd($body, $to);
			while ($id === T_IF && $end < $to && in_array($this->t[$end][0], array(T_ELSEIF, T_ELSE), true)) {
				$end = $this->statementEnd($end + ($this->t[$end][0] === T_ELSE ? 1 : 0), $to);
			}
			return $end;
		}
		for (; $i < $to; $i++) {
			if (in_array($this->t[$i][1], array('(', '[', '{'), true)) { $i = self::closing($this->t, $i); }
			elseif ($this->t[$i][1] === ';') { return $i + 1; }
		}
		return $to;
	}

	/** The endif (endforeach, ...) of the colon form that starts at $i. */
	private function colonEnd(int $i, int $to): int {
		$depth = 0;
		for (; $i < $to; $i++) {
			$id = $this->t[$i][0];
			if (in_array($id, array(T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH), true)) {
				$close = self::closing($this->t, $i + 1);
				if (($this->t[$close + 1][1] ?? '') === ':') { $depth++; }
				$i = $close;
			} elseif (in_array($id, array(T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH), true)) {
				if (--$depth <= 0) { return $i; }
			}
		}
		return $to;
	}

	/** True when the last statement of $from to $to leaves the function or the page. */
	private function leaves(int $from, int $to): bool {
		$last = $from;
		for ($i = $from; $i < $to; $i = max($i + 1, $this->statementEnd($i, $to))) { $last = $i; }
		return $last < $to && (in_array($this->t[$last][0], array(T_RETURN, T_EXIT, T_THROW), true));
	}

	/** Walk statements; $posted says they run only on a POST. */
	private function block(int $i, int $to, bool $posted): void {
		while ($i < $to) {
			$id = $this->t[$i][0];
			if ($this->t[$i][1] === ';' || $this->t[$i][1] === '}') { $i++; continue; }
			if ($this->t[$i][1] === '{') {
				$end = self::closing($this->t, $i);
				$this->block($i + 1, $end, $posted);
				$i = $end + 1;
			} elseif ($id === T_FUNCTION && ($this->t[$i + 1][0] ?? 0) === T_STRING) {
				while ($this->t[$i][1] !== '{') { $i++; }
				$i = self::closing($this->t, $i) + 1;
			} elseif (in_array($id, array(T_CLASS, T_ABSTRACT, T_FINAL, T_TRAIT, T_INTERFACE), true)) {
				while ($this->t[$i][1] !== '{') { $i++; }
				$i = self::closing($this->t, $i) + 1;
			} elseif ($id === T_IF) {
				list($i, $posted) = $this->ifChain($i, $to, $posted);
			} elseif (in_array($id, array(T_FOREACH, T_FOR, T_WHILE, T_SWITCH, T_CATCH), true)) {
				$close = self::closing($this->t, $i + 1);
				$this->expression($i + 2, $close, $posted);
				$body = $close + 1;
				$end = ($this->t[$body][1] ?? '') === ':' ? $this->colonEnd($i, $to) : $this->statementEnd($body, $to);
				$this->block(($this->t[$body][1] ?? '') === ':' ? $body + 1 : $body, $end, $posted || $this->meansPost($i + 2, $close));
				$i = $end;
			} elseif ($id === T_CASE || $id === T_DEFAULT) {
				while ($this->t[$i][1] !== ':' && $this->t[$i][1] !== ';') { $i++; }
				$i++;
			} elseif (in_array($id, array(T_TRY, T_FINALLY, T_DO, T_ELSE), true)) {
				$i++;
			} else {
				$i = $this->plain($i, $to, $posted);
			}
		}
	}

	/** One statement that is no control structure: an assignment, a call, a return. */
	private function plain(int $i, int $to, bool $posted): int {
		$end = min($to, $this->statementEnd($i, $to));
		$end = max($end, $i + 1);
		if ($this->t[$i][0] === T_VARIABLE && in_array($this->t[$i + 1][1] ?? '', array('=', '??='), true)) {
			$from = $i + 2;
			$name = $this->t[$i][1];
			$carries = $this->carries($from, $end - 1);
			$named = $posted || $carries !== null ? null : $this->nameRead($from, $end - 1);
			$this->naming = $named ?? -1;
			$this->statement($from, $end, $posted || $carries === 'post');
			$this->naming = -1;
			if ($named !== null) { $carries = $this->names($named); }
			if ($posted) {
				// What a POST alone puts into it, over nothing.
				$carries = in_array($this->vars[$name] ?? 'empty', array('empty', 'post'), true) && $carries !== 'empty' ? 'post' : ($this->vars[$name] ?? $carries);
			}
			if ($carries !== null) { $this->vars[$name] = $carries; } else { unset($this->vars[$name]); }
			return $end;
		}
		$this->statement($i, $end, $posted);
		return $end;
	}

	/** Where an expression reads an action name and nothing else but casts and a value for none, or null. */
	private function nameRead(int $from, int $to): ?int {
		$read = null;
		foreach ($this->split($from, $to, array('??')) as $n => $p) {
			$text = $this->text($p[0], $p[1]);
			if ($n > 0) { return self::isEmptyValue($text) ? $read : null; }
			while ($p[0] < $p[1] && in_array($this->t[$p[0]][0], array(T_STRING_CAST, T_INT_CAST), true)) { $p[0]++; }
			if (($this->t[$p[0]][1] ?? '') === '(' && self::closing($this->t, $p[0]) === $p[1] - 1) { return $this->nameRead($p[0] + 1, $p[1] - 1); }
			if ($this->t[$p[0]][0] !== T_VARIABLE || $p[1] - $p[0] !== 4 || $this->names($p[0]) === null) { return null; }
			$read = $p[0];
		}
		return $read;
	}

	/** A statement's expression, with the bodies of the closures it holds read as statements. */
	private function statement(int $from, int $to, bool $posted): void {
		for ($i = $from; $i < $to; $i++) {
			$own = strtolower($this->t[$i][1]) === 'server_initiated_write';
			if ($own || $this->t[$i][0] === T_FUNCTION) {
				$open = $i + 1;
				while (!$own && $open < $to && $this->t[$open][1] !== '{') { $open++; }
				$this->expression($from, $i, $posted);
				$end = self::closing($this->t, $open);
				// The server's own write is not one the request asked for: its
				// callers are listed in core_api_mechanical_test.php.
				if (!$own) { $this->block($open + 1, $end, $posted); }
				$this->statement($end + 1, $to, $posted);
				return;
			}
		}
		$parts = $this->split($from, $to, array('&&', 'and', '||', 'or', '?', ':'));
		foreach ($parts as $n => $p) {
			$held = $posted;
			// Behind "is a POST and ...", "is no POST or ...", or in the first branch of "is a POST ? ... : ...".
			if ($n > 0 && !$held) {
				$start = $parts[$n - 1][0] + ($this->t[$parts[$n - 1][0]][0] === T_RETURN ? 1 : 0);
				$mark = strtolower($this->t[$p[0] - 1][1]);
				$held = in_array($mark, array('&&', 'and', '?'), true) ? $this->meansPost($start, $parts[$n - 1][1])
					: (in_array($mark, array('||', 'or'), true) && $this->meansNotPost($start, $parts[$n - 1][1]));
			}
			$this->expression($p[0], $p[1], $held);
		}
	}

	/** An if with its elseifs and else; returns where it ends and whether what follows runs only on a POST. */
	private function ifChain(int $i, int $to, bool $posted): array {
		$held = $posted;       // the branches so far were left because the request is a POST
		$after = $posted;
		$first = true;
		while (true) {
			$is_else = $this->t[$i][0] === T_ELSE && $this->t[$i + 1][0] !== T_IF;
			if ($this->t[$i][0] === T_ELSE && !$is_else) { $i++; }
			$means = $held;
			$not = false;
			$body = $i + 1;
			if (!$is_else) {
				$close = self::closing($this->t, $i + 1);
				$means = $held || $this->meansPost($i + 2, $close);
				$not = $this->meansNotPost($i + 2, $close);
				$this->assignedIn($i + 2, $close);
				$this->statement($i + 2, $close, $means);
				$body = $close + 1;
			}
			$colon = ($this->t[$body][1] ?? '') === ':';
			$end = $colon ? $this->branchEnd($body, $to) : $this->statementEnd($body, $to);
			$inner = $this->t[$body][1] === '{' ? array($body + 1, $end - 1) : array($colon ? $body + 1 : $body, $end);
			$this->block($inner[0], $inner[1], $means);
			if ($first && $not && $this->leaves($inner[0], $inner[1])) { $after = true; }
			$held = $held || $not;
			$first = false;
			if ($end < $to && in_array($this->t[$end][0], array(T_ELSEIF, T_ELSE), true) && !$is_else) { $i = $end; continue; }
			if ($colon && $end < $to) { $end++; }
			return array($end, $after);
		}
	}

	/** Where a colon branch whose body starts at $body ends: its elseif, else or endif. */
	private function branchEnd(int $body, int $to): int {
		$depth = 1;
		for ($k = $body + 1; $k < $to; $k++) {
			$id = $this->t[$k][0];
			if (in_array($id, array(T_IF, T_FOREACH, T_FOR, T_WHILE, T_SWITCH), true)) {
				$close = self::closing($this->t, $k + 1);
				if (($this->t[$close + 1][1] ?? '') === ':') { $depth++; }
				$k = $close;
			} elseif (in_array($id, array(T_ENDIF, T_ENDFOREACH, T_ENDFOR, T_ENDWHILE, T_ENDSWITCH), true)) {
				if (--$depth === 0) { return $k; }
			} elseif ($depth === 1 && in_array($id, array(T_ELSEIF, T_ELSE), true)) {
				$next = $id === T_ELSE ? $k + 1 : self::closing($this->t, $k + 1) + 1;
				if (($this->t[$next][1] ?? '') === ':') { return $k; }
			}
		}
		return $to;
	}

	/** "if ($x = ...)": the variable carries what it is given. */
	private function assignedIn(int $from, int $to): void {
		for ($i = $from; $i + 1 < $to; $i++) {
			if ($this->t[$i][0] === T_VARIABLE && $this->t[$i + 1][1] === '=') {
				$carries = $this->carries($i + 2, $to);
				if ($carries !== null) { $this->vars[$this->t[$i][1]] = $carries; }
			}
		}
	}
}

/** Every PHP file under $dir (relative to $root) whose path matches, as path => source. */
function link_acts_files(string $root, string $match, string $skip = '#/(tests|vendor|assets|node_modules)/#'): array {
	$files = array();
	foreach (array('adm', 'ajax', 'logic', 'views', 'includes', 'plugins', 'theme', 'utils') as $dir) {
		if (!is_dir($root . '/' . $dir)) { continue; }
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
			$path = substr($f->getPathname(), strlen($root) + 1);
			if (substr($path, -4) === '.php' && preg_match($match, $path) && !preg_match($skip, '/' . $path)) {
				$files[$path] = (string)file_get_contents($f->getPathname());
			}
		}
	}
	ksort($files);
	return $files;
}

$root = rtrim((string)(getenv('LINK_ACTS_ROOT') ?: PathHelper::getIncludePath('')), '/');
$reader = new LinkActsReader();
foreach (link_acts_files($root, '#^(adm|ajax|logic|views|includes|plugins|theme|utils)/#') as $path => $source) { $reader->learn($path, $source); }
$pages = link_acts_files($root, '#^((adm|utils)/[^/]+|(ajax|views)/.+|plugins/[^/]+/((admin|ajax)/[^/]+|views/.+)|theme/[^/]+/(ajax|views|plugins/[^/]+/(ajax|views))/.+)\.php$#');
foreach ($pages as $path => $source) { $reader->page($path, $source); }
ksort($reader->found);

/** What a file is left to do on a GET, and why. A new line here is a deliberate act: a person clicking something is never the reason. */
$permitted = array(
	// The word names what to show, and shows it.
	'plugins/email_lists/admin/admin_email_recipients_modify.php' => array('[op]' => 'which of the two lists the page opens on, Add Groups or Exclude Groups'),
	'plugins/mailbox/admin/admin_mailbox_domains.php'             => array('[action]' => 'add opens the empty domain form'),
	'plugins/mailbox/logic/admin_mailbox_domains_logic.php'       => array('[action]' => 'add opens the empty domain form'),
	'plugins/mailbox/logic/mailbox_filters_logic.php'             => array('[op]' => 'new, edit and import open their forms'),
	'plugins/server_manager/views/admin/targets.php'              => array('[action]' => 'add opens the empty target form'),
	'plugins/server_manager/views/admin/nodes_edit.php'           => array('[action]' => 'an address the page has left, passed on to the one it has'),
	'plugins/server_manager/logic/profile_sites_logic.php'        => array('[action]' => 'a link that asks for a password is answered with the sentence that sends to the button'),
	// No browser session behind the write.
	'plugins/store/ajax/stripe_webhook.php'                       => array('->save' => 'Stripe\'s call, its signature checked before anything is read'),
	'plugins/store/logic/cart_charge_logic.php'                   => array('->save' => 'the return from a card payment, checked with the gateway first'),
	// A POST test this reader cannot follow.
	'plugins/joinery_ai/views/admin/chat_send.php'                => array('->save' => 'the message comes from $_POST alone, and an empty one is refused before anything is saved'),
	'utils/update_database.php'                                   => array('->save' => 'a browser is refused at the top of the file unless it sent a POST'),
);

section('Every page a followed link opens');

check(count($pages) > 400, 'The walk reads the pages', count($pages) . ' pages');
$acts = array();
foreach ($reader->found as $path => $whats) {
	foreach ($whats as $what => $line) {
		if (!isset($permitted[$path][$what])) { $acts[] = $path . ':' . $line . ' ' . $what; }
	}
}
check($acts === array(), 'None of them acts without asking whether the request is a POST',
	$acts ? 'put LibraryFunctions::isFormSubmission() before it: ' . implode(', ', $acts) : count($permitted) . ' files named with a reason');
$stale = array();
foreach ($permitted as $path => $whats) {
	foreach ($whats as $what => $why) {
		if (!isset($reader->found[$path][$what])) { $stale[] = $path . ' ' . $what; }
	}
}
check($stale === array(), 'No name on the list has stopped needing to be there', $stale ? 'remove: ' . implode(', ', $stale) : 'list is current');

section('What the walk sees and what it lets by');

/** What the walk reports in one made-up page, its helpers given as a second file. */
$reads = function (string $page, string $logic = ''): string {
	$one = new LinkActsReader();
	$one->learn('logic.php', '<?php ' . $logic);
	$one->page('page.php', '<?php ' . $page);
	$out = array();
	foreach ($one->found as $file => $whats) { $out[] = $file . ' ' . implode(' ', array_keys($whats)); }
	return implode(', ', $out);
};
$logic = function (string $body): string { return 'function x_logic(array $input): LogicResult { ' . $body . ' return LogicResult::render(array()); }'; };
$call = 'process_logic(x_logic(array_merge($_GET, $_POST)));';

foreach (array(
	'an action read from the merged input'       => array($call, $logic('if (($input["action"] ?? null) == "delete") { $row->soft_delete(); }'), 'logic.php [action] ->soft_delete'),
	'the same through a name of its own'          => array($call, $logic('$a = (string)($input["action"] ?? ""); if ($a === "cancel") { Billing::cancel(); }'), 'logic.php [action]'),
	'a save for a field the form sends'           => array($call, $logic('if (isset($input["name"])) { $row->save(); }'), 'logic.php ->save'),
	'a confirmation page a link can answer'       => array($call, $logic('if (!empty($input["confirm"])) { Rows::purge(); }'), 'logic.php [confirm]'),
	'$_REQUEST in the page itself'                => array('if (isset($_REQUEST["action"]) && $_REQUEST["action"] == "delete") { $row->undelete(); }', '', 'page.php [action] ->undelete'),
	'one branch without the test, beside one with' => array($call, $logic('if (LibraryFunctions::isFormSubmission() && $input["action"] == "a") { $row->save(); } elseif ($input["action"] == "b") { $row->permanent_delete(); }'), 'logic.php [action] ->permanent_delete'),
	'a helper the logic hands its input to'       => array($call, $logic('$r = x_actions($input);') . ' function x_actions(array $given) { if ($given["action"] === "retire") { Shard::retire(); } }', 'logic.php [action]'),
	'the test as an alternative'                  => array($call, $logic('if (LibraryFunctions::isFormSubmission() || isset($input["action"])) { $row->save(); }'), 'logic.php [action] ->save'),
	'a colon branch'                              => array('if (!empty($_GET["confirm"])): $row->save(); endif;', '', 'page.php [confirm] ->save'),
	'a page that saves whenever it is opened'     => array('$run = new Run(NULL); $run->save();', '', 'page.php ->save'),
) as $what => $case) {
	$got = $reads($case[0], $case[1]);
	check($got === $case[2], 'Reported: ' . $what, $got === '' ? 'nothing' : $got);
}
foreach (array(
	'the test in the condition'                    => array($call, $logic('if (LibraryFunctions::isFormSubmission() && ($input["action"] ?? "") === "delete") { $row->soft_delete(); }')),
	'an action that is empty on a GET'             => array($call, $logic('$action = LibraryFunctions::isFormSubmission() ? (string)($input["action"] ?? "") : ""; if ($action == "a") { $row->save(); } elseif ($action == "b") { $row->soft_delete(); }')),
	'an input that is empty on a GET, handed on'   => array($call, $logic('$posted = LibraryFunctions::isFormSubmission() ? $input : array(); x_actions($posted);') . ' function x_actions(array $given) { if (($given["action"] ?? "") === "retire") { $row->save(); } }'),
	'a name read first and tested where it is used' => array($call, $logic('$action = $input["action"] ?? ""; if (!LibraryFunctions::isFormSubmission() || $action !== "mine") { return LogicResult::render(array()); } $row->save();')),
	'REQUEST_METHOD, by hand'                      => array($call, $logic('if (($_SERVER["REQUEST_METHOD"] ?? "") !== \'POST\') { return LogicResult::render(array()); } $row->save();')),
	'$_POST itself'                                => array('if (isset($_POST["name"])) { $row->save(); } if ($_POST) { $row->save(); }', ''),
	'logic a page hands its $_POST alone'          => array('x_logic($_POST);', $logic('if (($input["action"] ?? "") === "delete") { $row->soft_delete(); }')),
	'the server\'s own write'                      => array('SystemBase::server_initiated_write(function () use ($row) { $row->save(); });', ''),
	'logic no page calls'                          => array('$x = 1;', $logic('$row->save();')),
) as $what => $case) {
	$got = $reads($case[0], $case[1]);
	check($got === '', 'Let by: ' . $what, $got === '' ? 'nothing reported' : $got);
}

harness_finish();
