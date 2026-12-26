<?php
/** @joinery-test
 * name: fork_record
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * What a local fork started from (fork_record.md WP1 to WP3).
 *
 * A fork still carries the list of files it was shipped with, signed. That
 * list stops verifying when its key is retired, and a fork outlives keys, so
 * the site keeps a record of the list it trusted on the day the fork was made.
 * These checks hold ForkRecord to that: the record is written only on a list
 * the site trusts, stands after the key is gone, is never one somebody else
 * wrote, and every file that differs is named.
 *
 * A throwaway keypair is minted here and never printed. The fixtures are
 * signed by the real writer, the same shape a release ships.
 *
 * Run: php tests/run.php --only=tests/security/fork_record_test.php
 *
 * @version 1.4 - the security fixes a fork lacks: lacks(), lacksSummary() and the line under the badge
 *                (package_security_fixes.md D4)
 * @version 1.3 - reviewer2's R17 to R19: the transcript line, a manifest with no mark, a left-out folder
 * @version 1.2 - the words on the pages: counts() and the line under the badge (WP3)
 * @version 1.1 - the mark's writer keeps and forgets the record; a download leaves it out (WP2)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

if (!class_exists('TreeManifestPublisher')) {
	harness_skip('TreeManifestPublisher is not available here (server_manager inactive)');
	harness_finish();
}

$work = harness_scratch_dir('fork_record');
$not_root = function_exists('posix_geteuid') && posix_geteuid() !== 0;

$pair = sodium_crypto_sign_keypair();
$keys = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
$keys_file = $work . '/release_verify_keys';
file_put_contents($keys_file, base64_encode($keys['public']) . "\n");
// The key file of a site that has retired the signing key since.
$later_keys = $work . '/keys_after_retirement';
file_put_contents($later_keys, base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())) . "\n");

$commit = str_repeat('ab', 20);
$statement = json_encode(array(
	'envelope' => array('payload' => base64_encode(json_encode(array(
		'version' => '0.8.537', 'core_commit' => $commit, 'published_at' => '2026-10-25T23:46:32Z')))),
	'entry' => array(),
));
$files = array(
	'plugin.json'             => "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\",\n  \"receives_upgrades\": true\n}\n",
	'includes/Fixture.php'    => "<?php class Fixture {}\n",
	'logic/fixture_logic.php' => "<?php // logic\n",
	'views/fixture.php'       => "<?php // view\n",
	'RELEASE_STATEMENT'       => $statement,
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
$kept_file = function (string $dir): ?array {
	$doc = json_decode((string)@file_get_contents($dir . '/' . ForkRecord::FILE_NAME), true);
	return is_array($doc) ? $doc : null;
};
$none_differ = function (array $r): bool {
	return $r['differences'] && $r['changed'] === array() && $r['added'] === array() && $r['removed'] === array() && $r['not_read'] === array();
};
$lists = function (array $r): string {
	return json_encode(array('changed' => $r['changed'], 'added' => $r['added'], 'removed' => $r['removed'], 'not_read' => $r['not_read']));
};

section('A fork of an untouched package keeps a record');

$dir = $make('untouched', $files);
$mark($dir, false);
$r = ForkRecord::keep($dir, $keys_file);
check($r['written'] === true && $r['kept'] === true, 'the record is written when the mark is', json_encode($r['reason']));
$doc = $kept_file($dir);
check(is_array($doc) && $doc['format'] === 1 && $doc['name'] === 'fixture'
	&& $doc['listing'] === hash_file('sha256', $dir . '/' . PackageSignature::MANIFEST_NAME),
	'it names this folder and the hash of the signed list', json_encode($doc));
check(($doc['package_version'] ?? null) === '1.3.5', 'the package\'s own version, proven from the signed manifest with the mark put back', json_encode($doc));
check(($doc['release'] ?? null) === '0.8.537' && ($doc['core_commit'] ?? null) === $commit && ($doc['published_at'] ?? null) === '2026-10-25T23:46:32Z',
	'the release, commit and date of the statement the list names', json_encode($doc));
check(($doc['signed_by'] ?? null) === PackageSignature::keyId($keys['public']), 'the key that verified the list', json_encode($doc['signed_by'] ?? null));
check(is_string($doc['recorded_at'] ?? null) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $doc['recorded_at']) === 1, 'and when', json_encode($doc['recorded_at'] ?? null));
check((fileperms($dir . '/' . ForkRecord::FILE_NAME) & 0777) === 0644, 'the file is mode 644');
check(glob($dir . '/' . ForkRecord::FILE_NAME . '.*') === array(), 'and the name it was written under is gone');
$r = ForkRecord::of($dir, true, $keys_file);
check($r['known'] && $r['kept'] && $r['type'] === 'plugin', 'of() reads the kept record', json_encode($r['reason']));
check($none_differ($r), 'no file differs: the mark alone and the record itself are not differences', $lists($r));
check(ForkRecord::sentence($r) === 'started from 1.3.5, release 0.8.537', 'the sentence', ForkRecord::sentence($r));

section('Every file that differs is named');

$dir = $make('edited', $files);
file_put_contents($dir . '/logic/fixture_logic.php', "<?php // changed here\n");
file_put_contents($dir . '/includes/Local.php', "<?php // added here\n");
unlink($dir . '/views/fixture.php');
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$r = ForkRecord::of($dir, true, $keys_file);
check($r['changed'] === array('logic/fixture_logic.php') && $r['added'] === array('includes/Local.php')
	&& $r['removed'] === array('views/fixture.php') && $r['not_read'] === array(),
	'one changed, one added, one removed: exactly those', $lists($r));
check(ForkRecord::of($dir, false, $keys_file)['differences'] === false, 'and nothing is compared when the differences are not asked for');

$dir = $make('manifest_edited', $files);
file_put_contents($dir . '/plugin.json', str_replace('1.3.5', '1.3.6', (string)file_get_contents($dir . '/plugin.json')));
$mark($dir, false);
$r = ForkRecord::keep($dir, $keys_file);
check($r['written'] && $r['package_version'] === null && $r['release'] === '0.8.537',
	'a manifest changed beyond the mark proves no version; the release is still known', json_encode(array($r['package_version'], $r['release'])));
$r = ForkRecord::of($dir, true, $keys_file);
check($r['changed'] === array('plugin.json'), 'and the manifest is a changed file', $lists($r));
check(ForkRecord::sentence($r) === 'started from release 0.8.537', 'the sentence without a version', ForkRecord::sentence($r));

$dir = $make('statement_edited', $files);
// Another statement under the listed name: well formed, and not the bytes the list names.
file_put_contents($dir . '/RELEASE_STATEMENT', json_encode(array(
	'envelope' => array('payload' => base64_encode(json_encode(array(
		'version' => '9.9.9', 'core_commit' => $commit, 'published_at' => '2027-01-01T00:00:00Z')))),
	'entry' => array(),
)));
$mark($dir, false);
$r = ForkRecord::keep($dir, $keys_file);
check($r['written'] && $r['release'] === null && $r['core_commit'] === null && $r['published_at'] === null && $r['package_version'] === '1.3.5',
	'a statement that is not the one the list names is not believed', json_encode(array($r['release'], $r['package_version'])));
check(ForkRecord::sentence($r) === 'started from 1.3.5', 'the sentence without a release', ForkRecord::sentence($r));
check(ForkRecord::of($dir, true, $keys_file)['changed'] === array('RELEASE_STATEMENT'), 'and the statement is a changed file');

section('No record on a list this site does not trust');

$dir = $work . '/unsigned/public_html/plugins/fixture';
mkdir($dir, 0770, true);
file_put_contents($dir . '/plugin.json', "{\"name\": \"fixture\", \"version\": \"1.0.0\", \"receives_upgrades\": false}\n");
$r = ForkRecord::keep($dir, $keys_file);
check(!$r['known'] && !$r['written'] && $r['reason'] !== '' && !file_exists($dir . '/' . ForkRecord::FILE_NAME),
	'a package with no signed list has no starting point, and nothing is written', $r['reason']);
check(ForkRecord::sentence($r) === 'starting version not known', 'and says so', ForkRecord::sentence($r));

$dir = $make('stranger', $files);
$mark($dir, false);
file_put_contents($dir . '/' . ForkRecord::FILE_NAME, "{}\n");
$r = ForkRecord::keep($dir, $later_keys);
check(!$r['known'] && !$r['written'] && strpos($r['reason'], 'not by any') !== false,
	'a list signed by a key this site does not trust: not known, with the verifier\'s sentence', $r['reason']);
check(!file_exists($dir . '/' . ForkRecord::FILE_NAME), 'and a file lying there under the record\'s name is removed');

$r = ForkRecord::of($work . '/no_such_folder', true, $keys_file);
check(!$r['known'] && $r['reason'] !== '', 'a folder that is not there is not known, and nothing is thrown', $r['reason']);

section('The record stands after the key is retired');

$dir = $make('retired', $files);
file_put_contents($dir . '/logic/fixture_logic.php', "<?php // changed here\n");
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$v = PackageSignature::verify($dir, $later_keys);
check($v->verdict === PackageSignature::UNKNOWN_KEY && PackageSignature::trustedListing($dir, $later_keys) === null,
	'with the key gone, the verifier no longer knows the list', $v->line());
$r = ForkRecord::of($dir, true, $later_keys);
check($r['known'] && $r['kept'] && $r['release'] === '0.8.537' && $r['package_version'] === '1.3.5',
	'the kept record still says what the fork started from', json_encode($r['reason']));
check($r['changed'] === array('logic/fixture_logic.php') && $r['added'] === array() && $r['removed'] === array(),
	'and the files that differ are still right', $lists($r));
ForkRecord::forget($dir);
check(ForkRecord::of($dir, true, $later_keys)['known'] === false, 'without the record that fork has no starting point');

section('A record stands only for the list it names, in a fork');

$dir = $make('relisted', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
file_put_contents($dir . '/includes/More.php', "<?php // shipped later\n");
TreeManifestPublisher::write($dir, dirname($dir, 3), $keys);
$r = ForkRecord::of($dir, true, $keys_file);
check($r['known'] && !$r['kept'], 'another list on disk: the kept record no longer stands, and the list is asked about today', json_encode($r['reason']));
check(!in_array(ForkRecord::FILE_NAME, array_merge($r['changed'], $r['added'], $r['removed']), true), 'the record file is never a difference, listed or not', $lists($r));
check(ForkRecord::of($dir, false, $later_keys)['known'] === false, 'so with the key gone it says nothing');

// A record in a folder that is not a fork is a stray: a restore, a site copy
// or a failed removal left it. It is not read.
$dir = $make('stray', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$mark($dir, true);
$r = ForkRecord::of($dir, false, $later_keys);
check(!$r['known'], 'a record that would stand, in a folder whose manifest does not say false, is not read', json_encode($r));
$r = ForkRecord::keep($dir, $keys_file);
check(!$r['written'] && strpos($r['reason'], 'not a fork') !== false, 'and keep() writes nothing into a folder that is not a fork', $r['reason']);

$dir = $make('again', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$before = (string)file_get_contents($dir . '/' . ForkRecord::FILE_NAME);
$r = ForkRecord::keep($dir, $later_keys);
check($r['kept'] && !$r['written'] && (string)file_get_contents($dir . '/' . ForkRecord::FILE_NAME) === $before,
	'a fork whose mark is written false again keeps its record, byte for byte, whatever the keys are now');

section('Updates switched back on');

$dir = $make('back_on', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
check(ForkRecord::forget($dir) === true && !file_exists($dir . '/' . ForkRecord::FILE_NAME), 'forget() removes the record');
$mark($dir, true);
$v = PackageSignature::verify($dir, $keys_file);
check($v->signed(), 'and with the mark put back the package is `signed` again', $v->line());
check(ForkRecord::forget($dir) === true, 'forgetting where there is nothing is no failure');

section('The comparison agrees with the verifier');

// On a folder with the shipped mark and no record, and a list that names no
// excluded path: nothing differs exactly when verify() says signed, and
// otherwise the file verify() names is among the differences.
$cases = array(
	'agree_same'    => function ($d) {},
	'agree_changed' => function ($d) { file_put_contents($d . '/includes/Fixture.php', "<?php // x\n"); },
	'agree_added'   => function ($d) { file_put_contents($d . '/includes/Extra.php', "<?php\n"); },
	'agree_removed' => function ($d) { unlink($d . '/views/fixture.php'); },
);
foreach ($cases as $label => $change) {
	$dir = $make($label, $files);
	$change($dir);
	$v = PackageSignature::verify($dir, $keys_file);
	$r = ForkRecord::of($dir, true, $keys_file);
	$all = array_merge($r['changed'], $r['added'], $r['removed']);
	check($r['known'] && ($v->signed() ? $none_differ($r) : in_array((string)$v->file, $all, true)),
		$label . ': ' . $v->verdict, $lists($r));
}

section('Links are never read through or written through');

$dir = $make('record_link', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$outside = $work . '/outside_record';
rename($dir . '/' . ForkRecord::FILE_NAME, $outside);
symlink($outside, $dir . '/' . ForkRecord::FILE_NAME);
clearstatcache();
$outside_bytes = (string)file_get_contents($outside);
check(ForkRecord::of($dir, false, $later_keys)['known'] === false, 'a record that is a link is not a record, though it points at one that would stand');
$r = ForkRecord::keep($dir, $keys_file);
clearstatcache();
check($r['written'] && !is_link($dir . '/' . ForkRecord::FILE_NAME) && is_file($dir . '/' . ForkRecord::FILE_NAME),
	'keep() puts a real file where the link was');
check((string)file_get_contents($outside) === $outside_bytes, 'and what the link pointed at is untouched');
symlink($outside, $dir . '/dangling_or_not');
unlink($dir . '/' . ForkRecord::FILE_NAME);
symlink($outside, $dir . '/' . ForkRecord::FILE_NAME);
check(ForkRecord::forget($dir) === true && file_exists($outside), 'forget() removes a link and leaves its target');

$dir = $make('record_dir', $files);
$mark($dir, false);
mkdir($dir . '/' . ForkRecord::FILE_NAME);
$r = ForkRecord::keep($dir, $keys_file);
check(!$r['written'] && is_dir($dir . '/' . ForkRecord::FILE_NAME), 'a directory under the record\'s name is left, and nothing is written');
check(ForkRecord::forget($dir) === false, 'and forget() says it could not remove it');

// A listed file under a folder swapped for a link to a folder outside, which
// holds the same bytes. lstat() follows every part of a path but the last.
$dir = $make('folder_link', $files);
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
rename($dir . '/includes', $work . '/away_includes');
symlink($work . '/away_includes', $dir . '/includes');
clearstatcache();
$r = ForkRecord::of($dir, true, $keys_file);
check(in_array('includes/Fixture.php', $r['changed'], true) && !in_array('includes/Fixture.php', $r['removed'], true),
	'a listed file reached only through a link is changed, whatever is on the other side', $lists($r));
check(in_array('includes', $r['added'], true), 'and the link itself is an added entry', $lists($r));

section('An upload never brings its own record');

$dir = $make('forged', $files);
$mark($dir, false);
file_put_contents($dir . '/' . ForkRecord::FILE_NAME, json_encode(array(
	'format' => 1, 'name' => 'fixture', 'listing' => hash_file('sha256', $dir . '/' . PackageSignature::MANIFEST_NAME),
	'signed_by' => 'aaaaaaaaaaaa', 'package_version' => '9.9.9', 'release' => '9.9.9', 'core_commit' => null,
	'published_at' => null, 'recorded_at' => '2020-01-01T00:00:00Z')) . "\n");
check(ForkRecord::of($dir, false, $keys_file)['release'] === '9.9.9', 'a record somebody wrote for the right list would stand if it were left');
ForkRecord::forget($dir);
$r = ForkRecord::keep($dir, $keys_file);
check($r['written'] && $r['release'] === '0.8.537' && $r['package_version'] === '1.3.5' && $kept_file($dir)['release'] === '0.8.537',
	'forget() then keep(), as the installer does: the record is the site\'s own reading', json_encode($kept_file($dir)));

section('A replace carries the record');

// The copy an upload replaces, and the copy that replaces it: the same signed
// list, one file edited, the version raised, as a download, an edit and an
// upload leave it.
$old = $make('carry_old', $files);
$mark($old, false);
ForkRecord::keep($old, $keys_file);
$old_record = ForkRecord::of($old, false, $keys_file);
$old_doc = $kept_file($old);
$new_copy = function (string $label, bool $raise) use ($work, $old, $copy): string {
	$dir = $work . '/' . $label . '/public_html/plugins/fixture';
	$copy($old, $dir);
	@unlink($dir . '/' . ForkRecord::FILE_NAME);   // a download leaves it out
	file_put_contents($dir . '/logic/fixture_logic.php', "<?php // edited on a laptop\n");
	if ($raise) {
		file_put_contents($dir . '/plugin.json', str_replace('1.3.5', '1.4.0', (string)file_get_contents($dir . '/plugin.json')));
	}
	clearstatcache();
	return $dir;
};

$dir = $new_copy('carry_retired', true);
$r = ForkRecord::keep($dir, $later_keys);
check(!$r['written'] && !$r['known'], 'the key retired since: keep() can write nothing for the new copy', $r['reason']);
check(ForkRecord::carry($dir, $old_record) === true, 'carry() writes the old copy\'s record');
check($kept_file($dir) === $old_doc, 'whole: its release, version, key and date', json_encode($kept_file($dir)));
$r = ForkRecord::of($dir, true, $later_keys);
check($r['known'] && $r['kept'] && $r['release'] === '0.8.537' && $r['package_version'] === '1.3.5'
	&& $r['changed'] === array('logic/fixture_logic.php', 'plugin.json'),
	'so the edited fork still says what it started from', $lists($r));

// The key still held, and the old copy never had a record: of() read it
// today, with no key id and no date. keep()'s own values must stand.
$plain = $make('carry_plain_old', $files);
$plain_record = ForkRecord::of($plain, false, $keys_file);
check($plain_record['known'] && !$plain_record['kept'] && $plain_record['signed_by'] === null && $plain_record['recorded_at'] === null,
	'a copy with no kept record is read today, with no key id and no date', json_encode($plain_record['reason']));
$dir = $new_copy('carry_plain', false);
$mark($dir, false);
$r = ForkRecord::keep($dir, $keys_file);
$written = $kept_file($dir);
check($r['written'] && ForkRecord::carry($dir, $plain_record) === false && $kept_file($dir) === $written,
	'carry() has nothing to fill, and keep()\'s key id, date and version stand', json_encode($kept_file($dir)));
check($written['signed_by'] === PackageSignature::keyId($keys['public']) && $written['package_version'] === '1.3.5' && $written['recorded_at'] !== null,
	'which were all there', json_encode($written));

// The version raised: the new copy cannot prove the package's version, and
// the old record can. Only that field is filled.
$dir = $new_copy('carry_version', true);
$r = ForkRecord::keep($dir, $keys_file);
$written = $kept_file($dir);
check($r['written'] && $written['package_version'] === null, 'a raised version proves none', json_encode($written));
check(ForkRecord::carry($dir, $old_record) === true, 'carry() fills it');
$after = $kept_file($dir);
check($after['package_version'] === '1.3.5' && array_diff_key($after, array('package_version' => 1)) === array_diff_key($written, array('package_version' => 1)),
	'and nothing else of keep()\'s is touched', json_encode($after));

// Another list: nothing is the old copy's to say.
$dir = $make('carry_other', array_merge($files, array('includes/Fixture.php' => "<?php class Fixture { /* another release */ }\n")));
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$written = $kept_file($dir);
check(ForkRecord::carry($dir, $old_record) === false && $kept_file($dir) === $written, 'a copy with another list takes nothing from the old one');
$dir = $new_copy('carry_not_fork', false);
$mark($dir, true);
check(ForkRecord::carry($dir, $old_record) === false && !file_exists($dir . '/' . ForkRecord::FILE_NAME), 'and nothing is carried into a folder that is not a fork');
check(ForkRecord::carry($new_copy('carry_unknown', false), ForkRecord::of($work . '/no_such_folder')) === false, 'nor from a copy whose starting point was not known');

