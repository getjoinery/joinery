<?php
/**
 * LogRedactor — mask secrets and personal data in text that leaves the site.
 *
 * The PHP port of the agent's redact package (joinery-agent/redact), rule for
 * rule, so a log line masked on the node by the agent and one masked here by
 * the platform read the same. Used wherever text is about to leave this site
 * or reach someone who should not see its secrets: a problem report's bundle,
 * the management API's recent-errors lines, the plane's job page.
 *
 * text() masks everything the agent's redact.Text() masks:
 *
 *   - credential VALUES under a credential's name ($secret_keys, or a name
 *     holding password, passwd, passphrase, token or secret), in the shapes
 *     the platform writes: var_export, JSON, JSON quoted inside JSON, print_r,
 *     KEY=value, "password: value", --clone-key= flags, and the Authorization,
 *     Cookie, Set-Cookie and API key headers; a URL's userinfo password; the
 *     key name stays so the line still reads;
 *   - in a page address, every query value but a plain number: ?q=, ?email=
 *     and ?act_code= all say more than a diagnosis needs;
 *   - keys a provider marks with a prefix (sk_live_, whsec_, sk-, ghp_ ...),
 *     which keep the prefix, and a signed web token (eyJ...);
 *   - the values a database error quotes: a key's value, a failing row, an
 *     echoed statement and its bound parameters. These are cut by where they
 *     stand, since a name or a password hash has no shape;
 *   - the personal half of an email address: local@example.com becomes
 *     <email>@example.com;
 *   - IPv4 and IPv6 literals, which become <ip>;
 *   - standalone opaque tokens (32 or more hex characters mixing digits and
 *     letters, or 32 or more base64 characters carrying digits and both
 *     cases), which become <token>.
 *
 * secrets() masks only the values under a credential's name (no URL userinfo,
 * page address, prefix, database value, email, IP or token): the display-time pass the server manager's job page
 * has always applied, which SmSecretRedactor delegates to.
 *
 * Version strings, timestamps, file paths, setting names and class names pass
 * through unchanged; a redactor that eats the diagnosis is as useless as one
 * that leaks it.
 *
 * Free-text redaction masks SHAPES. A member's name inside an exception
 * message is not a shape and passes. That is why a problem report shows the
 * reporter everything it will send before it is sent.
 *
 * The key list is pinned equal to the agent's redact/keys.go, and the shared
 * cases (tests/unit/fixtures/redaction_cases.json) to the agent's copy, by
 * tests/unit/agent_redactor_parity_test.php.
 *
 * @version 1.2.1 - an app password in an address (jm-PUBLIC-SECRET) loses its secret half
 * @version 1.2.0 - errorMessage(): an exception's message as it is recorded; a quoted value after "password:"
 * @version 1.1.0 - every credential name in every quoted shape, headers, page addresses, provider
 *                 key prefixes, and the agent's database error and address rules
 * @version 1.0.1 - the clone keys are named as the retired Clone's leftovers
 * @version 1.0.0
 */
class LogRedactor {

	const MASK = '********';

	/** The most of an exception's message that is read. */
	const ERROR_MESSAGE_BYTES = 20000;

	/** The most that is dropped before that cut: no rule knows half an address or half a password. */
	const ERROR_MESSAGE_EDGE = 500;

	/**
	 * Credential key names whose value is masked. Mirrors the agent's
	 * secretKeys entry for entry and in the same order.
	 *
	 * Longest first where one name is a prefix of another: the alternation is
	 * tried in order, so 'credentials' ahead of 'credentials_b64' would match
	 * the prefix and then fail on the closing quote. Backtracking saves it in
	 * this engine, but the ordering says what is meant without relying on that.
	 */
	private static $secret_keys = array(
		'secret_key', 'access_key', 'application_key', 'app_key', 'api_key',
		'api_secret', 'apk_secret_key', 'password', 'passwd', 'token', 'secret',
		// The code in an account mail's link: it sets a password or confirms an address.
		'act_code',
		// A bearer token and a dump password, in the job rows the retired
		// Clone left on a management node.
		'export_key', 'clone_key',
		// A storage target's credential, as it travels in a backup job's
		// parameters and in a config heredoc.
		'credentials_b64', 'credentials',
	);

