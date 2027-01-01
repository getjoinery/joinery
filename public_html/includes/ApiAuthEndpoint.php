<?php
/**
 * API Auth Endpoints
 *
 * Serves /api/v1/auth/*: per-user session-key provisioning and lifecycle.
 *
 *   POST /api/v1/auth/login        — unauthenticated; email + password → session key pair
 *   GET  /api/v1/auth/session      — key-authenticated (either type); user/tier summary
 *   POST /api/v1/auth/logout       — session-key-authenticated; revokes the presented key
 *   POST /api/v1/auth/web_session  — session-key-authenticated; mints a single-use
 *                                    bridge URL that starts an app-context web session
 *                                    (docs/mobile_apps.md)
 *
 * Dispatched from api/apiv1.php in two places, mirroring ApiLogicEndpoint:
 * dispatchPreAuth() before the key-header requirement (login is the
 * unauthenticated entry point), dispatchAuthenticated() after $api_user
 * resolves. HTTPS enforcement and both rate limiters run before either.
 * Uses the api_error()/api_success() helpers defined in apiv1.php.
 *
 * This is a thin HTTP shell: the credential decisions (verify-and-mint on login,
 * revoke on logout, bridge-token minting) live in ApiAuth/AppBridgeToken. This
 * class owns only the transport concerns — method checks, request parsing,
 * request logging, and response shaping (user_summary).
 *
 * @version 1.16.4 - auth/login answers 503 while no attempt can be written down
 * @version 1.16.3 - an account whose only second factor is a passkey is told how to get in from an app (card 449)
 * @version 1.16.2 - too many wrong second-factor codes for the account answer second_factor_limited too, with the longer wait
 * @version 1.16.1 - text cut to a length is cut between characters, never inside one
 * @version 1.16.0 - auth/login holds the website's sign-in limits on the same counts: per network, per name typed, per account
 * @version 1.15.0 - auth/passkey_options + auth/passkey_login: an app signs in with a passkey; the account refusals of both doors share refuseAccount()
 * @version 1.14.0 - auth/session carries 'hold': what the person owes before the API answers them (AccountHold), or null
 * @version 1.13.0 - auth/login reads the account's address list and asks the second factor an every-login account
 *   owes (totp_code), as the website's sign-in does
 * @version 1.12.0 - a device_link may name an app purpose with a link page (AppAccess::linkPage); its approval is that
 *   page's, and the poll hands over the purpose's app password instead of a session key
 * @version 1.11.0 - a device_link opened with a public key gets a code made from that key (DeviceLink::issue_code)
 * @version 1.10.0 - device_pubkey is a 1216-byte X-Wing key (specs/post_quantum_sealing.md R3)
 * @version 1.9.0
 * @changelog 1.9.0 - auth/login refuses a machine account with 403 (machine_accounts.md)
 * @changelog 1.8.0 - login and device_link write as the server (server_initiated_write): the proved credential is the authority
 * @changelog 1.7.0 - auth/login refuses a disabled account with 403 and the web login's words
 * @changelog 1.6.0 - the device-link poll is a POST: the approved answer hands over a
 *   one-time secret and scrubs it, which is a write, and a GET never writes
 * @changelog 1.5.0 - a bound device link (opened by a signed-in app, device_key_enroll)
 *   claims its sealed keys alone: no credential was minted, none is handed over
 * @changelog 1.4.0 - a device-link claim carries sealed_vault_keys ({scope: blob}) beside sealed_vault_key
 * @changelog 1.3.1 - device-link 429s say the count, the limit and when to retry (api_rate_limited)
 * @changelog 1.3.0 - auth/web_session: mints an AppBridgeToken for session keys
 *   so the app webview can derive a web session from the API credential.
 * @changelog 1.2.0 - Browser-session principals (api_entry === null) get a
 *   dedicated 403 on logout pointing at the website /logout; /auth/session
 *   works for them unchanged.
 * @changelog 1.1.0 - Credential decisions delegated to ApiAuth; this class is
 *   now a thin transport shell over ApiAuth::attemptLogin()/revokeSessionKey().
 */

require_once(PathHelper::getIncludePath('data/api_keys_class.php'));

class ApiAuthEndpoint {

