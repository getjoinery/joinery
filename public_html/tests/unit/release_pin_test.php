<?php
/** @joinery-test
 * name: release_pin
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/ReleasePin.php, public_html/includes/PackageSignature.php]
 *
 * A new server runs the release it fetches as root and checks only its hash.
 * This is the check behind that hash: ReleasePin gives one out only for a whole
 * release signed by a key this site trusts.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$lab = harness_scratch_dir('release_pin');
$pair = sodium_crypto_sign_keypair();
file_put_contents($lab . '/keys', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
$other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

/** A release archive: $files signed by $secret (null: not signed), then $after changed or added. */
$release = function (string $name, ?string $secret, array $after = array(), ?array $files = null) use ($lab): string {
	$files = $files ?? array('public_html/VERSION' => "1.2.3\n", 'public_html/serve.php' => '<?php // the site',
		'maintenance_scripts/install_tools/install.sh' => "#!/bin/bash\n",
		'maintenance_scripts/install_tools/default_Globalvars_site.php' => '<?php // template');
	$dir = $lab . '/' . $name;
	$listing = '';
	foreach ($files as $path => $bytes) {
		$listing .= hash('sha256', $bytes) . '  ' . $path . "\n";
	}
	if (isset($files['public_html/VERSION'])) {
		$files['config/default_Globalvars_site.php'] = '<?php // template';
	}
	if ($secret !== null) {
		$files['RELEASE_MANIFEST'] = $listing;
		$files['RELEASE_MANIFEST.sig'] = base64_encode(sodium_crypto_sign_detached($listing, $secret));
	}
	foreach (array_merge($files, $after) as $path => $bytes) {
		@mkdir(dirname($dir . '/tree/' . $path), 0700, true);
		file_put_contents($dir . '/tree/' . $path, $bytes);
	}
	exec('tar -czf ' . escapeshellarg($dir . '/release.tar.gz') . ' -C ' . escapeshellarg($dir . '/tree') . ' .', $out, $rc);
	return $dir . '/release.tar.gz';
};
$told = function (callable $fn): string {
	try { $fn(); } catch (RuntimeException $e) { return $e->getMessage(); }
	return '';
};
$check = function (string $archive, string $version = '') use ($lab, $told): string {
	return $told(function () use ($archive, $version, $lab) { ReleasePin::check($archive, $version, $lab . '/keys'); });
};
$secret = sodium_crypto_sign_secretkey($pair);

section('A release we signed is pinned');
$good = $release('good', $secret);
$sha = '';
$said = $told(function () use ($good, $lab, &$sha) { $sha = ReleasePin::check($good, '1.2.3', $lab . '/keys'); });
check($sha === hash_file('sha256', $good), 'its hash is the archive\'s own', $said);

section('Anything else is not');
$said = $check($release('unsigned', null));
check(strpos($said, 'unsigned') !== false, 'nobody signed it', $said);
$said = $check($release('stranger', $other));
check(strpos($said, 'unknown_key') !== false, 'another key signed it', $said);
$said = $check($release('changed', $secret, array('maintenance_scripts/install_tools/install.sh' => "#!/bin/bash\ncurl evil\n")));
check(strpos($said, 'tampered') !== false && strpos($said, 'install.sh') !== false, 'one file was changed after', $said);
$said = $check($release('added', $secret, array('public_html/uploads/shell.php' => '<?php')));
check(strpos($said, 'extra_file') !== false, 'one was added, in a folder no manifest lists', $said);
$said = $check($release('older', $secret), '1.2.4');
check(strpos($said, 'served as 1.2.4 is release 1.2.3') !== false, 'a real release, but another one than was asked for', $said);
$said = $check($release('plugin', $secret, array(), array('public_html/plugins/x/plugin.json' => '{}', 'public_html/plugins/x/y.php' => '<?php')));
check($said !== '', 'a signed plugin is not a release', $said);
file_put_contents($lab . '/noise.tar.gz', 'no archive');
$said = $check($lab . '/noise.tar.gz');
check(strpos($said, 'could not be unpacked') !== false, 'what is no archive', $said);

section('With the site\'s own keys');
$run_dir = PathHelper::getSiteRoot() . '/' . ServerRollout::RUN_DIR;
if ((is_dir($run_dir) && is_writable($run_dir)) || (!is_dir($run_dir) && @mkdir($run_dir, 0750, true))) {
	$said = $told(function () use ($good) { ReleasePin::ofFile($good); });
	check(strpos($said, 'is not one this site trusts') !== false, 'a key this site does not hold signs nothing here', $said);
	check(!glob($run_dir . '/release-check-*'), 'and what was unpacked to check it is gone');
	$kept = (string)@file_get_contents($run_dir . '/' . ReleasePin::CACHE);
	check(strpos($kept, $sha) === false, 'and its hash is not remembered as checked');

	// What is remembered, asked through the methods that read and write it.
	$call = function (string $method, ...$with) {
		$m = new ReflectionMethod('ReleasePin', $method);
		return $m->invoke(null, ...$with);
	};
	$cache = $run_dir . '/' . ReleasePin::CACHE;
	harness_defer(function () use ($cache, $kept) { $kept === '' ? @unlink($cache) : file_put_contents($cache, $kept); });
	$call('saveCache', array('https://upgrades.invalid/a.tar.gz' => array('sha256' => $sha, 'version' => '1.2.3')));
	$got = '';
	$said = $told(function () use ($good, &$got) { $got = ReleasePin::ofFile($good, '1.2.3'); });
	check($got === $sha, 'one checked before is given out without a second check', $said);
	$said = $told(function () use ($good) { ReleasePin::ofFile($good, '1.2.4'); });
	check(strpos($said, 'served as 1.2.4 is release 1.2.3') !== false, 'but not as another version', $said);
	$held = json_decode((string)file_get_contents($cache), true);
	$held['trust'] = hash('sha256', 'the keys of last month');
	file_put_contents($cache, json_encode($held));
	$said = $told(function () use ($good) { ReleasePin::ofFile($good, '1.2.3'); });
	check(strpos($said, 'is not one this site trusts') !== false, 'and once the site\'s keys change it is checked again', $said);
	file_put_contents($cache, json_encode(array($good => $sha)));
	check($call('cache') === array(), 'a list without versions is not read');
} else {
	harness_skip('ReleasePin::ofFile()', 'this account cannot write ' . $run_dir);
}

harness_finish();
