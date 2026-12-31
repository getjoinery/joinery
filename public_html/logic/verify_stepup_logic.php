<?php
/**
 * Second-factor step-up ceremony (specs/mailbox_security_levels.md § 5.5).
 *
 * A sensitive administration action redirects here when the session has no
 * recent second-factor confirmation. The user re-confirms with a passkey (the
 * built passkey_stepup ceremony, which stamps the shared marker itself), a
 * TOTP/backup code (verified here, then stamped via
 * SessionControl::stamp_second_factor()) or a vault recovery code
 * (stepup_recovery_code_logic(), which takes it from the page's script), and
 * returns to the origin action.
 *
 * An account whose keys can only be touched (SessionControl::only_touch_factors())
 * cannot confirm here: the page says so and leads it to an authenticator app, or
 * to the site's administrator where the app could not be set up or would not do.
 * The passkey stays on offer, for a key that has been given a PIN since.
 *
 * @version 1.6 - the review of a DNS account recovery offers no code form, which could not answer it; a refused code says why
 * @version 1.5 - a vault recovery code confirms too, for someone whose passkey is lost or elsewhere
 * @version 1.4 - names the passkeys that can answer, and says what to do when they are lost
 * @version 1.3 - an account whose keys can only be touched is told what to do instead
 * @version 1.2 - wrong codes are limited for the account too, whatever networks they come from (SecondFactorCode)
 * @version 1.1 - the review of a DNS account recovery is not skipped on a recent confirmation by another factor
 * @version 1.0
 */
function verify_stepup_logic(array $input): LogicResult {
	require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
	require_once(PathHelper::getIncludePath('data/users_class.php'));

	$session = SessionControl::get_instance();
	if (!$session->get_user_id()) {
		return LogicResult::redirect('/login');
	}
	$settings = Globalvars::get_instance();
	$user = new User($session->get_user_id(), TRUE);

	// Same-site relative return only (never an open redirect).
	$return = SessionControl::same_site_return(isset($input['return']) ? (string)$input['return'] : '/profile');

	// The review of a DNS account recovery wants a passkey from before the
	// recovery, whatever was confirmed a moment ago with another factor.
	$for_review = $return === DnsRecoveryNotice::REVIEW_URL
		&& DnsRecovery::recentlyRecovered($user) && !DnsRecovery::holderPresent($user);

	// Nothing to confirm — no factor enrolled, or already confirmed recently.
	if (!$session->user_has_second_factor($user) || ($session->has_recent_second_factor() && !$for_review)) {
		return LogicResult::redirect($return);
	}

	// No code answers the review: the app may be the recovering person's own.
	$has_totp = $user->has_totp_enabled() && !$for_review;
	require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
	$passkeys = new MultiPasskey(array('user_id' => (int)$user->key));
	$passkeys->load();
	$has_passkey = (count($passkeys) > 0) && (bool)$settings->get_setting('passkeys_enabled');
	// Which passkeys can answer, by name: someone adding a new one may offer
	// the new one here. Not a key that can only be touched, and for the review
	// of a recovery only those from before it (DnsRecovery::notePasskeyProved()).
	// With no app, also what to do when they are all lost.
	$passkey_names = $has_passkey
		? Passkey::names_that_confirm($user, $for_review ? DnsRecovery::recoveredAt($user) : 0) : array();
	// Unused vault recovery codes, any of which but the last confirms too. Not for the review
	// of a recovery, and not in a session held to adding a new factor
	// (AccountHold), which the call would refuse.
	$codes_left = ($settings->get_setting('passkeys_enabled') && !$for_review && !$session->must_enroll_after_recovery())
		? VaultCeremonies::codesLeft($user) : 0;
	$recovery_codes = $codes_left > 1 ? $codes_left : 0;
	$last_code_words = $codes_left === 1 ? VaultCeremonies::LAST_CODE_WORDS : '';
	$lost_passkey = ($has_passkey && !$has_totp && !$recovery_codes) ? Passkey::lost_words($user) : '';

	// Keys that can only be touched: an app is the way on. Setting one up takes
	// the password, and the review of a recovery takes no app.
	$touch_only = $session->only_touch_factors($user);
	$touch_only_app = $touch_only && !$for_review && (string)$user->get('usr_password') !== '';

	// TOTP step-up submission.
	if (!empty($_POST) && $has_totp) {
		$checked = SecondFactorCode::check('stepup', $user, $input['totp_code'] ?? '');
		if (!$checked['ok']) {
			return LogicResult::render(array(
				'session' => $session, 'settings' => $settings,
				'return' => $return, 'has_totp' => $has_totp, 'has_passkey' => $has_passkey,
				'for_review' => $for_review, 'touch_only' => $touch_only, 'touch_only_app' => $touch_only_app,
				'passkey_names' => $passkey_names, 'lost_passkey' => $lost_passkey, 'recovery_codes' => $recovery_codes, 'last_code_words' => $last_code_words,
				'error' => SecondFactorCode::refusalWords($checked['reason']),
			));
		}
		$session->stamp_second_factor();
		return LogicResult::redirect($return);
	}

	return LogicResult::render(array(
		'session' => $session, 'settings' => $settings,
		'return' => $return, 'has_totp' => $has_totp, 'has_passkey' => $has_passkey,
		'for_review' => $for_review, 'touch_only' => $touch_only, 'touch_only_app' => $touch_only_app,
		'passkey_names' => $passkey_names, 'lost_passkey' => $lost_passkey, 'recovery_codes' => $recovery_codes, 'last_code_words' => $last_code_words,
		'error' => null,
	));
}
?>
