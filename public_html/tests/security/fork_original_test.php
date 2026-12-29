<?php
/** @joinery-test
 * name: fork_original
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The original a local fork started from, kept on the site
 * (fork_combine_on_deploy.md WP2: D2 and D10).
 *
 * Combining Joinery's changes into a fork needs a file as it was when the
 * fork started, and once the site has changed that file those bytes are
 * nowhere else. ForkOriginal keeps them beside the packages, in
 * .original/<name>.start, and Joinery's copy the fork has not taken in
 * .original/<name>.next. These checks hold it to D10's table and its five
 * upload rules: a kept file is used only when its sha256 is the one the fork's
 * own list names, and nothing is read or written through a link.
 *
 * A throwaway keypair is minted here and never printed. The fixtures are
 * signed by the real writer, the same shape a release ships. Every folder is
 * this test's own scratch tree.
 *
 * Run: php tests/run.php --only=tests/security/fork_original_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (!class_exists('TreeManifestPublisher')) {
	harness_skip('TreeManifestPublisher is not available here (server_manager inactive)');
	harness_finish();
}

$work = harness_scratch_dir('fork_original');

$pair = sodium_crypto_sign_keypair();
$keys = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$keys_file = $work . '/release_verify_keys';
file_put_contents($keys_file, base64_encode($keys['public']) . "\n");

$statement = function (string $release): string {
	return json_encode(array(
		'envelope' => array('payload' => base64_encode(json_encode(array(
			'version' => $release, 'core_commit' => str_repeat('ab', 20), 'published_at' => '2026-10-25T23:46:32Z')))),
		'entry' => array(),
	));
};
// Release A, and release B after it: one file changed, one file new.
$files_a = array(
	'plugin.json'             => "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\",\n  \"receives_upgrades\": true\n}\n",
	'includes/Fixture.php'    => "<?php class Fixture {}\n",
	'logic/fixture_logic.php' => "<?php // logic\n",
	'views/fixture.php'       => "<?php // view\n",
	'RELEASE_STATEMENT'       => $statement('0.8.537'),
);
$files_b = array(
	'plugin.json'             => "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.6\",\n  \"receives_upgrades\": true\n}\n",
	'includes/Fixture.php'    => "<?php class Fixture { /* fixed */ }\n",
	'logic/fixture_logic.php' => "<?php // logic\n",
	'views/fixture.php'       => "<?php // view\n",
	'views/extra.php'         => "<?php // new in b\n",
	'RELEASE_STATEMENT'       => $statement('0.8.540'),
);

/** A signed package under a throwaway site root; returns the package folder. */
$make = function (string $label, array $files, string $kind = 'plugins') use ($work, $keys): string {
	$site = $work . '/' . $label;
	$dir = $site . '/public_html/' . $kind . '/fixture';
	foreach ($files as $rel => $bytes) {
		@mkdir(dirname($dir . '/' . $rel), 0770, true);
		file_put_contents($dir . '/' . $rel, $bytes);
	}
	TreeManifestPublisher::write($dir, $site, $keys);
	return $dir;
};
/** The fork mark, written the way the mark's writer writes it: the one value, in place. */
$mark = function (string $dir, bool $value, string $manifest = 'plugin.json'): void {
	$text = (string)file_get_contents($dir . '/' . $manifest);
	file_put_contents($dir . '/' . $manifest,
		preg_replace('/("receives_upgrades"\s*:\s*)(true|false)/', '${1}' . ($value ? 'true' : 'false'), $text, 1));
	clearstatcache();
};
$copy = function (string $from, string $to) use (&$copy): void {
	@mkdir($to, 0770, true);
	foreach (scandir($from) as $name) {
		if ($name === '.' || $name === '..') continue;
		if (is_link($from . '/' . $name)) {
			symlink((string)readlink($from . '/' . $name), $to . '/' . $name);
		} elseif (is_dir($from . '/' . $name)) {
			$copy($from . '/' . $name, $to . '/' . $name);
		} else {
			copy($from . '/' . $name, $to . '/' . $name);
		}
	}
};
/** Everything under a folder: path => sha256, a link as its target, a folder as 'dir'. Never follows a link. */
$all = function (string $dir) use (&$all): array {
	$out = array();
	foreach (@scandir($dir) ?: array() as $name) {
		if ($name === '.' || $name === '..') continue;
		$path = $dir . '/' . $name;
		if (is_link($path)) {
			$out[$name] = 'link:' . readlink($path);
		} elseif (is_dir($path)) {
			$out[$name] = 'dir';
			foreach ($all($path) as $sub => $what) {
				$out[$name . '/' . $sub] = $what;
			}
		} else {
			$out[$name] = hash_file('sha256', $path);
		}
	}
	ksort($out);
	return $out;
};
/** A release's list: path inside the package => sha256. */
$listed = function (string $dir): array {
	$out = array();
	foreach (PackageSignature::parse((string)file_get_contents($dir . '/' . PackageSignature::MANIFEST_NAME)) as $rel => $hash) {
		$out[substr($rel, strlen('public_html/plugins/fixture/'))] = $hash;
	}
	return $out;
};

$rel_a = $make('release_a', $files_a);
$rel_b = $make('release_b', $files_b);
$list_a = $listed($rel_a);
$list_b = $listed($rel_b);
$manifest_a = (string)file_get_contents($rel_a . '/' . PackageSignature::MANIFEST_NAME);
$manifest_b = (string)file_get_contents($rel_b . '/' . PackageSignature::MANIFEST_NAME);

/** A site's plugins/ folder of this test's own, holding a copy of a release as `fixture`, or nothing. */
$site = function (string $label, ?string $release = null) use ($work, $copy): string {
	$parent = $work . '/' . $label . '/public_html/plugins';
	@mkdir($parent, 0770, true);
	if ($release !== null) {
		$copy($release, $parent . '/fixture');
	}
	return $parent;
};
$start = function (string $parent): string { return ForkOriginal::folder($parent, 'fixture', ForkOriginal::START); };
$next  = function (string $parent): string { return ForkOriginal::folder($parent, 'fixture', ForkOriginal::NEXT); };
/** The list a kept copy carries, as its manifest's bytes, or null. */
$list_of = function (string $dir): ?string {
	$bytes = @file_get_contents($dir . '/' . PackageSignature::MANIFEST_NAME);
	return $bytes === false ? null : $bytes;
};
/** A whole kept copy of a release, put in place by hand, the way a deploy leaves one. */
$put_kept = function (string $parent, string $which, string $release) use ($copy): string {
	$dir = ForkOriginal::folder($parent, 'fixture', $which);
	@mkdir(dirname($dir), 0755, true);
	$copy($release, $dir);
	clearstatcache();
	return $dir;
};
/**
 * An upload, in the installer's order: is the old copy as shipped, set it
 * aside, place the new copy, then ForkOriginal::uploaded().
 */
