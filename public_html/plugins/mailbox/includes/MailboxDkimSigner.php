<?php
/**
 * MailboxDkimSigner - resolves the in-app DKIM signer for a protected sending
 * identity (specs/mailbox_outbound_send_protection.md, closure 1).
 *
 * A protected domain's DKIM private key is never on disk and never given to
 * rspamd: it is sealed to the domain owner's vault public key and lives at
 * rest as ciphertext (ied_dkim_sealed_key). This class unwraps it in-window,
 * for one send, and hands the plaintext PEM back as an in-memory string for
 * PHPMailer's DKIM_private_string. The key never touches disk.
 *
 * Registered into the core MailIdentityGuard at plugin bootstrap so core send
 * code (SmtpProvider, EmailSender) never names a mailbox symbol.
 *
 * @version 1.8 - a failed relay read throws instead of reading as no relay
 * @version 1.7 - signsStandardInApp(), so the Setup tab prescribes the key it signs with
 * @version 1.6 - a relay-fronted send left unsigned tells MailSendOutcome why (key missing, unreadable, empty)
 * @version 1.5 - proveKeyMatchesRecord() and openSealedKey(), for proving the sealed key before protection goes on
 * @version 1.4 - an ordinary domain's in-app signer always uses the 'mail' selector, never the
 *   sealed key's mailkN (asked-for or lifted send protection left relay-fronted sends unsigned)
 * @version 1.3 - an ordinary domain's key lives under /etc/rspamd/dkim (localKeyFile);
 *   rspamd signs with it on a colocated deployment
 * @version 1.2 - relay-fronted in-app signing skips IMAP-source domains, ending
 *   the permanent UNSIGNED false alarm for connected-account sends
 * @version 1.1
 */

require_once(PathHelper::getIncludePath('includes/VaultUnlock.php')); // declares VaultLockedException
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));

class MailboxDkimSigner {

	/**
	 * Request-scoped domain-model cache. The guard runs on EVERY send —
	 * including each message of a batch loop — so the lookup must not cost a
	 * query per message. Request-scoped only: protectedness changes via an
	 * admin ceremony, never mid-request.
	 *
	 * @var array<string, InboundEmailDomain|null>
	 */
	private static $domain_cache = array();

	/** The domain model for $from_domain (memoized per request), or null. */
	private static function loadDomain(string $from_domain): ?InboundEmailDomain {
		$key = strtolower(trim($from_domain));
		if (!array_key_exists($key, self::$domain_cache)) {
			$model = InboundEmailDomain::GetByDomain($key);
			self::$domain_cache[$key] = $model ?: null;
		}
		return self::$domain_cache[$key];
	}

	/**
	 * True when $from_domain is an enforced protected sending identity. Read by
	 * the ambient-send guard regardless of unlock state — protectedness is a
	 * property of the domain, not of the current window.
	 */
	public static function isProtected(string $from_domain): bool {
		$domain = self::loadDomain($from_domain);
		return $domain !== null && $domain->is_protected_identity();
	}

	/**
	 * Resolve the in-app DKIM signer for $from_domain.
	 *
	 *   - Non-protected domain → null (rspamd signs it, or it is unsigned).
	 *   - Protected domain, no open unlock window for its owner → throws
	 *     VaultLockedException so the compose path prompts a one-tap unlock
	 *     rather than silently sending unsigned.
	 *   - Protected domain, in-window → ['domain','selector','private_string'].
	 *
	 * @return array{domain:string,selector:string,private_string:string}|null
	 * @throws VaultLockedException
	 */
	public static function resolveFor(string $from_domain): ?array {
		$domain = self::loadDomain($from_domain);
		if ($domain === null || !$domain->is_protected_identity()) {
			// Non-protected (standard) hosted domain. On a COLOCATED deployment the
			// main box's rspamd signs it as Postfix sends it (or it is unsigned), so
			// return null to avoid a double signature. On a RELAY-FRONTED deployment
			// mail does not leave through that Postfix, so sign in-app here with the
			// same filesystem DKIM key rspamd would have used — otherwise standard hosted sends leave
			// unsigned and get spam-foldered (specs/mailbox_relay_fix_pack.md § Fix 4).
			// An IMAP-source anchor (gmail.com) is skipped outright: this
			// deployment never signs for a domain it merely mirrors, and looking
			// for its key would cry UNSIGNED on every send forever
			// (specs/imap_source_domain_boundaries.md § 4).
			if ($domain !== null && !$domain->is_imap_source() && self::relayActive()) {
				return self::standardFilesystemSigner($domain);
			}
			return null;
		}

		$sealed   = (string)$domain->get('ied_dkim_sealed_key');
		$selector = (string)$domain->get('ied_dkim_selector');
		$owner_id = (int)$domain->get('ied_owner_usr_user_id');
		if ($sealed === '' || $selector === '' || $owner_id <= 0) {
			// Marked protected but not yet provisioned — refuse rather than send
			// unsigned. A protected domain with no signer must never leak ambient mail.
			throw new VaultLockedException();
		}

		$key = VaultUnlock::secretKey($owner_id);
		if ($key === null) {
			throw new VaultLockedException(); // locked — the compose path turns this into an unlock prompt
		}

		$crypto = new VaultCrypto();
		$private_string = $crypto->openItemDek($sealed, $key); // opens any blob sealed to the vault key (X-Wing), not only DEKs

		return array(
			'domain'         => strtolower($from_domain),
			'selector'       => $selector,
			'private_string' => $private_string,
		);
	}

