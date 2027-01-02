<?php
/**
 * ApiAuth
 *
 * The single home for the REST API's security boundary — both axes of "who are
 * you and what may you do," plus the credential-lifecycle decisions the
 * /auth/* endpoints delegate here.
 *
 *   authenticate()      — resolve + validate the request's credential and load
 *                         its user, returning the authenticated principal (or
 *                         exiting 4xx). Two credential kinds: API key headers
 *                         (primary — always win when present), or a logged-in
 *                         web session cookie + X-Joinery-Csrf header (the
 *                         browser-session credential, letting page JS call the
 *                         same /api/v1 actions apps use). A browser-session
 *                         principal has api_entry === null and carries the same
 *                         full capability a freshly minted session key gets.
 *   authorize()         — decide whether a principal may invoke an endpoint,
 *                         against a small contract (key scope + capability +
 *                         machine-key + user floor). Called by the CRUD verbs,
 *                         the logic endpoint, and the management router.
 *   refuseScopedKeyOutsideItsScope() — keep a scoped key off every route
 *                         family its scope cannot name; apiv1.php calls it
 *                         before any family but action dispatch runs.
 *   refuseOutsideReach() — keep a linked computer's key to Drive: asked once
 *                         in apiv1.php, before any family runs.
 *   attemptLogin()      — verify an email/password and mint a session key.
 *   revokeSessionKey()  — revoke a presented session key (logout).
 *
 * This class holds pure auth *decisions* — it returns values or exits via
 * api_error(); it does not parse request bodies or shape success responses.
 * The HTTP plumbing for /auth/* lives in ApiAuthEndpoint, which is a thin shell
 * over attemptLogin()/revokeSessionKey(). Uses the api_error() helper and the
 * RequestLogger defined/loaded by apiv1.php.
 *
 * AUTHORIZATION — the apk_permission axis is NON-MONOTONIC: permission 2 is
 * write-only (it can write but cannot read), so authorization is expressed as a
 * capability (read / write / delete), each mapping to the exact comparison the
 * CRUD verbs use:
 *     read   → deny if apk_permission == 2
 *     write  → deny if apk_permission < 2
 *     delete → deny if apk_permission < 4
 * The user role axis (usr_permission) is a simple floor (e.g. management = 10).
 * See specs/implemented/api_auth_gate_unification.md for the equivalence table.
 *
 * SCOPE — a machine key may carry apk_scope, a list of entries: action names
 * ('dns_filtering/resolver_snapshot') and record entries ('Event:read', one
 * of read|create|update|delete per entry). A scoped key reaches those and
 * nothing else: authorize() refuses it on every endpoint its scope does not
 * name (an action by name, a record endpoint by model and verb; forms and
 * management can never be named), and apiv1.php keeps it out of the route
 * families its scope cannot name before they run. Per-record authorization
 * applies underneath, as the key's owner. An action whose auth block declares
 * requires_scoped_key admits only a key scoped to it.
 *
 * APP CREDENTIALS — a credential limited to one app purpose (AppAccess; an app
 * password is the one kind today). A program that cannot do a passkey sign-in
 * presents it through the app-access headers (X-Joinery-App-Secret, with the
 * username it signed in as in X-Joinery-App-Username); it reaches ONLY the
 * actions whose descriptor declares that purpose (`app_purpose`), and those
 * actions accept nothing else. Its failed sign-ins count in their own bucket,
 * app_access_auth, per source network and per username. A purpose whose
 * declaring plugin is inactive is refused outright. Every rule here is keyed to
 * the purpose and the key's id, never to the kind
 * (specs/mail_apps_plugin.md § Core: app access).
 *
 * @version 1.17.0 - X-Joinery-Unlock: the app on a phone that opens Private content reads in a window of its own
 * @version 1.16.1 - accountRefusal() refuses a deleted account
 * @version 1.16.0 - authenticateProgram(): a page that speaks a program's own protocol signs its app password in; the key
 *                   checks are one function (checkKey()) for both ways in, and ask AppAccess::mayHave()
 * @version 1.15.3 - a wrong second-factor code counts for the account too (SecondFactorCode); accountRefusal() is asked
 *                   by the website's passkey sign-in as well, and refusalWords() holds what the website says
 * @version 1.15.2 - a password sign-in during a DNS account recovery's waiver is not asked the old factor; both app
 *                   sign-ins tell DnsRecovery (the account signed in, an administrator arrived)
 * @version 1.15.1 - a browser call whose session began with the request (the page's session ended) is refused 403
 *   as a credential-less request on the address budget, not counted as a failed sign-in
 * @version 1.15.0 - attemptPasskeyLogin(): an app signs in with a user-verified passkey; same account checks, vault holders refused
 * @version 1.14.0 - a page with the remember-me cookie but no session cookie starts its session so the sign-in restores; a disabled or deleted session user is refused 403 with the reason
 * @version 1.13.1 - an unknown public key (no row, null) is the 400 it always meant, not a PHP warning
 * @version 1.13.0 - requestCredentialClass(): browser, device or app, so a consumer (the mail read budget) meters by
 *   credential class without naming the kinds
 * @version 1.12.0
 * @changelog 1.12.0 - A refused session key is not a failed sign-in: it guessed nothing
 * @changelog 1.11.0 - A machine account accepts only machine keys, and auth/login refuses it
 *   (reason 'machine'; machine_accounts.md).
 * @changelog 1.10.0 - The user floor is Access::allows(): min_user_permission may be a level or
 *   class:verb, and a malformed one throws instead of reading as 0.
 * @changelog 1.9.0 - A key's address restriction compares as addresses and accepts prefixes of
 *   either family (restrictionAllows); app sign-in counts by IpAddress::network() and keys its
 *   per-account count with RequestLogger::username_key(), as web sign-in does; auth/login spends a
 *   password check's time on a missing or deleted account (User::spend_password_check).
 * @changelog 1.8.0 - A scope refusal names what the key lacked ('Event:read', the action) beside
 *   what it is limited to, and for a sandboxed plugin's key where its manifest asks for it.
 * @changelog 1.7.1 - A deleted owner is reported only after the secret verifies, like a disabled one.
 * @changelog 1.7.0 - A disabled account (User::actions_allowed()) is refused on every key it owns
 *   (machine, session, app password), on a browser session, and at auth/login (reason 'disabled').
 *   Only a deleted account was refused before.
 * @changelog 1.6.0 - Record entries in a scope ('Model:verb'): the record
 *   endpoints pass the model and verb to authorize() as its own argument, and
 *   refuseScopedKeyOutsideItsScope() (was refuseScopedKeyOutsideActions())
 *   lets a key through to the models its scope names.
 * @changelog 1.5.0 - App credentials: authenticate() resolves the app-access
 *   headers, refuses an undeclared purpose, opens the credential's borrowed
 *   unlock window (VaultUnlock::useCredentialWindow()) and limits failed
 *   app sign-ins in the app_access_auth bucket; authorize() matches a
 *   credential's purpose against the action's app_purpose both ways;
 *   refuseAppCredentialOutsideActions() keeps one off every other route family.
 * @changelog 1.4.0 - requires_person_credential: browser session or app session
 *   key, never a machine key (specs/fortress_mobile_apps.md § R8).
 * @changelog 1.3.0 - Scoped machine keys: authorize() takes the endpoint's
 *   name, refuses a scoped key outside its scope, and enforces
 *   requires_scoped_key; refuseScopedKeyOutsideActions() for apiv1.php.
 * @changelog 1.2.0 - Anonymous browser-session principal: a session cookie with
 *   a valid X-Joinery-Csrf proof but no logged-in user authenticates as an
 *   anonymous principal (api_user === null). authorize() denies it 401 unless
 *   the contract declares allow_guest; apiv1.php confines it to action dispatch.
 * @changelog 1.1.0 - Browser-session credential: a logged-in web session cookie
 *   plus a matching X-Joinery-Csrf header authenticates as that user when no
 *   key headers are present. Keys take precedence; the management API's
 *   machine-key gate rejects browser sessions unchanged (null is not a machine
 *   key). The session lock is released immediately after identity is read.
 */

