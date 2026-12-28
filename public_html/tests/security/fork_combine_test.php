<?php
/** @joinery-test
 * name: fork_combine
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * Joinery's new copy of a package, combined into a local fork
 * (fork_combine_on_deploy.md WP1: the rule, D3 to D5).
 *
 * A fork is the site's own changed copy of a plugin Joinery ships. At an
 * upgrade every file is decided from three copies: the fork's, Joinery's new
 * one, and the one the fork started from. These checks hold ForkCombine to
 * the rule: a file only one side changed is that side's, a file both changed
 * is combined line by line, one clash holds the whole package and leaves the
 * fork byte for byte as it was, and nothing is read or written through a link.
 *
 * The rule reads lists and never asks who signed them (its caller does), so
 * the fixtures carry a list and no signature. Nothing calls the class yet.
 *
 * Not run here: the root path, where diff3 and php -l run under the account
 * joinery-combine through setpriv. Its command is checked as text.
 *
 * Run: php tests/run.php --only=tests/security/fork_combine_test.php
 *
 * @version 1.1 - what a program wrote is believed only when it ended well and was read to its end; a staged file is
 *                believed only by its list, at the plan and at the write; starting bytes for the manifest only by
 *                their hash; a folder in the place of a shipped file; short tags off for the syntax check
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

// Modes matter here (the run's folder, a stand-in program), so the fixtures
// are in the scratch folder the permission sweep leaves alone.
$work = harness_owned_scratch_dir('fork_combine');
$not_root = function_exists('posix_geteuid') && posix_geteuid() !== 0;
$tmp = $work . '/tmp';
mkdir($tmp, 0700);
$options = array('tmp' => $tmp);
$root_path = 'public_html/plugins/fixture';
$shipped = array(PackageSignature::MANIFEST_NAME, PackageSignature::SIGNATURE_NAME, PackageSignature::STATEMENT_NAME);

/** A PHP file of numbered comment lines; $changes replaces whole lines by number. */
$text = function (string $tag, array $changes = array(), int $count = 12): string {
	$lines = array('<?php');
	for ($i = 2; $i <= $count; $i++) {
		$lines[] = "// $tag line $i";
	}
	foreach ($changes as $number => $line) {
		$lines[$number - 1] = $line;
	}
	return implode("\n", $lines) . "\n";
};
/** Every file below $dir, by path: its sha256, or where a link points. Follows no link. */
$snap = function (string $dir, string $under = '') use (&$snap): array {
	$out = array();
	foreach (scandir($under === '' ? $dir : $dir . '/' . $under) as $name) {
		if ($name === '.' || $name === '..') continue;
		$sub = $under === '' ? $name : $under . '/' . $name;
		if (is_link($dir . '/' . $sub)) {
			$out[$sub] = 'link:' . readlink($dir . '/' . $sub);
		} elseif (is_dir($dir . '/' . $sub)) {
			$out += $snap($dir, $sub);
			$out[$sub . '/'] = 'folder';
		} else {
			$out[$sub] = hash_file('sha256', $dir . '/' . $sub);
		}
	}
	ksort($out);
	return $out;
};
/** The list a publish writes: every file but the list and its signature, by its path from the site root. */
$write_list = function (string $dir) use ($snap, $root_path): void {
	$lines = array();
	foreach ($snap($dir) as $sub => $hash) {
		if ($hash !== 'folder' && !PackageSignature::excluded($root_path . '/' . $sub)) {
			$lines[] = $hash . '  ' . $root_path . '/' . $sub;
		}
	}
	file_put_contents($dir . '/' . PackageSignature::MANIFEST_NAME, implode("\n", $lines) . "\n");
};
/** A package as a release ships it, under a throwaway site root; returns the package folder. */
$package = function (string $label, array $files, string $release) use ($work, $write_list): string {
	$dir = $work . '/' . $label . '/' . 'public_html/plugins/fixture';
	foreach ($files as $rel => $bytes) {
		@mkdir(dirname($dir . '/' . $rel), 0700, true);
		file_put_contents($dir . '/' . $rel, $bytes);
	}
	file_put_contents($dir . '/' . PackageSignature::STATEMENT_NAME, "the statement of release $release\n");
	$write_list($dir);
	file_put_contents($dir . '/' . PackageSignature::SIGNATURE_NAME, "the signature of release $release\n");
	return $dir;
};
$copy = function (string $from, string $to) use (&$copy): void {
	@mkdir($to, 0700, true);
	foreach (scandir($from) as $name) {
		if ($name === '.' || $name === '..') continue;
		if (is_dir($from . '/' . $name)) {
			$copy($from . '/' . $name, $to . '/' . $name);
		} else {
			copy($from . '/' . $name, $to . '/' . $name);
		}
	}
};
/** A fork of $from: its copy with the mark written in place and a record beside it, then $edit. */
$fork = function (string $label, string $from, ?callable $edit = null) use ($work, $copy): string {
	$dir = $work . '/' . $label . '/fixture';
	$copy($from, $dir);
	$manifest = (string)file_get_contents($dir . '/plugin.json');
	file_put_contents($dir . '/plugin.json', preg_replace('/("receives_upgrades"\s*:\s*)(true|false)/', '${1}false', $manifest, 1));
	file_put_contents($dir . '/' . ForkCombine::RECORD_NAME, "{\"format\": 1}\n");
	if ($edit !== null) {
		$edit($dir);
	}
	clearstatcache();
	return $dir;
};
/** The starting copy's bytes, as the caller of plan() hands them over. */
$start_of = function (string $dir): callable {
	return function (string $sub) use ($dir): ?string {
		return (!is_link($dir . '/' . $sub) && is_file($dir . '/' . $sub)) ? (string)file_get_contents($dir . '/' . $sub) : null;
	};
};
$whys = function (array $plan): array {
	$out = array();
	foreach ($plan['clashes'] as $clash) {
		$out[$clash['path']] = $clash['why'];
	}
	ksort($out);
	return $out;
};
$no_run_folder_left = function () use ($tmp): bool {
	return array_values(array_diff(scandir($tmp), array('.', '..'))) === array();
};

$manifest0 = "{\n  \"name\": \"fixture\",\n  \"version\": \"1.3.5\",\n  \"description\": \"A fixture\",\n"
	. "  \"requires\": {\"core\": \"0.8\"},\n  \"security_fixes\": {\"1.3.0\": \"an old fix\"},\n  \"receives_upgrades\": true\n}\n";

