<?php
/**
 * PasskeyService - the single owner of every WebAuthn ceremony on the platform.
 *
 * Wraps web-auth/webauthn-lib (pure-PHP, pinned per docs/passkeys.md) so
 * consumers never touch the library directly. The ceremonies:
 *
 *   - register / verifyRegistration  - enroll a credential on a signed-in,
 *     step-up-verified session.
 *   - authenticate / verifyAuthentication - passwordless sign-in.
 *   - stepup / verifyStepUp - re-confirm before a sensitive action.
 *   - secondFactor / verifySecondFactor - the passkey beside a password at
 *     sign-in, the one place a touch alone is taken, from a key that can give
 *     no more (Passkey::touch_only()). appSetup / verifyAppSetup is the same
 *     touch with the password, for setting up an authenticator app.
 *   - derive / verifyDerivation - the WebAuthn PRF extension, producing a
 *     stable 32-byte secret per (credential, context) that the server never
 *     holds at rest.
 *
 * Challenges are single-use and scoped to the browser-session id, expiring
 * after CHALLENGE_TTL_SECONDS. They live in pks_passkey_ceremonies (not
 * $_SESSION: browser-session API requests release the session lock before
 * dispatch, so $_SESSION writes made inside an action are discarded - see
 * ApiAuth::authenticateBrowserSession). The step-up marker lives there too,
 * for the same reason. RP ID/origin come from the site's own domain
 * (LibraryFunctions::get_absolute_url()) - no separate setting.
 *
 * @version 1.32 - what an authenticator showed it can do is also kept where nobody is signed in (AppUnlock)
 * @version 1.31 - an account holds at most MAX_PASSKEYS, and never loses its only way in; a touch alone on an account with
 *   an authenticator app still owes the code (owesCode()); a person's own list says how each passkey is reached;
 *   ceremony rows are kept by the session's fingerprint, never its id
 * @version 1.30 - refuseTouchAlone(): the one refusal of a bare touch, for a sign-in and for a password reset; a sign-in
 *   may be refused before its session opens (verifyAuthentication($refuse)); removals run one at a time per account; a
 *   challenge is taken by one request only; the site's address is compared in lower case; a confirmation given at
 *   sign-in follows the session to its new id (carryStepUp())
 * @version 1.29 - getRegistrationOptions() can ask the creation for the root vault's secret too, which the browser keeps
 * @version 1.28 - a passkey whose address was not recorded gets it when it answers here; getStepUpOptions() can ask for one passkey
 * @version 1.27 - a vault secret made at creation without verifying the person is dropped
 * @version 1.26 - adminRevoke() may be called from the server, by no signed-in administrator
 * @version 1.25 - an account whose email address is not confirmed yet adds no passkey (User::confirm_email_first())
 * @version 1.24 - a step-up marker names the account whose passkey answered
 * @version 1.23 - passwordless sign-in takes no touch alone for an account that has a password
 * @version 1.22 - password sign-in has a ceremony of its own (getSecondFactorOptions(), verifySecondFactor()) that takes a
 *                touch from a key that can give no more and marks no step-up for it; the same touch with the password
 *                proves the set-up of an authenticator app (verifyAppSetup(), appSetupProven()); answerWasVerified()
 * @version 1.21 - verifyAuthentication() asks the account checks every sign-in door shares before a session opens, so an
 *                unactivated account is refused; verifyAccount() is the same checks for a door that opens none
 * @version 1.20 - rename() cuts a label to what its column holds
 * @version 1.19 - a passkey that answers tells DnsRecovery (it stops a waiting recovery and lifts a finished one's brake);
 *                a new passkey ends the sign-in waiver a recovery left
 * @version 1.18 - verifiedCredentialId(): which passkey a sign-in verified, from its own row
 * @version 1.17 - Android apps listed in passkey_android_apps sign in: their android:apk-key-hash origins are allowed,
 *                 an app's ceremony is keyed by a one-time token (useCeremonyToken()), and verifySignInAssertion()
 *                 checks a sign-in passkey without opening a website session
 * @version 1.16 - sign-in options for a name with no passkey list made-up credential ids (decoyCredentialIds()), so the
 *                 answer does not say whether the name has an account; verifyAuthentication() reads the account's address list
 * @version 1.15 - getSigningOptions()/verifySigning(): a passkey signs a caller's statement (Joinery Sign)
 * @version 1.14 - a passkey records the domain it was made for (pkc_rp_id); listCredentials() lists those of other domains too
 * @version 1.13 - verifyStepUp() requires user verification, as its options already ask
 * @version 1.12 - ceremony challenges, step-up markers and the sign counter save as the server's own writes (no owner; sign-in has no session user)
 * @version 1.11 - getDerivationOptions() can ask the same touch for a second secret (the root vault's)
 * @version 1.10
 * @changelog 1.10 - One pending challenge PER PURPOSE per session, not one per
 *   session: a vault enrolment presents two assertions in one request (the new
 *   passkey's derivation and a fresh tap of an enrolled unlocker,
 *   specs/unseal_daemon.md B1), so both ceremonies must be in flight at once.
 *   getDerivationOptions()/verifyDerivation() take an optional tag that keeps
 *   two same-context derivations apart. The vault eval at registration asks
 *   only that a vault exists; activation itself needs the unlocker.
 * @changelog 1.9 - Registration evaluates the vault PRF context in the same
 *   creation ceremony when the enroller's unlock window is open, so a capable
 *   authenticator's credential can be vault-activated with no second prompt;
 *   verifyRegistration() returns [Passkey, ?prf_output_b64url].
 * @changelog 1.8 - The vendor autoloader loads at file scope: the counter
 *   checker implements a vendor interface at declaration time, so a lean
 *   request (the pre-auth 2FA passkey actions) fataled before the
 *   constructor's require ever ran.
 * @changelog 1.7 - A missing PRF output stamps pkc_prf_failed_time only when
 *   the signed authenticator data carries no PRF/hmac-secret evaluation —
 *   clientExtensionResults are browser-assembled and unsigned, so a stripped
 *   result must not mark a provably-evaluating credential incapable.
 * @changelog 1.6 - Registration always requests PRF and credProps, and records
 *   discoverability/attachment, so a credential's vault capability is known at
 *   enrollment (Passkey::vault_capability()). getDerivationOptions() takes an
 *   optional credential filter so a ceremony can be scoped to one passkey.
 * @changelog 1.5 - Diagnostics: getDiagnosticOptions()/verifyDiagnostic() mint a
 *   parameterized assertion ceremony (UV / PRF / credential subset) for the
 *   superadmin passkey lab; grants nothing on success.
 */

// At file scope, not in the constructor: PasskeyFlaggingCounterChecker below
// implements a vendor interface, so the vendor autoloader must be registered
// the moment this file loads. Leaving it to the constructor made the class
// declaration depend on whether anything EARLIER in the request happened to
// load composer — true on a busy deployment, false on a lean one, where the
// 2FA passkey actions then fatal with "CounterChecker not found".
require_once(PathHelper::getComposerAutoloadPath());

use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use Webauthn\AuthenticationExtensions\CredentialPropertiesInputExtension;
use Webauthn\AuthenticationExtensions\PseudoRandomFunctionInputExtensionBuilder;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Counter\CounterChecker;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;

class PasskeyRevocationVetoException extends Exception {}

/**
 * Sign-count regression is flagged, never fatal - synced passkeys (iCloud
 * Keychain, Google Password Manager) legitimately report 0 on every use.
 */
class PasskeyFlaggingCounterChecker implements CounterChecker {
	public function check(CredentialRecord $credentialRecord, int $currentCounter): void {
		$stored = $credentialRecord->counter;
		if ($currentCounter === 0 && $stored === 0) {
			return;
		}
		if ($currentCounter <= $stored) {
			error_log('[PasskeyService] sign-count regression for credential '
				. Base64UrlSafe::encodeUnpadded($credentialRecord->publicKeyCredentialId)
				. ': stored=' . $stored . ' new=' . $currentCounter);
		}
	}
}

class PasskeyService {

	// 5 minutes, matching the WebAuthn-recommended ceremony timeout: the
	// cross-device flow (QR code + phone) and first-time dialog reading
	// routinely exceed a 2-minute window.
	const CHALLENGE_TTL_SECONDS = 300;
	/** The most passkeys an account can hold: a browser refuses to be asked for a list of more than 64. */
	const MAX_PASSKEYS = 50;
	/** Names a network may ask the passkeys of in 15 minutes (mayAskByName()). */
	const NAMES_ASKED = 40;
	const STEPUP_MARKER_TTL_SECONDS = 3600;

