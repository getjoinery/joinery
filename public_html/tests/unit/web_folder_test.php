<?php
/** @joinery-test
 * name: web_folder
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/WebFolder.php, public_html/includes/PackageFixPublisher.php, public_html/includes/SiteEnginePublisher.php, public_html/includes/LocalAiAppPublisher.php, public_html/plugins/server_manager/includes/publish_upgrade.php, public_html/plugins/server_manager/includes/PackageFixChannel.php, public_html/plugins/server_manager/includes/UpgradeRetention.php]
 */
/**
 * Root writes in a folder the web user can change only as the web user
 * (WebFolder): which folders those are, that what it writes is whole, that no
 * command is started while the user is changed, and that every publisher
 * writes through it.
 *
 * Run: php tests/run.php --only=tests/unit/web_folder_test.php
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$scratch = harness_scratch_dir();

section('Which folders the web user can change');

// The questions are about owners and modes, so this process stands for the web user.
$uid = posix_geteuid();
$gid = posix_getegid();
$nobody = 65534;
mkdir($scratch . '/site/static_files/themes', 0755, true);
check(WebFolder::webUserCanChange($scratch . '/site/static_files/themes/x.tar.gz', $uid, $gid), 'a folder that user owns');
check(!WebFolder::webUserCanChange('/usr/share/doc/none/x', $nobody, $nobody), 'not one that is root\'s all the way');
check(!WebFolder::webUserCanChange('/tmp/x', $nobody, $nobody), 'nor /tmp: nobody renames another\'s entry there');
$open = $scratch . '/open';
mkdir($open . '/below', 0755, true);
$parent_open = WebFolder::webUserCanChange($scratch, $nobody, $nobody);
chmod($open, 0777);
check(WebFolder::webUserCanChange($open . '/below/x', $nobody, $nobody), 'a folder anybody may write, above the file\'s own');
chmod($open, 0755);
check($parent_open || !WebFolder::webUserCanChange($open . '/below/x', $nobody, $nobody), 'the same folder closed again is not');
chmod($open, 0775);
check(WebFolder::webUserCanChange($open . '/below/x', $nobody, $gid), 'one its group may write');
chmod($open, 0755);
symlink($open, $scratch . '/way');
check(WebFolder::webUserCanChange($scratch . '/way/new/x', $uid, $gid), 'one reached through a link, by a path that does not exist yet');

section('What is written is whole');

$to = $scratch . '/site/static_files/plugins/a-1.0.0.tar.gz';
file_put_contents($scratch . '/built', str_repeat('archive', 50000));
WebFolder::place($scratch . '/built', $to);
check(hash_file('sha256', $to) === hash_file('sha256', $scratch . '/built') && (fileperms($to) & 0777) === 0644, 'a file is copied whole, 0644, its folder made');
file_put_contents($scratch . '/victim', 'root\'s');
unlink($to);
symlink($scratch . '/victim', $to);
WebFolder::put($to, 'new');
check(file_get_contents($scratch . '/victim') === 'root\'s' && !is_link($to) && file_get_contents($to) === 'new', 'a link left under the name is replaced, never written through');
check(glob(dirname($to) . '/.*.new') === array(), 'no temporary file is left');
$threw = '';
try { WebFolder::place($scratch . '/absent', $to); } catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'cannot read') === 0 && file_get_contents($to) === 'new', 'a missing source changes nothing');
check(WebFolder::remove($to) && !file_exists($to) && WebFolder::remove($to), 'and a file is removed, an absent one being removed already');
file_put_contents($to, 'served');
check(WebFolder::read($to, 6) === 'served' && WebFolder::read($to, 5) === null && WebFolder::read($to . '.absent', 5) === null,
	'a file is read whole, one over the limit or absent is not');
unlink($to);
posix_mkfifo($to, 0644);
symlink('/dev/zero', $to . '.device');
$began = microtime(true);
check(WebFolder::read($to, 100) === null && WebFolder::read($to . '.device', 100) === null && microtime(true) - $began < 1,
	'a pipe or a device under its name is not read, and holds nothing up');
unlink($to);
check(WebFolder::run($scratch, function () { return 'its answer'; }) === 'its answer', 'run() returns what its function returns');

section('No command is started and nothing exits while the user is changed');

// The effective user alone changes; a shell puts the real one, root, back.
// And an exit would skip the change back.
$starts = array('exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'mail', 'exit', 'die', 'publish_output');
$root = PathHelper::getBasePath();
$files = array();
foreach (array('includes', 'utils', 'data', 'logic', 'adm', 'plugins', 'tasks') as $top) {
	if (!is_dir($root . '/' . $top)) { continue; }
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $top, FilesystemIterator::SKIP_DOTS)) as $f) {
		if ($f->getExtension() === 'php' && strpos($f->getPathname(), '/tests/') === false && strpos((string)file_get_contents($f->getPathname()), 'WebFolder::') !== false) {
			$files[] = $f->getPathname();
		}
	}
}
/** The commands started inside each WebFolder::run( ... ) of this source. */
$inside = function (string $source) use ($starts): array {
	$found = array();
	$tokens = token_get_all($source);
	for ($i = 0; $i < count($tokens) - 3; $i++) {
		if (!is_array($tokens[$i]) || !in_array($tokens[$i][1], array('WebFolder', 'self'), true) || !is_array($tokens[$i + 2]) || $tokens[$i + 2][1] !== 'run' || $tokens[$i + 3] !== '(') {
			continue;
		}
		for ($depth = 1, $j = $i + 4; $depth > 0 && $j < count($tokens); $j++) {
			if ($tokens[$j] === '(') { $depth++; } elseif ($tokens[$j] === ')') { $depth--; }
			if ($tokens[$j] === '`' || (is_array($tokens[$j]) && in_array(strtolower($tokens[$j][1]), $starts, true))) {
				$found[] = is_array($tokens[$j]) ? $tokens[$j][1] . ' line ' . $tokens[$j][2] : 'backtick';
			}
		}
	}
	return $found;
};
check($inside('<?php WebFolder::run($d, function () { exec("rm x"); });') !== array() && $inside('<?php WebFolder::run($d, $f); exec("x");') === array(),
	'the reader finds one inside and passes one after');
