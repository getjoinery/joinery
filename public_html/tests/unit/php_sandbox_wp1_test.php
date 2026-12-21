<?php
/** @joinery-test
 * name: php_sandbox_wp1
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The PHP-side changes a fenced PHP service needs (spec php_service_sandbox, WP1):
 *
 *  - PhpSandbox::fenced() reads the kernel's flag and nothing else
 *  - the test dashboard's action refuses on a fenced server before it starts anything
 *  - MlKem768 hands its work to the start-up copy when that class exists,
 *    and the copy is this file with only its class line renamed
 *  - the release publisher answers nothing to a web request, and no route names it
 *  - the two uninstall hooks call no root helper; the wrappers take no remove
 *  - PhpSandbox::proof() and proofAllowed(): the answer root asks a fenced site for (WP4)
 *  - DriveSealed's temporary folder is this account's own
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
$root = rtrim(PathHelper::getIncludePath(''), '/');
$read = function (string $rel) use ($root): string { return (string)@file_get_contents($root . '/' . $rel); };

section('fenced is the kernel flag');
$fixture = tempnam(sys_get_temp_dir(), 'sbx');
$real = PhpSandbox::$status_path;
PhpSandbox::$status_path = $fixture;
file_put_contents($fixture, "Name:\tphp\nNoNewPrivs:\t1\nSeccomp:\t2\n");
check(PhpSandbox::fenced() === true, 'NoNewPrivs 1 reads as fenced');
file_put_contents($fixture, "Name:\tphp\nNoNewPrivs:\t0\n");
check(PhpSandbox::fenced() === false, 'NoNewPrivs 0 reads as not fenced');
file_put_contents($fixture, "Name:\tphp\nNoNewPrivs:\t10\n");
check(PhpSandbox::fenced() === false, 'only the exact value 1 counts');
PhpSandbox::$status_path = $fixture . '.missing';
check(PhpSandbox::fenced() === false, 'an unreadable status reads as not fenced');
PhpSandbox::$status_path = $real;
unlink($fixture);

section('the test dashboard on a fenced server');
$run = $read('logic/tests_run_logic.php');
$gate = strpos($run, 'PhpSandbox::fenced()');
check($gate !== false && $gate < strpos($run, 'proc_open('), 'the action asks before it starts the runner');
check($gate > strpos($run, 'Access::decide(10'), 'and after the permission check, so the refusal tells an outsider nothing');
$dash = $read('tests/index.php');
check(strpos($dash, 'PhpSandbox::fenced()') !== false && strpos($dash, 'php tests/run.php') !== false,
	'the page names the terminal command');

section('the sealing class hands off to the start-up copy');
$src = $read('includes/MlKem768.php');
check(preg_match_all('/^class MlKem768 \{$/m', $src) === 1, 'one class line, in the form the copy step renames');
$copy = preg_replace('/^class MlKem768 /m', 'class ' . MlKem768::BOUND_CLASS . ' ', $src);
check(!class_exists(MlKem768::BOUND_CLASS, false), 'no copy is loaded in an ordinary process');
if (MlKem768::unavailableReason() === null) {
	$alone = new MlKem768();
	$seed = random_bytes(MlKem768::SEED_BYTES);
	list($ct, $ss) = $alone->encapsulate($alone->keygen($seed));
	check(hash_equals($ss, $alone->decapsulate($seed, $ct)), 'with no copy the class does the work itself');
	$file = tempnam(sys_get_temp_dir(), 'mlk') . '.php';
	file_put_contents($file, $copy);
	require $file;
	unlink($file);
	$handed = new MlKem768();
	list($ct2, $ss2) = $handed->encapsulate($handed->keygen($seed));
	check(hash_equals($ss2, $handed->decapsulate($seed, $ct2)), 'with the copy loaded a round trip still agrees');
	check(hash_equals($ss, $handed->decapsulate($seed, $ct)), 'and it opens what the class sealed alone');
	$bound = new ReflectionProperty(MlKem768::BOUND_CLASS, 'ffi');
	check($bound->getValue() !== null, 'the copy is the one that bound the library');
	check(strlen($handed->shake256('x', 40)) === 40 && MlKem768::unavailableCause() === null, 'every public call is handed over');
} else {
	skip('ML-KEM is not available in this process: ' . MlKem768::unavailableReason());
}
$handoffs = preg_match_all('/if \(self::handsOff\(\)\)/', $src);
$publics = preg_match_all('/^\tpublic (static )?function (?!__construct)/m', $src);
check($handoffs === $publics, 'every public method but the constructor hands off (' . $handoffs . ' of ' . $publics . ')');

section('the publisher is command line only');
$pub = $read('plugins/server_manager/includes/publish_upgrade.php');
check((bool)preg_match("/if \(php_sapi_name\(\) !== 'cli'\) \{\s*http_response_code\(404\);\s*exit;/", substr($pub, 0, 900)),
	'a web request is answered 404 before anything loads');
foreach (array('$_POST', '$_GET', 'AdminPage', 'SessionControl', '@joinery-admin') as $web) {
	check(strpos($pub, $web) === false, 'it holds no ' . $web);
}
check(strpos($read('plugins/server_manager/serve.php'), 'includes/publish_upgrade') === false, 'no route names it');

section('uninstall hooks leave the host to the remover');
check(!is_file($root . '/plugins/office_editor/uninstall.php'), 'the office editor has no uninstall hook');
$mail = $read('plugins/mail_apps/uninstall.php');
check(strpos($mail, "run('remove')") === false && strpos($mail, 'withdrawFromHost') !== false,
	'mail apps keeps its container branch and calls no helper');
check(strpos($read('plugins/mail_apps/includes/MailAppGateway.php'), "'remove' => 'GATEWAY_REMOVED'") === false,
	'the gateway wrapper takes no remove');
check((bool)preg_match("/function hostCommand\(\\\$verb\) \{\s*if \(\\\$verb !== 'off'\)/", $read('plugins/office_editor/includes/OfficeEditor.php')),
	'the editor wrapper takes off only');
foreach (array('office_editor' => 'remove_office_editor.sh', 'mail_apps' => 'remove_mail_gateway.sh') as $plugin => $script) {
	$manifest = json_decode($read('plugins/' . $plugin . '/plugin.json'), true);
	check(is_array($manifest) && basename((string)($manifest['host_remover'] ?? '')) === $script, $plugin . ' declares its host remover');
}

section('the sealed temporary folder is private');
$sealed = $read('includes/DriveSealed.php');
check(strpos($sealed, '0777') === false, 'no folder is made writable by everyone');
$m = new ReflectionMethod('DriveSealed', 'tempPath');
$path = $m->invoke(null, 'probe');
$dir = dirname($path);
$st = lstat($dir);
check(($st['mode'] & 0777) === 0700 && $st['uid'] === posix_geteuid(), 'the folder is 0700 and this account\'s');
check(basename($dir) === 'drive_sealed_' . posix_geteuid(), 'one folder per account');

section('the proof a fenced site gives root (WP4)');
$tok = str_repeat('ab12', 8);
$tok_file = sys_get_temp_dir() . '/php_sandbox_proof_' . bin2hex(random_bytes(4));
file_put_contents($tok_file, $tok . "\n");
PhpSandbox::$proof_file_stand_in = $tok_file;
check(PhpSandbox::proofAllowed('127.0.0.1', $tok) && PhpSandbox::proofAllowed('::1', $tok) && PhpSandbox::proofAllowed('::ffff:127.0.0.1', $tok)
	&& PhpSandbox::proofAllowed('127.8.9.10', $tok), 'this machine, either family, with the token: answered');
check(!PhpSandbox::proofAllowed('203.0.113.7', $tok) && !PhpSandbox::proofAllowed('2001:db8::1', $tok) && !PhpSandbox::proofAllowed('::ffff:203.0.113.7', $tok)
	&& !PhpSandbox::proofAllowed('not an address', $tok) && !PhpSandbox::proofAllowed('', $tok), 'any other address: not answered');
check(!PhpSandbox::proofAllowed('127.0.0.1', str_repeat('ab13', 8)) && !PhpSandbox::proofAllowed('127.0.0.1', '') && !PhpSandbox::proofAllowed('127.0.0.1', $tok . "\n")
	&& !PhpSandbox::proofAllowed('127.0.0.1', '../' . $tok), 'a wrong, empty or misshapen token: not answered');
unlink($tok_file);
check(!PhpSandbox::proofAllowed('127.0.0.1', $tok), 'no proof under way, no token file: nobody is answered');
file_put_contents($tok_file, "\n");
check(!PhpSandbox::proofAllowed('127.0.0.1', ''), 'an empty token file answers nobody');
unlink($tok_file);
PhpSandbox::$proof_file_stand_in = null;
$class = $read('includes/PhpSandbox.php');
check(strpos($class, '$owner !== 0') !== false && strpos($class, '($mode & 0022) !== 0') !== false && strpos($class, 'hash_equals($want, $token)') !== false,
	'the real token file must be root\'s alone, and is compared in constant time');
$fake = sys_get_temp_dir() . '/php_sandbox_site_' . bin2hex(random_bytes(4));
mkdir($fake . '/uploads', 0700, true);
mkdir($fake . '/cache/root_requests', 0700, true);
mkdir($fake . '/logs', 0500);
$lines = PhpSandbox::proof($fake);
check(in_array('uploads=ok', $lines, true) && in_array('cache=ok', $lines, true) && in_array('root_requests=ok', $lines, true)
	&& in_array('storage=absent', $lines, true) && in_array('backups=absent', $lines, true), 'each folder that exists is written and cleaned, an absent one is said', implode(' ', $lines));
if (posix_geteuid() !== 0) {
	check(in_array('logs=refused', $lines, true) && end($lines) === 'proof=failed', 'one folder that refuses the write fails the proof', implode(' ', $lines));
}
chmod($fake . '/logs', 0700);
$lines = PhpSandbox::proof($fake);
check(end($lines) === 'proof=ok' && $lines[0] === 'fenced=' . (PhpSandbox::fenced() ? '1' : '0') && count(glob($fake . '/*/.php_sandbox_proof_*')) === 0,
	'all written: proof=ok, the kernel\'s flag first, and no file left behind', implode(' ', $lines));
