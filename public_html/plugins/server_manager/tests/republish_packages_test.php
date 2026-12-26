<?php
/** @joinery-test
 * name: republish_packages
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [plugins/server_manager/includes/TreeManifestPublisher.php, plugins/server_manager/includes/publish_upgrade.php, includes/ReleaseProvenance.php]
 */
/**
 * A site that passes releases on stages every plugin and theme in one pass,
 * before its publish deletes or records anything
 * (specs/republish_checks_packages_first.md).
 *
 * The publish used to stage each package inside the loop that archives it,
 * after it had saved the release row and deleted the archives of the release
 * before. A local fork, or a package uploaded on that site, then stopped the
 * publish with the site serving no package at all.
 * TreeManifestPublisher::republish_packages() stages them all first.
 *
 * Pinned here, on throwaway trees signed with a throwaway key:
 *   - with the release's statement, every named package is staged byte for
 *     byte in a directory of its own, and its manifest must be the one the
 *     statement records;
 *   - a fork, an edited package, an older release's copy, a missing package
 *     and a name that is no package name are each refused, all of them named;
 *   - a package the statement does not name is left out; a named one missing
 *     from a site that has not published yet is listed, not refused;
 *   - with no statement nothing is left out;
 *   - the site's own tree is never written;
 *   - the publish script calls the pass before it saves the release row or
 *     deletes an archive, and its loops stage nothing themselves.
 *
 * Run: php plugins/server_manager/tests/republish_packages_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('tests/lib/harness.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/TreeManifestPublisher.php'));

harness_boot();

$rp_dirs = array();
function rp_dir($prefix) {
	global $rp_dirs;
	$dir = sys_get_temp_dir() . '/' . $prefix . '_' . bin2hex(random_bytes(6));
	$rp_dirs[] = $dir;
	return $dir;
}
/** A stage folder as the publish makes one: there, empty, this run's own. */
function rp_stage() {
	$dir = rp_dir('rp_stage');
	mkdir($dir, 0700);
	return $dir;
}
function rp_write($root, array $files) {
	foreach ($files as $rel => $contents) {
		$abs = $root . '/' . $rel;
		@mkdir(dirname($abs), 0755, true);
		file_put_contents($abs, $contents);
	}
}
/** Every regular file under $dir, as [relative path => sha256]. */
function rp_files($dir) {
	$out = array();
	if (!is_dir($dir)) {
		return $out;
	}
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $f) {
		if ($f->isFile()) {
			$out[substr($f->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $f->getPathname());
		}
	}
	ksort($out);
	return $out;
}
/** What a statement records for a signed package: the subject of its manifest. */
function rp_subject($package_dir) {
	return PackageSignature::statementSubject((string)file_get_contents($package_dir . '/RELEASE_MANIFEST'));
}

// The upstream release key signs; this site holds a key of its own that it may
// not sign with (the republishing posture).
$pair = sodium_crypto_sign_keypair();
$upstream = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$authority = array(
	'may_sign' => false, 'keys' => null,
	'own_public_b64' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
	'bundle_key_b64' => base64_encode($upstream['public']),
	'reason' => 'test: this site carries what it received',
);