require_once(PathHelper::getIncludePath('data/api_keys_class.php'));

class ApiAuth {

	// Capability values for the apk_permission (CRUD) axis.
	const CAP_READ   = 'read';    // deny if apk_permission == 2 (write-only key)
	const CAP_WRITE  = 'write';   // deny if apk_permission < 2
	const CAP_DELETE = 'delete';  // deny if apk_permission < 4

	// ====================================================================
	// Authentication — resolve the principal from request headers
	// ====================================================================

	/**
	 * Authenticate a request: resolve the API key from headers, validate its
	 * status (active, not deleted, within its start/expiry window, IP allowed),
	 * verify the secret, and load the owning user. Every failure is logged to
	 * the api_auth feature (which feeds the failed-auth rate limiter) and exits
	 * via api_error(). On success, stamps the key type onto subsequent log rows,
	 * records key usage, and returns the principal.
	 *
	 * @param array  $headers   Lowercased-underscore header map (public_key, secret_key).
	 * @param string $source_ip Client IP for the apk_ip_restriction check.
	 * @return array ['api_entry' => ApiKey, 'api_user' => User, 'auth_data' => array]
	 */
	/**
	 * @var ApiKey|null The key row this request authenticated with, or null for
	 * the browser-session credential. Set by authenticate(); stays null on a
	 * request that never reached the API at all (an ordinary page render), which
	 * is the same answer for the same reason — no key was presented.
	 */
	private static $current_api_key = null;

	/**
	 * Does a key's address restriction (apk_ip_restriction: comma-separated
	 * addresses in any spelling, prefixes of either family, or IPv4
	 * wildcards) admit $ip? A restriction with no entries admits everyone.
	 */
	public static function restrictionAllows(string $restriction, string $ip): bool {
		// Empty escape (RFC 4180) rather than the deprecated default. An IP
		// allowlist holds neither backslashes nor quotes, so this parses the
		// same either way; it is here so no CSV call in the tree relies on a
		// default PHP 8.4 deprecates.
		// str_getcsv('') answers [null], so each entry is read as text first.
		$entries = array_filter(array_map(function ($e) { return trim((string)$e); }, str_getcsv($restriction, ',', '"', '')), 'strlen');
		if (!$entries) {
			return true;
		}
		foreach ($entries as $entry) {
			if (IpAddress::matchesEntry($ip, $entry)) {
				return true;
			}
		}
		return false;
	}

	/** The key this request authenticated with, or null for a browser session. */
	public static function currentApiKey() {
		return self::$current_api_key;
	}

	/**
	 * Does this request carry a browser session rather than an API key?
	 *
	 * The question worth asking of it: **can this caller's later fetches present
	 * a session cookie?** A browser can, so anything keyed to session state — a
	 * Sealed Vault unlock window above all (`docs/sealed_vault.md`) — is reachable
	 * for it. An API-key caller cannot, so handing it a URL whose bytes need a
	 * window produces a guaranteed 423.
	 *
	 * True for an ordinary page render too: no key was presented there either,
	 * and a page render is the browser-session case by definition.
	 */
	/**
	 * The class of credential this request authenticated with, for a consumer
	 * that meters or audits by it without knowing the kinds themselves:
	 * 'browser' (the website session, and a CLI with no request), 'device' (a
	 * linked device's session key) or 'app' (an app password or a machine key).
	 */
	public static function requestCredentialClass(): string {
		switch ((string)RequestLogger::api_key_type()) {
			case ApiKey::TYPE_SESSION:      return 'device';
			case ApiKey::TYPE_APP_PASSWORD:
			case ApiKey::TYPE_MACHINE:      return 'app';
			default:                        return 'browser';
		}
	}

	public static function isBrowserSessionPrincipal(): bool {
		return self::$current_api_key === null;
	}

	public static function authenticate(array $headers, $source_ip) {
		$public_key = isset($headers['public_key']) ? $headers['public_key'] : null;
		$secret_key = isset($headers['secret_key']) ? $headers['secret_key'] : null;

		// An app credential arrives as the person typed it into their program,
		// relayed unchanged by whatever spoke the program's protocol (the mail
		// gateway). Resolving it is this class's job alone.
		if (isset($headers['x_joinery_app_secret'])) {
			self::$app_access_attempt = (string)($headers['x_joinery_app_username'] ?? '');
			self::$app_client_ip = self::appClientIp($headers);
			$source_ip = self::$app_client_ip;
			self::refuseOverAppAccessLimit(self::$app_access_attempt);
			$split = ApiKey::SplitAppPassword((string)$headers['x_joinery_app_secret']);
			if ($split === null) {
				self::auth_failure(401, 'App credential not in a recognised form', 'Incorrect username or app password');
			}
			$public_key = $split['public_key'];
			$secret_key = $split['secret_key'];
		}

		self::$session_key_attempt = self::$app_access_attempt === null && self::isSessionKeyShaped($headers);

		if (!$public_key || !$secret_key) {
			// No key headers — the request may instead carry the browser-session
			// credential (web session cookie + X-Joinery-Csrf header). Keys always
			// take precedence when present; this path only runs keyless.
			return self::authenticateBrowserSession($headers);
		}

		$found = self::checkKey((string)$public_key, (string)$secret_key, (string)$source_ip, self::$app_access_attempt !== null);
		if (isset($found['refused'])) {
			self::auth_failure(...$found['refused']);
		}
		return self::accepted($found['api_entry'], $found['api_user'], $source_ip, (string)($headers['x_joinery_unlock'] ?? ''));
	}

	/**
	 * Sign in a program that brings its app password itself, in an address or
	 * a header of its own protocol, to a page that speaks that protocol
	 * ($purpose is what the page is for). The checks are authenticate()'s, one
	 * function for both. It answers instead of exiting, since how a refusal is
	 * written is the protocol's.
	 *
	 * A refusal is not held against the caller's address, as a session key's is
	 * not (isSessionKeyShaped()): the password is 256 random bits, so nobody
	 * finds one by guessing, and what fails most is a person's own program
	 * after its password was ended. Counted, it would lock their other devices
	 * on that network out. Its log rows are limited instead.
	 *
	 * @return array{api_entry?:ApiKey,api_user?:User,auth_data?:array,refused?:string} `refused`: what to tell the caller
	 */
	public static function authenticateProgram(string $app_password, string $purpose): array {
		$source_ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		$split = ApiKey::SplitAppPassword($app_password);
		$found = $split === null
			? array('refused' => array(401, 'App credential not in a recognised form', 'The password is missing or not whole'))
			: self::checkKey($split['public_key'], $split['secret_key'], $source_ip, true);
		if (!isset($found['refused']) && $found['api_entry']->purpose() !== $purpose) {
			$found = array('refused' => array(401, 'App credential of purpose "' . $found['api_entry']->purpose() . '" presented for "' . $purpose . '"',
				'This password is for something else'));
		}
		if (isset($found['refused'])) {
			list($status_code, $note, $message) = $found['refused'];
			if (RequestLogger::rate_limit_state(self::PROGRAM_FEATURE, self::APP_ACCESS_NETWORK_FAILURE_LIMIT, self::APP_ACCESS_FAILURE_WINDOW, false)['allowed']) {
				RequestLogger::log(self::PROGRAM_FEATURE, 'auth_failure', false, array(
					'status_code' => $status_code, 'error_type' => 'AuthenticationError', 'note' => $note));
			}
			return array('refused' => $message);
		}
		return self::accepted($found['api_entry'], $found['api_user'], $source_ip);
	}