	/** The row that proves the set-up of an authenticator app (appSetupProven()). Never 'stepup', which opens
	 *  every sensitive action of its account (SessionControl::has_recent_second_factor()). */
	const APP_SETUP_KIND = 'app_setup';
	const APP_SETUP_SECONDS = 900;

	/** The row that makes a sign-in's next ceremony require verification, for as long as a sign-in waits for its factor. */
	const MUST_VERIFY_KIND = 'must_verify';
	const MUST_VERIFY_SECONDS = 600;

	/** What a page says when a key that can verify its person did not, and is asked again. */
	const VERIFY_AGAIN = 'That passkey did not check that it is you. Try again with its PIN, fingerprint or face.';

	/** @var string the passkey the last sign-in verified (verifiedCredentialId()) */
	private $verified_credential_id = '';

	/** @var bool whether that passkey verified its person in that answer (answerWasVerified()) */
	private $answer_verified = false;

	/** @var bool whether that passkey can only be touched (Passkey::touch_only()) */
	private $answered_by_touch_only = false;

	/**
	 * PRF contexts a consumer may request: one per registered vault scope, so a
	 * KEK derived for one scope can never unwrap another's key (docs/passkeys.md).
	 *
	 * Computed from VaultScopes rather than listed, because the context is
	 * derived from the scope name — a scope declared in a plugin's plugin.json
	 * is derivable here the moment the plugin is active, and cannot be spelled
	 * in a way that collides with another scope's.
	 */
	public static function allowedPrfContexts(): array {
		require_once(PathHelper::getIncludePath('includes/VaultScopes.php'));
		return VaultScopes::prfContexts();
	}

	/** @var callable[] */
	private static $pre_revoke_callbacks = array();

	/** @var callable[] */
	private static $post_revoke_callbacks = array();

	private $serializer;
	private $rp_id;
	private $rp_name;
	private $origin;
	private $creation_ceremony;
	private $request_ceremony;
	/** @var bool see owesCode() */
	private $owes_code = false;

	/** Set by useCeremonyToken(): ceremony state is keyed by this instead of the browser session. */
	private $ceremony_key = null;

	public function __construct() {
		require_once(PathHelper::getIncludePath('data/passkey_credentials_class.php'));
		require_once(PathHelper::getIncludePath('data/passkey_ceremonies_class.php'));
		require_once(PathHelper::getIncludePath('data/users_class.php'));

		$settings = Globalvars::get_instance();
		// Lower case, as every browser sends it: the library compares it letter by letter.
		$this->origin = strtolower(LibraryFunctions::get_absolute_url());
		$this->rp_id = parse_url($this->origin, PHP_URL_HOST);
		$this->rp_name = $settings->get_setting('site_name') ?: 'Joinery';

		$attestation_support_manager = new AttestationStatementSupportManager([
			new NoneAttestationStatementSupport(),
		]);
		$this->serializer = (new WebauthnSerializerFactory($attestation_support_manager))->create();

		$factory = new CeremonyStepManagerFactory();
		$factory->setCounterChecker(new PasskeyFlaggingCounterChecker());
		// The site itself, and every Android app the site vouches for in
		// /.well-known/assetlinks.json: the same list (androidApps()).
		$factory->setAllowedOrigins(array_merge([$this->origin], self::androidOrigins()));
		$this->creation_ceremony = $factory->creationCeremony();
		$this->request_ceremony = $factory->requestCeremony();
	}

	// ========================================================================
	// Enrollment
	// ========================================================================

