<?php
/** @joinery-test
 * name: app_unlock_vector
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 *
 * The answer a phone works out to open its person's Private content
 * (includes/AppUnlock.php), from fixed keys: the site, the iPhone app and the
 * Android app all have to get the same bytes from
 * tests/vault/fixtures/app_unlock_vectors.json.
 *
 * Three cases: with the security chip's part, without it, and with a chip part
 * that begins with a zero byte, which a big-integer library would drop.
 *
 * Build the file anew with: php tests/vault/app_unlock_vector_test.php build
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$file = __DIR__ . '/fixtures/app_unlock_vectors.json';
$private = function (string $class, string $method, array $args) { return (new ReflectionMethod($class, $method))->invokeArgs(null, $args); };
/** A P-256 key from its 32-byte number. */
$chip_key = function (string $d_hex) {
	return openssl_pkey_new(array('ec' => array('curve_name' => 'prime256v1', 'd' => hex2bin($d_hex))));
};

if (($argv[1] ?? '') === 'build') {
	$cases = array();
	foreach (array('with_chip' => false, 'without_chip' => null, 'chip_part_begins_with_zero' => true) as $name => $zero) {
		$d = function () { return openssl_pkey_get_details(openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1')))['ec']['d']; };
		$seed = random_bytes(32); $s = random_bytes(32); $eseed = random_bytes(64); $iv = random_bytes(12);
		$case = array('name' => $name, 'host' => 'example.test', 'key_id' => 4711, 'x_seed_hex' => bin2hex($seed),
			'x_public_b64' => base64_encode((new XWing())->publicKey($seed)), 's_hex' => bin2hex($s), 'seal_eseed_hex' => bin2hex($eseed), 'seal_iv_hex' => bin2hex($iv),
			'chip_private_hex' => '', 'chip_public_hex' => '', 'ephemeral_private_hex' => '', 'chip_ephemeral_hex' => '', 'z_hex' => '');
		if ($zero !== null) {
			$chip = str_pad($d(), 32, "\0", STR_PAD_LEFT);
			do {
				$e = str_pad($d(), 32, "\0", STR_PAD_LEFT);
				$z = openssl_pkey_derive(WebPushDriver::public_key_from_point(WebPushDriver::public_point($chip_key(bin2hex($chip)))), $chip_key(bin2hex($e)), 32);
			} while (($z[0] === "\0") !== $zero);
			$case['chip_private_hex'] = bin2hex($chip);
			$case['chip_public_hex'] = bin2hex(WebPushDriver::public_point($chip_key(bin2hex($chip))));
			$case['ephemeral_private_hex'] = bin2hex($e);
			$case['chip_ephemeral_hex'] = bin2hex(WebPushDriver::public_point($chip_key(bin2hex($e))));
			$case['z_hex'] = bin2hex($z);
		}
		$sealed = $private('SealedBox', 'sealV2With', array($s, base64_decode($case['x_public_b64']), AppUnlock::SEAL_SCOPE, $eseed, $iv));
		$case['sealed_b64'] = base64_encode($sealed);
		$case['sealed_sha256_hex'] = hash('sha256', $sealed);
		$case['kek_hex'] = bin2hex($private('AppUnlock', 'kek', array($s, hex2bin($case['z_hex']), $sealed, hex2bin($case['chip_ephemeral_hex']), $case['host'], $case['key_id'])));
		$cases[] = $case;
	}
	file_put_contents($file, json_encode(array('about' => 'The answer of a phone that opens Private content, from fixed keys. Built by tests/vault/app_unlock_vector_test.php; test keys only.',
		'seal_scope' => AppUnlock::SEAL_SCOPE, 'info' => AppUnlock::KEK_INFO . '{host}:{key_id}', 'salt' => 'SHA-256(sealed || chip_ephemeral)',
		'input' => 's || z', 'cases' => $cases), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

$v = json_decode((string)@file_get_contents($file), true);
check(is_array($v) && count($v['cases'] ?? array()) === 3, 'the vector file has its three cases');
foreach ($v['cases'] ?? array() as $case) {
	section($case['name']);
	$seed = hex2bin($case['x_seed_hex']);
	check(base64_encode((new XWing())->publicKey($seed)) === $case['x_public_b64'], 'the phone\'s public key is its seed\'s');
	$sealed = $private('SealedBox', 'sealV2With', array(hex2bin($case['s_hex']), base64_decode($case['x_public_b64']), $v['seal_scope'],
		hex2bin($case['seal_eseed_hex']), hex2bin($case['seal_iv_hex'])));
	check(base64_encode($sealed) === $case['sealed_b64'] && hash('sha256', $sealed) === $case['sealed_sha256_hex'], 'the site seals exactly these bytes');
	check(bin2hex(SealedBox::openV2($sealed, $seed, $v['seal_scope'])) === $case['s_hex'], 'and the phone opens them');
	$z = '';
	if ($case['chip_private_hex'] !== '') {
		$chip = $chip_key($case['chip_private_hex']);
		$z = openssl_pkey_derive(WebPushDriver::public_key_from_point(hex2bin($case['chip_ephemeral_hex'])), $chip, 32);
		check(bin2hex(WebPushDriver::public_point($chip)) === $case['chip_public_hex'] && bin2hex($z) === $case['z_hex'], 'the chip agrees the same bytes from its side');
		check(bin2hex(openssl_pkey_derive(WebPushDriver::public_key_from_point(hex2bin($case['chip_public_hex'])), $chip_key($case['ephemeral_private_hex']), 32)) === $case['z_hex'],
			'as the site does from its own');
	}
	check((strncmp($case['z_hex'], '00', 2) === 0) === ($case['name'] === 'chip_part_begins_with_zero'), 'the zero byte is where the case says');
	check(bin2hex(hash_hkdf('sha256', hex2bin($case['s_hex']) . $z, 32, 'joinery-app-unlock-v1:' . $case['host'] . ':' . $case['key_id'],
		hash('sha256', $sealed . hex2bin($case['chip_ephemeral_hex']), true))) === $case['kek_hex'], 'the written rule gives the answer');
	check(bin2hex($private('AppUnlock', 'kek', array(hex2bin($case['s_hex']), $z, $sealed, hex2bin($case['chip_ephemeral_hex']), $case['host'], $case['key_id']))) === $case['kek_hex'],
		'and so does the site');
}

harness_finish();
?>
