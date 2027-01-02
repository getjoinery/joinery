<?php
/** @joinery-test
 * name: package_signature
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What root will put on the box (specs/package_signing.md WP2).
 *
 * Code reaches a node's tree only when it was built by us. The whole claim
 * rests on one class: PackageSignature::verify() says `signed` for exactly the
 * bytes a manifest our key signed describes, and something else — with a
 * sentence — for everything that is not that. Each verdict below is a way an
 * archive could be wrong that a wrong verifier would wave through.
 *
 * A throwaway keypair is minted here and never printed. The fixture tree is a
 * signed plugin, the same shape publish_upgrade.php ships (paths relative to
 * the site root, manifest at the artifact's root), signed with the real writer.
 *
 * Run: php tests/run.php --only=tests/security/package_signature_test.php
 *
 * @version 1.9 - the originals kept for a local fork in .original/ are checked as the package they are
 * @version 1.8 - a replaced copy in .replaced/ is checked as the package it was
 * @version 1.7 - carriesTrustedListing() and isShipped(): whose package an installed one is
 * @version 1.6 - a plugin's own vendor/ is signed whole, a vendor .gitignore and .git left out, and git ignores
 *   none of it (specs/plugin_own_vendor.md WP1)
 * @version 1.3 - the fork mark written false then true leaves a package unedited; an unreadable file is not
 *                an edit (reviewer2 F1, F4)
 * @version 1.2 - editedSinceInstall(): a changed, added or removed file is an edit and is named; unsigned
 *                and a stranger's key are not; one answer per request (specs/local_edits_detected.md)
 * @version 1.5 - verifyTree() counts an unsigned sandboxed plugin as unsigned code
 * @version 1.4 - verifyTree(): a core manifest of another release than the code is wrong_release; a changed
 *                file beside this release's manifest stays tampered
 * @version 1.3 - verifyTree() hands back the core package's verdict
 * @version 1.2 - verifyTree() passes over a sandboxed plugin, and judges one with PHP beside its module as native
 * @version 1.1 - verifyTree(): a whole site root, every failure listed, style themes passed over, data
 *                folders never walked, the machine's keys and never the tree's (specs/host_restrictions.md)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// The fixtures are signed by the real writer, so the reader is held to what
// the publisher actually ships. The writer lives in the server_manager plugin;
// a box where it is inactive has nothing to sign with.
if (!class_exists('TreeManifestPublisher')) {
	harness_skip('TreeManifestPublisher is not available here (server_manager inactive)');
	harness_finish();
}

$work = harness_scratch_dir('package_signature') . '/run-' . getmypid();   // this run's own: a concurrent run's rmtree would take it
$rmtree = function ($p) use (&$rmtree) {
	foreach (glob(rtrim($p, '/') . '/{,.}*', GLOB_BRACE) ?: array() as $f) {
		if (basename($f) === '.' || basename($f) === '..') continue;
		is_dir($f) && !is_link($f) ? $rmtree($f) : @unlink($f);
	}
	@rmdir($p);
};
$rmtree($work);
@mkdir($work, 0770, true);
harness_defer(function () use ($work, $rmtree) { $rmtree($work); });

// A throwaway key. The secret half lives in this process and nowhere else.
$pair = sodium_crypto_sign_keypair();
$keys = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$keys_file = $work . '/release_verify_keys';
file_put_contents($keys_file, "# test keys\n\n" . base64_encode($keys['public']) . "\n");

/** A signed plugin tree under a throwaway site root. Returns [site_root, plugin_dir]. */
$signed_plugin = function (string $label, array $files) use ($work, $keys): array {
	$site = $work . '/' . $label;
	$plugin = $site . '/public_html/plugins/fixture';
	foreach ($files as $rel => $bytes) {
		@mkdir(dirname($plugin . '/' . $rel), 0770, true);
		file_put_contents($plugin . '/' . $rel, $bytes);
	}
	TreeManifestPublisher::write($plugin, $site, $keys);
	return array($site, $plugin);
};
$files = array(
	'plugin.json'            => json_encode(array('name' => 'fixture', 'version' => '1.0.0')),
	'includes/Fixture.php'   => "<?php class Fixture {}\n",
	'vendor/autoload.php'    => "<?php // composer\n",
	'config/defaults.php'    => "<?php return array();\n",
);

section('A package we built verifies');

list($site, $plugin) = $signed_plugin('good', $files);
$v = PackageSignature::verify($plugin, $keys_file);
check($v->signed(), 'a signed, untouched package is `signed`', $v->line());
check($v->root === 'public_html/plugins/fixture', 'and the verdict names the directory the manifest describes', $v->root);
check($v->files === 4, 'every file was checked, the plugin\'s vendor/ and config/ included', (string)$v->files);
check($v->key === base64_encode($keys['public']), 'and says which key it verified against');

section('Every way the bytes can be wrong is a distinct verdict');

// One byte. The whole point, stated as a test.
list($site, $plugin) = $signed_plugin('tampered', $files);
file_put_contents($plugin . '/includes/Fixture.php', "<?php class Fixture { /* x */ }\n");
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::TAMPERED, 'a changed file is `tampered`', $v->line());
check($v->file === 'includes/Fixture.php', 'and the verdict names the file', (string)$v->file);

