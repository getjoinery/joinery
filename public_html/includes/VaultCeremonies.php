<?php
/**
 * VaultCeremonies - the Sealed Vault ceremony cores (docs/sealed_vault.md).
 *
 * The logic shells (logic/vault_*_logic.php) own WHO may run a ceremony —
 * the settings gate, session, acknowledgments, rate limits, 2FA step-up,
 * WebAuthn verification, credential ownership — and translate
 * VaultCeremonyException into LogicResult errors. This class owns WHAT each
 * ceremony does, so tests can drive the full state machine with a synthetic
 * 32-byte KEK standing in for a passkey's PRF output (which cannot be
 * produced in CLI or by the browser's virtual authenticator).
 *
 * Every VaultCeremonyException message is written to be shown to the user
 * verbatim.
 *
 * No ceremony here ever holds the vault secret as bytes. Minting, unwrapping
 * and wrapping all happen inside VaultUnlock::openKey()/open() (the key
 * holder's `open` operation, specs/unseal_daemon.md § The ceremonies); what
 * comes back is a VaultKey the resealers use and the wrappings the reserved
 * rows store. Every later enrolment (add a passkey, enrol a phrase,
 * regenerate codes) is an open under a freshly presented unlocker with the
 * new wrappings in its wrap list — openWithUnlocker() below — so a wrapping
 * is produced only in the request that proved it may be (spec B1).
 *
 * The server never sees a recovery code or a passphrase
 * (specs/one_vault_experience.md § R6, R7). The browser makes the codes and
 * derives, from each code and from the passphrase, the KEK for this vault
 * (the account half) and a separate one for the root vault; only the account
 * half arrives here, as 32 raw bytes, and goes straight into a wrapping or an
 * unlock. A code set's wrappings carry its id and each code's index, and a
 * code used here spends its root-vault twin in the same statement.
 *
 * @version 1.20 - a rotation ends every phone that opens the vault, and names them (AppUnlock)
 * @version 1.19 - enrol(): a new way in is made while the key cannot change; a rotation reads who opens the vault again under
 *   the same hold; a code from before an unfinished rotation confirms nothing; windows on the retired key end with it
 * @version 1.18 - a rotation that lost a race to another one stops before it touches anything; opening with a recovery code
 *   stops a waiting DNS account recovery; the last code is never spent as a confirmation, whatever kind of set it is from
 * @version 1.17 - confirmWithUnlocker(): the passkey answer that opens the vault for a change also confirms it is the person
 * @version 1.16 - confirmWithRecoveryKek(): a recovery code confirms a signed-in person, and opens nothing
 * @version 1.15 - an unlocker is named by its passkey's present name (display_label())
 * @version 1.14 - a rotation ends every other window the member has open (they hold the retired key)
 * @version 1.13 - the rotation re-seals the chain from KEKs an open under its unlocker revealed; a
 *   probe whose key holder did not answer (or is held) says so instead of trying the next row
 * @version 1.12 - a ceremony that opens a window checks the window store first (requireWindowStore()),
 *   so a refusing host spends no recovery code and writes no vault; a window that fails to open
 *   after the work is saved is logged, not reported as a failed ceremony
 * @version 1.11 - X-Wing only: an interrupted rotation always completes into its own generation; no old-root check
 * @version 1.10 - withDrainLock(): the chain sweep (VaultChainSweep) takes the member's drain lock, so it never runs
 *               beside a rotation's re-seal
 * @version 1.9 - keyFile(): the key file built on demand for the security page's download
 * @version 1.8 - a rotation keeps the keys it retires under the new key (uev_previous_keys, VaultPreviousKeys), so
 *               content still sealed to one opens while the vault is open, with no step from its owner
 * @version 1.7 - a rotation answers as soon as the new key is saved, and re-seals the content after the answer has
 *               gone (drainAfterResponse): a vault with a lot of content re-sealed past a proxy's time limit
 *               (Cloudflare's 100 s), so the browser got the proxy's error page and never showed the new codes.
 *               One drain per member at a time (an advisory lock); a second rotate meanwhile is told to wait
 * @version 1.6 - rotate() moves the root vault's key with the account's (and refuses to leave an old root behind); an
 *   interrupted rotation whose current generation is on an old key moves to a fresh one, both drained into it;
 *   an enrolment on an old-key vault opens no window (specs/post_quantum_sealing.md R7, reviewer2 WP7 B1, B3, B4)
 * @version 1.5 - the reseal guard refuses for a resealing consumer whose bootstrap did not
 *   load (PluginBootstraps::notLoaded()), even one that registered its callback first
 * @version 1.4 - setup/rotate take a browser-made code set and passphrase KEK;
 *   recovery and passphrase unlock take a KEK; a used code spends its root twin;
 *   a recovery use stamps every vault and forgets the linked devices' keys
 * @version 1.3 - keys flow as VaultKey objects; setup()/rotate() mint through
 *   VaultUnlock::openKey() with the full wrap list; openWithUnlocker() is the
 *   shared "fresh tap, then wrap" step the enrolment logic files call
 * @version 1.2
 * @changelog 1.1 - the reseal guard no longer refuses rotation for a plugin that
 *   was never activated on this instance (it holds nothing sealed); activation
 *   history keeps deactivated-after-use refusing.
 */