	public function getRegistrationOptions(User $user, ?string $second_context = null): array {
		$this->_assertMayRegister($user);
		$existing = new MultiPasskey(['user_id' => $user->key]);
		$existing->load();
		$exclude = [];
		foreach ($existing as $passkey) {
			$exclude[] = $this->_descriptor($passkey);
		}

		// Both extensions, unconditionally, on every enrollment.
		//
		// PRF can only be enabled at creation time and is inert on an
		// authenticator that lacks it, so asking always costs nothing — and it
		// is what makes pkc_prf_capable = false mean one thing forever. Were the
		// request caller-controlled, "did not report PRF" and "was never asked"
		// would be the same stored value, and a caller that forgot the flag
		// would mint credentials that look incapable and are not.
		//
		// credProps reports whether a discoverable (resident) credential was
		// actually created. A CTAP1 fallback cannot make one, so that answer is
		// half the evidence behind Passkey::vault_capability().
		//
		// When the enroller holds an account vault, the PRF request also
		// carries the vault context as an eval input: an authenticator that
		// evaluates at creation returns the derived secret in this same
		// ceremony, and the credential can be activated for the vault without
		// a second prompt. Authenticators that only *enable* PRF at creation
		// (most security keys) ignore the inputs, and the page runs the separate
		// activation ceremony. The output alone opens nothing: activating takes an
		// unlocker the vault already has, in the same request, so an enrollment
		// by a session thief still mints a sign-in-only credential.
		$prf_extension = PseudoRandomFunctionInputExtensionBuilder::create();
		if ($this->_vaultEvalEligible($user)) {
			// $second_context: the root vault's secret from the same touch, kept
			// by the browser as at an unlock (getDerivationOptions()).
			if ($second_context !== null && !in_array($second_context, self::allowedPrfContexts(), true)) {
				throw new PasskeyException('Unknown passkey secret context: ' . $second_context);
			}
			$prf_extension = $prf_extension->withInputs($this->_prfSalt('vault-kek'),
				$second_context !== null ? $this->_prfSalt($second_context) : null);
		}
		$extensions = AuthenticationExtensions::create([
			$prf_extension->build(),
			CredentialPropertiesInputExtension::enable(),
		]);

		$challenge = random_bytes(32);
		$options = PublicKeyCredentialCreationOptions::create(
			PublicKeyCredentialRpEntity::create($this->rp_name, $this->rp_id),
			PublicKeyCredentialUserEntity::create($this->_userName($user), (string)$user->key, $this->_displayName($user)),
			$challenge,
			$this->_pubKeyCredParams(),
			$this->_authenticatorSelection(),
			PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
			$exclude,
			null,
			$extensions
		);

		$this->_stashChallenge('register:' . $user->key, $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/** A passkey signs in on its own and outlives a password reset, so the account's email address is confirmed first. */
	private function _assertMayRegister(User $user): void {
		if (count(new MultiPasskey(['user_id' => $user->key])) >= self::MAX_PASSKEYS) {
			throw new PasskeyException('This account has ' . self::MAX_PASSKEYS . ' passkeys, the most it can have. Remove one you no longer use, then add this one.');
		}
		$confirm_first = $user->confirm_email_first();
		if ($confirm_first !== null) {
			throw new PasskeyException($confirm_first);
		}
	}

	/**
	 * Returns [Passkey $passkey, ?string $prf_output_b64url]. The PRF output is
	 * non-null only when registration offered the vault eval input, the
	 * authenticator evaluated it at creation, and it verified its person while
	 * doing so — the caller may use it to activate the credential for the vault
	 * in the same ceremony. A key holds one secret for a verified person and
	 * another for a bare touch; vault unlock always verifies, so a wrapping
	 * under the second would count as an unlocker and never open anything. Like every clientExtensionResults value it is
	 * browser-assembled and unsigned; that is the same trust model as
	 * verifyDerivation(), and wrapping with it grants nothing the enrolling
	 * session (open window, recent step-up) could not already do.
	 */
	public function verifyRegistration(string $client_response_json, string $label): array {
		$session = SessionControl::get_instance();
		$user_id = $session->get_user_id();
		if (!$user_id) {
			throw new PasskeyException('You must be signed in to add a passkey.');
		}
		$user = new User($user_id, TRUE);
		$this->_assertMayRegister($user);

		$challenge = $this->_consumeChallenge('register:' . $user->key);

		$data = json_decode($client_response_json, true);
		if (!is_array($data)) {
			throw new PasskeyException('Invalid passkey response.');
		}
		$prf_reported = !empty($data['clientExtensionResults']['prf']['enabled']);

		// An evaluated result at creation is stronger evidence than the
		// enabled flag, and the caller can activate the credential with it.
		$prf_output_b64url = null;
		$creation_result = $data['clientExtensionResults']['prf']['results']['first'] ?? null;
		if (is_string($creation_result) && $creation_result !== '') {
			$prf_output_b64url = $creation_result;
			$prf_reported = true;
		}

		// The other two capability signals, both absent-tolerant: a client that
		// reports neither yields nulls, which leave the credential `unknown`
		// (Passkey::vault_capability()). Never inferred — an unreported signal
		// is not a negative one.
		$discoverable = null;
		if (isset($data['clientExtensionResults']['credProps']['rk'])) {
			$discoverable = (bool)$data['clientExtensionResults']['credProps']['rk'];
		}
		$attachment = null;
		if (isset($data['authenticatorAttachment'])
			&& in_array($data['authenticatorAttachment'], ['platform', 'cross-platform'], true)) {
			$attachment = (string)$data['authenticatorAttachment'];
		}

		$pk_credential = $this->serializer->deserialize($client_response_json, PublicKeyCredential::class, 'json');
		if (!$pk_credential->response instanceof AuthenticatorAttestationResponse) {
			throw new PasskeyException('Expected a passkey registration response.');
		}

		$options = PublicKeyCredentialCreationOptions::create(
			PublicKeyCredentialRpEntity::create($this->rp_name, $this->rp_id),
			PublicKeyCredentialUserEntity::create($this->_userName($user), (string)$user->key, $this->_displayName($user)),
			$challenge,
			$this->_pubKeyCredParams(),
			null,
			PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE
		);

		$validator = AuthenticatorAttestationResponseValidator::create($this->creation_ceremony);
		$credential_record = $validator->check($pk_credential->response, $options, $this->_host());

		$passkey = new Passkey(NULL);
		$passkey->set('pkc_usr_user_id', $user->key);
		$passkey->set('pkc_credential_id', Base64UrlSafe::encodeUnpadded($credential_record->publicKeyCredentialId));
		// The domain it was made for: after a domain move it no longer counts.
		$passkey->set('pkc_rp_id', strtolower((string)$this->rp_id));
		$passkey->set('pkc_source_json', $this->serializer->serialize($credential_record, 'json'));
		$passkey->set('pkc_sign_count', $credential_record->counter);
		$passkey->set('pkc_transports', json_encode($credential_record->transports));
		$passkey->set('pkc_aaguid', (string)$credential_record->aaguid);
		$passkey->set('pkc_prf_capable', $prf_reported);
		if ($passkey->uv_never_performed()) {
			$prf_output_b64url = null;
		}
		if ($discoverable !== null) {
			$passkey->set('pkc_discoverable', $discoverable);
		}
		if ($attachment !== null) {
			$passkey->set('pkc_attachment', $attachment);
		}
		$passkey->set('pkc_label', trim($label) !== '' ? self::label_that_fits(trim($label)) : 'Passkey');
		try {
			$passkey->save();
		} catch (Exception $e) {
			throw new PasskeyException('This passkey could not be saved. It may already be registered.');
		}
		// A factor newer than a DNS account recovery: sign-in asks for a factor again.
		DnsRecovery::factorEnrolled((int)$user->key);
		return [$passkey, $prf_output_b64url];
	}

	/**
	 * A passkey as an options list names it. With $say_how, how it is reached
	 * (Passkey::reached_by()), so the browser asks for the right kind of thing.
	 * The list for a name typed at sign-in leaves that out: it would tell a
	 * real passkey from a made-up one (decoyCredentialIds()).
	 */
	private function _descriptor(Passkey $passkey, bool $say_how = true): PublicKeyCredentialDescriptor {
		return PublicKeyCredentialDescriptor::create(
			PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
			Base64UrlSafe::decodeNoPadding($passkey->get('pkc_credential_id')),
			$say_how ? $passkey->reached_by() : []
		);
	}

	/** Whether registration should carry the vault eval input: the enroller
	 *  holds a user-scope vault. The PRF output a creation evaluates lets
	 *  passkey_register_verify activate the credential for that vault when the
	 *  request also presents an unlocker (specs/unseal_daemon.md B1); without
	 *  one the output is simply discarded, so the eval costs nothing to ask for. */
	private function _vaultEvalEligible(User $user): bool {
		try {
			return UserEncryptionVault::loadForUser((int)$user->key) !== null;
		} catch (\Throwable $e) {
			return false;
		}
	}

	// ========================================================================
	// Authentication (sign-in)
	// ========================================================================

	/**
	 * $email is what the person typed: an email or a username.
	 * $user_verification is 'preferred' for the website; an app asks 'required',
	 * so its passkey stands as the second factor (specs/app_passkey_sign_in.md).
	 */
	public function getAuthenticationOptions(?string $email = null, string $user_verification = 'preferred'): array {
		$allow = [];
		if ($email) {
			$user = User::GetByLogin($email);
			if ($user && $user->key) {
				$creds = new MultiPasskey(['user_id' => $user->key]);
				$creds->load();
				foreach ($creds as $passkey) {
					$allow[] = $this->_descriptor($passkey, false);
				}
			}
			// No account, or one with no passkey: the list a stranger gets is
			// made up, and the same every time for that name, so the answer
			// never says whether the name has an account or a passkey.
			if (!$allow) {
				foreach (self::decoyCredentialIds($email) as $raw_id) {
					$allow[] = PublicKeyCredentialDescriptor::create(
						PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, $raw_id);
				}
			}
		}

		$challenge = random_bytes(32);
		if ($this->_mustVerify('authenticate')) {
			$user_verification = 'required';
		}
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, $user_verification, 120000);
		$this->_stashChallenge('authenticate', $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/**
	 * Whether this network may ask for the passkeys of one more typed name
	 * (getAuthenticationOptions()), and count that it did. The good answers
	 * count too: a run of names is somebody looking for accounts. Every page
	 * that takes a name asks this first; no name typed is nothing to count.
	 */
	public static function mayAskByName(string $name): bool {
		if ($name === '') {
			return true;
		}
		if (!RequestLogger::check_attempt_limit('passkey_name', self::NAMES_ASKED, 900)) {
			return false;
		}
		RequestLogger::log('passkey_name', 'options', true);
		return true;
	}

	/**
	 * Credential ids for a name that has no passkey to list: one, sometimes
	 * two or three, of the lengths real authenticators use, worked out from the name
	 * with a key only this site holds (SecretBox::purposeKey()). The same name
	 * gets the same ids on every ask, and no authenticator holds them, so
	 * nothing can ever be signed with one. A site with no key yet lists none.
	 *
	 * @return string[] raw credential ids
	 */
	public static function decoyCredentialIds(string $login): array {
		$key = SecretBox::purposeKey('passkey-decoy-credentials');
		if ($key === null) {
			return array();
		}
		$name = strtolower(trim($login));
		$seed = hash_hmac('sha256', 'shape|' . $name, $key, true);
		$count = ord($seed[0]) < 180 ? 1 : (ord($seed[0]) < 235 ? 2 : 3);
		$ids = array();
		for ($i = 0; $i < $count; $i++) {
			$pick = ord($seed[1 + $i]);
			$length = $pick < 200 ? 32 : ($pick < 220 ? 16 : ($pick < 235 ? 20 : ($pick < 247 ? 48 : 64)));
			$bytes = hash_hmac('sha512', 'id|' . $i . '|' . $name, $key, true);
			$ids[] = substr($bytes, 0, $length);
		}
		return $ids;
	}

	/**
	 * The passkey half of a sign-in: the challenge this ceremony was given,
	 * a live passkey, a valid signature from an allowed origin. Returns the
	 * passkey's account and opens no session; the caller decides what the
	 * account may do (the website: verifyAuthentication(); an app:
	 * ApiAuth::attemptPasskeyLogin()).
	 */
	public function verifySignInAssertion(string $client_response_json, string $user_verification = 'preferred'): User {
		$challenge = $this->_consumeChallenge('authenticate');
		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);

		$this->_checkAssertion($pk_credential, $passkey, $challenge, $user_verification);
		$this->verified_credential_id = (string)$passkey->get('pkc_credential_id');
		$this->answer_verified = $this->_answerVerified($pk_credential);
		$this->answered_by_touch_only = $passkey->touch_only();

		$user = new User((int)$passkey->get('pkc_usr_user_id'), TRUE);
		if (!$user || !$user->key) {
			throw new PasskeyException('The account for this passkey no longer exists.');
		}
		return $user;
	}

	/**
	 * The stored id (base64url pkc_credential_id) of the passkey the last
	 * sign-in on this object verified, or '' before one. The passkey's own
	 * row, never the id the browser sent beside its answer.
	 */
	public function verifiedCredentialId(): string {
		return $this->verified_credential_id;
	}

	/**
	 * Whether the passkey the last sign-in on this object verified also
	 * verified its person (a PIN, a fingerprint, a face), and was not only
	 * touched. False before one.
	 */
	public function answerWasVerified(): bool {
		return $this->answer_verified;
	}

	/**
	 * Refuse the last sign-in answer on this object if it was only a touch: a
	 * touch says that somebody holds the key, not who. A key that can give no
	 * more is told $instead; any other is asked again, and that next ceremony
	 * requires its PIN, fingerprint or face.
	 */
	public function refuseTouchAlone(string $instead): void {
		if ($this->answer_verified) {
			return;
		}
		if ($this->answered_by_touch_only) {
			throw new PasskeyException(Passkey::TOUCH_ONLY_WORDS . ' ' . $instead);
		}
		$this->_keepRow(self::MUST_VERIFY_KIND, 'authenticate', self::MUST_VERIFY_SECONDS);
		throw new PasskeyException(self::VERIFY_AGAIN);
	}

	/**
	 * The passkey sign-in on the website: the assertion, then the account
	 * checks a password sign-in makes, then the session.
	 *
	 * A touch alone opens no session of an account that has a password: whoever
	 * found the key would be signed in, and from there could choose that
	 * password. A key that can only be touched signs in beside it
	 * (getSecondFactorOptions()); any other is asked again, to verify its
	 * person. With no password on the account the touch is all there is, but
	 * for an authenticator app: then it stands where a password would, no
	 * session opens here, and owesCode() says the code is still to come.
	 */
	public function verifyAuthentication(string $client_response_json, ?callable $refuse = null): User {
		$user = $this->verifyAccount($client_response_json, true);
		// With no password a key that can only be touched is all the account has.
		if ((string)$user->get('usr_password') !== '' || !$this->answered_by_touch_only) {
			$this->refuseTouchAlone('Sign in with your password, then touch your key.');
		}
		$refusal = $refuse !== null ? $refuse($user) : null;
		if ($refusal !== null) {
			throw new PasskeyException($refusal);
		}

		if (!$this->answer_verified && $user->has_totp_enabled()) {
			$this->owes_code = true;
			return $user;
		}

		SessionControl::get_instance()->store_session_variables($user);
		SessionControl::get_instance()->mark_known_device($user);
		return $user;
	}

	/** Whether the last verifyAuthentication() opened no session, for want of the account's authenticator code. */
	public function owesCode(): bool {
		return $this->owes_code;
	}

	/**
	 * verifySignInAssertion(), and then whether the account may use what the
	 * passkey proves (ApiAuth::accountRefusal()): throws with the words the
	 * password form uses when it may not. Opens no session itself;
	 * $opens_session says whether the caller is about to.
	 */
	public function verifyAccount(string $client_response_json, bool $opens_session): User {
		$user = $this->verifySignInAssertion($client_response_json);
		$refusal = ApiAuth::accountRefusal($user, $opens_session);
		if ($refusal !== null) {
			throw new PasskeyException(ApiAuth::refusalWords($refusal['reason'], (string)$user->get('usr_email'), $refusal['ip'] ?? ''));
		}
		return $user;
	}

	// ========================================================================
	// Step-up
	// ========================================================================

	/**
	 * @param string[] $exclude_credential_ids base64url credential ids to omit
	 *   from the allow list — used by the vault-holder password reset so the
	 *   step-up second factor is a DIFFERENT credential than the passkey that
	 *   authorized the reset (specs/mailbox_security_levels.md § Password reset:
	 *   the passkey must not transitively open both doors).
	 * @param int|null $only ask for this one of the account's passkeys
	 *   (pkc_passkey_credential_id), to find out whether it works
	 */
	public function getStepUpOptions(User $user, array $exclude_credential_ids = [], ?int $only = null): array {
		$creds = new MultiPasskey(['user_id' => $user->key]);
		$creds->load();
		$allow = [];
		foreach ($creds as $passkey) {
			if (in_array($passkey->get('pkc_credential_id'), $exclude_credential_ids, true)
					|| ($only !== null && (int)$passkey->key !== $only)) {
				continue;
			}
			$allow[] = $this->_descriptor($passkey);
		}
		if (!$allow) {
			throw new PasskeyException('No passkeys are enrolled on this account.');
		}

		$challenge = random_bytes(32);
		// UV required, not preferred: a step-up guards a sensitive action, and
		// the required+timeout shape is also the one Windows' credential UI
		// handles reliably with a mixed platform/security-key allow list.
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, 'required', 120000);
		$this->_stashChallenge('stepup:' . $user->key, $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/** @return string the verified credential's base64url pkc_credential_id —
	 *  the server-derived identity of the passkey that answered, for callers
	 *  that must know WHICH credential stepped up (the vault-holder password
	 *  reset refuses the credential that authorized the reset). */
	public function verifyStepUp(string $client_response_json, User $user): string {
		$challenge = $this->_consumeChallenge('stepup:' . $user->key);
		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);

		if ((int)$passkey->get('pkc_usr_user_id') !== (int)$user->key) {
			throw new PasskeyException('This passkey does not belong to your account.');
		}

		// 'required', matching getStepUpOptions(): the options only ASK the
		// browser for verification, and a response that skipped it must not
		// confirm a sensitive action.
		$this->_checkAssertion($pk_credential, $passkey, $challenge, 'required');

		$this->_keepRow('stepup', (string)(int)$user->key, self::STEPUP_MARKER_TTL_SECONDS);

		return (string)$passkey->get('pkc_credential_id');
	}

	// ========================================================================
	// Beside a password: the second factor at sign-in, and setting up an app
	// ========================================================================

	/**
	 * Options for the passkey a password sign-in asks for. Verification is
	 * required, unless one of the account's keys can only be touched
	 * (Passkey::touch_only()): then it is preferred, and a browser still asks
	 * a key that has a PIN for it. The challenge has a name of its own, so an
	 * answer given here is no step-up, nor a step-up's answer one here.
	 */
	public function getSecondFactorOptions(User $user): array {
		return $this->_besidePasswordOptions('login2fa:' . $user->key, $user);
	}

	/**
	 * Checks that answer; throws when it may not sign the account in. A key
	 * that can only be touched may answer with a touch, and then no step-up
	 * is marked: the session is signed in and has confirmed nothing sensitive.
	 *
	 * @return bool whether the key verified its person, which marks the step-up
	 */
	public function verifySecondFactor(string $client_response_json, User $user): bool {
		$verified = $this->_checkBesidePassword('login2fa:' . $user->key, $client_response_json, $user);
		if ($verified) {
			$this->_keepRow('stepup', (string)(int)$user->key, self::STEPUP_MARKER_TTL_SECONDS);
		}
		return $verified;
	}

	/**
	 * A sign-in changes the session's id. A step-up its second factor marked
	 * (verifySecondFactor()) was marked under the id before, so it moves along.
	 */
	public static function carryStepUp(string $from_session_id, User $user): void {
		$to = (string)session_id();
		if ($from_session_id === '' || $to === '' || $to === $from_session_id || !$user->key) {
			return;
		}
		foreach (new MultiPasskeyCeremony(['session_id' => $from_session_id, 'kind' => 'stepup']) as $row) {
			if ($row->get('pks_purpose') === (string)(int)$user->key) {
				$row->set('pks_session_id', PasskeyCeremony::sessionKey($to));
				SystemBase::server_initiated_write(function () use ($row) { $row->save(); });
			}
		}
	}

	/**
	 * Options for the touch that, with the password, lets an account whose
	 * keys can only be touched set up an authenticator app. The caller has
	 * asked SessionControl::only_touch_factors().
	 */
	public function getAppSetupOptions(User $user): array {
		return $this->_besidePasswordOptions('appsetup:' . $user->key, $user);
	}

	/**
	 * Checks the touch and then the password, and records for
	 * APP_SETUP_SECONDS that this session gave both (appSetupProven()).
	 * Throws, recording nothing, when either is wrong: a stolen password may
	 * have opened this session with no key, a stolen key with no password.
	 */
	public function verifyAppSetup(string $client_response_json, User $user, string $password): void {
		$this->_checkBesidePassword('appsetup:' . $user->key, $client_response_json, $user);
		if ($password === '' || (string)$user->get('usr_password') === '' || !$user->check_password($password)) {
			throw new PasskeyException('That password is not correct.');
		}
		$this->_keepRow(self::APP_SETUP_KIND, (string)(int)$user->key, self::APP_SETUP_SECONDS);
	}

	/**
	 * Whether this browser session proved the set-up of an authenticator app
	 * for this account (verifyAppSetup()). Read by the two set-up actions of
	 * security_logic and by nothing else: it confirms no other action.
	 */
	public static function appSetupProven(User $user): bool {
		$sid = (string)session_id();
		if ($sid === '' || !$user->key) {
			return false;
		}
		$now = gmdate('Y-m-d H:i:s');
		foreach (new MultiPasskeyCeremony(['session_id' => $sid, 'kind' => self::APP_SETUP_KIND]) as $row) {
			if ($row->get('pks_purpose') === (string)(int)$user->key && $row->get('pks_expires_time') > $now) {
				return true;
			}
		}
		return false;
	}

	/** The app is on: this session's proof for setting it up is spent. */
	public static function endAppSetup(): void {
		DbConnector::get_instance()->get_db_link()
			->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ?')
			->execute([PasskeyCeremony::sessionKey((string)session_id()), self::APP_SETUP_KIND]);
	}

	/** Options for an answer given beside a password (getSecondFactorOptions()), stashed under $purpose. */
	private function _besidePasswordOptions(string $purpose, User $user): array {
		$creds = new MultiPasskey(['user_id' => $user->key]);
		$allow = [];
		$touch_only = false;
		foreach ($creds as $passkey) {
			$touch_only = $touch_only || $passkey->touch_only();
			$allow[] = $this->_descriptor($passkey);
		}
		if (!$allow) {
			throw new PasskeyException('No passkeys are enrolled on this account.');
		}

		$user_verification = $touch_only && !$this->_mustVerify($purpose) ? 'preferred' : 'required';
		$challenge = random_bytes(32);
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, $user_verification, 120000);
		$this->_stashChallenge($purpose, $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/**
	 * Checks an answer given beside a password. Verification is required of
	 * every key but one that could only be touched as its record stood before
	 * this answer. Returns whether the key verified its person, by the
	 * answer's own flag: checking the assertion rewrites the record.
	 */
	private function _checkBesidePassword(string $purpose, string $client_response_json, User $user): bool {
		$challenge = $this->_consumeChallenge($purpose);
		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);
		if ((int)$passkey->get('pkc_usr_user_id') !== (int)$user->key) {
			throw new PasskeyException('This passkey does not belong to your account.');
		}

		$touch_only = $passkey->touch_only();
		$verified = $this->_answerVerified($pk_credential);
		if (!$verified && !$touch_only) {
			// 'preferred' let it off; asked the same way again it would be
			// refused each time, so this sign-in's next ceremony requires it.
			$this->_keepRow(self::MUST_VERIFY_KIND, $purpose, self::MUST_VERIFY_SECONDS);
			throw new PasskeyException(self::VERIFY_AGAIN);
		}
		$this->_checkAssertion($pk_credential, $passkey, $challenge, $touch_only ? 'preferred' : 'required');
		return $verified;
	}

	/** Whether a key that can verify its person answered this ceremony in this session without doing so. */
	private function _mustVerify(string $purpose): bool {
		$now = gmdate('Y-m-d H:i:s');
		foreach (new MultiPasskeyCeremony(['pks_session_id' => $this->_rowKey(), 'kind' => self::MUST_VERIFY_KIND]) as $row) {
			if ($row->get('pks_purpose') === $purpose && $row->get('pks_expires_time') > $now) {
				return true;
			}
		}
		return false;
	}

	// ========================================================================
	// Signing a statement
	// ========================================================================

	/**
	 * Options for a passkey to sign a caller's statement: the challenge is the
	 * caller's own 32 bytes (a hash of what is being signed), so the
	 * assertion's signature binds that statement. Nothing is stashed: the
	 * caller keeps what the challenge was made from and owns its single use.
	 * The account's live passkeys on this domain answer; user verification
	 * is required.
	 */
	public function getSigningOptions(User $user, string $challenge): array {
		self::_refuseUnlessEnabled();
		if (strlen($challenge) !== 32) {
			throw new PasskeyException('A signing challenge is 32 bytes.');
		}
		$creds = new MultiPasskey(['user_id' => $user->key]);
		$creds->load();
		$allow = [];
		foreach ($creds as $passkey) {
			$allow[] = $this->_descriptor($passkey);
		}
		if (!$allow) {
			throw new PasskeyException('No passkeys are enrolled on this account.');
		}
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, 'required', 120000);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/**
	 * Checks a passkey's signature over a caller's challenge, and answers
	 * everything a third party needs to check it again with no help from
	 * this site: the public key as PEM, and the raw authenticator data, client
	 * data and signature, each base64url. Sets no step-up marker.
	 *
	 * @return array{credential_id: string, public_key_pem: string, enrolled: string,
	 *   authenticator_data: string, client_data_json: string, signature: string}
	 */
	public function verifySigning(string $client_response_json, User $user, string $challenge): array {
		self::_refuseUnlessEnabled();
		if (strlen($challenge) !== 32) {
			throw new PasskeyException('A signing challenge is 32 bytes.');
		}
		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);
		if ((int)$passkey->get('pkc_usr_user_id') !== (int)$user->key) {
			throw new PasskeyException('This passkey does not belong to the account this was sent to.');
		}
		if (!$passkey->works_here()) {
			throw new PasskeyException('This passkey was made for another domain.');
		}
		$record = $this->_checkAssertion($pk_credential, $passkey, $challenge, 'required');

		$response = $pk_credential->response;
		return [
			'credential_id'      => (string)$passkey->get('pkc_credential_id'),
			'public_key_pem'     => self::_publicKeyPem($record),
			'enrolled'           => (string)$passkey->get('pkc_create_time'),
			'authenticator_data' => Base64UrlSafe::encodeUnpadded($response->authenticatorData->authData),
			'client_data_json'   => Base64UrlSafe::encodeUnpadded($response->clientDataJSON->rawData),
			'signature'          => Base64UrlSafe::encodeUnpadded($response->signature),
		];
	}

	/** A credential's public key as a PEM SubjectPublicKeyInfo, which openssl reads. */
	private static function _publicKeyPem(CredentialRecord $record): string {
		$cose = $record->getAttestedCredentialData()->credentialPublicKey;
		if ($cose === null || $cose === '') {
			throw new PasskeyException('This passkey has no public key on record.');
		}
		$stream = new \Webauthn\StringStream($cose);
		$decoded = \CBOR\Decoder::create()->decode($stream);
		$stream->close();
		$data = $decoded instanceof \CBOR\Normalizable ? $decoded->normalize() : null;
		if (!is_array($data)) {
			throw new PasskeyException('This passkey\'s public key could not be read.');
		}
		$key = \Cose\Key\Key::createFromData($data);
		if ($key instanceof \Cose\Key\Ec2Key) return $key->asPEM();
		if ($key instanceof \Cose\Key\RsaKey) return $key->asPem();
		throw new PasskeyException('This passkey\'s key type cannot sign here.');
	}

	private static function _refuseUnlessEnabled(): void {
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled')) {
			throw new PasskeyException('Passkeys are switched off on this site.');
		}
	}

