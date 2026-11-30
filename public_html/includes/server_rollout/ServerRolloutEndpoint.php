<?php
/**
 * ServerRolloutEndpoint - the calls a new server makes to the site rolling it
 * out (specs/server_rollouts.md D2).
 *
 * A server born from a rollout's first-boot script holds the run's id and a
 * one-time run token, sent in the X-Joinery-Rollout-Token header, never on a
 * URL. It calls:
 *
 *   GET  /api/v1/rollout/script?payload=<key>          the fixed script a server
 *        its owner brings runs (brought_server.sh), the same for everyone.
 *   POST /api/v1/rollout/hello                          a brought server calling
 *        with its code: noted and told to wait until its owner confirms it,
 *        then handed the payload's script (processHello).
 *   GET  /api/v1/rollout/bundle?run=<id>&sha256=<hex>  the run's own copy of
 *        the support bundle, when the payload asked for one. Served only to a
 *        run that is booting, provisioning or re-imaging, presenting its live token and naming the
 *        hash its script carries; the server checks the hash again.
 *   GET  /api/v1/rollout/agent?run=<id>&sha256=<hex>   the run's agent kit,
 *        under the same rules.
 *   GET  /api/v1/rollout/secret?run=<id>               the one value the
 *        payload sealed on the run (a first admin password), handed over once
 *        and erased, and only to a call from the server's own address.
 *   POST /api/v1/rollout/born                          the report:
 *        {"report": {"run_id", "public_ip", ...}, "signature": "..."}. Believed
 *        only when the token is live and unspent, the report names an address
 *        the provider gave the server and arrived from one, and the payload's
 *        own checks pass (ServerRolloutRunner::complete).
 *   POST /api/v1/rollout/failed                        {"run_id", "log"}: the
 *        script stopped; the end of its log is kept and the run fails. Under
 *        the token and address checks.
 *
 * Dispatched by apiv1.php before key authentication: the credential is the
 * run token, never an API key. Metered in its own bucket. Refusals are short
 * and alike: the token is readable on the server while it boots, so nothing
 * here teaches its holder which check failed beyond what its request shows.
 *
 * @version 1.4 - hello in its own rate-limit bucket; a script only for a payload that accepts a brought server
 *                (reviewer2 Y2, Y9)
 * @version 1.3 - a brought server (D4): GET script (the fixed script per payload) and POST hello (noted, confirmed,
 *                handed its script, its other address linked); a brought run's bundle and kit only to its
 *                confirmed address
 * @version 1.2 - a run in reimaging answers its server too (ServerRollout::REPORTING; reviewer2 N1)
 * @version 1.1 - report and failure bodies are read up to a cap; a log of up to FAILED_LOG_MAX is kept
 *                (reviewer2 W8)
 * @version 1.0
 */

class ServerRolloutEndpoint {

	const TOKEN_HEADER = 'X-Joinery-Rollout-Token';

	/** The channel's own rate-limit bucket: a server boots once, so this is small. */
	const RATE_LIMIT_REQUESTS = 300;
	const RATE_LIMIT_WINDOW   = 3600;
	/**
	 * hello's own bucket: a brought server asks every 10 seconds for up to two
	 * hours (360 an hour), which must never spend what its build then needs.
	 */
	const HELLO_RATE_LIMIT_REQUESTS = 600;

	/**
	 * The most of a failed script's log kept, in characters. A script sends
	 * no more than this (tail -c 16384); its body is read up to four times
	 * this, since JSON may double every newline and quote in it.
	 */
	const FAILED_LOG_MAX = 16384;
	/** The most of a report body read. */
	const REPORT_BODY_MAX = 262144;

	/**
	 * The HTTP shell. Always exits.
	 * @param string[] $url_segments the request path split on '/', ['api','v1','rollout',<endpoint>]
	 */
	public static function dispatchPreAuth(array $url_segments) {
		$endpoint = strtolower($url_segments[3] ?? '');
		$bucket = $endpoint === 'hello' ? 'api_rollout_hello' : 'api_rollout';
		register_shutdown_function(function () use ($endpoint, $bucket) {
			$code = http_response_code();
			$code = is_int($code) ? $code : 200;
			RequestLogger::log($bucket, substr(preg_replace('/[^a-z0-9_]/', '', $endpoint) ?: '(none)', 0, 40),
				$code < 400, ['status_code' => $code]);
		});
		if (!RequestLogger::check_rate_limit($bucket, $endpoint === 'hello' ? self::HELLO_RATE_LIMIT_REQUESTS : self::RATE_LIMIT_REQUESTS,
				self::RATE_LIMIT_WINDOW)) {
			api_error('Rollout channel rate limit exceeded.', 'RateLimitError', 429);
		}

		$token = self::headerValue(self::TOKEN_HEADER);
		$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? '');
		$remote = (string)SessionControl::get_client_ip(true);

