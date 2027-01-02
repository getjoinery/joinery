<?php
/**
 * AuthenticationResults - read SPF/DKIM/DMARC verdicts from a message's
 * Authentication-Results header (RFC 8601).
 *
 * The application NEVER computes these verdicts. The receiving MTA's milter
 * (rspamd) evaluates SPF/DKIM/DMARC at SMTP time — when the connecting client
 * IP is still available — and stamps the result in an Authentication-Results
 * header. This class turns that header into structured
 * verdicts the router stores and the UI shows.
 *
 * Trust model: a message can arrive carrying attacker-supplied
 * Authentication-Results lines from upstream hops. We ONLY honor lines whose
 * authserv-id matches our own mail host (Postfix's myhostname, which rspamd
 * stamps under, == mailbox_mail_hostname). Lines stamped by anyone else are
 * ignored. When no line matches our authserv-id, fromMessage() returns null and
 * the router records 'unverified' — never a verdict, never a hand-rolled 'fail'.
 *
 * rspamd strips every line a message arrives with and stamps one of its own
 * carrying all three verdicts. Every line under our authserv-id is still
 * MERGED, so a verifier that stamps one line per check reads the same.
 * Multiple dkim= entries (oversigning, multiple signatures) resolve to the
 * strongest result (a pass wins over a fail).
 *
 * The line also repeats text the sender chose: the envelope address and the
 * greeting name of the sending server. A sender may put quotes, semicolons and
 * results of their own into those. So a line must be written cleanly (clean())
 * for a pass on it to count, and a pass is only worth something for the domain
 * it names. The router holds dmarcDomain() against the address the message
 * shows, and InboundEmailMessage::senderAttested() holds passedDomains()
 * against it where there is no DMARC pass.
 *
 * This class is single-purpose: the standard Authentication-Results header
 * only. Webhook providers (Mailgun/SendGrid/SES) report their own SPF/DKIM/DMARC
 * verdicts, which they map in their handleInbound() and the router prefers over
 * this header — see InboundEmailRouter::readAuthResults() and
 * specs/inbound_mailgun_verification.md.
 *
 * @version 1.3 - a line the sender has written into proves nothing (clean()); dmarcDomain() and passedDomains() say for which domains something passed
 * @version 1.2 - dmarcPolicy(): the (policy=…) a DMARC line names, read from the same line as its verdict
 * @version 1.1 - extractHeaders() is public: the message timeline walks the Received: chain with it
 * @version 1.0
 */

class AuthenticationResults {

	/** @var string|null lowercased verdict token, or null if the method was not asserted */
	private $spf;
	private $dkim;
	private $dmarc;
	/** @var string|null the DMARC policy the sender's domain published (none, quarantine, reject), from the dmarc line's (policy=…) */
	private $dmarc_policy;
	/** @var string|null signing domain (dkim header.d) / envelope-sender domain (spf smtp.mailfrom) */
	private $dkim_domain;
	private $spf_domain;
	/** @var string|null the From domain a DMARC pass was given for (header.from) */
	private $dmarc_domain;
	/** @var string[] every domain an SPF or DKIM pass was given for */
	private $passed_domains = array();

	private function __construct() {}

	public function spf()         { return $this->spf; }
	public function dkim()        { return $this->dkim; }
	public function dmarc()       { return $this->dmarc; }
	public function dmarcPolicy() { return $this->dmarc_policy; }
	public function dkimDomain()  { return $this->dkim_domain; }
	public function spfDomain()   { return $this->spf_domain; }
	public function dmarcDomain() { return $this->dmarc_domain; }
	public function passedDomains(): array { return $this->passed_domains; }

	/**
	 * @return array{spf:?string,dkim:?string,dmarc:?string,dmarc_policy:?string,dkim_domain:?string,spf_domain:?string}
	 */
	public function toArray(): array {
		return array(
			'spf'          => $this->spf,
			'dkim'         => $this->dkim,
			'dmarc'        => $this->dmarc,
			'dmarc_policy' => $this->dmarc_policy,
			'dkim_domain'  => $this->dkim_domain,
			'spf_domain'   => $this->spf_domain,
		);
	}