$start = $package('start', array(
	'plugin.json'          => $manifest0,
	'keep/mine.php'        => $text('keep'),
	'take/theirs.php'      => $text('take'),
	'same/both.php'        => $text('same'),
	'merge/both.php'       => $text('merge'),
	'gone/theirs.php'      => $text('gone'),
	'old/both_removed.php' => $text('old'),
	'mine_removed.php'     => $text('mine removed'),
	'bin/tool.bin'         => "\x7fELF\0\0one",
	'shape'                => "a file that becomes a folder\n",
	'fold/a.php'           => $text('fold a'),
	'fold/b.php'           => $text('fold b'),
), '0.8.816');
$new = $package('new', array(
	'plugin.json'          => $manifest0,
	'keep/mine.php'        => $text('keep'),
	'take/theirs.php'      => $text('take', array(6 => '// take line 6, by Joinery')),
	'same/both.php'        => $text('same', array(4 => '// same line 4, the same change')),
	'merge/both.php'       => $text('merge', array(11 => '// merge line 11, by Joinery')),
	'mine_removed.php'     => $text('mine removed'),
	'bin/tool.bin'         => "\x7fELF\0\0two",
	'shape/inner.php'      => $text('inner'),
	'fold'                 => "a folder that became a file\n",
	'added/theirs.php'     => $text('added'),
	'added/same.php'       => $text('added same'),
), '0.8.830');
$merged_text = $text('merge', array(2 => '// merge line 2, changed here', 11 => '// merge line 11, by Joinery'));

section('Each file is decided from the three copies');

$all_rows = function (string $dir) use ($text, $new): void {
	file_put_contents($dir . '/keep/mine.php', $text('keep', array(3 => '// keep line 3, changed here')));
	copy($new . '/same/both.php', $dir . '/same/both.php');
	file_put_contents($dir . '/merge/both.php', $text('merge', array(2 => '// merge line 2, changed here')));
	unlink($dir . '/old/both_removed.php');
	unlink($dir . '/mine_removed.php');
	mkdir($dir . '/added');
	copy($new . '/added/same.php', $dir . '/added/same.php');
	mkdir($dir . '/mine');
	file_put_contents($dir . '/mine/extra.php', $text('extra'));
	mkdir($dir . '/cache');
	file_put_contents($dir . '/cache/x.tmp', "the site's own cache\n");
};
$dir = $fork('rows', $start, $all_rows);
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'combined' && $plan['clashes'] === array(), 'a fork with no clash is combined', json_encode($plan['clashes']));
check($snap($dir) === $before, 'the plan wrote nothing into the fork');
check($no_run_folder_left(), 'and left no folder of its own behind');
$does = array();
foreach ($plan['actions'] as $sub => $action) {
	$does[$sub] = $action['do'];
}
ksort($does);
check($does === array(
	'RELEASE_MANIFEST' => 'take', 'RELEASE_MANIFEST.sig' => 'take', 'RELEASE_STATEMENT' => 'take',
	'added/theirs.php' => 'take', 'bin/tool.bin' => 'take', 'fold' => 'take', 'fold/a.php' => 'remove', 'fold/b.php' => 'remove',
	'gone/theirs.php' => 'remove', 'merge/both.php' => 'write', 'shape' => 'remove', 'shape/inner.php' => 'take',
	'take/theirs.php' => 'take',
), 'every path it changes, and no other', json_encode($does));
check($plan['taken'] === 9 && $plan['kept'] === 3 && $plan['merged'] === array('merge/both.php'),
	'9 of Joinery\'s changes carried over, 3 of the site\'s kept, 1 file combined from both',
	json_encode(array($plan['taken'], $plan['kept'], $plan['merged'])));
check($plan['type'] === 'plugin' && $plan['name'] === 'fixture' && $plan['manifest'] === 'plugin.json'
	&& $plan['from']['listing'] === hash_file('sha256', $start . '/RELEASE_MANIFEST')
	&& $plan['with']['listing'] === hash_file('sha256', $new . '/RELEASE_MANIFEST')
	&& $plan['with']['subject'] === PackageSignature::statementSubject((string)file_get_contents($new . '/RELEASE_MANIFEST'))
	&& $plan['from']['subject'] !== $plan['with']['subject'],
	'the plan names the package, the list it started from and the list it is combined with');

$applied = ForkCombine::apply($plan, $dir);
clearstatcache();
check($applied['applied'] === true && $applied['reason'] === '', 'the plan is written into the work folder', json_encode($applied));
$after = $snap($dir);
check(file_get_contents($dir . '/take/theirs.php') === file_get_contents($new . '/take/theirs.php'),
	'a file only Joinery changed is Joinery\'s new one');
check(file_get_contents($dir . '/keep/mine.php') === $text('keep', array(3 => '// keep line 3, changed here')),
	'a file only the site changed stays the site\'s');
check(file_get_contents($dir . '/merge/both.php') === $merged_text, 'a file both changed apart holds both changes', (string)file_get_contents($dir . '/merge/both.php'));
check(file_get_contents($dir . '/same/both.php') === file_get_contents($new . '/same/both.php'), 'a file both changed the same way is that file');
check(!file_exists($dir . '/gone/theirs.php') && !file_exists($dir . '/gone'), 'a file Joinery removed is removed, and its emptied folder with it');
check(!file_exists($dir . '/old/both_removed.php') && !file_exists($dir . '/mine_removed.php'),
	'a file removed here stays removed, whether Joinery removed it too or left it alone');
check(file_get_contents($dir . '/added/theirs.php') === file_get_contents($new . '/added/theirs.php')
	&& file_get_contents($dir . '/bin/tool.bin') === "\x7fELF\0\0two", 'a file Joinery added is there, and a program it changed is its new one');
check(file_get_contents($dir . '/mine/extra.php') === $text('extra') && file_get_contents($dir . '/cache/x.tmp') === "the site's own cache\n",
	'a file added here stays, and so does a file the lists leave out');
check(is_dir($dir . '/shape') && file_get_contents($dir . '/shape/inner.php') === $text('inner'),
	'a file Joinery replaced with a folder of its name is that folder');
check(is_file($dir . '/fold') && file_get_contents($dir . '/fold') === "a folder that became a file\n",
	'a folder Joinery replaced with a file of its name is that file');
$same_three = true;
foreach ($shipped as $name) {
	$same_three = $same_three && file_get_contents($dir . '/' . $name) === file_get_contents($new . '/' . $name);
}
check($same_three, 'the three shipped files are Joinery\'s new ones');
check($after['plugin.json'] === $before['plugin.json'] && $after[ForkCombine::RECORD_NAME] === $before[ForkCombine::RECORD_NAME],
	'Joinery left the manifest alone, so the fork\'s stays; the record is not this class\'s to touch');
