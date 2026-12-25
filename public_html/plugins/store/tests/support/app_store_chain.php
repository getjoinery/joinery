<?php
/**
 * A certificate chain shaped as the one Apple signs App Store receipts with,
 * made here for the suites that hand AppStoreHelper a signed payload: a root, an
 * intermediate marked for receipt certificates that may sign others ("CA:TRUE,
 * pathlen:0", as Apple's reads), and a leaf marked for signing receipts.
 *
 * $shape makes it look like something else a paid developer can be given:
 *   leaf / intermediate : the marker each carries ('' for none)
 *   ca                  : whether the intermediate may sign others
 *   length              : 2 (the root signs the leaf) or 4 (one more under the leaf)
 *
 * Requires tests/lib/harness.php, booted.
 *
 * @return array{root_pem: string, leaf_pem: string, leaf_key: OpenSSLAsymmetricKey, x5c: string[]}
 */
function asc_chain(array $shape = array()): array {
	$shape += array('leaf' => '1.2.840.113635.100.6.11.1', 'intermediate' => '1.2.840.113635.100.6.2.1', 'ca' => true, 'length' => 3);
	$marker = function (string $oid): string { return $oid === '' ? '' : $oid . " = ASN1:NULL\n"; };
	$file = harness_scratch_dir('app_store_chain') . '/' . bin2hex(random_bytes(4)) . '.cnf';
	file_put_contents($file, "[req]\ndistinguished_name = dn\n[dn]\n"
		. "[root]\nbasicConstraints = critical,CA:TRUE\n"
		. "[intermediate]\nbasicConstraints = critical," . ($shape['ca'] ? 'CA:TRUE,pathlen:0' : 'CA:FALSE') . "\n" . $marker($shape['intermediate'])
		. "[leaf]\nbasicConstraints = critical,CA:FALSE\n" . $marker($shape['leaf'])
		. "[extra]\nbasicConstraints = critical,CA:FALSE\n" . $marker('1.2.840.113635.100.6.11.1'));
	$pem = array();
	$under = null; // the certificate and key the next one is signed with
	$key = null;
	$make = function (string $kind) use (&$pem, &$under, &$key, $file) {
		$options = array('config' => $file, 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 384,
			'curve_name' => 'prime256v1', 'x509_extensions' => $kind);
		$own = openssl_pkey_new($options);
		$request = openssl_csr_new(array('CN' => 'Test ' . $kind), $own, $options);
		$certificate = openssl_csr_sign($request, $under, $key ?? $own, 30, $options, random_int(1, PHP_INT_MAX));
		openssl_x509_export($certificate, $text);
		array_unshift($pem, $text);
		$under = $certificate;
		$key = $own;
	};
	$make('root');
	$root_pem = $pem[0];
	if ($shape['length'] > 2) { $make('intermediate'); }
	$make('leaf');
	if ($shape['length'] > 3) { $make('extra'); }
	return array('root_pem' => $root_pem, 'leaf_pem' => $pem[0], 'leaf_key' => $key,
		'x5c' => array_map(function (string $text): string { return preg_replace('/-----[^-]+-----|\s+/', '', $text); }, $pem));
}