// The release as this site received it: one theme and two plugins, each signed.
$site = rp_dir('rp_site');
rp_write($site, array(
	'public_html/theme/alpha/theme.json' => "{\n    \"name\": \"alpha\",\n    \"version\": \"1.0.4\",\n    \"receives_upgrades\": true\n}\n",
	'public_html/theme/alpha/assets/style.css' => "body { margin: 0 }\n",
	'public_html/plugins/demo/plugin.json' => "{\n    \"name\": \"demo\",\n    \"version\": \"0.8.3\",\n    \"receives_upgrades\": true\n}\n",
	'public_html/plugins/demo/includes/Demo.php' => "<?php class Demo {}\n",
	'public_html/plugins/shop/plugin.json' => "{\n    \"name\": \"shop\",\n    \"version\": \"1.0.9\"\n}\n",
	'public_html/plugins/shop/includes/Shop.php' => "<?php class Shop {}\n",
));
$dirs = array(
	'theme'  => array('alpha' => $site . '/public_html/theme/alpha'),
	'plugin' => array('demo' => $site . '/public_html/plugins/demo', 'shop' => $site . '/public_html/plugins/shop'),
);
$named = array('plugin' => array(), 'theme' => array());
foreach ($dirs as $kind => $by_name) {
	foreach ($by_name as $name => $dir) {
		TreeManifestPublisher::write($dir, $site, $upstream);
		$named[$kind][$name] = rp_subject($dir);
	}
}
$site_as_received = rp_files($site);
$pass = function (?array $named, $holds_every_package = true, $release = '0.8.900') use ($site, $authority) {
	$stage_root = rp_stage();
	$r = TreeManifestPublisher::republish_packages($site, $named, $stage_root, $authority, $holds_every_package, $release);
	$r['stage_root'] = $stage_root;
	return $r;
};
$none = array('theme' => array(), 'plugin' => array());

section('With the statement, every named package is staged as received');

$r = $pass($named);
check($r['refusals'] === array() && $r['left_out'] === $none && $r['missing'] === $none,
	'nothing is refused, left out or missing', json_encode($r['refusals']));
check(array_keys($r['staged']['theme']) === array('alpha') && array_keys($r['staged']['plugin']) === array('demo', 'shop'),
	'the theme and both plugins are staged', json_encode($r['staged']));
check($r['staged']['plugin']['demo'] === $r['stage_root'] . '/plugin/demo' && $r['staged']['theme']['alpha'] === $r['stage_root'] . '/theme/alpha',
	'each package has a stage directory of its own, kind first', json_encode($r['staged']));
$staged_demo = rp_files($r['staged']['plugin']['demo']);
$live_demo = rp_files($site . '/public_html/plugins/demo');
$want = array();
foreach ($live_demo as $rel => $sha) {
	$want['demo/' . $rel] = $sha;
}
check($staged_demo === $want, 'a stage holds the package under its name, every listed file and the manifest pair, byte for byte',
	json_encode(array_keys($staged_demo)));
check(rp_files($site) === $site_as_received, 'the site is not written');

section('A local fork is refused, by name, with the way out');

$demo_json = $site . '/public_html/plugins/demo/plugin.json';
$demo_received = file_get_contents($demo_json);
file_put_contents($demo_json, AbstractExtensionManager::manifestWithMark($demo_received, false));
$r = $pass($named);
check(count($r['refusals']) === 1, 'one refusal', json_encode($r['refusals']));
$line = $r['refusals'][0] ?? '';
check(strpos($line, 'plugin demo: ') === 0 && strpos($line, 'public_html/plugins/demo/plugin.json') !== false
	&& strpos($line, 'are not the bytes the received manifest lists') !== false,
	'it names the plugin and the file that differs', $line);
check(strpos($line, 'It is a local fork on this site: turn Updates from Joinery on for it on the Plugins page, then upgrade this site again.') !== false,
	'and says how to end the fork: the switch, then an upgrade', $line);
check(array_keys($r['staged']['plugin']) === array('shop') && array_keys($r['staged']['theme']) === array('alpha'),
	'the other packages are still checked and staged', json_encode($r['staged']));
check(!is_dir($r['stage_root'] . '/plugin/demo'), 'nothing of the refused package is left staged');
file_put_contents($demo_json, $demo_received);

section('Every package that cannot be passed on is named, not only the first');

file_put_contents($site . '/public_html/plugins/shop/includes/Shop.php', "<?php class Shop { /* edited here */ }\n");
file_put_contents($site . '/public_html/theme/alpha/assets/style.css', "body { margin: 1px }\n");
$r = $pass($named);
check(count($r['refusals']) === 2 && strpos($r['refusals'][0], 'theme alpha: ') === 0 && strpos($r['refusals'][1], 'plugin shop: ') === 0,
	'two edited packages give two lines', json_encode($r['refusals']));
