<?php
/**
 * AuthoritativeDns - ask a zone's own nameservers, with no cache in between.
 *
 * The system resolver is a cache. Right after the platform publishes a record
 * it can keep answering the old value for the record's TTL, or "no such
 * record" for the zone's negative lifetime (1800 s at Cloudflare) when the name
 * was looked up before it existed — and every page that checks DNS looks a
 * record up before it is published. A check read through that cache says a
 * finished domain is broken, and nothing the operator does will change it.
 *
 * The zone's own nameservers are what every receiving server's resolver will
 * be told, and they change the moment a publish returns. DnsResolver asks
 * here first for names under a zone registered with
 * DnsResolver::preferAuthoritative(); anything this class cannot answer
 * cleanly comes back null, and the caller falls back to the system resolver.
 *
 * Answers cleanly means: an authoritative (AA) reply, not truncated, NOERROR or
 * NXDOMAIN, and no CNAME standing in for the asked type (a CNAME's target may
 * sit in another zone, which only a recursive resolver follows). A referral to
 * a delegated subzone carries no AA bit, so it falls back too.
 *
 * The wire format is built and read here; PublicResolvers does the same for
 * DNS-over-HTTPS but reads only A, AAAA and TXT.
 *
 * Every fallback lookup() takes is logged once per zone and reason per request,
 * as "AuthoritativeDns: fallback to system resolver for ZONE: REASON", REASON
 * one of FALLBACK_REASONS. The line names the zone and never a record's value,
 * so the agent's site_log_count can count them (marker authoritative_dns_fallback).
 *
 * @version 1.8 - an IPv6 address is put in brackets by IpAddress::inUrl(), the one rule for it
 * @version 1.7 - nameserverIps() keeps only addresses IpAddress::isPublic() passes (loopback, private and
 *   link-local ranges): a zone's owner chooses its nameservers' addresses, and every lookup asked them as given
 * @version 1.6 - nameserverHosts() takes a cap on hosts and a time budget, for a zone a stranger named
 * @version 1.5 - probeAddresses() asks addresses the caller chose, within a time budget; nameserverHosts() lists a
 *               zone's nameservers by host
 * @version 1.4 - a query UDP cannot carry is asked over TCP: refused at once (the outbound limits drop the web
 *               server's UDP) or truncated
 * @version 1.3 - probe(): every nameserver's answer with why it was not clean and how long it took; lookupAll() wraps it
 * @version 1.2 - every lookup() fallback logs its reason once per zone and reason per request
 * @version 1.1 - lookupAll(): every nameserver's own answer, for a caller that must know all of them serve a record
 * @version 1.0
 */

class AuthoritativeDns {

	/** Seconds to wait for one nameserver. Two are tried before falling back. */
	const TIMEOUT_SECONDS = 2;

	/** The EDNS0 payload size advertised, so a 2048-bit DKIM record is not truncated over UDP. */
	const EDNS_PAYLOAD = 1232;

	const TYPE_NUMBERS = array(
		DNS_A     => 1,
		DNS_NS    => 2,
		DNS_CNAME => 5,
		DNS_MX    => 15,
		DNS_TXT   => 16,
		DNS_AAAA  => 28,
		DNS_SRV   => 33,
	);

	/**
	 * Sends one query: fn(string $ip, string $packet): ?string, the raw reply or
	 * null. Null sends it over UDP, then TCP when needsTcp() says so. A variable
	 * only so a test can stand in for the nameservers; nothing in production sets it.
	 *
	 * @var callable|null
	 */
	public static $sender = null;

	/**
	 * Looks a name up through the system resolver for nameserverHosts():
	 * fn(string $name, int $type): array, as dns_get_record() answers. A
	 * variable only so a test can stand in for the resolver.
	 *
	 * @var callable|null
	 */
	public static $resolver = null;

	/** zone => nameserver IPs ([] when none could be found: that zone falls back). */
	private static $zone_ips = array();

	/** zone => host => nameserver IPs, as nameserverHosts() found them. */
	private static $zone_hosts = array();

	/** Zones whose nameservers stopped answering in this request: not asked again. */
	private static $dead_zones = array();

	/** The prefix every fallback line starts with: what site_log_count's marker matches. */
	const FALLBACK_LOG_PREFIX = 'AuthoritativeDns: fallback to system resolver for ';

