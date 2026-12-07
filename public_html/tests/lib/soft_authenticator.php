<?php
/**
 * A software passkey authenticator for tests: ES256 and RS256 keys, `none`
 * attestation objects in CBOR, and assertions signed exactly as a browser and
 * an authenticator would. Used by tests/account_security/passkey_ceremony_test.php
 * and plugins/sign/tests/sign_passkey_test.php.
 *
 * Not a test: it has no header and runs nothing.
 *
 * @version 1.0
 */

// ── encoding helpers ─────────────────────────────────────────────────────────

function pkt_b64u(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
function pkt_b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** A CBOR head: major type and argument, shortest form. */
function cbor_head(int $major, int $n): string {
	$m = $major << 5;
	if ($n < 24) return chr($m | $n);
	if ($n < 0x100) return chr($m | 24) . chr($n);
	if ($n < 0x10000) return chr($m | 25) . pack('n', $n);
	return chr($m | 26) . pack('N', $n);
}
function cbor_int(int $i): string { return $i >= 0 ? cbor_head(0, $i) : cbor_head(1, -1 - $i); }
function cbor_bytes(string $b): string { return cbor_head(2, strlen($b)) . $b; }
function cbor_text(string $t): string { return cbor_head(3, strlen($t)) . $t; }
/** A map from [key, value] pairs of already-encoded CBOR, in the order given (so duplicates can be built). */
function cbor_map(array $pairs): string {
	$out = cbor_head(5, count($pairs));
	foreach ($pairs as $p) { $out .= $p[0] . $p[1]; }
	return $out;
}

// ── the software authenticator ───────────────────────────────────────────────

/**
 * One credential on a software authenticator. 'alg' is -7 (ES256) or -257
 * (RS256); the COSE key can be overridden to register a key we cannot sign
 * with (an RSA key with a forged exponent, say).
 */
class SoftKey {
	public $alg;
	public $key;
	public $id;
	public $counter = 0;
	public $cose_override = null;

	public function __construct(int $alg = -7, int $rsa_bits = 2048) {
		$this->alg = $alg;
		$this->key = $alg === -7
			? openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'))
			: openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $rsa_bits));
		$this->id = random_bytes(16);
	}

	public function cose(): string {
		if ($this->cose_override !== null) {
			return $this->cose_override;
		}
		$d = openssl_pkey_get_details($this->key);
		if ($this->alg === -7) {
			return cbor_map(array(
				array(cbor_int(1), cbor_int(2)), array(cbor_int(3), cbor_int(-7)), array(cbor_int(-1), cbor_int(1)),
				array(cbor_int(-2), cbor_bytes(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT))),
				array(cbor_int(-3), cbor_bytes(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))),
			));
		}
		return self::rsa_cose($d['rsa']['n'], $d['rsa']['e']);
	}

	public static function rsa_cose(string $n, string $e): string {
		return cbor_map(array(
			array(cbor_int(1), cbor_int(3)), array(cbor_int(3), cbor_int(-257)),
			array(cbor_int(-1), cbor_bytes($n)), array(cbor_int(-2), cbor_bytes($e)),
		));
	}

	public function sign(string $data): string {
		$sig = '';
		openssl_sign($data, $sig, $this->key, OPENSSL_ALGO_SHA256);
		return $sig;
	}
}

const FLAG_UP = 0x01;
const FLAG_UV = 0x04;
const FLAG_BE = 0x08;
const FLAG_BS = 0x10;
const FLAG_AT = 0x40;
const FLAG_ED = 0x80;

/** authData: rpIdHash, flags, counter, then attested data and an extension map when given. */
function pkt_auth_data(string $rp_id, int $flags, int $counter, ?string $attested = null, ?string $ext = null): string {
	return hash('sha256', $rp_id, true) . chr($flags) . pack('N', $counter) . ($attested ?? '') . ($ext ?? '');
}

function pkt_attested(SoftKey $k, ?string $cred_id = null): string {
	$cred_id = $cred_id ?? $k->id;
	return str_repeat("\0", 16) . pack('n', strlen($cred_id)) . $cred_id . $k->cose();
}

function pkt_client_data(string $type, string $challenge_b64u, string $origin, array $extra = array()): string {
	return json_encode(array_merge(array('type' => $type, 'challenge' => $challenge_b64u, 'origin' => $origin, 'crossOrigin' => false), $extra), JSON_UNESCAPED_SLASHES);
}

/**
 * A registration response for $options. $mut may change any part before it is
 * assembled: keys 'flags', 'client_extra', 'client_json', 'fmt', 'att_stmt',
 * 'att_object', 'auth_data', 'cred_id_in_auth', 'id', 'rawId', 'type',
 * 'raw_id_encoding' ('b64u' | 'std').
 */
