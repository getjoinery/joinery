<?php
/**
 * Second-factor login completion (specs/mailbox_security_levels.md § 5.4).
 *
 * The pending-login state set by login_logic (totp_pending_*) is finished by
 * whichever second factor the user proves — a TOTP/backup code (verify_totp_logic)
 * or a passkey step-up (login_2fa_passkey_verify_logic). Both paths converge here
 * so the session establishment, remember-me cookie, trusted-device cookie, and
 * pending-state teardown are defined once.
 *
 * @version 1.10 - leavePending(), pendingUser() and clearPending(): one place for a sign-in that waits on its second
 *   factor; it ends when the account's password changes or the account may no longer sign in from here, and can wait
 *   for an authenticator code alone
 * @version 1.9 - provedAtSignIn(): whether this session's sign-in answered the second factor
 * @version 1.8 - a confirmation the second factor gave at sign-in follows the session to its new id; a deleted account is not vouched for
 * @version 1.7 - with no page asked for, a member lands where RouteHelper::memberHomepage() says
 * @version 1.6 - owesFactor(): a sign-in during the days after a DNS account recovery is not asked the factor the
 *   account still holds (DnsRecovery::factorWaived()); with $always it still is
 * @version 1.5 - the session id changes through SessionGuard::rotate()
 * @version 1.4 - mayBeVouched(), owesFactor() and signInVouched(): the sign-in of a person another door proved (the emailed
 *   activation button, a home site's single sign-on), who still owes a second factor the account holds
 * @version 1.3 - the remember-me cookie it sets carries the proof that this sign-in proved the factor; a
 *   remembered browser asked for the factor gets the proof put back on its cookie; the key is minted once
 * @version 1.2 - clears totp_pending_from_cookie with the rest of the pending state
 * @version 1.1 - the stored return is used only when it is a safe local path (SessionControl::is_safe_return)
 */
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('data/logins_class.php'));

class Login2fa {

	/** In the session: whose second factor its sign-in answered, and when. */
	const PROVED_KEY = 'second_factor_sign_in';

	/**
	 * Leave a sign-in waiting on its second factor: the person passed the
	 * first (a password, a home site, a remembered browser) and /verify-totp
	 * asks for the other. The caller has changed the session's id.
	 *
	 * $options: 'return' the page to go on to; 'remember' keep the sign-in on
	 * this browser; 'from_cookie' a remembered browser is what it waits on;
	 * 'code_only' the first was a passkey, so only the authenticator app's
	 * code will do.
	 */
	public static function leavePending(User $user, array $options = array()): void {
		self::clearPending();
		$_SESSION['totp_pending_user_id']    = $user->key;
		$_SESSION['totp_pending_remember']   = !empty($options['remember']);
		$_SESSION['totp_pending_return']     = $options['return'] ?? null;
		$_SESSION['totp_pending_expires']    = time() + 600;
		// Every change that ends the account's sessions raises this (User::save()).
		$_SESSION['totp_pending_generation'] = (int)$user->get('usr_session_generation');
		if (!empty($options['from_cookie'])) {
			$_SESSION['totp_pending_from_cookie'] = true;
		}
		if (!empty($options['code_only'])) {
			$_SESSION['totp_pending_code_only'] = true;
		}
	}

	public static function clearPending(): void {
		foreach (array_keys($_SESSION ?? array()) as $name) {
			if (strpos((string)$name, 'totp_pending_') === 0) {
				unset($_SESSION[$name]);
			}
		}
	}

	/**
	 * Whose sign-in waits here, or null. One that no longer stands is cleared:
	 * it ran out, the account's sessions were ended since (its password was
	 * changed), or the account may not sign in from this address any more.
	 */
	public static function pendingUser(): ?User {
		$uid = (int)($_SESSION['totp_pending_user_id'] ?? 0);
		if ($uid <= 0) {
			return null;
		}
		$user = (int)($_SESSION['totp_pending_expires'] ?? 0) >= time() ? new User($uid, TRUE) : null;
		if (!$user || !$user->key || (int)($_SESSION['totp_pending_generation'] ?? -1) !== (int)$user->get('usr_session_generation')
				|| !self::mayBeVouched($user)) {
			self::clearPending();
			return null;
		}
		return $user;
	}

	/** Whether the waiting sign-in takes nothing but the authenticator app's code (leavePending()). */
	public static function pendingCodeOnly(): bool {
		return !empty($_SESSION['totp_pending_code_only']);
	}

