<?php
/**
 * Scan URL: fetches a web page, extracts all external domains from HTML
 * resource references, and checks each one against the ScrollDaddy DNS
 * filter.
 *
 * Input: device_id, url.
 *
 * The web editor's page JS calls
 * POST /api/v1/action/dns_filtering/scan_url.
 *
 * SECURITY: the page is fetched with SafeHttpClient: every hop is checked and
 * pinned, and no more than its limit is ever held. What the page names is a
 * stranger's text: only plain host names go into the answer.
 *
 * @version 1.5 - the page is fetched with SafeHttpClient, up to a limit; only plain host names are listed
 * @version 1.4 - the fetched page opens in the parser jail (ScanUrlPageResources)
 * @version 1.3
 */

// Its file also declares the two exceptions caught below.
require_once(PathHelper::getIncludePath('includes/SafeHttpClient.php'));

/**
 * Returns the registrable domain (last two labels, or three for known SLD TLDs).
 */
function get_registrable_domain($hostname) {
	$known_slds = array('co.uk','org.uk','me.uk','net.uk','ltd.uk','plc.uk','com.au','net.au','org.au','co.nz','net.nz','co.jp','or.jp','ne.jp','com.br','net.br','org.br');
	$parts = explode('.', strtolower($hostname));
	$n     = count($parts);
	if ($n < 2) return $hostname;
	$last2 = $parts[$n - 2] . '.' . $parts[$n - 1];
	foreach ($known_slds as $sld) {
		if ($last2 === $sld && $n >= 3) {
			return $parts[$n - 3] . '.' . $last2;
		}
	}
	return $last2;
}

/**
 * Resolves a URL found in HTML to its hostname and adds it to $found_domains
 * if it is external to the scanned page.
 */
function add_url_to_domains($url, $page_scheme, $page_registrable, &$found_domains) {
	$url = trim($url);
	if ($url === '') return;
	// Protocol-relative
	if (strpos($url, '//') === 0) {
		$url = $page_scheme . ':' . $url;
	}
	// Must be absolute HTTP(S)
	if (!preg_match('/^https?:\/\//i', $url)) return;
	$url_host = parse_url($url, PHP_URL_HOST);
	if (!$url_host) return;
	$url_host = strtolower($url_host);
	// The page chose this text. No rule can name a bare address either, and no
	// DNS lookup happens for one.
	if (!UrlSafetyValidator::isPlainHostName($url_host)) return;
	// Skip same registrable domain as the scanned page (includes its subdomains)
	if (get_registrable_domain($url_host) === $page_registrable) return;
	$found_domains[$url_host] = true;
}

