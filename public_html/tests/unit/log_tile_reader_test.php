<?php
/** @joinery-test
 * name: log_tile_reader
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Reading a Rekor v2 log as it is served (LogTileReader), and Sigstore's
 * trusted root on its own (ReleaseLogClient::trustedRoot(), rootListsKey()),
 * for utils/verify_release.php (spec release_transparency, D7):
 *
 *  - a tile number written as C2SP paths it (x557/493, 005)
 *  - an entry bundle split into its entries; a bundle cut short is refused
 *  - an entry fetched from the bundle that holds it, the newest bundle of a
 *    tree read as a partial one (or the full one, once the log has filled it),
 *    an entry past the end of the tree refused
 *  - a checkpoint verified against the log's key, and refused under another
 *
 * Runs offline: the recorded Rekor v2 answer in tests/fixtures/release_log/
 * (log2025-1, index 142362519) stands in for the log.
 * Run: php tests/run.php safe --filter=log_tile_reader
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$fx = __DIR__ . '/../fixtures/release_log';
$origin = 'log2025-1.rekor.sigstore.dev';
$log_key = base64_decode('MCowBQYDK2VwAyEAt8rlp1knGwjfbcXAYPYAkn0XiLz1x8O4t0YkEhie244=');
$response = json_decode(file_get_contents($fx . '/rekor/response.json'), true);
$leaf = base64_decode($response['canonicalizedBody']);
$index = (int)$response['logIndex'];
$tree_size = (int)$response['inclusionProof']['treeSize'];
$checkpoint = $response['inclusionProof']['checkpoint']['envelope'];

/** The refusal $fn throws, or null. */
function ltr_refusal(callable $fn) {
	try { $fn(); } catch (Exception $e) { return $e->getMessage(); }
	return null;
}

section('Tile paths and entry bundles');

check(LogTileReader::tilePath(557493) === 'x557/493', 'tile 557493 is x557/493');
check(LogTileReader::tilePath(5) === '005', 'tile 5 is 005');
check(LogTileReader::tilePath(1234067) === 'x001/x234/067', 'tile 1234067 is x001/x234/067');
check(LogTileReader::tilePath(0) === '000', 'tile 0 is 000');

$bundle = pack('n', 3) . 'abc' . pack('n', 0) . pack('n', 2) . 'de';
check(LogTileReader::bundleEntries($bundle) === array('abc', '', 'de'), 'a bundle splits into its entries, an empty one included');
check(ltr_refusal(function () use ($bundle) { LogTileReader::bundleEntries(substr($bundle, 0, -1)); }) !== null,
	'a bundle cut inside an entry is refused');
check(ltr_refusal(function () use ($bundle) { LogTileReader::bundleEntries($bundle . "\x00"); }) !== null,
	'a bundle cut inside a length is refused');

section('An entry and a checkpoint, from a log that serves the recorded answer');

$tile = intdiv($index, 256);
$in_tile = $tree_size - $tile * 256;
$entries = '';
for ($i = 0; $i < $in_tile; $i++) {
	$bytes = ($i === $index % 256) ? $leaf : 'entry ' . $i;
	$entries .= pack('n', strlen($bytes)) . $bytes;
}
$asked = array();
$reader = new LogTileReader(function ($url) use (&$asked, $origin, $checkpoint, $entries, $tile, $in_tile) {
	$asked[] = $url;
	if ($url === "https://{$origin}/api/v2/checkpoint") { return array('status' => 200, 'body' => $checkpoint); }
	if ($url === "https://{$origin}/api/v2/tile/entries/" . LogTileReader::tilePath($tile) . ".p/{$in_tile}") {
		return array('status' => 200, 'body' => $entries);
	}
	return array('status' => 404, 'body' => '');
});

$cp = $reader->checkpoint($origin, array($origin => $log_key));
check($cp['tree_size'] === $tree_size, 'the checkpoint verifies against the log\'s key', 'tree size ' . $cp['tree_size']);
check(ltr_refusal(function () use ($reader, $origin) {
	$reader->checkpoint($origin, array($origin => sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())));
}) !== null, 'a checkpoint is refused under any other key');
$stranger = TransparencyProof::ED25519_SPKI_PREFIX . random_bytes(32);
$cp2 = $reader->checkpoint($origin, array($origin => array($stranger, $log_key)));
check($cp2['tree_size'] === $tree_size, 'a log held by two keys (rotating in place): a checkpoint signed by either verifies');
check(ltr_refusal(function () use ($reader, $origin, $stranger) {
	$reader->checkpoint($origin, array($origin => array($stranger)));
}) !== null, 'and a set holding none of its keys refuses it');

