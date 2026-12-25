<?php
/** @joinery-test
 * name: signed_urls
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/data/files_class.php, public_html/includes/RouteHelper.php]
 */
/**
 * Signed URL functional test (docs/file_signed_urls.md).
 *
 * Creates a private file, mints signed URLs, and fetches them over HTTP with
 * no session: valid signature serves, expired/tampered/size-swapped fall back
 * to the ownership gate (404 for a stranger), and signed responses carry
 * Cache-Control: private, no-store. Owner access is asserted at the model
 * layer (is_viewable). An uploaded script never goes out with a script's type,
 * by whatever address: a page's <script> tag would run it. Self-cleaning: the fixture file is permanently
 * deleted in the finally block.
 *
 * Usage: php signed_urls_test.php [base_url] [origin_ip]
 * Defaults target the site this code serves, pinned to its origin IP (bypasses
 * Cloudflare so headers/status are the app's own).
 *
 * @version 1.2.1 - the type stored bytes are sent with
 * @version 1.2.0 - an original whose stored length is not the recorded one is not served (S101)
 * @version 1.1.1
 */

if (php_sapi_name() !== 'cli') {
	echo "This test must be run from the command line.\n";
	exit(1);
}

require_once(__DIR__ . '/../../lib/http.php');
harness_http_boot($argv);
harness_boot();

require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

/** GET a path with no cookies/session. Returns ['status','headers','body']. */
function http_get($path) {
	$r = harness_request('GET', $path, array('accept' => null));
	return array(
		'status'  => $r['status'],
		'headers' => $r['header_string'],
		'body'    => $r['body'],
	);
}