section('A folder the list leaves out, and a folder only named like a file it leaves out');

$dir = $make('left_out', $files);
mkdir($dir . '/node_modules/pkg', 0770, true);
file_put_contents($dir . '/node_modules/pkg/index.js', 'x');
mkdir($dir . '/.gitignore');
file_put_contents($dir . '/.gitignore/hidden.php', "<?php // code\n");
$mark($dir, false);
ForkRecord::keep($dir, $keys_file);
$r = ForkRecord::of($dir, true, $keys_file);
check($r['added'] === array('.gitignore/hidden.php') && $r['not_read'] === array() && $r['changed'] === array(),
	'node_modules/ is passed over; a folder named .gitignore is not, and the file in it is added', $lists($r));

section('What cannot be read is said');

if ($not_root) {
	$dir = $make('unreadable_file', $files);
	$mark($dir, false);
	ForkRecord::keep($dir, $keys_file);
	chmod($dir . '/includes/Fixture.php', 0000);
	$r = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/includes/Fixture.php', 0644);
	check($r['not_read'] === array('includes/Fixture.php') && $r['changed'] === array() && $r['removed'] === array(),
		'a file that cannot be read is not read, and is in no other list', $lists($r));

	$dir = $make('closed_folder', $files);
	$mark($dir, false);
	ForkRecord::keep($dir, $keys_file);
	chmod($dir . '/includes', 0000);
	$r = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/includes', 0755);
	check($r['known'] && $r['not_read'] === array('includes/', 'includes/Fixture.php') && $r['removed'] === array(),
		'a folder that cannot be entered: nothing is thrown, and its listed file is not read, not removed', $lists($r));

	$dir = $make('listable_only', $files);
	$mark($dir, false);
	ForkRecord::keep($dir, $keys_file);
	chmod($dir . '/includes', 0444);
	$r = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/includes', 0755);
	check($r['not_read'] === array('includes/', 'includes/Fixture.php') && $r['removed'] === array() && $r['added'] === array(),
		'a folder that can be listed and not entered is the same', $lists($r));

	$dir = $make('enterable_only', $files);
	file_put_contents($dir . '/includes/Fixture.php', "<?php // changed\n");
	$mark($dir, false);
	ForkRecord::keep($dir, $keys_file);
	chmod($dir . '/includes', 0111);
	$r = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/includes', 0755);
	check($r['changed'] === array('includes/Fixture.php') && $r['not_read'] === array('includes/'),
		'a folder that can be entered and not listed: its listed file is compared, and the folder is not read', $lists($r));

	// A folder the signed list leaves out whole is not entered, so one that
	// cannot be entered is no gap; a file under it is never added.
	$dir = $make('closed_left_out', $files);
	mkdir($dir . '/cache');
	file_put_contents($dir . '/cache/page.html', 'x');
	$mark($dir, false);
	ForkRecord::keep($dir, $keys_file);
	$open = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/cache', 0000);
	$r = ForkRecord::of($dir, true, $keys_file);
	chmod($dir . '/cache', 0755);
	check($none_differ($open) && $none_differ($r),
		'a folder the list leaves out whole (cache/) is not entered: open or closed, nothing in it is added or not read', $lists($r));

	$dir = $make('truly_removed', $files);
	unlink($dir . '/includes/Fixture.php');
	rmdir($dir . '/includes');
	$mark($dir, false);
	$r = ForkRecord::of($dir, true, $keys_file);
	check($r['removed'] === array('includes/Fixture.php') && $r['not_read'] === array(),
		'a listed file whose folder is gone is removed', $lists($r));
} else {
	harness_skip('unreadable files and folders', 'root reads everything, so only as another user');
}