	/** The request-log feature a refused program's password is recorded in. */
	const PROGRAM_FEATURE = 'app_program_auth';

	/**
	 * Is this a live key with this secret, of an account that may use it?
	 * $as_app: it was presented as an app credential, and only one passes;
	 * otherwise none does. Records nothing.
	 *
	 * @return array{api_entry?:ApiKey,api_user?:User,refused?:array{0:int,1:string,2:string}}
	 *   `refused`: the status, the note for the log, what to tell the caller
	 */
	private static function checkKey(string $public_key, string $secret_key, string $source_ip, bool $as_app): array {
		try {
			$api_entry = ApiKey::GetByColumn('apk_public_key', $public_key, true);
		} catch (Exception $e) {
			return array('refused' => array(400, 'Unable to find the api key', 'Unable to find the api key'));
		}

		// An unknown public key finds no row at all (null), not an empty one.
		if (!$api_entry || !$api_entry->key) {
			return array('refused' => array(400, 'Unable to find the api key', 'Unable to find the api key'));
		}

		// Validate API key status
		if ($api_entry->get('apk_delete_time')) {
			return array('refused' => array(401, 'API key has been revoked', 'API key has been revoked'));
		}

		if (!$api_entry->get('apk_is_active')) {
			return array('refused' => array(401, 'API key is not active', 'API key is not active'));
		}

		if ($api_entry->get('apk_start_time')) {
			if (gmdate('Y-m-d H:i:s') < $api_entry->get('apk_start_time')) {
				return array('refused' => array(401, 'API key is not yet active', 'API key is not yet active'));
			}
		}

		if ($api_entry->get('apk_expires_time')) {
			if (gmdate('Y-m-d H:i:s') > $api_entry->get('apk_expires_time')) {
				return array('refused' => array(401, 'API key has expired', 'API key has expired'));
			}
		}

		try {
			$api_user = new User($api_entry->get('apk_usr_user_id'), TRUE);
		} catch (Exception $e) {
			return array('refused' => array(400, 'Unable to find the api user', 'Unable to find the api user'));
		}

		if (!$api_user->key) {
			return array('refused' => array(400, 'Unable to find the api user', 'Unable to find the api user'));
		}

		if ($authorized_ips = $api_entry->get('apk_ip_restriction')) {
			if (!self::restrictionAllows((string)$authorized_ips, (string)$source_ip)) {
				return array('refused' => array(401, 'Unauthorized IP: ' . $source_ip, 'Unauthorized IP'));
			}
		}

		if (!$api_entry->check_secret_key($secret_key)) {
			return array('refused' => array(401, 'Incorrect secret key', 'Incorrect secret key'));
		}

		// What became of the account is said only to a caller holding the
		// secret: a public key alone learns nothing about it.
		if ($api_user->get('usr_delete_time')) {
			return array('refused' => array(400, 'API user has been deleted', 'API user has been deleted'));
		}

		// A disabled account signs in nowhere, the website included: every key
		// it owns is refused while it stays disabled, and works again if it is
		// re-enabled (disabling is undone, so its keys are not revoked).
		if (!$api_user->actions_allowed()) {
			return array('refused' => array(401, 'API user is disabled', 'This account is disabled'));
		}

		// A machine account works through the machine keys an admin issued it.
		// A session key or app password comes from someone signing in, which a
		// machine account never does; one minted before it was marked is refused.
		if ($api_user->is_machine_account() && $api_entry->get('apk_type') !== ApiKey::TYPE_MACHINE) {
			return array('refused' => array(401, 'Non-machine key presented for a machine account',
				'This key type is not accepted for a machine account'));
		}

		// An app credential is good only while its purpose is declared: the
		// declaring plugin's deactivation is what turns its credentials off.
		// And one presented through the ordinary key headers is refused — the
		// app-access path is the one that counts its failures where they belong.
		if ($api_entry->is_app_credential()) {
			if (!$as_app) {
				return array('refused' => array(401, 'App credential presented as an API key', 'Incorrect secret key'));
			}
			if (!AppAccess::isAvailable($api_entry->purpose())) {
				return array('refused' => array(401, 'App purpose "' . $api_entry->purpose() . '" is not declared by an active plugin, or is switched off',
					'Access for this kind of app is turned off on this site'));
			}
			// Who may have one is asked at every use: a person who lost the
			// permission does not keep what it opened.
			if (!AppAccess::mayHave($api_entry->purpose(), (int)$api_user->get('usr_permission'))) {
				return array('refused' => array(401, 'The account may no longer have app credentials of purpose "' . $api_entry->purpose() . '"',
					'This account may no longer use this kind of app'));
			}
		} elseif ($as_app) {
			return array('refused' => array(401, 'App-access headers carried a key that is not an app credential',
				'Incorrect username or app password'));
		}
		return array('api_entry' => $api_entry, 'api_user' => $api_user);
	}

	/** Record the use of a key that passed checkKey(), and answer its principal. */
	private static function accepted(ApiKey $api_entry, User $api_user, $source_ip, string $window_secret = ''): array {
		// Authentication passed — stamp the key type onto every subsequent log
		// row and record key usage (written at most once per hour, or when the
		// address changes).
		RequestLogger::set_api_key_type($api_entry->get('apk_type'));
		$api_entry->touch_last_used($source_ip);
		self::$current_api_key = $api_entry;

		// A credential whose purpose borrows the website unlock reads sealed
		// content in its own window slot, armed whenever the person unlocks on
		// the website (docs/sealed_vault.md § Borrowed windows).
		if ($api_entry->is_app_credential() && AppAccess::borrowsUnlock($api_entry->purpose())) {
			VaultUnlock::useCredentialWindow((int)$api_entry->key, (int)$api_user->key);
		}
		// The app on a phone that opens Private content reads in a window of its
		// own, and only in a request with the secret that window was made for
		// (X-Joinery-Unlock): a copy of the sign-in alone reads as locked.
		if ($api_entry->opens_web_session()) {
			VaultUnlock::useAppWindow((int)$api_entry->key, (int)$api_user->key, $window_secret);
		}

		return array(
			'api_entry' => $api_entry,
			'api_user'  => $api_user,
			'auth_data' => array(
				'current_user_id'         => $api_user->key,
				'current_user_permission' => $api_user->get('usr_permission'),
			),
		);
	}