$upload = function (string $parent, callable $place) use ($keys_file): array {
	$shipped = false;
	$aside = null;
	if (is_dir($parent . '/fixture')) {
		$shipped = PackageSignature::verify($parent . '/fixture', $keys_file)->signed();
		$kept = DeploymentHelper::setAsidePackage($parent, 'fixture');
		if ($kept === '') {
			throw new RuntimeException('the old copy could not be set aside');
		}
		$aside = $parent . '/' . $kept;
	}
	$place($parent . '/fixture');
	clearstatcache();
	$r = ForkOriginal::uploaded($parent, 'fixture', $aside, $shipped);
	clearstatcache();
	return array($r, $aside, $shipped);
};

check(count($list_a) === 5 && count($list_b) === 6 && $manifest_a !== $manifest_b
	&& PackageSignature::verify($rel_a, $keys_file)->signed() && PackageSignature::verify($rel_b, $keys_file)->signed(),
	'the fixtures: two signed releases of one package, each listing its own files', json_encode(array_keys($list_a)));

// ============================================================================
section('A fork made with the switch: the original is kept, all of it from an unchanged copy');

$parent = $site('switch', $rel_a);
$live = $parent . '/fixture';
// Under a umask that would make them the owner's alone: the web server reads these.
$umask = umask(0077);
$r = ForkOriginal::started($parent, 'fixture');
umask($umask);
$s = $start($parent);
check($r['start'] === true && $r['listed'] === 5 && $r['held'] === 5, 'the starting copy holds every file of the list', json_encode($r));
check(ForkOriginal::whole($parent, 'fixture', ForkOriginal::START) && ForkOriginal::standing($parent, 'fixture', ForkOriginal::START) === $s,
	'and is whole, where the fork\'s kept copies belong: plugins/.original/fixture.start');
$same = true;
foreach ($list_a as $sub => $hash) {
	$same = $same && is_file($s . '/' . $sub) && hash_file('sha256', $s . '/' . $sub) === $hash;
}
check($same && $list_of($s) === $manifest_a
	&& file_get_contents($s . '/' . PackageSignature::SIGNATURE_NAME) === file_get_contents($rel_a . '/' . PackageSignature::SIGNATURE_NAME),
	'it is begun with the three shipped files, and each listed file is there with the listed bytes');
check(PackageSignature::verify($s, $keys_file, array('name' => 'fixture'))->signed(),
	'so it verifies as the package it is, signed', PackageSignature::verify($s, $keys_file, array('name' => 'fixture'))->line());
$modes = array();
foreach ($all(dirname($s)) as $sub => $what) {
	$modes[$what === 'dir' ? 'dir' : 'file'][decoct(fileperms(dirname($s) . '/' . $sub) & 0777)] = true;
}
check((fileperms(dirname($s)) & 0777) === 0755 && array_map('strval', array_keys($modes['dir'])) === array('755')
	&& array_map('strval', array_keys($modes['file'])) === array('644'),
	'its folders are 755 and its files 644, whatever the umask', json_encode($modes));
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_a['includes/Fixture.php']
	&& ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php', 'plugin') === $files_a['includes/Fixture.php'],
	'a file of the original is given by its path inside the package');

// The site goes on with its fork: the mark, then its own changes.
$mark($live, false);
file_put_contents($live . '/includes/Fixture.php', "<?php class Fixture { /* this site's */ }\n");
unlink($live . '/views/fixture.php');
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_a['includes/Fixture.php'],
	'after the site changed the file, the bytes it started from are still given');
check(ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === $files_a['views/fixture.php'],
	'and those of a file the site removed');
check(ForkOriginal::fileIn($parent, 'fixture', 'plugin.json') === $files_a['plugin.json'],
	'the manifest is given as it was shipped, whatever the mark says now');
check(ForkOriginal::fileIn($parent, 'fixture', 'views/none.php') === null && ForkOriginal::fileIn($parent, 'fixture', 'views') === null,
	'a path the list does not name gives nothing');
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php', 'theme') === null,
	'asked for as a theme, a plugin\'s original gives nothing');

section('From an edited copy: the files not yet edited');

$parent = $site('switch_edited', $rel_a);
$live = $parent . '/fixture';
file_put_contents($live . '/views/fixture.php', "<?php // edited before the switch\n");
file_put_contents($live . '/views/mine.php', "<?php // the site's own\n");
$r = ForkOriginal::started($parent, 'fixture');
$s = $start($parent);
check($r['start'] === true && $r['listed'] === 5 && $r['held'] === 4, 'every listed file but the edited one is kept', json_encode($r));
check(!file_exists($s . '/views/fixture.php') && !file_exists($s . '/views/mine.php'),
	'the edited file is not kept as the original, nor is a file the site added', json_encode(array_keys($all($s))));
check(ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === null
	&& ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_a['includes/Fixture.php']
	&& !ForkOriginal::whole($parent, 'fixture', ForkOriginal::START),
	'so the edited file has no starting bytes on this site, the rest have, and the copy is not whole');
$c = ForkOriginal::counts($parent, 'fixture', ForkOriginal::START);
check($c === array('listed' => 5, 'held' => 4), 'what the copy holds is counted against its own list', json_encode($c));

// The manifest: the signed file is what is kept, where the live one is that file but for the mark.
$parent = $site('switch_marked', $rel_a);
$mark($parent . '/fixture', false);
$r = ForkOriginal::started($parent, 'fixture');
check($r['held'] === 5 && file_get_contents($start($parent) . '/plugin.json') === $files_a['plugin.json'],
	'a manifest that is the signed one but for the mark is stored as the signed file', json_encode($r));
$parent = $site('switch_manifest_edited', $rel_a);
file_put_contents($parent . '/fixture/plugin.json', "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\",\n  \"mine\": 1,\n  \"receives_upgrades\": false\n}\n");
$r = ForkOriginal::started($parent, 'fixture');
check($r['held'] === 4 && !file_exists($start($parent) . '/plugin.json') && ForkOriginal::fileIn($parent, 'fixture', 'plugin.json') === null,
	'one the site changed otherwise is not the original, and is not kept as it', json_encode($r));

section('A package with no list of its own has no starting point');

$parent = $site('no_list');
@mkdir($parent . '/fixture/includes', 0770, true);
file_put_contents($parent . '/fixture/plugin.json', "{\n  \"name\": \"fixture\",\n  \"receives_upgrades\": true\n}\n");
file_put_contents($parent . '/fixture/includes/Fixture.php', $files_a['includes/Fixture.php']);
$r = ForkOriginal::started($parent, 'fixture');
check($r['start'] === false && !file_exists($start($parent)), 'a package that was never signed gets no starting copy', json_encode($r));
$put_kept($parent, ForkOriginal::START, $rel_a);
$r = ForkOriginal::started($parent, 'fixture');
check($r['start'] === false && !file_exists($start($parent)) && ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null,
	'and one lying under its name goes: it is nobody\'s starting point');

