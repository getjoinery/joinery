<?php
/**
 * DirectCapability - "does this domain speak Joinery Direct, on what host, port
 * and key?"
 *
 * Two records under the domain answer it, both published through the ordinary
 * DNS plan/driver flow:
 *
 *   SRV  _joinery._tcp.<domain>   → host + port of the receiving endpoint
 *   TXT  _joinery-key.<domain>    → `v=joinery1; k=<key id>; p=<base64 Ed25519>`
 *
 * Absence of the SRV record means the domain does not speak Direct, and the
 * sender falls back silently. SRV earns its place despite the endpoint path
 * being fixed: a customer's mail domain usually does not point its web traffic
 * at the Joinery box, so `https://<maildomain>/.well-known/joinery-direct`
 * would land on their marketing site. SRV names the machine that actually
 * receives, independent of where the domain's website lives.
 *
 * Lookups are BOUNDED, and that is not an optimization. On the receive side the
 * domain being resolved is the attacker-chosen sender domain on an unverified
 * preflight, so an unbounded "fresh lookup per request" would make the receiver
 * an outbound-DNS engine driven by attacker input, before authentication and
 * therefore before any per-instance limit could apply. Three bounds close it:
 * cache the record, negative-cache the failures, and rate-limit resolution by
 * connecting peer. This is DNS through the system resolver, not an HTTP fetch,
 * so it is not the SSRF surface SafeHttpClient addresses — the concern here is
 * the VOLUME of attacker-driven lookups.
 *
 * @version 1.7
 * @changelog 1.7 - isWithoutKey(): a key DNS answers without, told apart from DNS that did not answer; a missing key
 *   is asked for once in a process, however many deliveries name it
 * @changelog 1.6 - srvTargetAnswers(): whether the target a zone serves is the one planned, for the readers that compare the two
 * @changelog 1.5 - the cache write is a declared content-free write: a request that opened sealed
 *   mail still caches what DNS said instead of being refused by the hot-turn rule
 * @changelog 1.4 - the cache row is the server's own write (server_initiated_write): a page view that
 *   looks a domain up may record what DNS just said
 * @changelog 1.3 - the peer lookup cap is 240 a minute, not 60: a multi-tenant host's sites share
 *   one address, and 100 of them each sending for the first time, or after a key rotation, is
 *   200 lookups (specs/multi_tenant_docker_hosts.md S23)
 * @changelog 1.2 - decode Cloudflare's _dc-srv SRV-target rewrite back to the domain, so a proxied colocated site stays deliverable
 * @changelog 1.1 - lookup() takes $fresh: a member-triggered re-check resolves past the cache (callers rate-limit)
 */

require_once(PathHelper::getIncludePath('includes/DnsResolver.php'));
require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
require_once(PathHelper::getIncludePath('data/direct_capability_cache_class.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectProtocol.php'));

class DirectCapability {

	/**
	 * How long a positive answer is held. A sane floor and ceiling rather than
	 * the raw record TTL: a 30-second TTL would defeat the bound this cache
	 * exists to provide, and a week-long one would make a rotation invisible.
	 * A key id not in the cache forces one refresh anyway, so a rotation is
	 * picked up long before this expires.
	 */
	const POSITIVE_TTL_SECONDS = 1800;
	/** How long "this domain does not speak Direct" is remembered. */
	const NEGATIVE_TTL_SECONDS = 900;

	/**
	 * Peer-keyed cap on resolver work, for the pre-authentication receive path.
	 * Keyed by the connecting address, because the sending domain is the
	 * attacker's choice. Sized for a multi-tenant host, whose sites (up to 100)
	 * share one address: each new sender costs one lookup, and a rotated key
	 * one more, so 240 a minute lets all of them through at once. Only a lookup
	 * that misses the cache counts, and over the cap a cached record is still
	 * served.
	 */
	const PEER_LOOKUP_LIMIT  = 240;
	const PEER_LOOKUP_WINDOW = 60;

	/** @var array<string,array|null> request-scoped memo on top of the row cache */
	private static $memo = array();