		switch ($endpoint) {
			case 'script':
				if ($method !== 'GET') {
					api_error('Fetched with GET.', 'ActionError', 405);
				}
				$script = self::broughtScript((string)($_GET['payload'] ?? ''));
				if ($script === '') {
					api_error('No such payload.', 'ActionError', 404);
				}
				header('Content-Type: text/plain; charset=utf-8');
				header('Cache-Control: no-store');
				header('X-Content-Type-Options: nosniff');
				echo $script;
				exit;

			case 'hello':
				if ($method !== 'POST') {
					api_error('Posted.', 'ActionError', 405);
				}
				$raw = (string)file_get_contents('php://input', false, null, 0, 4097);
				$result = SystemBase::server_initiated_write(function () use ($raw, $remote) {
					return self::processHello($raw, $remote);
				});
				if ($result['status'] !== 200) {
					api_error($result['error'], 'AuthenticationError', $result['status']);
				}
				header('Cache-Control: no-store');
				api_success($result['data'], '');
				exit;

			case 'bundle':
			case 'agent':
				if ($method !== 'GET') {
					api_error('Fetched with GET.', 'ActionError', 405);
				}
				// No person is behind the channel: the run token is the authority.
				$result = SystemBase::server_initiated_write(function () use ($endpoint, $token, $remote) {
					return self::processFile($endpoint, (string)($_GET['run'] ?? ''), (string)($_GET['sha256'] ?? ''), $token, $remote);
				});
				if ($result['status'] !== 200) {
					api_error($result['error'], 'AuthenticationError', $result['status']);
				}
				self::streamFile($result['path']);
				exit;

			case 'secret':
				if ($method !== 'GET') {
					api_error('Fetched with GET.', 'ActionError', 405);
				}
				$result = SystemBase::server_initiated_write(function () use ($token, $remote) {
					return self::processSecret((string)($_GET['run'] ?? ''), $token, $remote);
				});
				if ($result['status'] !== 200) {
					api_error($result['error'], 'AuthenticationError', $result['status']);
				}
				header('Cache-Control: no-store');
				api_success(array('secret' => $result['secret']), 'Handed over.');
				exit;

			case 'born':
				if ($method !== 'POST') {
					api_error('The report is posted.', 'ActionError', 405);
				}
				$raw = (string)file_get_contents('php://input', false, null, 0, self::REPORT_BODY_MAX + 1);
				if (strlen($raw) > self::REPORT_BODY_MAX) {
					api_error('The report is too large.', 'ActionError', 413);
				}
				$result = SystemBase::server_initiated_write(function () use ($raw, $token, $remote) {
					return self::processBorn($raw, $token, $remote);
				});
				if ($result['status'] !== 200) {
					api_error($result['error'], 'AuthenticationError', $result['status']);
				}
				api_success($result['data'], 'Ready.');
				exit;

			case 'failed':
				if ($method !== 'POST') {
					api_error('The failure is posted.', 'ActionError', 405);
				}
				$raw = (string)file_get_contents('php://input', false, null, 0, self::FAILED_LOG_MAX * 4 + 4097);
				if (strlen($raw) > self::FAILED_LOG_MAX * 4 + 4096) {
					api_error('The failure report is too large; send the last ' . self::FAILED_LOG_MAX . ' bytes of the log.', 'ActionError', 413);
				}
				$result = SystemBase::server_initiated_write(function () use ($raw, $token, $remote) {
					return self::processFailed($raw, $token, $remote);
				});
				if ($result['status'] !== 200) {
					api_error($result['error'], 'AuthenticationError', $result['status']);
				}
				api_success(array(), 'Recorded.');
				exit;
		}
		api_error('Unknown rollout endpoint.', 'ActionError', 404);
	}

	/**
	 * The run a token names, when it is booting or provisioning and the token
	 * is its live, unspent token. Null otherwise - one answer for every reason.
	 */
	public static function runForToken(string $run_id, string $token): ?ServerRollout {
		if (!ctype_digit($run_id) || trim($token) === '') {
			return null;
		}
		try {
			$run = new ServerRollout(intval($run_id), TRUE);
		} catch (\Throwable $e) {
			return null;
		}
		if ($run->key === null || (string)$run->get('sro_delete_time') !== ''
				|| !in_array((string)$run->get('sro_status'), ServerRollout::REPORTING, true)) {
			return null;
		}
		return $run->runTokenMatches($token) ? $run : null;
	}

	/**
	 * The bundle or agent kit fetch: {status, path} or {status, error}. The
	 * hash named must be the run's recorded hash and the hash of the copy on
	 * disk, so a copy replaced under the run is refused rather than served.
	 */
	public static function processFile(string $which, string $run_id, string $sha256, string $token, string $remote = ''): array {
		$run = self::runForToken($run_id, $token);
		if ($run === null) {
			return array('status' => 403, 'error' => 'No live run for this token.');
		}
		// A brought server is believed only from the address its owner
		// confirmed; a made one's address is the provider's.
		if ((string)$run->get('sro_target') === 'brought' && !$run->cameFrom($remote)) {
			return array('status' => 403, 'error' => 'The call did not come from the server this run created.');
		}
		$bundle = ($which === 'bundle');
		$recorded = strtolower(trim((string)$run->get($bundle ? 'sro_bundle_sha256' : 'sro_agent_sha256')));
		$path = $bundle ? $run->bundlePath() : $run->agentKitPath();
		$sha256 = strtolower(trim($sha256));
		if ($sha256 === '' || $recorded === '' || !hash_equals($recorded, $sha256) || !is_file($path)
				|| !hash_equals($recorded, (string)hash_file('sha256', $path))) {
			return array('status' => 409, 'error' => 'That is not the file this run was created against.');
		}
		return array('status' => 200, 'path' => $path);
	}

	/** The one-time value: {status, secret} or {status, error}. */
	public static function processSecret(string $run_id, string $token, string $remote): array {
		$run = self::runForToken($run_id, $token);
		if ($run === null) {
			return array('status' => 403, 'error' => 'No live run for this token.');
		}
		if (!$run->cameFrom($remote)) {
			error_log('ServerRolloutEndpoint: run ' . $run->key . ' secret refused - from ' . $remote);
			return array('status' => 403, 'error' => 'The call did not come from the server this run created.');
		}
		$secret = $run->takeSecret();
		if ($secret === null) {
			return array('status' => 410, 'error' => 'Nothing is waiting to be handed over.');
		}
		return array('status' => 200, 'secret' => $secret);
	}

	/**
	 * The report, as a pure decision, so a test can drive it without an HTTP
	 * request. $remote is the address it arrived from.
	 * @return array{status:int, error?:string, data?:array}
	 */
	public static function processBorn(string $raw_body, string $token, string $remote): array {
		$body = json_decode($raw_body, true);
		if (!is_array($body) || !isset($body['report']) || !is_array($body['report'])) {
			return array('status' => 400, 'error' => 'Malformed report.');
		}
		$report = $body['report'];
		$run = self::runForToken((string)($report['run_id'] ?? ''), $token);
		if ($run === null) {
			return array('status' => 403, 'error' => 'No live run for this token.');
		}
		// The report must NAME an address the provider gave the server and
		// ARRIVE from one: the token alone is not enough to be believed.
		$claimed = trim((string)($report['public_ip'] ?? ''));
		if ($claimed === '' || !$run->cameFrom($claimed) || !$run->cameFrom($remote)) {
			error_log('ServerRolloutEndpoint: run ' . $run->key . ' report refused - address mismatch (server '
				. implode(' / ', $run->addresses()) . ', report ' . $claimed . ', from ' . $remote . ')');
			return array('status' => 403, 'error' => 'The report did not come from the server this run created.');
		}
		try {
			(new ServerRolloutRunner())->complete($run, $report, (string)($body['signature'] ?? ''));
		} catch (RolloutRefused $e) {
			error_log('ServerRolloutEndpoint: run ' . $run->key . ' report refused - ' . $e->getMessage());
			return array('status' => 409, 'error' => $e->getMessage());
		}
		return array('status' => 200, 'data' => array('run_id' => intval($run->key), 'status' => 'done'));
	}

	/** The script's failure: the end of its log is kept and the run fails. */
	public static function processFailed(string $raw_body, string $token, string $remote): array {
		$body = json_decode($raw_body, true);
		if (!is_array($body)) {
			return array('status' => 400, 'error' => 'Malformed failure report.');
		}
		$run = self::runForToken((string)($body['run_id'] ?? ''), $token);
		if ($run === null) {
			return array('status' => 403, 'error' => 'No live run for this token.');
		}
		if (!$run->cameFrom($remote)) {
			return array('status' => 403, 'error' => 'The call did not come from the server this run created.');
		}
		(new ServerRolloutRunner())->reportFailed($run, (string)($body['log'] ?? ''));
		return array('status' => 200);
	}

	/**
	 * The fixed script a brought server runs for $payload (D4): this site's
	 * address, the payload and its notice written in, nothing of any run.
	 * With $code, the copy for a provider's startup box. '' for no payload.
	 */
	public static function broughtScript(string $payload, string $code = ''): string {
		if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $payload) || !RolloutPayloadRegistry::known($payload)) {
			return '';
		}
		// Only a payload that says it can go on a brought server has a script.
		$candidate = RolloutPayloadRegistry::get($payload);
		if (!method_exists($candidate, 'acceptsBroughtServer') || !$candidate->acceptsBroughtServer()) {
			return '';
		}
		$plane = rtrim((string)LibraryFunctions::get_absolute_url(), '/');
		$template = (string)@file_get_contents(PathHelper::getIncludePath('includes/server_rollout/brought_server.sh'));
		if ($template === '' || stripos($plane, 'https://') !== 0 || preg_match('/["$`\\\\\s]/', $plane)) {
			return '';
		}
		$instance = RolloutPayloadRegistry::get($payload);
		$notice = trim(str_replace("\r", '', $instance->beforeCommandNotice()));
		$notice = $notice !== '' ? wordwrap($notice, 78) : 'This server becomes this site\'s ' . $instance::label() . '.';
		// The notice sits in a quoted heredoc: a line that would end it is refused.
		if (preg_match('/^NOTICE_END$/m', $notice)) {
			return '';
		}
		if ($code !== '' && ServerRollout::parseCode($code) === null) {
			return '';
		}
		return strtr($template, array(
			'__PLANE__'   => $plane,
			'__PAYLOAD__' => $payload,
			'__NOTICE__'  => $notice,
			'"__CODE__"'  => '"' . ($code !== '' ? $code : '__CODE__') . '"',
		));
	}

	/**
	 * A brought server calling with its code (D4): {code, match[, link]}.
	 * Until its owner confirms it, it is noted (address and the short code it
	 * shows) and told to wait. Once confirmed, a call from the confirmed
	 * address is handed the payload's script and a value for linking the
	 * server's other address; that value, from the other family, links it.
	 *
	 * @return array{status:int, error?:string, data?:array}
	 */
	public static function processHello(string $raw_body, string $remote): array {
		$body = json_decode($raw_body, true);
		$parsed = is_array($body) ? ServerRollout::parseCode((string)($body['code'] ?? '')) : null;
		if ($parsed === null || trim($remote) === '') {
			return array('status' => 400, 'error' => 'Malformed hello.');
		}
		try {
			$run = new ServerRollout(intval($parsed[0]), TRUE);
		} catch (\Throwable $e) {
			$run = null;
		}
		if ($run === null || !$run->key || (string)$run->get('sro_target') !== 'brought'
				|| (string)$run->get('sro_delete_time') !== ''
				|| !in_array((string)$run->get('sro_status'), array('waiting', 'confirming', 'provisioning'), true)
				|| !$run->runTokenMatches($parsed[1])) {
			return array('status' => 403, 'error' => 'That code is not live. Show a new command on the page.');
		}
		$match = strtoupper(trim((string)($body['match'] ?? '')));
		if (!preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{2}$/', $match)) {
			$match = '';
		}
		$status = (string)$run->get('sro_status');
		if ($status !== 'provisioning') {
			$run->noteSeen($remote, $match);
			$run->save();
			if ($status === 'waiting') {
				$run->moveStatus('waiting', 'confirming');
			}
			return array('status' => 200, 'data' => array('state' => 'waiting'));
		}
		if ($run->cameFrom($remote)) {
			try {
				$script = (new ServerRolloutRunner())->broughtScript($run);
			} catch (\Throwable $e) {
				return array('status' => 500, 'error' => 'The site could not prepare this server\'s setup: ' . $e->getMessage());
			}
			return array('status' => 200, 'data' => array('state' => 'go', 'script' => $script,
				'link' => (string)$run->get('sro_link_value'), 'address' => $remote));
		}
		// The confirmed server's other address family, presenting the value it
		// was handed over the confirmed one.
		$link = (string)($body['link'] ?? '');
		$v6 = strpos($remote, ':') !== false;
		$column = $v6 ? 'sro_instance_ipv6' : 'sro_instance_ip';
		if ($link !== '' && (string)$run->get('sro_link_value') !== ''
				&& hash_equals((string)$run->get('sro_link_value'), $link) && trim((string)$run->get($column)) === '') {
			$run->set($column, $remote);
			$run->save();
			return array('status' => 200, 'data' => array('state' => 'linked'));
		}
		return array('status' => 200, 'data' => array('state' => 'waiting'));
	}

	private static function headerValue(string $name): string {
		$key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
		if (isset($_SERVER[$key])) {
			return (string)$_SERVER[$key];
		}
		foreach (function_exists('getallheaders') ? getallheaders() : array() as $h => $v) {
			if (strcasecmp($h, $name) === 0) {
				return (string)$v;
			}
		}
		return '';
	}

	private static function streamFile(string $path): void {
		header('Content-Type: application/gzip');
		header('Content-Length: ' . filesize($path));
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		readfile($path);
	}
}