	/**
	 * Complete a pending second-factor login for a verified user: establish the
	 * session, honor the remember-me choice, issue the trusted-device cookie only
	 * when the user checked "Trust this device" on the interstitial, clear the
	 * pending state, and return the post-login redirect target.
	 */
	public static function completePendingLogin(User $user, bool $trust_device = false): string {
		$session = SessionControl::get_instance();

		$remember  = !empty($_SESSION['totp_pending_remember']);
		// A remembered browser that was asked for the factor (its cookie carried
		// no proof, or one the key no longer signs): proving it puts the proof
		// back on that cookie.
		$from_cookie = !empty($_SESSION['totp_pending_from_cookie']);
		$returnurl = $_SESSION['totp_pending_return'] ?? null;
		if (!SessionControl::is_safe_return($returnurl)) {
			$returnurl = null;
		}

		self::clearPending();

		$session_was = (string)session_id();
		$session->store_session_variables($user);
		PasskeyService::carryStepUp($session_was, $user);
		$_SESSION[self::PROVED_KEY] = array('user_id' => (int)$user->key, 'time' => time());
		$session->mark_known_device($user);
		Login::record($user->key, Login::LOGIN_FORM);

		// The key both cookies below are signed with, minted once on this object
		// before either: two mints in one request would void the first's proof.
		if ($remember || $from_cookie || $trust_device) {
			$user->ensure_second_factor_hmac_key();
		}
		if ($remember) {
			// This sign-in proved the factor: the remembered one carries on from it.
			$session->save_user_to_cookie(true);
		} elseif ($from_cookie) {
			$session->prove_remember_token($user);
		}
		if ($trust_device) {
			$session->set_trusted_device_cookie($user);
		}

		return $returnurl ?: RouteHelper::memberHomepage();
	}

	/**
	 * Whether this session's sign-in answered $user_id's second factor in the
	 * last $ttl seconds. For a step that waited on that answer; it is no
	 * step-up (SessionControl::has_recent_second_factor()).
	 */
	public static function provedAtSignIn(int $user_id, int $ttl): bool {
		$proved = $_SESSION[self::PROVED_KEY] ?? null;
		return is_array($proved) && $user_id > 0 && (int)($proved['user_id'] ?? 0) === $user_id
			&& (int)($proved['time'] ?? 0) >= time() - $ttl;
	}

	/**
	 * Whether an account may be signed in on something other than its
	 * password: it is in good standing, it is a person's, and the request
	 * comes from an address the account allows.
	 */
	public static function mayBeVouched(User $user): bool {
		return $user->actions_allowed() && !$user->get('usr_delete_time') && !$user->is_machine_account()
			&& $user->is_ip_allowed((string)SessionControl::get_client_ip(true));
	}

	/**
	 * Whether a sign-in of this account stops at the factor page first: it
	 * holds a second factor on the every_login cadence and this browser is
	 * not one it trusts. With $always, any factor it holds is owed, whatever
	 * the cadence or the browser: for a caller about to do more than open a
	 * session (single sign-on linking the account to another site).
	 */
	public static function owesFactor(User $user, bool $always = false): bool {
		$session = SessionControl::get_instance();
		if (!$session->user_has_second_factor($user)) {
			return false;
		}
		if ($always) {
			return true;
		}
		return $user->two_factor_cadence() === 'every_login' && !DnsRecovery::factorWaived($user)
			&& !$session->has_valid_trusted_device_cookie($user);
	}

	/**
	 * Sign in a person something other than their password proved: the
	 * emailed activation button, or the home site of a single sign-on. The
	 * caller has asked mayBeVouched().
	 *
	 * A second factor the account owes (owesFactor()) is still asked: the
	 * sign-in is left pending, as the password form leaves it, and the answer
	 * is the factor page. Otherwise the session opens here.
	 *
	 * @param string $dest   A path on this site to land on once signed in
	 * @param string $note   What vouched, for the request log
	 * @param bool   $always Ask a factor the account holds whatever its cadence
	 * @return string The path to send the browser to: /verify-totp, or $dest
	 */
	public static function signInVouched(User $user, string $dest, string $note, bool $always = false): string {
		$session = SessionControl::get_instance();

		if (self::owesFactor($user, $always)) {
			SessionGuard::rotate();
			self::leavePending($user, array('return' => $dest));
			return '/verify-totp';
		}

		RequestLogger::log('login', 'login_attempt', true, array('user_id' => $user->key, 'note' => $note));
		$session->store_session_variables($user);
		Login::record($user->key, Login::LOGIN_FORM);
		return $dest;
	}
}
?>
