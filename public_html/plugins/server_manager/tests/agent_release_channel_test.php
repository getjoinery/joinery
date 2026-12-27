<?php
/** @joinery-test
 * name: agent_release_channel
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/release_keys/**, maintenance_scripts/install_tools/install_agent.sh]
 */
/**
 * Agent release channel — the publish-side half of agent self-update.
 *
 * It reads the agent source, which lives outside the repository
 * (AgentDistPublisher::sourcePath()). covers cannot name it; the runner sees that
 * this test reads it (coverage_reads_agent()).
 *
 * The agent will only install a binary whose Ed25519 signature verifies
 * against the public key baked into it at build time. That makes the
 * publisher's key handling and manifest format load-bearing: a manifest the
 * Go side cannot parse, or a signature scheme that does not round-trip, means
 * updates silently never happen (or worse, a signing bug means they are
 * refused fleet-wide with no fallback path but hands-on-box).
 *
 * Everything here runs against temp directories — no DB writes, no Go
 * toolchain, no real key material. The PHP↔Go signature compatibility itself
 * (sodium detached sign → crypto/ed25519 verify) is RFC 8032 on both sides
 * and is proven end-to-end by the live self-update gate.
 *
 * Run: php plugins/server_manager/tests/agent_release_channel_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/includes/AgentDistPublisher.php'));

$tmp_root = sys_get_temp_dir() . '/agent_release_channel_' . bin2hex(random_bytes(4));
mkdir($tmp_root, 0777, true);
register_shutdown_function(function () use ($tmp_root) {
	exec('rm -rf ' . escapeshellarg($tmp_root));
});

// ---------------------------------------------------------------------------
section('Signing keys: generated once, stable, correctly shaped');

$config_dir = $tmp_root . '/config';
mkdir($config_dir, 0777, true);

$keys = AgentDistPublisher::ensureKeys($config_dir);
check(file_exists($config_dir . '/agent_signing_key'), 'secret key file created');
check(file_exists($config_dir . '/agent_signing_key.pub'), 'public key file created');
check((fileperms($config_dir . '/agent_signing_key') & 0777) === 0600, 'secret key file is owner-only');
check(strlen($keys['secret']) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'secret key has sodium sign length');
check(strlen($keys['public']) === 32, 'public key is 32 raw bytes (ed25519)');
check(base64_decode($keys['public_b64']) === $keys['public'], 'public_b64 decodes to the public key');

$again = AgentDistPublisher::ensureKeys($config_dir);
check($again['public_b64'] === $keys['public_b64'], 'second call returns the same keypair');

// The signing key needs no recovery record of its own: it lives in the site's
// config/ directory, which the site's own encrypted project backup carries. So
// minting a key must write nothing to the database at all — this is a safe-tier
// test and must stay free of side effects.

$pub_file = trim(file_get_contents($config_dir . '/agent_signing_key.pub'));
check($pub_file === $keys['public_b64'], '.pub sibling holds the base64 public key');

file_put_contents($config_dir . '/agent_signing_key', "not base64 key material\n");
$malformed_threw = false;
try {
	AgentDistPublisher::ensureKeys($config_dir);
} catch (Exception $e) {
	$malformed_threw = true;
}
check($malformed_threw, 'malformed secret key throws instead of signing with garbage');

// ---------------------------------------------------------------------------
section('Signature scheme: detached ed25519 over the raw binary, base64 in the manifest');

$config_dir2 = $tmp_root . '/config2';
mkdir($config_dir2, 0777, true);
$keys = AgentDistPublisher::ensureKeys($config_dir2);

$fake_binary = random_bytes(4096);
$sig = sodium_crypto_sign_detached($fake_binary, $keys['secret']);
check(sodium_crypto_sign_verify_detached($sig, $fake_binary, $keys['public']), 'signature verifies against the public key');
check(strlen($sig) === 64, 'signature is 64 bytes (what Go ed25519.Verify expects)');
check(!sodium_crypto_sign_verify_detached($sig, $fake_binary . 'x', $keys['public']), 'tampered binary fails verification');

$other = sodium_crypto_sign_keypair();
check(!sodium_crypto_sign_verify_detached($sig, $fake_binary, sodium_crypto_sign_publickey($other)), 'other key fails verification');

// ---------------------------------------------------------------------------
section('Manifest contract: the exact shape the Go agent parses');

$dist_dir = $tmp_root . '/agent_dist';
mkdir($dist_dir, 0777, true);
file_put_contents($dist_dir . '/joinery-agent-linux-amd64.gz', gzencode($fake_binary, 9));
$manifest = array(
	'version'  => '9.9.9',
	'binaries' => array(
		'linux-amd64' => array(
			'file'      => 'joinery-agent-linux-amd64.gz',
			'sha256'    => hash('sha256', $fake_binary),
			'signature' => base64_encode($sig),
		),
	),
);
file_put_contents($dist_dir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$read = AgentDistPublisher::readManifest($dist_dir);
check(($read['version'] ?? '') === '9.9.9', 'readManifest round-trips version');
check(AgentDistPublisher::artifactsPresent($dist_dir, $read), 'artifactsPresent true when the named file exists');

unlink($dist_dir . '/joinery-agent-linux-amd64.gz');
check(!AgentDistPublisher::artifactsPresent($dist_dir, $read), 'artifactsPresent false when a named binary is missing');
check(AgentDistPublisher::readManifest($tmp_root . '/nowhere') === null, 'readManifest null on absent dir');

$gz_restored = gzencode($fake_binary, 9);
file_put_contents($dist_dir . '/joinery-agent-linux-amd64.gz', $gz_restored);
$decompressed = gzdecode(file_get_contents($dist_dir . '/joinery-agent-linux-amd64.gz'));
check($decompressed === $fake_binary, 'gz artifact decompresses back to the signed bytes');
check(hash('sha256', $decompressed) === $read['binaries']['linux-amd64']['sha256'], 'manifest sha256 matches the decompressed bytes');

// ---------------------------------------------------------------------------
section('Release-log keys compiled into the binary: the form releaselog.go reads');

// Two -X values: statement keys comma-separated, log keys origin:key. The
// agent splits on ',' then on the first ':' - base64 has no ',' or ':' and an
// origin has neither, so the pair cannot be read two ways.
$flags = AgentDistPublisher::bakedKeyFlags(array(
	'statement_keys' => array('AAA=', 'BBB='),
	'log_keys'       => array(array('origin' => 'log2025-1.rekor.sigstore.dev', 'key' => 'CC+/=='), array('origin' => 'log2026-1.rekor.sigstore.dev', 'key' => 'DD==')),
));
check($flags['statement'] === 'AAA=,BBB=', 'statement keys are comma-separated base64', $flags['statement']);
check($flags['log'] === 'log2025-1.rekor.sigstore.dev:CC+/==,log2026-1.rekor.sigstore.dev:DD==', 'log keys are origin:key pairs', $flags['log']);
$none = AgentDistPublisher::bakedKeyFlags(array('statement_keys' => array(), 'log_keys' => array()));
check($none === array('statement' => '', 'log' => ''), 'no keys bakes nothing: the binary updates on its signature alone');
$no_space = true;
foreach (AgentDistPublisher::bakedKeyFlags(AgentDistPublisher::repoKeyLists(PathHelper::getSiteRoot())) as $value) {
	$no_space = $no_space && strpbrk($value, " \t'\"") === false;
}
check($no_space, 'the repository\'s own keys make -X values with no space or quote, so -ldflags reads each as one value');
// go build ignores -X for a name it does not find, so a renamed variable would
// build a binary holding no keys without a word. Where the source is on this
// box, the names the build sets are the names it declares.
$agent_source = @file_get_contents(rtrim(AgentDistPublisher::sourcePath(), '/') . '/releaselog.go');
if ($agent_source !== false) {
	check(preg_match('/^\s*releaseStatementKeysB64\s*=\s*""/m', $agent_source) === 1
		&& preg_match('/^\s*releaseLogKeysB64\s*=\s*""/m', $agent_source) === 1,
		'the agent source declares the two variables the build sets');
}

// ---------------------------------------------------------------------------
section('Source version parsing and carry-forward inputs');

$src_dir = $tmp_root . '/agent_src';
mkdir($src_dir, 0777, true);
file_put_contents($src_dir . '/main.go', "package main\n\nvar version = \"1.2.3\"\n");
check(AgentDistPublisher::readSourceVersion($src_dir) === '1.2.3', 'readSourceVersion parses var version from main.go');
check(AgentDistPublisher::readSourceVersion($tmp_root . '/nowhere') === null, 'readSourceVersion null when main.go missing');

// The real agent checkout, when present on this box, must be parseable — a
// publish here silently carrying forward because of a format drift in main.go
// is exactly the staleness this channel exists to kill.
$real_src = AgentDistPublisher::sourcePath();
if (is_dir($real_src) && file_exists($real_src . '/main.go')) {
	$real_version = AgentDistPublisher::readSourceVersion($real_src);
	check(preg_match('/^\d+\.\d+\.\d+$/', (string)$real_version) === 1, 'real agent source version is parseable (' . ($real_version ?: 'FAILED') . ')');
} else {
	harness_skip('real agent source absent on this box - carry-forward path applies');
}

// ---------------------------------------------------------------------------
section('publish() status contract: a failed rebuild is distinguishable from a carry-forward');

// The distinction is what lets publish_upgrade.php refuse a release rather than
// ship a bundle it already knows is stale. Getting it wrong in either direction
// is costly: treat a failure as benign and the release goes out wrong; treat a
// box without agent source as a failure and management nodes cannot publish.
//
// Everything below runs against throwaway directories with the agent source
// path overridden in memory for this process only.

/** Build a disposable site tree with an agent_dist manifest at $bundled_version. */
$make_site = function ($label, $bundled_version) use ($tmp_root) {
	$site = $tmp_root . '/site_' . $label;
	$dist = $site . '/public_html/agent_dist';
	mkdir($dist, 0777, true);
	mkdir($site . '/config', 0777, true);
	// A publishing site lists its own release key in the repository
	// (spec release_transparency D5); the publisher refuses to sign with
	// one that is not listed, so the fixture mints the key and lists it.
	$fixture_keys = AgentDistPublisher::ensureKeys($site . '/config');
	mkdir($site . '/maintenance_scripts/install_tools/release_keys/release', 0777, true);
	file_put_contents($site . '/maintenance_scripts/install_tools/release_keys/release/site.pub', $fixture_keys['public_b64'] . "\n");
	if ($bundled_version !== null) {
		file_put_contents($dist . '/manifest.json', json_encode(array(
			'version'  => $bundled_version,
			'binaries' => array('linux-amd64' => array(
				'file' => 'joinery-agent-linux-amd64.gz', 'sha256' => 'x', 'signature' => 'y',
			)),
		)));
		file_put_contents($dist . '/joinery-agent-linux-amd64.gz', 'placeholder');
	}
	return array($site, $dist);
};

