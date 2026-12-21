<?php
/**
 * A local S3-compatible provider for the backup suites.
 *
 * `php -S` on a loopback port speaking just enough of the S3 REST surface for
 * S3Signer's callers: PutObject, GetObject, HeadObject, HeadBucket, DeleteObject,
 * ListObjectsV2 (prefix, one page), and the multipart family — create returns
 * an UploadId, each part is stored under its number and answered with an
 * ETag, complete assembles the parts into the object, abort is recorded.
 *
 * Objects land under {dir}/objects/ so a test can read back exactly what the
 * bucket holds; every call family bumps a {name}.count file. Failures are
 * injected through the environment the server is started with:
 *
 *   FIXTURE_FAIL_PART=n        UploadPart n answers 400 (every attempt)
 *   FIXTURE_COMPLETE_ERRORS=n  the first n CompleteMultipartUpload calls answer
 *                              HTTP 200 with an <Error> body (the trap)
 *   FIXTURE_FAIL_PUT=1         every plain PutObject answers 400
 *   FIXTURE_ANON_READ=1        a GET/HEAD with no Authorization header and no
 *                              X-Amz-Signature answers as a public bucket would;
 *                              without it such a read is refused with 403
 *   FIXTURE_WRITE_ONLY_KEY=1   a DELETE signed by a key id starting "wo-" is
 *                              refused with 403 (a write-only key)
 *   FIXTURE_VERSIONED=1        the bucket keeps versions, as every Backblaze
 *                              bucket does: a DELETE with no versionId only
 *                              hides the object behind a delete marker, and
 *                              its bytes stay (s3fx_hidden()); a PUT over an
 *                              object keeps the copy it replaces as an older
 *                              version (s3fx_previous())
 *   FIXTURE_LOCK=1             the bucket has object lock on: GetObjectLock-
 *                              Configuration answers Enabled, and a PUT or a
 *                              multipart create carrying the lock headers locks
 *                              its object (s3fx_lock()), which HEAD reports and
 *                              a DELETE of it is refused until its date. As on
 *                              Backblaze, a locked PUT needs Content-MD5. Without
 *                              it, lock headers are refused as on a bucket with
 *                              no lock. Either way, a presigned link that signed
 *                              a header is refused when the request lacks it.
 *   FIXTURE_LOCK_DEFAULT=1     with FIXTURE_LOCK, the bucket has a default
 *                              retention: a write without lock headers is
 *                              locked for a day all the same
 *
 * ListObjectVersions (?versions) answers every object as one version; a hidden
 * one as a non-current version under a delete marker; a replaced copy as a
 * non-current version p1, p2, ... beside the current one. A DELETE naming a
 * versionId removes that version for good.
 *
 * Keep request bodies under 1 KB: above that curl sends `Expect: 100-continue`,
 * which the built-in server never answers, costing a second of dead wait each.
 *
 *   $fx = s3fx_start();               // null when no loopback server could start
 *   harness_defer(function() use ($fx) { s3fx_stop($fx); });
 *   $creds = s3fx_creds($fx);
 *   ... S3Signer::put_stream($creds, 'bucket', '/k', $fh) ...
 *   s3fx_object($fx, 'bucket', '/k');  // the bytes, or null
 *   s3fx_count($fx, 'complete');       // how many completes were seen
 *
 * @version 1.6 - object lock (FIXTURE_LOCK, FIXTURE_LOCK_DEFAULT, s3fx_lock()); a presigned link's signed headers must be sent
 * @version 1.6 - FIXTURE_VERSIONED keeps the copy a PUT replaces as an older version (s3fx_previous())
 * @version 1.5 - ListObjectVersions and DELETE by versionId; FIXTURE_VERSIONED, where a plain DELETE only hides
 * @version 1.4 - a ranged GET is answered 206 with the span; every key written is logged in order
 *                (s3fx_put_keys())
 * @version 1.3 - bodies stream to disk: a part or an object is copied from the request to its file, and a
 *                multipart complete joins the parts on disk, so the stand-in holds no more than one request
 *                in memory (php -S buffers that). Joining them in a string held a 450 MB archive twice over
 *                (745 MB, measured) and froze a 1 GB box running it beside a backup
 * @version 1.2 - HeadBucket answers 200, so the cloud storage check's reach step passes over the fixture
 * @version 1.1 - anonymous reads refused unless FIXTURE_ANON_READ; write-only key by id prefix
 * @version 1.0
 */