check(strpos(implode(' ', $r['refusals']), 'local fork') === false, 'a package that is edited and not a fork is not called one');
file_put_contents($site . '/public_html/plugins/shop/includes/Shop.php', "<?php class Shop {}\n");
file_put_contents($site . '/public_html/theme/alpha/assets/style.css', "body { margin: 0 }\n");
check(rp_files($site) === $site_as_received, 'the fixture is as received again');

section('An older release\'s copy of a named package is refused');

// The release before held another demo, signed like this one. Left on a site
// that received the new release, it matches its own manifest and no other.
$older = rp_dir('rp_older');
rp_write($older, array(
	'public_html/plugins/demo/plugin.json' => "{\n    \"name\": \"demo\",\n    \"version\": \"0.8.2\",\n    \"receives_upgrades\": true\n}\n",
	'public_html/plugins/demo/includes/Demo.php' => "<?php class Demo { /* the release before */ }\n",
));
TreeManifestPublisher::write($older . '/public_html/plugins/demo', $older, $upstream);
$alone = rp_dir('rp_alone');
$carried = null;
try {
	$carried = TreeManifestPublisher::republish_artifact($older . '/public_html/plugins/demo', $older, $alone . '/demo', 'public_html/plugins/demo', $authority);
} catch (Exception $e) {
}
check(is_array($carried), 'checked against its own manifest alone, the older copy stages without a word');
$older_stage = rp_stage();
$r = TreeManifestPublisher::republish_packages($older, array('plugin' => array('demo' => $named['plugin']['demo']), 'theme' => array()),
	$older_stage, $authority, true, '0.8.900');
check($r['refusals'] === array('plugin demo: this is not the copy release 0.8.900 holds.'), 'against the statement it is refused, naming the release',
	json_encode($r['refusals']));
check($r['staged']['plugin'] === array() && !is_dir($older_stage . '/plugin/demo'), 'and is not staged');

section('A named package that is not on this site');

rename($site . '/public_html/theme/alpha', $site . '/alpha.aside');
$r = $pass($named, true);
check($r['refusals'] === array('theme alpha: the release holds it and it is not on this site.') && $r['missing'] === $none,
	'is refused on a site that has published before: its upgrade takes every package', json_encode($r['refusals']));
$r = $pass($named, false);
check($r['refusals'] === array() && $r['missing'] === array('theme' => array('alpha'), 'plugin' => array()),
	'is listed as missing, and not refused, on a site that has not published yet', json_encode($r));
check(array_keys($r['staged']['plugin']) === array('demo', 'shop'), 'and the packages it has are staged');
rename($site . '/alpha.aside', $site . '/public_html/theme/alpha');

section('A name that is no package name never becomes a path');

$outside = rp_dir('rp_outside');
rp_write($outside, array('plugin.json' => "{}\n"));
$odd = $named;
$odd['plugin']['../../../' . basename($outside)] = str_repeat('0', 64);
$odd['plugin']['.hidden'] = str_repeat('0', 64);
$r = $pass($odd);
check(count($r['refusals']) === 2 && strpos(implode("\n", $r['refusals']), 'that is not a package name') !== false,
	'each is refused', json_encode($r['refusals']));
check(array_keys(rp_files($r['stage_root'] . '/plugin')) === array_keys(array_merge(
		array_combine(array_map(function ($f) { return 'demo/demo/' . $f; }, array_keys($live_demo)), $live_demo),
		array_combine(array_map(function ($f) { return 'shop/shop/' . $f; }, array_keys(rp_files($site . '/public_html/plugins/shop'))),
			rp_files($site . '/public_html/plugins/shop')))),
	'and nothing is staged but the two real plugins', json_encode(array_keys(rp_files($r['stage_root'] . '/plugin'))));

section('A folder that is a link is refused');

rename($site . '/public_html/plugins/shop', $site . '/shop.real');
symlink($site . '/shop.real', $site . '/public_html/plugins/shop');
$r = $pass($named);
check($r['refusals'] === array('plugin shop: its folder on this site is a link, not a folder.'), 'a named package behind a link is not followed',
	json_encode($r['refusals']));