check($reader->entry($origin, $index, $tree_size) === $leaf, 'the entry comes from the bundle that holds it');
check(substr(end($asked), -strlen(".p/{$in_tile}")) === ".p/{$in_tile}", 'the newest bundle of the tree is read as a partial one', end($asked));
$filled = new LogTileReader(function ($url) use ($origin, $entries, $tile) {
	return $url === "https://{$origin}/api/v2/tile/entries/" . LogTileReader::tilePath($tile)
		? array('status' => 200, 'body' => $entries) : array('status' => 404, 'body' => '');
});
check($filled->entry($origin, $index, $tree_size) === $leaf,
	'a partial bundle the log no longer serves is read from the full one');
check(ltr_refusal(function () use ($reader, $origin, $tree_size) { $reader->entry($origin, $tree_size, $tree_size); }) !== null,
	'an entry past the end of the tree is refused');
check(ltr_refusal(function () use ($reader) { $reader->entry('not a host/', 1, 10); }) !== null, 'an origin that is not a host is refused');

section('Reading ahead: the full bundles a reader in order asks for next');

$mk = function ($t) { $e = 'bundle ' . $t; return pack('n', strlen($e)) . $e; };
$ahead_base = "https://{$origin}/api/v2/tile/entries/";
$one_calls = array();
$many_calls = array();
$drop = array();   // tiles the batch leaves out, as a failed transfer is
$one = function ($url) use (&$one_calls, $ahead_base, $mk) {
	$one_calls[] = $url;
	for ($t = 0; $t < 40; $t++) {
		if ($url === $ahead_base . LogTileReader::tilePath($t)) { return array('status' => 200, 'body' => $mk($t)); }
	}
	return array('status' => 404, 'body' => '');
};
$many = function (array $urls) use (&$many_calls, &$drop, $ahead_base, $mk) {
	$many_calls[] = $urls;
	$out = array();
	for ($t = 0; $t < 40; $t++) {
		$u = $ahead_base . LogTileReader::tilePath($t);
		if (in_array($u, $urls, true) && !in_array($t, $drop, true)) {
			$out[$u] = $t === 7 ? array('status' => 500, 'body' => 'no') : array('status' => 200, 'body' => $mk($t));
		}
	}
	return $out;
};
$size = 20 * 256 + 5;   // 20 full bundles and a partial one
$ar = new LogTileReader($one, $many);
$drop = array(3);
$read = array();
for ($t = 0; $t < 20; $t++) {
	$ar->readAhead($origin, $t, $size);
	$read[] = $ar->bundleRaw($origin, $t, $size)['entries'][0];
}
check($read === array_map(function ($t) { return 'bundle ' . $t; }, range(0, 19)), 'every bundle comes back as the log serves it, in order');
check(count($many_calls) === 2 && count($many_calls[0]) === LogTileReader::AHEAD && count($many_calls[1]) === 4
	&& $many_calls[1][0] === $ahead_base . LogTileReader::tilePath(16) && end($many_calls[1]) === $ahead_base . LogTileReader::tilePath(19),
	'twenty full bundles are fetched in two batches, and the partial newest one is never in a batch', json_encode(array_map('count', $many_calls)));
check($one_calls === array($ahead_base . LogTileReader::tilePath(3), $ahead_base . LogTileReader::tilePath(7)),
	'a bundle the batch failed on, or answered other than 200, is asked for on its own', json_encode($one_calls));
$one_calls = array(); $many_calls = array();
$last = new LogTileReader($one, $many);
$last->readAhead($origin, 19, $size);
check($many_calls === array(), 'one full bundle left is not a batch');
$plain = new LogTileReader($one);
$plain->readAhead($origin, 0, $size);
check($plain->bundleRaw($origin, 0, $size)['entries'][0] === 'bundle 0' && count($one_calls) === 1,
	'a reader given a transport and no batch transport fetches nothing ahead');
$thrower = new LogTileReader($one, function () { throw new RuntimeException('down'); });
$thrower->readAhead($origin, 0, $size);
check($thrower->bundleRaw($origin, 1, $size)['entries'][0] === 'bundle 1', 'a batch that throws leaves every bundle to be asked for on its own');

section('Sigstore\'s trusted root');

$tuf = function ($method, $url, $body) use ($fx) {
	$file = $fx . '/tuf/' . substr($url, strlen(ReleaseLogClient::TUF_BASE) + 1);
	return is_file($file) ? array('status' => 200, 'body' => file_get_contents($file)) : array('status' => 404, 'body' => '');
};
$root = (new ReleaseLogClient(array(), null, $tuf))->trustedRoot();
check(is_array($root['tlogs'] ?? null) && count($root['tlogs']) > 0, 'the trusted root is read from the recorded TUF copy');
check(ReleaseLogClient::rootListsKey($root, $origin, $log_key), 'it publishes log2025-1\'s checkpoint key');
check(!ReleaseLogClient::rootListsKey($root, $origin, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
	'a key Sigstore does not publish is not found');
check(!ReleaseLogClient::rootListsKey($root, 'log.example.com', $log_key), 'nor is the right key under another log');

harness_finish();
