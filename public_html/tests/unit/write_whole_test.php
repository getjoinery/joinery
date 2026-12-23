<?php
/** @joinery-test
 * name: write_whole
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/tests/unit/write_whole_test.php, public_html/includes/LibraryFunctions.php]
 */
/**
 * LibraryFunctions::write_whole(), copy_whole() and move_whole(): a file is put
 * in place in one step. Whoever had the old one open keeps reading the old
 * bytes, a link is replaced and not written through, a failure leaves what was
 * there, and nothing is left beside it.
 *
 * Not held here: copy_whole()'s comparison of the length it copied with the
 * source's, for a source that reads short. A cut write is refused before it.
 *
 * Run: php tests/unit/write_whole_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$dir = sys_get_temp_dir() . '/jy_write_whole_' . getmypid();
$dirs = array($dir);
mkdir($dir, 0700);
harness_defer(function () use (&$dirs) {
	foreach ($dirs as $d) {
		foreach (glob($d . '/*') ?: array() as $f) { is_dir($f) && !is_link($f) ? rmdir($f) : unlink($f); }
		rmdir($d);
	}
});
$path = $dir . '/file.bin';
$src  = $dir . '/src.bin';
$mode = function ($f) { clearstatcache(); return decoct(fileperms($f) & 0777); };
$left = function ($d) { return array_values(array_map('basename', glob($d . '/*.part') ?: array())); };
$old = str_repeat('old ', 5000);
$new = str_repeat('new!', 3000) . "\0\n";

$ways = array(
	'write_whole' => function ($to, $m) use ($new) { return LibraryFunctions::write_whole($to, $new, $m); },
	'copy_whole'  => function ($to, $m) use ($new, $src) { file_put_contents($src, $new); return LibraryFunctions::copy_whole($src, $to, $m); },
	'move_whole'  => function ($to, $m) use ($new, $src) { file_put_contents($src, $new); return LibraryFunctions::move_whole($src, $to, $m); },
);
foreach ($ways as $name => $put) {
	section($name . '()');
	file_put_contents($path, $old);
	$reader = fopen($path, 'rb');
	check($put($path, 0640) === true && file_get_contents($path) === $new, 'the new bytes are there, all of them');
	check(stream_get_contents($reader) === $old, 'whoever had the old file open still reads the old bytes: they were not written over');
	fclose($reader);
	check($mode($path) === '640', 'with the permissions asked for', $mode($path));
	if ($name !== 'write_whole') {
		check(is_file($src) === ($name === 'copy_whole'), $name === 'copy_whole' ? 'the source stays' : 'the source is gone');
	}

	$target = $dir . '/target.bin';
	file_put_contents($target, $old);
	$link = $dir . '/link.bin';
	symlink($target, $link);
	check($put($link, 0600) === true && !is_link($link) && file_get_contents($link) === $new && file_get_contents($target) === $old,
		'a link there is replaced, and what it pointed to is as it was');
	unlink($link);

	// A folder in the way: the bytes are written beside it, and cannot take its place.
	$taken = $dir . '/taken';
	mkdir($taken);
	file_put_contents($src, $new);
	chmod($src, 0604);
	check($put($taken, 0600) === false && is_dir($taken), 'where it cannot be put, it says so and leaves what is there');
	if ($name !== 'write_whole') {
		check(is_file($src) && file_get_contents($src) === $new && $mode($src) === '604', 'with the source as it was, its permissions too', $mode($src));
	}
	rmdir($taken);
	check($put($dir . '/no-such-folder/file.bin', 0600) === false, 'nor in a folder that is not there');
	check($left($dir) === array(), 'nothing is left beside it', json_encode($left($dir)));
}

section('A source that is not there');
file_put_contents($path, $old);
@unlink($src);
check(LibraryFunctions::copy_whole($src, $path, 0600) === false && LibraryFunctions::move_whole($src, $path, 0600) === false
	&& file_get_contents($path) === $old && $left($dir) === array(), 'nothing changes', json_encode($left($dir)));

section('A write that stops part way, as on a full disk');
// No file of this process may grow past 4 KB: the write is cut there, as it is when the disk is full.
file_put_contents($path, $old);
file_put_contents($src, $new);
$cut = function ($call) use ($path, $src) {
	$code = 'require ' . var_export(PathHelper::getIncludePath('includes/LibraryFunctions.php'), true) . '; ini_set("error_log", "/dev/null");'
		. ' $src = ' . var_export($src, true) . '; $path = ' . var_export($path, true) . ';'
		. ' echo "said ", json_encode(LibraryFunctions::' . $call . ');';
	return (string)shell_exec("trap '' XFSZ; ulimit -f 4; " . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
};
foreach (array('write_whole' => 'write_whole($path, file_get_contents($src), 0600)', 'copy_whole' => 'copy_whole($src, $path, 0600)') as $name => $call) {
	$said = $cut($call);
	check($said === 'said false' && file_get_contents($path) === $old && $left($dir) === array(),
		$name . '() says so, the old file is whole, and the cut one is gone', json_encode(array($said, filesize($path), $left($dir))));
}
check($cut('write_whole($path, "short", 0600)') === 'said true' && file_get_contents($path) === 'short', 'one that fits goes through');

section('move_whole() from another disk');
$far = null;
foreach (array('/dev/shm', '/var/tmp', dirname(__DIR__, 2) . '/cache') as $d) {
	if (is_dir($d) && is_writable($d) && stat($d)['dev'] !== stat($dir)['dev']) { $far = $d . '/jy_write_whole_' . getmypid(); break; }
}
if ($far === null) {
	harness_skip('from another disk', 'this machine has one disk for every folder this can write to');
} else {
	mkdir($far, 0700);
	$dirs[] = $far;
	file_put_contents($far . '/src.bin', $new);
	file_put_contents($path, $old);
	$reader = fopen($path, 'rb');
	check(LibraryFunctions::move_whole($far . '/src.bin', $path, 0644) === true && file_get_contents($path) === $new
		&& !is_file($far . '/src.bin') && $mode($path) === '644', 'it is moved whole, with the permissions asked for', $mode($path));
	check(stream_get_contents($reader) === $old, 'and not written over the old one');
	fclose($reader);
	file_put_contents($far . '/src.bin', $new);
	mkdir($dir . '/taken');
	check(LibraryFunctions::move_whole($far . '/src.bin', $dir . '/taken', 0600) === false && file_get_contents($far . '/src.bin') === $new,
		'where it cannot be put, the source stays');
	rmdir($dir . '/taken');
	check($left($dir) === array() && $left($far) === array(), 'nothing is left on either', json_encode(array($left($dir), $left($far))));
}

harness_finish();
