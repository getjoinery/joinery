<?php
/**
 * A phone app that opens its person's Private content by itself: the phone
 * keeps a key of its own behind Face ID or a fingerprint, and the site keeps
 * the account vault's secret wrapped under a key only that phone can work out
 * (docs/sealed_vault.md § A phone that opens the vault).
 *
 * Setting up goes once through the phone's own browser sheet, where a passkey
 * (or the passphrase) opens the vault:
 *
 *   start()    the app says which keys it made; it gets a page to open
 *   options()  the page asks what opens this person's vault   (nobody signed in)
 *   confirm()  the page brings the passkey's answer           (nobody signed in)
 *   finish()   the app brings the code the page sent back to it
 *
 * After that the app asks status() for the current sealed bytes, works out its
 * answer behind Face ID, and open() opens the app's own window with it. Every
 * open wraps the secret afresh, so no answer works twice.
 *
 * A request being set up is a RamStore entry and nothing in the database. What
 * it keeps of the vault between confirm() and finish() is sealed under a code
 * that only the app on that phone is given.
 *
 * Every refusal is an AppUnlockException: a sentence for the person and a
 * reason for the app.
 *
 * @version 1.0
 */

/** A refusal: the message is the person's, the reason the app's. */
class AppUnlockException extends RuntimeException {
	/** The set-up request is unknown, used or too old: start again. */
	const EXPIRED = 'expired';
	/** The phone answered sealed bytes that are no longer the row's: ask status() and try once more. */
	const ASK_AGAIN = 'ask_again';
	/** This phone opens nothing here (any more): set it up. */
	const SET_UP_AGAIN = 'set_up_again';
	/** Trouble on the server; nothing was counted. */
	const TRY_AGAIN = 'try_again';
	/** Too many wrong answers. */
	const WAIT = 'wait';
	/** The authenticator code is missing or wrong; the passphrase was right. */
	const CODE = 'code';
	/** Anything else, said in the message. */
	const REFUSED = 'refused';

	public string $reason;

	public function __construct(string $message, string $reason = self::REFUSED) {
		parent::__construct($message);
		$this->reason = $reason;
	}
}

class AppUnlock {

	/** SealedBox scope of the bytes sealed to a phone: no other box opens as one, nor one as another. */
	const SEAL_SCOPE = 'appunlock';
	/** HKDF label of a phone's answer; the site's address and the sign-in's id follow it. */
	const KEK_INFO = 'joinery-app-unlock-v1:';
	/** HKDF label of the key that holds the approver's secret between confirm() and finish(). */
	const RETURN_INFO = 'joinery-app-unlock-return-v1';

	const REQUEST_SECONDS = 300;
	const CONFIRMED_SECONDS = 60;
	/** Answers one request may get, right or wrong. */
	const REQUEST_TRIES = 10;
	/** Wrong answers: one network's at the page, one phone's at open(). */
	const WRONG_MAX = 10;
	const WRONG_SECONDS = 900;
	/** Requests one person may start in an hour. */
	const STARTS_AN_HOUR = 30;

	const SCHEME_SETTING = 'app_return_schemes';
	const SCHEME_PATTERN = '/\A[a-z][a-z0-9+-]*(\.[a-z0-9+-]+)+\z/';

	const ENTRY = 'appunlock:';
	const TRY_ENTRY = 'appunlocktry:';
	/** What of a request is raw bytes: kept as base64, since the store writes JSON. */
	const ENTRY_BINARY = array('x_public' => true, 'chip_public' => true, 'kek' => true);

	const SAY_EXPIRED = 'This has expired. Go back to the app and try again.';
	const SAY_SET_UP_AGAIN = 'This phone can no longer open your Private content. Set it up again.';
	const SAY_ASK_AGAIN = 'That was for an earlier unlock. Try again.';
	const SAY_TRY_AGAIN = 'Your Private content could not be opened just now. Try again in a moment; nothing was used up.';

	// ------------------------------------------------------------------ set-up