$bad = array();
foreach ($files as $f) {
	foreach ($inside((string)file_get_contents($f)) as $what) { $bad[] = substr($f, strlen($root)) . ': ' . $what; }
}
check($bad === array(), 'none in the ' . count($files) . ' files that write this way', implode(', ', $bad));

section('Every publisher writes in static_files this way');

$writers = array('includes/PackageFixPublisher.php', 'includes/SiteEnginePublisher.php', 'includes/LocalAiAppPublisher.php',
	'plugins/server_manager/includes/publish_upgrade.php', 'plugins/server_manager/includes/PackageFixChannel.php',
	'plugins/server_manager/includes/UpgradeRetention.php');
$missing = array_filter($writers, function ($rel) use ($root) { return strpos((string)@file_get_contents($root . '/' . $rel), 'WebFolder::') === false; });
check($missing === array(), 'each of them calls WebFolder', implode(', ', $missing));
$publish = (string)file_get_contents($root . '/plugins/server_manager/includes/publish_upgrade.php');
check(strpos($publish, "/uploads/") === false, 'a publish keeps nothing in uploads/');
check(preg_match('/tar -czf[^;]*escapeshellarg\(\$built\)/s', $publish) === 1, 'an archive is built in the run\'s own folder, then placed');

section('The owner a publish gives its files never reaches a folder the web user can change');

// The find of publish_adopt_created_files(), run here with this process standing for both users.
check(preg_match('/function publish_adopt_created_files.*?\n\t\}\n/s', $publish, $m) === 1 && preg_match("/'(find %1.*?-print 2>\/dev\/null)'/s", $m[0], $f) === 1, 'its find is read');
$find = isset($f[1]) ? preg_replace("/'\s*\.\s*'/", '', str_replace('\\\\', '\\', $f[1])) : 'false';
$me = posix_getpwuid($uid)['name'];
$tree = $scratch . '/adopt';
mkdir($tree . '/static_files/below', 0755, true);
mkdir($tree . '/public_html', 0755, true);
touch($tree . '/public_html/new');
touch($tree . '/static_files/below/new');
$run = function (string $web) use ($find, $tree, $me) {
	$cmd = sprintf(str_replace('-user root', '-user ' . escapeshellarg($me), $find), escapeshellarg($tree), escapeshellarg('@0'),
		escapeshellarg($tree . '/config'), escapeshellarg($tree . '/config/*'), escapeshellarg($web));
	return array_map(function ($p) use ($tree) { return substr($p, strlen($tree)); }, array_filter(explode("\n", (string)shell_exec($cmd))));
};
chmod($tree . '/static_files', 0777);
$got = $run('www-data');
check(in_array('/public_html/new', $got, true) && preg_grep('#^/static_files#', $got) === array(), 'it lists the tree\'s new file and nothing below the open folder', implode(' ', $got));

harness_finish();