	/** The closed set of reasons a fallback line names. */
	const FALLBACK_REASONS = array(
		'no nameserver addresses found',
		'no nameserver answered',
		'reply not a response',
		'reply truncated',
		'reply not authoritative',
		'reply error code',
		'reply malformed',
		'CNAME answer',
	);

	/** FALLBACK_REASONS that records() can name, as the word probe() reports for each. */
	const PROBE_REASONS = array(
		'reply not a response'    => 'not_response',
		'reply truncated'         => 'truncated',
		'reply not authoritative' => 'not_authoritative',
		'reply error code'        => 'error_code',
		'reply malformed'         => 'malformed',
		'CNAME answer'            => 'cname',
	);

	/** Why records() last returned null: one of FALLBACK_REASONS, or null. */
	private static $last_reason = null;

	/** zone|reason => true: the fallback lines already written in this request. */
	private static $logged = array();

	/**
	 * Records for $name of $type (a DNS_* constant), shaped as dns_get_record
	 * returns them, asked of $zone's own nameservers. Null when this cannot
	 * answer cleanly; the caller then asks the system resolver.
	 */
	public static function lookup(string $name, int $type, string $zone): ?array {
		$qtype = self::TYPE_NUMBERS[$type] ?? 0;
		$name = rtrim(strtolower(trim($name)), '.');
		$zone = rtrim(strtolower(trim($zone)), '.');
		if ($qtype === 0 || $name === '' || $zone === '' || isset(self::$dead_zones[$zone])) {
			return null;
		}
		$packet = self::query($name, $qtype);
		if ($packet === null) {
			return null;
		}
		$ips = self::nameserverIps($zone);
		if (empty($ips)) {
			self::logFallback($zone, 'no nameserver addresses found');
			return null;
		}
		foreach (array_slice($ips, 0, 2) as $ip) {
			$reply = self::$sender ? (self::$sender)($ip, $packet) : self::send($ip, $packet);
			if ($reply === null) {
				continue;
			}
			// A reply that answered but not cleanly (no AA, truncated, a CNAME)
			// would read the same from the other nameserver: fall back now.
			$records = self::records($reply, $name, $qtype);
			if ($records === null) {
				self::logFallback($zone, self::$last_reason ?? 'reply malformed');
			}
			return $records;
		}
		self::$dead_zones[$zone] = true;
		self::logFallback($zone, 'no nameserver answered');
		return null;
	}

	/** One line per zone and reason per request; the zone only, never a record value. */
	private static function logFallback(string $zone, string $reason): void {
		$key = $zone . '|' . $reason;
		if (isset(self::$logged[$key])) {
			return;
		}
		self::$logged[$key] = true;
		error_log(self::FALLBACK_LOG_PREFIX . $zone . ': ' . $reason);
	}

	/**
	 * Every nameserver's answer for $name, as ip => records (dns_get_record's
	 * shape), or ip => null for one that did not answer cleanly. [] when the
	 * zone's nameservers cannot be found.
	 *
	 * For a caller that must know a record is served everywhere, not only by
	 * the first server to reply: nameservers that update one after another
	 * disagree for a while, and a receiver asking the slow one caches the
	 * miss. A missed reply here marks nothing dead, so a caller can poll; $skip
	 * names addresses the caller already knows are silent.
	 */
	public static function lookupAll(string $name, int $type, string $zone, array $skip = array()): array {
		$out = array();
		foreach (self::probe($name, $type, $zone, $skip) as $ip => $row) {
			$out[$ip] = $row['records'];
		}
		return $out;
	}

	/**
	 * Every nameserver's answer for $name with why it was not clean and how long
	 * it took: ip => {records: ?array, reason: ?string, ms: int}. records as
	 * lookupAll() gives them; reason null on a clean answer, else no_reply
	 * (nothing usable came back: timeout, socket error, refusal, short or
	 * mismatched reply) or one of PROBE_REASONS' words; ms the wall time of
	 * that one send. Every address not in $skip is asked, in nameserverIps()
	 * order. [] when the zone's nameservers cannot be found.
	 */
	public static function probe(string $name, int $type, string $zone, array $skip = array()): array {
		$zone = rtrim(strtolower(trim($zone)), '.');
		if ($zone === '') {
			return array();
		}
		return self::probeAddresses($name, $type, array_values(array_diff(self::nameserverIps($zone), $skip)));
	}