	/** The auth endpoints answered before any key is read (dispatchPreAuth()). */
	const PRE_AUTH_ENDPOINTS = array('login', 'passkey_options', 'passkey_login', 'device_link');

	/**
	 * Pre-authentication dispatch. Handles login and exits; returns for
	 * session/logout so key authentication continues, after which
	 * dispatchAuthenticated() handles the request. Unknown endpoints 404
	 * here — they can never authenticate later.
	 */
	public static function dispatchPreAuth($url_segments) {
		$endpoint = strtolower($url_segments[3] ?? '');

		// Before authentication no one is signed in: the credential the request
		// proves (a password, a device-link code) is the authority, so what these
		// write (the issued key, the ceremony's state) is the server's own
		// (spec declared_permissions 3.2).
		if ($endpoint === 'login') {
			SystemBase::server_initiated_write(function () { self::handle_login(); });
			// handle_login() always exits.
		}

		if ($endpoint === 'passkey_options') {
			SystemBase::server_initiated_write(function () { self::handle_passkey_options(); });
		}
		if ($endpoint === 'passkey_login') {
			SystemBase::server_initiated_write(function () { self::handle_passkey_login(); });
		}

		if ($endpoint === 'device_link') {
			// Both halves of the ceremony are pre-auth by definition: the device
			// has no credential yet — acquiring one is the whole point.
			SystemBase::server_initiated_write(function () use ($url_segments) {
				if (isset($url_segments[4]) && $url_segments[4] !== '') {
					self::handle_device_link_poll($url_segments[4]);
				}
				self::handle_device_link_begin();
			});
			// Both always exit.
		}

		if (!in_array($endpoint, array('session', 'logout', 'web_session'))) {
			api_error('Unknown auth endpoint: ' . $endpoint, 'ActionError', 404);
		}
	}

	/**
	 * Post-authentication dispatch for session/logout/web_session. Always exits.
	 */
	public static function dispatchAuthenticated($url_segments, $api_entry, $api_user) {
		$endpoint = strtolower($url_segments[3] ?? '');

		if ($endpoint === 'session') {
			self::handle_session($api_user, $api_entry);
		}

		if ($endpoint === 'web_session') {
			self::handle_web_session($api_entry, $api_user);
		}

		self::handle_logout($api_entry, $api_user);
	}

	/**
	 * POST /api/v1/auth/login — verify email + password, mint a session key.
	 * The success response is the only time the secret plaintext is returned.
	 * Always exits.
	 */
	protected static function handle_login() {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Login must use POST method', 'ActionError', 405);
		}

		$params = self::request_params();
		// 'email' takes an email or a username: whatever the person signs in with.
		$email = trim($params['email'] ?? '');
		$password = $params['password'] ?? '';
		$device_label = $params['device_label'] ?? NULL;

		if ($email === '' || $password === '') {
			RequestLogger::log('api_auth', 'auth/login', false, [
				'status_code' => 400,
				'error_type' => 'AuthenticationError',
				'note' => 'Missing email/username or password'
			]);
			api_error('Email or username, and password, are required', 'AuthenticationError', 400);
		}

