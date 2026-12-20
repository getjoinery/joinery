<?php
/**
 * /.well-known/assetlinks.json — the Android apps this site vouches for.
 *
 * Android lets an app use this site's passkeys only when this file names the
 * app's package and the SHA-256 fingerprint of its signing certificate with
 * the get_login_creds relation. Built from passkey_android_apps, the same
 * list PasskeyService accepts app origins from, so the file and the verifier
 * agree. An empty list answers [] (docs/passkeys.md, App sign-in).
 *
 * A route handler, not a view: a file in views/ is also a page at its own
 * name (/assetlinks), which this must not be.
 *
 * @version 1.1 - carries no cookie: the answer is the same for everyone and caches keep it
 * @version 1.0
 */

$statements = array();
foreach (PasskeyService::androidApps() as $app) {
	$statements[] = array(
		'relation' => array('delegate_permission/common.get_login_creds'),
		'target'   => array(
			'namespace'                => 'android_app',
			'package_name'             => $app['package'],
			'sha256_cert_fingerprints' => $app['sha256'],
		),
	);
}

header_remove('Set-Cookie');
header('Content-Type: application/json');
header('Cache-Control: public, max-age=3600');
echo json_encode($statements, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
exit;
