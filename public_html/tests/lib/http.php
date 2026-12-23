<?php
/**
 * Shared HTTP client for tests — one request function, one cookie/CSRF surface.
 *
 * Every test that talks to the site over HTTP goes through harness_request().
 * It covers the whole union the estate needs: JSON / form / raw-byte /
 * multipart bodies, a cookie jar with extra cookies, redirect control, response
 * header capture, and origin pinning.
 *
 * Requires tests/lib/harness.php (loaded here) for the assertion surface and
 * teardown registry; jars created via harness_jar_new() are removed by the
 * harness's LIFO teardown, so suites never clean them up by hand.
 *
 * ---- Target resolution ----------------------------------------------------
 * The base URL comes from the `webDir` setting, so a test run targets whatever
 * site the code it lives in serves. Nothing is hardcoded and nothing new needs
 * configuring.
 *
 * Requests to that site are pinned to the origin IP so they bypass Cloudflare
 * and REMOTE_ADDR stays stable (the API's per-IP rate limiter needs this).
 * The origin is this machine: tests run on the box that serves the site, so the
 * outbound interface address IS the origin. Pinning engages only when the target
 * host matches `webDir` — point a suite at another host and it resolves through
 * DNS normally, so a prod base URL can never be silently served by this box.
 */

if (!defined('JOINERY_HARNESS_HTTP_LOADED')) {
	define('JOINERY_HARNESS_HTTP_LOADED', 1);

	require_once(__DIR__ . '/harness.php');
	require_once(__DIR__ . '/private_copy.php'); // private_web_refusal(), private_web_aim()

	// ---- shared mutable state (global script scope) ------------------------
	$GLOBALS['__harness_http'] = array(
		'base_url'  => null,   // null = derive from webDir on first use
		'origin_ip' => null,   // null = probe on first use; false = unavailable
		'from'      => null,   // loopback address every pinned request is sent from; null = the origin's own
	);
}

// ==========================================================================
// Target resolution
// ==========================================================================

/**
 * The site under test, e.g. "https://dev.getjoinery.com" (no trailing slash).
 *
 * Derived from `webDir` unless harness_http_configure() overrode it. The scheme
 * follows `protocol_mode`; 'auto' means "depends on the request" and there is no
 * request on the CLI, so anything but an explicit 'http' resolves to https.
 */
function harness_http_base_url() {
	if ($GLOBALS['__harness_http']['base_url'] === null) {
		$settings = Globalvars::get_instance();
		$host = preg_replace('#^https?://#', '', (string)$settings->get_setting('webDir'));
		$host = rtrim($host, '/');
		if ($host === '') {
			throw new RuntimeException(
				'Cannot derive the test base URL: the webDir setting is empty. '
				. 'Pass a base URL explicitly via harness_http_configure().'
			);
		}
		$scheme = ($settings->get_setting('protocol_mode') === 'http') ? 'http' : 'https';
		$GLOBALS['__harness_http']['base_url'] = $scheme . '://' . $host;
	}
	return $GLOBALS['__harness_http']['base_url'];
}

/**
 * This machine's outbound address — the origin behind Cloudflare. Returns null
 * when it cannot be determined, in which case requests resolve through DNS.
 *
 * Asking the kernel which source address it would use to reach a public address
 * is the reliable way to get this: no packet is sent (UDP connect only sets the
 * route), and it sidesteps hostname lookups, which resolve to loopback here, and
 * interface enumeration, which would surface the Tailscale and private addresses
 * alongside the public one.
 */
function harness_http_origin_ip() {
	if ($GLOBALS['__harness_http']['origin_ip'] === null) {
		$ip = false;
		if (function_exists('socket_create')) {
			$sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			if ($sock) {
				if (@socket_connect($sock, '8.8.8.8', 53) && @socket_getsockname($sock, $addr)) {
					$ip = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $addr : false;
				}
				socket_close($sock);
			}
		}
		$GLOBALS['__harness_http']['origin_ip'] = $ip;
	}
	return $GLOBALS['__harness_http']['origin_ip'] ?: null;
}

/**
 * A loopback address of this run's own, for the 'from' option of
 * harness_request(). The whole of 127.0.0.0/8 is this machine, so the server
 * answers on it and sees the caller as this address; nothing else sends from
 * it, so whatever the server counts against it (a lockout) touches no other
 * suite, session or browser. 127.0.0.1 and 127.0.1.1 are never chosen.
 */
function harness_http_loopback_source() {
	return '127.' . random_int(2, 254) . '.' . random_int(0, 255) . '.' . random_int(1, 254);
}