// A list of another package's name is not this package's list.
$parent = $site('other_name');
$copy($rel_a, $parent . '/elsewhere');
$r = ForkOriginal::started($parent, 'elsewhere');
check($r['start'] === false && !file_exists(ForkOriginal::folder($parent, 'elsewhere', ForkOriginal::START)),
	'a folder carrying the list of a package of another name gets none');
$parent = $site('bad_names', $rel_a);
$none = true;
foreach (array('', '.', '..', '../fixture', 'fix.ture', 'fixture/', '9fixture', "fixture\n", 'fixture.start') as $bad) {
	$r = ForkOriginal::started($parent, $bad);
	$none = $none && $r['start'] === false && ForkOriginal::fileIn($parent, $bad, 'plugin.json') === null
		&& ForkOriginal::copies($parent, $bad) === array() && ForkOriginal::forget($parent, $bad) === false;
}
check($none && !file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR), 'a name that is not a package\'s keeps nothing, reads nothing and removes nothing');

// What stood under the name before is not this fork's starting point unless it carries the fork's list.
$parent = $site('stale_other_list', $rel_a);
$put_kept($parent, ForkOriginal::START, $rel_b);
$r = ForkOriginal::started($parent, 'fixture');
check($r['held'] === 5 && $list_of($start($parent)) === $manifest_a && !file_exists($start($parent) . '/views/extra.php'),
	'a starting copy of another list is replaced by this fork\'s own', json_encode($r));
$parent = $site('same_list_stands', $rel_a);
$put_kept($parent, ForkOriginal::START, $rel_a);
unlink($start($parent) . '/views/fixture.php');
$before = $all($start($parent));
$r = ForkOriginal::started($parent, 'fixture');
check($r['start'] === true && $r['held'] === 4 && $r['copied'] === 0 && $all($start($parent)) === $before,
	'a starting copy that already carries the fork\'s list is left as it stands', json_encode($r));

// ============================================================================
section('A kept file is used only when its sha256 is the one the fork\'s list names');

$parent = $site('hashes', $rel_a);
$live = $parent . '/fixture';
ForkOriginal::started($parent, 'fixture');
$s = $start($parent);
file_put_contents($s . '/includes/Fixture.php', "<?php class Fixture { }\n");
clearstatcache();
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null,
	'one changed byte in the kept copy: the file is not used');
check(ForkOriginal::counts($parent, 'fixture', ForkOriginal::START) === array('listed' => 5, 'held' => 4)
	&& !PackageSignature::verify($s, $keys_file, array('name' => 'fixture'))->signed(),
	'it counts as a file the copy lacks, and the whole-site check reads the copy as changed');
$view_bytes = $files_a['views/fixture.php'];
check(ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php', null, strlen($view_bytes)) === $view_bytes
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php', null, strlen($view_bytes) - 1) === null,
	'a listed file larger than the caller can use is not returned');
$r = ForkOriginal::gather($parent, 'fixture', $live);
check($r['copied'] === 1 && $r['held'] === 5 && ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_a['includes/Fixture.php'],
	'a gather from a copy that holds the listed bytes puts the file back', json_encode($r));
file_put_contents($s . '/evil.php', "<?php evil();\n");
file_put_contents($s . '/views/more.php', "<?php // not listed\n");
check(ForkOriginal::fileIn($parent, 'fixture', 'evil.php') === null && ForkOriginal::fileIn($parent, 'fixture', 'views/more.php') === null,
	'a file somebody added to the kept copy is in no list, and is never given');
$refused = true;
foreach (array('', '/etc/hostname', '../fixture/plugin.json', 'includes/../plugin.json', './plugin.json', 'includes//Fixture.php',
		'includes/', "plugin.json\0", PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME) as $rel) {
	$refused = $refused && ForkOriginal::fileIn($parent, 'fixture', $rel) === null;
}
check($refused, 'a path that is not a plain one inside the package gives nothing, nor do the list and its signature');

// The hash is the FORK's list's. A kept copy of another list is used only where the two lists name the same bytes.
$parent = $site('fork_list_rules', $rel_b);
$put_kept($parent, ForkOriginal::START, $rel_a);
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null
	&& ForkOriginal::fileIn($parent, 'fixture', 'plugin.json') === null
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/extra.php') === null,
	'a kept file that is another release\'s bytes is not the fork\'s original');
check(ForkOriginal::fileIn($parent, 'fixture', 'logic/fixture_logic.php') === $files_b['logic/fixture_logic.php'],
	'one whose bytes the fork\'s own list names is, wherever it was kept from');
// The kept copy's own list says nothing: change it, and the answers are the same.
file_put_contents($start($parent) . '/' . PackageSignature::MANIFEST_NAME, str_replace($list_a['includes/Fixture.php'], str_repeat('0', 64), $manifest_a));
check(ForkOriginal::fileIn($parent, 'fixture', 'logic/fixture_logic.php') === $files_b['logic/fixture_logic.php']
	&& ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null,
	'the list kept beside the files is not what a file is checked against');
unlink($parent . '/fixture/' . PackageSignature::MANIFEST_NAME);
clearstatcache();
check(ForkOriginal::fileIn($parent, 'fixture', 'logic/fixture_logic.php') === null, 'a fork that has lost its list has no hashes, so nothing is given');
check(ForkOriginal::fileIn($site('nothing_kept', $rel_a), 'fixture', 'plugin.json') === null, 'a fork with no kept copy: nothing, and no error');

// The fork's own files are never the answer: only the kept folder is read.
$parent = $site('fork_not_read', $rel_a);
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null && !file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR),
	'the fork\'s own unchanged file is not read in its place, and reading makes no folder');

// ============================================================================
section('Nothing is read through a link');

// A whole, true copy of the original, outside: what each link below points at.
$outside = $work . '/outside';
$copy($rel_a, $outside . '/fixture.start');
$copy($rel_a, $outside . '/fixture.next');
$outside_before = $all($outside);

$parent = $site('link_kept_dir', $rel_a);
symlink($outside, $parent . '/' . PackageSignature::ORIGINAL_DIR);
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null
	&& ForkOriginal::standing($parent, 'fixture', ForkOriginal::START) === null
	&& ForkOriginal::copies($parent, 'fixture') === array()
	&& ForkOriginal::counts($parent, 'fixture', ForkOriginal::START) === array('listed' => 0, 'held' => 0),
	'a link where .original belongs holds nothing, though a true copy lies behind it');
$received_through_link = ForkOriginal::received('plugin', 'fixture',
	array('packages' => array('plugin' => array('fixture' => PackageSignature::statementSubject($manifest_a)))), $parent);
check($received_through_link === null, 'and no kept copy is found behind it for the running release');

$parent = $site('link_start', $rel_a);
mkdir($parent . '/' . PackageSignature::ORIGINAL_DIR, 0755);
symlink($outside . '/fixture.start', $start($parent));
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null && ForkOriginal::standing($parent, 'fixture', ForkOriginal::START) === null
	&& !ForkOriginal::whole($parent, 'fixture', ForkOriginal::START),
	'a link under the kept copy\'s name is not a kept copy');