function s3fx_start(array $env = array()) {
	$port = s3fx_free_port();
	if ($port === null) { return null; }

	$dir = sys_get_temp_dir() . '/s3fx_' . getmypid() . '_' . $port;
	@mkdir($dir . '/objects', 0777, true);
	@mkdir($dir . '/parts', 0777, true);
	if (!is_dir($dir . '/objects')) { return null; }

	$router = $dir . '/router.php';
	file_put_contents($router, s3fx_router_source());

	$env_str = '';
	foreach ($env as $k => $v) { $env_str .= $k . '=' . (int)$v . ' '; }
	$cmd = sprintf('%sexec php -S 127.0.0.1:%d %s', $env_str, $port, escapeshellarg($router));
	$descriptors = array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w'));
	$proc = proc_open(array('bash', '-c', $cmd), $descriptors, $pipes);
	if (!is_resource($proc)) { return null; }

	for ($i = 0; $i < 100; $i++) {
		$sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
		if ($sock) { fclose($sock); return array('proc' => $proc, 'port' => $port, 'dir' => $dir); }
		usleep(50000);
	}
	proc_terminate($proc);
	return null;
}

function s3fx_stop($fixture) {
	if (!is_array($fixture)) { return; }
	if (is_resource($fixture['proc'])) { proc_terminate($fixture['proc']); proc_close($fixture['proc']); }
	foreach (array('/objects', '/parts') as $sub) {
		foreach (glob($fixture['dir'] . $sub . '/*') ?: array() as $f) { @unlink($f); }
		@rmdir($fixture['dir'] . $sub);
	}
	foreach (glob($fixture['dir'] . '/*') ?: array() as $f) { @unlink($f); }
	@rmdir($fixture['dir']);
}

/** Credentials S3Signer accepts, pointed at the fixture. */
function s3fx_creds($fixture) {
	return array(
		'access_key' => 'TESTKEY', 'secret_key' => 'TESTSECRET',
		'region' => 'us-east-005', 'endpoint' => 'http://127.0.0.1:' . $fixture['port'],
	);
}

function s3fx_count($fixture, $name) {
	return (int)@file_get_contents($fixture['dir'] . '/' . $name . '.count');
}

/** The object's bytes as the fixture holds them, or null when there is no such object. */
function s3fx_object($fixture, $bucket, $path) {
	$v = @file_get_contents(s3fx_object_file($fixture['dir'], $bucket, $path));
	return ($v === false) ? null : $v;
}

/** Every key a single PUT wrote ('bucket/key'), in the order written, deleted ones included. */
function s3fx_put_keys($fixture) {
	$raw = (string)@file_get_contents($fixture['dir'] . '/put.keys');
	return $raw === '' ? array() : explode("\n", rtrim($raw, "\n"));
}

/** Every stored key ('bucket/key'), sorted. */
function s3fx_keys($fixture) {
	$out = array();
	foreach (glob($fixture['dir'] . '/objects/*.key') ?: array() as $k) {
		$out[] = (string)file_get_contents($k);
	}
	sort($out);
	return $out;
}

/** Hide an object as a delete that named no version did, on a versioned bucket: its bytes stay. */
function s3fx_hide($fixture, $bucket, $path) {
	$f = s3fx_object_file($fixture['dir'], $bucket, $path);
	if (is_file($f)) { rename($f, $f . '.hidden'); @unlink($f . '.key'); }
	file_put_contents($f . '.marker', $bucket . '/' . ltrim($path, '/'));
}

