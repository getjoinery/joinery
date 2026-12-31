<?php
/**
 * DnsRecovery - getting back into an account by publishing a DNS record.
 *
 * The last resort for a person who has lost their password, cannot receive
 * the reset mail, and may have lost their second factor too. If they control
 * the DNS of the domain in their account's email address, they publish one
 * TXT record at _joinery-recovery.<domain> and get back in without anyone's
 * help. docs/account_security.md, DNS account recovery, is the full account.
 *
 * The shape:
 *
 *   request()  the asking page: a secret, the record to publish. For an
 *              eligible account a one-time code row is kept (purpose
 *              Activation::DNS_RECOVERY, the code is the secret's sha256);
 *              for anything else nothing is kept and the answer looks the same.
 *   check()    the record is asked of the domain's own nameservers. Seen on
 *              every one of them, a wait begins (DnsRecoveryWait): one hour
 *              for an account with no second factor to get past, three days
 *              for one that will have its authenticator app removed.
 *   finish()   after the wait, the record is asked again and a password
 *              reset code is issued. Nothing on the account changes here.
 *   password_reset_2_logic sets the new password and, in the same save,
 *              applies what the recovery does (applyTo(), claim(), completed()).
 *
 * Two rules everything here keeps:
 *
 *   - Nothing opens a vault. No step calls an unlock, adds or removes an
 *     unlocker, or writes a passkey row. Sealed content asks for a passkey or
 *     the recovery phrase exactly as before.
 *   - No passkey is removed, changed or added. Only the authenticator app is
 *     removed, and only by the three-day wait.
 *
 * What stops a wait: cancel(), called from the sign-in doors
 * (noteAccountSignedIn(), noteSessionOpened()), from wherever the account
 * proves a factor (noteFactorProved(), notePasskeyProved()), from the Cancel
 * buttons and the mailed Cancel link, from a change of the account's address,
 * and from the hourly task that keeps asking for the record (watch()).
 *
 * Every state change writes one [DNS_RECOVERY] log line: account, domain,
 * state. Never the secret, and never the record's value.
 *
 * @version 1.7 - an address counts by how it is written, whether or not its domain still takes mail; Finish refuses a wait
 *               nobody finished in time or nobody saw the record of for a day, whatever the hourly task did; a new
 *               password stops a wait that is for a password alone; disown() shuts everyone out again after each removal, until
 *               it finds no passkey added since
 * @version 1.6 - the earlier holder's mark is kept by the session's fingerprint (PasskeyCeremony::sessionKey())
 * @version 1.5 - waiveFactor(): the server's own reset, or an administrator, may let a sign-in past a passkey that must be kept
 * @version 1.4 - its reset code names the account's address: who controls the domain's DNS controls its mail
 * @version 1.3 - its reset codes are PASSWORD_RESET codes
 * @version 1.2 - an old passkey no longer lifts the 30 days by itself: it opens the review to its session, and the
 *               holder's answer lifts them (confirmMine()) or first removes what the recovery let in (disown())
 * @version 1.1 - finding the nameservers shares the proof's time budget and its cap on hosts; the hold after a
 *               recovery says its last day (enrolMessage())
 * @version 1.0
 */
final class DnsRecovery {

	/** The label the record sits at, under the email address's domain. */
	const LABEL = '_joinery-recovery';
	/** What the record's value starts with; the secret's sha256 in hex follows. */
	const VALUE_PREFIX = 'joinery-recovery=';

	/** Hours a request waits for its record to be seen. */
	const REQUEST_HOURS = 48;
	/** The hold of an account with no second factor to get past. */
	const HOLD_SECONDS = 3600;
	/** The wait of an account whose second factor the recovery gets past. */
	const WAIT_SECONDS = 259200;
	/** Hours after a wait ends in which Finish may still be pressed. */
	const FINISH_HOURS = 48;
	/** Days after a recovery in which password sign-in does not ask the old factor. */
	const WAIVER_DAYS = 7;
	/** Days after a recovery in which the most damaging actions need a passkey from before it. */
	const BRAKE_DAYS = 30;
	/** Days an email address must have stood before a recovery gets past a factor. */
	const EMAIL_AGE_DAYS = 30;
	/** Waits one account may start in 24 hours. */
	const STARTS_PER_DAY = 2;
	/** Hours a wait may go without its record being seen. */
	const UNCONFIRMED_HOURS = 24;
	/** Times disown() removes the passkeys it finds before it calls what is left kept. */
	const DISOWN_ROUNDS = 10;

	/** Nameserver addresses asked in one check, and the seconds one check may take. */
	const MAX_ADDRESSES = 8;
	const BUDGET_SECONDS = 10;

	const REASON_ACCOUNT_SIGNED_IN = 'account_signed_in';
	const REASON_FACTOR_PROVED     = 'factor_proved';
	const REASON_SUPERADMIN        = 'superadmin_signed_in';
	const REASON_ADMIN_CANCELLED   = 'admin_cancelled';
	const REASON_ACCOUNT_CANCELLED = 'account_cancelled';
	const REASON_LINK_CANCELLED    = 'link_cancelled';
	const REASON_EMAIL_CHANGED     = 'email_changed';
	const REASON_PASSWORD_CHANGED  = 'password_changed';
	const REASON_SETTING           = 'setting_changed';
	const REASON_INELIGIBLE        = 'account_ineligible';
	const REASON_RECORD_REMOVED    = 'record_removed';
	const REASON_UNCONFIRMED       = 'record_unconfirmed';
	const REASON_EXPIRED           = 'expired';

	/** What each reason reads as, in a mail or on the page. */
	const REASON_WORDS = array(
		self::REASON_ACCOUNT_SIGNED_IN => 'the account signed in',
		self::REASON_FACTOR_PROVED     => 'the account confirmed its second factor',
		self::REASON_SUPERADMIN        => 'an administrator of the site signed in; ask them to help you back in',
		self::REASON_ADMIN_CANCELLED   => 'an administrator of the site stopped it; ask them to help you back in',
		self::REASON_ACCOUNT_CANCELLED => 'it was stopped from the account',
		self::REASON_LINK_CANCELLED    => 'it was stopped from the link in the warning email',
		self::REASON_EMAIL_CHANGED     => 'the account\'s email address changed',
		self::REASON_PASSWORD_CHANGED  => 'a new password was set on the account',
		self::REASON_SETTING           => 'the site no longer offers this recovery',
		self::REASON_INELIGIBLE        => 'the account can no longer be recovered this way',
		self::REASON_RECORD_REMOVED    => 'the DNS record was taken down or changed',
		self::REASON_UNCONFIRMED       => 'the DNS record was not seen for a day',
		self::REASON_EXPIRED           => 'it was not finished in time',
	);

	/** Said on the asking page, the wait page and in the warning mail. */
	const VAULT_SENTENCE = 'This gets you back into your account. It does not open encrypted content. '
		. 'If you have lost every passkey and your recovery phrase, that content stays locked.';

	/**
	 * A session opened on the command line is a script, not an administrator
	 * arriving: it stops no one's wait. A test sets this to count its own.
	 *
	 * @var bool
	 */
	public static $count_cli_sessions = false;

	// ==================================================================
	// The setting and who is eligible
	// ==================================================================

	/** The dns_recovery setting: off, password or password_and_factor. */
	public static function mode(): string {
		$v = strtolower(trim((string)Globalvars::get_instance()->get_setting('dns_recovery')));
		return in_array($v, array('password', 'password_and_factor'), true) ? $v : 'off';
	}

	/** Whether the feature is offered at all. */
	public static function enabled(): bool {
		return self::mode() !== 'off';
	}

	/**
	 * Whether this account may be recovered through DNS at all: a person's
	 * live account in good standing, with an email, whose recovery is not
	 * turned off.
	 */
	public static function eligible(?User $user): bool {
		if (!self::enabled() || !$user || !$user->key) {
			return false;
		}
		if ($user->get('usr_delete_time') || !$user->actions_allowed() || $user->is_machine_account()) {
			return false;
		}
		if ($user->get('usr_password_recovery_disabled')) {
			return false;
		}
		if (in_array((int)$user->key, array((int)User::USER_SYSTEM, (int)User::USER_DELETED), true)) {
			return false;
		}
		return self::domainOf((string)$user->get('usr_email')) !== '';
	}

