<?php
/** @joinery-test
 * name: domain_bound_credentials
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/DomainBoundCredentials.php, maintenance_scripts/sysadmin_tools/manage_domain.sh, maintenance_scripts/sysadmin_tools/domain_bound_credentials.php]
 */
/**
 * A domain change stops passkeys (they belong to the domain they were made
 * on), so manage_domain.sh asks the site first and stops unless confirmed.
 * This checks what DomainBoundCredentials::describe() tells the operator for
 * each count, and that set and clear ask before they change anything.
 *
 * Run: php tests/run.php safe --filter=domain_bound_credentials
 *
 * @version 1.3 - no earlier-moves note: passkeys from another domain are not counted
 * @version 1.2 - its stand-in php lives in the harness scratch folder
 * @version 1.1 - the counts' new shape; runs the shell check itself (stop, confirm, rollback, failed check, older release)
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$zero = array('passkeys' => 0, 'passkey_users' => 0, 'signin_blocked_users' => 0, 'signin_stuck_users' => 0,
	'vault_passkey_users' => 0, 'vault_lost_users' => 0);

section('Nothing to say when the site holds no passkeys');
check(!DomainBoundCredentials::any($zero), 'no passkeys: nothing is affected');
check(DomainBoundCredentials::describe($zero) === array(), 'no passkeys: no effect lines, so the move asks nothing');

section('One person, one passkey');
$one = array_merge($zero, array('passkeys' => 1, 'passkey_users' => 1));
$lines = DomainBoundCredentials::describe($one);
check(DomainBoundCredentials::any($one), 'one passkey is enough to stop and ask');
check(strpos($lines[0], '1 person uses a passkey here (1 passkey)') === 0, 'singular wording: ' . $lines[0]);
check(count($lines) === 1, 'only the passkey line');

section('Many people, every effect');
$many = array('passkeys' => 6, 'passkey_users' => 5, 'signin_blocked_users' => 3, 'signin_stuck_users' => 1,
	'vault_passkey_users' => 2, 'vault_lost_users' => 1);
$text = implode("\n", DomainBoundCredentials::describe($many));
check(strpos($text, '5 people use a passkey here (6 passkeys)') !== false, 'plural wording for passkey holders');
check(strpos($text, '2 people are asked for a second step at every sign-in with no authenticator app') !== false,
	'the blocked people an administrator can still help, the stuck one apart');
check(strpos($text, 'an administrator can remove their old passkey on their user page') !== false, 'names the admin action for them');
check(strpos($text, '1 person is asked for a second step at every sign-in with no authenticator app and fewer than 3 unused recovery codes') !== false,
	'the person the unlocker floor would leave stuck has a line of their own');
check(strpos($text, 'an administrator cannot remove the old passkey either') !== false, 'and is not told an administrator can help');
check(strpos($text, '2 people unlock sealed data with a passkey') !== false, 'names vault unlocks');
check(strpos($text, '1 person has sealed data that only a passkey unlocks') !== false, 'names who would lose sealed data');
check(substr_count($text, 'Before') >= 3, 'every remedy is a step before the move');

section('manage_domain.sh asks before it changes anything');
$sh = (string)file_get_contents(dirname(__DIR__, 3) . '/maintenance_scripts/sysadmin_tools/manage_domain.sh');
foreach (array('cmd_set', 'cmd_clear') as $fn) {
	$start = strpos($sh, $fn . '() {');
	$end = strpos($sh, "\n}\n", (int)$start);
	$body = ($start === false || $end === false) ? '' : substr($sh, $start, $end - $start);
	$ask = strpos($body, 'check_domain_bound_credentials');
	$backup = strpos($body, 'create_backup');
	check($ask !== false && $backup !== false && $ask < $backup, $fn . ' asks before its first change (the backup)');
	check(strpos($body, '--confirm) confirmed=true') !== false, $fn . ' takes --confirm');
}
check(strpos($sh, 'check_domain_bound_credentials "$sitename" "$kind" false warn') !== false, 'rollback warns and goes ahead');

section('The shell check, run: stop, confirm, warn, failed check, older release');
if (!preg_match('/^check_domain_bound_credentials\(\) \{.*?^\}$/ms', $sh, $fm)) {
	check(false, 'check_domain_bound_credentials() found in manage_domain.sh');
} else {
	// The harness's own scratch folder, removed however the run ends.
	$tmp = harness_scratch_dir('domain_bound_credentials');
	@mkdir($tmp . '/bin', 0700, true);
	foreach (array('withkeys', 'broken') as $site) {
		mkdir($tmp . '/sites/' . $site . '/maintenance_scripts/sysadmin_tools', 0700, true);
		touch($tmp . '/sites/' . $site . '/maintenance_scripts/sysadmin_tools/domain_bound_credentials.php');
	}
	// A stand-in php: the site's answer, chosen by the path it is handed.
	file_put_contents($tmp . '/bin/php', "#!/bin/bash\ncase \"\$1\" in\n"
		. "  */withkeys/*) echo 'DOMAIN_BOUND={\"passkeys\":1}'; echo 'EFFECT: one passkey line' ;;\n"
		. "  */broken/*) echo 'PHP Fatal error: boom in x.php'; exit 255 ;;\n"
		. "esac\n");
	chmod($tmp . '/bin/php', 0700);
	$fn = str_replace('/var/www/html/${sitename}', $tmp . '/sites/${sitename}', $fm[0]);
	$run = function (string $args) use ($tmp, $fn): array {
		$script = 'print_info() { echo "INFO $1"; }; print_warning() { echo "WARN $1"; }; print_error() { echo "ERROR $1"; };'
			. ' site_engine() { return 1; };' . "\n" . $fn . "\n" . 'check_domain_bound_credentials ' . $args . ' 2>&1; echo "RC=$?"';
		$out = shell_exec('PATH=' . escapeshellarg($tmp . '/bin') . ':$PATH bash -c ' . escapeshellarg($script) . ' 2>&1');
		preg_match('/RC=(\d+)/', (string)$out, $m);
		return array((int)($m[1] ?? -1), (string)$out);
	};
	list($rc, $out) = $run('withkeys baremetal false');
	check($rc === 1 && strpos($out, 'one passkey line') !== false && strpos($out, 'Nothing was changed') !== false,
		'passkeys, not confirmed: says who and stops (rc ' . $rc . ')');
	list($rc, $out) = $run('withkeys baremetal true');
	check($rc === 0 && strpos($out, 'Going ahead (--confirm)') !== false, 'passkeys, confirmed: goes ahead');
	list($rc, $out) = $run('withkeys baremetal false warn');
	check($rc === 0 && strpos($out, 'Rolling back') !== false, 'rollback: warns in its own words and goes ahead');
	list($rc, $out) = $run('broken baremetal false');
	check($rc === 1 && strpos($out, 'PHP Fatal error: boom') !== false, 'a failed check shows its cause and needs --confirm');
	list($rc, $out) = $run('broken baremetal true');
	check($rc === 0, 'a failed check, confirmed: goes ahead');
	list($rc, $out) = $run('oldrelease baremetal false');
	check($rc === 0 && strpos($out, 'cannot say what a domain change affects') !== false, 'an older release without the check: warns and goes ahead');
}

harness_finish();