// A file beside the signed set. This is the one a hash-only check misses: every
// listed file is fine, and the archive still carries something nobody signed.
list($site, $plugin) = $signed_plugin('extra', $files);
file_put_contents($plugin . '/includes/Extra.php', "<?php\n");
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::EXTRA_FILE, 'an unlisted file is `extra_file`', $v->line());
check($v->file === 'includes/Extra.php', 'and is named', (string)$v->file);

// Unsigned code inside vendor/ is the B3 case: with vendor listed, it is caught.
list($site, $plugin) = $signed_plugin('vendor_extra', $files);
file_put_contents($plugin . '/vendor/evil.php', "<?php\n");
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::EXTRA_FILE, 'an unlisted file under the plugin\'s vendor/ is caught too', $v->line());

list($site, $plugin) = $signed_plugin('missing', $files);
unlink($plugin . '/vendor/autoload.php');
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::MISSING_FILE, 'an absent listed file is `missing_file`', $v->line());

// A symlink is not a file we signed, whatever it points at.
list($site, $plugin) = $signed_plugin('link', $files);
symlink('/etc/hostname', $plugin . '/includes/link.php');
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::EXTRA_FILE, 'a symlink is refused as an extra file', $v->line());

// Paths a manifest never lists are neither required nor counted against the
// package: a cache/ directory a plugin left behind, its own .gitignore.
list($site, $plugin) = $signed_plugin('excluded', $files);
@mkdir($plugin . '/cache', 0770, true);
file_put_contents($plugin . '/cache/x', 'x');
file_put_contents($plugin . '/.gitignore', "cache\n");
$v = PackageSignature::verify($plugin, $keys_file);
check($v->signed(), 'files the manifest rule never lists do not count as extra', $v->line());
@mkdir($plugin . '/uploads/empty', 0770, true);
$v = PackageSignature::verify($plugin, $keys_file);
check($v->signed(), 'nor do such folders left empty in an installed package', $v->line());

// A folder nobody put a file in is in no list, and code may ask only whether it is there.
list($site, $plugin) = $signed_plugin('empty_folder', $files);
foreach (array('media' => 'media', 'includes/a/b' => 'includes/a', 'cache' => 'cache') as $made => $named) {
	mkdir($plugin . '/' . $made, 0770, true);
	$v = PackageSignature::verify($plugin, $keys_file, array('fresh' => true));
	check($v->verdict === PackageSignature::EXTRA_FILE && $v->file === $named, "an archive with an empty $made is refused, and the folder named", $v->line());
	$v = PackageSignature::verify($plugin, $keys_file);
	check($made === 'cache' ? $v->signed() : $v->verdict === PackageSignature::EXTRA_FILE,
		$made === 'cache' ? 'an installed package may have an empty cache/' : 'and so is an installed package with it', $v->line());
	$rmtree($plugin . '/' . explode('/', $made)[0] . (strpos($made, '/') ? '/a' : ''));
}
$v = PackageSignature::verify($plugin, $keys_file, array('fresh' => true));
check($v->signed(), 'without them the archive is signed', $v->line());

section('Every way the signature can be wrong is a distinct verdict');

list($site, $plugin) = $signed_plugin('unsigned', $files);
unlink($plugin . '/RELEASE_MANIFEST.sig');
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::UNSIGNED, 'no signature is `unsigned`', $v->line());
unlink($plugin . '/RELEASE_MANIFEST');
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::UNSIGNED, 'no manifest is `unsigned`', $v->line());

// Signed, but by somebody else. A stranger's key is the marketplace-of-one
// case this whole spec is about.
$stranger = sodium_crypto_sign_keypair();
list($site, $plugin) = $signed_plugin('stranger', $files);
TreeManifestPublisher::write($plugin, $site, array(
	'secret' => sodium_crypto_sign_secretkey($stranger), 'public' => sodium_crypto_sign_publickey($stranger)));
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::UNKNOWN_KEY, 'a signature by a key we do not hold is `unknown_key`', $v->line());

// The manifest's own bytes altered after signing: the signature no longer
// covers them, which reads as an unknown key — there is no key it verifies under.
list($site, $plugin) = $signed_plugin('edited_manifest', $files);
$body = file_get_contents($plugin . '/RELEASE_MANIFEST');
file_put_contents($plugin . '/RELEASE_MANIFEST', str_replace('includes/Fixture.php', 'includes/Other.php', $body));
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::UNKNOWN_KEY, 'an edited manifest no longer verifies under any key', $v->line());

// No key file, or an empty one: nothing can be verified, and that is its own
// answer rather than a silent pass or a misleading "unknown key".
list($site, $plugin) = $signed_plugin('nokeys', $files);
$v = PackageSignature::verify($plugin, $work . '/no_such_file');
check($v->verdict === PackageSignature::NO_KEYS, 'no key file is `no_keys`', $v->line());
$empty = $work . '/empty_keys';
file_put_contents($empty, "# nothing here\n\n");
$v = PackageSignature::verify($plugin, $empty);
check($v->verdict === PackageSignature::NO_KEYS, 'an empty key file is `no_keys`', $v->line());
$garbage = $work . '/garbage_keys';
file_put_contents($garbage, "not-a-key\n");
$v = PackageSignature::verify($plugin, $garbage);
check($v->verdict === PackageSignature::NO_KEYS, 'a key file with no usable key is `no_keys`', $v->line());