/** The retain-until date an object is locked to, or null when it is not locked (FIXTURE_LOCK). */
function s3fx_lock($fixture, $bucket, $path) {
	$f = s3fx_object_file($fixture['dir'], $bucket, $path) . '.lock';
	return is_file($f) ? (string)file_get_contents($f) : null;
}

/** Keys ('bucket/key') with a copy a later PUT replaced still kept as an older version, one entry each, sorted (FIXTURE_VERSIONED). */
function s3fx_previous($fixture) {
	$out = array();
	foreach (glob($fixture['dir'] . '/objects/*.of') ?: array() as $p) {
		$out[] = (string)file_get_contents($p);
	}
	sort($out);
	return $out;
}

/** Keys ('bucket/key') whose bytes are hidden behind a delete marker, sorted (FIXTURE_VERSIONED). */
function s3fx_hidden($fixture) {
	$out = array();
	foreach (glob($fixture['dir'] . '/objects/*.marker') ?: array() as $m) {
		$out[] = (string)file_get_contents($m);
	}
	sort($out);
	return $out;
}

function s3fx_object_file($dir, $bucket, $path) {
	return $dir . '/objects/' . sha1($bucket . '/' . ltrim($path, '/'));
}

function s3fx_free_port() {
	$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	if (!$sock) { return null; }
	$name = stream_socket_get_name($sock, false);
	fclose($sock);
	$port = (int)substr((string)$name, strrpos((string)$name, ':') + 1);
	return $port > 0 ? $port : null;
}