// -- no agent source on this box: carry forward, never fail ------------------
harness_set_setting_mem('server_manager_agent_source_path', $tmp_root . '/no_such_agent_src');
list($site_a, $dist_a) = $make_site('carried', '1.0.0');
$res = AgentDistPublisher::publish($site_a, null);
check($res['status'] === AgentDistPublisher::STATUS_CARRIED,
	'no agent source -> carried (publish continues)',
	'got ' . var_export($res['status'], true));
check($res['bundled_version'] === '1.0.0', 'carried result reports the bundled version');

// -- source and bundle agree: skip, without invoking the toolchain -----------
$same_src = $tmp_root . '/agent_src_same';
mkdir($same_src, 0777, true);
file_put_contents($same_src . '/main.go', "package main\n\nvar version = \"2.0.0\"\n");
harness_set_setting_mem('server_manager_agent_source_path', $same_src);
list($site_b, $dist_b) = $make_site('skipped', '2.0.0');
$before_b = file_get_contents($dist_b . '/manifest.json');
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_SKIPPED,
	'source version == bundled version -> skipped',
	'got ' . var_export($res['status'], true));
// The one thing a skip may add: the key the bundle was built with, when the
// manifest predates that record. A bundle at the source's version on the box
// that holds the source was built here, so the record is this site's key.
$after_b = json_decode(file_get_contents($dist_b . '/manifest.json'), true);
$own_pub_b = trim(file_get_contents($site_b . '/config/agent_signing_key.pub'));
check(($after_b['signing_public_key'] ?? '') === $own_pub_b,
	'skipped stamps the missing signing_public_key with this site\'s key');
