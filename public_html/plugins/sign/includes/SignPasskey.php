<?php
/**
 * SignPasskey - a signer who confirms with a passkey.
 *
 * The sender marks a signer (sns_passkey_required). At send the signer's
 * email must belong to a live account with a passkey on this domain, and
 * that account is bound to the signer (sns_usr_user_id). At Finish the
 * account's passkey signs the statement: a short text naming the site, the
 * request, the signer, the document's fingerprint and fingerprints of
 * everything the signer entered, with a nonce kept on the link. The WebAuthn
 * challenge is the statement's SHA-256, so the passkey's signature binds it.
 *
 * An admin who is a draft's only signer confirms the same way with their own
 * passkey (SignAlone). There is no link, so the nonce is kept on the signer.
 *
 * The proof kept on the signer (sns_passkey_proof) holds the statement, the
 * public key and the raw assertion: enough for anyone to check it with
 * openssl, without this site (check()).
 *
 * @version 1.1.0 - the only signer: usable(), keep(), and a nonce kept on the signer
 */
class SignPasskey {

	const STATEMENT_HEADER = 'Joinery Sign passkey statement 1';
	/** How long a nonce from the options call stays good. */
	const NONCE_SECONDS = 300;
	/** Options calls per link, or per only signer, per hour. */
	const OPTIONS_LIMIT = 20;

	// ------------------------------------------------------------------
	// Binding an account
	// ------------------------------------------------------------------