function s3fx_router_source() {
	return <<<'ROUTER'
<?php
$dir = __DIR__;
$q = $_GET;
$method = $_SERVER["REQUEST_METHOD"];
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
// Path-style: /{bucket}/{key}. The bucket is the first segment.
$trim = ltrim($uri, "/");
$slash = strpos($trim, "/");
$bucket = $slash === false ? $trim : substr($trim, 0, $slash);
$key = $slash === false ? "" : substr($trim, $slash + 1);
$key = rawurldecode($key);
$full = $bucket . "/" . $key;
$file = $dir . "/objects/" . sha1($full);
$bump = function($name) use ($dir) {
	$n = (int)@file_get_contents($dir . "/" . $name . ".count") + 1;
	file_put_contents($dir . "/" . $name . ".count", (string)$n);
	return $n;
};
// A request body goes to disk as it is read, never whole into a string.
$sink = function($path) {
	$in = fopen("php://input", "rb");
	$out = fopen($path, "wb");
	stream_copy_to_stream($in, $out);
	fclose($in);
	fclose($out);
};
header("Content-Type: application/xml");

// Who is asking: a SigV4 header names the key id; a presigned link carries
// X-Amz-Signature; anything else is anonymous.
$auth = (string)($_SERVER["HTTP_AUTHORIZATION"] ?? "");
$key_id = preg_match("#Credential=([^/]+)/#", $auth, $cm) ? $cm[1] : "";
$anonymous = $auth === "" && !isset($q["X-Amz-Signature"]);
if ($anonymous && ($method === "GET" || $method === "HEAD") && (int)getenv("FIXTURE_ANON_READ") !== 1) {
	$bump("anonymous");
	http_response_code(403);
	echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>anonymous read refused</Message></Error>";
	return true;
}

// A presigned link that signed a header is refused when the request lacks it.
foreach (explode(";", (string)($q["X-Amz-SignedHeaders"] ?? "")) as $h) {
	if ($h !== "" && $h !== "host" && !isset($_SERVER["HTTP_" . strtoupper(str_replace("-", "_", $h))])) {
		http_response_code(403);
		echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>signed header " . $h . " was not sent</Message></Error>";
		return true;
	}
}
// Object lock: what a write asks for, and whether this bucket takes it.
$lock_until = (string)($_SERVER["HTTP_X_AMZ_OBJECT_LOCK_RETAIN_UNTIL_DATE"] ?? "");
if ($lock_until !== "" && ($method === "PUT" || $method === "POST")) {
	if ((int)getenv("FIXTURE_LOCK") !== 1) {
		http_response_code(400);
		echo "<?xml version=\"1.0\"?><Error><Code>InvalidRequest</Code><Message>Bucket is missing Object Lock Configuration</Message></Error>";
		return true;
	}
	if ($method === "PUT" && !isset($q["partNumber"]) && !isset($_SERVER["HTTP_CONTENT_MD5"])) {
		http_response_code(400);
		echo "<?xml version=\"1.0\"?><Error><Code>InvalidRequest</Code><Message>Content-MD5 OR x-amz-checksum- HTTP header is required for Put Object requests with Object Lock parameters</Message></Error>";
		return true;
	}
}
$locked = function () use ($file) {
	return is_file($file . ".lock") && strtotime((string)file_get_contents($file . ".lock")) > time();
};
if ($method === "GET" && $key === "" && array_key_exists("object-lock", $q)) {
	if ((int)getenv("FIXTURE_LOCK") === 1) {
		echo "<?xml version=\"1.0\"?><ObjectLockConfiguration><ObjectLockEnabled>Enabled</ObjectLockEnabled></ObjectLockConfiguration>";
	} else {
		http_response_code(404);
		echo "<?xml version=\"1.0\"?><Error><Code>ObjectLockConfigurationNotFoundError</Code><Message>Object Lock configuration does not exist for this bucket</Message></Error>";
	}
	return true;
}

if ($method === "POST" && array_key_exists("uploads", $q)) {
	$n = $bump("create");
	if ($lock_until !== "") { file_put_contents($dir . "/parts/fixture-upload-" . $n . ".lock", $lock_until); }
	echo "<?xml version=\"1.0\"?><InitiateMultipartUploadResult><UploadId>fixture-upload-" . $n . "</UploadId></InitiateMultipartUploadResult>";
	return true;
}
if ($method === "PUT" && isset($q["partNumber"], $q["uploadId"])) {
	$n = (int)$q["partNumber"];
	$bump("part");
	if ($n === (int)getenv("FIXTURE_FAIL_PART")) {
		http_response_code(400);
		echo "<?xml version=\"1.0\"?><Error><Code>InvalidPart</Code><Message>part refused</Message></Error>";
		return true;
	}
	$sink($dir . "/parts/" . $q["uploadId"] . "." . $n);
	header("ETag: \"etag-part-" . $n . "\"");
	return true;
}
if ($method === "POST" && isset($q["uploadId"])) {
	$n = $bump("complete");
	if ($n <= (int)getenv("FIXTURE_COMPLETE_ERRORS")) {
		echo "<?xml version=\"1.0\"?><Error><Code>InternalError</Code><Message>We encountered an internal error. Please try again.</Message></Error>";
		return true;
	}
	// Joined on disk, a part at a time: an archive of any size costs the
	// stand-in no more memory than one request.
	$out = fopen($file, "wb");
	for ($i = 1; is_file($dir . "/parts/" . $q["uploadId"] . "." . $i); $i++) {
		$in = fopen($dir . "/parts/" . $q["uploadId"] . "." . $i, "rb");
		stream_copy_to_stream($in, $out);
		fclose($in);
		unlink($dir . "/parts/" . $q["uploadId"] . "." . $i);
	}
	fclose($out);
	file_put_contents($file . ".key", $full); @unlink($file . ".marker");
	if (is_file($dir . "/parts/" . $q["uploadId"] . ".lock")) { rename($dir . "/parts/" . $q["uploadId"] . ".lock", $file . ".lock"); }
	echo "<?xml version=\"1.0\"?><CompleteMultipartUploadResult><ETag>\"final\"</ETag></CompleteMultipartUploadResult>";
	return true;
}
if ($method === "DELETE" && isset($q["uploadId"])) {
	$bump("abort");
	foreach (glob($dir . "/parts/" . $q["uploadId"] . ".*") ?: array() as $p) { unlink($p); }
	http_response_code(204);
	return true;
}
if ($method === "PUT") {
	$bump("put");
	if ((int)getenv("FIXTURE_FAIL_PUT") === 1) {
		http_response_code(400);
		echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>put refused</Message></Error>";
		return true;
	}
	if ($locked()) {
		// A whole new version on a real bucket; here, one version: refused.
		http_response_code(403);
		echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>forbidden by object lock</Message></Error>";
		return true;
	}
	if ((int)getenv("FIXTURE_VERSIONED") === 1 && is_file($file)) {
		// A versioned bucket keeps the copy a PUT replaces, readable by version.
		$n = 1;
		while (is_file($file . ".prev" . $n)) { $n++; }
		@rename($file, $file . ".prev" . $n);
		file_put_contents($file . ".prev" . $n . ".of", $full);
	}
	$sink($file);
	file_put_contents($file . ".key", $full); @unlink($file . ".marker");
	if ($lock_until === "" && (int)getenv("FIXTURE_LOCK_DEFAULT") === 1) { $lock_until = gmdate("Y-m-d\\TH:i:s\\Z", time() + 86400); }
	if ($lock_until !== "") { file_put_contents($file . ".lock", $lock_until); } else { @unlink($file . ".lock"); }
	file_put_contents($dir . "/put.keys", $full . "\n", FILE_APPEND);
	header("ETag: \"" . md5_file($file) . "\"");
	return true;
}
if ($method === "GET" && $key === "" && array_key_exists("versions", $q)) {
	$bump("versions");
	$prefix = (string)($q["prefix"] ?? "");
	$xml = "<?xml version=\"1.0\"?><ListVersionsResult><IsTruncated>false</IsTruncated>";
	$rows = array();
	foreach (glob($dir . "/objects/*.key") ?: array() as $k) {
		$rows[(string)file_get_contents($k)][] = array("Version", "v0", "true", substr($k, 0, -4));
	}
	foreach (glob($dir . "/objects/*.marker") ?: array() as $m) {
		$stored = (string)file_get_contents($m);
		$f = substr($m, 0, -7);
		$rows[$stored][] = array("DeleteMarker", "m1", "true", "");
		if (is_file($f . ".hidden")) { $rows[$stored][] = array("Version", "v1", "false", $f . ".hidden"); }
	}
	foreach (glob($dir . "/objects/*.of") ?: array() as $p) {
		$older = substr($p, 0, -3);
		$rows[(string)file_get_contents($p)][] = array("Version", "p" . substr($older, strrpos($older, ".prev") + 5), "false", $older);
	}
	ksort($rows);
	foreach ($rows as $stored => $list) {
		if (strpos($stored, $bucket . "/") !== 0) { continue; }
		$rel = substr($stored, strlen($bucket) + 1);
		if ($prefix !== "" && strpos($rel, $prefix) !== 0) { continue; }
		foreach ($list as $v) {
			$xml .= "<" . $v[0] . "><Key>" . htmlspecialchars($rel, ENT_XML1) . "</Key><VersionId>" . $v[1] . "</VersionId><IsLatest>" . $v[2] . "</IsLatest>"
				. ($v[0] === "Version" ? "<Size>" . filesize($v[3]) . "</Size>" : "") . "</" . $v[0] . ">";
		}
	}
	echo $xml . "</ListVersionsResult>";
	return true;
}
if ($method === "GET" && $key === "" && isset($q["list-type"])) {
	$bump("list");
	$prefix = (string)($q["prefix"] ?? "");
	$xml = "<?xml version=\"1.0\"?><ListBucketResult><IsTruncated>false</IsTruncated>";
	$keys = array();
	foreach (glob($dir . "/objects/*.key") ?: array() as $k) {
		$stored = (string)file_get_contents($k);
		if (strpos($stored, $bucket . "/") !== 0) { continue; }
		$rel = substr($stored, strlen($bucket) + 1);
		if ($prefix !== "" && strpos($rel, $prefix) !== 0) { continue; }
		$keys[$rel] = substr($k, 0, -4);
	}
	ksort($keys);
	foreach ($keys as $rel => $f) {
		$xml .= "<Contents><Key>" . htmlspecialchars($rel, ENT_XML1) . "</Key><Size>" . filesize($f) . "</Size>"
			. "<LastModified>" . gmdate("Y-m-d\\TH:i:s.000\\Z", filemtime($f)) . "</LastModified></Contents>";
	}
	echo $xml . "</ListBucketResult>";
	return true;
}
if ($method === "GET") {
	$bump("get");
	if (!is_file($file)) {
		http_response_code(404);
		echo "<?xml version=\"1.0\"?><Error><Code>NoSuchKey</Code><Message>no such key</Message></Error>";
		return true;
	}
	header("Content-Type: application/octet-stream");
	if (preg_match("#^bytes=(\\d+)-(\\d+)$#", (string)($_SERVER["HTTP_RANGE"] ?? ""), $rm)) {
		$bytes = (string)file_get_contents($file);
		$span = substr($bytes, (int)$rm[1], (int)$rm[2] - (int)$rm[1] + 1);
		http_response_code(206);
		header("Content-Range: bytes " . (int)$rm[1] . "-" . ((int)$rm[1] + strlen($span) - 1) . "/" . strlen($bytes));
		header("Content-Length: " . strlen($span));
		echo $span;
		return true;
	}
	header("Content-Length: " . filesize($file));
	readfile($file);
	return true;
}
if ($method === "HEAD" && $key === "") {
	$bump("head_bucket");   // HeadBucket: the cloud storage check's reach step
	return true;
}
if ($method === "HEAD") {
	$bump("head");
	if (!is_file($file)) { http_response_code(404); return true; }
	header("Content-Length: " . filesize($file));
	header("ETag: \"" . md5_file($file) . "\"");
	if (is_file($file . ".lock")) {
		header("x-amz-object-lock-mode: COMPLIANCE");
		header("x-amz-object-lock-retain-until-date: " . file_get_contents($file . ".lock"));
	}
	return true;
}
if ($method === "DELETE") {
	$bump("delete");
	if ((int)getenv("FIXTURE_WRITE_ONLY_KEY") === 1 && strpos($key_id, "wo-") === 0) {
		http_response_code(403);
		echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>this key cannot delete</Message></Error>";
		return true;
	}
	$vid = isset($q["versionId"]) ? (string)$q["versionId"] : null;
	if ($vid === null && (int)getenv("FIXTURE_VERSIONED") === 1) {
		// A versioned bucket hides: the bytes stay as a non-current version.
		if (is_file($file)) { @rename($file, $file . ".hidden"); @unlink($file . ".key"); }
		file_put_contents($file . ".marker", $full);
		http_response_code(204);
		return true;
	}
	if ($vid === "m1") { @unlink($file . ".marker"); http_response_code(204); return true; }
	if ($vid === "v1") { @unlink($file . ".hidden"); http_response_code(204); return true; }
	if ($vid !== null && preg_match('/^p([0-9]+)$/', $vid, $pm)) { @unlink($file . ".prev" . $pm[1]); @unlink($file . ".prev" . $pm[1] . ".of"); http_response_code(204); return true; }
	if ($locked()) {
		http_response_code(403);
		echo "<?xml version=\"1.0\"?><Error><Code>AccessDenied</Code><Message>forbidden by object lock</Message></Error>";
		return true;
	}
	@unlink($file);
	@unlink($file . ".key");
	@unlink($file . ".lock");
	http_response_code(204);
	return true;
}
http_response_code(500);
echo "<?xml version=\"1.0\"?><Error><Code>Unexpected</Code><Message>fixture saw an unexpected request</Message></Error>";
return true;
ROUTER;
}
