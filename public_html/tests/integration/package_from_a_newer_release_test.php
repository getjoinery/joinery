<?php
/** @joinery-test
 * name: package_from_a_newer_release
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/ReleaseProvenance.php, public_html/includes/AbstractExtensionManager.php, public_html/includes/PackageSignature.php, public_html/utils/install_extension.php, public_html/utils/upgrade.php, public_html/assets/js/root-request.js]
 */
/**
 * A plugin or theme from a newer release than the site is refused before
 * anything is replaced (spec package_from_a_newer_release).
 *
 *  - utils/install_extension.php, by name and with an uploaded package: a
 *    newer one ends with exit 4 and the sentence, and the tree is as it was;
 *    the site's own release, an older one and a package that names none go on
 *  - releases are compared as numbers, and a site that cannot say which it
 *    runs refuses
 *  - utils/upgrade.php ends before the deploy when a theme or plugin it
 *    downloaded is newer than the core it downloaded
 *  - the page shows the sentence in place of the exit code
 *
 * The install program runs as it is, in a stand-in site of this test's own: a
 * copy of the code folders it reads, a VERSION, a release key made here and an
 * upgrade source on a loopback port. Its database is the test database, and no
 * run here gets as far as the database half, with the rule or without it: each
 * by name is --files-only, and an uploaded one meets an installed copy. That
 * half would sync the test database against a site with hardly a plugin.
 *
 * Run: php tests/integration/package_from_a_newer_release_test.php
 *
 * @version 1.1 - an archive that holds more than the package asked for is refused, by name too
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$database = (string)DbConnector::get_instance()->get_db_link()->query('SELECT current_database()')->fetchColumn();
// Not under the site: the key files' owner and modes are read (PackageSignature::keyFileRefusal()).
$tmp = harness_owned_scratch_dir('newer_release');
$sh = function (string $command): string { exec($command . ' 2>&1', $out, $rc); if ($rc !== 0) { throw new RuntimeException($command . ': ' . implode(' ', $out)); } return implode("\n", $out); };

// --- the release key, and packages it signs ---------------------------------
$pair = sodium_crypto_sign_keypair();
$release_key = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));

/** A signed package of $release (null: it carries no statement) under $root/public_html/<plugins|theme>/$name. */
$package = function (string $root, string $type, string $name, ?string $release, string $word = 'new') use ($release_key): string {
	$dir = $root . '/public_html/' . ($type === 'theme' ? 'theme' : 'plugins') . '/' . $name;
	harness_remove_tree($dir);
	mkdir($dir . '/includes', 0755, true);
	file_put_contents($dir . '/' . $type . '.json', json_encode(array('name' => $name, 'version' => '1.0.0')));
	file_put_contents($dir . '/includes/' . $word . '.php', "<?php // $word\n");
	if ($release !== null) {
		file_put_contents($dir . '/RELEASE_STATEMENT', json_encode(array('envelope' => array('payload' => base64_encode(json_encode(array('version' => $release)))))));
	}
	TreeManifestPublisher::write($dir, $root, $release_key);
	return $dir;
};

