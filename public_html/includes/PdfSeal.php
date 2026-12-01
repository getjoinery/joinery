<?php
/**
 * PdfSeal - this site's PDF sealing identity, and the signing itself.
 *
 * A sealed PDF carries a signature over every byte of the file, so any later
 * change to it is detectable. The certificate is the site's own, made here:
 * a PDF reader reports the seal as valid and its issuer as not trusted. There
 * is no trusted timestamp, so a seal reads as expired once its certificate's
 * validity is over.
 *
 * The identity (certificate and private key, PEM) lives in the sealed setting
 * `pdf_seal_identity`. It is minted by update_database through
 * provisionIdentity() and renewed there when under a year remains; no request
 * mints one. Every certificate ever minted is kept, public part only, in
 * PdfSealCertificate, so isOurs() still recognises a seal made before a
 * renewal.
 *
 * The key never enters the subprocess that parses PDFs. PdfComposer leaves
 * room for the signature and answers the document with that room closed up;
 * apply() checks the answer's byte range, signs those bytes, and writes the
 * signature into the room. No PDF is parsed here.
 *
 * The only file that names the library's signing classes
 * (Com\Tecnick\Pdf\Sign).
 *
 * See docs/pdf_writer.md.
 *
 * @version 1.0
 */
class PdfSeal {

	const SETTING = 'pdf_seal_identity';
	/** How long a minted certificate is valid, in days. */
	const VALID_DAYS = 3650;
	/** Renew when less than this remains, in seconds (a year). */
	const RENEW_SECONDS = 31536000;
	/** The smallest and largest room for a signature apply() accepts, in bytes of the file. */
	const MIN_GAP = 4;
	const MAX_GAP = 65536;

	/** @var array|false|null the opened identity; false once known unusable */
	private static $identity = null;

	/**
	 * The live identity, or null when this site has none it can use.
	 *
	 * @return array{certificate:string, key:string, fingerprint:string, valid_to:int, name:string}|null
	 */
	public static function identity(): ?array {
		if (is_array(self::$identity)) return self::$identity;
		if (self::$identity === false) return null;
		self::$identity = false;
		$blob = self::readBlob();
		if ($blob === null) return null;
		$found = self::open($blob);
		if ($found === null) return null;
		return self::$identity = $found;
	}

	/** Whether this site can seal now. */
	public static function usable(): bool {
		return self::identity() !== null;
	}

	/** SHA-256 of a PEM certificate's DER bytes, lowercase hex; null when it is not a certificate. */
	public static function fingerprint(string $pem): ?string {
		$der = self::der($pem);
		return $der === null ? null : hash('sha256', $der);
	}

