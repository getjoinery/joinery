<?php
/** @joinery-test
 * name: extension_staging
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/utils/install_extension.php]
 */
/**
 * Uploading an extension: unpacked and checked by the web user, verified and
 * installed by root.
 *
 * The web user cannot write the code tree (specs/read_only_tree.md). The queue
 * and the staging area are both web-writable, so a request to install a staged
 * directory proves nothing about who asked — which is why root verifies the
 * package against the release key before it moves anything, and installs an
 * unverified one only on the owner's acknowledgement, under the unsigned
 * restrictions (specs/package_signing.md). What the web side does is open the
 * archive somewhere it can do no harm and refuse everything wrong with it.
 *
 * Run: php tests/unit/extension_staging_test.php
 *
 * @version 1.8 - what a refused archive leaves is looked for by its own mark: other suites stage beside it
 * @version 1.7 - the fork mark's call carries the record of the copy it replaced (fork_record.md D5)
 * @version 1.6 - on the publishing box a sandboxed plugin from disk is checked against the switch and recorded sandboxed
 * @version 1.5 - the publishing box refuses an unverified staged package ahead of the acknowledgement (D6);
 *                declares the installer it reads as covered
 * @version 1.4 - on a host that refuses unsigned packages the installer refuses before any acknowledgement,
 *                in both forms (specs/host_restrictions.md D3)
 * @version 1.3 - the fork mark is the live manifest, written by the staged form (specs/package_replace_on_upload.md)
 * @version 1.2 - only an uploaded theme is preserved on deploy (review round 2, R2)
 * @version 1.1 - pins the verification step (specs/package_signing.md WP2)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$work = harness_scratch_dir('extension_staging');
$made = array();

/** Build a zip from [entry => bytes]. */
$zip_of = function (string $name, array $entries) use ($work, &$made): string {
	$path = $work . '/' . $name;
	@unlink($path);
	$z = new ZipArchive();
	$z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
	foreach ($entries as $entry => $bytes) {
		$z->addFromString($entry, $bytes);
	}
	$z->close();
	$made[] = $path;
	return $path;
};

$manifest = json_encode(array('name' => 'stagetest', 'version' => '1.0.0'));
$rmtree = function ($p) use (&$rmtree) {
	foreach (glob(rtrim($p, '/') . '/*') ?: array() as $f) {
		is_dir($f) ? $rmtree($f) : @unlink($f);
	}
	@rmdir($p);
};

$manager = new PluginManager();

section('What is staged is named after the extension');

// Both archive shapes have to land at <id>/<name>/. Staging straight into <id>/
// meant an archive with its manifest at the top level installed as
// `plugin_3f9a1c…` — which validateName accepts, and which is not what the page
// told the operator it was installing.
foreach (array(
	'flat'   => array('plugin.json' => $manifest, 'index.php' => "<?php\n"),
	'nested' => array('inner/plugin.json' => $manifest, 'inner/index.php' => "<?php\n"),
) as $shape => $entries) {
	$staged = $manager->stage($zip_of($shape . '.zip', $entries));
	check(basename($staged['dir']) === $staged['name'],
		"a $shape archive stages under its own name",
		'dir ' . basename($staged['dir']) . ', name ' . $staged['name']);
	check(strpos($staged['dir'], PathHelper::getSiteRoot() . '/uploads/staging/') === 0,
		"and under uploads/staging, outside the tree", $staged['dir']);
	check(strpos($staged['dir'], PathHelper::getRootDir()) !== 0,
		'never inside public_html',
		'an archive opened inside the tree is an archive that has already arrived');
	$rmtree(dirname($staged['dir']));
}

section('Everything wrong with an archive fails here, as the web user');

