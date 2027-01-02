<?php
/**************************************
CHECKS FOR THE NEEDED PERMISSIONS TO VIEW THE PAGE AND REDIRECTS
TO A LOGIN PAGE IF NOT
***************************************/
require_once(__DIR__ . '/PathHelper.php');
require_once(__DIR__ . '/DbConnector.php');
require_once(__DIR__ . '/LibraryFunctions.php');

require_once(PathHelper::getIncludePath('data/logins_class.php'));

class DisplayMessage {

	const MESSAGE_ANNOUNCEMENT = 1;
	const MESSAGE_WARNING = 2;
	const MESSAGE_ERROR = 3;

	const MESSAGE_DISPLAY_GLOBAL = 1;
	const MESSAGE_DISPLAY_IN_PAGE = 2;

	public $message; // message text
	public $message_title; // message text
	public $page_regex;  // NULL for any,	DEFAULT NULL
	public $display_type; // MESSAGE_ANNOUNCEMENT, MESSAGE_WARNING, MESSAGE_ERROR, DEFAULT ANNOUNCEMENT
	public $display_location; // MESSAGE_DISPLAY_GLOBAL, MESSAGE_DISPLAY_IN_PAGE, DEFAULT IN PAGE
	public $identifier; // OPTIONAL, FOR INDICATING WHERE THE ERROR IS TO DISPLAY ON THE PAGE, DEFAULT NULL

	/**
	 * Whether this message is spent once it has been shown. TRUE for the
	 * ordinary one-shot message; FALSE for one that should keep appearing
	 * until something else removes it. The author's intent, fixed at
	 * construction.
	 */
	public $clearable;

	/**
	 * Whether this message has actually been rendered to a page yet. The
	 * runtime fact, and a different question from $clearable — which is why
	 * they are separate fields. Reading a message must not spend it; only
	 * showing it does.
	 */
	public $shown = FALSE;

	/**
	 * The err_general_errors row behind an error message, when there is one.
	 * An error message's "Report a problem" link carries it, so the report
	 * names the exact error; without it the report page captures the page
	 * and the message instead.
	 */
	public $error_ref = NULL;

	function __construct($message, $message_title, $page_regex=NULL, $display_type=DisplayMessage::MESSAGE_ANNOUNCEMENT, $display_location=DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, $identifier=NULL, $clearable=TRUE) {
		$this->message = $message;
		$this->message_title = $message_title;
		$this->page_regex = self::normalize_page_regex($page_regex);
		$this->display_type = $display_type;
		$this->display_location = $display_location;
		$this->identifier = $identifier;
		$this->clearable = $clearable;
		$this->shown = FALSE;
	}

	/**
	 * The page filter, as a pattern get_messages() can actually match with.
	 *
	 * The field is a regex, but "show this on that page" is naturally written
	 * as the page's own URL — and an undelimited string is not a pattern:
	 * preg_match refuses it, so the message matches nothing, is never shown,
	 * is never spent, and warns once per page load for the rest of the
	 * session. A value that does not compile is therefore read as the URL it
	 * looks like, and becomes a pattern anchored on that URL's path — the
	 * query string names which row or mailbox, and must not have to match.
	 */
	public static function normalize_page_regex($page_regex) {
		if ($page_regex === NULL || $page_regex === '') {
			return $page_regex;
		}
		$pattern = (string)$page_regex;
		if (@preg_match($pattern, '') !== FALSE) {
			return $pattern;
		}
		$path = (string)parse_url($pattern, PHP_URL_PATH);
		if ($path === '') {
			$path = $pattern;
		}
		return '~^' . preg_quote($path, '~') . '~';
	}

	function get_message_class() {
		if($this->display_type == DisplayMessage::MESSAGE_ANNOUNCEMENT) {
			return 'success';
		} else if($this->display_type == DisplayMessage::MESSAGE_WARNING) {
			return 'warn';
		} else if($this->display_type == DisplayMessage::MESSAGE_ERROR) {
			return 'error';
		}
	}

	/**
	 * The "Report a problem" link that follows an error message, or '' for
	 * any other kind of message and for a guest (who cannot send a report).
	 */
	function report_link_html() {
		if ($this->display_type != DisplayMessage::MESSAGE_ERROR) {
			return '';
		}
		$text = trim(strip_tags(html_entity_decode((string)$this->message, ENT_QUOTES, 'UTF-8')));
		return ErrorReference::reportLinkHtml($this->error_ref ? intval($this->error_ref) : NULL, $text);
	}
}

/**
 * @version 1.55 - no session opens on an account nobody signed up with while the site takes no sign-ups
 *   (User::waits_for_sign_ups()), but an administrator's Log in as user
 * @version 1.54 - a bridged session ends once its key no longer opens website sessions (ApiKey::opens_web_session)
 * @version 1.53 - form_stepup(): what a page tells its forms about the confirmation they need; a remembered sign-in waits
 *   through Login2fa::leavePending(); a confirmation is kept by the session's fingerprint, never its id
 * @version 1.52 - signing in closes the vault window of whoever was signed in here before
 * @version 1.51 - end_other_sessions() keeps the browser whose own page asked for it through the API, and never one the
 *   account's sign-outs had already ended
 * @version 1.50 - the recovery gate comes before the setup wizard, which cannot set up the app it asks for
 * @version 1.49 - set_api_user() moves the person behind the request (get_user_id(TRUE)) with the account it runs as
 * @version 1.48 - a staff session used from another network is signed out before it answers (end_staff_session_elsewhere())
 * @version 1.47 - a step-up marker counts only for the account that confirmed (pks_purpose); set_api_user() keeps the
 *                state its first call stored and puts it back when the request ends
 * @version 1.46 - only_touch_factors(): the account's only second factor is a key that can be touched and no more
 * @version 1.45 - DNS account recovery: must_enroll_after_recovery() gate; a remembered sign-in is not asked the factor while
 *                the waiver runs; an administrator's session opening and a factor confirmed stop a waiting recovery
 * @version 1.44 - every session id change goes through SessionGuard::rotate(); a request sent no session cookie is
 *                sent no API token cookie either; api_csrf_token_is_new() says the session began with this request
 * @version 1.43 - a browser that signed in to an account is known to it (kd cookie: mark_known_device(),
 *   has_known_device_cookie()); the sign-in form counts its wrong passwords apart from a stranger's
 * @version 1.42 - a visitor event records a page only at an address a browser could have sent
 *   (is_recordable_page()); the unused is_valid_page() is gone. A campaign tag that is an array, broken
 *   UTF-8 or over 255 characters no longer fails the page.
 * @version 1.41 - the stored return (set_return(), get_return()) is a path on this site or nothing; is_local_path()
 *                is public, the one test for a redirect address a request supplied
 * @version 1.40 - the remember-me sign-in reads the account's address list (usr_allowed_ips), as the form does;
 *                is_safe_return() is same_site_return()'s test, so a backslash or control character is refused
 * @version 1.39 - no navigation gate applies to a page_probe viewer (the admin second-factor gate turned every admin probe away)
 * @version 1.38 - a remember-me cookie lasts 30 days and carries the proof that its sign-in proved the second
 *                factor; carrying that sign-in on asks nothing (every_login asks at each sign-in, not each session)
 * @version 1.37 - must_change_password() also asks, over HTTPS only, for a password that crossed plain http
 *                 (usr_password_exposed_time, PlainHttpPassword); end_other_sessions() can keep no remembered
 *                 device, and then closes every vault window and gives this browser a new session id
 * @version 1.36 - the domain-move gate: an account holding a passkey made for another domain and no working
 *                second factor adds a new one before anything else (must_reenroll_after_domain_move)
 * @version 1.35 - the admin second-factor gate lets /services_connected through (the wizard's Connect return)
 * @version 1.34 - the setup-wizard gate asks shouldInterrupt() before interruptExempt(), so plugins' quiet pages are loaded when read
 * @version 1.33 - the setup-wizard interrupt remembers the page it took someone from (SetupSteps::rememberDestination)
 * @version 1.32 - set_return() and the sign-in session regenerate are safe on the command line (no REQUEST_URI, output already sent); a vault that fails to close on a network change is recorded
 * @version 1.31 - save_visitor_event() takes a visitor id, for a conversion that completes in another browser
 * @version 1.30 - reviewer2 F1-2..F1-5: a password-started pending factor is never replaced by the cookie's; the
 *                stash records no return (the divert says where to come back to, or nothing, so /profile);
 *                check_permission's return is the page asked for, read before the session's is set, and only
 *                for a GET to a page; logout while a remembered sign-in is pending removes its token; a gated
 *                POST's form fields are never stored as the return, only the page and its own query (R1-1)
 * @version 1.29 - a remembered sign-in that owes a second factor no longer diverts every page to /verify-totp: a
 *                public page renders signed out, and only a page that needs a member (check_permission) or the
 *                sign-in form sends the visitor to prove the factor (divert_to_pending_factor())
 * @version 1.28 - a sign-in remembered by cookie that stops for a second factor returns to the page that was asked
 *                for (pending_return_for_request()), not /profile: the session is new, so no return was saved yet
 * @version 1.27 - sessions start through SessionGuard::start() (unseal_daemon.md C4)
 * @version 1.26 - get_formfields()/get_formfields_array() unserialize with allowed_classes => false: the
 *                fields are strings and arrays, and an object planted in the session must not run its
 *                magic methods in the reader's request (v1_key_retirement C2)
 * @version 1.25 - save_visitor_event() records nothing when the visitor_statistics setting is off
 *                (visitor_statistics_on()); A/B test counters still flush; a visitor event keeps no IP address
 * @version 1.24 - a machine account holds no website session: store_session_variables() refuses it and
 *                 validate_account_standing() signs out one marked mid-session (machine_accounts.md)
 * @version 1.23 - save_formfields() never keeps a password, card, token or secret field in the session
 * @version 1.22 - the terms gate asks only for terms the person owes (TermsOwed): none on a site with no
 *                 terms, none for a self-hosted site's operators, getjoinery's for a hosted site's
 * @version 1.21 - check_permission() sets its 401 with http_response_code() and throws with code 401, which
 *                ErrorStatus answers: a raw HTTP/ status line made the error handler's own http_response_code()
 *                warn on every refused page under PHP 8.5
 * @version 1.20 - the Secure flag on the session cookie and on every set_secure_cookie() cookie asks LibraryFunctions::isSecure(),
 *                which believes forwarding headers only from a proxy we know
 * @version 1.19 - check_permission() takes a level or class:verb and asks Access; the staff tests ask
 *                Access::staffLevel(); store_session_variables() lost its unused 'admin' mode, which set level 10
 * @version 1.18 - logout() marks both session checks done before its own identity calls: the account-standing
 *                check ran inside a logout the app-key check had begun, ended the session there, and the
 *                outer call's session_destroy() then found none; it destroys only an active session
 * @version 1.17 - the trusted-device key is read sealed (User::second_factor_hmac_key()); set_api_user() takes the level the API request was authorized at, so a browser-credential
 *   action runs at the session's level, not the stored one
 * @version 1.16 - crawlerDetect() names JoineryEdgeProbe, the management node timing a site through its edge and
 *                direct (specs/slow_request_diagnosis_words.md WP5): a measurement, never a visitor
 * @version 1.15 - a session whose account no longer exists ends without writing a logout row, a vault audit
 *                 row or token cleanup against the missing user (logout(true))
 * @version 1.14 - a visitor event and its A/B counters, and logout's cleanup (this device's remember-me token, its push
 *                 destination), are the server's own writes (server_initiated_write), so a page view may make them
 * @version 1.13 - the session's network check covers IPv6 (a /32) beside IPv4 (a /16), keeping one
 *                 address per family (the first use of the other family is let through), and the address it reads is the auth-grade one, so a
 *                 forged forwarding header cannot pass it; the Cloudflare edge check uses
 *                 IpAddress::inPrefix
 * @version 1.12 - remember-me tokens are written as one column, so an unrelated invalid field cannot fail a sign-in
 * @version 1.11 - a real password change signs out the account's other sessions and forgets its other
 *                 remembered devices (end_other_sessions(), usr_session_generation)
 * @version 1.10 - a signed-in session whose account is deleted or disabled is signed out at its next
 *                 identity question (validate_account_standing()); save_visitor_event() no longer warns
 *                 when the session was signed out earlier in the request
 * @version 1.9 - signing out retires this browser's push notifications (PushSender::retire_device)
 * @version 1.8 - an owed password change or terms acceptance holds the person on its own page:
 *                no later gate runs there. Every signed-in page runs the gates, and the
 *                terms gate sent a fresh install's admin off /change-password-required while
 *                the password gate sent them back (and the wizard gate did the same to
 *                /terms-accept), so a new site's admin could not sign in.
 * @version 1.7 - DisplayMessage carries an optional error reference and renders the
 *                "Report a problem" link that follows an error message (specs/implemented/bug_reports.md)
 * @version 1.6 - the vault re-enrollment gate's message says what the factor is for: signing
 *                in to an account that holds a vault, never opening the vault
 * @version 1.5 - the vault re-enrollment gate's message states the rule (a vault needs a
 *                second factor) instead of claiming an administrator reset;
 *                forget_vault_posture() for a vault created mid-session;
 *                enforce_navigation_gates(), which RouteHelper also runs for every
 *                signed-in page, so no page skips the gates
 * @version 1.4 - mail's protection level and hardening add-ons add no navigation gate: an account
 *                holding a hardened mail domain needs no second factor beyond what it chooses to enroll
 * @version 1.3 - the page_probe session: a request from this machine carrying a one-time probe token runs as
 *                the probe's viewer for that request only (PageProbe), with no cookie and no PHP session
 * @version 1.2 - clear_return() empties the post-login destination; set_return() with nothing
 *                stores the current request, so it was never a way to clear the slot
 * @version 1.1 - The Cloudflare edge ranges are read from includes/cloudflare_ip_ranges.txt,
 *                the one list the installer also reads (B2); a request with no User-Agent
 *                header reads as an empty agent, which crawlerDetect() already treats as a
 *                crawler (B4.1) (specs/post_release_fleet_defects.md).
 */
class SessionControl{

