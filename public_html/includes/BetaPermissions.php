<?php
/**
 * BetaPermissions — what a site's owner lets a management node do: read the
 * site's logs (agent_log_access), and manage the site at all (the join
 * request). One reader and one writer for the setup wizard's Help from
 * Joinery step and the Management Node page, so the two never disagree.
 *
 * @version 1.6 - a management node is asked over https; over http only at a private IP address
 * @version 1.5 - manager_name(): what the management node that manages this site is called on its pages
 * @version 1.4 - emergency root access is gone: no management node keeps a root password
 *                (specs/remove_emergency_root_access.md)
 * @version 1.3 - join_url_refusal() and ask_to_join(): the one writer of a join request (which also records
 *                manager_backups = none: backups are the bundle), shared by the
 *                Management Node page and the setup wizard's Help from getjoinery step; join_status(),
 *                join_host() and services_host() say which management node the site is joined to
 *                (specs/wizard_help_from_getjoinery.md)
 * @version 1.2 - emergency root access is not offered on a site we host: the server is ours (walkthrough 40)
 * @version 1.1 - connected(): whether a management node manages this site, for the step's log-access line
 * @version 1.0
 */
class BetaPermissions {

	/**
	 * A stored on/off value read with the spellings the agent reads it with
	 * (primitives.SettingOn), so the page and the machine agree.
	 */
	public static function switch_on(string $value): bool {
		return in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
	}

	/** Is this site connected to a management node? The agent's own report (agent_join_state). */
	public static function connected(): bool {
		$state = json_decode((string)Globalvars::get_instance()->get_setting('agent_join_state', true, true), true);
		return is_array($state) && (string)($state['status'] ?? '') === 'connected';
	}

	/** May a connected management node read this site's logs (agent_log_access)? */
	public static function log_access_on(): bool {
		return self::switch_on((string)Globalvars::get_instance()->get_setting('agent_log_access', true, true));
	}

	/**
	 * Why this address cannot be asked to manage the site, or null when it can.
	 * The address is a management node's site address: https (http only for a
	 * private IP address, a test network's), a host and an optional port, nothing
	 * else. The agent holds an ask to the same rule (joinAddressRefusal()).
	 */
	public static function join_url_refusal(string $url): ?string {
		if ($url === '') {
			return 'Enter the management node\'s URL.';
		}
		if (strlen($url) > 255) {
			return 'That URL is longer than the 255-character limit.';
		}
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return 'That is not a full URL. Enter it as https://example.com';
		}
		if (!in_array(strtolower($parts['scheme']), ['https', 'http'], true)) {
			return 'The URL must start with https://.';
		}
		// What a management node answers runs as root on this machine, so the
		// connection has to say who is speaking. A name is not enough for http:
		// whoever sits on the path also answers for the name.
		$host = trim($parts['host'], '[]');
		if (strtolower($parts['scheme']) === 'http' && strtolower($host) !== 'localhost'
				&& (filter_var($host, FILTER_VALIDATE_IP) === false || IpAddress::isPublic($host))) {
			return 'The URL must start with https://. Over http anybody on the way could answer in the management node\'s place; '
				. 'http is accepted only for a private IP address on a test network.';
		}
		if (!empty($parts['path']) && rtrim($parts['path'], '/') !== '') {
			return 'Enter just the management node\'s address, without a path — the agent knows where to knock.';
		}
		if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
			return 'Enter just the management node\'s address — no query, fragment, or credentials.';
		}
		return null;
	}

	/**
	 * Ask this machine's agent to join a management node: the web tier records
	 * only the address (agent_join_request), and the root agent makes its own
	 * key, files the join and reports in agent_join_state. A fresh ask
	 * supersedes whatever an earlier attempt reported. Returns null when
	 * recorded, or the refusal.
	 */
	public static function ask_to_join(string $url): ?string {
		$url = trim($url);
		$refusal = self::join_url_refusal($url);
		if ($refusal !== null) {
			return $refusal;
		}
		Setting::put('agent_join_request', json_encode([
			'url'            => rtrim($url, '/'),
			'requested_time' => gmdate('Y-m-d H:i:s'),
		]));
		Setting::put('agent_join_state', '');
		// A site that asks to be managed from its own page is a server its
		// owner adds: managed for free, backed up by the management node only
		// with the email and backups bundle (specs/wizard_help_from_getjoinery.md
		// Q6). Until that shows (ManagementNodeStatus::backs_up_this_site():
		// a manager backup landed here, or a backups service rented), the
		// Backups step and page keep offering where backups go.
		Setting::put('manager_backups', 'none');
		return null;
	}

	/** The agent's own report on joining (agent_join_state), or an empty array. */
	public static function join_state(): array {
		$state = json_decode((string)Globalvars::get_instance()->get_setting('agent_join_state', true, true), true);
		return is_array($state) ? $state : array();
	}

	/** The join this site asked for (agent_join_request), or an empty array. */
	public static function join_request(): array {
		$request = json_decode((string)Globalvars::get_instance()->get_setting('agent_join_request', true, true), true);
		return is_array($request) ? $request : array();
	}

	/** The lower-cased host of the management node the site is joined to or asked to join, or ''. */
	public static function join_host(): string {
		$state = self::join_state();
		$url = (string)($state['url'] ?? (self::join_request()['url'] ?? ''));
		return strtolower((string)parse_url($url, PHP_URL_HOST));
	}

	/** getjoinery's host as this site knows it (services_url), lower-cased, or ''. */
	public static function services_host(): string {
		return strtolower((string)parse_url(trim((string)Globalvars::get_instance()->get_setting('services_url')), PHP_URL_HOST));
	}

	/**
	 * The management node that manages this site, as its pages name it: the one
	 * its agent is connected to; else the one its hosting plan came from
	 * (hosted_plan_manage_url), the one it asked to join, or the one it rents
	 * from. getjoinery.com reads "getjoinery"; any other is its host.
	 */
	public static function manager_name(): string {
		$plan_host = strtolower((string)parse_url(trim((string)Globalvars::get_instance()->get_setting('hosted_plan_manage_url', false, true)), PHP_URL_HOST));
		$hosts = array(self::connected() ? self::join_host() : '', $plan_host, self::join_host(), self::services_host());
		$host = (string)(array_values(array_filter($hosts, 'strlen'))[0] ?? '');
		return in_array($host, array('', 'getjoinery.com', 'www.getjoinery.com'), true) ? 'getjoinery' : $host;
	}

	/** Record the owner's answer on log access, as the Management Node page's switch does. */
	public static function set_log_access(bool $on): void {
		Setting::put('agent_log_access', $on ? '1' : '');
		Setting::put('agent_log_access_notice_seen', '1');
	}
}