	/**
	 * Authenticate a keyless request from its web session: session cookie plus
	 * an X-Joinery-Csrf header matching the session's API CSRF token (minted at
	 * session construction — see SessionControl::get_api_csrf_token()). On
	 * success the principal has api_entry === null; identity and permission
	 * come from the session exactly as web pages see them (so login-as and the
	 * IP-change guard behave identically to the web surface).
	 *
	 * A session with a valid CSRF proof but no logged-in user authenticates as
	 * the ANONYMOUS principal (api_user === null): the proof establishes
	 * "same-origin JS running in this visitor's browser", nothing more.
	 * authorize() denies anonymous principals everywhere an action does not
	 * declare allow_guest, and apiv1.php blocks them from every route family
	 * except action dispatch.
	 *
	 * The API only ever READS session state: the session file lock is released
	 * via session_write_close() as soon as identity is read, so parallel page
	 * JS calls are not serialized. Actions that must persist $_SESSION writes
	 * (e.g. the cart) declare auth.session_write, which re-opens the session
	 * in ApiLogicEndpoint::executeAction() — see SessionControl::reopen().
	 *
	 * Failure shapes: a request with no session cookie — or a session with
	 * neither user nor CSRF header — fails exactly as a keyless request always
	 * has (400, no oracle for whether sessions are accepted); a session
	 * presenting a wrong/missing token where one was expected is 403.
	 *
	 * @param array $headers Lowercased-underscore header map (x_joinery_csrf).
	 * @return array Same principal shape as authenticate(), api_entry = null;
	 *               api_user is null for the anonymous principal.
	 */
	private static function authenticateBrowserSession(array $headers) {
		// No session cookie → plain anonymous keyless request; fail as always.
		// Except a page of ours whose browser lost its session cookie but kept
		// the remember-me cookie: starting the session restores the sign-in
		// from it, the token check below then answers 403 with the mirror
		// cookie re-synced, and the transport retries with the fresh token.
		$csrf_sent = isset($headers['x_joinery_csrf']) && (string)$headers['x_joinery_csrf'] !== '';
		if (empty($_COOKIE[session_name()]) && !($csrf_sent && !empty($_COOKIE['tt']))) {
			self::no_credential('Missing public/secret key headers');
		}

		// Starting the session is safe here: this branch is only reached with
		// no key headers, so key-authenticated requests stay session-free.
		$session = SessionControl::get_instance();
		$user_id = $session->get_user_id();
		$session_token = $session->get_raw('api_csrf_token');
		$session_permission = $session->get_permission();
		session_write_close();

		$csrf_header = isset($headers['x_joinery_csrf']) ? (string) $headers['x_joinery_csrf'] : '';

		if (!$user_id && $csrf_header === '') {
			// Stale/anonymous session cookie with no CSRF attempt — same shape
			// as no credential at all.
			self::no_credential('Browser session not logged in');
		}

		if ($session->api_csrf_token_is_new()
				&& ($csrf_header === '' || !hash_equals((string)$session_token, $csrf_header))) {
			// The session began with this request: the page's own session
			// ended (it sat open past the session's life) and its token went
			// with it. Nobody guessed at a credential, so this is not a failed
			// sign-in: counted as one, a few open tabs waking up locked their
			// whole address out of the API for the limiter's window. It is
			// bounded as any credential-less request is, by the address budget.
			// The 403 carries the new session's cookies, and the transport
			// retries once with the fresh token (joinery-api.js).
			$settings = Globalvars::get_instance();
			$limit = (int)($settings->get_setting('api_rate_limit_requests') ?: 1000);
			$window = (int)($settings->get_setting('api_rate_limit_window') ?: 3600);
			$state = RequestLogger::address_rate_limit_state('api', $limit, $window);
			if (!$state['allowed']) {
				api_rate_limited($state, 'This address', $limit, $window);
			}
			RequestLogger::log('api', 'session_ended', false, [
				'status_code' => 403,
				'error_type'  => 'AuthenticationError',
				'note'        => 'Browser session ended; token is from an earlier session',
			]);
			api_error('Your session ended. Reload the page and try again.', 'AuthenticationError', 403);
		}

		if (!$session_token || $csrf_header === '' || !hash_equals($session_token, $csrf_header)) {
			self::auth_failure(403, 'Browser session CSRF token missing or invalid', 'Invalid or missing X-Joinery-Csrf token');
		}

		if (!$user_id) {
			// Anonymous principal: valid same-origin proof, no user. Carries no
			// identity and no permission; allow_guest actions are its entire
			// reachable surface. Permission is null, not 0 — null is the one
			// anonymity signal (authorize() keys on it), so the guest can never
			// be mistaken for an authenticated permission-0 user by anything
			// that consumes auth_data.
			RequestLogger::set_api_key_type('guest');
			return array(
				'api_entry' => null,
				'api_user'  => null,
				'auth_data' => array(
					'current_user_id'         => null,
					'current_user_permission' => null,
				),
			);
		}

		try {
			$api_user = new User($user_id, TRUE);
		} catch (Exception $e) {
			self::auth_failure(403, 'Unable to find the session user', 'This account no longer exists');
		}

		if (!$api_user->key || $api_user->get('usr_delete_time')) {
			self::auth_failure(403, 'Session user has been deleted', 'This account has been deleted');
		}

		if (!$api_user->actions_allowed()) {
			// 403, not 401: this is a known person refused, not a session gone,
			// so the page shows the reason instead of offering a sign-in.
			self::auth_failure(403, 'Session user is disabled', 'This account is disabled');
		}

		RequestLogger::set_api_key_type('browser');

		return array(
			'api_entry' => null,
			'api_user'  => $api_user,
			'auth_data' => array(
				'current_user_id'         => $api_user->key,
				// Session permission, not usr_permission: mirrors what web pages
				// enforce (admin login-as elevation, IP-change guard zeroing).
				'current_user_permission' => $session_permission,
			),
		);
	}

	/**
	 * Log an authentication failure to the api_auth feature (feeding the
	 * failed-auth rate limiter) and exit via api_error(). Always exits.
	 *
	 * A failed app sign-in counts in app_access_auth instead, twice: once for
	 * the network it came from and once for the username it tried, so neither
	 * a guesser hopping usernames nor one hopping addresses gets far.
	 *
	 * A refused session key counts in neither (isSessionKeyShaped()).
	 */
	private static function auth_failure($status_code, $note, $message): never {
		if (self::$session_key_attempt) {
			// The refusal is never limited; its log row is, so that requests
			// carrying no real credential cannot write rows without end.
			$settings = Globalvars::get_instance();
			$limit = (int)($settings->get_setting('api_auth_rate_limit_requests') ?: 10);
			$window = (int)($settings->get_setting('api_auth_rate_limit_window') ?: 900);
			if (RequestLogger::rate_limit_state(self::SESSION_KEY_FEATURE, $limit, $window, false)['allowed']) {
				RequestLogger::log(self::SESSION_KEY_FEATURE, 'auth_failure', false, [
					'status_code' => $status_code,
					'error_type'  => 'AuthenticationError',
					'note'        => $note,
				]);
			}
			api_error($message, 'AuthenticationError', $status_code);
		}
		if (self::$app_access_attempt !== null) {
			foreach (self::appAccessBucketKeys(self::$app_access_attempt) as $key) {
				RequestLogger::log(self::APP_ACCESS_FEATURE, 'auth_failure', false, [
					'status_code' => $status_code,
					'error_type'  => 'AuthenticationError',
					'note'        => $note,
					'key'         => $key,
				]);
			}
			api_error($message, 'AuthenticationError', $status_code);
		}
		RequestLogger::log('api_auth', 'auth_failure', false, [
			'status_code' => $status_code,
			'error_type'  => 'AuthenticationError',
			'note'        => $note,
		]);
		api_error($message, 'AuthenticationError', $status_code);
	}