	// Mirror of VisitorEvent::TYPE_PAGE_VIEW so save_visitor_event() can branch
	// on page-view vs conversion without requiring the VisitorEvent class here
	// (SessionControl is always pre-loaded; VisitorEvent is not).
	const TYPE_PAGE_VIEW = 1;

	private static $instance;
	var $currpermissioncheck;
	private $api_csrf_token_minted = false;

	private function __construct(){
		// No web session in CLI: there is no cookie, no browser, and nothing to
		// persist. Actor identity for CLI workers (e.g. recipe runs) is set
		// in-memory via set_api_user(), which manipulates $_SESSION directly and
		// needs no started session. Starting a real session here only creates a
		// throwaway session file and emits "headers already sent" warnings once
		// anything has printed to stdout. php_sapi_name() is set by the runtime,
		// never by request input, and is never 'cli' under a web server — so this
		// branch can never affect a real HTTP request's authentication.
		if (php_sapi_name() === 'cli') {
			if (!isset($_SESSION)) $_SESSION = array();
			return;
		}

		// The page_probe session (includes/PageProbe.php): a request from this
		// machine carrying a one-time probe token runs as the probe's viewer
		// for this request only — no cookie read or written, no PHP session
		// started, nothing persisted. Anything that is not exactly a claimed
		// probe falls through to the ordinary session below.
		if (isset($_SERVER[PageProbe::HEADER])) {
			$probe = PageProbe::claim_request();
			if ($probe !== null) {
				$_SESSION = $probe;
				$_SESSION['saved_messages'] = array();
				return;
			}
		}

		// Set secure session cookie parameters before starting the session
		// A proxy's forwarding headers count only from a proxy we know (isSecure()).
		$is_secure = LibraryFunctions::isSecure();
		// Keep server-side session files alive for 2 hours so idle carts survive.
		// The default php.ini gc_maxlifetime of 1440 s (24 min) was silently
		// expiring sessions while the browser still held a valid cookie.
		ini_set('session.gc_maxlifetime', 7200);
		// samesite=Lax is stated rather than inherited from the browser default,
		// which differs by browser and version. Lax and not Strict because
		// sign-in links, payment-gateway returns and password reset links all
		// arrive as top-level navigation from another site and must find the
		// session; Lax withholds the cookie from cross-site POSTs, which is the
		// case worth stopping. It does NOT cover cross-site GET navigation,
		// which is why an action a user triggers is a POST button rather than a
		// link (PublicPageBase::renderActionEntry).
		session_set_cookie_params([
			'lifetime' => 0,
			'path'     => '/',
			'secure'   => $is_secure,
			'httponly' => true,
			'samesite' => 'Lax',
		]);
		SessionGuard::start();
		self::shadow_verify_form_csrf();
		if(!isset($_SESSION['saved_messages'])) {
			$_SESSION['saved_messages'] = array();
		}
		
		$this->get_uniqid();
		$this->sync_api_csrf_cookie();

		if (isset($_SESSION['loggedin']) && $_SESSION['loggedin']) {
			// If the user is logged in, don't do anything else
			return;
		} else {
			// If not, try to pull their info from a cookie
			$this->get_user_from_cookie();
		}
	}

	public function get_uniqid(){
		if(!isset($_SESSION['uniqid']) || !$_SESSION['uniqid']){
			$_SESSION['uniqid'] = uniqid();
		}
		return $_SESSION['uniqid'];
	}

	/**
	 * Mirror the session's API CSRF token into a JS-readable cookie. Pages
	 * served from the static page cache are shared HTML with no per-visitor
	 * meta tag, so guest-reachable page JS reads the token from this cookie
	 * instead (docs/api.md § Authentication). Distribution only — ApiAuth
	 * validates the X-Joinery-Csrf header against the raw session value,
	 * never against this cookie, so the cookie is not a trust anchor.
	 */
	private function sync_api_csrf_cookie() {
		// A request given a session of its own and no cookie for it
		// (SessionGuard::start()) must not hand the browser that session's
		// token either: it would replace the token of the session the browser
		// really holds.
		if (headers_sent() || SessionGuard::cookieWithheld()) {
			return;
		}
		$token = $this->get_api_csrf_token();
		if (!isset($_COOKIE['joinery_api_csrf']) || $_COOKIE['joinery_api_csrf'] !== $token) {
			$this->set_secure_cookie('joinery_api_csrf', $token, 0, false, 'Lax');
			$_COOKIE['joinery_api_csrf'] = $token;
		}
	}

	/**
	 * Re-open a session previously released with session_write_close() so
	 * $_SESSION writes persist again. Used by API actions declaring
	 * auth.session_write (the browser credential releases the session lock
	 * right after reading identity — see ApiAuth::authenticateBrowserSession).
	 * The restart reuses the request's existing session id; use_cookies is
	 * suppressed so no redundant session-id Set-Cookie is emitted.
	 */
	public function reopen() {
		if (php_sapi_name() === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
			return;
		}
		SessionGuard::start(['use_cookies' => 0]);
	}

	public function send_emails() {
		return !isset($_SESSION['send_emails']) || $_SESSION['send_emails'];
	}

	/**
	 * Set a cookie with modern security attributes
	 * Compatible with PHP 7.3+ (uses options array for SameSite support)
	 *
	 * @param string $name Cookie name
	 * @param string $value Cookie value
	 * @param int $expires Expiration timestamp
	 * @param bool $httponly Whether cookie is HTTP only (default true)
	 * @param string $samesite SameSite attribute: 'Strict', 'Lax', or 'None' (default 'Lax')
	 * @return bool Success
	 */
	private function set_secure_cookie($name, $value, $expires, $httponly = true, $samesite = 'Lax') {
		$secure = $this->is_secure_connection();

		// SameSite=None requires Secure flag
		if ($samesite === 'None' && !$secure) {
			$samesite = 'Lax';
		}

		// PHP 7.3+ supports options array with samesite
		if (version_compare(PHP_VERSION, '7.3.0', '>=')) {
			return setcookie($name, $value, [
				'expires' => $expires,
				'path' => '/',
				'domain' => '',
				'secure' => $secure,
				'httponly' => $httponly,
				'samesite' => $samesite
			]);
		}

		// Fallback for PHP < 7.3 (no SameSite support)
		return setcookie($name, $value, $expires, '/', '', $secure, $httponly);
	}

	/**
	 * Delete a cookie by setting expiration in the past
	 *
	 * @param string $name Cookie name
	 * @return bool Success
	 */
	private function delete_cookie($name) {
		return $this->set_secure_cookie($name, '', time() - 3600, true, 'Lax');
	}

	/**
	 * Determine if current connection is secure (HTTPS)
	 *
	 * @return bool
	 */
	private function is_secure_connection() {
		// A proxy's forwarding headers count only from a proxy we know.
		return LibraryFunctions::isSecure();
	}

	/** How long a remember-me cookie keeps a sign-in going: fixed from its issue, never renewed. */
	const REMEMBER_DAYS = 30;

	/**
	 * Remember this browser's sign-in. $factor_proven says the sign-in was
	 * completed with the second factor: the token's row then carries that proof
	 * (remember_factor_proof()), and a sign-in carried on from it later is the
	 * same sign-in going on, so the factor is not asked again. A remember-me
	 * cookie is not a new sign-in; "every login" asks at every sign-in.
	 */
	public function save_user_to_cookie(bool $factor_proven = false) {
		if (!$this->get_user_id()) return;

		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$user = new User($this->get_user_id(), TRUE);

		// Generate cryptographically secure random token (64 hex chars)
		$raw_token = bin2hex(random_bytes(32));
		$token_hash = hash('sha256', $raw_token);
		$expires = time() + (self::REMEMBER_DAYS * 24 * 60 * 60);
		$proof = null;
		if ($factor_proven) {
			// The key trusted devices are signed with, minted here if this is the
			// first thing to need it. Removing a factor rotates it, which voids
			// every proof made with the old one.
			$user->ensure_second_factor_hmac_key();
			$proof = self::remember_factor_proof($user, $token_hash);
		}

		$entry = [
			'hash'    => $token_hash,
			'expires' => $expires,
			'created' => time(),
		];
		if ($proof !== null) {
			$entry['factor'] = $proof;
		}

		// Appended, and the expired ones pruned, in one statement: a read here and
		// a write later would put back rows a password change dropped in between,
		// proofs and all.
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE usr_users SET usr_remember_tokens =
				COALESCE((SELECT jsonb_agg(e) FROM jsonb_array_elements(
						CASE WHEN jsonb_typeof(usr_remember_tokens) = 'array' THEN usr_remember_tokens ELSE '[]'::jsonb END) e
					WHERE jsonb_typeof(e) = 'object' AND (e->>'expires') ~ '^[0-9]+$' AND (e->>'expires')::bigint > ?), '[]'::jsonb)
					|| jsonb_build_array(?::jsonb)
			 WHERE usr_user_id = ?
			 RETURNING usr_remember_tokens");
		$q->execute(array(time(), json_encode($entry), (int)$user->key));
		self::forget_user((int)$user->key);
		$stored = $q->fetchColumn();
		if ($stored !== false) {
			$user->set_as_stored('usr_remember_tokens', $stored);
		}

		$this->set_secure_cookie('tt', $raw_token, $expires);
	}

	public function save_session_item($key, $value) {
		$_SESSION['temporary_storage'][$key] = $value;
	}

	public function get_saved_item($key) {
		if (isset($_SESSION['temporary_storage'][$key])) {
			return $_SESSION['temporary_storage'][$key];
		}
		return array();
	}

	static function getOS() {

		$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

		$os_platform  = "Unknown OS Platform";

		$os_array     = array(
							  '/windows nt 10/i'      =>  'Windows 10',
							  '/windows nt 6.3/i'     =>  'Windows 8.1',
							  '/windows nt 6.2/i'     =>  'Windows 8',
							  '/windows nt 6.1/i'     =>  'Windows 7',
							  '/windows nt 6.0/i'     =>  'Windows Vista',
							  '/windows nt 5.2/i'     =>  'Windows Server 2003/XP x64',
							  '/windows nt 5.1/i'     =>  'Windows XP',
							  '/windows xp/i'         =>  'Windows XP',
							  '/windows nt 5.0/i'     =>  'Windows 2000',
							  '/windows me/i'         =>  'Windows ME',
							  '/win98/i'              =>  'Windows 98',
							  '/win95/i'              =>  'Windows 95',
							  '/win16/i'              =>  'Windows 3.11',
							  '/macintosh|mac os x/i' =>  'Mac OS X',
							  '/mac_powerpc/i'        =>  'Mac OS 9',
							  '/linux/i'              =>  'Linux',
							  '/ubuntu/i'             =>  'Ubuntu',
							  '/iphone/i'             =>  'iPhone',
							  '/ipod/i'               =>  'iPod',
							  '/ipad/i'               =>  'iPad',
							  '/android/i'            =>  'Android',
							  '/blackberry/i'         =>  'BlackBerry',
							  '/webos/i'              =>  'Mobile'
						);

		foreach ($os_array as $regex => $value)
			if (preg_match($regex, $user_agent))
				$os_platform = $value;

		return $os_platform;
	}	
	
	static function getBrowser() {

		$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

		$browser        = "Unknown Browser";

		$browser_array = array(
								'/msie/i'      => 'Internet Explorer',
								'/firefox/i'   => 'Firefox',
								'/safari/i'    => 'Safari',
								'/chrome/i'    => 'Chrome',
								'/edge/i'      => 'Edge',
								'/opera/i'     => 'Opera',
								'/netscape/i'  => 'Netscape',
								'/maxthon/i'   => 'Maxthon',
								'/konqueror/i' => 'Konqueror',
								'/mobile/i'    => 'Handheld Browser'
						 );

		foreach ($browser_array as $regex => $value)
			if (preg_match($regex, $user_agent))
				$browser = $value;

		return $browser;
	}	
	
	
	public function crawlerDetect($USER_AGENT){
		if (empty($USER_AGENT)) return true;

		$crawlers = array(
			'Googlebot', 'AdsBot-Google', 'Mediapartners-Google', 'FeedFetcher-Google',
			'bingbot', 'msnbot', 'BingPreview',
			'Slurp', 'Yahoo',
			'Baiduspider', 'YandexBot', 'YandexImages', 'DuckDuckBot', 'DuckDuckGo',
			'facebookexternalhit', 'Facebot', 'Twitterbot', 'LinkedInBot', 'Slackbot',
			'Discordbot', 'TelegramBot', 'WhatsApp', 'Pinterestbot', 'Applebot',
			'AhrefsBot', 'SemrushBot', 'MJ12bot', 'DotBot', 'PetalBot', 'SeznamBot',
			'DataForSeoBot', 'BLEXBot', 'SiteAuditBot', 'Screaming Frog',
			'HeadlessChrome', 'PhantomJS', 'Lighthouse', 'PageSpeed',
			'curl/', 'Wget', 'python-requests', 'python-urllib', 'Go-http-client', 'Java/',
			'crawler', 'spider', 'bot/', 'bot ', 'Bot/', 'Bot ', 'archiver',
			'W3C_Validator', 'feedparser',
			// The management node timing this site through its edge and direct
			// (EdgeOriginProbe): a measurement, never a visitor.
			'JoineryEdgeProbe',
		);

		foreach ($crawlers as $pattern) {
			if (stripos($USER_AGENT, $pattern) !== false) return true;
		}
		return false;
	}
	
	/**
	 * Whether a request address is recorded as a page in visitor statistics.
	 * A browser sends a path as printable ASCII with markup characters and
	 * spaces percent-encoded, so a path holding anything else was typed by a
	 * program and is not a page anyone visited.
	 */
	public static function is_recordable_page($path): bool {
		return is_string($path)
			&& strlen($path) <= 254
			&& (bool)preg_match('#^/[\x21-\x7E]*$#', $path)
			&& strpbrk($path, '<>"`') === false;
	}

	//TYPES:  1= WEB HIT, 3..8 = conversion/diagnostic events — see VisitorEvent::TYPE_* constants
	/** Whether the site records built-in visitor statistics (the visitor_statistics setting). */
	public static function visitor_statistics_on(): bool {
		return (string)Globalvars::get_instance()->get_setting('visitor_statistics') !== '0';
	}

