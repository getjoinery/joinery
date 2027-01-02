<?php
/**
 * MailAddressList — the one parser and formatter for an address-list header
 * (To, Cc) across the mailbox plugin.
 *
 * Every ingest path — SMTP push, the relay's deferred parse, IMAP pull,
 * Joinery Direct — hands the To/Cc it has to fromHeader(), and every composed
 * row hands its typed lists to format(), so iem_to / iem_cc hold ONE shape no
 * matter how the message arrived:
 *
 *     "Ford, Tom" <tford@example.com>, "Beltran, Luis" <lubeltra@example.com>
 *
 * Display names are always double-quoted (with quotes, angle brackets, line
 * ends and hidden marks stripped first — the same hostile-name treatment iem_sender gets),
 * addresses are always in angle brackets, entries are joined by ", ". A reader
 * that respects double quotes can therefore split the list on commas without
 * ever splitting a name. Bare addresses with no name are stored bare.
 *
 * parse() handles what an RFC 5322 address-list actually contains: quoted
 * strings (whose commas and angle brackets are text), comments in parentheses,
 * groups ("Team: a@x, b@x;"), encoded words in display names, and a display
 * name that itself contains angle brackets (the last angle-addr is the address,
 * exactly as InboundEmailRouter::parseEmail treats From). Some programs encode
 * the address along with the name, which RFC 2047 forbids; an entry that shows
 * no address as written is read again decoded.
 *
 * Who a message is from is read by a stricter rule, oneSender(): a From line
 * names exactly one address or it names none. Quoted text and comments are
 * blanked before the address is looked for, and decoding comes last, so no
 * address can be shown that the line only holds as somebody's name.
 * senderText() writes the result the way iem_sender holds it, and storedSender()
 * reads such a text back. That one is stricter again: a stored text may also be
 * a decoded line, where a quote or a bracket out of somebody's name looks like
 * one of the line's own. The browser (mail_addresses.js) and the phones
 * (MailSender) follow the same rules; tests/fixtures/one_sender_cases.json is
 * the list all must pass.
 *
 * @version 1.5 - oneSender(), senderText() and storedSender(): the one reading of a From line and of what is stored for it; hidden marks leave every name, and an address holding one is no address
 * @version 1.4 - an entry whose address is itself inside an encoded word is read, not dropped (B445)
 * @version 1.3 - parse() can hand back the entries that hold no address, for a caller that must not drop one
 * @version 1.2 - every name and address comes out UTF-8: a raw Latin-1 name reads as Windows-1252 (B66)
 * @version 1.1 - an encoded-word name decodes through MailHeaderText, which keeps raw UTF-8 beside it (B30)
 */
class MailAddressList {

	/**
	 * The longest text senderText() writes; the name is what gives way, never the
	 * address. It is less than the 500 that iem_sender holds, so a longer stored
	 * text is one that was cut to fit, perhaps in the middle of its sender.
	 */
	const SENDER_BYTES = 496;

	/** How a stored sender begins whose From line names no single address. */
	const UNREADABLE = '(unreadable sender';