check(ForkOriginal::copies($parent, 'fixture') === array($start($parent)), 'it is named among what a removal takes, as the link it is');

$parent = $site('link_inside', $rel_a);
ForkOriginal::started($parent, 'fixture');
$s = $start($parent);
PathHelper::deleteTree($s . '/includes');
symlink($outside . '/fixture.start/includes', $s . '/includes');
unlink($s . '/views/fixture.php');
symlink($outside . '/fixture.start/views/fixture.php', $s . '/views/fixture.php');
clearstatcache();
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null,
	'a folder of the kept copy that is a link: the file behind it is not used, though its bytes are the listed ones');
check(ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === null, 'nor is a kept file that is itself a link');
check(ForkOriginal::counts($parent, 'fixture', ForkOriginal::START) === array('listed' => 5, 'held' => 3), 'neither counts as held');

$parent = $site('link_fork_list', $rel_a);
ForkOriginal::started($parent, 'fixture');
rename($parent . '/fixture/' . PackageSignature::MANIFEST_NAME, $parent . '/the_list');
symlink($parent . '/the_list', $parent . '/fixture/' . PackageSignature::MANIFEST_NAME);
clearstatcache();
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null, 'a fork whose list is a link has no list');

$parent = $site('link_fork', null);
$copy($rel_a, $parent . '/real');
symlink($parent . '/real', $parent . '/fixture');
$put_kept($parent, ForkOriginal::START, $rel_a);
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null, 'nor has a fork that is itself a link');

section('Nothing is written through a link');

$parent = $site('write_link_kept_dir', $rel_a);
symlink($outside, $parent . '/' . PackageSignature::ORIGINAL_DIR);
$r = ForkOriginal::started($parent, 'fixture');
check($r['start'] === false && $all($outside) === $outside_before && is_link($parent . '/' . PackageSignature::ORIGINAL_DIR),
	'a fork made where .original is a link: nothing is kept, and nothing behind the link is touched', json_encode($r));
$copy($rel_b, $parent . '/incoming');
check(ForkOriginal::place($parent, 'fixture', ForkOriginal::NEXT, $parent . '/incoming') === false && is_dir($parent . '/incoming')
	&& ForkOriginal::gather($parent, 'fixture', $parent . '/fixture')['copied'] === 0
	&& ForkOriginal::forget($parent, 'fixture') === true
	&& $all($outside) === $outside_before && is_link($parent . '/' . PackageSignature::ORIGINAL_DIR),
	'nor is anything moved in, gathered or removed there: the copies behind the link stand');
// A dangling link under a kept file's name: opening that name for a new file
// would make the link's target, so the file is written under a random name
// and renamed onto its own.
$dangling = $site('write_dangling', $rel_a);
ForkOriginal::started($dangling, 'fixture');
$dangling_start = $start($dangling);
$never = dirname($dangling) . '/never_made_' . basename($dangling) . '.php';
unlink($dangling_start . '/views/fixture.php');
symlink($never, $dangling_start . '/views/fixture.php');
$r = ForkOriginal::gather($dangling, 'fixture', $dangling . '/fixture');
clearstatcache();
check($r['copied'] === 1 && !is_link($dangling_start . '/views/fixture.php')
	&& file_get_contents($dangling_start . '/views/fixture.php') === $files_a['views/fixture.php']
	&& !file_exists($never) && !is_link($never) && preg_grep('/\.tmp$/', array_keys($all($dangling_start))) === array(),
	'a dangling link under a kept file\'s name is replaced by the file: its target is never made, and no part-written file is left', json_encode($r));
$up = $site('upload_link_kept_dir', $rel_a);
symlink($outside, $up . '/' . PackageSignature::ORIGINAL_DIR);
list($r) = $upload($up, function ($to) use ($copy, $rel_b, $mark) { $copy($rel_b, $to); $mark($to, false); });
check($r['start'] === 'none' && $r['next'] === 'failed' && $all($outside) === $outside_before,
	'an upload there keeps nothing, and removes nothing behind the link', json_encode($r));

$parent = $site('write_link_start', $rel_a);
mkdir($parent . '/' . PackageSignature::ORIGINAL_DIR, 0755);
symlink($outside . '/fixture.start', $start($parent));
$r = ForkOriginal::started($parent, 'fixture');
check($r['held'] === 5 && !is_link($start($parent)) && is_dir($start($parent)) && $all($outside) === $outside_before,
	'a link under the kept name is removed as a link and a real folder made: what it pointed at is untouched', json_encode($r));

// Links inside the kept copy: a folder, and a file.
$parent = $site('write_link_inside', $rel_a);
ForkOriginal::started($parent, 'fixture');
$s = $start($parent);
$trap = $work . '/trap';
mkdir($trap, 0755);
PathHelper::deleteTree($s . '/includes');
symlink($trap, $s . '/includes');
$target_file = $work . '/trap_file.php';
file_put_contents($target_file, "<?php // somebody else's\n");
unlink($s . '/views/fixture.php');
symlink($target_file, $s . '/views/fixture.php');
clearstatcache();
$r = ForkOriginal::gather($parent, 'fixture', $parent . '/fixture');
clearstatcache();
check(@scandir($trap) === array('.', '..') && is_link($s . '/includes'),
	'a gather writes nothing into a folder of the kept copy that is a link', json_encode(@scandir($trap)));
check(file_get_contents($target_file) === "<?php // somebody else's\n" && !is_link($s . '/views/fixture.php')
	&& file_get_contents($s . '/views/fixture.php') === $files_a['views/fixture.php'],
	'a kept file that is a link is replaced by a real file: the link\'s target keeps its bytes');
check($r['copied'] === 1 && $r['held'] === 4 && $r['listed'] === 5, 'and the counts say what the copy really holds', json_encode($r));

// Links in the copy gathered from.
$parent = $site('from_links', $rel_a);
ForkOriginal::started($parent, 'fixture');
$s = $start($parent);
PathHelper::deleteTree($s . '/includes');
unlink($s . '/views/fixture.php');
unlink($s . '/logic/fixture_logic.php');
$from = $work . '/from_links_copy';
$copy($rel_a, $from);
PathHelper::deleteTree($from . '/includes');
symlink($outside . '/fixture.start/includes', $from . '/includes');
unlink($from . '/views/fixture.php');
symlink($outside . '/fixture.start/views/fixture.php', $from . '/views/fixture.php');
clearstatcache();
$r = ForkOriginal::gather($parent, 'fixture', $from);
check($r['copied'] === 1 && is_file($s . '/logic/fixture_logic.php') && !file_exists($s . '/includes/Fixture.php') && !file_exists($s . '/views/fixture.php'),
	'a file behind a link in the copy gathered from is not taken, as a folder or as the file: the plain one is', json_encode($r));
