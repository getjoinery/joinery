<?php
/** @joinery-test
 * name: manage_domain_contract
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [maintenance_scripts/sysadmin_tools/manage_domain.sh, maintenance_scripts/sysadmin_tools/reconcile_site.sh, maintenance_scripts/sysadmin_tools/virtualhost_update_script.sh, maintenance_scripts/install_tools/_vhost_install.sh, maintenance_scripts/install_tools/_vhost_render.sh, maintenance_scripts/install_tools/default_proxy_vhost.conf, maintenance_scripts/install_tools/default_virtualhost.conf, maintenance_scripts/install_tools/_site_init.sh, public_html/includes/email_providers/PostfixProvider.php]
 */
/**
 * A domain set after the install is set the way the install sets one (B7).
 *
 * manage_domain.sh once wrote its own proxy vhost from a heredoc, beside the
 * template's, ran certbot's Apache installer over it and skipped the
 * certificate for a name behind Cloudflare; the restore's bare-metal step and
 * virtualhost_update_script.sh wrote renders the converger never recorded, so
 * every later converge read the new domain as an operator's edit and stopped
 * keeping the file current. Every path that changes a site's domain now goes
 * through _vhost_install.sh (the converge's render, recorded) and the
 * certificate through setup_ssl.sh and the retry timer. These pins hold that.
 *
 * Run: php tests/unit/manage_domain_contract_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$scripts = dirname(__DIR__, 3) . '/maintenance_scripts';
$md        = (string)@file_get_contents($scripts . '/sysadmin_tools/manage_domain.sh');
$reconcile = (string)@file_get_contents($scripts . '/sysadmin_tools/reconcile_site.sh');
$vus       = (string)@file_get_contents($scripts . '/sysadmin_tools/virtualhost_update_script.sh');
$install   = (string)@file_get_contents($scripts . '/install_tools/_vhost_install.sh');
$render    = (string)@file_get_contents($scripts . '/install_tools/render_vhost.sh');

section('The scripts parse');
foreach (array('sysadmin_tools/manage_domain.sh', 'sysadmin_tools/reconcile_site.sh',
		'sysadmin_tools/virtualhost_update_script.sh', 'install_tools/_vhost_install.sh') as $rel) {
	$out = array();
	exec('bash -n ' . escapeshellarg($scripts . '/' . $rel) . ' 2>&1', $out, $rc);
	check($rc === 0, "$rel parses", implode(' ', $out));
}

section('manage_domain.sh sets a domain as the install does');
check(strpos($md, '. "$TOOLS_DIR/_vhost_install.sh"') !== false, 'it renders through _vhost_install.sh');
check(strpos($md, '<VirtualHost') === false, 'it carries no vhost of its own');
check(strpos($md, 'certbot --apache') === false && strpos($md, 'certbot ') === false,
	'it never runs certbot itself: setup_ssl.sh issues, and never edits a vhost');
check(strpos($md, 'SSL handled by Cloudflare') === false && strpos($md, 'is_cloudflare_ip') === false,
	'a name behind Cloudflare is not skipped');
check(strpos($md, '"${SCRIPT_DIR}/setup_ssl.sh" "$domain"') !== false, 'the certificate comes from setup_ssl.sh');
check(strpos($md, '--setup-ssl "$(setup_ssl_candidates') !== false && strpos($md, '"$old_domain" --disarm') !== false,
	'with none issued the retry timer waits for the new name, and the old name\'s timer stops');
check(strpos($md, 'default_proxy_vhost.conf') !== false && strpos($md, 'default_virtualhost.conf') !== false,
	'both modes use the installer\'s templates');
check(strpos($md, 'reconcile_site.sh') !== false && strpos($md, '--skip-web-config --skip-ssl') !== false,
	'the site\'s own webDir follows, through reconcile_site.sh');
check(strpos($md, 'render_vhost.sh') !== false && strpos($md, 'assert_baremetal_vhost_is_ours') !== false,
	'a bare-metal vhost carrying an operator\'s edits is refused, not overwritten');
check(strpos($md, 'retire_legacy_proxy') !== false && strpos($md, '-proxy.conf" "${sitename}-proxy-le-ssl.conf"') !== false,
	'an earlier version\'s <site>-proxy.conf is taken out of Apache and kept');
check(strpos($md, "hostname -I") !== false && strpos($md, 'install_site_vhost "$sitename" "$kind" "$address"') !== false
	&& strpos($md, 'settle_site_identity "$sitename" "$kind" localhost') === false,
	'clear leaves the site at the machine\'s address, as an install with no domain does, never localhost by default');
check(strpos($md, 'assert_container_vhost_is_ours') !== false,
	'a container\'s proxy vhost edited since this script wrote it is refused, not overwritten');
check(strpos($md, 'host_files_heal_renewal_confs') !== false,
	'retiring the earlier version\'s certbot vhost heals the lineage\'s renewal config');
check(strpos($md, 'remove-ssl)') === false, 'there is no remove-ssl: a certificate belongs to its vhost\'s name');
check(strpos($md, 'site_engine ps') !== false && strpos($md, 'site_engine port') !== false && strpos($md, 'site_engine exec') !== false,
	'a container is asked through the site engine helper');

section('What a rollback restores is kept where only root can write');

// Apache reads the restored files as root, and the site's own backups/ is the web user's.
$saved_in = harness_scratch_dir('manage_domain_sets');
$part = function (string $from, string $to) use ($md) {
	$at = strpos($md, $from);
	$end = $at === false ? false : strpos($md, $to, $at);
	return $end === false ? '' : substr($md, $at, $end - $at + strlen($to));
};
$create = $part("create_backup() {", "\n}\n");
$pick = $part('    local base="$(saved_sets "$sitename")"', '    print_info "Restoring the configuration saved in ${latest}"');
$where = $part('saved_sets() {', "}\n");
check($create !== '' && $pick !== '' && $where !== '' && preg_match('#^ROOT_STATE="/var/lib/joinery/sites"$#m', $md) === 1, 'the sets are in root\'s own folder for the site');
mkdir($saved_in . '/available', 0755, true);
file_put_contents($saved_in . '/available/mdsite.conf', "ServerName old.example.org\n");
$driver = "print_error() { echo \"error: \$*\"; }; print_info() { echo \"info: \$*\"; }\n"
	. "install() { local a=(); while [ \$# -gt 0 ]; do case \"\$1\" in -o|-g) echo \"\$1 \$2\" >> " . escapeshellarg($saved_in . '/owners') . "; shift 2 ;; *) a+=(\"\$1\"); shift ;; esac; done; command install \"\${a[@]}\"; }\n"
	. 'ROOT_STATE=' . escapeshellarg($saved_in . '/lib/sites') . '; ' . $where . 'AVAILABLE=' . escapeshellarg($saved_in . '/available') . "\n"
	. $create . "pick() { local sitename=\"\$1\"\n" . $pick . "\n}\n";
$bash = function (string $do) use ($driver, $saved_in) {
	file_put_contents($saved_in . '/driver.sh', $driver . $do);
	return trim((string)shell_exec('bash ' . escapeshellarg($saved_in . '/driver.sh') . ' 2>&1'));
};
check(strpos($bash('pick mdsite'), 'error: No saved configuration for mdsite') === 0, 'with nothing saved a rollback stops');
$set = $bash('create_backup mdsite');
check(strpos($set, $saved_in . '/lib/sites/mdsite/domain_sets/') === 0 && is_file($set . '/mdsite.conf')
	&& (fileperms(dirname($set)) & 0777) === 0700 && (fileperms($set) & 0777) === 0700,
	'a set or clear saves there, in folders only their owner can open', $set);
check((fileperms(dirname($set, 2)) & 0777) === 0755, 'while the site\'s own folder stays one the web user can pass through: the sandbox\'s proof is read there');
check(array_unique(file($saved_in . '/owners', FILE_IGNORE_NEW_LINES)) === array('-o root', '-g root'), 'who is root');
check($bash('pick mdsite') === 'info: Restoring the configuration saved in ' . $set, 'and a rollback takes the newest one', $bash('pick mdsite'));
check(substr_count($md, 'backups/domain') === 2 && strpos($pick, 'The website can write there, so they are not restored') !== false,
	'a set an earlier version left in the site\'s backups/domain is named and never restored', (string)substr_count($md, 'backups/domain'));

$named = $part('# The shape install.sh gives a site name.', "\nfi\n");
$asked = array();
foreach (array('mdsite', 'a', '', '../../etc', 'a/b', '..', 'Mdsite', '-x', str_repeat('a', 51)) as $name) {
	$asked[] = trim((string)shell_exec('bash -c ' . escapeshellarg('print_error() { :; }; ' . $named . 'echo goes on') . ' x ' . escapeshellarg($name))) === 'goes on' ? 'yes' : 'no';
}
check($named !== '' && strpos($md, $named) < strpos($md, "        cmd_set \"\$@\"\n"), 'the name is looked at before any command runs');
check(implode(' ', $asked) === 'yes yes yes no no no no no no', 'a name that is not a site\'s is refused before a path is made of it', implode(' ', $asked));

section('One render, recorded, on every path that changes a domain');
check(preg_match('/^vhost_install\(\) \{/m', $install) === 1, '_vhost_install.sh defines vhost_install');
check(strpos($install, '. "${BASH_SOURCE[0]%/*}/_vhost_render.sh"') !== false, 'it renders with _vhost_render.sh, the converge\'s render');
check(strpos($install, '/etc/apache2/sites-available/.${sitename}.conf.rendered') !== false
	&& preg_match('/^state_of\(\) \{.*\}$/m', $render, $state_of) === 1
	&& strpos($render, 'APACHE_ETC="/etc/apache2"') !== false
	&& trim((string)shell_exec('bash -c ' . escapeshellarg($state_of[0] . '; state_of /etc/apache2/sites-available/mysite.conf')))
		=== '/etc/apache2/sites-available/.mysite.conf.rendered',
	'it records the render where render_vhost.sh reads its last one');
check(strpos($install, 'apache2ctl -t') !== false && strpos($install, 'cp -p "${previous}" "${conf}"') !== false,
	'a render Apache cannot parse is refused and the previous file put back');
check(strpos($install, 'names no ServerName ${domain}; nothing was changed') !== false,
	'a render that does not name the domain (empty, cut short) is refused before it touches the vhost');
check(strpos($install, 'mint_placeholder_cert') !== false, 'the placeholder certificate is minted for the domain');
check(strpos($reconcile, 'vhost_install') !== false && strpos($reconcile, 'virtualhost_update_script.sh"') === false,
	'a bare-metal restore renders through vhost_install');
check(strpos($vus, 'vhost_install') !== false && strpos($vus, 'service apache2 restart') === false,
	'virtualhost_update_script.sh renders through vhost_install and reloads, never restarts');

section('The render itself');
$tmp = harness_scratch_dir('manage_domain_contract');
$probe = $tmp . '/probe.sh';
file_put_contents($probe, '. ' . escapeshellarg($scripts . '/install_tools/_vhost_install.sh') . "\n"
	. 'PORT=8123 vhost_render ' . escapeshellarg($scripts . '/install_tools/default_proxy_vhost.conf')
	. ' /var/www/html/mdsite md2.example.org' . "\n");
$proxy = (string)shell_exec('bash ' . escapeshellarg($probe) . ' 2>&1');
check(strpos($proxy, 'ServerName md2.example.org') !== false, 'the proxy render names the domain');
check(preg_match('#ProxyPass\s+/\s+http://127\.0\.0\.1:8123/#', $proxy) === 1, 'and forwards to the container\'s port');
check(strpos($proxy, 'RequestHeader set X-Forwarded-For %{REMOTE_ADDR}s') !== false, 'and names the visitor in X-Forwarded-For');
check(strpos($proxy, '{{') === false, 'with no placeholder left unfilled');

section('The mail hostname follows the site\'s name (B10)');
$init = (string)file_get_contents($scripts . '/install_tools/_site_init.sh');
check(preg_match('/elif \[ "\$DOCKER_MODE" != true \] && \[ "\$\{JOINERY_NO_MAIL_SERVER:-\}" != "1" \]/', $init) === 1
	&& strpos($init, 'log "This site\'s mail server receives at $DOMAIN"') !== false,
	'with no --mail-hostname, a bare-metal site with its own mail server receives at its own domain');
$rec = (string)file_get_contents($scripts . '/sysadmin_tools/reconcile_site.sh');
check(strpos($rec, 'note_change "mailbox_mail_hostname ${MAIL_HOST:-(unset)} -> ${DOMAIN} (stg_settings)"') !== false
	&& strpos($rec, '[ -z "$MAIL_HOST" ] || [ "$MAIL_HOST" = "$DB_DOMAIN" ] || [ "$MAIL_HOST" = "$OLD_DOMAIN" ]') !== false,
	'reconcile moves it only when it was unset or the old name: a mail name of its own is kept');
check(strpos($rec, '[ "$(config_value local_mail_server)" != "none" ] && [ ! -e /.dockerenv ]') !== false,
	'and never on a site with no mail server of its own, or in a container');
check(strpos($rec, "-v host=\"\$DOMAIN\"") !== false, 'the name reaches SQL as a psql variable');
$md = (string)file_get_contents($scripts . '/sysadmin_tools/manage_domain.sh');
check(strpos($md, "grep -q '^mailbox_mail_hostname '") !== false && strpos($md, '_plugin_installers_start.sh') !== false,
	'manage_domain.sh runs the host installers when the mail hostname moves, so Postfix answers under it');
$pf = (string)file_get_contents(PathHelper::getBasePath() . 'includes/email_providers/PostfixProvider.php');
check(strpos($pf, "get_setting('webDir')") !== false, 'an unset mail hostname falls back to the site\'s own name in the DNS list');

harness_finish();