	// ====================================================================
	// App access — failed sign-in limits
	// ====================================================================

	/**
	 * Whether a request's public key is a session key's. A session key is minted
	 * here with 256 random bits of secret, so nobody finds one by guessing, and
	 * the one that fails most is a person's own device after its key was revoked
	 * or expired. Counted as failed sign-ins, that one device locks every device
	 * at its address out within seconds, working keys included. So a session key
	 * is not held to the failed-auth limit, and its refusals are logged apart.
	 */
	public static function isSessionKeyShaped(array $headers): bool {
		return strpos((string)($headers['public_key'] ?? ''), ApiKey::SESSION_KEY_PREFIX) === 0
			&& !empty($headers['secret_key']);
	}

	/** The request-log feature a refused session key is recorded in. */
	const SESSION_KEY_FEATURE = 'session_key_auth';

	/** @var bool This request presented a session key (isSessionKeyShaped()). */
	private static $session_key_attempt = false;

	/** Requests an app credential's person may make per hour (at least; the browser-session limit when higher). */
	const APP_REQUEST_LIMIT = 20000;

	/** The request-log feature failed app sign-ins count in. */
	const APP_ACCESS_FEATURE = 'app_access_auth';
	/**
	 * Failed app sign-ins allowed in the window, per source network and per
	 * username. An app password is 256 random bits, so these bound load, not
	 * guessing — which is why the per-username limit sits far above the
	 * per-network one: a stranger who knows an address, or one of the person's
	 * own devices retrying with a revoked password, must not be able to lock
	 * the person's other devices out by failing in their name.
	 */
	const APP_ACCESS_NETWORK_FAILURE_LIMIT = 60;
	const APP_ACCESS_USERNAME_FAILURE_LIMIT = 600;
	const APP_ACCESS_FAILURE_WINDOW = 900;

	/**
	 * The username an app sign-in claimed, when this request presented an app
	 * credential; null otherwise. Set first thing in authenticate().
	 * @var string|null
	 */
	private static $app_access_attempt = null;

	/**
	 * The two buckets a failed app sign-in counts in: the source network (an
	 * IPv4 address, or an IPv6 /64 — one subscriber's whole prefix) and the
	 * username, lowercased and hashed (the request log is not where mailbox
	 * addresses should collect).
	 *
	 * @return string[]
	 */
	private static function appAccessBucketKeys(string $username): array {
		$keys = array('net:' . IpAddress::network(self::$app_client_ip ?? ($_SERVER['REMOTE_ADDR'] ?? '')));
		if (trim($username) !== '') {
			$keys[] = RequestLogger::username_key($username);
		}
		return $keys;
	}

	/** @var string|null The address the app sign-in came from (see appClientIp()). */
	private static $app_client_ip = null;

	/**
	 * Where an app sign-in really came from. The program speaks its own
	 * protocol to a gateway on this host (the mail gateway), which calls the
	 * API over loopback and names the program's address in X-Joinery-Client-Ip
	 * — believed only from loopback, as a front proxy's forwarding header is,
	 * because only a process on this machine can be there. Anything else is
	 * the connection's own address (behind a front proxy, the one mod_remoteip
	 * already resolved). IPv4 and IPv6 alike, compared as addresses.
	 */
	public static function appClientIp(array $headers): string {
		$remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		$packed = @inet_pton($remote);
		$loopback = $packed !== false && ($packed === inet_pton('::1')
			|| (strlen($packed) === 4 && ord($packed[0]) === 127)
			|| (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
				&& ord($packed[12]) === 127));
		$claimed = trim((string)($headers['x_joinery_client_ip'] ?? ''));
		if ($loopback && $claimed !== '' && @inet_pton($claimed) !== false) {
			return inet_ntop(inet_pton($claimed));
		}
		return $remote;
	}

	/** Refuse an app sign-in once its network or its username is over the limit. Exits when over. */
	private static function refuseOverAppAccessLimit(string $username): void {
		foreach (self::appAccessBucketKeys($username) as $key) {
			$per_user = strpos($key, 'user:') === 0;
			$limit = $per_user ? self::APP_ACCESS_USERNAME_FAILURE_LIMIT : self::APP_ACCESS_NETWORK_FAILURE_LIMIT;
			$state = RequestLogger::rate_limit_state(self::APP_ACCESS_FEATURE, $limit,
				self::APP_ACCESS_FAILURE_WINDOW, false, null, $key);
			if (!$state['allowed']) {
				api_rate_limited($state, $per_user ? 'This username' : 'This address',
					$limit, self::APP_ACCESS_FAILURE_WINDOW, 'failed sign-in attempts');
			}
		}
	}

	/**
	 * Refuse a request that presented no credential at all, and exit via
	 * api_error() with the same 400 a bad key gets (no oracle for whether
	 * sessions are accepted). It guessed nothing, so it is not a failed
	 * sign-in: counted there, a signed-out app or page calling a member
	 * action a few times would lock every caller at its address out of
	 * signing in. It is logged to the general api feature instead, whose
	 * per-address limit bounds a stranger's flood. Always exits.
	 */
	private static function no_credential($note) {
		RequestLogger::log('api', 'no_credential', false, [
			'status_code' => 400,
			'error_type'  => 'AuthenticationError',
			'note'        => $note,
		]);
		api_error('Public/secret keys not present', 'AuthenticationError', 400);
	}

	// ====================================================================
	// Authorization — decide whether a principal may invoke an endpoint
	// ====================================================================