$temps = array_filter(array_keys($after), function ($sub) { return substr($sub, -4) === '.tmp' && $sub !== 'cache/x.tmp'; });
check($temps === array(), 'no half-written file is left', json_encode(array_values($temps)));
$again = ForkCombine::plan($dir, $new, null, $options);
check($again['outcome'] === 'unchanged' && $again['actions'] === array() && $again['clashes'] === array(),
	'asked again, the combined fork starts from Joinery\'s new copy and there is nothing left to take',
	json_encode(array($again['outcome'], array_keys($again['actions']), $again['clashes'])));
$evil = array('outcome' => 'combined', 'clashes' => array(), 'new_dir' => $new,
	'actions' => array('../outside_the_package.php' => array('do' => 'write', 'bytes' => "<?php\n", 'was' => 'absent')));
$applied = ForkCombine::apply($evil, $dir);
check($applied['applied'] === false && !file_exists(dirname($dir) . '/outside_the_package.php'), 'a plan naming a path outside the package is refused', json_encode($applied));

section('A clash holds the whole package');

$dir = $fork('clashes', $start, function (string $dir) use ($text): void {
	unlink($dir . '/take/theirs.php');                                                                  // removed here, changed by Joinery
	file_put_contents($dir . '/gone/theirs.php', $text('gone', array(5 => '// gone line 5, changed here')));   // changed here, removed by Joinery
	mkdir($dir . '/added');
	file_put_contents($dir . '/added/theirs.php', $text('added here'));                                  // added by both
	file_put_contents($dir . '/merge/both.php', $text('merge', array(11 => '// merge line 11, changed here'))); // the same line
});
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $plan['actions'] === array(), 'the package is held, with nothing to apply', json_encode($plan['outcome']));
check($whys($plan) === array('added/theirs.php' => 'added_by_both', 'gone/theirs.php' => 'removed_by_joinery',
	'merge/both.php' => 'same_lines', 'take/theirs.php' => 'removed_here'), 'every clash is named, with its reason', json_encode($whys($plan)));
$applied = ForkCombine::apply($plan, $dir);
check($applied['applied'] === false && $applied['written'] === 0 && $applied['removed'] === 0, 'a held plan is refused', json_encode($applied));
check($snap($dir) === $before, 'the fork is byte for byte as it was');
check($no_run_folder_left(), 'and no folder of the run is left behind');

$dir = $fork('one_clash', $start, function (string $dir) use ($text): void {
	file_put_contents($dir . '/merge/both.php', $text('merge', array(11 => '// merge line 11, changed here')));
});
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('merge/both.php' => 'same_lines') && $plan['actions'] === array(),
	'one clash holds every other file too: none of Joinery\'s is taken beside the site\'s old ones', json_encode($whys($plan)));
check($snap($dir) === $before, 'and that fork is as it was');

$dir = $fork('throws', $start, function (string $dir) use ($text): void {
	file_put_contents($dir . '/merge/both.php', $text('merge', array(2 => '// merge line 2, changed here')));
});
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $new, function (string $sub) { throw new RuntimeException('the kept copy could not be opened'); }, $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('' => 'failed') && strpos($plan['clashes'][0]['detail'], 'could not be opened') !== false,
	'a failure part way is a held plan that says so, never an exception', json_encode($plan['clashes']));
check($snap($dir) === $before && $no_run_folder_left(), 'which leaves the fork as it was and nothing behind');

$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
file_put_contents($dir . '/take/theirs.php', $text('take', array(9 => '// changed after the plan')));
clearstatcache();
$applied = ForkCombine::apply($plan, $dir);
check($plan['outcome'] === 'combined' && $applied['applied'] === false && strpos($applied['reason'], 'not what the plan saw') !== false,
	'a folder that changed since its plan is not written over', json_encode($applied));

$plan = ForkCombine::plan($work . '/nowhere/fixture', $new, null, $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('' => 'failed'), 'a folder with no list to start from is held', json_encode($plan['clashes']));

// Joinery's new copy is believed file by file, never as a whole: a staged
// file that is not what its own list says is never taken, at the plan or at
// the write.
$tampered = $work . '/new_tampered/' . $root_path;
$copy($new, $tampered);
file_put_contents($tampered . '/take/theirs.php', $text('take', array(6 => '// take line 6, by somebody else')));
$dir = $fork('staged_bad', $start);
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $tampered, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('take/theirs.php' => 'failed')
	&& strpos($plan['clashes'][0]['detail'], 'not what its list says') !== false && $snap($dir) === $before,
	'a staged file that is not what its list says is a clash, and nothing of that copy is taken', json_encode($plan['clashes']));

$late = $work . '/new_late/' . $root_path;
$copy($new, $late);
$dir = $fork('staged_late', $start);
$plan = ForkCombine::plan($dir, $late, $start_of($start), $options);
file_put_contents($late . '/take/theirs.php', $text('take', array(6 => '// take line 6, changed after the plan')));
clearstatcache();
$applied = ForkCombine::apply($plan, $dir);
check($plan['outcome'] === 'combined' && $applied['applied'] === false && strpos($applied['reason'], 'take/theirs.php') === 0
	&& strpos($applied['reason'], 'not what the plan saw') !== false
	&& file_get_contents($dir . '/take/theirs.php') === $text('take'),
	'a staged file changed after the plan is refused at the write, and is not written', json_encode($applied));

// A path the lists leave out stays the fork's by today's rule, even where an
// older list names it: a cache folder is the site's, whatever a list once said.
$with_cache = $work . '/start_cache/' . $root_path;
$copy($start, $with_cache);
mkdir($with_cache . '/cache');
file_put_contents($with_cache . '/cache/kept.php', $text('cache'));
file_put_contents($with_cache . '/' . PackageSignature::MANIFEST_NAME, file_get_contents($with_cache . '/' . PackageSignature::MANIFEST_NAME)
	. hash('sha256', $text('cache')) . '  ' . $root_path . "/cache/kept.php\n");
$dir = $fork('left_out', $with_cache);
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'combined' && !isset($plan['actions']['cache/kept.php']),
	'a file in a folder the lists leave out stays the fork\'s, though its old list names it and the new one does not', json_encode(array($plan['clashes'], array_keys($plan['actions']))));

section('One file, line by line');