	/**
	 * Why the person at $email cannot confirm with a passkey here, as a
	 * sentence naming them as $who, or null when they can: the account is
	 * live and has a passkey that works on this domain.
	 */
	public static function accountProblem(string $email, string $who): ?string {
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled')) {
			return 'Passkeys are switched off on this site, so ' . $who . ' cannot confirm with one.';
		}
		$user = self::accountFor($email);
		if ($user === null) return $who . ' has no account on this site.';
		if (!self::hasPasskey($user)) return $who . ' has no passkey on their account on this site.';
		return null;
	}

	/** The live account $email belongs to, or null. */
	public static function accountFor(string $email): ?User {
		$user = User::GetByEmail($email);
		if ($user === null || !self::isLive($user)) return null;
		return $user;
	}

	private static function isLive(User $user): bool {
		return !$user->get('usr_delete_time') && !$user->get('usr_is_disabled') && !User::is_placeholder((int)$user->key);
	}

	private static function hasPasskey(User $user): bool {
		// MultiPasskey answers only passkeys made for this domain.
		return count(new MultiPasskey(array('user_id' => (int)$user->key))) > 0;
	}

	/** Whether this account can confirm with a passkey here. */
	public static function usable(int $user_id): bool {
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled')) return false;
		if ($user_id <= 0 || !User::check_if_exists($user_id)) return false;
		$user = new User($user_id, true);
		return self::isLive($user) && self::hasPasskey($user);
	}

	/** The account bound to a signer, live, or a refusal the signer can act on. */
	private static function boundAccount(SignSigner $signer): User {
		$user_id = (int)$signer->get('sns_usr_user_id');
		if ($user_id <= 0 || !User::check_if_exists($user_id)) {
			throw new SignRefusal('This document needs your passkey on ' . self::host() . ', and that account is not available. Ask the sender.');
		}
		$user = new User($user_id, true);
		if (!self::isLive($user)) {
			throw new SignRefusal('This document needs your passkey on ' . self::host() . ', and that account is not available. Ask the sender.');
		}
		if (!Globalvars::get_instance()->get_setting('passkeys_enabled')) {
			throw new SignRefusal('This site cannot take passkey signatures right now. Try again later; nothing was lost.');
		}
		if (!self::hasPasskey($user)) {
			throw new SignRefusal('Your account has no passkey on this site. Add one on your security page, then open this link again.');
		}
		return $user;
	}

	// ------------------------------------------------------------------
	// The statement
	// ------------------------------------------------------------------

	/**
	 * The text the passkey signs. $prepared is SignSigning::prepare()'s answer.
	 * Every line is one line: titles and names pass through
	 * SignRequests::line(), which takes out control characters.
	 */
	public static function statement(SignRequest $request, SignSigner $signer, array $prepared, string $nonce): string {
		$lines = array(
			self::STATEMENT_HEADER,
			'site: ' . self::host(),
			'request: ' . (int)$request->key,
			'title: ' . self::oneLine((string)$request->get('snr_title')),
			'signer: ' . (int)$signer->key,
			'name: ' . self::oneLine((string)$signer->get('sns_name')),
			'email: ' . self::oneLine((string)$signer->get('sns_email')),
			'account: ' . (int)$signer->get('sns_usr_user_id'),
			'document_sha256: ' . (string)$request->get('snr_source_sha256'),
			'disclosure_sha256: ' . hash('sha256', (string)$request->get('snr_disclosure')),
			'values_sha256: ' . $prepared['values_sha256'],
			'signature_sha256: ' . ($prepared['signature'] !== null ? hash('sha256', $prepared['signature']) : '-'),
			'initials_sha256: ' . ($prepared['initials'] !== null ? hash('sha256', $prepared['initials']) : '-'),
			'how: ' . $prepared['how'],
			'nonce: ' . $nonce,
		);
		return implode("\n", $lines);
	}

	private static function oneLine(string $text): string {
		return (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
	}

	public static function host(): string {
		return (string)parse_url(LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST);
	}

	// ------------------------------------------------------------------
	// The two calls
	// ------------------------------------------------------------------

	/**
	 * The options call: a fresh nonce on the link, and WebAuthn options whose
	 * challenge is the statement's SHA-256. $prepared is what the signer is
	 * about to sign, already checked.
	 *
	 * $ctx is SignSigning::resolve()'s; an only signer's has no `link`, and
	 * the nonce goes on the signer.
	 */
	public static function options(array $ctx, array $prepared): array {
		$signer = $ctx['signer'];
		$holder = $ctx['link'] ?? $signer;
		$user = self::boundAccount($signer);

		$key = (isset($ctx['link']) ? 'sign_link:' : 'sign_signer:') . (int)$holder->key;
		$limit = RequestLogger::rate_limit_state('sign_passkey', self::OPTIONS_LIMIT, 3600, null, null, $key);
		if (!$limit['allowed']) {
			throw new SignRefusal('Too many tries' . (isset($ctx['link']) ? ' from this link' : '') . '. Try again in ' . max(1, (int)ceil($limit['retry_after'] / 60)) . ' minutes.');
		}
		RequestLogger::log('sign_passkey', 'options', true, array('key' => $key));

		$nonce = bin2hex(random_bytes(32));
		DbConnector::transaction(function ($db) use ($ctx, $holder, $nonce, $prepared) {
			SignRequests::lock($db, (int)$ctx['request']->key);
			// Read again: what the caller set on its own copy is not saved here.
			$class = get_class($holder);
			$fresh = new $class((int)$holder->key, true);
			$fresh->set($class::$prefix . '_passkey_nonce', $nonce);
			$fresh->set($class::$prefix . '_passkey_nonce_time', gmdate('Y-m-d H:i:s', $prepared['at']));
			$fresh->save();
		});

		$statement = self::statement($ctx['request'], $signer, $prepared, $nonce);
		try {
			return (new PasskeyService())->getSigningOptions($user, hash('sha256', $statement, true));
		} catch (PasskeyException $e) {
			throw new SignRefusal('Your account has no passkey on this site. Add one on your security page, then open this link again.');
		}
	}

	/**
	 * What the last options call left on a link or an only signer, or null
	 * when there is none or it is too old.
	 *
	 * @param SignLink|SignSigner $holder
	 * @return array{nonce: string, at: int}|null
	 */
	private static function asked($holder): ?array {
		$class = get_class($holder);
		$fresh = new $class((int)$holder->key, true);
		$nonce = (string)$fresh->get($class::$prefix . '_passkey_nonce');
		$at = strtotime((string)$fresh->get($class::$prefix . '_passkey_nonce_time') . ' UTC');
		if ($nonce === '' || $at === false || time() - $at > self::NONCE_SECONDS) return null;
		return array('nonce' => $nonce, 'at' => $at);
	}

	/**
	 * When the passkey was asked: the moment the date boxes it signs say.
	 * With nothing asked, now; confirm() then refuses.
	 *
	 * @param SignLink|SignSigner $holder
	 */
	public static function askedAt($holder): int {
		return self::asked($holder)['at'] ?? time();
	}

	/**
	 * The finish call's check: the assertion signs the statement rebuilt
	 * from what was sent now and the nonce on the link. Answers the proof to
	 * keep, and the nonce it used; the caller clears that nonce inside the
	 * signing transaction, so an assertion counts once.
	 *
	 * @return array{proof: array, nonce: string}
	 */
	public static function confirm(array $ctx, array $prepared, $assertion): array {
		$signer = $ctx['signer'];
		$user = self::boundAccount($signer);
		$stale = 'Your entries changed after your passkey confirmed them, or it took too long. Press Finish again.';
		if (!is_string($assertion) || $assertion === '') {
			throw new SignRefusal('This document needs your passkey. Press Finish again.');
		}
		$asked = self::asked($ctx['link'] ?? $signer);
		if ($asked === null) throw new SignRefusal($stale);
		$nonce = $asked['nonce'];

		$statement = self::statement($ctx['request'], $signer, $prepared, $nonce);
		try {
			$checked = (new PasskeyService())->verifySigning($assertion, $user, hash('sha256', $statement, true));
		} catch (PasskeyException $e) {
			if (strpos($e->getMessage(), 'does not belong') !== false) {
				throw new SignRefusal(isset($ctx['link']) ? 'That passkey is not on the account this document was sent to.' : 'That passkey is not on your account.');
			}
			throw new SignRefusal($stale);
		} catch (\Throwable $e) {
			// The library's own refusals: a challenge that does not match, no user verification, a bad signature.
			throw new SignRefusal($stale);
		}
		return array('proof' => array('statement' => $statement) + $checked, 'nonce' => $nonce);
	}

	/**
	 * Keep a confirmation's proof on the signer. The caller saves the signer,
	 * and clears the nonce, inside the signing transaction.
	 *
	 * @param array $passkey confirm()'s answer
	 * @return array<string,string> what the `signed` log entry says of it
	 */
	public static function keep(SignSigner $signer, array $passkey): array {
		$json = self::encode($passkey['proof']);
		$signer->set('sns_passkey_proof', $json);
		return array(
			'passkey_credential'   => (string)$passkey['proof']['credential_id'],
			'passkey_proof_sha256' => hash('sha256', $json),
		);
	}

	// ------------------------------------------------------------------
	// Checking a proof again
	// ------------------------------------------------------------------

	/**
	 * Check a stored proof with openssl alone, as anyone holding the
	 * certificate page could. Null when it holds; otherwise what does not fit.
	 *
	 * @param array $proof the decoded sns_passkey_proof
	 * @param string $document_sha256 the request's fingerprint as sent
	 */
	public static function check(array $proof, string $document_sha256): ?string {
		foreach (array('statement', 'public_key_pem', 'authenticator_data', 'client_data_json', 'signature') as $part) {
			if (!is_string($proof[$part] ?? null) || $proof[$part] === '') return 'the proof is missing its ' . str_replace('_', ' ', $part);
		}
		$client_json = self::b64uDecode($proof['client_data_json']);
		$client = json_decode((string)$client_json, true);
		if (!is_array($client)) return 'its client data is not JSON';
		if (($client['type'] ?? '') !== 'webauthn.get') return 'its client data is not a passkey signature';
		if (!hash_equals(self::b64uEncode(hash('sha256', $proof['statement'], true)), (string)($client['challenge'] ?? ''))) {
			return 'the passkey signed something other than this statement';
		}
		$origin_host = (string)parse_url((string)($client['origin'] ?? ''), PHP_URL_HOST);
		$statement_site = preg_match('/^site: (.*)$/m', $proof['statement'], $m) ? $m[1] : '';
		if ($origin_host === '' || strcasecmp($origin_host, $statement_site) !== 0) return 'it was signed on another site than the statement names';
		if (!preg_match('/^document_sha256: ([0-9a-f]{64})$/m', $proof['statement'], $m) || !hash_equals($document_sha256, $m[1])) {
			return 'the statement names another document';
		}
		$auth = self::b64uDecode($proof['authenticator_data']);
		if (strlen((string)$auth) < 37) return 'its authenticator data is too short';
		if (!hash_equals(hash('sha256', $origin_host, true), substr($auth, 0, 32))) return 'its authenticator data is for another site';
		if ((ord($auth[32]) & 0x04) === 0) return 'the passkey did not verify the person (no fingerprint, face or PIN)';
		$ok = openssl_verify($auth . hash('sha256', (string)$client_json, true), (string)self::b64uDecode($proof['signature']), $proof['public_key_pem'], OPENSSL_ALGO_SHA256);
		if ($ok !== 1) return 'the signature does not verify with the passkey\'s public key';
		return null;
	}

	/**
	 * Every passkey signer's proof on a request, checked again: the proof
	 * itself (check()), its statement against the signed log entry, and the
	 * log entry's fingerprint of the proof. Null when all hold; otherwise
	 * what does not fit, naming the signer.
	 */
	public static function verifyRequest(SignRequest $request): ?string {
		$document = (string)$request->get('snr_source_sha256');
		foreach (SignTurns::signers((int)$request->key) as $signer) {
			if (!$signer->needsPasskey() || $signer->get('sns_status') !== SignSigner::SIGNED) continue;
			$who = (string)$signer->get('sns_name');
			$raw = (string)$signer->get('sns_passkey_proof');
			$proof = self::decode($signer);
			if ($proof === null) return $who . ' signed with no passkey proof on record.';
			$problem = self::check($proof, $document);
			if ($problem !== null) return $who . '\'s passkey proof does not hold: ' . $problem . '.';
			$entry = null;
			foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => (int)$request->key, 'sne_sns_sign_signer_id' => (int)$signer->key, 'sne_kind' => 'signed')) as $event) {
				$entry = $event->detail();
			}
			if ($entry === null) return $who . ' has a passkey proof but no signed entry in the log.';
			if (!hash_equals((string)($entry['passkey_proof_sha256'] ?? ''), hash('sha256', $raw))) {
				return $who . '\'s passkey proof is not the one the log recorded.';
			}
			if (!preg_match('/^values_sha256: ([0-9a-f]{64})$/m', $proof['statement'], $m) || !hash_equals((string)($entry['values_sha256'] ?? ''), $m[1])) {
				return $who . '\'s passkey statement names other entries than the log recorded.';
			}
			foreach (array('signature_sha256', 'initials_sha256') as $part) {
				$said = preg_match('/^' . $part . ': (\S+)$/m', $proof['statement'], $m) ? $m[1] : '';
				$logged = (string)($entry[$part] ?? '');
				if ($said !== ($logged !== '' ? $logged : '-')) return $who . '\'s passkey statement names another ' . ($part === 'signature_sha256' ? 'signature' : 'initials') . ' than the log recorded.';
			}
		}
		return null;
	}

	/** SHA-256 of a public key's DER, as the certificate prints it. */
	public static function keyFingerprint(string $pem): string {
		$der = base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
		return $der === false ? '' : hash('sha256', $der);
	}

	/** The JSON the signer row keeps: fixed keys, in a fixed order. */
	public static function encode(array $proof): string {
		$keep = array();
		foreach (array('statement', 'credential_id', 'enrolled', 'public_key_pem', 'authenticator_data', 'client_data_json', 'signature') as $k) {
			$keep[$k] = (string)($proof[$k] ?? '');
		}
		return json_encode($keep, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	public static function decode(SignSigner $signer): ?array {
		$raw = (string)$signer->get('sns_passkey_proof');
		if ($raw === '') return null;
		$proof = json_decode($raw, true);
		return is_array($proof) ? $proof : null;
	}

	private static function b64uEncode(string $raw): string {
		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}

	private static function b64uDecode(string $text) {
		return base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
	}
}
