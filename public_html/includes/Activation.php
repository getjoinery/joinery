<?php

require_once(__DIR__ . '/PathHelper.php');

// Nothing else is loaded here: every class resolves by name when it is used. A
// changed password ends the account's links (User::save()), so this file loads
// while a site is being installed, before its Composer packages are there, and
// the mail classes need those.

class ActivationError extends SystemBaseException {}

class Activation {

	const NONE = 0;
	const PIC_UPLOAD = 1;
	const EMAIL_VERIFY = 2;
	const PHONE_VERIFY = 3;
	const EMAIL_CHANGE = 4;
	const RECOVERY_VERIFY = 5;
	/** A DNS account recovery asked for: act_code is the sha256 of its secret (DnsRecovery). */
	const DNS_RECOVERY = 6;
	/** The Cancel link in a DNS account recovery's warning mail. */
	const DNS_RECOVERY_CANCEL = 7;
	/** A password reset: only /password-reset-2 takes it. It confirms the account's address only when that is the address it carries. */
	const PASSWORD_RESET = 8;
	/** A site being connected to this account collects its key with it (server_manager's ServicesConnect). */
	const SITE_CONNECT = 9;

	/** Minutes after an activation link is mailed during which pressing its button also signs the person in. */
	const SIGN_IN_MINUTES = 60;

	/**
	 * What act_code holds for a mailed code: its sha256. The code itself is only
	 * in the mail, so a read of the table, or of a backup of it, opens no
	 * account. Letters count the same in either case. (A DNS recovery's code is a
	 * digest already: putCode().) A caller of putCode() whose code is looked up
	 * here gives this.
	 */
	static function stored($act_code): string {
		return hash('sha256', strtolower((string)$act_code));
	}

	/** @var callable[] Where a member belongs once their address is proved, named in code (registerLanding). */
	private static $landings = array();

	/**
	 * A plugin names where a member it knows belongs once their address is
	 * proved: fn(User): string, a local path, or '' when the member is not
	 * its own. Declared in the plugin's plugin.json, naming a public static
	 * method:
	 *
	 *   "contracts": { "activation_landing": [ { "class": "SmHosting", "method": "landingFor" } ] }
	 *
	 * registerLanding() names one in code (a test's stand-in, asked first).
	 */
	static function registerLanding(callable $fn): void {
		self::$landings[] = $fn;
	}