	/**
	 * probe() for addresses the caller chose: each of $ips is asked for $name
	 * in turn, and the answer has probe()'s shape. For a caller that decides
	 * for itself which of a zone's nameserver addresses may be asked
	 * (nameserverHosts() lists them by host). With $budget_ms, an address
	 * whose turn comes after that much time has passed is not asked and reads
	 * no_reply with ms 0. [] for a name or type that cannot be asked.
	 */
	public static function probeAddresses(string $name, int $type, array $ips, int $budget_ms = 0): array {
		$qtype = self::TYPE_NUMBERS[$type] ?? 0;
		$name = rtrim(strtolower(trim($name)), '.');
		if ($qtype === 0 || $name === '') {
			return array();
		}
		$packet = self::query($name, $qtype);
		if ($packet === null) {
			return array();
		}
		$out = array();
		$began = hrtime(true);
		foreach ($ips as $ip) {
			$ip = (string)$ip;
			if ($budget_ms > 0 && (hrtime(true) - $began) / 1e6 >= $budget_ms) {
				$out[$ip] = array('records' => null, 'reason' => 'no_reply', 'ms' => 0);
				continue;
			}
			$started = hrtime(true);
			$reply = self::$sender ? (self::$sender)($ip, $packet) : self::send($ip, $packet);
			$ms = (int)round((hrtime(true) - $started) / 1e6);
			if ($reply === null) {
				$out[$ip] = array('records' => null, 'reason' => 'no_reply', 'ms' => $ms);
				continue;
			}
			$records = self::records($reply, $name, $qtype);
			$reason = null;
			if ($records === null) {
				$reason = self::PROBE_REASONS[self::$last_reason ?? 'reply malformed'] ?? 'malformed';
			}
			$out[$ip] = array('records' => $records, 'reason' => $reason, 'ms' => $ms);
		}
		return $out;
	}

	/**
	 * A zone's nameservers by host, each with its addresses (IPv4 first):
	 * host => [ip, ...], found once per request through the system resolver.
	 * A host with no address is listed with []. [] when the zone has no
	 * nameservers to find. For a caller that must hear from every nameserver
	 * host, not only from some address.
	 *
	 * Anyone can name a zone with any number of nameservers that answer
	 * slowly, so a caller acting for a stranger bounds the work: with
	 * $max_hosts, that many hosts are picked at random before any address is
	 * looked up; with $budget_ms, no lookup begins once that long has passed
	 * (a host not reached is listed with [], and the walk up to a parent zone
	 * stops). One lookup already begun runs to the resolver's own timeout.
	 */
	public static function nameserverHosts(string $zone, int $max_hosts = 0, int $budget_ms = 0): array {
		$zone = rtrim(strtolower(trim($zone)), '.');
		if ($zone === '') {
			return array();
		}
		if (array_key_exists($zone, self::$zone_hosts)) {
			return self::$zone_hosts[$zone];
		}
		$began = hrtime(true);
		$spent = function () use ($began, $budget_ms): bool {
			return $budget_ms > 0 && (hrtime(true) - $began) / 1e6 >= $budget_ms;
		};
		$resolve = function (string $name, int $type): array {
			$found = self::$resolver ? (self::$resolver)($name, $type) : @dns_get_record($name, $type);
			return is_array($found) ? $found : array();
		};
		// A hosted domain may be a name inside a larger zone (dev.example.com in
		// example.com): walk up to the first name that has nameservers.
		$ns = array();
		$labels = explode('.', $zone);
		while (count($labels) >= 2 && empty($ns) && !$spent()) {
			$ns = $resolve(implode('.', $labels), DNS_NS);
			array_shift($labels);
		}
		$names = array();
		foreach ($ns as $r) {
			$host = rtrim(strtolower((string)($r['target'] ?? '')), '.');
			if ($host !== '') { $names[$host] = true; }
		}
		$names = array_keys($names);
		if ($max_hosts > 0 && count($names) > $max_hosts) {
			shuffle($names);
			$names = array_slice($names, 0, $max_hosts);
		}
		$hosts = array();
		foreach ($names as $host) {
			$v4 = array();
			$v6 = array();
			if (!$spent()) {
				foreach ($resolve($host, DNS_A) as $a) {
					if (!empty($a['ip'])) { $v4[] = $a['ip']; }
				}
			}
			if (!$spent()) {
				foreach ($resolve($host, DNS_AAAA) as $a) {
					if (!empty($a['ipv6'])) { $v6[] = $a['ipv6']; }
				}
			}
			$hosts[$host] = array_values(array_unique(array_merge($v4, $v6)));
		}
		self::$zone_hosts[$zone] = $hosts;
		return $hosts;
	}