symlink($rel_a, $work . '/from_is_link');
$r = ForkOriginal::gather($parent, 'fixture', $work . '/from_is_link');
check($r['copied'] === 0 && $r['held'] === 3, 'and a copy that is itself a link gives nothing', json_encode($r));
$r = ForkOriginal::gather($parent, 'fixture', $rel_a);
check($r['copied'] === 2 && $r['held'] === 5, 'the same files from a plain copy are taken', json_encode($r));

// ============================================================================
section('An upload, rule 1: the starting copy is kept when its list is the new copy\'s');

// A fork of A, edited here. Its starting copy lacks one file the fork still holds unchanged.
$parent = $site('rule1', $rel_a);
ForkOriginal::started($parent, 'fixture');
$mark($parent . '/fixture', false);
file_put_contents($parent . '/fixture/includes/Fixture.php', "<?php class Fixture { /* v1 of this site's */ }\n");
unlink($start($parent) . '/logic/fixture_logic.php');
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
$next_before = $all($next($parent));
// The author uploads the fork again, edited further: still release A's list.
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_a, $mark) {
	$copy($rel_a, $to);
	$mark($to, false);
	file_put_contents($to . '/includes/Fixture.php', "<?php class Fixture { /* v2 of this site's */ }\n");
	file_put_contents($to . '/logic/fixture_logic.php', "<?php // logic, edited in v2\n");
});
check($shipped === false && $r['start'] === 'kept' && $list_of($start($parent)) === $manifest_a, 'the starting copy stays', json_encode($r));
check(ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_a['includes/Fixture.php'],
	'the file the fork changed long ago still has its starting bytes');
check($r['copied'] === 1 && ForkOriginal::fileIn($parent, 'fixture', 'logic/fixture_logic.php') === $files_a['logic/fixture_logic.php'],
	'rule 4: a file it lacked is gathered from the copy just set aside, which still held it unchanged', json_encode($r));
check($r['next'] === 'left' && $all($next($parent)) === $next_before,
	'rule 5: the copy set aside was a fork, so nothing becomes .next, and the one that was there stays as it is', json_encode($r));

section('An upload, rule 2: Joinery\'s copy the fork had not taken becomes the starting copy');

// A fork of A; a deploy left release B's copy as .next. The author brings the fork up to B and uploads it.
$parent = $site('rule2', $rel_a);
ForkOriginal::started($parent, 'fixture');
$mark($parent . '/fixture', false);
file_put_contents($parent . '/fixture/views/fixture.php', "<?php // this site's view\n");
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_b, $mark) {
	$copy($rel_b, $to);
	$mark($to, false);
	file_put_contents($to . '/views/fixture.php', "<?php // this site's view, on b\n");
});
check($r['start'] === 'from_next' && $list_of($start($parent)) === $manifest_b && !file_exists($next($parent)),
	'.next is now .start, and there is no .next', json_encode($r));
check(ForkOriginal::whole($parent, 'fixture', ForkOriginal::START) && $r['held'] === 6 && $r['copied'] === 0,
	'it is whole: Joinery\'s copy was', json_encode($r));
check(ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === $files_b['views/fixture.php']
	&& ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === $files_b['includes/Fixture.php'],
	'the fork\'s starting bytes are release B\'s');
check($r['next'] === 'left', 'rule 5: the copy set aside was a fork, so no new .next is made', json_encode($r));

section('An upload, rule 3: otherwise the starting copy is begun again from the new copy');

// A fork of A with no .next; a copy carrying B's list is uploaded.
$parent = $site('rule3', $rel_a);
ForkOriginal::started($parent, 'fixture');
$mark($parent . '/fixture', false);
file_put_contents($parent . '/fixture/views/fixture.php', "<?php // this site's view\n");
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_b, $mark) {
	$copy($rel_b, $to);
	$mark($to, false);
	file_put_contents($to . '/includes/Fixture.php', "<?php class Fixture { /* the author's, on b */ }\n");
});
$s = $start($parent);
check($r['start'] === 'begun' && $list_of($s) === $manifest_b
	&& file_get_contents($s . '/' . PackageSignature::SIGNATURE_NAME) === file_get_contents($rel_b . '/' . PackageSignature::SIGNATURE_NAME)
	&& file_get_contents($s . '/RELEASE_STATEMENT') === $files_b['RELEASE_STATEMENT'],
	'the old starting copy is gone, and a new one is begun with the new copy\'s three shipped files', json_encode($r));
// The set-aside fork of A holds, with B's listed bytes: logic/fixture_logic.php only
// (its view was edited, its manifest and class are A's, extra.php it never had).
// The new copy holds the rest as B shipped it, but for the class its author
// changed and the manifest, which is B's but for the mark.
check($r['listed'] === 6 && $r['held'] === 5 && $r['copied'] === 4
	&& ForkOriginal::fileIn($parent, 'fixture', 'logic/fixture_logic.php') === $files_b['logic/fixture_logic.php']
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/extra.php') === $files_b['views/extra.php'],
	'rule 4: it is gathered from the copy just set aside, then from the new copy: each file either holds with the new list\'s bytes', json_encode($r));
check(!file_exists($s . '/includes/Fixture.php') && ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null
	&& file_get_contents($s . '/plugin.json') === $files_b['plugin.json']
	&& file_get_contents($s . '/views/fixture.php') === $files_b['views/fixture.php'],
	'a file the new copy changed is not kept, the manifest is kept as signed, and no file of another release is kept as this one\'s', json_encode(array_keys($all($s))));
check($r['next'] === 'left' && !file_exists($next($parent)), 'rule 5: nothing becomes .next');

// A new copy with no list has no starting point.
$parent = $site('rule3_no_list', $rel_a);
ForkOriginal::started($parent, 'fixture');
$mark($parent . '/fixture', false);
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
$next_before = $all($next($parent));
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($files_a) {
	mkdir($to . '/includes', 0770, true);
	file_put_contents($to . '/plugin.json', "{\n  \"name\": \"fixture\",\n  \"receives_upgrades\": false\n}\n");
	file_put_contents($to . '/includes/Fixture.php', $files_a['includes/Fixture.php']);
});
check($r['start'] === 'none' && !file_exists($start($parent)) && ForkOriginal::fileIn($parent, 'fixture', 'includes/Fixture.php') === null,
	'a new copy with no list: the old starting copy goes and none is begun', json_encode($r));
check($r['next'] === 'left' && $all($next($parent)) === $next_before, 'and the .next that was there stays as it is');

// A first install of a fork: nothing was set aside.
$parent = $site('first_install');
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_a, $mark) { $copy($rel_a, $to); $mark($to, false); });
check($aside === null && $r['start'] === 'begun' && $r['next'] === 'left' && $r['listed'] === 5 && $r['held'] === 5 && $r['copied'] === 4
	&& ForkOriginal::whole($parent, 'fixture', ForkOriginal::START)
	&& file_get_contents($start($parent) . '/plugin.json') === $files_a['plugin.json'],
	'an upload that replaces nothing: the starting copy is gathered from the new copy itself, the manifest as signed, and there is no .next', json_encode($r));