/**
 * Send every request this process pins to this box from $ip (a loopback
 * address from harness_http_loopback_source()), unless a request names its
 * own 'from'. Null goes back to the origin's own address.
 */
function harness_http_send_from($ip) {
	$GLOBALS['__harness_http']['from'] = $ip;
}

/**
 * Override the derived target. Pass null for either to leave it derived.
 */
function harness_http_configure($base_url = null, $origin_ip = null) {
	if ($base_url !== null) {
		$GLOBALS['__harness_http']['base_url'] = rtrim($base_url, '/');
	}
	if ($origin_ip !== null) {
		$GLOBALS['__harness_http']['origin_ip'] = $origin_ip;
	}
}

/**
 * Read the optional positional [base_url] [origin_ip] out of $argv.
 *
 * Runner flags (--json, --timeout=…) are skipped, so a flag can never be
 * mistaken for a base URL — a bug that once pointed every request at "--json"
 * and turned a whole suite's statuses into 0.
 */
function harness_http_boot($argv) {
	$positional = array_values(array_filter(array_slice((array)$argv, 1), function ($a) {
		return strpos($a, '--') !== 0;
	}));
	harness_http_configure(
		isset($positional[0]) ? $positional[0] : null,
		isset($positional[1]) ? $positional[1] : null
	);
}

// ==========================================================================
// The request
// ==========================================================================

/**
 * Make an HTTP request. $url is a path ("/api/v1/ping") against the base URL, or
 * an absolute URL (signed links point at a full URL of their own).
 *
 * Options:
 *   headers     array   ['Name: value', ...]
 *   body        mixed   array → encoded per 'encode'; string → sent verbatim
 *   encode      string  json (default for arrays) | form | raw | multipart
 *   files       array   ['field' => ['path'=>…, 'name'=>…, 'type'=>…]] (multipart)
 *   jar         string  cookie jar path from harness_jar_new(); read AND written
 *   cookies     string  extra 'a=1; b=2' sent alongside the jar
 *   accept      string  Accept header; null to omit (default application/json)
 *   follow      mixed   false (default) | true | int max redirects
 *   timeout     int     seconds, default 30
 *   pin         bool    force origin pinning on/off (default: auto)
 *   from        string  a loopback address (harness_http_loopback_source()) to send from;
 *                       default: harness_http_send_from()'s. Applies only to a
 *                       request pinned to this box: it goes to 127.0.0.1 and the
 *                       server sees this address as the caller.
 *   user_agent  string
 *   insecure    bool    skip TLS verification
 *
 * Returns:
 *   status         int     HTTP code, 0 on a transport failure
 *   body / raw     string  response body ('raw' is an alias; both are the body)
 *   json           array|null  decoded body, null when not JSON
 *   headers        array   response header lines, final hop only
 *   header_string  string  those lines joined
 *   content_type   string
 *   redirect_url   string  Location target when not following
 *   error          string  cURL error, '' on success
 */
function harness_request($method, $url, array $opts = array()) {
	list($ch, $collected) = harness_request_handle($method, $url, $opts);
	$raw = curl_exec($ch);
	return harness_request_result($ch, $raw, $collected);
}

/**
 * Several requests at once, each answered as harness_request() answers one.
 * $jobs maps a caller's key to array(method, url, opts); the result has the
 * same keys. At most $width are in flight, and two jobs naming the same
 * opts['jar'] never are at once: a cookie jar is a file each request rewrites,
 * and one signed-in session answers one request at a time anyway.
 */
function harness_requests(array $jobs, $width = 6) {
	$mh = curl_multi_init();
	$waiting = $jobs;
	$running = array();   // (int)handle => array(key, handle, collected, jar)
	$busy = array();      // jar => true
	$results = array();
	$start = function () use (&$waiting, &$running, &$busy, $mh, $width) {
		foreach ($waiting as $key => $job) {
			if (count($running) >= $width) return;
			$jar = isset($job[2]['jar']) ? (string)$job[2]['jar'] : '';
			if ($jar !== '' && isset($busy[$jar])) continue;
			list($ch, $collected) = harness_request_handle($job[0], $job[1], isset($job[2]) ? $job[2] : array());
			curl_multi_add_handle($mh, $ch);
			$running[spl_object_id($ch)] = array($key, $ch, $collected, $jar);
			if ($jar !== '') $busy[$jar] = true;
			unset($waiting[$key]);
		}
	};
	$start();
	while ($running) {
		curl_multi_exec($mh, $active);
		while ($done = curl_multi_info_read($mh)) {
			$ch = $done['handle'];
			list($key, , $collected, $jar) = $running[spl_object_id($ch)];
			$raw = curl_multi_getcontent($ch);
			if ($done['result'] !== CURLE_OK) $raw = false;
			$results[$key] = harness_request_result($ch, $raw, $collected, curl_strerror($done['result']));
			curl_multi_remove_handle($mh, $ch);
			unset($running[spl_object_id($ch)]);
			if ($jar !== '') unset($busy[$jar]);
			$start();
		}
		if ($running) curl_multi_select($mh, 0.05);
	}
	curl_multi_close($mh);
	$ordered = array();
	foreach (array_keys($jobs) as $key) $ordered[$key] = $results[$key];
	return $ordered;
}