section('A listed file is looked up by name');

// A list written by hand that names a path the exclusion rule names. The
// verifier passes over the file before it marks it seen, and calls it absent.
$dir = $work . '/by_name/public_html/plugins/fixture';
mkdir($dir . '/cache', 0770, true);
file_put_contents($dir . '/plugin.json', $files['plugin.json']);
file_put_contents($dir . '/cache/x.php', "<?php // shipped\n");
$body = hash_file('sha256', $dir . '/cache/x.php') . '  public_html/plugins/fixture/cache/x.php' . "\n"
	. hash_file('sha256', $dir . '/plugin.json') . '  public_html/plugins/fixture/plugin.json' . "\n";
file_put_contents($dir . '/' . PackageSignature::MANIFEST_NAME, $body);
file_put_contents($dir . '/' . PackageSignature::SIGNATURE_NAME, base64_encode(sodium_crypto_sign_detached($body, $keys['secret'])) . "\n");
check(PackageSignature::excluded('public_html/plugins/fixture/cache/x.php'), 'the path is one the exclusion rule names');
$v = PackageSignature::verify($dir, $keys_file);
check($v->verdict === PackageSignature::MISSING_FILE, 'the verifier calls the file absent, though it is there', $v->line());
$r = ForkRecord::of($dir, true, $keys_file);
check($r['known'] && $none_differ($r), 'looked up by name, it is there with the listed bytes: no difference', $lists($r) . ' ' . $r['reason']);
file_put_contents($dir . '/cache/unlisted.php', "<?php // local\n");
$r = ForkRecord::of($dir, true, $keys_file);
check($r['added'] === array(), 'a file the list does not name, under an excluded path, is not called added', $lists($r));
file_put_contents($dir . '/cache/x.php', "<?php // changed here\n");
$r = ForkRecord::of($dir, true, $keys_file);
check($r['changed'] === array('cache/x.php'), 'the listed file there, changed, is a changed file', $lists($r));
unlink($dir . '/cache/x.php');
clearstatcache();
$r = ForkRecord::of($dir, true, $keys_file);
check($r['removed'] === array('cache/x.php'), 'and removed, a removed one', $lists($r));