	/**
	 * Build verdicts from a raw MIME message, trusting only Authentication-Results
	 * lines stamped by $authserv_id (our mail host).
	 *
	 * @param string $raw_message  Full raw MIME (headers + body).
	 * @param string $authserv_id  Our authserv-id (the mail hostname). Empty => trust nothing.
	 * @return self|null  null when no trusted Authentication-Results line is present.
	 */
	public static function fromMessage(string $raw_message, string $authserv_id): ?self {
		$authserv_id = strtolower(trim($authserv_id));
		if ($authserv_id === '') {
			// No configured authserv-id => we cannot attribute any line to us.
			return null;
		}

		$lines = self::extractHeaders($raw_message, 'authentication-results');
		if (!$lines) {
			return null;
		}

		$matched = false;
		$spf = $dkim = $dmarc = $dmarc_policy = null;
		$dkim_domain = $spf_domain = $dmarc_domain = null;
		$passed = array();

		foreach ($lines as $line) {
			$clean = self::clean($line);
			$segments = self::splitSegments($line);
			if (!$segments) {
				continue;
			}
			// First segment is the authserv-id (optionally followed by a version
			// token). Compare its first whitespace-delimited token to ours.
			$first = preg_split('/\s+/', trim($segments[0]));
			$lineAuthserv = strtolower($first[0] ?? '');
			if ($lineAuthserv !== $authserv_id) {
				continue; // upstream / foreign line — ignore (anti-spoofing)
			}
			$matched = true;

			for ($i = 1; $i < count($segments); $i++) {
				$seg = trim($segments[$i]);
				if ($seg === '') {
					continue;
				}
				if (!preg_match('/^([A-Za-z][A-Za-z0-9-]*)\s*=\s*([A-Za-z0-9]+)/', $seg, $m)) {
					continue;
				}
				$method = strtolower($m[1]);
				$result = strtolower($m[2]);
				if (!$clean) {
					// Nothing good is taken from such a line. A fail still stands:
					// writing into the line must not save a message from Spam.
					if ($result === 'fail' && in_array($method, array('spf', 'dkim', 'dmarc'), true)) {
						$$method = self::strongest($$method, 'fail');
					}
					continue;
				}

				switch ($method) {
					case 'spf':
						$spf = self::strongest($spf, $result);
						$d = self::prop($seg, array('smtp.mailfrom', 'smtp.helo'));
						if ($d !== null) { $spf_domain = $d; }
						if ($result === 'pass') { $passed[] = self::envelopeDomain($seg); }
						break;
					case 'dkim':
						$dkim = self::strongest($dkim, $result);
						$d = self::prop($seg, array('header.d', 'header.i'));
						// Keep the domain that accompanies a pass when possible.
						if ($d !== null && ($dkim_domain === null || $result === 'pass')) {
							$dkim_domain = $d;
						}
						if ($result === 'pass') { $passed[] = self::domainProp($seg, 'header\.d') ?? self::domainProp($seg, 'header\.i'); }
						break;
					case 'dmarc':
						$dmarc = self::strongest($dmarc, $result);
						// The policy belongs to the verdict it came with: keep it only when
						// its line is the one whose result was kept.
						$p = self::policyOf($seg);
						if ($p !== null && $result === $dmarc) {
							$dmarc_policy = $p;
						}
						if ($result === 'pass') { $dmarc_domain = $dmarc_domain ?? self::domainProp($seg, 'header\.from'); }
						break;
					// spf/dkim/dmarc only; other methods (iprev, auth, arc) ignored.
				}
			}
		}

		if (!$matched) {
			return null;
		}

		$obj = new self();
		$obj->spf          = $spf;
		$obj->dkim         = $dkim;
		$obj->dmarc        = $dmarc;
		$obj->dmarc_policy = $dmarc_policy;
		$obj->dkim_domain  = $dkim_domain;
		$obj->spf_domain   = $spf_domain;
		$obj->dmarc_domain = $dmarc_domain;
		$obj->passed_domains = array_values(array_unique(array_filter($passed)));
		return $obj;
	}

	/**
	 * Is the line written the way a verifier writes one, with nothing of the
	 * sender's grown into it? A quoted piece holds anything but a quote, a
	 * backslash or a semicolon; outside quotes there is neither quote nor
	 * backslash; and SPF and DMARC are each answered at most once.
	 */
	private static function clean(string $line): bool {
		$rest = preg_replace('/"[^"\\\\;]*"/', '', $line);
		return $rest !== null && strpbrk($rest, '"\\') === false
			&& preg_match_all('/(?:^|;)\s*spf\s*=/i', $rest) <= 1
			&& preg_match_all('/(?:^|;)\s*dmarc\s*=/i', $rest) <= 1;
	}