	/** The credential key names, for the parity test and for callers that list them. */
	public static function secretKeys(): array {
		return self::$secret_keys;
	}

	/**
	 * $text with credential values, the personal half of email addresses, IP
	 * literals and opaque tokens masked. Safe on any string; a string carrying
	 * none of them comes back unchanged. A non-string is returned as is.
	 */
	public static function text($text) {
		if (!is_string($text) || $text === '') {
			return $text;
		}

		// First, while the text is as the database wrote it: a later rule that
		// masked half a row would leave the other half looking like prose.
		$text = self::databaseErrors($text);

		// scheme://user:password@host — the password half of a URL's userinfo.
		$text = preg_replace('~([A-Za-z][A-Za-z0-9+.\-]*://[^\s:/@]+:)[^\s@/]+@~', '${1}' . self::MASK . '@', $text);

		$text = self::secrets($text);

		// A page address's query: every value but a plain number, and the … a page
		// address already shown masked carries.
		$text = preg_replace_callback('~([?&][A-Za-z_][A-Za-z0-9_.\-\[\]%]*=)([^&\s"\'\\\\<>#]+)~', function ($m) {
			return preg_match('~^(?:[0-9]{1,12}|…)$~D', $m[2]) ? $m[0] : $m[1] . self::MASK;
		}, $text);

		// Authorization: Bearer <token>.
		$text = preg_replace('~\b(bearer\s+)[A-Za-z0-9._\~+/\-]+=*~i', '${1}' . self::MASK, $text);

		// An app password of ours (jm-PUBLIC-SECRET), which an AI tool's address
		// carries (/joinery_ai/use/...). The public half stays: it says whose it is.
		$text = preg_replace('~\b(jm(?:-|%2D)[a-z2-7]{16}(?:-|%2D))[a-z2-7]{52}~i', '${1}' . self::MASK, $text);

		// A key its provider marks with a prefix. A run of small letters is a
		// word (sk-translations-file), not a key.
		$text = preg_replace_callback('~\b((?:sk|rk)_(?:live|test)_|whsec_|sk-|fw_|gh[pousr]_|xox[abprs]-)([A-Za-z0-9_\-]{16,})~', function ($m) {
			return preg_match('~[0-9A-Z]~', $m[2]) ? $m[1] . self::MASK : $m[0];
		}, $text);
		// A signed web token: three base64 parts, the first a JSON object.
		$text = preg_replace('~\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}(?:\.[A-Za-z0-9_\-]*)?~', '<token>', $text);

		// local@domain; the domain is what a mail diagnosis needs, so it stays.
		// A systemd unit instance (postfix@-.service, postgresql@18-main.service)
		// has an address's shape and is a unit's name.
		$text = preg_replace_callback('~[A-Za-z0-9._%+\-]+@((?:[A-Za-z0-9\-]+\.)+[A-Za-z]{2,})\b~', function ($m) {
			return preg_match('~\.(?:service|socket|timer|mount|target|slice|scope|path|device|automount|swap)$~D', $m[1])
				? $m[0] : '<email>@' . $m[1];
		}, $text);

		// An IPv4 address written inside an IPv6 one (::ffff:203.0.113.9), taken
		// whole before the rules below can take half of it.
		$text = preg_replace('~(^|[^A-Za-z0-9_:])(?:(?:[0-9a-fA-F]{1,4}:){1,6}:|::)(?:[0-9a-fA-F]{1,4}:){0,5}(?:\d{1,3}\.){3}\d{1,3}\b~', '${1}<ip>', $text);

		// IPv6: the full eight-group form, or a form carrying "::" with groups
		// in front; with nothing in front (::1) a group must follow and no word
		// character or colon may precede, so PathHelper::getThemeFilePath and
		// the any-address [::] are left alone. The \b at the end tells ::1 from a
		// PostgreSQL cast ('sent'::character, now()::date), whose hex letters run
		// on into a word.
		$text = preg_replace('~\b(?:[0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}\b~', '<ip>', $text);
		$text = preg_replace('~\b(?:[0-9a-fA-F]{1,4}:){1,7}:(?:[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6})?~', '<ip>', $text);
		$text = preg_replace('~(^|[^A-Za-z0-9_:])::[0-9a-fA-F]{1,4}(?::[0-9a-fA-F]{1,4}){0,6}\b~', '${1}<ip>', $text);

		// IPv4: four dotted octets. A version string has three parts.
		$text = preg_replace('~\b(?:\d{1,3}\.){3}\d{1,3}\b~', '<ip>', $text);

		// Opaque tokens: a hex run mixing digits and letters, and a base64 run
		// carrying a digit and both cases — so a long number, a run of one
		// letter or a long CamelCase class name is never a "token".
		$text = preg_replace_callback('~\b[0-9a-fA-F]{32,}\b~', function ($m) {
			$digit = preg_match('~[0-9]~', $m[0]) === 1;
			$letter = preg_match('~[a-fA-F]~', $m[0]) === 1;
			return ($digit && $letter) ? '<token>' : $m[0];
		}, $text);
		$text = preg_replace_callback('~(^|[^A-Za-z0-9+/_\-])([A-Za-z0-9+]{32,}={0,2})(\z|[^A-Za-z0-9+/_\-])~', function ($m) {
			$run = $m[2];
			if (preg_match('~[0-9]~', $run) && preg_match('~[A-Z]~', $run) && preg_match('~[a-z]~', $run)) {
				return $m[1] . '<token>' . $m[3];
			}
			return $m[0];
		}, $text);

		return $text;
	}