// Each of these would be a file in the tree if it got past staging.
$hostile = array(
	'a path that escapes'      => array('../../evil.php' => "<?php\n", 'plugin.json' => $manifest),
	'an absolute path'         => array('/etc/evil.php' => "<?php\n", 'plugin.json' => $manifest),
	'no manifest at all'       => array('index.php' => "<?php\n"),
);
foreach ($hostile as $label => $entries) {
	$threw = false;
	try {
		$staged = $manager->stage($zip_of('hostile.zip', $entries));
		$rmtree(dirname($staged['dir']));
	} catch (Exception $e) {
		$threw = true;
	}
	check($threw, "$label is refused");
}

// A staging failure must not leave the unpacked bytes lying around.
// Other suites stage packages in the same folder while this one runs, so what
// is looked for is this archive's own file, by the mark inside it.
$mark = 'refused-' . bin2hex(random_bytes(8));
$refused = false;
try { $manager->stage($zip_of('hostile.zip', array('index.php' => "<?php // $mark\n"))); } catch (Exception $e) { $refused = true; }
$left = array_filter(array_merge(glob(PathHelper::getSiteRoot() . '/uploads/staging/*/index.php') ?: array(),
	glob(PathHelper::getSiteRoot() . '/uploads/staging/*/*/index.php') ?: array()), function (string $file) use ($mark): bool {
	return strpos((string)@file_get_contents($file), $mark) !== false;
});
check($refused && $left === array(),
	'a refused archive leaves nothing in staging');

section('Installing a staged package is root\'s to do, from its own copy');

$installer = (string)file_get_contents(PathHelper::getIncludePath('utils/install_extension.php'));

// rename() across a mount point is EXDEV, and uploads/ and the code tree are
// separate volumes on every containerised site — so this is every container,
// not an edge case.
check(strpos($installer, 'install_extension_copy_tree') !== false,
	'the staged directory is copied into the tree, not renamed',
	'uploads/ and the code are separate volumes in a container; rename() is EXDEV there');
check(preg_match('/if \(!rename\(\$dir, \$target\)\)/', $installer) !== 1,
	'and the rename that could not work is gone');

// Replacing an installed extension is a different act from installing one.
check(strpos($installer, '--replace') !== false,
	'replacing an installed extension takes --replace');
check(strpos($installer, 'DeploymentHelper::pruneReplacedCopies($dest_parent, $staged_name)') !== false,
	'and the copies it sets aside do not accumulate forever');

// refreshFromUpstream() does not skip an existing directory, so running it after
// a staged install downloaded upstream over the operator's own upload — and the
// by-name form has already fetched and verified by the time install() runs, so
// a second fetch there was a second download whose files nobody re-owned.
check(strpos($installer, '$manager->install($name, false)') !== false,
	'the database half never re-fetches the plugin from upstream',
	'that clobbered a local fork of a marketplace plugin seconds after installing it');
$pm = (string)file_get_contents(PathHelper::getIncludePath('includes/PluginManager.php'));
check(preg_match('/function install\(\$name, \$refresh_files = true\)/', $pm) === 1,
	'install() takes the refresh as a parameter rather than always doing it');
// The fetch is the base class's, so a theme is fetched and verified exactly
// as a plugin is (WP4).
$pm = (string)file_get_contents(PathHelper::getIncludePath('includes/AbstractExtensionManager.php'));

section('Root verifies the package before it moves it (specs/package_signing.md WP2)');

// The copy into root's working directory is the last thing that happens before
// the question "who built this?" is asked, and the answer decides whether the
// bytes go anywhere at all.
$copy_at   = strpos($installer, 'install_extension_copy_out($staging_dir, $dir)');
$verify_at = strpos($installer, 'install_extension_verify($dir, $tree_rel . $staged_name, true)');
$move_at   = strpos($installer, 'install_extension_copy_tree($dir, $target)');
check($verify_at !== false && $copy_at !== false && $copy_at < $verify_at,
	'the staged copy is verified after it is copied out of staging');
check($move_at !== false && $verify_at < $move_at,
	'and before it is copied into the tree');
