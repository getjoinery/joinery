<?php
/**
 * IpAddress - IP addresses compared as addresses, IPv4 and IPv6 alike.
 *
 * Every check that records, compares, allowlists or looks for an IP address
 * handles both families (project rule, 2026-09-29): a dual-stack machine
 * reaches a dual-stack server over IPv6, so the address a request arrives from
 * is often not the IPv4 on record. And an IPv6 address has many spellings —
 * case, where a run of zeros is folded, a /128 on the end, an IPv4 address
 * written IPv4-mapped (::ffff:a.b.c.d) — so text comparison misses matches.
 *
 * One definition of "the same network" lives here too: network() is the unit
 * a limit counts (an IPv4 address, an IPv6 /64), inPrefix() is the one
 * prefix match, and matchesEntry() reads an allowlist entry, so every check
 * that asks those questions gets the same answer.
 *
 * @version 1.4
 * @changelog 1.4 - inUrl(): a host as it stands before a port, an IPv6 address in brackets.
 * 1.3 - ofThisMachine(): this machine's own addresses, inside the PHP service's fence too.
 * 1.2 - isPublic() is the one rule for "an address on the open
 *   internet", judged by bytes: the outbound guards and the DNS lookups ask
 *   it, where each had a list of its own and they disagreed.
 * 1.1 - family(), network(), inPrefix(), sharePrefix(),
 *   matchesEntry(), entryProblem().
 */

class IpAddress {