		// The verify-and-mint decision lives in ApiAuth; this shell owns only the
		// HTTP concerns (parsing, logging, response shaping). One failure shape
		// for unknown email, deleted user, and wrong password — no
		// account-existence oracle — and every failure counts toward the
		// api_auth rate limit via the log below.
		require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));

		// The website's three sign-in limits (logic/login_logic.php), on the
		// same counts: failed sign-ins from this network, for the name as
		// typed, and for the account. A guesser who changes address still
		// meets the account's count, and gets no second budget by changing
		// door. The name's count holds whether or not an account has it.
		$account_key = RequestLogger::username_key($email);
		$named = User::GetByLogin($email);
		$state = RequestLogger::attempt_limit_state('login', 10, 900, false);
		if (!empty($state['unrecorded'])) {
			header('Retry-After: ' . $state['retry_after']);
			api_error(RequestLogger::NOT_RECORDED, 'ServiceUnavailable', 503);
		}
		if (!$state['allowed']
				|| !RequestLogger::rate_limit_state('login', 10, 900, false, null, $account_key)['allowed']
				|| ($named && !RequestLogger::rate_limit_state('login', 10, 900, false, $named->key)['allowed'])) {
			header('Retry-After: 900');
			api_error('Too many failed login attempts. Please try again in 15 minutes.', 'RateLimitError', 429);
		}

		$result = ApiAuth::attemptLogin($email, $password, $device_label, $params['totp_code'] ?? NULL);

		if (!$result['ok']) {
			// The account checks every sign-in door shares (ApiAuth::accountRefusal()).
			self::refuseAccount($result, 'auth/login');
			// The right password on an account that proves a second factor at
			// every sign-in. With no code sent the answer asks for one and is
			// not a failed sign-in: the caller sends the same request again
			// with totp_code. A wrong code is one, here and under 'totp'.
			$factor_messages = array(
				'second_factor_required'    => 'Enter the 6-digit code from your authenticator app, or a backup code.',
				'second_factor_unavailable' => ($result['reason'] ?? '') === 'second_factor_unavailable' ? self::passkeyOnlyWords($result['user']) : '',
				'second_factor_limited'     => 'Too many verification attempts. Please wait 5 minutes and try again.',
				'second_factor_limited_account' => SecondFactorCode::ACCOUNT_LIMITED,
				'second_factor_used'        => 'That code was already used to sign in. Wait for the next code in your app and enter that one.',
				'second_factor_invalid'     => 'That code did not match. Please try again.',
			);
			if (isset($factor_messages[$result['reason'] ?? ''])) {
				$reason = $result['reason'];
				$asks = ($reason === 'second_factor_required' || $reason === 'second_factor_unavailable');
				$limited = ($reason === 'second_factor_limited' || $reason === 'second_factor_limited_account');
				RequestLogger::log('api_auth', 'auth/login', $asks, [
					'user_id' => $result['user']->key,
					'status_code' => $limited ? 429 : 401,
					'error_type' => 'SecondFactorRequired',
					'note' => $reason
				]);
				// Either limit is one reason to the caller; the message says how long to wait.
				api_error($factor_messages[$reason], 'SecondFactorRequired',
					$limited ? 429 : 401, array('reason' => $limited ? 'second_factor_limited' : $reason));
			}
			RequestLogger::log('api_auth', 'auth/login', false, [
				'user_id' => $result['user'] ? $result['user']->key : NULL,
				'status_code' => 401,
				'error_type' => 'AuthenticationError',
				'note' => 'Invalid login credentials'
			]);
			// And the row the three sign-in limits count, as the website writes it.
			$failure = array('note' => 'Failed app login for: ' . $email, 'key' => $account_key);
			if ($result['user']) {
				$failure['user_id'] = $result['user']->key;
			}
			RequestLogger::log('login', 'login_attempt', false, $failure);
			api_error('Invalid email, username or password', 'AuthenticationError', 401);
		}

		$user = $result['user'];
		$api_key = $result['api_key'];

		RequestLogger::log('api_auth', 'auth/login', true, [
			'user_id' => $user->key,
			'status_code' => 200
		]);

		api_success(array(
			'public_key' => $api_key->get('apk_public_key'),
			'secret_key' => $result['secret_key'],
			'expires_time' => $api_key->get('apk_expires_time'),
			'user' => self::user_summary($user),
		), 'Login successful');
	}

	/**
	 * Answer a sign-in that proved its credential but whose account may not
	 * sign in (ApiAuth::accountRefusal(): disabled, machine, unactivated, or
	 * an address the account's list does not hold), in the website login's
	 * words. One place for both doors (auth/login, auth/passkey_login), so
	 * they cannot answer the same account differently. Returns when
	 * $result's reason is none of these; otherwise exits.
	 */
	protected static function refuseAccount(array $result, string $door): void {
		$reason = $result['reason'] ?? '';
		$user = $result['user'] ?? null;
		$refusals = array(
			'disabled'            => array('Account disabled',
				'This account is currently de-activated.  Please contact us to resolve the situation.'),
			'machine'             => array('Machine account',
				'This is a machine account. It does not sign in: its work goes through machine keys.'),
			'activation_required' => array('Activation required',
				'This account requires email activation before signing in. '
				. 'An activation email has been sent to ' . ($user ? $user->get('usr_email') : '')
				. ' — click the link inside to activate.'),
			'ip_blocked'          => array('Address not on the account\'s list',
				'Login from this IP address (' . ($result['ip'] ?? '') . ') is not permitted for this account.'),
		);
		if (!isset($refusals[$reason])) {
			return;
		}
		RequestLogger::log('api_auth', $door, false, [
			'user_id' => $user ? $user->key : NULL,
			'status_code' => 403,
			'error_type' => 'AuthenticationError',
			'note' => $refusals[$reason][0],
		]);
		api_error($refusals[$reason][1], 'AuthenticationError', 403);
	}

	/**
	 * POST /api/v1/auth/passkey_options — begin an app's passkey sign-in
	 * (specs/app_passkey_sign_in.md). Answers the WebAuthn request options
	 * (no name is taken, so the list is empty: discoverable credentials, and
	 * nothing is said about any account) with user verification required,
	 * and a one-time ceremony_token the app sends back with the assertion.
	 * Always exits.
	 */
	protected static function handle_passkey_options() {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Passkey sign-in must use POST method', 'ActionError', 405);
		}
		self::refuseUnlessAppPasskeys();
		require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
		$token = bin2hex(random_bytes(32));
		try {
			$service = new PasskeyService();
			$service->useCeremonyToken($token);
			$options = $service->getAuthenticationOptions(null, 'required');
		} catch (Exception $e) {
			RequestLogger::log('passkey_login', 'app_options', false);
			$told = ErrorStatus::callerMessage($e);
			if ($told === null) {
				throw $e;   // a fault: recorded, and answered with an error_ref
			}
			api_error($told, 'AuthenticationError', 400);
		}
		api_success(array('options' => $options ?? array(), 'ceremony_token' => $token), 'Passkey options');
	}

	/**
	 * POST /api/v1/auth/passkey_login — finish an app's passkey sign-in:
	 * ceremony_token + credential (+ device_label). Success answers exactly
	 * what auth/login answers. Always exits.
	 */
	protected static function handle_passkey_login() {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Passkey sign-in must use POST method', 'ActionError', 405);
		}
		self::refuseUnlessAppPasskeys();
		$params = self::request_params();
		$token = (string)($params['ceremony_token'] ?? '');
		$credential = $params['credential'] ?? null;
		if ($token === '' || !is_array($credential)) {
			api_error('ceremony_token and credential are required', 'AuthenticationError', 400);
		}

		require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
		$result = ApiAuth::attemptPasskeyLogin($token, $credential, $params['device_label'] ?? NULL);

		if (!$result['ok']) {
			self::refuseAccount($result, 'auth/passkey_login');
			if (($result['reason'] ?? '') === 'vault_holder') {
				RequestLogger::log('passkey_login', 'app_verify', false, ['user_id' => $result['user']->key]);
				api_error('This account signs in with a password - your vault requires it as a second factor. '
					. 'Your passkey still works to confirm sensitive actions and unlock your vault.',
					'AuthenticationError', 403);
			}
			RequestLogger::log('passkey_login', 'app_verify', false);
			api_error($result['message'] ?? 'The passkey could not be verified.', 'AuthenticationError', 401);
		}

		$user = $result['user'];
		$api_key = $result['api_key'];
		RequestLogger::log('passkey_login', 'app_verify', true, ['user_id' => $user->key]);
		RequestLogger::log('api_auth', 'auth/passkey_login', true, ['user_id' => $user->key, 'status_code' => 200]);
		api_success(array(
			'public_key' => $api_key->get('apk_public_key'),
			'secret_key' => $result['secret_key'],
			'expires_time' => $api_key->get('apk_expires_time'),
			'user' => self::user_summary($user),
		), 'Login successful');
	}

	/**
	 * App passkey sign-in answers only where passkeys are on and the site
	 * vouches for at least one app (passkey_android_apps), and within the
	 * passkey sign-in allowance the website's door uses. Exits otherwise.
	 */
	protected static function refuseUnlessAppPasskeys(): void {
		require_once(PathHelper::getIncludePath('includes/PasskeyService.php'));
		require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled') || !PasskeyService::androidApps()) {
			api_error('Passkey sign-in is not available here.', 'ActionError', 404);
		}
		if (!RequestLogger::check_attempt_limit('passkey_login', 20, 900, false)) {
			api_error('Too many attempts. Please wait a few minutes and try again.', 'RateLimitError', 429);
		}
	}

	/**
	 * What to do when the password is right and the account's only second
	 * factor is a passkey, which a password sign-in here cannot ask for. The
	 * passkey itself opens no account with a vault (vault_holder).
	 */
	private static function passkeyOnlyWords(User $user): string {
		$words = 'This account confirms each sign-in with a passkey, and a password sign-in here cannot ask for one. '
			. 'On the website, open Security and set up an authenticator app. Then sign in here with your password and its code.';
		if (!UserEncryptionVault::loadForUser((int)$user->key)) {
			$words .= ' If this screen has a passkey button, you can use that instead.';
		}
		return $words;
	}

	/**
	 * POST /api/v1/auth/device_link — open a device-link ceremony.
	 *
	 * The desktop client calls this with nothing but a description of itself,
	 * gets back a short code and a poll token, and shows the user where to go.
	 * No credential is issued here and nothing about the account is revealed —
	 * at this point the server does not know whose device this is.
	 *
	 * Always exits.
	 */
	protected static function handle_device_link_begin() {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Device link must use POST method', 'ActionError', 405);
		}

		// This endpoint carries its own bucket. It is polled every few seconds
		// for ten minutes by design, so it cannot share the deliberately tiny
		// failed-auth allowance, and it must not be an unmetered door either.
		$settings = Globalvars::get_instance();
		$limit  = (int)($settings->get_setting('api_device_link_rate_limit_requests') ?: 600);
		$window = (int)($settings->get_setting('api_device_link_rate_limit_window') ?: 3600);
		$state = RequestLogger::rate_limit_state('api_device_link', $limit, $window);
		if (!$state['allowed']) {
			api_rate_limited($state, 'This address', $limit, $window, 'device-link requests');
		}

		require_once(PathHelper::getIncludePath('data/device_links_class.php'));
		require_once(PathHelper::getIncludePath('data/sync_devices_class.php'));

		$params = self::request_params();
		$device_name = trim((string)($params['device_name'] ?? ''));
		$platform    = strtolower(trim((string)($params['platform'] ?? '')));
		$pubkey      = trim((string)($params['device_pubkey'] ?? ''));
		$purpose     = trim((string)($params['purpose'] ?? ''));

		// A ceremony for an app purpose is approved on that purpose's own page
		// and ends in an app credential of it; a purpose with no link page is
		// not linked from a program at all. It carries no vault, so no key.
		$link_page = null;
		if ($purpose !== '') {
			$link_page = AppAccess::linkPage($purpose);
			if ($link_page === null) {
				api_error('This site does not link programs for "' . $purpose . '"', 'ActionError', 400);
			}
			if ($pubkey !== '') {
				api_error('device_pubkey is not taken with a purpose: no vault is handed to an app credential', 'ActionError', 400);
			}
		}

		if ($device_name === '') {
			api_error('A device name is required', 'ActionError', 400);
		}
		if (!in_array($platform, SyncDevice::platforms(), true)) {
			api_error('Platform must be one of: ' . implode(', ', SyncDevice::platforms()), 'ActionError', 400);
		}
		// The public key is optional (a client that will never touch encrypted
		// folders need not have one) but a malformed one is refused rather than
		// stored, so the browser can seal to it without checking first.
		if ($pubkey !== '') {
			$raw = base64_decode($pubkey, true);
			if ($raw === false || strlen($raw) !== XWing::PUBLIC_KEY_BYTES) {
				api_error('device_pubkey must be standard base64 of a ' . XWing::PUBLIC_KEY_BYTES . '-byte X-Wing public key', 'ActionError', 400);
			}
		}

		list($code, $code_nonce) = DeviceLink::issue_code($pubkey);
		$poll_token = bin2hex(random_bytes(32));

		$link = new DeviceLink(NULL);
		$link->set('dlk_code_hash', DeviceLink::hash_code($code));
		$link->set('dlk_poll_token_hash', DeviceLink::hash_token($poll_token));
		$link->set('dlk_device_name', mb_substr($device_name, 0, 64));
		$link->set('dlk_platform', $platform);
		if ($pubkey !== '') {
			$link->set('dlk_device_pubkey', $pubkey);
			$link->set('dlk_code_nonce', $code_nonce);
		}
		if ($purpose !== '') {
			$link->set('dlk_purpose', $purpose);
		}
		$link->set('dlk_request_ip', substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45));
		$link->set('dlk_status', DeviceLink::STATUS_PENDING);
		$link->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() + DeviceLink::TTL_SECONDS));
		$link->save();

		$display_code = substr($code, 0, 4) . '-' . substr($code, 4);

		// The code itself is never logged — it is a bearer credential for the
		// ten minutes it lives.
		RequestLogger::log('api_auth', 'auth/device_link', true, ['status_code' => 200]);

		api_success(array(
			'link_code'    => $display_code,
			'poll_token'   => $poll_token,
			'verify_url'   => LibraryFunctions::get_absolute_url(($link_page ?? '/profile/devices/link') . '?code=' . urlencode($display_code)),
			'expires_time' => $link->get('dlk_expires_time'),
			'poll_after'   => 3,
		), 'Device link opened');
	}

	/**
	 * POST /api/v1/auth/device_link/{poll_token} — collect the outcome.
	 *
	 * While the user has not acted this says `pending` and nothing else. On the
	 * first successful poll after approval it hands over the credential — and
	 * only then — after which the row is scrubbed and further polls report the
	 * ceremony as already claimed. A secret delivered twice is a secret that can
	 * be stolen by whoever polls second.
	 *
	 * POST because collecting is a write: the scrub is what makes the secret
	 * one-time, and a GET never writes.
	 *
	 * Always exits.
	 */
	protected static function handle_device_link_poll($poll_token) {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Device link polling must use POST method', 'ActionError', 405);
		}

		$settings = Globalvars::get_instance();
		$limit  = (int)($settings->get_setting('api_device_link_rate_limit_requests') ?: 600);
		$window = (int)($settings->get_setting('api_device_link_rate_limit_window') ?: 3600);
		$state = RequestLogger::rate_limit_state('api_device_link', $limit, $window);
		if (!$state['allowed']) {
			api_rate_limited($state, 'This address', $limit, $window, 'device-link requests');
		}

		require_once(PathHelper::getIncludePath('data/device_links_class.php'));

		$link = DeviceLink::load_by_poll_token($poll_token);
		// An unknown token and an expired ceremony are the same answer on
		// purpose: neither tells a prober whether a ceremony ever existed.
		if (!$link || !$link->key) {
			api_error('This device link is no longer valid', 'AuthenticationError', 404);
		}

		$status = (string)$link->get('dlk_status');

		if ($status === DeviceLink::STATUS_PENDING) {
			if ($link->is_expired()) {
				api_error('This device link has expired', 'AuthenticationError', 404);
			}
			api_success(array('status' => DeviceLink::STATUS_PENDING, 'poll_after' => 3));
		}

		if ($status === DeviceLink::STATUS_DENIED) {
			api_success(array('status' => DeviceLink::STATUS_DENIED));
		}

		// Approved. A ceremony a signed-in app opened minted nothing: the app
		// keeps its own credential and collects the sealed keys alone, once.
		if ($link->is_bound()) {
			$sealed_many = json_decode((string)$link->get('dlk_sealed_vault_keys'), true);
			$sealed_drive = (string)$link->get('dlk_sealed_vault_key');
			if ((!is_array($sealed_many) || !$sealed_many) && $sealed_drive === '') {
				api_error('This device link has already been claimed', 'AuthenticationError', 409);
			}
			$payload = array(
				'status'    => DeviceLink::STATUS_APPROVED,
				'device_id' => (int)$link->get('dlk_sde_sync_device_id'),
			);
			if ($sealed_drive !== '') {
				$payload['sealed_vault_key'] = $sealed_drive;
			}
			if (is_array($sealed_many) && $sealed_many) {
				$payload['sealed_vault_keys'] = $sealed_many;
			}
			$link->scrub_secrets();
			RequestLogger::log('api_auth', 'auth/device_link/claim', true, [
				'user_id' => (int)$link->get('dlk_usr_user_id'),
				'status_code' => 200,
			]);
			api_success($payload, 'Device keys handed over');
		}

		// Approved. The secret is present only until the first collector takes it.
		$secret = $link->open_secret();
		if ($secret === null) {
			api_error('This device link has already been claimed', 'AuthenticationError', 409);
		}

		require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
		$api_key = new ApiKey((int)$link->get('dlk_apk_api_key_id'), true);
		if (!$api_key->key) {
			api_error('This device link is no longer valid', 'AuthenticationError', 404);
		}

		// A purpose's ceremony minted an app password: the program sends it as
		// the app-access header (X-Joinery-App-Secret) and reaches only that
		// purpose's actions. Nothing else rides along.
		if ($link->purpose() !== null) {
			$link->scrub_secrets();
			RequestLogger::log('api_auth', 'auth/device_link/claim', true, [
				'user_id' => (int)$link->get('dlk_usr_user_id'),
				'status_code' => 200,
			]);
			api_success(array(
				'status'        => DeviceLink::STATUS_APPROVED,
				'purpose'       => $link->purpose(),
				'app_password'  => $secret,
				'credential_id' => (int)$api_key->key,
			), 'Device linked');
		}

		$payload = array(
			'status'     => DeviceLink::STATUS_APPROVED,
			'public_key' => $api_key->get('apk_public_key'),
			'secret_key' => $secret,
			'device_id'  => (int)$link->get('dlk_sde_sync_device_id'),
			'expires_time' => $api_key->get('apk_expires_time'),
		);
		$sealed = $link->get('dlk_sealed_vault_key');
		if ($sealed !== null && $sealed !== '') {
			$payload['sealed_vault_key'] = $sealed;
		}
		// Any other vault the user handed over, {scope: blob}. Drive's stays in
		// sealed_vault_key above, where the shipped sync client reads it.
		$sealed_many = json_decode((string)$link->get('dlk_sealed_vault_keys'), true);
		if (is_array($sealed_many) && $sealed_many) {
			$payload['sealed_vault_keys'] = $sealed_many;
		}

		$link->scrub_secrets();

		RequestLogger::log('api_auth', 'auth/device_link/claim', true, [
			'user_id' => (int)$link->get('dlk_usr_user_id'),
			'status_code' => 200,
		]);

		api_success($payload, 'Device linked');
	}

	/**
	 * GET /api/v1/auth/session — the "who am I / what may I do" call.
	 * Always exits.
	 */
	protected static function handle_session($api_user, $api_entry = null) {
		if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
			api_error('Session endpoint must use GET method', 'ActionError', 405);
		}

		RequestLogger::log('api_auth', 'auth/session', true, [
			'user_id' => $api_user->key,
			'status_code' => 200
		]);

		// 'hold' is what the person owes before the rest of the API answers
		// their own credential (AccountHold): null, or the debt and the page
		// that settles it. An app asks here to learn that a hold is over.
		$summary = self::user_summary($api_user);
		$held_credential = ($api_entry === null || $api_entry->is_session());
		$hold = $held_credential ? AccountHold::owed($api_user) : null;
		$summary['hold'] = $hold === null ? null : array('owed' => $hold['owed'], 'settle' => $hold['settle']);
		api_success($summary);
	}

	/**
	 * POST /api/v1/auth/logout — revoke the presented session key. Machine
	 * keys are revoked from the admin page, never by themselves. Always exits.
	 */
	protected static function handle_logout($api_entry, $api_user) {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Logout must use POST method', 'ActionError', 405);
		}

		// Browser-session principals have no key to revoke — signing out is a
		// website concern (/logout ends the web session and its API access).
		if ($api_entry === null) {
			RequestLogger::log('api_auth', 'auth/logout', false, [
				'user_id' => $api_user->key,
				'status_code' => 403,
				'error_type' => 'AuthenticationError',
				'note' => 'Browser session on logout'
			]);
			api_error('Browser sessions sign out on the website (/logout), not via the API', 'AuthenticationError', 403);
		}

		require_once(PathHelper::getIncludePath('includes/ApiAuth.php'));
		if (!ApiAuth::revokeSessionKey($api_entry)) {
			RequestLogger::log('api_auth', 'auth/logout', false, [
				'user_id' => $api_user->key,
				'status_code' => 403,
				'error_type' => 'AuthenticationError',
				'note' => 'Machine key on logout'
			]);
			api_error('Machine keys cannot log out; revoke them from the admin API Keys page', 'AuthenticationError', 403);
		}

		RequestLogger::log('api_auth', 'auth/logout', true, [
			'user_id' => $api_user->key,
			'status_code' => 200
		]);

		api_success(new stdClass(), 'Session revoked');
	}

	/**
	 * POST /api/v1/auth/web_session — mint a single-use bridge URL so the
	 * app's webview can start a web session derived from this session key.
	 * The webview loads the returned URL; /app_bridge validates the token,
	 * starts an app-context web session for the key's user, and 302s to the
	 * target. An app's own session key only: browser sessions already ARE a web
	 * session, machine keys are integration credentials, not devices, and a
	 * linked computer's key opens Drive alone. Always exits.
	 */
	protected static function handle_web_session($api_entry, $api_user) {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			api_error('Web session endpoint must use POST method', 'ActionError', 405);
		}

		if ($api_entry === null || !$api_entry->opens_web_session()) {
			RequestLogger::log('api_auth', 'auth/web_session', false, [
				'user_id' => $api_user->key,
				'status_code' => 403,
				'error_type' => 'AuthenticationError',
				'note' => $api_entry === null ? 'Browser session on web_session' : 'A key that opens no website session on web_session'
			]);
			api_error('The web-session bridge serves app session keys only', 'AuthenticationError', 403);
		}

		$params = self::request_params();
		$target = $params['target'] ?? '/';

		if (!self::is_valid_bridge_target($target)) {
			api_error('Target must be a same-origin relative path (e.g. /profile/calendar)', 'ActionError', 400);
		}

		// client_app is recorded onto the bridged session for per-app behavior
		// (same normalization as the version handshake in apiv1.php).
		$client_app = '';
		foreach (getallheaders() as $header_name => $header_value) {
			if (str_replace('-', '_', strtolower($header_name)) === 'client_app') {
				$client_app = trim($header_value);
			}
		}

		require_once(PathHelper::getIncludePath('data/app_bridge_tokens_class.php'));
		$mint = AppBridgeToken::Mint($api_entry, $target, $client_app);

		// The token plaintext is never logged — it appears only in this response.
		RequestLogger::log('api_auth', 'auth/web_session', true, [
			'user_id' => $api_user->key,
			'status_code' => 200
		]);

		api_success(array(
			'bridge_url' => '/app_bridge?token=' . $mint['token'],
			'expires_in' => AppBridgeToken::TTL_SECONDS,
		), 'Bridge token minted');
	}

	/**
	 * Whether a bridge target is a safe same-origin relative path: rooted at
	 * '/', no scheme or host (rejects absolute and protocol-relative URLs),
	 * no backslashes or raw control characters/spaces.
	 */
	protected static function is_valid_bridge_target($target) {
		if (!is_string($target) || $target === '' || strlen($target) > 512) {
			return false;
		}
		if (!SessionControl::is_local_path($target)) {
			return false;
		}
		$parts = parse_url($target);
		if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
			return false;
		}
		return true;
	}

	/**
	 * The user/tier summary shared by login and session responses: identity,
	 * permission, subscription tier, and tier feature flags.
	 */
	protected static function user_summary($user) {
		require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
		$tier = SubscriptionTier::GetUserTier($user->key);

		$tier_summary = NULL;
		if ($tier) {
			$features = json_decode($tier->get('sbt_features') ?: '{}', true);
			$tier_summary = array(
				'subscription_tier_id' => $tier->key,
				'name' => $tier->get('sbt_name'),
				'display_name' => $tier->get('sbt_display_name'),
				'tier_level' => (int)$tier->get('sbt_tier_level'),
				'features' => is_array($features) ? $features : new stdClass(),
			);
		}

		return array(
			'user_id' => $user->key,
			'first_name' => $user->get('usr_first_name'),
			'last_name' => $user->get('usr_last_name'),
			'display_name' => $user->display_name(),
			'email' => $user->get('usr_email'),
			'username' => $user->get('usr_username'),
			'permission' => (int)$user->get('usr_permission'),
			'tier' => $tier_summary,
		);
	}

	/**
	 * Request parameters from the JSON body when present, else form data —
	 * the same convention as the action endpoint.
	 */
	protected static function request_params() {
		$raw_input = file_get_contents('php://input');
		$json_params = json_decode($raw_input, true);
		return is_array($json_params) ? $json_params : $_POST;
	}
}

?>