$d4_files = array(
	'plugin.json'       => $manifest0,
	't/same_change.php' => $text('same change'),
	't/neighbour.php'   => $text('neighbour'),
	't/no_newline.txt'  => "one\ntwo\nthree\nfour\nfive\nsix",
	't/crlf.txt'        => "one\r\ntwo\r\nthree\r\nfour\r\nfive\r\nsix\r\n",
	't/nul.dat'         => "one\ntwo\0\nthree\nfour\nfive\nsix\n",
	't/plain.txt'       => "one\ntwo\nthree\nfour\nfive\nsix\n",
	't/twice.php'       => "<?php\nfunction a() {\n\treturn 1;\n}\n// one\n// two\n// three\nfunction b() {\n\treturn 2;\n}\n",
	't/data.json'       => "{\n\"a\": 1,\n\"b\": 2,\n\"c\": 3,\n\"d\": 4,\n\"e\": 5\n}\n",
);
$d4_start = $package('d4_start', $d4_files, '0.8.816');
$d4_new = $package('d4_new', array_merge($d4_files, array(
	't/same_change.php' => $text('same change', array(3 => '// same change line 3, made by both')),
	't/neighbour.php'   => $text('neighbour', array(6 => '// neighbour line 6, by Joinery')),
	't/no_newline.txt'  => "one\ntwo\nthree\nfour\nfive\nSIX",
	't/crlf.txt'        => "one\r\ntwo\r\nthree\r\nfour\r\nfive\r\nSIX\r\n",
	't/nul.dat'         => "one\ntwo\0\nthree\nfour\nfive\nSIX\n",
	't/plain.txt'       => "one\ntwo\nthree\nfour\nfive\nSIX\n",
	't/twice.php'       => "<?php\nfunction c() {\n\treturn 3;\n}\nfunction a() {\n\treturn 1;\n}\n// one\n// two\n// three\nfunction b() {\n\treturn 2;\n}\n",
	't/data.json'       => "{\n\"a\": 1,\n\"b\": 2,\n\"c\": 3,\n\"d\": 4,\n\"e\": 50\n}\n",
)), '0.8.830');
$case = function (string $label, array $edits, ?array $more = null, $start_bytes = true) use ($fork, $d4_start, $d4_new, $start_of, $options): array {
	$dir = $fork($label, $d4_start, function (string $dir) use ($edits): void {
		foreach ($edits as $rel => $bytes) {
			file_put_contents($dir . '/' . $rel, $bytes);
		}
	});
	$plan = ForkCombine::plan($dir, $d4_new, $start_bytes === true ? $start_of($d4_start) : $start_bytes, array_merge($options, $more ?? array()));
	$plan['dir'] = $dir;
	return $plan;
};

$own = $text('same change', array(3 => '// same change line 3, made by both', 9 => '// same change line 9, changed here'));
$plan = $case('same_change', array('t/same_change.php' => $own));
check($plan['outcome'] === 'combined' && !isset($plan['actions']['t/same_change.php']) && file_get_contents($plan['dir'] . '/t/same_change.php') === $own,
	'the same change made on both sides is no clash (diff3 -m alone calls it one)', json_encode($plan['clashes']));

$plan = $case('neighbour', array('t/neighbour.php' => $text('neighbour', array(5 => '// neighbour line 5, changed here'))));
check($plan['outcome'] === 'held' && $whys($plan) === array('t/neighbour.php' => 'same_lines'), 'changes on neighbouring lines clash', json_encode($whys($plan)));

$plan = $case('endings', array('t/no_newline.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix", 't/crlf.txt' => "ONE\r\ntwo\r\nthree\r\nfour\r\nfive\r\nsix\r\n"));
check($plan['outcome'] === 'combined' && ($plan['actions']['t/no_newline.txt']['bytes'] ?? null) === "ONE\ntwo\nthree\nfour\nfive\nSIX",
	'a file with no newline at its end is combined and still has none', json_encode($plan['actions']['t/no_newline.txt']['bytes'] ?? $plan['clashes']));
check(($plan['actions']['t/crlf.txt']['bytes'] ?? null) === "ONE\r\ntwo\r\nthree\r\nfour\r\nfive\r\nSIX\r\n", 'a file with CRLF line ends keeps them');

$plan = $case('nul', array('t/nul.dat' => "ONE\ntwo\0\nthree\nfour\nfive\nsix\n"));
check($whys($plan) === array('t/nul.dat' => 'not_text'), 'a file with a NUL byte is not text, and is not combined', json_encode($whys($plan)));

$plan = $case('large', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('max_bytes' => 16));
check($whys($plan) === array('t/plain.txt' => 'too_large'), 'a file over the limit is not combined', json_encode($whys($plan)));
$plan = $case('not_large', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"));
check($plan['outcome'] === 'combined' && ($plan['actions']['t/plain.txt']['bytes'] ?? null) === "ONE\ntwo\nthree\nfour\nfive\nSIX\n", 'the same file under the limit is');

$plan = $case('no_start', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), null, null);
check($whys($plan) === array('t/plain.txt' => 'no_starting_copy'), 'with no copy of the file as it started, it is a clash', json_encode($whys($plan)));
$plan = $case('wrong_start', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), null, function (string $sub) { return "somebody else's bytes\n"; });
check($whys($plan) === array('t/plain.txt' => 'no_starting_copy'), 'starting bytes that are not the listed ones are not used', json_encode($whys($plan)));

$plan = $case('not_valid_php', array('t/twice.php' => "<?php\nfunction a() {\n\treturn 1;\n}\n// one\n// two\n// three\nfunction c() {\n\treturn 2;\n}\n"));
check($whys($plan) === array('t/twice.php' => 'not_valid'),
	'two changes that each parse and together do not (one function, declared twice) are a clash', json_encode($plan['clashes']));
$plan = $case('not_valid_json', array('t/data.json' => "{\n\"a\": 1,\n\"b\": 2 oops\n\"c\": 3,\n\"d\": 4,\n\"e\": 5\n}\n"));
check($whys($plan) === array('t/data.json' => 'not_valid'), 'a combined .json file that does not parse is a clash', json_encode($plan['clashes']));

$plan = $case('no_diff3', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $work . '/no_such_diff3')));
check($whys($plan) === array('t/plain.txt' => 'failed') && strpos($plan['clashes'][0]['detail'], 'not on this machine') !== false,
	'where diff3 is not there, a file both changed is a clash', json_encode($plan['clashes']));

$slow = $work . '/slow_diff3';
file_put_contents($slow, "#!/bin/sh\nexec sleep 30\n");
chmod($slow, 0700);
$began = microtime(true);
$plan = $case('slow', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $slow), 'file_seconds' => 1));
check($whys($plan) === array('t/plain.txt' => 'time') && microtime(true) - $began < 8, 'a diff3 that does not end is stopped, and the file is a clash',
	json_encode(array($plan['clashes'], round(microtime(true) - $began, 1))));
check($no_run_folder_left(), 'and its folder is removed all the same');

$plan = $case('package_time', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('package_seconds' => -1));
check($whys($plan) === array('' => 'time'), 'a package over its time is held as a whole', json_encode($whys($plan)));