section('Each question is asked afresh');

// The installer asks about the copy it replaces and then the new one at the
// same path. An answer kept per folder would be the old copy's.
$slot = $work . '/slot/public_html/plugins/fixture';
mkdir($slot, 0770, true);
file_put_contents($slot . '/plugin.json', "{\"name\": \"fixture\", \"version\": \"0.1.0\", \"receives_upgrades\": false}\n");
check(ForkRecord::of($slot, false, $keys_file)['known'] === false, 'a copy with no list is not known');
harness_remove_tree($slot);
$copy($make('slot_source', $files), $slot);
clearstatcache();
$r = ForkRecord::of($slot, false, $keys_file);
check($r['known'] && $r['release'] === '0.8.537', 'a listed copy put at the same path is', json_encode($r['reason']));

section('The mark and the record are written together');

// The mark's one writer, pointed at a fixture folder.
$writer = new class extends PluginManager {
	public $dir = '';
	protected function getExtensionPath($name) { return $this->dir; }
};
$dir = $make('writer', $files);
$writer->dir = $dir;
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
$doc = $kept_file($dir);
check(is_array($doc) && $doc['release'] === '0.8.537' && $doc['package_version'] === '1.3.5',
	'updates switched off: the record is there with the mark', json_encode($doc));
$before = (string)file_get_contents($dir . '/' . ForkRecord::FILE_NAME);
$writer->writeManifestReceivesUpgrades('fixture', false, $later_keys);
check((string)file_get_contents($dir . '/' . ForkRecord::FILE_NAME) === $before,
	'switched off again on a fork: the record is left as it is');