	/**
	 * An exception's message as every record of it holds it: the row, the log
	 * line, the grouping hash, what a page shows. One function, so they agree.
	 * A message quotes what was sent and can be as long as the request was, so
	 * it is cut first; a byte that is no text, which the database and
	 * json_encode() both refuse, is replaced. What the cut went through (jane@,
	 * https://user:pass) is masked by no rule, so of a cut message the end that
	 * the mask left as it was goes too.
	 */
	public static function errorMessage(string $message): string {
		$message = str_replace("\0", '', $message);   // no text either, and mb_scrub() leaves it
		$read = mb_scrub(substr($message, 0, self::ERROR_MESSAGE_BYTES), 'UTF-8');
		$text = (string)self::text($read);
		if (strlen($message) <= self::ERROR_MESSAGE_BYTES) {
			return $text;
		}
		// How many bytes the two have in common at their ends.
		$same = strspn(strrev($read) ^ strrev($text), "\0", 0, self::ERROR_MESSAGE_EDGE);
		return mb_strcut($text, 0, strlen($text) - $same, 'UTF-8');
	}

	/**
	 * Every string value in $value masked with text(), descending into arrays.
	 * Values of other types are left alone: a number or a bool is not text a
	 * person wrote.
	 */
	public static function fields($value) {
		if (is_string($value)) {
			return self::text($value);
		}
		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = self::fields($v);
			}
		}
		return $value;
	}

	/**
	 * The values a PostgreSQL or psql error quotes, cut by where they stand. What
	 * a diagnosis needs is kept: the table, the column and key names, the line of
	 * a COPY, the kind of error. Each rule matches anywhere in a line, since a PDO
	 * message carries ERROR and DETAIL on one, and several cut to the end of the
	 * line, since a statement has no end mark. The agent's redact/database.go.
	 */
	private static function databaseErrors(string $text): string {
		// Key (usr_email)=(jane@example.org) already exists. The value runs to
		// one of PostgreSQL's own endings, or to the end of the line.
		$text = preg_replace_callback(
			'~((?:\bKey|\bexisting key) \([^\n]*?\)=\()([^\n]*?)(\) (?:already exists|is not present in table|is still referenced from table|conflicts with)|$)~m',
			function ($m) { return $m[1] . '<value>' . ($m[3] === '' ? ')' : $m[3]); }, $text);
		$rules = array(
			// CONTEXT:  COPY usr_users, line 5, column usr_email: "jane@example.org"
			'~(COPY [A-Za-z0-9_."]+, line \d+(?:, column [A-Za-z0-9_."]+)?): [^\n]*~' => '${1}',
			// DETAIL:  Failing row contains (5, Jane, jane@example.org, ...).
			'~(Failing row contains) \([^\n]*~' => '${1} (<row>)',
			// STATEMENT: (the server log), QUERY: (a function's context), LINE 1: (psql's echo)
			'~\b(STATEMENT|QUERY):[^\n]*~' => '${1}: <statement>',
			'~\b(LINE \d+:)[^\n]*~' => '${1} <statement>',
			// LOG:  statement: INSERT ...   LOG:  duration: 12.3 ms  execute <unnamed>: UPDATE ...
			'~\b(statement|(?:execute|bind|parse) (?:<unnamed>|[A-Za-z0-9_]+)(?:/[A-Za-z0-9_<>]+)?): [^\n]*~' => '${1}: <statement>',
			// DETAIL:  parameters: $1 = 'jane@example.org', $2 = '...'
			'~\b(parameters?:?) \$\d+ = [^\n]*~' => '${1} <values>',
			// invalid input syntax for type integer: "jane"
			'~((?:invalid input (?:syntax for type|value for enum) [A-Za-z0-9_ ."\[\]]+?|value out of range|malformed [a-z]+ literal)): "[^\n]*~' => '${1}: <value>',
			// value "99999999999" is out of range for type integer
			'~\bvalue "[^"\n]*" (is out of range)~' => 'value <value> ${1}',
			// syntax error at or near "Doe"
			'~(syntax error at or near) "[^\n]*~' => '${1} <value>',
			// DETAIL:  Token "Jane" is invalid.
			'~\bToken "[^\n]*" (is invalid)~' => 'Token <value> ${1}',
			// CONTEXT:  JSON data, line 1: {"name":"Jane...
			'~(JSON data, line \d+): [^\n]*~' => '${1}: <value>',
		);
		return preg_replace(array_keys($rules), array_values($rules), $text);
	}

	/**
	 * Every quoted value under a quoted credential name masked: 'name' => 'x',
	 * "name": "x", ['name'] = 'x', and the same with the quotes escaped, as JSON
	 * inside JSON writes them. A value ends at a quote written the way its first
	 * one was, so the other kind of quote inside it, or an escaped one, does not
	 * end it early; a line cut off inside a value loses the rest of the line.
	 */
	private static function quotedValues(string $text, string $name): string {
		$out = '';
		$pos = 0;
		while (preg_match('~[\'"](?:' . $name . ')\\\\*[\'"]\]?\s*(?:=>|:|=)\s*(\\\\*)([\'"])~i', $text, $m, PREG_OFFSET_CAPTURE, $pos)) {
			$start = $m[0][1] + strlen($m[0][0]);
			$escapes = strlen($m[1][0]);
			$quote = $m[2][0];
			$end = null;
			$at = $start;
			while (($at = strpos($text, $quote, $at)) !== false) {
				$before = 0;
				while ($at - $before > $start && $text[$at - $before - 1] === '\\') {
					$before++;
				}
				if ($before < $escapes || $before % (2 * ($escapes + 1)) === $escapes) {
					$end = $at - min($before, $escapes);
					break;
				}
				$at++;
			}
			if ($end === null) {
				$line = strpos($text, "\n", $start);
				$end = $line === false ? strlen($text) : $line;
			}
			$out .= substr($text, $pos, $start - $pos) . self::MASK;
			$pos = $end;
			if ($at !== false) {
				// Past the closing quote, which is not the first quote of a name.
				$out .= substr($text, $end, $at + 1 - $end);
				$pos = $at + 1;
			}
		}
		return $out . substr($text, $pos);
	}

	/**
	 * $text with credential values masked, and nothing else. Safe on any
	 * string; a value with no secret material passes through unchanged.
	 */
	public static function secrets($text) {
		if (!is_string($text) || $text === '') {
			return $text;
		}

		// A name is a credential's when it is one of the secret keys (written with
		// _ or -, with or without a prefix such as stripe_), or holds a password
		// word, token or secret after other words, or starts as one of $starts. A
		// name that only starts with token is a count or a type (token_count).
		$keys = str_replace('_', '[_\-]', implode('|', self::$secret_keys));
		$starts = '(?:password|passwd|passphrase)(?:[0-9]+|_(?:again|confirm|confirmation|repeat|new|old|hash))?'
			. '|secret(?:[0-9]+|_[a-z0-9_]*key)?';
		$holds = '(?:password|passwd|passphrase|token|secret)';
		$name = '[a-z0-9_.\-]*[a-z0-9_.\-]' . $holds . '[a-z0-9_\-]*|' . $starts . '|(?:[a-z0-9_.\-]*[_.\-])?(?:' . $keys . ')';

		$text = self::quotedValues($text, $name);

		// print_r's [name] => value, to the end of its line.
		$text = preg_replace('/(\[(?:' . $name . ')\][ \t]*=>[ \t]*)[^\s][^\r\n]*/i', '${1}' . self::MASK, $text);

		// Headers. The scheme of an Authorization stays; a Cookie goes whole.
		$text = preg_replace('/(\b(?:proxy-)?authorization[\'"]?\s*[:=]\s*[\'"]?(?:[a-z][a-z0-9\-]*[ \t]+)?)[^\s\'"]+/i', '${1}' . self::MASK, $text);
		$text = preg_replace('/(\b(?:set-)?cookie[\'"]?\s*:\s*[\'"]?)[^\s=;\'"]+=[^\r\n\'"]*/i', '${1}' . self::MASK, $text);
		$text = preg_replace('/(\b(?:secret-key|api-key|access-key|auth-token)\s*:\s*)([^\s\'"]+)/i', '${1}' . self::MASK, $text);

		// "password: value" and "smtp_password = 'value'", as a config file or a person writes it.
		// (++: a long value must not run the match out of room, which would lose the whole text.)
		$text = preg_replace('/(\b[a-z0-9_]*(?:password|passwd|passphrase)\s*(?:=>|[:=])\s+)(?:\'(?:[^\'\\\\\n]++|\\\\[^\n])++\'?|"(?:[^"\\\\\n]++|\\\\[^\n])++"?|[^\s\'"]+)/i', '${1}' . self::MASK, $text);

		// The bootstrap's --clone-key=KEY flag (a quoted or bare value).
		$text = preg_replace('/(--clone-key=)(\'[^\']*\'|"[^"]*"|\S+)/', '${1}' . self::MASK, $text);

		// Assignments: PGPASSWORD=..., AWS_SECRET_ACCESS_KEY=..., GITHUB_TOKEN=...
		// (a console command) and, in any case, password=..., dbpassword=...,
		// csrf_token=..., api_key=... (a DSN, a query string or a config dump).
		$text = preg_replace(
			'/\b([a-z][a-z0-9_]*' . $holds . '[a-z0-9_]*|' . $starts . '|(?:[a-z0-9_]*_)?(?:' . $keys . '))=(?!\s)(\'[^\']*\'|"[^"]*"|\S+)/i',
			'${1}=' . self::MASK,
			$text
		);
		// A name ending in _KEY qualifies only in the conventional uppercase
		// spelling (API_KEY, DEPLOY_KEY). Lowercase names ending in _key are
		// the shape of flags and column names (--key=path,
		// primary_key=usr_user_id), which carry no secret. Bare KEY anywhere
		// would swallow SSH_KEY_PATH, which is a path.
		$text = preg_replace(
			'/\b([A-Z][A-Z0-9_]*_KEY)=(?!\s)(\'[^\']*\'|"[^"]*"|\S+)/',
			'${1}=' . self::MASK,
			$text
		);

		return $text;
	}
}