	/** @var array<string,bool> domains whose DNS did not answer when it was last asked */
	private static $unanswered = array();

	/** @var array<string,bool> "domain key-id" asked anew in this process, and not there */
	private static $absent = array();

	/** @var array<string,bool> domains isWithoutKey() asked anew in this process */
	private static $asked_anew = array();

	/**
	 * What $domain publishes, or null when it publishes nothing usable.
	 *
	 * @param bool $peer_limited true on the receive path, where the domain is
	 *        attacker-chosen and resolver work must be capped per connecting peer.
	 * @param bool $fresh skip the memo and the row cache and resolve now — for a
	 *        member-triggered re-check, where a cached "no" from a network blip
	 *        would otherwise be served back on every retry. The result is still
	 *        stored, so a fresh answer refreshes the cache for everyone. Callers
	 *        must rate-limit; this parameter is resolver work on demand.
	 * @return array{host:string,port:int,keys:array<string,string>}|null
	 */
	public static function lookup(string $domain, bool $peer_limited = false, bool $fresh = false): ?array {
		$domain = strtolower(trim($domain));
		if ($domain === '' || !self::looksLikeDomain($domain)) {
			return null;
		}
		if (!$fresh && array_key_exists($domain, self::$memo)) {
			return self::$memo[$domain];
		}

		$row = DirectCapabilityCache::forDomain($domain);
		if (!$fresh && $row !== null && $row->isFresh()) {
			return self::$memo[$domain] = self::fromRow($row);
		}

		// Only a lookup that will actually touch the resolver is charged to the
		// peer limit, so a busy legitimate sender served entirely from cache is
		// never throttled by it.
		if ($peer_limited && !RequestLogger::check_rate_limit(
				DirectProtocol::LOG_FEATURE . '_dns', self::PEER_LOOKUP_LIMIT, self::PEER_LOOKUP_WINDOW)) {
			// Over the cap: answer from a STALE cached record if there is one —
			// better than refusing a legitimate sender because someone else is
			// flooding — and otherwise report no capability.
			return self::$memo[$domain] = ($row !== null ? self::fromRow($row) : null);
		}
		if ($peer_limited) {
			RequestLogger::log(DirectProtocol::LOG_FEATURE . '_dns', 'capability_lookup', true);
		}

		$resolved = self::resolve($domain);
		self::store($domain, $resolved);
		return self::$memo[$domain] = $resolved;
	}

	/**
	 * The public key a domain publishes under one key id, or null.
	 *
	 * A key id that is not in the cached record triggers at most ONE refresh, so
	 * a rotation is picked up promptly without letting an attacker force
	 * unbounded lookups by naming random key ids — the refresh is itself under
	 * the peer limit.
	 */
	public static function publicKeyFor(string $domain, string $key_id, bool $peer_limited = false): ?string {
		$record = self::lookup($domain, $peer_limited);
		if ($record === null) {
			return null;
		}
		if (isset($record['keys'][$key_id])) {
			return $record['keys'][$key_id];
		}

		$domain = strtolower(trim($domain));
		if (isset(self::$absent[$domain . ' ' . $key_id])) {
			return null; // many deliveries of one sender ask once
		}
		self::expire($domain);
		$record = self::lookup($domain, $peer_limited);
		if ($record !== null && isset($record['keys'][$key_id])) {
			return $record['keys'][$key_id];
		}
		self::$absent[$domain . ' ' . $key_id] = true;
		return null;
	}

	/**
	 * Does $domain's DNS answer, and without this key? Asked anew, once in a
	 * process, past every cached answer. False when no answer came: a resolver
	 * that fails shows nothing about the key.
	 */
	public static function isWithoutKey(string $domain, string $key_id): bool {
		$domain = strtolower(trim($domain));
		$record = self::lookup($domain, false, !isset(self::$asked_anew[$domain]));
		self::$asked_anew[$domain] = true;
		return !isset(self::$unanswered[$domain]) && !isset($record['keys'][$key_id]);
	}