// A manifest is only read AFTER its signature is good, so a malformed one that
// is signed reads as unreadable, and an unsigned malformed one as unsigned.
list($site, $plugin) = $signed_plugin('garbled', $files);
file_put_contents($plugin . '/RELEASE_MANIFEST.sig', "AAAA\n");
$v = PackageSignature::verify($plugin, $keys_file);
check($v->verdict === PackageSignature::UNREADABLE, 'a signature that is not a signature is `unreadable`', $v->line());

section('More than one key, and the key file\'s own format');

// The stable channel will ship a second key; the file is one key per line,
// and a package signed by any of them verifies.
$two = $work . '/two_keys';
file_put_contents($two, base64_encode(sodium_crypto_sign_publickey($stranger)) . "\n" . base64_encode($keys['public']) . "\n");
list($site, $plugin) = $signed_plugin('two', $files);
$v = PackageSignature::verify($plugin, $two);
check($v->signed(), 'a package signed by the second key in the file verifies', $v->line());
check(count(PackageSignature::readKeys($two)) === 2, 'both keys are read');
$dup = $work . '/dup_keys';
file_put_contents($dup, base64_encode($keys['public']) . "\n" . base64_encode($keys['public']) . "\n  \nbad line\n");
check(count(PackageSignature::readKeys($dup)) === 1, 'a repeated key counts once and a bad line is skipped');

section('The node\'s own key file is trusted only when root could have written it');

// A key file the web user can write is a key file the web user can add a key
// to, after which every `signed` answer is theirs. The same guard the host
// converger puts on the scripts it runs: root's or the tree owner's, and no
// write bit for anyone else.
$me = (int)posix_geteuid();
chmod($keys_file, 0644);
check(PackageSignature::keyFileRefusal($keys_file, $me) === '', 'the tree owner\'s 0644 file is trusted');
chmod($keys_file, 0664);
check(PackageSignature::keyFileRefusal($keys_file, $me) !== '', 'a group-writable key file is refused');
chmod($keys_file, 0646);
check(PackageSignature::keyFileRefusal($keys_file, $me) !== '', 'an other-writable key file is refused');
chmod($keys_file, 0644);
if ($me !== 0) {
	check(PackageSignature::keyFileRefusal($keys_file, $me + 1) !== '',
		'a key file owned by neither root nor the tree owner is refused');
}
check(PackageSignature::keyFileRefusal($work . '/no_such_file', $me) !== '', 'a file that cannot be stat\'d is refused');

section('The manifest names its own directory');

// A manifest that describes some other directory is not this package, even
// when every hash in it is right for the bytes on disk.
list($site, $plugin) = $signed_plugin('renamed', $files);
rename($plugin, $site . '/public_html/plugins/other');
$v = PackageSignature::verify($site . '/public_html/plugins/other', $keys_file);
check($v->verdict === PackageSignature::UNREADABLE && strpos($v->detail, 'public_html/plugins/fixture') !== false,
	'a package whose manifest describes another directory is refused, naming both', $v->line());

// A site-root archive (the core) spans public_html/ and maintenance_scripts/,
// so its root is '' and its config/ template is outside the promise.
$core = $work . '/core';
@mkdir($core . '/public_html/utils', 0770, true);
@mkdir($core . '/maintenance_scripts/install_tools', 0770, true);
@mkdir($core . '/config', 0770, true);
file_put_contents($core . '/public_html/utils/upgrade.php', "<?php\n");
file_put_contents($core . '/maintenance_scripts/install_tools/install.sh', "#!/bin/bash\n");
file_put_contents($core . '/config/default_Globalvars_site.php', "<?php\n");
TreeManifestPublisher::write($core, $core, $keys);
$v = PackageSignature::verify($core, $keys_file);
check($v->signed() && $v->root === '', 'a core archive verifies with an empty root', $v->line() . ' root=' . $v->root);

// As the publisher packs it: the config template beside its listed copy, and
// the folders an install puts its themes and plugins in.
file_put_contents($core . '/maintenance_scripts/install_tools/default_Globalvars_site.php', "<?php\n");
TreeManifestPublisher::write($core, $core, $keys);
foreach (PackageSignature::EMPTY_IN_CORE as $dir) {
	mkdir($core . '/' . $dir, 0770, true);
}
$members = TreeManifestPublisher::archiveMembers($core, '.', '');
check(!array_diff(array('./public_html/theme', './public_html/plugins'), $members), 'the publisher ships the folders for themes and plugins empty', json_encode($members));
$v = PackageSignature::verify($core, $keys_file, array('fresh' => true));
check($v->signed(), 'and a core archive with them is signed', $v->line());
mkdir($core . '/public_html/plugins/other', 0770, true);
$v = PackageSignature::verify($core, $keys_file, array('fresh' => true));
check($v->verdict === PackageSignature::EXTRA_FILE && $v->file === 'public_html/plugins/other', 'with another empty one it is refused', $v->line());
rmdir($core . '/public_html/plugins/other');