function pkt_register_response(SoftKey $k, array $options, string $origin, string $rp_id, array $mut = array()): string {
	$flags = $mut['flags'] ?? (FLAG_UP | FLAG_UV | FLAG_AT);
	$auth = $mut['auth_data'] ?? pkt_auth_data($rp_id, $flags, $k->counter, pkt_attested($k, $mut['cred_id_in_auth'] ?? null));
	$att = $mut['att_object'] ?? cbor_map(array(
		array(cbor_text('fmt'), cbor_text($mut['fmt'] ?? 'none')),
		array(cbor_text('attStmt'), $mut['att_stmt'] ?? cbor_map(array())),
		array(cbor_text('authData'), cbor_bytes($auth)),
	));
	$cdj = $mut['client_json'] ?? pkt_client_data('webauthn.create', $options['challenge'], $origin, $mut['client_extra'] ?? array());
	$raw_id = $mut['rawId'] ?? pkt_b64u($k->id);
	$att_enc = pkt_b64u($att);
	if (($mut['raw_id_encoding'] ?? 'b64u') === 'std') {
		$raw_id = base64_encode(pkt_b64u_dec($raw_id));
		$att_enc = base64_encode($att);
	}
	return json_encode(array(
		'id' => $mut['id'] ?? pkt_b64u($k->id),
		'rawId' => $raw_id,
		'type' => $mut['type'] ?? 'public-key',
		'response' => array('clientDataJSON' => pkt_b64u($cdj), 'attestationObject' => $att_enc, 'transports' => array('internal')),
		'clientExtensionResults' => array('credProps' => array('rk' => true), 'prf' => array('enabled' => true)),
		'authenticatorAttachment' => 'platform',
	), JSON_UNESCAPED_SLASHES);
}

/**
 * An assertion response for $options. $mut keys: 'flags', 'client_extra',
 * 'client_json', 'auth_data', 'auth_suffix', 'signature' (raw bytes),
 * 'signature_field' (a JSON value placed as is), 'sign_over', 'user_handle'
 * (false = absent), 'id', 'rawId', 'type', 'prf' (bytes for prf.results.first),
 * 'drop', 'counter', 'raw_sig' (ES256 as r||s), 'signature_std' (a real
 * signature re-made until its standard base64 holds + or /, sent that way).
 */
function pkt_assert_response(SoftKey $k, array $options, string $origin, string $rp_id, ?string $user_handle, array $mut = array()): string {
	$k->counter = $mut['counter'] ?? ($k->counter + 1);
	$flags = $mut['flags'] ?? (FLAG_UP | FLAG_UV);
	$auth = $mut['auth_data'] ?? (pkt_auth_data($rp_id, $flags, $k->counter) . ($mut['auth_suffix'] ?? ''));
	$cdj = $mut['client_json'] ?? pkt_client_data('webauthn.get', $options['challenge'], $origin, $mut['client_extra'] ?? array());
	$sig = $mut['signature'] ?? $k->sign($mut['sign_over'] ?? ($auth . hash('sha256', $cdj, true)));
	if (!empty($mut['raw_sig'])) {
		$sig = pkt_der_to_raw($sig);
	}
	if (!empty($mut['signature_std'])) {
		// ECDSA signatures differ every time: re-sign until the standard
		// encoding needs + or /, so only the encoding is wrong.
		while (strpbrk(base64_encode($sig), '+/') === false) {
			$sig = $k->sign($auth . hash('sha256', $cdj, true));
		}
		$mut['signature_field'] = base64_encode($sig);
	}
	$response = array(
		'clientDataJSON' => pkt_b64u($cdj),
		'authenticatorData' => pkt_b64u($auth),
		'signature' => array_key_exists('signature_field', $mut) ? $mut['signature_field'] : pkt_b64u($sig),
	);
	$uh = array_key_exists('user_handle', $mut) ? $mut['user_handle'] : $user_handle;
	if ($uh !== false) {
		$response['userHandle'] = $uh;
	}
	foreach ((array)($mut['drop'] ?? array()) as $member) {
		unset($response[$member]);
	}
	$id = $mut['id'] ?? pkt_b64u($k->id);
	$out = array(
		'id' => $id,
		'rawId' => $mut['rawId'] ?? pkt_b64u($k->id),
		'type' => $mut['type'] ?? 'public-key',
		'response' => $response,
		'clientExtensionResults' => isset($mut['prf']) ? array('prf' => array('results' => array('first' => pkt_b64u($mut['prf'])))) : new stdClass(),
	);
	return json_encode($out, JSON_UNESCAPED_SLASHES);
}

/** An ECDSA DER signature as raw r || s. */
function pkt_der_to_raw(string $der): string {
	$pos = 2;
	$out = '';
	for ($i = 0; $i < 2; $i++) {
		$n = ord($der[$pos + 1]);
		$out .= str_pad(ltrim(substr($der, $pos + 2, $n), "\0"), 32, "\0", STR_PAD_LEFT);
		$pos += 2 + $n;
	}
	return $out;
}