// What a program wrote is the combined file only when it ended with 0 and
// every byte of it was read: trouble, a flood and a cut-off read are clashes.
$trouble = $work . '/trouble_diff3';
file_put_contents($trouble, "#!/bin/sh\necho 'half an answer'\nexit 2\n");
chmod($trouble, 0700);
$plan = $case('trouble', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $trouble)));
check($whys($plan) === array('t/plain.txt' => 'failed') && strpos($plan['clashes'][0]['detail'], 'ended with 2') !== false,
	'a diff3 that ends in trouble (2) is a clash, whatever it wrote', json_encode($plan['clashes']));

$flood = $work . '/flood_diff3';
file_put_contents($flood, "#!/bin/sh\n/usr/bin/head -c 400000 /dev/zero | /usr/bin/tr '\\\\0' 'x'\n");
chmod($flood, 0700);
$plan = $case('flood', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $flood)));
check($whys($plan) === array('t/plain.txt' => 'failed') && strpos($plan['clashes'][0]['detail'], 'more than its inputs allow') !== false,
	'a program that writes more than its three inputs allow is a clash', json_encode($whys($plan)));
check($no_run_folder_left(), 'and its folder is removed');

// The read is cut short by a signal while the program has written half and
// is still running; the program then ends with 0. Half a file is not the
// combined file.
if (function_exists('pcntl_alarm') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
	$halves = $work . '/halves_diff3';
	file_put_contents($halves, "#!/bin/sh\n/usr/bin/seq 1 100\n/usr/bin/sleep 3\n/usr/bin/seq 101 400\n");
	chmod($halves, 0700);
	pcntl_async_signals(true);
	pcntl_signal(SIGALRM, function () {});
	pcntl_alarm(1);
	$plan = $case('cut', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $halves)));
	pcntl_alarm(0);
	pcntl_signal(SIGALRM, SIG_DFL);
	check($plan['outcome'] === 'held' && $whys($plan) === array('t/plain.txt' => 'failed')
		&& strpos($plan['clashes'][0]['detail'], 'could not be read to the end') !== false,
		'output that could not be read to its end is never the combined file', json_encode(array($plan['outcome'], $plan['clashes'])));
} else {
	harness_skip('output cut short is never the combined file', 'this PHP has no pcntl to interrupt the read with');
}

$plan = $case('mode', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"));
chmod($plan['dir'] . '/t/plain.txt', 0640);
clearstatcache();
$applied = ForkCombine::apply($plan, $plan['dir']);
clearstatcache();
check($applied['applied'] === true && (fileperms($plan['dir'] . '/t/plain.txt') & 0777) === 0640
	&& file_get_contents($plan['dir'] . '/t/plain.txt') === "ONE\ntwo\nthree\nfour\nfive\nSIX\n",
	'a combined file keeps the mode the fork\'s file had', decoct(fileperms($plan['dir'] . '/t/plain.txt') & 0777));

if ($not_root) {
	$dir = $fork('unreadable', $d4_start, function (string $dir): void {
		file_put_contents($dir . '/t/plain.txt', "ONE\ntwo\nthree\nfour\nfive\nsix\n");
		chmod($dir . '/t/plain.txt', 0000);
	});
	$plan = ForkCombine::plan($dir, $d4_new, $start_of($d4_start), $options);
	chmod($dir . '/t/plain.txt', 0600);
	check($plan['outcome'] === 'held' && $whys($plan) === array('t/plain.txt' => 'failed') && strpos($plan['clashes'][0]['detail'], 'could not be read') !== false,
		'a file of the fork that cannot be read holds the package: it is never taken for unchanged or absent', json_encode($plan['clashes']));
} else {
	harness_skip('a file that cannot be read holds the package', 'root reads every file');
}

// php -l runs as the sites run PHP, with short tags off: a file that opens
// with a literal <?xml is valid there, and is here.
$xml_start = $package('xml_start', array('plugin.json' => $manifest0,
	'feed.php' => "<?xml version=\"1.0\"?>\n<feed>\n<a>1</a>\n<b>2</b>\n<c>3</c>\n<d>4</d>\n<?php echo 1; ?>\n</feed>\n"), '0.8.816');
$xml_new = $package('xml_new', array('plugin.json' => $manifest0,
	'feed.php' => "<?xml version=\"1.0\"?>\n<feed>\n<a>1</a>\n<b>2</b>\n<c>3</c>\n<d>4</d>\n<?php echo 2; ?>\n</feed>\n"), '0.8.830');
$dir = $fork('xml', $xml_start, function (string $dir): void {
	file_put_contents($dir . '/feed.php', "<?xml version=\"1.0\"?>\n<feed>\n<a>one</a>\n<b>2</b>\n<c>3</c>\n<d>4</d>\n<?php echo 1; ?>\n</feed>\n");
});
$plan = ForkCombine::plan($dir, $xml_new, $start_of($xml_start), $options);
check($plan['outcome'] === 'combined' && ($plan['actions']['feed.php']['bytes'] ?? null) === "<?xml version=\"1.0\"?>\n<feed>\n<a>one</a>\n<b>2</b>\n<c>3</c>\n<d>4</d>\n<?php echo 2; ?>\n</feed>\n",
	'a PHP file that opens with a literal <?xml is checked with short tags off, as a site runs it', json_encode($plan['clashes']));

putenv('FORK_COMBINE_TEST_SECRET=in-the-environment');
$tells = $work . '/tells_diff3';
file_put_contents($tells, "#!/bin/sh\n/usr/bin/env\n");
chmod($tells, 0700);
$plan = $case('environment', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $tells)));
$said = (string)($plan['actions']['t/plain.txt']['bytes'] ?? '');
putenv('FORK_COMBINE_TEST_SECRET');
check($said !== '' && strpos($said, 'FORK_COMBINE_TEST_SECRET') === false && strpos($said, 'HOME=/nonexistent') !== false,
	'a program run here is given nothing of this process\'s environment', $said === '' ? json_encode($plan['clashes']) : '');

$modes = $work . '/modes_diff3';
file_put_contents($modes, "#!/bin/sh\n/usr/bin/stat -c '%a %n' . fork start joinery\n");
chmod($modes, 0700);
$plan = $case('modes', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $modes)));
check(($plan['actions']['t/plain.txt']['bytes'] ?? null) === "700 .\n600 fork\n600 start\n600 joinery\n",
	'the three copies are set out under names of our own, in a folder nobody else can enter', json_encode($plan['actions']['t/plain.txt']['bytes'] ?? $plan['clashes']));

