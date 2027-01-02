<?php
/**
 * JoinerySso — single sign-on between Joinery sites (specs/single_sign_on.md).
 *
 * No site is the master. Every account has one home, the site where its
 * password, passkeys and second factor live. A site vouches for the accounts
 * whose home it is, to the sites on its vouch list; a site accepts people from
 * the sites on its accept list. Only identity travels.
 *
 * Neither site holds a secret for the other. The handoff is the
 * authorization-code exchange with a proof key:
 *
 *   1. beginArrival()   (arriving site) keeps a ticket and a proof in the
 *                       visitor's session and sends the browser to the home
 *                       site with the ticket and a hash of the proof.
 *   2. issueCode()      (home site) once the person is signed in there and
 *                       has pressed Continue for that site: a one-time code,
 *                       tied to the site and to the proof's hash.
 *   3. finishArrival()  (arriving site) checks the ticket against the session
 *                       and posts the code and the proof to the home site.
 *   4. redeem()         (home site) claims the code once, checks the proof,
 *                       and answers with who the person is.
 *   5. planArrival()    (arriving site) finds the local account, changing
 *                       nothing; completeArrival() makes or links it and
 *                       brings it up to date, once the account's own rules
 *                       (standing, allowed address, second factor) are met.
 *
 * The code is only ever sent to a listed site's own callback, and is no use
 * without the proof, which never left the session that started.
 *
 * Every write this plugin makes with nobody signed in, or on a page view, is
 * made in this file (tests/unit/core_api_mechanical_test.php lists it).
 *
 * @version 1.4 - an account nobody has signed up with (User::never_signed_up()) is a new arrival: the setting for those
 *   decides
 * @version 1.3 - in the 30 days after a DNS recovery no new link is made and a changed email is not copied
 * @version 1.2 - no vouching for an account entered through Log in as user
 * @version 1.1 - an account made for an arriving person is not taken to the set-up wizard, which asked for a password it does not have
 * @version 1.0
 */

/** A refusal whose message is for the person in front of the page. */
class JoinerySsoRefusal extends Exception {}

class JoinerySso {

	/** How long a one-time code is good for. */
	const CODE_SECONDS = 60;
	/** How long a started arrival waits for the browser to come back. */
	const ATTEMPT_SECONDS = 600;
	/** Started arrivals one browser session holds at once. */
	const ATTEMPTS_KEPT = 8;
	const ATTEMPTS_KEY = 'joinery_sso_attempts';
	/** An arrival waiting on the local account's second factor. */
	const PENDING_KEY = 'joinery_sso_pending';
	/** RequestLogger feature for the attempt limits. */
	const FEATURE = 'joinery_sso';

	// ------------------------------------------------------------------
	// Addresses and lists
	// ------------------------------------------------------------------