	/**
	 * Whether a certificate with this fingerprint is, or ever was, this
	 * site's sealing certificate.
	 */
	public static function isOurs(string $fingerprint): bool {
		$fingerprint = strtolower(trim($fingerprint));
		if (!preg_match('/^[0-9a-f]{64}$/', $fingerprint)) return false;
		$live = self::identity();
		if ($live !== null && hash_equals($live['fingerprint'], $fingerprint)) return true;
		try {
			$q = DbConnector::get_instance()->get_db_link()->prepare(
				'SELECT 1 FROM psc_pdf_seal_certificates WHERE psc_fingerprint = ?');
			$q->execute(array($fingerprint));
			return $q->fetchColumn() !== false;
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * Seal a document PdfComposer prepared.
	 *
	 * $prepared is the finished file with the signature's room closed up: the
	 * bytes before the room and the bytes after it, joined. $range is the
	 * finished file's byte range [a, b, c, d]: b bytes from a, then the room
	 * of c - b bytes, then d bytes. Both came from a subprocess that parsed a
	 * stranger's file, so the range is checked against the bytes before
	 * anything is signed: with a = 0 and b + d the whole of $prepared, the
	 * signature covers every byte given, and the only bytes it does not cover
	 * are the room, which is written here.
	 *
	 * @param array|null $identity an identity to seal with instead of the site's (identity()'s shape)
	 * @return array{ok:bool, bytes:?string, fingerprint:?string, detail:?string}
	 */
	public static function apply(string $prepared, array $range, ?array $identity = null): array {
		$fail = function (string $why): array {
			return array('ok' => false, 'bytes' => null, 'fingerprint' => null, 'detail' => $why);
		};
		$range = array_values($range);
		if (count($range) !== 4) return $fail('the byte range is not four numbers');
		foreach ($range as $n) {
			if (!is_int($n) || $n < 0) return $fail('the byte range is not four non-negative whole numbers');
		}
		list($a, $b, $c, $d) = $range;
		if ($a !== 0) return $fail('the byte range does not start at the first byte');
		if ($b + $d !== strlen($prepared)) return $fail('the byte range does not cover the document exactly');
		$gap = $c - $b;
		if ($gap < self::MIN_GAP || $gap > self::MAX_GAP || $gap % 2 !== 0) {
			return $fail('the room left for the signature is not a usable size');
		}

		// The room must be where a signature goes. A range that lies about
		// that cannot make a false seal (the signature is over every byte
		// given), only one that does not verify, delivered as done.
		if (!preg_match('/\/Contents\s*$/', substr($prepared, max(0, $b - 32), min(32, $b))) || strpos($prepared, '/ByteRange') === false) {
			return $fail('the byte range does not point at a signature\'s place');
		}

		$identity = $identity ?? self::identity();
		if ($identity === null) return $fail('this site has no sealing identity yet (update_database mints it)');
		$der = self::der((string)($identity['certificate'] ?? ''));
		$key = @openssl_pkey_get_private((string)($identity['key'] ?? ''));
		if ($der === null || $key === false) return $fail('the sealing identity could not be read');

		try {
			require_once(PathHelper::getComposerAutoloadPath());
			$signer = new \Com\Tecnick\Pdf\Sign\Signer();
			$cms = $signer->sign($prepared, $der, $key, array(),
				new \Com\Tecnick\Pdf\Sign\Config('pades-b-b', 'sha256', 2), time());
		} catch (Throwable $e) {
			return $fail('signing failed: ' . substr((string)preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160));
		}
		$hex = bin2hex((string)$cms);
		$room = $gap - 2; // less the two brackets
		if ($hex === '' || strlen($hex) > $room) return $fail('the signature does not fit the room left for it');

		$sealed = substr($prepared, 0, $b);
		$sealed .= '<' . str_pad($hex, $room, '0') . '>';
		$sealed .= substr($prepared, $b);
		return array('ok' => true, 'bytes' => $sealed, 'fingerprint' => hash('sha256', $der), 'detail' => null);
	}

	/**
	 * Mint the identity if the site has none, and renew it when under a year
	 * remains. Called from update_database (cold) and as the sealed-secret
	 * reconciler's reprovision recipe, which clears a value that cannot be
	 * opened first. A value another process wrote in the meantime is kept:
	 * the first mint fills an empty row only, and a renewal replaces exactly
	 * the value it read. A new identity retires nothing: every sealed PDF
	 * carries its own certificate, and the old one stays in PdfSealCertificate.
	 *
	 * @param ?int $now the time to judge renewal at (tests)
	 * @return bool true once a usable identity exists
	 */
	public static function provisionIdentity(?int $now = null): bool {
		$now = $now ?? time();
		$blob = self::readBlob();
		if ($blob !== null) {
			$live = self::open($blob);
			if ($live === null) {
				// Cannot be opened here: the reconciler's to clear, not ours.
				self::$identity = null;
				return false;
			}
			if ($live['valid_to'] - $now > self::RENEW_SECONDS) {
				self::record($live['certificate']);
				self::$identity = null;
				return true;
			}
		}

		return self::install($blob);
	}

	/**
	 * Mint an identity and put it in place of the stored value this caller
	 * judged ($judged; null for an empty row). The write names that value: if
	 * another process got there first, its identity stands and this one is
	 * dropped, certificate row and all.
	 */
	private static function install(?string $judged): bool {
		$minted = self::mint(self::siteHost());
		if ($minted === null) {
			error_log('PdfSeal: could not mint a sealing certificate: ' . (string)openssl_error_string());
			self::$identity = null;
			return self::identity() !== null;
		}
		$sealed = (new SecretBox())->seal(self::SETTING, (string)json_encode($minted));
		$dblink = DbConnector::get_instance()->get_db_link();
		if ($judged === null) {
			// Fill the seeded empty row, or insert one; never over a value
			// another process minted first.
			$q = $dblink->prepare(
				"INSERT INTO stg_settings
					(stg_name, stg_value, stg_usr_user_id, stg_create_time, stg_update_time, stg_group_name)
				 VALUES (?, ?, 1, NOW(), NOW(), 'general')
				 ON CONFLICT (stg_name) DO UPDATE
					SET stg_value = EXCLUDED.stg_value, stg_update_time = NOW()
					WHERE stg_settings.stg_value IS NULL OR stg_settings.stg_value = ''"
			);
			$q->execute(array(self::SETTING, $sealed));
		} else {
			// A renewal replaces exactly the value it judged; if another
			// process renewed first, its identity stands.
			$q = $dblink->prepare(
				'UPDATE stg_settings SET stg_value = ?, stg_update_time = NOW() WHERE stg_name = ? AND stg_value = ?');
			$q->execute(array($sealed, self::SETTING, $judged));
		}
		if (self::readBlob() === $sealed) {
			self::record($minted['certificate'], true);
		}
		self::$identity = null;
		return self::identity() !== null;
	}

	/**
	 * A new certificate and key: EC P-256, self-made, named for the host.
	 * The name is a label no reader trusts; the fingerprint is the identity.
	 *
	 * @return array{certificate:string, key:string}|null PEM
	 */
	public static function mint(string $host, ?int $days = null): ?array {
		$key = @openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		if ($key === false) return null;
		$host = substr((string)preg_replace('/[^A-Za-z0-9.-]/', '', $host), 0, 40);
		if ($host === '') $host = 'site';
		$csr = @openssl_csr_new(array('commonName' => $host . ' document seal'), $key, array('digest_alg' => 'sha256'));
		if ($csr === false || $csr === true) return null;
		$cert = @openssl_csr_sign($csr, null, $key, $days ?? self::VALID_DAYS, array('digest_alg' => 'sha256'),
			random_int(1, PHP_INT_MAX));
		if ($cert === false) return null;
		$cert_pem = '';
		$key_pem = '';
		if (!@openssl_x509_export($cert, $cert_pem) || !@openssl_pkey_export($key, $key_pem)) return null;
		return array('certificate' => $cert_pem, 'key' => $key_pem);
	}

	/** An identity from PEM parts, in identity()'s shape; null when the two are not one usable pair. */
	public static function fromPem(string $certificate, string $key): ?array {
		$der = self::der($certificate);
		$parsed = @openssl_x509_parse($certificate);
		$private = @openssl_pkey_get_private($key);
		if ($der === null || !is_array($parsed) || $private === false) return null;
		if (!@openssl_x509_check_private_key($certificate, $private)) return null;
		return array(
			'certificate' => $certificate,
			'key' => $key,
			'fingerprint' => hash('sha256', $der),
			'valid_from' => (int)($parsed['validFrom_time_t'] ?? 0),
			'valid_to' => (int)($parsed['validTo_time_t'] ?? 0),
			'name' => (string)($parsed['subject']['CN'] ?? ''),
		);
	}

	/** Forget the opened identity, so the next identity() reads the setting again. */
	public static function forget(): void {
		self::$identity = null;
	}

	// ── inside ───────────────────────────────────────────────────────────────

	/** The identity a stored value holds, or null when it cannot be opened or is not one. */
	private static function open(string $blob): ?array {
		$opened = (new SecretBox())->open($blob);
		if ($opened['value'] === null) return null;
		$pair = json_decode((string)$opened['value'], true);
		if (!is_array($pair) || empty($pair['certificate']) || empty($pair['key'])) return null;
		return self::fromPem((string)$pair['certificate'], (string)$pair['key']);
	}

	private static function readBlob(): ?string {
		$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
		$q->execute(array(self::SETTING));
		$blob = $q->fetchColumn();
		return ($blob === false || $blob === null || $blob === '') ? null : (string)$blob;
	}

	/**
	 * Keep a certificate's row. With $retire_others, every other row still
	 * live is marked retired: this one has just replaced them.
	 */
	private static function record(string $certificate, bool $retire_others = false): void {
		$der = self::der($certificate);
		$parsed = @openssl_x509_parse($certificate);
		if ($der === null || !is_array($parsed)) return;
		$fingerprint = hash('sha256', $der);
		try {
			$dblink = DbConnector::get_instance()->get_db_link();
			$q = $dblink->prepare(
				'INSERT INTO psc_pdf_seal_certificates
					(psc_fingerprint, psc_certificate, psc_valid_from, psc_valid_to, psc_minted_time)
				 VALUES (?, ?, ?, ?, NOW())
				 ON CONFLICT (psc_fingerprint) DO NOTHING');
			$q->execute(array($fingerprint, $certificate,
				gmdate('Y-m-d H:i:s', (int)($parsed['validFrom_time_t'] ?? 0)),
				gmdate('Y-m-d H:i:s', (int)($parsed['validTo_time_t'] ?? 0))));
			if ($retire_others) {
				$q = $dblink->prepare(
					'UPDATE psc_pdf_seal_certificates SET psc_retired_time = NOW()
					 WHERE psc_fingerprint <> ? AND psc_retired_time IS NULL');
				$q->execute(array($fingerprint));
			}
		} catch (Throwable $e) {
			error_log('PdfSeal: could not record the sealing certificate: ' . $e->getMessage());
		}
	}

	/** A PEM certificate's DER bytes. */
	private static function der(string $pem): ?string {
		if (!preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) return null;
		$der = base64_decode((string)preg_replace('/\s+/', '', $m[1]), true);
		return ($der === false || $der === '') ? null : $der;
	}

	/** The site's host, for the certificate's name. */
	private static function siteHost(): string {
		$host = parse_url((string)LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST);
		return is_string($host) ? $host : '';
	}
}