	/**
	 * Record a visitor event for this session's visitor, or for $visitor_id
	 * when given: a conversion that completes in another browser (a mailing
	 * list's confirmation link) is credited to the visitor who asked.
	 */
	public function save_visitor_event($type=1, $is_404=FALSE, $ref_type=NULL, $ref_id=NULL, $meta=NULL, $visitor_id=NULL){
		// A session signed out earlier in this request has no uniqid left.
		$this->get_uniqid();
		
		//IF A CRAWLER EXIT
		if($this->crawlerDetect($_SERVER['HTTP_USER_AGENT'] ?? '')){
			return false;
		}
		
		//TURN OFF 404 PAGES
		if($is_404){
			return false;
		}		
		// The address as the front door left it (RouteHelper: one spelling),
		// without its query, and only one a browser could have sent. An event
		// recorded outside a request (a scheduled task) has no address.
		$page = (string)strtok((string)($_SERVER["REQUEST_URI"] ?? ''), '?');
		if($page !== '' && !self::is_recordable_page($page)){
			return false;
		}
		
		
		$source = NULL;
		$campaign = NULL;
		$medium = NULL;
		$content = NULL;
		if(!empty($_SERVER['QUERY_STRING'])){
			parse_str($_SERVER['QUERY_STRING'], $qvars);
			foreach ($qvars as $qvar=>$qval){
				// A tag is text that fits its column: not an array (utm_source[]=x),
				// not broken UTF-8, and at most 255 characters.
				if(!is_string($qval) || !mb_check_encoding($qval, 'UTF-8')){
					continue;
				}
				$qval = mb_substr($qval, 0, 255, 'UTF-8');
				if($qvar == 'vs' || $qvar == 'utm_source'){
					$source = $qval;
				}
				else if($qvar == 'vc' || $qvar == 'utm_campaign'){
					$campaign = $qval;
				}
				else if($qvar == 'vm' || $qvar == 'utm_medium'){
					$medium = $qval;
				}
				else if($qvar == 'vt' || $qvar == 'utm_content'){
					$content = $qval;
				}
			}
		}

		// First-touch session stickiness: preserve the UTM that introduced this visitor
		// so conversion events fired later in the session can attribute correctly.
		if ($source   && empty($_SESSION['utm_source']))   $_SESSION['utm_source']   = $source;
		if ($campaign && empty($_SESSION['utm_campaign'])) $_SESSION['utm_campaign'] = $campaign;
		if ($medium   && empty($_SESSION['utm_medium']))   $_SESSION['utm_medium']   = $medium;
		if ($content  && empty($_SESSION['utm_content']))  $_SESSION['utm_content']  = $content;

		// For non-page-view events (conversions fired from POST handlers with empty
		// query strings), fall back to session UTM so the conversion row is attributed.
		// Page views stay landing-only — UTM describes the arrival, not subsequent nav.
		if ($type !== self::TYPE_PAGE_VIEW) {
			if (!$source   && !empty($_SESSION['utm_source']))   $source   = $_SESSION['utm_source'];
			if (!$campaign && !empty($_SESSION['utm_campaign'])) $campaign = $_SESSION['utm_campaign'];
			if (!$medium   && !empty($_SESSION['utm_medium']))   $medium   = $_SESSION['utm_medium'];
			if (!$content  && !empty($_SESSION['utm_content']))  $content  = $_SESSION['utm_content'];
		}

		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		// Statistics off: no row, but A/B tests run on their own switch and keep counting.
		if (!self::visitor_statistics_on()) {
			if (class_exists('AbTest')) {
				SystemBase::server_initiated_write(function () use ($type) {
					AbTest::flush_request_accounting($type);
				});
			}
			return false;
		}

		$sql = 'INSERT INTO vse_visitor_events (vse_visitor_id, vse_usr_user_id, vse_type, vse_page, vse_referrer, vse_source, vse_campaign, vse_medium, vse_content, vse_is_404, vse_ref_type, vse_ref_id, vse_meta)
		VALUES (:vse_visitor_id, :vse_usr_user_id, :vse_type, :vse_page, :vse_referrer, :vse_source, :vse_campaign, :vse_medium, :vse_content, :vse_is_404, :vse_ref_type, :vse_ref_id, :vse_meta)';

		$referer = '';
		if(isset($_SESSION['HTTP_REFERER'])){
			$referer = $_SESSION['HTTP_REFERER'];
		}

		// Observation: what was viewed, recorded on whatever request it was,
		// views included. So are the A/B counters below.
		SystemBase::server_initiated_write(function () use ($dbhelper, $dblink, $sql, $type, $page, $referer, $source, $campaign, $medium, $content, $is_404, $ref_type, $ref_id, $meta, $visitor_id) {
		try{
			$q = $dblink->prepare($sql);
			$q->bindValue(':vse_visitor_id', ($visitor_id !== NULL && $visitor_id !== '') ? (string)$visitor_id : $_SESSION['uniqid'], PDO::PARAM_STR);
			$q->bindValue(':vse_usr_user_id', $this->get_user_id(), PDO::PARAM_INT);
			$q->bindValue(':vse_type', $type, PDO::PARAM_INT);
			$q->bindValue(':vse_page', $page, PDO::PARAM_STR);
			$q->bindValue(':vse_referrer', $referer, PDO::PARAM_STR);
			$q->bindValue(':vse_source', $source, PDO::PARAM_STR);
			$q->bindValue(':vse_campaign', $campaign, PDO::PARAM_STR);
			$q->bindValue(':vse_medium', $medium, PDO::PARAM_STR);
			$q->bindValue(':vse_content', $content, PDO::PARAM_STR);
			$q->bindValue(':vse_is_404', $is_404, PDO::PARAM_INT);
			$q->bindValue(':vse_ref_type', $ref_type, $ref_type === NULL ? PDO::PARAM_NULL : PDO::PARAM_STR);
			$q->bindValue(':vse_ref_id', $ref_id, $ref_id === NULL ? PDO::PARAM_NULL : PDO::PARAM_INT);
			$q->bindValue(':vse_meta', $meta, $meta === NULL ? PDO::PARAM_NULL : PDO::PARAM_STR);
			$success = $q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		// A/B testing: flush trial + reward counters for this request. The
		// bandit piggybacks on this pipeline so all counter updates inherit
		// the bot filter above.
		if (class_exists('AbTest')) {
			AbTest::flush_request_accounting($type);
		}
		});
	}

	public function get_user_from_cookie() {
		if (empty($_COOKIE['tt'])) return FALSE;

		$raw_token = $_COOKIE['tt'];

		// Validate format — must be exactly 64 hex chars
		if (!preg_match('/^[0-9a-f]{64}$/', $raw_token)) {
			$this->delete_cookie('tt');
			return FALSE;
		}

		$token_hash = hash('sha256', $raw_token);

		// Find the user whose token array contains this hash
		$dbconnector = DbConnector::get_instance();
		$dblink = $dbconnector->get_db_link();
		try {
			$sql = "SELECT usr_user_id FROM usr_users
					WHERE usr_remember_tokens IS NOT NULL
					AND usr_remember_tokens::jsonb @> :token_search::jsonb
					AND usr_delete_time IS NULL";
			$q = $dblink->prepare($sql);
			$q->bindValue(':token_search', json_encode([['hash' => $token_hash]]), PDO::PARAM_STR);
			$q->execute();
			$row = $q->fetch(PDO::FETCH_OBJ);
		} catch (PDOException $e) {
			// Don't delete cookie on DB errors — it may still be valid
			error_log('EXCEPTION: (remember-me lookup) ' . $e->getMessage());
			return FALSE;
		}

		if (!$row) {
			$this->delete_cookie('tt');
			return FALSE;
		}

		// Load user and verify token expiration
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		try {
			$user_obj = new User($row->usr_user_id, TRUE);
		} catch (Exception $e) {
			error_log('EXCEPTION: (on session creation) ' . $e->getMessage());
			return FALSE;
		}

		$tokens = $user_obj->get('usr_remember_tokens');
		if (is_string($tokens)) $tokens = json_decode($tokens, true);
		if (!is_array($tokens)) {
			$this->delete_cookie('tt');
			return FALSE;
		}

		$matched = null;
		foreach ($tokens as $token) {
			if (($token['hash'] ?? '') === $token_hash) {
				$matched = $token;
				break;
			}
		}

		if (!$matched || ($matched['expires'] ?? 0) < time()) {
			$this->delete_cookie('tt');
			return FALSE;
		}

		// A machine account signs in nowhere, and one nobody signed up with not
		// while the site takes no sign-ups (store_session_variables()).
		if ($user_obj->actions_allowed() !== TRUE || $user_obj->is_machine_account() || $user_obj->waits_for_sign_ups()) {
			$this->delete_cookie('tt');
			return FALSE;
		}

		// The account's address list, as the sign-in form reads it: a
		// remembered browser on an address the list does not hold is not
		// signed in. The cookie stays, for when it is back on a listed one.
		if (!$user_obj->is_ip_allowed((string)self::get_client_ip(true))) {
			return FALSE;
		}

		// 2FA check: if the user holds ANY second factor (TOTP or a step-up-capable
		// passkey), the cadence asks it at sign-in, and there is no valid
		// trusted-device cookie, stash a pending state instead of completing the
		// cookie auto-login. The request then runs signed out: a public page is
		// shown as to any visitor, and only a page that needs a member (or the
		// sign-in form) sends them to /verify-totp (divert_to_pending_factor()). Keying on user_has_second_factor
		// (not has_totp_enabled) closes the passkey-only-account quirk
		// (specs/mailbox_security_levels.md § 5.4). Leave the 'tt' cookie alone so a
		// successful factor completes the auto-login.
		// A token whose sign-in proved the factor carries that sign-in on: no new
		// sign-in happened, so nothing is asked (save_user_to_cookie()).
		// The days after a DNS account recovery ask nothing either: every
		// remembered browser was ended when it completed, so this one was
		// remembered by a sign-in since (DnsRecovery::factorWaived()).
		if ($this->user_has_second_factor($user_obj) && $user_obj->two_factor_cadence() === 'every_login'
				&& !DnsRecovery::factorWaived($user_obj)
				&& !$this->has_valid_trusted_device_cookie($user_obj)
				&& !self::remember_token_proves_factor($user_obj, $matched, $token_hash)) {
			// Somebody typed a password in this browser and owes a factor: that
			// sign-in is the one in progress, and the remembered account does
			// not replace it (reviewer2 F1-2).
			if (!empty($_SESSION['totp_pending_user_id']) && empty($_SESSION['totp_pending_from_cookie'])
					&& !empty($_SESSION['totp_pending_expires']) && $_SESSION['totp_pending_expires'] >= time()) {
				return FALSE;
			}
			// Stash the pending state once per pending login. This runs on every
			// request until the factor is proved, and re-stashing would rotate the
			// session id each time — the id the browser was just handed is the one
			// carrying the pending state.
			if (empty($_SESSION['totp_pending_user_id'])
					|| (int)$_SESSION['totp_pending_user_id'] !== (int)$user_obj->key
					|| empty($_SESSION['totp_pending_expires'])
					|| $_SESSION['totp_pending_expires'] < time()) {
				SessionGuard::rotate();
				// No return yet: the page that diverts says where to come back
				// to (divert_to_pending_factor), else the member lands where a
				// sign-in does.
				Login2fa::leavePending($user_obj, array('from_cookie' => true));
			}
			return FALSE;
		}

		$this->store_session_variables($user_obj);
		Login::record($user_obj->key, Login::LOGIN_COOKIE);
		return TRUE;
	}

	/**
	 * Send a visitor whose remembered sign-in is waiting on its second factor
	 * to prove it, coming back to $return (a safe local path) once they have.
	 *
	 * Called where a member is actually needed: a page that checks permission,
	 * and the sign-in form. Does nothing when no remembered sign-in is pending,
	 * and never diverts the factor page or /logout to itself.
	 */
	public function divert_to_pending_factor($return = null) {
		if (empty($_SESSION['totp_pending_from_cookie'])
				|| empty($_SESSION['totp_pending_user_id'])
				|| empty($_SESSION['totp_pending_expires'])
				|| $_SESSION['totp_pending_expires'] < time()
				|| self::is_second_factor_handoff()) {
			return;
		}
		$_SESSION['totp_pending_return'] = ($return && self::is_safe_return($return)) ? (string)$return : null;
		header('Location: /verify-totp');
		exit();
	}

	/**
	 * Where a sign-in remembered by cookie goes once its second factor is proved.
	 *
	 * The session is new, so no page has saved a return yet: the page being
	 * asked for is the one to come back to. Only a page a person opens counts —
	 * a GET to a safe local path that is not the API, an AJAX endpoint or a file
	 * — and anything else is no return at all (null): a POST's body never
	 * becomes a URL to come back to.
	 */
	private function pending_return_for_request() {
		$uri  = (string)($_SERVER['REQUEST_URI'] ?? '');
		$path = (string)strtok($uri, '?');
		$is_page = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
			&& self::is_safe_return($uri)
			&& !self::is_second_factor_handoff()
			&& !preg_match('#^/(api|ajax)/#', $path)
			&& strpos(basename($path), '.') === false;
		return $is_page ? $uri : null;
	}

	/**
	 * Is this request part of proving — or abandoning — a pending second factor?
	 *
	 * These are the only requests a pending user is allowed to make before the
	 * factor is proved: the page that collects it, the two passkey actions that
	 * page calls instead of a code, and the way out. Everything else is diverted
	 * to the factor page.
	 */
	private static function is_second_factor_handoff() {
		$path = rtrim(strtok($_SERVER['REQUEST_URI'] ?? '', '?'), '/');
		return in_array($path, array(
			'/verify-totp',
			'/logout',
			'/api/v1/action/login_2fa_passkey_options',
			'/api/v1/action/login_2fa_passkey_verify',
		), true);
	}

	/**
	 * Trusted-device cookie format: {user_id};{expiry};{hmac_sha256(user_id+expiry, usr_second_factor_hmac_key)}
	 * Skips the second-factor ask at sign-in on devices the user chose to trust,
	 * for N days — regardless of which factor method (TOTP or passkey) proved
	 * the trust. Rotating the key (User::rotate_second_factor_hmac_key) is the
	 * revocation: it happens on forget-trusted-devices, TOTP turn-off, and
	 * passkey revocation (specs/second_factor_ux_coherence.md).
	 */
	/**
	 * The factor was just proved on a browser this account's remember-me cookie
	 * signed back in: put the proof on that cookie's row, so the next session
	 * it starts carries the sign-in on instead of asking again. Only a live row
	 * of THIS account, matched by the cookie this browser sent; its expiry is
	 * left as it was (never renewed). Written in one statement.
	 */
	public function prove_remember_token(User $user): void {
		$raw = (string)($_COOKIE['tt'] ?? '');
		if (!preg_match('/^[0-9a-f]{64}$/', $raw)) {
			return;
		}
		$user->ensure_second_factor_hmac_key();
		$token_hash = hash('sha256', $raw);
		$proof = self::remember_factor_proof($user, $token_hash);
		if ($proof === null) {
			return;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE usr_users SET usr_remember_tokens = (
				SELECT jsonb_agg(CASE WHEN jsonb_typeof(e) = 'object' AND e->>'hash' = ?
						AND (e->>'expires') ~ '^[0-9]+$' AND (e->>'expires')::bigint > ?
					THEN e || jsonb_build_object('factor', ?::text) ELSE e END)
				FROM jsonb_array_elements(usr_remember_tokens) e)
			 WHERE usr_user_id = ? AND jsonb_typeof(usr_remember_tokens) = 'array'
			   AND jsonb_array_length(usr_remember_tokens) > 0
			 RETURNING usr_remember_tokens");
		$q->execute(array($token_hash, time(), $proof, (int)$user->key));
		self::forget_user((int)$user->key);
		$stored = $q->fetchColumn();
		if ($stored !== false) {
			$user->set_as_stored('usr_remember_tokens', $stored);
		}
	}

	/** A remember-me token's proof that its sign-in proved the second factor, or null without a key. */
	private static function remember_factor_proof($user, string $token_hash): ?string {
		$key = $user->second_factor_hmac_key();
		return empty($key) ? null : hash_hmac('sha256', 'remember:' . $user->key . ':' . $token_hash, $key);
	}

	/** Does this remember-me token's row carry a proof the account's current key made? */
	private static function remember_token_proves_factor($user, array $token, string $token_hash): bool {
		$stored = (string)($token['factor'] ?? '');
		if ($stored === '') {
			return false;
		}
		$expected = self::remember_factor_proof($user, $token_hash);
		return $expected !== null && hash_equals($expected, $stored);
	}

	private function compute_trusted_device_hmac($user, $expiry) {
		$key = $user->second_factor_hmac_key();
		if (empty($key)) {
			return null;
		}
		$payload = $user->key . ':' . $expiry;
		return hash_hmac('sha256', $payload, $key);
	}

	public function has_valid_trusted_device_cookie($user) {
		if (empty($_COOKIE['sf_trusted'])) return false;
		$parts = explode(';', $_COOKIE['sf_trusted']);
		if (count($parts) !== 3) return false;
		[$cookie_user_id, $expiry, $sig] = $parts;
		if ((int)$cookie_user_id !== (int)$user->key) return false;
		if ((int)$expiry < time()) return false;
		if (!ctype_xdigit($sig) || strlen($sig) !== 64) return false;
		$expected = $this->compute_trusted_device_hmac($user, (int)$expiry);
		if (!$expected) return false;
		return hash_equals($expected, $sig);
	}

	public function set_trusted_device_cookie($user) {
		$settings = Globalvars::get_instance();
		$days = (int)$settings->get_setting('totp_remember_device_days');
		if ($days <= 0) return;
		// The signing key is minted lazily by the first thing that signs with it
		// (a trust grant or a proved remember-me cookie), once, never by a full
		// save (User::ensure_second_factor_hmac_key()).
		$user->ensure_second_factor_hmac_key();
		$expiry = time() + ($days * 86400);
		$sig = $this->compute_trusted_device_hmac($user, $expiry);
		if (!$sig) return;
		$value = $user->key . ';' . $expiry . ';' . $sig;
		$this->set_secure_cookie('sf_trusted', $value, $expiry);
	}

	public function delete_trusted_device_cookie() {
		$this->delete_cookie('sf_trusted');
	}

	/** How long a browser that signed in to an account stays known to it. */
	const KNOWN_DEVICE_DAYS = 180;

	private function known_device_proof($user, int $expiry): ?string {
		$key = $user->second_factor_hmac_key();
		if (empty($key)) {
			return null;
		}
		return hash_hmac('sha256', 'known-device:' . (int)$user->key . ':' . $expiry, $key);
	}

	/**
	 * Whether this browser has signed in to the account before (the kd
	 * cookie, signed with the account's own key). It opens nothing: it only
	 * decides which count a wrong password goes on (login_logic), so a
	 * stranger guessing at a username cannot lock its owner out of the
	 * owner's own browser. Rotating the account's key forgets every browser.
	 */
	public function has_known_device_cookie($user): bool {
		if (empty($_COOKIE['kd']) || !is_string($_COOKIE['kd'])) return false;
		$parts = explode(';', $_COOKIE['kd']);
		if (count($parts) !== 3) return false;
		[$cookie_user_id, $expiry, $sig] = $parts;
		if ((int)$cookie_user_id !== (int)$user->key) return false;
		if ((int)$expiry < time()) return false;
		if (!ctype_xdigit($sig) || strlen($sig) !== 64) return false;
		$expected = $this->known_device_proof($user, (int)$expiry);
		return $expected !== null && hash_equals($expected, $sig);
	}

	/** Remember this browser as one that signed in to the account. Called where a credential was proved. */
	public function mark_known_device($user): void {
		if (PHP_SAPI === 'cli' || headers_sent()) {
			return;
		}
		$user->ensure_second_factor_hmac_key();
		$expiry = time() + self::KNOWN_DEVICE_DAYS * 86400;
		$sig = $this->known_device_proof($user, $expiry);
		if ($sig === null) {
			return;
		}
		$this->set_secure_cookie('kd', (int)$user->key . ';' . $expiry . ';' . $sig, $expiry);
	}

	public static function get_instance(){
		if (!self::$instance instanceof self) {
			self::$instance = new self;
		}
		return(self::$instance);
	}

	/**
	 * Ends the session. The sign-out link is a GET, and logout() also runs when
	 * the server ends a session itself (a revoked app key, a disabled account),
	 * so the cleanup writes below are the server's own: a session that has ended
	 * forgets this device and stops its pushes, whoever ended it.
	 *
	 * $account_gone: the session's account row no longer exists (deleted for
	 * good). Its rows went with it, so nothing is recorded against it — no
	 * logout row, no token cleanup, no vault audit, no push retire, each of
	 * which would leave a row naming a user that is not there. The vault
	 * window's keys are still wiped and the session still ends.
	 */
	function logout(bool $account_gone = false, bool $keep_alerts = false) {
		// The signed-in identity moves here: nobody's held row outlives it (get_user()).
		self::forget_user();
		// The identity calls below must not run the session checks again: a
		// check is what calls logout(), and the other one would end the session
		// a second time inside this call, which then finds it already gone.
		$this->_app_context_checked = true;
		$this->_account_checked = true;

		if($this->get_user_id() && !$account_gone) {
			Login::record_logout($this->get_user_id());
		}

		// Remove this device's remember-me token from the user's token list:
		// the signed-in member's, or the remembered account still waiting on
		// its second factor, whose Cancel is this logout (reviewer2 F1-5).
		$token_owner = (int)$this->get_user_id();
		if (!$token_owner && !empty($_SESSION['totp_pending_from_cookie'])) {
			$token_owner = (int)($_SESSION['totp_pending_user_id'] ?? 0);
		}
		if (!empty($_COOKIE['tt']) && $token_owner && !$account_gone) {
			$raw_token = $_COOKIE['tt'];
			if (preg_match('/^[0-9a-f]{64}$/', $raw_token)) {
				try {
					require_once(PathHelper::getIncludePath('data/users_class.php'));
					$token_hash = hash('sha256', $raw_token);
					$user = new User($token_owner, TRUE);
					$tokens = $user->get('usr_remember_tokens');
					if (is_string($tokens)) $tokens = json_decode($tokens, true);
					if (is_array($tokens)) {
						$tokens = array_values(array_filter($tokens, fn($t) => ($t['hash'] ?? '') !== $token_hash));
						SystemBase::server_initiated_write(function () use ($user, $tokens) {
							User::updateColumns((int)$user->key, array('usr_remember_tokens' => json_encode($tokens)));
						});
					}
				} catch (Exception $e) {
					// Non-fatal — session is being destroyed anyway
					error_log('EXCEPTION: (logout token cleanup) ' . $e->getMessage());
				}
			}
		}

		// End this session's vault window on logout (specs/mailbox_security_levels.md
		// § The Unlock Window: session end — the window never outlives its session).
		if ($this->get_user_id()) {
			try {
				require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
				VaultUnlock::close($this->get_user_id(), 'user', VaultAudit::REASON_LOGOUT, !$account_gone);
			} catch (\Throwable $e) {
				error_log('logout: vault window close failed: ' . $e->getMessage());
			}
		}

		// Signing out on a browser stops its push notifications: the next person
		// at it must not get this member's alerts.
		// Not when the site ended the sign-in because the network changed: it is
		// still that person's browser, and only they can turn alerts on again.
		if ($this->get_user_id() && !$account_gone && !$keep_alerts && PushSender::device_token() !== null) {
			try {
				SystemBase::server_initiated_write(function () {
					PushSender::retire_device((int)$this->get_user_id(), PushSender::device_token());
				});
			} catch (\Throwable $e) {
				error_log('logout: push destination retire failed: ' . $e->getMessage());
			}
		}

		$_SESSION = array();

		if (isset($_COOKIE[session_name()])) {
			$this->delete_cookie(session_name());
		}

		// Kill the remember me cookie
		$this->delete_cookie('tt');

		if (session_status() === PHP_SESSION_ACTIVE) {
			session_destroy();
		}
		session_write_close();
	}

	/**
	 * Record — without acting on it — every form POST whose CSRF token would
	 * not check out.
	 *
	 * Forms already carry a token; nothing yet refuses a submission that lacks
	 * one. Before that can change, the size and shape of the problem has to be
	 * known: how many real submissions arrive with no token at all (a form
	 * built outside FormWriter, a page cached past the token's life) versus a
	 * mismatched one. This writes that to the error log and changes nothing
	 * else — same request, same outcome, token or no token.
	 *
	 * Non-consuming on purpose: FormWriter's own validateCSRF() clears the
	 * token on a successful check, and this must not take that away from it.
	 */
	/**
	 * Whether $presented is a live form token this session issued, under any
	 * form id: for a handler several forms post to (the sign-in). Non-consuming.
	 */
	public static function form_token_issued($presented): bool {
		if (!is_string($presented) || $presented === '') {
			return false;
		}
		$stored = isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens']) ? $_SESSION['csrf_tokens'] : array();
		foreach ($stored as $entry) {
			if (is_array($entry) && isset($entry['token']) && hash_equals((string)$entry['token'], $presented)) {
				return !isset($entry['expires']) || $entry['expires'] >= time();
			}
		}
		return false;
	}

	private static function shadow_verify_form_csrf() {
		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
			return;
		}

		// Every FormWriter form posts this field; a POST without it is not a
		// FormWriter submission and is not this measurement's business.
		$field = '_csrf_token';
		if (!array_key_exists($field, $_POST)) {
			return;
		}

		$presented = is_string($_POST[$field]) ? $_POST[$field] : '';
		$stored = isset($_SESSION['csrf_tokens']) && is_array($_SESSION['csrf_tokens'])
			? $_SESSION['csrf_tokens'] : array();

		$reason = null;
		if ($presented === '') {
			$reason = 'absent';
		} else {
			$matched = false;
			$expired = false;
			foreach ($stored as $entry) {
				if (!is_array($entry) || !isset($entry['token'])) {
					continue;
				}
				if (hash_equals((string)$entry['token'], $presented)) {
					$matched = true;
					$expired = isset($entry['expires']) && $entry['expires'] < time();
					break;
				}
			}
			if (!$matched) {
				$reason = $stored ? 'mismatched' : 'no-token-in-session';
			} elseif ($expired) {
				$reason = 'expired';
			}
		}

		if ($reason !== null) {
			error_log(sprintf(
				'[CSRF_SHADOW] would-have-failed POST: reason=%s path=%s form_ids_in_session=%s user_id=%s',
				$reason,
				GuardedPdo::addressShown((string)($_SERVER['REQUEST_URI'] ?? '?')),
				$stored ? implode(',', array_keys($stored)) : '(none)',
				$_SESSION['usr_user_id'] ?? 'anonymous'
			));
		}
	}

	// DISPLAY MESSAGES
	function save_message(DisplayMessage $message) {
		$_SESSION['saved_messages'][] = $message;
	}

	/**
	 * The pending messages addressed to this page — a pure read.
	 *
	 * Reading does not spend a message; rendering does (see mark_shown(), and
	 * PublicPageBase::render_messages(), which is the thing that calls it).
	 * That separation is what lets any code ask what is pending without
	 * destroying a message it was never going to display.
	 *
	 * @param string $page_url The URL to match each message's page_regex against.
	 * @param int|null $display_location Filter to one location, or NULL for all.
	 * @param string|null $identifier Filter to messages addressed to one named
	 *                                slot on the page. NULL means every slot.
	 * @return DisplayMessage[]
	 */
	function get_messages($page_url = NULL, $display_location = DisplayMessage::MESSAGE_DISPLAY_IN_PAGE, $identifier = NULL) {
		$messages_out = array();

		if(!isset($_SESSION['saved_messages'])) {
			return $messages_out;
		}

		foreach ($_SESSION['saved_messages'] AS $current_message) {
			if(!($current_message instanceof DisplayMessage)) {
				error_log('SessionControl.php: Bad DisplayMessage object: ' . print_r($current_message, TRUE));
				continue;
			}

			// Normalized again on the way out: a message stored by an older
			// session still carries whatever it was handed.
			if($current_message->page_regex
					&& !preg_match(DisplayMessage::normalize_page_regex($current_message->page_regex), $page_url)) {
				continue;
			}
			if($display_location && $current_message->display_location != $display_location) {
				continue;
			}
			if($identifier !== NULL && $current_message->identifier != $identifier) {
				continue;
			}

			$messages_out[] = $current_message;
		}

		return $messages_out;
	}

	/**
	 * Record that these messages have been rendered to the page. Called by
	 * whatever emitted them; the footer then clears the spent ones.
	 *
	 * @param DisplayMessage[] $messages
	 */
	function mark_shown(array $messages) {
		foreach ($messages as $message) {
			if ($message instanceof DisplayMessage) {
				$message->shown = TRUE;
			}
		}
	}

	/**
	 * Drop the messages that have been shown and were meant to be one-shot.
	 * A message that was read but never rendered is left pending, which is the
	 * whole point: a page that does not display a message must not consume it.
	 */
	function clear_clearable_messages() {
		if(!isset($_SESSION['saved_messages'])) {
			return TRUE;
		}

		$remaining = array();
		foreach ($_SESSION['saved_messages'] as $current_message) {
			if (!($current_message instanceof DisplayMessage)) {
				continue;
			}
			if ($current_message->shown && $current_message->clearable) {
				continue;
			}
			$remaining[] = $current_message;
		}

		$_SESSION['saved_messages'] = $remaining;
	}

	/**
	 * The session-wide CSRF token that authenticates this browser session to
	 * /api/v1 (sent as the X-Joinery-Csrf header; validated by ApiAuth).
	 * Minted once per session on first request and stable thereafter — it
	 * survives session_regenerate_id() because session data carries over.
	 * Separate from FormWriter's per-form tokens, which are unchanged.
	 *
	 * Minted at session construction (sync_api_csrf_cookie) so every web
	 * request — including cache HITs served by RouteHelper — carries the
	 * mirror cookie; PublicPageBase additionally emits it as a meta tag for
	 * logged-in pages. Minting during an API request is harmless: ApiAuth
	 * validates the presented header against this stored value, and a
	 * cross-site attacker can read neither the session nor the cookie.
	 *
	 * @return string 64-char hex token
	 */
	public function get_api_csrf_token() {
		if (empty($_SESSION['api_csrf_token'])) {
			$_SESSION['api_csrf_token'] = bin2hex(random_bytes(32));
			$this->api_csrf_token_minted = true;
		}
		return $_SESSION['api_csrf_token'];
	}

	/**
	 * Whether this request minted the session's API token: the session began
	 * with this request, so no page could have been given its token yet.
	 */
	public function api_csrf_token_is_new(): bool {
		return $this->api_csrf_token_minted;
	}


	/**
	 * API session simulation — sets session variables for the given user
	 * so that logic functions see a logged-in user during API calls.
	 * Stores original session state for restoration via clear_api_user(), which
	 * also runs when the request ends: PHP writes the session after shutdown
	 * functions, on exit too, so the key's user is never kept in it. A second
	 * call in one request keeps the state the first one stored.
	 *
	 * @param int $user_id The user ID associated with the API key
	 * @param int|null $api_key_id The presented ApiKey's id (null for the
	 *        browser-session credential, which has no ApiKey row)
	 * @param int|null $permission The level the request was authorized at
	 */
	public function set_api_user($user_id, $api_key_id = null, $permission = null) {
		// The signed-in identity moves here: nobody's held row outlives it (get_user()).
		self::forget_user();
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$user = new User($user_id, TRUE);

		if ($this->_api_original_session === null) {
			$this->_api_original_session = [
				'loggedin' => $_SESSION['loggedin'] ?? null,
				'usr_user_id' => $_SESSION['usr_user_id'] ?? null,
				'initial_usr_user_id' => $_SESSION['initial_usr_user_id'] ?? null,
				'permission' => $_SESSION['permission'] ?? null,
				'timezone' => $_SESSION['timezone'] ?? null,
				'api_key_id' => $_SESSION['api_key_id'] ?? null,
			];
		}
		if (!$this->_api_clear_registered) {
			$this->_api_clear_registered = true;
			register_shutdown_function(function () { $this->clear_api_user(); });
		}
		$this->_api_context = true;

		// The person behind the request (get_user_id(TRUE)) is this browser's
		// own only when the request runs as the account the browser is in.
		if ((int)($_SESSION['usr_user_id'] ?? 0) !== (int)$user->key) {
			$_SESSION['initial_usr_user_id'] = $user->key;
		}
		$_SESSION['loggedin'] = TRUE;
		$_SESSION['usr_user_id'] = $user->key;
		// The level the request was authorized at (ApiLogicEndpoint::actingPermission()),
		// so the logic enforces the same one; the stored level when none is given.
		$_SESSION['permission'] = $permission !== null ? (int)$permission : $user->get('usr_permission');
		$_SESSION['timezone'] = $user->get('usr_timezone');
		$_SESSION['api_key_id'] = $api_key_id;
	}

	/**
	 * The ApiKey id that authenticated the current API request, or null for
	 * the browser-session credential (no ApiKey row) or outside API context.
	 *
	 * @return int|null
	 */
	public function get_api_key_id() {
		return $_SESSION['api_key_id'] ?? null;
	}

	/**
	 * Restore original session state after an API call.
	 */
	public function clear_api_user() {
		// The signed-in identity moves here: nobody's held row outlives it (get_user()).
		self::forget_user();
		if (isset($this->_api_original_session)) {
			foreach ($this->_api_original_session as $key => $value) {
				if ($value === null) {
					unset($_SESSION[$key]);
				} else {
					$_SESSION[$key] = $value;
				}
			}
			$this->_api_original_session = null;
		}
		$this->_api_context = false;
	}

	/**
	 * Check if the current request is an API context (session was simulated).
	 *
	 * @return bool
	 */
	public function is_api_context() {
		return !empty($this->_api_context);
	}

	private $_api_original_session = null;
	private $_api_clear_registered = false;
	private $_api_context = false;

	/**
	 * Mark this web session app-context: it was started by the web-session
	 * bridge (/app_bridge) from a native app's API session key, so pages render
	 * without site chrome (PublicPageBase::show_site_chrome()) and the session
	 * lives only as long as its originating key (validate_app_context()).
	 *
	 * @param int $api_key_id The originating apk_api_keys id
	 * @param string $client_app The app's client_app identifier
	 */
	public function mark_app_context($api_key_id, $client_app = '') {
		$_SESSION['app_context'] = array(
			'api_key_id' => (int)$api_key_id,
			'client_app' => (string)$client_app,
			'checked_time' => time(),
		);
	}

	/**
	 * Whether this web session was bridged from a native app's session key.
	 */
	public function is_app_session() {
		return !empty($_SESSION['app_context']);
	}

	/**
	 * The app-context record (api_key_id, client_app, checked_time), or NULL
	 * for ordinary web sessions.
	 */
	public function get_app_context() {
		return $_SESSION['app_context'] ?? NULL;
	}

	/**
	 * Lifetime coupling for bridged sessions: an app-context web session is
	 * valid only while its originating API key is. Revoking the key — app
	 * logout, the App Sessions page, or a password change — ends this session
	 * at its next check, and so does a key that no longer opens website
	 * sessions (ApiKey::opens_web_session()). Checked at most once per
	 * request, throttled to app_bridge_key_check_seconds (default 60) between
	 * database loads.
	 */
	private function validate_app_context() {
		$this->_app_context_checked = true;

		$raw = Globalvars::get_instance()->get_setting('app_bridge_key_check_seconds', false, true);
		$interval = ($raw === null || $raw === '') ? 60 : (int)$raw;

		$last = (int)($_SESSION['app_context']['checked_time'] ?? 0);
		if ($interval > 0 && (time() - $last) < $interval) {
			return;
		}
		$_SESSION['app_context']['checked_time'] = time();

		$alive = false;
		try {
			require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
			$api_key = new ApiKey($_SESSION['app_context']['api_key_id'], TRUE);
			$alive = $api_key->opens_web_session()
				&& !$api_key->get('apk_delete_time')
				&& $api_key->get('apk_is_active')
				&& (!$api_key->get('apk_expires_time')
					|| gmdate('Y-m-d H:i:s') <= $api_key->get('apk_expires_time'));
		} catch (Exception $e) {
			// Row gone = revoked and purged
			$alive = false;
		}

		if (!$alive) {
			$this->logout();
			$this->go_on_as_visitor();
		}
	}

	private $_app_context_checked = false;

	/**
	 * Bridged sessions die with their originating API key — run the coupling
	 * check before answering any identity question (get_user_id,
	 * is_logged_in, check_permission), so no caller can act on a stale
	 * logged-in answer. The flag makes this once per request and lets
	 * logout()'s own identity calls pass through.
	 */
	private function ensure_app_context_valid() {
		if (!$this->_app_context_checked && !empty($_SESSION['app_context'])) {
			$this->validate_app_context();
		}
	}

	/**
	 * A signed-in browser session lives only while its account may act: one
	 * deleted, gone, or disabled (User::actions_allowed()), or one signed in
	 * before the account's last password change (end_other_sessions()), is
	 * signed out at its next identity question, as a bridged session is when
	 * its key dies; one whose level was lowered takes the lower level. Once
	 * per request; logout()'s own identity calls pass through on the flag. An
	 * API request is ApiAuth's to check, the CLI has no web session, and a
	 * database error is no answer, so it signs nobody out.
	 */
	private function validate_account_standing() {
		$this->_account_checked = true;
		if (php_sapi_name() === 'cli' || $this->is_api_context() || session_status() !== PHP_SESSION_ACTIVE
				|| empty($_SESSION['loggedin']) || empty($_SESSION['usr_user_id'])) {
			return;
		}
		try {
			$user = new User((int)$_SESSION['usr_user_id'], TRUE);
		} catch (\Throwable $e) {
			error_log('SessionControl: account standing not checked: ' . $e->getMessage());
			return;
		}
		if (!$user->key) {
			$this->logout(true);
			$this->go_on_as_visitor();
		} elseif ($user->get('usr_delete_time') || !$user->actions_allowed() || $user->is_machine_account()
				|| (int)($_SESSION['session_generation'] ?? 0) !== (int)$user->get('usr_session_generation')) {
			$this->logout();
			$this->go_on_as_visitor();
		} elseif (!Access::allows((int)($_SESSION['permission'] ?? 0), (int)$user->get('usr_permission'))) {
			// A level lowered since sign-in holds from this request on: a demoted
			// admin loses the old level at once, not when the session ends. A
			// raise holds from the next sign-in, never inside a session.
			$_SESSION['permission'] = (int)$user->get('usr_permission');
		}
		if ($user->key && !empty($_SESSION['loggedin']) && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$user->key) {
			self::$_signed_in_user = $user;
		}
	}

	/** The signed-in user's row as this request last read it; get_user() hands out copies. */
	private static $_signed_in_user = null;

	/**
	 * The signed-in user, to read: the name in the header, an email address,
	 * a timezone. Null when nobody is signed in. The row is read once a
	 * request (the account standing check has usually read it already) and
	 * read again after it is saved. Each caller gets a copy of its own, so
	 * what one caller sets never shows up for another; code that edits and
	 * saves the user still loads its own with new User($id, TRUE).
	 */
	public function get_user(): ?User {
		$user_id = $this->get_user_id();
		if (!$user_id) {
			return null;
		}
		if (self::$_signed_in_user === null || (int)self::$_signed_in_user->key !== (int)$user_id) {
			self::$_signed_in_user = new User($user_id, TRUE);
		}
		return clone self::$_signed_in_user;
	}

	/**
	 * Drops the row get_user() holds, so the next ask reads it again.
	 * Everything that writes a user row calls it for that row (User::save(),
	 * updateColumns(), the deletes, each direct UPDATE), and each place the
	 * signed-in identity moves calls it with null, which drops whoever is held.
	 */
	public static function forget_user(?int $user_id = null): void {
		if ($user_id === null || (self::$_signed_in_user !== null && (int)self::$_signed_in_user->key === $user_id)) {
			self::$_signed_in_user = null;
		}
	}

	/**
	 * A real password change ends every other way back into the account: each
	 * other browser session at its next request (the account's session
	 * generation moves on past theirs, validate_account_standing()), and every
	 * remembered device but this one. A website session making the change for
	 * its own account keeps going, and so does a page of it that asks through
	 * the API with the browser's own session, held open (auth.session_write);
	 * a change made with an API key ends every session, as it ends every API
	 * session key. Called by User::save(), and when a passkey is removed with
	 * everything else signed out; a silent rehash at sign-in is not a change.
	 *
	 * This browser is kept only while it is still signed in: one that another
	 * sign-out ended after its request began (the owner changed the password
	 * meanwhile) has an older generation, and is neither stamped anew nor
	 * remembered. Decided in the statement that moves the generation on.
	 *
	 * With $keep_this_device false (the change replaced a password that
	 * crossed plain http), this browser's remembered device goes too and its
	 * session moves to a new id: both cookies crossed unprotected. It stays
	 * signed in through its session.
	 */
	public function end_other_sessions(User $user, bool $keep_this_device = true): void {
		if (!$user->key) {
			return;
		}
		$own_session = !$this->is_api_context() || ($this->get_api_key_id() === null
			&& (int)($this->_api_original_session['usr_user_id'] ?? 0) === (int)$user->key);
		$here = $own_session && session_status() === PHP_SESSION_ACTIVE
			&& !empty($_SESSION['loggedin']) && (int)($_SESSION['usr_user_id'] ?? 0) === (int)$user->key;
		$keep_hash = ($here && $keep_this_device && preg_match('/^[0-9a-f]{64}$/', (string)($_COOKIE['tt'] ?? '')))
			? hash('sha256', (string)$_COOKIE['tt']) : null;
		$own_generation = $here ? (int)($_SESSION['session_generation'] ?? 0) : -1;
		try {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				"UPDATE usr_users SET usr_session_generation = COALESCE(usr_session_generation, 0) + 1,
				        usr_remember_tokens = CASE WHEN COALESCE(usr_session_generation, 0) = :own THEN
				            (SELECT jsonb_agg(e) FROM jsonb_array_elements(
				                CASE WHEN jsonb_typeof(usr_remember_tokens) = 'array' THEN usr_remember_tokens ELSE '[]'::jsonb END) e
				              WHERE e->>'hash' = :keep)
				        END
				  WHERE usr_user_id = :id RETURNING usr_session_generation, usr_remember_tokens");
			$q->execute(array(':own' => $own_generation, ':keep' => (string)$keep_hash, ':id' => (int)$user->key));
			self::forget_user((int)$user->key);
			$row = $q->fetch(PDO::FETCH_ASSOC);
			$generation = (int)($row['usr_session_generation'] ?? 0);
			$kept_json = $row['usr_remember_tokens'] ?? null;
			$here = $here && $own_generation === $generation - 1;
		} catch (\Throwable $e) {
			error_log('end_other_sessions: user ' . $user->key . ': ' . $e->getMessage());
			return;
		}
		// The object the caller holds says the same.
		$user->set_as_stored('usr_remember_tokens', $kept_json);
		$user->set_as_stored('usr_session_generation', $generation);
		if ($here) {
			$_SESSION['session_generation'] = $generation;
			if (!$keep_this_device) {
				// A credential event, as any password change from the account
				// page is: every vault window closes, this session's too, before
				// its id moves on and leaves the window stranded under the old one.
				VaultUnlock::lockAll((int)$user->key);
				if (PHP_SAPI !== 'cli' || !headers_sent()) {
					SessionGuard::rotate();
				}
			}
		}
	}

	private $_account_checked = false;

	/** Every check a session must pass before it answers who is signed in. */
	private function ensure_session_valid() {
		$this->ensure_app_context_valid();
		if (!$this->_account_checked) {
			$this->validate_account_standing();
			$this->end_staff_session_elsewhere();
		}
	}

	/**
	 * A staff session used from another network than the one it signed in from
	 * (_is_major_ip_change()) is signed out before it answers anything, so a
	 * copied cookie opens no admin page and no API call. A member's session
	 * goes on, with its vault closed (get_permission()). Once per request,
	 * where validate_account_standing() looks: a signed-in browser session.
	 */
	private function end_staff_session_elsewhere() {
		if (php_sapi_name() === 'cli' || $this->is_api_context() || session_status() !== PHP_SESSION_ACTIVE
				|| empty($_SESSION['loggedin']) || empty($_SESSION['usr_user_id'])
				|| !Access::allows(Access::staffLevel(), (int)($_SESSION['permission'] ?? 0))) {
			return;
		}
		$client_ip = $this->_get_client_ip();
		$stored_ip = $client_ip ? $this->_stored_address_for($client_ip) : null;
		if ($stored_ip === null || !$this->_is_major_ip_change($stored_ip, $client_ip)) {
			return;
		}
		error_log(sprintf(
			'IP_VIOLATION logout: user_id=%s permission=%s stored_ip=%s current_ip=%s page=%s',
			$_SESSION['usr_user_id'],
			$_SESSION['permission'],
			$stored_ip,
			$client_ip,
			GuardedPdo::addressShown((string)($_SERVER['REQUEST_URI'] ?? ''))
		));
		try {
			VaultUnlock::close((int)$_SESSION['usr_user_id'], 'user', VaultAudit::REASON_IP_CHANGE);
		} catch (\Throwable $e) {
			ErrorReference::log($e);
		}
		$this->logout(false, true);
		$this->go_on_as_visitor();
	}

	/**
	 * A request whose sign-in a check just ended goes on as a visitor's, with
	 * a session of its own: the page to come back to and the token of the
	 * sign-in form it may show have to be there on the next request. Leaving by
	 * /logout needs none: it sends the browser on, and that request starts one.
	 */
	private function go_on_as_visitor(): void {
		if (php_sapi_name() === 'cli' || session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
			return;
		}
		SessionGuard::start();
		$_SESSION['saved_messages'] = array();
		$this->get_uniqid();
		$this->sync_api_csrf_cookie();
	}

	/**
	 * The signed-in user's id, or null. With $initial_user, the person who is
	 * really there: the administrator, in a session that Log in as user moved
	 * into somebody else's account.
	 */
	function get_user_id($initial_user=FALSE) {
		$this->ensure_session_valid();

		if ($initial_user && $this->get_initial_user_id() !== NULL) {
			return $this->get_initial_user_id();
		}

		if (isset($_SESSION['usr_user_id']) && isset($_SESSION['loggedin']) &&	$_SESSION['loggedin']) {
			return intval($_SESSION['usr_user_id']);
		}
		return NULL;
	}

	function set_initial_user_id($user_id) {
		$_SESSION['initial_usr_user_id'] = $user_id;
		return true;
	}
	
	function get_initial_user_id() {
		return isset($_SESSION['initial_usr_user_id']) ? $_SESSION['initial_usr_user_id'] : NULL;
	}

	function set_timezone($timezone) {
		$_SESSION['timezone'] = $timezone;
	}

	function get_timezone($default=NULL) {
		if (isset($_SESSION['timezone'])) {
			// First attempt to get the timezone set on login
			return $_SESSION['timezone'];
		}

		// Otherwise the default given, or Eastern
		return $default ?: 'America/New_York';
	}


	function is_logged_in(){
		$this->ensure_session_valid();
		if(isset($_SESSION['loggedin'])){
			return true;
		}
		return false;
	}


	// ====================================================================
	// Second-factor step-up (specs/mailbox_security_levels.md § 5.5)
	//
	// A sensitive ADMINISTRATION action re-confirms the account's second factor
	// (TOTP or passkey) and stamps a session-scoped marker. Distinct from the
	// vault unlock window: the vault gates plaintext redirection; the second
	// factor gates administration. Passkey and TOTP step-ups share ONE marker
	// (pks_passkey_ceremonies kind='stepup'), so one recency check covers both —
	// a passkey step-up already writes it (PasskeyService::verifyStepUp); a TOTP
	// step-up writes it via stamp_second_factor().
	// ====================================================================

	/** True when the user holds a USABLE second factor: TOTP, or ≥1 live passkey
	 *  while passkey sign-in is enabled site-wide. Passkeys stop counting when
	 *  passkeys_enabled is off — every consumer (the sign-in divert, step-up
	 *  gates) offers only ceremonies the user can actually run, so disabling
	 *  passkeys never strands a passkey-only account at a factor prompt with no
	 *  completion path. */
	function user_has_second_factor($user): bool {
		return $this->_count_usable_factors($user, 1);
	}

	private function _count_usable_factors($user, int $passkeys_needed): bool {
		if (!$user || !$user->key) {
			return false;
		}
		if ($user->has_totp_enabled()) {
			return true;
		}
		$settings = Globalvars::get_instance();
		if (!$settings->get_setting('passkeys_enabled')) {
			return false;
		}
		require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
		$creds = new MultiPasskey(array('user_id' => (int)$user->key));
		$creds->load();
		return count($creds) >= $passkeys_needed;
	}

	/** True when every factor the user holds is a key that can only be touched
	 *  (Passkey::touch_only()): no authenticator app, and at least one live
	 *  passkey while passkey sign-in is enabled, none of which has verified its
	 *  person. Password sign-in takes such a touch, a step-up does not, so the
	 *  account has a second factor (user_has_second_factor(), the same list) and
	 *  no way to confirm anything sensitive until it adds an app. */
	function only_touch_factors($user): bool {
		if (!$user || !$user->key || $user->has_totp_enabled()
				|| !Globalvars::get_instance()->get_setting('passkeys_enabled')) {
			return false;
		}
		require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
		$creds = new MultiPasskey(array('user_id' => (int)$user->key));
		foreach ($creds as $passkey) {
			if (!$passkey->touch_only()) {
				return false;
			}
		}
		return count($creds) > 0;
	}

	/** True when the signed-in account re-confirmed its second factor in THIS
	 *  session within $ttl seconds. Another account's confirmation in the same
	 *  session does not count (PasskeyCeremony::isStepUpOf()). */
	function has_recent_second_factor(int $ttl = 300): bool {
		$age = $this->second_factor_age();
		return $age !== null && $age <= $ttl;
	}

	/** Seconds since the signed-in account last confirmed its second factor in
	 *  this session, or null when it has not. */
	private function second_factor_age(): ?int {
		$sid = session_id();
		$uid = (int)$this->get_user_id();
		if (!$sid || $uid <= 0) {
			return null;
		}
		require_once(PathHelper::getIncludePath('data/passkey_ceremonies_class.php'));
		$age = null;
		foreach (new MultiPasskeyCeremony(array('session_id' => $sid, 'kind' => 'stepup')) as $m) {
			$t = strtotime($m->get('pks_create_time') . ' UTC');
			if ($t && $m->isStepUpOf($uid)) {
				$age = $age === null ? time() - $t : min($age, time() - $t);
			}
		}
		return $age;
	}

	/**
	 * What a page tells JoineryPasskeys.confirmForms() about the signed-in
	 * account, for its forms that post an action gated on a confirmation at most
	 * $ttl seconds old: `needed`, whether one is owed now; `lasts`, for how many
	 * more seconds the one given counts (null when the account holds no factor,
	 * so none is ever owed); `passkey`, whether a passkey here can give it.
	 *
	 * @return array{needed: bool, lasts: ?int, passkey: bool}
	 */
	function form_stepup(int $ttl = 300): array {
		$user = $this->get_user_id() ? new User($this->get_user_id(), TRUE) : null;
		if (!$this->user_has_second_factor($user)) {
			return array('needed' => false, 'lasts' => null, 'passkey' => false);
		}
		$age = $this->second_factor_age();
		$lasts = $age === null ? 0 : max(0, $ttl - $age);
		return array('needed' => $lasts === 0, 'lasts' => $lasts,
			'passkey' => Globalvars::get_instance()->get_setting('passkeys_enabled') && Passkey::names_that_confirm($user) !== array());
	}

	/**
	 * True when $user still OWES a step-up before a sensitive action.
	 *
	 * This is the question a gate means to ask, and it differs from
	 * has_recent_second_factor() in exactly one case — the case that makes it
	 * necessary. An account with no second factor has nothing to step up WITH:
	 * `/profile/verify-stepup` knows that and returns immediately, so an action gated on
	 * the bare "was there a recent confirmation?" refuses such an account
	 * forever. The client bounces to the ceremony, the ceremony bounces
	 * straight back, and the action never becomes possible — usually while
	 * naming a passkey the user does not own.
	 *
	 * require_recent_second_factor() applies this rule for actions that can
	 * answer with a redirect. This is the same rule for actions that must
	 * answer an API caller instead, and it is the whole of the gate: a caller
	 * needs nothing from PasskeyService (and so does not drag the WebAuthn
	 * library into contexts that never do a ceremony).
	 *
	 * @param User|null $user the account to judge; loaded from this session
	 *   when omitted.
	 */
	function step_up_outstanding($user = null, int $ttl = 300): bool {
		if ($user === null) {
			require_once(PathHelper::getIncludePath('data/users_class.php'));
			$user = new User($this->get_user_id(), TRUE);
		}
		if (!$this->user_has_second_factor($user)) {
			return false;
		}
		return !$this->has_recent_second_factor($ttl);
	}

	/** Stamp a fresh second-factor confirmation for this session (the TOTP path;
	 *  the passkey path stamps its own via PasskeyService::verifyStepUp). It
	 *  names the signed-in account, whose confirmation it is; with nobody
	 *  signed in there is none, and nothing is written. */
	function stamp_second_factor(): void {
		$sid = session_id();
		$uid = (int)$this->get_user_id();
		if (!$sid || $uid <= 0) {
			return;
		}
		require_once(PathHelper::getIncludePath('data/passkey_ceremonies_class.php'));
		$marker = new PasskeyCeremony(NULL);
		$marker->set('pks_session_id', PasskeyCeremony::sessionKey($sid));
		$marker->set('pks_kind', 'stepup');
		$marker->set('pks_purpose', (string)$uid);
		$marker->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + 3600));
		// The platform's record that this account just proved the code in this
		// session. It is no one's row to write.
		SystemBase::server_initiated_write(function () use ($marker) { $marker->save(); });
		// The account proved its factor: a DNS account recovery waiting on it stops.
		DnsRecovery::noteFactorProved($uid);
	}

	/**
	 * Gate a sensitive action on a recent second-factor step-up. Returns a
	 * LogicResult redirect to the step-up ceremony (which returns to $return_url)
	 * when confirmation is needed, or NULL to proceed. A no-op for an account
	 * with no second factor — there is nothing to step up with (2FA is optional
	 * unless an enrollment gate says otherwise); the action's own enrollment rules decide whether a factor
	 * must exist. When $force is true (e.g. recovery-code unlock) the gate fires
	 * regardless of cadence but still only when a factor is enrolled.
	 *
	 * @return LogicResult|null
	 */
	function require_recent_second_factor(string $return_url, int $ttl = 300) {
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$uid = $this->get_user_id();
		$user = $uid ? new User($uid, TRUE) : null;
		if (!$this->user_has_second_factor($user)) {
			return null;
		}
		if ($this->has_recent_second_factor($ttl)) {
			return null;
		}
		return self::stepup_redirect($return_url);
	}

	/**
	 * The redirect to the step-up ceremony, for a caller that has already decided
	 * a confirmation is needed (a ProtectionLevelChange STEPUP verdict): it does
	 * not judge again, so the answer cannot change between two checks.
	 *
	 * @return LogicResult
	 */
	public static function stepup_redirect(string $return_url) {
		require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
		return LogicResult::redirect('/profile/verify-stepup?return=' . rawurlencode(self::same_site_return($return_url)));
	}

	/**
	 * A return path that stays on this site: one leading slash, not followed by
	 * a slash, and no backslash, control character or space anywhere. Browsers
	 * read `/\host` as `//host` and drop tabs and newlines inside a URL, so
	 * `/<tab>/host` is another site too. Anything else comes back as /profile.
	 */
	public static function same_site_return(string $return_url): string {
		return self::is_local_path($return_url) ? $return_url : '/profile';
	}

	/**
	 * Whether a string is a path on this site and nothing a browser reads as
	 * another: it starts with one slash, not two, and holds no backslash
	 * (a browser reads '/\host' as '//host'), space or control character.
	 * The one test for every address the site redirects to that a request
	 * supplied: same_site_return(), is_safe_return(), the stored return
	 * (set_return(), get_return()) and each page's own return parameter.
	 */
	public static function is_local_path(string $url): bool {
		return $url !== '' && $url[0] === '/'
			&& !(isset($url[1]) && $url[1] === '/')
			&& !preg_match('/[\x00-\x20\x7f\\\\]/', $url);
	}

	function get_permission() {
		if (!$this->get_user_id()) {
			return 0;
		}

		// A session used from another network (_is_major_ip_change) is a hijack indicator
		$client_ip = $this->_get_client_ip();
		$stored_ip = $client_ip ? $this->_stored_address_for($client_ip) : null;
		if ($stored_ip !== null) {
			if ($this->_is_major_ip_change($stored_ip, $client_ip)) {
				error_log(sprintf(
					'IP_VIOLATION get_permission: user_id=%s stored_ip=%s current_ip=%s page=%s',
					$_SESSION['usr_user_id'] ?? 'unknown',
					$stored_ip,
					$client_ip,
					GuardedPdo::addressShown((string)($_SERVER['REQUEST_URI'] ?? ''))
				));
				// Network identity change also ends this session's vault window
				// (specs/mailbox_security_levels.md § The Unlock Window): a laptop that
				// leaves the cafe re-locks when it reappears on another network.
				if (!empty($_SESSION['usr_user_id'])) {
					try {
						require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
						VaultUnlock::close((int)$_SESSION['usr_user_id'], 'user', VaultAudit::REASON_IP_CHANGE);
					} catch (\Throwable $e) {
						// The sign-in goes on, but a vault left open after a network
						// change is a fault someone must see.
						ErrorReference::log($e);
					}
				}
				return 0;
			}
		}

		return $_SESSION['permission'] ?? 0;
	}

	/**
	 * Get the real client IP address, accounting for Cloudflare and reverse proxies.
	 *
	 * Default mode prefers CF-Connecting-IP, falls back to X-Forwarded-For, then
	 * REMOTE_ADDR — right only for a record nothing is decided on, where a
	 * spoofed header costs nothing.
	 *
	 * $for_auth mode is for security decisions (e.g. API-key IP restrictions):
	 * CF-Connecting-IP is honored ONLY when the TCP peer is a verified
	 * Cloudflare edge address, and X-Forwarded-For is never trusted — otherwise
	 * a direct-to-origin request could spoof any allowed IP with one header.
	 */
	public static function get_client_ip(bool $for_auth = false) {
		$remote = $_SERVER['REMOTE_ADDR'] ?? '';
		if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])
				&& (!$for_auth || self::ip_is_cloudflare_edge($remote))) {
			return $_SERVER['HTTP_CF_CONNECTING_IP'];
		}
		if (!$for_auth && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			// X-Forwarded-For can contain multiple IPs; the first is the real client
			$ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
			return trim($ips[0]);
		}
		return $remote;
	}

	/**
	 * The address the session check stores at sign-in and compares on every
	 * request: the auth-grade one, so a cookie thief cannot pass the check by
	 * sending the victim's address in a forwarding header. Behind Cloudflare
	 * or a host's proxy this is still the visitor, because mod_remoteip has
	 * already put the visitor in REMOTE_ADDR (host_housekeeping.sh).
	 */
	private function _get_client_ip() {
		return self::get_client_ip(true);
	}

	/** Where the edge range list lives, relative to public_html. */
	const CLOUDFLARE_RANGES_FILE = 'includes/cloudflare_ip_ranges.txt';

	/**
	 * Cloudflare's published edge ranges, one CIDR per entry, read from
	 * CLOUDFLARE_RANGES_FILE. The installer (host_housekeeping.sh) reads the
	 * same file for Apache's RemoteIPTrustedProxy lines, so the address PHP
	 * trusts a CF-Connecting-IP from and the address fail2ban sees in the log
	 * are decided by one list.
	 *
	 * @return string[]
	 */
	public static function cloudflare_edge_ranges(): array {
		static $ranges = null;
		if ($ranges !== null) {
			return $ranges;
		}
		$ranges = array();
		$lines = @file(PathHelper::getIncludePath(self::CLOUDFLARE_RANGES_FILE), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		foreach (is_array($lines) ? $lines : array() as $line) {
			$line = trim($line);
			if ($line === '' || $line[0] === '#' || strpos($line, '/') === false) {
				continue;
			}
			$ranges[] = $line;
		}
		if ($ranges === array()) {
			error_log('SessionControl: ' . self::CLOUDFLARE_RANGES_FILE . ' is missing or empty; no address is treated as a Cloudflare edge');
		}
		return $ranges;
	}

	/** True when $ip is inside Cloudflare's published edge ranges (cloudflare_edge_ranges()). */
	public static function ip_is_cloudflare_edge(string $ip): bool {
		foreach (self::cloudflare_edge_ranges() as $range) {
			if (IpAddress::inPrefix($ip, $range)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How much of an address the session check compares: an IPv4 /16 and an
	 * IPv6 /32, each roughly one ISP's allocation, so a phone or a home
	 * connection handed a new address (or a new /64) inside its ISP stays
	 * signed in. Both are a judgement; some home ISPs hold IPv6 allocations
	 * wider than a /32, and if their customers show up in IP_VIOLATION lines
	 * the IPv6 length is the one to widen.
	 */
	const SESSION_NETWORK_BITS_IPV4 = 16;
	const SESSION_NETWORK_BITS_IPV6 = 32;

	/**
	 * The address this session's request is compared with: one per family.
	 * The session keeps the address it signed in from (ip_address); the
	 * first time it is used from the other family, that address is kept
	 * beside it (ip_address_other_family) and the request passes, because
	 * nothing relates a machine's IPv4 address to its IPv6 one. After that,
	 * each family is compared with its own address, so a session that has
	 * seen IPv6 cannot then move between IPv6 networks unchallenged. Null
	 * when there is nothing to compare (no stored address).
	 */
	private function _stored_address_for(string $client_ip): ?string {
		$stored = isset($_SESSION['ip_address']) ? (string)$_SESSION['ip_address'] : '';
		if ($stored === '') {
			return null;
		}
		$family = IpAddress::family($client_ip);
		if ($family === 0 || IpAddress::family($stored) === $family) {
			return $stored;
		}
		$other = isset($_SESSION['ip_address_other_family']) ? (string)$_SESSION['ip_address_other_family'] : '';
		if ($other !== '' && IpAddress::family($other) === $family) {
			return $other;
		}
		$_SESSION['ip_address_other_family'] = $client_ip;
		return $client_ip;
	}

	/**
	 * Is the session being used from another network than the one it was
	 * signed in from? Both addresses are compared as binary prefixes of their
	 * family. Two addresses of different families are not compared (callers
	 * pass the stored address of the request's own family,
	 * _stored_address_for()).
	 */
	private function _is_major_ip_change($stored_ip, $current_ip) {
		return IpAddress::sharePrefix((string)$stored_ip, (string)$current_ip,
			self::SESSION_NETWORK_BITS_IPV4, self::SESSION_NETWORK_BITS_IPV6) === false;
	}

	function check_permission($level, $msgtext=NULL){
		$this->ensure_session_valid();

		// Read before the session's own return is written below, so a POST
		// never hands the factor page its body as somewhere to come back to.
		$pending_return = $this->pending_return_for_request();
		if(!isset($_SESSION['loggedin'])){
			// The page asked for, with its own query string and never a posted
			// form's fields: after sign-in they would ride the return into a
			// URL (a password field among them) and replay the POST as a GET.
			$request_uri = $_SERVER['REQUEST_URI'] ?? '';
			$query_string = parse_url($request_uri, PHP_URL_QUERY);
			$this->set_return(
				parse_url($request_uri, PHP_URL_PATH) . '?' . $query_string);

			// A remembered sign-in waiting on its second factor proves it here
			// rather than signing in again.
			$this->divert_to_pending_factor($pending_return);

			//REDIRECT TO THE LOGIN PAGE
			if($msgtext) {
				$msgtext= urlencode($msgtext);
				header('Location: /login?msgtext=' . $msgtext);
				exit();
			}
			else {
				header('Location: /login');
				exit();
			}

		}
		else{
			$this->enforce_navigation_gates();

			if(!isset($_SESSION['permission']) || !Access::allows($level, (int)$_SESSION['permission'])){
				http_response_code(401);
				throw new SystemAuthenticationError(
					'Sorry, you do not have the needed permissions to view this page.', 401);
			}
		}
	}

	/**
	 * The navigation gates: a signed-in person who owes a password change,
	 * terms, the setup wizard or a second factor is held on the page that
	 * settles it. check_permission() runs these for the pages that call it, and
	 * RouteHelper runs them for every signed-in page request, so a page whose
	 * logic only asks is_logged_in() cannot step around them. Each gate names
	 * the paths it leaves alone (its own page, /logout, /api/v1/ for the
	 * enrollment calls). No web request, no gate.
	 *
	 * The gates are in order, and the first one owed decides: the password
	 * change, the terms and the recovery gate each hold the person on their own
	 * page and end the check there, so a later gate never sends them off the
	 * page that settles an earlier one.
	 */
	public function enforce_navigation_gates(): void {
		if (!isset($_SESSION['loggedin'])) {
			return;
		}
		// Every gate ends in a browser redirect, and on the CLI there is no
		// browser and no REQUEST_URI. Unguarded, a scheduled task or maintenance
		// script running as a user who still owes a password change (the admin
		// account the installer creates carries force_password_change from
		// birth) called header() into the void and exit()ed mid-run, with
		// nothing said about why. So no request, no gates.
		//
		// Resolved once, so the gates cannot disagree about what page is being
		// viewed. NULL means "not a request", which is not the same as a request
		// whose path happens to be empty.
		$current_path = (PHP_SAPI === 'cli')
			? NULL
			: parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
		if ($current_path === NULL) {
			return;
		}

		$to = $this->navigation_gate_target($current_path);
		if ($to !== NULL) {
			header('Location: ' . $to);
			exit();
		}
	}

	/**
	 * Where the navigation gates send a signed-in person viewing $path, or NULL
	 * to let the page render. The first gate owed decides.
	 *
	 * @param string $path the request path
	 * @return string|null
	 */
	public function navigation_gate_target(string $path): ?string {
		// A page_probe viewer is a throwaway made to see how a page renders,
		// not a person with an account to finish: no gate applies to it. On a
		// managed node (totp_require_admins on) the second-factor gate sent
		// every admin probe to /profile/security, so no admin page was ever
		// rendered (found 2026-12-06).
		if (PageProbe::active()) {
			return NULL;
		}
		// Check if user must change password before accessing any other page
		if ($this->must_change_password()) {
			// Don't redirect if already on the password change page or logging out
			if ($path !== '/change-password-required' && $path !== '/logout') {
				return '/change-password-required';
			}
			return NULL;
		}

		// Check if user must accept terms before accessing any other page
		if ($this->must_accept_terms()) {
			if ($path !== '/terms-accept' && $path !== '/logout') {
				return '/terms-accept';
			}
			return NULL;
		}

		// Recovery gate: an account signed in on its password alone, past a
		// factor it still holds (a DNS recovery, or a lost passkey that had to
		// be kept). It is held to setting up a new authenticator app before
		// anything else. Before the setup wizard, and /setup is not left alone:
		// the wizard sets up no app, and shows its sign-in step as done because
		// of the very passkey that is lost. The step-up page is: a person who
		// still has one of the account's passkeys confirms with it there,
		// which ends the hold.
		if ($this->must_enroll_after_recovery()) {
			if ($path !== '/profile/security' && $path !== '/profile/verify-stepup'
					&& $path !== '/logout'
					&& strpos($path, '/api/v1/') !== 0) {
				$msgtxt = urlencode(DnsRecovery::enrolMessage($this->get_user()));
				return '/profile/security?msgtext=' . $msgtxt;
			}
			return NULL;
		}

		// First-login setup wizard (specs/setup_wizard.md): an account that
		// has never dismissed the wizard and has outstanding setup steps is
		// taken to /setup. Sits BEFORE the 2FA gates on purpose — the wizard
		// mounts the same enrollment ceremonies, so a fresh admin enrolls
		// there; dismissing without enrolling lands on the stricter gates
		// below. SetupSteps::interruptExempt() lists the paths left alone.
		require_once(PathHelper::getIncludePath('includes/SetupSteps.php'));
		// shouldInterrupt() first: it is free once the session is clear, and
		// when it says yes it has loaded the plugin bootstraps whose quiet pages
		// (a purchase under way) interruptExempt() then reads.
		if (SetupSteps::shouldInterrupt() && !SetupSteps::interruptExempt($path)) {
			SetupSteps::rememberDestination();
			return '/setup';
		}

		// Enforce a second factor on admin accounts when totp_require_admins
		// is set (security_inventory S4: on by default on a managed node).
		// Exempt /profile/security (where they enable it), /setup (which
		// mounts the same enrollment) and /logout to avoid loops, and ALL
		// /api/v1/ requests: the gate governs page navigation, but the
		// security page does its enrollment through /api/v1 fetches
		// (passkey_register_*, TOTP setup) that call check_permission()
		// themselves — an HTML redirect inside a JSON fetch would make
		// enrollment impossible. Protected content over the API is already
		// independently vault-gated.
		if ($this->must_enable_totp_for_admin()) {
			// /services_connected is the one-time return from the wizard's Connect
			// button, carrying the site's new credential: turned away here, the link
			// is made at the store and lost on this site.
			if ($path !== '/profile/security' && $path !== '/setup'
					&& $path !== '/logout' && $path !== '/services_connected'
					&& strpos($path, '/api/v1/') !== 0) {
				$msgtxt = urlencode('Your administrator account requires a second factor: an authenticator app or a passkey.');
				return '/profile/security?msgtext=' . $msgtxt;
			}
		}

		// Vault re-enrollment gate: a vault holder left with zero second
		// factors is blocked until one is enrolled — after an administrative
		// reset, or after setting up a browser-held vault by passphrase
		// alone (the setup ceremony says so up front). Same surface +
		// exemptions as the admin gate.
		if ($this->must_enroll_2fa_for_vault()) {
			if ($path !== '/profile/security' && $path !== '/setup'
					&& $path !== '/logout'
					&& strpos($path, '/api/v1/') !== 0) {
				$msgtxt = urlencode('Your account holds an encrypted vault, so it needs a second way to sign in - add a passkey or an authenticator app to continue.');
				return '/profile/security?msgtext=' . $msgtxt;
			}
		}

		// Domain-move gate: an account whose second factor was a passkey made
		// for an address the site has since left signs in with its password
		// alone (that passkey counts nowhere here), so it is held to adding a
		// new one before anything else. Same surface + exemptions.
		if ($this->must_reenroll_after_domain_move()) {
			if ($path !== '/profile/security' && $path !== '/setup'
					&& $path !== '/logout'
					&& strpos($path, '/api/v1/') !== 0) {
				$msgtxt = urlencode('This site moved to a new address, so the passkey you used no longer works here - add a new passkey or an authenticator app to continue.');
				return '/profile/security?msgtext=' . $msgtxt;
			}
		}

		return NULL;
	}

	/**
	 * True while the signed-in account is in the days after a DNS account
	 * recovery in which its password signs in without the second factor it
	 * still holds (DnsRecovery::factorWaived()). Enrolling an authenticator
	 * app ends it at once; so does confirming with a passkey from before the
	 * recovery; and it lapses by itself, after which sign-in asks for the old
	 * factor again. Asked on every page: one read of the session's own user row.
	 */
	function must_enroll_after_recovery(): bool {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}
		return DnsRecovery::factorWaived($this->get_user());
	}

	/**
	 * Returns true if the current user has admin permission (>=5) AND the
	 * totp_require_admins setting is enabled AND the account holds no usable
	 * second factor. Used to gate admin pages until one is enrolled.
	 *
	 * A passkey satisfies it as well as an authenticator app: the requirement
	 * exists against a stolen session — phishing that relays a code in real
	 * time — and a passkey resists that where a code does not, so forcing a
	 * passkey holder onto an authenticator app would lower their posture to
	 * pass a gate meant to raise it (security_inventory S4).
	 */
	function must_enable_totp_for_admin() {
		if (!isset($_SESSION['usr_user_id'])) return false;
		if (!Access::allows(Access::staffLevel(), (int)($_SESSION['permission'] ?? 0))) return false;
		$settings = Globalvars::get_instance();
		if (!$settings->get_setting('totp_require_admins')) return false;
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		$user = new User($_SESSION['usr_user_id'], true);
		return !$this->user_has_second_factor($user);
	}

	/**
	 * True when the signed-in account holds a live passkey made for another
	 * domain (Passkey::works_here() false: the site has moved since) and no
	 * second factor that works here. Such an account signs in with its
	 * password alone, so it is gated until it enrolls a new factor, as a
	 * factorless vault holder is (owner 2026-11-28, Q1 b). Removing the old
	 * passkey instead ends it: the account is then one with no second factor,
	 * as any may be, still held by the vault gate when it holds a vault and by
	 * the admin gate where admins must have one.
	 *
	 * Asked on every page, so the rare case is found first with one indexed
	 * query (any live passkey of another domain), and the factor check runs
	 * only then. Off when passkeys are switched off, or the site has no
	 * webDir to judge domains by.
	 */
	function must_reenroll_after_domain_move(): bool {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}
		$settings = Globalvars::get_instance();
		if (!$settings->get_setting('passkeys_enabled')) {
			return false;
		}
		require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
		$rp_id = Passkey::current_rp_id();
		if ($rp_id === '') {
			return false;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT 1 FROM pkc_passkey_credentials WHERE pkc_usr_user_id = ? AND pkc_delete_time IS NULL
			   AND pkc_rp_id IS NOT NULL AND pkc_rp_id <> ? LIMIT 1');
		$q->execute(array((int)$_SESSION['usr_user_id'], $rp_id));
		if (!$q->fetchColumn()) {
			return false;
		}
		require_once(PathHelper::getIncludePath('data/users_class.php'));
		return !$this->user_has_second_factor(new User((int)$_SESSION['usr_user_id'], true));
	}

	/**
	 * Drop the cached "does this user hold a vault" answer, so the vault
	 * re-enrollment gate asks again on the next page. Called when a vault is
	 * created mid-session: a factorless account that just set one up is held
	 * to the rule from its next page, not from its next sign-in.
	 *
	 * Safe from an API action: the browser credential releases the session
	 * lock right after reading identity, so this re-opens it for the one write
	 * and releases it again.
	 */
	function forget_vault_posture(): void {
		$was_active = session_status() === PHP_SESSION_ACTIVE;
		if (!$was_active) {
			$this->reopen();
		}
		unset($_SESSION['has_encryption_vault'], $_SESSION['has_encryption_vault_uid']);
		if (!$was_active && php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
	}

	/**
	 * A vault holder with zero second factors is a state unreachable through
	 * self-service (the possession-factor invariant refuses both removal
	 * orders) - it exists only after an administrative factor reset. Gate
	 * navigation until a factor is enrolled: vault existence is session-cached,
	 * the factor check stays live so enrolling clears the gate immediately.
	 *
	 * Any factor at all satisfies it - this gate exists to undo a zero-factor
	 * state, not to raise the account's posture.
	 */
	function must_enroll_2fa_for_vault() {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}
		// The cache records WHOSE answer it is. One session can hold more than
		// one user over its life - an admin using "log in as user", or a second
		// sign-in without a logout - and a cached yes carried across that switch
		// would gate a factorless user who owns no vault at all.
		$uid = (int)$_SESSION['usr_user_id'];
		if (!isset($_SESSION['has_encryption_vault'])
				|| ($_SESSION['has_encryption_vault_uid'] ?? null) !== $uid) {
			$_SESSION['has_encryption_vault'] = false;
			$_SESSION['has_encryption_vault_uid'] = $uid;
			try {
				$vaults = new MultiUserEncryptionVault(array('user_id' => $uid));
				$_SESSION['has_encryption_vault'] = $vaults->count() > 0;
			} catch (\Throwable $e) {
				$_SESSION['has_encryption_vault'] = false;
			}
		}
		if (!$_SESSION['has_encryption_vault']) {
			return false;
		}
		$user = new User($_SESSION['usr_user_id'], true);
		return !$this->user_has_second_factor($user);
	}

	/**
	 * Check if the current user must change their password: the account is
	 * flagged to choose its own (usr_force_password_change), or, on a secure
	 * connection, its password crossed plain http (password_exposed()). On
	 * plain http the second is not asked: a new password typed there would
	 * cross unprotected in turn.
	 * @return bool True if password change is required
	 */
	function must_change_password() {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}

		// Cache the result in session to avoid repeated DB queries
		if (!isset($_SESSION['force_password_change'])) {
			require_once(PathHelper::getIncludePath('data/users_class.php'));
			$user = new User($_SESSION['usr_user_id'], true);
			$_SESSION['force_password_change'] = (bool)$user->get('usr_force_password_change');
		}

		return $_SESSION['force_password_change']
			|| (LibraryFunctions::isSecure() && $this->password_exposed());
	}

	/** Whether the signed-in account's password crossed plain http since it was last changed (cached per session). */
	function password_exposed(): bool {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}
		if (!isset($_SESSION['password_exposed'])) {
			$user = new User($_SESSION['usr_user_id'], true);
			$_SESSION['password_exposed'] = $user->get('usr_password_exposed_time') !== NULL;
		}
		return $_SESSION['password_exposed'];
	}

	/**
	 * Check whether the current user still owes terms acceptance (TermsOwed).
	 * Cached in session to avoid per-request DB hits; the cache is
	 * cleared on /terms-accept submit and on logout.
	 */
	function must_accept_terms() {
		if (!isset($_SESSION['usr_user_id'])) {
			return false;
		}

		if (!isset($_SESSION['terms_accepted'])) {
			require_once(PathHelper::getIncludePath('data/users_class.php'));
			$user = new User($_SESSION['usr_user_id'], true);
			$_SESSION['terms_accepted'] = TermsOwed::owed($user) === null;
		}

		return !$_SESSION['terms_accepted'];
	}

	// Log somebody into the site and store their information in the session.
	// $by_admin: an administrator enters the account (Log in as user).
	function store_session_variables($user, bool $by_admin = false) {
		// The signed-in identity moves here: nobody's held row outlives it (get_user()).
		self::forget_user();
		if (!$user->actions_allowed()) {
			throw new SystemDisplayablePermanentError(
				'This account is currently de-activated.  Please contact us to resolve the situation.');
		}
		// Every website door (password, passkey, remember-me, app bridge,
		// checkout, log in as user) arrives here.
		if ($user->is_machine_account()) {
			throw new SystemDisplayablePermanentError('This is a machine account. It has no website sign-in.');
		}
		if (!$by_admin && $user->waits_for_sign_ups()) {
			throw new SystemDisplayablePermanentError(User::SIGN_UPS_CLOSED);
		}

		// Whoever was signed in here leaves now (Log in as user, a second
		// sign-in with no sign-out). Their vault window is found by the session
		// id, which is about to change: left open, nobody could reach it and the
		// key would stay in memory until its time ran out.
		$leaving = (int)($_SESSION['usr_user_id'] ?? 0);
		if ($leaving && session_id() !== '') {
			try {
				VaultUnlock::close($leaving, 'user', VaultAudit::REASON_LOGOUT);
				if ($leaving !== (int)$user->key) {
					VaultClientResume::drop();
				}
			} catch (\Throwable $e) {
				error_log('sign-in: vault window close failed: ' . $e->getMessage());
			}
		}

		// Regenerate session ID to prevent session fixation attacks. On the
		// command line there is no cookie to fix and, once anything has been
		// printed, nothing to send it with.
		if (session_status() === PHP_SESSION_ACTIVE && (PHP_SAPI !== 'cli' || !headers_sent())) {
			SessionGuard::rotate();
		}

		// Cached per-user posture must not survive an identity switch: one
		// session holds more than one user over its life ("log in as user", a
		// second sign-in without a logout), and a stale answer here gates the
		// arriving user on the departing user's vault or password flag.
		unset($_SESSION['has_encryption_vault'],
			$_SESSION['has_encryption_vault_uid'],
			$_SESSION['force_password_change'],
			$_SESSION['password_exposed']);

		$_SESSION['loggedin'] = TRUE;
		$_SESSION['usr_user_id'] = $user->key;
		$_SESSION['session_generation'] = (int)$user->get('usr_session_generation');
		$_SESSION['ip_address'] = $this->_get_client_ip();
		unset($_SESSION['ip_address_other_family']);
		$_SESSION['timezone'] = $user->get('usr_timezone');
		$_SESSION['terms_accepted'] = TermsOwed::owed($user) === null;

		$_SESSION['permission'] = $user->get('usr_permission');
		// Store the original user
		$_SESSION['initial_usr_user_id'] = $user->key;

		// A top administrator arriving, by any website door, stops every
		// three-day DNS account recovery of another account: they can do the
		// rescue by hand.
		DnsRecovery::noteSessionOpened($user);
	}



	function get_raw($key) {
		return isset($_SESSION[$key]) ? $_SESSION[$key] : NULL;
	}


	//SETS THE SESSION VARIABLES FOR WHERE A USER IS REDIRECTED AFTER AN ACTION
	function set_return($returnlocation=""){
		if(!$returnlocation){
			// None on the command line (a task, the test harness). A browser
			// sends a backslash in a query string as it is; encoded, it is a
			// plain character wherever it sits, so a search for a\b still
			// has a way back.
			$returnlocation = str_replace('\\', '%5C', (string)($_SERVER['REQUEST_URI'] ?? ''));
		}
		// The address as it was typed, and a page is served at more than one
		// spelling: //other.site/../admin/admin_users is this site's page and
		// another site's address. Only a path on this site is kept
		// (is_local_path()); anything else stores no return.
		$_SESSION['returnurl'] = self::is_local_path((string)$returnlocation) ? (string)$returnlocation : '';
	}

	function get_return() {
		if(isset($_SESSION['returnurl']) && self::is_local_path((string)$_SESSION['returnurl'])){
			return $_SESSION['returnurl'];
		}
		return FALSE;
	}

	/** Forget the post-login destination. */
	function clear_return() {
		$_SESSION['returnurl'] = NULL;
	}

	/**
	 * A destination a page may hand the sign-in form (/login?return=/somewhere)
	 * and the form may store: a local path only (is_local_path(): no scheme,
	 * no protocol-relative host, no backslash or control character), and
	 * never /login itself. The same rule the
	 * post-login redirect applies when it reads the slot back.
	 */
	static function is_safe_return($candidate) {
		$candidate = (string)$candidate;
		return self::is_local_path($candidate) && strpos($candidate, '/login') !== 0;
	}

	//THE FORMFIELDS FUNCTIONS STORE A FORM FOR LATER RETRIEVAL (AFTER AN ERROR FOR EXAMPLE)
	//TO USE, CALL SET_FORMFIELDS SAVE ON THE FORM THAT NEEDS TO BE SAVED, THEN CALL SAVE_FORMFIELDS FROM THE DATA FILE FOR THAT FORM
	function set_formfields_save($formname){
		$_SESSION['formname'] = $formname;
	}

	function save_formfields($formname=''){

			if($formname != ''){
				$_SESSION['formname'] = $formname;
			}
			// Kept to refill the form after a refusal. A secret is never kept in
			// the session: passwords, card details, tokens. The match is on the
			// top-level field name and by substring, so a field named, say,
			// 'passport' or 'cardholder_name' is dropped too; name such a field
			// so it survives if a form needs it refilled.
			$keep = array();
			foreach ($_POST as $key => $value) {
				if (preg_match('/pass|pwd|card|cvc|cvv|secret|token|csrf/i', (string)$key)) {
					continue;
				}
				$keep[$key] = $value;
			}
			$_SESSION['formfields'] = serialize($keep);

	}

	function get_formfields($formname){

			if(isset($_SESSION['formname']) && isset($_SESSION['formfields']) && $_SESSION['formname'] == $formname && $_SESSION['formfields'] != ''){
				return((object)unserialize($_SESSION['formfields'], ['allowed_classes' => false]));
			}
			else{
				return FALSE;
			}
	}

	function get_formfields_array($formname){

			if(isset($_SESSION['formname']) && isset($_SESSION['formfields']) && $_SESSION['formname'] == $formname && $_SESSION['formfields'] != ''){
				return(unserialize($_SESSION['formfields'], ['allowed_classes' => false]));
			}
			else{
				return FALSE;
			}

	}

	function clear_formfields(){

			$_SESSION['formname'] = "";
			$_SESSION['formfields'] = "";

	}

}
?>