	/** Default DKIM selector provision_dkim.sh generates for a standard domain. */
	const STANDARD_SELECTOR = 'mail';

	/**
	 * Where an ordinary domain's signing key lives on this server, one directory
	 * per domain (provision_dkim.sh). rspamd signs with it, and so does this
	 * class where a relay fronts the deployment.
	 */
	const LOCAL_KEY_ROOT = '/etc/rspamd/dkim';

	/**
	 * Where opendkim kept the same keys. The host installer copies them to
	 * LOCAL_KEY_ROOT and deletes this; until it has run on a box, the key is
	 * still read from here so a send is never left unsigned in between.
	 */
	const FORMER_KEY_ROOT = '/etc/opendkim/keys';

	/**
	 * One file of an ordinary domain's signing key: '<selector>.private' or
	 * '<selector>.txt' (the DNS record). The one place that knows the path.
	 */
	public static function localKeyFile(string $domain, string $file): string {
		$relative = '/' . strtolower(trim($domain)) . '/' . $file;
		if (!file_exists(self::LOCAL_KEY_ROOT . $relative) && is_readable(self::FORMER_KEY_ROOT . $relative)) {
			return self::FORMER_KEY_ROOT . $relative;
		}
		return self::LOCAL_KEY_ROOT . $relative;
	}

	/**
	 * The private key file of a domain's ORDINARY signing key. Always the
	 * ordinary selector: ied_dkim_selector names the SEALED key (mailkN) and
	 * stays set while send protection is asked for but not on, and after it is
	 * turned off. Reading it here looked for mailkN.private, found nothing, and
	 * sent the domain's ordinary mail unsigned.
	 */
	public static function standardKeyPath(InboundEmailDomain $domain): string {
		return self::localKeyFile(strtolower((string)$domain->get('ied_domain')), self::STANDARD_SELECTOR . '.private');
	}

	/**
	 * Does this deployment sign an ordinary domain's mail itself, with the
	 * on-disk key (standardFilesystemSigner())? True where a relay fronts it.
	 * The Setup tab prescribes that key's record exactly when this is true.
	 */
	public static function signsStandardInApp(): bool {
		return self::relayActive();
	}

	/** True on a relay-fronted deployment (an active MailboxRelay row exists). */
	private static function relayActive(): bool {
		require_once(PathHelper::getIncludePath('plugins/mailbox/data/mailbox_relays_class.php'));
		return MailboxRelay::active() !== null;
	}

	/**
	 * The in-app signer for a STANDARD (non-protected) hosted domain, reading the
	 * same filesystem DKIM key rspamd signs with on a colocated deployment
	 * (localKeyFile(), selector STANDARD_SELECTOR, the provision_dkim.sh
	 * default "mail"). Returns null when no readable key is
	 * provisioned — the send then goes unsigned, exactly as a colocated standard
	 * domain with no DKIM key does. The private key is read into memory only; the
	 * caller zeroes it after signing.
	 *
	 * @return array{domain:string,selector:string,private_string:string}|null
	 */
	private static function standardFilesystemSigner(InboundEmailDomain $domain): ?array {
		$domain_name = strtolower((string)$domain->get('ied_domain'));
		$selector = self::STANDARD_SELECTOR;
		$key_path = self::standardKeyPath($domain);
		if (!is_readable($key_path)) {
			// An unsigned relay-fronted send must never be silent: a key that
			// exists but is unreadable means provisioning perms are wrong (the
			// key must be group-readable by the web server — provision_dkim.sh).
			error_log('MailboxDkimSigner: relay-fronted send for ' . $domain_name
				. ' leaving UNSIGNED — DKIM key ' . (file_exists($key_path) ? 'not readable by the PHP user' : 'missing')
				. ' at ' . $key_path);
			MailSendOutcome::noteUnsignedReason(file_exists($key_path)
				? MailSendOutcome::REASON_KEY_UNREADABLE : MailSendOutcome::REASON_KEY_MISSING);
			return null;
		}
		$private = (string)@file_get_contents($key_path);
		if (trim($private) === '') {
			error_log('MailboxDkimSigner: relay-fronted send for ' . $domain_name
				. ' leaving UNSIGNED — DKIM key file is empty at ' . $key_path);
			MailSendOutcome::noteUnsignedReason(MailSendOutcome::REASON_KEY_EMPTY);
			return null;
		}
		return array(
			'domain'         => $domain_name,
			'selector'       => $selector,
			'private_string' => $private,
		);
	}

