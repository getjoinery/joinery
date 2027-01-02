<?php
/**
 * SecondFactorCode - checks a typed authenticator or backup code.
 *
 * Every page and call that takes such a code goes through check(), so each one
 * limits guessing alike and writes the row the limits count. It tells a
 * 6-digit authenticator code from an 8-character backup code, asks the limits,
 * tries the code (User::verify_totp(), User::verify_backup_code()) and logs
 * the attempt.
 *
 * Three counts of wrong codes, any of which refuses the next one before it is
 * tried (docs/account_security.md, Sign-in limits):
 *
 *   by network   the caller's network, each door's own number.
 *   by account   whatever networks the guesses come from.
 *   by name      the email or username as typed, whether or not an account has
 *                it, at the one door that asks no password first (reset_by_code):
 *                it refuses a stranger alike for a name that exists and one
 *                that does not.
 *
 * @version 1.2 - the door app_unlock: the code after a passphrase on /unlock_app
 * @version 1.1 - refusalWords(): every page says the same about a refused code
 * @version 1.0
 */
final class SecondFactorCode {

	/**
	 * The doors a code opens: the request-log feature its wrong codes are
	 * counted under and the action each is logged as; 'network' and 'account',
	 * how many wrong codes in how many seconds; 'named' for a door that takes a
	 * typed name in place of a password; 'backup' false where a backup code is
	 * not accepted. Doors that share a feature share its counts.
	 */
	const DOORS = array(
		// /verify-totp, and the same step of an app's sign-in (ApiAuth).
		'sign_in'          => array('feature' => 'totp', 'action' => 'totp_attempt', 'network' => array(5, 300), 'account' => self::ACCOUNT),
		// /verify-stepup.
		'stepup'           => array('feature' => 'stepup', 'action' => 'stepup_attempt', 'network' => array(5, 300), 'account' => self::ACCOUNT),
		// Turning the authenticator app off on the Security page.
		'turn_off'         => array('feature' => 'stepup', 'action' => 'totp_disable', 'network' => array(5, 300), 'account' => self::ACCOUNT),
		// /password-reset-2fa, after a passkey proved the account.
		'reset_after_passkey' => array('feature' => 'password_reset', 'action' => 'passkey_reset_2fa', 'network' => array(10, 900), 'account' => self::ACCOUNT),
		// /password-reset-totp: a name and a code, no password. The mailed
		// reset stays open to the owner whatever a stranger does here.
		'reset_by_code'    => array('feature' => 'password_reset', 'action' => 'totp_reset', 'network' => array(5, 900), 'account' => array(10, 86400), 'named' => true),
		// /unlock_app, after the passphrase: setting up a phone that opens
		// Private content. Its own feature, so a stranger's wrong codes there
		// do not use up the owner's sign-in tries.
		'app_unlock'       => array('feature' => 'app_unlock_code', 'action' => 'app_unlock_code', 'network' => array(5, 300), 'account' => self::ACCOUNT),
		// /profile/test-authenticator. Its own feature: a person trying their
		// app must not lock themselves out of signing in with it.
		'try_out'          => array('feature' => 'totp_test', 'action' => 'test_attempt', 'network' => array(10, 300), 'account' => self::ACCOUNT, 'backup' => false),
	);

	/** Ten wrong codes an account in fifteen minutes. */
	const ACCOUNT = array(10, 900);

	/** What a page says when the account's own count is full (ACCOUNT). */
	const ACCOUNT_LIMITED = 'Too many wrong codes for this account. Please wait 15 minutes and try again.';

	/** What a page says for check()'s reason. */
	public static function refusalWords(string $reason): string {
		switch ($reason) {
			case 'limited':
				return 'Too many attempts. Please wait 5 minutes and try again.';
			case 'limited_account':
				return self::ACCOUNT_LIMITED;
			case 'format':
				return 'Please enter a 6-digit code from your authenticator app, or an 8-character backup code.';
			case 'used':
				return 'That code was already used. Wait for the next code in your app and enter that one.';
			default:
				return 'That code did not match. Please try again.';
		}
	}