	/**
	 * Whether a recovery of this account may get past its second factor: the
	 * setting allows it, the account holder confirmed the address, and the
	 * address has not changed in the last EMAIL_AGE_DAYS. Without the last
	 * two, someone allowed to edit an account's address could point it at a
	 * domain of their own and recover it.
	 *
	 * Never in the 30 days after a recovery that got past a factor: a second
	 * one would move the day that "a passkey from before the recovery" is
	 * measured from, and a passkey added after the first would then lift the
	 * brake. In those days a recovery resets the password after the one-hour
	 * hold and leaves every factor asked.
	 */
	public static function mayWaiveFactor(User $user): bool {
		if (self::mode() !== 'password_and_factor' || !$user->get('usr_email_is_verified')) {
			return false;
		}
		if (self::recentlyRecovered($user)) {
			return false;
		}
		$changed = $user->get('usr_email_changed_time');
		return !$changed || strtotime($changed . ' UTC') <= time() - self::EMAIL_AGE_DAYS * 86400;
	}

	/** An address as it is compared: trimmed and lowercase. */
	public static function normalizeAddress(string $email): string {
		return strtolower(trim($email));
	}

	/**
	 * The domain of an email address, lowercase, or '' when the text is not
	 * an address whose domain a record can be asked under. Whether the domain
	 * takes mail is not asked: mail that no longer arrives is why people come.
	 */
	public static function domainOf(string $email): string {
		$email = self::normalizeAddress($email);
		$at = strrpos($email, '@');
		if ($at === false || $at === 0 || !LibraryFunctions::IsEmailShaped($email)) {
			return '';
		}
		$domain = rtrim(substr($email, $at + 1), '.');
		// A name of dotted labels, never an address literal: the record is asked
		// of that name's nameservers.
		if (strlen($domain) > 253 - strlen(self::LABEL) - 1 || strpos($domain, '.') === false
				|| !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain)) {
			return '';
		}
		return $domain;
	}

	/** The name the record is published at for a domain. */
	public static function recordName(string $domain): string {
		return self::LABEL . '.' . $domain;
	}

	/**
	 * What is stored for a secret as its one-time code: a sha256 of it, in
	 * hex. Derived apart from the record's value, which the whole world can
	 * read in DNS: nothing published is ever a code this site holds.
	 */
	public static function codeFor(string $secret): string {
		return hash('sha256', 'joinery-recovery-request:' . $secret);
	}

	/** The record's value for a secret: the prefix and the secret's sha256 in hex. */
	public static function recordValue(string $secret): string {
		return self::VALUE_PREFIX . hash('sha256', $secret);
	}

	/** Whether text has the shape of a secret request() hands out. */
	public static function isSecretShaped(string $secret): bool {
		return preg_match('/^[0-9a-f]{64}$/', $secret) === 1;
	}

	// ==================================================================
	// Asking
	// ==================================================================

	/**
	 * A new request for the address typed. The answer has the same shape for
	 * every address, known or not: array(address, domain, name, value, secret),
	 * or null for text that is not an email address. For an eligible account
	 * the request is kept for REQUEST_HOURS; for anything else nothing is kept
	 * and the values open nothing. No DNS lookup and no mail happen here.
	 */
	public static function request(string $email): ?array {
		$email = self::normalizeAddress($email);
		$domain = self::domainOf($email);
		if ($domain === '') {
			return null;
		}
		$secret = bin2hex(random_bytes(32));
		$user = User::GetByEmail($email);
		if (self::eligible($user) && self::tableReady()) {
			Activation::putCode((int)$user->key, self::codeFor($secret), self::REQUEST_HOURS . ' hours',
				Activation::DNS_RECOVERY, $email);
		}
		return array(
			'address' => $email,
			'domain'  => $domain,
			'name'    => self::recordName($domain),
			'value'   => self::recordValue($secret),
			'secret'  => $secret,
		);
	}

	/**
	 * The request row a secret and address name (deleted or expired included,
	 * so a finished recovery can still say what became of it), or null.
	 */
	private static function requestRow(string $email, string $secret) {
		if (!self::isSecretShaped($secret) || !self::tableReady()) {
			return null;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT * FROM act_activation_codes WHERE act_code = ? AND act_purpose = ?');
		$q->execute(array(self::codeFor($secret), Activation::DNS_RECOVERY));
		$row = $q->fetch(PDO::FETCH_OBJ);
		if (!$row || !hash_equals(self::normalizeAddress((string)$row->act_usr_email), self::normalizeAddress($email))) {
			return null;
		}
		return $row;
	}

	/** The wait that grew from a request row, or null. */
	private static function waitOfRequest($row): ?DnsRecoveryWait {
		$waits = new MultiDnsRecoveryWait(array('activation_code_id' => (int)$row->act_activation_code_id),
			array('drw_dns_recovery_wait_id' => 'DESC'));
		return $waits->first();
	}

	/** The wait this account has running, or null. */
	public static function waitingFor(int $user_id): ?DnsRecoveryWait {
		if ($user_id <= 0 || !self::tableReady()) {
			return null;
		}
		$waits = new MultiDnsRecoveryWait(array('user_id' => $user_id, 'state' => DnsRecoveryWait::STATE_WAITING));
		return $waits->first();
	}

	// ==================================================================
	// The proof
	// ==================================================================

	/**
	 * Ask the domain's own nameservers for the record and say what was seen:
	 *
	 *   strict   every nameserver host asked gave at least one clean answer,
	 *            and every clean answer carries the value. For the first
	 *            proof and for Finish.
	 *   lenient  at least one clean answer, and every clean answer carries
	 *            the value. For the hourly watch.
	 *   missing  a clean answer came back without the value.
	 *   hosts, hosts_seen  how many nameserver hosts were asked, and how many
	 *            of them showed the record.
	 *
	 * Asked with AuthoritativeDns only, never the system resolver's cache, so
	 * a CNAME or a referral at the name is not a clean answer. At most
	 * MAX_ADDRESSES addresses are asked, each one IpAddress::isPublic(), and
	 * finding the nameservers and asking them share BUDGET_SECONDS. A zone
	 * with more hosts than that has MAX_ADDRESSES of them picked at random
	 * each time, before any of their addresses is looked up, so none can
	 * count on being skipped.
	 */
	public static function proof(string $domain, string $value): array {
		$out = array('strict' => false, 'lenient' => false, 'missing' => false, 'hosts' => 0, 'hosts_seen' => 0);
		$domain = rtrim(strtolower(trim($domain)), '.');
		if ($domain === '' || $value === '') {
			return $out;
		}
		// One deadline for finding the nameservers and for asking them: the
		// domain is whatever a stranger typed, and so are its nameservers.
		$began = hrtime(true);
		$hosts = AuthoritativeDns::nameserverHosts($domain, self::MAX_ADDRESSES, self::BUDGET_SECONDS * 1000);
		if (empty($hosts)) {
			return $out;
		}
		$left_ms = max(1, self::BUDGET_SECONDS * 1000 - (int)((hrtime(true) - $began) / 1e6));
		if (count($hosts) > self::MAX_ADDRESSES) {
			$names = array_keys($hosts);
			shuffle($names);
			$hosts = array_intersect_key($hosts, array_flip(array_slice($names, 0, self::MAX_ADDRESSES)));
		}
		// One address of each host before a second of any, up to the cap.
		$usable = array();
		foreach ($hosts as $host => $ips) {
			$usable[$host] = array_values(array_filter((array)$ips, function ($ip) {
				return IpAddress::isPublic((string)$ip);
			}));
		}
		$asked = array();
		$per_host = array_fill_keys(array_keys($usable), array());
		for ($round = 0; count($asked) < self::MAX_ADDRESSES; $round++) {
			$added = false;
			foreach ($usable as $host => $ips) {
				if (isset($ips[$round]) && count($asked) < self::MAX_ADDRESSES && !in_array($ips[$round], $asked, true)) {
					$asked[] = $ips[$round];
					$per_host[$host][] = $ips[$round];
					$added = true;
				}
			}
			if (!$added) {
				break;
			}
		}
		$answers = $asked
			? AuthoritativeDns::probeAddresses(self::recordName($domain), DNS_TXT, $asked, $left_ms)
			: array();

		$clean = 0;
		$every_host_clean = true;
		foreach ($per_host as $host => $ips) {
			$host_clean = false;
			$host_seen = false;
			// Every address the host lists counts for it, whichever host's turn
			// asked it: two hosts sharing one address are both answered by it.
			foreach ($usable[$host] as $ip) {
				$records = $answers[$ip]['records'] ?? null;
				if ($records === null) {
					continue;
				}
				$clean++;
				$host_clean = true;
				if (self::carries($records, $value)) {
					$host_seen = true;
				} else {
					$out['missing'] = true;
				}
			}
			$every_host_clean = $every_host_clean && $host_clean;
			$out['hosts_seen'] += $host_seen ? 1 : 0;
		}
		$out['hosts'] = count($per_host);
		$out['lenient'] = $clean > 0 && !$out['missing'];
		$out['strict'] = $out['lenient'] && $every_host_clean;
		return $out;
	}

	/** Whether one nameserver's TXT records include the value, whole. */
	private static function carries(array $records, string $value): bool {
		foreach ($records as $record) {
			if (hash_equals($value, trim((string)($record['txt'] ?? '')))) {
				return true;
			}
		}
		return false;
	}

	// ==================================================================
	// Checking, and starting the wait
	// ==================================================================

	/**
	 * The Check my record button. Returns array('state' => ...):
	 *
	 *   not_proved  the record is not on every nameserver yet (the answer for
	 *               every address until it is, known or not); with hosts and
	 *               hosts_seen
	 *   invalid     the record is there, and the link opens nothing: unknown,
	 *               expired, or an account that cannot be recovered this way
	 *   busy        another recovery of this account is already waiting
	 *   limit       the account has started its waits for today
	 *   waiting, ready, cancelled, completed   as statusOf() says
	 */
	public static function check(string $email, string $secret): array {
		$email = self::normalizeAddress($email);
		$domain = self::domainOf($email);
		if (!self::enabled() || $domain === '' || !self::isSecretShaped($secret)) {
			return array('state' => 'invalid');
		}
		$row = self::requestRow($email, $secret);
		$wait = $row ? self::waitOfRequest($row) : null;
		if ($wait) {
			// The record was seen once, so the holder of this link already
			// proved the domain: what became of the wait is theirs to know.
			return self::statusOf($wait);
		}

		// Asked for every address, whether or not a request stands behind it.
		$proof = self::proof($domain, self::recordValue($secret));
		if (!$proof['strict']) {
			return array('state' => 'not_proved', 'hosts' => $proof['hosts'], 'hosts_seen' => $proof['hosts_seen']);
		}
		if (!$row || $row->act_delete_time || strtotime($row->act_expires_time . ' UTC') <= time()) {
			return array('state' => 'invalid');
		}
		$user = new User((int)$row->act_usr_user_id, TRUE);
		if (!self::eligible($user) || self::normalizeAddress((string)$user->get('usr_email')) !== $email) {
			return array('state' => 'invalid');
		}
		return self::start($user, $row, self::recordValue($secret));
	}

	/** Begin the hold or the wait for a request whose record was just seen. */
	private static function start(User $user, $row, string $record_value): array {
		$waives = SessionControl::get_instance()->user_has_second_factor($user) && self::mayWaiveFactor($user);
		$until = time() + ($waives ? self::WAIT_SECONDS : self::HOLD_SECONDS);
		$uid = (int)$user->key;

		$result = DbConnector::transaction(function ($db) use ($uid, $row, $waives, $until, $record_value) {
			// One at a time per account: the two counts below are read and
			// acted on under this lock.
			$db->prepare('SELECT pg_advisory_xact_lock(hashtext(?), ?)')->execute(array('dns_recovery', $uid));
			$q = $db->prepare("SELECT COUNT(*) FROM drw_dns_recovery_waits WHERE drw_usr_user_id = ? AND drw_state = 'waiting'");
			$q->execute(array($uid));
			if ((int)$q->fetchColumn() > 0) {
				return 'busy';
			}
			$q = $db->prepare("SELECT COUNT(*) FROM drw_dns_recovery_waits WHERE drw_usr_user_id = ?
				AND drw_create_time > NOW() - INTERVAL '24 hours'");
			$q->execute(array($uid));
			if ((int)$q->fetchColumn() >= self::STARTS_PER_DAY) {
				return 'limit';
			}
			$q = $db->prepare('INSERT INTO drw_dns_recovery_waits
				(drw_usr_user_id, drw_act_activation_code_id, drw_waives_factor, drw_state, drw_wait_until, drw_record_value,
				 drw_last_confirmed_time)
				VALUES (?, ?, ?, ?, ?, ?, NOW()) RETURNING drw_dns_recovery_wait_id');
			$q->bindValue(1, $uid, PDO::PARAM_INT);
			$q->bindValue(2, (int)$row->act_activation_code_id, PDO::PARAM_INT);
			$q->bindValue(3, $waives, PDO::PARAM_BOOL);
			$q->bindValue(4, DnsRecoveryWait::STATE_WAITING, PDO::PARAM_STR);
			$q->bindValue(5, gmdate('Y-m-d H:i:s', $until), PDO::PARAM_STR);
			$q->bindValue(6, $record_value, PDO::PARAM_STR);
			$q->execute();
			$id = (int)$q->fetchColumn();
			// The request lives on to cover the wait and the time to finish it.
			$db->prepare('UPDATE act_activation_codes SET act_expires_time = ? WHERE act_activation_code_id = ?')
				->execute(array(gmdate('Y-m-d H:i:s', $until + self::FINISH_HOURS * 3600), (int)$row->act_activation_code_id));
			return $id;
		});
		if (!is_int($result)) {
			return array('state' => $result);
		}
		$wait = new DnsRecoveryWait($result, TRUE);
		self::logState($wait, $user, 'started');
		self::notify($wait, $user, 'started');
		return self::statusOf($wait);
	}

	/**
	 * What a wait is doing, for the holder of its link: state waiting (with
	 * until), ready (the wait is over: Finish), cancelled (with reason and
	 * its words) or completed; each with waives.
	 */
	public static function statusOf(DnsRecoveryWait $wait): array {
		$out = array('state' => (string)$wait->get('drw_state'), 'waives' => (bool)$wait->get('drw_waives_factor'),
			'until' => $wait->time_of('drw_wait_until'));
		if ($out['state'] === DnsRecoveryWait::STATE_WAITING && $out['until'] <= time()) {
			$out['state'] = 'ready';
		}
		if ($out['state'] === DnsRecoveryWait::STATE_CANCELLED) {
			$out['reason'] = (string)$wait->get('drw_cancel_reason');
			$out['reason_words'] = self::REASON_WORDS[$out['reason']] ?? 'it was stopped';
		}
		return $out;
	}

	// ==================================================================
	// Finishing
	// ==================================================================

	/**
	 * The Finish button. Checks everything again and hands over a reset code;
	 * it changes nothing on the account. Returns array('state' => 'reset',
	 * 'url' => the reset page) or a state as check() gives, plus:
	 *
	 *   refused  the request comes from an address the account does not allow
	 *
	 * The nameservers are asked before the wait's row is locked, never while
	 * it is: they answer at the requester's pace, and a Stop pressed meanwhile
	 * must not wait behind them. Under the lock everything is read again, so
	 * a wait stopped during the proof issues no code, and two submits at once
	 * issue one code: the second is handed the first's.
	 */
	public static function finish(string $email, string $secret): array {
		$email = self::normalizeAddress($email);
		$domain = self::domainOf($email);
		$row = ($domain !== '' && self::enabled()) ? self::requestRow($email, $secret) : null;
		$found = $row ? self::waitOfRequest($row) : null;
		if (!$found) {
			return array('state' => 'invalid');
		}
		$wait_id = (int)$found->key;
		$cancelled = null;

		// Outside the lock: is there anything to prove, and is it proved?
		$status = self::statusOf($found);
		if ($status['state'] !== 'ready') {
			return $status;
		}
		$proof = null;
		if (!Activation::codeRowLives((int)$found->get('drw_reset_code_id'), Activation::PASSWORD_RESET)) {
			$proof = self::proof($domain, self::recordValue($secret));
		}

		$out = DbConnector::transaction(function ($db) use ($wait_id, $row, $email, $domain, $secret, $proof, &$cancelled) {
			$db->prepare('SELECT 1 FROM drw_dns_recovery_waits WHERE drw_dns_recovery_wait_id = ? FOR UPDATE')
				->execute(array($wait_id));
			$wait = new DnsRecoveryWait($wait_id, TRUE);
			$status = self::statusOf($wait);
			if ($status['state'] !== 'ready') {
				return $status;
			}
			$user = new User((int)$wait->get('drw_usr_user_id'), TRUE);
			$waives = (bool)$wait->get('drw_waives_factor');
			if (self::mode() === 'off' || ($waives && self::mode() !== 'password_and_factor')) {
				$cancelled = array($wait, $user, self::REASON_SETTING);
				return null;
			}
			if (!self::eligible($user) || self::normalizeAddress((string)$user->get('usr_email')) !== $email
					|| ($waives && !self::mayWaiveFactor($user))) {
				$cancelled = array($wait, $user, self::REASON_INELIGIBLE);
				return null;
			}
			$overdue = self::overdue($wait);
			if ($overdue !== null) {
				$cancelled = array($wait, $user, $overdue);
				return null;
			}
			if (!Login2fa::mayBeVouched($user)) {
				return array('state' => 'refused');
			}
			// A code already handed out and still good: a new one in its place,
			// good for the time that one had left.
			$live = Activation::renewCode((int)$wait->get('drw_reset_code_id'), Activation::PASSWORD_RESET);
			if ($live !== null) {
				return array('state' => 'reset', 'url' => PasswordResetAuthorizers::resetUrlFor($live));
			}
			// The code this request saw has lapsed since and no proof was
			// taken: say not proved, and the next press takes one.
			if ($proof === null || !$proof['strict']) {
				$proof = $proof ?? array('hosts' => 0, 'hosts_seen' => 0);
				return array('state' => 'not_proved', 'hosts' => $proof['hosts'], 'hosts_seen' => $proof['hosts_seen'],
					'ready' => true);
			}
			// Whoever holds the domain's DNS decides where its mail goes, so
			// the record proves the address: completing the reset confirms it.
			$code = PasswordResetAuthorizers::issueResetCode($user, (string)$user->get('usr_email'));
			$db->prepare('UPDATE drw_dns_recovery_waits SET drw_reset_code_id = ?, drw_last_confirmed_time = NOW()
				WHERE drw_dns_recovery_wait_id = ?')->execute(array(Activation::codeRowId($code, Activation::PASSWORD_RESET), $wait_id));
			self::logState($wait, $user, 'reset code issued');
			return array('state' => 'reset', 'url' => PasswordResetAuthorizers::resetUrlFor($code));
		});
		if ($cancelled !== null) {
			self::cancel($cancelled[0], $cancelled[2]);
			return self::statusOf(new DnsRecoveryWait($wait_id, TRUE));
		}
		return $out;
	}

	// ==================================================================
	// Setting the password (called by password_reset_2_logic)
	// ==================================================================

	/**
	 * The wait a reset code belongs to, in whatever state, or null for any
	 * other reset code: the row whose Finish issued exactly this code. The
	 * caller sets a password with it only while the wait is waiting
	 * (mayComplete()); a code of a stopped or finished wait sets nothing.
	 */
	public static function waitForResetCode(string $act_code): ?DnsRecoveryWait {
		if ($act_code === '' || !self::tableReady()) {
			return null;
		}
		$code_id = Activation::codeRowId($act_code, Activation::PASSWORD_RESET);
		if ($code_id === null) {
			return null;
		}
		return (new MultiDnsRecoveryWait(array('reset_code_id' => $code_id)))->first();
	}

	/**
	 * Whether a wait may still complete for this account, asked as the
	 * password is about to be set. A wait that may not is cancelled here,
	 * which also ends its reset code.
	 */
	public static function mayComplete(DnsRecoveryWait $wait, User $user): bool {
		if ($wait->get('drw_state') !== DnsRecoveryWait::STATE_WAITING) {
			// Stopped or finished already: the code that outlived it ends here.
			self::endCodes(array((int)$wait->get('drw_reset_code_id')));
			return false;
		}
		$waives = (bool)$wait->get('drw_waives_factor');
		$reason = null;
		if (self::mode() === 'off' || ($waives && self::mode() !== 'password_and_factor')) {
			$reason = self::REASON_SETTING;
		} elseif ((int)$wait->get('drw_usr_user_id') !== (int)$user->key || !self::eligible($user)
				|| ($waives && !self::mayWaiveFactor($user))) {
			$reason = self::REASON_INELIGIBLE;
		}
		if ($reason !== null) {
			self::cancel($wait, $reason);
			return false;
		}
		return true;
	}

	/**
	 * What a completing recovery sets on the account, for the caller's one
	 * save with the new password. A three-day recovery removes the
	 * authenticator app (and rotates the trusted-device key), lets password
	 * sign-in past the old factor for WAIVER_DAYS, and marks the account
	 * recovered for BRAKE_DAYS. The one-hour hold sets nothing: its account
	 * had no factor to get past, or keeps the one it has. No passkey and no
	 * vault row is touched either way.
	 */
	public static function applyTo(DnsRecoveryWait $wait, User $user): void {
		if (!$wait->get('drw_waives_factor')) {
			return;
		}
		$user->clear_totp();
		self::waiveFactor($user);
		$user->set('usr_dns_recovered_until', gmdate('Y-m-d H:i:s', time() + self::BRAKE_DAYS * 86400));
	}

	/**
	 * Let password sign-in past the factors the account still holds, for
	 * WAIVER_DAYS (factorWaived()). The caller saves. Also set where a passkey
	 * is lost and encrypted content still needs it: by
	 * reset_admin_password.php --clear-second-factor, and by an administrator
	 * on the user's page.
	 */
	public static function waiveFactor(User $user): void {
		$user->set('usr_factor_recovery_until', gmdate('Y-m-d H:i:s', time() + self::WAIVER_DAYS * 86400));
	}

	/**
	 * Mark the wait completed, inside the caller's transaction with the save.
	 * False when it is no longer waiting on this reset code (cancelled, or
	 * completed by another request a moment ago): the caller sets nothing.
	 */
	public static function claim(DnsRecoveryWait $wait): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"UPDATE drw_dns_recovery_waits SET drw_state = 'completed', drw_complete_time = NOW()
			  WHERE drw_dns_recovery_wait_id = ? AND drw_state = 'waiting' AND drw_reset_code_id = ?");
		$q->execute(array((int)$wait->key, (int)$wait->get('drw_reset_code_id')));
		return $q->rowCount() === 1;
	}

	/**
	 * After the save: the request is spent, every other session, session key
	 * and remembered device of the account is ended (the password change
	 * ended them already for a browser that is not signed in; this covers
	 * one that is), and the people the warning went to hear that it completed.
	 */
	public static function completed(DnsRecoveryWait $wait, User $user): void {
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('UPDATE act_activation_codes SET act_delete_time = NOW() WHERE act_activation_code_id = ? AND act_delete_time IS NULL')
			->execute(array((int)$wait->get('drw_act_activation_code_id')));
		Activation::deleteUserCodes((int)$user->key, Activation::DNS_RECOVERY_CANCEL);
		SessionControl::get_instance()->end_other_sessions($user, false);
		$wait->load();
		self::logState($wait, $user, 'completed');
		self::notify($wait, $user, 'completed');
	}

	// ==================================================================
	// Stopping a wait
	// ==================================================================

	/**
	 * Stop a waiting row. True when this call stopped it. Its request, its
	 * Cancel link and any reset code Finish issued end with it, and the
	 * people the warning went to are told why. $by_user_id is the
	 * administrator whose arrival or button stopped it, when one did.
	 */
	public static function cancel(DnsRecoveryWait $wait, string $reason, ?int $by_user_id = null): bool {
		$db = DbConnector::get_instance()->get_db_link();
		// The codes to end are read back from the row as this statement
		// stopped it, never from $wait: the caller may have loaded that before
		// a Finish stored the reset code it issued.
		$q = $db->prepare("UPDATE drw_dns_recovery_waits SET drw_state = 'cancelled', drw_cancel_reason = ?, drw_complete_time = NOW()
			WHERE drw_dns_recovery_wait_id = ? AND drw_state = 'waiting'
			RETURNING drw_usr_user_id, drw_act_activation_code_id, drw_reset_code_id");
		$q->execute(array($reason, (int)$wait->key));
		$stopped = $q->fetch(PDO::FETCH_ASSOC);
		if (!$stopped) {
			return false;
		}
		$uid = (int)$stopped['drw_usr_user_id'];
		self::endCodes(array((int)$stopped['drw_act_activation_code_id'], (int)$stopped['drw_reset_code_id']));
		Activation::deleteUserCodes($uid, Activation::DNS_RECOVERY_CANCEL);
		$wait->load();
		try {
			$user = new User($uid, TRUE);
			self::logState($wait, $user, 'cancelled: ' . $reason . ($by_user_id ? ' by user ' . $by_user_id : ''));
			self::notify($wait, $user, 'cancelled');
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] wait ' . (int)$wait->key . ' cancelled (' . $reason . '); notice failed: ' . $e->getMessage());
		}
		return true;
	}

	/** End one-time codes by row id; an id of 0 is no code. */
	private static function endCodes(array $ids): void {
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if (!$ids) {
			return;
		}
		DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE act_activation_codes SET act_delete_time = NOW() WHERE act_delete_time IS NULL
			   AND act_activation_code_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
			->execute($ids);
	}

	/** Stop whatever wait this account has running. True when one was stopped. */
	public static function cancelFor(int $user_id, string $reason, ?int $by_user_id = null): bool {
		try {
			$wait = self::waitingFor($user_id);
			return $wait ? self::cancel($wait, $reason, $by_user_id) : false;
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] could not stop the wait of user ' . $user_id . ' (' . $reason . '): ' . $e->getMessage());
			return false;
		}
	}

	/** The account signed in by proving something (a password with its factor, a passkey, a mailed link). */
	public static function noteAccountSignedIn(int $user_id): void {
		self::cancelFor($user_id, self::REASON_ACCOUNT_SIGNED_IN);
	}

	/** The account proved a second factor or a vault secret somewhere: a step-up, a vault unlock. */
	public static function noteFactorProved(int $user_id): void {
		self::cancelFor($user_id, self::REASON_FACTOR_PROVED);
	}

	/**
	 * A new password was set on the account (User::save()). A wait that is for
	 * a password alone stops: the person has one, or is shutting somebody out.
	 * One that gets past a lost factor goes on, since a password does not.
	 */
	public static function notePasswordChanged(int $user_id): void {
		try {
			$wait = self::waitingFor($user_id);
			if ($wait && !$wait->get('drw_waives_factor')) {
				self::cancel($wait, self::REASON_PASSWORD_CHANGED);
			}
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] notePasswordChanged for user ' . $user_id . ': ' . $e->getMessage());
		}
	}

	/**
	 * The kind of the row that marks a browser session as the earlier
	 * holder's (notePasskeyProved()), in pks_passkey_ceremonies beside the
	 * step-up marker and for the same reason: a passkey answers in an API
	 * request, which cannot write the web session. Its purpose is the account.
	 */
	const HOLDER_MARK_KIND = 'dns_holder';
	const HOLDER_MARK_SECONDS = 3600;

	/** The account whose earlier holder proved a passkey in this request, for the session a sign-in is about to open. */
	private static $holder_proved = 0;

	/**
	 * A passkey just answered a challenge, by any door (PasskeyService). It
	 * stops the account's wait. A passkey older than the account's recovery
	 * is the person who held the account before: password sign-in stops
	 * getting past the factor (the waiver ends), and this browser session is
	 * marked as theirs, which is what lets it answer the recovery's review
	 * (holderPresent(), confirmMine(), disown()). The 30 days themselves do
	 * not lift here: they lift for the whole account, whoever recovered it
	 * included, so the holder is first shown what the recovery changed.
	 */
	public static function notePasskeyProved(Passkey $passkey): void {
		$uid = (int)$passkey->get('pkc_usr_user_id');
		self::cancelFor($uid, self::REASON_FACTOR_PROVED);
		try {
			$user = new User($uid, TRUE);
			if (!self::recentlyRecovered($user)) {
				// Waived with no DNS recovery (the server's reset, or an
				// administrator): the passkeys kept are the person's own, so
				// answering with one ends the waiver and the hold.
				if ($user->get('usr_factor_recovery_until')) {
					self::factorEnrolled($uid);
				}
				return;
			}
			$made = (int)strtotime((string)$passkey->get('pkc_create_time') . ' UTC');
			if ($made <= 0 || $made >= self::recoveredAt($user)) {
				return;
			}
			if ($user->get('usr_factor_recovery_until')) {
				DbConnector::get_instance()->get_db_link()->prepare(
					'UPDATE usr_users SET usr_factor_recovery_until = NULL WHERE usr_user_id = ?')->execute(array($uid));
				SessionControl::forget_user($uid);
			}
			self::$holder_proved = $uid;
			self::markHolderSession($uid);
			error_log('[DNS_RECOVERY] user ' . $uid . ' proved a passkey from before its recovery: the review is open to that session');
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] notePasskeyProved for user ' . $uid . ': ' . $e->getMessage());
		}
	}

	// ==================================================================
	// The review: the earlier holder says whose recovery it was
	// ==================================================================

	/** When the account's recovery completed (epoch seconds), 0 when it is not in its 30 days. */
	public static function recoveredAt(?User $user): int {
		return self::recentlyRecovered($user) ? self::until($user, 'usr_dns_recovered_until') - self::BRAKE_DAYS * 86400 : 0;
	}

	/**
	 * Whether this browser session belongs to the person who held $user's
	 * account before its recovery: the session's own account is in its 30
	 * days and a passkey older than the recovery answered in this session.
	 */
	public static function holderPresent(?User $user): bool {
		$sid = (string)session_id();
		if (!$user || !$user->key || $sid === '' || empty($_SESSION['loggedin'])
				|| (int)($_SESSION['usr_user_id'] ?? 0) !== (int)$user->key || !self::recentlyRecovered($user)) {
			return false;
		}
		try {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT 1 FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ? AND pks_purpose = ? AND pks_expires_time > ?');
			$q->execute(array(PasskeyCeremony::sessionKey($sid), self::HOLDER_MARK_KIND, (string)(int)$user->key, gmdate('Y-m-d H:i:s')));
			return $q->fetchColumn() !== false;
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] holderPresent for user ' . (int)$user->key . ': ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Mark the current browser session as the earlier holder's, for
	 * HOLDER_MARK_SECONDS. Called when the passkey answers, and again once a
	 * sign-in that followed in the same request has moved the session to its
	 * new id (noteSessionOpened()).
	 */
	private static function markHolderSession(int $uid): void {
		$sid = (string)session_id();
		if ($sid === '' || $uid <= 0) {
			return;
		}
		$key = PasskeyCeremony::sessionKey($sid);
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ?')->execute(array($key, self::HOLDER_MARK_KIND));
		$db->prepare('INSERT INTO pks_passkey_ceremonies (pks_session_id, pks_kind, pks_purpose, pks_expires_time) VALUES (?, ?, ?, ?)')
			->execute(array($key, self::HOLDER_MARK_KIND, (string)$uid, gmdate('Y-m-d H:i:s', time() + self::HOLDER_MARK_SECONDS)));
	}

	private static function forgetHolderSession(): void {
		self::$holder_proved = 0;
		$sid = (string)session_id();
		if ($sid === '') {
			return;
		}
		try {
			DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ?')
				->execute(array(PasskeyCeremony::sessionKey($sid), self::HOLDER_MARK_KIND));
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] forgetHolderSession: ' . $e->getMessage());
		}
	}

	/**
	 * What the recovery left on the account, for the review page: when it
	 * completed, the authenticator app enrolled since (its time, or null) and
	 * the passkeys added since (id, name, time). $at is for a caller that read
	 * the recovery's time before it began changing the account. With no
	 * recovery to measure from, nothing is from since.
	 */
	public static function reviewFacts(User $user, ?int $at = null): array {
		$at = $at ?? self::recoveredAt($user);
		$app = $user->get('usr_totp_enabled_time') ? (int)strtotime($user->get('usr_totp_enabled_time') . ' UTC') : 0;
		$passkeys = array();
		foreach (new MultiPasskey(array('user_id' => (int)$user->key, 'any_domain' => true)) as $passkey) {
			$made = (int)strtotime((string)$passkey->get('pkc_create_time') . ' UTC');
			if ($at > 0 && $made >= $at) {
				$passkeys[] = array('id' => (int)$passkey->key, 'name' => (string)$passkey->get('pkc_label'), 'time' => $made);
			}
		}
		return array('recovered_at' => $at, 'app_since' => $at > 0 && $app >= $at ? $app : null, 'passkeys_since' => $passkeys);
	}

	/** The holder says the recovery was theirs: the 30 days end. For a caller that checked holderPresent(). */
	public static function confirmMine(User $user): void {
		self::lift($user);
		error_log('[DNS_RECOVERY] user ' . (int)$user->key . ' confirmed its recovery as its own: the 30 days are lifted');
	}

	/**
	 * The holder says the recovery was not theirs. Everything it let in goes:
	 * the password it set (replaced by a random one nobody knows; the caller
	 * hands the holder a link to set their own), the authenticator app
	 * enrolled since, the passkeys added since, every session key and app
	 * password, every other browser session and every remembered device. Then
	 * the 30 days end, since the holder is here and whoever recovered the
	 * account is out, and the site's top administrators hear that someone
	 * else holds the domain's DNS. No vault can have been set up since the
	 * recovery (the setup actions ask brakeMessage()), so no passkey added
	 * since can be one a vault's floor keeps; should a removal be refused all
	 * the same, that passkey is named and the 30 days stay. For a caller
	 * that checked holderPresent().
	 *
	 * A passkey added since signs in until it is removed, so somebody holding
	 * two is back in while the first goes. Everybody is shut out again after
	 * every removal, and it is done when none is found after that.
	 *
	 * @return array names of passkeys added since that could not be removed
	 */
	public static function disown(User $user): array {
		// Read once: each save below reads the row back, and the holder's
		// answer on another device may have ended the 30 days meanwhile.
		$at = self::recoveredAt($user);
		if ($at <= 0) {
			return array();
		}
		VaultUnlock::registerRevocationHooks();
		$service = new PasskeyService();
		$refused = $facts = $left = array();
		$removed = 0;
		for ($round = 1; ; $round++) {
			self::shutOut($user);
			$facts = self::reviewFacts($user, $at);
			$left = $facts['passkeys_since'];
			$removable = array_filter($left, fn($row) => !isset($refused[$row['id']]));
			if (!$removable || $round > self::DISOWN_ROUNDS) {
				break;
			}
			foreach ($removable as $row) {
				try {
					$service->revoke($row['id'], $user);
					$removed++;
				} catch (Throwable $e) {
					$refused[$row['id']] = true;
					error_log('[DNS_RECOVERY] user ' . (int)$user->key . ' passkey ' . $row['id'] . ' not removed: ' . $e->getMessage());
				}
			}
		}
		$kept = array_map(fn($row) => $row['name'] !== '' ? $row['name'] : ('passkey ' . $row['id']), array_values($left));
		if (!$kept) {
			self::lift($user);
		}
		error_log('[DNS_RECOVERY] user ' . (int)$user->key . ' disowned its recovery: the password, the app and ' . $removed
			. ' passkey(s) added since are removed (' . count($kept) . ' kept), session keys and other sessions ended, the 30 days '
			. ($kept ? 'stay' : 'lifted'));
		self::notifyDisowned($user, $facts);
		return $kept;
	}

	/**
	 * Everything but a passkey that lets somebody into the account goes: the
	 * password (a random one nobody knows takes its place), the app (the
	 * recovery removed the one before it, so any app is from since) and with it
	 * the key every remembered device was signed with, every session key, app
	 * password and other browser session.
	 */
	private static function shutOut(User $user): void {
		$user->clear_totp();
		$user->set('usr_password', User::GeneratePassword(bin2hex(random_bytes(32))));
		$user->set('usr_factor_recovery_until', null);
		$user->save();
		// Belt to the save's braces: both are what "out" means here.
		ApiKey::RevokeSessionKeysForUser((int)$user->key);
		SessionControl::get_instance()->end_other_sessions($user, false);
	}

	private static function lift(User $user): void {
		DbConnector::get_instance()->get_db_link()->prepare(
			'UPDATE usr_users SET usr_dns_recovered_until = NULL, usr_factor_recovery_until = NULL WHERE usr_user_id = ?')
			->execute(array((int)$user->key));
		SessionControl::forget_user((int)$user->key);
		self::forgetHolderSession();
	}

	/** Tell the account, its recovery address and every top administrator that a recovery was disowned. Never fails its caller. */
	private static function notifyDisowned(User $user, array $facts): void {
		try {
			$site = trim((string)Globalvars::get_instance()->get_setting('site_name'));
			$account = (string)$user->get('usr_email');
			$to = array();
			foreach (array($account, (string)$user->recovery_email()) as $address) {
				$address = self::normalizeAddress($address);
				if ($address !== '') { $to[$address] = true; }
			}
			foreach ((array)Notify::audience_ids('superadmins') as $id) {
				if ((int)$id === (int)$user->key) { continue; }
				$address = self::normalizeAddress((string)(new User((int)$id, TRUE))->get('usr_email'));
				if ($address !== '') { $to[$address] = true; }
			}
			$subject = $site . ' security alert: an account recovery through DNS was not the account holder\'s';
			$body = "The account " . $account . " on " . $site . " was recovered through a DNS record on "
				. gmdate('j F Y', $facts['recovered_at']) . ". Its holder has now signed in with a passkey from before then and said"
				. " the recovery was not theirs.\n\nWhat the recovery let in was removed: its password, the authenticator app and any passkey"
				. " added since, and every other session and app sign-in. The holder is setting a new password.\n\n"
				. "Someone else was able to publish a DNS record on the domain of that address. Check who can change that domain's DNS.";
			foreach (array_keys($to) as $address) {
				try {
					EmailSender::quickSend($address, $subject, $body);
				} catch (Throwable $e) {
					error_log('[DNS_RECOVERY] disowned mail for user ' . (int)$user->key . ' failed: ' . $e->getMessage());
				}
			}
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] disowned notice for user ' . (int)$user->key . ' failed: ' . $e->getMessage());
		}
	}

	/**
	 * A website session or an app key was just opened for $user. When that is
	 * a top administrator (level 10, a person, in good standing), every
	 * three-day wait of another account stops: that administrator can do the
	 * rescue by hand. One-hour holds are left alone; they get past nothing an
	 * emailed reset would not. Log in as user opens the target's session from
	 * the administrator's own, which stopped the waits when it opened.
	 */
	public static function noteSessionOpened(User $user): void {
		// A passkey from before the account's recovery answered in this
		// request and the sign-in it led to has just moved the session to a
		// new id: the earlier holder's mark goes with it.
		if (self::$holder_proved > 0 && self::$holder_proved === (int)$user->key) {
			try {
				self::markHolderSession((int)$user->key);
			} catch (Throwable $e) {
				error_log('[DNS_RECOVERY] holder mark for user ' . (int)$user->key . ': ' . $e->getMessage());
			}
		}
		if (PHP_SAPI === 'cli' && !self::$count_cli_sessions) {
			return;
		}
		try {
			if (!$user->key || !Access::allows(10, (int)$user->get('usr_permission'))
					|| !$user->actions_allowed() || $user->is_machine_account() || !self::tableReady()) {
				return;
			}
			$waits = new MultiDnsRecoveryWait(array('state' => DnsRecoveryWait::STATE_WAITING, 'waives_factor' => true));
			foreach ($waits as $wait) {
				if ((int)$wait->get('drw_usr_user_id') !== (int)$user->key) {
					// A remembered browser opens its session on a page view, and
					// nobody pressed anything: the server stops the wait.
					SystemBase::server_initiated_write(function () use ($wait, $user) {
						self::cancel($wait, self::REASON_SUPERADMIN, (int)$user->key);
					});
				}
			}
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] noteSessionOpened for user ' . (int)$user->key . ': ' . $e->getMessage());
		}
	}

	/**
	 * A Cancel button pressed by a signed-in person: the account itself, or a
	 * top administrator. False when the wait is not theirs to stop or is no
	 * longer waiting.
	 */
	public static function cancelBySession(int $wait_id, SessionControl $session): bool {
		$uid = (int)$session->get_user_id();
		if ($uid <= 0 || $wait_id <= 0 || !self::tableReady()) {
			return false;
		}
		try {
			$wait = new DnsRecoveryWait($wait_id, TRUE);
		} catch (Throwable $e) {
			return false;
		}
		if (!$wait->key || !$wait->get('drw_usr_user_id')) {
			return false;
		}
		if ((int)$wait->get('drw_usr_user_id') === $uid) {
			return self::cancel($wait, self::REASON_ACCOUNT_CANCELLED);
		}
		if (Access::permits(10, $session)) {
			return self::cancel($wait, self::REASON_ADMIN_CANCELLED, $uid);
		}
		return false;
	}

	/** The Cancel link in the warning mail, pressed. False for a code that stops nothing. */
	public static function cancelByCode(string $code): bool {
		if ($code === '' || !self::tableReady()) {
			return false;
		}
		$uid = Activation::getIdFromTempCode($code, Activation::DNS_RECOVERY_CANCEL);
		return $uid ? self::cancelFor((int)$uid, self::REASON_LINK_CANCELLED) : false;
	}

	// ==================================================================
	// The hourly watch
	// ==================================================================

	/**
	 * Ask again for the record of every waiting row. A clean answer without
	 * the value stops the wait; so does a day with no check that saw it, a
	 * change of the setting, an account that is no longer eligible, and a
	 * wait nobody finished in time. The record has to stay up for the whole
	 * wait, so a brief hijack of a domain's DNS fails.
	 *
	 * @return array{checked:int, confirmed:int, cancelled:int}
	 */
	public static function watch(): array {
		$out = array('checked' => 0, 'confirmed' => 0, 'cancelled' => 0);
		if (!self::tableReady()) {
			return $out;
		}
		$db = DbConnector::get_instance()->get_db_link();
		foreach (new MultiDnsRecoveryWait(array('state' => DnsRecoveryWait::STATE_WAITING)) as $wait) {
			$out['checked']++;
			try {
				$reason = self::watchOne($wait, $db);
			} catch (Throwable $e) {
				error_log('[DNS_RECOVERY] watch of wait ' . (int)$wait->key . ': ' . $e->getMessage());
				continue;
			}
			if ($reason === null) {
				$out['confirmed']++;
			} elseif ($reason !== '' && self::cancel($wait, $reason)) {
				$out['cancelled']++;
			}
		}
		return $out;
	}

	/** Why one waiting row stops (a REASON_*), null when its record was seen, '' when nothing could be said this time. */
	private static function watchOne(DnsRecoveryWait $wait, PDO $db): ?string {
		$waives = (bool)$wait->get('drw_waives_factor');
		if (self::mode() === 'off' || ($waives && self::mode() !== 'password_and_factor')) {
			return self::REASON_SETTING;
		}
		$overdue = self::overdue($wait);
		if ($overdue !== null) {
			return $overdue;
		}
		$q = $db->prepare('SELECT act_usr_email FROM act_activation_codes WHERE act_activation_code_id = ?');
		$q->execute(array((int)$wait->get('drw_act_activation_code_id')));
		$row = $q->fetch(PDO::FETCH_OBJ);
		$user = new User((int)$wait->get('drw_usr_user_id'), TRUE);
		$email = $row ? self::normalizeAddress((string)$row->act_usr_email) : '';
		if (!$row || !self::eligible($user) || self::normalizeAddress((string)$user->get('usr_email')) !== $email
				|| ($waives && !self::mayWaiveFactor($user))) {
			return self::REASON_INELIGIBLE;
		}
		$proof = self::proof(self::domainOf($email), (string)$wait->get('drw_record_value'));
		if ($proof['missing']) {
			return self::REASON_RECORD_REMOVED;
		}
		if ($proof['lenient']) {
			$db->prepare('UPDATE drw_dns_recovery_waits SET drw_last_confirmed_time = NOW() WHERE drw_dns_recovery_wait_id = ?')
				->execute(array((int)$wait->key));
			return null;
		}
		return '';
	}

	/**
	 * Why a waiting row's time is up, or null: nobody finished it, or its
	 * record went unseen for a day, whether it could not be seen or nobody
	 * looked. Asked by the watch and by finish(), so a site whose hourly task
	 * stands still finishes nothing the task would have stopped.
	 */
	private static function overdue(DnsRecoveryWait $wait): ?string {
		if ($wait->time_of('drw_wait_until') + self::FINISH_HOURS * 3600 <= time()) {
			return self::REASON_EXPIRED;
		}
		return $wait->time_of('drw_last_confirmed_time') <= time() - self::UNCONFIRMED_HOURS * 3600
			? self::REASON_UNCONFIRMED : null;
	}

	// ==================================================================
	// After a recovery
	// ==================================================================

	/** Seconds since the epoch of one of the account's until-columns, or 0. */
	private static function until(User $user, string $column): int {
		$value = $user->get($column);
		return $value ? (int)strtotime($value . ' UTC') : 0;
	}

	/**
	 * Whether password sign-in lets this account past the second factor it
	 * still holds: a three-day recovery completed in the last WAIVER_DAYS, or
	 * waiveFactor() was used for a lost passkey that had to be kept, and
	 * no factor has been enrolled since (User::enable_totp() and a new
	 * passkey clear it) and none that was the person's own has answered
	 * (notePasskeyProved()). The person may hold none of the account's passkeys;
	 * the session this opens is held to enrolling a factor
	 * (SessionControl::must_enroll_after_recovery()).
	 */
	public static function factorWaived(?User $user): bool {
		return $user && $user->key && self::until($user, 'usr_factor_recovery_until') > time();
	}

	/**
	 * What a session held after a recovery is told (factorWaived()): what to
	 * do and by when. Past that day a sign-in asks again for a factor the
	 * account holds, which the person may have lost.
	 */
	public static function enrolMessage(?User $user): string {
		$text = 'This account was recovered - set up a new authenticator app to continue.';
		$until = $user ? self::until($user, 'usr_factor_recovery_until') : 0;
		if ($until > time()) {
			$text .= ' Do it by ' . gmdate('j F Y', $until) . ': after that, sign-in asks again for any second factor the account still holds.';
		}
		return $text;
	}

	/** A factor newer than the recovery exists: sign-in asks for a factor again. */
	public static function factorEnrolled(int $user_id): void {
		try {
			DbConnector::get_instance()->get_db_link()->prepare(
				'UPDATE usr_users SET usr_factor_recovery_until = NULL WHERE usr_user_id = ? AND usr_factor_recovery_until IS NOT NULL')
				->execute(array($user_id));
			SessionControl::forget_user($user_id);
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] factorEnrolled for user ' . $user_id . ': ' . $e->getMessage());
		}
	}

	/** Whether the account completed a three-day recovery in the last BRAKE_DAYS and no older passkey has answered since. */
	public static function recentlyRecovered(?User $user): bool {
		return $user && $user->key && self::until($user, 'usr_dns_recovered_until') > time();
	}

	/**
	 * Why a recently recovered account may not do one of its most damaging
	 * things, or null when it may. Every step-up gate accepts any factor the
	 * account holds, so whoever completed a recovery could enrol an app and
	 * then revoke the passkeys of the person who held the account before,
	 * stranding their sealed content. For BRAKE_DAYS those actions wait for
	 * the person who held the account before: a passkey older than the
	 * recovery opens the review to their session (notePasskeyProved()), and
	 * their answer there lifts this (confirmMine(), disown()).
	 */
	public static function brakeMessage(?User $user): ?string {
		if (!self::recentlyRecovered($user)) {
			return null;
		}
		$until = self::until($user, 'usr_dns_recovered_until');
		return 'This account was recovered through DNS on ' . gmdate('j F Y', $until - self::BRAKE_DAYS * 86400)
			. '. Until ' . gmdate('j F Y', $until) . ' this needs the person who held the account before then:'
			. ' open ' . DnsRecoveryNotice::REVIEW_URL . ', confirm there with a passkey from before that day, and answer.';
	}

	/**
	 * The same refusal, worded for an administrator acting on a recovered
	 * account that is not their own. '' when the account is not in its 30 days.
	 */
	public static function brakeMessageAbout(?User $user): string {
		if (!self::recentlyRecovered($user)) {
			return '';
		}
		$until = self::until($user, 'usr_dns_recovered_until');
		return 'This account was recovered through DNS on ' . gmdate('j F Y', $until - self::BRAKE_DAYS * 86400)
			. '. Until ' . gmdate('j F Y', $until) . ' its sign-in factors and email address change only after its holder'
			. ' confirms with a passkey the account held before then and answers the recovery\'s review.';
	}

	/**
	 * Why an administrator may not delete an account, or null: the acting
	 * account is in its 30 days, or the account to delete is. Deleting takes
	 * the account's passkeys and vault with it, which is exactly what the
	 * 30 days keep from whoever recovered it.
	 */
	public static function deleteRefusal(?User $acting, ?User $target): ?string {
		$brake = self::brakeMessage($acting);
		if ($brake !== null) {
			return $brake;
		}
		return self::recentlyRecovered($target) ? self::brakeMessageAbout($target) : null;
	}

	// ==================================================================
	// DNS records the platform must never write
	// ==================================================================

	/**
	 * Whether a record is one that would answer a recovery check: any record
	 * whose name has the label _joinery-recovery at any depth, and any TXT
	 * record, at any name (a wildcard answers for the recovery name too),
	 * whose value starts joinery-recovery=. Capitals do not matter.
	 * DnsReconciler::apply() refuses to publish one.
	 */
	public static function isRecoveryRecord(string $type, string $name, string $value): bool {
		$labels = explode('.', strtolower(trim($name, " \t\n\r.")));
		if (in_array(self::LABEL, $labels, true)) {
			return true;
		}
		if (strtoupper(trim($type)) !== 'TXT') {
			return false;
		}
		// A TXT value may be written as several quoted strings, which a
		// resolver joins: "joinery-" "recovery=..." is the same record. Every
		// quote and all white space go before the test.
		$value = strtolower((string)preg_replace('/["\'\s]+/', '', $value));
		return strpos($value, self::VALUE_PREFIX) === 0;
	}

	/**
	 * Refuse a record the platform must never write. Every caller that hands
	 * a record to a DNS driver's createRecord() or updateRecord() asks this
	 * first; tests/account_security/dns_recovery_test.php reads the tree for
	 * a caller that does not.
	 *
	 * @throws DnsProviderException
	 */
	public static function refuseRecord(string $type, string $name, string $value): void {
		if (self::isRecoveryRecord($type, $name, $value)) {
			require_once(PathHelper::getIncludePath('includes/dns/DnsProvider.php'));
			throw new DnsProviderException('An account recovery record is published by the person recovering the account, never by this site.');
		}
	}

	// ==================================================================
	// Telling people
	// ==================================================================

	/** Who hears about a wait: the account's address, its verified recovery address, and for a three-day wait every top administrator. */
	private static function recipients(DnsRecoveryWait $wait, User $user): array {
		$to = array();
		foreach (array((string)$user->get('usr_email'), (string)$user->recovery_email()) as $address) {
			$address = self::normalizeAddress($address);
			if ($address !== '') {
				$to[$address] = true;
			}
		}
		if ($wait->get('drw_waives_factor')) {
			foreach ((array)Notify::audience_ids('superadmins') as $id) {
				if ((int)$id === (int)$user->key) {
					continue;
				}
				$address = self::normalizeAddress((string)(new User((int)$id, TRUE))->get('usr_email'));
				if ($address !== '') {
					$to[$address] = true;
				}
			}
		}
		return array_keys($to);
	}

	/** Mail (and for a start, push) the people a wait concerns. Never fails its caller. */
	private static function notify(DnsRecoveryWait $wait, User $user, string $event): void {
		try {
			$site = trim((string)Globalvars::get_instance()->get_setting('site_name'));
			$account = (string)$user->get('usr_email');
			$waives = (bool)$wait->get('drw_waives_factor');
			$when = gmdate('j F Y H:i', $wait->time_of('drw_wait_until')) . ' UTC';
			if ($event === 'started') {
				$code = Activation::getTempCode((int)$user->key,
					(int)ceil((($waives ? self::WAIT_SECONDS : self::HOLD_SECONDS) / 3600) + self::FINISH_HOURS) . ' hours',
					Activation::DNS_RECOVERY_CANCEL, NULL, $account);
				$link = LibraryFunctions::get_absolute_url('/password-reset-dns-cancel?c=' . rawurlencode($code));
				$subject = $site . ' security alert: an account recovery through DNS has started';
				$body = "Someone published a DNS record on the domain of " . $account . " to get back into that account on " . $site . ".\n\n"
					. ($waives
						? "The account holds a second factor. After " . $when . " whoever controls that domain's DNS can set a new password, "
							. "and the account's authenticator app is removed. Its passkeys stay.\n\n"
						: "After " . $when . " whoever controls that domain's DNS can set a new password for the account.\n\n")
					. "If this was you, there is nothing to do but wait. Signing in to the account stops it.\n\n"
					. "If this was NOT you, stop it now:\n" . $link . "\n\n"
					. self::VAULT_SENTENCE;
			} elseif ($event === 'cancelled') {
				$reason = (string)$wait->get('drw_cancel_reason');
				$subject = $site . ': the account recovery through DNS was stopped';
				$body = "The recovery of " . $account . " through DNS was stopped: "
					. (self::REASON_WORDS[$reason] ?? 'it was stopped') . ".\n\nThe recovery changed nothing on the account.";
			} else {
				$subject = $site . ' security alert: an account was recovered through DNS';
				$body = "The account " . $account . " on " . $site . " was recovered through a DNS record, and a new password was set."
					. ($waives ? " Its authenticator app was removed. Its passkeys were not changed." : '')
					. "\n\nIf this was NOT you, contact an administrator of the site immediately.\n\n" . self::VAULT_SENTENCE;
			}
			foreach (self::recipients($wait, $user) as $address) {
				try {
					EmailSender::quickSend($address, $subject, $body);
				} catch (Throwable $e) {
					error_log('[DNS_RECOVERY] mail to a recipient of wait ' . (int)$wait->key . ' failed: ' . $e->getMessage());
				}
			}
			if ($event === 'started') {
				PushSender::queue((int)$user->key, array(
					'title' => 'Account recovery started',
					'body'  => 'A recovery of your account through DNS has started. Open the site to stop it if this was not you.',
					'link'  => '/profile/security',
					'tag'   => 'dns-recovery',
				));
			}
		} catch (Throwable $e) {
			error_log('[DNS_RECOVERY] notice (' . $event . ') for wait ' . (int)$wait->key . ' failed: ' . $e->getMessage());
		}
	}

	/** One log line per state change: account, domain, state. */
	private static function logState(DnsRecoveryWait $wait, User $user, string $state): void {
		error_log('[DNS_RECOVERY] user ' . (int)$user->key . ' domain ' . self::domainOf((string)$user->get('usr_email'))
			. ' wait ' . (int)$wait->key . ($wait->get('drw_waives_factor') ? ' (three-day)' : ' (one-hour)') . ': ' . $state);
	}

	// ==================================================================

	/** @var bool|null whether the waits table exists (cached for the request) */
	private static $table_ready = null;

	/**
	 * Whether the waits table exists. The hooks here sit on every sign-in,
	 * some inside a caller's transaction; a site whose code is newer than its
	 * database for a moment during an upgrade must not fail a sign-in on a
	 * missing table, so nothing is asked of it until it is there.
	 */
	private static function tableReady(): bool {
		if (self::$table_ready === null || self::$table_ready === false) {
			try {
				$q = DbConnector::get_instance()->get_db_link()->query("SELECT to_regclass('drw_dns_recovery_waits') IS NOT NULL");
				self::$table_ready = (bool)$q->fetchColumn();
			} catch (Throwable $e) {
				self::$table_ready = false;
			}
		}
		return self::$table_ready;
	}
}