$writer->writeManifestReceivesUpgrades('fixture', true, $keys_file);
$v = PackageSignature::verify($dir, $keys_file);
check(!file_exists($dir . '/' . ForkRecord::FILE_NAME) && $v->signed(),
	'updates switched back on: the record is gone and the package is `signed` again', $v->line());

// A record lying in a folder that is not a fork, for the right list, saying
// something untrue. Making the fork must not leave it standing.
$dir = $make('writer_stray', $files);
$writer->dir = $dir;
file_put_contents($dir . '/' . ForkRecord::FILE_NAME, json_encode(array(
	'format' => 1, 'name' => 'fixture', 'listing' => hash_file('sha256', $dir . '/' . PackageSignature::MANIFEST_NAME),
	'signed_by' => null, 'package_version' => '9.9.9', 'release' => '9.9.9', 'core_commit' => null,
	'published_at' => null, 'recorded_at' => '2020-01-01T00:00:00Z')) . "\n");
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
check(($kept_file($dir)['release'] ?? null) === '0.8.537', 'a stray record is forgotten when the fork is made, and the site writes its own', json_encode($kept_file($dir)));
$dir = $make('writer_stray_untrusted', $files);
$writer->dir = $dir;
file_put_contents($dir . '/' . ForkRecord::FILE_NAME, json_encode(array(
	'format' => 1, 'name' => 'fixture', 'listing' => hash_file('sha256', $dir . '/' . PackageSignature::MANIFEST_NAME),
	'release' => '9.9.9')) . "\n");