function scan_url_logic(array $input): LogicResult{
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('plugins/dns_filtering/data/devices_class.php'));

	$session  = SessionControl::get_instance();
	$settings = Globalvars::get_instance();

	if (!$session->get_user_id()) {
		return LogicResult::error('Not logged in');
	}

	$device_id = isset($input['device_id']) ? (int)$input['device_id'] : 0;
	$raw_url   = isset($input['url'])       ? trim($input['url'])      : '';

	if (!$device_id || $raw_url === '') {
		return LogicResult::error('Missing device_id or url');
	}

	// Prepend https:// if no protocol present
	if (!preg_match('/^https?:\/\//i', $raw_url)) {
		$raw_url = 'https://' . $raw_url;
	}

	// Initial host, used only as the page-domain fallback below. Scheme and host
	// are validated inside UrlSafetyValidator before any fetch happens.
	$host = parse_url($raw_url, PHP_URL_HOST);

	// Load device and verify ownership
	try {
		$device = new SdDevice($device_id, TRUE);
		$device->assert_can_read($session);
	} catch (Exception $e) {
		return LogicResult::error('Device not found or access denied.');
	}

	$resolver_uid = $device->get('sdd_resolver_uid');
	if (!$resolver_uid) {
		return LogicResult::error('Device has not been activated yet.');
	}

	// Any port is permitted: a page scanner legitimately hits dev sites on
	// non-standard ports. A longer page is read as far as the limit, and its
	// transfer stops there.
	$client = new SafeHttpClient(array(
		'allowed_ports'      => null,
		'allow_redirects'    => true,
		'max_redirects'      => 5,
		'timeout'            => 15,
		'max_response_bytes' => 5000000,
		'keep_partial'       => true,
		'unpack'             => true,
		'user_agent'         => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
	));
	try {
		$response = $client->get($raw_url, array('Accept' => 'text/html,application/xhtml+xml'));
	} catch (UnsafeUrlException $e) {
		// Kept generic, so it does not disclose a target's internal address.
		return LogicResult::error('This URL cannot be scanned. It must be an http(s) address that does not resolve to a private or reserved network.');
	} catch (SafeHttpException $e) {
		return LogicResult::error('Could not fetch the page. The server may be unavailable or blocking automated requests.');
	}
	$final_url = $response->final_url;
	$html      = $response->body;

	if (!$response->isSuccess()) {
		return LogicResult::error('Could not fetch the page. The server may be unavailable or blocking automated requests.');
	}

	// Determine effective page domain after redirects
	$page_host   = parse_url($final_url, PHP_URL_HOST) ?: $host;
	$page_scheme = parse_url($final_url, PHP_URL_SCHEME) ?: 'https';

	$page_registrable = get_registrable_domain($page_host);

	// The page opens in the parser jail (specs/parser_jail.md): every URL it
	// refers to comes back as a list, and only the resolving happens here.
	$found_domains = array();
	$listed = DocumentText::parseWith('ScanUrlPageResources', $html);
	if ($listed['status'] !== DocumentText::OK && $listed['status'] !== DocumentText::EMPTY) {
		return LogicResult::error('Could not read the page. ' . (string)$listed['detail']);
	}
	$urls = json_decode((string)$listed['text'], true);
	foreach (is_array($urls) ? $urls : array() as $val) {
		if (is_string($val) && $val !== '') {
			add_url_to_domains($val, $page_scheme, $page_registrable, $found_domains);
		}
	}

	$all_domains  = array_keys($found_domains);
	$domains_found = count($all_domains);

	// Cap at 50
	$cap    = 50;
	$capped = ($domains_found > $cap);
	if ($capped) {
		$all_domains = array_slice($all_domains, 0, $cap);
	}
	$domains_checked = count($all_domains);

	if ($domains_checked === 0) {
		return LogicResult::render(array(
			'mode'            => 'url_scan',
			'scanned_url'     => $final_url,
			'page_domain'     => $page_host,
			'domains_found'   => 0,
			'domains_checked' => 0,
			'capped'          => false,
			'truncated'       => false,
			'results'         => array(),
			'message'         => 'No external domains found on this page.',
		));
	}

	// DNS server settings
	$dns_url = $settings->get_setting('dns_filtering_dns_internal_url');
	$api_key = $settings->get_setting('dns_filtering_dns_api_key');

	if (!$dns_url) {
		return LogicResult::error('DNS server not configured.');
	}

	$dns_headers = array();
	if ($api_key) {
		$dns_headers[] = 'X-API-Key: ' . $api_key;
	}

	// Category display names
	$category_names = array(
		'ads_small'    => 'Ads (Light)',
		'ads_medium'   => 'Ads (Medium)',
		'ads'          => 'Ads (Strict)',
		'malware'      => 'Malware',
		'ip_malware'   => 'Malware + IP Threats',
		'ai_malware'   => 'Malware + Phishing',
		'typo'         => 'Phishing & Typosquatting',
		'porn'         => 'Adult Content',
		'porn_strict'  => 'Adult Content (Strict)',
		'gambling'     => 'Gambling',
		'social'       => 'Social Media',
		'fakenews'     => 'Disinformation',
		'cryptominers' => 'Cryptomining',
		'dating'       => 'Dating',
		'drugs'        => 'Drugs',
		'games'        => 'Gaming',
		'ddns'         => 'Dynamic DNS',
		'dnsvpn'       => 'DNS/VPN Bypass',
	);

	// Check domains concurrently in batches of 5, with 30s total wall-clock limit
	$start_time = microtime(true);
	$max_time   = 30;
	$batch_size = 5;
	$truncated  = false;
	$results    = array();

	foreach (array_chunk($all_domains, $batch_size) as $batch) {
		if (microtime(true) - $start_time > $max_time) {
			$truncated = true;
			break;
		}

		$multi   = curl_multi_init();
		$handles = array();

		foreach ($batch as $domain) {
			$test_url = rtrim($dns_url, '/') . '/test?' . http_build_query(array(
				'uid'    => $resolver_uid,
				'domain' => $domain,
			));
			$ch = curl_init($test_url);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 10,
				CURLOPT_HTTPHEADER     => $dns_headers,
			));
			curl_multi_add_handle($multi, $ch);
			$handles[] = array('handle' => $ch, 'domain' => $domain);
		}

		$running = null;
		do {
			curl_multi_exec($multi, $running);
			if ($running) curl_multi_select($multi);
		} while ($running > 0);

		foreach ($handles as $item) {
			$response  = curl_multi_getcontent($item['handle']);
			$http_code = curl_getinfo($item['handle'], CURLINFO_HTTP_CODE);
			curl_multi_remove_handle($multi, $item['handle']);

			$entry = array('domain' => $item['domain']);

			if ($response === false || $http_code < 200 || $http_code >= 300) {
				$entry['result'] = 'ERROR';
				$entry['detail'] = 'DNS server did not respond.';
			} else {
				$data = json_decode($response, true);
				if (!$data) {
					$entry['result'] = 'ERROR';
					$entry['detail'] = 'Invalid response from DNS server.';
				} else {
					$entry['result'] = $data['result'];
					$entry['reason'] = isset($data['reason']) ? $data['reason'] : '';

					$reason = $entry['reason'];
					if ($reason === 'category_blocklist' && isset($data['category'])) {
						$cat = $data['category'];
						$entry['category'] = $cat;
						$entry['detail']   = 'Matched category: ' . (isset($category_names[$cat]) ? $category_names[$cat] : $cat);
					} elseif ($reason === 'custom_block_rule' && isset($data['matched_rule'])) {
						$entry['detail'] = 'Matched custom block rule: ' . $data['matched_rule'];
					} elseif ($reason === 'custom_allow_rule' && isset($data['matched_rule'])) {
						$entry['detail'] = 'Matched custom allow rule: ' . $data['matched_rule'];
					} elseif ($reason === 'safesearch_rewrite') {
						$entry['detail'] = 'SafeSearch is enabled. Domain is rewritten to enforce safe results.';
					} elseif ($reason === 'safeyoutube_rewrite') {
						$entry['detail'] = 'SafeYouTube is enabled. Domain is rewritten to restricted mode.';
					} elseif ($reason === 'not_blocked') {
						$entry['detail'] = 'Not matched by any filter or rule. Queries are forwarded to upstream DNS.';
					} elseif ($reason === 'unknown_device') {
						$entry['detail'] = 'Device not found by DNS server. It may not have synced yet.';
					} elseif ($reason === 'inactive_device') {
						$entry['detail'] = 'Device is deactivated.';
					} elseif ($reason === 'profile_not_found') {
						$entry['detail'] = 'Profile configuration error. The assigned profile was not found.';
					}
				}
			}

			$results[] = $entry;
		}

		curl_multi_close($multi);
	}

	return LogicResult::render(array(
		'mode'            => 'url_scan',
		'scanned_url'     => $final_url,
		'page_domain'     => $page_host,
		'domains_found'   => $domains_found,
		'domains_checked' => $domains_checked,
		'capped'          => $capped,
		'truncated'       => $truncated,
		'results'         => $results,
	));
}

function scan_url_logic_descriptor(): array {
	return [
		'auth' => ['min_user_permission' => 0],
		'description' => 'Fetch a page and test its external domains against a device\'s filter (device_id, url). Heavy: responses can take several seconds.',
		'mutates'     => false,
		'requires_session'        => true,
		'input'       => [
			'device_id' => ['type' => 'int',    'required' => false, 'label' => 'Device ID'],
			'url'       => ['type' => 'string', 'required' => false, 'label' => 'URL to scan'],
		],
	];
}

?>
