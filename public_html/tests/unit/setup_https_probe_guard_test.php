<?php
/** @joinery-test
 * name: setup_https_probe_guard
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * /https-status needs no sign-in, and with no webDir set the name it probes
 * is the request's Host header. That name is probed only after the address
 * guard has passed it, and only at the addresses the guard saw.
 */
require_once(__DIR__ . '/../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('tests/lib/harness.php'));
harness_boot();

section('a visitor-chosen name is guarded before it is probed');
$src = (string)file_get_contents(PathHelper::getIncludePath('logic/setup_https_check_logic.php'));
$guard = strpos($src, "UrlSafetyValidator::checkAndResolve('https://' . \$domain . '/')");
$probe = strpos($src, 'setup_https_probe($domain, $pin)');
check($guard !== false && $probe !== false && $guard < $probe, 'the guard runs before the probe');
check(strpos($src, "get_setting('webDir')) === ''\n\t\t&& !Access::decide(10, SessionControl::get_instance())") !== false,
	'it applies when the name came from the request and the asker is not the owner');
$shape = strpos($src, "preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', \$domain)");
check($shape !== false && $shape < $guard, 'a visitor\'s name must be a plain host name before anything reads it');
check(substr_count($src, 'setup_https_probe(') === 2, 'the probe has one caller');
check(strpos($src, "CURLOPT_RESOLVE, array(\$domain . ':443:' . implode(',', \$pin))") !== false, 'the probe connects only to the addresses the guard saw');

section('the guard refuses what the page must not reach');
foreach (array('https://127.0.0.1/', 'https://localhost/', 'https://169.254.169.254/', 'https://[::1]/', 'https://10.0.0.5/', 'https://192.168.1.1/') as $url) {
	$refused = false;
	try {
		UrlSafetyValidator::checkAndResolve($url);
	} catch (Throwable $e) {
		$refused = true;
	}
	check($refused, $url . ' is refused');
}

harness_finish();