	/**
	 * The address in its canonical binary form (4 bytes for IPv4, 16 for IPv6,
	 * an IPv4-mapped IPv6 folded to its IPv4), or null for anything that is not
	 * an address. A trailing /prefix is ignored.
	 */
	public static function binary(string $ip): ?string {
		$ip = trim(explode('/', trim($ip), 2)[0]);
		$ip = trim($ip, '[]');
		if ($ip === '') {
			return null;
		}
		$bin = @inet_pton($ip);
		if ($bin === false || $bin === null) {
			return null;
		}
		if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
			$bin = substr($bin, 12);
		}
		return $bin;
	}

	/** Are these the same address, in whatever spelling? False if either is not an address. */
	public static function same(string $a, string $b): bool {
		$x = self::binary($a);
		$y = self::binary($b);
		return $x !== null && $y !== null && hash_equals($x, $y);
	}

	/**
	 * A host as it is written where a port can follow it, in a URL or a socket
	 * address: an IPv6 address in brackets, a name or an IPv4 address as it is.
	 * Without them the last group of the address reads as the port.
	 */
	public static function inUrl(string $host): string {
		$host = trim($host);
		return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
	}

	/** Is $ip among $candidates (as addresses)? */
	public static function in(string $ip, array $candidates): bool {
		foreach ($candidates as $candidate) {
			if (self::same($ip, (string)$candidate)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The IPv4 ranges that are not the open internet: this host, private,
	 * carrier-grade (the tailnet's among them), loopback, link-local (the cloud
	 * metadata address), protocol assignments, documentation, the retired 6to4
	 * relay, benchmarking, multicast and reserved.
	 */
	const NOT_PUBLIC_V4 = array(
		'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
		'192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
		'198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
	);

	/** Inside 2000::/3, the parts that are not the open internet: protocol assignments (Teredo, benchmarking, ORCHID), documentation, and 3fff::/20. */
	const NOT_PUBLIC_V6 = array('2001::/23', '2001:db8::/32', '3fff::/20');

	/** The ranges set aside for examples: they route nowhere, so a test may use one as a stand-in public address. */
	const DOCUMENTATION = array('192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24', '2001:db8::/32');

	/**
	 * For test suites only (tests/lib/harness.php sets it): the documentation
	 * ranges, and nothing else, read as public, so a fixture can stand a
	 * machine at an address that reaches no one. Yes or no, so it cannot be
	 * made to pass a private or metadata address, and honoured only on the
	 * command line: a web request always has the strict rule.
	 */
	public static bool $test_documentation_is_public = false;

	/**
	 * Is this an address on the open internet? The one rule every outbound
	 * guard asks (UrlSafetyValidator, the DNS lookups) and every list of a
	 * machine's public addresses is filtered by. Judged by the address's
	 * bytes, never its spelling:
	 *
	 *   IPv4, and ::ffff:a.b.c.d   public unless in NOT_PUBLIC_V4.
	 *   64:ff9b::/96 and 2002::/16 carry an IPv4 address (NAT64, 6to4) and
	 *                              are judged as that address.
	 *   any other IPv6             public only inside 2000::/3, the block
	 *                              the internet's addresses are given from,
	 *                              less NOT_PUBLIC_V6. So loopback,
	 *                              link-local, unique-local, multicast,
	 *                              ::a.b.c.d and every range not yet handed
	 *                              out are refused without being listed.
	 *
	 * Anything that is not an address is not public. A trailing /prefix and
	 * square brackets are ignored. tests/fixtures/outbound_address_cases.json
	 * lists the cases; the relay's Go guard reads the same list.
	 */
	public static function isPublic(string $ip): bool {
		$bin = self::binary($ip);
		if ($bin === null) {
			return false;
		}
		if (strlen($bin) === 16) {
			if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
				$bin = substr($bin, 12);
			} elseif (substr($bin, 0, 2) === "\x20\x02") {
				$bin = substr($bin, 2, 4);
			}
		}
		$text = inet_ntop($bin);
		if (self::$test_documentation_is_public && PHP_SAPI === 'cli') {
			foreach (self::DOCUMENTATION as $prefix) {
				if (self::inPrefix($text, $prefix)) {
					return true;
				}
			}
		}
		if (strlen($bin) === 4) {
			foreach (self::NOT_PUBLIC_V4 as $prefix) {
				if (self::inPrefix($text, $prefix)) {
					return false;
				}
			}
			return true;
		}
		if (!self::inPrefix($text, '2000::/3')) {
			return false;
		}
		foreach (self::NOT_PUBLIC_V6 as $prefix) {
			if (self::inPrefix($text, $prefix)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every IPv6-shaped token in a line of text (a header, a log line), so a
	 * caller can compare each as an address. Tokens that are not valid
	 * addresses are left out.
	 *
	 * @return string[]
	 */
	public static function ipv6Tokens(string $text): array {
		$out = array();
		if (preg_match_all('/(?<![0-9A-Fa-f:.])(?:[0-9A-Fa-f]{0,4}:){2,7}(?:[0-9A-Fa-f]{0,4}|\d{1,3}(?:\.\d{1,3}){3})(?![0-9A-Fa-f:])/', $text, $m)) {
			foreach ($m[0] as $token) {
				if (self::binary($token) !== null) {
					$out[] = $token;
				}
			}
		}
		return $out;
	}

	/** 4 for an IPv4 address (an IPv4-mapped IPv6 included), 6 for IPv6, 0 for anything else. */
	public static function family(string $ip): int {
		$bin = self::binary($ip);
		return $bin === null ? 0 : (strlen($bin) === 4 ? 4 : 6);
	}

	/**
	 * The unit a limit counts: what one subscriber holds. An IPv4 address is
	 * its own unit; an IPv6 address's unit is its /64, because one subscriber
	 * holds a whole /64 and can move through it at will. Canonical text
	 * ("203.0.113.7", "2001:db8:1:2::/64"); "unknown" for anything that is
	 * not an address.
	 */
	public static function network(string $ip): string {
		$bin = self::binary($ip);
		if ($bin === null) {
			return 'unknown';
		}
		if (strlen($bin) === 4) {
			return inet_ntop($bin);
		}
		return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
	}

	/**
	 * Is $ip inside $cidr ("198.51.100.0/24", "2001:db8::/52")? Bit-exact for
	 * any prefix length, either family, any spelling. A prefix written
	 * IPv4-mapped (::ffff:198.51.100.0/120) is read as the IPv4 prefix it is.
	 * A bare address is an exact match. An address of the other family, or a
	 * malformed prefix, is not a match.
	 */
	public static function inPrefix(string $ip, string $cidr): bool {
		$bin = self::binary($ip);
		$prefix = self::parsePrefix($cidr);
		if ($bin === null || $prefix === null || strlen($bin) !== strlen($prefix[0])) {
			return false;
		}
		return self::leadingBitsEqual($bin, $prefix[0], $prefix[1]);
	}

	/**
	 * Do $a and $b share their first bits: $v4_bits for two IPv4 addresses,
	 * $v6_bits for two IPv6? Null when they are of different families or
	 * either is not an address: nothing relates a machine's IPv4 address to
	 * its IPv6 one, so the question has no answer.
	 */
	public static function sharePrefix(string $a, string $b, int $v4_bits, int $v6_bits): ?bool {
		$x = self::binary($a);
		$y = self::binary($b);
		if ($x === null || $y === null || strlen($x) !== strlen($y)) {
			return null;
		}
		return self::leadingBitsEqual($x, $y, strlen($x) === 4 ? $v4_bits : $v6_bits);
	}

	/**
	 * Does $ip match one allowlist entry? An entry is an address in any
	 * spelling, a prefix of either family ("2001:db8:abcd::/48"), or the
	 * IPv4 wildcard form ("104.23.*", "104.23.253.*", "104.2*"). An entry of
	 * the other family is not a match, with one exception: an entry of stars
	 * alone ("*", "*.*.*.*") admits every address of either family, as it
	 * always has.
	 */
	public static function matchesEntry(string $ip, string $entry): bool {
		$entry = trim($entry);
		if ($entry === '' || self::binary($ip) === null) {
			return false;
		}
		if (strpos($entry, '*') !== false) {
			if (!self::isWildcard($entry)) {
				return false;
			}
			if (trim($entry, '*.') === '') {
				return true;
			}
			if (self::family($ip) !== 4) {
				return false;
			}
			$dotted = inet_ntop(self::binary($ip));
			$pattern = '/^' . str_replace(array('.', '*'), array('\.', '[0-9.]*'), $entry) . '$/';
			return preg_match($pattern, $dotted) === 1;
		}
		if (strpos($entry, '/') !== false) {
			return self::inPrefix($ip, $entry);
		}
		return self::same($ip, $entry);
	}

	/**
	 * Why an allowlist entry is not one matchesEntry() can use, in words for
	 * the person who typed it, or null when it is fine. Stricter than
	 * matching: brackets, a zone id and a prefix length out of range are
	 * refused here, so a typo is caught at save instead of being a silent
	 * lockout at the next sign-in.
	 */
	public static function entryProblem(string $entry): ?string {
		$entry = trim($entry);
		if ($entry === '') {
			return 'an empty entry';
		}
		if (strpbrk($entry, '[]') !== false) {
			return "\"$entry\": write the address without brackets";
		}
		if (strpos($entry, '%') !== false) {
			return "\"$entry\": a zone id (the part after %) cannot be matched; leave it off";
		}
		if (strpos($entry, '*') !== false) {
			return self::isWildcard($entry) ? null
				: "\"$entry\": a wildcard is written like 104.23.* (IPv4 only)";
		}
		if (strpos($entry, '/') !== false) {
			list($address, $length) = explode('/', $entry, 2);
			$bin = @inet_pton($address);
			if ($bin === false) {
				return "\"$entry\": \"$address\" is not an IP address";
			}
			if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
				return "\"$entry\": write an IPv4 prefix in IPv4 form, like 192.0.2.0/24";
			}
			$max = strlen($bin) === 4 ? 32 : 128;
			if (!preg_match('/^\d{1,3}$/', $length) || (int)$length > $max) {
				return "\"$entry\": the prefix length must be a number from 0 to $max";
			}
			return null;
		}
		return @inet_pton($entry) === false ? "\"$entry\" is not an IP address" : null;
	}

	/** [binary network, prefix length] for "address/length" or a bare address; null when malformed. */
	private static function parsePrefix(string $cidr): ?array {
		$cidr = trim($cidr);
		$parts = explode('/', $cidr, 2);
		$raw = @inet_pton(trim($parts[0], " []"));
		if ($raw === false) {
			return null;
		}
		$max = strlen($raw) * 8;
		if (count($parts) === 1) {
			$bits = $max;
		} elseif (preg_match('/^\d{1,3}$/', $parts[1]) && (int)$parts[1] <= $max) {
			$bits = (int)$parts[1];
		} else {
			return null;
		}
		// An IPv4-mapped prefix (::ffff:0:0/96 and longer) is the IPv4 prefix it covers.
		if (strlen($raw) === 16 && $bits >= 96 && substr($raw, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
			return array(substr($raw, 12), $bits - 96);
		}
		return array($raw, $bits);
	}

	/** Are the first $bits bits of two binary addresses of the same length equal? */
	private static function leadingBitsEqual(string $a, string $b, int $bits): bool {
		$bits = max(0, min($bits, strlen($a) * 8));
		$bytes = intdiv($bits, 8);
		if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
			return false;
		}
		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$mask = (0xFF << (8 - $rest)) & 0xFF;
		return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
	}

	/**
	 * An IPv4 wildcard entry: up to four dot-separated parts, each a number up
	 * to 255, "*", or digits followed by "*" ("2*" stands for 2, 20-29 and
	 * 200-255, as the wildcard form always has).
	 */
	private static function isWildcard(string $entry): bool {
		$parts = explode('.', $entry);
		if (count($parts) > 4) {
			return false;
		}
		foreach ($parts as $part) {
			if (preg_match('/^\d{0,2}\*$/', $part)) {
				continue;
			}
			if (!(preg_match('/^\d{1,3}$/', $part) && (int)$part <= 255)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every address on this machine's own interfaces, loopback included. No
	 * packet is sent.
	 *
	 * The kernel's own tables are read first: net_get_interfaces() asks over a
	 * netlink socket, which the PHP service's fence refuses, and then answers
	 * with nothing. It is asked where the tables cannot be read or name no
	 * IPv4 address (a container whose kernel keeps none).
	 *
	 * @return string[]
	 */
	public static function ofThisMachine(): array {
		$out = self::inKernelTables((string)@file_get_contents('/proc/net/fib_trie'), (string)@file_get_contents('/proc/net/if_inet6'));
		foreach ($out as $ip) {
			if (self::family($ip) === 4) {
				return $out;
			}
		}
		$interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : false;
		foreach (($interfaces ?: array()) as $iface) {
			foreach ((array)($iface['unicast'] ?? array()) as $unicast) {
				$ip = (string)($unicast['address'] ?? '');
				if (self::binary($ip) !== null) {
					$out[] = $ip;
				}
			}
		}
		return array_values(array_unique($out));
	}

	/**
	 * The addresses the kernel's two tables call this machine's own: the /32
	 * entries of type LOCAL in /proc/net/fib_trie, and every line of
	 * /proc/net/if_inet6 (32 hex digits, then the interface's figures).
	 *
	 * @return string[]
	 */
	public static function inKernelTables(string $fib_trie, string $if_inet6): array {
		$out = array();
		preg_match_all('~\|-- (\S+)\n(?:[ \t]+/\d+ [^\n]*\n)*?[ \t]+/32 host LOCAL~', $fib_trie, $v4);
		foreach ($v4[1] as $ip) {
			if (self::family($ip) === 4) {
				$out[] = $ip;
			}
		}
		preg_match_all('/^([0-9a-f]{32}) /m', $if_inet6, $v6);
		foreach ($v6[1] as $hex) {
			$out[] = (string)inet_ntop((string)hex2bin($hex));
		}
		return array_values(array_unique($out));
	}

	/**
	 * This machine's own public IPv6 address, as the kernel would pick it to
	 * reach the internet, or '' when it has none. No packet is sent: a UDP
	 * "connect" only chooses the route and the source address.
	 */
	public static function detectPublicIpv6(): string {
		$sock = @stream_socket_client('udp://[2001:4860:4860::8888]:53', $errno, $errstr, 1);
		if (!$sock) {
			return '';
		}
		$name = (string)@stream_socket_get_name($sock, false);
		@fclose($sock);
		// "[addr]:port" or "addr:port"
		if (preg_match('/^\[([^\]]+)\]:\d+$/', $name, $m)) {
			$ip = $m[1];
		} else {
			$ip = (strrpos($name, ':') !== false) ? substr($name, 0, strrpos($name, ':')) : '';
		}
		return (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && self::isPublic($ip)) ? $ip : '';
	}
}
?>