unlink($site . '/public_html/plugins/shop');
rename($site . '/shop.real', $site . '/public_html/plugins/shop');

section('The stage is a folder made for the pass, and nothing else');

// The pass writes as root. A folder or a link already under a name it is about
// to write would take the release's files somewhere else.
$elsewhere = rp_dir('rp_elsewhere');
mkdir($elsewhere, 0755);
$planted = rp_stage();
symlink($elsewhere, $planted . '/plugin');
$threw = '';
try {
	TreeManifestPublisher::republish_packages($site, $named, $planted, $authority, true, '0.8.900');
} catch (Exception $e) {
	$threw = $e->getMessage();
}
check(strpos($threw, 'already holds "plugin"') !== false, 'a stage in which "plugin" is already a link is refused', $threw);
check(count(scandir($elsewhere)) === 2, 'and nothing was written through the link', implode(' ', scandir($elsewhere)));
$used = rp_stage();
mkdir($used . '/theme', 0700);
$threw = '';
try {
	TreeManifestPublisher::republish_packages($site, $named, $used, $authority, true, '0.8.900');
} catch (Exception $e) {
	$threw = $e->getMessage();
}
check(strpos($threw, 'already holds "theme"') !== false, 'so is one that already holds a kind folder', $threw);
$threw = '';
try {
	TreeManifestPublisher::republish_packages($site, $named, rp_dir('rp_not_made'), $authority, true, '0.8.900');
} catch (Exception $e) {
	$threw = $e->getMessage();
}
check(strpos($threw, 'is not a folder made for this pass') !== false, 'a stage that was never made is refused: the pass does not make it', $threw);
$linked_stage = rp_dir('rp_stage_link');
symlink($elsewhere, $linked_stage);
$threw = '';
try {
	TreeManifestPublisher::republish_packages($site, $named, $linked_stage, $authority, true, '0.8.900');
} catch (Exception $e) {
	$threw = $e->getMessage();
}
check(strpos($threw, 'is not a folder made for this pass') !== false && count(scandir($elsewhere)) === 2,
	'and so is one that is itself a link', $threw);
unlink($linked_stage);
check(rp_files($site) === $site_as_received, 'the site is as it was received after each');

section('A package whose signed list does not hold its own manifest file');

$bare = rp_dir('rp_bare');
rp_write($bare, array('public_html/plugins/bare/includes/Bare.php' => "<?php class Bare {}\n"));
TreeManifestPublisher::write($bare . '/public_html/plugins/bare', $bare, $upstream);
$r = TreeManifestPublisher::republish_packages($bare, array('plugin' => array('bare' => rp_subject($bare . '/public_html/plugins/bare')), 'theme' => array()),
	rp_stage(), $authority, true, '0.8.900');
check($r['refusals'] === array('plugin bare: its received manifest does not list its plugin.json.'), 'is refused: the publish reads its version from it',
	json_encode($r['refusals']));

section('The site\'s own package, which the statement does not name, is left out');

rp_write($site, array(
	'public_html/plugins/acme_crm/plugin.json' => "{\n    \"name\": \"acme_crm\",\n    \"version\": \"1.0.0\"\n}\n",
	'public_html/plugins/acme_crm/includes/Acme.php' => "<?php class Acme {}\n",
));
$r = $pass($named);
check($r['refusals'] === array() && $r['left_out'] === array('theme' => array(), 'plugin' => array('acme_crm')),
	'it is left out, and is no refusal', json_encode($r));
check(array_keys($r['staged']['plugin']) === array('demo', 'shop') && !is_dir($r['stage_root'] . '/plugin/acme_crm'), 'and it is not staged');

section('With no statement nothing is left out');

$r = $pass(null);
check(count($r['refusals']) === 1 && strpos($r['refusals'][0], 'plugin acme_crm: ') === 0
	&& strpos($r['refusals'][0], 'holds no received manifest to carry forward') !== false,
	'the same folder is refused: with no list it may be a damaged package of the release', json_encode($r['refusals']));
