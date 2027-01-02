<?php
/** @joinery-test
 * name: installer_contract
 * tier: safe
 * env: any
 * needs: []
 * covers: [maintenance_scripts/install_tools/**, maintenance_scripts/sysadmin_tools/**, public_html/composer.json, public_html/includes/cloudflare_ip_ranges.txt, public_html/plugins/mail_apps/provisioning/**, public_html/plugins/mailbox/provisioning/**, public_html/utils/*.php, public_html/plugins/server_manager/includes/SupportBundlePublisher.php, public_html/tests/email/auth_analysis.php, public_html/tests/integration/*_gate.sh, public_html/tests/lib/joinery_data_root_rig.sh]
 */
/**
 * The promises the published install path makes, held to the code that makes them.
 *
 * Everything here guards a defect that shipped once (specs/installer_defects.md).
 * The common shape of those defects was drift no one could see: a document
 * describing behavior the script did not have, a hardening step that assumed an
 * account it never created, a credential printed on a page that no longer knew
 * the value. None of them fail loudly at install time — they fail for a stranger
 * on a server we cannot see. So they are pinned here instead.
 *
 * These are almost all text assertions over scripts rather than executions of
 * them. install.sh provisions a server; running it in a test suite is not an
 * option, and --help is the sole exception, being the one subcommand whose
 * whole job is to print and exit. That limits what can be claimed: a check
 * passing means the guard is still written down, not that a live install
 * behaves. The three-branch SSH behavior is verified by hand on a real box —
 * see the spec's Testing section.
 *
 * Runs offline, no DB.
 * Run: php tests/unit/installer_contract_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();

$site_root   = dirname(PathHelper::getRootDir());
$install_sh  = $site_root . '/maintenance_scripts/install_tools/install.sh';
$site_init   = $site_root . '/maintenance_scripts/install_tools/_site_init.sh';
$handoff     = $site_root . '/maintenance_scripts/install_tools/linode_stackscript.sh';
$wrapper     = $site_root . '/maintenance_scripts/install_tools/linode_stackscript_wrapper.sh';
$reset_tool  = $site_root . '/maintenance_scripts/sysadmin_tools/reset_admin_password.php';
$bundle_tool = $site_root . '/maintenance_scripts/sysadmin_tools/install_bundle.php';
// A development tree keeps LICENSE.md beside public_html; an installed site
// keeps it inside public_html, because that is where publish_upgrade.php copies
// it into the archive. Look in both, so this reads the same on either layout.
$license     = $site_root . '/LICENSE.md';
if (!is_file($license)) {
	$license = PathHelper::getRootDir() . '/LICENSE.md';
}
$publish     = PathHelper::getIncludePath('plugins/server_manager/includes/publish_upgrade.php');
$quickstart  = PathHelper::getIncludePath('docs/quickstart.md');
$upgrade     = PathHelper::getIncludePath('utils/upgrade.php');

$install_src   = is_file($install_sh) ? file_get_contents($install_sh) : '';
$site_init_src = is_file($site_init) ? file_get_contents($site_init) : '';
$handoff_src   = is_file($handoff) ? file_get_contents($handoff) : '';
$wrapper_src   = is_file($wrapper) ? file_get_contents($wrapper) : '';
$publish_src   = is_file($publish) ? file_get_contents($publish) : '';
$quickstart_md = is_file($quickstart) ? file_get_contents($quickstart) : '';
$installation  = PathHelper::getIncludePath('docs/installation.md');
$installation_md = is_file($installation) ? file_get_contents($installation) : '';
$upgrade_src   = is_file($upgrade) ? file_get_contents($upgrade) : '';


section('DNS not being ready does not stop an install');

// The original defect: `install.sh site` ran an early DNS check and exited
// before doing any work when a real domain did not resolve here. Everything
// downstream already tolerated a missing certificate, so the gate was the only
// thing turning "no cert yet" into "no site at all".
check($install_src !== '', 'install.sh is readable', $install_sh);

// Isolate the early DNS block so an `exit 1` elsewhere in the file cannot
// mask a regression here.
$dns_block = '';
if (preg_match('/Early DNS check.*?\n    fi\n/s', $install_src, $m)) {
	$dns_block = $m[0];
}
check($dns_block !== '', 'the early DNS check block is findable');
check($dns_block !== '' && strpos($dns_block, 'exit 1') === false,
	'the DNS check does not abort the install',
	'an exit in this block is the defect the spec removed');
check(strpos($install_src, 'SSL_DEFERRED=1') !== false,
	'a deferred certificate is recorded so the summary can report it');
check(strpos($install_src, 'print_ssl_deferred_notice') !== false,
	'the closing summary prints the deferred-SSL notice');

// The doc and the behavior drifting apart is what made this defect expensive:
// the quickstart described the graceful path for as long as the script aborted.
// The quickstart is the StackScript path, where the retry timer issues the
// certificate on its own once DNS points here. Its text lives on
// getjoinery.com (content pack, outside this repo); what the repo keeps is a
// link page, pinned here so the docs never grow a second copy that can drift.
check(strpos($install_src, 'sysadmin_tools/setup_ssl.sh') !== false,
	'install.sh names the command that issues the certificate later');
check(strpos($quickstart_md, 'https://getjoinery.com/page/quickstart') !== false,
	'docs/quickstart.md links the live quick start');
check(stripos($quickstart_md, '## Step') === false,
	'and carries no walkthrough of its own',
	'the quick start has one copy, on getjoinery.com');


section('Server hardening turns SSH login off for every account, asks first, and creates no account');

// SSH login is off by default for every account, root's keys and the sudo
// account included, and the installer says so before anything else, going on
// at a terminal only on Confirm. --keep-root-login keeps the older rules:
// root that holds keys keeps key login, a run under sudo leaves that account
// the way in, root reached only by password is left as it is. The behaviour
// is root_ssh_login_gate.sh's; these pin the shape.
check(strpos($install_src, 'derive_ssh_access()') !== false && strpos($install_src, 'configure_ssh_access()') !== false,
	'install.sh derives what root login may become, and one function applies it');
check(strpos($install_src, 'SUDO_USER') !== false,
	'the sudo-from-a-normal-account branch is present');
check(strpos($install_src, '--keep-root-login) KEEP_ROOT_LOGIN=1 ;;') !== false
	&& preg_match('/if ! ssh_login_kept; then\s+SSH_ROOT_LOGIN="no"\s+SSH_SEALED=1\s+return 0/', $install_src) === 1,
	'--keep-root-login is an option, and without it SSH login is turned off for every account');
check(strpos($install_src, 'confirm_sealed_install()') !== false
	&& strpos($install_src, "read -r -p \"Type 'Confirm' to continue. \" answer") !== false
	&& strpos($install_src, 'To keep ssh login, stop here and run the install again with --keep-root-login.') !== false,
	'the installer says so first, names the flag, and asks for Confirm');
check(strpos($install_src, '/root/.ssh/authorized_keys') !== false && strpos($install_src, 'SSH_ROOT_LOGIN="prohibit-password"') !== false,
	'with it, root that holds keys keeps key login and loses password login');
check(preg_match('/^[^#\n]*(useradd[^\n]*user1|sudoers\.d\/user1|usermod[^\n]*user1)/m', $install_src) === 0,
	'server setup creates no user1, grants it no sudo, and adds it to no group');

// Only PermitRootLogin and DenyUsers are conditional. If this assertion ever
// needs relaxing, the question to ask is whether the directive being skipped
// can lock anyone out — most cannot, and those always apply.
check(strpos($install_src, '[ -z "$SSH_ROOT_LOGIN" ] || settings+=("PermitRootLogin ${SSH_ROOT_LOGIN}")') !== false
	&& strpos($install_src, '[ "$SSH_SEALED" -eq 0 ] || settings+=("DenyUsers *")') !== false,
	'PermitRootLogin and DenyUsers are written only as derive_ssh_access decided');
check(strpos($install_src, '00-joinery-root-login.conf') !== false && strpos($install_src, 'sshd -t') !== false,
	'the setting goes in an sshd drop-in that sorts first, checked before the restart');
check(preg_match('/^\s*sed -i .s\/#?PasswordAuthentication yes\/PasswordAuthentication yes\//m', $install_src) === 0,
	'install.sh does not turn password authentication on',
	'it was enabling password auth while leaving no account able to use it');
$handoff_b = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/linode_stackscript.sh');
check(strpos($handoff_b, '${JOINERY_SSH_KEY') === false && strpos($handoff_b, '/root/.ssh/authorized_keys') === false,
	'the Linode handoff places no SSH key');


section('No shared admin credential ships with a release');

check($site_init_src !== '', '_site_init.sh is readable', $site_init);
// A bare-metal site runs update_database once at install, as a container does
// at every start, so it has its sealed-secret registry, key canary and file
// signing key before its first upgrade (site_copy.md B29). After the plugin
// bundle, so the registry covers what the bundle installed.
$ud_at  = strpos($site_init_src, 'utils/update_database.php" --upgrade');
$bun_at = strpos($site_init_src, 'php "$BUNDLE_TOOL"');
$svc_at = strpos($site_init_src, '# OPTIONAL SERVICES');
check($ud_at !== false && $bun_at !== false && $svc_at !== false && $bun_at < $ud_at && $ud_at < $svc_at,
    'a bare-metal install runs update_database after the plugin bundle and before the optional services');
check(preg_match('/if \[ "\$DOCKER_MODE" = false \]; then\n    log "Running update_database\.\.\."/', $site_init_src) === 1,
    'only on bare metal: a container runs it at every start, straight after _site_init.sh');
check(strpos($site_init_src, 'reset_admin_password.php') !== false,
	'_site_init.sh sets a per-site admin password on install');
check(strpos($site_init_src, 'JOINERY_ADMIN_PASSWORD') !== false,
	'an unattended installer can supply the password instead',
	'the one-click path has no terminal to read a file from');
check(strpos($site_init_src, '--password-file=') !== false,
	'the password is handed over in a file, not an argument',
	'arguments are visible in ps');
check(is_file($reset_tool), 'the reset tool exists where _site_init.sh calls it', $reset_tool);
// The reset tool changes nothing when it refuses the new address (a domain
// that takes no mail), so one call with both left the seeded default password
// on a site about to be exposed (B105): the password goes on alone then.
check(strpos($site_init_src, 'if RESET_OUT=$(php "$RESET_TOOL" $RESET_ARGS 2>&1); then') !== false
	&& strpos($site_init_src, 'if RESET_OUT=$(php "$RESET_TOOL" $RESET_BASE 2>&1); then') !== false
	&& strpos($site_init_src, 'RESET_ARGS="$RESET_BASE"') !== false,
	'a refused admin address still gets the per-site password, without the address change');
check(strpos($site_init_src, '"$RESET_TOOL" $RESET_ARGS >/dev/null') === false
	&& strpos($site_init_src, 'The admin address $ADMIN_EMAIL was not set:') !== false,
	'and the tool\'s reason is said, not discarded');
// The install's summary reads the address from the credentials file, else
// JOINERY_ADMIN_EMAIL: with a supplied password and a refused address, that
// fallback names a login that does not exist, so the file is written then too.
check(strpos($site_init_src, 'if [ "$ADMIN_PASSWORD_SUPPLIED" = false ] || [ -n "$ADMIN_EMAIL_REFUSED" ]; then') !== false,
	'a refused address writes the credentials file, naming the address that signs in, whoever chose the password');
// And the summary believes the file: with the refusal recorded there, the
// address asked for (JOINERY_ADMIN_EMAIL) is not printed as the sign-in address
// (live check 2026-11-27: 'Email: x@joinerytest.com' under a refused address).
if (preg_match('/^print_admin_login\(\) \{.*?^\}\n/ms', $install_src, $m)) {
	$tmp = harness_scratch_dir('installer_contract_admin_login');
	preg_match('/^admin_password_not_set_reason\(\) \{.*?^\}\n/ms', $install_src, $reason_fn);
	file_put_contents($tmp . '/fn.sh', "YELLOW=; NC=; BLUE=; RED=; GREEN=\nprint_services_outcome() { :; }\n" . ($reason_fn[0] ?? '') . $m[0]);
	file_put_contents($tmp . '/admin_credentials.txt', "Joinery admin login for s\n\nUsername: admin\n\nThe password is the one supplied at install time.\n"
		. "The address asked for was not set (a@example.invalid: refused); change it on the account's profile.\n");
	$out = (string)shell_exec('JOINERY_ADMIN_EMAIL=a@example.invalid bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_admin_login ' . $tmp . '/admin_credentials.txt') . ' 2>&1');
	check(strpos($out, 'Email:') === false && strpos($out, 'was not set') !== false,
		'a refused admin address is said as refused in the summary, not printed as the sign-in address', $out);
	unlink($tmp . '/admin_credentials.txt');
	$out = (string)shell_exec('JOINERY_ADMIN_EMAIL=a@example.invalid bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_admin_login ' . $tmp . '/admin_credentials.txt') . ' 2>&1');
	check(strpos($out, 'Email:    a@example.invalid') !== false, 'an accepted address with no credentials file is still named', $out);
	// An install that could not set the admin password leaves a locked account:
	// the summary says so and names no login (live check 2026-12-19: an install
	// ended "complete", printing an address that was never set).
	file_put_contents($tmp . '/admin_password_not_set', "the tool could not read the site\n");
	$out = (string)shell_exec('JOINERY_ADMIN_EMAIL=a@example.invalid bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_admin_login ' . $tmp . '/admin_credentials.txt') . ' 2>&1');
	check(strpos($out, 'no admin password was set') !== false && strpos($out, 'the tool could not read the site') !== false
		&& strpos($out, 'Email:') === false && strpos($out, 'reset_admin_password.php --user-id=1') !== false,
		'a password that was not set is said in the summary with its reason and the command, and no login is named', $out);
	$out = (string)shell_exec('bash -c ' . escapeshellarg('. ' . $tmp . '/fn.sh; print_admin_login /var/www/html/s/config/admin_credentials.txt "echo exec s cat" "x"') . ' 2>&1');
	check(strpos($out, 'sudo echo exec -it s php /var/www/html/s/maintenance_scripts/') !== false,
		'in a container the command to set one runs inside it', $out);
	unlink($tmp . '/admin_password_not_set');
} else {
	check(false, 'print_admin_login is found in install.sh');
}
// A locked admin account fails the install, and running it again sets the password.
check(substr_count($install_src, 'fail_install_admin_password_not_set "$ADMIN_PW_NOT_SET"') === 2
	&& preg_match('/^fail_install_admin_password_not_set\(\) \{.*?exit 1\n\}/ms', $install_src) === 1,
	'both site installs (container and bare metal) end with exit 1 when no admin password was set');
check(preg_match('/^if \[ "\$DB_EXISTS" = false \]; then\n    apply_admin_password\n(?:#.*\n)*elif admin_account_locked; then\n.*\n    apply_admin_password\nfi$/m', $site_init_src) === 1
	&& strpos($site_init_src, 'rm -f "$ADMIN_PW_MARKER"') !== false
	&& substr_count($site_init_src, 'admin_password_not_set "') === 2,
	'a later run that finds user 1 still locked sets the password, and both ways of failing are recorded');
check(strpos($site_init_src, 'seeded default is still in place') === false && strpos($site_init_src, 'seeded admin password is still in place') === false,
	'a password that was not set is called a locked account, never a default left in place');
// A --new-site-only install removes the site it could not finish, so it names no site to go back to (reviewer2 I4-a).
check(substr_count($install_src, 'if [ -n "${NEW_SITE_CLEANUP_NAME:-}" ]; then') >= 2
	&& strpos($install_src, 'The new site is being removed, as one that did not finish is.') !== false
	&& strpos($install_src, 'The new site is removed at the end of this run.') !== false,
	'a new site that got no admin password is said to be removed, with no command for a site about to be gone');
// The password step alone does not need the seed database or the config template (a container restart).
check(strpos($site_init_src, '[ "$ADMIN_PASSWORD_ONLY" = true ] && continue') !== false,
	'--admin-password-only does not stop on the install-only files');
$secrets_src = (string)file_get_contents(dirname(__DIR__, 3) . '/maintenance_scripts/install_tools/_config_secrets.sh');
check(substr_count($secrets_src, '( umask 077; : > "${tmp}" ) || return 1') === 2,
	'a minted key\'s temporary file is unreadable to others before the key is written (reviewer2 I1-a)');
$site_start_src = (string)file_get_contents(dirname(__DIR__, 3) . '/maintenance_scripts/install_tools/_site_start.sh');
check(strpos($site_start_src, 'config/admin_password_not_set" ]; then') !== false && strpos($site_start_src, '--docker-mode --admin-password-only') !== false,
	'a container whose first boot set no admin password tries again at its next start');
// A bare '|| true' inside the && chain swallowed the failure of every step
// before it, a failed first setup included (12-06 handover rehearsal).
check(preg_match('/\|\| true && \\\\\s*$/m', $site_start_src) === 0,
	'no step of the start chain ends in a bare || true, which would swallow an earlier failure');
$init_at = strpos($site_start_src, '--docker-mode) || \\');
$refuse_at = strpos($site_start_src, 'config/site_init_failed" ]; then');
check($init_at !== false && strpos($site_start_src, ': > "/var/www/html/${SITENAME}/config/site_init_failed"', (int)$init_at) !== false
	&& $refuse_at !== false && $refuse_at < $init_at,
	'a failed first setup is marked, and a start refuses while the mark is there');
$pg_start_at = strpos($site_start_src, 'PG_IMAGE_MAJOR=');
check($refuse_at !== false && $pg_start_at !== false && $refuse_at < $pg_start_at && $refuse_at < strpos($site_start_src, 'pg_ctl" start'),
	'the refusal comes before PostgreSQL is looked at or started, so a refused start starts nothing');
check(strpos($install_src, 'site_engine inspect -f \'{{.State.Status}} {{.State.ExitCode}}\' "$SITENAME"') !== false
	&& strpos($install_src, '"exited "[1-9]*|"restarting "*|"dead "*)') !== false,
	'the Docker install asks the engine whether the container stopped, since its config is the container\'s volume, not the host\'s');
$stopped_case = ($p = strpos($install_src, '"exited "[1-9]*|"restarting "*|"dead "*)')) !== false ? substr($install_src, $p, 900) : '';
check(strpos($stopped_case, 'site_engine stop "$SITENAME"') !== false
	&& strpos($stopped_case, 'site_engine stop') < strpos($stopped_case, 'exit 1')
	&& strpos($stopped_case, 'and has been stopped; the site is not installed.') !== false,
	'a container that stopped during its start is stopped for good, so its restart policy does not loop it, and the install says so');
check(substr_count($site_start_src, 'Run the install again with -y --wipe-data') === 2 && strpos($install_src, 'run the install again with -y --wipe-data') !== false,
	'a refused or failed first setup says the one way back: install again with --wipe-data');
check(preg_match('/exec apache2ctl -D FOREGROUND; fi\n(#[^\n]*\n)*echo "FATAL: \$\{SITENAME\}\'s start stopped: a step above failed[^\n]*\nexit 1\n$/', $site_start_src) === 1,
	'a start whose chain stopped ends by saying so, after the line a good start never returns from');
// umask: what the installer makes is read by www-data (live check 2026-12-19:
// under a caller's umask 077 the password and the plugin bundle failed).
check(preg_match('/^umask 022$/m', $install_src) === 1 && preg_match('/^umask 022$/m', $site_init_src) === 1,
	'install.sh and _site_init.sh set umask 022 themselves');
check(($p = strpos($install_src, '80joinery-retries')) !== false && $p < strpos($install_src, 'apt install -y "${PHP_PACKAGES[@]}"'),
	'apt is told to retry a failed fetch before the packages are installed');
// The StackScript's own closing block, the last thing the deployer reads, says
// the same (live check 2026-11-29: 'Email: claude@joinerytest.com' there under a
// refused address, while the account signs in only as admin).
if (preg_match('/^# The site may have refused the address asked for.*?^fi\n/ms', $handoff_b, $m)) {
	$tmp = harness_scratch_dir('installer_contract_stackscript_login');
	@mkdir($tmp . '/var/www/html/s/config', 0700, true);
	$block = str_replace('/var/www/html/', $tmp . '/var/www/html/', $m[0]);
	file_put_contents($tmp . '/block.sh', "set -euo pipefail\nSITENAME=s\nSITE_HOST=s.example.invalid\nADMIN_EMAIL=a@example.invalid\n" . $block);
	$cred = $tmp . '/var/www/html/s/config/admin_credentials.txt';
	file_put_contents($cred, "Username: admin\nThe address asked for was not set (a@example.invalid: refused); change it on the account's profile.\n");
	$out = (string)shell_exec('bash ' . escapeshellarg($tmp . '/block.sh') . ' 2>&1');
	check(strpos($out, 'Email:') === false && strpos($out, 'Username:   admin') !== false && strpos($out, 'was not set') !== false,
		'the StackScript names admin, not a refused address, as the sign-in', $out);
	unlink($cred);
	$out = (string)shell_exec('bash ' . escapeshellarg($tmp . '/block.sh') . ' 2>&1');
	check(strpos($out, 'Email:      a@example.invalid') !== false, 'and an address the site kept is still named', $out);
} else {
	check(false, 'the StackScript\'s sign-in block is found in linode_stackscript.sh');
}
// A deferred certificate does not send the owner away: the server's address
// signs in now over http, and the domain's https once it works (plain_http_sign_in).
check(strpos($handoff_b, 'sign in only once') === false
	&& strpos($handoff_b, 'SIGN_IN_AT="http://${SERVER_IP}/login, then https://${DOMAIN}/login once it works"') !== false
	&& strpos($handoff_b, 'once https works you will be asked to choose a new one') !== false,
	'with the certificate deferred, the StackScript says to sign in at the server\'s address now');
// A site with no domain is named from the Linode ID; the hostname is still localhost then.
check(strpos($handoff_b, 'SITENAME="joinery$(printf \'%s\' "${LINODE_ID:-}" | tr -cd \'0-9\')"') !== false
	&& strpos($handoff_b, '$(hostname | tr -cd') === false,
	'a StackScript site with no domain is named from the Linode ID, not the hostname');

// fix_permissions.sh sweeps the whole site root — 770 www-data:user1 in
// production, 777 in dev. Without an explicit re-pin the credentials file
// written above would come out readable by the web server user, and on a dev
// install by everyone.
$fix_perms = $site_root . '/maintenance_scripts/install_tools/fix_permissions.sh';
$fix_perms_src = is_file($fix_perms) ? file_get_contents($fix_perms) : '';
check(strpos($fix_perms_src, 'admin_credentials.txt') !== false,
	'the permissions sweep re-pins the credentials file',
	'the blanket chmod would otherwise hand it to the web server user');

// The backup key is re-pinned for the same reason, but it stops at 640 rather
// than 600. Backups run under more than one account here — the web user on the
// scheduled run, the deploy account from a shell — so an owner-only key locks
// every caller but one out of its own backups.
check(strpos($fix_perms_src, 'backup_site_key') !== false,
	'the permissions sweep re-pins the backup key',
	'the dev-mode 777 would otherwise expose every backup this site has made');
check(strpos($fix_perms_src, 'own_one "$SITE_ROOT/config/backup_site_key" 640 www-data:www-data') !== false,
	'the backup key is left group-readable, not owner-only',
	'600 locks the deploy account out of a backup it is running');

// It lives outside public_html on purpose: /utils/<name> is web-routable and
// the router applies no permission check of its own.
check(strpos($reset_tool, '/maintenance_scripts/sysadmin_tools/') !== false,
	'the reset tool is outside the web root');
$reset_src = is_file($reset_tool) ? file_get_contents($reset_tool) : '';
check(strpos($reset_src, "PHP_SAPI !== 'cli'") !== false,
	'the reset tool refuses to run outside the CLI');


section('No view renders a credential literal');

// The homepage of a fresh install used to print the seeded admin password to
// any anonymous visitor. The point of this check is not that one card — it is
// gone — but the next one.
$views_dir = PathHelper::getIncludePath('views');
$offenders = array();
$iterator = tree_walk($views_dir);
foreach ($iterator as $file) {
	if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
		continue;
	}
	$body = file_get_contents($file->getPathname());
	// Literal passwords, not the word "password": a quoted or <code>-wrapped
	// value sitting next to a password label.
	if (preg_match('/(changeme|passw0rd|letmein|admin123)/i', $body)) {
		$offenders[] = str_replace($views_dir . '/', '', $file->getPathname());
	}
}
check(count($offenders) === 0,
	'no view contains a well-known credential literal',
	$offenders ? implode(', ', $offenders) : '');


section('A release cannot be published without its license');

check(is_file($license) && trim((string)file_get_contents($license)) !== '',
	'LICENSE.md exists at the repo root and is not empty', $license);
check($publish_src !== '', 'publish_upgrade.php is readable', $publish);
check(strpos($publish_src, 'Refusing to publish') !== false
	&& strpos($publish_src, 'LICENSE.md is missing or empty') !== false,
	'publish refuses to build without a license');

// The guard has to run before anything is written, or "nothing has been
// written" in its own message is false.
$guard_pos   = strpos($publish_src, 'LICENSE.md is missing or empty');
$version_pos = strpos($publish_src, "PathHelper::getIncludePath('VERSION')");
check($guard_pos !== false && $version_pos !== false && $guard_pos < $version_pos,
	'the license guard runs before the VERSION file is written');

// Placement matters as much as presence. upgrade.php deploys only public_html
// and maintenance_scripts from a staged archive, so a root-level LICENSE.md
// would be installed once and never refreshed — and would still pass a naive
// "is it in the tarball" check.
check(strpos($publish_src, "\$core_temp_dir . '/public_html/LICENSE.md'") !== false,
	'the license is copied into public_html, not the archive root');

// Hold a real archive to the same rule, but only one built by the publisher that
// carries the copy — an archive predating it is expected not to have the file,
// and failing on that would just be reporting history.
$archives = glob(dirname(PathHelper::getRootDir()) . '/static_files/joinery-core-*.tar.gz');
usort($archives, function ($a, $b) { return filemtime($b) - filemtime($a); });
$newest = $archives ? $archives[0] : null;

if ($newest === null) {
	harness_skip('a built core archive carries public_html/LICENSE.md',
		'no core archive on this box — publish once and this check starts running');
} elseif (filemtime($newest) < filemtime($publish)) {
	harness_skip('a built core archive carries public_html/LICENSE.md',
		basename($newest) . ' predates the license copy; the next publish is the first one this applies to');
} else {
	$listing = array();
	exec('tar -tzf ' . escapeshellarg($newest) . ' ./public_html/LICENSE.md 2>&1', $listing, $rc);
	check($rc === 0, 'the newest core archive carries public_html/LICENSE.md',
		basename($newest) . ($rc === 0 ? '' : ' — the copy did not land in the archive'));
}

section('A published install fetches from the release site, and knows it');

// The default is what every stranger following the published one-liner gets.
// It pointed at dev for as long as the one-liner existed, so the audience the
// docs were written for was handed the working tree of a development box.
check(preg_match('/UPGRADE_SERVER="\$\{UPGRADE_SERVER:-https:\/\/getjoinery\.com\}"/', $install_src) === 1,
    'install.sh defaults UPGRADE_SERVER to the release site');
// The one-liner is published in the installation reference; quickstart is the
// StackScript path and points command-line installs there.
check(strpos($installation_md, 'https://getjoinery.com/utils/latest_release') !== false,
    'the published one-liner fetches from the same place');

// Two unconnected knobs until this landed: --upgrade-server chose where the
// installer fetched from, upgrade_source told the finished site where to fetch
// from ever after, and nothing made them agree. A fresh install could come up
// already ahead of the upstream it believed in.
check(strpos($site_init_src, 'upgrade_source') !== false,
    '_site_init.sh records where this install came from');
check(strpos($site_init_src, 'UPGRADE_SOURCE_VALUE="${UPGRADE_SERVER%/}"') !== false,
    'and records the endpoint actually installed from, not a hardcoded one');
// An upgrade records the version it received; so does the install, or a site
// that has not upgraded yet reads as free to mint and cannot pass its release on.
check(preg_match('/INSTALLED_VERSION="\$\(tr -d .\[:space:\]. < "\$SITE_ROOT\/public_html\/VERSION"/', $site_init_src) === 1
        && strpos($site_init_src, "SELECT 'upgrade_received_version', '\${INSTALLED_VERSION}'") !== false,
    'and records the version it installed as the one received');
check(strpos($site_init_src, 'VERSION_LINE="$(cd "$SITE_ROOT" && sha256sum public_html/VERSION') !== false
        && strpos($site_init_src, 'grep -qxF -- "$VERSION_LINE" "$SITE_ROOT/RELEASE_MANIFEST"') !== false,
    'only when the release manifest lists the VERSION file as installed: a source tree, or one keeping an old manifest, wrote its own code');
check(strpos($install_src, 'export UPGRADE_SERVER') !== false,
    'install.sh exports it so _site_init.sh can see it');

// A password the owner chose on the deploy form is not replaced at first
// login; only a generated one is. The distinction is made where the two
// cases part ways, and handed to the reset tool as --chosen, on both calls (B105).
check(strpos($site_init_src, 'RESET_BASE="$RESET_BASE --chosen"') !== false,
    '_site_init.sh passes --chosen to the reset tool for an owner-supplied password');
check(strpos($site_init_src, 'if [ "$ADMIN_PASSWORD_SUPPLIED" = true ] && [ "${JOINERY_ADMIN_PASSWORD_SHOWN:-}" != "1" ]; then') !== false,
    'and only when JOINERY_ADMIN_PASSWORD supplied it and no management node shows it on a page');
// A management node's password is generated there and shown once on the
// buyer's page, which promises a new one is asked for at first sign-in. It
// says so with JOINERY_ADMIN_PASSWORD_SHOWN, which must reach _site_init.sh
// inside a container too (the env file is built from SITE_INIT_ENV_INPUTS).
check(preg_match('/SITE_INIT_ENV_INPUTS=\(\s*[^)]*\bJOINERY_ADMIN_PASSWORD_SHOWN\b/s', $install_src) === 1,
    'install.sh carries JOINERY_ADMIN_PASSWORD_SHOWN to _site_init.sh, Docker included');


section('The OS pin is a stop, not a warning');

// PHP 8.3 paths are hardcoded from server setup down, so continuing on another
// release produced a box that looked installed and was not.
check(strpos($install_src, '--allow-unsupported-os') !== false,
    'there is a documented way past the check',
    'a check with no override gets deleted the first time someone needs past it');
check(preg_match('/Unsupported OS.*?exit 1/s', $install_src) === 1,
    'and without it the run stops');
// One check, one place. `site` presupposes `server` ran and nothing persists
// the override, so a second copy would only fire on a box prepared by other
// means and would demand the flag twice.
check(substr_count($install_src, '--allow-unsupported-os) ALLOW_UNSUPPORTED_OS=1') === 1,
    'the guard lives in exactly one subcommand');


section('An install started without a login has a HOME (B104)');

// A systemd unit, cron or cloud-init leaves HOME unset, and Composer
// then refuses ('The HOME or COMPOSER_HOME environment variable must
// be set'), stopping `server` before Apache or PostgreSQL is installed.
$home_at = strpos($install_src, 'if [ -z "${HOME:-}" ]; then');
$composer_at = strpos($install_src, 'https://getcomposer.org/download/');
check($home_at !== false && strpos($install_src, 'export HOME=', $home_at) !== false,
    'install.sh sets HOME from the running account when it is unset');
check($home_at !== false && $composer_at !== false && $home_at < $composer_at
    && $home_at < strpos($install_src, 'case "$1" in'), 'before any subcommand runs, so Composer and every script it runs have one');

section('A deferred certificate finishes on its own');

// The install no longer aborts when DNS is not ready — but nothing on the node
// ever retried either. That logic lived only in the management node, and this
// path has no management node.
check(strpos($install_src, 'install_ssl_retry_timer') !== false,
    'a deferred certificate installs a retry timer');

// The timer itself is armed by a shared script, because a RESTORE that lands a
// site on a different domain has to arm exactly the same machinery for its new
// name — and two copies of a retry loop that talks to a rate-limited CA is one
// copy too many.
$armer_path = PathHelper::getSiteRoot() . '/maintenance_scripts/sysadmin_tools/arm_ssl_retry.sh';
$armer_src  = is_file($armer_path) ? (string)file_get_contents($armer_path) : '';
check($armer_src !== '', 'the retry timer has one implementation, in arm_ssl_retry.sh', $armer_path);
check(strpos($install_src, 'arm_ssl_retry.sh') !== false,
    'install.sh arms it through that script rather than carrying its own copy');
check(strpos($armer_src, 'joinery-ssl-retry@.timer') !== false,
    'the timer is templated per domain, so a multi-site box gets one each');
check(strpos($armer_src, '--disarm') !== false,
    'it can also stop watching a domain, so a restore that changes the name leaves no orphan timer');

// The probe before certbot is what makes an indefinite retry safe: Let's
// Encrypt counts five failed validations per hostname per hour, and a failed
// reach probe (one HTTP fetch of a nonce) counts for nothing.
$retry_block = '';
if (preg_match('/RETRY_EOF.*?\nRETRY_EOF/s', $armer_src, $m)) {
    $retry_block = $m[0];
}
check($retry_block !== '', 'the retry script is findable');
check($retry_block !== '' && strpos($retry_block, 'name_reaches_here "$DOMAIN"') !== false,
    'it asks whether the name reaches this box before spending a validation attempt');
check($retry_block !== '' && strpos($retry_block, 'dig ') === false,
    'and not whether the name resolves to this box: behind an edge it never does, and HTTP-01 works through the edge',
    'specs/implemented/tls_and_origin_trust.md B8');
check($retry_block !== '' && strpos($retry_block, 'have_real_cert') !== false,
    'it disables itself on a CA-issued certificate, not on any file at the cert path',
    'an operator or an origin-cert flow can place a self-signed cert there, so file-exists is not a finish line');
check($retry_block !== '' && preg_match('/^\s*2\)\s+echo ".*Full \(Strict\).*Set the edge to Full/m', $retry_block) === 1,
    'when the edge is on Strict and refuses the placeholder (526), the journal line says to set it to Full until the first one lands');
check($retry_block !== '' && strpos($retry_block, 'ensure_placeholder_cert "$DOMAIN"') !== false
        && strpos($retry_block, 'ensure_placeholder_cert "$DOMAIN"') < strpos($retry_block, 'name_reaches_here "$DOMAIN"'),
    'each tick mints the site\'s missing placeholder before it probes, so a 525 is never a placeholder no one will make',
    'B110: a container host\'s proxy vhosts are never re-rendered');
check($retry_block !== '' && preg_match('/^\s*3\)\s+echo ".*https hop reached no site here/m', $retry_block) === 1
        && strpos($retry_block, 'render_vhost.sh') === false,
    'when the https hop reaches no site here (525), the journal line says so and names no render_vhost.sh, which a container host does not have');
check($retry_block !== '' && strpos($retry_block, '. "$INSTALL_SH"') !== false,
    'the probe is install.sh\'s own, sourced from beside the setup_ssl.sh that will run, so the timer and the installer cannot disagree');

section('The installer issues for every install (specs/implemented/tls_and_origin_trust.md WP10)');

// The rule is "the name reaches this box", which is what HTTP-01 actually
// requires and is true both direct and through an edge. The old gate — the
// name resolves to this box's own address — was never true behind Cloudflare,
// so every Cloudflare-first install ended with no certificate and a Full
// (Strict) flip took it dark.
$pfn = '';
if (preg_match('/^provision_origin_cert\(\) \{.*?^\}$/ms', $install_src, $m)) { $pfn = $m[0]; }
check($pfn !== '', 'provision_origin_cert is findable');
check($pfn !== '' && strpos($pfn, '"$server_ip4" = "$dns_ip4"') === false && strpos($pfn, '"$server_ip6" = "$dns_ip6"') === false,
    'no HTTP-01 attempt is gated on an IP comparison');
$reach_at = $pfn !== '' ? strpos($pfn, 'name_reaches_here "$domain"') : false;
$issue_at = $pfn !== '' ? strpos($pfn, 'certbot certonly --apache') : false;
check($reach_at !== false && $issue_at !== false && $reach_at < $issue_at,
    'the HTTP-01 line is reached from a branch guarded by name_reaches_here');
check($pfn !== '' && strpos($pfn, 'certnames+=("www.${domain}")') !== false
    && strpos($pfn, 'name_resolves "www.${domain}"') !== false
    && strpos($pfn, 'name_reaches_here "www.${domain}"') !== false,
    'www joins the issue line behind a resolve check and its own reach probe');
$nr = '';
if (preg_match('/^name_resolves\(\) \{.*?^\}$/ms', $install_src, $m)) { $nr = $m[0]; }
check($nr !== '' && strpos($nr, 'getent ahostsv4') !== false && strpos($nr, 'dig') === false,
    'the resolve check reads addresses from getent, so a CNAME target made of hex letters is never taken for one');
check(strpos($install_src, '"$code" = "526"') !== false && strpos($install_src, 'return 3') !== false,
    'the reach probe returns 2 for 526 (Strict refusing the placeholder) and 3 for 525 or no answer (no handshake at all)');
check(strpos($install_src, 'sysadmin_tools/setup_ssl.sh ${domain}"') === false || strpos($install_src, '/var/www/html/*/') === false,
    'the by-hand setup_ssl.sh path is printed resolved, not as a glob');
check($pfn !== '' && strpos($pfn, '--expand') !== false,
    'an existing apex-only lineage can take on www (--expand)');
check($pfn !== '' && strpos($pfn, '$reach" -eq 2') !== false && strpos($pfn, 'Full (Strict)') !== false,
    'the one true limit is named: an edge already on Strict cannot reach an origin with no certificate');
// The word "direct" or "edge" survives only as a log line.
check(preg_match('/^REACH_STATE=""$/m', $install_src) === 1
    && strpos($install_src, 'REACH_STATE="edge"') !== false && strpos($install_src, 'REACH_STATE="direct"') !== false,
    'direct or through an edge is a word for the log, not a gate');

// name_reaches_here itself, against a local server in a temp root: match,
// mismatch, unreachable. JOINERY_REACH_BASE_URL and JOINERY_REACH_DIR replace
// http://<name> and the site's static_files directory, so no DNS is touched.
$reach_fn = '';
$site_fn = '';
if (preg_match('/^REACH_STATE=""\nname_reaches_here\(\) \{.*?^\}$/ms', $install_src, $m)) { $reach_fn = $m[0]; }
if (preg_match('/^site_serving_name\(\) \{.*?^\}$/ms', $install_src, $m)) { $site_fn = $m[0]; }
check($reach_fn !== '' && $site_fn !== '', 'the reach probe and the vhost lookup are findable');
// A folder of this run's own: a run as another user (the /tests/ dashboard
// runs as the web server's) leaves a shared one this run cannot write.
$rr = harness_scratch_dir('reach_probe_' . getmypid() . '_' . bin2hex(random_bytes(3)));
@mkdir($rr . '/served/static_files', 0755, true);
@mkdir($rr . '/elsewhere', 0755, true);
// The system picks the port (0) and the server says which: a port worked out
// here could be held by another program, and a probe that reached it would
// test that program instead. The server counts as ours only when it hands
// back a token file this run wrote.
$token = bin2hex(random_bytes(8));
file_put_contents($rr . '/served/ready-' . $token . '.txt', $token);
$server = proc_open('exec python3 -u -m http.server 0 --bind 127.0.0.1 --directory ' . escapeshellarg($rr . '/served') . ' 2>/dev/null',
    array(1 => array('pipe', 'w')), $pipes);
$port = 0;
$said = '';
$deadline = microtime(true) + 10;
if (is_resource($server)) {
    stream_set_blocking($pipes[1], false);
    while ($port === 0 && microtime(true) < $deadline) {
        $r = array($pipes[1]); $w = null; $x = null;
        if (@stream_select($r, $w, $x, 0, 200000)) {
            $said .= (string)fread($pipes[1], 512);
            if (preg_match('/port (\d+)/', $said, $pm)) { $port = (int)$pm[1]; }
        }
    }
}
$server_up = $port > 0 && @file_get_contents('http://127.0.0.1:' . $port . '/ready-' . $token . '.txt', false,
    stream_context_create(array('http' => array('timeout' => 5)))) === $token;
@unlink($rr . '/served/ready-' . $token . '.txt');
check($server_up, 'a local http server of this run\'s own is listening for the probe', "127.0.0.1:$port");
$probe = function (string $base_url, string $dir) use ($reach_fn, $site_fn, $rr): string {
    $script = $rr . '/probe.sh';
    file_put_contents($script, "print_info() { :; }; print_warning() { :; }; print_step() { :; }\n"
        . "dig() { :; }\n"  // the direct/edge word asks dig; here it must not reach the network
        . $site_fn . "\n" . $reach_fn . "\n"
        . 'export JOINERY_REACH_BASE_URL=' . escapeshellarg($base_url) . ' JOINERY_REACH_DIR=' . escapeshellarg($dir) . "\n"
        . "name_reaches_here example.com; echo \"\$? \$REACH_STATE\"\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null'));
};
if ($server_up) {
    check($probe('http://127.0.0.1:' . $port, $rr . '/served/static_files') === '0 direct',
        'a nonce fetched back through the name is a reach');
    check($probe('http://127.0.0.1:' . $port, $rr . '/elsewhere') === '1 none',
        'a nonce that is not what comes back is not a reach (mismatch)');
    // Port 1 (tcpmux) is never served here, where port + 1 could be.
    check($probe('http://127.0.0.1:1', $rr . '/served/static_files') === '1 none',
        'nothing answering is not a reach (unreachable)');
    check(count(glob($rr . '/served/static_files/reach-*')) === 0 && count(glob($rr . '/elsewhere/reach-*')) === 0,
        'the nonce file is removed whichever way the probe went');
}
if (is_resource($server)) { if (isset($pipes[1]) && is_resource($pipes[1])) { fclose($pipes[1]); } proc_terminate($server, 9); proc_close($server); }
foreach (array('/served/static_files', '/served', '/elsewhere') as $d) { array_map('unlink', glob($rr . $d . '/*') ?: array()); @rmdir($rr . $d); }
array_map('unlink', glob($rr . '/*') ?: array());
@rmdir($rr);

// The closing site check reads the Location header as the site sent it. curl's
// redirect_url resolved a new site's relative "/login" against the probe
// address, and the install ended warning of a redirect to the bare IP
// (site_copy.md B30).
$front_fn = '';
$stays_fn = '';
if (preg_match('/^probe_site_front\(\) \{.*?^\}$/ms', $install_src, $m)) { $front_fn = $m[0]; }
if (preg_match('/^redirect_stays_on_site\(\) \{.*?^\}$/ms', $install_src, $m)) { $stays_fn = $m[0]; }
check($front_fn !== '' && $stays_fn !== '', 'the closing site check and its redirect test are findable');
check(strpos($install_src, '%{redirect_url}') === false,
    'no site check reads curl\'s resolved redirect_url, which names the probe address');
check(substr_count($install_src, 'redirect_stays_on_site; then') === 2,
    'both closing checks (Docker and bare metal) count a redirect that stays on the site as responding');
$fr = harness_scratch_dir('front_probe');
$fport = 19000 + (getmypid() % 1000);
file_put_contents($fr . '/srv.py', "import http.server, sys\n"
    . "class H(http.server.BaseHTTPRequestHandler):\n"
    . "    def do_GET(self):\n"
    . "        loc = {'example.test': '/login', 'away.test': 'http://203.0.113.9/login'}.get(self.headers.get('Host'), '')\n"
    . "        self.send_response(302 if loc else 200)\n"
    . "        if loc: self.send_header('Location', loc)\n"
    . "        self.end_headers()\n"
    . "    def log_message(self, *a): pass\n"
    . "http.server.HTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()\n");
$fserver = proc_open('exec python3 ' . escapeshellarg($fr . '/srv.py') . ' ' . $fport . ' >/dev/null 2>&1', array(), $fpipes);
$fup = false;
for ($i = 0; $i < 30 && !$fup; $i++) {
    usleep(100000);
    $sock = @fsockopen('127.0.0.1', $fport, $errno, $errstr, 0.5);
    if ($sock) { $fup = true; fclose($sock); }
}
check($fup, 'a local http server is listening for the front-page probe', "127.0.0.1:$fport");
$front = function (string $domain) use ($front_fn, $stays_fn, $fr, $fport): string {
    $script = $fr . '/front.sh';
    file_put_contents($script, "set -euo pipefail\n" . $front_fn . "\n" . $stays_fn . "\n"
        . 'DOMAIN_NAME=' . escapeshellarg($domain) . "\n"
        . 'probe_site_front http://127.0.0.1:' . $fport . "\n"
        . "if redirect_stays_on_site; then s=stays; else s=leaves; fi\n"
        . "echo \"\$HTTP_CODE \$LOCATION \$s\"\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null'));
};
if ($fup && $front_fn !== '' && $stays_fn !== '') {
    check($front('example.test') === '302 /login stays',
        'a front page that sends a new visitor to /login is a responding site, reported as /login');
    check($front('away.test') === '302 http://203.0.113.9/login leaves',
        'a redirect to another host is still reported, by the address the site named');
    check($front('plain.test') === '200  leaves', 'a 200 reads as a 200');
}
if (is_resource($fserver)) { proc_terminate($fserver, 9); proc_close($fserver); }
array_map('unlink', glob($fr . '/*') ?: array());
@rmdir($fr);

// The early DNS check's Cloudflare branch tells the owner the one thing that
// matters at the edge, and the post-attempt check is what decides deferral.
check(strpos($install_src, 'note_ssl_deferred_if_missing "$DOMAIN_NAME"') !== false,
    'whether the retry timer is armed follows whether a certificate landed, not what the early DNS check guessed');
check(strpos($install_src, 'Full (Strict) with Origin Certificate') === false,
    'the installer no longer points a Cloudflare owner at an Origin CA certificate');

// The by-hand tools for WP0 and the www re-issue. The demo and orgs
// certificates on the Docker host were once read as vestigial and a
// `certbot delete` was proposed; they are the origin-leg certificates for a
// live serving path. Nothing here deletes.
$sys_dir = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/sysadmin_tools';
foreach (array('issue_origin_cert.sh', 'strict_readiness.sh') as $tool) {
    $src = is_file($sys_dir . '/' . $tool) ? (string)file_get_contents($sys_dir . '/' . $tool) : '';
    check($src !== '', "$tool exists");
    check($src !== '' && strpos($src, 'certbot delete') === false, "$tool never runs certbot delete");
    check($src !== '' && shell_exec('bash -n ' . escapeshellarg($sys_dir . '/' . $tool) . ' 2>&1 && echo ok') === "ok\n", "$tool parses");
}
$issue_src = (string)file_get_contents($sys_dir . '/issue_origin_cert.sh');
check(strpos($issue_src, 'certbot certonly --apache') !== false && strpos($issue_src, '--deploy-hook') !== false,
    'issue_origin_cert.sh issues the way the installer does: certonly with a reload hook, never --apache as installer');
// Every certificate request names its key type. Left out, the key is whatever
// the box's certbot defaults to, and an RSA certificate arrives with no sign.
foreach (array(
    $sys_dir . '/issue_origin_cert.sh',
    dirname($sys_dir) . '/install_tools/install.sh',
    PathHelper::getIncludePath('plugins/mail_apps/provisioning/install_mail_gateway.sh'),
) as $cert_script) {
    $code = preg_replace('/^\s*#.*$/m', '', (string)@file_get_contents($cert_script));
    $requests = substr_count($code, 'certbot certonly');
    check($requests > 0 && $requests === substr_count($code, '--key-type ecdsa'),
        basename($cert_script) . ' asks for an elliptic-curve key on every certificate request (' . $requests . ')');
}
check(strpos($issue_src, 'EXPAND=(--expand)') !== false && strpos($issue_src, '-d "/etc/letsencrypt/live/${DOMAIN}"') !== false,
    'and passes --expand only when the lineage already exists');
check(strpos($issue_src, 'name_reaches_here "$DOMAIN"') !== false && strpos($issue_src, 'name_reaches_here "www.${DOMAIN}"') !== false,
    'and probes reach for the apex and www before spending anything');
check(strpos($issue_src, '-servername "$n"') !== false, 'and verifies at the origin with SNI per name');
$ready_src = (string)file_get_contents($sys_dir . '/strict_readiness.sh');
check(strpos($ready_src, 'certbot') === false, 'strict_readiness.sh is read-only: it never runs certbot at all');
check(strpos($ready_src, 'origin="${spec#*=}"') !== false, 'and takes the origin address per name rather than guessing it');

section('A site answers TLS from the first minute (specs/implemented/tls_and_origin_trust.md WP12)');

// An edge redirects the HTTP-01 challenge to https, and a box with no
// certificate file has no :443 listener, so the edge's https hop fails 525 in
// Full mode too and the first certificate can never arrive (B10). The vhost
// reads the Let's Encrypt lineage when one exists and a self-signed
// placeholder otherwise, chosen by a per-site Define; the :80 -> https
// redirect stays guarded on the Let's Encrypt path alone.
$tools_dir   = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools';
$history_dir = $tools_dir . '/vhost_history';
$render_src  = (string)file_get_contents($tools_dir . '/render_vhost.sh');
$issue_src   = (string)file_get_contents(dirname(PathHelper::getRootDir()) . '/maintenance_scripts/sysadmin_tools/issue_origin_cert.sh');
$ph_src = (string)file_get_contents($tools_dir . '/_placeholder_cert.sh');
check($ph_src !== '' && strpos($ph_src, 'mint_placeholder_cert()') !== false, 'the placeholder helper exists');
check(strpos($install_src, '. "${SCRIPT_DIR:-${BASH_SOURCE%/*}}/_placeholder_cert.sh"') !== false
    && strpos($render_src, '. "${SCRIPT_DIR}/_placeholder_cert.sh"') !== false,
    'install.sh and render_vhost.sh source the one helper');
$wuv = '';
if (preg_match('/^write_universal_vhost\(\) \{.*?^\}$/ms', $install_src, $m)) { $wuv = $m[0]; }
check($wuv !== '' && strpos($wuv, 'mint_placeholder_cert "$domain"') !== false,
    'write_universal_vhost mints the placeholder in both modes, before the site is enabled');
check(strpos($render_src, 'mint_placeholder_cert "${DOMAIN}"') !== false, 'and render_vhost.sh mints it on every converge');
check(strpos($issue_src, 'placeholder') === false || strpos($issue_src, 'mint_placeholder_cert') === false,
    'issue_origin_cert.sh never touches the placeholder');
foreach (array('default_virtualhost.conf', 'default_proxy_vhost.conf') as $tpl) {
    $t = (string)file_get_contents($tools_dir . '/' . $tpl);
    check(substr_count($t, 'Define JOINERY_CERT_DIR_{{SITE_NAME}}') === 2
        && strpos($t, '<IfFile ${JOINERY_CERT_DIR_{{SITE_NAME}}}/fullchain.pem>') !== false
        && strpos($t, 'SSLCertificateFile ${JOINERY_CERT_DIR_{{SITE_NAME}}}/fullchain.pem') !== false,
        "$tpl chooses the certificate directory by a per-site Define and guards :443 on it");
    check(strpos($t, "Define JOINERY_CERT_DIR_{{SITE_NAME}} /etc/ssl/joinery/{{DOMAIN_NAME}}\n<IfFile /etc/letsencrypt/live/{{DOMAIN_NAME}}/fullchain.pem>\nDefine JOINERY_CERT_DIR_{{SITE_NAME}} /etc/letsencrypt/live/{{DOMAIN_NAME}}") !== false,
        "$tpl defines the placeholder first and the Let's Encrypt lineage over it, so the variable is never undefined");
}
check(is_file($history_dir . '/default_virtualhost-2.05.conf'), 'vhost_history carries 2.05 so boxes rendered from it adopt');

// B11: a TLS connection whose SNI is www.<domain> matches no :443 vhost when
// only the apex has one, and Apache hands it to the FIRST :443 vhost on the
// address — on a shared host, another site's certificate and content. So www
// has its own :443 host under the same guard, on the same certificate,
// answering only with a 308 to the apex.
// 2.10 (specs/slow_request_diagnosis_words.md WP1, WP3): each request's
// duration in the access log, with the user agent still the last field for
// fail2ban's apache-badbots; the web tier's status pages answered over
// loopback only and kept out of the route rewrite; 2.09 kept for adoption.
$t210 = (string)file_get_contents($tools_dir . '/default_virtualhost.conf');
check(strpos($t210, "\nLogFormat \"\\t%a %l %u %t \\\"%r\\\" %>s %O %D \\\"%{Referer}i\\\" \\\"%{User-Agent}i\\\"\" joinery_marked\n") !== false,
    'joinery_marked is combined with %D after the byte count, behind the writer\'s tab: the user agent stays last');
check(preg_match_all('#logs/access\.log" joinery_marked$#m', $t210) === 3 && strpos($t210, 'access.log combined') === false,
    'every access log the template writes uses joinery_marked');
// What they answer, in a real Apache: tests/integration/forwarded_address_gate.sh.
$loopback_both = 'Require ip 127\.0\.0\.1 ::1\s*Require expr "%\{CONN_REMOTE_ADDR\} in \{\'127\.0\.0\.1\', \'::1\'\}"\s*';
check(preg_match_all('/<IfModule authz_host_module>\s*<Location \/fpm-status>\s*SetHandler "proxy:unix:\/run\/php\/joinery-fpm-status\.sock\|fcgi:\/\/joinery-fpm-status"\s*'
	. '<RequireAll>\s*' . $loopback_both . 'Require expr "%\{QUERY_STRING\} == \'json\'"\s*<\/RequireAll>\s*<\/Location>\s*'
	. '<Location \/server-status>\s*<RequireAll>\s*' . $loopback_both . '<\/RequireAll>\s*<\/Location>\s*<\/IfModule>/', $t210) === 2,
    'both status pages on the main site\'s two hosts, loopback only by the connection and by the visitor, and only where that can be said');
check(substr_count($t210, "\nExtendedStatus Off\n") === 1, 'and Apache keeps nothing of the requests it counts');
// Require local also lets in the server's own public address, where the site's
// own fetches (the AI chat's web tool) come from.
check(preg_match('/^\s*Require local/m', $t210) === 0, 'and no page is held by Require local');
check(strpos($t210, 'RewriteCond %{REQUEST_URI} !^/(server-status|fpm-status)$') !== false,
    'the status pages are kept out of the route rewrite');
check(is_file($history_dir . '/default_virtualhost-2.09.conf'), 'vhost_history carries 2.09');

// 2.11: the main site's two hosts keep %2F in a path (the document editor's
// /cool/<document address>/insertfile was answered 404 by Apache). Per host:
// a server-level AllowEncodedSlashes does not reach a VirtualHost. The office
// editor's /cool proxy passes the path on as sent (nocanon).
check(preg_match_all('/^\s*ServerName \{\{DOMAIN_NAME\}\}\s*\n(?:\s*\S.*\n){0,4}?\s*AllowEncodedSlashes NoDecode\s*$/m', $t210) === 2,
    'AllowEncodedSlashes NoDecode on the main site\'s two hosts');
check(substr_count($t210, "\n        AllowEncodedSlashes NoDecode\n") === 2, 'and nowhere else');
check(is_file($history_dir . '/default_virtualhost-2.10.conf'), 'vhost_history carries 2.10');
// 2.12: every /static_files/uploads/ address redirects to /uploads/, found on
// disk or not. Apache handed a file it found there over itself, with none of
// the site's headers, so a public SVG or XML upload ran script on the site's
// own origin.
check(strpos($t210, 'RewriteCond %{REQUEST_FILENAME} !-f') === false,
    'no uploads redirect waits for the file to be missing: Apache never serves an upload itself');
check(substr_count($t210, 'RewriteCond %{REQUEST_URI} ^/static_files/uploads/') === 4
    && substr_count($t210, 'RewriteRule ^uploads/(.*)$') === 4, 'both uploads redirects on both hosts');
check(is_file($history_dir . '/default_virtualhost-2.11.conf'), 'vhost_history carries 2.11');
// 2.13: Apache adds no trailing slash to a folder's address. Its redirect ran
// after the route rewrite and showed the rewrite's query string
// (/plugins/mailbox/admin -> /plugins/mailbox/admin/?__route=...).
check(preg_match_all('/<Directory \/var\/www\/html\/\{\{SITE_NAME\}\}(?:_test)?\/public_html>(?:(?!<\/Directory>).)*?\n\s*DirectorySlash Off\n/s', $t210) === 2,
    'DirectorySlash Off in both public_html blocks');
check(is_file($history_dir . '/default_virtualhost-2.12.conf'), 'vhost_history carries 2.12');
check(is_file($history_dir . '/default_virtualhost-2.13.conf'), 'vhost_history carries 2.13');
check(is_file($history_dir . '/default_virtualhost-2.14.conf'), 'vhost_history carries 2.14');
check(is_file($history_dir . '/default_virtualhost-2.15.conf'), 'vhost_history carries 2.15');
check(is_file($history_dir . '/default_virtualhost-2.16.conf'), 'vhost_history carries 2.16');
check(is_file($history_dir . '/default_virtualhost-2.17.conf'), 'vhost_history carries 2.17');
$oe = (string)file_get_contents(getenv('OFFICE_EDITOR_INSTALLER') ?: PathHelper::getIncludePath('plugins/office_editor/provisioning/install_office_editor.sh'));
check(strpos($oe, "ProxyPass http://127.0.0.1:9980/cool upgrade=websocket retry=0 disablereuse=On nocanon\n") !== false,
    'the office editor proxies /cool with nocanon');
// /cool admits only what the editor's page sends, on the request line as
// sent: nocanon hands the editor that line, so a deny list matched against
// Apache's tidied path was passed by /cool/getMetrics/../x and by a 0x
// hex-encoded first segment (reviewer2 B1, B2).
// A refusal leaves no "client denied" line: fail2ban counts those in the error
// log, and a page asking for a form not listed would lock its member out.
check(strpos($oe, 'getMetrics|adminws') === false && strpos($oe, 'getmetrics|adminws') === false,
    'no deny list of editor endpoints is left beside the allow list');
$cool = preg_match('#<Location /cool>(.*?)</Location>#s', $oe, $m) ? $m[1] : '';
$cool_rule = preg_match('~^    <If "%\{THE_REQUEST\} \!\~ m#(.*)#">\n        Redirect 403 "/"\n    </If>$~m', $cool, $rm) ? $rm[1] : '';
check($cool_rule !== '', 'the allow list sits inside the /cool proxy block, as an <If> that refuses with Redirect');
check(preg_match('/^\s*(Require|Deny) /m', $cool) === 0, 'and nothing in that block refuses with a "client denied" line in the error log');
check(preg_match('/^\s*Rewrite/m', $cool) === 0, 'nor with a rewrite rule, which a later section with its own rewrite rules would drop');
// The rule itself, run against request lines the editor's page really sends
// and ones it must refuse. Apache's ap_expr regex is PCRE, as preg is.
// A slide's video or sound is let through only from editor 26.04.6.3 on: asked
// of the installer's own function, for versions on both sides of it.
preg_match('/^media_form\(\) \{.*?^\}$/ms', $oe, $media_fn);
$media_form = function ($version) use ($media_fn) {
    exec('bash -c ' . escapeshellarg('set -euo pipefail; ' . ($media_fn[0] ?? 'false') . "\n" . 'echo "[$(media_form "$1")]"') . ' x ' . escapeshellarg($version) . ' 2>&1', $said, $rc);
    return $rc === 0 ? trim(implode('', $said), '[]') : 'exit ' . $rc . ': ' . implode(' ', $said);
};
foreach (array('' => '', '26.04.5.2-1' => '', '26.04.5.3-1' => '', '26.04.6.2-1' => '', '26.04.6.3-1' => '|media', '26.04.7.1-1' => '|media', '26.10.1.1-1' => '|media') as $version => $want) {
    $got = $media_form((string)$version);
    check($got === $want, 'editor ' . ($version === '' ? 'of no known version' : $version) . ($want === '' ? ': media stays closed' : ': media is let through'), $got);
}
check(substr_count($cool_rule, '${MEDIA_FORM}') === 1 && strpos($oe, 'MEDIA_FORM="$(media_form "$(dpkg-query -W -f=\'${Version}\' coolwsd 2>/dev/null)")"') > strpos($oe, "\n    take_newer_version\n"),
    'the rule takes its media form from the version installed, read after the update');
if ($cool_rule !== '') {
    $cool_rule_old = '#' . str_replace('${MEDIA_FORM}', '', $cool_rule) . '#';
    $cool_rule = '#' . str_replace('${MEDIA_FORM}', '|media', $cool_rule) . '#';
    $doc = 'http%3A%2F%2F127.0.0.1%3A9981%2Foffice_editor%2Fwopi%2Ffiles%2F42';
    $clip = 'WOPISrc=' . $doc . '&ServerId=abc123&ViewId=1&Tag=deadbeef';
    $admit = array(
        'GET /cool/ws?WOPISrc=' . $doc . '&compat=/ws HTTP/1.1',
        'POST /cool/clipboard?' . $clip . ' HTTP/1.1',
        'GET /cool/clipboard?' . $clip . ' HTTP/1.1',
        // a paste reading back what was copied (Clipboard.js getMetaURL() + MimeType)
        'GET /cool/clipboard?' . $clip . '&MimeType=text/html,text/plain;charset=utf-8 HTTP/1.1',
        // a video or sound in a slide
        'GET /cool/media?' . $clip . '&MediaKey=8C638FF5959AA7AA75E461FF704A570E HTTP/1.1',
        'POST /cool/' . $doc . '/insertfile?WOPISrc=' . $doc . ' HTTP/1.1',
        'GET /cool/' . $doc . '/download/abc_1.pdf?WOPISrc=' . $doc . ' HTTP/1.1',
    );
    $refuse = array(
        'GET /cool/ws?/getMetrics HTTP/1.1',
        'GET /cool/clipboard?/getMetrics HTTP/1.1',
        'GET /cool/clipboard?' . $clip . '&MimeType=text/html/getMetrics HTTP/1.1',
        'GET /cool/clipboard?a=1/getMetrics&MimeType=text/html,text/plain;charset=utf-8 HTTP/1.1',
        'POST /cool/ws?/convert-to/pdf HTTP/1.1',
        'GET /cool/media?/getMetrics HTTP/1.1',
        'GET /cool/media/../getMetrics HTTP/1.1',
        'GET /cool/mediax?' . $clip . ' HTTP/1.1',
        // captions: the page asks for mediavtt, the editor answers only mediaVTT
        'GET /cool/mediavtt?' . $clip . '&MediaKey=8C638FF5959AA7AA75E461FF704A570E HTTP/1.1',
        'GET /cool/getMetrics/../x HTTP/1.1',
        'GET /cool/0x6765744d657472696373/ HTTP/1.1',
    );
    foreach ($admit as $line) {
        check(preg_match($cool_rule, $line) === 1, '/cool admits: ' . substr($line, 0, 90));
        $clip_line = strpos($line, '/cool/media?') !== false;
        check(preg_match($cool_rule_old, $line) === ($clip_line ? 0 : 1), 'before 26.04.6.3 it ' . ($clip_line ? 'refuses: ' : 'admits: ') . substr($line, 0, 90));
    }
    foreach ($refuse as $line) {
        check(preg_match($cool_rule, $line) === 0, '/cool refuses: ' . $line);
    }
}

foreach (array('default_virtualhost.conf' => '2.18', 'default_proxy_vhost.conf' => '1.08') as $tpl => $ver) {
    $t = (string)file_get_contents($tools_dir . '/' . $tpl);
    check(strpos($t, '#Version ' . $ver) === 0, "$tpl is $ver");
    preg_match_all('/<VirtualHost [^>]*:443>(.*?)<\/VirtualHost>/s', $t, $hosts);
    $www_hosts = array_values(array_filter($hosts[1], function ($b) { return preg_match('/^\s*ServerName www\.\{\{DOMAIN_NAME\}\}\s*$/m', $b) === 1; }));
    $apex_hosts = array_values(array_filter($hosts[1], function ($b) { return preg_match('/^\s*ServerName \{\{DOMAIN_NAME\}\}\s*$/m', $b) === 1; }));
    check(count($www_hosts) === 1 && count($apex_hosts) === 1, "$tpl has exactly one :443 host for www and one for the apex", count($www_hosts) . '/' . count($apex_hosts));
    $w = $www_hosts[0] ?? '';
    $a = $apex_hosts[0] ?? '';
    check(strpos($w, 'SSLCertificateFile ${JOINERY_CERT_DIR_{{SITE_NAME}}}/fullchain.pem') !== false
        && strpos($w, 'SSLCertificateKeyFile ${JOINERY_CERT_DIR_{{SITE_NAME}}}/privkey.pem') !== false,
        "$tpl www :443 carries the same certificate paths as the apex");
    // Both templates state one TLS policy, on the apex and on www (B608).
    foreach (array('SSLProtocol', 'SSLCipherSuite', 'SSLHonorCipherOrder', 'SSLSessionTickets') as $directive) {
        preg_match('/^\s*' . $directive . ' .*$/m', $a, $am); preg_match('/^\s*' . $directive . ' .*$/m', $w, $wm);
        preg_match('/^\s*' . $directive . ' .*$/m', (string)file_get_contents($tools_dir . '/default_virtualhost.conf'), $stated);
        check(trim($am[0] ?? '') !== '' && trim($am[0]) === trim($stated[0] ?? ''), "$tpl states the one $directive", trim($am[0] ?? '(none)'));
        check(trim($am[0] ?? '') === trim($wm[0] ?? ''), "$tpl www :443 states the same $directive as the apex", trim($am[0] ?? '(none)') . ' vs ' . trim($wm[0] ?? '(none)'));
    }
    check(preg_match('/^\s*Redirect 308 \/ https:\/\/\{\{DOMAIN_NAME\}\}\/\s*$/m', $w) === 1, "$tpl www :443 answers only with a 308 to the apex, path preserved");
    check(strpos($w, 'ProxyPass') === false && strpos($w, 'DocumentRoot') === false, "$tpl www :443 serves nothing of its own");
    check(strpos($t, 'ServerAlias') === false, "$tpl uses no ServerAlias: the redirect stays a vhost, not a rewrite inside the site's block");
    // Inside the certificate guard: the www host sits after the guard opens and before it closes.
    $guard_at = strpos($t, '<IfFile ${JOINERY_CERT_DIR_{{SITE_NAME}}}/fullchain.pem>');
    $www_at   = strpos($t, 'ServerName www.{{DOMAIN_NAME}}' . "
", $guard_at !== false ? $guard_at : 0);
    $close_at = $guard_at !== false ? strpos($t, '</IfFile>', $guard_at) : false;
    // The guard's own </IfFile> is the first one after the apex :443 block; www must precede it.
    $apex_close = $guard_at !== false ? strpos($t, '</VirtualHost>', $guard_at) : false;
    $guard_close = $apex_close !== false ? strpos($t, '</IfFile>', $apex_close) : false;
    check($guard_at !== false && $www_at !== false && $guard_close !== false && $www_at > $guard_at && $www_at < $guard_close,
        "$tpl www :443 sits inside the certificate guard");
}
check(is_file($history_dir . '/default_virtualhost-2.06.conf'), 'vhost_history carries 2.06');
check(is_file($history_dir . '/default_virtualhost-2.08.conf'), 'vhost_history carries 2.08');

// B45: Apache reads a CONNECT's target as host:port, so the route rewrite never
// saw /serve.php and ran until Apache gave up with a 500. Each site directory
// answers CONNECT with 405 before that rewrite.
$t = (string)file_get_contents($tools_dir . '/default_virtualhost.conf');
preg_match_all('/<Directory \/var\/www\/html\/\{\{SITE_NAME\}\}(?:_test)?\/public_html>(.*?)<\/Directory>/s', $t, $site_dirs);
$refusing = array_filter($site_dirs[1], function ($b) {
    $refuse = strpos($b, "RewriteCond %{REQUEST_METHOD} =CONNECT\n    RewriteRule ^ - [R=405,L]");
    $route = strpos($b, 'RewriteRule ^(.*)$ serve.php?__route=$1 [QSA,L,B]');
    return $refuse !== false && $route !== false && $refuse < $route;
});
check(count($site_dirs[1]) === 2 && count($refusing) === 2, 'both site directories answer CONNECT with 405 before the route rewrite', count($refusing) . ' of ' . count($site_dirs[1]));

// Executed: the helper mints, and both rendered templates parse under Apache
// in all three states with the certificate directory each state calls for.
$vt = harness_scratch_dir('vhost_tls');
foreach (array('le/live/example.test', 'ph', 'site/public_html', 'site/static_files', 'site/logs', 'site_test/public_html', 'site_test/logs', 'logs') as $d) { @mkdir($vt . '/' . $d, 0755, true); }
$le_live = $vt . '/le/live/example.test';
$mint = function (string $le_dir) use ($vt, $tools_dir): string {
    return trim((string)shell_exec('JOINERY_PLACEHOLDER_ROOT=' . escapeshellarg($vt . '/ph') . ' JOINERY_LETSENCRYPT_DIR=' . escapeshellarg($le_dir)
        . ' bash -c ' . escapeshellarg('. ' . $tools_dir . '/_placeholder_cert.sh; mint_placeholder_cert example.test') . ' 2>&1'));
};
$out = $mint($vt . '/no-le');
check(strpos($out, 'minted a self-signed certificate for example.test and www.example.test') !== false, 'the helper mints when neither file exists', $out);
check(is_file($vt . '/ph/example.test/fullchain.pem') && is_file($vt . '/ph/example.test/privkey.pem'), 'at <root>/<domain>/{fullchain,privkey}.pem');
check((fileperms($vt . '/ph/example.test/privkey.pem') & 0777) === 0600, 'the key is 0600');
$x = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($vt . '/ph/example.test/fullchain.pem') . ' -noout -ext subjectAltName -subject -issuer -enddate 2>/dev/null'));
check(strpos($x, 'DNS:example.test') !== false && strpos($x, 'DNS:www.example.test') !== false, 'it names the apex and www', $x);
preg_match('/subject=(.*)/', $x, $sub); preg_match('/issuer=(.*)/', $x, $iss);
check(isset($sub[1], $iss[1]) && $sub[1] === $iss[1], 'and is self-signed, which is what the retry timer refuses to count as done');
preg_match('/notAfter=(.*)/', $x, $na);
check(isset($na[1]) && strtotime($na[1]) > time() + 9 * 365 * 86400, 'and lives ten years');
$ext = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($vt . '/ph/example.test/fullchain.pem') . ' -noout -ext basicConstraints,extendedKeyUsage 2>/dev/null'));
check(strpos($ext, 'CA:FALSE') !== false && strpos($ext, 'TLS Web Server Authentication') !== false,
    'and is a leaf for serving TLS, not a CA (Apache logs AH01906 for a CA)', $ext);
check($mint($vt . '/no-le') === '', 'a second run is silent and changes nothing');
// One minted as a CA (before _placeholder_cert.sh 1.1) is minted again as a leaf.
shell_exec('openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 -subj /CN=example.test'
    . ' -keyout ' . escapeshellarg($vt . '/ph/example.test/privkey.pem') . ' -out ' . escapeshellarg($vt . '/ph/example.test/fullchain.pem') . ' 2>/dev/null');
$was = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($vt . '/ph/example.test/fullchain.pem') . ' -noout -ext basicConstraints 2>/dev/null'));
$out = $mint($vt . '/no-le');
$now = trim((string)shell_exec('openssl x509 -in ' . escapeshellarg($vt . '/ph/example.test/fullchain.pem') . ' -noout -ext basicConstraints 2>/dev/null'));
check(strpos($was, 'CA:TRUE') !== false && strpos($out, 'minted') !== false && strpos($now, 'CA:FALSE') !== false,
    'a placeholder minted as a CA is minted again as a leaf', $was . ' -> ' . $now);
copy($vt . '/ph/example.test/fullchain.pem', $le_live . '/fullchain.pem');
unlink($vt . '/ph/example.test/fullchain.pem');
check($mint($vt . '/le') === '' && !is_file($vt . '/ph/example.test/fullchain.pem'), 'with a Let\'s Encrypt lineage present nothing is minted');
unlink($le_live . '/fullchain.pem');
$mint($vt . '/no-le');

$apache = trim((string)shell_exec('command -v apache2 2>/dev/null'));
$mods = '';
foreach (array('mpm_event', 'authz_core', 'ssl', 'rewrite', 'headers', 'proxy', 'proxy_http', 'alias', 'dir', 'setenvif', 'mime', 'info') as $mname) {
    $mods .= "LoadModule {$mname}_module /usr/lib/apache2/modules/mod_{$mname}.so\n";
}
file_put_contents($vt . '/main.conf', "ServerRoot \"{$vt}\"\nServerName localhost\nPidFile logs/pid\nErrorLog logs/error.log\n{$mods}Listen 18080\nListen 18443\n");
$render_tpl = function (string $tpl) use ($vt, $tools_dir): string {
    $text = (string)file_get_contents($tools_dir . '/' . $tpl);
    // The site path first: the scratch root lives under /var/www/html itself,
    // and str_replace applies its pairs in order over the whole string.
    $text = str_replace('/var/www/html/', $vt . '/', $text);
    return str_replace(
        array('{{DOMAIN_NAME}}', '{{SITE_NAME}}', '{{SERVER_IP}}', '{{PORT}}', '/etc/letsencrypt/live', '/etc/ssl/joinery'),
        array('example.test', 'site', '*', '8081', $vt . '/le/live', $vt . '/ph'), $text);
};
// With DUMP_* flags Apache prints the dump in place of "Syntax OK", so the
// parse verdict is the exit code, appended as a last line.
$dump = function (string $conf) use ($vt, $apache): string {
    return (string)shell_exec(escapeshellarg($apache) . ' -t -f ' . escapeshellarg($vt . '/main.conf')
        . ' -C ' . escapeshellarg('Include ' . $conf) . ' -D DUMP_CONFIG -D DUMP_VHOSTS 2>&1; echo "RC=$?"');
};
if ($apache !== '' && is_file('/usr/lib/apache2/modules/mod_info.so')) {
    foreach (array('default_virtualhost.conf', 'default_proxy_vhost.conf') as $tpl) {
        $conf = $vt . '/' . $tpl;
        file_put_contents($conf, $render_tpl($tpl));
        // Placeholder only (the state right after install behind an edge).
        $d = $dump($conf);
        check(substr(trim($d), -4) === 'RC=0' && strpos($d, 'Syntax error') === false, "$tpl parses with the placeholder only", implode(' | ', array_slice(preg_split('/\R/', trim($d)), -4)));
        check(strpos($d, 'SSLCertificateFile ' . $vt . '/ph/example.test/fullchain.pem') !== false, "$tpl :443 carries the placeholder paths");
        check(strpos($d, 'RewriteRule ^ https://%{SERVER_NAME}') === false, "$tpl :80 has no https redirect on the placeholder");
        check(preg_match('/port 443 namevhost www\.example\.test/', $d) === 1, "$tpl lists www.example.test on port 443 with the placeholder (B11)");
        // Both: the real certificate wins.
        copy($vt . '/ph/example.test/fullchain.pem', $le_live . '/fullchain.pem');
        copy($vt . '/ph/example.test/privkey.pem', $le_live . '/privkey.pem');
        $d = $dump($conf);
        check(strpos($d, 'SSLCertificateFile ' . $le_live . '/fullchain.pem') !== false, "$tpl :443 carries the Let's Encrypt paths once the lineage exists");
        check(strpos($d, 'RewriteRule ^ https://%{SERVER_NAME}') !== false, "$tpl :80 redirects to https once the lineage exists");
        check(preg_match('/port 443 namevhost www\.example\.test/', $d) === 1, "$tpl lists www.example.test on port 443 with the lineage (B11)");
        unlink($le_live . '/fullchain.pem'); unlink($le_live . '/privkey.pem');
        // Neither: no :443 host, no parse error, the site answers on :80.
        rename($vt . '/ph/example.test/fullchain.pem', $vt . '/ph/away.pem');
        $d = $dump($conf);
        check(substr(trim($d), -4) === 'RC=0' && strpos($d, ':443') === false && strpos($d, ':80') !== false,
            "$tpl with neither file has no :443 host and still answers on :80", implode(' | ', array_slice(preg_split('/\R/', trim($d)), -4)));
        rename($vt . '/ph/away.pem', $vt . '/ph/example.test/fullchain.pem');
    }
} else {
    check(true, 'apache2 with mod_info is not on this box; the rendered-state pins were not executed');
}
shell_exec('rm -rf ' . escapeshellarg($vt));

// WP5: renewal on a new node does not depend on a default we did not set.
check(strpos($install_src, 'systemctl enable --now certbot.timer') !== false
    && strpos($install_src, '/etc/cron.d/certbot') !== false,
    'the server step asserts certbot.timer, or the cron.d file where there is no systemd');


section('An upgrade proves the code it just installed');

// A publish captures whatever was on the publisher's disk at that moment.
// Nothing between there and a node reads a line of it; this is the first thing
// that does.
check(strpos($upgrade_src, "'/tests/run.php'") !== false
    || strpos($upgrade_src, '/tests/run.php') !== false,
    'upgrade.php runs the test suite after the swap');

// The tier matters more than it looks. `safe` is the development gate and its
// tests are entitled to assert things about a checkout — the full first-party
// plugin set, the components manifest, the maintenance_scripts layout. A
// deployed node has none of that, so pointing safe at one fails eleven suites
// for reasons that say nothing about the release, and rolls back every upgrade
// in the fleet. That happened once, on getjoinery, which is why this is pinned.
check(strpos($upgrade_src, "' deploy 2>&1'") !== false,
    'it runs the deploy tier',
    'safe asserts the shape of a repository and a node is not one');
check(strpos($upgrade_src, "' safe 2>&1'") === false,
    'and not the safe tier');
check(strpos($upgrade_src, "' db 2>&1'") === false,
    'and not db, which is minutes long and writes to a database');

// Whatever the deploy tier holds must be runnable on a node. A test that needs
// a checkout is the exact failure above, reintroduced.
$deploy_dir = PathHelper::getIncludePath('tests/deploy');
$deploy_tests = is_dir($deploy_dir) ? glob($deploy_dir . '/*_test.php') : array();
check(count($deploy_tests) > 0, 'the deploy tier has tests in it', $deploy_dir);
$mistiered = array();
foreach ($deploy_tests as $deploy_test) {
    $head = (string)file_get_contents($deploy_test, false, null, 0, 2048);
    if (!preg_match('/^\s*\*\s*tier:\s*deploy\s*$/m', $head)) {
        $mistiered[] = basename($deploy_test);
    }
}
check(empty($mistiered), 'every test in tests/deploy declares tier: deploy',
    $mistiered ? implode(', ', $mistiered) : '');
check(preg_match('/failed its own tests.*?performRollback/s', $upgrade_src) === 1,
    'a failure rolls back to public_html_last');
check(strpos($upgrade_src, 'The database was NOT rolled back') !== false,
    'and says plainly that the schema did not come back with it',
    'migrations run before the tests, so this is a recovery rather than a clean undo');


section('The platform runs on one clock');

// Every stored time is UTC and display conversion is per user, so a web request
// and a scheduled task on the same box have to agree. They did not: the sed
// touched only the Apache ini, leaving CLI and Docker on UTC and web requests
// on New York.
check(strpos($install_src, 'date.timezone = UTC') !== false,
    'install.sh sets php.ini to UTC');
check(strpos($install_src, 'America\\/New_York') === false,
    'and no longer writes a local zone into php.ini');

// The seeded user's own display timezone is a different question and stays put.
$install_sql = PathHelper::getIncludePath('utils/create_install_sql.php');
$install_sql_src = is_file($install_sql) ? file_get_contents($install_sql) : '';
check(strpos($install_sql_src, 'America/New_York') !== false,
    'the seeded account still displays in America/New_York',
    'platform timezone and a user\'s display timezone are separate; only the first changed');


section('The settings a fresh database is checked for are core settings');

// _site_init.sh fails the install when a CRITICAL_SETTINGS name is missing from
// a fresh stg_settings, which is seeded from core settings.json alone. A name a
// plugin declares (blog_active, once the blog became a plugin) fails every
// fresh install.
$core_setting_names = array();
$core_settings_json = json_decode((string)file_get_contents(PathHelper::getIncludePath('settings.json')), true);
foreach ((array)($core_settings_json['settings'] ?? array()) as $declaration) {
	if (is_array($declaration) && isset($declaration['name'])) {
		$core_setting_names[(string)$declaration['name']] = true;
	}
}
$critical = preg_match('/^\s*CRITICAL_SETTINGS="([^"]*)"/m', $site_init_src, $cm) ? preg_split('/\s+/', trim($cm[1]), -1, PREG_SPLIT_NO_EMPTY) : array();
check($critical !== array(), '_site_init.sh names the settings a fresh database must hold');
foreach ($critical as $name) {
	check(isset($core_setting_names[$name]), "critical setting '$name' is declared in core settings.json",
		'a plugin\'s setting is not seeded on a fresh site, so the install would fail');
}

section('A fresh site installs the product, not the bare platform');

$bundles_path = PathHelper::getIncludePath('install_bundles.json');
check(is_file($bundles_path), 'install_bundles.json exists at the public_html root', $bundles_path);

$bundles = is_file($bundles_path) ? json_decode((string)file_get_contents($bundles_path), true) : null;
check(is_array($bundles), 'and is valid JSON');

$declared = [];
foreach ((array)$bundles as $name => $definition) {
    if (strpos((string)$name, '_') === 0 || !is_array($definition)) {
        continue;
    }
    $declared[$name] = $definition;
}
check(isset($declared['personal']), 'the default bundle is defined');

// A bundle naming a plugin that is not shipped installs a shorter set than the
// deployment promised, and reports success doing it.
$missing = [];
foreach ($declared as $name => $definition) {
    foreach ((array)($definition['plugins'] ?? []) as $plugin) {
        if (!is_dir(PathHelper::getIncludePath('plugins/' . $plugin))) {
            $missing[] = $name . ':' . $plugin;
        }
    }
}
check(empty($missing), 'every plugin named in a bundle exists on disk',
    $missing ? implode(', ', $missing) : '');

check(is_file($bundle_tool), 'the bundle installer exists', $bundle_tool);
$bundle_src = is_file($bundle_tool) ? file_get_contents($bundle_tool) : '';
check(strpos($bundle_src, "PHP_SAPI !== 'cli'") !== false,
    'it refuses to run outside the CLI');
check(strpos($bundle_tool, '/maintenance_scripts/sysadmin_tools/') !== false,
    'and lives outside the web root',
    '/utils/<name> is routable with no router-level permission check');
// Installing nothing and exiting 0 would leave a site missing the product it
// was meant to be, with a status that said everything went fine.
check(strpos($bundle_src, "no bundle named") !== false && strpos($bundle_src, 'exit(1)') !== false,
    'an unknown bundle name is an error, not a silent no-op');
check(strpos($site_init_src, 'install_bundle.php') !== false,
    '_site_init.sh installs the bundle on a fresh site');
check(strpos($site_init_src, 'JOINERY_INSTALL_BUNDLE') !== false,
    'and the bundle name can be supplied by an unattended installer');


section('The admin account is reachable by email from the start');

// The address was hardcoded as admin@example.com everywhere, so a one-click
// owner ended up with the only account on the site pointing at a mailbox
// nobody can receive at — and password reset is the way back in.
$reset_src_full = is_file($reset_tool) ? file_get_contents($reset_tool) : '';
check(strpos($reset_src_full, '--set-email') !== false,
    'the reset tool can change the address');
check(preg_match('/set\(\'usr_email\', \$new_email\).*?\$user->save\(\)/s', $reset_src_full) === 1,
    'in the same save as the password',
    'otherwise there is a window where a fresh credential sits on an unreachable address');
check(strpos($site_init_src, 'JOINERY_ADMIN_EMAIL') !== false,
    '_site_init.sh honours an installer-supplied address');
check(strpos($install_src, '--admin-email=') !== false,
    'install.sh site takes it as a flag');


section('An unconfigured mailer says so');

// email_service defaulted to smtp, so a site that had never been configured
// looked configured and simply could not deliver. Worse, EmailSender fell back
// to mailgun in five places, so an empty setting silently meant Mailgun — and a
// failed send reported a credential error for a provider nobody chose.
$sender_src = file_get_contents(PathHelper::getIncludePath('includes/EmailSender.php'));
check(strpos($sender_src, "?: 'mailgun'") === false,
    'EmailSender never substitutes a provider nobody selected');
check(strpos($sender_src, 'activeServiceKey') !== false,
    'the configured provider is read through one place that can answer "none"');

$settings_json = json_decode((string)file_get_contents(PathHelper::getIncludePath('settings.json')), true);
$email_default = null;
foreach ((array)($settings_json['settings'] ?? $settings_json) as $declaration) {
    if (is_array($declaration) && ($declaration['name'] ?? '') === 'email_service') {
        $email_default = $declaration['default'];
    }
}
check($email_default === '', 'email_service declares no default',
    'a preselected provider with no credentials is configured-but-useless, and denies an honest unconfigured state');

// Unconditional, in both places an installer's output is read. A detection rule
// that guesses wrong is worse than one extra line for an admin who is already
// set up.
check(strpos($install_src, 'admin_settings_email') !== false,
    'the install summary points at email setup');
check(strpos($site_init_src, 'admin_settings_email') !== false,
    'so does the credentials file');


section('The Linode path delegates and keeps its secrets');

check(is_file($handoff), 'the handoff script ships in the archive', $handoff);
check(is_file($wrapper), 'the pasted StackScript body is kept in the repo', $wrapper);

// A wrapper that contains logic means every fix to that logic waits on a
// Marketplace review. A wrapper that contains a handoff never needs touching
// unless the field set changes.
check(strpos($wrapper_src, 'linode_stackscript.sh') !== false,
    'the wrapper hands off to the archive rather than doing the work');
check(strpos($wrapper_src, 'getjoinery.com/utils/latest_release') !== false,
    'and fetches from the release site');
check(strpos($wrapper_src, 'version=') === false,
    'with no pinned version',
    'a pin needs a bump every publish, and a stale pin is worse than none');

// A field is masked in the Linode UI, and kept out of the deployment log, only
// if its name contains "password".
check(preg_match('/UDF name="JOINERY_ADMIN_PASSWORD"/', $wrapper_src) === 1,
    'the admin password field is named so Linode masks it');
check(preg_match('/UDF name="JOINERY_LINODE_TOKEN_PASSWORD"/', $wrapper_src) === 1,
    'and so is the API token');
check(preg_match('/UDF name="JOINERY_MAIL_API_KEY_PASSWORD"/', $wrapper_src) === 1,
    'and the sending key');
check(preg_match('/UDF name="JOINERY_BACKUP_KEY_PASSWORD"/', $wrapper_src) === 1,
    'and the backup bucket\'s secret key');
// The wrapper's one translation: the masked names become the names the
// handoff script reads. A field declared but never exported is a field the
// deployer filled in for nothing.
foreach (array('JOINERY_MAIL_API_KEY', 'JOINERY_BACKUP_KEY', 'JOINERY_BACKUP_BUCKET', 'JOINERY_BACKUP_KEY_ID',
        'JOINERY_BACKUP_PROVIDER', 'JOINERY_BACKUP_REGION') as $env) {
    check(preg_match('/export ' . $env . '=/', $wrapper_src) === 1,
        'the wrapper exports ' . $env . ' for the handoff');
}

// The provider list is what install_backup_target.php accepts, and the form
// has a region field but no endpoint field: a listed provider that asked for
// an endpoint could never be set up from the form.
$provider_udf_ok = false;
$provider_values = [];
if (preg_match('/<UDF name="JOINERY_BACKUP_PROVIDER"[^>]*oneOf="([^"]*)"[^>]*default="b2"/', $wrapper_src, $pm)) {
    $provider_values = explode(',', $pm[1]);
    $provider_udf_ok = in_array('b2', $provider_values, true);
}
check($provider_udf_ok, 'the deploy form offers a list of bucket providers, Backblaze preselected');
$provider_unfit = [];
foreach ($provider_values as $pv) {
    if (!StorageProvider::known($pv) || $pv === StorageProvider::SERVICE
            || array_diff(StorageProvider::asks($pv), array('region'))) {
        $provider_unfit[] = $pv;
    }
}
check($provider_values && !$provider_unfit,
    'and each is a provider the install takes that needs at most a region',
    $provider_unfit ? 'unfit: ' . implode(', ', $provider_unfit) : implode(', ', $provider_values));
check(preg_match('/UDF name="JOINERY_BACKUP_REGION"/', $wrapper_src) === 1,
    'and the form asks for the bucket\'s region');

// A field is required when it declares no default. The domain is required
// because a site with no domain can get no certificate, and every link and
// canonical URL it emits names an IP address. Blank is a state worth passing
// through during setup, not one worth deploying into — and an empty box beside
// "Your domain" reads as optional, which is how a placeholder that never
// resolves ends up naming somebody's site.
$domain_udf = '';
if (preg_match('/<UDF name="JOINERY_DOMAIN"[^>]*>/', $wrapper_src, $dm)) {
    $domain_udf = $dm[0];
}
check($domain_udf !== '', 'the wrapper declares a domain field');
check($domain_udf !== '' && strpos($domain_udf, 'default=') === false
    && strpos($domain_udf, 'optional=') === false,
    'and the domain is required, not optional',
    'a default or an optional flag makes the form accept a blank domain');

// Both of these are Linode-side constraints that reject the upload outright, so
// a wrapper that breaks either one is a file that can never become a
// StackScript. Neither is visible from reading the script or running it here.
check(preg_match('/[^\x00-\x7F]/', $wrapper_src) === 0,
    'the wrapper is plain ASCII',
    'the create API rejects the whole body on the first non-ASCII byte, naming only its offset');

// The platform parses every occurrence of the opening tag, comments included,
// and a mention without a name and label attached is a malformed field.
$udf_mentions = preg_match_all('/<UDF\b[^>]*>/', $wrapper_src, $udf_matches);
$bare_udf = [];
foreach ($udf_matches[0] as $tag) {
    if (strpos($tag, 'name=') === false || strpos($tag, 'label=') === false) {
        $bare_udf[] = $tag;
    }
}
check(empty($bare_udf),
    'every field tag in the wrapper carries a name and a label',
    empty($bare_udf)
        ? $udf_mentions . ' declared, none bare'
        : 'prose mentions the tag literally: ' . implode(', ', $bare_udf));

// The deployment log is readable by the deployer and outlives the install.
check(!preg_match('/echo[^\n]*\$\{?JOINERY_ADMIN_PASSWORD/', $handoff_src),
    'the handoff script never echoes the password');
check(!preg_match('/echo[^\n]*\$\{?(JOINERY_)?LINODE_TOKEN/', $handoff_src),
    'and never echoes the API token');
check(!preg_match('/echo[^\n]*\$\{?(JOINERY_)?MAIL_API_KEY/', $handoff_src),
    'nor the sending key');
check(!preg_match('/echo[^\n]*\$\{?(JOINERY_)?BACKUP_KEY\b/', $handoff_src),
    'nor the backup secret key');

// The quickstart's only DNS errand is pointing the nameservers at Linode: the
// zone itself is created here when the account holds none, and a token that
// cannot list zones is reported as a scope problem rather than as "no zone".
check(strpos($handoff_src, '"type\":\"master\"') !== false
    && strpos($handoff_src, 'https://api.linode.com/v4/domains"') !== false,
    'the handoff creates the zone when the account holds none');
check(strpos($handoff_src, 'Domains Read/Write scope') !== false,
    'a token that cannot list zones is reported as a scope problem');
check(strpos($wrapper_src, 'Domains Read/Write') !== false,
    'the deploy form field names the token scope');
// The wizard needs the same token minutes later for the mail records: a
// usable one is handed to the installer (JOINERY_DNS_CREDENTIAL) rather than
// asked for twice, and _site_init.sh seals it into the site over stdin, never
// argv, before the mail records are published through it.
check(preg_match('/export JOINERY_DNS_CREDENTIAL=/', $handoff_src) === 1
    && !preg_match('/install_dns_credential\.php/', preg_replace('/^#.*$/m', '', $handoff_src)),
    'the handoff hands a usable token to the installer instead of sealing it itself');
check(strpos($site_init_src, 'utils/install_dns_credential.php') !== false
    && preg_match('/printf[^\n]*JOINERY_DNS_CREDENTIAL[^\n]*\| php "\$DNS_CRED_TOOL"/', $site_init_src) === 1,
    '_site_init.sh seals it into the site for the wizard, over stdin');
check(strpos($handoff_src, 'export JOINERY_ADMIN_PASSWORD') !== false
    && !preg_match('/install\.sh[^\n]*\$ADMIN_PASSWORD/', $handoff_src),
    'the password reaches install.sh through the environment, not an argument',
    'arguments are visible in ps to every user on the box');

// The two services the form may name are set up by _site_init.sh — the one
// place every install path passes through, so a hand-run install.sh takes
// the same inputs — with their secrets crossing in the environment (a key on
// argv is visible to every process on the box). Neither is a condition of
// the install: a failure is recorded and named in the closing summaries.
$mail_tool   = $site_root . '/public_html/utils/install_mail_provider.php';
$backup_tool = $site_root . '/public_html/utils/install_backup_target.php';
check(is_file($mail_tool) && is_file($backup_tool),
    'the email and backup tools ship in the archive');
$handoff_code = preg_replace('/^\s*#.*$/m', '', $handoff_src);
check(preg_match('/export JOINERY_MAIL_API_KEY="\$MAIL_API_KEY"/', $handoff_src) === 1
    && preg_match('/export JOINERY_BACKUP_KEY="\$BACKUP_KEY"/', $handoff_src) === 1
    && strpos($handoff_code, 'install_mail_provider.php') === false
    && strpos($handoff_code, 'install_backup_target.php') === false,
    'the handoff exports the key and the bucket for the installer and runs no tool itself');
check(strpos($site_init_src, 'utils/install_mail_provider.php') !== false
    && preg_match('/MAIL_OUT=\$\(web_user_run JOINERY_MAIL_API_KEY JOINERY_MAIL_PROVIDER JOINERY_MAIL_FROM JOINERY_ADMIN_EMAIL \\\\\n\s*-- php "\$MAIL_TOOL" 2>&1\)/', $site_init_src) === 1,
    '_site_init.sh sets up email as the web user, with the key in its environment, not an argument');
check(strpos($site_init_src, 'utils/install_backup_target.php') !== false
    && preg_match('/BACKUP_OUT=\$\(php "\$BACKUP_TOOL" 2>&1\)/', $site_init_src) === 1,
    'and points backups at the bucket the same way');
check(preg_match('/JOINERY_MAIL_API_KEY/', $site_init_src) === 1
    && preg_match('/JOINERY_BACKUP_BUCKET/', $site_init_src) === 1
    && preg_match('/if \[ "\$DB_EXISTS" = false \]; then\n\s+SITE_UTILS=/', $site_init_src) === 1,
    'the services are honoured on fresh installs only');
check(!preg_match('/install_mail_provider\.php[^\n]*\|\| (fail|exit)/', $site_init_src)
    && !preg_match('/install_backup_target\.php[^\n]*\|\| (fail|exit)/', $site_init_src)
    && !preg_match('/MAIL_RC[^\n]*exit/', $site_init_src),
    'neither service is a condition of the install',
    'a rejected key must leave a running site and a wizard that asks again');
// The tool's last line but one is what the provider says of the sending domain.
// Run for real it needs a provider's key, so its question is asked here.
require_once(PathHelper::getIncludePath('logic/setup_logic.php'));
class InstallerContractDomainProvider implements SendingDomainRegistrar {
    public static function createSendingDomain(string $domain): array { return array('status' => 'ok'); }
    public static function getSendingDomainState(string $domain): string { return 'unverified ' . $domain; }
    public static function verifySendingDomain(string $domain): string { return ''; }
}
$mail_tool_src = (string)file_get_contents($mail_tool);
check(_setup_mail_sending_state('InstallerContractDomainProvider', 'site.example') === 'unverified site.example'
    && _setup_mail_sending_state('SmtpProvider', 'site.example') === '',
    'a provider that holds sending domains is asked for the domain\'s state, one that does not is not');
check(preg_match('/if \(\$checked_state === \'\'\) \{\n\t\$checked_state = _setup_mail_sending_state\(\$provider_class, \$sending_domain\);/', $mail_tool_src) === 1
    && strpos($mail_tool_src, '$registrar') === false,
    'and the email tool asks it whenever a DNS publish has not told it already');
check(strpos($site_init_src, 'install_services.txt') !== false
    && strpos($site_init_src, 'MAIL_OUTCOME="failed:') !== false
    && strpos($site_init_src, 'BACKUP_OUTCOME="failed:') !== false,
    '_site_init.sh records each outcome in config/install_services.txt');
check(preg_match('/chmod 640 "\$SERVICES_FILE"\s*\n\s*chown root:www-data "\$SERVICES_FILE"/', $site_init_src) === 1,
    'the outcomes file is web-readable (640 root:www-data), so the wizard\'s first screen can show it',
    'the StackScript path never shows its closing summary; InstallReport is where the owner sees it');
check(strpos($install_src, 'install_services.txt') !== false
    && strpos($install_src, 'The setup wizard will ask for the key again') !== false,
    'install.sh\'s closing summary reads it and names what the wizard will ask for');
check(strpos($handoff_src, 'install_services.txt') !== false
    && strpos($handoff_src, 'The setup wizard will ask for the key again') !== false,
    'and so does the handoff\'s');
// Every input _site_init.sh reads has to cross into a container, where a
// host-side export never reaches first boot. One list, checked against the
// names the script actually reads.
preg_match_all('/\$\{(JOINERY_[A-Z_]+)(?::-[^}]*)?\}/', $site_init_src, $read_names);
$read_names = array_values(array_unique(array_diff($read_names[1], array('JOINERY_DB_PASSWORD'))));
$missing_cross = array();
foreach ($read_names as $name) {
    if (!preg_match('/SITE_INIT_ENV_INPUTS=\([^)]*\b' . $name . '\b[^)]*\)/s', $install_src)) {
        $missing_cross[] = $name;
    }
}
check(empty($missing_cross),
    'every environment input _site_init.sh reads is on install.sh\'s Docker crossing list',
    empty($missing_cross) ? count($read_names) . ' inputs' : 'missing: ' . implode(', ', $missing_cross));
check(preg_match('/for env_name in "\$\{SITE_INIT_ENV_INPUTS\[@\]\}"/', $install_src) === 1,
    'and the crossing writes from that list');
foreach (array($mail_tool, $backup_tool) as $tool) {
    $tool_src = (string)file_get_contents($tool);
    check(strpos($tool_src, '$argv') === false && strpos($tool_src, 'getenv(') !== false,
        basename($tool) . ' reads its inputs from the environment and never from argv');
    check(strpos($tool_src, "php_sapi_name() !== 'cli'") !== false,
        'and is CLI-only');
}

// install.sh already hard-fails on the wrong OS a few lines into the handoff, so
// a second check here would just be a second place to update.
check(strpos($handoff_src, '/etc/os-release') === false,
    'the handoff script carries no OS check of its own');
check(strpos($handoff_src, '--allow-unsupported-os') === false,
    'and never passes the override');


section('A site rebuild cannot move the site backward');

// A site's PHP code lives in the container's writable layer, so removing and
// rebuilding the container replaces the running code with the archive's. The
// guard refuses unless it can prove the archive is not older. It is text-only
// here for the same reason as everything above: install.sh cannot be run.
check(strpos($install_src, 'assert_rebuild_moves_code_forward()') !== false,
    'the rebuild guard exists');
check(substr_count($install_src, 'assert_rebuild_moves_code_forward') >= 2,
    'and do_site_docker calls it');

// Ordering is the whole safety property. do_site_docker stops the container
// early as a port-check preflight; a guard after that point would leave a
// refused site sitting down.
$guard_call = strpos($install_src, "\n    assert_rebuild_moves_code_forward \"\$SITENAME\"");
$preflight  = strpos($install_src, 'Existing container \'${SITENAME}\' is running');
check($guard_call !== false, 'the call site is findable');
check($preflight !== false, 'the preflight stop is findable');
check($guard_call !== false && $preflight !== false && $guard_call < $preflight,
    'the guard runs before anything stops the container',
    'a refusal must cost the running site nothing');

// Isolate the function body so an unrelated match elsewhere cannot stand in
// for a rule that was dropped.
$guard_body = '';
if (preg_match('/assert_rebuild_moves_code_forward\(\) \{.*?\n\}\n/s', $install_src, $m)) {
    $guard_body = $m[0];
}
check($guard_body !== '', 'the guard body is findable');
check(strpos($guard_body, 'sort -V') !== false,
    'versions compare with sort -V',
    'string comparison puts 0.8.221 below 0.8.24, which is the pair in the field');
check(strpos($guard_body, 'exit 1') !== false,
    'the guard refuses rather than warning');
check(preg_match('/WIPE_DATA["\']? -eq 1/', $guard_body) === 1,
    '--wipe-data skips the check',
    'a wipe deletes the database that made the running code load-bearing');
check(preg_match('/ALLOW_DOWNGRADE["\']? -eq 1/', $guard_body) === 1,
    '--allow-downgrade is honoured inside the guard');
check(strpos($install_src, '--allow-downgrade)') !== false,
    'and --allow-downgrade is a parsed flag');
check(substr_count($install_src, 'ALLOW_DOWNGRADE=1') === 1,
    'it is the only bypass',
    'a second thing setting it would be a silent override path');

// An archive that cannot say what it is, is an older archive with less
// information — the April tree that started this had no VERSION at all.
check(strpos($guard_body, 'VERDICT="unknown"') !== false,
    'an unreadable version is a verdict of its own, not a pass');

// docker exec cannot read a container a previous failed run left stopped.
check(strpos($guard_body, 'docker cp') !== false,
    'the running version is read in a way that works on a stopped container');

// The operator hitting this needs the next action, not a diagnosis.
check(strpos($guard_body, 'Publish a current release') !== false,
    'the refusal says how to fix it');


section('Site code survives the container it runs in');

$dockerfile     = $site_root . '/maintenance_scripts/install_tools/Dockerfile.template';
$dockerfile_src = is_file($dockerfile) ? file_get_contents($dockerfile) : '';
check($dockerfile_src !== '', 'Dockerfile.template is readable', $dockerfile);
// The image's start command lives in _site_start.sh, which the template copies
// into the image (specs/site_container_engine.md D6): the image is both.
$dockerfile_src .= (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
check(strpos($dockerfile_src, 'CMD ["/bin/bash", "/usr/local/sbin/joinery-site-start"]') !== false
	&& strpos($dockerfile_src, 'COPY maintenance_scripts/install_tools/_site_start.sh /usr/local/sbin/joinery-site-start') !== false,
	'the image copies its start command in and runs it in exec form');

// Everything utils/upgrade.php writes has to be on a volume, or a rebuild
// discards it. These three cover public_html, vendor and maintenance_scripts.
// The container is run from its run spec (_site_run_spec.sh), so the spec
// install.sh renders is what is read here.
$spec_helper = $site_root . '/maintenance_scripts/install_tools/_site_run_spec.sh';
$rendered_spec = (string)shell_exec('bash -c ' . escapeshellarg('. "$1" && run_spec_render mysite 127.0.0.1 8087 9087 "" "" ""') . ' _ ' . escapeshellarg($spec_helper) . ' 2>&1');
foreach (['code' => 'public_html', 'vendor' => 'vendor', 'scripts' => 'maintenance_scripts'] as $vol => $path) {
    check(strpos($rendered_spec, "volume=mysite_{$vol}:/var/www/html/mysite/{$path}\n") !== false,
        "the {$vol} volume is mounted at {$path} in the run spec install.sh writes", $rendered_spec);
}
// The names install.sh wipes and the names the spec mounts are one set.
preg_match('/ALL_SITE_VOLUMES=\(([^)]*)\)/s', $install_src, $avm);
$wiped = preg_split('/\s+/', trim($avm[1] ?? ''));
preg_match_all('/^volume=mysite_([a-z_]+):/m', $rendered_spec, $mvm);
sort($wiped); $mounted = $mvm[1]; sort($mounted);
check($wiped !== array('') && $wiped === $mounted,
    'every volume the run spec mounts is one --wipe-data removes, and none other',
    'wiped: ' . implode(',', $wiped) . ' / mounted: ' . implode(',', $mounted));

// Mounting one volume inside another works but is hard to reason about, and
// the data volumes are all siblings of public_html already. Nothing should
// claim the site root itself.
check(preg_match('#^volume=[^:]+:/var/www/html/mysite/?$#m', $rendered_spec) === 0,
    'no volume is mounted at the site root, so none nests inside another');

// A wipe that leaves the code volume behind would reinstall onto old code.
check(strpos($install_src, 'ALL_SITE_VOLUMES=(') !== false,
    'the set of volumes a wipe deletes is written down once');

// Docker fills an empty volume from the image and ignores the image once the
// volume has content. That is what makes a stale image inert, so the COPY has
// to stay: without it a new site has nothing to seed from.
check(strpos($dockerfile_src, 'COPY ${SITENAME}/ /var/www/html/${SITENAME}/') !== false,
    'the image still carries a release to seed a new volume from');

// An empty code volume must stop the container, not serve an empty site.
check(strpos($dockerfile_src, 'FATAL: no site code at') !== false,
    'the container refuses to start with no code on the volume');

// Once code is on a volume a rebuild cannot touch it, so the 2.29 guard has
// nothing to protect and would only refuse safe rebuilds.
check(strpos($install_src, 'code_volume_is_populated()') !== false,
    'the guard can tell whether a site is on a code volume');
check(isset($guard_body) && strpos($guard_body, 'code_volume_is_populated') !== false,
    'and skips the version check when it is');

// Fail closed: an unreadable or missing volume must send the caller to the
// version comparison, never past it.
$vol_body = '';
if (preg_match('/code_volume_is_populated\(\) \{.*?\n\}\n/s', $install_src, $m)) {
    $vol_body = $m[0];
}
check($vol_body !== '', 'the volume probe body is findable');
check(strpos($vol_body, '|| return 1') !== false,
    'a missing volume answers no rather than erroring');
check(strpos($vol_body, '/VERSION') !== false,
    'an existing but unseeded volume answers no too',
    'a volume created by a half-finished migration is not a populated one');


section('Only --wipe-data deletes a site\'s data');

// A rebuild removes the container; that is routine and reversible. Deleting the
// volumes takes the database, the uploads, the config that holds secret_box_key
// and the backups, and nothing brings those back. Saying yes to a rebuild prompt
// is not consent to that, so the flag is the only thing that authorises it.
// Left ungated this also cancelled the guard above: it prints "code is on a
// volume - a rebuild cannot replace it" and then the removal deletes the volume.

// The wipe list has to cover every volume the site actually mounts, or a wipe
// silently leaves state behind for the next install to inherit. Derived from
// the docker run blocks rather than restated, so a new volume fails here.
$declared_wipe = [];
if (preg_match('/ALL_SITE_VOLUMES=\((.*?)\n\)/s', $install_src, $m)) {
    $declared_wipe = preg_split('/\s+/', trim(preg_replace('/#.*/', '', $m[1])), -1, PREG_SPLIT_NO_EMPTY);
}
check($declared_wipe !== [], 'the wipe list is findable');

preg_match_all('/-v "\$\{SITENAME\}_([a-z_]+)"/', $install_src, $mounted);
$mounted_vols = array_values(array_unique($mounted[1]));
$unwiped = array_diff($mounted_vols, $declared_wipe);
check($unwiped === [], 'every volume the site mounts is in the wipe list',
    $unwiped ? 'missing from ALL_SITE_VOLUMES: ' . implode(', ', $unwiped) : '');

// One list, one deletion helper — the two removal paths previously spelled the
// volumes out separately, which is how the two copies drift apart.
check(substr_count($install_src, 'remove_site_volumes "$SITENAME"') === 2,
    'both removal paths go through the one helper');
check(preg_match('/for vol in code vendor scripts postgres/', $install_src) === 0,
    'and neither still carries its own copy of the list');

// The container-exists block is where the decision is made. Every deletion in
// it must sit under a WIPE_DATA test — one for the -y path, one for the prompt.
$exists_block = '';
if (preg_match('/Checking for existing container.*?No existing container found/s', $install_src, $m)) {
    $exists_block = $m[0];
}
check($exists_block !== '', 'the container-exists block is findable');
check(substr_count($exists_block, 'remove_site_volumes') === 2,
    'volumes are deleted in exactly two places');
check(substr_count($exists_block, '"$WIPE_DATA" -eq 1') === 2,
    'and each is behind its own --wipe-data test');

// The prompt an operator reads has to match what the run will actually do.
check(strpos($exists_block, 'Data volumes are kept') !== false,
    'the rebuild prompt says the data survives');
check(strpos($exists_block, 'Remove the container AND every data volume?') !== false,
    'the wipe prompt says it does not');


section('A bare-metal install cannot move a site backward either');

// The same defect as the container one, on the deployment type with no volume
// to hide behind. deploy_application_code rsyncs the archive onto the live tree
// with no --delete, so an older archive does not replace it, it merges into it:
// files in both roll back, files only the newer release shipped stay, and
// VERSION names the older one. A tree no release ever shipped, misreporting
// itself, against a database that migrated forward. With -y there is not even a
// prompt — and -y is what Server Manager always passes.
check(substr_count($install_src, 'assert_rebuild_moves_code_forward "$SITENAME" "$ARCHIVE_ROOT" baremetal') === 1,
    'the bare-metal path calls the guard');

// Before the overwrite prompt, not after: there is no point asking a question
// the next check overrides, and a refusal at that point has touched nothing.
$bm_guard = strpos($install_src, '"$ARCHIVE_ROOT" baremetal');
$bm_prompt = strpos($install_src, 'Site $SITENAME already exists. Overwrite?');
$bm_deploy = strpos($install_src, 'deploy_application_code "$SITENAME"');
check($bm_guard !== false && $bm_prompt !== false && $bm_guard < $bm_prompt,
    'it runs before the overwrite prompt');
check($bm_guard !== false && $bm_deploy !== false && $bm_guard < $bm_deploy,
    'and before any code is copied over the live tree');

// Executed, not asserted. The version comparison is the part that has to be
// right, and text matching cannot tell sort -V from string comparison — which
// is the difference between catching 0.8.221 -> 0.8.24 and shipping it.
$gr = sys_get_temp_dir() . '/joinery_guard_' . getmypid();
$harness = $gr . '/run.sh';
@mkdir($gr, 0700, true);
file_put_contents($harness, <<<'SH'
#!/usr/bin/env bash
SRC="$1"; ROOT="$2"; SITE="$3"; ARCH="$4"; WIPE_DATA="${5:-0}"; ALLOW_DOWNGRADE="${6:-0}"
print_step() { :; }; print_info() { :; }; print_success() { :; }
print_warning() { :; }; print_error() { :; }
code_volume_is_populated() { return 1; }
eval "$(awk '/^assert_rebuild_moves_code_forward\(\) \{/,/^}$/' "$SRC" \
        | sed "s#/var/www/html/#${ROOT}/#g")"
assert_rebuild_moves_code_forward "$SITE" "$ARCH" baremetal
echo PROCEED
SH
);

$mk_site = function ($name, $version) use ($gr) {
    @mkdir("$gr/$name/public_html", 0700, true);
    @mkdir("$gr/$name/config", 0700, true);
    touch("$gr/$name/config/Globalvars_site.php");
    if ($version !== null) file_put_contents("$gr/$name/public_html/VERSION", $version . "\n");
};
$mk_arch = function ($name, $version) use ($gr) {
    @mkdir("$gr/$name/public_html", 0700, true);
    if ($version !== null) file_put_contents("$gr/$name/public_html/VERSION", $version . "\n");
};

$mk_site('live', '0.8.221');
$mk_site('live9', '0.9.0');
$mk_site('noversion', null);
@mkdir("$gr/nocfg/public_html", 0700, true);          // code but never initialised
$mk_arch('a_newer', '0.8.222');
$mk_arch('a_same',  '0.8.221');
$mk_arch('a_older', '0.8.24');
$mk_arch('a_ten',   '0.10.0');
$mk_arch('a_none',  null);

$guard_run = function ($site, $arch, $wipe = 0, $allow = 0) use ($harness, $install_sh, $gr) {
    $cmd = 'bash ' . escapeshellarg($harness) . ' ' . escapeshellarg($install_sh) . ' '
         . escapeshellarg($gr) . ' ' . escapeshellarg($site) . ' '
         . escapeshellarg($gr . '/' . $arch) . " {$wipe} {$allow} 2>&1";
    return strpos((string)shell_exec($cmd), 'PROCEED') !== false;
};

// Nothing installed yet is not a downgrade — a fresh install must not be blocked.
check($guard_run('absent', 'a_newer') === true, 'an absent site installs normally');
check($guard_run('nocfg', 'a_newer') === true,
    'a directory that was never initialised installs normally');

check($guard_run('live', 'a_newer') === true, '0.8.221 to 0.8.222 proceeds');
check($guard_run('live', 'a_same') === true, 'the same version proceeds');

// The pair string comparison gets backwards, and the pair that was in the field.
check($guard_run('live', 'a_older') === false, '0.8.221 to 0.8.24 is refused');
check($guard_run('live9', 'a_ten') === true, '0.9.0 to 0.10.0 proceeds',
    'the other ordering string comparison inverts');

// Unreadable is the same signal as older, with less information.
check($guard_run('live', 'a_none') === false, 'an archive with no VERSION is refused');
check($guard_run('noversion', 'a_newer') === false, 'a site with no VERSION is refused');

check($guard_run('live', 'a_older', 0, 1) === true, '--allow-downgrade overrides it');

// --wipe-data means "delete the volumes" and there are none here, so it must not
// read as consent to overwrite a bare-metal site with older code.
check($guard_run('live', 'a_older', 1, 0) === false,
    '--wipe-data is not a bare-metal bypass');

exec('rm -rf ' . escapeshellarg($gr));


section('A site image carries no live configuration');

// A release archive's config/ holds one file: the template. A live site's holds
// Globalvars_site.php — database password, secret_box_key — and, on a management
// node, the agent signing key, provisioning and relay keys, and the DNS token.
// Copying the directory wholesale put whichever of those existed into an image
// layer. It also broke the install: a Globalvars_site.php in the image makes the
// container skip _site_init.sh, so the site never gets a database.
check(strpos($install_src, 'cp -r "$ARCHIVE_ROOT/config"/*') === false,
    'the config directory is not copied wholesale into the build context');
check(strpos($install_src, 'cp "$ARCHIVE_ROOT/config/default_Globalvars_site.php"') !== false,
    'only the template is copied');

// Second line of defence, and the one that also covers a build directory left
// over from an earlier run. Denylisting would mean guessing secret filenames.
$ignore = '';
if (preg_match('/cat > "\$BUILD_DIR\/\.dockerignore".*?\nEOF/s', $install_src, $m)) {
    $ignore = $m[0];
}
check($ignore !== '', 'the dockerignore block is findable');
$excl_at = strpos($ignore, '*/config/*');
$negate_at = strpos($ignore, '!*/config/default_Globalvars_site.php');
check($excl_at !== false, 'dockerignore excludes config/');
check($negate_at !== false, 'and re-admits the template');
check($excl_at !== false && $negate_at !== false && $excl_at < $negate_at,
    'in that order, since the last matching dockerignore rule wins');

// The warning names what it skipped. Executed against a fixture shaped like a
// live management-node config, because a find predicate that quietly misses a file
// is a file that ships.
$fixture = sys_get_temp_dir() . '/joinery_cfgfix_' . getmypid();
@mkdir($fixture, 0700, true);
$live_files = ['Globalvars_site.php', 'agent_signing_key', 'backup_site_key',
               'cloudflare_dns_token', 'relay_pull_key.pub'];
foreach (array_merge($live_files, ['default_Globalvars_site.php']) as $f) {
    file_put_contents($fixture . '/' . $f, 'x');
}

$find_cmd = '';
if (preg_match('/find "\$ARCHIVE_ROOT\/config".*?-printf \'%f \' 2>\/dev\/null/s', $install_src, $m)) {
    $find_cmd = str_replace('"$ARCHIVE_ROOT/config"', escapeshellarg($fixture), $m[0]);
    $find_cmd = preg_replace('/\s*\\\\\n\s*/', ' ', $find_cmd);
}
check($find_cmd !== '', 'the skipped-file scan is findable');

$skipped = $find_cmd === '' ? '' : shell_exec($find_cmd);
$skipped_list = preg_split('/\s+/', trim((string)$skipped), -1, PREG_SPLIT_NO_EMPTY);
sort($skipped_list);
$expect = $live_files; sort($expect);
check($skipped_list === $expect, 'every live config file is named as skipped',
    'got: ' . implode(', ', $skipped_list));
check(!in_array('default_Globalvars_site.php', $skipped_list, true),
    'and the template is not, because it is the one file that travels');

array_map('unlink', glob($fixture . '/*'));
@rmdir($fixture);


section('A reinstall never rotates a live site\'s encryption key');

// create_config_file mints a fresh secret_box_key. Run over a site that already
// has one, it leaves the database untouched and orphans everything encrypted at
// rest in it — sealed vault wrappings, stored credentials, DKIM keys. The site
// comes up looking fine; the failure surfaces whenever something decrypts.
$init_src = is_file($site_init) ? file_get_contents($site_init) : '';
check($init_src !== '', '_site_init.sh is readable', $site_init);

$mk_config = '';
if (preg_match('/create_config_file\(\) \{.*?\n\}/s', $init_src, $m)) {
    $mk_config = $m[0];
}
check($mk_config !== '', 'the config writer is findable');

$guard_at = strpos($mk_config, 'Globalvars_site.php" ]; then');
$keygen_at = strpos($mk_config, 'joinery_generate_secret_box_key');
check($guard_at !== false, 'it checks whether a config is already there');
check($keygen_at !== false, 'and it is still the thing that mints the key at install');
check($guard_at !== false && $keygen_at !== false && $guard_at < $keygen_at,
    'the check comes first, so an existing key is never regenerated');

// One definition of the key, shared by the install and by the root moments that
// mint it on a site older than the key. Two copies of a key format is two
// answers to what a key is, and the site whose data was encrypted under the
// first one is the one that finds out.
$secrets_sh = $site_root . '/maintenance_scripts/install_tools/_config_secrets.sh';
$secrets_src = is_file($secrets_sh) ? file_get_contents($secrets_sh) : '';
check($secrets_src !== '', 'the shared config-secrets helper ships beside install.sh', $secrets_sh);
check(strpos($secrets_src, 'openssl rand -base64 32') !== false,
    'it is where the key format lives');
check(strpos($init_src, '_config_secrets.sh') !== false,
    'the installer sources it rather than carrying its own copy');
$runner_src_for_secrets = (string)@file_get_contents(
    $site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
check(strpos($runner_src_for_secrets, '_config_secrets.sh') !== false,
    'and so does the root-moment runner, which mints on a site that predates the key');

// The function body, from its opening line to the closing brace in column one.
// A `[^}]*` scan cannot be used here: every ${var} in the body ends it.
$mint_fn = '';
if (preg_match('/^joinery_mint_secret_box_key\(\) \{$.*?^\}$/ms', $secrets_src, $m)) {
    $mint_fn = $m[0];
}
check($mint_fn !== '', 'the mint function is findable');
check(strpos($mint_fn, 'id -u') !== false,
    'minting refuses without root',
    'config/ belongs to the tree owner; a mint the web user could run would mean '
        . 'the pool can write the PHP it boots');
$has_at = strpos($mint_fn, 'joinery_config_has_secret_box_key');
$write_at = strpos($mint_fn, 'joinery_generate_secret_box_key');
check($has_at !== false && $write_at !== false && $has_at < $write_at,
    'and checks for an existing key before it generates one',
    'minting over a live key orphans every secret encrypted under the old one');
check(preg_match('/Globalvars_site\.php" \]; then.*?\n\s*return 0/s', $mk_config) === 1,
    'and an existing config returns rather than falling through');


section('A rebuilt container gets its declared extensions back');

// These are apt packages that utils/upgrade.php installs into the writable
// layer, so `docker rm` takes them with it. Without them composer validation
// fails, update_database never runs, and the site serves an unmigrated schema
// with nothing in the log to say why. It has to be re-asserted at every start,
// not only at install, because a rebuild is exactly when they go missing.
$deps_sh = $site_root . '/maintenance_scripts/install_tools/_install_declared_dependencies.sh';
$deps_src = is_file($deps_sh) ? file_get_contents($deps_sh) : '';
check($deps_src !== '', 'the dependency installer exists', $deps_sh);

$cmd_call = strpos($dockerfile_src, '_install_declared_dependencies.sh');
$cmd_updb = strpos($dockerfile_src, 'utils/update_database.php');
check($cmd_call !== false, 'the container start runs it');
check($cmd_call !== false && $cmd_updb !== false && $cmd_call < $cmd_updb,
    'before update_database, which is what depends on the extensions');

// One implementation. install.sh had its own copy, which is how the bare-metal
// path stayed correct while the container path had no equivalent at all.
check(strpos($install_src, '_install_declared_dependencies.sh') !== false,
    'install.sh runs the same script rather than its own copy');
check(preg_match('/specs=\$\(php "\$resolver" --apt/', $install_src) === 0,
    'and no longer carries a second implementation');

// Never fatal: a site that cannot reach apt, or is handed nothing, must still
// start. Executed, because "exits 0" is a claim worth running.
foreach ([
    ''                        => 'no argument',
    '/nonexistent-public-html' => 'a path that is not there',
] as $arg => $label) {
    exec('bash ' . escapeshellarg($deps_sh) . ' ' . escapeshellarg($arg) . ' 2>&1', $o, $rc);
    check($rc === 0, "given {$label} it exits 0 rather than stopping the container",
        'exit ' . $rc . ': ' . implode(' / ', $o));
}

// Missing packages are computed before apt is touched, so the common case (all
// present) costs no network — this runs on every container start.
$update_at = preg_match('/\napt-get [^\n]*\bupdate\b/', $deps_src, $um, PREG_OFFSET_CAPTURE) ? $um[0][1] : false;   // the call, not the comment about it
$missing_at = strpos($deps_src, 'if [ -z "$MISSING" ]');
check($missing_at !== false && $update_at !== false && $missing_at < $update_at,
    'nothing missing means apt is never called');

// "Installed" means the Status field says so, not that dpkg has heard of the
// name. `dpkg -s` exits 0 for a package apt removed without purging — it stays
// in the database as "deinstall ok config-files" with its files gone. A node in
// that state was permanently stuck: the extension was never reinstalled,
// ComposerValidator then failed on the missing ext-*, and every upgrade rolled
// back. Observed on a live 24.04 box 2026-08-06.
//
// And "missing" means absent, not "not finished": a package a package run is
// upgrading reads "unpacked" or "half-configured" for a moment. Reading that as
// missing ran apt-get update mid-upgrade, and in a site container Ubuntu's
// docker-clean rule then deleted the upgrade's downloaded packages
// (fleet_security_patching WP3, the lost .deb, 2026-10-21). All three places
// test the one pattern: wanted (install or hold), in any state but
// not-installed and config-files.
$present_pattern = '^(install|hold) [a-z]+ (installed|unpacked|half-configured|half-installed|triggers-awaited|triggers-pending)$';
$present = function (string $status) use ($present_pattern): bool { return (bool)preg_match('/' . $present_pattern . '/', $status); };
check($present('install ok installed') && $present('install ok unpacked') && $present('install ok half-configured')
		&& $present('install reinstreq half-installed') && $present('hold ok installed') && $present('install ok triggers-pending'),
	'present: installed, mid-upgrade (unpacked, half-configured, half-installed, triggers), or held');
check(!$present('deinstall ok config-files') && !$present('unknown ok not-installed') && !$present('install ok not-installed') && !$present(''),
	'missing: removed with its config left, never installed, or nothing at all');
$upgrade_php  = PathHelper::getIncludePath('utils/upgrade.php');
$plugin_start = $site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh';
foreach ([
    'the container/bare-metal extension installer' => $deps_sh,
    'the plugin-start extension installer'         => $plugin_start,
    'the upgrade path'                             => $upgrade_php,
] as $label => $path) {
    $src = is_file($path) ? file_get_contents($path) : '';
    check($src !== '', "{$label} exists", $path);
    // Strip comments so the rationale above each fix can keep naming `dpkg -s`.
    $code = preg_replace('/^\s*(#|\/\/).*$/m', '', $src);
    check(strpos($code, 'dpkg -s') === false,
        "{$label} does not treat a known package name as installed");
    check(strpos($code, '${Status}') !== false && strpos($code, $present_pattern) !== false,
        "{$label} tests the dpkg Status field instead, with the one presence pattern");
}


section('The agent reaches every node, not only management nodes');

// The agent is core: it does a machine's own backups, upgrades and health
// checks, and is how that machine is managed at all once SSH goes. It shipped
// as the server_manager plugin's host_installer, and the runner only runs
// ACTIVE plugins' installers — server_manager is active on management nodes and
// nowhere else, so the agent reached two machines out of twelve and the spec
// read "the rollout cost is configuration, not deployment" while no managed
// node had a binary at all (surveyed 2026-08-26).
section('A self-hosted box takes its root-level changes without a shell (specs/host_converger.md)');

$converger = $site_root . '/maintenance_scripts/install_tools/install_host_converger.sh';
$converger_src = is_file($converger) ? file_get_contents($converger) : '';
check($converger_src !== '', 'the host converger installer ships beside install.sh');
check(strpos($converger_src, '/etc/systemd/system/${UNIT_NAME}.timer') !== false
	&& strpos($converger_src, '/etc/cron.d/${UNIT_NAME}') !== false,
	'it installs a systemd timer where PID 1 is systemd and a cron entry otherwise');
check(strpos($converger_src, '[ "$(id -u)" == "0" ]] ||') !== false || strpos($converger_src, '[[ "$(id -u)" == "0" ]] ||') !== false,
	'it skips without root rather than failing');
$runner_for_converger = file_get_contents($site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
check(preg_match('/CORE_INSTALLERS="[^"]*install_host_converger\.sh/', $runner_for_converger) === 1,
	'the runner lists it as a core installer, so first install and every root moment install it');
check(strpos($runner_for_converger, '--when-changed') !== false && strpos($runner_for_converger, 'host_converger.last') !== false,
	'the runner has the converge-when-changed mode and records its last run');
check(strpos($install_src, '_plugin_installers_start.sh" "$SITENAME"') !== false,
	'install.sh runs the runner at the end of a site install (the root moment the converger is born at)');
check(strpos($upgrade_src, 'joinery-host-converger') !== false && strpos($upgrade_src, 'within a minute') !== false,
	'a browser upgrade without root tells the admin the converger will finish the root half, within a minute (its tick)');
check(strpos($upgrade_src, 'waited out the lock') !== false && strpos($upgrade_src, 'the same tick converges it') !== false,
	'and that a runner transcript which waited out the runner lock is converged by that tick too');
$runner_src = $runner_for_converger;

$core_installer = $site_root . '/maintenance_scripts/install_tools/install_agent.sh';
$agent_src      = is_file($core_installer) ? file_get_contents($core_installer) : '';
check($agent_src !== '', 'the agent installer is a core install tool', $core_installer);

$runner_src = is_file($plugin_start) ? file_get_contents($plugin_start) : '';
check(strpos($runner_src, 'install_agent.sh') !== false,
    'the root-moment runner runs it');

// Ordering is the whole fix. The runner exits early when a site has no active
// plugins, so a core installer placed after that lookup would be skipped on
// exactly the machines this was meant to reach.
$core_at    = strpos($runner_src, 'CORE_INSTALLERS=');
$plugins_at = strpos($runner_src, 'ACTIVE_PLUGINS=');
check($core_at !== false && $plugins_at !== false && $core_at < $plugins_at,
    'core installers run before any plugin lookup can exit early');
// One body runs a core installer, for the loop and for --only alike.
check(preg_match('/installer_args=\("\$\{SITENAME\}" "\$\{SITE_ROOT\}"\)/', $runner_src) === 1
    && preg_match('/bash "\$\{path\}" "\$\{installer_args\[@\]\}"/', $runner_src) === 1,
    'the core installer is told which site it is installing for (and, on a machine with no site, the mode and the bundle root)');

// And it must not also be a plugin installer, or a management node runs it twice.
$sm_manifest = json_decode(file_get_contents(
    PathHelper::getIncludePath('plugins/server_manager/plugin.json')), true);
check(is_array($sm_manifest), 'server_manager plugin.json parses');
check(!isset($sm_manifest['host_installer']),
    'server_manager no longer declares the agent installer as its own',
    'a management node would run it twice: once as core, once as the plugin');

// The agent runs on every machine it is installed on. Nothing reads a setting
// or a marker to decide otherwise: the installer, the cron keepalive and the
// host runner's tick all start it unconditionally.
check(strpos($agent_src, 'AGENT_ENABLED') === false && strpos($agent_src, 'read_setting') === false,
    'the installer reads no on/off setting');
check(strpos($agent_src, 'rm -f "$OLD_SWITCH_MARKER"') !== false,
    'the installer removes any on/off marker an earlier installer left',
    'an agent older than this one stops itself when that marker reads off');
check(preg_match('/write_supervise_script\(\)[^}]*\/etc\/joinery-agent\/enabled/s', $agent_src) === 0,
    'the cron keepalive starts the agent without reading a marker');
check(strpos($runner_src, 'joinery-agent/enabled"') === false && strpos($runner_src, 'stg_name = \\x27agent_enabled') === false,
    'the host runner holds the agent running without reading a switch');
$converge_at = strpos($agent_src, 'converge_binary || true');
$start_at    = strpos($agent_src, "\nstart_agent\n");
check($converge_at !== false && $start_at !== false && $converge_at < $start_at,
    'the binary is converged before the agent is started');

// A binary that was just installed must be STARTED, even though something is
// already running — what is running is the previous version, and replacing a
// file does not replace a live process. This is the only path during an artifact
// move: the old agent's compiled-in artifact directory is gone, so it cannot
// self-update out of the mismatch. It happened on the dev plane: 1.6.1 on disk,
// 1.6.0 in memory, heartbeating with an empty bundled_version.
check(strpos($agent_src, 'BINARY_INSTALLED=1') !== false,
    'the installer records when it actually replaced the binary');
check(preg_match('/if agent_running && \[ "\$BINARY_INSTALLED" = "0" \]/', $agent_src) === 1,
    'a fresh binary is started even when a process is already running',
    'skipping the start leaves the new binary on disk and the old one running');

// And a machine ALREADY in that state must be curable. Replacing the file leaves
// the live process on an unlinked inode, which /proc/PID/exe reports as
// "(deleted)" — the one signal available from outside the process. Without this,
// a second installer run cannot tell anything is wrong, because on disk
// everything agrees.
check(strpos($agent_src, 'running_is_stale()') !== false,
    'the installer can tell a running process from the binary on disk');
check(strpos($agent_src, '(deleted)') !== false,
    'it detects the replaced-binary signature');
check(preg_match('/if agent_running && \[ "\$BINARY_INSTALLED" = "0" \] && ! running_is_stale/', $agent_src) === 1,
    'and a stale process is restarted rather than left alone');

// The runner must be invoked AS ROOT by the upgrade, or every installer it runs
// exits on its own root check and the upgrade still reports success. That is not
// hypothetical: on the fleet's one bare-metal node with a non-root SSH user, an
// otherwise-clean upgrade logged "agent installer: not running as root -
// skipping" and left the agent behind. A container is already root, so the same
// code path looked fine everywhere else.
$upgrade_src = is_file($upgrade_php) ? file_get_contents($upgrade_php) : '';
check(strpos($upgrade_src, "\$root_prefix . 'bash ' . escapeshellarg(\$installers_runner)") !== false,
    'the upgrade runs the host installers with its root prefix',
    'without it, a node whose SSH user is not root silently skips every installer');

// A management node passes --enable-agent to every release it installs, since
// an older release's install.sh reads it; this one accepts it and goes on. The
// join it asks for is lodged BEFORE the host installers run, so the agent they
// start finds the request waiting.
$join_at       = strpos($install_src, 'agent_control.php" "--join=$MANAGEMENT_NODE_URL"');
$installers_at = strpos($install_src, '_plugin_installers_start.sh" "$SITENAME"');
check(strpos($install_src, '--enable-agent)') !== false,
    'install.sh accepts --enable-agent');
check($join_at !== false && $installers_at !== false && $join_at < $installers_at,
    'and asks to join before the host installers run');

section('The web user cannot write the code it runs (specs/read_only_tree.md)');

// The whole spec in one sentence: every file the PHP pool executes belongs to
// somebody else, and every file the pool writes is data nothing executes. These
// pin the two halves of the mechanism that makes it stick on a live box.

$fix_perms_src_s10 = $fix_perms_src;
$runner_s10        = file_get_contents($plugin_start);

// --- fix_permissions.sh: two sets ---------------------------------------
check(strpos($fix_perms_src_s10, 'TREE_OWNER="root"') !== false,
    'production mode gives the executable set to root');
check(strpos($fix_perms_src_s10, 'own_sweep 640 root:www-data "$CONFIG_DIR" -maxdepth 1 -type f -name \'*.php\'') !== false,
    'config/*.php is root:www-data, so the pool reads the file it includes and writes nothing');
check(strpos($fix_perms_src_s10, 'own_one "$CONFIG_DIR" 750 "${TREE_OWNER}:www-data"') !== false && strpos($fix_perms_src_s10, '"$SITE_ROOT/config"') !== false,
    'the config directory itself is 0750, so the pool cannot unlink Globalvars_site.php and leave another',
    'directory write is enough to replace a file the pool `require`s');
check(strpos($fix_perms_src_s10, 'own_sweep 770 www-data:www-data "${DATA_ROOTS[@]}"') !== false,
    'the data set is www-data:www-data 0770, mode then owner in one walk');
check(strpos($fix_perms_src_s10, "-not -perm 777") === false,
    'no mode is 777 in either mode any more',
    'dev used to sweep the whole tree to 777, uploads included');
check(strpos($fix_perms_src_s10, '-not -path "*/.git"') !== false,
    "a developer checkout's object store is not re-owned");

// A rollback restores the tree that failed to deploy's predecessor, and gives it
// its permissions the same way a deploy does. It used to chown www-data:user1
// and chmod -R 775 by hand: the pool owned the code it runs wherever user1
// existed, and the chown failed outright everywhere else.
$deploy_helper_src = file_get_contents(PathHelper::getIncludePath('includes/DeploymentHelper.php'));
check(preg_match('/function fixPermissions\(\$target_site\).*?fix_permissions\.sh.*?--production/s', $deploy_helper_src) === 1
    && strpos($deploy_helper_src, 'self::fixPermissions($target_site)') !== false,
    'a rollback sets the restored tree\'s permissions through fix_permissions.sh');
check(preg_match('/^[^*\n]*(chown -R|chmod -R|user1)/m', $deploy_helper_src) === 0,
    'and DeploymentHelper sets no owner or mode by hand, and names no user1',
    'comments and the version note excepted');

// --- the recorded tree owner --------------------------------------------
// The converger asserts ownership at a moment when public_html is owned by the
// pool — which is exactly when "who owns public_html" is the wrong question. So
// the answer is written down while it is known, and read back under guards.
check(strpos($fix_perms_src_s10, 'config/tree_owner') !== false
    && preg_match('/OWNER_NEW="\$\(mktemp .*\n.*> "\$OWNER_NEW"\n\s*chmod 644 "\$OWNER_NEW"\n\s*mv -fT "\$OWNER_NEW" "\$OWNER_FILE"/', $fix_perms_src_s10) === 1,
    'fix_permissions.sh records the tree owner in a file root makes, 0644, moved over the name and never written through it');
check(strpos($fix_perms_src_s10, '"$SITE_ROOT/config/tree_owner"') !== false
    && strpos($fix_perms_src_s10, 'PINNED=(') !== false
    && strpos($fix_perms_src_s10, '"$SITE_ROOT/config/tree_owner"') < strpos($fix_perms_src_s10, 'PINNED_DIRS=('),
    'and prunes it from the data sweep, which would otherwise make it group-writable',
    'a group-writable record is one the runner refuses');

// Nothing on the web side may write the record. This is the guard that keeps it
// from becoming a way in: a request kind or an admin page that could name the
// tree owner would let the pool name itself.
// The FILE, not the words. PluginManager::tree_owner_name() reads who owns
// public_html to tell an operator which account to install as, and the pages
// that print that command mention it — none of them touch the record.
// One reader is named: ReleaseCommit, which a root publish uses to run git as
// the account that owns the repository. Every line of it that names the record
// may only read it; a reader that gained a write would fail here like any file.
$tree_owner_readers = array('includes/ReleaseCommit.php');
// And one lister: SiteCensus names it among the files each machine keeps as its
// own, to leave it out of the count (B22). Its lines that name it are data and
// may call nothing at all.
$tree_owner_listers = array('includes/SiteCensus.php');
$php_writers = array();
foreach (array('includes', 'adm', 'utils', 'api', 'ajax', 'data', 'logic') as $dir) {
    $base = PathHelper::getIncludePath($dir);
    if (!is_dir($base)) continue;
    $it = tree_walk($base);
    foreach ($it as $f) {
        if (!$f->isFile() || substr($f->getFilename(), -4) !== '.php') continue;
        $src = (string)file_get_contents($f->getPathname());
        if (!preg_match('~[\'"]config/tree_owner|tree_owner[\'"]\s*\)~', $src)) continue;
        $rel = substr($f->getPathname(), strlen(PathHelper::getIncludePath('')));
        if (in_array(ltrim($rel, '/'), $tree_owner_listers, true)) {
            $calls = preg_grep('~\b[A-Za-z_][A-Za-z0-9_]*\s*\(~',
                preg_grep('~[\'"]config/tree_owner|tree_owner[\'"]\s*\)~', explode("\n", $src)));
            if (!$calls) continue;
        }
        if (in_array(ltrim($rel, '/'), $tree_owner_readers, true)) {
            $naming = preg_grep('~[\'"]config/tree_owner|tree_owner[\'"]\s*\)~', explode("\n", $src));
            $only_reads = true;
            foreach ($naming as $line) {
                if (!preg_match('~\bfile_get_contents\s*\(~', $line)
                    || preg_match('~\b(file_put_contents|fopen|touch|rename|unlink|copy|chmod|chown|chgrp|symlink|link|exec|shell_exec|system|passthru|proc_open|popen)\s*\(~', $line)) {
                    $only_reads = false;
                }
            }
            if ($only_reads) continue;
        }
        $php_writers[] = $f->getPathname();
    }
}
check(empty($php_writers),
    'no PHP names the config/tree_owner file except to read it in ReleaseCommit or list it in SiteCensus, so nothing on the web side can create or change it',
    implode(', ', $php_writers));

// --- the runner: assert, refuse, then run -------------------------------
// The reading of the record and the refusal itself live in _tree_trust.sh, so
// install_host_converger.sh reaches the identical answer when it decides whether
// to refresh the root timer's entry point. Two copies would drift, and the one
// that drifted looser would be the one that mattered.
$trust_src = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/_tree_trust.sh');
check($trust_src !== '', 'the shared trust helper ships in install_tools');
check(strpos($runner_s10, '. "${TOOLS_DIR}/_tree_trust.sh"') !== false,
    'the runner sources it');
check(strpos($runner_s10, 'refusing to run anything as root') !== false,
    'and runs nothing as root without it',
    'the check that says which installers may run is in that file');

// The refusal (installer_is_trusted) is defined above the lock block, where
// --remove-site can reach it, and reads TREE_OWNER, which bind_tree_owner sets.
// A tree the web user owns never gets that far: tree_refusal stops the run
// before the first line that reads the tree.
$assert_at  = strpos($runner_s10, "\nTREE_REFUSAL=\"\$(tree_refusal)\"\n");
$source_at  = strpos($runner_s10, '. "${TOOLS_DIR}/_tree_trust.sh"');
$refuse_at  = strpos($runner_s10, "\nbind_tree_owner\n");
check($assert_at !== false && $assert_at < $source_at, 'whose the tree is, is settled before a line of it is read');
check(preg_match('/chown(?! -h root:)/', preg_replace('/^\s*#.*$/m', '', substr($runner_s10, 0, (int)$source_at))) === 0
    && strpos($runner_s10, 'assert_tree_ownership') === false,
    'and no run gives the tree back to its owner: only a person does (--take-tree-back)');
check(strpos($runner_s10, 'installer_is_trusted()') !== false
    && strpos($runner_s10, 'joinery_file_is_trusted "$1" "${TREE_OWNER}"') !== false,
    'the refusal reads the bound tree owner');
// Where installers RUN: the core loop, and the --only branch. The
// CORE_INSTALLERS constant itself is declared at the top, beside the --only
// check that reads it, so it is not the anchor.
$core_at_s10 = strpos($runner_s10, 'for CORE_INSTALLER in ${INSTALLER_SET}; do');
$only_at_s10 = strpos($runner_s10, 'if [[ -n "${ONLY_INSTALLER}" ]]; then');
check($assert_at !== false && $refuse_at !== false && $core_at_s10 !== false && $only_at_s10 !== false
    && $assert_at < $refuse_at && $refuse_at < $core_at_s10 && $refuse_at < $only_at_s10,
    'the runner settles whose the tree is, then binds the owner the refusal reads, then runs installers',
    'running an installer before either check is running a script we cannot attribute');

// The stamp check's own section, not the first WHEN_CHANGED test in the file
// (the --only refusal at the top tests it too).
$stamp_at = strpos($runner_s10, '# --- Converge only when something changed (--when-changed)');
check($assert_at !== false && $stamp_at !== false && $assert_at < $stamp_at,
    'which is asked before the converge-when-changed early exit',
    'a tree the web user took since the last converge reports nothing changed');

check(strpos($trust_src, 'installer refused: ${path} owned by ${owner} mode ${mode}') !== false,
    'a refusal says which file, whose it is, and what mode it carries');
check(strpos($runner_s10, 'CONVERGE_OUTCOME="installer-refused"') !== false,
    'and the outcome reaches cache/host_converger.last, so the admin notice can report it');

// The three guards on the record, executed rather than pattern-matched. stat is
// shadowed so the fixture can carry any owner without the harness being root.
$runner_fn = '';
if (preg_match('/^joinery_tree_owner_record\(\) \{.*?^\}$/ms', $trust_src, $m)) {
    $runner_fn = $m[0];
}
check($runner_fn !== '', 'the record reader is findable');

// Outside the tree on purpose: this suite is about a tree the pool cannot
// write, and a test that needed to write it would be testing the opposite.
$scratch = sys_get_temp_dir() . '/joinery_s10_owner_' . getmypid();
@mkdir($scratch . '/config', 0700, true);

$reads_as = function (string $file_owner, string $file_mode, string $recorded)
        use ($runner_fn, $scratch): string {
    file_put_contents($scratch . '/config/tree_owner', $recorded . "\n");
    $script = $runner_fn . "\n"
        . 'stat() { echo ' . escapeshellarg($file_owner . ' ' . $file_mode) . '; }' . "\n"
        . 'joinery_tree_owner_record ' . escapeshellarg($scratch) . "\n";
    $path = $scratch . '/drive.sh';
    file_put_contents($path, $script);
    return trim((string)shell_exec('bash ' . escapeshellarg($path) . ' 2>/dev/null'));
};

// Guard 1 — root could have written it.
check($reads_as('www-data', '644', 'user1') === 'root',
    'a record the web user owns is ignored');
check($reads_as('root', '646', 'user1') === 'root',
    'an other-writable record is ignored');
check($reads_as('root', '664', 'user1') === 'root',
    'a group-writable record is ignored');

// Guard 2 — a real account, never the web user. This is the forgery that would
// pay: a record naming www-data makes the assertion a no-op on a tree the pool
// already owns, which is the one thing it exists to undo.
check($reads_as('www-data', '644', 'www-data') === 'root',
    'a record naming www-data is refused even when its owner matches the name');
check($reads_as('user1', '644', 'user1') === 'root',
    'a record is refused unless root owns it, even when its owner matches the name',
    'fix_permissions.sh writes it root:root and nothing else writes it, so any '
        . 'other owner is a forgery');
check($reads_as('root', '644', 'www-data') === 'root',
    'and refused when root owns it, because the name is the problem');
check($reads_as('root', '644', 'nosuchaccount_zz') === 'root',
    'a record naming an account that does not exist here is ignored');
check($reads_as('root', '644', '') === 'root',
    'an empty record is ignored');

// And the good case, or all of the above would pass by refusing everything.
check($reads_as('root', '644', 'root') === 'root', 'a root record reads as root');
$me = (string)(posix_getpwuid(posix_geteuid())['name'] ?? '');
if ($me !== '' && $me !== 'www-data') {
    check($reads_as('root', '644', $me) === $me,
        'a root-owned record naming a real account is trusted (' . $me . ')');

}

@unlink($scratch . '/config/tree_owner');
@unlink($scratch . '/drive.sh');
@rmdir($scratch . '/config');
@rmdir($scratch);

// --- the record is authoritative once written ----------------------------
// upgrade.php passes --production on every site it upgrades, developer checkout
// included. A mode read as an instruction rather than a default would hand the
// developer's tree to root at the next upgrade — which is what happened the
// first time this was built. Driven, not pattern-matched.
$derive_block = '';
$d_start = strpos($fix_perms_src_s10, 'TREE_OWNER=""');
$d_end   = strpos($fix_perms_src_s10, 'TREE_GROUP="$(id -gn "$TREE_OWNER")"');
if ($d_start !== false && $d_end !== false && $d_end > $d_start) {
    $derive_block = substr($fix_perms_src_s10, $d_start, $d_end - $d_start);
}
check($derive_block !== '', 'the owner derivation is findable');

$fp = sys_get_temp_dir() . '/joinery_s10_mode_' . getmypid();
@mkdir($fp . '/config', 0700, true);
@mkdir($fp . '/public_html', 0700, true);

$derives = function (string $mode, ?string $recorded) use ($derive_block, $fp): string {
    $recorded === null ? @unlink($fp . '/config/tree_owner')
                       : file_put_contents($fp . '/config/tree_owner', $recorded . "\n");
    $script = 'SCRIPT_DIR=' . escapeshellarg(dirname(PathHelper::getRootDir())
            . '/maintenance_scripts/install_tools') . "\n"
        . 'SITE_ROOT=' . escapeshellarg($fp) . "\n"
        . 'MODE=' . escapeshellarg($mode) . "\n"
        . 'YELLOW=""; NC=""; SUDO_USER="root"' . "\n"
        // The record's own stat has to read root:0644 or guard 1 refuses it;
        // public_html reads as whoever, which only the no-record path uses.
        . 'stat() { if [ "$3" = ' . escapeshellarg($fp . '/config/tree_owner')
            . ' ]; then echo "root 644"; else echo "root"; fi; }' . "\n"
        . $derive_block . "\n"
        . 'echo "$TREE_OWNER"' . "\n";
    $path = $fp . '/derive.sh';
    file_put_contents($path, $script);
    $out = (string)shell_exec('bash ' . escapeshellarg($path) . ' 2>/dev/null');
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen'));
    return (string)end($lines);
};

$me_acct = (string)(posix_getpwuid(posix_geteuid())['name'] ?? '');
if ($me_acct !== '' && $me_acct !== 'www-data' && $me_acct !== 'root') {
    check($derives('production', $me_acct) === $me_acct,
        '--production does not take a tree the record says belongs to someone else',
        'upgrade.php passes --production on every site, this checkout included');
    check($derives('dev', $me_acct) === $me_acct,
        '--dev agrees with the same record');
}
check($derives('dev', 'root') === 'root',
    '--dev does not take a node\'s tree off root either');
check($derives('production', null) === 'root',
    'with no record, --production records root');
check($derives('production', 'www-data') === 'root',
    'a record naming the web user is not a record',
    'believing it would leave the executable set writable by the pool');

@unlink($fp . '/config/tree_owner');
@unlink($fp . '/derive.sh');
@rmdir($fp . '/config');
@rmdir($fp . '/public_html');
@rmdir($fp);

section('Root holds the key it verifies packages against (specs/package_signing.md WP1)');

// Root installs nothing it cannot verify, and it verifies against
// config/release_verify_keys. Three things put the file there and one thing
// keeps it root's; each is pinned as text because a box that lacks the file
// refuses every install, which is safe and useless, and nobody sees that until
// a stranger's node cannot take a plugin.
$runner_wp1 = (string)file_get_contents($plugin_start);
$hostfiles_wp1 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_host_files.sh');
check(strpos($runner_wp1, '. "${TOOLS_DIR}/_host_files.sh"') !== false
    && strpos($runner_wp1, 'host_files_write_release_verify_keys "${SITE_ROOT}"') !== false,
    'the converger writes the key file on every tick, with the writer _site_init.sh shares');
$wrk = substr($hostfiles_wp1, (int)strpos($hostfiles_wp1, 'host_files_write_release_verify_keys() {'));
$wrk = substr($wrk, 0, (int)strpos($wrk, "\n}\n"));
check(strpos($wrk, 'agent_dist/manifest.json') !== false
    && strpos($wrk, 'signing_public_key') !== false,
    'from the agent bundle\'s manifest in the tree',
    'root-owned, installed by root, and the key the agent binary was built to verify against');
$app = substr($hostfiles_wp1, (int)strpos($hostfiles_wp1, '_host_files_append_key_lines() {'));
$app = substr($app, 0, (int)strpos($app, "\n}\n"));
check(strpos($app, 'grep -qxF "${line}" "${file}"') !== false
    && strpos($app, '>> "${file}"') !== false,
    'appending a key the file lacks, never replacing one',
    'a key from an earlier bundle survives a channel change');
check(strpos($wrk, '[[ "$(id -u)" == "0" ]] || return 0') !== false, 'and only as root');
check(strpos($app, 'chown root:root "${file}"') !== false && strpos($app, 'chmod 644 "${file}"') !== false,
    'root:root 0644: the pool reads it, only root changes which keys count');
// The release log (release_transparency D5, D6): the statement and log keys
// come from the same manifest, and the requirement switches on only once the
// node holds keys to check the log with, and never over a fork's opt-out.
check(strpos($wrk, 'config/release_statement_keys') !== false && strpos($wrk, 'config/transparency_log_keys') !== false
    && strpos($wrk, 'statement_keys') !== false && strpos($wrk, 'log_keys') !== false,
    'the statement and log key files are written from the bundle\'s statement_keys and log_keys');
check(strpos($wrk, '-s "${site_root}/config/release_statement_keys" && -s "${site_root}/config/transparency_log_keys"') !== false
    && strpos($wrk, '! -f "${site_root}/config/release_log_optional"') !== false,
    'release_log_required is created only once both key files hold a key, and never over release_log_optional');
check(strpos($wrk, 'rm ') === false && strpos($wrk, 'rm -') === false, 'and the writer never removes a file');

// B17: a fresh site installs its plugin bundle before the converger first
// runs, so the key has to be there already, or every package is refused.
$init_b17 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_init.sh');
$key_at_b17 = strpos($init_b17, 'host_files_write_release_verify_keys "$SITE_ROOT"');
$bundle_at_b17 = strpos($init_b17, 'php "$BUNDLE_TOOL" --bundle=');
check($key_at_b17 !== false && $bundle_at_b17 !== false && $key_at_b17 < $bundle_at_b17,
    'a fresh site writes the release key before it installs its plugin bundle (fleet spec B17)',
    'first boot installed the bundle before anything wrote the key; every package was refused');
$bm_key_b17  = strpos($install_src, 'write_release_verify_key "/var/www/html/${SITENAME}"');
$bm_init_b17 = strpos($install_src, '"$SCRIPT_DIR/_site_init.sh" "${INIT_ARGS[@]}"');
check($bm_key_b17 !== false && $bm_init_b17 !== false && $bm_key_b17 < $bm_init_b17,
    'a bare-metal install fetches a bundle-less tree\'s key before _site_init.sh');

check(strpos($install_src, 'write_release_verify_key() {') !== false
    && strpos($install_src, 'write_release_verify_key "/var/www/html/${SITENAME}"') !== false,
    'install.sh writes the key on a bare-metal install');
check(strpos($install_src, 'utils/upgrade?serve-verify-key=1') !== false,
    'fetching it from the upgrade server when the tree ships no bundle');
check(strpos($install_src, 'https://*) ;;') !== false
    && strpos($install_src, 'not fetched over plain http') !== false,
    'and never over plain http');
check(strpos($install_src, '[ -f "$keys_file" ] && return 0') !== false,
    'never replacing a file that is already there');
check(strpos($upgrade_src, "\$_GET['serve-verify-key']") !== false
    && strpos($upgrade_src, "glob(\$full_site_dir . '/maintenance_scripts/install_tools/release_keys/release/*.pub')") !== false,
    'upgrade.php serves the endpoint, from the keys its repository lists on the origin');
check(strpos($upgrade_src, "readKeys(\$full_site_dir . '/config/release_verify_keys')") !== false,
    'and from the keys it verifies against otherwise');

$fix_perms_wp1 = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/fix_permissions.sh');
check(strpos($fix_perms_wp1, '"$SITE_ROOT/config/release_verify_keys"') !== false
    && strpos($fix_perms_wp1, 'VERIFY_KEYS="$SITE_ROOT/config/release_verify_keys"') !== false,
    'fix_permissions.sh pins the key file root:root 0644 and prunes it from the config/ sweep',
    'the sweep would otherwise hand it to the web user 0770, and PackageSignature refuses such a file');

section('Root ignores the converger\'s test hooks (specs/package_signing.md review round 2, R1)');

// JOINERY_VERIFY_PACKAGE, JOINERY_VERIFY_KEYS, JOINERY_ACTIVE_PLUGINS and
// JOINERY_ACTIVE_PLUGINS_NOW let the gate point an unprivileged run at the real
// verifier, a throwaway key and a fixture's plugin lists. A root run - the timer, a container start, sudo -
// must use its own tool, its own key file and the database whatever the
// environment says: an environment variable is not something root takes
// orders from. The gate cannot run as root, so the refusal is pinned as text
// and executed with `id` shadowed.
// The runner has more than one block that runs only as root (the lock is
// taken under one), so the hook block is the one that mentions the hook.
$runner_r1 = (string)file_get_contents($plugin_start);
$hook_block = '';
if (preg_match_all('/^if \[\[ "\$\(id -u\)" == "0" \]\]; then\n(?:.*\n)*?^fi$/m', $runner_r1, $mm)) {
    foreach ($mm[0] as $block) {
        if (strpos($block, 'hook ignored') !== false) { $hook_block = $block; break; }
    }
}
check($hook_block !== '', 'the runner has a block that runs only as root and mentions an ignored hook');
foreach (array('JOINERY_VERIFY_PACKAGE', 'JOINERY_VERIFY_KEYS', 'JOINERY_ACTIVE_PLUGINS', 'JOINERY_ACTIVE_PLUGINS_NOW') as $hook) {
    check(strpos($hook_block, $hook) !== false, "it covers $hook");
}
check(strpos($hook_block, 'unset "${_hook}"') !== false, 'and unsets the hook rather than merely warning');
$block_at = strpos($runner_r1, $hook_block);
check($block_at !== false && $block_at < strpos($runner_r1, 'VERIFY_TOOL="${JOINERY_VERIFY_PACKAGE:-')
    && $block_at < strpos($runner_r1, 'if [[ -n "${JOINERY_ACTIVE_PLUGINS:-}" ]]; then'),
    'before any of them is read');

// Executed: the block alone, with `id` answering 0, drops every hook and says
// so once each; with `id` answering 1000, keeps them and says nothing.
$drive = function (string $uid) use ($hook_block): array {
    $script = 'id() { echo ' . escapeshellarg($uid) . '; }' . "\n"
        . 'JOINERY_VERIFY_PACKAGE=/x JOINERY_VERIFY_KEYS=/y JOINERY_ACTIVE_PLUGINS=z JOINERY_ACTIVE_PLUGINS_NOW=n' . "\n"
        . $hook_block . "\n"
        . 'echo "P=${JOINERY_VERIFY_PACKAGE:-} K=${JOINERY_VERIFY_KEYS:-} A=${JOINERY_ACTIVE_PLUGINS:-} N=${JOINERY_ACTIVE_PLUGINS_NOW:-}"' . "\n";
    $path = sys_get_temp_dir() . '/joinery_r1_' . getmypid() . '.sh';
    file_put_contents($path, $script);
    $out = (string)shell_exec('bash ' . escapeshellarg($path) . ' 2>&1');
    @unlink($path);
    return array('out' => $out, 'ignored' => substr_count($out, 'hook ignored'));
};
$as_root = $drive('0');
check(strpos($as_root['out'], 'P= K= A= N=') !== false, 'as root, every hook is dropped', $as_root['out']);
check($as_root['ignored'] === 4, 'and each is reported ignored, once', $as_root['out']);
$as_user = $drive('1000');
check(strpos($as_user['out'], 'P=/x K=/y A=z N=n') !== false, 'unprivileged, every hook is kept', $as_user['out']);
check($as_user['ignored'] === 0, 'and nothing is reported', $as_user['out']);

section('An upgrade verifies every archive before it deploys it (specs/package_signing.md WP2)');

// The one setting that became root code execution: `upgrade_source` names
// where an archive is fetched from, and nothing in the archive was checked.
// Now nothing leaves staging for the live tree until PackageSignature has
// said `signed` - the core, the deployment files the self-update copies, and
// every theme and plugin archive, each before anything reads it.
check(strpos($upgrade_src, "upgrade_verify_staged(\$stage_location, '', 'core archive')") !== false,
    'the core archive is verified as a whole after extraction');
$verify_core_at = strpos($upgrade_src, "upgrade_verify_staged(\$stage_location, '', 'core archive')");
$self_update_at = strpos($upgrade_src, '// SELF-UPDATE CHECK');
check($verify_core_at !== false && $self_update_at !== false && $verify_core_at < $self_update_at,
    'before the post-extract self-update copies any of it into live');
$resume_skip_ends_at = strpos($upgrade_src, '} // end if (!$resuming_after_self_update)');
$unpack_core_at = strpos($upgrade_src, 'DeploymentHelper::unpackArchive($file_download_location, $stage_location)');
check($resume_skip_ends_at !== false && $unpack_core_at !== false && $resume_skip_ends_at < $unpack_core_at && $unpack_core_at < $verify_core_at,
    'every run unpacks and verifies for itself, the re-run after a self-update too: only the download is skipped there');
// The early self-update (four files pulled out of the tarball before
// extraction) asked tar for utils/upgrade.php while the members are
// ./public_html/utils/upgrade.php, so it never copied anything; its check
// would have handed the verifier the wrong paths. Gone, not fixed: a copy out
// of an archive nobody has verified yet is the wrong shape either way.
check(strpos($upgrade_src, 'EARLY SELF-UPDATE') === false && strpos($upgrade_src, 'early_su_') === false,
    'there is no self-update before the whole archive has been extracted and verified');
check(strpos($upgrade_src, "upgrade_verify_staged(\$dir, 'public_html/' . \$target_subdir . '/' . \$name,") !== false,
    'each theme and plugin archive is verified after its own extraction');
check(strpos($upgrade_src, "'public_html/' . \$target_subdir . '/' . \$name, \$type . ' ' . \$name)") !== false,
    'with its listing required to describe exactly that directory');
check(strpos($upgrade_src, "upgrade_abort('Upgrade refused: the ' . \$label . ' did not verify'") !== false,
    'and any verdict but signed aborts the upgrade with the verdict');
check(substr_count($upgrade_src, "'includes/PackageSignature.php',") === 1,
    'the verifier travels in the self-update set, so a newer one lands before it is needed');

section('The database password never becomes a command line');

// argv is readable by every account on the box through ps, for as long as the
// process runs — and the host's ps lists container processes too, so a CMD that
// builds a psql command line leaks just as surely as the installer does. Worse,
// a --build-arg promoted to ENV puts the password in the IMAGE: docker inspect
// prints it and docker history keeps it, after the container is gone and
// wherever the image travels. Measured on a live image 2026-08-06: 7 layers.
// install.sh with comment lines removed. A local copy: the shared $install_exec
// is not built until further down this file, and reading it here would silently
// match against an empty string — every negative check would pass vacuously.
$install_nocomment = implode("\n", array_filter(
    explode("\n", $install_src),
    function ($line) { return strpos(ltrim($line), '#') !== 0; }
));

$dockerfile = $site_root . '/maintenance_scripts/install_tools/Dockerfile.template';
$df_src     = (is_file($dockerfile) ? file_get_contents($dockerfile) : '') . (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
check($df_src !== '', 'the Dockerfile template exists', $dockerfile);

// Strip comments; the rationale above each fix names the thing it removed.
$df_code = preg_replace('/^\s*#.*$/m', '', $df_src);
check(preg_match('/^\s*ARG\s+POSTGRES_PASSWORD/m', $df_code) === 0,
    'the password is not a build argument');
check(preg_match('/^\s*ENV\s+POSTGRES_PASSWORD/m', $df_code) === 0,
    'and is never baked into the image as an ENV');
// The SQL still names the password — it has to. What matters is how it reaches
// psql: on stdin through a shell builtin, never as a -c argument, which argv
// would expose. So look for a psql invocation that carries it, not for the
// password appearing at all.
check(preg_match('/psql[^\n|]*-c[^\n]*POSTGRES_PASSWORD/', $df_code) === 0,
    'the first-run ALTER USER does not put it in a psql command line');
check(strpos($df_code, 'ALTER USER postgres PASSWORD') === false && strpos($df_code, 'POSTGRES_PASSWORD is empty') === false,
    'the container sets no postgres password and needs none (root signs in by peer)');
check(strpos($df_code, 'pg_peer_converge "" 1') !== false && strpos($df_code, 'pg_admin_auth') !== false
    && strpos($df_code, './_site_init.sh "${SITENAME}" "" "${DOMAIN_NAME}" --docker-mode') !== false,
    'it puts the peer line in place, signs root in, and runs site init with no password');

check(strpos($install_nocomment, '--build-arg POSTGRES_PASSWORD') === false,
    'install.sh passes no password build argument');
// What first boot reads is no part of the container's environment, which the
// engine keeps for the container's life: it crosses as a root-only file put
// into the made container before it starts, read and deleted on first boot.
check(strpos($install_nocomment, '--env-file') === false && strpos($install_nocomment, 'site_engine run -d') === false
    && preg_match('/\s-e\s+"?\$?\{?JOINERY_/', $install_nocomment) === 0,
    'install.sh starts no site container with an environment of its own making');
$made_at  = strpos($install_nocomment, 'site_engine create "${RUN_ARGS[@]}" "joinery-$SITENAME"');
$given_at = strpos($install_nocomment, "tar -C \"\$INPUTS_STAGE\" --owner=0 --group=0 --numeric-owner --no-recursion -cf - etc/joinery etc/joinery/first_boot_inputs \\\n            | site_engine cp - \"\$SITENAME:/\"");
$start_at = strpos($install_nocomment, 'site_engine start "$SITENAME"');
$quiet_at = strpos($install_nocomment, 'if ! start_dormant_container "$SITENAME"');
check($made_at !== false && $given_at !== false && $start_at !== false && $quiet_at !== false
    && $made_at < $given_at && $given_at < $quiet_at && $quiet_at < $start_at,
    'the container is made, given the inputs file, and only then started, quiet or not');
check(preg_match('/chmod 600 "\$INPUTS_FILE"/', $install_nocomment) === 1
    && strpos($install_nocomment, 'INPUTS_STAGE="$(mktemp -d /tmp/joinery-inputs-XXXXXX)"') !== false
    && substr_count($install_nocomment, 'first_boot_stage_drop') === 6
    && strpos($install_nocomment, "trap 'new_site_rc=\$?; trap - EXIT; first_boot_stage_drop; ") !== false
    && strpos($install_nocomment, '[ -n "$(trap -p EXIT)" ] || trap first_boot_stage_drop EXIT') !== false,
    'that file is owner-only, in a folder of its own, and removed on every way out, the script\'s exit among them');
check(strpos($init_code_all = preg_replace('/^\s*#.*$/m', '', $site_init_src), 'unset ADMIN_PASSWORD JOINERY_ADMIN_PASSWORD') !== false
    && strpos($init_code_all, 'env -i PATH="$PATH" service cron start') !== false
    && preg_match('/^\s*service cron start/m', $init_code_all) === 0,
    'the admin password is dropped once set, and cron is started with none of the first boot\'s environment');
check(strpos($install_nocomment, "print_error \"Could not give the container its first boot's inputs; it was removed without starting.\"") !== false,
    'a container that could not be given them is removed, never started without them');
$init_code = preg_replace('/^\s*#.*$/m', '', $site_init_src);
$read_at = strpos($init_code, 'done < "$FIRST_BOOT_INPUTS"');
$conf_at = strpos($init_code, "\ncreate_config_file\n");
$gone_at = strpos($init_code, 'rm -f "$FIRST_BOOT_INPUTS"');
check(strpos($init_code, 'FIRST_BOOT_INPUTS="/etc/joinery/first_boot_inputs"') !== false
    && $read_at !== false && $conf_at !== false && $gone_at !== false && $read_at < $conf_at && $conf_at < $gone_at
    && strpos($init_code, 'export "${_input_name}=${_input#*=}"') !== false
    && preg_match('/(source|\.)\s+"?\$FIRST_BOOT_INPUTS/', $init_code) === 0,
    '_site_init.sh reads the file as data in a container and deletes it once the config is written');
check(strpos($df_code, "    fi && \\\n    { rm -f /etc/joinery/first_boot_inputs 2>/dev/null || : > /etc/joinery/first_boot_inputs || \\\n") !== false
    && strpos($init_code, 'rm -f "$FIRST_BOOT_INPUTS" 2>/dev/null || : > "$FIRST_BOOT_INPUTS"') !== false
    && strpos($install_nocomment, 'chmod 755 "$INPUTS_STAGE/etc/joinery"') !== false,
    'the start command removes it for a container whose site already existed; a file that cannot be removed is emptied and stops nothing, and its folder arrives as the container root\'s own');
check(strpos($install_nocomment, '--numeric-owner -cf - --no-recursion etc/joinery/sites --recursion "etc/joinery/sites/$site"') !== false
    && strpos($install_nocomment, 'chmod 755 "$stage/etc/joinery/sites"') !== false
    && preg_match('/\( set -o pipefail\s+tar -C "\$stage"/', $install_nocomment) === 1,
    'a quiet copy\'s state names the folder above it too, and a failed archive is not read as a copy that worked');
$spec_code = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_run_spec.sh');
check(strpos($spec_code, 'case "$e" in JOINERY_*=*|UPGRADE_SERVER=*|CLONE_FROM=*|CLONE_KEY=*) continue ;; esac') !== false,
    'a rebuild keeps nothing a first boot read from the old container\'s environment');
check(strpos($install_nocomment, 'JOINERY_DB_PASSWORD') === false && strpos($install_nocomment, 'POSTGRES_PASSWORD=%s') === false,
    'no database password reaches site init or a container env file');

// The array matters beyond secrecy: the old string was word-split, so a password
// containing a space shifted every argument after it and the domain landed in
// the password's slot.
check(preg_match('/local INIT_ARGS=\(/', $install_nocomment) === 1,
    'site-init arguments are an array, so a space in a value cannot shift them');

$init_sh  = $site_root . '/maintenance_scripts/install_tools/_site_init.sh';
$init_src = is_file($init_sh) ? file_get_contents($init_sh) : '';
check(strpos($init_src, 'pg_admin_auth') !== false && strpos($init_src, 'export PGPASSWORD="$PASSWORD"') === false,
    '_site_init.sh signs root in through _pg_admin.sh, holding no password of its own');


section('A site with no certificate is still reachable');

// The :443 vhost exists only when an origin cert does. If the :80 redirect to
// HTTPS is not gated on the SAME file, a site with no cert — --no-ssl, an IP,
// localhost, or an issue that failed — answers every request with a permanent
// redirect to a port serving nothing. install.sh states the opposite intent
// ("a missing cert means the site serves HTTP"), so this pins config to promise.
// Observed live 2026-08-06 on a --no-ssl install.
foreach ([
    'the bare-metal vhost' => $site_root . '/maintenance_scripts/install_tools/default_virtualhost.conf',
    'the proxy vhost'      => $site_root . '/maintenance_scripts/install_tools/default_proxy_vhost.conf',
] as $label => $path) {
    $src = is_file($path) ? file_get_contents($path) : '';
    check($src !== '', "{$label} exists", $path);

    // The redirect to https and the :443 block must be guarded by the same file.
    $guard = '<IfFile /etc/letsencrypt/live/{{DOMAIN_NAME}}/fullchain.pem>';
    check(substr_count($src, $guard) >= 2,
        "{$label} guards its redirect on the cert, not just its :443 block",
        'IfFile guards found: ' . substr_count($src, $guard));

    // Every unconditional redirect-to-https must sit inside such a guard. Walk
    // the file rather than pattern-match, so a new one added outside is caught.
    // A rule that names https only to a visitor who already arrived on it
    // (RewriteCond on %{HTTPS}, X-Forwarded-Proto or CF-Visitor) is not an
    // upgrade and reaches a port that is answering by construction; the
    // uploads fallback is one. Conditions attach to the next RewriteRule.
    $depth = 0;
    $ungated = [];
    $scheme_guarded = false;
    foreach (preg_split('/\R/', $src) as $n => $line) {
        $t = trim($line);
        if ($t === '' || $t[0] === '#') { continue; }
        if (stripos($t, '<IfFile') === 0)  { $depth++; continue; }
        if (stripos($t, '</IfFile') === 0) { $depth = max(0, $depth - 1); continue; }
        if (stripos($t, 'RewriteCond') === 0) {
            if (preg_match('~%\{HTTPS\} =on|X-Forwarded-Proto\} =https|CF-Visitor\} scheme":"https~', $t)) {
                $scheme_guarded = true;
            }
            continue;
        }
        if (stripos($t, 'RewriteRule') === 0) {
            if ($depth === 0 && !$scheme_guarded && preg_match('~https://~i', $t)) {
                $ungated[] = ($n + 1) . ': ' . $t;
            }
            $scheme_guarded = false;
        }
    }
    check(!$ungated, "{$label} has no redirect to https outside a cert guard",
        implode(' | ', $ungated));

    // The www alias has to land somewhere that answers, so it needs both halves.
    check(strpos($src, '<IfFile !/etc/letsencrypt/live/{{DOMAIN_NAME}}/fullchain.pem>') !== false,
        "{$label} sends www to http while there is no cert");
}


section('The installer asks for no extension the distro cannot supply');

// ext/imap left the PHP distribution in 8.4, so from 8.5 on there is no
// php{version}-imap to install. Naming it in the apt list does not degrade
// gracefully: apt refuses the whole batch, so every extension listed beside it
// goes missing too and the install stops there. Matched at the start of a line
// so the version history above can keep naming the package it dropped.
check(preg_match('/^\s*php[0-9.]*-imap\b/m', $install_src) === 0,
    'install.sh does not apt-install php-imap');

// The check above is only right while nothing needs the extension. If a future
// require adds it, the declared-dependency resolver installs it on its own and
// this section becomes the thing that is wrong.
$declares_imap = strpos(file_get_contents($site_root . '/public_html/composer.json'), 'ext-imap') !== false;
foreach (array_keys(harness_plugin_manifests($site_root . '/public_html/plugins')) as $manifest) {
    if (strpos(file_get_contents($manifest), '"imap"') !== false) { $declares_imap = true; }
}
check(!$declares_imap, 'and nothing in the tree declares it as a dependency');

// The one caller reads a delivered message back over IMAP. It has to say so
// before Step 1: the steps between send a real email and sleep out the delivery
// wait, and a run that cannot finish should spend neither.
$auth_src = file_get_contents($site_root . '/public_html/tests/email/auth_analysis.php');
// The brace form is the run-block guard; the form page carries an alternate-
// syntax one that would otherwise match first and prove nothing about the run.
$guard_at = strpos($auth_src, "if (!function_exists('imap_open')) {");
$send_at  = strpos($auth_src, 'Step 1:</strong> Sending test email');
check($guard_at !== false, 'the email auth tool checks for the extension');
check($guard_at !== false && $send_at !== false && $guard_at < $send_at,
    'and checks before it sends anything');
check(strpos($auth_src, 'Please install php-imap') === false,
    'without telling the operator to install a package that no longer exists');


section('Runtime paths name no PHP or PostgreSQL version');

// A pinned version in a path is drift with a delay on it: correct until the
// host moves, then wrong everywhere at once. These all run on every deployed
// node, so each is checked for the literal rather than for the fix — a future
// edit that reintroduces one fails here.

check($upgrade_src !== '', 'utils/upgrade.php is readable', $upgrade);

// The original bug: `service php8.3-fpm reload 2>/dev/null` on a host running
// anything else. stderr discarded, exit code unread, so the reload silently did
// not happen and opcache kept serving pre-upgrade code under a green upgrade.
check(preg_match('/php\d+\.\d+-fpm/', $upgrade_src) === 0,
    'upgrade.php names no PHP version when reloading FPM');
check(strpos($upgrade_src, 'function upgrade_find_fpm_service') !== false,
    'it resolves the service against what is installed instead');

// Resolving the name is only half of it. The failure mode was silence, so the
// reload has to be checked, and a host with no FPM at all has to be told apart
// from one where the reload failed.
if (preg_match('/\$fpm_service = upgrade_find_fpm_service\(\);.*?\n\t{3}\}\n/s', $upgrade_src, $m)) {
    $reload_body = $m[0];
} else {
    $reload_body = '';
}
check($reload_body !== '', 'the reload block is findable');
check(strpos($reload_body, '$fpm_return') !== false
    && strpos($reload_body, "if (\$fpm_return !== 0)") !== false,
    'the reload exit code is read rather than discarded');
check(strpos($reload_body, "out_alert('warning'") !== false,
    'and a failed reload warns instead of passing silently');
check(strpos($reload_body, "\$fpm_service === ''") !== false,
    'a host with no FPM is distinguished from a reload that failed');

// Both Dockerfile sites sit in the start command's && chain, so a path that
// does not resolve stops the container before Apache — the container never
// came up at all, with no message saying which path was wrong.
// Comment lines are excluded: the version log at the top records what each
// revision changed and naming the old literal there is the point of it.
$dockerfile_exec = implode("\n", array_filter(
    explode("\n", $dockerfile_src),
    function ($line) { return strpos(ltrim($line), '#') !== 0; }
));
check(preg_match('#/etc/postgresql/\d+/#', $dockerfile_exec) === 0,
    'Dockerfile.template names no PostgreSQL version in a config path');
check(preg_match('/php\d+\.\d+-fpm/', $dockerfile_exec) === 0,
    'and no PHP version in the fpm service it starts');
foreach ([
    'FATAL: root cannot sign in to PostgreSQL as postgres' => 'a database root cannot sign in to',
    'FATAL: no php-fpm init script under /etc/init.d' => 'a missing fpm service',
] as $needle => $label) {
    check(strpos($dockerfile_src, $needle) !== false,
        "{$label} stops the container with a message naming it");
}

// prepare and swap run the same command, so a glob matching nothing on both
// sides makes the swap report that no packages were lost while every PHP
// extension the site declared is in fact gone.
$migrate_sh  = $site_root . '/maintenance_scripts/sysadmin_tools/migrate_site_to_code_volumes.sh';
$migrate_src = is_file($migrate_sh) ? file_get_contents($migrate_sh) : '';
check($migrate_src !== '', 'migrate_site_to_code_volumes.sh is readable', $migrate_sh);
check(preg_match("/dpkg -l 'php\d+\.\d+-/", $migrate_src) === 0,
    'the installed-package probe is not pinned to one PHP version');

// The server setup is the largest of these: package names, the Apache module
// and conf, the fpm service, and the ini path all named one version. Comment
// lines are excluded for the same reason as the Dockerfile — the version log
// has to be able to say which version it stopped naming.
$install_exec = implode("\n", array_filter(
    explode("\n", $install_src),
    function ($line) { return strpos(ltrim($line), '#') !== 0; }
));
check(preg_match('/php\d+\.\d+/', $install_exec) === 0,
    'install.sh names no PHP version in a package, service, conf or path');
check(preg_match('#/etc/php/\d+\.\d+/#', $install_exec) === 0,
    'and no PHP version in an ini path');
check(strpos($install_src, 'detect_php_version()') !== false,
    'it detects one version and derives the rest from it');

// Both stops exist because both failures are silent. An empty version builds
// /etc/php//fpm/php.ini, which sed will not match and will not complain about;
// a version that installed but laid its ini elsewhere does the same. Either way
// the tuning is skipped and the setup reports success.
check(strpos($install_exec, 'Could not determine which PHP version to install') !== false
    && preg_match('/Could not determine which PHP version to install.*?exit 1/s', $install_exec) === 1,
    'an undetectable version stops the run rather than configuring an empty path');
check(preg_match('/Expected PHP configuration at.*?exit 1/s', $install_exec) === 1,
    'and so does an fpm ini that is not where the tuning writes');

// The floor is Ubuntu 26.04 (OpenSSL 3.5 carries the ML-KEM post-quantum
// sealing needs; specs/post_quantum_sealing.md R8), compared as a version so a
// later release passes and an older one is refused.
check(strpos($install_exec, 'dpkg --compare-versions "$os_version_id" ge 26.04') !== false
    && strpos($install_exec, '[ "$os_id" != "ubuntu" ]') !== false,
    'the OS gate admits Ubuntu 26.04 and every later release, compared as a version');
check(preg_match('/Ubuntu \(24\|26\)/', $install_exec) === 0,
    'and no fixed list of releases remains');

// The mail host provisioner names its own package. It runs on a box that
// already has PHP, so it reads the version off the interpreter it resolved.
$email_sh  = $site_root . '/public_html/plugins/mailbox/provisioning/install_email.sh';
$email_src = is_file($email_sh) ? file_get_contents($email_sh) : '';
check($email_src !== '', 'install_email.sh is readable', $email_sh);
$email_exec = implode("\n", array_filter(
    explode("\n", $email_src),
    function ($line) { return strpos(ltrim($line), '#') !== 0; }
));
check(preg_match('/php\d+\.\d+-/', $email_exec) === 0,
    'install_email.sh names no PHP version in its package list');
check(strpos($email_exec, '${PHP_BIN}" -r') !== false,
    'it reads the version from the interpreter it already resolved');


section('root signs in to PostgreSQL by peer, and the role has no password');

// The postgres role has no password (specs/postgres_superuser_peer_auth.md):
// root signs in over the socket by its Linux user, through one map. No trust
// line is ever written, so none can be left behind.
check(strpos($install_exec, 'local   all             postgres                                peer map=joinery_admin') !== false,
    'install.sh writes the local postgres line as peer through the joinery_admin map');
check(preg_match('/^joinery_admin\s+root\s+postgres/m', $install_exec) === 1
    && preg_match('/^joinery_admin\s+postgres\s+postgres/m', $install_exec) === 1
    && preg_match('/^joinery_admin\s+(?!root|postgres)\S+/m', $install_exec) === 0,
    'and its map lets root and the postgres user act as postgres, nobody else');
check(strpos($install_exec, '\\1trust') === false
    && strpos((string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_pg_admin.sh'), 'trust') === false,
    'nothing flips the postgres line to trust');
check(strpos($install_exec, "ALTER ROLE postgres PASSWORD NULL;") !== false,
    'install.sh server leaves the postgres role with no password');
check(preg_match('/root could not sign in to PostgreSQL as postgres by peer\..*?exit 1/s', $install_exec) === 1,
    'and an install where root cannot sign in by peer stops');
check(strpos($install_exec, 'read -rs POSTGRES_PASSWORD') === false && strpos($install_exec, 'Please enter a password for PostgreSQL') === false,
    'nobody is asked for a postgres password');
$pg_admin_sh = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_pg_admin.sh');
check(strpos($pg_admin_sh, 'pg_peer_gate_holds') !== false && strpos($pg_admin_sh, 'dbpassword${sfx}') !== false,
    'a machine is switched over only when no site config still signs in as postgres with a password, either pair');
check(strpos($pg_admin_sh, '_pg_set_postgres_line "$hba" "$old"') !== false,
    'a refused proof puts the earlier line back');

// One variable feeds the generated rules, so they cannot name different
// methods. md5 is what that variable replaced: password_encryption has
// defaulted to scram-sha-256 since PG 14 and an md5 line accepts a SCRAM
// verifier, so the word was doing nothing — and PG 18 deprecates it.
check(strpos($install_exec, 'PG_AUTH_METHOD="scram-sha-256"') !== false,
    'the auth method is declared once');
check(preg_match('/^\s*(local|host)\s+\S+\s+\S+.*\bmd5\s*$/m', $install_exec) === 0,
    'and no generated pg_hba rule names md5');


section('A connection attempt can be attributed to a source');

// PostgreSQL logs failed logins and not successful ones, and the packaged
// log_line_prefix carries no client address. A box found under attack could
// therefore say how many attempts it refused but not whether any had worked —
// which is the only question worth asking. Both halves are set at install.
check(strpos($install_exec, 'log_connections = on') !== false,
    'install.sh turns on connection logging');
check(strpos($install_exec, '%h') !== false
    && preg_match("/log_line_prefix = '[^']*%h/", $install_exec) === 1,
    'and puts the client address in every session line');

// A drop-in, not a sed. log_line_prefix ships uncommented and already set, so a
// sed written against the commented form matches nothing and reports success —
// the same silent no-op this file guards against everywhere else.
check(strpos($install_exec, 'conf.d/10-joinery-logging.conf') !== false,
    'written as a conf.d drop-in rather than an edit of postgresql.conf');
check(preg_match('/sed -i.*log_line_prefix/', $install_exec) === 0,
    'and never by seding a line the package may already have set');

// A drop-in in a directory nothing includes is worse than no drop-in: it reads
// as configured. Ubuntu ships the include, so this only fires on a distro that
// does not — but it fires rather than silently doing nothing.
check(strpos($install_exec, "include_dir = 'conf.d'") !== false
    && preg_match('/if ! grep -qE.*include_dir/', $install_exec) === 1,
    'and the include is added when the packaged config lacks it');

// The postmaster runs as postgres, not as whoever ran the installer, and every
// file created here takes its mode from that caller's umask. Under 0077 the
// drop-in lands 0600 root:root and PostgreSQL REFUSES TO START — the install
// then dies at the next psql with a socket error that names nothing about
// permissions. Reproduced on a live container 2026-08-06: 0600 leaves the
// cluster down, 0644 brings it up. So the modes are stated, never inherited.
check(preg_match('~host_files_owner_write \$\{PG_CONFIG_DIR\}/conf\.d/10-joinery-logging\.conf 644 <<~', $install_exec) === 1,
    'the logging drop-in is given an explicit mode, not the caller umask');
// A cluster made after the install (pg_upgradecluster) gets the same file from
// housekeeping, through _host_files.sh. Two writers, one text: a setting
// changed in one and not the other would make a server's logging depend on
// which of them wrote its file.
$logging_text = function ($source, $end) {
    return preg_match('~10-joinery-logging\.conf 644 << \'EOF\'[^\n]*\n(.*?)\nEOF\n~s', $source, $m) === 1 ? $m[1]
        : (preg_match('~host_files_write_pg_logging\(\) \{\n\s*host_files_owner_write "\$1" << \'' . $end . '\'\n(.*?)\n' . $end . '\n~s', $source, $m) === 1 ? $m[1] : null);
};
$logging_install = $logging_text((string)file_get_contents($tools_dir . '/install.sh'), 'EOF');
$logging_shared  = $logging_text((string)file_get_contents($tools_dir . '/_host_files.sh'), 'PGLOG');
check($logging_install !== null && $logging_install === $logging_shared && strpos($logging_install, 'log_connections = on') !== false,
    'the installer and housekeeping write the same connection logging file, line for line');
$owner_write_src = (string)file_get_contents($tools_dir . '/_host_files.sh');
check(strpos($owner_write_src, 'mkdir -m 755 "$3"') !== false && strpos($owner_write_src, 'chmod "$2" "$1.joinery-new"') !== false,
    'and so is conf.d, which the writer makes 755 itself, and every file it writes');

// pg_hba.conf escapes this today only because the package created it first and
// tee keeps an existing file's mode. That is luck, not design: on a layout where
// it does not already exist the same 0600 root:root stops the server dead.
check(preg_match('~host_files_owner_write \$\{PG_CONFIG_DIR\}/pg_hba\.conf 640 <<~', $install_exec) === 1,
    'pg_hba.conf states its mode rather than inheriting whatever the write left');
check(preg_match('~chown[^\n]*\$\{?PG_CONFIG_DIR|chown[^\n]*"\$ident"|chown[^\n]*"\$hba"~', $install_exec . (string)file_get_contents($tools_dir . '/_pg_admin.sh')) === 0,
    'and its owner is the database user because that user wrote it: no chown, which follows a link to any file on the machine');

// The settings folder is the database user's, and so is every folder above it
// up to /etc/postgresql. Root writing, appending, removing or redirecting there
// follows a link that user planted, so no script does: every such act goes
// through host_files_owner_write / _read / _remove. This row is the tripwire;
// the gates that plant links are the proof.
$pg_root_writes_in = function ($pg_src, $pg_names) {
    $found = array();
    // A command continued over lines is one command.
    $pg_src = preg_replace('/\\\\\n\s*/', ' ', $pg_src);
    foreach (explode("\n", $pg_src) as $pg_line) {
        if (preg_match('/^\s*#/', $pg_line)) { continue; }
        // What a helper is handed is not the line's own act: cut the helper
        // and its arguments out, and judge what is left.
        $rest = preg_replace('~\b(host_files_owner_(?:read|write|remove|rmdir)|host_files_write_pg_logging|pg_settings_(?:sed|backup|fail))((?:\s+(?:"[^"]*"|\$\{[^}]*\}[^\s|;&<>]*|[^\s|;&<>]+))*)~', ' ', $pg_line);
        $name = '(?:\$\{?(?:' . $pg_names . ')\b|[^\s"\']*etc/postgresql)';
        $redirect = '~>>?\s*"?(?:\$\{FS_ROOT\})?' . $name . '~';
        $verb = '~\b(?:tee|cp|mv|ln|rm|mkdir|rmdir|chmod|chown|install|install_file|touch|truncate|cd|dd|sed\s+(?:-\S+\s+)*-\S*i\S*|sed\s+(?:-\S+\s+)*--in-place)\b[^|\n]*' . $name . '~';
        if (preg_match($redirect, $rest) || preg_match($verb, $rest)) {
            $found[] = trim($pg_line);
        }
    }
    return $found;
};
$pg_slice = function ($src, $from, $to) {
    $a = strpos($src, $from); $b = $a === false ? false : strpos($src, $to, $a);
    return ($a === false || $b === false) ? null : substr($src, $a, $b - $a);
};
$hk_src_pg = (string)file_get_contents($tools_dir . '/host_housekeeping.sh');
// In host_housekeeping.sh the two parts that work on a cluster's settings use
// short names (dir, conf); they are read apart so those names can be watched.
$pg_writers = array(
    'install.sh' => array((string)file_get_contents($tools_dir . '/install.sh'), 'PG_CONFIG_DIR'),
    '_pg_admin.sh' => array((string)file_get_contents($tools_dir . '/_pg_admin.sh'), 'hba|ident|pg_dir'),
    'tune_postgres_memory.sh' => array((string)file_get_contents(dirname($tools_dir) . '/sysadmin_tools/tune_postgres_memory.sh'), 'PG_CONFIG_DIR|DROPIN'),
    'host_housekeeping.sh section 5' => array($pg_slice($hk_src_pg, 'PG_ACCESS_FILE="${SITE_ROOT}/config/postgres_access.conf"', "\n# ---"), 'pg_dir|hba|conf|dropin|pg_logging'),
    'host_housekeeping.sh section 14' => array($pg_slice($hk_src_pg, 'PGS_JIT_NAME="joinery-jit.conf"', "\npostgresql_sandbox\n"), 'dir|3|PGS_JIT_NAME|gone_jit'),
);
$pg_root_writes = array(); $pg_unread = array();
foreach ($pg_writers as $pg_name => $pg_pair) {
    if (!is_string($pg_pair[0]) || strlen($pg_pair[0]) < 500) { $pg_unread[] = $pg_name; continue; }
    foreach ($pg_root_writes_in($pg_pair[0], $pg_pair[1]) as $pg_hit) { $pg_root_writes[] = $pg_name . ': ' . $pg_hit; }
}
check($pg_unread === array(), 'each script that works on a PostgreSQL settings folder is found and read', implode(', ', $pg_unread));
check($pg_root_writes === array(), 'no script writes or removes in a PostgreSQL settings folder as root: every such act goes through the owner helpers',
    implode(' | ', array_slice($pg_root_writes, 0, 6)));
// The row catches the forms a slip would take (reviewer2's list, 2026-12-21).
$pg_slips = array(
    'cat "${work}/${n}.jit" > "${dir}/conf.d/${PGS_JIT_NAME}"' => 'dir',
    'echo "include_dir = \'conf.d\'" >> "${conf}"' => 'conf',
    'host_files_owner_read "${hba}" | sed s/a/b/ > "${hba}"' => 'hba',
    'printf x > "${FS_ROOT}/etc/postgresql/18/main/pg_hba.conf"' => 'hba',
    'sed -E -i s/a/b/ "${hba}"' => 'hba',
    'sed --follow-symlinks -i s/a/b/ "$hba"' => 'hba',
    'mv "$tmp" "$hba"' => 'hba',
    'ln -sf /x "${dropin}"' => 'dropin',
    'rm -f "${pg_dir}/conf.d/99-joinery-local-only.conf"' => 'pg_dir',
    'install_file "${pg_dir}/conf.d/x.conf" "$tmp"' => 'pg_dir',
    'touch "$hba"' => 'hba', 'truncate -s 0 "$hba"' => 'hba',
    "cp a \\\n    \"\$hba\"" => 'hba',
    'cd "$PG_CONFIG_DIR" && echo x > pg_hba.conf' => 'PG_CONFIG_DIR',
    'chown postgres:postgres "$ident"' => 'ident',
    'rm -f -- "${gone_jit:?}"' => 'gone_jit',
    'rmdir "$(dirname "${gone_jit}")" 2>/dev/null || true' => 'gone_jit',
);
$pg_missed = array();
foreach ($pg_slips as $pg_line => $pg_n) { if ($pg_root_writes_in($pg_line, $pg_n) === array()) { $pg_missed[] = $pg_line; } }
$pg_fine = array('host_files_owner_read "${hba}" > "${hba_now}"', 'printf x | host_files_owner_write "${dropin}"', 'host_files_owner_write "${hba}" 640 < "${kept}"',
    'host_files_owner_remove "${dir:?}/conf.d/${PGS_JIT_NAME:?}"', 'cmp -s "${kept}" "${hba_now}"', 'rm -f -- "${kept:?}" "${hba_now:?}"');
foreach ($pg_fine as $pg_line) { if ($pg_root_writes_in($pg_line, 'hba|dropin|dir|PGS_JIT_NAME') !== array()) { $pg_missed[] = 'wrongly caught: ' . $pg_line; } }
check($pg_missed === array(), 'that row catches each form a slip would take, and leaves the helpers\' own lines alone', implode(' | ', $pg_missed));
// A script that names the settings folder and is not on this list has not been
// looked at. reads: it only reads there. writes: it is one of the five above.
$pg_known = array(
    'maintenance_scripts/install_tools/install.sh' => 'writes', 'maintenance_scripts/install_tools/_pg_admin.sh' => 'writes',
    'maintenance_scripts/install_tools/host_housekeeping.sh' => 'writes', 'maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh' => 'writes',
    'maintenance_scripts/install_tools/_host_files.sh' => 'the helpers',
    'maintenance_scripts/install_tools/joinery_data_root.sh' => 'reads', 'maintenance_scripts/install_tools/site_db_role.sh' => 'reads',
    'maintenance_scripts/install_tools/_site_run_spec.sh' => 'reads', 'maintenance_scripts/install_tools/_site_start.sh' => 'reads',
    'maintenance_scripts/install_tools/_site_supervisor.sh' => 'reads', 'maintenance_scripts/sysadmin_tools/host_report.sh' => 'reads',
    'maintenance_scripts/sysadmin_tools/quiet_check.sh' => 'reads', 'maintenance_scripts/sysadmin_tools/rebase_site_container.sh' => 'reads',
    'maintenance_scripts/sysadmin_tools/remove_account.sh' => 'reads',
    'maintenance_scripts/sysadmin_tools/tune_php_fpm.sh' => 'reads', 'public_html/plugins/mailbox/provisioning/install_email.sh' => 'reads',
);
$pg_site_root = dirname(dirname($tools_dir)); $pg_new = array();
$pg_scan = tree_walk($pg_site_root . '/maintenance_scripts');
$pg_files = array();
foreach ($pg_scan as $pg_f) { if ($pg_f->isFile() && substr($pg_f->getFilename(), -3) === '.sh') { $pg_files[] = $pg_f->getPathname(); } }
foreach (glob($pg_site_root . '/public_html/plugins/*/provisioning/*.sh') as $pg_f) { $pg_files[] = $pg_f; }
foreach ($pg_files as $pg_f) {
    $pg_body = (string)file_get_contents($pg_f);
    if (strpos($pg_body, 'etc/postgresql') === false && strpos($pg_body, 'PG_CONFIG_DIR') === false) { continue; }
    $pg_rel = substr($pg_f, strlen($pg_site_root) + 1);
    if (!isset($pg_known[$pg_rel])) { $pg_new[] = $pg_rel; }
}
check($pg_new === array(), 'every script that names a PostgreSQL settings folder has been looked at and listed here as a reader or a writer', implode(', ', $pg_new));


section('The script reports the version it actually is');

// The help banner carried its own copy of the version and had drifted to 2.7
// while the file said 2.41. Nobody was lying; a second copy of a number just
// stops being updated. An operator diagnosing an install reads --help, believes
// they are running a script from many releases ago, and goes looking for a
// missing feature that is right there. So the banner is derived, and the way it
// is derived is pinned here.
check(preg_match('/echo "Joinery Installation Script v\d/', $install_src) === 0,
    'the help banner states no literal version of its own');
check(preg_match('/echo "Joinery Installation Script v\$\{INSTALLER_VERSION\}"/', $install_exec) === 1,
    'it prints the derived one instead');
check(preg_match('/^INSTALLER_VERSION="\$\(sed .*#VERSION .*BASH_SOURCE\[0\]\}".*\)"$/m', $install_exec) === 1,
    'which is read from the newest #VERSION header in the file itself');

// The derivation is a sed over the running file, so a header reformat breaks it
// silently and the fallback prints the word unknown. Run it and compare: this
// is the one install.sh subcommand whose entire job is to print and exit.
$help_out  = array();
$help_code = 1;
exec('timeout 20 bash ' . escapeshellarg($install_sh) . ' --help 2>&1', $help_out, $help_code);
$help_text = implode("\n", $help_out);
preg_match('/^#VERSION ([0-9][0-9.]*)/m', $install_src, $header_version);
check($help_code === 0 && $help_text !== '',
    'install.sh --help runs and prints without provisioning anything');
check(!empty($header_version[1])
    && strpos($help_text, 'Joinery Installation Script v' . $header_version[1]) !== false,
    'and the version it prints is the one at the top of the file (' . ($header_version[1] ?? '?') . ')');
check(strpos($help_text, 'Script vunknown') === false,
    'the fallback did not fire, so the header is still in the shape sed expects');


section('No prompt can end the script by going unanswered');

// install.sh runs under set -e, and read returns 1 at EOF. A bare read is
// therefore a script that dies silently the moment stdin is not a terminal —
// observed 2026-08-06: `install.sh docker` under cloud-init stopped dead after
// "Docker is not installed", exit 1, nothing installed, nothing printed.
// Every prompt carries `|| true`, so EOF takes the prompt's default instead:
// [y/N] prompts refuse, [Y/n] prompts proceed. This is the class, not the
// instance — the check walks every read in the file.
$bare_reads = [];
foreach (preg_split('/\R/', $install_src) as $n => $line) {
    $t = ltrim($line);
    if ($t === '' || $t[0] === '#') { continue; }
    // Prompting reads only; `while read` loops consume pipelines, not the user.
    if (preg_match('/\bread\s+-[ps]/', $t) && strpos($t, '|| true') === false) {
        $bare_reads[] = ($n + 1) . ': ' . trim($t);
    }
}
check(!$bare_reads, 'every prompting read in install.sh survives EOF (`|| true`)',
    implode(' | ', $bare_reads));

// The first command of every scripted install also states the non-tty decision
// explicitly, so the transcript says what was decided and why.
check(preg_match('/elif \[ ! -t 0 \]; then/', $install_exec) === 1,
    'the Docker prompt has an explicit no-terminal branch');


section('Global flags mean the same thing in either position');

// The top-level parse loop breaks on the first non-flag argument, so
// `install.sh docker -y` used to reach do_docker_install with -y as an unread
// positional and ASSUME_YES=0 — compounding the bare-read defect into a silent
// no-op. Each subcommand now routes stray arguments through one setter, and an
// unknown flag is a stop, never a silent discard.
check(strpos($install_exec, 'consume_global_flag()') !== false,
    'one setter owns the global flags');
foreach (['docker', 'build-base', 'server', 'list'] as $sub) {
    check(preg_match('/Unknown option for ' . preg_quote($sub, '/') . '/', $install_src) === 1,
        "the {$sub} subcommand stops on a flag it does not know");
}
foreach (['do_docker_install', 'do_build_base', 'do_server_setup', 'do_list'] as $fn) {
    // -y after the subcommand reaches the same setter as -y before it.
    $body = null;
    if (preg_match('/^' . $fn . '\(\)\s*\{(.*?)^\}/ms', $install_src, $m)) {
        $body = $m[1];
    }
    check($body !== null && strpos($body, 'consume_global_flag') !== false,
        "{$fn} accepts trailing global flags");
}
// site has its own option loop; -y and -q are cases in it, and anything
// flag-shaped that is not a known option stops (bare "-" stays positional:
// it means auto-generate the password).
check(preg_match('/-q\|--quiet\)\s*\n\s*QUIET_MODE=1/', $install_src) === 1,
    'the site subcommand accepts trailing -q/--quiet');
check(preg_match('/Unknown option for site/', $install_src) === 1,
    'and stops on a flag its loop does not know');
// Docker takes no one-letter container name: site a once built its whole
// image and then failed at docker run. The site's database account takes less
// still, so every name the rule takes is tried on the script that makes it.
$name_rule = '^[a-z][a-z0-9_]{1,40}$';
foreach (array('a' => false, 'sa' => true, 'my_site_2' => true, 'my-site' => false, '2site' => false, 'MySite' => false, '-x' => false,
        str_repeat('s', 41) => true, str_repeat('s', 42) => false) as $name => $ok) {
    check((preg_match('/' . $name_rule . '/', $name) === 1) === $ok, "the site name rule " . ($ok ? 'takes' : 'refuses') . " '{$name}'");
    if ($ok) {
        $role_out = array();
        exec('bash ' . escapeshellarg(dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools/site_db_role.sh')
            . ' ' . escapeshellarg($name) . ' --print-sql 2>&1', $role_out, $role_rc);
        check($role_rc === 0, "and '{$name}' can have a database account of its own", implode(' ', array_slice($role_out, 0, 2)));
    }
}
check(strpos((string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/ManagedSiteDraft.php')),
    "const SITENAME_REGEX = '/" . $name_rule . "/D';") !== false,
    'the site forms and orders of a management node hold a name to the same rule');
check(strpos($install_src, '[[ "$SITENAME" =~ ' . $name_rule . ' ]]') !== false,
    'site refuses a name outside that rule before anything is installed');
// The test site beside a site is <name>_test, with an account of its own.
$role_sql = function (string $name): bool {
    exec('bash ' . escapeshellarg(dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools/site_db_role.sh')
        . ' ' . escapeshellarg($name) . ' --print-sql > /dev/null 2>&1', $none, $rc);
    return $rc === 0;
};
check(preg_match('/"\$WITH_TEST_SITE" = true \] && \[ "\$\{#SITENAME\}" -gt (\d+) \]/', $install_src, $m) === 1
    && $role_sql(str_repeat('s', (int)$m[1]) . '_test') && !$role_sql(str_repeat('s', (int)$m[1] + 1) . '_test'),
    'a site with a test site has a name its test site can have too');
// The StackScript makes the name from the domain: its own lines, run on domains.
$stack_src = (string)file_get_contents(dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools/linode_stackscript.sh');
preg_match('/^if \[ -n "\$DOMAIN" \]; then\n    SITENAME=.*?^SITENAME="\$\{SITENAME:0:41\}"$/ms', $stack_src, $m);
$made = array();
foreach (array('my-shop.example.com', '1shop.com', 'x.com', str_repeat('a', 60) . '.com', '9' . str_repeat('b', 60) . '.com', '') as $domain) {
    $made[] = trim((string)shell_exec('DOMAIN=' . escapeshellarg($domain) . ' LINODE_ID=1234567 bash -c ' . escapeshellarg(($m[0] ?? 'exit') . "\n" . 'printf %s "$SITENAME"')));
}
check(count(preg_grep('/' . $name_rule . '/D', $made)) === 6, 'and the name the StackScript makes from a domain is always one it takes', implode(', ', $made));
// A bare install's site name is the node slug the Install form derives from
// the display name; one character would be refused after the machine is made.
$form_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/views/admin/install_node_form.php'));
check(preg_match('/if \(strlen\(\$base_slug\) < 2\) \{\s*\$base_slug = \'node-\' \. \$base_slug;/', $form_src) === 1,
    'the Install form pads a one-character slug, so a bare install never gets a one-letter site name');
check(strpos($form_src, "trim(substr(trim(\$base_slug, '-'), 0, 45), '-') ?: 'node'") !== false,
    'and cuts a long one to fit the 50-character slug column with its collision suffix');


section('The health probe reports reachability, not liveness');

// The old probe requested http://localhost:PORT/ with Host: localhost, which
// the vhost's domain-gated redirect never matches. On a --no-ssl install whose
// every real request 301ed into a :443 vhost that did not exist, the installer
// printed "Site is responding with HTTP 200". The probe now carries the
// configured domain, and a redirect to a scheme the install did not configure
// is a failure, not a pass.
// The reach probe (name_reaches_here) is not a probe line: it fetches a nonce
// THROUGH the name on purpose, and asking by Host header would prove nothing
// about the path the CA takes.
// Both closing checks go through probe_site_front, which asks by Host header,
// and so does a dormant container copy's second ask, as a visitor with no look
// cookie, which must get the quiet 503 (specs/site_container_engine.md D9).
$probe_calls = preg_match_all('/^\s+probe_site_front "http/m', $install_exec);
check($probe_calls === 3, 'both install paths probe the site, and a dormant container copy asks again as a visitor', 'probe calls found: ' . $probe_calls);
$probe_lines = array_values(array_filter(
    preg_split('/\R/', $install_exec),
    function ($l) { return strpos($l, 'curl') !== false && strpos($l, '-D -') !== false
        && strpos($l, 'url_effective') === false; }
));
check(count($probe_lines) === 1, 'the site probe is one curl, in probe_site_front', 'probe lines found: ' . count($probe_lines));
foreach ($probe_lines as $l) {
    check(strpos($l, '-H "Host: $DOMAIN_NAME"') !== false,
        'the probe asks for the site by its configured domain', trim($l));
    check(strpos($l, '|| echo "000"') === false,
        'a failed probe reports 000 once, not twice', trim($l));
}
check(substr_count($install_exec, '"$LOCATION" == https://*') >= 2
    && substr_count($install_exec, '[ "$NO_SSL" = true ]') >= 2,
    'a redirect to https:// under --no-ssl is a recognized failure state');
// And it is a stop: waiting cannot fix configuration.
check(preg_match('/https:\/\/\* \]\] && \[ "\$NO_SSL" = true \]; then\n(.*\n){1,6}\s*exit 1/',
        $install_exec) === 1,
    'that state exits non-zero instead of retrying into a green summary');


section('The page cache is owned by the process that writes it');

// cache/ is a named volume, so nothing done at image build time can reach it;
// and a root-run step that writes there after the ownership sweep leaves
// cache/static_pages root's, so www-data can never write it and StaticPageCache
// logs "caching disabled" on every request, for the life of the install.
// update_database runs as www-data (specs/no_plugin_root.md B5), so it cannot
// take the directory for root; the directory is made and handed over before it.
$mkdir_pos = strpos($df_code, 'mkdir -p "/var/www/html/${SITENAME}/cache/static_pages"');
$updatedb_pos = strpos($df_code, 'update_database.php');
$chown_cache = 'chown -R www-data:www-data "/var/www/html/${SITENAME}/cache"';
$chown_cache_pos = strpos($df_code, $chown_cache);
check($mkdir_pos !== false, 'the container start command creates cache/static_pages');
check($chown_cache_pos !== false, 'and gives the cache tree to www-data');
check($updatedb_pos !== false
    && preg_match('/runuser -u www-data -- env -i \S[^\n]* php "\/var\/www\/html\/\$\{SITENAME\}\/public_html\/utils\/update_database\.php"/', $df_code) === 1,
    'update_database runs as www-data, so it cannot take the directory for root');
check($updatedb_pos !== false && $mkdir_pos !== false && $mkdir_pos < $updatedb_pos && $chown_cache_pos < $updatedb_pos,
    'the directory is made and handed over before update_database needs to write it');

// The directory the code reads is {site root}/cache/static_pages —
// public_html/cache was a different directory that nothing reads, created by
// the step that looked like it covered this.
check(strpos($site_init_src, 'mkdir -p "$SITE_ROOT/cache/static_pages"') !== false,
    '_site_init.sh creates the cache directory the code actually uses');
$init_code = preg_replace('/^\s*#.*$/m', '', $site_init_src);
check(strpos($init_code, 'public_html/cache') === false,
    'and no longer touches public_html/cache', 'a second cache directory is drift');

$fix_perms     = $site_root . '/maintenance_scripts/install_tools/fix_permissions.sh';
$fix_perms_src = is_file($fix_perms) ? file_get_contents($fix_perms) : '';
check($fix_perms_src !== '', 'fix_permissions.sh exists', $fix_perms);
// The sweep corrects only what is already wrong, so the assertion is on the
// find that owns the tree rather than on a blanket chown -R. What matters here
// is unchanged either way: the cache directory has to exist before the sweep
// runs, or it is never given to www-data and page caching silently stays off.
$fp_mkdir = strpos($fix_perms_src, 'mkdir -p "$SITE_ROOT/cache/static_pages"');
$fp_chown = strpos($fix_perms_src, 'own_sweep 770 www-data:www-data');
check($fp_mkdir !== false && $fp_chown !== false && $fp_mkdir < $fp_chown,
    'the permissions sweep guarantees the cache directory exists before it sweeps');


section('Exactly one writer per scheduled-task cron file');

// Two cron.d files ran the same runner — _site_init.sh's per-site file every
// minute and a generic Dockerfile one every five — colliding on every shared
// tick, with the runner's already-running guard as the only thing keeping it
// safe. One writer per environment: in a container the start command owns the
// file, because /etc/cron.d does not survive a rebuild and _site_init.sh only
// runs on first boot; on bare metal site_housekeeping.sh owns it, called by
// _site_init.sh and re-run by the host timer.
check(substr_count($df_code, 'process_scheduled_tasks.php') === 1,
    'the container start command writes exactly one scheduled-task cron entry',
    'found: ' . substr_count($df_code, 'process_scheduled_tasks.php'));
check(strpos($df_code, '/etc/cron.d/joinery-${SITENAME}') !== false,
    'and it is the per-site file');
check(strpos($df_code, '/etc/cron.d/scheduled-tasks') === false,
    'the generic file is not written at all');
$site_hk_src = (string)file_get_contents($tools_dir . '/site_housekeeping.sh');
check(strpos($site_init_src, '[ "$DOCKER_MODE" = true ] && SITE_HK_ARGS+=(--no-cron)') !== false
        && strpos($site_hk_src, 'if [[ "${NO_CRON}" == 1 || "${IN_CONTAINER}" == 1 ]]; then') !== false
        && strpos($site_hk_src, '[[ -f "${FS_ROOT}/.dockerenv" || -f "${FS_ROOT}/run/.containerenv" ]] && IN_CONTAINER=1') !== false
        && strpos($site_hk_src, 'CRON="${FS_ROOT}/etc/cron.d/joinery-${SITENAME}"') !== false,
    'the site\'s cron file is written only on bare metal: _site_init.sh passes --no-cron in a container, and site_housekeeping.sh never writes it inside one');


section('apt cannot ask a question mid-install');

// iptables-persistent asked "Save current IPv4 rules?" through debconf's
// readline fallback in the middle of a non-interactive run. The frontend is
// exported once for the whole script, so a new apt line cannot reintroduce the
// prompt — per-call prefixes protect exactly one line and rot.
$dfe_pos = strpos($install_exec, 'export DEBIAN_FRONTEND=noninteractive');
$first_apt = null;
foreach (['apt-get install', 'apt install', 'apt-get update', 'apt update'] as $needle) {
    $p = strpos($install_exec, $needle);
    if ($p !== false && ($first_apt === null || $p < $first_apt)) { $first_apt = $p; }
}
check($dfe_pos !== false, 'install.sh exports DEBIAN_FRONTEND=noninteractive globally');
check($first_apt !== null && $dfe_pos !== false && $dfe_pos < $first_apt,
    'and does so before the first apt call');


section('Upgrading a request to HTTPS does not throw away what was typed');

// A 301 or 302 makes the browser re-issue a redirected POST as a GET and drop
// the body, so a form submitted at the moment the scheme upgrade appears is
// swallowed in flight: no error, no action, back to the same page. It happened
// for real — a deferred certificate was issued between a login page loading
// over http and its form being submitted, and the credentials never arrived.
// 308 keeps the method and the body, with the same permanent semantics.
foreach ([
    'default_virtualhost.conf' => $site_root . '/maintenance_scripts/install_tools/default_virtualhost.conf',
    'default_proxy_vhost.conf' => $site_root . '/maintenance_scripts/install_tools/default_proxy_vhost.conf',
] as $label => $path) {
    $vhost_src = is_file($path) ? file_get_contents($path) : '';
    check($vhost_src !== '', "{$label} exists", $path);

    // Every scheme upgrade in the file, whatever its shape.
    $upgrades = [];
    if (preg_match_all('/RewriteRule[^\n]*https:\/\/[^\n]*/', $vhost_src, $rm)) {
        $upgrades = $rm[0];
    }
    check(!empty($upgrades), "{$label} redirects http to https");

    $body_losing = array_filter($upgrades, function ($rule) {
        return strpos($rule, 'R=301') !== false
            || strpos($rule, 'R=302') !== false
            || strpos($rule, 'R=permanent') !== false
            || strpos($rule, 'R=temp') !== false;
    });
    check(empty($body_losing),
        "{$label} upgrades the scheme without discarding a POST",
        empty($body_losing) ? 'all use 308' : 'body-losing rule: ' . implode(' | ', $body_losing));
}


section('A package prompt cannot kill an unattended install');

// The Linode Ubuntu image ships grub-pc/install_devices holding the literal
// string "multiselect" — the debconf template type where a device path belongs.
// The first grub-pc upgrade then tries to install a bootloader to /multiselect,
// fails, and aborts the whole install. DEBIAN_FRONTEND=noninteractive does not
// help: it suppresses the prompt, it does not supply the answer.
$grub_pos   = strpos($install_src, "grub-pc/install_devices");
$upgrade_pos = strpos($install_src, 'apt_update && apt upgrade -y');
check($grub_pos !== false, 'install.sh handles the grub-pc device answer');
check($grub_pos !== false && $upgrade_pos !== false && $grub_pos < $upgrade_pos,
    'and does so before the upgrade that would trip over it',
    'after the upgrade is after the failure');

// Clearing the bogus value is the part that works. install_devices_empty alone
// does not: the postinst consults it only when the list is empty, and the
// corrupt string is not empty. Verified on a box in the failed state.
check(strpos($install_src, "set grub-pc/install_devices ' | debconf-communicate") !== false,
    'by clearing the corrupt value, not only setting install_devices_empty');
check(strpos($install_src, 'install_devices_empty boolean true') !== false,
    'then recording that nowhere is the intended answer',
    'the host boots this guest; the guest has no boot sector to write');

// A real answer is a device path. Matching only the exact literal keeps a
// properly-partitioned box from being told to stop installing its bootloader.
check(strpos($install_src, '[ "$grub_devices" = "multiselect" ]') !== false,
    'and only when the value is exactly the leaked template type');


section('A request that matches no vhost reaches nothing');

// Apache answers anything no vhost claims from the main server, whose built-in
// DocumentRoot is /var/www/html — the directory holding every site's logs,
// config and maintenance scripts. That is reachable in practice, not in theory:
// mod_ssl is enabled from the start so the box listens on 443 immediately,
// while the site's :443 vhost exists only once a certificate does.
// specs/apache_no_cert_443_exposure.md. The block is _host_files.sh's, for
// server setup and for housekeeping on a machine already set up.
$unmatched_src = (string)file_get_contents($tools_dir . '/_host_files.sh');
check(strpos($install_src, 'host_files_unmatched_root >> /etc/apache2/apache2.conf') !== false
    && strpos($unmatched_src, 'DocumentRoot /var/www/unmatched') !== false,
    'the main server serves from a directory of its own',
    'not /var/www/html, which contains every site on the box');
check(preg_match('/<Directory \/var\/www\/unmatched>.*?Require all denied.*?<\/Directory>/s', $unmatched_src) === 1,
    'and that directory denies everything',
    'an empty directory today is not a guarantee about tomorrow');
check(strpos($install_src, 'mkdir -p /var/www/unmatched') !== false,
    'the directory is created before Apache is told to use it',
    'a missing DocumentRoot is a startup failure, not a fallback');

// Appended to a config file that survives re-runs of `install.sh server`.
check(strpos($install_src, "grep -q 'BEGIN joinery unmatched-request root'") !== false,
    'the block is written once however often server setup re-runs');

// Ubuntu's stock default IS a vhost, rooted at /var/www/html. While it is
// enabled it catches unmatched requests before the main server is reached, so
// the empty DocumentRoot would protect nothing. _site_init.sh disables it when
// a site is created; server setup has to disable it too, or a box that has had
// `install.sh server` run and no site yet is exposed in the gap.
check(preg_match('/a2dissite 000-default\.conf/', $install_src) === 1,
    'server setup disables the stock default vhost',
    'otherwise it, not the main server, answers unmatched requests');

// The two rejected alternatives, pinned so a later edit does not quietly adopt
// one: disabling 000-default does not help (the main server is not a vhost),
// and deferring the module means a certificate arriving later stops Apache from
// starting on an unknown SSLEngine directive.
check(preg_match('/^\s*a2enmod ssl\s*$/m', $install_src) === 1,
    'mod_ssl is still enabled unconditionally',
    'the fix is where the request lands, not whether the port is open');

// Comments that describe a fallback nobody implements are worse than no
// comments: this one is why the missing :443 vhost went unquestioned.
$ssl_srcs = $install_src
    . (is_file($site_root . '/maintenance_scripts/sysadmin_tools/setup_ssl.sh')
        ? file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/setup_ssl.sh') : '');
check(!preg_match('/falls back to (a )?self-signed|self-signed fallback/i', $ssl_srcs),
    'nothing claims a self-signed fallback that provision_origin_cert does not perform',
    'it tries HTTP-01, then DNS-01, then returns having issued nothing');


section('The generated keepalive actually launches the agent');

// Every other check on this file reads its SOURCE. That is why the following
// shipped: the keepalive closed every descriptor above stdio from inside its own
// script file, which closed the shell's own copy of that file, so it stopped at
// that line and never reached the launch. The regexes above all still passed —
// the marker was read, the launch line was present, the text looked right.
//
// Both restart paths run through this script (cron, and the installer's own
// start_agent), so a node whose agent exited was never restarted by anything.
// joinerydemo at 0.8.347: the agent self-updated, exited as designed, stayed
// down. Nothing but running the thing catches that, so this runs it.
$tmp = sys_get_temp_dir() . '/keepalive_' . bin2hex(random_bytes(4));
@mkdir($tmp, 0777, true);

// The stand-in agent's PROCESS NAME has to be unique to this run, because
// pgrep's namespace is the whole machine and this suite's directory is not.
// Two copies running at once — the db tier's parallel batch, or two agents
// testing on one dev box — otherwise both install a binary called `fake-agent`,
// and the second copy's liveness probe finds the FIRST copy's still-sleeping
// process, correctly decides an agent is already running, and skips the launch.
// Both launch assertions then fail for a reason that has nothing to do with the
// keepalive.
//
// Kept to 15 characters: Linux truncates comm there, and `pgrep -x` matches
// against comm, so a longer name would never match itself.
$fake_agent = 'fake-agent-' . bin2hex(random_bytes(2));

if (!preg_match('/cat > "\$SUPERVISE_PATH" <<\x27SUPERVISE\x27\n(.*?)\nSUPERVISE\n/s', $agent_src, $km)) {
	check(false, 'the keepalive body can be extracted from the installer', 'heredoc shape changed');
} else {
	// Point the generated script at a stand-in agent and temp markers. Only the
	// paths change; the launch mechanics under test are the shipped ones.
	$body = $km[1];
	$body = str_replace('/usr/local/bin/joinery-agent', $tmp . '/' . $fake_agent, $body);
	// Also retarget the liveness probe: this box runs its own agent, and the
	// unmodified probe would find it, correctly decide one is already running,
	// and skip the launch — making the test pass for the wrong reason.
	$body = str_replace('pgrep -x joinery-agent', 'pgrep -x ' . $fake_agent, $body);
	$body = str_replace('/etc/joinery-agent/joinery-agent.env', $tmp . '/agent.env', $body);
	$body = str_replace('/var/log/joinery-agent.log', $tmp . '/agent.log', $body);

	file_put_contents($tmp . '/keepalive.sh', $body);
	chmod($tmp . '/keepalive.sh', 0755);
	file_put_contents($tmp . '/agent.env', "");
	// Records that it ran, and which descriptors it inherited. The listing is
	// ls -l (targets, not bare numbers) because the observing shell parks its
	// OWN redirection descriptors at 10 and above - a bare number can never
	// distinguish those from a caller leak, but a target pointing at the
	// lockfile can only be inherited. Written aside and renamed into place: the
	// wait below polls for /fds, and a redirect creates the file before ls has
	// written a line, which read as "fds listing missing" under load.
	file_put_contents($tmp . '/' . $fake_agent,
		"#!/bin/sh\necho started > " . $tmp . "/ran\nls -l /proc/\$\$/fd > " . $tmp . "/fds.part 2>/dev/null\nmv " . $tmp . "/fds.part " . $tmp . "/fds\nsleep 2\n");
	chmod($tmp . '/' . $fake_agent, 0755);
	touch($tmp . '/lockfile');

	// pgrep must not find a stray process of this run's own name and skip the
	// launch. With a per-run name the only way this is false is a genuine
	// collision, which is worth failing on rather than working around.
	$pgrep_safe = (trim((string)shell_exec('pgrep -x ' . escapeshellarg($fake_agent) . ' 2>/dev/null')) === '');

	// Run it holding descriptors open, exactly as an upgrade holding the
	// .upgrade.lock does when it calls the host installers - including
	// descriptors NUMBERED 10 AND ABOVE, which an upgrade process easily
	// holds. Those are the regression case for a real outage class: POSIX sh
	// (dash) parses `exec 10>&-` as "run the program named 10", so the
	// keepalive's descriptor-closing launcher exited 127 before starting the
	// agent whenever any fd >= 10 was inherited. The outer shell here must be
	// bash for the same reason - dash cannot OPEN fd 10 either.
	shell_exec('bash -c ' . escapeshellarg(
		'exec 9<' . $tmp . '/lockfile 10<' . $tmp . '/lockfile 11<' . $tmp . '/lockfile'
		. ' 12<' . $tmp . '/lockfile 13<' . $tmp . '/lockfile; ' . $tmp . '/keepalive.sh') . ' 2>/dev/null');

	// WAITED FOR, NOT SLEPT THROUGH. The keepalive launches the agent with
	// `nohup ... &` and returns immediately, so how long the child takes to get
	// scheduled and write its markers is a property of the box, not of the code
	// under test. A fixed one-second sleep passed on an idle machine and failed
	// under the db tier's parallel batch — reporting "the generated script
	// exited before launching" about a launch that simply had not happened yet.
	// The stand-in writes /ran and then /fds, so /fds is the later of the two
	// and the one worth waiting on.
	$deadline = microtime(true) + 15;
	while (!file_exists($tmp . '/fds') && microtime(true) < $deadline) {
		usleep(50000);
	}

	check($pgrep_safe && file_exists($tmp . '/ran'),
		'the keepalive starts the agent when none is running',
		'the generated script exited before launching — check that nothing closes the descriptor '
		. 'the shell reads its own script from');

	// And the reason the descriptor closing exists at all: the launched agent
	// must NOT inherit the upgrade lock, or every later upgrade on that node is
	// refused by a lock whose holder is the agent.
	$fds_listing = file_exists($tmp . '/fds') ? file_get_contents($tmp . '/fds') : '';
	$leaked = array();
	foreach (preg_split('/\n/', trim($fds_listing)) as $fd_line) {
		if (strpos($fd_line, $tmp . '/lockfile') !== false) $leaked[] = trim($fd_line);
	}
	check($fds_listing !== '' && $leaked === array(),
		'the launched agent does not inherit the caller descriptors',
		$fds_listing === '' ? 'fds listing missing'
			: ($leaked ? 'inherited: ' . implode('; ', $leaked) . ' — fds 9-13 all point at the stand-in upgrade lock' : ''));
}

foreach (glob($tmp . '/*') as $f) { @unlink($f); }
@rmdir($tmp);

// ---------------------------------------------------------------------------
// The database password can be any string.
//
// It used to be "anything except ' " \ $ ` ! and newlines", which was the
// union of every alphabet the password was pasted into as code: a sed
// replacement, a PHP literal built by that sed, a double-quoted shell string
// handed to su -c, and a libpq connection string. Each hop now treats the
// password as data. These pins hold every hop, and the last one runs the
// config writer for real with a password made of the whole forbidden set.
// ---------------------------------------------------------------------------
section('Database password characters');

$config_writer = $site_root . '/maintenance_scripts/install_tools/_write_site_config.php';
$config_tpl    = $site_root . '/maintenance_scripts/install_tools/default_Globalvars_site.php';
$readme        = $site_root . '/maintenance_scripts/install_tools/INSTALL_README.md';
$dbconnector   = PathHelper::getIncludePath('includes/DbConnector.php');
$site_init_now = is_file($site_init) ? file_get_contents($site_init) : '';
$install_now   = is_file($install_sh) ? file_get_contents($install_sh) : '';
$df_now        = (is_file($dockerfile) ? file_get_contents($dockerfile) : '') . (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
$readme_md     = is_file($readme) ? file_get_contents($readme) : '';
$dbconn_src    = is_file($dbconnector) ? file_get_contents($dbconnector) : '';

check(is_file($config_writer), '_write_site_config.php ships with the install tools', $config_writer);
check(strpos($site_init_now, '_write_site_config.php') !== false,
	'_site_init.sh fills the site config through the PHP writer');
check(!preg_match('/sed[^\n]*PASSWORD/', $site_init_now),
	'_site_init.sh never passes the password through sed',
	'a sed replacement needs its own escaping and the result still has to parse as PHP');
// B3 (11-27): the config is readable by the web server, and the only database
// password a site init holds is the postgres superuser's. It never goes there;
// site_db_role.sh points the config at the site's own role.
check(strpos($site_init_now, 'JOINERY_CFG_PASSWORD') === false,
	'_site_init.sh hands no database password to the config writer');

check(!preg_match('/print_info "[^\n]*\$\{?POSTGRES_PASSWORD(?![A-Z_])/', $install_now),
	'install.sh never prints the password through echo -e');

// The driver: credentials as constructor arguments, so PDO quotes them for
// libpq. A password concatenated into the DSN has to avoid spaces, quotes
// and backslashes to survive the connection-string parse.
check($dbconn_src !== '' && !preg_match("/password=' \. /", $dbconn_src),
	'DbConnector passes the password as a PDO argument, not inside the DSN');

check($readme_md !== '' && stripos($readme_md, 'MUST NOT be used') === false
	&& strpos($readme_md, 'Password Character Restrictions') === false,
	'the install README no longer forbids any password character');
check($installation_md !== '' && stripos($installation_md, 'Forbidden characters') === false
	&& stripos($installation_md, 'forbid these characters') === false,
	'docs/installation.md no longer forbids any password character');

// And the writer itself, run for real: every once-forbidden character, plus
// a placeholder token, must come back byte-for-byte from the file it writes.
$awful = "a'b\"c\\d\$e`f!g h/i&j;k(l)m<n>o|p*q?r[s]t{u}v~w#x%y^z'{{SITE_NAME}}";
$cfg_tmp = sys_get_temp_dir() . '/joinery_cfg_' . getmypid();
@unlink($cfg_tmp);
$env = array(
	'JOINERY_CFG_SITENAME'       => 'demo',
	'JOINERY_CFG_DOMAIN'         => 'demo.example.com',
	'JOINERY_CFG_DEPLOY_ENV'     => 'baremetal',
	'JOINERY_CFG_PASSWORD'       => $awful,
	'JOINERY_CFG_SECRET_BOX_KEY' => base64_encode(random_bytes(32)),
);
$cmd = '';
foreach ($env as $k => $v) { $cmd .= $k . '=' . escapeshellarg($v) . ' '; }
$cmd .= 'php ' . escapeshellarg($config_writer) . ' ' . escapeshellarg($config_tpl) . ' ' . escapeshellarg($cfg_tmp) . ' 2>&1';
$writer_out = array();
$writer_rc = 1;
exec($cmd, $writer_out, $writer_rc);
check($writer_rc === 0 && is_file($cfg_tmp), 'the config writer writes the file', implode(' ', $writer_out));

$loaded = array();
if (is_file($cfg_tmp)) {
	$lint = array(); $lint_rc = 1;
	exec('php -l ' . escapeshellarg($cfg_tmp) . ' 2>&1', $lint, $lint_rc);
	check($lint_rc === 0, 'the written config parses as PHP', implode(' ', $lint));
	if ($lint_rc === 0) {
		$loader = new class { public $settings = array(); public function load($f) { include $f; return $this->settings; } };
		$loaded = $loader->load($cfg_tmp);
	}
}
check(isset($loaded['dbpassword']) && $loaded['dbpassword'] === '' && strpos((string)@file_get_contents($cfg_tmp), $awful) === false,
	'a password handed to the config writer never lands in the config (it is the superuser\'s)',
	isset($loaded['dbpassword']) ? 'dbpassword is ' . ($loaded['dbpassword'] === '' ? 'empty' : 'set') : 'no dbpassword loaded');
check(isset($loaded['dbname']) && $loaded['dbname'] === 'demo' && isset($loaded['webDir']) && $loaded['webDir'] === 'demo.example.com'
	&& isset($loaded['deployment_environment']) && $loaded['deployment_environment'] === 'baremetal',
	'the plain placeholders are filled');
check(isset($loaded['secret_box_key']) && $loaded['secret_box_key'] === $env['JOINERY_CFG_SECRET_BOX_KEY'],
	'the secret_box_key round-trips');

// Never overwrites: the file carries the secret_box_key.
$again = array(); $again_rc = 0;
exec($cmd, $again, $again_rc);
check($again_rc !== 0 && isset($loaded['secret_box_key']) && strpos((string)file_get_contents($cfg_tmp), $loaded['secret_box_key']) !== false,
	'the config writer refuses to overwrite an existing config');

// A kept config is not given this run's password either: site_db_role.sh
// connects with PGPASSWORD and rewrites the pair itself.
check(strpos($site_init_now, '/_set_site_config_password.php"') === false
	&& !is_file($site_root . '/maintenance_scripts/install_tools/_set_site_config_password.php'),
	'a kept config is never handed the postgres password');
@unlink($cfg_tmp);

// ---------------------------------------------------------------------------
// The install log is a contract with the node's agent.
//
// The install_report primitive (joinery-agent primitives/observe_install_report.go)
// reads how an install went off marker lines these scripts print. The lines are
// matched by exact string on the agent side, so a rewording here that reads
// better on the console silently turns a failed DNS step back into "unknown"
// on every node's Install Report. Both sides pin the same strings; the agent's
// own test pins its reader to them.
// ---------------------------------------------------------------------------
section('The install log carries the markers the agent reads');

// The handoff prints its headings through say(), which wraps them in === ===
// at run time, and reports the A record through $DID (created/updated). The
// source is read as the log will read.
$handoff_as_logged = preg_replace('/\bsay "([^"]*)"/', '=== $1 ===', $handoff_src);
$handoff_as_logged = str_replace('$DID', 'created', $handoff_as_logged) . "\n"
	. str_replace('$DID', 'updated', $handoff_as_logged);

$stackscript_markers = array(
	'=== Joinery first-boot install: ' => 'the wrapper stamps the start of the log',
	'=== Joinery is installed ===' => 'the handoff closes a finished install with the finished marker',
	'Install stopped. Nothing further will run.' => 'fail() prints the stopped marker',
	'DNS setup failed: ' => 'the handoff closing summary names a DNS failure with the failed marker',
	'A record $DID: ' => 'the handoff reports a written A record as created/updated',
	'Skipping DNS creation' => 'the handoff says when DNS creation is skipped',
);
foreach ($stackscript_markers as $marker => $why) {
	$where = $marker === '=== Joinery first-boot install: ' ? $wrapper_src : $handoff_src . "\n" . $handoff_as_logged;
	check(strpos($where, $marker) !== false, $why, 'marker: ' . $marker);
}
check(strpos($install_src, 'DNS setup failed: ${dns_reason}') !== false,
	'install.sh prints the failed marker when the installer hands it a failed DNS outcome');
check(strpos($install_src, 'No SSL certificate was issued') !== false,
	'install.sh prints the deferred-certificate marker');
check(strpos($install_src, 'Issued LE certificate for ') !== false,
	'install.sh prints the issued-certificate marker');

// The handoff hands the outcome to install.sh through one named variable, and
// install.sh reads exactly that name. A rename on one side is a wait reported
// as a wait again.
check(strpos($handoff_src, 'export JOINERY_DNS_OUTCOME="$DNS_OUTCOME"') !== false,
	'the handoff exports the DNS outcome for install.sh');
check(preg_match('/DNS_OUTCOME="failed: /', $handoff_src) === 1
	&& preg_match('/DNS_OUTCOME="written: /', $handoff_src) === 1
	&& preg_match('/DNS_OUTCOME="skipped: /', $handoff_src) === 1,
	'the handoff records failed, written and skipped outcomes');
check(strpos($install_src, '"${JOINERY_DNS_OUTCOME:-}" == failed:*') !== false,
	'install.sh treats a failed outcome as a failure, not a wait');
check(strpos($install_src, 'Point $DOMAIN_NAME at this server whenever you') !== false,
	'install.sh keeps the whenever-you-are-ready wording for a genuine wait');

// The other side of the contract, when the agent source is on this box: every
// marker the reader matches on must be one of the strings above.
$agent_reader = (getenv('JOINERY_AGENT_SOURCE') ?: '/home/user1/joinery-agent') . '/primitives/observe_install_report.go';
if (class_exists('AgentDistPublisher')) {
	$agent_reader = AgentDistPublisher::sourcePath() . '/primitives/observe_install_report.go';
}
if (is_file($agent_reader)) {
	$reader_src = file_get_contents($agent_reader);
	if (preg_match_all('/marker\w+\s*=\s*"([^"]+)"/', $reader_src, $rm)) {
		$all_scripts = $wrapper_src . "\n" . $handoff_as_logged . "\n" . $install_src;
		foreach ($rm[1] as $marker) {
			if ($marker === '[WARN]' || $marker === 'ERROR') {
				continue; // generic tokens, printed by print_warning/print_error and fail()
			}
			// The scripts interpolate ($DID, ${dns_reason}); compare the literal
			// prefix up to the first variable.
			$literal = preg_replace('/\$.*$/', '', $marker);
			check(strpos($all_scripts, $literal) !== false,
				"the agent's reader marker is printed by a script: " . $marker, $literal);
		}
	} else {
		check(false, 'the agent reader declares its markers as marker* constants', $agent_reader);
	}
} else {
	check(true, 'no agent source on this box — reader-side marker check not applicable', $agent_reader);
}

section('The vhost renderer adopts an old render and keeps an edited one');

// Two states on a box with no .rendered record, and the difference between them
// is an operator's work. Adopt the unedited older render — that is every box we
// ever installed, and refusing them all would mean AllowOverride None reached
// none of them. Never adopt a file carrying a line the template does not have.
$render_src = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/render_vhost.sh');
$render_fn = '';
if (preg_match('/^vhost_is_an_older_render\(\) \{.*?^\}$/ms', $render_src, $m)) {
    $render_fn = $m[0];
}
check($render_fn !== '', 'the adoption test is findable');
// The subset rule skips certbot's own insertions, so it needs that test too.
$certbot_fn = '';
if (preg_match('/^is_certbot_insertion\(\) \{.*?^\}$/ms', $render_src, $m)) {
    $certbot_fn = $m[0];
}
check($certbot_fn !== '', 'the certbot-insertion test is findable');
$render_fn = $certbot_fn . "\n" . $render_fn;

$vh = harness_scratch_dir('vhost_adopt');
@mkdir($vh, 0700, true);

$adopts = function (string $on_disk, string $candidate) use ($render_fn, $vh): bool {
    file_put_contents($vh . '/on_disk.conf', $on_disk);
    file_put_contents($vh . '/candidate.conf', $candidate);
    $script = $vh . '/drive.sh';
    file_put_contents($script, $render_fn . "\n"
        . 'vhost_is_an_older_render ' . escapeshellarg($vh . '/on_disk.conf')
        . ' ' . escapeshellarg($vh . '/candidate.conf') . "\n"
        . 'echo $?' . "\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null')) === '0';
};

$new_render = "<VirtualHost *:443>\n"
    . "    ServerName example.com\n"
    . "    DocumentRoot /var/www/html/s/public_html\n"
    . "    <Directory /var/www/html/s/public_html>\n"
    . "        AllowOverride None\n"
    . "        Require all granted\n"
    . "    </Directory>\n"
    . "    <Directory /var/www/html/s/static_files>\n"
    . "        AllowOverride None\n"
    . "        <FilesMatch \"\\.ph(?:ar|p|ps|tml|p[0-9])\$\">\n"
    . "            Require all denied\n"
    . "        </FilesMatch>\n"
    . "    </Directory>\n"
    . "</VirtualHost>\n";

// An older render: the same file with AllowOverride All and without the blocks
// this release added.
$older_render = "<VirtualHost *:443>\n"
    . "    ServerName example.com\n"
    . "    DocumentRoot /var/www/html/s/public_html\n"
    . "    <Directory /var/www/html/s/public_html>\n"
    . "        AllowOverride All\n"
    . "        Require all granted\n"
    . "    </Directory>\n"
    . "</VirtualHost>\n";

check($adopts($older_render, $new_render), 'an unedited older render is adopted',
    'AllowOverride All is ignored — flipping it is the point of the release');

// The same older render with one line an operator added.
$edited = str_replace("    ServerName example.com\n",
    "    ServerName example.com\n    ServerAlias www.example.com\n", $older_render);
check(!$adopts($edited, $new_render), 'a ServerAlias somebody added is not adopted',
    'overwriting it is how a re-render silently takes a site off a name it answers on');

$header = str_replace("</VirtualHost>\n",
    "    Header always set X-Frame-Options SAMEORIGIN\n</VirtualHost>\n", $older_render);
check(!$adopts($header, $new_render), 'an extra header is not adopted');

$redirect = str_replace("</VirtualHost>\n",
    "    Redirect /old /new\n</VirtualHost>\n", $older_render);
check(!$adopts($redirect, $new_render), 'a redirect an operator added is not adopted');

check($adopts($new_render, $new_render), 'a file identical to the render is adopted');

// The template carries a `#Version` line that changes every release, so a rule
// that compared comments would refuse every box on earth over a number in one.
$versioned = "#Version 2.00\n# an older explanation of what this file is for\n" . $older_render;
check($adopts($versioned, "#Version 2.04\n" . $new_render),
    'a comment that changed between releases is not an operator edit');
check(!$adopts(str_replace("</VirtualHost>\n", "    ServerAlias old.example.com\n</VirtualHost>\n", $versioned),
        "#Version 2.04\n" . $new_render),
    'but a directive under one still is');

// A file that cannot be read is not an older render (the redirect failing
// used to skip the loop and fall through to 'adopt').
$missing = (string)shell_exec('bash -c ' . escapeshellarg($render_fn . "\n" . 'vhost_is_an_older_render '
    . escapeshellarg($vh . '/no_such.conf') . ' ' . escapeshellarg($vh . '/candidate.conf') . '; echo $?') . ' 2>/dev/null');
check(trim($missing) === '1', 'a vhost that cannot be read is not adopted', trim($missing));

section('The vhost renderer adopts an exact render of any template we ever shipped');

// The fleet was rendered from template 2.00, and 2.04 changed redirect
// directives, so the line-subset rule above cannot adopt those boxes - and
// nobody has a shell on them. A vhost that is byte-for-byte what one of our
// own templates rendered to is ours with no guessing, so every template we
// shipped lives in vhost_history/ and the renderer tries each one first.
$tools_dir = dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools';
$history_dir = $tools_dir . '/vhost_history';
$history = glob($history_dir . '/default_virtualhost-*.conf') ?: array();
check(count($history) >= 7, 'vhost_history carries every shipped template (1.06 through 2.03)', count($history) . ' files');
// The proxy template's shipped versions too: a Docker host's vhosts were
// rendered from one of them, and the host timer's first render there has to
// adopt the file before it can apply 1.04's appended forwarding header.
$proxy_history = glob($history_dir . '/default_proxy_vhost-*.conf') ?: array();
check(count($proxy_history) >= 5, 'vhost_history carries every shipped proxy template (1.00 through 1.03)', count($proxy_history) . ' files');
$history = array_merge($history, $proxy_history);

$render_fn = '';
$match_fn = '';
if (preg_match('/^render_template\(\) \{.*?^\}$/ms', $render_src, $m)) { $render_fn = $m[0]; }
// The history is rendered whole (render_history), as it was rendered when shipped.
if ($render_fn !== '' && preg_match('/^render_history\(\) \{.*?^\}$/ms', $render_src, $m)) { $render_fn .= "\n" . $m[0]; }
if (preg_match('/^vhost_matches_history\(\) \{.*?^\}$/ms', $render_src, $m)) { $match_fn = $m[0]; }
check($render_fn !== '' && $match_fn !== '', 'the render and history-match functions are findable');
// render_template renders through the shared helper (_vhost_render.sh), as the
// script sources it.
$render_fn = (string)file_get_contents($tools_dir . '/_vhost_render.sh') . "\n" . $render_fn;
// The history match compares through the certbot-tolerant test, so it needs
// that and the insertion list alongside.
foreach (array('is_certbot_insertion', 'vhost_is_render_plus_certbot') as $needed) {
    if (preg_match('/^' . $needed . '\(\) \{.*?^\}$/ms', $render_src, $m)) { $match_fn = $m[0] . "\n" . $match_fn; }
}

$vh2 = harness_scratch_dir('vhost_history');
@mkdir($vh2, 0700, true);
$drive = function (string $on_disk_text) use ($render_fn, $match_fn, $vh2, $history_dir): string {
    file_put_contents($vh2 . '/disk.conf', $on_disk_text);
    $script = $vh2 . '/drive.sh';
    file_put_contents($script, "DOMAIN=example.org; SITENAME=site1; SITE_ROOT=/var/www/html/site1; SERVER_IP='*'; PORT=''\n"
        . $render_fn . "\n" . $match_fn . "\n"
        . 'vhost_matches_history ' . escapeshellarg($vh2 . '/disk.conf') . ' ' . escapeshellarg($history_dir) . "\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null'));
};
$render_old = function (string $template) {
    return str_replace(array('{{DOMAIN_NAME}}', '{{SITE_NAME}}', '{{SERVER_IP}}', '{{PORT}}'),
        array('example.org', 'site1', '*', ''), (string)file_get_contents($template));
};

foreach ($history as $template) {
    $name = basename($template);
    check($drive($render_old($template)) === $name, "an unedited render of $name is matched to it");
}
$two = $render_old($history_dir . '/default_virtualhost-2.00.conf');
check($drive(str_replace("ServerName example.org\n", "ServerName example.org\n        ServerAlias www.example.org\n", $two)) === '',
    'one added line and no template matches');
check($drive(str_replace('AllowOverride All', 'AllowOverride None', $two)) === '',
    'one changed directive and no template matches');
check($drive('') === '', 'an empty file matches nothing');

// A companion test site's vhost from before _vhost_render.sh carries the
// template's test-site host; it is still recognised as ours (reviewer2 D3).
$vh_comp = harness_scratch_dir('vhost_history_companion');
@mkdir($vh_comp . '/site1/config', 0700, true);
@mkdir($vh_comp . '/site1_test', 0700, true);
touch($vh_comp . '/site1/config/Globalvars_site.php');
file_put_contents($vh_comp . '/disk.conf', str_replace(array('{{DOMAIN_NAME}}', '{{SITE_NAME}}', '{{SERVER_IP}}', '{{PORT}}'),
	array('test.example.org', 'site1_test', '*', ''), (string)file_get_contents($history_dir . '/default_virtualhost-2.07.conf')));
file_put_contents($vh_comp . '/drive.sh', "DOMAIN=test.example.org; SITENAME=site1_test; SITE_ROOT=" . escapeshellarg($vh_comp . '/site1_test') . "; SERVER_IP='*'; PORT=''\n"
	. $render_fn . "\n" . $match_fn . "\n"
	. 'vhost_matches_history ' . escapeshellarg($vh_comp . '/disk.conf') . ' ' . escapeshellarg($history_dir) . "\n");
check(trim((string)shell_exec('bash ' . escapeshellarg($vh_comp . '/drive.sh') . ' 2>/dev/null')) === 'default_virtualhost-2.07.conf',
	'a companion test site\'s old render, test-site host and all, is matched to its template');
shell_exec('rm -rf ' . escapeshellarg($vh_comp));

// Every template up to 2.07 pinned the machine's first IP; the current one
// answers on any address (specs/site_copy.md B25). A box still carrying a
// pinned render is recognised through the address read off its own file, so
// the re-render can move it - and the current template names no address at
// all, so an IP change can never again leave a site answering on nothing.
$drive_at = function (string $on_disk_text, string $ip) use ($render_fn, $match_fn, $vh2, $history_dir): string {
    file_put_contents($vh2 . '/disk.conf', $on_disk_text);
    $script = $vh2 . '/drive_ip.sh';
    file_put_contents($script, "DOMAIN=example.org; SITENAME=site1; SITE_ROOT=/var/www/html/site1; SERVER_IP=" . escapeshellarg($ip) . "; PORT=''\n"
        . $render_fn . "\n" . $match_fn . "\n"
        . 'vhost_matches_history ' . escapeshellarg($vh2 . '/disk.conf') . ' ' . escapeshellarg($history_dir) . "\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null'));
};
$pinned = str_replace(array('{{DOMAIN_NAME}}', '{{SITE_NAME}}', '{{SERVER_IP}}', '{{PORT}}'),
    array('example.org', 'site1', '203.0.113.9', ''), (string)@file_get_contents($history_dir . '/default_virtualhost-2.07.conf'));
check(strpos($pinned, '<VirtualHost 203.0.113.9:443>') !== false, 'the 2.07 template in the history pins an address');
check($drive_at($pinned, '203.0.113.9') === 'default_virtualhost-2.07.conf',
    'a 2.07 render pinned to the machine\'s IP is recognised as ours, so the re-render moves it');
$current = (string)file_get_contents($tools_dir . '/default_virtualhost.conf');
check(strpos($current, '{{SERVER_IP}}') === false, 'the current bare-metal template has no address placeholder');
preg_match_all('/<VirtualHost\s+([^>]+)>/', $current, $hosts_at);
check(count($hosts_at[1]) > 0 && count(array_filter($hosts_at[1], function ($a) { return !preg_match('/^\*:(80|443)$/', $a); })) === 0,
    'every host in it answers on any address (*:80 or *:443)', implode(', ', $hosts_at[1]));
foreach (array('install_tools/install.sh', 'install_tools/_site_init.sh', 'sysadmin_tools/virtualhost_update_script.sh') as $renderer) {
    $src = (string)file_get_contents(dirname($tools_dir) . '/' . $renderer);
    check(strpos($src, '{{SERVER_IP}}') === false, "$renderer substitutes no address into a vhost");
}

// The adoption order: an exact history match is tried before the subset rule.
check(strpos($render_src, 'vhost_matches_history "${CONF}"') !== false
    && strpos($render_src, 'vhost_matches_history "${CONF}"') < strpos($render_src, 'elif vhost_is_an_older_render'),
    'the exact match is asked first, the subset rule second');

// And the rule is only about AllowOverride, not about every directive whose name
// happens to start the same way.
$over = str_replace("        AllowOverride All\n",
    "        AllowOverrideList Options\n        AllowOverride All\n", $older_render);
check(!$adopts($over, $new_render),
    'AllowOverrideList is an operator directive, not the flag this release flips');

array_map('unlink', glob($vh . '/*'));
@rmdir($vh);

section('Renewal never edits a vhost the renderer owns (specs/implemented/tls_and_origin_trust.md WP1a)');

// certbot's Apache installer adds an Include line to the domain's vhost on
// every renewal, so the file stopped matching the renderer's record and every
// later converge refused it. Three parts: install.sh issues with certonly and
// a deploy hook; the renderer heals the lineage's renewal conf so the edit
// never recurs; and certbot's known insertions count as not an operator edit.
$install_src = (string)file_get_contents($tools_dir . '/install.sh');
check(preg_match('/^\s*(if\s+)?certbot\s+--apache/m', $install_src) === 0,
    'install.sh never runs certbot --apache as the installer');
preg_match_all('/^\s*(?:if\s+)?certbot\s+(?!.*\bdelete\b)(.*?)(?:;\s*then)?\s*$/m', $install_src, $issues);
$issue_lines = array_filter($issues[0], function ($l) { return strpos($l, 'certonly') !== false || strpos($l, ' -d ') !== false; });
check(count($issue_lines) >= 2, 'both issuance paths are findable', count($issue_lines) . ' lines');
$all_certonly = true;
foreach ($issue_lines as $line) {
    if (strpos($line, 'certonly') === false) { $all_certonly = false; }
}
check($all_certonly, 'every certbot line that issues is certonly');
// The hook may sit on a continuation line, so look at the whole function.
$pfn = '';
if (preg_match('/^provision_origin_cert\(\) \{.*?^\}$/ms', $install_src, $m)) { $pfn = $m[0]; }
check($pfn !== '' && substr_count($pfn, "--deploy-hook 'systemctl reload apache2'") >= 2,
    'each issuance carries a deploy hook that reloads Apache, recorded as renew_hook for every renewal');

// The heal is the machine's (_host_files.sh, run by host_housekeeping.sh over
// every Apache lineage): render_vhost.sh healed only its own vhost's name, and
// never ran for a Docker host's proxy vhosts (fleet_ubuntu_2604_postgres_upgrade.md B23).
$host_files_src = (string)file_get_contents($tools_dir . '/_host_files.sh');
$housekeeping_src = (string)file_get_contents($tools_dir . '/host_housekeeping.sh');
$heal_fn = '';
$plus_fn = '';
if (preg_match('/^host_files_heal_renewal_conf\(\) \{.*?^\}$/ms', $host_files_src, $m)) { $heal_fn = $m[0]; }
if (preg_match('/^vhost_is_render_plus_certbot\(\) \{.*?^\}$/ms', $render_src, $m)) { $plus_fn = $m[0]; }
check($heal_fn !== '' && $plus_fn !== '', 'the heal and the certbot-tolerant comparison are findable');
check(strpos($housekeeping_src, 'done < <(host_files_heal_renewal_confs "${FS_ROOT}/etc/letsencrypt")') !== false,
    'housekeeping heals every lineage on the machine on every run');
check(preg_match('/^[[:space:]]*heal_renewal_conf(\(\)| )/m', $render_src) === 0,
    'and the renderer keeps no second copy of the rule');

$vh3 = harness_scratch_dir('vhost_certbot');
@mkdir($vh3 . '/renewal', 0700, true);
$renewal = $vh3 . '/renewal/example.com.conf';
file_put_contents($renewal, "# renew_before_expiry = 30 days\nversion = 2.9.0\n"
    . "archive_dir = /etc/letsencrypt/archive/example.com\n\n# Options used in the renewal process\n"
    . "[renewalparams]\naccount = abc\nauthenticator = apache\ninstaller = apache\n"
    . "server = https://acme-v02.api.letsencrypt.org/directory\n");
$run_heal = function () use ($heal_fn, $vh3, $renewal): string {
    $script = $vh3 . '/heal.sh';
    file_put_contents($script, $heal_fn . "\n"
        . 'host_files_heal_renewal_conf ' . escapeshellarg($renewal) . "\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>&1'));
};
$out1 = $run_heal();
$after1 = (string)file_get_contents($renewal);
check(preg_match('/^installer = None$/m', $after1) === 1, 'installer = apache becomes installer = None', $after1);
check(preg_match('/^renew_hook = systemctl reload apache2$/m', $after1) === 1, 'and a renew_hook that reloads Apache is added');
check(preg_match('/^\[renewalparams\]$/m', $after1) === 1 && strpos($after1, 'authenticator = apache') !== false,
    'everything else in the conf is untouched');
check(strpos($out1, 'installer = None') !== false, 'the run says what it changed');
$copies = glob($renewal . '.before-render.*');
check(count($copies) === 1, 'one copy of the original is kept beside it', count($copies) . ' copies');
check(!in_array(true, array_map(function ($c) { return substr($c, -5) === '.conf'; }, $copies), true),
    'and its name does not end in .conf, so certbot never reads it as a lineage');
$out2 = $run_heal();
check((string)file_get_contents($renewal) === $after1, 'a second run changes nothing');
check($out2 === '', 'and says nothing');
check(count(glob($renewal . '.before-render.*')) === 1, 'and keeps no second copy');
file_put_contents($renewal, str_replace('renew_hook = systemctl reload apache2', 'renew_hook = /usr/local/bin/mine', $after1));
$run_heal();
check(strpos((string)file_get_contents($renewal), 'renew_hook = /usr/local/bin/mine') !== false,
    'a renew_hook an operator set is theirs and is left alone');
unlink($renewal);
check($run_heal() === '', 'no renewal conf (no certificate yet) is not an error');

$plus = function (string $render, string $disk) use ($certbot_fn, $plus_fn, $vh3): bool {
    file_put_contents($vh3 . '/render.conf', $render);
    file_put_contents($vh3 . '/disk.conf', $disk);
    $script = $vh3 . '/plus.sh';
    file_put_contents($script, $certbot_fn . "\n" . $plus_fn . "\n"
        . 'vhost_is_render_plus_certbot ' . escapeshellarg($vh3 . '/render.conf') . ' ' . escapeshellarg($vh3 . '/disk.conf')
        . " example.com\necho \$?\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null')) === '0';
};
// The recorded render carries the same RewriteCond line certbot writes, so the
// comparison has to tolerate certbot's copy without stripping the render's.
$recorded = "<VirtualHost *:80>\n    ServerName example.com\n    RewriteEngine On\n"
    . "    RewriteCond %{SERVER_NAME} =example.com\n    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [END,NE,R=308]\n"
    . "</VirtualHost>\n<VirtualHost *:443>\n    ServerName example.com\n    SSLEngine on\n</VirtualHost>\n";
$with_include = str_replace("    SSLEngine on\n", "    SSLEngine on\n    Include /etc/letsencrypt/options-ssl-apache.conf\n", $recorded);
$with_both = str_replace("</VirtualHost>\n<VirtualHost *:443>",
    "    RewriteEngine on\n    RewriteCond %{SERVER_NAME} =example.com\n"
    . "    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [END,NE,R=permanent]\n</VirtualHost>\n<VirtualHost *:443>", $with_include);
check($plus($recorded, $recorded), 'a file identical to the record is ours');
check($plus($recorded, $with_include), 'the record plus certbot\'s Include line is ours');
check($plus($recorded, $with_both), 'the record plus the Include line plus certbot\'s redirect block is ours');
check(!$plus($recorded, $with_both . "    ServerAlias www.example.com\n"), 'the same file plus one unrelated line is not');
check(!$plus($recorded, str_replace("    SSLEngine on\n", '', $with_include)), 'a line of the record that is missing is an edit');
check(!$plus($recorded, str_replace("=example.com\n    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [END,NE,R=permanent]",
    "=other.example\n    RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [END,NE,R=permanent]", $with_both)),
    'certbot\'s RewriteCond for some other name is not certbot\'s for this one');
// The first-run subset rule tolerates the same lines.
$older_fn = '';
if (preg_match('/^vhost_is_an_older_render\(\) \{.*?^\}$/ms', $render_src, $m)) { $older_fn = $m[0]; }
$adopts_dom = function (string $on_disk, string $candidate) use ($certbot_fn, $older_fn, $vh3): bool {
    file_put_contents($vh3 . '/on_disk.conf', $on_disk);
    file_put_contents($vh3 . '/candidate.conf', $candidate);
    $script = $vh3 . '/sub.sh';
    file_put_contents($script, $certbot_fn . "\n" . $older_fn . "\n"
        . 'vhost_is_an_older_render ' . escapeshellarg($vh3 . '/on_disk.conf') . ' ' . escapeshellarg($vh3 . '/candidate.conf')
        . " example.com\necho \$?\n");
    return trim((string)shell_exec('bash ' . escapeshellarg($script) . ' 2>/dev/null')) === '0';
};
check($adopts_dom($with_both, $recorded), 'on a box with no record, an older render plus certbot\'s lines adopts');
check(!$adopts_dom($with_both . "    ServerAlias www.example.com\n", $recorded), 'and one unrelated line still does not');
check(strpos($render_src, 'if ! vhost_is_render_plus_certbot "${STATE}" "${CONF}" "${DOMAIN}"; then') !== false,
    'the recorded-render check is the certbot-tolerant comparison, so a box carrying the Include re-renders instead of waiting for a hand-apply');
check(strpos($render_src, 'vhost_is_render_plus_certbot "${rendered_old}" "${on_disk}" "${DOMAIN}"') !== false,
    'and so is the history match');
array_map('unlink', glob($vh3 . '/renewal/*'));
@rmdir($vh3 . '/renewal');
array_map('unlink', glob($vh3 . '/*'));
@rmdir($vh3);

section('fail2ban is configured by one installer, and a ban never lands on a proxy (specs/post_release_fleet_defects.md B2)');

// The inline recipe copied jail.conf to jail.local and appended a second
// [sshd]; fail2ban 1.0.2 refuses a repeated section, so the service was failed
// from install day on both 24.04 hosts and nothing re-ran a fix. One installer,
// three callers (install.sh, the host timer, the agent's recipe), and a proof.
$hk_path = $site_root . '/maintenance_scripts/install_tools/host_housekeeping.sh';
$hk_src  = is_file($hk_path) ? (string)file_get_contents($hk_path) : '';
check($hk_src !== '', 'host_housekeeping.sh ships beside install.sh');
$runner_hk = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
check(preg_match('/CORE_INSTALLERS="[^"]*host_housekeeping\.sh/', $runner_hk) === 1,
	'the runner lists it as a core installer, so the host timer runs it on every converge');
check(strpos($install_src, 'host_housekeeping.sh"') !== false,
	'install.sh calls the file');
check(strpos($install_src, 'cp /etc/fail2ban/jail.conf') === false,
	'install.sh no longer copies jail.conf to jail.local');
check(preg_match('/tee -a [^\n]*jail\.local/', $install_src) !== 1,
	'and never appends to jail.local');
check(preg_match('/tee -a [^\n]*fail2ban/', $hk_src) !== 1 && strpos($hk_src, 'jail.d/joinery-sshd.local') !== false,
	'the installer writes its jails as drop-ins under jail.d, whole, never appended');
check(strpos($hk_src, 'systemctl is-active --quiet fail2ban') !== false
	&& strpos($hk_src, 'fail2ban-client status sshd') !== false
	&& strpos($hk_src, 'FAILED=1') !== false,
	'it proves the service is active and the sshd jail answers, or exits non-zero');
check(strpos($hk_src, 'sshd -T') !== false && preg_match('/sed[^\n]*sshd_config|PasswordAuthentication (yes|no)/', $hk_src) !== 1,
	'sshd posture is reported from sshd -T and never changed');

// The Cloudflare range list: one file, two readers, pinned equal.
$ranges_file = PathHelper::getIncludePath(SessionControl::CLOUDFLARE_RANGES_FILE);
check(is_file($ranges_file), 'includes/cloudflare_ip_ranges.txt exists');
$php_ranges = SessionControl::cloudflare_edge_ranges();
check(count($php_ranges) >= 22, 'PHP reads the fifteen IPv4 and seven IPv6 ranges Cloudflare publishes', count($php_ranges));
// The installer's reader, run as the installer runs it.
$installer_read = shell_exec('grep -vE ' . escapeshellarg('^[[:space:]]*(#|$)') . ' ' . escapeshellarg($ranges_file) . ' | tr -d ' . escapeshellarg('[:blank:]'));
$sh_ranges = array_values(array_filter(explode("\n", (string)$installer_read), 'strlen'));
check($php_ranges === $sh_ranges, 'the PHP reader and the installer\'s reader see the same list', count($php_ranges) . ' vs ' . count($sh_ranges));
check(preg_match('/grep -vE \'\^\[\[:space:\]\]\*\(#\|\$\)\' "\$\{RANGES_FILE\}" \| tr -d \'\[:blank:\]\'/', $hk_src) === 1,
	'the installer reads the file with exactly that pipeline');
check(strpos($hk_src, 'public_html/includes/cloudflare_ip_ranges.txt') !== false, 'and from the same path');
$session_src = (string)file_get_contents(PathHelper::getIncludePath('includes/SessionControl.php'));
check(strpos($session_src, "'173.245.48.0/20'") === false && strpos($session_src, "'2606:4700::/32'") === false,
	'SessionControl carries no literal range of its own');
check(SessionControl::ip_is_cloudflare_edge('104.16.1.1') && SessionControl::ip_is_cloudflare_edge('2606:4700::1')
	&& !SessionControl::ip_is_cloudflare_edge('8.8.8.8') && !SessionControl::ip_is_cloudflare_edge('not an ip'),
	'the edge test still answers from the file');
foreach ($php_ranges as $r) {
	if (preg_match('~^([0-9a-fA-F:.]+)/(\d+)$~', $r, $m) !== 1 || @inet_pton($m[1]) === false) {
		check(false, 'every line is a CIDR', $r);
	}
}
check(strpos($hk_src, 'RemoteIPTrustedProxy ${range}') !== false
	&& strpos($hk_src, 'RemoteIPHeader X-Forwarded-For') !== false,
	'the installer trusts X-Forwarded-For from those ranges and nothing else on a bare-metal host');
check(strpos($hk_src, 'RemoteIPInternalProxy ${gw}') !== false
	&& strpos($hk_src, 'if [[ "${IN_CONTAINER}" == 1 ]]; then') !== false
	&& strpos($hk_src, '172.17.0.0/16') === false,
	'and the container\'s own gateways only inside a container, never a fixed bridge range');
check(strpos($hk_src, 'LogFormat "%a %l %u %t') !== false, 'the combined log format records the resolved client');

// The proxy vhost names the visitor its own mod_remoteip resolved; where that
// is not in force it appends its peer, so the container can walk the chain.
// What arrives in the container: tests/integration/forwarded_address_gate.sh.
$proxy_tpl = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/default_proxy_vhost.conf');
$names_visitor = "    <IfFile /etc/apache2/conf-enabled/joinery-remoteip.conf>\n    RequestHeader set X-Forwarded-For %{REMOTE_ADDR}s\n    </IfFile>\n"
	. "    <IfFile !/etc/apache2/conf-enabled/joinery-remoteip.conf>\n    RequestHeader append X-Forwarded-For %{REMOTE_ADDR}s\n    </IfFile>\n";
check(substr_count($proxy_tpl, $names_visitor) === 2 && substr_count($proxy_tpl, ' X-Forwarded-For %') === 4,
	'both proxy hosts set X-Forwarded-For to the visitor, and append to it only where joinery-remoteip.conf is not in force');
check(is_file($history_dir . '/default_proxy_vhost-1.03.conf'),
	'vhost_history carries proxy 1.03 so a Docker host\'s vhosts adopt before 1.04 is applied');
check(is_file($history_dir . '/default_proxy_vhost-1.04.conf'),
	'vhost_history carries proxy 1.04 so a Docker host\'s vhosts adopt before 1.05 is applied');
check(is_file($history_dir . '/default_proxy_vhost-1.05.conf') && is_file($history_dir . '/default_proxy_vhost-1.06.conf')
	&& is_file($history_dir . '/default_proxy_vhost-1.07.conf'), 'and proxy 1.05, 1.06 and 1.07');

// The gate exists and is declared, so the runner runs it.
$hk_gate = PathHelper::getIncludePath('tests/integration/host_housekeeping_gate.sh');
check(is_file($hk_gate) && strpos((string)file_get_contents($hk_gate), '@joinery-test') !== false,
	'the override-mode gate ships and is declared');

section('A host agent is born at the Docker install and nowhere else (specs/docker_host_agent.md)');

// The owner's rule, 2026-09-15: if the standard Docker install places the host
// agent, a hand catch-up on a box built before that is acceptable ONLY because
// there is no other normal moment it could arrive. This keeps that true: one
// caller of --siteless in the whole executable tree, inside install.sh's
// Docker-install step.
$siteless_callers = [];
foreach (array_merge(glob($tools_dir . '/*.sh'), glob(dirname($tools_dir) . '/sysadmin_tools/*.sh')) as $sh) {
    foreach (file($sh) as $ln => $line) {
        $bare = trim($line);
        if ($bare === '' || $bare[0] === '#') continue;
        if (strpos($line, 'install_agent.sh') !== false && strpos($line, '--siteless') !== false) {
            $siteless_callers[] = basename($sh) . ':' . ($ln + 1);
        }
    }
}
check(count($siteless_callers) === 1 && strpos($siteless_callers[0], 'install.sh:') === 0,
    'install_agent.sh --siteless has exactly one caller, in install.sh', implode(', ', $siteless_callers));
$docker_fn = substr($install_src, strpos($install_src, 'install_docker_host_agent() {'));
$docker_fn = substr($docker_fn, 0, strpos($docker_fn, "\n}\n"));
check(strpos($docker_fn, '"$SCRIPT_DIR/install_agent.sh" --siteless --dist-dir="$dist_dir"') !== false,
    'and that caller is the Docker install step, placing the agent from the tree it runs from');
check(substr_count($install_src, 'install_docker_host_agent "$MGMT_NODE_URL" "$NODE_NAME"') === 2,
    'which both branches of install.sh docker run (fresh Docker, Docker already present)');
check(strpos($docker_fn, 'joinery-agent join "${join_args[@]}"') !== false,
    'and joins the management node in the same run when one is named');
$bundle_at = strpos($docker_fn, 'joinery-agent bundle install "${bundle_args[@]}"');
check($bundle_at !== false && $bundle_at > strpos($docker_fn, '--siteless --dist-dir') && $bundle_at < strpos($docker_fn, 'joinery-agent join'),
    'and installs the release\'s own support bundle (with its release statement) between placing the agent and joining, so a host that never joins has its host converger');
check(strpos($docker_fn, 'bundle_args+=(--statement="$dist_dir/RELEASE_STATEMENT")') !== false,
    'the bundle goes with the release statement beside it, so a machine held to the public log can install it');
check(strpos($docker_fn, '&& systemctl is-active --quiet joinery-host-converger.timer; then') !== false,
    'the install says the host converger runs only when its timer is active');
// One plane-side class runs it, and hands no node a job: the live proof of
// agent words (fleet_security_patching WP7) installs its own throwaway build
// over SSH on a test server it made, as install.sh's Docker step does.
$siteless_allowed = ['AgentLiveProofRun.php'];
$php_callers = [];
foreach (tree_walk(PathHelper::getRootDir() . '/plugins/server_manager/includes') as $f) {
    if (substr((string)$f, -4) === '.php' && strpos((string)file_get_contents((string)$f), '--siteless') !== false
            && !in_array(basename((string)$f), $siteless_allowed, true)) {
        $php_callers[] = basename((string)$f);
    }
}
check(count($php_callers) === 0,
    'no plane-side job builder hands a node an install_agent.sh --siteless step', implode(', ', $php_callers));
$alp = (string)@file_get_contents(PathHelper::getRootDir() . '/plugins/server_manager/includes/AgentLiveProofRun.php');
check($alp !== '' && strpos($alp, 'createFromBuild') !== false && preg_match('/createFromBuild\([^;]*--siteless/s', $alp) !== 1
        && strpos($alp, "self::ssh(\$server, 'bash /root/live-proof/install_agent.sh --siteless") !== false,
    '  the one allowed, the live proof, runs it over SSH on its own test server and never as a node job');

section('A machine with no site converges through the bundle (specs/agent_tier1_recipes.md item 6b)');

// The Docker host had no agent and a fail2ban dead for five months; the eight
// container agents answered unknown. The recipe was designed to run on the
// host, and the host runs scripts from the support bundle, which carried the
// check (host_report.sh) and not the repair. These pins keep the two halves
// together: what the bundle carries, and what the runner does with it.
$bundle_src = (string)file_get_contents(PathHelper::getRootDir() . '/plugins/server_manager/includes/SupportBundlePublisher.php');
foreach ([
    'maintenance_scripts/install_tools/_plugin_installers_start.sh',
    'maintenance_scripts/install_tools/_tree_trust.sh',
    'maintenance_scripts/install_tools/host_housekeeping.sh',
    'maintenance_scripts/install_tools/install_host_converger.sh',
    'public_html/includes/cloudflare_ip_ranges.txt',
] as $bundled) {
    check(strpos($bundle_src, "'" . $bundled . "',") !== false,
        "the support bundle carries $bundled");
}
foreach (['install_parser_jail.sh', 'fix_permissions.sh', '_config_secrets.sh'] as $site_only) {
    check(strpos($bundle_src, "'maintenance_scripts/install_tools/$site_only'") === false,
        "and not the site installer $site_only (a site installer in the bundle would run on a machine with no site)");
}
// The agent's installer is carried, run only by name: the relay's first boot
// installs its unjoined agent with it (specs/security_fixes_on_relay_and_dns.md
// WP4). What keeps it from running on its own is the runner's host installer
// set, pinned below, which does not name it.
check(strpos($bundle_src, "'maintenance_scripts/install_tools/install_agent.sh'") !== false,
    'the support bundle carries install_agent.sh, which the relay first boot runs by name (security_fixes_on_relay_and_dns WP4)');
$runner_machine = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
check(preg_match('/^HOST_INSTALLERS="[^"]*install_agent\.sh/m', $runner_machine) === 0,
    '  and the runner never runs it as a host installer on a machine with no site');
check(preg_match('/^HOST_INSTALLERS="host_housekeeping\.sh host_swap\.sh render_vhost\.sh install_host_converger\.sh"$/m', $runner_machine) === 1,
    'the runner names the host installer set: housekeeping, the swap, its sites\' proxy vhosts and the host timer, nothing else');
foreach (array_merge(array('render_vhost.sh', '_vhost_render.sh', 'default_proxy_vhost.conf'),
		array_map(function ($f) { return 'vhost_history/' . basename($f); }, glob($tools_dir . '/vhost_history/default_proxy_vhost-*.conf') ?: array())) as $carried) {
	check(strpos($bundle_src, "'maintenance_scripts/install_tools/$carried',") !== false, "  and the bundle carries $carried, which the vhost render reads");
}
check(strpos($bundle_src, "'maintenance_scripts/install_tools/host_swap.sh'") !== false,
    'and the support bundle carries the swap installer a machine runs');
check(strpos($runner_machine, "\n" . 'HOST_PLUGIN_INSTALLERS="mail_apps/provisioning/install_mail_gateway.sh dns_filtering/provisioning/install_dns_server.sh"' . "\n") !== false,
	'a machine runs two plugin host installers too: the mail gateway, for its container sites, and a DNS server\'s update timer');
check(strpos($runner_machine, 'bash "${HOST_PLUGIN_PATH}" --machine "${SITE_ROOT}"') !== false
	&& strpos($runner_machine, 'installer_is_trusted "${HOST_PLUGIN_PATH}"') !== false,
	'  told --machine ROOT, and only once it passes the trust check every installer does');
$bundle_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/SupportBundlePublisher.php'));
foreach (array('public_html/plugins/mail_apps/provisioning/install_mail_gateway.sh',
		'public_html/plugins/mail_apps/provisioning/bin/mail-gateway-x86_64',
		'public_html/plugins/mail_apps/provisioning/bin/mail-gateway-aarch64',
		'public_html/plugins/dns_filtering/provisioning/install_dns_server.sh',
		'public_html/plugins/dns_filtering/provisioning/dns_server_update.sh',
		'public_html/plugins/dns_filtering/provisioning/scrolldaddy.env.example',
		'public_html/plugins/dns_filtering/provisioning/dns.json.example') as $carried) {
	check(strpos($bundle_src, "'" . $carried . "'") !== false, '  the support bundle carries ' . basename($carried));
}
check(strpos($runner_machine, 'MACHINE_ROOT_DEFAULT="/opt/joinery-agent/tree"') !== false,
    'rooted by default at the agent\'s verified bundle (bundle.go bundleRootDefault)');
check(strpos($runner_machine, '--machine)      MACHINE=1 ;;') !== false,
    'the mode is an argument the caller gives, never derived from where the copy lives');
check(strpos($runner_machine, '--machine takes no site name') !== false,
    'a site name under --machine is refused');
check(strpos($runner_machine, 'is not ${ONLY_SET_NAME} (one of: ${ONLY_SET}) - refused') !== false,
    '--only under --machine names a host installer only');
check(strpos($runner_machine, 'installer_args=(--machine "${SITE_ROOT}")') !== false,
    'a host installer is told the mode and the root, not a site name');
check(strpos($runner_machine, 'STATE_DIR="/var/lib/joinery/host"') !== false,
    'root keeps the machine\'s converge stamp outside the bundle, which a refresh replaces whole');
foreach (['host_housekeeping.sh', 'install_host_converger.sh'] as $host_installer) {
    $src = (string)file_get_contents(dirname(PathHelper::getRootDir()) . '/maintenance_scripts/install_tools/' . $host_installer);
    check(strpos($src, 'if [[ "${1:-}" == "--machine" ]]; then') !== false,
        "$host_installer takes --machine ROOT");
}
$converger_machine = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/install_host_converger.sh');
check(strpos($converger_machine, 'COMMAND="/bin/bash ${RUN_TARGET} --when-changed --machine --site-root=${SITE_ROOT}"') !== false,
    'the machine\'s unit runs the entry point in machine mode against the bundle');
check(strpos($converger_machine, "a site's converger owns \${UNIT_NAME}.service - leaving it") !== false,
    'and never takes over a site\'s unit on a machine that has both');

section('The converger entry point is refreshed when it goes stale');

// The copy at /usr/local/sbin is what root actually runs. Placed once and never
// replaced, it is whichever release happened to install it — and the first such
// copy resolved its tools against /usr/local/sbin, found no installers, and
// could not reach the runner that would have replaced it.
$converger_src = (string)file_get_contents(dirname(PathHelper::getRootDir())
    . '/maintenance_scripts/install_tools/install_host_converger.sh');
check(strpos($converger_src, 'if [[ ! -x "${ENTRY}" ]]; then') === false,
    'the installer no longer places the copy only when there is none');
check(strpos($converger_src, 'cmp -s "${RUNNER}" "${ENTRY}"') !== false,
    'it refreshes the copy whenever it differs from the tree\'s runner');
check(strpos($converger_src, 'joinery_file_is_trusted "${RUNNER}" "${TREE_OWNER}"') !== false,
    'and only from a runner that passes the same check an installer gets',
    'otherwise the refresh is itself the way to become root');
check(strpos($converger_src, 'joinery_tree_owner_record "${SITE_ROOT}"') !== false,
    'reading the tree owner from the record, not from the tree');
// Every box on the day this ships has no record yet, so a refusal there would
// refuse exactly the boxes carrying the stale copy.
check(strpos($converger_src, "stat -c '%U' \"\${SITE_ROOT}/public_html\"") !== false,
    'with no record it falls back to whoever owns public_html');
check(strpos($converger_src, '"${TREE_OWNER}" == "www-data"') !== false,
    'but never to www-data',
    'this can run on its own, and on a tree the pool still owns that is the attacker');

section('A rebuilt container keeps its agent and never starts PostgreSQL on the wrong data (specs/fleet_ubuntu_2604_postgres_upgrade.md WP1, WP2)');

$install_b56 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$template_b56 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.template') . (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
check(strpos((string)shell_exec('bash -c ' . escapeshellarg('. "$1" && run_spec_render mysite "" 8087 9087 "" "" ""') . ' _ '
        . escapeshellarg($site_root . '/maintenance_scripts/install_tools/_site_run_spec.sh')), "volume=mysite_agent:/etc/joinery-agent\n") !== false,
    'the run spec mounts the agent\'s identity on the _agent volume',
    'the credential lives in /etc/joinery-agent; in the writable layer every rebuild unpairs the agent');
check((bool)preg_match('/ALL_SITE_VOLUMES=\([^)]*\bagent\b[^)]*\)/s', $install_b56),
    'the _agent volume is in the one list --wipe-data removes');
$existing_at = strpos($install_b56, "print_step \"Checking for existing container named '\$SITENAME'...\"");
$refuse_at = strpos($install_b56, 'refuse_database_major_mismatch "$SITENAME" "joinery-base:${BASE_IMAGE_VERSION}"');
check($refuse_at !== false && $existing_at !== false && $refuse_at < $existing_at,
    'a kept database volume is checked against the image\'s PostgreSQL before the old container is touched');
check(substr_count($install_b56, "seed_agent_volume \"\$SITENAME\"\n                site_engine stop \"\$SITENAME\"") === 2,
    'both kept-volume rebuild branches carry the agent\'s identity across before stopping the old container');
check(strpos($install_b56, 'MOUNTPOINT}"/*/main/PG_VERSION') !== false,
    'the database volume\'s version is read off the volume itself, per cluster');
$guard_at = strpos($template_b56, 'FATAL: the database on this volume is PostgreSQL');
$pg_start_at = strpos($template_b56, '    install -d -o postgres -g postgres -m 2775 /var/run/postgresql && \\');
check($guard_at !== false && $pg_start_at !== false && $guard_at < $pg_start_at,
    'the start command refuses a foreign-major database before it starts PostgreSQL');

section('The installers carry no Clone path: a site moves to a new server by a site copy (specs/site_copy.md WP9)');

$install_wp9   = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$site_init_wp9 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_init.sh');
foreach (array('install.sh' => $install_wp9, '_site_init.sh' => $site_init_wp9) as $name => $src) {
    $body = preg_replace('/^#.*$/m', '', $src);
    check($src !== '' && strpos($body, '--clone-from') === false && strpos($body, '--clone-key') === false
        && strpos($body, 'JOINERY_CLONE_KEY') === false && strpos($body, 'CLONE_FROM') === false
        && strpos($body, 'clone_export') === false,
        $name . ' takes no clone source, no clone key and asks no export endpoint');
}
check(strpos($site_init_wp9, 'scrub_sealed_secrets') === false,
    '_site_init.sh runs no sealed-secret scrub: a fresh site has no foreign ciphertext');

section('PostgreSQL answers only locally, on every install (specs/fleet_ubuntu_2604_postgres_upgrade.md B8)');

$install_pg = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$hk_pg      = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/host_housekeeping.sh');
$runner_pg  = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
check(preg_match('/PG_HOST_RULES="[^"]*(172\.16\.0\.0\/12|0\.0\.0\.0\/0)/', $install_pg) === 0,
	'neither shape\'s pg_hba admits a network range: loopback only');
check(strpos($install_pg, 'PG_LISTEN="localhost"') !== false,
	'a standalone server listens on localhost');
check(strpos($hk_pg, '--- 5. PostgreSQL answers only locally') !== false && strpos($hk_pg, '99-joinery-local-only.conf') !== false
	&& strpos($hk_pg, 'pg_access_line_ok') === false,
	'host_housekeeping.sh enforces it: network rules removed, only the Docker host in a container, listen pinned on a standalone server');
check((bool)preg_match('/^CORE_INSTALLERS="[^"]*\bhost_housekeeping\.sh\b/m', $runner_pg),
	'and it runs on every converge and at every container start');

section('A proxied site\'s web port and every database port answer only on this host (specs/fleet_ubuntu_2604_postgres_upgrade.md B10, B8; specs/dns_resolvers_read_over_https.md WP7)');

$install_b10 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$rebase_b10  = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh');
check(strpos($install_b10, 'run_spec_render "$SITENAME" "${WEB_PUBLISH%:}" "$PORT" "$DB_PORT"') !== false && strpos($install_b10, '-p "$PORT":80') === false,
	'the run spec publishes the web port through WEB_PUBLISH (specs/multi_tenant_docker_hosts.md WP0)',
	'-p "$PORT":80 publishes on every interface, a plain-HTTP way in around the host proxy');
check((bool)preg_match('/if should_setup_ssl "\$DOMAIN_NAME" "\$NO_SSL"; then\s+WEB_PUBLISH="127\.0\.0\.1:"/', $install_b10),
	'a site the host proxy fronts publishes its web port on 127.0.0.1 only');
$spec_helper_b10 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_run_spec.sh');
check(strpos($spec_helper_b10, "printf 'publish=127.0.0.1:%s:5432\\n' \"\$db_port\"") !== false,
	'the run spec publishes the database port on 127.0.0.1');
// No machine reads a Joinery database over the network: scrolldaddy's DNS
// resolvers read the site over HTTPS with a scoped key, and the declared
// exception they needed is gone with every piece of it.
$install_code_b10 = implode("\n", array_filter(explode("\n", $install_b10), function ($l) { return strpos(ltrim($l), '#') !== 0; }));
foreach (array('DB_PUBLISH', 'resolve_database_publish_address', 'allow_declared_database_publish', 'postgres_access.conf', 'joinery-declared-db-publish', 'EXEMPT') as $gone) {
	check(strpos($install_code_b10, $gone) === false, 'install.sh carries no ' . $gone);
}
check(strpos($install_b10, 'grep -q ":${port}->"') !== false,
	'a port published on any address counts as in use');
check(strpos($install_b10, 'probe_site_front "http://127.0.0.1:$PORT"') !== false && strpos($install_b10, 'localhost:$PORT') === false,
	'the post-start probe asks 127.0.0.1, where the port is published');
check((bool)preg_match('/elif iptables -C DOCKER-USER -i "\$PUBLIC_IFACE" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP.*?iptables -I DOCKER-USER -i "\$PUBLIC_IFACE" -p tcp -m conntrack --ctorigdstport 9080:9099 -j DROP/s', $install_b10),
	'install.sh docker blocks the database-port range on the public interface, once');
$rebase_code_b10 = implode("\n", array_filter(explode("\n", $rebase_b10), function ($l) { return strpos(ltrim($l), '#') !== 0; }));
check(strpos($rebase_b10, '"80:127.0.0.1:${PORT}"') !== false && strpos($rebase_b10, '"5432:127.0.0.1:$((PORT + 1000))") ;;') !== false,
	'the rebase accepts the bindings install.sh makes, so it does not refuse every rebuilt site');
check(strpos($rebase_code_b10, 'postgres_access') === false && strpos($rebase_code_b10, 'DB_PUBLISH') === false,
	'the rebase reads no declaration');

// The rebase's view of a container's bindings, run against a stubbed docker:
// a database port on another address is dropped and named, anything else
// hand-made refuses.
$bind_dir = sys_get_temp_dir() . '/joinery_bind_' . getmypid();
@mkdir($bind_dir, 0700, true);
$bind_loop = '';
if (preg_match('/^    EXTRA_PORTS=""\n    EXTRA_SPEC=""\n    DROPPED_DB=""\n.*?^    done < <\(site_engine inspect[^\n]*\n/ms', $rebase_b10, $m)) { $bind_loop = $m[0]; }
check($bind_loop !== '', 'the rebase\'s binding loop is findable');
$bindings = function (string $lines) use ($bind_dir, $bind_loop): string {
	file_put_contents($bind_dir . '/bindings', $lines);
	file_put_contents($bind_dir . '/run.sh', "PORT=8087\n"
		. 'site_engine() { cat ' . escapeshellarg($bind_dir . '/bindings') . "; }\n"
		. $bind_loop
		. "echo \"dropped=[\$DROPPED_DB] extra=[\$EXTRA_PORTS]\"\n");
	return trim((string)shell_exec('bash ' . escapeshellarg($bind_dir . '/run.sh') . ' 2>&1'));
};
check($bindings("127.0.0.1|8087|80/tcp\n127.0.0.1|9087|5432/tcp\n") === 'dropped=[] extra=[]',
	'what install.sh makes passes');
check($bindings("|8087|80/tcp\n192.168.206.198|9087|5432/tcp\n") === 'dropped=[192.168.206.198:9087] extra=[]',
	'the database port on a private address is named as dropped, not refused');
check($bindings("127.0.0.1|8087|80/tcp\n127.0.0.1|9087|5432/tcp\n0.0.0.0|2525|25/tcp\n") === 'dropped=[] extra=[ 0.0.0.0:2525->25/tcp]',
	'any other hand-made binding is named, for the check that it is in the run spec (site_run_spec gate)');
exec('rm -rf ' . escapeshellarg($bind_dir));

// The rebase names every pg_hba line admitting another machine: the Docker
// host and loopback are expected, anything else is what a rebuild would drop.
$hba_dir = sys_get_temp_dir() . '/joinery_hba_' . getmypid();
@mkdir($hba_dir, 0700, true);
file_put_contents($hba_dir . '/pg_hba.conf', "local all postgres md5\nhost all all 127.0.0.1/32 md5\nhost all all ::1/128 md5\n"
	. "host    all             all             172.17.0.1/32           md5\n"
	. "host    scrolldaddy     scrolldaddy_reader  192.168.206.21/32       md5\n"
	. "host all all 10.0.0.5/32 md5\n");
file_put_contents($hba_dir . '/run.sh', <<<'SH'
#!/usr/bin/env bash
SRC="$1"; D="$2"; SITE=site
site_engine() { case "$1" in inspect) echo 172.17.0.1 ;; exec) cat "$D/pg_hba.conf" ;; esac; }
eval "$(awk '/^hba_network\(\) \{/,/^}$/' "$SRC")"
hba_network 16
SH
);
$network_hba = trim((string)shell_exec('bash ' . escapeshellarg($hba_dir . '/run.sh') . ' '
	. escapeshellarg($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh') . ' '
	. escapeshellarg($hba_dir) . ' 2>&1'));
check($network_hba === "host all all 10.0.0.5/32 md5\nhost scrolldaddy scrolldaddy_reader 192.168.206.21/32 md5",
	'the rebase names every network line, and neither the Docker host nor loopback', 'got: ' . $network_hba);
check(strpos($rebase_code_b10, '[ -z "$NETWORK_HBA" ] || die') !== false, 'and refuses on any');
exec('rm -rf ' . escapeshellarg($hba_dir));

section('The base image build carries every file install.sh loads (specs/fleet_ubuntu_2604_postgres_upgrade.md B13)');

$install_b13 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$base_b13    = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.base');
// do_site_docker and the two Docker-host checks do_docker_install calls never
// run inside the base build, so what they load (_site_run_spec.sh) is not the
// base image's to carry; nor does docker_daemon_json_set, which loads
// _docker_daemon_json.sh only when a host with Docker on it edits daemon.json.
// site_is_here is asked only by `site`, on the machine a site is made on,
// and loads the run spec helper only where it is there.
// Named exactly: anything else that loads a helper is assumed to run there.
$server_b13 = preg_replace('/^(do_site_docker|docker_assert_remaps_ids|docker_multi_tenant_existing|docker_daemon_json_set|site_is_here)\(\) \{.*?^\}$/ms', '', $install_b13);
preg_match_all('#^\s*\.\s+"\$SCRIPT_DIR/([A-Za-z0-9_.-]+)"#m', $server_b13, $m_b13);
$loaded_b13 = array_values(array_unique($m_b13[1]));
check(in_array('_host_files.sh', $loaded_b13, true), 'install.sh loads _host_files.sh (so the check below has something to hold)');
$build_fn_b13 = '';
if (preg_match('/^do_build_base\(\) \{.*?^\}$/ms', $install_b13, $fm)) $build_fn_b13 = $fm[0];
$copy_b13 = '';
$dest_b13 = '';
if (preg_match('/^COPY (.*install\.sh.*) (\/\S+)$/m', $base_b13, $cm)) { $copy_b13 = ' ' . $cm[1] . ' '; $dest_b13 = $cm[2]; }
check($dest_b13 !== '' && !preg_match('#^/(tmp|var/tmp|dev/shm)(/|$)#', $dest_b13),
	'Dockerfile.base builds from outside a scratch directory', 'a root program running from one is on the never-do list; got ' . $dest_b13);
foreach ($loaded_b13 as $file_b13) {
	check(strpos($build_fn_b13, 'cp "$SCRIPT_DIR/' . $file_b13 . '" "$BUILD_DIR/install_tools/' . $file_b13 . '"') !== false,
		"do_build_base puts {$file_b13} in the build context",
		'install.sh server runs inside the base build and loads it; without it no new Docker host can build joinery-base');
	check(strpos($copy_b13, ' ' . $file_b13 . ' ') !== false, "Dockerfile.base copies {$file_b13} in beside install.sh");
}

$callers_b13 = preg_replace('/^(site_is_here|do_site_create)\(\) \{.*?^\}$/ms', '', $install_b13);
check(strpos($callers_b13, 'site_is_here') === false, 'site_is_here is asked only by site, never by what the base build runs');

section('An apt index update survives a mirror mid-sync (specs/fleet_ubuntu_2604_postgres_upgrade.md B14)');

$tpl_b14 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.template');
$apt_fn_b14 = '';
if (preg_match('/^apt_update\(\) \{.*?^\}$/ms', $install_b13, $am)) $apt_fn_b14 = $am[0];
check(strpos($apt_fn_b14, 'for attempt in 1 2 3 4; do') !== false && strpos($apt_fn_b14, 'sleep 30') !== false,
	'install.sh has one apt index update that retries');
$raw_b14 = array_filter(explode("\n", str_replace($apt_fn_b14, '', $install_b13)), function ($l) {
	return strpos(ltrim($l), '#') !== 0 && preg_match('/\bapt(-get)? (-\S+ )*update\b/', $l);
});
check(count($raw_b14) === 0, 'every other apt index update in install.sh goes through apt_update',
	'found: ' . implode(' | ', array_map('trim', $raw_b14)));
check((bool)preg_match('/for attempt in 1 2 3 4; do \\\\\n\s+apt-get update -qq && break; \\\\/', $tpl_b14),
	'the site image\'s dependency step retries its apt index update');

section('PostgreSQL starts on volumes another image\'s postgres user owns (specs/fleet_ubuntu_2604_postgres_upgrade.md B15)');

$tpl_b15 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.template') . (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
$owner_at_b15 = strpos($tpl_b15, 'PG_OWNER="$(id -u postgres):$(id -g postgres)"');
$start_at_b15 = strpos($tpl_b15, '    install -d -o postgres -g postgres -m 2775 /var/run/postgresql && \\');
$guard_at_b15 = strpos($tpl_b15, 'FATAL: the database on this volume is PostgreSQL');
check($owner_at_b15 !== false && $start_at_b15 !== false && $owner_at_b15 < $start_at_b15,
	'the start command hands PostgreSQL its directories before starting it',
	'images give postgres different ids; a kept _pg_logs volume left PostgreSQL 18 unable to write its log');
check($guard_at_b15 !== false && $owner_at_b15 !== false && $guard_at_b15 < $owner_at_b15,
	'and only after refusing a foreign-major database, which it never touches');
check(strpos($tpl_b15, 'chown -R postgres:postgres /var/lib/postgresql') !== false
	&& strpos($tpl_b15, 'chown root:postgres /var/log/postgresql && chmod 1775 /var/log/postgresql') !== false,
	'both the data volume and the log directory are covered');

section('A container start waits on PostgreSQL itself, not on fixed pauses (specs/multi_tenant_host_hardening.md D9)');

$start_d9 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_start.sh');
$start_d9_code = preg_replace('/^#.*$/m', '', $start_d9);
check(strpos($start_d9_code, 'pg_ctl" start -w -t ') !== false
	&& strpos($start_d9_code, '-o "-c config_file=/etc/postgresql/${PG_IMAGE_MAJOR}/main/postgresql.conf"') !== false
	&& strpos($start_d9_code, '-l "/var/log/postgresql/postgresql-${PG_IMAGE_MAJOR}-main.log"') !== false,
	'PostgreSQL is started by pg_ctl -w, with the cluster\'s own config file and log, as pg_ctlcluster starts it',
	'pg_ctlcluster probes with psql, which a password-only cluster refuses ten times half a second apart');
check(strpos($start_d9_code, 'service postgresql start') === false && !preg_match('/^\s*sleep [0-9]+ && \\\\$/m', $start_d9_code),
	'and no fixed sleep follows it, nor any other step of the start command (a wait polls only while PostgreSQL is not ready)');
check(strpos($start_d9_code, 'install -d -o postgres -g postgres -m 2775 /var/run/postgresql') !== false,
	'its socket directory is made first, as pg_ctlcluster makes it');
// reviewer2 H5: pg_ctl -w gives up while a long crash recovery runs on. A start
// that failed then would end the container mid-recovery, and the next start
// would begin the recovery again: it waits on while PostgreSQL lives.
$wait_at = strpos($start_d9_code, 'until pg_isready -q; do');
$alive_at = strpos($start_d9_code, 'pg_ctl" status -D "${PG_DATA}"');
$fatal_at = strpos($start_d9_code, 'FATAL: PostgreSQL stopped while starting');
check($wait_at !== false && $alive_at !== false && $fatal_at !== false && $wait_at < $alive_at && $alive_at < $fatal_at,
	'when pg_ctl stops waiting, the start waits on for PostgreSQL with no limit, and fails only once it has stopped');
check(strpos($start_d9_code, 'pg_ctl" start -w -t 60 ') !== false,
	'so pg_ctl\'s own wait is short');
check(strpos($start_d9_code, '[ ! -f "${PG_ENV_FILE}" ] || . "${PG_ENV_FILE}"') !== false
	&& strpos($start_d9_code, 'PG_ENV_FILE="/etc/postgresql/${PG_IMAGE_MAJOR}/main/environment"') !== false,
	'the cluster\'s environment file reaches PostgreSQL, as pg_ctlcluster passes it (reviewer2 H6)');

section('The move script keeps its way back (specs/fleet_ubuntu_2604_postgres_upgrade.md B16)');

$rebase_b16 = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh');
check(strpos($rebase_b16, "OLD_IMAGE=\"\$(site_engine inspect -f '{{.Image}}' \"\$SITE\")\"") !== false
	&& strpos($rebase_b16, "OLD_IMAGE=\"\$(site_engine inspect -f '{{.Config.Image}}'") === false,
	'the old image is recorded by id, not by the name install.sh rebuilds under',
	'by name, a second swap tagged the new image as the rollback image');
check(strpos($rebase_b16, 'state_set stage rolled_back') !== false
	&& preg_match('/\[ "\$\(state_get stage\)" = "prepared" \] \|\| die/', $rebase_b16) === 1,
	'after a rollback, a swap needs a fresh prepare');
check(strpos($rebase_b16, 'already names another image') !== false,
	'a swap refuses to move a rollback tag that names another image');
check((bool)preg_match('/swapping\|swapped\) die "\$\{SITE\} is at stage/', $rebase_b16),
	'prepare refuses while a move is in flight');
$rebase_code_b16 = implode("\n", array_filter(explode("\n", $rebase_b16), function ($l) { return strpos(ltrim($l), '#') !== 0; }));
check(strpos($rebase_code_b16, 'stop_site_writes || die') !== false && strpos($rebase_code_b16, 'service apache2 stop') === false,
	'writes stop without stopping Apache, the container\'s main process');
check(strpos($rebase_b16, ':/var/log/postgresql$#') !== false,
	'rollback hands PostgreSQL\'s log directory back to the old image\'s postgres user');

section('The move keeps the name the host serves and the signed manifest (specs/fleet_ubuntu_2604_postgres_upgrade.md B21, B22)');

// The domain comes from the enabled host vhosts proxying to the site's port:
// www. folds into its apex, a vhost on another port is not this site's, and
// the file name does not matter (getjoinery_developers's are -proxy.conf and
// -proxy-le-ssl.conf). joinerydemo's container said joinerydemo.site while
// the host served demo.getjoinery.com.
$vh_dir = sys_get_temp_dir() . '/joinery_rebase_vh_' . getmypid();
@mkdir($vh_dir . '/sites-enabled', 0700, true);
file_put_contents($vh_dir . '/sites-enabled/joinerydemo.conf', "<VirtualHost *:80>\n    ServerName demo.getjoinery.com\n    ProxyPass / http://127.0.0.1:8086/\n</VirtualHost>\n"
	. "<VirtualHost *:80>\n    ServerName www.demo.getjoinery.com\n    ProxyPass / http://127.0.0.1:8086/\n</VirtualHost>\n");
file_put_contents($vh_dir . '/sites-enabled/dev-proxy.conf', "<VirtualHost *:80>\n    ServerName developers.getjoinery.com\n    ProxyPass / http://127.0.0.1:8081/\n</VirtualHost>\n");
file_put_contents($vh_dir . '/sites-enabled/dev-proxy-le-ssl.conf', "<VirtualHost *:443>\n    ServerName developers.getjoinery.com\n    ServerAlias www.developers.getjoinery.com\n    ProxyPass / http://127.0.0.1:8081/\n</VirtualHost>\n");
file_put_contents($vh_dir . '/sites-enabled/other.conf', "<VirtualHost *:80>\n    ServerName getjoinery.com\n    ProxyPass / http://127.0.0.1:80861/\n</VirtualHost>\n");
file_put_contents($vh_dir . '/sites-enabled/two.conf', "<VirtualHost *:80>\n    ServerName a.example.com\n    ServerAlias b.example.com\n    ProxyPass / http://127.0.0.1:8090/\n</VirtualHost>\n");
file_put_contents($vh_dir . '/run.sh', <<<'SH'
#!/usr/bin/env bash
SRC="$1"; D="$2"; PORT="$3"
eval "$(awk '/^host_vhost_files\(\) \{/,/^}$/' "$SRC" | sed "s#/etc/apache2/sites-enabled#$D/sites-enabled#g")"
eval "$(awk '/^host_domains\(\) \{/,/^}$/' "$SRC")"
mapfile -t F < <(host_vhost_files "$PORT")
printf 'files=%s names=%s\n' "$(for f in ${F[@]+"${F[@]}"}; do basename "$f"; done | LC_ALL=C sort | paste -sd, -)" "$(host_domains ${F[@]+"${F[@]}"} | paste -sd, -)"
SH
);
$vh_run = function ($port) use ($vh_dir, $site_root) {
	return trim((string)shell_exec('bash ' . escapeshellarg($vh_dir . '/run.sh') . ' '
		. escapeshellarg($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh') . ' '
		. escapeshellarg($vh_dir) . ' ' . escapeshellarg($port) . ' 2>&1'));
};
check($vh_run('8086') === 'files=joinerydemo.conf names=demo.getjoinery.com',
	'the domain is the name the host serves on the site\'s port, www. folded in', 'got: ' . $vh_run('8086'));
check($vh_run('8081') === 'files=dev-proxy-le-ssl.conf,dev-proxy.conf names=developers.getjoinery.com',
	'vhost files under any name are found by the port they proxy to', 'got: ' . $vh_run('8081'));
check($vh_run('8090') === 'files=two.conf names=a.example.com,b.example.com',
	'a site served under two names shows both, which prepare refuses', 'got: ' . $vh_run('8090'));
check($vh_run('8099') === 'files= names=',
	'a site with no host vhost has no host name, so DOMAIN_NAME stays', 'got: ' . $vh_run('8099'));
exec('rm -rf ' . escapeshellarg($vh_dir));

$rebase_b21 = implode("\n", array_filter(explode("\n", (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh')),
	function ($l) { return strpos(ltrim($l), '#') !== 0; }));
check(strpos($rebase_b21, '[ "${#HOST_NAMES[@]}" -eq 0 ] || DOMAIN="${HOST_NAMES[0]}"') !== false
	&& strpos($rebase_b21, 'under several names') !== false,
	'prepare takes the host\'s name over DOMAIN_NAME and refuses several');
check(substr_count($rebase_b21, 'manifest_failures)"') >= 3,
	'prepare, swap and the swap\'s last check all count files against the manifest');
check(preg_match('/site_engine cp "\$\{SITE\}:\$\{MF_DIR\}\/\$\{f\}" "\$\{WORK\}\/\$\{f\}"/', $rebase_b21) === 1
	&& strpos($rebase_b21, 'MF_DIR="$(run_spec_code_manifest "$SITE")"') !== false
	&& strpos($rebase_b21, 'put_manifest || die') !== false,
	'swap keeps the old container\'s manifest the code matches and puts it in the new one, or stops',
	'the manifest is in the container\'s own layer; the rebuild lays in whatever release install.sh downloaded');
check(strpos($rebase_b21, 'save_host_vhosts') !== false && strpos($rebase_b21, 'restore_host_vhosts ||') !== false,
	'swap keeps the site\'s host vhost files and rollback puts them back');
check(preg_match('/for b in \$OTHER; do rm -f "\/etc\/apache2\/sites-enabled\/\$\{b\}"; done/', $rebase_b21) === 1,
	'swap disables the other vhost files on the site\'s port once install.sh has written its own');

section('A core archive from an upgrade server that does not answer falls back (specs/fleet_ubuntu_2604_postgres_upgrade.md B24)');

// Rebuilding getjoinery, install.sh's default upgrade server, while its writes
// were stopped: the metadata fetch was a plain assignment under set -e, and the
// failed curl ended the install with no message instead of the fallback.
$install_b24 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$dca_b24 = '';
if (preg_match('/^download_core_archive\(\) \{.*?^\}$/ms', $install_b24, $m)) { $dca_b24 = $m[0]; }
check($dca_b24 !== '', 'download_core_archive is findable');
$b24_dir = sys_get_temp_dir() . '/joinery_b24_' . getmypid();
@mkdir($b24_dir . '/public_html', 0700, true);
file_put_contents($b24_dir . '/run.sh', "set -e\n"
	. "print_step() { echo \"STEP \$*\"; }; print_info() { echo \"INFO \$*\"; }\n"
	. "print_warning() { echo \"WARN \$*\"; }; print_success() { echo \"OK \$*\"; }\n"
	. "UPGRADE_SERVER=http://127.0.0.1:9\n"
	. $dca_b24 . "\n"
	. 'download_core_archive ' . escapeshellarg($b24_dir . '/public_html') . "\n"
	. "echo 'the install goes on'\n");
$b24_out = (string)shell_exec('bash ' . escapeshellarg($b24_dir . '/run.sh') . ' 2>&1');
check(strpos($b24_out, 'the install goes on') !== false,
	'under set -e, an upgrade server that refuses the connection does not end the install', $b24_out);
check(strpos($b24_out, 'WARN Could not reach http://127.0.0.1:9') !== false,
	'it says it builds with the archive copy instead', $b24_out);
exec('rm -rf ' . escapeshellarg($b24_dir));

section('A rollback brings back the old container, not just its image (specs/fleet_ubuntu_2604_postgres_upgrade.md B25)');

// getjoinery's rollback came up without PHP apcu and sqlite3 (installed into the
// old container's own layer by upgrades), without its agent, and with the old
// image's pg_hba. restore_runtime runs once the old start command has finished.
$rebase_b25 = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/rebase_site_container.sh');
// Up to the next function: the heredoc it feeds the container defines a
// function of its own, whose closing brace also starts a line.
$rr_b25 = '';
if (preg_match('/^restore_runtime\(\) \{.*?^\}\n(?=\nrestore_host_vhosts\(\) \{)/ms', $rebase_b25, $m)) { $rr_b25 = $m[0]; }
check($rr_b25 !== '', 'restore_runtime is findable');
$rb_body = '';
if (preg_match('/^if \[ "\$STAGE" = "rollback" \]; then.*?^fi$/ms', $rebase_b25, $m)) { $rb_body = $m[0]; }
check(strpos($rb_body, 'restore_runtime ||') !== false
	&& strpos($rb_body, 'restore_runtime ||') > strpos($rb_body, 'wait_for_site'),
	'rollback restores the runtime after the old start command has brought Apache up');
$b25_dir = sys_get_temp_dir() . '/joinery_b25_' . getmypid();
@mkdir($b25_dir . '/bin', 0700, true);
@mkdir($b25_dir . '/installed', 0700, true);
@mkdir($b25_dir . '/work', 0700, true);
foreach (array('php8.3-curl', 'php8.3-mbstring') as $p) { touch($b25_dir . '/installed/' . $p); }
file_put_contents($b25_dir . '/available', "php8.3-apcu\nphp8.3-sqlite3\n");
file_put_contents($b25_dir . '/work/php_packages.txt', "php8.3-curl\nphp8.3-mbstring\nphp8.3-sqlite3\nphp8.3-gone\n");
$stubs = array(
	'dpkg'    => "[ \"\$1\" = -s ] && [ -e \"$b25_dir/installed/\$2\" ]",
	'apt-get' => "case \"\$1\" in update) exit 0 ;; esac\np=\"\${@: -1}\"\n"
		. "grep -qx \"\$p\" \"$b25_dir/available\" || exit 100\ntouch \"$b25_dir/installed/\$p\"\necho \"\$p\" >> \"$b25_dir/apt.log\"",
	// The site's code answers as the web user, never as the container's root.
	'php'     => "[ \"\${AS:-root}\" = www-data ] && echo 'php8.3-apcu|php-apcu php8.3-curl|php-curl'",
	'runuser' => '[ "$1" = -u ] && export AS="$2"; shift 3; exec "$@"',
	'service' => "echo \"\$*\" >> \"$b25_dir/service.log\"",
);
foreach ($stubs as $name => $body) {
	file_put_contents($b25_dir . '/bin/' . $name, "#!/usr/bin/env bash\n" . $body . "\n");
	chmod($b25_dir . '/bin/' . $name, 0755);
}
file_put_contents($b25_dir . '/run.sh', "set -euo pipefail\n"
	. 'D=' . escapeshellarg($b25_dir) . "\nWORK=\"\$D/work\"; SITE=site\n"
	. "say() { echo \"SAY \$*\"; }\nsleep() { :; }\n"
	. "site_engine() {\n"
	. "    if [ \"\$1\" = exec ] && [ \"\$2\" = -i ]; then shift 3; PATH=\"\$D/bin:\$PATH\" \"\$@\"; return; fi\n"
	. "    case \"\$3\" in\n"
	. "        bash) echo 'core installers: install_agent.sh: ok'; echo 'core installers: host_housekeeping.sh: ok' ;;\n"
	. "        pgrep) [ -e \"\$D/agent_up\" ] ;;\n"
	. "    esac\n"
	. "}\n"
	. $rr_b25 . "\n"
	. "restore_runtime && echo 'agent running' || echo 'agent not running'\n");
$b25_run = function () use ($b25_dir) { return (string)shell_exec('bash ' . escapeshellarg($b25_dir . '/run.sh') . ' 2>&1'); };
touch($b25_dir . '/agent_up');
$b25_out = $b25_run();
$b25_apt = trim((string)@file_get_contents($b25_dir . '/apt.log'));
check($b25_apt === "php8.3-apcu\nphp8.3-sqlite3",
	'a declared extension and a package the old container had are installed, and only those', 'got: ' . $b25_apt);
check(strpos($b25_out, 'WARNING: could not install any of: php8.3-gone') !== false,
	'a package that cannot be installed is named, not silently skipped', $b25_out);
check(strpos($b25_out, 'core installers: install_agent.sh: ok') !== false,
	'the core installers run, and their lines are shown', $b25_out);
check(strpos($b25_out, 'agent running') !== false && strpos($b25_out, 'agent not running') === false,
	'a running agent afterwards is success', $b25_out);
@unlink($b25_dir . '/apt.log');
$b25_out2 = $b25_run();
check(!file_exists($b25_dir . '/apt.log'), 'a second run installs nothing', (string)@file_get_contents($b25_dir . '/apt.log'));
unlink($b25_dir . '/agent_up');
check(strpos($b25_run(), 'agent not running') !== false, 'no agent after the installers is reported as a failure');
exec('rm -rf ' . escapeshellarg($b25_dir));

section('New Docker sites are born on Ubuntu 26.04 with PostgreSQL 18 (specs/fleet_ubuntu_2604_postgres_upgrade.md WP6)');

$install_wp6 = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/install.sh');
$base_wp6    = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.base');
$tpl_wp6     = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/Dockerfile.template');
preg_match('/^BASE_IMAGE_VERSION="([0-9.]+)"$/m', $install_wp6, $vi_wp6);
preg_match('/^ARG BASE_IMAGE_VERSION=([0-9.]+)$/m', $tpl_wp6, $vt_wp6);
check(version_compare($vi_wp6[1] ?? '0', '2.0', '>='), 'install.sh builds sites on joinery-base 2.0 or later (26.04)', $vi_wp6[1] ?? '');
check(($vi_wp6[1] ?? 'a') === ($vt_wp6[1] ?? 'b'), 'Dockerfile.template\'s default base version is install.sh\'s',
	'the default exists for BuildKit\'s static check; a stale one names an image the host may not have');
check((bool)preg_match('/^FROM docker\.io\/library\/ubuntu:26\.04$/m', $base_wp6), 'the base image is built FROM ubuntu:26.04, named in full so the site container engine pulls it with no short-name lookup');

section('Declared packages wait for apt\'s lock (0.8.460: an upgrade lost the race to the converger\'s apt-get)');

// The upgrade, the host converger (every minute) and unattended-upgrades all
// take apt's lock; apt's default is to fail at once. Every apt-get that installs
// a declared package carries the wait, and in upgrade.php a failed update (apt
// does not honour the wait for its list lock) must not skip the install.
$lock_paths = array(
	'_install_declared_dependencies.sh' => $site_root . '/maintenance_scripts/install_tools/_install_declared_dependencies.sh',
	'_plugin_installers_start.sh'       => $site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh',
	'upgrade.php'                       => $site_root . '/public_html/utils/upgrade.php',
);
foreach ($lock_paths as $label => $path) {
	$src_lk = (string)file_get_contents($path);
	$calls = 0; $bare = array();
	foreach (preg_split('/\R/', $src_lk) as $n => $line) {
		if (preg_match('/^\s*(#|\*|\/\/)/', $line)) continue;
		// A call carries its flags (-y, -qq); a message that only names the command does not.
		if (!preg_match_all('/apt-get\s+(?:(?:-o\s+\S+|"\$\{APT_LOCK_WAIT\[@\]\}")\s+)*(?:update|install)\s+-(?:y|qq)\b/', $line, $m, PREG_SET_ORDER)) continue;
		foreach ($m as $call) {
			$calls++;
			$opts = $call[0];
			if (strpos($opts, 'DPkg::Lock::Timeout') === false && strpos($opts, 'APT_LOCK_WAIT') === false) {
				$bare[] = ($n + 1) . ': ' . trim($call[0]);
			}
		}
	}
	check($calls > 0, "{$label} runs apt-get for declared packages", 'found no apt-get update/install call to pin');
	check(count($bare) === 0, "every apt-get update/install in {$label} waits for the lock", implode(' | ', $bare));
}
$upgrade_lk = (string)file_get_contents($lock_paths['upgrade.php']);
// The update's exit status is read into a variable nothing tests, and the
// install is its own exec after it: an update that could not take the list
// lock never gates the install (the install waits for its own lock).
check(strpos($upgrade_lk, "update -qq 2>&1 && (apt-get") === false
	&& strpos($upgrade_lk, "update -qq 2>&1', \$apt_out, \$unused_rc);") !== false
	&& strpos($upgrade_lk, "exec('(' . \$install_cmd . ')', \$apt_out, \$apt_return);") !== false,
	'upgrade.php installs even when apt-get update could not take its list lock');
check(strpos($upgrade_lk, 'A plugin requiring it will refuse activation') === false,
	'upgrade.php\'s warning does not blame a plugin for a core-declared package');

section('One data root: its layout, its size rules, and the converger\'s gate (specs/one_data_root.md WP1)');
$data_root_sh  = $site_root . '/maintenance_scripts/install_tools/joinery_data_root.sh';
$data_root_src = is_file($data_root_sh) ? (string)file_get_contents($data_root_sh) : '';
check($data_root_src !== '', 'joinery_data_root.sh exists', $data_root_sh);
check(strpos($data_root_src, 'MNT_REAL="/srv/joinery"') !== false && strpos($data_root_src, 'IMAGE_REAL="/srv/joinery.img"') !== false,
	'the data root is /srv/joinery, in /srv/joinery.img when no device is given (D1, D2)');
check(strpos($data_root_src, 'CONF="${ROOT}/etc/joinery/data_root"') !== false,
	'what backs it is recorded in /etc/joinery/data_root, on the root disk');
check(substr_count($data_root_src, 'xfs loop,prjquota,nofail 0 0') === 1 && substr_count($data_root_src, 'xfs prjquota,nofail 0 0') === 1,
	'both fstab lines (file and device) mount XFS with project quotas, and nofail so a host still boots without it');
check(strpos($data_root_src, 'mkfs.xfs -q -n ftype=1') !== false, 'formatted XFS with ftype=1, which Docker\'s overlay2 needs');
check(strpos($data_root_src, 'fallocate -l') !== false, 'a file data root is allocated whole, never sparse');
foreach (array('postgresql.service', 'postgresql@.service', 'docker.service', 'containerd.service', 'apache2.service', 'postfix.service', 'postfix@.service', 'rspamd.service') as $unit) {
	check(preg_match('/^CONSUMERS="[^"]*\b' . preg_quote($unit, '/') . '/m', $data_root_src) === 1, "{$unit} waits for the data root (D3)");
}
check(strpos($data_root_src, 'php*-fpm.service') !== false, 'every installed PHP-FPM version waits for it too');
check(strpos($data_root_src, "Requires=\${TARGET_UNIT}\nAfter=\${TARGET_UNIT}") !== false,
	'a consumer requires joinery-data.target and starts after it');
check(strpos($data_root_src, "Requires=\${MOUNT_UNIT}\nAfter=\${MOUNT_UNIT}") !== false && strpos($data_root_src, 'MOUNT_UNIT="srv-joinery.mount"') !== false,
	'joinery-data.target is reached only with /srv/joinery mounted');
// D7's numbers, as the spec states them.
$d7 = array(
	'FIRST_MIN=$((16 * GIB))' => 'first size at least 16 GiB',
	'FIRST_ROOT_PCT=25' => 'or a quarter of the root disk',
	'RESERVE_MIN=$((6 * GIB))' => 'the root disk keeps at least 6 GiB',
	'RESERVE_PCT=15' => 'or 15% of itself',
	'INSTALL_ROOM=$((2 * GIB))' => 'a first size leaves 2 GiB for the rest of the install',
	'CREATE_FLOOR=$((4 * GIB))' => 'a first size is at least 4 GiB',
	'SERVER_KEEPS=$((3 * GIB))' => 'a bare-metal server\'s root disk keeps a fixed 3 GiB',
	'SERVER_FLOOR=$GIB' => 'its first size may be 1 GiB',
	'SERVER_INSTALL_ROOM=$GIB' => 'and leaves 1 GiB for the rest of the install',
	'conf_set root_keeps "$CREATE_KEEPS"' => 'what the root disk keeps is recorded for every later growth',
	'GROW_WHEN_MIN=$((8 * GIB))' => 'grows when under 8 GiB free',
	'GROW_WHEN_PCT=20' => 'or under 20% free',
	'GROW_PLUS=$((12 * GIB))' => 'to at least used plus 12 GiB',
	'GROW_STEP_MIN=$GIB' => 'and never by under 1 GiB',
);
foreach ($d7 as $needle => $what) {
	check(strpos($data_root_src, $needle) !== false, "D7: {$what}", $needle);
}
// Slimming Ubuntu: a new machine only (--slim for one already set up), --no-slim
// keeps it all, no removal takes a package off the list, and the firmware never
// goes unless the virtual-machine kernel package went in first (removing
// linux-firmware alone removes the package kernel updates come through).
check(substr_count($install_src, "\n    slim_os\n") === 3, 'server, docker and the site engine host each slim Ubuntu before installing');
check(substr_count($install_src, '--no-slim) SLIM=no ;;') === 2 && substr_count($install_src, '--slim) SLIM=yes ;;') === 2,
	'server and docker both take --no-slim and --slim');
$slim_fn = (preg_match('/\nslim_os\(\) \{.*?\n\}\n/s', $install_src, $m_slim) === 1) ? $m_slim[0] : '';
check($slim_fn !== '', 'slim_os is defined');
check(strpos($slim_fn, 'if [ "$SLIM" = "no" ]; then') !== false && strpos($slim_fn, '/.dockerenv') !== false,
	'slim_os does nothing with --no-slim or inside a container');
check(strpos($slim_fn, 'if [ "$SLIM" != "yes" ] && ! slim_new_machine; then') !== false,
	'a machine already set up is slimmed only with --slim');
$new_fn = (preg_match('/\nslim_new_machine\(\) \{.*?\n\}\n/s', $install_src, $m_new) === 1) ? $m_new[0] : '';
check(strpos($new_fn, 'joinery_data_root.sh" check') !== false && strpos($new_fn, '[ "$rc" -eq 2 ] || return 1') !== false
	&& strpos($new_fn, '/var/www/html/*/public_html') !== false && strpos($new_fn, 'command -v docker') !== false,
	'a new machine has no data root, no site and no container engine');
$purge_fn = (preg_match('/\nslim_purge\(\) \{.*?\n\}\n/s', $install_src, $m_purge) === 1) ? $m_purge[0] : '';
$p_sim = strpos($purge_fn, 'apt-get -s purge --auto-remove $pkgs');
$p_real = strpos($purge_fn, 'apt-get purge -y -qq --auto-remove $pkgs');
$p_list = strpos($purge_fn, 'grep -Ev "$SLIM_MAY_GO"');
check($p_sim !== false && $p_list !== false && $p_real !== false && $p_sim < $p_list && $p_list < $p_real
	&& substr_count($install_src, 'apt-get purge') === 1,
	'the one purge runs only after its simulation takes nothing off the list');
// The list names no package another program could need: each is a kernel part,
// a tool, or a library only the named packages used on the server image.
check(preg_match('/\nSLIM_MAY_GO=\'\^\(([^\']+)\)\$\'\n/', $install_src, $m_list) === 1, 'the list of what slimming may take is one anchored pattern');
foreach (array('awscli', 'certbot', 'linux-image-virtual', 'linux-image-\\.', 'linux-image-[0-9]', 'linux-modules', 'python3\|', 'lib\.\*', '\.\*\|\.\*') as $never) {
	check(preg_match('/(^|\|)' . $never . '/', $m_list[1] ?? 'x') === 0, "the list cannot take {$never}");
}
$p_virtual = strpos($slim_fn, 'apt-get install -y -qq linux-image-virtual');
$p_firmware = strpos($slim_fn, "linux-generic linux-image-generic 'linux-firmware*'");
check($p_virtual !== false && $p_firmware !== false && $p_virtual < $p_firmware
	&& strpos($slim_fn, '[ -n "$(slim_installed linux-image-virtual)" ]; then') !== false,
	'the firmware goes only after linux-image-virtual is installed');
check(strpos($slim_fn, 'systemd-detect-virt --quiet --vm') !== false, 'firmware and headers go only on a virtual machine');
check(strpos($slim_fn, '/var/lib/dkms') !== false, 'kernel headers stay where a module is built');
check(strpos($slim_fn, 'snaps="$(snap list 2>/dev/null)" \\') !== false && strpos($slim_fn, '/var/lib/snapd/snaps/*.snap') !== false,
	'snap goes only when snap list itself answers with nothing and no snap file is on disk');
// Memory: swap goes on before anything is installed or removed, and a small machine is warned, never refused.
check(substr_count($install_src, "\n    early_memory\n    slim_os\n") === 3, 'server, docker and the site engine host turn swap on before slimming');
$mem_fn = (preg_match('/\nearly_memory\(\) \{.*?\n\}\n/s', $install_src, $m_mem) === 1) ? $m_mem[0] : '';
check($mem_fn !== '' && strpos($mem_fn, 'host_swap.sh') !== false && strpos($mem_fn, '-lt 900') !== false,
	'early_memory turns swap on and warns under 1 GB');
check(strpos($mem_fn, 'exit') === false && strpos($mem_fn, 'print_error') === false, 'low memory never stops the install');
// Only a bare-metal server takes the fixed 3 GiB and the small floor: a
// container host's root disk holds more, and its data root holds its images.
check(substr_count($install_src, ' --server ${want:+"$want"}') === 2 && substr_count($install_src, '--server $') === 2,
	'install.sh server, and nothing else, makes its data root with --server');
check(strpos($data_root_src, 'xfs_growfs') !== false && strpos($data_root_src, 'losetup -c') !== false,
	'growing is online: the loop device rereads its file, then the filesystem grows');

$runner_src = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_plugin_installers_start.sh');
$gate_at  = strpos($runner_src, 'record_last "data-root-not-ready"');
$tick_at  = strpos($runner_src, 'bash "${DATA_ROOT_TOOL}" tick');
$first_installer_run = strpos($runner_src, "\nrun_core_installer() {");
check($gate_at !== false && $tick_at !== false, 'the converger runs the data root\'s tick and refuses with data-root-not-ready');
check($gate_at !== false && $first_installer_run !== false && $gate_at < $first_installer_run,
	'the gate stands before any installer is defined to run, in every mode');
check(strpos($runner_src, 'installer_is_trusted "${DATA_ROOT_TOOL}"') !== false,
	'the data root tool runs as root only when it passes the installers\' trust check');
$early_wait = strpos($runner_src, 'nothing runs until it opens');
$early_tick = strpos($runner_src, 'joinery_file_is_trusted "${DATA_ROOT_TOOL}" root');
check($early_wait !== false && $early_tick !== false && $early_tick < $early_wait,
	'a site whose config/ is on a data root found unmounted runs the data root\'s tick before it waits, from a root-owned tool only (B50)');

$bundle_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/SupportBundlePublisher.php'));
check(strpos($bundle_src, "'maintenance_scripts/install_tools/joinery_data_root.sh'") !== false
	&& strpos($bundle_src, "'maintenance_scripts/install_tools/_docker_daemon_json.sh'") !== false,
	'a siteless host\'s bundle carries the data root tool and the daemon.json helper the disk pool reads');

$pool_src = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/docker_disk_pool.sh');
check(strpos($pool_src, 'MNT="${ROOT}/srv/joinery"') !== false && strpos($pool_src, 'DOCKER_DATA_ROOT="/srv/joinery/docker"') !== false,
	'the disk pool is the data root, and Docker keeps its data at /srv/joinery/docker');
check(preg_match('/if \\[\\[ -n "\\$ROOT" && "\\$EUID" -eq 0 \\]\\]; then\\n(?:[^\\n]*\\n){0,2}\\s*exit 1/', $pool_src) === 1,
	'the disk pool refuses its test root as root, where the data root tool would write the real host (reviewer2 F3)');
// The two data-root gates share their stubs, and the line, in one file they source.
$rig_src = (string)@file_get_contents(PathHelper::getIncludePath('tests/lib/joinery_data_root_rig.sh'));
foreach (array('joinery_data_root_gate.sh', 'joinery_data_root_encryption_gate.sh', 'docker_disk_pool_gate.sh') as $gate_name) {
	$gate_src = str_replace('. "$ROOT_DIR/public_html/tests/lib/joinery_data_root_rig.sh"', $rig_src,
		(string)@file_get_contents(PathHelper::getIncludePath('tests/integration/' . $gate_name)));
	$skips = strpos($gate_src, 'if [ "$(id -u)" = "0" ]; then echo "  SKIP: this gate runs unprivileged"');
	$stubs = strpos($gate_src, 'mktemp -d');
	check($skips !== false && $stubs !== false && $skips < $stubs,
		"{$gate_name} skips as root, where its stubs would report the real host rewritten as success");
}
check(strpos($install_src, '. "$SCRIPT_DIR/_docker_daemon_json.sh"') !== false && strpos($install_src, 'python3 - "$DAEMON_JSON" "$1" "$2"') === false,
	'install.sh merges daemon.json through the shared helper, not a copy of it');
// The lazy loader really does load and then run the helper's definition.
$lazy_dir = sys_get_temp_dir() . '/data_root_lazy_' . getmypid();
@mkdir($lazy_dir, 0700, true);
$lazy_out = trim((string)shell_exec('cd ' . escapeshellarg($lazy_dir) . ' && SCRIPT_DIR=' . escapeshellarg($site_root . '/maintenance_scripts/install_tools')
	. ' DOCKER_DAEMON_JSON=' . escapeshellarg($lazy_dir . '/daemon.json')
	. ' bash -c \'eval "$(awk "/^docker_daemon_json_set\\(\\) \\{/,/^}\$/" "$SCRIPT_DIR/install.sh")"; docker_daemon_json_set a \\"1\\" && docker_daemon_json_set b 2 && cat "$DOCKER_DAEMON_JSON"\' 2>&1'));
check(json_decode($lazy_out, true) === array('a' => '1', 'b' => 2), 'install.sh\'s daemon.json loader merges both keys through the helper', $lazy_out);
// Without the helper the loader fails once; it must not call its own stub again (reviewer2 F4).
$lazy_missing = trim((string)shell_exec('cd ' . escapeshellarg($lazy_dir) . ' && SCRIPT_DIR=' . escapeshellarg($lazy_dir)
	. ' bash -c \'FUNCNEST=20; print_error() { echo "ERR $*"; }; eval "$(awk "/^docker_daemon_json_set\\(\\) \\{/,/^}\$/" "$1")"; docker_daemon_json_set a 1; echo "rc=$?"\' _ '
	. escapeshellarg($site_root . '/maintenance_scripts/install_tools/install.sh') . ' 2>&1'));
check(strpos($lazy_missing, 'rc=1') !== false && strpos($lazy_missing, 'is missing beside install.sh') !== false && strpos($lazy_missing, 'nesting') === false,
	'with its helper missing the loader returns 1 and says so, without recursing', $lazy_missing);
exec('rm -rf ' . escapeshellarg($lazy_dir));

section('New installs born on the data root (specs/one_data_root.md WP2)');
// Binds, not symlinks (D1, O4): a recorded bind is a mount unit the target requires.
check(strpos($data_root_src, 'BINDS="${ROOT}/etc/joinery/data_binds"') !== false
	&& strpos($data_root_src, "Type=none\nOptions=bind") !== false,
	'a path is a bind mount of its place under the data root, recorded in /etc/joinery/data_binds');
check(strpos($data_root_src, "printf 'Requires=%s\\nAfter=%s\\n' \"\$unit\" \"\$unit\"") !== false,
	'joinery-data.target requires every recorded bind, so a consumer waits for its folders too');
check(strpos($data_root_src, 'ln -s') === false, 'the data root tool makes no symlink: tar, find and the census would not go inside one');
check(strpos($data_root_src, 'chmod 000 "$1"') !== false && strpos($data_root_src, 'chattr +i "$1"') !== false,
	'the folder underneath a bind is locked, so nothing writes to the root disk while the data root is down');

// install.sh server: the data root and its three binds before the packages that keep data.
$sdr_at    = strpos($install_src, "\n        server_data_root \"\$DATA_ROOT\" || exit 1");
$pg_at     = strpos($install_src, 'apt install -y postgresql postgresql-contrib');
$postfix_at = strpos($install_src, "            postfix \\\n            postfix-pgsql");
check($sdr_at !== false && $pg_at !== false && $postfix_at !== false && $sdr_at < $pg_at && $sdr_at < $postfix_at,
	'install.sh server makes the data root before PostgreSQL and Postfix are installed');
check(preg_match('/if ! is_docker; then\n\s*server_data_root "\$DATA_ROOT" \|\| exit 1/', $install_src) === 1,
	'and not in the container image build, whose data is a site\'s volumes');
check(strpos($install_src, 'SERVER_DATA_BINDS=("postgresql /var/lib/postgresql" "mail/postfix /var/spool/postfix" "mail/rspamd /var/lib/rspamd")') !== false,
	'Postgres, the Postfix queue and rspamd are bound at the paths their packages use (D1)');
check(strpos($install_src, 'No data root made: this host already keeps data at') !== false,
	'a host already keeping data there gets no new data root, and is told so');
// install.sh docker: every new Docker host, not only a multi-tenant one.
check(strpos($install_src, "\n    bash \"\$SCRIPT_DIR/docker_disk_pool.sh\" create \${DATA_ROOT:+\"\$DATA_ROOT\"} || exit 1") !== false,
	'every new Docker host makes the data root, with or without --data-root');
check(preg_match('/^[^#\n]*--disk-pool/m', $install_src) === 0, '--disk-pool is gone: --data-root names the size or device on both shapes');
check(strpos($install_src, 'docker_disk_pool.sh" can-cap >/dev/null 2>&1; then') !== false
	&& strpos($pool_src, 'can_cap || die') !== false,
	'a site\'s disk allowance asks can-cap (the pool and user-id remapping), not the data root alone');

// _site_init.sh: the site's six folders, bound before anything is made in them.
$init_src = (string)file_get_contents($site_root . '/maintenance_scripts/install_tools/_site_init.sh');
$bind_call = strpos($init_src, 'site_data_on_data_root "$SITENAME" uploads static_files storage backups logs cache');
$first_mkdir = strpos($init_src, 'mkdir -p "$SITE_ROOT/uploads/small"');
check($bind_call !== false && $first_mkdir !== false && $bind_call < $first_mkdir,
	'_site_init.sh binds uploads, static_files, storage, backups, logs and cache before it makes anything in them');
check(strpos($init_src, 'site_data_on_data_root "${SITENAME}_test" logs') !== false, 'and the test site\'s logs');
check(preg_match('/if \[ "\$DOCKER_MODE" = false \]; then\n\s*site_data_on_data_root "\$SITENAME"/', $init_src) === 1,
	'never in a container, whose folders are its volumes');
check(strpos($init_src, 'bind "sites/${name}/${d}" "$dir/$d"') !== false, 'each folder\'s place is /srv/joinery/sites/<site>/<folder>');

// reviewer2 F1: the target lets a bind go (record out, units reloaded) before the mount stops.
$unbind_body = preg_match('/^unbind_one\(\) \{.*?^\}/ms', $data_root_src, $um) ? $um[0] : '';
$u_rec = strpos($unbind_body, "awk -v t=\"\$target\" '!(NF == 2");
$u_units = strpos($unbind_body, 'ensure_units ||');
$u_stop = strpos($unbind_body, 'unbind_release "$rel" "$target"');
$release_body = preg_match('/^unbind_release\(\) \{.*?^\}/ms', $data_root_src, $rm) ? $rm[0] : '';
check($u_rec !== false && $u_units !== false && $u_stop !== false && $u_rec < $u_units && $u_units < $u_stop
	&& strpos($release_body, 'systemctl stop "$unit"') !== false,
	'unbind drops the record and reloads the units before it stops the mount, so no consumer stops with it');
$rs_body = preg_match('/^do_remove_site\(\) \{.*?^\}/ms', $data_root_src, $rsm) ? $rsm[0] : '';
$rs_units = strpos($rs_body, 'ensure_units ||');
$rs_release = strpos($rs_body, 'unbind_release');
check($rs_units !== false && $rs_release !== false && $rs_units < $rs_release && strpos($rs_body, 'unbind_one') === false,
	'remove-site lets all of a site\'s mounts go in one reload, then unmounts each (reviewer2 N2)');
// reviewer2 F2: a bare-metal site's removal takes its data-root folders first.
$remove_src = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/remove_account.sh');
$ra_release = strpos($remove_src, 'bash "$DATA_ROOT_TOOL" remove-site "$dr_site"');
$ra_rm = strpos($remove_src, 'rm -rf "${SITE_ROOT:?}"');
check($ra_release !== false && $ra_rm !== false && $ra_release < $ra_rm,
	'remove_account takes a site\'s data-root mounts and data away before it removes its directory');
// reviewer2 F3: a loop device renumbered at boot does not re-dump the data.
$bf_src = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/backup_files.sh');
check(strpos($bf_src, 'TAR_ARGS+=(--listed-incremental="$SNAR" --no-check-device)') !== false,
	'incrementals ignore the device number, which the data root\'s loop device can change across a reboot');

// D6: the upgrade stages beside the code, never in uploads/.
$upgrade_src = (string)file_get_contents(PathHelper::getIncludePath('utils/upgrade.php'));
check(strpos($upgrade_src, "\$stage_location = \$deploy_root.'/upgrades/';") !== false
	&& strpos($upgrade_src, "\$archive_location = \$deploy_root.'/upgrade_archives/';") !== false,
	'an upgrade stages and downloads in the deploy root, beside the code (D6)');

// disk_usage: the data root is walked from its own top, since -x stops at its binds.
$du_src = (string)file_get_contents($site_root . '/maintenance_scripts/sysadmin_tools/disk_usage.sh');
check(strpos($du_src, 'printf \'"data_root":%s,\' "$(emit_data_root)"') !== false,
	'disk_usage reports the data root, whose binds the site tree\'s -x walk stops at');

section('An existing install moves onto the data root (specs/one_data_root.md WP3, D5)');
$mig_body = preg_match('/^do_migrate\(\) \{.*?^\}/ms', $data_root_src, $mgm) ? $mgm[0] : '';
$m_locks = strpos($mig_body, 'hold_runners 600');
$m_trap = strpos($mig_body, 'trap migrate_abort EXIT');
$m_stop = strpos($mig_body, 'docker stop -t 60 "${MIGRATE_CONTAINERS[@]}"');
$m_stop_units = strpos($mig_body, 'systemctl stop "${first[@]}"');
$m_copy = strpos($mig_body, 'rsync -aHAXS --numeric-ids --delete --modify-window=-1 "${MIGRATE_XATTR_SKIP[@]}" "$t/" "$p/"');
$m_cmp = strpos($mig_body, 'rsync -aHAXSn --numeric-ids --delete --modify-window=-1 "${MIGRATE_XATTR_SKIP[@]}" -i "$t/" "$p/"');
$m_swap = strpos($mig_body, 'MIGRATE_PHASE="swap"');
$m_done = strpos($mig_body, 'MIGRATE_PHASE="done"');
$m_conv = strpos($mig_body, 'systemctl stop "${MIGRATE_TIMERS[@]}"');
$m_mask = strpos($mig_body, 'systemctl mask --runtime "${MIGRATE_MASKED[@]}"');
$m_masked = strpos($mig_body, 'MIGRATE_MASKED=("${MIGRATE_STOPPED[@]}" "${MIGRATE_MASK_EXTRA[@]}")');
$m_recheck = strpos($mig_body, 'these opened files where the data moves from during the copy');
check($m_locks !== false && $m_trap !== false && $m_stop !== false && $m_stop_units !== false && $m_conv !== false
	&& $m_trap < $m_conv && $m_conv < $m_locks && $m_locks < $m_stop && $m_stop < $m_stop_units,
	'migrate arms its put-back, stops the converger\'s triggers and holds its locks, before it stops a container or a service (reviewer2 F1)');
check($m_mask !== false && $m_masked !== false && $m_masked < $m_mask && $m_recheck !== false && $m_stop_units < $m_mask && $m_cmp < $m_recheck && $m_recheck < $m_swap,
	'the stopped units are masked for the move (recorded before, so a partial mask is undone: F8), and nothing may hold a file there at the switch (reviewer2 F4)');
check(strpos($mig_body, '(( ${#last[@]} == 0 )) || systemctl stop "${last[@]}"') > $m_stop_units,
	'Docker stops its own containers first, and containerd stops last: stopped together, a container kept running');
check($m_copy !== false && $m_cmp !== false && $m_swap !== false && $m_copy < $m_cmp && $m_cmp < $m_swap,
	'every place is copied and compared with its original before any is switched');
check($m_done !== false && $m_swap < $m_done && strpos($mig_body, 'do_check >/dev/null || die') < $m_done,
	'nothing is put back once the services start on the data root, and they start only once check passes');
check(strpos($data_root_src, "migrate_forget_old || true") !== false
	&& strpos($data_root_src, '[[ -n "$now" && -n "$boot" && "$boot" != "unknown" && "$now" != "$boot" ]] || return 0') !== false
	&& strpos($data_root_src, 'rm -rf --one-file-system "${OLD:?}"') !== false,
	'the copies from before are removed only by a tick on a later boot, after check');
check(strpos($mig_body, 'mv -T "$t" "${OLD}/${rel}"') !== false && strpos($mig_body, 'chmod 700 "$OLD"') !== false,
	'the originals go aside by a rename into /srv/joinery.old, root\'s only');


section('--no-tpm2 reaches every encrypted create (hosted_data_promise_disk_encryption B43)');

// A TPM2 chip's slot opens the volume for whoever boots the machine whole, so
// an owner can keep the chip out at install, on each of the three paths that
// make an encrypted data root, and only with an encrypted one.
$inst_b43 = (string)file_get_contents($tools_dir . '/install.sh');
$pool_b43 = (string)file_get_contents($tools_dir . '/docker_disk_pool.sh');
check(substr_count($inst_b43, '--no-tpm2) NO_TPM2=1 ;;') === 2, 'server and docker both take --no-tpm2');
check(substr_count($inst_b43, 'create --encrypted $(no_tpm2_flag)') === 3 && strpos($inst_b43, 'create --encrypted ${') === false,
	'every encrypted create passes it: server, docker (through the pool) and the site engine host');
check(substr_count($inst_b43, "\n    no_tpm2_needs_encryption\n") === 2,
	'and both refuse it without --encrypted-data-root');
check(strpos($pool_b43, '--no-tpm2) notpm="--no-tpm2" ;;') !== false
	&& strpos($pool_b43, 'data_root create ${enc:+"$enc"} ${notpm:+"$notpm"} ${want:+"$want"}') !== false,
	'docker_disk_pool.sh create passes it on to the data root');
$nt = (string)shell_exec('bash -c ' . escapeshellarg('NO_TPM2=1; ' . (preg_match('/^no_tpm2_flag\(\) \{.*\}$/m', $inst_b43, $m) ? $m[0] : '') . '; echo "[$(no_tpm2_flag)]"; NO_TPM2=0; echo "[$(no_tpm2_flag)]"') . ' 2>&1');
check(trim($nt) === "[--no-tpm2]\n[]", 'no_tpm2_flag says --no-tpm2 only when asked', $nt);

section('Asked for an encrypted data root, an install makes one or stops');

// A data root is encrypted with the install or never, so an install that goes
// on without it leaves a server its owner believes is encrypted for good.
$sdr = '';
foreach (array('server_data_root', 'data_root_is_as_asked') as $fn) {
	check(preg_match('/^' . $fn . '\(\) \{.*?^\}$/ms', $inst_b43, $m) === 1, "{$fn}() is there to run");
	$sdr .= ($m[0] ?? '') . "\n";
}
$sdr_dir = harness_scratch_dir('install_encrypted');
file_put_contents($sdr_dir . '/joinery_data_root.sh', '#!/bin/bash' . "\n"
	. 'echo "$*" >> "$0.log"; case "$1" in check) exit "$DR_CHECK" ;; create) exit "$DR_CREATE" ;; esac; exit 0' . "\n");
mkdir($sdr_dir . '/pg'); mkdir($sdr_dir . '/empty');
/** server_data_root with the data root's tool answering as told: array(exit code, what was said, what the tool was asked). */
$sdr_run = function (int $encrypted, int $check, int $create, string $data) use ($sdr, $sdr_dir) {
	@unlink($sdr_dir . '/joinery_data_root.sh.log');
	$script = 'export DR_CHECK=' . $check . ' DR_CREATE=' . $create . '; SCRIPT_DIR=' . escapeshellarg($sdr_dir) . '; ENCRYPTED_DATA_ROOT=' . $encrypted
		. '; NO_MAIL_SERVER=0; SERVER_DATA_BINDS=("postgresql ' . $sdr_dir . '/' . $data . '"); no_tpm2_flag() { :; }; encrypted_data_root_prepare() { :; }'
		. '; print_error() { echo "ERROR $*"; }; print_info() { :; }; print_step() { :; }; print_success() { echo "OK $*"; }; print_warning() { echo "WARN $*"; }'
		. "\n" . $sdr . "server_data_root; echo \"rc=\$?\"\n";
	$said = (string)shell_exec('bash -c ' . escapeshellarg($script) . ' 2>&1');
	return array(preg_match('/rc=(\d+)/', $said, $m) ? (int)$m[1] : -1, $said, (string)@file_get_contents($sdr_dir . '/joinery_data_root.sh.log'));
};
list($rc, $said, $asked) = $sdr_run(1, 0, 1, 'empty');
check($rc === 1 && strpos($said, 'ERROR --encrypted-data-root was asked for') !== false && strpos($asked, 'bind') === false,
	'a data root that stands without it: the install stops, nothing put on it', $said . $asked);
list($rc, $said, $asked) = $sdr_run(1, 0, 0, 'empty');
check($rc === 0 && strpos($asked, 'bind') !== false, 'one that stands with it: it goes on', $said . $asked);
list($rc, $said, $asked) = $sdr_run(0, 0, 1, 'empty');
check($rc === 0 && strpos($asked, 'create') === false, 'not asked for: a data root that stands is taken as it is', $said . $asked);
file_put_contents($sdr_dir . '/pg/PG_VERSION', "18\n");
list($rc, $said, $asked) = $sdr_run(1, 2, 0, 'pg');
check($rc === 1 && strpos($said, 'this one already keeps data') !== false && strpos($asked, 'create') === false,
	'a server that keeps data already: the install stops, where it warned and went on without', $said . $asked);
list($rc, $said, $asked) = $sdr_run(0, 2, 0, 'pg');
check($rc === 0 && strpos($said, 'WARN No data root made') !== false, 'not asked for: that server goes on without a data root, as ever', $said . $asked);
list($rc, $said, $asked) = $sdr_run(1, 2, 0, 'empty');
check($rc === 0 && strpos($asked, 'create --encrypted --server') !== false, 'a new server: made, encrypted', $said . $asked);
check(substr_count($inst_b43, 'data_root_is_as_asked || exit 1') === 2
	&& preg_match('/elif \[ "\$ENCRYPTED_DATA_ROOT" -eq 1 \]; then\s+print_error "--encrypted-data-root is for a new host/', $inst_b43) === 1,
	'install.sh docker asks the same of a data root that stands, and stops on a host that has Docker and none');
check(preg_match('/^    if ! is_docker; then\n        server_data_root .*?^    fi$/ms', $inst_b43, $m) === 1, 'the step that makes a server\'s data root is there to run');
$in_container = function (int $encrypted) use ($m) {
	return (string)shell_exec('bash -c ' . escapeshellarg('DATA_ROOT=""; ENCRYPTED_DATA_ROOT=' . $encrypted
		. '; is_docker() { return 0; }; server_data_root() { echo MADE; }; print_error() { echo "ERROR $*"; }; print_warning() { echo "WARN $*"; }'
		. "\n" . ($m[0] ?? '') . "\necho 'went on'\n") . ' 2>&1');
};
$said = $in_container(1);
check(strpos($said, 'ERROR --encrypted-data-root is for a host') === 0 && strpos($said, 'went on') === false,
	'install.sh server in a container: it stops there too, where it went on without a word', $said);
check($in_container(0) === "went on\n", 'not asked for: a container\'s install goes on', $in_container(0));
check(strpos($pool_b43, 'data_root create --encrypted >/dev/null || die') !== false, 'and docker_disk_pool.sh create --encrypted too');

section('A companion test site has no test site of its own (one_data_root B1)');

// install.sh site --with-test-site initialises <site>_test like any site, so its
// vhost used to carry the template's test-site host too (test.test.<domain> on
// /var/www/html/<site>_test_test), with folders and a data-root logs bind made
// for it. One render (_vhost_render.sh) is shared by the first vhost and every
// converge, so neither can bring it back.
$vr_src = (string)file_get_contents($tools_dir . '/_vhost_render.sh');
$init_src_b1 = (string)file_get_contents($tools_dir . '/_site_init.sh');
$render_src_b1 = (string)file_get_contents($tools_dir . '/render_vhost.sh');
check(strpos($init_src_b1, '. "${SCRIPT_DIR}/_vhost_render.sh"') !== false
    && strpos($init_src_b1, 'vhost_render "$VIRTUALHOST_TEMPLATE" "$SITE_ROOT" "$DOMAIN" > "/etc/apache2/sites-available/${SITENAME}.conf"') !== false
    && strpos($init_src_b1, 'sed -i "s/{{SITE_NAME}}/') === false,
    '_site_init.sh writes a site\'s first vhost through _vhost_render.sh, with no render of its own');
check(strpos($render_src_b1, '. "${SCRIPT_DIR}/_vhost_render.sh"') !== false
    && strpos($render_src_b1, 'vhost_render "$1" "${SITE_ROOT}" "${DOMAIN}"') !== false,
    'render_vhost.sh renders through the same helper on every converge');
$b1_dirs = strpos($init_src_b1, 'if ! vhost_is_companion_test_site "$SITE_ROOT"; then');
check($b1_dirs !== false && $b1_dirs < strpos($init_src_b1, 'site_data_on_data_root "${SITENAME}_test" logs'),
    '_site_init.sh makes the <site>_test folders and logs bind only for a site that is not itself a companion test site');
check(preg_match('/if \[\[ \"\$\{PROXY\}\" == 0 \]\] && ! vhost_is_companion_test_site "\$\{SITE_ROOT\}"; then\s+mkdir -p "\$\{SITE_ROOT\}_test\/public_html"/', $render_src_b1) === 1,
    'and render_vhost.sh likewise');
$inst_b1 = (string)file_get_contents($tools_dir . '/install.sh');
$name_check = strpos($inst_b1, 'if ! [[ "$SITENAME" =~ ^[a-z][a-z0-9_]{1,40}$ ]]; then');
$companion_refusal = strpos($inst_b1, 'if [[ "$SITENAME" == *_test && -f "/var/www/html/${SITENAME%_test}/config/Globalvars_site.php" ]]; then');
check($name_check !== false && $companion_refusal !== false && $companion_refusal > $name_check
    && $companion_refusal < strpos($inst_b1, 'No database password is needed', $name_check),
    'install.sh site refuses <name>_test beside a site <name>, before anything is made: the rule would read it as a test site (reviewer2 D5)');

// Executed: the helper over the shipped template.
$b1 = harness_scratch_dir('vhost_companion');
foreach (array('www/site/config', 'www/site_test', 'www/lone_test') as $d) { @mkdir($b1 . '/' . $d, 0755, true); }
touch($b1 . '/www/site/config/Globalvars_site.php');
$tpl_text = (string)file_get_contents($tools_dir . '/default_virtualhost.conf');
$b1_render = function (string $root, string $domain) use ($tools_dir): string {
    return (string)shell_exec('bash -c ' . escapeshellarg('set -u; . ' . $tools_dir . '/_vhost_render.sh; vhost_render '
        . $tools_dir . '/default_virtualhost.conf ' . $root . ' ' . $domain) . ' 2>&1');
};
$plain = function (string $site, string $domain) use ($tpl_text): string {
    return str_replace(array('{{DOMAIN_NAME}}', '{{SITE_NAME}}'), array($domain, $site), $tpl_text);
};
check($b1_render($b1 . '/www/site', 'example.test') === $plain('site', 'example.test'),
    'a main site renders byte for byte as plain substitution (no vhost on the fleet changes)');
check($b1_render($b1 . '/www/lone_test', 'lone.test') === $plain('lone_test', 'lone.test'),
    'a site named *_test with no main site beside it is an ordinary site');
$comp = $b1_render($b1 . '/www/site_test/', 'test.example.test');
check(strpos($comp, '_test_test') === false && strpos($comp, 'ServerName test.test.') === false,
    'a companion test site\'s render names no <site>_test_test folder and no test.test. host', substr($comp, 0, 200));
check(preg_match_all('/^\s*ServerName test\.example\.test$/m', $comp) === 2 && strpos($comp, 'ServerName www.test.example.test') !== false,
    'and keeps its own hosts: :80 and :443 for test.<domain>, and the www redirect');
$removed = array_values(array_diff(preg_split('/\R/', $plain('site_test', 'test.example.test')), preg_split('/\R/', $comp)));
check(count(preg_split('/\R/', $plain('site_test', 'test.example.test'))) - count(preg_split('/\R/', $comp)) === 26
    && in_array('<Directory /var/www/html/site_test_test/public_html>', $removed, true)
    && in_array('        ServerName test.test.example.test', $removed, true),
    'exactly the test-site <Directory> block and the test-site host are left out (26 lines)', implode(' | ', $removed));
foreach (array('VirtualHost', 'Directory', 'IfFile') as $tag) {
    check(preg_match_all('/^\s*<' . $tag . '[\s>]/m', $comp) === preg_match_all('/^\s*<\/' . $tag . '>/m', $comp),
        "the companion render's <$tag> blocks are balanced");
}
$apache_b1 = trim((string)shell_exec('command -v apache2 2>/dev/null'));
if ($apache_b1 !== '' && is_file('/usr/lib/apache2/modules/mod_info.so')) {
    foreach (array('site_test/public_html', 'site_test/logs', 'logs') as $d) { @mkdir($b1 . '/' . $d, 0755, true); }
    $mods = '';
    foreach (array('mpm_event', 'authz_core', 'ssl', 'rewrite', 'headers', 'alias', 'dir', 'setenvif', 'mime', 'info') as $mname) {
        $mods .= "LoadModule {$mname}_module /usr/lib/apache2/modules/mod_{$mname}.so\n";
    }
    file_put_contents($b1 . '/main.conf', "ServerRoot \"{$b1}\"\nServerName localhost\nPidFile logs/pid\nErrorLog logs/error.log\n{$mods}Listen 18080\nListen 18443\n");
    file_put_contents($b1 . '/companion.conf', str_replace(array('/var/www/html/', '/etc/letsencrypt/live', '/etc/ssl/joinery'),
        array($b1 . '/', $b1 . '/no-le', $b1 . '/no-ph'), $comp));
    $d = (string)shell_exec(escapeshellarg($apache_b1) . ' -t -f ' . escapeshellarg($b1 . '/main.conf')
        . ' -C ' . escapeshellarg('Include ' . $b1 . '/companion.conf') . ' -D DUMP_VHOSTS 2>&1; echo "RC=$?"');
    check(substr(trim($d), -4) === 'RC=0' && preg_match('/namevhost test\.example\.test /', $d) === 1 && strpos($d, 'test.test.') === false,
        'the companion render parses under Apache and serves test.<domain> alone', implode(' | ', array_slice(preg_split('/\R/', trim($d)), -4)));
} else {
    check(true, 'apache2 with mod_info is not on this box; the companion render was not parsed');
}
shell_exec('rm -rf ' . escapeshellarg($b1));

section('One site directly on a machine (specs/php_fpm_sizing_bare_metal.md)');

preg_match('/^other_baremetal_site\(\) \{\n.*?\n\}\n/ms', $install_src, $fn);
check(!empty($fn[0]), 'install.sh defines other_baremetal_site');
$sites = sys_get_temp_dir() . '/joinery_one_site_' . getmypid();
$mk = function ($name, $config = true) use ($sites) {
	@mkdir("$sites/$name/public_html", 0755, true);
	if ($config) { @mkdir("$sites/$name/config", 0755, true); touch("$sites/$name/config/Globalvars_site.php"); }
};
$other = function ($want) use ($sites, $fn) {
	return trim((string)shell_exec('BAREMETAL_SITES_ROOT=' . escapeshellarg($sites) . ' bash -c ' . escapeshellarg(($fn[0] ?? '') . "\nother_baremetal_site " . escapeshellarg($want))));
};
@mkdir($sites, 0755, true);
check($other('alpha') === '', 'an empty machine has no other site');
$mk('alpha'); $mk('alpha_test');
check($other('alpha') === '', 'the site itself (a rebuild) and its own test site are not another site');
check($other('alpha_test') === '', 'nor is the main site, to its own test site');
$mk('leftover', false);
check($other('alpha') === '', 'a directory with no config is no site');
check($other('beta') === 'alpha', 'a second site is refused, naming the one already there');
shell_exec('rm -rf ' . escapeshellarg($sites));
preg_match('/^do_site_baremetal\(\) \{\n.*?\n\}\n/ms', $install_src, $dsb);
$guard = (preg_match('/\n    local other_site="".*?\n    fi\n    if \[ -n "\$other_site" \]; then\n.*?\n    fi\n/s', $dsb[0] ?? '', $g)) ? $g[0] : '';
check($guard !== '' && strpos($dsb[0], $guard) < strpos($dsb[0], '# Check if site already exists'),
	'do_site_baremetal refuses before it asks or overwrites anything');
$refuses = function ($want) use ($sites, $fn, $guard) {
	$script = ($fn[0] ?? '') . "\nprint_error() { :; }\nSITENAME=" . escapeshellarg($want) . "\nf() {\n" . str_replace('/var/www/html/', $sites . '/', $guard) . "\necho allowed\n}\nf";
	return trim((string)shell_exec('BAREMETAL_SITES_ROOT=' . escapeshellarg($sites) . ' bash -c ' . escapeshellarg($script))) === 'allowed' ? 'allowed' : 'refused';
};
@mkdir($sites, 0755, true);
$mk('alpha'); $mk('beta');
check($refuses('alpha') === 'allowed' && $refuses('beta') === 'allowed',
	'on a machine that took two sites before the rule, rebuilding either one is not refused');
check($refuses('gamma') === 'refused', 'a new site beside them is');
shell_exec('rm -rf ' . escapeshellarg($sites));
check(strpos($install_src, 'bash "$fpm_tuner" --no-restart || [ "$?" -eq 3 ]') !== false
	&& strpos($install_src, 'fpm_tuner="${SCRIPT_DIR}/../sysadmin_tools/tune_php_fpm.sh"') !== false,
	'install.sh server sizes PHP\'s workers beside PostgreSQL\'s memory');

harness_finish();