section('An upload, rule 5: Joinery\'s copy as shipped, set aside, becomes .next');

// Joinery's release A, untouched, replaced by a fork that carries release B's list.
$parent = $site('rule5', $rel_a);
file_put_contents($parent . '/fixture/.gitignore', "cache/\n");
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_b, $mark) {
	$copy($rel_b, $to);
	$mark($to, false);
	file_put_contents($to . '/views/extra.php', "<?php // the author's\n");
});
$n = $next($parent);
check($shipped === true && $r['next'] === 'made' && $list_of($n) === $manifest_a && ForkOriginal::whole($parent, 'fixture', ForkOriginal::NEXT),
	'a copy of it is .next, whole', json_encode($r));
check(PackageSignature::verify($n, $keys_file, array('name' => 'fixture'))->signed()
	&& array_keys($all($n)) === array('RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig', 'RELEASE_STATEMENT', 'includes', 'includes/Fixture.php',
		'logic', 'logic/fixture_logic.php', 'plugin.json', 'views', 'views/fixture.php'),
	'it holds the listed files and the three shipped ones, nothing else of what lay in the folder, and verifies as signed',
	json_encode(array_keys($all($n))));
check(is_dir($aside) && PackageSignature::verify($aside, $keys_file, array('name' => 'fixture'))->signed(),
	'it is a copy: the replaced copy itself stays where the installer keeps it');
check($r['start'] === 'begun' && $list_of($start($parent)) === $manifest_b && $r['held'] === 5 && $r['copied'] === 4
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === $files_b['views/fixture.php']
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/extra.php') === null,
	'and the starting copy is the new list\'s: from the set-aside copy where the two releases hold the same bytes, from the new copy what it left as shipped', json_encode($r));

// The same list as the new copy's: the set-aside copy IS the starting copy, and no .next is made.
$parent = $site('rule5_same_list', $rel_a);
list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_a, $mark) {
	$copy($rel_a, $to);
	$mark($to, false);
	file_put_contents($to . '/views/fixture.php', "<?php // the author's\n");
});
check($shipped === true && $r['next'] === 'left' && !file_exists($next($parent)),
	'Joinery\'s copy of the list the new copy carries: nothing becomes .next', json_encode($r));
check($r['start'] === 'begun' && $r['held'] === 5 && ForkOriginal::whole($parent, 'fixture', ForkOriginal::START)
	&& ForkOriginal::fileIn($parent, 'fixture', 'views/fixture.php') === $files_a['views/fixture.php'],
	'it is gathered into the starting copy instead, which is whole', json_encode($r));

// The new copy has no list.
$parent = $site('rule5_new_unlisted', $rel_a);
list($r, $aside, $shipped) = $upload($parent, function ($to) {
	mkdir($to, 0770, true);
	file_put_contents($to . '/plugin.json', "{\n  \"name\": \"fixture\",\n  \"receives_upgrades\": false\n}\n");
});
check($shipped === true && $r['start'] === 'none' && $r['next'] === 'made' && ForkOriginal::whole($parent, 'fixture', ForkOriginal::NEXT)
	&& $list_of($next($parent)) === $manifest_a,
	'a new copy with no list, over Joinery\'s copy: that copy becomes .next, and there is no starting copy', json_encode($r));

// It replaces a .next that was there and was not used.
$parent = $site('rule5_replaces_next', $rel_b);
$put_kept($parent, ForkOriginal::NEXT, $rel_a);
file_put_contents($next($parent) . '/stale.txt', "old\n");
list($r, $aside, $shipped) = $upload($parent, function ($to) {
	mkdir($to, 0770, true);
	file_put_contents($to . '/plugin.json', "{\n  \"name\": \"fixture\",\n  \"receives_upgrades\": false\n}\n");
});
check($r['next'] === 'made' && $list_of($next($parent)) === $manifest_b && !file_exists($next($parent) . '/stale.txt'),
	'the .next it makes takes the place of an older one', json_encode($r));

section('An upload, rule 5: anything else set aside makes no .next, and leaves one that is there');

// A copy edited here and never marked (spec test 21).
foreach (array(
	'edited here and never marked' => function ($live) { file_put_contents($live . '/includes/Fixture.php', "<?php // edited in place\n"); },
	'with a file added here'        => function ($live) { file_put_contents($live . '/includes/Added.php', "<?php // added in place\n"); },
	'a fork'                        => function ($live) use ($mark) { $mark($live, false); },
	'never signed'                  => function ($live) {
		unlink($live . '/' . PackageSignature::MANIFEST_NAME);
		unlink($live . '/' . PackageSignature::SIGNATURE_NAME);
	},
) as $what => $spoil) {
	foreach (array(false, true) as $with_next) {
		$parent = $site('rule5_' . md5($what) . ($with_next ? '_next' : ''), $rel_a);
		$spoil($parent . '/fixture');
		if ($with_next) {
			$put_kept($parent, ForkOriginal::NEXT, $rel_a);
			file_put_contents($next($parent) . '/note.txt', "as it is\n");
		}
		$next_before = $all($next($parent));
		list($r, $aside, $shipped) = $upload($parent, function ($to) use ($copy, $rel_b, $mark) { $copy($rel_b, $to); $mark($to, false); });
		check($shipped === false && $r['next'] === 'left' && $all($next($parent)) === $next_before && file_exists($next($parent)) === $with_next,
			"over a copy $what: " . ($with_next ? 'the .next that was there stays as it is' : 'no .next is made'), json_encode($r));
	}
}

// Said to be as shipped, and not: what is made must be whole, or nothing stands.
$parent = $site('rule5_not_whole', $rel_a);
$kept = DeploymentHelper::setAsidePackage($parent, 'fixture');
file_put_contents($parent . '/' . $kept . '/includes/Fixture.php', "<?php // changed after it was asked about\n");
$copy($rel_b, $parent . '/fixture');
$r = ForkOriginal::uploaded($parent, 'fixture', $parent . '/' . $kept, true);
check($r['next'] === 'failed' && !file_exists($next($parent)),
	'a copy that changed after it was found as shipped is not kept as Joinery\'s: every file of .next is checked against its list', json_encode($r));
$parent = $site('rule5_aside_link', $rel_b);
symlink($rel_a, $parent . '/aside_link');
$r = ForkOriginal::uploaded($parent, 'fixture', $parent . '/aside_link', true);
check($r['next'] === 'left' && !file_exists($next($parent)) && $r['copied'] === 5 && ForkOriginal::whole($parent, 'fixture', ForkOriginal::START),
	'a set-aside copy that is a link is not read: nothing becomes .next, and the starting copy comes from the new copy alone', json_encode($r));

// ============================================================================
section('A whole copy moved in: after a combine, and after a hold');