check(strpos($installer, 'exit(EXIT_UNVERIFIED)') !== false && strpos($installer, 'const EXIT_UNVERIFIED = 3') !== false,
	'anything but `signed` exits 3, the code the page reads as "not ours"');
check(strpos($installer, "echo 'verdict: ' . \$verdict->line()") !== false,
	'and the verdict is one line in the transcript');
// An uploaded package is a local fork the upgrade must not replace; one
// fetched by name from the marketplace is ours and keeps receiving upgrades.
// The mark is the live manifest's receives_upgrades: false, written by the
// staged form only, after the copy and before the database half
// (specs/package_replace_on_upload.md; package_replace_test pins the order).
$staged_branch = substr($installer, strpos($installer, "if (\$staged !== '') {"));
$staged_branch = substr($staged_branch, 0, strpos($staged_branch, "// ---- by name, from the upgrade source"));
check(strpos($staged_branch, 'install_extension_mark_fork($type, $name, $manager, $target, $old_fork_record);') !== false,
	'the staged form marks what it installs a local fork');
$byname_branch = substr($installer, strpos($installer, "// ---- by name, from the upgrade source"));
$byname_branch = substr($byname_branch, 0, strpos($byname_branch, '// ---- the database half'));
check(strpos($byname_branch, 'install_extension_mark_fork(') === false,
	'and the by-name form never does: the catalog copy is ours');
// On a host that refuses unsigned packages there is no way past the refusal
// (specs/host_restrictions.md D3): asked before the acknowledgement in the
// staged form, and before a row's 'unsigned' in the from-disk form.
$restricted = "HostRestrictions::has('unsigned_packages')";
$staged_restr = strpos($staged_branch, $restricted);
check($staged_restr !== false && $staged_restr < strpos($staged_branch, '} elseif (!$acknowledged) {')
	&& $staged_restr > strpos($staged_branch, "if (\$kind === 'style') {"),
	'staged: a style theme still installs; then the host\'s restriction is asked, ahead of the acknowledgement');
// The publishing box runs host installers out of its tree unverified, so the
// staged form refuses there too, ahead of the acknowledgement
// (specs/shell_command_audit_wp2_results.md D6).
$staged_pub = strpos($staged_branch, '} elseif (PackageSignature::publisherBox()) {');
check($staged_pub !== false && $staged_pub > $staged_restr && $staged_pub < strpos($staged_branch, '} elseif (!$acknowledged) {')
	&& strpos(substr($staged_branch, $staged_pub, 500), 'exit(EXIT_UNVERIFIED);') !== false,
	'staged: on the publishing box an unverified package is refused, acknowledged or not');
$disk_restr = strpos($byname_branch, $restricted);
check($disk_restr !== false && $disk_restr < strpos($byname_branch, "in_array((string)\$existing->get(\$trust_column), array('unsigned', 'unlogged'), true)"),
	'from disk: the restriction is asked before a row saying unsigned is taken as an acknowledgement');
// The publishing box trusts its own tree for who wrote it, not for what it is:
// a sandboxed plugin from disk there is still refused while they are off
// (install_extension_kind() exits) and recorded 'sandboxed', without the email.
$disk_pub = strpos($byname_branch, "this is the publishing box, which trusts its own tree';");
$disk_pub_tail = $disk_pub !== false ? substr($byname_branch, $disk_pub, 900) : '';
check(strpos($disk_pub_tail, '$kind = install_extension_kind($type, $dest_parent') !== false
	&& strpos($disk_pub_tail, "\$trust = 'sandboxed';") !== false
	&& strpos($disk_pub_tail, '$tell_admins = false;') !== false
	&& strpos($installer, 'if ($quiet || !$tell_admins) {') !== false,
	'from disk on the publishing box: a sandboxed plugin is checked against the switch and recorded sandboxed, with no email');
// A row saying 'sandboxed' may be one written with no warning answered, so it is no acknowledgement.
check(strpos($byname_branch, "array('unsigned', 'unlogged', 'sandboxed')") === false,
	'from disk: a row saying sandboxed is not taken as an acknowledgement');