	/**
	 * Begin setting up the phone that asks. $in: platform, return_scheme, host,
	 * x_public and chip_public (base64url; a phone without a security chip sends
	 * no chip_public).
	 *
	 * @return array{request:string, page_url:string, expires_in:int}
	 */
	public static function start(User $user, ApiKey $app, array $in): array {
		$platform = (string)($in['platform'] ?? '');
		if (!in_array($platform, array(SyncDevice::PLATFORM_IOS, SyncDevice::PLATFORM_ANDROID), true)) {
			throw new AppUnlockException('Only a phone can be set up to open Private content.');
		}
		$scheme = is_string($in['return_scheme'] ?? null) ? $in['return_scheme'] : '';
		if (!in_array($scheme, self::returnSchemes(), true)) {
			throw new AppUnlockException('This site does not know this app, so the phone cannot be set up.');
		}
		$host = is_string($in['host'] ?? null) ? $in['host'] : '';
		if (!preg_match('/\A[a-z0-9.\-:\[\]]{1,255}\z/', $host)) {
			throw new AppUnlockException('The app did not say which address it is signed in to.');
		}
		$x_public = self::binary($in['x_public'] ?? null, XWing::PUBLIC_KEY_BYTES);
		if ($x_public === null) {
			throw new AppUnlockException('The phone\'s key is not in the expected form.');
		}
		$chip_public = '';
		if (($in['chip_public'] ?? null) !== null && $in['chip_public'] !== '') {
			$chip_public = (string)self::binary($in['chip_public'], 65);
			if (WebPushDriver::public_key_from_point($chip_public) === null) {
				throw new AppUnlockException('The key from the phone\'s security chip is not in the expected form.');
			}
		}
		if (self::wayIn($user) === null) {
			throw new AppUnlockException(UserEncryptionVault::loadForUser((int)$user->key)
				? 'Neither a passkey nor a passphrase opens your Private content here. Add a passkey on the website\'s Security page first.'
				: 'Your Private content is not set up yet. Set it up on the website\'s Security page first.');
		}

		if (!RequestLogger::rate_limit_state('app_unlock_start', self::STARTS_AN_HOUR, 3600, null, (int)$user->key)['allowed']) {
			throw new AppUnlockException('This phone was being set up too many times. Wait an hour and try again.', AppUnlockException::WAIT);
		}
		RequestLogger::log('app_unlock_start', 'start', true, array('user_id' => (int)$user->key));

		$request = bin2hex(random_bytes(32));
		self::keep($request, array(
			'step'          => 'asked',
			'user_id'       => (int)$user->key,
			'key_id'        => (int)$app->key,
			'platform'      => $platform,
			'return_scheme' => $scheme,
			'host'          => $host,
			'x_public'      => $x_public,
			'chip_public'   => $chip_public,
		), self::REQUEST_SECONDS);
		// In the fragment, which no browser sends: no log, proxy or Referer has it.
		return array(
			'request'    => $request,
			'page_url'   => LibraryFunctions::get_absolute_url('/unlock_app') . '#' . $request,
			'expires_in' => self::REQUEST_SECONDS,
		);
	}

	/** What the page shows and asks for. Nobody is signed in there: the request names the person. */
	public static function options(string $request): array {
		[$entry, $app, $user] = self::asked($request);
		$out = array(
			'platform' => $entry['platform'],
			'kind'     => SyncDevice::platform_label($entry['platform']),
			'name'     => (string)$app->get('apk_name'),
			'way'      => self::wayIn($user),
		);
		if ($out['way'] === 'passkey') {
			try {
				$service = new PasskeyService();
				$service->useCeremonyToken($request);
				$out['options'] = $service->getDerivationOptions($user, 'vault-kek',
					VaultUnlock::offerableCredentialIds((int)$user->key, UserEncryptionVault::SCOPE_USER));
			} catch (PasskeyException $e) {
				throw new AppUnlockException($e->getMessage());
			}
			return $out;
		}
		if ($out['way'] === 'passphrase') {
			self::refuseWithoutCode($user);
			$root = VaultClientCustody::statusPayload((int)$user->key, VaultScopes::ROOT_SCOPE);
			$out['root'] = array('salt' => $root['salt'], 'kdf_params' => $root['kdf_params']);
			$out['needs_code'] = $user->has_totp_enabled();
			return $out;
		}
		throw new AppUnlockException('Nothing opens your Private content here any more. Look at your Security page on the website.');
	}