	/** Pre-set a zone's nameservers by host (host => [ip, ...]), skipping the NS lookup. Tests only. */
	public static function setNameserverHosts(string $zone, array $hosts): void {
		self::$zone_hosts[rtrim(strtolower($zone), '.')] = $hosts;
	}

	/** Forget what this request learnt about nameservers. Tests only. */
	public static function reset(): void {
		self::$zone_ips = array();
		self::$zone_hosts = array();
		self::$dead_zones = array();
		self::$logged = array();
		self::$last_reason = null;
		self::$sender = null;
		self::$resolver = null;
	}

	/** Pre-set a zone's nameserver addresses, skipping the NS lookup. Tests only. */
	public static function setNameservers(string $zone, array $ips): void {
		self::$zone_ips[rtrim(strtolower($zone), '.')] = $ips;
	}

	/**
	 * A query in wire format: random id, no recursion asked (the server is
	 * authoritative), one question, and an EDNS0 OPT record. Null for a name
	 * that cannot be one.
	 */
	public static function query(string $name, int $qtype, ?int $id = null): ?string {
		$name = rtrim(strtolower(trim($name)), '.');
		if ($name === '' || strlen($name) > 253) {
			return null;
		}
		$id = $id ?? random_int(0, 0xffff);
		$q = pack('nnnnnn', $id, 0x0000, 1, 0, 0, 1);
		foreach (explode('.', $name) as $label) {
			if ($label === '' || strlen($label) > 63) {
				return null;
			}
			$q .= chr(strlen($label)) . $label;
		}
		$q .= "\0" . pack('nn', $qtype, 1);
		// OPT pseudo-record: root name, type 41, class = payload size, no flags, no data.
		$q .= "\0" . pack('nnNn', 41, self::EDNS_PAYLOAD, 0, 0);
		return $q;
	}

	/**
	 * A reply read into dns_get_record's shape for $name and $qtype, or null when
	 * it is not a clean authoritative answer.
	 */
	public static function records(string $msg, string $name, int $qtype): ?array {
		self::$last_reason = 'reply malformed';
		if (strlen($msg) < 12) {
			return null;
		}
		$h = unpack('nid/nflags/nqd/nan/nns/nar', substr($msg, 0, 12));
		$flags = $h['flags'];
		if (!($flags & 0x8000)) {
			self::$last_reason = 'reply not a response';
			return null;
		}
		if ($flags & 0x0200) {
			self::$last_reason = 'reply truncated';
			return null;
		}
		if (!($flags & 0x0400)) {
			self::$last_reason = 'reply not authoritative';
			return null;
		}
		$rcode = $flags & 0x0f;
		if ($rcode === 3) {
			self::$last_reason = null;
			return array();   // NXDOMAIN, from the zone itself
		}
		if ($rcode !== 0) {
			self::$last_reason = 'reply error code';
			return null;
		}
		$pos = 12;
		for ($i = 0; $i < $h['qd']; $i++) {
			$read = self::readName($msg, $pos);
			if ($read === null || $read[1] + 4 > strlen($msg)) {
				return null;
			}
			$pos = $read[1] + 4;
		}
		$out = array();
		$name = rtrim(strtolower($name), '.');
		for ($i = 0; $i < $h['an']; $i++) {
			$read = self::readName($msg, $pos);
			if ($read === null || $read[1] + 10 > strlen($msg)) {
				return null;
			}
			list($owner, $pos) = $read;
			$rr = unpack('ntype/nclass/Nttl/nlen', substr($msg, $pos, 10));
			$pos += 10;
			if ($pos + $rr['len'] > strlen($msg)) {
				return null;
			}
			$start = $pos;
			$pos += $rr['len'];
			if ($rr['type'] === 5 && $qtype !== 5) {
				self::$last_reason = 'CNAME answer';
				return null;   // a CNAME stands in: only a recursive resolver follows it
			}
			if ($rr['type'] !== $qtype || strtolower($owner) !== $name) {
				continue;
			}
			$record = self::shape($msg, $start, $rr['len'], $rr['type'], $owner, $rr['ttl'] & 0x7fffffff);
			if ($record === null) {
				return null;
			}
			$out[] = $record;
		}
		self::$last_reason = null;
		return $out;
	}