	/**
	 * Generate a fresh 2048-bit RSA DKIM keypair. Returns the PKCS#8/PEM private
	 * key (what PHPMailer's DKIM_private_string wants, sealed at rest) and the
	 * DKIM DNS TXT value carrying the public half (`v=DKIM1; k=rsa; p=<base64
	 * DER SubjectPublicKeyInfo>`), which is exactly the openssl PEM public key
	 * with its armor and whitespace stripped.
	 *
	 * @return array{private_pem:string,dns_value:string}
	 * @throws RuntimeException on an OpenSSL failure
	 */
	public static function generateKeypair(): array {
		$res = openssl_pkey_new(array(
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		));
		if ($res === false) {
			throw new RuntimeException('DKIM keypair generation failed (OpenSSL): ' . openssl_error_string());
		}
		$private_pem = '';
		if (!openssl_pkey_export($res, $private_pem)) {
			throw new RuntimeException('DKIM private key export failed (OpenSSL): ' . openssl_error_string());
		}
		$details = openssl_pkey_get_details($res);
		if ($details === false || empty($details['key'])) {
			throw new RuntimeException('DKIM public key extraction failed (OpenSSL).');
		}
		$p = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $details['key']);
		return array(
			'private_pem' => $private_pem,
			'dns_value'   => 'v=DKIM1; k=rsa; p=' . $p,
		);
	}

	/**
	 * Does a signature made with $private_pem verify against the DKIM record
	 * $published (the TXT value as DNS serves it)? Null when it does, else why not.
	 *
	 * The send-protection check compares the stored public text with DNS; this
	 * proves the key itself. A sealed key that does not match its record would
	 * have every message fail DKIM the moment strict DMARC demands it.
	 */
	public static function proveKeyMatchesRecord(string $private_pem, string $published): ?string {
		if (!preg_match('/(?:^|;)\s*p\s*=\s*([A-Za-z0-9+\/=\s]+)/', $published, $m)
				|| trim($m[1]) === '') {
			return 'The published DKIM record carries no public key.';
		}
		$b64 = preg_replace('/\s+/', '', $m[1]);
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($b64, 64, "\n") . "-----END PUBLIC KEY-----\n";
		$public = @openssl_pkey_get_public($pem);
		if ($public === false) {
			return 'The published DKIM record\'s public key does not read.';
		}
		$private = @openssl_pkey_get_private($private_pem);
		if ($private === false) {
			return 'The sealed signing key does not read.';
		}
		$message = 'joinery send-protection proof ' . bin2hex(random_bytes(16));
		$signature = '';
		if (!openssl_sign($message, $signature, $private, OPENSSL_ALGO_SHA256)) {
			return 'The sealed signing key could not sign.';
		}
		if (openssl_verify($message, $signature, $public, OPENSSL_ALGO_SHA256) !== 1) {
			return 'A signature made with your sealed key does not verify against the published DKIM record: '
				. 'the record is for a different key.';
		}
		return null;
	}

	/**
	 * The sealed key's plaintext for its owner, while their vault is open, or
	 * null. For proving the key before protection is switched on; sending goes
	 * through resolveFor(), which refuses an unprotected domain.
	 */
	public static function openSealedKey(InboundEmailDomain $domain): ?string {
		$sealed   = (string)$domain->get('ied_dkim_sealed_key');
		$owner_id = (int)$domain->get('ied_owner_usr_user_id');
		if ($sealed === '' || $owner_id <= 0) {
			return null;
		}
		$key = VaultUnlock::secretKey($owner_id);
		if ($key === null) {
			return null;
		}
		try {
			return (new VaultCrypto())->openItemDek($sealed, $key);
		} catch (Throwable $e) {
			error_log('MailboxDkimSigner: the sealed key for ' . $domain->get('ied_domain')
				. ' did not open: ' . $e->getMessage());
			return null;
		}
	}
}