check(strpos($r['refusals'][0], '"included_in_publish": false in its plugin.json') !== false, 'and the line says how the site\'s own package is left out',
	$r['refusals'][0]);
check($r['left_out'] === $none && array_keys($r['staged']['plugin']) === array('demo', 'shop') && array_keys($r['staged']['theme']) === array('alpha'),
	'the signed packages are staged without a hash to hold them to', json_encode($r['staged']));
file_put_contents($site . '/public_html/plugins/acme_crm/plugin.json', "{\n    \"name\": \"acme_crm\",\n    \"included_in_publish\": false\n}\n");
$r = $pass(null);
check($r['refusals'] === array() && array_keys($r['staged']['plugin']) === array('demo', 'shop'),
	'a package that says included_in_publish false is neither staged nor refused', json_encode($r['refusals']));
file_put_contents($site . '/public_html/plugins/acme_crm/plugin.json', "{\n    \"name\": \"acme_crm\",\n    \"deprecated\": true\n}\n");
$r = $pass(null);
check($r['refusals'] === array() && array_keys($r['staged']['plugin']) === array('demo', 'shop'), 'nor is one that says deprecated');
exec('rm -rf ' . escapeshellarg($site . '/public_html/plugins/acme_crm'));
check(rp_files($site) === $site_as_received, 'after every pass the site is as it was received');

section('The statement\'s packages, as ReleaseProvenance reads them');

$statement = function (array $artifacts) {
	return json_encode(array(
		'envelope' => array('payload' => base64_encode(json_encode(array('version' => '0.8.900', 'artifacts' => $artifacts)))),
		'entry' => array('log_origin' => 'log.example', 'log_index' => 7),
	));
};
$read = ReleaseProvenance::read($statement(array('core' => 'c0', 'agent/linux-amd64' => 'a0', 'plugin/demo' => 'd0', 'plugin/shop' => 's0',
	'theme/alpha' => 't0', 'plugin/../x' => 'x0', 'support_bundle' => 'b0')));
check(($read['packages'] ?? null) === array('plugin' => array('demo' => 'd0', 'shop' => 's0', '../x' => 'x0'), 'theme' => array('alpha' => 't0')),
	'plugins and themes with the hash recorded for each, names as written, nothing else', json_encode($read['packages'] ?? null));
check(ReleaseProvenance::read($statement(array('plugin/demo' => 'd0')))['packages'] === null,
	'a list with no core entry is not a list: null, not "no packages"');
check(ReleaseProvenance::read($statement(array('core' => 'c0')))['packages'] === array('plugin' => array(), 'theme' => array()),
	'a release of the core alone holds no packages');
$no_list = json_encode(array('envelope' => array('payload' => base64_encode(json_encode(array('version' => '0.8.900'))))));
check(ReleaseProvenance::read($no_list)['packages'] === null, 'a statement with no artifact list answers null');
check(ReleaseProvenance::read($statement(array('core' => 'c0', 'plugin/demo' => array('not', 'a hash'))))['packages']['plugin'] === array('demo' => ''),
	'an entry that is not a hash is kept as an empty one, which no manifest matches');

section('The publish script stages before it writes');

$source = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/publish_upgrade.php'));
// The code alone: a comment may name anything.
$code = '';
foreach (token_get_all($source) as $token) {
	if (is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
		continue;
	}
	$code .= is_array($token) ? $token[1] : $token;
}
$at = function ($needle) use ($code) {
	$pos = strpos($code, $needle);
	return $pos === false ? -1 : $pos;
};
$pass_at   = $at('TreeManifestPublisher::republish_packages($full_site_dir, $received_named, $packages_stage,');
$refuse_at = $at('this site cannot pass on every package of the release it received.');
$vendor_at = $at('publish_plugin_vendor_refusals($core_temp_dir, null, $staged_plugin_dirs)');
$row_at    = $at('$upgrade = new Upgrade(NULL);');
$themes_at = $at('foreach (glob($themes_dir . \'/*.tar.gz\')');
$plugins_at = $at('foreach (glob($plugins_dir . \'/*.tar.gz\')');
// The stage's name is not one another account can guess, and the script makes it itself.
$stage_made_at = $at('if (!mkdir($packages_stage, 0700)) {');
check(strpos($code, "\$packages_stage = sys_get_temp_dir() . '/joinery_packages_' . bin2hex(random_bytes(8));") !== false
	&& $stage_made_at > 0 && $stage_made_at < $pass_at
	&& strpos($code, 'exit(1);', $stage_made_at) < $pass_at,
	'the stage has a random name, is made 0700 before the pass, and the publish stops where it cannot be made');
