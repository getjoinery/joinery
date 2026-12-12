<?php
/**
 * @joinery-test
 * name: go_build_account
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/GoBinaryPublisher.php, public_html/includes/ReleaseVerifier.php, public_html/plugins/server_manager/includes/AgentDistPublisher.php]
 */

/**
 * Root does not run the Go compiler in a publish (specs/root_loads_no_plugin_class.md
 * WP8a part 2). GoBinaryPublisher::goBuild() is the one place a publish compiles;
 * as root it runs as the repository's owner and only the built file's bytes come
 * back. This holds the pieces that can be tried without root, and reads the two
 * publishers for the wiring.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$root = dirname(__DIR__, 2);
$core = (string)file_get_contents($root . '/includes/GoBinaryPublisher.php');
$agent = (string)file_get_contents($root . '/plugins/server_manager/includes/AgentDistPublisher.php');

section('One place compiles, and it takes the account');
check(substr_count($core, ' build -buildvcs=false') === 1, 'GoBinaryPublisher has one go build command line');
check(substr_count($agent, ' build -buildvcs=false') === 0, 'AgentDistPublisher has no go build command line of its own');
check(strpos($agent, 'GoBinaryPublisher::goBuild(') !== false, 'AgentDistPublisher builds through GoBinaryPublisher::goBuild()');
check(preg_match('/static::goBuild\([^;]*\$account\);/', $core) === 1, 'GoBinaryPublisher::buildBinary() passes the account to goBuild()');
check(preg_match('/\$account = static::buildAccount\(\$full_site_dir\);/', $core) === 1, 'GoBinaryPublisher::publish() asks for the build account');
check(preg_match_all('/\$account = GoBinaryPublisher::buildAccount\(\$full_site_dir\);/', $agent) === 2, 'AgentDistPublisher::publish() asks for the build account before each of its two builds');
check(strpos($core, "if (\$owner === DeploymentHelper::WEB_USER)") !== false, 'a repository the web user owns is refused');
check(substr_count($core, '@unlink($to)') === 1, 'only the copy this process made is removed by this process');
check(preg_match_all('/privateCacheRoot\((?:static::CACHE_ROOT|self::BUILD_CACHE)\)/', $core . $agent) === 0,
	'no publisher asks for a build cache without saying whose');
check(preg_match_all('/officialGo\(self::findGo\(\)[^;]*\$account\);|officialGo\(static::findGo\(\)[^;]*\$account\);/', $core . $agent) === 2,
	'both publishers fetch the toolchain as the build account');

section('The verifier compiles the same way');
$verifier = (string)file_get_contents($root . '/includes/ReleaseVerifier.php');
check(substr_count($verifier, ' build -buildvcs=false') === 0, 'ReleaseVerifier has no go build command line of its own');
check(strpos($verifier, 'GoBinaryPublisher::goBuild($go, $src, $goarch, $ldflags, $out, $this->build_dir, $this->build_account)') !== false,
	'ReleaseVerifier rebuilds through goBuild() with its build account');
check(preg_match('/officialGo\(\$downloader, \$src, [^;]*\$account\);/', $verifier) === 1, 'ReleaseVerifier fetches the toolchain as its build account');
check(strpos($verifier, "const BUILD_ACCOUNT = 'nobody';") !== false, 'as root the verifier compiles as an account that owns nothing');

section('The build account');
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
	check(GoBinaryPublisher::buildAccount(dirname($root)) === null, 'a publish that is not root builds as itself');
}
check(GoBinaryPublisher::asAccount(null, 'true') === 'true', 'with no account a command is unchanged');
if (is_executable('/usr/sbin/runuser')) {
	$wrapped = GoBinaryPublisher::asAccount('builder', "cd '/a b' && go build 2>&1");
	check(strpos($wrapped, "/usr/sbin/runuser -u 'builder' -- /usr/bin/env -i PATH=") === 0, 'with an account a command runs as it, from an empty environment');
	$tail = ' /usr/bin/setsid -w /bin/sh -c ' . escapeshellarg("cd '/a b' && go build 2>&1") . ' </dev/null';
	check(substr($wrapped, -strlen($tail)) === $tail, 'in a session of its own with no input, the command one escaped word');
	// The part after runuser, run here as this account: the exit code and the output come back.
	$inner = substr($wrapped, strpos($wrapped, '/usr/bin/env -i'));
	exec(str_replace(escapeshellarg("cd '/a b' && go build 2>&1"), escapeshellarg('echo out; echo err >&2; exit 7'), $inner) . ' 2>&1', $lines, $code);
	check($code === 7 && $lines === array('out', 'err'), 'the wrapped command returns its exit code and its output');
}
$refused = '';
try { GoBinaryPublisher::asAccount('a;b', 'true'); } catch (Exception $e) { $refused = $e->getMessage(); }
check(strpos($refused, 'not an account name') === 0, 'a name that is not an account name is refused');

section('Taking the built file back');
$dir = harness_scratch_dir('go_build_account');
$me = posix_geteuid();
file_put_contents($dir . '/built', str_repeat('x', 5000));
GoBinaryPublisher::takeBack($dir . '/built', $dir . '/taken', $me);
check(@file_get_contents($dir . '/taken') === str_repeat('x', 5000), 'a plain file of the build account is copied whole');

$try = function ($from, $to, $uid) {
	try { GoBinaryPublisher::takeBack($from, $to, $uid); } catch (Exception $e) { return $e->getMessage(); }
	return '';
};
symlink('/etc/hostname', $dir . '/link');
check($try($dir . '/link', $dir . '/t_link', $me) !== '' && !file_exists($dir . '/t_link'), 'a link in its place is refused and nothing is written');
link($dir . '/built', $dir . '/second_name');
check($try($dir . '/second_name', $dir . '/t_hard', $me) !== '' && !file_exists($dir . '/t_hard'), 'a file with a second name is refused');
unlink($dir . '/second_name');
check($try('/etc/hostname', $dir . '/t_other', $me) !== '' && !file_exists($dir . '/t_other'), 'a file of another account is refused');
check($try($dir, $dir . '/t_dir', $me) !== '', 'a directory is refused');
check($try($dir . '/built', $dir . '/taken', $me) !== '' && filesize($dir . '/taken') === 5000, 'a destination that exists is refused and left as it was');

harness_finish();