	/** The first landing that claims this member: a safe local path, or '' when none does. */
	static function landingFor(User $user): string {
		$landings = self::$landings;
		try {
			foreach (PluginContracts::entries('activation_landing') as $entry) {
				$fn = PluginContracts::callableOf($entry);
				if ($fn !== null) {
					$landings[] = $fn;
				}
			}
		} catch (Throwable $e) {
			error_log('Activation::landingFor: declared landings could not be read: ' . $e->getMessage());
		}
		foreach ($landings as $fn) {
			try {
				$path = (string)$fn($user);
			} catch (Throwable $e) {
				error_log('Activation::landingFor: ' . $e->getMessage());
				continue;
			}
			if (SessionControl::is_safe_return($path)) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Whether a live EMAIL_VERIFY code is young enough to sign its account in
	 * (SIGN_IN_MINUTES since it was mailed). An older code still verifies.
	 */
	static function codeSignsIn($act_code): bool {
		$statement = DbConnector::GetPreparedStatement(
			"SELECT 1 FROM act_activation_codes WHERE act_delete_time IS NULL AND act_code = :code
			 AND act_expires_time > NOW() AND act_purpose = :purpose
			 AND act_create_time > NOW() - (:minutes * INTERVAL '1 minute')");
		$statement->bindValue(':code', self::stored($act_code), PDO::PARAM_STR);
		$statement->bindValue(':purpose', self::EMAIL_VERIFY, PDO::PARAM_INT);
		$statement->bindValue(':minutes', self::SIGN_IN_MINUTES, PDO::PARAM_INT);
		$statement->execute();
		return $statement->fetch() !== FALSE;
	}

	/**
	 * The account a mailed code opens, with its address verified (the code is not spent here).
	 * A password reset code verifies the address only when it carries that very
	 * address: one that went to the recovery inbox, or was handed out for a
	 * passkey or an authenticator, resets the password and proves no inbox.
	 * $method is how the person proved it (activation: the Verify button;
	 * password_reset; admin), carried on account.email_verified. Every caller
	 * is a POST: opening the mailed link only shows the button (verify_email_logic).
	 */
	static function ActivateUser($act_code, $user_id_confirm=NULL, $method='activation', $source_user_id=NULL) {
		// A reset takes only a reset code, and the Verify button only a
		// signup code: a 30-day signup link never sets a password.
		$purpose = $method === 'password_reset' ? Activation::PASSWORD_RESET : Activation::EMAIL_VERIFY;
		$code = self::getTempCodeInfo($act_code, $purpose);
		if ($code) {
			$user = new User($code->act_usr_user_id, TRUE);
		} else {
			return FALSE;
		}

		if ($user_id_confirm !== NULL && $user->key !== $user_id_confirm) {
			// If we have passed in a user id to confirm before doing the activation
			// then if it doesn't match return FALSE
			return FALSE;
		}

		$address = strtolower(trim((string)$user->get('usr_email')));
		if ($method === 'password_reset'
				&& ($address === '' || strtolower(trim((string)$code->act_usr_email)) !== $address)) {
			return $user;
		}

		// The mailed code authorizes this, not the session cookie, and nobody
		// need be signed in, so it is written past the model's write check.
		// The page-view guard stays armed: every caller is a POST, and a GET
		// that reached here would be refused, not verify silently.
		// An account proved long ago but not activated is activated by it too:
		// left as it was, sign-in would mail it another link for ever.
		if (!$user->get('usr_email_is_verified') || !$user->get('usr_is_activated')) {
			SystemBase::rule_checked_write(function () use ($user, $method, $source_user_id) {
				$user->email_verify_user(TRUE, TRUE, $method, $source_user_id);
			});
		}

		return $user;
	}

	/**
	 * The email-change link's code, spent: the account's sign-in address becomes
	 * the one the code was mailed to (possession of the code proves that inbox).
	 * FALSE for a code that is unknown, used, expired or for a deleted account.
	 * Throws DisplayableUserException when another account has taken the address
	 * since the change was asked for; the code is spent either way.
	 */
	static function ChangeEmailUser($act_code) {
		$act_record = self::getTempCodeInfo($act_code, Activation::EMAIL_CHANGE);

		if (!$act_record) {
			return FALSE;
		}

		$new_email = strtolower(trim((string)$act_record->act_usr_email));
		$user = new User($act_record->act_usr_user_id, TRUE);
		if (!$user->key || $user->get('usr_delete_time') || $new_email === '') {
			self::deleteTempCode($act_code);
			return FALSE;
		}

		$holder = User::GetByEmail($new_email);
		if ($holder && (int)$holder->key !== (int)$user->key) {
			self::deleteTempCode($act_code);
			throw new DisplayableUserException('The address ' . $new_email
				. ' now belongs to another account, so your email was not changed.');
		}

		$user->set('usr_email', $new_email);
		$user->prepare();
		$user->save();

		// The code proved the new inbox: verified, and account.email_verified
		// fires even for an account verified before, since the address changed.
		$user->email_verify_user(TRUE, TRUE, 'email_change');

		// This code and every other: the save ends them for a changed address,
		// and here they end when the address was already the account's.
		self::endAccountLinks($user->key);
		return $user;
	}

	/** Whether this account was ever given a code for $purpose, used, ended or still good. */
	static function hasHadCode(int $user_id, int $purpose): bool {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT 1 FROM act_activation_codes WHERE act_usr_user_id = ? AND act_purpose = ? LIMIT 1');
		$q->execute(array($user_id, $purpose));
		return $q->fetchColumn() !== false;
	}

	static function CheckForActiveCode($user_id, $purpose, $email=NULL) {
		$dbhelper = DbConnector::get_instance();
		$dblink = $dbhelper->get_db_link();

		$sql = 'SELECT * FROM act_activation_codes
			WHERE act_delete_time IS NULL AND act_usr_user_id = :user_id AND
			act_purpose = :act_purpose AND
			act_expires_time > NOW() ' .
			(($email) ? 'AND act_usr_email = :usr_email' : ''). ' ORDER BY act_expires_time DESC LIMIT 1';

		try{
			$q = $dblink->prepare($sql);
			$q->bindValue(':user_id', $user_id);
			$q->bindValue(':act_purpose', $purpose);
			if ($email) {
				$q->bindValue(':usr_email', $email);
			}
			$q->execute();
			$q->setFetchMode(PDO::FETCH_OBJ);
		} catch(PDOException $e) {
			$dbhelper->handle_query_error($e);
		}

		$result = $q->fetch();
		return $result;
	}

	/**
	 * Make a code for this account and purpose and return it, for the mail or
	 * the address it goes into: this is the one time it can be read (stored()).
	 * $time_interval is how long it lives, in words ('24 hours').
	 */
	static function getTempCode($usr_user_id, $time_interval='30 days', $purpose=Activation::NONE, $phn_phone_number_id=NULL, $email=NULL){
		$expires_time = new DateTime();
		$expires_time->add(DateInterval::createFromDateString($time_interval));

		$act_code = self::newCode();
		$expires_time_formatted = $expires_time->format(DATE_ATOM);
		$statement = DbConnector::GetPreparedStatement(
			'INSERT INTO act_activation_codes (act_usr_email, act_usr_user_id,act_code,act_expires_time, act_purpose, act_phn_phone_number_id)
			VALUES (:act_usr_email, :usr_user_id,:act_code,:act_expires_time, :act_purpose, :act_phn_phone_number_id)');
		$statement->bindParam(':act_usr_email', $email, PDO::PARAM_STR);
		$statement->bindParam(':usr_user_id', $usr_user_id, PDO::PARAM_INT);
		$statement->bindValue(':act_code', self::stored($act_code), PDO::PARAM_STR);
		$statement->bindParam(':act_expires_time', $expires_time_formatted, PDO::PARAM_STR);
		$statement->bindParam(':act_purpose', $purpose, PDO::PARAM_INT);
		$statement->bindParam(':act_phn_phone_number_id', $phn_phone_number_id, PDO::PARAM_INT);
		$statement->execute();

		return $act_code;
	}

	/** 128 bits, so its digest cannot be worked back to it. */
	private static function newCode(): string {
		return LibraryFunctions::str_rand(32);
	}

	/** The row of a code that is still good, by the code, or null. */
	static function codeRowId($act_code, $purpose): ?int {
		$row = self::getTempCodeInfo($act_code, $purpose);
		return $row === FALSE ? null : (int)$row->act_activation_code_id;
	}

	/** Whether the code in this row is still good. */
	static function codeRowLives(int $row_id, $purpose): bool {
		$statement = DbConnector::GetPreparedStatement(
			'SELECT 1 FROM act_activation_codes WHERE act_activation_code_id = :id AND act_purpose = :purpose
			 AND act_delete_time IS NULL AND act_expires_time > NOW()');
		$statement->execute(array(':id' => $row_id, ':purpose' => (int)$purpose));
		return $statement->fetch() !== FALSE;
	}

	/**
	 * A new code in the place of the one this row holds, for a caller asked for
	 * the same link again: no stored code can be handed out twice. It lives as
	 * long as the old one had left, and the old one ends. Null when that one
	 * is no longer good.
	 */
	static function renewCode(int $row_id, $purpose): ?string {
		$act_code = self::newCode();
		$statement = DbConnector::GetPreparedStatement(
			'UPDATE act_activation_codes SET act_code = :code WHERE act_activation_code_id = :id AND act_purpose = :purpose
			 AND act_delete_time IS NULL AND act_expires_time > NOW()');
		$statement->execute(array(':code' => self::stored($act_code), ':id' => $row_id, ':purpose' => (int)$purpose));
		return $statement->rowCount() === 1 ? $act_code : null;
	}

	/**
	 * Keep a code the caller made itself (getTempCode() makes its own): for a
	 * purpose whose code is derived from something the person holds, as a DNS
	 * account recovery's is from its secret. It is kept as given, so the caller
	 * gives a digest, never the secret. Returns the new row's id.
	 */
	static function putCode($usr_user_id, $act_code, $time_interval, $purpose, $email=NULL): int {
		$expires_time = new DateTime();
		$expires_time->add(DateInterval::createFromDateString($time_interval));
		$statement = DbConnector::GetPreparedStatement(
			'INSERT INTO act_activation_codes (act_usr_email, act_usr_user_id, act_code, act_expires_time, act_purpose)
			VALUES (:act_usr_email, :usr_user_id, :act_code, :act_expires_time, :act_purpose) RETURNING act_activation_code_id');
		$statement->bindValue(':act_usr_email', $email, PDO::PARAM_STR);
		$statement->bindValue(':usr_user_id', (int)$usr_user_id, PDO::PARAM_INT);
		$statement->bindValue(':act_code', strtolower((string)$act_code), PDO::PARAM_STR);
		$statement->bindValue(':act_expires_time', $expires_time->format(DATE_ATOM), PDO::PARAM_STR);
		$statement->bindValue(':act_purpose', (int)$purpose, PDO::PARAM_INT);
		$statement->execute();
		return (int)$statement->fetchColumn();
	}

	/** Spend a code. True for the one caller that ended it: two at once cannot both have it. */
	static function deleteTempCode($act_code): bool {
		$statement = DbConnector::GetPreparedStatement(
			"UPDATE act_activation_codes SET act_delete_time = now() WHERE act_code = :act_code AND act_delete_time IS NULL");
		$statement->bindValue(':act_code', self::stored($act_code), PDO::PARAM_STR);
		$statement->execute();
		return $statement->rowCount() === 1;
	}

	// Revoke every outstanding code of a given purpose for a user — used when a
	// recovery address is changed or removed so old confirmation links die at
	// once (specs/mailbox_security_levels.md § Password reset). recovery_verify
	// also reconciles against the current candidate, so this is defense in depth.
	static function deleteUserCodes($usr_user_id, $purpose){
		$statement = DbConnector::GetPreparedStatement(
			"UPDATE act_activation_codes SET act_delete_time = now() WHERE act_usr_user_id = :uid AND act_purpose = :purpose AND act_delete_time IS NULL");
		$statement->bindValue(':uid', (int)$usr_user_id, PDO::PARAM_INT);
		$statement->bindValue(':purpose', (int)$purpose, PDO::PARAM_INT);
		$statement->execute();
	}

	/**
	 * End every open link that hands over the account: an email change asked
	 * for, a password reset, a recovery address asked for, which would get
	 * every later reset link, and a site's key not collected yet. A new
	 * password or a new address is what a person does to shut somebody else
	 * out, so a link mailed before it does not outlive it. User::save() calls this for both, whoever makes the change.
	 */
	static function endAccountLinks($usr_user_id): void {
		self::deleteUserCodes($usr_user_id, self::EMAIL_CHANGE);
		self::deleteUserCodes($usr_user_id, self::PASSWORD_RESET);
		self::deleteUserCodes($usr_user_id, self::RECOVERY_VERIFY);
		self::deleteUserCodes($usr_user_id, self::SITE_CONNECT);
	}

	// act_delete_time IS NULL is part of what makes a code valid, not an extra the
	// caller may remember to add. Without it here, a consumed code stayed live
	// for the rest of its lifetime through every path that resolves a code
	// without calling checkTempCode first — ActivateUser among them, which
	// login_logic reaches directly. Consuming a code has to mean something
	// everywhere it is honoured.
	static function getIdFromTempCode($act_code, $act_purpose){
		$statement = DbConnector::GetPreparedStatement(
			'SELECT act_usr_user_id FROM act_activation_codes WHERE act_delete_time IS NULL AND
			act_code = :act_code AND act_expires_time > NOW() AND act_purpose = :act_purpose');

		$statement->bindValue(':act_code', self::stored($act_code), PDO::PARAM_STR);
		$statement->bindParam(':act_purpose', $act_purpose, PDO::PARAM_INT);
		$statement->execute();
		$statement->setFetchMode(PDO::FETCH_OBJ);
		$result = $statement->fetch();

		if ($result !== FALSE){
			return $result->act_usr_user_id;
		}

		return FALSE;
	}

	// act_delete_time IS NULL for the same reason as getIdFromTempCode above.
	static function getTempCodeInfo($act_code, $act_purpose){
		$statement = DbConnector::GetPreparedStatement(
			'SELECT * FROM act_activation_codes WHERE act_delete_time IS NULL AND act_code = :act_code AND act_expires_time > NOW() AND act_purpose = :act_purpose');
		$statement->bindValue(':act_code', self::stored($act_code), PDO::PARAM_STR);
		$statement->bindParam(':act_purpose', $act_purpose, PDO::PARAM_INT);
		$statement->execute();
		$statement->setFetchMode(PDO::FETCH_OBJ);
		return $statement->fetch();
	}

	static function checkTempCode($code, $purpose){
		$statement = DbConnector::GetPreparedStatement('
			SELECT 1 FROM act_activation_codes WHERE act_delete_time IS NULL AND act_code = :code AND act_expires_time > NOW() AND act_purpose = :act_purpose');
		$statement->bindValue(':code', self::stored($code), PDO::PARAM_STR);
		$statement->bindParam(':act_purpose', $purpose, PDO::PARAM_INT);
		$statement->execute();
		return $statement->fetch() !== FALSE;
	}

	// Email activation
	static function email_activate_send($user, $resend=FALSE) {
		//GENERATE SIGNUP CODE
		$act_code = self::getTempCode($user->key, '30 days', Activation::EMAIL_VERIFY, NULL, $user->get('usr_email'));
		$success = EmailSender::sendTemplate('activation_content',
			$user->get('usr_email'),
			[
				'resend' => $resend,
				'act_code' => $act_code,
				'recipient' => $user->export_as_array()
			]
		);
		return $success;
	}

	/**
	 * A signed-in member's "Send the link again": the confirmation email once
	 * more, to the account's own address, three times in 15 minutes for one
	 * network. Returns what the page says: array(HTML text, DisplayMessage level).
	 */
	static function resendConfirmation(User $user): array {
		if (!$user->get('usr_email') || $user->get('usr_is_activated')) {
			return array('Your email address is already confirmed.', DisplayMessage::MESSAGE_ANNOUNCEMENT);
		}
		if (!RequestLogger::check_attempt_limit('resend_confirmation', 3, 900, NULL)) {
			return array('We have sent that link a few times already. Check your spam folder, or try again in a few minutes.',
				DisplayMessage::MESSAGE_WARNING);
		}
		RequestLogger::log('resend_confirmation', 'resend_confirmation', TRUE);
		if (!self::email_activate_send($user, TRUE)) {
			return array('The link could not be sent. Try again in a few minutes.', DisplayMessage::MESSAGE_ERROR);
		}
		return array('We sent the link again to ' . htmlspecialchars((string)$user->get('usr_email')) . '.',
			DisplayMessage::MESSAGE_ANNOUNCEMENT);
	}

	/**
	 * Password reset: the reset link, to the account's email and to its verified
	 * recovery address, each with its own code carrying the address it went to.
	 * Setting the password with one ends the other (endAccountLinks()). Returns
	 * whether the copy to the account's email went; an account with no email
	 * gets only the recovery copy, if it has one. An account that waits for
	 * sign-ups (User::waits_for_sign_ups()) is mailed that instead of a link.
	 */
	static function email_forgotpw_send(User $user){
		// Choosing a first password is signing up. The page answers as it always
		// does; only the address's owner is told that it is closed.
		if ($user->waits_for_sign_ups()) {
			$site = (string)Globalvars::get_instance()->get_setting('site_name');
			return EmailSender::sendText($user->get('usr_email'), trim($site . ' is not taking sign-ups'),
				"Someone asked to choose a password for this address. " . User::SIGN_UPS_CLOSED . "\n\n"
				. "If you did not ask for this, you can ignore this email.");
		}
		$success = FALSE;
		if ($user->get('usr_email')) {
			// The reset email tells the member the link expires after 24 hours.
			$act_code = self::getTempCode($user->key, '24 hours', Activation::PASSWORD_RESET, NULL, $user->get('usr_email'));
			$success = EmailSender::sendTemplate('forgotpw_content',
				$user->get('usr_email'),
				[
					'act_code' => $act_code,
					'web_dir' => LibraryFunctions::get_absolute_url(''),
					'recipient' => $user->export_as_array()
				]
			);
		}

		// External recovery-address authorizer (specs/mailbox_security_levels.md
		// § Password reset, Population 3): a verified recovery address is a
		// deliberate out-of-band reset path, so a link is also sent there.
		// This is what carries a Population-2 user (login email is a hosted
		// mailbox they may be locked out of) — the link lands in an inbox they
		// still control. Best-effort: a failed recovery copy never blocks the
		// primary send.
		$recovery = $user->recovery_email();
		if ($recovery !== '' && strtolower($recovery) !== strtolower((string)$user->get('usr_email'))) {
			try {
				$recovery_code = self::getTempCode($user->key, '24 hours', Activation::PASSWORD_RESET, NULL, strtolower($recovery));
				EmailSender::sendTemplate('forgotpw_content',
					$recovery,
					[
						'act_code' => $recovery_code,
						'web_dir' => LibraryFunctions::get_absolute_url(''),
						'recipient' => $user->export_as_array()
					]
				);
			} catch (\Throwable $e) {
				error_log('email_forgotpw_send: recovery-address copy failed for user ' . $user->key . ': ' . $e->getMessage());
			}
		}
		return $success;
	}

	// External recovery-address verification (specs/mailbox_security_levels.md
	// § Password reset). Sends a verify link to the CANDIDATE recovery address;
	// its button (recovery_verify_logic) stamps usr_recovery_email_verified_time.
	// Mirrors email_change_send: the code proves control of the target inbox.
	static function email_recovery_verify_send($usr_user_id, $recovery_email){
		$user = new User($usr_user_id, TRUE);
		$act_code = self::getTempCode($user->key, '2 days', Activation::RECOVERY_VERIFY, NULL, strtolower(trim($recovery_email)));

		$settings = Globalvars::get_instance();
		$site = (string)$settings->get_setting('site_name');
		$link = LibraryFunctions::get_absolute_url('/recovery-verify?act_code=' . rawurlencode($act_code));
		EmailSender::quickSend(
			strtolower(trim($recovery_email)),
			trim($site . ' — confirm your recovery address'),
			"You (or someone using your " . $site . " account) added this address as a password-recovery address.\n\n"
			. "Confirm it by opening this link and pressing the button:\n" . $link . "\n\n"
			. "If you did not request this, you can ignore this email."
		);
	}

	// Email change. An address no account could have is refused here, before a
	// code is made or a link is mailed that could not work. One change is open
	// at a time: a new request ends the link of the one before it, which may
	// have gone to a mistyped address.
	static function email_change_send($usr_user_id, $new_email){
		$user = new User($usr_user_id, TRUE);
		$new_email = strtolower(trim((string)$new_email));
		if (($refusal = User::email_too_long($new_email)) !== null) {
			throw new DisplayableUserException($refusal);
		}
		self::deleteUserCodes($user->key, Activation::EMAIL_CHANGE);
		$act_code = self::getTempCode($user->key, '30 days', Activation::EMAIL_CHANGE, NULL, $new_email);

		$message = EmailMessage::fromTemplate('email_change_content', [
			'act_code' => $act_code,
			'new_email' => $new_email,
			'web_dir' => LibraryFunctions::get_absolute_url(''),
			'recipient' => $user->export_as_array()
		]);
		$message->to($new_email); // Send to new email, not user's current email

		$sender = new EmailSender();
		$sender->send($message);
	}
}

?>