section('A whole site root: core, every plugin, every theme (verifyTree, host_restrictions D5/D8)');

// A node-shaped site root: core signed first (its manifest lists nothing under
// plugins/ or theme/), then each package signed on its own.
$tree = $work . '/tree';
foreach (array('public_html/index.php' => "<?php echo 1;\n", 'public_html/includes/Core.php' => "<?php class Core {}\n",
		'maintenance_scripts/install_tools/x.sh' => "#!/bin/bash\n") as $rel => $bytes) {
	@mkdir(dirname($tree . '/' . $rel), 0770, true);
	file_put_contents($tree . '/' . $rel, $bytes);
}
@mkdir($tree . '/public_html/plugins', 0770, true);
@mkdir($tree . '/public_html/theme', 0770, true);
TreeManifestPublisher::write($tree, $tree, $keys);
$put = function (string $dir, array $files) {
	foreach ($files as $rel => $bytes) {
		@mkdir(dirname($dir . '/' . $rel), 0770, true);
		file_put_contents($dir . '/' . $rel, $bytes);
	}
};
$put($tree . '/public_html/plugins/good', array('plugin.json' => '{"name":"good"}', 'includes/G.php' => "<?php class G {}\n"));
TreeManifestPublisher::write($tree . '/public_html/plugins/good', $tree, $keys);
$put($tree . '/public_html/theme/shipped', array('theme.json' => '{"name":"shipped"}', 'index.php' => "<?php\n"));
TreeManifestPublisher::write($tree . '/public_html/theme/shipped', $tree, $keys);
// A replaced copy (the old directory, renamed, its manifest still naming
// plugins/good) is checked as the package it was, where one is kept and where
// one lies beside the plugins.
mkdir($tree . '/public_html/plugins/.replaced', 0755);
exec('cp -a ' . escapeshellarg($tree . '/public_html/plugins/good') . ' ' . escapeshellarg($tree . '/public_html/plugins/.replaced/good.20261226224801'));
exec('cp -a ' . escapeshellarg($tree . '/public_html/plugins/good') . ' ' . escapeshellarg($tree . '/public_html/plugins/good.replaced.20261013T000000Z'));
// An unsigned style theme: stylesheets only, nothing that runs.
$put($tree . '/public_html/theme/looks', array('theme.json' => '{"name":"looks","styles":["css/a.css"]}', 'css/a.css' => "body{}\n"));
// Data folders and config/ are never walked: whatever is in them is not code the check owns.
$put($tree, array('uploads/x.php' => "<?php evil();\n", 'config/anything.php' => "<?php\n", 'static_files/y.php' => "<?php\n"));
// The agent files a site writes at the top of public_html: no release ships them, and nothing runs them.
$put($tree, array('public_html/CLAUDE.md' => "# notes\n", 'public_html/GEMINI.md' => "# notes\n", 'public_html/My_notes-2.md' => "# notes\n"));
$style = null;
$core_verdict = null;
$passed_over = null;
$f = PackageSignature::verifyTree($tree, $keys_file, $style, $passed_over, $core_verdict);
check($core_verdict instanceof PackageVerdict && $core_verdict->signed() && $core_verdict->root === '',
	'the core package\'s verdict is handed back, for the code check to write the set it leaves');
check($f === array(), 'a node-shaped tree of signed packages verifies, data folders and config/ never walked',
	json_encode(array_map(function ($x) { return $x['what'] . ': ' . $x['verdict']->line(); }, $f)));
check($passed_over === array(), 'the fourth argument keeps its place for the code check of the release before, and is handed back empty');
check($style === array('looks'), 'an unsigned style theme is not a failure, and is named as passed over', json_encode($style));

// Nothing else passes for an agent file, and one stands in no other package or place.
foreach (array('public_html/GEMINI.md.php', 'public_html/x.php', 'public_html/.hidden.md', 'public_html/a.b.md', 'public_html/includes/CLAUDE.md', 'maintenance_scripts/CLAUDE.md') as $stray) {
	$put($tree, array($stray => "x\n"));
	$f = PackageSignature::verifyTree($tree, $keys_file);
	check(count($f) === 1 && $f[0]['kind'] === 'core' && $f[0]['verdict']->verdict === PackageSignature::EXTRA_FILE && $f[0]['verdict']->file === $stray,
		"$stray is a file nobody signed, beside the agent files", $f ? $f[0]['verdict']->line() : 'no failure');
	unlink($tree . '/' . $stray);
}
symlink($tree . '/public_html/CLAUDE.md', $tree . '/public_html/LINK.md');
$f = PackageSignature::verifyTree($tree, $keys_file);
check(count($f) === 1 && $f[0]['verdict']->file === 'public_html/LINK.md', 'a link named like an agent file is not one', $f ? $f[0]['verdict']->line() : 'no failure');
unlink($tree . '/public_html/LINK.md');
file_put_contents($tree . '/public_html/plugins/good/CLAUDE.md', "x\n");
$f = PackageSignature::verifyTree($tree, $keys_file);
check(count($f) === 1 && $f[0]['name'] === 'good' && $f[0]['verdict']->file === 'CLAUDE.md', 'nor is one inside a plugin', $f ? $f[0]['verdict']->line() : 'no failure');
unlink($tree . '/public_html/plugins/good/CLAUDE.md');
foreach (array('CLAUDE.md', 'GEMINI.md', 'AGENTS.md', 'a-b_C9.md', 'CLAUDE.php.md', '-x.md', '.md', 'CLAUDE.MD', "CLAUDE.md\n", 'x.php') as $name) {
	try {
		AgentFile::validate_target_filename($name);
		$ok = true;
	} catch (AgentFileException $e) {
		$ok = false;
	}
	check((preg_match(PackageSignature::AGENT_FILE_PATTERN, 'public_html/' . $name) === 1) === $ok, json_encode($name) . ($ok ? ' is' : ' is not') . ' a name the site may write, to the check and to the writer alike');
}