/** A request's cURL handle, ready to run, and the holder its response headers are collected into. */
function harness_request_handle($method, $url, array $opts = array()) {
	$absolute = (strpos($url, 'http://') === 0 || strpos($url, 'https://') === 0);
	$full = $absolute ? $url : harness_http_base_url() . $url;
	$host = parse_url($full, PHP_URL_HOST);
	// A request to this site's own web server runs code this process never
	// loads; the result says so (harness_finish(): `web`), and the runner then
	// treats the suite as a dev-web one for reuse and --changed.
	if ($host === parse_url(harness_http_base_url(), PHP_URL_HOST)) {
		$GLOBALS['HARNESS_DROVE_WEB'] = true;
		// In a private copy the copy's own server answers. Without one, or for a suite on
		// another database, the answer would be about something else: the runner sees
		// `web` and runs the suite again where the two agree (private_copy.php).
		$refused = private_web_refusal();
		if ($refused !== '') throw new RuntimeException($refused);
	}

	$headers = isset($opts['headers']) ? $opts['headers'] : array();
	// Marks the request as a test's, so an error it causes is not reported
	// to the upgrade source (ProblemReport::fromTest()). Honoured only from
	// this machine, which is where a pinned request comes from.
	$headers[] = 'X-Joinery-Test: 1';
	$accept = array_key_exists('accept', $opts) ? $opts['accept'] : 'application/json';
	if ($accept !== null) {
		$headers[] = 'Accept: ' . $accept;
	}

	$ch = curl_init($full);

	// ---- body -------------------------------------------------------------
	$body = isset($opts['body']) ? $opts['body'] : null;
	$files = isset($opts['files']) ? $opts['files'] : array();
	$encode = isset($opts['encode'])
		? $opts['encode']
		: ($files ? 'multipart' : (is_array($body) ? 'json' : 'raw'));

	if ($body !== null || $files) {
		if ($encode === 'multipart') {
			// curl builds the multipart boundary itself; a manual Content-Type
			// would override it with one that has no boundary.
			$fields = is_array($body) ? $body : array();
			foreach ($files as $field => $f) {
				$fields[$field] = new CURLFile($f['path'], $f['type'], $f['name']);
			}
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
		} else {
			if ($encode === 'form') {
				$payload = is_array($body) ? http_build_query($body) : (string)$body;
				$headers[] = 'Content-Type: application/x-www-form-urlencoded';
			} elseif ($encode === 'json') {
				$payload = json_encode($body);
				$headers[] = 'Content-Type: application/json';
			} else {
				// raw: bytes go out untouched (chunked uploads must not be re-encoded)
				$payload = (string)$body;
			}
			curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
		}
	}

	// ---- response headers -------------------------------------------------
	// Collected via callback rather than CURLOPT_HEADER so RETURNTRANSFER yields
	// the body alone — no header-size arithmetic, and each redirect hop resets
	// the set so the caller sees the response it actually landed on.
	$collected = new ArrayObject();
	curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $line) use ($collected) {
		$trimmed = trim($line);
		if (stripos($trimmed, 'HTTP/') === 0) {
			$collected->exchangeArray(array());
		}
		if ($trimmed !== '') {
			$collected[] = $trimmed;
		}
		return strlen($line);
	});

	curl_setopt_array($ch, array(
		CURLOPT_CUSTOMREQUEST  => strtoupper($method),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HTTPHEADER     => $headers,
		CURLOPT_TIMEOUT        => isset($opts['timeout']) ? $opts['timeout'] : 30,
		CURLOPT_CONNECTTIMEOUT => isset($opts['connect_timeout']) ? $opts['connect_timeout'] : 10,
	));
	if (strtoupper($method) === 'HEAD') {
		// A HEAD answer has headers only; told so, curl does not wait for a body.
		curl_setopt($ch, CURLOPT_NOBODY, true);
	}

	// ---- cookies ----------------------------------------------------------
	if (!empty($opts['jar'])) {
		curl_setopt($ch, CURLOPT_COOKIEJAR, $opts['jar']);
		curl_setopt($ch, CURLOPT_COOKIEFILE, $opts['jar']);
	}
	if (!empty($opts['cookies'])) {
		curl_setopt($ch, CURLOPT_COOKIE, $opts['cookies']);
	}

	// ---- redirects --------------------------------------------------------
	$follow = isset($opts['follow']) ? $opts['follow'] : false;
	if ($follow !== false) {
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_MAXREDIRS, is_int($follow) ? $follow : 5);
	} else {
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
	}

	// ---- origin pinning ---------------------------------------------------
	$pin = array_key_exists('pin', $opts) ? $opts['pin'] : null;
	if ($pin === null) {
		// Auto: pin only the site this box serves. Comparing against the derived
		// base URL (not the configured one) keeps an explicit --base_url override
		// pointed at another host resolving through DNS.
		$pin = ($host === parse_url(harness_http_base_url(), PHP_URL_HOST));
	}
	$from = !empty($opts['from']) ? $opts['from'] : $GLOBALS['__harness_http']['from'];
	if ($pin && private_web_about() !== null) {
		if ($from) curl_setopt($ch, CURLOPT_INTERFACE, $from);
		curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, private_web_aim($ch, $host)));
	} elseif ($pin && $from) {
		curl_setopt($ch, CURLOPT_INTERFACE, $from);
		curl_setopt($ch, CURLOPT_RESOLVE, array($host . ':443:127.0.0.1', $host . ':80:127.0.0.1'));
	} elseif ($pin) {
		$origin = harness_http_origin_ip();
		if ($origin) {
			curl_setopt($ch, CURLOPT_RESOLVE, array(
				$host . ':443:' . $origin,
				$host . ':80:' . $origin,
			));
		}
	}

	if (!empty($opts['user_agent'])) {
		curl_setopt($ch, CURLOPT_USERAGENT, $opts['user_agent']);
	}
	if (!empty($opts['insecure'])) {
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
	}

	return array($ch, $collected);
}