require_once(PathHelper::getIncludePath('includes/SealedBox.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_vaults_class.php'));
require_once(PathHelper::getIncludePath('data/user_encryption_wrappings_class.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('includes/VaultClientCustody.php'));
require_once(PathHelper::getIncludePath('includes/VaultScopes.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlockerKdf.php'));

class VaultCeremonyException extends Exception {}

class VaultCeremonies {

	/** @var SealedBox */
	private $box;

	public function __construct() {
		$this->box = new SealedBox();
	}

	/** A code set: 5 to 20 codes. */
	const MIN_CODES = 5;
	const MAX_CODES = 20;

	/**
	 * A KEK the browser derived and posted (base64url of 32 raw bytes), as raw
	 * bytes; '' when absent.
	 *
	 * @throws VaultCeremonyException on anything that is not 32 bytes
	 */
	public static function decodeKek($b64url): string {
		$b64url = trim((string)$b64url);
		if ($b64url === '') {
			return '';
		}
		$raw = SealedBox::b64url_decode($b64url);
		if ($raw === false || strlen($raw) !== 32) {
			throw new VaultCeremonyException('That key is not in the expected form. Reload the page and try again.');
		}
		return $raw;
	}

	/**
	 * A browser-made code set as posted — {id, entries: [{index, kek}]}, each
	 * kek the account half of one code's KEK — validated and decoded to
	 * ['id' => hex, 'entries' => [[index, raw kek], ...]].
	 *
	 * @throws VaultCeremonyException
	 */
	public static function codeSet($input): array {
		if (!is_array($input)) {
			throw new VaultCeremonyException('Your recovery codes were not sent. Reload the page and try again.');
		}
		$id = strtolower(trim((string)($input['id'] ?? '')));
		if (!preg_match('/^[0-9a-f]{32}$/', $id)) {
			throw new VaultCeremonyException('Your recovery codes were not sent in the expected form.');
		}
		$entries = array();
		$seen = array();
		foreach ((array)($input['entries'] ?? array()) as $entry) {
			$index = isset($entry['index']) ? (int)$entry['index'] : -1;
			if ($index < 0 || $index >= self::MAX_CODES || isset($seen[$index])) {
				throw new VaultCeremonyException('Your recovery codes were not sent in the expected form.');
			}
			$seen[$index] = true;
			$kek = self::decodeKek($entry['kek'] ?? '');
			if ($kek === '') {
				throw new VaultCeremonyException('Your recovery codes were not sent in the expected form.');
			}
			$entries[] = array($index, $kek);
		}
		if (count($entries) < self::MIN_CODES || count($entries) > self::MAX_CODES) {
			throw new VaultCeremonyException('A set of recovery codes has between ' . self::MIN_CODES . ' and '
				. self::MAX_CODES . ' codes.');
		}
		return array('id' => $id, 'entries' => $entries);
	}

	/**
	 * Reserve one recovery row per code of $code_set and add each to the wrap
	 * list, tagged with the set and the code's index. Returns the rows.
	 */
	private function reserveCodeRows(int $vault_id, array $code_set, int $generation, array &$wrap_under): array {
		$rows = array();
		foreach ($code_set['entries'] as $entry) {
			$row = UserEncryptionWrapping::reserve($vault_id, UserEncryptionWrapping::TYPE_RECOVERY, null, null, $generation);
			$row->set('uew_code_set', $code_set['id']);
			$row->set('uew_code_index', (int)$entry[0]);
			$row->save();
			$rows[] = $row;
			$wrap_under[] = $row->wrapEntry($entry[1]);
		}
		return $rows;
	}

	/**
	 * First-time setup: generate the keypair, persist the vault row and every
	 * wrapping (one transaction — a vault must never exist with zero
	 * unlockers), open the window.
	 *
	 * $passphrase_kek is the account half of the passphrase's KEK (raw, or ''
	 * for none) and $code_set a browser-made set (codeSet()): the codes and the
	 * phrase themselves never reach this server; the browser shows the codes
	 * once this has stored them (VaultKeyring.sendCodes()). $root is the root vault the browser made beside it
	 * (VaultClientCustody::createVault()'s input), created in the same
	 * transaction with the same codes, so no account exists with codes that
	 * open one half only (specs/one_vault_experience.md § R6).
	 *
	 * @return array{vault:UserEncryptionVault, key_file:array}
	 */
	public function setup(User $user, int $passkey_credential_id, ?string $passkey_label, string $kek,
			string $passphrase_kek, array $code_set, array $root, bool $open_window = true): array {
		// Already-done wins over every other refusal: a replayed setup (double
		// click, stale tab) must hear "your vault is already set up", not a
		// capability verdict about a vault it is not creating.
		$existing = new MultiUserEncryptionVault(['user_id' => $user->key, 'scope' => UserEncryptionVault::SCOPE_USER]);
		if ($existing->count_all() > 0) {
			throw new VaultCeremonyException('Your vault is already set up.');
		}
		if ($open_window) {
			self::requireWindowStore();
		}
		// A vault with no passkey wrapping is the compatibility fallback for an
		// account whose every credential has failed a real derivation. The
		// check lives HERE rather than in the caller so no route into the
		// ceremony — a logic action, a CLI tool, a future client — can create a
		// phrase-only vault for an account that could have used a passkey.
		$passkeyless = ($passkey_credential_id <= 0);
		if ($passkeyless) {
			require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
			if (!Passkey::userNeedsPassphraseFallback((int)$user->key)) {
				throw new VaultCeremonyException(
					'Your passkey can hold this key, so it must — a passphrase alone is only for devices that cannot.');
			}
			if ($passphrase_kek === '') {
				throw new VaultCeremonyException('A passphrase is required when no passkey can hold your key.');
			}
		} elseif ($passphrase_kek !== '') {
			// A passphrase is only for an account whose passkeys cannot hold a
			// key (specs/one_vault_experience.md § R8).
			throw new VaultCeremonyException('Your passkey can hold your key, so a passphrase is not offered.');
		}

		$salt = $this->box->generateSalt();

		$db = DbConnector::get_instance()->get_db_link();
		try {
			$db->beginTransaction();

			$vault = new UserEncryptionVault(NULL);
			$vault->set('uev_usr_user_id', $user->key);
			$vault->set('uev_scope', UserEncryptionVault::SCOPE_USER);
			$vault->set('uev_custody', UserEncryptionVault::CUSTODY_SERVER);
			$vault->set('uev_public_key', '');
			$vault->set('uev_salt', $salt);
			$vault->set('uev_key_generation', 1);
			$vault->save();

			// Reserve every wrapping row first (each AD binds the row's own id),
			// then mint the keypair with the whole wrap list in ONE open: the
			// secret is wrapped in the same call that created it and never
			// exists here as bytes.
			$rows = [];
			$wrap_under = [];
			if (!$passkeyless) {
				$row = UserEncryptionWrapping::reserve($vault->key, UserEncryptionWrapping::TYPE_PASSKEY,
					$passkey_credential_id, $passkey_label, 1);
				$rows[] = $row;
				$wrap_under[] = $row->wrapEntry($kek);
			}
			$rows = array_merge($rows, $this->reserveCodeRows((int)$vault->key, $code_set, 1, $wrap_under));
			if ($passphrase_kek !== '') {
				$row = UserEncryptionWrapping::reserve($vault->key, UserEncryptionWrapping::TYPE_PASSPHRASE, null, null, 1);
				$rows[] = $row;
				$wrap_under[] = $row->wrapEntry($passphrase_kek);
			}

			$opened = VaultUnlock::openKey((int)$user->key, null, $wrap_under, UserEncryptionVault::SCOPE_USER);
			UserEncryptionWrapping::storeWrappings($rows, $opened['wrappings']);
			$vault->set('uev_public_key', $opened['key']->publicKey());
			$vault->save();

			VaultClientCustody::createVault((int)$user->key, VaultScopes::ROOT_SCOPE, $root, $code_set);

			$db->commit();
		} catch (VaultClientCustodyException | VaultStoreUnavailableException $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw new VaultCeremonyException($e->getMessage());
		} catch (Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			error_log('Vault setup: could not persist the vault for user ' . $user->key . ': ' . $e->getMessage());
			throw new VaultCeremonyException('Could not create your vault - nothing was saved. Try again.');
		}

		if ($open_window) {
			self::armAfterCommit($user, $opened['key'], VaultAudit::VIA_SETUP);
		} else {
			VaultUnlock::release($opened['key']);
		}

		return [
			'vault'          => $vault,
			'key_file'       => self::buildKeyFile((int)$vault->key, $opened['key']->publicKey(), $salt),
		];
	}

	/**
	 * Key rotation. Two modes, decided by the authorizing wrapping's
	 * generation (the presented credential's LOWEST live one):
	 *
	 * - Equal to the vault's current generation (the normal case): mint a new
	 *   generation — persist its wrappings then flip the vault row, one
	 *   transaction; drain consumers off the old secret; retire the old
	 *   generation's wrappings.
	 *
	 * - Below the vault's current generation (an interrupted rotation left
	 *   two live generations): COMPLETE the pending rotation instead of
	 *   minting another — drain the old generation to the vault's EXISTING
	 *   current key, then retire it. Minting here would leave the vault
	 *   permanently split across two generations (each pass retires one and
	 *   creates one), with every unlock able to read only half the content.
	 *
	 * $passphrase_kek and $code_set are browser-made, as at setup(): the new
	 * generation's codes are the browser's, so the root vault's twin wrappings
	 * can share them (specs/one_vault_experience.md § R6). $root_unlockers is
	 * the root's side — ['recovery' => the new set's wrappings, 'passphrase' =>
	 * the phrase's, when one is re-enrolled] — replaced in the transaction that
	 * persists the new generation.
	 *
	 * @return array{rotated:bool, completed_pending:bool, key_generation:int,
	 *   regenerate_recommended:bool, passphrase_reenrolled:bool,
	 *   dropped_passkeys:array, phones_removed:string[], key_file:array}
	 */
	public function rotate(User $user, UserEncryptionVault $vault, int $passkey_credential_id, ?string $passkey_label,
			string $kek, string $passphrase_kek, array $code_set, array $root_unlockers, bool $open_window = true): array {
		// The member's drain lock, from the first step to the end of the re-seal:
		// a second rotate arriving in any gap (before the mint, between the
		// answer and the background re-seal, between two drains) is told to
		// wait instead of draining the same rows in parallel. A deferred
		// re-seal takes the lock over and releases it when it ends.
		$db = DbConnector::get_instance()->get_db_link();
		if (!self::takeDrainLock($db, (int)$user->key)) {
			throw new VaultCeremonyException(self::DRAIN_RUNNING_MESSAGE);
		}
		$this->lock_handed_off = false;
		try {
			if ($open_window) {
				self::requireWindowStore();
			}
			return $this->rotateLocked($user, $vault, $passkey_credential_id, $passkey_label, $kek, $passphrase_kek,
				$code_set, $root_unlockers, $open_window);
		} finally {
			if (!$this->lock_handed_off) {
				self::releaseDrainLock($db, (int)$user->key);
			}
		}
	}

	/** Whether a deferred re-seal took over this rotation's drain lock. */
	private $lock_handed_off = false;

	private function rotateLocked(User $user, UserEncryptionVault $vault, int $passkey_credential_id, ?string $passkey_label,
			string $kek, string $passphrase_kek, array $code_set, array $root_unlockers, bool $open_window): array {
		// Read again under the lock: another rotation may have finished since the
		// caller read the row, and by the old number every unlocker of the new
		// key would look like a leftover to clear away below.
		$now = new UserEncryptionVault((int)$vault->key, TRUE);
		if ((int)$now->get('uev_key_generation') !== (int)$vault->get('uev_key_generation')) {
			throw new VaultCeremonyException('Your vault key was just changed in another window. Reload the page before you change it again.');
		}
		$this->assertEveryResealerPresent();
		if ($passphrase_kek !== '' && !VaultClientCustody::passphraseAllowed((int)$user->key)) {
			// specs/one_vault_experience.md § R8
			throw new VaultCeremonyException('Your passkey can hold your key, so a passphrase is not offered.');
		}

		$all_wrappings = new MultiUserEncryptionWrapping(['vault_id' => $vault->key]);
		$all_wrappings->load();

		// Orphan cleanup: a wrapping tagged with a generation NEWER than the uev
		// row's can only come from a crash between persisting wrappings and
		// flipping the row. Its keypair was never advertised, so nothing is
		// sealed to it — but left live it would miscount in the unlocker floor
		// and could hand an unlock a secret that opens nothing.
		$current_generation = (int)$vault->get('uev_key_generation');
		$live_wrappings = [];
		foreach ($all_wrappings as $wrapping) {
			if ((int)$wrapping->get('uew_key_generation') > $current_generation) {
				$wrapping->soft_delete();
				continue;
			}
			$live_wrappings[] = $wrapping;
		}

		// The authorizing wrapping is the presented credential's LOWEST-generation
		// live wrapping — after a partial failure both generations are live, and
		// the ceremony must unwrap the OLDEST secret, the one still holding
		// un-resealed content.
		$authorizing_wrapping = null;
		foreach ($live_wrappings as $wrapping) {
			if ($wrapping->get('uew_unlocker_type') !== UserEncryptionWrapping::TYPE_PASSKEY
					|| (int)$wrapping->get('uew_pkc_passkey_credential_id') !== $passkey_credential_id) {
				continue;
			}
			if ($authorizing_wrapping === null
					|| (int)$wrapping->get('uew_key_generation') < (int)$authorizing_wrapping->get('uew_key_generation')) {
				$authorizing_wrapping = $wrapping;
			}
		}
		if (!$authorizing_wrapping) {
			throw new VaultCeremonyException('This passkey does not currently unlock your vault - add it first, then rotate.');
		}
		$old_generation = (int)$authorizing_wrapping->get('uew_key_generation');

		// The old generation's key: opened for this request, never armed as the
		// window — the resealers use it, then it is retired with its wrappings.
		try {
			$old_key = VaultUnlock::openKey((int)$user->key, $authorizing_wrapping->unlocker($kek), [],
				UserEncryptionVault::SCOPE_USER)['key'];
		} catch (Exception $e) {
			throw new VaultCeremonyException('Could not verify your current vault key with this passkey.');
		}

		// An interrupted rotation is completed into the generation it made.
		if ($old_generation < $current_generation) {
			return $this->completePendingRotation($user, $vault, $live_wrappings, $old_key,
				$old_generation, $current_generation, $passkey_credential_id, $kek, $passphrase_kek, $open_window);
		}

		// --- Normal mode: mint a new generation ---

		$salt = $this->box->generateSalt();
		$new_generation = $current_generation + 1;

		// Crash-safety order: persist every new-generation WRAPPING first, and
		// flip the uev row only after — the whole phase inside one transaction.
		// The moment the flip is visible, content seals to the new public key,
		// so the new secret must already be recoverable from durable wrappings.
		// The new keypair is minted with its whole wrap list in one open, the
		// same shape as setup().
		$db = DbConnector::get_instance()->get_db_link();
		$passphrase_reenrolled = false;
		try {
			$db->beginTransaction();

			// From here to the commit nothing adds or removes a way into this vault
			// (enrol(), VaultUnlock::holdUnlockers()), and the list is read again:
			// an unlocker added since it was read would never be retired with the
			// old key, and a passkey removed since would be given the new one.
			VaultUnlock::holdUnlockers((int)$user->key, function () {});
			$live_wrappings = [];
			$still_opens = false;
			$dropped_passkeys = [];
			// The new key is not wrapped for a phone, though it could be: people
			// change their key when something leaked.
			$phones = AppUnlock::phones((int)$user->key);
			foreach (new MultiUserEncryptionWrapping(['vault_id' => $vault->key]) as $wrapping) {
				$live_wrappings[] = $wrapping;
				$still_opens = $still_opens || (int)$wrapping->key === (int)$authorizing_wrapping->key;
				if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_PASSKEY
						&& (int)$wrapping->get('uew_key_generation') === $old_generation
						&& (int)$wrapping->get('uew_pkc_passkey_credential_id') !== $passkey_credential_id) {
					$dropped_passkeys[] = ['credential_id' => (int)$wrapping->get('uew_pkc_passkey_credential_id'), 'label' => $wrapping->display_label()];
				}
			}
			if (!$still_opens) {
				throw new VaultCeremonyException('This passkey was just removed from your vault, so the key was not changed. Use another passkey.');
			}

			$rows = [];
			$wrap_under = [];
			$row = UserEncryptionWrapping::reserve($vault->key, UserEncryptionWrapping::TYPE_PASSKEY,
				$passkey_credential_id, $passkey_label, $new_generation);
			$rows[] = $row;
			$wrap_under[] = $row->wrapEntry($kek);

			$rows = array_merge($rows, $this->reserveCodeRows((int)$vault->key, $code_set, $new_generation, $wrap_under));

			if ($passphrase_kek !== '') {
				$row = UserEncryptionWrapping::reserve($vault->key, UserEncryptionWrapping::TYPE_PASSPHRASE, null, null, $new_generation);
				$rows[] = $row;
				$wrap_under[] = $row->wrapEntry($passphrase_kek);
				$passphrase_reenrolled = true;
			}

			$opened = VaultUnlock::openKey((int)$user->key, null, $wrap_under, UserEncryptionVault::SCOPE_USER);
			UserEncryptionWrapping::storeWrappings($rows, $opened['wrappings']);
			$new_key = $opened['key'];

			// The keys this rotation retires stay reachable through the new one
			// (VaultPreviousKeys), so anything that still reaches an old key
			// (mail a relay sealed before it learned the new key) opens with no
			// step from its owner.
			// The chain as the row holds it NOW, the row locked to this
			// transaction: an unlock on another device that added to it after
			// the page loaded the vault keeps its entries, and its own
			// compare-and-swap waits for this commit and then misses.
			$locked_row = $db->prepare('SELECT uev_previous_keys FROM uev_user_encryption_vaults
				WHERE uev_user_encryption_vault_id = ? FOR UPDATE');
			$locked_row->execute(array((int)$vault->key));
			$vault->set('uev_previous_keys', $locked_row->fetchColumn());

			$retiring = array($old_generation => $authorizing_wrapping->unlocker($kek));
			// The chain is sealed to the vault's current key, the authorizing one:
			// its KEKs are revealed by an open under that unlocker, in this
			// request, and re-sealed to the new key (specs/unseal_daemon.md B2).
			$chain = VaultPreviousKeys::sealedKeks($vault);
			$revealed = $chain ? VaultUnlock::openOnce((int)$user->key, $authorizing_wrapping->unlocker($kek), array(),
				$chain)['revealed'] : array();
			$vault->set('uev_previous_keys', VaultPreviousKeys::forNewKey($vault,
				$revealed, $retiring, $new_key->publicKey()));

			$vault->set('uev_public_key', $new_key->publicKey());
			$vault->set('uev_salt', $salt);
			$vault->set('uev_key_generation', $new_generation);
			$vault->set('uev_update_time', gmdate('Y-m-d H:i:s'));
			SealedEgressGuard::contentFree('vault_keys', function () use ($vault) {
				$vault->save();
			});

			$this->replaceRootTwins($user, $code_set, $root_unlockers, $passphrase_kek !== '');

			$db->commit();
		} catch (VaultCeremonyException | VaultClientCustodyException | VaultStoreUnavailableException $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw new VaultCeremonyException($e->getMessage());
		} catch (Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			error_log('Vault rotation: could not persist the new generation for user ' . $user->key . ': ' . $e->getMessage());
			throw new VaultCeremonyException('Key rotation could not start safely - nothing was changed and every unlocker you had still works. Try again.');
		}

		// The new key and every unlocker of it are saved: from here the rotation
		// completes even if this request does not (completePendingRotation). The
		// window opens on the new key now, because the session is written before
		// the answer goes; the re-seal follows the answer.
		// Every other window the member has open holds the key being retired, which
		// reads nothing once the re-seal has run: they end here, and each device
		// asks to unlock again. lockAll() takes every scope; only this one ever
		// has a window on the server.
		VaultUnlock::lockAll((int)$user->key, VaultAudit::REASON_CREDENTIAL_EVENT, $old_key, $new_key);
		if ($open_window) {
			self::armAfterCommit($user, $new_key, VaultAudit::VIA_ROTATE);
		} else {
			VaultUnlock::release($new_key);
		}

		$new_public = $new_key->publicKey();
		$drains = array(array($old_key, $old_generation));
		$in_background = $this->drainAfterResponse($user, function () use ($user, $live_wrappings, $drains, $new_public, $new_generation) {
			try {
				foreach ($drains as list($key, $generation)) {
					$this->drainAndRetire($user, $live_wrappings, $key, $generation, $new_public, $new_generation);
				}
			} finally {
				foreach ($drains as list($key, $generation)) {
					VaultUnlock::release($key); // the old generation's daemon window ends with its drain
				}
			}
		});

		return [
			'rotated'                => true,
			'completed_pending'      => false,
			'resealing_in_background' => $in_background,
			'key_generation'         => $new_generation,
			'regenerate_recommended' => false,
			'passphrase_reenrolled'  => $passphrase_reenrolled,
			'dropped_passkeys'       => $dropped_passkeys,
			'phones_removed'         => array_values($phones),
			'key_file'               => self::buildKeyFile((int)$vault->key, $new_key->publicKey(), $salt),
		];
	}

	/**
	 * Completion mode: the vault row already advertises the current
	 * generation (persisted durably by the interrupted attempt); what remains
	 * is the drain and retirement. No new keypair, no new wrappings, no salt
	 * change. The current generation's recovery codes were made by the
	 * interrupted attempt and may not have been saved, so the response
	 * recommends regenerating codes.
	 */
	private function completePendingRotation(User $user, UserEncryptionVault $vault, array $live_wrappings,
			VaultKey $old_key, int $old_generation, int $current_generation,
			int $passkey_credential_id, string $kek, string $passphrase_kek, bool $open_window): array {

		// A credential whose only live wrapping is in the drained generation has
		// no path forward (its PRF output is not present here) — report it
		// dropped, exactly like normal mode does.
		$has_current = [];
		foreach ($live_wrappings as $wrapping) {
			if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_PASSKEY
					&& (int)$wrapping->get('uew_key_generation') === $current_generation) {
				$has_current[(int)$wrapping->get('uew_pkc_passkey_credential_id')] = $wrapping->display_label();
			}
		}
		// Finishing retires the old key, the only one this passkey opens. While
		// a passkey that opens the new one is there to finish with, that one has
		// to: otherwise the way in left is codes the person may not have saved.
		if ($has_current && !isset($has_current[$passkey_credential_id])) {
			throw new VaultCeremonyException('Your last key rotation stopped before it finished, and this passkey does not open the new key yet. '
				. 'Finish it with "' . implode('" or "', $has_current) . '", then add this passkey again. Nothing was changed.');
		}
		$phones = AppUnlock::phones((int)$user->key);
		$dropped_passkeys = [];
		foreach ($live_wrappings as $wrapping) {
			if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_PASSKEY
					&& (int)$wrapping->get('uew_key_generation') === $old_generation
					&& empty($has_current[(int)$wrapping->get('uew_pkc_passkey_credential_id')])) {
				$dropped_passkeys[] = ['credential_id' => (int)$wrapping->get('uew_pkc_passkey_credential_id'), 'label' => $wrapping->display_label()];
			}
		}

		// A rotation whose re-seal is still running in the background is not
		// finished twice at once.
		if (self::drainRunning((int)$user->key)) {
			throw new VaultCeremonyException(self::DRAIN_RUNNING_MESSAGE);
		}

		// The generation this finishes retiring stays reachable through the
		// current key (VaultPreviousKeys), as a rotation's does.
		foreach ($live_wrappings as $wrapping) {
			if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_PASSKEY
					&& (int)$wrapping->get('uew_pkc_passkey_credential_id') === $passkey_credential_id
					&& (int)$wrapping->get('uew_key_generation') === $old_generation) {
				// Retiring without the entry would strand that generation, so a
				// missed compare-and-swap (the vault changed since the page read
				// it) reads the row again and tries once more, and failing that
				// nothing is retired: both generations stay live.
				$entry = array($old_generation => $wrapping->unlocker($kek));
				if (!in_array($old_generation, VaultPreviousKeys::add($vault, $entry), true)) {
					$vault = new UserEncryptionVault((int)$vault->key, TRUE);
					$held = array_column(VaultPreviousKeys::entries($vault), 'generation');
					if (!in_array($old_generation, $held, true)
							&& !in_array($old_generation, VaultPreviousKeys::add($vault, $entry), true)) {
						throw new VaultCeremonyException('Your key rotation could not finish safely just now; nothing was '
							. 'retired and every unlocker still works. Try again in a moment.');
					}
				}
				break;
			}
		}

		// The presented credential's current-generation wrapping (created by the
		// interrupted attempt) opens with the same PRF output, putting the
		// current key in hand for the window and an optional passphrase
		// re-enrollment — one open, with the phrase's wrapping in its wrap list.
		// A credential without one finishes only when no passkey has one (the
		// check above), and cannot open the window.
		$current_wrapping = null;
		foreach ($live_wrappings as $wrapping) {
			if ($wrapping->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_PASSKEY
					&& (int)$wrapping->get('uew_pkc_passkey_credential_id') === $passkey_credential_id
					&& (int)$wrapping->get('uew_key_generation') === $current_generation) {
				$current_wrapping = $wrapping;
				break;
			}
		}

		$current_key = null;
		$passphrase_reenrolled = false;
		if ($current_wrapping !== null) {
			$phrase_row = null;
			$wrap_under = [];
			if ($passphrase_kek !== '') {
				$existing = new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE]);
				$existing->load();
				foreach ($existing as $wrapping) {
					$wrapping->soft_delete();
				}
				$phrase_row = UserEncryptionWrapping::reserve($vault->key, UserEncryptionWrapping::TYPE_PASSPHRASE, null, null, $current_generation);
				$wrap_under[] = $phrase_row->wrapEntry($passphrase_kek);
			}
			try {
				$opened = VaultUnlock::openKey((int)$user->key, $current_wrapping->unlocker($kek), $wrap_under,
					UserEncryptionVault::SCOPE_USER);
				$current_key = $opened['key'];
				if ($phrase_row !== null) {
					$phrase_row->storeWrapped($opened['wrappings'][0]);
					$passphrase_reenrolled = true;
				}
			} catch (Exception $e) {
				// leave the key null - completion still succeeded; an unfilled
				// phrase row opens nothing and is retired with the next enrolment
				if ($phrase_row !== null) {
					$phrase_row->soft_delete();
				}
			}
		}

		// As in a rotation that runs through, every other window ends. One already on
		// the current key ends with them, and costs its device one more unlock.
		VaultUnlock::lockAll((int)$user->key, VaultAudit::REASON_CREDENTIAL_EVENT, $old_key, $current_key);
		if ($open_window && $current_key !== null) {
			self::armAfterCommit($user, $current_key, VaultAudit::VIA_REENROLL);
		} elseif ($current_key !== null) {
			VaultUnlock::release($current_key);
		}

		$current_public = (string)$vault->get('uev_public_key');
		$in_background = $this->drainAfterResponse($user, function () use ($user, $live_wrappings, $old_key, $old_generation, $current_public, $current_generation) {
			try {
				$this->drainAndRetire($user, $live_wrappings, $old_key, $old_generation, $current_public, $current_generation);
			} finally {
				VaultUnlock::release($old_key);
			}
		});

		return [
			'rotated'                => true,
			'completed_pending'      => true,
			'resealing_in_background' => $in_background,
			'key_generation'         => $current_generation,
			'regenerate_recommended' => true,
			'passphrase_reenrolled'  => $passphrase_reenrolled,
			'dropped_passkeys'       => $dropped_passkeys,
			'phones_removed'         => array_values($phones),
			'key_file'               => self::buildKeyFile((int)$vault->key, (string)$vault->get('uev_public_key'), (string)$vault->get('uev_salt')),
		];
	}

	/**
	 * Refuse the rotation while any consumer that declared it stores sealed
	 * content has no re-seal callback in place, or its bootstrap did not load:
	 * one that threw part-way may have registered the callback and nothing
	 * after it.
	 *
	 * Without this the rotation completes, retires the old wrappings, and that
	 * consumer's content is gone — the one failure mode a platform cannot ask a
	 * developer to avoid by having read a doc. The check runs at the very START
	 * of rotate(), before the new generation is minted: the crash-safety ordering
	 * already makes any pre-retirement throw safe, but refusing before the mint
	 * costs nothing and avoids leaving even a benign pending rotation behind.
	 *
	 * Installed-but-INACTIVE plugins count. Deactivating a plugin removes its
	 * callbacks but not its sealed rows, so rotating past a deactivated consumer
	 * is exactly the same silent loss — a hole that predates the registry and is
	 * only checkable because a declaration is readable without loading the
	 * plugin.
	 *
	 * A plugin that was NEVER activated on this instance does not count. Its
	 * code ships in every tree, but with no activation it holds no sealed rows
	 * (often no tables), so refusing for it would make rotation permanently
	 * unavailable to members who never wanted the feature. Activation HISTORY
	 * draws the line, so deactivated-after-use still refuses.
	 */
	private function assertEveryResealerPresent(): void {
		require_once(PathHelper::getIncludePath('includes/VaultConsumers.php'));
		VaultUnlock::loadConsumerBootstraps();

		$blocking = array();
		foreach (VaultConsumers::unmetObligations(true) as $name => $missing) {
			if (in_array(VaultConsumers::OBLIGATION_RESEAL, $missing, true)) {
				$declaration = VaultConsumers::declaration($name);
				$is_inactive_plugin = ($declaration !== null && $declaration['plugin'] !== '' && !$declaration['active']);
				if ($is_inactive_plugin && !VaultConsumers::pluginEverActivated($declaration['plugin'])) {
					error_log('Vault rotation: consumer "' . $name . '" declares reseals but its plugin '
						. 'was never activated on this instance — it holds nothing sealed, so it does not '
						. 'block the rotation.');
					continue;
				}
				$blocking[$name] = $is_inactive_plugin;
			}
		}
		foreach (PluginBootstraps::notLoaded() as $name) {
			$declaration = VaultConsumers::declaration($name);
			if ($declaration !== null && !empty($declaration[VaultConsumers::OBLIGATION_RESEAL])) {
				$blocking[$name] = false;
			}
		}
		if (!$blocking) {
			return;
		}

		$inactive = array_keys(array_filter($blocking));
		$broken   = array_keys(array_filter($blocking, function ($is_inactive) { return !$is_inactive; }));

		error_log('Vault rotation refused: consumers declaring reseals with no callback registered or no bootstrap loaded - '
			. implode(', ', array_keys($blocking)));

		if ($inactive) {
			throw new VaultCeremonyException(
				'Rotating now would permanently lock the content held by a switched-off feature ('
				. implode(', ', $inactive) . '), because nothing is there to re-secure it. Nothing was '
				. 'changed. Switch it back on and rotate again, or remove it if you no longer want '
				. 'its content.');
		}
		throw new VaultCeremonyException(
			'Key rotation is unavailable right now: a feature holding your encrypted content ('
			. implode(', ', $broken) . ') is not able to re-secure it, and rotating would make that '
			. 'content permanently unreadable. Nothing was changed.');
	}

	/**
	 * Run every consumer's re-seal callback for the generation being drained,
	 * then retire that generation's wrappings. A callback throw aborts BEFORE
	 * retirement — nothing is retired, every unlocker still works, re-running
	 * the rotation completes it.
	 */
	private function drainAndRetire(User $user, array $live_wrappings, VaultKey $old_key,
			int $old_generation, string $target_public_key, int $target_generation): void {
		$db = DbConnector::get_instance()->get_db_link();
		if (!self::takeDrainLock($db, (int)$user->key)) {
			throw new VaultCeremonyException(self::DRAIN_RUNNING_MESSAGE);
		}
		try {
			$this->drainAndRetireLocked($user, $live_wrappings, $old_key, $old_generation, $target_public_key, $target_generation);
		} finally {
			self::releaseDrainLock($db, (int)$user->key);
		}
	}

	const DRAIN_RUNNING_MESSAGE = 'Your last key rotation is still re-securing your content in the background. '
		. 'Wait a few minutes, then reload this page.';

	/** The advisory lock's two keys: this class's namespace, and the member. */
	const DRAIN_LOCK_NAMESPACE = 714201;

	private static function takeDrainLock(PDO $db, int $user_id): bool {
		$stmt = $db->prepare('SELECT pg_try_advisory_lock(?, ?)');
		$stmt->execute(array(self::DRAIN_LOCK_NAMESPACE, $user_id));
		return (bool)$stmt->fetchColumn();
	}

	private static function releaseDrainLock(PDO $db, int $user_id): void {
		try {
			$stmt = $db->prepare('SELECT pg_advisory_unlock(?, ?)');
			$stmt->execute(array(self::DRAIN_LOCK_NAMESPACE, $user_id));
		} catch (Throwable $e) {
			// The lock is the connection's: it goes with the process anyway.
		}
	}

	/**
	 * What to tell a member whose vault has two key generations live. While a
	 * rotation's re-seal is running that is the normal state for a few
	 * minutes, and "run the rotation again" would only meet the wait message:
	 * say to wait. Otherwise the rotation stopped, and running it again
	 * finishes it. $then finishes the sentence ("regenerate your codes").
	 */
	public static function unfinishedRotationMessage(int $user_id, string $then): string {
		if (self::drainRunning($user_id)) {
			return self::DRAIN_RUNNING_MESSAGE;
		}
		return 'Your vault has an unfinished key rotation. Run the rotation again to complete it, then ' . $then . '.';
	}

	/**
	 * Run $fn under this member's drain lock, the one a rotation's re-seal
	 * holds. Returns false without running it when the lock is held elsewhere;
	 * otherwise true.
	 */
	public static function withDrainLock(int $user_id, callable $fn): bool {
		$db = DbConnector::get_instance()->get_db_link();
		if (!self::takeDrainLock($db, $user_id)) {
			return false;
		}
		try {
			$fn();
		} finally {
			self::releaseDrainLock($db, $user_id);
		}
		return true;
	}

	/** Is a re-seal of this member's content running now, in any process? */
	public static function drainRunning(int $user_id): bool {
		$db = DbConnector::get_instance()->get_db_link();
		if (!self::takeDrainLock($db, $user_id)) {
			return true;
		}
		self::releaseDrainLock($db, $user_id);
		return false;
	}

	/**
	 * Run a rotation's re-seal once the answer has gone to the browser, where
	 * this is a web request PHP-FPM can finish early; anywhere else (the
	 * command line, the tests) now. Returns whether it was deferred.
	 *
	 * The re-seal can take minutes on a vault with a lot of content, and a
	 * proxy in front of the site (Cloudflare: 100 s) gives up first and hands
	 * the browser its own error page, so the new recovery codes, made in the
	 * browser and shown from the answer, were never seen. Deferring is safe
	 * because the new key and all its unlockers are saved before this runs:
	 * a re-seal that stops (the process is killed, a consumer throws) leaves
	 * both generations live, and rotating again finishes it
	 * (completePendingRotation). Its failure is logged, since nobody is
	 * waiting for it.
	 */
	private function drainAfterResponse(User $user, callable $drain): bool {
		$web = PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request');
		if (!$web) {
			$drain();
			return false;
		}
		// The rotation's drain lock (taken in rotate()) stays held into the
		// shutdown function and is released there, whatever happens.
		$this->lock_handed_off = true;
		register_shutdown_function(function () use ($user, $drain) {
			if (session_status() === PHP_SESSION_ACTIVE) {
				session_write_close();
			}
			ignore_user_abort(true);
			fastcgi_finish_request();
			@set_time_limit(0);
			$db = DbConnector::get_instance()->get_db_link();
			try {
				$drain();
				error_log('Vault rotation: re-seal finished in the background for user ' . $user->key . '.');
			} catch (Throwable $e) {
				error_log('Vault rotation: background re-seal stopped for user ' . $user->key . ': ' . $e->getMessage()
					. ' Both key generations stay live; rotating again finishes it.');
			} finally {
				self::releaseDrainLock($db, (int)$user->key);
			}
		});
		return true;
	}

	/** drainAndRetire's body, under the member's drain lock. */
	private function drainAndRetireLocked(User $user, array $live_wrappings, VaultKey $old_key,
			int $old_generation, string $target_public_key, int $target_generation): void {
		try {
			foreach (VaultUnlock::resealCallbacks() as $callback) {
				call_user_func($callback, (int)$user->key, $old_key, $old_generation, $target_public_key, $target_generation);
			}
		} catch (Throwable $e) {
			error_log('Vault rotation: consumer re-seal incomplete for user ' . $user->key . ': ' . $e->getMessage());
			throw new VaultCeremonyException(
				'Key rotation could not finish re-securing all of your content, so nothing was retired - '
				. 'every unlocker you had still works. Run the rotation again to complete it.'
			);
		}

		foreach ($live_wrappings as $wrapping) {
			if ((int)$wrapping->get('uew_key_generation') === $old_generation) {
				$wrapping->soft_delete();
			}
		}
		// A window opened meanwhile with something that opens only the retired
		// key looks open and reads nothing that moved: it ends, and its device
		// asks to unlock again.
		VaultUnlock::lockHolding((int)$user->key, $old_key->publicKey());
	}

	/**
	 * Give the root vault the twins of what the account vault just got: the
	 * new code set's wrappings, and the phrase's when one was enrolled (or
	 * none, removing the root's). Runs inside the caller's transaction.
	 *
	 * @throws VaultClientCustodyException
	 */
	public function replaceRootTwins(User $user, ?array $code_set, array $root_unlockers, ?bool $with_passphrase = null): void {
		if ($code_set !== null) {
			VaultClientCustody::replaceRootRecovery((int)$user->key, $code_set,
				array_values((array)($root_unlockers['recovery'] ?? array())));
		}
		if ($with_passphrase !== null) {
			$phrase = $with_passphrase ? array_values((array)($root_unlockers['passphrase'] ?? array())) : array();
			if ($with_passphrase && !$phrase) {
				throw new VaultClientCustodyException('Your passphrase did not reach your vault. Reload the page and try again.');
			}
			VaultClientCustody::replaceRootPassphrase((int)$user->key, $phrase);
		}
	}

	/**
	 * Defense in depth: the (User, vault) pair must belong together. The logic
	 * shells load the caller's own vault, but nothing here re-checked it — so a
	 * bug that passed a mismatched pair would open user A's window with vault B's
	 * secret. Assert ownership at the ceremony boundary too.
	 */
	private function assertVaultOwnership(User $user, UserEncryptionVault $vault): void {
		if ((int)$vault->get('uev_usr_user_id') !== (int)$user->key) {
			throw new VaultCeremonyException('Vault does not belong to this user.');
		}
	}

	/**
	 * Unlock with a one-time recovery code, given the account half of its KEK
	 * (the browser derived it; the code never reaches here). Kill-switch
	 * semantics: a consumed code first ends EVERY open window everywhere, then
	 * opens one only for the current session; it stamps every vault so no
	 * browser-held vault reopens on its own after a reload
	 * (VaultClientResume), and it forgets the vault keys handed to linked
	 * devices. The code's root-vault twin is spent in the same statement and
	 * handed back for the browser to open the root with.
	 *
	 * @return array{regenerate_recommended:bool, root_wrapping:?array}
	 */
	public function unlockWithRecoveryKek(User $user, UserEncryptionVault $vault, string $kek, bool $open_window = true): array {
		$this->assertVaultOwnership($user, $vault);
		if ($kek === '') {
			throw new VaultCeremonyException('Enter a recovery code.');
		}
		if (strlen($kek) !== 32) {
			throw new VaultCeremonyException('That key is not in the expected form. Reload the page and try again.');
		}
		if ($open_window) {
			self::requireWindowStore(); // before the code is spent
		}

		$probe = $this->probeRecoveryKek($vault, $kek, 'Vault recovery unlock');
		$matched = $probe['wrapping'];
		$key = $probe['key'];

		$root_wrapping = $this->consumeRecoveryPair($user, $matched);

		// Kill-switch: end every window everywhere FIRST, then open one only for
		// this session. A stolen code evicts the thief's pre-existing windows.
		VaultUnlock::lockAll($user->key, VaultAudit::REASON_CREDENTIAL_EVENT, $key);
		UserEncryptionVault::stampRecovery((int)$user->key);
		require_once(PathHelper::getIncludePath('includes/VaultClientCustody.php'));
		VaultClientCustody::forgetDevices((int)$user->key);
		AppUnlock::forget((int)$user->key);
		// Opened with something the account holds: a DNS account recovery waiting on it stops.
		DnsRecovery::noteFactorProved((int)$user->key);
		if ($open_window) {
			try {
				VaultUnlock::arm($user->key, $key, UserEncryptionVault::SCOPE_USER, null, VaultAudit::VIA_RECOVERY);
			} catch (VaultStoreUnavailableException $e) {
				// Checked usable above, so a write failed since (tmpfs full). The
				// code is spent and the other windows are closed: say exactly that.
				error_log('Vault recovery: the code for user ' . $user->key . ' was used but no window opened: ' . $e->getMessage());
				throw new VaultCeremonyException('Your recovery code worked and has been used, but the vault could not be '
					. 'opened on this server: ' . $e->getMessage());
			}
		}

		$remaining = new MultiUserEncryptionWrapping([
			'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY, 'is_used' => false,
		]);

		return ['regenerate_recommended' => $remaining->count_all() < 3, 'root_wrapping' => $root_wrapping];
	}

	/** The unused recovery code of $vault that $kek opens, as probeWrappings() answers it. */
	private function probeRecoveryKek(UserEncryptionVault $vault, string $kek, string $log_label): array {
		$probe = $this->probeWrappings($vault, new MultiUserEncryptionWrapping([
			'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY, 'is_used' => false,
		]), function (string $salt) use ($kek) {
			return $kek;
		}, $log_label);
		if ($probe === null) {
			throw new VaultCeremonyException('Invalid or already-used recovery code.');
		}
		return $probe;
	}

	/**
	 * Confirm a signed-in person with a one-time recovery code, given the
	 * account half of its KEK (the browser derived it; the code never reaches
	 * here). The code is spent with its root twin, and that is all: no window
	 * opens, none is ended, and linked devices keep their keys. The caller
	 * records the confirmation and tells the account.
	 *
	 * The last unused code is refused, unspent: with every passkey lost it is
	 * what lets a new one open the vault. The unused codes are locked while they
	 * are counted, so two confirmations at once can't spend the last two.
	 *
	 * @return int how many unused codes are left
	 */
	public function confirmWithRecoveryKek(User $user, UserEncryptionVault $vault, string $kek): int {
		$this->assertVaultOwnership($user, $vault);
		if ($kek === '') {
			throw new VaultCeremonyException('Enter a recovery code.');
		}
		return DbConnector::transaction(function (PDO $db) use ($user, $vault, $kek): int {
			$db->prepare('SELECT uew_user_encryption_wrapping_id FROM uew_user_encryption_wrappings
				WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = ? AND uew_is_used = FALSE
				  AND uew_delete_time IS NULL ORDER BY uew_user_encryption_wrapping_id FOR UPDATE')
				->execute(array((int)$vault->key, UserEncryptionWrapping::TYPE_RECOVERY));
			if (self::codesLeft($user) <= 1) {
				throw new VaultCeremonyException(self::LAST_CODE_WORDS);
			}
			$probe = $this->probeRecoveryKek($vault, $kek, 'Recovery code confirmation');
			// Counted above were the codes of the key in use. One from before an
			// unfinished rotation is not among them, and may be the last its
			// owner has, so it opens the vault and confirms nothing.
			if (!self::confirms($probe['wrapping'], $vault)) {
				throw new VaultCeremonyException(self::OLDER_CODE_WORDS);
			}
			$this->consumeRecoveryPair($user, $probe['wrapping']);
			return self::codesLeft($user);
		});
	}

	/** Said to somebody whose one unused recovery code is asked for as a confirmation. */
	const LAST_CODE_WORDS = 'You have one vault recovery code left. It is kept for opening your vault, so it can\'t be used here.';

	/** Said to somebody who confirms with a code made before a key rotation that has not finished. */
	const OLDER_CODE_WORDS = 'This recovery code is from before your last key rotation, which has not finished. It is kept for opening your vault, so it can\'t be used here. '
		. 'Use one of your newer codes. This one was not used up.';

	/** Whether an unused code of $vault is one a page can confirm with: from a browser-made set, for the key in use. */
	private static function confirms(UserEncryptionWrapping $code, UserEncryptionVault $vault): bool {
		return (string)$code->get('uew_code_set') !== ''
			&& (int)$code->get('uew_key_generation') === (int)$vault->get('uev_key_generation');
	}

	/**
	 * How many unused recovery codes $user has for the vault's present key; all
	 * but the last of them confirm (confirmWithRecoveryKek()). 0 without an
	 * account vault or its root, and for codes the server made before the
	 * browser made them (UserEncryptionWrapping::hasCodeSet()), which a page
	 * has no way to derive a KEK from.
	 */
	public static function codesLeft(User $user): int {
		$vault = UserEncryptionVault::loadForUser((int)$user->key);
		if (!$vault || !UserEncryptionVault::loadForUser((int)$user->key, VaultScopes::ROOT_SCOPE)) {
			return 0;
		}
		$codes = 0;
		foreach (new MultiUserEncryptionWrapping([
			'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY, 'is_used' => false,
		]) as $code) {
			$codes += self::confirms($code, $vault) ? 1 : 0;
		}
		return $codes;
	}

	/**
	 * Unlock with the passphrase, given the account half of its KEK (the
	 * browser ran the slow derivation; the phrase never reaches here). Returns
	 * the opened key; the shell arms the window.
	 */
	public function unlockWithPassphrase(User $user, UserEncryptionVault $vault, string $kek): VaultKey {
		$this->assertVaultOwnership($user, $vault);
		if ($kek === '') {
			throw new VaultCeremonyException('Enter your passphrase.');
		}
		if (strlen($kek) !== 32) {
			throw new VaultCeremonyException('That key is not in the expected form. Reload the page and try again.');
		}

		$wrappings = new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE]);
		$wrappings->load();
		if ($wrappings->count() === 0) {
			throw new VaultCeremonyException('No bypass phrase is enrolled.');
		}

		$probe = $this->probeWrappings($vault, $wrappings, function (string $salt) use ($kek) {
			return $kek;
		}, 'Vault passphrase unlock');
		if ($probe === null) {
			throw new VaultCeremonyException('Incorrect passphrase.');
		}
		return $probe['key'];
	}

	/**
	 * Try a knowledge-factor unlocker against each candidate wrapping until one
	 * opens. $derive maps a wrapping's salt to the KEK (one derivation per
	 * distinct salt — the passphrase KDF is deliberately expensive). A
	 * malformed/unreadable salt skips that one wrapping instead of aborting
	 * the whole unlock — one bad row must not deny every other code. Unlike a
	 * failed open (the expected wrong-code case), a derivation failure means
	 * the ROW is damaged, so it is logged while the user still has working
	 * codes.
	 *
	 * @param iterable<UserEncryptionWrapping> $wrappings
	 * @return ?array{wrapping: UserEncryptionWrapping, key: VaultKey, wrappings: string[]} null when nothing opened
	 */
	private function probeWrappings(UserEncryptionVault $vault, iterable $wrappings, callable $derive,
			string $log_label, array $wrap_under = []): ?array {
		$keks = [];
		foreach ($wrappings as $wrapping) {
			$salt = (string)$wrapping->get('uew_salt');
			if ($salt === '') {
				$salt = (string)$vault->get('uev_salt'); // legacy row predating uew_salt
			}
			if (!array_key_exists($salt, $keks)) {
				try {
					$keks[$salt] = $derive($salt);
				} catch (Exception $e) {
					$keks[$salt] = null;
					error_log($log_label . ': skipping wrapping ' . (int)$wrapping->key
						. ' (vault ' . (int)$vault->key . ') - KEK derivation failed: ' . $e->getMessage());
				}
			}
			if ($keks[$salt] === null) {
				continue;
			}
			try {
				$opened = VaultUnlock::openKey((int)$vault->get('uev_usr_user_id'), $wrapping->unlocker($keks[$salt]),
					$wrap_under, (string)$vault->get('uev_scope'));
			} catch (VaultStoreUnavailableException $e) {
				// The key holder did not answer, or is held: not a wrong code, and
				// trying the next row would only say so as "invalid code".
				throw new VaultCeremonyException($e->getMessage());
			} catch (Exception $e) {
				continue; // wrong code / phrase for this row - try the next
			}
			return ['wrapping' => $wrapping, 'key' => $opened['key'], 'wrappings' => $opened['wrappings']];
		}
		return null;
	}

	/** The passkey answer this request gave as its unlocker, once checked: [hash, User, Passkey, PRF output]. Used once. */
	private ?array $proved = null;

	/**
	 * Check the passkey answer sent as `unlocker`, or take the check
	 * confirmWithUnlocker() already made of this very answer in this request.
	 * @return array{0: User, 1: Passkey, 2: string}
	 */
	private function derivationOf(array $credential): array {
		$json = json_encode($credential);
		$hash = hash('sha256', $json);
		$proved = $this->proved;
		$this->proved = null;
		if ($proved !== null && hash_equals($proved[0], $hash)) {
			return array($proved[1], $proved[2], $proved[3]);
		}
		self::assertNoSecondPrfOutput($credential);
		return (new PasskeyService())->verifyDerivation($json, 'vault-kek');
	}

	/**
	 * Whether the unlocker in this request is a passkey of $user's that just
	 * verified its person: the same proof a step-up takes, so a change that
	 * needs both the confirmation and the vault opened asks for one touch. The
	 * caller stamps the confirmation (SessionControl::stamp_second_factor()).
	 * The answer stays good for one openWithUnlocker() on this object and
	 * nothing else: its challenge is spent. A phrase or a code is not taken
	 * here, and false says only that a step-up is still owed.
	 */
	public function confirmWithUnlocker(User $user, $unlocker_input): bool {
		if (!is_array($unlocker_input) || !is_array($unlocker_input['credential'] ?? null)) {
			return false;
		}
		try {
			$found = $this->prove($unlocker_input['credential']);
		} catch (Exception $e) {
			return false;
		}
		if ((int)$found[0]->key !== (int)$user->key) {
			$this->proved = null;
			return false;
		}
		return true;
	}

	/** Check a passkey answer now and keep the result for the openWithUnlocker() that follows. */
	private function prove(array $credential): array {
		$found = $this->derivationOf($credential);
		$this->proved = array(hash('sha256', json_encode($credential)), $found[0], $found[1], $found[2]);
		return $found;
	}

	/**
	 * Make $passkey open the vault, in the open the presented unlocker makes:
	 * the row is reserved, the new KEK goes in the wrap list, and what comes
	 * back is stored. Runs inside enrol(). The window that results is this session's.
	 */
	public function addPasskey(User $user, UserEncryptionVault $vault, Passkey $passkey, string $prf_output, $unlocker_input): UserEncryptionWrapping {
		$wrapping = UserEncryptionWrapping::reserve((int)$vault->key, UserEncryptionWrapping::TYPE_PASSKEY,
			(int)$passkey->key, $passkey->get('pkc_label'), (int)$vault->get('uev_key_generation'));
		$opened = $this->openWithUnlocker($user, $vault, $unlocker_input, [$wrapping->wrapEntry($prf_output)]);
		$wrapping->storeWrapped($opened['wrappings'][0]);
		return $wrapping;
	}

	/**
	 * Run $work, which gives $user's account vault a new way in (a passkey, a
	 * phrase, new codes), while its key cannot change: a rotation that finished
	 * between reading the key's number and storing the unlocker would leave the
	 * unlocker on the retired key, opening nothing. $work gets the vault as it
	 * stands and returns what this returns. One transaction, so a refusal
	 * stores nothing. $then finishes the sentence for an unfinished rotation
	 * (unfinishedRotationMessage()).
	 *
	 * The passkey answer in $unlocker_input is checked first, outside the
	 * transaction, so taking the work back never gives its challenge back.
	 *
	 * @throws VaultCeremonyException with the message to show
	 */
	public function enrol(User $user, $unlocker_input, string $then, callable $work) {
		if (is_array($unlocker_input) && is_array($unlocker_input['credential'] ?? null)) {
			try {
				$this->prove($unlocker_input['credential']);
			} catch (Exception $e) {
				throw new VaultCeremonyException($e->getMessage());
			}
		}
		return VaultUnlock::holdUnlockers((int)$user->key, function () use ($user, $then, $work) {
			$vault = UserEncryptionVault::loadForUser((int)$user->key);
			if (!$vault) {
				throw new VaultCeremonyException('Set up your vault first.');
			}
			if (count(UserEncryptionWrapping::liveGenerations((int)$vault->key)) > 1) {
				throw new VaultCeremonyException(self::unfinishedRotationMessage((int)$user->key, $then));
			}
			return $work($vault);
		});
	}

	/**
	 * The shared enrolment step (specs/unseal_daemon.md B1): a wrapping is
	 * produced only in the request that presented a real unlocker, so every
	 * ceremony that adds an unlocker — another passkey, a bypass phrase, fresh
	 * recovery codes — takes one here, exactly as the unlock prompt would, and
	 * gets the new wrappings back from the same open. The window that results
	 * replaces the session's current one.
	 *
	 * $unlocker_input is what the browser sent under `unlocker`: one of
	 * ['credential' => WebAuthn PRF assertion from an enrolled passkey],
	 * ['passphrase_kek' => base64url] or ['code_kek' => base64url] — the
	 * account half of the phrase's or the code's KEK; the phrase and the code
	 * themselves never reach here. A recovery code used here is consumed with
	 * its root twin (it was one-time) but does not end the user's other
	 * windows — that kill-switch belongs to the unlock path, where a stolen
	 * code is the threat; here the caller already holds a signed-in,
	 * stepped-up session.
	 *
	 * @param array $wrap_under the new wrappings' entries (UserEncryptionWrapping::wrapEntry())
	 * @return array{key: VaultKey, wrappings: string[]}
	 * @throws VaultCeremonyException with the message to show
	 */
	public function openWithUnlocker(User $user, UserEncryptionVault $vault, $unlocker_input, array $wrap_under,
			string $via = VaultAudit::VIA_REENROLL): array {
		$this->assertVaultOwnership($user, $vault);
		if (!is_array($unlocker_input)) {
			throw new VaultCeremonyException('Confirm with your passkey, passphrase or a recovery code to continue.');
		}
		if (isset($unlocker_input['passphrase']) || isset($unlocker_input['code'])) {
			// An old page posting the phrase or the code itself. Refused without a
			// look: the server never takes either.
			throw new VaultCeremonyException('This page is out of date. Reload it and try again.');
		}
		self::requireWindowStore(); // before a recovery code is spent below

		if (isset($unlocker_input['credential']) && is_array($unlocker_input['credential'])) {
			try {
				[$derived_user, $passkey, $prf_output] = $this->derivationOf($unlocker_input['credential']);
			} catch (Exception $e) {
				throw new VaultCeremonyException($e->getMessage());
			}
			if ((int)$derived_user->key !== (int)$user->key) {
				throw new VaultCeremonyException('This passkey does not belong to your account.');
			}
			$candidates = new MultiUserEncryptionWrapping([
				'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSKEY, 'credential_id' => $passkey->key,
			]);
			$candidates->load();
			if ($candidates->count() === 0) {
				throw new VaultCeremonyException('This passkey does not unlock your vault - confirm with one that does.');
			}
			$probe = $this->probeWrappings($vault, $candidates, function (string $salt) use ($prf_output) {
				return $prf_output;
			}, 'Vault enrolment', $wrap_under);
			if ($probe === null) {
				throw new VaultCeremonyException('Could not unlock your vault with this passkey.');
			}
		} elseif (isset($unlocker_input['passphrase_kek'])) {
			$kek = self::decodeKek($unlocker_input['passphrase_kek']);
			if ($kek === '') {
				throw new VaultCeremonyException('Enter your passphrase.');
			}
			$candidates = new MultiUserEncryptionWrapping(['vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_PASSPHRASE]);
			$candidates->load();
			if ($candidates->count() === 0) {
				throw new VaultCeremonyException('No passphrase is enrolled.');
			}
			$probe = $this->probeWrappings($vault, $candidates, function (string $salt) use ($kek) {
				return $kek;
			}, 'Vault enrolment', $wrap_under);
			if ($probe === null) {
				throw new VaultCeremonyException('Incorrect passphrase.');
			}
		} elseif (isset($unlocker_input['code_kek'])) {
			$kek = self::decodeKek($unlocker_input['code_kek']);
			if ($kek === '') {
				throw new VaultCeremonyException('Enter a recovery code.');
			}
			$candidates = new MultiUserEncryptionWrapping([
				'vault_id' => $vault->key, 'unlocker_type' => UserEncryptionWrapping::TYPE_RECOVERY, 'is_used' => false,
			]);
			$candidates->load();
			$probe = $this->probeWrappings($vault, $candidates, function (string $salt) use ($kek) {
				return $kek;
			}, 'Vault enrolment', $wrap_under);
			if ($probe === null) {
				throw new VaultCeremonyException('Invalid or already-used recovery code.');
			}
			$this->consumeRecoveryPair($user, $probe['wrapping']);
		} else {
			throw new VaultCeremonyException('Confirm with your passkey, passphrase or a recovery code to continue.');
		}

		self::armAfterCommit($user, $probe['key'], $via);
		return ['key' => $probe['key'], 'wrappings' => $probe['wrappings']];
	}

	/**
	 * Refuse a ceremony that will open a window, before it spends or writes
	 * anything, when this host's window store refuses (VaultUnlock::assertStoreUsable()).
	 */
	private static function requireWindowStore(): void {
		try {
			VaultUnlock::assertStoreUsable();
		} catch (VaultStoreUnavailableException $e) {
			throw new VaultCeremonyException($e->getMessage());
		}
	}

	/**
	 * Open the window after a ceremony's work is saved. The store was usable a
	 * moment ago (requireWindowStore()); if a write fails now the ceremony still
	 * stands, so it is reported in the log and the person unlocks again later,
	 * rather than told that saved work failed.
	 */
	private static function armAfterCommit(User $user, VaultKey $key, string $via): void {
		try {
			VaultUnlock::arm((int)$user->key, $key, UserEncryptionVault::SCOPE_USER, null, $via);
		} catch (VaultStoreUnavailableException $e) {
			error_log('VaultCeremonies: ' . $via . ' for user ' . $user->key . ' is saved but no window opened: ' . $e->getMessage());
		}
	}

	/**
	 * A code from a browser-made set also wraps the root vault
	 * (specs/one_vault_experience.md § R6): its twin there carries the same
	 * set id and index. Both are spent in ONE transaction, so no failure can
	 * spend one half only (review B5). Returns the root twin — {id,
	 * wrapped_secret_key, salt} — for the browser to open the root with, or
	 * null for a code with no twin (a set made before the root vault existed).
	 */
	private function consumeRecoveryPair(User $user, UserEncryptionWrapping $matched): ?array {
		$db = DbConnector::get_instance()->get_db_link();
		$owns_tx = !$db->inTransaction();
		if ($owns_tx) {
			$db->beginTransaction();
		}
		try {
			$this->consumeRecoveryCode($matched);
			$twin = null;
			$set = (string)$matched->get('uew_code_set');
			if ($set !== '') {
				$root = UserEncryptionVault::loadForUser((int)$user->key, VaultScopes::ROOT_SCOPE);
				if ($root) {
					$q = $db->prepare('SELECT uew_user_encryption_wrapping_id, uew_wrapped_secret_key, uew_salt
						FROM uew_user_encryption_wrappings
						WHERE uew_uev_user_encryption_vault_id = ? AND uew_unlocker_type = ?
						  AND uew_code_set = ? AND uew_code_index = ? AND uew_delete_time IS NULL');
					$q->execute(array((int)$root->key, UserEncryptionWrapping::TYPE_RECOVERY, $set,
						(int)$matched->get('uew_code_index')));
					$row = $q->fetch(PDO::FETCH_ASSOC);
					if ($row) {
						$db->prepare('UPDATE uew_user_encryption_wrappings SET uew_is_used = true, uew_used_time = ?
							WHERE uew_user_encryption_wrapping_id = ?')
							->execute(array(gmdate('Y-m-d H:i:s'), (int)$row['uew_user_encryption_wrapping_id']));
						$twin = array(
							'id'                 => (int)$row['uew_user_encryption_wrapping_id'],
							'wrapped_secret_key' => (string)$row['uew_wrapped_secret_key'],
							'salt'               => (string)($row['uew_salt'] ?: $root->get('uev_salt')),
						);
					}
				}
			}
			if ($owns_tx) {
				$db->commit();
			}
			return $twin;
		} catch (Throwable $e) {
			if ($owns_tx && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Consume a recovery code ATOMICALLY. A load-then-save races: two
	 * concurrent requests presenting the same code both load it as
	 * is_used=false, both open, and both mark it used — double-unlocking from
	 * a single code. A conditional UPDATE guarded on is_used=false lets exactly
	 * one request win; a rowCount of 0 means another request already consumed
	 * it, which is an already-used code.
	 */
	private function consumeRecoveryCode(UserEncryptionWrapping $matched): void {
		$db = DbConnector::get_instance()->get_db_link();
		$consume = $db->prepare(
			'UPDATE ' . UserEncryptionWrapping::$tablename . '
			 SET uew_is_used = true, uew_used_time = :used_time
			 WHERE ' . UserEncryptionWrapping::$pkey_column . ' = :id AND uew_is_used = false');
		$consume->execute([':used_time' => gmdate('Y-m-d H:i:s'), ':id' => (int)$matched->key]);
		if ($consume->rowCount() !== 1) {
			throw new VaultCeremonyException('Invalid or already-used recovery code.');
		}
	}

	/**
	 * A passkey assertion posted here carries the account half of its PRF
	 * output only. A unified unlock also asks the passkey for the root vault's
	 * secret (the second output), which the browser keeps; one that reached
	 * the server would hand it the key to end-to-end content, so it is refused
	 * outright rather than ignored (specs/one_vault_experience.md § R1).
	 *
	 * @throws VaultCeremonyException
	 */
	public static function assertNoSecondPrfOutput(array $credential): void {
		$results = $credential['clientExtensionResults']['prf']['results'] ?? null;
		if (is_array($results) && array_key_exists('second', $results)) {
			throw new VaultCeremonyException('This unlock carried a key that must stay in your browser, so it was refused. Reload the page and try again.');
		}
	}

	/**
	 * The key file for a vault as it stands now: the security page's on-demand
	 * download. Nothing in it is secret, so it is built fresh on every request
	 * and always matches the current key and unlockers.
	 */
	public static function keyFile(UserEncryptionVault $vault): array {
		return self::buildKeyFile((int)$vault->key, (string)$vault->get('uev_public_key'), (string)$vault->get('uev_salt'));
	}

	/** The backup payload setup and rotation hand the client to download. */
	private static function buildKeyFile(int $vault_id, string $public_key, string $salt): array {
		$wrappings = new MultiUserEncryptionWrapping(['vault_id' => $vault_id]);
		$wrappings->load();
		$rows = [];
		foreach ($wrappings as $w) {
			// A phone's row opens with nothing a person could type beside this file.
			if ($w->get('uew_unlocker_type') === UserEncryptionWrapping::TYPE_APP) {
				continue;
			}
			$rows[] = [
				'id'             => (int)$w->key,
				'unlocker_type'  => $w->get('uew_unlocker_type'),
				'wrapped_secret' => $w->get('uew_wrapped_secret_key'),
				'salt'           => $w->get('uew_salt'),
				'key_generation' => (int)$w->get('uew_key_generation'),
			];
		}
		// A code or the phrase opens a wrapping here only with the root vault's
		// salt, which keys the browser's derivations (VaultUnlockerKdf): the file
		// names it and the derivation, so a code plus this file is enough.
		$vault = new UserEncryptionVault($vault_id, TRUE);
		$root = UserEncryptionVault::loadForUser((int)$vault->get('uev_usr_user_id'), VaultScopes::ROOT_SCOPE);
		return [
			'vault_id'   => $vault_id,
			'public_key' => $public_key,
			'salt'       => $salt,
			'code_kdf'   => $root ? [
				'recovery'   => 'HKDF-SHA256(ikm = normalized code, salt = code_salt, info = ' . VaultUnlockerKdf::RECOVERY_ACCOUNT_INFO . ')',
				'passphrase' => 'HKDF-SHA256(ikm = Argon2id(phrase, code_salt), info = ' . VaultUnlockerKdf::PASSPHRASE_ACCOUNT_INFO . ')',
				'code_salt'  => (string)$root->get('uev_salt'),
			] : null,
			'wrappings'  => $rows,
		];
	}
}
?>