	/**
	 * A site's address as it is stored and compared: https://host or
	 * https://host:port, lower case, nothing after it. NULL for anything else
	 * (plain http, a path, a query, a user name).
	 */
	public static function normalizeAddress(string $raw): ?string {
		$raw = trim($raw);
		if ($raw === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $raw)) {
			return null;
		}
		if (!preg_match('#^[a-z][a-z0-9+.\-]*://#i', $raw)) {
			$raw = 'https://' . $raw;
		}
		$parts = parse_url($raw);
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
			return null;
		}
		if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			return null;
		}
		if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
			return null;
		}
		$host = strtolower($parts['host']);
		// A DNS name, an IPv4 address, or an IPv6 address in brackets.
		if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*$/', $host)
				&& !preg_match('/^\[[0-9a-f:.]+\]$/', $host)) {
			return null;
		}
		$port = isset($parts['port']) ? (int)$parts['port'] : 443;
		if ($port < 1 || $port > 65535) {
			return null;
		}
		$address = 'https://' . $host . ($port === 443 ? '' : ':' . $port);
		return strlen($address) <= 255 ? $address : null;
	}

	/** This site's own address in the same form, or NULL when it is not served over https. */
	public static function ownAddress(): ?string {
		return self::normalizeAddress(rtrim((string)LibraryFunctions::get_absolute_url(''), '/'));
	}

	/** The row for an address on one of the two lists, or NULL. */
	public static function findSite(string $role, string $address): ?SsoSite {
		$normal = self::normalizeAddress($address);
		if ($normal === null) {
			return null;
		}
		return (new MultiSsoSite(array('jss_role' => $role, 'jss_address' => $normal)))->first();
	}

	/** Every site on one of the two lists, oldest first. */
	public static function sites(string $role): MultiSsoSite {
		return new MultiSsoSite(array('jss_role' => $role), array('jss_sso_site_id' => 'ASC'));
	}

	/**
	 * Put a site on a list. The admin page's save: the model's class (config)
	 * checks who is asking.
	 * @throws JoinerySsoRefusal naming what is wrong with the address
	 */
	public static function addSite(string $role, string $address): SsoSite {
		if ($role !== SsoSite::ROLE_VOUCH && $role !== SsoSite::ROLE_ACCEPT) {
			throw new JoinerySsoRefusal('Unknown list.');
		}
		$normal = self::normalizeAddress($address);
		if ($normal === null) {
			throw new JoinerySsoRefusal('Enter the other site\'s address as https://its.domain, with nothing after the domain.');
		}
		if ($normal === self::ownAddress()) {
			throw new JoinerySsoRefusal('That is this site\'s own address.');
		}
		if (self::findSite($role, $normal) !== null) {
			throw new JoinerySsoRefusal($normal . ' is already on that list.');
		}
		$site = new SsoSite(NULL);
		$site->set('jss_address', $normal);
		$site->set('jss_role', $role);
		$site->save();
		$site->load();
		return $site;
	}

	// ------------------------------------------------------------------
	// The arriving site
	// ------------------------------------------------------------------

	/** base64url(sha256(proof)): what the home site is shown in place of the proof. */
	public static function challengeOf(string $proof): string {
		return rtrim(strtr(base64_encode(hash('sha256', $proof, true)), '+/', '-_'), '=');
	}

	/**
	 * Start an arrival through a site on the accept list. Keeps a ticket and
	 * a proof in this browser's session and returns the address at the home
	 * site to send the browser to.
	 *
	 * @param string $return A path on this site to land on once signed in, or ''
	 * @throws JoinerySsoRefusal when this site is not served over https
	 */
	public static function beginArrival(SsoSite $site, string $return): string {
		if ($site->get('jss_role') !== SsoSite::ROLE_ACCEPT) {
			throw new JoinerySsoRefusal('This site does not accept sign-ins from there.');
		}
		$own = self::ownAddress();
		if ($own === null || !LibraryFunctions::isSecure()) {
			throw new JoinerySsoRefusal('Signing in through another site needs this site to be on https.');
		}

		$ticket = bin2hex(random_bytes(16));
		$proof  = bin2hex(random_bytes(32));

		$attempts = self::liveAttempts();
		$attempts[$ticket] = array(
			'site_id' => (int)$site->key,
			'proof'   => $proof,
			'return'  => SessionControl::is_safe_return($return) ? $return : '',
			'expires' => time() + self::ATTEMPT_SECONDS,
		);
		// The newest few: a browser sent here over and over fills nothing.
		$_SESSION[self::ATTEMPTS_KEY] = array_slice($attempts, -self::ATTEMPTS_KEPT, null, true);

		return $site->get('jss_address') . '/joinery_sso/approve?' . http_build_query(array(
			'site'      => $own,
			'ticket'    => $ticket,
			'challenge' => self::challengeOf($proof),
		));
	}

	/** This session's started arrivals that have not run out. */
	private static function liveAttempts(): array {
		$attempts = isset($_SESSION[self::ATTEMPTS_KEY]) && is_array($_SESSION[self::ATTEMPTS_KEY])
			? $_SESSION[self::ATTEMPTS_KEY] : array();
		$now = time();
		return array_filter($attempts, function ($attempt) use ($now) {
			return is_array($attempt) && (int)($attempt['expires'] ?? 0) >= $now;
		});
	}

	/**
	 * The browser is back from the home site with a code. Checks the ticket
	 * against this session (once), asks the home site who the person is, and
	 * finds the local account it is for. Changes nothing and opens no
	 * session: the caller does both (sso_callback_logic).
	 *
	 * @param array         $input    The callback's query: ticket, code
	 * @param callable|null $redeemer In place of the call to the home site
	 *                                (tests): fn(string $home, string $code, string $proof, string $own): array
	 * @return array ['identity' => array, 'plan' => array (planArrival()), 'return' => string, 'home' => string]
	 * @throws JoinerySsoRefusal
	 */
	public static function finishArrival(array $input, ?callable $redeemer = null): array {
		$ticket = (string)($input['ticket'] ?? '');
		$code   = (string)($input['code'] ?? '');

		$attempts = self::liveAttempts();
		$attempt = ($ticket !== '' && isset($attempts[$ticket])) ? $attempts[$ticket] : null;
		// Single use, whatever comes next.
		unset($attempts[$ticket]);
		$_SESSION[self::ATTEMPTS_KEY] = $attempts;

		if ($attempt === null) {
			throw new JoinerySsoRefusal('This sign-in was not started from this browser, or it took too long. Start again from the sign-in page.');
		}
		if (!preg_match('/^[0-9a-f]{64}$/', $code)) {
			throw new JoinerySsoRefusal('The other site sent nothing to sign in with. Start again from the sign-in page.');
		}

		$site = (new MultiSsoSite(array('jss_sso_site_id' => (int)$attempt['site_id'], 'jss_role' => SsoSite::ROLE_ACCEPT)))->first();
		$own = self::ownAddress();
		if ($site === null || $own === null) {
			throw new JoinerySsoRefusal('This site no longer accepts sign-ins from there.');
		}
		$home = (string)$site->get('jss_address');

		$identity = $redeemer !== null
			? $redeemer($home, $code, (string)$attempt['proof'], $own)
			: self::askHome($home, $code, (string)$attempt['proof'], $own);

		// The answer names the site that gave it and the site it is for.
		if (!is_array($identity)
				|| (string)($identity['home'] ?? '') !== $home
				|| (string)($identity['audience'] ?? '') !== $own
				|| !preg_match('/^[0-9a-f]{32,64}$/', (string)($identity['account'] ?? ''))) {
			throw new JoinerySsoRefusal(self::hostOf($home) . ' did not confirm this sign-in. Start again from the sign-in page.');
		}

		return array(
			'identity' => $identity,
			'plan'     => self::planArrival($home, $identity),
			'return'   => (string)$attempt['return'],
			'home'     => $home,
		);
	}

	/**
	 * Redeem a code at the home site: one POST to its joinery_sso/redeem
	 * action, over verified https, no redirect followed.
	 * @throws JoinerySsoRefusal
	 */
	private static function askHome(string $home, string $code, string $proof, string $own): array {
		$refused = new JoinerySsoRefusal(self::hostOf($home) . ' did not confirm this sign-in. Start again from the sign-in page.');
		try {
			$client = new SafeHttpClient(array('allowed_ports' => null, 'max_response_bytes' => 65536));
			$response = $client->post(
				$home . '/api/v1/action/joinery_sso/redeem',
				(string)json_encode(array('code' => $code, 'proof' => $proof, 'site' => $own)),
				array('Content-Type' => 'application/json', 'Accept' => 'application/json')
			);
		} catch (Throwable $e) {
			error_log('JoinerySso: could not reach ' . $home . ' to redeem a code: ' . $e->getMessage());
			throw $refused;
		}
		$answer = $response->isSuccess() ? $response->json() : null;
		if (!is_array($answer) || !isset($answer['data']) || !is_array($answer['data'])) {
			error_log('JoinerySso: ' . $home . ' refused a code (HTTP ' . (int)$response->status . ').');
			throw $refused;
		}
		return $answer['data'];
	}

	/**
	 * Which local account a vouched-for person is, and what arriving would
	 * do to it. Reads only (specs/single_sign_on.md, Matching).
	 *
	 * @return array ['user' => User|null (null: an account would be made),
	 *                'link' => SsoLink|null (the link that exists, to this home),
	 *                'first' => bool (the account is not yet linked under this name)]
	 * @throws JoinerySsoRefusal
	 */
	public static function planArrival(string $home, array $identity): array {
		$host     = self::hostOf($home);
		$name     = (string)$identity['account'];
		$email    = strtolower(trim((string)($identity['email'] ?? '')));
		$verified = !empty($identity['email_verified']) && $email !== '';

		$link = (new MultiSsoLink(array('jsl_home_address' => $home, 'jsl_home_identifier' => $name)))->first();
		if ($link !== null) {
			// 1. Seen before.
			$user = new User((int)$link->get('jsl_usr_user_id'), TRUE);
			if (!$user->key || $user->get('usr_delete_time')) {
				throw new JoinerySsoRefusal(User::CLOSED_ACCOUNT_MESSAGE);
			}
			if (self::isStaff($user)) {
				// Raised to staff after it was linked: it stops arriving.
				throw new JoinerySsoRefusal('Admin accounts sign in on this site directly, with their own password.');
			}
			return array('user' => $user, 'link' => $link, 'first' => false);
		}

		// 2. An unconfirmed email matches nothing and makes nothing.
		if (!$verified) {
			throw new JoinerySsoRefusal('Your email address is not confirmed at ' . $host . '. Confirm it there, then sign in here again.');
		}

		$user = User::GetByEmail($email);
		if ($user !== null && $user->get('usr_delete_time')) {
			throw new JoinerySsoRefusal(User::CLOSED_ACCOUNT_MESSAGE);
		}
		// 4. Nobody here yet: no account, or one that a booking or a list made
		// and nobody has signed up with.
		$newcomer = $user === null || $user->never_signed_up();
		if ($newcomer && !Globalvars::get_instance()->get_setting('joinery_sso_create_accounts')) {
			throw new JoinerySsoRefusal('You have no account on this site, and it is not making new ones for people arriving from ' . $host . '.');
		}
		if ($user === null) {
			return array('user' => null, 'link' => null, 'first' => true);
		}

		// 3. A local account already has that email. Linking it must need no
		// less than Forgot Password needs for the same account: a confirmed
		// address here, recovery by email allowed, and (the caller's part) any
		// second factor it holds. A newcomer's address is confirmed by this
		// arrival, and their account holds no sign-in of anyone else's.
		if (!$newcomer && !$user->get('usr_is_activated')) {
			throw new JoinerySsoRefusal('An account here already uses ' . $email . ', and its address was never confirmed. Sign in to it here with its password and confirm the address, or ask an admin of this site.');
		}
		if (self::isStaff($user)) {
			throw new JoinerySsoRefusal('Admin accounts sign in on this site directly, with their own password.');
		}
		if ($user->get('usr_password_recovery_disabled')) {
			throw new JoinerySsoRefusal('The account here for ' . $email . ' does not allow its password to be reset by email, so it cannot be joined to your ' . $host . ' account. Sign in to it here with its password.');
		}
		$other = (new MultiSsoLink(array('jsl_usr_user_id' => (int)$user->key)))->first();
		if ($other !== null && (string)$other->get('jsl_home_address') !== $home) {
			throw new JoinerySsoRefusal('The account here for ' . $email . ' signs in through ' . self::hostOf((string)$other->get('jsl_home_address')) . '.');
		}
		// A link is a way in that would outlast its holder taking the account
		// back, so none is made in the 30 days after a recovery through DNS.
		$brake = DnsRecovery::brakeMessage($user);
		if ($brake !== null) {
			throw new JoinerySsoRefusal($brake);
		}
		// Linked to this home under another name: the home site was rebuilt
		// or restored and names the account anew. It is linked again, by the
		// rules of a first link.
		return array('user' => $user, 'link' => $other, 'first' => true);
	}

	/**
	 * Make or link the local account for a vouched-for person and bring its
	 * name (and, when $email_follows, its confirmed email) up to date with
	 * its home site. The caller has met the account's own rules first: an
	 * existing account is in good standing at an allowed address
	 * (Login2fa::mayBeVouched()), and a second factor it owes is proved.
	 *
	 * Nobody need be signed in and the browser arrived by a redirect: the
	 * code the home site redeemed is the authority for these writes.
	 *
	 * @param int|null $expected The account the caller checked: a plan that
	 *                           now names another is refused
	 * @param bool $email_follows False for an account that holds a second
	 *                           factor its sign-ins do not ask for (the
	 *                           sensitive_only cadence); true when it holds
	 *                           none, proved it now, or is on every_login in
	 *                           a browser that proved it earlier
	 * @throws JoinerySsoRefusal
	 */
	public static function completeArrival(string $home, array $identity, ?int $expected, bool $email_follows): User {
		return SystemBase::server_initiated_write(function () use ($home, $identity, $expected, $email_follows) {
			return SystemBase::rule_checked_write(function () use ($home, $identity, $expected, $email_follows) {
				try {
					return self::applyArrival($home, $identity, $expected, $email_follows);
				} catch (PDOException | DisplayableUserException $e) {
					if ($e instanceof PDOException && (string)$e->getCode() !== '23505') {
						throw $e;
					}
					// Two arrivals of one person at once: the other made the
					// account or the link first, and this save met its unique
					// columns. Read again: this one is now seen-before, or is
					// refused for the reason that still stands.
					return self::applyArrival($home, $identity, $expected, $email_follows);
				}
			});
		});
	}

	private static function applyArrival(string $home, array $identity, ?int $expected, bool $email_follows): User {
		$plan  = self::planArrival($home, $identity);
		$user  = $plan['user'];
		$link  = $plan['link'];
		$email = strtolower(trim((string)($identity['email'] ?? '')));
		$verified = !empty($identity['email_verified']) && $email !== '';

		if ((int)($user->key ?? 0) !== (int)$expected) {
			throw new JoinerySsoRefusal('Your account changed while you were signing in. Start again from the sign-in page.');
		}

		$newcomer = $user === null || $user->never_signed_up();
		if ($user === null) {
			$first = trim(strip_tags((string)($identity['first_name'] ?? '')));
			$last  = trim(strip_tags((string)($identity['last_name'] ?? '')));
			if ($first === '') {
				$guess = User::guessNameFromEmail($email);
				$first = $guess['first_name'];
				$last  = $last !== '' ? $last : $guess['last_name'];
			}
			// No password of the person's own (let_in stores one nobody knows)
			// and no welcome or activation mail.
			$user = User::CreateNew(array(
				'usr_first_name' => $first,
				'usr_last_name'  => $last,
				'usr_email'      => $email,
				'send_emails'    => false,
				'let_in'         => true,
			));
		} elseif ($newcomer) {
			$user->let_in();
		}
		if ($newcomer) {
			// The home site confirmed the address, and that is recorded as every
			// proof of one is.
			$user->email_verify_user(TRUE, TRUE, 'single_sign_on');
			// The set-up wizard opens with this site's own passkeys and asks for
			// a password here first: this account has none, and signs in at its
			// home. It counts as left; a site step still shows if the account is
			// ever made an admin.
			$user->set('usr_setup_dismissed_time', gmdate('Y-m-d H:i:s'));
			SetupSteps::recordSeen($user, 0);
			$user->save();
		}

		if ($plan['first']) {
			if ($link === null) {
				$link = new SsoLink(NULL);
				$link->set('jsl_usr_user_id', (int)$user->key);
				$link->set('jsl_home_address', $home);
			}
			$link->set('jsl_home_identifier', (string)$identity['account']);
		}

		self::refresh($user, $identity, $email, $verified && $email_follows);

		$link->set('jsl_last_arrival_time', gmdate('Y-m-d H:i:s'));
		$link->save();

		return $user;
	}

	/** Staff level or above: never signed in by another site. */
	public static function isStaff(User $user): bool {
		return Access::allows(Access::staffLevel(), (int)$user->get('usr_permission'));
	}

	/**
	 * Name and confirmed email follow the home site. An email another local
	 * account already has is left alone. A changed address is recorded as
	 * every proved change of one is (Activation::ChangeEmailUser()): saved,
	 * then marked verified, which fires account.email_verified for whatever
	 * follows an address. In the 30 days after an account was recovered through
	 * DNS its address changes nowhere (DnsRecovery::brakeMessage()), here included.
	 */
	private static function refresh(User $user, array $identity, string $email, bool $email_follows): void {
		$first = trim(strip_tags((string)($identity['first_name'] ?? '')));
		$last  = trim(strip_tags((string)($identity['last_name'] ?? '')));
		$changed = false;
		if ($first !== '' && strcasecmp($first, (string)$user->get('usr_first_name')) !== 0) {
			$user->set('usr_first_name', $first);
			$changed = true;
		}
		if ($first !== '' && strcasecmp($last, (string)$user->get('usr_last_name')) !== 0) {
			$user->set('usr_last_name', $last !== '' ? $last : null);
			$changed = true;
		}
		$moves = $email_follows && !DnsRecovery::recentlyRecovered($user) && $email !== '' && $email !== strtolower((string)$user->get('usr_email'))
			&& User::GetByEmail($email) === null;
		if ($moves) {
			$user->set('usr_email', $email);
			$changed = true;
		}
		if ($changed) {
			$user->prepare();
			$user->save();
		}
		if ($moves) {
			$user->email_verify_user(TRUE, TRUE, 'single_sign_on');
		}
	}

	/** The local account's home site address, or NULL when its home is here. */
	public static function homeOf(User $user): ?string {
		$link = (new MultiSsoLink(array('jsl_usr_user_id' => (int)$user->key)))->first();
		return $link === null ? null : (string)$link->get('jsl_home_address');
	}

	public static function hostOf(string $address): string {
		return (string)preg_replace('#^https://#', '', $address);
	}

	// ------------------------------------------------------------------
	// The home site
	// ------------------------------------------------------------------

	/**
	 * What an arriving site asked for, as the browser carried it: its own
	 * address, its ticket, and the hash of its proof.
	 *
	 * @return array ['site' => SsoSite, 'ticket' => string, 'challenge' => string]
	 * @throws JoinerySsoRefusal for a site not on the vouch list, or values of the wrong shape
	 */
	public static function readArrivalRequest(array $input): array {
		$site = self::findSite(SsoSite::ROLE_VOUCH, (string)($input['site'] ?? ''));
		if ($site === null) {
			throw new JoinerySsoRefusal('This site does not sign people in to that site.');
		}
		$ticket    = (string)($input['ticket'] ?? '');
		$challenge = (string)($input['challenge'] ?? '');
		if (!preg_match('/^[0-9a-f]{32}$/', $ticket) || !preg_match('/^[A-Za-z0-9_\-]{43}$/', $challenge)) {
			throw new JoinerySsoRefusal('That sign-in request is incomplete. Start again from the site you were signing in to.');
		}
		return array('site' => $site, 'ticket' => $ticket, 'challenge' => $challenge);
	}

	/**
	 * Why this site will not vouch for an account, or NULL when it will. A
	 * site vouches only for accounts whose home it is, and only once their
	 * email is confirmed (the arriving site would refuse it anyway). An
	 * administrator in the account through Log in as user is not that person,
	 * and the other site could not tell.
	 */
	public static function vouchRefusal(User $user): ?string {
		if (Access::person((int)$user->key) !== (int)$user->key) {
			return 'Only the person whose account this is can sign in to another site with it. You are signed in as them through Log in as user.';
		}
		$home = self::homeOf($user);
		if ($home !== null) {
			return 'Your account here signs in through ' . self::hostOf($home) . ', so that is the site to sign in from.';
		}
		if (!$user->get('usr_email') || !$user->get('usr_is_activated')) {
			return 'Confirm your email address on this site first: open the link in the email sent to you, then start again from the other site. It only takes a confirmed address.';
		}
		return null;
	}

	/**
	 * The random name this site gives one of its accounts to other sites,
	 * made the first time it is needed.
	 */
	private static function identifierFor(User $user, bool $make): ?string {
		$row = (new MultiSsoIdentity(array('jsi_usr_user_id' => (int)$user->key)))->first();
		if ($row === null && $make) {
			$row = new SsoIdentity(NULL);
			$row->set('jsi_usr_user_id', (int)$user->key);
			$row->set('jsi_identifier', bin2hex(random_bytes(16)));
			$row->save();
		}
		return $row === null ? null : (string)$row->get('jsi_identifier');
	}

	/** Whether the person has pressed Continue for this site before. */
	public static function hasApproved(User $user, SsoSite $site): bool {
		return (new MultiSsoApproval(array('jsa_usr_user_id' => (int)$user->key, 'jsa_jss_sso_site_id' => (int)$site->key)))->first() !== null;
	}

	/** Remember that the person pressed Continue for this site. Their own POST. */
	public static function recordApproval(User $user, SsoSite $site): void {
		if (self::hasApproved($user, $site)) {
			return;
		}
		$approval = new SsoApproval(NULL);
		$approval->set('jsa_usr_user_id', (int)$user->key);
		$approval->set('jsa_jss_sso_site_id', (int)$site->key);
		$approval->save();
	}

	/**
	 * Issue a one-time code for a signed-in person going to a site on the
	 * vouch list, and return the address at that site to send the browser to.
	 *
	 * Runs on the Continue button's POST the first time and on a page view
	 * after that (the approval is remembered): the code is the server's own
	 * record of a handoff the person already agreed to, so it is written
	 * either way.
	 */
	public static function issueCode(User $user, SsoSite $site, string $ticket, string $challenge): string {
		$code = bin2hex(random_bytes(32));
		SystemBase::server_initiated_write(function () use ($user, $site, $challenge, $code) {
			DbConnector::get_instance()->get_db_link()->exec(
				"DELETE FROM jsc_sso_codes WHERE jsc_expires_time < now() - interval '1 day'");
			self::identifierFor($user, true);
			// The expiry is the database's clock plus a minute, and redeem()
			// compares it with the same clock.
			$db = DbConnector::get_instance()->get_db_link();
			$db->prepare(
				"INSERT INTO jsc_sso_codes (jsc_jss_sso_site_id, jsc_usr_user_id, jsc_code_hash, jsc_challenge, jsc_expires_time)
				 VALUES (?, ?, ?, ?, now() + make_interval(secs => ?))")
				->execute(array((int)$site->key, (int)$user->key, hash('sha256', $code), $challenge, self::CODE_SECONDS));
		});
		// The callback is the listed address plus a fixed path: nothing the
		// request said decides where the code goes.
		return $site->get('jss_address') . '/joinery_sso/callback?' . http_build_query(array(
			'code'   => $code,
			'ticket' => $ticket,
		));
	}

	/**
	 * An arriving site redeems a code (the joinery_sso/redeem action). The
	 * code is claimed once, whatever happens next; the proof must hash to
	 * what was stored with it; the site must be the one it was issued for.
	 *
	 * @return array The identity: home, audience, account, email, email_verified, first_name, last_name
	 * @throws JoinerySsoRefusal with one message for every cause
	 */
	public static function redeem(string $code, string $proof, string $site_address): array {
		$refused = new JoinerySsoRefusal('That code is not good.');
		$own = self::ownAddress();
		if ($own === null || !preg_match('/^[0-9a-f]{64}$/', $code) || !preg_match('/^[0-9a-f]{64}$/', $proof)) {
			throw $refused;
		}

		// One UPDATE is what makes a code single use: two redeems of the same
		// code can never both claim it.
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE jsc_sso_codes
			    SET jsc_used_time = now()
			  WHERE jsc_code_hash = ?
			    AND jsc_used_time IS NULL
			    AND jsc_expires_time > now()
			RETURNING jsc_jss_sso_site_id, jsc_usr_user_id, jsc_challenge");
		$q->execute(array(hash('sha256', $code)));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			throw $refused;
		}
		if (!hash_equals((string)$row['jsc_challenge'], self::challengeOf($proof))) {
			throw $refused;
		}

		$site = (new MultiSsoSite(array('jss_sso_site_id' => (int)$row['jsc_jss_sso_site_id'], 'jss_role' => SsoSite::ROLE_VOUCH)))->first();
		if ($site === null || self::normalizeAddress($site_address) !== (string)$site->get('jss_address')) {
			throw $refused;
		}

		// The account as it stands now, not as it stood a minute ago.
		$user = new User((int)$row['jsc_usr_user_id'], TRUE);
		if (!$user->key || $user->get('usr_delete_time') || !$user->actions_allowed() || $user->is_machine_account()
				|| self::homeOf($user) !== null) {
			throw $refused;
		}

		$name = self::identifierFor($user, false);
		if ($name === null) {
			throw $refused;
		}
		$email = strtolower(trim((string)$user->get('usr_email')));
		return array(
			'home'           => $own,
			'audience'       => (string)$site->get('jss_address'),
			// The account's random name here, never its row number.
			'account'        => $name,
			'email'          => $email,
			'email_verified' => $email !== '' && (bool)$user->get('usr_is_activated'),
			'first_name'     => (string)$user->get('usr_first_name'),
			'last_name'      => (string)$user->get('usr_last_name'),
		);
	}
}