$put($tree . '/public_html/plugins/evil', array('plugin.json' => '{"name":"evil"}'));
// A sandboxed plugin (manifest.json and src/) is code like any other: unsigned, it is a failure.
$put($tree . '/public_html/plugins/notify', array('manifest.json' => '{"name":"notify"}', 'src/main.php' => "<?php\n"));
check(SandboxPlugins::isSandboxedDir($tree . '/public_html/plugins/notify'), 'the fixture folder is a sandboxed plugin');
$put($tree . '/public_html/theme/pagey', array('theme.json' => '{"name":"pagey"}', 'index.php' => "<?php\n"));
file_put_contents($tree . '/public_html/plugins/loose.php', "<?php\n");
file_put_contents($tree . '/public_html/plugins/.replaced/loose.php', "<?php\n");
$put($tree . '/public_html/plugins/.replaced/evil.20261226224801', array('plugin.json' => '{"name":"evil"}'));
file_put_contents($tree . '/public_html/plugins/.replaced/good.20261226224801/includes/G.php', "<?php class G { /* y */ }\n");
file_put_contents($tree . '/public_html/plugins/good/includes/G.php', "<?php class G { /* x */ }\n");
file_put_contents($tree . '/maintenance_scripts/install_tools/extra.sh', "#!/bin/bash\n");
$f = PackageSignature::verifyTree($tree, $keys_file);
$got = array();
foreach ($f as $x) { $got[$x['kind'] . ' ' . $x['name']] = $x['verdict']->verdict . ($x['verdict']->file ? ' ' . $x['verdict']->file : ''); }
ksort($got);
check($got === array(
		'core ' => 'extra_file maintenance_scripts/install_tools/extra.sh',
		'plugin .replaced/evil.20261226224801' => 'unsigned',
		'plugin .replaced/good.20261226224801' => 'tampered includes/G.php',
		'plugin .replaced/loose.php' => 'extra_file',
		'plugin evil' => 'unsigned',
		'plugin good' => 'tampered includes/G.php',
		'plugin loose.php' => 'extra_file',
		'plugin notify' => 'unsigned',
		'theme pagey' => 'unsigned',
	), 'every failure is listed, one per package: an added core file, an unsigned plugin and page theme, an unsigned sandboxed plugin, an edited plugin, a loose file, and the same three among the replaced copies',
	json_encode($got));

PathHelper::deleteTree($tree . '/public_html/plugins/.replaced');
symlink($work, $tree . '/public_html/plugins/.replaced');
$f = array_values(array_filter(PackageSignature::verifyTree($tree, $keys_file), function ($x) { return $x['name'] === '.replaced'; }));
check(count($f) === 1 && $f[0]['verdict']->verdict === PackageSignature::EXTRA_FILE, 'a link where replaced copies are kept is a failure, not followed',
	$f ? $f[0]['verdict']->line() : 'no failure');
unlink($tree . '/public_html/plugins/.replaced');

// The originals a site keeps for its local forks (ForkOriginal) are read the
// same way: plugins/.original/<name>.start and <name>.next are each the
// package <name>, whole or not.
$put($tree . '/public_html/plugins/kept', array('plugin.json' => '{"name":"kept"}', 'includes/K.php' => "<?php class K {}\n", 'views/k.php' => "<?php\n"));
TreeManifestPublisher::write($tree . '/public_html/plugins/kept', $tree, $keys);
mkdir($tree . '/public_html/plugins/.original', 0755);
exec('cp -a ' . escapeshellarg($tree . '/public_html/plugins/kept') . ' ' . escapeshellarg($tree . '/public_html/plugins/.original/kept.start'));
exec('cp -a ' . escapeshellarg($tree . '/public_html/plugins/kept') . ' ' . escapeshellarg($tree . '/public_html/plugins/.original/kept.next'));
$kept_only = function (array $f): array {
	$got = array();
	foreach ($f as $x) {
		if (strpos($x['name'], PackageSignature::ORIGINAL_DIR) === 0) {
			$got[$x['kind'] . ' ' . $x['name']] = $x['verdict']->verdict . ($x['verdict']->file ? ' ' . $x['verdict']->file : '');
		}
	}
	ksort($got);
	return $got;
};
check(PackageSignature::packageEntries($tree . '/public_html/plugins')['.original/kept.start'] === 'kept'
	&& PackageSignature::packageEntries($tree . '/public_html/plugins')['.original/kept.next'] === 'kept',
	'a kept original is an entry of its own, named for the package it is');