	// ========================================================================
	// PRF secret derivation
	// ========================================================================

	/**
	 * @param int[]|null $credential_ids internal pkc row ids the ceremony is
	 *   restricted to. Null offers every live credential — the historical
	 *   behaviour, and still the right one for a caller with no opinion. A
	 *   caller that DOES have an opinion must pass it, because the browser
	 *   decides which credential answers: an unscoped ceremony run to activate a
	 *   named passkey will happily accept a different one (§ 3.1 of
	 *   specs/passkey_vault_capability_detection.md).
	 *
	 *   An empty array is treated as "no opinion" rather than "offer nothing".
	 *   Minting an empty allowCredentials on the unlock path is a vault lockout,
	 *   so the fallback is deliberate and lives here, at the one place every
	 *   caller passes through, rather than in each of them.
	 */
	public function getDerivationOptions(User $user, string $context, ?array $credential_ids = null,
			string $tag = '', ?string $second_context = null): array {
		if (!in_array($context, self::allowedPrfContexts(), true)) {
			throw new PasskeyException('Unknown passkey secret context: ' . $context);
		}
		// $second_context asks the same touch for a second secret
		// (specs/one_vault_experience.md § R1): the root vault's, which the
		// browser keeps. verifyDerivation() reads only the first, and a
		// response that still carries the second is refused before it
		// (VaultCeremonies::assertNoSecondPrfOutput).
		if ($second_context !== null && !in_array($second_context, self::allowedPrfContexts(), true)) {
			throw new PasskeyException('Unknown passkey secret context: ' . $second_context);
		}

		$filter = null;
		if (is_array($credential_ids) && $credential_ids) {
			$filter = array_map('intval', $credential_ids);
		}

		// Within the caller's subset, every live credential may attempt
		// derivation — pkc_prf_capable is registration-time reporting, which
		// some authenticators (notably Windows Hello) omit while evaluating PRF
		// fine at assertion. The ceremony itself is the real capability test;
		// verifyDerivation() upgrades the flag on the first successful
		// evaluation.
		$creds = new MultiPasskey(['user_id' => $user->key]);
		$creds->load();
		$allow = [];
		foreach ($creds as $passkey) {
			if ($filter !== null && !in_array((int)$passkey->key, $filter, true)) {
				continue;
			}
			$allow[] = $this->_descriptor($passkey);
		}
		if (!$allow) {
			throw new PasskeyException($filter === null
				? 'No passkeys are enrolled on this account.'
				: 'That passkey is not enrolled on your account.');
		}

		$extensions = AuthenticationExtensions::create([
			PseudoRandomFunctionInputExtensionBuilder::create()
				->withInputs($this->_prfSalt($context),
					$second_context !== null ? $this->_prfSalt($second_context) : null)
				->build(),
		]);

		// Every PRF context today is a Sealed Vault unlock (vault-kek and its
		// future per-scope siblings) - unlike sign-in/step-up, these require
		// user verification, not merely preferred (specs/mailbox_security_levels.md
		// § Authentication).
		$challenge = random_bytes(32);
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, 'required', 120000, $extensions);
		$this->_stashChallenge(self::_derivePurpose($context, (int)$user->key, $tag), $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/**
	 * The stash purpose of a derivation. $tag keeps two derivations in the
	 * SAME context apart when one request needs both — the vault enrolment
	 * ceremony verifies the new passkey's derivation and a fresh unlocker tap
	 * together, and both are 'vault-kek' (the KEK salt is the context).
	 */
	private static function _derivePurpose(string $context, int $user_id, string $tag): string {
		return 'derive:' . $context . ':' . $user_id . ($tag !== '' ? ':' . $tag : '');
	}

	public function verifyDerivation(string $client_response_json, string $context, string $tag = ''): array {
		if (!in_array($context, self::allowedPrfContexts(), true)) {
			throw new PasskeyException('Unknown passkey secret context: ' . $context);
		}

		$data = json_decode($client_response_json, true);
		if (!is_array($data)) {
			// A body that never parsed says nothing about the credential — this
			// must not share the hardware-limit message or type below.
			throw new PasskeyException('The passkey response could not be read. Please try again.');
		}

		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);
		$user_id = (int)$passkey->get('pkc_usr_user_id');

		$challenge = $this->_consumeChallenge(self::_derivePurpose($context, $user_id, $tag));
		// Every PRF context is a Sealed Vault unlock - user verification is
		// enforced here (the validator's CheckUserVerification step), not just
		// requested in the options (getDerivationOptions() asks for 'required' too).
		$this->_checkAssertion($pk_credential, $passkey, $challenge, 'required');

		// The verified assertion proves who tapped, and no more: the signature
		// covers authenticatorData and the clientDataJSON hash, never
		// clientExtensionResults — the browser assembles those. Verifying first
		// still matters (a forged request can't stamp someone else's passkey),
		// but a genuine assertion with stripped or dropped extension results
		// remains possible, so a missing PRF output is client-attested evidence,
		// not authenticator-attested. One corroboration IS signed: a CTAP
		// authenticator that evaluated PRF carries the hmac-secret output inside
		// authenticatorData. When that shows an evaluation happened, the missing
		// result is the client's doing and proves nothing about the credential.
		$prf_output_b64url = $data['clientExtensionResults']['prf']['results']['first'] ?? null;
		if (!$prf_output_b64url) {
			if ($this->_signedPrfEvaluated($pk_credential)) {
				// The credential provably evaluated PRF; the browser dropped the
				// result. A client fault, not a hardware limit — no stamp, and
				// not the unsupported type.
				throw new PasskeyException('Your passkey derived the key, but this browser did not return it. Try again, or use a different browser.');
			}
			if (!$passkey->get('pkc_prf_failed_time')) {
				$passkey->set('pkc_prf_failed_time', gmdate('Y-m-d H:i:s'));
				// Learned from an answer just checked, also where nobody is
				// signed in (AppUnlock::confirm()).
				SystemBase::server_initiated_write(function () use ($passkey) { $passkey->save(); });
			}
			throw new PasskeyPrfUnsupportedException('This passkey did not return a derived secret. It may not support PRF.');
		}

		$user = new User($user_id, TRUE);
		$prf_output = Base64UrlSafe::decodeNoPadding($prf_output_b64url);

		// Evidence beats registration-time reporting: this credential just
		// evaluated PRF, so correct a false-at-creation capability flag — and
		// clear any earlier failure, which a firmware or OS update can undo.
		if (!$passkey->get('pkc_prf_capable') || $passkey->get('pkc_prf_failed_time')) {
			$passkey->set('pkc_prf_capable', true);
			$passkey->set('pkc_prf_failed_time', null);
			SystemBase::server_initiated_write(function () use ($passkey) { $passkey->save(); });
		}

		return [$user, $passkey, $prf_output];
	}