	/** Read both records for real. Never throws — a resolver failure is "no capability" ($unanswered remembers it). */
	private static function resolve(string $domain): ?array {
		unset(self::$unanswered[$domain]);
		try {
			$srv = DnsResolver::getSrv(DirectProtocol::SRV_PREFIX . $domain);
		} catch (\Throwable $e) {
			self::$unanswered[$domain] = true;
			return null;
		}
		if (empty($srv)) {
			return null;
		}
		$target = $srv[0];
		$srv_target = rtrim(trim((string)$target['host']), '.');
		$port = (int)$target['port'];
		if ($srv_target === '' || $srv_target === '.') {
			return null; // the RFC 2782 "service decidedly not available" form
		}
		if ($port <= 0 || $port > 65535) {
			$port = 443;
		}
		$host = self::decodeSrvTarget($srv_target, $domain);

		try {
			$txt = DnsResolver::getTxt(DirectProtocol::KEY_PREFIX . $domain);
		} catch (\Throwable $e) {
			self::$unanswered[$domain] = true;
			return null;
		}
		$keys = self::parseKeyRecords($txt);
		if (empty($keys)) {
			// A host with no key is not a usable capability: the signature is
			// mandatory at both ends, so there would be nothing to verify against.
			return null;
		}

		return array('host' => $host, 'port' => $port, 'keys' => $keys, 'srv_target' => $srv_target);
	}

	/**
	 * The host a sender should actually connect to, given what the zone serves.
	 *
	 * Cloudflare rewrites any SRV whose target is one of its proxied hostnames
	 * to a synthetic `_dc-srv.<hash>.<record name>` pointing straight at the
	 * origin IP — a name no certificate covers, so verified TLS can never
	 * succeed against it. The original target is not recoverable from the
	 * record, but the intent is: the operator pointed Direct at a host that
	 * domain's proxy serves, and the domain itself rides that same proxy with a
	 * valid certificate on 443. Connecting there reaches the same origin route,
	 * verified. (A proxied target on some other hostname behind the same zone
	 * decodes to the domain too; if the domain's edge does not route to the
	 * Joinery box, the send fails TLS-or-404 exactly as before and the Setup
	 * tab's endpoint probe reports it.)
	 */
	public static function decodeSrvTarget(string $srv_target, string $domain): string {
		if (strpos($srv_target, '_dc-srv.') === 0) {
			return $domain;
		}
		return $srv_target;
	}

	/**
	 * Whether the SRV target a zone serves answers the one planned for $domain.
	 *
	 * Equal ones do. So does Cloudflare's rewritten target where the plan names
	 * the domain or a host under it: senders turn every rewritten target into
	 * the domain (decodeSrvTarget()), so whichever proxied host the zone names,
	 * they connect to the same place. Whether that place answers is the
	 * endpoint check's business.
	 */
	public static function srvTargetAnswers(string $served, string $planned, string $domain): bool {
		$served = strtolower(rtrim($served, '.'));
		$planned = strtolower(rtrim($planned, '.'));
		$domain = strtolower(rtrim($domain, '.'));
		if ($served === $planned) {
			return true;
		}
		return strpos($served, '_dc-srv.') === 0 && $domain !== ''
			&& ($planned === $domain || substr($planned, -strlen('.' . $domain)) === '.' . $domain);
	}

