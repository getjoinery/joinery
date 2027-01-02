<?php
/** @joinery-test
 * name: mailbox_mail_stack_packages
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/plugins/mailbox/provisioning/provision_spam_scanner.sh, public_html/plugins/mailbox/provisioning/provision_relay.sh, public_html/plugins/mailbox/provisioning/rspamd_stateless.sh]
 */
/**
 * What the mail stack installs.
 *
 * One program checks mail: rspamd. It writes the SPF, DKIM and DMARC verdicts
 * the router reads, scores content, and signs what the box sends
 * (mail_checking_in_rspamd.md). opendkim and opendmarc did the first and last
 * of those and are not installed. Their package names coming back into either
 * installer would put two verdicts on every message again, and with opendmarc
 * comes its dependency on `dbconfig-mysql | dbconfig-no-thanks`, which apt
 * resolves by installing a MySQL client stack onto a PostgreSQL platform.
 *
 * Run:  php plugins/mailbox/tests/mail_stack_packages_test.php
 *
 * @version 2.1
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');

harness_boot();

$dir = __DIR__ . '/../provisioning/';
$installers = array(
	'a site box' => array('install_email.sh', '/^\s*postconf -e "\$\{list\} = \$\{MILTER_ENTRY\}"/m', 'provision_spam_scanner.sh'),
	'a relay'    => array('provision_relay.sh', '/^postconf_set "smtpd_milters" "inet:localhost:11332"$/m', 'provision_relay.sh'),
);

foreach ($installers as $who => $spec) {
	list($file, $wire_pattern, $wire_file) = $spec;
	$src = (string)@file_get_contents($dir . $file);

	section('What ' . $who . ' installs');

	check($src !== '', $file . ' exists');

	$has_list = preg_match('/^PACKAGES=\(([^)]*)\)/m', $src, $m) === 1;
	check($has_list, $who . ' declares its package list');
	$packages = $has_list ? preg_split('/\s+/', trim($m[1])) : array();

	check(in_array('postfix', $packages, true), $who . ' installs Postfix');
	foreach (array('opendkim', 'opendkim-tools', 'opendmarc', 'dbconfig-no-thanks') as $gone) {
		check(!in_array($gone, $packages, true), $who . ' does not install ' . $gone);
	}
	$mysql_named = array_filter($packages, function ($p) { return stripos($p, 'mysql') !== false; });
	check(empty($mysql_named), $who . ' requests no MySQL package by name',
		empty($mysql_named) ? 'none' : implode(', ', $mysql_named));

	// Nothing outside a comment may install, configure or wire either program.
	// The one function that removes them from a box that has them lives in
	// rspamd_stateless.sh, so the installers themselves name neither.
	$code = preg_replace('/^\s*#.*$/m', '', $src);
	check(preg_match('/opendkim|opendmarc|8891|8893/', $code) === 0,
		$who . ' names neither program outside its comments');
	check(preg_match('/^\s*mail_checkers_retire_old$/m', $src) === 1,
		$who . ' removes both from a box that still has them');

	// rspamd is Postfix's only milter.
	check(preg_match($wire_pattern, (string)@file_get_contents($dir . $wire_file)) === 1,
		$who . ' makes rspamd the only program Postfix hands arriving mail to');
}

section('rspamd comes from its makers, without redis');

// Both installers go through the one function in the shared file.
$shared = (string)@file_get_contents($dir . 'rspamd_stateless.sh');
foreach (array('a site box' => 'provision_spam_scanner.sh', 'a relay' => 'provision_relay.sh') as $who => $file) {
	$src = (string)@file_get_contents($dir . $file);
	check(preg_match('/^\s*if ! rspamd_install_package; then$/m', $src) === 1,
		$who . ' installs rspamd through the shared function');
	check(preg_match('/^\s*apt-get install\b.*rspamd/m', $src) === 0, $who . ' installs it in no other way');
}
check(strpos($shared, 'get=(apt-get install -y --no-remove --no-install-recommends ') !== false,
	'rspamd is installed without its recommended redis-server');
check(preg_match('#^URIs: https://\$\{RSPAMD_APT_HOST\}/apt-stable/$#m', $shared) === 1, 'over https');
check(substr_count($shared, '-----BEGIN PGP PUBLIC KEY BLOCK-----') === 1,
	'the one key trusted for that source is carried here, not downloaded');

harness_finish();
