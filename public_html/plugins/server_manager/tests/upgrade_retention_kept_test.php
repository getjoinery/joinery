<?php
/** @joinery-test
 * name: upgrade_retention_kept
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/includes/UpgradeRetention.php, plugins/server_manager/utils/keep_applied_archive.php, utils/upgrade.php]
 */

/**
 * upgrade_retention_kept (B55, from the final copy test's C8): a management
 * node keeps the signed core archive of each release it upgrades to, as
 * received, where it keeps the ones it publishes, so a copy of one of its
 * sites onto a host can install that release (ReleaseManifestSource reads it).
 * The kept archives are pruned by the rules published ones follow: the newest
 * N stay, and so does any release this node or one of its nodes runs. Driven
 * against an archive directory of the test's own.
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$tag = bin2hex(random_bytes(3));
$dir = harness_scratch_dir('upgrade_retention_kept') . '/' . $tag;
mkdir($dir, 0770);
UpgradeRetention::$archive_dir = $dir;
harness_defer(function () use ($dir) {
	UpgradeRetention::$archive_dir = null;
	array_map('unlink', glob($dir . '/*') ?: array());
	@rmdir($dir);
});

// An archive as the upgrade hands it over: an open stream. gzip's two first
// bytes, then the body.
$gz = "\x1f\x8b";
$download = function (string $body) {
	$h = fopen('php://temp', 'w+b');
	fwrite($h, $body);
	rewind($h);
	return $h;
};
// Kept with the hash the sender took of what it sent.
$keep = function (string $body, string $version) use ($download) {
	return UpgradeRetention::keep_applied_stream($download($body), $version, hash('sha256', $body));
};

section('A management node keeps the archive it applied, as received');

check(UpgradeRetention::wants_applied_archive('7.0.3') && !UpgradeRetention::wants_applied_archive('7.0'), 'a release not held yet is wanted; a malformed version is not');
$kept = $keep($gz . 'SIGNED ARCHIVE 7.0.3', '7.0.3');
check($kept === $dir . '/joinery-core-7.0.3.tar.gz' && is_file($kept), 'the archive is kept under the name a published one has', $kept);
check(file_get_contents($kept) === $gz . 'SIGNED ARCHIVE 7.0.3', 'byte for byte as received');
check(!UpgradeRetention::wants_applied_archive('7.0.3'), 'and is not wanted a second time');
check((fileperms($kept) & 0777) === 0644 && !file_exists($kept . '.part'), 'readable, and no partial file left');

file_put_contents($dir . '/joinery-core-7.0.2.tar.gz', 'PUBLISHED 7.0.2');
check($keep($gz . 'ANOTHER 7.0.2', '7.0.2') === ''
	&& file_get_contents($dir . '/joinery-core-7.0.2.tar.gz') === 'PUBLISHED 7.0.2',
	'an archive this node already holds (a publisher\'s own) is never replaced');
check($keep($gz . 'X', '7.0') === ''
	&& $keep('', '7.0.4') === ''
	&& $keep('<html>not an archive</html>', '7.0.4') === ''
	&& UpgradeRetention::keep_applied_stream(null, '7.0.4', str_repeat('0', 64)) === ''
	&& UpgradeRetention::keep_applied_stream($download($gz . 'CUT SHORT'), '7.0.4', hash('sha256', $gz . 'CUT SHORT, THE REST NEVER CAME')) === '',
	'nothing is kept for a malformed version, empty input, input that is not gzip, no stream, or input that is not what the sender hashed');
check(!file_exists($dir . '/joinery-core-7.0.4.tar.gz') && !file_exists($dir . '/joinery-core-7.0.4.tar.gz.part'), 'and no file or partial file is left');

section('Kept archives are pruned by the rules published ones follow');

foreach (array('7.0.1', '7.0.4') as $v) {
	$keep($gz . 'SIGNED ARCHIVE ' . $v, $v);
}
$own = LibraryFunctions::get_joinery_version();
if ($own !== '' && !file_exists($dir . '/joinery-core-' . $own . '.tar.gz')) {
	file_put_contents($dir . '/joinery-core-' . $own . '.tar.gz', 'OWN');
}
// A node of this management node still runs 7.0.1: its copy would need it.
$n = new ManagedNode(NULL);
$n->set('mgn_name', harness_fixture_name('URK ' . $tag));
$n->set('mgn_slug', 'harnessurk-' . $tag);
$n->set('mgn_uptime_enabled', false);
$n->set('mgn_host', '192.0.2.77');
$n->set('mgn_joinery_version', '7.0.1');
$n->save();
$n->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', $n->key);

check(UpgradeRetention::prune_kept(0)['removed'] === array(), 'retention set to keep all removes nothing');
$report = UpgradeRetention::prune_kept(1);
$left = array_map(function ($f) { return basename($f); }, glob($dir . '/joinery-core-*.tar.gz'));
sort($left);
check(in_array('joinery-core-7.0.4.tar.gz', $left, true), 'the newest kept archive stays', implode(' ', $left));
check(in_array('joinery-core-7.0.1.tar.gz', $left, true), 'so does one a node of this management node runs', implode(' ', $left));
check($own === '' || in_array('joinery-core-' . $own . '.tar.gz', $left, true), 'and the one this management node runs');
sort($report['removed']);
check($report['removed'] === array('7.0.2', '7.0.3') && !in_array('joinery-core-7.0.3.tar.gz', $left, true),
	'the rest go', json_encode($report));

section('Published and kept archives share one newest N');

// A published release newer than every kept one fills the allowance: the
// kept ones get no newest N of their own beside it.
foreach (array('7.0.5', '7.0.6') as $v) {
	$keep($gz . 'SIGNED ARCHIVE ' . $v, $v);
}
file_put_contents($dir . '/joinery-core-7.0.9.tar.gz', 'PUBLISHED 7.0.9');
// Never committed: anything else on this database would take the row for the newest release.
$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$pub = new Upgrade(NULL);
$pub->set('upg_major_version', 7);
$pub->set('upg_minor_version', 0);
$pub->set('upg_patch_version', 9);
$pub->set('upg_name', 'joinery-core-7.0.9.tar.gz');
$pub->save();
$report = UpgradeRetention::prune_kept(1);
$db->rollBack();
$left = array_map(function ($f) { return basename($f); }, glob($dir . '/joinery-core-*.tar.gz'));
check(!in_array('joinery-core-7.0.6.tar.gz', $left, true) && !in_array('joinery-core-7.0.5.tar.gz', $left, true),
	'with the newest one published, the kept ones beyond it go', implode(' ', $left) . ' ' . json_encode($report));
check(in_array('joinery-core-7.0.9.tar.gz', $left, true), 'the published one is never prune_kept\'s to remove');
check(in_array('joinery-core-7.0.1.tar.gz', $left, true), 'a release a node runs still stays');

section('upgrade.php keeps it before it empties its download folder, on a management node only');

$up = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
$keep_at = strpos($up, 'upgrade_open_own_file($file_download_location)');
$purge_at = strpos($up, '// Empty the archive directory.');
check($keep_at !== false && $purge_at !== false && $keep_at < $purge_at, 'the applied archive is kept before the download folder is emptied');
// The re-run a self-update re-execs skips the download, so the path is set
// before that branch: the archive its parent downloaded is the one it keeps.
$path_at = strpos($up, '$file_download_location = $archive_location . basename(');
$branch_at = strpos($up, 'if (!$resuming_after_self_update) {');
check($path_at !== false && $branch_at !== false && $path_at < $branch_at,
	'the re-run after a self-update knows where the archive was downloaded, so it keeps it too');
// upgrade.php runs as root and loads core's code only: the plugin's own tool
// keeps the archive, as the web user, fed on its standard input.
check(preg_match('/^[^*\/\n]*UpgradeRetention::/m', $up) === 0 && strpos($up, "class_exists('UpgradeRetention')") === false,
	'upgrade.php names no server_manager class');
check(strpos($up, "DeploymentHelper::asWebUser('/usr/bin/php ' . escapeshellarg(\$keep_tool)") !== false,
	'the plugin\'s tool is started as the web user');

check(strpos($up, "' < '") === false || strpos($up, "' < ' . escapeshellarg(\$file_download_location)") === false,
	'the archive is never reopened by its path for the tool');

section('Root opens its own file once, and checks what it opened');

// The download folder is the web user's to write. upgrade.php's opener is
// lifted out and run on a folder of the test's own.
check(preg_match('/\n\tfunction upgrade_open_own_file\(\$path\) \{.*?\n\t\}\n/s', $up, $fn) === 1, 'upgrade_open_own_file is found');
eval(preg_replace('/^\s*function upgrade_open_own_file/', 'function urk_open_own_file', trim($fn[0] ?? 'function urk_open_own_file($p) { return null; }')));
$mine = $dir . '/download.tar.gz';
file_put_contents($mine, $gz . 'MINE');
$h = urk_open_own_file($mine);
check(is_resource($h) && stream_get_contents($h) === $gz . 'MINE', 'a plain file of its own is opened');
if (is_resource($h)) { fclose($h); }
$secret = $dir . '/secret';
file_put_contents($secret, 'SECRET');
symlink($secret, $dir . '/link.tar.gz');
check(urk_open_own_file($dir . '/link.tar.gz') === null, 'a link at the path is not opened for anyone');
link($secret, $dir . '/hard.tar.gz');
check(urk_open_own_file($dir . '/hard.tar.gz') === null, 'nor a second name for another file');
check(urk_open_own_file($dir) === null && urk_open_own_file($dir . '/none') === null && urk_open_own_file('') === null, 'nor a folder, a missing file or no path');
unlink($dir . '/link.tar.gz'); unlink($dir . '/hard.tar.gz'); unlink($secret); unlink($mine);
check(strpos($fn[0] ?? '', "\$is_root && \$open['uid'] !== 0") !== false, 'as root, only a file root owns');

section('The tool: keep_applied_archive.php');

$tool = PathHelper::getIncludePath('plugins/server_manager/utils/keep_applied_archive.php');
$run_tool = function (array $args, string $stdin) use ($tool): array {
	$proc = proc_open(array_merge(array(PHP_BINARY, $tool), $args), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	fwrite($pipes[0], $stdin); fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	return array(proc_close($proc), trim((string)$out));
};
$h64 = str_repeat('a', 64);
foreach (array(array(), array('7.0', $h64), array('7.0.3'), array('7.0.3', 'x'), array('7.0.3', $h64, 'x'), array('../7.0.3', $h64)) as $bad) {
	list($code, ) = $run_tool($bad, '');
	check($code === 2, 'bad usage is refused: ' . json_encode($bad));
}
$source = (string)file_get_contents($tool);
check(strpos($source, "!function_exists('posix_geteuid') || posix_geteuid() === 0") !== false
		&& strpos($source, 'posix_geteuid() === 0') < strpos($source, 'require_once('),
	'it refuses to run as root, or where it cannot tell, before it loads the site');
check(strpos($source, "class_exists('UpgradeRetention')") < strpos($source, 'keep_applied_stream(STDIN'),
	'where server_manager is not active it reads nothing: a site that is not a management node keeps nothing');
// This site's own running version is already held or not; either way the
// tool answers with one KEPT= line and exit 0, and an input that is not an
// archive keeps nothing.
if (!(function_exists('posix_geteuid') && posix_geteuid() === 0)) {
	list($code, $out) = $run_tool(array('0.0.1', hash('sha256', '<html>not an archive</html>')), '<html>not an archive</html>');
	check($code === 0 && $out === 'KEPT=', 'input that is not an archive answers KEPT= and keeps nothing', $out);
	check(!file_exists(dirname(PathHelper::getBasePath()) . '/static_files/joinery-core-0.0.1.tar.gz')
		&& !file_exists(PathHelper::getBasePath() . '/static_files/joinery-core-0.0.1.tar.gz'), 'and no file is left in static_files');
}

harness_finish();