$file = null;
$scripts = array();
try {
	// ---- Fixture: a private file owned by user 1 -------------------------
	$bytes = 'signed-url-test-' . bin2hex(random_bytes(8));
	$name = 'signed_url_test_' . bin2hex(random_bytes(6)) . '.txt';
	$file = File::createFromBytes($bytes, $name, 'text/plain', 1, array('fil_private' => true));
	ok('fixture: private file created', $file && $file->key);

	// Sanity: unsigned anonymous request is denied (404, existing behavior).
	$plain_url = $file->get_url();
	$r = http_get($plain_url);
	ok('unsigned request without session is denied', $r['status'] == 404, 'status ' . $r['status']);

	// ---- Valid signature serves with no session --------------------------
	$signed = $file->mintSignedUrl('original', 120);
	$r = http_get($signed);
	ok('signed URL serves without session', $r['status'] == 200, 'status ' . $r['status']);
	ok('signed response body matches file bytes', $r['body'] === $bytes);
	ok('signed response is private, no-store',
		stripos($r['headers'], 'Cache-Control: private, no-store') !== false,
		trim($r['headers']) === '' ? 'no headers' : 'headers lack private, no-store');

	// ---- Tampered signature falls back to the gate (stranger: 404) -------
	$tampered = preg_replace_callback('/(sig=)([0-9a-f])/', function ($m) {
		return $m[1] . ($m[2] === '0' ? '1' : '0');
	}, $signed, 1);
	$r = http_get($tampered);
	ok('tampered signature is denied', $r['status'] == 404, 'status ' . $r['status']);

	// ---- Extended expiry breaks the signature -----------------------------
	parse_str(parse_url($signed, PHP_URL_QUERY), $q);
	$extended = parse_url($signed, PHP_URL_PATH) . '?expires=' . ($q['expires'] + 86400) . '&sig=' . $q['sig'];
	$r = http_get($extended);
	ok('extended expiry is denied', $r['status'] == 404, 'status ' . $r['status']);

	// ---- Expired signature falls back to the gate -------------------------
	// Sign a past expiry directly rather than sleeping out a freshly minted
	// one: the expiry branch runs before the signature compare, so what it
	// needs is a *correctly signed* URL whose timestamp is already gone.
	$past = time() - 10;
	$sign_key = new ReflectionMethod('File', '_get_signing_key');
	$sign_payload = new ReflectionMethod('File', '_signed_url_payload');
	$past_sig = hash_hmac('sha256',
		$sign_payload->invoke($file, 'original', $past), $sign_key->invoke(null, true));
	$short = parse_url($signed, PHP_URL_PATH) . '?expires=' . $past . '&sig=' . $past_sig;
	$r = http_get($short);
	ok('expired signature is denied', $r['status'] == 404, 'status ' . $r['status']);

	// ---- Size key is part of the signed material ---------------------------
	// Re-point an 'original' signature at a size path: signature no longer
	// matches, so the gate applies (404 for a stranger).
	$swapped = '/uploads/thumb/' . $name . '?expires=' . $q['expires'] . '&sig=' . $q['sig'];
	$r = http_get($swapped);
	ok('size-swapped signature is denied', $r['status'] == 404, 'status ' . $r['status']);

	// ---- Owner still passes the normal gate either way ---------------------
	$owner_session = new class {
		function get_user_id() { return 1; }
		function get_permission() { return 10; }
		function is_logged_in() { return true; }
	};
	ok('owner passes is_viewable regardless of signatures', $file->is_viewable($owner_session) == true);

	// ---- Cloud-private never-302 note --------------------------------------
	if ($file->storage_driver() === 'cloud') {
		$r = http_get($file->mintSignedUrl('original', 120));
		ok('cloud-private signed response streams (no redirect)', $r['status'] == 200);
	} else {
		echo "NOTE - fixture stored locally; cloud-private stream path exercised by code path parity (same gate variable)\n";
	}

	// ---- An original whose length is not the recorded one is not served (S101)
	// Cut or emptied in the store, it would go out short with a 200, and an
	// end-to-end reader cannot tell a copy cut after a whole piece from the file.
	// A server fault, not a 404: a sync client reads a 404 on a link as gone and
	// asks again at once, for ever.
	$stored = $file->storage_driver() === 'cloud' ? null : $file->get_filesystem_path('original');
	if ($stored && is_file($stored)) {
		$whole = file_get_contents($stored);
		try {
			file_put_contents($stored, substr($whole, 0, 5));
			$r = http_get($file->mintSignedUrl('original', 120));
			ok('a stored original cut short is not served', $r['status'] == 500 && strpos($r['body'], $bytes) === false, 'status ' . $r['status']);
			file_put_contents($stored, '');
			$r = http_get($file->mintSignedUrl('original', 120));
			ok('nor an emptied one', $r['status'] == 500, 'status ' . $r['status']);
			// A rewrite clears the hash before it writes, and its new length is
			// recorded last: a level change stopped between the two must not
			// leave a good file refused for good.
			$db = DbConnector::get_instance()->get_db_link();
			$blob_id = (int)$file->get('fil_fbb_file_blob_id');
			$sha = $db->query('SELECT fbb_sha256 FROM fbb_file_blobs WHERE fbb_file_blob_id = ' . $blob_id)->fetchColumn();
			$db->prepare('UPDATE fbb_file_blobs SET fbb_sha256 = NULL WHERE fbb_file_blob_id = ?')->execute(array($blob_id));
			try {
				file_put_contents($stored, $whole . 'x');
				$r = http_get($file->mintSignedUrl('original', 120));
				ok('a blob whose hash a rewrite has cleared is served at its new length', $r['status'] == 200 && $r['body'] === $whole . 'x', 'status ' . $r['status']);
			} finally {
				$db->prepare('UPDATE fbb_file_blobs SET fbb_sha256 = ? WHERE fbb_file_blob_id = ?')->execute(array($sha, $blob_id));
			}
		} finally {
			file_put_contents($stored, $whole);
		}
		$r = http_get($file->mintSignedUrl('original', 120));
		ok('the whole original serves again', $r['status'] == 200 && $r['body'] === $bytes, 'status ' . $r['status']);
	} else {
		echo "NOTE - fixture stored in the cloud; the length check is the same call after the fetch\n";
	}
	// ---- A stored script is sent as unnamed bytes, by every address ---------
	$type_of = function (string $url): string {
		$r = http_get($url);
		preg_match('/^Content-Type:\s*(.+?)\s*$/mi', $r['headers'], $m);
		return $r['status'] . ' ' . strtolower($m[1] ?? 'none') . (stripos($r['headers'], 'X-Content-Type-Options: nosniff') !== false ? '' : ' (sniffed)');
	};
	$js = "\"use strict\";\n(function () { window.harness_" . bin2hex(random_bytes(6)) . " = 1; })();\n";
	$make = function (array $columns) use ($js, &$scripts): File {
		$f = File::createFromBytes($js, 'widget_' . bin2hex(random_bytes(5)) . '.js', 'text/javascript', 1, $columns);
		$scripts[] = $f;
		return $f;
	};
	$private = $make(array('fil_private' => true));
	$public = $make(array());
	$second = $make(array());   // the same bytes again: a name with no file of its own
	ok('fixture: the bytes are known for a script', strpos((string)$public->get('fil_type'), 'javascript') !== false, (string)$public->get('fil_type'));
	foreach (array('a signed link' => $private->mintSignedUrl('original', 120), 'a public file' => '/uploads/original/' . $public->get('fil_name'),
			'a second upload of the same bytes' => '/uploads/' . $second->get('fil_name')) as $what => $url) {
		ok("$what is not sent as a script", $type_of($url) === '200 application/octet-stream', $type_of($url));
	}
	foreach (array('text/javascript', 'APPLICATION/x-JavaScript', 'text/ecmascript', 'text/jscript', 'text/livescript', 'text/javascript1.5', 'text/javascript; charset=utf-8',
			'text/plain,text/javascript', "text/javascript\n", '', null, 'nonsense') as $type) {
		ok('the type ' . json_encode($type) . ' goes out as unnamed bytes', File::served_type($type) === 'application/octet-stream', File::served_type($type));
	}
	foreach (array('image/png', 'image/svg+xml', 'application/pdf', 'video/mp4', 'text/plain',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document') as $type) {
		ok("$type goes out as it is", File::served_type($type) === $type);
	}
	$robots = http_get('/robots.txt');
	ok('a page the settings write is sent with sniffing off', $robots['status'] == 200 && stripos($robots['headers'], 'X-Content-Type-Options: nosniff') !== false, $robots['headers']);
} finally {
	foreach ($scripts as $script) {
		if ($script->key) $script->permanent_delete();
	}
	if ($file && $file->key) {
		$file->permanent_delete();
		echo "cleanup: fixture file removed\n";
	}
}

harness_finish();