$got = $kept_only(PackageSignature::verifyTree($tree, $keys_file));
check($got === array(), 'a whole kept original verifies as the package it is', json_encode($got));
unlink($tree . '/public_html/plugins/.original/kept.start/views/k.php');
file_put_contents($tree . '/public_html/plugins/.original/kept.next/includes/K.php', "<?php class K { /* y */ }\n");
file_put_contents($tree . '/public_html/plugins/.original/loose.php', "<?php\n");
$got = $kept_only(PackageSignature::verifyTree($tree, $keys_file));
check($got === array(
		'plugin .original/kept.next' => 'tampered includes/K.php',
		'plugin .original/kept.start' => 'missing_file views/k.php',
		'plugin .original/loose.php' => 'extra_file',
	), 'one that holds part of its list reads missing_file, a changed one tampered, and a loose file beside them is nobody\'s', json_encode($got));
PathHelper::deleteTree($tree . '/public_html/plugins/.original');
symlink($work, $tree . '/public_html/plugins/.original');
$f = array_values(array_filter(PackageSignature::verifyTree($tree, $keys_file), function ($x) { return $x['name'] === '.original'; }));
check(count($f) === 1 && $f[0]['verdict']->verdict === PackageSignature::EXTRA_FILE, 'a link where kept originals belong is a failure, not followed',
	$f ? $f[0]['verdict']->line() : 'no failure');
unlink($tree . '/public_html/plugins/.original');
PathHelper::deleteTree($tree . '/public_html/plugins/kept');

// A container recreated from an older image: upgraded code beside the older
// release's signed manifest. Every file the upgrade changed fails; the answer
// is the release mismatch, not whichever changed file the walk reached first.
$older = $work . '/older';
$put($older, array('public_html/VERSION' => "0.8.492\n", 'public_html/RELEASE_STATEMENT' => "{\"old\":1}\n",
	'public_html/index.php' => "<?php echo 1;\n", 'maintenance_scripts/install_tools/x.sh' => "#!/bin/bash\n"));
TreeManifestPublisher::write($older, $older, $keys);
$put($older, array('public_html/VERSION' => "0.8.494\n", 'public_html/RELEASE_STATEMENT' => "{\"new\":1}\n"));
$core_verdict = null;
$f = PackageSignature::verifyTree($older, $keys_file, $style, $passed_over, $core_verdict);
check(count($f) === 1 && $f[0]['kind'] === 'core' && $f[0]['verdict']->verdict === PackageSignature::WRONG_RELEASE
	&& $f[0]['verdict']->file === 'public_html/VERSION' && strpos($f[0]['verdict']->detail, 'release 0.8.494') !== false
	&& $core_verdict->verdict === PackageSignature::WRONG_RELEASE && !$core_verdict->signed(),
	'a manifest listing another release\'s VERSION is wrong_release, naming the code\'s release; still a failure',
	$f ? $f[0]['verdict']->line() : 'no failure');
$put($older, array('public_html/VERSION' => "0.8.492\n", 'public_html/RELEASE_STATEMENT' => "{\"old\":1}\n",
	'public_html/index.php' => "<?php echo 2;\n"));
$f = PackageSignature::verifyTree($older, $keys_file);
check(count($f) === 1 && $f[0]['verdict']->verdict === PackageSignature::TAMPERED && $f[0]['verdict']->file === 'public_html/index.php',
	'a changed file beside a manifest of this release is still tampered', $f ? $f[0]['verdict']->line() : 'no failure');

// The keys are the machine's, never the tree's: a tree carrying a key file of
// its own (an archive being restored) is not checked against it.
copy($keys_file, $tree . '/config/release_verify_keys');
$f = PackageSignature::verifyTree($tree);
check($f !== array() && $f[0]['kind'] === 'core' && in_array($f[0]['verdict']->verdict, array(PackageSignature::UNKNOWN_KEY, PackageSignature::NO_KEYS), true),
	'with no key file named, the running site\'s own keys decide, not a key file inside the tree', $f ? $f[0]['verdict']->line() : 'no failure');

section('Edited since install: only a changed, added or removed file counts (specs/local_edits_detected.md)');

list($site, $plugin) = $signed_plugin('edit_none', $files);
check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null, 'an untouched package is not edited');

list($site, $plugin) = $signed_plugin('edit_changed', $files);
file_put_contents($plugin . '/includes/Fixture.php', "<?php class Fixture { /* mine */ }\n");
$e = PackageSignature::editedSinceInstall($plugin, $keys_file);
check($e !== null && $e->file === 'includes/Fixture.php', 'a changed file is an edit, and the file is named', $e ? $e->line() : 'null');