	/**
	 * Check $submitted, as typed, for $user at one of the DOORS.
	 *
	 * $user is null where a typed name has no account. Options:
	 *   typed      the email or username as typed ('named' doors)
	 *   note       a note for the log row
	 *   refuse_as  this account may not use this door: the code is not tried, so
	 *              no backup code is spent, and the attempt is logged as this action
	 *
	 * @return array{ok:bool, reason:?string, backup:bool} 'backup' is true when
	 *         a backup code was accepted. The reasons: 'limited' (the network's
	 *         count is full), 'limited_name', 'limited_account', 'format'
	 *         (neither kind of code), 'used' (the right code, already spent)
	 *         and 'no_match'.
	 */
	public static function check(string $door, ?User $user, $submitted, array $options = array()): array {
		$rule = self::DOORS[$door];
		$feature = $rule['feature'];
		$user = $user && $user->key ? $user : null;

		if (!RequestLogger::check_attempt_limit($feature, $rule['network'][0], $rule['network'][1], false)) {
			return self::answer('limited');
		}

		list($max, $seconds) = $rule['account'];
		$row = array();
		if (isset($options['note'])) {
			$row['note'] = $options['note'];
		}
		if (!empty($rule['named'])) {
			// The row's one key holds the typed name, so the account is counted
			// by the user on the row.
			$typed = trim((string)($options['typed'] ?? ''));
			if ($typed !== '') {
				$row['key'] = RequestLogger::username_key($typed);
				if (!RequestLogger::rate_limit_state($feature, $max, $seconds, false, null, $row['key'])['allowed']) {
					return self::answer('limited_name');
				}
			}
			if ($user && !RequestLogger::rate_limit_state($feature, $max, $seconds, false, $user->key)['allowed']) {
				// Counted for the name all the same, and not for the account: a
				// name that has an account must fill up as one that has none does.
				RequestLogger::log($feature, $rule['action'], false, $row);
				return self::answer('limited_account');
			}
		} elseif ($user) {
			// Counted by a key of its own: rows of the same feature that carry
			// the user are ones a stranger can write at a 'named' door.
			$row['key'] = 'factor:' . (int)$user->key;
			if (!RequestLogger::rate_limit_state($feature, $max, $seconds, false, null, $row['key'])['allowed']) {
				return self::answer('limited_account');
			}
		}
		if ($user) {
			$row['user_id'] = (int)$user->key;
		}

		$code = strtoupper(preg_replace('/[\s-]+/', '', is_scalar($submitted) ? (string)$submitted : ''));
		$is_totp = preg_match('/^\d{6}$/', $code) === 1;
		$is_backup = !$is_totp && ($rule['backup'] ?? true) && preg_match('/^[A-Z0-9]{8}$/', $code) === 1;
		$refused = isset($options['refuse_as']);

		$ok = false;
		if ($user && !$refused && $user->has_totp_enabled()) {
			$ok = $is_totp ? $user->verify_totp($code) : ($is_backup && $user->verify_backup_code($code));
		}
		$reason = null;
		if (!$ok) {
			if (!$is_totp && !$is_backup) {
				$reason = 'format';
				$row += array('note' => 'Invalid format');
			} else {
				$reason = $is_totp && $user && !$refused && $user->totp_code_already_used($code) ? 'used' : 'no_match';
			}
		}
		RequestLogger::log($feature, $refused ? $options['refuse_as'] : $rule['action'], $ok, $row);
		return self::answer($reason, $ok && $is_backup);
	}

	/** The one shape check() answers in: accepted when there is no reason against it. */
	private static function answer(?string $reason, bool $backup = false): array {
		return array('ok' => $reason === null, 'reason' => $reason, 'backup' => $backup);
	}
}
?>