	/**
	 * Enforce an authorization contract, or exit via api_error() with 403.
	 * Each caller supplies a default equal to the constant its surface
	 * historically hardcoded; a descriptor's ['auth'] block can override.
	 *
	 * @param array  $auth Recognized keys (all optional):
	 *   'capability'              => 'read'|'write'|'delete'|null (null = no apk_permission check)
	 *   'requires_machine_key'    => bool (default false)
	 *   'requires_browser_session'=> bool (default false) — reject any API-key
	 *                                credential; the action is reachable only via
	 *                                the browser-session credential (session cookie
	 *                                + CSRF). For operations bound to session state
	 *                                (e.g. a Sealed Vault unlock window keyed to the
	 *                                session id) so the boundary is declared, not
	 *                                left to incidental session-plumbing behavior.
	 *   'allow_guest'             => bool (default false) — accept the anonymous
	 *                                browser-session principal (valid CSRF proof,
	 *                                no logged-in user). Without this flag an
	 *                                anonymous principal is denied 401 before any
	 *                                other check, so every contract that does not
	 *                                opt in stays guest-free with no audit needed.
	 *   'min_user_permission'     => int|string (default 0) — a level, or class:verb
	 *                                (Access::level()); a malformed one throws
	 *   'requires_scoped_key'     => bool (default false) — admit only a machine
	 *                                key whose apk_scope names this endpoint.
	 *                                Refuses unscoped keys and browser sessions,
	 *                                so a general-purpose credential copied onto
	 *                                another machine cannot call it.
	 * @param ApiKey $api_entry       The authenticated key.
	 * @param int|null $user_permission The owning user's usr_permission, or null
	 *                                for the anonymous browser-session principal
	 *                                (null is the anonymity signal — never pass
	 *                                null for a real user).
	 * @param string $message_prefix  Surface label for the 403 body.
	 * @param string|null $endpoint   The action's name ('{plugin}/{action}' or
	 *                                '{action}'), matched against a scoped key's
	 *                                action entries. Null for every other
	 *                                surface.
	 * @param array|null $record      ['model' => class, 'verb' => read|create|
	 *                                update|delete], passed by the record (CRUD)
	 *                                endpoints alone and matched against a scoped
	 *                                key's record entries. A separate argument,
	 *                                not a contract key, so no descriptor's auth
	 *                                block can name a record.
	 * @return void Returns when authorized; otherwise exits.
	 */
	public static function authorize(array $auth, $api_entry, $user_permission, $message_prefix = 'Endpoint', $endpoint = null, $record = null) {
		// Anonymous gate first — fails closed before every other check. The
		// 401 body matches the missing-credential shape: no oracle separating
		// "this action exists but needs login" from "no credential presented".
		if ($user_permission === null && empty($auth['allow_guest'])) {
			api_error($message_prefix . ' requires authentication', 'AuthenticationError', 401);
		}
		// App-purpose gate, both ways. A credential limited to a purpose reaches
		// only an endpoint declaring that purpose (CRUD, forms and management
		// declare none, so they always refuse it); and an endpoint declaring a
		// purpose is for that purpose's credentials alone — its logic runs on the
		// credential's identity (its borrowed unlock window, its message
		// numbering), which nothing else has.
		$credential_purpose = ($api_entry && $api_entry->is_app_credential()) ? $api_entry->purpose() : null;
		$endpoint_purpose = isset($auth['app_purpose']) && $auth['app_purpose'] !== '' ? (string)$auth['app_purpose'] : null;
		if ($credential_purpose !== null && $credential_purpose !== $endpoint_purpose) {
			api_error($message_prefix . ': this credential is limited to ' . AppAccess::label($credential_purpose),
				'AuthenticationError', 403);
		}
		if ($endpoint_purpose !== null && $credential_purpose !== $endpoint_purpose) {
			api_error($message_prefix . ' is available only to ' . AppAccess::label($endpoint_purpose),
				'AuthenticationError', 403);
		}

		// Scope gate. A scoped key reaches only what its scope names: an action
		// by its name, a record endpoint by model and verb. Forms, management
		// and every other surface pass neither, so no scope reaches them.
		if ($api_entry && $api_entry->is_scoped()
			&& !self::scopeAdmits($api_entry, $endpoint, $record)) {
			if ($endpoint !== null) {
				self::refuseOutsideScope($api_entry, $message_prefix, "the action '" . $endpoint . "'",
					'permissions.actions ["' . $endpoint . '"]');
			}
			if (is_array($record) && isset($record['model'], $record['verb'])) {
				self::refuseOutsideScope($api_entry, $message_prefix, self::recordEntry($record['model'], $record['verb']),
					'permissions.records {"' . $record['model'] . '": ["' . $record['verb'] . '"]}');
			}
			self::refuseOutsideScope($api_entry, $message_prefix, null, '');
		}
		// The inverse: an endpoint that admits only a key scoped to it. The
		// gate above already refused a key scoped elsewhere, so what remains
		// to refuse is a browser session, an unscoped key, and a scoped key
		// that is somehow not a machine key.
		if (!empty($auth['requires_scoped_key'])
			&& (!$api_entry || !$api_entry->is_scoped()
				|| $api_entry->get('apk_type') !== ApiKey::TYPE_MACHINE)) {
			api_error($message_prefix . ' requires a machine key scoped to it', 'AuthenticationError', 403);
		}

		// Machine-key gate first — fails closed before any finer-grained check.
		// Null-safe: a missing key is, by definition, not a machine key.
		if (!empty($auth['requires_machine_key'])
			&& (!$api_entry || $api_entry->get('apk_type') !== ApiKey::TYPE_MACHINE)) {
			api_error($message_prefix . ' requires a machine key', 'AuthenticationError', 403);
		}

		// Browser-session gate — the inverse of the machine-key gate. A browser
		// session presents no key row ($api_entry === null); any non-null entry
		// is an API key and is refused. Native apps ride the same browser-session
		// bridge, so they satisfy this too.
		if (!empty($auth['requires_browser_session']) && $api_entry !== null) {
			api_error($message_prefix . ' is available only to a signed-in browser session', 'AuthenticationError', 403);
		}

		// Person-credential gate: the browser session (no key row) or an app's
		// session key. A machine key is the one credential refused.
		if (!empty($auth['requires_person_credential']) && $api_entry !== null
			&& $api_entry->get('apk_type') !== ApiKey::TYPE_SESSION) {
			api_error($message_prefix . ' is available only to a signed-in person (browser or app)', 'AuthenticationError', 403);
		}

		// Capability gate (apk_permission). Null = this surface does not gate on it.
		$capability = isset($auth['capability']) ? $auth['capability'] : null;
		if ($capability !== null) {
			// A browser-session principal has no key row; it carries the same
			// full capability (4) a freshly minted session key gets — the
			// credential IS the user, so the user's role is the real limit.
			$permission = $api_entry ? (int) $api_entry->get('apk_permission') : 4;
			$blocked =
				($capability === self::CAP_READ   && $permission == 2) ||
				($capability === self::CAP_WRITE  && $permission < 2)  ||
				($capability === self::CAP_DELETE && $permission < 4);
			if ($blocked) {
				api_error($message_prefix . ': insufficient API key permission', 'AuthenticationError', 403);
			}
		}

		// User role floor: the acting level against the declared one.
		if (!Access::allows($auth['min_user_permission'] ?? 0, (int) $user_permission)) {
			api_error($message_prefix . ': insufficient user permission', 'AuthenticationError', 403);
		}
	}

	/**
	 * Whether a scoped key's entries name this endpoint: an action by name,
	 * or a record endpoint by model and verb.
	 *
	 * @param ApiKey      $api_entry A scoped key.
	 * @param string|null $endpoint  The action's name, or null.
	 * @param array|null  $record    ['model' => class, 'verb' => verb], or null.
	 */
	protected static function scopeAdmits($api_entry, $endpoint, $record): bool {
		if ($endpoint !== null) {
			// A request made as a viewer is a record request, nothing else.
			return self::$sandbox_viewer === null && $api_entry->scope_allows_action((string)$endpoint);
		}
		if (is_array($record) && isset($record['model'], $record['verb'])) {
			// As the member viewing a sandboxed plugin's page, only the
			// plugin's own-rows grants count; otherwise only its all-rows ones.
			return self::$sandbox_viewer !== null
				? $api_entry->scope_allows_own_record((string)$record['model'], (string)$record['verb'])
				: $api_entry->scope_allows_record((string)$record['model'], (string)$record['verb']);
		}
		return false;
	}

	/**
	 * The member a sandboxed plugin's request is made as (an own-rows grant,
	 * specs/sandboxed_php_plugins.md design 8), or null. Set by apiv1.php
	 * only for a sandboxed plugin's key from this machine, from the header
	 * core's relay sends (SandboxRelay::VIEWER_HEADER); the plugin's code
	 * never sets it.
	 *
	 * @var int|null
	 */
	public static $sandbox_viewer = null;