list($site, $plugin) = $signed_plugin('edit_added', $files);
file_put_contents($plugin . '/includes/Mine.php', "<?php\n");
$e = PackageSignature::editedSinceInstall($plugin, $keys_file);
check($e !== null && $e->file === 'includes/Mine.php', 'an added file is an edit', $e ? $e->line() : 'null');

list($site, $plugin) = $signed_plugin('edit_removed', $files);
unlink($plugin . '/config/defaults.php');
$e = PackageSignature::editedSinceInstall($plugin, $keys_file);
check($e !== null && $e->verdict === PackageSignature::MISSING_FILE, 'a removed file is an edit', $e ? $e->line() : 'null');

// Not edits: no listing to compare against, or a key this machine does not
// trust. Those are the Unsigned badge's business.
list($site, $plugin) = $signed_plugin('edit_unsigned', $files);
unlink($plugin . '/' . PackageSignature::MANIFEST_NAME);
check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null, 'an unsigned package is never reported as edited');

list($site, $plugin) = $signed_plugin('edit_stranger', $files);
$stranger_keys = $work . '/stranger_keys';
file_put_contents($stranger_keys, base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())) . "\n");
file_put_contents($plugin . '/includes/Fixture.php', "<?php // changed\n");
check(PackageSignature::editedSinceInstall($plugin, $stranger_keys) === null, 'nor is one signed by a key this machine does not trust');

// The fork mark is written into the signed manifest. Writing back the value
// it shipped with gives back the signed bytes, so updates off then
// updates on, on an untouched package leaves it untouched (reviewer2 F1). The
// fixture's manifest is laid out the way json_encode would NOT write it.
list($site, $plugin) = $signed_plugin('edit_fork_mark', array_merge($files, array(
	'plugin.json' => "{\n  \"name\": \"fixture\",\n  \"version\": \"1.0.0\",\n  \"description\": \"a/b\",\n  \"receives_upgrades\": true\n}\n",
)));
$writer = new class extends PluginManager {
	public $dir = '';
	protected function getExtensionPath($name) { return $this->dir; }
};
$writer->dir = $plugin;
$writer->writeManifestReceivesUpgrades('fixture', false);
$m = json_decode((string)file_get_contents($plugin . '/plugin.json'), true);
check(($m['receives_upgrades'] ?? null) === false && ($m['description'] ?? null) === 'a/b',
	'Updates off writes false and keeps every other member', json_encode($m));
$writer->writeManifestReceivesUpgrades('fixture', true);
check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null,
	'then updates on restores the signed bytes: not edited', (string)file_get_contents($plugin . '/plugin.json'));

// A file this process cannot read is no evidence of an edit (a deploy midway
// through putting permissions back). Root reads anything, so only as non-root.
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	list($site, $plugin) = $signed_plugin('edit_unreadable', $files);
	chmod($plugin . '/includes/Fixture.php', 0000);
	check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null, 'an unreadable file is not an edit');
	chmod($plugin . '/includes/Fixture.php', 0644);
}

// Once per request: the page asks for each package once, and a second ask is
// the first answer, not a second walk.
list($site, $plugin) = $signed_plugin('edit_cached', $files);
check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null, 'the first answer is read from the files');
file_put_contents($plugin . '/includes/Fixture.php', "<?php // later\n");
check(PackageSignature::editedSinceInstall($plugin, $keys_file) === null, 'and the same request gets the same answer');

section('Whose package it is: a listing a trusted key signed, edited since or not');

list($site, $plugin) = $signed_plugin('ours_untouched', $files);
check(PackageSignature::carriesTrustedListing($plugin, $keys_file), 'an untouched package carries our listing');

list($site, $plugin) = $signed_plugin('ours_edited', $files);
file_put_contents($plugin . '/includes/Fixture.php', "<?php class Fixture { /* mine */ }\n");
check(PackageSignature::carriesTrustedListing($plugin, $keys_file), 'so does one whose files were changed here since');

list($site, $plugin) = $signed_plugin('ours_no_listing', $files);
unlink($plugin . '/' . PackageSignature::MANIFEST_NAME);
check(!PackageSignature::carriesTrustedListing($plugin, $keys_file), 'a package with no listing does not');

list($site, $plugin) = $signed_plugin('ours_stranger', $files);
check(!PackageSignature::carriesTrustedListing($plugin, $stranger_keys), 'nor does one signed by a key this machine does not trust');

// isShipped(): the listing answers first; without one the source's catalog
// does, and where that is unknown the answer is yes.
if (!MarketplaceClient::is_root()) {
	$published = null;
	try { $published = MarketplaceClient::published_names('plugins'); } catch (Throwable $e) {}
	list($site, $plugin) = $signed_plugin('shipped_unlisted', $files);
	unlink($plugin . '/' . PackageSignature::MANIFEST_NAME);
	$writer->dir = $plugin;
	$unlisted = 'no_such_plugin_in_any_catalog';
	check($writer->isShipped($unlisted) === ($published === null),
		'a package with no listing that the catalog does not name is not shipped (shipped only where the catalog is unknown)',
		$published === null ? 'catalog unknown' : 'catalog known');
	if (is_array($published) && $published !== array()) {
		check($writer->isShipped($published[0]) === true, 'a package with no listing that the catalog names is shipped', $published[0]);
	}
}