check($after_b['version'] === '2.0.0' && $after_b['binaries'] === json_decode($before_b, true)['binaries'],
	'and changes nothing else in the manifest');
check(($after_b['release_keys'] ?? null) === array($own_pub_b) && ($after_b['log_keys'] ?? null) === array(),
	'skipped carries the repository key lists into the manifest', json_encode($after_b['release_keys'] ?? null));
check(AgentDistPublisher::bundleSigningKey($site_b) === $own_pub_b,
	'bundleSigningKey() reads it back');
$stamped_b = file_get_contents($dist_b . '/manifest.json');
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_SKIPPED
	&& file_get_contents($dist_b . '/manifest.json') === $stamped_b,
	'a second skip leaves agent_dist byte-identical');

// -- a release key added at the same agent version: refused (specs/release_key_rotation.md F12)
// The binaries carry the release keys they were built with; a manifest naming
// a new list over them would hand nodes keys the agent does not hold.
$second_pub = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
file_put_contents($site_b . '/maintenance_scripts/install_tools/release_keys/release/next.pub', $second_pub . "\n");
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos((string)$res['message'], 'Raise the version') !== false
	&& file_get_contents($dist_b . '/manifest.json') === $stamped_b,
	'a release key added at the same agent version is refused until the version moves, the bundle untouched (F12)',
	(string)$res['message']);
