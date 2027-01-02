<?php
/** @joinery-test
 * name: upgrade_takes_only_the_release
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/utils/upgrade.php, public_html/includes/DeploymentHelper.php, public_html/includes/PackageSignature.php, public_html/includes/ReleaseProvenance.php, public_html/includes/server_rollout/management_node_first_boot.sh, public_html/plugins/server_manager/provisioning/site_first_boot.sh, maintenance_scripts/install_tools/install.sh]
 */
/**
 * What an upgrade puts on a site is the release it asked for and nothing else.
 *
 *  - a theme's or plugin's archive gives the one folder asked for, or nothing
 *    of it stays in staging
 *  - a release older than the one the site runs is refused, whatever the
 *    source or the database says, unless a person confirmed the downgrade
 *  - the whole staged tree is checked as the last step before it goes live
 *  - the staging folder is the run's own, and gone however the run ends
 *  - what root unpacks belongs to root, whatever the archive names
 *
 * utils/upgrade.php is never run here (any run upgrades): its functions, and
 * the lines between the signature check and the self-update, are taken out of
 * it and run on made-up archives signed with a key made here.
 *
 * Run: php tests/unit/upgrade_takes_only_the_release_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$tmp = harness_owned_scratch_dir('only_the_release');
$source = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
$sh = function (string $command): string {
	exec($command . ' 2>&1', $out, $rc);
	if ($rc !== 0) { throw new RuntimeException($command . ': ' . implode(' ', $out)); }
	return implode("\n", $out);
};

// --- upgrade.php's functions, in a namespace where a refusal is an exception ---
$pair = sodium_crypto_sign_keypair();
$key = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
file_put_contents($tmp . '/keys', base64_encode($key['public']) . "\n");
$code = '';
foreach (array('upgrade_read_version', 'upgrade_verify_staged', 'upgrade_refuse_older_core', 'upgrade_verify_whole_stage', 'upgrade_refuse_newer_than_core',
		'upgrade_refuse_other_copy',
		'download_extension_set', 'upgrade_make_own_dir', 'upgrade_claim_staging', 'upgrade_clear_staging') as $function) {
	$found = preg_match('/^\tfunction ' . $function . '\(.*?^\t}$/ms', $source, $m) === 1;
	check($found, "upgrade.php has $function()");
	$code .= $found ? $m[0] . "\n" : '';
}
eval('namespace OnlyTheRelease;
class Stopped extends \Exception {}
class PackageSignature extends \PackageSignature { static $keys;
	static function verify(string $dir, ?string $keys_file = null, array $opts = array()): \PackageVerdict { return parent::verify($dir, self::$keys, $opts); } }
PackageSignature::$keys = ' . var_export($tmp . '/keys', true) . ';
function upgrade_echo($m) {}
function out_step($m) {}
function out_alert(...$m) {}
function upgrade_verifier_ready($d) { return true; }
function upgrade_ensure_verify_keys(...$a) {}
function upgrade_proof_ready(...$a) {}
function upgrade_abort($title, $detail = "") { throw new Stopped(html_entity_decode(strip_tags($title . ": " . $detail))); }
' . $code);
foreach (array('PackageVerdict', 'DeploymentHelper', 'ReleaseProvenance') as $class) {
	class_exists($class);
	class_alias($class, 'OnlyTheRelease\\' . $class);
}

// --- made-up packages, and the source that serves them -----------------------
$put = function (string $path, string $bytes) { @mkdir(dirname($path), 0755, true); file_put_contents($path, $bytes); };
$plugin = function (string $root, string $name) use ($put, $key): string {
	$dir = $root . '/public_html/plugins/' . $name;
	$put($dir . '/plugin.json', json_encode(array('name' => $name, 'version' => '1.0.0')));
	$put($dir . '/includes/Code.php', "<?php // $name\n");
	$put($dir . '/filler', random_bytes(60000));
	TreeManifestPublisher::write($dir, $root, $key);
	return $dir;
};
$plugin($tmp . '/build', 'alpha');
$plugin($tmp . '/build', 'beta');
mkdir($tmp . '/served');
$pack = function (string $file, string $from, string $what, string $options = '') use ($tmp, $sh) {
	$sh("tar $options -czf " . escapeshellarg("$tmp/served/$file.tar.gz") . ' -C ' . escapeshellarg($from) . ' ' . $what);
};
$plugins = $tmp . '/build/public_html/plugins';
$pack('honest', $plugins, 'alpha');
$pack('two', $plugins, 'beta alpha');
$pack('loose', $plugins, 'alpha --transform=s,^alpha/plugin.json,plugin.json,');
file_put_contents("$tmp/served/cut.tar.gz", substr((string)file_get_contents("$tmp/served/two.tar.gz"), 0, (int)(filesize("$tmp/served/two.tar.gz") * 0.7)));
foreach (array('link' => 'ln -s /etc/hostname ', 'pipe' => 'mkfifo ') as $odd => $make) {
	$sh('mkdir -p ' . escapeshellarg("$tmp/$odd") . ' && cp -r ' . escapeshellarg("$plugins/alpha") . ' ' . escapeshellarg("$tmp/$odd/") . ' && rm '
		. escapeshellarg("$tmp/$odd/alpha/filler") . " && $make" . escapeshellarg("$tmp/$odd/alpha/filler"));
	$pack($odd, "$tmp/$odd", 'alpha');
}
mkdir($tmp . '/elsewhere');
mkdir($tmp . '/top');
symlink($tmp . '/elsewhere', $tmp . '/top/alpha');
$pack('top', $tmp . '/top', 'alpha');
$sh('cp -r ' . escapeshellarg($plugins) . ' ' . escapeshellarg("$tmp/changed"));
file_put_contents($tmp . '/changed/alpha/includes/Code.php', "<?php // changed\n");
$pack('changed', $tmp . '/changed', 'alpha');
$pack('open', $plugins, 'alpha', '--mode=a+rwxs');

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$null = array('file', '/dev/null', 'w');
$server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tmp . '/served'), array(array('pipe', 'r'), $null, $null), $pipes);
harness_defer(function () use (&$server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } });
for ($i = 0, $up = false; $i < 50 && !$up; $i++) {
	$up = (bool)@fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
	if (!$up) { usleep(100000); }
}
check($up, 'the made-up source is up');

// ---------------------------------------------------------------------------
section('A plugin\'s archive gives the one folder asked for, or nothing');

$stage = $tmp . '/stage';
$here = function () use ($stage): array {   // what lies in staging that was not there before the download
	return array_merge(array_values(array_diff(scandir("$stage/public_html/plugins"), array('.', '..'))),
		array_values(array_diff(scandir($stage), array('.', '..', 'public_html'))));
};
$download = function (string $file) use ($stage, $port): string {
	harness_remove_tree($stage);
	mkdir($stage . '/public_html/plugins', 0755, true);
	$skipped = array();
	try {
		$taken = \OnlyTheRelease\download_extension_set(array('alpha'), array('alpha' => "http://127.0.0.1:$port/$file.tar.gz"),
			'plugin', 'plugins', $stage . '/public_html', '0.8.831', $skipped);
		return $taken === array('alpha') || $taken === 1 ? 'taken' : 'left out: ' . implode(' ', $skipped);
	} catch (\OnlyTheRelease\Stopped $e) {
		return 'stopped: ' . $e->getMessage();
	}
};
$said = $download('honest');
check($said === 'taken' && $here() === array('alpha') && is_file($stage . '/public_html/plugins/alpha/includes/Code.php'), 'an honest one is taken', $said);
foreach (array('two' => 'one with a second folder', 'loose' => 'one with a file beside its folder', 'cut' => 'one that ends in the middle', 'link' => 'one with a link in it',
		'pipe' => 'one with a pipe in it', 'top' => 'one whose folder is a link') as $file => $what) {
	$said = $download($file);
	check(strpos($said, 'left out: ') === 0 && $here() === array(), "$what is left out, and nothing of it stays in staging", "$said; staging: " . implode(' ', $here()));
}
check(scandir($tmp . '/elsewhere') === array('.', '..'), 'nothing was written through a link');
$said = $download('changed');
check(strpos($said, 'stopped: Upgrade refused: the plugin alpha did not verify') === 0 && !file_exists($stage . '/public_html/plugins/alpha'),
	'one that does not verify ends the upgrade, and was never in the staged tree', $said);
$said = $download('open');
check($said === 'taken' && $sh('find ' . escapeshellarg($stage . '/public_html/plugins/alpha') . ' -perm /7022') === '',
	'modes that let others write are not taken over', $said);

// ---------------------------------------------------------------------------
section('A package is taken only as the copy the release holds');

$hash = PackageSignature::statementSubject((string)file_get_contents($plugins . '/alpha/RELEASE_MANIFEST'));
// The downloaded core's own statement, in staging beside the package's place.
$holding = function (?array $artifacts) use ($stage, $port, $put): string {
	harness_remove_tree($stage);
	mkdir($stage . '/public_html/plugins', 0755, true);
	if ($artifacts !== null) {
		$put($stage . '/public_html/RELEASE_STATEMENT', json_encode(array('envelope' => array('payload' => base64_encode(json_encode(
			array('version' => '0.8.831', 'artifacts' => $artifacts)))))));
	}
	$skipped = array();
	try {
		$taken = \OnlyTheRelease\download_extension_set(array('alpha'), array('alpha' => "http://127.0.0.1:$port/honest.tar.gz"),
			'plugin', 'plugins', $stage . '/public_html', '0.8.831', $skipped);
		return $taken === array('alpha') ? 'taken' : 'left out: ' . implode(' ', $skipped);
	} catch (\OnlyTheRelease\Stopped $e) {
		return 'stopped: ' . $e->getMessage();
	}
};
check($holding(array('core' => 'x', 'plugin/alpha' => $hash)) === 'taken', 'the copy it holds is taken');
$said = $holding(array('core' => 'x', 'plugin/alpha' => str_repeat('0', 64)));
check(strpos($said, 'stopped: Upgrade stopped: a package of another release') === 0 && strpos($said, 'plugin alpha') !== false
	&& !file_exists($stage . '/public_html/plugins/alpha'), 'another copy, signed like it, ends the upgrade before anything is deployed', $said);
$said = $holding(array('core' => 'x', 'plugin/alpha' => ''));
check(strpos($said, 'stopped: ') === 0, 'so does one the release names without a hash', $said);
$said = $holding(array('core' => 'x', 'theme/alpha' => $hash));
check($said === 'left out: Plugin: alpha — release 0.8.831 holds no plugin of this name' && !file_exists($stage . '/public_html/plugins/alpha'),
	'one the release does not hold is left out, and the upgrade goes on', $said);
check($holding(null) === 'taken', 'a core with no statement: the signature alone decides');
$said = $holding(array());
check(strpos($said, 'stopped: Upgrade stopped: the release could not be read') === 0 && !file_exists($stage . '/public_html/plugins/alpha'),
	'a core whose statement names nothing it holds ends the upgrade', $said);

// ---------------------------------------------------------------------------
section('An older release than the one running is refused');

// The script's own lines, from the signature check to the self-update.
$from = strpos($source, '// VERIFY THE CORE ARCHIVE');
$to = strpos($source, '// SELF-UPDATE CHECK');
check($from !== false && $to !== false && $from < $to, 'the lines are found');
$part = substr($source, $from, $to - $from);
$part = '{ //' . substr($part, 0, (int)strrpos($part, '// ====='));
if (strpos($part, '} // end if (!$resuming_after_self_update)') === false) { $part .= "\n}"; }
$floor = function (?string $staged, ?string $live, bool $resuming = false, bool $confirmed = false) use ($tmp, $part, $key, $put): string {
	harness_remove_tree($tmp . '/floor');
	$full_site_dir = $tmp . '/floor/site';
	$live_directory = $full_site_dir . '/public_html';
	$stage_location = $tmp . '/floor/stage/';
	$stage_directory = $stage_location . 'public_html';
	mkdir($live_directory, 0755, true);
	$put($stage_directory . '/serve.php', "<?php\n");
	$put($stage_location . 'maintenance_scripts/a.sh', "#!/bin/bash\n");
	if ($staged !== null) { $put($stage_directory . '/VERSION', $staged . "\n"); }
	if ($live !== null) { $put($live_directory . '/VERSION', $live . "\n"); }
	TreeManifestPublisher::write(rtrim($stage_location, '/'), rtrim($stage_location, '/'), $key);
	// What the source and the database say about the two: nothing to go by.
	$decode_response = array('system_version' => '0.9.999');
	$current_version = '0.1.0';
	$server_version = '0.9.999';
	$resuming_after_self_update = $resuming;
	$verbose = false;
	$is_cli = true;
	$force_upgrade = $confirm_downgrade_cli = $confirmed;
	try {
		eval('namespace OnlyTheRelease; ' . $part);
		return 'goes on';
	} catch (\OnlyTheRelease\Stopped $e) {
		return $e->getMessage();
	}
};
foreach (array('on a first run' => false, 'on the re-run after a self-update' => true) as $when => $resuming) {
	$said = $floor('0.8.99', '0.8.830', $resuming);
	check(strpos($said, 'Upgrade refused: the release is older than the one running') === 0 && strpos($said, '0.8.99') !== false
		&& strpos($said, '0.8.830') !== false && strpos($said, '--force-upgrade --confirm-downgrade') !== false,
		"an older one $when, and it says how a person goes back on purpose", $said);
}
check($floor('0.8.99', '0.8.830', false, true) === 'goes on', 'a downgrade a person confirmed goes on');
foreach (array('0.8.831' => 'a newer one goes on', '0.8.830' => 'so does the same one, a reinstall', '0.9.0' => 'and a later line') as $staged => $what) {
	check($floor((string)$staged, '0.8.830') === 'goes on', $what);
}
check(strpos($floor(null, '0.8.830'), 'Upgrade refused: the release names no version') === 0, 'one that names no version is refused');
check(strpos($floor('0.8.831-x', '0.8.830'), 'Upgrade refused: the release names no version') === 0, 'so is one whose version is not three numbers');
check($floor('0.8.831', null) === 'goes on', 'a site whose own VERSION cannot be read is upgraded, which gives it one');

// ---------------------------------------------------------------------------
section('The whole staged tree is checked before it goes live');

harness_remove_tree($stage);
$put($stage . '/public_html/VERSION', "0.8.831\n");
$put($stage . '/public_html/serve.php', "<?php\n");
$put($stage . '/maintenance_scripts/install_tools/a.sh', "#!/bin/bash\n");
foreach (array('/maintenance_scripts/install_tools', '/config') as $folder) {   // as a core archive carries it
	$put($stage . $folder . '/default_Globalvars_site.php', "<?php // the template\n");
}
mkdir($stage . '/public_html/plugins');
mkdir($stage . '/public_html/theme');
TreeManifestPublisher::write($stage, $stage, $key);
$in = $stage . '/public_html/plugins';
$sh('cp -r ' . escapeshellarg("$plugins/alpha") . ' ' . escapeshellarg("$in/"));
$put("$in/mine/plugin.json", '{}');                                         // this site's own, signed by nobody
symlink($tmp . '/elsewhere', "$in/linked");                                  // one it has as a link
$sh('mkdir ' . escapeshellarg("$in/.original") . ' && cp -r ' . escapeshellarg("$plugins/beta") . ' ' . escapeshellarg("$in/.original/mine.next"));
$put("$in/.replaced/alpha.20270101T000000/plugin.json", '{}');
$kept = array('plugins/mine', 'plugins/linked', 'plugins/.original/mine.next', 'plugins/.replaced/alpha.20270101T000000');
$whole = function (array $taken = array('alpha'), ?array $keeps = null) use ($stage, $kept): string {
	if (!function_exists('OnlyTheRelease\\upgrade_verify_whole_stage')) { return 'there is no such check'; }
	try {
		\OnlyTheRelease\upgrade_verify_whole_stage($stage . '/', array('theme' => array(), 'plugin' => $taken), $keeps ?? $kept);
		return 'ok';
	} catch (\OnlyTheRelease\Stopped $e) {
		return $e->getMessage();
	}
};
check($whole() === 'ok', 'the core, a plugin it downloaded and what the site keeps of its own: on it goes', $whole());
foreach ($kept as $i => $one) {
	$said = $whole(array('alpha'), array_values(array_diff($kept, array($one))));
	check(strpos($said, 'Upgrade refused') === 0 && strpos($said, $one) !== false, "$one is there because this run kept it, not because it is there", $said);
}
check(strpos($whole(array()), 'plugins/alpha was not put there by this upgrade') !== false, 'a signed plugin nobody downloaded is refused');
$q = function (string $path) use ($stage): string { return escapeshellarg($stage . '/' . $path); };
$k = escapeshellarg($tmp . '/put_by');
foreach (array(
	'a folder nobody asked for'        => array('mkdir ' . $q('public_html/plugins/gamma'), 'rmdir ' . $q('public_html/plugins/gamma')),
	'a loose file among the themes'    => array('touch ' . $q('public_html/theme/x.php'), 'rm ' . $q('public_html/theme/x.php')),
	'a file more in the core'          => array('touch ' . $q('public_html/x.php'), 'rm ' . $q('public_html/x.php')),
	'a file at the top of staging'     => array('touch ' . $q('x'), 'rm ' . $q('x')),
	'a core file gone'                 => array('mv ' . $q('public_html/serve.php') . " $k", "mv $k " . $q('public_html/serve.php')),
	'a core file changed'              => array('cp -p ' . $q('public_html/serve.php') . " $k; echo x >> " . $q('public_html/serve.php'), "mv $k " . $q('public_html/serve.php')),
	'a downloaded plugin changed'      => array('cp -p ' . $q('public_html/plugins/alpha/plugin.json') . " $k; echo x >> " . $q('public_html/plugins/alpha/plugin.json'), "mv $k " . $q('public_html/plugins/alpha/plugin.json')),
	'a link in the core'               => array('ln -s /etc ' . $q('public_html/etc'), 'rm ' . $q('public_html/etc')),
	'a download left half done'        => array('mkdir ' . $q('.package-00'), 'rmdir ' . $q('.package-00')),
) as $what => $case) {
	$sh($case[0]);
	$said = $whole();
	$sh($case[1]);
	check(strpos($said, 'Upgrade refused') === 0 && $whole() === 'ok', "refused: $what", $said);
}
$check_at = strpos($source, "\t\tupgrade_verify_whole_stage(\$stage_location, \$taken, \$kept_in_staging);");
$order = array(strpos($source, 'DeploymentHelper::copyPreservedToStaging('), strpos($source, 'DeploymentHelper::schemaAhead($stage_location'), $check_at,
	strpos($source, "out_step('Deploying Upgrade')"), strpos($source, '$swap = DeploymentHelper::swapLiveTree('));
$sorted = $order;
sort($sorted);
check(!in_array(false, $order, true) && $order === $sorted, 'it is asked after the last thing that runs staged code, and before the site\'s code changes', json_encode($order));

// ---------------------------------------------------------------------------
section('Staging is the run\'s own, and gone when the run ends');

$own = $tmp . '/own';
$made = function () use ($own): string {
	if (!function_exists('OnlyTheRelease\\upgrade_make_own_dir')) { return 'there is no such step'; }
	$umask = umask(077);
	$why = \OnlyTheRelease\upgrade_make_own_dir($own . '/');
	umask($umask);
	clearstatcache();
	return $why !== '' ? $why : sprintf('%o', fileperms($own) & 07777) . ' ' . count(scandir($own)) . (is_link($own) ? ' link' : '');
};
check($made() === '755 2', 'made where there was none: others read it, nobody else writes it', $made());
$put($own . '/.left/x', 'x');
chmod($own, 0777);
check($made() === '755 2', 'what was in it is gone, dot names too, and so is its mode', $made());
harness_remove_tree($own);
$put($tmp . '/elsewhere/keep', 'keep');
symlink($tmp . '/elsewhere', $own);
check($made() === '755 2' && file_get_contents($tmp . '/elsewhere/keep') === 'keep', 'a link in its place is removed and what it names is left', $made());

// A run is a process: each kind of end, in one of its own.
$child = function (string $end, bool $claims) use ($tmp, $code, $own, $put): string {
	$put($own . '/public_html/.hidden', 'x');
	file_put_contents($tmp . '/run.php', "<?php\nini_set('display_errors', '0'); ini_set('log_errors', '0');\n$code\n"
		. ($claims ? 'upgrade_claim_staging(' . var_export($own . '/', true) . ");\n" : '') . $end . "\n");
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/run.php') . ' 2>&1', $out, $rc);
	clearstatcache();
	return $rc . ' ' . (file_exists($own) ? 'there' : 'gone') . ($out ? ' ' . implode(' ', $out) : '');
};
foreach (array('exit(1);' => '1 gone', 'exit;' => '0 gone', '' => '0 gone', 'throw new Exception("x");' => '255 gone', 'no_such_function();' => '255 gone',
		'echo upgrade_clear_staging() ? "cleared" : "not", "|", upgrade_clear_staging() ? "nothing left to do" : "not";' => '0 gone cleared|nothing left to do') as $end => $want) {
	$said = $child($end, true);
	check($said === $want, 'ends with ' . ($end === '' ? 'the last line' : $end), $said);
}
check($child('exit(1);', false) === '1 there', 'a run that made none, because another run holds the lock, leaves the other\'s alone');

// ---------------------------------------------------------------------------
section('What root unpacks is root\'s');

// As root tar would take owners and modes from the archive: each place that
// unpacks a release or a package as root says it does not want them.
$without = array('--no-same-owner', '--no-same-permissions', '--no-overwrite-dir');
foreach (array('public_html/includes/DeploymentHelper.php', 'maintenance_scripts/install_tools/install.sh', 'public_html/includes/server_rollout/management_node_first_boot.sh',
		'public_html/plugins/server_manager/provisioning/site_first_boot.sh') as $file) {
	if (!is_file(PathHelper::getSiteRoot() . '/' . $file)) { continue; }   // a site without that plugin
	$text = (string)file_get_contents(PathHelper::getSiteRoot() . '/' . $file);
	$text = (string)preg_replace('/^\s*(#|\/\/|\*).*$/m', '', $text);
	$count = preg_match_all('/\btar -?xzf .{0,200}/s', $text, $lines);
	$bare = array_filter($lines[0], function ($line) use ($without) { foreach ($without as $option) { if (strpos($line, $option) === false) { return true; } } return false; });
	check($count > 0 && $bare === array(), "$file: $count place(s), each without the archive's owners and modes", implode(' | ', $bare));
}
check(preg_match('/[\'"`]\s*(?:umask \d+;\s*)?tar -?x/', $source) === 0 && strpos($source, 'ZipArchive') === false, 'utils/upgrade.php unpacks nothing itself');
// The folder it unpacks into keeps its mode, though the archive names one for it.
mkdir($tmp . '/core', 0777);
chmod($tmp . '/core', 0777);
$put($tmp . '/core/public_html/serve.php', "<?php\n");
$pack('core', $tmp . '/core', '.');
mkdir($tmp . '/into', 0755);
$said = method_exists('DeploymentHelper', 'unpackArchive') ? DeploymentHelper::unpackArchive("$tmp/served/core.tar.gz", $tmp . '/into') : 'there is no such function';
clearstatcache();
check($said === '' && (fileperms($tmp . '/into') & 07777) === 0755 && is_file($tmp . '/into/public_html/serve.php'), 'the folder keeps the mode it was made with', $said);

harness_finish();