	/**
	 * The page's answer: {credential}, or {passphrase_kek, totp_code}, where
	 * passphrase_kek is one key or a list of up to three, for the ways one phrase
	 * may be written. Returns the link that goes back to the app.
	 *
	 * @return array{return_url:string}
	 */
	public static function confirm(string $request, array $in): array {
		[$entry, , $user] = self::asked($request);
		if (!RequestLogger::check_attempt_limit('app_unlock', self::WRONG_MAX, self::WRONG_SECONDS, false)) {
			throw new AppUnlockException('Too many wrong answers. Wait 15 minutes and try again.', AppUnlockException::WAIT);
		}
		// Written before the answer is looked at: answers that arrive together
		// are counted together.
		$tries = self::TRY_ENTRY . hash('sha256', $request) . ':';
		RamStore::set($tries . bin2hex(random_bytes(8)), 1, self::REQUEST_SECONDS, RamStore::LIFETIME);
		if (count(RamStore::keys($tries, RamStore::LIFETIME)) > self::REQUEST_TRIES) {
			self::drop($request);
			throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
		}

		$vault = UserEncryptionVault::loadForUser((int)$user->key);
		if (!$vault) {
			throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
		}
		self::refuseUnfinishedRotation($user, $vault);

		$kek = '';
		try {
			[$approver, $kek] = is_array($in['credential'] ?? null)
				? self::byPasskey($request, $user, $vault, $in['credential'])
				: self::byPassphrase($user, $vault, $in['passphrase_kek'] ?? null, $in['totp_code'] ?? null);

			$code = bin2hex(random_bytes(32));
			$entry['step'] = 'confirmed';
			$entry['approver'] = (int)$approver->key;
			$entry['kek'] = (new SealedBox())->aeadEncrypt($kek, self::returnKey($code), self::entryName($request));
		} catch (AppUnlockException $e) {
			if (count(RamStore::keys($tries, RamStore::LIFETIME)) >= self::REQUEST_TRIES) {
				self::drop($request);
			}
			throw $e;
		} finally {
			if ($kek !== '') {
				sodium_memzero($kek);
			}
		}
		// Lock now on the website, a new password or a removed phone may have
		// ended the request while this answer was checked. Asked and kept under
		// the lock forget() drops requests with, so none comes back after it.
		self::underLock((int)$user->key, function () use ($request, $entry) {
			self::asked($request);
			self::keep($request, $entry, self::CONFIRMED_SECONDS);
		});

		$query = 'request=' . $request . '&code=' . $code;
		// Android gives a bare scheme to any app that claims it; a link that
		// names the package goes to that package alone.
		$url = $entry['platform'] === SyncDevice::PLATFORM_ANDROID
			? 'intent://unlocked?' . $query . '#Intent;scheme=' . $entry['return_scheme'] . ';package=' . $entry['return_scheme'] . ';end'
			: $entry['return_scheme'] . '://unlocked?' . $query;
		return array('return_url' => $url);
	}

	/**
	 * The app's last step: make the phone's row with what the page confirmed,
	 * and open the app's window.
	 *
	 * @return array{set_up:bool, unlocked:bool, ends_time:?string}
	 */
	public static function finish(User $user, ApiKey $app, string $request, string $code, string $holder): array {
		self::refuseInTransaction();
		self::checkHolder($holder);
		$entry = self::entry($request);
		if ($entry === null || $entry['step'] !== 'confirmed' || (int)$entry['key_id'] !== (int)$app->key
				|| (int)$entry['user_id'] !== (int)$user->key || !preg_match('/\A[0-9a-f]{64}\z/', $code)) {
			throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
		}
		try {
			$kek = (new SealedBox())->aeadDecrypt($entry['kek'], self::returnKey($code), self::entryName($request));
		} catch (RuntimeException $e) {
			self::drop($request);
			throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
		}

		$user_id = (int)$user->key;
		$key_id = (int)$app->key;
		$caps = VaultUnlock::capsForApp($user_id, $app);
		$opened = null;
		try {
			$row_id = self::underLock($user_id, function () use ($user, $request, $entry, $kek, $key_id, $user_id, $caps, &$opened) {
				$opened = null;
				// Asked here and at every run, not before: whoever had the lock
				// first may have forgotten every phone, this one included.
				if (self::entry($request) === null) {
					throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
				}
				$vault = UserEncryptionVault::loadForUser($user_id);
				if (!$vault || ApiKey::live_session_key($key_id) === null) {
					throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
				}
				self::refuseUnfinishedRotation($user, $vault);
				$approver = self::approver($vault, (int)$entry['approver']);
				if ($approver === null) {
					throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
				}
				foreach (new MultiUserEncryptionWrapping(array('vault_id' => $vault->key, 'app_key_id' => $key_id,
						'unlocker_type' => UserEncryptionWrapping::TYPE_APP)) as $old) {
					$old->soft_delete();
				}
				$next = self::sealFor($entry['x_public'], $entry['chip_public'], $entry['host'], $key_id);
				try {
					$row = UserEncryptionWrapping::reserveForApp((int)$vault->key, $key_id, (int)$approver->key,
						SyncDevice::platform_label($entry['platform']), (int)$vault->get('uev_key_generation'), $next['app']);
					$opened = self::openWith($user_id, $approver->unlocker($kek), $row->wrapEntry($next['kek']), $caps);
				} finally {
					sodium_memzero($next['kek']);
				}
				if ($opened === null) {
					throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
				}
				$row->storeWrapped($opened['wrappings'][0]);
				self::drop($request);
				return (int)$row->key;
			});
		} catch (Throwable $e) {
			if ($opened !== null) {
				VaultUnlock::release($opened['key']);
			}
			throw $e;
		} finally {
			self::drop($request);
			sodium_memzero($kek);
		}

		SecurityAlert::changed($user, $entry['platform'] === SyncDevice::PLATFORM_IOS
			? 'An iPhone can now open your Private mail, calendar and protected chats with Face ID. You can remove it on your Security page.'
			: 'An Android phone can now open your Private mail, calendar and protected chats with a fingerprint or face. You can remove it on your Security page.');

		// Set up, whatever becomes of this first window: without one the phone
		// asks for Face ID the next time.
		try {
			$ends = self::lookAgainAndArm($user_id, $key_id, $row_id, $opened['key'], $caps, $holder);
		} catch (AppUnlockException $e) {
			if ($e->reason !== AppUnlockException::TRY_AGAIN) {
				throw $e;
			}
			$ends = null;
		}
		return array('set_up' => true, 'unlocked' => $ends !== null, 'ends_time' => $ends);
	}