unlink($site_b . '/maintenance_scripts/install_tools/release_keys/release/next.pub');

// -- rebuild owed but the build breaks: failed, and nothing is disturbed -----
// main.go declares a newer version and does not compile, which is the shape of
// the real incident: the publisher knew it owed a rebuild and could not deliver.
$bad_src = $tmp_root . '/agent_src_bad';
mkdir($bad_src, 0777, true);
file_put_contents($bad_src . '/main.go', "package main\n\nvar version = \"9.9.9\"\n\nthis is not go\n");
file_put_contents($bad_src . '/go.mod', "module joinery-agent-broken\n\ngo 1.21\n");
harness_set_setting_mem('server_manager_agent_source_path', $bad_src);
list($site_c, $dist_c) = $make_site('failed', '1.0.0');
$before_c = file_get_contents($dist_c . '/manifest.json');
$res = AgentDistPublisher::publish($site_c, null);

check($res['status'] === AgentDistPublisher::STATUS_FAILED,
	'rebuild owed + build fails -> failed (publish must refuse)',
	'got ' . var_export($res['status'], true));
check($res['source_version'] === '9.9.9' && $res['bundled_version'] === '1.0.0',
	'failed result names both versions so the refusal can explain itself',
	'got source=' . var_export($res['source_version'], true)
	. ' bundled=' . var_export($res['bundled_version'], true));
check(file_get_contents($dist_c . '/manifest.json') === $before_c,
	'failed rebuild leaves the previous agent_dist in place');
check(!is_dir($dist_c . '.staging'), 'failed rebuild cleans up its staging directory');