	/** One answer's rdata in dns_get_record's keys, or null when it does not read. */
	private static function shape(string $msg, int $start, int $len, int $type, string $owner, int $ttl): ?array {
		$rdata = substr($msg, $start, $len);
		$base = array('host' => $owner, 'class' => 'IN', 'ttl' => $ttl);
		switch ($type) {
			case 1:
				return $len === 4 ? $base + array('type' => 'A', 'ip' => inet_ntop($rdata)) : null;
			case 28:
				return $len === 16 ? $base + array('type' => 'AAAA', 'ipv6' => inet_ntop($rdata)) : null;
			case 16:
				$entries = array();
				$p = 0;
				while ($p < $len) {
					$l = ord($rdata[$p]);
					if ($p + 1 + $l > $len) {
						return null;
					}
					$entries[] = substr($rdata, $p + 1, $l);
					$p += 1 + $l;
				}
				return $base + array('type' => 'TXT', 'txt' => implode('', $entries), 'entries' => $entries);
			case 15:
				if ($len < 3) { return null; }
				$target = self::readName($msg, $start + 2);
				return $target === null ? null
					: $base + array('type' => 'MX', 'pri' => unpack('n', substr($rdata, 0, 2))[1], 'target' => $target[0]);
			case 33:
				if ($len < 7) { return null; }
				$v = unpack('npri/nweight/nport', substr($rdata, 0, 6));
				$target = self::readName($msg, $start + 6);
				return $target === null ? null
					: $base + array('type' => 'SRV', 'pri' => $v['pri'], 'weight' => $v['weight'],
						'port' => $v['port'], 'target' => $target[0]);
			case 2:
			case 5:
				$target = self::readName($msg, $start);
				return $target === null ? null
					: $base + array('type' => $type === 2 ? 'NS' : 'CNAME', 'target' => $target[0]);
		}
		return null;
	}

	/**
	 * The name at $pos, following compression pointers, as [name, offset past it
	 * in the original position], or null when it does not read.
	 */
	private static function readName(string $msg, int $pos): ?array {
		$labels = array();
		$n = strlen($msg);
		$end = null;
		$jumps = 0;
		while (true) {
			if ($pos >= $n) {
				return null;
			}
			$len = ord($msg[$pos]);
			if ($len === 0) {
				$pos++;
				break;
			}
			if (($len & 0xc0) === 0xc0) {
				if ($pos + 1 >= $n || ++$jumps > 20) {
					return null;
				}
				if ($end === null) {
					$end = $pos + 2;
				}
				$pos = (($len & 0x3f) << 8) | ord($msg[$pos + 1]);
				continue;
			}
			if ($len & 0xc0) {
				return null;
			}
			if ($pos + 1 + $len > $n) {
				return null;
			}
			$labels[] = substr($msg, $pos + 1, $len);
			$pos += 1 + $len;
		}
		return array(strtolower(implode('.', $labels)), $end ?? $pos);
	}

	/** The zone's nameserver addresses, IPv4 first, found once per request through the system resolver. */
	private static function nameserverIps(string $zone): array {
		if (array_key_exists($zone, self::$zone_ips)) {
			return self::$zone_ips[$zone];
		}
		$ips = array();
		$v6 = array();
		// A hosted domain may be a name inside a larger zone (dev.example.com in
		// example.com): walk up to the first name that has nameservers.
		$ns = array();
		$labels = explode('.', $zone);
		while (count($labels) >= 2 && empty($ns)) {
			$found = @dns_get_record(implode('.', $labels), DNS_NS);
			$ns = is_array($found) ? $found : array();
			array_shift($labels);
		}
		foreach ($ns as $r) {
			$host = (string)($r['target'] ?? '');
			if ($host === '') { continue; }
			foreach ((array)@dns_get_record($host, DNS_A) as $a) {
				if (!empty($a['ip'])) { $ips[] = $a['ip']; }
			}
			foreach ((array)@dns_get_record($host, DNS_AAAA) as $a) {
				if (!empty($a['ipv6'])) { $v6[] = $a['ipv6']; }
			}
		}
		// The zone's owner chooses these addresses, and the zone may be a
		// member's or a buyer's: one that points into this machine or its
		// network is never asked. With none left the caller falls back to
		// the system resolver.
		self::$zone_ips[$zone] = array_values(array_filter(array_unique(array_merge($ips, $v6)), function ($ip) {
			return IpAddress::isPublic((string)$ip);
		}));
		return self::$zone_ips[$zone];
	}