$writer->writeManifestReceivesUpgrades('fixture', false, $later_keys);
check(!file_exists($dir . '/' . ForkRecord::FILE_NAME) && ForkRecord::of($dir, false, $later_keys)['known'] === false,
	'and where the list is not trusted today, the stray is gone and nothing stands in its place');

// A manifest with no mark in it: the writer adds the member and writes the
// whole manifest again, by its other path. The record is kept there too.
$bare = $files;
$bare['plugin.json'] = "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\"\n}\n";
$dir = $make('writer_no_mark', $bare);
$writer->dir = $dir;
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
$doc = $kept_file($dir);
check(is_array($doc) && $doc['release'] === '0.8.537' && ForkRecord::of($dir, false, $later_keys)['known'] === true,
	'a manifest with no mark: the mark is added and the record is kept with it', json_encode($doc));
$dir = $make('writer_no_mark_on', $bare);
$writer->dir = $dir;
file_put_contents($dir . '/' . ForkRecord::FILE_NAME, "{}\n");
$writer->writeManifestReceivesUpgrades('fixture', true, $keys_file);
check(!file_exists($dir . '/' . ForkRecord::FILE_NAME), 'and written true there, a record lying in the folder is removed');

check(AbstractExtensionManager::manifestWithMark($files['plugin.json'], false) === str_replace('true', 'false', $files['plugin.json'])
	&& AbstractExtensionManager::manifestWithMark("{\"name\": \"x\"}", false) === null,
	'the mark is set in place, every other byte kept, and a manifest with no mark has none to set');

section('A replace at one path, in the installer\'s order');

// The installer's own steps, on one path: read the old copy's record, move
// the copy aside, place the upload, forget what it brought, write the mark,
// carry. The key was retired between the fork and the upload.
$path = $work . '/in_place/public_html/plugins/fixture';
$copy($make('in_place_source', $files), $path);
$writer->dir = $path;
$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
$first = $kept_file($path);
$upload = $work . '/in_place_upload/fixture';
$copy($path, $upload);
unlink($upload . '/' . ForkRecord::FILE_NAME);
file_put_contents($upload . '/views/fixture.php', "<?php // edited\n");
file_put_contents($upload . '/plugin.json', str_replace('1.3.5', '1.4.0', (string)file_get_contents($upload . '/plugin.json')));
// The upload brings a record of its own for the same list, saying something untrue.
file_put_contents($upload . '/' . ForkRecord::FILE_NAME, json_encode(array_merge($first, array('release' => '9.9.9'))) . "\n");

$old_record = ForkRecord::of($path, false, $later_keys);
rename($path, $path . '.replaced.20261225000000');
$copy($upload, $path);
clearstatcache();
ForkRecord::forget($path);
$writer->writeManifestReceivesUpgrades('fixture', false, $later_keys);
check(!file_exists($path . '/' . ForkRecord::FILE_NAME), 'the upload\'s own record is gone, and with the key retired the mark\'s writer has none to write');
check(ForkRecord::carry($path, $old_record) === true && $kept_file($path) === $first,
	'the record the site held for the copy it replaced is carried, byte for byte in its fields', json_encode($kept_file($path)));