check(!preg_grep('/^backup_ledger=/', $lines), 'a site with no backup ledger folder says nothing of one', implode(' ', $lines));
mkdir($fake . '/config/backup-ledger', 0700, true);
$lines = PhpSandbox::proof($fake);
check(in_array('backup_ledger=ok', $lines, true) && end($lines) === 'proof=ok' && count(glob($fake . '/config/backup-ledger/.php_sandbox_proof_*')) === 0,
	'the backup ledger, this process\'s own folder inside config/, is written and cleaned too', implode(' ', $lines));
foreach (array('config/backup-ledger', 'config', 'cache/root_requests', 'cache', 'uploads', 'logs') as $d) { rmdir($fake . '/' . $d); }
rmdir($fake);
$view = $read('includes/php_sandbox_proof_route.php');
check(strpos($view, 'PhpSandbox::proofAllowed(') !== false && strpos($view, 'display_404_page()') < strpos($view, 'PhpSandbox::proof()'),
	'the page answers not-found before it does anything, unless the request is allowed');

section('the proof\'s sealing line is a round trip');
$sealing = PhpSandbox::sealingWorks();
check(in_array($sealing, array('ok', 'unavailable'), true), 'sealingWorks() seals and opens, or says sealing is unavailable here', $sealing);
check(MlKem768::unavailableReason() !== null || $sealing === 'ok', 'where sealing is available the round trip comes out right', $sealing);
$proof_src = (string)file_get_contents(PathHelper::getIncludePath('includes/PhpSandbox.php'));
check(strpos($proof_src, "'sealing=' . self::sealingWorks()") !== false, 'the proof prints that answer');

harness_finish();
