<?php
/** @joinery-test
 * name: static_file_not_modified
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * A browser that already holds a static file is told so, and sent no body.
 *
 * RouteHelper::serveStaticFile() names each file by when it last changed and
 * how big it is. A browser that sends that name back (If-None-Match), or the
 * date it was given (If-Modified-Since), gets 304 with nothing after it. A
 * file that changed since, a name that does not match, and a POST are all
 * sent the whole file.
 *
 * Run: php tests/unit/static_file_not_modified_test.php
 */

// The answer under test is a status and headers, which PHP refuses to set
// once anything has been printed: hold this test's own output until it ends.
ob_start();

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dir = harness_scratch_dir('static_file_not_modified');
$file = $dir . '/sample.css';
file_put_contents($file, "body { color: black; }\n");
$mtime = 1700000000;
touch($file, $mtime);
$etag = '"' . dechex($mtime) . '-' . dechex(filesize($file)) . '"';

$serve = function (array $request) use ($file) {
	unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	foreach ($request as $key => $value) {
		$_SERVER[$key] = $value;
	}
	http_response_code(200);
	ob_start();
	$served = RouteHelper::serveStaticFile($file);
	$body = ob_get_clean();
	return array('served' => $served, 'body' => $body, 'status' => http_response_code());
};

section('A browser with nothing is sent the file');

$r = $serve(array());
check($r['served'] === true && $r['body'] === file_get_contents($file), 'no conditions: the whole file');
check((int)$r['status'] !== 304, 'no conditions: not a 304');

section('A browser that holds the file is told so');

$r = $serve(array('HTTP_IF_NONE_MATCH' => $etag));
check($r['served'] === true && $r['body'] === '' && (int)$r['status'] === 304, 'its tag: 304, no body');

$r = $serve(array('HTTP_IF_NONE_MATCH' => 'W/' . $etag));
check($r['body'] === '' && (int)$r['status'] === 304, 'its tag marked weak: 304');

$r = $serve(array('HTTP_IF_NONE_MATCH' => substr($etag, 0, -1) . '-gzip"'));
check($r['body'] === '' && (int)$r['status'] === 304, 'its tag as Apache rewrites it for a compressed answer: 304');

$r = $serve(array('HTTP_IF_NONE_MATCH' => '"other", ' . $etag));
check($r['body'] === '' && (int)$r['status'] === 304, 'its tag among several: 304');

$r = $serve(array('HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT'));
check($r['body'] === '' && (int)$r['status'] === 304, 'the date it was given: 304');

section('Anything else is sent the file');

$r = $serve(array('HTTP_IF_NONE_MATCH' => '"not-this-one"'));
check($r['body'] !== '' && (int)$r['status'] !== 304, 'a tag that does not match');

$r = $serve(array('HTTP_IF_NONE_MATCH' => '"not-this-one"',
	'HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT'));
check($r['body'] !== '' && (int)$r['status'] !== 304, 'a wrong tag wins over a matching date');

$r = $serve(array('HTTP_IF_MODIFIED_SINCE' => gmdate('D, d M Y H:i:s', $mtime - 60) . ' GMT'));
check($r['body'] !== '' && (int)$r['status'] !== 304, 'a date from before the file changed');

$r = $serve(array('HTTP_IF_MODIFIED_SINCE' => 'not a date'));
check($r['body'] !== '' && (int)$r['status'] !== 304, 'a date that is not one');

$r = $serve(array('HTTP_IF_NONE_MATCH' => $etag, 'REQUEST_METHOD' => 'POST'));
check($r['body'] !== '' && (int)$r['status'] !== 304, 'a POST');

section('A replaced file is sent whole');

file_put_contents($file, "body { color: white; margin: 0; }\n");
touch($file, $mtime + 5);
$r = $serve(array('HTTP_IF_NONE_MATCH' => $etag));
check($r['body'] === file_get_contents($file) && (int)$r['status'] !== 304, 'the old tag no longer matches');

harness_finish();
