<?php
/** @joinery-test
 * name: mail_hostname_shape
 * tier: safe
 * env: any
 * needs: []
 * timeout: 30
 * covers: [public_html/plugins/mailbox/provisioning/install_email.sh, public_html/plugins/mailbox/logic/admin_mailbox_server_logic.php]
 */

/**
 * The mail hostname reaches main.cf as root: install_email.sh reads
 * mailbox_mail_hostname from the database (which the web user writes) and
 * runs `postconf -e "myhostname = ..."` with it. Pinned
 * (specs/no_plugin_root.md B4):
 *
 *   - the installer uses the value only when it is a host name, and the check
 *     comes before the value is used;
 *   - a refused value is not replaced by the site's domain either;
 *   - the Server tab refuses to save one, with the same pattern.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$installer = PathHelper::getIncludePath('plugins/mailbox/provisioning/install_email.sh');
$logic = PathHelper::getIncludePath('plugins/mailbox/logic/admin_mailbox_server_logic.php');
$src = (string)file_get_contents($installer);
$logic_src = (string)file_get_contents($logic);

section('the installer checks the name before it uses it');
$guard_at = strpos($src, 'HOSTNAME_REFUSED=1');
$use_at = strpos($src, 'postconf -e "myhostname = ${AUTHSERV_ID}"');
check($guard_at !== false && $use_at !== false && $guard_at < $use_at, 'the check comes before postconf is given the name');
check(strpos($src, 'if [[ -z "${AUTHSERV_ID}" && "${HOSTNAME_REFUSED}" == "0" ]]; then') !== false,
	'a refused name is not quietly replaced by the site\'s domain');

check((bool)preg_match('/\[\[ "\$\{AUTHSERV_ID\}" =~ (\^\S+\$) \]\]/', $src, $m), 'the installer\'s pattern is found');
$pattern = $m[1] ?? '';

section('the pattern takes host names and nothing else');
$cases = array(
	'mail.example.com' => true,
	'mx1.mail.example.co.uk' => true,
	'localhost' => false,
	'mail.example.com,$myorigin' => false,
	'$myhostname' => false,
	'mail.example.com;id' => false,
	'-mail.example.com' => false,
	'mail..example.com' => false,
	'' => false,
);
foreach ($cases as $value => $want) {
	$cmd = 'v=' . escapeshellarg($value) . '; [[ "$v" =~ ' . $pattern . ' ]] && echo yes || echo no';
	$got = trim((string)shell_exec('bash -c ' . escapeshellarg($cmd)));
	check(($got === 'yes') === $want, ($want ? 'accepts ' : 'refuses ') . var_export($value, true), 'bash said ' . $got);
	check((bool)preg_match('/' . $pattern . '/D', $value) === $want, 'and the PHP form of it agrees on ' . var_export($value, true));
}

section('the Server tab refuses to save one');
check(strpos($logic_src, "preg_match('/" . $pattern . "/D', \$new_hostname)") !== false,
	'admin_mailbox_server_logic.php checks the same pattern before saving');
$check_at = strpos($logic_src, "preg_match('/" . $pattern . "/D'");
$write_at = strpos($logic_src, "mailbox_setup_write_setting('mailbox_mail_hostname'");
check($check_at !== false && $write_at !== false && $check_at < $write_at, 'and checks before it writes');

harness_finish();
