<?php
/**
 * PdfSeal - this site's PDF sealing identity, and the signing itself.
 *
 * A sealed PDF carries a signature over every byte of the file, so any later
 * change to it is detectable. The certificate is the site's own, made here:
 * a PDF reader reports the seal as valid and its issuer as not trusted.
 *
 * A seal can carry a timestamp: an outside service (RFC 3161, the setting
 * `pdf_seal_timestamp_url`) signs the SHA-256 of the seal's signature together
 * with the time on its own clock. The service is sent that one hash and never
 * the document. Its answer travels over plain http with most services, so
 * nothing in it is believed until its signature checks out and its certificate
 * traces to an authority this server trusts (stamp()). A seal asked for with a
 * timestamp is never made without one.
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
 * signature into the room. No PDF is parsed here. check() reads a seal's
 * signature back, handed to it apart from the PDF it came from.
 *
 * The only file that names the library's signing classes
 * (Com\Tecnick\Pdf\Sign).
 *
 * See docs/pdf_writer.md.
 *
 * @version 1.1 - timestamps, check(), certificates()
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
	/** The setting naming the timestamp service; empty for none. */
	const TIMESTAMP_SETTING = 'pdf_seal_timestamp_url';
	/** Seconds one try at the timestamp service may take; it is tried twice. */
	const TIMESTAMP_SECONDS = 8;
	/** OpenSSL's purpose number for a timestamping certificate. */
	const PURPOSE_TIMESTAMP = 9;
	const OID_SHA256 = '2.16.840.1.101.3.4.2.1';

	/** @var array|false|null the opened identity; false once known unusable */
	private static $identity = null;
	/** @var callable|null test substitute for the timestamp service: fn(string $url, string $request): string */
	private static $timestamp_transport = null;
	/** @var string[] test substitute for the authorities this server trusts: CA files */
	private static $timestamp_roots = array();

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
	 * With $timestamp_url, the service there timestamps the seal's signature,
	 * and the seal is refused when it does not: `later` is true then, since
	 * the same call may well work in a few minutes.
	 *
	 * @param array|null $identity an identity to seal with instead of the site's (identity()'s shape)
	 * @param string $timestamp_url the timestamp service to ask (timestampUrl()), or '' for a seal with no timestamp
	 * @return array{ok:bool, bytes:?string, fingerprint:?string, detail:?string, later:bool, timestamp:?array{time:string, by:string}}
	 */
	public static function apply(string $prepared, array $range, ?array $identity = null, string $timestamp_url = ''): array {
		$fail = function (string $why, bool $later = false): array {
			return array('ok' => false, 'bytes' => null, 'fingerprint' => null, 'detail' => $why, 'later' => $later, 'timestamp' => null);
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

		$stamping = false;
		$timestamp = null;
		try {
			require_once(PathHelper::getComposerAutoloadPath());
			$signer = new \Com\Tecnick\Pdf\Sign\Signer();
			if ($timestamp_url === '') {
				$cms = $signer->sign($prepared, $der, $key, array(),
					new \Com\Tecnick\Pdf\Sign\Config('pades-b-b', 'sha256', 2), time());
			} else {
				$stamping = true;   // whose fault a failure is: the address first, then
				$client = new \Com\Tecnick\Pdf\Sign\Timestamp\Client(new \Com\Tecnick\Pdf\Sign\Timestamp\Config($timestamp_url));
				$stamping = false;  // the signing, then the service once it is asked
				$cms = $signer->sign($prepared, $der, $key, array(),
					new \Com\Tecnick\Pdf\Sign\Config('pades-b-t', 'sha256', 2), time(), $client,
					function (string $request) use ($timestamp_url, &$stamping): string {
						$stamping = true;
						return self::askTimestamp($timestamp_url, $request);
					});
				$timestamp = self::stamp((string)$cms, self::parts((string)$cms)['signature']);
			}
		} catch (Throwable $e) {
			$why = substr((string)preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160);
			if ($stamping) return $fail('the timestamp service ' . self::timestampHost($timestamp_url) . ' gave no timestamp that can be used: ' . $why, true);
			return $fail('signing failed: ' . $why);
		}
		$hex = bin2hex((string)$cms);
		$room = $gap - 2; // less the two brackets
		if ($hex === '' || strlen($hex) > $room) return $fail('the signature does not fit the room left for it');

		$sealed = substr($prepared, 0, $b);
		$sealed .= '<' . str_pad($hex, $room, '0') . '>';
		$sealed .= substr($prepared, $b);
		return array('ok' => true, 'bytes' => $sealed, 'fingerprint' => hash('sha256', $der), 'detail' => null, 'later' => false, 'timestamp' => $timestamp);
	}

	// ------------------------------------------------------------------
	// The timestamp
	// ------------------------------------------------------------------

	/** The timestamp service this site asks, or '' for none. */
	public static function timestampUrl(): string {
		return trim((string)Globalvars::get_instance()->get_setting(self::TIMESTAMP_SETTING, true, true));
	}

	/** A timestamp service's name, for people. */
	public static function timestampHost(string $url): string {
		$host = (string)parse_url($url, PHP_URL_HOST);
		return $host !== '' ? $host : 'named in the settings';
	}

	/**
	 * Substitute the timestamp service, for tests: what answers a request, and
	 * the CA files that stand for the authorities this server trusts.
	 */
	public static function useTimestampService(?callable $transport, array $roots = array()): void {
		self::$timestamp_transport = $transport;
		self::$timestamp_roots = $roots;
	}

	/** One RFC 3161 request, tried twice. The request is a hash and a random number, nothing else. */
	private static function askTimestamp(string $url, string $request): string {
		if (self::$timestamp_transport !== null) return (string)call_user_func(self::$timestamp_transport, $url, $request);
		$client = new SafeHttpClient(array('timeout' => self::TIMESTAMP_SECONDS, 'max_response_bytes' => 65536));
		for ($try = 1; ; $try++) {
			try {
				$response = $client->post($url, $request, array(
					'Content-Type' => 'application/timestamp-query',
					'Accept'       => 'application/timestamp-reply',
				));
				if ($response->status === 200) return $response->body;
				throw new SafeHttpException('it answered with status ' . $response->status);
			} catch (SafeHttpException $e) {
				if ($try >= 2) throw $e;
			}
		}
	}

	/**
	 * The timestamp on a seal's signature, believed only when it is over that
	 * signature, is signed by a timestamping certificate, and that certificate
	 * traces to an authority this server trusts. The certificates it carries
	 * are only links in the chain, never the authority.
	 *
	 * @param string $cms the seal's signature data
	 * @param string $signature the signature value in it
	 * @return array{time:string, by:string} UTC, 'Y-m-d H:i:s', and whose clock
	 * @throws Throwable saying what does not hold
	 */
	private static function stamp(string $cms, string $signature): array {
		$asn1 = new \Com\Tecnick\Pdf\Sign\Cms\Asn1();
		$certificates = new \Com\Tecnick\Pdf\Sign\Cms\Certificate($asn1);
		$tokens = $certificates->signatureTimestampTokens($cms);
		if (count($tokens) !== 1) throw new RuntimeException('the seal carries ' . count($tokens) . ' timestamps');
		$token = $tokens[0];
		$leaf = (new \Com\Tecnick\Pdf\Sign\Cms\SignedDataVerifier($asn1, $certificates, null, false, true))->verify($token);

		$links = '';
		foreach ($certificates->fromSignedData($token) as $der) $links .= self::pem($der);
		$file = tempnam(sys_get_temp_dir(), 'jyts');
		if ($file === false || file_put_contents($file, $links) === false) throw new RuntimeException('its certificates could not be checked');
		try {
			$trusted = openssl_x509_checkpurpose(self::pem($leaf), self::PURPOSE_TIMESTAMP, self::$timestamp_roots, $file);
		} finally {
			@unlink($file);
			while (openssl_error_string() !== false);
		}
		if ($trusted !== true) throw new RuntimeException('its certificate does not trace to an authority this server trusts');

		// TSTInfo: version, policy, messageImprint, serialNumber, genTime, ...
		$offset = 0;
		list($type, $content) = $certificates->encapsulatedContent($certificates->signedDataContent($token), $offset);
		if ($type !== $asn1->encodeObjectIdentifier(\Com\Tecnick\Pdf\Sign\Cms\Oid::TST_INFO)) throw new RuntimeException('it is not a timestamp');
		$at = 0;
		$info = $asn1->readTlv($content, $at)['value'];
		$at = 0;
		$asn1->readTlv($info, $at);
		$asn1->readTlv($info, $at);
		$imprint = $asn1->readTlv($info, $at)['value'];
		$asn1->readTlv($info, $at);
		$time = $asn1->decodeGeneralizedTime($asn1->readTlv($info, $at)['value'], true);
		$at = 0;
		$algorithm = $asn1->decodeAlgorithmIdentifier($asn1->readTlv($imprint, $at)['raw'], 'timestamp');
		if ($algorithm !== self::OID_SHA256 || !hash_equals(hash('sha256', $signature, true), $asn1->readTlv($imprint, $at)['value'])) {
			throw new RuntimeException('it is a timestamp of something else');
		}

		$subject = (array)(openssl_x509_parse(self::pem($leaf))['subject'] ?? array());
		$by = $subject['O'] ?? $subject['CN'] ?? '';
		$by = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub((string)(is_array($by) ? reset($by) : $by), 'UTF-8')));
		return array('time' => gmdate('Y-m-d H:i:s', $time), 'by' => mb_substr($by !== '' ? $by : 'an unnamed service', 0, 120, 'UTF-8'));
	}

	// ------------------------------------------------------------------
	// Reading a seal back
	// ------------------------------------------------------------------

	/**
	 * What a signature taken from a PDF says, checked against the SHA-256 of
	 * the bytes it claims to cover. The PDF itself is not needed: whoever
	 * holds it finds the signature and hashes the bytes.
	 *
	 * `ours`: this site's own key made the signature, with a certificate it
	 * uses now or once used. A certificate anyone can copy is not enough, and
	 * neither is one that only carries this site's name. `holds`: and it is
	 * over exactly those bytes. `timestamp` is null for a seal with none, or
	 * with one that does not hold.
	 *
	 * @param string $cms the signature data, with no padding after it
	 * @param string $content_sha256 lowercase hex
	 * @return array{ours:bool, holds:bool, fingerprint:?string, timestamp:?array{time:string, by:string}}
	 */
	public static function check(string $cms, string $content_sha256): array {
		$out = array('ours' => false, 'holds' => false, 'fingerprint' => null, 'timestamp' => null);
		if ($cms === '' || strlen($cms) > self::MAX_GAP / 2) return $out;
		try {
			require_once(PathHelper::getComposerAutoloadPath());
			$parts = self::parts($cms);
		} catch (Throwable $e) {
			return $out;   // not a signature of the kind a seal is
		}
		foreach ($parts['certificates'] as $der) {
			$fingerprint = hash('sha256', $der);
			if (!self::isOurs($fingerprint)) continue;
			try {
				(new \Com\Tecnick\Pdf\Sign\Cms\SignatureVerifier())->verify($parts['signed'], $parts['algorithm'], $parts['signature'], $der, 'sha256');
			} catch (Throwable $e) {
				continue;   // our certificate, copied beside a signature our key did not make
			}
			$out['ours'] = true;
			$out['fingerprint'] = $fingerprint;
			$out['holds'] = hash_equals($parts['digest'], strtolower($content_sha256));
			try {
				$out['timestamp'] = self::stamp($cms, $parts['signature']);
			} catch (Throwable $e) {
				$out['timestamp'] = null;
			}
			return $out;
		}
		return $out;
	}

	/**
	 * A signature's parts: what was signed, how, the signature, the SHA-256 it
	 * names, and the certificates beside it. Checks nothing.
	 *
	 * @return array{certificates:string[], signed:string, algorithm:string, signature:string, digest:string}
	 * @throws Throwable when it is not a signature of the kind a seal is
	 */
	private static function parts(string $cms): array {
		$asn1 = new \Com\Tecnick\Pdf\Sign\Cms\Asn1();
		$certificates = new \Com\Tecnick\Pdf\Sign\Cms\Certificate($asn1);
		$data = $certificates->signedDataContent($cms);
		$offset = 0;
		$certificates->encapsulatedContent($data, $offset, true);
		$signers = $certificates->signerInfos($data, $offset);
		if (count($signers) !== 1) throw new RuntimeException('it has ' . count($signers) . ' signers');

		// SignerInfo: version, sid, digestAlgorithm, signedAttrs [0], signatureAlgorithm, signature, ...
		$info = $signers[0];
		$at = 0;
		$asn1->readTlv($info, $at);
		$asn1->readTlv($info, $at);
		$hash = $asn1->decodeAlgorithmIdentifier($asn1->readTlv($info, $at)['raw'], 'digest');
		$attributes = $asn1->readTlv($info, $at);
		$algorithm = $asn1->readTlv($info, $at)['raw'];
		$signature = $asn1->readTlv($info, $at);
		if ($hash !== self::OID_SHA256 || $attributes['tag'] !== 0xA0 || $signature['tag'] !== 0x04) throw new RuntimeException('it is not a seal');

		$wanted = $asn1->encodeObjectIdentifier(\Com\Tecnick\Pdf\Sign\Cms\Oid::MESSAGE_DIGEST);
		$digest = '';
		for ($at = 0; $at < strlen($attributes['value']); ) {
			$attribute = $asn1->readTlv($attributes['value'], $at)['value'];
			$in = 0;
			if ($asn1->readTlv($attribute, $in)['raw'] !== $wanted) continue;
			$set = $asn1->readTlv($attribute, $in)['value'];
			$in = 0;
			$digest = bin2hex($asn1->readTlv($set, $in)['value']);
		}
		if (strlen($digest) !== 64) throw new RuntimeException('it names no SHA-256');
		return array(
			'certificates' => array_values($certificates->fromSignedData($cms)),
			// Carried as [0], signed as the SET OF it stands for.
			'signed'       => "\x31" . $asn1->encodeLength(strlen($attributes['value'])) . $attributes['value'],
			'algorithm'    => $algorithm,
			'signature'    => $signature['value'],
			'digest'       => $digest,
		);
	}

	/**
	 * Every certificate this site has sealed with, newest first: what a
	 * stranger compares a seal's certificate with.
	 *
	 * @return array<int, array{fingerprint:string, from:string, to:string, live:bool}> times are UTC
	 */
	public static function certificates(): array {
		$live = self::identity();
		$out = array();
		foreach (new MultiPdfSealCertificate(array(), array('psc_pdf_seal_certificate_id' => 'DESC')) as $row) {
			$fingerprint = (string)$row->get('psc_fingerprint');
			$out[] = array(
				'fingerprint' => $fingerprint,
				'from'        => (string)$row->get('psc_valid_from'),
				'to'          => (string)$row->get('psc_valid_to'),
				'live'        => $live !== null && hash_equals($live['fingerprint'], $fingerprint),
			);
		}
		return $out;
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

	/** A certificate's DER bytes as PEM. */
	private static function pem(string $der): string {
		return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
	}

	/** The site's host, for the certificate's name. */
	private static function siteHost(): string {
		$host = parse_url((string)LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST);
		return is_string($host) ? $host : '';
	}
}