// A refusal ends the publish there: the sentence alone would pass a script that printed it and went on.
$stop_at = $at("if (!empty(\$received_packages['refusals'])) {");
$exit_at = $stop_at < 0 ? -1 : (int)strpos($code, 'exit(1);', $stop_at);
$left_at = $at("foreach (array('left_out' => 'Not in the release this site received, so not passed on',");
check($stop_at > $pass_at && $refuse_at > $stop_at && $exit_at > $refuse_at && $left_at > $exit_at && $row_at > $left_at,
	'a refusal stops the publish: exit(1) under the refusals, before the left-out packages are printed and long before the row',
	"condition {$stop_at}, sentence {$refuse_at}, exit {$exit_at}, left out {$left_at}, row {$row_at}");
check($pass_at > 0 && $refuse_at > $pass_at && $row_at > $refuse_at,
	'the pass and its refusal come before the release row is saved', "pass {$pass_at}, refusal {$refuse_at}, row {$row_at}");
check($themes_at > $row_at && $plugins_at > $themes_at, 'and so before a theme or plugin archive of the release before is deleted');
check($vendor_at > $pass_at && $vendor_at < $row_at, 'a republishing site\'s plugin libraries are checked on what the pass staged, before the row');
check(strpos($code, "if (!\$republish) {\n\t\t\t\$vendor_refusals = publish_plugin_vendor_refusals(\$build_root, \$full_site_dir);") !== false,
	'and the walk of every plugin on disk is not run on a republishing site');
check(substr_count($code, 'republish_artifact(') === 1 && strpos($code, 'republish_artifact(' . "\n\t\t\t\t\t" . '$full_site_dir, $full_site_dir, $core_temp_dir') !== false,
	'the only package the script stages itself is the core: the loops stage nothing', (string)substr_count($code, 'republish_artifact('));
check(strpos($code, "\$received_packages['staged']['theme'] as \$staged_name => \$staged_dir") !== false
	&& strpos($code, "\$received_packages['staged']['plugin'] as \$staged_name => \$staged_dir") !== false
	&& strpos($code, "\$theme_stage = \$received_packages['staged']['theme'][\$theme_name];") !== false
	&& strpos($code, "\$plugin_stage = \$received_packages['staged']['plugin'][\$plugin_name];") !== false,
	'in republish mode both loops go over the stages and tar them');
check(strpos($code, "\$republish ? (string)(\$theme_data['version'] ?? '1.0.0')") !== false
	&& strpos($code, "\$republish ? (string)(\$plugin_data['version'] ?? '1.0.0')") !== false,
	'and name each archive by the version in the staged manifest');
check(strpos($code, "(\$received_statement['version'] ?? '') === \$version") !== false,
	'the statement is used only when it is the statement of the release being passed on');
$vendor_fn = substr($code, (int)strpos($code, 'function publish_plugin_vendor_refusals('));
$vendor_fn = substr($vendor_fn, 0, (int)strpos($vendor_fn, 'function publish_unlisted_members('));
check(strpos($vendor_fn, 'if ($plugin_dirs === null) {') !== false && strpos($vendor_fn, 'foreach ($plugin_dirs as $name => $dir) {') !== false
	&& substr_count($vendor_fn, 'glob(') === 1,
	'the vendor check lists the plugins on disk only when it is given no list');

foreach ($rp_dirs as $d) {
	exec('rm -rf ' . escapeshellarg($d));
}

harness_finish();