	/**
	 * Refuse a scoped key on every route family outside its scope, before the
	 * family runs. Action dispatch is left to authorize(), which matches the
	 * action's name. A record (CRUD) request is let through only when its URL
	 * names a model the scope has an entry for, exactly: 'Event' (one record)
	 * or 'Events' (the list), after apiv1.php's ucwords(); the record
	 * endpoint then checks the verb in authorize(). Everything else is
	 * refused here, including the families that never call authorize()
	 * (auth/*, app/*, drive_upload, the GET actions listing). No model may
	 * share a name with a route family; tests/unit/api_scoped_key_test.php
	 * holds that.
	 *
	 * @param ApiKey|null $api_entry The authenticated key (null for a browser session).
	 * @param string      $segment   The route segment after /api/v1/, as sent.
	 */
	public static function refuseScopedKeyOutsideItsScope($api_entry, $segment) {
		if (!$api_entry || !$api_entry->is_scoped()) {
			return;
		}
		$segment = (string)$segment;
		if (strtolower($segment) === 'action') {
			return;
		}
		// Exactly 'Model' or 'Models'. The router takes any last character off
		// for a list, so this is stricter than routing on purpose: dropping
		// an arbitrary letter would let 'auth' through for a model named 'Aut'.
		// The name must also be a model this site has: a stored entry naming
		// a route family ('Auth:read') opens nothing, whatever wrote it.
		$operation = ucwords($segment);
		foreach (array_keys($api_entry->scope_records() + $api_entry->scope_own_records()) as $model) {
			if (($operation === $model || $operation === $model . 's') && ApiKey::is_model_class($model)) {
				return;
			}
		}
		$prefix = $segment !== '' ? strtolower($segment) : 'This endpoint';
		// A model the scope does not name: say which entry it would need, with
		// the verb the request's method asks for.
		$model = ApiKey::is_model_class($operation) ? $operation
			: ((substr($operation, -1) === 's' && ApiKey::is_model_class(substr($operation, 0, -1))) ? substr($operation, 0, -1) : null);
		if ($model !== null) {
			$verbs = array('GET' => 'read', 'POST' => 'create', 'PUT' => 'update', 'PATCH' => 'update', 'DELETE' => 'delete');
			$verb = $verbs[strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'))] ?? 'read';
			self::refuseOutsideScope($api_entry, $prefix, self::recordEntry($model, $verb),
				'permissions.records {"' . $model . '": ["' . $verb . '"]}');
		}
		self::refuseOutsideScope($api_entry, $prefix, null, '');
	}

	/** A record entry as a scope writes it, and in words: 'Event:read' (read Event records). */
	protected static function recordEntry(string $model, string $verb): string {
		return "'" . $model . ':' . $verb . "' (" . $verb . ' ' . $model . ' records)';
	}

	/**
	 * Refuse a scoped key, naming what it lacked ($needed: the entry its scope
	 * would need, or null for a surface no scope reaches) beside what it is
	 * limited to. For a sandboxed plugin's key it also says where the plugin's
	 * manifest asks for it ($manifest), so an author fixes a line rather than
	 * guessing. Never returns.
	 */
	protected static function refuseOutsideScope($api_entry, string $prefix, ?string $needed, string $manifest): void {
		$message = $prefix . ': ' . ($needed !== null
			? "this key's scope does not include " . $needed
			: 'no scoped key reaches this')
			. '; this key is limited to ' . $api_entry->scope_label() . '.';
		$plugin = $needed !== null && $manifest !== '' ? $api_entry->sandbox_plugin() : null;
		if ($plugin !== null) {
			$message .= ' The plugin ' . $plugin . ' asks for it in its manifest under ' . $manifest
				. ', and an admin approves the version that asks.';
		}
		api_error($message, 'AuthenticationError', 403);
	}

	/**
	 * Refuse a request outside what a session key reaches (ApiKey::reaches()):
	 * the Drive app on a linked computer gets Drive and nothing else. Asked for
	 * every route family, action dispatch too.
	 *
	 * @param ApiKey|null $api_entry The authenticated key (null for a browser session).
	 * @param string[]    $segments  The request path as apiv1.php splits it.
	 */
	public static function refuseOutsideReach($api_entry, array $segments): void {
		if ($api_entry && !$api_entry->reaches($segments)) {
			api_error('This key belongs to the Drive app on a linked computer. It opens Drive and nothing else.', 'AuthenticationError', 403);
		}
	}

	/**
	 * Refuse an app credential on a route family other than action dispatch —
	 * auth/* (the web-session bridge included), app/*, forms, CRUD,
	 * management, drive_upload, the actions listing. Its purpose names only
	 * actions; authorize() then matches it against each action's app_purpose.
	 *
	 * @param ApiKey|null $api_entry The authenticated key (null for a browser session).
	 * @param string      $family    The route family, for the 403 body.
	 */
	public static function refuseAppCredentialOutsideActions($api_entry, $family) {
		if ($api_entry && $api_entry->is_app_credential()) {
			api_error(($family !== '' ? $family : 'This endpoint') . ': this credential is limited to '
				. AppAccess::label($api_entry->purpose()), 'AuthenticationError', 403);
		}
	}

	// ====================================================================
	// Credential lifecycle — the decisions /auth/* endpoints delegate here
	// ====================================================================

	/**
	 * Verify an email/password and, on success, mint a session key. One failure
	 * shape for unknown email, deleted user, and wrong password — no
	 * account-existence oracle. Returns a result the endpoint shell shapes into
	 * a response; performs no logging or HTTP itself.
	 *
	 * When activation_required_login is on, an unactivated account is refused
	 * here exactly as login_logic refuses it a web session — same setting, same
	 * gate, both doors — and the activation email is re-sent. The reason is
	 * only revealed after the password verifies, so it is no account-existence
	 * oracle.
	 *
	 * @return array On success: ['ok'=>true, 'user'=>User, 'api_key'=>ApiKey, 'secret_key'=>string].
	 *               On failure: ['ok'=>false, 'user'=>User|null] (user set when found-but-invalid,
	 *               for failure logging), plus a 'reason' when the credentials were
	 *               valid: 'disabled' (the account is disabled), 'activation_required'
	 *               (it is unactivated), 'ip_blocked' (the account's address list
	 *               does not hold the caller; 'ip' is the address read) or a
	 *               second-factor reason (loginFactorRefusal()). A second-factor
	 *               attempt is logged under 'totp', as the website's is.
	 */
	public static function attemptLogin($email, $password, $device_label = NULL, $totp_code = NULL) {
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		// $email is what the caller typed: an email or a username. GetByLogin
		// never returns a deleted account.
		$user = User::GetByLogin($email);
		// A missing account still pays for a password check, so the answer's
		// speed says nothing about which accounts exist.
		if (!$user) {
			User::spend_password_check($password);
		}

		if (!$user || !$user->check_password($password)) {
			return array('ok' => false, 'user' => $user ?: null);
		}

		// Said only after the password verifies.
		$refusal = self::accountRefusal($user);
		if ($refusal !== null) {
			return array('ok' => false, 'user' => $user) + $refusal;
		}

		// The second factor, where the website's sign-in asks one: the account
		// holds a factor and its cadence is every_login. A key lasts far longer
		// than a website session, so it is never handed over on a password alone.
		$factor = self::loginFactorRefusal($user, $totp_code);
		if ($factor !== null) {
			return array('ok' => false, 'user' => $user, 'reason' => $factor);
		}

		$minted = ApiKey::CreateSessionKey($user->key, $device_label);
		// The account signed in, and an administrator may have arrived: either
		// stops a DNS account recovery's wait.
		DnsRecovery::noteAccountSignedIn((int)$user->key);
		DnsRecovery::noteSessionOpened($user);
		return array(
			'ok'         => true,
			'user'       => $user,
			'api_key'    => $minted['api_key'],
			'secret_key' => $minted['secret_key'],
		);
	}

	/**
	 * Why this account is not signed in however it proved itself, or null:
	 * array('reason' => 'disabled' | 'machine' | 'activation_required' |
	 * 'ip_blocked') ('ip_blocked' also carries 'ip', the address read). Every
	 * door that mints a key for a proved credential asks here first, and so
	 * does the website's passkey sign-in, so the doors cannot differ on it.
	 * Call it only once the credential is proved: the answer says things about
	 * the account, and an unactivated account is sent its activation email
	 * again. $opens_session is false at a door that opens nothing (a passkey's
	 * password reset): an unconfirmed email is no reason against that one.
	 */
	public static function accountRefusal(User $user, bool $opens_session = true): ?array {
		// A passkey is still on record for a deleted account, and proves itself.
		if (!$user->actions_allowed() || $user->get('usr_delete_time')) {
			return array('reason' => 'disabled');
		}
		// A machine account holds no session: its work goes through machine keys.
		if ($user->is_machine_account()) {
			return array('reason' => 'machine');
		}
		$settings = Globalvars::get_instance();
		if ($opens_session && $settings->get_setting('activation_required_login') && $user->get('usr_email') && !$user->get('usr_is_activated')) {
			require_once(PathHelper::getIncludePath('includes/Activation.php'));
			Activation::email_activate_send($user);
			return array('reason' => 'activation_required');
		}
		// The account's address list, as the website's sign-in reads it
		// (login_logic): the same auth-grade address.
		$client_ip = (string)SessionControl::get_client_ip(true);
		if (!$user->is_ip_allowed($client_ip)) {
			return array('reason' => 'ip_blocked', 'ip' => $client_ip);
		}
		return null;
	}

	/**
	 * What a sign-in page says for an accountRefusal() reason, as plain text:
	 * the password form and the passkey say the same. $email is the account's
	 * address, or '' where the page does not have it.
	 */
	public static function refusalWords(string $reason, string $email = '', string $ip = ''): string {
		switch ($reason) {
			case 'machine':
				return 'This is a machine account. It has no website sign-in.';
			case 'activation_required':
				return 'This site requires email activation before you can log in. An activation email has been sent to '
					. ($email !== '' ? $email : 'your address') . ' — click the link inside to activate, then log in again.';
			case 'ip_blocked':
				return 'Login from your IP address (' . ($ip !== '' ? $ip : 'unknown')
					. ') is not permitted for this account. Please contact an administrator if you believe this is an error.';
			default:
				return 'This account is currently de-activated.  Please contact us to resolve the situation.';
		}
	}

	/**
	 * Passkey sign-in for an app (specs/app_passkey_sign_in.md): the assertion
	 * answers the challenge handed out under $ceremony_token, signed by a live
	 * passkey with user verification, from the site or an Android app it
	 * vouches for. Then the same account checks as a password sign-in
	 * (accountRefusal(), once, after the passkey is proved: it re-sends an
	 * activation email), then the vault rule: a passkey never signs a vault
	 * holder in (docs/account_security.md, The role split). Only then is a key
	 * minted. A verified passkey is the second factor, so no code is asked.
	 *
	 * @return array On success: ['ok'=>true, 'user'=>User, 'api_key'=>ApiKey, 'secret_key'=>string].
	 *               On failure: ['ok'=>false, 'user'=>User|null, 'reason'=>string, 'message'=>?string]:
	 *               'passkey' (the assertion failed; 'message' says why), 'vault_holder',
	 *               or an accountRefusal() reason (with its 'ip').
	 */
	public static function attemptPasskeyLogin(string $ceremony_token, array $credential, $device_label = NULL): array {
		require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
		require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));

