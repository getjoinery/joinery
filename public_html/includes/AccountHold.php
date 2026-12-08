<?php
/**
 * What a signed-in person owes before anything else, and the API's refusal
 * while they owe it.
 *
 * Two debts hold a person: a password that must be changed (set by an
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
 * The holds that send a person to add a second factor (an administrator with
 * none, a vault holder with none, a passkey left behind by a domain move) and
 * the setup wizard are page holds only: their pages enroll through /api/v1.
 *
 * @version 1.0
 */
final class AccountHold {

	/** Actions that settle a debt, answered while it is owed. */
	const SETTLING_ACTIONS = array('change_password_required', 'password_edit', 'password_set', 'terms_accept');

	/**
	 * The first debt $user owes, or null:
	 * array('owed' => 'password_change'|'terms', 'message' => words, 'settle' => path).
	 * The same order as the website's gates.
	 */
	public static function owed(User $user): ?array {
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
		return null;
	}

	/**
	 * Whether a request is one a held person may still make: the auth family,
	 * or an action that settles a debt. $url_segments is the request path
	 * split on '/' (api, v1, family, name, ...).
	 */
	public static function admits(array $url_segments): bool {
		$family = strtolower((string)($url_segments[2] ?? ''));
		if ($family === 'auth') {
			return true;
		}
		return $family === 'action' && in_array(strtolower((string)($url_segments[3] ?? '')), self::SETTLING_ACTIONS, true);
	}
}