	// -------------------------------------------------------------- unlocking

	/**
	 * What the app needs before it asks for Face ID, and whether the window its
	 * $secret was made for is open. Extends nothing.
	 *
	 * @return array{vault:bool, phone:?array, unlocked:bool, ends_time:?string}
	 */
	public static function status(User $user, ApiKey $app, string $secret): array {
		$vault = UserEncryptionVault::loadForUser((int)$user->key);
		$phone = null;
		if ($vault) {
			try {
				$app_unlock = self::phoneRow((int)$user->key, (int)$app->key)->app_unlock();
				$phone = array(
					'fingerprint'    => hash('sha256', $app_unlock['x_public'] . $app_unlock['chip_public']),
					'sealed'         => SealedBox::b64url($app_unlock['sealed']),
					'chip_ephemeral' => SealedBox::b64url($app_unlock['chip_ephemeral']),
				);
			} catch (AppUnlockException $e) {
				$phone = null;
			}
		}
		$window = VaultUnlock::appWindow((int)$app->key, (int)$user->key, $secret);
		return array(
			'vault'     => (bool)$vault,
			'phone'     => $phone,
			'unlocked'  => $window !== null,
			'ends_time' => $window === null ? null : gmdate('Y-m-d H:i:s', $window['ends_at']),
		);
	}

	/**
	 * Open the app's window with the phone's answer (the KEK it worked out,
	 * base64url) to the sealed bytes whose SHA-256 is $sealed_hash.
	 *
	 * @return array{unlocked:bool, ends_time:string}
	 */
	public static function open(User $user, ApiKey $app, string $answer, string $sealed_hash, string $holder): array {
		self::refuseInTransaction();
		self::checkHolder($holder);
		$answer = self::binary($answer, 32);
		if ($answer === null || !preg_match('/\A[0-9a-f]{64}\z/', $sealed_hash)) {
			throw new AppUnlockException('The phone\'s answer is not in the expected form.');
		}
		$user_id = (int)$user->key;
		$key_id = (int)$app->key;
		$counted = 'apk' . $key_id;
		if (!RequestLogger::rate_limit_state('app_unlock_open', self::WRONG_MAX, self::WRONG_SECONDS, false, null, $counted)['allowed']) {
			throw new AppUnlockException('Too many wrong answers from this phone. Wait 15 minutes, then set it up again.', AppUnlockException::WAIT);
		}

		$caps = VaultUnlock::capsForApp($user_id, $app);
		$opened = null;
		$wrong = false;
		try {
			$row_id = self::underLock($user_id, function () use ($user_id, $key_id, $answer, $sealed_hash, $caps, &$opened, &$wrong) {
				$opened = null;
				$row = self::phoneRow($user_id, $key_id);
				$present = $row->app_unlock();
				if (!hash_equals(hash('sha256', $present['sealed']), $sealed_hash)) {
					throw new AppUnlockException(self::SAY_ASK_AGAIN, AppUnlockException::ASK_AGAIN);
				}
				$next = self::sealFor($present['x_public'], $present['chip_public'], $present['host'], $key_id);
				try {
					$opened = self::openWith($user_id, $row->unlocker($answer), $row->wrapEntry($next['kek']), $caps);
				} finally {
					sodium_memzero($next['kek']);
				}
				if ($opened === null) {
					$wrong = true;
					// The answer was for the row's own sealed bytes, so another
					// Face ID gives the same one: only setting up again helps.
					throw new AppUnlockException(self::SAY_SET_UP_AGAIN, AppUnlockException::SET_UP_AGAIN);
				}
				if (!$row->replaceWrapped($opened['wrappings'][0], $next['app'])) {
					throw new AppUnlockException(self::SAY_ASK_AGAIN, AppUnlockException::ASK_AGAIN);
				}
				return (int)$row->key;
			});
		} catch (Throwable $e) {
			if ($opened !== null) {
				VaultUnlock::release($opened['key']);
			}
			if ($wrong) {
				RequestLogger::log('app_unlock_open', 'open', false, array('user_id' => $user_id, 'key' => $counted));
			}
			throw $e;
		} finally {
			sodium_memzero($answer);
		}
		return array('unlocked' => true, 'ends_time' => self::lookAgainAndArm($user_id, $key_id, $row_id, $opened['key'], $caps, $holder));
	}