/** What harness_request() answers, from a handle that has run. */
function harness_request_result($ch, $raw, ArrayObject $collected, $error = null) {
	$response_headers = $collected->getArrayCopy();
	$error = $error === null ? curl_error($ch) : ($raw === false ? $error : '');
	$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$content_type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
	$redirect_url = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);

	$raw = ($raw === false) ? '' : (string)$raw;

	return array(
		'status'        => $status,
		'body'          => $raw,
		'raw'           => $raw,
		'json'          => json_decode($raw, true),
		'headers'       => $response_headers,
		'header_string' => implode("\n", $response_headers),
		'content_type'  => $content_type,
		'redirect_url'  => $redirect_url,
		'error'         => $error,
	);
}

/**
 * Raw-body PUT of one upload chunk to the chunk transport. The bytes go out
 * untouched (a JSON/form encoder would corrupt them). $content_range is the
 * "bytes A-B/T" value; $key_headers are the API credential headers.
 */
function harness_put_chunk($path, array $key_headers, $content_range, $body) {
	return harness_request('PUT', $path, array(
		'headers' => array_merge($key_headers, array(
			'Content-Range: ' . $content_range,
			'Content-Type: application/octet-stream',
		)),
		'body'   => $body,
		'encode' => 'raw',
	));
}

/**
 * True when any response header line matches $pattern (a preg pattern).
 */
function harness_header_matches(array $headers, $pattern) {
	foreach ($headers as $line) {
		if (preg_match($pattern, $line)) {
			return true;
		}
	}
	return false;
}

// ==========================================================================
// Cookies, CSRF, login
// ==========================================================================

/**
 * A fresh cookie jar, deleted at teardown.
 */
function harness_jar_new($prefix = 'jyjar') {
	$jar = tempnam(sys_get_temp_dir(), $prefix);
	harness_defer(function () use ($jar) {
		if (file_exists($jar)) {
			@unlink($jar);
		}
	});
	return $jar;
}

/**
 * Read a cookie value out of a jar, or null if absent.
 *
 * Jars are Netscape format: tab-separated, domain first, name in field 6 and
 * value in field 7.
 *
 * An HttpOnly cookie — the session id, among others — is written with its domain
 * prefixed by "#HttpOnly_", so treating every line starting with "#" as a comment
 * makes exactly those cookies unreadable. That reads as "no such cookie" rather
 * than as an error, which turns an assertion about a session id into null === null.
 */
