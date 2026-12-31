<?php
/**
 * The key of an authenticator app that is being set up: made in one step,
 * wanted again in the next, which checks the app's first code.
 *
 * A browser keeps it in its own session. A phone app's call names itself with
 * the app's session key and need send no cookie back, so each of its calls can
 * be a session of its own. For such a call what is kept is a row of
 * pks_passkey_ceremonies under the app's key, good for SETUP_SECONDS and for
 * the account it was made for. The row holds a random value, not the key: the
 * key is that value under one only this site's config file has
 * (SecretBox::purposeKey()), so the database alone does not give it away.
 *
 * @version 1.1 - finish(): of two calls with the right code, one switches the app on
 * @version 1.0
 */
class TotpSetup {
	const KIND = 'totp_setup';
	const SETUP_SECONDS = 900;
	const SESSION_ITEM = 'totp_setup_secret';

	/** Makes a new key for $user, in place of one begun before it. Base32. */
	public static function begin(User $user): string {
		self::forget();
		$row_key = self::rowKey();
		if ($row_key === null) {
			// 20 bytes (RFC 4226's recommendation for SHA-1): 32 Base32
			// characters, the usual length for typing in. The library's own 64
			// make 103, for no gain.
			return $_SESSION[self::SESSION_ITEM] = \OTPHP\TOTP::generate(null, 20)->getSecret();
		}
		$random = bin2hex(random_bytes(32));
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_expires_time < ?')->execute(array(gmdate('Y-m-d H:i:s')));
		$db->prepare('INSERT INTO pks_passkey_ceremonies (pks_session_id, pks_kind, pks_purpose, pks_challenge, pks_expires_time) VALUES (?, ?, ?, ?, ?)')
			->execute(array($row_key, self::KIND, (string)(int)$user->key, $random, gmdate('Y-m-d H:i:s', time() + self::SETUP_SECONDS)));
		return self::derive($random);
	}

	/** The key of the set-up now under way for $user, or null: none was begun here, or its time is over. */
	public static function pending(User $user): ?string {
		$row_key = self::rowKey();
		if ($row_key === null) {
			return ($_SESSION[self::SESSION_ITEM] ?? '') !== '' ? (string)$_SESSION[self::SESSION_ITEM] : null;
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT pks_challenge FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ? AND pks_purpose = ? AND pks_expires_time > ?');
		$q->execute(array($row_key, self::KIND, (string)(int)$user->key, gmdate('Y-m-d H:i:s')));
		$random = (string)$q->fetchColumn();
		return $random !== '' ? self::derive($random) : null;
	}

	/**
	 * Switches the app on for $user with $secret, the pending key its code was
	 * checked against, and ends the set-up. False when another call has just
	 * done so: a second tap, or a request sent again. Each would show a set of
	 * backup codes of its own, and only one set works. One transaction, so
	 * another call finds either the set-up or the app already on.
	 */
	public static function finish(User $user, string $secret): bool {
		$row_key = self::rowKey();
		if ($row_key === null) {
			self::forget();
			$user->enable_totp($secret);
			return true;
		}
		unset($_SESSION[self::SESSION_ITEM]);
		$db = DbConnector::get_instance()->get_db_link();
		$db->beginTransaction();
		try {
			$q = $db->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ? AND pks_purpose = ? RETURNING 1');
			$q->execute(array($row_key, self::KIND, (string)(int)$user->key));
			$mine = $q->fetchColumn() !== false;
			if ($mine) {
				$user->enable_totp($secret);
			}
			$db->commit();
			return $mine;
		} catch (Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/** The set-up is given up. */
	public static function forget(): void {
		unset($_SESSION[self::SESSION_ITEM]);
		$row_key = self::rowKey();
		if ($row_key !== null) {
			DbConnector::get_instance()->get_db_link()
				->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ?')->execute(array($row_key, self::KIND));
		}
	}

	/** What the row of this call's app key goes by; null for a browser, and where the site has no key to derive with. */
	private static function rowKey(): ?string {
		$session = SessionControl::get_instance();
		$api_key_id = $session->is_api_context() ? (int)$session->get_api_key_id() : 0;
		// No browser session can have this for its id: a colon is not allowed in one.
		return $api_key_id > 0 && SecretBox::purposeKey(self::KIND) !== null
			? PasskeyCeremony::sessionKey('api-key:' . $api_key_id) : null;
	}

	private static function derive(string $random): string {
		return \ParagonIE\ConstantTime\Base32::encodeUpperUnpadded(
			substr(hash_hmac('sha256', $random, (string)SecretBox::purposeKey(self::KIND), true), 0, 20));
	}
}