// A sandboxed plugin (manifest.json and src/) is code: the kind decides how it
// is recorded, never whether the warning or the host's restriction applies.
// The only kind that goes ahead of the restriction is a style theme.
foreach (array('staged' => array($staged_branch, $staged_restr), 'from disk' => array($byname_branch, $disk_restr)) as $form => $pair) {
	$ahead = substr($pair[0], 0, (int)$pair[1]);
	$ahead = substr($ahead, (int)strrpos($ahead, 'if (!$verdict->signed()) {'));
	check($pair[1] !== false && strpos($ahead, "'sandboxed'") === false && substr_count($ahead, '$kind ===') === 1,
		"$form: an unsigned sandboxed plugin has no way ahead of the host's restriction or the warning");
}
check(strpos($staged_branch, "\$trust = \$kind === 'sandboxed' ? 'sandboxed' : \$restricted;") > strpos($staged_branch, '} elseif (!$acknowledged) {'),
	'staged: it is recorded sandboxed only on the branch the owner\'s acknowledgement reaches');
check(strpos($installer, "\$quiet = \$kind === 'style';") !== false,
	'and its install is told to every superadmin: only a style theme installs quietly');
$refusal_exits = 0;
foreach (explode('HostRestrictions::unsignedRefusal()', $installer) as $n => $after) {
	if ($n > 0 && strpos(substr($after, 0, 120), 'exit(EXIT_UNVERIFIED);') !== false) { $refusal_exits++; }
}
check($refusal_exits === 2, 'both refusals say why and exit 3, so the page shows them in place of the warning', (string)$refusal_exits);
$register_fn = substr($installer, strpos($installer, 'function install_extension_register('));
$register_fn = substr($register_fn, 0, strpos($register_fn, "\n}\n"));
check(strpos($register_fn, 'receives_upgrades') === false || strpos($register_fn, "->set(") === false,
	'the register step writes no fork flag onto the row itself: the sync carries the manifest\'s value');
// The by-name form fetches into a working directory and verifies THERE; the
// live plugins/<name> is replaced only by a package that said `signed`.
check(strpos($pm, "PackageSignature::verify(\$fetched, null, array('fresh' => true))") !== false
	&& strpos($pm, 'throw new PackageUnverifiedException($verdict)') !== false,
	'a marketplace download is verified in a working directory and refused outright when it is not ours');
check(strpos($pm, '$phar->extractTo($plugins_root') === false,
	'nothing is ever extracted straight over the live plugin directory');
// A run killed between setting the old copy aside and removing it must not
// leave a plugin-shaped directory a filesystem sync would register.
check(strpos($pm, "\$plugins_root . '/.refresh-' . \$name . '-' . getmypid()") !== false,
	'the old copy is set aside under a dot-prefixed name');
check(strpos($pm, "glob(\$plugins_root . '/.refresh-*')") !== false,
	'and stale set-aside copies are swept at the start of the next refresh');
check(strpos($pm, "'.refresh.'") === false, 'no plugin-shaped set-aside name remains');

section('A zip bomb is refused on the archive\'s own numbers');

// A few hundred kilobytes of zeros unpacks to gigabytes and fills the volume
// the site's uploads, database WAL and logs all share. The entry sizes come out
// of the archive directory, so the refusal costs nothing and happens before a
// byte is written.
check(is_int(AbstractExtensionManager::MAX_UNPACKED_BYTES)
	&& AbstractExtensionManager::MAX_UNPACKED_BYTES > 0,
	'the cap is a named constant, not a number in the middle of a method',
	'MAX_UNPACKED_BYTES = ' . AbstractExtensionManager::MAX_UNPACKED_BYTES);