		try {
			$service = new PasskeyService();
			$service->useCeremonyToken($ceremony_token);
			$user = $service->verifySignInAssertion(json_encode($credential), 'required');
		} catch (Exception $e) {
			if (ErrorStatus::sqlState($e) !== '') {
				throw $e;   // a fault here, not a wrong passkey: recorded
			}
			// The passkey library's own words are about bytes; the caller is a
			// guest, who is told only that it did not check out.
			return array('ok' => false, 'user' => null, 'reason' => 'passkey', 'message' => ErrorStatus::callerMessage($e));
		}

		$refusal = self::accountRefusal($user);
		if ($refusal !== null) {
			return array_merge(array('ok' => false, 'user' => $user), $refusal);
		}
		if (UserEncryptionVault::loadForUser((int)$user->key)) {
			return array('ok' => false, 'user' => $user, 'reason' => 'vault_holder');
		}

		$minted = ApiKey::CreateSessionKey($user->key, $device_label);
		DnsRecovery::noteAccountSignedIn((int)$user->key);
		DnsRecovery::noteSessionOpened($user);
		return array(
			'ok'         => true,
			'user'       => $user,
			'api_key'    => $minted['api_key'],
			'secret_key' => $minted['secret_key'],
		);
	}

	/**
	 * Why a password sign-in may not finish for want of a second factor, or
	 * null when it may. Asked after the password verified. The code is an
	 * authenticator code or a backup code, checked and counted as the
	 * website's /verify-totp checks and counts one (SecondFactorCode, the
	 * 'sign_in' door), so the two share one allowance.
	 *
	 * @return string|null 'second_factor_required' (none sent),
	 *         'second_factor_unavailable' (the account's factor is a passkey,
	 *         which a password sign-in here cannot ask for),
	 *         'second_factor_limited' (too many misses from this network),
	 *         'second_factor_limited_account' (too many for this account),
	 *         'second_factor_invalid' or 'second_factor_used' (a code already spent)
	 */
	private static function loginFactorRefusal(User $user, $totp_code): ?string {
		if (!SessionControl::get_instance()->user_has_second_factor($user) || $user->two_factor_cadence() !== 'every_login') {
			return null;
		}
		// The days after a DNS account recovery: the password alone, to a key
		// held to enrolling a new factor (AccountHold).
		if (DnsRecovery::factorWaived($user)) {
			return null;
		}
		if (!$user->has_totp_enabled()) {
			return 'second_factor_unavailable';
		}
		if (trim((string)$totp_code, " -\t\n\r") === '') {
			return 'second_factor_required';
		}
		$reasons = array('limited' => 'second_factor_limited', 'limited_account' => 'second_factor_limited_account',
			'used' => 'second_factor_used');
		$checked = SecondFactorCode::check('sign_in', $user, $totp_code, array('note' => 'auth/login'));
		return $checked['ok'] ? null : ($reasons[$checked['reason']] ?? 'second_factor_invalid');
	}

	/**
	 * Revoke a presented session key (logout). Machine keys are revoked from the
	 * admin page, never by themselves. A browser-session principal has no key to
	 * revoke — browsers sign out on the website (/logout).
	 *
	 * @return bool true if revoked; false if there is no revocable key (machine
	 *              key or browser session — the endpoint maps this to 403).
	 */
	public static function revokeSessionKey($api_entry) {
		if (!$api_entry || !$api_entry->is_session()) {
			return false;
		}
		$api_entry->soft_delete();
		return true;
	}
}
?>
