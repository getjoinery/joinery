<?php
/**
 * What a signed-in person owes before anything else, and the API's refusal
 * while they owe it.
 *
 * Two debts hold a person outright: a password that must be changed (set by an
 * administrator or the installer, or one that crossed plain http), and terms
 * not yet accepted. On the website SessionControl::navigation_gate_target()
 * keeps them on the page that settles it. Here the same two are read for the
 * API, so the hold is not something a caller steps around by asking /api/v1
 * instead of a page: a person's own credential (their browser session, a
 * session key of an app or linked device) is refused with 403 AccountHold,
 * naming the debt and the page that settles it, until it is settled.
 *
 * Still answered while held: /api/v1/auth/* (who am I, sign out, and the
 * web-session bridge an app opens the settling page with) and the actions
 * that settle a debt (SETTLING_ACTIONS). A machine key and an app credential
 * are not a person at a screen and are not held.
 *
 * A third debt is a second factor: an administrator with none where
 * administrators must have one, a vault holder with none, and an account whose
 * only passkey was made for an address the site has left. The website keeps
 * such a person on /profile/security (or the setup wizard's sign-in step),
 * and those pages enroll through /api/v1, so what they call is still answered
 * (ENROLLING_ACTIONS, ENROLLING_READS) and everything else is refused. The
 * setup wizard itself is an introduction a person may dismiss, not a debt,
 * and holds nothing here.
 *
 * @version 1.3 - the security page's touch for setting up an authenticator app is answered too
 * @version 1.2 - an account in the days after a DNS account recovery owes a new second factor
 * @version 1.1 - a second factor owed holds the API too, less what the security page calls
 * @version 1.0
 */
final class AccountHold {

	/** Actions that settle a debt, answered while it is owed. */
	const SETTLING_ACTIONS = array('change_password_required', 'password_edit', 'password_set', 'terms_accept');

	/**
	 * What /profile/security and the wizard's sign-in step call, answered
	 * while a second factor is owed: the page a held person is kept on has to
	 * work. Left out on purpose: changing a vault's key and moving rows
	 * between custodies (vault_rotate_*, vault_client_rotate_*, the reseal
	 * and custody actions). Those run each vault consumer's own actions too
	 * (Drive, mail, a plugin's), which are not on this list, so they are
	 * refused at their first step and never part way through. Also left out:
	 * what has nothing to do with adding a factor (the site's backup recovery
	 * key, the Private content choice); those cards answer the hold's message
	 * until the factor is added.
	 * tests/functional/api/account_hold_test.php reads the pages' scripts and
	 * fails on an action that is neither here nor refused there by name.
	 */
	const ENROLLING_ACTIONS = array(
		'passkey_register_options', 'passkey_register_verify', 'passkey_rename', 'passkey_revoke',
		'passkey_stepup_options', 'passkey_stepup_verify', 'passkey_client_report',
		'totp_setup_passkey_options', 'totp_setup_passkey_verify',
		'vault_status', 'vault_lock', 'vault_heartbeat', 'vault_deferred_work', 'vault_key_file',
		'vault_setup_options', 'vault_setup_verify', 'vault_setup_passphrase',
		'vault_add_passkey_options', 'vault_add_passkey_verify', 'vault_passkey_deactivate',
		'vault_passphrase_enroll', 'vault_passphrase_remove', 'vault_regenerate_codes',
		'vault_proof_challenge',
		'vault_unlock_options', 'vault_unlock_passkey', 'vault_unlock_passphrase', 'vault_unlock_recovery',
		'vault_client_status', 'vault_client_setup', 'vault_client_prf_options', 'vault_client_add_wrapping',
		'vault_client_consume_recovery', 'vault_client_resume',
	);

	/** Collections the same pages read (GET only): the person's own passkeys. */
	const ENROLLING_READS = array('passkeys');

	/**
	 * The first debt $user owes, or null:
	 * array('owed' => 'password_change'|'terms'|'second_factor', 'message' => words, 'settle' => path).
	 * The same order as the website's gates. $permission is the level the
	 * request acts at (the person's own when not given).
	 */
	public static function owed(User $user, ?int $permission = null): ?array {
		if (PageProbe::active()) {
			return null;
		}
		if ($user->get('usr_force_password_change')
				|| (LibraryFunctions::isSecure() && $user->get('usr_password_exposed_time') !== NULL)) {
			return array(
				'owed'    => 'password_change',
				'message' => 'This account must change its password before it can do anything else.',
				'settle'  => '/change-password-required',
			);
		}
		if (TermsOwed::owed($user) !== null) {
			return array(
				'owed'    => 'terms',
				'message' => 'This account must accept the terms before it can do anything else.',
				'settle'  => '/terms-accept',
			);
		}
		$why = self::secondFactorOwed($user, $permission ?? (int)$user->get('usr_permission'));
		if ($why !== null) {
			return array('owed' => 'second_factor', 'message' => $why, 'settle' => '/profile/security');
		}
		return null;
	}

	/**
	 * Why $user must add a second factor before anything else, or null. The
	 * three website gates, read for a person in place of a browser session:
	 * SessionControl::must_enable_totp_for_admin(), must_enroll_2fa_for_vault()
	 * and must_reenroll_after_domain_move().
	 */
	private static function secondFactorOwed(User $user, int $permission): ?string {
		// Signed in on the password alone after a DNS account recovery, past
		// a factor the account still holds (SessionControl::must_enroll_after_recovery()).
		if (DnsRecovery::factorWaived($user)) {
			return DnsRecovery::enrolMessage($user);
		}
		if (SessionControl::get_instance()->user_has_second_factor($user)) {
			return null;
		}
		$settings = Globalvars::get_instance();
		if (Access::allows(Access::staffLevel(), $permission) && $settings->get_setting('totp_require_admins')) {
			return 'Your administrator account requires a second factor: an authenticator app or a passkey.';
		}
		try {
			$holds_vault = count(new MultiUserEncryptionVault(array('user_id' => (int)$user->key))) > 0;
		} catch (\Throwable $e) {
			$holds_vault = false;
		}
		if ($holds_vault) {
			return 'Your account holds an encrypted vault, so it needs a second way to sign in - add a passkey or an authenticator app to continue.';
		}
		if ($settings->get_setting('passkeys_enabled') && Passkey::current_rp_id() !== '') {
			foreach (new MultiPasskey(array('user_id' => (int)$user->key, 'any_domain' => 1)) as $passkey) {
				if (!$passkey->works_here()) {
					return 'This site moved to a new address, so the passkey you used no longer works here - add a new passkey or an authenticator app to continue.';
				}
			}
		}
		return null;
	}

	/**
	 * Whether a request is one a person owing $owed may still make: the auth
	 * family, and for a password change or terms an action that settles it,
	 * for a second factor what the security page calls. $url_segments is the
	 * request path split on '/' (api, v1, family, name, ...).
	 */
	public static function admits(array $url_segments, string $owed = '', string $method = 'GET'): bool {
		$family = strtolower((string)($url_segments[2] ?? ''));
		if ($family === 'auth') {
			return true;
		}
		$action = $family === 'action' ? strtolower((string)($url_segments[3] ?? '')) : null;
		if ($owed === 'second_factor') {
			if ($action !== null) {
				return !isset($url_segments[4]) && in_array($action, self::ENROLLING_ACTIONS, true);
			}
			return strtoupper($method) === 'GET' && in_array($family, self::ENROLLING_READS, true);
		}
		return $action !== null && in_array($action, self::SETTLING_ACTIONS, true);
	}
}