section('A plugin\'s own vendor/ is signed whole (specs/plugin_own_vendor.md WP1)');

// Libraries are full of folders the site's mutable-folder rule names: psr/cache,
// a logs/ helper, uploads/, node_modules/. Under a plugin's vendor/ every file
// is signed but a .git folder's and a .gitignore.
$vendor_files = $files + array(
	'vendor/psr/cache/src/x.php'  => "<?php // psr cache\n",
	'vendor/a/logs/y.php'         => "<?php // a logs helper\n",
	'vendor/a/schema.sql'         => "CREATE TABLE t (id int);\n",
	'vendor/x/node_modules/z.js'  => "// z\n",
	'vendor/x/uploads/u.php'      => "<?php // u\n",
	'vendor/a/.gitignore'         => "",
);
$library_files = array('vendor/psr/cache/src/x.php', 'vendor/a/logs/y.php', 'vendor/a/schema.sql',
	'vendor/x/node_modules/z.js', 'vendor/x/uploads/u.php');
list($site, $plugin) = $signed_plugin('own_vendor', $vendor_files);
$listing = PackageSignature::parse((string)file_get_contents($plugin . '/' . PackageSignature::MANIFEST_NAME)) ?? array();
$missing = array();
foreach ($library_files as $rel) {
	if (!isset($listing['public_html/plugins/fixture/' . $rel])) { $missing[] = $rel; }
}
check($missing === array(), 'every library file in the plugin\'s vendor/ is in its manifest, cache/, logs/, node_modules/ and uploads/ included',
	implode(', ', $missing));
check(!isset($listing['public_html/plugins/fixture/vendor/a/.gitignore']), 'a .gitignore inside vendor/ stays unlisted');
check(PackageSignature::excluded('public_html/plugins/fixture/vendor/a/.git/HEAD'), 'a .git folder inside vendor/ is left out');
check(PackageSignature::excluded('public_html/plugins/fixture/cache/x.php'), 'outside vendor/, the plugin\'s cache/ is still left out');
check(PackageSignature::excluded('vendor/psr/cache/src/x.php'), 'the site\'s own vendor/ is still not signed');
$v = PackageSignature::verify($plugin, $keys_file);
check($v->signed(), 'the plugin with its own vendor/ verifies', $v->line());
foreach ($library_files as $rel) {
	list($site, $plugin) = $signed_plugin('own_vendor_edit_' . md5($rel), $vendor_files);
	file_put_contents($plugin . '/' . $rel, "changed\n");
	$v = PackageSignature::verify($plugin, $keys_file);
	check($v->verdict === PackageSignature::TAMPERED && $v->file === $rel, 'editing ' . $rel . ' is `tampered`', $v->line());
}

// Git must not drop a library file from the commit: the negation at the end of
// both ignore files re-includes everything under a plugin's vendor/.
$repo = dirname(PathHelper::getBasePath());
if (is_dir($repo . '/.git')) {
	$paths = array();
	foreach (array_merge($library_files, array('vendor/a/debug.log', 'vendor/a/old.bak', 'vendor/a/dump.sql.gz')) as $rel) {
		$paths[] = 'public_html/plugins/fixture/' . $rel;
	}
	$out = array(); $rc = 0;
	exec('git -C ' . escapeshellarg($repo) . ' check-ignore --no-index ' . implode(' ', array_map('escapeshellarg', $paths)) . ' 2>&1', $out, $rc);
	check($rc === 1 && $out === array(), 'git ignores no file under a plugin\'s vendor/', implode(' ', $out));
	$out = array(); $rc = 0;
	exec('git -C ' . escapeshellarg($repo) . ' check-ignore --no-index public_html/plugins/fixture/x.log 2>&1', $out, $rc);
	check($rc === 0, 'a .log outside vendor/ is still ignored');
} else {
	harness_skip('git ignores no file under a plugin\'s vendor/', 'not a checkout');
}

section('The parser refuses a listing that reaches outside itself');

check(PackageSignature::parse("abc\n") === null, 'a line that is not two fields is refused');
check(PackageSignature::parse(str_repeat('a', 64) . "  ../etc/passwd\n") === null, 'a path with .. is refused');
check(PackageSignature::parse(str_repeat('a', 64) . "  /etc/passwd\n") === null, 'an absolute path is refused');
check(PackageSignature::parse("# comment\n\n" . str_repeat('a', 64) . "  public_html/x.php\n") === array('public_html/x.php' => str_repeat('a', 64)),
	'comments and blank lines are skipped, and the entry is path => hash');
check(PackageSignature::commonRoot(array('public_html/a', 'maintenance_scripts/b')) === '', 'a core listing has no common root');
check(PackageSignature::commonRoot(array('public_html/plugins/x/plugin.json')) === 'public_html/plugins/x',
	'a one-file listing\'s root is its directory');

$rmtree($work);

harness_finish();