	/**
	 * Parse `v=joinery1; k=<key id>; p=<base64>` strings into id => key.
	 *
	 * Several TXT strings at one name is the normal state during a rotation —
	 * the old key stays published while a sender may still be quoting its id.
	 */
	public static function parseKeyRecords(array $txt_values): array {
		$keys = array();
		foreach ($txt_values as $value) {
			$fields = array();
			foreach (explode(';', (string)$value) as $chunk) {
				$pair = explode('=', trim($chunk), 2);
				if (count($pair) === 2) {
					$fields[strtolower(trim($pair[0]))] = trim($pair[1]);
				}
			}
			if (($fields['v'] ?? '') !== 'joinery1') {
				continue;
			}
			$key_id = (string)($fields['k'] ?? '');
			$public = (string)($fields['p'] ?? '');
			if ($key_id === '' || $public === '') {
				continue;
			}
			$decoded = base64_decode($public, true);
			if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
				continue; // a malformed key is no key
			}
			$keys[$key_id] = $public;
		}
		return $keys;
	}

	/** The TXT value this deployment publishes for one signing identity. */
	public static function keyRecordValue(string $key_id, string $public_key_b64): string {
		return 'v=joinery1; k=' . $key_id . '; p=' . $public_key_b64;
	}

	/** The SRV fields this deployment publishes, separately — DNS provider
	 *  forms ask for priority, weight, port and target as their own inputs. */
	public static function srvRecordFields(string $host, int $port): array {
		return array(
			'priority' => 0,
			'weight'   => 5,
			'port'     => $port,
			'target'   => rtrim(strtolower(trim($host)), '.'),
		);
	}

	/** The SRV RDATA this deployment publishes: priority weight port target. */
	public static function srvRecordValue(string $host, int $port): string {
		$fields = self::srvRecordFields($host, $port);
		return $fields['priority'] . ' ' . $fields['weight'] . ' ' . $fields['port'] . ' ' . $fields['target'];
	}

	private static function fromRow(DirectCapabilityCache $row): ?array {
		if (!$row->get('jdc_has_capability')) {
			return null;
		}
		return array(
			'host' => (string)$row->get('jdc_host'),
			'port' => intval($row->get('jdc_port')),
			'keys' => $row->keys(),
		);
	}

	/** Write the answer — positive or negative — with its TTL. */
	private static function store(string $domain, ?array $resolved): void {
		$ttl = ($resolved === null) ? self::NEGATIVE_TTL_SECONDS : self::POSITIVE_TTL_SECONDS;
		$expires = gmdate('Y-m-d H:i:s', time() + $ttl);

		try {
			$row = DirectCapabilityCache::forDomain($domain);
			if ($row === null) {
				$row = new DirectCapabilityCache(NULL);
				$row->set('jdc_domain', $domain);
			}
			$row->set('jdc_has_capability', $resolved !== null);
			$row->set('jdc_host', $resolved !== null ? $resolved['host'] : null);
			$row->set('jdc_port', $resolved !== null ? $resolved['port'] : null);
			$row->set('jdc_keys', $resolved !== null ? json_encode($resolved['keys']) : null);
			$row->set('jdc_expires_time', $expires);
			$row->set('jdc_update_time', gmdate('Y-m-d H:i:s'));
			// Reconciliation: what DNS just said, kept for the next lookup, on
			// whatever request asked, page views included. Every value is public
			// DNS for the domain, so the write is content-free even on a request
			// that opened sealed mail (the reader looks up a sender's domain).
			\SystemBase::server_initiated_write(function () use ($row) {
				\SealedEgressGuard::contentFree('direct_capability', function () use ($row) { $row->save(); });
			});
		} catch (\Throwable $e) {
			// A cache that cannot be written must not take down the delivery it was
			// only meant to speed up.
			error_log('DirectCapability: could not cache ' . $domain . ': ' . $e->getMessage());
		}
	}

	/** Force the next lookup for a domain to hit the resolver. */
	public static function expire(string $domain): void {
		$domain = strtolower(trim($domain));
		unset(self::$memo[$domain], self::$asked_anew[$domain]);
		self::$absent = array_filter(self::$absent, function ($key) use ($domain) {
			return strpos($key, $domain . ' ') !== 0;
		}, ARRAY_FILTER_USE_KEY);
		try {
			$row = DirectCapabilityCache::forDomain($domain);
			if ($row !== null) {
				$row->set('jdc_expires_time', gmdate('Y-m-d H:i:s', time() - 1));
				$row->save();
			}
		} catch (\Throwable $e) {
			error_log('DirectCapability: could not expire ' . $domain . ': ' . $e->getMessage());
		}
	}

	private static function looksLikeDomain(string $domain): bool {
		return (bool)preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain);
	}

	/** Forget the request-scoped memo. Tests only. */
	public static function resetForTests(): void {
		self::$memo = self::$unanswered = self::$absent = self::$asked_anew = array();
	}
}