// -- an agent version this machine's own agent rolled back --------------------
// The box that writes new releases has its agent build itself ahead of a
// publish. A version that then did not keep running there is named in the
// file the agent's watchdog writes beside its binary, and no publish ships it:
// asked before "is it already bundled", because the publish that bundled it
// may have run inside its three minutes.
$installed = $tmp_root . '/installed/joinery-agent';
mkdir(dirname($installed), 0777, true);
AgentDistPublisher::$agent_binary = $installed;
$rolled_back = $installed . AgentDistPublisher::ROLLED_BACK_SUFFIX;
$rolled_back_builds = $installed . AgentDistPublisher::ROLLED_BACK_BUILDS_SUFFIX;
check(AgentDistPublisher::rolledBackHere() === array(), 'no file beside the agent: no version was rolled back here');
foreach (array("2.0.0\n" => array('2.0.0'), '  1.156.11 ' => array('1.156.11'), '' => array(), "not a version\n" => array(), "1.2\n" => array(),
		str_repeat('9', 80) . ".0.0\n" => array()) as $content => $want) {
	file_put_contents($rolled_back, $content);
	check(AgentDistPublisher::rolledBackHere() === $want,
		'the file names ' . ($want ? $want[0] : 'nothing a version') . ': ' . json_encode(substr((string)$content, 0, 20)));
}
// The second file holds every build that failed here, a version line and a
// hash line for each. The first names the newest only: where the release's
// build of the version running fails after this machine's own build of a
// newer one, the newer one is named in the second alone.
$sum_a = str_repeat('a', 64);
$sum_b = str_repeat('b', 64);
file_put_contents($rolled_back, "1.9.0\n");
file_put_contents($rolled_back_builds, "1.9.0\n{$sum_a}\n2.0.0\n{$sum_b}\n");
check(AgentDistPublisher::rolledBackHere() === array('1.9.0', '2.0.0'),
	'every build that failed here is read, the newest failure first', json_encode(AgentDistPublisher::rolledBackHere()));
file_put_contents($rolled_back_builds, "2.0.0\n{$sum_b}\nnot a version\n{$sum_a}\n2.0.0\n{$sum_a}\n");
check(AgentDistPublisher::rolledBackHere() === array('1.9.0', '2.0.0'),
	'a line that is not a version is passed over, and a version is named once');
harness_set_setting_mem('server_manager_agent_source_path', $same_src);
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos((string)$res['message'], 'v2.0.0') !== false
	&& strpos((string)$res['message'], 'did not keep running on this machine') !== false
	&& file_get_contents($dist_b . '/manifest.json') === $stamped_b,
	'a version that failed here before the newest failure is still refused', (string)$res['message']);
unlink($rolled_back_builds);

// Already bundled, and rolled back here: refused, where it was skipped above.
file_put_contents($rolled_back, "2.0.0\n");
harness_set_setting_mem('server_manager_agent_source_path', $same_src);
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos((string)$res['message'], 'did not keep running on this machine') !== false
	&& strpos((string)$res['message'], 'v2.0.0') !== false && strpos((string)$res['message'], 'higher version') !== false
	&& file_get_contents($dist_b . '/manifest.json') === $stamped_b,
	'a version the bundle already holds is refused once this machine rolled it back, the bundle untouched', (string)$res['message']);
// Owed a rebuild, and rolled back here: refused for that, before any compiler runs.
file_put_contents($rolled_back, "9.9.9\n");
harness_set_setting_mem('server_manager_agent_source_path', $bad_src);
$res = AgentDistPublisher::publish($site_c, null);
check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos((string)$res['message'], 'did not keep running on this machine') !== false
	&& file_get_contents($dist_c . '/manifest.json') === $before_c && !is_dir($dist_c . '.staging'),
	'a version owed a rebuild is refused the same way, before it is compiled', (string)$res['message']);
// A rollback of another version holds nothing back.
harness_set_setting_mem('server_manager_agent_source_path', $same_src);
$res = AgentDistPublisher::publish($site_b, null);
check($res['status'] === AgentDistPublisher::STATUS_SKIPPED, 'a rollback of another version does not hold this one', (string)$res['message']);
unlink($rolled_back);
AgentDistPublisher::$agent_binary = null;

// The file is the one the agent writes, beside the binary the installer puts down.
$installer = (string)file_get_contents(dirname(__DIR__, 4) . '/maintenance_scripts/install_tools/install_agent.sh');
check(preg_match('/^BINARY_PATH="([^"]+)"$/m', $installer, $bp) === 1 && $bp[1] === AgentDistPublisher::AGENT_BINARY,
	'AGENT_BINARY is where install_agent.sh installs the agent', $bp[1] ?? 'no BINARY_PATH');