	/**
	 * One query to one nameserver; the raw reply or null. UDP first. TCP is
	 * asked when UDP failed at once (a firewall on this machine that refuses
	 * the web server's UDP, as the outbound limits do: the send fails with no
	 * wait) or the reply was truncated. A UDP send that waited out its timeout
	 * is not retried, so a silent server still costs one timeout only.
	 */
	private static function send(string $ip, string $packet): ?string {
		$started = hrtime(true);
		$reply = self::sendUdp($ip, $packet);
		$ms = (int)round((hrtime(true) - $started) / 1e6);
		if (!self::needsTcp($reply, $ms)) {
			return $reply;
		}
		return self::sendTcp($ip, $packet) ?? $reply;
	}

	/**
	 * Whether a UDP result is worth asking again over TCP: no reply that came
	 * back in under half the timeout (refused, not silent), or a reply with the
	 * truncated bit set.
	 */
	public static function needsTcp(?string $reply, int $ms): bool {
		if ($reply === null) {
			return $ms < self::TIMEOUT_SECONDS * 500;
		}
		return strlen($reply) >= 4 && (ord($reply[2]) & 0x02) !== 0;
	}

	/** One UDP round trip; null on any failure or a reply whose id does not match. */
	private static function sendUdp(string $ip, string $packet): ?string {
		$host = IpAddress::inUrl($ip);
		$errno = 0;
		$errstr = '';
		$sock = @stream_socket_client('udp://' . $host . ':53', $errno, $errstr, self::TIMEOUT_SECONDS);
		if ($sock === false) {
			return null;
		}
		stream_set_timeout($sock, self::TIMEOUT_SECONDS);
		$reply = null;
		if (@fwrite($sock, $packet) === strlen($packet)) {
			$data = @fread($sock, 65535);
			if (is_string($data) && strlen($data) >= 12 && substr($data, 0, 2) === substr($packet, 0, 2)) {
				$reply = $data;
			}
		}
		fclose($sock);
		return $reply;
	}

	/**
	 * One TCP round trip (RFC 1035 4.2.2: each message carries a two-byte
	 * length first); null on any failure or a reply whose id does not match.
	 */
	private static function sendTcp(string $ip, string $packet): ?string {
		$host = IpAddress::inUrl($ip);
		$errno = 0;
		$errstr = '';
		$sock = @stream_socket_client('tcp://' . $host . ':53', $errno, $errstr, self::TIMEOUT_SECONDS);
		if ($sock === false) {
			return null;
		}
		stream_set_timeout($sock, self::TIMEOUT_SECONDS);
		$reply = null;
		$framed = pack('n', strlen($packet)) . $packet;
		if (@fwrite($sock, $framed) === strlen($framed)) {
			$head = self::readExactly($sock, 2);
			if ($head !== null) {
				$length = unpack('n', $head)[1];
				$data = $length >= 12 ? self::readExactly($sock, $length) : null;
				if ($data !== null && substr($data, 0, 2) === substr($packet, 0, 2)) {
					$reply = $data;
				}
			}
		}
		fclose($sock);
		return $reply;
	}

	/** Exactly $n bytes from $sock, or null on a timeout or a closed stream. */
	private static function readExactly($sock, int $n): ?string {
		$buf = '';
		while (strlen($buf) < $n) {
			$chunk = @fread($sock, $n - strlen($buf));
			if (!is_string($chunk) || $chunk === '') {
				return null;
			}
			$buf .= $chunk;
		}
		return $buf;
	}
}