// --- the upgrade source -----------------------------------------------------
mkdir($tmp . '/source', 0755);
file_put_contents($tmp . '/source/router.php', '<?php
$file = __DIR__ . "/" . basename((string)($_GET["download"] ?? "none")) . ".tar.gz";
if (!is_file($file)) { http_response_code(404); echo "none"; return; }
readfile($file);
');
$publish = function (string $type, string $name, ?string $release) use ($tmp, $package, $sh) {
	$dir = $package($tmp . '/build', $type, $name, $release);
	$sh('tar -czf ' . escapeshellarg($tmp . '/source/' . $name . '.tar.gz') . ' -C ' . escapeshellarg(dirname($dir)) . ' ' . escapeshellarg($name));
};
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$null = array('file', '/dev/null', 'w');
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/source/router.php'), array(array('pipe', 'r'), $null, $null), $pipes, $tmp . '/source');
harness_defer(function () use (&$server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
	$c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
	if ($c) { fclose($c); $up = true; } else { usleep(100000); }
}
check($up, 'the upgrade source is up');

// --- the stand-in site ------------------------------------------------------
$site = $tmp . '/site';
$tree = $site . '/public_html';
mkdir($tree . '/plugins', 0755, true);
mkdir($tree . '/theme', 0755);
mkdir($site . '/config', 0755);
mkdir($site . '/uploads/staging', 0755, true);
foreach (array('includes', 'data', 'utils') as $folder) {
	$sh('cp -a ' . escapeshellarg(PathHelper::getIncludePath($folder)) . ' ' . escapeshellarg($tree . '/'));
}
foreach (glob(PathHelper::getRootDir() . '/*.json') as $file) { copy($file, $tree . '/' . basename($file)); }
file_put_contents($site . '/config/Globalvars_site.php', '<?php require ' . var_export(PathHelper::getSiteRoot() . '/config/Globalvars_site.php', true) . ";\n"
	. '$this->settings["dbname"] = ' . var_export($database, true) . ";\n"
	. '$this->settings["dbusername"] = $this->settings["dbusername_test"]; $this->settings["dbpassword"] = $this->settings["dbpassword_test"];' . "\n"
	. '$this->settings["webDir"] = "stand-in.invalid"; $this->settings["root_node"] = "origin.invalid";' . "\n"
	. '$this->settings["upgrade_source"] = "http://127.0.0.1:' . $port . '"; $this->settings["system_version"] = "not known";' . "\n");
file_put_contents($site . '/config/release_verify_keys', base64_encode($release_key['public']) . "\n");
chmod($site . '/config/release_verify_keys', 0644);

$runs = function (?string $version) use ($tree) {
	if ($version === null) { @unlink($tree . '/VERSION'); return; }
	file_put_contents($tree . '/VERSION', $version . "\n");
};
/** Every file below $dir with its hash, and every name, dot names too. */
$state = function (string $dir) use ($sh): string {
	return $sh('cd ' . escapeshellarg($dir) . ' && find . | sort && find . -type f -print0 | sort -z | xargs -0r sha256sum');
};
mkdir($tmp . '/work', 0755);
/** install_extension.php in the stand-in site: [exit code, what it said]. Its working directories go under $tmp/work. */
$install = function (string ...$args) use ($tree, $tmp): array {
	$out = array();
	exec('TMPDIR=' . escapeshellarg($tmp . '/work') . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tree . '/utils/install_extension.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $rc);
	return array($rc, implode("\n", $out));
};
$sentence = function (string $type, string $theirs, string $ours): string {
	return "refused: This $type is from release $theirs and this site runs $ours. Update the site first, then install it.";
};
$has = function (string $said, string $line): bool { return in_array($line, explode("\n", $said), true); };

// ---------------------------------------------------------------------------
section('By name, a package from a newer release is refused and nothing moves');

$runs('0.8.99');
foreach (array('plugin' => 'zznewplug', 'theme' => 'zznewlook') as $type => $name) {
	$package($site, $type, $name, '0.8.98', 'old');
	$publish($type, $name, '0.8.100');
	$before = $state($site);
	list($rc, $said) = $install($type, $name, '--files-only');
	check($rc === 4 && $has($said, $sentence($type, '0.8.100', '0.8.99')),
		"a $type of 0.8.100 on a site of 0.8.99: exit 4 and the sentence, so releases are compared as numbers", "exit $rc: $said");
	check($state($site) === $before, "the $type on disk, the folder beside it and the site's keys are byte for byte as they were");
	check(strpos($said, 'files in place') === false && strpos($said, 'verdict:') === false, 'and the copy on disk is not installed in its place', $said);
}
$runs('0.8.99');
harness_remove_tree($tree . '/plugins/zznewplug');
list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
check($rc === 4 && scandir($tree . '/plugins') === array('.', '..'), 'a container start, with no copy on disk: exit 4 and nothing in the folder', "exit $rc: $said");

section('What fits goes on');

foreach (array('0.8.99' => 'the site\'s own release', '0.8.98' => 'an older one', '0.7.200' => 'an older one with a higher last number') as $release => $what) {
	$package($site, 'plugin', 'zznewplug', '0.8.97', 'old');
	$publish('plugin', 'zznewplug', (string)$release);
	list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
	check($rc === 0 && is_file($tree . '/plugins/zznewplug/includes/new.php') && !is_file($tree . '/plugins/zznewplug/includes/old.php'),
		"$what is put in place", "exit $rc: $said");
}
foreach (array('no statement' => null, 'a statement that names no version of three numbers' => '0.8.100-rc1') as $what => $release) {
	$package($site, 'plugin', 'zznewplug', '0.8.97', 'old');
	$publish('plugin', 'zznewplug', $release);
	list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
	check($rc === 0 && is_file($tree . '/plugins/zznewplug/includes/new.php'), "a package with $what is put in place", "exit $rc: $said");
}

section('An archive that holds more than the package');

$package($site, 'plugin', 'zznewplug', '0.8.97', 'old');
$publish('plugin', 'zznewplug', '0.8.99');
mkdir($tmp . '/build/public_html/plugins/zzother');
file_put_contents($tmp . '/build/public_html/plugins/zzother/plugin.json', '{}');
$sh('tar -czf ' . escapeshellarg($tmp . '/source/zznewplug.tar.gz') . ' -C ' . escapeshellarg($tmp . '/build/public_html/plugins') . ' zzother zznewplug');
$before = $state($tree);
list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
check($rc !== 0 && strpos($said, "does not hold the directory 'zznewplug' alone") !== false && $state($tree) === $before,
	'is refused, and the tree is as it was', "exit $rc: $said");
$package($tmp . '/build', 'plugin', 'zznewplug', '0.8.99');
file_put_contents($tmp . '/source/zznewplug.tar.gz', substr((string)file_get_contents($tmp . '/source/zznewplug.tar.gz'), 0, 150));
list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
check(is_file($tree . '/plugins/zznewplug/includes/old.php') && !is_file($tree . '/plugins/zznewplug/includes/new.php') && scandir($tmp . '/work') === array('.', '..'),
	'one that ends in the middle changes nothing, and leaves nothing behind', "exit $rc: $said");

section('A site that cannot say which release it runs');

$runs(null);
$publish('plugin', 'zznewplug', '0.8.98');
$before = $state($site);
list($rc, $said) = $install('plugin', 'zznewplug', '--files-only');
check($rc === 4 && $has($said, 'refused: This plugin is from release 0.8.98, and the release this site runs could not be read. Update the site first, then install it.')
	&& $state($site) === $before, 'refuses every package that names one', "exit $rc: $said");

// ---------------------------------------------------------------------------
section('An uploaded package');

$runs('0.8.99');
$package($site, 'plugin', 'zznewplug', '0.8.97', 'old');
/** The package unpacked where the web user leaves an upload, handed to root. The installed copy ends a run that got past the check. */
$upload = function (?string $release) use ($site, $tmp, $package, $install, $sh): array {
	$dir = $package($tmp . '/build', 'plugin', 'zznewplug', $release);
	$stage = $site . '/uploads/staging/' . bin2hex(random_bytes(4));
	mkdir($stage, 0755);
	$sh('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($stage . '/'));
	return $install('plugin', '--staged=' . $stage . '/zznewplug');
};
$live = $state($tree . '/plugins');
list($rc, $said) = $upload('0.8.100');
check($rc === 4 && $has($said, $sentence('plugin', '0.8.100', '0.8.99')) && strpos($said, 'verdict: signed') !== false,
	'a newer one: verified, then exit 4 and the sentence', "exit $rc: $said");
foreach (array('0.8.99' => '0.8.99', 'none' => null) as $what => $release) {
	list($rc, $said) = $upload($release);
	check($rc === 2 && strpos($said, 'already installed') !== false, "release $what: past the check, to the next question", "exit $rc: $said");
}
$dir = $package($tmp . '/build', 'plugin', 'zznewplug', '0.8.100');
file_put_contents($dir . '/includes/new.php', "<?php // edited\n");
mkdir($site . '/uploads/staging/edited', 0755);
$sh('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($site . '/uploads/staging/edited/'));
list($rc, $said) = $install('plugin', '--staged=' . $site . '/uploads/staging/edited/zznewplug');
check($rc === 3 && strpos($said, 'from release') === false, 'one that does not verify gets the warning, whatever release it names', "exit $rc: $said");
check($state($tree . '/plugins') === $live, 'the installed copy is untouched throughout');
check(scandir($tmp . '/work') === array('.', '..'), 'and no refusal leaves its working directory behind', implode(' ', scandir($tmp . '/work')));

// The keys a package proves are written by root alone, which this test is not: the order is read.
foreach (array('utils/install_extension.php' => 'install_extension_persist_keys($verdict);', 'includes/AbstractExtensionManager.php' => 'PackageSignature::persistProvenKeys(PackageSignature::withoutTrust(') as $file => $writes) {
	$source = (string)file_get_contents(PathHelper::getIncludePath($file));
	$asks = strpos($source, 'ReleaseProvenance::newerThanSite(');
	check($asks !== false && strpos($source, $writes) > $asks, "$file asks before it records a key");
}

// ---------------------------------------------------------------------------
section('A plugin with a server part, in another copy than the release holds');

/** The stand-in site's release, as its statement names it: what it holds of the plugin. */
$holds = function (?string $hash) use ($tree) {
	file_put_contents($tree . '/RELEASE_STATEMENT', json_encode(array('envelope' => array('payload' => base64_encode(json_encode(
		array('version' => '0.8.99', 'artifacts' => array('core' => 'x') + ($hash === null ? array() : array('plugin/zznewplug' => $hash)))))))));
};
/** The upload, its manifest naming a host installer or not, and the notes the run printed. */
$notes = function (bool $server_part) use ($site, $tmp, $package, $install, $sh, $release_key): array {
	$dir = $package($tmp . '/build', 'plugin', 'zznewplug', '0.8.98');
	if ($server_part) {
		file_put_contents($dir . '/plugin.json', json_encode(array('name' => 'zznewplug', 'version' => '1.0.0', 'host_installer' => 'includes/new.php')));
		TreeManifestPublisher::write($dir, $tmp . '/build', $release_key);
	}
	$stage = $site . '/uploads/staging/' . bin2hex(random_bytes(4));
	mkdir($stage, 0755);
	$sh('cp -a ' . escapeshellarg($dir) . ' ' . escapeshellarg($stage . '/'));
	list($rc, $said) = $install('plugin', '--staged=' . $stage . '/zznewplug');
	return array(PackageSignature::statementSubject((string)file_get_contents($dir . '/RELEASE_MANIFEST')), preg_match('/^note: .* will not run from this copy/m', $said), $said);
};
$holds(str_repeat('0', 64));
list($hash, $noted, $said) = $notes(true);
check($noted === 1 && strpos($said, 'verdict: signed') !== false, 'an older signed copy goes on, and the transcript says its server part will not run', $said);
check($notes(false)[1] === 0, 'one with no server part has no such note');
$holds($hash);
check($notes(true)[1] === 0, 'nor has the copy the release holds');
$holds(null);
check($notes(true)[1] === 1, 'one the release does not hold has it');
unlink($tree . '/RELEASE_STATEMENT');
check($notes(true)[1] === 0, 'a core with no statement says nothing of it');
$dir = $package($tmp . '/build', 'plugin', 'server_manager', '0.8.98');
$holds(str_repeat('0', 64));
$said = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($tree . '/includes/PathHelper.php', true)
	. '; echo PackageInstallPage::serverPart(' . var_export($dir, true) . ', array()) === "" ? "silent" : "said";') . ' 2>&1');
check($said === 'said', 'a plugin whose files root starts without an installer has it too', $said);
unlink($tree . '/RELEASE_STATEMENT');

// ---------------------------------------------------------------------------
section('An upgrade whose source publishes while it downloads');

// The upgrade's own functions, taken out of its script: the script runs when loaded.
$source = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
$code = '';
foreach (array('upgrade_staged_core_version', 'upgrade_refuse_newer_than_core', 'upgrade_refuse_other_copy', 'download_extension_set') as $function) {
	$found = preg_match('/^\tfunction ' . $function . '\(.*?^\t}$/ms', $source, $m) === 1;
	check($found, "upgrade.php has $function()");
	$code .= $found ? $m[0] . "\n" : '';
}
eval('function upgrade_echo($m) {} '
	. 'function upgrade_abort($title, $detail = "") { throw new Exception(trim(html_entity_decode(strip_tags($title . ": " . $detail)))); } '
	. 'function upgrade_verify_staged($dir, $root, $label) { $GLOBALS["nr_verified"][] = $label; } ' . $code);
check(preg_match('/\$staged_version_aside = [^;]*VERSION\.until-deploy[^;]*;.*\$core_version = upgrade_staged_core_version\(\$staged_version_aside\);\s*\$taken\[.theme.\]  = download_extension_set\(/s', $source) === 1,
	'the core\'s release is read from where the upgrade put its VERSION aside, before the first download');

$stage = $tmp . '/stage';
$aside = $stage . '/VERSION.until-deploy';
$download = function (string $core, ?string $release) use ($stage, $aside, $publish, $port): array {
	harness_remove_tree($stage);
	mkdir($stage . '/public_html/plugins', 0755, true);
	file_put_contents($aside, $core . "\n");
	$publish('plugin', 'zznewplug', $release);
	$GLOBALS['nr_verified'] = array();
	$skipped = array();
	try {
		// As the upgrade calls it, with the staged VERSION aside.
		$taken = download_extension_set(array('zznewplug'), array('zznewplug' => 'http://127.0.0.1:' . $port . '/?download=zznewplug'),
			'plugin', 'plugins', $stage . '/public_html', upgrade_staged_core_version($aside), $skipped);
		return array($taken, $skipped, '');
	} catch (Exception $e) {
		return array(array(), $skipped, $e->getMessage());
	}
};
list($taken, $skipped, $why) = $download('0.9.10', '0.9.11');
check($taken === array() && strpos($why, 'The upgrade source published release 0.9.11 while this upgrade was downloading (the plugin zznewplug is from it, the downloaded core is 0.9.10). Nothing has been deployed. Start the upgrade again.') !== false,
	'a plugin one release newer than the downloaded core ends the upgrade, and says to start again', $why);
check($GLOBALS['nr_verified'] === array('plugin zznewplug'), 'after the package was verified');
foreach (array('0.9.10' => 'of the core\'s own release', '0.9.9' => 'of an earlier one') as $release => $what) {
	list($taken, $skipped, $why) = $download('0.9.10', (string)$release);
	check($taken === array('zznewplug') && $why === '', "a plugin $what goes on, though it is newer than the site", $why);
}
list($taken, $skipped, $why) = $download('0.9.10', null);
check($taken === array('zznewplug') && $why === '', 'and so does one that names no release', $why);
unlink($aside);
$why = '';
try { upgrade_staged_core_version($aside); } catch (Exception $e) { $why = $e->getMessage(); }
check(strpos($why, 'the release of the downloaded core could not be read') !== false && strpos($why, 'Nothing has been deployed') !== false,
	'a core whose release cannot be read ends the upgrade with a sentence of its own', $why);

// After a self-update the new upgrade.php runs against the site's old includes/.
$old = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('class ReleaseProvenance {} function upgrade_abort($t, $d = "") { echo $t; exit(1); } '
	. $code . ' upgrade_refuse_newer_than_core("/none", "0.9.10", "plugin x"); echo "went on";') . ' 2>&1');
check($old === 'went on', 'an upgrade whose old includes/ cannot compare goes on without the check', $old);

// ---------------------------------------------------------------------------
section('What the page shows');

check(RootRequest::EXIT_TOO_NEW === 4 && preg_match('/^const EXIT_TOO_NEW = 4;$/m', (string)file_get_contents(PathHelper::getIncludePath('utils/install_extension.php'))) === 1,
	'the page and the program mean the same exit code');
$node = trim((string)shell_exec('command -v node'));
if ($node === '') {
	harness_skip('the panel shows the sentence', 'no node on this box');
} else {
	file_put_contents($tmp . '/panel.mjs', <<<'JS'
import fs from 'fs';
import vm from 'vm';
const answer = JSON.parse(process.argv[3]);
const parts = { '.jy-rootreq__state': {}, '.jy-rootreq__note': {}, '.jy-rootreq__log': {} };
const box = { getAttribute: (n) => (n === 'data-request' ? 'x' : ''), setAttribute() {}, querySelector: (s) => parts[s] };
const ctx = { window: { joineryApi: { post: () => Promise.resolve(answer) } }, setTimeout() {},
	document: { readyState: 'complete', querySelectorAll: () => [box] } };
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), ctx);
await new Promise((r) => setImmediate(r));
console.log(JSON.stringify([parts['.jy-rootreq__state'].textContent, parts['.jy-rootreq__note'].textContent]));
JS);
	$panel = function (int $exit, string $transcript) use ($node, $tmp): array {
		$answer = json_encode(array('state' => 'failed', 'finished' => true, 'exit_code' => $exit, 'transcript' => $transcript, 'actor' => 'present'));
		return (array)json_decode((string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp . '/panel.mjs') . ' '
			. escapeshellarg(PathHelper::getIncludePath('assets/js/root-request.js')) . ' ' . escapeshellarg($answer) . ' 2>&1'), true);
	};
	$line = $sentence('plugin', '0.8.100', '0.8.99');
	check($panel(4, "verdict: signed\n$line\n") === array('Failed', substr($line, strlen('refused: '))), 'the panel shows the sentence', json_encode($panel(4, "verdict: signed\n$line\n")));
	check($panel(4, 'something else') === array('Failed', 'exit 4') && $panel(1, $line) === array('Failed', 'exit 1'), 'and any other failure its exit code');
}

harness_finish();