$bomb = $work . '/bomb.zip';
@unlink($bomb);
$z = new ZipArchive();
$z->open($bomb, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('bomb/plugin.json', $manifest);
// Zeros compress to almost nothing, which is the whole trick: this file is a
// few kilobytes on disk and over the cap when unpacked.
$z->addFromString('bomb/payload.bin',
	str_repeat("\0", AbstractExtensionManager::MAX_UNPACKED_BYTES + 1024));
$z->close();
$made[] = $bomb;

check(filesize($bomb) < 2 * 1024 * 1024,
	'the archive itself is small', filesize($bomb) . ' bytes on disk');

$refused = '';
$staged_dir = '';
try {
	$r = $manager->stage($bomb);
	$staged_dir = (string)($r['dir'] ?? '');
} catch (Exception $e) {
	$refused = $e->getMessage();
}
check(stripos($refused, 'over the') !== false && stripos($refused, 'limit') !== false,
	'and it is refused for what it unpacks to', $refused);
check($staged_dir === '' || !is_dir($staged_dir),
	'nothing is left staged');
// Not merely refused — never written. Anything under uploads/staging carrying
// the payload would mean the disk filled before the check ran.
$leftover = glob(PathHelper::getSiteRoot() . '/uploads/staging/plugin_*/_unpacked/bomb/payload.bin') ?: array();
check($leftover === array(), 'and the payload never reached the disk');

section('Root reads its own copy, never the web user\'s');

// uploads/staging belongs to www-data, which is the account this whole spec
// assumes can be made to write a file. Checking the staged directory and then
// installing from it leaves a window in between: the check passes, a symlink
// appears, and the install follows it.
check(strpos($installer, 'cp -a --no-dereference') !== false,
	'the staged tree is copied out of staging before anything in it is read',
	'and as symlinks, not through them, so the check below sees what the archive carried');
check(strpos($installer, "DeploymentHelper::asWebUser('/usr/bin/tar -C ' . escapeshellarg(\$staging_dir) . ' -cf - .', '/')") !== false,
	'a root run opens nothing there: the web user packs the staged tree into a stream');
check(strpos($installer, "-xf - --no-same-owner --no-same-permissions") !== false && strpos($installer, 'set -o pipefail; ') !== false,
	'which root unpacks keeping nobody\'s ownership or mode bits, and a failed pack fails the copy');
check(strpos($installer, "'/usr/bin/head -c ' . (AbstractExtensionManager::MAX_UNPACKED_BYTES + 16777216)") !== false
	&& strpos($installer, "'umask 077; set -o pipefail; ' . \$pack['command'] . ' | ' . \$cap . ' | ' . \$unpack") !== false,
	'the stream is capped at what a package may hold, and unpacked under a private umask');
$manifest_at = strpos($installer, 'SandboxManifest::fromFile($manifest_file, $staged_name)');
$walk_at     = strpos($installer, 'staged tree contains something that is not a file or a directory');
check($manifest_at !== false && $walk_at !== false && $walk_at < $manifest_at,
	'every member is checked before a manifest is opened: a manifest that is a link or a pipe is never read');
check(strpos($installer, "shell_exec('mktemp -d") !== false,
	'into a directory created 0700 in one step');
$copy_at  = strpos($installer, 'install_extension_copy_out($staging_dir, $dir)');
$link_at  = strpos($installer, "staged tree contains a symlink");
$kind_at  = strpos($installer, 'staged tree contains something that is not a file or a directory');
check($kind_at !== false && $link_at !== false && $link_at < $kind_at,
	'a device, pipe or socket in the copy is refused beside a symlink');
check($copy_at !== false && $link_at !== false && $copy_at < $link_at,
	'and the symlink check runs on the copy, not on staging');
check(strpos($installer, 'install_extension_clear_staging($staging_dir)') !== false,
	'staging is cleared once the install is done');
check(strpos($installer, "DeploymentHelper::asWebUser('/bin/rm -rf -- ' . escapeshellarg(\$staging_dir)") !== false,
	'and a root run hands that delete to the web user, whose directory it is');

foreach ($made as $f) { @unlink($f); }
@rmdir($work);

harness_finish();