	/** Lock this phone's own window, and nothing else. */
	public static function lock(User $user, ApiKey $app): void {
		VaultUnlock::endAppWindow((int)$user->key, (int)$app->key, VaultAudit::REASON_EXPLICIT_LOCK);
	}

	/**
	 * Arm the window for a key that was opened and whose row was written, after
	 * asking everything about the row once more with the person's unlockers
	 * held: a removal or a rotation that came in between leaves nothing to arm
	 * for, and one that comes later ends the window, which it does last.
	 *
	 * @return string when the window ends at the latest (UTC)
	 */
	private static function lookAgainAndArm(int $user_id, int $key_id, int $row_id, VaultKey $key, array $caps, string $holder): string {
		$armed = false;
		$done = false;
		try {
			VaultUnlock::holdUnlockers($user_id, function () use ($user_id, $key_id, $row_id, $key, $caps, $holder, &$armed) {
				if ((int)self::phoneRow($user_id, $key_id)->key !== $row_id) {
					throw new AppUnlockException(self::SAY_SET_UP_AGAIN, AppUnlockException::SET_UP_AGAIN);
				}
				$armed = true;
				VaultUnlock::armApp($user_id, $key_id, $key, $caps, $holder);
			});
			$done = true;
		} catch (PDOException | VaultStoreUnavailableException $e) {
			throw self::tryAgain($e);
		} finally {
			if (!$done) {
				if ($armed) {
					VaultUnlock::endAppWindow($user_id, $key_id, VaultAudit::REASON_UNLOCK_FAILED);
				}
				VaultUnlock::release($key);
			}
		}
		return gmdate('Y-m-d H:i:s', time() + (int)$caps['absolute']);
	}

	// ---------------------------------------------------------------- removing