$r = ForkRecord::of($path, true, $later_keys);
check($r['known'] && $r['kept'] && ForkRecord::sentence($r) === 'started from 1.3.5, release 0.8.537'
	&& $r['changed'] === array('plugin.json', 'views/fixture.php'),
	'and the new copy says what it started from and what was changed', ForkRecord::sentence($r) . ' ' . $lists($r));

section('A download leaves the record out');

if (extension_loaded('zip')) {
	$dir = $make('download', $files);
	$writer->dir = $dir;
	$writer->writeManifestReceivesUpgrades('fixture', false, $keys_file);
	$zip_path = $writer->exportZip('fixture');
	$zip = new ZipArchive();
	$entries = array();
	if ($zip->open($zip_path) === true) {
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$entries[] = (string)$zip->getNameIndex($i);
		}
		$zip->close();
	}
	@unlink($zip_path);
	check(file_exists($dir . '/' . ForkRecord::FILE_NAME) && !in_array('fixture/' . ForkRecord::FILE_NAME, $entries, true),
		'the record is on disk and not in the ZIP', json_encode($entries));
	check(in_array('fixture/' . PackageSignature::MANIFEST_NAME, $entries, true) && in_array('fixture/RELEASE_STATEMENT', $entries, true)
		&& in_array('fixture/plugin.json', $entries, true),
		'the signed list, the statement and the files still are', json_encode($entries));
} else {
	harness_skip('the download ZIP', 'the zip extension is not loaded');
}

section('The line on a transcript, just after the mark');

$dir = $make('transcript', $files);
$mark($dir, false);
$r = ForkRecord::of($dir, false, $keys_file);
check($r['known'] && !$r['kept'] && ForkRecord::transcript($r) === 'started from 1.3.5, release 0.8.537 (not kept: FORK_RECORD could not be written)',
	'known and not kept: the record could not be written, and the line says so', ForkRecord::transcript($r));
ForkRecord::keep($dir, $keys_file);
check(ForkRecord::transcript(ForkRecord::of($dir, false, $keys_file)) === 'started from 1.3.5, release 0.8.537', 'kept: the sentence alone');
$r = ForkRecord::of($work . '/unsigned/public_html/plugins/fixture', false, $keys_file);
check(strpos(ForkRecord::transcript($r), 'starting version not known: ') === 0 && strlen(ForkRecord::transcript($r)) > 30,
	'not known: the sentence and the reason', ForkRecord::transcript($r));

section('The words on the pages');

$r = ForkRecord::of($make('words', $files), true, $keys_file);
check(ForkRecord::counts($r) === 'no files changed', 'nothing differs', ForkRecord::counts($r));
check(ForkRecord::counts(array_merge($r, array('changed' => array('a', 'b'), 'added' => array('c'), 'removed' => array('d')))) === '2 files changed, 1 added, 1 removed',
	'changed, added and removed are counted');
check(ForkRecord::counts(array_merge($r, array('added' => array('c'), 'not_read' => array('x/')))) === '1 file added, 1 not read',
	'the first count carries the noun, and what was not read is said');
check(ForkRecord::counts(ForkRecord::of($work . '/words/public_html/plugins/fixture', false, $keys_file)) === ''
	&& ForkRecord::counts(ForkRecord::of($work . '/no_such_folder')) === '',
	'no count where the files were not compared, or nothing is known');
$html = PackageInstallPage::fork_record_html(array_merge($r, array('added' => array('views/<script>x.php'), 'changed' => array('a&b.php'))));
check(strpos($html, 'started from 1.3.5, release 0.8.537') !== false && strpos($html, '<details>') !== false
	&& strpos($html, '1 file changed, 1 added') !== false,
	'the line under the badge: the sentence, then the counts opening to the names', $html);
check(strpos($html, '<script>') === false && strpos($html, 'views/&lt;script&gt;x.php') !== false && strpos($html, 'a&amp;b.php') !== false,
	'a file\'s name is text, never markup', $html);
$html = PackageInstallPage::fork_record_html(array_merge($r, array('release' => '<b>9</b>', 'package_version' => '"><i>')));
check(strpos($html, '<b>') === false && strpos($html, '<i>') === false && strpos($html, '&lt;b&gt;9&lt;/b&gt;') !== false,
	'nor is a version or a release a record holds', $html);
$html = PackageInstallPage::fork_record_html(ForkRecord::of($work . '/unsigned/public_html/plugins/fixture', true, $keys_file));
check(strpos($html, 'starting version not known') !== false && strpos($html, 'title="') !== false && strpos($html, '<details>') === false,
	'a fork with no starting point says so, with the reason on hover and no list', $html);
$html = PackageInstallPage::fork_record_html($r);
check(strpos($html, 'no files changed') !== false && strpos($html, '<details>') === false, 'nothing changed: said, with nothing to open', $html);

section('A theme');

$dir = $make('theme', array(
	'theme.json'        => "{\n  \"name\": \"fixture\",\n  \"version\": \"2.0.1\",\n  \"receives_upgrades\": true\n}\n",
	'views/index.php'   => "<?php // theme view\n",
	'RELEASE_STATEMENT' => $statement,
), 'theme');
$mark($dir, false, 'theme.json');
$r = ForkRecord::keep($dir, $keys_file);
check($r['written'] && $r['type'] === 'theme' && $r['package_version'] === '2.0.1' && $r['release'] === '0.8.537',
	'a theme fork is recorded from theme.json', json_encode($r['reason']));