if (!is_file($real_src . '/update.go')) {
	harness_skip('the agent\'s own name for the file', 'no agent source on this box');
} else {
	$updater = (string)file_get_contents($real_src . '/update.go');
	check(preg_match('/func \(u \*Updater\) rejectedPath\(\) string\s*\{\s*return u\.installPath \+ "([^"]+)"\s*\}/', $updater, $rp) === 1
		&& $rp[1] === AgentDistPublisher::ROLLED_BACK_SUFFIX,
		'ROLLED_BACK_SUFFIX is the agent\'s own rejectedPath()', $rp[1] ?? 'not found');
	check(strpos($updater, 'os.WriteFile(u.rejectedPath(), []byte(u.running+"\n"), 0644)') !== false,
		'and the agent writes it as the version alone, readable by everyone');
	check(preg_match('/func \(u \*Updater\) rejectedBuildPath\(\) string\s*\{\s*return u\.installPath \+ "([^"]+)"\s*\}/', $updater, $rb) === 1
		&& $rb[1] === AgentDistPublisher::ROLLED_BACK_BUILDS_SUFFIX,
		'ROLLED_BACK_BUILDS_SUFFIX is the agent\'s own rejectedBuildPath()', $rb[1] ?? 'not found');
	check(strpos($updater, 'b.WriteString(r.version + "\n" + r.sum + "\n")') !== false
		&& strpos($updater, 'return replaceFile(path, []byte(b.String()))') !== false
		&& preg_match('/func replaceFile\(.*?\n}/s', (string)file_get_contents($real_src . '/releaselog.go'), $rf) === 1
		&& strpos($rf[0], 'tmp.Chmod(0o644)') !== false,
		'and the agent writes it as a version line then a hash line for each build, readable by everyone');
}

// -- a version that is not X.Y.Z ----------------------------------------------
// Nodes compare agent versions as three numbers and the management node refuses
// a claim naming any other shape, so the publish refuses before it builds.
$rc_src = $tmp_root . '/agent_src_rc';
mkdir($rc_src, 0777, true);
file_put_contents($rc_src . '/main.go', "package main\n\nvar version = \"1.66.0-rc1\"\n");
harness_set_setting_mem('server_manager_agent_source_path', $rc_src);
list($site_rc, $dist_rc) = $make_site('rc', '1.0.0');
$before_rc = file_get_contents($dist_rc . '/manifest.json');
$res = AgentDistPublisher::publish($site_rc, null);
check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos($res['message'], 'is not X.Y.Z') !== false
	&& file_get_contents($dist_rc . '/manifest.json') === $before_rc,
	'a source version that is not X.Y.Z refuses the publish and leaves the bundle alone', $res['message']);

