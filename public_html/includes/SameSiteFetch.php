<?php
/**
 * SameSiteFetch - follow a redirect only while it stays on the site that was asked.
 *
 * A probe of a managed node's site asks an address its owner chose: a buyer's
 * own domain. curl's own redirect following goes wherever the answer says, so
 * the site's owner could send this server's request on to an address inside
 * the network, over plain http where no certificate has to match. Here a
 * redirect is followed only to the same host (a leading "www." may come or
 * go), on https or on the scheme the probe began with, and to no port the
 * probe did not begin on unless it is that scheme's own. Anything else is
 * not followed: the caller gets the redirect answer itself.
 *
 * The caller builds its curl handle as before and reads curl_getinfo() and
 * curl_error() from it afterwards; they describe the last request made.
 *
 * Which address the first name resolves to is not checked here. Over https the
 * certificate answers for it: a machine that holds none for the name is never
 * sent a request. An admin who switches the certificate check off for a node
 * (mgn_tls_insecure, off for every node unless ticked) gives that up for it. The one plain http probe asks a new site for a fixed test
 * file (ProvisionPendingSsl), and the fence around PHP refuses the cloud's
 * metadata address (docs/installation.md).
 *
 * How much of an answer is read is the caller's to say, with
 * CURLOPT_MAXFILESIZE_LARGE => SameSiteFetch::MAX_BYTES: the site's owner also
 * chooses how long it is, and it is read into memory. A HEAD request leaves the
 * limit out, for curl then refuses a long page by the length it announces.
 *
 * @version 1.1 - MAX_BYTES
 * @version 1.0
 */
final class SameSiteFetch {

	/** The most read of a site's answer: far above any health document or status page. */
	const MAX_BYTES = 8388608;

	/**
	 * curl_exec() on $ch, following at most $max_redirects same-site
	 * redirects. Returns what the last curl_exec() returned.
	 *
	 * @param \CurlHandle $ch a handle with its URL and options set
	 */
	public static function exec($ch, int $max_redirects = 5) {
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
		$first = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
		$result = curl_exec($ch);
		for ($hop = 0; $hop < $max_redirects; $hop++) {
			$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			$next = ($result === false || $status < 300 || $status >= 400 || $next === '') ? null : self::followable($first, $next);
			if ($next === null) {
				break;
			}
			// The address as this class read it, not the text curl reported:
			// what was judged is what is asked.
			curl_setopt($ch, CURLOPT_URL, $next);
			$result = curl_exec($ch);
		}
		return $result;
	}

	/** Whether $next is on the site $first names, by the rule above. */
	public static function sameSite(string $first, string $next): bool {
		return self::followable($first, $next) !== null;
	}

	/**
	 * The address to ask next, built from the parts of $next as read here
	 * (scheme, host, port, path, query), or null when it leaves the site.
	 */
	public static function followable(string $first, string $next): ?string {
		return self::judged($first, $next) ? self::rebuilt((array)parse_url($next)) : null;
	}

	private static function rebuilt(array $b): string {
		return strtolower((string)$b['scheme']) . '://' . strtolower((string)$b['host'])
			. (isset($b['port']) ? ':' . (int)$b['port'] : '')
			. (isset($b['path']) && $b['path'] !== '' ? $b['path'] : '/')
			. (isset($b['query']) ? '?' . $b['query'] : '');
	}

	private static function judged(string $first, string $next): bool {
		$a = parse_url($first);
		$b = parse_url($next);
		if (!is_array($a) || !is_array($b) || empty($a['host']) || empty($b['host']) || empty($b['scheme'])) {
			return false;
		}
		$bare = function (string $host): string {
			$host = strtolower(rtrim($host, '.'));
			return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
		};
		if ($bare((string)$a['host']) !== $bare((string)$b['host'])) {
			return false;
		}
		$first_scheme = strtolower((string)($a['scheme'] ?? ''));
		$scheme = strtolower((string)$b['scheme']);
		if ($scheme !== 'https' && $scheme !== $first_scheme) {
			return false;
		}
		if ($scheme !== 'https' && $scheme !== 'http') {
			return false;
		}
		if (isset($b['port'])) {
			$own = $scheme === 'https' ? 443 : 80;
			if ((int)$b['port'] !== $own && (int)$b['port'] !== (int)($a['port'] ?? 0)) {
				return false;
			}
		}
		return !isset($b['user']) && !isset($b['pass']);
	}
}