// Descriptor 9 is where root's scripts hold the runner lock. Open one here,
// see that an ordinary child gets it, and that a program run for a combine does not.
$held = array();
for ($i = 0; $i < 32 && !file_exists('/proc/self/fd/9'); $i++) {
	$held[] = fopen($work . '/hold_' . $i, 'w');
}
$probe = $work . '/probe_diff3';
file_put_contents($probe, "#!/bin/sh\nif [ -e /proc/\$\$/fd/9 ]; then echo open; else echo closed; fi\n");
chmod($probe, 0700);
if (file_exists('/proc/self/fd/9') && trim((string)shell_exec(escapeshellarg($probe))) === 'open') {
	$plan = $case('descriptor', array('t/plain.txt' => "ONE\ntwo\nthree\nfour\nfive\nsix\n"), array('programs' => array('diff3' => $probe)));
	check(trim((string)($plan['actions']['t/plain.txt']['bytes'] ?? '')) === 'closed', 'and it is not handed descriptor 9, which an ordinary child of this process is',
		json_encode($plan['actions']['t/plain.txt']['bytes'] ?? $plan['clashes']));
} else {
	harness_skip('descriptor 9 is closed for a program run here', 'this process could not hand descriptor 9 to a child to compare with');
}
foreach ($held as $handle) {
	fclose($handle);
}

section('The manifest, member by member');

$manifest1 = "{\n  \"name\": \"fixture\",\n  \"version\": \"1.4.2\",\n  \"description\": \"A fixture\",\n"
	. "  \"requires\": {\"core\": \"0.8.800\"},\n  \"homepage\": \"https://example.test/fixture\",\n"
	. "  \"security_fixes\": {\"1.3.0\": \"an old fix\", \"1.4.0\": \"Joinery's fix\"},\n  \"receives_upgrades\": true\n}\n";
$manifest_three = "{\n  \"name\": \"fixture\",\n  \"version\": \"1.4.2\",\n  \"description\": \"A fixture\",\n"
	. "  \"requires\": {\"core\": \"0.8\"},\n  \"security_fixes\": {\"1.3.0\": \"an old fix\", \"1.4.0\": \"Joinery's fix\"},\n  \"receives_upgrades\": true\n}\n";