// -- the bundle was built from another commit at the same version ----------
// The release statement names the source's HEAD as the commit the binaries
// are built from (release_transparency D3), so a bundle whose recorded commit
// is not HEAD is rebuilt and compared: the same bytes record HEAD, different
// bytes at the same version refuse the publish.
// The fixture pins the real agent's toolchain: the build fetches that
// official toolchain (GoBinaryPublisher::officialGo) with this box's Go.
$go = AgentDistPublisher::findGo();
$go_version = $go ? (string)GoBinaryPublisher::pinnedToolchain($real_src) : '';
if ($go_version === '') {
	check(false, 'a Go toolchain is available for the same-version rebuild cases');
} else {
	$git_src = $tmp_root . '/agent_src_git';
	mkdir($git_src, 0777, true);
	file_put_contents($git_src . '/go.mod', "module joinery-agent-fixture\n\ngo 1.22\n\ntoolchain {$go_version}\n");
	file_put_contents($git_src . '/main.go', "package main\n\nvar version = \"3.0.0\"\n\nfunc main() { println(\"one\") }\n");
	$git = 'git -C ' . escapeshellarg($git_src) . ' -c user.name=t -c user.email=t@example.com ';
	exec($git . 'init -q && ' . $git . 'add -A && ' . $git . 'commit -qm one');
	$first = trim((string)shell_exec($git . 'rev-parse HEAD'));
	harness_set_setting_mem('server_manager_agent_source_path', $git_src);

	list($site_d, $dist_d) = $make_site('same_bytes', '3.0.0');
	$fixture = json_decode(file_get_contents($dist_d . '/manifest.json'), true);
	$fixture['signing_public_key'] = AgentDistPublisher::ensureKeys($site_d . '/config')['public_b64'];
	$fixture['source_commit'] = str_repeat('0', 40);
	$built = $tmp_root . '/fixture_build';
	$cache_root = GoBinaryPublisher::privateCacheRoot(AgentDistPublisher::BUILD_CACHE);
	$official = GoBinaryPublisher::officialGo($go, $git_src, $cache_root . '/gomodcache', $cache_root)['go'];
	exec('cd ' . escapeshellarg($git_src) . ' && env GOTOOLCHAIN=local CGO_ENABLED=0 GOOS=linux GOARCH=amd64 ' . escapeshellarg($official)
		. ' build -buildvcs=false -trimpath -ldflags ' . escapeshellarg('-X main.version=3.0.0 -X main.updatePubKeyB64=' . $fixture['signing_public_key']
		. ' -X main.releaseStatementKeysB64= -X main.releaseLogKeysB64=') . ' -o ' . escapeshellarg($built) . ' . 2>&1');
	$fixture['binaries']['linux-amd64']['sha256'] = hash_file('sha256', $built);
	file_put_contents($dist_d . '/manifest.json', json_encode($fixture));

	$res = AgentDistPublisher::publish($site_d, null);
	$after = json_decode(file_get_contents($dist_d . '/manifest.json'), true);
	check($res['status'] === AgentDistPublisher::STATUS_SKIPPED && ($after['source_commit'] ?? '') === $first,
		'a bundle from another commit that HEAD rebuilds byte for byte is kept, and HEAD recorded as its commit',
		'got ' . var_export($res['status'], true) . ' ' . $res['message']);

	file_put_contents($git_src . '/main.go', "package main\n\nvar version = \"3.0.0\"\n\nfunc main() { println(\"two\") }\n");
	exec($git . 'commit -qam two');
	$before_d = file_get_contents($dist_d . '/manifest.json');
	$res = AgentDistPublisher::publish($site_d, null);
	check($res['status'] === AgentDistPublisher::STATUS_FAILED && strpos($res['message'], 'Raise the version') !== false,
		'source that builds different bytes at the same version refuses the publish', $res['message']);
	check(file_get_contents($dist_d . '/manifest.json') === $before_d, 'and leaves the bundle as it was');

	// A new version rebuilds the agent's own files only. What other publishers
	// keep in agent_dist goes on into the new directory: 0.8.496 rebuilt the
	// agent, the support bundle was carried forward from a directory the
	// rebuild had just replaced, and the release shipped with none (B70).
	file_put_contents($git_src . '/main.go', "package main\n\nvar version = \"3.0.1\"\n\nfunc main() { println(\"three\") }\n");
	exec($git . 'commit -qam three');
	$others = array('support_bundle.tar.gz' => 'bundle bytes', 'support_bundle.json' => '{"version":"b1"}', 'RELEASE_STATEMENT' => 'statement');
	foreach ($others as $f => $bytes) {
		file_put_contents($dist_d . '/' . $f, $bytes);
	}
	file_put_contents($dist_d . '/joinery-agent.service', 'an old unit the source no longer has');
	$res = AgentDistPublisher::publish($site_d, null);
	$carried = array();
	foreach ($others as $f => $bytes) {
		$carried[$f] = @file_get_contents($dist_d . '/' . $f) === $bytes;
	}
	$after = json_decode(file_get_contents($dist_d . '/manifest.json'), true);
	check($res['status'] === AgentDistPublisher::STATUS_BUILT && ($after['version'] ?? '') === '3.0.1'
		&& !in_array(false, $carried, true),
		'a rebuild to a new version keeps the support bundle and the release statement beside the agent (B70)',
		$res['message'] . ' ' . json_encode($carried));
	check(!is_file($dist_d . '/joinery-agent.service') && AgentDistPublisher::ownFile('joinery-agent-linux-arm64.gz')
		&& AgentDistPublisher::ownFile('manifest.json') && !AgentDistPublisher::ownFile('support_bundle.json'),
		'but none of the agent\'s own old files: a unit the source no longer has is not carried');
}


section('install_agent.sh installs forward only, never backward');