function harness_jar_cookie($jar, $name) {
	if (!$jar || !file_exists($jar)) {
		return null;
	}
	foreach (explode("\n", (string)file_get_contents($jar)) as $line) {
		if ($line === '' || (strpos($line, '#') === 0 && strpos($line, '#HttpOnly_') !== 0)) {
			continue;
		}
		$parts = explode("\t", trim($line));
		if (count($parts) >= 7 && $parts[5] === $name) {
			return $parts[6];
		}
	}
	return null;
}

/**
 * The CSRF token the server handed this jar.
 *
 * Two places carry the token and they are not interchangeable: the
 * `joinery_api_csrf` cookie (present for anyone, including anonymous callers)
 * and the `joinery-api-csrf` meta tag (rendered only into a logged-in page).
 * This reads the cookie; harness_meta_csrf() reads the tag.
 */
function harness_jar_csrf($jar) {
	return harness_jar_cookie($jar, 'joinery_api_csrf');
}

/**
 * The CSRF token embedded in a rendered page, or null if the page carries none.
 */
function harness_meta_csrf($html) {
	if (preg_match('/<meta name="joinery-api-csrf" content="([0-9a-f]{64})"/', (string)$html, $m)) {
		return $m[1];
	}
	return null;
}

/**
 * The header the API expects a browser-session caller to send.
 */
function harness_csrf_header($token) {
	return array('X-Joinery-Csrf: ' . $token);
}

/**
 * Give a staff fixture of this run the second factor the site requires of its
 * admins, when it requires one and the fixture holds none: a TOTP secret, with
 * the 'sensitive_only' cadence so the password sign-in stays one step, as it
 * may for a real admin. Sensitive actions still ask for a fresh factor
 * (step-up), which is what tests about step-up exercise.
 *
 * Only an account this run made (its email carries the run's token) is
 * touched, and only when the setting is on; a real account is never changed.
 * A test of the admin gate itself checks an account with no factor without
 * signing it in through here.
 */
function harness_fixture_admin_factor($email) {
	$h = $GLOBALS['__harness'] ?? array();
	if (harness_fixture_email_token($email) === '' || harness_fixture_email_token($email) !== ($h['run_token'] ?? null)) {
		return;
	}
	if (!Globalvars::get_instance()->get_setting('totp_require_admins', true, true)) {
		return;
	}
	$user = User::GetByEmail($email);
	if (!$user || !Access::allows(Access::staffLevel(), (int)$user->get('usr_permission'))) {
		return;
	}
	if (SessionControl::get_instance()->user_has_second_factor($user)) {
		return;
	}
	$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$secret = '';
	for ($i = 0; $i < 32; $i++) {
		$secret .= $alphabet[random_int(0, 31)];
	}
	$user->set('usr_2fa_cadence', 'sensitive_only');
	$user->enable_totp($secret);
}

/**
 * Log a user in over the real form-post path, leaving the session in $jar.
 *
 * Returns the CSRF token from the resulting logged-in page, or null when login
 * did not take — callers should assert on that rather than push on.
 *
 * A staff fixture signs in as a staff account on this site would: where the
 * site requires a second factor of its admins (totp_require_admins, on almost
 * everywhere), one that holds none is given one first, or every page it opens
 * is redirected to /profile/security. See harness_fixture_admin_factor().
 */
function harness_web_login($jar, $email, $password) {
	harness_fixture_admin_factor($email);
	// The sign-in form's token, as a browser has it from the page it posts.
	$form = harness_request('GET', '/login', array('jar' => $jar, 'accept' => null));
	$token = preg_match('/name="_csrf_token"[^>]*value="([^"]+)"/', (string)$form['body'], $m) ? html_entity_decode($m[1]) : '';
	$login = harness_request('POST', '/login', array(
		'jar'    => $jar,
		'body'   => array('email' => $email, 'password' => $password, '_csrf_token' => $token),
		'encode' => 'form',
	));
	// A successful login redirects; a failed one re-renders the form with a 200.
	if (!in_array($login['status'], array(301, 302, 303), true)) {
		return null;
	}
	// The site root sends a signed-in member on to /profile; follow it to a
	// page that carries the joinery-api-csrf meta tag.
	$page = harness_request('GET', '/', array('jar' => $jar, 'accept' => null, 'follow' => true));
	return harness_meta_csrf($page['body']);
}
