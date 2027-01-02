<?php
/** @joinery-test
 * name: bundle_manifest_fetch
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/ThemeManager.php, includes/DeploymentHelper.php, maintenance_scripts/sysadmin_tools/install_bundle.php, maintenance_scripts/install_tools/_site_init.sh, maintenance_scripts/install_tools/install.sh, includes/InstallReport.php]
 */
/**
 * A fresh install's plugin bundle reads the upgrade source's published-archives
 * manifest (B7, 2026-11-27: one unanswered read cost a test install Mailbox and
 * the AI assistant, with no reason given and nothing in the summary).
 *
 *   - DeploymentHelper::fetchReleaseManifest asks again on a failure that can
 *     pass, stops on one that cannot, and names what failed;
 *   - a plugin the site does not have is installed from a verified package or
 *     not at all, and one it had before is left as it is;
 *   - a bundle that did not install is recorded for the install summary and the
 *     setup wizard, with the command that runs it again.
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

function bmf_run(array $answers, array $waits = array(5, 15, 30)) {
	$slept = array();
	$calls = 0;
	$r = DeploymentHelper::fetchReleaseManifest('https://src.example/', $waits,
		function ($url) use (&$answers, &$calls) { $calls++; return array_shift($answers); },
		function ($s) use (&$slept) { $slept[] = $s; });
	return array($r, $calls, $slept);
}
$ok = array(200, '{"published_plugins":[{"name":"mailbox","url":"https://src.example/p.tgz"}]}', '');

section('A failure that can pass is asked again');
list($r, $calls, $slept) = bmf_run(array(array(503, 'busy', ''), array(0, '', 'Connection timed out'), $ok));
check(is_array($r['manifest']) && $calls === 3 && $slept === array(5, 15), 'a 503 then a timeout, then the manifest: three tries, 5 and 15 s apart', json_encode(array($r, $calls, $slept)));
check($r['url'] === 'https://src.example/utils/upgrade?serve-upgrade=1', 'the manifest URL is built from the source', $r['url']);
list($r, $calls) = bmf_run(array(array(429, '', ''), array(200, '<html>holding</html>', ''), $ok));
check(is_array($r['manifest']) && $calls === 3, 'a 429 and an answer that is not JSON are asked again too');

section('A failure that cannot pass, or that does not pass, is named');
list($r, $calls) = bmf_run(array(array(404, '{"error":"no releases"}', '')));
check($r['manifest'] === null && $calls === 1 && $r['error'] === 'HTTP 404', 'a 404 is final at once and says its status', $r['error']);
list($r, $calls, $slept) = bmf_run(array(array(503, '', ''), array(503, '', ''), array(503, '', ''), array(503, '', '')));
check($r['manifest'] === null && $calls === 4 && $slept === array(5, 15, 30) && $r['error'] === 'HTTP 503 (after 4 tries)',
	'four 503s: gives up after the third retry and says how many tries', $r['error']);
list($r) = bmf_run(array(array(0, '', 'Could not resolve host: src.example')), array());
check($r['error'] === 'could not connect: Could not resolve host: src.example', 'a network error is named as it is', $r['error']);

section('install_bundle.php uses it and passes the reason on');
$ib = (string)file_get_contents(dirname(PathHelper::getBasePath()) . '/maintenance_scripts/sysadmin_tools/install_bundle.php');
check(strpos($ib, 'DeploymentHelper::fetchReleaseManifest($source)') !== false && strpos($ib, 'file_get_contents($manifest_url)') === false,
	'the bundle fetch is the retrying one, not a bare file_get_contents');
check(strpos($ib, "published-archives manifest at {\$fetched['url']}: {\$fetched['error']}") !== false, 'and its refusal carries the reason');
check(strpos($ib, '$themes->refreshFromUpstream($name)') !== false,
	'a missing required theme is fetched through the verified path an upgrade uses (B12)');
check(strpos($ib, '" theme(s) did not install: "') !== false && strpos($ib, '"  theme {$name}: FAILED — {$why}\\n"') !== false,
	'and reported in the lines _site_init.sh reads');
check(strpos($ib, "InstallReport::settle('themes'") !== false, 'and a run with every required theme in place settles the record');

section('A plugin comes in verified, or not at all');
// The tool's own fetch and install lines, with stand-ins for the classes they ask.
$lab = harness_owned_scratch_dir('bundle_fetch');
mkdir($lab . '/plugins/here', 0755, true);
eval('namespace BundleFetch;
class World { static $lab = ' . var_export($lab, true) . '; static $asked = array(); static $on = array(); static $said = ""; }
class PathHelper { static function getIncludePath($p) { return World::$lab . "/" . $p; } }
class Globalvars { static function get_instance() { return new self; } function get_setting($n) { return "https://src.example"; } }
class SandboxPlugins { static function isSandboxed($n) { return false; } }
class Plugin { static function get_by_plugin_name($n) { return $n === "off" ? new self : null; } function get($f) { return "inactive"; } function is_active() { return false; } }
class DeploymentHelper {
	static function fetchReleaseManifest($s) { $all = array(); foreach (array("good", "gone", "refused", "here", "off") as $n) { $all[] = array("name" => $n, "url" => "$s/$n"); } return array("manifest" => array("published_plugins" => $all), "url" => $s, "error" => ""); }
	static function asWebUser($c, $d) { World::$on[] = preg_match("/--switch-on=(\\w+)/", $c, $m) ? $m[1] : $c; return array("refused" => "", "command" => "true"); }
}
class PluginManager { function refreshFromUpstream($n) {
	World::$asked[] = $n;
	if ($n === "refused") { throw new \Exception("not a package we built"); }
	if ($n === "good") { @mkdir(World::$lab . "/plugins/good"); return true; }
	return false;
} }
function posix_geteuid() { return 0; }
function fwrite($h, $s) { World::$said .= $s; return strlen($s); }
');
class_alias('Exception', 'BundleFetch\\Exception');
$lines = '';
foreach (array('ib_fetch_missing', 'ib_switch_on') as $function) {
	check(preg_match('/^function ' . $function . '\(.*?^\}$/ms', $ib, $m) === 1, $function . '() is in the tool');
	$lines .= ($m[0] ?? '') . "\n";
}
check(preg_match('/^\$fetch = ib_fetch_missing\(.*?(?=^if \(!empty\(\$failed\)\))/ms', $ib, $m) === 1, 'and so are the lines that use them');
$wanted = array('good', 'gone', 'refused', 'here', 'off');
$dry_run = false;
eval('namespace BundleFetch; ' . $lines . ($m[0] ?? ''));
$asked = array_count_values(\BundleFetch\World::$asked);
check(\BundleFetch\World::$on === array('good', 'here'), 'only the verified one and the one that was there are switched on', json_encode(\BundleFetch\World::$on));
check(($asked['good'] ?? 0) === 1, 'the verified one is downloaded once', json_encode($asked));
check(!is_dir($lab . '/plugins/gone') && !is_dir($lab . '/plugins/refused'), 'nothing lies on disk of one that did not arrive or was refused');
check(!is_dir($lab . '/plugins/off'), 'nor of one the site had switched off and whose folder is gone');
check(is_dir($lab . '/plugins/here'), 'the one that was there before stays');
check($failed === array('gone', 'refused', 'off'), 'the others are reported', json_encode($failed));
check(strpos(\BundleFetch\World::$said, '  refused: not a package we built — skipped') !== false
	&& strpos(\BundleFetch\World::$said, '  gone: it could not be fetched from https://src.example — skipped') !== false,
	'each with its reason, in the line _site_init.sh reads', \BundleFetch\World::$said);

section('A bundle that did not install reaches the summary and the wizard');
$si = (string)file_get_contents(dirname(PathHelper::getBasePath()) . '/maintenance_scripts/install_tools/_site_init.sh');
// The block that turns the tool's output into the record, run as written.
if (preg_match('/^            THEMES_MISSING=.*?\n            log_error "Warning: the /ms', $si, $m)) {
	$block = $m[0];
	$block = substr($block, 0, strrpos($block, "\n") + 1);
	$run_block = function (string $out) use ($block) {
		$script = 'BUNDLE_OUT=$(cat); BUNDLE_TOOL=/x/install_bundle.php; BUNDLE_NAME=personal; PLUGINS_OUTCOME=; THEMES_OUTCOME=' . "\n"
			. $block . 'printf "%s|%s" "$PLUGINS_OUTCOME" "$THEMES_OUTCOME"';
		$p = proc_open(array('bash', '-c', $script), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pipes);
		fwrite($pipes[0], $out); fclose($pipes[0]);
		$got = stream_get_contents($pipes[1]); proc_close($p);
		return explode('|', $got, 2) + array('', '');
	};
	$why = 'could not read the published-archives manifest at https://getjoinery.com/utils/upgrade?serve-upgrade=1: HTTP 503 (after 4 tries)';
	$plugins_out = "Fetching from https://getjoinery.com: mailbox, joinery_ai\n"
		. "  mailbox: $why — skipped\n  joinery_ai: $why — skipped\n\n"
		. "2 plugin(s) did not install: mailbox, joinery_ai\nThe site is usable without them. Install from /admin/admin_plugins.\n";
	$themes_out = "Fetching theme(s) from https://getjoinery.com: default\n  theme default: FAILED — it could not be fetched from https://getjoinery.com\n";
	$themes_tail = "1 theme(s) did not install: default\nUntil they do, pages show without a theme. Run this again once the upgrade source answers.\n";
	list($plugins, $themes) = $run_block($plugins_out);
	check($plugins === "failed: mailbox, joinery_ai did not install ($why). Run again: sudo php /x/install_bundle.php --bundle=personal" && $themes === '',
		'_site_init.sh records which plugins, why, and the command that runs it again', $plugins . ' | ' . $themes);
	list($plugins, $themes) = $run_block($themes_out . "Bundle installed.\n" . $themes_tail);
	check($themes === 'failed: default did not install (it could not be fetched from https://getjoinery.com); pages show without a theme until it does. Run again: sudo php /x/install_bundle.php --bundle=personal',
		'a theme that did not install is recorded the same way (B12)', $themes);
	check($plugins === '', 'and a run whose only failure was a theme records no plugin failure', $plugins);
	list($plugins, $themes) = $run_block($themes_out . $plugins_out . $themes_tail);
	check(strpos($plugins, 'failed: mailbox, joinery_ai did not install') === 0 && strpos($themes, 'failed: default did not install') === 0,
		'both failing records both', $plugins . ' | ' . $themes);
} else {
	check(false, '_site_init.sh records the bundle outcome');
}
check(strpos($si, "printf 'themes=%s\\n' \"\$THEMES_OUTCOME\"") !== false, 'a theme as themes= in install_services.txt');
check(strpos($si, "printf 'plugins=%s\\n' \"\$PLUGINS_OUTCOME\"") !== false, 'as plugins= in install_services.txt');
$tmp = harness_scratch_dir('bundle_manifest_fetch');
file_put_contents($tmp . '/install_services.txt', "plugins=failed: mailbox did not install (HTTP 503). Run again: sudo php /x/install_bundle.php --bundle=personal\n");
$o = InstallReport::outcomes($tmp . '/install_services.txt');
check(isset($o['plugins']) && $o['plugins']['label'] === 'Plugins' && $o['plugins']['outcome'] === 'failed' && strpos($o['plugins']['text'], 'Run again') !== false,
	"the setup wizard's first screen lists it", json_encode($o));
file_put_contents($tmp . '/themes_wiz.txt', "themes=failed: default did not install (x). Run again: y\n");
$o = InstallReport::outcomes($tmp . '/themes_wiz.txt');
check(($o['themes']['label'] ?? '') === 'Themes' && ($o['themes']['outcome'] ?? '') === 'failed', 'a theme failure is listed there too', json_encode($o));
$inst = (string)file_get_contents(dirname(PathHelper::getBasePath()) . '/maintenance_scripts/install_tools/install.sh');
if (preg_match('/^print_services_outcome\(\) \{.*?^\}\n/ms', $inst, $m)) {
	file_put_contents($tmp . '/fn.sh', "YELLOW=; NC=; BLUE=; RED=; GREEN=\nprint_email_setup_notice() { :; }\n" . $m[0]);
	$out = (string)shell_exec('bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_services_outcome ' . $tmp . '/install_services.txt') . ' 2>&1');
	check(strpos($out, 'Plugins: NOT all installed — mailbox did not install (HTTP 503). Run again:') !== false, 'and the install summary says it', $out);
	file_put_contents($tmp . '/themes.txt', "themes=failed: default did not install (x). Run again: sudo php /x/install_bundle.php --bundle=personal\n");
	$out = (string)shell_exec('bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_services_outcome ' . $tmp . '/themes.txt') . ' 2>&1');
	check(strpos($out, 'Themes:  NOT installed — default did not install (x). Run again:') !== false, 'and a theme failure too', $out);
} else {
	check(false, 'print_services_outcome is found in install.sh');
}

harness_finish();