	/**
	 * Take the way in from one signed-in app ($key_id), or from every phone of
	 * the person: the row goes, a set-up under way is dropped, and the window
	 * ends last, so an unlock under way finds no row or has its window ended.
	 * The caller decided that this phone goes; no rule is asked again here.
	 */
	public static function forget(int $user_id, ?int $key_id = null): void {
		if ($user_id <= 0) {
			return;
		}
		$vault = UserEncryptionVault::loadForUser($user_id);
		$keys = $key_id === null ? array() : array($key_id => true);
		try {
			if ($vault) {
				VaultUnlock::holdUnlockers($user_id, function () use ($vault, $user_id, $key_id, &$keys) {
					$which = array('vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_APP, 'include_reserved' => true);
					if ($key_id !== null) {
						$which['app_key_id'] = $key_id;
					}
					foreach (new MultiUserEncryptionWrapping($which) as $row) {
						$keys[(int)$row->get('uew_apk_api_key_id')] = true;
						SystemBase::rule_checked_write(function () use ($row) { $row->soft_delete(); });
					}
					self::dropRequests($user_id);
				});
			}
		} finally {
			foreach (array_keys($keys) as $id) {
				VaultUnlock::endAppWindow($user_id, $id, VaultAudit::REASON_APP_REVOKED);
			}
		}
	}

	/** Forget the phones that $wrapping approved: it was removed, so what it let in goes too. */
	public static function forgetApprovedBy(UserEncryptionWrapping $wrapping): void {
		$vault = null;
		foreach (self::approvedBy((int)$wrapping->key) as $row) {
			$vault = $vault ?? new UserEncryptionVault((int)$wrapping->get('uew_uev_user_encryption_vault_id'), TRUE);
			self::forget((int)$vault->get('uev_usr_user_id'), (int)$row->get('uew_apk_api_key_id'));
		}
	}

	/**
	 * The person's phones that open their vault: the sign-in's id => the name
	 * their Security page lists it by.
	 *
	 * @return array<int, string>
	 */
	public static function phones(int $user_id): array {
		$vault = UserEncryptionVault::loadForUser($user_id);
		$names = array();
		foreach ($vault ? new MultiUserEncryptionWrapping(array('vault_id' => $vault->key,
				'unlocker_type' => UserEncryptionWrapping::TYPE_APP)) : array() as $row) {
			$app = ApiKey::live_session_key((int)$row->get('uew_apk_api_key_id'));
			if ($app !== null) {
				$names[(int)$app->key] = trim((string)$app->get('apk_name')) ?: (string)$row->get('uew_label');
			}
		}
		return $names;
	}

	/**
	 * The names of the phones in $before (phones(), asked before a change) that
	 * open the vault no more: what the change answers as phones_removed.
	 *
	 * @return string[]
	 */
	public static function phonesGone(int $user_id, array $before): array {
		return $before ? array_values(array_diff_key($before, self::phones($user_id))) : array();
	}

	/** Drop every set-up this person has under way. */
	public static function dropRequests(int $user_id): void {
		foreach (RamStore::keys(self::ENTRY, RamStore::LIFETIME) as $name) {
			$entry = RamStore::get($name, $ok, RamStore::LIFETIME);
			if (is_array($entry) && (int)($entry['user_id'] ?? 0) === $user_id) {
				RamStore::delete($name, RamStore::LIFETIME);
			}
		}
	}

	/** What one of these actions answers: $work's array, or the refusal with its reason. */
	public static function answer(callable $work): LogicResult {
		try {
			return LogicResult::render($work());
		} catch (AppUnlockException $e) {
			return LogicResult::error($e->getMessage(), array('reason' => $e->reason));
		}
	}

	/** The app's sign-in this request was made with, or a refusal: no other credential can have a phone's row. */
	public static function callingApp(): ApiKey {
		self::refuseWhileOff();
		$app = ApiKey::live_session_key((int)SessionControl::get_instance()->get_api_key_id());
		if ($app === null) {
			throw new AppUnlockException('Only the Joinery app on a phone can do this.');
		}
		return $app;
	}

	/** The app schemes a set-up may return to (the setting), as far as they are well formed. */
	public static function returnSchemes(): array {
		$out = array();
		foreach (explode(',', (string)Globalvars::get_instance()->get_setting(self::SCHEME_SETTING)) as $scheme) {
			$scheme = trim($scheme);
			if (preg_match(self::SCHEME_PATTERN, $scheme)) {
				$out[] = $scheme;
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------- the parts

	/** The live row of this phone on the vault as it stands, approved by something that still opens it; or set up again. */
	private static function phoneRow(int $user_id, int $key_id): UserEncryptionWrapping {
		$vault = UserEncryptionVault::loadForUser($user_id);
		$row = $vault ? UserEncryptionWrapping::forAppKey((int)$vault->key, $key_id) : null;
		if ($row === null || (int)$row->get('uew_key_generation') !== (int)$vault->get('uev_key_generation')
				|| self::approver($vault, (int)$row->get('uew_approved_by_wrapping_id')) === null) {
			throw new AppUnlockException(self::SAY_SET_UP_AGAIN, AppUnlockException::SET_UP_AGAIN);
		}
		return $row;
	}

	/** The passkey or passphrase row that approved a phone, while it still opens the vault's key in use; else null. */
	private static function approver(UserEncryptionVault $vault, int $wrapping_id): ?UserEncryptionWrapping {
		$row = $wrapping_id > 0 ? new UserEncryptionWrapping($wrapping_id, TRUE) : null;
		if ($row === null || !$row->key || $row->get('uew_delete_time')
				|| (string)$row->get('uew_wrapped_secret_key') === ''
				|| (int)$row->get('uew_uev_user_encryption_vault_id') !== (int)$vault->key
				|| (int)$row->get('uew_key_generation') !== (int)$vault->get('uev_key_generation')
				|| !in_array((string)$row->get('uew_unlocker_type'), array(UserEncryptionWrapping::TYPE_PASSKEY, UserEncryptionWrapping::TYPE_PASSPHRASE), true)) {
			return null;
		}
		return $row;
	}

	private static function approvedBy(int $wrapping_id): MultiUserEncryptionWrapping {
		return new MultiUserEncryptionWrapping(array('unlocker_type' => UserEncryptionWrapping::TYPE_APP, 'approved_by' => $wrapping_id));
	}

	/**
	 * A fresh secret for a phone: what the row keeps of it, and the KEK the
	 * phone will work out from that. The joined bytes are raw, a leading zero of
	 * the agreed secret included.
	 *
	 * @return array{app:array, kek:string}
	 */
	private static function sealFor(string $x_public, string $chip_public, string $host, int $key_id): array {
		$s = random_bytes(32);
		$z = '';
		$ephemeral = '';
		if ($chip_public !== '') {
			$pair = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
			$chip = WebPushDriver::public_key_from_point($chip_public);
			$agreed = $pair !== false && $chip !== null ? openssl_pkey_derive($chip, $pair, 32) : false;
			if ($agreed === false || strlen($agreed) !== 32) {
				throw new AppUnlockException(self::SAY_SET_UP_AGAIN, AppUnlockException::SET_UP_AGAIN);
			}
			$z = $agreed;
			$ephemeral = (string)WebPushDriver::public_point($pair);
		}
		$sealed = SealedBox::sealV2($s, $x_public, self::SEAL_SCOPE);
		$kek = self::kek($s, $z, $sealed, $ephemeral, $host, $key_id);
		sodium_memzero($s);
		if ($z !== '') {
			sodium_memzero($z);
		}
		return array(
			'app' => array('host' => $host, 'x_public' => $x_public, 'chip_public' => $chip_public,
				'sealed' => $sealed, 'chip_ephemeral' => $ephemeral),
			'kek' => $kek,
		);
	}

	/** The one rule site and phone share (tests/vault/fixtures/app_unlock_vectors.json holds every side to it). */
	private static function kek(string $s, string $z, string $sealed, string $ephemeral, string $host, int $key_id): string {
		$joined = $s . $z;
		$kek = hash_hkdf('sha256', $joined, 32, self::KEK_INFO . $host . ':' . $key_id, hash('sha256', $sealed . $ephemeral, true));
		sodium_memzero($joined);
		return $kek;
	}

	/**
	 * openKey() with one wrapping asked for; null when the unlocker does not open
	 * the vault. Trouble (the daemon, the database) is thrown as it came: it says
	 * nothing about the answer.
	 */
	private static function openWith(int $user_id, array $unlocker, array $wrap_entry, array $caps): ?array {
		try {
			return VaultUnlock::openKey($user_id, $unlocker, array($wrap_entry), UserEncryptionVault::SCOPE_USER, array(), $caps);
		} catch (VaultStoreUnavailableException | VaultDaemonWaitException | PDOException $e) {
			throw $e;
		} catch (RuntimeException $e) {
			return null;
		}
	}

	/** Run $work with the person's unlockers held, its trouble said as try again. */
	private static function underLock(int $user_id, callable $work) {
		try {
			return VaultUnlock::holdUnlockersToOpen($user_id, $work);
		} catch (PDOException | VaultStoreUnavailableException $e) {
			throw self::tryAgain($e);
		}
	}

	private static function tryAgain(Throwable $e): AppUnlockException {
		error_log('AppUnlock: ' . get_class($e) . ': ' . $e->getMessage());
		return new AppUnlockException($e instanceof VaultStoreUnavailableException ? $e->getMessage() : self::SAY_TRY_AGAIN,
			AppUnlockException::TRY_AGAIN);
	}

	/** @return array{0: UserEncryptionWrapping, 1: string} the wrapping the passkey opened, and its key */
	private static function byPasskey(string $request, User $user, UserEncryptionVault $vault, array $credential): array {
		try {
			VaultCeremonies::assertNoSecondPrfOutput($credential);
			$service = new PasskeyService();
			$service->useCeremonyToken($request);
			[$owner, $passkey, $kek] = $service->verifyDerivation(json_encode($credential), 'vault-kek');
		} catch (PDOException $e) {
			throw self::tryAgain($e);
		} catch (Exception $e) {
			self::countWrong($user);
			throw new AppUnlockException($e->getMessage());
		}
		$wrapping = (int)$owner->key === (int)$user->key ? UserEncryptionWrapping::forPasskey($vault, (int)$passkey->key) : null;
		if ($wrapping === null || !self::opens($user, $wrapping, $kek)) {
			self::countWrong($user);
			throw new AppUnlockException('This passkey does not open your Private content.');
		}
		return array($wrapping, $kek);
	}

	/**
	 * The passphrase, then the authenticator code. The code comes last, because
	 * checking a right one spends it.
	 *
	 * @return array{0: UserEncryptionWrapping, 1: string}
	 */
	private static function byPassphrase(User $user, UserEncryptionVault $vault, $keks, $totp_code): array {
		if (self::wayIn($user) !== 'passphrase') {
			throw new AppUnlockException('Use your passkey.');
		}
		self::refuseWithoutCode($user);
		$found = null;
		$keks = array_slice(array_values(is_array($keks) ? $keks : array($keks)), 0, 3);
		foreach (new MultiUserEncryptionWrapping(array('vault_id' => $vault->key,
				'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE)) as $wrapping) {
			foreach ($keks as $given) {
				$kek = self::binary($given, 32);
				if ($found === null && $kek !== null && self::opens($user, $wrapping, $kek)) {
					$found = array($wrapping, $kek);
				}
			}
		}
		if ($found === null) {
			self::countWrong($user);
			throw new AppUnlockException('Incorrect passphrase.');
		}
		if ($user->has_totp_enabled()) {
			$checked = SecondFactorCode::check('app_unlock', $user, $totp_code);
			if (!$checked['ok']) {
				throw new AppUnlockException(SecondFactorCode::refusalWords((string)$checked['reason']), AppUnlockException::CODE);
			}
		}
		return $found;
	}

	/** Whether $kek opens this wrapping. Opens no window and writes nothing. */
	private static function opens(User $user, UserEncryptionWrapping $wrapping, string $kek): bool {
		try {
			VaultUnlock::openOnce((int)$user->key, $wrapping->unlocker($kek));
			return true;
		} catch (VaultStoreUnavailableException | PDOException $e) {
			throw self::tryAgain($e);
		} catch (RuntimeException $e) {
			return false;
		}
	}

	private static function countWrong(User $user): void {
		RequestLogger::log('app_unlock', 'confirm', false, array('user_id' => (int)$user->key));
	}

	/** How this person opens their vault at the page: 'passkey', 'passphrase', or null. */
	private static function wayIn(User $user): ?string {
		$vault = UserEncryptionVault::loadForUser((int)$user->key);
		if (!$vault) {
			return null;
		}
		if (VaultUnlock::hasPasskeyRoute((int)$user->key)) {
			return 'passkey';
		}
		// The page derives the phrase's key with the root vault's salt.
		return VaultClientCustody::loadVault((int)$user->key, VaultScopes::ROOT_SCOPE)
			&& (new MultiUserEncryptionWrapping(array('vault_id' => $vault->key,
				'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE)))->count() > 0 ? 'passphrase' : null;
	}

	/**
	 * A passphrase opens the vault and confirms nobody, so an account with a
	 * second factor gives its code as well. One whose only second factor is a
	 * passkey that opens no vault has none to give.
	 */
	private static function refuseWithoutCode(User $user): void {
		if (!$user->has_totp_enabled() && SessionControl::get_instance()->user_has_second_factor($user)) {
			throw new AppUnlockException('Turn on an authenticator app on your Security page first. With a passphrase, a phone is set up only with a code from it.');
		}
	}

	private static function refuseUnfinishedRotation(User $user, UserEncryptionVault $vault): void {
		if (count(UserEncryptionWrapping::liveGenerations((int)$vault->key)) > 1) {
			throw new AppUnlockException(VaultCeremonies::unfinishedRotationMessage((int)$user->key, 'set up the phone'));
		}
	}

	private static function refuseWhileOff(): void {
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled')) {
			throw new AppUnlockException('Passkeys are not enabled.');
		}
	}

	/** Neither the commit nor the undoing below would be real inside someone else's transaction. */
	private static function refuseInTransaction(): void {
		if (DbConnector::get_instance()->get_db_link()->inTransaction()) {
			throw new LogicException('AppUnlock: not inside a transaction.');
		}
	}

	private static function checkHolder(string $holder): void {
		if (!preg_match(VaultUnlock::HOLDER_PATTERN, $holder)) {
			throw new AppUnlockException('The app did not say which window this is for.');
		}
	}

	/** A request at its first step, whose app is still signed in: [entry, key, person]; or expired. */
	private static function asked(string $request): array {
		self::refuseWhileOff();
		$entry = self::entry($request);
		$app = $entry !== null && $entry['step'] === 'asked' ? ApiKey::live_session_key((int)$entry['key_id']) : null;
		if ($app === null || (int)$app->get('apk_usr_user_id') !== (int)$entry['user_id']) {
			throw new AppUnlockException(self::SAY_EXPIRED, AppUnlockException::EXPIRED);
		}
		return array($entry, $app, new User((int)$entry['user_id'], TRUE));
	}

	private static function entryName(string $request): string {
		return self::ENTRY . hash('sha256', $request);
	}

	private static function entry(string $request): ?array {
		if (!preg_match('/\A[0-9a-f]{64}\z/', $request)) {
			return null;
		}
		$entry = RamStore::get(self::entryName($request), $ok, RamStore::LIFETIME);
		if (!$ok || !is_array($entry)) {
			return null;
		}
		foreach (array_intersect_key($entry, self::ENTRY_BINARY) as $name => $value) {
			$entry[$name] = (string)base64_decode((string)$value, true);
		}
		return $entry;
	}

	private static function keep(string $request, array $entry, int $seconds): void {
		foreach (array_intersect_key($entry, self::ENTRY_BINARY) as $name => $value) {
			$entry[$name] = base64_encode($value);
		}
		if (!RamStore::set(self::entryName($request), $entry, $seconds, RamStore::LIFETIME)) {
			throw new AppUnlockException(self::SAY_TRY_AGAIN, AppUnlockException::TRY_AGAIN);
		}
	}

	private static function drop(string $request): void {
		RamStore::delete(self::entryName($request), RamStore::LIFETIME);
	}

	private static function returnKey(string $code): string {
		return hash_hkdf('sha256', (string)hex2bin($code), 32, self::RETURN_INFO);
	}

	/** $b64url decoded, when it is exactly $bytes long; else null. */
	private static function binary($b64url, int $bytes): ?string {
		$raw = is_string($b64url) ? SealedBox::b64url_decode(trim($b64url)) : false;
		return is_string($raw) && strlen($raw) === $bytes ? $raw : null;
	}
}
?>