$m_start = $package('m_start', array('plugin.json' => $manifest0, 'a.php' => $text('a')), '0.8.816');
$m_new = $package('m_new', array('plugin.json' => $manifest1, 'a.php' => $text('a')), '0.8.830');
$m_three = $package('m_three', array('plugin.json' => $manifest_three, 'a.php' => $text('a')), '0.8.830');
$m_same = $package('m_same', array('plugin.json' => $manifest0, 'a.php' => $text('a', array(4 => '// a line 4, by Joinery'))), '0.8.830');
$m_nomark = $package('m_nomark', array('plugin.json' => "{\n  \"name\": \"fixture\",\n  \"version\": \"1.4.2\"\n}\n", 'a.php' => $text('a')), '0.8.830');
$rewrite = function (array $changes) use ($manifest0): callable {
	return function (string $dir) use ($changes, $manifest0): void {
		$doc = json_decode($manifest0, true);
		foreach ($changes as $key => $value) {
			$doc[$key] = $value;
		}
		$doc['receives_upgrades'] = false;
		file_put_contents($dir . '/plugin.json', json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
	};
};

$dir = $fork('m_mark', $m_start);
$plan = ForkCombine::plan($dir, $m_new, null, $options);
check($plan['outcome'] === 'combined' && ($plan['actions']['plugin.json']['bytes'] ?? null) === str_replace('"receives_upgrades": true', '"receives_upgrades": false', $manifest1),
	'a manifest that is the starting one but for the mark becomes Joinery\'s new one, byte for byte but for the mark', json_encode($plan['clashes']));
check($plan['merged'] === array() && $plan['taken'] === 1 && $plan['version_followed'] === false, 'which is one of Joinery\'s changes taken, not a file combined from both');

$mine = array('version' => '1.3.6', 'description' => 'Mine',
	'security_fixes' => array('1.3.0' => 'an old fix', '1.3.6' => 'my fix', '1.4.0' => 'my line'));
$dir = $fork('m_both', $m_start, $rewrite($mine));
$plan = ForkCombine::plan($dir, $m_new, $start_of($m_start), $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check($plan['outcome'] === 'combined' && is_array($result), 'a manifest both changed is combined', json_encode($plan['clashes']));
check(($result['version'] ?? null) === '1.4.2' && $plan['version_followed'] === true, 'the version follows Joinery\'s when both raised it, and the plan says so', json_encode($result['version'] ?? null));
check(($result['description'] ?? null) === 'Mine' && ($result['requires'] ?? null) === array('core' => '0.8.800')
	&& ($result['homepage'] ?? null) === 'https://example.test/fixture', 'each other member is the side\'s that changed it', json_encode($result));
check(($result['security_fixes'] ?? null) == array('1.3.0' => 'an old fix', '1.4.0' => 'my line', '1.3.6' => 'my fix'),
	'the security fixes are both lists together, the fork\'s line where both list a version', json_encode($result['security_fixes'] ?? null));
check(($result['receives_upgrades'] ?? null) === false && ($result['name'] ?? null) === 'fixture' && $plan['merged'] === array('plugin.json'),
	'it is still a fork of the same name, and counts as a file combined from both');

$dir = $fork('m_only_mine', $m_start, $rewrite(array('version' => '1.3.6')));
$plan = ForkCombine::plan($dir, $m_new, $start_of($m_start), $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check(($result['version'] ?? null) === '1.4.2', 'a version only the fork raised still follows Joinery\'s once Joinery raises its own', json_encode($result['version'] ?? $plan['clashes']));

$m_homepage = $package('m_homepage', array('plugin.json' => str_replace("  \"receives_upgrades\"", "  \"homepage\": \"https://example.test/fixture\",\n  \"receives_upgrades\"", $manifest0),
	'a.php' => $text('a')), '0.8.830');
$plan = ForkCombine::plan($dir, $m_homepage, $start_of($m_start), $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check(($result['version'] ?? null) === '1.3.6' && ($result['homepage'] ?? null) === 'https://example.test/fixture' && $plan['version_followed'] === false,
	'and a version only the fork raised stays the fork\'s while Joinery leaves its own alone', json_encode($result ?? $plan['clashes']));

$dir = $fork('m_clash', $m_start, $rewrite(array('requires' => array('core' => '0.9'))));
$plan = ForkCombine::plan($dir, $m_new, $start_of($m_start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('plugin.json' => 'manifest') && strpos($plan['clashes'][0]['detail'], 'requires') !== false,
	'a member both changed differently is a clash that names it', json_encode($plan['clashes']));

$dir = $fork('m_no_start', $m_start, $rewrite(array('version' => '1.3.6')));
$plan = ForkCombine::plan($dir, $m_new, null, $options);
check($plan['outcome'] === 'held' && array_unique(array_values($whys($plan))) === array('manifest'),
	'with no starting manifest, a member the two disagree on is a clash', json_encode($plan['clashes']));
$plan = ForkCombine::plan($dir, $m_three, null, $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check($plan['outcome'] === 'combined' && ($result['version'] ?? null) === '1.4.2'
	&& ($result['security_fixes'] ?? null) == array('1.3.0' => 'an old fix', '1.4.0' => "Joinery's fix") && ($result['receives_upgrades'] ?? null) === false,
	'but not the version or the security fixes, which have a rule of their own', json_encode($plan['clashes']));

// Starting bytes are believed only by the hash the fork's list names. These
// are Joinery's new manifest handed over as the starting one: used, they
// would make every change of Joinery's look like no change at all.
$dir = $fork('m_wrong_start', $m_start, $rewrite(array('description' => 'Mine')));
$plan = ForkCombine::plan($dir, $m_new, function (string $sub) use ($manifest1) { return $sub === 'plugin.json' ? $manifest1 : null; }, $options);
check($plan['outcome'] === 'held' && array_unique(array_values($whys($plan))) === array('manifest'),
	'a starting manifest that is not the listed bytes is not used', json_encode(array($plan['outcome'], $plan['clashes'])));
$plan = ForkCombine::plan($dir, $m_new, $start_of($m_start), $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check($plan['outcome'] === 'combined' && ($result['description'] ?? null) === 'Mine' && ($result['requires'] ?? null) === array('core' => '0.8.800'),
	'and with the listed bytes the same fork is combined, each side\'s change kept', json_encode($plan['clashes']));

$dir = $fork('m_unchanged', $m_start, $rewrite(array('description' => 'Mine')));
$mine_text = (string)file_get_contents($dir . '/plugin.json');
$plan = ForkCombine::plan($dir, $m_same, $start_of($m_start), $options);
check($plan['outcome'] === 'combined' && !isset($plan['actions']['plugin.json']) && isset($plan['actions']['a.php']) && $plan['kept'] === 1,
	'where Joinery left the manifest alone, the fork\'s stays as written', json_encode(array_keys($plan['actions'])));
ForkCombine::apply($plan, $dir);
check(file_get_contents($dir . '/plugin.json') === $mine_text, 'byte for byte');

$dir = $fork('m_renamed', $m_start, $rewrite(array('name' => 'another')));
$plan = ForkCombine::plan($dir, $m_new, $start_of($m_start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('plugin.json' => 'manifest'), 'a combined manifest of another name is a clash', json_encode($plan['clashes']));

$dir = $fork('m_nomark', $m_start);
$plan = ForkCombine::plan($dir, $m_nomark, null, $options);
$result = json_decode((string)($plan['actions']['plugin.json']['bytes'] ?? ''), true);
check($plan['outcome'] === 'combined' && ($result['receives_upgrades'] ?? null) === false && ($result['version'] ?? null) === '1.4.2',
	'a new manifest with no mark to set gets one written: the result is always a fork', json_encode($plan['clashes']));

section('Nothing is read or written through a link');

$outside = $work . '/outside';
mkdir($outside . '/take', 0700, true);
mkdir($outside . '/empty', 0700);
file_put_contents($outside . '/file.php', "<?php // outside the package\n");
file_put_contents($outside . '/take/theirs.php', "<?php // outside the package\n");
$outside_before = $snap($outside);

$dir = $fork('link_file', $start, function (string $dir) use ($outside): void {
	unlink($dir . '/take/theirs.php');
	symlink($outside . '/file.php', $dir . '/take/theirs.php');
});
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('take/theirs.php' => 'not_a_file'), 'a link where Joinery changed a file is a clash', json_encode($whys($plan)));

$dir = $fork('link_folder', $start, function (string $dir) use ($outside): void {
	unlink($dir . '/take/theirs.php');
	rmdir($dir . '/take');
	symlink($outside . '/take', $dir . '/take');
});
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('take/theirs.php' => 'not_a_file'), 'so is a folder swapped for a link', json_encode($whys($plan)));

$dir = $fork('link_added', $start, function (string $dir) use ($outside): void {
	symlink($outside . '/empty', $dir . '/added');
});
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('added/same.php' => 'not_a_file', 'added/theirs.php' => 'not_a_file'),
	'and a link under a path Joinery adds', json_encode($whys($plan)));

$dir = $fork('folder_for_file', $start, function (string $dir): void {
	unlink($dir . '/take/theirs.php');
	mkdir($dir . '/take/theirs.php');
});
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
check($plan['outcome'] === 'held' && $whys($plan) === array('take/theirs.php' => 'not_a_file'), 'a folder where a file should be is a clash too', json_encode($whys($plan)));

$dir = $fork('link_untouched', $start, function (string $dir) use ($outside): void {
	unlink($dir . '/keep/mine.php');
	symlink($outside . '/file.php', $dir . '/keep/mine.php');
});
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
$applied = ForkCombine::apply($plan, $dir);
clearstatcache();
check($plan['outcome'] === 'combined' && $applied['applied'] === true && is_link($dir . '/keep/mine.php'),
	'a link where Joinery changed nothing stays the fork\'s, and stays a link', json_encode(array($plan['clashes'], $applied)));

$dir = $fork('link_planted', $start);
$plan = ForkCombine::plan($dir, $new, $start_of($start), $options);
symlink($outside . '/empty', $dir . '/added');
clearstatcache();
$applied = ForkCombine::apply($plan, $dir);
check($plan['outcome'] === 'combined' && $applied['applied'] === false, 'a link put along a path after the plan stops the write', json_encode($applied));
check($snap($outside) === $outside_before, 'nothing outside the package was written in any of these');

section('Joinery\'s copy has not changed since the fork started');

$same_new = $package('same_new', array(
	'plugin.json' => $manifest0, 'a.php' => $text('a'), 'b.php' => $text('b'),
), '0.8.830');
$same_start = $package('same_start', array(
	'plugin.json' => $manifest0, 'a.php' => $text('a'), 'b.php' => $text('b'),
), '0.8.816');
$dir = $fork('same_subject', $same_start, function (string $dir) use ($text): void {
	file_put_contents($dir . '/a.php', $text('a', array(5 => '// a line 5, changed here')));
});
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $same_new, null, $options);
$touched = array_keys($plan['actions']);
sort($touched);
check($plan['outcome'] === 'unchanged' && $plan['clashes'] === array() && $plan['from']['subject'] === $plan['with']['subject']
	&& $plan['from']['listing'] !== $plan['with']['listing'], 'the two lists differ only in the release statement: there is nothing to combine', json_encode($plan['clashes']));
check($touched === $shipped || $touched === array('RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig', 'RELEASE_STATEMENT'),
	'only the three shipped files are taken', json_encode($touched));
$applied = ForkCombine::apply($plan, $dir);
clearstatcache();
$after = $snap($dir);
$differ = array_keys(array_diff_assoc($after, $before));
sort($differ);
check($applied['applied'] === true && $differ === array('RELEASE_MANIFEST', 'RELEASE_MANIFEST.sig', 'RELEASE_STATEMENT'),
	'every other byte of the fork is as it was', json_encode($differ));
check($after['RELEASE_MANIFEST'] === hash_file('sha256', $same_new . '/RELEASE_MANIFEST') && $after['RELEASE_STATEMENT'] === hash_file('sha256', $same_new . '/RELEASE_STATEMENT'),
	'and the fork now carries the list of the release the site runs');

$dir = $fork('same_folder', $same_start, function (string $dir): void {
	unlink($dir . '/' . PackageSignature::STATEMENT_NAME);
	mkdir($dir . '/' . PackageSignature::STATEMENT_NAME);
});
$before = $snap($dir);
$plan = ForkCombine::plan($dir, $same_new, null, $options);
check($plan['outcome'] === 'held' && $whys($plan) === array(PackageSignature::STATEMENT_NAME => 'not_a_file') && $plan['actions'] === array() && $snap($dir) === $before,
	'a folder in the place of a shipped file holds even a fork with nothing to combine', json_encode(array($plan['outcome'], $plan['clashes'])));

$elsewhere = $work . '/elsewhere_sig';
file_put_contents($elsewhere, "not the package's\n");
$dir = $fork('same_link', $same_start, function (string $dir) use ($elsewhere): void {
	unlink($dir . '/' . PackageSignature::SIGNATURE_NAME);
	symlink($elsewhere, $dir . '/' . PackageSignature::SIGNATURE_NAME);
});
$plan = ForkCombine::plan($dir, $same_new, null, $options);
$applied = ForkCombine::apply($plan, $dir);
clearstatcache();
check($plan['outcome'] === 'unchanged' && $applied['applied'] === true && !is_link($dir . '/' . PackageSignature::SIGNATURE_NAME)
	&& file_get_contents($dir . '/' . PackageSignature::SIGNATURE_NAME) === file_get_contents($same_new . '/' . PackageSignature::SIGNATURE_NAME)
	&& file_get_contents($elsewhere) === "not the package's\n",
	'a link in the place of a shipped file is replaced by the file, and never written through', json_encode(array($plan['clashes'], $applied)));

section('Who runs diff3 and php -l');

// Not $argv: at the top of a script that name is the script's own arguments, which the harness reads.
$program = array('/usr/bin/timeout', '-k', '2', '20', '/usr/bin/diff3', '-m', '-E', '--', 'fork', 'start', "it's");
$as_root = ForkCombine::command($program, array('root' => true, 'uid' => 990, 'gid' => 991, 'refused' => ''));
check($as_root['refused'] === ''
	&& strpos($as_root['command'], "'/usr/bin/setpriv' --reuid=990 --regid=991 --clear-groups --no-new-privs -- " . ForkCombine::CLEAN_ENV . ' ') === 0,
	'root runs a program under the account\'s uid and gid, with no other group', $as_root['command']);
check(strpos(ForkCombine::CLEAN_ENV, '/usr/bin/env -i ') === 0 && strpos(ForkCombine::CLEAN_ENV, 'HOME=/nonexistent') !== false
	&& substr($as_root['command'], -strlen(ForkCombine::NO_RUNNER_LOCK)) === ForkCombine::NO_RUNNER_LOCK && ForkCombine::NO_RUNNER_LOCK === ' 9>&-',
	'with a clean environment, a home that is nobody\'s, and descriptor 9 closed');
check(strpos($as_root['command'], "'/usr/bin/diff3' '-m' '-E' '--' 'fork' 'start' 'it'\\''s' 9>&-") !== false, 'every word is escaped', $as_root['command']);
$as_self = ForkCombine::command($program, array('root' => false, 'uid' => null, 'gid' => null, 'refused' => ''));
check($as_self['refused'] === '' && strpos($as_self['command'], 'setpriv') === false && strpos($as_self['command'], ForkCombine::CLEAN_ENV . ' ') === 0
	&& substr($as_self['command'], -5) === ' 9>&-', 'a process that is not root runs it itself, as cleanly', $as_self['command']);
$refused = ForkCombine::command($program, array('root' => true, 'uid' => null, 'gid' => null, 'refused' => 'there is no account'));
check($refused['command'] === '' && $refused['refused'] === 'there is no account', 'where the account is missing there is no command at all');
$no_ids = ForkCombine::command($program, array('root' => true, 'uid' => 0, 'gid' => 0, 'refused' => ''));
check($no_ids['command'] === '' && $no_ids['refused'] !== '', 'and root is never the account it runs a program as', json_encode($no_ids));
if ($not_root) {
	$who = ForkCombine::who();
	check($who['root'] === false && $who['refused'] === '', 'this process is not root, so it runs the programs itself', json_encode($who));
} else {
	harness_skip('who() as a process that is not root', 'this run is root');
}
$dir = $fork('no_account', $start, function (string $dir) use ($text): void {
	file_put_contents($dir . '/merge/both.php', $text('merge', array(2 => '// merge line 2, changed here')));
});
$plan = ForkCombine::plan($dir, $new, $start_of($start),
	array_merge($options, array('who' => array('root' => true, 'refused' => "there is no 'joinery-combine' account on this machine"))));
check($plan['outcome'] === 'held' && $whys($plan) === array('merge/both.php' => 'failed') && strpos($plan['clashes'][0]['detail'], 'joinery-combine') !== false,
	'root without the account combines no file line by line: a file both changed is a clash', json_encode($plan['clashes']));
check($no_run_folder_left(), 'and no program was set up to run');

section('The reasons have words');

$worded = true;
foreach (ForkCombine::WHY as $code => $words) {
	$worded = $worded && is_string($words) && $words !== '' && ForkCombine::why($code) === $words;
}
check($worded && ForkCombine::why('no such reason') === ForkCombine::WHY['failed'], 'every reason a path is not combined has its sentence');
check(array_keys(ForkCombine::WHY) === array('same_lines', 'removed_here', 'removed_by_joinery', 'added_by_both', 'not_text', 'too_large',
	'no_starting_copy', 'not_a_file', 'not_valid', 'manifest', 'time', 'failed', 'unfinished'), 'and the list is the spec\'s closed list');

harness_finish();