$parent = $site('place', $rel_a);
ForkOriginal::started($parent, 'fixture');
$put_kept($parent, ForkOriginal::NEXT, $rel_a);
$copy($rel_b, $parent . '/staged');
check(ForkOriginal::place($parent, 'fixture', ForkOriginal::START, $parent . '/staged') === true
	&& $list_of($start($parent)) === $manifest_b && ForkOriginal::whole($parent, 'fixture', ForkOriginal::START)
	&& !file_exists($next($parent)) && !file_exists($parent . '/staged'),
	'as the starting copy: it takes the place of the old one, and .next goes');
$copy($rel_a, $parent . '/staged');
check(ForkOriginal::place($parent, 'fixture', ForkOriginal::NEXT, $parent . '/staged') === true
	&& $list_of($next($parent)) === $manifest_a && $list_of($start($parent)) === $manifest_b,
	'as .next: the starting copy stays');
symlink($rel_b, $parent . '/staged_link');
check(ForkOriginal::place($parent, 'fixture', ForkOriginal::NEXT, $parent . '/staged_link') === false
	&& ForkOriginal::place($parent, 'fixture', 'other', $rel_b) === false
	&& ForkOriginal::place($parent, 'fixture', ForkOriginal::NEXT, $parent . '/nothing_here') === false
	&& $list_of($next($parent)) === $manifest_a && is_link($parent . '/staged_link') && is_dir($rel_b),
	'a link, a folder that is not there or another name is not moved in, and what stood stays');

// ============================================================================
section('Updates come back on, or the package is removed: both go');

$parent = $site('forget', $rel_a);
ForkOriginal::started($parent, 'fixture');
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
$copy($rel_a, ForkOriginal::folder($parent, 'other', ForkOriginal::START));
check(count(ForkOriginal::copies($parent, 'fixture')) === 2, 'both kept copies are named');
check(ForkOriginal::forget($parent, 'fixture') === true && !file_exists($start($parent)) && !file_exists($next($parent))
	&& is_dir(ForkOriginal::folder($parent, 'other', ForkOriginal::START)) && ForkOriginal::copies($parent, 'fixture') === array(),
	'forget() removes both, and leaves another package\'s');
check(ForkOriginal::forget($parent, 'other') === true && !file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR),
	'the folder that held them goes with the last one');
check(ForkOriginal::forget($parent, 'fixture') === true, 'forgetting where nothing is kept is not a failure');
mkdir($parent . '/' . PackageSignature::ORIGINAL_DIR, 0755);
symlink($outside . '/fixture.start', $start($parent));
symlink($outside . '/fixture.next', $next($parent));
check(ForkOriginal::forget($parent, 'fixture') === true && !is_link($start($parent)) && !is_link($next($parent)) && $all($outside) === $outside_before,
	'a link under either name is removed, and what it pointed at is not');

// A removal takes them with the package and its replaced copies.
$parent = $site('removal', $rel_a);
ForkOriginal::started($parent, 'fixture');
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
$copy($rel_a, ForkOriginal::folder($parent, 'other', ForkOriginal::START));
$copy($rel_a, $parent . '/' . PackageSignature::REPLACED_DIR . '/fixture.20261226224801');
$removed = PluginRemoval::remove('fixture', $parent);
clearstatcache();
check($removed > 0 && !file_exists($parent . '/fixture') && !file_exists($start($parent)) && !file_exists($next($parent))
	&& !file_exists($parent . '/' . PackageSignature::REPLACED_DIR . '/fixture.20261226224801'),
	'PluginRemoval::remove() removes the package, its replaced copies and both kept copies', (string)$removed);
check(is_dir(ForkOriginal::folder($parent, 'other', ForkOriginal::START)), 'and leaves another package\'s kept copy');
$parent = $site('removal_link', $rel_a);
mkdir($parent . '/' . PackageSignature::ORIGINAL_DIR, 0755);
symlink($outside . '/fixture.start', $start($parent));
PluginRemoval::remove('fixture', $parent);
clearstatcache();
check(!is_link($start($parent)) && !file_exists($parent . '/fixture') && $all($outside) === $outside_before,
	'a link where a kept copy belongs goes as a link: the removal deletes nothing behind it');
$parent = $site('removal_link_dir', $rel_a);
symlink($outside, $parent . '/' . PackageSignature::ORIGINAL_DIR);
PluginRemoval::remove('fixture', $parent);
clearstatcache();
check(!file_exists($parent . '/fixture') && $all($outside) === $outside_before && is_link($parent . '/' . PackageSignature::ORIGINAL_DIR),
	'and where .original itself is a link, nothing behind it is removed');

// ============================================================================
section('The mark\'s writer keeps the original before it writes the mark');

// The mark's one writer, pointed at a fixture folder.
$writer = new class extends PluginManager {
	public $dir = '';
	protected function getExtensionPath($name) { return $this->dir; }
};
$parent = $site('writer', $rel_a);
$writer->dir = $parent . '/fixture';
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
clearstatcache();
$m = json_decode((string)file_get_contents($parent . '/fixture/plugin.json'), true);
check(($m['receives_upgrades'] ?? null) === false && ForkOriginal::whole($parent, 'fixture', ForkOriginal::START)
	&& file_get_contents($start($parent) . '/plugin.json') === $files_a['plugin.json'],
	'Updates off: the fork is marked, and its original is kept whole with the manifest as shipped');
check(ForkRecord::of($parent . '/fixture', false, $keys_file)['known'] === true, 'the fork\'s record is written as before');
unlink($start($parent) . '/views/fixture.php');
$before = $all($start($parent));
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
clearstatcache();
check($all($start($parent)) === $before, 'written false again on a fork: the kept copy is left as it is');
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
$writer->writeManifestReceivesUpgrades('fixture', true, $keys_file);
clearstatcache();
check(!file_exists($start($parent)) && !file_exists($next($parent)) && !file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR)
	&& PackageSignature::verify($parent . '/fixture', $keys_file)->signed(),
	'Updates back on: both kept copies go, and the package is as shipped again');

// Writing false on a package that already is a fork is not making one.
$parent = $site('writer_already_a_fork', $rel_a);
$mark($parent . '/fixture', false);
$writer->dir = $parent . '/fixture';
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
clearstatcache();
check(!file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR), 'a package that already was a fork, written false again: nothing is begun for it');

// A mark that cannot be written makes no fork, so what was kept for one a moment before goes.
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	$parent = $site('writer_cannot_write', $rel_a);
	$writer->dir = $parent . '/fixture';
	chmod($parent . '/fixture/plugin.json', 0444);
	try {
		$written = @$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
	} catch (Throwable $e) {
		$written = false;
	}
	chmod($parent . '/fixture/plugin.json', 0644);
	clearstatcache();
	check($written === false && !file_exists($parent . '/' . PackageSignature::ORIGINAL_DIR)
		&& PackageSignature::verify($parent . '/fixture', $keys_file)->signed(),
		'a mark that could not be written: the package is no fork, and the copy kept for one is gone', json_encode($written));
	// The same on a package that already is a fork: it still is one, so what it started from stays.
	$parent = $site('writer_cannot_write_fork', $rel_a);
	$writer->dir = $parent . '/fixture';
	$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
	$before = $all($start($parent));
	chmod($parent . '/fixture/plugin.json', 0444);
	try {
		$written = @$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
	} catch (Throwable $e) {
		$written = false;
	}
	chmod($parent . '/fixture/plugin.json', 0644);
	clearstatcache();
	check($written === false && $before !== array() && $all($start($parent)) === $before,
		'a mark that could not be written again on a fork: its original stays, for nothing else holds it');
} else {
	harness_skip('a mark that could not be written', 'root writes a read-only file');
}

