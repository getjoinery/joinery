<?php
/**
 * NodeHealthProbe — ask a machine about itself from outside, over no shell.
 *
 * Some machines this plane manages will never carry a Joinery agent and host no
 * Joinery site: the ScrollDaddy DNS servers and the mail relay. Until now the
 * only way to learn anything about them was to SSH in and run df, free and
 * uptime, which stopped working when SSH was removed from the agent.
 *
 * The replacement is not another way to run commands on them. It is to read what
 * they already publish. The DNS boxes run a Go service of ours that answers
 * /health; that service reports the machine's own disk and memory alongside its
 * service facts (internal/machine/facts.go in the dns_filtering plugin's
 * provisioning/dns-server), so a plain HTTP GET answers everything the SSH steps used to. The mail relay
 * publishes the same document: it dials its own Postfix and answers 200 or 503.
 *
 * Two callers, one implementation, deliberately: the uptime task decides up or
 * down from a probe, and check_status folds the same probe's figures onto the
 * node. They used to be separate code and could disagree about whether a
 * machine was reachable.
 *
 * @version 1.9 - a DNS server's version, its updates, its old blocklists and since when a site has not answered
 *                (SERVICE_WORDS), each held to its shape as it is read; last_said(), what a service said in its
 *                last answer (specs/dns_servers_update_themselves.md WP4)
 * @version 1.8 - a node named by an IPv6 address is dialled on its port, and pinned to itself behind a shared name
 * @version 1.7 - every result says whether the machine answered at all ('answered'): an HTTP status, locked
 *                or up did; a refused, timed-out or unreachable connection did not
 * @version 1.6 - a probe's job keeps its times and its failure in the columns the job has (mjb_started_time,
 *                mjb_completed_time, mjb_error_message): the names it set were none of them, so each was
 *                dropped and a failed probe's job said nothing about why
 * @version 1.5 - a 503 with X-Joinery-Locked is locked, not down: an encrypted data root waiting for its key
 *                (specs/hosted_data_promise_disk_encryption.md D2b)
 * @version 1.4 - comments: a relay answers /health (relay 3.7); tcp_port is for a service with no
 *                 health document
 * @version 1.3 - SERVICE_KEYS no longer carries db_connected: every DNS server reads its sites over
 *                 HTTPS and reports source_ok (specs/dns_resolvers_read_over_https.md WP7)
 * @version 1.2 - SERVICE_KEYS carries source_ok (a 2.0 DNS server's snapshot sources)
 * @version 1.1 - MACHINE_KEYS carries swap_total_mb and swap_used_mb
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/NodeMonitorHealth.php'));

class NodeHealthProbe {

	const TIMEOUT_SECONDS = 10;

	/** Transport name stamped onto every figure this class measures. */
	const TRANSPORT = 'probe';

	/**
	 * A health body is a small JSON document. The cap exists because the same
	 * probe can be pointed at a node's ordinary site URL, where the body is a
	 * web page and reading it would be pointless as well as large.
	 */
	const MAX_BODY_BYTES = 65536;

	/**
	 * Keys a service may publish about ITSELF. For a DNS server, source_ok says
	 * every Joinery site it filters for answered its snapshot request lately,
	 * and status is ok, stale (filtering from its cached copy) or degraded
	 * (passthrough, the only case it answers 503).
	 */
	const SERVICE_KEYS = ['status', 'source_ok', 'uptime_seconds', 'last_reload'];

	/**
	 * More a service may say about itself, each with the shape it must have. It
	 * is the machine's own word, shown on pages and in incidents, so a value of
	 * any other shape is not kept.
	 *
	 * A DNS server says all of these: its program's version; how many blocklist
	 * categories it blocks from an old list, and their names; since when a site
	 * has not answered; and its updater's last look (dns_server_update.sh): how
	 * it went and why, since when, when it looked, the dns_filtering package it
	 * runs, the one it had to put back, and its Caddy's version. A field that
	 * has nothing to say is left out of the answer: read them with last_said().
	 */
	const SERVICE_WORDS = [
		'version'                => self::SHAPE_VERSION,
		'blocklists_stale'       => '/^\d{1,4}$/',
		'blocklists_stale_names' => '/^[A-Za-z0-9 ,._-]{1,300}$/',
		'source_down_since'      => self::SHAPE_TIME,
		'update_state'           => '/^(current|waiting|held|not_ready|refused|rolled_back|cannot_look|swapping)$/',
		'update_reason'          => '/^[a-z_]{1,40}$/',
		'update_since'           => self::SHAPE_TIME,
		'update_checked'         => self::SHAPE_TIME,
		'update_package'         => self::SHAPE_VERSION,
		'update_tried'           => self::SHAPE_VERSION,
		'caddy_version'          => self::SHAPE_VERSION,
	];
	const SHAPE_VERSION = '/^\d{1,5}(\.\d{1,6}){1,3}$/';
	const SHAPE_TIME    = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/';

	/**
	 * Keys a service may publish about the MACHINE it runs on.
	 *
	 * This list is a contract with two Go implementations that produce it:
	 * primitives/observe_check_status.go in joinery-agent, and
	 * internal/machine/facts.go in the DNS program (plugins/dns_filtering/
	 * provisioning/dns-server). Both emit these names in
	 * these formats so the fold below does not care which one answered. Renaming
	 * one here does not show up as a wrong figure; it shows up as a fact that
	 * quietly stops being reported, which is why the Go side asserts the names
	 * in its own tests too.
	 */
	const MACHINE_KEYS = [
		'disk_usage_percent', 'disk_total', 'disk_used', 'disk_available',
		'memory_total_mb', 'memory_free_mb', 'memory_used_mb',
		'swap_total_mb', 'swap_used_mb',
	];

	/**
	 * Can this node only be reached by probing?
	 *
	 * True when neither of the two transports that can hold a conversation with
	 * the node is available. It deliberately asks has_api_creds rather than
	 * has_api: this answers "is a probe the right instrument", and a node whose
	 * API is configured but momentarily failing its health check is still an API
	 * node with a problem, not a probe node.
	 */
	public static function is_probe_only($node) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobCommandBuilder.php'));
		if (JobCommandBuilder::has_primitive($node, 'check_status')) { return false; }
		if (JobCommandBuilder::has_api_creds($node) && !$node->get('mgn_skip_joinery_checks')) { return false; }
		return self::has_target($node);
	}

	/** Is there anything to probe — a URL or a host and port? */
	public static function has_target($node) {
		$described = NodeMonitorHealth::describe_target($node);
		return ($described['problem'] ?? '') === '';
	}

	/**
	 * Run the node's configured probe.
	 *
	 * @return array{
	 *   ok:bool, unresolvable:bool, host:string, detail:string,
	 *   message:?string, measured:array, elapsed_ms:int
	 * }
	 *   `measured` holds only figures actually read this time. A fact the probe
	 *   could not take is absent, never zero: a node reporting 0% disk used
	 *   because the reading failed reads as the healthiest box in the fleet.
	 */
	public static function run($node, $timeout = self::TIMEOUT_SECONDS) {
		$type = NodeMonitorHealth::effective_check_type($node);
		if ($type === 'tcp_port') {
			return self::tcp($node, $timeout);
		}
		return self::http($node, $timeout);
	}

	/**
	 * TCP reachability, for a service with no health document. A relay older
	 * than 3.7 is watched this way on 25 until its update; a newer one answers
	 * /health instead, because no machine of ours dials port 25.
	 *
	 * A refused or timed-out connection is down. The one inconclusive case is a
	 * host given as a name this machine cannot resolve: nothing was ever
	 * dialled, so there is no result to report about the node.
	 */
	public static function tcp($node, $timeout = self::TIMEOUT_SECONDS) {
		$host = trim((string)$node->get('mgn_host'));
		$port = (int)$node->get('mgn_uptime_tcp_port');

		$errno  = 0;
		$errstr = '';
		$started = microtime(true);
		$sock = @fsockopen(IpAddress::inUrl($host), $port, $errno, $errstr, $timeout);
		$elapsed = (int)round((microtime(true) - $started) * 1000);

		if ($sock === false) {
			$detail = trim($errstr) !== '' ? $errstr : ('error ' . $errno);
			return self::result(false, $host, $detail,
				sprintf('TCP %s:%d unreachable (%s)', IpAddress::inUrl($host), $port, $detail),
				[], $elapsed,
				// fsockopen reports a DNS failure only in the message text, and
				// with errno 0 — so classify on the message alone.
				NodeMonitorHealth::is_name_resolution_failure(0, $detail));
		}
		fclose($sock);

		return self::result(true, $host, '', null,
			['port_reachable' => $port, 'probe_latency_ms' => $elapsed], $elapsed, false);
	}

	/**
	 * HTTP reachability, and whatever the endpoint says about itself.
	 *
	 * The body is read ONLY when the node has an explicit health check URL. A
	 * node without one is probed at its site root, where the body is a web page
	 * that has nothing to tell us and may be large. That is the whole rule; it
	 * keeps this method's cost identical to the HEAD it replaces everywhere
	 * except the handful of nodes that publish a health document.
	 */
	public static function http($node, $timeout = self::TIMEOUT_SECONDS) {
		$health_url = trim((string)$node->get('mgn_health_check_url'));
		$read_body  = ($health_url !== '');
		if (!$read_body) {
			$health_url = rtrim((string)$node->get('mgn_site_url'), '/') . '/';
		}

		$ch = curl_init($health_url);
		$opts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_NOBODY         => !$read_body,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_SSL_VERIFYPEER => $node->get('mgn_tls_insecure') ? false : true,
			CURLOPT_SSL_VERIFYHOST => $node->get('mgn_tls_insecure') ? 0 : 2,
		];

		if ($read_body) {
			$opts[CURLOPT_MAXFILESIZE_LARGE] = SameSiteFetch::MAX_BYTES;
		}

		// Pin the request to THIS node's own IP while preserving SNI/Host, so a node
		// behind a shared or round-robin hostname (e.g. dual-A-record DNS servers) is
		// checked as itself rather than whichever A record DNS happens to return.
		// Only when directly exposed: pinning a Cloudflare-fronted node to its origin
		// IP bypasses the edge and hits the Apache default-vhost fallback cert, which
		// fails SNI/cert validation for the site's hostname (false "down").
		$node_ip  = trim((string)$node->get('mgn_host'));
		$parts    = parse_url($health_url);
		$url_host = $parts['host'] ?? '';
		$url_port = $parts['port'] ?? ((($parts['scheme'] ?? 'https') === 'https') ? 443 : 80);
		if ($url_host !== '' && $node_ip !== '' && $url_host !== $node_ip
				&& filter_var($node_ip, FILTER_VALIDATE_IP) && !filter_var($url_host, FILTER_VALIDATE_IP)) {
			try {
				$public_ips = IpAddress::family($node_ip) === 6 ? DnsResolver::getAaaa($url_host) : DnsResolver::getA($url_host);
				if (IpAddress::in($node_ip, $public_ips)) {
					$opts[CURLOPT_RESOLVE] = ["{$url_host}:{$url_port}:" . IpAddress::inUrl($node_ip)];
				}
			} catch (DnsLookupException $e) {
				// transient resolver failure: fall back to unpinned
			}
		}

		// A machine whose encrypted data root is locked answers every request
		// itself, 503 with X-Joinery-Locked (specs/hosted_data_promise_disk_encryption.md
		// D2b): a state of its own, not up and not down.
		$locked = false;
		$opts[CURLOPT_HEADERFUNCTION] = function ($ch, $line) use (&$locked) {
			if (preg_match('/^X-Joinery-Locked:\s*1\s*$/i', trim($line))) {
				$locked = true;
			}
			return strlen($line);
		};
		curl_setopt_array($ch, $opts);
		$started = microtime(true);
		$body    = SameSiteFetch::exec($ch, 5);
		$elapsed = (int)round((microtime(true) - $started) * 1000);
		$errno   = curl_errno($ch);
		$errmsg  = curl_error($ch);
		$status  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

		$target = $url_host !== '' ? $url_host : $health_url;

		if ($errno) {
			$detail = $errmsg ?: ('curl errno ' . $errno);
			return self::result(false, $target, $detail, $detail, [], $elapsed,
				NodeMonitorHealth::is_name_resolution_failure($errno, $detail));
		}
		if ($status === 503 && $locked) {
			return self::result(false, $target, 'locked', 'locked: its data root is waiting for its key', [], $elapsed, false, true);
		}
		if ($status < 200 || $status >= 400) {
			return self::result(false, $target, 'HTTP ' . $status, 'HTTP ' . $status, [], $elapsed, false, false, true);
		}

		$measured = ['probe_latency_ms' => $elapsed, 'probe_http_status' => $status];
		if ($read_body && is_string($body)) {
			$measured += self::facts_from_body($body);
		}
		return self::result(true, $target, '', null, $measured, $elapsed, false);
	}

	/**
	 * Pull the recognised facts out of a health document.
	 *
	 * Anything not on the lists is ignored rather than folded. A health
	 * endpoint is free to publish whatever it likes for its own operators; this
	 * plane stores the keys it knows how to display and date, and an unknown key
	 * arriving in the blob would age there for thirty days as furniture nobody
	 * can read.
	 */
	public static function facts_from_body($body) {
		if (strlen($body) > self::MAX_BODY_BYTES) {
			return [];
		}
		$decoded = json_decode($body, true);
		if (!is_array($decoded)) {
			return [];
		}

		$measured = [];
		foreach (array_merge(self::SERVICE_KEYS, self::MACHINE_KEYS) as $key) {
			if (array_key_exists($key, $decoded) && !is_array($decoded[$key])) {
				$measured[$key] = $decoded[$key];
			}
		}
		foreach (self::SERVICE_WORDS as $key => $shape) {
			$value = $decoded[$key] ?? null;
			if ((is_string($value) || is_int($value)) && preg_match($shape . 'D', (string)$value) === 1) {
				$measured[$key] = $value;
			}
		}

		// The service's own uptime is not the machine's, and the status blob's
		// `uptime` is a machine figure everywhere else in the fleet. Keeping the
		// service reading under its own name stops a restarted daemon from
		// reading as a rebooted box.
		if (array_key_exists('uptime_seconds', $measured)) {
			$measured['service_uptime_seconds'] = $measured['uptime_seconds'];
			unset($measured['uptime_seconds']);
		}
		if (array_key_exists('version', $measured)) {
			$measured['service_version'] = $measured['version'];
			unset($measured['version']);
		}
		return $measured;
	}

	/**
	 * What the service said about itself in its last answer, with 'said_at' (UTC
	 * 'Y-m-d H:i:s'), or null when it never answered a probe.
	 *
	 * The status blob keeps a key for weeks after a machine last said it
	 * (fold_status_data()), because most readings are not in every answer. A
	 * health document is whole every time: what it said last time and does not
	 * say now is over. So only the keys measured with the last 'status' count.
	 *
	 * @param string|array|null $status_data mgn_last_status_data
	 */
	public static function last_said($status_data): ?array {
		if (is_string($status_data)) {
			$status_data = json_decode($status_data, true);
		}
		if (!is_array($status_data)) {
			return null;
		}
		$meta = JobResultProcessor::status_meta($status_data);
		$at   = $meta['status']['m'] ?? null;
		if (!is_string($at) || ($meta['status']['t'] ?? '') !== self::TRANSPORT) {
			return null;
		}
		$said = ['said_at' => $at];
		foreach (array_merge(self::SERVICE_KEYS, array_keys(self::SERVICE_WORDS), ['service_uptime_seconds', 'service_version']) as $key) {
			if (array_key_exists($key, $status_data) && ($meta[$key]['m'] ?? null) === $at) {
				$said[$key] = $status_data[$key];
			}
		}
		return $said;
	}

	/**
	 * Probe the node, fold what it said onto the node record, and file the
	 * completed job that says it happened.
	 *
	 * There is no queue and no worker here. The probe is one HTTP GET or one TCP
	 * connect, so it finishes inside the request that asked for it and the row is
	 * written already complete — a record of work done, not a request for work.
	 * It is created in a terminal state, so no claim query can ever see it.
	 */
	public static function run_and_record($node, $created_by = null) {
		require_once(PathHelper::getIncludePath('plugins/server_manager/includes/JobResultProcessor.php'));
		require_once(PathHelper::getIncludePath('plugins/server_manager/data/management_jobs_class.php'));

		$result = self::run($node);
		$now    = gmdate('Y-m-d H:i:s');

		if (!empty($result['measured'])) {
			$node->set('mgn_last_status_data', json_encode(JobResultProcessor::fold_status_data(
				$node->get('mgn_last_status_data'), $result['measured'], self::TRANSPORT, $now)));
			$node->set('mgn_last_status_check', $now);
			$node->save();
		}

		$job = new ManagementJob(NULL);
		$job->set('mjb_mgn_managed_node_id', $node->key);
		$job->set('mjb_job_type', 'check_status');
		$job->set('mjb_status', $result['ok'] ? 'completed' : 'failed');
		$job->set('mjb_commands', json_encode(['probe' => 'check_status', 'steps' => []]));
		$job->set('mjb_total_steps', 1);
		$job->set('mjb_current_step', 1);
		$job->set('mjb_created_by', $created_by);
		$job->set('mjb_output', self::transcript($node, $result));
		$job->set('mjb_started_time', $now);
		$job->set('mjb_completed_time', $now);
		if (!$result['ok']) {
			$job->set('mjb_error_message', $result['message'] ?: 'The node did not answer.');
		}
		$job->save();
		return $job;
	}

	/**
	 * What the operator reads on the job page. Same shape as a step transcript,
	 * because it lands on the same page as one.
	 */
	private static function transcript($node, array $result) {
		$type  = NodeMonitorHealth::effective_check_type($node);
		$lines = [];
		$lines[] = "=== [Step 1/1] Probe {$type} ===";
		$lines[] = 'Target: ' . $result['host'];

		if ($result['unresolvable']) {
			$lines[] = '[INCONCLUSIVE: this management node could not resolve the address, so the probe';
			$lines[] = ' never left here and proves nothing about the node.]';
			$lines[] = 'Detail: ' . $result['detail'];
			return implode("\n", $lines) . "\n";
		}
		if (!$result['ok']) {
			$lines[] = '[FAILED: ' . ($result['message'] ?: 'no answer') . ']';
			return implode("\n", $lines) . "\n";
		}

		$lines[] = 'Answered in ' . $result['elapsed_ms'] . 'ms';
		if (empty($result['measured'])) {
			$lines[] = 'Reachable. This node publishes no health document, so nothing else was read.';
			return implode("\n", $lines) . "\n";
		}
		foreach ($result['measured'] as $key => $value) {
			if (is_bool($value)) { $value = $value ? 'true' : 'false'; }
			$lines[] = '  ' . $key . ': ' . $value;
		}
		return implode("\n", $lines) . "\n";
	}

	private static function result($ok, $host, $detail, $message, array $measured, $elapsed, $unresolvable, $locked = false, $answered = null) {
		return [
			'ok'           => (bool)$ok,
			// The machine answered at all: up, locked, or an HTTP status. A
			// connection refused, timed out or never made did not.
			'answered'     => $answered === null ? ((bool)$ok || (bool)$locked) : (bool)$answered,
			'unresolvable' => (bool)$unresolvable,
			'locked'       => (bool)$locked,
			'host'         => (string)$host,
			'detail'       => (string)$detail,
			'message'      => $message,
			'measured'     => $measured,
			'elapsed_ms'   => (int)$elapsed,
		];
	}
}