	// ========================================================================
	// Diagnostics (superadmin passkey lab)
	// ========================================================================

	/**
	 * Mints an assertion-ceremony options payload whose shape is fully caller-
	 * chosen, so a misbehaving browser/authenticator combination can be
	 * isolated one variable at a time (adm/admin_passkey_lab.php). Uses the
	 * same building blocks as the real ceremonies. Completing the ceremony
	 * grants nothing - verifyDiagnostic() sets no step-up marker.
	 *
	 * $variant keys (all optional):
	 *   'uv'             => 'required' (default) | 'preferred'
	 *   'prf'            => bool - attach a throwaway PRF eval input
	 *   'credential_ids' => base64url pkc_credential_id whitelist; empty = all live
	 */
	public function getDiagnosticOptions(User $user, array $variant = []): array {
		$uv = ($variant['uv'] ?? 'required') === 'preferred' ? 'preferred' : 'required';
		$whitelist = array_values(array_filter((array)($variant['credential_ids'] ?? []), 'is_string'));

		$creds = new MultiPasskey(['user_id' => $user->key]);
		$creds->load();
		$allow = [];
		foreach ($creds as $passkey) {
			if ($whitelist && !in_array($passkey->get('pkc_credential_id'), $whitelist, true)) {
				continue;
			}
			$allow[] = $this->_descriptor($passkey);
		}
		if (!$allow) {
			throw new PasskeyException('No passkeys match this variant.');
		}

		$extensions = null;
		if (!empty($variant['prf'])) {
			$extensions = AuthenticationExtensions::create([
				PseudoRandomFunctionInputExtensionBuilder::create()
					->withInputs($this->_prfSalt('lab-diagnostic'))
					->build(),
			]);
		}

		$challenge = random_bytes(32);
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, $allow, $uv, 120000, $extensions);
		$this->_stashChallenge('lab:' . $user->key, $challenge);
		return json_decode($this->serializer->serialize($options, 'json'), true);
	}

	/**
	 * Verifies a diagnostic assertion. Signature/origin/challenge checks are
	 * real; user verification is checked as 'preferred' because the lab
	 * deliberately mints UV-preferred variants. No marker, no side effects
	 * beyond the credential's routine sign-count/last-used update.
	 *
	 * @return array{credential_id:int, label:string, prf_returned:bool}
	 */
	public function verifyDiagnostic(string $client_response_json, User $user): array {
		$challenge = $this->_consumeChallenge('lab:' . $user->key);
		$pk_credential = $this->_decodeAssertionResponse($client_response_json);
		$passkey = $this->_findLivePasskeyByRawId($pk_credential->rawId);

		if ((int)$passkey->get('pkc_usr_user_id') !== (int)$user->key) {
			throw new PasskeyException('This passkey does not belong to your account.');
		}

		$this->_checkAssertion($pk_credential, $passkey, $challenge);

		$data = json_decode($client_response_json, true);
		return [
			'credential_id' => (int)$passkey->key,
			'label' => (string)$passkey->get('pkc_label'),
			'prf_returned' => !empty($data['clientExtensionResults']['prf']['results']['first']),
		];
	}

	// ========================================================================
	// Consumer helpers
	// ========================================================================

	/**
	 * Every passkey of $user, those made on another domain too (works_here()
	 * says which), so a list can show them and offer their removal.
	 */
	public function listCredentials(User $user): MultiPasskey {
		$creds = new MultiPasskey(['user_id' => $user->key, 'any_domain' => true], ['pkc_create_time' => 'ASC']);
		$creds->load();
		return $creds;
	}

	public function revoke(int $credential_id, User $actor): void {
		$this->_removeOne($credential_id, $actor, []);
	}

	/**
	 * One removal at a time per account (VaultUnlock::holdUnlockers()): the
	 * callbacks count what is left before the row goes, and two removals side
	 * by side would each count the other's passkey as still there.
	 */
	private function _removeOne(int $credential_id, User $owner, array $context): void {
		VaultUnlock::holdUnlockers((int)$owner->key, function () use ($credential_id, $owner, $context) {
			$passkey = $this->_loadOwnedPasskey($credential_id, $owner);

			foreach (self::$pre_revoke_callbacks as $callback) {
				call_user_func($callback, (int)$owner->key, $credential_id, $context);
			}

			if (empty($context['admin_reset'])) {
				$this->_assertAnotherWayIn($passkey, $owner);
			}

			$passkey->soft_delete();

			foreach (self::$post_revoke_callbacks as $callback) {
				call_user_func($callback, (int)$owner->key, $credential_id);
			}
		});
	}

	/**
	 * Refuse to take away the only way into an account: no other passkey, no
	 * password, and no email address a password could be set through. One made
	 * for another address of the site is no way in.
	 */
	private function _assertAnotherWayIn(Passkey $passkey, User $owner): void {
		if (!$passkey->works_here() || (string)$owner->get('usr_password') !== ''
				|| ((string)$owner->get('usr_email') !== '' && !$owner->get('usr_password_recovery_disabled'))) {
			return;
		}
		foreach (new MultiPasskey(['user_id' => (int)$owner->key]) as $other) {
			if ((int)$other->key !== (int)$passkey->key) {
				return;
			}
		}
		throw new PasskeyRevocationVetoException('This passkey is the only way into your account. Set a password or add another passkey first.');
	}

	/**
	 * Superadmin-initiated revocation of another user's credential. Runs the
	 * same pre/post-revoke registries as revoke(); pre-revoke callbacks receive
	 * ['admin_reset' => true] so policy vetoes that a forced reset may
	 * knowingly accept (the possession-factor invariant) can distinguish
	 * themselves from vetoes that are absolute (the stranding floor).
	 * $acting_admin is logged, never authorized here - the caller gates. NULL is
	 * whoever holds the server (reset_admin_password.php --clear-second-factor).
	 */
	public function adminRevoke(int $credential_id, User $target, ?User $acting_admin = null): void {
		$this->_removeOne($credential_id, $target, ['admin_reset' => true]);

		error_log('[ADMIN_2FA_RESET] action=admin_remove_passkey admin=' . ($acting_admin ? (int)$acting_admin->key : 'server')
			. ' target=' . (int)$target->key . ' credential=' . $credential_id . ' result=done');
	}

	/** A label cut to what its column holds. */
	private static function label_that_fits(string $label): string {
		preg_match('/\((\d+)\)/', Passkey::$field_specifications['pkc_label']['type'], $width);
		return mb_substr($label, 0, (int)$width[1]);
	}

	public function rename(int $credential_id, User $actor, string $label): void {
		$passkey = $this->_loadOwnedPasskey($credential_id, $actor);
		$label = trim($label);
		if ($label === '') {
			throw new PasskeyException('Please enter a label for this passkey.');
		}
		$passkey->set('pkc_label', self::label_that_fits($label));
		$passkey->save();
	}

	/**
	 * Registers a veto callback consulted (in registration order) before every
	 * revoke() and adminRevoke(). A callback throws
	 * PasskeyRevocationVetoException to block the revocation; the message
	 * surfaces to the user. Used when the platform signal bus cannot veto
	 * synchronously (it can't - see docs/signals.md).
	 *
	 * Signature: function (int $user_id, int $credential_id, array $context).
	 * $context is empty for a self-service revoke() and ['admin_reset' => true]
	 * for adminRevoke(), letting a callback distinguish a veto that a forced
	 * administrative reset may knowingly accept from one that is absolute. A
	 * two-parameter callback keeps working - PHP passes the extra argument to a
	 * user-defined callable without complaint.
	 */
	public static function onPreRevoke(callable $callback): void {
		self::$pre_revoke_callbacks[] = $callback;
	}

	/**
	 * Registers a callback consulted (in registration order) after every
	 * successful revoke() - the credential is already soft-deleted by the
	 * time it runs. A consumer with per-credential state tied to a passkey
	 * (e.g. the vault's per-passkey wrapping) cleans it up here, mirroring
	 * onPreRevoke()'s registry mechanism.
	 */
	public static function onPostRevoke(callable $callback): void {
		self::$post_revoke_callbacks[] = $callback;
	}

	// ========================================================================
	// Internals
	// ========================================================================

	private function _loadOwnedPasskey(int $credential_id, User $actor): Passkey {
		$passkey = new Passkey($credential_id, TRUE);
		if (!$passkey->key || (int)$passkey->get('pkc_usr_user_id') !== (int)$actor->key || $passkey->get('pkc_delete_time')) {
			throw new PasskeyException('Passkey not found.');
		}
		return $passkey;
	}

	private function _pubKeyCredParams(): array {
		return [
			PublicKeyCredentialParameters::createPk(ES256::ID),
			PublicKeyCredentialParameters::createPk(RS256::ID),
		];
	}

	/** Ask for a discoverable credential where the authenticator supports it -
	 *  usernameless sign-in (empty allowCredentials) only works with resident
	 *  keys. 'preferred', not 'required', so old security keys still enroll. */
	private function _authenticatorSelection(): AuthenticatorSelectionCriteria {
		return AuthenticatorSelectionCriteria::create(
			null,
			AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
			AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED
		);
	}

	private function _displayName(User $user): string {
		$name = trim($user->get('usr_first_name') . ' ' . $user->get('usr_last_name'));
		return $name !== '' ? $name : $this->_userName($user);
	}

	/** The name a passkey is saved under on the person's device: what they sign in with. */
	private function _userName(User $user): string {
		return (string)($user->get('usr_email') ?: $user->get('usr_username'));
	}

	private function _host(): string {
		return $_SERVER['HTTP_HOST'] ?? $this->rp_id;
	}

	/** Fixed, deterministic per-context salt so the same context always evaluates the same PRF input. */
	private function _prfSalt(string $context): string {
		return hash('sha256', 'joinery-passkey-prf:' . $context, true);
	}

	/**
	 * Whether the SIGNED authenticator data says PRF was evaluated. CTAP
	 * authenticators return the hmac-secret output inside authenticatorData
	 * (encrypted, so unusable as the secret — but its presence is
	 * authenticator-attested proof of capability). Platform authenticators may
	 * carry nothing here, so false means "no signed evidence", not "incapable".
	 */
	private function _signedPrfEvaluated(PublicKeyCredential $pk_credential): bool {
		$extensions = $pk_credential->response->authenticatorData->extensions ?? null;
		if ($extensions === null) {
			return false;
		}
		return $extensions->has('hmac-secret') || $extensions->has('prf');
	}

	private function _decodeAssertionResponse(string $client_response_json): PublicKeyCredential {
		$pk_credential = $this->serializer->deserialize($client_response_json, PublicKeyCredential::class, 'json');
		if (!$pk_credential->response instanceof AuthenticatorAssertionResponse) {
			throw new PasskeyException('Expected a passkey authentication response.');
		}
		return $pk_credential;
	}

	/** Whether the key verified its person in this answer: the flag it signed, true only once the assertion checks out. */
	private function _answerVerified(PublicKeyCredential $pk_credential): bool {
		return $pk_credential->response->authenticatorData->isUserVerified();
	}

	private function _findLivePasskeyByRawId(string $raw_id): Passkey {
		$credential_id_b64url = Base64UrlSafe::encodeUnpadded($raw_id);
		$candidates = new MultiPasskey(['credential_id' => $credential_id_b64url, 'deleted' => false]);
		$candidates->load();
		if ($candidates->count() !== 1) {
			throw new PasskeyException('This passkey is not recognized.');
		}
		return $candidates->get(0);
	}

	/**
	 * Verifies a WebAuthn assertion against the credential's stored source
	 * record and the single-use challenge, then persists the updated sign
	 * count / last-used time. Returns the updated CredentialRecord.
	 */
	private function _checkAssertion(PublicKeyCredential $pk_credential, Passkey $passkey, string $challenge, string $user_verification = 'preferred'): CredentialRecord {
		$credential_record = $this->serializer->deserialize($passkey->get('pkc_source_json'), CredentialRecord::class, 'json');
		$options = PublicKeyCredentialRequestOptions::create($challenge, $this->rp_id, [], $user_verification);

		$validator = AuthenticatorAssertionResponseValidator::create($this->request_ceremony);
		$credential_record = $validator->check(
			$credential_record,
			$pk_credential->response,
			$options,
			$this->_host(),
			$credential_record->userHandle
		);

		$passkey->set('pkc_source_json', $this->serializer->serialize($credential_record, 'json'));
		$passkey->set('pkc_sign_count', $credential_record->counter);
		$passkey->set('pkc_last_used_time', gmdate('Y-m-d H:i:s'));
		$unproven = (string)$passkey->get('pkc_rp_id') === '';
		if ($unproven) {
			// It answered for this address, so this is the one it was made for.
			$passkey->set('pkc_rp_id', strtolower((string)$this->rp_id));
		}
		// The credential was just proved; recording its counter is the
		// server's bookkeeping, and at sign-in no one is signed in yet to own it.
		SystemBase::server_initiated_write(function () use ($passkey) { $passkey->save(); });
		if ($unproven) {
			Passkey::settle_addresses();
		}

		// A passkey of the account just answered, by whichever door: a DNS
		// account recovery waiting on the account stops, and a passkey older
		// than a completed one lifts what it left.
		DnsRecovery::notePasskeyProved($passkey);

		return $credential_record;
	}

	/**
	 * Key this instance's ceremony state by a one-time token instead of the
	 * browser session: an app signing in has no browser session. The token is
	 * the caller's (handed to the app with the options, sent back with the
	 * assertion); only its hash is stored.
	 */
	public function useCeremonyToken(string $token): void {
		if (strlen($token) < 32) {
			throw new PasskeyException('This passkey request has expired or is invalid. Please try again.');
		}
		$this->ceremony_key = 'app:' . hash('sha256', $token);
	}

	/**
	 * The Android apps the site vouches for, from passkey_android_apps:
	 * [{"package": "...", "sha256": ["AA:BB:..", ...]}, ...]. Entries that are
	 * not well formed are dropped, so a typo trusts nothing rather than
	 * something unintended.
	 *
	 * @return array<int, array{package: string, sha256: string[]}>
	 */
	public static function androidApps(): array {
		$raw = (string)Globalvars::get_instance()->get_setting('passkey_android_apps');
		$list = json_decode($raw !== '' ? $raw : '[]', true);
		$apps = array();
		foreach (is_array($list) ? $list : array() as $entry) {
			$package = is_array($entry) ? (string)($entry['package'] ?? '') : '';
			if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $package)) {
				continue;
			}
			$prints = array();
			foreach ((array)($entry['sha256'] ?? array()) as $print) {
				$print = strtoupper(trim((string)$print));
				if (preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){31}$/', $print)) {
					$prints[] = $print;
				}
			}
			if ($prints) {
				$apps[] = array('package' => $package, 'sha256' => $prints);
			}
		}
		return $apps;
	}

	/** The WebAuthn origin each listed app's assertions carry. */
	public static function androidOrigins(): array {
		$origins = array();
		foreach (self::androidApps() as $app) {
			foreach ($app['sha256'] as $print) {
				$bin = hex2bin(str_replace(':', '', $print));
				$origins[] = 'android:apk-key-hash:' . rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
			}
		}
		return array_values(array_unique($origins));
	}

	/** What ceremony state is keyed by (pks_session_id): the app's ceremony
	 *  token when one is in use, else the browser session's fingerprint
	 *  (SessionControl starts an anonymous one pre-login). */
	private function _rowKey(): string {
		if ($this->ceremony_key !== null) {
			return $this->ceremony_key;
		}
		SessionControl::get_instance();
		$session_id = session_id();
		if (!$session_id) {
			throw new PasskeyException('A browser session is required for passkey ceremonies.');
		}
		return PasskeyCeremony::sessionKey($session_id);
	}

	private function _deleteCeremonyRows(string $kind): void {
		$dblink = DbConnector::get_instance()->get_db_link();
		$stmt = $dblink->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ?');
		$stmt->execute([$this->_rowKey(), $kind]);
	}

	/**
	 * Keeps one row of $kind for this session, in place of any before it: the
	 * server's record of what was just answered in it. $purpose is what the
	 * answer is good for, which for a step-up or an app set-up is the account
	 * that gave it.
	 */
	private function _keepRow(string $kind, string $purpose, int $seconds): void {
		$this->_deleteCeremonyRows($kind);
		$row = new PasskeyCeremony(NULL);
		$row->set('pks_session_id', $this->_rowKey());
		$row->set('pks_kind', $kind);
		$row->set('pks_purpose', $purpose);
		$row->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + $seconds));
		SystemBase::server_initiated_write(function () use ($row) { $row->save(); });
	}

	/** This session's pending challenge for one purpose. */
	private function _deleteChallengeRows(string $purpose): void {
		$dblink = DbConnector::get_instance()->get_db_link();
		$stmt = $dblink->prepare(
			'DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ? AND pks_purpose = ?');
		$stmt->execute([$this->_rowKey(), 'challenge', $purpose]);
	}

	/** One in-flight ceremony per PURPOSE per session: a new stash replaces a
	 *  pending challenge for the same purpose and leaves other purposes'
	 *  pending — a request may need two ceremonies verified together (a vault
	 *  enrolment's new-passkey derivation beside its unlocker tap). Expired
	 *  rows (any session) are swept here too. */
	private function _stashChallenge(string $purpose, string $challenge): void {
		$dblink = DbConnector::get_instance()->get_db_link();
		$dblink->prepare('DELETE FROM pks_passkey_ceremonies WHERE pks_expires_time < ?')
			->execute([gmdate('Y-m-d H:i:s')]);
		$this->_deleteChallengeRows($purpose);

		$row = new PasskeyCeremony(NULL);
		$row->set('pks_session_id', $this->_rowKey());
		$row->set('pks_kind', 'challenge');
		$row->set('pks_purpose', $purpose);
		$row->set('pks_challenge', base64_encode($challenge));
		$row->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + self::CHALLENGE_TTL_SECONDS));
		// A challenge belongs to the browser session, not a person (sign-in
		// stashes one before anyone is signed in): the server's own state.
		SystemBase::server_initiated_write(function () use ($row) { $row->save(); });
	}

	/** Single-use: the purpose's stash is taken out of the table before anything is
	 *  validated, so a replay finds nothing, and of two requests with one answer
	 *  only one gets it. */
	private function _consumeChallenge(string $expected_purpose): string {
		$stmt = DbConnector::get_instance()->get_db_link()->prepare(
			'DELETE FROM pks_passkey_ceremonies WHERE pks_session_id = ? AND pks_kind = ? AND pks_purpose = ?
			 RETURNING pks_challenge, pks_expires_time');
		$stmt->execute([$this->_rowKey(), 'challenge', $expected_purpose]);
		$stash = $stmt->fetch(PDO::FETCH_ASSOC);

		if (!$stash) {
			throw new PasskeyException('This passkey request has expired or is invalid. Please try again.');
		}
		if ($stash['pks_expires_time'] < gmdate('Y-m-d H:i:s')) {
			throw new PasskeyException('This passkey request has expired. Please try again.');
		}
		return base64_decode($stash['pks_challenge']);
	}
}
?>
