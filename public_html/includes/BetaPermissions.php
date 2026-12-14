<?php
/**
 * BetaPermissions — the two things a site's owner lets a management node keep
 * while Joinery is in beta (specs/implemented/beta_break_glass_root_access.md 4.2): the
 * emergency root access the install may have offered (beta_root_access), and
 * the existing log access (agent_log_access). One reader and one writer for
 * the setup wizard's Help from Joinery step and the Management Node page, so
 * the two never disagree.
 *
 * Emergency root access is one-way: once off, nothing here turns it back on.
 * The site's agent reports the answer on every poll; the management node's
 * operator who holds the password retires it.
 *
 * @version 1.4 - managed_by_getjoinery(): connected for management to getjoinery itself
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

	/**
	 * Is emergency root access the owner's to decide? The install offered it
	 * (install.sh site --beta-root-access), and the server is theirs: on a
	 * site we host the machine is ours, so there is nothing to permit.
	 */
	public static function root_access_offered(): bool {
		return (string)Globalvars::get_instance()->get_setting('beta_root_access_offered', true, true) === '1'
			&& !HostedPlanNotice::hostedHere();
	}

	/** Is emergency root access still allowed? On until the owner turns it off. */
	public static function root_access_on(): bool {
		return self::switch_on((string)Globalvars::get_instance()->get_setting('beta_root_access', true, true));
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
	 * Record the owner's answer on emergency root access. Off is permanent:
	 * asking for on after off is refused, and the refusal says so. Returns
	 * null when saved, or the refusal.
	 */
	public static function set_root_access(bool $on): ?string {
		if ($on) {
			if (!self::root_access_on()) {
				return 'Emergency root access was turned off, and that cannot be undone.';
			}
			return null;
		}
		Setting::put('beta_root_access', '0');
		return null;
	}

	/**
	 * Why this address cannot be asked to manage the site, or null when it can.
	 * The address is a management node's site address: https (http only for a
	 * private test network), a host and an optional port, nothing else.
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
			return 'The URL must start with https:// (or http:// for a private test network).';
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

	/** Is this site connected for management to getjoinery itself (its services_url), as opposed to nobody or another management node? */
	public static function managed_by_getjoinery(): bool {
		return (string)(self::join_state()['status'] ?? '') === 'connected'
			&& self::join_host() !== '' && self::join_host() === self::services_host();
	}

	/** Record the owner's answer on log access, as the Management Node page's switch does. */
	public static function set_log_access(bool $on): void {
		Setting::put('agent_log_access', $on ? '1' : '');
		Setting::put('agent_log_access_notice_seen', '1');
	}
}