	/**
	 * The domain an SPF result was given for: the value at the END of the
	 * segment, and only when the segment names one once. The comment before it
	 * repeats the sender's own text.
	 */
	private static function envelopeDomain(string $segment): ?string {
		if (preg_match_all('/smtp\.(?:mailfrom|helo)\s*=/i', $segment) !== 1
				|| !preg_match('/\ssmtp\.(?:mailfrom|helo)=("?)(?:[^\s"@]*@)?([A-Za-z0-9.-]+)\1\s*$/i', $segment, $m)) {
			return null;
		}
		return strtolower(rtrim($m[2], '.')) ?: null;
	}

	/** The domain a property names, read outside quotes and comments; null when it names none or names it twice. */
	private static function domainProp(string $segment, string $key): ?string {
		$segment = preg_replace(array('/"[^"]*"/', '/\([^()]*\)/'), ' ', $segment);
		if (preg_match_all('/(?:^|\s)' . $key . '\s*=\s*(?:[^\s@]*@)?([A-Za-z0-9.-]+)(?=\s|$)/i', (string)$segment, $m) !== 1) {
			return null;
		}
		return strtolower(rtrim($m[1][0], '.')) ?: null;
	}

	/**
	 * Resolve two verdict tokens for the same method into the strongest one.
	 * A 'pass' always wins (covers oversigning / multiple DKIM signatures where
	 * one passes); otherwise the first non-null token is kept.
	 */
	private static function strongest(?string $current, string $candidate): string {
		if ($current === null) {
			return $candidate;
		}
		if ($current === 'pass' || $candidate === 'pass') {
			return 'pass';
		}
		return $current;
	}

	/**
	 * The DMARC policy named in a dmarc methodspec, e.g. rspamd's
	 * `dmarc=fail reason="…" header.from=ghost.io (policy=none)`. Lowercased, or
	 * null when the segment names none.
	 */
	private static function policyOf(string $segment): ?string {
		if (preg_match('/\bpolicy\s*=\s*"?([A-Za-z]+)"?/i', $segment, $m)) {
			return strtolower($m[1]);
		}
		return null;
	}

	/**
	 * Read a property value (e.g. header.d=example.com) from a methodspec segment.
	 * Tries each candidate key in order; returns the first present, lowercased,
	 * with surrounding quotes and a trailing dot stripped.
	 */
	private static function prop(string $segment, array $keys): ?string {
		foreach ($keys as $key) {
			if (preg_match('/\b' . preg_quote($key, '/') . '\s*=\s*"?([^";\s]+)"?/i', $segment, $m)) {
				return strtolower(rtrim(trim($m[1]), '.'));
			}
		}
		return null;
	}

	/**
	 * Split an Authentication-Results value into ;-separated segments. The
	 * authserv-id is segment 0; each methodspec (with its space-separated
	 * properties) is a later segment.
	 */
	private static function splitSegments(string $value): array {
		$parts = explode(';', $value);
		$out = array();
		foreach ($parts as $p) {
			$p = trim($p);
			if ($p !== '') {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Extract all values for a header name from a raw MIME message, unfolding
	 * RFC 5322 continuation lines (a line beginning with whitespace continues the
	 * previous header). Case-insensitive on the header name. Stops at the
	 * header/body boundary (first blank line).
	 *
	 * @return string[] one entry per occurrence of the header
	 */
	public static function extractHeaders(string $raw_message, string $header_name): array {
		$normalized = str_replace("\r\n", "\n", $raw_message);
		$split_pos = strpos($normalized, "\n\n");
		$header_block = ($split_pos !== false) ? substr($normalized, 0, $split_pos) : $normalized;

		$header_name = strtolower($header_name);
		$values = array();
		$collecting = false;
		$current = '';

		foreach (explode("\n", $header_block) as $line) {
			if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
				// Continuation of the current header.
				if ($collecting) {
					$current .= ' ' . trim($line);
				}
				continue;
			}
			// A new header starts — flush any header we were collecting.
			if ($collecting) {
				$values[] = $current;
				$collecting = false;
				$current = '';
			}
			$colon = strpos($line, ':');
			if ($colon === false) {
				continue;
			}
			if (strtolower(trim(substr($line, 0, $colon))) === $header_name) {
				$collecting = true;
				$current = trim(substr($line, $colon + 1));
			}
		}
		if ($collecting) {
			$values[] = $current;
		}
		return $values;
	}
}