check($none_differ(ForkRecord::of($dir, true, $keys_file)), 'and nothing differs');

// A list that is not this folder's: the name the list describes is another.
$dir = $work . '/renamed/public_html/plugins/other';
$copy($make('renamed_source', $files), $dir);
$r = ForkRecord::of($dir, false, $keys_file);
check(!$r['known'] && $r['reason'] !== '', 'a list that describes a folder of another name says nothing of this one', $r['reason']);

section('The security fixes a fork lacks');

// What its source lists against what its own manifest lists. No number is
// compared: this fork started from 1.3.5 and the fix is marked 0.8.7.
$published = array('0.8.7' => 'A booking could be read without signing in', '0.8.9' => 'A second hole');
$lacking = $work . '/lacks/plugin_none';
@mkdir($lacking, 0755, true);
file_put_contents($lacking . '/plugin.json', "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\",\n  \"receives_upgrades\": false\n}\n");
$l = ForkRecord::lacks($lacking, 'plugin', $published);
check($l['known'] === true && $l['missing'] === $published && $l['reason'] === '', 'a fork whose manifest has no security_fixes key lacks every fix its source lists',
	json_encode($l));
check(ForkRecord::lacksSummary($l) === '0.8.7, 0.8.9', 'in a few words: the versions', ForkRecord::lacksSummary($l));

$some = $work . '/lacks/plugin_some';
@mkdir($some, 0755, true);
file_put_contents($some . '/plugin.json', json_encode(array('name' => 'fixture', 'version' => '1.3.5', 'receives_upgrades' => false,
	'security_fixes' => array('0.8.7' => 'Made by hand here'))));
$l = ForkRecord::lacks($some, 'plugin', $published);
check($l['known'] === true && $l['missing'] === array('0.8.9' => 'A second hole'), 'a fix the fork lists, in its owner\'s own words, is not lacking', json_encode($l));
file_put_contents($some . '/plugin.json', json_encode(array('name' => 'fixture', 'version' => '1.3.5', 'receives_upgrades' => false,
	'security_fixes' => array('0.8.7' => 'x', '0.8.9' => 'y'))));
$l = ForkRecord::lacks($some, 'plugin', $published);
check($l['known'] === true && $l['missing'] === array() && ForkRecord::lacksSummary($l) === 'none', 'a fork that lists them all lacks none');
check(ForkRecord::lacks($lacking, 'plugin', array())['known'] === true && ForkRecord::lacksSummary(ForkRecord::lacks($lacking, 'plugin', array())) === 'none',
	'a source that lists none: none, and that is known');

$l = ForkRecord::lacks($lacking, 'plugin', null, 'the upgrade source did not say');
check($l['known'] === false && $l['missing'] === array() && $l['reason'] === 'the upgrade source did not say' && ForkRecord::lacksSummary($l) === 'not known',
	'what the source did not say is not known, never none');
check(ForkRecord::lacks($lacking, 'plugin', null)['reason'] !== '', 'and not known always carries a reason');

$broken = $work . '/lacks/plugin_broken';
@mkdir($broken, 0755, true);
file_put_contents($broken . '/plugin.json', '{ not json');
$l = ForkRecord::lacks($broken, 'plugin', $published);
check($l['known'] === false && strpos($l['reason'], 'plugin.json could not be read') !== false, 'a manifest that is not JSON: not known, and it says which file', json_encode($l));
$l = ForkRecord::lacks($work . '/lacks/no_such_folder', 'theme', $published);
check($l['known'] === false && strpos($l['reason'], 'theme.json could not be read') !== false, 'a theme is read from theme.json');

section('The line under the badge for the fixes it lacks');

$html = PackageInstallPage::fork_security_html(ForkRecord::lacks($lacking, 'plugin', $published), 'plugin');
check(strpos($html, 'Security fixes published for this plugin that this copy does not list:') !== false
	&& strpos($html, '0.8.7, A booking could be read without signing in') !== false && strpos($html, '0.8.9, A second hole') !== false,
	'each fix is listed, version then line', $html);
check(strpos(PackageInstallPage::fork_security_html(ForkRecord::lacks($lacking, 'theme', $published), 'theme'), 'not known') !== false,
	'a theme folder with no theme.json: not known');
check(strpos(PackageInstallPage::fork_security_html(array('known' => true, 'missing' => $published, 'reason' => ''), 'theme'), 'published for this theme') !== false,
	'a theme is called a theme');
check(PackageInstallPage::fork_security_html(ForkRecord::lacks($some, 'plugin', $published), 'plugin') === '', 'none lacking: nothing is added to the row');
$html = PackageInstallPage::fork_security_html(ForkRecord::lacks($lacking, 'plugin', null, 'the list is from 2026-10-01, "too old"'), 'plugin');
check(strpos($html, 'Security fixes this copy does not list: not known') !== false && strpos($html, 'title="the list is from 2026-10-01, &quot;too old&quot;"') !== false,
	'not known is said, with the reason on hover', $html);
$html = PackageInstallPage::fork_security_html(array('known' => true, 'reason' => '',
	'missing' => array('0.8.7' => '<script>alert(1)</script>', '"><b>' => 'a & b')), 'plugin');
check(strpos($html, '<script>') === false && strpos($html, '<b>') === false && strpos($html, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false
	&& strpos($html, 'a &amp; b') !== false, 'a version or a line holding markup is shown as text', $html);

harness_finish();