	/**
	 * Characters with no shape of their own, or that turn the text around them:
	 * they can make one address read as another. The two joiners (U+200C, U+200D)
	 * are not among them, for Persian and Hindi names and joined emoji need them.
	 */
	private const MARKS = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}\x{180E}\x{200B}\x{2060}-\x{2064}\x{206A}-\x{206F}\x{FEFF}\x{00AD}\x{E0000}-\x{E007F}]/u';

	/**
	 * What one side of an address is made of: no space, no mark, no character that
	 * belongs to a list, and none of the letters and signs that draw nothing
	 * (fillers, joiners, variation selectors), which a name may hold.
	 */
	private const ATOM = '[^\p{Z}\p{Cc}\p{Cf}<>"@,;:()\\\\\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1D159}\x{E0100}-\x{E01EF}]+';

	/** One address and nothing else. Its front may stand in quotes, as some phone companies gave them out: "ab..c"@x.example. */
	private const ADDRESS = '/^(?!.*=\?)(?:' . self::ATOM . '|"' . self::ATOM . '")@' . self::ATOM . '$/uD';

	/** A sender without a domain, as some machines write one: MAILER-DAEMON. */
	private const MACHINE = '/^[A-Za-z0-9._+-]+$/D';

	/**
	 * The one address a From line names, with its name; null when it does not
	 * name exactly one: two addresses, a quote or comment that never ends, a
	 * space or hidden mark inside the address.
	 *
	 * @return array{name:string,email:string}|null the address as it was written
	 */
	public static function oneSender(string $raw_line): ?array {
		$line = MailHeaderText::block($raw_line);
		$visible = self::blank($line, $closed);
		if (!$closed) {
			return null;
		}
		$name = '';
		$brackets = preg_match_all('/<([^<>]*)>/', $visible, $m, PREG_OFFSET_CAPTURE);
		if ($brackets > 1) {
			return null;
		}
		if ($brackets === 1) {
			$email = trim($m[1][0][0]);
			$rest = substr_replace($visible, ' ', $m[0][0][1], strlen($m[0][0][0]));
			// A bracket that has no partner, or a second sender beside this one. An @
			// that stands alone or begins a word belongs to a name: "Smith, J @ Acme".
			if (strpbrk($rest, '<>') !== false || (strpbrk($rest, ',;') !== false && preg_match('/[^\s,;]@[^\s,;]/', $rest))) {
				return null;
			}
			$name = substr($line, 0, $m[0][0][1]);
		} else {
			$email = trim($visible);
			// "a@x.example (Ann)": an old way of writing the name.
			if (preg_match('/^[^()]*\((.*)\)\s*$/sD', $line, $comment)) {
				$name = $comment[1];
			}
		}
		return self::isSender($email) ? array('name' => self::nameOf($name), 'email' => $email) : null;
	}

	private static function isSender(string $email): bool {
		return strlen($email) <= 320 && (preg_match(self::ADDRESS, $email) || preg_match(self::MACHINE, $email));
	}

	/**
	 * What iem_sender holds for a sender: '"Name" <address>', or the bare
	 * address. The address is always whole. A sender that could not be read
	 * says so, with the domain that vouched for the message where one did.
	 */
	public static function senderText(?array $one, string $domain = ''): string {
		if ($one === null) {
			return self::UNREADABLE . (preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $domain) ? ' at ' . $domain : '') . ')';
		}
		$room = max(0, self::SENDER_BYTES - strlen($one['email']) - 5);   // the quotes, the space, the brackets
		return self::format(array(array(
			'name'  => DocumentText::clip(self::cleanName((string)$one['name']), $room),
			'email' => $one['email'],
		)));
	}

	/**
	 * A stored iem_sender read back; null when it holds no address to show as
	 * one. It is what senderText() writes, or a plain name before one bracket
	 * with no other address in front of it, or a bare address, with a comment
	 * behind it that holds no address either.
	 *
	 * @return array{name:string,email:string}|null
	 */
	public static function storedSender(string $stored): ?array {
		if (strlen($stored) > self::SENDER_BYTES) {
			return null;
		}
		$name = '';
		$email = trim($stored);
		if (preg_match('/^([^<>]*)<([^<>]*)>$/D', $email, $m)) {
			$name = trim($m[1]);
			$email = trim($m[2]);
			if (strpos($name, '@') !== false && !preg_match('/^"[^"\\\\]*"$/D', $name)
					&& strcasecmp(trim($name, " \"'"), $email) !== 0) {
				return null;
			}
		} elseif (preg_match('/^([^()<>]*)\(([^"()<>@]*)\)$/D', $email, $m)) {
			$name = $m[2];
			$email = trim($m[1]);
		}
		return self::isSender($email) ? array('name' => self::cleanName(self::unquote($name)), 'email' => $email) : null;
	}

	/**
	 * iem_sender for a From header's value, as a string or as the array a
	 * header parser gives for one that repeats. '' when there is none.
	 */
	public static function senderFromHeader($value): string {
		$line = self::fromLine($value);
		return $line === '' ? '' : self::senderText(self::oneSender($line));
	}

	/** A From header's value as one line. Two that differ are two senders, so they name none. */
	public static function fromLine($value): string {
		return implode(', ', array_unique(array_filter(array_map('trim', array_map('strval', (array)$value)), 'strlen')));
	}

	/**
	 * Parse an address-list header VALUE (already unfolded, and as it came:
	 * decoding first would let a comma inside an encoded name split it) into
	 * entries.
	 *
	 * @param string[]|null $unread filled with the text of each entry that holds no address
	 * @return array<int, array{name:string,email:string}> in header order,
	 *         empty entries dropped, addresses de-duplicated case-insensitively.
	 */
	public static function parse(string $header, ?array &$unread = null): array {
		$unread = array();
		$entries = array();
		$seen = array();
		foreach (self::splitTopLevel($header) as $piece) {
			$piece = trim($piece);
			if ($piece === '') {
				continue;
			}
			$entry = self::parseEntry($piece);
			$found = $entry !== null ? array($entry) : self::insideEncodedWord($piece);
			if (!$found && trim(self::stripComments($piece)) !== '') {
				$unread[] = MailHeaderText::decode($piece);
			}
			foreach ($found as $entry) {
				$key = strtolower($entry['email']);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * The canonical stored string for a list of entries — what iem_to / iem_cc
	 * hold. Accepts the shape parse() returns and the shape EmailMessage keeps
	 * (['email' => ..., 'name' => ...]); a plain string entry is a bare address.
	 */
	public static function format(array $entries): string {
		$out = array();
		foreach ($entries as $entry) {
			if (is_string($entry)) {
				$entry = array('email' => $entry, 'name' => '');
			}
			$email = trim((string)($entry['email'] ?? ''));
			if ($email === '') {
				continue;
			}
			$name = self::cleanName((string)($entry['name'] ?? ''));
			if ($name === '' || strcasecmp($name, $email) === 0) {
				$out[] = $email;
			} else {
				$out[] = '"' . $name . '" <' . $email . '>';
			}
		}
		return implode(', ', $out);
	}

	/**
	 * Header value → canonical stored string. $value may be the string a header
	 * parser produced or the array it produces when the header repeated; a
	 * repeated To: is one list. Null / empty → ''.
	 */
	public static function fromHeader($value): string {
		if (is_array($value)) {
			$value = implode(', ', array_map('strval', $value));
		}
		$value = trim((string)$value);
		if ($value === '') {
			return '';
		}
		return self::format(self::parse($value));
	}

	/**
	 * The To, Cc and Reply-To lists from a raw wire header block — what a row
	 * stored before iem_to / iem_cc / iem_reply_to existed can still answer from
	 * its retained iem_raw_headers. Folded lines are joined; a repeated header is
	 * one list.
	 *
	 * @return array{to:string,cc:string,reply_to:string} canonical stored strings ('' when absent)
	 */
	public static function fromHeaderBlock(string $block): array {
		$found = array('to' => array(), 'cc' => array(), 'reply-to' => array());
		$current = null;
		foreach (preg_split('/\r\n|\n/', $block) as $line) {
			if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
				if ($current !== null) {
					$found[$current][count($found[$current]) - 1] .= ' ' . trim($line);
				}
				continue;
			}
			$current = null;
			if (preg_match('/^(to|cc|reply-to):\s*(.*)$/i', $line, $m)) {
				$current = strtolower($m[1]);
				$found[$current][] = trim($m[2]);
			}
		}
		return array(
			'to' => self::fromHeader($found['to']),
			'cc' => self::fromHeader($found['cc']),
			'reply_to' => self::fromHeader($found['reply-to']),
		);
	}

	/** Bare lowercase addresses from a stored (or header) list, in order. */
	public static function addresses(string $stored): array {
		$out = array();
		foreach (self::parse($stored) as $entry) {
			$out[] = strtolower($entry['email']);
		}
		return $out;
	}

	// ------------------------------------------------------------------ internals

	/**
	 * Split on commas (and group-closing semicolons) that sit outside quoted
	 * strings, comments and angle brackets. A group's "Name:" prefix is dropped
	 * so its members parse as ordinary entries.
	 */
	private static function splitTopLevel(string $s): array {
		$pieces = array();
		$buf = '';
		$len = strlen($s);
		$in_quote = false;
		$comment_depth = 0;
		$in_angle = false;
		for ($i = 0; $i < $len; $i++) {
			$c = $s[$i];
			if ($in_quote) {
				if ($c === '\\' && $i + 1 < $len) {
					$buf .= $c . $s[++$i];
					continue;
				}
				if ($c === '"') {
					$in_quote = false;
				}
				$buf .= $c;
				continue;
			}
			if ($comment_depth > 0) {
				if ($c === '\\' && $i + 1 < $len) {
					$buf .= $c . $s[++$i];
					continue;
				}
				if ($c === '(') {
					$comment_depth++;
				} elseif ($c === ')') {
					$comment_depth--;
				}
				$buf .= $c;
				continue;
			}
			switch ($c) {
				case '"':
					$in_quote = true;
					$buf .= $c;
					break;
				case '(':
					$comment_depth = 1;
					$buf .= $c;
					break;
				case '<':
					$in_angle = true;
					$buf .= $c;
					break;
				case '>':
					$in_angle = false;
					$buf .= $c;
					break;
				case ':':
					// A group label ("Team:") outside an angle-addr — drop the
					// label, keep the members. Inside angle brackets a colon is
					// part of a route or an IPv6 literal.
					if ($in_angle) {
						$buf .= $c;
					} else {
						$buf = '';
					}
					break;
				case ',':
				case ';':
					if ($in_angle) {
						$buf .= $c;
					} else {
						$pieces[] = $buf;
						$buf = '';
					}
					break;
				default:
					$buf .= $c;
			}
		}
		$pieces[] = $buf;
		return $pieces;
	}

	/** One top-level piece → entry, or null when it carries no address. */
	private static function parseEntry(string $piece): ?array {
		$name = '';
		// The address is the LAST angle-addr outside quotes and comments;
		// whatever precedes it is the name.
		$visible = self::blank($piece, $closed);
		if (preg_match_all('/<([^<>]*)>/', $closed ? $visible : $piece, $mm, PREG_OFFSET_CAPTURE)) {
			$last = end($mm[1]);
			$email = substr($piece, $last[1], strlen($last[0]));
			$name = substr($piece, 0, $last[1] - 1);
		} else {
			// Bare address, possibly with a comment: "a@x (Alice)".
			$email = $piece;
		}
		$email = MailHeaderText::block(trim(self::stripComments($email), " \t"));
		$email = preg_match('/^"[^"]+"@/', $email) ? $email : trim($email, " \t\"'");
		if (strpos($email, '@') === false || preg_match(self::MARKS, $email)) {
			return null;
		}
		return array('name' => self::nameOf(self::stripComments($name)), 'email' => $email);
	}

	/** A name as it stands in a header line → text to show. */
	private static function nameOf(string $name): string {
		// Encoded words, raw UTF-8 and an old client's raw Latin-1 all come out UTF-8.
		return self::cleanName(MailHeaderText::decode(self::unquote($name)));
	}

	private static function unquote(string $name): string {
		$name = trim($name);
		return strlen($name) >= 2 && $name[0] === '"' && substr($name, -1) === '"'
			? (string)preg_replace('/\\\\(.)/s', '$1', substr($name, 1, -1)) : $name;
	}

	/**
	 * The entries an encoded word hides in a piece that shows no address as
	 * written: one, name and address encoded together, or a whole list encoded
	 * as one. Empty unless all of the decoded text is accounted for, so a caller
	 * that must not drop anything gets such a piece back as it is.
	 */
	private static function insideEncodedWord(string $piece): array {
		$text = MailHeaderText::decode($piece);
		if ($text === $piece || strpos($text, '@') === false || preg_match('/[\r\n]/', $text)) {
			return array();
		}
		$plain = function (?array $entry): bool {
			return $entry !== null && preg_match(self::ADDRESS, $entry['email']) === 1;
		};
		// One address: a comma before it belongs to the name ("Ford, Tom <t@x>").
		$whole = self::parseEntry($text);
		if ($plain($whole) && substr_count($text, '@') === 1) {
			return array($whole);
		}
		$entries = array();
		foreach (self::splitTopLevel($text) as $part) {
			if (trim($part) === '') {
				continue;
			}
			$entry = self::parseEntry(trim($part));
			if (!$plain($entry)) {
				return array();
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * $s with its quoted strings and comments turned into spaces, byte for byte,
	 * so a position in one is the same position in the other. $closed is false
	 * when a quote or a comment never ends. What stands directly before an @ is
	 * part of an address, not text: a quoted front ("ab..c"@x.example) stays as it
	 * is, and one that holds more than an address may becomes quote marks, which
	 * no address holds.
	 */
	private static function blank(string $s, ?bool &$closed = null): string {
		$out = '';
		$in_quote = false;
		$depth = 0;
		$start = 0;
		for ($i = 0, $len = strlen($s); $i < $len; $i++) {
			$c = $s[$i];
			if (!$in_quote && $depth === 0 && $c !== '"' && $c !== '(') {
				$out .= $c;
				continue;
			}
			$start = $in_quote || $depth > 0 ? $start : $i;
			$out .= ' ';
			if ($in_quote || $depth > 0) {
				if ($c === '\\' && $i + 1 < $len) {
					$out .= ' ';
					$i++;
				} elseif ($in_quote) {
					$in_quote = $c !== '"';
				} else {
					$depth += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
				}
				if (!$in_quote && $depth === 0 && ($s[$i + 1] ?? '') === '@') {
					$front = substr($s, $start, $i - $start + 1);
					$out = substr($out, 0, $start)
						. (preg_match('/^"' . self::ATOM . '"$/uD', $front) ? $front : str_repeat('"', strlen($front)));
				}
			} elseif ($c === '"') {
				$in_quote = true;
			} else {
				$depth = 1;
			}
		}
		$closed = !$in_quote && $depth === 0;
		return $out;
	}

	/** Remove RFC 5322 comments — parenthesised text outside quoted strings. */
	private static function stripComments(string $s): string {
		$out = '';
		$len = strlen($s);
		$in_quote = false;
		$depth = 0;
		for ($i = 0; $i < $len; $i++) {
			$c = $s[$i];
			if ($in_quote) {
				if ($c === '\\' && $i + 1 < $len) {
					$out .= $c . $s[++$i];
					continue;
				}
				if ($c === '"') {
					$in_quote = false;
				}
				$out .= $c;
				continue;
			}
			if ($depth > 0) {
				if ($c === '\\' && $i + 1 < $len) {
					$i++;
					continue;
				}
				if ($c === '(') {
					$depth++;
				} elseif ($c === ')') {
					$depth--;
				}
				continue;
			}
			if ($c === '"') {
				$in_quote = true;
			} elseif ($c === '(') {
				$depth = 1;
				continue;
			}
			$out .= $c;
		}
		return $out;
	}

	/**
	 * A display name is text somebody else chose: strip what could forge a
	 * second address, fold into another header or turn the text around it,
	 * and a backslash, which would undo the closing quote; collapse whitespace.
	 */
	private static function cleanName(string $name): string {
		$name = preg_replace(self::MARKS, '', MailHeaderText::block($name));
		$name = preg_replace('/[\p{Cc}"<>\\\\]+/u', ' ', $name);
		return trim(preg_replace('/\p{Z}+/u', ' ', $name));
	}
}
