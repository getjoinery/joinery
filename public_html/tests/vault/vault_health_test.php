<?php
/** @joinery-test
 * name: vault_health
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * VaultHealth - the host facts that keep an unwrapped vault key off disk.
 *
 * Every check takes its facts through a parameter with a live default, so the
 * branches are driven here with fixtures rather than with whatever this box
 * happens to be (specs/vault_exposure_quick_fixes.md Q2-Q4).
 *
 * @version 1.11 - a failed core installer's log is expected where this machine keeps it
 *   (RootState::convergerLogHint), so the test passes inside a site container too
 * @version 1.10 - the RAM store row counts among the host facts, its branches driven from fixtures,
 *                 including a store that cannot follow a reload (OPcache read from php-fpm -i)
 * @version 1.9 - a failed plugin installer is named with the Plugins page; a failed core installer names its
 *                log; neither offers the converger reinstall (plugin_installer_from_the_browser.md D5)
 * @version 1.8 - encrypt_offer refuses while the provider's own disk encryption is on (provider_layer, B114)
 * @version 1.7 - DataRootStatus's TPM2 chip and choice (B43)
 * @version 1.6 - the unsigned-extensions row (specs/package_signing.md WP6)
 * @version 1.5 - the release-key row counts among the host facts, and is
 *   driven from a fixture key file (specs/package_signing.md WP1)
 * @version 1.4 - the certificate row counts among the host facts
 * @version 1.3 - the host converger check
 * @version 1.2 - the parser jail check
 * @version 1.2 - zram's backing device, the host's zram seen from a container, the daemon serving
 *                unlocked under its swap guard, and the disk_swap refusal
 * @version 1.1 - branch coverage for core_pattern, exception args, and the swap device types
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/VaultHealth.php'));

section('RAM store');
$r = VaultHealth::checkRamStore(['ok' => true, 'dir' => '/dev/shm/joinery-33-x', 'reason' => null]);
check($r['key'] === 'ram_store' && $r['state'] === 'verified', 'a usable store directory is verified');
$r = VaultHealth::checkRamStore(['ok' => false, 'dir' => '/dev/shm/joinery-33-x', 'reason' => '/dev/shm/joinery-33-x is owned by uid 1001, not 33']);
check($r['state'] === 'unmet' && strpos($r['reason'], '/dev/shm/joinery-33-x') !== false && strpos($r['reason'], 'uid 1001') !== false,
	'a refused store is unmet, naming the directory and the reason', $r['reason']);
$r = VaultHealth::checkRamStore(['ok' => true, 'dir' => '/dev/shm/joinery-33-x', 'reason' => null], 'OPcache\'s start time is not readable');
check($r['state'] === 'unmet' && strpos($r['reason'], 'The store works, but OPcache') !== false && strpos($r['reason'], 'restrict_api empty') !== false,
	'a store that cannot follow a reload is unmet, with the fix', $r['reason']);
check(VaultHealth::checkRamStore(['ok' => true, 'dir' => 'd', 'reason' => null], false)['state'] === 'verified', 'no lifetime problem, verified');
$on = ['opcache.enable => On => On', 'opcache.restrict_api => no value => no value'];
check(VaultHealth::parseFpmOpcache($on) === false, 'php-fpm -i with OPcache on and restrict_api empty is fine');
check(strpos((string)VaultHealth::parseFpmOpcache(['opcache.enable => Off => Off']), 'OPcache off') !== false, 'OPcache off for PHP-FPM is a problem');
check(strpos((string)VaultHealth::parseFpmOpcache(['opcache.enable => On => On', 'opcache.restrict_api => /var/www/x => /var/www/x']), 'restrict_api') !== false,
	'opcache.restrict_api set is a problem');
check(VaultHealth::parseFpmOpcache([]) === false, 'no lines, nothing claimed');

section('Report shape');
$checks = VaultHealth::runAll();
check(count($checks) === 12 + (DataRootStatus::encrypted(DataRootStatus::read()) ? 1 : 0),
	'runAll reports the twelve host facts, and the data root\'s break-glass copy where it is encrypted');
$valid_states = ['verified', 'unmet', 'unknown'];
$all_valid = true;
$has_fields = true;
foreach ($checks as $c) {
	if (!in_array($c['state'] ?? '', $valid_states, true)) { $all_valid = false; }
	if (!isset($c['key'], $c['label'], $c['reason'])) { $has_fields = false; }
}
check($all_valid, 'every check reports verified, unmet, or unknown - never a bare pass');
check($has_fields, 'every check carries key, label, and reason');

section('Post-quantum sealing');
$pqf = function ($reason, $cause, $fpm) { return VaultHealth::checkPostQuantum(['reason' => $reason, 'cause' => $cause, 'fpm' => $fpm]); };
$fpm_on = ['ffi_loaded' => true, 'enable' => 'On'];
check($pqf(null, null, null)['state'] === 'verified', 'a web process that reaches ML-KEM is verified');
check($pqf(null, null, $fpm_on)['state'] === 'verified', 'the CLI reaching ML-KEM, with PHP-FPM at On, is verified');
$pq = $pqf(null, null, ['ffi_loaded' => true, 'enable' => 'preload']);
check($pq['state'] === 'unmet' && strpos($pq['reason'], '"preload"') !== false && strpos($pq['reason'], 'ffi.enable = On') !== false,
	'the CLI at preload is not taken for PHP-FPM: PHP-FPM at preload is unmet, and names the converger');
$pq = $pqf(null, null, ['ffi_loaded' => false, 'enable' => '']);
check($pq['state'] === 'unmet' && strpos($pq['reason'], 'does not load the FFI extension') !== false, 'PHP-FPM without the FFI extension is unmet');
check($pqf(null, null, false)['state'] === 'unknown', 'PHP-FPM\'s settings unreadable from the CLI is unknown, never verified');
$pq = $pqf('This server is not ready (ffi.enable is "preload" in the fpm-fcgi SAPI).', MlKem768::CAUSE_SETTING, null);
check($pq['state'] === 'unmet' && strpos($pq['reason'], 'host converger') !== false, 'a setting cause names the converger');
$pq = $pqf('This server is not ready (libcrypto is 0x30000020, older than 3.5).', MlKem768::CAUSE_OPENSSL, null);
check($pq['state'] === 'unmet' && strpos($pq['reason'], 'Ubuntu 26.04') !== false && strpos($pq['reason'], 'host converger') === false,
	'old OpenSSL names a newer OS, not the converger, which cannot fix it');
check($pqf('This server is not ready (ffi.enable is "0" in the cli SAPI).', MlKem768::CAUSE_SETTING, $fpm_on)['state'] === 'verified',
	'the CLI\'s own FFI setting off does not blame PHP-FPM: PHP-FPM\'s facts answer');
$pq = $pqf('This server is not ready (libcrypto is 0x30000020, older than 3.5).', MlKem768::CAUSE_OPENSSL, $fpm_on);
check($pq['state'] === 'unmet', 'old OpenSSL is host-wide: unmet even with PHP-FPM at On');
check(VaultHealth::parseFpmFfi(['FFI', 'FFI support => enabled', 'ffi.enable => On => On']) === $fpm_on, 'php-fpm -i is read for the local ffi.enable value');
check(VaultHealth::parseFpmFfi([]) === false, 'no php-fpm -i output reads as unreadable');
check(VaultHealth::checkPostQuantum()['state'] === 'verified', 'this box: the CLI reaches ML-KEM and PHP-FPM is at ffi.enable = On');

section('Never a false pass');
// An unverifiable fact must be unknown, not verified: every unmet/unknown
// check must explain itself.
$silent = 0;
foreach ($checks as $c) {
	if ($c['state'] !== 'verified' && trim((string)$c['reason']) === '') { $silent++; }
}
check($silent === 0, 'no unmet/unknown check is silent about why');

// ---------------------------------------------------------------------------
section('Core dumps: the rlimit is the whole story only for a file pattern');

$cores = function ($rlimit, $pattern, $apport = null) {
	return VaultHealth::checkCoredumpsDisabled(['rlimit' => $rlimit, 'core_pattern' => $pattern, 'apport_enabled' => $apport]);
};
$apport_pipe = '|/usr/share/apport/apport -p%p -s%s -c%c -d%d -P%P -u%u -g%g -F%F -- %E';

check($cores('0', 'core')['state'] === 'verified', 'a file pattern with rlimit 0 is verified');
check($cores('unlimited', 'core')['state'] === 'unmet', 'a file pattern with an unlimited rlimit is unmet');
check($cores(null, 'core')['state'] === 'unknown', 'an unreadable rlimit is unknown, not a pass');

$r = $cores('0', $apport_pipe, true);
check($r['state'] === 'unmet', 'apport enabled is unmet even with rlimit 0 - the kernel ignores the rlimit for a pipe', $r['reason']);
check(strpos($r['reason'], 'systemctl disable --now apport') !== false, 'and the remediation names the command');
check($cores('0', $apport_pipe, false)['state'] === 'verified', 'apport disabled falls through to the rlimit, which passes');
check($cores('unlimited', $apport_pipe, false)['state'] === 'unmet', 'apport disabled with an unlimited rlimit is still unmet');
check($cores('0', $apport_pipe, null)['state'] === 'unknown', 'apport whose state cannot be read is unknown');

check($cores('0', '|/usr/lib/systemd/systemd-coredump %P %u %g %s %t %c %h')['state'] === 'verified',
	'systemd-coredump honours the rlimit, so rlimit 0 is verified');
check($cores('unlimited', '|/usr/lib/systemd/systemd-coredump %P')['state'] === 'unmet',
	'and an unlimited rlimit under systemd-coredump is unmet');

$r = $cores('0', '|/opt/custom/handler %p');
check($r['state'] === 'unknown', 'an unfamiliar pipe handler is unknown', $r['reason']);
check(strpos($r['reason'], '/opt/custom/handler') !== false, 'and is named in the reason');

$live = VaultHealth::coredumpFacts();
check(array_key_exists('rlimit', $live) && array_key_exists('core_pattern', $live) && array_key_exists('apport_enabled', $live),
	'the live fact reader returns the three facts the check decides on');

// ---------------------------------------------------------------------------
section('Exception arguments stay out of the log');

$was = ini_get('zend.exception_ignore_args');
ini_set('zend.exception_ignore_args', '1');
check(VaultHealth::checkExceptionArgs()['state'] === 'verified', 'ignore_args on is verified');
ini_set('zend.exception_ignore_args', '0');
$r = VaultHealth::checkExceptionArgs();
check($r['state'] === 'unmet', 'ignore_args off is unmet');
check(strpos($r['reason'], 'zend.exception_ignore_args = On') !== false, 'and the remediation is the ini line');
ini_set('zend.exception_ignore_args', $was);

// ---------------------------------------------------------------------------
section('Parser jail: installed or named');

$r = VaultHealth::checkParserJail(true);
check($r['state'] === 'verified', 'an installed launcher is verified');
$r = VaultHealth::checkParserJail(false);
check($r['state'] === 'unmet', 'a missing launcher is unmet', $r['reason']);
check(strpos($r['reason'], 'install_parser_jail.sh') !== false, 'and the remediation names the installer');
check(strpos($r['reason'], DocumentText::JAIL_LAUNCHER) !== false, 'and the path the launcher is missing from');
// A launcher that is installed and refuses every run (a kernel below its
// floor): nothing is parsed, and the check says so with the reason.
$r = VaultHealth::checkParserJail(true, array('ok' => true, 'reason' => ''));
check($r['state'] === 'verified', 'an installed launcher whose proof run passes is verified');
$refusal = 'joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later';
$r = VaultHealth::checkParserJail(true, array('ok' => false, 'reason' => $refusal));
check($r['state'] === 'unmet' && strpos($r['reason'], $refusal) !== false, 'an installed launcher that refuses is unmet, with its reason', $r['reason']);
check(strpos($r['reason'], 'never processed') !== false && strpos($r['reason'], 'Linux 6.12') !== false
	&& strpos($r['reason'], 'its host') !== false && strpos($r['reason'], 'regenerate_image_sizes.php') !== false,
	'and says what fails, the kernel it needs, whose kernel a container runs on, and what to run afterwards', $r['reason']);
$r = VaultHealth::checkParserJail(true, array('ok' => false, 'reason' => 'joinery-jail: user joinery-jail does not exist'));
check($r['state'] === 'unmet' && strpos($r['reason'], 'Linux 6.12') === false && strpos($r['reason'], '/usr/bin/id -u') !== false,
	'any other refusal: unmet, no kernel advice, the command that shows the reason', $r['reason']);
check(VaultHealth::checkParserJail(false, array('ok' => false, 'reason' => 'x'))['reason'] === VaultHealth::checkParserJail(false)['reason'],
	'a missing launcher is never asked to run');

section('Parser jail: the proof run, read');
$stand = harness_scratch_dir('vault_health_jail') . '/launcher';
$probe = function ($body) use ($stand) {
	file_put_contents($stand, "#!/bin/sh\n" . $body . "\n");
	chmod($stand, 0755);
	return DocumentText::jailProbe(array($stand));
};
$other_uid = posix_getuid() + 1;
check($probe('echo ' . $other_uid) === array('ok' => true, 'reason' => ''), 'another user\'s number and nothing else is a pass');
$p = $probe('id -u');
check($p['ok'] === false && strpos($p['reason'], 'not the jail user') !== false, 'this process\'s own number is a command that ran unjailed', json_encode($p));
$p = $probe('echo "joinery-jail: Landlock ABI 4 on this kernel; the fence needs 6 or later" >&2; exit 125');
check($p === array('ok' => false, 'reason' => $refusal), 'a refusal is the launcher\'s last line', json_encode($p));
$p = $probe('echo 0');
check($p['ok'] === false, 'uid 0 is not a pass', json_encode($p));
$p = $probe('echo "<b>bad \"thing\"</b>" >&2; exit 1');
check($p === array('ok' => false, 'reason' => 'bbad thing/b'), 'a reason is plain text', json_encode($p));
$p = $probe('exit 1');
check($p === array('ok' => false, 'reason' => 'the launcher gave no reason'), 'silence is named as silence', json_encode($p));
$p = DocumentText::jailProbe(array($stand . '-absent'));
check($p['ok'] === false && $p['reason'] !== '', 'a launcher that cannot start is a refusal', json_encode($p));

section('Parser jail: the kept answer');
$keep = harness_scratch_dir('vault_health_jail') . '/runs.json';
DocumentText::jailRunsRemember($keep, 'k1', array('ok' => true, 'reason' => ''), 1000);
check(DocumentText::jailRunsRecall($keep, 'k1', 1000 + 86399) === array('ok' => true, 'reason' => ''), 'a pass is kept for a day');
check(DocumentText::jailRunsRecall($keep, 'k1', 1000 + 86400) === null, 'and no longer');
check(DocumentText::jailRunsRecall($keep, 'k2', 1001) === null, 'another launcher or kernel is not answered from it');
DocumentText::jailRunsRemember($keep, 'k1', array('ok' => false, 'reason' => $refusal), 2000);
check(DocumentText::jailRunsRecall($keep, 'k1', 2599) === array('ok' => false, 'reason' => $refusal), 'a refusal is kept for ten minutes');
check(DocumentText::jailRunsRecall($keep, 'k1', 2600) === null && DocumentText::jailRunsRecall($keep, 'k1', 1999) === null,
	'and no longer, nor from before it was written');
file_put_contents($keep, '{"key":"k1","ok":"yes","reason":"","at":2000}');
check(DocumentText::jailRunsRecall($keep, 'k1', 2001) === null && DocumentText::jailRunsRecall($keep . '-absent', 'k1', 1) === null,
	'a file that is not its shape, or not there, answers nothing');
DocumentText::jailRunsRemember('/proc/nowhere/runs.json', 'k1', array('ok' => true, 'reason' => ''), 1);
check(true, 'a folder that cannot be written keeps nothing and says nothing');

section('Parser jail: the notice for a launcher that refuses');
$n = ParserJailNotice::forRefusal($refusal);
check(strpos($n, 'Uploaded files are not being processed') !== false && strpos($n, 'Landlock ABI 4') !== false
	&& strpos($n, 'Linux 6.12') !== false, 'it says what is wrong, why, and the kernel needed', strip_tags($n));
check(strpos(ParserJailNotice::forRefusal('<script>'), '<script>') === false, 'the reason is escaped');

$live = VaultHealth::checkParserJail();
$live_ok = DocumentText::jailAvailable() && DocumentText::jailRuns()['ok'];
check($live['state'] === ($live_ok ? 'verified' : 'unmet'),
	'the live check agrees with DocumentText about this box', $live['state']);

// ---------------------------------------------------------------------------
section('Unseal daemon: installed, answering, current, not held, locked');

$ud = function (array $over) {
	return array_merge(array('installed' => true, 'socket' => '/run/joinery-unseal/x/unseal.sock', 'binary' => 'current',
		'held' => false, 'crashes_hour' => 0, 'running' => true, 'asked' => true, 'answering' => true, 'memory_locked' => true, 'daemon' => '1.1.0',
		'error' => null), $over);
};
$r = VaultHealth::checkUnsealDaemon($ud(array()));
check($r['state'] === 'verified' && strpos($r['reason'], '1.1.0') !== false, 'an answering daemon on its current build is verified', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('crashes_hour' => 2)));
check($r['state'] === 'verified' && strpos($r['reason'], '2 crashes') !== false, 'recent crashes are named on a verified row');
$r = VaultHealth::checkUnsealDaemon($ud(array('installed' => false, 'answering' => null)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'install_unseal_daemon.sh') !== false, 'not installed: unmet, naming the installer', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('installed' => false, 'refused' => 'disk_swap', 'refused_detail' => 'swap /swap.img is a file, not a block device', 'answering' => null)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'swap can reach a disk (swap /swap.img is a file') !== false
	&& strpos($r['reason'], 'memory budget') === false,
	'refused for disk swap: unmet, naming the device the installer found', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('installed' => false, 'refused' => 'check_failed', 'refused_detail' => 'exit 126: x', 'answering' => null)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'did not answer (exit 126') !== false && strpos($r['reason'], 'can reach a disk,') === false,
	'refused because the swap check did not answer: says so, never that swap is unsafe', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('installed' => false, 'refused' => 'memlock', 'answering' => null)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'earlier installer') !== false && strpos($r['reason'], 'next upgrade') !== false
	&& strpos($r['reason'], 'swap can reach a disk') === false,
	'an older installer\'s memlock refusal: unmet, never claiming the swap is unsafe', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('swap_refused' => 'swap /swapfile is a file, not a block device', 'answering' => false)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'stopped') !== false && strpos($r['reason'], '/swapfile') !== false
	&& strpos($r['reason'], 'previous build') === false,
	'the launcher not starting it for disk swap: unmet as a swap stop, never as a bad build', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('answering' => false, 'error' => 'connect')));
check($r['state'] === 'unmet' && strpos($r['reason'], 'did not answer') !== false, 'not answering: unmet');
$r = VaultHealth::checkUnsealDaemon($ud(array('held' => true)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'security case') !== false, 'held: unmet, as a security case');
$r = VaultHealth::checkUnsealDaemon($ud(array('binary' => 'previous')));
check($r['state'] === 'unmet' && strpos($r['reason'], 'previous build') !== false, 'on the previous build: unmet');
$r = VaultHealth::checkUnsealDaemon($ud(array('memory_locked' => false)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'locked memory') !== false, 'unlocked memory: unmet');
$r = VaultHealth::checkUnsealDaemon($ud(array('memory_locked' => false, 'swap_ram_only' => true)));
check($r['state'] === 'verified' && strpos($r['reason'], 'swap never reaches a disk') !== false,
	'unlocked under the swap guard: verified, and the row says why', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array()));
check(strpos($r['reason'], 'not locked') === false, 'a locked daemon\'s row does not mention the guard', $r['reason']);
$r = VaultHealth::checkUnsealDaemon($ud(array('asked' => false, 'answering' => null)));
check($r['state'] === 'unknown', 'running, but asked from a shell the daemon does not serve: unknown, never a false pass');
$r = VaultHealth::checkUnsealDaemon($ud(array('asked' => false, 'answering' => null, 'running' => false)));
check($r['state'] === 'unmet' && strpos($r['reason'], 'not running') !== false, 'installed and not running: unmet');
check(in_array('unseal_daemon', array_column(VaultHealth::runAll(), 'key'), true), 'and runAll() carries the row');

// ---------------------------------------------------------------------------
section('Host converger: installed boxes must have run within a day');

$now = 1800000000;
$hc = function ($installed, $last, $outcome = 'converged') use ($now) {
	return VaultHealth::checkHostConverger(['installed' => $installed, 'last_run' => $last, 'outcome' => $outcome], $now);
};
check($hc(false, null)['state'] === 'unknown', 'no converger installed is unknown, not a failure (containers and managed nodes converge otherwise)');
check(strpos($hc(false, null)['reason'], 'install_host_converger.sh') !== false, 'and names the installer for a box that needs one');
check($hc(true, $now - 300)['state'] === 'verified', 'a run five minutes ago is verified');
check($hc(true, null)['state'] === 'unmet', 'installed and never run is unmet');
$r = $hc(true, $now - 2 * 86400);
check($r['state'] === 'unmet', 'a run two days ago is unmet', $r['reason']);
check(strpos($r['reason'], 'install_host_converger.sh') !== false, 'and the remediation is the installer');
check($hc(true, $now - 300, 'installer-failed')['state'] === 'unmet', 'a fresh run that reported a failed installer is unmet');
check(HostConvergerNotice::forState(true, $now - 300, 'converged', $now, 'cmd') === '', 'the notice is silent while the converger runs');
check(HostConvergerNotice::forState(false, null, '', $now, 'cmd') === '', 'and silent on a box with no converger');
check(strpos(HostConvergerNotice::forState(true, $now - 2 * 86400, 'converged', $now, 'sudo bash x'), 'sudo bash x') !== false, 'a stale converger shows the command');
check(strpos(HostConvergerNotice::forState(true, null, '', $now, 'cmd'), 'never run') !== false, 'a converger that never ran says so');

// A new site: the converger's cron entry is written during the install, and its
// first tick comes up to a minute later. Until then it has never run, which is
// not the same as dead (every new site's upload pages said so).
$hci = function ($installed_ago, $last) use ($now) {
	return VaultHealth::checkHostConverger(['installed' => true, 'installed_time' => $now - $installed_ago,
		'last_run' => $last, 'outcome' => ''], $now);
};
$starting = $hci(50, null);
check($starting['state'] === 'unknown', 'installed 50 seconds ago and not run yet is unknown, not unmet', $starting['reason']);
check(strpos($starting['reason'], 'first run') !== false, 'and says the first run is coming');
check($hci(2 * 3600, null)['state'] === 'unmet', 'installed two hours ago and never run is unmet');
check(HostConvergerNotice::forState(true, null, '', $now, 'cmd', 0, null, $now - 50) === '',
	'the notice is silent while a just-installed converger waits for its first tick');
check(strpos(HostConvergerNotice::forState(true, null, '', $now, 'cmd', 0, null, $now - 2 * 3600), 'never run') !== false,
	'and speaks once it has had ample time to run');
$rs = function ($installed_ago, $last_ago) use ($now) {
	return HostConvergerNotice::runState(['installed' => true, 'installed_time' => $installed_ago === null ? null : $now - $installed_ago,
		'last_run' => $last_ago === null ? null : $now - $last_ago], $now);
};
check(HostConvergerNotice::runState(['installed' => false], $now) === 'absent', 'runState: nothing installed is absent');
check($rs(50, null) === 'starting', 'runState: installed moments ago, not run yet, is starting');
check($rs(null, null) === 'never', 'runState: never run with no install time to go by is never');
check($rs(HostConvergerNotice::FIRST_RUN_GRACE, null) === 'never', 'runState: never run past the first-run grace is never');
// The runner converges again once its last run is a day old, at its next tick:
// a run a day and a minute old is that run about to happen.
check($rs(10 * 86400, 86400 + 60) === 'fresh', 'runState: a day and a minute since the last run is still fresh');
check($hc(true, $now - 86400 - 60)['state'] === 'verified', 'and VaultHealth agrees');
check($rs(10 * 86400, 2 * 86400) === 'stale', 'runState: two days since the last run is stale');
$dr_notice = HostConvergerNotice::forState(true, $now - 60, 'data-root-not-ready', $now, 'cmd');
check(strpos($dr_notice, 'data root') !== false && strpos($dr_notice, 'joinery_data_root.sh status') !== false && strpos($dr_notice, '>cmd<') === false,
	'a fresh run stopped by an unmounted data root is named, with the status command, not the reinstall one');
$facts = HostConvergerNotice::facts();
check(array_key_exists('installed', $facts) && array_key_exists('installed_time', $facts)
	&& array_key_exists('last_run', $facts) && array_key_exists('outcome', $facts),
	'the live fact reader returns the facts the check decides on');

// The converger also carries out root requests (specs/read_only_tree.md), so a
// queue that is not moving is the same machine failing in a way the timer's own
// heartbeat cannot show: it ticks, and every request it picks up fails.
$hcq = function ($outcome, $oldest) use ($now) {
	return VaultHealth::checkHostConverger(
		['installed' => true, 'last_run' => $now - 300, 'outcome' => $outcome,
		 'oldest_request_age' => $oldest], $now);
};
check($hcq('converged', null)['state'] === 'verified', 'a fresh converger with an empty queue is verified');
check($hcq('converged', 600)['state'] === 'verified', 'and one with a request queued ten minutes ago is still verified');
$stalled = $hcq('converged', 2 * 86400);
check($stalled['state'] === 'unmet', 'a request queued two days ago is unmet even though the timer is running');
check(strpos($stalled['reason'], RootState::requestLogDir() . '/') !== false,
	'and the reason says where the transcripts are', $stalled['reason']);
check($hcq('installer-refused', null)['state'] === 'unmet',
	'an installer the runner refused to attribute is unmet');
check(strpos($hcq('installer-refused', null)['reason'], 'attribute') !== false,
	'and says what refusing meant');

// The sweep that keeps the web user out of the code: a quiet tick records no
// outcome, so the time it began to fail is a file of its own.
$perm = function (?int $since, string $outcome = 'converged') use ($now) {
	return HostConvergerNotice::forState(true, $now - 60, $outcome, $now, 'cmd', 0, null, null, array(), $since);
};
check($perm(null) === '' && $perm($now - 120) === '', 'a permissions sweep that failed two minutes ago is tried again first');
$open = $perm($now - 3600);
check(strpos($open, 'not held at their permissions') !== false && strpos($open, gmdate('Y-m-d H:i', $now - 3600)) !== false
	&& strpos($open, strtok(RootState::convergerLogHint(), ' ')) !== false && strpos($open, '>cmd<') === false,
	'one failing for an hour is named, with since when and where the reason is', $open);
check(strpos($perm($now - 3600, 'installer-failed'), 'not held at their permissions') !== false, 'before a failed installer, which is the lesser fact');
$open = VaultHealth::checkHostConverger(['installed' => true, 'last_run' => $now - 60, 'outcome' => 'converged',
	'oldest_request_age' => null, 'permissions_failed_since' => $now - 3600], $now);
check($open['state'] === 'unmet' && strpos($open['reason'], 'change the site') !== false, 'and the health check is unmet for it', $open['reason']);
$perm_root = sys_get_temp_dir() . '/hcn_' . bin2hex(random_bytes(4));
mkdir($perm_root . '/cache', 0755, true);
register_shutdown_function(function () use ($perm_root) { PathHelper::deleteTree($perm_root); });
check(HostConvergerNotice::facts($perm_root)['permissions_failed_since'] === null, 'no file: the sweep is not failing');
file_put_contents(RootState::permissionsFailedFile($perm_root), ($now - 3600) . "\n");
check(HostConvergerNotice::facts($perm_root)['permissions_failed_since'] === $now - 3600, 'the live fact reader reads the file root keeps');

check(array_key_exists('pending_requests', $facts) && array_key_exists('oldest_request_age', $facts),
	'the live fact reader also reports the request queue');
check(HostConvergerNotice::forState(true, $now - 300, 'converged', $now, 'cmd', 0, null) === '',
	'the notice stays silent when the queue is empty');
check(HostConvergerNotice::forState(true, $now - 300, 'converged', $now, 'cmd', 1, 600) === '',
	'and while a request is merely recent');
$queue_notice = HostConvergerNotice::forState(true, $now - 300, 'converged', $now, 'cmd', 3, 4 * 3600);
check(strpos($queue_notice, '3 root requests') !== false,
	'a stalled queue is named on the page, with its depth', $queue_notice);
check(strpos($queue_notice, '4 hours') !== false, 'and how long the oldest has waited');
check(strpos(HostConvergerNotice::forState(true, $now - 300, 'installer-refused', $now, 'cmd'), 'attribute') !== false,
	'a refused installer is reported on the page too');

$plugin_failed = HostConvergerNotice::forState(true, $now - 300, 'installer-failed', $now, 'sudo bash x', 0, null, null, array('mailbox'));
check(strpos($plugin_failed, 'mailbox') !== false && strpos($plugin_failed, '/admin/admin_plugins') !== false,
	'a failed plugin installer is named, with a link to the Plugins page', $plugin_failed);
check(strpos($plugin_failed, 'sudo bash x') === false,
	'and the converger reinstall is not offered: it fixes nothing when one plugin failed');
$core_failed = HostConvergerNotice::forState(true, $now - 300, 'installer-failed', $now, 'sudo bash x');
// The log the notice names is where this machine keeps it (RootState::convergerLogHint):
// the host's file on a host, the state volume in a site container.
$log_hint = strtok(RootState::convergerLogHint(), ' ');
check(strpos($core_failed, 'core installer') !== false && strpos($core_failed, $log_hint) !== false,
	'with no failed plugin record, a core installer failed and its log is named', $core_failed);
check(strpos($core_failed, 'sudo bash x') === false && strpos($core_failed, 'admin_plugins') === false,
	'with neither the reinstall nor the Plugins page, which has no button for core');
$hcp = VaultHealth::checkHostConverger(['installed' => true, 'last_run' => $now - 300, 'outcome' => 'installer-failed',
	'failed_plugins' => array('office_editor')], $now);
check($hcp['state'] === 'unmet' && strpos($hcp['reason'], 'office_editor') !== false && strpos($hcp['reason'], 'Plugins page') !== false,
	'the health check names the failed plugin and the Plugins page', $hcp['reason']);
check(strpos($hc(true, $now - 300, 'installer-failed')['reason'], $log_hint) !== false,
	'and a core failure names the log');
check(array_key_exists('failed_plugins', $facts), 'the live fact reader reports the failed plugin installers');

// ---------------------------------------------------------------------------
section('Swap: the shared rule corpus (joinery_unseal/testdata/swap_rule_cases.json)');

// One corpus of cases, walked by this check, the daemon's swap_linux_test.go
// and the agent's unseal_daemon_test.go, so the three copies of the rule
// cannot drift. ram_only true is verified here; false is unmet or unknown.
$tools_dir = dirname(PathHelper::getIncludePath('includes')) . '/../maintenance_scripts/install_tools';
$corpus_file = $tools_dir . '/joinery_unseal/testdata/swap_rule_cases.json';
$corpus = json_decode((string)@file_get_contents($corpus_file), true);
check(is_array($corpus) && count($corpus['cases'] ?? array()) >= 10, 'the swap rule corpus loads', $corpus_file);
$rmtree = function (string $d) use (&$rmtree) {
	foreach (scandir($d) ?: array() as $e) {
		if ($e === '.' || $e === '..') { continue; }
		$p = $d . '/' . $e;
		is_dir($p) && !is_link($p) ? $rmtree($p) : @unlink($p);
	}
	@rmdir($d);
};
foreach ($corpus['cases'] ?? array() as $c) {
	$fx = sys_get_temp_dir() . '/vault_health_' . bin2hex(random_bytes(4));
	mkdir($fx . '/block', 0700, true);
	foreach ($c['block'] ?? array() as $rel => $body) {
		@mkdir(dirname($fx . '/block/' . $rel), 0700, true);
		file_put_contents($fx . '/block/' . $rel, $body);
	}
	foreach ($c['block_dirs'] ?? array() as $d) { @mkdir($fx . '/block/' . $d, 0700, true); }
	foreach ($c['files'] ?? array() as $f) { $f = str_replace('@DIR@', $fx, $f); @mkdir(dirname($f), 0700, true); touch($f); }
	$swaps = "Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n";
	foreach ($c['swaps'] ?? array() as $row) {
		$swaps .= str_replace('@DIR@', $fx, $row[0]) . '                              ' . $row[1] . "\t2097148\t\t0\t\t-2\n";
	}
	file_put_contents($fx . '/swaps', $swaps);
	$r = VaultHealth::checkSwapSafe($fx . '/swaps', $fx . '/block');
	$want = $c['ram_only'] ? 'verified' : (string)($c['php_state'] ?? '');
	check($r['state'] === $want && ($r['state'] === 'verified' || $r['reason'] !== ''),
		$c['name'] . ': ' . $want . ($c['ram_only'] ? '' : ', saying why'), $r['state'] . ' ' . $r['reason']);
	$rmtree($fx);
}
check(VaultHealth::checkSwapSafe(sys_get_temp_dir() . '/vault_health_nope_' . bin2hex(random_bytes(3)), '/nonexistent')['state'] === 'unknown',
	'an unreadable /proc/swaps is unknown');
$agent_src = class_exists('AgentDistPublisher') ? (string)AgentDistPublisher::DEFAULT_SOURCE_PATH : '';
try {
	if (class_exists('AgentDistPublisher')) { $agent_src = (string)AgentDistPublisher::sourcePath(); }
} catch (Throwable $e) {
	// No settings to read: the dev default stands.
}
$agent_copy = $agent_src . '/primitives/swap_rule_cases_test.json';
if ($agent_src !== '' && is_dir($agent_src . '/primitives')) {
	check(@file_get_contents($agent_copy) === @file_get_contents($corpus_file),
		'the agent\'s copy of the corpus is byte-identical to this one', $agent_copy);
}

section('Release verification key (specs/package_signing.md WP1)');
// Root installs nothing it cannot verify, and it verifies against this file;
// with no usable key every install is refused, which is safe and useless, so
// the row says so and names the converger that writes it.
$kf = harness_scratch_dir('vault_health') . '/release_verify_keys';
@unlink($kf);
$r = VaultHealth::checkReleaseVerifyKeys($kf);
check($r['state'] === 'unmet', 'no key file is unmet', $r['reason']);
check(strpos($r['reason'], 'install_host_converger.sh') !== false, 'and the reason names the converger that writes it');
file_put_contents($kf, "# no keys\n");
check(VaultHealth::checkReleaseVerifyKeys($kf)['state'] === 'unmet', 'a key file with no usable key is unmet');
file_put_contents($kf, base64_encode(str_repeat("\x01", SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)) . "\n");
check(VaultHealth::checkReleaseVerifyKeys($kf)['state'] === 'verified', 'one well-formed key is verified');
@unlink($kf);

section('Unsigned plugins and themes present (specs/package_signing.md WP6)');
// Advice, never a gate: the row names what the owner acknowledged and
// nothing else happens.
check(VaultHealth::checkUnsignedExtensions(['plugins' => [], 'themes' => []])['state'] === 'verified',
	'none present is verified');
$r = VaultHealth::checkUnsignedExtensions(['plugins' => ['stranger'], 'themes' => ['odd_theme', 'other']]);
check($r['state'] === 'unmet', 'any present is unmet', $r['reason']);
check(strpos($r['reason'], '1 unsigned plugin (stranger)') !== false
	&& strpos($r['reason'], '2 unsigned themes (odd_theme, other)') !== false,
	'and the reason names each one');
check(strpos($r['reason'], 'all mail') !== false, 'and repeats what the owner gave away');
check(strpos($r['reason'], 'never run as root') !== false, 'and says their host installers never run');

section('The encrypted data root\'s break-glass copy (WP4)');
$site = str_repeat('a', 64);
$base = array('backing' => 'luks-file', 'encrypted' => '1', 'open' => '1', 'recipient_fingerprint' => $site,
	'recipient_set_by' => 'site', 'sidecar' => '1', 'sidecar_fingerprint' => $site);
$row = VaultHealth::checkDataRootBreakGlass($base, $site);
check($row['state'] === 'verified', 'sealed to this site\'s own key: verified', $row['reason']);
$other = array_merge($base, array('recipient_fingerprint' => str_repeat('b', 64), 'sidecar_fingerprint' => str_repeat('b', 64), 'recipient_set_by' => 'install'));
$row = VaultHealth::checkDataRootBreakGlass($other, $site);
check($row['state'] === 'unmet' && strpos($row['reason'], 'not this site') !== false,
	'sealed to a key that is not this site\'s, set at install: unmet, and it says whose', $row['reason']);
$row = VaultHealth::checkDataRootBreakGlass(array_merge($other, array('recipient_set_by' => 'operator')), $site);
check($row['state'] === 'verified', 'sealed to the operator\'s key, which its management node set: verified');
$row = VaultHealth::checkDataRootBreakGlass(array_merge($base, array('sidecar' => '0', 'sidecar_fingerprint' => '')), $site);
check($row['state'] === 'unmet' && strpos($row['reason'], 'no break-glass copy right now') !== false, 'no copy on disk: unmet');
$row = VaultHealth::checkDataRootBreakGlass(array_merge($base, array('recipient_fingerprint' => '')), $site);
check($row['state'] === 'unmet' && strpos($row['reason'], 'names no recovery key') !== false, 'no recovery key named: unmet');
$row = VaultHealth::checkDataRootBreakGlass(array_merge($base, array('sidecar_fingerprint' => str_repeat('c', 64))), $site);
check($row['state'] === 'verified', 'a copy being sealed again: not a problem, only said');

section('DataRootStatus reads the status the data root tick writes');
$tmp = tempnam(sys_get_temp_dir(), 'drs');
file_put_contents($tmp, "# Written by joinery_data_root.sh\nbacking=luks-file\nencrypted=1\nopen=1\nopened_by=the TPM2 chip, at 2026-10-11 20:00:00 UTC\nrecipient_fingerprint=$site\nrecipient_set_by=site\nsidecar=1\nsidecar_fingerprint=$site\nreencrypt=\n");
$st = DataRootStatus::read($tmp);
check(DataRootStatus::encrypted($st) && DataRootStatus::opened_by($st) === 'the TPM2 chip, at 2026-10-11 20:00:00 UTC'
	&& DataRootStatus::sealed_to($st, $site) === 'this_site', 'parsed: encrypted, what opened it, sealed to this site');
check(!DataRootStatus::tpm2_chip($st) && !DataRootStatus::tpm2_off($st), 'a status from before B43 names no chip and no choice');
file_put_contents($tmp, "backing=file\ntpm2_chip=1\ntpm2=auto\nencrypted=0\n");
$st = DataRootStatus::read($tmp);
check($st !== null && !DataRootStatus::encrypted($st) && DataRootStatus::advice($st, $site, true) === array(),
	'a plain data root: read, not encrypted, no advice');
check(DataRootStatus::tpm2_chip($st) && !DataRootStatus::tpm2_off($st), 'a TPM2 chip, left to open the data root (B43)');
file_put_contents($tmp, "backing=luks-file\ntpm2_chip=1\ntpm2=off\nencrypted=1\n");
check(DataRootStatus::tpm2_off(DataRootStatus::read($tmp)), 'a chip kept from opening it: tpm2=off (B43)');
check(strpos(DataRootStatus::TPM2_TEXT, 'whoever boots it as it is gets its data') !== false,
	'what a chip protects, and what it does not, is said where the choice is offered (B43)');
unlink($tmp);
check(DataRootStatus::read('/nonexistent/data-root.status') === null, 'no status file (no data root, or a container): null');
harness_set_setting_mem('data_root_encryption_offered', '0');
$offer = DataRootStatus::encrypt_offer(array('backing' => 'file', 'encrypted' => '0'));
check(!$offer['offered'] && !$offer['ready'], 'encrypting is not offered while data_root_encryption_offered is off');
harness_set_setting_mem('data_root_encryption_offered', '1');
$offer = DataRootStatus::encrypt_offer(array('backing' => 'file', 'encrypted' => '0'));
check($offer['offered'] && ($offer['ready'] === ($offer['reasons'] === array())), 'on: offered, ready exactly when nothing is missing', implode(' | ', $offer['reasons']));
$offer = DataRootStatus::encrypt_offer(array('backing' => 'luks-file', 'encrypted' => '1'));
check(!$offer['offered'], 'on, but encrypted already: not offered');
// One layer is the rule (E2, B114): its management node records the provider's own encryption in the status file.
$offer = DataRootStatus::encrypt_offer(array('backing' => 'file', 'encrypted' => '0', 'provider_layer' => 'enabled'));
$pl = array_values(array_filter($offer['reasons'], function ($r) { return strpos($r, 'provider already encrypts its disk') !== false; }));
check($offer['offered'] && !$offer['ready'] && count($pl) === 1 && strpos($pl[0], 'Copy the site onto a new server') !== false,
	'the provider\'s layer on: offered but not ready, saying to copy the site onto a new server instead', implode(' | ', $offer['reasons']));
foreach (array('disabled', 'unknown') as $v) {
	$offer = DataRootStatus::encrypt_offer(array('backing' => 'file', 'encrypted' => '0', 'provider_layer' => $v));
	check(strpos(implode(' ', $offer['reasons']), 'provider already encrypts') === false, "the provider's layer {$v}: no such reason");
}
harness_set_setting_mem('data_root_encryption_offered', '0');

harness_finish();
?>