// A manifest with no mark in it: the writer adds the member and writes the
// whole manifest again, so the signed bytes are gone from the live folder
// the moment the mark is written. They are kept only if the gather ran first.
$bare = $files_a;
$bare['plugin.json'] = "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\"\n}\n";
$rel_bare = $make('release_bare', $bare);
$parent = $site('writer_no_mark', $rel_bare);
$writer->dir = $parent . '/fixture';
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
clearstatcache();
$m = json_decode((string)file_get_contents($parent . '/fixture/plugin.json'), true);
check(($m['receives_upgrades'] ?? null) === false && file_get_contents($parent . '/fixture/plugin.json') !== $bare['plugin.json']
	&& ForkOriginal::fileIn($parent, 'fixture', 'plugin.json') === $bare['plugin.json']
	&& ForkOriginal::whole($parent, 'fixture', ForkOriginal::START),
	'a manifest the mark cannot be set in place in: the gather ran before the mark, so the manifest is kept as shipped');

// A theme's writer keeps its original under theme/.
$theme_files = array(
	'theme.json'        => "{\n  \"name\": \"fixture\",\n  \"version\": \"2.0.1\",\n  \"receives_upgrades\": true\n}\n",
	'views/index.php'   => "<?php // theme view\n",
	'RELEASE_STATEMENT' => $statement('0.8.537'),
);
$theme = $make('theme_site', $theme_files, 'theme');
$theme_writer = new class extends ThemeManager {
	public $dir = '';
	protected function getExtensionPath($name) { return $this->dir; }
};
$theme_writer->dir = $theme;
$theme_writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
clearstatcache();
$theme_parent = dirname($theme);
check(basename($theme_parent) === 'theme' && ForkOriginal::whole($theme_parent, 'fixture', ForkOriginal::START)
	&& ForkOriginal::fileIn($theme_parent, 'fixture', 'theme.json') === $theme_files['theme.json']
	&& ForkOriginal::fileIn($theme_parent, 'fixture', 'theme.json', 'theme') === $theme_files['theme.json']
	&& ForkOriginal::fileIn($theme_parent, 'fixture', 'theme.json', 'plugin') === null,
	'a theme made a fork: its original is kept under theme/.original, and read as a theme\'s');
$theme_writer->writeManifestReceivesUpgrades('fixture', true, $keys_file);
clearstatcache();
check(!file_exists($theme_parent . '/' . PackageSignature::ORIGINAL_DIR), 'and goes when its updates come back on');

// ============================================================================
section('The copy the running release holds of a package');

$subject_a = PackageSignature::statementSubject($manifest_a);
$subject_b = PackageSignature::statementSubject($manifest_b);
$running = function (?string $subject, string $type = 'plugin'): array {
	return array('packages' => array($type => $subject === null ? array() : array('fixture' => $subject)));
};
$parent = $site('received', $rel_a);
ForkOriginal::started($parent, 'fixture');
$put_kept($parent, ForkOriginal::NEXT, $rel_b);
check(ForkOriginal::received('plugin', 'fixture', $running($subject_b), $parent) === $next($parent),
	'the release names the list .next carries: .next is it');
check(ForkOriginal::received('plugin', 'fixture', $running($subject_a), $parent) === $start($parent),
	'the release names the list .start carries: .start is it');
check(ForkOriginal::received('plugin', 'fixture', $running(hash('sha256', 'another list')), $parent) === null,
	'the release names another list: neither is');
check(ForkOriginal::received('plugin', 'fixture', $running(null), $parent) === null
	&& ForkOriginal::received('plugin', 'fixture', array(), $parent) === null
	&& ForkOriginal::received('plugin', 'fixture', $running($subject_a, 'theme'), $parent) === null
	&& ForkOriginal::received('theme', 'fixture', $running($subject_a, 'theme'), $parent) === null
	&& ForkOriginal::received('plugin', 'other', $running($subject_a), $parent) === null,
	'a release that does not name the package, or names it as the other kind, has no copy of it here');
$put_kept($parent, ForkOriginal::NEXT, $rel_a);
check(ForkOriginal::received('plugin', 'fixture', $running($subject_a), $parent) === $next($parent), 'where both carry it, .next is the one named');

// ============================================================================
section('The deploy and the installer agree with this class');

check(ForkOriginal::START === DeploymentHelper::ORIGINAL_START && ForkOriginal::NEXT === DeploymentHelper::ORIGINAL_NEXT,
	'the deploy writes the two names this class reads');
$helper = (string)file_get_contents(PathHelper::getIncludePath('includes/DeploymentHelper.php'));
check(preg_match('/ForkOriginal::\w+\s*\(/', $helper) === 0 && strpos($helper, 'PackageSignature::ORIGINAL_DIR') !== false,
	'DeploymentHelper calls nothing of this class: it reaches a site one upgrade ahead of it');
check(preg_match(ForkOriginal::NAME, 'bookings') === 1 && preg_match(ForkOriginal::NAME, 'joinery-system') === 1
	&& preg_match(ForkOriginal::NAME, 'book.ings') === 0,
	'a package\'s name holds no dot, so <name>.start and <name>.next read back one way');
$installer = (string)file_get_contents(PathHelper::getIncludePath('utils/install_extension.php'));
$placed_at = strpos($installer, 'install_extension_copy_tree($dir, $target)');
$asked_at  = strpos($installer, '$old_as_shipped = PackageSignature::verify($target)->signed();');
$aside_at  = strpos($installer, '$kept = DeploymentHelper::setAsidePackage($dest_parent, $staged_name);');
$keep_at   = strpos($installer, "install_extension_keep_original(\$name, \$dest_parent,");
$mark_at   = strpos($installer, 'install_extension_mark_fork($type, $name, $manager, $target, $old_fork_record);');
check($asked_at !== false && $aside_at !== false && $placed_at !== false && $keep_at !== false && $mark_at !== false
	&& $asked_at < $aside_at && $aside_at < $placed_at && $placed_at < $keep_at && $keep_at < $mark_at,
	'the installer asks whether the old copy is as shipped before it moves it, and keeps the original after the new files are placed and before the mark');
check(strpos($installer, 'ForkOriginal::uploaded($parent, $name, $aside, $aside_as_shipped)') !== false
	&& substr_count($installer, 'ForkOriginal::uploaded($') === 1,
	'by the one function that holds the five rules');

harness_finish();
