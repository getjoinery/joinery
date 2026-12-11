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
 * @version 1.3 - the remember-me cookie it sets carries the proof that this sign-in proved the factor; a
 *   remembered browser asked for the factor gets the proof put back on its cookie; the key is minted once
 * @version 1.2 - clears totp_pending_from_cookie with the rest of the pending state
 * @version 1.1 - the stored return is used only when it is a safe local path (SessionControl::is_safe_return)
 */
require_once(PathHelper::getIncludePath('includes/SessionControl.php'));
require_once(PathHelper::getIncludePath('data/logins_class.php'));

class Login2fa {

	/**
	 * Complete a pending second-factor login for a verified user: establish the
	 * session, honor the remember-me choice, issue the trusted-device cookie only
	 * when the user checked "Trust this device" on the interstitial, clear the
	 * pending state, and return the post-login redirect target.
	 */
	public static function completePendingLogin(User $user, bool $trust_device = false): string {
		$session = SessionControl::get_instance();
		$settings = Globalvars::get_instance();

		$remember  = !empty($_SESSION['totp_pending_remember']);
		// A remembered browser that was asked for the factor (its cookie carried
		// no proof, or one the key no longer signs): proving it puts the proof
		// back on that cookie.
		$from_cookie = !empty($_SESSION['totp_pending_from_cookie']);
		$returnurl = $_SESSION['totp_pending_return'] ?? null;
		if (!SessionControl::is_safe_return($returnurl)) {
			$returnurl = null;
		}

		unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_pending_remember'],
			$_SESSION['totp_pending_return'], $_SESSION['totp_pending_expires'],
			$_SESSION['totp_pending_from_cookie']);

		$session->store_session_variables($user);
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

		$alternate = $settings->get_setting('alternate_loggedin_homepage');
		return $returnurl ?: ($alternate ?: '/profile');
	}
}
?>