// The other half of self-update. install_agent.sh runs at every root moment —
// container start, site install, code upgrade, Run Plugin Installers — and
// ships whatever artifact was current when the site archive was built. A node
// that has self-updated past that is the normal case, not the exception, so an
// installer that reinstalls on any version difference walks the fleet backwards
// one root moment at a time. It cost getjoinery its 1.1.0 agent (2026-08-04),
// replaced by the 0.4.0 in its site tree, reported as a successful install.
//
// The decision is executed here rather than pattern-matched: extract the real
// comparison out of the shipped script and run it.
$installer_sh = dirname(PathHelper::getIncludePath('')) . '/maintenance_scripts/install_tools/install_agent.sh';
$installer_src = is_file($installer_sh) ? file_get_contents($installer_sh) : '';
check($installer_src !== '', 'install_agent.sh is readable', $installer_sh);

$cmp_fn = '';
if (preg_match('/version_is_older\(\) \{.*?\n\}/s', $installer_src, $m)) {
	$cmp_fn = $m[0];
}
check($cmp_fn !== '', 'the version comparison is findable');
check(strpos($cmp_fn, 'sort -V') !== false,
	'it compares with sort -V',
	'string comparison ranks 0.10.0 below 0.9.0');

// Same predicate and same guard expression as the script itself.
$decide = function (string $current, string $dist, string $allow = '0') use ($cmp_fn): string {
	$script = $cmp_fn . "\n"
		. 'if [ -n "$1" ] && [ "$3" != "1" ] && ! version_is_older "$1" "$2"; '
		. 'then echo KEEP; else echo INSTALL; fi';
	$path = tempnam(sys_get_temp_dir(), 'agentver');
	file_put_contents($path, $script);
	$out = shell_exec('bash ' . escapeshellarg($path) . ' '
		. escapeshellarg($current) . ' ' . escapeshellarg($dist) . ' ' . escapeshellarg($allow));
	unlink($path);
	return trim((string)$out);
};

if ($cmp_fn !== '') {
	check($decide('', '0.4.0') === 'INSTALL',
		'a node with no agent gets one');
	check($decide('0.3.0', '0.4.0') === 'INSTALL',
		'an older agent is upgraded');
	check($decide('0.4.0', '0.4.0') === 'KEEP',
		'the same version is left alone');
	check($decide('1.1.0', '0.4.0') === 'KEEP',
		'a self-updated agent is NOT rolled back to the shipped artifact',
		'this is the regression that took getjoinery back to 0.4.0');
	check($decide('0.9.0', '0.10.0') === 'INSTALL',
		'0.9.0 is older than 0.10.0');
	check($decide('0.10.0', '0.9.0') === 'KEEP',
		'0.10.0 is newer than 0.9.0',
		'the pair string comparison gets backwards');
	check($decide('1.1.0', '0.4.0', '1') === 'INSTALL',
		'JOINERY_AGENT_ALLOW_DOWNGRADE forces the shipped artifact on');
}

// Keeping the binary must not mean skipping supervision: the env file and the
// keepalive are what a container recreation loses, and converging them is the
// reason to run this script on a node that is already up to date.
//
// This is now structural rather than a property of the keep branch. Deciding
// the binary and deciding whether the agent runs are separate passes, and the
// second runs whatever the first concluded — so there is no path that keeps a
// binary and skips its supervision, and none that installs one and leaves it
// unsupervised either. Asserted as ordering: supervision and start come after
// the binary pass and outside it.
$binary_pass_at  = strpos($installer_src, 'converge_binary || true');
$supervision_at  = strpos($installer_src, "\nensure_supervision\n");
$start_at        = strpos($installer_src, "\nstart_agent\n");

check($binary_pass_at !== false, 'the binary pass runs on its own');
check($supervision_at !== false && $supervision_at > $binary_pass_at,
	'supervision converges after it, for a kept binary as much as a fresh one',
	'env file and cron keepalive are exactly what a container swap drops');
check($start_at !== false && $start_at > $binary_pass_at,
	'and the agent is started from there, not from the install branch');

// The env file specifically: written on every run, after the binary pass and
// before supervision and start, so a running agent always has it.
$env_at = strpos($installer_src, "\nwrite_env_file\n");
check($env_at !== false && $env_at > $binary_pass_at && $env_at < $supervision_at && $env_at < $start_at,
	'the env file is written on every run, before the agent is supervised and started');

harness_finish();
