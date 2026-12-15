<?php
/** @joinery-test
 * name: site_validations_script
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [../maintenance_scripts/sysadmin_tools/site_validations.php]
 */
/**
 * site_validations.php prints exactly one line, the VALIDATIONS= line, and
 * nothing the site's code printed, warned, logged or threw, on stdout and
 * stderr together (specs/site_validations_report.md R3, R14). The agent
 * sends both streams back as one.
 *
 * The real script runs against a stand-in site in a scratch directory, whose
 * SiteValidations misbehaves as each case says: echoes, warns, logs, throws,
 * calls exit('acct_...') and dies of a fatal error. Each run must answer with
 * one line holding none of it.
 *
 * Run: php tests/run.php --only=tests/core/site_validations_script_test.php
 *
 * @version 1.1 - the stand-in site registers an error handler that writes to stderr, as the real one does (R18)
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$real = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/site_validations.php';
$scratch = harness_scratch_dir('site_validations_script');
@mkdir($scratch . '/maintenance_scripts/sysadmin_tools', 0755, true);
@mkdir($scratch . '/public_html/includes', 0755, true);
copy($real, $scratch . '/maintenance_scripts/sysadmin_tools/site_validations.php');

$finished = 'VALIDATIONS={"version":1,"checks":[{"id":"t.ok","status":"pass","reason":"ok","detail":[]}]}';
file_put_contents($scratch . '/public_html/includes/PathHelper.php', <<<'PHP'
<?php
// A stand-in site: its SiteValidations misbehaves as SV_MODE says.
echo "acct_bootstrap printed while loading\n";
// As the site's ErrorManager does unless SKIP_DEFAULT_EXCEPTION_HANDLER is
// defined: its shutdown handler writes a fatal's text and path to stderr.
if (!defined('SKIP_DEFAULT_EXCEPTION_HANDLER')) {
	register_shutdown_function(function () { fwrite(STDERR, "ERROR: acct_error_handler File: /var/www/html/acct_site/x.php\n"); });
}
class SiteValidations {
	public static function run() {
		$mode = getenv('SV_MODE');
		echo "acct_echoed by a check\n";
		print_r(array('secret' => 'acct_print_r'));
		error_log('acct_logged by a check');
		trigger_error('acct_warned by a check', E_USER_WARNING);
		$undefined = $no_such_variable . 'x';
		if ($mode === 'throw') { throw new RuntimeException('acct_thrown'); }
		if ($mode === 'error') { no_such_function_acct(); }
		if ($mode === 'exit') { exit('acct_exit_message'); }
		if ($mode === 'exit_flush') { echo 'acct_before_flush'; ob_end_flush(); exit(0); }
		if ($mode === 'clean_all') { while (ob_get_level() > 0 && @ob_end_clean()) {} echo "acct_after_clean\n"; }
		if ($mode === 'fatal') { ini_set('memory_limit', '16M'); $s = str_repeat('acct_fatal', 50000000); }
		return array(array('id' => 't.ok', 'status' => 'pass', 'reason' => 'ok', 'detail' => array()));
	}
	public static function format_output(array $rows) {
		echo "acct_echoed while formatting\n";
		return 'VALIDATIONS=' . json_encode(array('version' => 1, 'checks' => $rows)) . "\n";
	}
}
PHP
);

$failed = 'VALIDATIONS={"version":1,"checks":[{"id":"run","status":"fail","reason":"error","detail":[]}]}';
$cases = array(
	'ok'         => array($finished, 0),
	'throw'      => array($failed, 1),
	'error'      => array($failed, 1),
	'exit'       => array($failed, null),
	'exit_flush' => array($failed, null),
	'fatal'      => array($failed, null),
	'clean_all'  => array($finished, 0),
);
foreach ($cases as $mode => list($want, $want_exit)) {
	section('A check that does: ' . $mode);
	$cmd = 'SV_MODE=' . escapeshellarg($mode) . ' ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 '
		. escapeshellarg($scratch . '/maintenance_scripts/sysadmin_tools/site_validations.php') . ' 2>&1';
	$lines = array();
	exec($cmd, $lines, $code);
	$all = implode("\n", $lines);
	check(count($lines) === 1, 'one line on stdout and stderr together', $all);
	check(($lines[0] ?? '') === $want, 'the line is the ' . ($want === $finished ? 'finished run\'s' : 'failed run\'s'), $all);
	check(strpos($all, 'acct_') === false, 'nothing the site printed, warned, logged or threw', $all);
	if ($want_exit !== null) {
		check($code === $want_exit, 'exit ' . $want_exit, (string)$code);
	}
}

section('An argument is refused');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scratch . '/maintenance_scripts/sysadmin_tools/site_validations.php') . ' --anything 2>&1', $out, $code);
check($code === 2 && strpos(implode("\n", $out), 'VALIDATIONS=') === false, 'it takes no arguments');

harness_finish();
